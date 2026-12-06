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
use core\exception\moodle_exception;
use core\exception\require_login_exception;
use core\session\manager;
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
        if ($filearea !== self::FILEAREA || $context->contextlevel !== CONTEXT_MODULE || $cm->modname !== 'smoothlingua'
                || (int) $context->instanceid !== (int) $cm->id || (int) $context->id !== (int) $cm->context->id
                || (int) ($course->id ?? 0) <= 0 || (int) $course->id !== (int) $cm->course
                || (int) $cm->instance <= 0) {
            return false;
        }
        if (!array_is_list($args) || count($args) !== 2 || (!is_string($args[0]) && !is_int($args[0]))
                || !is_string($args[1]) || preg_match('/\Aasset(?:\.[a-z0-9]{1,16})?\z/', $args[1]) !== 1) {
            return false;
        }
        $assetid = (int) $args[0];
        if ($assetid <= 0 || (string) $assetid !== (string) $args[0] || !self::can_view($course, $cm, $context)) {
            return false;
        }

        $asset = self::current_asset((int) $course->id, (int) $cm->instance, $assetid);
        if ($asset === false || $asset->filename !== $args[1]) {
            return false;
        }
        $contextid = (int) $context->id;
        $file = get_file_storage()->get_file($contextid, 'mod_smoothlingua', self::FILEAREA, $assetid, '/', $asset->filename);
        if ($file === false || !self::matches_asset($file, $contextid, $asset)) {
            return false;
        }

        $mimetype = $file->get_mimetype();
        $inline = self::inline_mimetype($asset);
        if ($mimetype !== 'application/octet-stream' && ($inline === null || $mimetype !== $inline)) {
            return false;
        }
        manager::write_close();
        header('X-Content-Type-Options: nosniff');
        send_stored_file($file, 0, 0, $forcedownload || $mimetype === 'application/octet-stream');
        return false;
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
        } catch (require_login_exception) {
            return false;
        } catch (moodle_exception $exception) {
            if (in_array($exception->errorcode, [
                'activityisscheduledfordeletion',
                'deletingcourseasynchronously_exception',
                'forcepasswordchangenotice',
                'loginasonecourse',
                'nopasswordchangeforced',
                'sitepolicynotagreed',
                'usernotfullysetup',
            ], true)) {
                return false;
            }
            throw $exception;
        }

        return $cm->uservisible && has_capability('mod/smoothlingua:view', $context);
    }

    /**
     * Читает вложение по снимку текущей публикации указанного экземпляра.
     *
     * @param int $courseid ID курса.
     * @param int $instanceid ID экземпляра SmoothLingua из course_modules.
     * @param int $assetid ID запрошенного вложения.
     * @return stdClass|false Метаданные опубликованного вложения или false.
     */
    private static function current_asset(int $courseid, int $instanceid, int $assetid): stdClass|false {
        global $DB;

        $sql = "SELECT a.id, a.filename, a.filesize, a.contenthash, d.datarole
                  FROM {smoothlingua} s
                  JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = s.course
                  JOIN {smoothlingua_content} c ON c.id = l.currentcontentid AND c.lessonid = l.id
                  JOIN {smoothlingua_nodecontent} n ON n.contentid = c.id
                  JOIN {smoothlingua_data} d ON d.nodecontentid = n.id
                  JOIN {smoothlingua_asset} a ON a.dataid = d.id
                 WHERE s.id = :instanceid AND s.course = :courseid
                   AND c.status = :status AND c.version > 0
                   AND d.datatype = :datatype AND a.id = :assetid";
        return $DB->get_record_sql($sql, [
            'instanceid' => $instanceid,
            'courseid' => $courseid,
            'status' => 'published',
            'datatype' => 'media',
            'assetid' => $assetid,
        ]);
    }

    /**
     * Сверяет полный ключ и метаданные байтов File API с опубликованным вложением.
     *
     * @param stored_file $file Запись Moodle File API.
     * @param int $contextid ID контекста элемента курса.
     * @param stdClass $asset Метаданные опубликованного вложения.
     * @return bool Соответствие сохранённому вложению.
     */
    private static function matches_asset(stored_file $file, int $contextid, stdClass $asset): bool {
        return !$file->is_directory() && !$file->is_external_file() && (int) $file->get_status() === 0
            && (int) $file->get_contextid() === $contextid && $file->get_component() === 'mod_smoothlingua'
            && $file->get_filearea() === self::FILEAREA && (int) $file->get_itemid() === (int) $asset->id
            && $file->get_filepath() === '/' && $file->get_filename() === $asset->filename
            && $asset->filesize !== null && (int) $asset->filesize >= 0
            && (int) $file->get_filesize() === (int) $asset->filesize
            && is_string($asset->contenthash) && preg_match('/\A[0-9a-f]{40}\z/', $asset->contenthash) === 1
            && $file->get_contenthash() === $asset->contenthash;
    }

    /**
     * Ограничивает inline типом, который staging подтвердил по содержимому для этого имени и роли.
     *
     * @param stdClass $asset Каноническое имя вложения и роль media-данных.
     * @return string|null Допустимый MIME записи File API для inline.
     */
    private static function inline_mimetype(stdClass $asset): ?string {
        return match ($asset->filename) {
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
            'asset.vtt' => $asset->datarole === 'subtitles' ? 'text/vtt' : null,
            default => null,
        };
    }
}
