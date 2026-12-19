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

namespace mod_smoothlingua\external;

use core\context\module as context_module;
use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use mod_smoothlingua\local\player\preferences;

/**
 * Сохраняет один флажок просмотра урока для пользователя сессии Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class set_lesson_preference extends external_api {
    /**
     * Объявляет три обязательных параметра записи.
     *
     * @return external_function_parameters Параметры AJAX-вызова.
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_RAW, 'Десятичная строка ID элемента курса', allownull: NULL_NOT_ALLOWED),
            'flag' => new external_value(PARAM_ALPHANUMEXT, 'Ключ флажка просмотра', allownull: NULL_NOT_ALLOWED),
            'value' => new external_value(PARAM_RAW, 'Строка 0 или 1', allownull: NULL_NOT_ALLOWED),
        ]);
    }

    /**
     * Проверяет запрос и сохраняет настройку допущенного элемента курса.
     *
     * @param mixed $cmid Десятичная строка ID элемента курса без ведущих нулей.
     * @param mixed $flag Один из четырёх ключей настроек просмотра урока.
     * @param mixed $value Новое значение, строго строка '0' либо '1'.
     * @return array{cmid:string,flag:string,value:string} Подтверждённое состояние флажка.
     */
    public static function execute(mixed $cmid, mixed $flag, mixed $value): array {
        global $USER;

        if (!defined('AJAX_SCRIPT') || !AJAX_SCRIPT || WS_SERVER || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            throw new moodle_exception('servicenotavailable', 'webservice');
        }

        ['cmid' => $cmid, 'flag' => $flag, 'value' => $value] = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'flag' => $flag,
            'value' => $value,
        ]);
        if (!is_string($cmid) || preg_match('/\A[1-9][0-9]*\z/', $cmid) !== 1 || (string) (int) $cmid !== $cmid) {
            throw new invalid_parameter_exception('Invalid cmid.');
        }
        if (!in_array($flag, ['hidecompleted', 'autoexpand', 'expandmedia', 'subtitles'], true)) {
            throw new invalid_parameter_exception('Invalid flag.');
        }
        if ($value !== '0' && $value !== '1') {
            throw new invalid_parameter_exception('Invalid value.');
        }

        $userid = (int) ($USER->id ?? 0);
        if (!isloggedin() || $userid <= 0) {
            throw new moodle_exception('servicerequireslogin', 'webservice');
        }
        if (isguestuser()) {
            throw new moodle_exception('guestsarenotallowed');
        }

        [, $cm] = get_course_and_cm_from_cmid((int) $cmid, 'smoothlingua');
        $context = context_module::instance((int) $cmid);
        self::validate_context($context);
        require_capability('mod/smoothlingua:view', $context);

        $saved = preferences::save($cm, $userid, $flag, $value === '1');
        return ['cmid' => $cmid, 'flag' => $flag, 'value' => $saved ? '1' : '0'];
    }

    /**
     * Объявляет точный ответ для принятой записи.
     *
     * @return external_single_structure Подтверждённые значения.
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'cmid' => new external_value(PARAM_RAW, 'Десятичная строка ID элемента курса', allownull: NULL_NOT_ALLOWED),
            'flag' => new external_value(PARAM_ALPHANUMEXT, 'Ключ сохранённого флажка', allownull: NULL_NOT_ALLOWED),
            'value' => new external_value(PARAM_RAW, 'Сохранённая строка 0 или 1', allownull: NULL_NOT_ALLOWED),
        ]);
    }
}
