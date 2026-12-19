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
 * Геометрия полей виджетов плеера.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\player;

use UnexpectedValueException;

/**
 * Разрешённые координаты виджета и точные подписи введённых значений.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class widget_input {
    /** Определяет, есть ли в поле содержательный текст по правилу плеера. */
    public static function has_nonblank_text(string $text): bool {
        return preg_match('/[^\s\p{Z}]/u', $text) === 1;
    }

    /**
     * Сверяет авторские поля и подписи с проекцией допущенного виджета.
     *
     * @param array $widget Виджет с исходным типом и плеерными данными.
     * @return array{items:array<int,?string>,options:array<int,?string>,initial:?string,named:bool,written:bool}
     *     Координаты и подписи конкретной формы.
     * @throws UnexpectedValueException При несогласованной проекции.
     */
    public static function form(array $widget): array {
        $display = $widget['displaydata'];
        $data = $display['data'];
        if ($display['widgeterror']) {
            throw new UnexpectedValueException('Invalid widget data');
        }
        $type = $widget['nodetype'];
        $form = ['items' => [], 'options' => [], 'initial' => null, 'named' => false, 'written' => false];
        if ($type === 'question' || $type === 'multifill') {
            return self::text_form($type, $widget['checkable'] === true, $display) + $form;
        }
        if ($type === 'singleChoice' || $type === 'multipleChoice' || $type === 'matching') {
            $form['items'] = $type === 'matching' ? self::collection($data, 'items', 'item', 1) : [1 => null];
            $form['options'] = self::collection($data, 'options', 'option', 2);
            return $form;
        }
        $form['items'] = self::collection($data, 'items', 'item', 2);
        $positions = self::collection($data, 'positions', 'position', 2, optional: true);
        $form['options'] = $positions ?? array_fill(1, count($form['items']), null);
        $form['named'] = $positions !== null;
        return $form;
    }

    /**
     * Определяет адреса текстовых полей и исходный текст textarea.
     *
     * @param string $type Тип текстового виджета.
     * @param bool $checkable Флаг подготовленного inline multifill.
     * @param array $display Поля и подготовленные координаты проекции.
     * @return array Исходные адреса, подписи и авторское начальное значение.
     */
    private static function text_form(string $type, bool $checkable, array $display): array {
        $bodies = [];
        foreach ($display['data'] as $entry) {
            if ($entry['datatype'] === 'text' && $entry['datarole'] === 'body') {
                $bodies[] = $entry['value'] ?? '';
            }
        }
        if ($type === 'question') {
            $labels = array_filter($bodies, static fn(string $text): bool => $text !== '');
            return ['items' => [1 => $labels === [] ? null : reset($labels)]];
        }
        if (!$checkable) {
            return ['items' => [1 => null], 'initial' => implode("\n", $bodies), 'written' => true];
        }
        if ($display['gaps'] === []) {
            throw new UnexpectedValueException('Missing prepared gaps');
        }
        return ['items' => array_fill_keys(array_column($display['gaps'], 'inputindex'), null)];
    }

    /**
     * Читает одну прямую авторскую коллекцию в исходном порядке.
     *
     * @param list<array> $data Допущенные данные отображения.
     * @param string $role Роль коллекции.
     * @param string $member Роль исходного экземпляра.
     * @param int $minimum Минимальный размер действительной коллекции.
     * @param bool $optional Разрешить отсутствие необязательной коллекции.
     * @return array<int,string>|null Точные исходные подписи с индексом от 1.
     */
    private static function collection(
        array $data,
        string $role,
        string $member,
        int $minimum,
        bool $optional = false,
    ): ?array {
        $entries = array_values(array_filter($data, static fn(array $entry): bool => $entry['datarole'] === $role));
        if ($entries === [] && $optional) {
            return null;
        }
        if (count($entries) !== 1 || $entries[0]['datatype'] !== 'collection' || !is_array($entries[0]['value'])
                || count($entries[0]['value']) < $minimum) {
            throw new UnexpectedValueException('Invalid widget collection');
        }
        $labels = [];
        foreach ($entries[0]['value'] as $entry) {
            if ($entry['datatype'] !== 'text' || $entry['datarole'] !== $member || !is_string($entry['value'])) {
                throw new UnexpectedValueException('Invalid widget collection item');
            }
            $labels[count($labels) + 1] = $entry['value'];
        }
        return $labels;
    }

    /**
     * Проверяет адреса одного виджета и добавляет точные исходные подписи.
     *
     * @param string $type Авторский тип виджета.
     * @param array{items:array<int,?string>,options:array<int,?string>,initial?:?string,named:bool,written?:bool} $form
     *     Исходные поля и доступные экземпляры.
     * @param list<array{inputindex:int,choiceindex?:int,placeindex?:int,textvalue?:string,textformat?:int}> $input Ввод в исходном порядке.
     * @return list<array{sortindex:int,inputindex:int,choiceindex:?int,placeindex:?int,textvalue:?string,textformat:?int,itemlabel:?string,
     *     choicelabel:?string,iscorrect:null}>|array{reason:string,inputindex?:int,choiceindex?:int}
     *     Подтверждённые значения либо причина и адрес ошибки.
     */
    public static function values(string $type, array $form, array $input): array {
        $rows = [];
        $seen = [];
        $placements = [];
        $text = $type === 'question' || $type === 'multifill';
        $written = $type === 'multifill' && ($form['written'] ?? false);
        foreach ($input as $value) {
            $index = $value['inputindex'];
            $choice = $value['choiceindex'] ?? null;
            $place = $value['placeindex'] ?? null;
            $address = $type === 'multipleChoice' ? "$index:$choice" : $index;
            if (!array_key_exists($index, $form['items']) || ($text !== array_key_exists('textvalue', $value))
                    || ($text && (!is_string($value['textvalue']) || array_key_exists('choiceindex', $value)))
                    || (!$text && !array_key_exists($choice, $form['options'])) || ($form['named'] !== ($place !== null))
                    || ($written !== array_key_exists('textformat', $value))
                    || ($written && (count($value) !== 3 || $index !== 1
                        || !is_int($value['textformat']) || !written_response::supports($value['textformat'])))) {
                return self::value_error('invalidinput', $index, $choice);
            }
            if (isset($seen[$address])) {
                return self::value_error('duplicateinput', $index, $choice);
            }
            $seen[$address] = true;
            if ($type === 'ordering') {
                $position = $place ?? 1;
                if (isset($placements[$choice][$position])) {
                    return self::value_error('duplicateinput', $index, $choice);
                }
                $placements[$choice][$position] = true;
            }
            $rows[] = [
                'sortindex' => count($rows) + 1,
                'inputindex' => $index,
                'choiceindex' => $choice,
                'placeindex' => $place,
                'textvalue' => $value['textvalue'] ?? null,
                'textformat' => $value['textformat'] ?? null,
                'itemlabel' => $form['items'][$index],
                'choicelabel' => $form['options'][$choice] ?? null,
                'iscorrect' => null,
            ];
        }
        foreach ($placements as $choice => $positions) {
            if (max(array_keys($positions)) !== count($positions)) {
                return self::value_error('invalidinput', null, $choice);
            }
        }
        return $rows;
    }

    /**
     * Указывает причину и координаты отклонённого значения.
     *
     * @param string $reason Машинный код причины.
     * @param int|null $input Исходное поле или перемещаемый экземпляр.
     * @param int|null $choice Исходный вариант или место назначения.
     * @return array{reason:string,inputindex?:int,choiceindex?:int} Причина и координаты ошибки.
     */
    private static function value_error(string $reason, ?int $input, ?int $choice): array {
        return ['reason' => $reason]
            + ($input === null ? [] : ['inputindex' => $input])
            + ($choice === null ? [] : ['choiceindex' => $choice]);
    }

    /**
     * Приводит переносы строк к одной форме для сравнения и выгрузки.
     *
     * @param string $text Исходный или присланный текст.
     * @return string Строка с переносами LF.
     */
    public static function normalize_lines(string $text): string {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }
}
