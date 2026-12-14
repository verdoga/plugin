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

namespace mod_smoothlingua\event;

use advanced_testcase;
use backup;
use backup_controller;
use core\context\course;
use core\context\module;
use core\event\base;
use core_courseformat\formatactions;
use mod_smoothlingua\local\assignment\assignment_fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use restore_controller;
use stored_file;

require_once(__DIR__ . '/../local/assignment/assignment_fixture.php');

/**
 * Проверяет сопоставление журнала заданий при штатном восстановлении Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(assignment_settings_changed::class)]
#[CoversClass(group_assignment_closed::class)]
#[CoversClass(role_cycle_completed::class)]
#[CoversClass(role_pass_advanced::class)]
#[CoversClass(role_swap_confirmed::class)]
#[CoversClass(peer_rule_changed::class)]
final class assignment_log_restore_test extends advanced_testcase {
    use assignment_fixture;

    /** @var array<class-string<base>,string> Таблицы объектов событий модуля. */
    private const array OBJECT_TABLES = [
        assignment_settings_changed::class => 'smoothlingua_groupcfg',
        group_assignment_closed::class => 'smoothlingua_grpassign',
        role_cycle_completed::class => 'smoothlingua_grpassign',
        role_pass_advanced::class => 'smoothlingua_grpassign',
        role_swap_confirmed::class => 'smoothlingua_grpassign',
    ];

    /** Moodle получает имена таблиц и соответствующие ключи Restore API. */
    public function test_declarations_match_restore_identifiers(): void {
        foreach (self::OBJECT_TABLES as $event => $table) {
            self::assertSame(['db' => $table, 'restore' => $table], $event::get_objectid_mapping(), $event);
            self::assertSame([
                'nodeid' => ['db' => 'smoothlingua_node', 'restore' => 'smoothlingua_node'],
            ], $event::get_other_mapping(), $event);
        }
        self::assertSame([
            'groupid' => ['db' => 'groups', 'restore' => 'group'],
            'scopeid' => base::NOT_MAPPED,
        ], peer_rule_changed::get_other_mapping());
    }

    /** Штатные журналы используют новые ID и открывают правила восстановленного курса. */
    public function test_logs_reference_restored_assignment_records(): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $this->create_assignment_activity();
        $targetid = (int) $this->getDataGenerator()->create_course()->id;
        $nodeid = $this->publish_assignment_revision([['speaking', 'task', null, true]])['speaking'];
        $groupid = $this->assignment_group($this->assignment_users(2));
        $saved = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$groupid]));
        self::assertSame('saved', $saved['status']);
        $assignmentid = (int) $saved['bindings'][0]['assignmentid'];
        $cfgid = (int) $DB->get_field('smoothlingua_groupcfg', 'id', ['nodeid' => $nodeid], MUST_EXIST);
        $this->record_assignment_logs($nodeid, $groupid, $cfgid, $assignmentid);

        $this->setAdminUser();
        $directory = $this->backup_course_logs($targetid);
        formatactions::cm($this->courseid)->delete($this->cmid);
        $restored = $this->restore_course_logs($directory, $targetid);
        $lessonid = (int) $DB->get_field('smoothlingua', 'lessonid', ['id' => $restored->instance], MUST_EXIST);
        $newnodeid = (int) $DB->get_field('smoothlingua_node', 'id', ['lessonid' => $lessonid], MUST_EXIST);
        $newcfgid = (int) $DB->get_field('smoothlingua_groupcfg', 'id', ['nodeid' => $newnodeid], MUST_EXIST);
        $assignment = $DB->get_record('smoothlingua_grpassign', ['cfgid' => $newcfgid], 'id, groupid', MUST_EXIST);
        self::assertNotSame($nodeid, $newnodeid);
        self::assertNotSame($cfgid, $newcfgid);
        self::assertNotSame($assignmentid, (int) $assignment->id);
        self::assertNotSame($groupid, (int) $assignment->groupid);
        $this->assert_restored_logs($restored, $newnodeid, $newcfgid, (int) $assignment->id, (int) $assignment->groupid);
        self::assertDebuggingNotCalled();
    }

    /** Записывает по одному событию каждого типа с ID полного учебного графа. */
    private function record_assignment_logs(int $nodeid, int $groupid, int $cfgid, int $assignmentid): void {
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);
        $context = module::instance($this->cmid);
        foreach (self::OBJECT_TABLES as $event => $table) {
            $event::create([
                'context' => $context,
                'objectid' => $table === 'smoothlingua_groupcfg' ? $cfgid : $assignmentid,
                'other' => ['nodeid' => $nodeid],
            ])->trigger();
        }
        $event = peer_rule_changed::create([
            'context' => course::instance($this->courseid),
            'other' => ['scopekind' => 'node', 'scopeid' => $nodeid, 'groupid' => $groupid, 'action' => 'add'],
        ]);
        self::assertSame((string) $nodeid, (string) $event->get_url()->get_param('scopeid'));
        $event->trigger();
    }

    /** Создаёт нативный MBZ с пользователями, учебным графом и журналами. */
    private function backup_course_logs(int $targetid): string {
        $controller = new backup_controller(
            backup::TYPE_1COURSE, $this->courseid, backup::FORMAT_MOODLE, backup::INTERACTIVE_NO,
            backup::MODE_GENERAL, get_admin()->id,
        );
        try {
            $plan = $controller->get_plan();
            $plan->get_setting('users')->set_value(true);
            $plan->get_setting('smoothlingua_' . $this->cmid . '_userinfo')->set_value(true);
            $plan->get_setting('logs')->set_value(true);
            $controller->execute_plan();
            $archive = $controller->get_results()['backup_destination'];
            self::assertInstanceOf(stored_file::class, $archive);
            $directory = restore_controller::get_tempdir_name($targetid, get_admin()->id);
            self::assertNotFalse($archive->extract_to_pathname(
                get_file_packer('application/vnd.moodle.backup'), make_backup_temp_directory($directory),
            ));
            return $directory;
        } finally {
            $controller->destroy();
        }
    }

    /** Восстанавливает журнал тем же планом, что используется в интерфейсе Moodle. */
    private function restore_course_logs(string $directory, int $targetid): \cm_info {
        $controller = new restore_controller(
            $directory, $targetid, backup::INTERACTIVE_NO, backup::MODE_GENERAL, get_admin()->id,
            backup::TARGET_EXISTING_ADDING,
        );
        try {
            $plan = $controller->get_plan();
            $plan->get_setting('users')->set_value(true);
            $plan->get_setting('logs')->set_value(true);
            $controller->execute_precheck();
            self::assertEmpty($controller->get_precheck_results()['errors'] ?? []);
            $controller->execute_plan();
        } finally {
            $controller->destroy();
        }
        $modules = get_fast_modinfo($targetid)->get_instances_of('smoothlingua');
        self::assertCount(1, $modules);
        return reset($modules);
    }

    /** Сверяет ссылки журнала с конкретными записями нового курса. */
    private function assert_restored_logs(\cm_info $cm, int $nodeid, int $cfgid, int $assignmentid, int $groupid): void {
        $store = get_log_manager()->get_readers()['logstore_standard'];
        foreach (self::OBJECT_TABLES as $event => $table) {
            $logs = $store->get_events_select('courseid = ? AND eventname = ?', [$cm->course, '\\' . $event], 'id ASC', 0, 0);
            self::assertCount(1, $logs, $event);
            $log = reset($logs);
            self::assertSame((int) $cm->id, (int) $log->contextinstanceid);
            self::assertSame($table === 'smoothlingua_groupcfg' ? $cfgid : $assignmentid, (int) $log->objectid, $event);
            self::assertSame($nodeid, (int) $log->other['nodeid'], $event);
        }
        $logs = $store->get_events_select(
            'courseid = ? AND eventname = ?', [$cm->course, '\\' . peer_rule_changed::class], 'id ASC', 0, 0,
        );
        self::assertCount(1, $logs);
        $log = reset($logs);
        self::assertSame($groupid, (int) $log->other['groupid']);
        self::assertSame(base::NOT_MAPPED, (int) $log->other['scopeid']);
        self::assertSame('/mod/smoothlingua/peerassignments.php?id=' . $cm->course, $log->get_url()->out_as_local_url(false));
    }
}
