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

namespace mod_smoothlingua\local\export;

use advanced_testcase;
use context_module;
use mod_smoothlingua\local\assignment\assignment_fixture;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Побайтовая проверка TXT по допущенной проекции карточек.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(text::class)]
final class text_test extends advanced_testcase {
    use assignment_fixture;

    /** Контекст для текстовой выдачи принятых ответов. */
    private context_module $context;

    /** Создаёт Moodle-контекст редакторных форматов. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->create_assignment_activity(NOGROUPS);
        $this->context = context_module::instance($this->cmid);
    }

    /** Без карточек экспорт не добавляет даже конечный перенос строки. */
    public function test_empty_export_has_no_bytes(): void {
        self::assertSame('', text::render('Course', 'Lesson', [], $this->context));
    }

    /** Сохраняет авторский порядок, исходные подписи экземпляров, литералы и пустые ответы. */
    public function test_exact_text_for_every_field_type(): void {
        $fields = [
            self::field('question', 'Сколько <em>букв</em> &amp; слов?', values: [
                self::value(2, 1, text: '0'),
            ]),
            self::field('singleChoice', 'Выберите маршрут', values: [
                self::value(7, 1, 4, choice: 'Старая &amp; <b>река</b>', text: 'PRIVATE-CHOICE-RAW'),
            ]),
            self::field('multipleChoice', 'Что посетили?', values: [
                self::value(2, 1, 9, choice: 'Река'),
                self::value(4, 1, 5, choice: 'Река'),
                self::value(8, 1, 7, choice: 'Музей'),
            ]),
            self::field('matching', items: [1 => 'Первый', 2 => null, 3 => 'Последний'], values: [
                self::value(1, 1, 8, choice: 'Выбранный <вариант>', item: 'PRIVATE-OLD-KEY'),
                self::value(2, 3, 4, choice: ''),
                self::value(3, 4, 9, choice: 'PRIVATE-STALE-MATCH'),
            ]),
            self::field('ordering', positions: [1 => null, 2 => null, 3 => null], values: [
                self::value(1, 2, 1, item: 'Старое имя'),
                self::value(2, 1, 3, item: ''),
                self::value(3, 3, null, item: 'PRIVATE-UNPLACED'),
                self::value(4, 4, 9, item: 'PRIVATE-STALE-POSITION'),
            ]),
            self::field('ordering', positions: [1 => 'Утро', 2 => 'Полдень', 3 => 'Вечер'], values: [
                self::value(1, 2, 1, 2, item: 'Прогулка'),
                self::value(2, 3, 1, 1, item: 'Сад'),
                self::value(3, 1, 1, 3, item: 'Прогулка'),
                self::value(4, 5, 3, 2, item: 'Парк'),
                self::value(5, 6, 3, item: 'Рынок', choice: 'PRIVATE-SAVED-GROUP-NAME'),
                self::value(7, 4, 3, 1, item: 'Театр'),
            ]),
            self::field('inline', segments: [
                [['text' => "До _____\r\n"], ['inputindex' => 1], ['text' => ' + '], ['inputindex' => 2]],
                [['text' => 'Ещё '], ['inputindex' => 3], ['text' => ' и '], ['inputindex' => 4], ['text' => '.']],
            ], values: [
                self::value(2, 3, text: '<x>&amp;_'),
                self::value(5, 1, text: 'ответ'),
                self::value(8, 4, text: ''),
            ]),
            self::field('textarea', values: [
                self::value(1, 1, text: " \t<письмо> &amp; \\n\r\n\r0\rпоследняя\n", format: (int) FORMAT_PLAIN),
            ]),
        ];
        $card = [
            'pagetitle' => 'Page 3',
            'tasktitle' => "Задание\r\n5",
            'instructions' => ["См. <em>текст</em> &amp; рисунок.\r\n\r\nСохраните абзац.", 'Заполните поля.'],
            'fields' => $fields,
        ];
        $next = [
            'pagetitle' => 'Проверка',
            'tasktitle' => 'Exercise 1',
            'instructions' => [],
            'fields' => [self::field('question')],
        ];
        $expected = <<<'TXT'
Курс → разговор → Урок → Page 3 → Задание 5
См. <em>текст</em> &amp; рисунок.

Сохраните абзац.
Заполните поля.

Сколько <em>букв</em> &amp; слов?: 0
Выберите маршрут: Старая &amp; <b>река</b>
Что посетили?: Река; Река; Музей
Первый: Выбранный <вариант>
2:
Последний: Option 4
1: Старое имя
2:
3: Item 1
Утро: Сад; Прогулка; Прогулка
Полдень:
Вечер: Парк; Рынок; Театр
До _____
_ответ_ + __
Ещё _<x>&amp;__ и __.
TXT;
        $expected .= "\n8:  \t<письмо> &amp; \\n\n\n0\nпоследняя\n";
        $expected .= "\n\nКурс → разговор → Урок → Проверка → Exercise 1\n1:\n";
        $actual = text::render('Курс → разговор', 'Урок', [$card, $next], $this->context);
        self::assertSame($expected, $actual);
        self::assertSame(3, substr_count(strtok($actual, "\n"), ' → '));
        self::assertStringNotContainsString('PRIVATE-', $actual);
    }

    /** Авторская стрелка на границе названия не образует дополнительный разделитель пути. */
    public function test_literal_arrows_at_title_edges_keep_four_path_components(): void {
        $card = [
            'pagetitle' => 'Страница  →  место',
            'tasktitle' => "Задание\r\n→\r→ без пробелов→внутри",
            'instructions' => [],
            'fields' => [self::field('question')],
        ];
        $actual = text::render('Курс →', '→ Урок', [$card], $this->context);
        $path = explode("\n", $actual, 2)[0];
        $components = explode(' → ', $path);

        self::assertCount(4, $components);
        self::assertSame([
            "Курс\u{00A0}→",
            "→\u{00A0}Урок",
            "Страница \u{00A0}→\u{00A0} место",
            "Задание\u{00A0}→\u{00A0}→\u{00A0}без пробелов→внутри",
        ], $components);
    }

    /** Отсутствующая подпись принятого экземпляра не превращается в резервную подпись пустого литерала. */
    public function test_only_accepted_values_for_current_addresses_are_rendered(): void {
        $card = [
            'pagetitle' => 'Page',
            'tasktitle' => 'Task',
            'instructions' => [],
            'fields' => [
                self::field('question', values: [
                    self::value(1, 2, text: 'PRIVATE-WRONG-FIELD'),
                    self::value(2, 1, 2, text: 'PRIVATE-WRONG-TYPE'),
                ]),
                self::field('singleChoice', values: [self::value(1, 1, 3)]),
                self::field('multipleChoice'),
                self::field('matching', items: [1 => 'Пара'], values: [self::value(1, 1, 2)]),
                self::field('ordering', positions: [1 => 'Группа'], values: [self::value(1, 1, 1)]),
                self::field('inline', segments: [[['text' => 'Поле '], ['inputindex' => 1]]]),
                self::field('textarea', 'Письмо', values: [self::value(1, 1, text: '', format: (int) FORMAT_PLAIN)]),
            ],
        ];
        self::assertSame(
            "Course → Lesson → Page → Task\n1:\n2:\n3:\nПара:\nГруппа:\nПоле __\nПисьмо:\n",
            text::render('Course', 'Lesson', [$card], $this->context),
        );
    }

    /** @return array Поле принятой проекции, без данных рендеринга плеера. */
    private static function field(
        string $type,
        ?string $key = null,
        array $items = [],
        array $positions = [],
        array $segments = [],
        array $values = [],
    ): array {
        return compact('type', 'key', 'items', 'positions', 'segments', 'values');
    }

    /** @return array Строка принятого ввода с постоянными адресами экземпляров. */
    private static function value(
        int $sortindex,
        int $inputindex,
        ?int $choiceindex = null,
        ?int $placeindex = null,
        ?string $text = null,
        ?string $item = null,
        ?string $choice = null,
        ?int $format = null,
    ): array {
        return [
            'sortindex' => $sortindex, 'inputindex' => $inputindex, 'choiceindex' => $choiceindex,
            'placeindex' => $placeindex, 'textvalue' => $text, 'itemlabel' => $item, 'choicelabel' => $choice, 'textformat' => $format,
        ];
    }
}
