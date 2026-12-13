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

namespace mod_smoothlingua\local\content;

/**
 * Сохраняет точные байты исходного текста в полях XMLDB text.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class text_storage {
    /** @var string Зарезервированное начало кодированной строки. */
    private const string PREFIX = '~smoothlingua:b64~';

    /**
     * Кодирует NUL для PostgreSQL text и экранирует совпадение со служебным префиксом.
     *
     * @param string|null $value Исходная строка или NULL.
     * @return string|null Значение для записи через DML.
     */
    public static function encode(?string $value): ?string {
        if ($value === null || (!str_starts_with($value, self::PREFIX) && !str_contains($value, "\0"))) {
            return $value;
        }

        return self::PREFIX . base64_encode($value);
    }

    /**
     * Восстанавливает исходное значение для сравнения, хеширования и чтения.
     *
     * @param string|null $value Значение, прочитанное через DML.
     * @return string|null Исходная строка или NULL.
     * @throws \UnexpectedValueException При повреждённом кодированном значении.
     */
    public static function decode(?string $value): ?string {
        if ($value === null || !str_starts_with($value, self::PREFIX)) {
            return $value;
        }

        $decoded = base64_decode(substr($value, strlen(self::PREFIX)), true);
        if ($decoded === false || self::encode($decoded) !== $value) {
            throw new \UnexpectedValueException('Invalid SmoothLingua text storage encoding.');
        }

        return $decoded;
    }
}
