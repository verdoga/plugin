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

namespace mod_smoothlingua\task;

use core\task\scheduled_task;

/**
 * Запускает сверку изменений срока зачисления и групповых настроек без событий.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sweep_assignments extends scheduled_task {
    /** Возвращает название задачи. */
    public function get_name(): string {
        return get_string('sweepassignments', 'mod_smoothlingua');
    }

    /** Передаёт обход курсов системной очереди с ограниченными порциями. */
    public function execute(): void {
        reconcile_assignments::queue(0, 0, 0, 0, 0);
    }
}
