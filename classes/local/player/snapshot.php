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
 * Допуск к одной опубликованной ревизии для всех способов просмотра.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\player;

use cm_info;
use context_module;
use core\exception\moodle_exception;
use core\exception\require_login_exception;
use mod_smoothlingua\local\content\reader;

/**
 * Привязывает разрешённые ноды, варианты и подтверждения работы к одной выдаче.
 *
 * @internal Для входов плеера, уже выполнивших штатный require_login().
 */
final class snapshot {
    /** @var list<string> Ноды с собственными полями ответа. */
    private const array WIDGETS = ['question', 'multifill', 'singleChoice', 'multipleChoice', 'matching', 'ordering'];

    /** @var list<string> Информационные карточки, допускающие отдельное открытие. */
    private const array CARDS = [
        'text', 'table', 'example', 'instruction', 'wordList', 'alt', 'script', 'note', 'hint', 'answerKey', 'media',
    ];

    /** @var list<string> Управляемые состояния с неизвестной применимостью закрытой части. */
    private const array UNCONFIRMED = ['waiting', 'unavailable', 'error'];

    /** @var array<int,array> Размещения по ID в исходном порядке. */
    private array $placements = [];

    /** @var array<int,int> Размещения по постоянным ID нод. */
    private array $nodeplacements = [];

    /** @var array<string,int> Размещения по проверенному локатору. */
    private array $nodelocators = [];

    /** @var array<int,list<int>> Корневые размещения по ID страницы. */
    private array $roots = [];

    /** @var array<int,list<int>> Непосредственные дочерние размещения по ID родителя. */
    private array $children = [];

    /** @var array<int,int> Ближайшее ограничивающее размещение Answers, включая сам ключ. */
    private array $answerancestors = [];

    /** @var array<int,true> Недопустимые интерактивные поддеревья пассивного Answers. */
    private array $interactiveanswers = [];

    /** @var array<int,int> Ближайшее задание для виджета или самого задания. */
    private array $tasks = [];

    /** @var array<int,int> Ближайший применимый шаг для адреса сохранённого ответа. */
    private array $steps = [];

    /** @var array<int,true> Поддеревья с авторскими обязательными работами. */
    private array $authoredwork = [];

    /** @var array<int,array> Текущие нормализованные факты speaking по постоянному ID задачи. */
    private array $speaking = [];

    /** @var array<int,true> Speaking задачи, уже прочитанные для показа строк. */
    private array $speakingrows = [];

    /** @var null|array{accepted:array,work:array,completed:array,responseattempts:array<int,int>} Работы страницы. */
    private ?array $work = null;

    /** @var array<int,?int> Попытки обычных владельцев, закреплённые прямым чтением. */
    private array $directattempts = [];

    /** @var array<int,?int> Попытки проверенных отдельных ответов по ID виджета. */
    private array $directresponseattempts = [];

    /** @var array<int,bool> Доказательство принятия для точного текущего ключа Answers. */
    private array $answeraccess = [];

    /** @var array<string,array> Уникальные безопасные исходы текущего чтения. */
    private array $failures = [];

    /**
     * Индексирует исходное дерево проверенной публикации и overlay назначения.
     *
     * @param cm_info $cm Авторизованный элемент курса текущего пользователя.
     * @param context_module $context Контекст того же элемента.
     * @param int $userid Текущий пользователь Moodle.
     * @param bool $preview Эффективное право служебного просмотра вариантов.
     * @param bool $roleswitched Действует ли штатное переключение роли.
     * @param string|null $assignmentcomponent Настроенный источник назначений.
     * @param array $publication Зафиксированная публикация reader.
     * @param array<int,true> $visible Размещения допущенных назначений.
     * @param array<int,array> $scopes Нормализованные решения об областях.
     */
    private function __construct(
        private readonly cm_info $cm,
        private readonly context_module $context,
        private readonly int $userid,
        private readonly bool $preview,
        private readonly bool $roleswitched,
        private readonly ?string $assignmentcomponent,
        private readonly array $publication,
        private readonly array $visible,
        private readonly array $scopes,
    ) {
        $this->index_placements();
    }

    /**
     * Фиксирует публикацию и действующий допуск Moodle и назначений.
     *
     * @param cm_info $cm Элемент курса после штатного входа.
     * @param context_module $context Контекст этого же элемента.
     * @param int $userid Пользователь текущей Moodle-сессии.
     * @return self Объект одной попытки подготовки выдачи.
     */
    public static function read(cm_info $cm, context_module $context, int $userid): self {
        self::require_actor($cm, $context, $userid);
        $publication = reader::read_display_publication($cm);
        if ($publication === null) {
            throw new moodle_exception('lessonunpublished', 'mod_smoothlingua');
        }
        $preview = has_capability('mod/smoothlingua:viewallvariants', $context);
        $roleswitched = is_role_switched((int) $cm->course);
        $component = get_config('mod_smoothlingua', 'assignmentsprovider');
        $overlay = assignments::resolve($cm, $context, $publication, $userid);
        return new self(
            $cm,
            $context,
            $userid,
            $preview,
            $roleswitched,
            is_string($component) && $component !== '' ? $component : null,
            $publication,
            $overlay['visible'],
            $overlay['scopes'],
        );
    }

    /**
     * Возвращает общие метаданные зафиксированного урока.
     *
     * @return array{lessonid:int,contentid:int,sourceid:string,title:string,subtitle:?string,instancename:string}
     */
    public function lesson(): array {
        return array_intersect_key($this->publication, array_flip([
            'lessonid', 'contentid', 'sourceid', 'title', 'subtitle', 'instancename',
        ]));
    }

    /**
     * Возвращает разрешённую навигацию в авторском порядке.
     *
     * @return list<array{sourceid:string,locator:string,title:?string,sortindex:int,required:bool,completed:bool}>
     */
    public function pages(): array {
        $this->read_page_work();
        $result = [];
        foreach ($this->publication['pages'] as $page) {
            $entry = $this->page_summary($page);
            if ($entry !== null) {
                $result[] = $entry;
            }
        }
        return $result;
    }

    /**
     * Проецирует выбранный лист и только фактически выбранные управляемые ветви.
     *
     * @param string|null $sourceid Точный исходный ID листа, включая пустую строку.
     * @param string|null $locator Канонический SHA-256 исходного ID.
     * @param array<int,int> $choices Запрошенные пары постоянных ID блока и ветви.
     * @return array|null Допущенный лист либо отсутствие листов при неявном входе.
     */
    public function page(?string $sourceid = null, ?string $locator = null, array $choices = []): ?array {
        $locator = self::selector($sourceid, $locator, true);
        $page = $this->find_page($sourceid, $locator);
        if ($page === null) {
            if ($locator !== null) {
                throw new moodle_exception('lessonpagenotfound', 'mod_smoothlingua');
            }
            if ($choices !== []) {
                throw new moodle_exception('lessonvariantunavailable', 'mod_smoothlingua');
            }
            return null;
        }

        $roots = $this->roots[$page['pageid']] ?? [];
        $initial = $this->page_selection($roots, $choices, false);
        $this->read_speaking($initial['placements'], 'page');
        $this->read_page_work();
        $summary = $this->page_summary($page);
        if ($summary === null) {
            throw new moodle_exception('lessonpagenotfound', 'mod_smoothlingua');
        }
        $selection = $this->page_selection($roots, $choices, true);
        $projection = $this->project($selection, 'page');
        return $summary + [
            'nodes' => $this->project_roots($roots, $projection),
            'selectedchoices' => $selection['selected'],
            'viewkeys' => $selection['viewkeys'],
        ];
    }

    /**
     * Читает одну разрешённую информационную карточку и её соседние кандидаты медиа.
     *
     * @param string|null $sourceid Точный непустой исходный ID ноды.
     * @param string|null $locator Канонический SHA-256 исходного ID.
     * @return array{node:array,siblings:list<array>}|null Допущенная карточка или отказ.
     */
    public function card(?string $sourceid = null, ?string $locator = null): ?array {
        $locator = self::selector($sourceid, $locator, false);
        $id = $this->nodelocators[$locator ?? ''] ?? null;
        if ($id === null || ($sourceid !== null && $this->placements[$id]['sourceid'] !== $sourceid)
                || !in_array($this->placements[$id]['nodetype'], self::CARDS, true) || !$this->can_read_placement($id)) {
            $this->failure('card', 'denied', 'notavailable');
            return null;
        }
        $siblings = $this->card_neighbors($id);
        $selection = ['placements' => array_fill_keys([$id, ...$siblings], true), 'variants' => []];
        $projection = $this->project($selection, 'card');
        return [
            'node' => $this->project_node($id, $projection),
            'siblings' => $this->project_roots($siblings, $projection),
        ];
    }

    /**
     * Находит метаданные вложения допущенной цепочки до обращения к File API.
     *
     * @param int $assetid Канонический ID вложения.
     * @return array{assetid:int,placementid:int,filename:string,sourcefilename:string,datarole:?string,mimetype:string,
     *     filesize:?int,contenthash:?string}|null Метаданные для File API.
     */
    public function asset(int $assetid): ?array {
        $asset = reader::read_display_asset($this->publication, $assetid);
        if ($asset === null || !$this->can_read_placement($asset['placementid'])) {
            $this->failure('file', 'denied', 'notavailable');
            return null;
        }
        return $asset;
    }

    /**
     * Подтверждает допуск Moodle и действующий указатель после последнего нужного чтения.
     *
     * @throws moodle_exception Если публикация уже сменилась.
     */
    public function assert_current(): void {
        self::require_actor($this->cm, $this->context, $this->userid);
        if ($this->preview !== has_capability('mod/smoothlingua:viewallvariants', $this->context)
                || $this->roleswitched !== is_role_switched((int) $this->cm->course)
                || !reader::is_display_publication_current($this->cm, $this->publication['contentid'])) {
            throw new moodle_exception('lessonchanged', 'mod_smoothlingua');
        }
    }

    /**
     * Возвращает безопасную диагностику для событий после принятия ответа.
     *
     * @return list<array{action:string,category:string,reason:string,mode:string,nodeid?:int}>
     */
    public function failures(): array {
        return array_values($this->failures);
    }

    /**
     * Проверяет привязку контекста и действующего зрителя, не переключая пользователя.
     *
     * @param cm_info $cm Элемент курса.
     * @param context_module $context Проверяемый модульный контекст.
     * @param int $userid Текущий пользователь.
     */
    private static function require_actor(cm_info $cm, context_module $context, int $userid): void {
        global $USER;

        if ($cm->modname !== 'smoothlingua' || (int) $cm->id !== (int) $context->instanceid
                || (int) $cm->context->id !== (int) $context->id || (int) $cm->instance <= 0) {
            throw new moodle_exception('invalidcoursemodule');
        }
        if ($userid <= 0 || $userid !== (int) $USER->id || $userid !== (int) $cm->get_modinfo()->get_user_id()) {
            throw new require_login_exception('The activity requires the current Moodle user.');
        }
        if ($cm->deletioninprogress) {
            throw new moodle_exception('activityisscheduledfordeletion');
        }
        if (!$cm->uservisible) {
            throw new require_login_exception('Activity is not available.');
        }
        require_capability('mod/smoothlingua:view', $context);
    }

    /**
     * Сохраняет точный UTF-8 селектор и проверяет форму альтернативного локатора.
     *
     * @param string|null $sourceid Исходный ID материала.
     * @param string|null $locator Готовый локатор.
     * @param bool $page Относится ли селектор к странице с допустимым пустым ID.
     * @return string|null SHA-256 для поиска по зафиксированной публикации.
     */
    private static function selector(?string $sourceid, ?string $locator, bool $page): ?string {
        if (($locator !== null && ($sourceid !== null || preg_match('/\A[0-9a-f]{64}\z/', $locator) !== 1))
                || ($sourceid !== null && ((!$page && $sourceid === '') || !mb_check_encoding($sourceid, 'UTF-8')))) {
            throw new moodle_exception($page ? 'lessonpageinvalid' : 'invalidcontentlink', 'mod_smoothlingua');
        }
        return $sourceid === null ? $locator : hash('sha256', $sourceid);
    }

    /**
     * Индексирует родство в исходном порядке, отдельно от выборов текущего экрана.
     */
    private function index_placements(): void {
        foreach ($this->publication['placements'] as $node) {
            $id = $node['placementid'];
            $parent = $node['parentplacementid'];
            $this->placements[$id] = $node;
            $this->nodeplacements[$node['nodeid']] = $id;
            $this->nodelocators[$node['locator']] = $id;
            if ($parent === null) {
                $this->roots[$node['pageid']][] = $id;
            } else {
                $this->children[$parent][] = $id;
            }
            $this->index_ancestry($id, $parent, $node['nodetype']);
        }
        foreach (array_reverse(array_keys($this->placements)) as $id) {
            $parent = $this->placements[$id]['parentplacementid'];
            if (isset($this->authoredwork[$id]) && $parent !== null) {
                $this->authoredwork[$parent] = true;
            }
        }
    }

    /**
     * Индексирует ближайшие ограничивающие ключ, задание и шаг.
     *
     * @param int $id Размещение ноды.
     * @param int|null $parent Размещение непосредственного родителя.
     * @param string $type Авторский тип ноды.
     */
    private function index_ancestry(int $id, ?int $parent, string $type): void {
        if ($type === 'answerKey') {
            $this->answerancestors[$id] = $id;
        } else if (isset($this->answerancestors[$parent])) {
            $this->answerancestors[$id] = $this->answerancestors[$parent];
        }
        if (isset($this->answerancestors[$id]) && (isset($this->interactiveanswers[$parent])
                || in_array($type, self::WIDGETS, true) || in_array($type, ['task', 'variants', 'variant'], true))) {
            $this->interactiveanswers[$id] = true;
        }

        if ($type === 'task') {
            $this->tasks[$id] = $id;
        } else if (isset($this->tasks[$parent])) {
            $this->tasks[$id] = $this->tasks[$parent];
        }
        if ($type === 'step') {
            $this->steps[$id] = $id;
        } else if ($type !== 'task' && isset($this->steps[$parent])) {
            $this->steps[$id] = $this->steps[$parent];
        }
        if (!isset($this->answerancestors[$id]) && $this->is_work_owner($id)) {
            $this->authoredwork[$id] = true;
        }
    }

    /**
     * Находит точный доступный лист или первый лист в авторском порядке.
     *
     * @param string|null $sourceid Точный ID при прямом выборе по исходным байтам.
     * @param string|null $locator Зафиксированный локатор.
     * @return array|null Метаданные найденного листа.
     */
    private function find_page(?string $sourceid, ?string $locator): ?array {
        foreach ($this->publication['pages'] as $page) {
            if ($locator !== null && ($page['locator'] !== $locator || ($sourceid !== null && $page['sourceid'] !== $sourceid))) {
                continue;
            }
            $roots = $this->roots[$page['pageid']] ?? [];
            if ($roots === [] || array_any($roots, $this->has_page_material(...))) {
                return $page;
            }
        }
        return null;
    }

    /**
     * Проверяет, что после допуска на странице есть материал помимо закрытых обёрток.
     *
     * @param int $id Размещение в проверенном дереве.
     * @return bool Есть доступная содержательная нода.
     */
    private function has_page_material(int $id): bool {
        if (!isset($this->visible[$id]) || isset($this->answerancestors[$id])) {
            return false;
        }
        return !in_array($this->placements[$id]['nodetype'], ['variants', 'variant'], true)
            || array_any($this->children[$id] ?? [], $this->has_page_material(...));
    }

    /**
     * Возвращает метаданные видимого листа и итог сохранённых работ.
     *
     * @param array $page Метаданные листа в pinned публикации.
     * @return array|null Страница оглавления либо отсутствие допущенного материала.
     */
    private function page_summary(array $page): ?array {
        $roots = $this->roots[$page['pageid']] ?? [];
        if ($roots !== [] && !array_any($roots, $this->has_page_material(...))) {
            return null;
        }
        $progress = $this->children_progress($roots);
        unset($page['pageid']);
        return $page + ['required' => $progress['required'], 'completed' => $progress['required'] && $progress['ready']];
    }

    /**
     * Объединяет общие или одновременно применимые обязательства.
     *
     * @param list<int> $ids Исходные дочерние размещения.
     * @return array{required:bool,ready:bool} Применимость и подтверждённое выполнение.
     */
    private function children_progress(array $ids): array {
        $required = false;
        $ready = true;
        foreach ($ids as $id) {
            $child = $this->node_progress($id);
            $required = $required || $child['required'];
            $ready = $ready && $child['ready'];
        }
        return ['required' => $required, 'ready' => $ready];
    }

    /**
     * Читает обязательность ноды из структуры и завершение из сохранённого источника.
     *
     * @param int $id Размещение ноды.
     * @return array{required:bool,ready:bool} Применимость и подтверждённое выполнение.
     */
    private function node_progress(int $id): array {
        if (!isset($this->authoredwork[$id]) || !$this->can_read_placement($id)) {
            return ['required' => false, 'ready' => true];
        }
        if ($this->placements[$id]['nodetype'] === 'variants') {
            return $this->variants_progress($id);
        }
        $progress = $this->children_progress($this->children[$id] ?? []);
        if ($this->is_work_owner($id)) {
            $progress['required'] = true;
            $progress['ready'] = $progress['ready'] && $this->is_completed($id);
        }
        return $progress;
    }

    /**
     * Учитывает все управляемые и альтернативные самостоятельные ветви.
     *
     * @param int $id Размещение блока вариантов.
     * @return array{required:bool,ready:bool} Применимость и подтверждённое выполнение.
     */
    private function variants_progress(int $id): array {
        $scope = $this->scope($id);
        $free = self::is_free_scope($scope['state']);
        $common = [];
        $hasalternative = false;
        $alternativeunknown = false;
        $alternativecomplete = false;
        $unknown = false;
        foreach ($this->children[$id] ?? [] as $child) {
            if ($this->placements[$child]['nodetype'] !== 'variant') {
                $common[] = $child;
            } else if ($free) {
                $progress = $this->node_progress($child);
                $hasalternative = $hasalternative || $progress['required'];
                $alternativecomplete = $alternativecomplete || ($progress['required'] && $progress['ready']);
                $alternativeunknown = $alternativeunknown || (!$progress['required'] && !$progress['ready']);
            } else if (isset($this->visible[$child])) {
                $common[] = $child;
            } else if (in_array($scope['state'], self::UNCONFIRMED, true) && isset($this->authoredwork[$child])) {
                $unknown = true;
            }
        }
        $progress = $this->children_progress($common);
        return [
            'required' => $progress['required'] || $hasalternative,
            'ready' => $progress['ready'] && !$unknown && ($alternativecomplete || (!$hasalternative && !$alternativeunknown)),
        ];
    }

    /**
     * Проверяет пары и собирает одно поддерево для выбранной страницы.
     *
     * @param list<int> $roots Допустимые корни выбранного листа.
     * @param array<int,int> $choices Запрошенные пары управляемых ветвей.
     * @param bool $answers При завершающем обходе разрешать подтверждённые Answers.
     * @return array{placements:array<int,true>,variants:array<int,array>,selected:array<int,int>,viewkeys:array<int,string>}
     */
    private function page_selection(array $roots, array $choices, bool $answers): array {
        foreach ($choices as $block => $branch) {
            if (!is_int($block) || $block <= 0 || !is_int($branch) || $branch <= 0) {
                throw new moodle_exception('lessonvariantunavailable', 'mod_smoothlingua');
            }
        }
        $selection = ['placements' => [], 'variants' => [], 'selected' => [], 'viewkeys' => []];
        foreach ($roots as $id) {
            $this->select_subtree($id, $choices, $answers, $selection);
        }
        foreach ($choices as $block => $branch) {
            if (($selection['selected'][$block] ?? null) === $branch) {
                continue;
            }
            $placement = $this->nodeplacements[$block] ?? null;
            if ($answers || !isset($this->answerancestors[$placement])) {
                throw new moodle_exception('lessonvariantunavailable', 'mod_smoothlingua');
            }
        }
        ksort($selection['selected'], SORT_NUMERIC);
        ksort($selection['viewkeys'], SORT_NUMERIC);
        return $selection;
    }

    /**
     * Обходит допущенные ноды, ограничивая управляемые блоки одним выбранным ребёнком.
     *
     * @param int $id Проверяемое размещение.
     * @param array<int,int> $choices Точные пары запроса.
     * @param bool $answers При завершающем обходе разрешать подтверждённые Answers.
     * @param array $selection Выдаваемые ноды, заголовки и выборы.
     */
    private function select_subtree(int $id, array $choices, bool $answers, array &$selection): void {
        if (!isset($this->visible[$id])
                || (isset($this->answerancestors[$id]) && (!$answers || !$this->can_read_placement($id)))) {
            return;
        }
        $selection['placements'][$id] = true;
        $children = $this->children[$id] ?? [];
        if ($this->placements[$id]['nodetype'] === 'variants') {
            $children = $this->select_variants($id, $children, $choices, $answers, $selection);
        }
        foreach ($children as $child) {
            $this->select_subtree($child, $choices, $answers, $selection);
        }
    }

    /**
     * Формирует выданные панели и список разрешённых заголовков блока.
     *
     * @param int $id Размещение текущего блока variants.
     * @param list<int> $children Его исходные дети.
     * @param array<int,int> $choices Точные пары запроса.
     * @param bool $answers Применяется завершающий проход с проверкой ключей.
     * @param array $selection Выдаваемые ноды, заголовки и выборы.
     * @return list<int> Дочерние панели и общий материал в исходном порядке.
     */
    private function select_variants(int $id, array $children, array $choices, bool $answers, array &$selection): array {
        $block = $this->placements[$id]['nodeid'];
        $scope = $this->scope($id);
        $free = self::is_free_scope($scope['state']);
        $branches = $this->allowed_branches($children, $scope['branches']);
        $selected = $free ? null : ($choices[$block] ?? (count($branches) === 1 ? array_key_first($branches) : null));
        if ($selected !== null && isset($branches[$selected])) {
            $selection['selected'][$block] = $selected;
        } else {
            $selected = null;
        }
        $selection['variants'][$id] = [
            'variantmode' => $free ? 'free' : 'managed',
            'choices' => $branches,
            'selectedbranch' => $selected,
            'assignmentstate' => $scope['state'],
        ];
        if ($answers && $scope['state'] === 'assigned' && $branches !== [] && $scope['assignments'] !== []) {
            $selection['viewkeys'][$block] = $this->variant_viewkey($id, $scope, $selected);
        }
        return array_values(array_filter($children, function (int $child) use ($branches, $free, $selected): bool {
            $node = $this->placements[$child];
            return $node['nodetype'] !== 'variant'
                || (isset($branches[$node['nodeid']]) && ($free || $node['nodeid'] === $selected));
        }));
    }

    /**
     * Даёт допущенных непосредственных детей variants в исходном порядке.
     *
     * @param list<int> $children Исходные дочерние размещения.
     * @param list<int> $allowed Подтверждённые постоянные ID ветвей.
     * @return array<int,int> Размещения ветвей по постоянному ID.
     */
    private function allowed_branches(array $children, array $allowed): array {
        $branches = [];
        $allowed = array_fill_keys($allowed, true);
        foreach ($children as $id) {
            $node = $this->placements[$id];
            if ($node['nodetype'] === 'variant' && isset($this->visible[$id], $allowed[$node['nodeid']])) {
                $branches[$node['nodeid']] = $id;
            }
        }
        return $branches;
    }

    /**
     * Читает нормализованное решение о текущей области.
     *
     * @param int $id Размещение блока variants или самостоятельного speaking.
     * @return array{state:string,branches:list<int>,assignments:list<array>}
     */
    private function scope(int $id): array {
        return $this->scopes[$this->placements[$id]['nodeid']] ?? [
            'state' => $this->assignmentcomponent === null ? 'free' : 'unavailable',
            'branches' => [],
            'assignments' => [],
        ];
    }

    /**
     * Определяет режим вкладок доступной области.
     *
     * @param string $state Подтверждённое состояние области.
     * @return bool Можно ли переключать допущенные ветви локально.
     */
    private static function is_free_scope(string $state): bool {
        return $state === 'free' || $state === 'preview';
    }

    /**
     * Хеширует подтверждённую область и родительские разрешения текущего выбора.
     *
     * @param int $id Размещение управляемого variants.
     * @param array $scope Нормализованное состояние этого блока.
     * @param int|null $selected Подтверждённый выбор или весь доступный селектор.
     * @return string Канонический непрозрачный ключ области.
     */
    private function variant_viewkey(int $id, array $scope, ?int $selected): string {
        $path = [];
        $ancestry = [];
        $child = null;
        for ($current = $id; $current !== null; $current = $this->placements[$current]['parentplacementid']) {
            $node = $this->placements[$current];
            $path[] = $node['nodeid'];
            if ($node['nodetype'] === 'variants' && $child !== null && $child['nodetype'] === 'variant') {
                $parent = $this->scope($current);
                $ancestry[] = [
                    $node['nodeid'], $parent['state'], $child['nodeid'], self::assignment_identity($parent, $child['nodeid']),
                ];
            }
            $child = $node;
        }
        return hash('sha256', serialize([
            'courseid' => $this->publication['courseid'],
            'cmid' => $this->publication['cmid'],
            'contextid' => $this->publication['contextid'],
            'lessonid' => $this->publication['lessonid'],
            'userid' => $this->userid,
            'view' => true,
            'preview' => $this->preview,
            'roleswitched' => $this->roleswitched,
            'component' => $this->assignmentcomponent,
            'path' => array_reverse($path),
            'ancestry' => array_reverse($ancestry),
            'state' => $scope['state'],
            'branches' => $scope['branches'],
            'selected' => $selected,
            'assignments' => self::assignment_identity($scope, $selected),
        ]));
    }

    /**
     * Канонизирует только идентичность допущенных назначений, без подписей и путей.
     *
     * @param array $scope Нормализованная область.
     * @param int|null $branch Ограничение на текущую ветвь; null означает доступную область.
     * @return list<array> Упорядоченные кортежи назначения.
     */
    private static function assignment_identity(array $scope, ?int $branch): array {
        $result = [];
        foreach ($scope['assignments'] as $assignment) {
            if ($branch !== null && $assignment['branchid'] !== $branch) {
                continue;
            }
            $members = array_column($assignment['members'], 'userid');
            sort($members, SORT_NUMERIC);
            $result[] = [
                $assignment['id'], $assignment['courseid'], $assignment['cmid'], $assignment['lessonid'], $assignment['userid'],
                $assignment['scopeid'], $assignment['branchid'], $assignment['mode'], $assignment['groupid'],
                $assignment['role'], $members,
            ];
        }
        usort($result, static fn(array $left, array $right): int => strcmp($left[0], $right[0]));
        return $result;
    }

    /**
     * Готовит сохранённые работы и speaking-факты для допущенной навигации.
     */
    private function read_page_work(): void {
        if ($this->work !== null) {
            return;
        }
        $admitted = array_diff_key($this->visible, $this->answerancestors);
        $this->read_speaking($admitted, 'answers');
        $owners = [];
        $responses = [];
        foreach (array_keys($admitted) as $id) {
            $node = $this->placements[$id];
            if ($node['nodetype'] === 'variants') {
                $this->provider_failure('assignment', $this->scope($id)['state'], $node['nodeid']);
            }
            if ($this->is_work_owner($id)) {
                $owners[] = $node['nodeid'];
            }
            if (in_array($node['nodetype'], self::WIDGETS, true)) {
                $responses[$node['nodeid']] = $this->response_scope($id);
            }
        }
        $this->work = work::read($this->cm, $this->publication['lessonid'], $this->userid, $owners, $responses, $this->speaking);
        $this->answeraccess = [];
    }

    /**
     * Определяет самостоятельного владельца сохранённой работы.
     *
     * @param int $id Размещение ноды.
     * @return bool Это целое задание или самостоятельный виджет.
     */
    private function is_work_owner(int $id): bool {
        $type = $this->placements[$id]['nodetype'];
        return $type === 'task' || (!isset($this->tasks[$id]) && in_array($type, self::WIDGETS, true));
    }

    /**
     * Определяет адрес текущей интерактивной ноды относительно сохранённой работы.
     *
     * @param int $id Размещение виджета.
     * @return array{ownerid:int,stepid:?int,nodetype:string,checkable:?bool}
     */
    private function response_scope(int $id): array {
        return [
            'ownerid' => $this->placements[$this->tasks[$id] ?? $id]['nodeid'],
            'stepid' => isset($this->steps[$id]) ? $this->placements[$this->steps[$id]]['nodeid'] : null,
            'nodetype' => $this->placements[$id]['nodetype'],
            'checkable' => $this->placements[$id]['checkable'],
        ];
    }

    /**
     * Использует одну текущую совокупность speaking-фактов для навигации, панели и Answers.
     *
     * @param array<int,true> $placements Только размещения допущённых задач.
     * @param string $purpose Режим page со строками или answers только с фактами.
     */
    private function read_speaking(array $placements, string $purpose): void {
        $routes = [];
        foreach (array_keys($placements) as $id) {
            $node = $this->placements[$id];
            $nodeid = $node['nodeid'];
            if ($node['nodetype'] !== 'task' || $node['speaking'] !== true || isset($this->speakingrows[$nodeid])
                    || ($purpose === 'answers' && isset($this->speaking[$nodeid]))) {
                continue;
            }

            [$route, $state] = $this->speaking_route($id);
            if ($route['assignments'] === []) {
                $this->receive_speaking($nodeid, $purpose, [
                    'state' => $state, 'rows' => [], 'accepted' => [], 'completed' => false,
                ]);
            } else {
                $routes[$nodeid] = $route;
            }
        }
        if ($routes === []) {
            return;
        }
        $results = assignments::speaking($this->cm, $this->publication, $this->userid, array_values($routes), $purpose);
        foreach ($routes as $nodeid => $route) {
            $result = $results[$nodeid] ?? ['state' => 'unavailable', 'rows' => [], 'accepted' => [], 'completed' => false];
            $result['completed'] = $result['completed'] && $this->all_speaking_accepted($route, $result['accepted']);
            $this->receive_speaking($nodeid, $purpose, $result);
            $this->provider_failure('speaking', $result['state'], $nodeid);
        }
    }

    /**
     * Сохраняет подтверждения и при необходимости повышает факт до проекции персональной строки.
     *
     * @param int $nodeid Постоянный ID задачи.
     * @param string $purpose Режим page или answers.
     * @param array $result Нормализованный факт speaking.
     */
    private function receive_speaking(int $nodeid, string $purpose, array $result): void {
        if ($purpose === 'page') {
            if (isset($this->speaking[$nodeid]) && $this->speaking[$nodeid]['accepted'] !== $result['accepted']) {
                // Проверка Answers и обе навигации используют те же факты, что и готовые личные строки.
                $this->answeraccess = [];
            }
            $this->speakingrows[$nodeid] = true;
        }
        $this->speaking[$nodeid] = $result;
    }

    /**
     * Строит точный speaking-маршрут из ближайшего variants или самого задания.
     *
     * @param int $id Размещение допущённой speaking-задачи.
     * @return array{0:array,1:string} Маршрут R §2 и безопасное состояние без личных строк.
     */
    private function speaking_route(int $id): array {
        $task = $this->placements[$id];
        $scopeid = null;
        $branch = null;
        $path = [];
        $child = $task;
        for ($parent = $task['parentplacementid']; $parent !== null; $parent = $node['parentplacementid']) {
            $node = $this->placements[$parent];
            if (in_array($node['nodetype'], ['variants', 'variant', 'step'], true)) {
                $path[] = $node['nodeid'];
            }
            if ($scopeid === null && $node['nodetype'] === 'variants') {
                $scopeid = $parent;
                $branch = $child['nodetype'] === 'variant' ? $child['nodeid'] : null;
            }
            $child = $node;
        }

        $scopeid ??= $id;
        $scope = $this->scope($scopeid);
        $mode = $task['speakingmode'] ?? 'individual';
        $assigned = array_values(array_filter(
            $scope['assignments'],
            static fn(array $assignment): bool => $assignment['branchid'] === $branch && $assignment['mode'] === $mode,
        ));
        if ($assigned === [] && $scope['state'] === 'free' && $mode === 'individual') {
            $assigned = [null];
        }
        $state = match ($scope['state']) {
            'preview', 'error', 'unavailable' => $scope['state'],
            default => 'waiting',
        };
        return [[
            'nodeid' => $task['nodeid'],
            'sourceid' => $task['sourceid'],
            'scopeid' => $this->placements[$scopeid]['nodeid'],
            'branchid' => $branch,
            'ownerpath' => array_reverse($path),
            'mode' => $mode,
            'assignments' => $assigned,
        ], $state];
    }

    /**
     * Сверяет полный непустой набор подтверждённых личных итогов точного маршрута.
     *
     * @param array $route Текущий маршрут по исходному дереву.
     * @param list<array> $accepted Нормализованные ключи принятых сдач.
     * @return bool Каждый действующий личный ключ подтверждён ровно один раз.
     */
    private function all_speaking_accepted(array $route, array $accepted): bool {
        if ($route['assignments'] === [] || count($route['assignments']) !== count($accepted)) {
            return false;
        }
        $keys = [];
        foreach ($accepted as $key) {
            $identity = serialize($key['assignmentid']);
            if (isset($keys[$identity])) {
                return false;
            }
            $keys[$identity] = $key;
        }
        $binding = [
            'courseid' => $this->publication['courseid'],
            'cmid' => $this->publication['cmid'],
            'lessonid' => $this->publication['lessonid'],
            'userid' => $this->userid,
        ] + array_intersect_key($route, array_flip(['nodeid', 'sourceid', 'scopeid', 'branchid', 'ownerpath']));
        foreach ($route['assignments'] as $assignment) {
            $assignmentid = $assignment['id'] ?? null;
            $key = $keys[serialize($assignmentid)] ?? [];
            foreach ($binding as $field => $expected) {
                if (!array_key_exists($field, $key) || $key[$field] !== $expected) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Определяет сохранённый факт завершения текущего отображаемого объекта.
     *
     * @param int $id Размещение допустимого объекта.
     * @return bool Подтверждённое завершение.
     */
    private function is_completed(int $id): bool {
        $node = $this->placements[$id];
        if ($node['nodetype'] === 'task' && $node['speaking'] === true) {
            return $this->speaking[$node['nodeid']]['completed'] ?? false;
        }
        return $this->work['completed'][$node['nodeid']] ?? false;
    }

    /**
     * Подтверждает допуск размещения и всех охватывающих ключей в порядке от корня.
     *
     * @param int $id Проверяемое размещение.
     * @return bool Нода и её данные доступны текущему пользователю.
     */
    private function can_read_placement(int $id): bool {
        if (!isset($this->visible[$id]) || isset($this->interactiveanswers[$id])) {
            return false;
        }
        $keys = [];
        for ($key = $this->answerancestors[$id] ?? null; $key !== null; $key = $this->answerancestors[$parent] ?? null) {
            $keys[] = $key;
            $parent = $this->placements[$key]['parentplacementid'];
        }
        foreach (array_reverse($keys) as $key) {
            if (!$this->can_read_answers($key)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Проверяет принятие работы для одного авторского ключа.
     *
     * @param int $keyplacementid Размещение текущего Answers.
     * @return bool Подтверждена именно применимая личная сдача.
     */
    private function can_read_answers(int $keyplacementid): bool {
        if (array_key_exists($keyplacementid, $this->answeraccess)) {
            return $this->answeraccess[$keyplacementid];
        }
        $requirement = $this->answer_requirement($keyplacementid);
        if ($requirement === null || !isset($this->visible[$keyplacementid], $this->visible[$requirement['owner']])) {
            return $this->answeraccess[$keyplacementid] = false;
        }

        $owner = $this->placements[$requirement['owner']];
        if ($owner['speaking'] === true) {
            if ($requirement['response'] !== null) {
                return $this->answeraccess[$keyplacementid] = false;
            }
            $this->read_speaking([$owner['placementid'] => true], 'answers');
            return $this->answeraccess[$keyplacementid] = $this->speaking[$owner['nodeid']]['completed'] ?? false;
        }
        return $this->answeraccess[$keyplacementid] = $this->has_accepted_work($owner['nodeid'], $requirement['response']);
    }

    /**
     * Различает итоговый ключ, ключ вложенного виджета и отдельно подтверждаемый шаг.
     *
     * @param int $id Размещение авторского Answers.
     * @return array{owner:int,response:?int}|null Допустимый источник доказательства.
     */
    private function answer_requirement(int $id): ?array {
        $widget = null;
        for ($parent = $this->placements[$id]['parentplacementid']; $parent !== null; $parent = $node['parentplacementid']) {
            $node = $this->placements[$parent];
            if ($node['nodetype'] === 'step') {
                // Подтверждение целой попытки не доказывает принятие самого шага.
                return null;
            }
            if ($node['nodetype'] === 'task') {
                return ['owner' => $parent, 'response' => $widget];
            }
            if ($widget === null && in_array($node['nodetype'], self::WIDGETS, true)) {
                $widget = $parent;
            }
        }
        return $widget === null ? null : ['owner' => $widget, 'response' => null];
    }

    /**
     * Подтверждает принятую попытку и, для дочерней ноды, её точную запись ответа.
     *
     * @param int $ownerid Постоянный ID обычного владельца.
     * @param int|null $response Размещение виджета, требующего собственной записи ответа.
     * @return bool Имеется применимое доказательство.
     */
    private function has_accepted_work(int $ownerid, ?int $response): bool {
        $nodeid = $response === null ? null : $this->placements[$response]['nodeid'];
        if ($this->work === null) {
            $this->read_direct_proof($ownerid, $nodeid);
            $attempt = $this->directattempts[$ownerid];
            $responseattempt = $this->directresponseattempts[$nodeid] ?? null;
        } else {
            $attempt = $this->work['accepted'][$ownerid]['attemptid'] ?? null;
            $responseattempt = $this->work['responseattempts'][$nodeid] ?? null;
        }
        return $attempt !== null && ($nodeid === null || $responseattempt === $attempt);
    }

    /**
     * Закрепляет прямое доказательство владельца и запрашивает только нужный ответ.
     *
     * @param int $ownerid Постоянный ID владельца.
     * @param int|null $nodeid Постоянный ID проверяемого дочернего виджета.
     */
    private function read_direct_proof(int $ownerid, ?int $nodeid): void {
        $hasattempt = array_key_exists($ownerid, $this->directattempts);
        if ($hasattempt && ($this->directattempts[$ownerid] === null || $nodeid === null
                || array_key_exists($nodeid, $this->directresponseattempts))) {
            return;
        }
        $nodes = $nodeid === null ? [] : [$nodeid => $ownerid];
        $proof = work::answer_proofs($this->cm, $this->publication['lessonid'], $this->userid, [$ownerid], $nodes);
        if (!$hasattempt) {
            $this->directattempts[$ownerid] = $proof['accepted'][$ownerid] ?? null;
        }
        if ($nodeid !== null) {
            $this->directresponseattempts[$nodeid] = $proof['responseattempts'][$nodeid] ?? null;
        }
    }

    /**
     * Находит непосредственных пассивных соседей в полном авторском списке.
     *
     * @param int $id Размещение выбранной карточки.
     * @return list<int> Независимо допущенные кандидаты того же родителя и листа.
     */
    private function card_neighbors(int $id): array {
        $node = $this->placements[$id];
        if ($node['nodetype'] !== 'media') {
            return [];
        }
        $siblings = $node['parentplacementid'] === null
            ? $this->roots[$node['pageid']]
            : $this->children[$node['parentplacementid']];
        $index = array_search($id, $siblings, true);
        if ($index === false) {
            return [];
        }
        $result = [];
        foreach ([$siblings[$index - 1] ?? null, $siblings[$index + 1] ?? null] as $neighbor) {
            if ($neighbor !== null && in_array($this->placements[$neighbor]['nodetype'], ['alt', 'script'], true)
                    && $this->can_read_placement($neighbor)) {
                $result[] = $neighbor;
            }
        }
        return $result;
    }

    /**
     * Читает данные единого допущенного поддерева и отдельные заголовки вкладок.
     *
     * @param array $selection Выдаваемые размещения и разрешённые вкладки.
     * @param string $action Источник безопасной диагностики.
     * @return array Подготовленные входы для проекции нод.
     */
    private function project(array $selection, string $action): array {
        $data = reader::read_display_data(
            $this->publication,
            array_keys($selection['placements']),
            $this->publication['contextid'],
        );
        $labelids = [];
        foreach ($selection['variants'] as $variant) {
            foreach ($variant['choices'] as $id) {
                if (!isset($selection['placements'][$id])) {
                    $labelids[$id] = true;
                }
            }
        }
        $titles = $labelids === [] ? [] : reader::read_display_node_titles($this->publication, array_keys($labelids));
        foreach ($data as $id => $entry) {
            $node = $this->placements[$id];
            if ($entry['widgeterror']) {
                $reason = in_array($node['nodetype'], self::WIDGETS, true) ? 'invalidwidget' : 'invalidcontent';
                $this->failure($action, 'contentreadfailure', $reason, $node['nodeid']);
            }
            $this->detect_file_failures($entry['data'], $action, $node['nodeid'], []);
        }
        return $selection + ['data' => $data, 'titles' => $titles];
    }

    /**
     * Формирует ноды только из уже допущенных и загруженных размещений.
     *
     * @param list<int> $ids Исходные корни поддерева.
     * @param array $projection Проекция данных и вариантов.
     * @return list<array> Ноды в авторском порядке.
     */
    private function project_roots(array $ids, array $projection): array {
        $result = [];
        foreach ($ids as $id) {
            if (isset($projection['placements'][$id])) {
                $result[] = $this->project_node($id, $projection);
            }
        }
        return $result;
    }

    /**
     * Проецирует публичные поля ноды без идентификаторов БД размещения.
     *
     * @param int $id Допущенное размещение.
     * @param array $projection Проекция данных и вариантов.
     * @return array Данные DisplayNode.
     */
    private function project_node(int $id, array $projection): array {
        $node = $this->placements[$id];
        $display = array_intersect_key($node, array_flip([
            'sourceid', 'locator', 'nodeid', 'nodetype', 'sortindex', 'speaking', 'stepped', 'checkable', 'speakingmode',
        ]));
        $data = $projection['data'][$id] ?? ['data' => [], 'gaps' => [], 'widgeterror' => false];
        $alt = $node['altcandidate'];
        $altplacement = $alt === null ? null : ($this->nodeplacements[$alt] ?? null);
        $display += $data + [
            'nodes' => $this->project_roots($this->children[$id] ?? [], $projection),
            'work' => $this->work['work'][$node['nodeid']] ?? null,
            'completed' => $this->is_completed($id),
            'altcandidate' => $altplacement !== null && isset($projection['placements'][$altplacement]) ? $alt : null,
        ];
        if (isset($projection['variants'][$id])) {
            $display += $this->project_variant($projection['variants'][$id], $projection);
        }
        if ($node['nodetype'] === 'task' && $node['speaking'] === true) {
            $speaking = $this->speaking[$node['nodeid']] ?? [];
            $display['speakingstate'] = $speaking['state'] ?? null;
            $display['speakingrows'] = $speaking['rows'] ?? [];
            if (isset($display['work']['status'])) {
                $display['work']['status']['completed'] = $display['completed'];
            }
        }
        return $display;
    }

    /**
     * Подставляет только собственный текст заголовка разрешённой ветви.
     *
     * @param array $variant Подтверждённый выбор блока.
     * @param array $projection Выдаваемые данные и заголовки невыбранных ветвей.
     * @return array Поля variants в DisplayNode.
     */
    private function project_variant(array $variant, array $projection): array {
        $choices = [];
        foreach ($variant['choices'] as $nodeid => $id) {
            $title = $projection['titles'][$id] ?? null;
            foreach ($projection['data'][$id]['data'] ?? [] as $part) {
                if ($part['datarole'] === 'title' && $part['datatype'] === 'text') {
                    $title = $part['value'];
                    break;
                }
            }
            $choices[] = ['nodeid' => $nodeid, 'title' => $title];
        }
        $variant['choices'] = $choices;
        return $variant;
    }

    /**
     * Собирает локальные отказы File API без раскрытия имени или пути файла.
     *
     * @param list<array> $data Допущенные данные ноды.
     * @param string $action Источник ошибки.
     * @param int $nodeid Идентификатор допущённой ноды.
     * @param list<int> $parentpath Порядковые позиции родительских коллекций.
     */
    private function detect_file_failures(array $data, string $action, int $nodeid, array $parentpath): void {
        foreach ($data as $part) {
            $path = [...$parentpath, $part['sortindex']];
            if ($part['datatype'] === 'collection') {
                $this->detect_file_failures($part['value'], $action, $nodeid, $path);
            } else if ($part['datatype'] === 'media' && $part['value']['file'] === null) {
                $this->failure($action, 'contentreadfailure', 'fileunavailable', $nodeid, implode('.', $path));
            }
        }
    }

    /**
     * Запоминает безопасное состояние сбоя разрешённой read-side области.
     *
     * @param string $action Тип операции провайдера.
     * @param string $state Нормализованное состояние.
     * @param int $nodeid ID уже допущённой области.
     */
    private function provider_failure(string $action, string $state, int $nodeid): void {
        $reason = match ($state) {
            'unavailable' => 'providerunavailable',
            'error' => 'providererror',
            default => null,
        };
        if ($reason !== null) {
            $this->failure($action, 'operationfailure', $reason, $nodeid);
        }
    }

    /**
     * Запоминает диагностику только как данные текущей попытки.
     *
     * @param string $action Тип операции.
     * @param string $category Категория отказа.
     * @param string $reason Безопасный код причины.
     * @param int|null $nodeid Разрешённый постоянный ID затронутой ноды.
     * @param string $material Различает отдельные материалы, в событие не передаётся.
     */
    private function failure(string $action, string $category, string $reason, ?int $nodeid = null, string $material = ''): void {
        $identity = implode(':', [$action, $category, $reason, $nodeid, $material]);
        $this->failures[$identity] = [
            'action' => $action,
            'category' => $category,
            'reason' => $reason,
            'mode' => $this->preview ? 'staff' : 'learner',
        ];
        if ($nodeid !== null) {
            $this->failures[$identity]['nodeid'] = $nodeid;
        }
    }
}
