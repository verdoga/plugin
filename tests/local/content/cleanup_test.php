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

namespace mod_smoothlingua\local\content;

use core\context\course;
use core\context\module;
use core\context_helper;
use core\event\manager as event_manager;
use core\exception\moodle_exception;
use core_courseformat\formatactions;
use mod_smoothlingua\event\review_queue_cleaned;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use tool_recyclebin\course_bin;

/**
 * Проверки владения уроком на границах удаления экземпляра и нативного CM.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(cleanup::class)]
final class cleanup_test extends \advanced_testcase {
    /** Подключает штатные callbacks и разрешает Moodle доставить события после commit. */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/mod/smoothlingua/lib.php');
        set_config('coursebinenable', 0, 'tool_recyclebin');
    }

    /** Создаёт собственную идентичность и регистрирует CM и его размещение через Course API. */
    private function activity(int $courseid, string $sourceid, int $visible = 1): stdClass {
        global $DB;

        $sourcekey = identity::lesson_key($sourceid);
        $lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourceid' => $sourceid, 'sourcekey' => $sourcekey,
        ]);
        $instanceid = (int) $DB->insert_record('smoothlingua', [
            'course' => $courseid, 'lessonid' => $lessonid, 'name' => $sourceid, 'intro' => 'Original intro',
            'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $courseid, 'instance' => $instanceid, 'visible' => $visible, 'visibleold' => $visible,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($courseid, $cmid, 0);
        $contextid = (int) module::instance($cmid)->id;
        return (object) compact('courseid', 'sourceid', 'sourcekey', 'lessonid', 'instanceid', 'cmid', 'contextid');
    }

    /** Публикует ревизию восстановленного урока без служебного задания. */
    private function revision(stdClass $activity, int $version): stdClass {
        global $DB;

        $contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $activity->lessonid, 'importlessonid' => null, 'renderformat' => 'multifill',
            'version' => $version, 'formatversion' => '1.0', 'title' => 'Cleanup', 'linecount' => 1,
            'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ]);
        $pageid = (int) $DB->insert_record('smoothlingua_page', [
            'contentid' => $contentid, 'sourceid' => 'page', 'sourcekey' => hash('sha256', 'page'), 'sortindex' => 0,
        ]);
        $source = 'exercise-' . $version;
        $nodeid = (int) $DB->insert_record('smoothlingua_node', [
            'lessonid' => $activity->lessonid, 'sourceid' => $source, 'sourcekey' => hash('sha256', $source),
        ]);
        $placementid = (int) $DB->insert_record('smoothlingua_nodecontent', [
            'contentid' => $contentid, 'pageid' => $pageid, 'nodeid' => $nodeid, 'sortindex' => 0,
            'nodetype' => 'multifill', 'checkable' => 1,
        ]);
        $dataid = (int) $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $placementid, 'sortindex' => 0, 'datatype' => 'media', 'hint' => '', 'datarole' => 'body',
        ]);
        $answerid = (int) $DB->insert_record('smoothlingua_answerkey', [
            'dataid' => $dataid, 'sortindex' => 0, 'answertext' => 'chosen',
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $activity->lessonid]);
        return (object) compact('contentid', 'pageid', 'nodeid', 'placementid', 'dataid', 'answerid');
    }

    /** Создаёт отдельную ссылку File API на одинаковое содержимое для каждой ревизии. */
    private function asset(int $contextid, int $dataid): \stored_file {
        global $DB;

        $bytes = "ID3\x04\x00\x00\x00\x00\x00\x00";
        $assetid = $DB->insert_record('smoothlingua_asset', [
            'dataid' => $dataid, 'sourcefilename' => 'shared.mp3', 'filename' => 'shared.mp3',
            'mimetype' => 'audio/mpeg', 'filesize' => strlen($bytes), 'contenthash' => sha1($bytes),
        ]);
        return get_file_storage()->create_file_from_string([
            'contextid' => $contextid, 'component' => 'mod_smoothlingua', 'filearea' => 'lessonasset',
            'itemid' => $assetid, 'filepath' => '/', 'filename' => 'shared.mp3', 'mimetype' => 'audio/mpeg',
        ], $bytes);
    }

    /**
     * Записывает попытку, ответ и введённое значение в таблицы плагина.
     *
     * @return array<string, int> Таблицы и идентификаторы созданной истории.
     */
    private function history(int $nodeid, int $userid): array {
        global $DB;

        $attemptid = $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $userid, 'attemptno' => 1, 'iscomplete' => 1,
            'timecreated' => 5, 'timemodified' => 10, 'timesubmitted' => 10,
        ]);
        $responseid = $DB->insert_record('smoothlingua_response', [
            'nodeid' => $nodeid, 'attemptid' => $attemptid, 'inputkind' => 'multifill',
            'correctunits' => 1, 'totalunits' => 1, 'timecreated' => 5, 'timemodified' => 10, 'timechecked' => 10,
        ]);
        $valueid = $DB->insert_record('smoothlingua_responsevalue', [
            'responseid' => $responseid, 'sortindex' => 0, 'inputindex' => 1, 'textvalue' => 'chosen', 'iscorrect' => 1,
        ]);
        return [
            'smoothlingua_attempt' => (int) $attemptid,
            'smoothlingua_response' => (int) $responseid,
            'smoothlingua_responsevalue' => (int) $valueid,
        ];
    }

    /** Фиксирует результат callback при выключенной корзине до удаления CM и контекста ядром. */
    private function commit_delete_callback(int $cmid): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $cm = $DB->get_record('course_modules', ['id' => $cmid], '*', MUST_EXIST);
            smoothlingua_pre_course_module_delete($cm);
            self::assertTrue(smoothlingua_delete_instance($cm->instance));
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /** Сверяет удержание именно исходной тройки instance, CM и lesson с глобальным ключом. */
    private function assert_carrier(stdClass $activity): void {
        global $DB;

        $instance = $DB->get_record('smoothlingua', [
            'id' => $activity->instanceid, 'course' => $activity->courseid, 'lessonid' => $activity->lessonid,
        ], '*', MUST_EXIST);
        self::assertSame($activity->cmid, (int) $instance->deletioncmid);
        self::assertSame(get_string('pluginname', 'mod_smoothlingua'), $instance->name);
        self::assertSame('', (string) $instance->intro);
        $lesson = $DB->get_record('smoothlingua_lesson', [
            'id' => $activity->lessonid, 'courseid' => $activity->courseid, 'sourcekey' => $activity->sourcekey,
        ], '*', MUST_EXIST);
        self::assertSame($activity->sourceid, $lesson->sourceid);
        self::assertNull($lesson->currentcontentid);
    }

    /** Доказывает очистку именно ссылок цели при ещё существующем CM и контексте. */
    public function test_callback_retains_identity_and_erases_history_before_native_retry(): void {
        global $DB;

        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $target = $this->activity($courseid, 'target');
        $neighbour = $this->activity($courseid, 'neighbour');
        $old = $this->revision($target, 1);
        $current = $this->revision($target, 2);
        $control = $this->revision($neighbour, 1);
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $this->getDataGenerator()->enrol_user($userid, $courseid, 'student');
        $removed = $this->history($old->nodeid, $userid);
        $retained = $this->history($control->nodeid, $userid);
        $asset = $this->asset($target->contextid, $current->dataid);
        $shared = $this->asset($neighbour->contextid, $control->dataid);
        $storage = get_file_storage();
        $intro = $storage->create_file_from_string([
            'contextid' => $target->contextid, 'component' => 'mod_smoothlingua', 'filearea' => 'intro',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'intro.txt',
        ], 'Private introduction');
        self::assertSame($asset->get_contenthash(), $shared->get_contenthash());
        self::assertNotEquals($asset->get_id(), $shared->get_id());
        self::assertNull($DB->get_field('smoothlingua', 'deletioncmid', ['id' => $target->instanceid], MUST_EXIST));
        $this->commit_delete_callback($target->cmid);
        $this->assert_carrier($target);
        self::assertSame($target->contextid, (int) $DB->get_field('context', 'id', [
            'contextlevel' => module::LEVEL, 'instanceid' => $target->cmid,
        ], MUST_EXIST));
        self::assertSame($target->instanceid, (int) get_coursemodule_from_id('smoothlingua', $target->cmid)->instance);
        self::assertFalse(cleanup::finish_deleted_module($courseid, $target->cmid, $target->instanceid));
        self::assertFalse($storage->get_file_by_id($intro->get_id()));
        self::assertFalse($storage->get_file_by_id($asset->get_id()));
        self::assertFalse($DB->record_exists('smoothlingua_asset', ['id' => $asset->get_itemid()]));
        $this->assert_revision_absent($old);
        $this->assert_revision_absent($current);
        foreach ($removed as $table => $id) {
            self::assertFalse($DB->record_exists($table, ['id' => $id]));
        }
        formatactions::cm($courseid)->delete($target->cmid);
        $this->assert_native_absence($target);
        self::assertFalse($DB->record_exists('smoothlingua', ['id' => $target->instanceid]));
        self::assertFalse($DB->record_exists('smoothlingua_lesson', ['sourcekey' => $target->sourcekey]));
        self::assertTrue(cleanup::finish_deleted_module($courseid, $target->cmid, $target->instanceid));
        $survivor = $storage->get_file_by_id($shared->get_id());
        self::assertInstanceOf(\stored_file::class, $survivor);
        self::assertSame($shared->get_contenthash(), sha1($survivor->get_content()));
        foreach ($retained as $table => $id) {
            self::assertTrue($DB->record_exists($table, ['id' => $id]));
        }
        self::assertTrue($DB->record_exists('smoothlingua_lesson', [
            'id' => $neighbour->lessonid, 'currentcontentid' => $control->contentid,
        ]));
        self::assertSame(0, $DB->count_records('smoothlingua_import'));
    }

    /** Сверяет удаление ревизии до того, как Core уничтожит контекст. */
    private function assert_revision_absent(stdClass $revision): void {
        global $DB;

        self::assertFalse($DB->record_exists('smoothlingua_content', ['id' => $revision->contentid]));
        self::assertFalse($DB->record_exists('smoothlingua_node', ['id' => $revision->nodeid]));
        self::assertFalse($DB->record_exists('smoothlingua_page', ['id' => $revision->pageid]));
        self::assertFalse($DB->record_exists('smoothlingua_nodecontent', ['id' => $revision->placementid]));
        self::assertFalse($DB->record_exists('smoothlingua_data', ['id' => $revision->dataid]));
        self::assertFalse($DB->record_exists('smoothlingua_answerkey', ['id' => $revision->answerid]));
    }

    /** Проверяет физическое отсутствие, не вызывая API, способный заново создать контекст. */
    private function assert_native_absence(stdClass $activity): void {
        global $DB;

        self::assertFalse($DB->record_exists('course_modules', ['id' => $activity->cmid]));
        self::assertFalse($DB->record_exists('context', ['contextlevel' => module::LEVEL, 'instanceid' => $activity->cmid]));
    }

    /** При внешней транзакции Core уже удалил CM, но ключ освобождается только после commit события. */
    public function test_native_delete_releases_published_carrier_after_transaction_commits(): void {
        global $DB;

        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $activity = $this->activity($courseid, 'native-commit');
        $revision = $this->revision($activity, 1);
        $this->asset($activity->contextid, $revision->dataid);

        $transaction = $DB->start_delegated_transaction();
        try {
            formatactions::cm($courseid)->delete($activity->cmid);
            $this->assert_native_absence($activity);
            $this->assert_carrier($activity);
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();

        self::assertFalse($DB->record_exists('smoothlingua', ['id' => $activity->instanceid]));
        self::assertFalse($DB->record_exists('smoothlingua_lesson', ['sourcekey' => $activity->sourcekey]));
        self::assertTrue(cleanup::finish_deleted_module($courseid, $activity->cmid, $activity->instanceid));
        formatactions::cm($courseid)->delete($activity->cmid);
        $this->assert_native_absence($activity);
    }

    /** Без исходного контекста живой CM всё ещё удерживает урок для повтора из Moodle. */
    public function test_missing_context_alone_cannot_release_source(): void {
        global $DB;

        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $activity = $this->activity($courseid, 'lost-context');
        $this->revision($activity, 1);
        $this->commit_delete_callback($activity->cmid);
        context_helper::delete_instance(module::LEVEL, $activity->cmid);
        $context = ['contextlevel' => module::LEVEL, 'instanceid' => $activity->cmid];
        self::assertFalse($DB->record_exists('context', $context));
        self::assertFalse(cleanup::finish_deleted_module($courseid, $activity->cmid, $activity->instanceid));
        self::assertFalse($DB->record_exists('context', $context));
        self::assertTrue($DB->record_exists('course_modules', ['id' => $activity->cmid, 'instance' => $activity->instanceid]));
        $this->assert_carrier($activity);

        formatactions::cm($courseid)->delete($activity->cmid);
        $this->assert_native_absence($activity);
        self::assertFalse($DB->record_exists('smoothlingua_lesson', ['sourcekey' => $activity->sourcekey]));
    }

    /** Прежняя ревизия без журнала очищается порциями, не затрагивая действующую публикацию. */
    public function test_detached_previous_revision_can_be_discarded_in_batches(): void {
        global $DB;

        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $activity = $this->activity($courseid, 'revision-cleanup');
        $old = $this->revision($activity, 1);
        $oldfile = $this->asset($activity->contextid, $old->dataid);
        $live = $this->revision($activity, 2);
        $livefile = $this->asset($activity->contextid, $live->dataid);
        try {
            cleanup::discard_content($live->contentid, 1);
            self::fail('Удаление текущей ревизии должно завершиться отказом.');
        } catch (moodle_exception $exception) {
            self::assertSame('activecontentcleanup', $exception->errorcode);
        }
        self::assertFalse(cleanup::discard_content($old->contentid, 1));
        for ($step = 0; $step < 12; $step++) {
            if (cleanup::discard_content($old->contentid, 1)) {
                break;
            }
        }
        self::assertFalse($DB->record_exists('smoothlingua_content', ['id' => $old->contentid]));
        self::assertTrue(cleanup::discard_content($old->contentid, 1));
        self::assertFalse(get_file_storage()->get_file_by_id($oldfile->get_id()));
        $survivor = get_file_storage()->get_file_by_id($livefile->get_id());
        self::assertInstanceOf(\stored_file::class, $survivor);
        self::assertSame($livefile->get_contenthash(), sha1($survivor->get_content()));
        self::assertTrue($DB->record_exists('smoothlingua_lesson', [
            'id' => $activity->lessonid, 'currentcontentid' => $live->contentid,
        ]));
    }

    /** Сохраняет подтверждённое размещение непубликовавшегося add и его собственный план. */
    private function staged_plan(stdClass $activity): int {
        global $DB;

        $jobid = $DB->insert_record('smoothlingua_import', [
            'courseid' => $activity->courseid, 'userid' => get_admin()->id, 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'staged.zip', 'zipbytes' => 100, 'mode' => 'add', 'phase' => 'cleaning',
            'status' => 'queued', 'terminaltarget' => 'failed', 'timecreated' => 1, 'timemodified' => 2,
        ]);
        $scopeid = $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $jobid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
        ]);
        return (int) $DB->insert_record('smoothlingua_imp_lesson', [
            'importid' => $jobid, 'planscopeid' => $scopeid, 'lessonid' => $activity->lessonid,
            'sourceid' => $activity->sourceid, 'sourcekey' => $activity->sourcekey, 'entryname' => 'lesson.json',
            'version' => 1, 'title' => 'Staged', 'linecount' => 1, 'sourcecreatedat' => '2026-01-01T00:00:00Z',
            'sortindex' => 0, 'status' => 'publishing', 'cmid' => $activity->cmid,
            'timeprepared' => 2, 'createdcm' => 1, 'expectedversion' => null, 'timepublished' => null,
        ]);
    }

    /** Повтор через настоящую корзину удаляет CM, затем резерв освобождается отдельной стадией. */
    public function test_native_retry_archives_carrier_and_preserves_staged_reservation_for_owner(): void {
        global $DB;

        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $activity = $this->activity($courseid, 'staged', 0);
        $planid = $this->staged_plan($activity);
        $this->commit_delete_callback($activity->cmid);
        $this->assert_carrier($activity);
        self::assertTrue($DB->record_exists('smoothlingua_imp_lesson', [
            'id' => $planid, 'cmid' => $activity->cmid, 'lessonid' => $activity->lessonid,
        ]));
        try {
            cleanup::discard_reservation($planid, 1);
            self::fail('Сохранившийся CM должен удерживать резерв.');
        } catch (moodle_exception $exception) {
            self::assertSame('reservationconflict', $exception->errorcode);
        }

        set_config('coursebinenable', 1, 'tool_recyclebin');
        set_config('backup_auto_activities', 1, 'backup');
        self::assertTrue(plugin_supports('mod', 'smoothlingua', FEATURE_BACKUP_MOODLE2));
        $bin = new course_bin($courseid);
        self::assertEmpty($bin->get_items());
        formatactions::cm($courseid)->delete($activity->cmid);
        $this->assert_native_absence($activity);
        $items = $bin->get_items();
        self::assertCount(1, $items);
        $files = get_file_storage()->get_area_files(
            course::instance($courseid)->id, 'tool_recyclebin', TOOL_RECYCLEBIN_COURSE_BIN_FILEAREA, key($items), '', false,
        );
        self::assertCount(1, $files);
        self::assertNotEmpty(reset($files)->get_content());
        self::assertFalse($DB->record_exists('smoothlingua', ['id' => $activity->instanceid]));
        $plan = $DB->get_record('smoothlingua_imp_lesson', ['id' => $planid], 'cmid,lessonid', MUST_EXIST);
        self::assertNull($plan->cmid);
        self::assertSame($activity->lessonid, (int) $plan->lessonid);
        self::assertTrue(cleanup::finish_deleted_module($courseid, $activity->cmid, $activity->instanceid));
        self::assertTrue($DB->record_exists('smoothlingua_lesson', [
            'id' => $activity->lessonid, 'sourcekey' => $activity->sourcekey,
        ]));
        self::assertTrue(cleanup::discard_reservation($planid, 1));
        self::assertFalse($DB->record_exists('smoothlingua_lesson', ['sourcekey' => $activity->sourcekey]));
        self::assertNull($DB->get_field('smoothlingua_imp_lesson', 'lessonid', ['id' => $planid], MUST_EXIST));
        self::assertTrue(cleanup::discard_reservation($planid, 1));
    }

    /** Чужой CM в испорченной собственной записи не даёт разрешения на удаление ни одного урока. */
    public function test_callback_rejects_carrier_pointing_to_another_module(): void {
        global $DB;

        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $target = $this->activity($courseid, 'inconsistent-target');
        $other = $this->activity($courseid, 'innocent-neighbour');
        $current = $this->revision($other, 1);
        $this->revision($target, 1);
        $this->commit_delete_callback($target->cmid);
        $this->assert_carrier($target);
        $DB->set_field('smoothlingua', 'deletioncmid', $other->cmid, ['id' => $target->instanceid]);

        try {
            smoothlingua_delete_instance($target->instanceid);
            self::fail('Чужой CM не подтверждает прежнее удаление.');
        } catch (moodle_exception $exception) {
            self::assertSame('mod_smoothlingua', $exception->module);
            self::assertSame('invalidcontentlink', $exception->errorcode);
        }
        self::assertTrue($DB->record_exists('smoothlingua', [
            'id' => $target->instanceid, 'lessonid' => $target->lessonid, 'deletioncmid' => $other->cmid,
        ]));
        self::assertTrue($DB->record_exists('smoothlingua_lesson', [
            'id' => $target->lessonid, 'sourcekey' => $target->sourcekey,
        ]));
        self::assertTrue($DB->record_exists('smoothlingua_lesson', [
            'id' => $other->lessonid, 'currentcontentid' => $current->contentid, 'sourcekey' => $other->sourcekey,
        ]));
        self::assertNull($DB->get_field('smoothlingua', 'deletioncmid', ['id' => $other->instanceid], MUST_EXIST));
    }

    /** Связи ответов с чужой попыткой или нодой вызывают откат удаления. */
    public function test_callback_rejects_cross_lesson_responses_and_rolls_back(): void {
        global $DB;

        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $target = $this->activity($courseid, 'response-target');
        $other = $this->activity($courseid, 'response-other');
        $targetrevision = $this->revision($target, 1);
        $otherrevision = $this->revision($other, 1);
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $own = $this->history($targetrevision->nodeid, $userid);
        $foreign = $this->history($otherrevision->nodeid, $userid);
        $asset = $this->asset($target->contextid, $targetrevision->dataid);
        $workid = $this->review_work($target, $targetrevision->nodeid, $own['smoothlingua_attempt'], 1);
        $external = [];
        event_manager::phpunit_replace_observers([[
            'eventname' => review_queue_cleaned::class,
            'internal' => false,
            'callback' => static function (review_queue_cleaned $event) use (&$external): void {
                $external[] = (int) $event->objectid;
            },
        ]]);
        $cases = [
            [$own['smoothlingua_response'], $otherrevision->nodeid, $targetrevision->nodeid],
            [$foreign['smoothlingua_response'], $targetrevision->nodeid, $otherrevision->nodeid],
            [$own['smoothlingua_response'], 0, $targetrevision->nodeid],
        ];
        // При прямом вызове Core помечает CM до входа в callback.
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $target->cmid]);
        foreach ($cases as [$responseid, $invalidnode, $originalnode]) {
            $DB->set_field('smoothlingua_response', 'nodeid', $invalidnode, ['id' => $responseid]);
            try {
                smoothlingua_delete_instance($target->instanceid);
                self::fail('Несогласованная связь ответа осталась без проверки.');
            } catch (moodle_exception $exception) {
                self::assertSame('invalidcontentlink', $exception->errorcode);
            }
            $DB->set_field('smoothlingua_response', 'nodeid', $originalnode, ['id' => $responseid]);
            foreach ([$own, $foreign] as $history) {
                foreach ($history as $table => $id) {
                    self::assertTrue($DB->record_exists($table, ['id' => $id]));
                }
            }
            self::assertEquals($targetrevision->contentid, $DB->get_field(
                'smoothlingua_lesson', 'currentcontentid', ['id' => $target->lessonid], MUST_EXIST,
            ));
            $restored = get_file_storage()->get_file_by_id($asset->get_id());
            self::assertInstanceOf(\stored_file::class, $restored);
            // File API может восстановить содержимое из корзины файлового пула после rollback.
            $copy = $restored->copy_content_to_temp();
            self::assertIsString($copy);
            try {
                self::assertSame($asset->get_contenthash(), sha1_file($copy));
            } finally {
                unlink($copy);
            }
            self::assertTrue($DB->record_exists('smoothlingua_reviewwork', ['id' => $workid]));
            self::assertSame([], $external);
        }

        self::assertTrue(smoothlingua_delete_instance($target->instanceid));
        self::assertSame([$workid], $external);
        foreach ($own as $table => $id) {
            self::assertFalse($DB->record_exists($table, ['id' => $id]));
        }
        foreach ($foreign as $table => $id) {
            self::assertTrue($DB->record_exists($table, ['id' => $id]));
        }
    }

    /** Создаёт минимальную работу со связанной попыткой для проверки очистки. */
    private function review_work(stdClass $activity, int $nodeid, int $attemptid, int $ordinal): int {
        global $DB;

        $id = (int) $DB->insert_record('smoothlingua_reviewwork', [
            'courseid' => $activity->courseid, 'cmid' => $activity->cmid, 'nodeid' => $nodeid,
            'sourcekind' => 'attempt', 'sourcekey' => hash('sha256', 'cleanup-' . $ordinal),
            'scopekey' => hash('sha256', 'cleanup-scope'), 'reviewepoch' => 1, 'state' => 'pending',
            'peerstate' => 'pending', 'teacherstate' => 'disabled', 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $DB->insert_record('smoothlingua_reviewattempt', [
            'workid' => $id, 'attemptid' => $attemptid, 'requiresreview' => 1,
        ]);
        return $id;
    }

    /** До первого события проверяются и работы следующей порции, а затем события следуют за каждым удалением. */
    public function test_review_batch_checks_last_link_before_ordered_live_events(): void {
        global $DB;

        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $target = $this->activity($courseid, 'review-target');
        $other = $this->activity($courseid, 'review-other');
        $targetrevision = $this->revision($target, 1);
        $otherrevision = $this->revision($other, 1);
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $own = $this->history($targetrevision->nodeid, $userid)['smoothlingua_attempt'];
        $foreign = $this->history($otherrevision->nodeid, $userid)['smoothlingua_attempt'];
        $ids = [];
        for ($ordinal = 1; $ordinal <= 201; $ordinal++) {
            $ids[] = $this->review_work($target, $targetrevision->nodeid, $ordinal === 201 ? $foreign : $own, $ordinal);
        }
        $internal = [];
        $external = [];
        event_manager::phpunit_replace_observers([
            [
                'eventname' => review_queue_cleaned::class,
                'callback' => static function (review_queue_cleaned $event) use ($DB, &$internal): void {
                    $internal[] = [$event->get_data(), $DB->count_records('smoothlingua_reviewwork')];
                },
            ],
            [
                'eventname' => review_queue_cleaned::class,
                'internal' => false,
                'callback' => static function (review_queue_cleaned $event) use (&$external): void {
                    $external[] = $event->objectid;
                },
            ],
        ]);

        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $target->cmid]);
        try {
            smoothlingua_delete_instance($target->instanceid);
            self::fail('Чужая попытка последней работы осталась без проверки.');
        } catch (moodle_exception $exception) {
            self::assertSame('invalidcontentlink', $exception->errorcode);
        }
        self::assertSame([], $internal);
        self::assertSame([], $external);
        self::assertSame(201, $DB->count_records('smoothlingua_reviewwork'));
        $DB->set_field('smoothlingua_reviewattempt', 'attemptid', $own, ['workid' => $ids[200]]);

        self::assertTrue(smoothlingua_delete_instance($target->instanceid));
        self::assertSame($ids, array_map('intval', $external));
        self::assertCount(201, $internal);
        foreach ($internal as $index => [$event, $remaining]) {
            self::assertSame($ids[$index], (int) $event['objectid']);
            self::assertSame($target->contextid, (int) $event['contextid']);
            self::assertSame(0, $event['userid']);
            self::assertSame(['kind' => 'work', 'reason' => 'lesson_deleted'], $event['other']);
            self::assertSame(200 - $index, $remaining);
        }
        self::assertTrue($DB->record_exists('smoothlingua_attempt', ['id' => $foreign]));
    }
}
