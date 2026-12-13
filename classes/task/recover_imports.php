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

namespace mod_smoothlingua\task;

use core\task\scheduled_task;
use dml_exception;
use file_exception;
use mod_smoothlingua\local\backup\restore_hold;
use mod_smoothlingua\local\import\deadline;
use mod_smoothlingua\local\import\recovery;

/**
 * Запускает плановое восстановление прерванных импортов Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class recover_imports extends scheduled_task {
    /**
     * Возвращает название задачи в журнале Moodle.
     *
     * @return string Локализованное название задачи.
     */
    public function get_name(): string {
        return get_string('taskrecoverimports', 'mod_smoothlingua');
    }

    /**
     * Убирает временные ссылки Restore и восстанавливает импорты в общем рабочем окне.
     */
    public function execute(): void {
        global $DB;

        $requeststart = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $deadlinens = deadline::from_cli_request(is_float($requeststart) ? $requeststart : 0.0);
        $now = hrtime(true);
        if ($deadlinens - $now >= 400_000_000) {
            try {
                restore_hold::reclaim(min($deadlinens, $now + 100_000_000));
            } catch (file_exception | dml_exception $exception) {
                // Moodle откатывает незавершённую транзакцию при сбое задачи.
                if ($DB->is_transaction_started()) {
                    throw $exception;
                }
                mtrace(get_string('storedfileproblem', 'error', 'SmoothLingua restore cleanup'));
            }
        }
        recovery::run($deadlinens);
    }
}
