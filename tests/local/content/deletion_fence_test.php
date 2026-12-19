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

namespace mod_smoothlingua\local\content;

use core\context\module;
use core\exception\moodle_exception;
use core\lock\lock;
use core\lock\lock_config;
use core\lock\mysql_lock_factory;
use core\task\manager;
use core_course\task\course_delete_modules;
use core_courseformat\formatactions;
use mod_smoothlingua\privacy\provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * Проверки владения курсом между штатными вызовами Moodle и подтверждением удаления.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(deletion_fence::class)]
final class deletion_fence_test extends \advanced_testcase {
    /** Открывает реальные границы транзакций и отключает оба архива для сценариев со штатным пропуском. */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
        set_config('coursebinenable', 0, 'tool_recyclebin');
        set_config('categorybinenable', 0, 'tool_recyclebin');
    }

    /** Создаёт урок и его штатный CM в разделе 0. */
    private function activity(int $courseid, string $sourceid, bool $published = true): stdClass {
        global $DB;
        $sourcekey = identity::lesson_key($sourceid);
        $lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourceid' => text_storage::encode($sourceid), 'sourcekey' => $sourcekey,
        ]);
        $instanceid = (int) $DB->insert_record('smoothlingua', [
            'course' => $courseid, 'lessonid' => $lessonid, 'name' => $sourceid, 'intro' => '',
            'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $courseid, 'instance' => $instanceid, 'visible' => (int) $published,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($courseid, $cmid, 0);
        $context = module::instance($cmid);
        $contentid = null;
        if ($published) {
            $contentid = (int) $DB->insert_record('smoothlingua_content', [
                'lessonid' => $lessonid, 'importlessonid' => null, 'version' => 1, 'formatversion' => '1.0',
                'title' => text_storage::encode($sourceid), 'linecount' => 1,
                'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
            ]);
            $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $lessonid]);
        }
        return (object) compact('courseid', 'lessonid', 'instanceid', 'cmid', 'context', 'contentid', 'sourcekey');
    }

    /** Закрепляет за скрытым CM план, уже перешедший к уборке неудачного добавления. */
    private function cleaning_plan(stdClass $activity, string $sourceid): void {
        global $DB, $USER;
        $jobid = (int) $DB->insert_record('smoothlingua_import', [
            'courseid' => $activity->courseid, 'userid' => $USER->id, 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'stage.zip', 'zipbytes' => 8, 'mode' => 'add', 'phase' => 'cleaning',
            'status' => 'running', 'terminaltarget' => 'failed', 'timecreated' => 1, 'timemodified' => 2,
        ]);
        $scopeid = (int) $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $jobid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
        ]);
        $DB->insert_record('smoothlingua_imp_lesson', [
            'importid' => $jobid, 'planscopeid' => $scopeid, 'lessonid' => $activity->lessonid,
            'cmid' => $activity->cmid, 'createdcm' => 1, 'sourceid' => text_storage::encode($sourceid),
            'sourcekey' => $activity->sourcekey, 'entryname' => 'lesson.json', 'version' => 1,
            'title' => text_storage::encode($sourceid), 'linecount' => 1,
            'sourcecreatedat' => '2026-01-01T00:00:00Z', 'sortindex' => 0, 'status' => 'ready', 'timeprepared' => 1,
        ]);
    }

    /** Выполняет только callback модуля, найденный штатным реестром плагинов. */
    private function native_callback(string $name): callable {
        $callbacks = get_plugins_with_function($name);
        $this->assertArrayHasKey('smoothlingua', $callbacks['mod'] ?? []);
        return $callbacks['mod']['smoothlingua'];
    }

    /** Проверяет различимый штатный отказ при конфликте владения. */
    private function assert_deferred(callable $operation): void {
        try {
            $operation();
            $this->fail('Ожидался конфликт владения курсом или элементом.');
        } catch (moodle_exception $exception) {
            $this->assertSame('importdefer_lock', $exception->errorcode);
            $this->assertSame('mod_smoothlingua', $exception->module);
        }
    }

    /** Проверяет возможность независимой операции без сохранения блокировки между утверждениями. */
    private function assert_course_available(int $courseid): void {
        $handle = deletion_fence::lock_course($courseid, 0, 60);
        $this->assertInstanceOf(lock::class, $handle);
        $handle->release();
    }

    /** Откат не генерирует постсобытия, а новый штатный вход должен проверить связи заново. */
    private function rollback(\moodle_transaction $transaction): void {
        $reason = new \RuntimeException('rollback');
        try {
            $transaction->rollback($reason);
        } catch (\RuntimeException $exception) {
            $this->assertSame($reason, $exception);
        }
    }

    /** Moodle обнаруживает оба входа до корзины, а удаление другого типа активности остаётся штатным. */
    public function test_native_callbacks_and_unrelated_module(): void {
        global $DB;
        foreach (['pre_course_delete', 'pre_course_module_delete'] as $name) {
            $callbacks = get_plugins_with_function($name);
            $this->assertIsCallable($this->native_callback($name));
            $this->assertArrayHasKey('recyclebin', $callbacks['tool']);
            $types = array_keys($callbacks);
            $this->assertLessThan(array_search('tool', $types, true), array_search('mod', $types, true));
        }
        $this->assertTrue(plugin_supports('mod', 'smoothlingua', FEATURE_BACKUP_MOODLE2));
        $this->assertFalse((bool) ($this->native_callback('course_module_background_deletion_recommended'))());

        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $page = $this->getDataGenerator()->create_module('page', ['course' => $courseid]);
        $cmid = (int) $page->cmid;
        $cm = $DB->get_record('course_modules', ['id' => $cmid], '*', MUST_EXIST);
        ($this->native_callback('pre_course_module_delete'))($cm);
        $this->assertFalse(deletion_fence::owns_course($courseid, $cmid));
        $this->assert_course_available($courseid);
        formatactions::cm($courseid)->delete($cmid);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $cmid]));
    }

    /** Повтор обычного ключа в той же сессии занят, а ключ второго курса независим. */
    public function test_course_lock_is_not_reentrant(): void {
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $otherid = (int) $this->getDataGenerator()->create_course()->id;
        $first = deletion_fence::lock_course($courseid, 0, 60);
        $this->assertInstanceOf(lock::class, $first);
        try {
            $this->assertFalse(deletion_fence::lock_course($courseid, 0, 60));
            $this->assertFalse(deletion_fence::owns_course($courseid, null));
            $this->assert_course_available($otherid);
        } finally {
            $first->release();
        }
        $this->assert_course_available($courseid);
    }

    /** На целевой MySQL штатный handle курса обозначает именно общий ресурс фабрики импорта. */
    public function test_mysql_course_resource_matches_import_namespace(): void {
        if (!is_a(lock_config::get_lock_factory_class(), mysql_lock_factory::class, true)) {
            $this->markTestSkipped('Сверка стабильного ключа относится к Moodle mysql_lock_factory.');
        }
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $reference = lock_config::get_lock_factory('mod_smoothlingua_import')->get_lock('course:' . $courseid, 0, 60);
        $this->assertInstanceOf(lock::class, $reference);
        $expected = $reference->get_key();
        $reference->release();
        $actual = deletion_fence::lock_course($courseid, 0, 60);
        $this->assertInstanceOf(lock::class, $actual);
        try {
            $this->assertSame($expected, $actual->get_key());
        } finally {
            $actual->release();
        }
    }

    /** Один CM и один план Backup владеют попыткой даже при преждевременном сигнале о завершении. */
    public function test_activity_scope_matches_only_its_module_and_backup_plan(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $otherid = (int) $this->getDataGenerator()->create_course()->id;
        $activity = $this->activity($courseid, 'First');
        $sibling = $this->activity($courseid, 'Second');
        $cm = $DB->get_record('course_modules', ['id' => $activity->cmid], '*', MUST_EXIST);
        $transaction = $DB->start_delegated_transaction();
        try {
            ($this->native_callback('pre_course_module_delete'))($cm);
            $this->assertTrue(deletion_fence::owns_course($courseid, $activity->cmid));
            $this->assertFalse(deletion_fence::owns_course($courseid, $sibling->cmid));
            $this->assertFalse(deletion_fence::owns_course($courseid, null));
            $this->assertFalse(deletion_fence::owns_course($otherid, $activity->cmid));
            $plan = bin2hex(random_bytes(16));
            $this->assertTrue(deletion_fence::claim_archive($courseid, $activity->cmid, $plan));
            $this->assertFalse(deletion_fence::claim_archive($courseid, $activity->cmid, bin2hex(random_bytes(16))));
            $this->assertTrue(deletion_fence::claim_archive($courseid, $activity->cmid, $plan));
            deletion_fence::end_module($courseid, $sibling->cmid);
            deletion_fence::end_module($courseid, $activity->cmid);
            deletion_fence::end_course($courseid);
            $this->assertFalse(deletion_fence::lock_course($courseid, 0, 60));
            $this->assert_deferred(fn() => ($this->native_callback('pre_course_module_delete'))($cm));
            $this->assert_course_available($otherid);
        } finally {
            $this->rollback($transaction);
        }

        formatactions::cm($courseid)->delete($activity->cmid);
        $this->assert_course_available($courseid);
        $this->assertTrue($DB->record_exists('smoothlingua', ['id' => $sibling->instanceid]));
    }

    /** Удаление курса начинает охват даже без уроков, не выдавая права на поэлементный архив. */
    public function test_native_course_scope_in_empty_course(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $courseid = (int) $course->id;
        $page = $this->getDataGenerator()->create_module('page', ['course' => $courseid]);
        $otherid = (int) $this->getDataGenerator()->create_course()->id;
        $transaction = $DB->start_delegated_transaction();
        try {
            ($this->native_callback('pre_course_delete'))($course);
            $this->assertTrue(deletion_fence::owns_course($courseid, null));
            $this->assertFalse(deletion_fence::owns_course($courseid, (int) $page->cmid));
            $this->assertFalse(deletion_fence::owns_course($otherid, null));
            $plan = bin2hex(random_bytes(16));
            $this->assertTrue(deletion_fence::claim_archive($courseid, null, $plan));
            $this->assertTrue(deletion_fence::claim_archive($courseid, null, $plan));
            $this->assertFalse(deletion_fence::claim_archive($courseid, null, bin2hex(random_bytes(16))));
            deletion_fence::end_course($courseid);
            $this->assertFalse(deletion_fence::lock_course($courseid, 0, 60));
            $this->assert_course_available($otherid);
        } finally {
            $this->rollback($transaction);
        }
        $this->assertTrue(delete_course($courseid, false, false));
        $this->assertFalse($DB->record_exists('course', ['id' => $courseid]));
        $this->assert_course_available($courseid);
    }

    /** Старая запись реального перемещённого или уже исчезнувшего CM не открывает охват. */
    public function test_stale_native_module_snapshot_is_rejected_before_deletion(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $activity = $this->activity($courseid, 'Moved');
        $original = $DB->get_record('course_modules', ['id' => $activity->cmid], '*', MUST_EXIST);
        $section = formatactions::section($courseid)->create();
        $actions = formatactions::cm($courseid);
        $this->assertTrue($actions->move_end_section($activity->cmid, (int) $section->id));
        $current = $DB->get_record('course_modules', ['id' => $activity->cmid], '*', MUST_EXIST);
        $this->assertNotEquals($original->section, $current->section);
        $beforedelete = $this->native_callback('pre_course_module_delete');
        $this->assert_deferred(fn() => $beforedelete($original));
        $this->assertTrue($DB->record_exists('smoothlingua_content', ['id' => $activity->contentid]));
        $this->assert_course_available($courseid);

        $actions->delete($activity->cmid);
        $this->assert_deferred(fn() => $beforedelete($current));
        $this->assert_course_available($courseid);
        $actions->delete($activity->cmid);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $activity->cmid]));
    }

    /** Видимость удаления в локальной транзакции ещё не даёт другому писателю блокировку. */
    public function test_module_release_follows_native_commit_and_repeat(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $activity = $this->activity($courseid, 'Commit');
        $sibling = $this->activity($courseid, 'Keep');
        $actions = formatactions::cm($courseid);
        $transaction = $DB->start_delegated_transaction();
        try {
            $actions->delete($activity->cmid);
            $this->assertFalse($DB->record_exists('course_modules', ['id' => $activity->cmid]));
            $this->assertFalse(deletion_fence::lock_course($courseid, 0, 60));
        } finally {
            $transaction->allow_commit();
        }
        $this->assertFalse($DB->record_exists('context', ['id' => $activity->context->id]));
        $this->assertFalse($DB->record_exists('smoothlingua_lesson', ['id' => $activity->lessonid]));
        $this->assert_course_available($courseid);
        $actions->delete($activity->cmid);
        $this->assertTrue($DB->record_exists('smoothlingua_content', ['id' => $sibling->contentid]));
    }

    /** Штатное удаление сверяет глобальный ключ с исходным ID урока, экранированным при записи. */
    public function test_native_deletion_accepts_encoded_published_sourceid(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $activity = $this->activity($courseid, '~smoothlingua:b64~Published');
        $otherid = (int) $this->getDataGenerator()->create_course()->id;
        $other = $this->activity($otherid, '~smoothlingua:b64~Published');

        formatactions::cm($courseid)->delete($activity->cmid);

        $this->assertFalse($DB->record_exists('course_modules', ['id' => $activity->cmid]));
        $this->assertFalse($DB->record_exists('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourcekey' => $activity->sourcekey,
        ]));
        $this->assertTrue($DB->record_exists('smoothlingua_lesson', [
            'id' => $other->lessonid, 'courseid' => $otherid, 'sourcekey' => $activity->sourcekey,
            'currentcontentid' => $other->contentid,
        ]));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $other->cmid, 'course' => $otherid]));
        $this->assert_course_available($courseid);
        $this->assert_course_available($otherid);
    }

    /** Откат нативного удаления возвращает урок и допускает свежую попытку с тем же CM. */
    public function test_rolled_back_native_removal_can_be_retried(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $activity = $this->activity($courseid, 'Rollback');
        $transaction = $DB->start_delegated_transaction();
        try {
            formatactions::cm($courseid)->delete($activity->cmid);
            $this->assertFalse($DB->record_exists('course_modules', ['id' => $activity->cmid]));
        } finally {
            $this->rollback($transaction);
        }
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $activity->cmid]));
        $this->assertTrue($DB->record_exists('context', ['id' => $activity->context->id]));
        $this->assertEquals($activity->contentid, $DB->get_field('smoothlingua_lesson', 'currentcontentid', [
            'id' => $activity->lessonid,
        ], MUST_EXIST));
        formatactions::cm($courseid)->delete($activity->cmid);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $activity->cmid]));
        $this->assertFalse($DB->record_exists('smoothlingua', ['id' => $activity->instanceid]));
        $this->assert_course_available($courseid);
    }

    /** @return array<string, array{string}> Изменяемое поле записи либо отдельная строка File API. */
    public static function source_changes(): array {
        return [
            'текст вступления' => ['intro'],
            'новый файл вступления' => ['file'],
            'новая публикация' => ['publication'],
        ];
    }

    /** Изменившиеся поля, файлы и указатель не подтверждаются прежним архивом. */
    #[DataProvider('source_changes')]
    public function test_source_changed_after_archive_blocks_destructive_callback(string $change): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $activity = $this->activity($courseid, 'Stamped');
        $cm = $DB->get_record('course_modules', ['id' => $activity->cmid], '*', MUST_EXIST);
        $source = [
            'courseid' => $courseid, 'cmid' => $activity->cmid, 'instanceid' => $activity->instanceid,
            'contextid' => (int) $activity->context->id, 'name' => 'Stamped', 'intro' => '',
            'introformat' => (int) FORMAT_HTML, 'files' => [],
            'historyincluded' => false, 'reviewepoch' => 1, 'reviewdigest' => null,
        ];
        $transaction = $DB->start_delegated_transaction();
        try {
            ($this->native_callback('pre_course_module_delete'))($cm);
            $this->assertTrue(deletion_fence::claim_archive($courseid, $activity->cmid, bin2hex(random_bytes(16))));
            deletion_fence::record_archived_revision($courseid, $activity->cmid, $activity->cmid, $activity->contentid, $source);
            deletion_fence::require_current_revision(
                $courseid, $activity->cmid, $activity->instanceid, $activity->sourcekey, $activity->contentid,
            );
            $currentid = $activity->contentid;
            if ($change === 'intro') {
                $DB->set_field('smoothlingua', 'intro', 'Changed', ['id' => $activity->instanceid]);
            } else if ($change === 'file') {
                $file = get_file_storage()->create_file_from_string([
                    'contextid' => $activity->context->id, 'component' => 'mod_smoothlingua', 'filearea' => 'intro',
                    'itemid' => 0, 'filepath' => '/', 'filename' => 'new.txt',
                ], 'Changed');
            } else {
                $next = $DB->get_record('smoothlingua_content', ['id' => $currentid], '*', MUST_EXIST);
                unset($next->id);
                $next->version = 2;
                $currentid = (int) $DB->insert_record('smoothlingua_content', $next);
                $DB->set_field('smoothlingua_lesson', 'currentcontentid', $currentid, ['id' => $activity->lessonid]);
            }
            $this->assert_deferred(fn() => smoothlingua_delete_instance($activity->instanceid));
            $this->assertTrue($DB->record_exists('smoothlingua_content', ['id' => $activity->contentid]));
            $this->assertTrue($DB->record_exists('smoothlingua_lesson', [
                'id' => $activity->lessonid, 'currentcontentid' => $currentid,
            ]));
            if (isset($file)) {
                $survivor = get_file_storage()->get_file_by_id($file->get_id());
                $this->assertInstanceOf(\stored_file::class, $survivor);
                $this->assertSame('Changed', $survivor->get_content());
            }
        } finally {
            $this->rollback($transaction);
        }
        formatactions::cm($courseid)->delete($activity->cmid);
        $this->assert_course_available($courseid);
    }

    /** Повтор Privacy после освобождения соседнего CM использует исходный одобренный контекст. */
    public function test_privacy_cannot_borrow_activity_scope(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $deleting = $this->activity($courseid, 'Delete');
        $approved = $this->activity($courseid, 'Approved');
        $nodeid = $DB->insert_record('smoothlingua_node', [
            'lessonid' => $approved->lessonid, 'sourceid' => 'node', 'sourcekey' => hash('sha256', 'node'),
        ]);
        $attemptid = $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $this->getDataGenerator()->create_user()->id, 'attemptno' => 1,
            'timecreated' => 1, 'timemodified' => 1,
        ]);
        $cm = $DB->get_record('course_modules', ['id' => $deleting->cmid], '*', MUST_EXIST);
        $transaction = $DB->start_delegated_transaction();
        try {
            ($this->native_callback('pre_course_module_delete'))($cm);
            $this->assert_deferred(fn() => provider::delete_data_for_all_users_in_context($approved->context));
            $this->assertTrue($DB->record_exists('smoothlingua_attempt', ['id' => $attemptid]));
        } finally {
            $this->rollback($transaction);
        }
        formatactions::cm($courseid)->delete($deleting->cmid);
        provider::delete_data_for_all_users_in_context($deleting->context);
        $this->assertFalse($DB->record_exists('context', ['id' => $deleting->context->id]));
        $this->assertTrue($DB->record_exists('smoothlingua_attempt', ['id' => $attemptid]));
        provider::delete_data_for_all_users_in_context($approved->context);
        $this->assertFalse($DB->record_exists('smoothlingua_attempt', ['id' => $attemptid]));
    }

    /** Положительная рекомендация действует внутри одной постановки уборки при отключённой корзине. */
    public function test_stage_recommendation_is_scoped_to_native_async_request(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $sourceid = '~smoothlingua:b64~Stage';
        $activity = $this->activity($courseid, $sourceid, false);
        $this->cleaning_plan($activity, $sourceid);
        $original = $DB->get_record('course_modules', ['id' => $activity->cmid], '*', MUST_EXIST);
        $recommend = $this->native_callback('course_module_background_deletion_recommended');
        $this->assertFalse((bool) $recommend());
        deletion_fence::begin_managed_course($courseid);
        try {
            $this->assertFalse((bool) $recommend());
            $this->assertFalse(deletion_fence::owns_course($courseid, $activity->cmid));
            $this->assertFalse(deletion_fence::owns_course($courseid, null));
            $requesttransaction = $DB->start_delegated_transaction();
            try {
                deletion_fence::request_stage_module_deletion($courseid, $activity->cmid);
            } catch (\Throwable $exception) {
                $requesttransaction->rollback($exception);
            }
            $requesttransaction->allow_commit();
            $this->assertFalse((bool) $recommend());
            $this->assertEquals(1, $DB->get_field('course_modules', 'deletioninprogress', ['id' => $activity->cmid], MUST_EXIST));
            $this->assertTrue($DB->record_exists('smoothlingua', ['id' => $activity->instanceid]));
            $this->assertFalse(deletion_fence::lock_course($courseid, 0, 60));
        } finally {
            deletion_fence::end_managed_course($courseid);
        }
        $this->assertFalse((bool) $recommend());
        $this->assert_course_available($courseid);
        $tasks = manager::get_adhoc_tasks(course_delete_modules::class);
        $this->assertCount(1, $tasks);
        $task = reset($tasks);
        $this->assertEquals($activity->cmid, $task->get_custom_data()->cms[0]->id);
        $transaction = $DB->start_delegated_transaction();
        try {
            ($this->native_callback('pre_course_module_delete'))($original);
            $this->assertTrue(deletion_fence::owns_course($courseid, $activity->cmid));
        } finally {
            $this->rollback($transaction);
        }
        $task->execute();
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $activity->cmid]));
        $task->execute();
        $this->assert_course_available($courseid);
    }
}
