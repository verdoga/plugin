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

/**
 * Правила проверки опубликованной интерактивной ноды.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\autocheck;

use core_text;

/**
 * Оценивает ввод по допустимым исходным адресам одной ноды.
 *
 * @internal Получает данные одной закреплённой публикации.
 */
final class rules {
    /**
     * Проверяет опубликованные данные ноды, затем форму и правильность её ответов.
     *
     * @param string $type Тип интерактивной ноды.
     * @param list<array{id:int,parentid:?int,sortindex:int,datatype:string,datarole:?string,textvalue:?string,
     *     answers:list<string>,inputindex?:int}> $keys Данные в авторском порядке.
     * @param list<array{inputindex:int,textvalue:string}|array{inputindex:int,choiceindex:int}> $values Введённые ответы.
     * @return array{state:string,correctunits?:int,totalunits?:int,marks?:list<array>,incomplete?:bool,
     *     reason?:string,inputindex?:int,choiceindex?:int} Счётчики и отметки либо адрес ошибки.
     */
    public static function evaluate(string $type, array $keys, array $values): array {
        $groups = self::group_keys($keys);
        if ($groups === null) {
            return self::error('lessonerror', 'invaliddefinition');
        }
        return match ($type) {
            'question' => self::check_text(self::question_keys($groups[0] ?? []), $values),
            'multifill' => self::check_text(self::multifill_keys($groups[0] ?? []), $values),
            'singleChoice', 'multipleChoice' => self::check_choice($type, $groups, $values),
            'matching' => self::check_matching($groups, $values),
            'ordering' => self::check_ordering($groups, $values),
            default => self::error('lessonerror', 'invaliddefinition'),
        };
    }

    /**
     * Группирует строки по родителям, сохраняя порядок и прямые связи записей.
     *
     * @param array $keys Серверный список данных.
     * @return array<int,list<array>>|null Строки по ID родителя, 0 для корня, или ошибка формы.
     */
    private static function group_keys(array $keys): ?array {
        if (!array_is_list($keys)) {
            return null;
        }
        $groups = [];
        $types = [];
        $previous = -1;
        foreach ($keys as $key) {
            if (!self::valid_key($key) || $key['sortindex'] <= $previous || isset($types[$key['id']])) {
                return null;
            }
            $parent = $key['parentid'];
            if ($parent !== null && ($types[$parent] ?? null) !== 'collection') {
                return null;
            }
            $types[$key['id']] = $key['datatype'];
            $previous = $key['sortindex'];
            $groups[$parent ?? 0][] = $key;
        }
        return $groups;
    }

    /**
     * Проверяет типы сохранённых координат и пригодность строк для Unicode-сравнения.
     *
     * @param mixed $key Одна серверная строка.
     * @return bool Строка имеет согласованную форму.
     */
    private static function valid_key(mixed $key): bool {
        if (!is_array($key) || !is_int($key['id'] ?? null) || $key['id'] <= 0 || !is_int($key['sortindex'] ?? null)
                || !is_string($key['datatype'] ?? null) || !array_key_exists('parentid', $key)
                || ($key['parentid'] !== null && !is_int($key['parentid'])) || !array_key_exists('datarole', $key)
                || ($key['datarole'] !== null && !is_string($key['datarole'])) || !array_key_exists('textvalue', $key)
                || ($key['textvalue'] !== null && !self::valid_text($key['textvalue']))
                || !is_array($key['answers'] ?? null) || !array_is_list($key['answers'])) {
            return false;
        }
        foreach ($key['answers'] as $answer) {
            if (!self::valid_text($answer)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Берёт ключи по тому же первому непустому текстовому body, что и виджет.
     *
     * @param list<array> $data Прямые данные ноды.
     * @return array Эталоны поля 1 или адрес отсутствующих эталонов.
     */
    private static function question_keys(array $data): array {
        foreach ($data as $key) {
            if ($key['datarole'] === 'body' && $key['datatype'] === 'text' && is_string($key['textvalue'])
                    && $key['textvalue'] !== '') {
                return [1 => $key['answers']];
            }
        }
        return self::error('lessonerror', 'missingkeys', 1);
    }

    /**
     * Читает исходные координаты подготовленных пропусков в порядке тела.
     *
     * @param list<array> $data Прямые данные ноды.
     * @return array Эталоны по номеру пропуска или ошибка данных.
     */
    private static function multifill_keys(array $data): array {
        $fields = [];
        foreach ($data as $key) {
            if ($key['datarole'] !== 'gap') {
                continue;
            }
            $index = count($fields) + 1;
            if ($key['datatype'] !== 'text' || ($key['inputindex'] ?? null) !== $index) {
                return self::error('lessonerror', 'invaliddefinition', $index);
            }
            $fields[$index] = $key['answers'];
        }
        return $fields === [] ? self::error('lessonerror', 'missingkeys') : $fields;
    }

    /**
     * Проверяет альтернативы всех полей, затем формирует текстовые отметки.
     *
     * @param array $fields Исходные эталоны по полям или ошибка определения полей.
     * @param array $values Присланные ответы.
     * @return array Результат текстовой проверки.
     */
    private static function check_text(array $fields, array $values): array {
        if (isset($fields['state'])) {
            return $fields;
        }
        $expected = [];
        foreach ($fields as $index => $answers) {
            if ($answers === []) {
                return self::error('lessonerror', 'missingkeys', $index);
            }
            foreach ($answers as $answer) {
                $normal = self::spaces(core_text::strtolower($answer, 'UTF-8'));
                if ($normal === '') {
                    return self::error('lessonerror', 'emptykey', $index);
                }
                $expected[$index][] = $normal;
            }
        }
        $submitted = self::read_values($values, count($expected));
        if (isset($submitted['state'])) {
            return $submitted;
        }
        $marks = [];
        $correct = 0;
        foreach ($expected as $index => $answers) {
            $mark = isset($submitted[$index]) ? self::outcome(self::matches_text($submitted[$index], $answers)) : 'missing';
            $correct += (int) ($mark === 'correct');
            $marks[] = self::mark('field', $index, null, $mark);
        }
        return self::checked($correct, count($expected), $marks);
    }

    /**
     * Сравнивает нормализованный ввод со всеми альтернативами, затем удаляет пунктуацию.
     *
     * @param string $text Один присланный ответ.
     * @param list<string> $answers Непустые эталоны после первичной нормализации.
     * @return bool Ввод совпал с одной из альтернатив.
     */
    private static function matches_text(string $text, array $answers): bool {
        $normal = self::spaces(core_text::strtolower($text, 'UTF-8'));
        if ($normal === '' || in_array($normal, $answers, true)) {
            return $normal !== '';
        }
        $plain = self::spaces(preg_replace('/\p{P}+/u', '', $normal));
        if ($plain === '') {
            return false;
        }
        foreach ($answers as $answer) {
            if ($plain === self::spaces(preg_replace('/\p{P}+/u', '', $answer))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Сводит Unicode-пробелы к одному ASCII-пробелу и удаляет края.
     *
     * @param string $text Строка в UTF-8.
     * @return string Строка с нормализованными пробелами.
     */
    private static function spaces(string $text): string {
        return trim(preg_replace('/\p{White_Space}+/u', ' ', $text), ' ');
    }

    /**
     * Выбирает единственную прямую коллекцию и адресует её непосредственных членов.
     *
     * @param array<int,list<array>> $groups Строки по ID родителя.
     * @param string $role Роль коллекции.
     * @param string $member Роль непосредственного члена.
     * @param int $minimum Минимальный размер существующей коллекции по схеме.
     * @return array|null Члены по исходным номерам, ошибка данных или отсутствие именованных мест.
     */
    private static function collection(array $groups, string $role, string $member, int $minimum): ?array {
        $collections = array_filter($groups[0] ?? [], static fn(array $key): bool => $key['datarole'] === $role);
        if ($collections === []) {
            return $role === 'positions' ? null : self::error('lessonerror', 'missingkeys');
        }
        $collection = reset($collections);
        $children = $groups[$collection['id']] ?? [];
        if (count($collections) !== 1 || $collection['datatype'] !== 'collection' || count($children) < $minimum) {
            return self::error('lessonerror', 'invaliddefinition');
        }
        $members = [];
        foreach ($children as $offset => $child) {
            if ($child['datatype'] !== 'text' || $child['datarole'] !== $member || !is_string($child['textvalue'])) {
                return self::error('lessonerror', 'invaliddefinition');
            }
            $members[$offset + 1] = $child;
        }
        return $members;
    }

    /**
     * Сравнивает множество выбранных экземпляров с эталонной группой.
     *
     * @param string $type Вид выбора.
     * @param array<int,list<array>> $groups Строки по ID родителя.
     * @param array $values Присланные ответы.
     * @return array Результат группы выбора.
     */
    private static function check_choice(string $type, array $groups, array $values): array {
        $options = self::collection($groups, 'options', 'option', 2);
        if (isset($options['state'])) {
            return $options;
        }
        $multiple = $type === 'multipleChoice';
        $expected = array_filter($options, static fn(array $option): bool => $option['answers'] !== []);
        if ($expected === []) {
            return self::error('lessonerror', 'missingkeys', 1);
        }
        if (!$multiple && count($expected) !== 1) {
            return self::error('lessonerror', 'invaliddefinition', 1);
        }
        $submitted = self::read_values($values, 1, count($options), $multiple);
        if (isset($submitted['state'])) {
            return $submitted;
        }
        $choices = array_fill_keys(array_values($submitted), true);
        $incomplete = array_diff_key($expected, $choices) !== [];
        $correct = !$incomplete && count($choices) === count($expected);
        $marks = [self::mark('group', 1, null, $choices === [] ? 'missing' : self::outcome($correct))];
        foreach ($choices as $choice => $unused) {
            $marks[] = self::mark('choice', 1, $choice, self::outcome(isset($expected[$choice])));
        }
        $result = self::checked((int) $correct, 1, $marks);
        if ($multiple) {
            $result['incomplete'] = $incomplete;
        }
        return $result;
    }

    /**
     * Разрешает авторские ссылки и независимо проверяет сопоставление каждого элемента.
     *
     * @param array<int,list<array>> $groups Строки по ID родителя.
     * @param array $values Присланные пары.
     * @return array Результат сопоставления.
     */
    private static function check_matching(array $groups, array $values): array {
        $items = self::collection($groups, 'items', 'item', 1);
        if (isset($items['state'])) {
            return $items;
        }
        $options = self::collection($groups, 'options', 'option', 2);
        if (isset($options['state'])) {
            return $options;
        }
        $expected = self::resolve_answers($items, $options);
        if (isset($expected['state'])) {
            return $expected;
        }
        $submitted = self::read_values($values, count($items), count($options));
        if (isset($submitted['state'])) {
            return $submitted;
        }
        $marks = [];
        $correct = 0;
        foreach ($expected as $index => $allowed) {
            $choice = $submitted[$index] ?? null;
            $mark = $choice === null ? 'missing' : self::outcome(isset($allowed[$choice]));
            $correct += (int) ($mark === 'correct');
            $marks[] = self::mark('group', $index, null, $mark);
            if ($choice !== null) {
                $marks[] = self::mark('choice', $index, $choice, $mark);
            }
        }
        return self::checked($correct, count($items), $marks);
    }

    /**
     * Разрешает исходные позиции до оценки фактически размещённых экземпляров.
     *
     * @param array<int,list<array>> $groups Строки по ID родителя.
     * @param array $values Присланные размещения.
     * @return array Результат размещения.
     */
    private static function check_ordering(array $groups, array $values): array {
        $items = self::collection($groups, 'items', 'item', 2);
        if (isset($items['state'])) {
            return $items;
        }
        $positions = self::collection($groups, 'positions', 'position', 2);
        if (isset($positions['state'])) {
            return $positions;
        }
        $expected = self::resolve_answers($items, $positions);
        if (isset($expected['state'])) {
            return $expected;
        }
        $count = count($positions ?? $items);
        $submitted = self::read_values($values, count($items), $count);
        if (isset($submitted['state'])) {
            return $submitted;
        }
        return ordering_rules::evaluate($items, $expected, $submitted, $positions === null);
    }

    /**
     * Приводит ссылки элементов к множествам допустимых координат.
     *
     * @param array<int,array> $items Исходные элементы с авторскими ссылками.
     * @param array<int,array>|null $choices Варианты, именованные места либо null в номерном режиме.
     * @return array Допустимые координаты каждого элемента или ошибка его ключа.
     */
    private static function resolve_answers(array $items, ?array $choices): array {
        $labels = self::index_labels($choices ?? []);
        $expected = [];
        foreach ($items as $index => $item) {
            if ($item['answers'] === []) {
                return self::error('lessonerror', 'missingkeys', $index);
            }
            $allowed = [];
            foreach ($item['answers'] as $answer) {
                $position = $choices === null
                    ? ordering_rules::numbered_position($answer, count($items))
                    : ($labels[self::folded_label($answer)] ?? null);
                if ($position === null) {
                    return self::error('lessonerror', $choices === null ? 'invalidposition' : 'unknownreference', $index);
                }
                if ($position === 0) {
                    return self::error('lessonerror', 'ambiguousreference', $index);
                }
                $allowed[$position] = true;
            }
            ksort($allowed, SORT_NUMERIC);
            $expected[$index] = $allowed;
        }
        return $expected;
    }

    /**
     * Индексирует подписи, оставляя неоднозначность на уровне конкретной ссылки.
     *
     * @param array<int,array> $choices Прямые варианты или именованные места.
     * @return array<string,int> Исходные номера по свёрнутой подписи, 0 при повторе.
     */
    private static function index_labels(array $choices): array {
        $labels = [];
        foreach ($choices as $index => $choice) {
            $key = self::folded_label($choice['textvalue']);
            $labels[$key] = isset($labels[$key]) ? 0 : $index;
        }
        return $labels;
    }

    /**
     * Сворачивает регистр без изменения остальных символов авторской подписи.
     *
     * @param string $text Подпись или ссылка из опубликованных данных.
     * @return string Строковый ключ с префиксом, защищающим точное сравнение в PHP.
     */
    private static function folded_label(string $text): string {
        return ':' . mb_convert_case($text, MB_CASE_FOLD_SIMPLE, 'UTF-8');
    }

    /**
     * Допускает канонические значения и индексирует их без потери повторных адресов.
     *
     * @param array $values Присланные значения в исходном порядке запроса.
     * @param int $inputcount Число полей, групп или исходных элементов.
     * @param int|null $choicecount Число вариантов или мест. У текста равно null.
     * @param bool $multiple Требуется множество вариантов единственной группы.
     * @return array Значения по исходным номерам полей или выбранных экземпляров либо ошибка ввода.
     */
    private static function read_values(array $values, int $inputcount, ?int $choicecount = null, bool $multiple = false): array {
        if (!array_is_list($values)) {
            return self::error('requesterror', 'invalidinput');
        }
        $submitted = [];
        foreach ($values as $entry) {
            if (!is_array($entry)) {
                return self::error('requesterror', 'invalidinput');
            }
            $input = self::positive_index($entry['inputindex'] ?? null);
            $choice = $choicecount === null ? null : self::positive_index($entry['choiceindex'] ?? null);
            $value = $choicecount === null ? ($entry['textvalue'] ?? null) : $choice;
            if (count($entry) !== 2 || $input === null || ($choicecount === null ? !self::valid_text($value) : $choice === null)) {
                return self::error('requesterror', 'invalidinput', $input, $choice);
            }
            if ($input > $inputcount) {
                return self::error('requesterror', 'unknowninput', $input, $choice);
            }
            if ($choice !== null && $choice > $choicecount) {
                return self::error('requesterror', 'unknownchoice', $input, $choice);
            }
            $address = $multiple ? $choice : $input;
            if (isset($submitted[$address])) {
                return self::error('requesterror', $multiple ? 'duplicatechoice' : 'duplicateinput', $input, $choice);
            }
            $submitted[$address] = $value;
        }
        ksort($submitted, SORT_NUMERIC);
        return $submitted;
    }

    /**
     * Сохраняет только строго целую положительную координату.
     *
     * @param mixed $value Значение координаты во вводе.
     * @return int|null Исходный номер при допустимом представлении.
     */
    private static function positive_index(mixed $value): ?int {
        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * Проверяет строго строковый ввод в UTF-8.
     *
     * @param mixed $value Текст из ввода или источника.
     * @return bool Строка пригодна для Unicode-сравнения.
     */
    private static function valid_text(mixed $value): bool {
        return is_string($value) && mb_check_encoding($value, 'UTF-8');
    }

    /**
     * Переводит результат сравнения в отметку заполненного поля.
     *
     * @param bool $correct Совпадение с эталоном.
     * @return string Машинная отметка.
     */
    private static function outcome(bool $correct): string {
        return $correct ? 'correct' : 'incorrect';
    }

    /**
     * Формирует отметку по исходному адресу.
     *
     * @param string $scope Область отметки.
     * @param int $input Номер поля, группы или элемента.
     * @param int|null $choice Номер выбранного варианта, когда применим.
     * @param string $mark Машинная отметка.
     * @return array{scope:string,inputindex:int,choiceindex:?int,mark:string} Адресованная отметка.
     */
    private static function mark(string $scope, int $input, ?int $choice, string $mark): array {
        return ['scope' => $scope, 'inputindex' => $input, 'choiceindex' => $choice, 'mark' => $mark];
    }

    /**
     * Формирует результат одного проверяемого виджета.
     *
     * @param int $correct Число зачтённых пунктов.
     * @param int $total Число всех проверяемых пунктов.
     * @param list<array> $marks Отметки в исходном порядке.
     * @return array{state:string,correctunits:int,totalunits:int,marks:list<array>} Результат проверки.
     */
    private static function checked(int $correct, int $total, array $marks): array {
        return ['state' => 'checked', 'correctunits' => $correct, 'totalunits' => $total, 'marks' => $marks];
    }

    /**
     * Формирует диагностику без текста ввода и эталонов.
     *
     * @param string $state Категория ошибки.
     * @param string $reason Машинная причина.
     * @param int|null $input Исходный номер поля или элемента, когда применим.
     * @param int|null $choice Исходный номер варианта или места, когда применим.
     * @return array{state:string,reason:string,inputindex?:int,choiceindex?:int} Диагностика по адресу.
     */
    private static function error(string $state, string $reason, ?int $input = null, ?int $choice = null): array {
        $error = ['state' => $state, 'reason' => $reason];
        if ($input !== null) {
            $error['inputindex'] = $input;
        }
        if ($choice !== null) {
            $error['choiceindex'] = $choice;
        }
        return $error;
    }
}
