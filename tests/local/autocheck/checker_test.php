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

namespace mod_smoothlingua\local\autocheck;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Контрактные проверки области, исходных адресов и общих счётчиков автопроверки.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(checker::class)]
#[UsesClass(rules::class)]
final class checker_test extends \basic_testcase {
    /** Частичный ввод даёт 3/5 и сохраняет пропущенные проверяемые пункты в знаменателе. */
    public function test_partial_scope_counts_unanswered_fields_and_excludes_free_fields(): void {
        $id = 'n';
        $gapcount = 3;
        $free = self::node($id . '2', 'multifill', false);
        $scope = [
            self::node($id . '1', 'question', true, [self::body('x')]),
            $free,
            self::node($id . '3', 'multifill', true, self::gaps($gapcount)),
            self::node($id . '4', 'question', true, [self::body('x')]),
        ];
        $input = [self::text_input($id . '3', [3 => 'a3', 1 => 'b1']), self::text_input($id . '1', [1 => 'x'])];
        $result = checker::check($scope, $input);
        self::assertSame('checked', $result['state']);
        self::assertSame(3, $result['correctunits']);
        self::assertSame(5, $result['totalunits']);
        self::assertSame(60.0, $result['percent']);
        self::assertTrue(array_is_list($result['nodes']));
        self::assertSame(array_column($scope, 'nodeid'), array_column($result['nodes'], 'nodeid'));
        self::assertSame([1, 0, 2, 0], array_column($result['nodes'], 'correctunits'));
        self::assertSame([1, 0, 3, 1], array_column($result['nodes'], 'totalunits'));
        self::assertSame([], $result['nodes'][1]['marks']);
        $gaps = $result['nodes'][2]['marks'];
        self::assertCount($gapcount, $gaps);
        $byinput = array_column($gaps, 'mark', 'inputindex');
        ksort($byinput);
        self::assertSame([1 => 'correct', 2 => 'missing', 3 => 'correct'], $byinput);
        self::assertSame(['missing'], array_column($result['nodes'][3]['marks'], 'mark'));
    }

    /** Нулевой знаменатель возвращает отсутствие процента для пустой области и обоих свободных флагов. */
    public function test_scope_without_checkable_units_omits_percent(): void {
        $scope = [self::node('1', 'multifill', false), self::node('2', 'question', null)];
        $result = checker::check($scope, []);
        self::assertSame('nocheck', $result['state']);
        self::assertSame(0, $result['correctunits']);
        self::assertSame(0, $result['totalunits']);
        self::assertArrayNotHasKey('percent', $result);
        self::assertSame(['1', '2'], array_column($result['nodes'], 'nodeid'));
        self::assertSame([0, 0], array_column($result['nodes'], 'correctunits'));
        self::assertSame([0, 0], array_column($result['nodes'], 'totalunits'));
        self::assertSame([[], []], array_column($result['nodes'], 'marks'));

        $empty = checker::check([], []);
        self::assertSame('nocheck', $empty['state']);
        self::assertSame(0, $empty['correctunits']);
        self::assertSame(0, $empty['totalunits']);
        self::assertSame([], $empty['nodes']);
        self::assertArrayNotHasKey('percent', $empty);
    }

    /** Непроверяемые списки не меняют счётчики и исходные отметки каждого проверяемого вида. */
    public function test_free_list_widgets_do_not_change_checked_units(): void {
        $checked = self::checked_list_scope();
        $options = ['single' => [1 => 2], 'multiple' => [1 => 1], 'match' => [1 => 1], 'numbered' => [1 => 1], 'named' => [2 => 1]];
        $input = [self::text_input('question', [1 => 'x']), self::text_input('gaps', [1 => 'a1'])];
        foreach ($options as $id => $picks) {
            $values = [];
            foreach ($picks as $inputindex => $choiceindex) {
                $values[] = compact('inputindex', 'choiceindex');
            }
            $input[] = ['nodeid' => $id, 'values' => $values];
        }
        $before = checker::check($checked, $input);
        self::assertSame('checked', $before['state']);
        self::assertSame(5, $before['correctunits']);
        self::assertSame(11, $before['totalunits']);
        self::assertSame(500.0 / 11, $before['percent']);
        self::assertSame([1, 1, 1, 0, 1, 1, 0], array_column($before['nodes'], 'correctunits'));
        self::assertSame([1, 2, 1, 1, 2, 2, 2], array_column($before['nodes'], 'totalunits'));

        $mixed = [];
        $expected = [];
        foreach ($checked as $index => $node) {
            $mixed[] = $node;
            $expected[] = $before['nodes'][$index];
            if (!isset($options[$node['nodeid']])) {
                continue;
            }
            foreach ([false, null] as $flag) {
                $id = $node['nodeid'] . ($flag === false ? '-free' : '-unset');
                $mixed[] = self::node($id, $node['nodetype'], $flag);
                $expected[] = ['nodeid' => $id, 'correctunits' => 0, 'totalunits' => 0, 'marks' => []];
            }
        }

        $after = checker::check($mixed, $input);
        self::assertSame(array_replace($before, ['nodes' => $expected]), $after);
    }

    /** @return list<array> Проверяемые ноды всех видов, в том числе обе геометрии ordering. */
    private static function checked_list_scope(): array {
        $single = self::choice_collection(3, 'options', ['А', 'А'], [2 => ['yes']]);
        $multiple = self::choice_collection(3, 'options', ['А', 'Б', 'В'], [1 => ['yes'], 3 => ['yes']]);
        $match = [
            ...self::choice_collection(3, 'options', ['А', 'Б']),
            ...self::choice_collection(30, 'items', ['Первый', 'Второй'], [1 => ['А'], 2 => ['Б']]),
        ];
        $numbered = self::choice_collection(3, 'items', ['А', 'Б'], [1 => ['1'], 2 => ['2']]);
        $named = [
            ...self::choice_collection(3, 'items', ['А', 'Б'], [1 => ['Утро'], 2 => ['Вечер']]),
            ...self::choice_collection(30, 'positions', ['Утро', 'Пустая группа', 'Вечер']),
        ];
        return [
            self::node('question', 'question', true, [self::body('x')]),
            self::node('gaps', 'multifill', true, self::gaps(2)),
            self::node('single', 'singleChoice', true, $single),
            self::node('multiple', 'multipleChoice', true, $multiple),
            self::node('match', 'matching', true, $match),
            self::node('numbered', 'ordering', true, $numbered),
            self::node('named', 'ordering', true, $named),
        ];
    }

    /** @return list<array> Прямая коллекция вариантов, элементов или позиций с исходными ключами. */
    private static function choice_collection(int $sortindex, string $role, array $labels, array $answers = []): array {
        $collection = array_replace(self::key($sortindex, $role, '', []), ['datatype' => 'collection', 'textvalue' => null]);
        $keys = [$collection];
        foreach ($labels as $offset => $label) {
            $index = $offset + 1;
            $key = self::key($sortindex + 3 * $index, substr($role, 0, -1), $label, $answers[$index] ?? []);
            $key['parentid'] = $collection['id'];
            $keys[] = $key;
        }
        return $keys;
    }

    /** Ровно половина возвращается точными счётчиками и процентом. */
    public function test_exactly_half_returns_fifty_percent(): void {
        $scope = [self::node('n', 'multifill', true, self::gaps(2))];
        $result = checker::check($scope, [self::text_input('n', [1 => 'a1', 2 => ''])]);
        self::assertSame('checked', $result['state']);
        self::assertSame(1, $result['correctunits']);
        self::assertSame(2, $result['totalunits']);
        self::assertSame(50.0, $result['percent']);
        $marks = array_column($result['nodes'][0]['marks'], 'mark', 'inputindex');
        ksort($marks);
        self::assertSame([1 => 'correct', 2 => 'incorrect'], $marks);
    }

    /** Строковые идентификаторы сохраняются точно, а результаты упорядочены областью при неполном вводе. */
    public function test_source_ids_remain_exact_strings_and_result_keeps_unrounded_percent(): void {
        $ids = ['01', '1', 'Δ'];
        $scope = array_map(static fn(string $id): array => self::node($id, 'question', true, [self::body($id)]), $ids);
        $input = [self::text_input($ids[2], [1 => $ids[2]]), self::text_input($ids[1], [1 => $ids[1]])];
        $result = checker::check($scope, $input);
        self::assertSame('checked', $result['state']);
        self::assertSame($ids, array_column($result['nodes'], 'nodeid'));
        self::assertSame([0, 1, 1], array_column($result['nodes'], 'correctunits'));
        self::assertSame([1, 1, 1], array_column($result['nodes'], 'totalunits'));
        self::assertSame(2, $result['correctunits']);
        self::assertSame(3, $result['totalunits']);
        self::assertSame(200.0 / 3, $result['percent']);
    }

    /** При том же исходном ID повторная проверка получает эталон из переданной области. */
    public function test_current_scope_can_change_key_for_same_source_id(): void {
        $nodeid = '01';
        $scope = [self::node($nodeid, 'question', true, [self::body('a')])];
        $input = [self::text_input($nodeid, [1 => 'a'])];
        $before = checker::check($scope, $input);
        self::assertSame(1, $before['correctunits']);

        $scope[0]['keys'] = [self::body('b')];
        $after = checker::check($scope, $input);
        self::assertSame('checked', $after['state']);
        self::assertSame(0, $after['correctunits']);
        self::assertSame(1, $after['totalunits']);
        self::assertSame($nodeid, $after['nodes'][0]['nodeid']);
        self::assertSame(['incorrect'], array_column($after['nodes'][0]['marks'], 'mark'));
    }

    /** Ошибки конверта ввода диагностируются до оценивания данных нод. */
    public function test_envelope_rejects_unknown_duplicate_and_uncheckable_nodes(): void {
        $id = '01';
        $scope = [self::node($id, 'question', true), self::node('1', 'multifill', false)];
        $known = self::text_input($id, [1 => 'a']);
        $unknown = checker::check($scope, [self::text_input('001', [1 => 'a'])]);
        self::assert_error($unknown, 'requesterror', 'outsidescope', '001');
        $duplicate = checker::check($scope, [$known, $known]);
        self::assert_error($duplicate, 'requesterror', 'duplicatenode', $id);
        $free = checker::check($scope, [self::text_input('1', [1 => 'a'])]);
        self::assert_error($free, 'requesterror', 'uncheckableinput', '1');
        $nolist = checker::check($scope, [1 => $known]);
        self::assert_error($nolist, 'requesterror', 'invalidinput', null);
        $valuesnotlist = checker::check($scope, [['nodeid' => $id, 'values' => $known['values'][0]]]);
        self::assert_error($valuesnotlist, 'requesterror', 'invalidinput', $id);
    }

    /** Некорректная опорная область и повреждённые эталоны относятся к данным урока. */
    public function test_invalid_scope_and_unanswered_missing_keys_report_lesson_error(): void {
        $node = self::node('n', 'question', true, [self::body('a')]);
        $nolist = checker::check([1 => $node], []);
        self::assert_error($nolist, 'lessonerror', 'invalidscope', null);
        $duplicate = checker::check([$node, $node], []);
        self::assertSame('lessonerror', $duplicate['state']);

        $broken = self::node('m', 'question', true);
        $missingkeys = checker::check([$node, $broken], [self::text_input('n', [1 => 'a'])]);
        self::assert_error($missingkeys, 'lessonerror', 'missingkeys', 'm');
        self::assertSame(1, $missingkeys['inputindex']);
    }

    /** Пустые, нестроковые и некорректные UTF-8 адреса отклоняются на обеих границах. */
    public function test_envelopes_require_nonempty_utf8_string_source_ids(): void {
        $valid = self::node('1', 'question', true, [self::body('a')]);
        foreach (['', 1, chr(255)] as $id) {
            $invalidscope = [array_replace($valid, ['nodeid' => $id])];
            self::assertSame('lessonerror', checker::check($invalidscope, [])['state']);
            $invalidinput = [['nodeid' => $id, 'values' => []]];
            self::assertSame('requesterror', checker::check([$valid], $invalidinput)['state']);
        }
    }

    /** Агрегатор сохраняет точную причину и координату первого сбоя в авторском порядке. */
    public function test_node_errors_follow_scope_order_and_keep_source_coordinates(): void {
        $firstid = '01';
        $lastid = '1';
        $scope = [
            self::node($firstid, 'question', true, [self::body('a')]),
            self::node($lastid, 'question', true, [self::body('b')]),
        ];
        $last = self::text_input($lastid, [3 => 'b']);
        $first = self::text_input($firstid, [2 => 'a']);
        $result = checker::check($scope, [$last, $first]);
        self::assert_error($result, 'requesterror', 'unknowninput', $firstid);
        self::assertSame(2, $result['inputindex']);
    }

    /** Строит одну ноду разрешённой области. */
    private static function node(string $id, string $type, ?bool $checkable, array $keys = []): array {
        return ['nodeid' => $id, 'nodetype' => $type, 'checkable' => $checkable, 'keys' => $keys];
    }

    /** Строит текстовое тело с эталоном поля. */
    private static function body(string $answer): array {
        return self::key(3, 'body', '?', [$answer]);
    }

    /** Строит подготовленное тело и последовательность собственных альтернатив пропусков. */
    private static function gaps(int $count): array {
        $placeholder = str_repeat('_', 5);
        $keys = [self::key(3, 'body', str_repeat($placeholder, $count), [])];
        foreach (range(1, $count) as $index) {
            $sortindex = 268435456 + ($index - 1) * strlen($placeholder);
            $keys[] = self::key($sortindex, 'gap', $placeholder, ['a' . $index, 'b' . $index]) + ['inputindex' => $index];
        }
        return $keys;
    }

    /** Строит прямую текстовую строку серверной проекции. */
    private static function key(int $sortindex, string $role, string $label, array $answers): array {
        return [
            'id' => 1000 + $sortindex,
            'parentid' => null,
            'sortindex' => $sortindex,
            'datatype' => 'text',
            'datarole' => $role,
            'textvalue' => $label,
            'answers' => $answers,
        ];
    }

    /** Строит список переданных значений по указанным исходным номерам. */
    private static function text_input(string $id, array $fields): array {
        $values = [];
        foreach ($fields as $index => $value) {
            $values[] = ['inputindex' => $index, 'textvalue' => $value];
        }
        return ['nodeid' => $id, 'values' => $values];
    }

    /** Проверяет машинную причину, исходный адрес и отсутствие успешного результата при ошибке. */
    private static function assert_error(array $result, string $state, string $reason, ?string $nodeid): void {
        self::assertSame($state, $result['state']);
        self::assertSame($reason, $result['reason']);
        self::assertSame($nodeid, $result['nodeid']);
        self::assertArrayNotHasKey('nodes', $result);
        self::assertArrayNotHasKey('percent', $result);
    }
}
