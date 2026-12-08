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

namespace mod_smoothlingua\event;

use backup;
use backup_controller;
use core\context\module;
use core\user;
use mod_smoothlingua\local\content\identity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use restore_controller;
use stdClass;

/**
 * Проверяет перенос просмотров урока штатным хранилищем событий Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(course_module_viewed::class)]
final class course_module_viewed_test extends \advanced_testcase {
    /** Физический журнал получает события после фиксации транзакции. */
    protected function setUp(): void {
        parent::setUp();
        global $CFG;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);
    }

    /** Проверяет контракт таблицы и имени сопоставления для объекта события. */
    public function test_objectid_mapping(): void {
        self::assertSame(['db' => 'smoothlingua', 'restore' => 'smoothlingua'], course_module_viewed::get_objectid_mapping());
    }

    /** Создаёт опубликованный урок с одной страницей и помещает его в общий раздел средствами Core. */
    private function published_module(stdClass $course): stdClass {
        global $DB;

        $sourceid = 'View-01';
        $lessonid = $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $course->id, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $contentid = $DB->insert_record('smoothlingua_content', [
            'lessonid' => $lessonid, 'version' => 1, 'formatversion' => '1.0', 'renderformat' => 'multifill',
            'title' => 'Viewed lesson', 'linecount' => 1, 'sourcecreatedat' => '2026-01-01T12:00:00Z', 'status' => 'published',
        ]);
        $DB->insert_record('smoothlingua_page', [
            'contentid' => $contentid, 'sourceid' => 'page', 'sourcekey' => hash('sha256', 'page'), 'sortindex' => 0,
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $lessonid]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $lessonid, 'name' => 'Viewed lesson', 'intro' => '',
            'introformat' => FORMAT_HTML, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $cmid = add_course_module((object) [
            'course' => $course->id, 'instance' => $instanceid,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($course, $cmid, 0, null, 'smoothlingua');
        return get_coursemodule_from_id('smoothlingua', $cmid, $course->id, false, MUST_EXIST);
    }

    /** Отправляет событие с теми же контекстом и объектом, что и страница просмотра. */
    private function record_view(int $cmid, int $instanceid, stdClass $viewer): void {
        $this->setUser($viewer);
        course_module_viewed::create(['context' => module::instance($cmid), 'objectid' => $instanceid])->trigger();
        $this->setAdminUser();
    }

    /** @return list<course_module_viewed> Просмотры всего курса в порядке регистрации. */
    private function views(int $courseid): array {
        $store = get_log_manager()->get_readers()['logstore_standard'];
        return array_values($store->get_events_select(
            'courseid = ? AND eventname = ?', [$courseid, '\\' . course_module_viewed::class], 'id ASC', 0, 0,
        ));
    }

    /** Распаковывает нативный MBZ до удаления исходного элемента. */
    private function backup_course(int $courseid, int $cmid, int $targetid): string {
        $controller = new backup_controller(
            backup::TYPE_1COURSE, $courseid, backup::FORMAT_MOODLE, backup::INTERACTIVE_NO, backup::MODE_GENERAL, get_admin()->id,
        );
        try {
            $plan = $controller->get_plan();
            $plan->get_setting('users')->set_value(true);
            $plan->get_setting('smoothlingua_' . $cmid . '_userinfo')->set_value(true);
            $plan->get_setting('logs')->set_value(true);
            $controller->execute_plan();
            $archive = $controller->get_results()['backup_destination'];
            self::assertInstanceOf(\stored_file::class, $archive);
            $directory = restore_controller::get_tempdir_name($targetid, get_admin()->id);
            self::assertNotFalse($archive->extract_to_pathname(
                get_file_packer('application/vnd.moodle.backup'), make_backup_temp_directory($directory),
            ));
            return $directory;
        } finally {
            $controller->destroy();
        }
    }

    /** Выполняет штатное восстановление в пустой курс и находит фактически созданный CM. */
    private function restore_course(string $directory, int $courseid, bool $logs): \cm_info {
        $controller = new restore_controller(
            $directory, $courseid, backup::INTERACTIVE_NO, backup::MODE_GENERAL, get_admin()->id, backup::TARGET_EXISTING_ADDING,
        );
        try {
            $plan = $controller->get_plan();
            $plan->get_setting('users')->set_value(true);
            $plan->get_setting('logs')->set_value($logs);
            $controller->execute_precheck();
            self::assertEmpty($controller->get_precheck_results()['errors'] ?? []);
            $controller->execute_plan();
        } finally {
            $controller->destroy();
        }
        $modules = get_fast_modinfo($courseid)->get_instances_of('smoothlingua');
        self::assertCount(1, $modules);
        return reset($modules);
    }

    /** @return array<string,array{bool}> Нативная настройка переноса журналов. */
    public static function log_settings(): array {
        return ['restore with logs' => [true], 'restore without logs' => [false]];
    }

    /** Проверяет архивные события до первого просмотра восстановленного урока. */
    #[DataProvider('log_settings')]
    public function test_native_log_restore(bool $logs): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $source = $generator->create_course();
        $target = $generator->create_course();
        $cm = $this->published_module($source);
        $student = $generator->create_user();
        $former = $generator->create_user();
        foreach ([$student, $former] as $viewer) {
            $generator->enrol_user($viewer->id, $source->id, 'student');
            $this->record_view((int) $cm->id, (int) $cm->instance, $viewer);
        }
        $sourceviews = $this->views((int) $source->id);
        self::assertSame([(int) $student->id, (int) $former->id], array_map(
            static fn(course_module_viewed $event): int => (int) $event->userid, $sourceviews,
        ));

        // Журнал сохраняет просмотр отчисленного студента, а текущие зачисления его больше не включают.
        $manual = $DB->get_record('enrol', ['enrol' => 'manual', 'courseid' => $source->id], '*', MUST_EXIST);
        enrol_get_plugin('manual')->unenrol_user($manual, $former->id);
        $directory = $this->backup_course((int) $source->id, (int) $cm->id, (int) $target->id);
        $logfile = make_backup_temp_directory($directory) . '/activities/smoothlingua_' . $cm->id . '/logstores.xml';
        $xml = simplexml_load_file($logfile);
        self::assertInstanceOf(\SimpleXMLElement::class, $xml);
        $viewers = $xml->xpath('//logstore_standard_log[eventname="\\' . course_module_viewed::class . '"]/userid');
        self::assertEqualsCanonicalizing([(int) $student->id, (int) $former->id], array_map('intval', $viewers));
        \core_courseformat\formatactions::cm((int) $source->id)->delete((int) $cm->id);

        // Исходный ID занят переименованной записью. Штатный Restore создаёт студента из архива под новым ID.
        user::update_user((object) ['id' => $student->id, 'username' => 'renamedviewer', 'email' => 'renamed@example.invalid']);
        $restored = $this->restore_course($directory, (int) $target->id, $logs);
        $mapped = user::get_user_by_username($student->username, '*', null, MUST_EXIST);
        self::assertNotSame((int) $student->id, (int) $mapped->id);
        self::assertSame($student->email, $mapped->email);
        self::assertNotSame((int) $cm->instance, (int) $restored->instance);
        self::assertNotSame((int) $cm->id, (int) $restored->id);
        $targetviews = $this->views((int) $target->id);
        if (!$logs) {
            self::assertSame([], $targetviews);
            $this->record_view((int) $restored->id, (int) $restored->instance, $mapped);
            self::assertCount(1, $this->views((int) $target->id));
            return;
        }
        self::assertCount(1, $targetviews);
        $this->assert_restored_view($targetviews[0], $sourceviews[0], $restored, (int) $mapped->id);
    }

    /** Проверяет неизменность времени и все адресные поля до первого нового просмотра. */
    private function assert_restored_view(
        course_module_viewed $event,
        course_module_viewed $original,
        \cm_info $restored,
        int $userid,
    ): void {
        self::assertSame((int) $original->timecreated, (int) $event->timecreated);
        self::assertSame($userid, (int) $event->userid);
        self::assertSame((int) $restored->instance, (int) $event->objectid);
        self::assertSame((int) $restored->course, (int) $event->courseid);
        self::assertSame((int) $restored->id, (int) $event->contextinstanceid);
        self::assertSame((int) module::instance($restored->id)->id, (int) $event->contextid);
        self::assertNotSame((int) $original->contextid, (int) $event->contextid);
        self::assertSame('/mod/smoothlingua/view.php?id=' . $restored->id, $event->get_url()->out_as_local_url(false));
    }
}
