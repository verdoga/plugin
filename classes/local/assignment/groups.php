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

namespace mod_smoothlingua\local\assignment;

use cm_info;
use context;
use context_course;
use context_module;

/**
 * Применяет штатные правила видимости и состава групп Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class groups {
    /** @return array<int,array{id:int,name:string}> Видимые группы для совместной работы. */
    public static function visible_groups(cm_info $cm, int $userid): array {
        if ((int) groups_get_activity_groupmode($cm) === NOGROUPS) {
            return [];
        }
        return self::visible_peer_groups($cm, $userid);
    }

    /** @return array<int,array{id:int,name:string}> Видимые участвующие группы для правил взаимопроверки. */
    public static function visible_peer_groups(context_course|cm_info $scope, int $userid, int $groupingid = 0): array {
        global $DB, $USER;

        $cm = $scope instanceof cm_info ? $scope : null;
        $courseid = (int) ($cm?->course ?? $scope->instanceid);
        $context = $cm?->context ?? $scope;
        $course = get_course($courseid);
        $mode = (int) ($cm === null ? groups_get_course_groupmode($course) : groups_get_activity_groupmode($cm, $course));
        if ($groupingid > 0 && !$DB->record_exists('groupings', ['id' => $groupingid, 'courseid' => $courseid])) {
            return [];
        }

        $ownonly = $mode === SEPARATEGROUPS && !has_capability('moodle/site:accessallgroups', $context, $userid);
        $cmgrouping = (int) ($cm?->groupingid ?? 0);
        if ($cm !== null && $mode !== NOGROUPS && (int) $USER->id === $userid) {
            $records = groups_get_activity_allowed_groups($cm, $userid);
        } else {
            $records = groups_get_all_groups($courseid, $ownonly ? $userid : 0, $cmgrouping, 'g.*', false, true);
        }

        if ($groupingid > 0 && $groupingid !== $cmgrouping) {
            $records = array_intersect_key(
                $records,
                groups_get_all_groups($courseid, $ownonly ? $userid : 0, $groupingid, 'g.*', false, true),
            );
        }
        $result = [];
        foreach ($records as $record) {
            if (self::sees_group($record, $userid)) {
                $result[(int) $record->id] = ['id' => (int) $record->id, 'name' => (string) $record->name];
            }
        }
        return $result;
    }

    /**
     * Проверяет право видеть группу для уже сохранённой связи, без фильтра пригодности.
     *
     * @param cm_info $cm Урок, к которому относится связь.
     * @param int $userid Субъект проверки.
     * @param int $groupid ID сохранённой группы.
     * @return string|null Актуальное имя доступной группы.
     */
    public static function binding_name(cm_info $cm, int $userid, int $groupid): ?string {
        global $DB;
        $group = $DB->get_record('groups', ['id' => $groupid, 'courseid' => $cm->course]);
        if ($group === false || !self::sees_group($group, $userid)) {
            return null;
        }
        if ((int) groups_get_activity_groupmode($cm) === SEPARATEGROUPS
                && !has_capability('moodle/site:accessallgroups', $cm->context, $userid)
                && !self::has_member($group, $userid)) {
            return null;
        }
        return (string) $group->name;
    }

    /**
     * Проверяет актуальную пригодность группы для совместного назначения без проверки субъекта.
     *
     * @param cm_info $cm Урок.
     * @param int $groupid ID Moodle.
     * @return string|null Причина отказа.
     */
    public static function joint_group_reason(cm_info $cm, int $groupid): ?string {
        global $DB;
        if ((int) groups_get_activity_groupmode($cm) === NOGROUPS) {
            return 'moodle_no_groups';
        }
        $group = $DB->get_record('groups', ['id' => $groupid, 'courseid' => $cm->course], 'id, participation');
        if ($group === false) {
            return 'group_deleted';
        }
        if ((int) $cm->groupingid > 0 && !$DB->record_exists('groupings_groups', [
            'groupingid' => $cm->groupingid,
            'groupid' => $groupid,
        ])) {
            return 'group_outside_grouping';
        }
        return (int) $group->participation === 1 ? null : 'group_not_participating';
    }

    /**
     * Проверяет доступ явного субъекта к точной участвующей группе модуля.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $userid Субъект.
     * @param int $groupid Проверенная исходная группа.
     * @param bool $seemembers Нужен доступ к полному составу для разрешения пары.
     * @return bool Группа находится в допустимой области субъекта.
     */
    public static function permits_explicit_group(cm_info $cm, int $userid, int $groupid, bool $seemembers = false): bool {
        global $DB;
        $group = groups_get_group($groupid, 'id, courseid, participation, visibility');
        if ($group === false || (int) $group->courseid !== (int) $cm->course || !(bool) $group->participation) {
            return false;
        }
        if ((int) $cm->groupingid > 0 && !$DB->record_exists('groupings_groups', [
            'groupingid' => $cm->groupingid, 'groupid' => $groupid,
        ])) {
            return false;
        }
        $belongs = self::has_member($group, $userid);
        if ((int) groups_get_activity_groupmode($cm) === SEPARATEGROUPS
                && !$belongs && !has_capability('moodle/site:accessallgroups', $cm->context, $userid)) {
            return false;
        }

        $visibility = (int) $group->visibility;
        return $visibility === GROUPS_VISIBILITY_ALL
            || has_capability('moodle/course:viewhiddengroups', $cm->context->get_course_context(), $userid)
            || ($belongs && ($visibility === GROUPS_VISIBILITY_MEMBERS
                || (!$seemembers && $visibility === GROUPS_VISIBILITY_OWN)));
    }

    /**
     * Читает объективный состав совместного назначения независимо от видимости группы для актора.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $groupid Пригодная группа этого элемента.
     * @return list<int> ID активных участников по возрастанию.
     */
    public static function assignment_members(cm_info $cm, int $groupid): array {
        global $DB;
        if (self::joint_group_reason($cm, $groupid) !== null) {
            return [];
        }
        $capability = get_with_capability_join($cm->context, 'mod/smoothlingua:submit', 'u.id');
        if ($capability->cannotmatchanyrows) {
            return [];
        }
        // Совпадает с точным допуском enrol_get_enrolment_end(), включая начало периода.
        $now = time();
        $sql = "SELECT DISTINCT u.id
                  FROM {user} u
                  JOIN {groups_members} gm ON gm.userid = u.id
                  {$capability->joins}
                 WHERE gm.groupid = :assignmentgroup AND u.deleted = 0 AND u.suspended = 0
                       AND ({$capability->wheres})
                       AND EXISTS (
                           SELECT 1
                             FROM {user_enrolments} ue
                             JOIN {enrol} e ON e.id = ue.enrolid
                            WHERE ue.userid = u.id AND e.courseid = :assignmentcourse
                                  AND ue.status = :active AND e.status = :enabled
                                  AND ue.timestart <= :startnow AND (ue.timeend = 0 OR ue.timeend > :endnow)
                       )
              ORDER BY u.id";
        return array_map('intval', $DB->get_fieldset_sql($sql, $capability->params + [
            'assignmentgroup' => $groupid, 'assignmentcourse' => (int) $cm->course,
            'active' => ENROL_USER_ACTIVE, 'enabled' => ENROL_INSTANCE_ENABLED, 'startnow' => $now, 'endnow' => $now,
        ]));
    }

    /**
     * Возвращает полный состав допущенных участников с учётом видимости текущего актора.
     *
     * @param context $context Контекст курса или элемента.
     * @param int $groupid ID Moodle.
     * @param int|null $subject Явный субъект для разрешения пары в модуле.
     * @return list<int> Допущенные активные пользователи, по возрастанию ID.
     */
    public static function eligible_members(context $context, int $groupid, ?int $subject = null): array {
        global $DB, $USER;
        $coursecontext = $context->get_course_context(false);
        if ($coursecontext === false) {
            return [];
        }
        if ($subject !== null && $context instanceof context_module) {
            $cm = get_fast_modinfo((int) $coursecontext->instanceid, -1)->get_cm((int) $context->instanceid);
            if (!self::permits_explicit_group($cm, $subject, $groupid, true)) {
                return [];
            }
            [$enrolled, $params] = get_enrolled_sql($context, 'mod/smoothlingua:submit', 0, true);
            $sql = "SELECT u.id
                      FROM {user} u
                      JOIN {groups_members} gm ON gm.userid = u.id
                      JOIN ($enrolled) e ON e.id = u.id
                     WHERE gm.groupid = :pairgroup AND u.deleted = 0 AND u.suspended = 0
                  ORDER BY u.id";
            $members = $DB->get_fieldset_sql($sql, $params + ['pairgroup' => $groupid]);
            return array_values(array_filter(array_map('intval', $members), static fn(int $id): bool => !isguestuser($id)));
        }
        $group = $DB->get_record('groups', ['id' => $groupid, 'courseid' => $coursecontext->instanceid]);
        if ($group === false || !(int) $group->participation || !self::sees_members($group, (int) $USER->id)) {
            return [];
        }
        if ($context instanceof context_module) {
            $cm = get_fast_modinfo((int) $coursecontext->instanceid, -1)->get_cm((int) $context->instanceid);
            if ((int) $cm->groupingid > 0 && !$DB->record_exists('groupings_groups', [
                'groupingid' => $cm->groupingid, 'groupid' => $groupid,
            ])) {
                return [];
            }
        }

        $members = get_enrolled_users($context, 'mod/smoothlingua:submit', $groupid, 'u.id,u.suspended', 'u.id', 0, 0, true);
        $eligible = [];
        foreach ($members as $member) {
            $id = (int) $member->id;
            if (!(bool) $member->suspended && !isguestuser($id)) {
                $eligible[] = $id;
            }
        }
        return $eligible;
    }

    /**
     * Проверяет естественную видимость группы для явного пользователя, в том числе фонового субъекта.
     *
     * @param \stdClass $group Группа Moodle.
     * @param int $userid Субъект.
     * @return bool Группа видима.
     */
    private static function sees_group(\stdClass $group, int $userid): bool {
        return self::sees_members($group, $userid)
            || ((int) $group->visibility === GROUPS_VISIBILITY_OWN && self::has_member($group, $userid));
    }

    /**
     * Проверяет допуск ко всем записям членства группы.
     *
     * @param \stdClass $group Группа Moodle.
     * @param int $userid Субъект.
     * @return bool Полный состав доступен.
     */
    private static function sees_members(\stdClass $group, int $userid): bool {
        return (int) $group->visibility === GROUPS_VISIBILITY_ALL
            || has_capability('moodle/course:viewhiddengroups', context_course::instance((int) $group->courseid), $userid)
            || ((int) $group->visibility === GROUPS_VISIBILITY_MEMBERS && self::has_member($group, $userid));
    }

    /**
     * Проверяет членство субъекта до применения видимости группы для него самого.
     *
     * @param \stdClass $group Подтверждённая группа Moodle.
     * @param int $userid Субъект допуска.
     * @return bool Субъект входит в группу.
     */
    private static function has_member(\stdClass $group, int $userid): bool {
        $memberships = groups_get_user_groups((int) $group->courseid, $userid, true);
        return in_array((int) $group->id, array_map('intval', $memberships[0]), true);
    }
}
