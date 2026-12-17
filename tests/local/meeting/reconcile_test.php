<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_smoothlingua\local\meeting;

use core\context\course;
use core\exception\moodle_exception;
use logstore_standard\log\store;
use mod_smoothlingua\event\meeting_action_failed;
use mod_smoothlingua\local\assignment\reconcile as assignment_reconcile;
use mod_smoothlingua\output\meeting_view;
use mod_smoothlingua\privacy\meeting as meeting_privacy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use xmldb_index;
use xmldb_table;

require_once(__DIR__ . '/domain_fixture.php');

/**
 * Проверяет сверку встречи по опубликованным целям и подтверждённым составам Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(reconcile::class)]
#[CoversClass(reader::class)]
#[CoversClass(meeting_view::class)]
#[CoversClass(meeting_privacy::class)]
final class reconcile_test extends \advanced_testcase {
    use domain_fixture;

    /** @return array<string,array{bool}> Восстановление до и после прежнего начала. */
    public static function recovery_deadlines(): array {
        return [
            'до прежнего начала' => [false],
            'после прежнего начала' => [true],
        ];
    }

    /** Новое назначение получает свой снимок, а повторная сверка сохраняет уже созданную версию. */
    #[DataProvider('recovery_deadlines')]
    public function test_changed_cohort_preserves_reservation_and_creates_one_system_proposal(bool $elapsed): void {
        global $DB;

        [$nodeid, $groupid, $oldassignment, [$author, $departed, $newmember]] = $this->joint_goal(2, 1);
        $original = $this->confirmed($author, $departed, $this->create_command($nodeid, $oldassignment));
        $cancellation = $this->applied($author, $this->command('request_cancellation', $original));
        $oldvotes = $this->time_votes($original['proposalid']);
        $confirmedat = $this->meeting_state($original['meetingid'])['proposal']['timeconfirmed'];
        $staleview = meeting_view::admitted($original['meetingid'], $departed, $this->clock->time());
        self::assertNotNull($staleview);

        $closedat = $this->replace_group_member($groupid, $departed, $newmember, $oldassignment);
        $this->clock->set_to($elapsed ? $this->start + 1 : $closedat + 1);
        $this->assert_suspended($original, $nodeid, $groupid, $oldassignment, $closedat);
        $replacement = $this->save_joint_goal($nodeid, $groupid);
        self::assertNotSame($oldassignment, $replacement);
        $scope = ['kind' => 'assignment', 'id' => $replacement];
        $key = bin2hex(random_bytes(16));
        $this->reconcile_scope($scope, 'assignment_confirmed', $key);

        $current = $this->assert_promoted($original, $replacement, [$author, $newmember], $elapsed);
        $newid = $current['proposalid'];
        self::assertSame($oldvotes, $this->time_votes($original['proposalid']));
        $previous = $DB->get_record('smoothlingua_meetproposal', ['id' => $original['proposalid']], '*', MUST_EXIST);
        self::assertSame((int) $confirmedat, (int) $previous->timeconfirmed);
        self::assertSame('superseded', $DB->get_field('smoothlingua_meetcancel', 'status', ['id' => $cancellation['cancelid']]));

        $retried = $this->reconcile_scope($scope, 'assignment_confirmed', $key);
        self::assertSame([], $retried['reconfirmed']);
        self::assertSame($newid, $this->meeting_state($original['meetingid'])['proposalid']);
        self::assertSame(2, $DB->count_records('smoothlingua_meetproposal', ['meetingid' => $original['meetingid']]));
        self::assertSame(2, $DB->count_records('smoothlingua_meetnotice', ['proposalid' => $newid, 'kind' => 'membership']));
        $denied = $this->execute($departed, $this->command('accept_time', $original));
        self::assertSame('access_denied', $denied['outcome']);
        self::assertNull($denied['meetingid'] ?? null);
        $this->assert_history_scope($staleview, $departed, $newmember, $newid);
    }

    /**
     * История ограничена допущенным циклом, а новый участник видит и прежнюю версию.
     *
     * @param array $staleview Карточка, допущенная до смены состава.
     * @param int $departed Выбывший участник.
     * @param int $newmember Новый участник.
     * @param int $newid Предложение нового состава.
     */
    private function assert_history_scope(array $staleview, int $departed, int $newmember, int $newid): void {
        $state = $staleview['state'];
        $this->setUser($departed);
        self::assertNull(meeting_view::admitted($state['meetingid'], $departed, $this->clock->time()));
        $stale = meeting_view::detail($staleview, $departed, 0);
        self::assertSame([$state['proposalid']], array_column($stale['history'], 'id'));
        self::assertNull($stale['history'][0]['replacement']);
        self::assertNull($stale['next']);
        $page = reader::history($state['meetingid'], $state['proposalid'], 0, 1);
        self::assertSame([$state['proposalid']], array_column($page['proposals'], 'id'));
        self::assertNull($page['nextafterid']);
        self::assertSame(
            ['proposals' => [], 'nextafterid' => null],
            reader::history($state['meetingid'], $state['proposalid'], $state['proposalid'], 1),
        );

        $this->setUser($newmember);
        $freshview = meeting_view::admitted($state['meetingid'], $newmember, $this->clock->time());
        self::assertNotNull($freshview);
        $fresh = meeting_view::detail($freshview, $newmember, 0);
        self::assertSame([$state['proposalid'], $newid], array_column($fresh['history'], 'id'));
    }

    /** Стирание ушедшего участника до фоновой сверки не снимает резерв подтверждённой встречи. */
    public function test_privacy_erasure_preserves_proven_suspension(): void {
        global $DB;

        [$nodeid, $groupid, $assignmentid, [$author, $departed, $newmember]] = $this->joint_goal(2, 1);
        $original = $this->confirmed($author, $departed, $this->create_command($nodeid, $assignmentid));
        $slot = ['meetingid' => $original['meetingid']];
        $eventids = $DB->get_fieldset_select('smoothlingua_meetcal', 'eventid', 'meetingid = :meetingid', $slot);
        self::assertCount(2, $eventids);
        $closedat = $this->replace_group_member($groupid, $departed, $newmember, $assignmentid);
        $proposal = ['id' => $original['proposalid']];
        self::assertSame('confirmed', $DB->get_field('smoothlingua_meetproposal', 'status', $proposal, MUST_EXIST));

        $context = course::instance($this->courseid);
        $this->clock->set_to($this->start + 1);
        meeting_privacy::delete($context, [$departed]);
        meeting_privacy::delete($context, [$departed]);
        self::assertSame('superseded', $DB->get_field('smoothlingua_meetproposal', 'status', $proposal, MUST_EXIST));
        self::assertSame($closedat, (int) $DB->get_field('smoothlingua_meetproposal', 'timeclosed', $proposal, MUST_EXIST));
        self::assertFalse($DB->record_exists('smoothlingua_meetcal', $slot));
        self::assertSame([], $DB->get_records_list('event', 'id', $eventids, '', 'id'));
        $vote = ['proposalid' => $original['proposalid'], 'userid' => $departed];
        self::assertFalse($DB->record_exists('smoothlingua_meetaccept', $vote));

        $replacement = $this->save_joint_goal($nodeid, $groupid);
        $this->reconcile_scope(['kind' => 'assignment', 'id' => $replacement], 'assignment_confirmed');
        $this->assert_promoted($original, $replacement, [$author, $newmember], true);
        self::assertSame(2, $DB->count_records('smoothlingua_meetproposal', $slot));
        $open = reader::open_target($this->courseid, $this->cmid, $nodeid, $groupid, $this->clock->time());
        self::assertSame($original['meetingid'], $open);
    }

    /** После замены состава стирание обязательного участника закрывает весь новый цикл. */
    public function test_privacy_erasure_rechecks_unanimity_after_cohort_replacement(): void {
        global $DB;

        [$nodeid, $groupid, $assignmentid, [$author, $departed, $newmember]] = $this->joint_goal(2, 1);
        $original = $this->confirmed($author, $departed, $this->create_command($nodeid, $assignmentid));
        $closedat = $this->replace_group_member($groupid, $departed, $newmember, $assignmentid);
        $this->clock->set_to($closedat + 1);
        $this->save_joint_goal($nodeid, $groupid);
        $scope = ['meetingid' => $original['meetingid']];
        self::assertCount(1, $DB->get_records('smoothlingua_meetproposal', $scope));

        meeting_privacy::delete(course::instance($this->courseid), [$author]);

        self::assertFalse($DB->record_exists('smoothlingua_meet', ['id' => $original['meetingid']]));
        self::assertFalse($DB->record_exists('smoothlingua_meetproposal', $scope));
        self::assertFalse($DB->record_exists('smoothlingua_meetcal', $scope));
    }

    /** Повреждённая текущая ссылка прерывает стирание, а повтор после исправления удаляет встречу. */
    public function test_privacy_erasure_retries_after_invalid_current_proposal(): void {
        global $DB;

        [$nodeid, , $assignmentid, [$author, $peer]] = $this->joint_goal();
        $original = $this->confirmed($author, $peer, $this->create_command($nodeid, $assignmentid));
        $context = course::instance($this->courseid);
        $meeting = ['id' => $original['meetingid']];
        $scope = ['meetingid' => $original['meetingid']];
        $DB->set_field('smoothlingua_meet', 'proposalid', null, $meeting);

        try {
            meeting_privacy::delete($context, null);
            self::fail('Ожидалась ошибка целостности графа встречи');
        } catch (moodle_exception $exception) {
            self::assertSame('invalidcontentlink', $exception->errorcode);
        }
        self::assertTrue($DB->record_exists('smoothlingua_meetgoal', $scope));
        self::assertCount(2, $DB->get_records('smoothlingua_meetcal', $scope));

        $DB->set_field('smoothlingua_meet', 'proposalid', $original['proposalid'], $meeting);
        meeting_privacy::delete($context, null);
        meeting_privacy::delete($context, null);
        self::assertFalse($DB->record_exists('smoothlingua_meet', $meeting));
        self::assertFalse($DB->record_exists('smoothlingua_meetcal', $scope));
    }

    /** Открытое предложение истекает в ожидании назначения и сохраняет этот итог после восстановления. */
    public function test_open_proposal_expires_while_assignment_is_pending(): void {
        global $DB;

        [$nodeid, $groupid, $assignmentid, [$author, $departed, $newmember]] = $this->joint_goal(2, 1);
        $original = $this->applied($author, $this->create_command($nodeid, $assignmentid));
        $meetingid = $original['meetingid'];
        $where = ['id' => $original['proposalid']];
        $scope = ['kind' => 'meeting', 'id' => $meetingid];
        $votes = $this->time_votes($original['proposalid']);

        $this->replace_group_member($groupid, $departed, $newmember, $assignmentid);
        $this->clock->set_to($this->start - 1);
        $this->reconcile_scope($scope, 'membership_changed');
        self::assertSame('assignment_pending', $DB->get_field('smoothlingua_meet', 'state', ['id' => $meetingid], MUST_EXIST));
        self::assertSame('open', $DB->get_field('smoothlingua_meetproposal', 'status', $where, MUST_EXIST));

        $this->clock->set_to($this->start);
        $this->reconcile_scope($scope, 'deadline');
        $pending = $this->meeting_state($meetingid);
        self::assertSame('assignment_pending', $pending['time_state']);
        self::assertFalse($pending['historical']);
        self::assertSame($original['proposalid'], $pending['proposalid']);
        $this->assert_original_expiry($original['proposalid']);
        $this->assert_same_reservation($original, $nodeid, $groupid);

        $this->clock->bump(60);
        $replacement = $this->save_joint_goal($nodeid, $groupid);
        $this->reconcile_scope(['kind' => 'assignment', 'id' => $replacement], 'assignment_confirmed');
        $this->assert_promoted($original, $replacement, [$author, $newmember], true);
        $this->assert_original_expiry($original['proposalid']);
        self::assertSame($votes, $this->time_votes($original['proposalid']));
        $this->assert_same_reservation($original, $nodeid, $groupid);
    }

    /** Вторая цель того же нового состава подхватывает уже открытый цикл без сброса ответов. */
    public function test_second_verified_goal_joins_existing_reconfirmation_cycle(): void {
        global $DB;

        [$nodes, $groupid, $assignments, [$author, $departed, $newmember]] = $this->two_joint_goals();
        $original = $this->confirmed($author, $departed, $this->create_command($nodes[0], $assignments[0]));
        $this->attach_goal($author, $original, $nodes[1], $assignments[1]);
        $this->replace_group_member($groupid, $departed, $newmember, $assignments[0]);
        $this->reconcile_scope(['kind' => 'group', 'id' => $groupid], 'membership_changed');

        $first = $this->save_joint_goal($nodes[0], $groupid);
        $this->reconcile_scope(['kind' => 'assignment', 'id' => $first], 'assignment_confirmed');
        $promoted = $this->meeting_state($original['meetingid']);
        self::assertSame('reconfirming', $promoted['time_state']);
        self::assertSame([$nodes[0] => 'active', $nodes[1] => 'pending'], $this->goal_states($promoted));
        $this->applied($author, $this->command('accept_time', $this->versions($promoted)));
        $votes = $this->time_votes($promoted['proposalid']);

        $second = $this->save_joint_goal($nodes[1], $groupid);
        $this->reconcile_scope(['kind' => 'assignment', 'id' => $second], 'assignment_confirmed');
        $current = $this->meeting_state($original['meetingid']);
        self::assertSame([$nodes[0] => 'active', $nodes[1] => 'active'], $this->goal_states($current));
        self::assertSame([$nodes[0] => $first, $nodes[1] => $second], array_column($current['goals'], 'assignmentid', 'nodeid'));
        self::assertSame($promoted['proposalid'], $current['proposalid']);
        self::assertSame($votes, $this->time_votes($current['proposalid']));
        self::assertSame(2, $DB->count_records('smoothlingua_meetproposal', ['meetingid' => $current['meetingid']]));
    }

    /** Снятие одной цели сохраняет вторую, а снятие последней удаляет весь открытый граф. */
    public function test_removed_goals_clear_only_owned_rows_then_delete_the_open_aggregate(): void {
        global $DB;

        [$nodes, , $assignments, [$author, $peer]] = $this->two_joint_goals();
        $original = $this->confirmed($author, $peer, $this->create_command($nodes[0], $assignments[0]));
        $attached = $this->attach_goal($author, $original, $nodes[1], $assignments[1]);
        $cancel = $this->applied($peer, $this->command('request_cancellation', $original));
        $meetingid = $original['meetingid'];
        $scope = ['meetingid' => $meetingid];
        $eventids = array_map('intval', $DB->get_fieldset_select('smoothlingua_meetcal', 'eventid', 'meetingid = ?', [$meetingid]));
        self::assertCount(2, $eventids);

        $this->make_individual($nodes[0]);
        $this->reconcile_scope(['kind' => 'meeting', 'id' => $meetingid], 'assignment_closed');
        $current = $this->meeting_state($meetingid);
        self::assertSame([$nodes[1] => 'active'], $this->goal_states($current));
        self::assertSame([$attached['goalid']], array_column($current['goals'], 'id'));
        self::assertSame($original['proposalid'], $current['proposalid']);
        self::assertTrue($current['cancellation_pending']);
        self::assertSame(2, $DB->count_records('smoothlingua_meetcal', $scope));
        $receipt = $DB->get_record('smoothlingua_meetop', $scope + ['action' => 'create'], '*', MUST_EXIST);
        self::assertNull($receipt->goalid);

        $this->make_individual($nodes[1]);
        $this->reconcile_scope(['kind' => 'meeting', 'id' => $meetingid], 'assignment_closed');
        self::assertNull(reader::state($meetingid, $this->clock->time()));
        $this->assert_no_dependent_rows($original, $cancel['cancelid'], $eventids);
    }

    /** Переиздание со стабильной нодой сохраняет версию, в том числе при временной потере видимости. */
    public function test_republication_and_visibility_preserve_assignment_votes(): void {
        global $DB;

        [$nodeid, , $assignmentid, [$author, $peer]] = $this->joint_goal();
        $original = $this->confirmed($author, $peer, $this->create_command($nodeid, $assignmentid));
        $votes = $this->time_votes($original['proposalid']);
        $scope = ['kind' => 'module', 'id' => $this->cmid];

        $published = $this->publish_assignment_revision([['speech', 'task', null, true, 'Updated speaking title']], 2);
        self::assertSame($nodeid, $published['speech']);
        $this->reconcile_scope($scope, 'source_publication');
        self::assertSame($original['proposalid'], $this->meeting_state($original['meetingid'])['proposalid']);

        $this->setAdminUser();
        set_coursemodule_visible($this->cmid, 0);
        $this->reconcile_scope($scope, 'visibility_changed');
        $state = $this->meeting_state($original['meetingid']);
        self::assertSame([$author, $peer], $state['members']);
        self::assertSame([$assignmentid], array_column($state['goals'], 'assignmentid'));
        self::assertSame('confirmed', $state['time_state']);
        self::assertSame([], $DB->get_records('smoothlingua_meetcal', ['meetingid' => $original['meetingid']]));

        set_coursemodule_visible($this->cmid, 1);
        $this->reconcile_scope($scope, 'visibility_changed');
        self::assertSame($original['proposalid'], $this->meeting_state($original['meetingid'])['proposalid']);
        self::assertSame($votes, $this->time_votes($original['proposalid']));
        self::assertSame(2, $DB->count_records('smoothlingua_meetcal', ['meetingid' => $original['meetingid']]));
    }

    /** Сбой проекции при сверке откатывается, а журнал сохраняет один технический исход. */
    public function test_projection_repair_logs_one_technical_failure_after_rollback(): void {
        global $DB;

        [$nodeid, , $assignmentid, [$author, $peer]] = $this->joint_goal();
        $original = $this->confirmed($author, $peer, $this->create_command($nodeid, $assignmentid));
        $where = ['meetingid' => $original['meetingid']];
        $eventids = $DB->get_fieldset_select('smoothlingua_meetcal', 'eventid', 'meetingid = ?', [$original['meetingid']]);
        self::assertCount(2, $eventids);
        $DB->delete_records('smoothlingua_meetcal', $where);
        $DB->delete_records_list('event', 'id', $eventids);

        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);
        $scope = ['kind' => 'meeting', 'id' => $original['meetingid']];
        $key = bin2hex(random_bytes(16));
        $this->fail_second_calendar_mapping($scope, $key);

        $event = ['component' => 'mod_smoothlingua', 'eventtype' => 'user'];
        self::assertFalse($DB->record_exists('smoothlingua_meetcal', $where));
        self::assertFalse($DB->record_exists('event', $event));
        $this->assert_one_reconcile_failure_log();

        $this->reconcile_scope($scope, 'projection_repair', $key);
        self::assertSame(2, $DB->count_records('smoothlingua_meetcal', $where));
        self::assertSame(2, $DB->count_records('event', $event));
        self::assertSame($original['proposalid'], $this->meeting_state($original['meetingid'])['proposalid']);
        $this->assert_one_reconcile_failure_log();
    }

    /** @return array{list<int>,int,list<int>,list<int>} Две опубликованные цели с одной группой. */
    private function two_joint_goals(): array {
        $this->create_assignment_activity();
        $nodes = array_values($this->publish_assignment_revision([
            ['first', 'task', null, true], ['second', 'task', null, true],
        ]));
        $users = $this->assignment_users(3);
        $groupid = $this->assignment_group(array_slice($users, 0, 2));
        $assignments = [
            $this->save_joint_goal($nodes[0], $groupid),
            $this->save_joint_goal($nodes[1], $groupid),
        ];
        return [$nodes, $groupid, $assignments, $users];
    }

    /** Фиксирует оба согласия и возвращает ID предложения и встречи. */
    private function confirmed(int $author, int $peer, array $create): array {
        $versions = $this->versions($this->applied($author, $create));
        $this->applied($peer, $this->command('accept_time', $versions));
        return $versions;
    }

    /** Сохраняет вторую цель штатной командой присоединения. */
    private function attach_goal(int $userid, array $versions, int $nodeid, int $assignmentid): array {
        $fields = $versions + ['cmid' => $this->cmid, 'nodeid' => $nodeid, 'assignmentid' => $assignmentid];
        return $this->applied($userid, $this->command('attach', $fields));
    }

    /** Меняет реальные группы, затем заставляет владельца назначения зафиксировать точную причину и время. */
    private function replace_group_member(int $groupid, int $departed, int $newmember, int $assignmentid): int {
        global $DB;

        $this->setAdminUser();
        // Тесты выбирают момент сверки встречи после того, как назначение закрыто.
        $events = $this->redirectEvents();
        try {
            self::assertTrue(groups_remove_member($groupid, $departed));
            self::assertTrue(groups_add_member($groupid, $newmember));
        } finally {
            $events->close();
        }
        assignment_reconcile::affected_course($this->courseid, $groupid, null, 0, 10);
        $closed = $DB->get_record('smoothlingua_grpassign', ['id' => $assignmentid], '*', MUST_EXIST);
        self::assertSame('membership_changed', $closed->closereason);
        self::assertNotNull($closed->timeclosed);
        self::assertLessThan($this->start, (int) $closed->timeclosed);
        return (int) $closed->timeclosed;
    }

    /** Ожидание сохраняет место, которое занимал прежний подтверждённый интервал. */
    private function assert_suspended(array $original, int $nodeid, int $groupid, int $assignmentid, int $closedat): void {
        global $DB;

        $meetingid = $original['meetingid'];
        $this->reconcile_scope(['kind' => 'assignment', 'id' => $assignmentid], 'membership_changed');
        $pending = $this->meeting_state($meetingid);
        self::assertSame('assignment_pending', $pending['time_state']);
        self::assertFalse($pending['historical']);
        self::assertSame($original['proposalid'], $pending['proposalid']);
        self::assertSame('superseded', $pending['proposalstatus']);
        self::assertSame($closedat, (int) $pending['proposal']['timeclosed']);
        self::assertSame([$nodeid => 'pending'], $this->goal_states($pending));
        self::assertSame($meetingid, reader::open_target($this->courseid, $this->cmid, $nodeid, $groupid, $this->clock->time()));
        self::assertFalse($DB->record_exists('smoothlingua_meetcal', ['meetingid' => $meetingid]));
    }

    /** Записанный момент истечения совпадает с началом предложения. */
    private function assert_original_expiry(int $proposalid): void {
        global $DB;

        $proposal = $DB->get_record('smoothlingua_meetproposal', ['id' => $proposalid], 'id,status,timeclosed', MUST_EXIST);
        self::assertSame('expired', $proposal->status);
        self::assertSame($this->start, (int) $proposal->timeclosed);
    }

    /** Сверка сохраняет прежнее место цели и исходный ID встречи. */
    private function assert_same_reservation(array $original, int $nodeid, int $groupid): void {
        global $DB;

        $slot = ['courseid' => $this->courseid, 'cmid' => $this->cmid, 'nodeid' => $nodeid, 'groupid' => $groupid];
        self::assertSame($original['goalid'], (int) $DB->get_field('smoothlingua_meetopen', 'goalid', $slot, MUST_EXIST));
        $reserved = reader::open_target($this->courseid, $this->cmid, $nodeid, $groupid, $this->clock->time());
        self::assertSame($original['meetingid'], $reserved);
    }

    /** Новый состав получает прежний интервал и собственный набор ещё не поданных ответов. */
    private function assert_promoted(array $original, int $assignmentid, array $members, bool $elapsed): array {
        $current = $this->meeting_state($original['meetingid']);
        self::assertNotSame($original['proposalid'], $current['proposalid']);
        self::assertSame($elapsed ? 'proposal_expired' : 'reconfirming', $current['time_state']);
        self::assertSame($elapsed ? 'expired' : 'open', $current['proposalstatus']);
        self::assertSame($members, $current['members']);
        self::assertNull($current['proposal']['authorid']);
        self::assertSame('membership_changed', $current['proposal']['reason']);
        self::assertSame($original['proposalid'], (int) $current['proposal']['replacesid']);
        self::assertSame($this->start, (int) $current['proposal']['timestart']);
        self::assertSame(45, (int) $current['proposal']['durationmins']);
        self::assertSame([$assignmentid], array_column($current['goals'], 'assignmentid'));
        self::assertSame(['active'], array_column($current['goals'], 'state'));
        self::assertFalse($current['cancellation_pending']);
        self::assertSame(array_fill_keys($members, null), $this->time_votes($current['proposalid']));
        if ($elapsed) {
            self::assertSame($current['proposal']['timecreated'], $current['proposal']['timeclosed']);
        }
        return $current;
    }

    /** @return array<int,string> Состояния целей по постоянным ID. */
    private function goal_states(array $state): array {
        $goals = array_column($state['goals'], 'state', 'nodeid');
        ksort($goals);
        return $goals;
    }

    /** Снимает подтверждённый совместный режим штатным API преподавателя. */
    private function make_individual(int $nodeid): void {
        $this->setUser($this->teacherid);
        $result = $this->apply_assignment($this->assignment_command($nodeid, 'individual', operation: 'individual'));
        self::assertSame('saved', $result['status']);
    }

    /** Удаление последней привязки удаляет записи именно из проверяемой встречи. */
    private function assert_no_dependent_rows(array $original, int $cancelid, array $eventids): void {
        global $DB;

        foreach (['meetgoal', 'meetproposal', 'meetcancel', 'meetcal', 'meetnotice', 'meetop'] as $table) {
            self::assertFalse($DB->record_exists('smoothlingua_' . $table, ['meetingid' => $original['meetingid']]), $table);
        }
        self::assertFalse($DB->record_exists('smoothlingua_meetopen', ['courseid' => $this->courseid]));
        self::assertSame([], $this->time_votes($original['proposalid']));
        self::assertSame([], $this->cancellation_votes($cancelid));
        foreach ($eventids as $eventid) {
            self::assertFalse($DB->record_exists('event', ['id' => $eventid]));
        }
    }

    /** Временный уникальный индекс отклоняет второе сопоставление одного предложения. */
    private function fail_second_calendar_mapping(array $scope, string $key): void {
        global $DB;

        $manager = $DB->get_manager();
        $table = new xmldb_table('smoothlingua_meetcal');
        $index = new xmldb_index('qafaultproposal', XMLDB_INDEX_UNIQUE, ['proposalid']);
        $manager->add_index($table, $index);
        try {
            $this->reconcile_scope($scope, 'projection_repair', $key);
        } catch (\Exception) {
            // Сбой порции проверяется по откату и записи внешнего наблюдателя.
        } finally {
            $manager->drop_index($table, $index);
        }
    }

    /** Внешний наблюдатель Moodle получает техническое событие после отката. */
    private function assert_one_reconcile_failure_log(): void {
        global $DB;

        $rows = $DB->get_records('logstore_standard_log', ['eventname' => '\\' . meeting_action_failed::class]);
        self::assertCount(1, $rows);
        $details = store::decode_other(reset($rows)->other);
        self::assertSame('reconcile', $details['action']);
        self::assertSame('technical_failure', $details['outcome']);
    }

    /** Запускает ограниченную сверку от имени фонового контекста. */
    private function reconcile_scope(array $scope, string $reason, ?string $key = null): array {
        $this->setAdminUser();
        return reconcile::apply($this->courseid, $scope, $reason, $key ?? bin2hex(random_bytes(16)));
    }

    /** Получает существующее состояние встречи на проверяемую секунду. */
    private function meeting_state(int $meetingid): array {
        $state = reader::state($meetingid, $this->clock->time());
        self::assertNotNull($state);
        return $state;
    }
}
