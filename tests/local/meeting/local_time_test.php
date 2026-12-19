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

declare(strict_types=1);

namespace mod_smoothlingua\local\meeting;

use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет преобразование введённого времени в UTC до любых записей.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(local_time::class)]
final class local_time_test extends \basic_testcase {
    /** При переходе на летнее время Moodle не сдвигает введённое начало. */
    public function test_gap_is_rejected_without_normalising_the_wall_time(): void {
        $fields = self::wall(2027, 3, 14, 2, 30);
        $res = local_time::resolve($fields, new DateTimeZone('America/New_York'), 0);

        self::assertNull($res['interval']);
        self::assertContains('nonexistent_local_time', $res['errors']);
        self::assertSame([], $res['offsets']);
    }

    /** @return array<string, array{string, array<string, int>, int, int, int}> Два вида перевода часов. */
    public static function folds(): array {
        return [
            'час в Нью-Йорке' => [
                'America/New_York', self::wall(2027, 11, 7, 1, 30), -14400, -18000, gmmktime(5, 30, 0, 11, 7, 2027),
            ],
            'полчаса на Лорд-Хау' => [
                'Australia/Lord_Howe', self::wall(2027, 4, 4, 1, 45), 39600, 37800, gmmktime(14, 45, 0, 4, 3, 2027),
            ],
        ];
    }

    /** В повторяющемся местном времени выбор смещения определяет точное UTC-начало. */
    #[DataProvider('folds')]
    public function test_fold_requires_one_exact_offset(
        string $zone,
        array $fields,
        int $firstoffset,
        int $secondoffset,
        int $firstutc,
    ): void {
        $timezone = new DateTimeZone($zone);
        $ambiguous = local_time::resolve($fields, $timezone, 0);
        self::assertNull($ambiguous['interval']);
        self::assertNotEmpty($ambiguous['errors']);
        self::assertCount(2, $ambiguous['offsets']);

        $invalid = local_time::resolve($fields + ['offsetseconds' => 0], $timezone, 0);
        self::assertNull($invalid['interval']);
        self::assertNotEmpty($invalid['errors']);

        $first = local_time::resolve($fields + ['offsetseconds' => $firstoffset], $timezone, 0);
        $second = local_time::resolve($fields + ['offsetseconds' => $secondoffset], $timezone, 0);
        self::assertSame([], $first['errors']);
        self::assertSame([], $second['errors']);
        self::assertSame(['timestart' => $firstutc, 'durationmins' => 45], $first['interval']);
        $secondutc = $firstutc + $firstoffset - $secondoffset;
        self::assertSame(['timestart' => $secondutc, 'durationmins' => 45], $second['interval']);
    }

    /** Фиксированный дробный пояс разрешается без списка переходов. */
    public function test_fixed_fractional_timezone_and_stale_offset(): void {
        $timezone = new DateTimeZone('+05:45');
        $fields = self::wall(2028, 2, 29, 12, 30);
        $res = local_time::resolve($fields, $timezone, 0);

        self::assertSame([], $res['errors']);
        self::assertSame(['timestart' => gmmktime(6, 45, 0, 2, 29, 2028), 'durationmins' => 45], $res['interval']);

        $stale = local_time::resolve($fields + ['offsetseconds' => 0], $timezone, 0);
        self::assertNull($stale['interval']);
        self::assertNotEmpty($stale['errors']);
    }

    /** Нулевое смещение допустимо, а начало на текущей секунде уже прошло. */
    public function test_utc_zero_offset_and_exclusive_future_boundary(): void {
        $start = gmmktime(10, 0, 0, 1, 20, 2028);
        $fields = self::wall(2028, 1, 20, 10, 0) + ['offsetseconds' => 0];
        $timezone = new DateTimeZone('UTC');

        $future = local_time::resolve($fields, $timezone, $start - 1);
        self::assertSame(['timestart' => $start, 'durationmins' => 45], $future['interval']);
        self::assertSame([], $future['errors']);

        $elapsed = local_time::resolve($fields, $timezone, $start);
        self::assertNull($elapsed['interval']);
        self::assertNotEmpty($elapsed['errors']);
    }

    /** Начало и конец должны помещаться в четырёхзначный год экспорта Moodle. */
    public function test_utc_calendar_year_boundaries(): void {
        $timezone = new DateTimeZone('UTC');
        $outside = local_time::resolve(self::wall(10000, 1, 1, 0, 0), $timezone, 0);
        self::assertNull($outside['interval']);
        self::assertSame(['year' => 'calendar_limit'], $outside['errors']);

        $lastday = self::wall(9999, 12, 31, 23, 58);
        $shifted = local_time::resolve($lastday, new DateTimeZone('-01:00'), 0);
        self::assertNull($shifted['interval']);
        self::assertSame(['year' => 'calendar_limit'], $shifted['errors']);

        $overflow = local_time::resolve(['durationmins' => 2] + $lastday, $timezone, 0);
        self::assertNull($overflow['interval']);
        self::assertSame(['durationmins' => 'calendar_limit'], $overflow['errors']);

        $valid = local_time::resolve(['durationmins' => 1] + $lastday, $timezone, 0);
        self::assertSame([], $valid['errors']);
        self::assertSame('99991231T235900Z', gmdate('Ymd\THis\Z', $valid['interval']['timestart'] + 60));
    }

    /** Предел личного профиля шире допустимого остатка календаря для конкретной встречи. */
    public function test_duration_limit_is_independent_of_the_meeting_date(): void {
        $limit = 5258964959; // Целые минуты от 0001-01-01 00:00:00 до 9999-12-31 23:59:59 UTC.
        self::assertFalse(local_time::valid_duration(-1));
        self::assertFalse(local_time::valid_duration(0));
        self::assertTrue(local_time::valid_duration(1));
        self::assertTrue(local_time::valid_duration($limit));
        self::assertFalse(local_time::valid_duration($limit + 1));
        self::assertFalse(local_time::valid_duration(PHP_INT_MAX));

        $resolved = local_time::resolve(
            ['durationmins' => $limit] + self::wall(2030, 1, 16, 10, 20),
            new DateTimeZone('UTC'),
            0,
        );
        self::assertSame(['durationmins' => 'calendar_limit'], $resolved['errors']);
        self::assertNull($resolved['interval']);
    }

    /** @return array<string, array{array<string, mixed>}> Ошибки полей и вычисления конца. */
    public static function malformed_fields(): array {
        return [
            'невисокосный февраль' => [['year' => 2027, 'month' => 2, 'day' => 29]],
            'час вне диапазона' => [['hour' => 24]],
            'минута вне диапазона' => [['minute' => 60]],
            'нулевая длительность' => [['durationmins' => 0]],
            'дробная длительность' => [['durationmins' => '45.5']],
            'экспоненциальная длительность' => [['durationmins' => '4e1']],
            'переполнение длительности' => [['durationmins' => PHP_INT_MAX]],
            'переполнение конца' => [['durationmins' => intdiv(PHP_INT_MAX, 60)]],
            'дробное смещение' => [['offsetseconds' => 0.5]],
        ];
    }

    /** Недопустимые компоненты не превращаются в допустимый интервал. */
    #[DataProvider('malformed_fields')]
    public function test_invalid_local_fields_are_rejected(array $invalid): void {
        $fields = $invalid + self::wall(2028, 1, 20, 10, 0);
        $res = local_time::resolve($fields, new DateTimeZone('UTC'), 0);

        self::assertNull($res['interval']);
        self::assertNotEmpty($res['errors']);
    }

    /** @return array<string, int> Исходные компоненты локального ввода. */
    private static function wall(int $year, int $month, int $day, int $hour, int $minute): array {
        return compact('year', 'month', 'day', 'hour', 'minute') + ['durationmins' => 45];
    }
}
