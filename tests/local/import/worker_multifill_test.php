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

use core\lock\db_record_lock_factory;
use core\lock\lock_config;
use core\plugin_manager;
use core\task\manager;
use mod_smoothlingua\local\content\cleanup;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\revision_format;
use mod_smoothlingua\local\content\staging;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\task\process_import_piece;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

/**
 * Проверки контрольных точек подготовки multifill и уборки неуспешного импорта.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(worker::class)]
final class worker_multifill_test extends \advanced_testcase {
    /** Создаёт план одного урока без ZIP для запуска с подтверждённой позиции разбора. */
    private function create_plan(string $sourceid = 'Lesson'): stdClass {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $courseid = (int) $this->getDataGenerator()->create_course(['format' => 'topics'])->id;
        $importid = (int) $DB->insert_record('smoothlingua_import', [
            'userid' => $USER->id, 'draftitemid' => file_get_unused_draft_itemid(),
            'courseid' => $courseid, 'zipname' => 'unit.zip', 'zipbytes' => 100,
            'phase' => 'preparing', 'status' => 'queued', 'mode' => 'add',
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $scopeid = (int) $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $importid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
        ]);
        $plan = (object) [
            'importid' => $importid, 'planscopeid' => $scopeid, 'sourceid' => $sourceid,
            'sourcekey' => identity::lesson_key($sourceid), 'entryname' => 'l004.json', 'version' => 1,
            'title' => 'Test', 'linecount' => 2, 'sourcecreatedat' => '2025-03-02T03:04:05Z',
            'sortindex' => 0, 'status' => 'planned',
        ];
        $plan->id = (int) $DB->insert_record('smoothlingua_imp_lesson', $plan);
        $plan->courseid = $courseid;
        $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $importid, 'phase' => 'copyzip', 'sortindex' => 1, 'status' => 'done',
            'cursorstate' => 'multifill-v1', 'timemodified' => time(),
        ]);
        return $plan;
    }

    /** Возобновляет подготовку перед вторым body, после подтверждения первого обычного пропуска. */
    private function queued_scan(stdClass $plan, string $nodeid, string $secondbody): stdClass {
        global $DB;

        $contentid = staging::begin($plan->id, '1.0', revision_format::MULTIFILL);
        $DB->set_field('smoothlingua_imp_lesson', 'status', 'building', ['id' => $plan->id]);
        $position = ['pagesortindex' => 0, 'nodesortindex' => 0];
        $body = $position + [
            'kind' => 'data', 'datatype' => 'text', 'datarole' => 'body', 'parentsortindex' => null, 'hint' => '',
        ];
        $point = staging::append($plan->id, $contentid, [
            ['kind' => 'page', 'sortindex' => 0, 'sourceid' => 'Page', 'title' => null],
            [
                'kind' => 'node', 'sourceid' => $nodeid, 'nodetype' => 'multifill', 'pagesortindex' => 0,
                'sortindex' => 0, 'parentsortindex' => null, 'checkable' => null, 'speaking' => null, 'stepped' => null,
            ],
            $body + ['sortindex' => 0, 'textvalue' => '_____'],
            $body + ['sortindex' => 1, 'textvalue' => $secondbody],
        ], $position + ['datasortindex' => 0]);
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $plan->importid, 'planscopeid' => $plan->planscopeid, 'importlessonid' => $plan->id,
            'phase' => 'lessonready', 'sortindex' => 2, 'status' => 'queued', 'timemodified' => time(),
            'cursorstate' => 'mf-scan-plain', 'nodecontentid' => $point['nodecontentid'], 'dataid' => $point['dataid'],
            'inputoffset' => 1, 'outputoffset' => 5,
        ]);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', queue::enqueue($pieceid), ['id' => $pieceid]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $pieceid, ['id' => $plan->importid]);
        return $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);
    }

    /** Новый исполнитель фиксирует единственный отказ и сохраняет исходные координаты без текста задания. */
    public function test_replaced_task_and_duplicate_cannot_change_markup_failure(): void {
        global $DB;

        $plan = $this->create_plan();
        $sourceid = " узел\n" . str_repeat('雪', 1400) . "\tконец ";
        $prefix = "private-body\r\n猫😀 ";
        $piece = $this->queued_scan($plan, $sourceid, $prefix . '_____{private-answer}{}');
        $pieceid = (int) $piece->id;
        $firsttask = (int) $piece->taskid;
        worker::run($pieceid, $firsttask, 0);
        $deferred = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);
        $replacement = (int) $deferred->taskid;
        $this->assertSame('retrying', $deferred->status);
        $this->assertNotSame($firsttask, $replacement);
        worker::run($pieceid, $firsttask, hrtime(true) + 4_000_000_000);
        $this->assertEquals($deferred, $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST));

        worker::run($pieceid, $replacement, hrtime(true) + 4_000_000_000);
        $failed = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);
        $job = $DB->get_record('smoothlingua_import', ['id' => $plan->importid], '*', MUST_EXIST);
        $this->assertSame('failed', $failed->status);
        $this->assertNull($failed->taskid);
        $this->assertSame(0, (int) $failed->failures);
        $this->assertSame('failed', $job->terminaltarget);
        $this->assertSame('cleaning', $job->phase);
        $this->assert_markup_diagnostic($failed, $sourceid, strlen($prefix));
        $this->assert_markup_diagnostic($job, $sourceid, strlen($prefix));
        $this->assertStringNotContainsString('private-', $job->errormessage);
        $cleanup = ['importid' => $plan->importid, 'phase' => 'cleantree'];
        $this->assertEquals($job->activepieceid, $DB->get_field('smoothlingua_imp_piece', 'id', $cleanup, MUST_EXIST));
        worker::run($pieceid, $replacement, hrtime(true) + 4_000_000_000);
        $this->assertSame(1, $DB->count_records('smoothlingua_imp_piece', $cleanup));
        $this->assertEquals($job, $DB->get_record('smoothlingua_import', ['id' => $plan->importid], '*', MUST_EXIST));
    }

    /** Проверяет машинные значения сохранённой диагностики в журнале задания и порции. */
    private function assert_markup_diagnostic(stdClass $record, string $sourceid, int $offset): void {
        $this->assertSame('multifillmarkup', $record->errorcode);
        $diagnostic = json_decode($record->errorparams, true, flags: JSON_THROW_ON_ERROR);
        $expected = [
            'operation' => 'lessonready', 'entryname' => 'l004.json', 'field' => 'body', 'reason' => 'emptyanswer',
            'nodesourceid' => $sourceid, 'bodyindex' => 2, 'byteoffset' => $offset, 'line' => 2, 'column' => 4,
        ];
        foreach ($expected as $name => $value) {
            $this->assertSame($value, $diagnostic[$name], $name);
        }
        $this->assertStringNotContainsString('private-', $record->errorparams);
    }

    /** Повреждённое внутреннее представление завершает порцию с ошибкой целостности и начинает уборку. */
    public function test_corrupt_storage_fails_with_invalid_content_link(): void {
        global $DB;

        $plan = $this->create_plan();
        $piece = $this->queued_scan($plan, 'node', 'correct');
        $secondbody = ['nodecontentid' => $piece->nodecontentid, 'sortindex' => 1];
        $DB->set_field('smoothlingua_data', 'textvalue', text_storage::encode("\0") . '!', $secondbody);
        worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + 4_000_000_000);
        $failed = $DB->get_record('smoothlingua_imp_piece', ['id' => $piece->id], '*', MUST_EXIST);
        $job = $DB->get_record('smoothlingua_import', ['id' => $plan->importid], '*', MUST_EXIST);
        $this->assertSame('invalidcontentlink', $failed->errorcode);
        $this->assertSame('failed', $failed->status);
        $this->assertNull($failed->taskid);
        $this->assertSame(0, (int) $failed->failures);
        $this->assertSame('invalidcontentlink', $job->errorcode);
        $this->assertSame('failed', $job->terminaltarget);
        $this->assertSame('cleaning', $job->phase);
        $cleanup = ['importid' => $plan->importid, 'phase' => 'cleantree'];
        $this->assertEquals($job->activepieceid, $DB->get_field('smoothlingua_imp_piece', 'id', $cleanup, MUST_EXIST));
    }

    /** Отказ очереди откатывает подготовку урока и сохраняет за той же задачей право повторить порцию. */
    public function test_queue_failure_rolls_back_lesson_and_keeps_retry_checkpoint(): void {
        global $DB;

        $plan = $this->create_plan();
        $piece = $this->queued_scan($plan, 'node', 'correct');
        $pieceid = (int) $piece->id;
        $taskid = (int) $piece->taskid;
        $this->run_with_queue_failure($pieceid, $taskid);
        $retry = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);
        $job = $DB->get_record('smoothlingua_import', ['id' => $plan->importid], '*', MUST_EXIST);
        $this->assertSame('retrying', $retry->status);
        $this->assertSame('retrying', $job->status);
        $this->assertSame('importio', $job->errorcode);
        $this->assertSame('importio', $retry->errorcode);
        $this->assertSame(1, (int) $retry->failures);
        $this->assertEquals($piece->id, $job->activepieceid);
        $this->assertNull($job->terminaltarget);
        foreach (['taskid', 'cursorstate', 'inputoffset', 'outputoffset', 'nodecontentid', 'dataid'] as $name) {
            $this->assertSame($piece->$name, $retry->$name, $name);
        }
        $pieces = ['importid' => $plan->importid];
        $node = ['id' => $piece->nodecontentid];
        $lesson = ['id' => $plan->id];
        $this->assertSame(2, $DB->count_records('smoothlingua_imp_piece', $pieces));
        $this->assertNull($DB->get_field('smoothlingua_nodecontent', 'checkable', $node, MUST_EXIST));
        $this->assertNull($DB->get_field('smoothlingua_imp_lesson', 'timeprepared', $lesson, MUST_EXIST));
        $this->assertSame('building', $DB->get_field('smoothlingua_imp_lesson', 'status', $lesson, MUST_EXIST));

        worker::run($pieceid, $taskid, hrtime(true) + 4_000_000_000);
        $next = $DB->get_record('smoothlingua_imp_piece', $pieces + ['phase' => 'coursepreflight'], '*', MUST_EXIST);
        $activepieceid = $DB->get_field('smoothlingua_import', 'activepieceid', ['id' => $job->id], MUST_EXIST);
        $this->assertEquals($next->id, $activepieceid);
        $this->assertSame('ready', $DB->get_field('smoothlingua_imp_lesson', 'status', $lesson, MUST_EXIST));
        $this->assertNotNull($DB->get_field('smoothlingua_imp_lesson', 'timeprepared', $lesson, MUST_EXIST));
        $this->assertSame('0', (string) $DB->get_field('smoothlingua_nodecontent', 'checkable', $node, MUST_EXIST));
        worker::run($pieceid, $taskid, hrtime(true) + 4_000_000_000);
        $this->assertSame(3, $DB->count_records('smoothlingua_imp_piece', $pieces));
        $this->assertEquals($next, $DB->get_record('smoothlingua_imp_piece', ['id' => $next->id], '*', MUST_EXIST));
    }

    /** Отклоняет следующую постановку Task API до подтверждения результата порции. */
    private function run_with_queue_failure(int $pieceid, int $taskid): void {
        $info = plugin_manager::instance()->get_plugin_info('mod_smoothlingua');
        $deprecated = $info->deprecatedtype;
        $info->deprecatedtype = true;
        try {
            worker::run($pieceid, $taskid, hrtime(true) + 4_000_000_000);
            $this->fail('Отказ очереди должен дойти до обработчика задач Moodle.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('mod_smoothlingua', $exception->module);
            $this->assertSame('importio', $exception->errorcode);
        } finally {
            $info->deprecatedtype = $deprecated;
        }
    }

    /** Воспроизводит подтверждённый выбор резервации после удаления незавершённого дерева. */
    private function queued_reservation_cleanup(stdClass $plan): stdClass {
        global $DB;

        $contentid = staging::begin($plan->id, '1.0', revision_format::MULTIFILL);
        $this->assertTrue(cleanup::discard_content($contentid, 1));
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $plan->importid, 'phase' => 'cleanreserve', 'sortindex' => 2,
            'importlessonid' => $plan->id, 'status' => 'queued', 'timemodified' => time(),
        ]);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', queue::enqueue($pieceid), ['id' => $pieceid]);
        $DB->update_record('smoothlingua_import', [
            'id' => $plan->importid, 'phase' => 'cleaning', 'terminaltarget' => 'failed', 'activepieceid' => $pieceid,
            'errorcode' => 'importactorunavailable', 'userid' => $this->getDataGenerator()->create_user()->id,
        ]);
        return $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);
    }

    /** Проверяет откат освобождения ключа и однократное продвижение допущенной задачи после повтора. */
    public function test_reservation_release_commits_with_the_successor(): void {
        global $DB;

        $plan = $this->create_plan();
        $piece = $this->queued_reservation_cleanup($plan);
        $lesson = $DB->get_record('smoothlingua_lesson', [
            'courseid' => $plan->courseid, 'sourcekey' => $plan->sourcekey,
        ], '*', MUST_EXIST);
        $owner = $DB->get_record('smoothlingua_imp_lesson', ['id' => $plan->id], '*', MUST_EXIST);
        $pieces = ['importid' => $plan->importid];
        $tasks = manager::get_adhoc_tasks(process_import_piece::class);
        $this->run_with_queue_failure((int) $piece->id, (int) $piece->taskid);
        $this->assertEquals($lesson, $DB->get_record('smoothlingua_lesson', ['id' => $lesson->id], '*', MUST_EXIST));
        $this->assertEquals($owner, $DB->get_record('smoothlingua_imp_lesson', ['id' => $plan->id], '*', MUST_EXIST));
        $retry = $DB->get_record('smoothlingua_imp_piece', ['id' => $piece->id], '*', MUST_EXIST);
        $this->assertSame('retrying', $retry->status);
        $this->assertSame('importio', $retry->errorcode);
        $this->assertEquals(1, $retry->failures);
        $this->assertEquals($piece->taskid, $retry->taskid);
        $this->assertEquals($plan->id, $retry->importlessonid);
        $this->assertSame($piece->inputoffset, $retry->inputoffset);
        $active = $DB->get_field('smoothlingua_import', 'activepieceid', ['id' => $plan->importid], MUST_EXIST);
        $this->assertEquals($piece->id, $active);
        $this->assertSame(array_keys($tasks), array_keys(manager::get_adhoc_tasks(process_import_piece::class)));
        $this->assertSame(2, $DB->count_records('smoothlingua_imp_piece', $pieces));

        worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + 4_000_000_000);
        $this->assertFalse($DB->record_exists('smoothlingua_lesson', [
            'courseid' => $plan->courseid, 'sourcekey' => $plan->sourcekey,
        ]));
        $this->assertNull($DB->get_field('smoothlingua_imp_lesson', 'lessonid', ['id' => $plan->id], MUST_EXIST));
        $next = $DB->get_record('smoothlingua_imp_piece', $pieces + ['phase' => 'cleanasset'], '*', MUST_EXIST);
        $job = $DB->get_record('smoothlingua_import', ['id' => $plan->importid], '*', MUST_EXIST);
        $this->assertEquals($next->id, $job->activepieceid);
        $this->assertSame('importactorunavailable', $job->errorcode);
        worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + 4_000_000_000);
        $this->assertSame(3, $DB->count_records('smoothlingua_imp_piece', $pieces));
        $this->assertEquals($next, $DB->get_record('smoothlingua_imp_piece', ['id' => $next->id], '*', MUST_EXIST));
        $queued = manager::get_adhoc_tasks(process_import_piece::class);
        $added = array_diff_key($queued, $tasks);
        $this->assertCount(1, $added);
        $successor = reset($added);
        $this->assertEquals($next->taskid, $successor->get_id());
        $this->assertEquals($next->id, $successor->get_custom_data()->pieceid);
    }

    /** Занятый курс откладывает уборку до проверки принадлежности выбранного плана. */
    public function test_course_lock_precedes_validation_of_selected_plan(): void {
        global $DB;

        set_config('lock_factory', db_record_lock_factory::class);
        $plan = $this->create_plan();
        $piece = $this->queued_reservation_cleanup($plan);
        $foreign = $this->create_plan('Another lesson');
        $foreignpiece = $this->queued_reservation_cleanup($foreign);
        $owners = $DB->get_records('smoothlingua_lesson', [], 'id');
        $job = $DB->get_record('smoothlingua_import', ['id' => $plan->importid], '*', MUST_EXIST);
        $selector = ['id' => $piece->id];
        $DB->set_field('smoothlingua_imp_piece', 'importlessonid', $foreign->id, $selector);
        $lock = deletion_fence::lock_course((int) $job->courseid, 0, 60);
        $this->assertNotFalse($lock);
        try {
            worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + 4_000_000_000);
        } finally {
            $lock->release();
        }
        $deferred = $DB->get_record('smoothlingua_imp_piece', $selector, '*', MUST_EXIST);
        $this->assertSame('importdefer_lock', $deferred->errorcode);
        $this->assertEquals(0, $deferred->attempts);
        $this->assertNotEquals($piece->taskid, $deferred->taskid);
        worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + 4_000_000_000);
        $this->assertEquals($deferred, $DB->get_record('smoothlingua_imp_piece', $selector, '*', MUST_EXIST));

        worker::run((int) $piece->id, (int) $deferred->taskid, hrtime(true) + 4_000_000_000);
        $closed = $DB->get_record('smoothlingua_imp_piece', $selector, '*', MUST_EXIST);
        $this->assertSame('failed', $closed->status);
        $this->assertSame('importworkspacemissing', $closed->errorcode);
        $this->assertNull($closed->taskid);
        $this->assertEquals(0, $closed->attempts);
        $this->assertEquals($foreign->id, $closed->importlessonid);
        $this->assertEquals($owners, $DB->get_records('smoothlingua_lesson', [], 'id'));
        $this->assertEquals($foreignpiece, $DB->get_record('smoothlingua_imp_piece', ['id' => $foreignpiece->id]));
        $active = $DB->get_field('smoothlingua_import', 'activepieceid', ['id' => $job->id], MUST_EXIST);
        $cleanup = $DB->get_record('smoothlingua_imp_piece', [
            'id' => $active, 'importid' => $job->id, 'phase' => 'cleantree', 'status' => 'queued',
        ], '*', MUST_EXIST);
        $this->assertNull($cleanup->importlessonid);
        $this->assertGreaterThan(0, (int) $cleanup->taskid);
    }

    /** Другой владелец ключа урока не позволяет снять подтверждённую резервацию. */
    public function test_selected_reservation_waits_for_its_lesson_lock(): void {
        global $DB;

        $plan = $this->create_plan();
        $piece = $this->queued_reservation_cleanup($plan);
        $other = $this->create_plan();
        $otherpiece = $this->queued_reservation_cleanup($other);
        self::assertSame($plan->sourcekey, $other->sourcekey);
        self::assertNotSame($plan->courseid, $other->courseid);
        $config = $DB->export_dbconfig();
        $connection = \moodle_database::get_driver_instance($config->dbtype, $config->dblibrary);
        $this->assertNotNull($connection);
        $connection->connect(
            $config->dbhost,
            $config->dbuser,
            $config->dbpass,
            $config->dbname,
            $config->prefix,
            $config->dboptions ?? null,
        );
        try {
            // Фабрика Moodle запоминает соединение при создании. Работник использует исходную сессию.
            $original = $DB;
            try {
                $DB = $connection;
                $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
            } finally {
                $DB = $original;
            }
            $lock = $factory->get_lock(identity::lesson_lock_key($plan->courseid, $plan->sourcekey), 0, 60);
            $this->assertNotFalse($lock);
            try {
                worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + 4_000_000_000);
                worker::run((int) $otherpiece->id, (int) $otherpiece->taskid, hrtime(true) + 4_000_000_000);
                self::assertFalse($DB->record_exists('smoothlingua_lesson', [
                    'courseid' => $other->courseid, 'sourcekey' => $plan->sourcekey,
                ]));
            } finally {
                $lock->release();
            }
        } finally {
            $connection->dispose();
        }
        $deferred = $DB->get_record('smoothlingua_imp_piece', ['id' => $piece->id], '*', MUST_EXIST);
        $this->assertSame('importdefer_lock', $deferred->errorcode);
        $this->assertNotEquals($piece->taskid, $deferred->taskid);
        $this->assertEquals($plan->id, $deferred->importlessonid);
        $this->assertEquals(0, $deferred->attempts);
        $this->assertTrue($DB->record_exists('smoothlingua_lesson', [
            'courseid' => $plan->courseid, 'sourcekey' => $plan->sourcekey,
        ]));
        worker::run((int) $piece->id, (int) $deferred->taskid, hrtime(true) + 4_000_000_000);
        $this->assertFalse($DB->record_exists('smoothlingua_lesson', [
            'courseid' => $plan->courseid, 'sourcekey' => $plan->sourcekey,
        ]));
        $continuation = ['importid' => $plan->importid, 'phase' => 'cleanasset'];
        $this->assertSame(1, $DB->count_records('smoothlingua_imp_piece', $continuation));
    }

    /** Проверяет фильтр на значениях, которые штатный источник диагностик не отправляет. */
    public function test_diagnostic_discards_arbitrary_fields_and_untyped_positions(): void {
        $job = (object) ['id' => 1, 'courseid' => 2];
        $piece = (object) ['phase' => 'lessonready', 'importlessonid' => null, 'planscopeid' => null];
        $input = [
            'nodesourceid' => str_repeat('雪', 43691), 'bodyindex' => '2', 'byteoffset' => 0, 'line' => true,
            'column' => ['7'], 'body' => 'private-body', 'answers' => ['private-answer'], 'extra' => 'private-extra',
        ];
        $method = new \ReflectionMethod(worker::class, 'diagnostic');
        $diagnostic = $method->invoke(null, $job, $piece, $input);
        $this->assertSame(0, $diagnostic['byteoffset']);
        foreach (['nodesourceid', 'bodyindex', 'line', 'column'] as $name) {
            $this->assertArrayHasKey($name, $diagnostic);
            $this->assertNull($diagnostic[$name], $name);
        }
        foreach (['body', 'answers', 'extra'] as $name) {
            $this->assertArrayNotHasKey($name, $diagnostic);
        }
        $limitid = str_repeat('雪', 43690) . "\r\n";
        $absent = $method->invoke(null, $job, $piece, ['nodesourceid' => $limitid]);
        $this->assertSame($limitid, $absent['nodesourceid']);
        foreach (['bodyindex', 'byteoffset', 'line', 'column'] as $name) {
            $this->assertArrayHasKey($name, $absent);
            $this->assertNull($absent[$name], $name);
        }
    }
}
