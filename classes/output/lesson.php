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

namespace mod_smoothlingua\output;

use context_module;
use core\output\action_menu\link_secondary;
use core\output\core_renderer;
use core\output\url_select;
use mod_smoothlingua\local\player\page_view;
use moodle_url;

/**
 * Проекция принятой страницы урока и локального ответа о выборе.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lesson {
    /** @var list<string> Ноды с собственными полями W. */
    private const array WIDGETS = ['question', 'multifill', 'singleChoice', 'multipleChoice', 'matching', 'ordering'];

    /** @var array<int,array{node:array,title:string}> Проекции владельцев для их видимых шагов. */
    private array $stepowners = [];

    /** @var context_module Контекст элемента курса. */
    private readonly context_module $context;

    /**
     * Связывает параметры представления с одним принятым листом.
     *
     * @param core_renderer $output Штатный рендерер Moodle.
     * @param int $cmid Идентификатор элемента курса.
     * @param ?array $page Принятая проекция текущего листа.
     * @param array{hidecompleted:bool,autoexpand:bool,editable:bool} $preferences Настройки показа.
     */
    private function __construct(
        private readonly core_renderer $output,
        private readonly int $cmid,
        private readonly ?array $page,
        private readonly array $preferences,
    ) {
        $this->context = $output->get_page()->context;
        $this->index_step_owners($page['nodes'] ?? []);
    }

    /**
     * Готовит контекст страницы или конверта Fragment API после принятия снимка.
     *
     * @param core_renderer $output Штатный рендерер Moodle.
     * @param int $cmid Идентификатор элемента курса.
     * @param moodle_url $courseurl Штатная ссылка курса.
     * @param array $prepared Принятый Prepared из page_view.
     * @param array{hidecompleted:bool,autoexpand:bool,editable:bool} $preferences Настройки показа.
     * @return array Контекст соответствующего шаблона.
     */
    public static function export(
        core_renderer $output,
        int $cmid,
        moodle_url $courseurl,
        array $prepared,
        array $preferences,
    ): array {
        $export = new self($output, $cmid, $prepared['page'], $preferences);
        if ($prepared['managed'] !== null) {
            return $export->fragment($courseurl, $prepared['pages'], $prepared['managed']);
        }
        return $export->document($courseurl, $prepared['metadata'], $prepared['pages']);
    }

    /**
     * Рендерит карточку действия и обе области навигации из одного разрешённого листа.
     *
     * @param core_renderer $output Штатный рендерер Moodle.
     * @param int $cmid Идентификатор элемента курса.
     * @param array $page Подтверждённый лист.
     * @param list<array> $pages Допущенное оглавление.
     * @param int $ownerid Идентификатор владельца упражнения.
     * @param string|null $basekey Подтверждённая предыдущая версия навигации.
     * @return array|null Готовые слоты принятого результата.
     */
    public static function export_action(
        core_renderer $output,
        int $cmid,
        array $page,
        array $pages,
        int $ownerid,
        ?string $basekey,
    ): ?array {
        $preferences = [
            'hidecompleted' => (bool) get_user_preferences('smoothlingua_hidecompleted', false),
            'autoexpand' => (bool) get_user_preferences('smoothlingua_autoexpand', false),
            'editable' => true,
        ];
        $export = new self($output, $cmid, $page, $preferences);
        $parentlevel = 3;
        $intask = false;
        $inmaterial = false;
        foreach ($page['ownerancestors'] ?? [] as $type) {
            if (!in_array($type, ['variants', 'variant'], true)) {
                $parentlevel = self::heading_level($type, $parentlevel, $intask, $inmaterial);
            }
            $intask = $intask || $type === 'task';
            $inmaterial = self::is_material($type);
        }
        $card = self::find_work_card($export->nodes($page['nodes'], $parentlevel, $intask, $inmaterial), $ownerid);
        if ($card === null) {
            return null;
        }
        $card['expanded'] = true;
        $card['expandedvalue'] = 'true';
        $card['filtered'] = false;
        return [
            'cardhtml' => $output->render_from_template('mod_smoothlingua/lesson_managed_fragment', [
                'workresponse' => true,
                'card' => $card,
                'page' => $page['locator'],
                'viewnonce' => $page['viewnonce'],
                'keepkeysjson' => self::map_json($page['keepkeys']),
                'branchkeysjson' => self::map_json($page['branchkeys']),
                'viewkeysjson' => self::map_json($page['viewkeys']),
            ]),
            'navigation' => $export->work_navigation($pages, $basekey),
        ];
    }

    /**
     * Находит оболочку владельца в спроецированных нодах и панелях.
     *
     * @param list<array> $nodes Выданные контексты одного уровня.
     * @param int $ownerid Идентификатор владельца команды.
     * @return array|null Контекст целевой оболочки.
     */
    private static function find_work_card(array $nodes, int $ownerid): ?array {
        foreach ($nodes as $node) {
            if ($node['workowner'] === $ownerid) {
                return $node;
            }
            $card = self::find_work_card($node['children'], $ownerid);
            if ($card !== null) {
                return $card;
            }
            foreach ($node['variant']['items'] ?? [] as $item) {
                $targets = $item['node'] ? [$item['node']] : ($item['panel']['children'] ?? []);
                $card = self::find_work_card($targets, $ownerid);
                if ($card !== null) {
                    return $card;
                }
            }
        }
        return null;
    }

    /**
     * Готовит одно совместимое обновление обеих областей навигации.
     *
     * @param list<array> $pages Допущенное оглавление.
     * @param string|null $basekey Предыдущая подтверждённая версия навигации.
     * @return array|null Ключи и идентифицированные HTML-слоты.
     */
    private function work_navigation(array $pages, ?string $basekey): ?array {
        $key = $this->page['navkey'];
        if ($basekey === null || $basekey === $key) {
            return null;
        }
        $courseid = $this->output->get_page()->course->id;
        $courseurl = new moodle_url('/course/view.php', ['id' => $courseid]);
        $navigation = $this->navigation($courseurl, $pages, $this->page['locator'], $this->page['selectedchoices']);
        $html = $this->output->render_from_template('mod_smoothlingua/lesson_managed_fragment', [
            'workresponse' => true,
            'worknavigation' => true,
            'navigation' => $navigation,
            'selecthtml' => $this->output->render($this->page_select($navigation, $pages)),
        ]);
        return ['basekey' => $basekey, 'key' => $key, 'html' => $html];
    }

    /**
     * Собирает основной контекст урока.
     *
     * @param moodle_url $courseurl Ссылка курса.
     * @param array $metadata Метаданные принятого урока.
     * @param list<array> $pages Допущенные страницы в авторском порядке.
     * @return array Контекст основного шаблона.
     */
    private function document(moodle_url $courseurl, array $metadata, array $pages): array {
        $locator = $this->page['locator'] ?? null;
        $choices = $this->page['selectedchoices'] ?? [];
        $navigation = $this->navigation($courseurl, $pages, $locator, $choices);
        $nodes = $this->nodes($this->page['nodes'] ?? []);
        $scope = $this->filter_scope($nodes);
        $subtitle = $metadata['subtitle'] ?? '';
        $url = $this->view_url($locator, $choices, $this->selected_anchor($this->page['nodes'] ?? []));
        return [
            'rootid' => "smoothlingua-lesson-{$this->cmid}",
            'cmid' => $this->cmid,
            'contextid' => $this->context->id,
            'locator' => $locator,
            'selectedchoices' => $choices,
            'selectedchoicesjson' => self::map_json($choices),
            'assignmentchoices' => page_view::encode_choices($this->page['assignmentchoices'] ?? []),
            'staleassignment' => $this->page['staleassignment'] ?? false,
            'navkey' => $this->page['navkey'] ?? '',
            'contentid' => $metadata['contentid'],
            'viewnonce' => $this->page['viewnonce'] ?? '',
            'checkurl' => (new moodle_url('/mod/smoothlingua/check.php'))->out(false),
            'sesskey' => isset($this->page['viewnonce']) ? sesskey() : '',
            'headingid' => "smoothlingua-page-title-{$this->cmid}",
            'lessonheadinghtml' => '',
            'subtitlehtml' => self::literal($subtitle),
            'hassubtitle' => $subtitle !== '',
            'haspages' => $pages !== [],
            'pagetitlehtml' => self::literal($this->page === null
                ? get_string('lessoncontent', 'mod_smoothlingua')
                : self::page_title($this->page)),
            'navigation' => $navigation,
            'selecthtml' => $pages === [] ? '' : $this->output->render($this->page_select($navigation, $pages)),
            'canonicalurl' => $url->out(false),
            'viewurl' => $this->view_url()->out(false),
            'courseurl' => $courseurl->out(false),
            'hidecompleted' => $this->preferences['hidecompleted'],
            'autoexpand' => $this->preferences['autoexpand'],
            'canpersistpreferences' => $this->preferences['editable'],
            'hasitems' => $nodes !== [],
            'showfilterempty' => $scope['hasmaterial'] && !$scope['visible'],
            'nodes' => $nodes,
        ];
    }

    /**
     * Собирает только разрешённую замену и изменившиеся области навигации.
     *
     * @param moodle_url $courseurl Ссылка курса.
     * @param list<array> $pages Принятый список страниц.
     * @param array $managed Подтверждённый итог P.
     * @return array Контекст конверта Fragment.
     */
    private function fragment(
        moodle_url $courseurl,
        array $pages,
        array $managed,
    ): array {
        $outcome = $managed['outcome'];
        $selected = $outcome === 'selected';
        $refresh = $outcome === 'refresh';
        $branch = $selected ? $managed['branch'] : null;
        $url = $managed['canonicalurl'] === null ? null : clone $managed['canonicalurl'];
        $target = $refresh ? false : $this->find_target($this->page['nodes'] ?? [], $managed['block'], $selected);
        if ($selected && $url !== null) {
            $url->set_anchor($target['selectedassignmentlink'] ?? $this->tab_id($managed['block'], $branch));
        }
        $navchanged = !$refresh && $managed['navchanged'];
        $navigation = $navchanged
            ? $this->navigation($courseurl, $pages, $managed['page'], $managed['selectedchoices'])
            : false;
        return [
            'outcome' => $outcome,
            'selected' => $selected,
            'denied' => $outcome === 'denied',
            'refresh' => $refresh,
            'page' => $managed['page'] ?? '',
            'block' => $managed['block'],
            'branch' => $branch ?? '',
            'assignmentid' => $target['selectedassignment'] ?? '',
            'assignmentchoices' => page_view::encode_choices($this->page['assignmentchoices'] ?? []),
            'baseviewnonce' => $managed['baseviewnonce'] ?? '',
            'canonicalurl' => $url?->out(false) ?? '',
            'hascanonicalurl' => $url !== null,
            'selectedchoicesjson' => self::map_json($managed['selectedchoices']),
            'keepkeysjson' => self::map_json($managed['keepkeys']),
            'navkey' => $managed['navkey'] ?? '',
            'branchkey' => $selected ? ($managed['branchkey'] ?? '') : '',
            'viewnonce' => $this->page['viewnonce'] ?? '',
            'viewkeysjson' => self::map_json($this->page['viewkeys'] ?? []),
            'reason' => $managed['reason'] === null ? '' : get_string($managed['reason'], 'mod_smoothlingua'),
            'target' => $target,
            'navchanged' => $navchanged,
            'navigation' => $navigation,
            'selecthtml' => $navigation && $pages !== [] ? $this->output->render($this->page_select($navigation, $pages)) : '',
        ];
    }

    /**
     * Строит список и счётчик обоих представлений навигации.
     *
     * @param moodle_url $courseurl Ссылка курса.
     * @param list<array> $pages Допущенный список в авторском порядке.
     * @param ?string $selected Канонический локатор текущего листа.
     * @param array<int,int> $choices Принятый выбор текущего листа.
     * @return array Контекст основного потока и боковой области.
     */
    private function navigation(moodle_url $courseurl, array $pages, ?string $selected, array $choices): array {
        $links = [];
        $total = 0;
        $done = 0;
        foreach ($pages as $page) {
            $current = $selected === $page['locator'];
            $required = $page['required'];
            $completed = $required && $page['completed'];
            $total += (int) $required;
            $done += (int) $completed;
            $links[] = [
                'labelhtml' => self::literal(self::page_title($page)),
                'url' => $this->view_url($page['locator'], $current ? $choices : [])->out(false),
                'current' => $current,
                'required' => $required,
                'completed' => $completed,
            ];
        }
        return [
            'pages' => $links,
            'courseurl' => $courseurl->out(false),
            'hasrequired' => $total > 0,
            'done' => $done,
            'total' => $total,
            'progresslabel' => $total > 0
                ? get_string('lessonpagesprogress', 'mod_smoothlingua', (object) ['done' => $done, 'total' => $total])
                : '',
            'cmid' => $this->cmid,
        ];
    }

    /**
     * Использует те же ссылки для штатного перехода по кнопке Go.
     *
     * @param array $navigation Контекст списка ссылок.
     * @param list<array> $pages Исходные подписи того же списка.
     * @return url_select Штатная форма Moodle.
     */
    private function page_select(array $navigation, array $pages): url_select {
        $options = [];
        $current = '';
        foreach ($navigation['pages'] as $index => $link) {
            $title = self::page_title($pages[$index]);
            if ($link['completed']) {
                $title = get_string('lessonpagecompleted', 'mod_smoothlingua', $title);
            }
            $options[$link['url']] = self::literal($title);
            if ($link['current']) {
                $current = $link['url'];
            }
        }
        $select = new url_select($options, $current, [], "smoothlingua-page-go-{$this->cmid}", get_string('go', 'core'));
        $select->attributes['id'] = "smoothlingua-page-select-{$this->cmid}";
        $select->class = 'urlselect w-auto mw-100';
        $select->set_label(get_string('lessonpages', 'mod_smoothlingua'), ['class' => 'me-2']);
        return $select;
    }

    /**
     * Получает название листа, сохраняя исходный номер пустого названия.
     *
     * @param array{title?:?string,sortindex:int} $page Метаданные одного допущенного листа.
     * @return string Литеральная подпись до экранирования.
     */
    public static function page_title(array $page): string {
        $title = $page['title'] ?? '';
        return $title === '' ? get_string('lessonpage', 'mod_smoothlingua', $page['sortindex'] + 1) : $title;
    }

    /**
     * Получает название урока, общее для страницы и экспорта.
     *
     * @param array{title:string,instancename:string} $metadata Метаданные опубликованного урока.
     * @return string Литеральное название до экранирования.
     */
    public static function lesson_title(array $metadata): string {
        if ($metadata['title'] !== '') {
            return $metadata['title'];
        }
        return $metadata['instancename'] !== '' ? $metadata['instancename'] : get_string('modulename', 'mod_smoothlingua');
    }

    /**
     * Строит новый канонический URL просмотра из допущенных координат.
     *
     * @param ?string $locator Выданный локатор листа.
     * @param array<int,int> $choices Подтверждённый маршрут вариантов.
     * @param ?string $anchor ID выданной вкладки.
     * @return moodle_url Штатная ссылка.
     */
    private function view_url(?string $locator = null, array $choices = [], ?string $anchor = null): moodle_url {
        $params = ['id' => $this->cmid];
        if ($locator !== null) {
            $params['page'] = $locator;
        }
        if ($choices !== []) {
            $params['variant'] = page_view::encode_choices($choices);
        }
        $assignments = $this->page['assignmentchoices'] ?? [];
        if ($locator !== null && $locator === ($this->page['locator'] ?? null) && $assignments !== []) {
            $params['assignment'] = page_view::encode_choices($assignments);
        }
        return new moodle_url('/mod/smoothlingua/view.php', $params, $anchor);
    }

    /**
     * Находит реальный якорь первого подтверждённого выбора в порядке документа.
     *
     * @param list<array> $nodes Выдаваемые ноды.
     * @return ?string ID управляемой вкладки.
     */
    private function selected_anchor(array $nodes): ?string {
        foreach ($nodes as $node) {
            if ($node['nodetype'] === 'variants') {
                if (isset($node['selectedbranch'])) {
                    foreach ($this->assignment_rows($node) as $row) {
                        if ($row['selected']) {
                            return $row['linkid'];
                        }
                    }
                    return $this->tab_id($node['nodeid'], $node['selectedbranch']);
                }
                $common = array_filter($node['nodes'], static fn(array $child): bool => $child['nodetype'] !== 'variant');
                $childanchor = $this->selected_anchor($common);
            } else {
                $childanchor = $this->selected_anchor($node['nodes']);
            }
            if ($childanchor !== null) {
                return $childanchor;
            }
        }
        return null;
    }

    /**
     * Ищет цель Fragment, не оформляя предков или соседние ветви.
     *
     * @param list<array> $nodes Текущий разрешённый участок.
     * @param int $block Постоянный ID управляемого блока.
     * @param bool $selected Разрешена выдача выбранной панели.
     * @param int $parentlevel Уровень структурного родителя.
     * @param bool $intask На пути есть задание.
     * @param bool $inmaterial Родитель представляет пассивную карточку.
     * @return array|false Только контекст цели либо отсутствие цели.
     */
    private function find_target(
        array $nodes,
        int $block,
        bool $selected,
        int $parentlevel = 3,
        bool $intask = false,
        bool $inmaterial = false,
    ): array|false {
        foreach ($nodes as $node) {
            $type = $node['nodetype'];
            $level = self::heading_level($type, $parentlevel, $intask, $inmaterial);
            if ($type === 'variants' && $node['nodeid'] === $block && $node['variantmode'] === 'managed') {
                return $this->variants($node, $level, $parentlevel, $intask, $selected);
            }
            $target = $this->find_target(
                $node['nodes'],
                $block,
                $selected,
                in_array($type, ['variants', 'variant'], true) ? $parentlevel : $level,
                $intask || $type === 'task',
                self::is_material($type),
            );
            if ($target !== false) {
                return $target;
            }
        }
        return false;
    }

    /**
     * Проецирует разрешённых соседей в авторском порядке.
     *
     * @param list<array> $nodes Текущие ноды одного родителя.
     * @param int $parentlevel Уровень структурного родителя.
     * @param bool $intask На пути есть задание.
     * @param bool $inmaterial Родитель представляет пассивную карточку.
     * @return list<array> Контексты рекурсивного partial.
     */
    private function nodes(array $nodes, int $parentlevel = 3, bool $intask = false, bool $inmaterial = false): array {
        $result = [];
        $stepnumber = 0;
        $siblings = array_column($nodes, null, 'nodeid');
        foreach ($nodes as $node) {
            $type = $node['nodetype'];
            if ($type === 'step') {
                $stepnumber++;
            }
            $level = self::heading_level($type, $parentlevel, $intask, $inmaterial);
            $alt = $siblings[$node['altcandidate'] ?? 0] ?? null;
            $export = $this->node($node, $alt === null ? [] : [$alt], $level, $intask, $stepnumber);
            if ($type === 'variants') {
                $export['variant'] = $this->variants($node, $level, $parentlevel, $intask, true);
            } else {
                $export['children'] = $this->nodes(
                    $node['nodes'],
                    $type === 'variant' ? $parentlevel : $level,
                    $intask || $type === 'task',
                    self::is_material($type),
                );
                $export['haschildren'] = $export['children'] !== [];
            }
            $result[] = $export;
        }
        return $result;
    }

    /**
     * Задаёт оболочку и собственный материал ноды.
     *
     * @param array $node Одна разрешённая нода.
     * @param list<array> $siblings Разрешённые соседи того же родителя для M.
     * @param int $level Уровень заголовка.
     * @param bool $intask На пути есть задание.
     * @param int $stepnumber Порядковый номер среди выданных шагов родителя.
     * @return array Контекст оболочки с явными пустыми секциями Mustache.
     */
    private function node(array $node, array $siblings, int $level, bool $intask, int $stepnumber): array {
        $type = $node['nodetype'];
        $widget = in_array($type, self::WIDGETS, true);
        $owner = $type === 'task' || ($widget && !$intask);
        $domid = $this->node_id($node['nodeid']);
        $appearance = $this->appearance($node, $siblings, $domid, $owner, $stepnumber);
        $completed = $owner && $node['completed'];
        $speakingrows = $owner ? self::speaking_rows($node['speakingrows'] ?? []) : [];
        $sourceid = $widget || $owner || in_array($type, ['step', 'answerKey'], true) ? ($node['sourceid'] ?? '') : '';
        $state = $node['workstate'] ?? ($this->stepowners[$node['nodeid']]['node']['workstate'] ?? null);
        $stepstate = $type === 'step' ? ($state['steps'][$node['nodeid']] ?? null) : null;
        $actions = $this->work_actions($node, $state, $owner, $appearance['title']);
        return [
            'isheading' => $type === 'heading' || $type === 'variant',
            'istheory' => self::is_material($type),
            'isexercise' => $owner,
            'isstep' => $type === 'step',
            'isvariants' => $type === 'variants',
            'iswidget' => $widget && !$owner,
            'titlehtml' => self::literal($appearance['title']),
            'hastitle' => $appearance['title'] !== '',
            'headingid' => "$domid-title",
            'h4' => $level === 4,
            'h5' => $level === 5,
            'h6' => $level === 6,
            'domid' => $domid,
            'panelid' => "$domid-panel",
            'hasdisclosure' => $appearance['disclosure'] !== 'none',
            'expanded' => $appearance['disclosure'] !== 'closed',
            'expandedvalue' => $appearance['disclosure'] === 'closed' ? 'false' : 'true',
            'filtered' => false,
            'children' => [],
            'haschildren' => false,
            'entry' => $this->entry($node, $owner, $intask),
            'exerciseowner' => $owner,
            'hasfields' => $widget,
            'body' => $appearance['body'],
            'hasbody' => $appearance['body'] !== false,
            'menuhtml' => $owner ? $this->work_menu($node, $domid, $appearance['title'] !== '') : $appearance['menuhtml'],
            'untitledmeetingmenu' => $owner && $appearance['title'] === '' && isset($node['meetingurl']),
            'fields' => $widget ? exercise_fields::export($node, $domid, $this->context) : false,
            'completed' => $completed,
            'completedvalue' => $completed ? 'true' : 'false',
            'status' => $owner ? self::review_status($node['work']['status'] ?? null) : [],
            'reviewresult' => $owner && isset($node['work']['status']['reviewdetail'])
                ? review_result::export($node['work']['status']['reviewdetail']) : null,
            'resulttext' => match ($type) {
                'task' => self::result_text($node['work']['result'] ?? (!empty($state['finalized']) ? $state['outcome'] : null)),
                'step' => self::result_text($stepstate['outcome'] ?? ($stepstate === null ? null : self::saved_step_result($node))),
                default => '',
            },
            'speakingmessage' => $owner ? self::speaking_message($node['speakingstate'] ?? null) : '',
            'speakingrows' => $speakingrows,
            'assignmentrows' => $owner ? $this->assignment_rows($node, $this->page['selectedchoices'] ?? []) : [],
            'variant' => false,
            'workowner' => $owner ? $node['nodeid'] : false,
            'interactiveowner' => $owner && $state !== null,
            'workversion' => $owner ? ($state['workversion'] ?? '') : '',
            'workassignment' => $node['workassignment'] ?? [],
            'workstep' => $type === 'step' ? $node['nodeid'] : false,
            'activeworkstep' => $type === 'step' && empty($state['finalized']) && ($state['stepid'] ?? null) === $node['nodeid'],
            'nodeidhtml' => self::literal($sourceid),
            'hassourceid' => $sourceid !== '',
            'interactivewidget' => $widget,
            'answerkey' => $type === 'answerKey',
            'actions' => $actions,
            'hasactions' => $actions !== [],
        ];
    }

    /**
     * Объединяет разрешённые действия работы в штатном меню.
     *
     * @param array $node Допущенный владелец карточки.
     * @param string $domid Постоянный DOM ID карточки.
     * @param bool $hasheading У карточки есть авторский заголовок.
     * @return string HTML штатного меню либо пустая строка.
     */
    private function work_menu(array $node, string $domid, bool $hasheading): string {
        $actions = $this->export_actions($node);
        if (isset($node['meetingurl'])) {
            $actions[] = self::meeting_action($node['meetingurl']);
        }
        return card_menu::render($this->output, $actions, $domid, get_string('actions'), $hasheading ? "$domid-title" : '');
    }

    /**
     * Готовит команды экспорта для подтверждённой страницы и владельца.
     *
     * @param array $node Допущенный владелец карточки.
     * @return list<link_secondary> Доступные команды экспорта.
     */
    private function export_actions(array $node): array {
        if (!($this->page['exportlesson'] ?? false)) {
            return [];
        }
        $params = [
            'id' => $this->cmid,
            'page' => $this->page['locator'],
            'viewnonce' => $this->page['viewnonce'],
        ];
        $path = '/mod/smoothlingua/export.php';
        $actions = [];
        if ($node['exportanswers'] ?? false) {
            $taskparams = $params + ['scope' => 'task', 'ownerid' => $node['nodeid']];
            $free = $node['exportfree'] ?? [];
            if ($free !== []) {
                $taskparams['free'] = page_view::encode_choices($free);
            }
            $actions[] = new link_secondary(
                new moodle_url($path, $taskparams),
                null,
                self::literal(get_string('exporttaskanswers', 'mod_smoothlingua')),
            );
        }
        $actions[] = new link_secondary(
            new moodle_url($path, $params + ['scope' => 'lesson']),
            null,
            self::literal(get_string('exportlessonanswers', 'mod_smoothlingua')),
        );
        return $actions;
    }

    /**
     * Готовит пункт перехода к планированию из карточки.
     *
     * @param moodle_url $url Уже проверенный адрес.
     * @return link_secondary Действие штатного меню.
     */
    private static function meeting_action(moodle_url $url): link_secondary {
        return new link_secondary($url, null, self::literal(get_string('meetingplan', 'mod_smoothlingua')));
    }

    /**
     * Собирает точные сохранённые счётчики виджетов одного подтверждённого шага.
     *
     * @param array $step Принятый шаг с его разрешёнными дочерними нодами.
     * @return array{correctunits:int,totalunits:int} Счётчики сохранённых ответов шага.
     */
    private static function saved_step_result(array $step): array {
        $correct = 0;
        $total = 0;
        foreach ($step['nodes'] as $node) {
            if (in_array($node['nodetype'], ['task', 'step', 'answerKey'], true)) {
                continue;
            }
            $work = $node['work'] ?? null;
            if (isset($work['result']) && empty($work['historical'])) {
                $correct += $work['result']['correctunits'];
                $total += $work['result']['totalunits'];
            }
            $children = self::saved_step_result($node);
            $correct += $children['correctunits'];
            $total += $children['totalunits'];
        }
        return ['correctunits' => $correct, 'totalunits' => $total];
    }

    /**
     * Связывает каждый выданный шаг с ближайшим владельцем для действий и названий.
     *
     * @param list<array> $nodes Ноды одного уровня.
     * @param array|null $owner Принятый ближайший владелец.
     */
    private function index_step_owners(array $nodes, ?array $owner = null): void {
        foreach ($nodes as $node) {
            $parent = $owner;
            if ($node['nodetype'] === 'task') {
                $parent = [
                    'node' => $node,
                    'title' => self::task_title($node),
                ];
            } else if ($node['nodetype'] === 'step' && $owner !== null) {
                $this->stepowners[$node['nodeid']] = $owner;
            }
            $this->index_step_owners($node['nodes'], $parent);
        }
    }

    /**
     * Помещает серверные действия в область их владельца либо текущего шага.
     *
     * @param array $node Выданная нода.
     * @param array|null $state Подтверждённое состояние работы.
     * @param bool $owner Нода является владельцем.
     * @param string $title Отображаемое название ноды.
     * @return list<array> Готовые Moodle-кнопки.
     */
    private function work_actions(array $node, ?array $state, bool $owner, string $title): array {
        if ($state === null || (!$owner && ($node['nodetype'] !== 'step' || $state['stepid'] !== $node['nodeid']))) {
            return [];
        }
        $stepped = $node['workstepped'] ?? false;
        $labels = $owner
            ? ['submit' => $stepped ? 'playerdoneexercise' : 'playerdone', 'redo' => $stepped ? 'playerredoexercise' : 'playerredo']
            : ['check' => 'playerdonestep', 'nextstep' => 'playernextstep', 'redostep' => 'playerredostep'];
        if (!$owner) {
            $title = get_string('playerworkstepname', 'mod_smoothlingua', (object) [
                'step' => $title,
                'owner' => $this->stepowners[$node['nodeid']]['title'],
            ]);
        }
        $actions = [];
        foreach ($state['actions'] as $action) {
            if (!isset($labels[$action])) {
                continue;
            }
            $label = get_string($labels[$action], 'mod_smoothlingua');
            $actions[] = [
                'action' => $action,
                'label' => $label,
                'namehtml' => self::literal(get_string(
                    'playerworkactionname', 'mod_smoothlingua', (object) ['action' => $label, 'title' => $title],
                )),
                'collect' => $action === 'check' || ($action === 'submit' && !$stepped),
            ];
        }
        return $actions;
    }

    /**
     * Делегирует пассивную карточку M и задаёт начальное раскрытие.
     *
     * @param array $node Одна допущенная нода.
     * @param list<array> $siblings Её допущенные соседи.
     * @param string $domid Доверенная основа DOM ID.
     * @param bool $owner Признак оболочки самостоятельного упражнения.
     * @param int $stepnumber Номер шага среди доступных детей.
     * @return array Заголовок, раскрытие и собственный пассивный материал.
     */
    private function appearance(array $node, array $siblings, string $domid, bool $owner, int $stepnumber): array {
        $type = $node['nodetype'];
        if (self::is_material($type)) {
            $url = new moodle_url('/mod/smoothlingua/card.php', ['id' => $this->cmid, 'node' => $node['locator']]);
            if (isset($node['viewnonce'])) {
                $url->param('viewnonce', $node['viewnonce']);
            }
            $card = material::project($node, $siblings, $domid, $this->context, $url);
            $disclosure = $card['disclosure'];
            if ($type === 'answerKey' || $type === 'script') {
                $disclosure = 'closed';
            } else if ($type === 'note' || ($disclosure === 'closed' && $this->preferences['autoexpand'])) {
                $disclosure = 'open';
            }
            return [
                'title' => $card['title'],
                'disclosure' => $disclosure,
                'body' => ['parts' => $card['parts']],
                'menuhtml' => $card['menuhtml'],
            ];
        }

        $title = $owner ? self::task_title($node) : self::node_title($node);
        $disclosure = 'none';
        if ($owner || $type === 'step') {
            if ($type === 'step' && $title === '') {
                $title = get_string('playerstep', 'mod_smoothlingua', $stepnumber);
            }
            $active = $this->stepowners[$node['nodeid']]['node']['workstate']['stepid'] ?? null;
            $open = $this->preferences['autoexpand'] || ($type === 'step' && ($stepnumber === 1 || $active === $node['nodeid']));
            $disclosure = $open ? 'open' : 'closed';
        } else if ($type === 'heading' && $title === '') {
            $title = get_string('nodetype_heading', 'mod_smoothlingua');
        }
        $body = in_array($type, ['task', 'step', 'variant'], true) ? $this->structural_body($node, $domid) : false;
        return ['title' => $title, 'disclosure' => $disclosure, 'body' => $body, 'menuhtml' => ''];
    }

    /**
     * Определяет учебную единицу фильтра в текущей области.
     *
     * @param array $node Допущенная нода.
     * @param bool $owner Признак владельца упражнения.
     * @param bool $intask На пути есть задание.
     * @return string Вид учебной единицы или пустое значение внутри владельца.
     */
    private function entry(array $node, bool $owner, bool $intask): string {
        if ($node['nodetype'] === 'variants') {
            return 'variants';
        }
        if ($owner) {
            return 'exercise';
        }
        if ($intask) {
            return '';
        }
        return $node['nodes'] === [] ? 'theory' : 'group';
    }

    /**
     * Определяет уровень из структуры, а не из авторского HTML.
     *
     * @param string $type Тип ноды.
     * @param int $parentlevel Уровень структурного родителя.
     * @param bool $intask На пути есть задание.
     * @param bool $inmaterial Родитель представляет пассивную карточку.
     * @return int Уровень от четырёх до шести.
     */
    private static function heading_level(string $type, int $parentlevel, bool $intask, bool $inmaterial): int {
        if (in_array($type, self::WIDGETS, true) && $intask) {
            return 6;
        }
        if (self::is_material($type)) {
            return $inmaterial ? 6 : 5;
        }
        if ($type === 'step') {
            return min(6, max(5, $parentlevel + 1));
        }
        return min(6, $parentlevel + 1);
    }

    /**
     * Получает название карточки, сохраняя исходный номер пустого названия.
     *
     * @param array $node Допущенный владелец карточки.
     * @return string Литеральная подпись до экранирования.
     */
    public static function task_title(array $node): string {
        $title = self::node_title($node);
        return $title !== '' ? $title : get_string('playertask', 'mod_smoothlingua', $node['sortindex'] + 1);
    }

    /**
     * Извлекает авторское название, включая прежнее тело структурного заголовка.
     *
     * @param array $node Одна допущенная нода.
     * @return string Точный текст названия.
     */
    private static function node_title(array $node): string {
        $body = '';
        foreach ($node['data'] as $part) {
            if ($part['datatype'] !== 'text' || !is_string($part['value'])) {
                continue;
            }
            if ($part['datarole'] === 'title' && $part['value'] !== '') {
                return $part['value'];
            }
            if ($node['nodetype'] === 'heading' && $part['datarole'] === 'body' && $body === '') {
                $body = $part['value'];
            }
        }
        return $body;
    }

    /**
     * Проецирует собственные пассивные данные структурного контейнера.
     *
     * @param array $node Допущенная структурная нода.
     * @param string $domid Доверенная основа DOM ID.
     * @return array|false Контекст материала при наличии частей.
     */
    private function structural_body(array $node, string $domid): array|false {
        $data = array_values(array_filter($node['data'], static fn(array $part): bool => $part['datarole'] !== 'title'));
        if ($data === []) {
            return false;
        }
        return ['parts' => array_column(material::project_data($data, "$domid-body", $this->context), 'part')];
    }

    /**
     * Строит общий для GET и Fragment селектор и допущенные панели.
     *
     * @param array $node Допущенная нода variants.
     * @param int $level Уровень заголовка блока.
     * @param int $parentlevel Уровень заголовка за пределами блока.
     * @param bool $intask На пути есть задание.
     * @param bool $includeselection Разрешено тело выбранной ветви.
     * @return array Контекст внутреннего содержимого селектора.
     */
    private function variants(
        array $node,
        int $level,
        int $parentlevel,
        bool $intask,
        bool $includeselection,
    ): array {
        $block = $node['nodeid'];
        $domid = $this->node_id($block);
        $selected = $includeselection ? $node['selectedbranch'] : null;
        $managed = $node['variantmode'] === 'managed';
        $choices = $this->page['selectedchoices'] ?? [];
        $branches = [];
        $common = [];
        foreach ($node['nodes'] as $child) {
            if ($child['nodetype'] === 'variant') {
                $branches[$child['nodeid']] = $child;
            } else {
                $common[] = $child;
            }
        }
        $tabs = [];
        $panels = [];
        $routes = $managed ? self::outside_choices($choices, $node['nodes']) : [];
        $assignmentrows = $this->assignment_rows($node, $routes);
        $selectedrow = null;
        foreach ($assignmentrows as $row) {
            if ($row['selected']) {
                $selectedrow = $row;
                break;
            }
        }
        foreach ($node['choices'] as $index => $choice) {
            $branch = $choice['nodeid'];
            $active = $branch === $selected;
            if ($assignmentrows === []) {
                $tabs[] = $this->variant_tab($block, $choice, $index, $active, $selected, $managed, $routes);
            }
            $body = $includeselection && (!$managed || $active) ? ($branches[$branch] ?? null) : null;
            $panel = $this->variant_panel($block, $branch, $body, $active, $parentlevel, $intask);
            if ($active && $selectedrow !== null) {
                $panel['tabid'] = $selectedrow['linkid'];
                $panel['assignmentpanel'] = true;
                $panel['materialform'] = $selectedrow['materialform'];
            } else if ($assignmentrows !== []) {
                $panel['tabid'] = '';
            }
            $panels[] = $panel;
        }
        $children = $this->nodes($common, $parentlevel, $intask);
        $commonscope = $this->filter_scope($children);
        $items = $this->variant_items($node['nodes'], $children, $panels);
        $activescope = $this->active_scope($items, $commonscope);
        $title = self::node_title($node);
        $body = $this->structural_body($node, $domid);
        $menu = isset($node['meetingurl']) ? card_menu::render(
            $this->output, [self::meeting_action($node['meetingurl'])], $domid, get_string('actions'), "$domid-title",
        ) : '';
        return [
            'blockid' => $block,
            'domid' => $domid,
            'headingid' => "$domid-title",
            'titlehtml' => self::literal($title === '' ? get_string('playervariants', 'mod_smoothlingua') : $title),
            'hasheading' => $title !== '',
            'hasheader' => $title !== '' || $menu !== '',
            'hiddenheading' => $title === '' && ($tabs !== [] || $menu !== ''),
            'menuhtml' => $menu,
            'h4' => $level === 4,
            'h5' => $level === 5,
            'h6' => $level === 6,
            'managed' => $managed,
            'free' => !$managed,
            'keepkey' => $this->page['keepkeys'][$block] ?? '',
            'branchkey' => $selected === null ? '' : ($this->page['branchkeys'][$block] ?? ''),
            'viewkey' => $selected === null ? '' : ($this->page['viewkeys'][$block] ?? ''),
            'selectedbranch' => $selected ?? '',
            'selectedassignment' => $selectedrow['assignmentid'] ?? '',
            'selectedpass' => $selectedrow['passno'] ?? '',
            'selectedassignmentlink' => $selectedrow['linkid'] ?? null,
            'hasselected' => $selected !== null,
            'haschoices' => $tabs !== [],
            'assignmentmessage' => self::assignment_message($node['assignmentstate']),
            'assignmentrows' => $assignmentrows,
            'assignmentselectionneeded' => $assignmentrows !== [] && $selectedrow === null,
            'body' => $body,
            'children' => $children,
            'tabs' => $tabs,
            'panels' => $panels,
            'items' => $items,
            'visibleitems' => $activescope['visible'] || $body !== false,
            'hasmaterial' => $activescope['hasmaterial'] || $body !== false,
            'hasexercise' => $activescope['hasexercise'],
            'first' => $activescope['first'] ?? ($selected === null && ($tabs !== [] || $managed) ? 'unselected' : null),
        ];
    }

    /**
     * Готовит доступную вкладку и, в управляемом режиме, штатный GET.
     *
     * @param int $block Постоянный ID блока.
     * @param array{nodeid:int,title:?string} $choice Допущенная цель.
     * @param int $index Позиция в разрешённом списке.
     * @param bool $active Вкладка подтверждена сервером.
     * @param ?int $selected Подтверждённая ветвь блока.
     * @param bool $managed Для выбора требуется повторное чтение.
     * @param array<int,int> $routes Выборы вне целевого поддерева.
     * @return array Контекст вкладки.
     */
    private function variant_tab(
        int $block,
        array $choice,
        int $index,
        bool $active,
        ?int $selected,
        bool $managed,
        array $routes,
    ): array {
        $branch = $choice['nodeid'];
        $tabid = $this->tab_id($block, $branch);
        $title = $choice['title'] ?? '';
        if ($title === '') {
            $title = get_string('playervariant', 'mod_smoothlingua', $index + 1);
        }
        $routes[$block] = $branch;
        return [
            'branchid' => $branch,
            'tabid' => $tabid,
            'panelid' => $this->node_id($block) . "-panel-$branch",
            'labelhtml' => self::literal($title),
            'href' => $managed ? $this->view_url($this->page['locator'], $routes, $tabid)->out(false) : '',
            'selected' => $active,
            'selectedvalue' => $active ? 'true' : 'false',
            'tabindex' => $active || ($selected === null && $index === 0) ? '0' : '-1',
        ];
    }

    /**
     * Готовит содержимое только разрешённой панели либо её пустую цель ARIA.
     *
     * @param int $block Постоянный ID блока.
     * @param int $branch Постоянный ID ветви.
     * @param ?array $node Допущенная нода ветви, если её тело выдаётся.
     * @param bool $active Ветка отображается сейчас.
     * @param int $parentlevel Уровень структурного родителя за пределами блока.
     * @param bool $intask На пути есть задание.
     * @return array Контекст панели.
     */
    private function variant_panel(
        int $block,
        int $branch,
        ?array $node,
        bool $active,
        int $parentlevel,
        bool $intask,
    ): array {
        $panelid = $this->node_id($block) . "-panel-$branch";
        $body = $node === null ? false : $this->structural_body($node, $panelid);
        $children = $this->nodes($node['nodes'] ?? [], $parentlevel, $intask);
        $scope = $this->filter_scope($children);
        return [
            'branchid' => $branch,
            'panelid' => $panelid,
            'tabid' => $this->tab_id($block, $branch),
            'selected' => $active,
            'hidden' => !$active,
            'assignmentpanel' => false,
            'materialform' => null,
            'body' => $body,
            'children' => $children,
            'visibleitems' => $body !== false || $scope['visible'],
            'hasmaterial' => $body !== false || $scope['hasmaterial'],
            'hasexercise' => $scope['hasexercise'],
            'first' => $scope['first'],
        ];
    }

    /**
     * Сохраняет порядок общего материала и выданных панелей в одном контейнере.
     *
     * @param list<array> $source Авторский порядок разрешённых детей.
     * @param list<array> $children Спроецированный общий материал.
     * @param list<array> $panels Выданные панели и пустые цели ARIA.
     * @return list<array{node:array|false,panel:array|false}> Учебный материал в порядке чтения.
     */
    private function variant_items(array $source, array $children, array $panels): array {
        $items = [];
        $bybranch = array_column($panels, null, 'branchid');
        $commonindex = 0;
        foreach ($source as $child) {
            if ($child['nodetype'] !== 'variant') {
                $items[] = ['node' => $children[$commonindex++], 'panel' => false];
                continue;
            }
            $branch = $child['nodeid'];
            if (isset($bybranch[$branch])) {
                $items[] = ['node' => false, 'panel' => $bybranch[$branch]];
                unset($bybranch[$branch]);
            }
        }
        foreach ($bybranch as $panel) {
            $items[] = ['node' => false, 'panel' => $panel];
        }
        return $items;
    }

    /**
     * Оставляет только выборы вне поддерева заменяемого блока.
     *
     * @param array<int,int> $choices Подтверждённые пары.
     * @param list<array> $descendants Выданные потомки текущего блока.
     * @return array<int,int> Пары для ссылки выбора.
     */
    private static function outside_choices(array $choices, array $descendants): array {
        foreach ($descendants as $child) {
            unset($choices[$child['nodeid']]);
            $choices = self::outside_choices($choices, $child['nodes']);
        }
        return $choices;
    }

    /**
     * Возвращает первые факты общего материала и активной панели.
     *
     * @param list<array> $items Материал и панели в исходном порядке.
     * @param array $common Факты общего материала.
     * @return array Факты для охватывающей области.
     */
    private function active_scope(array $items, array $common): array {
        $first = null;
        foreach ($items as $item) {
            $first ??= $item['node']['filterfirst'] ?? null;
            $panel = $item['panel'];
            if ($panel === false || !$panel['selected']) {
                continue;
            }
            $first ??= $panel['first'];
            $common['visible'] = $common['visible'] || $panel['visibleitems'];
            $common['hasmaterial'] = $common['hasmaterial'] || $panel['hasmaterial'];
            $common['hasexercise'] = $common['hasexercise'] || $panel['hasexercise'];
        }
        $common['first'] = $first;
        return $common;
    }

    /**
     * Применяет начальный фильтр к независимой области.
     *
     * @param list<array> $nodes Спроецированные ноды этой области.
     * @return array Первые факты и наблюдаемая видимость области.
     */
    private function filter_scope(array &$nodes): array {
        $hasexercise = self::contains_exercise($nodes);
        $next = $hasexercise ? 'tail' : null;
        $visibility = $this->filter_nodes($nodes, $next);
        return $visibility + ['hasexercise' => $hasexercise];
    }

    /**
     * Проверяет факты задач исключительно внутри текущего видимого маршрута.
     *
     * @param list<array> $nodes Спроецированные ноды области.
     * @return bool Есть задача на текущем маршруте.
     */
    private static function contains_exercise(array $nodes): bool {
        foreach ($nodes as $node) {
            if ($node['entry'] === 'exercise' || ($node['variant']['hasexercise'] ?? false)
                    || ($node['entry'] === 'group' && self::contains_exercise($node['children']))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ведёт ближайшую задачу справа налево через обычные группы.
     *
     * @param list<array> $nodes Ноды данной части области.
     * @param ?string $next Факт следующей задачи, хвоста или ожидания выбора.
     * @return array{visible:bool,hasmaterial:bool,first:?string} Учебные единицы и первый факт маршрута.
     */
    private function filter_nodes(array &$nodes, ?string &$next): array {
        $visible = false;
        $hasmaterial = false;
        $first = null;
        for ($index = count($nodes) - 1; $index >= 0; $index--) {
            $node = &$nodes[$index];
            if ($node['entry'] === 'variants') {
                $node['filterfirst'] = $node['variant']['first'];
                $first = $node['filterfirst'] ?? $first;
                $next = $node['filterfirst'] ?? $next;
                $visible = $visible || $node['variant']['visibleitems'];
                $hasmaterial = $hasmaterial || $node['variant']['hasmaterial'];
                continue;
            }
            if ($node['entry'] === 'exercise') {
                $node['filterfirst'] = $first = $next = $node['completed'] ? 'completed' : 'open';
            }
            if ($node['entry'] === 'group') {
                $group = $this->filter_nodes($node['children'], $next);
                $node['filterfirst'] = $group['first'];
                $first = $group['first'] ?? $first;
                $node['filtered'] = $this->preferences['hidecompleted'] && $group['hasmaterial'] && !$group['visible'];
            } else {
                $node['filtered'] = $node['entry'] !== '' && $this->preferences['hidecompleted']
                    && in_array($next, ['completed', 'tail'], true);
            }
            $visible = $visible || !$node['filtered'];
            $hasmaterial = true;
        }
        return ['visible' => $visible, 'hasmaterial' => $hasmaterial, 'first' => $first];
    }

    /**
     * Показывает каждый применимый подтверждённый статус и выданную ссылку.
     *
     * @param ?array $status Нормализованные факты проверок R.
     * @return list<array{label:string,url:string,hasurl:bool,linklabel:string}> Строки проверок.
     */
    private static function review_status(?array $status): array {
        $reviews = [];
        $labels = [
            'peerreview' => [
                'states' => ['pending' => 'playerpeerreviewpending', 'reviewed' => 'playerpeerreviewed'],
                'link' => 'playerviewpeerreview',
            ],
            'teacherreview' => [
                'states' => ['pending' => 'playerteacherreviewpending', 'reviewed' => 'playerteacherreviewed'],
                'link' => 'playerviewteacherreview',
            ],
        ];
        foreach ($labels as $kind => $kindlabels) {
            $state = $status[$kind] ?? null;
            if ($state === null || !isset($kindlabels['states'][$state])) {
                continue;
            }
            $url = $status[$kind . 'url'] ?? null;
            $reviews[] = [
                'label' => get_string($kindlabels['states'][$state], 'mod_smoothlingua'),
                'url' => $url?->out(false) ?? '',
                'hasurl' => $url !== null,
                'linklabel' => $url === null ? '' : get_string($kindlabels['link'], 'mod_smoothlingua'),
            ];
        }
        return $reviews;
    }

    /**
     * Форматирует переданный итог владельца с обычными Moodle числами.
     *
     * @param ?array{correctunits:int,totalunits:int} $result Сохранённые счётчики.
     * @return string Готовая подпись результата или пустое значение.
     */
    public static function result_text(?array $result): string {
        if ($result === null) {
            return '';
        }
        $correct = $result['correctunits'];
        $total = $result['totalunits'];
        if ($correct === 0 && $total === 0) {
            return get_string('playerresultunchecked', 'mod_smoothlingua');
        }
        if ($total <= 0 || $correct < 0 || $correct > $total) {
            return '';
        }
        return get_string('playerresult', 'mod_smoothlingua', (object) [
            'correct' => $correct,
            'total' => $total,
            'percent' => format_float(100 * $correct / $total, 2),
        ]);
    }

    /**
     * Готовит отдельную строку на каждый доступный состав одной цели.
     *
     * @param array $node Нода с проверенными контекстами.
     * @param array<int,int> $routes Варианты за пределами этой цели.
     * @return list<array> Составы, безопасные ссылки и формы.
     */
    private function assignment_rows(array $node, array $routes = []): array {
        $rows = $node['assignmentrows'] ?? [];
        if ($rows === [] || $this->page === null) {
            return [];
        }
        $target = $node['nodeid'];
        $choices = $this->page['assignmentchoices'] ?? [];
        $selected = $node['nodetype'] === 'variants' && ($node['selectedbranch'] ?? null) === null
            ? null : ($choices[$target] ?? (count($rows) === 1 ? $rows[0]['assignmentid'] : null));
        $branches = array_column($node['choices'] ?? [], 'title', 'nodeid');
        $result = [];
        foreach ($rows as $assignment) {
            $id = $assignment['assignmentid'];
            $branch = $assignment['branchnodeid'];
            if ($selected === null && $branch !== null && $branch === ($node['selectedbranch'] ?? null)) {
                $matches = array_filter($rows, static fn(array $row): bool => $row['branchnodeid'] === $branch);
                $selected = count($matches) === 1 ? $id : null;
            }
            $result[] = $this->assignment_row($node, $assignment, $routes, $branches[$branch ?? 0] ?? '', $selected === $id);
        }
        return $result;
    }

    /**
     * Готовит подписи и действия для проверенного назначения.
     *
     * @param array $node Выданная цель.
     * @param array $assignment Действующие роль и проход учащегося.
     * @param array<int,int> $routes Варианты за пределами цели.
     * @param string $branchname Название текущей ветви.
     * @param bool $selected Этот состав отображается.
     * @return array Строка списка назначений.
     */
    private function assignment_row(array $node, array $assignment, array $routes, string $branchname, bool $selected): array {
        $target = $node['nodeid'];
        $id = $assignment['assignmentid'];
        $branch = $assignment['branchnodeid'];
        $linkid = $this->node_id($target) . "-assignment-$id";
        $choices = [$target => $id] + ($this->page['assignmentchoices'] ?? []);
        if ($branch !== null) {
            $routes[$target] = $branch;
        }
        $url = $this->view_url($this->page['locator'], $routes, $linkid);
        $url->param('assignment', page_view::encode_choices($choices));
        $state = match ($assignment['swapstate']) {
            'waiting_completion' => 'assignmentwaitingcompletion',
            'confirmed' => 'assignmentconfirmed',
            'finished' => $assignment['cyclecomplete'] ? 'assignmentfinished' : null,
            default => null,
        };
        return [
            'assignmentid' => $id,
            'passno' => $assignment['passno'],
            'branchid' => $branch,
            'panelid' => $branch === null ? null : $this->node_id($target) . "-panel-$branch",
            'linkid' => $linkid,
            'url' => $url->out(false),
            'selected' => $selected,
            'groupname' => $assignment['groupname'],
            'branchname' => $branchname,
            'members' => implode(', ', array_column($assignment['members'], 'nickname')),
            'role' => get_string('assignmentrole', 'mod_smoothlingua', $assignment['roleindex']),
            'pass' => get_string('assignmentpass', 'mod_smoothlingua', (object) [
                'current' => $assignment['passno'], 'total' => $assignment['passcount'],
            ]),
            'progress' => get_string($assignment['complete'] ? 'assignmentworkcomplete' : 'assignmentworkpending', 'mod_smoothlingua'),
            'state' => $state === null ? '' : get_string($state, 'mod_smoothlingua'),
            'detailsurl' => ($assignment['detailsurl'] ?? null)?->out(false),
            'swapform' => $assignment['swapstate'] === 'available' ? $this->assignment_form($assignment, null) : null,
            'materialform' => ($node['materialassignment'] ?? null) === $id
                ? $this->assignment_form($assignment, $node['materialmarker']) : null,
        ];
    }

    /**
     * Готовит одну POST-форму для последующего повторного допуска на сервере.
     *
     * @param array $assignment Роль и проход.
     * @param string|null $marker Маркер отображённой ветви для подтверждения материалов.
     * @return array|null Поля формы или только чтение.
     */
    private function assignment_form(array $assignment, ?string $marker): ?array {
        $nonce = $this->page['viewnonce'] ?? null;
        if ($nonce === null) {
            return null;
        }
        return [
            'url' => (new moodle_url('/mod/smoothlingua/assignmentaction.php'))->out(false),
            'cmid' => $this->cmid,
            'sesskey' => sesskey(),
            'page' => $this->page['locator'],
            'nodeid' => $assignment['targetnodeid'],
            'assignmentid' => $assignment['assignmentid'],
            'passno' => $assignment['passno'],
            'action' => $marker === null ? 'swap_roles' : 'material_view',
            'confirmversion' => $marker === null ? $assignment['confirmversion'] : null,
            'swaplabel' => $marker === null ? get_string('assignmentswaprolesfor', 'mod_smoothlingua', $assignment['groupname']) : '',
            'viewnonce' => $marker === null ? null : $nonce,
            'marker' => $marker,
        ];
    }

    /**
     * Даёт сообщение только для состояния назначения, подтверждённого R.
     *
     * @param string $state Состояние управляемой области.
     * @return string Локализованное пояснение либо пустое значение.
     */
    private static function assignment_message(string $state): string {
        return match ($state) {
            'waiting' => get_string('playerassignmentwaiting', 'mod_smoothlingua'),
            'unavailable' => get_string('playerassignmentunavailable', 'mod_smoothlingua'),
            'error' => get_string('playerassignmenterror', 'mod_smoothlingua'),
            default => '',
        };
    }

    /**
     * Даёт сообщение о доступности речевой практики.
     *
     * @param ?string $state Нормализованное состояние R.
     * @return string Локализованное пояснение либо пустое значение.
     */
    private static function speaking_message(?string $state): string {
        return match ($state) {
            'waiting' => get_string('playerspeakingwaiting', 'mod_smoothlingua'),
            'unavailable' => get_string('playerspeakingunavailable', 'mod_smoothlingua'),
            'error' => get_string('playerspeakingerror', 'mod_smoothlingua'),
            'preview' => get_string('playerspeakingpreview', 'mod_smoothlingua'),
            default => '',
        };
    }

    /**
     * Готовит собственные строки речевой практики в порядке R.
     *
     * @param list<array> $rows Подтверждённые составы и доступные переходы.
     * @return list<array> Строки шаблона без идентификаторов назначений.
     */
    private static function speaking_rows(array $rows): array {
        $result = [];
        foreach ($rows as $row) {
            $label = $row['label'] ?? '';
            $actionlabel = $label === '' ? get_string('playerspeakingindividual', 'mod_smoothlingua') : $label;
            $submission = match ($row['submitted']) {
                true => get_string('playerspeakingsubmitted', 'mod_smoothlingua'),
                false => get_string('playerspeakingpending', 'mod_smoothlingua'),
                null => get_string('playerspeakingunknown', 'mod_smoothlingua'),
            };
            $result[] = [
                'labelhtml' => self::literal($label),
                'haslabel' => $label !== '',
                'rolehtml' => self::literal($row['role'] ?? ''),
                'hasrole' => ($row['role'] ?? '') !== '',
                'submissionlabel' => $submission,
                'reviewresult' => isset($row['review']) ? review_result::export($row['review']) : null,
                'links' => self::speaking_links($row['links'], $actionlabel),
            ];
        }
        return $result;
    }

    /**
     * Формирует только ссылки, для которых R уже подтвердил адрес.
     *
     * @param list<array{kind:string,url:moodle_url}> $links Действующие цели текущего состава.
     * @param string $label Отличающая состав подпись.
     * @return list<array{labelhtml:string,url:string,newtab:bool}> Контексты обычных ссылок.
     */
    private static function speaking_links(array $links, string $label): array {
        $result = [];
        foreach ($links as $link) {
            if ($link['kind'] === 'chat') {
                $result[] = [
                    'labelhtml' => self::literal(get_string('playerspeakingchat', 'mod_smoothlingua', $label)),
                    'url' => $link['url']->out(false),
                    'newtab' => true,
                ];
            }
        }
        return $result;
    }

    /**
     * Определяет поддерживаемые информационные карточки.
     *
     * @param string $type Тип выданной ноды.
     * @return bool Нода принадлежит материалам M.
     */
    private static function is_material(string $type): bool {
        return in_array($type, [
            'text', 'instruction', 'note', 'alt', 'script', 'hint', 'answerKey', 'example', 'wordList', 'table', 'media',
        ], true);
    }

    /**
     * Возвращает стабильную основу DOM для узла.
     *
     * @param int $node Постоянный ID ноды.
     * @return string ID узла.
     */
    private function node_id(int $node): string {
        return "smoothlingua-node-{$this->cmid}-$node";
    }

    /**
     * Возвращает стабильный ID вкладки и её якоря GET.
     *
     * @param int $block Постоянный ID блока вариантов.
     * @param int $branch Постоянный ID ветви.
     * @return string ID вкладки.
     */
    private function tab_id(int $block, int $branch): string {
        return $this->node_id($block) . "-tab-$branch";
    }

    /**
     * Сериализует только карту подтверждённых сравнений или выбора.
     *
     * @param array<int,int|string> $map Карта браузерного протокола.
     * @return string JSON объект, включая пустую карту.
     */
    private static function map_json(array $map): string {
        ksort($map, SORT_NUMERIC);
        // JS Number не сохраняет все допустимые PHP int.
        return json_encode((object) array_map('strval', $map), JSON_THROW_ON_ERROR);
    }

    /**
     * Сохраняет байты литеральной авторской строки в текстовом HTML слоте.
     *
     * @param string $text Исходный текст.
     * @return string Экранированный текст для triple Mustache.
     */
    private static function literal(string $text): string {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
    }
}
