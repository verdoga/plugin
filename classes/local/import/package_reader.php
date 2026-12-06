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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_smoothlingua\local\import;

use ZipArchive;

/**
 * Проверяет входной ZIP и обслуживает частные файлы задания импорта.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @phpstan-type Cursor array{inputoffset:int,outputoffset:int,cursorstate:?string,snapshotpieceid:?int,done:bool}
 * @phpstan-type Checkpoint array{inputoffset:int,outputoffset:int,cursorstate:?string,snapshotpieceid:?int,done:bool,
 *     status:'advanced'|'deferred'|'done'}
 * @phpstan-type CatalogEntry array{index:int,name:string,size:int,comp_size:int,crc:int,comp_method:int}
 */
final class package_reader {
    /** @var int Предельный размер входного архива в байтах. */
    private const int ZIP_LIMIT = 268435456;
    /** @var int Размер блока чтения и записи. */
    private const int BLOCK_BYTES = 1048576;
    /** @var int Предел строки каталога с именем XMLDB C(255). */
    private const int CATALOG_LINE_BYTES = 512;
    /** @var int Предел файла контрольных точек копирования. */
    private const int COPY_STATE_BYTES = 2048;
    /** @var int Проверяемый хвост подтверждённой копии. */
    private const int COPY_TAIL_BYTES = 64;
    /** @var int Длина заголовка журнала ZIP-индекса. */
    private const int INDEX_STATE_HEADER_BYTES = 60;
    /** @var int Длина контрольной записи журнала ZIP-индекса. */
    private const int INDEX_STATE_RECORD_BYTES = 65;
    /** @var int Маска типа файла из stat. */
    private const int FILE_TYPE = 0170000;
    /** @var int Обычный файл. */
    private const int REGULAR_FILE = 0100000;
    /** @var int Каталог. */
    private const int DIRECTORY = 0040000;
    /** @var int Символическая ссылка. */
    private const int SYMLINK = 0120000;

    /**
     * Принимает проверенный B локатор задания. Вызывающая сторона удерживает блокировку задания.
     *
     * @param string $workdir Абсолютный путь рабочего каталога задания.
     * @param array $profile Неизменяемые пределы и минимальные допуски для фаз импорта.
     */
    public function __construct(
        private readonly string $workdir,
        private readonly array $profile,
    ) {
        if (preg_match('~\A/(?:[^/\x00]+/)*[^/\x00]+\z~D', $workdir) !== 1 ||
                preg_match('~(?:^|/)\.{1,2}(?:/|$)~D', $workdir) === 1) {
            $this->fail('importworkspacemissing', 'workspace', 'path');
        }
    }

    /**
     * Копирует порцию неизменяемого файла Moodle в рабочую область.
     *
     * @param \stored_file $archive Архив области importzip текущего задания.
     * @param Cursor $cursor Подтверждённая позиция файлового ввода и вывода.
     * @param int $deadline Абсолютный монотонный дедлайн в наносекундах.
     * @return Checkpoint Подтверждаемая точка и исход порции.
     */
    public function copy_zip(\stored_file $archive, array $cursor, int $deadline): array {
        $operation = 'copyzip';
        $size = (int) $archive->get_filesize();
        if ($size < 1 || $size > self::ZIP_LIMIT) {
            $this->fail('zipentrysize', $operation, 'archivesize', limit: self::ZIP_LIMIT, actual: $size);
        }
        $offset = $cursor['inputoffset'];
        if ($offset !== $cursor['outputoffset'] || $offset < 0 || $offset > $size) {
            $this->fail('importworkspacemissing', $operation, 'cursor');
        }
        $reserve = $this->admission($operation);
        if ($deadline - hrtime(true) < $reserve) {
            return $this->checkpoint($cursor, 'deferred');
        }
        $this->require_workspace($operation);
        $path = $this->workdir . '/package.zip';
        $digest = $archive->get_contenthash();
        $sealed = $this->path_stat($path) !== null;
        if (!$sealed && $cursor['done']) {
            $this->fail('importworkspacemissing', $operation, 'seal');
        }
        $this->require_checkpoint_directory($operation, !$sealed && $offset === 0);
        $statepath = $this->workdir . '/checkpoint/package-copy.json';
        $state = $sealed || $offset > 0 ? $this->read_copy_state($statepath, $digest, $size) : null;
        if ($sealed) {
            if ($cursor['done'] && $offset !== $size) {
                $this->fail('importworkspacemissing', $operation, 'cursor');
            }
            $this->verify_copy_point($path, $state, $size, true);
            $this->check_deadline($deadline, $operation);
            return $this->checkpoint($cursor, 'done', $size, $size, 'copy');
        }
        $part = $path . '.part';
        $previous = $offset > 0 ? $this->verify_copy_point($part, $state, $offset, false) : null;
        $hash = $previous === null ? hash_init('sha1') : $this->restore_copy_hash($previous['hash']);
        $capacity = $this->work_capacity($part, $deadline, $operation, sidecar: $statepath . '.part');
        $this->check_work_size($size, $capacity, $operation);
        $next = $this->copy_archive_slice($archive, $part, $hash, $previous, $offset, $size, $deadline, $reserve);
        if ($next['offset'] === $size && hash_final(hash_copy($hash)) !== $digest) {
            $this->fail('importworkspacemissing', $operation, 'origin');
        }
        $this->write_copy_state($statepath, $digest, $size, $previous, $next, $capacity - $size, $deadline);
        $end = $next['offset'];
        if ($end < $size) {
            return $this->checkpoint($cursor, 'advanced', $end, $end, 'copy');
        }
        $this->seal($part, $path, $deadline, $operation);
        return $this->checkpoint($cursor, 'done', $end, $end, 'copy');
    }

    /**
     * Записывает порцию каталога и запечатывает индекс после полной проверки.
     *
     * @param Cursor $cursor Следующий физический индекс и длина подтверждённых строк.
     * @param int $deadline Абсолютный монотонный дедлайн в наносекундах.
     * @return Checkpoint Подтверждаемая точка и исход порции.
     */
    public function index_zip(array $cursor, int $deadline): array {
        $operation = 'zipindex';
        $reserve = $this->admission($operation);
        if ($deadline - hrtime(true) < $reserve) {
            return $this->checkpoint($cursor, 'deferred');
        }
        $this->require_workspace($operation);
        $archive = $this->workdir . '/package.zip';
        $path = $this->workdir . '/zip-index.ndjson';
        $source = $this->open_file($archive, 'rb', $operation);
        try {
            $directory = $this->central_directory($source, $operation);
            $count = $directory['entries'];
            $index = $cursor['inputoffset'];
            $offset = $cursor['outputoffset'];
            if ($index < 0 || $index > $count || $offset < 0 || ($index === 0) !== ($offset === 0) ||
                    ($cursor['done'] && $index !== $count)) {
                $this->fail('importworkspacemissing', $operation, 'cursor');
            }
            $statepath = $this->workdir . '/checkpoint/zip-index.bin';
            $sourceid = $this->file_stat($source, $operation);
            $sealed = $this->path_stat($path) !== null;
            $this->require_checkpoint_directory($operation, !$sealed && $index === 0 && !$cursor['done']);
            if ($sealed) {
                $size = $this->replay_sealed_catalog($path, $statepath, $sourceid, $directory, $index, $offset);
                $result = $this->checkpoint($cursor, 'done', $count, $size, 'catalog');
            } else {
                if ($cursor['done']) {
                    $this->fail('importworkspacemissing', $operation, 'seal');
                }
                $this->check_deadline($deadline, $operation);
                $zip = $this->open_zip($archive, $count, $operation);
                try {
                    $result = $this->index_catalog_slice($source, $zip, $directory, $sourceid, $cursor, $deadline, $reserve);
                } finally {
                    $this->close_zip($zip, $operation);
                }
            }
        } finally {
            $this->close_file($source, $operation);
        }
        $this->check_deadline($deadline, $operation);
        if (!$sealed && $result['done']) {
            $this->seal($path . '.part', $path, $deadline, $operation);
        }
        return $result;
    }

    /**
     * Извлекает проверенную запись в произвольно адресуемый JSON-файл.
     *
     * @param string $entryname Точное имя записи из каталога или имя манифеста.
     * @param int $deadline Абсолютный монотонный дедлайн в наносекундах.
     * @return string|null Рабочий путь запечатанного файла или отсрочка до начала работы.
     */
    public function extract_json(string $entryname, int $deadline): ?string {
        $operation = $entryname === 'manifest.json' ? 'extractmanifest' : 'extractlesson';
        if (!$this->valid_entry_name($entryname)) {
            $this->fail('zipentryname', $operation, 'name');
        }
        if ($deadline - hrtime(true) < $this->admission($operation, $entryname)) {
            return null;
        }
        $this->require_workspace($operation);
        $archive = $this->workdir . '/package.zip';
        $source = $this->open_file($archive, 'rb', $operation, $entryname);
        try {
            $directory = $this->central_directory($source, $operation, $entryname);
        } finally {
            $this->close_file($source, $operation, $entryname);
        }
        $entry = $this->find_catalog_entry($entryname, $directory['entries'], $deadline, $operation);
        $zip = $this->open_zip($archive, $directory['entries'], $operation, $entryname);
        try {
            $this->verify_zip_entry($zip, $entry, $operation);
            $path = $this->extraction_path($entry, $operation);
            if ($this->path_stat($path) !== null) {
                $this->verify_file(
                    $path, $entry['size'], 'crc32b', sprintf('%08x', $entry['crc']), $deadline, $operation, $entryname,
                );
                $sealed = true;
            } else {
                $this->extract_entry($zip, $entry, $path . '.part', $deadline, $operation);
                $sealed = false;
            }
        } finally {
            $this->close_zip($zip, $operation, $entryname);
        }
        if (!$sealed) {
            $this->seal($path . '.part', $path, $deadline, $operation, $entryname);
        }
        $this->check_deadline($deadline, $operation, $entryname);
        return $path;
    }

    /**
     * Удаляет порцию объектов рабочего каталога без перехода по ссылкам.
     *
     * @param int $deadline Абсолютный монотонный дедлайн в наносекундах.
     * @return string Один из исходов advanced, deferred, done.
     */
    public function cleanup(int $deadline): string {
        $operation = 'cleanspool';
        $root = $this->workspace_stat($operation);
        if ($root === null) {
            return 'done';
        }
        $reserve = $this->admission($operation);
        if ($deadline - hrtime(true) < $reserve) {
            return 'deferred';
        }
        $remaining = $this->limit('maxslicefileops', $operation);
        $removed = false;
        foreach ($this->workspace_items($this->workdir, 'root', $root, $operation, $deadline) as $path => $stat) {
            if ($removed && ($remaining === 0 || $deadline - hrtime(true) < $reserve)) {
                return 'advanced';
            }
            $this->check_deadline($deadline, $operation);
            $this->remove_item($path, $stat, $operation);
            $this->check_deadline($deadline, $operation);
            if ($path === $this->workdir) {
                return $this->path_stat($this->workdir) === null ? 'done' : 'advanced';
            }
            $remaining--;
            $removed = true;
        }
        $this->check_deadline($deadline, $operation);
        $this->fail('importio', $operation, 'workspacetraversal');
    }

    /**
     * Читает два последних состояния, одно из которых может ожидать подтверждения B.
     *
     * @param string $path Служебный файл копирования.
     * @param string $digest Хеш исходного файла Moodle.
     * @param int $size Размер исходного файла Moodle.
     * @return array Версия, параметры источника и контрольные точки.
     */
    private function read_copy_state(string $path, string $digest, int $size): array {
        $operation = 'copyzip';
        $stream = $this->open_file($path, 'rb', $operation);
        try {
            $length = $this->file_stat($stream, $operation)['size'];
            if ($length < 1 || $length > self::COPY_STATE_BYTES) {
                $this->fail('importworkspacemissing', $operation, 'copystate');
            }
            $json = $this->read_at($stream, 0, $length, $operation, 'copystate');
        } finally {
            fclose($stream);
        }
        $state = json_decode($json, true, 5);
        if (!is_array($state) || ($state['version'] ?? null) !== 1 || ($state['sourcehash'] ?? null) !== $digest ||
                ($state['sourcesize'] ?? null) !== $size || !is_array($state['points'] ?? null)) {
            $this->fail('importworkspacemissing', $operation, 'copystate');
        }
        return $state;
    }

    /**
     * Сверяет дескриптор, длину и небольшой хвост указанной точки копирования.
     *
     * @param string $path Частичная или запечатанная копия ZIP.
     * @param array $state Контрольные точки, привязанные к файлу Moodle.
     * @param int $offset Подтверждённая длина копии.
     * @param bool $sealed Проверяется запечатанная копия.
     * @return array Состояние SHA-1 и метаданные подтверждённого префикса.
     */
    private function verify_copy_point(string $path, array $state, int $offset, bool $sealed): array {
        $operation = 'copyzip';
        $point = $state['points'][$offset] ?? null;
        $tail = is_array($point) && is_string($point['tail'] ?? null) ? base64_decode($point['tail'], true) : false;
        if ($tail === false || strlen($tail) !== min($offset, self::COPY_TAIL_BYTES) ||
                ($point['offset'] ?? null) !== $offset || !is_string($point['hash'] ?? null)) {
            $this->fail('importworkspacemissing', $operation, 'copystate');
        }
        $stream = $this->open_file($path, 'rb', $operation);
        try {
            $stat = $this->file_stat($stream, $operation);
            if (($point['dev'] ?? null) !== $stat['dev'] || ($point['ino'] ?? null) !== $stat['ino']) {
                $this->fail('importworkspacemissing', $operation, 'artifactorigin');
            }
            if ($stat['size'] < $offset || ($sealed && $stat['size'] !== $offset)) {
                $this->fail('importworkspacemissing', $operation, 'prefixlength', limit: $offset, actual: $stat['size']);
            }
            if ($this->read_at($stream, $offset - strlen($tail), strlen($tail), $operation, 'copytail') !== $tail) {
                $this->fail('importworkspacemissing', $operation, 'origin');
            }
        } finally {
            fclose($stream);
        }
        if ($sealed && hash_final($this->restore_copy_hash($point['hash'])) !== $state['sourcehash']) {
            $this->fail('importworkspacemissing', $operation, 'origin');
        }
        return $point;
    }

    /**
     * Восстанавливает встроенное состояние SHA-1 из приватного файла задания.
     *
     * @param string $encoded Сериализация HashContext в base64.
     * @return \HashContext Контекст для продолжения хеширования.
     */
    private function restore_copy_hash(string $encoded): \HashContext {
        $data = base64_decode($encoded, true);
        if ($data === false) {
            $this->fail('importworkspacemissing', 'copyzip', 'copyhash');
        }
        try {
            $hash = @unserialize($data, ['allowed_classes' => [\HashContext::class], 'max_depth' => 4]);
        } catch (\Exception) {
            $hash = null;
        }
        if (!$hash instanceof \HashContext || $hash->__serialize()[0] !== 'sha1') {
            $this->fail('importworkspacemissing', 'copyzip', 'copyhash');
        }
        return $hash;
    }

    /**
     * Публикует контрольные точки после синхронизации копии, до подтверждения B.
     *
     * @param string $path Служебный файл копирования.
     * @param string $digest Хеш исходного файла Moodle.
     * @param int $size Размер исходного файла Moodle.
     * @param array|null $previous Точка, уже подтверждённая B.
     * @param array $next Новая точка на диске.
     * @param int $capacity Доступные байты нового служебного файла.
     * @param int $deadline Дедлайн операции.
     */
    private function write_copy_state(
        string $path,
        string $digest,
        int $size,
        ?array $previous,
        array $next,
        int $capacity,
        int $deadline,
    ): void {
        $operation = 'copyzip';
        $points = $previous === null ? [] : [$previous['offset'] => $previous];
        $points[$next['offset']] = $next;
        $state = ['version' => 1, 'sourcehash' => $digest, 'sourcesize' => $size, 'points' => $points];
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        $this->check_work_size(strlen($json), $capacity, $operation);
        $part = $path . '.part';
        $stream = $this->open_part($part, 0, $operation);
        try {
            $this->write_bytes($stream, $json, $operation);
            $this->sync_file($stream, strlen($json), $operation);
        } finally {
            $this->close_file($stream, $operation);
        }
        $this->check_deadline($deadline, $operation);
        if (!@rename($part, $path)) {
            $this->fail('importio', $operation, 'copystate');
        }
        $this->check_deadline($deadline, $operation);
    }

    /**
     * Переносит и хеширует только новую порцию из неизменяемого файла Moodle.
     *
     * @param \stored_file $archive Неизменяемый файл Moodle.
     * @param string $part Рабочая копия до запечатывания.
     * @param \HashContext $hash SHA-1 подтверждённого префикса.
     * @param array|null $previous Точка, уже подтверждённая B.
     * @param int $offset Подтверждённые байты рабочей копии.
     * @param int $size Ожидаемые байты исходного файла.
     * @param int $deadline Дедлайн операции.
     * @param int $reserve Минимальный остаток для следующего блока.
     * @return array Новая длина, контрольный хвост и состояние хеша.
     */
    private function copy_archive_slice(
        \stored_file $archive,
        string $part,
        \HashContext $hash,
        ?array $previous,
        int $offset,
        int $size,
        int $deadline,
        int $reserve,
    ): array {
        $operation = 'copyzip';
        $source = $this->open_archive_source($archive, $offset);
        $output = null;
        $tail = $previous === null ? '' : base64_decode($previous['tail'], true);
        try {
            $output = $this->open_part($part, $offset, $operation);
            $limit = $this->limit('maxsliceinputbytes', $operation);
            $end = $offset + min($size - $offset, $limit);
            for ($position = $offset; $position < $end; $position += strlen($bytes)) {
                if ($position !== $offset && $deadline - hrtime(true) < $reserve) {
                    break;
                }
                $bytes = @fread($source, min(self::BLOCK_BYTES, $end - $position));
                if ($bytes === false || $bytes === '') {
                    $this->fail('importio', $operation, 'sourceread');
                }
                $this->write_bytes($output, $bytes, $operation);
                hash_update($hash, $bytes);
                $tail = strlen($bytes) >= self::COPY_TAIL_BYTES ? substr($bytes, -self::COPY_TAIL_BYTES) :
                    substr($tail . $bytes, -self::COPY_TAIL_BYTES);
                $this->check_deadline($deadline, $operation);
            }
            if ($position === $size) {
                $this->verify_archive_source_size($source, $size);
            }
            $this->sync_file($output, $position, $operation);
            $stat = $this->file_stat($output, $operation);
        } finally {
            try {
                $this->close_file($source, $operation);
            } finally {
                if (is_resource($output)) {
                    $this->close_file($output, $operation);
                }
            }
        }
        return ['offset' => $position, 'dev' => $stat['dev'], 'ino' => $stat['ino'], 'hash' => base64_encode(serialize($hash)),
            'tail' => base64_encode($tail)];
    }

    /**
     * Открывает seekable-поток Moodle сразу в позиции продолжения.
     *
     * @param \stored_file $archive Исходный файл Moodle.
     * @param int $offset Подтверждённая позиция источника.
     * @return resource Поток исходного ZIP.
     */
    private function open_archive_source(\stored_file $archive, int $offset) {
        $operation = 'copyzip';
        try {
            $source = @$archive->get_content_file_handle();
        } catch (\file_exception) {
            $this->fail('importio', $operation, 'sourceopen');
        }
        if ($source === false) {
            $this->fail('importio', $operation, 'sourceopen');
        }
        if (!is_resource($source) || get_resource_type($source) !== 'stream') {
            $this->fail('importprofilelimit', $operation, 'sourcestream');
        }
        if (!stream_get_meta_data($source)['seekable']) {
            fclose($source);
            $this->fail('importprofilelimit', $operation, 'sourceseek');
        }
        if (@fseek($source, $offset) !== 0) {
            fclose($source);
            $this->fail('importio', $operation, 'sourceseek');
        }
        return $source;
    }

    /**
     * Сверяет EOF источника через размер локального файла или один байт потока.
     *
     * @param resource $source Поток Moodle в ожидаемой позиции EOF.
     * @param int $size Заявленный размер источника.
     */
    private function verify_archive_source_size($source, int $size): void {
        $operation = 'copyzip';
        $stat = @fstat($source);
        if ($stat !== false && ($stat['mode'] & self::FILE_TYPE) === self::REGULAR_FILE) {
            if ($stat['size'] !== $size) {
                $this->fail('importworkspacemissing', $operation, 'sourcesize', limit: $size, actual: $stat['size']);
            }
            return;
        }
        $byte = @fread($source, 1);
        if ($byte === false || ($byte === '' && !feof($source))) {
            $this->fail('importio', $operation, 'sourceread');
        }
        if ($byte !== '') {
            $this->fail('importworkspacemissing', $operation, 'sourcesize', limit: $size);
        }
    }

    /**
     * Читает признаки конца ZIP и проверяет границы центрального каталога перед libzip.
     *
     * @param resource $stream Рабочая копия ZIP.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи для диагностики извлечения.
     * @return array{entries:int,offset:int,end:int} Границы физического каталога.
     */
    private function central_directory($stream, string $operation, ?string $entryname = null): array {
        $size = $this->file_stat($stream, $operation, $entryname)['size'];
        if ($size < 22 || $size > self::ZIP_LIMIT) {
            $this->fail('badzip', $operation, 'archivesize', $entryname);
        }
        $tailoffset = max(0, $size - 65557);
        $tail = $this->read_zip_bytes($stream, $tailoffset, $size - $tailoffset, $operation, $entryname);
        $position = $this->eocd_position($tail, $operation, $entryname);
        $end = unpack('vdisk/vcentraldisk/vdiskentries/ventries/Vbytes/Voffset', $tail, $position + 4);
        $boundary = $tailoffset + $position;
        $end = $this->directory_end($stream, $end, $boundary, $operation, $entryname);
        if ($end['disk'] !== 0 || $end['centraldisk'] !== 0 || $end['diskentries'] !== $end['entries'] ||
                $end['offset'] < 0 || $end['bytes'] < 0 || $end['entries'] < 0 || $end['offset'] > $boundary ||
                $end['bytes'] !== $boundary - $end['offset'] || $end['entries'] > intdiv($end['bytes'], 46)) {
            $this->fail('badzip', $operation, 'directorybounds', $entryname);
        }
        $this->check_profile_value($end['entries'], 'maxentries', $operation, $entryname);
        $this->check_profile_value($end['bytes'], 'maxcentralbytes', $operation, $entryname);
        return ['entries' => $end['entries'], 'offset' => $end['offset'], 'end' => $boundary];
    }

    /**
     * Находит EOCD, комментарий которого заканчивается ровно на границе архива.
     *
     * @param string $tail Последние байты ZIP с максимальной длиной комментария.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     * @return int Положение EOCD в строке.
     */
    private function eocd_position(string $tail, string $operation, ?string $entryname): int {
        $length = strlen($tail);
        $search = -22;
        while (($position = strrpos($tail, "PK\x05\x06", $search)) !== false) {
            $comment = unpack('vlength', $tail, $position + 20)['length'];
            if ($comment === $length - $position - 22) {
                return $position;
            }
            if ($position === 0) {
                break;
            }
            $search = $position - $length - 1;
        }
        $this->fail('badzip', $operation, 'directoryend', $entryname);
    }

    /**
     * Подтверждает необязательный ZIP64 EOCD и согласованность двух окончаний каталога.
     *
     * @param resource $stream Поток рабочей копии.
     * @param array $end Поля классического EOCD.
     * @param int $boundary Начало EOCD, заменяется на начало ZIP64 EOCD при наличии.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     * @return array Поля записей, дисков и размеров центрального каталога.
     */
    private function directory_end($stream, array $end, int &$boundary, string $operation, ?string $entryname): array {
        $locator = $boundary < 20 ? '' : $this->read_zip_bytes($stream, $boundary - 20, 20, $operation, $entryname);
        $sentinels = ['disk' => 65535, 'centraldisk' => 65535, 'diskentries' => 65535, 'entries' => 65535,
            'bytes' => 4294967295, 'offset' => 4294967295];
        if (!str_starts_with($locator, "PK\x06\x07")) {
            foreach ($sentinels as $field => $sentinel) {
                if ($end[$field] === $sentinel) {
                    $this->fail('badzip', $operation, 'zip64locator', $entryname);
                }
            }
            return $end;
        }
        $location = unpack('Vdisk/Poffset/Vdisks', $locator, 4);
        $offset = $location['offset'];
        if ($location['disk'] !== 0 || $location['disks'] !== 1 || $offset < 0 || $offset > $boundary - 76) {
            $this->fail('badzip', $operation, 'zip64locator', $entryname);
        }
        $bytes = $this->read_zip_bytes($stream, $offset, 56, $operation, $entryname);
        $extended = unpack('Psize/vmade/vneeded/Vdisk/Vcentraldisk/Pdiskentries/Pentries/Pbytes/Poffset', $bytes, 4);
        if (!str_starts_with($bytes, "PK\x06\x06") || $extended['size'] !== $boundary - 32 - $offset) {
            $this->fail('badzip', $operation, 'zip64end', $entryname);
        }
        foreach ($sentinels as $field => $sentinel) {
            if ($end[$field] !== $sentinel && $end[$field] !== $extended[$field]) {
                $this->fail('badzip', $operation, 'zip64end', $entryname);
            }
        }
        $boundary = $offset;
        return $extended;
    }

    /**
     * Читает точный участок уже ограниченного файла без выделения памяти под содержимое ZIP.
     *
     * @param resource $stream Поток рабочей копии.
     * @param int $offset Начало участка.
     * @param int $length Число байтов.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     * @return string Байты запрошенного участка.
     */
    private function read_zip_bytes($stream, int $offset, int $length, string $operation, ?string $entryname): string {
        return $this->read_at($stream, $offset, $length, $operation, 'zipread', $entryname);
    }

    /**
     * Читает точное число байтов в проверенных границах служебного файла.
     *
     * @param resource $stream Рабочий поток.
     * @param int $offset Начало участка.
     * @param int $length Число байтов.
     * @param string $operation Фаза диагностики.
     * @param string $reason Машинная причина при временном сбое.
     * @param string|null $entryname Проверенное имя записи.
     * @return string Байты запрошенного участка.
     */
    private function read_at(
        $stream,
        int $offset,
        int $length,
        string $operation,
        string $reason,
        ?string $entryname = null,
    ): string {
        if ($length === 0) {
            return '';
        }
        if (@fseek($stream, $offset) !== 0) {
            $this->fail('importio', $operation, $reason, $entryname);
        }
        $bytes = @stream_get_contents($stream, $length);
        if ($bytes === false || strlen($bytes) !== $length) {
            $this->fail('importio', $operation, $reason, $entryname);
        }
        return $bytes;
    }

    /**
     * Проверяет одну физическую запись до нормализации имени libzip.
     *
     * @param resource $source Рабочая копия ZIP.
     * @param int $position Начало записи и выходная позиция следующей.
     * @param int $boundary Граница области локальных заголовков и данных.
     * @param int $end Конец центрального каталога.
     * @param int $index Физический индекс записи.
     * @return CatalogEntry Метаданные записи.
     */
    private function raw_entry($source, int &$position, int $boundary, int $end, int $index): array {
        $operation = 'zipindex';
        if ($end - $position < 46) {
            $this->fail('badzip', $operation, 'directoryrecord');
        }
        $bytes = $this->read_zip_bytes($source, $position, 46, $operation, null);
        if (!str_starts_with($bytes, "PK\x01\x02")) {
            $this->fail('badzip', $operation, 'directoryrecord');
        }
        $header = unpack(
            'vflags/vmethod/vtime/vdate/Vcrc/Vpacked/Vsize/vnamelen/vextralen/vcommentlen/vdisk/vinternal/Vattrs/Voffset',
            $bytes,
            8,
        );
        $start = $position + 46;
        $extras = $start + $header['namelen'];
        $position = $extras + $header['extralen'] + $header['commentlen'];
        if ($position > $end) {
            $this->fail('badzip', $operation, 'directoryrecord');
        }
        if ($header['namelen'] > 255) {
            $this->fail('zipentryname', $operation, 'name');
        }
        $name = $this->read_zip_bytes($source, $start, $header['namelen'], $operation, null);
        if (!$this->valid_entry_name($name)) {
            $this->fail('zipentryname', $operation, 'name');
        }
        if (($header['flags'] & 0x2041) !== 0) {
            $this->fail('badzip', $operation, 'encryption', $name);
        }
        $header = $this->entry_extra_fields(
            $this->read_zip_bytes($source, $extras, $header['extralen'], $operation, $name),
            $header,
            $name,
        );
        if ($header['disk'] !== 0 || $header['offset'] < 0 || $header['offset'] > $boundary - 30 ||
                $header['packed'] < 0 || $header['packed'] > $boundary - $header['offset'] - 30 || $header['size'] < 0) {
            $this->fail('badzip', $operation, 'entrybounds', $name);
        }
        $entry = ['index' => $index, 'name' => $name, 'size' => $header['size'], 'comp_size' => $header['packed'],
            'crc' => $header['crc'], 'comp_method' => $header['method']];
        $this->check_entry_limits($entry, $operation);
        return $entry;
    }

    /**
     * Проверяет дополнительные поля и разрешает значения ZIP64 по их битовым признакам.
     *
     * @param string $extras Сырые дополнительные поля записи.
     * @param array $header Поля центрального заголовка.
     * @param string $name Проверенное имя записи.
     * @return array Разрешённые поля заголовка.
     */
    private function entry_extra_fields(string $extras, array $header, string $name): array {
        $zip64 = null;
        $bytes = strlen($extras);
        for ($offset = 0; $offset < $bytes;) {
            if ($bytes - $offset < 4) {
                $this->fail('badzip', 'zipindex', 'entryextra', $name);
            }
            $field = unpack('vid/vlength', $extras, $offset);
            $offset += 4;
            if ($field['length'] > $bytes - $offset) {
                $this->fail('badzip', 'zipindex', 'entryextra', $name);
            }
            if ($field['id'] === 0x7075) {
                $this->fail('zipentryname', 'zipindex', 'alternatename', $name);
            }
            if ($field['id'] === 1) {
                if ($zip64 !== null) {
                    $this->fail('badzip', 'zipindex', 'entryzip64', $name);
                }
                $zip64 = substr($extras, $offset, $field['length']);
            }
            $offset += $field['length'];
        }
        return $this->entry_zip64($header, $zip64, $name);
    }

    /**
     * Подставляет значения ZIP64, которые запрашивает обычный центральный заголовок.
     *
     * @param array $header Поля центрального заголовка.
     * @param string|null $zip64 Содержимое дополнительного поля ZIP64.
     * @param string $name Проверенное имя записи.
     * @return array Разрешённые поля заголовка.
     */
    private function entry_zip64(array $header, ?string $zip64, string $name): array {
        $offset = 0;
        foreach (['size', 'packed', 'offset', 'disk'] as $field) {
            $disk = $field === 'disk';
            if ($header[$field] !== ($disk ? 65535 : 4294967295)) {
                continue;
            }
            $length = $disk ? 4 : 8;
            if ($zip64 === null || strlen($zip64) - $offset < $length) {
                $this->fail('badzip', 'zipindex', 'entryzip64', $name);
            }
            $header[$field] = unpack($disk ? 'Vvalue' : 'Pvalue', $zip64, $offset)['value'];
            $offset += $length;
        }
        return $header;
    }

    /**
     * Открывает только предварительно ограниченный ZIP и проверяет число физических записей.
     *
     * @param string $path Рабочая копия ZIP.
     * @param int $count Подтверждённое число записей из EOCD.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи при извлечении.
     * @return ZipArchive Архив, открытый на чтение.
     */
    private function open_zip(string $path, int $count, string $operation, ?string $entryname = null): ZipArchive {
        $zip = new ZipArchive();
        $result = @$zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS);
        if ($result !== true) {
            if ($result === false || $this->zip_io_error($result)) {
                $this->fail('importio', $operation, 'zipopen', $entryname);
            }
            $this->fail('badzip', $operation, 'zipstructure', $entryname);
        }
        if ($zip->numFiles !== $count) {
            $this->close_zip($zip, $operation, $entryname);
            $this->fail('badzip', $operation, 'entrycount', $entryname);
        }
        return $zip;
    }

    /**
     * Определяет временные ошибки открытия, позиционирования и чтения libzip.
     *
     * @param int $status Код libzip.
     * @return bool Локальная ошибка ввода-вывода.
     */
    private function zip_io_error(int $status): bool {
        return in_array($status, [ZipArchive::ER_OPEN, ZipArchive::ER_SEEK, ZipArchive::ER_READ, ZipArchive::ER_CLOSE], true);
    }

    /**
     * Закрывает архив целиком до запечатывания результата.
     *
     * @param ZipArchive $zip Открытая рабочая копия.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     */
    private function close_zip(ZipArchive $zip, string $operation, ?string $entryname = null): void {
        if (!@$zip->close()) {
            $this->fail('importio', $operation, 'zipclose', $entryname);
        }
    }

    /**
     * Сверяет физический индекс с метаданными libzip и типом файлового объекта.
     *
     * @param ZipArchive $zip Открытая рабочая копия.
     * @param CatalogEntry $entry Метаданные из сырых байтов или запечатанного индекса.
     * @param string $operation Фаза диагностики.
     */
    private function verify_zip_entry(ZipArchive $zip, array $entry, string $operation): void {
        $index = $entry['index'];
        $name = $entry['name'];
        $stat = $zip->statIndex($index);
        if ($stat === false && $this->zip_io_error($zip->status)) {
            $this->fail('importio', $operation, 'entrystat', $name);
        }
        $rawname = $zip->getNameIndex($index, ZipArchive::FL_ENC_RAW);
        if ($rawname === false && $this->zip_io_error($zip->status)) {
            $this->fail('importio', $operation, 'entryname', $name);
        }
        if ($stat === false || $rawname !== $name || $stat['name'] !== $name) {
            $this->fail('zipentryname', $operation, 'entryencoding', $name);
        }
        if ($operation === 'zipindex') {
            $this->verify_unique_zip_name($zip, $index, $name);
        }
        $error = $operation === 'zipindex' ? 'badzip' : 'importworkspacemissing';
        foreach (['size', 'comp_size', 'crc', 'comp_method'] as $field) {
            if ($stat[$field] !== $entry[$field]) {
                $this->fail($error, $operation, 'entrymetadata', $name);
            }
        }
        if (($stat['encryption_method'] ?? ZipArchive::EM_NONE) !== ZipArchive::EM_NONE) {
            $this->fail('badzip', $operation, 'encryption', $name);
        }
        if (!$zip->getExternalAttributesIndex($index, $system, $attributes)) {
            $error = $this->zip_io_error($zip->status) ? 'importio' : $error;
            $this->fail($error, $operation, 'entryattributes', $name);
        }
        $type = ($attributes >> 16) & self::FILE_TYPE;
        if (($attributes & 0x18) !== 0 ||
                (in_array($system, [ZipArchive::OPSYS_UNIX, ZipArchive::OPSYS_OS_X], true) &&
                    $type !== 0 && $type !== self::REGULAR_FILE)) {
            $this->fail('zipentryname', $operation, 'entrytype', $name);
        }
    }

    /**
     * Сверяет точный индекс имени через уже построенную libzip таблицу имён.
     *
     * @param ZipArchive $zip Проверенная структура ZIP.
     * @param int $index Физический индекс записи.
     * @param string $name Проверенное ASCII-имя записи.
     */
    private function verify_unique_zip_name(ZipArchive $zip, int $index, string $name): void {
        // Имя проверено как ASCII, поэтому штатный поиск libzip точен и использует индекс имён.
        $located = $zip->locateName($name);
        if ($located === false) {
            $error = $this->zip_io_error($zip->status) ? 'importio' : 'badzip';
            $this->fail($error, 'zipindex', 'entrylookup', $name);
        }
        if ($located !== $index) {
            $this->fail('zipentryduplicate', 'zipindex', 'duplicate', $name,
                firstindex: min($located, $index), secondindex: max($located, $index));
        }
    }

    /**
     * Проверяет размеры и рабочий метод сжатия отдельной записи.
     *
     * @param CatalogEntry $entry Метаданные записи.
     * @param string $operation Фаза диагностики.
     */
    private function check_entry_limits(array $entry, string $operation): void {
        $name = $entry['name'];
        $this->check_profile_value($entry['size'], 'maxentrybytes', $operation, $name);
        if ($name === 'manifest.json') {
            $this->check_profile_value($entry['size'], 'maxmanifestbytes', $operation, $name);
        }
        $this->check_profile_value($entry['comp_size'], 'maxpackedentrybytes', $operation, $name);
        $methods = $this->profile['compressionmethods'] ?? null;
        if (!is_array($methods)) {
            $this->fail('importprofilelimit', $operation, 'compressionmethods', $name);
        }
        if (!in_array($entry['comp_method'], $methods, true)) {
            $this->fail('badzip', $operation, 'compression', $name);
        }
    }

    /**
     * Возвращает конечную точку запечатанного каталога после сверки входных офсетов.
     *
     * @param string $path Запечатанный каталог.
     * @param string $statepath Журнал физических границ записей.
     * @param array $sourceid Метаданные открытого ZIP.
     * @param array $directory Границы центрального каталога.
     * @param int $index Входной физический индекс.
     * @param int $offset Входная длина подтверждённого каталога.
     * @return int Длина запечатанного каталога.
     */
    private function replay_sealed_catalog(
        string $path,
        string $statepath,
        array $sourceid,
        array $directory,
        int $index,
        int $offset,
    ): int {
        $operation = 'zipindex';
        $count = $directory['entries'];
        $size = $this->catalog_prefix($path, $statepath, $sourceid, $directory, $count, null)['offset'];
        if ($index === $count && $offset !== $size) {
            $this->fail('importworkspacemissing', $operation, 'cursor');
        }
        if ($index > 0 && $index !== $count) {
            $this->catalog_prefix($path, $statepath, $sourceid, $directory, $index, $offset);
        }
        return $size;
    }

    /**
     * Сверяет два соседних указателя журнала и последнюю подтверждённую строку.
     *
     * @param string $path Частичный или запечатанный каталог.
     * @param string $statepath Журнал физических границ записей.
     * @param array $sourceid Метаданные открытого ZIP.
     * @param array $directory Границы центрального каталога.
     * @param int $index Число подтверждённых записей.
     * @param int|null $offset Ожидаемая длина префикса, null означает полностью запечатанный файл.
     * @return array Состояние после последней подтверждённой строки.
     */
    private function catalog_prefix(
        string $path,
        string $statepath,
        array $sourceid,
        array $directory,
        int $index,
        ?int $offset,
    ): array {
        $operation = 'zipindex';
        $output = $this->open_file($path, 'rb', $operation);
        $state = null;
        try {
            $state = $this->open_file($statepath, 'rb', $operation);
            $outputstat = $this->file_stat($output, $operation);
            $statesize = $this->file_stat($state, $operation)['size'];
            $expectedsize = self::INDEX_STATE_HEADER_BYTES + $index * self::INDEX_STATE_RECORD_BYTES;
            if ($statesize < $expectedsize || ($offset === null && $statesize !== $expectedsize)) {
                $this->fail('importworkspacemissing', $operation, 'catalogstate');
            }
            $header = $this->read_at($state, 0, self::INDEX_STATE_HEADER_BYTES, $operation, 'catalogstate');
            if ($header !== $this->catalog_state_header($sourceid, $outputstat)) {
                $this->fail('importworkspacemissing', $operation, 'artifactorigin');
            }
            $point = $this->read_catalog_point($state, $index);
            $previous = $index > 1 ? $this->read_catalog_point($state, $index - 1)['offset'] : 0;
            $this->verify_catalog_point($output, $outputstat['size'], $directory, $point, $previous, $offset);
            return $point;
        } finally {
            if (is_resource($state)) {
                fclose($state);
            }
            fclose($output);
        }
    }

    /**
     * Сверяет длину префикса, рабочие счётчики и байты его последней строки.
     *
     * @param resource $output Поток каталога.
     * @param int $size Фактический размер каталога.
     * @param array $directory Границы центрального каталога.
     * @param array $point Точка из журнала.
     * @param int $previous Начало последней строки.
     * @param int|null $offset Ожидаемая длина или null для полного файла.
     */
    private function verify_catalog_point($output, int $size, array $directory, array $point, int $previous, ?int $offset): void {
        $operation = 'zipindex';
        $end = $point['offset'];
        if ($end !== ($offset ?? $size) || $end > $size || $previous < 0 || $end <= $previous ||
                $end - $previous > self::CATALOG_LINE_BYTES || $point['position'] <= $directory['offset'] ||
                $point['position'] > $directory['end'] || $point['packed'] < 0 || $point['packed'] > $directory['offset'] ||
                $point['inflated'] < 0 || $point['inflated'] > $this->limit('maxinflatedbytes', $operation) ||
                $point['manifest'] > 1 || ($offset === null && ($point['position'] !== $directory['end'] || !$point['manifest']))) {
            $this->fail('importworkspacemissing', $operation, 'cataloglength');
        }
        $line = $this->read_at($output, $previous, $end - $previous, $operation, 'catalogline');
        if (!str_ends_with($line, "\n") || !hash_equals($point['hash'], hash('sha256', $line, true))) {
            $this->fail('importworkspacemissing', $operation, 'catalogline');
        }
    }

    /**
     * Строит заголовок журнала с версией и идентичностью обоих открытых файлов.
     *
     * @param array $source Метаданные открытого ZIP.
     * @param array $output Метаданные открытого индекса.
     * @return string Заголовок фиксированной длины.
     */
    private function catalog_state_header(array $source, array $output): string {
        return 'SLI1' . pack(
            'PPPPPPP', $source['dev'], $source['ino'], $source['size'], $source['mtime'], $source['ctime'],
            $output['dev'], $output['ino'],
        );
    }

    /**
     * Читает запись журнала напрямую по номеру подтверждаемой строки.
     *
     * @param resource $state Журнал физических границ.
     * @param int $index Число подтверждённых строк.
     * @return array Офсеты, накопленные размеры, флаг манифеста и контрольная сумма строки.
     */
    private function read_catalog_point($state, int $index): array {
        $position = self::INDEX_STATE_HEADER_BYTES + ($index - 1) * self::INDEX_STATE_RECORD_BYTES;
        $bytes = $this->read_at($state, $position, self::INDEX_STATE_RECORD_BYTES, 'zipindex', 'catalogstate');
        return unpack('Pposition/Poffset/Pinflated/Ppacked/Cmanifest/a32hash', $bytes);
    }

    /**
     * Продолжает индекс с подтверждённой границы и синхронизирует данные и журнал.
     *
     * @param resource $source Рабочая копия ZIP для чтения сырых записей.
     * @param ZipArchive $zip ZIP с проверенной libzip структурой.
     * @param array $directory Границы центрального каталога.
     * @param array $sourceid Метаданные открытого ZIP.
     * @param Cursor $cursor Подтверждённая позиция индекса.
     * @param int $deadline Дедлайн операции.
     * @param int $reserve Минимальный остаток для следующей записи.
     * @return Checkpoint Подтверждаемая точка и исход порции.
     */
    private function index_catalog_slice(
        $source,
        ZipArchive $zip,
        array $directory,
        array $sourceid,
        array $cursor,
        int $deadline,
        int $reserve,
    ): array {
        $operation = 'zipindex';
        $part = $this->workdir . '/zip-index.ndjson.part';
        $statepath = $this->workdir . '/checkpoint/zip-index.bin';
        $index = $cursor['inputoffset'];
        $offset = $cursor['outputoffset'];
        $initial = ['position' => $directory['offset'], 'offset' => 0, 'inflated' => 0, 'packed' => 0, 'manifest' => 0];
        $point = $index === 0 ? $initial : $this->catalog_prefix($part, $statepath, $sourceid, $directory, $index, $offset);
        $capacity = $this->work_capacity($part, $deadline, $operation, sidecar: $statepath);
        $statesize = self::INDEX_STATE_HEADER_BYTES + $index * self::INDEX_STATE_RECORD_BYTES;
        $this->check_work_size($offset + $statesize, $capacity, $operation);
        $stateoffset = $index === 0 ? 0 : $statesize;
        $output = $this->open_part($part, $offset, $operation);
        $state = null;
        try {
            $state = $this->open_part($statepath, $stateoffset, $operation);
            if ($index === 0) {
                $header = $this->catalog_state_header($sourceid, $this->file_stat($output, $operation));
                $this->write_bytes($state, $header, $operation);
            }
            [$index, $point] = $this->write_catalog_slice(
                $source, $zip, $output, $state, $directory, $index, $point, $capacity, $deadline, $reserve,
            );
            $done = $index === $directory['entries'];
            if ($done) {
                $this->check_catalog_end($directory, $point);
            }
            $this->sync_file($output, $point['offset'], $operation);
            $this->sync_file($state, self::INDEX_STATE_HEADER_BYTES + $index * self::INDEX_STATE_RECORD_BYTES, $operation);
        } finally {
            try {
                $this->close_file($output, $operation);
            } finally {
                if (is_resource($state)) {
                    $this->close_file($state, $operation);
                }
            }
        }
        return $this->checkpoint($cursor, $done ? 'done' : 'advanced', $index, $point['offset'], 'catalog');
    }

    /**
     * Записывает полные строки и новые контрольные точки в пределах квот порции.
     *
     * @param resource $source Рабочая копия ZIP.
     * @param ZipArchive $zip Открытая рабочая копия.
     * @param resource $output Поток каталога.
     * @param resource $state Журнал физических границ.
     * @param array $directory Границы центрального каталога.
     * @param int $index Следующая запись.
     * @param array $point Состояние после последней подтверждённой записи.
     * @param int $capacity Доступные байты каталога и журнала.
     * @param int $deadline Дедлайн операции.
     * @param int $reserve Минимальный остаток для следующей записи.
     * @return array{int,array} Следующий индекс и соответствующая точка журнала.
     */
    private function write_catalog_slice(
        $source,
        ZipArchive $zip,
        $output,
        $state,
        array $directory,
        int $index,
        array $point,
        int $capacity,
        int $deadline,
        int $reserve,
    ): array {
        $operation = 'zipindex';
        $end = $index + min($directory['entries'] - $index, $this->limit('maxslicerecords', $operation));
        $bytes = $this->limit('maxslicerecordbytes', $operation);
        $initial = $point['offset'];
        for (; $index < $end; $index++) {
            if ($point['offset'] !== $initial && $deadline - hrtime(true) < $reserve) {
                break;
            }
            $position = $point['position'];
            $entry = $this->raw_entry($source, $position, $directory['offset'], $directory['end'], $index);
            $line = json_encode($entry, JSON_THROW_ON_ERROR) . "\n";
            $length = strlen($line);
            if ($length > $bytes) {
                $this->fail('importprofilelimit', $operation, 'maxslicerecordbytes', $entry['name'], $bytes, $length);
            }
            if ($length > $bytes - ($point['offset'] - $initial)) {
                break;
            }
            $this->verify_zip_entry($zip, $entry, $operation);
            $point = $this->next_catalog_point($point, $entry, $position, $line, $directory['offset']);
            $size = $point['offset'] + self::INDEX_STATE_HEADER_BYTES + ($index + 1) * self::INDEX_STATE_RECORD_BYTES;
            $this->check_work_size($size, $capacity, $operation, $entry['name']);
            $this->write_bytes($output, $line, $operation, $entry['name']);
            $packed = pack(
                'PPPPCa32', $position, $point['offset'], $point['inflated'], $point['packed'], $point['manifest'], $point['hash'],
            );
            $this->write_bytes($state, $packed, $operation, $entry['name']);
        }
        return [$index, $point];
    }

    /**
     * Обновляет накопленные размеры и сверяет суммарные пределы ZIP.
     *
     * @param array $point Предыдущая запись журнала.
     * @param CatalogEntry $entry Текущая проверенная запись ZIP.
     * @param int $position Начало следующей физической записи.
     * @param string $line Строка каталога для текущей записи.
     * @param int $boundary Граница области локальных заголовков и данных.
     * @return array Следующая запись журнала.
     */
    private function next_catalog_point(array $point, array $entry, int $position, string $line, int $boundary): array {
        $operation = 'zipindex';
        $name = $entry['name'];
        $limit = $this->limit('maxinflatedbytes', $operation);
        if ($entry['size'] > $limit - $point['inflated']) {
            $actual = $entry['size'] <= PHP_INT_MAX - $point['inflated'] ? $point['inflated'] + $entry['size'] : null;
            $this->fail('importprofilelimit', $operation, 'maxinflatedbytes', $name, $limit, $actual);
        }
        $packed = $point['packed'] + $entry['comp_size'];
        if ($packed > $boundary) {
            $this->fail('badzip', $operation, 'packedbounds', $name);
        }
        return ['position' => $position, 'offset' => $point['offset'] + strlen($line),
            'inflated' => $point['inflated'] + $entry['size'], 'packed' => $packed,
            'manifest' => $name === 'manifest.json' ? 1 : $point['manifest'], 'hash' => hash('sha256', $line, true)];
    }

    /**
     * Разрешает seal только после проверки всего каталога и наличия манифеста.
     *
     * @param array $directory Границы центрального каталога.
     * @param array $point Конечная точка журнала.
     */
    private function check_catalog_end(array $directory, array $point): void {
        if ($point['position'] !== $directory['end']) {
            $this->fail('badzip', 'zipindex', 'directorycontents');
        }
        if (!$point['manifest']) {
            $this->fail('zipentrymissing', 'zipindex', 'manifest', 'manifest.json');
        }
    }

    /**
     * Ищет запись в полном запечатанном каталоге.
     *
     * @param string $entryname Проверенное имя записи.
     * @param int $count Число записей, подтверждённое EOCD.
     * @param int $deadline Дедлайн операции.
     * @param string $operation Фаза диагностики.
     * @return CatalogEntry Точные метаданные нужной записи.
     */
    private function find_catalog_entry(string $entryname, int $count, int $deadline, string $operation): array {
        $stream = $this->open_file($this->workdir . '/zip-index.ndjson', 'rb', $operation, $entryname);
        $match = null;
        try {
            for ($index = 0; $index < $count; $index++) {
                $this->check_deadline($deadline, $operation, $entryname);
                $entry = $this->read_catalog_line($stream, $index, $operation);
                if ($entry['name'] === $entryname) {
                    if ($match !== null) {
                        $this->fail('importworkspacemissing', $operation, 'catalogduplicate', $entryname);
                    }
                    $match = $entry;
                }
            }
            $size = $this->file_stat($stream, $operation, $entryname)['size'];
            if ($this->file_position($stream, $operation, $entryname) !== $size) {
                $this->fail('importworkspacemissing', $operation, 'cataloglength', $entryname);
            }
        } finally {
            fclose($stream);
        }
        if ($match === null) {
            $this->fail('zipentrymissing', $operation, 'entrymissing', $entryname);
        }
        $this->check_entry_limits($match, $operation);
        return $match;
    }

    /**
     * Читает только полную и ограниченную строку служебного индекса.
     *
     * @param resource $stream Поток каталога.
     * @param int $index Ожидаемый физический индекс.
     * @param string $operation Фаза диагностики.
     * @return CatalogEntry Запись индекса.
     */
    private function read_catalog_line($stream, int $index, string $operation): array {
        $line = @fgets($stream, self::CATALOG_LINE_BYTES + 1);
        if ($line === false || !str_ends_with($line, "\n")) {
            if (($line === false || strlen($line) < self::CATALOG_LINE_BYTES) &&
                    (!feof($stream) || $this->file_position($stream, $operation) < $this->file_stat($stream, $operation)['size'])) {
                $this->fail('importio', $operation, 'catalogread');
            }
            $this->fail('importworkspacemissing', $operation, 'catalogline');
        }
        $entry = json_decode($line, true, 2);
        if (!is_array($entry) || array_keys($entry) !== ['index', 'name', 'size', 'comp_size', 'crc', 'comp_method'] ||
                $entry['index'] !== $index || !is_string($entry['name']) || !$this->valid_entry_name($entry['name'])) {
            $this->fail('importworkspacemissing', $operation, 'catalogline');
        }
        foreach (['size', 'comp_size', 'crc', 'comp_method'] as $field) {
            if (!is_int($entry[$field]) || $entry[$field] < 0) {
                $this->fail('importworkspacemissing', $operation, 'catalogline', $entry['name']);
            }
        }
        return $entry;
    }

    /**
     * Строит локатор записи из фиксированных имён и физического индекса.
     *
     * @param CatalogEntry $entry Запись каталога.
     * @param string $operation Фаза диагностики.
     * @return string Канонический путь результата.
     */
    private function extraction_path(array $entry, string $operation): string {
        if ($entry['name'] === 'manifest.json') {
            return $this->workdir . '/manifest.json';
        }
        $lessons = $this->workdir . '/lessons';
        $this->ensure_directory($lessons, $operation, $entry['name']);
        $lesson = $lessons . '/' . $entry['index'];
        $this->ensure_directory($lesson, $operation, $entry['name']);
        return $lesson . '/lesson.json';
    }

    /**
     * Переносит распакованные байты в частичный файл с проверкой длины и CRC.
     *
     * @param ZipArchive $zip Открытая рабочая копия.
     * @param CatalogEntry $entry Проверенная запись.
     * @param string $part Путь частичного результата.
     * @param int $deadline Дедлайн операции.
     * @param string $operation Фаза диагностики.
     */
    private function extract_entry(ZipArchive $zip, array $entry, string $part, int $deadline, string $operation): void {
        $name = $entry['name'];
        $this->check_work_size($entry['size'], $this->work_capacity($part, $deadline, $operation, $name), $operation, $name);
        $input = @$zip->getStreamIndex($entry['index']);
        if ($input === false) {
            $error = $this->zip_io_error($zip->status) ? 'importio' : 'zipentrycorrupt';
            $this->fail($error, $operation, 'entryopen', $name);
        }
        $output = null;
        try {
            $output = $this->open_part($part, 0, $operation, $name);
            $hash = hash_init('crc32b');
            $size = $this->stream_entry($input, $output, $hash, $entry, $deadline, $operation);
            if ($size !== $entry['size'] || hash_final($hash) !== sprintf('%08x', $entry['crc'])) {
                $this->fail('zipentrycorrupt', $operation, 'crcorsize', $name);
            }
            $this->close_file($input, $operation, $name);
            $this->sync_file($output, $size, $operation, $name);
        } finally {
            if (is_resource($input)) {
                @fclose($input);
            }
            if (is_resource($output) && !@fclose($output)) {
                $this->fail('importio', $operation, 'close', $name);
            }
        }
    }

    /**
     * Читает не более заявленной длины и одного байта проверки EOF.
     *
     * @param resource $input Поток распакованной записи.
     * @param resource $output Поток частичного результата.
     * @param \HashContext $hash Контекст CRC записи.
     * @param CatalogEntry $entry Проверенная запись.
     * @param int $deadline Дедлайн операции.
     * @param string $operation Фаза диагностики.
     * @return int Фактически записанные байты.
     */
    private function stream_entry($input, $output, \HashContext $hash, array $entry, int $deadline, string $operation): int {
        $size = 0;
        $warning = null;
        // PHP передаёт ошибку zip_file_t только текстом E_WARNING, без ZipArchive::status.
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            if (!str_contains($message, 'Zip stream error: ')) {
                return false;
            }
            $ioerror = preg_match("/Zip stream error: (?:Read error|Seek error|Can't open file|Close error)(?::|$)/D", $message);
            $warning = $ioerror === 1 ? 'importio' : 'zipentrycorrupt';
            return true;
        }, E_WARNING);
        try {
            while (!feof($input)) {
                $this->check_deadline($deadline, $operation, $entry['name']);
                $bytes = @fread($input, min(self::BLOCK_BYTES, $entry['size'] - $size + 1));
                if ($warning !== null || $bytes === false || ($bytes === '' && !feof($input))) {
                    $this->fail($warning ?? 'importio', $operation, 'entryread', $entry['name']);
                }
                $size += strlen($bytes);
                if ($size > $entry['size']) {
                    $this->fail('zipentrycorrupt', $operation, 'entrysize', $entry['name'], $entry['size'], $size);
                }
                hash_update($hash, $bytes);
                $this->write_bytes($output, $bytes, $operation, $entry['name']);
            }
        } finally {
            restore_error_handler();
        }
        return $size;
    }

    /**
     * Проверяет длину и CRC запечатанной записи перед повторным использованием.
     *
     * @param string $path Проверяемый файл spool.
     * @param int $size Подтверждённая длина.
     * @param string $method Метод вычисления контрольной суммы.
     * @param string $digest Ожидаемая контрольная сумма.
     * @param int $deadline Дедлайн операции.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     */
    private function verify_file(
        string $path,
        int $size,
        string $method,
        string $digest,
        int $deadline,
        string $operation,
        ?string $entryname = null,
    ): void {
        $stream = $this->open_file($path, 'rb', $operation, $entryname);
        try {
            if ($this->file_stat($stream, $operation, $entryname)['size'] !== $size) {
                $this->fail('importworkspacemissing', $operation, 'length', $entryname, $size);
            }
            $hash = hash_init($method);
            $remaining = $size;
            while ($remaining > 0) {
                $this->check_deadline($deadline, $operation, $entryname);
                $bytes = @fread($stream, min(self::BLOCK_BYTES, $remaining));
                if ($bytes === false || $bytes === '') {
                    $this->fail('importio', $operation, 'read', $entryname);
                }
                hash_update($hash, $bytes);
                $remaining -= strlen($bytes);
            }
            if (hash_final($hash) !== $digest) {
                $this->fail('importworkspacemissing', $operation, 'origin', $entryname);
            }
        } finally {
            fclose($stream);
        }
        $this->check_deadline($deadline, $operation, $entryname);
    }

    /**
     * Сверяет путь от корня файловой системы до каталога задания, не следуя ссылкам.
     *
     * @param string $operation Фаза диагностики.
     * @return array|null Lstat каталога задания или отсутствие части пути.
     */
    private function workspace_stat(string $operation): ?array {
        $path = '';
        foreach (explode('/', substr($this->workdir, 1)) as $segment) {
            $path .= '/' . $segment;
            $stat = $this->path_stat($path);
            if ($stat === null) {
                return null;
            }
            if ($path !== $this->workdir) {
                if (($stat['mode'] & self::FILE_TYPE) !== self::DIRECTORY) {
                    $this->fail('importworkspacemissing', $operation, 'workspacepath');
                }
                if (!is_executable($path)) {
                    $this->fail('importio', $operation, 'workspaceaccess');
                }
            }
        }
        return $stat;
    }

    /**
     * Требует существующий рабочий каталог при операциях чтения и записи.
     *
     * @param string $operation Фаза диагностики.
     */
    private function require_workspace(string $operation): void {
        $stat = $this->workspace_stat($operation);
        if ($stat === null || ($stat['mode'] & self::FILE_TYPE) !== self::DIRECTORY) {
            $this->fail('importworkspacemissing', $operation, 'workspacepath');
        }
        if (!is_executable($this->workdir)) {
            $this->fail('importio', $operation, 'workspaceaccess');
        }
    }

    /**
     * Проверяет приватный каталог контрольных файлов без перехода по ссылкам.
     *
     * @param string $operation Фаза диагностики.
     * @param bool $create Допустимо создать подкаталог на нулевой контрольной точке.
     */
    private function require_checkpoint_directory(string $operation, bool $create): void {
        $path = $this->workdir . '/checkpoint';
        $stat = $this->path_stat($path);
        if ($stat === null && $create) {
            if (!@mkdir($path, 0700)) {
                $this->fail('importio', $operation, 'mkdir');
            }
            return;
        }
        if ($stat === null || ($stat['mode'] & self::FILE_TYPE) !== self::DIRECTORY) {
            $this->fail('importworkspacemissing', $operation, 'checkpointpath');
        }
        if (!is_executable($path)) {
            $this->fail('importio', $operation, 'workspaceaccess');
        }
    }

    /**
     * Проверяет или создаёт родительский каталог канонического файла урока.
     *
     * @param string $path Локатор из фиксированной части и физического индекса.
     * @param string $operation Фаза диагностики.
     * @param string $entryname Проверенное имя записи.
     */
    private function ensure_directory(string $path, string $operation, string $entryname): void {
        $stat = $this->path_stat($path);
        if ($stat === null) {
            if (!@mkdir($path, 0700)) {
                $this->fail('importio', $operation, 'mkdir', $entryname);
            }
            return;
        }
        if (($stat['mode'] & self::FILE_TYPE) !== self::DIRECTORY) {
            $this->fail('importworkspacemissing', $operation, 'entrypath', $entryname);
        }
    }

    /**
     * Обходит известные уровни рабочей области от содержимого к родительскому каталогу.
     *
     * @param string $path Путь к текущему объекту.
     * @param string $level Тип известного уровня.
     * @param array $stat Тип и метаданные текущего объекта.
     * @param string $operation Фаза диагностики.
     * @param int $deadline Граница работы обхода.
     * @return \Generator<string,array> Объекты и результат lstat без обхода символических ссылок.
     */
    private function workspace_items(string $path, string $level, array $stat, string $operation, int $deadline): \Generator {
        if (hrtime(true) >= $deadline) {
            return;
        }
        if (($stat['mode'] & self::FILE_TYPE) === self::DIRECTORY && $level !== 'unknown') {
            $directory = @opendir($path);
            if ($directory === false) {
                $this->fail('importio', $operation, 'workspaceopen');
            }
            try {
                while (hrtime(true) < $deadline && ($name = readdir($directory)) !== false) {
                    if ($name === '.' || $name === '..') {
                        continue;
                    }
                    $child = $path . '/' . $name;
                    $childstat = $this->path_stat($child);
                    if ($childstat === null) {
                        $this->fail('importio', $operation, 'workspacestat');
                    }
                    $childlevel = $this->workspace_level($level, $name);
                    yield from $this->workspace_items($child, $childlevel, $childstat, $operation, $deadline);
                }
                if (hrtime(true) >= $deadline) {
                    return;
                }
            } finally {
                closedir($directory);
            }
        }
        yield $path => $stat;
    }

    /**
     * Разрешает только предусмотренную раскладку вложенных каталогов.
     *
     * @param string $level Тип родительского уровня.
     * @param string $name Имя, полученное от readdir.
     * @return string Тип дочернего уровня.
     */
    private function workspace_level(string $level, string $name): string {
        if ($level === 'root' && in_array($name, ['lessons', 'assets', 'checkpoint'], true)) {
            return $name;
        }
        if ($level === 'lessons' && preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $name) === 1) {
            return 'lesson';
        }
        return 'unknown';
    }

    /**
     * Вычисляет доступную квоту текущего файла с учётом остальной рабочей области.
     *
     * @param string $output Локатор файла, размер которого проверяется отдельно.
     * @param int $deadline Дедлайн операции.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     * @param string|null $sidecar Второй изменяемый файл, учтённый вместе с выводом.
     * @return int Доступные байты для изменяемых файлов.
     */
    private function work_capacity(
        string $output,
        int $deadline,
        string $operation,
        ?string $entryname = null,
        ?string $sidecar = null,
    ): int {
        $cap = $this->limit('maxworkbytes', $operation);
        $root = $this->path_stat($this->workdir);
        if ($root === null || ($root['mode'] & self::FILE_TYPE) !== self::DIRECTORY) {
            $this->fail('importworkspacemissing', $operation, 'workspacepath', $entryname);
        }
        $used = 0;
        foreach ($this->workspace_items($this->workdir, 'root', $root, $operation, $deadline) as $path => $stat) {
            if (($stat['mode'] & self::FILE_TYPE) === self::REGULAR_FILE && $path !== $output && $path !== $sidecar) {
                if ($stat['size'] > $cap - $used) {
                    $actual = $stat['size'] <= PHP_INT_MAX - $used ? $used + $stat['size'] : null;
                    $this->fail('importprofilelimit', $operation, 'maxworkbytes', $entryname, $cap, $actual);
                }
                $used += $stat['size'];
            }
        }
        $this->check_deadline($deadline, $operation, $entryname);
        return $cap - $used;
    }

    /**
     * Проверяет рост файла в пределах оставшейся квоты рабочей области.
     *
     * @param int $size Ожидаемый размер файла.
     * @param int $capacity Оставшаяся квота файла.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     */
    private function check_work_size(int $size, int $capacity, string $operation, ?string $entryname = null): void {
        if ($size > $capacity) {
            $cap = $this->limit('maxworkbytes', $operation);
            $used = $cap - $capacity;
            $actual = $size <= PHP_INT_MAX - $used ? $used + $size : null;
            $this->fail('importprofilelimit', $operation, 'maxworkbytes', $entryname, $cap, $actual);
        }
    }

    /**
     * Удаляет один объект, обрабатывая ссылку как самостоятельный файл.
     *
     * @param string $path Локатор внутри задания.
     * @param array $stat Результат lstat объекта.
     * @param string $operation Фаза диагностики.
     */
    private function remove_item(string $path, array $stat, string $operation): void {
        $type = $stat['mode'] & self::FILE_TYPE;
        if ($path === $this->workdir && $type !== self::DIRECTORY && $type !== self::SYMLINK) {
            $this->fail('importworkspacemissing', $operation, 'workspacepath');
        }
        $removed = $type === self::DIRECTORY ? @rmdir($path) : @unlink($path);
        if (!$removed) {
            $this->fail('importio', $operation, 'workspaceremove');
        }
    }

    /**
     * Открывает обычный локальный файл, сверяя дескриптор с проверенным путём.
     *
     * @param string $path Путь к артефакту задания.
     * @param string $mode Режим открытия без усечения.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     * @return resource Открытый поток файла.
     */
    private function open_file(string $path, string $mode, string $operation, ?string $entryname = null) {
        $stat = $this->path_stat($path);
        if ($stat === null || ($stat['mode'] & self::FILE_TYPE) !== self::REGULAR_FILE || $stat['nlink'] !== 1) {
            $this->fail('importworkspacemissing', $operation, 'artifactpath', $entryname);
        }
        $stream = @fopen($path, $mode);
        if ($stream === false) {
            $this->fail('importio', $operation, 'open', $entryname);
        }
        $opened = @fstat($stream);
        if ($opened === false) {
            fclose($stream);
            $this->fail('importio', $operation, 'stat', $entryname);
        }
        if ($opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']) {
            fclose($stream);
            $this->fail('importworkspacemissing', $operation, 'artifactorigin', $entryname);
        }
        return $stream;
    }

    /**
     * Читает метаданные открытого дескриптора с временной диагностикой при сбое.
     *
     * @param resource $stream Рабочий дескриптор.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     * @return array Метаданные дескриптора.
     */
    private function file_stat($stream, string $operation, ?string $entryname = null): array {
        $stat = @fstat($stream);
        if ($stat === false) {
            $this->fail('importio', $operation, 'stat', $entryname);
        }
        return $stat;
    }

    /**
     * Читает позицию рабочего потока и отличает ошибку носителя от смещения.
     *
     * @param resource $stream Рабочий дескриптор.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     * @return int Позиция потока.
     */
    private function file_position($stream, string $operation, ?string $entryname = null): int {
        $position = @ftell($stream);
        if ($position === false) {
            $this->fail('importio', $operation, 'tell', $entryname);
        }
        return $position;
    }

    /**
     * Закрывает рабочий поток до подтверждения результата.
     *
     * @param resource $stream Рабочий дескриптор.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     */
    private function close_file($stream, string $operation, ?string $entryname = null): void {
        if (!@fclose($stream)) {
            $this->fail('importio', $operation, 'close', $entryname);
        }
    }

    /**
     * Открывает частичный файл, проверяет подтверждённый префикс и отбрасывает хвост.
     *
     * @param string $path Путь к частичному файлу.
     * @param int $offset Подтверждённая длина.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     * @return resource Поток в позиции продолжения записи.
     */
    private function open_part(string $path, int $offset, string $operation, ?string $entryname = null) {
        if ($offset === 0 && $this->path_stat($path) === null) {
            $stream = @fopen($path, 'x+b');
            if ($stream === false) {
                $this->fail('importio', $operation, 'create', $entryname);
            }
            if (!@chmod($path, 0600)) {
                fclose($stream);
                $this->fail('importio', $operation, 'permissions', $entryname);
            }
            return $stream;
        }
        $stream = $this->open_file($path, 'r+b', $operation, $entryname);
        $stat = @fstat($stream);
        if ($stat === false) {
            fclose($stream);
            $this->fail('importio', $operation, 'stat', $entryname);
        }
        $size = $stat['size'];
        if ($size < $offset) {
            fclose($stream);
            $this->fail('importworkspacemissing', $operation, 'prefixlength', $entryname, $offset, $size);
        }
        if (($size > $offset && !@ftruncate($stream, $offset)) || @fseek($stream, $offset) !== 0) {
            fclose($stream);
            $this->fail('importio', $operation, 'truncateorseek', $entryname);
        }
        return $stream;
    }

    /**
     * Записывает блок полностью, сообщая об ошибке неполной записи.
     *
     * @param resource $output Рабочий файл.
     * @param string $bytes Ограниченный блок вывода.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     */
    private function write_bytes($output, string $bytes, string $operation, ?string $entryname = null): void {
        if ($bytes !== '' && @fwrite($output, $bytes) !== strlen($bytes)) {
            $this->fail('importio', $operation, 'write', $entryname);
        }
    }

    /**
     * Подтверждает длину и синхронизирует открытый дескриптор перед закрытием.
     *
     * @param resource $stream Дескриптор результата.
     * @param int $size Ожидаемая длина файла.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     */
    private function sync_file($stream, int $size, string $operation, ?string $entryname = null): void {
        if (!@fflush($stream) || $this->file_stat($stream, $operation, $entryname)['size'] !== $size || !@fsync($stream)) {
            $this->fail('importio', $operation, 'sync', $entryname);
        }
    }

    /**
     * Атомарно запечатывает закрытый файл только в допустимом бюджете.
     *
     * @param string $part Путь к синхронизированному частичному файлу.
     * @param string $path Канонический путь результата.
     * @param int $deadline Дедлайн операции.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     */
    private function seal(string $part, string $path, int $deadline, string $operation, ?string $entryname = null): void {
        $this->check_deadline($deadline, $operation, $entryname);
        if (!@rename($part, $path)) {
            $this->fail('importio', $operation, 'seal', $entryname);
        }
        if (hrtime(true) >= $deadline) {
            if (!@rename($path, $part)) {
                $this->fail('importio', $operation, 'unseal', $entryname);
            }
            $this->fail('importprofilelimit', $operation, 'budget', $entryname);
        }
    }

    /**
     * Получает актуальные метаданные объекта без перехода по символической ссылке.
     *
     * @param string $path Проверяемый путь.
     * @return array|null Результат lstat или отсутствие объекта.
     */
    private function path_stat(string $path): ?array {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        return $stat === false ? null : $stat;
    }

    /**
     * Проверяет точное ASCII-имя по шаблону Manifest.schema.json и длине XMLDB.
     *
     * @param string $name Байты имени записи.
     * @return bool Допустимость имени для плоского ZIP.
     */
    private function valid_entry_name(string $name): bool {
        return strlen($name) <= 255 && ($name === 'manifest.json' ||
            preg_match('/\Al(?:00[1-9]|0[1-9][0-9]|[1-9][0-9]{2,})\.json\z/D', $name) === 1);
    }

    /**
     * Возвращает профильный минимум времени, выявляя заведомо невозможный допуск.
     *
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     * @return int Минимальный остаток в наносекундах.
     */
    private function admission(string $operation, ?string $entryname = null): int {
        $fresh = $this->limit('maxfreshworkns', $operation);
        $minimum = $this->profile['minadmittedns'][$operation] ?? null;
        if (!is_int($minimum) || $minimum < 1 || $minimum > $fresh) {
            $this->fail('importprofilelimit', $operation, 'admission', $entryname, $fresh, is_int($minimum) ? $minimum : null);
        }
        return $minimum;
    }

    /**
     * Проверяет неделимую часть операции после допуска.
     *
     * @param int $deadline Абсолютный монотонный дедлайн.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     */
    private function check_deadline(int $deadline, string $operation, ?string $entryname = null): void {
        if (hrtime(true) >= $deadline) {
            $this->fail('importprofilelimit', $operation, 'budget', $entryname);
        }
    }

    /**
     * Читает обязательный положительный размер из профиля.
     *
     * @param string $key Ключ профиля.
     * @param string $operation Фаза диагностики.
     * @return int Профильный предел.
     */
    private function limit(string $key, string $operation): int {
        $value = $this->profile[$key] ?? null;
        if (!is_int($value) || $value < 1) {
            $this->fail('importprofilelimit', $operation, $key);
        }
        return $value;
    }

    /**
     * Сверяет верхнюю количественную границу до выделения ресурса.
     *
     * @param int $actual Заявленное значение ZIP.
     * @param string $key Ключ профиля.
     * @param string $operation Фаза диагностики.
     * @param string|null $entryname Проверенное имя записи.
     */
    private function check_profile_value(int $actual, string $key, string $operation, ?string $entryname = null): void {
        $limit = $this->limit($key, $operation);
        if ($actual > $limit) {
            $this->fail('importprofilelimit', $operation, $key, $entryname, $limit, $actual);
        }
    }

    /**
     * Формирует исход порции, сохраняя исходную точку при отсрочке.
     *
     * @param Cursor $cursor Входной checkpoint.
     * @param string $status Исход порции.
     * @param int|null $input Следующая входная позиция.
     * @param int|null $output Подтверждаемая длина результата.
     * @param string|null $state Короткая метка фазы.
     * @return Checkpoint Результат для оркестратора.
     */
    private function checkpoint(
        array $cursor,
        string $status,
        ?int $input = null,
        ?int $output = null,
        ?string $state = null,
    ): array {
        return [
            'inputoffset' => $input ?? $cursor['inputoffset'],
            'outputoffset' => $output ?? $cursor['outputoffset'],
            'cursorstate' => $state ?? $cursor['cursorstate'],
            'snapshotpieceid' => $status === 'deferred' ? $cursor['snapshotpieceid'] : null,
            'done' => $status === 'done',
            'status' => $status,
        ];
    }

    /**
     * Передаёт локализуемую диагностику без содержимого пакета и абсолютных путей.
     *
     * @param string $code Ключ языка плагина.
     * @param string $operation Фаза диагностики.
     * @param string $reason Машинная причина отказа.
     * @param string|null $entryname Проверенное имя записи.
     * @param int|null $limit Числовая граница.
     * @param int|null $actual Фактическое значение.
     * @param int|null $firstindex Индекс первого совпадения имени.
     * @param int|null $secondindex Индекс второго совпадения имени.
     */
    private function fail(
        string $code,
        string $operation,
        string $reason,
        ?string $entryname = null,
        ?int $limit = null,
        ?int $actual = null,
        ?int $firstindex = null,
        ?int $secondindex = null,
    ): never {
        throw new \moodle_exception($code, 'mod_smoothlingua', '', (object) [
            'operation' => $operation,
            'entryname' => $entryname,
            'reason' => $reason,
            'limit' => $limit,
            'actual' => $actual,
            'firstindex' => $firstindex,
            'secondindex' => $secondindex,
        ]);
    }
}
