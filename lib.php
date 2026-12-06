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
 * Точки входа SmoothLingua для жизненного цикла элемента курса и выдачи файлов.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use mod_smoothlingua\local\content\asset_file;
use mod_smoothlingua\local\content\cleanup;
use mod_smoothlingua\local\content\text_storage;

defined('MOODLE_INTERNAL') || die();

/**
 * Объявляет поддерживаемые возможности элемента курса.
 *
 * @param string $feature Идентификатор возможности Moodle.
 * @return bool|string|null Поддержка, назначение элемента или NULL для остальных возможностей.
 */
function smoothlingua_supports($feature) {
    return match ($feature) {
        FEATURE_MOD_INTRO, FEATURE_SHOW_DESCRIPTION => true,
        FEATURE_MOD_PURPOSE => MOD_PURPOSE_CONTENT,
        FEATURE_BACKUP_MOODLE2 => false,
        default => null,
    };
}

/**
 * Создаёт экземпляр для подготовленного урока в транзакции add_moduleinfo() под блокировками импорта.
 *
 * @param stdClass $data Данные элемента курса с серверными идентификаторами lessonid и importlessonid.
 * @param moodleform_mod|null $mform Форма Moodle. Новый урок создаётся только операцией импорта.
 * @return int Идентификатор созданного экземпляра.
 */
function smoothlingua_add_instance($data, $mform = null) {
    global $DB, $USER;

    if ($mform !== null || !is_int($data->lessonid ?? null) || $data->lessonid <= 0
            || !is_int($data->importlessonid ?? null) || $data->importlessonid <= 0) {
        throw new moodle_exception('manualcreationdisabled', 'mod_smoothlingua');
    }

    $courseid = (int) ($data->course ?? 0);
    $title = smoothlingua_get_addition_title(
        $data->lessonid,
        $data->importlessonid,
        $courseid,
        (int) ($data->coursemodule ?? 0),
        (int) ($USER->id ?? 0),
    );
    $data->name = smoothlingua_instance_name($title);
    $now = time();

    return (int) $DB->insert_record('smoothlingua', [
        'course' => $courseid,
        'lessonid' => $data->lessonid,
        'name' => $data->name,
        'intro' => $data->intro,
        'introformat' => (int) $data->introformat,
        'timecreated' => $now,
        'timemodified' => $now,
    ]);
}

/**
 * Проверяет резервацию и возвращает исходный заголовок подготовленного урока.
 *
 * @param int $lessonid Постоянный идентификатор урока.
 * @param int $importlessonid Идентификатор записи плана.
 * @param int $courseid Идентификатор курса для нового элемента.
 * @param int $cmid Идентификатор ещё не привязанного элемента курса, созданного Moodle.
 * @param int $userid Идентификатор инициатора, от которого выполняется импорт.
 * @return string Полный заголовок подготовленного дерева.
 */
function smoothlingua_get_addition_title(int $lessonid, int $importlessonid, int $courseid, int $cmid, int $userid): string {
    global $DB;

    $sql = "SELECT c.title
              FROM {smoothlingua_lesson} l
              JOIN {smoothlingua_imp_lesson} p ON p.lessonid = l.id AND p.sourcekey = l.sourcekey
              JOIN {smoothlingua_import} i ON i.id = p.importid AND i.courseid = l.courseid
              JOIN {smoothlingua_content} c ON c.importlessonid = p.id AND c.lessonid = l.id AND c.version = p.version
              JOIN {course_modules} cm ON cm.course = l.courseid
              JOIN {modules} m ON m.id = cm.module
             WHERE l.id = :lessonid AND l.courseid = :courseid AND l.currentcontentid IS NULL
               AND p.id = :planid AND p.status = :planstatus AND p.expectedversion IS NULL
               AND p.timeprepared IS NOT NULL AND p.timepublished IS NULL AND p.cmid IS NULL AND p.createdcm = 0
               AND i.mode = :mode AND i.phase = :phase AND i.status = :jobstatus AND i.userid = :userid
               AND c.status = :contentstatus
               AND cm.id = :cmid AND cm.instance = 0 AND m.name = :modname
               AND NOT EXISTS (SELECT 1 FROM {smoothlingua} s WHERE s.lessonid = l.id)";
    $title = $DB->get_field_sql($sql, [
        'lessonid' => $lessonid,
        'courseid' => $courseid,
        'planid' => $importlessonid,
        'planstatus' => 'ready',
        'mode' => 'add',
        'phase' => 'publishing',
        'jobstatus' => 'running',
        'userid' => $userid,
        'contentstatus' => 'ready',
        'cmid' => $cmid,
        'modname' => 'smoothlingua',
    ]);
    if ($title === false) {
        throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
    }
    return text_storage::decode($title);
}

/**
 * Преобразует исходный заголовок в простое имя элемента Moodle.
 *
 * @param string $title Полный заголовок урока.
 * @return string Имя длиной не более 255 символов.
 */
function smoothlingua_instance_name(string $title): string {
    $title = preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', '', fix_utf8($title)) ?? '';
    $name = trim(strip_tags(clean_param($title, PARAM_TEXT)));
    $name = $name === '' ? get_string('modulename', 'mod_smoothlingua') : $name;
    return core_text::substr($name, 0, 255);
}

/**
 * Сохраняет поля экземпляра, редактируемые через штатную форму элемента курса.
 *
 * @param stdClass $data Данные редактирования от Moodle.
 * @param moodleform_mod|null $mform Штатная форма элемента курса.
 * @return bool Существующий экземпляр обновлён.
 */
function smoothlingua_update_instance($data, $mform) {
    global $DB;

    $courseid = (int) ($data->course ?? 0);
    $instanceid = (int) ($data->instance ?? 0);
    $cm = get_coursemodule_from_id('smoothlingua', (int) ($data->coursemodule ?? 0), $courseid);
    if ($cm === false || (int) $cm->instance !== $instanceid
            || !$DB->record_exists('smoothlingua', ['id' => $instanceid, 'course' => $courseid])) {
        return false;
    }

    return $DB->update_record('smoothlingua', [
        'id' => $instanceid,
        'name' => $data->name,
        'intro' => $data->intro,
        'introformat' => (int) $data->introformat,
        'timemodified' => time(),
    ]);
}

/**
 * Удаляет экземпляр и принадлежащие ему данные до удаления контекста Moodle.
 *
 * @param int|string $id Идентификатор экземпляра SmoothLingua из Moodle.
 * @return bool Экземпляр удалён или уже отсутствует.
 */
function smoothlingua_delete_instance($id) {
    return cleanup::delete_instance((int) $id);
}

/**
 * Выдаёт файл текущей публикации через Moodle File API.
 *
 * @param stdClass $course Курс элемента.
 * @param cm_info|stdClass|null $cm Элемент курса, разрешённый Moodle.
 * @param context $context Контекст запроса файла.
 * @param string $filearea Файловая область из URL.
 * @param array $args Аргументы URL после файловой области.
 * @param bool|int $forcedownload Запрос на принудительную загрузку. Moodle передаёт 0 по умолчанию.
 * @param array $options Параметры выдачи Moodle.
 * @return bool Возвращает false при отказе. Успешная выдача завершает HTTP-ответ.
 */
function smoothlingua_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($filearea !== 'lessonasset' || $context->contextlevel !== CONTEXT_MODULE || !$cm) {
        return false;
    }

    $cm = $cm instanceof cm_info ? $cm : cm_info::create($cm);
    return asset_file::serve($course, $cm, $context, $filearea, $args, (bool) $forcedownload, $options);
}
