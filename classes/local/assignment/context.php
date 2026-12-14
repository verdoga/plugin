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
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\text_storage;
use moodle_exception;
use stdClass;

/**
 * Разрешает учебный контекст из актуального Moodle-допуска и сохранённого назначения.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class context {
    /**
     * Читает области запрошенных нод и только собственные действующие роли субъекта.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $publication Зафиксированная публикация.
     * @param int $userid Пользователь, для которого Moodle оценивает доступ.
     * @param list<int> $nodeids Запрошенные постоянные ID.
     * @return array<int,array> Учебные решения по нодам.
     */
    public static function resolve(cm_info $cm, array $publication, int $userid, array $nodeids): array {
        $freshcm = self::visible_cm((int) $cm->id, (int) $cm->course, $userid);
        if ($freshcm === null) {
            return array_fill_keys($nodeids, self::decision('denied', null, [], [], 'assignmentaccessdenied'));
        }
        if (!self::publication_matches($freshcm, $publication)) {
            return array_fill_keys($nodeids, self::decision('stale', null, [], [], 'stale_settings'));
        }

        $areas = targets::areas($publication);
        $targets = targets::from_publication($publication, false);
        $decisions = [];
        $resolved = [];
        foreach ($nodeids as $id) {
            if (!isset($areas[$id])) {
                $decisions[$id] = self::decision('denied', null, [], [], 'assignmentaccessdenied');
                continue;
            }
            $area = $areas[$id];
            $targetid = $area['targetnodeid'];
            if ($targetid === null) {
                $decisions[$id] = self::decision('individual', null);
                continue;
            }
            $resolved[$targetid] ??= self::target_context($freshcm, $publication, $targets[$targetid], $userid);
            $decisions[$id] = self::restrict_to_branch($resolved[$targetid], $area['branchnodeid']);
        }
        return $decisions;
    }

    /**
     * Повторно проверяет точный проход непосредственно перед записью под блокировкой.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $publication Зафиксированная публикация.
     * @param int $nodeid Постоянный ID ноды.
     * @param int $userid Автор действия.
     * @param int $assignmentid Совместное назначение.
     * @param int $passno Открытый проход.
     * @return array Допущенная совместная роль и контекст записи.
     */
    public static function require_current(
        cm_info $cm,
        array $publication,
        int $nodeid,
        int $userid,
        int $assignmentid,
        int $passno,
    ): array {
        global $USER;

        if ((int) $USER->id !== $userid || !self::can_submit($cm, $userid)) {
            throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
        }
        $decision = self::resolve($cm, $publication, $userid, [$nodeid])[$nodeid];
        if ($decision['state'] === 'denied') {
            throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
        }
        foreach ($decision['assignments'] as $assignment) {
            if ($assignment['assignmentid'] === $assignmentid && $assignment['passno'] === $passno) {
                return $assignment + [
                    'courseid' => (int) $cm->course, 'cmid' => (int) $cm->id,
                    'lessonid' => (int) $publication['lessonid'], 'contentid' => (int) $publication['contentid'],
                    'nodeid' => $nodeid, 'userid' => $userid,
                ];
            }
        }
        if (!self::owns_assignment($assignmentid, $userid, (int) $publication['lessonid'])) {
            throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
        }
        $reason = (int) groups_get_activity_groupmode($cm) === NOGROUPS ? 'moodle_no_groups' : ($decision['reason'] ?? 'stale_settings');
        throw new moodle_exception('assignmentstale', 'mod_smoothlingua', '', $reason);
    }

    /**
     * Читает сохранённую совместную роль только для автора допущенной принятой работы.
     *
     * @param int $cmid Элемент курса.
     * @param int $nodeid Постоянный ID ноды принятой попытки.
     * @param int $userid Автор.
     * @param int $assignmentid Историческое назначение.
     * @param int $passno Номер сохранённого прохода.
     * @return array|null Исторический контекст.
     */
    public static function history(int $cmid, int $nodeid, int $userid, int $assignmentid, int $passno): ?array {
        global $DB, $USER;
        if ((int) $USER->id !== $userid || $passno < 1 || isguestuser($userid)) {
            return null;
        }
        $courseid = $DB->get_field('course_modules', 'course', ['id' => $cmid, 'deletioninprogress' => 0]);
        if ($courseid === false || self::visible_cm($cmid, (int) $courseid, $userid) === null) {
            return null;
        }

        $sql = "SELECT a.*, cfg.nodeid AS targetnodeid, n.lessonid, owner.roleindex AS initialindex
                  FROM {smoothlingua_grpassign} a
                  JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                  JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
                  JOIN {smoothlingua_lesson} l ON l.id = n.lessonid AND l.courseid = :courseid
                  JOIN {smoothlingua} s ON s.lessonid = l.id AND s.course = l.courseid
                  JOIN {course_modules} cm ON cm.instance = s.id AND cm.course = s.course AND cm.id = :cmid
                  JOIN {smoothlingua_grprole} owner ON owner.assignmentid = a.id AND owner.userid = :ownerid
                 WHERE a.id = :assignmentid AND a.currentpass >= :currentpass
                   AND (cfg.nodeid = :targetid OR EXISTS (
                       SELECT 1 FROM {smoothlingua_grpwork} w
                         JOIN {smoothlingua_attempt} t ON t.id = w.attemptid AND t.timesubmitted IS NOT NULL
                         JOIN {smoothlingua_node} tn ON tn.id = t.nodeid AND tn.lessonid = l.id
                        WHERE w.assignmentid = a.id AND w.passno = :passno AND t.userid = :userid AND tn.id = :nodeid
                   ))";
        $assignment = $DB->get_record_sql($sql, [
            'courseid' => $courseid, 'cmid' => $cmid, 'ownerid' => $userid, 'assignmentid' => $assignmentid,
            'currentpass' => $passno, 'passno' => $passno, 'userid' => $userid, 'nodeid' => $nodeid, 'targetid' => $nodeid,
        ]);
        if ($assignment === false || !in_array($assignment->mode, ['pair', 'group'], true)) {
            return null;
        }

        $size = (int) $assignment->swaproles === 1 ? (int) $assignment->passcount : 1;
        $index = $size > 1 ? cycle::role_index((int) $assignment->initialindex, $passno, $size) : (int) $assignment->initialindex;
        $role = $DB->get_record('smoothlingua_grprole', ['assignmentid' => $assignmentid, 'roleindex' => $index]);
        return [
            'cmid' => $cmid, 'lessonid' => (int) $assignment->lessonid, 'nodeid' => $nodeid,
            'targetnodeid' => (int) $assignment->targetnodeid, 'userid' => $userid,
            'assignmentid' => $assignmentid, 'passno' => $passno, 'roleindex' => $index,
            'branchnodeid' => empty($role->branchnodeid) ? null : (int) $role->branchnodeid,
            'branchname' => text_storage::decode($role->branchname ?? null), 'groupid' => (int) $assignment->groupid,
            'groupname' => $assignment->groupname, 'mode' => $assignment->mode, 'swaproles' => (bool) $assignment->swaproles,
            'timeclosed' => $assignment->timeclosed === null ? null : (int) $assignment->timeclosed,
        ];
    }

    /**
     * Проверяет Moodle-доступ к модулю для явного субъекта.
     *
     * @param int $cmid Элемент курса.
     * @param int $courseid Курс элемента.
     * @param int $userid Субъект.
     * @return cm_info|null Допущенный элемент.
     */
    public static function visible_cm(int $cmid, int $courseid, int $userid): ?cm_info {
        global $DB;
        if ($userid <= 0 || isguestuser($userid)) {
            return null;
        }
        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0, 'suspended' => 0], 'id');
        if ($user === false || !$DB->record_exists('course', ['id' => $courseid])) {
            return null;
        }
        $cm = get_fast_modinfo($courseid, $userid)->get_cms()[$cmid] ?? null;
        if ($cm === null || $cm->modname !== 'smoothlingua' || !$cm->uservisible || $cm->deletioninprogress
                || !can_access_course($cm->get_course(), $userid, '', true)
                || !has_capability('mod/smoothlingua:view', $cm->context, $userid)) {
            return null;
        }
        return $cm;
    }

    /**
     * Читает доказательства состава для точной цели встречи без учёта видимости для отдельного пользователя.
     *
     * @param int $courseid Курс встречи.
     * @param int $cmid Элемент курса.
     * @param int $nodeid Постоянный ID цели встречи.
     * @param int $groupid Группа встречи.
     * @param int|null $previousassignmentid Последнее проверенное назначение.
     * @return array|null Текущий и прежний снимки или утрата совместной области.
     */
    public static function meeting_facts(int $courseid, int $cmid, int $nodeid, int $groupid, ?int $previousassignmentid): ?array {
        global $DB;
        $course = $DB->get_record('course', ['id' => $courseid]);
        if ($course === false || $courseid === SITEID || (int) $course->deletioninprogress !== 0) {
            return null;
        }
        $cm = get_fast_modinfo($course, -1)->get_cms()[$cmid] ?? null;
        if ($cm === null || $cm->modname !== 'smoothlingua' || $cm->deletioninprogress
                || groups::joint_group_reason($cm, $groupid) !== null) {
            return null;
        }
        $publication = reader::read_display_publication($cm, true);
        $target = $publication === null ? null : self::meeting_target($cm, $publication, $nodeid);
        $cfg = $target === null ? null : self::meeting_setting($cm, $target);
        if ($cfg === null) {
            return null;
        }
        return self::meeting_binding_facts($cm, $target, $cfg, $groupid, $previousassignmentid);
    }

    /**
     * Возвращает подтверждённые назначения субъекта в области цели встречи, независимо от его текущей ветви.
     *
     * @internal Вызывающая сторона предварительно проверяет активное зачисление и доступ к элементу.
     * @param cm_info $cm Элемент курса, допущенный для субъекта.
     * @param array $publication Актуальная опубликованная ревизия.
     * @param int $nodeid Постоянный ID цели встречи.
     * @param int $userid Субъект.
     * @param int|null $groupid Точная группа либо поиск всех собственных групп.
     * @return array|null Область и допущенные назначения либо неизвестная совместная цель.
     */
    public static function meeting_assignments(cm_info $cm, array $publication, int $nodeid, int $userid, ?int $groupid = null): ?array {
        $target = self::meeting_target($cm, $publication, $nodeid);
        if ($target === null) {
            return null;
        }
        $result = ['targetnodeid' => $target['nodeid'], 'assignments' => []];
        $cfg = self::meeting_setting($cm, $target);
        if ($cfg === null) {
            return $result;
        }
        foreach (self::participant_assignments((int) $cfg->id, $userid, $groupid) as $assignment) {
            $id = (int) $assignment->groupid;
            // Точный состав сверяется с Moodle после выборки по собственной сохранённой роли.
            if (!groups::permits_explicit_group($cm, $userid, $id, true)
                    || self::meeting_assignment_reason($cm, $target, $cfg, $assignment) !== null) {
                continue;
            }
            $name = groups::binding_name($cm, $userid, $id);
            if ($name !== null) {
                $result['assignments'][] = [
                    'assignmentid' => (int) $assignment->id, 'groupid' => $id, 'groupname' => $name,
                    'members' => self::assignment_member_ids((int) $assignment->id),
                ];
            }
        }
        return $result;
    }

    /**
     * Разрешает именно говорение или блок вариантов, исключая остальные вложенные работы.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $publication Проверяемая публикация.
     * @param int $nodeid Постоянный ID цели встречи.
     * @return array|null Область назначения либо недопустимая цель.
     */
    private static function meeting_target(cm_info $cm, array $publication, int $nodeid): ?array {
        if ($publication['format'] === null || !self::publication_matches($cm, $publication)) {
            return null;
        }
        $placement = array_column($publication['placements'], null, 'nodeid')[$nodeid] ?? null;
        $area = targets::areas($publication)[$nodeid] ?? null;
        $targetid = $area['targetnodeid'] ?? null;
        if ($placement === null || $targetid === null) {
            return null;
        }
        $block = $placement['nodetype'] === 'variants' && $targetid === $nodeid;
        $speaking = $placement['nodetype'] === 'task' && $placement['speaking'] === true
            && ($targetid === $nodeid || $area['branchnodeid'] !== null);
        if (!$block && !$speaking) {
            return null;
        }
        return targets::from_publication($publication, false)[$targetid] ?? null;
    }

    /**
     * Привязывает действующий совместный режим к опубликованной цели.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $target Область назначения.
     * @return stdClass|null Точная совместная настройка.
     */
    private static function meeting_setting(cm_info $cm, array $target): ?stdClass {
        global $DB;
        if (!$target['compatible'] || (int) groups_get_activity_groupmode($cm) === NOGROUPS) {
            return null;
        }
        $cfg = $DB->get_record('smoothlingua_groupcfg', ['nodeid' => $target['nodeid'], 'targetkind' => $target['kind']]);
        if ($cfg === false || $cfg->reason !== null || !in_array($cfg->variantmode ?? $target['mode'], ['pair', 'group'], true)) {
            return null;
        }
        return $cfg;
    }

    /**
     * Проверяет точную связь группы и неизменяемые факты двух версий назначения.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $target Область назначения.
     * @param stdClass $cfg Совместная настройка.
     * @param int $groupid Группа.
     * @param int|null $previousassignmentid Последнее проверенное назначение.
     * @return array|null Снимки назначения либо отсутствующая связь.
     */
    private static function meeting_binding_facts(
        cm_info $cm,
        array $target,
        stdClass $cfg,
        int $groupid,
        ?int $previousassignmentid,
    ): ?array {
        global $DB;
        $key = ['cfgid' => $cfg->id, 'groupid' => $groupid];
        $binding = $DB->get_record('smoothlingua_groupbind', $key);
        if ($binding === false || ($binding->assignmentid === null && $binding->reason !== 'membership_changed')) {
            return null;
        }
        $old = $previousassignmentid === null ? false : $DB->get_record('smoothlingua_grpassign', $key + ['id' => $previousassignmentid]);
        $boundid = $binding->assignmentid === null ? null : (int) $binding->assignmentid;
        $predecessor = $old === false ? false : self::role_handoff_tail($old, $boundid);
        $previous = self::previous_meeting_assignment($cm, $target, $cfg, $predecessor);
        $current = null;
        if ($boundid !== null && $binding->reason === null) {
            $assignment = $DB->get_record('smoothlingua_grpassign', $key + ['id' => $boundid, 'timeclosed' => null]);
            if ($assignment !== false && self::meeting_assignment_reason($cm, $target, $cfg, $assignment) === null) {
                $current = [
                    'assignmentid' => $boundid, 'members' => self::assignment_member_ids($boundid),
                    'timecreated' => (int) $assignment->timecreated,
                    'rolehandoff' => $old !== false && (int) $old->id < $boundid && $previous['assignmentid'] === $boundid,
                ];
            }
        }
        return ['targetnodeid' => $target['nodeid'], 'groupid' => $groupid, 'previous' => $previous, 'current' => $current];
    }

    /**
     * Находит последнюю доказанную версию прежнего состава после изменений обмена ролями.
     *
     * @param stdClass $assignment Последнее проверенное назначение этой группы.
     * @param int|null $boundid Текущая привязка назначения группы, если имеется.
     * @return stdClass Фактический источник причины и момента прекращения всего прежнего состава.
     */
    private static function role_handoff_tail(stdClass $assignment, ?int $boundid): stdClass {
        global $DB;
        if (($assignment->closereason ?? null) !== 'roles_changed') {
            return $assignment;
        }
        $members = self::assignment_member_ids((int) $assignment->id);
        if ($members === []) {
            return $assignment;
        }
        $key = ['cfgid' => $assignment->cfgid, 'groupid' => $assignment->groupid];
        while (($assignment->closereason ?? null) === 'roles_changed' && $assignment->timeclosed !== null
                && ($boundid === null || (int) $assignment->id < $boundid)) {
            $rows = $DB->get_records_select(
                'smoothlingua_grpassign', 'cfgid = :cfgid AND groupid = :groupid AND id > :afterid',
                $key + ['afterid' => $assignment->id], 'id', '*', 0, 1,
            );
            $next = reset($rows);
            if ($next === false || ($boundid !== null && (int) $next->id > $boundid)
                    || $next->mode !== $assignment->mode || (bool) $next->swaproles === (bool) $assignment->swaproles
                    || (int) $next->timecreated < (int) $assignment->timeclosed
                    || self::assignment_member_ids((int) $next->id) !== $members) {
                break;
            }
            $assignment = $next;
        }
        return $assignment;
    }

    /**
     * Проецирует неизменяемый снимок и причину завершения последнего проверенного назначения.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $target Область назначения.
     * @param stdClass $cfg Совместная настройка.
     * @param stdClass|false $assignment Точная сохранённая версия.
     * @return array|null Прежний снимок.
     */
    private static function previous_meeting_assignment(cm_info $cm, array $target, stdClass $cfg, stdClass|false $assignment): ?array {
        if ($assignment === false) {
            return null;
        }
        $closed = $assignment->timeclosed !== null;
        return [
            'assignmentid' => (int) $assignment->id,
            'members' => self::assignment_member_ids((int) $assignment->id),
            'closed' => $closed,
            'closereason' => $closed ? ($assignment->closereason ?? null) : null,
            'invalidreason' => $closed ? null : self::meeting_assignment_reason($cm, $target, $cfg, $assignment),
            'timeclosed' => $closed ? (int) $assignment->timeclosed : null,
        ];
    }

    /**
     * Проверяет точный режим, снимок участников и авторские ветви назначения.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $target Область назначения.
     * @param stdClass $cfg Совместная настройка.
     * @param stdClass $assignment Проверяемое назначение.
     * @return string|null Причина устаревания.
     */
    private static function meeting_assignment_reason(cm_info $cm, array $target, stdClass $cfg, stdClass $assignment): ?string {
        if ($assignment->mode !== ($cfg->variantmode ?? $target['mode']) || (int) $assignment->swaproles !== (int) $cfg->swaproles) {
            return 'stale_settings';
        }
        return reconcile::assignment_reason($cm, $target, $assignment);
    }

    /**
     * Читает сохранённых участников версии в устойчивом порядке.
     *
     * @param int $assignmentid Точное назначение.
     * @return list<int> ID участников.
     */
    private static function assignment_member_ids(int $assignmentid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_sql(
            'SELECT userid FROM {smoothlingua_grprole} WHERE assignmentid = :assignmentid ORDER BY userid',
            ['assignmentid' => $assignmentid],
        ));
    }

    /**
     * Проверяет привязку и текущий указатель публикации.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $publication Публикация из reader.
     * @return bool Та же актуальная публикация.
     */
    private static function publication_matches(cm_info $cm, array $publication): bool {
        global $DB;
        return ($publication['cmid'] ?? null) === (int) $cm->id
            && ($publication['courseid'] ?? null) === (int) $cm->course
            && ($publication['instanceid'] ?? null) === (int) $cm->instance
            && ($publication['contextid'] ?? null) === (int) $cm->context->id
            && isset($publication['lessonid'], $publication['contentid'])
            && $DB->record_exists('smoothlingua', [
                'id' => $cm->instance, 'course' => $cm->course, 'lessonid' => $publication['lessonid'],
            ])
            && reader::is_display_publication_current($cm, (int) $publication['contentid']);
    }

    /**
     * Разрешает состояние цели перед ограничением конкретной ветвью.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $publication Зафиксированная публикация.
     * @param array $target Цель опубликованного дерева.
     * @param int $userid Субъект.
     * @return array Решение цели.
     */
    private static function target_context(cm_info $cm, array $publication, array $target, int $userid): array {
        global $DB;
        $id = $target['nodeid'];
        $branches = array_column($target['branches'], 'nodeid');
        $cfg = $DB->get_record('smoothlingua_groupcfg', ['nodeid' => $id]);
        $mode = $cfg === false || $cfg->targetkind === $target['kind']
            ? ($cfg->variantmode ?? $target['mode']) : 'individual';
        if (!in_array($mode, ['pair', 'group'], true) || (int) groups_get_activity_groupmode($cm) === NOGROUPS) {
            return self::decision('individual', $id, $branches);
        }
        if (!self::can_submit($cm, $userid)) {
            return self::decision('denied', $id, [], [], 'assignmentaccessdenied');
        }
        if (!$target['compatible'] || $cfg === false || $cfg->reason !== null) {
            return self::decision('waiting', $id, [], [], $cfg->reason ?? 'no_eligible_group');
        }

        $assignments = [];
        foreach (self::participant_assignments((int) $cfg->id, $userid) as $assignment) {
            $groupid = (int) $assignment->groupid;
            $groupname = groups::binding_name($cm, $userid, $groupid);
            if ($groupname === null || !groups::permits_explicit_group($cm, $userid, $groupid, true)
                    || self::meeting_assignment_reason($cm, $target, $cfg, $assignment) !== null) {
                continue;
            }
            $assignments[] = cycle::present($cm, $publication, $assignment, $id, $userid, $groupname);
        }
        $accessible = array_values(array_unique(array_filter(array_column($assignments, 'branchnodeid'), 'is_int')));
        return $assignments === []
            ? self::decision('waiting', $id, [], [], 'no_eligible_group')
            : self::decision('assigned', $id, $accessible, $assignments);
    }

    /**
     * Проверяет исходную роль в этом уроке, прежде чем вернуть диагностику устаревания.
     *
     * @param int $assignmentid Запрошенное назначение.
     * @param int $userid Автор действия.
     * @param int $lessonid Постоянный урок публикации.
     * @return bool Запрос касается собственного назначения.
     */
    private static function owns_assignment(int $assignmentid, int $userid, int $lessonid): bool {
        global $DB;
        return $DB->record_exists_sql(
            "SELECT 1 FROM {smoothlingua_grprole} r
               JOIN {smoothlingua_grpassign} a ON a.id = r.assignmentid
               JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
               JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
              WHERE r.userid = :userid AND a.id = :assignmentid AND n.lessonid = :lessonid",
            compact('assignmentid', 'userid', 'lessonid'),
        );
    }

    /**
     * Выбирает действующие записи, в исходные роли которых входит субъект.
     *
     * @param int $cfgid Настройка цели.
     * @param int $userid Субъект.
     * @param int|null $groupid Необязательная точная группа.
     * @return array<int,stdClass> Назначения.
     */
    private static function participant_assignments(int $cfgid, int $userid, ?int $groupid = null): array {
        global $DB;
        $groupcondition = $groupid === null ? '' : 'AND a.groupid = :groupid';
        $params = ['cfgid' => $cfgid, 'userid' => $userid];
        if ($groupid !== null) {
            $params['groupid'] = $groupid;
        }
        return $DB->get_records_sql(
            "SELECT a.*
               FROM {smoothlingua_grpassign} a
               JOIN {smoothlingua_groupbind} b ON b.assignmentid = a.id AND b.cfgid = a.cfgid AND b.groupid = a.groupid
               JOIN {smoothlingua_grprole} r ON r.assignmentid = a.id
              WHERE a.cfgid = :cfgid AND a.timeclosed IS NULL AND r.userid = :userid AND b.reason IS NULL $groupcondition
           ORDER BY a.id",
            $params,
        );
    }

    /**
     * Оставляет только собственные контексты для запрошенной совместной ветви.
     *
     * @param array $decision Решение цели.
     * @param int|null $branchid Ограничивающая ветвь.
     * @return array Решение ноды.
     */
    private static function restrict_to_branch(array $decision, ?int $branchid): array {
        if ($branchid === null || $decision['state'] !== 'assigned') {
            return $decision;
        }
        $assignment = array_values(array_filter(
            $decision['assignments'],
            static fn(array $row): bool => $row['branchnodeid'] === $branchid,
        ));
        return $assignment === []
            ? self::decision('denied', $decision['targetnodeid'], [], [], 'assignmentaccessdenied')
            : self::decision('assigned', $decision['targetnodeid'], [$branchid], $assignment);
    }

    /**
     * Проверяет активное зачисление и полномочие учебного действия.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $userid Субъект.
     * @return bool Сдача допущена.
     */
    private static function can_submit(cm_info $cm, int $userid): bool {
        return is_enrolled($cm->context, $userid, 'mod/smoothlingua:submit', true);
    }

    /**
     * Формирует единый результат разрешения области.
     *
     * @param string $state Состояние.
     * @param int|null $targetid Постоянная цель.
     * @param list<int> $branches Доступные ветви.
     * @param list<array> $assignments Доступные контексты.
     * @param string|null $reason Причина.
     * @return array Решение.
     */
    private static function decision(
        string $state,
        ?int $targetid,
        array $branches = [],
        array $assignments = [],
        ?string $reason = null,
    ): array {
        return ['state' => $state, 'targetnodeid' => $targetid, 'branches' => $branches, 'assignments' => $assignments, 'reason' => $reason];
    }
}
