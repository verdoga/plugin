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

namespace mod_smoothlingua\local\review;

use mod_smoothlingua\local\content\identity;
use core\lock\lock;
use core\lock\lock_config;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\content\deletion_fence;
use moodle_exception;
use Throwable;

/**
 * Выполняет запись маршрута под штатными блокировками владельцев в едином порядке.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class fences {
    /**
     * Вызывает операцию с повторным доказательством на записывающем соединении.
     *
     * @template T
     * @param int $courseid Исходный курс.
     * @param string $lessonsourcekey Ключ урока.
     * @param int|null $assignmentid Привязка владельца, в том числе для личной совместной попытки.
     * @param string $scopekey Область проверяемой версии.
     * @param callable():T $write Изменение в делегированной транзакции.
     * @return T Результат операции.
     */
    public static function write(
        int $courseid,
        string $lessonsourcekey,
        ?int $assignmentid,
        string $scopekey,
        callable $write,
    ): mixed {
        global $DB;

        $locks = [];
        try {
            $locks[] = self::require_lock(deletion_fence::lock_course($courseid, 0, 30));
            $publication = lock_config::get_lock_factory('mod_smoothlingua_import');
            $locks[] = self::require_lock($publication->get_lock(identity::lesson_lock_key($courseid, $lessonsourcekey), 0, 30));
            if ($assignmentid !== null) {
                $locks[] = self::require_lock(cycle::lock_assignment($assignmentid));
            }
            $review = lock_config::get_lock_factory('mod_smoothlingua_review');
            $locks[] = self::require_lock($review->get_lock($scopekey, 0, 30));

            $transaction = $DB->start_delegated_transaction();
            try {
                $result = $write();
                $transaction->allow_commit();
                return $result;
            } catch (Throwable $exception) {
                $transaction->rollback($exception);
                throw $exception;
            }
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * @param Throwable $exception Сбой при выполнении защищённой операции.
     * @return bool Захват занят и может быть повторён.
     */
    public static function is_busy(Throwable $exception): bool {
        return $exception instanceof moodle_exception && $exception->module === 'mod_smoothlingua'
            && $exception->errorcode === 'temporarilyunavailable';
    }

    /**
     * @param lock|false $handle Полученная блокировка.
     * @return lock Блокировка или ошибка для повтора задачи.
     */
    private static function require_lock(lock|false $handle): lock {
        if ($handle === false) {
            throw new moodle_exception('temporarilyunavailable', 'mod_smoothlingua');
        }
        return $handle;
    }
}
