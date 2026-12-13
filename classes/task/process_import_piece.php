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

use core\task\adhoc_task;
use mod_smoothlingua\local\import\deadline;
use mod_smoothlingua\local\import\worker;
use stdClass;

/**
 * Запускает одну порцию импорта из очереди Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class process_import_piece extends adhoc_task {
    /**
     * Возвращает название задачи в журнале Moodle.
     *
     * @return string Локализованное название задачи.
     */
    public function get_name(): string {
        return get_string('taskprocessimportpiece', 'mod_smoothlingua');
    }

    /**
     * Передаёт исполнителю порцию, идентификатор задачи Moodle и дедлайн процесса.
     */
    public function execute(): void {
        $data = $this->get_custom_data();
        if (!$data instanceof stdClass || array_keys(get_object_vars($data)) !== ['pieceid']
                || !is_int($data->pieceid) || $data->pieceid <= 0) {
            return;
        }

        $taskid = (int) $this->get_id();
        if ($taskid <= 0) {
            return;
        }

        $requeststart = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $deadlinens = deadline::from_cli_request(is_float($requeststart) ? $requeststart : 0.0);
        worker::run($data->pieceid, $taskid, $deadlinens);
    }
}
