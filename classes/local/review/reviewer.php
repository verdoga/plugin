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

namespace mod_smoothlingua\local\review;

use cm_info;
use mod_smoothlingua\local\assignment\context as assignment_context;
use mod_smoothlingua\local\assignment\groups;
use mod_smoothlingua\local\assignment\peer_resolver;
use stdClass;

/**
 * Применяет одни и те же условия допуска к подбору и фактической работе проверяющего.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class reviewer {
    /**
     * @param cm_info $cm Исходный элемент.
     * @param int $userid Субъект проверки.
     * @param string $kind Проверенный вид стадии.
     * @param array $scope Доказанная область и сохранённые авторы.
     * @return bool Субъект удовлетворяет Moodle и групповым требованиям этой работы.
     */
    public static function eligible(cm_info $cm, int $userid, string $kind, array $scope): bool {
        if (in_array($userid, $scope['authorids'], true)) {
            return false;
        }
        $visible = assignment_context::visible_cm((int) $cm->id, (int) $cm->course, $userid);
        if ($visible === null || (int) $visible->instance !== (int) $cm->instance || $visible->context->is_locked()
                || enrol_get_enrolment_end((int) $visible->course, $userid) === false
                || !has_capability('mod/smoothlingua:' . $kind . 'review', $visible->context, $userid)) {
            return false;
        }
        return self::group_access($visible, $userid, $kind, $scope);
    }

    /**
     * @param cm_info $cm Допущенный элемент.
     * @param int $userid Субъект.
     * @param string $kind Стадия.
     * @param array $scope Область, доказанная владельцем.
     * @return bool Субъект проходит групповые ограничения этой работы.
     */
    private static function group_access(cm_info $cm, int $userid, string $kind, array $scope): bool {
        if ((int) groups_get_activity_groupmode($cm) !== SEPARATEGROUPS) {
            return true;
        }
        if ($scope['groupid'] !== null) {
            return groups::permits_explicit_group($cm, $userid, $scope['groupid']);
        }
        if ($kind !== 'teacher' || has_capability('moodle/site:accessallgroups', $cm->context, $userid)) {
            return true;
        }

        $groupingid = (int) $cm->groupingid;
        $authorid = $scope['authorids'][0];
        $authorgroups = groups_get_user_groups((int) $cm->course, $authorid, true)[$groupingid] ?? [];
        $reviewergroups = groups_get_user_groups((int) $cm->course, $userid, true)[$groupingid] ?? [];
        foreach (array_intersect($authorgroups, $reviewergroups) as $groupid) {
            if (groups::permits_explicit_group($cm, $userid, (int) $groupid)
                    && groups::permits_explicit_group($cm, $authorid, (int) $groupid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param stdClass $row Точная версия принятой работы.
     * @param array $scope Доказанный состав и группа владельца.
     * @return array{recipients:list<int>,reason:?string} Текущий набор кандидатов или причина отсутствия.
     */
    public static function peers(cm_info $cm, stdClass $row, array $scope): array {
        $pairs = peer_resolver::for_work($cm, [
            'lessonid' => (int) $row->lessonid,
            'nodeid' => (int) $row->nodeid,
            'workid' => (int) $row->id,
            'assignmentid' => $row->assignmentid === null ? null : (int) $row->assignmentid,
            'authorids' => $scope['authorids'],
        ]);
        if ($pairs['status'] !== 'resolved') {
            $reason = match ($pairs['status']) {
                'inaccessible' => 'peer_access_denied',
                'stale_target' => 'target_unavailable',
                default => 'peer_no_pairs',
            };
            return ['recipients' => [], 'reason' => $reason];
        }
        $checked = [];
        foreach ($pairs['byauthor'] as $matches) {
            foreach ($matches as $pair) {
                foreach ($pair['memberids'] as $userid) {
                    $checked[$userid] ??= self::eligible($cm, $userid, 'peer', $scope);
                }
            }
        }
        $recipients = array_keys(array_filter($checked));
        sort($recipients, SORT_NUMERIC);
        return ['recipients' => $recipients, 'reason' => $recipients === [] ? 'peer_no_eligible' : null];
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param array $scope Доказанная область источника.
     * @return bool Хотя бы один действующий преподаватель может проверить работу.
     */
    public static function has_teacher(cm_info $cm, array $scope): bool {
        global $DB;

        // SQL-отбор по ролям исключил бы зачисленного администратора с действующим правом Moodle.
        [$enrolled, $params] = get_enrolled_sql($cm->context, '', 0, true);
        $sql = "SELECT u.id
                  FROM {user} u
                  JOIN ($enrolled) e ON e.id = u.id
                 WHERE u.id > :reviewcursor AND u.deleted = 0 AND u.suspended = 0
              ORDER BY u.id";
        $cursor = 0;
        do {
            $users = $DB->get_records_sql($sql, $params + ['reviewcursor' => $cursor], 0, 64);
            foreach (array_keys($users) as $id) {
                $cursor = (int) $id;
                if (self::eligible($cm, $cursor, 'teacher', $scope)) {
                    return true;
                }
            }
        } while (count($users) === 64);
        return false;
    }
}
