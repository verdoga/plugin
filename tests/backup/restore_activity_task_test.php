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
use core\context;
use core\context\course;
use core\context\module;
use core\context\system;
use core\context\user;
use core\exception\moodle_exception;
use core_courseformat\formatactions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use restore_controller;
use restore_dbops;
use stdClass;
use stored_file;
use tool_recyclebin\course_bin;

/**
 * Проверки атомарности задачи восстановления через контроллер Moodle.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\restore_smoothlingua_activity_task::class)]
final class restore_activity_task_test extends \advanced_testcase {
    /** Содержимое обычного вложения для проверки целостности и доступности после повтора. */
    private const string MEDIA = "Read the passage aloud.\n";

    /** Каждый сценарий использует реальные границы транзакций и отдельный набор данных. */
    protected function setUp(): void {
        parent::setUp();
        global $CFG;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
    }

    /** @return array<string,array{string}> Независимые нарушения заголовка свежего архива. */
    public static function archive_header_errors(): array {
        return [
            'отсутствует версия архива' => ['missingversion'],
            'архив v1' => ['v1'],
            'архив v2' => ['v2'],
            'архив v3' => ['v3'],
            'архив v4' => ['v4'],
            'неизвестная версия архива' => ['unknownversion'],
            'неизвестный формат ревизии' => ['unknownrenderformat'],
        ];
    }

    /** Повреждённый заголовок отклоняется до записи графа и чтения вложений. */
    #[DataProvider('archive_header_errors')]
    public function test_invalid_archive_header_rejects_before_restoring_payload(string $damage): void {
        $source = $this->lesson();
        $archive = $this->backup($source);
        $target = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $before = $this->state((int) $target->id);
        $controller = $this->controller($archive, (int) $target->id, damage: $damage);
        $probe = $this->observe($controller, $source);

        try {
            $this->assert_rejection($controller, 'restoreinvalidarchive');
            self::assertFalse($probe->started);
            self::assertSame($before, $this->state((int) $target->id));
            self::assertSame(self::MEDIA, $this->asset($source->cmid, $source->assetid)->get_content());
        } finally {
            $this->finish_failed_restore($controller);
        }
    }

    /** Живой источник допускает восстановление в другой курс. Повтор в той же цели отклоняется. */
    public function test_only_destination_owner_rejects_restore_before_module_info(): void {
        global $DB;

        $source = $this->lesson();
        $archive = $this->backup($source);
        $target = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $revision = $DB->get_record('smoothlingua_content', ['id' => $source->contentid], '*', MUST_EXIST);
        $this->assert_retry_restores_media($archive, (int) $target->id, $source->key);
        $before = $this->state((int) $target->id);
        $pending = $this->controller($archive, (int) $target->id, droptemptables: true);
        $pendingid = $pending->get_restoreid();
        $pending->destroy();
        $controller = $this->controller($archive, (int) $target->id);
        $probe = $this->observe($controller, $source);

        try {
            $this->assert_rejection($controller, 'restoreidentityconflict');
            self::assertFalse($probe->started);
            self::assertSame($before, $this->state((int) $target->id));
            $retained = $DB->get_record('smoothlingua_content', ['id' => $source->contentid], '*', MUST_EXIST);
            self::assertEquals($revision, $retained);
            self::assertSame(self::MEDIA, $this->asset($source->cmid, $source->assetid)->get_content());
            $this->assert_controller_status($pendingid, (int) $target->id, backup::STATUS_AWAITING);
        } finally {
            $this->finish_failed_restore($controller);
        }
    }

    /** Первый нативный delete после stagecm даёт архив с отказом до module_info. */
    public function test_unpublished_bin_item_creates_no_empty_lesson(): void {
        global $DB;

        set_config('coursebinenable', 1, 'tool_recyclebin');
        set_config('backup_auto_activities', 1, 'backup');
        $source = $this->lesson(false);
        $owner = $DB->get_record('smoothlingua_imp_lesson', [
            'cmid' => $source->cmid, 'sourcekey' => $source->key,
        ], 'id,importid,lessonid,sourcekey', MUST_EXIST);
        formatactions::cm($source->courseid)->delete($source->cmid);
        $bin = new course_bin($source->courseid);
        $items = $bin->get_items();
        self::assertCount(1, $items);
        $item = reset($items);
        $contextid = course::instance($source->courseid)->id;
        $files = get_file_storage()->get_area_files(
            $contextid, 'tool_recyclebin', TOOL_RECYCLEBIN_COURSE_BIN_FILEAREA, $item->id, 'id', false,
        );
        self::assertCount(1, $files);
        $archive = reset($files);
        $before = $this->state($source->courseid);
        $controller = $this->controller($archive, $source->courseid, backup::MODE_AUTOMATED);
        $probe = $this->observe($controller, $source);
        try {
            $this->assert_rejection($controller, 'restorenonpublished');
            self::assertFalse($probe->started);
            self::assertSame($before, $this->state($source->courseid));
            $this->assert_unpublished_reservation($source->courseid, $owner);
        } finally {
            $this->finish_failed_restore($controller);
        }

        // Повтор именно через владельца записи проверяет, потребляет ли корзина свой архив при отказе.
        try {
            $bin->restore_item($item);
            self::fail('Корзина восстановила неопубликованный урок.');
        } catch (moodle_exception $exception) {
            self::assertSame('mod_smoothlingua', $exception->module);
            self::assertSame('restorenonpublished', $exception->errorcode);
        } finally {
            if ($DB->get_manager()->table_exists('backup_ids_temp')) {
                $restoreid = $DB->get_field('backup_ids_temp', 'backupid', [
                    'itemname' => 'course', 'itemid' => $source->courseid,
                ], MUST_EXIST);
                \restore_controller_dbops::drop_restore_temp_tables($restoreid);
            }
        }
        self::assertSame($before, $this->state($source->courseid));
        $this->assert_unpublished_reservation($source->courseid, $owner);
        self::assertArrayHasKey($item->id, $bin->get_items());
        $retained = get_file_storage()->get_file_by_id($archive->get_id());
        self::assertInstanceOf(stored_file::class, $retained);
        self::assertSame($archive->get_contenthash(), $retained->get_contenthash());
    }

    /** До cleanreserve прежний план удерживает пустую идентичность без активности в курсе. */
    private function assert_unpublished_reservation(int $courseid, stdClass $owner): void {
        global $DB;

        self::assertTrue($DB->record_exists('smoothlingua_imp_lesson', (array) $owner + ['cmid' => null]));
        self::assertTrue($DB->record_exists('smoothlingua_lesson', [
            'id' => $owner->lessonid, 'courseid' => $courseid, 'sourcekey' => $owner->sourcekey, 'currentcontentid' => null,
        ]));
        self::assertCount(0, get_fast_modinfo($courseid)->get_instances_of('smoothlingua'));
    }

    /** @return array<string,array{string}> Дефекты копии и нативный архив без обязательных байтов. */
    public static function file_errors(): array {
        return [
            'изменён автор при сохранённых байтах' => ['author'],
            'повреждены байты при прежнем размере' => ['bytes'],
            'нативная опция files выключена' => ['omitted'],
        ];
    }

    /** Проверяет отказы для обязательного файла, чья опись или содержимое изменилось. */
    #[DataProvider('file_errors')]
    public function test_file_mismatch_rejected_before_target_creation(string $field): void {
        global $USER;

        $source = $this->lesson();
        $archive = $this->backup($source);
        $input = $field === 'omitted' ? $this->backup($source, false) : $archive;
        $peer = get_file_storage()->create_file_from_string([
            'contextid' => user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'private',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'separate-reading.txt',
        ], self::MEDIA);
        $target = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $targetid = (int) $target->id;
        $before = $this->state($targetid);
        $controller = $this->controller($input, $targetid, damage: $field === 'omitted' ? null : $field);
        $probe = $this->observe($controller, $source);
        try {
            $this->assert_rejection($controller, 'restorefilemismatch');
            self::assertSame(self::MEDIA, get_file_storage()->get_file_by_id($peer->get_id())->get_content());
            self::assertFalse($probe->started);
            self::assertSame($before, $this->state($targetid));
        } finally {
            $this->finish_failed_restore($controller);
        }
        $this->assert_retry_restores_media($archive, $targetid, $source->key);
    }

    /** В том же процессе проверяет SQL, прогретые mapping/context и исходный архив после отката. */
    public function test_failure_after_file_and_instance_write_rolls_back_and_retries(): void {
        global $DB;

        $source = $this->lesson();
        $archive = $this->backup($source);
        $target = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $targetid = (int) $target->id;
        $before = $this->state($targetid);
        $controller = $this->controller($archive, $targetid);
        $probe = $this->observe($controller, $source, true);
        $restoreid = $controller->get_restoreid();
        try {
            try {
                $controller->execute_plan();
                self::fail('Ожидалось прерывание после восстановления обязательного файла.');
            } catch (\RuntimeException $exception) {
                self::assertSame(restore_activity_progress::FAILURE, $exception->getMessage());
            }
            $this->assert_controller_status($restoreid, $targetid, backup::STATUS_FINISHED_ERR);
            self::assertTrue($probe->intransaction);
            self::assertSame(1, $probe->matchingholds);
            self::assertSame(self::MEDIA, $probe->content);
            self::assertSame($before, $this->state($targetid));
            self::assertFalse($DB->record_exists('context', [
                'contextlevel' => CONTEXT_MODULE, 'instanceid' => $probe->cmid,
            ]));
            self::assertFalse(context::instance_by_id($probe->contextid, IGNORE_MISSING));
            self::assertArrayNotHasKey($probe->cmid, get_fast_modinfo($targetid)->get_cms());
            foreach ($probe->originalids as $name => $id) {
                $criteria = ['backupid' => $restoreid, 'itemname' => $name, 'itemid' => $id];
                $sqlmapping = $DB->get_record('backup_ids_temp', $criteria, 'newitemid');
                $mapping = restore_dbops::get_backup_ids_record($restoreid, $name, $id);
                self::assertSame((int) ($sqlmapping->newitemid ?? 0), (int) ($mapping->newitemid ?? 0), $name);
                self::assertSame(0, (int) ($mapping->newitemid ?? 0), $name);
            }
            $coursemap = restore_dbops::get_backup_ids_record($restoreid, 'course', $source->courseid);
            self::assertSame($targetid, (int) $coursemap->newitemid);
        } finally {
            $this->finish_failed_restore($controller);
        }
        $this->assert_retry_restores_media($archive, $targetid, $source->key);
    }

    /** Связывает синтетическую подготовленную ревизию со штатным скрытым CM. */
    private function lesson(bool $published = true): stdClass {
        global $DB, $USER;

        $course = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $sourceid = 'Reading-01';
        $key = hash('sha256', strtolower($sourceid));
        $now = time();
        $lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $course->id, 'sourceid' => $sourceid, 'sourcekey' => $key,
        ]);
        $importid = (int) $DB->insert_record('smoothlingua_import', [
            'userid' => $USER->id, 'courseid' => $course->id, 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'reading.zip', 'zipbytes' => 100, 'mode' => 'add', 'phase' => 'publishing',
            'status' => 'running', 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $planscope = $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $importid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
        ]);
        $header = ['version' => 1, 'title' => 'Reading aloud', 'linecount' => 4, 'sourcecreatedat' => '2026-01-02T03:04:05Z'];
        $planid = (int) $DB->insert_record('smoothlingua_imp_lesson', $header + [
            'importid' => $importid, 'planscopeid' => $planscope, 'lessonid' => $lessonid, 'sourceid' => $sourceid,
            'sourcekey' => $key, 'entryname' => 'reading.json', 'sortindex' => 0, 'status' => 'ready', 'timeprepared' => $now,
        ]);
        $contentid = (int) $DB->insert_record('smoothlingua_content', $header + [
            'lessonid' => $lessonid, 'importlessonid' => $planid, 'formatversion' => '1.0',
            'renderformat' => 'multifill', 'status' => 'ready',
        ]);
        $info = add_moduleinfo((object) [
            'course' => (int) $course->id, 'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
            'modulename' => 'smoothlingua', 'section' => 0, 'visible' => 0, 'visibleoncoursepage' => 1,
            'lessonid' => $lessonid, 'importlessonid' => $planid, 'name' => $header['title'],
            'intro' => '', 'introformat' => FORMAT_HTML, 'groupmode' => 0, 'groupingid' => 0,
        ], $course);
        $cmid = (int) $info->coursemodule;
        $assetid = $this->add_media($lessonid, $contentid, $cmid);
        $DB->update_record('smoothlingua_imp_lesson', [
            'id' => $planid, 'cmid' => $cmid, 'createdcm' => 1, 'status' => $published ? 'published' : 'publishing',
            'timepublished' => $published ? $now : null,
        ]);
        if ($published) {
            $DB->set_field('smoothlingua_content', 'status', 'published', ['id' => $contentid]);
            $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $lessonid]);
            $DB->update_record('smoothlingua_import', [
                'id' => $importid, 'phase' => 'cleaning', 'status' => 'done', 'terminaltarget' => 'done',
                'timefinished' => $now, 'timecleaned' => $now,
            ]);
            set_coursemodule_visible($cmid, 1);
        }
        return (object) [
            'key' => $key, 'courseid' => (int) $course->id, 'cmid' => $cmid, 'instanceid' => (int) $info->instance,
            'contentid' => $contentid, 'assetid' => $assetid,
        ];
    }

    /** Создаёт принадлежащий уроку граф media и файл в новом module context. */
    private function add_media(int $lessonid, int $contentid, int $cmid): int {
        global $DB;

        $pageid = $DB->insert_record('smoothlingua_page', [
            'contentid' => $contentid, 'sourceid' => 'page', 'sourcekey' => hash('sha256', 'page'), 'sortindex' => 0,
        ]);
        $nodeid = $DB->insert_record('smoothlingua_node', [
            'lessonid' => $lessonid, 'sourceid' => 'media', 'sourcekey' => hash('sha256', 'media'),
        ]);
        $placementid = $DB->insert_record('smoothlingua_nodecontent', [
            'contentid' => $contentid, 'nodeid' => $nodeid, 'pageid' => $pageid, 'nodetype' => 'media', 'sortindex' => 0,
        ]);
        $dataid = $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $placementid, 'sortindex' => 0, 'datatype' => 'media', 'datarole' => 'body', 'hint' => '',
        ]);
        $assetid = (int) $DB->insert_record('smoothlingua_asset', [
            'dataid' => $dataid, 'sourcefilename' => 'reading.txt', 'filename' => 'asset.txt', 'mimetype' => 'text/plain',
            'filesize' => strlen(self::MEDIA), 'contenthash' => sha1(self::MEDIA),
        ]);
        get_file_storage()->create_file_from_string([
            'contextid' => module::instance($cmid)->id, 'component' => 'mod_smoothlingua', 'filearea' => 'lessonasset',
            'itemid' => $assetid, 'filepath' => '/', 'filename' => 'asset.txt', 'author' => 'Reader',
        ], self::MEDIA);
        return $assetid;
    }

    /** Сохраняет MBZ как обычный файл пользователя, переживающий удаление исходной активности. */
    private function backup(stdClass $source, bool $files = true): stored_file {
        global $USER;

        $controller = new backup_controller(
            backup::TYPE_1ACTIVITY, $source->cmid, backup::FORMAT_MOODLE, backup::INTERACTIVE_NO, backup::MODE_GENERAL, $USER->id,
        );
        try {
            if (!$files) {
                $controller->get_plan()->get_setting('files')->set_value(false);
            }
            $controller->execute_plan();
            self::assertSame($files, (bool) $controller->get_include_files());
            $archive = $controller->get_results()['backup_destination'];
            self::assertInstanceOf(stored_file::class, $archive);
            return get_file_storage()->create_file_from_storedfile([
                'contextid' => user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'private',
                'itemid' => 0, 'filepath' => '/', 'filename' => $files ? 'reading.mbz' : 'without-files.mbz',
            ], $archive);
        } finally {
            $controller->destroy();
        }
    }

    /** Новый контроллер для каждого повтора читает исходный MBZ в собственный рабочий каталог. */
    private function controller(
        stored_file $archive,
        int $courseid,
        int $mode = backup::MODE_GENERAL,
        ?string $damage = null,
        bool $droptemptables = false,
    ): restore_controller {
        global $USER;

        $tempdir = restore_controller::get_tempdir_name($courseid, $USER->id);
        $path = make_backup_temp_directory($tempdir);
        get_file_packer('application/vnd.moodle.backup')->extract_to_pathname($archive, $path);
        if (in_array($damage, ['missingversion', 'v1', 'v2', 'v3', 'v4', 'unknownversion', 'unknownrenderformat'], true)) {
            $this->damage_archive_header($path, $damage);
        } else if ($damage !== null) {
            $this->damage_media($path, $damage);
        }
        $controller = new restore_controller(
            $tempdir, $courseid, backup::INTERACTIVE_NO, $mode, $USER->id, backup::TARGET_EXISTING_ADDING,
        );
        $controller->execute_precheck($droptemptables);
        self::assertEmpty($controller->get_precheck_results()['errors'] ?? []);
        return $controller;
    }

    /** Меняет или удаляет ровно одно обязательное поле заголовка. */
    private function damage_archive_header(string $path, string $damage): void {
        [$tag, $expected, $value] = match ($damage) {
            'missingversion' => ['archiveversion', '5', null],
            'v1' => ['archiveversion', '5', '1'],
            'v2' => ['archiveversion', '5', '2'],
            'v3' => ['archiveversion', '5', '3'],
            'v4' => ['archiveversion', '5', '4'],
            'unknownversion' => ['archiveversion', '5', '99'],
            'unknownrenderformat' => ['lesson/content/renderformat', 'multifill', 'unknown'],
        };
        $files = glob($path . '/activities/smoothlingua_*/smoothlingua.xml');
        self::assertCount(1, $files);
        $xml = new \DOMDocument();
        self::assertTrue($xml->load($files[0], LIBXML_NONET));
        $elements = (new \DOMXPath($xml))->query('/activity/smoothlingua/' . $tag);
        self::assertCount(1, $elements);
        $element = $elements->item(0);
        self::assertSame($expected, $element->textContent);
        if ($value === null) {
            $element->parentNode->removeChild($element);
        } else {
            $element->textContent = $value;
        }
        self::assertNotFalse($xml->save($files[0]));
    }

    /** Меняет одну запись или один blob только в рабочей копии архива. */
    private function damage_media(string $path, string $field): void {
        if ($field === 'bytes') {
            $hash = sha1(self::MEDIA);
            $blob = $path . '/files/' . \backup_file_manager::get_backup_content_file_location($hash);
            self::assertSame(self::MEDIA, file_get_contents($blob));
            self::assertSame(strlen(self::MEDIA), file_put_contents($blob, str_repeat('X', strlen(self::MEDIA))));
            return;
        }
        $xml = new \DOMDocument();
        self::assertTrue($xml->load($path . '/files.xml'));
        $authors = (new \DOMXPath($xml))->query('/files/file[filearea="lessonasset" and filename="asset.txt"]/author');
        self::assertCount(1, $authors);
        self::assertSame('Reader', $authors->item(0)->textContent);
        $authors->item(0)->textContent = 'Other reader';
        self::assertNotFalse($xml->save($path . '/files.xml'));
    }

    /** Привязывает наблюдатель к имени действительной задачи из каталога Moodle. */
    private function observe(
        restore_controller $controller,
        stdClass $source,
        bool $interrupt = false,
    ): restore_activity_progress {
        foreach ($controller->get_plan()->get_tasks() as $task) {
            if ($task instanceof \restore_smoothlingua_activity_task) {
                $probe = new restore_activity_progress($task->get_name(), $controller->get_restoreid(), [
                    'course_module' => $source->cmid,
                    'smoothlingua' => $source->instanceid,
                    'smoothlingua_asset' => $source->assetid,
                ], $interrupt);
                $controller->set_progress($probe);
                return $probe;
            }
        }
        self::fail('Контроллер не включил задачу SmoothLingua.');
    }

    /** Проверяет штатное диагностическое сообщение именно прикладного отказа. */
    private function assert_rejection(restore_controller $controller, string $code): void {
        try {
            $controller->execute_plan();
            self::fail('Restore должен был отклонить эту активность.');
        } catch (moodle_exception $exception) {
            self::assertSame('mod_smoothlingua', $exception->module);
            self::assertSame($code, $exception->errorcode);
        }
        $this->assert_controller_status(
            $controller->get_restoreid(), (int) $controller->get_courseid(), backup::STATUS_FINISHED_ERR,
        );
    }

    /** Проверяет сохранённый план по ID операции, включая его целевой курс и конечное либо ожидающее состояние. */
    private function assert_controller_status(string $restoreid, int $courseid, int $status): void {
        $stored = restore_controller::load_controller($restoreid);
        try {
            self::assertSame($restoreid, $stored->get_restoreid());
            self::assertSame(backup::TYPE_1ACTIVITY, $stored->get_type());
            self::assertSame($courseid, (int) $stored->get_courseid());
            self::assertSame(backup::TARGET_EXISTING_ADDING, $stored->get_target());
            self::assertSame($status, $stored->get_status());
        } finally {
            $stored->destroy();
        }
    }

    /** Сверяет файлы, идентичности и связи реального целевого курса до и после отказа. */
    private function state(int $courseid): array {
        global $DB;

        return [
            'cms' => $DB->get_records_menu('course_modules', ['course' => $courseid], 'id', 'id,instance'),
            'contexts' => $DB->get_records_menu('context', ['contextlevel' => CONTEXT_MODULE], 'id', 'id,instanceid'),
            'sections' => $DB->get_records_menu('course_sections', ['course' => $courseid], 'id', 'id,sequence'),
            'instances' => $DB->get_records_menu('smoothlingua', ['course' => $courseid], 'id', 'id,lessonid'),
            'lessons' => $DB->get_records_menu('smoothlingua_lesson', ['courseid' => $courseid], 'id', 'id,currentcontentid'),
            'contents' => $DB->get_records_menu('smoothlingua_content', [], 'id', 'id,lessonid'),
            'assets' => $DB->get_records_menu('smoothlingua_asset', [], 'id', 'id,dataid'),
            'files' => $DB->get_records_menu('files', ['component' => 'mod_smoothlingua'], 'id', 'id,pathnamehash'),
        ];
    }

    /** Несостоявшийся план оставляет временные таблицы Core на соединении. */
    private function finish_failed_restore(restore_controller $controller): void {
        global $DB;

        $id = $controller->get_restoreid();
        $controller->destroy();
        if ($DB->get_manager()->table_exists('backup_ids_temp')) {
            \restore_controller_dbops::drop_restore_temp_tables($id);
        }
    }

    /** Верифицирует публичный результат явного повтора с неизменённого архива. */
    private function assert_retry_restores_media(stored_file $archive, int $targetid, string $key): void {
        global $DB;

        $controller = $this->controller($archive, $targetid);
        try {
            $controller->execute_plan();
        } finally {
            $controller->destroy();
        }
        $lesson = $DB->get_record('smoothlingua_lesson', ['courseid' => $targetid, 'sourcekey' => $key], '*', MUST_EXIST);
        self::assertSame($targetid, (int) $lesson->courseid);
        $content = $DB->get_record('smoothlingua_content', [
            'id' => $lesson->currentcontentid, 'lessonid' => $lesson->id,
        ], '*', MUST_EXIST);
        self::assertSame('published', $content->status);
        self::assertNull($content->importlessonid);
        $instance = $DB->get_record('smoothlingua', ['course' => $targetid, 'lessonid' => $lesson->id], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('smoothlingua', $instance->id, $targetid, false, MUST_EXIST);
        $placement = $DB->get_field('smoothlingua_nodecontent', 'id', ['contentid' => $content->id], MUST_EXIST);
        $dataid = $DB->get_field('smoothlingua_data', 'id', ['nodecontentid' => $placement], MUST_EXIST);
        $assetid = $DB->get_field('smoothlingua_asset', 'id', ['dataid' => $dataid], MUST_EXIST);
        self::assertSame(self::MEDIA, $this->asset((int) $cm->id, (int) $assetid)->get_content());
        self::assertCount(1, get_fast_modinfo($targetid)->get_instances_of('smoothlingua'));
        self::assertEmpty(get_file_storage()->get_area_files(system::instance()->id, 'mod_smoothlingua', 'restorehold'));
    }

    /** Читает обязательный файл по новому логическому адресу, включая ID asset. */
    private function asset(int $cmid, int $assetid): stored_file {
        $file = get_file_storage()->get_file(
            module::instance($cmid)->id, 'mod_smoothlingua', 'lessonasset', $assetid, '/', 'asset.txt',
        );
        self::assertInstanceOf(stored_file::class, $file);
        return $file;
    }
}

/**
 * Наблюдает переход к шагам Core и прерывает Restore после фактической записи графа и файла.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class restore_activity_progress extends \core\progress\none {
    /** Отличимый первичный отказ, проверяемый вызывающей стороной. */
    public const string FAILURE = 'Test interrupted restore after the file was written';

    /** Начала ли Moodle перечислять шаги этой активности, начиная с module_info. */
    public bool $started = false;
    /** Наличие транзакции подключения при чтении вновь созданного графа. */
    public bool $intransaction = false;
    /** Число внутренних pins для единственного blob в этом тесте. */
    public int $matchingholds = 0;
    /** Реальные байты из нового File API контекста. */
    public ?string $content = null;
    /** Идентификатор нового элемента внутри отменённой транзакции. */
    public int $cmid = 0;
    /** Идентификатор нового контекста внутри отменённой транзакции. */
    public int $contextid = 0;

    /** @param array<string,int> $originalids Старые ID учебного файла, CM и экземпляра. */
    public function __construct(
        private readonly string $taskname,
        private readonly string $restoreid,
        public readonly array $originalids,
        private readonly bool $interrupt,
    ) {
    }

    /** Прогресс самой задачи начинается непосредственно перед первым нативным шагом. */
    public function start_progress($description, $max = self::INDETERMINATE, $parentcount = 1): void {
        parent::start_progress($description, $max, $parentcount);
        if ($description === $this->taskname) {
            $this->started = true;
        }
    }

    /** Читает mappings через публичный API в окне между шагами одной задачи. */
    public function progress($progress = self::INDETERMINATE): void {
        global $DB;

        parent::progress($progress);
        if (!$this->interrupt || $this->get_current_description() !== $this->taskname) {
            return;
        }
        $ids = [];
        foreach ($this->originalids as $name => $oldid) {
            $mapping = restore_dbops::get_backup_ids_record($this->restoreid, $name, $oldid);
            if (empty($mapping->newitemid)) {
                return;
            }
            $ids[$name] = (int) $mapping->newitemid;
        }
        $cmid = $ids['course_module'];
        if (!$DB->record_exists('course_modules', ['id' => $cmid, 'instance' => $ids['smoothlingua']])) {
            return;
        }
        $context = module::instance($cmid);
        $file = get_file_storage()->get_file(
            $context->id, 'mod_smoothlingua', 'lessonasset', $ids['smoothlingua_asset'], '/', 'asset.txt',
        );
        if (!$file) {
            return;
        }
        $this->cmid = $cmid;
        $this->contextid = (int) $context->id;
        $this->intransaction = $DB->is_transaction_started();
        $this->content = $file->get_content();
        $holds = get_file_storage()->get_area_files(system::instance()->id, 'mod_smoothlingua', 'restorehold', false, 'id', false);
        foreach ($holds as $hold) {
            if ($hold->get_contenthash() === $file->get_contenthash()) {
                $this->matchingholds++;
            }
        }
        get_fast_modinfo($context->get_course_context()->instanceid)->get_cms();
        throw new \RuntimeException(self::FAILURE);
    }
}
