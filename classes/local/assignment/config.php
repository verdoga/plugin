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
use context_course;
use core\lock\lock_config;
use mod_smoothlingua\event\assignment_settings_changed;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\text_storage;
use stdClass;
use Throwable;

/**
 * Ведёт каталог и подтверждённые изменения совместных сценариев курса.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class config {
    /** @var int Срок подтверждения в секундах. */
    private const int TOKEN_TTL = 900;

    /**
     * Возвращает страницу допущенных целей и исторических предупреждений.
     *
     * @param int $courseid Курс.
     * @param int $userid Текущий пользователь.
     * @param array $filters Типизированные фильтры.
     * @param int $offset Смещение с нуля.
     * @param int $limit Максимум строк.
     * @return array Строки и общее число.
     */
    public static function list_targets(int $courseid, int $userid, array $filters, int $offset, int $limit): array {
        global $DB;
        self::require_manager($courseid, $userid);
        $modinfo = get_fast_modinfo($courseid, $userid);
        self::validate_filters($modinfo, $filters);
        $rows = [];
        $selectedlesson = $filters['lessonid'] ?? null;
        $matchedlesson = false;
        foreach ($modinfo->get_instances_of('smoothlingua') as $entry) {
            $cm = context::visible_cm((int) $entry->id, $courseid, $userid);
            $lesson = $cm === null ? null : course_hierarchy::assignment_lesson($cm);
            if ($lesson === null) {
                continue;
            }
            [$path, $publication] = $lesson;
            if (($selectedlesson !== null && $publication['lessonid'] !== $selectedlesson)
                    || !self::lesson_matches($path, $filters)) {
                continue;
            }
            $matchedlesson = true;

            $sql = "SELECT c.*, n.sourceid, s.mode AS speakingmode
                      FROM {smoothlingua_groupcfg} c
                      JOIN {smoothlingua_node} n ON n.id = c.nodeid
                 LEFT JOIN {smoothlingua_speaking} s ON s.nodeid = n.id
                     WHERE n.lessonid = :lessonid ORDER BY c.nodeid";
            $settings = array_column($DB->get_records_sql($sql, ['lessonid' => $publication['lessonid']]), null, 'nodeid');
            $targets = targets::from_publication($publication);
            foreach ($targets + array_fill_keys(array_keys($settings), null) as $nodeid => $target) {
                $cfg = $settings[$nodeid] ?? false;
                $bindings = self::bindings($cfg);
                if (self::kind_changed($target, $cfg)) {
                    $previous = self::row($cm, $publication, $userid, (int) $nodeid, null, $cfg, $bindings, $path, previouskind: true);
                    if (self::row_matches($previous, $filters)) {
                        $rows[] = $previous;
                    }
                }
                $row = self::row(
                    $cm, $publication, $userid, (int) $nodeid, $target, $cfg, $bindings, $path, (int) ($filters['groupingid'] ?? 0),
                );
                if (self::row_matches($row, $filters)) {
                    $rows[] = $row;
                }
            }
        }
        if ($selectedlesson !== null && !$matchedlesson) {
            throw new \moodle_exception('assignmentinvalidfilter', 'mod_smoothlingua');
        }
        return ['rows' => array_slice($rows, max(0, $offset), max(1, min(100, $limit))), 'total' => count($rows)];
    }

    /**
     * Возвращает доступные значения фильтров по опубликованным путям курса.
     *
     * @param int $courseid Курс.
     * @param int $userid Текущий пользователь.
     * @return array<string,array<int,string>> Разделы, подразделы, уроки и группировки.
     */
    public static function filter_options(int $courseid, int $userid): array {
        global $DB;
        self::require_manager($courseid, $userid);
        $options = ['sectionid' => [], 'subsectionid' => [], 'lessonid' => [], 'groupingid' => []];
        foreach (get_fast_modinfo($courseid, $userid)->get_instances_of('smoothlingua') as $entry) {
            $cm = context::visible_cm((int) $entry->id, $courseid, $userid);
            $lesson = $cm === null ? null : course_hierarchy::assignment_lesson($cm);
            if ($lesson === null) {
                continue;
            }
            [$path] = $lesson;
            foreach ($path as $level) {
                $key = $level['level'] . 'id';
                if (isset($options[$key])) {
                    $options[$key][$level['scopeid']] = $level['label'];
                }
            }
        }
        $scope = context_course::instance($courseid);
        foreach ($DB->get_records('groupings', ['courseid' => $courseid], 'name,id', 'id,name') as $grouping) {
            if (groups::visible_peer_groups($scope, $userid, (int) $grouping->id) !== []) {
                $options['groupingid'][(int) $grouping->id] = $grouping->name;
            }
        }
        return $options;
    }

    /**
     * Готовит описания изменений и ограниченные сессионные подтверждения.
     *
     * @param int $courseid Курс.
     * @param int $userid Текущий пользователь.
     * @param list<array> $changes Выбранные команды.
     * @return list<array> Предпросмотр решений.
     */
    public static function preview(int $courseid, int $userid, array $changes): array {
        self::require_manager($courseid, $userid);
        $result = [];
        foreach (array_slice($changes, 0, 100) as $change) {
            $nodeid = self::positive_id($change['nodeid'] ?? null);
            $item = self::preview_item($nodeid);
            try {
                $source = self::source($courseid, $userid, $nodeid);
                if ($source === null) {
                    $result[] = self::preview_item($nodeid, 'denied', 'group_unavailable');
                    continue;
                }
                $row = $source['row'];
                $item = array_replace($item, array_intersect_key($row, array_flip(['state', 'expected', 'mode', 'swaproles'])));
                if (!$row['selectable'] || !is_string($change['expected'] ?? null)
                        || !hash_equals($row['expected'], $change['expected'])) {
                    $result[] = array_replace($item, ['status' => 'stale', 'reason' => 'stale_settings']);
                    continue;
                }

                $plan = self::plan($source, $userid, $change);
                $item = array_replace($item, $plan['preview']);
                $item['confirmtoken'] = self::remember($courseid, $userid, $nodeid, $change, $row['expected'], $plan, self::revision($source));
            } catch (\moodle_exception $exception) {
                $item = array_replace($item, ['status' => 'failed', 'reason' => 'technical_failure']);
            }
            $result[] = $item;
        }
        return $result;
    }

    /**
     * Применяет каждое подтверждение отдельной атомарной операцией на цель.
     *
     * @param int $courseid Курс.
     * @param int $userid Текущий пользователь.
     * @param list<array> $confirmed Ноды и токены подтверждения.
     * @return list<array> Итоги отдельных строк.
     */
    public static function apply(int $courseid, int $userid, array $confirmed): array {
        global $SESSION;
        self::require_manager($courseid, $userid);
        $result = [];
        foreach (array_slice($confirmed, 0, 100) as $change) {
            $id = self::positive_id($change['nodeid'] ?? null);
            $token = $change['confirmtoken'] ?? null;
            $saved = is_string($token) && preg_match('/\A[a-f0-9]{48}\z/D', $token)
                ? ($SESSION->smoothlingua_assignment_tokens[$token] ?? null) : null;
            if ($saved === null || $saved['courseid'] !== $courseid || $saved['userid'] !== $userid
                    || $saved['nodeid'] !== $id || $saved['expires'] < time()) {
                $result[] = self::outcome($id, 'stale', 'stale_settings');
                continue;
            }
            try {
                $result[] = self::apply_row($courseid, $userid, $id, $saved);
            } catch (\moodle_exception $exception) {
                $result[] = self::outcome($id, 'failed', 'technical_failure');
            }
        }
        return $result;
    }

    /**
     * Находит допущенные урок и актуальную или ранее настроенную ноду.
     *
     * @param int $courseid Курс.
     * @param int $userid Инициатор.
     * @param int $nodeid Цель.
     * @return array|null Полные служебные факты для команды.
     */
    private static function source(int $courseid, int $userid, int $nodeid): ?array {
        global $DB;
        $sql = "SELECT cm.id
                  FROM {smoothlingua_node} n
                  JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                  JOIN {smoothlingua} s ON s.lessonid = l.id AND s.course = l.courseid
                  JOIN {course_modules} cm ON cm.instance = s.id AND cm.course = s.course
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'smoothlingua'
                 WHERE l.courseid = :courseid AND n.id = :nodeid AND cm.deletioninprogress = 0";
        $cmid = $DB->get_field_sql($sql, compact('courseid', 'nodeid'));
        if ($cmid === false || ($cm = context::visible_cm((int) $cmid, $courseid, $userid)) === null) {
            return null;
        }
        $lesson = course_hierarchy::assignment_lesson($cm);
        if ($lesson === null) {
            return null;
        }
        [$path, $publication] = $lesson;
        $target = targets::from_publication($publication)[$nodeid] ?? null;
        $cfg = $DB->get_record('smoothlingua_groupcfg', ['nodeid' => $nodeid]);
        if ($target === null && $cfg === false) {
            return null;
        }
        $bindings = self::bindings($cfg);
        $row = self::row($cm, $publication, $userid, $nodeid, $target, $cfg, $bindings, $path);
        return [
            'cm' => $cm, 'publication' => $publication, 'target' => $target, 'cfg' => $cfg, 'bindings' => $bindings, 'row' => $row,
            'kindchanged' => self::kind_changed($target, $cfg),
        ];
    }

    /**
     * Проверяет, относится ли сохранённая настройка к прежнему типу той же ноды.
     *
     * @param array|null $target Цель в текущей публикации.
     * @param stdClass|false $cfg Сохранённая настройка.
     * @return bool У текущей цели появился другой тип.
     */
    private static function kind_changed(?array $target, stdClass|false $cfg): bool {
        return $target !== null && $cfg !== false && $target['kind'] !== $cfg->targetkind;
    }

    /**
     * Проецирует одну строку так, чтобы скрытые связи оставались только в непрозрачном отпечатке.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $publication Публикация.
     * @param int $userid Инициатор.
     * @param int $nodeid Постоянная цель.
     * @param array|null $target Цель в текущем дереве.
     * @param stdClass|false $cfg Настройка.
     * @param array<int,stdClass> $binds Связи одной версии настройки.
     * @param array $path Путь Moodle.
     * @param int $groupingid Необязательный фильтр предложений.
     * @param bool $previouskind Строка прежней настройки при смене типа на той же ноде.
     * @return array Строка каталога.
     */
    private static function row(
        cm_info $cm,
        array $publication,
        int $userid,
        int $nodeid,
        ?array $target,
        stdClass|false $cfg,
        array $binds,
        array $path,
        int $groupingid = 0,
        bool $previouskind = false,
    ): array {
        global $DB;
        $kind = $target['kind'] ?? $cfg->targetkind;
        $selectable = $target !== null;
        $kindchanged = self::kind_changed($target, $cfg);
        // При смене типа учебные настройки прежней цели показываются отдельно.
        $mode = $kindchanged ? 'individual' : ($cfg->variantmode ?? $target['mode'] ?? $cfg->speakingmode ?? 'individual');
        if (!$selectable && $kind === 'speaking') {
            $mode = $DB->get_field('smoothlingua_speaking', 'mode', ['nodeid' => $nodeid]) ?: 'individual';
        }
        $explicit = !$kindchanged && ($cfg !== false || ($kind === 'speaking' && $DB->record_exists_select(
            'smoothlingua_speaking', 'nodeid = :nodeid AND timeassigned IS NOT NULL', ['nodeid' => $nodeid],
        )));
        $swaproles = !$kindchanged && (bool) ($cfg->swaproles ?? false);
        $groupmode = (int) groups_get_activity_groupmode($cm);
        $effectivemode = !$selectable || $groupmode === NOGROUPS ? 'individual' : $mode;
        $visible = [];
        $reason = match (true) {
            $previouskind => 'target_kind_changed',
            !$selectable => $cfg->reason ?? 'target_missing',
            $kindchanged => null,
            $mode !== 'individual' && $groupmode === NOGROUPS => 'moodle_no_groups',
            default => $cfg->reason ?? null,
        };
        $assigned = false;
        foreach ($kindchanged ? [] : $binds as $groupid => $bind) {
            $name = self::visible_binding_name($cm, $userid, $bind);
            if ($name === null) {
                continue;
            }
            $currentreason = $previouskind ? 'target_kind_changed' : self::binding_reason($cm, $target, $bind);
            $reason ??= $currentreason;
            $assigned = $assigned || ($bind->assignmentid !== null && $currentreason === null);
            $visible[] = [
                'groupid' => $groupid, 'groupname' => $name, 'reason' => $currentreason,
                'assignmentid' => $currentreason === null && $bind->assignmentid !== null ? (int) $bind->assignmentid : null,
            ];
        }

        $branches = $target['branches'] ?? [];
        $allowed = self::allowed_modes($target, $groupmode);
        $state = match (true) {
            $reason !== null => 'needs_reassignment',
            $mode === 'individual' => $explicit ? 'explicit_individual' : 'default_individual',
            $assigned => 'assigned',
            default => 'waiting',
        };
        $eligible = $selectable ? groups::visible_groups($cm, $userid) : [];
        if ($groupingid > 0) {
            $eligible = array_intersect_key($eligible, groups::visible_peer_groups($cm, $userid, $groupingid));
        }
        $expected = self::fingerprint([
            $nodeid, $publication['contentid'], $kind, array_column($branches, 'nodeid'), $groupmode, (int) $cm->groupingid,
            $mode, $swaproles, $explicit, $cfg->targetkind ?? null, $cfg->reason ?? null, $binds,
        ]);
        return [
            'nodeid' => $nodeid, 'cmid' => (int) $cm->id, 'lessonid' => $publication['lessonid'],
            'title' => $target['title'] ?? self::missing_title($cfg, $nodeid), 'path' => $path,
            'kind' => $kind, 'branches' => $branches, 'groupmode' => $groupmode, 'allowedmodes' => $allowed,
            'mode' => $mode, 'effectivemode' => $effectivemode, 'explicit' => $explicit, 'swaproles' => $swaproles,
            'state' => $state, 'reason' => $reason, 'bindings' => $visible, 'eligiblegroups' => $eligible,
            'expected' => $expected, 'selectable' => $selectable,
        ];
    }

    /**
     * Возвращает текущие связи цели по ID групп.
     *
     * @param stdClass|false $cfg Настройка цели.
     * @return array<int,stdClass> Связи.
     */
    private static function bindings(stdClass|false $cfg): array {
        global $DB;
        return $cfg === false ? [] : $DB->get_records('smoothlingua_groupbind', ['cfgid' => $cfg->id], 'groupid', 'groupid,id,cfgid,assignmentid,reason');
    }

    /**
     * Разрешает отображаемое имя ранее выбранного состава.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $userid Инициатор.
     * @param stdClass $bind Связь группы.
     * @return string|null Заголовок или отсутствие видимости.
     */
    private static function visible_binding_name(cm_info $cm, int $userid, stdClass $bind): ?string {
        global $DB;
        $name = groups::binding_name($cm, $userid, (int) $bind->groupid);
        if ($name !== null || !has_capability('moodle/course:viewhiddengroups', \context_course::instance($cm->course), $userid)
                || !has_capability('moodle/site:accessallgroups', $cm->context, $userid)
                || $DB->record_exists('groups', ['id' => $bind->groupid])) {
            return $name;
        }
        $rows = $DB->get_records('smoothlingua_grpassign', ['cfgid' => $bind->cfgid, 'groupid' => $bind->groupid], 'id DESC', 'id,groupname', 0, 1);
        $old = reset($rows);
        return $old === false ? '' : $old->groupname;
    }

    /**
     * Устанавливает диагностическую причину связи по актуальному состоянию.
     *
     * @param cm_info $cm Элемент курса.
     * @param array|null $target Текущая цель.
     * @param stdClass $bind Связь.
     * @return string|null Причина.
     */
    private static function binding_reason(cm_info $cm, ?array $target, stdClass $bind): ?string {
        global $DB;
        if ($bind->assignmentid === null || $target === null) {
            return $bind->reason ?? 'target_missing';
        }
        $assignment = $DB->get_record('smoothlingua_grpassign', [
            'id' => $bind->assignmentid, 'cfgid' => $bind->cfgid, 'groupid' => $bind->groupid, 'timeclosed' => null,
        ]);
        return $assignment === false ? 'stale_settings' : reconcile::assignment_reason($cm, $target, $assignment);
    }

    /**
     * Формирует подтверждаемый результат с видимыми изменениями и отдельными фактами состава.
     *
     * @param array $source Актуальные факты цели.
     * @param int $userid Инициатор.
     * @param array $change Команда.
     * @return array Закрытый план и безопасный предпросмотр.
     */
    private static function plan(array $source, int $userid, array $change): array {
        $row = $source['row'];
        $operation = $change['operation'] ?? '';
        $mode = $operation === 'individual' ? 'individual' : ($change['mode'] ?? '');
        $swap = $mode !== 'individual' && ($change['swaproles'] ?? false) === true;
        $preview = ['mode' => $mode, 'swaproles' => $swap, 'status' => 'ready', 'reason' => null];
        $groupingid = $change['groupingid'] ?? 0;
        if ((!is_int($groupingid) || $groupingid < 0) || !in_array($operation, ['individual', 'replace', 'add', 'remove'], true)
                || ($operation !== 'individual' && !in_array($mode, ['pair', 'group'], true))
                || !is_array($change['groupids'] ?? null)) {
            return ['preview' => array_replace($preview, ['status' => 'skipped', 'reason' => 'stale_settings'])];
        }
        if ($row['groupmode'] === NOGROUPS && $mode !== 'individual') {
            return ['preview' => array_replace($preview, ['status' => 'skipped', 'reason' => 'moodle_no_groups'])];
        }
        if (!in_array($mode, $row['allowedmodes'], true)) {
            return ['preview' => array_replace($preview, ['status' => 'skipped', 'reason' => 'branch_count'])];
        }

        $bindings = $source['bindings'];
        if ($source['kindchanged']) {
            foreach ($bindings as $binding) {
                if (self::visible_binding_name($source['cm'], $userid, $binding) === null) {
                    return ['preview' => array_replace($preview, ['status' => 'denied', 'reason' => 'hidden_bindings'])];
                }
            }
            // Закрытые связи прежней цели не входят в предложенный состав новой.
            $bindings = array_filter($bindings, static fn(stdClass $binding): bool => $binding->assignmentid !== null);
        }
        $visible = array_column($row['bindings'], null, 'groupid');
        $selected = array_values(array_unique(array_filter(array_map(self::positive_id(...), $change['groupids']))));
        $remove = $mode === 'individual' || $operation === 'replace' ? array_diff(array_keys($bindings), $selected) : [];
        if ($mode === 'individual') {
            $remove = array_keys($bindings);
        } else if ($operation === 'remove') {
            $remove = array_intersect(array_keys($bindings), $selected);
        }
        $hidden = array_diff_key($bindings, $visible);
        if ($hidden !== [] && ($row['mode'] !== $mode || $row['swaproles'] !== $swap || array_intersect(array_keys($hidden), $remove))) {
            return ['preview' => array_replace($preview, ['status' => 'denied', 'reason' => 'hidden_bindings'])];
        }
        $wanted = $mode === 'individual' ? [] : array_diff(array_keys($bindings), $remove);
        if ($mode !== 'individual' && in_array($operation, ['replace', 'add'], true)) {
            $wanted = array_unique(array_merge($wanted, $selected));
        }
        return self::eligible_plan($source, $userid, $change, $preview, $bindings, $hidden, $wanted, $remove);
    }

    /**
     * Отбирает допущенные группы и фиксирует проверяемый набор участников.
     *
     * @param array $source Факты текущей цели.
     * @param int $userid Инициатор.
     * @param array $change Команда и согласие на ожидание.
     * @param array $preview Базовый безопасный результат.
     * @param array $bindings Текущие связи.
     * @param array $hidden Невидимые связи, остающиеся неизменными.
     * @param array $wanted Желаемые группы.
     * @param array $remove Снимаемые связи.
     * @return array План изменения.
     */
    private static function eligible_plan(
        array $source,
        int $userid,
        array $change,
        array $preview,
        array $bindings,
        array $hidden,
        array $wanted,
        array $remove,
    ): array {
        $rejected = [];
        $desired = [];
        $facts = [];
        $keep = [];
        $add = [];
        $usable = false;
        $cm = $source['cm'];
        $filter = null;
        if (($change['groupingid'] ?? 0) > 0 && in_array($change['operation'], ['replace', 'add'], true)) {
            $filter = groups::visible_peer_groups($cm, $userid, $change['groupingid']);
        }
        $selected = array_map(self::positive_id(...), $change['groupids']);
        foreach ($wanted as $groupid) {
            if (isset($hidden[$groupid])) {
                $binding = $hidden[$groupid];
                $desired[$groupid] = ['preserve' => true, 'assignmentid' => $binding->assignmentid];
                $valid = self::reusable_binding($source, $binding);
                $facts[$groupid] = [$valid];
                $usable = $usable || $valid;
                continue;
            }

            $group = self::group_plan($cm, $source, $userid, $preview, (int) $groupid, $bindings[$groupid] ?? null);
            if ($filter !== null && $group['visible'] && in_array($groupid, $selected, true) && !isset($filter[$groupid])) {
                $group['reason'] = 'group_outside_grouping';
                $group['facts'] = [$group['reason'], []];
            }
            $facts[$groupid] = $group['facts'];
            if ($group['reason'] !== null) {
                if ($group['reason'] !== 'group_unavailable' || $group['visible']) {
                    $rejected[$groupid] = $group['reason'];
                }
                if (isset($bindings[$groupid]) && $source['row']['mode'] === $preview['mode']
                        && $source['row']['swaproles'] === $preview['swaproles']) {
                    $desired[$groupid] = ['preserve' => true, 'assignmentid' => $bindings[$groupid]->assignmentid];
                } else if (isset($bindings[$groupid])) {
                    $remove[] = $groupid;
                }
                continue;
            }
            $desired[$groupid] = $group['desired'];
            $usable = true;
            if ($group['desired']['assignmentid'] === null) {
                $add[] = $groupid;
            } else {
                $keep[] = $groupid;
            }
        }

        $requireswait = $preview['mode'] !== 'individual' && !$usable;
        $preview += [
            'add' => $add, 'keep' => $keep, 'remove' => array_values($remove), 'rejected' => $rejected, 'requireswait' => $requireswait,
        ];
        if ($requireswait && ($change['waitconfirmed'] ?? false) !== true) {
            $preview['status'] = 'skipped';
            $preview['reason'] = 'wait_confirmation_required';
        }
        ksort($desired, SORT_NUMERIC);
        ksort($facts, SORT_NUMERIC);
        return ['preview' => $preview, 'desired' => $desired, 'facts' => $facts];
    }

    /**
     * Устанавливает пригодность группы и условия переиспользования назначения.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $source Факты цели.
     * @param int $userid Инициатор.
     * @param array $preview Режим подтверждения.
     * @param int $groupid Запрошенная группа.
     * @param stdClass|null $binding Ранее выбранная связь.
     * @return array Факты, безопасный отказ или назначение для сохранения.
     */
    private static function group_plan(cm_info $cm, array $source, int $userid, array $preview, int $groupid, ?stdClass $binding): array {
        $name = groups::binding_name($cm, $userid, $groupid);
        $allowed = $source['row']['eligiblegroups'][$groupid] ?? null;
        $reason = $name === null ? 'group_unavailable' : groups::joint_group_reason($cm, $groupid);
        if ($reason === null && $allowed === null) {
            $reason = 'group_unavailable';
        }
        $users = $reason === null && groups::permits_explicit_group($cm, $userid, $groupid, true)
            ? groups::assignment_members($cm, $groupid) : [];
        $count = count($users);
        $branches = $source['target']['branches'];
        $reason ??= match (true) {
            $preview['mode'] === 'pair' && $count !== 2 => 'pair_size',
            $preview['mode'] === 'group' && $count < 3 => 'group_size',
            $branches !== [] && $count !== count($branches) => 'branch_count',
            default => null,
        };
        $id = null;
        if ($reason === null && $binding !== null
                && $source['row']['mode'] === $preview['mode'] && $source['row']['swaproles'] === $preview['swaproles']
                && self::reusable_binding($source, $binding)) {
            $id = (int) $binding->assignmentid;
        }
        return [
            'reason' => $reason, 'visible' => $name !== null, 'facts' => [$reason, $users],
            'desired' => ['assignmentid' => $id, 'groupname' => $name, 'users' => $users],
        ];
    }

    /**
     * Проверяет, даёт ли сохранённая связь действующее назначение.
     *
     * @param array $source Факты текущей цели.
     * @param stdClass $binding Сохранённая связь.
     * @return bool Назначение соответствует фактическому составу и настройке.
     */
    private static function reusable_binding(array $source, stdClass $binding): bool {
        return $binding->assignmentid !== null && ($source['cfg']->reason ?? null) === null
            && self::binding_reason($source['cm'], $source['target'], $binding) === null;
    }

    /**
     * Сериализует подтверждение с публикацией и всеми активными связями цели.
     *
     * @param int $courseid Курс.
     * @param int $userid Инициатор.
     * @param int $nodeid Постоянная цель.
     * @param array $saved Сессионное подтверждение.
     * @return array Итог.
     */
    private static function apply_row(int $courseid, int $userid, int $nodeid, array $saved): array {
        $lock = deletion_fence::lock_course($courseid, 0, 30);
        if ($lock === false) {
            return self::outcome($nodeid, 'failed', 'technical_failure');
        }
        $lessonlock = false;
        $assignments = [];
        try {
            $scope = self::discover_lock_scope($courseid, $userid, $nodeid);
            if ($scope === null) {
                return self::outcome($nodeid, 'denied', 'group_unavailable');
            }
            $lessonlock = lock_config::get_lock_factory('mod_smoothlingua_import')
                ->get_lock(identity::lesson_lock_key($courseid, $scope['sourcekey']), 0, 30);
            if ($lessonlock === false) {
                return self::outcome($nodeid, 'failed', 'technical_failure');
            }
            foreach ($scope['assignmentids'] as $id) {
                $item = cycle::lock_assignment($id);
                if ($item === false) {
                    return self::outcome($nodeid, 'failed', 'technical_failure');
                }
                $assignments[] = $item;
            }
            return self::apply_transaction($courseid, $userid, $nodeid, $scope, $saved);
        } finally {
            foreach (array_reverse($assignments) as $assignment) {
                $assignment->release();
            }
            if ($lessonlock !== false) {
                $lessonlock->release();
            }
            $lock->release();
        }
    }

    /**
     * Читает область блокировок с основного подключения до захвата ресурсов урока и назначений.
     *
     * @param int $courseid Курс.
     * @param int $userid Инициатор.
     * @param int $nodeid Цель.
     * @return array|null Текущие ресурсы или отказ в доступе.
     */
    private static function discover_lock_scope(int $courseid, int $userid, int $nodeid): ?array {
        global $DB;
        if (!$DB->want_read_replica() || $DB->is_transaction_started()) {
            return self::lock_scope(self::source($courseid, $userid, $nodeid));
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            $scope = self::lock_scope(self::source($courseid, $userid, $nodeid));
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
        return $scope;
    }

    /**
     * Выделяет идентификаторы для захвата и последующей сверки блокировок.
     *
     * @param array|null $source Допущенная цель и её текущие связи.
     * @return array|null Ресурсы блокировок.
     */
    private static function lock_scope(?array $source): ?array {
        if ($source === null) {
            return null;
        }
        $assignmentids = array_unique(array_map('intval', array_filter(array_column($source['bindings'], 'assignmentid'))));
        sort($assignmentids, SORT_NUMERIC);
        return [
            'cmid' => (int) $source['cm']->id, 'lessonid' => $source['publication']['lessonid'],
            'sourcekey' => $source['publication']['sourcekey'], 'cfgid' => $source['cfg']->id ?? null,
            'assignmentids' => $assignmentids,
        ];
    }

    /**
     * Сверяет факты и сохраняет одну строку в общей транзакции на основном подключении.
     *
     * @param int $courseid Курс.
     * @param int $userid Инициатор.
     * @param int $nodeid Цель.
     * @param array $scope Захваченные ресурсы.
     * @param array $saved Сессионное подтверждение.
     * @return array Итог строки.
     */
    private static function apply_transaction(int $courseid, int $userid, int $nodeid, array $scope, array $saved): array {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            self::require_manager($courseid, $userid);
            $source = self::source($courseid, $userid, $nodeid);
            $result = match (true) {
                $source === null => self::outcome($nodeid, 'denied', 'group_unavailable'),
                self::lock_scope($source) !== $scope => self::outcome($nodeid, 'stale', 'stale_settings', $source['row']),
                default => self::apply_locked($source, $userid, $saved),
            };
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
        if ($result['status'] !== 'saved') {
            return $result;
        }
        try {
            $fresh = self::source($courseid, $userid, $nodeid);
        } catch (\moodle_exception | \UnexpectedValueException $exception) {
            // Сбой повторного чтения не меняет итог уже зафиксированной записи.
            $fresh = null;
        }
        return self::outcome($nodeid, 'saved', null, $fresh['row'] ?? []);
    }

    /**
     * Сверяет ранее подтверждённые факты и распознаёт повтор итогового состояния.
     *
     * @param array $source Повторно проверенная цель.
     * @param int $userid Инициатор.
     * @param array $saved Подтверждённый план.
     * @return array Итог.
     */
    private static function apply_locked(array $source, int $userid, array $saved): array {
        $row = $source['row'];
        $id = $row['nodeid'];
        $original = $saved['plan'];
        if (!$row['selectable'] || $saved['revision'] !== self::revision($source)) {
            return self::outcome($id, 'stale', 'stale_settings', $row);
        }
        $plan = self::plan($source, $userid, $saved['change']);
        if (($plan['facts'] ?? []) !== ($original['facts'] ?? [])
                || $plan['preview']['status'] !== $original['preview']['status']
                || $plan['preview']['reason'] !== $original['preview']['reason']) {
            return self::outcome($id, 'stale', 'stale_settings', $row);
        }
        if ($plan['preview']['status'] !== 'ready') {
            return self::outcome($id, $plan['preview']['status'], $plan['preview']['reason'], $row);
        }
        if (self::satisfied($source, $plan, $original)) {
            return self::outcome($id, 'unchanged', null, $row);
        }
        if (!hash_equals($saved['expected'], $row['expected'])) {
            return self::outcome($id, 'stale', 'stale_settings', $row);
        }
        self::save($source, $userid, $plan);
        return self::outcome($id, 'saved', null);
    }

    /**
     * Проверяет, уже ли действует подтверждённый набор без новых замен состава.
     *
     * @param array $source Текущая цель.
     * @param array $plan Текущий результат команды.
     * @param array $original Подтверждённый результат.
     * @return bool Итог уже действует.
     */
    private static function satisfied(array $source, array $plan, array $original): bool {
        $row = $source['row'];
        $binds = $source['bindings'];
        if (!$row['explicit'] || ($source['cfg']->reason ?? null) !== null || $row['mode'] !== $plan['preview']['mode']
                || $row['swaproles'] !== $plan['preview']['swaproles'] || $plan['preview']['add'] !== []
                || array_keys($plan['desired']) !== array_keys($original['desired'])
                || array_map('intval', array_keys($binds)) !== array_map('intval', array_keys($plan['desired']))) {
            return false;
        }
        foreach ($original['desired'] as $groupid => $desired) {
            if (isset($desired['preserve']) && $plan['desired'][$groupid] !== $desired) {
                return false;
            }
        }
        return true;
    }

    /**
     * Сохраняет настройку и все изменения связей в транзакции вызывающей стороны.
     *
     * @param array $source Факты цели.
     * @param int $userid Инициатор.
     * @param array $plan Проверенный план.
     */
    private static function save(array $source, int $userid, array $plan): void {
        $cfgid = self::write_setting($source, $userid, $plan['preview']);
        $users = self::write_bindings($source, $cfgid, $plan);
        $cmid = (int) $source['cm']->id;
        if (($source['row']['mode'] === 'individual') !== ($plan['preview']['mode'] === 'individual')) {
            cycle::queue_refresh($cmid, null);
        } else {
            foreach (array_unique($users) as $user) {
                cycle::queue_refresh($cmid, $user);
            }
        }
        assignment_settings_changed::create([
            'context' => $source['cm']->context, 'objectid' => $cfgid,
            'other' => ['nodeid' => $source['row']['nodeid'], 'result' => 'saved'],
        ])->trigger();
    }

    /**
     * Сохраняет режим, флаг обмена и автора.
     *
     * @param array $source Факты цели.
     * @param int $userid Автор изменения.
     * @param array $preview Подтверждённые режим и флаг.
     * @return int ID настройки.
     */
    private static function write_setting(array $source, int $userid, array $preview): int {
        global $DB;
        $target = $source['target'];
        $id = $source['row']['nodeid'];
        $now = time();
        $record = (object) [
            'nodeid' => $id, 'targetkind' => $target['kind'], 'variantmode' => $target['kind'] === 'variants' ? $preview['mode'] : null,
            'swaproles' => (int) $preview['swaproles'], 'reason' => null, 'usermodified' => $userid, 'timemodified' => $now,
        ];
        if ($target['kind'] === 'speaking') {
            $speaking = $DB->get_record('smoothlingua_speaking', ['nodeid' => $id], '*', MUST_EXIST);
            $DB->update_record('smoothlingua_speaking', (object) [
                'id' => $speaking->id, 'mode' => $preview['mode'], 'assignedby' => $userid, 'timeassigned' => $now,
            ]);
        }
        if ($source['cfg'] === false) {
            return (int) $DB->insert_record('smoothlingua_groupcfg', $record);
        }
        $record->id = $source['cfg']->id;
        $DB->update_record('smoothlingua_groupcfg', $record);
        return (int) $record->id;
    }

    /**
     * Закрывает заменённые назначения и создаёт новые снимки только по подтверждённым составам.
     *
     * @param array $source Факты цели.
     * @param int $cfgid Сохранённая настройка.
     * @param array $plan Проверенный план.
     * @return list<int> Затронутые участники.
     */
    private static function write_bindings(array $source, int $cfgid, array $plan): array {
        global $DB;
        $bindings = $source['bindings'];
        $users = [];
        foreach ($bindings as $id => $binding) {
            if (isset($plan['desired'][$id])) {
                continue;
            }
            $users = array_merge($users, reconcile::close(
                $source['cm'], $binding, $source['row']['nodeid'], 'removed', publication: $source['publication'],
            ));
            $DB->delete_records('smoothlingua_groupbind', ['id' => $binding->id]);
        }
        foreach ($plan['desired'] as $id => $desired) {
            if (isset($desired['preserve']) || $desired['assignmentid'] !== null) {
                continue;
            }
            $binding = $bindings[$id] ?? null;
            if ($binding !== null) {
                $reason = self::replacement_reason($source, $binding, $plan['preview']);
                $users = array_merge($users, reconcile::close($source['cm'], $binding, $source['row']['nodeid'], $reason));
            }
            $assignmentid = cycle::open(
                $cfgid, $id, $desired['groupname'], $plan['preview']['mode'], $plan['preview']['swaproles'],
                $desired['users'], $source['target']['branches'], time(),
            );
            $record = (object) ['cfgid' => $cfgid, 'groupid' => $id, 'assignmentid' => $assignmentid, 'reason' => null];
            if ($binding === null) {
                $DB->insert_record('smoothlingua_groupbind', $record, false);
            } else {
                $record->id = $binding->id;
                $DB->update_record('smoothlingua_groupbind', $record);
            }
            $users = array_merge($users, $desired['users']);
        }
        return $users;
    }

    /**
     * Сохраняет объективную причину для переподтверждения той же совместной цели и группы.
     *
     * @param array $source Факты цели до записи настроек.
     * @param stdClass $binding Заменяемая связь.
     * @param array $preview Подтверждённый режим и обмен ролями.
     * @return string Причина закрытия исходного снимка.
     */
    private static function replacement_reason(array $source, stdClass $binding, array $preview): string {
        if ($binding->assignmentid !== null && !$source['kindchanged'] && ($source['cfg']->reason ?? null) === null) {
            $reason = self::binding_reason($source['cm'], $source['target'], $binding);
            if ($reason === 'membership_changed') {
                return $reason;
            }
            if ($reason === null && $source['row']['mode'] === $preview['mode']
                    && $source['row']['swaproles'] !== $preview['swaproles']) {
                return 'roles_changed';
            }
        }
        return 'replaced';
    }

    /**
     * Проверяет курсовое полномочие текущего пользователя страницы.
     *
     * @param int $courseid Курс.
     * @param int $userid Пользователь.
     */
    private static function require_manager(int $courseid, int $userid): void {
        global $USER;
        if ($userid !== (int) $USER->id || isguestuser($userid)) {
            throw new \moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
        }
        require_capability('mod/smoothlingua:manageassignments', context_course::instance($courseid), $userid);
    }

    /**
     * Определяет режимы, доступные для текущего количества ветвей.
     *
     * @param array|null $target Публикуемая цель.
     * @param int $groupmode Действующий групповой режим Moodle.
     * @return list<string> Доступные режимы.
     */
    private static function allowed_modes(?array $target, int $groupmode): array {
        if ($target === null) {
            return [];
        }
        if ($groupmode === NOGROUPS || !$target['compatible']) {
            return ['individual'];
        }
        if ($target['kind'] === 'speaking') {
            return ['individual', 'pair', 'group'];
        }
        return match (true) {
            count($target['branches']) === 2 => ['individual', 'pair'],
            count($target['branches']) > 2 => ['individual', 'group'],
            default => ['individual'],
        };
    }

    /**
     * Валидирует типы и принадлежность фильтров текущему пути Moodle.
     *
     * @param \course_modinfo $modinfo Курс в представлении текущего пользователя.
     * @param array $filters Фильтры списка.
     */
    private static function validate_filters(\course_modinfo $modinfo, array $filters): void {
        global $DB;
        $lists = [
            'kind' => ['speaking', 'variants'], 'mode' => ['individual', 'pair', 'group'],
            'state' => ['default_individual', 'explicit_individual', 'waiting', 'assigned', 'needs_reassignment'],
        ];
        foreach ($filters as $key => $value) {
            $valid = isset($lists[$key]) ? in_array($value, $lists[$key], true)
                : in_array($key, ['sectionid', 'subsectionid', 'lessonid', 'groupingid'], true) && is_int($value) && $value > 0;
            if (!$valid) {
                throw new \moodle_exception('assignmentinvalidfilter', 'mod_smoothlingua');
            }
        }
        if (isset($filters['groupingid']) && !$DB->record_exists('groupings', [
            'id' => $filters['groupingid'], 'courseid' => $modinfo->get_course_id(),
        ])) {
            throw new \moodle_exception('assignmentinvalidfilter', 'mod_smoothlingua');
        }
        foreach (['sectionid', 'subsectionid'] as $key) {
            if (!isset($filters[$key])) {
                continue;
            }
            $section = $modinfo->get_section_info_by_id($filters[$key]);
            if ($section === null || !$section->uservisible || $section->is_delegated() !== ($key === 'subsectionid')) {
                throw new \moodle_exception('assignmentinvalidfilter', 'mod_smoothlingua');
            }
            if ($section->is_delegated() && isset($filters['sectionid'])
                    && (int) $section->get_component_instance()?->get_parent_section()?->id !== $filters['sectionid']) {
                throw new \moodle_exception('assignmentinvalidfilter', 'mod_smoothlingua');
            }
        }
    }

    /**
     * Проверяет отбор урока по фактическим предкам.
     *
     * @param array $path Путь Moodle.
     * @param array $filters Фильтры.
     * @return bool Урок соответствует.
     */
    private static function lesson_matches(array $path, array $filters): bool {
        $levels = array_column($path, 'scopeid', 'level');
        foreach (['section', 'subsection'] as $level) {
            if (isset($filters[$level . 'id']) && $filters[$level . 'id'] !== ($levels[$level] ?? null)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Проверяет фильтры типа, режима и состояния цели.
     *
     * @param array $row Строка.
     * @param array $filters Фильтры.
     * @return bool Строка соответствует.
     */
    private static function row_matches(array $row, array $filters): bool {
        foreach (['kind', 'mode', 'state'] as $key) {
            if (!empty($filters[$key]) && $filters[$key] !== $row[$key]) {
                return false;
            }
        }
        return true;
    }

    /**
     * Использует исходный ID постоянной ноды в диагностике исчезнувшей цели.
     *
     * @param stdClass|false $cfg Сохранённая настройка.
     * @param int $id Постоянный ID.
     * @return string Подпись.
     */
    private static function missing_title(stdClass|false $cfg, int $id): string {
        global $DB;
        $source = $cfg->sourceid ?? $DB->get_field('smoothlingua_node', 'sourceid', ['id' => $id]);
        return is_string($source) ? (text_storage::decode($source) ?? (string) $id) : (string) $id;
    }

    /**
     * Возвращает факты публикации, изменений режима и группировки, которые всегда аннулируют предварительный просмотр.
     *
     * @param array $source Источник.
     * @return array Стабильные факты Moodle.
     */
    private static function revision(array $source): array {
        return [
            $source['publication']['contentid'], $source['row']['groupmode'], (int) $source['cm']->groupingid,
            $source['row']['kind'], array_column($source['row']['branches'], 'nodeid'),
        ];
    }

    /**
     * Подписывает строку сессионным ключом, остающимся на сервере.
     *
     * @param array $data Факты строки.
     * @return string Непрозрачный отпечаток.
     */
    private static function fingerprint(array $data): string {
        global $SESSION;
        $SESSION->smoothlingua_assignment_secret ??= bin2hex(random_bytes(32));
        return hash_hmac('sha256', serialize($data), $SESSION->smoothlingua_assignment_secret);
    }

    /**
     * Хранит подтверждение только в текущей Moodle-сессии.
     *
     * @param int $courseid Курс.
     * @param int $userid Пользователь.
     * @param int $nodeid Постоянная цель.
     * @param array $change Команда.
     * @param string $expected Отпечаток.
     * @param array $plan Проверенные факты.
     * @param array $revision Подтверждённые факты публикации.
     * @return string Случайный токен.
     */
    private static function remember(
        int $courseid,
        int $userid,
        int $nodeid,
        array $change,
        string $expected,
        array $plan,
        array $revision,
    ): string {
        global $SESSION;
        $time = time();
        $remembered = array_filter(
            $SESSION->smoothlingua_assignment_tokens ?? [],
            static fn(array $item): bool => $item['expires'] >= $time,
        );
        $token = bin2hex(random_bytes(24));
        $remembered[$token] = compact('courseid', 'userid', 'nodeid', 'change', 'expected', 'plan', 'revision')
            + ['expires' => $time + self::TOKEN_TTL];
        $SESSION->smoothlingua_assignment_tokens = array_slice($remembered, -300, null, true);
        return $token;
    }

    /**
     * Нормализует ID команды и исключает неверные формы.
     *
     * @param mixed $value Значение команды.
     * @return int Положительный ID либо ноль.
     */
    private static function positive_id(mixed $value): int {
        if (!is_int($value) && (!is_string($value) || (string) (int) $value !== $value)) {
            return 0;
        }
        return max(0, (int) $value);
    }

    /**
     * Формирует исходный результат предпросмотра, включая отказы.
     *
     * @param int $nodeid Цель.
     * @param string $status Исход.
     * @param string|null $reason Причина.
     * @return array Строка предпросмотра.
     */
    private static function preview_item(int $nodeid, string $status = 'ready', ?string $reason = null): array {
        return [
            'nodeid' => $nodeid, 'state' => 'waiting', 'mode' => 'individual', 'swaproles' => false, 'expected' => '',
            'add' => [], 'remove' => [], 'keep' => [], 'rejected' => [], 'requireswait' => false, 'confirmtoken' => null,
            'status' => $status, 'reason' => $reason,
        ];
    }

    /**
     * Формирует один итог, сохраняя только доступные связи.
     *
     * @param int $nodeid Цель.
     * @param string $status Итог команды.
     * @param string|null $reason Причина.
     * @param array $row Текущая допущенная строка.
     * @return array Итог.
     */
    private static function outcome(int $nodeid, string $status, ?string $reason, array $row = []): array {
        return [
            'nodeid' => $nodeid, 'status' => $status, 'reason' => $reason,
            'expected' => $row['expected'] ?? '', 'bindings' => $row['bindings'] ?? [],
        ];
    }
}
