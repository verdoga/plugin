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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use UnexpectedValueException;

/**
 * Проверяет текст и адреса полей, передаваемые из опубликованной ревизии в вывод.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(multifill_markup::class)]
final class multifill_display_test extends \basic_testcase {
    /** @var int Начало диапазона координат в сохранённых ревизиях 0.1.2. */
    private const int GAP_BASE = 268435456;

    /**
     * Создаёт прямую текстовую часть в формате входа reader.
     *
     * @param int $sortindex Позиция хранения.
     * @param string $value Исходная строка.
     * @param string $role Роль части.
     * @param string $hint Подсказка части.
     * @return array Данные одной части.
     */
    private static function part(int $sortindex, string $value, string $role = 'body', string $hint = ''): array {
        return [
            'sortindex' => $sortindex,
            'datatype' => 'text',
            'datarole' => $role,
            'hint' => $hint,
            'value' => $value,
        ];
    }

    /**
     * Собирает хранимое тело с явно заданными координатами импорта.
     *
     * @param string $text Исходные байты.
     * @param list<int> $offsets Сохранённые смещения, включая повреждённые в отрицательных примерах.
     * @return list<array> Прямые части ноды.
     */
    private static function prepared(string $text, array $offsets): array {
        $parts = [self::part(3, $text)];
        foreach ($offsets as $offset) {
            $parts[] = self::part(self::GAP_BASE + $offset, '_____', 'gap');
        }
        return $parts;
    }

    /**
     * Сверяет полный публичный результат независимо от порядка ключей внутри записи.
     *
     * @param list<array> $data Разрешённые части в исходном порядке.
     * @param list<array{0:int,1:int,2:int}> $locations Часть, номер поля и байт в видимом тексте.
     * @param array $actual Фактический результат проекции.
     */
    private function assert_projection(array $data, array $locations, array $actual): void {
        $this->assertEqualsCanonicalizing(['data', 'gaps'], array_keys($actual));
        $this->assertSame(array_keys($data), array_keys($actual['data']));
        foreach ($data as $index => $expected) {
            $row = $actual['data'][$index];
            ksort($expected);
            ksort($row);
            $this->assertSame($expected, $row);
        }
        $this->assertSame(array_keys($locations), array_keys($actual['gaps']));
        foreach ($locations as $index => [$sortindex, $inputindex, $byteoffset]) {
            $expected = compact('byteoffset', 'inputindex', 'sortindex');
            $gap = $actual['gaps'][$index];
            ksort($gap);
            $this->assertSame($expected, $gap);
        }
    }

    /** Шесть строк с теми же длинами, позициями и числом альтернатив, что у u7in-n053. */
    public function test_seven_fields_keep_their_source_numbers_and_all_surrounding_bytes(): void {
        $raw = "The lamp is _____{a} here.\nThey chose _____{b}\nLook under _____{c} before the storm.\n"
            . "Two paths lead _____{d}{e} and cross _____{f}{g}\nThe next _____{h}\nShe saw _____{i}";
        $visible = "The lamp is _____ here.\nThey chose _____\nLook under _____ before the storm.\n"
            . "Two paths lead _____ and cross _____\nThe next _____\nShe saw _____";
        $offsets = [12, 35, 52, 91, 107, 122, 136];
        $locations = [[3, 1, 12], [3, 2, 35], [3, 3, 52], [3, 4, 91], [3, 5, 107], [3, 6, 122], [3, 7, 136]];
        $expected = [self::part(3, $visible)];
        $this->assert_projection($expected, $locations, multifill_markup::project_display(
            revision_format::LEGACY,
            true,
            [self::part(3, $raw)],
        ));
        $this->assert_projection($expected, $locations, multifill_markup::project_display(
            revision_format::MULTIFILL,
            true,
            self::prepared($visible, $offsets),
        ));
    }

    /**
     * Непрерывная видимая серия может содержать несколько полей либо отдельный литерал.
     *
     * @return array<string,array{string,list<int>,string,list<array{int,int,int}>}>
     */
    public static function valid_intervals(): array {
        return [
            'adjacent fields' => ['__________', [0, 5], '__________', [[3, 1, 0], [3, 2, 5]]],
            'single literal suffix' => ['______', [0], '______', [[3, 1, 0]]],
            'escaped identical middle' => ['_____\\_____ _____', [0, 12], '__________ _____', [[3, 1, 0], [3, 2, 11]]],
            'escaped identical end' => ['_____ \\_____', [0], '_____ _____', [[3, 1, 0]]],
            'escaped identical start' => ['\\_____ _____', [7], '_____ _____', [[3, 1, 6]]],
            'utf8' => ['Я _____', [3], 'Я _____', [[3, 1, 3]]],
            'escaped brace after field' => ['_____\\{x\\}', [0], '_____{x}', [[3, 1, 0]]],
        ];
    }

    /**
     * Проекция использует хранимые байты до снятия экранирования.
     *
     * @param string $raw Хранимое тело.
     * @param list<int> $offsets Координаты в хранимом теле.
     * @param string $visible Ожидаемые байты.
     * @param list<array{int,int,int}> $locations Адреса полей на выходе.
     */
    #[DataProvider('valid_intervals')]
    public function test_prepared_coordinates(string $raw, array $offsets, string $visible, array $locations): void {
        $actual = multifill_markup::project_display(revision_format::MULTIFILL, true, self::prepared($raw, $offsets));
        $this->assert_projection([self::part(3, $visible)], $locations, $actual);
    }

    /** Файл сохраняет собственную позицию, роль и подсказку даже между строками координат. */
    public function test_interleaved_media_and_late_hint(): void {
        $asset = [
            'assetid' => 17,
            'sourcefilename' => 'clip.txt',
            'mimetype' => 'text/plain',
            'filesize' => 6,
            'file' => null,
            'url' => null,
            'downloadurl' => null,
        ];
        $file = [
            'sortindex' => self::GAP_BASE + 6,
            'datatype' => 'media',
            'datarole' => 'body',
            'hint' => 'File hint',
            'value' => $asset,
        ];
        $body = self::part(2, '_____ / _____', hint: 'First hint');
        $rows = [
            $body,
            self::part(4, '', 'multifillpart', 'Later hint'),
            self::part(5, '', 'multifillpart'),
            self::part(self::GAP_BASE, '_____', 'gap'),
            $file,
            self::part(self::GAP_BASE + 8, '_____', 'gap'),
        ];
        $actual = multifill_markup::project_display(revision_format::MULTIFILL, true, $rows);
        $hint = self::part(4, 'Later hint', 'hint');
        $this->assertContains($actual['data'][1]['hint'], [null, '']);
        $hint['hint'] = $actual['data'][1]['hint'];
        $this->assert_projection([$body, $hint, $file], [[2, 1, 0], [2, 2, 8]], $actual);

        $file['sortindex'] = 7;
        $rows = [self::part(3, 'Я _____{secret-a}_'), $file, self::part(9, '_____{secret-b}{secret-c}')];
        $actual = multifill_markup::project_display(revision_format::LEGACY, true, $rows);
        $expected = [self::part(3, 'Я ______'), $file, self::part(9, '_____')];
        $this->assert_projection($expected, [[3, 1, 3], [9, 2, 0]], $actual);
    }

    /**
     * Старые флаги без явного true сохраняют обычное редактируемое содержимое.
     *
     * @return array<string,array{revision_format,?bool,string}>
     */
    public static function textarea_modes(): array {
        $legacy = "_____{private-a}_____{private-b}{private-c}\n\n_____ <q> 0";
        $prepared = "__________\n\n_____ <q> 0";
        return [
            'legacy null' => [revision_format::LEGACY, null, $legacy],
            'legacy false' => [revision_format::LEGACY, false, $legacy],
            'prepared null' => [revision_format::MULTIFILL, null, $prepared],
            'prepared false' => [revision_format::MULTIFILL, false, $prepared],
        ];
    }

    /**
     * Производит текст для textarea с исходными переводами строк и без карты полей.
     *
     * @param revision_format $format Формат публикации.
     * @param bool|null $checkable Сохранённый флаг ноды.
     * @param string $raw Тело с учётом формата.
     */
    #[DataProvider('textarea_modes')]
    public function test_textarea_projection(revision_format $format, ?bool $checkable, string $raw): void {
        $actual = multifill_markup::project_display($format, $checkable, [self::part(2, $raw, hint: 'Keep me')]);
        $this->assert_projection([self::part(2, "__________\n\n_____ <q> 0", hint: 'Keep me')], [], $actual);
        $empty = self::part(2, '');
        $this->assert_projection([$empty], [], multifill_markup::project_display($format, $checkable, [$empty]));
    }

    /** Экранированная команда на физической строке остаётся литералом после однократного снятия escape. */
    public function test_command_lookalikes_and_indented_escaped_command(): void {
        $prefix = "🙂 mid @answer here\r\n@answering visible\r\n\t \\@AnSwEr\u{00a0}literal\r\n\r\n\\{ok\\} \\\\ <b> ";
        $visible = "🙂 mid @answer here\r\n@answering visible\r\n\t @AnSwEr\u{00a0}literal\r\n\r\n{ok} \\ <b> ";
        $locations = [[3, 1, strlen($visible)]];
        $expected = [self::part(3, $visible . '_____')];
        $this->assert_projection($expected, $locations, multifill_markup::project_display(
            revision_format::MULTIFILL,
            true,
            self::prepared($prefix . '_____', [strlen($prefix)]),
        ));
        $this->assert_projection($expected, $locations, multifill_markup::project_display(
            revision_format::LEGACY,
            true,
            [self::part(3, $prefix . '_____{PRIVATE}')],
        ));
    }

    /**
     * Повреждённые таблицы координат и сырые служебные цепочки из обоих форматов.
     *
     * @return array<string,array{revision_format,?bool,list<array>}>
     */
    public static function malformed_nodes(): array {
        $prepared = revision_format::MULTIFILL;
        $legacy = revision_format::LEGACY;
        $command = "prefix\r\n \t@AnSwEr\u{2003}PRIVATE";
        return [
            'missing adjacent first' => [$prepared, true, self::prepared('__________', [5])],
            'missing adjacent second' => [$prepared, true, self::prepared('__________', [0])],
            'orphan ordinary run' => [$prepared, true, self::prepared('_____ _____', [0])],
            'mismatched identical text' => [$prepared, true, self::prepared('\\_____ _____', [1])],
            'offset on escaped duplicate' => [$prepared, true, self::prepared('_____ \\_____', [0, 7])],
            'negative offset' => [$prepared, true, self::prepared('_____', [-1])],
            'offset beyond end' => [$prepared, true, self::prepared('_____', [5])],
            'offset within utf8 character' => [$prepared, true, self::prepared('🙂_____', [1])],
            'overlapping offsets' => [$prepared, true, self::prepared('__________', [0, 4])],
            'duplicate offset' => [$prepared, true, self::prepared('_____', [0, 0])],
            'out of order offsets' => [$prepared, true, self::prepared('_____ _____', [6, 0])],
            'missing all coordinates' => [$prepared, true, self::prepared('_____', [])],
            'two direct text bodies' => [$prepared, true, [self::part(1, 'text'), ...self::prepared('_____', [0])]],
            'textarea with coordinates' => [$prepared, false, self::prepared('_____', [0])],
            'unknown checkability with coordinates' => [$prepared, null, self::prepared('_____', [0])],
            'raw chain after adjacent fields' => [$prepared, true, self::prepared('__________{PRIVATE}', [0, 5])],
            'raw chain in textarea' => [$prepared, false, self::prepared('_____{PRIVATE}', [])],
            'legacy mixed inline' => [$legacy, true, [self::part(0, '_____{PRIVATE} _____')]],
            'legacy no fields' => [$legacy, true, [self::part(0, 'plain text')]],
            'legacy broken later body' => [$legacy, true, [self::part(0, '_____{X}'), self::part(2, '_____{PRIVATE')]],
            'legacy broken textarea' => [$legacy, null, [self::part(0, '_____{PRIVATE')]],
            'legacy second body directive' => [$legacy, false, [self::part(0, 'safe'), self::part(2, $command)]],
            'prepared directive' => [$prepared, true, self::prepared("_____\r\n" . $command, [0])],
            'command at end of line' => [$legacy, null, [self::part(0, "@answer\r\nPRIVATE")]],
        ];
    }

    /**
     * Повреждённая нода не даёт частичного результата или диагностического сообщения с ключом.
     *
     * @param revision_format $format Формат публикации.
     * @param bool|null $checkable Исходный флаг.
     * @param list<array> $rows Данные ноды.
     */
    #[DataProvider('malformed_nodes')]
    public function test_invalid_node_is_rejected_without_disclosing_answers(
        revision_format $format,
        ?bool $checkable,
        array $rows,
    ): void {
        try {
            multifill_markup::project_display($format, $checkable, $rows);
            $this->fail('Invalid multifill data was accepted.');
        } catch (UnexpectedValueException $error) {
            $this->assertStringNotContainsString('PRIVATE', $error->getMessage());
        }
    }
}
