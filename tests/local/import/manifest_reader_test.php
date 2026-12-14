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

/**
 * Проверки перехода от исходного манифеста к плану импорта.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\import;

use mod_smoothlingua\fixture_data;
use core\exception\moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../../fixture_data.php');

/**
 * Проверяет контракты манифеста, каталога ZIP и выдачи порций плана.
 */
#[CoversClass(manifest_reader::class)]
final class manifest_reader_test extends \basic_testcase {
    /** @var string Время формирования уроков в примерах контракта. */
    private const string CREATED = '2026-11-04T09:00:00Z';

    /** @var manifest_reader Читатель с порциями по одной строке. */
    private manifest_reader $reader;

    /** @var string Отдельный каталог задачи для каждого теста. */
    private string $directory;

    protected function setUp(): void {
        parent::setUp();
        $this->directory = make_request_directory() . '/manifest workspace';
        $this->assertTrue(mkdir($this->directory));
        $profile = [
            'maxentries' => 100,
            'maxcentralbytes' => 65536,
            'maxmanifestbytes' => 65536,
            'maxplanbytes' => 65536,
            'maxdepth' => 64,
            'maxkeybytes' => 128,
            'maxobjectmembers' => 64,
            'maxscalarbytes' => 2048,
            'maxnumberbytes' => 128,
            'maxtokens' => 10000,
            'maxworkbytes' => 1048576,
            'maxsliceinputbytes' => 65536,
            'maxslicerecords' => 1,
            'maxslicerecordbytes' => 8192,
            'maxfreshworkns' => 4000000000,
            'minadmittedns' => ['manifest' => 1000, 'buildplan' => 1000],
        ];
        $this->reader = new manifest_reader(new schema_validator($profile), $profile);
    }

    /** Возвращает запись урока в исходном формате. */
    private static function lesson(
        string $id,
        string $filename,
        ?string $order = null,
        string $title = 'Урок',
        int $lines = 0,
    ): array {
        return [
            'id' => $id,
            'fileName' => $filename,
            'order' => $order,
            'title' => $title,
            'subtitle' => null,
            'lineCount' => $lines,
            'createdAt' => self::CREATED,
            'version' => 1,
        ];
    }

    /**
     * Создаёт файлы, которые выдаёт предыдущая фаза при чтении обычных записей ZIP.
     *
     * @param array $course исходная ветвь course
     * @param list<string> $entries физический порядок имён уроков в каталоге
     */
    private function write_inputs(array $course, array $entries): void {
        $manifest = json_encode([
            'formatVersion' => '1.0',
            'createdAt' => self::CREATED,
            'course' => $course,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->write_manifest_and_catalog($manifest, $entries);
    }

    /**
     * Записывает манифест и рассчитывает размер и CRC записи ZIP по его исходным байтам.
     *
     * @param list<string> $entries физический порядок имён уроков в каталоге
     */
    private function write_manifest_and_catalog(string $manifest, array $entries): void {
        file_put_contents($this->directory . '/manifest.json', $manifest);
        $entries[] = 'manifest.json';
        $catalog = '';
        foreach ($entries as $index => $name) {
            $bytes = $name === 'manifest.json' ? $manifest : '{}';
            $catalog .= json_encode([
                'index' => $index,
                'name' => $name,
                'size' => strlen($bytes),
                'comp_size' => strlen($bytes),
                'crc' => crc32($bytes),
                'comp_method' => \ZipArchive::CM_STORE,
            ], JSON_THROW_ON_ERROR) . "\n";
        }
        file_put_contents($this->directory . '/zip-index.ndjson', $catalog);
    }

    /** Вставляет исходные числовые лексемы в JSON без преобразования через PHP float. */
    private function write_numeric_manifest(string $version, string $linecount): void {
        $created = self::CREATED;
        $manifest = <<<JSON
            {"formatVersion":"1.0","createdAt":"$created","course":{"title":"Курс","sections":[],"lessons":[{
                "id":"A","fileName":"l001.json","order":null,"title":"Урок","subtitle":null,
                "lineCount":$linecount,"createdAt":"$created","version":$version
            }]}}
            JSON;
        $this->write_manifest_and_catalog($manifest, ['l001.json']);
    }

    /** Строит план из неизменяемых путей одной задачи. */
    private function build(int $deadline = PHP_INT_MAX): bool {
        $manifest = $this->directory . '/manifest.json';
        if (DIRECTORY_SEPARATOR === '\\') {
            $manifest = str_replace('/', '\\', $manifest);
        }
        return $this->reader->build_plan($manifest, $this->directory . '/zip-index.ndjson', $deadline);
    }

    /**
     * Проверяет каждый выданный байтовый офсет по физической границе строки.
     *
     * @return list<array> записи плана по порядку выдачи
     */
    private function read_records(): array {
        $path = $this->directory . '/manifest-plan.ndjson';
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = str_replace('/', '\\', $path);
        }
        $lines = file($path);
        $this->assertIsArray($lines);
        $offset = 0;
        $records = [];
        foreach ($lines as $line) {
            $chunk = $this->reader->read_plan($path, $offset, PHP_INT_MAX);
            $offset += strlen($line);
            $this->assertSame($offset, $chunk['offset']);
            $this->assertSame([json_decode($line, true, flags: JSON_THROW_ON_ERROR)], $chunk['records']);
            $this->assertContains($chunk['status'], ['advanced', 'done']);
            $this->assertSame($chunk['status'] === 'done', $chunk['done']);
            if ($offset < filesize($path)) {
                $this->assertSame('advanced', $chunk['status']);
            }
            $records[] = $chunk['records'][0];
        }
        $end = $this->reader->read_plan($path, $offset, PHP_INT_MAX);
        $this->assertTrue($end['done']);
        $this->assertSame('done', $end['status']);
        $this->assertSame($offset, $end['offset']);
        $this->assertSame([], $end['records']);
        return $records;
    }

    /** Плоский контрактный пример сохраняет все метаданные и явные null. */
    public function test_flat_example_and_resume(): void {
        $lesson = self::lesson('DEMO-INTRO', 'l001.json', null, 'Введение', 25);
        $this->write_inputs(['title' => 'Пример курса', 'lessons' => [$lesson], 'sections' => []], ['l001.json']);
        $plan = $this->directory . '/manifest-plan.ndjson';
        $this->assertFalse($this->build(hrtime(true) - 1));
        $this->assertFileDoesNotExist($plan);
        $this->assertTrue($this->build());
        $original = file_get_contents($plan);
        $this->assertTrue($this->build());
        $this->assertSame($original, file_get_contents($plan));

        $first = $this->reader->read_plan($plan, 0, PHP_INT_MAX);
        $this->assertSame('advanced', $first['status']);
        $paused = $this->reader->read_plan($plan, $first['offset'], hrtime(true) - 1);
        $this->assertSame('deferred', $paused['status']);
        $this->assertFalse($paused['done']);
        $this->assertSame([], $paused['records']);
        $this->assertSame($first['offset'], $paused['offset']);

        [$course, $scope, $record] = $records = $this->read_records();
        $this->assertCount(3, $records);
        $this->assertEquals(['kind' => 'course', 'coursetitle' => 'Пример курса'], $course);
        $this->assertEquals([
            'kind' => 'scope', 'scopekind' => 'root', 'title' => null, 'sortindex' => 0, 'parentsortindex' => null,
        ], $scope);
        $expected = [
            'kind' => 'lesson', 'scopesortindex' => 0, 'sortindex' => 0, 'sourceid' => 'DEMO-INTRO',
            'sourcekey' => hash('sha256', 'demo-intro'), 'entryname' => 'l001.json', 'version' => 1,
            'ordertext' => null, 'title' => 'Введение', 'subtitle' => null, 'linecount' => 25,
            'sourcecreatedat' => self::CREATED,
        ];
        ksort($record);
        ksort($expected);
        $this->assertSame($expected, $record);
    }

    /** Родительские каталоги манифеста и каталога ZIP сохраняют различие регистра в Linux. */
    public function test_reject_catalog_from_case_distinct_directory(): void {
        $alternate = dirname($this->directory) . '/Manifest workspace';
        if (is_dir($alternate)) {
            $this->markTestSkipped('Файловая система не различает регистр имён каталогов.');
        }
        $lesson = self::lesson('DEMO-INTRO', 'l001.json');
        $this->write_inputs(['title' => 'Курс', 'lessons' => [$lesson], 'sections' => []], ['l001.json']);
        $this->assertTrue(mkdir($alternate));
        $catalog = $alternate . '/zip-index.ndjson';
        $this->assertTrue(copy($this->directory . '/zip-index.ndjson', $catalog));

        try {
            $this->reader->build_plan($this->directory . '/manifest.json', $catalog, PHP_INT_MAX);
            $this->fail('Каталог ZIP другого рабочего каталога принят.');
        } catch (moodle_exception $exception) {
            $this->assertSame('importworkspacemissing', $exception->errorcode);
            $this->assertFileDoesNotExist($this->directory . '/manifest-plan.ndjson');
        }
    }

    /** Математические целые попадают в запись плана с точным значением и типом. */
    #[DataProvider('representable_metadata')]
    public function test_exact_numeric_metadata(string $version, string $lines, int $expectedversion, int $expectedlines): void {
        $this->write_numeric_manifest($version, $lines);
        $this->assertTrue($this->build());
        [, , $lesson] = $this->read_records();
        $this->assertSame($expectedversion, $lesson['version']);
        $this->assertSame($expectedlines, $lesson['linecount']);
    }

    /** @return array<string,array{string,string,int,int}> Исходные лексемы и точные значения записи плана. */
    public static function representable_metadata(): array {
        return [
            'десятичная и экспоненциальная единица' => ['1.0', '1e0', 1, 1],
            'разные целые за границей точности float' => [
                '90071992547409930e-1', '9.007199254740995e15', 9007199254740993, 9007199254740995,
            ],
        ];
    }

    /** Первое непредставимое целое в любом из полей завершает построение до публикации плана. */
    #[DataProvider('overflowing_metadata')]
    public function test_metadata_outside_integer_range(string $version, string $lines): void {
        $this->write_numeric_manifest($version, $lines);
        try {
            $this->build();
            $this->fail('План с непредставимым целым значением принят');
        } catch (moodle_exception $exception) {
            $this->assertSame('importprofilelimit', $exception->errorcode);
            $this->assertFileDoesNotExist($this->directory . '/manifest-plan.ndjson');
        }
    }

    /** @return array<string,array{string,string}> Каждая запись превышает диапазон ровно в одном поле. */
    public static function overflowing_metadata(): array {
        return [
            'version' => ['9223372036854775808', '1'],
            'lineCount' => ['1', '9.223372036854775808e18'],
        ];
    }

    /** В примере с юнитом порядок 11 уроков определяется тремя массивами sections. */
    public function test_unit_example(): void {
        $fixture = fixture_data::cases('phpunit/import/manifest-unit.json', ['course', 'unit', 'sections']);
        $sections = $fixture['sections'];
        $unit = ['title' => $fixture['unit'], 'lessons' => [], 'sections' => []];
        $entries = [];
        $expectedids = [];
        foreach ($sections as $sectiontitle => $rows) {
            $lessons = [];
            foreach ($rows as $position => [$id, $title, $lines]) {
                $filename = sprintf('l%03d.json', count($entries) + 1);
                $entries[] = $filename;
                $expectedids[] = $id;
                $lessons[] = self::lesson($id, $filename, (string)(10 * ($position + 1)), $title, $lines);
            }
            $unit['sections'][] = ['title' => $sectiontitle, 'lessons' => $lessons];
        }
        $this->write_inputs(['title' => $fixture['course'], 'unit' => $unit], array_reverse($entries));
        $this->assertTrue($this->build());
        $records = $this->read_records();
        $this->assertCount(16, $records);
        $this->assertSame('Empower A1', $records[0]['coursetitle']);
        $this->assertSame(['Unit 1', ...array_keys($sections)], array_column(
            array_filter($records, static fn(array $record): bool => $record['kind'] === 'scope'),
            'title',
        ));
        $this->assertSame($expectedids, array_column($records, 'sourceid'));
        $this->assertSame($entries, array_column($records, 'entryname'));
    }

    /** Разные одноимённые секции принимаются в обеих ветвях схемы. */
    #[DataProvider('course_forms')]
    public function test_scope_identity_and_precise_order(bool $inunit): void {
        $left = str_repeat('9', 92) . '8';
        $right = str_repeat('9', 92) . '9';
        $first = self::lesson('Straße', 'l1000.json', '000' . $left);
        $first['version'] = 7;
        $first['subtitle'] = '';
        $second = self::lesson('Ä', 'l999.json', $right);
        $third = self::lesson("A\u{0308}", 'l041.json', '0005');
        $branch = ['title' => 'Книга', 'lessons' => [], 'sections' => [
            ['title' => 'Тема', 'lessons' => [$first, $second]],
            ['title' => 'Тема', 'lessons' => [$third]],
        ]];
        $course = $inunit ? ['title' => 'Курс', 'unit' => $branch] : $branch;
        $this->write_inputs($course, ['l999.json', 'l041.json', 'l1000.json']);
        $this->assertTrue($this->build());
        $records = $this->read_records();
        $this->assertSame(['course', 'scope', 'scope', 'lesson', 'lesson', 'scope', 'lesson'], array_column($records, 'kind'));
        $this->assertSame([$inunit ? 'unit' : 'root', 'section', 'section'], array_column($records, 'scopekind'));
        $this->assertSame([null, 0, 0], array_column($records, 'parentsortindex'));
        $this->assertSame([0, 1, 0, 1, 2, 0], array_column($records, 'sortindex'));
        $this->assertSame([1, 1, 2], array_column($records, 'scopesortindex'));
        $this->assertSame(['Тема', 'Тема'], [$records[2]['title'], $records[5]['title']]);
        $this->assertSame(['000' . $left, $right, '0005'], array_column($records, 'ordertext'));
        $this->assertSame(['Straße', 'Ä', "A\u{0308}"], array_column($records, 'sourceid'));
        $this->assertSame([
            hash('sha256', 'strasse'), hash('sha256', 'ä'), hash('sha256', "a\u{0308}"),
        ], array_column($records, 'sourcekey'));
        $this->assertSame(7, $records[3]['version']);
        $this->assertSame('', $records[3]['subtitle']);
        $this->assertSame(0, $records[3]['linecount']);
    }

    /** @return array<string,array{bool}> Обе допустимые формы курса. */
    public static function course_forms(): array {
        return ['плоская' => [false], 'юнит' => [true]];
    }

    /** Рабочий профиль вмещает полный каталог с отдельной секцией на каждый урок. */
    #[DataProvider('course_forms')]
    public function test_maximum_entries_in_separate_sections(bool $inunit): void {
        $profile = deadline::profile();
        $this->reader = new manifest_reader(new schema_validator($profile), $profile);
        $sections = [];
        $entries = [];
        for ($index = 1; $index < $profile['maxentries']; $index++) {
            $filename = sprintf('l%03d.json', $index);
            $entries[] = $filename;
            $sections[] = ['title' => 'Тема ' . $index, 'lessons' => [self::lesson('L' . $index, $filename, lines: $index)]];
        }
        $branch = ['title' => 'Книга', 'lessons' => [], 'sections' => $sections];
        $this->write_inputs($inunit ? ['title' => 'Курс', 'unit' => $branch] : $branch, $entries);
        $this->assertTrue($this->build());

        $plan = $this->directory . '/manifest-plan.ndjson';
        $offset = 0;
        $lessons = [];
        do {
            $chunk = $this->reader->read_plan($plan, $offset, PHP_INT_MAX);
            $this->assertGreaterThan($offset, $chunk['offset']);
            $offset = $chunk['offset'];
            $batchlessons = array_filter($chunk['records'], static fn(array $record): bool => $record['kind'] === 'lesson');
            array_push($lessons, ...$batchlessons);
        } while (!$chunk['done']);
        $this->assertSame(filesize($plan), $offset);
        $this->assertSame($entries, array_column($lessons, 'entryname'));
        $this->assertSame(range(1, count($entries)), array_column($lessons, 'linecount'));
        $this->assertSame(array_fill(0, count($entries), 1), array_column($lessons, 'version'));
    }

    /** Нарушение лимита указателей не оставляет ни чернового, ни запечатанного плана. */
    public function test_manifest_pointer_limit_rejects_build_plan(): void {
        $profile = ['maxmanifestpointerbytes' => 6] + deadline::profile();
        $this->reader = new manifest_reader(new schema_validator($profile), $profile);
        $this->write_inputs(['title' => 'Курс', 'lessons' => [self::lesson('A', 'l001.json')], 'sections' => []], ['l001.json']);
        try {
            $this->build();
            $this->fail('План запечатан после превышения лимита манифеста.');
        } catch (moodle_exception $exception) {
            $this->assertSame('importprofilelimit', $exception->errorcode);
            $this->assertSame('buildplan', $exception->a->operation);
            $this->assertSame('maxmanifestpointerbytes', $exception->a->reason);
            $this->assertFileDoesNotExist($this->directory . '/manifest-plan.ndjson');
            $this->assertFileDoesNotExist($this->directory . '/manifest-plan.ndjson.part');
        }
    }

    /** Отношение весов для слияния в Moodle сохраняет точность и место null. */
    public function test_compare_orders(): void {
        $prefix = str_repeat('9', 120);
        $this->assertLessThan(0, manifest_reader::compare_orders($prefix . '1', '000' . $prefix . '2'));
        $this->assertGreaterThan(0, manifest_reader::compare_orders('1' . str_repeat('0', 121), $prefix . '9'));
        $this->assertSame(0, manifest_reader::compare_orders('000' . $prefix, $prefix));
        $this->assertGreaterThan(0, manifest_reader::compare_orders(null, '1'));
        $this->assertLessThan(0, manifest_reader::compare_orders('1', null));
        $this->assertSame(0, manifest_reader::compare_orders(null, null));
    }

    /** Нарушение контракта даёт конечную диагностику без запечатанного плана. */
    #[DataProvider('invalid_inputs')]
    public function test_invalid_manifest(string $fixture, string $code): void {
        [$course, $entries] = fixture_data::cases('phpunit/import/manifest-invalid.json', [$fixture])[$fixture];
        $this->write_inputs($course, $entries);
        try {
            $this->build();
            $this->fail('Некорректный манифест принят');
        } catch (moodle_exception $exception) {
            $this->assertSame($code, $exception->errorcode);
            $this->assertFileDoesNotExist($this->directory . '/manifest-plan.ndjson');
        }
    }

    /** @return iterable<string,array{string,string}> Сценарии с изолированным дефектом и ожидаемым диагнозом. */
    public static function invalid_inputs(): iterable {
        $expected = [
            'урок отсутствует в ZIP' => 'zipentrymissing',
            'лишний урок в ZIP' => 'zipentryunexpected',
            'схема веса "0"' => 'jsonschemainvalid',
            'схема веса "000"' => 'jsonschemainvalid',
            'схема веса 1' => 'jsonschemainvalid',
            'схема веса null' => 'jsonschemainvalid',
            'невозрастающий вес 00001' => 'manifestorder',
            'невозрастающий вес 3' => 'manifestorder',
            'повтор имени файла' => 'zipentryduplicate',
            'совпадение ID в разных местах' => 'duplicateid',
            'одинаковые секции плоского курса' => 'jsonschemainvalid',
            'одинаковые секции юнита' => 'jsonschemainvalid',
            'смесь двух форм' => 'jsonschemainvalid',
            'отсутствующий обязательный подзаголовок' => 'jsonschemainvalid',
        ];
        foreach ($expected as $name => $error) {
            yield $name => [$name, $error];
        }
    }
}
