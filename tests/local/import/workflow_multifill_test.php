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

use core\lock\lock;
use core\lock\lock_config;
use core\task\manager;
use mod_smoothlingua\local\content\staging;
use mod_smoothlingua\task\process_import_piece;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Проверяет журнал отказов и подтверждение порций подготовки через Moodle DML.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(workflow::class)]
final class workflow_multifill_test extends \advanced_testcase {
    /** @var int Активное задание. */
    private int $importid;

    /** @var int Первоначальная порция подготовки. */
    private int $pieceid;

    /** @var lock|null Блокировка, которую удерживает вызывающая сторона workflow. */
    private ?lock $joblock = null;

    /** @var int Лимит декодированных байтов исходного идентификатора. */
    private const int SOURCE_ID_LIMIT = 131072;

    /** Создаёт одно активное задание и постановку первого исполнителя. */
    protected function setUp(): void {
        parent::setUp();
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        $this->importid = (int) $DB->insert_record('smoothlingua_import', [
            'userid' => $USER->id,
            'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'workflow.zip',
            'zipbytes' => 100,
            'mode' => 'add',
            'phase' => 'preparing',
            'status' => 'running',
            'timecreated' => 1,
            'timemodified' => 1,
        ]);
        $this->pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $this->importid,
            'sortindex' => 1,
            'phase' => 'lessonready',
            'status' => 'running',
            'operationstarted' => 1,
            'timemodified' => 1,
        ]);
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $joblock = $factory->get_lock('job:' . $this->importid, 0, 15);
        self::assertInstanceOf(lock::class, $joblock);
        $this->joblock = $joblock;
        $DB->set_field('smoothlingua_imp_piece', 'taskid', queue::enqueue($this->pieceid), ['id' => $this->pieceid]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $this->pieceid, ['id' => $this->importid]);
    }

    /** Возвращает блокировку после проверки. */
    protected function tearDown(): void {
        $this->joblock?->release();
        parent::tearDown();
    }

    /** На пределе размера ID сохраняется побайтно до окончательного отказа задания. */
    public function test_terminal_failure_preserves_exact_source_id_and_first_diagnostic(): void {
        $prefix = "  Узел/🧪\n\t\"";
        $suffix = "é/終  ";
        $nodesourceid = $prefix . str_repeat("\0", self::SOURCE_ID_LIMIT - strlen($prefix . $suffix)) . $suffix;
        $expected = [
            'operation' => 'lessonready',
            'entryname' => 'lessons/Урок.json',
            'field' => 'body',
            'reason' => 'nestedbrace',
            'nodesourceid' => $nodesourceid,
            'bodyindex' => 2,
            'byteoffset' => 19,
            'line' => 3,
            'column' => 7,
        ];
        workflow::fail($this->pieceid, 'multifillmarkup', $expected + [
            'body' => 'fixture body payload',
            'answers' => ['fixture answer payload'],
            'path' => '/fixture/private/lesson.json',
        ]);

        $diagnostic = $this->failure_diagnostic('multifillmarkup');
        foreach ($expected as $field => $value) {
            self::assertSame($value, $diagnostic[$field] ?? null, $field);
        }
        foreach (['body', 'answers', 'path'] as $field) {
            self::assertArrayNotHasKey($field, $diagnostic);
        }
        $job = $this->job();
        self::assertGreaterThan(self::SOURCE_ID_LIMIT, strlen($job->errorparams));
        self::assertSame('cleaning', $job->phase);
        self::assertSame('queued', $job->status);
        self::assertSame('failed', $job->terminaltarget);
        $cleanup = $this->piece((int) $job->activepieceid);
        self::assertSame('cleantree', $cleanup->phase);
        $firsttaskid = $this->assert_queued_task($cleanup);

        workflow::fail($this->pieceid, 'importio', ['operation' => 'lessonready']);
        self::assertEquals($job, $this->job());
        workflow::defer((int) $cleanup->id, 'budget', time() + 5);
        $retry = $this->piece((int) $cleanup->id);
        self::assertSame('retrying', $retry->status);
        self::assertNotSame($firsttaskid, $this->assert_queued_task($retry));
        self::assertSame($job->errorparams, $this->job()->errorparams);

        workflow::fail((int) $retry->id, 'importprofilelimit', ['operation' => 'cleantree', 'reason' => 'budget']);
        $blocked = $this->job();
        self::assertSame('cleanupblocked', $blocked->status);
        self::assertSame('failed', $blocked->terminaltarget);
        self::assertEquals($cleanup->id, $blocked->activepieceid);
        self::assertNull($blocked->nextcheck);
        self::assertNull($blocked->timecleaned);
        $blockedpiece = $this->piece((int) $blocked->activepieceid);
        self::assertSame('importprofilelimit', $blockedpiece->errorcode);
        self::assertNull($blockedpiece->taskid);
        self::assertSame($job->errorparams, $blocked->errorparams);
        self::assertSame($diagnostic, $this->failure_diagnostic('multifillmarkup'));
    }

    /** Проверяет верхнюю границу в байтах и строгий тип новых полей журнала. */
    #[DataProvider('invalid_source_ids')]
    public function test_failure_diagnostic_rejects_invalid_values(mixed $nodesourceid): void {
        workflow::fail($this->pieceid, 'multifillmarkup', [
            'operation' => 'lessonready',
            'nodesourceid' => $nodesourceid,
            'bodyindex' => '2',
            'byteoffset' => 0,
            'line' => true,
            'column' => [4],
        ]);
        $diagnostic = $this->failure_diagnostic('multifillmarkup');
        self::assertSame('lessonready', $diagnostic['operation']);
        self::assertSame(0, $diagnostic['byteoffset'] ?? null);
        foreach (['nodesourceid', 'bodyindex', 'line', 'column'] as $field) {
            self::assertNull($diagnostic[$field] ?? null, $field);
        }
    }

    /** @return array<string,array{mixed}> Недопустимые значения исходного ID. */
    public static function invalid_source_ids(): array {
        return [
            'на один байт длиннее лимита' => [str_repeat('é', intdiv(self::SOURCE_ID_LIMIT, 2)) . 'b'],
            'некорректный UTF-8' => ["lesson-\xc3\x28"],
            'числовой ID' => [123],
        ];
    }

    /** Ограничение профиля сохраняет ID и предел без координат синтаксической ошибки. */
    public function test_profile_failure_preserves_source_id_without_syntax_coordinates(): void {
        $expected = [
            'operation' => 'lessonready',
            'entryname' => 'lessons/l003.json',
            'nodesourceid' => str_repeat('узел', 400) . "\0末",
            'reason' => 'multifillbodybytes',
            'limit' => 65536,
            'actual' => 65537,
        ];
        workflow::fail($this->pieceid, 'importprofilelimit', $expected);

        $diagnostic = $this->failure_diagnostic('importprofilelimit');
        foreach ($expected as $field => $value) {
            self::assertSame($value, $diagnostic[$field] ?? null, $field);
        }
        foreach (['bodyindex', 'byteoffset', 'line', 'column'] as $field) {
            self::assertNull($diagnostic[$field] ?? null, $field);
        }
    }

    /** Семантические поля совместимы со старым набором строк и целых чисел. */
    public function test_legacy_schema_failure_keeps_original_fields_and_string_bound(): void {
        $pointer = '/' . str_repeat('界', 1023);
        $expected = [
            'operation' => 'lessonvalidate',
            'entryname' => 'lessons/l004.json',
            'pointer' => $pointer,
            'field' => 'data',
            'subjectid' => 42,
            'limit' => 8,
            'actual' => 9,
            'reason' => 'required',
            'firstindex' => 0,
            'secondindex' => 3,
        ];
        workflow::fail($this->pieceid, 'jsonschemainvalid', ['pointer' => $pointer . 'cut'] + $expected);

        $diagnostic = $this->failure_diagnostic('jsonschemainvalid');
        foreach ($expected as $field => $value) {
            self::assertSame($value, $diagnostic[$field] ?? null, $field);
        }
        foreach (['nodesourceid', 'bodyindex', 'byteoffset', 'line', 'column'] as $field) {
            self::assertNull($diagnostic[$field] ?? null, $field);
        }
    }

    /** Неактивная порция не меняет журнал, а прерванный отказ можно записать повторно. */
    public function test_unowned_piece_and_interrupted_failure_leave_the_journal_unchanged(): void {
        global $DB;

        $this->preventResetByRollback();
        $staleid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $this->importid,
            'sortindex' => 2,
            'phase' => 'lessonready',
            'status' => 'queued',
            'timemodified' => 1,
        ]);
        $job = $this->job();
        $piece = $this->piece($this->pieceid);
        $stale = $this->piece($staleid);
        $queued = $DB->count_records('task_adhoc', ['component' => 'mod_smoothlingua']);
        $params = ['operation' => 'lessonready', 'nodesourceid' => 'узел', 'bodyindex' => 1];
        workflow::fail($staleid, 'multifillmarkup', $params);
        self::assertEquals($job, $this->job());
        self::assertEquals($stale, $this->piece($staleid));

        $this->interrupted_transaction(function () use ($params): void {
            workflow::fail($this->pieceid, 'multifillmarkup', $params);
            self::assertSame('cleaning', $this->job()->phase);
            $this->assert_queued_task($this->piece((int) $this->job()->activepieceid));
        });
        self::assertEquals($job, $this->job());
        self::assertEquals($piece, $this->piece($this->pieceid));
        self::assertSame(2, $DB->count_records('smoothlingua_imp_piece', ['importid' => $this->importid]));
        self::assertSame($queued, $DB->count_records('task_adhoc', ['component' => 'mod_smoothlingua']));

        workflow::fail($this->pieceid, 'multifillmarkup', $params);
        self::assertSame('узел', $this->failure_diagnostic('multifillmarkup')['nodesourceid'] ?? null);
        self::assertSame(3, $DB->count_records('smoothlingua_imp_piece', ['importid' => $this->importid]));
        self::assertSame($queued + 1, $DB->count_records('task_adhoc', ['component' => 'mod_smoothlingua']));
    }

    /** Вывод, закрытие порции и продолжение lessonready подтверждаются вместе. */
    public function test_lessonready_continuation_commits_with_staged_data_and_ignores_replay(): void {
        global $DB;

        $this->preventResetByRollback();
        [$contentid, $position] = $this->stage_multifill_body();
        $input = ['cursorstate' => 'mf-keys', 'inputoffset' => 3, 'outputoffset' => 3] + $position;
        $DB->update_record('smoothlingua_imp_piece', ['id' => $this->pieceid] + $input);
        $checkpoint = ['cursorstate' => 'mf-pair', 'inputoffset' => 8, 'outputoffset' => 3] + $position;
        $write = function () use ($contentid, $checkpoint): void {
            staging::append($checkpoint['importlessonid'], $contentid, [[
                'kind' => 'data', 'pagesortindex' => 0, 'nodesortindex' => 0, 'sortindex' => 268435459,
                'parentsortindex' => null, 'datatype' => 'text', 'datarole' => 'gap', 'textvalue' => '_____', 'hint' => '',
            ]], null);
            workflow::advance($this->pieceid, 'lessonready', ['status' => 'advanced'] + $checkpoint);
        };
        $gap = ['nodecontentid' => $position['nodecontentid'], 'datarole' => 'gap'];
        $before = $this->piece($this->pieceid);
        $queued = $DB->count_records('task_adhoc', ['component' => 'mod_smoothlingua']);
        $this->interrupted_transaction($write);
        self::assertFalse($DB->record_exists('smoothlingua_data', $gap));
        self::assertEquals($before, $this->piece($this->pieceid));
        self::assertSame($this->pieceid, (int) $this->job()->activepieceid);
        self::assertSame($queued, $DB->count_records('task_adhoc', ['component' => 'mod_smoothlingua']));

        $transaction = $DB->start_delegated_transaction();
        try {
            $write();
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
        self::assertSame(1, $DB->count_records('smoothlingua_data', $gap));
        $this->assert_confirmed_continuation($checkpoint);

        workflow::advance($this->pieceid, 'lessonready', $input);
        self::assertSame(2, $DB->count_records('smoothlingua_imp_piece', ['importid' => $this->importid]));
        self::assertSame($queued + 1, $DB->count_records('task_adhoc', ['component' => 'mod_smoothlingua']));
        $this->assert_confirmed_continuation($checkpoint);
    }

    /** @return array{int,array<string,int|null>} Дерево и курсор исходного тела. */
    private function stage_multifill_body(): array {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $DB->set_field('smoothlingua_import', 'courseid', $course->id, ['id' => $this->importid]);
        $scopeid = (int) $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $this->importid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
        ]);
        $lessonid = (int) $DB->insert_record('smoothlingua_imp_lesson', [
            'importid' => $this->importid, 'planscopeid' => $scopeid, 'entryname' => 'lessons/l001.json',
            'sourceid' => 'l', 'sourcekey' => hash('sha256', 'l'), 'version' => 1, 'title' => 'Lesson',
            'linecount' => 1, 'sourcecreatedat' => '2025-03-02T03:04:05Z', 'sortindex' => 0, 'status' => 'planned',
        ]);
        $contentid = staging::begin($lessonid, '1.0');
        $position = staging::append($lessonid, $contentid, [
            ['kind' => 'page', 'sortindex' => 0, 'sourceid' => 'P', 'title' => null],
            [
                'kind' => 'node', 'sortindex' => 0, 'sourceid' => 'N', 'nodetype' => 'multifill',
                'pagesortindex' => 0, 'parentsortindex' => null, 'speaking' => null, 'stepped' => null, 'checkable' => null,
            ],
            [
                'kind' => 'data', 'pagesortindex' => 0, 'nodesortindex' => 0, 'sortindex' => 0,
                'parentsortindex' => null, 'datatype' => 'text', 'datarole' => 'body', 'textvalue' => 'At _____{A}', 'hint' => '',
            ],
        ], ['pagesortindex' => 0, 'nodesortindex' => 0, 'datasortindex' => 0]);
        return [$contentid, ['planscopeid' => $scopeid, 'importlessonid' => $lessonid] + $position];
    }

    /**
     * Моделирует обрыв после DML и до подтверждения внешней транзакции worker.
     *
     * @param callable():void $operation Операция перед обрывом.
     */
    private function interrupted_transaction(callable $operation): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $interrupt = new RuntimeException('fixture interrupted before commit');
        try {
            try {
                $operation();
                throw $interrupt;
            } catch (Throwable $failure) {
                $transaction->rollback($failure);
            }
        } catch (RuntimeException $failure) {
            self::assertSame($interrupt, $failure);
        }
    }

    /** @return stdClass Сводная строка задания. */
    private function job(): stdClass {
        global $DB;
        return $DB->get_record('smoothlingua_import', ['id' => $this->importid], '*', MUST_EXIST);
    }

    /**
     * Читает состояние порции журнала.
     *
     * @param int $pieceid Идентификатор порции.
     * @return stdClass Строка порции.
     */
    private function piece(int $pieceid): stdClass {
        global $DB;
        return $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);
    }

    /**
     * Сверяет диагностический JSON в сводке и закрытой порции.
     *
     * @param string $code Ожидаемый код отказа.
     * @return array<string,mixed> Декодированная диагностика.
     */
    private function failure_diagnostic(string $code): array {
        $piece = $this->piece($this->pieceid);
        $job = $this->job();
        self::assertSame('failed', $piece->status);
        self::assertNull($piece->taskid);
        self::assertSame(0, (int) $piece->operationstarted);
        self::assertSame($code, $piece->errorcode);
        self::assertSame($code, $job->errorcode);
        self::assertIsString($job->errorparams);
        $diagnostic = json_decode($job->errorparams, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($diagnostic);
        self::assertSame($diagnostic, json_decode($piece->errorparams, true, 512, JSON_THROW_ON_ERROR));
        return $diagnostic;
    }

    /**
     * Проверяет, что ID разрешённой задачи указывает на эту порцию в Core Task API.
     *
     * @param stdClass $piece Порция со своей задачей.
     * @return int Идентификатор задачи Moodle.
     */
    private function assert_queued_task(stdClass $piece): int {
        global $DB;

        $record = $DB->get_record('task_adhoc', ['id' => $piece->taskid], '*', MUST_EXIST);
        $task = manager::adhoc_task_from_record($record);
        self::assertInstanceOf(process_import_piece::class, $task);
        self::assertSame('mod_smoothlingua', $task->get_component());
        self::assertSame((int) $piece->id, $task->get_custom_data()->pieceid);
        return (int) $record->id;
    }

    /**
     * Сверяет одну подтверждённую позицию на обеих сторонах перехода.
     *
     * @param array<string,int|string|null> $checkpoint Подтверждённая позиция.
     */
    private function assert_confirmed_continuation(array $checkpoint): void {
        $job = $this->job();
        $origin = $this->piece($this->pieceid);
        $next = $this->piece((int) $job->activepieceid);
        self::assertSame('preparing', $job->phase);
        self::assertSame('queued', $job->status);
        self::assertSame('done', $origin->status);
        self::assertNull($origin->taskid);
        self::assertSame('lessonready', $next->phase);
        self::assertSame('queued', $next->status);
        self::assertSame(2, (int) $next->sortindex);
        foreach ([$origin, $next] as $piece) {
            foreach ($checkpoint as $field => $expected) {
                $actual = $piece->$field;
                self::assertSame($expected, is_int($expected) && $actual !== null ? (int) $actual : $actual, $field);
            }
            foreach (['assetid', 'assetstart', 'assetend', 'snapshotpieceid'] as $field) {
                self::assertNull($piece->$field, $field);
            }
        }
        $this->assert_queued_task($next);
    }
}
