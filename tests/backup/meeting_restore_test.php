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

namespace mod_smoothlingua\backup;

use advanced_testcase;
use backup;
use backup_controller;
use core_courseformat\formatactions;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\meeting\lifecycle_fixture;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use restore_controller;
use stored_file;
use tool_recyclebin\course_bin;

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once(__DIR__ . '/../local/meeting/lifecycle_fixture.php');

/**
 * Проверяет границу архива Moodle между обычным уроком и локальными встречами.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class meeting_restore_test extends advanced_testcase {
    use lifecycle_fixture;

    /** @return array<string,array{bool}> Режимы переноса пользователей и данных. */
    public static function backup_options(): array {
        return ['с пользовательскими данными' => [true], 'без пользовательских данных' => [false]];
    }

    /**
     * Архив сохраняет урок, а восстановленная копия начинает планирование без истории исходной встречи.
     *
     * @param bool $userinfo Включить данные пользователей в архив.
     */
    #[DataProvider('backup_options')]
    public function test_native_course_backup_and_restore_exclude_meeting_graph(bool $userinfo): void {
        global $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $source = $this->prepare_meeting_assignment();
        $meeting = $this->confirm_meeting($source);
        $this->meeting_command($source['members'][0], 'request_cancellation', [
            'meetingid' => $meeting['meetingid'], 'proposalid' => $meeting['proposalid'],
        ]);
        $sourceevents = $this->meeting_events($meeting['meetingid']);
        self::assertCount(2, $sourceevents);
        $counts = [];
        $sourcerows = $this->meeting_rows($meeting['meetingid']);
        foreach ($sourcerows as $table => $ids) {
            self::assertNotEmpty($ids, $table);
            $counts[$table] = $DB->count_records($table);
        }

        $this->setAdminUser();
        $archive = $this->backup_course($userinfo);
        $sourcekey = $this->free_archived_lesson_identity();
        $targetid = (int) $this->getDataGenerator()->create_course(['format' => 'topics'])->id;
        $this->restore_course($archive, $targetid, $meeting);
        foreach ($counts as $table => $count) {
            self::assertSame($count, $DB->count_records($table), $table);
        }
        self::assertSame($sourceevents, $this->meeting_events($meeting['meetingid']));
        foreach ($this->meeting_rows($meeting['meetingid']) as $table => $ids) {
            self::assertEqualsCanonicalizing($sourcerows[$table], $ids, $table);
        }

        $lesson = $DB->get_record('smoothlingua', ['course' => $targetid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('smoothlingua', $lesson->id, $targetid, false, MUST_EXIST);
        self::assertTrue($DB->record_exists('smoothlingua_lesson', ['id' => $lesson->lessonid, 'sourcekey' => $sourcekey]));
        $nodeid = (int) $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $lesson->lessonid, 'sourcekey' => hash('sha256', 'speaking'),
        ], MUST_EXIST);
        self::assertNotSame($source['nodeid'], $nodeid);
        self::assertNotEquals($this->cmid, $cm->id);
        self::assertFalse($DB->record_exists('smoothlingua_meet', ['courseid' => $targetid]));
        if ($userinfo) {
            $this->plan_restored_meeting($targetid, (int) $cm->id, $nodeid, $source, $sourceevents);
        }
    }

    /** @return string Ключ архива, освобождённый для восстановления на общей тестовой БД. */
    private function free_archived_lesson_identity(): string {
        global $DB;

        $archivedkey = $DB->get_field('smoothlingua_lesson', 'sourcekey', ['id' => $this->lessonid], MUST_EXIST);
        // Имитируем разные сайты Moodle: модель запрещает повтор глобального исходного ID урока.
        $retainedsource = 'Retained-source-' . $this->lessonid;
        $DB->update_record('smoothlingua_lesson', [
            'id' => $this->lessonid, 'sourceid' => $retainedsource, 'sourcekey' => identity::lesson_key($retainedsource),
        ]);
        return $archivedkey;
    }

    /** Корзина возвращает урок с новым CM, после чего участники заново договариваются о времени. */
    public function test_recycle_bin_restores_lesson_without_its_meeting(): void {
        global $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('coursebinenable', 1, 'tool_recyclebin');
        set_config('backup_auto_activities', 1, 'backup');
        set_config('backup_auto_users', 1, 'backup');

        $source = $this->prepare_meeting_assignment();
        $meeting = $this->confirm_meeting($source);
        $events = $this->meeting_events($meeting['meetingid']);
        self::assertCount(2, $events);
        $rows = $this->meeting_rows($meeting['meetingid']);
        $this->setAdminUser();
        formatactions::cm($this->courseid)->delete($this->cmid);
        $this->assert_meeting_erased($rows);

        $bin = new course_bin($this->courseid);
        $items = $bin->get_items();
        self::assertCount(1, $items);
        $bin->restore_item(reset($items));
        self::assertSame([], $bin->get_items());
        $this->assert_meeting_erased($rows);
        self::assertFalse($DB->record_exists('smoothlingua_meet', ['courseid' => $this->courseid]));

        $lesson = $DB->get_record('smoothlingua', ['course' => $this->courseid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('smoothlingua', $lesson->id, $this->courseid, false, MUST_EXIST);
        $nodeid = (int) $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $lesson->lessonid, 'sourcekey' => hash('sha256', 'speaking'),
        ], MUST_EXIST);
        self::assertNotEquals($this->cmid, $cm->id);
        $this->plan_restored_meeting($this->courseid, (int) $cm->id, $nodeid, $source, $events);
    }

    /** Выполняет штатный план и сохраняет архив после закрытия экземпляра контроллера. */
    private function backup_course(bool $userinfo): stored_file {
        global $USER;

        $backup = new backup_controller(
            backup::TYPE_1COURSE,
            $this->courseid,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
        );
        try {
            $plan = $backup->get_plan();
            $plan->get_setting('users')->set_value($userinfo);
            $plan->get_setting('groups')->set_value(true);
            $setting = $plan->get_setting("smoothlingua_{$this->cmid}_userinfo");
            if ($userinfo) {
                $setting->set_value(true);
            }
            self::assertSame($userinfo, (bool) $setting->get_value());
            $backup->execute_plan();
            $archive = $backup->get_results()['backup_destination'];
            self::assertInstanceOf(stored_file::class, $archive);
            return get_file_storage()->create_file_from_storedfile([
                'contextid' => \core\context\user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
                'itemid' => file_get_unused_draft_itemid(), 'filepath' => '/', 'filename' => 'meeting-lifecycle.mbz',
            ], $archive);
        } finally {
            $backup->destroy();
        }
    }

    /** Проверяет содержимое MBZ перед запуском отдельного плана восстановления Moodle. */
    private function restore_course(stored_file $archive, int $targetid, array $meeting): void {
        global $USER;

        $tempdir = restore_controller::get_tempdir_name($targetid, $USER->id);
        $path = make_backup_temp_directory($tempdir);
        self::assertNotFalse($archive->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $path));
        $this->assert_archive_excludes_meeting($path, $meeting);
        $restore = new restore_controller(
            $tempdir,
            $targetid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_EXISTING_ADDING,
        );
        try {
            $restore->execute_precheck();
            self::assertArrayNotHasKey('errors', $restore->get_precheck_results());
            $restore->execute_plan();
        } finally {
            $restore->destroy();
        }
    }

    /** Проверяет XML урока и исключает данные встречи и личного календаря из всей копии. */
    private function assert_archive_excludes_meeting(string $path, array $meeting): void {
        $activityxml = $path . "/activities/smoothlingua_{$this->cmid}/smoothlingua.xml";
        self::assertFileExists($activityxml);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'xml') {
                continue;
            }
            $xml = file_get_contents($file->getPathname());
            self::assertIsString($xml);
            self::assertStringNotContainsString($meeting['operationkey'], $xml, $file->getFilename());
            self::assertStringNotContainsString("<timestart>{$meeting['timestart']}</timestart>", $xml, $file->getFilename());
            self::assertDoesNotMatchRegularExpression('/<\/?(?:smoothlingua_)?meet\w*(?:\s|>)/i', $xml, $file->getFilename());
        }
    }

    /** Подтверждает новое назначение и независимые личные события в восстановленной копии. */
    private function plan_restored_meeting(int $courseid, int $cmid, int $nodeid, array $source, array $sourceevents): void {
        global $DB;

        $groupname = $DB->get_field('groups', 'name', ['id' => $source['groupid']], MUST_EXIST);
        $groupid = (int) $DB->get_field('groups', 'id', ['courseid' => $courseid, 'name' => $groupname], MUST_EXIST);
        $this->courseid = $courseid;
        $this->cmid = $cmid;
        $assignmentid = $this->save_meeting_assignment($nodeid, $groupid);
        $fresh = $this->confirm_meeting(compact('nodeid', 'groupid', 'assignmentid') + ['members' => $source['members']]);
        $freshids = $this->meeting_events($fresh['meetingid']);
        self::assertCount(2, $freshids);
        self::assertSame([], array_intersect($sourceevents, $freshids));
        self::assertTrue($DB->record_exists('smoothlingua_meet', ['id' => $fresh['meetingid'], 'courseid' => $courseid]));
    }
}
