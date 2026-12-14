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
use core\task\scheduled_task;
use mod_smoothlingua\observer;
use stdClass;
use Throwable;

/**
 * Сверяет наступившие начала и циклически проверяет сегодняшнюю доступность остальных встреч.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sweep_meetings extends scheduled_task {
    /** @var int Предельное число кандидатов каждого вида за запуск. */
    private const int BATCH = 32;

    /** Возвращает локализованное название задачи. */
    public function get_name(): string {
        return get_string('taskmeetingsweep', 'mod_smoothlingua');
    }

    /** Проверяет сроки и продвигает сохранённый курсор циклического обхода. */
    public function execute(): void {
        global $DB;

        $DB->mark_tables_for_primary('smoothlingua_meet', 'smoothlingua_meetproposal', 'course', 'context');
        $now = di::get(clock::class)->time();
        $cursor = max(0, (int) get_config('mod_smoothlingua', 'meetingsweepcursor'));
        $due = self::due($now);
        $cycle = $DB->get_records_select('smoothlingua_meet', 'id > ?', [$cursor], 'id ASC', 'id,courseid', 0, self::BATCH);
        $failure = null;
        $orphaned = [];
        foreach ($due + $cycle as $row) {
            try {
                self::check($row, isset($due[$row->id]) ? 'deadline' : 'projection_repair', $now, $orphaned);
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }
        set_config('meetingsweepcursor', count($cycle) === self::BATCH ? array_key_last($cycle) : 0, 'mod_smoothlingua');
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Берёт наступившие начала только из действующих предложений.
     *
     * @param int $now Текущее время Moodle.
     * @return array<int, stdClass> Порция встреч в порядке начала.
     */
    private static function due(int $now): array {
        global $DB;

        return $DB->get_records_sql(
            "SELECT m.id, m.courseid
               FROM {smoothlingua_meetproposal} p
               JOIN {smoothlingua_meet} m ON m.id = p.meetingid AND m.proposalid = p.id
              WHERE p.status IN ('open', 'confirmed') AND p.timestart <= :now AND p.timeclosed IS NULL
              ORDER BY p.timestart, p.id",
            ['now' => $now],
            0,
            self::BATCH,
        );
    }

    /**
     * Выбирает владельца для обычной сверки или очистки исчезнувшего курса.
     *
     * @param stdClass $row Запись выбранной встречи.
     * @param string $reason Причина плановой проверки.
     * @param int $now Время запуска.
     * @param array<int, true> $orphaned Курсы, уже проверенные за запуск.
     */
    private static function check(stdClass $row, string $reason, int $now, array &$orphaned): void {
        global $DB;

        $courseid = (int) $row->courseid;
        if (!$DB->record_exists('course', ['id' => $courseid])) {
            if (!isset($orphaned[$courseid])) {
                $orphaned[$courseid] = true;
                observer::repair_course_links($courseid, self::BATCH);
            }
            return;
        }
        $scope = ['kind' => 'meeting', 'id' => (int) $row->id];
        $operationkey = substr(hash('sha256', "$reason:$row->id:$now"), 0, 32);
        try {
            reconcile_meetings::run($courseid, $scope, $reason, $operationkey);
        } catch (Throwable $exception) {
            reconcile_meetings::queue($courseid, $scope, $reason, $operationkey);
            throw $exception;
        }
    }
}
