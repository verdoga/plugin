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

namespace mod_smoothlingua\local\meeting;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Проверяет местный интервал по действующему часовому поясу Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class local_time {
    /** @var list<string> Компоненты календарного времени и длительность. */
    private const array REQUIRED = ['year', 'month', 'day', 'hour', 'minute', 'durationmins'];

    /** @var int Начало 0001 года UTC, допустимое в iCalendar. */
    private const int FIRST_ICAL_SECOND = -62135596800;

    /** @var int Последняя секунда 9999 года UTC, допустимая в iCalendar. */
    private const int LAST_ICAL_SECOND = 253402300799;

    /**
     * Проверяет предел длительности без привязки к конкретному началу встречи.
     *
     * @param int $durationmins Длительность в целых минутах.
     * @return bool Длительность помещается в представимый диапазон iCalendar.
     */
    public static function valid_duration(int $durationmins): bool {
        return $durationmins >= 1 && $durationmins <= intdiv(self::LAST_ICAL_SECOND - self::FIRST_ICAL_SECOND, MINSECS);
    }

    /**
     * Нормализует входные скаляры без календарных и часовых проверок.
     *
     * @param array $fields Компоненты локального интервала.
     * @return array{fields:array,errors:array<string,string>} Значения в стабильном порядке и ошибки формы.
     */
    public static function normalize(array $fields): array {
        $errors = [];
        $normalized = [];
        if (array_diff(array_keys($fields), [...self::REQUIRED, 'offsetseconds', 'timezoneid'])) {
            $errors['interval'] = 'invalid_fields';
        }
        foreach (self::REQUIRED as $field) {
            $value = self::integer($fields[$field] ?? null);
            if ($value === null) {
                $errors[$field] = 'invalid_integer';
            }
            $normalized[$field] = $value;
        }
        $normalized['offsetseconds'] = self::integer($fields['offsetseconds'] ?? null);
        if (isset($fields['offsetseconds']) && $normalized['offsetseconds'] === null) {
            $errors['offsetseconds'] = 'invalid_offset';
        }
        $timezoneid = $fields['timezoneid'] ?? null;
        if ($timezoneid !== null && (!is_string($timezoneid) || !preg_match('/\A[A-Za-z0-9_+:\/-]{1,128}\z/D', $timezoneid))) {
            $errors['timezoneid'] = 'timezone_changed';
            $timezoneid = null;
        }
        $normalized['timezoneid'] = $timezoneid;
        return ['fields' => $normalized, 'errors' => $errors];
    }

    /**
     * Разрешает точное UTC-начало, сохраняя различие между двумя смещениями при переводе часов.
     *
     * @param array $fields Григорианская дата, время, длительность и признаки выбора часового пояса.
     * @param DateTimeZone $timezone Актуальный пояс пользователя.
     * @param int $now Проверяемый серверный момент.
     * @return array{interval:?array{timestart:int,durationmins:int},errors:array<string,string>,offsets:list<int>}
     */
    public static function resolve(array $fields, DateTimeZone $timezone, int $now): array {
        $input = self::normalize($fields);
        $fields = $input['fields'];
        $errors = $input['errors'] + self::civil_errors($fields, $timezone);
        // Ошибки длительности и выбора смещения не мешают восстановить список смещений формы.
        if (array_diff_key($errors, ['durationmins' => true, 'offsetseconds' => true])) {
            return ['interval' => null, 'errors' => $errors, 'offsets' => []];
        }
        $candidates = self::candidates($fields, $timezone);
        $offsets = array_keys($candidates);
        if (!$offsets) {
            $errors['hour'] = 'nonexistent_local_time';
        } else if ($fields['offsetseconds'] === null && count($offsets) > 1) {
            $errors['offsetseconds'] ??= 'ambiguous_local_time';
        } else if (!isset($candidates[$fields['offsetseconds'] ?? $offsets[0]])) {
            $errors['offsetseconds'] = 'invalid_offset';
        }
        if ($errors) {
            return ['interval' => null, 'errors' => $errors, 'offsets' => $offsets];
        }
        $start = $candidates[$fields['offsetseconds'] ?? $offsets[0]];
        $duration = $fields['durationmins'];
        if ($start < self::FIRST_ICAL_SECOND || $start > self::LAST_ICAL_SECOND) {
            $errors['year'] = 'calendar_limit';
        } else if ($start <= $now) {
            $errors['hour'] = 'start_not_future';
        }
        if (!isset($errors['year']) && $duration > intdiv(self::LAST_ICAL_SECOND - $start, MINSECS)) {
            $errors['durationmins'] = 'calendar_limit';
        }
        $interval = $errors ? null : ['timestart' => $start, 'durationmins' => $duration];
        return ['interval' => $interval, 'errors' => $errors, 'offsets' => $offsets];
    }

    /**
     * Проверяет представимость десятичного целого до преобразования.
     *
     * @param mixed $value Скаляр формы.
     * @return int|null Проверенное целое.
     */
    private static function integer(mixed $value): ?int {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || !preg_match('/\A[+-]?[0-9]+\z/D', $value)) {
            return null;
        }
        $negative = $value[0] === '-';
        $digits = ltrim($value, '+-0');
        $canonical = $digits === '' ? '0' : ($negative ? '-' : '') . $digits;
        $number = (int) $canonical;
        return (string) $number === $canonical ? $number : null;
    }

    /**
     * Проверяет календарные пределы перед созданием UTC-отметки.
     *
     * @param array $fields Нормализованные компоненты.
     * @param DateTimeZone $timezone Актуальный пояс пользователя.
     * @return array<string,string> Ошибки отдельных полей.
     */
    private static function civil_errors(array $fields, DateTimeZone $timezone): array {
        $errors = [];
        if (isset($fields['year']) && ($fields['year'] < 1 || $fields['year'] > 9999)) {
            $errors['year'] = 'calendar_limit';
        } else if (isset($fields['year'], $fields['month'], $fields['day'])
                && !checkdate($fields['month'], $fields['day'], $fields['year'])) {
            $errors['day'] = 'invalid_date';
        }
        if (isset($fields['hour']) && ($fields['hour'] < 0 || $fields['hour'] > 23)) {
            $errors['hour'] = 'invalid_date';
        }
        if (isset($fields['minute']) && ($fields['minute'] < 0 || $fields['minute'] > 59)) {
            $errors['minute'] = 'invalid_date';
        }
        if (isset($fields['durationmins']) && $fields['durationmins'] < 1) {
            $errors['durationmins'] = 'invalid_duration';
        }
        if (isset($fields['timezoneid']) && $fields['timezoneid'] !== $timezone->getName()) {
            $errors['timezoneid'] = 'timezone_changed';
        }
        return $errors;
    }

    /**
     * Находит UTC-кандидатов для буквального местного времени, в порядке наступления.
     *
     * @param array $fields Проверенные календарные компоненты.
     * @param DateTimeZone $timezone Актуальный пояс пользователя.
     * @return array<int,int> UTC-метки по смещению.
     */
    private static function candidates(array $fields, DateTimeZone $timezone): array {
        $naive = (new DateTimeImmutable('@0'))
            ->setDate($fields['year'], $fields['month'], $fields['day'])
            ->setTime($fields['hour'], $fields['minute']);
        $wall = $naive->getTimestamp();
        $transitions = $timezone->getTransitions($wall - 172800, $wall + 172800);
        $offsets = $transitions === false ? [$timezone->getOffset($naive)] : array_unique(array_column($transitions, 'offset'));
        $candidates = [];
        foreach ($offsets as $offset) {
            $timestamp = $wall - $offset;
            $local = (new DateTimeImmutable('@' . $timestamp))->setTimezone($timezone);
            if ($local->format('Y-m-d H:i:s') === $naive->format('Y-m-d H:i:s')) {
                $candidates[$offset] = $timestamp;
            }
        }
        asort($candidates, SORT_NUMERIC);
        return $candidates;
    }
}
