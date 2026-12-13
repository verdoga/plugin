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

namespace mod_smoothlingua\output;

/**
 * Преобразует опубликованное тело DSL-таблицы в строки и части ячеек.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class material_table {
    /** @var string Фиксированная диагностика ошибки структуры. */
    private const string INVALID_STRUCTURE = 'Invalid SmoothLingua table structure.';

    /**
     * Разбирает таблицу с необязательной заголовочной частью.
     *
     * @param string $body Текст прямого тела таблицы.
     * @return array{head:list<list<non-empty-list<string>>>,rows:non-empty-list<list<non-empty-list<string>>>}
     * @throws \UnexpectedValueException При ошибке структуры таблицы.
     */
    public static function parse(string $body): array {
        $head = [];
        $rows = [];
        $width = null;
        foreach (explode("\n", str_replace("\r\n", "\n", $body)) as $line) {
            $line = trim($line, " \t");
            if ($line === '') {
                continue;
            }
            if ($line === '---') {
                if ($head !== [] || $rows === []) {
                    throw new \UnexpectedValueException(self::INVALID_STRUCTURE);
                }
                $head = $rows;
                $rows = [];
                continue;
            }

            $row = self::parse_row($line);
            $width ??= count($row);
            if (count($row) !== $width) {
                throw new \UnexpectedValueException(self::INVALID_STRUCTURE);
            }
            $rows[] = $row;
        }

        if ($rows === []) {
            throw new \UnexpectedValueException(self::INVALID_STRUCTURE);
        }
        return ['head' => $head, 'rows' => $rows];
    }

    /**
     * Читает ячейки верхнего уровня, включая пустую ячейку после конечной черты.
     *
     * @param string $line Непустая строка без внешних пробелов и табуляции.
     * @return non-empty-list<non-empty-list<string>>
     */
    private static function parse_row(string $line): array {
        // Служебные знаки строки проверяются до выделения ячеек и снятия экранирования.
        if ($line[0] === '@' || $line[0] === '#' || $line === '{' || $line === '}' || str_contains($line, "\r")) {
            throw new \UnexpectedValueException(self::INVALID_STRUCTURE);
        }
        if ($line === '\---') {
            return [['---']];
        }

        $cells = [];
        $length = strlen($line);
        $offset = 0;
        while (true) {
            $offset += strspn($line, " \t", $offset);
            if (($line[$offset] ?? null) === '<') {
                $cells[] = self::parse_split_cell($line, $offset);
            } else {
                $cells[] = [self::parse_plain_cell($line, $offset)];
            }
            if ($offset === $length) {
                return $cells;
            }
            $offset++;
        }
    }

    /**
     * Читает обычную ячейку до разделителя верхнего уровня или конца строки.
     *
     * @param string $line Строка исходной таблицы.
     * @param int $offset Позиция чтения, сдвигаемая до конца ячейки.
     * @return string Текст ячейки.
     */
    private static function parse_plain_cell(string $line, int &$offset): string {
        $value = '';
        $start = $offset;
        $length = strlen($line);
        for (; $offset < $length && $line[$offset] !== '|'; $offset++) {
            $character = $line[$offset];
            if ($character === '\\' && self::escapes_next($line, $offset, false, $offset === $start)) {
                $value .= $line[++$offset];
                continue;
            }
            if ($character === '>' && self::at_cell_end($line, $offset + 1)) {
                throw new \UnexpectedValueException(self::INVALID_STRUCTURE);
            }
            $value .= $character;
        }
        return rtrim($value, " \t");
    }

    /**
     * Читает части внутри угловых скобок как одну ячейку.
     *
     * @param string $line Строка исходной таблицы.
     * @param int $offset Позиция открывающей скобки, сдвигаемая до конца ячейки.
     * @return non-empty-list<string> Части ячейки в исходном порядке.
     */
    private static function parse_split_cell(string $line, int &$offset): array {
        $parts = [];
        $value = '';
        $length = strlen($line);
        for ($offset++; $offset < $length; $offset++) {
            $character = $line[$offset];
            if ($character === '\\' && self::escapes_next($line, $offset, true)) {
                $value .= $line[++$offset];
                continue;
            }
            if ($character === '<') {
                throw new \UnexpectedValueException(self::INVALID_STRUCTURE);
            }
            if ($character === '|') {
                $parts[] = trim($value, " \t");
                $value = '';
                continue;
            }
            if ($character === '>') {
                $offset++;
                $offset += strspn($line, " \t", $offset);
                if ($parts === [] || !in_array($line[$offset] ?? null, [null, '|'], true)) {
                    throw new \UnexpectedValueException(self::INVALID_STRUCTURE);
                }
                $parts[] = trim($value, " \t");
                return $parts;
            }
            $value .= $character;
        }
        throw new \UnexpectedValueException(self::INVALID_STRUCTURE);
    }

    /**
     * Проверяет, имеет ли следующий символ служебное значение в текущей позиции.
     *
     * @param string $line Строка исходной таблицы.
     * @param int $offset Позиция обратной косой черты.
     * @param bool $split Чтение внутри разделённой ячейки.
     * @param bool $atstart Позиция первого непробельного символа обычной ячейки.
     * @return bool Следующий символ нужно добавить буквально без обратной косой черты.
     */
    private static function escapes_next(string $line, int $offset, bool $split, bool $atstart = false): bool {
        return match ($line[$offset + 1] ?? null) {
            '\\', '{', '}', '|' => true,
            '@', '#' => $offset === 0,
            '<' => $split || $atstart,
            '>' => $split || self::at_cell_end($line, $offset + 2),
            default => false,
        };
    }

    /**
     * Проверяет границу ячейки после возможных пробелов и табуляции.
     *
     * @param string $line Строка исходной таблицы.
     * @param int $offset Начало проверки после потенциально служебного знака.
     * @return bool Следующий непробельный символ — разделитель либо строка закончилась.
     */
    private static function at_cell_end(string $line, int $offset): bool {
        $offset += strspn($line, " \t", $offset);
        $character = $line[$offset] ?? null;
        return $character === null || $character === '|';
    }
}
