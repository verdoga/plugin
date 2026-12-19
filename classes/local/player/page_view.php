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

namespace mod_smoothlingua\local\player;

use cm_info;
use coding_exception;
use context_module;
use core\exception\moodle_exception;
use html_writer;
use mod_smoothlingua\output\exercise_fields;
use mod_smoothlingua\output\lesson;
use mod_smoothlingua\output\lesson_statistics;
use moodle_url;
use stored_file;

/**
 * Готовит одну подтверждённую проекцию страницы для GET или Fragment API.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class page_view {
    /** @var string Грамматика локатора и ключей сравнения. */
    private const string KEY_PATTERN = '/\A[0-9a-f]{64}\z/';

    /**
     * Разбирает исходные значения PHP без очистки байтов Page.id.
     *
     * @param array $query Разобранные параметры запроса.
     * @return array{sourceid:?string,locator:?string,choices:array<int,int>} Точные селектор и пары выбора.
     */
    public static function parse_request(array $query): array {
        $sourceid = null;
        $locator = null;
        if (array_key_exists('pageid', $query)) {
            $sourceid = $query['pageid'];
            if (array_key_exists('page', $query) || !is_string($sourceid) || !mb_check_encoding($sourceid, 'UTF-8')) {
                throw new moodle_exception('lessonpageinvalid', 'mod_smoothlingua');
            }
        } else if (array_key_exists('page', $query)) {
            $locator = $query['page'];
            if (!self::is_key($locator)) {
                throw new moodle_exception('lessonpageinvalid', 'mod_smoothlingua');
            }
        }
        $choices = array_key_exists('variant', $query) ? self::parse_choices($query['variant']) : [];
        $route = ['sourceid' => $sourceid, 'locator' => $locator, 'choices' => $choices];
        if (array_key_exists('assignment', $query)) {
            $route['assignments'] = self::parse_choices($query['assignment']);
        }
        return $route;
    }

    /**
     * Разбирает список пар с проверкой диапазона int и уникальности блока.
     *
     * @param mixed $value Исходная строка запроса.
     * @return array<int,int> Пары в числовом порядке блоков.
     */
    private static function parse_choices(mixed $value): array {
        if (!is_string($value)) {
            throw new moodle_exception('lessonpageinvalid', 'mod_smoothlingua');
        }
        $choices = [];
        foreach (explode(',', $value) as $pair) {
            if (preg_match('/\A([1-9][0-9]*)\.([1-9][0-9]*)\z/', $pair, $parts) !== 1) {
                throw new moodle_exception('lessonpageinvalid', 'mod_smoothlingua');
            }
            $block = (int) $parts[1];
            $branch = (int) $parts[2];
            if ((string) $block !== $parts[1] || (string) $branch !== $parts[2] || isset($choices[$block])) {
                throw new moodle_exception('lessonpageinvalid', 'mod_smoothlingua');
            }
            $choices[$block] = $branch;
        }
        ksort($choices, SORT_NUMERIC);
        return $choices;
    }

    /**
     * Опознаёт точное представление ключа.
     *
     * @param mixed $value Значение на входной границе.
     * @return bool Ключ в нижнем регистре ASCII.
     */
    private static function is_key(mixed $value): bool {
        return is_string($value) && preg_match(self::KEY_PATTERN, $value) === 1;
    }

    /**
     * Читает разрешённый снимок и повторяет попытку при смене публикации.
     *
     * @param cm_info $cm Допущенный элемент курса.
     * @param context_module $context Контекст этого элемента.
     * @param int $userid Пользователь сеанса Moodle.
     * @param array{sourceid:?string,locator:?string,choices:array<int,int>} $route Результат разбора запроса.
     * @param array{block:int,branch:int,keepkey:string,navkey:string,viewnonce?:string}|null $pick Цель Fragment API.
     * @param bool $openview Открыть новый интерактивный просмотр для GET.
     * @return array{metadata:array,pages:list<array>,page:?array,managed:?array,failures:list<array>} Принятый ответ.
     */
    public static function prepare(
        cm_info $cm,
        context_module $context,
        int $userid,
        array $route,
        ?array $pick = null,
        bool $openview = false,
    ): array {
        if ($pick !== null) {
            self::require_pick($route, $pick);
        }

        try {
            return self::prepare_attempt($cm, $context, $userid, $route, $pick, $openview);
        } catch (moodle_exception $exception) {
            if (!self::is_failure($exception, 'lessonchanged')) {
                throw $exception;
            }
        }
        return self::prepare_attempt($cm, $context, $userid, $route, $pick, $openview);
    }

    /**
     * Готовит читаемые карточки из одного допущенного снимка текущей публикации.
     *
     * @param cm_info $cm Допущенный элемент курса.
     * @param context_module $context Контекст этого элемента.
     * @param int $userid Пользователь сеанса Moodle.
     * @param string $page Канонический локатор исходной страницы.
     * @param string $viewnonce Ключ принятого просмотра.
     * @param int|null $ownerid Постоянный ID владельца или null для всего урока.
     * @param array<int,int> $free Пары локальных свободных вариантов.
     * @return array{metadata:array,cards:list<array{pagetitle:string,tasktitle:string,instructions:list<string>,fields:list<array>}>}
     */
    public static function prepare_export(
        cm_info $cm,
        context_module $context,
        int $userid,
        string $page,
        string $viewnonce,
        ?int $ownerid,
        array $free,
    ): array {
        $snapshot = snapshot::read($cm, $context, $userid);
        $cards = [];
        foreach ($snapshot->export_cards($page, $viewnonce, $ownerid, $free) as $card) {
            $cards[] = [
                'pagetitle' => lesson::page_title($card['page']),
                'tasktitle' => lesson::task_title($card['owner']),
                'instructions' => $card['instructions'],
                'fields' => $card['fields'],
            ];
        }
        return ['metadata' => $snapshot->lesson(), 'cards' => $cards];
    }

    /**
     * Добавляет свежую разрешённую карточку к уже подтверждённому действию.
     *
     * @param snapshot $snapshot Свежий снимок после применения команды.
     * @param array $request Проверенные координаты команды.
     * @param array $response Уже подтверждённый итог, включая применимый attemptid.
     * @param string $navigationmode Режим уже открытого документа.
     * @return array Итог со свежими слотами или безопасным адресом чтения.
     */
    public static function action_response(snapshot $snapshot, array $request, array $response, string $navigationmode): array {
        global $PAGE;

        if ($response['workversion'] === null) {
            return $response;
        }
        $binding = $snapshot->submission_owner($request['ownerid'], $request['viewnonce']);
        $cmid = $binding['cmid'];
        $viewer = array_intersect_key($binding, array_flip(['cmid', 'courseid', 'contextid', 'userid']));
        $pages = [];
        try {
            $page = $snapshot->action_page($request);
            $pages = $snapshot->visible_pages();
            if ($page !== null) {
                $metadata = $snapshot->lesson();
                $cm = get_fast_modinfo($viewer['courseid'], $viewer['userid'])->get_cm($cmid);
                $footer = footer_navigation::project($cm, $viewer['userid'], $pages, $page['locator']);
                $page = self::keyed_page($page, $pages, $viewer, $metadata, $footer);
                $output = $PAGE->get_renderer('core');
                $statistics = $output->render_from_template(
                    'mod_smoothlingua/lesson_statistics',
                    lesson_statistics::export($snapshot->statistics(), $cmid),
                );
                $preferences = preferences::effective($metadata['lessonid'], $viewer['userid'])
                    + ['editable' => true, 'navigation' => $navigationmode];
                $snapshot->assert_current();
                $basekey = $snapshot->view_navigation_key($request['requestid']);
                $export = lesson::export_action(
                    $output, $cmid, $page, $pages, $request['ownerid'], $basekey, $preferences, $footer,
                );
                if ($export !== null) {
                    $snapshot->save_navigation_key($page['navkey'], $page['selectedchoices'], $request['requestid']);
                    return array_replace($response, $export, ['statistics' => $statistics]);
                }
            }
        } catch (moodle_exception $exception) {
            if (!self::is_failure(
                $exception,
                'viewexpired',
                'lessonchanged',
                'assignmentstale',
                'lessonpagenotfound',
                'lessonvariantunavailable',
                'invalidcontentlink',
                'workchanged',
                'accessdenied',
            )) {
                throw $exception;
            }
        }

        $route = ['locator' => $request['page'], 'sourceid' => null];
        return array_replace($response, [
            'workversion' => null,
            'stepid' => null,
            'actions' => [],
            'outcome' => null,
            'cardhtml' => null,
            'navigation' => null,
            'statistics' => null,
            'refreshurl' => self::view_url($cmid, self::confirmed_locator($pages, $route))->out(false),
        ]);
    }

    /**
     * Перечитывает одного владельца по выбранной свободной ветви того же просмотра.
     *
     * @param cm_info $cm Допущенный элемент курса.
     * @param context_module $context Контекст элемента курса.
     * @param int $userid Пользователь сеанса Moodle.
     * @param array $request Проверенные транспортом координаты чтения.
     * @return string Карточка работы или безопасная ссылка на актуальное чтение.
     */
    public static function prepare_work_variant(cm_info $cm, context_module $context, int $userid, array $request): string {
        global $PAGE;

        $viewer = ['cmid' => (int) $cm->id, 'courseid' => (int) $cm->course, 'contextid' => (int) $context->id, 'userid' => $userid];
        $output = $PAGE->get_renderer('core');
        $safe = self::view_url($viewer['cmid'], null);
        $reason = 'playervariantreadfailed';
        try {
            $snapshot = snapshot::read($cm, $context, $userid);
            $page = $snapshot->work_variant_page($request);
            $metadata = $snapshot->lesson();
            $page = self::keyed_page($page, [], $viewer, $metadata);
            $preferences = preferences::effective($metadata['lessonid'], $userid)
                + ['editable' => true, 'navigation' => 'contents'];
            $snapshot->assert_current();
            $export = lesson::export_action(
                $output, $viewer['cmid'], $page, [], $request['ownerid'], null, $preferences, null,
            );
            if ($export !== null) {
                return $export['cardhtml'];
            }
            $safe = self::view_url($viewer['cmid'], $page['locator'], $page['selectedchoices'], $page['assignmentchoices'] ?? []);
        } catch (moodle_exception $exception) {
            if (!self::is_failure(
                $exception,
                'accessdenied',
                'viewexpired',
                'lessonchanged',
                'assignmentstale',
                'lessonunpublished',
                'lessonpagenotfound',
                'lessonvariantunavailable',
                'invalidcontentlink',
            )) {
                throw $exception;
            }
            $reason = $exception->errorcode;
        }
        return $output->render_from_template('mod_smoothlingua/lesson_managed_fragment', [
            'workresponse' => true,
            'refreshurl' => $safe->out(false),
            'reason' => get_string($reason, 'mod_smoothlingua'),
        ]);
    }

    /**
     * Регистрирует требования редакторов только для подтверждённых редактируемых полей просмотра.
     *
     * @param cm_info $cm Допущённый элемент курса.
     * @param context_module $context Его установленный контекст.
     * @param int $userid Пользователь сессии.
     * @param array $request Проверенные координаты и типизированный список полей.
     * @return string Служебная метка принятого пакета.
     */
    public static function prepare_answer_editors(cm_info $cm, context_module $context, int $userid, array $request): string {
        $snapshot = snapshot::read($cm, $context, $userid);
        $projections = [];
        $plans = [];
        foreach ($request['fields'] as $field) {
            $scope = array_intersect_key($field, array_flip(['ownerid', 'managedchoices', 'freechoices']));
            $key = self::digest($scope);
            $page = $projections[$key] ??= $snapshot->work_variant_page($scope + $request);
            $owner = $page['nodes'][0] ?? null;
            $state = $owner['workstate'] ?? null;
            if ($owner === null || $state === null || ($state['workversion'] ?? null) !== $field['workversion']
                    || ($state['stepid'] ?? null) !== $field['stepid'] || !empty($state['finalized'])) {
                throw new moodle_exception('workchanged', 'mod_smoothlingua');
            }
            $node = self::editable_answer_node($owner, $field['nodeid'], $field['stepid']);
            if ($node === null) {
                throw new moodle_exception('accessdenied', 'mod_smoothlingua');
            }
            $plans[] = [$node, $field['mount'], $field['ownerid'] === $field['nodeid']];
        }
        $snapshot->assert_current();
        $markers = '';
        foreach ($plans as [$node, $mount, $standalone]) {
            $domid = "smoothlingua-node-{$cm->id}-{$node['nodeid']}";
            exercise_fields::export(
                $node + ['editormount' => $mount, 'registereditor' => true],
                $domid,
                $context,
                ['nested' => !$standalone, 'authortitle' => lesson::node_title($node), 'cardtype' => false],
                false,
            );
            $markers .= html_writer::span('', '', ['data-sl-editor-mount' => $mount]);
        }
        return html_writer::div($markers, '', [
            'data-sl-answer-editors' => '',
            'data-sl-cmid' => (string) $cm->id,
            'data-sl-page' => $request['page'],
            'data-sl-content-id' => (string) $request['contentid'],
            'data-sl-view-nonce' => $request['viewnonce'],
        ]);
    }

    /**
     * Находит свободный редактируемый ответ в подтверждённом шаге и выбранной ветви.
     *
     * @param array $node Допущённый владелец или его потомок.
     * @param int $nodeid Идентификатор ожидаемого виджета.
     * @param int|null $stepid Активный шаг работы.
     * @param int|null $within Ближайший шаг на пути.
     * @return array|null Совместимая нода с полем либо отсутствие.
     */
    private static function editable_answer_node(array $node, int $nodeid, ?int $stepid, ?int $within = null): ?array {
        if ($node['nodetype'] === 'answerKey') {
            return null;
        }
        if ($node['nodetype'] === 'step') {
            $within = $node['nodeid'];
        }
        if ($node['nodeid'] === $nodeid) {
            $work = $node['work'] ?? null;
            if ($stepid !== $within || $node['nodetype'] !== 'multifill' || !empty($node['widgeterror'])
                    || ($work !== null && empty($work['editable']))) {
                return null;
            }
            return ($node['checkable'] ?? null) === false ? $node : null;
        }
        foreach ($node['nodes'] as $child) {
            if ($child['nodetype'] === 'task'
                    || ($node['nodetype'] === 'variants' && $child['nodetype'] === 'variant'
                        && $child['nodeid'] !== ($node['selectedbranch'] ?? null))) {
                continue;
            }
            $found = self::editable_answer_node($child, $nodeid, $stepid, $within);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    /**
     * Сверяет запрос фрагмента с его единственной явной целевой парой до чтения.
     *
     * @param array $route Разобранный маршрут.
     * @param array $pick Аргументы Fragment API после типизации.
     */
    private static function require_pick(array $route, array $pick): void {
        $block = $pick['block'] ?? null;
        $branch = $pick['branch'] ?? null;
        if ($route['sourceid'] !== null || !self::is_key($route['locator'])
                || !is_int($block) || $block <= 0 || !is_int($branch) || $branch <= 0
                || ($route['choices'][$block] ?? null) !== $branch
                || !self::is_key($pick['keepkey'] ?? null) || !self::is_key($pick['navkey'] ?? null)) {
            throw new moodle_exception('lessonpageinvalid', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет указатель после полной подготовки ответа или ожидаемой ошибки снимка.
     *
     * @param cm_info $cm Элемент курса.
     * @param context_module $context Контекст этого элемента.
     * @param int $userid Пользователь сеанса.
     * @param array $route Точный маршрут.
     * @param array|null $pick Целевая пара Fragment API.
     * @param bool $openview Открыть интерактивный просмотр.
     * @return array Проверенная проекция.
     */
    private static function prepare_attempt(
        cm_info $cm,
        context_module $context,
        int $userid,
        array $route,
        ?array $pick,
        bool $openview,
    ): array {
        $snapshot = snapshot::read($cm, $context, $userid);
        $failure = null;
        try {
            $viewer = [
                'cmid' => (int) $cm->id,
                'courseid' => (int) $cm->course,
                'contextid' => (int) $context->id,
                'userid' => $userid,
            ];
            $prepared = self::prepare_snapshot($snapshot, $cm, $context, $viewer, $route, $pick, $openview);
        } catch (moodle_exception $exception) {
            if (!self::is_failure(
                $exception,
                'lessonchanged',
                'lessonunpublished',
                'lessonpageinvalid',
                'lessonpagenotfound',
                'lessonvariantunavailable',
                'invalidcontentlink',
                'identitycollision',
            )) {
                throw $exception;
            }
            $failure = $exception;
        }
        $snapshot->assert_current();
        if ($failure !== null) {
            throw $failure;
        }
        if ($snapshot->view_nonce() !== null && isset($prepared['page']['navkey'])) {
            $snapshot->save_navigation_key($prepared['page']['navkey'], $prepared['page']['selectedchoices']);
        }
        $prepared['viewnonce'] = $snapshot->view_nonce();
        return $prepared;
    }

    /**
     * Подготавливает разрешённый лист, общую навигацию и конечный исход запроса.
     *
     * @param snapshot $snapshot Один закреплённый источник чтения.
     * @param cm_info $cm Текущий элемент курса.
     * @param context_module $context Модульный контекст диагностики.
     * @param array{cmid:int,courseid:int,contextid:int,userid:int} $viewer Привязка для сравнения проекции.
     * @param array $route Точный маршрут.
     * @param array|null $pick Цель управляемого выбора.
     * @param bool $openview Открыть интерактивный просмотр.
     * @return array Подготовленный полный ответ или конверт фрагмента.
     */
    private static function prepare_snapshot(
        snapshot $snapshot,
        cm_info $cm,
        context_module $context,
        array $viewer,
        array $route,
        ?array $pick,
        bool $openview,
    ): array {
        $metadata = $snapshot->lesson();
        [$page, $reason] = self::read_view_page($snapshot, $route, $pick, $openview);
        $pages = $snapshot->visible_pages();
        if ($pick === null && $reason !== null) {
            $safe = self::view_url($viewer['cmid'], self::confirmed_locator($pages, $route));
            throw new moodle_exception($reason, 'mod_smoothlingua', $safe->out(false));
        }

        $footer = footer_navigation::project($cm, $viewer['userid'], $pages, $page['locator'] ?? null);
        if ($pick === null) {
            if ($page !== null) {
                $page = self::keyed_page($page, $pages, $viewer, $metadata, $footer);
            }
            return self::prepared(
                $metadata, $snapshot->pages(), $page, null, $snapshot->failures(), $footer, $snapshot->statistics(),
            );
        }

        [$page, $managed, $refusal] = self::prepare_managed($viewer, $metadata, $pages, $page, $route, $pick, $reason, $footer);
        $failures = $snapshot->failures();
        if ($refusal) {
            $failures[] = [
                'action' => 'page',
                'category' => 'denied',
                'reason' => 'notavailable',
                'mode' => has_capability('mod/smoothlingua:viewallvariants', $context) ? 'staff' : 'learner',
            ];
        }
        $selected = $managed['outcome'] === 'selected';
        return self::prepared(
            $metadata,
            $selected ? $snapshot->pages() : ($page === null ? [] : $pages),
            $page,
            $managed,
            $failures,
            $page === null ? null : $footer,
            $selected ? $snapshot->statistics() : null,
        );
    }

    /**
     * Продолжает предъявленный просмотр либо выпускает новый после выбора листа.
     *
     * @param snapshot $snapshot Закреплённая попытка чтения.
     * @param array $route Проверенный маршрут.
     * @param array|null $pick Цель управляемого фрагмента.
     * @param bool $openview Открыть новый интерактивный просмотр.
     * @return array{?array,?string} Лист и ключ безопасной причины отказа.
     */
    private static function read_view_page(snapshot $snapshot, array $route, ?array $pick, bool $openview): array {
        $nonce = $pick['viewnonce'] ?? '';
        try {
            $choices = $route['assignments'] ?? [];
            if ($pick === null) {
                $route['choices'] = $snapshot->select_page_assignments($choices, $route['choices']);
            } else if ($nonce === '') {
                $snapshot->select_assignments($choices);
            } else if (isset($choices[$pick['block']])) {
                $allowed = $snapshot->switch_assignment_view(
                    $nonce, $route['locator'], $pick['block'], $pick['branch'], $choices,
                );
                if (!$allowed) {
                    unset($route['choices'][$pick['block']]);
                    [$page] = self::read_page($snapshot, $route, null);
                    return [$page, 'assignmentstale'];
                }
            } else {
                $snapshot->select_assignments($choices);
                $snapshot->use_view($nonce, $route['locator']);
            }
            [$page, $reason] = self::read_page($snapshot, $route, $pick);
        } catch (moodle_exception $exception) {
            if ($nonce === '' || !self::is_failure($exception, 'viewexpired', 'lessonchanged', 'assignmentstale')) {
                throw $exception;
            }
            return [null, $exception->errorcode];
        }
        if ($openview && $page !== null && $snapshot->open_view($page['locator']) !== null) {
            return self::read_page($snapshot, $route, $pick);
        }
        return [$page, $reason];
    }

    /**
     * Вычисляет ключи принятого листа перед проекцией HTML.
     *
     * @param array $page Подтверждённый лист.
     * @param list<array> $pages Допущенное оглавление.
     * @param array $viewer Привязка зрителя.
     * @param array $metadata Метаданные урока.
     * @param array|null $footer Допущенные цели нижней навигации.
     * @return array Лист с ключами сравнения.
     */
    private static function keyed_page(array $page, array $pages, array $viewer, array $metadata, ?array $footer = null): array {
        $index = self::index_nodes($page['nodes'], $page['viewkeys']);
        return self::add_keys($page, $index, $pages, self::page_identity($viewer, $metadata, $page), $footer);
    }

    /**
     * Читает страницу и при отказе пары проверяет оставшийся маршрут на том же снимке.
     *
     * @param snapshot $snapshot Закреплённая попытка чтения.
     * @param array $route Проверенный синтаксически маршрут.
     * @param array|null $pick Цель фрагмента.
     * @return array{?array,?string} Лист и ключ безопасной причины отказа.
     */
    private static function read_page(snapshot $snapshot, array $route, ?array $pick): array {
        try {
            return [$snapshot->page($route['sourceid'], $route['locator'], $route['choices']), null];
        } catch (moodle_exception $exception) {
            if ($pick !== null && self::is_failure($exception, 'lessonpagenotfound')) {
                return [null, 'lessonpagenotfound'];
            }
            if (!self::is_failure($exception, 'lessonvariantunavailable')) {
                throw $exception;
            }
        }
        if ($pick === null) {
            return [null, 'lessonvariantunavailable'];
        }

        $remaining = $route['choices'];
        unset($remaining[$pick['block']]);
        try {
            // Подлинный запрос уже исключает выбор потомков цели. Остаток нельзя принимать по данным браузера.
            return [$snapshot->page(null, $route['locator'], $remaining), 'lessonvariantunavailable'];
        } catch (moodle_exception $exception) {
            if (!self::is_failure($exception, 'lessonpagenotfound', 'lessonvariantunavailable')) {
                throw $exception;
            }
            return [null, $exception->errorcode];
        }
    }

    /**
     * Сверяет цель и оставляемый DOM, подготавливает выбранный либо отказной фрагмент.
     *
     * @param array{cmid:int,courseid:int,contextid:int,userid:int} $viewer Привязка для сравнения проекции.
     * @param array $metadata Метаданные опубликованного урока.
     * @param list<array> $pages Допущенные страницы навигации.
     * @param array|null $page Проекция страницы из снимка.
     * @param array $route Проверенный синтаксически маршрут.
     * @param array $pick Цель и ключи сравнения из запроса.
     * @param string|null $reason Причина первичного отказа, если он был.
     * @param array $footer Допущенные цели нижней навигации.
     * @return array{?array,array,bool} Страница, конверт и необходимость итоговой диагностики отказа.
     */
    private static function prepare_managed(
        array $viewer,
        array $metadata,
        array $pages,
        ?array $page,
        array $route,
        array $pick,
        ?string $reason,
        array $footer,
    ): array {
        $block = $pick['block'];
        $locator = self::confirmed_locator($pages, $route);
        $safe = self::view_url($viewer['cmid'], $locator);
        $refresh = self::managed('refresh', $block, $safe, $locator, reason: $reason ?? 'lessonvariantunavailable');
        if ($page === null || $locator !== $page['locator']) {
            return [null, $refresh, true];
        }
        $index = self::index_nodes($page['nodes'], $page['viewkeys']);
        $target = $index[$block] ?? null;
        if ($reason === null && ($page['selectedchoices'][$block] ?? null) !== $pick['branch']) {
            return [null, $refresh, true];
        }
        if (!self::matches_target($target, $index, $route['choices'], $pick['branch'], $reason)) {
            return [null, $refresh, true];
        }

        $identity = self::page_identity($viewer, $metadata, $page);
        if ($reason !== null) {
            $page = self::without_target_panel($page, $target, $index);
            $index = self::index_nodes($page['nodes'], $page['viewkeys']);
        }
        $page = self::add_keys($page, $index, $pages, $identity, $footer);
        $canonical = self::view_url($viewer['cmid'], $locator, $page['selectedchoices'], $page['assignmentchoices'] ?? []);
        if (!hash_equals($page['keepkeys'][$block], $pick['keepkey'])) {
            $safe = $reason === null ? $canonical : $safe;
            $refresh = self::managed('refresh', $block, $safe, $locator, reason: 'playervariantreadfailed');
            return [null, $refresh, $reason !== null];
        }
        if ($reason !== null && in_array($target['node']['assignmentstate'], ['error', 'unavailable'], true)) {
            $reason = 'playervariantreadfailed';
        }
        $outcome = $reason === null ? 'selected' : 'denied';
        $managed = self::managed($outcome, $block, $canonical, $locator, $page, $pick['navkey'], $reason);
        $managed['baseviewnonce'] = $pick['viewnonce'] ?? '';
        return [$page, $managed, $reason !== null];
    }

    /**
     * Подтверждает принадлежность цели выданному дереву и отсутствие вложенных пар запроса.
     *
     * @param array|null $target Запись целевого блока в допущенном дереве.
     * @param array<int,array> $index Индекс допущенных узлов.
     * @param array<int,int> $choices Точные пары запроса.
     * @param int $branch Целевая ветвь.
     * @param string|null $reason Безопасная причина отказа для исходного выбора.
     * @return bool Цель пригодна для локальной замены.
     */
    private static function matches_target(?array $target, array $index, array $choices, int $branch, ?string $reason): bool {
        if ($target === null || ($target['node']['variantmode'] ?? null) !== 'managed') {
            return false;
        }
        foreach (array_keys(array_intersect_key($choices, $index)) as $block) {
            $position = $index[$block]['start'];
            if ($position > $target['start'] && $position < $target['end']) {
                return false;
            }
        }
        if ($reason === null) {
            return $target['node']['selectedbranch'] === $branch;
        }
        // Та же ветвь может оставаться доступной в другом собственном составе.
        return $reason === 'assignmentstale' || !in_array($branch, array_column($target['node']['choices'], 'nodeid'), true);
    }

    /**
     * Сохраняет разрешённый селектор и общих детей цели, удаляя только панели ветвей.
     *
     * @param array $page Снимок страницы, прочитанный с оставшимися парами.
     * @param array $target Запись целевого блока в допущенном дереве.
     * @param array<int,array> $index Индекс исходного допущенного дерева.
     * @return array Страница, ограниченная безопасным остатком.
     */
    private static function without_target_panel(array $page, array $target, array $index): array {
        $node = $target['node'];
        $block = $node['nodeid'];
        $common = [];
        $removed = [];
        foreach ($node['nodes'] as $child) {
            if ($child['nodetype'] !== 'variant') {
                $common[] = $child;
                continue;
            }
            $panel = $index[$child['nodeid']];
            $removed += array_slice($index, $panel['start'], $panel['end'] - $panel['start'], true);
        }

        unset($page['selectedchoices'][$block]);
        if ($node['selectedbranch'] !== null) {
            // Ключ выбранной ветви не подтверждает селектор без выбора.
            unset($page['viewkeys'][$block]);
        }
        $node['selectedbranch'] = null;
        unset($node['materialassignment'], $node['materialmarker']);
        $node['nodes'] = $common;
        $page['selectedchoices'] = array_diff_key($page['selectedchoices'], $removed);
        $page['viewkeys'] = array_diff_key($page['viewkeys'], $removed);
        $page['nodes'] = self::replace_target_node($page['nodes'], $node);
        return $page;
    }

    /**
     * Возвращает дерево с подготовленным безопасным блоком отказа на исходном месте.
     *
     * @param list<array> $nodes Выданный список нод на текущем уровне.
     * @param array $replacement Целевой блок с разрешённым общим содержимым.
     * @return list<array> Допущенный список с безопасной заменой.
     */
    private static function replace_target_node(array $nodes, array $replacement): array {
        foreach ($nodes as $position => $node) {
            if ($node['nodeid'] === $replacement['nodeid']) {
                $nodes[$position] = $replacement;
                return $nodes;
            }
            $nodes[$position]['nodes'] = self::replace_target_node($node['nodes'], $replacement);
        }
        return $nodes;
    }

    /**
     * Формирует конверт управляемого выбора только из подтверждённых полей.
     *
     * @param string $outcome Итог чтения.
     * @param int $block Адрес запрошенной замены.
     * @param moodle_url $url Подтверждённый адрес нового разрешённого чтения.
     * @param string|null $locator Разрешённый локатор листа.
     * @param array|null $page Допущенная проекция для локальной замены.
     * @param string|null $oldnav Ключ текущей навигации из запроса.
     * @param string|null $reason Локализуемая причина отказа.
     * @return array Согласованный конверт Managed.
     */
    private static function managed(
        string $outcome,
        int $block,
        moodle_url $url,
        ?string $locator,
        ?array $page = null,
        ?string $oldnav = null,
        ?string $reason = null,
    ): array {
        return [
            'outcome' => $outcome,
            'page' => $locator,
            'block' => $block,
            'branch' => $outcome === 'selected' ? $page['selectedchoices'][$block] : null,
            'canonicalurl' => $url,
            'selectedchoices' => $page['selectedchoices'] ?? [],
            'keepkeys' => $page['keepkeys'] ?? [],
            'navkey' => $page['navkey'] ?? null,
            'branchkey' => $outcome === 'selected' ? ($page['branchkeys'][$block] ?? null) : null,
            'navchanged' => $page !== null && $page['navkey'] !== $oldnav,
            'reason' => $reason,
        ];
    }

    /**
     * Связывает ключи с разрешённым уроком, точным листом и зрителем.
     *
     * @param array{cmid:int,courseid:int,contextid:int,userid:int} $viewer Привязка для сравнения проекции.
     * @param array $metadata Метаданные из того же снимка.
     * @param array $page Подтверждённый лист.
     * @return array Идентичность общей проекции без навигации и выбора ветвей.
     */
    private static function page_identity(array $viewer, array $metadata, array $page): array {
        return [
            $viewer,
            [
                $metadata['lessonid'], $metadata['contentid'], $metadata['sourceid'],
                $metadata['title'], $metadata['subtitle'], $metadata['instancename'],
            ],
            [$page['sourceid'], $page['locator'], $page['title'], $page['sortindex']],
        ];
    }

    /**
     * Готовит ключи сохранённой проекции, совместимости ветви и навигации.
     *
     * @param array $page Подтверждённый лист.
     * @param array<int,array> $index Индекс допущенного дерева.
     * @param list<array> $pages Допущенное оглавление из того же снимка.
     * @param array $identity Идентичность общей проекции.
     * @param array|null $footer Допущенные цели нижней навигации.
     * @return array Лист с внутренними ключами сравнения для Output.
     */
    private static function add_keys(
        array $page,
        array $index,
        array $pages,
        array $identity,
        ?array $footer,
    ): array {
        $keepkeys = [];
        $branchkeys = [];
        $proofs = array_column($index, 'proof');
        foreach ($index as $block => $target) {
            if (($target['node']['variantmode'] ?? null) !== 'managed') {
                continue;
            }
            $keepkeys[$block] = self::digest([
                'keep', $identity, $target['path'],
                array_slice($proofs, 0, $target['start']), array_slice($proofs, $target['end']),
                self::shared_variant_proof($target['node'], $index, $proofs),
            ]);
            $branch = $page['selectedchoices'][$block] ?? null;
            $scopekey = $page['viewkeys'][$block] ?? null;
            $panel = $branch === null ? null : ($index[$branch] ?? null);
            if ($panel !== null && $panel['node']['nodetype'] === 'variant' && $panel['start'] > $target['start']
                    && $panel['end'] <= $target['end'] && self::is_key($scopekey)) {
                $branchkeys[$block] = self::digest([
                    'branch', $identity, $panel['path'], $scopekey,
                    array_slice($proofs, $panel['start'], $panel['end'] - $panel['start']),
                ]);
            }
        }
        ksort($keepkeys, SORT_NUMERIC);
        ksort($branchkeys, SORT_NUMERIC);
        return $page + [
            'keepkeys' => $keepkeys,
            'branchkeys' => $branchkeys,
            'navkey' => self::navigation_key($pages, $page['locator'], $footer),
        ];
    }

    /**
     * Проверяет общий материал блока, сохраняемый при замене одной панели.
     *
     * @param array $node Блок вариантов.
     * @param array<int,array> $index Индекс допущенных нод.
     * @param list<string> $proofs Ключи проекции по порядку нод.
     * @return array Ключи общего тела и дочерних областей.
     */
    private static function shared_variant_proof(array $node, array $index, array $proofs): array {
        $common = [self::digest($node['data'] ?? [])];
        foreach ($node['nodes'] as $child) {
            if ($child['nodetype'] !== 'variant') {
                $entry = $index[$child['nodeid']];
                $common[] = array_slice($proofs, $entry['start'], $entry['end'] - $entry['start']);
            }
        }
        return $common;
    }

    /**
     * Фиксирует порядок, позиции и доказательства нод до любых эффектов Output.
     *
     * @param list<array> $nodes Ноды DisplayNode из проверенной проекции R.
     * @param array<int,string> $viewkeys Подтверждённые ключи областей.
     * @return array<int,array> Индекс по постоянному Node.id в порядке обхода.
     */
    private static function index_nodes(array $nodes, array $viewkeys): array {
        $index = [];
        self::index_subtree($nodes, $viewkeys, [], $index);
        return $index;
    }

    /**
     * Индексирует непрерывные диапазоны допущенного дерева в порядке показа.
     *
     * @param list<array> $nodes Ряд допущенных соседних нод.
     * @param array<int,string> $viewkeys Подтверждённые ключи областей.
     * @param list<array{int,string,int}> $parentpath Стабильный путь до родителя.
     * @param array<int,array> $index Индекс нод и границ диапазонов.
     */
    private static function index_subtree(array $nodes, array $viewkeys, array $parentpath, array &$index): void {
        foreach ($nodes as $node) {
            $id = $node['nodeid'];
            $path = [...$parentpath, [$id, $node['nodetype'], $node['sortindex']]];
            $projection = $node;
            unset($projection['nodes'], $projection['viewnonce'], $projection['materialmarker']);
            $index[$id] = [
                'node' => $node,
                'path' => $path,
                'start' => count($index),
                'proof' => self::digest([$path, $projection, $viewkeys[$id] ?? null]),
            ];
            self::index_subtree($node['nodes'], $viewkeys, $path, $index);
            $index[$id]['end'] = count($index);
        }
    }

    /**
     * Сравнивает список, текущий лист и нижние цели, которые требуют замены DOM.
     *
     * Принятый выбор ветви обновляет URL текущей ссылки или опции на месте.
     *
     * @param list<array> $pages Допущенные листы в авторском порядке.
     * @param string $locator Канонический локатор текущего листа.
     * @param array|null $footer Допущенные цели нижней навигации.
     * @return string Ключ сравнения навигации.
     */
    private static function navigation_key(array $pages, string $locator, ?array $footer): string {
        return self::digest([
            'navigation',
            array_map(static fn(array $entry): array => [$entry['locator'], lesson::page_title($entry)], $pages),
            $locator,
            $footer,
        ]);
    }

    /**
     * Хеширует канонические скаляры с различением null, false и точных строк.
     *
     * @param array $projection Авторизованные и подготовленные данные сравнения.
     * @return string Непрозрачный SHA-256 в нижнем регистре.
     */
    private static function digest(array $projection): string {
        return hash('sha256', serialize(self::canonical($projection)));
    }

    /**
     * Оставляет в доказательстве только скаляры, разрешённые URI и метаданные File API.
     *
     * @param mixed $value Часть нормализованных данных R.
     * @return array|string|int|float|bool|null Каноническое значение без Moodle-объектов.
     */
    private static function canonical(mixed $value): array|string|int|float|bool|null {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value, is_int(array_key_first($value)) ? SORT_NUMERIC : SORT_STRING);
            }
            return array_map(self::canonical(...), $value);
        }
        if ($value instanceof moodle_url) {
            $url = clone $value;
            $url->remove_params('viewnonce');
            return $url->out(false);
        }
        if ($value instanceof stored_file && !$value->is_external_file()) {
            return [
                (int) $value->get_id(), $value->get_pathnamehash(), $value->get_contenthash(),
                (int) $value->get_filesize(), $value->get_mimetype(),
            ];
        }
        if ($value === null || is_string($value) || is_int($value) || is_bool($value) || is_float($value)) {
            return $value;
        }
        throw new coding_exception('Unexpected value in the verified lesson projection.');
    }

    /**
     * Берёт локатор возврата только из разрешённого оглавления того же снимка.
     *
     * @param list<array> $pages Допущенное оглавление.
     * @param array $route Исходный разобранный маршрут.
     * @return string|null Подтверждённый локатор или путь к корню урока.
     */
    private static function confirmed_locator(array $pages, array $route): ?string {
        if ($route['locator'] === null && $route['sourceid'] === null) {
            return $pages[0]['locator'] ?? null;
        }
        foreach ($pages as $page) {
            if ($page['locator'] === $route['locator'] || $page['sourceid'] === $route['sourceid']) {
                return $page['locator'];
            }
        }
        return null;
    }

    /**
     * Строит GET из подтверждённого листа и фактически выданных ветвей.
     *
     * @param int $cmid ID элемента курса.
     * @param string|null $locator Подтверждённый локатор листа.
     * @param array<int,int> $choices Только подтверждённые пары, если есть.
     * @param array<int,int> $assignments Применимые пары блока и состава текущего листа.
     * @return moodle_url Канонический URL просмотра.
     */
    public static function view_url(int $cmid, ?string $locator, array $choices = [], array $assignments = []): moodle_url {
        $params = ['id' => $cmid];
        if ($locator !== null) {
            $params['page'] = $locator;
        }
        if ($choices !== []) {
            $params['variant'] = self::encode_choices($choices);
        }
        if ($assignments !== []) {
            $params['assignment'] = self::encode_choices($assignments);
        }
        return new moodle_url('/mod/smoothlingua/view.php', $params);
    }

    /**
     * Формирует устойчивое представление пар маршрута для URL и Fragment API.
     *
     * @param array<int,int> $choices Подтверждённые пары.
     * @return string Строка десятичных пар.
     */
    public static function encode_choices(array $choices): string {
        ksort($choices, SORT_NUMERIC);
        $pairs = [];
        foreach ($choices as $target => $value) {
            $pairs[] = "$target.$value";
        }
        return implode(',', $pairs);
    }

    /**
     * Проверяет признак ожидаемого исхода плагина с учётом владельца исключения.
     *
     * @param moodle_exception $exception Исход чтения.
     * @param string ...$codes Ожидаемые ошибки чтения плагина.
     * @return bool Ошибка относится к текущему контракту.
     */
    private static function is_failure(moodle_exception $exception, string ...$codes): bool {
        return $exception->module === 'mod_smoothlingua' && in_array($exception->errorcode, $codes, true);
    }

    /**
     * Формирует внутренний контракт общего ответа страницы или фрагмента.
     *
     * @param array $metadata Метаданные урока.
     * @param list<array> $pages Разрешённая навигация.
     * @param array|null $page Допущенное тело.
     * @param array|null $managed Конверт фрагмента, если запрошен.
     * @param list<array> $failures Безопасные данные событий на принятой границе.
     * @param array|null $footer Допущенные нижние цели.
     * @param array|null $statistics Статистика того же снимка.
     * @return array Подготовленный ответ.
     */
    private static function prepared(
        array $metadata,
        array $pages,
        ?array $page,
        ?array $managed,
        array $failures,
        ?array $footer,
        ?array $statistics,
    ): array {
        return [
            'metadata' => $metadata,
            'pages' => $pages,
            'page' => $page,
            'managed' => $managed,
            'failures' => $failures,
            'footernavigation' => $footer,
            'statistics' => $statistics,
        ];
    }
}
