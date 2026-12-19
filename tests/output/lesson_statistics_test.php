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

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет семантику и локализацию тела блока статистики.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(lesson_statistics::class)]
final class lesson_statistics_test extends \advanced_testcase {
    /** @var int Первая сдача непосредственно перед весенним переходом на летнее время в Берлине. */
    private const int BEFORE_DST = 1774745700;

    /** Открывает нативный контекст рендера с фиксированной локалью и часовым поясом. */
    protected function setUp(): void {
        global $PAGE;
        parent::setUp();
        $this->resetAfterTest();
        force_current_language('en');
        $this->setUser($this->getDataGenerator()->create_user(['timezone' => 'UTC']));
        $PAGE->set_context(\context_system::instance());
    }

    /** Процент усекается до сотых, а ряд завершения появляется только при точном полном результате. */
    #[DataProvider('fraction_cases')]
    public function test_fraction_and_dates(int $completed, int $required, string $percent): void {
        $first = self::BEFORE_DST;
        $complete = $completed === $required;
        $xpath = $this->render([
            'completedwork' => $completed, 'requiredwork' => $required,
            'completedpages' => $complete ? 2 : 1, 'requiredpages' => 2,
            'firstsubmitted' => $first, 'lastsubmitted' => $first + 60,
            'finishedsubmitted' => $complete ? $first : null,
        ]);
        self::assertSame(
            get_string('lessonstatisticspercent', 'mod_smoothlingua', $percent),
            $this->value($xpath, 'progress'),
        );
        self::assertSame($complete ? '2 of 2' : '1 of 2', $this->value($xpath, 'pages'));
        self::assertSame($complete ? 3 : 2, $xpath->query('//dl/dd/time')->length);
        self::assertSame($complete ? 1 : 0, count($this->values($xpath, 'finish')));
        self::assertSame($complete ? 0 : 1, count($this->values($xpath, 'elapsedincomplete')));
        self::assertSame($complete ? 1 : 0, count($this->values($xpath, 'elapsed')));
        $period = $this->value($xpath, $complete ? 'elapsed' : 'elapsedincomplete');
        self::assertStringContainsString($complete ? '0 minutes' : '1 minute', $period);
    }

    /** @return array<string,array{int,int,string}> Точные доли перед локализацией. */
    public static function fraction_cases(): array {
        return [
            'weighted exercises' => [1, 4, '25'],
            'just below one hundred' => [199, 200, '99.5'],
            'nearest integer would be one hundred' => [9999, 10000, '99.99'],
            'nearest hundredth would be one hundred' => [19999, 20000, '99.99'],
            'exact one hundred' => [200, 200, '100'],
        ];
    }

    /** Теория и неизвестный знаменатель имеют разные сообщения без пустых календарных строк. */
    public function test_zero_and_unknown_have_no_fake_dates(): void {
        $zero = $this->render();
        self::assertSame(
            get_string('lessonstatisticsnorequiredwork', 'mod_smoothlingua'),
            $this->value($zero, 'progress'),
        );
        self::assertSame('0 of 0', $this->value($zero, 'pages'));
        $this->assert_no_dates($zero);

        $unknown = $this->render(['known' => false]);
        self::assertStringContainsString(
            get_string('lessonstatisticsunavailable', 'mod_smoothlingua'),
            $unknown->evaluate('normalize-space(string(//body))'),
        );
        $this->assert_no_dates($unknown);
    }

    /** Один и тот же UTC-интервал имеет местные даты разных зон и длительность по прошедшим секундам. */
    #[DataProvider('timezones')]
    public function test_calendar_uses_local_text_and_utc_datetime(string $timezone): void {
        $this->setUser($this->getDataGenerator()->create_user(['timezone' => $timezone]));
        $start = self::BEFORE_DST;
        $last = $start + 600;
        $end = $start + 2 * DAYSECS + 3 * HOURSECS + 4 * MINSECS;
        $xpath = $this->render([
            'requiredwork' => 2, 'completedwork' => 2, 'requiredpages' => 2, 'completedpages' => 2,
            'firstsubmitted' => $start, 'lastsubmitted' => $end + 600, 'finishedsubmitted' => $end,
        ]);
        $format = get_string('strftimedatetime', 'langconfig');
        $this->assert_time($xpath, 'start', $start, userdate($start, $format));
        $this->assert_time($xpath, 'finish', $end, userdate($end, $format));
        $this->assert_time($xpath, 'last', $end + 600, userdate($end + 600, $format));
        $elapsed = $this->value($xpath, 'elapsed');
        foreach (['2 days', '3 hours', '4 minutes'] as $unit) {
            self::assertStringContainsString($unit, $elapsed);
        }

        $partial = $this->render([
            'requiredwork' => 2, 'completedwork' => 1, 'firstsubmitted' => $start, 'lastsubmitted' => $last,
        ]);
        $this->assert_time($partial, 'start', $start, userdate($start, $format));
        $this->assert_time($partial, 'last', $last, userdate($last, $format));
        self::assertStringContainsString('10 minutes', $this->value($partial, 'elapsedincomplete'));
    }

    /** @return array<string,array{string}> Разные местные представления одной шкалы UTC. */
    public static function timezones(): array {
        return ['through spring DST' => ['Europe/Berlin'], 'UTC control' => ['UTC']];
    }

    /** Русский пакет правильно склоняет полные дни и оставшиеся часы и минуты. */
    public function test_russian_duration_plural_forms(): void {
        global $CFG;
        $root = make_request_directory();
        [$otherroot, $localroot] = [$CFG->langotherroot, $CFG->langlocalroot];
        $CFG->langotherroot = $CFG->langlocalroot = $root;
        try {
            self::assertTrue(mkdir($root . '/ru'));
            self::assertNotFalse(file_put_contents(
                $root . '/ru/langconfig.php',
                '<?php $string["thislanguage"] = "Русский"; $string["parentlanguage"] = "en";',
            ));
            get_string_manager(true)->reset_caches(true);
            force_current_language('ru');
            $this->assert_russian_units();
        } finally {
            force_current_language('en');
            [$CFG->langotherroot, $CFG->langlocalroot] = [$otherroot, $localroot];
            get_string_manager(true)->reset_caches(true);
            remove_dir($root);
        }
    }

    /** Сверяет локализованные формы при реальном рендеринге шаблона. */
    private function assert_russian_units(): void {
        $start = self::BEFORE_DST;
        $forms = [
            0 => ['дней', 'часов', 'минут'], 1 => ['день', 'час', 'минута'],
            2 => ['дня', 'часа', 'минуты'], 4 => ['дня', 'часа', 'минуты'],
            5 => ['дней', 'часов', 'минут'], 11 => ['дней', 'часов', 'минут'],
            12 => ['дней', 'часов', 'минут'], 14 => ['дней', 'часов', 'минут'],
            21 => ['день', 'час', 'минута'], 22 => ['дня', 'часа', 'минуты'],
            101 => ['день', 'час', 'минута'], 111 => ['дней', 'часов', 'минут'],
        ];
        foreach ($forms as $days => [$dayform, $hourform, $minuteform]) {
            $remainder = $days % 100;
            $delta = $days * DAYSECS + $remainder * HOURSECS + $remainder * MINSECS;
            $xpath = $this->render([
                'completedwork' => 1, 'requiredwork' => 4, 'completedpages' => 1, 'requiredpages' => 2,
                'firstsubmitted' => $start, 'lastsubmitted' => $start + $delta,
            ]);
            self::assertSame('1 из 2', $this->value($xpath, 'pages'));
            $text = $this->value($xpath, 'elapsedincomplete');
            foreach (["$days $dayform", "$remainder $hourform", "$remainder $minuteform"] as $part) {
                self::assertMatchesRegularExpression('/(?<![\p{L}\p{N}])' . $part . '(?![\p{L}\p{N}])/u', $text);
            }
        }
    }

    /** Рендерит один экземпляр тела и читает выход как DOM. */
    private function render(array $values = []): DOMXPath {
        global $PAGE;
        $statistics = $values + [
            'known' => true, 'requiredwork' => 0, 'completedwork' => 0, 'requiredpages' => 0, 'completedpages' => 0,
            'firstsubmitted' => null, 'lastsubmitted' => null, 'finishedsubmitted' => null,
        ];
        $output = $PAGE->get_renderer('core');
        $model = lesson_statistics::export($statistics, 42);
        $html = $output->render_from_template('mod_smoothlingua/lesson_statistics', $model);
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML('<!DOCTYPE html><meta charset="utf-8"><body>' . $html, LIBXML_NOERROR));
        $xpath = new DOMXPath($document);
        self::assertSame(1, $xpath->query('//*[@data-sl-statistics]')->length);
        self::assertSame(1, $xpath->query('//dl')->length);
        self::assertSame(0, $xpath->query('//h1 | //h2 | //h3 | //h4 | //h5 | //h6')->length);
        self::assertSame($xpath->query('//dl/dt')->length, $xpath->query('//dl/dd')->length);
        return $xpath;
    }

    /** Читает ровно одно непустое значение именованной строки. */
    private function value(DOMXPath $xpath, string $suffix): string {
        $values = $this->values($xpath, $suffix);
        self::assertCount(1, $values, $suffix);
        $text = $xpath->evaluate('normalize-space(.)', $values[0]);
        self::assertNotSame('', $text);
        return $text;
    }

    /** @return list<DOMElement> Значения, следующие за локализованным термином. */
    private function values(DOMXPath $xpath, string $suffix): array {
        $label = get_string('lessonstatistics' . $suffix, 'mod_smoothlingua');
        return array_values(array_filter(
            iterator_to_array($xpath->query('//dl/dd')),
            static fn(DOMElement $value): bool => trim($value->previousElementSibling?->textContent ?? '') === $label,
        ));
    }

    /** При отсутствии сдач даты и длительность не получают пустых пар. */
    private function assert_no_dates(DOMXPath $xpath): void {
        self::assertSame(0, $xpath->query('//time')->length);
        foreach (['start', 'finish', 'last', 'elapsed', 'elapsedincomplete'] as $suffix) {
            self::assertSame([], $this->values($xpath, $suffix));
        }
    }

    /** Проверяет конкретные локальные часы и нормализованную ISO-дату в UTC. */
    private function assert_time(DOMXPath $xpath, string $suffix, int $timestamp, string $local): void {
        $values = $this->values($xpath, $suffix);
        self::assertCount(1, $values);
        $times = $xpath->query('./time', $values[0]);
        self::assertSame(1, $times->length);
        $time = $times->item(0);
        self::assertInstanceOf(DOMElement::class, $time);
        $utc = gmdate('Y-m-d\TH:i:s', $timestamp);
        self::assertContains($time->getAttribute('datetime'), [$utc . 'Z', $utc . '+00:00']);
        self::assertSame($local, trim($time->textContent));
    }
}
