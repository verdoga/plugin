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

use core\clock;
use core\di;
use core\exception\moodle_exception;
use core\task\scheduled_task;
use mod_smoothlingua\local\import\retention;

/**
 * Запускает плановую очистку журналов импорта SmoothLingua.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class purge_import_logs extends scheduled_task {
    /**
     * Возвращает название задачи в Moodle.
     *
     * @return string Локализованное название задачи.
     */
    public function get_name(): string {
        return get_string('taskpurgeimportlogs', 'mod_smoothlingua');
    }

    /**
     * Определяет порог очистки по действующему сроку хранения Moodle.
     *
     * @throws moodle_exception Если срок хранения задан некорректно.
     */
    public function execute(): void {
        $duration = get_config('core', 'task_logretention');
        if ($duration === false) {
            $duration = 28 * DAYSECS;
        } else if (is_string($duration) && ctype_digit($duration)) {
            $duration = filter_var(ltrim($duration, '0') ?: '0', FILTER_VALIDATE_INT);
        }

        if (!is_int($duration) || $duration < 0) {
            throw new moodle_exception(
                'invalidnum',
                debuginfo: 'task_logretention must be a non-negative integer number of seconds.',
            );
        }

        $cutoff = di::get(clock::class)->time() - $duration;
        retention::purge($cutoff);
    }
}
