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

namespace mod_smoothlingua\local\assignment;

use core\event\manager as event_manager;
use core\exception\required_capability_exception;
use core\plugin_manager;
use core_courseformat\formatactions;
use mod_smoothlingua\event\assignment_settings_changed;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/assignment_fixture.php');

/**
 * Проверяет настройку режимов и составов через курсовой сервис.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(config::class)]
#[CoversClass(groups::class)]
#[CoversClass(targets::class)]
final class config_test extends \advanced_testcase {
    use assignment_fixture;

    /** Начинает каждый сценарий с обычным редактирующим преподавателем. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /** Ручное сохранение индивидуального режима оставляет след и не меняет соседнюю цель. */
    public function test_default_and_explicit_individual_modes(): void {
        global $DB;

        $this->create_assignment_activity();
        $nodes = $this->publish_assignment_revision([
            ['speaking', 'task', null, true], ['second', 'task', null, true], ['ordinary', 'task', null],
        ]);
        $speaking = $nodes['speaking'];
        $row = $this->assignment_row($speaking);
        self::assertSame('speaking', $row['kind']);
        self::assertSame('default_individual', $row['state']);
        self::assertFalse($row['explicit']);
        $mode = $DB->get_record('smoothlingua_speaking', ['nodeid' => $speaking], '*', MUST_EXIST);
        self::assertSame('individual', $mode->mode);
        self::assertNull($mode->assignedby);
        self::assertNull($mode->timeassigned);

        $result = $this->apply_assignment($this->assignment_command($speaking, 'individual', operation: 'individual'));
        self::assertSame('saved', $result['status']);
        $mode = $DB->get_record('smoothlingua_speaking', ['nodeid' => $speaking], '*', MUST_EXIST);
        self::assertSame($this->teacherid, (int) $mode->assignedby);
        self::assertGreaterThan(0, (int) $mode->timeassigned);
        self::assertSame('explicit_individual', $this->assignment_row($speaking)['state']);
        self::assertSame('default_individual', $this->assignment_row($nodes['second'])['state']);
        self::assertSame(2, config::list_targets($this->courseid, $this->teacherid, [], 0, 100)['total']);
    }

    /** Совместное ожидание требует самостоятельного согласия выбранной строки. */
    public function test_waiting_requires_explicit_confirmation(): void {
        global $DB;

        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        $command = $this->assignment_command($nodeid, 'pair');
        [$preview] = array_values(config::preview($this->courseid, $this->teacherid, [$command]));
        self::assertTrue($preview['requireswait']);
        self::assertSame('default_individual', $this->assignment_row($nodeid)['state']);

        $result = $this->apply_assignment(array_replace($command, ['waitconfirmed' => true]));
        self::assertSame('saved', $result['status']);
        self::assertSame('waiting', $this->assignment_row($nodeid)['state']);
        self::assertSame('pair', $this->assignment_row($nodeid)['mode']);
        self::assertFalse($DB->record_exists('smoothlingua_grpassign', []));
    }

    /** Для трёх ветвей сохраняется только группа из трёх активных учащихся. */
    public function test_variants_require_exact_branch_count(): void {
        $this->create_assignment_activity();
        $nodeids = $this->publish_assignment_revision([
            ['block', 'variants', null], ['one', 'variant', 'block'], ['two', 'variant', 'block'],
            ['nested', 'task', 'two', true], ['three', 'variant', 'block'],
        ]);
        $users = $this->assignment_users(4);
        $pair = $this->assignment_group(array_slice($users, 0, 2));
        $trio = $this->assignment_group(array_slice($users, 0, 3));
        $four = $this->assignment_group($users);

        $row = $this->assignment_row($nodeids['block']);
        self::assertSame([$nodeids['one'], $nodeids['two'], $nodeids['three']], array_column($row['branches'], 'nodeid'));
        self::assertSame([$nodeids['nested']], array_column($row['branches'][1]['speaking'], 'nodeid'));
        self::assertSame(1, config::list_targets($this->courseid, $this->teacherid, [], 0, 100)['total']);
        $command = $this->assignment_command($nodeids['block'], 'group', [$pair, $trio, $four]);
        [$preview] = array_values(config::preview($this->courseid, $this->teacherid, [$command]));
        self::assertSame([$trio], $preview['add']);
        $result = $this->apply_assignment($command);
        self::assertSame('saved', $result['status']);
        self::assertSame([$trio], array_column($result['bindings'], 'groupid'));
    }

    /** Повтор подтверждения сохраняет снимок ролей, постановки и число событий. */
    public function test_successful_apply_replays_without_new_roles_or_event(): void {
        global $DB;

        $this->preventResetByRollback();
        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        $groupid = $this->assignment_group($this->assignment_users(2));
        $command = $this->assignment_command($nodeid, 'pair', [$groupid], true);
        $confirmation = $this->confirmation_rows([$command]);
        $events = $this->redirectEvents();
        try {
            [$first] = array_values(config::apply($this->courseid, $this->teacherid, $confirmation));
            self::assertSame('saved', $first['status']);
            $where = ['assignmentid' => $first['bindings'][0]['assignmentid']];
            $roles = $DB->get_records('smoothlingua_grprole', $where, 'roleindex ASC');
            $taskcount = $DB->count_records('task_adhoc');
            [$repeat] = array_values(config::apply($this->courseid, $this->teacherid, $confirmation));
            self::assertSame('unchanged', $repeat['status']);
            self::assertSame($first['bindings'], $repeat['bindings']);
            self::assertEquals($roles, $DB->get_records('smoothlingua_grprole', $where, 'roleindex ASC'));
            self::assertSame($taskcount, $DB->count_records('task_adhoc'));
            self::assertSame(1, count(array_filter(
                $events->get_events(),
                static fn($event): bool => $event instanceof assignment_settings_changed,
            )));
        } finally {
            $events->close();
        }
    }

    /** Изменение состава одной строки оставляет вторую строку того же подтверждения применимой. */
    public function test_bulk_apply_rejects_only_stale_target(): void {
        $this->create_assignment_activity();
        $nodes = $this->publish_assignment_revision([['first', 'task', null, true], ['second', 'task', null, true]]);
        [$one, $two, $replacement] = $this->assignment_users(3);
        $group = $this->assignment_group([$one, $two]);
        $differentgroup = $this->assignment_group([$one, $replacement]);
        $commands = [
            $this->assignment_command($nodes['first'], 'pair', [$group]),
            $this->assignment_command($nodes['second'], 'pair', [$differentgroup]),
        ];
        $confirmation = $this->confirmation_rows($commands);
        self::assertTrue(groups_remove_member($group, $two));
        self::assertTrue(groups_add_member($group, $replacement));

        $results = array_column(config::apply($this->courseid, $this->teacherid, $confirmation), null, 'nodeid');
        self::assertSame('stale', $results[$nodes['first']]['status']);
        self::assertSame('stale_settings', $results[$nodes['first']]['reason']);
        self::assertSame('default_individual', $this->assignment_row($nodes['first'])['state']);
        self::assertSame('saved', $results[$nodes['second']]['status']);
        self::assertSame('assigned', $this->assignment_row($nodes['second'])['state']);
    }

    /** Ранее подтверждённое снятие не закрывает связь, которую после preview добавил другой преподаватель. */
    public function test_bulk_apply_preserves_binding_added_by_another_manager(): void {
        global $DB, $SESSION;

        $this->preventResetByRollback();
        $this->create_assignment_activity();
        $nodes = $this->publish_assignment_revision([['first', 'task', null, true], ['second', 'task', null, true]]);
        [$one, $two, $three] = $this->assignment_users(3);
        $initialgroup = $this->assignment_group([$one, $two]);
        $addedgroup = $this->assignment_group([$one, $three]);
        $initial = $this->apply_assignment($this->assignment_command($nodes['first'], 'pair', [$initialgroup]));
        $confirmation = $this->confirmation_rows([
            $this->assignment_command($nodes['first'], 'individual', operation: 'individual'),
            $this->assignment_command($nodes['second'], 'pair', [$initialgroup]),
        ]);
        $tokens = $SESSION->smoothlingua_assignment_tokens;
        $secret = $SESSION->smoothlingua_assignment_secret;
        $generator = $this->getDataGenerator();
        $other = $generator->create_user();
        $generator->enrol_user($other->id, $this->courseid, 'editingteacher');
        $this->setUser($other);
        $targets = config::list_targets($this->courseid, (int) $other->id, [], 0, 100);
        $first = array_column($targets['rows'], null, 'nodeid')[$nodes['first']];
        [$preview] = config::preview($this->courseid, (int) $other->id, [[
            'nodeid' => $nodes['first'], 'expected' => $first['expected'],
            'mode' => 'pair', 'operation' => 'add', 'groupids' => [$addedgroup],
        ]]);
        [$added] = config::apply($this->courseid, (int) $other->id, [$preview]);
        self::assertSame('saved', $added['status']);
        $bindings = array_column($added['bindings'], 'assignmentid', 'groupid');
        self::assertSame($initial['bindings'][0]['assignmentid'], $bindings[$initialgroup]);

        $this->setUser($this->teacherid);
        $SESSION->smoothlingua_assignment_tokens = $tokens;
        $SESSION->smoothlingua_assignment_secret = $secret;
        $outcomes = config::apply($this->courseid, $this->teacherid, $confirmation);
        self::assertSame(['stale', 'saved'], array_column($outcomes, 'status'));
        self::assertSame('stale_settings', $outcomes[0]['reason']);
        self::assertSame($bindings, array_column($this->assignment_row($nodes['first'])['bindings'], 'assignmentid', 'groupid'));
        foreach ($bindings as $id) {
            self::assertNull($DB->get_field('smoothlingua_grpassign', 'timeclosed', ['id' => $id], MUST_EXIST));
        }
    }

    /** Эффективный NOGROUPS запрещает совместную команду даже при согласии на ожидание. */
    public function test_moodle_no_groups_before_and_after_preview(): void {
        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        $groupid = $this->assignment_group($this->assignment_users(2));
        $command = $this->assignment_command($nodeid, 'pair', [$groupid], waitconfirmed: true);
        $confirmation = $this->confirmation_rows([$command]);
        formatactions::cm($this->courseid)->set_groupmode($this->cmid, NOGROUPS);

        [$stale] = array_values(config::apply($this->courseid, $this->teacherid, $confirmation));
        self::assertSame('stale', $stale['status']);
        self::assertSame('stale_settings', $stale['reason']);
        $row = $this->assignment_row($nodeid);
        self::assertSame(NOGROUPS, $row['groupmode']);
        self::assertSame(['individual'], $row['allowedmodes']);
        self::assertSame([], $row['eligiblegroups']);
        $fresh = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$groupid], waitconfirmed: true));
        self::assertSame('skipped', $fresh['status']);
        self::assertSame('moodle_no_groups', $fresh['reason']);
        self::assertSame('default_individual', $this->assignment_row($nodeid)['state']);
    }

    /** Отказ обязательной очереди откатывает создание связи и речевой настройки. */
    public function test_failed_queue_rolls_back_entire_row(): void {
        global $DB;

        $this->preventResetByRollback();
        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        $groupid = $this->assignment_group($this->assignment_users(2));
        $confirmation = $this->confirmation_rows([$this->assignment_command($nodeid, 'pair', [$groupid], true)]);
        $plugin = plugin_manager::instance()->get_plugin_info('mod_smoothlingua');
        $deprecatedtype = $plugin->deprecatedtype;
        $plugin->deprecatedtype = true;
        try {
            [$failed] = array_values(config::apply($this->courseid, $this->teacherid, $confirmation));
        } finally {
            $plugin->deprecatedtype = $deprecatedtype;
        }
        self::assertSame('failed', $failed['status']);
        self::assertSame('technical_failure', $failed['reason']);
        foreach (['groupcfg', 'groupbind', 'grpassign', 'grprole', 'grppass'] as $table) {
            self::assertFalse($DB->record_exists('smoothlingua_' . $table, []), $table);
        }
        self::assertSame('default_individual', $this->assignment_row($nodeid)['state']);
    }

    /** Ошибка необязательного чтения после фиксации не меняет итог записи. */
    public function test_committed_row_remains_saved_if_result_projection_fails(): void {
        global $DB;

        $this->preventResetByRollback();
        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        $groupid = $this->assignment_group($this->assignment_users(2));
        $confirmation = $this->confirmation_rows([$this->assignment_command($nodeid, 'pair', [$groupid])]);
        $lesson = $DB->get_record('smoothlingua_lesson', ['id' => $this->lessonid], 'id,sourcekey', MUST_EXIST);
        $observed = 0;
        event_manager::phpunit_replace_observers([[
            'eventname' => assignment_settings_changed::class,
            'internal' => false,
            'callback' => static function () use ($DB, $lesson, &$observed): void {
                ++$observed;
                $DB->set_field('smoothlingua_lesson', 'sourcekey', str_repeat('0', 64), ['id' => $lesson->id]);
            },
        ]]);
        try {
            [$result] = config::apply($this->courseid, $this->teacherid, $confirmation);
            self::assertSame(1, $observed);
            self::assertSame('saved', $result['status']);
            self::assertSame('', $result['expected']);
            self::assertSame([], $result['bindings']);
            self::assertTrue($DB->record_exists('smoothlingua_groupbind', ['groupid' => $groupid]));
            $DB->set_field('smoothlingua_lesson', 'sourcekey', $lesson->sourcekey, ['id' => $lesson->id]);
            [$repeat] = config::apply($this->courseid, $this->teacherid, $confirmation);
            self::assertSame('unchanged', $repeat['status']);
            self::assertSame(1, $observed);
        } finally {
            event_manager::phpunit_reset();
            event_manager::phpunit_reset();
        }
    }

    /** Зачисление и доступ к видимому уроку не заменяют право настройки курса. */
    public function test_student_cannot_list_course_configuration(): void {
        $this->create_assignment_activity();
        $this->publish_assignment_revision([['speak', 'task', null, true]]);
        [$student] = $this->assignment_users(1);
        $this->setUser($student);

        $this->expectException(required_capability_exception::class);
        config::list_targets($this->courseid, $student, [], 0, 100);
    }

    /** Добавление своего состава сохраняет скрытую связь, а замена её отклоняется. */
    public function test_hidden_binding_survives_scoped_add_and_blocks_replacement(): void {
        global $DB;

        $this->create_assignment_activity(SEPARATEGROUPS);
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        [$first, $second, $third] = $this->assignment_users(3);
        $hidden = $this->assignment_group([$first, $second]);
        $visible = $this->assignment_group([$first, $third, $this->teacherid]);
        $initial = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$hidden]));
        self::assertSame('saved', $initial['status']);
        $hiddenid = $initial['bindings'][0]['assignmentid'];

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $this->assignment_cm()->context->id, true);
        $this->setUser($this->teacherid);
        self::assertSame([], $this->assignment_row($nodeid)['bindings']);
        $added = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$visible], operation: 'add'));
        self::assertSame('saved', $added['status']);
        self::assertSame([$visible], array_column($added['bindings'], 'groupid'));

        $replacement = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$visible]));
        self::assertSame('denied', $replacement['status']);
        self::assertSame('hidden_bindings', $replacement['reason']);
        self::assertNotContains($hidden, array_column($replacement['bindings'], 'groupid'));
        self::assertSame($hiddenid, (int) $DB->get_field(
            'smoothlingua_groupbind', 'assignmentid', ['groupid' => $hidden], MUST_EXIST,
        ));
    }

    /** Устаревший скрытый состав сохраняется, но не отменяет согласие на ожидание. */
    public function test_removing_last_usable_binding_requires_wait_consent(): void {
        global $DB;

        $this->create_assignment_activity(SEPARATEGROUPS);
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        [$first, $second, $third, $fourth] = $this->assignment_users(4);
        $hidden = $this->assignment_group([$first, $second]);
        $visible = $this->assignment_group([$first, $third, $this->teacherid]);
        $initial = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$hidden, $visible]));
        self::assertSame('saved', $initial['status']);
        $bindings = array_column($initial['bindings'], 'assignmentid', 'groupid');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $this->assignment_cm()->context->id, true);
        $this->setUser($this->teacherid);
        $command = $this->assignment_command($nodeid, 'pair', [$visible], operation: 'remove');
        [$preview] = config::preview($this->courseid, $this->teacherid, [$command]);
        self::assertSame('ready', $preview['status']);
        self::assertFalse($preview['requireswait']);

        self::assertTrue(groups_remove_member($hidden, $second));
        self::assertTrue(groups_add_member($hidden, $fourth));
        [$stale] = config::apply($this->courseid, $this->teacherid, [[
            'nodeid' => $nodeid, 'confirmtoken' => $preview['confirmtoken'],
        ]]);
        self::assertSame('stale', $stale['status']);
        self::assertSame([$visible], array_column($stale['bindings'], 'groupid'));
        foreach ($bindings as $groupid => $assignmentid) {
            self::assertSame($assignmentid, (int) $DB->get_field(
                'smoothlingua_groupbind', 'assignmentid', ['groupid' => $groupid], MUST_EXIST,
            ));
        }

        [$waiting] = config::preview($this->courseid, $this->teacherid, [$command]);
        self::assertSame('skipped', $waiting['status']);
        self::assertSame('wait_confirmation_required', $waiting['reason']);
        self::assertTrue($waiting['requireswait']);
        self::assertSame([$visible], $waiting['remove']);
        self::assertSame([], $waiting['add']);
        self::assertSame([], $waiting['keep']);
        self::assertSame([], $waiting['rejected']);
        $saved = $this->apply_assignment(array_replace($command, ['waitconfirmed' => true]));
        self::assertSame('saved', $saved['status']);
        self::assertSame([], $saved['bindings']);
        self::assertFalse($DB->record_exists('smoothlingua_groupbind', ['groupid' => $visible]));
        self::assertSame($bindings[$hidden], (int) $DB->get_field(
            'smoothlingua_groupbind', 'assignmentid', ['groupid' => $hidden], MUST_EXIST,
        ));
    }

    /** Группировка ограничивает каталог, а приостановленное зачисление исключается из состава. */
    public function test_grouping_participation_and_active_enrolment_limit_candidates(): void {
        global $DB;

        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        [$first, $second, $suspended] = $this->assignment_users(3);
        $included = $this->assignment_group([$first, $suspended, $second]);
        $outside = $this->assignment_group([$first, $second]);
        $inactive = $this->assignment_group([$first, $second], ['participation' => false]);
        $generator = $this->getDataGenerator();
        $grouping = $generator->create_grouping(['courseid' => $this->courseid]);
        groups_assign_grouping($grouping->id, $included);
        groups_assign_grouping($grouping->id, $inactive);
        $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $this->cmid]);
        rebuild_course_cache($this->courseid, true);
        self::assertTrue($generator->enrol_user(
            $suspended, $this->courseid, 'student', status: ENROL_USER_SUSPENDED,
        ));

        $cm = $this->assignment_cm();
        $visible = array_column(groups::visible_groups($cm, $this->teacherid), 'id');
        self::assertContains($included, $visible);
        self::assertNotContains($outside, $visible);
        self::assertNotContains($inactive, $visible);
        self::assertSame([$first, $second], groups::eligible_members($cm->context, $included));
        $result = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$included]));
        self::assertSame('saved', $result['status']);
    }

    /** Состав использует точный интервал Moodle для каждого пользователя, в том числе при пересечении зачислений. */
    public function test_assignment_members_match_exact_active_enrolments(): void {
        global $DB;

        $this->create_assignment_activity();
        $this->publish_assignment_revision([['speak', 'task', null, true]]);
        $users = $this->assignment_users(8);
        [$started, $ended, $future, $unlimited, $suspended, $overlap, $disabled, $account] = $users;
        $groupid = $this->assignment_group([...$users, $this->teacherid]);
        $cm = $this->assignment_cm();
        $manual = enrol_get_plugin('manual');
        $self = enrol_get_plugin('self');
        $instance = $DB->get_record('enrol', ['courseid' => $this->courseid, 'enrol' => 'manual'], '*', MUST_EXIST);
        $anotherid = $self->add_instance($cm->get_course(), ['status' => ENROL_INSTANCE_ENABLED]);
        $another = $DB->get_record('enrol', ['id' => $anotherid], '*', MUST_EXIST);
        $disabledid = $self->add_instance($cm->get_course(), ['status' => ENROL_INSTANCE_DISABLED]);
        $disabledinstance = $DB->get_record('enrol', ['id' => $disabledid], '*', MUST_EXIST);
        $now = time();
        $manual->update_user_enrol($instance, $started, timestart: $now, timeend: $now + 600);
        $manual->update_user_enrol($instance, $ended, timestart: $now - 600, timeend: $now);
        $manual->update_user_enrol($instance, $future, timestart: $now + 600);
        $manual->update_user_enrol($instance, $suspended, status: ENROL_USER_SUSPENDED);
        $manual->update_user_enrol($instance, $overlap, timestart: $now - 600, timeend: $now + 600);
        $self->enrol_user($another, $overlap, timestart: $now - 30, timeend: $now + 900);
        $manual->update_user_enrol($instance, $disabled, status: ENROL_USER_SUSPENDED);
        $self->enrol_user($disabledinstance, $disabled);
        $DB->set_field('user', 'suspended', 1, ['id' => $account]);

        $expected = array_values(array_filter(
            array_diff($users, [$account]),
            fn(int $userid): bool => enrol_get_enrolment_end($this->courseid, $userid) !== false,
        ));
        self::assertSame([$started, $unlimited, $overlap], $expected);
        self::assertSame($expected, groups::assignment_members($cm, $groupid));
        formatactions::cm($this->courseid)->set_groupmode($this->cmid, NOGROUPS);
        self::assertSame([], groups::assignment_members($this->assignment_cm(), $groupid));
    }

    /** Групповая команда без совместного режима не может удалить существующую связь. */
    public function test_group_operation_requires_a_joint_mode(): void {
        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        $groupid = $this->assignment_group($this->assignment_users(2));
        $configured = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$groupid]));
        self::assertSame('saved', $configured['status']);
        $command = $this->assignment_command($nodeid, 'individual', [$groupid], operation: 'remove');
        $missingmode = $command;
        unset($missingmode['mode']);

        $results = config::preview($this->courseid, $this->teacherid, [$command, $missingmode]);
        self::assertSame(['skipped', 'skipped'], array_column($results, 'status'));
        self::assertSame($configured['bindings'], $this->assignment_row($nodeid)['bindings']);
    }

    /** Сохраняет только поля, которые отправляет форма подтверждения. */
    private function confirmation_rows(array $commands): array {
        $preview = config::preview($this->courseid, $this->teacherid, $commands);
        return array_map(static fn(array $row): array => [
            'nodeid' => $row['nodeid'], 'confirmtoken' => $row['confirmtoken'],
        ], $preview);
    }
}
