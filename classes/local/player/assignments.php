<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Допуск к ветвям и чтение личных сведений о речевой практике.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\player;

use cm_info;
use context_module;
use core\component;
use core\plugin_manager;
use core_user;
use mod_smoothlingua\integration\assignment_provider;
use mod_smoothlingua\integration\meeting_provider;
use mod_smoothlingua\integration\speaking_provider;
use moodle_url;
use Throwable;

/**
 * Сопоставляет зафиксированное дерево с ответами настроенных компонентов Moodle.
 *
 * @internal Вызывается снимком после допуска к текущему элементу курса.
 */
final class assignments {
    /** @var list<string> Действующие режимы речевой практики. */
    private const array MODES = ['individual', 'pair', 'group'];

    /** @var string Части имени маршрута, обозначающие перенаправление или изменение. */
    private const string UNSAFE_ACTION = 'accept|add|assign|book|cancel|change|complete|confirm|create|decline|delete|edit|'
        . 'enqueue|enrol|execute|grant|invite|join|leave|login|logout|move|post|publish|redirect|remove|reset|reschedule|'
        . 'restore|revoke|run|save|schedule|send|set|start|submit|toggle|unenrol|update|upload|write';

    /** @var list<string> Допустимые явные команды чтения. */
    private const array READ_ACTIONS = ['display', 'history', 'list', 'open', 'read', 'show', 'view'];

    /**
     * Разрешает области на всей авторской топологии до выбора экранной вкладки.
     *
     * @param cm_info $cm Действующий элемент курса для текущего пользователя.
     * @param context_module $context Контекст элемента.
     * @param array $publication Зафиксированная публикация от reader.
     * @param int $userid Текущий пользователь Moodle.
     * @return array{visible:array<int,true>,scopes:array<int,array{state:string,branches:list<int>,assignments:list<array>}>}
     *     Допущенные размещения и решения о проверенных областях.
     */
    public static function resolve(cm_info $cm, context_module $context, array $publication, int $userid): array {
        $binding = self::binding($cm, $context, $publication, $userid);
        if ($binding === null) {
            return ['visible' => [], 'scopes' => []];
        }

        $preview = has_capability('mod/smoothlingua:viewallvariants', $context, $userid);
        return self::resolve_scopes($cm, $publication['placements'], $binding, $preview);
    }

    /**
     * Разрешает личный маршрут для условия выполнения Moodle.
     *
     * @param cm_info $cm Элемент курса, разрешённый для проверяемого пользователя.
     * @param array $publication Зафиксированная публикация от reader.
     * @param int $userid Пользователь из условия Moodle.
     * @return array{visible:array<int,true>,scopes:array<int,array{state:string,branches:list<int>,assignments:list<array>}>}
     */
    public static function resolve_progress(cm_info $cm, array $publication, int $userid): array {
        $binding = self::publication_binding($cm, $cm->context, $publication, $userid);
        if ($binding === null) {
            return ['visible' => [], 'scopes' => []];
        }

        return self::resolve_scopes($cm, $publication['placements'], $binding, preview: false);
    }

    /**
     * Применяет подтверждённые или неизвестные факты назначения к зафиксированному дереву.
     *
     * @param cm_info $cm Элемент курса.
     * @param list<array> $placements Топология публикации.
     * @param array $binding Проверенный контекст пользователя и публикации.
     * @param bool $preview Разрешить расширенный служебный просмотр.
     * @return array{visible:array<int,true>,scopes:array<int,array>} Допущенная топология и области.
     */
    private static function resolve_scopes(cm_info $cm, array $placements, array $binding, bool $preview): array {
        $scopes = self::authored_scopes($placements);
        [$state, $responses] = self::read_assignments($binding, array_values($scopes));
        return self::apply_scopes($cm, $binding, $placements, $scopes, $state, $responses, $preview);
    }

    /**
     * Читает подтверждения и при необходимости готовые действия только для допущенных маршрутов.
     *
     * @param cm_info $cm Действующий элемент курса для текущего пользователя.
     * @param array $publication Зафиксированная публикация от reader.
     * @param int $userid Текущий пользователь Moodle.
     * @param list<array> $routes Допущенные задачи и назначения снимка в действующем порядке.
     * @param string $purpose Режим page со строками или answers только с доказательствами.
     * @return array<int,array{state:string,rows:list<array>,accepted:list<array>,completed:bool}> Результаты по ID задач.
     */
    public static function speaking(cm_info $cm, array $publication, int $userid, array $routes, string $purpose): array {
        if (!in_array($purpose, ['page', 'answers'], true) || $routes === [] || isguestuser($userid)) {
            return [];
        }
        $binding = self::binding($cm, $cm->context, $publication, $userid);
        if ($binding === null) {
            return [];
        }
        $routes = self::current_routes($cm, $binding, $publication['placements'], $routes);
        if ($routes === []) {
            return [];
        }

        $keys = self::speaking_keys($binding, $routes);
        [$state, $statuses, $chatdir] = self::read_statuses($binding, array_values($routes), $keys, $purpose);
        $meetings = [];
        $meetingdir = '';
        if ($purpose === 'page') {
            [$meetings, $meetingdir] = self::read_meetings($binding, $routes, $keys);
        }
        $results = [];
        foreach ($routes as $nodeid => $route) {
            $results[$nodeid] = self::speaking_result(
                $binding['userid'],
                $route,
                $keys[$nodeid],
                $state,
                $statuses[$nodeid] ?? [],
                $meetings[$nodeid] ?? [],
                $chatdir,
                $meetingdir,
                $purpose,
            );
        }
        return $results;
    }

    /**
     * Связывает контекст провайдера с CM, публикацией и фактическим зрителем.
     *
     * @param cm_info $cm Элемент курса.
     * @param context_module $context Его модульный контекст.
     * @param array $publication Зафиксированная публикация.
     * @param int $userid Текущий пользователь.
     * @return array{courseid:int,cmid:int,lessonid:int,lessonsourceid:string,userid:int,groupingid:int,groupmode:int}|null
     *     Проверенный контекст чтения.
     */
    private static function binding(cm_info $cm, context_module $context, array $publication, int $userid): ?array {
        global $USER;

        return $userid === (int) $USER->id ? self::publication_binding($cm, $context, $publication, $userid) : null;
    }

    /**
     * Сверяет пользователя modinfo и метаданные публикации с текущим элементом курса.
     *
     * @param cm_info $cm Элемент курса.
     * @param context_module $context Его модульный контекст.
     * @param array $publication Зафиксированная публикация.
     * @param int $userid Пользователь из modinfo.
     * @return array{courseid:int,cmid:int,lessonid:int,lessonsourceid:string,userid:int,groupingid:int,groupmode:int}|null
     */
    private static function publication_binding(cm_info $cm, context_module $context, array $publication, int $userid): ?array {
        if ($userid <= 0 || $userid !== (int) $cm->get_modinfo()->get_user_id()
                || $cm->modname !== 'smoothlingua' || $cm->deletioninprogress || !$cm->uservisible
                || (int) $context->instanceid !== (int) $cm->id || (int) $context->id !== (int) $cm->context->id
                || !self::matches($publication, [
                    'cmid' => (int) $cm->id,
                    'courseid' => (int) $cm->course,
                    'instanceid' => (int) $cm->instance,
                    'contextid' => (int) $context->id,
                ]) || !self::positive_int($publication['lessonid'] ?? null)
                || !is_string($publication['sourceid'] ?? null) || !is_array($publication['placements'] ?? null)
                || !has_capability('mod/smoothlingua:view', $context, $userid)) {
            return null;
        }
        return [
            'courseid' => (int) $cm->course,
            'cmid' => (int) $cm->id,
            'lessonid' => $publication['lessonid'],
            'lessonsourceid' => $publication['sourceid'],
            'userid' => $userid,
            'groupingid' => (int) $cm->groupingid,
            'groupmode' => (int) groups_get_activity_groupmode($cm),
        ];
    }

    /**
     * Собирает области в порядке публикации. Материалы ключа остаются за отдельной проверкой Answers.
     *
     * @param list<array> $placements Топология с родителями перед потомками.
     * @return array<int,array{nodeid:int,sourceid:string,type:string,branches:list<array>,mode:?string}> Области по ID размещения.
     */
    private static function authored_scopes(array $placements): array {
        $excluded = [];
        $insidevariants = [];
        $scopes = [];
        foreach ($placements as $node) {
            $id = $node['placementid'];
            $parent = $node['parentplacementid'];
            $type = $node['nodetype'];
            if ($type === 'answerKey' || isset($excluded[$parent])
                    || ($type === 'variant' && ($scopes[$parent]['type'] ?? null) !== 'variants')) {
                $excluded[$id] = true;
                continue;
            }
            $identity = ['nodeid' => $node['nodeid'], 'sourceid' => $node['sourceid']];
            if ($type === 'variant') {
                $scopes[$parent]['branches'][] = $identity;
            }
            if ($type === 'variants' || isset($insidevariants[$parent])) {
                $insidevariants[$id] = true;
            }
            if ($type === 'variants' || ($type === 'task' && $node['speaking'] === true && !isset($insidevariants[$id]))) {
                $scopes[$id] = $identity + [
                    'type' => $type,
                    'branches' => [],
                    'mode' => $type === 'task' ? ($node['speakingmode'] ?? 'individual') : null,
                ];
            }
        }
        return $scopes;
    }

    /**
     * Один запрос назначений для зафиксированной топологии текущего урока.
     *
     * @param array $context Проверенный контекст провайдера.
     * @param list<array> $scopes Области в порядке публикации.
     * @return array{0:string,1:array} Состояние подключения и ответы областей.
     */
    private static function read_assignments(array $context, array $scopes): array {
        global $USER;

        if ($scopes === []) {
            return ['unbound', []];
        }
        if ($context['userid'] !== (int) $USER->id || isguestuser($context['userid'])) {
            $component = get_config('mod_smoothlingua', 'assignmentsprovider');
            return [$component === false || $component === '' ? 'unbound' : 'unavailable', []];
        }
        [$state, $provider] = self::provider('assignmentsprovider', assignment_provider::class);
        if (!$provider instanceof assignment_provider) {
            return [$state, []];
        }
        try {
            return ['ready', $provider->assignments($context, $scopes)];
        } catch (Throwable) {
            return ['error', []];
        }
    }

    /**
     * Пересекает родительские допуски. Служебный просмотр не превращает расширенную видимость в назначение.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $context Проверенный контекст провайдера.
     * @param list<array> $placements Топология в порядке публикации.
     * @param array<int,array> $scopes Авторские области по ID размещения.
     * @param string $state Состояние подключения назначений.
     * @param array $responses Ответы провайдера по постоянному ID области.
     * @param bool $preview Действующее право просмотра всех вариантов.
     * @return array{visible:array<int,true>,scopes:array<int,array>} Допущенная топология и области.
     */
    private static function apply_scopes(
        cm_info $cm,
        array $context,
        array $placements,
        array $scopes,
        string $state,
        array $responses,
        bool $preview,
    ): array {
        $visible = [];
        $personal = [];
        $decisions = [];
        $personalbranches = [];
        $groups = null;
        foreach ($placements as $node) {
            $id = $node['placementid'];
            $parent = $node['parentplacementid'];
            if ($parent !== null && !isset($visible[$parent])) {
                continue;
            }
            $scope = $scopes[$id] ?? null;
            $own = $parent === null || isset($personal[$parent]);
            if ($node['nodetype'] === 'variant') {
                $parentbranches = $decisions[$scopes[$parent]['nodeid'] ?? 0]['branches'] ?? [];
                if (!in_array($node['nodeid'], $parentbranches, true)) {
                    continue;
                }
                $own = $own && isset($personalbranches[$parent][$node['nodeid']]);
            }
            $visible[$id] = true;
            if ($own) {
                $personal[$id] = true;
            }
            if ($scope === null) {
                continue;
            }

            $authored = array_column($scope['branches'], 'nodeid');
            $decision = $own
                ? self::scope_decision($cm, $context, $scope, $authored, $state, $responses, $groups)
                : self::decision('preview');
            $personalbranches[$id] = array_fill_keys($decision['branches'], true);
            $decisions[$scope['nodeid']] = $preview ? self::decision('preview', $authored, $decision['assignments']) : $decision;
        }
        return ['visible' => $visible, 'scopes' => $decisions];
    }

    /**
     * Принимает ровно актуальный ответ своей области и сопоставляет ветви с составами.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $context Проверенный контекст провайдера.
     * @param array $scope Запрошенная область.
     * @param list<int> $authored Допустимые непосредственные варианты области.
     * @param string $state Состояние подключения.
     * @param array $responses Чтение областей от провайдера.
     * @param array|null $groups Уже прочитанные применимые группы, заполняются по необходимости.
     * @return array{state:string,branches:list<int>,assignments:list<array>} Решение по области.
     */
    private static function scope_decision(
        cm_info $cm,
        array $context,
        array $scope,
        array $authored,
        string $state,
        array $responses,
        ?array &$groups,
    ): array {
        if ($state === 'unbound') {
            return self::decision('free', $authored);
        }
        if ($state !== 'ready') {
            return self::decision($state);
        }
        $identity = self::personal_key($context) + ['scopeid' => $scope['nodeid'], 'scopesourceid' => $scope['sourceid']];
        $response = $responses[$scope['nodeid']] ?? null;
        if (!is_array($response) || !self::matches($response, $identity)
                || !self::has_fields($response, $identity + ['state' => null, 'branches' => null, 'assignments' => null])
                || !self::valid_branches($response['branches'], $authored)
                || !is_array($response['assignments']) || !array_is_list($response['assignments'])) {
            return self::decision('error');
        }
        $branches = array_values(array_intersect($authored, $response['branches']));
        if ($response['state'] === 'free' && $response['assignments'] === []) {
            return self::decision('free', $branches);
        }
        if ($response['state'] === 'waiting' && $response['assignments'] === [] && $branches === []) {
            return self::decision('waiting');
        }
        if ($response['state'] !== 'assigned' || $response['assignments'] === []) {
            return self::decision('error');
        }
        return self::assigned_scope($cm, $context, $scope, $branches, $response['assignments'], $groups);
    }

    /**
     * Проверяет все составы области до выдачи хотя бы одной назначенной ветви.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $context Проверенный контекст провайдера.
     * @param array $scope Запрошенная область.
     * @param list<int> $branches Подтверждаемые ветви в авторском порядке.
     * @param list<mixed> $candidates Заявленные составы.
     * @param array|null $groups Кеш групп этой операции.
     * @return array{state:string,branches:list<int>,assignments:list<array>} Решение по области.
     */
    private static function assigned_scope(
        cm_info $cm,
        array $context,
        array $scope,
        array $branches,
        array $candidates,
        ?array &$groups,
    ): array {
        $identity = self::personal_key($context) + ['scopeid' => $scope['nodeid']];
        $covered = [];
        $assignments = [];
        foreach ($candidates as $candidate) {
            if (!self::valid_assignment($cm, $identity, $candidate, $branches, $scope['mode'], $groups)
                    || isset($assignments[':' . $candidate['id']])) {
                return self::decision('error');
            }
            if ($candidate['branchid'] !== null) {
                $covered[$candidate['branchid']] = true;
            }
            $assignments[':' . $candidate['id']] = [
                'id' => $candidate['id'],
                'scopeid' => $scope['nodeid'],
                'branchid' => $candidate['branchid'],
            ] + self::personal_key($context) + [
                'mode' => $candidate['mode'],
                'groupid' => $candidate['groupid'],
                'role' => $candidate['role'],
                'members' => array_map(static fn(array $member): array => [
                    'userid' => $member['userid'], 'nickname' => $member['nickname'],
                ], $candidate['members']),
            ];
        }
        if (count($covered) !== count($branches)) {
            return self::decision('error');
        }
        return self::decision('assigned', $branches, array_values($assignments));
    }

    /**
     * Сверяет уникальные ID только с непосредственными ветвями данной области.
     *
     * @param mixed $branches Ветви из ответа.
     * @param list<int> $authored Ветви публикации.
     * @return bool Список точных допустимых ID.
     */
    private static function valid_branches(mixed $branches, array $authored): bool {
        if (!is_array($branches) || !array_is_list($branches)) {
            return false;
        }
        $allowed = array_fill_keys($authored, true);
        $seen = [];
        foreach ($branches as $branch) {
            if (!is_int($branch) || !isset($allowed[$branch]) || isset($seen[$branch])) {
                return false;
            }
            $seen[$branch] = true;
        }
        return true;
    }

    /**
     * Сохраняет только стабильное решение для снимка.
     *
     * @param string $state Состояние области.
     * @param list<int> $branches Принятые ветви в авторском порядке.
     * @param list<array> $assignments Принятые составы в порядке провайдера.
     * @return array{state:string,branches:list<int>,assignments:list<array>} Решение по области.
     */
    private static function decision(string $state, array $branches = [], array $assignments = []): array {
        return ['state' => $state, 'branches' => $branches, 'assignments' => $assignments];
    }

    /**
     * Проверяет текущего получателя, область, режим, ветвь и подтверждённое членство.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $identity Обязательные поля области и получателя.
     * @param mixed $candidate Запись поставщика или снимка.
     * @param list<int> $branches Допущенные ветви области.
     * @param string|null $mode Режим конкретной задачи, если установлен.
     * @param array|null $groups Кеш групп этой операции.
     * @return bool Пригодность состава для текущего маршрута.
     */
    private static function valid_assignment(
        cm_info $cm,
        array $identity,
        mixed $candidate,
        array $branches,
        ?string $mode,
        ?array &$groups,
    ): bool {
        if (!is_array($candidate) || !self::matches($candidate, $identity) || !self::has_fields($candidate, $identity + [
            'id' => null, 'branchid' => null, 'mode' => null, 'groupid' => null, 'role' => null, 'members' => null,
        ]) || !self::plain_text($candidate['id'])
                || ($candidate['role'] !== null && !self::plain_text($candidate['role'], allowempty: true))
                || !in_array($candidate['mode'], self::MODES, true) || ($mode !== null && $mode !== $candidate['mode'])
                || ($candidate['branchid'] !== null && !in_array($candidate['branchid'], $branches, true))) {
            return false;
        }
        $members = self::member_ids($candidate['members']);
        if (!isset($members[$identity['userid']])) {
            return false;
        }
        if ($candidate['mode'] === 'individual') {
            return $candidate['groupid'] === null && count($members) === 1;
        }
        if (count($members) < 2 || ($candidate['mode'] === 'pair' && count($members) !== 2)
                || !self::positive_int($candidate['groupid'])) {
            return false;
        }
        $groups ??= groups_get_activity_allowed_groups($cm, $identity['userid']) ?: [];
        if (!isset($groups[$candidate['groupid']])) {
            return false;
        }
        $group = groups_get_group($candidate['groupid'], 'id,courseid,participation');
        return $group !== false && (int) $group->courseid === $identity['courseid'] && (bool) $group->participation
            && self::active_members($cm->context, $candidate['groupid'], array_keys($members));
    }

    /**
     * Собирает множество участников из точных DTO, отклоняя весь испорченный список.
     *
     * @param mixed $members Кандидаты состава.
     * @return array<int,true> Уникальные Moodle ID либо пустой список при ошибке.
     */
    private static function member_ids(mixed $members): array {
        if (!is_array($members) || !array_is_list($members)) {
            return [];
        }
        $ids = [];
        foreach ($members as $member) {
            if (!is_array($member) || !self::has_fields($member, ['userid' => null, 'nickname' => null])
                    || !self::positive_int($member['userid']) || !self::plain_text($member['nickname'])
                    || isset($ids[$member['userid']])) {
                return [];
            }
            $ids[$member['userid']] = true;
        }
        return $ids;
    }

    /**
     * Видимость состава не заменяет личное членство и активное участие в курсе.
     *
     * @param context_module $context Контекст элемента этого курса.
     * @param int $groupid Доступная участвующая группа курса.
     * @param list<int> $members Уникальные ID из состава.
     * @return bool Каждый участник действительно состоит в группе и активен в курсе.
     */
    private static function active_members(context_module $context, int $groupid, array $members): bool {
        foreach ($members as $userid) {
            $user = core_user::get_user($userid, 'id,deleted,suspended');
            if (!$user || $user->deleted || $user->suspended || !groups_is_member($groupid, $userid)
                    || !is_enrolled($context, $userid, '', true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Сверяет задачи снимка с их текущим расположением и нормализованными составами.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $context Проверенный контекст провайдера.
     * @param list<array> $placements Текущая публикация.
     * @param list<array> $routes Допущенные снимком маршруты.
     * @return array<int,array> Допустимые маршруты по устойчивому ID задачи.
     */
    private static function current_routes(cm_info $cm, array $context, array $placements, array $routes): array {
        $byplacement = array_column($placements, null, 'placementid');
        $bynode = array_column($placements, null, 'nodeid');
        $current = [];
        $seen = [];
        $groups = null;
        foreach ($routes as $route) {
            $nodeid = is_array($route) ? ($route['nodeid'] ?? null) : null;
            if (!self::positive_int($nodeid) || !isset($bynode[$nodeid])) {
                continue;
            }
            if (isset($seen[$nodeid])) {
                unset($current[$nodeid]);
                continue;
            }
            $seen[$nodeid] = true;
            $topology = self::route_topology($bynode[$nodeid], $byplacement);
            if ($topology !== null && self::matches($route, $topology)
                    && self::has_fields($route, $topology + ['assignments' => null])
                    && self::valid_route_assignments($cm, $context, $topology, $route['assignments'], $groups)) {
                $current[$nodeid] = $route;
            }
        }
        return $current;
    }

    /**
     * Определяет точную область, ветвь и путь задачи по текущим размещениям.
     *
     * @param array $task Размещение задачи.
     * @param array<int,array> $placements Текущие размещения, индексированные по ID.
     * @return array|null Топология для точной сверки маршрута.
     */
    private static function route_topology(array $task, array $placements): ?array {
        $mode = $task['speakingmode'] ?? 'individual';
        if ($task['nodetype'] !== 'task' || $task['speaking'] !== true || !in_array($mode, self::MODES, true)) {
            return null;
        }
        $scope = null;
        $branch = null;
        $path = [];
        $seen = [];
        $child = $task;
        while ($child['parentplacementid'] !== null) {
            $id = $child['parentplacementid'];
            $parent = $placements[$id] ?? null;
            if ($parent === null || isset($seen[$id]) || $parent['pageid'] !== $task['pageid']
                    || $parent['nodetype'] === 'answerKey'
                    || ($child['nodetype'] === 'variant' && $parent['nodetype'] !== 'variants')) {
                return null;
            }
            $seen[$id] = true;
            if ($scope === null && $parent['nodetype'] === 'variants') {
                $scope = $parent['nodeid'];
                $branch = $child['nodetype'] === 'variant' ? $child['nodeid'] : null;
            }
            if (in_array($parent['nodetype'], ['variants', 'variant', 'step'], true)) {
                $path[] = $parent['nodeid'];
            }
            $child = $parent;
        }
        return [
            'nodeid' => $task['nodeid'], 'sourceid' => $task['sourceid'], 'scopeid' => $scope ?? $task['nodeid'],
            'branchid' => $branch, 'ownerpath' => array_reverse($path), 'mode' => $mode,
        ];
    }

    /**
     * Принимает действующие составы точной задачи либо самостоятельную индивидуальную практику.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $context Проверенный контекст провайдера.
     * @param array $route Точный маршрут задачи.
     * @param mixed $assignments Составы маршрута.
     * @param array|null $groups Кеш групп этой операции.
     * @return bool Маршрут имеет полный допустимый набор для чтения.
     */
    private static function valid_route_assignments(
        cm_info $cm,
        array $context,
        array $route,
        mixed $assignments,
        ?array &$groups,
    ): bool {
        if ($assignments === [null]) {
            return $route['mode'] === 'individual';
        }
        if (!is_array($assignments) || $assignments === [] || !array_is_list($assignments)) {
            return false;
        }
        $identity = self::personal_key($context) + ['scopeid' => $route['scopeid'], 'branchid' => $route['branchid']];
        $branches = $route['branchid'] === null ? [] : [$route['branchid']];
        $seen = [];
        foreach ($assignments as $assignment) {
            if (!self::valid_assignment($cm, $identity, $assignment, $branches, $route['mode'], $groups)
                    || isset($seen[':' . $assignment['id']])) {
                return false;
            }
            $seen[':' . $assignment['id']] = true;
        }
        return true;
    }

    /**
     * Строит полный личный ключ каждой строки из текущей топологии и состава.
     *
     * @param array $context Проверенный контекст провайдера.
     * @param array<int,array> $routes Допущенные задачи.
     * @return array<int,array<string,array>> Точные ключи задачи по внутреннему индексу назначения.
     */
    private static function speaking_keys(array $context, array $routes): array {
        $keys = [];
        foreach ($routes as $nodeid => $route) {
            foreach ($route['assignments'] as $assignment) {
                $assignmentid = $assignment['id'] ?? null;
                $keys[$nodeid][self::assignment_index($assignmentid)] = [
                    'courseid' => $context['courseid'],
                    'cmid' => $context['cmid'],
                    'lessonid' => $context['lessonid'],
                    'nodeid' => $nodeid,
                    'sourceid' => $route['sourceid'],
                    'userid' => $context['userid'],
                    'scopeid' => $route['scopeid'],
                    'branchid' => $route['branchid'],
                    'ownerpath' => $route['ownerpath'],
                    'assignmentid' => $assignmentid,
                ];
            }
        }
        return $keys;
    }

    /**
     * Читает факт сдачи и, для страницы, цель чата у одного настроенного владельца.
     *
     * @param array $context Проверенный контекст провайдера.
     * @param list<array> $routes Только нужные допущенные задачи.
     * @param array<int,array<string,array>> $keys Ожидаемые личные ключи.
     * @param string $purpose Режим page либо answers.
     * @return array{0:string,1:array,2:string} Состояние, сопоставленные сведения и каталог владельца чата.
     */
    private static function read_statuses(array $context, array $routes, array $keys, string $purpose): array {
        [$state, $provider, $directory] = self::provider('speakingprovider', speaking_provider::class);
        if (!$provider instanceof speaking_provider) {
            return [$state === 'unbound' ? 'unavailable' : $state, [], ''];
        }
        try {
            $reply = $provider->status($context, $routes, $purpose);
            if (!array_is_list($reply)) {
                return ['error', [], ''];
            }
            return ['ready', self::match_replies($reply, $keys, $purpose === 'page'), $directory];
        } catch (Throwable) {
            return ['error', [], ''];
        }
    }

    /**
     * Читает собственные встречи только для допущенных совместных составов страницы.
     *
     * @param array $context Проверенный контекст провайдера.
     * @param array<int,array> $routes Допущенные задачи этой страницы.
     * @param array<int,array<string,array>> $keys Ожидаемые личные ключи.
     * @return array{0:array,1:string} Однозначные цели и каталог владельца встречи.
     */
    private static function read_meetings(array $context, array $routes, array $keys): array {
        $joint = [];
        foreach ($routes as $nodeid => $route) {
            if ($route['mode'] === 'pair' || $route['mode'] === 'group') {
                $joint[$nodeid] = $route;
            }
        }
        if ($joint === []) {
            return [[], ''];
        }
        [, $provider, $directory] = self::provider('meetingprovider', meeting_provider::class);
        if (!$provider instanceof meeting_provider) {
            return [[], ''];
        }
        try {
            $reply = $provider->targets($context, array_values($joint));
            if (array_is_list($reply)) {
                return [self::match_replies($reply, array_intersect_key($keys, $joint), true), $directory];
            }
        } catch (Throwable) {
            // Сбой владельца встречи не отменяет проверенные факты и чат.
        }
        return [[], ''];
    }

    /**
     * Сопоставляет полный ключ. Повтор точного ответа делает соответствующий факт неоднозначным.
     *
     * @param list<mixed> $replies Ответы владельца.
     * @param array<int,array<string,array>> $keys Ожидаемые ключи задачи и назначения.
     * @param bool $withurl Предусмотрена ли выдача цели в текущем чтении.
     * @return array<int,array<string,array|null>> Однозначные ответы либо null при повторе.
     */
    private static function match_replies(array $replies, array $keys, bool $withurl): array {
        $matched = [];
        foreach ($replies as $reply) {
            if (!is_array($reply) || !self::positive_int($reply['nodeid'] ?? null) || !array_key_exists('assignmentid', $reply)
                    || ($reply['assignmentid'] !== null && !is_string($reply['assignmentid']))) {
                continue;
            }
            $nodeid = $reply['nodeid'];
            $index = self::assignment_index($reply['assignmentid']);
            $expected = $keys[$nodeid][$index] ?? null;
            if ($expected === null || !self::matches($reply, $expected)) {
                continue;
            }
            $matched[$nodeid] ??= [];
            $matched[$nodeid][$index] = array_key_exists($index, $matched[$nodeid]) ? null : [
                'submitted' => is_bool($reply['submitted'] ?? null) ? $reply['submitted'] : null,
                'url' => $withurl ? ($reply['url'] ?? null) : null,
            ];
        }
        return $matched;
    }

    /**
     * Строит личное доказательство и при необходимости строки выдаваемой задачи.
     *
     * @param int $userid Текущий пользователь.
     * @param array $route Допущенный маршрут задачи.
     * @param array<string,array> $keys Точные ожидаемые ключи.
     * @param string $state Состояние чтения факта сдачи.
     * @param array<string,array|null> $statuses Однозначные факты статуса и чата.
     * @param array<string,array|null> $meetings Однозначные цели встреч.
     * @param string $chatdir Собственный каталог компонента чатов.
     * @param string $meetingdir Собственный каталог компонента встреч.
     * @param string $purpose Режим page либо answers.
     * @return array{state:string,rows:list<array>,accepted:list<array>,completed:bool} Личный результат задачи.
     */
    private static function speaking_result(
        int $userid,
        array $route,
        array $keys,
        string $state,
        array $statuses,
        array $meetings,
        string $chatdir,
        string $meetingdir,
        string $purpose,
    ): array {
        $accepted = [];
        $rows = [];
        foreach ($route['assignments'] as $assignment) {
            $index = self::assignment_index($assignment['id'] ?? null);
            $status = $statuses[$index] ?? [];
            $submitted = $status['submitted'] ?? null;
            if ($submitted === true) {
                $accepted[] = $keys[$index];
            }
            if ($purpose === 'page') {
                $rows[] = self::speaking_row(
                    $userid,
                    $assignment,
                    $submitted,
                    self::local_target($status['url'] ?? null, $chatdir),
                    self::local_target($meetings[$index]['url'] ?? null, $meetingdir),
                );
            }
        }
        return [
            'state' => $state, 'rows' => $rows, 'accepted' => $accepted,
            'completed' => $keys !== [] && count($keys) === count($accepted),
        ];
    }

    /**
     * Выводит подпись собственного состава, текущую роль и независимые ссылки чтения.
     *
     * @param int $userid Текущий пользователь.
     * @param array|null $assignment Действующий состав либо самостоятельная практика.
     * @param bool|null $submitted Подтверждённое состояние личной сдачи.
     * @param moodle_url|null $chat Проверенная цель чата.
     * @param moodle_url|null $meeting Проверенная цель встречи.
     * @return array{label:?string,role:?string,submitted:?bool,links:list<array{kind:string,url:moodle_url}>} Строка задачи.
     */
    private static function speaking_row(
        int $userid,
        ?array $assignment,
        ?bool $submitted,
        ?moodle_url $chat,
        ?moodle_url $meeting,
    ): array {
        $names = [];
        foreach ($assignment['members'] ?? [] as $member) {
            if ($member['userid'] !== $userid) {
                $names[] = $member['nickname'];
            }
        }
        $links = [];
        if ($chat !== null) {
            $links[] = ['kind' => 'chat', 'url' => $chat];
        }
        if ($meeting !== null) {
            $links[] = ['kind' => 'meeting', 'url' => $meeting];
        }
        return [
            'label' => $names !== [] ? implode(', ', $names) : null,
            'role' => $assignment['role'] ?? null,
            'submitted' => $submitted,
            'links' => $links,
        ];
    }

    /**
     * Проверяет установленную и доступную привязку Moodle до создания объекта интеграции.
     *
     * @param string $setting Ключ настройки mod_smoothlingua.
     * @param class-string $contract Точный интерфейс владельца.
     * @return array{0:string,1:object|null,2:string} Состояние, поставщик и опубликованный каталог владельца.
     */
    private static function provider(string $setting, string $contract): array {
        $component = get_config('mod_smoothlingua', $setting);
        if ($component === false || $component === '') {
            return ['unbound', null, ''];
        }
        if (!is_string($component) || preg_match('/\A[a-z][a-z0-9]*_[a-z][a-z0-9_]*\z/D', $component) !== 1) {
            return ['unavailable', null, ''];
        }
        [$type, $name] = component::normalize_component($component);
        if (!component::is_valid_plugin_name($type, $name) || $type . '_' . $name !== $component) {
            return ['unavailable', null, ''];
        }
        try {
            $info = plugin_manager::instance()->get_plugin_info($component);
            if ($info === null || !$info->is_installed_and_upgraded() || $info->is_enabled() === false) {
                return ['unavailable', null, ''];
            }
            $class = '\\' . $component . '\\smoothlingua\\' . substr($contract, strrpos($contract, '\\') + 1);
            if (!class_exists($class) || !is_a($class, $contract, true)) {
                return ['unavailable', null, ''];
            }
            $provider = new $class();
            return $provider instanceof $contract ? ['ready', $provider, $info->get_dir()] : ['unavailable', null, ''];
        } catch (Throwable) {
            return ['error', null, ''];
        }
    }

    /**
     * Принимает только каноническую локальную цель чтения в опубликованном поддереве владельца.
     *
     * @param mixed $candidate Адрес из проверяемого ответа.
     * @param string $directory Каталог компонента от Moodle Plugin API.
     * @return moodle_url|null Действие чтения для выдачи.
     */
    private static function local_target(mixed $candidate, string $directory): ?moodle_url {
        if (!$candidate instanceof moodle_url || $directory === '' || $directory === '/') {
            return null;
        }
        try {
            $url = new moodle_url($candidate);
            // Moodle не включает пустые массивы в выведенный адрес.
            if (!in_array($url->get_scheme(), ['http', 'https'], true) || !$url->is_local_url()
                    || array_filter($url->params(), is_array(...)) !== []) {
                return null;
            }
            $parts = parse_url($url->out_as_local_url(false));
            $prefix = rtrim($directory, '/') . '/';
            $path = $parts['path'] ?? '';
            if (!str_starts_with($path, $prefix) || preg_match('#\A(?:/[a-zA-Z0-9_~-][a-zA-Z0-9._~-]*)+/?\z#D', $path) !== 1
                    || preg_match('/\A[A-Za-z0-9._~-]*\z/D', $parts['fragment'] ?? '') !== 1
                    || self::unsafe_action(substr($path, strlen($prefix))) || !self::safe_query($parts['query'] ?? '')) {
                return null;
            }
            return $url;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Разрешает только канонические идентификаторы Moodle и известные команды чтения.
     *
     * @param string $query Каноническая строка параметров Moodle URL.
     * @return bool Все параметры распознаны и однозначны.
     */
    private static function safe_query(string $query): bool {
        if ($query === '') {
            return true;
        }
        $seen = [];
        foreach (explode('&', $query) as $parameter) {
            [$key, $value] = array_pad(explode('=', $parameter, 2), 2, '');
            $key = rawurldecode($key);
            $value = rawurldecode($value);
            $valid = match ($key) {
                'id', 'courseid', 'cmid', 'lessonid', 'nodeid', 'userid', 'groupid', 'groupingid', 'scopeid',
                'branchid', 'meetingid', 'chatid', 'roomid', 'conversationid', 'chapterid' =>
                    (int) $value > 0 && (string) (int) $value === $value,
                'action', 'command', 'do', 'op', 'operation', 'function', 'handler', 'method', 'mode', 'page',
                'route', 'task' => in_array($value, self::READ_ACTIONS, true),
                default => false,
            };
            if (!$valid || isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
        }
        return true;
    }

    /**
     * Отбрасывает обозначения операций изменения и перенаправления в пути или действии.
     *
     * @param string $value Часть маршрута либо обозначение действия.
     * @return bool Обозначение изменения или перенаправления.
     */
    private static function unsafe_action(string $value): bool {
        $parts = preg_replace('/([a-z])([A-Z])/', '$1-$2', $value);
        $pattern = '/(?:^|[^a-z0-9])(?:' . self::UNSAFE_ACTION . ')'
            . '(?:chat|meeting|group|pair|message|room|role|work|assignment)?(?=$|[^a-z0-9])/i';
        return preg_match($pattern, $value) === 1 || preg_match($pattern, $parts) === 1;
    }

    /**
     * Берёт идентичность курса, элемента, урока и текущего получателя.
     *
     * @param array $context Проверенный контекст провайдера.
     * @return array{courseid:int,cmid:int,lessonid:int,userid:int} Родительские поля личных DTO.
     */
    private static function personal_key(array $context): array {
        return array_intersect_key($context, ['courseid' => true, 'cmid' => true, 'lessonid' => true, 'userid' => true]);
    }

    /**
     * Сверяет обязательные поля, включая точные типы и явный null.
     *
     * @param array $candidate Полученный DTO.
     * @param array $expected Обязательные поля и значения.
     * @return bool Все значения совпадают.
     */
    private static function matches(array $candidate, array $expected): bool {
        foreach ($expected as $field => $value) {
            if (!array_key_exists($field, $candidate) || $candidate[$field] !== $value) {
                return false;
            }
        }
        return true;
    }

    /**
     * Проверяет полный набор полей закрытой записи.
     *
     * @param array $candidate Полученный DTO.
     * @param array $fields Действующие имена полей в ключах.
     * @return bool Поля совпадают независимо от порядка ключей.
     */
    private static function has_fields(array $candidate, array $fields): bool {
        return count($candidate) === count($fields) && array_diff_key($fields, $candidate) === [];
    }

    /**
     * Различает назначение и самостоятельную практику при индексировании PHP-массива.
     *
     * @param string|null $assignmentid Непрозрачный ID либо отсутствие назначения.
     * @return string Внутренний индекс строки.
     */
    private static function assignment_index(?string $assignmentid): string {
        return $assignmentid === null ? '' : ':' . $assignmentid;
    }

    /**
     * Проверяет целочисленный идентификатор без приведения типов.
     *
     * @param mixed $value Значение DTO.
     * @return bool Положительный int.
     */
    private static function positive_int(mixed $value): bool {
        return is_int($value) && $value > 0;
    }

    /**
     * Проверяет строку провайдера, сохраняя исходные байты идентификатора и подписи.
     *
     * @param mixed $value Значение DTO.
     * @param bool $allowempty Допускается ли пустая подпись.
     * @return bool Строка UTF-8 без управляющих символов.
     */
    private static function plain_text(mixed $value, bool $allowempty = false): bool {
        return is_string($value) && ($allowempty || $value !== '') && preg_match('/\A[^\p{Cc}]*\z/uD', $value) === 1;
    }
}
