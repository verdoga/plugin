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

use core\task\manager;
use mod_smoothlingua\task\process_import_piece;
use stdClass;

/**
 * Ставит исполнителей порций в штатную очередь Moodle и проверяет их состояние.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class queue {
    /**
     * Ставит новый экземпляр задачи, в том числе при переносе той же порции.
     *
     * Вызывающий под блокировкой задания сохраняет возвращённый taskid в той же
     * транзакции, что и результат перехода порции. Этот ID определяет допущенного исполнителя.
     *
     * @param int $pieceid Идентификатор порции импорта.
     * @param int $nextruntime Время запуска или 0 для немедленной постановки.
     * @param int $attemptsavailable Оставшиеся попытки исполнителя.
     * @return int Идентификатор нового экземпляра задачи.
     * @throws \moodle_exception Если Moodle отклонил постановку задачи.
     */
    public static function enqueue(int $pieceid, int $nextruntime = 0, int $attemptsavailable = 5): int {
        if ($pieceid <= 0 || $nextruntime < 0 || $attemptsavailable < 0) {
            throw new \coding_exception('Invalid import piece task parameters.');
        }

        $task = self::task($pieceid);
        if ($nextruntime !== 0) {
            $task->set_next_run_time($nextruntime);
        }
        $task->set_attempts_available($attemptsavailable);

        // Перенос получает новый ID, даже если исходный экземпляр ещё выполняется.
        $taskid = manager::queue_adhoc_task($task, false);
        if ($taskid === false) {
            throw new \moodle_exception('importio', 'mod_smoothlingua');
        }
        return (int) $taskid;
    }

    /**
     * Читает запись очереди только для допущенного исполнителя порции.
     *
     * Вызывающий сверяет разрешённый taskid под блокировкой задания. В выборку
     * входят исчерпанные задачи, чтобы восстановитель мог учесть их состояние.
     *
     * @param int $pieceid Идентификатор порции импорта.
     * @param int $taskid Разрешённый идентификатор задачи Moodle.
     * @return stdClass|null Запись Moodle с id, timestarted, nextruntime и attemptsavailable либо NULL.
     */
    public static function find(int $pieceid, int $taskid): ?stdClass {
        global $DB;

        if ($pieceid <= 0 || $taskid <= 0) {
            return null;
        }

        $expected = manager::record_from_adhoc_task(self::task($pieceid));
        $DB->mark_tables_for_primary('task_adhoc');
        $record = $DB->get_record('task_adhoc', [
            'id' => $taskid, 'classname' => $expected->classname, 'component' => $expected->component,
        ], 'id, timestarted, nextruntime, attemptsavailable, customdata');
        if ($record === false || json_decode($record->customdata ?? '', true) !== ['pieceid' => $pieceid]) {
            return null;
        }
        return $record;
    }

    /**
     * Формирует одинаковый payload для постановки и поиска задачи.
     *
     * @param int $pieceid Идентификатор порции импорта.
     * @return process_import_piece Исполнитель с заданной идентичностью в очереди.
     */
    private static function task(int $pieceid): process_import_piece {
        $task = new process_import_piece();
        $task->set_component('mod_smoothlingua');
        $task->set_custom_data(['pieceid' => $pieceid]);
        return $task;
    }
}
