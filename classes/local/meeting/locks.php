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

namespace mod_smoothlingua\local\meeting;

use mod_smoothlingua\local\content\identity;
use core\lock\lock;
use core\lock\lock_config;
use mod_smoothlingua\local\assignment\context;
use mod_smoothlingua\local\assignment\cycle;
use core\exception\moodle_exception;
use Throwable;

/**
 * Соблюдает единый порядок блокировок внутри уже ограждённого курса.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class locks {
    /** @var int Время ожидания отдельного ресурса. */
    private const int TIMEOUT = 2;

    /** @var int Верхняя граница срока короткой операции. */
    private const int LIFETIME = 60;

    /**
     * Захватывает ресурсы уроков, затем назначения по возрастанию.
     *
     * @param list<string> $lessonsourcekeys Проверенные ресурсы уроков курса.
     * @param list<int> $assignmentids Действующие и сохранённые назначения.
     * @return list<lock> Ресурсы Moodle в порядке захвата.
     */
    public static function take_sources(array $lessonsourcekeys, array $assignmentids): array {
        $lessonsourcekeys = array_unique($lessonsourcekeys);
        sort($lessonsourcekeys, SORT_STRING);
        $assignmentids = array_unique($assignmentids);
        sort($assignmentids, SORT_NUMERIC);
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $held = [];
        try {
            foreach ($lessonsourcekeys as $key) {
                $held[] = self::required($factory->get_lock($key, self::TIMEOUT, self::LIFETIME));
            }
            foreach ($assignmentids as $id) {
                $held[] = self::required(cycle::lock_assignment($id, self::LIFETIME));
            }
        } catch (Throwable $error) {
            self::release($held);
            throw $error;
        }
        return $held;
    }

    /**
     * Захватывает слоты по числовому ключу, затем встречи по ID.
     *
     * @param list<array> $goalkeys Четырёхкомпонентные ключи слотов.
     * @param list<int> $meetingids Встречи выбранной области.
     * @return list<lock> Ресурсы Moodle в порядке захвата.
     */
    public static function take_goals_and_meetings(array $goalkeys, array $meetingids): array {
        $keys = [];
        foreach ($goalkeys as $tuple) {
            $key = array_is_list($tuple) ? $tuple : [$tuple['courseid'], $tuple['cmid'], $tuple['nodeid'], $tuple['groupid']];
            $keys[implode(':', $key)] = array_map('intval', $key);
        }
        usort($keys, static fn(array $left, array $right): int => $left <=> $right);
        $meetingids = array_unique($meetingids);
        sort($meetingids, SORT_NUMERIC);
        $factory = lock_config::get_lock_factory('mod_smoothlingua_meeting');
        $held = [];
        try {
            foreach ($keys as $tuple) {
                $held[] = self::required($factory->get_lock('goal:' . implode(':', $tuple), self::TIMEOUT, self::LIFETIME));
            }
            foreach ($meetingids as $id) {
                $held[] = self::required($factory->get_lock('meeting:' . $id, self::TIMEOUT, self::LIFETIME));
            }
        } catch (Throwable $error) {
            self::release($held);
            throw $error;
        }
        return $held;
    }

    /**
     * Освобождает уже приобретённые ресурсы в обратном порядке.
     *
     * @param list<lock> $held Ресурсы Moodle в порядке захвата.
     */
    public static function release(array $held): void {
        foreach (array_reverse($held) as $handle) {
            $handle->release();
        }
    }

    /**
     * Проверяет успешный захват ресурса Moodle.
     *
     * @param lock|false $handle Результат захвата.
     * @return lock Приобретённый ресурс.
     */
    private static function required(lock|false $handle): lock {
        if ($handle === false) {
            throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
        }
        return $handle;
    }

    /**
     * Направляет чтение ресурсов и версий встречи к основному подключению.
     */
    public static function primary(): void {
        global $DB;
        $DB->mark_tables_for_primary(
            'smoothlingua_meetop', 'smoothlingua_meet', 'smoothlingua_meetopen', 'smoothlingua_meetgoal',
            'smoothlingua_meetproposal', 'smoothlingua_meetcancel', 'smoothlingua_meetaccept', 'smoothlingua_meetcaccept',
            'smoothlingua_grpassign', 'smoothlingua_groupbind', 'smoothlingua_groupcfg', 'smoothlingua_grprole',
            'smoothlingua_node', 'smoothlingua_lesson', 'course_modules', 'course', 'groups', 'groups_members', 'user',
        );
    }

    /**
     * Выбирает все предметные ресурсы встреч и входящей цели внутри ограждённого курса.
     *
     * @param int $courseid Ограждённый курс.
     * @param list<int> $meetingids Встречи для обработки.
     * @param array|null $target Входящая цель с ID модуля, ноды, группы и назначения.
     * @return array{lessons:list<string>,assignments:list<int>,goals:list<array>,meetings:list<int>}
     */
    public static function discover(int $courseid, array $meetingids, ?array $target = null): array {
        global $DB;
        $subjects = [];
        if ($target !== null) {
            $subjects[] = $target;
            if ($owner = reader::reservation($courseid, $target['cmid'], $target['nodeid'], $target['groupid'])) {
                $meetingids[] = $owner['meetingid'];
            }
        }
        $meetings = [];
        $meetingids = array_unique($meetingids);
        sort($meetingids, SORT_NUMERIC);
        foreach ($meetingids as $id) {
            $meeting = $DB->get_record('smoothlingua_meet', ['id' => $id, 'courseid' => $courseid], 'id,groupid');
            if ($meeting === false) {
                continue;
            }
            $meetings[] = $id;
            foreach ($DB->get_records('smoothlingua_meetgoal', ['meetingid' => $id], 'id', 'id,cmid,nodeid,assignmentid') as $row) {
                $subjects[] = [
                    'cmid' => (int) $row->cmid, 'nodeid' => (int) $row->nodeid,
                    'assignmentid' => (int) $row->assignmentid, 'groupid' => (int) $meeting->groupid,
                ];
            }
        }
        return self::source_keys($courseid, $subjects) + ['meetings' => $meetings];
    }

    /**
     * Собирает действующие и ранее проверенные идентификаторы источника для блокировки.
     *
     * @param int $courseid Ограждённый курс.
     * @param list<array> $subjects Проверяемые привязки.
     * @return array{lessons:list<string>,assignments:list<int>,goals:list<array>}
     */
    private static function source_keys(int $courseid, array $subjects): array {
        global $DB;
        $lessons = $assignments = $goals = [];
        foreach ($subjects as $target) {
            $goals[] = [$courseid, $target['cmid'], $target['nodeid'], $target['groupid']];
            $assignments[] = $target['assignmentid'];
            $source = $DB->get_field_sql(
                "SELECT l.sourcekey
                   FROM {smoothlingua_node} n
                   JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                  WHERE n.id = :nodeid AND l.courseid = :courseid",
                ['nodeid' => $target['nodeid'], 'courseid' => $courseid],
            );
            if ($source !== false) {
                $lessons[] = identity::lesson_lock_key($courseid, $source);
            }
            $facts = context::meeting_facts($courseid, $target['cmid'], $target['nodeid'], $target['groupid'], $target['assignmentid']);
            if (isset($facts['current']['assignmentid'])) {
                $assignments[] = $facts['current']['assignmentid'];
            }
        }
        return ['lessons' => $lessons, 'assignments' => $assignments, 'goals' => $goals];
    }
}
