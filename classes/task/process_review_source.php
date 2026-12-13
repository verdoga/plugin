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
 * Постановка принятых учебных источников на ручную проверку.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\task;

use context_module;
use core\task\adhoc_task;
use core\task\manager;
use mod_smoothlingua\event\role_cycle_completed;
use mod_smoothlingua\local\review\intake;
use RuntimeException;
use Throwable;

/**
 * Передаёт принятый учебный источник на ручную проверку.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class process_review_source extends adhoc_task {
    /** Сохраняет намерение в транзакции приёма попытки. */
    public static function queue_attempt(int $attemptid): void {
        self::enqueue(['attemptid' => $attemptid], false);
    }

    /** Сохраняет намерение при достижении готовности полного цикла. */
    public static function queue_cycle(int $cmid, int $assignmentid): void {
        self::enqueue(['cmid' => $cmid, 'assignmentid' => $assignmentid], false);
    }

    /** Восстанавливает постановку из штатного события без чтения доказательства и захвата блокировок. */
    public static function on_role_cycle_completed(role_cycle_completed $event): void {
        global $DB;
        $context = $event->get_context();
        $assignmentid = (int) $event->objectid;
        if (!$context instanceof context_module || $assignmentid < 1) {
            return;
        }
        $cmid = (int) $context->instanceid;
        $sql = "SELECT 1
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'smoothlingua'
                  JOIN {smoothlingua} s ON s.id = cm.instance AND s.course = cm.course
                  JOIN {smoothlingua_node} n ON n.lessonid = s.lessonid
                  JOIN {smoothlingua_groupcfg} cfg ON cfg.nodeid = n.id
                  JOIN {smoothlingua_grpassign} a ON a.cfgid = cfg.id
                 WHERE cm.id = :cmid AND a.id = :assignmentid";
        try {
            $ids = ['cmid' => $cmid, 'assignmentid' => $assignmentid];
            if ($DB->record_exists_sql($sql, $ids)) {
                self::enqueue($ids, true);
            }
        } catch (Throwable) {
            error_log('mod_smoothlingua: review cycle notification could not be queued.');
        }
    }

    /** Пробует провести уже принятую попытку после освобождения транзакции и блокировок владельца. */
    public static function after_acceptance(int $attemptid): void {
        global $DB;
        if (!$DB->is_transaction_started()) {
            try {
                intake::accept_attempt($attemptid);
            } catch (Throwable) {
                // Сохранённое задание повторит операцию.
            }
        }
    }

    /** Возвращает название задачи Moodle. */
    public function get_name(): string {
        return get_string('processreviewsource', 'mod_smoothlingua');
    }

    /** Повторяет чтение и обработку одного принятого источника. */
    public function execute(): void {
        $data = (array) $this->get_custom_data();
        self::validate_ids($data);
        if (isset($data['attemptid'])) {
            intake::accept_attempt($data['attemptid']);
        } else {
            intake::accept_cycle($data['cmid'], $data['assignmentid']);
        }
    }

    /** Проверяет ровно один из канонических ключей задачи. */
    private static function validate_ids(array $ids): void {
        $keys = array_keys($ids);
        sort($keys, SORT_STRING);
        if ($keys !== ['attemptid'] && $keys !== ['assignmentid', 'cmid']) {
            throw new RuntimeException('Invalid SmoothLingua review source task.');
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new RuntimeException('Invalid SmoothLingua review source task.');
            }
        }
    }

    /** Вставляет общую задачу с положительным подтверждением от Moodle. */
    private static function enqueue(array $ids, bool $checkforexisting): void {
        self::validate_ids($ids);
        $task = new self();
        $task->set_custom_data($ids);
        $queued = manager::queue_adhoc_task($task, $checkforexisting);
        if (!is_int($queued) || $queued < 1) {
            throw new RuntimeException('SmoothLingua review source task could not be queued.');
        }
    }
}
