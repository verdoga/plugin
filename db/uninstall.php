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

/**
 * Адресная очистка при деинсталляции SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\moodle_exception;
use mod_smoothlingua\local\import\workspace_path;
use mod_smoothlingua\local\preference\profile;

defined('MOODLE_INTERNAL') || die();

/**
 * Удаляет рабочие файлы, личные настройки, переключатели провайдеров и связи критериев.
 *
 * @return bool Признак завершённой очистки.
 * @throws moodle_exception Если путь небезопасен или удаление завершилось ошибкой.
 */
function xmldb_smoothlingua_uninstall(): bool {
    global $CFG;

    try {
        $directory = workspace_path::spool();
        $stat = workspace_path::directory($directory, 'cleanspool');
        if ($stat !== null) {
            mod_smoothlingua_remove_import_spool($directory, $stat);
        }
    } catch (moodle_exception $failure) {
        throw new moodle_exception('cannotdeletefile', 'error', '', null, 'mod_smoothlingua/imports', $failure);
    }

    mod_smoothlingua_unset_profile_preferences();
    require_once($CFG->libdir . '/messagelib.php');
    foreach (array_keys(message_get_providers_from_file('mod_smoothlingua')) as $provider) {
        unset_config('mod_smoothlingua_' . $provider . '_disable', 'message');
    }
    mod_smoothlingua_delete_activity_criteria();
    return true;
}

/**
 * Удаляет проверенный каталог и его содержимое, не переходя по символическим ссылкам.
 *
 * @param string $path Канонический путь объекта рабочей области.
 * @param array $stat Проверенные метаданные объекта без перехода по ссылке.
 * @throws moodle_exception Если каталог или его содержимое невозможно удалить.
 */
function mod_smoothlingua_remove_import_spool(string $path, array $stat): void {
    $operation = 'cleanspool';
    if (($stat['mode'] & workspace_path::TYPE) === workspace_path::DIRECTORY) {
        workspace_path::check_directory($path, $stat, $operation);
        $directory = @opendir($path);
        if ($directory === false) {
            throw new moodle_exception('importio', 'mod_smoothlingua');
        }
        try {
            while (($entry = readdir($directory)) !== false) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $child = $path . '/' . $entry;
                $info = workspace_path::entry($child, $operation);
                if ($info !== null) {
                    mod_smoothlingua_remove_import_spool($child, $info);
                }
            }
        } finally {
            closedir($directory);
        }
    }
    workspace_path::remove($path, $stat, $operation);
}

/**
 * Удаляет сохранённые настройки профиля со штатным перечитыванием сеансов.
 */
function mod_smoothlingua_unset_profile_preferences(): void {
    global $DB, $USER;

    $DB->mark_tables_for_primary('user_preferences');
    $preferences = array_keys(profile::privacy_metadata());
    [$names, $params] = $DB->get_in_or_equal($preferences, SQL_PARAMS_NAMED, 'slpreference');
    $params['afterid'] = 0;
    $limit = 200;
    do {
        $records = $DB->get_records_select(
            'user_preferences', "id > :afterid AND name $names", $params, 'id', 'id, userid, name', 0, $limit,
        );
        foreach ($records as $record) {
            $params['afterid'] = (int) $record->id;
            if (in_array($record->name, $preferences, true)) {
                unset_user_preference($record->name, (int) $record->userid);
            }
        }
    } while (count($records) === $limit);

    // Учитываем сохранённый в текущем сеансе снимок даже после удаления строки другим сеансом.
    foreach ($preferences as $name) {
        unset($USER->preference[$name]);
    }
}

/**
 * Удаляет действующие критерии курса до штатного удаления принадлежащих модулю CM.
 */
function mod_smoothlingua_delete_activity_criteria(): void {
    global $CFG, $DB;

    require_once($CFG->libdir . '/completionlib.php');
    require_once($CFG->dirroot . '/completion/criteria/completion_criteria_activity.php');
    $DB->mark_tables_for_primary('course_completion_criteria', 'course_modules', 'modules');
    $sql = 'SELECT cc.id, cc.course, cc.moduleinstance
              FROM {course_completion_criteria} cc
              JOIN {course_modules} cm ON cm.id = cc.moduleinstance AND cm.course = cc.course
              JOIN {modules} m ON m.id = cm.module AND m.name = cc.module
             WHERE cc.criteriatype = :activity AND cc.module = :modname AND cc.id > :afterid
          ORDER BY cc.id';
    $params = ['activity' => COMPLETION_CRITERIA_TYPE_ACTIVITY, 'modname' => 'smoothlingua', 'afterid' => 0];
    $limit = 200;
    do {
        $records = $DB->get_records_sql($sql, $params, 0, $limit);
        foreach ($records as $record) {
            $params['afterid'] = (int) $record->id;
            $criterion = completion_criteria_activity::fetch([
                'id' => $record->id,
                'course' => $record->course,
                'module' => $params['modname'],
                'moduleinstance' => $record->moduleinstance,
            ]);
            if ($criterion !== false && !$criterion->delete()) {
                throw new moodle_exception('cannotdeleteactivitycriterion', 'mod_smoothlingua');
            }
        }
    } while (count($records) === $limit);
}
