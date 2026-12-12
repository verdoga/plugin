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

use cm_info;
use context;
use context_module;
use core\exception\moodle_exception;
use core\exception\require_login_exception;
use core\exception\required_capability_exception;
use core\session\manager;
use core_useragent;
use mod_smoothlingua\event\lesson_read_failed;
use mod_smoothlingua\local\player\snapshot;
use moodle_url;
use stdClass;
use stored_file;

/**
 * Выдаёт вложения текущей публикации урока через Moodle File API.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class asset_file {
    /** @var string Область файлов опубликованного урока. */
    private const string FILEAREA = 'lessonasset';

    /** @var string Форма канонического имени в URL и File API. */
    private const string FILENAME_PATTERN = '/\Aasset(?:\.[a-z0-9]{1,16})?\z/';

    /**
     * Строит URL файловой записи разрешённого вложения урока.
     *
     * @param int $contextid ID контекста элемента курса.
     * @param int $assetid ID вложения.
     * @param string $filename Каноническое имя записи File API.
     * @return moodle_url URL Moodle pluginfile.
     */
    public static function url(int $contextid, int $assetid, string $filename): moodle_url {
        return moodle_url::make_pluginfile_url($contextid, 'mod_smoothlingua', self::FILEAREA, $assetid, '/', $filename);
    }

    /**
     * Строит URL скачивания разрешённого оригинала с тем же каноническим ключом.
     *
     * @param int $contextid ID контекста элемента курса.
     * @param int $assetid ID вложения.
     * @param string $filename Каноническое имя записи File API.
     * @return moodle_url URL Moodle pluginfile с принудительной загрузкой.
     */
    public static function download_url(int $contextid, int $assetid, string $filename): moodle_url {
        return moodle_url::make_pluginfile_url($contextid, 'mod_smoothlingua', self::FILEAREA, $assetid, '/', $filename, true);
    }

    /**
     * Разрешает запись File API по уже допущенным метаданным зафиксированной публикации.
     *
     * @param int $contextid ID контекста элемента курса.
     * @param array{assetid:int,placementid:int,filename:string,sourcefilename:string,datarole:?string,mimetype:string,
     *     filesize:?int,contenthash:?string} $asset Метаданные разрешённого вложения с декодированным исходным именем.
     * @return stored_file|null Подтверждённый файл.
     */
    public static function resolve(int $contextid, array $asset): ?stored_file {
        $assetid = $asset['assetid'] ?? null;
        $filename = $asset['filename'] ?? null;
        $sourcefilename = $asset['sourcefilename'] ?? null;
        $datarole = $asset['datarole'] ?? null;
        $filesize = $asset['filesize'] ?? null;
        $contenthash = $asset['contenthash'] ?? null;
        if ($contextid <= 0 || !is_int($assetid) || $assetid <= 0 || !is_string($filename)
                || preg_match(self::FILENAME_PATTERN, $filename) !== 1 || !is_string($sourcefilename)
                || !self::valid_source_filename($sourcefilename) || ($datarole !== null && !is_string($datarole))
                || !is_int($filesize) || $filesize < 0
                || !is_string($contenthash) || preg_match('/\A[0-9a-f]{40}\z/', $contenthash) !== 1) {
            return null;
        }

        $file = get_file_storage()->get_file($contextid, 'mod_smoothlingua', self::FILEAREA, $assetid, '/', $filename);
        if ($file === false || !self::matches_asset($file, $contextid, $asset)) {
            return null;
        }

        $mimetype = $file->get_mimetype();
        $inline = self::inline_mimetype($filename, $datarole);
        return $mimetype === 'application/octet-stream' || ($inline !== null && $mimetype === $inline) ? $file : null;
    }

    /**
     * Проверяет запрос Moodle pluginfile и передаёт вложение средствами File API.
     *
     * @param stdClass $course Курс элемента.
     * @param cm_info $cm Элемент курса, разрешённый Moodle для текущего пользователя.
     * @param context $context Контекст файловой области.
     * @param string $filearea Файловая область из URL.
     * @param array $args Аргументы URL после файловой области.
     * @param bool $forcedownload Запрос на выдачу вложением.
     * @param array $options Параметры pluginfile, которым политика выдачи урока не делегируется.
     * @return bool false при отказе. При успешной выдаче Moodle завершает HTTP-ответ.
     */
    public static function serve(
        stdClass $course,
        cm_info $cm,
        context $context,
        string $filearea,
        array $args,
        bool $forcedownload,
        array $options,
    ): bool {
        global $USER;

        if ($filearea !== self::FILEAREA || !$context instanceof context_module || $cm->modname !== 'smoothlingua'
                || (int) $context->instanceid !== (int) $cm->id || (int) $context->id !== (int) $cm->context->id
                || (int) ($course->id ?? 0) <= 0 || (int) $course->id !== (int) $cm->course
                || (int) $cm->instance <= 0) {
            return false;
        }
        if (!array_is_list($args) || count($args) !== 2 || (!is_string($args[0]) && !is_int($args[0]))
                || !is_string($args[1]) || preg_match(self::FILENAME_PATTERN, $args[1]) !== 1) {
            return false;
        }
        $assetid = (int) $args[0];
        if ($assetid <= 0 || (string) $assetid !== (string) $args[0] || !self::can_view($course, $cm, $context)) {
            return false;
        }

        $viewnonce = $_GET['viewnonce'] ?? null;
        if (array_key_exists('viewnonce', $_GET) && (!is_string($viewnonce)
                || preg_match('/\A[0-9a-f]{32}\z/', $viewnonce) !== 1)) {
            self::report_file_failure($context, 'denied', 'notavailable');
            return false;
        }
        $result = self::read_current_file($cm, $context, (int) $USER->id, $assetid, $args[1], $viewnonce);
        if ($result === null) {
            return false;
        }
        self::send($result['file'], $result['sourcefilename'], $forcedownload);
    }

    /**
     * Применяет эффективную доступность Moodle и право просмотра элемента.
     *
     * @param stdClass $course Курс элемента.
     * @param cm_info $cm Элемент курса для текущего пользователя.
     * @param context $context Проверенный контекст элемента курса.
     * @return bool Доступ текущего пользователя к уроку.
     */
    private static function can_view(stdClass $course, cm_info $cm, context $context): bool {
        try {
            require_login($course, false, $cm, false, true);
        } catch (moodle_exception $exception) {
            if (self::access_denied($exception)) {
                return false;
            }
            throw $exception;
        }

        return !isguestuser() && $cm->uservisible && has_capability('mod/smoothlingua:view', $context);
    }

    /**
     * Распознаёт отказы Moodle в доступе, которые callback возвращает как недоступность файла.
     *
     * @param moodle_exception $exception Ошибка проверки Moodle.
     * @return bool Ошибка означает отказ в доступе.
     */
    private static function access_denied(moodle_exception $exception): bool {
        return $exception instanceof require_login_exception || $exception instanceof required_capability_exception
            || in_array($exception->errorcode, [
                'activityisscheduledfordeletion',
                'deletingcourseasynchronously_exception',
                'forcepasswordchangenotice',
                'loginasonecourse',
                'nopasswordchangeforced',
                'sitepolicynotagreed',
                'usernotfullysetup',
            ], true);
    }

    /**
     * Повторяет чтение целиком при единственной смене публикации.
     *
     * @param cm_info $cm Допущенный элемент курса.
     * @param context_module $context Проверенный контекст элемента курса.
     * @param int $userid ID текущего пользователя Moodle.
     * @param int $assetid ID запрошенного вложения.
     * @param string $filename Точное каноническое имя из URL.
     * @param string|null $viewnonce Предъявленный локатор временного просмотра.
     * @return array{file:stored_file,sourcefilename:string}|null Результат устойчивого чтения.
     */
    private static function read_current_file(
        cm_info $cm,
        context_module $context,
        int $userid,
        int $assetid,
        string $filename,
        ?string $viewnonce,
    ): ?array {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $snapshot = snapshot::read($cm, $context, $userid);
                if ($viewnonce !== null) {
                    $snapshot->use_view($viewnonce);
                }
                return self::read_pinned_file($snapshot, $context, $assetid, $filename);
            } catch (moodle_exception $exception) {
                if (self::access_denied($exception)) {
                    return null;
                }
                if ($exception->module !== 'mod_smoothlingua') {
                    throw $exception;
                }
                if ($exception->errorcode === 'lessonchanged' && $attempt === 0) {
                    continue;
                }
                [$category, $reason] = match ($exception->errorcode) {
                    'lessonchanged' => ['contentreadfailure', 'changed'],
                    'lessonunpublished' => ['contentreadfailure', 'unpublished'],
                    'invalidcontentlink', 'lessonreimportrequired' => ['contentreadfailure', 'invalidcontent'],
                    'viewexpired', 'assignmentstale' => ['denied', 'notavailable'],
                    default => throw $exception,
                };
                self::report_file_failure($context, $category, $reason);
                return null;
            }
        }
        return null;
    }

    /**
     * Проверяет размещение до File API и подтверждает указатель после чтения.
     *
     * @param snapshot $snapshot Снимок одной попытки.
     * @param context_module $context Проверенный контекст элемента курса.
     * @param int $assetid ID запрошенного вложения.
     * @param string $filename Точное каноническое имя из URL.
     * @return array{file:stored_file,sourcefilename:string}|null Подтверждённый файл и его исходное имя.
     */
    private static function read_pinned_file(snapshot $snapshot, context_module $context, int $assetid, string $filename): ?array {
        try {
            $asset = $snapshot->asset($assetid);
        } catch (moodle_exception $exception) {
            if ($exception->module === 'mod_smoothlingua' && $exception->errorcode !== 'lessonchanged') {
                $snapshot->assert_current();
            }
            throw $exception;
        }
        $allowed = $asset !== null && $asset['assetid'] === $assetid && $asset['filename'] === $filename;
        $file = $allowed ? self::resolve((int) $context->id, $asset) : null;
        $snapshot->assert_current();

        $reported = false;
        foreach ($snapshot->failures() as $failure) {
            lesson_read_failed::create(['context' => $context, 'other' => $failure])->trigger();
            $reported = $reported || $failure['action'] === 'file';
        }
        if ($file === null && !$reported) {
            self::report_file_failure(
                $context,
                $allowed ? 'contentreadfailure' : 'denied',
                $allowed ? 'fileunavailable' : 'notavailable',
            );
        }
        return $file === null ? null : ['file' => $file, 'sourcefilename' => $asset['sourcefilename']];
    }

    /**
     * Регистрирует конечный исход выдачи без параметров запрошенного ресурса.
     *
     * @param context_module $context Проверенный контекст элемента курса.
     * @param string $category Категория отказа или ошибки чтения.
     * @param string $reason Безопасный код причины.
     */
    private static function report_file_failure(context_module $context, string $category, string $reason): void {
        lesson_read_failed::create([
            'context' => $context,
            'other' => [
                'action' => 'file',
                'category' => $category,
                'reason' => $reason,
                'mode' => has_capability('mod/smoothlingua:viewallvariants', $context) ? 'staff' : 'learner',
            ],
        ])->trigger();
    }

    /**
     * Проверяет декодированное исходное имя по правилам basename для импортированного файла.
     *
     * @param string $filename Исходное имя вложения.
     * @return bool Допустимость имени для выдачи.
     */
    private static function valid_source_filename(string $filename): bool {
        return $filename !== '' && $filename !== '.' && $filename !== '..' && strpbrk($filename, '/\\') === false
            && mb_check_encoding($filename, 'UTF-8') && preg_match('/\p{Cc}/u', $filename) === 0;
    }

    /**
     * Передаёт подтверждённые байты средствами Moodle с закрытым кешированием.
     *
     * @param stored_file $file Подтверждённая запись Moodle File API.
     * @param string $sourcefilename Точное проверенное исходное имя.
     * @param bool $forcedownload Запрос на выдачу вложением.
     */
    private static function send(stored_file $file, string $sourcefilename, bool $forcedownload): never {
        $mimetype = $file->get_mimetype();
        $download = $forcedownload || $mimetype === 'application/octet-stream';
        // Core проверяет диапазон раньше HEAD. Запрос HEAD не должен открывать поток байтов.
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') {
            unset($_SERVER['HTTP_RANGE']);
        }
        header('X-Content-Type-Options: nosniff');

        if ($download && self::needs_extended_filename($sourcefilename)) {
            manager::write_close();
            self::send_private_cache_headers();
            $fallback = $file->get_filename();
            header("Content-Disposition: attachment; filename=\"{$fallback}\"; filename*=UTF-8''" . rawurlencode($sourcefilename));
            readfile_accel($file, $mimetype, true);
            exit;
        }

        header_register_callback(self::send_private_cache_headers(...));
        send_stored_file($file, 0, 0, $download, $download ? ['filename' => $sourcefilename] : []);
        exit;
    }

    /**
     * Определяет, сохранит ли штатный заголовок точное имя вложения.
     *
     * @param string $filename Проверенное исходное имя.
     * @return bool Нужен RFC 6266 filename*.
     */
    private static function needs_extended_filename(string $filename): bool {
        return $filename === '0' || preg_match('/[^\x20-\x7e]|["%]/', $filename) === 1
            || ((core_useragent::is_ie() || core_useragent::is_edge()) && rawurlencode($filename) !== $filename);
    }

    /**
     * Применяет кеширование только для текущего доступа перед отправкой ответа.
     */
    private static function send_private_cache_headers(): void {
        header('Cache-Control: private, no-store, max-age=0, no-transform');
        header_remove('Expires');
    }

    /**
     * Сверяет полный ключ и метаданные байтов File API с опубликованным вложением.
     *
     * @param stored_file $file Запись Moodle File API.
     * @param int $contextid ID контекста элемента курса.
     * @param array{assetid:int,filename:string,filesize:int,contenthash:string} $asset Метаданные опубликованного вложения.
     * @return bool Соответствие сохранённому вложению.
     */
    private static function matches_asset(stored_file $file, int $contextid, array $asset): bool {
        return !$file->is_directory() && !$file->is_external_file() && (int) $file->get_status() === 0
            && (int) $file->get_contextid() === $contextid && $file->get_component() === 'mod_smoothlingua'
            && $file->get_filearea() === self::FILEAREA && (int) $file->get_itemid() === $asset['assetid']
            && $file->get_filepath() === '/' && $file->get_filename() === $asset['filename']
            && (int) $file->get_filesize() === $asset['filesize'] && $file->get_contenthash() === $asset['contenthash'];
    }

    /**
     * Ограничивает inline типом, который staging подтвердил по содержимому для этого имени и роли.
     *
     * @param string $filename Каноническое имя вложения.
     * @param string|null $datarole Роль media-данных.
     * @return string|null Допустимый MIME записи File API для inline.
     */
    private static function inline_mimetype(string $filename, ?string $datarole): ?string {
        return match ($filename) {
            'asset.gif' => 'image/gif',
            'asset.jpg', 'asset.jpeg' => 'image/jpeg',
            'asset.png' => 'image/png',
            'asset.webp' => 'image/webp',
            'asset.mp3' => 'audio/mpeg',
            'asset.wav' => 'audio/wav',
            'asset.m4a' => 'audio/mp4',
            'asset.oga', 'asset.ogg' => 'audio/ogg',
            'asset.mp4' => 'video/mp4',
            'asset.ogv' => 'video/ogg',
            'asset.webm' => 'video/webm',
            'asset.txt' => 'text/plain',
            'asset.vtt' => $datarole === 'subtitles' ? 'text/vtt' : null,
            default => null,
        };
    }
}
