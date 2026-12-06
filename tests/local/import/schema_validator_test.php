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

namespace mod_smoothlingua\local\import;

use core\exception\moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверки двух поставляемых схем и возобновления обхода урока.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(schema_validator::class)]
final class schema_validator_test extends \advanced_testcase {
    /** @var string Корректная дата сборки. */
    private const string CREATED = '2024-02-29T12:34:56Z';

    /** @var array Начальная точка независимой операции. */
    private const array START = [
        'inputoffset' => 0, 'outputoffset' => 0, 'cursorstate' => null, 'snapshotpieceid' => null, 'done' => false,
    ];

    /** @return array<string,mixed> Ограничения для малых синтетических документов. */
    private static function profile(): array {
        return [
            'maxdepth' => 64, 'maxkeybytes' => 128, 'maxobjectmembers' => 64, 'maxscalarbytes' => 4096,
            'maxnumberbytes' => 128, 'maxtokens' => 8192, 'maxmanifestbytes' => 65536, 'maxentrybytes' => 65536,
            'maxworkbytes' => 16777216, 'maxslicerecords' => 8192, 'maxsliceinputbytes' => 65536,
            'maxslicerecordbytes' => 65536, 'maxfreshworkns' => 4000000000,
            'minadmittedns' => ['lessonindex' => 1000000, 'lessonvalidate' => 1000000, 'buildplan' => 1000000],
        ];
    }

    /** @return array<string,mixed> Строка манифеста, до изменений пригодная для обеих ветвей course. */
    private static function listing(): array {
        return ['id' => '猫', 'title' => 'L', 'subtitle' => null, 'fileName' => 'l001.json', 'order' => null,
            'lineCount' => 0, 'createdAt' => self::CREATED, 'version' => 1];
    }

    /** @param array<string,mixed> $course Полное значение course. */
    private static function manifest(array $course): array {
        return ['formatVersion' => '1.0', 'createdAt' => self::CREATED, 'course' => $course];
    }

    /** @param array<string,mixed> $document Сериализуемый вход. */
    private static function json(array $document): string {
        return json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** @return \Generator<string,array{string,bool}> Полный манифест и ожидаемая валидность. */
    public static function manifest_cases(): \Generator {
        $entry = self::listing();
        $flat = ['title' => 'C', 'lessons' => [$entry], 'sections' => []];
        $section = ['title' => 'S', 'lessons' => [$entry]];
        $unit = ['title' => 'C', 'unit' => ['title' => 'U', 'lessons' => [], 'sections' => [$section]]];
        yield 'flat with one unweighted lesson' => [self::json(self::manifest($flat)), true];
        yield 'unit with section only' => [self::json(self::manifest($unit)), true];
        yield 'mixed oneOf branches' => [self::json(self::manifest($flat + ['unit' => $unit['unit']])), false];
        yield 'flat anyOf empty' => [self::json(self::manifest(array_replace($flat, ['lessons' => []]))), false];
        $unit['unit']['sections'] = [];
        yield 'unit anyOf empty' => [self::json(self::manifest($unit)), false];
        $unit['unit']['sections'] = [$section];
        $unit['unit']['sections'][0]['lessons'] = [];
        yield 'empty section' => [self::json(self::manifest($unit)), false];
        foreach ([
            'blank title' => ['title', "\u{feff}\u{2028}", false],
            'next line is not ECMAScript whitespace' => ['title', "\u{0085}", true],
            'BOM in id' => ['id', "x\u{feff}y", false],
            'control in id' => ['id', "x\0", false],
            'empty id' => ['id', '', false],
            'zero filename' => ['fileName', 'l000.json', false],
            'four digit filename' => ['fileName', 'l1000.json', true],
            'trailing newline' => ['fileName', "l001.json\n", false],
            'zero weight' => ['order', '000', false],
            'numeric weight' => ['order', 1, false],
            'padded weight' => ['order', '00001', true],
            'subtitle type' => ['subtitle', false, false],
            'version minimum' => ['version', 0, false],
            'line count minimum' => ['lineCount', -1, false],
            'extra property' => ['other', 0, false],
        ] as $label => [$key, $value, $valid]) {
            $candidate = $flat;
            $candidate['lessons'][0][$key] = $value;
            yield $label => [self::json(self::manifest($candidate)), $valid];
        }
        $candidate = $flat;
        unset($candidate['lessons'][0]['subtitle']);
        yield 'required nullable property missing' => [self::json(self::manifest($candidate)), false];
        $candidate = self::manifest($flat);
        $candidate['formatVersion'] = '2.0';
        yield 'wrong manifest version' => [self::json($candidate), false];
        $flat['lessons'][] = array_replace($entry, ['id' => 'B', 'order' => '2']);
        yield 'second lesson requires both weights' => [self::json(self::manifest($flat)), false];
        $flat['lessons'][0]['order'] = '1';
        yield 'second lesson weighted' => [self::json(self::manifest($flat)), true];
        foreach ([' repeated', 'two  spaces', 'tail ', "A\tB", "A\nB"] as $name) {
            $section['title'] = $name;
            $flat['sections'] = [$section];
            yield 'section spacing ' . bin2hex($name) => [self::json(self::manifest($flat)), false];
        }
    }

    /** @return \Generator<string,array{string,bool}> Порядок свойств, числа и массивы при uniqueItems. */
    public static function unique_cases(): \Generator {
        $first = array_replace(self::listing(), ['order' => '1', 'lineCount' => 'FIRST']);
        $second = array_reverse(array_replace($first, ['lineCount' => 'SECOND']), true);
        $section = ['title' => 'S', 'lessons' => [$first]];
        $other = ['lessons' => [$second], 'title' => 'S'];
        foreach (['flat', 'unit'] as $branch) {
            foreach (['equal numbers' => ['1.00', '10e-1', false],
                    'adjacent large integers' => ['9007199254740992', '9007199254740993', true]] as $label => $case) {
                [$left, $right, $valid] = $case;
                $body = ['title' => 'C', 'lessons' => [], 'sections' => [$section, $other]];
                $course = $branch === 'unit' ? ['title' => 'course', 'unit' => $body] : $body;
                $json = strtr(self::json(self::manifest($course)), ['"FIRST"' => $left, '"SECOND"' => $right]);
                yield "$branch $label" => [$json, $valid];
            }
        }
        $first['lineCount'] = 1;
        $second = array_replace($first, ['id' => 'B', 'order' => '2']);
        $course = ['title' => 'C', 'lessons' => [], 'sections' => [
            ['title' => 'S', 'lessons' => [$first, $second]],
            ['title' => 'S', 'lessons' => [$second, $first]],
        ]];
        yield 'different order within nested arrays' => [self::json(self::manifest($course)), true];
        $course = ['title' => 'C', 'lessons' => [$first, array_reverse($first, true)], 'sections' => []];
        $json = preg_replace('/猫/u', '\\u732b', self::json(self::manifest($course)), 1);
        yield 'equal decoded strings and reordered keys' => [$json, false];
    }

    /** @param array<string,mixed> $node Узел на единственной странице. */
    private static function lesson(array $node): array {
        return ['formatVersion' => '1.0', 'document' => ['id' => 'A', 'title' => '', 'version' => 1,
            'lineCount' => 0, 'createdAt' => self::CREATED, 'pages' => [['id' => 'p', 'title' => null, 'nodes' => [$node]]]]];
    }

    /** @param list<array> $data Исходные элементы данных в порядке следования. */
    private static function node(string $type = 'text', array $data = [], array $flags = []): array {
        return ['id' => 'n', 'type' => $type, 'flags' => (object)$flags, 'data' => $data, 'nodes' => []];
    }

    /** @param mixed $value Значение соответствующей ветви Data.oneOf. */
    private static function data(string $type, string $role, mixed $value): array {
        return ['type' => $type, 'role' => $role, 'value' => $value, 'answers' => [], 'hint' => ''];
    }

    /** @return \Generator<string,array{string,bool}> Узлы, флаги, рекурсия и независимые аппликаторы. */
    public static function lesson_cases(): \Generator {
        $option = self::data('text', 'option', 'A');
        $options = self::data('collection', 'options', [$option, $option]);
        $item = self::data('text', 'item', 'B');
        $items = self::data('collection', 'items', [$item, $item]);
        $position = self::data('text', 'position', 'C');
        $positions = self::data('collection', 'positions', [$position, $position]);
        $instruction = self::data('text', 'instruction', 'D');
        $body = self::data('text', 'body', '');
        $nochildrole = $body;
        unset($nochildrole['role']);
        $file = ['fileName' => 'voice.ogg', 'mimeType' => 'audio/ogg', 'content' => 'AA=='];
        foreach (['step', 'variants', 'variant', 'heading', 'instruction', 'note', 'alt', 'script', 'hint',
                'answerKey', 'example', 'wordList', 'table'] as $type) {
            yield "ordinary node $type" => [self::json(self::lesson(self::node($type))), true];
        }
        foreach ([
            'multifill checkable false' => [self::node('multifill', [], ['checkable' => false]), true],
            'task stepped true' => [self::node('task', [], ['stepped' => true]), true],
            'known node type' => [self::node(), true],
            'unknown node enum' => [self::node('not-a-node'), false],
            'task speaking false' => [self::node('task', [], ['speaking' => false]), true],
            'task checkable false schema' => [self::node('task', [], ['checkable' => false]), false],
            'unknown flag' => [self::node('task', [], ['other' => true]), false],
            'nonboolean flag' => [self::node('task', [], ['speaking' => 0]), false],
            'question checkable' => [self::node('question', [], ['checkable' => true]), true],
            'question stepped' => [self::node('question', [], ['stepped' => false]), false],
            'ordinary maxProperties' => [self::node('text', [], ['speaking' => false]), false],
            'top level role required alongside ref' => [self::node('text', [$nochildrole]), false],
            'top level singular forbidden alongside ref' => [self::node('text', [$item]), false],
            'nested role optional' => [self::node('text', [self::data('collection', 'body', [$nochildrole])]), true],
            'nested instruction forbidden alongside ref' => [
                self::node('text', [self::data('collection', 'body', [$instruction])]), false,
            ],
            'child option outside options' => [self::node('text', [self::data('collection', 'body', [$option])]), false],
            'zero options required' => [self::node('singleChoice'), false],
            'two options forbidden' => [self::node('singleChoice', [$options, $options]), false],
            'zero instructions permitted' => [self::node('multipleChoice', [$options]), true],
            'one instruction permitted' => [self::node('singleChoice', [$instruction, $options]), true],
            'two instructions forbidden' => [self::node('singleChoice', [$instruction, $options, $instruction]), false],
            'options short collection' => [self::node('singleChoice', [self::data('collection', 'options', [$option])]), false],
            'options require option child' => [
                self::node('singleChoice', [self::data('collection', 'options', [$body, $body])]), false,
            ],
            'instruction not contains' => [self::node('question', [$instruction]), false],
            'options not contains' => [self::node('text', [$options]), false],
            'positions not contains' => [self::node('text', [$positions]), false],
            'ordering positions optional' => [self::node('ordering', [$items]), true],
            'ordering one positions' => [self::node('ordering', [$items, $positions]), true],
            'ordering repeated positions' => [self::node('ordering', [$positions, $items, $positions]), false],
            'ordering short items' => [self::node('ordering', [self::data('collection', 'items', [$item])]), false],
            'ordering requires items' => [self::node('ordering', [$positions]), false],
            'ordering repeated items' => [self::node('ordering', [$items, $items]), false],
            'matching one item' => [self::node('matching', [$options, self::data('collection', 'items', [$item])]), true],
            'matching empty items' => [self::node('matching', [$options, self::data('collection', 'items', [])]), false],
            'schema accepts embedded file' => [self::node('media', [self::data('media', 'body', $file)]), true],
            'embedded file requires string' => [
                self::node('media', [self::data('media', 'body', array_replace($file, ['content' => false]))]), false,
            ],
            'embedded file requires mimeType' => [
                self::node('media', [self::data('media', 'body', ['fileName' => 'a.bin', 'content' => ''])]), false,
            ],
            'media does not apply array keyword to object' => [
                self::node('media', [self::data('media', 'body', $file + ['extra' => 1])]), true,
            ],
            'data role enum' => [self::node('text', [self::data('text', 'invalid', '')]), false],
            'data type enum' => [self::node('text', [self::data('unknown', 'body', '')]), false],
            'data oneOf wrong value' => [self::node('text', [self::data('text', 'body', [])]), false],
            'invalid answer type' => [self::node('text', [array_replace($body, ['answers' => [false]])]), false],
            'invalid nested node' => [array_replace(self::node(), ['nodes' => [self::node('unknown')]]), false],
        ] as $label => [$node, $valid]) {
            yield $label => [self::json(self::lesson($node)), $valid];
        }
        $doc = self::lesson(self::node());
        $doc['document'] = array_reverse($doc['document'] + ['other' => [false, null]], true);
        yield 'open object and arbitrary property order' => [self::json($doc), true];
        unset($doc['document']['pages'][0]['title']);
        yield 'page missing required nullable title' => [self::json($doc), false];
    }

    /** @return \Generator<string,array{string,bool}> Точные лексемы для целочисленного lineCount с minimum=0. */
    private static function number_cases(): \Generator {
        yield 'decimal integer' => ['1.0', true];
        yield 'integer exponent' => ['1e0', true];
        yield 'integer after scaling' => ['1234500e-2', true];
        yield 'fraction' => ['1.1', false];
        yield 'fraction rounded to integer by double' => ['9007199254740992.00000000001', false];
        yield 'tiny positive fraction' => ['1e-99999999999999999999999999', false];
        yield 'negative zero with large exponent' => ['-0e99999999999999999999999999', true];
        yield 'large nonnegative integer' => ['9223372036854775807', true];
        yield 'negative integral value' => ['-10e-1', false];
    }

    /** @return \Generator<string,array{string,bool}> UTC и даты вставки положительной секунды по таблице IERS. */
    private static function date_cases(): \Generator {
        yield 'first instant of year zero' => ['0000-01-01T00:00:00Z', true];
        yield 'leap day in year zero' => ['0000-02-29T00:00:00Z', true];
        yield 'day after leap day in February of year zero' => ['0000-02-30T00:00:00Z', false];
        yield 'leap day in year one' => ['0001-02-29T00:00:00Z', false];
        yield 'last ordinary second of year 9999' => ['9999-12-31T23:59:59Z', true];
        yield 'leap century' => ['2000-02-29T00:00:00Z', true];
        yield 'ordinary century' => ['1900-02-29T00:00:00Z', false];
        yield 'impossible day' => ['2024-04-31T12:30:01Z', false];
        yield 'impossible hour' => ['2024-01-01T24:00:00Z', false];
        yield 'first positive leap second' => ['1972-06-30T23:59:60Z', true];
        yield 'December positive leap second' => ['2016-12-31T23:59:60Z', true];
        yield 'wrong date for leap second' => ['2015-12-31T23:59:60Z', false];
        yield 'wrong minute for leap second' => ['2016-12-31T22:59:60Z', false];
        yield 'missing Z' => ['2024-01-01T08:30:59', false];
        yield 'offset disallowed by pattern' => ['2024-01-01T08:30:59+00:00', false];
        yield 'fraction disallowed by pattern' => ['2024-01-01T08:30:59.0Z', false];
        yield 'extra line ending' => ["2024-01-01T08:30:59Z\n", false];
    }

    /** Проверяет результат конкретной операции, включая диагноз на отрицательном входе. */
    private function assert_validity(bool $valid, callable $validate): void {
        try {
            $validate();
        } catch (moodle_exception $exception) {
            if ($valid) {
                throw $exception;
            }
            $this->assertSame('mod_smoothlingua', $exception->module);
            $this->assertSame('jsonschemainvalid', $exception->errorcode);
            return;
        }
        $this->assertTrue($valid, 'Валидатор принял документ, нарушающий схему.');
    }

    /** Проверяет исходную лексическую карту на штатном входе манифеста. */
    #[DataProvider('manifest_cases')]
    #[DataProvider('unique_cases')]
    #[DataProvider('manifest_scalars')]
    public function test_manifest(string $json, bool $valid): void {
        $profile = self::profile();
        $path = make_request_directory() . '/manifest.json';
        $this->assertSame(strlen($json), file_put_contents($path, $json));
        $decoded = json_document::decode_manifest($path, $profile);
        $validator = new schema_validator($profile);
        $this->assert_validity($valid, fn() => $validator->validate_manifest($decoded['document'], $decoded['numbers']));
    }

    /** @param array<string,mixed> $profile Ограничения индексирования и последующей проверки. */
    private function seal(string $json, array $profile): string {
        $this->resetAfterTest();
        $root = make_upload_directory('mod_smoothlingua/imports/' . random_int(1000000000, PHP_INT_MAX));
        $this->assertTrue(mkdir($root . '/lessons/1', 0700, true));
        $this->assertTrue(mkdir($root . '/checkpoint', 0700));
        $path = $root . '/lessons/1/lesson.json';
        $this->assertSame(strlen($json), file_put_contents($path, $json));
        $cursor = self::START;
        for ($piece = 1; $piece < 1000; $piece++) {
            $cursor = json_document::index($path, $profile, $cursor, $piece, hrtime(true) + $profile['maxfreshworkns']);
            if ($cursor['status'] === 'done') {
                $this->assertTrue($cursor['done']);
                $this->assertFileExists(dirname($path) . '/lesson-index.bin');
                return $path;
            }
            $this->assertSame('advanced', $cursor['status']);
        }
        $this->fail('Индекс малого урока не запечатан.');
    }

    /**
     * @param array<string,mixed> $profile Ограничения обхода
     * @param array<string,mixed> $cursor Подтверждённая точка
     */
    private function finish(string $path, array $profile, array $cursor, int $piece): void {
        $limit = $piece + 10000;
        while ($piece < $limit) {
            $document = new json_document($path, $profile);
            $validator = new schema_validator($profile);
            $next = $validator->validate($document, 'lesson', $cursor, $piece, hrtime(true) + $profile['maxfreshworkns']);
            if ($next['status'] === 'done') {
                $this->assertTrue($next['done']);
                return;
            }
            $this->assertSame('advanced', $next['status']);
            $this->assertFalse($next['done']);
            $this->assertGreaterThan($cursor['outputoffset'], $next['outputoffset']);
            $this->assertSame($piece, $next['snapshotpieceid']);
            $cursor = $next;
            $piece++;
        }
        $this->fail('Обход конечного малого документа не завершился.');
    }

    /** Проверяет Lesson.schema через reader, заново открытый после seal. */
    #[DataProvider('lesson_cases')]
    #[DataProvider('lesson_scalars')]
    public function test_lesson(string $json, bool $valid): void {
        $profile = self::profile();
        $path = $this->seal($json, $profile);
        $this->assert_validity($valid, fn() => $this->finish($path, $profile, self::START, 1000));
    }

    /** @return \Generator<string,array{string,bool}> Лексемы в манифесте и даты в каждом из двух его полей. */
    public static function manifest_scalars(): \Generator {
        $manifest = self::manifest(['title' => 'C', 'lessons' => [self::listing()], 'sections' => []]);
        foreach (self::date_cases() as $label => [$date, $valid]) {
            yield "build $label" => [self::json(array_replace($manifest, ['createdAt' => $date])), $valid];
            $candidate = $manifest;
            $candidate['course']['lessons'][0]['createdAt'] = $date;
            yield "entry $label" => [self::json($candidate), $valid];
        }
        $manifest['course']['lessons'][0]['lineCount'] = 'NUMBER';
        foreach (self::number_cases() as $label => [$lexeme, $valid]) {
            yield $label => [str_replace('"NUMBER"', $lexeme, self::json($manifest)), $valid];
        }
    }

    /** @return \Generator<string,array{string,bool}> Те же лексемы и даты через индекс урока. */
    public static function lesson_scalars(): \Generator {
        $doc = self::lesson(self::node());
        foreach (self::date_cases() as $label => [$date, $valid]) {
            $doc['document']['createdAt'] = $date;
            yield $label => [self::json($doc), $valid];
        }
        $doc['document']['createdAt'] = self::CREATED;
        $doc['document']['lineCount'] = 'NUMBER';
        foreach (self::number_cases() as $label => [$lexeme, $valid]) {
            yield $label => [str_replace('"NUMBER"', $lexeme, self::json($doc)), $valid];
        }
    }

    /** Проверяет отсрочку с ненулевой точки и продолжение из сериализованного состояния новым читателем. */
    public function test_resume_preserves_branch_results_and_late_errors(): void {
        $profile = self::profile();
        $profile['maxslicerecords'] = 16;
        $option = self::data('text', 'option', 'A');
        $options = self::data('collection', 'options', [$option, $option]);
        foreach ([true, false] as $valid) {
            $data = array_fill(0, 7, self::data('text', 'body', 'B'));
            array_unshift($data, $options);
            if (!$valid) {
                $data[] = $options;
            }
            $path = $this->seal(self::json(self::lesson(self::node('singleChoice', $data))), $profile);
            $validator = new schema_validator($profile);
            $document = new json_document($path, $profile);
            $next = $validator->validate($document, 'lesson', self::START, 1000, hrtime(true) + $profile['maxfreshworkns']);
            $this->assertSame('advanced', $next['status']);
            $this->assertGreaterThan(0, $next['outputoffset']);
            $this->assertSame(1000, $next['snapshotpieceid']);
            $this->assertFileExists(dirname($path, 3) . '/checkpoint/1000.json');
            $deferred = $validator->validate($document, 'lesson', $next, 1001, hrtime(true) - 1);
            $this->assertSame('deferred', $deferred['status']);
            foreach (array_keys(self::START) as $key) {
                $this->assertSame($next[$key], $deferred[$key], $key);
            }
            unset($validator, $document);
            $this->assert_validity($valid, fn() => $this->finish($path, $profile, $deferred, 1001));
        }
    }

    /** Минимальный шаг, превышающий полный бюджет, получает окончательный диагноз профиля. */
    public function test_impossible_fresh_budget(): void {
        $profile = self::profile();
        $profile['minadmittedns']['lessonvalidate'] = $profile['maxfreshworkns'] + 1;
        $path = $this->seal(self::json(self::lesson(self::node())), $profile);
        $document = new json_document($path, $profile);
        try {
            $deadline = hrtime(true) + $profile['maxfreshworkns'];
            (new schema_validator($profile))->validate($document, 'lesson', self::START, 1000, $deadline);
            $this->fail('Валидатор допустил шаг, превышающий полный бюджет.');
        } catch (moodle_exception $exception) {
            $this->assertSame('mod_smoothlingua', $exception->module);
            $this->assertSame('importprofilelimit', $exception->errorcode);
        }
    }
}
