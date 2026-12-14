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

use mod_smoothlingua\fixture_data;
use core\exception\moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../../fixture_data.php');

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
        $expected = [
            'flat with one unweighted lesson' => true,
            'unit with section only' => true,
            'mixed oneOf branches' => false,
            'flat anyOf empty' => false,
            'unit anyOf empty' => false,
            'empty section' => false,
            'blank title' => false,
            'next line is not ECMAScript whitespace' => true,
            'BOM in id' => false,
            'control in id' => false,
            'empty id' => false,
            'zero filename' => false,
            'four digit filename' => true,
            'trailing newline' => false,
            'zero weight' => false,
            'numeric weight' => false,
            'padded weight' => true,
            'subtitle type' => false,
            'version minimum' => false,
            'line count minimum' => false,
            'extra property' => false,
            'required nullable property missing' => false,
            'wrong manifest version' => false,
            'second lesson requires both weights' => false,
            'second lesson weighted' => true,
            'section spacing 207265706561746564' => false,
            'section spacing 74776f2020737061636573' => false,
            'section spacing 7461696c20' => false,
            'section spacing 410942' => false,
            'section spacing 410a42' => false,
        ];
        $index = 0;
        foreach ($expected as $name => $valid) {
            yield $name => [fixture_data::bytes(sprintf('phpunit/import/manifest-cases/%02d.input', ++$index)), $valid];
        }
    }

    /** @return \Generator<string,array{string,bool}> Порядок свойств, числа и массивы при uniqueItems. */
    public static function unique_cases(): \Generator {
        $expected = [
            'flat equal numbers' => false,
            'flat adjacent large integers' => true,
            'unit equal numbers' => false,
            'unit adjacent large integers' => true,
            'different order within nested arrays' => true,
            'equal decoded strings and reordered keys' => false,
        ];
        $index = 0;
        foreach ($expected as $name => $valid) {
            yield $name => [fixture_data::bytes(sprintf('phpunit/import/unique-cases/%02d.input', ++$index)), $valid];
        }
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
        $expected = [
            'ordinary node step' => true,
            'ordinary node variants' => true,
            'ordinary node variant' => true,
            'ordinary node heading' => true,
            'ordinary node instruction' => true,
            'ordinary node note' => true,
            'ordinary node alt' => true,
            'ordinary node script' => true,
            'ordinary node hint' => true,
            'ordinary node answerKey' => true,
            'ordinary node example' => true,
            'ordinary node wordList' => true,
            'ordinary node table' => true,
            'multifill checkable false' => true,
            'task stepped true' => true,
            'known node type' => true,
            'unknown node enum' => false,
            'task speaking false' => true,
            'task checkable false schema' => false,
            'unknown flag' => false,
            'nonboolean flag' => false,
            'question checkable' => true,
            'question stepped' => false,
            'ordinary maxProperties' => false,
            'top level role required alongside ref' => false,
            'top level singular forbidden alongside ref' => false,
            'nested role optional' => true,
            'nested instruction forbidden alongside ref' => false,
            'child option outside options' => false,
            'zero options required' => false,
            'two options forbidden' => false,
            'zero instructions permitted' => true,
            'one instruction permitted' => true,
            'two instructions forbidden' => false,
            'options short collection' => false,
            'options require option child' => false,
            'instruction not contains' => false,
            'options not contains' => false,
            'positions not contains' => false,
            'ordering positions optional' => true,
            'ordering one positions' => true,
            'ordering repeated positions' => false,
            'ordering short items' => false,
            'ordering requires items' => false,
            'ordering repeated items' => false,
            'matching one item' => true,
            'matching empty items' => false,
            'schema accepts embedded file' => true,
            'embedded file requires string' => false,
            'embedded file requires mimeType' => false,
            'media does not apply array keyword to object' => true,
            'data role enum' => false,
            'data type enum' => false,
            'data oneOf wrong value' => false,
            'invalid answer type' => false,
            'invalid nested node' => false,
            'open object and arbitrary property order' => true,
            'page missing required nullable title' => false,
        ];
        $index = 0;
        foreach ($expected as $name => $valid) {
            yield $name => [fixture_data::bytes(sprintf('phpunit/import/lesson-cases/%02d.input', ++$index)), $valid];
        }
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

    /** Дедлайн проверки манифеста не переносится на следующий вызов того же валидатора. */
    public function test_manifest_deadline(): void {
        $profile = self::profile();
        $validator = new schema_validator($profile);
        $manifest = self::manifest(['title' => 'Курс', 'lessons' => [self::listing()], 'sections' => []]);
        $path = make_request_directory() . '/manifest.json';
        $this->assertNotFalse(file_put_contents($path, self::json($manifest)));
        $decoded = json_document::decode_manifest($path, $profile);
        try {
            $validator->validate_manifest($decoded['document'], $decoded['numbers'], hrtime(true) - 1);
            $this->fail('Проверка начата с просроченным дедлайном.');
        } catch (moodle_exception $exception) {
            $this->assertSame('importprofilelimit', $exception->errorcode);
            $this->assertSame('buildplan', $exception->a->operation);
            $this->assertSame('budget', $exception->a->reason);
        }
        $validator->validate_manifest($decoded['document'], $decoded['numbers']);
    }

    /** Ошибка выбранной формы указывает на известное поле, а смешанная форма на сам oneOf. */
    #[DataProvider('manifest_choice_diagnostics')]
    public function test_manifest_choice_diagnostic(array $course, string $reason, string $pointer): void {
        $profile = self::profile();
        $path = make_request_directory() . '/manifest.json';
        $this->assertNotFalse(file_put_contents($path, self::json(self::manifest($course))));
        $decoded = json_document::decode_manifest($path, $profile);
        try {
            (new schema_validator($profile))->validate_manifest($decoded['document'], $decoded['numbers']);
            $this->fail('Некорректная форма манифеста принята.');
        } catch (moodle_exception $exception) {
            $this->assertSame('jsonschemainvalid', $exception->errorcode);
            $this->assertSame('buildplan', $exception->a->operation);
            $this->assertSame($reason, $exception->a->reason);
            $this->assertSame($pointer, $exception->a->pointer);
            $this->assertStringNotContainsString('secret-value', json_encode($exception->a, JSON_THROW_ON_ERROR));
        }
    }

    /** @return iterable<string,array{array,string,string}> Ошибки обеих форм и смешанного курса. */
    public static function manifest_choice_diagnostics(): iterable {
        $valid = ['title' => 'Курс', 'lessons' => [self::listing()], 'sections' => []];
        $invalid = $valid;
        $invalid['lessons'][0]['version'] = 'secret-value';
        yield 'урок плоского курса' => [$invalid, 'type', '/course/lessons/0/version'];
        $unit = ['title' => 'Курс', 'unit' => $invalid];
        yield 'урок юнита' => [$unit, 'type', '/course/unit/lessons/0/version'];
        yield 'смешанный курс' => [$unit + $valid, 'oneOf', '/course'];
        $invalid = $valid;
        $invalid['lessons'][0]['secret-key'] = 'secret-value';
        yield 'неизвестное поле урока' => [$invalid, 'false', '/course/lessons/0'];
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
     * @return array Подтверждённая точка конца проверки
     */
    private function finish(string $path, array $profile, array $cursor, int $piece): array {
        $limit = $piece + 10000;
        while ($piece < $limit) {
            $document = new json_document($path, $profile);
            $validator = new schema_validator($profile);
            $next = $validator->validate($document, 'lesson', $cursor, $piece, hrtime(true) + $profile['maxfreshworkns']);
            if ($next['status'] === 'done') {
                $this->assertTrue($next['done']);
                return $next;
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

    /** Увеличение квоты переходов уменьшает число снимков, сохраняя конечную позицию урока. */
    public function test_schema_step_budget_is_independent_of_record_budget(): void {
        $profile = ['maxslicerecords' => 256] + self::profile();
        $lesson = self::lesson(self::node('text', [self::data('text', 'body', 'A')]));
        $lesson['document']['pages'][0]['nodes'] = array_fill(0, 10, $lesson['document']['pages'][0]['nodes'][0]);
        $path = $this->seal(self::json($lesson), $profile);
        $small = $this->finish($path, $profile, self::START, 1_000);
        $workingprofile = ['maxschemasteps' => deadline::profile()['maxschemasteps']] + $profile;
        $working = $this->finish($path, $workingprofile, self::START, 10_000);

        $this->assertGreaterThan(1_000, $small['snapshotpieceid']);
        $this->assertSame(10_000, $working['snapshotpieceid']);
        $this->assertSame($small['inputoffset'], $working['inputoffset']);
        $this->assertSame($small['outputoffset'], $working['outputoffset']);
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
