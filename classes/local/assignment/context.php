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
            $resolved[$targetid] ??= self::target_context($freshcm, $targets[$targetid], $userid);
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
     * @param array $target Цель опубликованного дерева.
     * @param int $userid Субъект.
     * @return array Решение цели.
     */
    private static function target_context(cm_info $cm, array $target, int $userid): array {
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
            if ($assignment->mode !== $mode || (int) $assignment->swaproles !== (int) $cfg->swaproles
                    || $groupname === null || !groups_is_member($groupid, $userid)
                    || reconcile::assignment_reason($cm, $target, $assignment) !== null) {
                continue;
            }
            $assignments[] = cycle::present($assignment, $id, $userid, $groupname);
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
     * @return array<int,stdClass> Назначения.
     */
    private static function participant_assignments(int $cfgid, int $userid): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT a.*
               FROM {smoothlingua_grpassign} a
               JOIN {smoothlingua_groupbind} b ON b.assignmentid = a.id AND b.cfgid = a.cfgid AND b.groupid = a.groupid
               JOIN {smoothlingua_grprole} r ON r.assignmentid = a.id
              WHERE a.cfgid = :cfgid AND a.timeclosed IS NULL AND r.userid = :userid
           ORDER BY a.id",
            ['cfgid' => $cfgid, 'userid' => $userid],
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
