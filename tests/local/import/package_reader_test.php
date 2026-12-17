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
use ZipArchive;

require_once(__DIR__ . '/../../fixture_data.php');

/**
 * Проверки публичного контракта рабочей копии пакета и каталога ZIP.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(package_reader::class)]
final class package_reader_test extends \advanced_testcase {
    /** @var int Идентификатор задания в системной файловой области. */
    private int $importid;

    /** @var string Корень рабочих файлов этого задания. */
    private string $workdir;

    /** @var array Точка до первого вызова порционной операции. */
    private const array START = [
        'inputoffset' => 0,
        'outputoffset' => 0,
        'cursorstate' => null,
        'snapshotpieceid' => null,
        'done' => false,
    ];

    /** Выделяет каталог задания согласно контракту B → A. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->importid = random_int(1, 2000000000);
        $this->workdir = make_upload_directory('mod_smoothlingua/imports/' . $this->importid);
    }

    /** Профиль принудительно делит копирование и перечисление даже маленького пакета. */
    private function reader(array $limits = [], ?string $workdir = null): package_reader {
        $profile = [
            'maxzipbytes' => deadline::MAX_ZIP_BYTES,
            'maxentries' => 12,
            'maxcentralbytes' => 8192,
            'maxpackedentrybytes' => 8192,
            'maxentrybytes' => 8192,
            'maxmanifestbytes' => 4096,
            'maxinflatedbytes' => 32768,
            'maxworkbytes' => 1048576,
            'compressionmethods' => [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE],
            'maxsliceinputbytes' => 64,
            'maxslicerecords' => 1,
            'maxslicerecordbytes' => 8192,
            'maxslicefileops' => 1,
            'maxfreshworkns' => 4000000000,
            'minadmittedns' => array_fill_keys(
                ['copyzip', 'zipindex', 'extractmanifest', 'extractlesson', 'cleanup', 'cleanspool'],
                1000000,
            ),
        ];
        return new package_reader($workdir ?? $this->workdir, array_replace($profile, $limits));
    }

    /** Возвращает альтернативное написание пути для повторного открытия в Windows. */
    private function reopened_reader(): package_reader {
        $workdir = DIRECTORY_SEPARATOR === '\\' ? str_replace('/', '\\', $this->workdir) : $this->workdir;
        return $this->reader(workdir: $workdir);
    }

    /**
     * Создаёт ZIP с физическим порядком записей, заданным тестом.
     *
     * @param array<string,string> $entries Имя и исходные байты каждой записи.
     * @param int $method Метод сжатия для всех записей.
     * @param callable(ZipArchive):void|null $configure Настройка метаданных специального сценария.
     * @return string Байты архива.
     */
    private function zip(array $entries, int $method = ZipArchive::CM_STORE, ?callable $configure = null): string {
        $path = make_request_directory() . '/fixture package.zip';
        $archive = new ZipArchive();
        self::assertTrue($archive->open($path, ZipArchive::CREATE));
        foreach ($entries as $name => $body) {
            self::assertTrue($archive->addFromString($name, $body));
            self::assertTrue($archive->setCompressionName($name, $method));
        }
        if ($configure !== null) {
            $configure($archive);
        }
        self::assertTrue($archive->close());
        $bytes = file_get_contents($path);
        self::assertIsString($bytes);
        return $bytes;
    }

    /** Записывает вход через системную область File API, независимо от имени файла на диске. */
    private function store(string $bytes): \stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => \context_system::instance()->id,
            'component' => 'mod_smoothlingua',
            'filearea' => 'importzip',
            'itemid' => $this->importid,
            'filepath' => '/',
            'filename' => 'uploaded package.zip',
        ], $bytes);
    }

    /** Даёт запас времени для завершения малой тестовой порции. */
    private static function deadline(): int {
        return hrtime(true) + 4000000000;
    }

    /**
     * Возобновляет операцию с последней подтверждённой точки и проверяет каждое продвижение.
     *
     * @param callable(array,int):array $step Публичная операция с фиксированным ресурсом.
     * @param array $cursor Начальная или ранее подтверждённая точка.
     * @return array Конечная точка операции.
     */
    private function finish(callable $step, array $cursor = self::START): array {
        for ($count = 0; $count < 512; $count++) {
            $next = $step($cursor, self::deadline());
            self::assertContains($next['status'], ['advanced', 'done']);
            self::assertSame($next['status'] === 'done', $next['done']);
            self::assertGreaterThanOrEqual($cursor['inputoffset'], $next['inputoffset']);
            self::assertGreaterThanOrEqual($cursor['outputoffset'], $next['outputoffset']);
            if ($next['done']) {
                return $next;
            }
            self::assertGreaterThan($cursor['inputoffset'], $next['inputoffset']);
            self::assertGreaterThan($cursor['outputoffset'], $next['outputoffset']);
            $cursor = $next;
        }
        self::fail('Малый пакет не завершён за ограниченное число порций.');
    }

    /** Проверяет байтовую точку EOF и содержимое запечатанной рабочей копии. */
    private function copy(package_reader $reader, string $bytes): void {
        $file = $this->store($bytes);
        $last = $this->finish(fn($cursor, $deadline) => $reader->copy_zip($file, $cursor, $deadline));
        self::assertSame(strlen($bytes), $last['inputoffset']);
        self::assertSame(strlen($bytes), $last['outputoffset']);
        self::assertSame(hash('sha256', $bytes), hash_file('sha256', $this->workdir . '/package.zip'));
    }

    /** Счётчик учитывает также чтение из файлового кеша в пределах текущего процесса. */
    private static function read_count(): int {
        if (!is_readable('/proc/self/io')) {
            self::markTestSkipped('Для измерения прочитанных байтов требуется Linux procfs.');
        }
        $counters = file_get_contents('/proc/self/io');
        self::assertIsString($counters);
        self::assertSame(1, preg_match('/^rchar: ([0-9]+)$/m', $counters, $matches));
        return (int) $matches[1];
    }

    /** Последний короткий блок и повтор до записи checkpoint не читают всю рабочую копию. */
    #[DataProvider('copyattempts')]
    public function test_bounded_copy_seal_and_replay(bool $replay): void {
        $slice = 65536;
        $bytes = $this->zip(['manifest.json' => str_repeat(' ', 32 * $slice)]);
        $file = $this->store($bytes);
        $limits = ['maxsliceinputbytes' => $slice, 'maxworkbytes' => 8 * 1024 * 1024];
        $reader = $this->reader($limits);
        $point = self::START;
        while (strlen($bytes) - $point['inputoffset'] > $slice) {
            $next = $reader->copy_zip($file, $point, self::deadline());
            self::assertSame('advanced', $next['status']);
            self::assertGreaterThan($point['inputoffset'], $next['inputoffset']);
            self::assertLessThanOrEqual($slice, $next['inputoffset'] - $point['inputoffset']);
            $point = $next;
        }
        if ($replay) {
            self::assertSame('done', $reader->copy_zip($file, $point, self::deadline())['status']);
        }
        $fresh = $this->reader($limits);
        $before = self::read_count();
        $end = $fresh->copy_zip($file, $point, self::deadline());
        $read = self::read_count() - $before;
        // Запас допускает буферизацию и несколько проходов по одному блоку.
        self::assertLessThanOrEqual(4 * $slice, $read);
        self::assertSame('done', $end['status']);
        self::assertSame(strlen($bytes), $end['inputoffset']);
        self::assertSame(strlen($bytes), $end['outputoffset']);
        self::assertSame(sha1($bytes), sha1_file($this->workdir . '/package.zip'));
    }

    /** Подмена запечатанной копии файлом той же длины нарушает её происхождение. */
    public function test_replay_rejects_replaced_sealed_copy(): void {
        $bytes = $this->zip(['manifest.json' => '{}']);
        $file = $this->store($bytes);
        $reader = $this->reader();
        $end = $this->finish(fn($cursor, $deadline) => $reader->copy_zip($file, $cursor, $deadline));
        $path = $this->workdir . '/package.zip';
        $replacement = $this->workdir . '/replacement';
        file_put_contents($replacement, str_repeat('x', strlen($bytes)));
        self::assertTrue(rename($replacement, $path));
        $this->reject(['importworkspacemissing'], fn() => $this->reader()->copy_zip($file, $end, self::deadline()));
    }

    /** @return array<string,array{bool}> Независимые измерения по обе стороны переименования. */
    public static function copyattempts(): array {
        return ['последний блок' => [false], 'повтор после переименования' => [true]];
    }

    /** Поздняя порция читает ограниченный объём сверх самого открытия и закрытия libzip. */
    public function test_bounded_late_index_slice(): void {
        $entries = ['manifest.json' => '{}'];
        for ($i = 1; $i <= 1024; $i++) {
            $entries['l' . str_repeat('1', 215) . $i . '.json'] = '{}';
        }
        $limits = [
            'maxentries' => count($entries),
            'maxcentralbytes' => 1048576,
            'maxsliceinputbytes' => 65536,
            'maxslicerecords' => 16,
            'maxslicerecordbytes' => 65536,
            'maxworkbytes' => 16 * 1048576,
        ];
        $reader = $this->reader($limits);
        $this->copy($reader, $this->zip($entries));
        $point = self::START;
        while (count($entries) - $point['inputoffset'] > $limits['maxslicerecords']) {
            $next = $reader->index_zip($point, self::deadline());
            self::assertSame('advanced', $next['status']);
            self::assertGreaterThan($point['inputoffset'], $next['inputoffset']);
            self::assertLessThanOrEqual($limits['maxslicerecords'], $next['inputoffset'] - $point['inputoffset']);
            $point = $next;
        }

        $zip = new ZipArchive();
        $before = self::read_count();
        self::assertTrue($zip->open($this->workdir . '/package.zip', ZipArchive::RDONLY | ZipArchive::CHECKCONS));
        self::assertTrue($zip->close());
        $native = self::read_count() - $before;
        // Помимо libzip допускаем поиск EOCD (64 КиБ), буферизацию и чтение новых записей.
        $allowance = 192 * 1024;
        self::assertGreaterThan($allowance, $point['outputoffset']);
        $fresh = $this->reader($limits);
        $before = self::read_count();
        $next = $fresh->index_zip($point, self::deadline());
        $read = self::read_count() - $before;
        self::assertLessThanOrEqual($native + $allowance, $read);
        self::assertGreaterThan($point['inputoffset'], $next['inputoffset']);
        $end = $next['done'] ? $next : $this->finish($fresh->index_zip(...), $next);
        self::assertSame(count($entries), $end['inputoffset']);
        self::assertSame(array_keys($entries), array_map(
            static fn(string $line): string => json_decode($line, true, flags: JSON_THROW_ON_ERROR)['name'],
            file($this->workdir . '/zip-index.ndjson'),
        ));
    }

    /** Проверяет порядок физического каталога и выборочное извлечение из обоих методов ZIP. */
    #[DataProvider('methods')]
    public function test_index_and_selected_entry(int $method): void {
        $entries = fixture_data::cases('phpunit/import/zip-selected-entries.json', ['l1000.json', 'l999.json', 'manifest.json']);
        $reader = $this->reader();
        $this->copy($reader, $this->zip($entries, $method));
        $point = $reader->index_zip(self::START, self::deadline());
        self::assertSame('advanced', $point['status']);
        self::assertSame(1, $point['inputoffset']);
        self::assertFileDoesNotExist($this->workdir . '/zip-index.ndjson');
        $reopened = $this->reopened_reader();
        $last = $this->finish($reopened->index_zip(...), $point);
        $index = $this->workdir . '/zip-index.ndjson';
        self::assertSame(filesize($index), $last['outputoffset']);
        self::assertSame(count($entries), $last['inputoffset']);
        $lines = file($index, FILE_IGNORE_NEW_LINES);
        self::assertCount(count($entries), $lines);
        foreach (array_keys($entries) as $i => $name) {
            $entry = json_decode($lines[$i], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($i, $entry['index']);
            self::assertSame($name, $entry['name']);
            self::assertSame(strlen($entries[$name]), $entry['size']);
            self::assertSame($method, $entry['comp_method']);
            self::assertGreaterThan(0, $entry['comp_size']);
            self::assertSame(crc32($entries[$name]), $entry['crc']);
        }
        self::assertFileDoesNotExist($this->workdir . '/lessons/0/lesson.json');
        self::assertNull($reader->extract_json('manifest.json', hrtime(true) - 1));
        self::assertFileDoesNotExist($this->workdir . '/manifest.json');
        foreach (['manifest.json' => '/manifest.json', 'l999.json' => '/lessons/1/lesson.json'] as $name => $relative) {
            $path = $reader->extract_json($name, self::deadline());
            self::assertIsString($path);
            $expected = realpath($this->workdir . $relative);
            self::assertIsString($expected);
            self::assertSame($expected, realpath($path));
            self::assertSame($entries[$name], file_get_contents($path));
            self::assertSame($path, $reopened->extract_json($name, self::deadline()));
        }
        self::assertFileDoesNotExist($this->workdir . '/lessons/0/lesson.json');
    }

    /** @return array<string,array{int}> Методы, разрешённые базовым профилем. */
    public static function methods(): array {
        return ['store' => [ZipArchive::CM_STORE], 'deflate' => [ZipArchive::CM_DEFLATE]];
    }

    /** Проверяет допустимый ZIP64 EOCD и обычный комментарий архива с той же записью. */
    #[DataProvider('directoryformats')]
    public function test_directory_formats(string $format): void {
        $bytes = $this->zip(['manifest.json' => '{}']);
        $position = strlen($bytes) - 22;
        self::assertSame("PK\x05\x06", substr($bytes, $position, 4));
        if ($format === 'zip64') {
            $central = unpack('Vsize/Voffset', $bytes, $position + 12);
            $extended = pack('VPvvVVPPPP', 0x06064b50, 44, 45, 45, 0, 0, 1, 1, $central['size'], $central['offset']);
            $locator = pack('VVPV', 0x07064b50, 0, $position, 1);
            $end = pack('VvvvvVVv', 0x06054b50, 0, 0, 65535, 65535, 4294967295, 4294967295, 0);
            $bytes = substr($bytes, 0, $position) . $extended . $locator . $end;
        } else {
            $comment = 'zip catalogue fixture';
            $bytes = substr($bytes, 0, -2) . pack('v', strlen($comment)) . $comment;
        }
        $reader = $this->reader();
        $this->copy($reader, $bytes);
        $this->finish($reader->index_zip(...));
        self::assertSame('{}', file_get_contents($reader->extract_json('manifest.json', self::deadline())));
    }

    /** @return array<string,array{string}> Представления конца центрального каталога. */
    public static function directoryformats(): array {
        return ['ZIP64' => ['zip64'], 'комментарий' => ['comment']];
    }

    /** Проверяет точный префикс, потерю одного байта и запись после последней фиксации. */
    #[DataProvider('prefixchanges')]
    public function test_resume_copy(string $change): void {
        $bytes = $this->zip(['l008.json' => str_repeat("\x00\x1a\xff\r\n", 80), 'manifest.json' => '{}']);
        $file = $this->store($bytes);
        $reader = $this->reader();
        $expired = $reader->copy_zip($file, self::START, hrtime(true) - 1);
        self::assertSame('deferred', $expired['status']);
        foreach (self::START as $name => $value) {
            self::assertSame($value, $expired[$name]);
        }
        $point = $reader->copy_zip($file, self::START, self::deadline());
        self::assertSame('advanced', $point['status']);
        $offset = $point['outputoffset'];
        self::assertSame($offset, $point['inputoffset']);
        self::assertGreaterThan(0, $offset);
        self::assertLessThanOrEqual(64, $offset);
        $prefix = substr($bytes, 0, $offset);
        $partial = $this->workdir . '/package.zip.part';
        self::assertSame($prefix, file_get_contents($partial));
        if ($change === 'short' || $change === 'missing') {
            if ($change === 'missing') {
                self::assertTrue(unlink($partial));
            } else {
                self::assertSame($offset - 1, file_put_contents($partial, substr($prefix, 0, -1)));
            }
            $this->reject(['importworkspacemissing'], fn() => $this->reader()->copy_zip($file, $point, self::deadline()));
            self::assertFileDoesNotExist($this->workdir . '/package.zip');
            return;
        }
        if ($change === 'extra') {
            file_put_contents($partial, str_repeat('x', 1000), FILE_APPEND);
        }
        $resumed = $this->reopened_reader();
        $end = $this->finish(fn($cursor, $deadline) => $resumed->copy_zip($file, $cursor, $deadline), $point);
        self::assertSame($bytes, file_get_contents($this->workdir . '/package.zip'));
        self::assertFileDoesNotExist($partial);
        self::assertSame('done', $reader->copy_zip($file, $end, self::deadline())['status']);
    }

    /** @return array<string,array{string}> Состояния файла после остановки процесса. */
    public static function prefixchanges(): array {
        return ['точная длина' => ['exact'], 'длиннее' => ['extra'], 'короче' => ['short'], 'удалён' => ['missing']];
    }

    /**
     * Требует ожидаемого машинного диагноза, пригодного для диспетчера задания.
     *
     * @param list<string> $codes Коды допустимых точек обнаружения.
     * @param callable $operation Проверяемый вызов.
     */
    private function reject(array $codes, callable $operation): moodle_exception {
        try {
            $operation();
        } catch (moodle_exception $exception) {
            self::assertSame('mod_smoothlingua', $exception->module);
            self::assertContains($exception->errorcode, $codes);
            self::assertStringNotContainsString($this->workdir, $exception->getMessage());
            return $exception;
        }
        self::fail('Ожидался диагноз ' . implode('/', $codes));
    }

    /** Одна недопустимая запись в конце исключает запечатанный каталог и извлечение. */
    #[DataProvider('badnames')]
    public function test_reject_invalid_catalogue_member(string $fixture): void {
        $name = fixture_data::cases('phpunit/import/zip-entry-names.json', [$fixture])[$fixture][0];
        $reader = $this->reader();
        $this->copy($reader, $this->zip(['manifest.json' => '{}', 'l001.json' => '{}', $name => '{}']));
        $this->reject(['zipentryname', 'zipentryunexpected', 'badzip'], fn() => $this->finish($reader->index_zip(...)));
        self::assertFileDoesNotExist($this->workdir . '/zip-index.ndjson');
        self::assertFileDoesNotExist($this->workdir . '/manifest.json');
        self::assertFileDoesNotExist($this->workdir . '/lessons/1/lesson.json');
    }

    /** @return iterable<string,array{string}> Сценарии с недопустимыми именами записей. */
    public static function badnames(): iterable {
        foreach ([
            'регистр',
            'папка',
            'вложенное имя',
            'обратная косая черта',
            'лишний файл',
            'нулевой номер',
            'неверное дополнение нулями',
        ] as $fixture) {
            yield $fixture => [$fixture];
        }
    }

    /** Режим Unix и шифрование проверяются даже у записи с допустимым буквальным именем. */
    #[DataProvider('entrytypes')]
    public function test_reject_unsupported_entry_type(string $type): void {
        $reader = $this->reader();
        $configure = static function (ZipArchive $zip) use ($type): void {
            if ($type === 'encrypted') {
                self::assertTrue($zip->setEncryptionName('l002.json', ZipArchive::EM_AES_256, 'fixture'));
                return;
            }
            // Изменяются только атрибуты записи; объект файловой системы не создаётся.
            self::assertTrue($zip->setExternalAttributesName('l002.json', ZipArchive::OPSYS_UNIX, 0120777 << 16));
        };
        $this->copy($reader, $this->zip(['manifest.json' => '{}', 'l002.json' => '{}'], configure: $configure));
        $this->reject(
            ['badzip', 'zipentryname', 'zipentryunexpected', 'importprofilelimit'],
            fn() => $this->finish($reader->index_zip(...)),
        );
        self::assertFileDoesNotExist($this->workdir . '/zip-index.ndjson');
    }

    /** @return array<string,array{string}> Недопустимые метаданные записи. */
    public static function entrytypes(): array {
        return ['зашифровано' => ['encrypted'], 'атрибут ссылки' => ['link']];
    }

    /** Без запечатанного каталога частично перечисленная запись недоступна для извлечения. */
    public function test_extract_requires_a_complete_index(): void {
        $reader = $this->reader();
        $this->copy($reader, $this->zip(['manifest.json' => '{}', 'l002.json' => '[]']));
        $point = $reader->index_zip(self::START, self::deadline());
        self::assertSame('advanced', $point['status']);
        $this->reject(['importworkspacemissing'], fn() => $reader->extract_json('manifest.json', self::deadline()));
        self::assertFileDoesNotExist($this->workdir . '/manifest.json');
    }

    /** Запечатанный индекс принимает прежние точные границы и отбрасывает несогласованную пару. */
    public function test_sealed_index_checks_exact_checkpoint(): void {
        $reader = $this->reader();
        $this->copy($reader, $this->zip(['l001.json' => '[]', 'l002.json' => '[]', 'manifest.json' => '{}']));
        $first = $reader->index_zip(self::START, self::deadline());
        $second = $reader->index_zip($first, self::deadline());
        $end = $this->finish($reader->index_zip(...), $second);
        $fresh = $this->reader();
        $replay = $fresh->index_zip($second, self::deadline());
        self::assertSame('done', $replay['status']);
        self::assertSame($end['inputoffset'], $replay['inputoffset']);
        self::assertSame($end['outputoffset'], $replay['outputoffset']);
        foreach ([1, $second['outputoffset']] as $wrong) {
            $cursor = array_replace($first, ['outputoffset' => $wrong]);
            $this->reject(['importworkspacemissing'], fn() => $fresh->index_zip($cursor, self::deadline()));
        }
    }

    /** Проверяет точный префикс индекса, неподтверждённый хвост и потерю подтверждённых байтов. */
    #[DataProvider('prefixchanges')]
    public function test_resume_index(string $change): void {
        $reader = $this->reader();
        $names = ['manifest.json' => '{}', 'l001.json' => '[]', 'l002.json' => '[]'];
        $this->copy($reader, $this->zip($names));
        $point = $reader->index_zip(self::START, self::deadline());
        $part = $this->workdir . '/zip-index.ndjson.part';
        $prefix = file_get_contents($part);
        self::assertIsString($prefix);
        self::assertSame($point['outputoffset'], strlen($prefix));
        $fresh = $this->reader();
        if ($change === 'missing' || $change === 'short') {
            if ($change === 'missing') {
                self::assertTrue(unlink($part));
            } else {
                self::assertSame(strlen($prefix) - 1, file_put_contents($part, substr($prefix, 0, -1)));
            }
            $this->reject(['importworkspacemissing'], fn() => $fresh->index_zip($point, self::deadline()));
            self::assertFileDoesNotExist($this->workdir . '/zip-index.ndjson');
            return;
        }
        if ($change === 'extra') {
            file_put_contents($part, str_repeat('x', 8192), FILE_APPEND);
        }
        $this->finish($fresh->index_zip(...), $point);
        $lines = file($this->workdir . '/zip-index.ndjson');
        self::assertSame($prefix, $lines[0]);
        self::assertSame(array_keys($names), array_map(
            static fn(string $line): string => json_decode($line, true, flags: JSON_THROW_ON_ERROR)['name'],
            $lines,
        ));
    }

    /** Сбой чтения уже открытого потока File API оставляет пригодную для повтора точку. */
    public function test_retry_source_read_error(): void {
        $reader = $this->reader();
        $bytes = $this->zip(['manifest.json' => str_repeat(' ', 400)]);
        $file = $this->store($bytes);
        $point = $reader->copy_zip($file, self::START, self::deadline());
        self::assertSame('advanced', $point['status']);
        $faulty = $this->createPartialMock(\stored_file::class, ['get_content_file_handle']);
        $faulty->__unserialize($file->__serialize());
        $writeonly = make_request_directory() . '/writeonly';
        $faulty->method('get_content_file_handle')->willReturnCallback(static fn() => fopen($writeonly, 'wb'));
        $error = $this->reject(['importio'], fn() => $reader->copy_zip($faulty, $point, self::deadline()));
        self::assertSame('copyzip', $error->a->operation);
        self::assertFileDoesNotExist($this->workdir . '/package.zip');
        $fresh = $this->reader();
        $this->finish(fn($cursor, $deadline) => $fresh->copy_zip($file, $cursor, $deadline), $point);
        self::assertSame($bytes, file_get_contents($this->workdir . '/package.zip'));
    }

    /** Ошибка системного чтения уже открытого индекса отличается от EOF. Повтор использует тот же индекс. */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_retry_catalog_read_after_open(): void {
        /**
         * Открывает один каталог с ошибкой чтения в изолированном дочернем процессе.
         *
         * @param resource|null $context Контекст исходного вызова PHP Streams.
         * @return resource|false Открытый поток либо ошибка открытия.
         */
        function fopen(string $filename, string $mode, bool $useincludepath = false, mixed $context = null): mixed {
            if ($filename === ($GLOBALS[__NAMESPACE__ . '\\pendingcatalogread'] ?? null) && str_starts_with($mode, 'r')) {
                unset($GLOBALS[__NAMESPACE__ . '\\pendingcatalogread']);
                // O_WRONLY сохраняет длину и позицию. Чтение даёт ошибку до EOF.
                return \fopen($filename, 'cb', $useincludepath, $context);
            }
            return \fopen($filename, $mode, $useincludepath, $context);
        }

        $reader = $this->reader();
        $this->copy($reader, $this->zip(['manifest.json' => '{}', 'l002.json' => '[]']));
        $this->finish($reader->index_zip(...));
        $index = $this->workdir . '/zip-index.ndjson';
        $expected = file_get_contents($index);
        $GLOBALS[__NAMESPACE__ . '\\pendingcatalogread'] = $index;
        try {
            $error = $this->reject(['importio'], fn() => $reader->extract_json('l002.json', self::deadline()));
            self::assertSame('extractlesson', $error->a->operation);
            self::assertArrayNotHasKey(__NAMESPACE__ . '\\pendingcatalogread', $GLOBALS);
        } finally {
            unset($GLOBALS[__NAMESPACE__ . '\\pendingcatalogread']);
        }
        self::assertSame($expected, file_get_contents($index));
        self::assertFileDoesNotExist($this->workdir . '/lessons/1/lesson.json');
        $result = $this->reader()->extract_json('l002.json', self::deadline());
        self::assertSame('[]', file_get_contents($result));
    }

    /** Временная недоступность подтверждённого каталога или вывода допускает повтор извлечения. */
    #[DataProvider('extractionpermissions')]
    public function test_retry_extraction_io(string $failure): void {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Для этой подмены прав требуется POSIX chmod.');
        }
        $reader = $this->reader();
        $body = '{"lesson":2}';
        $this->copy($reader, $this->zip(['manifest.json' => '{}', 'l002.json' => $body]));
        $this->finish($reader->index_zip(...));
        $parent = $this->workdir . '/lessons/1';
        if (!is_dir($parent)) {
            self::assertTrue(mkdir($parent, 0700, true));
        }
        $path = $parent . '/lesson.json';
        $part = $path . '.part';
        file_put_contents($part, str_repeat('x', 4096));
        $mode = $failure === 'read' ? 'rb' : 'r+b';
        $locked = $failure === 'read' ? $this->workdir . '/zip-index.ndjson' : $part;
        $original = fileperms($locked) & 0777;
        $parentmode = fileperms($parent) & 0777;
        try {
            self::assertTrue(chmod($locked, $failure === 'read' ? 0000 : 0400));
            if ($failure === 'write') {
                self::assertTrue(chmod($parent, 0500));
            }
            $probe = @fopen($locked, $mode);
            if ($probe !== false) {
                fclose($probe);
                self::markTestSkipped('Проверка прав требует непривилегированного пользователя.');
            }
            $error = $this->reject(['importio'], fn() => $reader->extract_json('l002.json', self::deadline()));
            self::assertSame('extractlesson', $error->a->operation);
            self::assertFileDoesNotExist($path);
        } finally {
            chmod($parent, $parentmode);
            chmod($locked, $original);
        }
        $extracted = $this->reader()->extract_json('l002.json', self::deadline());
        self::assertIsString($extracted);
        self::assertSame(realpath($path), realpath($extracted));
        self::assertSame($body, file_get_contents($path));
        self::assertSame($extracted, $this->reader()->extract_json('l002.json', self::deadline()));
        self::assertSame($body, file_get_contents($path));
    }

    /** @return array<string,array{string}> Недоступный файловый ресурс операции. */
    public static function extractionpermissions(): array {
        return ['чтение каталога' => ['read'], 'запись урока' => ['write']];
    }

    /** Проверяет диагностику нарушений контейнера, независимую от содержимого JSON. */
    #[DataProvider('catalogdefects')]
    public function test_reject_invalid_zip(string $defect, array $codes): void {
        $entries = ['l001.json' => '{}', 'l002.json' => '{"n":2}'];
        if ($defect !== 'manifestmissing') {
            $entries['manifest.json'] = '{}';
        }
        $bytes = $this->zip($entries);
        if ($defect === 'empty') {
            $bytes = "PK\x05\x06" . str_repeat("\0", 18);
        } else if ($defect === 'truncated') {
            $bytes = substr($bytes, 0, -10);
        } else if ($defect === 'duplicate') {
            // В локальном и центральном заголовках меняется только имя одинаковой длины.
            $bytes = str_replace('l002.json', 'l001.json', $bytes, $count);
            self::assertSame(2, $count);
        }
        $reader = $this->reader();
        $this->copy($reader, $bytes);
        $this->reject($codes, fn() => $this->finish($reader->index_zip(...)));
        self::assertFileDoesNotExist($this->workdir . '/manifest.json');
        self::assertFileDoesNotExist($this->workdir . '/zip-index.ndjson');
    }

    /** @return array<string,array{string,list<string>}> Причины остановки при перечислении. */
    public static function catalogdefects(): array {
        return [
            'пустой каталог' => ['empty', ['badzip', 'zipentrymissing']],
            'нет манифеста' => ['manifestmissing', ['zipentrymissing']],
            'обрезан каталог' => ['truncated', ['badzip']],
            'дважды одно имя' => ['duplicate', ['zipentryduplicate', 'badzip']],
        ];
    }

    /** Проверяет независимые предельные размерности на одном маленьком входе. */
    #[DataProvider('limits')]
    public function test_catalog_profile_limit(string $key, int $limit, ?string $entryname): void {
        $reader = $this->reader([$key => $limit]);
        $bytes = $this->zip(['manifest.json' => '{"manifest":1}', 'l001.json' => '{"lesson":1}']);
        $this->copy($reader, $bytes);
        $error = $this->reject(['importprofilelimit'], fn() => $this->finish($reader->index_zip(...)));
        self::assertSame('zipindex', $error->a->operation);
        self::assertSame($entryname, $error->a->entryname);
        self::assertSame($limit, $error->a->limit);
        self::assertFileDoesNotExist($this->workdir . '/zip-index.ndjson');
        self::assertFileDoesNotExist($this->workdir . '/manifest.json');
    }

    /** @return array<string,array{string,int,?string}> Ровно одна размерность выходит за предел. */
    public static function limits(): array {
        return [
            'число записей' => ['maxentries', 1, null],
            'байты каталога' => ['maxcentralbytes', 32, null],
            'сжатая запись' => ['maxpackedentrybytes', 13, 'manifest.json'],
            'распакованная запись' => ['maxentrybytes', 13, 'manifest.json'],
            'манифест' => ['maxmanifestbytes', 13, 'manifest.json'],
            'цельная строка' => ['maxslicerecordbytes', 16, 'manifest.json'],
            'сумма' => ['maxinflatedbytes', 25, 'l001.json'],
        ];
    }

    /** Проверяет квоту spool и заведомо невозможный временной допуск до копирования. */
    #[DataProvider('copyprofilelimits')]
    public function test_copy_profile_limit(array $limits, int $boundary): void {
        $reader = $this->reader($limits);
        $file = $this->store($this->zip(['manifest.json' => '{}']));
        $error = $this->reject(['importprofilelimit'], fn() => $reader->copy_zip($file, self::START, self::deadline()));
        self::assertSame('copyzip', $error->a->operation);
        self::assertNull($error->a->entryname);
        self::assertSame($boundary, $error->a->limit);
        self::assertFileDoesNotExist($this->workdir . '/package.zip');
    }

    /** @return array<string,array{array,int}> Пороги до первой записи данных. */
    public static function copyprofilelimits(): array {
        return [
            'объём spool' => [['maxworkbytes' => 64], 64],
            'минимальный допуск' => [['maxfreshworkns' => 999999], 999999],
        ];
    }

    /** Фиксированный предел архива проверяется по метаданным до открытия потока. */
    public function test_absolute_archive_size_limit(): void {
        $reader = $this->reader(['maxzipbytes' => 268435458]);
        $file = $this->createMock(\stored_file::class);
        $file->method('get_filesize')->willReturn(268435457);
        $file->expects(self::never())->method('get_content_file_handle');
        $error = $this->reject(['zipentrysize'], fn() => $reader->copy_zip($file, self::START, self::deadline()));
        self::assertSame('copyzip', $error->a->operation);
        self::assertSame(268435456, $error->a->limit);
        self::assertNull($error->a->entryname);
    }

    /** Профиль проверяется до открытия потока Moodle и при перечитывании запечатанного каталога. */
    public function test_archive_size_limit_applies_to_copy_and_reindex(): void {
        $bytes = $this->zip(['manifest.json' => '{}']);
        $size = strlen($bytes);
        $limit = $size - 1;
        $restricted = $this->reader(['maxzipbytes' => $limit]);
        $file = $this->createMock(\stored_file::class);
        $file->method('get_filesize')->willReturn($size);
        $file->expects(self::never())->method('get_content_file_handle');

        $error = $this->reject(['importprofilelimit'], fn() => $restricted->copy_zip($file, self::START, self::deadline()));
        self::assertSame('copyzip', $error->a->operation);
        self::assertSame('maxzipbytes', $error->a->reason);
        self::assertSame($limit, $error->a->limit);
        self::assertFileDoesNotExist($this->workdir . '/package.zip.part');

        $reader = $this->reader(['maxzipbytes' => $size]);
        $this->copy($reader, $bytes);
        $sealed = $this->finish($reader->index_zip(...));
        $error = $this->reject(['importprofilelimit'], fn() => $restricted->index_zip($sealed, self::deadline()));
        self::assertSame('zipindex', $error->a->operation);
        self::assertSame('maxzipbytes', $error->a->reason);
        self::assertSame($limit, $error->a->limit);
        self::assertSame('done', $reader->index_zip($sealed, self::deadline())['status']);
    }

    /** Повреждённые байты STORE сохраняют длину записи, но исключают запечатывание урока. */
    public function test_corrupt_content_never_becomes_a_lesson(): void {
        $reader = $this->reader();
        $bytes = $this->zip(['manifest.json' => '{}', 'l010.json' => '{"number":149}']);
        $changed = str_replace('{"number":149}', '{"number":150}', $bytes, $count);
        self::assertSame(1, $count);
        $this->copy($reader, $changed);
        $this->reject(['badzip', 'zipentrycorrupt'], function () use ($reader): void {
            $this->finish($reader->index_zip(...));
            $reader->extract_json('l010.json', self::deadline());
        });
        self::assertFileDoesNotExist($this->workdir . '/lessons/1/lesson.json');
    }

    /** Повтор не читает и не усекает связанный файл, а очистка удаляет только локальную запись. */
    #[DataProvider('filelinks')]
    public function test_linked_partial_copy(string $linktype): void {
        $bytes = $this->zip(['manifest.json' => str_repeat(' ', 200)]);
        $archive = $this->store($bytes);
        $reader = $this->reader();
        $point = $reader->copy_zip($archive, self::START, self::deadline());
        self::assertSame('advanced', $point['status']);

        $partial = $this->workdir . '/package.zip.part';
        $sibling = $this->workdir . '-link-target';
        self::assertTrue(mkdir($sibling));
        $outside = $sibling . '/outside package.zip';
        $outsidebytes = substr($bytes, 0, $point['outputoffset']) . 'outside';
        try {
            if ($linktype === 'symlink') {
                self::assertSame(strlen($outsidebytes), file_put_contents($outside, $outsidebytes));
                self::assertTrue(unlink($partial));
                self::require_link_entry(self::make_symlink($outside, $partial), $partial);
                self::assertSame($outsidebytes, @file_get_contents($partial), 'Ссылка не открывает целевой файл.');
                $cursor = self::START;
            } else {
                self::assertSame(7, file_put_contents($partial, 'outside', FILE_APPEND));
                if (!function_exists('link') || !@link($partial, $outside)) {
                    self::markTestSkipped('Файловая система или процесс не поддерживает жёсткие ссылки.');
                }
                $cursor = $point;
            }
            $this->reject(['importworkspacemissing'], fn() => $reader->copy_zip($archive, $cursor, self::deadline()));
            self::assertFileDoesNotExist($this->workdir . '/package.zip');
            $this->finish_cleanup($reader);
            self::assertDirectoryDoesNotExist($this->workdir);
            self::assertSame($outsidebytes, file_get_contents($outside));
        } finally {
            @unlink($partial);
            @unlink($outside);
            @rmdir($sibling);
        }
    }

    /** @return array<string,array{string}> Варианты ссылок на обычный файл. */
    public static function filelinks(): array {
        return ['символьная' => ['symlink'], 'жёсткая' => ['link']];
    }

    /** Извлечение отбрасывает связанный каталог урока, а очистка не обходит его содержимое. */
    #[DataProvider('directorylinks')]
    public function test_workspace_directory_link(string $linktype): void {
        $reader = $this->reader();
        $lesson = '{"lesson":2}';
        $this->copy($reader, $this->zip(['manifest.json' => '{}', 'l002.json' => $lesson]));
        $this->finish($reader->index_zip(...));
        $outside = make_request_directory();
        self::assertSame(strlen($lesson), file_put_contents($outside . '/lesson.json', $lesson));
        self::assertTrue(mkdir($this->workdir . '/lessons'));
        $link = $this->workdir . '/lessons/1';

        try {
            $created = $linktype === 'junction'
                ? self::make_junction($outside, $link)
                : self::make_symlink($outside, $link);
            self::require_link_entry($created, $link);
            self::assertSame($lesson, @file_get_contents($link . '/lesson.json'), 'Ссылка не открывает целевой каталог.');
            $this->reject(['importworkspacemissing', 'importio'], fn() => $reader->extract_json('l002.json', self::deadline()));
            $this->finish_cleanup($reader);
            self::assertDirectoryDoesNotExist($this->workdir);
        } catch (moodle_exception $exception) {
            self::assertSame('junction', $linktype);
            self::assertSame('mod_smoothlingua', $exception->module);
            self::assertContains($exception->errorcode, ['importworkspacemissing', 'importio']);
            self::assertDirectoryExists($link);
        } finally {
            if (DIRECTORY_SEPARATOR === '\\') {
                @rmdir($link);
            } else {
                @unlink($link);
            }
            self::assertSame($lesson, file_get_contents($outside . '/lesson.json'));
        }
    }

    /** @return array<string,array{string}> Точки перенаправления, доступные на данной платформе. */
    public static function directorylinks(): array {
        $links = ['символьная ссылка' => ['symlink']];
        if (DIRECTORY_SEPARATOR === '\\') {
            $links['точка соединения NTFS'] = ['junction'];
        }
        return $links;
    }

    /** Передаёт Windows API оба пути в нативном синтаксисе. */
    private static function make_symlink(string $target, string $link): bool {
        if (DIRECTORY_SEPARATOR === '\\') {
            $target = str_replace('/', '\\', $target);
            $link = str_replace('/', '\\', $link);
        }
        return function_exists('symlink') && @symlink($target, $link);
    }

    /** Проверяет запись родителя независимо от классификации ссылки в lstat. */
    private static function require_link_entry(bool $created, string $link): void {
        if (!$created) {
            self::markTestSkipped('Среда не поддерживает создание ссылки этого типа.');
        }
        clearstatcache(true);
        $entries = scandir(dirname($link));
        self::assertIsArray($entries);
        if (!in_array(basename($link), $entries, true)) {
            self::markTestSkipped('Среда сообщила о создании ссылки, но в родительском каталоге нет записи.');
        }
    }

    /** Создаёт точку соединения для проверки на Windows, если её поддерживает среда теста. */
    private static function make_junction(string $target, string $link): bool {
        if (!function_exists('proc_open')) {
            return false;
        }
        $environment = getenv();
        $environment['SMOOTHLINGUA_JUNCTION_TARGET'] = str_replace('/', '\\', $target);
        $environment['SMOOTHLINGUA_JUNCTION_LINK'] = str_replace('/', '\\', $link);
        $command = 'cmd.exe /d /v:off /c mklink /J "%SMOOTHLINGUA_JUNCTION_LINK%" "%SMOOTHLINGUA_JUNCTION_TARGET%"';
        $process = @proc_open(
            $command,
            [1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
            $pipes,
            null,
            $environment,
            ['bypass_shell' => true],
        );
        return is_resource($process) && proc_close($process) === 0;
    }

    /** Подтверждает порционное завершение удаления небольшого рабочего каталога. */
    private function finish_cleanup(package_reader $reader): void {
        for ($i = 0; $i < 40; $i++) {
            $result = $reader->cleanup(self::deadline());
            if ($result === 'done') {
                return;
            }
            self::assertSame('advanced', $result);
        }
        self::fail('Малый рабочий каталог не удалён за ограниченное число порций.');
    }

    /** Совпадающий префикс каталога не включает его в рабочую область задания. */
    public function test_cleanup_rejects_same_prefix_sibling(): void {
        $sibling = make_upload_directory('mod_smoothlingua/imports/' . $this->importid . '-other');
        $file = $sibling . '/package.zip';
        self::assertSame(7, file_put_contents($file, 'outside'));
        try {
            $this->reject(['importworkspacemissing'], fn() => $this->reader(workdir: $sibling)->cleanup(self::deadline()));
            self::assertSame('outside', file_get_contents($file));
        } finally {
            @unlink($file);
            @rmdir($sibling);
        }
    }

    /** Числовое имя вне spool не даёт разрешения обойти и удалить каталог. */
    public function test_cleanup_rejects_unmanaged_numeric_directory(): void {
        $outside = make_request_directory() . '/' . $this->importid;
        self::assertTrue(mkdir($outside));
        $file = $outside . '/package.zip';
        self::assertSame(7, file_put_contents($file, 'outside'));

        $this->reject(['importworkspacemissing'], fn() => $this->reader(workdir: $outside)->cleanup(self::deadline()));
        self::assertSame('outside', file_get_contents($file));
    }

    /** Путь очистки не может содержать переходы, NUL или неполный корень Windows. */
    public function test_cleanup_rejects_invalid_workspace_paths(): void {
        $paths = [
            'mod_smoothlingua/imports/' . $this->importid,
            dirname($this->workdir) . '/./' . $this->importid,
            $this->workdir . '/../' . $this->importid,
            $this->workdir . "\x00",
        ];
        if (DIRECTORY_SEPARATOR === '\\') {
            $paths[] = 'C:mod_smoothlingua\\imports\\' . $this->importid;
            $paths[] = '\\mod_smoothlingua\\imports\\' . $this->importid;
            $paths[] = '\\\\?\\' . str_replace('/', '\\', $this->workdir);
            $paths[] = $this->workdir . ':stream';
        }
        foreach ($paths as $path) {
            $this->reject(['importworkspacemissing'], fn() => $this->reader(workdir: $path)->cleanup(self::deadline()));
        }
        self::assertDirectoryExists($this->workdir);
    }

    /** Недоступная рабочая область даёт ошибку ввода-вывода вместо успешной очистки. */
    public function test_cleanup_reports_inaccessible_workspace(): void {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Для этой подмены прав требуется POSIX chmod.');
        }
        $mode = fileperms($this->workdir) & 0777;
        try {
            self::assertTrue(chmod($this->workdir, 0000));
            $probe = @opendir($this->workdir);
            if ($probe !== false) {
                closedir($probe);
                self::markTestSkipped('Для проверки отказа доступа нужен непривилегированный пользователь.');
            }
            $this->reject(['importio'], fn() => $this->reader()->cleanup(self::deadline()));
        } finally {
            chmod($this->workdir, $mode);
        }
        $this->finish_cleanup($this->reader());
    }

    /** Очистка допускает отсрочку и повтор, ограничивает одну порцию и сохраняет соседнее задание. */
    public function test_incremental_cleanup_is_confined_to_one_job(): void {
        $reader = $this->reader();
        $this->copy($reader, $this->zip(['manifest.json' => '{}', 'l001.json' => '[]']));
        $point = $reader->index_zip(self::START, self::deadline());
        self::assertSame('advanced', $point['status']);
        $reopened = $this->reopened_reader();
        $this->finish($reopened->index_zip(...), $point);
        $lesson = $reader->extract_json('l001.json', self::deadline());
        self::assertIsString($lesson);
        self::assertSame('[]', file_get_contents($lesson));
        self::assertSame($lesson, $reopened->extract_json('l001.json', self::deadline()));
        $neighbour = make_upload_directory('mod_smoothlingua/imports/' . ($this->importid + 1));
        file_put_contents($neighbour . '/package.zip', 'neighbour');
        self::assertSame('deferred', $reader->cleanup(hrtime(true) - 1));
        self::assertFileExists($this->workdir . '/lessons/1/lesson.json');
        self::assertSame('advanced', $reader->cleanup(self::deadline()));
        $this->finish_cleanup($reopened);
        self::assertDirectoryDoesNotExist($this->workdir);
        self::assertSame('deferred', $reader->cleanup(hrtime(true) - 1));
        self::assertSame('done', $reader->cleanup(self::deadline()));
        self::assertSame('neighbour', file_get_contents($neighbour . '/package.zip'));
    }
}
