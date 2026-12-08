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

/**
 * Контрактные проверки вычисления результата одной ноды.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(rules::class)]
#[CoversClass(ordering_rules::class)]
final class rules_test extends \basic_testcase {
    /** Первое непустое прямое текстовое тело задаёт единственное поле. */
    public function test_question_uses_first_nonempty_direct_text_body(): void {
        $collection = self::key(9, 'body', null);
        $keys = [
            self::key(6, 'body', '', ['α']),
            $collection,
            self::key(12, 'body', '?', ['β'], $collection['id']),
            self::key(15, 'body', ' ', ['γ']),
            self::key(18, 'body', '?', ['δ']),
        ];
        $selected = rules::evaluate('question', $keys, [self::text(1, 'γ')]);
        self::assert_checked($selected, 1, 1, [['field', 1, null, 'correct']]);
        $later = rules::evaluate('question', $keys, [self::text(1, 'δ')]);
        self::assert_checked($later, 0, 1, [['field', 1, null, 'incorrect']]);

        $keys[3]['answers'] = [];
        self::assert_error(rules::evaluate('question', $keys, []), 'lessonerror', 'missingkeys', 1);
    }

    /** Unicode-пробелы и регистр нормализуются, пунктуация может удаляться во втором проходе. */
    public function test_text_normalizes_case_and_whitespace_before_punctuation_fallback(): void {
        $reference = "É—\u{202F}7+";
        $keys = [self::key(3, 'body', '?', ['x', $reference])];
        $exact = rules::evaluate('question', $keys, [self::text(1, "\u{2003}é—\t\t7+\u{00A0}")]);
        self::assert_checked($exact, 1, 1, [['field', 1, null, 'correct']]);
        $fallback = rules::evaluate('question', $keys, [self::text(1, 'é 7+…')]);
        self::assert_checked($fallback, 1, 1, [['field', 1, null, 'correct']]);

        foreach ([['É', 'E'], ['7', '8'], ['+', '']] as [$original, $replacement]) {
            $changed = str_replace($original, $replacement, $reference);
            $result = rules::evaluate('question', $keys, [self::text(1, $changed)]);
            self::assert_checked($result, 0, 1, [['field', 1, null, 'incorrect']]);
        }
    }

    /** Точный ввод из пунктуации засчитывается, а две строки из удалённой пунктуации не совпадают. */
    public function test_punctuation_only_requires_exact_match(): void {
        $punctuation = '…';
        $keys = [self::key(3, 'body', '?', [$punctuation])];
        $exact = rules::evaluate('question', $keys, [self::text(1, $punctuation)]);
        self::assert_checked($exact, 1, 1, [['field', 1, null, 'correct']]);
        $different = rules::evaluate('question', $keys, [self::text(1, '?')]);
        self::assert_checked($different, 0, 1, [['field', 1, null, 'incorrect']]);
    }

    /** Отметки различают отсутствие поля, переданную пустую строку и пустой эталон. */
    public function test_empty_text_differs_from_missing_text_and_empty_key(): void {
        $keys = [self::key(3, 'body', '?', ['a'])];
        $missing = rules::evaluate('question', $keys, []);
        self::assert_checked($missing, 0, 1, [['field', 1, null, 'missing']]);
        $empty = rules::evaluate('question', $keys, [self::text(1, '')]);
        self::assert_checked($empty, 0, 1, [['field', 1, null, 'incorrect']]);
        $whitespace = "\t\u{2003}\u{00A0}";
        $blank = rules::evaluate('question', $keys, [self::text(1, $whitespace)]);
        self::assert_checked($blank, 0, 1, [['field', 1, null, 'incorrect']]);

        $keys[0]['answers'][] = $whitespace;
        self::assert_error(rules::evaluate('question', $keys, []), 'lessonerror', 'emptykey', 1);
    }

    /** Подготовленные альтернативы остаются в своём пропуске и дают один пункт. */
    public function test_multifill_scores_prepared_gaps_independently(): void {
        $gapcount = 3;
        $placeholder = str_repeat('_', 5);
        $keys = [self::key(3, 'body', str_repeat($placeholder, $gapcount))];
        foreach (range(1, $gapcount) as $index) {
            $offset = ($index - 1) * strlen($placeholder);
            $keys[] = self::key(268435456 + $offset, 'gap', $placeholder, ['a' . $index, 'b' . $index])
                + ['inputindex' => $index];
        }
        $result = rules::evaluate('multifill', $keys, [self::text(3, 'B3'), self::text(1, 'b2')]);
        self::assert_checked($result, 1, 3, [
            ['field', 1, null, 'incorrect'],
            ['field', 2, null, 'missing'],
            ['field', 3, null, 'correct'],
        ]);

        self::assert_error(rules::evaluate('multifill', [$keys[0]], []), 'lessonerror', 'missingkeys');
        $keys[2]['answers'] = [];
        self::assert_error(rules::evaluate('multifill', $keys, []), 'lessonerror', 'missingkeys', 2);
    }

    /** Одноимённые варианты различаются по исходным номерам и признакам. */
    public function test_single_choice_uses_instance_even_when_labels_match(): void {
        $keys = self::collection(3, 'options', ['x', 'x'], [2 => ['a', 'b']]);
        $correct = rules::evaluate('singleChoice', $keys, [self::choice(1, 2)]);
        self::assert_checked($correct, 1, 1, [['group', 1, null, 'correct'], ['choice', 1, 2, 'correct']]);
        $incorrect = rules::evaluate('singleChoice', $keys, [self::choice(1, 1)]);
        self::assert_checked($incorrect, 0, 1, [['group', 1, null, 'incorrect'], ['choice', 1, 1, 'incorrect']]);
        $missing = rules::evaluate('singleChoice', $keys, []);
        self::assert_checked($missing, 0, 1, [['group', 1, null, 'missing']]);
    }

    /** Точное множество вариантов даёт один пункт и отдельные отметки только по присланным экземплярам. */
    public function test_multiple_choice_requires_exact_set_of_instances(): void {
        $keys = self::collection(3, 'options', ['x', 'x', 'y'], [1 => ['a'], 3 => ['b']]);
        $first = self::choice(1, 1);
        $last = self::choice(1, 3);
        $correct = rules::evaluate('multipleChoice', $keys, [$last, $first]);
        self::assert_checked($correct, 1, 1, [
            ['group', 1, null, 'correct'], ['choice', 1, 1, 'correct'], ['choice', 1, 3, 'correct'],
        ]);
        self::assertFalse($correct['incomplete']);

        $partial = rules::evaluate('multipleChoice', $keys, [$first]);
        self::assert_checked($partial, 0, 1, [['group', 1, null, 'incorrect'], ['choice', 1, 1, 'correct']]);
        self::assertTrue($partial['incomplete']);

        $extra = rules::evaluate('multipleChoice', $keys, [$last, self::choice(1, 2), $first]);
        self::assert_checked($extra, 0, 1, [
            ['group', 1, null, 'incorrect'], ['choice', 1, 1, 'correct'],
            ['choice', 1, 2, 'incorrect'], ['choice', 1, 3, 'correct'],
        ]);
        self::assertFalse($extra['incomplete']);

        $missing = rules::evaluate('multipleChoice', $keys, []);
        self::assert_checked($missing, 0, 1, [['group', 1, null, 'missing']]);
        self::assertTrue($missing['incomplete']);
    }

    /** Неизвестный и повторный адрес, а также неверный тип значения являются ошибками запроса. */
    public function test_text_rejects_malformed_and_duplicate_field_addresses(): void {
        $keys = [self::key(3, 'body', '?', ['a'])];
        $value = self::text(1, 'a');
        self::assert_error(rules::evaluate('question', $keys, [self::text(2, 'a')]), 'requesterror', 'unknowninput', 2);
        self::assert_error(rules::evaluate('question', $keys, [$value, $value]), 'requesterror', 'duplicateinput', 1);
        $invalidindex = array_replace($value, ['inputindex' => '1']);
        self::assert_error(rules::evaluate('question', $keys, [$invalidindex]), 'requesterror', 'invalidinput');
        $invalidutf8 = self::text(1, chr(255));
        self::assert_error(rules::evaluate('question', $keys, [$invalidutf8]), 'requesterror', 'invalidinput');
        $unexpectedkey = $value + ['choiceindex' => 1];
        self::assert_error(rules::evaluate('question', $keys, [$unexpectedkey]), 'requesterror', 'invalidinput');
    }

    /** Неизвестный и повторный экземпляры выбора отличаются от ошибки опубликованного определения. */
    public function test_choice_distinguishes_request_errors_from_invalid_lesson(): void {
        $keys = self::collection(3, 'options', ['x', 'x'], [2 => ['a']]);
        $unknown = rules::evaluate('multipleChoice', $keys, [self::choice(1, 3)]);
        self::assert_error($unknown, 'requesterror', 'unknownchoice', 1, 3);
        $selection = self::choice(1, 2);
        $duplicate = rules::evaluate('multipleChoice', $keys, [$selection, $selection]);
        self::assert_error($duplicate, 'requesterror', 'duplicatechoice', 1, 2);
        $twochoices = rules::evaluate('singleChoice', $keys, [$selection, self::choice(1, 1)]);
        self::assert_error($twochoices, 'requesterror', 'duplicateinput', 1);

        $keys[1]['answers'] = ['a'];
        $twokeys = rules::evaluate('singleChoice', $keys, []);
        self::assertSame('lessonerror', $twokeys['state']);
        $keys[1]['answers'] = $keys[2]['answers'] = [];
        $nokeys = rules::evaluate('multipleChoice', $keys, []);
        self::assert_error($nokeys, 'lessonerror', 'missingkeys');
    }

    /** Одно допустимое соответствие можно зачесть независимо в нескольких группах. */
    public function test_matching_resolves_only_referenced_labels_and_reuses_options(): void {
        $options = self::collection(3, 'options', ['Σ', 'x', 'x', 'Σ!']);
        $items = self::collection(30, 'items', ['a', 'b', 'c'], [1 => ['ς', 'σ!'], 2 => ['σ', 'σ'], 3 => ['ς']]);
        $keys = array_merge($options, $items);
        $result = rules::evaluate('matching', $keys, [self::choice(2, 1), self::choice(1, 1)]);
        self::assert_checked($result, 2, 3, [
            ['group', 1, null, 'correct'], ['choice', 1, 1, 'correct'],
            ['group', 2, null, 'correct'], ['choice', 2, 1, 'correct'], ['group', 3, null, 'missing'],
        ]);
        $result = rules::evaluate('matching', $keys, [self::choice(1, 4), self::choice(2, 3)]);
        self::assert_checked($result, 1, 3, [
            ['group', 1, null, 'correct'], ['choice', 1, 4, 'correct'],
            ['group', 2, null, 'incorrect'], ['choice', 2, 3, 'incorrect'], ['group', 3, null, 'missing'],
        ]);
    }

    /** Ошибка конкретной авторской ссылки относится к исходному элементу даже при отсутствии его ввода. */
    public function test_matching_reports_ambiguous_and_unknown_author_references(): void {
        $label = 'É!';
        $options = self::collection(3, 'options', [$label, 'x', 'x']);
        $items = self::collection(30, 'items', ['a', 'b'], [1 => ['é!'], 2 => ['X']]);
        $keys = array_merge($options, $items);
        $ambiguous = rules::evaluate('matching', $keys, [self::choice(1, 4)]);
        self::assert_error($ambiguous, 'lessonerror', 'ambiguousreference', 2);

        foreach ([str_replace('!', '', $label), ' ' . $label, str_replace('É', 'E', $label)] as $changed) {
            $keys[array_key_last($keys)]['answers'] = [$changed];
            $unknown = rules::evaluate('matching', $keys, []);
            self::assert_error($unknown, 'lessonerror', 'unknownreference', 2);
        }
    }

    /** Увеличивающий путь засчитывает обмен одинаковых элементов и сохраняет исходные адреса отметок. */
    public function test_numbered_ordering_finds_maximum_matching_after_swap(): void {
        $keys = self::collection(3, 'items', ['x', 'x'], [1 => ['1', '2', '2'], 2 => ['1']]);
        $values = [self::choice(2, 2), self::choice(1, 1)];
        $result = rules::evaluate('ordering', $keys, $values);
        self::assert_checked($result, 2, 2, [['placement', 1, 1, 'correct'], ['placement', 2, 2, 'correct']]);
        self::assertSame($result, rules::evaluate('ordering', $keys, $values));

        $partial = rules::evaluate('ordering', $keys, [$values[0]]);
        self::assert_checked($partial, 1, 2, [
            ['placement', 1, null, 'missing'], ['placement', 2, 2, 'correct'], ['placement', null, 1, 'missing'],
        ]);
    }

    /** Равенство текста взаимозаменяемых элементов учитывает регистр, пунктуацию и пробелы. */
    public function test_ordering_exchanges_only_exactly_equal_item_labels(): void {
        $label = 'x';
        $swapped = [self::choice(1, 2), self::choice(2, 1)];
        foreach ([strtoupper($label), $label . '!', $label . ' '] as $changed) {
            $keys = self::collection(3, 'items', [$label, $changed], [1 => ['1'], 2 => ['2']]);
            $result = rules::evaluate('ordering', $keys, $swapped);
            self::assert_checked($result, 0, 2, [['placement', 1, 2, 'incorrect'], ['placement', 2, 1, 'incorrect']]);
        }
    }

    /** Номерное место имеет вместимость один, а каждый исходный элемент размещается не более одного раза. */
    public function test_numbered_ordering_distinguishes_occupied_positions_and_duplicate_items(): void {
        $keys = self::collection(3, 'items', ['x', 'x'], [1 => ['1'], 2 => ['2']]);
        $occupied = rules::evaluate('ordering', $keys, [self::choice(1, 1), self::choice(2, 1)]);
        self::assert_error($occupied, 'requesterror', 'occupiedposition', choice: 1);
        $duplicate = rules::evaluate('ordering', $keys, [self::choice(1, 1), self::choice(1, 2)]);
        self::assert_error($duplicate, 'requesterror', 'duplicateinput', 1);

        foreach (['0', '3', '1.5', (string) PHP_INT_MAX . '0'] as $invalidposition) {
            $keys[2]['answers'] = [$invalidposition];
            $invalid = rules::evaluate('ordering', $keys, []);
            self::assert_error($invalid, 'lessonerror', 'invalidposition', 2);
        }
    }

    /** Именованная группа вмещает несколько элементов, избыток получает устойчивые отметки по исходным номерам. */
    public function test_named_ordering_marks_tied_placements_by_source_index(): void {
        $items = self::collection(3, 'items', array_fill(0, 3, 'x'), [1 => ['é!'], 2 => ['é!'], 3 => ['y']]);
        $positions = self::collection(30, 'positions', ['É!', 'z', 'z', 'y']);
        $keys = array_merge($items, $positions);
        $values = [self::choice(3, 1), self::choice(1, 1), self::choice(2, 1)];
        $marks = [['placement', 1, 1, 'correct'], ['placement', 2, 1, 'correct'], ['placement', 3, 1, 'incorrect']];
        $result = rules::evaluate('ordering', $keys, $values);
        self::assert_checked($result, 2, 3, $marks);
        self::assertSame($result, rules::evaluate('ordering', $keys, $values));
        $reversed = rules::evaluate('ordering', $keys, array_reverse($values));
        self::assert_checked($reversed, 2, 3, $marks);
    }

    /** Неоднозначная или неизвестная авторская позиция сообщает номер исходного элемента. */
    public function test_named_ordering_reports_ambiguous_and_unknown_author_references(): void {
        $items = self::collection(3, 'items', ['a', 'b'], [1 => ['é!'], 2 => ['Z']]);
        $positions = self::collection(30, 'positions', ['É!', 'z', 'z']);
        $ambiguous = rules::evaluate('ordering', array_merge($items, $positions), []);
        self::assert_error($ambiguous, 'lessonerror', 'ambiguousreference', 2);

        $items[2]['answers'] = ['é'];
        $unknown = rules::evaluate('ordering', array_merge($items, $positions), []);
        self::assert_error($unknown, 'lessonerror', 'unknownreference', 2);
    }

    /**
     * Строит строку серверной проекции с ID, отличным от номера экземпляра и sortindex.
     *
     * @param int $sortindex Порядок хранения.
     * @param string $role Роль строки.
     * @param string|null $label Текст или null для коллекции.
     * @param list<string> $answers Альтернативы или признаки экземпляра.
     * @param int|null $parentid ID родительской коллекции.
     * @return array Строка эталонов.
     */
    private static function key(int $sortindex, string $role, ?string $label, array $answers = [], ?int $parentid = null): array {
        return [
            'id' => 1000 + $sortindex,
            'parentid' => $parentid,
            'sortindex' => $sortindex,
            'datatype' => $label === null ? 'collection' : 'text',
            'datarole' => $role,
            'textvalue' => $label,
            'answers' => $answers,
        ];
    }

    /**
     * Строит коллекцию в авторском порядке, оставляя разрывы между sortindex участников.
     *
     * @param int $sortindex Порядок хранения коллекции.
     * @param string $role Роль коллекции.
     * @param list<string> $labels Подписи экземпляров.
     * @param array<int,list<string>> $answers Эталоны по исходному номеру экземпляра.
     * @return list<array> Коллекция и её непосредственные участники.
     */
    private static function collection(int $sortindex, string $role, array $labels, array $answers = []): array {
        $collection = self::key($sortindex, $role, null);
        $keys = [$collection];
        foreach ($labels as $offset => $label) {
            $index = $offset + 1;
            $keys[] = self::key(
                $sortindex + 3 * $index,
                substr($role, 0, -1),
                $label,
                $answers[$index] ?? [],
                $collection['id'],
            );
        }
        return $keys;
    }

    /** Строит введённое значение текстового поля. */
    private static function text(int $index, string $value): array {
        return ['inputindex' => $index, 'textvalue' => $value];
    }

    /** Строит выбор или размещение по исходным номерам. */
    private static function choice(int $input, int $choice): array {
        return ['inputindex' => $input, 'choiceindex' => $choice];
    }

    /**
     * Проверяет счётчики и все адреса и значения отметок без привязки к порядку полей массива.
     *
     * @param array $result Результат оценки ноды.
     * @param int $correct Число зачтённых пунктов.
     * @param int $total Число проверяемых пунктов.
     * @param list<array{string,int|null,int|null,string}> $expected Отметки с исходными адресами.
     */
    private static function assert_checked(array $result, int $correct, int $total, array $expected): void {
        self::assertSame('checked', $result['state']);
        self::assertSame($correct, $result['correctunits']);
        self::assertSame($total, $result['totalunits']);
        self::assertTrue(array_is_list($result['marks']));
        $marks = [];
        foreach ($result['marks'] as $mark) {
            self::assertCount(4, $mark);
            $marks[] = [$mark['scope'], $mark['inputindex'], $mark['choiceindex'], $mark['mark']];
        }
        sort($marks);
        sort($expected);
        self::assertSame($expected, $marks);
    }

    /** Проверяет машинную причину и применимые исходные номера. */
    private static function assert_error(
        array $result,
        string $state,
        string $reason,
        ?int $input = null,
        ?int $choice = null,
    ): void {
        self::assertSame($state, $result['state']);
        self::assertSame($reason, $result['reason']);
        self::assertArrayNotHasKey('marks', $result);
        if ($input !== null) {
            self::assertSame($input, $result['inputindex']);
        }
        if ($choice !== null) {
            self::assertSame($choice, $result['choiceindex']);
        }
    }
}
