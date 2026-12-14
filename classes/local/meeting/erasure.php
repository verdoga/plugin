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

use core\clock;
use core\di;
use core\lock\lock;

/**
 * Убирает учебные привязки под блокировкой и в транзакции владельца источника.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class erasure {
    /**
     * Снимает открытые привязки только по доказанно утраченным стабильным целям.
     *
     * @param int $courseid Курс под блокировкой.
     * @param int $cmid Проверенный элемент урока.
     * @param list<int> $nodeids Утраченные ноды прежней публикации.
     * @param int|null $groupid Точная группа при снятии назначения.
     * @param string $reason Безопасный код причины.
     * @return array Итог удаления.
     */
    public static function invalidated_goals_fenced(int $courseid, int $cmid, array $nodeids, ?int $groupid, string $reason): array {
        global $DB;

        if ($nodeids === []) {
            return self::remove_fenced($courseid, [], $reason, true);
        }
        [$nodesql, $params] = $DB->get_in_or_equal($nodeids, SQL_PARAMS_NAMED, 'node');
        $params += ['courseid' => $courseid, 'cmid' => $cmid];
        $groupsql = '';
        if ($groupid !== null) {
            $groupsql = ' AND o.groupid = :groupid';
            $params['groupid'] = $groupid;
        }
        $rows = $DB->get_records_sql(
            "SELECT g.id, g.meetingid
               FROM {smoothlingua_meetopen} o
               JOIN {smoothlingua_meetgoal} g ON g.id = o.goalid AND g.cmid = o.cmid AND g.nodeid = o.nodeid
               JOIN {smoothlingua_meet} m ON m.id = g.meetingid AND m.courseid = o.courseid AND m.groupid = o.groupid
              WHERE o.courseid = :courseid AND o.cmid = :cmid AND o.nodeid $nodesql $groupsql
              ORDER BY m.id, g.id",
            $params,
        );
        return self::remove_fenced($courseid, self::by_meeting($rows), $reason, true);
    }

    /**
     * Физически удаляет открытые и исторические привязки подтверждённого урока.
     *
     * @param int $courseid Курс под блокировкой.
     * @param int|null $cmid Нативное размещение урока, если известно.
     * @param int $lessonid Постоянный урок.
     * @param string $reason Безопасный код причины.
     * @return array Итог удаления.
     */
    public static function module_fenced(int $courseid, ?int $cmid, int $lessonid, string $reason): array {
        global $DB;

        $params = ['courseid' => $courseid, 'lessonid' => $lessonid];
        $cmsql = '';
        if ($cmid !== null) {
            $cmsql = ' AND g.cmid = :cmid';
            $params['cmid'] = $cmid;
        }
        $rows = $DB->get_records_sql(
            "SELECT g.id, g.meetingid
               FROM {smoothlingua_meet} m
               JOIN {smoothlingua_meetgoal} g ON g.meetingid = m.id
               JOIN {smoothlingua_node} n ON n.id = g.nodeid
               JOIN {smoothlingua_lesson} l ON l.id = n.lessonid AND l.courseid = m.courseid
              WHERE m.courseid = :courseid AND l.id = :lessonid $cmsql
              ORDER BY m.id, g.id",
            $params,
        );
        return self::remove_fenced($courseid, self::by_meeting($rows), $reason, false);
    }

    /**
     * Убирает порцию графов курса, исчезновение которого подтверждено вместе с контекстом.
     *
     * @param int $courseid Курс под блокировкой.
     * @param int $rowlimit Максимум встреч в порции.
     * @return bool В области больше нет кандидатов.
     */
    public static function orphaned_course_fenced(int $courseid, int $rowlimit): bool {
        global $DB;

        if ($DB->record_exists('course', ['id' => $courseid])
                || $DB->record_exists('context', ['instanceid' => $courseid, 'contextlevel' => CONTEXT_COURSE])) {
            return true;
        }
        $meetings = $DB->get_records_sql(
            'SELECT id FROM {smoothlingua_meet} WHERE courseid = ? ORDER BY id',
            [$courseid],
            0,
            $rowlimit,
        );
        $goals = [];
        foreach (array_keys($meetings) as $id) {
            $goals[(int) $id] = self::goal_ids((int) $id);
        }
        self::remove_fenced($courseid, $goals, 'source_deleted', false);
        return !$DB->record_exists('smoothlingua_meet', ['courseid' => $courseid]);
    }

    /**
     * Блокирует учебные ключи и встречи под уже действующей блокировкой курса.
     *
     * @param int $courseid Курс под блокировкой.
     * @param list<int> $meetingids Встречи одной операции.
     * @return list<lock> Блокировки в порядке захвата.
     */
    public static function meeting_locks_fenced(int $courseid, array $meetingids): array {
        global $DB;

        if ($meetingids === []) {
            return [];
        }
        [$where, $params] = $DB->get_in_or_equal($meetingids, SQL_PARAMS_NAMED, 'meeting');
        $params['courseid'] = $courseid;
        $rows = $DB->get_recordset_sql(
            "SELECT g.cmid, g.nodeid, m.groupid
               FROM {smoothlingua_meet} m
               JOIN {smoothlingua_meetgoal} g ON g.meetingid = m.id
              WHERE m.courseid = :courseid AND m.id $where",
            $params,
        );
        $goalkeys = [];
        foreach ($rows as $row) {
            $goalkeys[] = [$courseid, (int) $row->cmid, (int) $row->nodeid, (int) $row->groupid];
        }
        $rows->close();
        return locks::take_goals_and_meetings($goalkeys, $meetingids);
    }

    /**
     * Возвращает все учебные привязки встречи.
     *
     * @param int $meetingid Проверенная встреча.
     * @return list<int> IDs целей.
     */
    public static function goal_ids(int $meetingid): array {
        global $DB;

        return array_map('intval', $DB->get_fieldset_sql(
            'SELECT id FROM {smoothlingua_meetgoal} WHERE meetingid = ? ORDER BY id',
            [$meetingid],
        ));
    }

    /**
     * Собирает цели по встречам для единого порядка захвата.
     *
     * @param array $rows Строки целей и их владельцев.
     * @return array<int, list<int>> IDs целей по ID встречи.
     */
    private static function by_meeting(array $rows): array {
        $goals = [];
        foreach ($rows as $row) {
            $goals[(int) $row->meetingid][] = (int) $row->id;
        }
        return $goals;
    }

    /**
     * Применяет точные удаления в транзакции источника.
     *
     * @param int $courseid Курс под блокировкой.
     * @param array<int, list<int>> $goals IDs целей по ID встречи.
     * @param string $reason Безопасный код причины.
     * @param bool $openonly Ограничение на фактически открытые цели.
     * @return array Итог удаления.
     */
    private static function remove_fenced(int $courseid, array $goals, string $reason, bool $openonly): array {
        $result = ['affected' => [], 'reconfirmed' => [], 'removedgoals' => [], 'deletedmeetings' => [], 'nextafterid' => null];
        if ($goals === []) {
            return $result;
        }
        $held = self::meeting_locks_fenced($courseid, array_keys($goals));
        try {
            foreach ($goals as $meetingid => $goalids) {
                $now = di::get(clock::class)->time();
                if (!$openonly) {
                    self::merge_result($result, reconcile::remove_goals_locked($meetingid, $goalids, $now, $reason));
                    continue;
                }
                $refresh = reconcile::refresh_locked($meetingid, $now, $reason);
                self::merge_result($result, $refresh);
                $state = reader::state($meetingid, $now);
                if ($state === null) {
                    continue;
                }
                $removed = $state['historical'] ? [] : reconcile::remove_goals_locked($meetingid, $goalids, $now, $reason);
                if (!empty($refresh['affected']) && empty($removed['affected'])) {
                    calendar::sync_locked($meetingid, $now);
                }
                self::merge_result($result, $removed);
            }
            return $result;
        } finally {
            locks::release($held);
        }
    }

    /**
     * Объединяет итоги переходов одной операции без повторов.
     *
     * @param array $result Общий итог.
     * @param array $changes Итог одного перехода.
     */
    private static function merge_result(array &$result, array $changes): void {
        foreach (['affected', 'reconfirmed', 'removedgoals', 'deletedmeetings'] as $key) {
            $ids = array_unique(array_merge($result[$key], $changes[$key] ?? []));
            sort($ids, SORT_NUMERIC);
            $result[$key] = $ids;
        }
    }
}
