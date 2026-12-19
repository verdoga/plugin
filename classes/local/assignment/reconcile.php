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

use mod_smoothlingua\local\content\identity;
use cm_info;
use core\lock\lock_config;
use mod_smoothlingua\event\group_assignment_closed;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\import\deadline;
use mod_smoothlingua\local\meeting\erasure;
use mod_smoothlingua\local\player\work;
use moodle_exception;
use stdClass;
use Throwable;

/**
 * Сверяет сохранённые назначения с подтверждёнными фактами курса и публикации.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reconcile {
    /**
     * Читает действующие назначения урока в порядке захвата ресурсов.
     *
     * @param int $courseid Курс.
     * @param int $lessonid Урок.
     * @param int $afterid Пройденный курсор.
     * @param int $limit Размер порции.
     * @return list<int> ID действующих назначений.
     */
    public static function active_ids_for_lesson(int $courseid, int $lessonid, int $afterid, int $limit): array {
        global $DB;
        $sql = "SELECT a.id
                  FROM {smoothlingua_grpassign} a
                  JOIN {smoothlingua_groupbind} b ON b.assignmentid = a.id AND b.cfgid = a.cfgid AND b.groupid = a.groupid
                  JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                  JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
                  JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                 WHERE l.id = :lessonid AND l.courseid = :courseid AND a.id > :afterid AND a.timeclosed IS NULL
              ORDER BY a.id";
        return array_map('intval', array_keys($DB->get_records_sql($sql, compact('courseid', 'lessonid', 'afterid'), 0, $limit)));
    }

    /**
     * Сравнивает фактические состав и топологию с исходным снимком.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $target Текущая цель.
     * @param stdClass $assignment Назначение.
     * @return string|null Причина устаревания.
     */
    public static function assignment_reason(cm_info $cm, array $target, stdClass $assignment): ?string {
        global $DB;
        $reason = groups::joint_group_reason($cm, (int) $assignment->groupid);
        if ($reason !== null) {
            return $reason;
        }
        $roles = $DB->get_records('smoothlingua_grprole', ['assignmentid' => $assignment->id], 'userid', 'userid,branchnodeid');
        $reason = self::assignment_shape_reason($target, $assignment->mode, $roles);
        if ($reason !== null) {
            return $reason;
        }
        $eligible = groups::assignment_members($cm, (int) $assignment->groupid);
        return $eligible !== array_map('intval', array_keys($roles)) ? 'membership_changed' : null;
    }

    /**
     * Сверяет сохранённые роли и фактический состав с опубликованными ветвями и режимом.
     *
     * @internal Пригодность точной группы предварительно проверяется вызывающим методом.
     * @param array $target Опубликованная область.
     * @param string $mode Режим назначения.
     * @param array<int,stdClass> $roles Роли по ID пользователя.
     * @param list<int> $eligible Фактические участники по возрастанию.
     * @return string|null Причина устаревания.
     */
    public static function assignment_snapshot_reason(array $target, string $mode, array $roles, array $eligible): ?string {
        return self::assignment_shape_reason($target, $mode, $roles)
            ?? ($eligible !== array_map('intval', array_keys($roles)) ? 'membership_changed' : null);
    }

    /**
     * Проверяет опубликованные ветви и размер сохранённых ролей для совместного режима.
     *
     * @param array $target Опубликованная область.
     * @param string $mode Режим назначения.
     * @param array<int,stdClass> $roles Роли по ID пользователя.
     * @return string|null Причина несовместимости снимка.
     */
    private static function assignment_shape_reason(array $target, string $mode, array $roles): ?string {
        if (!$target['compatible'] || self::branch_ids($roles) !== self::branch_ids($target['branches'], 'nodeid')) {
            return 'branches_changed';
        }
        $size = count($roles);
        if (($mode === 'pair' && $size !== 2) || ($mode === 'group' && $size < 3)
                || ($target['branches'] !== [] && $size !== count($target['branches']))) {
            return 'stale_settings';
        }
        return null;
    }

    /**
     * Закрывает точную действующую связь под блокировкой назначения.
     *
     * @param cm_info $cm Элемент курса.
     * @param stdClass $binding Действующая связь с подтверждённым ID.
     * @param int $nodeid Постоянная цель.
     * @param string $reason Установленная причина закрытия.
     * @param int|null $actorid Известный инициатор события.
     * @param array|null $publication Последняя публикация при окончательном снятии области владельцем назначения.
     * @return list<int> Участники закрытого контекста.
     */
    public static function close(
        cm_info $cm,
        stdClass $binding,
        int $nodeid,
        string $reason,
        ?int $actorid = null,
        ?array $publication = null,
    ): array {
        global $DB;
        if ($publication !== null && !in_array($reason, ['membership_changed', 'replaced', 'roles_changed'], true)) {
            self::invalidate_meeting_goals($cm, $publication, $nodeid, (int) $binding->groupid, $reason);
        }
        if ($binding->assignmentid === null) {
            return [];
        }
        $assignment = $DB->get_record('smoothlingua_grpassign', [
            'id' => $binding->assignmentid, 'cfgid' => $binding->cfgid, 'groupid' => $binding->groupid, 'timeclosed' => null,
        ], '*', MUST_EXIST);
        $users = $DB->get_fieldset_select('smoothlingua_grprole', 'userid', 'assignmentid = ?', [$assignment->id]);
        $DB->update_record('smoothlingua_grpassign', (object) [
            'id' => $assignment->id, 'timeclosed' => time(), 'closereason' => $reason,
        ]);
        // Подтип преемства нужен встречам, а результат операции назначения сохраняет прежнее значение.
        $result = $reason === 'roles_changed' ? 'replaced' : $reason;
        $DB->update_record('smoothlingua_groupbind', (object) [
            'id' => $binding->id, 'assignmentid' => null, 'reason' => $result,
        ]);

        $event = [
            'context' => $cm->context, 'objectid' => (int) $assignment->id,
            'other' => ['nodeid' => $nodeid, 'passno' => (int) $assignment->currentpass, 'result' => $result],
        ];
        if ($actorid !== null) {
            $event['userid'] = $actorid;
        }
        group_assignment_closed::create($event)->trigger();
        return array_map('intval', $users);
    }

    /**
     * Снимает открытые цели окончательно удаляемой связи, включая ожидающие повторного назначения.
     *
     * @param cm_info $cm Подтверждённый элемент.
     * @param array $publication Публикация с областью назначения.
     * @param int $nodeid Постоянный ID цели назначения.
     * @param int $groupid Снимаемая группа.
     * @param string $reason Установленная причина.
     */
    private static function invalidate_meeting_goals(
        cm_info $cm,
        array $publication,
        int $nodeid,
        int $groupid,
        string $reason,
    ): void {
        $nodeids = [$nodeid];
        $areas = targets::areas($publication);
        foreach ($publication['placements'] as $placement) {
            $id = $placement['nodeid'];
            if ($id !== $nodeid && $placement['nodetype'] === 'task' && $placement['speaking'] === true
                    && ($areas[$id]['targetnodeid'] ?? null) === $nodeid) {
                $nodeids[] = $id;
            }
        }
        erasure::invalidated_goals_fenced((int) $cm->course, (int) $cm->id, $nodeids, $groupid, $reason);
    }

    /**
     * Сверяет цели и открытые проходы с новым деревом внутри транзакции переключения.
     *
     * @param cm_info $cm Подтверждённый элемент курса.
     * @param array|null $before Прежняя публикация.
     * @param array $after Новая публикация.
     * @param int $deadlinens Дедлайн порции.
     * @return array Устаревшие цели, затронутые участники и закрытые назначения.
     */
    public static function publication(cm_info $cm, ?array $before, array $after, int $deadlinens): array {
        global $DB;
        $oldtargets = $before === null ? [] : targets::from_publication($before, false);
        $newtargets = targets::from_publication($after, false);
        $oldwork = $before === null ? [] : self::branches_with_work($before);
        $newwork = self::branches_with_work($after);
        $result = ['targets' => [], 'affected' => [], 'closed' => []];
        $limit = (int) deadline::profile()['maxslicerecords'];
        $cursor = 0;
        do {
            self::check_budget($deadlinens);
            $batch = $DB->get_records_sql(
                "SELECT c.*, s.mode AS speakingmode
                   FROM {smoothlingua_groupcfg} c
                   JOIN {smoothlingua_node} n ON n.id = c.nodeid
              LEFT JOIN {smoothlingua_speaking} s ON s.nodeid = n.id
                  WHERE n.lessonid = :lessonid AND c.id > :afterid ORDER BY c.id",
                ['lessonid' => $after['lessonid'], 'afterid' => $cursor],
                0,
                $limit,
            );
            foreach ($batch as $cfg) {
                self::check_budget($deadlinens);
                $id = (int) $cfg->nodeid;
                $old = $oldtargets[$id] ?? null;
                $new = $newtargets[$id] ?? null;
                $reason = self::target_change($cfg, $old, $new, $after);
                if ($reason !== null && $cfg->reason !== $reason) {
                    $DB->set_field('smoothlingua_groupcfg', 'reason', $reason, ['id' => $cfg->id]);
                    $result['targets'][] = ['nodeid' => $id, 'reason' => $reason];
                }
                self::reconcile_target_publication($cm, $cfg, $after, $reason, $oldwork, $newwork, $deadlinens, $limit, $result);
                $cursor = (int) $cfg->id;
            }
        } while (count($batch) === $limit);

        $result['affected'] = array_values($result['affected']);
        foreach ($result['affected'] as $user) {
            self::check_budget($deadlinens);
            cycle::queue_refresh($user['cmid'], $user['userid']);
        }
        return $result;
    }

    /**
     * Обрабатывает связи цели порциями, сохраняя прежние закрытые проходы.
     *
     * @param cm_info $cm Элемент курса.
     * @param stdClass $cfg Настройка цели.
     * @param array $publication Новая публикация.
     * @param string|null $reason Причина закрытия.
     * @param array<int,true> $oldwork Ветви со старыми обязательными работами.
     * @param array<int,true> $newwork Ветви с новыми обязательными работами.
     * @param int $deadlinens Дедлайн порции.
     * @param int $limit Лимит чтения связей.
     * @param array $result Обновляемый итог.
     */
    private static function reconcile_target_publication(
        cm_info $cm,
        stdClass $cfg,
        array $publication,
        ?string $reason,
        array $oldwork,
        array $newwork,
        int $deadlinens,
        int $limit,
        array &$result,
    ): void {
        global $DB;
        $cursor = 0;
        do {
            self::check_budget($deadlinens);
            $binds = $DB->get_records_select(
                'smoothlingua_groupbind',
                'cfgid = :cfgid AND id > :afterid',
                ['cfgid' => $cfg->id, 'afterid' => $cursor],
                'id',
                '*',
                0,
                $limit,
            );
            foreach ($binds as $bind) {
                self::check_budget($deadlinens);
                $cursor = (int) $bind->id;
                if ($reason !== null) {
                    if ($bind->assignmentid !== null) {
                        $result['closed'][] = (int) $bind->assignmentid;
                        $users = self::close($cm, $bind, (int) $cfg->nodeid, $reason);
                        self::include_affected($result, (int) $cm->id, $users);
                    } else if ($bind->reason !== $reason) {
                        $DB->set_field('smoothlingua_groupbind', 'reason', $reason, ['id' => $bind->id]);
                    }
                } else if ($bind->assignmentid !== null) {
                    $users = self::reconcile_publication_pass($cm, $publication, $cfg, (int) $bind->assignmentid, $oldwork, $newwork, $deadlinens);
                    self::include_affected($result, (int) $cm->id, $users);
                }
            }
        } while (count($binds) === $limit);
    }

    /**
     * Переоценивает открытый проход по доказательствам из нового дерева.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $publication Новая публикация.
     * @param stdClass $cfg Настройка цели.
     * @param int $id Действующее назначение.
     * @param array<int,true> $oldwork Ветви со старыми обязательными работами.
     * @param array<int,true> $newwork Ветви с новыми обязательными работами.
     * @param int $deadlinens Дедлайн порции.
     * @return list<int> Пользователи с проверенными обязательствами.
     */
    private static function reconcile_publication_pass(
        cm_info $cm,
        array $publication,
        stdClass $cfg,
        int $id,
        array $oldwork,
        array $newwork,
        int $deadlinens,
    ): array {
        global $DB;
        $assignment = $DB->get_record('smoothlingua_grpassign', ['id' => $id, 'cfgid' => $cfg->id, 'timeclosed' => null], '*', MUST_EXIST);
        $pass = cycle::evidence_context($assignment, (int) $cfg->nodeid);
        foreach ($pass['roles'] as &$role) {
            $branchid = $role['branchnodeid'];
            if ($branchid !== null && isset($oldwork[$branchid]) && !isset($newwork[$branchid])) {
                $role['materialviewed'] = false;
            }
        }
        unset($role);
        $proof = work::assignment_completion($cm, $publication, $pass, $deadlinens, $speakingnodes);
        self::check_budget($deadlinens);
        cycle::reconcile_proved_pass($cm, $pass, $proof, $speakingnodes, time());
        return array_keys($pass['roles']);
    }

    /**
     * Обрабатывает ограниченную порцию связей, затронутых Moodle-событием.
     *
     * @param int $courseid Курс.
     * @param int|null $groupid Фильтр группы.
     * @param int|null $userid Фильтр участника.
     * @param int $afterid Курсор связи.
     * @param int $limit Размер порции.
     * @param int|null $actorid Актор подтверждённого Moodle-события.
     * @param int|null $cmid Элемент при событии в контексте модуля.
     * @return array Закрытые связи, затронутые пользователи, следующий курсор.
     */
    public static function affected_course(
        int $courseid,
        ?int $groupid,
        ?int $userid,
        int $afterid,
        int $limit,
        ?int $actorid = null,
        ?int $cmid = null,
    ): array {
        global $DB;
        $params = compact('courseid', 'afterid');
        $filters = '';
        if ($cmid !== null) {
            $filters .= ' AND cm.id = :cmid';
            $params['cmid'] = $cmid;
        }
        if ($groupid !== null) {
            $filters .= ' AND b.groupid = :groupid';
            $params['groupid'] = $groupid;
        }
        if ($userid !== null) {
            $filters .= " AND (EXISTS (SELECT 1 FROM {smoothlingua_grprole} r WHERE r.assignmentid = b.assignmentid AND r.userid = :roleuser)
                       OR EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.groupid = b.groupid AND gm.userid = :groupuser))";
            $params += ['roleuser' => $userid, 'groupuser' => $userid];
        }
        $sql = "SELECT b.id, b.assignmentid, cfg.nodeid, l.sourcekey, cm.id AS cmid
                  FROM {smoothlingua_groupbind} b
                  JOIN {smoothlingua_groupcfg} cfg ON cfg.id = b.cfgid
                  JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
                  JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                  JOIN {smoothlingua} s ON s.lessonid = l.id AND s.course = l.courseid
                  JOIN {course_modules} cm ON cm.instance = s.id AND cm.course = l.courseid
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'smoothlingua'
                 WHERE l.courseid = :courseid AND b.id > :afterid AND b.assignmentid IS NOT NULL
                   AND cm.deletioninprogress = 0 $filters ORDER BY b.id";
        $rows = $DB->get_records_sql($sql, $params, 0, $limit);
        $result = ['targets' => [], 'closed' => [], 'affected' => [], 'nextafterid' => null];
        foreach ($rows as $row) {
            self::reconcile_binding($courseid, $row, $actorid, $result);
        }
        $result['affected'] = array_values($result['affected']);
        $result['nextafterid'] = count($rows) === $limit ? (int) array_key_last($rows) : null;
        return $result;
    }

    /**
     * Повторно читает одну связь под общими блокировками и применяет установленное изменение.
     *
     * @param int $courseid Курс.
     * @param stdClass $row Зафиксированные идентификаторы.
     * @param int|null $actorid Актор Moodle-события.
     * @param array $result Обновляемый итог.
     */
    private static function reconcile_binding(int $courseid, stdClass $row, ?int $actorid, array &$result): void {
        $course = deletion_fence::lock_course($courseid, 0, 30);
        if ($course === false) {
            throw new moodle_exception('assignmenttechnicalfailure', 'mod_smoothlingua');
        }
        $lesson = false;
        $assignment = false;
        try {
            $lesson = lock_config::get_lock_factory('mod_smoothlingua_import')->get_lock(identity::lesson_lock_key($courseid, $row->sourcekey), 0, 30);
            if ($lesson === false || ($assignment = cycle::lock_assignment((int) $row->assignmentid)) === false) {
                throw new moodle_exception('assignmenttechnicalfailure', 'mod_smoothlingua');
            }
            self::reconcile_locked_binding($courseid, $row, $actorid, $result);
        } finally {
            if ($assignment !== false) {
                $assignment->release();
            }
            if ($lesson !== false) {
                $lesson->release();
            }
            $course->release();
        }
    }

    /**
     * Сохраняет закрытие и постановку пересчёта в общей транзакции.
     *
     * @param int $courseid Курс.
     * @param stdClass $row Зафиксированные идентификаторы.
     * @param int|null $actorid Актор.
     * @param array $result Обновляемый итог.
     */
    private static function reconcile_locked_binding(int $courseid, stdClass $row, ?int $actorid, array &$result): void {
        global $DB;
        $cm = get_fast_modinfo($courseid, -1)->get_cms()[(int) $row->cmid] ?? null;
        $binding = $DB->get_record('smoothlingua_groupbind', ['id' => $row->id, 'assignmentid' => $row->assignmentid]);
        if ($cm === null || $binding === false || $cm->deletioninprogress) {
            return;
        }
        $assignment = $DB->get_record('smoothlingua_grpassign', [
            'id' => $binding->assignmentid, 'groupid' => $binding->groupid, 'cfgid' => $binding->cfgid, 'timeclosed' => null,
        ], '*', MUST_EXIST);
        $publication = reader::read_display_publication($cm, true);
        $target = $publication === null ? null : (targets::from_publication($publication, false)[$row->nodeid] ?? null);
        $reason = $target === null ? 'target_missing' : self::assignment_reason($cm, $target, $assignment);
        if ($reason === null) {
            return;
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            $users = self::close($cm, $binding, (int) $row->nodeid, $reason, $actorid, $publication);
            foreach ($users as $id) {
                cycle::queue_refresh((int) $cm->id, $id);
            }
            if ($reason === 'moodle_no_groups') {
                cycle::queue_refresh((int) $cm->id, null);
            }
            $transaction->allow_commit();
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $result['targets'][] = ['nodeid' => (int) $row->nodeid, 'reason' => $reason];
        $result['closed'][] = (int) $row->assignmentid;
        self::include_affected($result, (int) $cm->id, $users);
    }

    /**
     * Удаляет принадлежащие уроку данные назначений до удаления постоянных нод.
     *
     * @param int $lessonid Постоянный урок под ограждением удаления.
     */
    public static function discard_lesson(int $lessonid): void {
        global $DB;
        $params = ['lessonid' => $lessonid];
        $cfg = 'SELECT c.id FROM {smoothlingua_groupcfg} c JOIN {smoothlingua_node} n ON n.id = c.nodeid WHERE n.lessonid = :lessonid';
        $assignments = "SELECT a.id FROM {smoothlingua_grpassign} a WHERE a.cfgid IN ($cfg)";
        $DB->delete_records_subquery('smoothlingua_grpwork', 'assignmentid', 'id', $assignments, $params);
        $DB->delete_records_subquery('smoothlingua_groupbind', 'cfgid', 'id', $cfg, $params);
        $DB->delete_records_subquery('smoothlingua_grppass', 'assignmentid', 'id', $assignments, $params);
        $DB->delete_records_subquery('smoothlingua_grprole', 'assignmentid', 'id', $assignments, $params);
        $DB->delete_records_subquery('smoothlingua_grpassign', 'cfgid', 'id', $cfg, $params);
        $nodes = 'SELECT id FROM {smoothlingua_node} WHERE lessonid = :lessonid';
        $DB->delete_records_subquery('smoothlingua_groupcfg', 'nodeid', 'id', $nodes, $params);
    }

    /**
     * Сверяет вид цели и множество стабильных ветвей по обе стороны публикации.
     *
     * @param stdClass $cfg Настройка.
     * @param array|null $old Прежняя цель.
     * @param array|null $new Новая цель.
     * @param array $publication Новая публикация.
     * @return string|null Причина переназначения.
     */
    private static function target_change(stdClass $cfg, ?array $old, ?array $new, array $publication): ?string {
        if ($new === null) {
            return in_array((int) $cfg->nodeid, array_column($publication['placements'], 'nodeid'), true)
                ? 'target_kind_changed' : 'target_missing';
        }
        if ($new['kind'] !== $cfg->targetkind) {
            return 'target_kind_changed';
        }
        $mode = $cfg->variantmode ?? $cfg->speakingmode;
        if (in_array($mode, ['pair', 'group'], true) && (!$new['compatible'] || ($old !== null
                && self::branch_ids($old['branches'], 'nodeid') !== self::branch_ids($new['branches'], 'nodeid')))) {
            return 'branches_changed';
        }
        return $cfg->reason;
    }

    /**
     * Выбирает устойчивое множество ID ветвей независимо от авторского порядка.
     *
     * @param array $rows Роли или ветви.
     * @param string $field Поле постоянного ID.
     * @return list<int> Отсортированные ID.
     */
    private static function branch_ids(array $rows, string $field = 'branchnodeid'): array {
        $ids = array_map('intval', array_filter(array_column($rows, $field), static fn(mixed $id): bool => $id !== null));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * Выявляет ветви, которым вместо просмотра требуются учебные работы.
     *
     * @param array $publication Опубликованное дерево.
     * @return array<int,true> Ветви с владельцами работ.
     */
    private static function branches_with_work(array $publication): array {
        $areas = targets::areas($publication);
        $result = [];
        foreach (\mod_smoothlingua\local\content\work_tree::classify($publication) as $nodeid => $work) {
            $branchid = $areas[$nodeid]['branchnodeid'] ?? null;
            if ($work['kind'] === 'task' && $branchid !== null) {
                $result[$branchid] = true;
            }
        }
        return $result;
    }

    /**
     * Добавляет уникальные пары курса и пользователя.
     *
     * @param array $result Результат сверки.
     * @param int $cmid Элемент курса.
     * @param list<int> $users Затронутые учащиеся.
     */
    private static function include_affected(array &$result, int $cmid, array $users): void {
        foreach ($users as $userid) {
            $result['affected'][$cmid . ':' . $userid] = ['cmid' => $cmid, 'userid' => $userid];
        }
    }

    /**
     * Прерывает синхронную транзакцию публикации при истёкшем дедлайне.
     *
     * @param int $deadlinens Дедлайн порции.
     */
    private static function check_budget(int $deadlinens): void {
        if (hrtime(true) >= $deadlinens) {
            throw new moodle_exception('importprofilelimit', 'mod_smoothlingua', '', (object) ['reason' => 'budget']);
        }
    }
}
