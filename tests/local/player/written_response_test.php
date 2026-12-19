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

namespace mod_smoothlingua\local\player;

use advanced_testcase;
use context_module;
use DOMDocument;
use DOMXPath;
use mod_smoothlingua\fixture_data;
use mod_smoothlingua\local\assignment\assignment_fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use UnexpectedValueException;

require_once(__DIR__ . '/../../fixture_data.php');
require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Проверяет Moodle-форматы письменного ответа и политику ресурсов.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(written_response::class)]
final class written_response_test extends advanced_testcase {
    use assignment_fixture;

    /** Контекст реального модуля для форматирования ответа. */
    private context_module $context;

    /** Задаёт контекст SmoothLingua и автора с правами Moodle. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->create_assignment_activity(NOGROUPS);
        [$author] = $this->assignment_users(1);
        $this->setUser($author);
        $this->context = context_module::instance($this->cmid);
    }

    /** @return array<string,array{array}> Форматы с независимыми эталонами вывода. */
    public static function answer_cases(): array {
        $cases = self::fixtures();
        $names = ['plain', 'html', 'markdown', 'moodle', 'empty'];
        $selected = array_intersect_key($cases, array_fill_keys($names, true));
        return array_map(static fn(array $case): array => [$case], $selected);
    }

    /**
     * Проверяет безопасную структуру HTML и сохранение смысловых границ в TXT.
     *
     * @param array $case Пара и ожидаемые представления из фикстуры.
     */
    #[DataProvider('answer_cases')]
    public function test_formats_preserve_structure_and_literal_text(array $case): void {
        ['textvalue' => $text, 'textformat' => $format] = $case['pair'];
        written_response::validate($text, $format);
        $html = written_response::html($text, $format, $this->context);
        $plain = written_response::plain($text, $format, $this->context);
        $dom = self::parse($html);
        $this->assert_safe_dom($dom);
        foreach ($case['structure'] ?? [] as $path => $expected) {
            $elements = $dom->query($path);
            self::assertCount(1, $elements, $path);
            self::assertSame($expected, $elements->item(0)->textContent, $path);
        }
        foreach ($case['visible'] ?? [] as $text) {
            self::assertStringContainsString($text, $dom->query('//body')->item(0)->textContent);
        }
        if (isset($case['plain'])) {
            self::assertSame($case['plain'], $plain);
        }
        if (isset($case['plainlines'])) {
            $this->assert_plain_lines($case['plainlines'], $plain);
        }
    }

    /** Сохраняет соседний текст и обычную ссылку даже при разрешённом в Moodle встраивании. */
    public function test_html_discards_resources_but_keeps_readable_text(): void {
        set_config('allowobjectembed', 1);
        set_config('enabletrusttext', 1);
        $case = self::fixtures()['embedded'];
        ['textvalue' => $text, 'textformat' => $format] = $case['pair'];
        $dom = self::parse(written_response::html($text, $format, $this->context));
        $this->assert_safe_dom($dom);
        $links = $dom->query('//a[@href]');
        self::assertCount(1, $links);
        self::assertSame($case['safehref'], $links->item(0)->getAttribute('href'));
        $visible = $dom->query('//body')->item(0)->textContent;
        $plain = written_response::plain($text, $format, $this->context);
        foreach ($case['visible'] as $marker) {
            self::assertStringContainsString($marker, $visible);
            self::assertStringContainsString($marker, $plain);
        }
        self::assertDoesNotMatchRegularExpression('~<[^>]+>|draftfile|@@PLUGINFILE@@|example\.invalid~i', $plain);
    }

    /** Не принимает Markdown, который создаёт активную файловую ссылку при форматировании. */
    public function test_markdown_file_syntax_is_refused(): void {
        $pair = self::fixtures()['embeddedmarkdown']['pair'];
        $this->expectException(UnexpectedValueException::class);
        written_response::validate($pair['textvalue'], $pair['textformat']);
    }

    /** @param int $format Moodle-формат вне области письменного ответа. */
    #[TestWith([3])]
    #[TestWith([-1])]
    #[TestWith([99])]
    public function test_unsupported_format_is_refused(int $format): void {
        $this->expectException(UnexpectedValueException::class);
        written_response::validate('Текст', $format);
    }

    /** @return array<string,array> Локальные независимые пары и их ожидаемый вывод. */
    private static function fixtures(): array {
        return fixture_data::json('phpunit/written_response/roundtrip.json');
    }

    /**
     * @param string $html Отформатированный Moodle фрагмент.
     * @return DOMXPath Фактическая разметка фрагмента.
     */
    private static function parse(string $html): DOMXPath {
        $document = new DOMDocument();
        $body = '<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>';
        self::assertTrue($document->loadHTML($body, LIBXML_NOERROR | LIBXML_NOWARNING));
        return new DOMXPath($document);
    }

    /** @param DOMXPath $dom DOM, в котором проверяются именно активные элементы и атрибуты. */
    private function assert_safe_dom(DOMXPath $dom): void {
        $resources = '//img|//picture|//source|//audio|//video|//track|//iframe|//object|//embed|//svg';
        self::assertCount(0, $dom->query($resources));
        self::assertCount(0, $dom->query('//@src|//@srcset|//@poster|//@*[starts-with(name(), "on")]'));
    }

    /**
     * @param list<string> $markers Упорядоченные начала смысловых строк.
     * @param string $plain Обычный текст после форматирования.
     */
    private function assert_plain_lines(array $markers, string $plain): void {
        $escaped = array_map(static fn(string $marker): string => preg_quote($marker, '~'), $markers);
        $this->assertMatchesRegularExpression('~' . implode('[^\n]*\n+[^\n]*', $escaped) . '~u', $plain);
        self::assertDoesNotMatchRegularExpression('~<[^>]+>~', $plain);
    }
}
