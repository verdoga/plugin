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

namespace mod_smoothlingua\local\import;

use mod_smoothlingua\fixture_data;
use core\exception\moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../../fixture_data.php');

/**
 * Проверки лексического индекса и возобновления чтения исходного JSON.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(json_document::class)]
final class json_document_test extends \basic_testcase {
    /** @var array<int,array> Смещение начала → тип, конец, границы ключа, дочерние смещения в порядке обхода. */
    private const array SPANS = [
        2 => ['object', 110, null, null, [14, 62, 96, 107]],
        14 => ['array', 56, 3, 11, [15, 20, 45, 51]],
        15 => ['boolean', 19, null, null, []],
        20 => ['object', 44, null, null, [25]],
        25 => ['string', 43, 21, 24, []],
        45 => ['boolean', 50, null, null, []],
        51 => ['null', 55, null, null, []],
        62 => ['number', 86, 58, 61, []],
        96 => ['object', 98, 88, 95, []],
        107 => ['array', 109, 100, 106, []],
    ];

    /** @var array Начальная точка задания до первой записи. */
    private const array START = [
        'inputoffset' => 0, 'outputoffset' => 0, 'cursorstate' => null, 'snapshotpieceid' => null, 'done' => false,
    ];

    /** @var array Профиль с измеряемыми отдельно от серверного профиля размерами порций. */
    private const array PROFILE = [
        'maxentrybytes' => 2097152, 'maxmanifestbytes' => 65536, 'maxdepth' => 32, 'maxkeybytes' => 128,
        'maxobjectmembers' => 128, 'maxscalarbytes' => 1024, 'maxnumberbytes' => 64, 'maxtokens' => 10000,
        'maxassetbytes' => 1048576, 'maxworkbytes' => 16777216, 'maxsliceinputbytes' => 8, 'maxslicerecords' => 256,
        'maxslicerecordbytes' => 65536, 'maxfreshworkns' => 4000000000, 'minadmittedns' => ['lessonindex' => 1],
    ];

    /** @var string Закрытый каталог одного задания в тестовом dataroot. */
    private string $workdir;

    protected function setUp(): void {
        parent::setUp();
        $jobid = random_int(1000000000, 2000000000);
        $this->workdir = make_upload_directory('mod_smoothlingua/imports/' . $jobid);
        make_writable_directory($this->workdir . '/checkpoint');
    }

    protected function tearDown(): void {
        remove_dir($this->workdir);
        parent::tearDown();
    }

    /** Записывает исходные байты одного урока без декодирования и перекодирования. */
    private function lesson(string $source, int $index = 1): string {
        $path = make_writable_directory($this->workdir . '/lessons/' . $index) . '/lesson.json';
        self::assertSame(strlen($source), file_put_contents($path, $source));
        return $path;
    }

    /**
     * Выполняет один принятый шаг с новым бюджетом и проверяет контракт сохраняемой точки.
     *
     * @param array $profile Пределы данного задания.
     * @param array $cursor Предыдущая подтверждённая точка.
     * @return array Точка для следующего вызова.
     */
    private function advance(string $path, array $profile, array $cursor, int $pieceid): array {
        $result = json_document::index($path, $profile, $cursor, $pieceid, hrtime(true) + $profile['maxfreshworkns']);
        self::assertContains($result['status'], ['advanced', 'done']);
        self::assertSame($result['status'] === 'done', $result['done']);
        self::assertIsInt($result['inputoffset']);
        self::assertIsInt($result['outputoffset']);
        if ($result['done']) {
            self::assertSame(filesize($path), $result['inputoffset']);
            return $result;
        }
        self::assertGreaterThan($cursor['inputoffset'], $result['inputoffset']);
        self::assertLessThanOrEqual($profile['maxsliceinputbytes'], $result['inputoffset'] - $cursor['inputoffset']);
        self::assertGreaterThanOrEqual($cursor['outputoffset'], $result['outputoffset']);
        self::assertSame('token', $result['cursorstate']);
        self::assertSame($pieceid, $result['snapshotpieceid']);
        self::assertFileExists($this->workdir . '/checkpoint/' . $pieceid . '.json');
        return $result;
    }

    /** Завершает индексирование, каждый раз передавая только сохранённые поля контракта. */
    private function finish(string $path, array $profile, array $cursor = self::START, int $pieceid = 1): array {
        do {
            $result = $this->advance($path, $profile, $cursor, $pieceid++);
            $cursor = array_intersect_key($result, self::START);
        } while (!$result['done']);
        return $result;
    }

    /** Проверяет полуинтервалы, значения и ссылки без предположений о двоичной кодировке индекса. */
    private function assert_token(json_document $document, int $token, int $start): void {
        [$type, $end, $keystart, $keyend, $children] = self::SPANS[$start];
        $entry = $document->entry($token);
        self::assertSame([$type, $start, $end], [$entry['type'], $entry['start'], $entry['end']]);
        self::assertSame([$keystart, $keyend], [$entry['keystart'], $entry['keyend']]);
        self::assertSame($type === 'boolean' ? $start === 15 : null, $entry['boolvalue']);
        if ($keystart !== null) {
            $rawkey = substr(fixture_data::bytes('phpunit/import/json-document-index.input'), $keystart, $keyend - $keystart);
            self::assertSame(json_decode($rawkey, flags: JSON_THROW_ON_ERROR), $document->key($token));
        }
        if ($type === 'string') {
            self::assertSame("ю😀\n", $document->string($token));
        }
        if ($type === 'number') {
            self::assertSame('-9007199254740993.00E+02', $document->number_lexeme($token));
        }
        self::assertSame(count($children), $entry['childcount']);
        $child = $entry['firstchild'];
        foreach ($children as $childstart) {
            self::assertIsInt($child);
            $this->assert_token($document, $child, $childstart);
            $child = $document->entry($child)['nextsibling'];
        }
        self::assertNull($child);
    }

    /** Сверяет машинный диагноз без зависимости от языка сайта. */
    private function assert_diagnosis(string $code, callable $operation): void {
        try {
            $operation();
            self::fail('Ожидался диагноз ' . $code);
        } catch (moodle_exception $exception) {
            self::assertSame('mod_smoothlingua', $exception->module);
            self::assertSame($code, $exception->errorcode);
        }
    }

    /** Каждая позиция, включая середину UTF-8, surrogate-пары и числа, становится точкой продолжения. */
    public function test_byte_slices_and_reopen_sealed_index(): void {
        $path = $this->lesson(fixture_data::bytes('phpunit/import/json-document-index.input'));
        $profile = ['maxsliceinputbytes' => 1] + self::PROFILE;
        $cursor = self::START;
        $pieceid = 1;
        do {
            $previous = $cursor;
            $result = $this->advance($path, $profile, $previous, $pieceid++);
            $cursor = array_intersect_key($result, self::START);
        } while (!$result['done']);

        $file = dirname($path) . '/lesson-index.bin';
        $before = hash_file('sha256', $file);
        $first = new json_document($path, $profile);
        self::assertNull($first->entry($first->root())['nextsibling']);
        $this->assert_token($first, $first->root(), 2);
        unset($first);
        // Переименование уже произошло, а последнее подтверждение базы ещё не сохранилось.
        $replay = $this->advance($path, $profile, $previous, $pieceid - 1);
        self::assertTrue($replay['done']);
        self::assertSame($result['outputoffset'], $replay['outputoffset']);
        self::assertSame($before, hash_file('sha256', $file));
        $reopened = new json_document($path, $profile);
        $this->assert_token($reopened, $reopened->root(), 2);
    }

    /** Следы записи следующей порции, включая изменения прежних ссылок, устраняются при повторе. */
    public function test_replay_discards_uncommitted_container_links_and_trailing_bytes(): void {
        $path = $this->lesson(fixture_data::bytes('phpunit/import/json-document-index.input'));
        $cursor = self::START;
        $pieceid = 1;
        while ($cursor['inputoffset'] < 20) {
            $cursor = array_intersect_key($this->advance($path, self::PROFILE, $cursor, $pieceid++), self::START);
        }
        $partial = dirname($path) . '/lesson-index.bin.part';
        self::assertFileExists($partial);
        $this->assert_diagnosis('importworkspacemissing', fn() => new json_document($path, self::PROFILE));
        $speculative = $cursor;
        $nextid = $pieceid;
        while ($speculative['inputoffset'] < 60) {
            $speculative = array_intersect_key($this->advance($path, self::PROFILE, $speculative, $nextid++), self::START);
        }
        self::assertGreaterThan($cursor['outputoffset'], $speculative['outputoffset']);
        self::assertSame(257, file_put_contents($partial, str_repeat("\xff", 257), FILE_APPEND));

        $this->finish($path, self::PROFILE, $cursor, $pieceid);
        $document = new json_document($path, self::PROFILE);
        $this->assert_token($document, $document->root(), 2);
    }

    /** Суммирует логические размеры всех файлов задания, включая временные. */
    private function spool_bytes(): int {
        clearstatcache();
        $files = new \RecursiveDirectoryIterator($this->workdir, \FilesystemIterator::SKIP_DOTS);
        $bytes = 0;
        foreach (new \RecursiveIteratorIterator($files) as $file) {
            $bytes += $file->getSize();
        }
        return $bytes;
    }

    /** Повтор до коммита укладывается в исходную квоту и при записи sidecar, и после запечатывания индекса. */
    public function test_replay_with_space_for_one_checkpoint(): void {
        $source = '{"formatVersion":"1.0","document":{"id":"a","version":1,"title":"A","lineCount":0,'
            . '"createdAt":"2026-01-01T00:00:00Z","pages":[]}}  ';
        $profile = ['maxsliceinputbytes' => intdiv(strlen($source), 2)] + self::PROFILE;
        $checkpoint = $this->workdir . '/checkpoint/';
        $control = $this->lesson($source);
        $this->finish($control, $profile, self::START, 11);
        $foreign = hash_file('sha256', $checkpoint . '12.json');

        // Два одинаковых урока и запас меньше размера одной копии sidecar второй порции.
        $profile['maxworkbytes'] = 2 * $this->spool_bytes() + intdiv(filesize($checkpoint . '12.json'), 2);
        $path = $this->lesson($source, 2);
        $first = $this->advance($path, $profile, self::START, 21);
        $previous = hash_file('sha256', $checkpoint . '21.json');
        $cursor = array_intersect_key($first, self::START);
        $second = $this->advance($path, $profile, $cursor, 22);
        self::assertFalse($second['done']);
        $bytes = $this->spool_bytes();
        self::assertLessThanOrEqual($profile['maxworkbytes'], $bytes);
        self::assertGreaterThan($profile['maxworkbytes'], $bytes + filesize($checkpoint . '22.json'));

        // База сохранила только первую точку, хотя на диске уже закончена вторая порция.
        self::assertSame($second, $this->advance($path, $profile, $cursor, 22));
        self::assertLessThanOrEqual($profile['maxworkbytes'], $this->spool_bytes());
        self::assertSame($previous, hash_file('sha256', $checkpoint . '21.json'));
        self::assertSame($foreign, hash_file('sha256', $checkpoint . '12.json'));

        $cursor = array_intersect_key($second, self::START);
        $sealed = $this->advance($path, $profile, $cursor, 23);
        self::assertTrue($sealed['done']);
        $index = dirname($path) . '/lesson-index.bin';
        $digest = hash_file('sha256', $index);
        self::assertSame($sealed, $this->advance($path, $profile, $cursor, 23));
        self::assertSame($digest, hash_file('sha256', $index));
        self::assertLessThanOrEqual($profile['maxworkbytes'], $this->spool_bytes());
        $this->assert_lesson_metadata(new json_document($control, $profile));
        $this->assert_lesson_metadata(new json_document($path, $profile));
    }

    /** Читает версию формата, идентификатор и точную лексему версии урока через запечатанный индекс. */
    private function assert_lesson_metadata(json_document $reader): void {
        $format = $reader->entry($reader->root())['firstchild'];
        self::assertSame('formatVersion', $reader->key($format));
        self::assertSame('1.0', $reader->string($format));
        $metadata = $reader->entry($format)['nextsibling'];
        self::assertSame('document', $reader->key($metadata));
        $id = $reader->entry($metadata)['firstchild'];
        self::assertSame('id', $reader->key($id));
        self::assertSame('a', $reader->string($id));
        $version = $reader->entry($id)['nextsibling'];
        self::assertSame('version', $reader->key($version));
        self::assertSame('1', $reader->number_lexeme($version));
    }

    /** При совпадении ID порции чужая подтверждённая точка остаётся пригодной для продолжения. */
    public function test_piece_collision_preserves_foreign_checkpoint(): void {
        $foreign = $this->lesson(fixture_data::bytes('phpunit/import/json-document-index.input'), 1);
        $path = $this->lesson(fixture_data::bytes('phpunit/import/json-document-index.input'), 2);
        $first = $this->advance($foreign, self::PROFILE, self::START, 1);
        $sidecar = $this->workdir . '/checkpoint/1.json';
        $before = hash_file('sha256', $sidecar);
        $this->assert_diagnosis('importworkspacemissing', fn() => $this->advance($path, self::PROFILE, self::START, 1));
        self::assertSame($before, hash_file('sha256', $sidecar));
        $this->finish($foreign, self::PROFILE, array_intersect_key($first, self::START), 2);
        $reader = new json_document($foreign, self::PROFILE);
        $this->assert_token($reader, $reader->root(), 2);
    }

    /** Потеря хотя бы одного подтверждённого байта или sidecar не должна приводить к seal. */
    #[DataProvider('partial_damage_provider')]
    public function test_missing_checkpoint_artifact(string $damage): void {
        $path = $this->lesson(fixture_data::bytes('phpunit/import/json-document-index.input'));
        $cursor = array_intersect_key($this->advance($path, self::PROFILE, self::START, 1), self::START);
        self::assertFalse($cursor['done']);
        self::assertGreaterThan(0, $cursor['outputoffset']);
        $partial = dirname($path) . '/lesson-index.bin.part';
        if ($damage === 'short') {
            $stream = fopen($partial, 'r+b');
            self::assertTrue(ftruncate($stream, $cursor['outputoffset'] - 1));
            fclose($stream);
        } else if ($damage === 'missing') {
            self::assertTrue(unlink($partial));
        } else {
            self::assertTrue(unlink($this->workdir . '/checkpoint/1.json'));
        }
        $this->assert_diagnosis('importworkspacemissing', fn() => $this->advance($path, self::PROFILE, $cursor, 2));
        self::assertFileDoesNotExist(dirname($path) . '/lesson-index.bin');
    }

    /** @return array Состояния файлов при подтверждённой начальной порции. */
    public static function partial_damage_provider(): array {
        return [['short'], ['missing'], ['sidecar']];
    }

    /** Подмена sidecar другой записью того же задания не разрешает восстановить чужой стек. */
    public function test_foreign_sidecar_with_matching_offsets_is_rejected(): void {
        $path = $this->lesson(fixture_data::bytes('phpunit/import/json-document-index.input'));
        $other = $this->lesson(fixture_data::bytes('phpunit/import/json-document-index.input'), 2);
        $cursor = array_intersect_key($this->advance($path, self::PROFILE, self::START, 1), self::START);
        $foreign = $this->advance($other, self::PROFILE, self::START, 9);
        self::assertSame($cursor['inputoffset'], $foreign['inputoffset']);
        self::assertSame($cursor['outputoffset'], $foreign['outputoffset']);
        self::assertTrue(copy($this->workdir . '/checkpoint/9.json', $this->workdir . '/checkpoint/1.json'));
        $this->assert_diagnosis('importworkspacemissing', fn() => $this->advance($path, self::PROFILE, $cursor, 2));
        self::assertFileDoesNotExist(dirname($path) . '/lesson-index.bin');
    }

    /** Читатель проверяет принадлежность, заголовок и длину при открытии. */
    #[DataProvider('sealed_damage_provider')]
    public function test_reader_rejects_damaged_or_foreign_seal(string $damage): void {
        $path = $this->lesson('{"n":1}');
        $this->finish($path, self::PROFILE);
        $file = dirname($path) . '/lesson-index.bin';
        if ($damage === 'foreign') {
            $path = $this->lesson('{"n":2}', 2);
            self::assertTrue(copy($file, dirname($path) . '/lesson-index.bin'));
        } else if ($damage === 'missing') {
            self::assertTrue(unlink($file));
        } else {
            $stream = fopen($file, 'r+b');
            if ($damage === 'short') {
                self::assertTrue(ftruncate($stream, fstat($stream)['size'] - 1));
            } else {
                $byte = fread($stream, 1);
                rewind($stream);
                self::assertSame(1, fwrite($stream, $byte ^ "\xff"));
            }
            fclose($stream);
        }
        $this->assert_diagnosis('importworkspacemissing', fn() => new json_document($path, self::PROFILE));
    }

    /** @return array Повреждения финального файла. */
    public static function sealed_damage_provider(): array {
        return [['missing'], ['short'], ['header'], ['foreign']];
    }

    /** JSON Pointer экранирует имена после декодирования, числа остаются исходными ASCII-лексемами. */
    public function test_manifest_pointer_and_number_lexemes(): void {
        $source = fixture_data::bytes('phpunit/import/json-document-numbers.input');
        $path = $this->workdir . '/manifest.json';
        self::assertSame(strlen($source), file_put_contents($path, $source));
        $result = json_document::decode_manifest($path, self::PROFILE);
        self::assertInstanceOf(\stdClass::class, $result['document']);
        self::assertSame('123', $result['document']->string);
        self::assertNull($result['document']->null);
        self::assertIsArray($result['document']->{'a/~b'});
        $numbers = $result['numbers'];
        ksort($numbers);
        self::assertSame([
            '/' => '-0.00E-10',
            '/a~1~0b/0' => '1.0',
            '/a~1~0b/1' => '1e0',
            '/a~1~0b/2/' => '90071992547409931234',
        ], $numbers);
    }

    /** Профиль учитывает корень, контейнеры и обе escape-последовательности указателя. */
    public function test_manifest_allocation_boundaries(): void {
        $path = $this->workdir . '/manifest.json';
        $source = '{"~\/":[{"\/":1.0E+0}]}';
        self::assertSame(strlen($source), file_put_contents($path, $source));
        $limits = ['maxmanifestpointerbytes' => 22, 'maxmanifesttokens' => 4];
        $decoded = json_document::decode_manifest($path, $limits + self::PROFILE);
        self::assertSame(['/~0~1/0/~1' => '1.0E+0'], $decoded['numbers']);

        foreach ($limits as $reason => $limit) {
            $profile = [$reason => $limit - 1] + $limits + self::PROFILE;
            try {
                json_document::decode_manifest($path, $profile);
                self::fail('Манифест превысил предел ' . $reason);
            } catch (moodle_exception $exception) {
                self::assertSame('importprofilelimit', $exception->errorcode);
                self::assertSame('buildplan', $exception->a->operation);
                self::assertSame($reason, $exception->a->reason);
                self::assertSame($limit - 1, $exception->a->limit);
            }
        }
    }

    /** Истекший срок лексического прохода имеет приоритет над незавершённым JSON. */
    public function test_manifest_expired_before_end_of_input(): void {
        $path = $this->workdir . '/manifest.json';
        self::assertSame(1, file_put_contents($path, '{'));
        try {
            json_document::decode_manifest($path, self::PROFILE, hrtime(true) - 1);
            self::fail('Разбор начат с просроченным дедлайном.');
        } catch (moodle_exception $exception) {
            self::assertSame('importprofilelimit', $exception->errorcode);
            self::assertSame('buildplan', $exception->a->operation);
            self::assertSame('budget', $exception->a->reason);
        }
    }

    /** @return array Синтаксические ошибки внутри объекта и на границе корня. */
    public static function malformed_provider(): array {
        $names = [
            'повтор декодированного имени',
            'неэкранированный перевод строки',
            'повреждённая UTF-8',
            'лишний старший суррогат',
            'непарный младший суррогат',
            'ошибка escape',
            'ведущий ноль',
            'нет цифры после точки',
            'незавершённый показатель',
            'незавершённая константа',
            'запятая без элемента',
            'незакрытый контейнер',
            'два корня',
            'пустой ввод',
        ];
        $cases = [];
        foreach ($names as $index => $name) {
            $cases[$name] = [fixture_data::bytes(sprintf('phpunit/import/malformed-provider/%02d.input', $index + 1))];
        }
        return $cases;
    }

    /** Порционный reader выявляет ошибку даже в последнем фрагменте. */
    #[DataProvider('malformed_provider')]
    public function test_invalid_lesson_is_never_sealed(string $source): void {
        $path = $this->lesson($source);
        $this->assert_diagnosis('jsoninvalid', fn() => $this->finish($path, self::PROFILE));
        self::assertFileDoesNotExist(dirname($path) . '/lesson-index.bin');
    }

    /** Малый манифест подчиняется тем же правилам лексики и уникальности ключей. */
    #[DataProvider('malformed_provider')]
    public function test_invalid_manifest_is_rejected(string $source): void {
        $path = $this->workdir . '/manifest.json';
        self::assertSame(strlen($source), file_put_contents($path, $source));
        $this->assert_diagnosis('jsoninvalid', fn() => json_document::decode_manifest($path, self::PROFILE));
    }

    /** Большая строка media индексируется как диапазон, следующий ключ доступен для произвольного чтения. */
    public function test_large_embedded_string_span(): void {
        $data = str_repeat('QUJD', 131072);
        $source = '{"asset":{"content":"' . $data . '","fileName":"f","mimeType":"m"},"next":true}';
        $path = $this->lesson($source);
        $profile = ['maxsliceinputbytes' => 32768] + self::PROFILE;
        $this->finish($path, $profile);
        $document = new json_document($path, $profile);
        $asset = $document->entry($document->root())['firstchild'];
        $content = $document->entry($asset)['firstchild'];
        $span = $document->entry($content);
        self::assertSame('content', $document->key($content));
        self::assertSame(['string', 20, 22 + strlen($data)], [$span['type'], $span['start'], $span['end']]);
        self::assertSame('fileName', $document->key($span['nextsibling']));
        self::assertSame('next', $document->key($document->entry($asset)['nextsibling']));
        $stream = fopen($path, 'rb');
        self::assertSame(0, fseek($stream, $span['start'] + 1));
        $hash = hash_init('sha256');
        self::assertSame(strlen($data), hash_update_stream($hash, $stream, $span['end'] - $span['start'] - 2));
        fclose($stream);
        self::assertSame(hash('sha256', $data), hash_final($hash));
    }

    /** Исчерпанный бюджет сохраняет точку, свежий бюджет на том же входе позволяет продвинуться. */
    public function test_deferred_reuses_confirmed_checkpoint(): void {
        $path = $this->lesson(fixture_data::bytes('phpunit/import/json-document-index.input'));
        $cursor = array_intersect_key($this->advance($path, self::PROFILE, self::START, 1), self::START);
        $result = json_document::index($path, self::PROFILE, $cursor, 2, hrtime(true) - 1);
        self::assertSame('deferred', $result['status']);
        foreach ($cursor as $key => $value) {
            self::assertSame($value, $result[$key]);
        }
        $this->finish($path, self::PROFILE, $cursor, 2);
    }

    /** Профиль ограничивает исходную длину числовой лексемы до преобразования значения. */
    public function test_number_lexeme_profile_boundary(): void {
        $profile = ['maxnumberbytes' => 6] + self::PROFILE;
        $path = $this->lesson('{"n":1.0E+0}');
        $this->finish($path, $profile);
        $document = new json_document($path, $profile);
        self::assertSame('1.0E+0', $document->number_lexeme($document->entry($document->root())['firstchild']));
        $long = $this->lesson('{"n":1.00E+0}', 2);
        $this->assert_diagnosis('importprofilelimit', fn() => $this->finish($long, $profile, self::START, 1000));
        self::assertFileDoesNotExist(dirname($long) . '/lesson-index.bin');

        $manifest = $this->workdir . '/manifest.json';
        self::assertTrue(copy($path, $manifest));
        self::assertSame(['/n' => '1.0E+0'], json_document::decode_manifest($manifest, $profile)['numbers']);
        self::assertTrue(copy($long, $manifest));
        $this->assert_diagnosis('importprofilelimit', fn() => json_document::decode_manifest($manifest, $profile));
    }
}
