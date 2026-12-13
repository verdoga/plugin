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
 * Очистка рабочей области при деинсталляции SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\moodle_exception;

defined('MOODLE_INTERNAL') || die();

/**
 * Удаляет рабочие файлы импорта до общей очистки данных в Moodle.
 *
 * @return bool Признак завершённой очистки.
 * @throws moodle_exception Если путь небезопасен или удаление завершилось ошибкой.
 */
function xmldb_smoothlingua_uninstall(): bool {
    global $CFG;

    clearstatcache(true);
    $directory = $CFG->dataroot;
    foreach (['mod_smoothlingua', 'imports'] as $segment) {
        // Без доступа к родителю lstat не отличает отсутствующий путь от недоступного.
        if (@stat($directory . DIRECTORY_SEPARATOR . '.') === false) {
            throw new moodle_exception('cannotdeletefile', 'error', '', null, 'mod_smoothlingua/imports: inaccessible parent');
        }
        $directory = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $segment;
        if (@lstat($directory) === false) {
            return true;
        }
        if (is_link($directory) || !is_dir($directory) || realpath($directory) !== $directory) {
            throw new moodle_exception('cannotdeletefile', 'error', '', null, 'mod_smoothlingua/imports: invalid directory');
        }
    }

    mod_smoothlingua_remove_import_spool($directory);
    return true;
}

/**
 * Удаляет проверенный каталог и его содержимое, не переходя по символическим ссылкам.
 *
 * @param string $directory Канонический путь рабочего каталога импорта.
 * @throws moodle_exception Если каталог или его содержимое невозможно удалить.
 */
function mod_smoothlingua_remove_import_spool(string $directory): void {
    try {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $path = $entry->getPathname();
            $removed = !$entry->isLink() && $entry->isDir() ? @rmdir($path) : @unlink($path);
            if (!$removed) {
                throw new moodle_exception('cannotdeletefile', 'error', '', null, 'mod_smoothlingua/imports: entry removal failed');
            }
        }
    } catch (UnexpectedValueException $exception) {
        throw new moodle_exception('cannotdeletefile', 'error', '', null, 'mod_smoothlingua/imports: traversal failed', $exception);
    }

    if (!@rmdir($directory)) {
        throw new moodle_exception('cannotdeletefile', 'error', '', null, 'mod_smoothlingua/imports: directory removal failed');
    }
}
