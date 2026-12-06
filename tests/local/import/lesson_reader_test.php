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
 * Проверки передачи метаданных, дерева и файлов между порциями подготовки.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(lesson_reader::class)]
final class lesson_reader_test extends \basic_testcase {
    /** @var array Поля, которые оркестратор восстанавливает между вызовами. */
    private const array START = [
        'inputoffset' => 0, 'outputoffset' => 0, 'cursorstate' => null, 'snapshotpieceid' => null, 'done' => false,
    ];

    /** @var array Поля метаданных в записи плана. */
    private const array PLAN = [
        'kind' => 'lesson', 'scopesortindex' => 0, 'sortindex' => 0, 'sourceid' => 'La', 'entryname' => 'l001.json',
        'version' => 7, 'ordertext' => null, 'title' => '小題', 'subtitle' => null, 'linecount' => 23,
        'sourcecreatedat' => '2024-02-29T04:05:06Z',
    ];

    /** @var array Профиль малых синтетических уроков. */
    private const array PROFILE = [
        'maxdepth' => 64, 'maxkeybytes' => 128, 'maxobjectmembers' => 64, 'maxnumberbytes' => 128,
        'maxentrybytes' => 65536, 'maxscalarbytes' => 4096, 'maxmanifestbytes' => 65536, 'maxtokens' => 8192,
        'maxworkbytes' => 16777216, 'maxassetbytes' => 8192, 'maxtotalassetbytes' => 16384, 'maxassets' => 4,
        'maxsliceinputbytes' => 65536, 'maxslicerecords' => 512, 'maxslicerecordbytes' => 65536,
        'maxfreshworkns' => 4000000000,
        'minadmittedns' => ['lessonindex' => 1000000, 'lessonvalidate' => 1000000,
            'lessonemit' => 1000000, 'decodeasset' => 1000000],
    ];

    /** @return array<string,mixed> Свойства урока в порядке, отличном от порядка обхода. */
    private static function document(array $pages = []): array {
        return ['document' => ['pages' => $pages, 'lineCount' => 23, 'createdAt' => '2024-02-29T04:05:06Z',
            'title' => '小題', 'version' => 7, 'id' => 'La'], 'formatVersion' => '1.0'];
    }

    /** @return string Путь к JSON с запечатанным штатным индексом. */
    private function seal(array $document): string {
        $root = make_request_directory() . '/1';
        mkdir($root . '/lessons/0', 0700, true);
        mkdir($root . '/assets', 0700);
        mkdir($root . '/checkpoint', 0700);
        $path = $root . '/lessons/0/lesson.json';
        $json = json_encode($document, JSON_THROW_ON_ERROR);
        $this->assertSame(strlen($json), file_put_contents($path, $json));
        $cursor = self::START;
        for ($piece = 1; $piece < 1000; $piece++) {
            $cursor = json_document::index($path, self::PROFILE, $cursor, $piece, self::deadline());
            if ($cursor['status'] === 'done') {
                return $path;
            }
            $this->assertSame('advanced', $cursor['status']);
        }
        $this->fail('Индекс малого урока не запечатан.');
    }

    /** @return int Абсолютный срок следующей порции. */
    private static function deadline(): int {
        return hrtime(true) + self::PROFILE['maxfreshworkns'];
    }

    /** @return lesson_reader Новый экземпляр без состояния предыдущей порции. */
    private static function reader(array $limits = []): lesson_reader {
        $profile = array_replace(self::PROFILE, $limits);
        return new lesson_reader(new schema_validator($profile), $profile);
    }

    /** Сверяет все порции документа с выбранной записью плана. */
    private function validate_lesson(string $path, array $metadata): void {
        $plan = $metadata + self::PLAN + ['sourcekey' => hash('sha256', 'la')];
        $cursor = self::START;
        for ($piece = 1001; $piece < 2000; $piece++) {
            $result = self::reader()->validate($path, $plan, $cursor, $piece, self::deadline());
            if ($result['status'] === 'done') {
                $this->assertTrue($result['done']);
                return;
            }
            $this->assertSame('advanced', $result['status']);
            $cursor = array_intersect_key($result, self::START);
        }
        $this->fail('Проверка малого урока не завершилась.');
    }

    /** @return \Generator<string,array{array<string,mixed>}> Каждое отличие само по себе нарушает сверку. */
    public static function mismatches(): \Generator {
        foreach (['sourceid' => 'la', 'version' => 8, 'title' => '小題 ', 'subtitle' => '',
                'linecount' => 22, 'sourcecreatedat' => '2024-02-29T04:05:07Z'] as $field => $value) {
            yield $field => [[$field => $value]];
        }
    }

    /** Проверяет точное совпадение исходных метаданных после схемной проверки. */
    #[DataProvider('mismatches')]
    public function test_metadata_mismatch(array $changed): void {
        $path = $this->seal(self::document());
        try {
            $this->validate_lesson($path, $changed);
            $this->fail('Расхождение метаданных принято.');
        } catch (moodle_exception $exception) {
            $this->assertSame('metadatamismatch', $exception->errorcode);
        }
    }

    /** Совпадающие метаданные не отменяют обязательное свойство вложенной страницы. */
    public function test_invalid_page_rejected_during_validation(): void {
        $path = $this->seal(self::document([['id' => 'p', 'nodes' => []]]));
        try {
            $this->validate_lesson($path, []);
            $this->fail('Принята страница без обязательного title.');
        } catch (moodle_exception $exception) {
            $this->assertSame('jsonschemainvalid', $exception->errorcode);
        }
    }

    /** @return \Generator<string,array{int}> Квоты, в которые не помещается первая страница с началом обхода. */
    public static function insufficient_initial_emit_limits(): \Generator {
        yield 'регрессия на 25 байтах' => [25];
        // "document" и "pages" занимают 17 байт, а "id", "title", "nodes" и "p" ещё 21 байт.
        yield 'на байт меньше шести строковых лексем' => [37];
    }

    /** Первый вызов учитывает поиск массива страниц и чтение события в одной порции. */
    #[DataProvider('insufficient_initial_emit_limits')]
    public function test_initial_emit_rejects_insufficient_input_limit(int $limit): void {
        $path = $this->seal(self::document([['id' => 'p', 'title' => null, 'nodes' => []]]));
        $this->validate_lesson($path, []);
        $reader = self::reader(['maxsliceinputbytes' => $limit]);
        try {
            $result = $reader->read_records($path, self::START, 2001, self::deadline());
            $this->fail("При квоте {$limit} получен статус {$result['status']} вместо ошибки профиля.");
        } catch (moodle_exception $exception) {
            $this->assertSame('importprofilelimit', $exception->errorcode);
            $this->assertSame('lessonemit', $exception->a->operation);
            $this->assertSame('maxsliceinputbytes', $exception->a->reason);
        }
    }

    /** Первая страница помещается в 48 байт, для двух требуется не менее 17 + 21 + 21 байта. */
    public function test_initial_emit_input_limit_splits_pages(): void {
        $path = $this->seal(self::document([
            ['id' => 'p', 'title' => null, 'nodes' => []],
            ['id' => 'q', 'title' => null, 'nodes' => []],
        ]));
        $this->validate_lesson($path, []);
        $limits = ['maxsliceinputbytes' => 48];
        $first = self::reader($limits)->read_records($path, self::START, 2001, self::deadline());
        $this->assertSame('advanced', $first['status']);
        $this->assertSame(1, $first['outputoffset']);
        $this->assertSame(['p'], array_column($first['records'], 'sourceid'));

        $cursor = array_intersect_key($first, self::START);
        $second = self::reader($limits)->read_records($path, $cursor, 2002, self::deadline());
        $this->assertSame('done', $second['status']);
        $this->assertSame(2, $second['outputoffset']);
        $this->assertSame(['q'], array_column($second['records'], 'sourceid'));
    }

    /** Родительские координаты, точные тексты, отсутствующие поля и порядок остаются теми же после перезапуска. */
    public function test_emit_preorder_and_resume_after_asset(): void {
        $leaf = ['hint' => " \n", 'answers' => ['', ' X ', ' X '], 'value' => '', 'type' => 'text'];
        $collection = ['hint' => '', 'answers' => [], 'value' => [$leaf], 'type' => 'collection', 'role' => 'body'];
        $asset = ['content' => '/w==', 'mimeType' => 'text/vtt', 'fileName' => 'S.vtt'];
        $media = ['role' => 'subtitles', 'value' => $asset, 'hint' => '', 'answers' => [], 'type' => 'media'];
        $child = ['nodes' => [], 'data' => [$collection, $media], 'flags' => ['checkable' => false],
            'type' => 'question', 'id' => 'n'];
        $parent = ['nodes' => [$child], 'flags' => ['speaking' => true], 'id' => 'N', 'type' => 'task', 'data' => []];
        $path = $this->seal(self::document([['nodes' => [$parent], 'title' => '', 'id' => '頁'],
            ['id' => '', 'nodes' => [], 'title' => null]]));
        $this->validate_lesson($path, []);
        $records = [];
        $cursor = self::START;
        $assetcount = 0;
        for ($piece = 2001; $piece < 2100; $piece++) {
            $result = self::reader(['maxslicerecords' => 2])->read_records($path, $cursor, $piece, self::deadline());
            $this->assertLessThanOrEqual(2, count($result['records']));
            array_push($records, ...$result['records']);
            $this->assertSame(count($records), $result['outputoffset']);
            if ($result['asset'] !== null) {
                $assetcount++;
                $this->assertSame('asset', end($records)['kind']);
                $this->assertSame('advanced', $result['status']);
                $this->assertEquals(['pagesortindex' => 0, 'nodesortindex' => 1, 'datasortindex' => 2], $result['position']);
                ['start' => $start, 'end' => $end] = $result['asset'];
                $this->assertSame(json_encode('/w=='), file_get_contents($path, false, null, $start, $end - $start));
            }
            if ($result['done']) {
                $this->assertSame('done', $result['status']);
                $this->assertNull($result['position']);
                break;
            }
            $this->assertSame('advanced', $result['status']);
            $cursor = array_intersect_key($result, self::START);
        }
        $this->assertTrue($result['done']);
        $this->assertSame(1, $assetcount);
        $global = ['pagesortindex' => 0];
        $node = ['kind' => 'node', 'stepped' => null] + $global;
        $data = ['kind' => 'data', 'nodesortindex' => 1] + $global;
        $answer = ['kind' => 'answer', 'nodesortindex' => 1, 'datasortindex' => 1] + $global;
        $expected = [
            ['kind' => 'page', 'sourceid' => '頁', 'title' => '', 'sortindex' => 0],
            $node + ['parentsortindex' => null, 'sortindex' => 0, 'sourceid' => 'N', 'nodetype' => 'task',
                'speaking' => true, 'checkable' => null],
            $node + ['parentsortindex' => 0, 'sortindex' => 1, 'sourceid' => 'n', 'nodetype' => 'question',
                'speaking' => null, 'checkable' => false],
            $data + ['parentsortindex' => null, 'sortindex' => 0, 'datatype' => 'collection', 'datarole' => 'body',
                'textvalue' => null, 'hint' => ''],
            $data + ['parentsortindex' => 0, 'sortindex' => 1, 'datatype' => 'text', 'datarole' => null,
                'textvalue' => '', 'hint' => " \n"],
            $answer + ['sortindex' => 0, 'answertext' => ''],
            $answer + ['sortindex' => 1, 'answertext' => ' X '],
            $answer + ['sortindex' => 2, 'answertext' => ' X '],
            $data + ['parentsortindex' => null, 'sortindex' => 2, 'datatype' => 'media', 'datarole' => 'subtitles',
                'textvalue' => null, 'hint' => ''],
            ['kind' => 'asset', 'nodesortindex' => 1, 'datasortindex' => 2,
                'sourcefilename' => 'S.vtt', 'mimetype' => 'text/vtt'] + $global,
            ['kind' => 'page', 'sourceid' => '', 'title' => null, 'sortindex' => 1],
        ];
        foreach ($expected as &$record) {
            ksort($record);
        }
        unset($record);
        foreach ($records as &$record) {
            ksort($record);
        }
        unset($record);
        $this->assertSame($expected, $records);
    }

    /** @return array{string,int,int} Проверенный JSON и байтовый диапазон строки файла. */
    private function media_span(string $base64): array {
        $file = ['fileName' => 'a.bin', 'content' => $base64, 'mimeType' => 'application/octet-stream'];
        $data = ['type' => 'media', 'role' => 'body', 'hint' => '', 'answers' => [], 'value' => $file];
        $node = ['type' => 'media', 'id' => 'm', 'flags' => (object)[], 'nodes' => [], 'data' => [$data]];
        $path = $this->seal(self::document([['id' => 'p', 'title' => null, 'nodes' => [$node]]]));
        $this->validate_lesson($path, []);
        $result = self::reader()->read_records($path, self::START, 2001, self::deadline());
        return [$path, $result['asset']['start'], $result['asset']['end']];
    }

    /** @return \Generator<string,array{string}> Границы пустого файла, padding и длинного экранированного входа. */
    public static function decoded_files(): \Generator {
        foreach (['', "\xff", "\xff\x00", "\xff\x00\x7f", str_repeat("\xff\x00\x7f", 100) . "\xff"] as $binary) {
            yield strlen($binary) . ' bytes' => [$binary];
        }
    }

    /** Неподтверждённый хвост старой попытки усекается перед возобновлением с той же точки. */
    #[DataProvider('decoded_files')]
    public function test_decode_resumes_exact_bytes(string $binary): void {
        [$path, $start, $end] = $this->media_span(base64_encode($binary));
        $cursor = array_replace(self::START, ['inputoffset' => $start + 1]);
        $target = dirname($path, 3) . '/assets/41.bin';
        $pieces = 0;
        do {
            $result = self::reader(['maxsliceinputbytes' => 29])->decode_asset($path, 41, $start, $end, $cursor, self::deadline());
            $pieces++;
            if ($result['status'] === 'done') {
                $this->assertTrue($result['done']);
                $this->assertSame(strlen($binary), $result['decodedbytes']);
                $this->assertSame($target, $result['decodedpath']);
                $this->assertSame($binary, file_get_contents($target));
                break;
            }
            $this->assertSame('advanced', $result['status']);
            $this->assertGreaterThan($cursor['inputoffset'], $result['inputoffset']);
            $this->assertFileDoesNotExist($target);
            if ($pieces === 1) {
                $this->assertSame(13, file_put_contents($target . '.part', 'leftover-tail', FILE_APPEND));
            }
            $cursor = array_intersect_key($result, self::START);
        } while ($pieces < 1000);
        $this->assertTrue($result['done']);
        if (strlen($binary) > 29) {
            $this->assertGreaterThan(1, $pieces);
        }
    }

    /** Потерянные подтверждённые байты дают ошибку рабочего каталога. */
    public function test_short_partial_asset(): void {
        [$path, $start, $end] = $this->media_span(str_repeat('AAAA', 50));
        $reader = self::reader(['maxsliceinputbytes' => 29]);
        $initial = array_replace(self::START, ['inputoffset' => $start + 1]);
        $next = $reader->decode_asset($path, 41, $start, $end, $initial, self::deadline());
        $this->assertSame('advanced', $next['status']);
        $this->assertGreaterThan(0, $next['outputoffset']);
        $target = dirname($path, 3) . '/assets/41.bin';
        $this->assertSame(0, file_put_contents($target . '.part', ''));
        try {
            $reader->decode_asset($path, 41, $start, $end, $next, self::deadline());
            $this->fail('Принят укороченный подтверждённый файл.');
        } catch (moodle_exception $exception) {
            $this->assertSame('importworkspacemissing', $exception->errorcode);
            $this->assertFileDoesNotExist($target);
        }
    }

    /** @return \Generator<string,array{string}> Ошибки в конце нескольких правильных квартетов. */
    public static function bad_tails(): \Generator {
        yield 'nonalphabet' => ['AA!A'];
        yield 'nonzero pad bits' => ['AB=='];
        yield 'after padding' => ['TQ==AAAA'];
        yield 'short quartet' => ['AAA'];
    }

    /** Некорректный хвост после уже декодированных порций не запечатывает результат. */
    #[DataProvider('bad_tails')]
    public function test_invalid_base64_tail(string $tail): void {
        [$path, $start, $end] = $this->media_span(str_repeat('AAAA', 48) . $tail);
        $cursor = array_replace(self::START, ['inputoffset' => $start + 1]);
        try {
            for ($piece = 0; $piece < 100; $piece++) {
                $cursor = self::reader(['maxsliceinputbytes' => 29])->decode_asset(
                    $path, 41, $start, $end, $cursor, self::deadline()
                );
                $this->assertSame('advanced', $cursor['status']);
            }
            $this->fail('Чтение ошибочного хвоста не завершилось.');
        } catch (moodle_exception $exception) {
            $this->assertSame('base64invalid', $exception->errorcode);
            $this->assertFileDoesNotExist(dirname($path, 3) . '/assets/41.bin');
        }
    }

    /** Ссылка на существующую точку и подменённый счётчик выдачи не образуют допустимый курсор. */
    public function test_emit_cursor_does_not_match_snapshot(): void {
        $pages = array_map(fn(int $i): array => ['id' => (string)$i, 'title' => null, 'nodes' => []], range(0, 3));
        $path = $this->seal(self::document($pages));
        $this->validate_lesson($path, []);
        $reader = self::reader(['maxslicerecords' => 1]);
        $result = $reader->read_records($path, self::START, 2001, self::deadline());
        $this->assertSame('advanced', $result['status']);
        $cursor = array_intersect_key($result, self::START);
        $cursor['outputoffset']++;
        try {
            $reader->read_records($path, $cursor, 2002, self::deadline());
            $this->fail('Принят курсор с неподтверждённым числом событий.');
        } catch (moodle_exception $exception) {
            $this->assertSame('importworkspacemissing', $exception->errorcode);
        }
    }
}
