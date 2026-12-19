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
use mod_smoothlingua\local\review\notice;
use mod_smoothlingua\local\review\notice_delivery;
use RuntimeException;
use Throwable;

/**
 * Передаёт ограниченную порцию уведомлений о принятых стадиях.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dispatch_review_notices extends scheduled_task {
    /** Возвращает название запланированной задачи. */
    #[\Override]
    public function get_name(): string {
        return get_string('taskdispatchreviewnotices', 'mod_smoothlingua');
    }

    /** Обрабатывает до 32 групп с бюджетом 10 секунд между группами. */
    #[\Override]
    public function execute(): void {
        global $DB;

        $deadline = hrtime(true) + 10_000_000_000;
        $failed = false;
        foreach (notice::candidates(time()) as $candidate) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            try {
                notice_delivery::deliver($candidate, time());
            } catch (Throwable) {
                mtrace('handoff_failed ' . (int) $candidate->id . ' ' . time());
                $failed = true;
                if ($DB->is_transaction_started()) {
                    break;
                }
            }
        }
        if ($failed) {
            throw new RuntimeException('handoff_failed');
        }
    }
}
