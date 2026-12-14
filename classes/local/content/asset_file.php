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
use mod_smoothlingua\local\import\deadline;
use mod_smoothlingua\local\player\review_snapshot;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\local\player\work;
use mod_smoothlingua\local\review\access as review_access;
use mod_smoothlingua\local\review\audit;
use mod_smoothlingua\local\review\result as review_result;
use moodle_url;
use stdClass;
use stored_file;
use Throwable;
use UnexpectedValueException;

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
    private const string ATTEMPTAREA = 'attemptasset';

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
        global $DB;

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

        $storage = get_file_storage();
        $DB->mark_tables_for_primary('files');
        $file = $storage->get_file($contextid, 'mod_smoothlingua', self::FILEAREA, $assetid, '/', $filename);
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

        if (!in_array($filearea, [self::FILEAREA, self::ATTEMPTAREA], true) || !$context instanceof context_module || $cm->modname !== 'smoothlingua'
                || (int) $context->instanceid !== (int) $cm->id || (int) $context->id !== (int) $cm->context->id
                || (int) ($course->id ?? 0) <= 0 || (int) $course->id !== (int) $cm->course
                || (int) $cm->instance <= 0) {
            return false;
        }
        if ($filearea === self::ATTEMPTAREA) {
            return self::can_view($course, $cm, $context) && self::serve_attempt($cm, (int) $USER->id, $args, $forcedownload);
        }
        if (!array_is_list($args) || count($args) !== 2 || (!is_string($args[0]) && !is_int($args[0]))
                || !is_string($args[1])) {
            return false;
        }
        $assetid = (int) $args[0];
        if ($assetid <= 0 || (string) $assetid !== (string) $args[0] || !self::can_view($course, $cm, $context)) {
            return false;
        }

        if (preg_match(self::FILENAME_PATTERN, $args[1]) !== 1) {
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

    /** Копирует подтверждённое вложение в транзакции приёма обычной попытки. */
    public static function copy_to_attempt(
        int $contextid,
        int $attemptid,
        int $userid,
        int $token,
        array $asset,
    ): array {
        $file = self::resolve($contextid, $asset);
        $extension = pathinfo($asset['filename'], PATHINFO_EXTENSION);
        $name = 'a' . $token . '.' . ($extension === '' ? 'bin' : $extension);
        $role = $asset['datarole'] ?? 'body';
        if ($file === null || !self::valid_attempt_filename($name, $token)
                || (int) $file->get_filesize() > deadline::profile()['maxassetbytes']
                || !self::valid_attempt_mimetype($name, $role, $file->get_mimetype())) {
            throw new UnexpectedValueException('Invalid SmoothLingua attempt asset.');
        }
        $metadata = [
            'token' => $token, 'filename' => $name, 'role' => $role, 'mimetype' => $file->get_mimetype(),
            'sizebytes' => (int) $file->get_filesize(), 'contenthash' => $file->get_contenthash(),
            'sourcefilename' => $asset['sourcefilename'],
        ];
        $copy = get_file_storage()->create_file_from_storedfile([
            'contextid' => $contextid, 'component' => 'mod_smoothlingua', 'filearea' => self::ATTEMPTAREA,
            'itemid' => $attemptid, 'filepath' => '/', 'filename' => $name, 'userid' => $userid,
        ], $file);
        $root = get_file_storage()->get_file($contextid, 'mod_smoothlingua', self::ATTEMPTAREA, $attemptid, '/', '.');
        if (!self::matches_attempt_asset($copy, $contextid, $attemptid, $userid, $metadata)
                || $root === false || !$root->is_directory() || $root->get_referencefileid() !== null
                || (int) $root->get_status() !== 0 || (int) $root->get_userid() !== $userid) {
            throw new UnexpectedValueException('Invalid SmoothLingua attempt asset.');
        }
        return $metadata;
    }

    /** Строит URL из подтверждённого манифеста и способа допуска. */
    public static function attempt_url(
        int $contextid,
        int $attemptid,
        string $filename,
        array $params,
        bool $forcedownload = false,
    ): moodle_url {
        $url = moodle_url::make_pluginfile_url(
            $contextid, 'mod_smoothlingua', self::ATTEMPTAREA, $attemptid, '/', $filename, $forcedownload,
        );
        $url->params($params);
        return $url;
    }

    /** Проверяет каноническое имя без произвольных участков пути. */
    public static function valid_attempt_filename(string $name, ?int $token = null): bool {
        return preg_match('/\Aa([1-9][0-9]*)\.[a-z0-9]{1,16}\z/D', $name, $match) === 1
            && (string) (int) $match[1] === $match[1] && ($token === null || (int) $match[1] === $token);
    }

    /** Применяет к копии политику MIME опубликованного файла. */
    public static function valid_attempt_mimetype(string $filename, string $role, string $mimetype): bool {
        return in_array($role, ['body', 'before', 'after', 'hint', 'script', 'subtitles', 'title'], true)
            && ($mimetype === 'application/octet-stream'
                || self::inline_mimetype('asset.' . pathinfo($filename, PATHINFO_EXTENSION), $role) === $mimetype);
    }

    /** Выдаёт точный файл или фиксирует итоговый отказ HTTP-запроса проверяющего. */
    private static function serve_attempt(cm_info $cm, int $userid, array $args, bool $forcedownload): bool {
        $rawreview = $_GET['reviewid'] ?? null;
        $reviewid = $rawreview === null ? null : (int) (is_string($rawreview) ? $rawreview : 0);
        $stage = $_GET['stage'] ?? null;
        $auditkind = in_array($stage, ['peer', 'teacher'], true) ? $stage : 'work';
        $reason = 'invalid_input';
        if (array_is_list($args) && count($args) === 2 && (is_string($args[0]) || is_int($args[0])) && is_string($args[1])
                && ($attemptid = (int) $args[0]) > 0 && (string) $attemptid === (string) $args[0]
                && self::valid_attempt_filename($args[1]) && !array_key_exists('viewnonce', $_GET)
                && ($rawreview === null || ($reviewid > 0 && (string) $reviewid === $rawreview))
                && ($stage === null || ($reviewid !== null && $auditkind !== 'work'))) {
            $reason = 'denied';
            try {
                $result = self::read_attempt($cm, $userid, $attemptid, $args[1], $reviewid, $stage);
            } catch (UnexpectedValueException | moodle_exception $failure) {
                if ($stage === null && $failure instanceof moodle_exception) {
                    throw $failure;
                }
                $result = null;
                $reason = 'technical_failure';
            }
            if ($result !== null) {
                self::send($result['file'], $result['sourcefilename'], $forcedownload);
            }
        }
        if ($stage !== null && $userid > 0 && !isguestuser($userid)) {
            audit::failed($cm, $userid, 'read', $auditkind, $reason);
        }
        return false;
    }

    /** Повторно проверяет допуск автора или действующую позицию и читает только точный файл. */
    private static function read_attempt(
        cm_info $cm,
        int $userid,
        int $attemptid,
        string $filename,
        ?int $reviewid,
        ?string $stage,
    ): ?array {
        if ($stage !== null) {
            $member = review_access::for_source($cm, $userid, $reviewid, $stage, $attemptid);
            if ($member === null || $member['speaking']) {
                return null;
            }
            $owner = $member['userid'];
        } else {
            $history = work::read_history_attempt($cm, $userid, $attemptid, details: false);
            if ($history === null || isset($history['speaking'])
                    || ($reviewid !== null && review_result::for_attempt($cm, $userid, $attemptid, $reviewid) === null)) {
                return null;
            }
            $owner = $userid;
        }

        $asset = review_snapshot::manifest($attemptid)['files'][$filename] ?? null;
        if ($asset === null) {
            return null;
        }
        $file = self::read_attempt_file((int) $cm->context->id, $attemptid, $owner, $asset);
        if ($file === null) {
            throw new UnexpectedValueException('Unavailable SmoothLingua saved file.');
        }
        return ['file' => $file, 'sourcefilename' => $asset['sourcefilename']];
    }

    /** Читает точный файл из уже подтверждённого манифеста допущенной работы. */
    public static function read_attempt_file(int $contextid, int $attemptid, int $owner, array $asset): ?stored_file {
        global $DB;
        $DB->mark_tables_for_primary('files');
        $file = get_file_storage()->get_file(
            $contextid, 'mod_smoothlingua', self::ATTEMPTAREA, $attemptid, '/', $asset['filename'],
        );
        return $file !== false && self::matches_attempt_asset($file, $contextid, $attemptid, $owner, $asset) ? $file : null;
    }

    /** Сверяет владельца, точный ключ File API и сохранённые метаданные файла. */
    private static function matches_attempt_asset(stored_file $file, int $contextid, int $attemptid, int $owner, array $asset): bool {
        return !$file->is_directory() && !$file->is_external_file() && $file->get_referencefileid() === null
            && (int) $file->get_status() === 0
            && (int) $file->get_userid() === $owner && (int) $file->get_contextid() === $contextid
            && $file->get_component() === 'mod_smoothlingua' && $file->get_filearea() === self::ATTEMPTAREA
            && (int) $file->get_itemid() === $attemptid && $file->get_filepath() === '/'
            && $file->get_filename() === $asset['filename'] && $file->get_mimetype() === $asset['mimetype']
            && (int) $file->get_filesize() === $asset['sizebytes'] && $file->get_contenthash() === $asset['contenthash'];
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
                return self::read_primary_file($cm, $context, $userid, $assetid, $filename, $viewnonce);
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
                    'invalidcontentlink' => ['contentreadfailure', 'invalidcontent'],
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
     * Сверяет допуск ветви и файл на основной БД до передачи байтов.
     *
     * @param cm_info $cm Допущенный элемент курса.
     * @param context_module $context Проверенный контекст элемента курса.
     * @param int $userid ID текущего пользователя Moodle.
     * @param int $assetid ID запрошенного вложения.
     * @param string $filename Точное каноническое имя из URL.
     * @param string|null $viewnonce Предъявленный локатор временного просмотра.
     * @return array{file:stored_file,sourcefilename:string}|null Подтверждённый файл и его исходное имя.
     */
    private static function read_primary_file(
        cm_info $cm,
        context_module $context,
        int $userid,
        int $assetid,
        string $filename,
        ?string $viewnonce,
    ): ?array {
        global $DB;

        $transaction = $DB->want_read_replica() && !$DB->is_transaction_started() ? $DB->start_delegated_transaction() : null;
        try {
            $snapshot = snapshot::read($cm, $context, $userid);
            if ($viewnonce !== null) {
                $snapshot->use_view($viewnonce);
            }
            $result = self::read_pinned_file($snapshot, $context, $assetid, $filename);
        } catch (Throwable $exception) {
            $transaction?->rollback($exception);
            throw $exception;
        }
        $transaction?->allow_commit();
        return $result;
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
    public static function valid_source_filename(string $filename): bool {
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
        return !$file->is_directory() && !$file->is_external_file() && $file->get_referencefileid() === null
            && (int) $file->get_status() === 0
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
