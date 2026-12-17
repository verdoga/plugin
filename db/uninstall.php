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
 * Очистка рабочих файлов и пользовательских настроек при деинсталляции SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\moodle_exception;
use mod_smoothlingua\local\import\workspace_path;

defined('MOODLE_INTERNAL') || die();

/**
 * Удаляет рабочие файлы импорта и настройки показа до общей очистки данных в Moodle.
 *
 * @return bool Признак завершённой очистки.
 * @throws moodle_exception Если путь небезопасен или удаление завершилось ошибкой.
 */
function xmldb_smoothlingua_uninstall(): bool {
    global $DB;

    try {
        $directory = workspace_path::spool();
        $stat = workspace_path::directory($directory, 'cleanspool');
        if ($stat !== null) {
            mod_smoothlingua_remove_import_spool($directory, $stat);
        }
    } catch (moodle_exception $failure) {
        throw new moodle_exception('cannotdeletefile', 'error', '', null, 'mod_smoothlingua/imports', $failure);
    }

    $preferences = ['smoothlingua_hidecompleted', 'smoothlingua_autoexpand'];
    $DB->delete_records_list('user_preferences', 'name', $preferences);
    // Штатный API также очищает значения, уже загруженные в текущем сеансе.
    foreach ($preferences as $name) {
        unset_user_preference($name);
    }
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
