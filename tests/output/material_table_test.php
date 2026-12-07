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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверки грамматики опубликованной таблицы и семантики её штатного представления.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(material_table::class)]
final class material_table_test extends \advanced_testcase {
    /**
     * Число столбцов определяется только верхним уровнем, включая пустые края.
     *
     * @param string $body Опубликованный DSL после декодирования JSON.
     * @param array $head Ожидаемые строки заголовка.
     * @param array $rows Ожидаемые строки основной части.
     */
    #[DataProvider('valid_tables')]
    public function test_parse_rectangular_rows(string $body, array $head, array $rows): void {
        $table = material_table::parse($body);
        self::assertEqualsCanonicalizing(['head', 'rows'], array_keys($table));
        self::assertSame($head, $table['head']);
        self::assertSame($rows, $table['rows']);
    }

    /** @return array<string,array{string,array,array}> Примеры M14 и DSL §3.4. */
    public static function valid_tables(): array {
        return [
            'two header rows, empty columns, escaped bar and split cell' => [
                "| H1 || H2 |\r\n| A  || B  |\r\n \t---\t\r\n\r\n| x\\|y || <first|second> |",
                [[[''], ['H1'], [''], ['H2'], ['']], [[''], ['A'], [''], ['B'], ['']]],
                [[[''], ['x|y'], [''], ['first', 'second'], ['']]],
            ],
            'original DSL verb forms' => [
                "Tense | Pronouns | Forms\n---\nPresent | <I | he, she, it> | <am | is>\nPast | <I | he, she, it> | <was | was>",
                [[['Tense'], ['Pronouns'], ['Forms']]],
                [
                    [['Present'], ['I', 'he, she, it'], ['am', 'is']],
                    [['Past'], ['I', 'he, she, it'], ['was', 'was']],
                ],
            ],
            'divider is special only as an entire unescaped line' => [
                "\t\\--- \n0\n   \t\n --- inside \n----",
                [],
                [[['---']], [['0']], [['--- inside']], [['----']]],
            ],
            'no Markdown inference' => [
                "A | B\n--- | ---\n0 | 1",
                [],
                [[['A'], ['B']], [['---'], ['---']], [['0'], ['1']]],
            ],
            'punctuation, Unicode, internal whitespace and literal comparisons' => [
                "\t1 < 2 и 3 > 2 | ʃa, b: c;\t d!  e \t",
                [],
                [[['1 < 2 и 3 > 2'], ["ʃa, b: c;\t d!  e"]]],
            ],
            'escaped edges, split with an empty middle and empty outer parts' => [
                '\<x\> | <1 \< 2||3 \> 2> | <|a\|b|>',
                [],
                [[['<x>'], ['1 < 2', '', '3 > 2'], ['', 'a|b', '']]],
            ],
            'even and odd backslash runs' => [
                'x' . str_repeat('\\', 2) . '|y' . "\n" . 'x' . str_repeat('\\', 3) . '|y|z',
                [],
                [[['x\\'], ['y']], [['x\\|y'], ['z']]],
            ],
            'tag escape at row start and at second cell start' => [
                '  \@note This is ordinary text. | \@note second',
                [],
                [[['@note This is ordinary text.'], ['\@note second']]],
            ],
            'heading escape at row start and at second cell start' => [
                '  \# This is not a heading. | \# second',
                [],
                [[['# This is not a heading.'], ['\# second']]],
            ],
            'tag and heading markers inside the first cell' => [
                'Text \@note and \# are internal',
                [],
                [[['Text \@note and \# are internal']]],
            ],
            'unescaped markers inside a line are ordinary text' => [
                "Text @note here | # Heading\nText # here | @note Nested",
                [],
                [[['Text @note here'], ['# Heading']], [['Text # here'], ['@note Nested']]],
            ],
            'escaped standalone braces are literal data' => [
                "  \\{\t\n\t\\}  ",
                [],
                [[['{']], [['}']]],
            ],
            'paired backslashes before row-start markers' => [
                <<<'DSL'
                \\@note first
                \\# second
                DSL,
                [],
                [[['\@note first']], [['\# second']]],
            ],
            'unknown escape, literal braces, entity and markup' => [
                '\q \{IPA\} & &#65; | \<em>Name</em\>',
                [],
                [[['\q {IPA} & &#65;'], ['<em>Name</em>']]],
            ],
            'only empty cells and parts are still rectangular' => [
                "||\n|<|>|",
                [],
                [[[''], [''], ['']], [[''], ['', ''], ['']]],
            ],
        ];
    }

    /**
     * Ошибка формы сохраняет границу локальной обработки в карточке.
     *
     * @param string $body Тело с одним нарушением.
     */
    #[DataProvider('invalid_tables')]
    public function test_parse_rejects_malformed_table(string $body): void {
        $this->expectException(\UnexpectedValueException::class);
        material_table::parse($body);
    }

    /** @return array<string,array{string}> Каждое нарушение имеет отдельный сценарий. */
    public static function invalid_tables(): array {
        return [
            'empty' => [''],
            'blank lines' => [" \t\r\n\t "],
            'only divider' => ['---'],
            'no header before divider' => [" \t\n---\nA"],
            'no body after divider' => ["A\n---\n\t "],
            'repeated divider' => ["H\n---\nA\n---\nB"],
            'unequal header widths' => ["A|B\nC\n---\nX|Y"],
            'unequal width across boundary' => ["A|B\n---\nX"],
            'unequal body widths' => ["A|B\nC|D|"],
            'unclosed split' => ['A | <x|y'],
            'escaped closer does not end split' => ['A | <x|y\>'],
            'split cannot span lines' => ["<a|b\nc|d>"],
            'nested split' => ['<a|<b|c>>'],
            'split without internal separator' => ['<only>'],
            'escaped internal separator is data' => ['<x\|y>'],
            'text follows split' => ['<a|b> suffix | c'],
            'closing angle at ordinary cell edge' => ["A | B> \t| C"],
            'nested tag at indented line start' => ["A | B\n  @note Nested | second"],
            'heading at indented line start' => ["  # Heading | second\n---\nA | B"],
            'opening block boundary inside body' => ["A\n{\nB"],
            'closing block boundary inside body' => ["A\n}\nB"],
            'standalone carriage return between data rows' => ["A\rB"],
        ];
    }

    /**
     * Две ошибки одной формы дают одну непустую причину без фрагмента авторского текста.
     *
     * @param string $pattern Тело таблицы с местом под авторский текст.
     */
    #[DataProvider('diagnostic_bodies')]
    public function test_parse_diagnostic_preserves_authored_text_privacy(string $pattern): void {
        $reasons = [];
        foreach (['AuthorOne', 'AuthorTwo'] as $literal) {
            try {
                material_table::parse(str_replace('TEXT', $literal, $pattern));
                self::fail('Ожидалась ошибка структуры таблицы.');
            } catch (\UnexpectedValueException $error) {
                self::assertNotSame('', $error->getMessage());
                self::assertStringNotContainsString($literal, $error->getMessage());
                $reasons[] = $error->getMessage();
            }
        }
        self::assertSame($reasons[0], $reasons[1]);
    }

    /** @return array<string,array{string}> Авторский текст находится в ошибочной или соседней строке. */
    public static function diagnostic_bodies(): array {
        return [
            'single split part' => ['<TEXT>'],
            'nested tag' => ['  @note TEXT | TEXT'],
            'heading' => ['  # TEXT | TEXT'],
            'opening brace' => ["TEXT\n{\nTEXT"],
            'closing brace' => ["TEXT\n}\nTEXT"],
            'standalone carriage return' => ["TEXT\rTEXT"],
        ];
    }

    /**
     * Проверяет настоящий шаблон Moodle на прямоугольных строках с двумя заголовками или без них.
     *
     * @param bool $hashead Переданы две авторские строки заголовков.
     * @param string $labelledby ID авторского заголовка или пустая строка при его отсутствии.
     */
    #[DataProvider('heading_modes')]
    public function test_render_table_semantics(bool $hashead, string $labelledby): void {
        $head = $hashead ? [['', 'H1', '', 'H2', ''], ['', 'A', '', 'B', '']] : [];
        $literal = '<em>Name</em> & &#65; / &#x42;';
        $context = [
            'hashead' => $hashead,
            'labelledby' => $labelledby,
            'head' => [],
            'rows' => [],
        ];
        foreach ($head as $row) {
            $context['head'][] = self::template_row(array_map(static fn(string $text): array => [$text], $row));
        }
        $context['rows'][] = self::template_row([[''], ['x|y'], [''], ['first', 'second'], ['']]);
        $context['rows'][] = self::template_row([['0'], [$literal], [''], ['last'], ['']]);
        $xpath = $this->render_table($context);

        self::assertCount(1, $xpath->query('//table'));
        $responsive = '//*[contains(concat(" ", normalize-space(@class), " "), " table-responsive ")]';
        $tablepath = '//table[contains(concat(" ", normalize-space(@class), " "), " table ")]';
        self::assertCount(1, $xpath->query($responsive . '[@tabindex="0"]' . $tablepath));
        self::assertCount($labelledby === '' ? 0 : 1, $xpath->query('//table/@aria-labelledby'));
        self::assertSame($labelledby, $xpath->evaluate('string(//table/@aria-labelledby)'));
        self::assertCount($hashead ? 1 : 0, $xpath->query('//table/thead'));
        self::assertCount(count($head), $xpath->query('//table/thead/tr'));
        foreach ($head as $index => $expected) {
            $rowpath = '//table/thead/tr[' . ($index + 1) . ']';
            self::assertCount(5, $xpath->query($rowpath . '/*'));
            self::assertSame($expected, self::cell_texts($xpath, $rowpath . '/th[@scope="col"]'));
        }
        self::assertCount(1, $xpath->query('//table/tbody'));
        self::assertCount(2, $xpath->query('//table/tbody/tr'));
        self::assertCount(0, $xpath->query('//table/tbody//th | //table//em'));
        self::assertSame(['0', $literal, '', 'last', ''], self::cell_texts($xpath, '//tbody/tr[2]/td'));
        self::assertSame(['', 'x|y', '', ''], self::cell_texts($xpath, '//tbody/tr[1]/td[position() != 4]'));
        $split = '//tbody/tr[1]/td[4]';
        self::assertSame(['first', 'second'], self::cell_texts($xpath, $split . '//text()[normalize-space(.) != ""]'));
        $blocks = $split . '//*[self::p or self::div or contains(concat(" ", normalize-space(@class), " "), " d-block ")]';
        self::assertTrue($xpath->query($split . '//br')->length > 0 || $xpath->query($blocks)->length >= 2);
        self::assertSame(['first', 'second'], self::split_lines($xpath, $split));
    }

    /** Пустая часть занимает строку между соседями, а литералы в шапке сохраняют исходное написание. */
    public function test_render_empty_middle_part_and_literal_heading(): void {
        $heading = 'Column &#67; / &#x44; & <em>Title</em>';
        $xpath = $this->render_table([
            'hashead' => true,
            'labelledby' => '',
            'head' => [self::template_row([[$heading]])],
            'rows' => [self::template_row([['first', '', 'second']])],
        ]);
        self::assertSame([$heading], self::cell_texts($xpath, '//table/thead/tr/th[@scope="col"]'));
        self::assertCount(0, $xpath->query('//table/thead//em'));
        $cell = '//table/tbody/tr/td';
        self::assertCount(1, $xpath->query($cell));
        self::assertSame(['first', '', 'second'], self::split_lines($xpath, $cell));
    }

    /**
     * Различает принудительный перенос и границу блока. Блок без текста или переноса не создаёт строку.
     *
     * @param \DOMXPath $xpath Документ вывода.
     * @param string $cell Путь к одной ячейке.
     * @return list<string> Строки с учётом позиции переносов и непустых блоков.
     */
    private static function split_lines(\DOMXPath $xpath, string $cell): array {
        $block = 'ancestor::*[self::td or self::p or self::div or '
            . 'contains(concat(" ", normalize-space(@class), " "), " d-block ")][1]';
        $lines = [];
        $line = '';
        $previousblock = null;
        foreach ($xpath->query($cell . '//text()[normalize-space(.) != ""] | ' . $cell . '//br') as $node) {
            $currentblock = $xpath->query($block, $node)->item(0)->getNodePath();
            if ($currentblock !== $previousblock && $line !== '') {
                $lines[] = $line;
                $line = '';
            }
            $previousblock = $currentblock;
            if ($node instanceof \DOMText) {
                $line .= $node->textContent;
            } else {
                $lines[] = $line;
                $line = '';
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }
        return array_map(static fn(string $text): string => trim(str_replace("\u{00A0}", ' ', $text)), $lines);
    }

    /**
     * Рендерит таблицу через штатный шаблон Moodle.
     *
     * @param array $context Подготовленные строки и доступное имя таблицы.
     * @return \DOMXPath Разобранный HTML шаблона.
     */
    private function render_table(array $context): \DOMXPath {
        global $PAGE;

        $this->resetAfterTest();
        $PAGE->set_context(\context_system::instance());
        $PAGE->set_url('/');
        $html = $PAGE->get_renderer('core')->render_from_template('mod_smoothlingua/material_table', $context);
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NONET));
        return new \DOMXPath($document);
    }

    /** @return array<string,array{bool,string}> Имя таблицы и присутствие шапки независимы. */
    public static function heading_modes(): array {
        return [
            'named with column headings' => [true, 'material-title-21'],
            'unnamed with column headings' => [true, ''],
            'named body only' => [false, 'material-title-24'],
            'unnamed body only' => [false, ''],
        ];
    }

    /**
     * Формирует строку входного контекста шаблона, включая пустые литеральные слоты.
     *
     * @param list<non-empty-list<string>> $cells Значения частей ячеек.
     * @return array{cells:list<array{parts:list<array{texthtml:string}>}>}
     */
    private static function template_row(array $cells): array {
        $row = [];
        foreach ($cells as $cell) {
            $parts = [];
            foreach ($cell as $text) {
                $parts[] = ['texthtml' => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true)];
            }
            $row[] = ['parts' => $parts];
        }
        return ['cells' => $row];
    }

    /**
     * Извлекает отображаемые строки, удаляя только внешний отступ разметки.
     *
     * @param \DOMXPath $xpath Документ реального вывода Moodle.
     * @param string $path Выражение для выбранных узлов.
     * @return list<string> Текст каждого узла в порядке документа.
     */
    private static function cell_texts(\DOMXPath $xpath, string $path): array {
        $values = [];
        foreach ($xpath->query($path) as $node) {
            $values[] = trim($node->textContent);
        }
        return $values;
    }
}
