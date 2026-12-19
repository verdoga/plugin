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
 * Форматирует учебную статистику для штатного блока урока.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lesson_statistics {
    /**
     * Преобразует нормализованные факты без чтения работ или контекста страницы.
     *
     * @param array $statistics Результат snapshot::statistics().
     * @param int $cmid Элемент курса, которому принадлежит тело блока.
     * @return array Контекст Mustache.
     */
    public static function export(array $statistics, int $cmid): array {
        $required = $statistics['requiredwork'];
        $known = $statistics['known'];
        $complete = $known && $required > 0 && $statistics['completedwork'] === $required;
        $percent = $required > 0 ? intdiv($statistics['completedwork'] * 10000, $required) / 100 : 0;
        $start = $statistics['firstsubmitted'];
        $finish = $complete ? $statistics['finishedsubmitted'] : null;
        $last = $statistics['lastsubmitted'];
        $periodend = $complete ? $finish : $last;

        return [
            'cmid' => $cmid,
            'progress' => match (true) {
                !$known => get_string('lessonstatisticsunavailable', 'mod_smoothlingua'),
                $required === 0 => get_string('lessonstatisticsnorequiredwork', 'mod_smoothlingua'),
                default => get_string('lessonstatisticspercent', 'mod_smoothlingua', format_float($percent, 2, true, true)),
            },
            'pages' => $known ? get_string('lessonstatisticspagecount', 'mod_smoothlingua', (object) [
                'completed' => $statistics['completedpages'], 'total' => $statistics['requiredpages'],
            ]) : false,
            'start' => self::date($start),
            'finish' => self::date($finish),
            'last' => self::date($last),
            'duration' => $start !== null && $periodend !== null ? self::duration($periodend - $start) : false,
            'durationlabel' => get_string(
                $complete ? 'lessonstatisticselapsed' : 'lessonstatisticselapsedincomplete',
                'mod_smoothlingua',
            ),
        ];
    }

    /** Даёт локальный текст Moodle и ISO 8601 для одной подтверждённой даты. */
    private static function date(?int $timestamp): array|false {
        return $timestamp === null ? false : [
            'text' => userdate($timestamp, get_string('strftimedatetime', 'langconfig')),
            'datetime' => gmdate('Y-m-d\TH:i:s\Z', $timestamp),
        ];
    }

    /** Разбивает измеренный календарный интервал без зависимости от перехода часов. */
    private static function duration(int $seconds): string {
        return get_string('lessonstatisticsduration', 'mod_smoothlingua', (object) [
            'days' => self::unit('day', intdiv($seconds, DAYSECS)),
            'hours' => self::unit('hour', intdiv($seconds % DAYSECS, HOURSECS)),
            'minutes' => self::unit('minute', intdiv($seconds % HOURSECS, MINSECS)),
        ]);
    }

    /** Выбирает форму числа, поддерживая формы one, few и many обеих локализаций. */
    private static function unit(string $unit, int $amount): string {
        $last = $amount % 10;
        $lasttwo = $amount % 100;
        $russian = explode('_', current_language(), 2)[0] === 'ru';
        $form = match (true) {
            $amount === 1, $russian && $last === 1 && $lasttwo !== 11 => 'one',
            $russian && $last >= 2 && $last <= 4 && ($lasttwo < 12 || $lasttwo > 14) => 'few',
            default => 'many',
        };
        return get_string('lessonstatistics' . $unit . $form, 'mod_smoothlingua', $amount);
    }
}
