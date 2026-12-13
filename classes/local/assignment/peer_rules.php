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
use context_course;
use mod_smoothlingua\event\peer_rule_changed;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\work_tree;
use moodle_exception;
use moodle_url;
use stdClass;
use Throwable;

/**
 * Хранит локальные правила взаимопроверки и вычисляет их наследование.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class peer_rules {
    /**
     * Читает доступные решения об участии пар в выбранной области.
     *
     * @param context_course $context Контекст курса.
     * @param string $scopekind Вид области.
     * @param int $scopeid ID области.
     * @param int $page Номер страницы, начиная с нуля.
     * @param int $perpage Размер страницы.
     * @param ?int $previewcmid Доступный дочерний урок для проверки пригодности.
     * @return array{scope:array,enabled:bool,rows:list<array>,total:int} Выбранная область и итоговые решения.
     */
    public static function read(
        context_course $context,
        string $scopekind,
        int $scopeid,
        int $page,
        int $perpage,
        ?int $previewcmid = null,
    ): array {
        $scope = course_hierarchy::for_scope($context, $scopekind, $scopeid);
        $state = self::scope_state($context, $scope);
        $preview = $previewcmid === null ? null : self::preview_state($context, $scope, $previewcmid);
        $rules = self::path_rules((int) $context->instanceid, $scope['path']);
        $rows = [];
        foreach ($rules as $groupid => $rule) {
            $group = $state['groups'][$groupid] ?? null;
            if ($group === null && self::group_exists($groupid)) {
                continue;
            }
            $facts = self::pair_facts($state, $groupid);
            $row = self::rule_row($state, $groupid, $rule, $facts);
            if ($preview !== null && $group !== null) {
                $previewfacts = self::pair_facts($preview, $groupid);
                $row['applicability'] = $previewfacts['applicability'];
                $row['reason'] = $previewfacts['reason'];
            }
            $rows[] = $row;
        }
        return ['scope' => $scope, 'enabled' => self::enabled((int) $context->instanceid)] + self::page($rows, $page, $perpage);
    }

    /**
     * Возвращает доступные для добавления пары Moodle.
     *
     * @param context_course $context Контекст курса.
     * @param string $scopekind Вид области.
     * @param int $scopeid ID области.
     * @param int $page Номер страницы, начиная с нуля.
     * @param int $perpage Размер страницы.
     * @return array{rows:list<array{groupid:int,groupname:string,expected:string}>,total:int} Страница допустимых пар.
     */
    public static function candidate_groups(
        context_course $context,
        string $scopekind,
        int $scopeid,
        int $page,
        int $perpage,
    ): array {
        $scope = course_hierarchy::for_scope($context, $scopekind, $scopeid);
        $state = self::scope_state($context, $scope);
        $rules = self::path_rules((int) $context->instanceid, $scope['path']);
        $rows = [];
        foreach ($state['eligible'] as $groupid => $group) {
            $facts = self::pair_facts($state, $groupid);
            if ($facts['reason'] === null) {
                $rows[] = [
                    'groupid' => $groupid,
                    'groupname' => $group['name'],
                    'expected' => self::expected($state, $groupid, $rules[$groupid] ?? null, $facts),
                ];
            }
        }
        usort(
            $rows,
            static fn(array $a, array $b): int => strcmp($a['groupname'], $b['groupname']) ?: $a['groupid'] <=> $b['groupid'],
        );
        return self::page($rows, $page, $perpage);
    }

    /**
     * Сохраняет одно локальное правило после проверки состояния под блокировкой курса.
     *
     * @param context_course $context Контекст курса.
     * @param string $scopekind Вид области.
     * @param int $scopeid ID области.
     * @param int $groupid ID группы.
     * @param string $action Действие add, exclude или remove.
     * @param string $expected Маркер состояния, полученного при чтении.
     * @return array{status:string,row?:array,reason?:string} Сохранённый или текущий исход.
     */
    public static function change(
        context_course $context,
        string $scopekind,
        int $scopeid,
        int $groupid,
        string $action,
        string $expected,
    ): array {
        require_capability('mod/smoothlingua:managepeerassignments', $context);
        if ($groupid <= 0 || !in_array($action, ['add', 'exclude', 'remove'], true)) {
            return ['status' => 'incompatible', 'reason' => $groupid <= 0 ? 'invalid_group' : 'invalid_action'];
        }
        $courseid = (int) $context->instanceid;
        $lock = deletion_fence::lock_course($courseid, 5, 60);
        if ($lock === false) {
            throw new moodle_exception('temporarilyunavailable', 'mod_smoothlingua');
        }
        try {
            $scope = course_hierarchy::for_scope($context, $scopekind, $scopeid);
            $state = self::scope_state($context, $scope);
            return self::change_locked($state, $groupid, $action, $expected);
        } finally {
            $lock->release();
        }
    }

    /**
     * Возвращает ближайшее решение для каждой группы на подтверждённом пути.
     *
     * @param int $courseid Курс пути.
     * @param list<array{scopekind:string,scopeid:int,level:string,label:string}> $path Подтверждённый путь.
     * @return array<int,array{action:string,source:array}> Эффективные решения по ID группы.
     */
    public static function effective_for_path(int $courseid, array $path): array {
        return array_map(static fn(array $rule): array => $rule['effective'], self::path_rules($courseid, $path));
    }

    /**
     * Читает независимо управляемый флаг выдачи взаимопроверок.
     *
     * @param int $courseid ID курса.
     * @return bool Разрешена ли выдача новых взаимопроверок.
     */
    public static function enabled(int $courseid): bool {
        global $DB;
        return (int) $DB->get_field('smoothlingua_coursecfg', 'peerreviewenabled', ['courseid' => $courseid]) === 1;
    }

    /**
     * Читает диагностику правил больше не публикуемых или неприменимых нод.
     *
     * @param context_course $context Контекст курса.
     * @param int $lessonid ID действующего урока.
     * @param int $page Номер страницы, начиная с нуля.
     * @param int $perpage Размер страницы.
     * @return array{rows:list<array>,total:int} Диагностика по доступным группам.
     */
    public static function inactive_nodes(context_course $context, int $lessonid, int $page, int $perpage): array {
        global $DB;

        $scope = course_hierarchy::for_scope($context, 'lesson', $lessonid);
        $state = self::scope_state($context, $scope);
        $publication = reader::read_display_publication($state['cm']);
        if ($publication === null || $publication['lessonid'] !== $lessonid) {
            throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
        }
        $rules = $DB->get_records_sql(
            "SELECT p.id, p.scopeid, p.groupid, p.enabled, g.id AS currentgroupid
               FROM {smoothlingua_peerrule} p
               JOIN {smoothlingua_node} n ON n.id = p.scopeid AND n.lessonid = :lessonid
          LEFT JOIN {groups} g ON g.id = p.groupid
              WHERE p.courseid = :courseid AND p.scopekind = :scopekind
           ORDER BY p.scopeid, p.groupid",
            ['lessonid' => $lessonid, 'courseid' => $context->instanceid, 'scopekind' => 'node'],
        );
        return self::page(self::inactive_rows($rules, $state, $publication), $page, $perpage);
    }

    /**
     * Удаляет правила физически удалённого курса под блокировкой вызывающей стороны.
     *
     * @param int $courseid ID удалённого курса.
     */
    public static function delete_course(int $courseid): void {
        global $DB;
        $DB->delete_records('smoothlingua_peerrule', ['courseid' => $courseid]);
    }

    /**
     * Удаляет правила физически удалённого раздела под блокировкой вызывающей стороны.
     *
     * @param int $courseid ID курса.
     * @param int $sectionid ID удалённого раздела.
     */
    public static function delete_section(int $courseid, int $sectionid): void {
        global $DB;
        $DB->delete_records('smoothlingua_peerrule', ['courseid' => $courseid, 'scopekind' => 'section', 'scopeid' => $sectionid]);
    }

    /**
     * Удаляет правила физически удаляемого урока до удаления его постоянных нод.
     *
     * @param int $courseid ID курса.
     * @param int $lessonid ID удаляемого урока.
     */
    public static function delete_lesson(int $courseid, int $lessonid): void {
        global $DB;
        $DB->delete_records_select(
            'smoothlingua_peerrule',
            'courseid = :courseid AND ((scopekind = :lessonkind AND scopeid = :lessonid)
              OR (scopekind = :nodekind AND scopeid IN (SELECT id FROM {smoothlingua_node} WHERE lessonid = :nodelessonid)))',
            ['courseid' => $courseid, 'lessonkind' => 'lesson', 'lessonid' => $lessonid, 'nodekind' => 'node',
                'nodelessonid' => $lessonid],
        );
    }

    /**
     * Применяет команду к заново разрешённому правилу и проверенной группе.
     *
     * @param array $state Текущее состояние области и групп.
     * @param int $groupid ID группы.
     * @param string $action Изменение локальной строки.
     * @param string $expected Маркер формы.
     * @return array Исход команды.
     */
    private static function change_locked(array $state, int $groupid, string $action, string $expected): array {
        $context = $state['context'];
        $scope = $state['scope'];
        $group = $state['groups'][$groupid] ?? null;
        if ($group === null && (self::group_exists($groupid) || $action !== 'remove')) {
            return ['status' => 'incompatible', 'reason' => 'group_unavailable'];
        }
        $rule = self::path_rules((int) $context->instanceid, $scope['path'], $groupid)[$groupid] ?? null;
        $facts = self::pair_facts($state, $groupid);
        $row = self::rule_row($state, $groupid, $rule, $facts);
        $target = $action === 'remove' ? null : $action;
        if ($row['localaction'] === $target && self::same_context($expected, $row['expected'])
                && ($action !== 'add' || $facts['reason'] === null)) {
            return ['status' => 'unchanged', 'row' => $row];
        }
        if ($group === null && !isset($rule['local'])) {
            return ['status' => 'incompatible', 'reason' => 'group_unavailable'];
        }
        if (!hash_equals($row['expected'], $expected)) {
            return ['status' => 'stale', 'row' => $row];
        }
        if ($action === 'add' && $facts['reason'] !== null) {
            return ['status' => 'incompatible', 'row' => $row, 'reason' => $facts['reason']];
        }
        if ($action === 'exclude' && ($rule['inherited']['action'] ?? null) !== 'add') {
            return ['status' => 'incompatible', 'row' => $row, 'reason' => 'not_inherited'];
        }

        self::save($state, $groupid, $action, $rule['local'] ?? null);
        $rule = self::path_rules((int) $context->instanceid, $scope['path'], $groupid)[$groupid] ?? null;
        return ['status' => 'saved', 'row' => self::rule_row($state, $groupid, $rule, $facts)];
    }

    /**
     * Сохраняет правило и ставит событие Moodle в очередь принятой транзакции.
     *
     * @param array $state Подтверждённое состояние области.
     * @param int $groupid ID группы.
     * @param string $action Локальное изменение.
     * @param ?stdClass $local Существующая локальная запись.
     */
    private static function save(array $state, int $groupid, string $action, ?stdClass $local): void {
        global $DB;

        $context = $state['context'];
        $scope = $state['scope'];
        $event = peer_rule_changed::create([
            'context' => $context,
            'userid' => $state['userid'],
            'other' => [
                'scopekind' => $scope['scopekind'],
                'scopeid' => $scope['scopeid'],
                'groupid' => $groupid,
                'action' => $action,
            ],
        ]);
        $transaction = $DB->start_delegated_transaction();
        try {
            self::write_local($state, $groupid, $action, $local);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
        $event->trigger();
    }

    /**
     * Записывает решение для ключа области в транзакции сохранения.
     *
     * @param array $state Подтверждённое состояние области.
     * @param int $groupid ID группы.
     * @param string $action Локальное изменение.
     * @param ?stdClass $local Существующая локальная запись.
     */
    private static function write_local(array $state, int $groupid, string $action, ?stdClass $local): void {
        global $DB;

        if ($action === 'remove') {
            $DB->delete_records('smoothlingua_peerrule', ['id' => $local->id]);
            return;
        }
        $scope = $state['scope'];
        $record = (object) [
            'courseid' => $state['context']->instanceid,
            'scopekind' => $scope['scopekind'],
            'scopeid' => $scope['scopeid'],
            'groupid' => $groupid,
            'enabled' => (int) ($action === 'add'),
            'usermodified' => $state['userid'],
            'timemodified' => time(),
        ];
        if ($local === null) {
            $DB->insert_record('smoothlingua_peerrule', $record);
        } else {
            $record->id = $local->id;
            $DB->update_record('smoothlingua_peerrule', $record);
        }
    }

    /**
     * Читает правила пути одной выборкой и сохраняет ближайший источник отдельно для каждой группы.
     *
     * @param int $courseid Подтверждённый курс.
     * @param list<array> $path Путь от курса к выбранной области.
     * @param ?int $groupid Ограничение для команды по одной группе.
     * @return array<int,array{effective:array,local?:stdClass,inherited?:array,version:list<array>}> Решения по группам.
     */
    private static function path_rules(int $courseid, array $path, ?int $groupid = null): array {
        global $DB;
        if ($path === []) {
            return [];
        }
        $params = ['courseid' => $courseid];
        $terms = [];
        foreach ($path as $index => $scope) {
            $params['kind' . $index] = $scope['scopekind'];
            $params['scope' . $index] = $scope['scopeid'];
            $terms[] = "(scopekind = :kind{$index} AND scopeid = :scope{$index})";
        }
        $where = 'courseid = :courseid AND (' . implode(' OR ', $terms) . ')';
        if ($groupid !== null) {
            $where .= ' AND groupid = :groupid';
            $params['groupid'] = $groupid;
        }
        $byscope = [];
        foreach ($DB->get_records_select('smoothlingua_peerrule', $where, $params, 'id ASC') as $record) {
            $byscope[$record->scopekind][(int) $record->scopeid][] = $record;
        }
        return self::reduce_path($path, $byscope);
    }

    /**
     * Сохраняет локальное, унаследованное и эффективное решение для каждой пары.
     *
     * @param list<array> $path Путь от курса к выбранной области.
     * @param array $byscope Записи в разрезе вида и ID области.
     * @return array Правила по ID группы в устойчивом порядке.
     */
    private static function reduce_path(array $path, array $byscope): array {
        $rules = [];
        $last = count($path) - 1;
        foreach ($path as $index => $scope) {
            foreach ($byscope[$scope['scopekind']][$scope['scopeid']] ?? [] as $record) {
                $groupid = (int) $record->groupid;
                $decision = ['action' => self::action($record), 'source' => $scope];
                $rules[$groupid]['effective'] = $decision;
                $rules[$groupid]['version'][] = [
                    (int) $record->id, (int) $record->enabled, (int) $record->usermodified, (int) $record->timemodified,
                ];
                if ($index === $last) {
                    $rules[$groupid]['local'] = $record;
                } else {
                    $rules[$groupid]['inherited'] = $decision;
                }
            }
        }
        ksort($rules, SORT_NUMERIC);
        return $rules;
    }

    /**
     * Загружает видимую область групп и допустимых кандидатов для выбранного контекста.
     *
     * @param context_course $context Контекст курса.
     * @param array $scope Подтверждённая область.
     * @param ?cm_info $cm Конкретный CM для проверки пригодности.
     * @return array Состояние области для проекции и команды.
     */
    private static function scope_state(context_course $context, array $scope, ?cm_info $cm = null): array {
        global $USER;

        $courseid = (int) $context->instanceid;
        $modinfo = get_fast_modinfo($courseid);
        $cm ??= isset($scope['cmid']) ? $modinfo->get_cm($scope['cmid']) : null;
        $groupmode = (int) ($cm === null
            ? groups_get_course_groupmode($modinfo->get_course())
            : groups_get_activity_groupmode($cm));
        $groupcontext = $cm === null ? $context : $cm->context;
        $userid = (int) $USER->id;
        $member = $groupmode === SEPARATEGROUPS && !has_capability('moodle/site:accessallgroups', $groupcontext) ? $userid : 0;
        $lessons = null;
        return [
            'context' => $context,
            'scope' => $scope,
            'userid' => $userid,
            'cm' => $cm,
            'groupmode' => $groupmode,
            'groups' => groups_get_all_groups($courseid, $member),
            'eligible' => groups::visible_peer_groups($cm ?? $context, $userid),
            'lessons' => static function () use ($modinfo, $context, $scope, $userid, &$lessons): array {
                return $lessons ??= self::lesson_options($modinfo, $context, $scope, $userid);
            },
        ];
    }

    /**
     * Подтверждает конкретный урок-потомок для предпросмотра широкой области.
     *
     * @param context_course $context Контекст курса.
     * @param array $scope Подтверждённая область.
     * @param int $cmid CM урока.
     * @return array Состояние в контексте выбранного урока.
     */
    private static function preview_state(context_course $context, array $scope, int $cmid): array {
        $modinfo = get_fast_modinfo((int) $context->instanceid);
        $cm = $modinfo->get_cms()[$cmid] ?? null;
        if (isset($scope['cmid']) || $cm === null || !self::starts_with(course_hierarchy::lesson_path($cm), $scope['path'])) {
            throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
        }
        return self::scope_state($context, $scope, $cm);
    }

    /**
     * Находит доступные уроки, где могут действовать модульные переопределения курса.
     *
     * @param \course_modinfo $modinfo Modinfo текущего пользователя.
     * @param context_course $context Контекст курса.
     * @param array $scope Подтверждённая область курса или раздела.
     * @param int $userid Управляющий, чей доступ к группам проверен.
     * @return list<array{cm:cm_info,groups:array}> Доступные уроки и допущенные для них группы.
     */
    private static function lesson_options(\course_modinfo $modinfo, context_course $context, array $scope, int $userid): array {
        $page = course_hierarchy::descendant_lessons($context, $scope['scopekind'], $scope['scopeid'], 0, PHP_INT_MAX);
        $lessons = [];
        foreach ($page['rows'] as $row) {
            $cm = $modinfo->get_cm($row['cmid']);
            $lessons[] = ['cm' => $cm, 'groups' => groups::visible_peer_groups($cm, $userid)];
        }
        return $lessons;
    }

    /**
     * Сверяет принадлежность урока выбранной области по подтверждённым ключам.
     *
     * @param list<array> $path Путь урока.
     * @param list<array> $prefix Путь выбранной области.
     * @return bool Урок является потомком области.
     */
    private static function starts_with(array $path, array $prefix): bool {
        foreach ($prefix as $index => $scope) {
            if (($path[$index]['scopekind'] ?? null) !== $scope['scopekind']
                    || ($path[$index]['scopeid'] ?? null) !== $scope['scopeid']) {
                return false;
            }
        }
        return count($path) > count($prefix);
    }

    /**
     * Проверяет пригодность видимой группы без передачи её состава странице.
     *
     * @param array $state Состояние области и групп.
     * @param int $groupid ID группы.
     * @return array{applicability:string,reason:?string,members:array} Пригодность и факты для маркера.
     */
    private static function pair_facts(array $state, int $groupid): array {
        $group = $state['groups'][$groupid] ?? null;
        $reason = self::group_reason($state, $groupid, $group);
        if ($reason !== null) {
            return ['applicability' => 'inapplicable', 'reason' => $reason, 'members' => []];
        }
        $cm = $state['cm'];
        $members = groups::eligible_members($cm === null ? $state['context'] : $cm->context, $groupid);
        if ($cm === null) {
            return self::course_pair_facts($state, $groupid, $members);
        }
        $reason = count($members) !== 2 ? 'pair_size' : null;
        if ($reason === null && !self::pair_can_access($cm, $members)) {
            $reason = 'lesson_unavailable';
        }
        return ['applicability' => $reason === null ? 'applicable' : 'inapplicable', 'reason' => $reason, 'members' => $members];
    }

    /**
     * Объясняет препятствия подбора, которые разрешено показать управляющему.
     *
     * @param array $state Состояние области.
     * @param int $groupid ID группы.
     * @param ?stdClass $group Группа из нативного видимого каталога.
     * @return ?string Код причины либо допуск к проверке состава.
     */
    private static function group_reason(array $state, int $groupid, ?stdClass $group): ?string {
        global $DB;

        if ($group === null) {
            return self::group_exists($groupid) ? 'group_unavailable' : 'group_deleted';
        }
        if (!(bool) $group->participation) {
            return 'group_not_participating';
        }
        $groupingid = (int) ($state['cm']->groupingid ?? 0);
        if ($groupingid > 0 && !$DB->record_exists('groupings_groups', ['groupingid' => $groupingid, 'groupid' => $groupid])) {
            return 'group_outside_grouping';
        }
        if (!isset($state['eligible'][$groupid]) || ((int) $group->visibility === GROUPS_VISIBILITY_OWN
                && !has_capability('moodle/course:viewhiddengroups', $state['context']))) {
            return 'group_unavailable';
        }
        return null;
    }

    /**
     * Проверяет двух допустимых участников курса или хотя бы одного доступного урока.
     *
     * @param array $state Состояние широкой области.
     * @param int $groupid ID группы.
     * @param list<int> $members Допущенные участники в контексте курса.
     * @return array Пригодность до выбора конкретного урока.
     */
    private static function course_pair_facts(array $state, int $groupid, array $members): array {
        if (count($members) === 2) {
            return ['applicability' => 'depends_on_lesson', 'reason' => null, 'members' => $members];
        }
        foreach ($state['lessons']() as $lesson) {
            if (!isset($lesson['groups'][$groupid])) {
                continue;
            }
            $cm = $lesson['cm'];
            $lessonmembers = groups::eligible_members($cm->context, $groupid);
            if (count($lessonmembers) === 2 && self::pair_can_access($cm, $lessonmembers)) {
                return ['applicability' => 'depends_on_lesson', 'reason' => null, 'members' => [$cm->id, $lessonmembers]];
            }
        }
        return ['applicability' => 'inapplicable', 'reason' => 'pair_size', 'members' => $members];
    }

    /**
     * Проверяет доступ обоих подтверждённых участников к уроку.
     *
     * @param cm_info $cm Действующий CM урока.
     * @param list<int> $members Допущенные члены пары.
     * @return bool Оба участника могут открыть урок и сдать работу.
     */
    private static function pair_can_access(cm_info $cm, array $members): bool {
        foreach ($members as $userid) {
            if (!course_hierarchy::learner_can_access($cm, $userid)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Формирует разрешённую строку правила без ID участников.
     *
     * @param array $state Состояние области.
     * @param int $groupid ID группы.
     * @param ?array $rule Решения по этим области и группе.
     * @param array $facts Результат проверки пригодности.
     * @return array{groupid:int,groupname:?string,localaction:?string,inheritedaction:?string,
     *     inheritedsource:?array,source:?array,effectiveaction:?string,applicability:string,
     *     reason:?string,expected:string} Проекция строки для страницы.
     */
    private static function rule_row(array $state, int $groupid, ?array $rule, array $facts): array {
        return [
            'groupid' => $groupid,
            'groupname' => $state['groups'][$groupid]->name ?? null,
            'localaction' => isset($rule['local']) ? self::action($rule['local']) : null,
            'inheritedaction' => $rule['inherited']['action'] ?? null,
            'inheritedsource' => $rule['inherited']['source'] ?? null,
            'source' => $rule['effective']['source'] ?? null,
            'effectiveaction' => $rule['effective']['action'] ?? null,
            'applicability' => $facts['applicability'],
            'reason' => $facts['reason'],
            'expected' => self::expected($state, $groupid, $rule, $facts),
        ];
    }

    /**
     * Строит маркер контекста и состояния правил для обнаружения конфликтов и повторов.
     *
     * @param array $state Состояние области.
     * @param int $groupid ID группы.
     * @param ?array $rule Решения и версии записей.
     * @param array $facts Факты текущей пригодности пары.
     * @return string Маркер формы.
     */
    private static function expected(array $state, int $groupid, ?array $rule, array $facts): string {
        $scope = $state['scope'];
        $keys = array_map(static fn(array $row): array => [$row['scopekind'], $row['scopeid']], $scope['path']);
        $context = [
            $state['userid'], (int) $state['context']->id, $keys, $scope['contentid'] ?? null, $groupid,
            $state['groupmode'], (int) ($state['cm']->groupingid ?? 0), $facts,
        ];
        return hash_hmac('sha256', serialize($context), sesskey()) . hash('sha256', serialize($rule['version'] ?? []));
    }

    /**
     * Различает повтор той же команды и команду со старым контекстом области или состава.
     *
     * @param string $expected Маркер из формы.
     * @param string $current Маркер после повторной проверки.
     * @return bool Контекст подписи совпадает.
     */
    private static function same_context(string $expected, string $current): bool {
        return preg_match('/\A[a-f0-9]{128}\z/D', $expected) === 1
            && hash_equals(substr($current, 0, 64), substr($expected, 0, 64));
    }

    /**
     * Проецирует сохранённые правила нод, исключённых из текущей классификации.
     *
     * @param array $rules Локальные правила нод урока.
     * @param array $state Подтверждённая область урока.
     * @param array $publication Текущий опубликованный урок.
     * @return list<array> Диагностические строки.
     */
    private static function inactive_rows(array $rules, array $state, array $publication): array {
        $tree = work_tree::classify($publication);
        $placed = array_column($publication['placements'], 'nodeid', 'nodeid');
        $url = new moodle_url('/mod/smoothlingua/view.php', ['id' => $publication['cmid']]);
        $rows = [];
        foreach ($rules as $rule) {
            $nodeid = (int) $rule->scopeid;
            $groupid = (int) $rule->groupid;
            $groupname = $state['groups'][$groupid]->name ?? null;
            if (($tree[$nodeid]['kind'] ?? null) !== null || ($groupname === null && $rule->currentgroupid !== null)) {
                continue;
            }
            $rows[] = [
                'nodeid' => $nodeid, 'localaction' => self::action($rule), 'groupid' => $groupid, 'groupname' => $groupname,
                'reason' => isset($placed[$nodeid]) ? 'node_inapplicable' : 'node_missing', 'lessonurl' => $url,
            ];
        }
        return $rows;
    }

    /**
     * Возвращает действие сохранённого правила.
     *
     * @param stdClass $record Правило Moodle DML.
     * @return string Действие add или exclude.
     */
    private static function action(stdClass $record): string {
        return (int) $record->enabled === 1 ? 'add' : 'exclude';
    }

    /**
     * Отличает удалённую группу от действующей группы, скрытой для страницы.
     *
     * @param int $groupid ID группы из правила.
     * @return bool Группа ещё существует в Moodle.
     */
    private static function group_exists(int $groupid): bool {
        global $DB;
        return $DB->record_exists('groups', ['id' => $groupid]);
    }

    /**
     * Выбирает страницу после проверки доступа и пригодности.
     *
     * @param list<array> $rows Строки в устойчивом порядке.
     * @param int $page Номер страницы, начиная с нуля.
     * @param int $perpage Размер страницы.
     * @return array{rows:list<array>,total:int} Страница и число строк.
     */
    private static function page(array $rows, int $page, int $perpage): array {
        $size = max(1, $perpage);
        return ['rows' => array_slice($rows, max(0, $page) * $size, $size), 'total' => count($rows)];
    }
}
