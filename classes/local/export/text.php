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

namespace mod_smoothlingua\local\export;

use context_module;
use mod_smoothlingua\local\player\widget_input;
use mod_smoothlingua\local\player\written_response;

/**
 * Собирает читаемый текст из допущенных карточек и их принятых значений.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @phpstan-type AcceptedValue array{sortindex:int,inputindex:int,choiceindex:?int,placeindex:?int,textvalue:?string,textformat?:?int,
 *     itemlabel:?string,choicelabel:?string}
 * @phpstan-type Segment array{text:string}|array{inputindex:int}
 * @phpstan-type Field array{type:'question'|'singleChoice'|'multipleChoice'|'matching'|'ordering'|'inline'|'textarea',
 *     key:?string,items:array<int,?string>,positions:array<int,?string>,segments:list<list<Segment>>,values:list<AcceptedValue>}
 * @phpstan-type Card array{pagetitle:string,tasktitle:string,instructions:list<string>,fields:list<Field>}
 */
final class text {
    /** @var string Разделитель четырёх частей заголовка. */
    private const string PATH_SEPARATOR = ' → ';

    /**
     * Собирает блоки в порядке подтверждённого охвата.
     *
     * @param string $coursetitle Готовое читаемое название курса.
     * @param string $lessontitle Готовое читаемое название урока.
     * @param list<Card> $cards Допущенные поля и значения последней итоговой сдачи.
     * @param context_module|null $context Контекст форматирования принятых многострочных ответов.
     * @return string Файл с переносами LF в UTF-8.
     */
    public static function render(
        string $coursetitle,
        string $lessontitle,
        array $cards,
        ?context_module $context = null,
    ): string {
        $text = '';
        foreach ($cards as $card) {
            $titles = [$coursetitle, $lessontitle, $card['pagetitle'], $card['tasktitle']];
            $path = implode(self::PATH_SEPARATOR, array_map(self::path_component(...), $titles));
            if ($text !== '') {
                $text .= "\n";
            }
            $text .= self::block($path, $card['instructions'], $card['fields'], $context);
            $text .= "\n";
        }
        return $text;
    }

    /**
     * Сохраняет компонент пути в одной строке и отделяет стрелки заголовка от разделителей.
     *
     * @param string $title Готовый читаемый заголовок.
     * @return string Компонент пути.
     */
    private static function path_component(string $title): string {
        // Раздельная замена сохраняет общий пробел двух соседних стрелок как неразрывный.
        return str_replace(["\n", ' →', '→ '], [' ', "\u{00A0}→", "→\u{00A0}"], widget_input::normalize_lines($title));
    }

    /**
     * Размещает отдельные инструкции перед строками полей карточки.
     *
     * @param string $path Готовый путь.
     * @param list<string> $instructions Собственные публичные инструкции.
     * @param list<Field> $fields Виджеты карточки в авторском порядке.
     * @param context_module|null $context Контекст форматирования ответа.
     * @return string Блок без добавленного конечного переноса строки.
     */
    private static function block(string $path, array $instructions, array $fields, ?context_module $context): string {
        $lines = [$path];
        if ($instructions !== []) {
            array_push($lines, ...array_map(widget_input::normalize_lines(...), $instructions));
            $lines[] = '';
        }
        foreach ($fields as $index => $field) {
            array_push($lines, ...self::field_lines($field, $index + 1, $context));
        }
        return implode("\n", $lines);
    }

    /**
     * Применяет формат соответствующего виджета к его геометрии и принятым строкам.
     *
     * @param Field $field Допущенный виджет.
     * @param int $number Номер виджета в карточке.
     * @param context_module|null $context Контекст форматирования ответа.
     * @return list<string> Строки или многострочные значения виджета.
     */
    private static function field_lines(array $field, int $number, ?context_module $context): array {
        $values = $field['values'];
        if ($field['type'] === 'ordering') {
            return self::ordering($field['positions'], $values);
        }
        $byinput = [];
        foreach ($values as $row) {
            $byinput[$row['inputindex']][] = $row;
        }
        $rows = $byinput[1] ?? [];
        $key = $field['key'];
        return match ($field['type']) {
            'question' => [self::line($key, $number, self::text_value($rows))],
            'textarea' => [self::line($key, $number, self::written_value($rows, $context))],
            'singleChoice' => [self::line($key, $number, self::choice_values($rows))],
            'multipleChoice' => [self::line($key, $number, self::choice_values($rows, multiple: true))],
            'matching' => self::matching($field['items'], $byinput),
            'inline' => self::inline($field['segments'], $byinput),
        };
    }

    /**
     * Создаёт ключ с литеральным значением или пустым ответом.
     *
     * @param string|null $key Собственная авторская подпись.
     * @param int $number Запасной номер по геометрии.
     * @param string $value Принятое значение или соединённые подписи.
     * @return string Строка ответа с нормализованными переносами.
     */
    private static function line(?string $key, int $number, string $value): string {
        $label = $key === null || $key === '' ? (string) $number : widget_input::normalize_lines($key);
        return $label . ($value === '' ? ':' : ': ' . widget_input::normalize_lines($value));
    }

    /**
     * Читает единственное сохранённое значение текстового поля.
     *
     * @param list<AcceptedValue> $rows Строки по адресу поля.
     * @return string Литерал, если адрес однозначен.
     */
    private static function text_value(array $rows): string {
        if (count($rows) !== 1 || $rows[0]['choiceindex'] !== null) {
            return '';
        }
        return $rows[0]['textvalue'] ?? '';
    }

    /** Читает только полную принятую пару многострочного поля. */
    private static function written_value(array $rows, ?context_module $context): string {
        if (count($rows) !== 1 || $rows[0]['choiceindex'] !== null || $rows[0]['placeindex'] !== null
                || !isset($rows[0]['textvalue'], $rows[0]['textformat'])) {
            return '';
        }
        if ($context === null) {
            throw new \coding_exception('Missing context for a formatted answer export.');
        }
        return written_response::plain($rows[0]['textvalue'], $rows[0]['textformat'], $context);
    }

    /**
     * Собирает подписи выбранных экземпляров в порядке строк сдачи.
     *
     * @param list<AcceptedValue> $rows Строки по адресу поля.
     * @param bool $multiple Разрешено несколько отдельных вариантов в том же поле.
     * @return string Подписи с разделителем.
     */
    private static function choice_values(array $rows, bool $multiple = false): string {
        if (!$multiple && count($rows) !== 1) {
            return '';
        }
        $labels = [];
        foreach ($rows as $row) {
            $choice = $row['choiceindex'];
            $label = $row['choicelabel'];
            if ($choice === null || $choice < 1 || $label === null) {
                continue;
            }
            $labels[$choice] ??= $label === '' ? get_string('responseoption', 'mod_smoothlingua', $choice) : $label;
        }
        return implode('; ', $labels);
    }

    /**
     * Сохраняет порядок текущих ключей сопоставления, в том числе пропущенных.
     *
     * @param array<int,?string> $items Авторские ключи по исходному номеру.
     * @param array<int,list<AcceptedValue>> $byinput Сохранённые строки по исходному номеру.
     * @return list<string> Ответы сопоставления.
     */
    private static function matching(array $items, array $byinput): array {
        $lines = [];
        foreach ($items as $index => $key) {
            $lines[] = self::line($key, $index, self::choice_values($byinput[$index] ?? []));
        }
        return $lines;
    }

    /**
     * Выводит текущие позиции и подписи действительно размещённых в них экземпляров.
     *
     * @param array<int,?string> $positions Авторские позиции по номеру назначения.
     * @param list<AcceptedValue> $values Сохранённые строки размещения.
     * @return list<string> Ответы по порядку позиций.
     */
    private static function ordering(array $positions, array $values): array {
        $byposition = [];
        foreach ($values as $row) {
            $position = $row['choiceindex'];
            if ($position !== null) {
                $byposition[$position][] = $row;
            }
        }
        $lines = [];
        foreach ($positions as $index => $key) {
            $lines[] = self::line($key, $index, self::placement_values($byposition[$index] ?? []));
        }
        return $lines;
    }

    /**
     * Сохраняет порядок строк сдачи, когда хотя бы один внутренний номер места отсутствует.
     *
     * @param list<AcceptedValue> $rows Сохранённые строки одной позиции в порядке sortindex.
     * @return string Подписи размещённых экземпляров с разделителем.
     */
    private static function placement_values(array $rows): string {
        $known = array_filter($rows, static fn(array $row): bool => $row['placeindex'] > 0);
        if (count($known) === count($rows)) {
            usort($rows, static fn(array $a, array $b): int => $a['placeindex'] <=> $b['placeindex']);
        }
        $labels = [];
        foreach ($rows as $row) {
            $label = $row['itemlabel'];
            if ($label !== null) {
                $labels[] = $label === '' ? get_string('responseitem', 'mod_smoothlingua', $row['inputindex']) : $label;
            }
        }
        return implode('; ', $labels);
    }

    /**
     * Подставляет принятый текст в подтверждённые сегменты публичных тел.
     *
     * @param list<list<Segment>> $bodies Публичные фрагменты и адреса в авторском порядке.
     * @param array<int,list<AcceptedValue>> $byinput Сохранённые строки по исходному номеру.
     * @return list<string> Тела с подстановками и переносами LF.
     */
    private static function inline(array $bodies, array $byinput): array {
        $lines = [];
        foreach ($bodies as $segments) {
            $body = '';
            foreach ($segments as $segment) {
                $body .= $segment['text'] ?? '_' . self::text_value($byinput[$segment['inputindex']] ?? []) . '_';
            }
            $lines[] = widget_input::normalize_lines($body);
        }
        return $lines;
    }
}
