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

use core\context\course;
use core\url;
use DateTimeImmutable;
use DateTimeZone;
use Dom\HTMLDocument;
use mod_smoothlingua\form\meeting_command;
use mod_smoothlingua\local\preference\profile;
use mod_smoothlingua\output\meeting_page;
use mod_smoothlingua\output\meeting_view;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Проверяет ввод и отображение локального времени встречи.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(meeting_view::class)]
#[CoversClass(meeting_command::class)]
#[CoversClass(meeting_page::class)]
#[CoversClass(local_time::class)]
final class time_display_test extends \advanced_testcase {
    /** @var array<string, int> Поля подтверждённой цели или выбранной версии. */
    private const array IDS = [
        'courseid' => 2, 'cmid' => 1, 'nodeid' => 1, 'assignmentid' => 1, 'meetingid' => 1, 'proposalid' => 1,
    ];

    /** Стартовая дата берётся после сдвига серверного времени и перевода в эффективный пояс. */
    public function test_empty_profiles_keep_plugin_defaults_in_each_user_timezone(): void {
        $this->resetAfterTest();
        set_config('timezone', 'UTC');
        set_config('forcetimezone', '99');
        $now = gmmktime(20, 40, 0, 1, 15, 2030);
        $generator = $this->getDataGenerator();

        $this->setUser($generator->create_user(['timezone' => 'Asia/Kathmandu']));
        self::assertSame(
            ['2030', '1', '16', '3', '25', '30', 'Asia/Kathmandu'],
            self::interval_values(self::initial_form('create', $now)),
        );

        $this->setUser($generator->create_user(['timezone' => 'UTC']));
        self::assertSame(
            ['2030', '1', '15', '21', '40', '30', 'UTC'],
            self::interval_values(self::initial_form('create', $now)),
        );
    }

    /** Предпочтения двух участников независимы и действуют в обоих курсах. */
    public function test_new_interval_defaults_follow_current_user_across_course_contexts(): void {
        global $PAGE;

        $this->resetAfterTest();
        set_config('timezone', 'UTC');
        set_config('forcetimezone', '99');
        $generator = $this->getDataGenerator();
        $first = $generator->create_user(['timezone' => 'Asia/Kathmandu']);
        $second = $generator->create_user(['timezone' => 'UTC']);
        $courses = [$generator->create_course(), $generator->create_course()];
        $now = gmmktime(20, 40, 0, 1, 15, 2030);
        $this->setUser($first);
        profile::set_meeting((int) $first->id, 0, null);
        $this->setUser($second);
        profile::set_meeting((int) $second->id, null, 75);

        foreach ($courses as $targetcourse) {
            $courseid = (int) $targetcourse->id;
            $generator->enrol_user($first->id, $courseid);
            $generator->enrol_user($second->id, $courseid);
            $PAGE->set_context(course::instance($courseid));
            $this->setUser($first);
            self::assertSame(
                ['2030', '1', '16', '0', '0', '30', 'Asia/Kathmandu'],
                self::interval_values(self::initial_form('create', $now, $courseid)),
            );
            $this->setUser($second);
            self::assertSame(
                ['2030', '1', '15', '21', '40', '75', 'UTC'],
                self::interval_values(self::initial_form('create', $now, $courseid)),
            );
        }

        $this->setUser($first);
        profile::set_meeting((int) $first->id, 23 * 60 + 59, 91);
        set_config('forcetimezone', 'Pacific/Auckland');
        foreach (['create', 'counterpropose', 'reschedule'] as $action) {
            self::assertSame(
                ['2030', '1', '16', '23', '59', '91', 'Pacific/Auckland'],
                self::interval_values(self::initial_form($action, $now)),
                $action,
            );
        }
        set_config('forcetimezone', 'UTC');
        self::assertSame(
            ['2030', '1', '15', '23', '59', '91', 'UTC'],
            self::interval_values(self::initial_form('counterpropose', $now)),
        );
    }

    /** Согласие, присоединение и отмена работают с выбранной версией без ввода интервала. */
    public function test_commands_for_existing_intervals_do_not_offer_interval_controls(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        profile::set_meeting((int) $user->id, 121, 94);
        foreach (['attach', 'accept_time', 'request_cancellation'] as $action) {
            $document = self::initial_form($action, gmmktime(20, 40, 0, 1, 15, 2030));
            foreach (meeting_command::INTERVAL as $field) {
                self::assertNull($document->querySelector('[name="' . $field . '"]'), $action . '/' . $field);
            }
            self::assertSame('1', self::input_value($document, 'proposalid'));
        }
    }

    /** Профиль сохраняет буквальные 02:30 в разрыве местного времени и дату до исправления. */
    public function test_initial_profile_gap_keeps_wall_time_and_is_rejected(): void {
        $this->resetAfterTest();
        set_config('forcetimezone', 'Europe/Berlin');
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        profile::set_meeting((int) $user->id, 150, 45);
        $now = gmmktime(23, 45, 0, 3, 30, 2030);
        $initial = self::initial_form('create', $now);
        self::assertSame(['2030', '3', '31', '2', '30', '45', 'Europe/Berlin'], self::interval_values($initial));
        self::assertNull($initial->querySelector('select[name="offsetseconds"]'));
        $fields = self::interval_fields($initial);
        $resolution = local_time::resolve($fields, new DateTimeZone('Europe/Berlin'), $now);
        self::assertSame(['hour' => 'nonexistent_local_time'], $resolution['errors']);
        self::assertNull($resolution['interval']);

        $key = self::input_value($initial, 'operationkey');
        profile::set_meeting((int) $user->id, 225, 110);
        $retry = meeting_page::form('create', self::IDS, $now, $key, $fields, $resolution['offsets'], true);
        $message = get_string('meetingerror_nonexistent_local_time', 'mod_smoothlingua');
        $retry->display_errors(['hour' => $message]);
        $document = HTMLDocument::createFromString($retry->render(), LIBXML_NOERROR);
        self::assertSame(self::interval_values($initial), self::interval_values($document));
        self::assertSame($key, self::input_value($document, 'operationkey'));
        self::assertStringContainsString($message, $document->querySelector('form')->textContent);
    }

    /** При повторяющемся часе форма требует выбор, а каждая половина даёт свой UTC. */
    public function test_initial_profile_fold_offers_both_offsets_without_selecting_either(): void {
        $this->resetAfterTest();
        set_config('forcetimezone', 'Europe/Berlin');
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $now = gmmktime(23, 45, 0, 10, 26, 2030);
        $standard = self::initial_form('create', $now);
        self::assertSame(['2030', '10', '27', '2', '45', '30', 'Europe/Berlin'], self::interval_values($standard));
        self::assertNull($standard->querySelector('select[name="offsetseconds"]'));

        profile::set_meeting((int) $user->id, 150, 60);
        $document = self::initial_form('create', $now);
        self::assertSame(['2030', '10', '27', '2', '30', '60', 'Europe/Berlin'], self::interval_values($document));
        $select = $document->querySelector('select[name="offsetseconds"]');
        self::assertNotNull($select);
        $options = [];
        foreach ($select->querySelectorAll('option') as $option) {
            $options[] = $option->getAttribute('value');
        }
        self::assertSame(['', '7200', '3600'], $options);
        $selected = $select->querySelector('option[selected]') ?? $select->querySelector('option');
        self::assertSame('', $selected?->getAttribute('value'));

        $timezone = new DateTimeZone('Europe/Berlin');
        $fields = self::interval_fields($document);
        self::assertSame(['offsetseconds' => 'ambiguous_local_time'], local_time::resolve($fields, $timezone, $now)['errors']);
        foreach ([7200 => 0, 3600 => 1] as $offset => $utchour) {
            $resolved = local_time::resolve(['offsetseconds' => (string) $offset] + $fields, $timezone, $now);
            self::assertSame([], $resolved['errors']);
            self::assertSame(
                ['timestart' => gmmktime($utchour, 30, 0, 10, 27, 2030), 'durationmins' => 60],
                $resolved['interval'],
            );
        }
    }

    /** Прошедшая полночь остаётся на стартовой дате, а неполный повтор не дополняется профилем. */
    public function test_elapsed_default_and_partial_redisplay_do_not_invent_an_interval(): void {
        $this->resetAfterTest();
        set_config('forcetimezone', 'UTC');
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        profile::set_meeting((int) $user->id, 0, 65);
        $now = gmmktime(20, 40, 0, 1, 15, 2030);
        $document = self::initial_form('create', $now);
        self::assertSame(['2030', '1', '15', '0', '0', '65', 'UTC'], self::interval_values($document));
        $result = local_time::resolve(self::interval_fields($document), new DateTimeZone('UTC'), $now);
        self::assertSame(['hour' => 'start_not_future'], $result['errors']);
        self::assertNull($result['interval']);

        $key = self::input_value($document, 'operationkey');
        foreach ([
            meeting_page::form('create', self::IDS, $now, $key),
            meeting_page::form('create', self::IDS, $now, null, [], [], true),
            meeting_page::form('create', self::IDS, $now, $key, [], [], true),
        ] as $retry) {
            $redisplay = HTMLDocument::createFromString($retry->render(), LIBXML_NOERROR);
            self::assertSame(['', '', '', '', '', '', 'UTC'], self::interval_values($redisplay));
        }
        $partial = meeting_page::form('create', self::IDS, $now, $key, ['minute' => '004', 'durationmins' => '0'], [], true);
        $redisplay = HTMLDocument::createFromString($partial->render(), LIBXML_NOERROR);
        self::assertSame(['', '', '', '', '004', '0', 'UTC'], self::interval_values($redisplay));
        self::assertSame($key, self::input_value($redisplay, 'operationkey'));
    }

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

    /** Создаёт HTML штатной формы из подтверждённого намерения и серверного времени. */
    private static function initial_form(string $action, int $now, int $courseid = 2): HTMLDocument {
        $form = meeting_page::form($action, ['courseid' => $courseid] + self::IDS, $now);
        return HTMLDocument::createFromString($form->render(), LIBXML_NOERROR);
    }

    /** @return array<string, string> Значения локального времени и длительности из формы. */
    private static function interval_fields(HTMLDocument $document): array {
        $fields = [];
        foreach (['year', 'month', 'day', 'hour', 'minute', 'durationmins', 'timezoneid'] as $field) {
            $fields[$field] = self::input_value($document, $field);
        }
        return $fields;
    }

    /** @return list<string> Значения по порядку компонентов формы для утверждений. */
    private static function interval_values(HTMLDocument $document): array {
        return array_values(self::interval_fields($document));
    }

    /** Читает значение обязательного именованного контрола, включая пустую строку. */
    private static function input_value(HTMLDocument $document, string $name): string {
        $control = $document->querySelector('input[name="' . $name . '"]');
        self::assertNotNull($control, $name);
        return $control->getAttribute('value') ?? '';
    }
}
