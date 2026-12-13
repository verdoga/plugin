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

use mod_smoothlingua\fixture_data;
use core\exception\moodle_exception;
use mod_smoothlingua\local\import\deadline;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../../fixture_data.php');

/**
 * Проверки семантической подготовки между выдачей записей урока и подтверждением готовности.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(multifill_preparation::class)]
final class multifill_preparation_test extends \advanced_testcase {
    /** @var array Начальная позиция после подтверждения конца исходного урока. */
    private const array START = [
        'cursorstate' => null, 'nodecontentid' => null, 'dataid' => null, 'inputoffset' => 0, 'outputoffset' => 0,
    ];

    /** @var int Урок плана, которому принадлежит дерево. */
    private int $planid;

    /** @var int Подготавливаемая ревизия. */
    private int $contentid;

    /** Создаёт реальный курс, план и резервирует новую ревизию штатной операцией хранилища. */
    private function tree(string $sourceid = 'Lesson-M'): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $importid = $DB->insert_record('smoothlingua_import', [
            'userid' => $USER->id, 'draftitemid' => file_get_unused_draft_itemid(), 'courseid' => $course->id,
            'mode' => 'add', 'phase' => 'preparing', 'status' => 'running', 'zipname' => 'lesson.zip',
            'zipbytes' => 256, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $scopeid = $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $importid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
            'sectionid' => $DB->get_field('course_sections', 'id', ['course' => $course->id, 'section' => 0], MUST_EXIST),
        ]);
        $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $importid, 'sortindex' => 1, 'phase' => 'copyzip', 'status' => 'done',
            'cursorstate' => 'multifill-v1', 'inputoffset' => 256, 'outputoffset' => 256, 'timemodified' => 1,
        ]);
        $this->planid = (int) $DB->insert_record('smoothlingua_imp_lesson', [
            'importid' => $importid, 'planscopeid' => $scopeid, 'sourceid' => $sourceid,
            'sourcekey' => identity::lesson_key($sourceid), 'entryname' => 'l001.json', 'version' => 1,
            'title' => 'Lesson', 'linecount' => 10, 'sourcecreatedat' => '2025-01-01T00:00:00Z',
            'sortindex' => 0, 'status' => 'planned',
        ]);
        $this->contentid = staging::begin($this->planid, '1.0');
        staging::append($this->planid, $this->contentid, [
            ['kind' => 'page', 'sortindex' => 0, 'sourceid' => 'Page', 'title' => null],
        ], null);
    }

    /** Размещает ноду тем же событием, которое возвращает разбор JSON. */
    private function node(string $id, int $index, ?int $parent = null, ?bool $flag = null, string $type = 'multifill'): int {
        $position = ['pagesortindex' => 0, 'nodesortindex' => $index, 'datasortindex' => null];
        $cursor = staging::append($this->planid, $this->contentid, [[
            'kind' => 'node', 'pagesortindex' => 0, 'sourceid' => $id, 'sortindex' => $index,
            'parentsortindex' => $parent, 'nodetype' => $type, 'speaking' => null, 'stepped' => null, 'checkable' => $flag,
        ]], $position);
        return $cursor['nodecontentid'];
    }

    /**
     * Воспроизводит строку подготовленных данных после lessonemit, сохраняя физические ID исходных ключей.
     *
     * @param list<string> $answers Исходный Data.answers.
     */
    private function data(
        int $node,
        int $index,
        ?string $value,
        array $answers = [],
        string $hint = '',
        string $type = 'text',
        string $role = 'body',
        ?int $parent = null,
    ): int {
        global $DB;
        $id = (int) $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $node, 'sortindex' => $index, 'parentid' => $parent, 'datatype' => $type,
            'datarole' => $role, 'textvalue' => text_storage::encode($value), 'hint' => text_storage::encode($hint),
        ]);
        foreach ($answers as $order => $answer) {
            $DB->insert_record('smoothlingua_answerkey', [
                'dataid' => $id, 'sortindex' => $order, 'answertext' => text_storage::encode($answer),
            ]);
        }
        return $id;
    }

    /** Сохраняет форму и типы значений checkpoint на границе независимых вызовов. */
    private function step(array $cursor = self::START, ?int $until = null): array {
        global $DB;
        $transaction = $DB->is_transaction_started() ? null : $DB->start_delegated_transaction();
        try {
            $result = multifill_preparation::advance(
                $this->planid,
                $this->contentid,
                $cursor,
                deadline::profile(),
                $until ?? deadline::from_cli_request(microtime(true)),
            );
        } catch (\Throwable $exception) {
            $transaction?->rollback($exception);
            throw $exception;
        }
        $transaction?->allow_commit();
        $this->assertEqualsCanonicalizing(array_keys(self::START + ['status' => '']), array_keys($result));
        $this->assertContains($result['status'], ['advanced', 'done', 'deferred']);
        foreach (['inputoffset', 'outputoffset'] as $name) {
            $this->assertIsInt($result[$name]);
            $this->assertGreaterThanOrEqual(0, $result[$name]);
        }
        foreach (['nodecontentid', 'dataid'] as $name) {
            $this->assertTrue($result[$name] === null || is_int($result[$name]));
        }
        $this->assertTrue($result['cursorstate'] === null || is_string($result['cursorstate']));
        if ($result['cursorstate'] !== null) {
            $this->assertLessThanOrEqual(24, strlen($result['cursorstate']));
        }
        $next = array_intersect_key($result, self::START);
        if ($result['status'] === 'advanced') {
            $this->assertNotEquals($cursor, $next);
        } else if ($result['status'] === 'deferred') {
            $this->assertEquals($cursor, $next);
        }
        return $result;
    }

    /** Доходит до запрошенной подтверждённой позиции при достаточном времени каждого запуска. */
    private function run_until(?string $state = null, array $cursor = self::START): array {
        for ($count = 0; $count < 5000; $count++) {
            $result = $this->step($cursor);
            $cursor = array_intersect_key($result, self::START);
            if ($result['status'] === 'done') {
                $this->assertNull($state, 'Preparation finished before the expected checkpoint.');
                return $cursor;
            }
            $this->assertSame('advanced', $result['status']);
            if ($state !== null && $cursor['cursorstate'] === $state) {
                return $cursor;
            }
        }
        $this->fail('Preparation did not finish.');
    }

    /** Получает точные строки всех ключей ноды, включая первичный ключ, связь и порядок. */
    private function keys(int $node): array {
        global $DB;
        return $DB->get_records_sql(
            'SELECT a.id, a.dataid, a.sortindex, a.answertext
               FROM {smoothlingua_answerkey} a
               JOIN {smoothlingua_data} d ON d.id = a.dataid
              WHERE d.nodecontentid = :node
           ORDER BY d.sortindex, a.sortindex',
            ['node' => $node],
        );
    }

    /** Подготавливает снимок содержимого одной ноды для проверки физического отката и повтора. */
    private function snapshot(int $node): array {
        global $DB;
        return [
            $DB->get_record('smoothlingua_nodecontent', ['id' => $node], '*', MUST_EXIST),
            $DB->get_records('smoothlingua_data', ['nodecontentid' => $node], 'sortindex'),
            $this->keys($node),
        ];
    }

    /** Возвращает производные поля, отсортированные по позиции в выходном хранимом тексте. */
    private function gaps(int $node): array {
        global $DB;
        return array_values($DB->get_records('smoothlingua_data', ['nodecontentid' => $node, 'datarole' => 'gap'], 'sortindex'));
    }

    /** Проверяет один ключевой инвариант: каждый пропуск имеет свой упорядоченный массив ответов. */
    private function assert_gap(\stdClass $row, int $byteoffset, array $answers): void {
        global $DB;
        $this->assertSame(268435456 + $byteoffset, (int) $row->sortindex);
        $this->assertSame('text', $row->datatype);
        $this->assertNull($row->parentid);
        $this->assertSame('_____', text_storage::decode($row->textvalue));
        $this->assertSame('', text_storage::decode($row->hint));
        $keys = array_values($DB->get_records('smoothlingua_answerkey', ['dataid' => $row->id], 'sortindex'));
        $this->assertCount(count($answers), $keys);
        foreach ($answers as $index => $answer) {
            $this->assertSame($index, (int) $keys[$index]->sortindex);
            $this->assertSame($answer, text_storage::decode($keys[$index]->answertext));
        }
    }

    /** Пустая, обычная и вложенная проверяемая ноды вычисляют флаг независимо от соседей. */
    public function test_plain_and_nested_nodes(): void {
        global $DB;
        $this->tree();
        $this->assertSame('multifill-v1', multifill_preparation::IMPORT_CURSOR);
        $empty = $this->node('No body', 0, flag: true);
        $plain = $this->node('Bare', 1, flag: true);
        $this->data($plain, 0, "α  _____ {text}\r\n\t", ['orig'], 'plain hint');
        $this->data($plain, 1, '');
        $this->data($plain, 2, '\_____');
        $nested = $this->node('Nested', 2, 1);
        $this->data($nested, 0, '_____{child}');
        $question = $this->node('Question', 3, flag: true, type: 'question');
        $this->data($question, 0, '_____{not a multifill');
        $oldplain = $this->snapshot($plain);
        $oldquestion = $this->snapshot($question);
        $this->run_until();
        foreach ([$empty, $plain] as $node) {
            $flag = $DB->get_field('smoothlingua_nodecontent', 'checkable', ['id' => $node], MUST_EXIST);
            $this->assertSame('0', (string) $flag);
            $this->assertSame([], $this->gaps($node));
        }
        $this->assertFalse($DB->record_exists('smoothlingua_data', ['nodecontentid' => $empty]));
        $this->assertEquals(array_slice($oldplain, 1), array_slice($this->snapshot($plain), 1));
        $this->assertEquals($oldquestion, $this->snapshot($question));
        $this->assertEquals(1, $DB->get_field('smoothlingua_nodecontent', 'checkable', ['id' => $nested]));
        $this->assertCount(1, $this->gaps($nested));
        $this->assert_gap($this->gaps($nested)[0], 0, ['child']);
    }

    /** Два режима и оба допустимых варианта наполнения коллекции. */
    public static function neighbouring_data(): array {
        return [
            'checked with child' => [true, true], 'checked with empty collection' => [true, false],
            'mixed with child' => [false, true], 'mixed with empty collection' => [false, false],
        ];
    }

    /** Первый и поздние body сохраняют исходные ID, ключи и подсказки среди коллекции и медиа. */
    #[DataProvider('neighbouring_data')]
    public function test_multiple_bodies_and_other_data(bool $checked, bool $withchild): void {
        global $DB;
        $this->tree();
        $node = $this->node('M', 0, flag: $checked ? null : true);
        $source = fixture_data::cases('phpunit/content/multifill-neighbours.json', [
            'first', 'media', 'collection', 'inside', 'hint', 'empty', 'later',
        ]);
        [$prefix, $suffix, $answers, $hint] = $source['first'];
        $first = $this->data($node, 0, $prefix . $suffix, $answers, $hint);
        $media = $this->data($node, 1, ...$source['media'], type: 'media');
        $collection = $this->data($node, 2, ...$source['collection'], type: 'collection');
        if ($withchild) {
            $this->data($node, 3, ...$source['inside'], parent: $collection);
        }
        $this->data($node, 4, ...$source['hint'], role: 'hint');
        $empty = $this->data($node, 5, ...$source['empty']);
        [$text, $answers, $hint] = $source['later'];
        $next = $this->data($node, 6, $text . ($checked ? '' : ' _____'), $answers, $hint);
        $assetbytes = fixture_data::bytes('assets/prepare-media.txt');
        $assetid = $DB->insert_record('smoothlingua_asset', [
            'dataid' => $media, 'sourcefilename' => 'sample.txt', 'filename' => 'asset.txt', 'mimetype' => 'text/plain',
            'filesize' => strlen($assetbytes), 'contenthash' => sha1($assetbytes),
        ]);
        $file = ['contextid' => \context_system::instance()->id, 'component' => 'mod_smoothlingua',
            'filearea' => 'importasset', 'itemid' => $assetid, 'filepath' => '/', 'filename' => 'asset.txt'];
        $fs = get_file_storage();
        $fileid = $fs->create_file_from_string($file, $assetbytes)->get_id();
        [, $before, $keys] = $this->snapshot($node);
        $this->run_until();
        [$placement, $after, $allkeys] = $this->snapshot($node);
        $this->assertSame($checked ? '1' : '0', (string) $placement->checkable);
        $partprefix = $prefix . "_____\n\nβ\r\n";
        $before[$first]->textvalue = text_storage::encode($partprefix . '__________' . ($checked ? '' : ' _____'));
        foreach ([$empty, $next] as $id) {
            $before[$id]->datarole = 'multifillpart';
            $before[$id]->textvalue = '';
        }
        $this->assertEquals($before, array_intersect_key($after, $before));
        $this->assertEquals($keys, array_intersect_key($allkeys, $keys));
        $this->assertEquals($media, $DB->get_field('smoothlingua_asset', 'dataid', ['id' => $assetid], MUST_EXIST));
        $stored = $fs->get_file($file['contextid'], $file['component'], $file['filearea'], $assetid, '/', 'asset.txt');
        $this->assertInstanceOf(\stored_file::class, $stored);
        $this->assertEquals($fileid, $stored->get_id());
        $this->assertSame($assetbytes, $stored->get_content());
        $gaps = $this->gaps($node);
        $this->assertCount($checked ? 3 : 0, $gaps);
        $this->assertCount(count($before) + count($gaps), $after);
        $this->assertCount(count($keys) + ($checked ? 6 : 0), $allkeys);
        if ($checked) {
            $this->assert_gap($gaps[0], strlen($prefix), ['A']);
            $this->assert_gap($gaps[1], strlen($partprefix), [' X ', 'two']);
            $this->assert_gap($gaps[2], strlen($partprefix) + 5, ['X', 'X', 'a}b']);
        }
    }

    /** Прерывает одну пишущую порцию до коммита, затем сверяет все ранее подтверждённые ID и значения. */
    private function interrupt_slice(int $node, array $checkpoint): void {
        global $DB;
        $before = $this->snapshot($node);
        $failure = new \RuntimeException('Interrupted before checkpoint commit.');
        $transaction = $DB->start_delegated_transaction();
        try {
            $this->step($checkpoint);
            $this->assertNotEquals($before, $this->snapshot($node));
        } finally {
            try {
                $transaction->rollback($failure);
            } catch (\RuntimeException $exception) {
                $this->assertSame($failure, $exception);
            }
        }
        $this->assertEquals($before, $this->snapshot($node));
    }

    /** Проверяет отдельную порцию более чем 256 альтернатив, затем границу между сотнями полей. */
    public function test_bounded_pair_and_gap_continuations_after_rollback(): void {
        $this->tree();
        $this->preventResetByRollback();
        $node = $this->node('Dense', 0);
        $variants = array_map(static fn (int $i): string => sprintf('a%03d', $i), range(0, 511));
        $chain = '{' . implode('}{', $variants) . '}';
        $raw = 'Ω_____' . $chain . str_repeat(' _____{s}', 320);
        $dataid = $this->data($node, 0, $raw, ['source'], 'source hint');
        $cursor = self::START;
        $interruptedpair = false;
        $interruptedgaps = false;
        $lastgapcount = 0;
        $committedkeys = $this->keys($node);
        for ($count = 0; $count < 5000; $count++) {
            $result = $this->step($cursor);
            $cursor = array_intersect_key($result, self::START);
            $gaps = $this->gaps($node);
            $keys = $this->keys($node);
            $this->assertEquals($committedkeys, array_intersect_key($keys, $committedkeys));
            $newrecords = count($keys) - count($committedkeys) + count($gaps) - $lastgapcount;
            $this->assertLessThanOrEqual(256, $newrecords);
            $lastgapcount = count($gaps);
            $committedkeys = $keys;
            if ($result['status'] === 'done') {
                break;
            }
            $this->assertSame('advanced', $result['status']);
            if (!$interruptedpair && $cursor['cursorstate'] === 'mf-pair' && count($keys) > 1 && count($keys) < 513) {
                $this->assertCount(1, $gaps);
                $this->assertSame($node, $cursor['nodecontentid']);
                $this->assertSame($dataid, $cursor['dataid']);
                $this->assertSame(2, $cursor['outputoffset']);
                $this->assertSame(7 + 6 * (count($keys) - 1), $cursor['inputoffset']);
                $this->assertSame('{', $raw[$cursor['inputoffset']]);
                $this->interrupt_slice($node, $cursor);
                $interruptedpair = true;
            }
            if (!$interruptedgaps && count($gaps) > 1 && count($gaps) < 320) {
                $this->interrupt_slice($node, $cursor);
                $interruptedgaps = true;
            }
        }
        $this->assertSame('done', $result['status']);
        $this->assertTrue($interruptedpair);
        $this->assertTrue($interruptedgaps);
        $this->assertCount(321, $gaps);
        $this->assertCount(833, $committedkeys);
        $this->assert_gap($gaps[0], 2, $variants);
        foreach (array_slice($gaps, 1) as $index => $gap) {
            $this->assert_gap($gap, 8 + $index * 6, ['s']);
        }
        [, $data] = $this->snapshot($node);
        $this->assertSame('Ω_____' . str_repeat(' _____', 320), text_storage::decode($data[$dataid]->textvalue));
    }

    /** Для checked и mixed объединение имеет свой коммит, а очистка большого числа частей имеет продолжение. */
    #[DataProvider('merge_modes')]
    public function test_merge_and_clear_checkpoints(bool $checked): void {
        $this->tree();
        $this->preventResetByRollback();
        $node = $this->node('Many parts', 0);
        $first = $this->data($node, 0, '_____{first}', ['original']);
        $parts = ['_____'];
        for ($index = 1; $index <= 270; $index++) {
            $text = $index === 2 ? '' : "v{$index}";
            $parts[] = $text;
            $this->data($node, $index, $text);
        }
        if (!$checked) {
            $parts[] = '_____';
            $this->data($node, 271, '_____');
        }
        $mode = $checked ? 'checked' : 'mixed';
        $merge = $this->run_until('mf-merge-' . $mode);
        $this->assertSame($first, $merge['dataid']);
        $this->assertSame(strlen(implode("\n", $parts)), $merge['outputoffset']);
        [, $rows, $keys] = $this->snapshot($node);
        $this->assertSame('_____', $rows[$first]->textvalue);
        $slots = array_filter($rows, static fn ($row): bool => $row->datarole === 'multifillpart');
        $this->assertSame(array_slice($parts, 1), array_values(array_column($slots, 'textvalue')));
        $deferred = $this->step($merge, hrtime(true));
        $this->assertSame('deferred', $deferred['status']);
        $this->interrupt_slice($node, $merge);
        $result = $this->step($merge);
        $this->assertSame('advanced', $result['status']);
        $this->assertSame('mf-clear-' . $mode, $result['cursorstate']);
        $this->assertSame($first, $result['dataid']);
        $this->assertSame(0, $result['inputoffset']);
        $this->assertSame(0, $result['outputoffset']);
        [, $merged, $mergedkeys] = $this->snapshot($node);
        $rows[$first]->textvalue = implode("\n", $parts);
        $this->assertEquals($rows, $merged);
        $this->assertEquals($keys, $mergedkeys);
        $clear = array_intersect_key($result, self::START);
        $this->interrupt_slice($node, $clear);
        $result = $this->step($clear);
        $this->assertSame('advanced', $result['status']);
        $this->assertSame('mf-clear-' . $mode, $result['cursorstate']);
        [, $partial] = $this->snapshot($node);
        $last = $partial[$result['dataid']];
        $this->assertSame('multifillpart', $last->datarole);
        $this->assertLessThanOrEqual(256, (int) $last->sortindex);
        $this->assertGreaterThan(0, (int) $last->sortindex);
        foreach ($slots as $id => $slot) {
            $expected = $slot->sortindex <= $last->sortindex ? '' : $slot->textvalue;
            $this->assertSame($expected, $partial[$id]->textvalue);
        }
        $this->run_until(null, array_intersect_key($result, self::START));
        [$placement, $final, $finalkeys] = $this->snapshot($node);
        foreach ($slots as $id => $unused) {
            $rows[$id]->textvalue = '';
        }
        $this->assertEquals($rows, $final);
        $this->assertEquals($keys, $finalkeys);
        $this->assertSame($checked ? '1' : '0', (string) $placement->checkable);
    }

    /** Оба состояния объединения подчиняются одинаковым гарантиям транзакции. */
    public static function merge_modes(): array {
        return ['checked' => [true], 'mixed' => [false]];
    }

    /** Ошибка поздней пары после определения смешанного режима указывает на начало пропуска исходного элемента. */
    public function test_markup_error_has_original_coordinates_before_publication(): void {
        global $DB;
        $this->tree();
        $sourceid = "  Ä\0" . str_repeat('Ж', 1200) . ' ';
        $node = $this->node($sourceid, 0);
        $this->data($node, 0, '_____ _____{first}', ['keep']);
        $this->data($node, 1, 'ignored', role: 'hint');
        $prefix = "z\r\n\r\nя😀 ";
        $this->data($node, 2, $prefix . '_____{secret}{' . "\u{00A0}" . '}');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $this->run_until();
                $this->fail('Invalid markup reached the end of preparation.');
            } catch (moodle_exception $exception) {
                $this->assertSame('multifillmarkup', $exception->errorcode);
                $this->assertSame('mod_smoothlingua', $exception->module);
                $details = (array) $exception->a;
                $expected = ['operation' => 'lessonready', 'field' => 'body', 'reason' => 'emptyanswer',
                    'nodesourceid' => $sourceid, 'bodyindex' => 2, 'line' => 3, 'column' => 4, 'byteoffset' => strlen($prefix)];
                foreach ($expected as $name => $value) {
                    $this->assertSame($value, $details[$name]);
                }
                $this->assertStringNotContainsString('secret', serialize($details));
            }
        }
        $content = $DB->get_record('smoothlingua_content', ['id' => $this->contentid], '*', MUST_EXIST);
        $this->assertSame('building', $content->status);
        $this->assertNull($DB->get_field('smoothlingua_imp_lesson', 'timeprepared', ['id' => $this->planid], MUST_EXIST));
        $this->assertNull($DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $content->lessonid], MUST_EXIST));
        $this->assertSame([], $this->gaps($node));
    }

    /** Лимит готовой строки относится к декодированным байтам с LF и служебными парами, уже удалёнными из тела. */
    public function test_oversized_merged_body_rejected_before_materialisation(): void {
        $this->tree();
        $node = $this->node('Bounded', 0);
        $scalar = 131072;
        for ($index = 0; $index < 15; $index++) {
            $this->data($node, $index, str_repeat('a', $scalar));
        }
        $this->data($node, 15, '_____{x}' . str_repeat('b', $scalar - 8));
        try {
            $this->run_until();
            $this->fail('An oversized merged body was accepted.');
        } catch (moodle_exception $exception) {
            $this->assertSame('importprofilelimit', $exception->errorcode);
            $details = (array) $exception->a;
            $this->assertSame('multifillbodybytes', $details['reason']);
            $this->assertSame('Bounded', $details['nodesourceid']);
            $this->assertSame(2097152, $details['limit']);
            $this->assertSame(16 * $scalar + 15 - 3, $details['actual']);
        }
        $this->assertSame([], $this->gaps($node));
    }

    /** Несколько обычных частей не объединяются, поэтому лимит одной выходной строки к их сумме неприменим. */
    public function test_large_plain_node_preserves_individual_source_bodies(): void {
        global $DB;
        $this->tree();
        $node = $this->node('Large plain', 0, flag: true);
        $source = str_repeat('x', 131072);
        for ($index = 0; $index < 16; $index++) {
            $this->data($node, $index, $source);
        }
        $before = $this->snapshot($node);
        $this->run_until();
        $this->assertSame('0', (string) $DB->get_field('smoothlingua_nodecontent', 'checkable', ['id' => $node], MUST_EXIST));
        $this->assertEquals(array_slice($before, 1), array_slice($this->snapshot($node), 1));
    }

    /** Чужая ревизия, нода, слот и вложенное тело не могут служить продолжением M. */
    public function test_unowned_or_nonbody_checkpoint_is_rejected(): void {
        global $DB;
        $this->tree('Other lesson');
        $otherplan = $this->planid;
        $othernode = $this->node('Same spelling', 0);
        $otherdata = $this->data($othernode, 0, '_____{foreign}');
        $otherbefore = $this->snapshot($othernode);
        $this->tree();
        $node = $this->node('Same spelling', 0);
        $this->data($node, 0, '_____{own}');
        $collection = $this->data($node, 1, null, type: 'collection');
        $nested = $this->data($node, 2, '_____{inner}', parent: $collection);
        $hint = $this->data($node, 3, '_____{hint}', role: 'hint');
        $before = $this->snapshot($node);
        $keys = ['cursorstate' => 'mf-keys', 'nodecontentid' => $node] + self::START;
        $requests = [
            [$otherplan, self::START],
            [$this->planid, ['cursorstate' => 'mf-next', 'nodecontentid' => $othernode] + self::START],
            [$this->planid, ['dataid' => $otherdata] + $keys],
            [$this->planid, ['dataid' => $collection] + $keys],
            [$this->planid, ['dataid' => $nested] + $keys],
            [$this->planid, ['dataid' => $hint] + $keys],
        ];
        foreach ($requests as [$planid, $checkpoint]) {
            try {
                multifill_preparation::advance($planid, $this->contentid, $checkpoint, deadline::profile(),
                    deadline::from_cli_request(microtime(true)));
                $this->fail('A checkpoint outside the processing scope was accepted.');
            } catch (moodle_exception $exception) {
                $this->assertSame('invalidcontentlink', $exception->errorcode);
            }
            $this->assertEquals($before, $this->snapshot($node));
            $this->assertEquals($otherbefore, $this->snapshot($othernode));
        }
        $DB->set_field('smoothlingua_content', 'status', 'ready', ['id' => $this->contentid]);
        try {
            $this->step();
            $this->fail('A ready revision was opened for modification.');
        } catch (moodle_exception $exception) {
            $this->assertSame('invalidcontentlink', $exception->errorcode);
        }
        $this->assertEquals($before, $this->snapshot($node));
    }
}
