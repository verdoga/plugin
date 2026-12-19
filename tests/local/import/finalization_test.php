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

namespace mod_smoothlingua\local\import;

use core\context\course as course_context;
use core\context\module;
use core\context\system;
use core\lock\lock_config;
use core\task\manager;
use core_course\task\course_delete_modules;
use core_courseformat\formatactions;
use mod_smoothlingua\local\content\identity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * Проверки уборки прерванного добавления после удаления подготовленного дерева.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(finalization::class)]
final class finalization_test extends \advanced_testcase {
    /** Даёт задачам и наблюдателям Moodle увидеть реальные границы транзакций. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        set_config('coursebinenable', 0, 'tool_recyclebin');
    }

    /** Создаёт собственника и порцию после уже обработанной позиции того же плана импорта. */
    private function failed_add(int $courseid, string $sourceid): stdClass {
        global $DB, $USER;

        $jobid = (int) $DB->insert_record('smoothlingua_import', [
            'courseid' => $courseid, 'userid' => $USER->id, 'mode' => 'add', 'phase' => 'cleaning',
            'status' => 'queued', 'terminaltarget' => 'failed', 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'lesson.zip', 'zipbytes' => 100, 'timecreated' => time(), 'timemodified' => time(),
            'errorcode' => 'badzip', 'errorparams' => '{}',
        ]);
        $scopeid = $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $jobid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'materialized',
        ]);
        $fields = [
            'importid' => $jobid, 'planscopeid' => $scopeid, 'version' => 1, 'title' => 'Урок', 'linecount' => 1,
            'sourcecreatedat' => '2025-03-02T03:04:05Z', 'status' => 'publishing', 'createdcm' => 1, 'timeprepared' => time(),
        ];
        $afterid = (int) $DB->insert_record('smoothlingua_imp_lesson', [
            'sortindex' => 0, 'entryname' => 'previous.json', 'sourceid' => $sourceid . '-previous',
            'sourcekey' => identity::lesson_key($sourceid . '-previous'),
        ] + $fields);
        $sourcekey = identity::lesson_key($sourceid);
        $lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourceid' => $sourceid, 'sourcekey' => $sourcekey,
        ]);
        $planid = (int) $DB->insert_record('smoothlingua_imp_lesson', [
            'sortindex' => 1, 'entryname' => 'lesson.json', 'sourceid' => $sourceid, 'sourcekey' => $sourcekey,
            'lessonid' => $lessonid,
        ] + $fields);
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $jobid, 'phase' => 'cleanstagecm', 'status' => 'queued', 'sortindex' => 1,
            'inputoffset' => $afterid, 'timemodified' => time(),
        ]);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', queue::enqueue($pieceid), ['id' => $pieceid]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $pieceid, ['id' => $jobid]);
        return (object) compact('courseid', 'jobid', 'lessonid', 'planid', 'afterid');
    }

    /** Подключает пустой экземпляр к настоящему скрытому CM, разделу и контексту Moodle. */
    private function staged_lesson(int $courseid, string $sourceid): stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $stage = $this->failed_add($courseid, $sourceid);
        $stage->instanceid = (int) $DB->insert_record('smoothlingua', [
            'course' => $courseid, 'lessonid' => $stage->lessonid, 'name' => $sourceid, 'intro' => '',
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $stage->cmid = (int) add_course_module((object) [
            'course' => $courseid, 'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
            'visible' => 0, 'instance' => $stage->instanceid,
        ]);
        $stage->sectionid = (int) course_add_cm_to_section($courseid, $stage->cmid, 0);
        $stage->contextid = (int) module::instance($stage->cmid)->id;
        $DB->set_field('smoothlingua_imp_lesson', 'cmid', $stage->cmid, ['id' => $stage->planid]);
        return $stage;
    }

    /** Перечитывает именно ту порцию, которую разрешает текущее задание. */
    private function active_piece(int $jobid): stdClass {
        global $DB;

        $pieceid = $DB->get_field('smoothlingua_import', 'activepieceid', ['id' => $jobid], MUST_EXIST);
        return $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid, 'importid' => $jobid], '*', MUST_EXIST);
    }

    /** Запускает сохранённого исполнителя на его обычной точке входа с рабочим окном свежего процесса. */
    private function run_piece(stdClass $piece): void {
        worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + 4_000_000_000);
    }

    /** @return list<int> ID нативных постановок после проверки каждого адресата. */
    private function deletion_tasks(stdClass $stage): array {
        $ids = [];
        foreach (manager::get_adhoc_tasks(course_delete_modules::class) as $task) {
            $data = $task->get_custom_data();
            $this->assertCount(1, $data->cms);
            $cm = $data->cms[0];
            $this->assertSame($stage->cmid, (int) $cm->id);
            $this->assertSame($stage->instanceid, (int) $cm->instance);
            $this->assertSame($stage->courseid, (int) $cm->course);
            $ids[] = (int) $task->get_id();
        }
        sort($ids);
        return $ids;
    }

    /** Подтверждает заявку на конкретный живой CM без продвижения мимо владельца. */
    private function assert_receipt(stdClass $stage, stdClass $piece): void {
        global $DB;

        $this->assertSame('cleanstagecm', $piece->phase);
        $this->assertSame('native-delete', $piece->cursorstate);
        $this->assertSame($stage->planid, (int) $piece->importlessonid);
        $this->assertSame($stage->afterid, (int) $piece->inputoffset);
        $this->assertSame($stage->cmid, (int) $piece->outputoffset);
        $this->assertTrue($DB->record_exists('course_modules', [
            'id' => $stage->cmid, 'instance' => $stage->instanceid, 'deletioninprogress' => 1, 'visible' => 0,
        ]));
        $this->assertTrue($DB->record_exists('context', [
            'id' => $stage->contextid, 'contextlevel' => module::LEVEL, 'instanceid' => $stage->cmid,
        ]));
        $this->assertTrue($DB->record_exists('smoothlingua_imp_lesson', [
            'id' => $stage->planid, 'cmid' => $stage->cmid, 'lessonid' => $stage->lessonid, 'timepublished' => null,
        ]));
        $this->assertTrue($DB->record_exists('smoothlingua_lesson', ['id' => $stage->lessonid, 'currentcontentid' => null]));
    }

    /** Проверяет физическое удаление также по всем контекстам исходного CM и по последовательности раздела. */
    private function assert_native_absence(stdClass $stage): void {
        global $DB;

        $this->assertFalse($DB->record_exists('course_modules', ['id' => $stage->cmid]));
        $this->assertFalse($DB->record_exists('context', ['contextlevel' => module::LEVEL, 'instanceid' => $stage->cmid]));
        $sequence = $DB->get_field('course_sections', 'sequence', ['id' => $stage->sectionid], MUST_EXIST);
        $this->assertNotContains((string) $stage->cmid, explode(',', (string) $sequence));
    }

    /** Проверяет сдвиг курсора, снятие резерва отдельной фазой и терминальный результат задания. */
    private function assert_cleanup_completes(stdClass $stage, string $status = 'failed'): void {
        global $DB;

        $this->run_piece($this->active_piece($stage->jobid));
        $next = $this->active_piece($stage->jobid);
        $this->assertSame('cleanstagecm', $next->phase);
        $this->assertSame($stage->planid, (int) $next->inputoffset);
        $this->assertNull($next->cursorstate);
        $this->assertFalse($DB->record_exists('smoothlingua', ['id' => $stage->instanceid]));
        $plan = ['id' => $stage->planid];
        $this->assertNull($DB->get_field('smoothlingua_imp_lesson', 'cmid', $plan, MUST_EXIST));
        $this->assertSame($stage->lessonid, (int) $DB->get_field('smoothlingua_imp_lesson', 'lessonid', $plan, MUST_EXIST));
        $this->assertTrue($DB->record_exists('smoothlingua_lesson', ['id' => $stage->lessonid]));
        $this->run_piece($next);
        $this->assertSame('cleanreserve', $this->active_piece($stage->jobid)->phase);

        for ($count = 0; $count < 12; $count++) {
            if ($DB->get_field('smoothlingua_import', 'activepieceid', ['id' => $stage->jobid], MUST_EXIST) === null) {
                break;
            }
            $this->run_piece($this->active_piece($stage->jobid));
        }
        $job = $DB->get_record('smoothlingua_import', ['id' => $stage->jobid], '*', MUST_EXIST);
        $this->assertNull($job->activepieceid);
        $this->assertSame($status, $job->status);
        $this->assertNotNull($job->timecleaned);
        $this->assertNull($DB->get_field('smoothlingua_imp_lesson', 'lessonid', $plan, MUST_EXIST));
        $this->assertFalse($DB->record_exists('smoothlingua_lesson', ['id' => $stage->lessonid]));
        $this->assertSame([], $this->deletion_tasks($stage));
    }

    /** @return array<string, array{bool}> Наличие ранее подтверждённой внешней постановки для того же CM. */
    public static function external_request_provider(): array {
        return ['только воркер' => [false], 'внешний запрос до воркера' => [true]];
    }

    /** Воркер сохраняет квитанцию об одной нативной задаче и при повторе ждёт её исхода. */
    #[DataProvider('external_request_provider')]
    public function test_worker_waits_for_its_own_native_deletion(bool $external): void {
        $course = $this->getDataGenerator()->create_course();
        $stage = $this->staged_lesson((int) $course->id, 'Target');
        $this->assertSame([], $this->deletion_tasks($stage));
        if ($external) {
            set_config('coursebinenable', 1, 'tool_recyclebin');
            set_config('backup_auto_activities', 0, 'backup');
            formatactions::cm($course)->delete($stage->cmid, true);
        }
        $before = $this->deletion_tasks($stage);
        $this->assertCount($external ? 1 : 0, $before);
        $this->run_piece($this->active_piece($stage->jobid));
        $receipt = $this->active_piece($stage->jobid);
        $this->assert_receipt($stage, $receipt);
        $tasks = $this->deletion_tasks($stage);
        $this->assertCount(1, $tasks);
        $this->assertCount($external ? 0 : 1, array_diff($tasks, $before));
        $this->assertSame([], array_diff($before, $tasks));

        $this->run_piece($receipt);
        $waiting = $this->active_piece($stage->jobid);
        $this->assertEquals($receipt->id, $waiting->id);
        $this->assertNotEquals($receipt->taskid, $waiting->taskid);
        $this->assertSame('retrying', $waiting->status);
        $this->assertNotNull($waiting->errorcode);
        $this->assert_receipt($stage, $waiting);
        $this->assertSame($tasks, $this->deletion_tasks($stage));

        $this->runAdhocTasks(course_delete_modules::class);
        $this->assert_native_absence($stage);
        $this->assert_cleanup_completes($stage);
    }

    /** Чужой скрытый CM того же модуля и курса не получает заявку и сохраняет владельца. */
    public function test_swapped_plan_cm_blocks_deletion(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $stage = $this->staged_lesson((int) $course->id, 'Target');
        $other = $this->staged_lesson((int) $course->id, 'Neighbour');
        $DB->set_field('smoothlingua_imp_lesson', 'cmid', $other->cmid, ['id' => $stage->planid]);
        $piece = $this->active_piece($stage->jobid);
        $this->run_piece($piece);
        $blocked = $this->active_piece($stage->jobid);
        $this->assertEquals($piece->id, $blocked->id);
        $this->assertNull($blocked->taskid);
        $this->assertNull($blocked->cursorstate);
        $this->assertSame($stage->afterid, (int) $blocked->inputoffset);
        $report = status_page::get($stage->jobid, (int) get_admin()->id);
        $this->assertSame('cleanupblocked', $report['summary']['status']);
        $this->assertSame('blocked', $report['summary']['cleanupstate']);
        $this->assertSame('badzip', $report['diagnostic']['code']);
        $this->assertSame('lessontargetchanged', $report['cleanupdiagnostic']['code']);
        $this->assertSame(['cleanup'], $report['actions']);
        $this->assertNull($report['timecleaned']);
        $this->assertSame([], $this->deletion_tasks($stage));
        foreach ([$stage, $other] as $owner) {
            $this->assertTrue($DB->record_exists('course_modules', [
                'id' => $owner->cmid, 'instance' => $owner->instanceid, 'visible' => 0, 'deletioninprogress' => 0,
            ]));
            $this->assertTrue($DB->record_exists('smoothlingua', ['id' => $owner->instanceid, 'lessonid' => $owner->lessonid]));
        }
    }

    /** Исчерпание попыток сохраняет квитанцию, а подтверждённый повтор не ставит второе удаление CM. */
    public function test_confirmed_cleanup_retries_exhausted_native_deletion_receipt(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $stage = $this->staged_lesson((int) $course->id, 'Interrupted cleanup');
        $this->run_piece($this->active_piece($stage->jobid));
        $receipt = $this->active_piece($stage->jobid);
        $this->assert_receipt($stage, $receipt);
        $tasks = $this->deletion_tasks($stage);
        $this->assertCount(1, $tasks);

        $DB->set_field('smoothlingua_imp_piece', 'failures', 5, ['id' => $receipt->id]);
        $DB->set_field('smoothlingua_import', 'nextcheck', 1, ['id' => $stage->jobid]);
        recovery::run(hrtime(true) + 4_000_000_000);
        $this->assert_recoverable_blocked_receipt($stage, $receipt);

        $this->assertSame('accepted', workflow::request_cleanup($stage->jobid, (int) get_admin()->id));
        $this->assertSame('stale', workflow::request_cleanup($stage->jobid, (int) get_admin()->id));
        $retry = $this->active_piece($stage->jobid);
        $this->assert_receipt($stage, $retry);
        $this->assertGreaterThan(0, (int) $retry->taskid);
        $this->assertNotEquals($receipt->taskid, $retry->taskid);
        $this->run_piece($receipt);
        $this->assertEquals($retry, $this->active_piece($stage->jobid));
        $this->run_piece($retry);
        $this->assert_receipt($stage, $this->active_piece($stage->jobid));
        $this->assertSame($tasks, $this->deletion_tasks($stage));
        $this->runAdhocTasks(course_delete_modules::class);
        $this->assert_native_absence($stage);
        $this->assert_cleanup_completes($stage, 'purging');
    }

    /** После паузы воркер очищает временные материалы и ожидает исчезновения собственного скрытого CM. */
    public function test_paused_add_removes_its_owned_workspace_and_staging(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course(['visible' => 0])->id;
        $stage = $this->staged_lesson($courseid, 'Paused add');
        $othercourseid = (int) $this->getDataGenerator()->create_course()->id;
        $other = $this->staged_lesson($othercourseid, 'Paused add');
        $asset = $this->unpublished_asset($stage);
        $otherasset = $this->unpublished_asset($other);
        $storage = get_file_storage();
        $files = [];
        foreach (['importzip' => 'lesson.zip', 'importsummary' => 'attachment.txt'] as $area => $filename) {
            $fields = [
                'contextid' => system::instance()->id, 'component' => 'mod_smoothlingua', 'filearea' => $area,
                'filepath' => '/', 'filename' => $filename,
            ];
            $storage->create_file_from_string($fields + ['itemid' => $stage->jobid], 'temporary bytes');
            $files[] = $storage->create_file_from_string($fields + ['itemid' => $other->jobid], 'temporary bytes');
        }
        $files[] = $storage->create_file_from_string([
            'contextid' => course_context::instance($courseid)->id, 'component' => 'course', 'filearea' => 'summary',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'attachment.txt',
        ], 'temporary bytes');
        $DB->update_record('smoothlingua_import', [
            'id' => $stage->jobid, 'newsummary' => '<p>@@PLUGINFILE@@/attachment.txt</p>',
            'newsummaryformat' => FORMAT_HTML, 'coursevisible' => 1,
        ]);
        $DB->delete_records('smoothlingua_imp_lesson', ['id' => $stage->afterid]);
        $stage->afterid = 0;
        $piece = $this->active_piece($stage->jobid);
        $DB->update_record('smoothlingua_imp_piece', ['id' => $piece->id, 'phase' => 'cleantree', 'inputoffset' => 0]);
        $dir = make_upload_directory('mod_smoothlingua/imports/' . $stage->jobid);
        $this->assertSame(7, file_put_contents($dir . '/package.zip.part', 'partial'));
        $foreignkey = identity::lesson_lock_key($othercourseid, identity::lesson_key('Paused add'));
        $lock = lock_config::get_lock_factory('mod_smoothlingua_import')->get_lock($foreignkey, 0, 30);
        $this->assertNotFalse($lock);
        try {
            $this->finish_paused_add($stage);
            $this->assertDirectoryDoesNotExist($dir);
        } finally {
            $lock->release();
            if (is_file($dir . '/package.zip.part')) {
                unlink($dir . '/package.zip.part');
            }
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
        $this->assertFalse($storage->get_file_by_id($asset->get_id()));
        $this->assertSame($otherasset->get_contenthash(), sha1($storage->get_file_by_id($otherasset->get_id())->get_content()));
        foreach ($files as $file) {
            $this->assertSame('temporary bytes', $storage->get_file_by_id($file->get_id())->get_content());
        }
        $this->assertTrue($DB->record_exists('course', ['id' => $courseid, 'visible' => 0]));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $other->cmid, 'deletioninprogress' => 0]));
        foreach (['importzip', 'importsummary'] as $area) {
            $this->assertSame([], $storage->get_area_files(system::instance()->id, 'mod_smoothlingua', $area, $stage->jobid));
        }
    }

    /** Собственная неопубликованная ревизия с логической файловой ссылкой в системной области. */
    private function unpublished_asset(stdClass $stage): \stored_file {
        global $DB;
        $contentid = $DB->insert_record('smoothlingua_content', [
            'lessonid' => $stage->lessonid, 'importlessonid' => $stage->planid, 'version' => 1,
            'formatversion' => '1.0', 'renderformat' => 'multifill', 'title' => 'Урок', 'linecount' => 1,
            'sourcecreatedat' => '2025-03-02T03:04:05Z', 'status' => 'building',
        ]);
        $pageid = $DB->insert_record('smoothlingua_page', [
            'contentid' => $contentid, 'sourceid' => 'p', 'sourcekey' => hash('sha256', 'p'), 'sortindex' => 0,
        ]);
        $nodeid = $DB->insert_record('smoothlingua_node', [
            'lessonid' => $stage->lessonid, 'sourceid' => 'n', 'sourcekey' => hash('sha256', 'n'),
        ]);
        $placement = $DB->insert_record('smoothlingua_nodecontent', [
            'nodeid' => $nodeid, 'pageid' => $pageid, 'contentid' => $contentid, 'nodetype' => 'media', 'sortindex' => 0,
        ]);
        $dataid = $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $placement, 'sortindex' => 0, 'datarole' => 'body', 'datatype' => 'media', 'hint' => '',
        ]);
        $bytes = 'staged attachment';
        $assetid = $DB->insert_record('smoothlingua_asset', [
            'dataid' => $dataid, 'filename' => 'asset.txt', 'sourcefilename' => 'source.txt',
            'mimetype' => 'text/plain', 'contenthash' => sha1($bytes), 'filesize' => strlen($bytes),
        ]);
        return get_file_storage()->create_file_from_string([
            'contextid' => system::instance()->id, 'component' => 'mod_smoothlingua',
            'filearea' => 'importasset', 'itemid' => $assetid, 'filepath' => '/', 'filename' => 'asset.txt',
        ], $bytes);
    }

    /** Проводит подтверждённую уборку через нативную очередь и расписание очистки истории. */
    private function finish_paused_add(stdClass $stage): void {
        global $DB;
        $author = (int) get_admin()->id;
        $old = $this->active_piece($stage->jobid);
        $this->assertSame('accepted', workflow::pause($stage->jobid, $author));
        $this->assertSame('accepted', workflow::request_cleanup($stage->jobid, $author));
        $queued = $this->active_piece($stage->jobid);
        $this->assertEquals($old->id, $queued->id);
        $this->assertNotEquals($old->taskid, $queued->taskid);
        $this->run_piece($old);
        $this->assertEquals($queued, $this->active_piece($stage->jobid));
        for ($step = 0; $step < 12; $step++) {
            $piece = $this->active_piece($stage->jobid);
            if ($piece->cursorstate === 'native-delete') {
                break;
            }
            $this->run_piece($piece);
        }
        $this->assert_receipt($stage, $this->active_piece($stage->jobid));
        $this->assertFalse($DB->record_exists('smoothlingua_content', ['lessonid' => $stage->lessonid]));
        $this->runAdhocTasks(course_delete_modules::class);
        $this->assert_native_absence($stage);
        $this->assert_cleanup_completes($stage, 'purging');
        $job = $DB->get_record('smoothlingua_import', ['id' => $stage->jobid], '*', MUST_EXIST);
        $this->assertNull($job->newsummary);
        $this->assertNull($job->newsummaryformat);
        for ($run = 0; $run < 6 && $DB->record_exists('smoothlingua_import', ['id' => $stage->jobid]); $run++) {
            $DB->set_field('smoothlingua_import', 'nextcheck', time(), ['id' => $stage->jobid]);
            recovery::run(hrtime(true) + 4_000_000_000);
        }
        $this->assertFalse($DB->record_exists('smoothlingua_import', ['id' => $stage->jobid]));
    }

    /** Повторное восстановление не меняет заблокированную порцию и её диагностику. */
    private function assert_recoverable_blocked_receipt(stdClass $stage, stdClass $receipt): void {
        global $DB;
        $blocked = $this->active_piece($stage->jobid);
        $this->assertEquals($receipt->id, $blocked->id);
        $this->assertNull($blocked->taskid);
        $this->assert_receipt($stage, $blocked);
        $job = $DB->get_record('smoothlingua_import', ['id' => $stage->jobid], '*', MUST_EXIST);
        $this->assertSame('cleanupblocked', $job->status);
        $this->assertNull($job->nextcheck);
        $this->assertNull($job->timecleaned);
        $report = status_page::get($stage->jobid, (int) get_admin()->id);
        $this->assertSame('importretryexhausted', $report['cleanupdiagnostic']['code']);
        recovery::run(hrtime(true) + 4_000_000_000);
        $this->assertEquals($job, $DB->get_record('smoothlingua_import', ['id' => $stage->jobid], '*', MUST_EXIST));
        $this->assertEquals($blocked, $this->active_piece($stage->jobid));
    }
}
