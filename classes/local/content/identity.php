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
 * Определяет общий ключ поиска и правило сравнения идентификаторов уроков.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class identity {
    /**
     * Вычисляет ключ поиска урока. При совпадении ключей вызывающая сторона сверяет свёрнутые идентификаторы.
     *
     * @param string $sourceid Исходный идентификатор урока в UTF-8.
     * @return string SHA-256 свёрнутого идентификатора в виде 64 строчных шестнадцатеричных символов.
     */
    public static function lesson_key(string $sourceid): string {
        return hash('sha256', self::fold_lesson_id($sourceid));
    }

    /**
     * Различает блокировки одинакового исходного урока в разных курсах.
     *
     * @param int $courseid Идентификатор курса подтверждённого владельца.
     * @param string $sourcekey Проверенный ключ поиска урока.
     * @return string Ресурс общей фабрики блокировок публикации.
     */
    public static function lesson_lock_key(int $courseid, string $sourcekey): string {
        if ($courseid < 1) {
            throw new \coding_exception('A lesson lock requires a course ID');
        }
        return 'lesson:' . $courseid . ':' . $sourcekey;
    }

    /**
     * Применяет полное регистровое свёртывание Unicode, сохраняя пробелы и форму нормализации.
     *
     * @param string $sourceid Исходный идентификатор урока в UTF-8.
     * @return string Свёрнутый идентификатор в UTF-8 для сравнения.
     */
    public static function fold_lesson_id(string $sourceid): string {
        return mb_convert_case($sourceid, MB_CASE_FOLD, 'UTF-8');
    }
}
