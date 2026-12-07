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

use core\plugin_manager;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\staging;
use mod_smoothlingua\local\content\text_storage;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

/**
 * Проверки переходов задания при ошибках подготовки multifill.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(worker::class)]
final class worker_multifill_test extends \advanced_testcase {
    /** Создаёт план одного урока без ZIP для запуска с подтверждённой позиции разбора. */
    private function create_plan(): stdClass {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $importid = (int) $DB->insert_record('smoothlingua_import', [
            'userid' => $USER->id, 'draftitemid' => file_get_unused_draft_itemid(),
            'courseid' => $course->id, 'zipname' => 'unit.zip', 'zipbytes' => 100,
            'phase' => 'preparing', 'status' => 'queued', 'mode' => 'add',
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $scopeid = (int) $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $importid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
        ]);
        $plan = (object) [
            'importid' => $importid, 'planscopeid' => $scopeid, 'sourceid' => 'Lesson',
            'sourcekey' => identity::lesson_key('Lesson'), 'entryname' => 'l004.json', 'version' => 1,
            'title' => 'Test', 'linecount' => 2, 'sourcecreatedat' => '2025-03-02T03:04:05Z',
            'sortindex' => 0, 'status' => 'planned',
        ];
        $plan->id = (int) $DB->insert_record('smoothlingua_imp_lesson', $plan);
        $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $importid, 'phase' => 'copyzip', 'sortindex' => 1, 'status' => 'done',
            'cursorstate' => 'multifill-v1', 'timemodified' => time(),
        ]);
        return $plan;
    }

    /** Возобновляет подготовку перед вторым body, после подтверждения первого обычного пропуска. */
    private function queued_scan(stdClass $plan, string $nodeid, string $secondbody): stdClass {
        global $DB;

        $contentid = staging::begin($plan->id, '1.0');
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
        // Core отклоняет следующую задачу после записи готовности урока и до фиксации её порции.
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
