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
use core\task\scheduled_task;
use mod_smoothlingua\local\import\notice;
use mod_smoothlingua\local\import\notice_delivery;
use RuntimeException;
use Throwable;

/**
 * Подбирает подтверждённые уведомления импорта для фоновой доставки.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dispatch_import_notices extends scheduled_task {
    /**
     * Возвращает название задачи для административного списка.
     *
     * @return string Локализованное название.
     */
    public function get_name(): string {
        return get_string('taskdispatchimportnotices', 'mod_smoothlingua');
    }

    /**
     * Обрабатывает ограниченное число квитанций с наступившим сроком.
     */
    public function execute(): void {
        global $DB;

        $clock = di::get(clock::class);
        $deadline = hrtime(true) + 10_000_000_000;
        $DB->mark_tables_for_primary(notice::TABLE);
        $candidates = $DB->get_records_select(
            notice::TABLE,
            'status = :status AND nextattempt <= :now',
            ['status' => 'pending', 'now' => $clock->time()],
            'nextattempt ASC, id ASC',
            'id, importid',
            0,
            32,
        );

        foreach ($candidates as $candidate) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            $now = $clock->time();
            try {
                notice_delivery::deliver((int) $candidate->id, $now);
            } catch (Throwable) {
                $diagnostic = "dispatch_failed importid={$candidate->importid} noticeid={$candidate->id} time=$now";
                if ($DB->is_transaction_started()) {
                    throw new RuntimeException($diagnostic);
                }
                mtrace($diagnostic);
            }
        }
    }
}
