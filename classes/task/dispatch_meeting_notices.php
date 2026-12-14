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

use core\clock;
use core\di;
use core\exception\moodle_exception;
use core\task\manager;
use core\task\scheduled_task;
use mod_smoothlingua\local\meeting\audit;
use Throwable;

/**
 * Ставит ограниченную порцию сохранённых уведомлений встреч в штатную очередь.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dispatch_meeting_notices extends scheduled_task {
    /** @var int Максимум квитанций за один запуск. */
    private const int BATCH_SIZE = 100;

    /** Возвращает название штатной задачи Moodle. */
    #[\Override]
    public function get_name(): string {
        return get_string('taskmeetingnoticedispatch', 'mod_smoothlingua');
    }

    /** Ставит ожидающие квитанции, оставляя временные ошибки для повтора. */
    #[\Override]
    public function execute(): void {
        global $DB;
        $DB->mark_tables_for_primary('smoothlingua_meetnotice');
        $receipts = $DB->get_records(
            'smoothlingua_meetnotice', ['status' => 'pending'], 'timemodified, id', 'id', 0, self::BATCH_SIZE,
        );
        $now = di::get(clock::class)->time();
        $failed = false;
        foreach ($receipts as $receipt) {
            $noticeid = (int) $receipt->id;
            if (!self::enqueue($noticeid, $now)) {
                $failed = true;
                audit::notice_failure($noticeid, 'enqueue_notice', 'queue_failure');
                $reason = get_string('meetingeventreason_queue_failure', 'mod_smoothlingua');
                $data = (object) ['id' => $noticeid, 'reason' => $reason];
                mtrace(get_string('meetingnoticeerror', 'mod_smoothlingua', $data));
            }
        }
        if ($failed) {
            throw new moodle_exception('meetingnoticequeueerror', 'mod_smoothlingua');
        }
    }

    /**
     * Перемещает ожидающую квитанцию в конец порции и ставит ту же задачу Moodle.
     *
     * @param int $noticeid Квитанция из очереди ожидания.
     * @param int $now Время попытки постановки.
     * @return bool Задача принята штатной очередью.
     */
    private static function enqueue(int $noticeid, int $now): bool {
        global $DB;
        try {
            $DB->set_field('smoothlingua_meetnotice', 'timemodified', $now, ['id' => $noticeid, 'status' => 'pending']);
            $task = new deliver_meeting_notice();
            $task->set_custom_data(['noticeid' => $noticeid]);
            return manager::queue_adhoc_task($task, true) !== false;
        } catch (Throwable) {
            return false;
        }
    }
}
