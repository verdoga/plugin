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

namespace mod_smoothlingua\local\speaking;

use core\antivirus\manager as antivirus_manager;
use core\exception\moodle_exception;
use core\session\manager;
use stdClass;
use Throwable;

/**
 * Проверяет голосовые записи и выдаёт защищённые HTTP-диапазоны.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @phpstan-type Recording array{payload:string,mimetype:string,codec:string,sizebytes:int,durationms:?int,contenthash:string}
 */
final class voice {
    private const int MAX_BYTES = 8 * 1024 * 1024;
    private const int MULTIPART_RESERVE = 64 * 1024;
    private const int PROBE_OUTPUT_BYTES = 64 * 1024;
    private const int PROBE_TIMEOUT_NS = 3_000_000_000;
    private const array WEBM_SEGMENT_ELEMENTS = [
        0x114d9b74, 0x1549a966, 0x1f43b675, 0x1654ae6b, 0x1c53bb6b, 0x1043a770, 0x1254c367,
    ];

    /** @var string Стандартный путь, используемый до сохранения настроек сайта. */
    public const string DEFAULT_PROBE_PATH = '/usr/bin/ffprobe';

    /**
     * Возвращает полезный предел двоичной записи текущего соединения DML.
     *
     * @return int Максимум сохранения в байтах.
     */
    public static function storage_max_bytes(): int {
        global $DB;

        if ($DB->get_dbfamily() !== 'mysql') {
            return self::MAX_BYTES;
        }
        // Переменная относится к соединению записи, а реплика может иметь другой предел.
        $transaction = $DB->want_read_replica() && !$DB->is_transaction_started() ? $DB->start_delegated_transaction() : null;
        try {
            $packet = (int) $DB->get_field_sql('SELECT @@SESSION.max_allowed_packet');
        } catch (Throwable $failure) {
            $transaction?->rollback($failure);
            throw $failure;
        }
        $transaction?->allow_commit();
        return min(self::MAX_BYTES, max(0, intdiv($packet - 65536, 2)));
    }

    /**
     * Возвращает предел загрузки с учётом настроек сайта, курса и PHP.
     *
     * @param stdClass $course Реальный курс Moodle.
     * @return int Максимум полезной нагрузки в байтах с запасом для формы.
     */
    public static function upload_max_bytes(stdClass $course): int {
        global $CFG;

        $limits = [self::storage_max_bytes()];
        $postmax = ini_parse_quantity(ini_get('post_max_size') ?: '0');
        $uploadini = ini_get('upload_max_filesize');
        $uploadmax = ini_parse_quantity($uploadini === false ? '5M' : $uploadini);
        foreach ([$uploadmax, (int) ($CFG->maxbytes ?? 0), (int) ($course->maxbytes ?? 0)] as $limit) {
            if ($limit > 0) {
                $limits[] = $limit;
            }
        }
        if ($postmax > 0) {
            $limits[] = max(0, $postmax - self::MULTIPART_RESERVE);
        }
        return min($limits);
    }

    /**
     * Проверяет одиночную PHP-загрузку после проверки сессии и допуска к записи.
     *
     * @param array $file Один элемент массива загрузок PHP.
     * @param stdClass $course Курс, владеющий загрузкой.
     * @return Recording Проверенные метаданные и исходные байты.
     */
    public static function upload(array $file, stdClass $course): array {
        $path = $file['tmp_name'] ?? null;
        $size = $file['size'] ?? null;
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_int($size)
                || !is_string($file['name'] ?? null) || !is_string($file['type'] ?? null)
                || (array_key_exists('full_path', $file) && !is_string($file['full_path']))
                || $path === '' || str_contains($path, "\0") || !is_uploaded_file($path)) {
            throw new moodle_exception('speakinginvalidvoice', 'mod_smoothlingua');
        }
        $limit = self::upload_max_bytes($course);
        if ($size < 1 || $size > $limit || filesize($path) !== $size) {
            throw new moodle_exception('speakinginvalidvoice', 'mod_smoothlingua');
        }
        antivirus_manager::scan_file($path, 'recording', true);
        return self::validate_path($path, $limit);
    }

    /**
     * Проверяет байты из восстановления тем же путём, что и HTTP-загрузку.
     *
     * @param string $bytes Байты записи, без доверия к метаданным архива.
     * @return Recording Проверенные метаданные и исходные байты.
     */
    public static function validate_bytes(string $bytes): array {
        $limit = self::storage_max_bytes();
        $size = strlen($bytes);
        if ($size < 1 || $size > $limit) {
            throw new moodle_exception('speakinginvalidvoice', 'mod_smoothlingua');
        }
        $directory = make_request_directory(false);
        if ($directory === false) {
            throw new moodle_exception('speakingvoiceunavailable', 'mod_smoothlingua');
        }
        $path = false;
        try {
            $path = @tempnam($directory, 'voice-');
            if ($path === false || dirname($path) !== $directory || @file_put_contents($path, $bytes) !== $size) {
                throw new moodle_exception('speakingvoiceunavailable', 'mod_smoothlingua');
            }
            return self::validate_path($path, $limit);
        } finally {
            if ($path !== false) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    /**
     * Проверяет тот же приватный файл, байты которого будут сохранены.
     *
     * @param string $trustedpath Путь PHP-загрузки или временного файла проверяющего кода.
     * @param int $maxbytes Предельный размер источника.
     * @return Recording Проверенные метаданные и исходные байты.
     */
    private static function validate_path(string $trustedpath, int $maxbytes): array {
        $bytes = @file_get_contents($trustedpath, false, null, 0, $maxbytes + 1);
        if ($bytes === false || $bytes === '' || strlen($bytes) > $maxbytes) {
            throw new moodle_exception('speakinginvalidvoice', 'mod_smoothlingua');
        }
        $webm = str_starts_with($bytes, "\x1a\x45\xdf\xa3");
        if (!($webm ? self::is_webm($bytes) : self::is_mp4($bytes))) {
            throw new moodle_exception('speakinginvalidvoice', 'mod_smoothlingua');
        }
        $duration = self::inspect_audio($trustedpath, $webm);
        return [
            'payload' => $bytes,
            'mimetype' => $webm ? 'audio/webm' : 'audio/mp4',
            'codec' => $webm ? 'opus' : 'aac-lc',
            'sizebytes' => strlen($bytes),
            'durationms' => $duration,
            'contenthash' => hash('sha256', $bytes),
        ];
    }

    /**
     * Проверяет DocType внутри EBML-заголовка и границы сегмента WebM.
     *
     * @param string $bytes Файл записи.
     * @return bool Заголовок указывает на WebM и открывает один сегмент.
     */
    private static function is_webm(string $bytes): bool {
        $offset = 4;
        $filesize = strlen($bytes);
        $headersize = self::ebml_vint($bytes, $offset, $filesize, true);
        if ($headersize === null || $headersize < 1 || $headersize > min(4096, $filesize - $offset)) {
            return false;
        }
        $headerend = $offset + $headersize;
        $doctype = false;
        while ($offset < $headerend) {
            $element = self::ebml_element($bytes, $offset, $headerend);
            if ($element === null || $element[1] < 0) {
                return false;
            }
            [$id, $length] = $element;
            if ($id === 0x4282) {
                if ($doctype || $length !== 4 || substr($bytes, $offset, $length) !== 'webm') {
                    return false;
                }
                $doctype = true;
            }
            $offset += $length;
        }
        return $doctype && self::webm_segment($bytes, $offset, $filesize);
    }

    /**
     * Проверяет верхний уровень EBML после заголовка.
     *
     * @param string $bytes Файл записи.
     * @param int $offset Начало первого элемента после заголовка.
     * @param int $end Конец файла.
     * @return bool Указан ровно один непустой сегмент.
     */
    private static function webm_segment(string $bytes, int $offset, int $end): bool {
        $seen = false;
        while ($offset < $end) {
            $element = self::ebml_element($bytes, $offset, $end);
            if ($element === null) {
                return false;
            }
            [$id, $length] = $element;
            if ($id === 0x18538067) {
                $segmentend = $length === -1 ? $end : $offset + $length;
                if ($seen || !self::webm_segment_tracks($bytes, $offset, $segmentend)) {
                    return false;
                }
                $length = $segmentend - $offset;
                $seen = true;
            } else if (($id !== 0xec && $id !== 0xbf) || $length < 0) {
                return false;
            }
            $offset += $length;
        }
        return $seen;
    }

    /**
     * Проверяет описания дорожек и отсутствие вложений даже у скрытых FFprobe элементов.
     *
     * @param string $bytes Файл записи.
     * @param int $offset Начало содержимого сегмента.
     * @param int $end Конец сегмента.
     * @return bool Есть ровно один блок Tracks с одной дорожкой.
     */
    private static function webm_segment_tracks(string $bytes, int $offset, int $end): bool {
        $tracks = false;
        while ($offset < $end) {
            $element = self::ebml_element($bytes, $offset, $end);
            if ($element === null) {
                return false;
            }
            [$id, $length] = $element;
            if ($id === 0x1f43b675 && $length === -1) {
                $next = self::webm_next_segment_element($bytes, $offset, $end);
                if ($next === null) {
                    return false;
                }
                $offset = $next;
                continue;
            }
            if ($length < 0 || !in_array($id, [...self::WEBM_SEGMENT_ELEMENTS, 0xec, 0xbf], true)) {
                return false;
            }
            if ($id === 0x1654ae6b) {
                if ($tracks || !self::webm_single_track($bytes, $offset, $offset + $length)) {
                    return false;
                }
                $tracks = true;
            }
            $offset += $length;
        }
        return $tracks;
    }

    /**
     * Пропускает кластер неизвестной длины до следующего элемента уровня сегмента.
     *
     * @param string $bytes Файл записи.
     * @param int $offset Начало содержимого кластера.
     * @param int $end Конец сегмента.
     * @return int|null Позиция следующего элемента или null при повреждении структуры.
     */
    private static function webm_next_segment_element(string $bytes, int $offset, int $end): ?int {
        while ($offset < $end) {
            $start = $offset;
            $element = self::ebml_element($bytes, $offset, $end);
            if ($element === null) {
                return null;
            }
            [$id, $length] = $element;
            if (in_array($id, [...self::WEBM_SEGMENT_ELEMENTS, 0x1941a469, 0x1a45dfa3, 0x18538067], true)) {
                return $start;
            }
            if ($length < 0 || !in_array($id, [0xe7, 0x5854, 0xa7, 0xab, 0xa3, 0xa0, 0xaf, 0xec, 0xbf], true)) {
                return null;
            }
            $offset += $length;
        }
        return $end;
    }

    /**
     * Считает описания дорожек, включая типы, не показываемые FFprobe.
     *
     * @param string $bytes Файл записи.
     * @param int $offset Начало содержимого Tracks.
     * @param int $end Конец Tracks.
     * @return bool У блока есть ровно один TrackEntry.
     */
    private static function webm_single_track(string $bytes, int $offset, int $end): bool {
        $track = false;
        while ($offset < $end) {
            $element = self::ebml_element($bytes, $offset, $end);
            if ($element === null || $element[1] < 0) {
                return false;
            }
            [$id, $length] = $element;
            if ($id === 0xae) {
                if ($track || $length === 0) {
                    return false;
                }
                $track = true;
            } else if ($id !== 0xec && $id !== 0xbf) {
                return false;
            }
            $offset += $length;
        }
        return $track;
    }

    /**
     * Читает заголовок EBML-элемента в границах его контейнера.
     *
     * @param string $bytes Файл записи.
     * @param int $offset Позиция заголовка, заменяемая позицией содержимого.
     * @param int $end Конец родительского элемента.
     * @return array{int,int}|null Идентификатор и длина или null при неверных границах.
     */
    private static function ebml_element(string $bytes, int &$offset, int $end): ?array {
        $id = self::ebml_vint($bytes, $offset, $end, false);
        $length = self::ebml_vint($bytes, $offset, $end, true);
        return $id === null || $length === null || $length > $end - $offset ? null : [$id, $length];
    }

    /**
     * Считывает ограниченное EBML-число, оставляя маркер только в идентификаторе.
     *
     * @param string $bytes Файл записи.
     * @param int $offset Текущая позиция в проверенных границах.
     * @param int $end Исключающая верхняя граница элемента.
     * @param bool $size Кодируется ли длина вместо идентификатора.
     * @return int|null Число, -1 для неопределённой длины или null для неверной формы.
     */
    private static function ebml_vint(string $bytes, int &$offset, int $end, bool $size): ?int {
        if ($offset >= $end || $bytes[$offset] === "\0") {
            return null;
        }
        $first = ord($bytes[$offset]);
        $mask = 0x80;
        $width = 1;
        while (($first & $mask) === 0) {
            $mask >>= 1;
            $width++;
        }
        if ($width > $end - $offset || (!$size && $width > 4)) {
            return null;
        }
        $value = $size ? $first & ($mask - 1) : $first;
        $stop = $offset + $width;
        for ($offset++; $offset < $stop; $offset++) {
            $value = ($value << 8) | ord($bytes[$offset]);
        }
        return $size && $value === (1 << (7 * $width)) - 1 ? -1 : $value;
    }

    /**
     * Проверяет границы верхнеуровневых боксов и базовый набор боксов MP4.
     *
     * @param string $bytes Файл записи.
     * @return bool Файл размечен как ISO BMFF MP4, содержит один moov и данные.
     */
    private static function is_mp4(string $bytes): bool {
        $end = strlen($bytes);
        $typebox = false;
        $movie = false;
        $data = false;
        $offset = 0;
        while ($offset < $end) {
            $box = self::mp4_box($bytes, $offset, $end);
            if ($box === null) {
                return false;
            }
            [$type, $start, $length] = $box;
            if ($type === 'ftyp') {
                if ($typebox || !self::mp4_brands($bytes, $start, $length)) {
                    return false;
                }
                $typebox = true;
            } else if ($type === 'moov') {
                if ($movie || !$typebox || !self::mp4_single_track($bytes, $start, $offset)) {
                    return false;
                }
                $movie = true;
            } else if ($type === 'mdat' && $length > 0) {
                $data = true;
            }
        }
        return $typebox && $movie && $data;
    }

    /**
     * Проверяет количество дорожек в moov до проверки кодека.
     *
     * @param string $bytes Файл записи.
     * @param int $offset Начало содержимого moov.
     * @param int $end Конец moov.
     * @return bool Есть ровно один trak.
     */
    private static function mp4_single_track(string $bytes, int $offset, int $end): bool {
        $track = false;
        while ($offset < $end) {
            $box = self::mp4_box($bytes, $offset, $end);
            if ($box === null || $box[0] === 'cmov') {
                return false;
            }
            if ($box[0] === 'trak') {
                if ($track || $box[2] === 0) {
                    return false;
                }
                $track = true;
            }
        }
        return $track;
    }

    /**
     * Читает базовый или расширенный заголовок бокса ISO BMFF.
     *
     * @param string $bytes Файл записи.
     * @param int $offset Начало заголовка, заменяемое концом бокса.
     * @param int $end Конец родительского бокса.
     * @return array{string,int,int}|null Тип, начало и длина полезной части или неверные границы.
     */
    private static function mp4_box(string $bytes, int &$offset, int $end): ?array {
        $remaining = $end - $offset;
        if ($remaining < 8) {
            return null;
        }
        $length = unpack('N', $bytes, $offset)[1];
        $type = substr($bytes, $offset + 4, 4);
        $headersize = 8;
        if ($length === 1 && $remaining >= 16) {
            $wide = unpack('Nhigh/Nlow', $bytes, $offset + 8);
            $headersize = 16;
            $length = $wide['high'] === 0 ? $wide['low'] : -1;
        } else if ($length === 0) {
            $length = $remaining;
        }
        if ($length < $headersize || $length > $remaining) {
            return null;
        }
        $start = $offset + $headersize;
        $offset += $length;
        return [$type, $start, $length - $headersize];
    }

    /**
     * Различает совместимые MP4 и QuickTime по объявленным маркам ftyp.
     *
     * @param string $bytes Файл записи.
     * @param int $offset Начало содержимого ftyp.
     * @param int $length Длина содержимого ftyp.
     * @return bool Есть марка ISO MP4 и отсутствует марка QuickTime.
     */
    private static function mp4_brands(string $bytes, int $offset, int $length): bool {
        if ($length < 8 || $length > 4096 || $length % 4 !== 0) {
            return false;
        }
        $major = substr($bytes, $offset, 4);
        $compatible = str_split(substr($bytes, $offset + 8, $length - 8), 4);
        $brands = [$major, ...$compatible];
        $iso = ['isom', 'iso2', 'iso3', 'iso4', 'iso5', 'iso6', 'iso7', 'iso8', 'iso9',
            'mp41', 'mp42', 'M4A ', 'dash', 'cmfa', 'cmfc', 'cmfs'];
        return !in_array('qt  ', $brands, true) && array_intersect($brands, $iso) !== [];
    }

    /**
     * Проверяет одну дорожку и наличие декодируемого аудио, ограничивая объём разбора.
     *
     * @param string $path Проверенный приватный локальный файл.
     * @param bool $webm Контейнер WebM, иначе MP4.
     * @return int|null Длительность в миллисекундах, если она надёжно известна.
     */
    private static function inspect_audio(string $path, bool $webm): ?int {
        $binary = get_config('mod_smoothlingua', 'ffprobepath');
        $binary = $binary === false ? self::DEFAULT_PROBE_PATH : $binary;
        if (!is_string($binary) || str_contains($binary, "\0")
                || (!str_starts_with($binary, '/') && preg_match('~\A[A-Za-z]:[/\\\\]~', $binary) !== 1)
                || !is_file($binary) || !is_executable($binary) || !function_exists('proc_open')) {
            throw new moodle_exception('speakingvoiceunavailable', 'mod_smoothlingua');
        }
        $command = [
            $binary, '-v', 'error', '-protocol_whitelist', 'file', '-max_alloc', '33554432', '-max_streams', '8',
            '-f', $webm ? 'matroska' : 'mov', '-threads', '1', '-err_detect', 'explode',
            '-count_frames', '-read_intervals', '%+#16',
            '-show_entries', 'stream=codec_type,codec_name,profile,nb_read_frames:format=duration', '-of', 'json',
        ];
        if (!$webm) {
            array_push($command, '-enable_drefs', '0', '-use_absolute_path', '0');
        }
        $result = self::probe([...$command, '-i', $path]);
        $streams = $result['streams'] ?? [];
        $track = $streams[0] ?? [];
        if (count($streams) !== 1 || ($track['codec_type'] ?? null) !== 'audio'
                || (int) ($track['nb_read_frames'] ?? 0) < 1
                || !($webm ? ($track['codec_name'] ?? null) === 'opus'
                    : ($track['codec_name'] ?? null) === 'aac' && ($track['profile'] ?? null) === 'LC')) {
            throw new moodle_exception('speakinginvalidvoice', 'mod_smoothlingua');
        }
        $duration = filter_var($result['format']['duration'] ?? null, FILTER_VALIDATE_FLOAT);
        return $duration > 0 && $duration <= 86400 ? max(1, (int) round($duration * 1000)) : null;
    }

    /**
     * Выполняет локальный пробник без оболочки и освобождает процесс при превышении границ.
     *
     * @param list<string> $command Фиксированные параметры, настроенный исполняемый файл и приватный путь.
     * @return array Объект метаданных FFprobe или пустой результат для повреждённого файла.
     */
    private static function probe(array $command): array {
        $pipes = [];
        $process = @proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, options: ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new moodle_exception('speakingvoiceunavailable', 'mod_smoothlingua');
        }
        fclose($pipes[0]);
        try {
            if (!stream_set_blocking($pipes[1], false) || !stream_set_blocking($pipes[2], false)) {
                throw new moodle_exception('speakingvoiceunavailable', 'mod_smoothlingua');
            }
            return self::read_probe_result($process, $pipes[1], $pipes[2]);
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }

    /**
     * Считывает метаданные и ограничивает суммарный вывод, включая диагностику.
     *
     * @param resource $process Локальный процесс FFprobe.
     * @param resource $stdout Неблокирующий стандартный вывод.
     * @param resource $stderr Неблокирующий поток диагностики.
     * @return array Метаданные при успешной проверке.
     */
    private static function read_probe_result($process, $stdout, $stderr): array {
        $deadline = hrtime(true) + self::PROBE_TIMEOUT_NS;
        $output = '';
        $errors = '';
        do {
            $state = proc_get_status($process);
            $output .= stream_get_contents($stdout, self::PROBE_OUTPUT_BYTES + 1 - strlen($output));
            $errors .= stream_get_contents($stderr, self::PROBE_OUTPUT_BYTES + 1 - strlen($errors));
            if (strlen($output) + strlen($errors) > self::PROBE_OUTPUT_BYTES || hrtime(true) >= $deadline) {
                break;
            }
            if (!$state['running']) {
                if ($state['exitcode'] === 127) {
                    break;
                }
                if ($state['exitcode'] !== 0 || $errors !== '') {
                    return [];
                }
                $result = json_decode($output, true, 16);
                return is_array($result) ? $result : [];
            }
            usleep(10_000);
        } while (true);
        throw new moodle_exception('speakingvoiceunavailable', 'mod_smoothlingua');
    }

    /**
     * Выдаёт голосовую запись из уже авторизованной истории.
     *
     * @param array $scope Проверенный AccessScope с выбранным чатом и границей истории.
     * @param int $messageid Запрошенное голосовое сообщение этого чата.
     * @param string $requestmethod Проверенный GET или HEAD.
     * @param string $range Заголовок Range, если он применим к запросу.
     */
    public static function serve(array $scope, int $messageid, string $requestmethod, string $range): never {
        [$mimetype, $size, $bounds, $payload] = self::read_recording($scope, $messageid, $requestmethod, $range);
        manager::write_close();
        ini_set('zlib.output_compression', 'Off');
        header('Cache-Control: private, no-store, no-transform');
        header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes');
        header('Content-Type: ' . $mimetype);
        if ($bounds === []) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            header('Content-Length: 0');
            exit;
        }
        [$start, $end] = $bounds ?? [0, $size - 1];
        http_response_code($bounds === null ? 200 : 206);
        if ($bounds !== null) {
            header("Content-Range: bytes $start-$end/$size");
        }
        $length = $end - $start + 1;
        header('Content-Length: ' . $length);
        if ($payload !== null) {
            echo $bounds === null ? $payload : substr($payload, $start, $length);
        }
        exit;
    }

    /**
     * Читает разрешённую запись с основной БД, чтобы реплика не вернула уже удалённые данные.
     *
     * @param array $scope Проверенный AccessScope с границей истории.
     * @param int $messageid Запрошенное сообщение.
     * @param string $requestmethod Проверенный GET или HEAD.
     * @param string $range Заголовок Range, если он применим к запросу.
     * @return array{string,int,array{int,int}|array{}|null,?string} MIME, размер, границы и байты ответа.
     */
    private static function read_recording(array $scope, int $messageid, string $requestmethod, string $range): array {
        global $DB;

        $transaction = $DB->want_read_replica() && !$DB->is_transaction_started() ? $DB->start_delegated_transaction() : null;
        try {
            $voice = self::voice_metadata($scope, $messageid);
            $size = (int) $voice->sizebytes;
            $bounds = $requestmethod === 'GET' ? self::bounds($range, $size) : null;
            $hasbody = $requestmethod === 'GET' && $bounds !== [];
            $payload = $hasbody ? $DB->get_field('smoothlingua_spvoice', 'payload', ['id' => $voice->id]) : null;
        } catch (Throwable $failure) {
            $transaction?->rollback($failure);
            throw $failure;
        }
        $transaction?->allow_commit();
        if ($hasbody && (!is_string($payload) || strlen($payload) !== $size
                || !hash_equals($voice->contenthash, hash('sha256', $payload)))) {
            throw new moodle_exception('speakinginvalidvoice', 'mod_smoothlingua');
        }
        return [$voice->mimetype, $size, $bounds, $payload];
    }

    /**
     * Сопоставляет запись и метаданные с точным чатом без чтения двоичного поля.
     *
     * @param array $scope Проверенный AccessScope.
     * @param int $messageid Проверяемое сообщение.
     * @return stdClass Метаданные разрешённой записи.
     */
    private static function voice_metadata(array $scope, int $messageid): stdClass {
        global $DB;

        $chat = $scope['chat'];
        if ($chat === null || ($scope['through'] !== null && $messageid > $scope['through'])) {
            throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
        }
        $sql = "SELECT v.id, v.mimetype, v.codec, v.sizebytes, v.contenthash
                  FROM {smoothlingua_spmsg} m
                  JOIN {smoothlingua_spvoice} v ON v.messageid = m.id
                 WHERE m.id = :messageid AND m.chatid = :chatid AND m.kind = :kind";
        $voice = $DB->get_record_sql($sql, ['messageid' => $messageid, 'chatid' => $chat->id, 'kind' => 'voice']);
        if ($voice === false) {
            throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
        }
        if (!in_array([$voice->mimetype, $voice->codec], [['audio/webm', 'opus'], ['audio/mp4', 'aac-lc']], true)
                || (int) $voice->sizebytes < 1 || (int) $voice->sizebytes > self::MAX_BYTES
                || preg_match('/\A[0-9a-f]{64}\z/', $voice->contenthash) !== 1) {
            throw new moodle_exception('speakinginvalidvoice', 'mod_smoothlingua');
        }
        return $voice;
    }

    /**
     * Разбирает один байтовый диапазон и ограничивает числа до приведения к int.
     *
     * @param string $range Заголовок Range.
     * @param int $size Длина записи.
     * @return array{int, int}|array{}|null Границы, отсутствие пересечения или полный ответ.
     */
    private static function bounds(string $range, int $size): ?array {
        if (preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/i', trim($range, " \t"), $match) !== 1
                || ($match[1] === '' && $match[2] === '')) {
            return null;
        }
        $first = $match[1] === '' ? null : (ltrim($match[1], '0') ?: '0');
        $last = $match[2] === '' ? null : (ltrim($match[2], '0') ?: '0');
        $limit = (string) ($size - 1);
        if ($first === null) {
            if ($last === '0') {
                return [];
            }
            return [self::decimal_compare($last, $limit) > 0 ? 0 : $size - (int) $last, $size - 1];
        }
        if ($last !== null && self::decimal_compare($first, $last) > 0) {
            return null;
        }
        if (self::decimal_compare($first, $limit) > 0) {
            return [];
        }
        $end = $last === null || self::decimal_compare($last, $limit) > 0 ? $size - 1 : (int) $last;
        return [(int) $first, $end];
    }

    /**
     * Сравнивает неотрицательные десятичные числа без ограничения разрядности.
     *
     * @param string $left Первая числовая строка без ведущих нулей.
     * @param string $right Вторая числовая строка без ведущих нулей.
     * @return int Результат сравнения.
     */
    private static function decimal_compare(string $left, string $right): int {
        return (strlen($left) <=> strlen($right)) ?: strcmp($left, $right);
    }
}
