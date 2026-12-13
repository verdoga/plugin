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

namespace mod_smoothlingua\local\speaking;

use core\clock;
use core\di;
use core\exception\moodle_exception;
use core\task\manager;
use mod_smoothlingua\task\speaking_notification;

/**
 * Фиксирует решение о доставке сообщения каждому получателю при его принятии.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class notification {
    /**
     * Сохраняет квитанцию и ставит задачу в транзакции принятия сообщения.
     *
     * @param int $messageid Только что принятое пользовательское сообщение совместного чата.
     * @param int $recipientid Другой участник проверенного состава.
     * @param int $cmid Элемент курса.
     */
    public static function enqueue(int $messageid, int $recipientid, int $cmid): void {
        global $DB;

        $sql = "SELECT c.nodeid, c.ownerid
                  FROM {smoothlingua_spmsg} m
                  JOIN {smoothlingua_spchat} c ON c.id = m.chatid
                 WHERE m.id = :messageid";
        $chat = $DB->get_record_sql($sql, ['messageid' => $messageid], MUST_EXIST);
        $present = presence::is_current((int) $chat->nodeid, (int) $chat->ownerid, $recipientid);
        $now = di::get(clock::class)->time();
        $receiptid = (int) $DB->insert_record('smoothlingua_spnotify', [
            'messageid' => $messageid,
            'recipientid' => $recipientid,
            'cmid' => $cmid,
            'status' => $present ? 'present' : 'pending',
            'notificationid' => null,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        if (!$present) {
            $task = new speaking_notification();
            $task->set_custom_data(['receiptid' => $receiptid]);
            if (manager::queue_adhoc_task($task, true) === false) {
                throw new moodle_exception('temporarilyunavailable', 'mod_smoothlingua');
            }
        }
    }

    /**
     * Возвращает ненулевые счётчики для уже авторизованного повтора или принятия.
     *
     * @param int $messageid Принятое сообщение текущего автора.
     * @return list<array{status:'pending'|'present'|'skipped'|'sent',count:int}> Итог без данных получателей.
     */
    public static function outcome(int $messageid): array {
        global $DB;

        $sql = "SELECT status, COUNT(1) AS total
                  FROM {smoothlingua_spnotify}
                 WHERE messageid = :messageid
              GROUP BY status";
        $counts = $DB->get_records_sql_menu($sql, ['messageid' => $messageid]);
        $outcome = [];
        foreach (['pending', 'present', 'skipped', 'sent'] as $status) {
            if (isset($counts[$status])) {
                $outcome[] = ['status' => $status, 'count' => (int) $counts[$status]];
            }
        }
        return $outcome;
    }
}
