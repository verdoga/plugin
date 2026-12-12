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
use mod_smoothlingua\integration\meeting_provider;
use mod_smoothlingua\integration\speaking_provider;
use mod_smoothlingua\local\assignment\context as assignment_context;
use mod_smoothlingua\local\content\work_tree;
use moodle_url;
use Throwable;

/**
 * Сопоставляет зафиксированное дерево с ответами настроенных компонентов Moodle.
 *
 * @internal Вызывается снимком после допуска к текущему элементу курса.
 */
final class assignments {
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
        $routes = array_column($routes, null, 'nodeid');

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
            return ['ready', self::match_replies($reply, $keys, $purpose === 'page', array_column($routes, 'sourceid', 'nodeid')), $directory];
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
     * @param array<int,string> $sources Исходные ID только для сверки личных ответов старого формата.
     * @return array<int,array<string,array|null>> Однозначные ответы либо null при повторе.
     */
    private static function match_replies(array $replies, array $keys, bool $withurl, array $sources = []): array {
        $matched = [];
        foreach ($replies as $reply) {
            if (!is_array($reply) || !self::positive_int($reply['nodeid'] ?? null) || !array_key_exists('assignmentid', $reply)
                    || ($reply['assignmentid'] !== null && !self::positive_int($reply['assignmentid']))) {
                continue;
            }
            $nodeid = $reply['nodeid'];
            $index = self::assignment_index($reply['assignmentid']);
            $expected = $keys[$nodeid][$index] ?? null;
            if ($reply['assignmentid'] === null) {
                // Личный ответ прежнего поставщика использует имена scopeid и branchid.
                if (!array_key_exists('targetnodeid', $reply) && array_key_exists('scopeid', $reply)
                        && array_key_exists('branchid', $reply) && ($reply['sourceid'] ?? null) === ($sources[$nodeid] ?? null)) {
                    $reply += ['targetnodeid' => $reply['scopeid'], 'branchnodeid' => $reply['branchid']];
                }
                $reply += ['passno' => null];
            }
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
            $index = self::assignment_index($assignment['assignmentid'] ?? null);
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
            'role' => isset($assignment['roleindex']) ? (string) $assignment['roleindex'] : null,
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
