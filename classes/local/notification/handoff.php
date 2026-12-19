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

namespace mod_smoothlingua\local\notification;

use Closure;
use core\exception\coding_exception;
use core\message\message;
use RuntimeException;
use Throwable;

/**
 * Фиксирует уведомление Moodle и предметную квитанцию одной транзакцией.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class handoff {
    /**
     * Передаёт проверенное сообщение ядру под ограждением вызывающего.
     *
     * На границе commit вызывающий сверяет квитанцию с primary, прежде чем разрешить повтор.
     *
     * @param message $message Уведомление с явным получателем.
     * @param Closure(int): void $acknowledge Записывает ID ядра через DML в этой транзакции.
     * @return int Положительный ID уведомления Moodle.
     * @throws Throwable Сбой вызова API, записи квитанции или выхода из commit.
     */
    public static function send(message $message, Closure $acknowledge): int {
        global $DB;

        if ($DB->is_transaction_started()) {
            throw new coding_exception('Notification handoff requires its own transaction');
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            $notificationid = message_send($message);
            if ($notificationid === false || (int) $notificationid < 1) {
                throw new RuntimeException('handoff_failed');
            }
            $acknowledge((int) $notificationid);
        } catch (Throwable $failure) {
            $transaction->rollback($failure);
        }

        // Moodle может выбросить исключение процессора уже после принятого commit.
        $transaction->allow_commit();
        return (int) $notificationid;
    }
}
