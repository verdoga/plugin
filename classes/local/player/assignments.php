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
use mod_smoothlingua\local\assignment\context as assignment_context;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\assignment\targets;
use mod_smoothlingua\local\content\work_tree;
use mod_smoothlingua\local\meeting\access as meeting_access;
use mod_smoothlingua\local\speaking\provider as speaking_provider;
use moodle_url;
use mod_smoothlingua\local\review\result as review_result;
use Throwable;

/**
 * Проецирует действующие назначения и сведения владельцев речевой практики и встреч.
 *
 * @internal Вызывается снимком после допуска к текущему элементу курса.
 */
final class assignments {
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
        return self::resolve_scopes($cm, $publication, $userid, $preview);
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

        return self::resolve_scopes($cm, $publication, $userid, preview: false);
    }

    /**
     * Проецирует допуск сервиса на дерево после проверки Moodle.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $publication Топология публикации.
     * @param int $userid Субъект просмотра или расчёта.
     * @param bool $preview Разрешить расширенный служебный просмотр.
     * @return array{visible:array<int,true>,scopes:array<int,array>} Допущенная топология и области.
     */
    private static function resolve_scopes(cm_info $cm, array $publication, int $userid, bool $preview): array {
        $classification = work_tree::classify($publication);
        $branches = [];
        $targets = [];
        $excluded = [];
        foreach ($publication['placements'] as $node) {
            $id = $node['placementid'];
            $parent = $node['parentplacementid'];
            $type = $node['nodetype'];
            if (isset($excluded[$parent]) || ($type === 'variant' && !isset($branches[$parent]))) {
                $excluded[$id] = true;
                continue;
            }
            $entry = $classification[$node['nodeid']] ?? null;
            if (($entry['kind'] ?? null) === 'variants') {
                $branches[$id] = [];
                $targets[$id] = $node['nodeid'];
            } else if ($type === 'variant') {
                $branches[$parent][] = $node['nodeid'];
            } else if ($entry !== null && $type === 'task' && $node['speaking'] === true
                    && $entry['variantancestors'] === []) {
                $targets[$id] = $node['nodeid'];
            }
        }

        $decisions = [];
        $failed = false;
        if (!$preview) {
            try {
                foreach (array_chunk(array_values($targets), 200) as $batch) {
                    $decisions += assignment_context::resolve($cm, $publication, $userid, $batch);
                }
            } catch (\core\exception\moodle_exception) {
                $decisions = [];
                $failed = true;
            }
        }
        return self::visible_scopes($publication['placements'], $targets, $branches, $excluded, $decisions, $preview, $failed);
    }

    /**
     * Применяет ограничения предков и закрывает выдачу при неизвестном решении.
     *
     * @param array $placements Топология публикации.
     * @param array $targets Постоянные ID областей по размещениям.
     * @param array $branches Непосредственные ветви по размещениям областей.
     * @param array $excluded Недопустимые размещения вариантов.
     * @param array $decisions Решения владельца назначений по постоянным ID.
     * @param bool $preview Действует ли служебный просмотр.
     * @param bool $failed Произошла ли техническая ошибка чтения.
     * @return array Проекция разрешённых нод и состояний.
     */
    private static function visible_scopes(
        array $placements,
        array $targets,
        array $branches,
        array $excluded,
        array $decisions,
        bool $preview,
        bool $failed,
    ): array {
        $visible = [];
        $scopes = [];
        foreach ($placements as $node) {
            $id = $node['placementid'];
            $parent = $node['parentplacementid'];
            if (isset($excluded[$id]) || ($parent !== null && !isset($visible[$parent]))) {
                continue;
            }
            if ($node['nodetype'] === 'variant' && isset($targets[$parent])
                    && !in_array($node['nodeid'], $scopes[$targets[$parent]]['branches'], true)) {
                continue;
            }
            $visible[$id] = true;
            if (isset($targets[$id])) {
                $target = $targets[$id];
                $decision = $decisions[$target] ?? [];
                $state = $preview ? 'preview' : match ($decision['state'] ?? null) {
                    'individual' => 'free',
                    'assigned' => 'assigned',
                    'waiting' => 'waiting',
                    'denied', 'stale' => 'unavailable',
                    default => $failed ? 'error' : 'unavailable',
                };
                $authored = $branches[$id] ?? [];
                $scopes[$target] = [
                    'state' => $state,
                    'branches' => in_array($state, ['preview', 'free'], true)
                        ? $authored : array_values(array_intersect($authored, $decision['branches'] ?? [])),
                    'assignments' => $state === 'assigned' ? $decision['assignments'] : [],
                    'reason' => $decision['reason'] ?? null,
                ];
            }
        }
        return ['visible' => $visible, 'scopes' => $scopes];
    }

    /**
     * Возвращает доказанные выданные проходы актуальных поколений по сохранённым позициям.
     *
     * @param list<array> $assignments Допущенные строки назначений одного ученика.
     * @param int $userid Ученик.
     * @return array<int,array<int,array>> Допущенные проходы по назначению и номеру.
     */
    public static function progress_passes(array $assignments, int $userid): array {
        global $DB;

        $result = [];
        if ($assignments === []) {
            return $result;
        }
        $DB->mark_tables_for_primary('smoothlingua_grpassign', 'smoothlingua_grprole', 'smoothlingua_grppass');
        foreach (array_chunk(array_column($assignments, null, 'assignmentid'), 100, true) as $batch) {
            $ids = array_keys($batch);
            $positions = [];
            foreach ($DB->get_records_list('smoothlingua_grprole', 'assignmentid', $ids) as $row) {
                $positions[$row->assignmentid][$row->roleindex] = $row;
            }
            [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
            $sql = "SELECT p.id, p.assignmentid, p.passno, p.timecomplete
                      FROM {smoothlingua_grppass} p
                      JOIN {smoothlingua_grpassign} a ON a.id = p.assignmentid
                     WHERE p.assignmentid $in AND p.userid = :author AND a.timeclosed IS NULL
                       AND p.passno >= 1 AND p.passno <= a.currentpass AND p.passno <= a.passcount";
            foreach ($DB->get_records_sql($sql, $params + ['author' => $userid]) as $pass) {
                $id = (int) $pass->assignmentid;
                $passno = (int) $pass->passno;
                $current = $batch[$id];
                $roles = $positions[$id] ?? [];
                $initial = (int) (array_column($roles, 'roleindex', 'userid')[$userid] ?? 0);
                if ($initial < 1 || $initial > count($roles) || $passno > $current['passno']) {
                    continue;
                }
                $index = cycle::role_index($initial, $passno, count($roles));
                if (!isset($roles[$index])) {
                    continue;
                }
                $branch = $roles[$index]->branchnodeid;
                $branch = $branch === null ? null : (int) $branch;
                if ($passno === $current['passno'] && $branch !== $current['branchnodeid']) {
                    continue;
                }
                $result[$id][$passno] = array_replace($current, [
                    'passno' => $passno, 'roleindex' => $index, 'branchnodeid' => $branch,
                    'materialviewed' => $pass->timecomplete !== null,
                ]);
            }
        }
        return $result;
    }

    /**
     * Читает подтверждения и при необходимости готовые действия только для допущенных маршрутов.
     *
     * @param cm_info $cm Действующий элемент курса для текущего пользователя.
     * @param array $publication Зафиксированная публикация от reader.
     * @param int $userid Текущий пользователь Moodle.
     * @param list<array> $routes Допущенные задачи и назначения снимка в действующем порядке.
     * @param string $purpose Режим page со строками или answers только с доказательствами.
     * @param list<array>|null $facts Уже прочитанные факты той же публикации и автора.
     * @return array<int,array{state:string,rows:list<array>,accepted:list<array>,evidence:array,completed:bool,meetingurl?:?moodle_url}>
     *     Результаты по ID задач.
     */
    public static function speaking(
        cm_info $cm,
        array $publication,
        int $userid,
        array $routes,
        string $purpose,
        ?array $facts = null,
    ): array {
        if (!in_array($purpose, ['page', 'answers'], true) || $routes === [] || isguestuser($userid)) {
            return [];
        }
        $binding = self::binding($cm, $cm->context, $publication, $userid);
        if ($binding === null) {
            return [];
        }
        $routes = array_column($routes, null, 'nodeid');

        $keys = self::speaking_keys($binding, $routes);
        [$state, $statuses] = self::read_statuses($binding, array_values($routes), $keys, $purpose, $facts);
        $results = [];
        foreach ($routes as $nodeid => $route) {
            $results[$nodeid] = self::speaking_result(
                $binding['userid'],
                $route,
                $keys[$nodeid],
                $state,
                $statuses[$nodeid] ?? [],
                $purpose,
            );
            if ($purpose === 'page') {
                $results[$nodeid]['meetingurl'] = self::meeting_url($cm, $publication, $userid, $route);
            }
        }
        if ($purpose === 'page') {
            foreach ($results as &$result) {
                foreach ($result['rows'] as &$row) {
                    if ($row['attemptid'] !== null) {
                        $row['review'] = review_result::for_attempt($cm, $userid, $row['attemptid']);
                    }
                }
                unset($row);
            }
            unset($result);
        }
        return $results;
    }

    /**
     * Читает собственные актуальные составы карточки и формирует единственное действие планирования.
     *
     * @param cm_info $cm Допущенный элемент курса.
     * @param array $publication Зафиксированная публикация карточки.
     * @param int $userid Текущий пользователь.
     * @param array $route Серверные ключи говорения или блока вариантов со снимком ролей.
     * @return moodle_url|null Канонический маршрут планировщика.
     */
    public static function meeting_url(cm_info $cm, array $publication, int $userid, array $route): ?moodle_url {
        $binding = self::binding($cm, $cm->context, $publication, $userid);
        if ($binding === null || !in_array($route['mode'], ['pair', 'group'], true) || $route['assignments'] === []) {
            return null;
        }
        $nodeid = $route['nodeid'];
        try {
            $ids = self::read_meeting_assignments($binding, $publication, $route);
        } catch (Throwable) {
            // Ошибка чтения встреч не отменяет чат, личные факты и остальные действия страницы.
            return null;
        }
        if ($ids === []) {
            return null;
        }
        $params = ['courseid' => $binding['courseid'], 'cmid' => $binding['cmid'], 'nodeid' => $nodeid];
        if (count($ids) === 1) {
            $params['assignmentid'] = $ids[0];
        }
        return new moodle_url('/mod/smoothlingua/meeting.php', $params);
    }

    /**
     * Повторно читает учебный допуск и текущие роли с одного основного подключения.
     *
     * @param array $binding Проверенный контекст пользователя.
     * @param array $publication Снимок страницы.
     * @param array $route Разрешённая карточка.
     * @return list<int> Однозначно подтверждённые назначения.
     */
    private static function read_meeting_assignments(array $binding, array $publication, array $route): array {
        global $DB;
        $transaction = $DB->want_read_replica() && !$DB->is_transaction_started() ? $DB->start_delegated_transaction() : null;
        $nodeid = $route['nodeid'];
        $userid = $binding['userid'];
        $ids = [];
        try {
            $plan = meeting_access::plan($binding['courseid'], $binding['cmid'], $nodeid, $userid);
            if ($plan['status'] === 'allowed' && self::meeting_route_matches($plan, $publication, $route)) {
                $resolved = assignment_context::resolve($plan['cm'], $plan['publication'], $userid, [$nodeid])[$nodeid];
                $ids = self::meeting_assignment_ids($plan, $route, $resolved['assignments']);
            }
            $transaction?->allow_commit();
        } catch (Throwable $exception) {
            $transaction?->rollback($exception);
            throw $exception;
        }
        return $ids;
    }

    /**
     * Сравнивает цель и полный путь карточки с текущей авторской топологией.
     *
     * @param array $plan Результат предметного допуска.
     * @param array $publication Снимок страницы.
     * @param array $route Разрешённая карточка.
     * @return bool У карточки тот же путь и область в текущей публикации.
     */
    private static function meeting_route_matches(array $plan, array $publication, array $route): bool {
        $fresh = $plan['publication'];
        if ($fresh['contentid'] !== $publication['contentid'] || $fresh['lessonid'] !== $publication['lessonid']
                || $plan['courseid'] !== $publication['courseid'] || $plan['cmid'] !== $publication['cmid']
                || $plan['nodeid'] !== $route['nodeid']
                || $plan['targetnodeid'] !== $route['scopeid'] || $plan['placement']['sourceid'] !== $route['sourceid']) {
            return false;
        }
        $area = targets::areas($fresh)[$route['nodeid']];
        $placements = array_column($fresh['placements'], null, 'placementid');
        $path = [];
        for ($id = $plan['placement']['parentplacementid']; $id !== null; $id = $parent['parentplacementid']) {
            $parent = $placements[$id];
            if (in_array($parent['nodetype'], ['variants', 'variant', 'step'], true)) {
                $path[] = $parent['nodeid'];
            }
        }
        return $area['branchnodeid'] === $route['branchid'] && array_reverse($path) === $route['ownerpath'];
    }

    /**
     * Оставляет только назначения того же состава, роли, ветви и прохода.
     *
     * @param array $plan Допущенные собственные составы планировщика.
     * @param array $route Снимки ролей, выданных карточкой.
     * @param list<array> $current Актуальные роли.
     * @return list<int> Однозначно подтверждённые назначения.
     */
    private static function meeting_assignment_ids(array $plan, array $route, array $current): array {
        $current = array_column($current, null, 'assignmentid');
        $permitted = array_column($plan['assignments'], null, 'assignmentid');
        $fields = array_fill_keys(['assignmentid', 'targetnodeid', 'groupid', 'mode', 'passno', 'roleindex', 'branchnodeid'], true);
        $ids = [];
        foreach ($route['assignments'] as $role) {
            $id = $role['assignmentid'] ?? null;
            $key = array_intersect_key($role ?? [], $fields);
            if (isset($current[$id], $permitted[$id]) && count($key) === count($fields) && $key['mode'] === $route['mode']
                    && self::matches($current[$id], $key)) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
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
                $assignmentid = $assignment['assignmentid'] ?? null;
                $keys[$nodeid][self::assignment_index($assignmentid)] = [
                    'courseid' => $context['courseid'],
                    'cmid' => $context['cmid'],
                    'lessonid' => $context['lessonid'],
                    'nodeid' => $nodeid,
                    'userid' => $context['userid'],
                    'targetnodeid' => $route['scopeid'],
                    'branchnodeid' => $route['branchid'],
                    'ownerpath' => $route['ownerpath'],
                    'assignmentid' => $assignmentid,
                    'passno' => $assignment['passno'] ?? null,
                ];
            }
        }
        return $keys;
    }

    /**
     * Читает личный факт сдачи и, для страницы, цель штатного чата.
     *
     * @param array $context Проверенный контекст провайдера.
     * @param list<array> $routes Только нужные допущенные задачи.
     * @param array<int,array<string,array>> $keys Ожидаемые личные ключи.
     * @param string $purpose Режим page либо answers.
     * @param list<array>|null $facts Ранее прочитанные доказательства.
     * @return array{0:string,1:array} Состояние чтения и сопоставленные сведения.
     */
    private static function read_statuses(array $context, array $routes, array $keys, string $purpose, ?array $facts): array {
        try {
            $reply = (new speaking_provider())->status($context, $routes, $purpose, $facts);
            return ['ready', self::match_replies($reply, $keys, $purpose === 'page')];
        } catch (Throwable) {
            return ['error', []];
        }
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
                    || ($reply['assignmentid'] !== null && !self::positive_int($reply['assignmentid']))) {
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
                'attemptid' => ($reply['submitted'] ?? null) === true && self::positive_int($reply['attemptid'] ?? null)
                    ? $reply['attemptid'] : null,
                'firstsubmitted' => self::positive_int($reply['firstsubmitted'] ?? null) ? $reply['firstsubmitted'] : null,
                'lastsubmitted' => self::positive_int($reply['lastsubmitted'] ?? null) ? $reply['lastsubmitted'] : null,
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
     * @param string $purpose Режим page либо answers.
     * @return array{state:string,rows:list<array>,accepted:list<array>,evidence:array,completed:bool} Личный результат задачи.
     */
    private static function speaking_result(
        int $userid,
        array $route,
        array $keys,
        string $state,
        array $statuses,
        string $purpose,
    ): array {
        $accepted = [];
        $evidence = [];
        $rows = [];
        foreach ($route['assignments'] as $assignment) {
            $index = self::assignment_index($assignment['assignmentid'] ?? null);
            $status = $statuses[$index] ?? [];
            $submitted = $status['submitted'] ?? null;
            if ($submitted === true) {
                $accepted[] = $keys[$index];
                $evidence[$index] = array_intersect_key($status, array_flip(['attemptid', 'firstsubmitted', 'lastsubmitted']));
            }
            if ($purpose === 'page') {
                $rows[] = self::speaking_row(
                    $userid,
                    $assignment,
                    $submitted,
                    self::chat_target($status['url'] ?? null, $keys[$index]),
                ) + ['attemptid' => $status['attemptid'] ?? null];
            }
        }
        return [
            'state' => $state, 'rows' => $rows, 'accepted' => $accepted, 'evidence' => $evidence,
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
     * @return array{label:?string,role:?string,submitted:?bool,links:list<array{kind:string,url:moodle_url}>} Строка задачи.
     */
    private static function speaking_row(
        int $userid,
        ?array $assignment,
        ?bool $submitted,
        ?moodle_url $chat,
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
        return [
            'label' => $names !== [] ? implode(', ', $names) : null,
            'role' => isset($assignment['roleindex']) ? (string) $assignment['roleindex'] : null,
            'submitted' => $submitted,
            'links' => $links,
        ];
    }

    /**
     * Пропускает только канонический адрес штатного чата ожидаемой строки.
     *
     * @param mixed $candidate Адрес из ответа речевой практики.
     * @param array $key Проверенный личный ключ строки.
     * @return moodle_url|null Проверенный маршрут чата.
     */
    private static function chat_target(mixed $candidate, array $key): ?moodle_url {
        if (!$candidate instanceof moodle_url) {
            return null;
        }
        $params = ['cmid' => $key['cmid'], 'nodeid' => $key['nodeid']];
        if ($key['assignmentid'] !== null) {
            $params['assignmentid'] = $key['assignmentid'];
        }
        $chatid = $candidate->param('chatid');
        if ((is_int($chatid) || is_string($chatid)) && (int) $chatid > 0 && (string) (int) $chatid === (string) $chatid) {
            $params['chatid'] = (int) $chatid;
        }
        $url = new moodle_url('/mod/smoothlingua/speaking.php', $params);
        return $candidate->out(false) === $url->out(false) ? $url : null;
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
     * Различает назначение и самостоятельную практику при индексировании PHP-массива.
     *
     * @param int|null $assignmentid ID назначения либо отсутствие назначения.
     * @return string Внутренний индекс строки.
     */
    private static function assignment_index(?int $assignmentid): string {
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

}
