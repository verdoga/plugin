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

namespace mod_smoothlingua\local\content;

use mod_smoothlingua\fixture_data;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../../fixture_data.php');

/**
 * Проверки разбора исходного multifill и проекции позиций в отображаемое тело.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(multifill_markup::class)]
final class multifill_markup_test extends \basic_testcase {
    /** Границы лексем байтовые, а конец одной альтернативы задаёт позицию возобновления следующей. */
    public function test_tokens_and_replay_at_each_boundary(): void {
        $text = 'Я_____{A}{β}{C}_____!';
        $expected = [
            ['kind' => 'text', 'start' => 0, 'end' => 2],
            ['kind' => 'gap', 'start' => 2, 'end' => 7, 'marked' => true],
            ['kind' => 'answer', 'start' => 7, 'end' => 10, 'value' => 'A', 'more' => true],
            ['kind' => 'answer', 'start' => 10, 'end' => 14, 'value' => 'β', 'more' => true],
            ['kind' => 'answer', 'start' => 14, 'end' => 17, 'value' => 'C', 'more' => false],
            ['kind' => 'gap', 'start' => 17, 'end' => 22, 'marked' => false],
            ['kind' => 'text', 'start' => 22, 'end' => 23],
        ];
        foreach ($expected as &$token) {
            ksort($token);
        }
        unset($token);
        foreach ($expected as $index => $first) {
            $tokens = multifill_markup::tokens($text, $first['start'], $first['kind'] === 'answer');
            self::assertInstanceOf(\Generator::class, $tokens);
            $actual = iterator_to_array($tokens, false);
            foreach ($actual as &$token) {
                ksort($token);
            }
            unset($token);
            self::assertSame(array_slice($expected, $index), $actual);
        }
        self::assertSame([], iterator_to_array(multifill_markup::tokens($text, 23), false));
        self::assertSame('_____', multifill_markup::PLACEHOLDER);
        self::assertSame(268435456, multifill_markup::GAP_SORT_BASE);
    }

    /** Восстановление с поздней пары длинной цепочки продолжает выдачу до следующего поля. */
    public function test_resume_deep_in_chain(): void {
        $prefix = '_____' . str_repeat('{старый}', 512);
        $source = $prefix . '{поздний}{последний}_____{другой}';
        $tokens = iterator_to_array(multifill_markup::tokens($source, strlen($prefix), true), false);
        self::assertSame(['answer', 'answer', 'gap', 'answer'], array_column($tokens, 'kind'));
        self::assertSame(['поздний', 'последний', 'другой'], array_column($tokens, 'value'));
        self::assertSame([true, false, false], array_column($tokens, 'more'));
        self::assertSame(strlen($prefix), $tokens[0]['start']);
        self::assertSame(strlen($source), $tokens[3]['end']);
    }

    /**
     * Проверяет режим и точные байты хранимого тела.
     *
     * @param string $source Исходный текст.
     * @param bool $ordinary Есть обычный пропуск.
     * @param bool $marked Есть пропуск с цепочкой.
     * @param string $stored Ожидаемый текст без смежных цепочек.
     */
    #[DataProvider('body_provider')]
    public function test_analyse(string $source, bool $ordinary, bool $marked, string $stored): void {
        $analysis = multifill_markup::analyse($source);
        ksort($analysis);
        self::assertSame(['error' => null, 'marked' => $marked, 'ordinary' => $ordinary, 'text' => $stored], $analysis);
    }

    /** @return array<string,array{string,bool,bool,string}> Области распознавания разметки. */
    public static function body_provider(): array {
        $expected = [
            'empty' => [false, false, ''],
            'single underscore' => [false, false, 'a_b'],
            'separated braces' => [true, false, " \t _____ {A}\r\n_____\t{B}\n_____\n{C}\n\n "],
            'ordinary without spaces' => [true, false, '_____x_____'],
            'escaped runs' => [false, false, '\\__ \\____ \\_____ \\______ \\__________ \\_____\\{A\\}'],
            'escaped opening brace' => [true, false, '_____\\{A\\}'],
            'unattached braces' => [false, true, "_____ {b}{c}\n{d}"],
            'alternative chains' => [false, true, '________________'],
            'ordinary then marked' => [true, true, "_____\r\n_____"],
            'marked then ordinary' => [true, true, '_____ + _____'],
            'backslash parity' => [false, true, '\\\\_____\\\\\\_____{b}'],
        ];
        $inputs = fixture_data::cases('phpunit/content/body-provider.json', array_keys($expected));
        $cases = [];
        foreach ($expected as $name => $result) {
            $cases[$name] = [...$inputs[$name], ...$result];
        }
        return $cases;
    }

    /** Имя @answer в теле сохраняется целиком, а смежная пара ответа удаляется. */
    public function test_analyse_preserves_literal_answer_text(): void {
        $prefix = "@answer\r\nПример\r \t@AnSwEr текст\n@answering\n";
        $analysis = multifill_markup::analyse($prefix . '_____{A}');
        self::assertNull($analysis['error']);
        self::assertTrue($analysis['marked']);
        self::assertFalse($analysis['ordinary']);
        self::assertSame($prefix . '_____', $analysis['text']);
    }

    /** Пунктуация, пробелы, дубликаты и составные символы входят в собственную альтернативу поля. */
    public function test_answer_values_preserve_author_spelling(): void {
        $pairs = [
            ['a\{b\}c', 'a{b}c'],
            ['a' . str_repeat('\\', 2), 'a\\'],
            ['x\q\_y', 'x\q\_y'],
            ['a/b;c!', 'a/b;c!'],
            ['  New  York ', '  New  York '],
            ["\u{a0}e\u{301}\u{a0}", "\u{a0}e\u{301}\u{a0}"],
            ['__', '__'],
            ['0', '0'],
            ['!', '!'],
            ['!', '!'],
            ["\u{200b}", "\u{200b}"],
        ];
        $source = '_____';
        foreach ($pairs as [$raw]) {
            $source .= '{' . $raw . '}';
        }
        $tokens = iterator_to_array(multifill_markup::tokens($source), false);
        self::assertSame('gap', $tokens[0]['kind']);
        self::assertTrue($tokens[0]['marked']);
        $answers = array_slice($tokens, 1);
        self::assertSame(array_fill(0, count($pairs), 'answer'), array_column($answers, 'kind'));
        self::assertSame(array_column($pairs, 1), array_column($answers, 'value'));
        self::assertSame([...array_fill(0, count($pairs) - 1, true), false], array_column($answers, 'more'));
    }

    /**
     * Диагностика указывает начало ошибочного пропуска даже при ошибке в последней паре.
     *
     * @param string $defect Некорректная серия или цепочка.
     * @param string $reason Машинная причина отказа.
     */
    #[DataProvider('error_provider')]
    public function test_first_error_coordinates(string $defect, string $reason): void {
        $prefix = "_____{A} _____\r\n\nЖ🙂e\u{301} ";
        $text = $prefix . $defect . "\n_____{}";
        $error = multifill_markup::analyse($text)['error'];
        ksort($error);
        self::assertSame(['byteoffset' => 27, 'column' => 6, 'line' => 3, 'reason' => $reason], $error);
        $tokens = iterator_to_array(multifill_markup::tokens($text), false);
        $last = end($tokens);
        self::assertSame('error', $last['kind']);
        $keys = array_keys($last);
        sort($keys);
        self::assertSame(['end', 'gapstart', 'kind', 'reason', 'start'], $keys);
        self::assertIsInt($last['start']);
        self::assertIsInt($last['end']);
        self::assertSame($reason, $last['reason']);
        self::assertSame(27, $last['gapstart']);
        self::assertSame(1, count(array_keys(array_column($tokens, 'kind'), 'error', true)));
    }

    /** @return array<string,array{string,string}> Дефекты длины, синтаксиса и Unicode-пустоты. */
    public static function error_provider(): array {
        $expected = [
            'two' => ['underscorelength'],
            'three' => ['underscorelength'],
            'four' => ['underscorelength'],
            'six' => ['underscorelength'],
            'ten' => ['underscorelength'],
            'empty first' => ['emptyanswer'],
            'empty third' => ['emptyanswer'],
            'nonbreaking space' => ['emptyanswer'],
            'unicode whitespace' => ['emptyanswer'],
            'nested opening' => ['nestedbrace'],
            'line feed' => ['multilineanswer'],
            'carriage return' => ['multilineanswer'],
            'crlf' => ['multilineanswer'],
        ];
        $inputs = fixture_data::cases('phpunit/content/error-provider.json', array_keys($expected));
        $cases = [];
        foreach ($expected as $name => $result) {
            $cases[$name] = [...$inputs[$name], ...$result];
        }
        return $cases;
    }

    /**
     * Считает физические строки и Unicode-символы, сохраняя исходную байтовую позицию.
     *
     * @param string $prefix Физические строки перед строкой с ошибкой.
     * @param int $byteoffset Исходная байтовая позиция пропуска.
     * @param int $line Ожидаемый номер физической строки.
     */
    #[DataProvider('line_break_provider')]
    public function test_error_coordinates_after_line_breaks(string $prefix, int $byteoffset, int $line): void {
        $error = multifill_markup::analyse($prefix . "Ж🙂e\u{301} __")['error'];
        self::assertSame([
            'reason' => 'underscorelength', 'byteoffset' => $byteoffset, 'line' => $line, 'column' => 6,
        ], $error);
    }

    /** @return array<string,array{string,int,int}> Физические строки, байтовая позиция и номер строки. */
    public static function line_break_provider(): array {
        return [
            'LF' => ["a\n", 12, 2],
            'CR' => ["a\r", 12, 2],
            'CRLF' => ["a\r\n", 13, 2],
            'mixed' => ["a\r\nb\rc\n", 17, 4],
        ];
    }

    /** Окончание элемента завершает ошибкой даже позднюю пару с экранированной закрывающей скобкой. */
    public function test_eof_does_not_close_answer(): void {
        foreach (['_____{', '_____{A', '_____{A}{B\}', '_____{   '] as $text) {
            $error = multifill_markup::analyse($text)['error'];
            ksort($error);
            self::assertSame(['byteoffset' => 0, 'column' => 1, 'line' => 1, 'reason' => 'unclosedanswer'], $error);
        }
    }

    /** После снятия косых позиции указывают на свои поля, включая соседние группы без разделителя. */
    public function test_projection_of_confirmed_offsets(): void {
        $prefix = "é\\_____ \\{x\\} " . str_repeat('\\', 2);
        $displayprefix = "é_____ {x} " . '\\';
        $suffix = ' \_____ \__ \_ \q {literal}';
        $displaysuffix = ' _____ __ \_ \q {literal}';
        $stored = $prefix . str_repeat('_', 11) . $suffix;
        $actual = multifill_markup::project_body($stored, [strlen($prefix), strlen($prefix) + 5]);
        ksort($actual);
        self::assertSame([
            'gapoffsets' => [strlen($displayprefix), strlen($displayprefix) + 5],
            'text' => $displayprefix . str_repeat('_', 11) . $displaysuffix,
        ], $actual);
    }

    /** Имя @answer становится литералом только у начала строки и при границе имени. */
    public function test_projection_of_escaped_answer_lines(): void {
        $stored = "\\@AnSwEr\tA\r\n\\@answer\nx\\@answer \\@answer\n\\@answers\n\\@answer!";
        $display = "@AnSwEr\tA\r\n@answer\nx\\@answer \\@answer\n\\@answers\n\\@answer!";
        self::assertSame($display, multifill_markup::project_body($stored, [])['text']);
        self::assertSame('@ANSWER', multifill_markup::project_body('\@ANSWER', [])['text']);
    }

    /**
     * Повреждённая привязка синтетического поля не может дать видимое поле ввода.
     *
     * @param string $stored Подготовленное тело.
     * @param array $positions Сохранённые байтовые смещения.
     */
    #[DataProvider('damaged_offsets_provider')]
    public function test_rejects_damaged_offsets(string $stored, array $positions): void {
        $this->expectException(\UnexpectedValueException::class);
        multifill_markup::project_body($stored, $positions);
    }

    /** @return array<string,array{string,list<int>}> Ошибки диапазона, наложения и порядка. */
    public static function damaged_offsets_provider(): array {
        return [
            'negative' => ['_____', [-1]],
            'end' => ['_____', [5]],
            'past end' => ['_____', [8]],
            'too short' => ['____', [0]],
            'foreign byte' => ['___x_', [0]],
            'unicode column used as byte' => ['é_____', [1]],
            'duplicated' => ['_____', [0, 0]],
            'overlapping' => ['__________', [0, 4]],
            'unordered' => ['_____ _____', [6, 0]],
            'escaped sequence' => ['\_____', [1]],
            'inside longer escaped run' => ['\__________', [5]],
        ];
    }

    /** Публичные сегменты хранят индексы исходных частей и режут UTF-8 только по байтовым позициям. */
    public function test_display_segments_keeps_public_literals_and_original_addresses(): void {
        $data = [
            ['sortindex' => 2, 'datatype' => 'text', 'datarole' => 'instruction', 'value' => 'PRIVATE-INSTRUCTION'],
            ['sortindex' => 11, 'datatype' => 'text', 'datarole' => 'body', 'value' => "Я_____ &amp;\r\n _____"],
            ['sortindex' => 13, 'datatype' => 'media', 'datarole' => 'body', 'value' => ['PRIVATE-ASSET']],
            ['sortindex' => 18, 'datatype' => 'text', 'datarole' => 'body', 'value' => '🙂__________ <em>'],
        ];
        $gaps = [
            ['sortindex' => 11, 'inputindex' => 1, 'byteoffset' => strlen("Я_____ &amp;\r\n ")],
            ['sortindex' => 18, 'inputindex' => 2, 'byteoffset' => 4],
            ['sortindex' => 18, 'inputindex' => 3, 'byteoffset' => 9],
        ];

        $display = multifill_markup::display_segments($data, $gaps);
        self::assertSame([1, 3], array_column($display, 'sourceindex'));
        self::assertSame([11, 18], array_column($display, 'sortindex'));
        self::assertSame([
            [['text' => "Я_____ &amp;\r\n "], ['inputindex' => 1]],
            [['text' => '🙂'], ['inputindex' => 2], ['inputindex' => 3], ['text' => ' <em>']],
        ], array_column($display, 'segments'));
    }

    /** Совпадение части подчёркиваний само по себе не разрешает адрес с неверным номером поля. */
    public function test_display_segments_rejects_discontinuous_input_address(): void {
        $data = [['sortindex' => 8, 'datatype' => 'text', 'datarole' => 'body', 'value' => 'é_____']];
        $gaps = [['sortindex' => 8, 'inputindex' => 2, 'byteoffset' => 2]];
        $this->expectException(\UnexpectedValueException::class);
        multifill_markup::display_segments($data, $gaps);
    }

    /** Номер символа UTF-8 не может подменить байтовое смещение публичного поля. */
    public function test_display_segments_rejects_character_offset_instead_of_byte_offset(): void {
        $data = [['sortindex' => 8, 'datatype' => 'text', 'datarole' => 'body', 'value' => 'é_____']];
        $gaps = [['sortindex' => 8, 'inputindex' => 1, 'byteoffset' => 1]];
        $this->expectException(\UnexpectedValueException::class);
        multifill_markup::display_segments($data, $gaps);
    }

}
