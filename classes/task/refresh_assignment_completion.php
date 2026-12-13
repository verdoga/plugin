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
 * Пересчёт выполнения после фиксации работ и назначений.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\task;

use coding_exception;
use context_module;
use core\exception\moodle_exception;
use core\task\adhoc_task;
use core\task\manager;
use mod_smoothlingua\completion\custom_completion;

/**
 * Выполняет пересчёт субъекта либо очередной порции учащихся урока.
 */
final class refresh_assignment_completion extends adhoc_task {
    /** @var int Число учащихся урока в одной порции. */
    private const int BATCH_SIZE = 50;

    /**
     * Обрабатывает ровно один из двух согласованных форматов полезной нагрузки.
     */
    #[\Override]
    public function execute(): void {
        $data = (array) $this->get_custom_data();
        if (count($data) !== 2 || !is_int($data['cmid'] ?? null) || $data['cmid'] <= 0) {
            throw new coding_exception('Invalid SmoothLingua completion task data');
        }
        if (is_int($data['userid'] ?? null) && $data['userid'] > 0) {
            custom_completion::refresh($data['cmid'], $data['userid']);
        } else if (is_int($data['afteruserid'] ?? null) && $data['afteruserid'] >= 0) {
            self::refresh_batch($data['cmid'], $data['afteruserid']);
        } else {
            throw new coding_exception('Invalid SmoothLingua completion task subject');
        }
    }

    /**
     * Читает курсором активных учащихся и обновляет необходимую порцию.
     *
     * @param int $cmid Элемент SmoothLingua.
     * @param int $afteruserid Последний обработанный ID пользователя.
     */
    private static function refresh_batch(int $cmid, int $afteruserid): void {
        global $DB;

        $context = context_module::instance($cmid, IGNORE_MISSING);
        if ($context === false || !self::is_smoothlingua($cmid)) {
            return;
        }
        [$sql, $params] = get_enrolled_sql($context, 'mod/smoothlingua:submit', onlyactive: true);
        $users = $DB->get_records_sql(
            "SELECT e.id FROM ($sql) e WHERE e.id > :afteruserid ORDER BY e.id",
            $params + ['afteruserid' => $afteruserid],
            0,
            self::BATCH_SIZE + 1,
        );
        foreach (array_slice(array_keys($users), 0, self::BATCH_SIZE) as $userid) {
            $afteruserid = (int) $userid;
            custom_completion::refresh($cmid, $afteruserid);
        }
        if (count($users) > self::BATCH_SIZE) {
            $next = new self();
            $next->set_custom_data(['cmid' => $cmid, 'afteruserid' => $afteruserid]);
            if (manager::queue_adhoc_task($next, false) === false) {
                throw new moodle_exception('temporarilyunavailable', 'mod_smoothlingua');
            }
        }
    }

    /**
     * Проверяет тип и отсутствие удаления по текущей строке элемента.
     *
     * @param int $cmid ID элемента.
     * @return bool Это действующий элемент SmoothLingua.
     */
    private static function is_smoothlingua(int $cmid): bool {
        global $DB;

        return $DB->record_exists_sql(
            "SELECT 1
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.id = :cmid AND m.name = :name AND cm.deletioninprogress = 0",
            ['cmid' => $cmid, 'name' => 'smoothlingua'],
        );
    }
}
