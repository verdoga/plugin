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

namespace mod_smoothlingua\backup;

use backup;
use backup_controller;
use base_setting;
use core\context\course;
use core\context\module;
use core\exception\moodle_exception;
use core_courseformat\formatactions;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\identity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SimpleXMLElement;
use stdClass;
use stored_file;
use tool_recyclebin\course_bin;

/**
 * Проверки обнаружения, области снимка и времени владения нативным планом Backup.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\backup_smoothlingua_activity_task::class)]
final class backup_activity_task_test extends \advanced_testcase {
    /** @var int Курс тестовых уроков. */
    private int $courseid;

    /** Обёртка PHPUnit не должна откладывать нативные postcommit-события или DDL Backup. */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        $this->courseid = (int) $this->getDataGenerator()->create_course(['format' => 'topics', 'numsections' => 1])->id;
    }

    /** Создаёт собственные строки компонента и помещает скрытый CM в обычный раздел через Course API. */
    private function activity(string $sourceid): stdClass {
        global $DB;
        $lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $instanceid = (int) $DB->insert_record('smoothlingua', [
            'course' => $this->courseid, 'lessonid' => $lessonid, 'name' => $sourceid,
            'intro' => 'Private introduction', 'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 2,
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $this->courseid, 'instance' => $instanceid, 'visible' => 0,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        $sectionid = (int) course_add_cm_to_section($this->courseid, $cmid, 1);
        module::instance($cmid);
        return (object) compact('cmid', 'instanceid', 'lessonid', 'sectionid', 'sourceid');
    }

    /** Создаёт текущую публикацию, пережившую очистку журнала. */
    private function publish(stdClass $activity): int {
        global $DB;
        $contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $activity->lessonid, 'importlessonid' => null, 'version' => 2, 'formatversion' => '1.0',
            'renderformat' => 'multifill', 'title' => 'Published revision', 'linecount' => 1,
            'sourcecreatedat' => '2026-01-02T00:00:00Z', 'status' => 'published',
        ]);
        $DB->insert_record('smoothlingua_page', [
            'contentid' => $contentid, 'sourceid' => 'page', 'sourcekey' => hash('sha256', 'page'), 'sortindex' => 0,
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $activity->lessonid]);
        return $contentid;
    }

    /** Имитирует подтверждённое состояние failed-add после уборки дерева и до нативного удаления CM. */
    private function pending_owner(stdClass $activity): int {
        global $DB;
        $importid = (int) $DB->insert_record('smoothlingua_import', [
            'courseid' => $this->courseid, 'userid' => get_admin()->id, 'mode' => 'add', 'phase' => 'cleaning',
            'status' => 'queued', 'terminaltarget' => 'failed', 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'staged.zip', 'zipbytes' => 37, 'timecreated' => 1, 'timemodified' => 2,
        ]);
        $pieceid = $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $importid, 'phase' => 'cleanstagecm', 'status' => 'queued', 'sortindex' => 1, 'timemodified' => 2,
        ]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $pieceid, ['id' => $importid]);
        $scopeid = $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $importid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
        ]);
        return (int) $DB->insert_record('smoothlingua_imp_lesson', [
            'importid' => $importid, 'planscopeid' => $scopeid, 'lessonid' => $activity->lessonid,
            'cmid' => $activity->cmid, 'sourceid' => $activity->sourceid, 'sourcekey' => identity::lesson_key($activity->sourceid),
            'entryname' => 'staged.json', 'title' => 'Staged title', 'version' => 1, 'linecount' => 1,
            'sourcecreatedat' => '2026-01-01T00:00:00Z', 'sortindex' => 0, 'status' => 'publishing', 'createdcm' => 1,
            'expectedversion' => null, 'timeprepared' => 2, 'timepublished' => null,
        ]);
    }

    /** Использует нативную фабрику задач и имя активности из реестра Moodle. */
    private function controller(string $type, int $id, int $mode = backup::MODE_GENERAL): backup_controller {
        return new backup_controller($type, $id, backup::FORMAT_MOODLE, backup::INTERACTIVE_NO, $mode, (int) get_admin()->id);
    }

    /** Извлекает только файл данного CM из готового MBZ. */
    private function archived_module(stored_file $archive, int $cmid): SimpleXMLElement {
        $directory = make_request_directory();
        $path = "activities/smoothlingua_{$cmid}/smoothlingua.xml";
        get_file_packer('application/vnd.moodle.backup')->extract_to_pathname($archive, $directory, [$path]);
        $this->assertFileExists("$directory/$path");
        $xml = simplexml_load_file("$directory/$path", SimpleXMLElement::class, LIBXML_NONET);
        $this->assertInstanceOf(SimpleXMLElement::class, $xml);
        $this->assertSame((string) $cmid, (string) $xml['moduleid']);
        $this->assertCount(1, $xml->smoothlingua);
        return $xml->smoothlingua;
    }

    /** Проверяет доступность общего course lock через публичную точку входа импортёра. */
    private function course_available(): bool {
        $lock = deletion_fence::lock_course($this->courseid, 0, 60);
        if ($lock === false) {
            return false;
        }
        $lock->release();
        return true;
    }

    /** Планы с включённым опубликованным уроком и исключённым служебным CM. */
    public static function grouped_plans(): array {
        return ['весь курс' => ['course'], 'один раздел' => ['section']];
    }

    /** Даже скрытый опубликованный урок сохраняет общие зависимости Moodle и попадает в архив. */
    #[DataProvider('grouped_plans')]
    public function test_native_selection_and_shared_course_lock(string $type): void {
        $published = $this->activity('Published');
        $second = $this->activity('Second');
        $staged = $this->activity('Staged');
        $this->publish($published);
        $this->publish($second);
        $this->pending_owner($staged);
        $this->assertTrue((bool) plugin_supports('mod', 'smoothlingua', FEATURE_BACKUP_MOODLE2));
        $id = $type === backup::TYPE_1COURSE ? $this->courseid : $published->sectionid;
        $controller = $this->controller($type, $id);
        try {
            $plan = $controller->get_plan();
            $prefix = 'smoothlingua_' . $published->cmid . '_';
            $included = $plan->get_setting($prefix . 'included');
            $userinfo = $plan->get_setting($prefix . 'userinfo');
            $this->assertTrue((bool) $included->get_value());
            $this->assertArrayHasKey($userinfo->get_name(), $included->get_dependencies());
            $this->assertArrayHasKey($userinfo->get_name(), $plan->get_setting('users')->get_dependencies());
            $this->assertArrayHasKey($included->get_name(), $plan->get_setting('activities')->get_dependencies());
            $section = $plan->get_setting('section_' . $published->sectionid . '_included');
            $this->assertArrayHasKey($included->get_name(), $section->get_dependencies());
            $excluded = $plan->get_setting('smoothlingua_' . $staged->cmid . '_included');
            $this->assertFalse((bool) $excluded->get_value());
            $this->assertSame(base_setting::LOCKED_BY_CONFIG, $excluded->get_status());
            $userinfo->set_value(false);
            $copy = backup_controller::load_controller($controller->get_backupid());
            try {
                $controller->execute_plan();
            } finally {
                $copy->destroy();
            }
            $this->assertFalse($this->course_available(), 'Уничтожение копии освободило курс исходного плана');
            $archive = $controller->get_results()['backup_destination'];
            $module = $this->archived_module($archive, $published->cmid);
            $this->assertSame('published', (string) $module->state);
            $this->assertSame('0', (string) $module->historyincluded);
            $this->assertSame('published', (string) $this->archived_module($archive, $second->cmid)->state);
            $entries = get_file_packer('application/vnd.moodle.backup')->list_files($archive);
            $path = "activities/smoothlingua_{$staged->cmid}/smoothlingua.xml";
            $this->assertNotContains($path, array_column($entries, 'pathname'));
        } finally {
            $controller->destroy();
        }
        $this->assertTrue($this->course_available());
    }

    /** Выбор пользователя и глобальное отключение activities должны действовать даже после повреждения урока. */
    #[DataProvider('native_exclusions')]
    public function test_native_skip_does_not_read_snapshot(string $choice): void {
        global $DB;
        $activity = $this->activity('Excluded by user');
        $this->publish($activity);
        $controller = $this->controller(backup::TYPE_1COURSE, $this->courseid);
        try {
            $plan = $controller->get_plan();
            $name = $choice === 'all' ? 'activities' : 'smoothlingua_' . $activity->cmid . '_included';
            $plan->get_setting($name)->set_value(false);
            $DB->set_field('smoothlingua_lesson', 'currentcontentid', null, ['id' => $activity->lessonid]);
            $controller->execute_plan();
            $archive = $controller->get_results()['backup_destination'];
            $entries = get_file_packer('application/vnd.moodle.backup')->list_files($archive);
            $paths = array_column($entries, 'pathname');
            $this->assertContains('moodle_backup.xml', $paths);
            $this->assertNotContains("activities/smoothlingua_{$activity->cmid}/smoothlingua.xml", $paths);
            $this->assertTrue($this->course_available());
        } finally {
            $controller->destroy();
        }
    }

    /** Другой контроллер того же курса не получает handle завершившего план, пока владелец ещё жив. */
    public function test_second_controller_cannot_borrow_manual_plan_lock(): void {
        $first = $this->activity('First plan');
        $second = $this->activity('Second plan');
        $this->publish($first);
        $this->publish($second);
        $owner = $this->controller(backup::TYPE_1ACTIVITY, $first->cmid);
        try {
            $owner->execute_plan();
            $competitor = $this->controller(backup::TYPE_1ACTIVITY, $second->cmid);
            try {
                $competitor->execute_plan();
                $this->fail('Второй backupid получил блокировку первого');
            } catch (moodle_exception $e) {
                $this->assertSame('importdefer_lock', $e->errorcode);
            } finally {
                $this->close_failed_plan($competitor);
            }
            $this->assertFalse($this->course_available());
        } finally {
            $owner->destroy();
        }
        $this->assertTrue($this->course_available());
    }

    /** Только ссылки на собственный view и индекс курса получают нативные маркеры архива. */
    public function test_discovered_task_encodes_only_local_module_links(): void {
        global $CFG;
        $activity = $this->activity('Links');
        $this->publish($activity);
        $controller = $this->controller(backup::TYPE_1ACTIVITY, $activity->cmid);
        try {
            $tasks = array_filter($controller->get_plan()->get_tasks(),
                static fn ($task): bool => $task instanceof \backup_smoothlingua_activity_task);
            $this->assertCount(1, $tasks);
            $foreign = 'https://other.invalid/mod/smoothlingua/view.php?id=17';
            $local = $CFG->wwwroot . '/mod/smoothlingua/';
            $html = "<p>{$local}view.php?id=25 {$local}index.php?id=31 $foreign @@PLUGINFILE@@/note.txt</p>";
            $expected = '<p>$@SMOOTHLINGUAVIEWBYID*25@$ $@SMOOTHLINGUAINDEX*31@$ ' . $foreign . ' @@PLUGINFILE@@/note.txt</p>';
            $task = reset($tasks);
            $this->assertSame($expected, $task::encode_content_links($html));
        } finally {
            $controller->destroy();
        }
    }

    /** Штатные способы исключить урок в плане курса. */
    public static function native_exclusions(): array {
        return ['весь курс без активностей' => ['all'], 'ручной выбор одной активности' => ['one']];
    }

    /** Флаг удаления создаёт штатная фоновая операция Course API. */
    public function test_single_activity_still_archives_published_revision_after_native_async_mark(): void {
        global $DB;
        set_config('coursebinenable', 1, 'tool_recyclebin');
        $activity = $this->activity('Hidden published');
        $contentid = $this->publish($activity);
        formatactions::cm($this->courseid)->delete($activity->cmid, true);
        $this->assertSame(1, (int) $DB->get_field('course_modules', 'deletioninprogress', ['id' => $activity->cmid], MUST_EXIST));
        $controller = $this->controller(backup::TYPE_1ACTIVITY, $activity->cmid);
        try {
            $controller->execute_plan();
            $module = $this->archived_module($controller->get_results()['backup_destination'], $activity->cmid);
            $this->assertSame('published', (string) $module->state);
            $this->assertSame((string) $contentid, (string) $module->lesson->content['id']);
        } finally {
            $controller->destroy();
        }
    }

    /** Неполные состояния, которые обычный Backup обязан различать от публикации. */
    public static function rejected_activities(): array {
        return [
            'ручной с настоящим владельцем' => ['pending', false],
            'автоматический без удаления' => ['pending', true],
            'нет владельца' => ['missing', false],
            'план уже публиковался' => ['previous', false],
            'чужая ревизия' => ['foreign', false],
        ];
    }

    /** Ошибка штатного контроллера сохраняет CM и снимает собственную блокировку до destroy. */
    #[DataProvider('rejected_activities')]
    public function test_separate_activity_rejects_unproven_snapshot(string $state, bool $automated): void {
        global $DB;
        $activity = $this->activity('Unready');
        if (in_array($state, ['pending', 'previous'], true)) {
            $planid = $this->pending_owner($activity);
            if ($state === 'previous') {
                $DB->set_field('smoothlingua_imp_lesson', 'timepublished', 3, ['id' => $planid]);
            }
        } else if ($state === 'foreign') {
            $contentid = $this->publish($this->activity('Foreign'));
            $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $activity->lessonid]);
        }
        $mode = $automated ? backup::MODE_AUTOMATED : backup::MODE_GENERAL;
        $controller = $this->controller(backup::TYPE_1ACTIVITY, $activity->cmid, $mode);
        try {
            $controller->execute_plan();
            $this->fail('Получен архив неподтверждённой активности');
        } catch (moodle_exception $e) {
            $this->assertSame('backupinvalidsnapshot', $e->errorcode);
            $this->assertTrue($this->course_available());
            $this->assertArrayNotHasKey('backup_destination', $controller->get_results());
            $this->assertTrue($DB->record_exists('smoothlingua', [
                'id' => $activity->instanceid, 'lessonid' => $activity->lessonid,
            ]));
        } finally {
            $this->close_failed_plan($controller);
        }
    }

    /** У обычного скрытого урока отсутствие ревизии без текущего владельца add не разрешает пропустить его. */
    public function test_damaged_hidden_lesson_cannot_be_excluded_as_pending(): void {
        global $DB;
        $activity = $this->activity('Previous publication');
        $planid = $this->pending_owner($activity);
        $DB->set_field('smoothlingua_imp_lesson', 'timepublished', 3, ['id' => $planid]);
        $controller = $this->controller(backup::TYPE_1COURSE, $this->courseid);
        try {
            $included = $controller->get_plan()->get_setting('smoothlingua_' . $activity->cmid . '_included');
            $this->assertTrue((bool) $included->get_value());
            $controller->execute_plan();
            $this->fail('Повреждённый урок принят как завершённая уборка');
        } catch (moodle_exception $e) {
            $this->assertSame('backupinvalidsnapshot', $e->errorcode);
        } finally {
            $this->close_failed_plan($controller);
        }
    }

    /** При пропаже доказательства после выбора курс не должен получить тихо неполный архив. */
    public function test_excluded_stage_is_revalidated_at_execution(): void {
        global $DB;
        $activity = $this->activity('Changed');
        $planid = $this->pending_owner($activity);
        $controller = $this->controller(backup::TYPE_1COURSE, $this->courseid);
        try {
            $setting = $controller->get_plan()->get_setting('smoothlingua_' . $activity->cmid . '_included');
            $this->assertFalse((bool) $setting->get_value());
            $DB->set_field('smoothlingua_imp_lesson', 'createdcm', 0, ['id' => $planid]);
            $controller->execute_plan();
            $this->fail('Скрытый CM пропущен по устаревшему плану');
        } catch (moodle_exception $e) {
            $this->assertContains($e->errorcode, ['backupinvalidsnapshot', 'importdefer_lock']);
            $this->assertTrue($this->course_available());
        } finally {
            $this->close_failed_plan($controller);
        }
    }

    /** Проверяемые состояния двух различных штатных попыток удаления. */
    public static function service_states(): array {
        return ['первая уборка' => ['pending_add'], 'повтор после callback' => ['delete_retry']];
    }

    /** Маркер разрешён только внутри настоящего удаления и не содержит сведений об уроке. */
    #[DataProvider('service_states')]
    public function test_recyclebin_records_only_service_marker(string $state): void {
        global $DB;
        set_config('coursebinenable', 1, 'tool_recyclebin');
        set_config('backup_auto_activities', 1, 'backup');
        $activity = $this->activity('Service fixture');
        if ($state === 'pending_add') {
            $this->pending_owner($activity);
        } else {
            $DB->set_field('smoothlingua', 'deletioncmid', $activity->cmid, ['id' => $activity->instanceid]);
        }
        formatactions::cm($this->courseid)->delete($activity->cmid);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $activity->cmid]));
        $items = (new course_bin($this->courseid))->get_items();
        $this->assertCount(1, $items);
        $files = get_file_storage()->get_area_files(course::instance($this->courseid)->id, 'tool_recyclebin',
            TOOL_RECYCLEBIN_COURSE_BIN_FILEAREA, reset($items)->id, 'id', false);
        $this->assertCount(1, $files);
        $module = $this->archived_module(reset($files), $activity->cmid);
        $this->assertSame((string) $activity->instanceid, (string) $module['id']);
        $this->assertSame($state, (string) $module->state);
        $this->assertSame('1', (string) $module->archiveversion);
        $this->assertSame('0', (string) $module->historyincluded);
        $this->assertEqualsCanonicalizing(['state', 'archiveversion', 'historyincluded'], array_keys((array) $module->children()));
        $this->assertTrue($this->course_available());
    }

    /** Ошибка финальной нативной задачи сохраняет файловую ссылку под lock до уничтожения контроллера. */
    public function test_foreign_final_failure_retains_source_until_owner_destroy(): void {
        $activity = $this->activity('Final task');
        $this->publish($activity);
        $storage = get_file_storage();
        $file = $storage->create_file_from_string([
            'contextid' => module::instance($activity->cmid)->id, 'component' => 'mod_smoothlingua',
            'filearea' => 'intro', 'itemid' => 0, 'filepath' => '/', 'filename' => 'note.txt',
        ], 'original bytes');
        $owner = $this->controller(backup::TYPE_1ACTIVITY, $activity->cmid);
        $owner->set_progress(new final_task_interruption());
        try {
            $owner->execute_plan();
            $this->fail('Финальный шаг не был прерван');
        } catch (\RuntimeException $e) {
            $this->assertSame('final_task', $e->getMessage());
            $this->assertFalse($this->course_available());
            $this->assertSame('original bytes', $storage->get_file_by_id($file->get_id())->get_content());
            $this->assertArrayNotHasKey('backup_destination', $owner->get_results());
        } finally {
            $this->close_failed_plan($owner);
        }
        $this->assertTrue($this->course_available());
    }

    /** Освобождает нативные временные объекты прерванного тестового плана. */
    private function close_failed_plan(backup_controller $controller): void {
        $backupid = $controller->get_backupid();
        $controller->destroy();
        \backup_controller_dbops::drop_backup_ids_temp_table($backupid);
        \backup_helper::delete_backup_dir($backupid);
    }
}

/**
 * Сериализуемый наблюдатель прогресса для отказа между activity task и упаковкой Core.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class final_task_interruption extends \core\progress\base {
    /** Останавливает настоящий контроллер после исполнения всех модульных задач. */
    protected function update_progress(): void {
        if ($this->is_in_progress_section() && $this->get_current_description() === 'final_task') {
            throw new \RuntimeException('final_task');
        }
    }
}
