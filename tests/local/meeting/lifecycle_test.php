<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_smoothlingua\local\meeting;

use advanced_testcase;
use core\event\manager as event_manager;
use core\task\manager;
use core_courseformat\formatactions;
use mod_smoothlingua\local\content\multifill_preparation;
use mod_smoothlingua\local\import\queue;
use mod_smoothlingua\local\import\worker;
use mod_smoothlingua\observer;
use mod_smoothlingua\task\reconcile_meetings;
use mod_smoothlingua\task\sweep_meetings;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/lifecycle_fixture.php');

/**
 * Проверяет встречи через штатные операции Moodle и источники учебных фактов.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class lifecycle_test extends advanced_testcase {
    use lifecycle_fixture;

    /** Настраивает настоящие коммиты событий и прямое удаление без резервной копии корзины. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('coursebinenable', 0, 'tool_recyclebin');
        set_config('categorybinenable', 0, 'tool_recyclebin');
    }

    /** Core вызывает очередь назначений и проверки до независимо зарегистрированной сверки встреч. */
    public function test_core_group_events_keep_legacy_observer_ahead_of_meeting_observer(): void {
        $registrations = event_manager::get_all_observers();
        $expected = [observer::class . '::assignment_sources_changed', observer::class . '::meeting_sources_changed'];
        foreach ([
            'group_member_added', 'group_member_removed', 'group_updated', 'group_deleted',
            'grouping_group_assigned', 'grouping_group_unassigned', 'grouping_deleted',
        ] as $event) {
            $entries = array_filter(
                $registrations['\\core\\event\\' . $event] ?? [],
                static fn(\stdClass $entry): bool => $entry->plugintype === 'mod' && $entry->plugin === 'smoothlingua',
            );
            $callbacks = [];
            foreach ($entries as $entry) {
                self::assertFalse($entry->internal, $event);
                self::assertIsCallable($entry->callable, $event);
                $callbacks[] = ltrim($entry->callable, '\\');
            }
            self::assertSame($expected, $callbacks, $event);
        }
    }

    /** Поздняя сверка использует причину и время закрытия прежнего назначения после подтверждения нового. */
    public function test_replacement_before_queued_reconciliation_preserves_exact_source_loss(): void {
        global $DB;

        $source = $this->prepare_meeting_assignment();
        $meeting = $this->confirm_meeting($source);
        [$author, $removed] = $source['members'];
        $meetingid = $meeting['meetingid'];
        $proposalid = $meeting['proposalid'];
        $reset = $this->meeting_command($author, 'request_cancellation', compact('meetingid', 'proposalid'));
        $events = $this->meeting_events($meetingid);
        self::assertCount(2, $events);

        $this->setUser($this->teacherid);
        [$replacement] = $this->assignment_users(1);
        $this->replace_group_member($source['groupid'], $removed, $replacement);
        $newassignment = $this->save_meeting_assignment($source['nodeid'], $source['groupid']);
        $old = $DB->get_record('smoothlingua_grpassign', ['id' => $source['assignmentid']], '*', MUST_EXIST);
        self::assertSame('membership_changed', $old->closereason);
        self::assertNotNull($old->timeclosed);
        self::assertLessThan($meeting['timestart'], (int) $old->timeclosed);
        self::assertNotSame($source['assignmentid'], $newassignment);

        $this->mock_clock_with_frozen($meeting['timestart'] + 60);
        $this->runAdhocTasks(reconcile_meetings::class);
        $this->run_meeting_sweep();
        $this->run_meeting_sweep();
        $state = reader::state($meetingid, $meeting['timestart'] + 60);
        self::assertNotNull($state);
        self::assertSame('proposal_expired', $state['time_state']);
        self::assertEquals([$author, $replacement], $state['members']);
        self::assertSame(2, $DB->count_records('smoothlingua_meetproposal', ['meetingid' => $meetingid]));
        self::assertEquals($newassignment, $state['goals'][0]['assignmentid']);
        $this->assert_replacement_history($meeting, (int) $reset['cancelid'], (int) $state['proposalid']);
        self::assertSame([], $this->meeting_events($meetingid));
        self::assertSame([], $DB->get_records_list('event', 'id', array_values($events), '', 'id'));
    }

    /** Последовательные смены ролей и состава до фоновой сверки сохраняют учебную привязку встречи. */
    public function test_membership_replacement_before_role_change_reconciliation_keeps_meeting(): void {
        global $DB;

        $source = $this->prepare_meeting_assignment();
        [$replacement] = $this->assignment_users(1);
        [$author, $removed] = $source['members'];
        $meeting = $this->confirm_meeting($source);
        $meetingid = $meeting['meetingid'];
        $oldproposalid = $meeting['proposalid'];
        $oldvotes = $this->meeting_votes($oldproposalid);
        $oldevents = $this->meeting_events($meetingid);
        self::assertCount(2, array_filter($oldvotes));
        self::assertCount(2, $oldevents);

        $roleassignment = $this->save_meeting_assignment($source['nodeid'], $source['groupid'], swaproles: true);
        self::assertNotSame($source['assignmentid'], $roleassignment);
        self::assertSame('roles_changed', $DB->get_field('smoothlingua_grpassign', 'closereason', [
            'id' => $source['assignmentid'],
        ], MUST_EXIST));
        self::assertSame($oldvotes, $this->meeting_votes($oldproposalid));
        self::assertSame($oldevents, $this->meeting_events($meetingid));

        $this->replace_group_member($source['groupid'], $removed, $replacement);
        $newassignment = $this->save_meeting_assignment($source['nodeid'], $source['groupid'], swaproles: true);
        self::assertNotSame($roleassignment, $newassignment);
        self::assertSame('membership_changed', $DB->get_field('smoothlingua_grpassign', 'closereason', [
            'id' => $roleassignment,
        ], MUST_EXIST));

        $this->runAdhocTasks(reconcile_meetings::class);
        $this->run_meeting_sweep();
        $proposalid = $this->assert_role_change_reconfirmation($meeting, $newassignment, [$author, $replacement]);
        self::assertSame($oldvotes, $this->meeting_votes($oldproposalid));
        self::assertSame([], $DB->get_records_list('event', 'id', array_values($oldevents), '', 'id'));

        $this->meeting_command($author, 'accept_time', compact('meetingid', 'proposalid'));
        self::assertSame([], $this->meeting_events($meetingid));
        $this->meeting_command($replacement, 'accept_time', compact('meetingid', 'proposalid'));
        self::assertSame([$author, $replacement], array_keys($this->meeting_events($meetingid)));
    }

    /** Изменяет состав пары одним коммитом без промежуточной группы из одного участника. */
    private function replace_group_member(int $groupid, int $removed, int $replacement): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        self::assertTrue(groups_remove_member($groupid, $removed));
        self::assertTrue(groups_add_member($groupid, $replacement));
        $transaction->allow_commit();
    }

    /** @return array<int,int|string|null> Время голоса в разрезе участников сохранённой версии. */
    private function meeting_votes(int $proposalid): array {
        global $DB;

        return $DB->get_records_menu('smoothlingua_meetaccept', ['proposalid' => $proposalid], 'userid', 'userid,timeaccepted');
    }

    /** @return int Новая версия с прежним интервалом и чистым снимком согласий. */
    private function assert_role_change_reconfirmation(array $meeting, int $newassignment, array $members): int {
        global $DB;

        $state = reader::state($meeting['meetingid'], time());
        self::assertNotNull($state);
        self::assertSame('reconfirming', $state['time_state']);
        self::assertEquals($members, $state['members']);
        self::assertCount(1, $state['goals']);
        self::assertEquals($meeting['goalid'], $state['goals'][0]['id']);
        self::assertEquals($newassignment, $state['goals'][0]['assignmentid']);
        self::assertSame([], $this->meeting_events($meeting['meetingid']));
        self::assertSame(2, $DB->count_records('smoothlingua_meetproposal', ['meetingid' => $meeting['meetingid']]));

        $proposalid = (int) $state['proposalid'];
        $previous = $DB->get_record('smoothlingua_meetproposal', ['id' => $meeting['proposalid']], '*', MUST_EXIST);
        self::assertSame('superseded', $previous->status);
        self::assertNotNull($previous->timeconfirmed);
        $proposal = $DB->get_record('smoothlingua_meetproposal', ['id' => $proposalid], '*', MUST_EXIST);
        self::assertEquals($meeting['proposalid'], $proposal->replacesid);
        self::assertEquals($meeting['timestart'], $proposal->timestart);
        self::assertSame('membership_changed', $proposal->reason);
        self::assertSame(array_fill_keys($members, null), $this->meeting_votes($proposalid));
        return $proposalid;
    }

    /** Проверяет сохранённое общее согласие, закрытие запроса и снимок новой версии. */
    private function assert_replacement_history(array $meeting, int $cancelid, int $newproposalid): void {
        global $DB;

        $old = $DB->get_record('smoothlingua_meetproposal', ['id' => $meeting['proposalid']], '*', MUST_EXIST);
        $new = $DB->get_record('smoothlingua_meetproposal', ['id' => $newproposalid], '*', MUST_EXIST);
        self::assertNotNull($old->timeconfirmed);
        self::assertEquals($meeting['proposalid'], $new->replacesid);
        self::assertSame('membership_changed', $new->reason);
        self::assertSame('expired', $new->status);
        self::assertNull($new->authorid);
        self::assertEquals($new->timecreated, $new->timeclosed);
        self::assertEquals($old->timestart, $new->timestart);
        self::assertSame(2, $DB->count_records('smoothlingua_meetaccept', [
            'proposalid' => $newproposalid, 'timeaccepted' => null,
        ]));
        self::assertSame('superseded', $DB->get_field('smoothlingua_meetcancel', 'status', ['id' => $cancelid], MUST_EXIST));
    }

    /** @return array<string,array{bool}> Публичные операции удаления контейнеров Moodle. */
    public static function section_types(): array {
        return ['раздел курса' => [false], 'модуль подраздела' => [true]];
    }

    /**
     * Удаление CM и контейнера очищает исторические цели и прошлые события после последней привязки.
     *
     * @param bool $delegated Поместить вторую цель в раздел, делегированный модулю subsection.
     */
    #[DataProvider('section_types')]
    public function test_native_module_and_section_removal_clear_history_in_scope(bool $delegated): void {
        global $DB;

        $source = $this->prepare_meeting_assignment();
        $firstcm = $this->cmid;
        $meeting = $this->confirm_meeting($source);
        $meetingid = $meeting['meetingid'];
        $proposalid = $meeting['proposalid'];
        [$author] = $source['members'];
        $this->meeting_command($author, 'request_cancellation', compact('meetingid', 'proposalid'));
        [$section, $subsectioncmid] = $this->meeting_container($delegated);
        $assignmentid = $this->add_meeting_lesson($source['groupid'], $section);
        $nodeid = (int) $DB->get_field('smoothlingua_node', 'id', ['lessonid' => $this->lessonid], MUST_EXIST);
        $this->meeting_command($author, 'attach', [
            'cmid' => $this->cmid,
        ] + compact('meetingid', 'proposalid', 'nodeid', 'assignmentid'));

        $this->mock_clock_with_frozen($meeting['timestart']);
        $this->run_meeting_sweep();
        $state = reader::state($meetingid, $meeting['timestart']);
        self::assertTrue($state['historical']);
        self::assertCount(2, $this->meeting_events($meetingid));
        $rows = $this->meeting_rows($meetingid);
        $this->setAdminUser();
        formatactions::cm($this->courseid)->delete($firstcm);
        self::assertFalse($DB->record_exists('smoothlingua_meetgoal', ['id' => $meeting['goalid']]));
        self::assertSame(1, $DB->count_records('smoothlingua_meetgoal', ['meetingid' => $meetingid, 'cmid' => $this->cmid]));
        self::assertCount(2, $this->meeting_events($meetingid));

        if ($subsectioncmid === null) {
            self::assertTrue(course_delete_section(get_course($this->courseid), $section));
        } else {
            formatactions::cm($this->courseid)->delete($subsectioncmid);
        }
        $this->assert_meeting_erased($rows);
        self::assertTrue($DB->record_exists('course', ['id' => $this->courseid]));
    }

    /** @return array{int,?int} Номер раздела и CM делегирующего подраздела. */
    private function meeting_container(bool $delegated): array {
        if (!$delegated) {
            return [1, null];
        }
        $this->setAdminUser();
        $subsection = $this->getDataGenerator()->create_module('subsection', ['course' => $this->courseid, 'section' => 1]);
        $section = get_fast_modinfo($this->courseid)->get_cm($subsection->cmid)->get_delegated_section_info();
        self::assertNotNull($section);
        return [(int) $section->sectionnum, (int) $subsection->cmid];
    }

    /** Удаление курса очищает весь граф и личные события, сохраняя независимый курс. */
    public function test_native_course_removal_is_scoped(): void {
        global $DB;

        $source = $this->prepare_meeting_assignment();
        $deletedcourse = $this->courseid;
        $meeting = $this->confirm_meeting($source);
        $rows = $this->meeting_rows($meeting['meetingid']);
        $other = $this->confirm_meeting($this->prepare_meeting_assignment());
        $control = $this->meeting_rows($other['meetingid']);

        $this->setAdminUser();
        self::assertTrue(delete_course(get_course($deletedcourse), false, false));
        $this->assert_meeting_erased($rows);
        foreach ($control as $table => $ids) {
            if ($ids !== []) {
                self::assertSame(count($ids), count($DB->get_records_list($table, 'id', $ids, '', 'id')), $table);
            }
        }
    }

    /** Окончательное снятие уничтожает открытую резервацию, и подтверждение той же цели её не восстанавливает. */
    public function test_removed_binding_cannot_be_reanimated_by_readding_same_group(): void {
        global $DB;

        $source = $this->prepare_meeting_assignment();
        $meeting = $this->confirm_meeting($source);
        $rows = $this->meeting_rows($meeting['meetingid']);
        $this->setUser($this->teacherid);
        $removed = $this->apply_assignment($this->assignment_command($source['nodeid'], 'individual', operation: 'individual'));
        self::assertSame('saved', $removed['status']);
        self::assertSame('removed', $DB->get_field('smoothlingua_grpassign', 'closereason', [
            'id' => $source['assignmentid'],
        ], MUST_EXIST));
        $this->assert_meeting_erased($rows);
        self::assertNotSame($source['assignmentid'], $this->save_meeting_assignment($source['nodeid'], $source['groupid']));
        $this->runAdhocTasks(reconcile_meetings::class);
        $this->run_meeting_sweep();
        $this->assert_meeting_erased($rows);
        self::assertNull(reader::open_target($this->courseid, $this->cmid, $source['nodeid'], $source['groupid'], time()));
    }

    /** Скрытый модуль снимает календарные записи, а повторная видимость сохраняет исходное согласие. */
    public function test_native_visibility_change_reprojects_without_restarting_vote(): void {
        global $DB;

        $source = $this->prepare_meeting_assignment();
        $meeting = $this->confirm_meeting($source);
        $meetingid = $meeting['meetingid'];
        $events = $this->meeting_events($meetingid);
        self::assertCount(2, $events);

        $this->setAdminUser();
        $actions = formatactions::cm($this->courseid);
        $actions->set_visibility($this->cmid, 0);
        $this->runAdhocTasks(reconcile_meetings::class);
        $this->run_meeting_sweep();
        self::assertSame([], $this->meeting_events($meetingid));
        self::assertSame([], $DB->get_records_list('event', 'id', array_values($events), '', 'id'));

        $this->setAdminUser();
        $actions->set_visibility($this->cmid, 1);
        $this->runAdhocTasks(reconcile_meetings::class);
        $this->run_meeting_sweep();
        $current = reader::state($meetingid, time());
        self::assertSame('confirmed', $current['time_state']);
        self::assertEquals($meeting['proposalid'], $current['proposalid']);
        self::assertEquals($source['members'], array_keys($this->meeting_events($meetingid)));
        self::assertFalse($DB->record_exists('smoothlingua_meetaccept', [
            'proposalid' => $meeting['proposalid'], 'timeaccepted' => null,
        ]));
    }

    /** @return array<string,array{?int}> Представления действующего курса в базе Moodle. */
    public static function active_course_deletion_flags(): array {
        return ['действующий NULL' => [null], 'действующий 0' => [0]];
    }

    /**
     * Удаление участника запускает сверку календаря после коммита события Moodle.
     *
     * @param int|null $deletionflag Значение признака удаления курса.
     */
    #[DataProvider('active_course_deletion_flags')]
    public function test_group_removal_updates_calendar_before_sweep(?int $deletionflag): void {
        global $DB;

        $source = $this->prepare_meeting_assignment();
        $DB->set_field('course', 'deletioninprogress', $deletionflag, ['id' => $this->courseid]);
        $meeting = $this->confirm_meeting($source);
        $events = $this->meeting_events($meeting['meetingid']);
        self::assertCount(2, $events);
        $this->setUser($this->teacherid);
        $transaction = $DB->start_delegated_transaction();
        self::assertTrue(groups_remove_member($source['groupid'], $source['members'][1]));
        self::assertSame($events, $this->meeting_events($meeting['meetingid']));
        $transaction->allow_commit();

        self::assertSame([], $this->meeting_events($meeting['meetingid']));
        self::assertSame([], $DB->get_records_list('event', 'id', array_values($events), '', 'id'));
    }

    /** @return array<string,array{?int}> Варианты признака удаления курса. */
    public static function course_deletion_flags(): array {
        return self::active_course_deletion_flags() + ['удаляемый 1' => [1]];
    }

    /**
     * Обновление живого курса ставит адресную задачу только для этого курса.
     *
     * @param int|null $deletionflag Значение признака удаления курса.
     */
    #[DataProvider('course_deletion_flags')]
    public function test_course_update_queues_only_for_active_course(?int $deletionflag): void {
        global $DB;

        $this->confirm_meeting($this->prepare_meeting_assignment());
        $DB->set_field('course', 'deletioninprogress', $deletionflag, ['id' => $this->courseid]);
        $this->setAdminUser();
        $before = manager::get_adhoc_tasks(reconcile_meetings::class);
        update_course((object) ['id' => $this->courseid, 'fullname' => 'Updated course']);

        $tasks = array_diff_key(manager::get_adhoc_tasks(reconcile_meetings::class), $before);
        if ($deletionflag === 1) {
            self::assertSame([], $tasks);
            return;
        }
        self::assertCount(1, $tasks);
        $data = reset($tasks)->get_custom_data();
        self::assertSame($this->courseid, $data->courseid);
        self::assertSame(['kind' => 'course', 'id' => $this->courseid], (array) $data->scope);
        self::assertSame('visibility_changed', $data->reason);
    }

    /**
     * Удаление раздела ставит проверку источников при сохранившейся встрече живого курса.
     *
     * @param int|null $deletionflag Значение признака удаления курса.
     */
    #[DataProvider('course_deletion_flags')]
    public function test_section_removal_queues_only_for_active_course(?int $deletionflag): void {
        global $DB;

        $meeting = $this->confirm_meeting($this->prepare_meeting_assignment());
        $members = $this->assignment_users(2);
        $groupid = $this->assignment_group($members);
        $assignmentid = $this->add_meeting_lesson($groupid, 1);
        $nodeid = (int) $DB->get_field('smoothlingua_node', 'id', ['lessonid' => $this->lessonid], MUST_EXIST);
        $removed = $this->confirm_meeting(compact('members', 'groupid', 'assignmentid', 'nodeid'));
        $this->setAdminUser();
        $DB->set_field('course', 'deletioninprogress', $deletionflag, ['id' => $this->courseid]);
        $before = manager::get_adhoc_tasks(reconcile_meetings::class);
        self::assertTrue(course_delete_section(get_course($this->courseid), 1));
        self::assertCount(2, $this->meeting_events($meeting['meetingid']));

        $tasks = array_diff_key(manager::get_adhoc_tasks(reconcile_meetings::class), $before);
        $data = array_map(static fn(reconcile_meetings $task): \stdClass => $task->get_custom_data(), $tasks);
        $sourcechecks = array_filter(
            $data,
            static fn(\stdClass $check): bool => $check->reason === 'source_deleted' && $check->scope->kind === 'course',
        );
        if ($deletionflag === 1) {
            self::assertSame([], $sourcechecks);
            return;
        }
        self::assertCount(1, $sourcechecks);
        $check = reset($sourcechecks);
        self::assertSame($this->courseid, $check->courseid);
        self::assertSame(['kind' => 'course', 'id' => $this->courseid], (array) $check->scope);
        self::assertSame([], $this->meeting_events($removed['meetingid']));
    }

    /** Импорт с сохранённой нодой сохраняет голосование, а потеря цели очищается при коммите публикации. */
    public function test_publication_reconciles_stable_and_disappearing_goals(): void {
        global $DB;

        $source = $this->prepare_meeting_assignment();
        $meeting = $this->confirm_meeting($source);
        $rows = $this->meeting_rows($meeting['meetingid']);
        $before = manager::get_adhoc_tasks(reconcile_meetings::class);
        $this->publish_meeting_replacement([['speaking', 'task', null, true]], 2);
        $after = manager::get_adhoc_tasks(reconcile_meetings::class);
        self::assertNotEmpty(array_diff_key($after, $before));
        $this->runAdhocTasks(reconcile_meetings::class);
        self::assertTrue($DB->record_exists('smoothlingua_meetgoal', [
            'id' => $meeting['goalid'], 'nodeid' => $source['nodeid'], 'assignmentid' => $source['assignmentid'],
        ]));
        self::assertEquals($meeting['proposalid'], reader::state($meeting['meetingid'], time())['proposalid']);
        self::assertCount(2, $this->meeting_events($meeting['meetingid']));

        $this->publish_meeting_replacement([['after', 'text', null]], 3);
        $this->assert_meeting_erased($rows);
        $this->runAdhocTasks(reconcile_meetings::class);
        $this->assert_meeting_erased($rows);
    }

    /** Исполняет готовый шаг публикации обычным импортным worker. */
    private function publish_meeting_replacement(array $tree, int $version): void {
        global $DB;

        [$planid, $scopeid, $jobid] = $this->prepare_publication($version);
        [$contentid] = $this->stage_assignment_revision($tree, $version, $planid);
        $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $jobid, 'phase' => 'copyzip', 'sortindex' => 1, 'status' => 'done',
            'cursorstate' => multifill_preparation::IMPORT_CURSOR, 'timemodified' => time(),
        ]);
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $jobid, 'planscopeid' => $scopeid, 'importlessonid' => $planid,
            'phase' => 'switchlesson', 'sortindex' => 2, 'status' => 'queued', 'timemodified' => time(),
        ]);
        $taskid = queue::enqueue($pieceid);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', $taskid, ['id' => $pieceid]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $pieceid, ['id' => $jobid]);
        worker::run($pieceid, $taskid, hrtime(true) + 4_000_000_000);
        self::assertSame('done', $DB->get_field('smoothlingua_imp_piece', 'status', ['id' => $pieceid], MUST_EXIST));
        self::assertEquals($contentid, $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $this->lessonid]));
    }

    /** @return array{int,int,int} ID плана урока, области и задания импорта. */
    private function prepare_publication(int $version): array {
        global $DB, $USER;

        $this->setAdminUser();
        $jobid = (int) $DB->insert_record('smoothlingua_import', [
            'courseid' => $this->courseid, 'userid' => $USER->id, 'mode' => 'replace', 'phase' => 'publishing',
            'status' => 'queued', 'draftitemid' => file_get_unused_draft_itemid(), 'zipname' => 'lifecycle.zip',
            'zipbytes' => 100, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $scopeid = (int) $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $jobid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
        ]);
        $lesson = $DB->get_record('smoothlingua_lesson', ['id' => $this->lessonid], 'id, sourceid, sourcekey', MUST_EXIST);
        $planid = (int) $DB->insert_record('smoothlingua_imp_lesson', [
            'importid' => $jobid, 'planscopeid' => $scopeid, 'lessonid' => $this->lessonid, 'cmid' => $this->cmid,
            'sourceid' => $lesson->sourceid, 'sourcekey' => $lesson->sourcekey, 'entryname' => 'lesson.json',
            'version' => $version, 'expectedversion' => $version - 1, 'sortindex' => 0, 'linecount' => 1,
            'title' => 'Assignment lesson', 'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'publishing',
            'timeprepared' => time(),
        ]);
        return [$planid, $scopeid, $jobid];
    }

    /** Запускает зарегистрированную задачу сверки. */
    private function run_meeting_sweep(): void {
        $this->setAdminUser();
        $task = manager::get_scheduled_task(sweep_meetings::class);
        self::assertInstanceOf(sweep_meetings::class, $task);
        $task->execute();
    }
}
