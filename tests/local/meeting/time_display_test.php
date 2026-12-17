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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_smoothlingua\local\meeting;

use core\url;
use DateTimeImmutable;
use DateTimeZone;
use Dom\HTMLDocument;
use mod_smoothlingua\form\meeting_command;
use mod_smoothlingua\output\meeting_page;
use mod_smoothlingua\output\meeting_view;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Проверяет отображение обеих границ встречи при осеннем переводе часов.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(meeting_view::class)]
#[CoversClass(meeting_command::class)]
#[CoversClass(local_time::class)]
final class time_display_test extends \advanced_testcase {
    /** Один и тот же местный час различается по числовым смещениям в строке встречи. */
    public function test_row_disambiguates_both_ends_of_a_fold_interval(): void {
        $this->resetAfterTest();
        set_config('timezone', 'UTC');
        set_config('forcetimezone', '99');
        $this->setUser($this->getDataGenerator()->create_user(['lang' => 'en', 'timezone' => 'Europe/Berlin']));

        // 00:30 UTC + 60 минут даёт 01:30 UTC. В Берлине обе границы показывают 02:30.
        $start = new DateTimeImmutable('2030-10-27T00:30:00+00:00');
        $state = [
            'time_state' => 'confirmed',
            'cancellation_pending' => false,
            'proposal' => ['timestart' => $start->getTimestamp(), 'durationmins' => 60],
        ];
        $goals = [['cmid' => 1, 'groupname' => 'QA group', 'publication' => ['title' => 'QA lesson']]];
        $url = new url('/mod/smoothlingua/meeting.php', ['meetingid' => 1]);

        $row = meeting_view::row($state, $goals, $url);
        self::assertSame('Europe/Berlin', $row['timezone']);
        $parts = preg_split('/(?<!\d)0?2:30(?!\d)/u', $row['interval']);
        self::assertIsArray($parts);
        self::assertCount(3, $parts, $row['interval']);
        self::assertMatchesRegularExpression('/\+02:?00(?!\d)/', $parts[1], $row['interval']);
        self::assertMatchesRegularExpression('/\+01:?00(?!\d)/', $parts[2], $row['interval']);
    }

    /** Ошибка длительности сохраняет выбранную половину повторённого часа в форме Moodle. */
    public function test_invalid_duration_keeps_fold_offset_selected_on_redisplay(): void {
        $this->resetAfterTest();
        set_config('forcetimezone', 'Europe/Berlin');
        $this->setAdminUser();
        $fields = [
            'year' => '2030', 'month' => '10', 'day' => '27', 'hour' => '2', 'minute' => '30',
            'durationmins' => '0', 'offsetseconds' => '3600', 'timezoneid' => 'Europe/Berlin',
        ];
        $timezone = new DateTimeZone('Europe/Berlin');
        $invalid = local_time::resolve($fields, $timezone, 0);
        self::assertSame(['durationmins' => 'invalid_duration'], $invalid['errors']);
        self::assertSame([7200, 3600], $invalid['offsets']);

        $ids = ['courseid' => 2, 'cmid' => 1, 'nodeid' => 1, 'assignmentid' => 1];
        $form = meeting_page::form('create', $ids, 0, str_repeat('a', 32), $fields, $invalid['offsets'], true);
        $document = HTMLDocument::createFromString($form->render(), LIBXML_NOERROR);
        $selected = $document->querySelector('select[name="offsetseconds"] option[selected]');
        self::assertSame('3600', $selected?->getAttribute('value'));

        $corrected = local_time::resolve(['durationmins' => '45'] + $fields, $timezone, 0);
        self::assertSame([], $corrected['errors']);
        self::assertSame(gmmktime(1, 30, 0, 10, 27, 2030), $corrected['interval']['timestart']);
    }

    /**
     * Однозначное смещение не добавляет элемент в порядок клавиатурного фокуса.
     *
     * @param string|null $submittedoffset Явное смещение при техническом повторе либо отсутствие выбора.
     */
    #[TestWith([null], 'повтор после ошибки длительности')]
    #[TestWith(['0'], 'технический повтор с явно отправленным нулём')]
    public function test_unambiguous_redisplay_keeps_offset_hidden(?string $submittedoffset): void {
        $this->resetAfterTest();
        set_config('forcetimezone', 'UTC');
        $this->setAdminUser();
        $fields = [
            'year' => '2030', 'month' => '10', 'day' => '27', 'hour' => '2', 'minute' => '30',
            'durationmins' => $submittedoffset === null ? '0' : '45', 'timezoneid' => 'UTC',
        ];
        if ($submittedoffset !== null) {
            $fields['offsetseconds'] = $submittedoffset;
        }
        $offsets = local_time::resolve($fields, new DateTimeZone('UTC'), 0)['offsets'];
        self::assertSame([0], $offsets);

        $ids = ['courseid' => 2, 'cmid' => 1, 'nodeid' => 1, 'assignmentid' => 1];
        $form = meeting_page::form('create', $ids, 0, str_repeat('a', 32), $fields, $offsets, true);
        $document = HTMLDocument::createFromString($form->render(), LIBXML_NOERROR);
        self::assertNull($document->querySelector('select[name="offsetseconds"]'));
        $hidden = $document->querySelector('input[type="hidden"][name="offsetseconds"]');
        self::assertSame($submittedoffset ?? '', $hidden?->getAttribute('value'));

        $controls = $document->querySelectorAll('form input:not([type="hidden"]), form select, form button, form textarea');
        $names = [];
        foreach ($controls as $control) {
            $names[] = $control->getAttribute('name');
        }
        $duration = array_search('durationmins', $names, true);
        self::assertIsInt($duration);
        self::assertSame('submitbutton', $names[$duration + 1] ?? null);
    }
}
