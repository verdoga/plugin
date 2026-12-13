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

namespace mod_smoothlingua\local\review;

use invalid_parameter_exception;

/**
 * Формирует неизменяемые ключи области и версии принятой работы.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class identity {
    /**
     * @param int $courseid Курс.
     * @param int $cmid Элемент курса.
     * @param int $nodeid Постоянная цель.
     * @param int|null $assignmentid Назначение.
     * @param int|null $authorid Автор личной работы.
     * @param int|null $passno Проход для личной работы в назначении.
     * @return string Ключ области.
     */
    public static function scopekey(
        int $courseid,
        int $cmid,
        int $nodeid,
        ?int $assignmentid,
        ?int $authorid,
        ?int $passno,
    ): string {
        if (min($courseid, $cmid, $nodeid) < 1 || ($assignmentid !== null && $assignmentid < 1)) {
            throw new invalid_parameter_exception();
        }
        if ($authorid === null) {
            if ($assignmentid === null || $passno !== null) {
                throw new invalid_parameter_exception();
            }
            return self::digest([1, 'cycle', $courseid, $cmid, $nodeid, $assignmentid, null, null]);
        }
        if ($authorid < 1 || ($assignmentid === null) !== ($passno === null) || ($passno !== null && $passno < 1)) {
            throw new invalid_parameter_exception();
        }
        return self::digest([1, 'attempt', $courseid, $cmid, $nodeid, $assignmentid, $authorid, $passno]);
    }

    /**
     * @param string $scopekey Ключ проверенной области.
     * @param list<int> $attemptids Принятые попытки, принадлежность которых доказал их владелец.
     * @return string Ключ версии.
     */
    public static function sourcekey(string $scopekey, array $attemptids): string {
        if (!self::is_digest($scopekey) || $attemptids === []) {
            throw new invalid_parameter_exception();
        }
        foreach ($attemptids as $attemptid) {
            if (!is_int($attemptid) || $attemptid < 1) {
                throw new invalid_parameter_exception();
            }
        }
        $attemptids = array_unique($attemptids, SORT_NUMERIC);
        sort($attemptids, SORT_NUMERIC);
        return self::digest([1, $scopekey, $attemptids]);
    }

    /**
     * @param array $scope Область из доказательства владельца.
     * @return string Ключ области с нормализацией координат полного цикла.
     */
    public static function owner_scope(array $scope): string {
        $cycle = $scope['sourcekind'] === 'cycle';
        return self::scopekey(
            $scope['courseid'],
            $scope['cmid'],
            $scope['nodeid'],
            $scope['assignmentid'],
            $cycle ? null : $scope['authorids'][0],
            $cycle ? null : $scope['passno'],
        );
    }

    /**
     * @param string|null $value Ключ с каноническим hex-представлением.
     * @return bool Значение состоит ровно из 64 строчных шестнадцатеричных цифр.
     */
    public static function is_digest(?string $value): bool {
        return $value !== null && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }

    /**
     * @param array $values Порядок полей ключа зависит от назначения хеша.
     * @return string Канонический хеш.
     */
    private static function digest(array $values): string {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }
}
