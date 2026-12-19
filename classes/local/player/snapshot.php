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
use core\session\manager;
use mod_smoothlingua\local\content\asset_file;
use mod_smoothlingua\local\content\multifill_markup;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\revision_format;
use mod_smoothlingua\local\content\work_tree;
use mod_smoothlingua\local\assignment\context as assignment_context;
use mod_smoothlingua\local\speaking\submission as speaking_submission;
use mod_smoothlingua\local\review\result as review_result;
use moodle_url;
use UnexpectedValueException;

/**
 * Привязывает разрешённые ноды, варианты и подтверждения работы к одной выдаче.
 *
 * @internal Для входов плеера, уже выполнивших штатный require_login().
 */
final class snapshot {
    /** @var list<string> Ноды с собственными полями ответа. */
    private const array WIDGETS = work_tree::WIDGETS;

    /** @var list<string> Информационные карточки, допускающие отдельное открытие. */
    private const array CARDS = [
        'text', 'table', 'example', 'instruction', 'wordList', 'alt', 'script', 'note', 'hint', 'answerKey', 'media',
    ];

    /** @var int Срок действия выданного просмотра в секундах. */
    private const int VIEW_LIFETIME = 7200;

    /** @var int Число одновременно открытых просмотров в Moodle-сессии. */
    private const int VIEW_LIMIT = 16;

    /** @var int Число сохранённых исходных ключей навигации для сетевых повторов. */
    private const int NAVIGATION_REPLAY_LIMIT = 12;

    /** @var int Число размещений, чьи данные одновременно читаются для истории работы. */
    private const int REVIEW_BATCH_SIZE = 8;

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

    /** @var array<int,array<int,int>> Пары размещений вариантов от корня до ноды. */
    private array $branchpaths = [];

    /** @var array<int,list<int>> Шаги по размещению ближайшего пошагового задания. */
    private array $ownersteps = [];

    /** @var array<int,list<int>> Виджеты по размещению ближайшего владельца. */
    private array $ownerwidgets = [];

    /** @var array<int,true> Поддеревья с авторскими обязательными работами. */
    private array $authoredwork = [];

    /** @var array<int,array> Структурная классификация постоянных нод. */
    private array $classification = [];

    /** @var array<int,int> Запрошенные составы по постоянному ID цели. */
    private array $assignmentchoices = [];

    /** @var array<int,true> Цели с устаревшим выбором, для которых показывается только общий материал. */
    private array $withheldassignments = [];

    /** @var array<int,int> Порядковые номера вложенных ordering и multifill. */
    private array $headingordinals = [];

    /** @var array<int,array>|null Сводки страниц для общего графа урока. */
    private ?array $pageprogress = null;

    /** @var list<array>|null Прочитанные точные речевые доказательства этого графа. */
    private ?array $speechprogress = null;

    /** @var array<int,array> Текущие нормализованные факты speaking по постоянному ID задачи. */
    private array $speaking = [];

    /** @var array<int,true> Speaking задачи, уже прочитанные для показа строк. */
    private array $speakingrows = [];

    /**
     * @var null|array{accepted:array,work:array,completed:array,responseattempts:array<int,int>,historicalowners?:array<int,int>}
     *     Работы страницы и внутренние доказательства.
     */
    private ?array $work = null;

    /** @var array<int,array> Точные контексты владельцев, для которых прочитан результат страницы. */
    private array $workcontexts = [];

    /** @var array<int,?int> Попытки обычных владельцев, закреплённые прямым чтением. */
    private array $directattempts = [];

    /** @var array<int,?int> Попытки проверенных отдельных ответов по ID виджета. */
    private array $directresponseattempts = [];

    /** @var array<int,?array> Сохранённые маршруты прямых доказательств. */
    private array $directroutes = [];

    /** @var string|null Подтверждённый локатор просмотра. */
    private ?string $viewnonce = null;

    /** @var array<int,int> Управляемый выбор проецируемой страницы. */
    private array $displaychoices = [];

    /** @var array<int,int> Подтверждённый выбор локальных вкладок при выдаче ответа действия. */
    private array $actiondisplaychoices = [];

    /** @var int|null Владелец с незавершённым путём в локальном фрагменте. */
    private ?int $incompleteworkowner = null;

    /** @var int|null Единственный владелец, для которого запрошен локальный выбор. */
    private ?int $workvariantowner = null;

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
     * @param bool $foraction Разрешить чтение топологии до отдельной проверки формата действия.
     * @return self Объект одной попытки подготовки выдачи.
     */
    public static function read(cm_info $cm, context_module $context, int $userid, bool $foraction = false): self {
        self::require_actor($cm, $context, $userid);
        $publication = reader::read_display_publication($cm, $foraction);
        if ($publication === null) {
            throw new moodle_exception('lessonunpublished', 'mod_smoothlingua');
        }
        $preview = has_capability('mod/smoothlingua:viewallvariants', $context);
        $roleswitched = is_role_switched((int) $cm->course);
        $overlay = assignments::resolve($cm, $context, $publication, $userid);
        return new self(
            $cm,
            $context,
            $userid,
            $preview,
            $roleswitched,
            $publication,
            $overlay['visible'],
            $overlay['scopes'],
        );
    }

    /**
     * Повторно разрешает активность и текущий внешний допуск перед итоговой записью.
     *
     * @return self Свежий снимок действия для того же актора.
     */
    public function reload(): self {
        [$course, $cm] = get_course_and_cm_from_cmid((int) $this->cm->id, 'smoothlingua');
        require_login($course, false, $cm, false, true);
        return self::read($cm, $this->context, $this->userid, true);
    }

    /**
     * Вычисляет постоянный прогресс пользователя для правила Moodle Activity Completion.
     *
     * @param cm_info $cm Элемент курса, разрешённый Moodle именно для проверяемого пользователя.
     * @param int $userid Пользователь, для которого Moodle вычисляет состояние.
     * @return bool Все обязательные работы имеют подтверждение.
     */
    public static function completion(cm_info $cm, int $userid): bool {
        return self::completion_evidence($cm, $userid) === true;
    }

    /**
     * Проверяет собственный путь к speaking без проекции страницы или ссылок.
     *
     * @param cm_info $cm Элемент курса, разрешённый для проверяемого учащегося.
     * @param array $publication Зафиксированная публикация.
     * @param int $userid Субъект доступа.
     * @param int $nodeid Постоянный ID задачи.
     * @param int|null $assignmentid Точное совместное назначение либо личная работа.
     * @return bool Доступ к собственной работе в текущем авторском пути.
     */
    public static function can_access_speaking(
        cm_info $cm,
        array $publication,
        int $userid,
        int $nodeid,
        ?int $assignmentid,
    ): bool {
        if ($userid <= 0 || !is_enrolled($cm->context, $userid, 'mod/smoothlingua:submit', true)) {
            return false;
        }
        $overlay = assignments::resolve_progress($cm, $publication, $userid);
        return self::speaking_path_visible($cm, $publication, $userid, $nodeid, $assignmentid, $overlay);
    }

    /**
     * Проверяет пути говорения по общей неизменяемой проекции одного ученика и ревизии.
     *
     * @internal У вызывающей стороны уже есть проверка доступа к элементу и публикации.
     * @param cm_info $cm Элемент ученика.
     * @param array $publication Зафиксированная публикация.
     * @param int $userid Субъект.
     * @param array<int,array{nodeid:int,assignmentid:int}> $goals Точные пути по ID привязки.
     * @param array $overlay Проекция resolve_progress ученика и той же ревизии.
     * @return array<int,true> Доступные привязки.
     */
    public static function visible_speaking_paths(
        cm_info $cm,
        array $publication,
        int $userid,
        array $goals,
        array $overlay,
    ): array {
        if ($goals === [] || $userid <= 0 || !is_enrolled($cm->context, $userid, 'mod/smoothlingua:submit', true)) {
            return [];
        }
        $visible = [];
        foreach ($goals as $id => $goal) {
            if (self::speaking_path_visible($cm, $publication, $userid, $goal['nodeid'], $goal['assignmentid'], $overlay)) {
                $visible[$id] = true;
            }
        }
        return $visible;
    }

    /**
     * Проверяет путь в локальном снимке; выбор назначения меняет только этот экземпляр.
     *
     * @param cm_info $cm Допущенный элемент.
     * @param array $publication Зафиксированная публикация.
     * @param int $userid Субъект.
     * @param int $nodeid Цель.
     * @param int|null $assignmentid Точное назначение.
     * @param array $overlay Проекция ученика и ревизии.
     * @return bool Пользователь может читать свой путь.
     */
    private static function speaking_path_visible(
        cm_info $cm,
        array $publication,
        int $userid,
        int $nodeid,
        ?int $assignmentid,
        array $overlay,
    ): bool {
        $snapshot = new self($cm, $cm->context, $userid, false, false, $publication, $overlay['visible'], $overlay['scopes']);
        $id = $snapshot->nodeplacements[$nodeid] ?? null;
        if ($id === null || !isset($snapshot->visible[$id]) || isset($snapshot->answerancestors[$id])
                || $snapshot->placements[$id]['nodetype'] !== 'task' || $snapshot->placements[$id]['speaking'] !== true) {
            return false;
        }
        [$route] = $snapshot->speaking_route($id);
        $target = $route['scopeid'];
        if ($assignmentid === null) {
            return $route['assignments'] === [null] && $snapshot->can_read_placement($id);
        }
        $assignment = $snapshot->named_assignment($target, $assignmentid, $route['branchid']);
        if ($assignment === null || $assignment['branchnodeid'] !== $route['branchid']) {
            return false;
        }
        $snapshot->select_assignments([$target => $assignmentid]);
        return $snapshot->can_read_placement($id);
    }

    /**
     * Отличает отсутствие выполнения от недоступного речевого доказательства.
     *
     * @param cm_info $cm Элемент Moodle для субъекта проверки.
     * @param int $userid Субъект условия выполнения.
     * @return bool|null Подтверждённое состояние либо неизвестность.
     */
    public static function completion_evidence(cm_info $cm, int $userid): ?bool {
        if ($userid <= 0 || $cm->modname !== 'smoothlingua' || $cm->deletioninprogress || !$cm->uservisible
                || (int) $cm->get_modinfo()->get_user_id() !== $userid
                || !has_capability('mod/smoothlingua:view', $cm->context, $userid)) {
            return false;
        }
        try {
            $publication = reader::read_display_publication($cm);
            if ($publication === null) {
                return false;
            }
            $overlay = assignments::resolve_progress($cm, $publication, $userid);
            $snapshot = new self(
                $cm, $cm->context, $userid, false, false, $publication, $overlay['visible'], $overlay['scopes'],
            );
            foreach ($overlay['scopes'] as $scope) {
                if ($scope['state'] === 'error') {
                    throw new moodle_exception('temporarilyunavailable', 'mod_smoothlingua');
                }
            }
            $progress = $snapshot->lesson_progress();
            $result = lesson_progress::summarize(
                ['kind' => 'all', 'children' => $progress['graphs']],
                $progress['facts'],
            )['ready'];
            return reader::is_display_publication_current($cm, $publication['contentid']) ? $result : false;
        } catch (moodle_exception $exception) {
            if ($exception->module === 'mod_smoothlingua' && in_array(
                $exception->errorcode,
                ['lessonchanged', 'invalidcontentlink'],
                true,
            )) {
                return false;
            }
            throw $exception;
        }
    }

    /**
     * Строит тот же граф обязательств для уже определённой роли прохода.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $publication Текущая публикация.
     * @param int $userid Участник прохода.
     * @param array $assignment ID назначения, цели и прохода.
     * @param array $role Действующая позиция участника и подтверждение показа материала.
     * @param list<int>|null $speakingnodes Обязательные speaking-ноды этой роли для общих результатов.
     * @return bool|null Подтверждённая готовность либо неизвестность.
     */
    public static function pass_progress(
        cm_info $cm,
        array $publication,
        int $userid,
        array $assignment,
        array $role,
        ?array &$speakingnodes = null,
    ): ?bool {
        $snapshot = new self($cm, $cm->context, $userid, false, false, $publication, [], []);
        $keys = [];
        $role = array_replace($assignment, $role);
        $graph = $snapshot->pass_graph($role, $keys, false);
        $speech = array_column(array_filter($keys, static fn(array $key): bool => isset($key['speech'])), 'speech');
        $speakingnodes = array_column($speech, 'nodeid');
        return lesson_progress::summarize($graph, $snapshot->progress_facts($keys))['ready'];
    }

    /**
     * Строит ключ факта речевого владельца по стабильной роли и маршруту.
     *
     * @param array $route Маршрут speaking-задачи.
     * @param array|null $role Совместная роль для расчёта.
     * @return array Точный ключ локального владельца речи.
     */
    private function speech_key(array $route, ?array $role): array {
        return array_intersect_key($this->publication, ['courseid' => true, 'cmid' => true, 'lessonid' => true]) + [
            'nodeid' => $route['nodeid'],
            'userid' => $this->userid,
            'targetnodeid' => $role['targetnodeid'] ?? $route['scopeid'],
            'branchnodeid' => $role === null ? $route['branchid'] : $role['branchnodeid'],
            'ownerpath' => $route['ownerpath'],
            'assignmentid' => $role['assignmentid'] ?? null,
            'passno' => $role['passno'] ?? null,
        ];
    }

    /**
     * Проверяет равенство всех полей речевого ключа с учётом их типов.
     *
     * @param array $reply Запись владельца.
     * @param array $key Ожидаемый ключ.
     * @return bool Совпадает весь ключ.
     */
    private static function matches_speech_key(array $reply, array $key): bool {
        foreach ($key as $name => $value) {
            if (!array_key_exists($name, $reply) || $reply[$name] !== $value) {
                return false;
            }
        }
        return true;
    }

    /**
     * Определяет полномочия учебного и пробного действия в действующем контексте.
     *
     * @return string|null Режим действий или только чтение.
     */
    public function action_mode(): ?string {
        if (isguestuser($this->userid)) {
            return null;
        }
        return $this->preview ? 'preview'
            : (has_capability('mod/smoothlingua:submit', $this->context, $this->userid) ? 'learner' : null);
    }

    /**
     * Проверяет право действующего учащегося на собственные ответы.
     *
     * @return bool Учащийся может сдавать работы и активно зачислен.
     */
    private function can_export(): bool {
        return $this->action_mode() === 'learner'
            && is_enrolled($this->context, $this->userid, 'mod/smoothlingua:submit', true);
    }

    /**
     * Выдаёт новый локатор и закрепляет исходную историю допущенных владельцев листа.
     *
     * @param string $page Канонический локатор листа.
     * @return string|null Локатор действия или только чтение.
     */
    public function open_view(string $page): ?string {
        return $this->create_view($page);
    }

    /**
     * Повторно разрешает состав одной управляемой цели по живым данным Moodle.
     *
     * @param string $nonce Локатор исходной страницы.
     * @param string $page Ожидаемый лист.
     * @param int $target Цель управляемого выбора.
     * @param int $branch Запрошенная ветвь.
     * @param array<int,int> $choices Запрошенные составы по целям.
     * @return bool Точный состав и ветвь по-прежнему доступны.
     */
    public function switch_assignment_view(string $nonce, string $page, int $target, int $branch, array $choices): bool {
        manager::restart_with_write_lock(false);
        $view = $this->bound_view($nonce, $page);
        $prior = $view['assignmentchoices'] ?? [];
        $placement = $this->nodeplacements[$target] ?? 0;
        $pageid = $this->find_page(null, $page)['pageid'] ?? null;
        ksort($choices, SORT_NUMERIC);
        $other = [$target => true];
        if (!isset($choices[$target]) || array_diff_key($choices, $other) !== array_diff_key($prior, $other)
                || $placement === 0 || $this->placements[$placement]['pageid'] !== $pageid
                || $this->placements[$placement]['nodetype'] !== 'variants') {
            throw new moodle_exception('assignmentstale', 'mod_smoothlingua');
        }

        $allowed = $this->named_assignment($target, $choices[$target], $branch) !== null;
        if (!$allowed) {
            unset($choices[$target]);
            $this->withheldassignments[$target] = true;
        }
        $this->select_assignments($choices);
        if ($allowed && $prior === $choices && ($view['assignmentkey'] ?? null) === $this->page_assignment_key($page)) {
            $this->use_view($nonce, $page);
        } else {
            $this->create_view($page, $view);
        }
        return $allowed;
    }

    /**
     * Закрепляет работу этого листа и переносит только слоты точных рабочих ключей.
     *
     * @param string $page Канонический локатор листа.
     * @param array $prior Исходный просмотр при переключении одного состава.
     * @return string|null Локатор действия или только чтение.
     */
    private function create_view(string $page, array $prior = []): ?string {
        global $SESSION;

        $mode = $this->action_mode();
        if ($mode === null) {
            return null;
        }
        manager::restart_with_write_lock(false);
        $this->assert_current();
        $pageentry = $this->find_page(null, self::selector(null, $page, true));
        if ($pageentry === null) {
            throw new moodle_exception('lessonpagenotfound', 'mod_smoothlingua');
        }
        revision_format::require_supported($this->publication['renderformat']);

        $this->page_progress();
        $this->read_page_work();
        $slots = $this->view_work_slots($pageentry['pageid'], $mode, $prior);
        $now = time();
        $views = array_filter(self::session_views(), static fn(array $view): bool => $view['created'] > $now - self::VIEW_LIFETIME);
        $views = array_slice($views, -(self::VIEW_LIMIT - 1), null, true);
        $nonce = bin2hex(random_bytes(16));
        $views[$nonce] = $this->view_binding($page, $mode) + [
            'created' => $now,
            'assignmentchoices' => $this->assignmentchoices,
            'assignmentkey' => $this->page_assignment_key($page),
            'materialsecret' => $prior['materialsecret'] ?? random_bytes(32),
            'editorcontext' => $prior['editorcontext'] ?? written_response::editor_context(),
        ] + $slots;
        $SESSION->smoothlinguaviews = $views;
        $this->viewnonce = $nonce;
        $this->answeraccess = [];
        return $nonce;
    }

    /**
     * Разворачивает сохранённые черновики только в их точном назначении, проходе и ветви.
     *
     * @param int $pageid Размещение текущего листа.
     * @param string $mode Режим плеера.
     * @param array $prior Исходный просмотр или пустой набор.
     * @return array Слоты последней сдачи и временных этапов.
     */
    private function view_work_slots(int $pageid, string $mode, array $prior): array {
        $saved = $prior['assignmentstates'] ?? [];
        foreach ($prior['workkeys'] ?? [] as $owner => $key) {
            $saved[$owner][$key] = ['baseline' => $prior['baselines'][$owner], 'states' => $prior['states'][$owner] ?? []];
        }
        $baselines = $states = $keys = [];
        foreach ($this->placements as $id => $node) {
            if ($node['pageid'] !== $pageid || !$this->is_action_owner($id)) {
                continue;
            }
            $owner = $node['nodeid'];
            $context = $this->work_context($id);
            $key = implode(':', [$context['assignmentid'] ?? 0, $context['passno'] ?? 0, $context['branchnodeid'] ?? 0]);
            $keys[$owner] = $key;
            if (isset($saved[$owner][$key])) {
                $slot = $saved[$owner][$key];
                $baselines[$owner] = $slot['baseline'];
                $states[$owner] = $slot['states'];
            } else {
                $baselines[$owner] = $mode === 'learner' ? ($this->work['accepted'][$owner] ?? null) : null;
                unset($baselines[$owner]['result']);
            }
        }
        return ['baselines' => $baselines, 'states' => $states, 'workkeys' => $keys, 'assignmentstates' => $saved];
    }

    /**
     * Подтверждает принадлежность предъявленного локатора текущему актору и публикации.
     *
     * @param string $nonce Локатор действующего Moodle-просмотра.
     * @param string|null $page Ожидаемый лист при действии или подготовке фрагмента.
     */
    public function use_view(string $nonce, ?string $page = null): void {
        $view = $this->bound_view($nonce, $page);
        $choices = $view['assignmentchoices'] ?? [];
        if ($this->assignmentchoices !== [] && $this->assignmentchoices !== $choices) {
            throw new moodle_exception('assignmentstale', 'mod_smoothlingua');
        }
        $this->select_assignments($choices);
        if (($view['assignmentkey'] ?? null) !== $this->page_assignment_key($view['page'])) {
            throw new moodle_exception('lessonchanged', 'mod_smoothlingua');
        }
        $this->viewnonce = $nonce;
        $this->answeraccess = [];
    }

    /**
     * Проверяет только происхождение локатора, без разрешения сохранённых ролей и действий.
     *
     * @param string $nonce Локатор Moodle-просмотра.
     * @param string|null $page Ожидаемый лист, если он предъявлен явно.
     * @return array Сохранённая привязка страницы для последующей проверки роли.
     */
    private function bound_view(string $nonce, ?string $page): array {
        if (preg_match('/\A[0-9a-f]{32}\z/', $nonce) !== 1) {
            throw new moodle_exception('viewexpired', 'mod_smoothlingua');
        }
        $view = self::session_views()[$nonce] ?? null;
        $mode = $this->action_mode();
        if ($view === null || $view['created'] <= time() - self::VIEW_LIFETIME || $mode === null) {
            throw new moodle_exception('viewexpired', 'mod_smoothlingua');
        }
        $expected = $this->view_binding($page ?? $view['page'], $mode);
        if (array_diff_assoc($expected, array_intersect_key($view, $expected)) !== []) {
            throw new moodle_exception('lessonchanged', 'mod_smoothlingua');
        }
        return $view;
    }

    /**
     * Возвращает локатор, уже подтверждённый этим снимком.
     *
     * @return string|null Локатор открытого просмотра.
     */
    public function view_nonce(): ?string {
        return $this->viewnonce;
    }

    /** Возвращает редакторную область уже проверенного сервером просмотра. */
    private function answer_editor_context(): ?array {
        return $this->viewnonce === null ? null : (self::session_views()[$this->viewnonce]['editorcontext'] ?? null);
    }

    /**
     * Запоминает ключ навигации последней выданной проекции.
     *
     * @param string $key Хеш подготовленной навигации.
     * @param array<int,int> $choices Управляемые пары выданной страницы.
     * @param string|null $requestid Подтверждённое действие, для которого нужен исходный ключ.
     */
    public function save_navigation_key(string $key, array $choices = [], ?string $requestid = null): void {
        global $SESSION;

        if ($this->viewnonce === null) {
            return;
        }
        manager::restart_with_write_lock(false);
        $this->use_view($this->viewnonce);
        $view = & $SESSION->smoothlinguaviews[$this->viewnonce];
        if ($requestid !== null) {
            $keys = $view['navigationrequests'] ?? [];
            $keys += [$requestid => $view['navigationkey'] ?? null];
            $view['navigationrequests'] = array_slice($keys, -self::NAVIGATION_REPLAY_LIMIT, null, true);
        }
        $view['navigationkey'] = $key;
        $view['managedchoices'] = $choices;
    }

    /**
     * Возвращает исходный ключ навигации для условного обновления DOM.
     *
     * @param string|null $requestid Подтверждённый повтор действия.
     * @return string|null Ключ действующего просмотра.
     */
    public function view_navigation_key(?string $requestid = null): ?string {
        if ($this->viewnonce === null) {
            return null;
        }
        $view = self::session_views()[$this->viewnonce];
        if ($requestid !== null && array_key_exists($requestid, $view['navigationrequests'] ?? [])) {
            return $view['navigationrequests'][$requestid];
        }
        return $view['navigationkey'] ?? null;
    }

    /**
     * Проецирует текущую страницу для согласования результата уже принятой команды.
     *
     * @param array $request Проверенная форма принятой команды.
     * @return array|null Допущенная проекция страницы.
     */
    public function action_page(array $request): ?array {
        $this->check_scope($request, true);
        $managed = array_column($request['managedchoices'], 'branchid', 'blockid');
        $managed += self::session_views()[$this->viewnonce]['managedchoices'] ?? [];
        $this->actiondisplaychoices = [];
        foreach ($request['freechoices'] as $choice) {
            $this->actiondisplaychoices[$this->nodeplacements[$choice['blockid']]] = $this->nodeplacements[$choice['branchid']];
        }
        return $this->page(null, $request['page'], $managed);
    }

    /**
     * Читает одну карточку для локального выбора, сохраняя исходный просмотр и навигацию.
     *
     * @param array $request Проверенные координаты и выбранные пары управления и свободных вкладок.
     * @return array Проекция страницы с единственным корнем запрошенного владельца.
     */
    public function work_variant_page(array $request): array {
        $this->use_view($request['viewnonce'], $request['page']);
        if (isset($request['assignment'])
                && page_view::parse_request(['assignment' => $request['assignment']])['assignments'] !== $this->assignmentchoices) {
            throw new moodle_exception('assignmentstale', 'mod_smoothlingua');
        }
        $scope = $this->owner_binding($request['ownerid']);
        [$owner, $page, $view] = $this->confirmed_work_page($request, $scope);
        [$choices, $guards] = $this->action_choices($owner, $request);
        $this->require_owner_path($owner, $choices);
        $this->workvariantowner = $owner;
        $this->displaychoices = $choices;
        $this->actiondisplaychoices = array_diff_key($choices, $guards);

        $requested = array_column($request['managedchoices'], 'branchid', 'blockid');
        $managed = $view['managedchoices'] ?? $requested;
        if (array_diff_assoc($requested, $managed) !== []) {
            throw new moodle_exception('assignmentstale', 'mod_smoothlingua');
        }
        $initial = self::empty_page_selection();
        $this->select_subtree($owner, $managed, false, $initial, singlepath: true);
        $this->read_speaking($initial['placements'], 'page');
        $this->read_page_work($initial['placements']);
        $state = $this->display_work_state($owner, $choices);
        $this->incompleteworkowner = $this->needs_work_choice($owner, $choices, $state['stepid'], $state['finalized'])
            ? $owner : null;

        $selection = self::empty_page_selection();
        $this->select_subtree($owner, $managed, true, $selection, singlepath: true);
        $projection = $this->project($selection, 'page');
        $exportlesson = array_key_exists('managedchoices', $view) && $this->can_export();
        if ($exportlesson) {
            $topology = $this->page_selection($this->roots[$page['pageid']] ?? [], $managed, false, exactmanaged: true);
            $projection['exportmenus'] = $this->export_menu_flags($topology, $projection);
        }
        $nodes = $this->project_roots([$owner], $projection);
        $this->assert_current();
        $ancestors = [];
        for ($parent = $this->placements[$owner]['parentplacementid']; $parent !== null; $parent = $node['parentplacementid']) {
            $node = $this->placements[$parent];
            $ancestors[] = $node['nodetype'];
        }
        unset($page['pageid']);
        return $page + [
            'nodes' => $nodes, 'selectedchoices' => $managed,
            'viewkeys' => $selection['viewkeys'] + array_column($request['managedchoices'], 'viewkey', 'blockid'),
            'viewnonce' => $this->viewnonce, 'assignmentchoices' => $this->assignmentchoices, 'required' => true, 'completed' => $nodes[0]['completed'] ?? false,
            'ownerancestors' => array_reverse($ancestors),
            'exportlesson' => $exportlesson,
        ];
    }

    /**
     * Определяет, осталась ли обязательная развилка на пути занятия или его текущего шага.
     *
     * @param int $owner Размещение владельца.
     * @param array<int,int> $choices Выбранные пары размещений.
     * @param int|null $stepid Стабильный ID активного шага.
     * @param bool $finalized Проверка уже завершённого пути целиком.
     * @return bool Для определения области действия нужен ещё один выбор.
     */
    private function needs_work_choice(int $owner, array $choices, ?int $stepid, bool $finalized): bool {
        $targets = $this->ownersteps[$owner] ?? [];
        foreach ($this->ownerwidgets[$owner] ?? [] as $id) {
            if ($finalized || $this->response_scope($id)['stepid'] === $stepid) {
                $targets[] = $id;
            }
        }
        foreach ($targets as $id) {
            $path = $this->branchpaths[$id];
            if (isset($this->visible[$id]) && self::compatible_paths($path, $choices) && array_diff_assoc($path, $choices) !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * Читает зарегистрированные просмотры текущей Moodle-сессии.
     *
     * @return array<string,array> Просмотры по случайному локатору.
     */
    private static function session_views(): array {
        global $SESSION;
        return $SESSION->smoothlinguaviews ?? [];
    }

    /**
     * Формирует привязку просмотра из проверенной активности и текущего актора.
     *
     * @param string $page Канонический локатор листа.
     * @param string $mode Эффективный режим действия.
     * @return array Привязка просмотра.
     */
    private function view_binding(string $page, string $mode): array {
        return array_intersect_key($this->publication, array_flip(['cmid', 'lessonid', 'contentid'])) + [
            'userid' => $this->userid,
            'mode' => $mode,
            'page' => $page,
        ];
    }

    /**
     * Фиксирует применимые строки назначения для конкретного листа.
     *
     * @param string $page Локатор листа.
     * @return string Хеш действующих рабочих ключей.
     */
    private function page_assignment_key(string $page): string {
        $pageid = $this->find_page(null, $page)['pageid'] ?? null;
        $identity = [];
        foreach ($this->scopes as $nodeid => $scope) {
            if ($this->placements[$this->nodeplacements[$nodeid]]['pageid'] === $pageid && $scope['state'] === 'assigned') {
                $identity[$nodeid] = self::assignment_identity($scope, null);
            }
        }
        return hash('sha256', serialize([$this->assignmentchoices, $identity]));
    }

    /**
     * Подтверждает допуск к стабильному владельцу до поиска принятого повтора.
     *
     * @param int $ownerid Постоянный ID владельца из команды.
     * @param string|null $viewnonce Предъявленный локатор для проверки временного допуска охватывающего шага.
     * @return array Серверная привязка без эталонов или данных просмотра.
     */
    public function submission_owner(int $ownerid, ?string $viewnonce = null): array {
        if ($viewnonce !== null) {
            $this->use_view($viewnonce);
        }
        $binding = $this->owner_binding($ownerid);
        $owner = $this->nodeplacements[$ownerid];
        if ($this->controlled_step_ancestors($owner) !== [] && !$this->can_resume_owner($owner, $viewnonce)) {
            throw new moodle_exception('accessdenied', 'mod_smoothlingua');
        }
        return $binding;
    }

    /**
     * Устанавливает стабильные координаты владельца с учётом Moodle и назначения.
     *
     * @param int $ownerid Постоянный ID владельца.
     * @return array Серверная привязка, требующая проверки охватывающих шагов для реального действия.
     */
    private function owner_binding(int $ownerid): array {
        $mode = $this->action_mode();
        $owner = $this->nodeplacements[$ownerid] ?? null;
        if ($mode === null || $owner === null || !$this->is_action_owner($owner)) {
            throw new moodle_exception('accessdenied', 'mod_smoothlingua');
        }
        $this->assert_current();
        return $this->replay_binding($ownerid) + ['assignment' => $this->work_context($owner)];
    }

    /**
     * Связывает повтор с текущим уроком и автором до проверки сохранённого результата.
     *
     * @param int $ownerid Владелец запрошенной попытки.
     * @return array Текущая область доступа без права записи в прежнюю роль.
     */
    public function replay_binding(int $ownerid): array {
        return array_intersect_key($this->publication, array_flip([
            'courseid', 'cmid', 'instanceid', 'contextid', 'lessonid', 'contentid', 'contentversion', 'sourcekey',
        ])) + [
            'ownerid' => $ownerid,
            'userid' => $this->userid,
            'mode' => $this->action_mode(),
            'refreshurl' => (new \moodle_url('/mod/smoothlingua/view.php', ['id' => $this->cm->id]))->out(false),
        ];
    }

    /**
     * Читает исходную связку уже принятой работы после разрешения истории.
     *
     * @param int $attemptid ID попытки.
     * @return array|null Историческая связка, личный контекст или отказ.
     */
    public function replay_context(int $attemptid): ?array {
        return work::read_history_attempt($this->cm, $this->userid, $attemptid, details: false)['context'] ?? null;
    }

    /**
     * Сверяет последнюю принятую попытку точного ключа с baseline формы.
     *
     * @param array $owner Серверный контекст работы.
     * @param int|null $expected ID последней сдачи на момент подготовки формы.
     */
    public function require_baseline(array $owner, ?int $expected): void {
        $latest = work::latest_id($this->cm, $owner['lessonid'], $this->userid, $owner['ownerid'], $owner['assignment']);
        if ($latest !== $expected) {
            throw new moodle_exception('workchanged', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет нужный лист и учебный режим перед операцией над учебной целью.
     *
     * @param string $page Канонический локатор листа.
     * @param int $nodeid Постоянная цель назначения.
     * @return array Координаты урока и субъекта операции.
     */
    public function assignment_binding(string $page, int $nodeid): array {
        $id = $this->nodeplacements[$nodeid] ?? 0;
        $pageid = $this->find_page(null, self::selector(null, $page, true))['pageid'] ?? 0;
        if ($this->action_mode() !== 'learner' || !isset($this->visible[$id], $this->scopes[$nodeid])
                || isset($this->answerancestors[$id]) || $this->placements[$id]['pageid'] !== $pageid
                || !$this->can_read_placement($id) || !is_enrolled($this->context, $this->userid, 'mod/smoothlingua:submit', true)) {
            throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
        }
        $this->assert_current();
        return $this->replay_binding($nodeid);
    }

    /**
     * Подтверждает предъявленное доказательство показа ветви под блокировками записи.
     *
     * @param string $viewnonce Локатор выданного Moodle-просмотра.
     * @param string $page Локатор листа, на котором ветвь выдана.
     * @param int $nodeid Постоянный ID цели.
     * @param int $assignmentid Ожидаемый ID назначения.
     * @param int $passno Ожидаемый проход.
     * @param string $marker Маркер показанной ветви.
     * @return array Серверный контекст обновления.
     */
    public function material_view_context(
        string $viewnonce,
        string $page,
        int $nodeid,
        int $assignmentid,
        int $passno,
        string $marker,
    ): array {
        $this->use_view($viewnonce, $page);
        $this->assignment_binding($page, $nodeid);
        $assignment = assignment_context::require_current(
            $this->cm, $this->publication, $nodeid, $this->userid, $assignmentid, $passno,
        );
        $selected = $this->selected_assignment($nodeid, $assignment['branchnodeid']);
        $branch = $this->nodeplacements[$assignment['branchnodeid'] ?? 0] ?? 0;
        if ($selected === null || $selected['assignmentid'] !== $assignmentid || !$this->can_mark_material($branch)
                || !hash_equals($this->material_marker($assignment), $marker)) {
            throw new moodle_exception('assignmentstale', 'mod_smoothlingua');
        }
        return $assignment;
    }

    /**
     * Проверяет, что выбранная ветвь содержит только материалы и действительно допущена.
     *
     * @param int $branch Размещение ветви.
     * @return bool Просмотр может быть самостоятельным доказательством.
     */
    private function can_mark_material(int $branch): bool {
        return isset($this->placements[$branch]) && $this->placements[$branch]['nodetype'] === 'variant'
            && !isset($this->authoredwork[$branch]) && $this->can_read_placement($branch);
    }

    /**
     * Подписывает выдачу данными Moodle-просмотра и конкретного рабочего контекста.
     *
     * @param array $assignment Контекст показанного текущего прохода.
     * @return string Маркер для POST той же ветви.
     */
    private function material_marker(array $assignment): string {
        $view = self::session_views()[$this->viewnonce];
        $proof = [
            $this->userid, $this->publication['cmid'], $this->publication['contentid'], $view['page'],
            $assignment['targetnodeid'], $assignment['assignmentid'], $assignment['passno'], $assignment['branchnodeid'],
        ];
        return substr(hash_hmac('sha256', serialize($proof), $view['materialsecret']), 0, 32);
    }

    /**
     * Возвращает серверные данные действующего контекста для записи принятой работы.
     *
     * @param array $owner Рабочая область формы, повторно проверенная под блокировками.
     * @return array Контекст совместного доказательства или пустой ключ личной работы.
     */
    public function current_assignment(array $owner): array {
        if ($owner['assignment'] === []) {
            return [];
        }
        return assignment_context::require_current(
            $this->cm,
            $this->publication,
            $owner['ownerid'],
            $this->userid,
            $owner['assignment']['assignmentid'],
            $owner['assignment']['passno'],
        );
    }

    /**
     * Пересчитывает готовность личного прохода по уже принятым результатам в текущей транзакции.
     *
     * @param array $assignment Проверенный рабочий контекст прохода.
     * @return bool|null Подтверждённая готовность.
     */
    public function accepted_pass(array $assignment): ?bool {
        return self::pass_progress(
            $this->cm, $this->publication, $this->userid, $assignment,
            ['branchnodeid' => $assignment['branchnodeid'], 'materialviewed' => false],
        );
    }

    /**
     * Проверяет охватывающие шаги действующего просмотра или подтверждённой учебной истории.
     *
     * @param int $owner Размещение владельца.
     * @param string|null $viewnonce Предъявленный локатор просмотра.
     * @return bool Владелец доступен по текущему контексту.
     */
    private function can_resume_owner(int $owner, ?string $viewnonce): bool {
        $prior = $this->viewnonce;
        $nonce = $viewnonce ?? $prior;
        $this->viewnonce = null;
        try {
            if ($nonce !== null) {
                try {
                    $this->use_view($nonce);
                    if (!$this->inside_view_page($owner)) {
                        $this->viewnonce = null;
                    }
                } catch (moodle_exception $exception) {
                    if ($exception->module !== 'mod_smoothlingua'
                            || !in_array($exception->errorcode, ['viewexpired', 'lessonchanged'], true)) {
                        throw $exception;
                    }
                }
            }
            return $this->can_read_placement($owner, $this->branchpaths[$owner]);
        } finally {
            $this->viewnonce = $prior;
        }
    }

    /**
     * Сверяет текущий просмотр, путь и работу до обращения к эталонам.
     *
     * @param array $request Команда после структурной валидации.
     * @param bool $replay Сверить текущую область уже принятой команды без вычисления.
     * @return array Допущенные виджеты и шаги, состояние владельца и зафиксированный источник.
     */
    public function check_scope(array $request, bool $replay = false): array {
        $this->use_view($request['viewnonce'], $request['page']);
        $scope = $this->owner_binding($request['ownerid']);
        foreach (['assignmentid', 'passno'] as $field) {
            if (($request[$field] ?? null) !== ($scope['assignment'][$field] ?? null)) {
                throw new moodle_exception('assignmentstale', 'mod_smoothlingua');
            }
        }
        [$owner, $page, $view] = $this->confirmed_work_page($request, $scope);
        $scope += $this->action_topology($owner, $request);
        [$statekey, $state] = $this->find_work_state($view, $owner, $scope['route'], $scope['steps']);
        if (!$replay) {
            $this->require_action_state($request, $state, $scope['mode']);
        }
        $widgets = $this->action_widgets($scope['widgets'], $request, $replay);
        $this->assert_current();
        return array_replace($scope, ['widgets' => $widgets]) + [
            'editorcontext' => $this->answer_editor_context(),
            'publication' => $this->publication, 'state' => $state, 'statekey' => $statekey,
            'page' => $page['locator'], 'pageid' => $page['pageid'], 'stepid' => $request['stepid'] ?? null,
            'viewnonce' => $this->viewnonce, 'workversion' => $request['workversion'],
        ];
    }

    /**
     * Сверяет закреплённый просмотр и лист с действующим владельцем.
     *
     * @param array $request Проверенные параметры запроса.
     * @param array $scope Установленный сервером допуск владельца.
     * @return array Размещение владельца, лист и действующий просмотр.
     */
    private function confirmed_work_page(array $request, array $scope): array {
        revision_format::require_supported($this->publication['renderformat']);
        $this->use_view($request['viewnonce'], $request['page']);
        if ($request['contentid'] !== $scope['contentid']) {
            throw new moodle_exception('lessonchanged', 'mod_smoothlingua');
        }

        $owner = $this->nodeplacements[$scope['ownerid']];
        $page = $this->find_page(null, $request['page']);
        if ($page === null || $page['pageid'] !== $this->placements[$owner]['pageid']) {
            throw new moodle_exception('accessdenied', 'mod_smoothlingua');
        }
        $view = self::session_views()[$this->viewnonce];
        if (!array_key_exists($scope['ownerid'], $view['baselines'])) {
            throw new moodle_exception('lessonchanged', 'mod_smoothlingua');
        }
        return [$owner, $page, $view];
    }

    /**
     * Сохраняет подтверждённый переход при всё ещё действующих версии и просмотре.
     *
     * @param array $request Первоначальная команда.
     * @param array $state Результат перехода, рассчитанный сценарием действий.
     */
    public function save_work_state(array $request, array $state): void {
        global $SESSION;

        manager::restart_with_write_lock(false);
        $scope = $this->check_scope($request, true);
        if ($scope['state']['workversion'] !== $request['workversion']) {
            throw new moodle_exception('workchanged', 'mod_smoothlingua');
        }
        $state['guards'] = $scope['guards'] + ($scope['state']['guards'] ?? []);
        // Сброс шага удаляет его доказательство, сохраняя выбор ветви этого состояния.
        $state['routing'] = $scope['route'];
        $view = & $SESSION->smoothlinguaviews[$this->viewnonce];
        $view['states'][$scope['ownerid']][$scope['statekey']] = $state;

        // Writer меняет оба ID только после новой итоговой записи. Уже открытые маршруты сохраняют свою исходную сдачу.
        $attemptid = $state['attemptid'];
        if ($scope['mode'] === 'learner' && $state['finalized'] && is_int($attemptid) && $attemptid > 0
                && $attemptid === $state['baselineattemptid'] && $attemptid !== $scope['state']['baselineattemptid']) {
            $steps = [];
            foreach ($state['steps'] as $step) {
                $steps[] = ['stepid' => $step['sourceid'], 'route' => $step['route']];
            }
            $view['baselines'][$scope['ownerid']] = [
                'attemptid' => $attemptid,
                'steps' => ['route' => $state['route'], 'steps' => $steps],
            ];
        }
        $this->answeraccess = [];
    }

    /**
     * Собирает точные маршруты владельца и активной области с узлами в авторском порядке.
     *
     * @param int $owner Размещение владельца.
     * @param array $request Структурно проверенная команда.
     * @return array Топология, ещё без отображаемых значений.
     */
    private function action_topology(int $owner, array $request): array {
        [$choices, $guards] = $this->action_choices($owner, $request);
        $this->require_owner_path($owner, $choices);
        $ownerpath = $this->branchpaths[$owner];
        $routed = $ownerpath;
        $steps = $this->action_steps($owner, $choices, $routed);
        $stepid = $request['stepid'] ?? null;
        if ($stepid !== null && !in_array($stepid, array_column($steps, 'stepid'), true)) {
            throw new moodle_exception('accessdenied', 'mod_smoothlingua');
        }
        $widgets = [];
        if ($stepid !== null || $this->placements[$owner]['stepped'] !== true) {
            foreach ($this->ownerwidgets[$owner] ?? [] as $id) {
                $response = $this->response_scope($id);
                if ($response['stepid'] === $stepid && $this->include_action_placement($id, $choices, $routed)) {
                    $widgets[] = $id;
                }
            }
        }
        return [
            'ownerroute' => $this->source_route($ownerpath), 'route' => $this->source_route($routed + $choices),
            'steps' => $steps, 'widgets' => $widgets, 'guards' => $guards,
            'ownertype' => $this->placements[$owner]['nodetype'], 'stepped' => $this->placements[$owner]['stepped'] === true,
        ];
    }

    /**
     * Требует все пары предков и доступ к каждому охватывающему шагу владельца.
     *
     * @param int $owner Размещение владельца.
     * @param array<int,int> $choices Подтверждённые выбранные пары.
     */
    private function require_owner_path(int $owner, array $choices): void {
        if (array_diff_assoc($this->branchpaths[$owner], $choices) !== [] || !$this->can_read_placement($owner, $choices)) {
            throw new moodle_exception('accessdenied', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет реальные пары вариантов, видимость и подтверждённый управляемый ключ.
     *
     * @param int $owner Размещение владельца.
     * @param array $request Структурно проверенная команда.
     * @return array Нормализованные пары размещений и действующие ключи.
     */
    private function action_choices(int $owner, array $request): array {
        $choices = [];
        $guards = [];
        foreach (array_merge($request['managedchoices'], $request['freechoices']) as $choice) {
            [$block, $branch] = $this->branch_choice_placements($owner, $choice);
            if (isset($choices[$block])) {
                throw new moodle_exception('accessdenied', 'mod_smoothlingua');
            }
            $choices[$block] = $branch;
            if (isset($choice['viewkey'])) {
                $guards[$block] = [$choice['branchid'], $choice['viewkey']];
            }
        }
        foreach (array_keys($choices) as $block) {
            if (array_diff_assoc($this->branchpaths[$block], $choices) !== []) {
                throw new moodle_exception('accessdenied', 'mod_smoothlingua');
            }
        }
        return [$choices, $guards];
    }

    /**
     * Разрешает видимую пару вариантов из предков или собственной области владельца.
     *
     * @param int $owner Размещение владельца.
     * @param array $choice Пара постоянных ID и управляемый ключ при его наличии.
     * @return array{int,int} Размещения блока и его ветви.
     */
    private function branch_choice_placements(int $owner, array $choice): array {
        $block = $this->nodeplacements[$choice['blockid']] ?? 0;
        $branch = $this->nodeplacements[$choice['branchid']] ?? 0;
        if (!isset($this->visible[$block], $this->visible[$branch]) || isset($this->answerancestors[$block])
                || $this->placements[$block]['nodetype'] !== 'variants' || $this->placements[$branch]['nodetype'] !== 'variant'
                || $this->placements[$branch]['parentplacementid'] !== $block
                || (!isset($this->branchpaths[$owner][$block]) && ($this->tasks[$block] ?? null) !== $owner)) {
            throw new moodle_exception('accessdenied', 'mod_smoothlingua');
        }
        $this->require_branch_choice($block, $choice);
        return [$block, $branch];
    }

    /**
     * Подтверждает режим выбора ветви и ключ актуального назначения.
     *
     * @param int $block Размещение блока.
     * @param array $choice Пара управления или локального выбора.
     */
    private function require_branch_choice(int $block, array $choice): void {
        $decision = $this->scope($block);
        $managed = array_key_exists('viewkey', $choice);
        if ($managed === self::is_free_scope($decision['state']) || !in_array($choice['branchid'], $decision['branches'], true)) {
            throw new moodle_exception('accessdenied', 'mod_smoothlingua');
        }
        if ($managed && ($decision['state'] !== 'assigned' || $decision['assignments'] === []
                || !hash_equals($this->variant_viewkey($block, $decision, $choice['branchid']), $choice['viewkey']))) {
            throw new moodle_exception('lessonchanged', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет, входит ли размещение в выбранную область, и отмечает необходимые пары.
     *
     * @param int $id Размещение шага или виджета.
     * @param array<int,int> $choices Подтверждённые выбранные пары.
     * @param array<int,int> $routed Пары, определяющие текущую область.
     * @return bool Размещение участвует в действии.
     */
    private function include_action_placement(int $id, array $choices, array &$routed): bool {
        $path = $this->branchpaths[$id];
        if (!isset($this->visible[$id]) || !self::compatible_paths($path, $choices)) {
            return false;
        }
        if (array_diff_assoc($path, $choices) !== []) {
            throw new moodle_exception('accessdenied', 'mod_smoothlingua');
        }
        $routed += $path;
        return true;
    }

    /**
     * Возвращает видимые шаги выбранного маршрута вместе с признаком авторского ключа.
     *
     * @param int $owner Размещение пошагового владельца.
     * @param array<int,int> $choices Проверенные пары.
     * @param array<int,int> $routed Пары текущей области.
     * @return list<array> Шаги в авторском порядке.
     */
    private function action_steps(int $owner, array $choices, array &$routed): array {
        $steps = [];
        foreach ($this->ownersteps[$owner] ?? [] as $id) {
            if (!$this->include_action_placement($id, $choices, $routed)) {
                continue;
            }
            $node = $this->placements[$id];
            $steps[] = ['stepid' => $node['nodeid'], 'sourceid' => $node['sourceid'], 'hasanswers' => $this->step_has_answers($id, $choices)];
        }
        return $steps;
    }

    /**
     * Находит авторский ключ именно этого шага и маршрута.
     *
     * @param int $step Размещение шага.
     * @param array<int,int> $choices Подтверждённый путь.
     * @return bool На шаге есть доступный для открытия ключ.
     */
    private function step_has_answers(int $step, array $choices): bool {
        foreach ($this->answerancestors as $id => $answer) {
            if ($id === $answer && ($this->steps[$id] ?? null) === $step && isset($this->visible[$id])
                    && array_diff_assoc($this->branchpaths[$id], $choices) === []) {
                return true;
            }
        }
        return false;
    }

    /**
     * Читает структуру только допущенных полей для нового действия.
     *
     * @param list<int> $placements Виджеты текущей области.
     * @param array $request Проверенная форма команды.
     * @param bool $replay Повтор без чтения содержимого.
     * @return list<array> Серверные адреса и доступная структура полей.
     */
    private function action_widgets(array $placements, array $request, bool $replay): array {
        $evaluate = !$replay && in_array($request['operation'], ['check', 'submit'], true);
        $data = $evaluate ? reader::read_display_data($this->publication, $placements, $this->publication['contextid']) : [];
        $result = [];
        foreach ($placements as $id) {
            $widget = $this->placements[$id];
            $widget += $this->response_scope($id);
            $widget['displaydata'] = $data[$id] ?? null;
            $result[] = $widget;
        }
        return $result;
    }

    /**
     * Сверяет действующий активный шаг, версию и исходную итоговую сдачу.
     *
     * @param array $request Структурно проверенная команда.
     * @param array $state Рабочее состояние просмотра.
     * @param string $mode Серверный режим проверки.
     */
    private function require_action_state(array $request, array $state, string $mode): void {
        if ($state['workversion'] !== $request['workversion']) {
            throw new moodle_exception('workchanged', 'mod_smoothlingua');
        }
        if (isset($request['stepid']) && $request['stepid'] !== $state['stepid']) {
            throw new moodle_exception('accessdenied', 'mod_smoothlingua');
        }
        if ($mode === 'learner') {
            $ownerid = $request['ownerid'];
            $context = $this->work_context($this->nodeplacements[$ownerid]);
            $latest = work::latest_id($this->cm, $this->publication['lessonid'], $this->userid, $ownerid, $context);
            if ($latest !== $state['baselineattemptid']) {
                throw new moodle_exception('workchanged', 'mod_smoothlingua');
            }
        }
    }

    /**
     * Восстанавливает изолированное состояние для маршрута или выдаёт его исходную проекцию.
     *
     * @param array $view Действующий просмотр из Moodle-сессии.
     * @param int $owner Размещение владельца.
     * @param list<array> $route Точные авторские пары рассматриваемой области.
     * @param list<array> $steps Подходящие шаги в исходном порядке.
     * @return array Ключ состояния и сама проекция.
     */
    private function find_work_state(array $view, int $owner, array $route, array $steps): array {
        $ownerid = $this->placements[$owner]['nodeid'];
        $key = hash('sha256', serialize($route));
        $states = $view['states'][$ownerid] ?? [];
        $choices = self::route_map($route);
        $known = $states[$key] ?? null;
        if ($known !== null && $this->work_state_matches($known, $choices)) {
            return [$key, $known];
        }
        if ($this->placements[$owner]['stepped'] === true) {
            foreach ($states as $statekey => $state) {
                if ($this->work_state_matches($state, $choices)) {
                    return [$statekey, $state];
                }
            }
        }
        return [$key, $this->initial_work_state($view['baselines'][$ownerid] ?? null, $owner, $route, $steps)];
    }

    /**
     * Выводит начальное состояние из истории, закреплённой при выдаче просмотра.
     *
     * @param array|null $baseline Принятая итоговая работа на момент выдачи.
     * @param int $owner Размещение владельца.
     * @param list<array> $route Точные авторские пары области.
     * @param list<array> $steps Подходящие шаги в авторском порядке.
     * @return array Исходное состояние рабочей карточки.
     */
    private function initial_work_state(?array $baseline, int $owner, array $route, array $steps): array {
        $saved = $baseline['steps'] ?? null;
        $matched = $baseline !== null && $this->baseline_matches($saved, $owner, $route);
        $accepted = $matched ? $this->historical_step_states($saved, $steps) : [];
        return [
            'baselineattemptid' => $baseline['attemptid'] ?? null, 'workversion' => 0,
            'stepid' => $matched ? null : ($steps[0]['stepid'] ?? null), 'steps' => $accepted,
            'finalized' => $matched, 'reset' => false, 'route' => $matched ? ($saved['route'] ?? $route) : $route,
            'requests' => [], 'attemptid' => $matched ? $baseline['attemptid'] : null,
            'actions' => [$matched ? 'redo' : ($steps === [] ? 'submit' : 'check')], 'outcome' => null, 'responses' => [],
        ];
    }

    /**
     * Проверяет применимость итоговой работы к выбранному авторскому маршруту.
     *
     * @param array|null $saved Маршрут и шаги итоговой работы, если доказательства сохранены.
     * @param int $owner Размещение владельца.
     * @param list<array> $route Авторские пары текущего пути владельца.
     * @return bool Итоговая работа применима к этому пути.
     */
    private function baseline_matches(?array $saved, int $owner, array $route): bool {
        if ($saved === null) {
            return $this->placements[$owner]['stepped'] !== true && $route === $this->source_route($this->branchpaths[$owner]);
        }
        return self::compatible_paths(self::route_map($saved['route']), self::route_map($route));
    }

    /**
     * Проверяет выбранный маршрут и актуальность назначений временного состояния.
     *
     * @param array $state Состояние из Moodle-сессии.
     * @param array<string,string> $choices Ветви по исходному ID блока с префиксом.
     * @return bool Состояние применимо к выбранному пути.
     */
    private function work_state_matches(array $state, array $choices): bool {
        return self::compatible_paths(self::route_map($state['routing'] ?? $state['route']), $choices)
            && $this->current_guards($state);
    }

    /**
     * Связывает принятые исторические шаги только с действующими исходными ID.
     *
     * @param array|null $saved Подтверждённый сохранённый маршрут.
     * @param list<array> $steps Текущие шаги выбранной области.
     * @return array<int,array> Допущенные исторические доказательства по текущим ID.
     */
    private function historical_step_states(?array $saved, array $steps): array {
        $current = array_column($steps, 'stepid', 'sourceid');
        $result = [];
        foreach ($saved['steps'] ?? [] as $step) {
            if (isset($current[$step['stepid']])) {
                $result[$current[$step['stepid']]] = $step;
            }
        }
        return $result;
    }

    /**
     * Проверяет, что назначения временного результата всё ещё подтверждают его путь.
     *
     * @param array $state Состояние из Moodle-сессии.
     * @return bool Все управляемые ключи те же и видимость сохраняется.
     */
    private function current_guards(array $state): bool {
        foreach ($state['guards'] ?? [] as $block => [$branchid, $viewkey]) {
            $branch = $this->nodeplacements[$branchid] ?? 0;
            if (!isset($this->visible[$block], $this->visible[$branch])) {
                return false;
            }
            $decision = $this->scope($block);
            if ($decision['state'] !== 'assigned' || !hash_equals($this->variant_viewkey($block, $decision, $branchid), $viewkey)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Переводит размещения в переносимые исходные адреса.
     *
     * @param array<int,int> $path Подтверждённые пары размещений.
     * @return list<array{blockid:string,branchid:string}> Пары в авторском порядке.
     */
    private function source_route(array $path): array {
        $route = [];
        foreach (array_intersect_key($this->placements, $path) as $block => $node) {
            $route[] = ['blockid' => $node['sourceid'], 'branchid' => $this->placements[$path[$block]]['sourceid']];
        }
        return $route;
    }

    /**
     * Индексирует исходные пары, сохраняя различие PHP-чисел и авторских строк.
     *
     * @param list<array> $route Авторские адреса.
     * @return array<string,string> Ветви по исходному ID блока с префиксом.
     */
    private static function route_map(array $route): array {
        $result = [];
        foreach ($route as $choice) {
            $result['id:' . $choice['blockid']] = $choice['branchid'];
        }
        return $result;
    }

    /**
     * Сравнивает все общие пары путей.
     *
     * @param array $left Первый путь.
     * @param array $right Второй путь.
     * @return bool Пути не противоречат друг другу.
     */
    private static function compatible_paths(array $left, array $right): bool {
        foreach (array_intersect_key($left, $right) as $block => $branch) {
            if ($right[$block] !== $branch) {
                return false;
            }
        }
        return true;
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
        $result = [];
        $summaries = $this->page_progress();
        foreach ($this->publication['pages'] as $page) {
            $entry = $summaries[$page['pageid']] ?? null;
            if ($entry['visible'] ?? false) {
                unset($page['pageid']);
                $result[] = $page + ['required' => $entry['required'], 'completed' => $entry['required'] && $entry['ready'] === true];
            }
        }
        return $result;
    }

    /**
     * Возвращает те же доступные страницы без чтения работ, в том числе для соседнего урока.
     *
     * @return list<array{sourceid:string,locator:string,title:?string,sortindex:int}>
     */
    public function visible_pages(): array {
        return array_map(
            static fn(array $page): array => array_diff_key($page, ['pageid' => true]),
            $this->visible_page_records(),
        );
    }

    /** Выбирает записи страниц с внутренними размещениями по тому же допуску. */
    private function visible_page_records(): array {
        return array_values(array_filter(
            $this->publication['pages'],
            fn(array $page): bool => $this->page_is_visible($page['pageid']),
        ));
    }

    /**
     * Возвращает взвешенную сводку урока для его текущего субъекта.
     *
     * @return array{known:bool,requiredwork:int,completedwork:int,requiredpages:int,completedpages:int,
     *     firstsubmitted:?int,lastsubmitted:?int,finishedsubmitted:?int}
     */
    public function statistics(): array {
        $result = [
            'known' => !$this->preview && !isguestuser($this->userid),
            'requiredwork' => 0, 'completedwork' => 0, 'requiredpages' => 0, 'completedpages' => 0,
            'firstsubmitted' => null, 'lastsubmitted' => null, 'finishedsubmitted' => null,
        ];
        if (!$result['known']) {
            return $result;
        }
        $finished = 0;
        foreach ($this->page_progress() as $page) {
            $result['known'] = $result['known'] && $page['known'];
            if (!$page['visible']) {
                continue;
            }
            $required = count($page['work']);
            $completed = count(array_filter($page['work']));
            if ($required > 0) {
                $result['requiredwork'] += $required;
                $result['completedwork'] += $completed;
                $result['requiredpages']++;
                $result['completedpages'] += (int) ($page['known'] && $completed === $required);
                $current = end($page['intervals']);
                if ($current !== false && $current['until'] === null) {
                    $finished = max($finished, $current['from'][0]);
                }
            }
            if ($page['first'] !== null) {
                $result['firstsubmitted'] = min($result['firstsubmitted'] ?? $page['first'], $page['first']);
                $result['lastsubmitted'] = max($result['lastsubmitted'] ?? 0, $page['latest'][0]);
            }
        }
        if ($result['known'] && $result['requiredwork'] > 0 && $result['requiredwork'] === $result['completedwork']
                && $finished > 0 && $result['firstsubmitted'] !== null && $finished >= $result['firstsubmitted']) {
            $result['finishedsubmitted'] = $finished;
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

        if ($this->viewnonce !== null) {
            $this->use_view($this->viewnonce, $page['locator']);
        }
        $roots = $this->roots[$page['pageid']] ?? [];
        $initial = $this->page_selection($roots, $choices, false);
        $summary = $this->page_summary($page);
        $this->read_speaking($initial['placements'], 'page');
        $this->read_page_work();
        if ($summary === null) {
            throw new moodle_exception('lessonpagenotfound', 'mod_smoothlingua');
        }
        $this->displaychoices = array_replace($this->actiondisplaychoices, $this->placement_choices($initial['selected']));
        $selection = $this->page_selection($roots, $choices, true);
        $projection = $this->project($selection, 'page');
        $exportlesson = $this->viewnonce !== null && $this->can_export();
        if ($exportlesson) {
            $topology = $selection['selected'] === $initial['selected'] ? $initial
                : $this->page_selection($roots, $selection['selected'], false, exactmanaged: true);
            $projection['exportmenus'] = $this->export_menu_flags($topology, $projection);
        }
        return $summary + [
            'nodes' => $this->project_roots($roots, $projection),
            'selectedchoices' => $selection['selected'],
            'assignmentchoices' => $this->assignmentchoices,
            'staleassignment' => $this->withheldassignments !== [],
            'viewkeys' => $selection['viewkeys'],
            'viewnonce' => $this->viewnonce,
            'exportlesson' => $exportlesson,
        ];
    }

    /**
     * Читает собственные ответы из точных итоговых сдач текущей публикации.
     *
     * @param string $page Канонический локатор принятого листа.
     * @param string $viewnonce Ключ просмотра без открытия нового сеанса.
     * @param int|null $ownerid Постоянный ID одной карточки или null для урока.
     * @param array<int,int> $free Проверяемый локальный выбор свободных вариантов.
     * @return list<array> Минимальные данные карточек для подписей и текстовой выдачи.
     */
    public function export_cards(string $page, string $viewnonce, ?int $ownerid, array $free): array {
        if (!$this->can_export()) {
            throw new moodle_exception('accessdenied', 'mod_smoothlingua');
        }
        if ($ownerid === null && $free !== []) {
            throw new moodle_exception('invalidrequest', 'mod_smoothlingua');
        }
        $source = $this->find_page(null, self::selector(null, $page, true));
        if ($source === null) {
            throw new moodle_exception('lessonpagenotfound', 'mod_smoothlingua');
        }
        $owner = $this->nodeplacements[$ownerid ?? 0] ?? null;
        try {
            $this->use_view($viewnonce, $page);
            $plans = $this->export_plans($source, $ownerid === null);
            if ($ownerid !== null && $owner === null) {
                throw new moodle_exception('accessdenied', 'mod_smoothlingua');
            }
            $cards = $this->read_export_cards($plans, $owner, $free);
            $this->assert_export_current($ownerid === null ? null : $source['pageid']);
            return $cards;
        } catch (moodle_exception $exception) {
            if (in_array($exception->errorcode, ['viewexpired', 'assignmentstale', 'lessonchanged'], true)
                    && reader::is_display_publication_current($this->cm, $this->publication['contentid'])) {
                $exception->link = (new moodle_url('/mod/smoothlingua/view.php', [
                    'id' => $this->cm->id, 'page' => $source['locator'],
                ]))->out(false);
            }
            throw $exception;
        }
    }

    /**
     * Выбирает листы с закреплённым исходным маршрутом и обычным выбором на соседних листах.
     *
     * @param array $source Исходный допущенный лист.
     * @param bool $lesson Включить все допущенные листы публикации.
     * @return list<array> Листы с допущенными размещениями, путём и признаком текущего просмотра.
     */
    private function export_plans(array $source, bool $lesson): array {
        $view = self::session_views()[$this->viewnonce];
        if (!array_key_exists('managedchoices', $view)) {
            throw new moodle_exception('viewexpired', 'mod_smoothlingua');
        }
        $sourceid = $source['pageid'];
        $choices = array_filter($this->assignmentchoices, fn(int $target): bool =>
            $this->placements[$this->nodeplacements[$target]]['pageid'] === $sourceid, ARRAY_FILTER_USE_KEY);
        $this->select_assignments($choices);
        try {
            $selected = $this->page_selection($this->roots[$sourceid] ?? [], $view['managedchoices'], false, exactmanaged: true);
        } catch (moodle_exception $exception) {
            if ($exception->errorcode !== 'lessonvariantunavailable') {
                throw $exception;
            }
            throw new moodle_exception('assignmentstale', 'mod_smoothlingua');
        }
        $plans = [];
        foreach ($lesson ? $this->publication['pages'] : [$source] as $page) {
            $useview = $page['pageid'] === $sourceid;
            if (!$useview && !$this->page_is_visible($page['pageid'])) {
                continue;
            }
            $topology = $useview ? $selected : $this->page_selection($this->roots[$page['pageid']] ?? [], [], false);
            $plans[] = [
                'page' => array_intersect_key($page, ['title' => true, 'sortindex' => true]),
                'placements' => $topology['placements'],
                'path' => $this->placement_choices($topology['selected']),
                'useview' => $useview,
            ];
        }
        return $plans;
    }

    /**
     * Привязывает постоянные пары проверенного выбора к размещениям текущей публикации.
     *
     * @param array<int,int> $choices Подтверждённые постоянные ID.
     * @return array<int,int> Пары размещений.
     */
    private function placement_choices(array $choices): array {
        $path = [];
        foreach ($choices as $block => $branch) {
            $path[$this->nodeplacements[$block]] = $this->nodeplacements[$branch];
        }
        return $path;
    }

    /**
     * Дополняет путь карточки проверенными локальными свободными парами.
     *
     * @param int $owner Размещение владельца.
     * @param array<int,int> $path Закреплённый управляемый путь.
     * @param array<int,int> $free Запрошенные постоянные пары.
     * @return array<int,int> Истинные внешние пары и подтверждённые внутренние выборы.
     */
    private function export_task_path(int $owner, array $path, array $free): array {
        $path = $this->branchpaths[$owner] + $path;
        $local = [];
        foreach ($free as $blockid => $branchid) {
            [$block, $branch] = $this->branch_choice_placements($owner, ['blockid' => $blockid, 'branchid' => $branchid]);
            if (isset($path[$block]) && $path[$block] !== $branch) {
                throw new moodle_exception('accessdenied', 'mod_smoothlingua');
            }
            $local[$block] = $branch;
        }
        $path += $local;
        foreach (array_keys($local) as $block) {
            if (array_diff_assoc($this->branchpaths[$block], $path) !== []) {
                throw new moodle_exception('accessdenied', 'mod_smoothlingua');
            }
        }
        return $path;
    }

    /**
     * Перечитывает допуск назначений и Moodle после чтения окончательных ответов.
     *
     * @param int|null $pageid Ограничение отпечатка текущим листом для одной карточки.
     */
    private function assert_export_current(?int $pageid): void {
        $live = assignments::resolve($this->cm, $this->context, $this->publication, $this->userid);
        if ($this->export_assignment_identity($live['visible'], $live['scopes'], $pageid)
                !== $this->export_assignment_identity($this->visible, $this->scopes, $pageid)) {
            throw new moodle_exception('assignmentstale', 'mod_smoothlingua');
        }
        $this->assert_current();
        if (!$this->can_export()) {
            throw new moodle_exception('accessdenied', 'mod_smoothlingua');
        }
    }

    /**
     * Фиксирует допустимость всех размещений и точные составы без учебного прогресса.
     *
     * @param array<int,true> $visible Видимость размещений проверяемого решения.
     * @param array<int,array> $scopes Решения назначений по постоянным ID.
     * @param int|null $pageid Ограничение листом для одной карточки.
     * @return array Сопоставимый отпечаток области.
     */
    private function export_assignment_identity(array $visible, array $scopes, ?int $pageid): array {
        $identity = [];
        foreach ($this->placements as $id => $node) {
            if ($pageid !== null && $pageid !== $node['pageid']) {
                continue;
            }
            $entry = [isset($visible[$id])];
            $scope = $scopes[$node['nodeid']] ?? null;
            if ($scope !== null) {
                $entry[] = [$scope['state'], $scope['branches'], self::assignment_identity($scope, null)];
            }
            $identity[$id] = $entry;
        }
        return $identity;
    }

    /**
     * Выбирает все поля перед одним пакетным чтением ответов принятых попыток.
     *
     * @param list<array> $plans Допущенные листы в авторском порядке.
     * @param int|null $owner Единственный запрошенный владелец или null для урока.
     * @param array<int,int> $free Запрошенные свободные пары владельца.
     * @return list<array> Карточки с фактическими значениями допущенных полей.
     */
    private function read_export_cards(array $plans, ?int $owner, array $free): array {
        $owners = [];
        foreach ($plans as &$plan) {
            $plan['owners'] = $this->export_owners($plan['placements'], $owner);
            $owners += $plan['owners'];
        }
        unset($plan);
        if ($owner !== null && !isset($owners[$owner])) {
            throw new moodle_exception('accessdenied', 'mod_smoothlingua');
        }
        $proof = $this->export_proofs($owners, false);
        $cards = $this->export_card_placements($plans, $owner, $free, $proof['steps']);
        $ids = [];
        foreach ($cards as $id => $card) {
            $ids[$id] = true;
            $ids += $card['widgets'] + $card['instructions'];
        }
        $data = reader::read_display_data($this->publication, array_keys($ids), $this->publication['contextid']);
        return $this->export_card_data($cards, $data, $proof['accepted']);
    }

    /**
     * Выбирает авторские размещения карточек и отсеивает владельцев вне охватывающего шага.
     *
     * @param list<array> $plans Допущенные листы, содержащие кандидатов владельцев.
     * @param int|null $single Ограничение одним запрошенным владельцем.
     * @param array<int,int> $free Запрошенные свободные пары владельца.
     * @param array<int,?array> $steps Маршруты выбранных итоговых попыток.
     * @return array<int,array> Страницы, виджеты и инструкции по размещению владельца.
     */
    private function export_card_placements(array $plans, ?int $single, array $free, array $steps): array {
        $cards = [];
        foreach ($plans as $plan) {
            foreach (array_keys($plan['owners']) as $owner) {
                $path = $single === null ? $plan['path'] : $this->export_task_path($owner, $plan['path'], $free);
                $widgets = $this->export_widgets($owner, $plan['placements'], $path, $steps, $plan['useview']);
                if ($widgets === null && $single !== null) {
                    throw new moodle_exception('accessdenied', 'mod_smoothlingua');
                }
                if ($widgets === null || $widgets === []) {
                    continue;
                }
                $instructions = $this->export_instructions(
                    $owner, $plan['placements'], $this->branchpaths[$owner] + $path, $steps, $plan['useview'],
                );
                $cards[$owner] = ['page' => $plan['page'], 'widgets' => $widgets, 'instructions' => $instructions];
            }
        }
        return $cards;
    }

    /**
     * Определяет кандидатов обычных владельцев в авторском порядке маршрута.
     *
     * @param array<int,true> $admitted Размещения допущенной топологии.
     * @param int|null $owner Размещение единственного запрошенного владельца.
     * @return array<int,true> Допущенные кандидаты.
     */
    private function export_owners(array $admitted, ?int $owner = null): array {
        if ($owner !== null) {
            $admitted = array_intersect_key($admitted, [$owner => true]);
        }
        return array_filter($admitted, $this->is_action_owner(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Закрепляет одну итоговую сдачу и её точное доказательство маршрута по каждому владельцу.
     *
     * @param array<int,true> $owners Кандидаты владельцев.
     * @param bool $usepagework Можно ли использовать точные данные, уже полученные для страницы.
     * @return array{accepted:array<int,int>,steps:array<int,?array>} Идентификаторы и доказанные шаги.
     */
    private function export_proofs(array $owners, bool $usepagework): array {
        $contexts = $this->export_proof_contexts($owners);
        $accepted = $steps = [];
        foreach ($contexts as $ownerid => $context) {
            if (!$usepagework || ($this->workcontexts[$ownerid] ?? null) !== $context) {
                continue;
            }
            unset($contexts[$ownerid]);
            $known = $this->work['accepted'][$ownerid] ?? null;
            if ($known !== null) {
                $accepted[$ownerid] = $known['attemptid'];
                $steps[$ownerid] = $known['steps'];
            }
        }
        $fresh = work::answer_proofs(
            $this->cm, $this->publication['lessonid'], $this->userid, array_keys($contexts), [], true, $contexts,
        );
        return ['accepted' => $accepted + $fresh['accepted'], 'steps' => $steps + $fresh['steps']];
    }

    /**
     * Включает обычных владельцев охватывающих шагов в общий батч доказательств.
     *
     * @param array<int,true> $owners Размещения владельцев карточек.
     * @return array<int,array> Контексты по постоянному ID.
     */
    private function export_proof_contexts(array $owners): array {
        foreach (array_keys($owners) as $owner) {
            foreach ($this->controlled_step_ancestors($owner) as $ancestor) {
                $owners[$ancestor] = true;
            }
        }
        $contexts = [];
        foreach (array_keys($owners) as $owner) {
            if ($this->is_action_owner($owner)) {
                $contexts[$this->placements[$owner]['nodeid']] = $this->work_context($owner);
            }
        }
        return $contexts;
    }

    /**
     * Возвращает свои разрешённые поля либо null для недопущенного владельца.
     *
     * @param int $owner Размещение карточки.
     * @param array<int,true> $admitted Топология подтверждённого листа.
     * @param array<int,int> $path Подтверждённые пары маршрута.
     * @param array<int,?array> $steps Доказательства итоговой сдачи.
     * @param bool $useview Учитывать живые шаги исходного листа.
     * @return array<int,true>|null Разрешённые виджеты в авторском порядке.
     */
    private function export_widgets(int $owner, array $admitted, array $path, array $steps, bool $useview): ?array {
        $path = $this->branchpaths[$owner] + $path;
        if (!$this->export_readable($owner, $admitted, $path, $steps, $useview)) {
            return null;
        }
        $widgets = [];
        foreach ($this->ownerwidgets[$owner] ?? [] as $id) {
            if ($this->export_readable($id, $admitted, $path, $steps, $useview)) {
                $widgets[$id] = true;
            }
        }
        return $widgets;
    }

    /**
     * Проверяет ветвь, назначение и все охватывающие шаги по текущему маршруту.
     *
     * @param int $id Размещение материала.
     * @param array<int,true> $admitted Топология подтверждённого листа.
     * @param array<int,int> $path Подтверждённые пары маршрута.
     * @param array<int,?array> $steps Доказательства итоговой сдачи.
     * @param bool $useview Учитывать живые шаги исходного листа.
     * @return bool Материал входит в разрешённую выдачу.
     */
    private function export_readable(int $id, array $admitted, array $path, array $steps, bool $useview): bool {
        if (!isset($admitted[$id]) || !self::compatible_paths($this->branchpaths[$id], $path)
                || $this->work_context($id) === null) {
            return false;
        }
        $path = $this->branchpaths[$id] + $path;
        foreach ($this->controlled_step_ancestors($id) as $step => $owner) {
            $saved = $steps[$this->placements[$owner]['nodeid']] ?? null;
            if (!$this->export_step($step, $owner, $path, $saved, $admitted, $useview)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Собирает только инструкции собственной области и непосредственного соседа виджета.
     *
     * @param int $owner Размещение карточки.
     * @param array<int,true> $admitted Топология подтверждённого листа.
     * @param array<int,int> $path Подтверждённый путь этой карточки.
     * @param array<int,?array> $steps Доказательства итоговой сдачи.
     * @param bool $useview Учитывать живые шаги исходного листа.
     * @return array<int,true> Разрешённые размещения инструкций.
     */
    private function export_instructions(int $owner, array $admitted, array $path, array $steps, bool $useview): array {
        $ids = [];
        if ($this->placements[$owner]['nodetype'] !== 'task') {
            $prev = $this->previous_sibling($owner);
            if ($prev !== null && $this->placements[$prev]['nodetype'] === 'instruction'
                    && $this->export_readable($prev, $admitted, $path, $steps, $useview)) {
                $ids[$prev] = true;
            }
        }
        foreach ($this->own_instruction_ids($owner, $admitted) as $id) {
            if ($this->export_readable($id, $admitted, $path, $steps, $useview)) {
                $ids[$id] = true;
            }
        }
        return $ids;
    }

    /**
     * Находит ровно предыдущего автора-соседа до применения любых фильтров.
     *
     * @param int $id Размещение карточки.
     * @return int|null Непосредственный предыдущий сосед.
     */
    private function previous_sibling(int $id): ?int {
        $node = $this->placements[$id];
        $siblings = $node['parentplacementid'] === null
            ? $this->roots[$node['pageid']] : $this->children[$node['parentplacementid']];
        $index = array_search($id, $siblings, true);
        return $index === false ? null : ($siblings[$index - 1] ?? null);
    }

    /**
     * Обходит инструкции авторского поддерева до границы вложенного владельца.
     *
     * @param int $id Размещение внутри текущего владельца.
     * @param array<int,true> $admitted Топология подтверждённого листа.
     * @return iterable<int> Размещения инструкций в авторском порядке.
     */
    private function own_instruction_ids(int $id, array $admitted): iterable {
        foreach ($this->children[$id] ?? [] as $child) {
            if (!isset($admitted[$child]) || $this->is_work_owner($child)) {
                continue;
            }
            if ($this->placements[$child]['nodetype'] === 'instruction') {
                yield $child;
            }
            yield from $this->own_instruction_ids($child, $admitted);
        }
    }

    /**
     * Оставляет только заголовки, текст инструкций, пригодную геометрию и точные значения.
     *
     * @param array<int,array> $cards Допущённые размещения карточек, полей и инструкций.
     * @param array<int,array> $data Публичные данные разрешённых размещений.
     * @param array<int,int> $attempts ID принятых попыток по постоянным ID владельцев.
     * @return list<array> Карточки со строками ответа.
     */
    private function export_card_data(array $cards, array $data, array $attempts): array {
        $result = $fields = [];
        foreach ($cards as $owner => $card) {
            $projected = [];
            foreach (array_keys($card['widgets']) as $id) {
                $field = $this->export_field($id, $data[$id] ?? null);
                if ($field !== null) {
                    $nodeid = $this->placements[$id]['nodeid'];
                    $fields[$nodeid] = $this->response_scope($id);
                    unset($fields[$nodeid]['stepid']);
                    $projected[$nodeid] = $field;
                }
            }
            if ($projected !== []) {
                $result[] = [
                    'page' => $card['page'],
                    'owner' => $this->export_owner_title($owner, $data[$owner]['data'] ?? []),
                    'instructions' => $this->export_instruction_text($card['instructions'], $data),
                    'fields' => $projected,
                ];
            }
        }
        $responses = work::export_values($this->publication['lessonid'], $fields, $attempts);
        foreach ($result as &$card) {
            foreach ($card['fields'] as $nodeid => &$field) {
                $field['values'] = $responses[$nodeid]['values'] ?? [];
            }
            unset($field);
            $card['fields'] = array_values($card['fields']);
        }
        unset($card);
        return $result;
    }

    /**
     * Выбирает только минимальные данные заголовка принятого владельца.
     *
     * @param int $owner Размещение владельца.
     * @param list<array> $data Прямые данные отображения владельца.
     * @return array Метаданные для общего заголовка карточки.
     */
    private function export_owner_title(int $owner, array $data): array {
        $title = self::export_text($data, 'title')[0] ?? null;
        return array_intersect_key($this->placements[$owner], ['nodetype' => true, 'sortindex' => true]) + [
            'data' => $title === null ? [] : [['datatype' => 'text', 'datarole' => 'title', 'value' => $title]],
        ];
    }

    /**
     * Читает подходящие прямые тела инструкций в исходном порядке.
     *
     * @param array<int,true> $ids Допущенные инструкции.
     * @param array<int,array> $data Публичные данные разрешённых размещений.
     * @return list<string> Авторские тексты инструкций.
     */
    private function export_instruction_text(array $ids, array $data): array {
        $result = [];
        foreach (array_keys($ids) as $id) {
            array_push($result, ...self::export_text($data[$id]['data'] ?? [], 'body'));
        }
        return $result;
    }

    /**
     * Отбирает только непустой текст прямых элементов указанной роли.
     *
     * @param list<array> $data Публичные данные одной ноды.
     * @param string $role Допущенная текстовая роль.
     * @return list<string> Значения в авторском порядке.
     */
    private static function export_text(array $data, string $role): array {
        $text = [];
        foreach ($data as $entry) {
            if ($entry['datatype'] === 'text' && $entry['datarole'] === $role
                    && is_string($entry['value']) && $entry['value'] !== '') {
                $text[] = $entry['value'];
            }
        }
        return $text;
    }

    /**
     * Проверяет форму и строит минимальную публичную геометрию пригодного виджета.
     *
     * @param int $id Допущенное размещение виджета.
     * @param array|null $display Публичные данные допущенного размещения.
     * @return array|null Поле выгрузки либо отсутствие пригодной формы.
     */
    private function export_field(int $id, ?array $display): ?array {
        if ($display === null) {
            return null;
        }
        $node = $this->placements[$id];
        $type = $node['nodetype'] === 'multifill' ? ($node['checkable'] === true ? 'inline' : 'textarea') : $node['nodetype'];
        try {
            $form = widget_input::form(['displaydata' => $display] + $node);
            $segments = $type === 'inline'
                ? array_column(multifill_markup::display_segments($display['data'], $display['gaps']), 'segments') : [];
        } catch (UnexpectedValueException) {
            return null;
        }
        $key = match ($type) {
            'question' => $form['items'][1],
            'singleChoice', 'multipleChoice' => self::export_text($display['data'], 'instruction')[0] ?? null,
            default => null,
        };
        if ($key === null && in_array($type, ['question', 'singleChoice', 'multipleChoice', 'textarea'], true)) {
            $key = self::export_text($display['data'], 'title')[0] ?? null;
        }
        return [
            'type' => $type, 'key' => $key,
            'items' => $type === 'matching' ? $form['items'] : [],
            'positions' => $type === 'ordering' ? $form['options'] : [],
            'segments' => $segments, 'values' => [],
        ];
    }

    /**
     * Готовит меню из тех же полей, что и выдача, с одной пакетной дочиткой скрытого шага.
     *
     * @param array $topology Принятые места страницы без закрытых управляемых ветвей.
     * @param array $projection Показанные места и уже прочитанные данные карточек.
     * @return array<int,array<int,int>> Свободные пары владельцев с пригодными полями.
     */
    private function export_menu_flags(array $topology, array $projection): array {
        $admitted = $topology['placements'];
        $owners = $this->export_owners(array_intersect_key($projection['placements'], $admitted));
        $path = $this->placement_choices($topology['selected']);
        $steps = $this->export_proofs($owners, true)['steps'];
        $menus = $pending = [];
        foreach (array_keys($owners) as $owner) {
            $free = $this->export_menu_free($owner);
            $route = $this->export_task_path($owner, $path, $free);
            $widgets = $this->export_widgets($owner, $admitted, $route, $steps, true);
            if ($widgets === null || $widgets === []) {
                continue;
            }
            if ($this->has_export_field($widgets, $projection['data'])) {
                $menus[$owner] = $free;
                continue;
            }
            $missing = array_diff_key($widgets, $projection['data']);
            if ($missing !== []) {
                $pending[$owner] = ['widgets' => $missing, 'free' => $free];
            }
        }
        return $menus + $this->export_menus_for_missing_data($pending);
    }

    /**
     * Применяет подготовку формы для определения наличия хотя бы одного поля.
     *
     * @param array<int,true> $widgets Допущенные размещения виджетов.
     * @param array<int,array> $data Публичные данные по размещениям.
     * @return bool Доступна хотя бы одна форма выгрузки.
     */
    private function has_export_field(array $widgets, array $data): bool {
        foreach (array_keys($widgets) as $id) {
            if ($this->export_field($id, $data[$id] ?? null) !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * Читает только недостающую геометрию карточек, пока не имеющих видимого пригодного виджета.
     *
     * @param array<int,array> $pending Недостающие виджеты и свободные пары по владельцам.
     * @return array<int,array<int,int>> Дополнительно допущенные меню.
     */
    private function export_menus_for_missing_data(array $pending): array {
        $ids = [];
        foreach ($pending as $candidate) {
            $ids += $candidate['widgets'];
        }
        $data = reader::read_display_data($this->publication, array_keys($ids), $this->publication['contextid']);
        $menus = [];
        foreach ($pending as $owner => $candidate) {
            if ($this->has_export_field($candidate['widgets'], $data)) {
                $menus[$owner] = $candidate['free'];
            }
        }
        return $menus;
    }

    /**
     * Сохраняет в ссылке только уже проверенные локальные свободные пары этого владельца.
     *
     * @param int $owner Размещение карточки.
     * @return array<int,int> Собственные постоянные ID свободных пар.
     */
    private function export_menu_free(int $owner): array {
        $free = [];
        foreach ($this->actiondisplaychoices as $block => $branch) {
            if (($this->tasks[$block] ?? null) === $owner) {
                $free[$this->placements[$block]['nodeid']] = $this->placements[$branch]['nodeid'];
            }
        }
        return $free;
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
        revision_format::require_supported($this->publication['renderformat']);
        $siblings = $this->card_neighbors($id);
        $selection = ['placements' => array_fill_keys([$id, ...$siblings], true), 'variants' => []];
        $projection = $this->project($selection, 'card');
        return [
            'node' => $this->project_node($id, $projection),
            'siblings' => $this->project_roots($siblings, $projection),
        ];
    }

    /**
     * Выдаёт историю принятой работы в авторском порядке и копирует её файлы при итерации.
     *
     * @param int $ownerid Постоянный ID владельца работы.
     * @param array $proof Подтверждённый итоговый маршрут и доказательства шагов.
     * @param int $attemptid Новая попытка внутри транзакции приёма работы.
     * @param int $userid ID автора попытки.
     * @return iterable<array> Записи истории текущей сдачи.
     */
    public function review_records(int $ownerid, array $proof, int $attemptid, int $userid): iterable {
        $owner = $this->nodeplacements[$ownerid] ?? 0;
        if (!$this->is_action_owner($owner) || $this->userid !== $userid || isset($this->answerancestors[$owner])) {
            throw new UnexpectedValueException('Invalid SmoothLingua review owner.');
        }
        $node = $this->placements[$owner];
        $ownerdata = $this->review_data($owner);
        yield [
            'record' => 'owner', 'sourceid' => $node['sourceid'], 'nodetype' => $node['nodetype'],
            'title' => self::review_title($ownerdata['data']),
        ];
        $steps = $proof['steps'] === [] ? [['stepid' => null, 'route' => $proof['route']]] : $proof['steps'];
        $byid = [];
        foreach ($this->placements as $id => $placement) {
            $byid[':' . $placement['sourceid']] = $id;
        }
        $overall = $this->review_choices($owner, $proof['route'], $byid);
        $positions = $this->review_sections($owner, $steps, $byid);
        $files = $byasset = [];
        foreach ($steps as $index => $section) {
            $step = $positions[$index];
            $choices = $this->review_choices($owner, $section['route'], $byid);
            if (array_diff_assoc($choices, $overall) !== []
                    || ($step !== null && array_diff_assoc($this->branchpaths[$step], $choices) !== [])) {
                throw new UnexpectedValueException('Invalid SmoothLingua review step.');
            }
            $headers = [$owner => $ownerdata];
            if ($step !== null) {
                $headers[$step] = $this->review_data($step);
            }
            yield [
                'record' => 'section', 'stepid' => $section['stepid'],
                'title' => $step === null ? null : self::review_title($headers[$step]['data']),
            ];
            foreach ($section['route'] as $pair) {
                yield ['record' => 'route', 'blocksourceid' => $pair['blockid'], 'branchsourceid' => $pair['branchid']];
            }
            $from = $index === 0 ? 0 : $this->placements[$step]['sortindex'];
            $until = isset($positions[$index + 1]) ? $this->placements[$positions[$index + 1]]['sortindex'] : PHP_INT_MAX;
            $batches = $this->review_placement_batches($owner, $step, $from, $until, $choices);
            foreach ($this->review_section_data($batches, $headers) as $id => $display) {
                yield from $this->review_item($id, $display, $attemptid, $userid, $files, $byasset);
                unset($display);
            }
        }
        $this->assert_current();
        ksort($files, SORT_STRING);
        foreach ($files as $file) {
            yield ['record' => 'file'] + $file;
        }
    }

    /** Сверяет количество и авторский порядок принятых разделов с точным владельцем. */
    private function review_sections(int $owner, array $steps, array $byid): array {
        if ($steps[0]['stepid'] === null) {
            if ($this->placements[$owner]['stepped'] === true) {
                throw new UnexpectedValueException('Missing SmoothLingua review steps.');
            }
            return [null];
        }
        $positions = [];
        $previous = 0;
        $allowed = array_fill_keys($this->ownersteps[$owner] ?? [], true);
        foreach ($steps as $step) {
            $id = $byid[':' . $step['stepid']] ?? 0;
            if (!isset($allowed[$id]) || $this->placements[$id]['sortindex'] <= $previous) {
                throw new UnexpectedValueException('Invalid SmoothLingua review step order.');
            }
            $positions[] = $id;
            $previous = $this->placements[$id]['sortindex'];
        }
        return $positions;
    }

    /** Переводит утверждённые пары в текущую топологию и проверяет реальную область владельца. */
    private function review_choices(int $owner, array $route, array $byid): array {
        $path = $this->branchpaths[$owner];
        $choices = [];
        foreach ($route as $pair) {
            $block = $byid[':' . $pair['blockid']] ?? 0;
            $branch = $byid[':' . $pair['branchid']] ?? 0;
            if (!isset($this->visible[$block], $this->visible[$branch]) || isset($this->answerancestors[$block])
                    || $this->placements[$block]['nodetype'] !== 'variants' || $this->placements[$branch]['nodetype'] !== 'variant'
                    || $this->placements[$branch]['parentplacementid'] !== $block
                    || (!isset($path[$block]) && ($this->tasks[$block] ?? null) !== $owner)) {
                throw new UnexpectedValueException('Invalid SmoothLingua review route.');
            }
            $choices[$block] = $branch;
        }
        $this->require_owner_path($owner, $choices);
        foreach ($choices as $block => $branch) {
            if (array_diff_assoc($this->branchpaths[$block], $choices) !== []
                    || !in_array($this->placements[$branch]['nodeid'], $this->scope($block)['branches'], true)) {
                throw new UnexpectedValueException('Invalid SmoothLingua review branch.');
            }
        }
        return $choices;
    }

    /**
     * Группирует только открытые элементы владельца в принятых ветвях нужного шага.
     *
     * @param int $owner Размещение владельца.
     * @param int|null $step Размещение шага или отсутствие шага.
     * @param int $from Первая позиция материала вне шагов в этой секции.
     * @param int $until Позиция следующего шага вне этой секции.
     * @param array<int,int> $choices Подтверждённые выбранные пары.
     * @return iterable<list<int>> Порции размещений в авторском порядке.
     */
    private function review_placement_batches(int $owner, ?int $step, int $from, int $until, array $choices): iterable {
        $batch = [];
        foreach ($this->placements as $id => $node) {
            if (($id !== $owner && ($this->tasks[$id] ?? null) !== $owner)
                    || !isset($this->visible[$id]) || isset($this->answerancestors[$id])
                    || array_diff_assoc($this->branchpaths[$id], $choices) !== []
                    || $this->work_context($id) === null) {
                continue;
            }
            $scopedstep = $this->steps[$id] ?? null;
            if ($scopedstep === $step || ($scopedstep === null && $node['sortindex'] >= $from && $node['sortindex'] < $until)) {
                $batch[] = $id;
                if (count($batch) === self::REVIEW_BATCH_SIZE) {
                    yield $batch;
                    $batch = [];
                }
            }
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * Читает одну порцию допущенных полей за раз и выдаёт их по авторским позициям.
     *
     * @param iterable<list<int>> $batches Допущенные размещения выбранной секции.
     * @param array<int,array> $headers Уже прочитанные данные владельца и шага.
     * @return iterable<int,array> Проверенные отображаемые данные по ID размещения.
     */
    private function review_section_data(iterable $batches, array $headers): iterable {
        foreach ($batches as $ids) {
            $unread = array_values(array_diff($ids, array_keys($headers)));
            $display = $headers + reader::read_display_data($this->publication, $unread, (int) $this->context->id);
            foreach ($ids as $id) {
                yield $id => self::require_review_data($display[$id] ?? null);
            }
            unset($display);
        }
    }

    /** Читает общие данные и заголовок владельца или текущего шага. */
    private function review_data(int $id): array {
        $display = reader::read_display_data($this->publication, [$id], (int) $this->context->id);
        return self::require_review_data($display[$id] ?? null);
    }

    /** Проверяет наличие корректных данных допущённого размещения. */
    private static function require_review_data(?array $display): array {
        if ($display === null || $display['widgeterror']) {
            throw new UnexpectedValueException('Invalid SmoothLingua review content.');
        }
        return $display;
    }

    /** Извлекает первую собственную авторскую подпись. */
    private static function review_title(array $data): ?string {
        foreach ($data as $entry) {
            if ($entry['datatype'] === 'text' && $entry['datarole'] === 'title') {
                return $entry['value'];
            }
        }
        return null;
    }

    /** Записывает материал и те же адреса, которые были допущены для сохранения ответа. */
    private function review_item(int $id, array $display, int $attemptid, int $userid, array &$files, array &$byasset): iterable {
        $node = $this->placements[$id];
        $type = $node['nodetype'];
        $widget = in_array($type, self::WIDGETS, true);
        if (!$widget && ($display['data'] === [] || !in_array($type, review_snapshot::MATERIAL, true))) {
            return;
        }
        $item = [
            'record' => 'item', 'kind' => $widget ? 'widget' : 'material', 'sourceid' => $node['sourceid'], 'nodetype' => $type,
        ];
        $form = $widget ? widget_input::form(['displaydata' => $display] + $node) : null;
        yield $widget ? $item + ['checkable' => $node['checkable'] === true, 'initial' => $form['initial']] : $item;
        yield from $this->review_parts($id, $display['data'], 0, $attemptid, $userid, $files, $byasset);
        foreach ($form['items'] ?? [] as $index => $label) {
            yield ['record' => 'input', 'inputindex' => $index, 'label' => $label];
        }
        foreach ($form['options'] ?? [] as $index => $label) {
            yield ['record' => 'choice', 'choiceindex' => $index, 'label' => $label];
        }
    }

    /** Преобразует допущенное дерево данных в плоские записи без URL и ключей. */
    private function review_parts(
        int $placement,
        array $data,
        int $depth,
        int $attemptid,
        int $userid,
        array &$files,
        array &$byasset,
    ): iterable {
        foreach ($data as $entry) {
            $type = $entry['datatype'];
            $name = $type === 'media' ? $this->review_asset($placement, $entry, $attemptid, $userid, $files, $byasset) : null;
            yield [
                'record' => 'part', 'depth' => $depth, 'datatype' => $type,
                'role' => $name === null ? $entry['datarole'] : $files[$name]['role'], 'hint' => $entry['hint'],
                'text' => $type === 'text' ? $entry['value'] : null, 'filename' => $name,
            ];
            if ($type === 'collection') {
                yield from $this->review_parts($placement, $entry['value'], $depth + 1, $attemptid, $userid, $files, $byasset);
            }
        }
    }

    /** Закрепляет медиа, принадлежащее конкретному допущенному размещению этой публикации. */
    private function review_asset(int $placement, array $entry, int $attemptid, int $userid, array &$files, array &$byasset): string {
        $assetid = $entry['value']['assetid'] ?? 0;
        $asset = $assetid > 0 ? reader::read_display_asset($this->publication, $assetid) : null;
        if ($asset === null || $asset['placementid'] !== $placement || $asset['datarole'] !== $entry['datarole']) {
            throw new UnexpectedValueException('Invalid SmoothLingua review asset placement.');
        }
        if (!isset($byasset[$assetid])) {
            $file = asset_file::copy_to_attempt((int) $this->context->id, $attemptid, $userid, count($files) + 1, $asset);
            $files[$file['filename']] = $file;
            $byasset[$assetid] = $file['filename'];
        }
        return $byasset[$assetid];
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
                || (int) $cm->context->id !== (int) $context->id || (int) $cm->instance <= 0
                || (int) $context->get_course_context()->instanceid !== (int) $cm->course) {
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
        $this->classification = work_tree::classify($this->publication);
        $ordinals = [];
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
            $type = $node['nodetype'];
            $this->index_ancestry($id, $parent, $type);
            if (isset($this->visible[$id], $this->tasks[$id]) && !isset($this->answerancestors[$id])
                    && in_array($type, ['ordering', 'multifill'], true)) {
                $owner = $this->tasks[$id];
                $ordinals[$owner][$type] = ($ordinals[$owner][$type] ?? 0) + 1;
                $this->headingordinals[$id] = $ordinals[$owner][$type];
            }
        }
        foreach (array_reverse(array_keys($this->placements)) as $id) {
            $parent = $this->placements[$id]['parentplacementid'];
            if ($this->placements[$id]['nodetype'] === 'variants' && !self::is_free_scope($this->scope($id)['state'])
                    && isset($this->scopes[$this->placements[$id]['nodeid']])) {
                $this->authoredwork[$id] = true;
            }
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
        $this->branchpaths[$id] = $this->branchpaths[$parent] ?? [];
        if ($type === 'variant' && ($this->placements[$parent]['nodetype'] ?? null) === 'variants') {
            $this->branchpaths[$id][$parent] = $id;
        }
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
        if (!isset($this->answerancestors[$id]) && in_array($type, self::WIDGETS, true)) {
            $this->ownerwidgets[$this->tasks[$id] ?? $id][] = $id;
        }
        $owner = $this->tasks[$id] ?? null;
        if ($type === 'step' && ($this->placements[$owner]['stepped'] ?? null) === true && !isset($this->answerancestors[$id])) {
            $this->ownersteps[$owner][] = $id;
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
            if ($this->page_is_visible($page['pageid'])) {
                return $page;
            }
        }
        return null;
    }

    /**
     * Проверяет общий допуск опубликованного листа.
     *
     * @param int $pageid Размещение страницы.
     * @return bool Лист пуст или содержит видимый материал.
     */
    private function page_is_visible(int $pageid): bool {
        $roots = $this->roots[$pageid] ?? [];
        return $roots === [] || array_any($roots, $this->has_page_material(...));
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

    /** Добавляет навигационные признаки тому же допущенному листу. */
    private function page_summary(array $page): ?array {
        $progress = $this->page_progress()[$page['pageid']] ?? null;
        if (!($progress['visible'] ?? false)) {
            return null;
        }
        unset($page['pageid']);
        return $page + ['required' => $progress['required'], 'completed' => $progress['required'] && $progress['ready'] === true];
    }

    /** Возвращает вычисленные сводки всех допущенных страниц одного снимка. */
    private function page_progress(): array {
        if ($this->pageprogress === null) {
            $progress = $this->lesson_progress();
            $this->pageprogress = [];
            foreach ($progress['graphs'] as $pageid => $graph) {
                $this->pageprogress[$pageid] = lesson_progress::summarize($graph, $progress['facts']) + [
                    'visible' => $this->page_is_visible($pageid),
                ];
            }
        }
        return $this->pageprogress;
    }

    /** Собирает один граф для навигации, статистики и Moodle Completion. */
    private function lesson_progress(): array {
        $assignments = array_merge(...array_column($this->scopes, 'assignments'));
        $passes = assignments::progress_passes($assignments, $this->userid);
        $keys = [];
        $graphs = [];
        // Закрытая для навигации страница всё ещё может содержать ожидающее личное назначение.
        foreach ($this->publication['pages'] as $page) {
            $pageid = $page['pageid'];
            $graphs[$pageid] = [
                'kind' => 'all', 'children' => $this->progress_children($this->roots[$pageid] ?? [], $keys, $passes),
            ];
        }
        return ['graphs' => $graphs, 'facts' => $this->progress_facts($keys)];
    }

    /** Собирает совместно применимые дети, пропуская ноды без обязанностей. */
    private function progress_children(
        array $ids,
        array &$keys,
        array $passes,
        ?array $role = null,
        bool $history = false,
    ): array {
        $children = [];
        foreach ($ids as $id) {
            $child = $this->node_graph($id, $keys, $passes, $role, $history);
            if ($child !== null) {
                $children[] = $child;
            }
        }
        return $children;
    }

    /** Проецирует обязанность владельца и его применимое авторское поддерево. */
    private function node_graph(int $id, array &$keys, array $passes, ?array $role, bool $history): ?array {
        if (!isset($this->authoredwork[$id]) || isset($this->answerancestors[$id])
                || ($role === null && !isset($this->visible[$id]))) {
            return null;
        }
        $node = $this->placements[$id];
        if ($node['nodetype'] === 'variants') {
            return $this->variants_graph($id, $keys, $passes, $role, $history);
        }
        $children = $this->progress_children($this->children[$id] ?? [], $keys, $passes, $role, $history);
        if ($this->is_work_owner($id)) {
            if ($role === null && $node['speaking'] === true && !self::is_free_scope($this->scope($id)['state'])
                    && isset($this->scopes[$node['nodeid']])) {
                $children[] = $this->assigned_graph($this->scope($id), $keys, $passes, $history);
            } else {
                $children[] = $this->owner_graph($id, $keys, $role, $history);
            }
        }
        return ['kind' => 'all', 'children' => $children];
    }

    /** Регистрирует ровно один ключ на итоговую работу, даже при нескольких местах её выдачи. */
    private function owner_graph(int $id, array &$keys, ?array $role, bool $history): array {
        $node = $this->placements[$id];
        $key = $node['nodeid'] . ':' . ($role['assignmentid'] ?? '') . ':' . ($role['passno'] ?? '');
        $keys[$key] ??= [
            'ownerid' => $node['nodeid'], 'assignmentid' => $role['assignmentid'] ?? null, 'passno' => $role['passno'] ?? null,
        ];
        $keys[$key]['history'] = ($keys[$key]['history'] ?? false) || $history;
        if ($node['speaking'] === true) {
            [$route] = $this->speaking_route($id);
            $keys[$key]['speech'] = $this->speech_key($route, $role);
        }
        return ['kind' => 'work', 'key' => $key];
    }

    /** Общие дети нужны всегда. Свободный выбор вычисляется как OR допущенных ветвей. */
    private function variants_graph(int $id, array &$keys, array $passes, ?array $role, bool $history): array {
        $scope = $this->scope($id);
        $free = $role !== null || self::is_free_scope($scope['state']);
        $common = [];
        $alternatives = [];
        foreach ($this->children[$id] ?? [] as $child) {
            if ($this->placements[$child]['nodetype'] !== 'variant') {
                $common[] = $child;
            } else if ($free) {
                if (isset($this->authoredwork[$child]) && ($role !== null || isset($this->visible[$child]))) {
                    $alternatives[] = $child;
                }
            }
        }
        $children = $this->progress_children($common, $keys, $passes, $role, $history);
        if ($free) {
            $alternativehistory = $history || count($alternatives) > 1;
            $children[] = ['kind' => 'any', 'children' => $this->progress_children(
                $alternatives, $keys, $passes, $role, $alternativehistory,
            )];
        } else {
            $children[] = $this->assigned_graph($scope, $keys, $passes, $history);
        }
        return ['kind' => 'all', 'children' => $children];
    }

    /** Все активные составы нужны независимо от выбранной строки плеера. */
    private function assigned_graph(array $scope, array &$keys, array $passes, bool $history): array {
        $assigned = $scope['state'] === 'assigned' && $scope['assignments'] !== [];
        $children = [];
        foreach ($scope['assignments'] as $row) {
            $ownpasses = $passes[$row['assignmentid']] ?? [];
            $known = count($ownpasses) === $row['passno'];
            $graphs = [];
            foreach ($ownpasses as $pass) {
                $graphs[] = $this->pass_graph($pass, $keys, $history, $pass['passno'] < $row['passno']);
            }
            $children[] = self::progress_gate($graphs, $known && $row['passno'] === $row['passcount'], $known);
        }
        return self::progress_gate($children, $assigned, $assigned);
    }

    /** Строит доказанный путь конкретного прохода, включая материал без владельцев сдачи. */
    private function pass_graph(array $role, array &$keys, bool $history, bool $passed = false): array {
        $target = $this->nodeplacements[$role['targetnodeid']] ?? null;
        $branchid = $role['branchnodeid'];
        $branch = $branchid === null ? $target : ($this->nodeplacements[$branchid] ?? null);
        if ($target === null || $branch === null || ($branchid !== null && (
                $this->placements[$target]['nodetype'] !== 'variants' || $this->placements[$branch]['nodetype'] !== 'variant'
                || $this->placements[$branch]['parentplacementid'] !== $target))) {
            return self::progress_gate([], false, false);
        }
        $graph = $this->node_graph($branch, $keys, [], $role, $history);
        if ($graph === null) {
            return self::progress_gate([], $branchid !== null && $role['materialviewed'], true, $passed);
        }
        return $passed ? self::progress_gate([$graph], true, true, true) : $graph;
    }

    /** Представляет требование назначения, которое само по себе не является сдачей. */
    private static function progress_gate(array $children, bool $ready, bool $known, bool $passed = false): array {
        return ['kind' => 'gate', 'children' => $children, 'ready' => $ready, 'known' => $known, 'passed' => $passed];
    }

    /** Читает обычные и речевые доказательства пакетами ровно по ключам общего графа. */
    private function progress_facts(array $keys): array {
        if ($this->preview || isguestuser($this->userid)) {
            return [];
        }
        $ordinary = [];
        $speech = [];
        $history = [];
        foreach ($keys as $index => $key) {
            if (isset($key['speech'])) {
                $speech[$index] = $key['speech'];
            } else {
                if ($key['history']) {
                    $history[] = count($ordinary);
                }
                $ordinary[$index] = array_intersect_key($key, array_flip(['ownerid', 'assignmentid', 'passno']));
            }
        }
        $facts = work::progress_facts(
            $this->cm, $this->publication['lessonid'], $this->userid, array_values($ordinary), $history,
        );
        $facts = array_combine(array_keys($ordinary), $facts);
        $this->speechprogress = $this->read_speech_progress($speech);
        foreach ($this->speechprogress as $reply) {
            $index = $reply['nodeid'] . ':' . $reply['assignmentid'] . ':' . $reply['passno'];
            if (isset($speech[$index]) && self::matches_speech_key($reply, $speech[$index])) {
                $facts[$index] = self::speech_progress_fact($reply);
            }
        }
        return $facts;
    }

    /** Сохраняет неопределённость речевого провайдера при технической ошибке. */
    private function read_speech_progress(array $keys): array {
        try {
            return speaking_submission::read_accepted(array_values($keys), withopeningid: true);
        } catch (\Throwable) {
            foreach ($keys as $key) {
                $this->provider_failure('speaking', 'error', $key['nodeid']);
            }
            return [];
        }
    }

    /** Действительный повтор речи продолжает интервал, начатый первой действительной сдачей. */
    private static function speech_progress_fact(array $reply): array {
        return [
            'ready' => $reply['submitted'], 'firstsubmitted' => $reply['firstsubmitted'],
            'lastsubmitted' => $reply['lastsubmitted'], 'lastid' => $reply['attemptid'],
            'intervals' => $reply['submitted'] ? [['from' => [$reply['firstsubmitted'], $reply['firstattemptid']], 'until' => null]] : [],
        ];
    }

    /**
     * Проверяет пары и собирает одно поддерево для выбранной страницы.
     *
     * @param list<int> $roots Допустимые корни выбранного листа.
     * @param array<int,int> $choices Запрошенные пары управляемых ветвей.
     * @param bool $answers При завершающем обходе разрешать подтверждённые Answers.
     * @param bool $exactmanaged Применять только явно принятые управляемые ветви.
     * @return array{placements:array<int,true>,variants:array<int,array>,selected:array<int,int>,viewkeys:array<int,string>}
     */
    private function page_selection(array $roots, array $choices, bool $answers, bool $exactmanaged = false): array {
        foreach ($choices as $block => $branch) {
            if (!is_int($block) || $block <= 0 || !is_int($branch) || $branch <= 0) {
                throw new moodle_exception('lessonvariantunavailable', 'mod_smoothlingua');
            }
        }
        $selection = self::empty_page_selection();
        foreach ($roots as $id) {
            $this->select_subtree($id, $choices, $answers, $selection, exactmanaged: $exactmanaged);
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
     * Создаёт аккумулятор допущенной проекции страницы или владельца.
     *
     * @return array Четыре пустых индекса проекции.
     */
    private static function empty_page_selection(): array {
        return ['placements' => [], 'variants' => [], 'selected' => [], 'viewkeys' => []];
    }

    /**
     * Обходит допущенные ноды, ограничивая управляемые блоки одним выбранным ребёнком.
     *
     * @param int $id Проверяемое размещение.
     * @param array<int,int> $choices Точные пары запроса.
     * @param bool $answers При завершающем обходе разрешать подтверждённые Answers.
     * @param array $selection Выдаваемые ноды, заголовки и выборы.
     * @param bool $singlepath Выдавать только проверенную ветвь на каждом уровне.
     * @param bool $exactmanaged Применять только закреплённые управляемые ветви.
     */
    private function select_subtree(
        int $id,
        array $choices,
        bool $answers,
        array &$selection,
        bool $singlepath = false,
        bool $exactmanaged = false,
    ): void {
        if (!isset($this->visible[$id]) || (isset($this->answerancestors[$id]) && !$answers)
                || ($answers && !$this->can_read_placement($id))) {
            return;
        }
        $selection['placements'][$id] = true;
        $children = $this->children[$id] ?? [];
        if ($this->placements[$id]['nodetype'] === 'variants') {
            $children = $this->select_variants($id, $children, $choices, $answers, $selection, $singlepath, $exactmanaged);
        }
        foreach ($children as $child) {
            $this->select_subtree($child, $choices, $answers, $selection, $singlepath, $exactmanaged);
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
     * @param bool $singlepath Выдаются только явно подтверждённые дочерние ветви.
     * @param bool $exactmanaged Для управляемых ветвей запрещён подразумеваемый выбор.
     * @return list<int> Дочерние панели и общий материал в исходном порядке.
     */
    private function select_variants(
        int $id,
        array $children,
        array $choices,
        bool $answers,
        array &$selection,
        bool $singlepath,
        bool $exactmanaged,
    ): array {
        $block = $this->placements[$id]['nodeid'];
        $scope = $this->scope($id);
        $free = self::is_free_scope($scope['state']);
        $withheld = isset($this->withheldassignments[$block]);
        $branches = $free && $withheld ? [] : $this->allowed_branches($children, $scope['branches']);
        $assignment = $withheld ? null : $this->selected_assignment($block, $choices[$block] ?? null);
        $implicit = !$singlepath && !$exactmanaged ? ($assignment['branchnodeid'] ?? null) : null;
        $selected = $free || $assignment === null ? null : ($choices[$block] ?? $implicit);
        if ($selected !== ($assignment['branchnodeid'] ?? null)) {
            $selected = null;
        }
        if ($selected !== null && isset($branches[$selected])) {
            $selection['selected'][$block] = $selected;
        } else {
            $selected = null;
        }
        $selectedfree = $this->placements[$this->actiondisplaychoices[$id] ?? 0]['nodeid'] ?? null;
        $selection['variants'][$id] = [
            'variantmode' => $free ? 'free' : 'managed',
            'choices' => $branches,
            'selectedbranch' => $free ? $selectedfree : $selected,
            'assignmentstate' => $scope['state'],
            'assignmentrows' => $scope['assignments'],
        ];
        if ($answers && $scope['state'] === 'assigned' && $branches !== [] && $scope['assignments'] !== []) {
            $selection['viewkeys'][$block] = $this->variant_viewkey($id, $scope, $selected);
        }
        $bodybranch = $free ? $selectedfree : $selected;
        $allbranches = $free && !$withheld && !$singlepath;
        return array_values(array_filter($children, function (int $child) use ($branches, $allbranches, $bodybranch): bool {
            $node = $this->placements[$child];
            return $node['nodetype'] !== 'variant'
                || (isset($branches[$node['nodeid']]) && ($allbranches || $node['nodeid'] === $bodybranch));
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
     * Восстанавливает безопасный полноэкранный просмотр по сохранённой ссылке.
     *
     * @param array<int,int> $choices Составы из GET по постоянным ID целей.
     * @param array<int,int> $branches Ветви, ожидаемые в том же GET.
     * @return array<int,int> Ветви за пределами снятых устаревших выборов.
     */
    public function select_page_assignments(array $choices, array $branches): array {
        $this->withheldassignments = [];
        foreach ($choices as $nodeid => $assignmentid) {
            if ($this->named_assignment($nodeid, $assignmentid, $branches[$nodeid] ?? null) === null) {
                $this->withheldassignments[$nodeid] = true;
                unset($choices[$nodeid], $branches[$nodeid]);
            }
        }
        $this->select_assignments($choices);
        return $branches;
    }

    /**
     * Запоминает явно выбранные составы, разрешённые текущему субъекту.
     *
     * @param array<int,int> $choices Составы по постоянным ID целей.
     */
    public function select_assignments(array $choices): void {
        foreach ($choices as $nodeid => $assignmentid) {
            if ($this->named_assignment($nodeid, $assignmentid) === null) {
                throw new moodle_exception('assignmentstale', 'mod_smoothlingua');
            }
        }
        ksort($choices, SORT_NUMERIC);
        if ($this->assignmentchoices !== $choices) {
            $this->work = null;
            $this->workcontexts = [];
            $this->speaking = [];
            $this->speakingrows = [];
            $this->answeraccess = [];
        }
        $this->assignmentchoices = $choices;
    }

    /**
     * Ищет конкретный состав в актуальной области субъекта.
     *
     * @param int $target Постоянная цель.
     * @param int $assignmentid Ожидаемый состав.
     * @param int|null $branch Ожидаемая ветвь, когда она указана.
     * @return array|null Допущенный текущий рабочий контекст.
     */
    private function named_assignment(int $target, int $assignmentid, ?int $branch = null): ?array {
        foreach ($this->scopes[$target]['assignments'] ?? [] as $row) {
            if ($row['assignmentid'] === $assignmentid && ($branch === null || $row['branchnodeid'] === $branch)) {
                return $row;
            }
        }
        return null;
    }

    /**
     * Разрешает выбранное или единственное текущее назначение для цели.
     *
     * @param int $target Постоянный ID цели.
     * @param int|null $branch Ограничение на ветвь при прямом входе.
     * @return array|null Точный рабочий контекст пользователя.
     */
    private function selected_assignment(int $target, ?int $branch = null): ?array {
        $rows = $this->scopes[$target]['assignments'] ?? [];
        $requested = $this->assignmentchoices[$target] ?? null;
        if ($requested !== null || $branch !== null) {
            $rows = array_values(array_filter($rows, static fn(array $row): bool =>
                ($requested === null || $row['assignmentid'] === $requested)
                && ($branch === null || $row['branchnodeid'] === $branch)));
        }
        return count($rows) === 1 ? $rows[0] : null;
    }

    /**
     * Определяет, относится ли размещение к ветви совместных работ.
     *
     * @param int $id Проверяемое размещение.
     * @return bool Ветвь управляется назначением.
     */
    private function in_joint_branch(int $id): bool {
        foreach ($this->branchpaths[$id] as $target => $branch) {
            if (!self::is_free_scope($this->scope($target)['state'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Читает точную область текущей ноды или личный ключ вне совместной ветви.
     *
     * @param int $id Проверяемое размещение.
     * @return array|null Совместный ключ, пустой личный ключ или неоднозначный допуск.
     */
    private function work_context(int $id): ?array {
        $context = [];
        foreach ($this->branchpaths[$id] as $target => $branch) {
            if (self::is_free_scope($this->scope($target)['state'])) {
                continue;
            }
            if ($context !== []) {
                return null;
            }
            $targetid = $this->placements[$target]['nodeid'];
            $branchid = $this->placements[$branch]['nodeid'];
            $context = $this->selected_assignment($targetid, $branchid);
            if ($context === null) {
                return null;
            }
        }
        return $context;
    }

    /**
     * Определяет, какая цель управляет речевой задачей.
     *
     * @param int $id Размещение speaking.
     * @return array Решение самостоятельной или родительской цели.
     */
    private function speaking_scope(int $id): array {
        $target = array_key_last($this->branchpaths[$id]);
        return $this->scope($target ?? $id);
    }

    /**
     * Читает нормализованное решение о текущей области.
     *
     * @param int $id Размещение блока variants или самостоятельного speaking.
     * @return array{state:string,branches:list<int>,assignments:list<array>}
     */
    private function scope(int $id): array {
        return $this->scopes[$this->placements[$id]['nodeid']] ?? [
            'state' => 'unavailable',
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
            'contentid' => $this->publication['contentid'],
            'path' => array_reverse($path),
            'ancestry' => array_reverse($ancestry),
            'state' => $scope['state'],
            'branches' => $scope['branches'],
            'selected' => $selected,
            'assignments' => self::assignment_identity($scope, $selected),
            'assignment' => $this->selected_assignment($this->placements[$id]['nodeid'], $selected)['assignmentid'] ?? null,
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
            if ($branch !== null && $assignment['branchnodeid'] !== $branch) {
                continue;
            }
            $result[$assignment['assignmentid']] = [
                $assignment['assignmentid'], $assignment['passno'], $assignment['branchnodeid'], $assignment['roleindex'],
            ];
        }
        ksort($result, SORT_NUMERIC);
        return array_values($result);
    }

    /**
     * Готовит сохранённые работы и speaking-факты для допущенной навигации.
     *
     * @param array<int,true>|null $placements Локальное поддерево либо вся допущенная публикация.
     */
    private function read_page_work(?array $placements = null): void {
        if ($this->work !== null) {
            return;
        }
        $admitted = array_diff_key($placements ?? $this->visible, $this->answerancestors);
        $this->read_speaking($admitted, 'answers');
        $owners = [];
        $contexts = [];
        $responses = [];
        foreach (array_keys($admitted) as $id) {
            $node = $this->placements[$id];
            if ($node['nodetype'] === 'variants') {
                $this->provider_failure('assignment', $this->scope($id)['state'], $node['nodeid']);
            }
            $context = $this->work_context($id);
            if ($context === null) {
                continue;
            }
            if ($this->is_work_owner($id)) {
                $owners[] = $node['nodeid'];
                $contexts[$node['nodeid']] = $context;
            }
            if (in_array($node['nodetype'], self::WIDGETS, true)) {
                $responses[$node['nodeid']] = $this->response_scope($id);
            }
        }
        $this->work = work::read(
            $this->cm,
            $this->publication['lessonid'],
            $this->userid,
            $owners,
            $responses,
            $this->speaking,
            $this->publication['contentversion'],
            $contexts,
        );
        $this->workcontexts = $contexts;
        $this->answeraccess = [];
    }

    /**
     * Определяет самостоятельного владельца сохранённой работы.
     *
     * @param int $id Размещение ноды.
     * @return bool Это целое задание или самостоятельный виджет.
     */
    private function is_work_owner(int $id): bool {
        return ($this->classification[$this->placements[$id]['nodeid']]['kind'] ?? null) === 'task';
    }

    /**
     * Проверяет владельца, допускаемого к собственным действиям и личной истории.
     *
     * @param int $id Размещение владельца.
     * @return bool Владелец доступен действующему актору и не относится к внешней сдаче.
     */
    private function is_action_owner(int $id): bool {
        return isset($this->visible[$id]) && !isset($this->answerancestors[$id]) && $this->is_work_owner($id)
            && $this->placements[$id]['speaking'] !== true && $this->work_context($id) !== null;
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
        $results = assignments::speaking(
            $this->cm, $this->publication, $this->userid, array_values($routes), $purpose, $this->speechprogress,
        );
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
     * Строит точный маршрут речевой задачи или самостоятельного блока вариантов.
     *
     * @param int $id Размещение допущённой speaking-задачи или блока встречи.
     * @return array{0:array,1:string} Маршрут R §2 и безопасное состояние без личных строк.
     */
    private function speaking_route(int $id): array {
        $target = $this->placements[$id];
        $scopeid = null;
        $branch = null;
        $path = [];
        $child = $target;
        for ($parent = $target['parentplacementid']; $parent !== null; $parent = $node['parentplacementid']) {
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
        $assigned = match (true) {
            $scope['state'] === 'free' => [null],
            $scopeid === $id => $scope['assignments'],
            default => $this->speaking_branch_assignments($this->placements[$scopeid]['nodeid'], $branch),
        };
        $state = match ($scope['state']) {
            'preview', 'error', 'unavailable' => $scope['state'],
            default => 'waiting',
        };
        return [[
            'nodeid' => $target['nodeid'],
            'sourceid' => $target['sourceid'],
            'scopeid' => $this->placements[$scopeid]['nodeid'],
            'branchid' => $branch,
            'ownerpath' => array_reverse($path),
            'mode' => $assigned[0]['mode'] ?? 'individual',
            'assignments' => $assigned,
        ], $state];
    }

    /**
     * Возвращает одну выбранную роль для speaking в управляемой ветви.
     *
     * @param int $targetid Постоянный ID блока вариантов.
     * @param int|null $branch Постоянный ID ветви задачи.
     * @return list<array> Точная роль, если её ветвь совпадает.
     */
    private function speaking_branch_assignments(int $targetid, ?int $branch): array {
        if ($branch === null) {
            return [];
        }
        $assignment = $this->selected_assignment($targetid, $branch);
        return $assignment === null ? [] : [$assignment];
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
            'nodeid' => $route['nodeid'],
            'targetnodeid' => $route['scopeid'],
            'branchnodeid' => $route['branchid'],
            'ownerpath' => $route['ownerpath'],
        ];
        foreach ($route['assignments'] as $assignment) {
            $assignmentid = $assignment['assignmentid'] ?? null;
            $key = $keys[serialize($assignmentid)] ?? [];
            if (!array_key_exists('passno', $key) || $key['passno'] !== ($assignment['passno'] ?? null)) {
                return false;
            }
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
     * @param array<int,int>|null $choices Выборы, уже проверенные для запроса действия.
     * @return bool Нода и её данные доступны текущему пользователю.
     */
    private function can_read_placement(int $id, ?array $choices = null): bool {
        if (!isset($this->visible[$id]) || isset($this->interactiveanswers[$id]) || !$this->inside_view_page($id)
                || $this->work_context($id) === null) {
            return false;
        }
        $path = $this->branchpaths[$id] + ($choices ?? $this->displaychoices);
        if (!$this->can_read_steps($id, $path)) {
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
     * Подтверждает допуск ко всем шагам между размещением и корнем урока.
     *
     * @param int $id Проверяемое размещение.
     * @param array<int,int> $path Фактический путь размещения и разрешённые пары.
     * @param bool $useview Временный просмотр имеет силу на том же листе.
     * @return bool Все охватывающие шаги открыты.
     */
    private function can_read_steps(int $id, array $path, bool $useview = true): bool {
        foreach ($this->controlled_step_ancestors($id) as $step => $owner) {
            if (!$this->can_read_step($step, $owner, $path, $useview)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Находит охватывающие пошаговые ограничения, включая шаги за границей ближайшего задания.
     *
     * @param int $id Проверяемое размещение.
     * @return array<int,int> Размещения охватывающих шагов и их владельцев.
     */
    private function controlled_step_ancestors(int $id): array {
        $steps = [];
        for ($current = $id; $current !== null; $current = $this->placements[$current]['parentplacementid']) {
            $owner = $this->tasks[$current] ?? null;
            if ($this->placements[$current]['nodetype'] === 'step' && isset($this->ownersteps[$owner])) {
                $steps[$current] = $owner;
            }
        }
        return array_reverse($steps, true);
    }

    /**
     * Ограничивает предъявленный просмотр тем листом, для которого он был выдан.
     *
     * @param int $id Размещение материала.
     * @return bool Лист совпадает либо предъявленного просмотра нет.
     */
    private function inside_view_page(int $id): bool {
        if ($this->viewnonce === null) {
            return true;
        }
        $view = self::session_views()[$this->viewnonce];
        $page = $this->find_page(null, $view['page']);
        return $page !== null && $this->placements[$id]['pageid'] === $page['pageid'];
    }

    /**
     * Подтверждает допуск первого, текущего либо точно принятого шага.
     *
     * @param int $id Размещение шага.
     * @param int $owner Размещение владельца.
     * @param array<int,int> $path Точный путь читаемого потомка и подтверждённые выбранные пары.
     * @param bool $useview Можно использовать состояние действующего просмотра этого листа.
     * @return bool Доступ к материалам шага в текущем чтении.
     */
    private function can_read_step(int $id, int $owner, array $path, bool $useview): bool {
        $state = $useview ? $this->display_work_state($owner, $path) : null;
        if ($state !== null) {
            if ($owner === $this->incompleteworkowner && $state['stepid'] !== null) {
                return $state['stepid'] === $this->placements[$id]['nodeid'];
            }
            if ($owner !== $this->incompleteworkowner) {
                return $this->step_in_view_state($id, $state);
            }
        }
        if ($state === null) {
            $saved = $this->accepted_route($this->placements[$owner]['nodeid']);
            if ($this->saved_step_matches($id, $saved, $path)) {
                return true;
            }
            if (!$this->preview && $saved !== null
                    && $this->baseline_matches($saved, $owner, $this->source_route($this->local_work_choices($owner, $path)))) {
                return false;
            }
        }
        return $this->is_first_step($id, $owner, $path, $this->visible);
    }

    /**
     * Подтверждает шаг из последней итоговой сдачи, живого просмотра или начальной структуры.
     *
     * @param int $id Размещение шага.
     * @param int $owner Размещение его владельца.
     * @param array<int,int> $path Допущённый путь потомка.
     * @param array|null $saved Доказательство последней итоговой сдачи этого владельца.
     * @param array<int,true> $admitted Размещения выбранной топологии листа.
     * @param bool $useview Учитывать временное состояние исходной страницы.
     * @return bool Шаг доступен для выбора полей выгрузки.
     */
    private function export_step(int $id, int $owner, array $path, ?array $saved, array $admitted, bool $useview): bool {
        if ($this->saved_step_matches($id, $saved, $path)) {
            return true;
        }
        $state = $useview ? $this->display_work_state($owner, $path) : null;
        if ($state !== null && $state['workversion'] === 0) {
            // Принятые шаги уже проверены по свежей сдаче, стартовый просмотр подтверждает только активный шаг.
            return $state['stepid'] === $this->placements[$id]['nodeid'];
        }
        if ($state !== null && $state['workversion'] > 0) {
            $route = self::route_map($this->source_route($path));
            if (self::compatible_paths(self::route_map($state['routing'] ?? $state['route']), $route)) {
                return $this->step_in_view_state($id, $state, $route);
            }
        }
        if ($saved !== null
                && $this->baseline_matches($saved, $owner, $this->source_route($this->local_work_choices($owner, $path)))) {
            return false;
        }
        return $this->is_first_step($id, $owner, $path, $admitted);
    }

    /**
     * Проверяет сохранённый итоговый маршрут охватывающего шага.
     *
     * @param int $id Размещение шага.
     * @param array|null $saved Доказательство итоговой сдачи.
     * @param array<int,int> $path Допущённый путь текущего потомка.
     * @return bool Итоговая сдача подтверждает этот шаг на текущем пути.
     */
    private function saved_step_matches(int $id, ?array $saved, array $path): bool {
        $route = $this->historical_step_route($saved, $id);
        return $route !== null && self::compatible_paths(self::route_map($route), self::route_map($this->source_route($path)));
    }

    /**
     * Проверяет текущий или уже подтверждённый шаг проверенного состояния просмотра.
     *
     * @param int $id Размещение шага.
     * @param array $state Подтверждённое состояние просмотра.
     * @param array<string,string>|null $route Точный путь, когда проверяется потомок для выгрузки.
     * @return bool Шаг допущен в данном представлении.
     */
    private function step_in_view_state(int $id, array $state, ?array $route = null): bool {
        $nodeid = $this->placements[$id]['nodeid'];
        if ($state['stepid'] === $nodeid) {
            return true;
        }
        $accepted = $state['steps'][$nodeid]['route'] ?? null;
        return $accepted !== null && $this->route_covers($accepted, $id)
            && ($route === null || self::compatible_paths(self::route_map($accepted), $route));
    }

    /**
     * Находит первый допустимый шаг на выбранном маршруте в авторском порядке.
     *
     * @param int $id Размещение проверяемого шага.
     * @param int $owner Размещение его владельца.
     * @param array<int,int> $path Допущённый путь потомка.
     * @param array<int,true> $admitted Размещения доступной топологии.
     * @return bool Этот шаг доступен без подтверждённого перехода.
     */
    private function is_first_step(int $id, int $owner, array $path, array $admitted): bool {
        foreach ($this->ownersteps[$owner] as $step) {
            if (isset($admitted[$step]) && self::compatible_paths($this->branchpaths[$step], $path)) {
                return $step === $id;
            }
        }
        return false;
    }

    /**
     * Возвращает текущее состояние для выдачи по подтверждённому пути просмотра.
     *
     * @param int $owner Размещение владельца.
     * @param array<int,int> $path Пары размещений от корня и выбранные панели.
     * @return array|null Состояние допущенного владельца или чтение без действий.
     */
    private function display_work_state(int $owner, array $path): ?array {
        if ($this->viewnonce === null || !$this->is_action_owner($owner)) {
            return null;
        }
        $view = self::session_views()[$this->viewnonce];
        $ownerid = $this->placements[$owner]['nodeid'];
        if (!array_key_exists($ownerid, $view['baselines'])) {
            throw new moodle_exception('lessonchanged', 'mod_smoothlingua');
        }
        $localchoices = $this->local_work_choices($owner, $path);
        $steps = [];
        foreach ($this->ownersteps[$owner] ?? [] as $id) {
            if (isset($this->visible[$id]) && self::compatible_paths($this->branchpaths[$id], $localchoices)) {
                $node = $this->placements[$id];
                $steps[] = ['stepid' => $node['nodeid'], 'sourceid' => $node['sourceid']];
            }
        }
        $route = $this->source_route($localchoices);
        [$key, $state] = $this->find_work_state($view, $owner, $route, $steps);
        if (isset($view['states'][$ownerid][$key])) {
            return $state;
        }
        // Общий заголовок владельца не лежит внутри его ветвей. Проецируем подтверждённый маршрут,
        // только если показанный выбор ещё совместим с ним.
        $choices = self::route_map($route);
        foreach ($view['states'][$ownerid] ?? [] as $candidate) {
            if ($this->work_state_matches($candidate, $choices)) {
                return $candidate;
            }
        }
        return $state;
    }

    /**
     * Выбирает пары предков и локальных вариантов этого владельца.
     *
     * @param int $owner Размещение владельца.
     * @param array<int,int> $path Подтверждённые выбранные пары.
     * @return array<int,int> Пары области владельца в исходном порядке.
     */
    private function local_work_choices(int $owner, array $path): array {
        return array_filter(
            $path,
            fn(int $block): bool => isset($this->branchpaths[$owner][$block]) || ($this->tasks[$block] ?? null) === $owner,
            ARRAY_FILTER_USE_KEY,
        );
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
        if ($requirement['owner'] === $this->incompleteworkowner) {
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
        $path = $this->branchpaths[$keyplacementid] + $this->displaychoices;
        $state = $this->display_work_state($requirement['owner'], $path);
        if ($state !== null) {
            $proof = $requirement['step'] === null ? ($state['finalized'] ? $state : null)
                : ($state['steps'][$this->placements[$requirement['step']]['nodeid']] ?? null);
            if ($proof === null || !$this->route_covers($proof['route'], $keyplacementid)) {
                return $this->answeraccess[$keyplacementid] = false;
            }
            if ($state['workversion'] > 0) {
                return $this->answeraccess[$keyplacementid] = true;
            }
        }
        return $this->answeraccess[$keyplacementid] = $this->has_historical_answers($keyplacementid, $requirement);
    }

    /**
     * Различает итоговый ключ, ключ вложенного виджета и отдельно подтверждаемый шаг.
     *
     * @param int $id Размещение авторского Answers.
     * @return array{owner:int,response:?int,step:?int}|null Допустимый источник доказательства.
     */
    private function answer_requirement(int $id): ?array {
        $widget = null;
        $step = null;
        for ($parent = $this->placements[$id]['parentplacementid']; $parent !== null; $parent = $node['parentplacementid']) {
            $node = $this->placements[$parent];
            $step ??= $node['nodetype'] === 'step' ? $parent : null;
            if ($node['nodetype'] === 'task') {
                return ['owner' => $parent, 'response' => $widget, 'step' => $step];
            }
            if ($widget === null && in_array($node['nodetype'], self::WIDGETS, true)) {
                $widget = $parent;
            }
        }
        return $widget === null ? null : ['owner' => $widget, 'response' => null, 'step' => null];
    }

    /**
     * Сверяет историческое доказательство с точным авторским ключом в текущей топологии.
     *
     * @param int $key Размещение ключа.
     * @param array $requirement Ближайшие владелец, виджет и шаг этого ключа.
     * @return bool История подтверждает именно этот ключ.
     */
    private function has_historical_answers(int $key, array $requirement): bool {
        $ownerid = $this->placements[$requirement['owner']]['nodeid'];
        if (!$this->has_accepted_work($ownerid, $requirement['response'])) {
            return false;
        }
        $route = $this->accepted_route($ownerid);
        if ($requirement['step'] !== null) {
            $steproute = $this->historical_step_route($route, $requirement['step']);
            return $steproute !== null && $this->route_covers($steproute, $key);
        }
        if ($route === null) {
            return $this->branchpaths[$key] === $this->branchpaths[$requirement['owner']]
                && $this->placements[$requirement['owner']]['stepped'] !== true;
        }
        return $this->route_covers($route['route'], $key);
    }

    /**
     * Подтверждает все пары текущего материала данными принятого действия.
     *
     * @param list<array> $route Переносимый маршрут доказательства.
     * @param int $id Размещение проверяемого материала.
     * @return bool Каждый предок-вариант присутствует с той же ветвью.
     */
    private function route_covers(array $route, int $id): bool {
        $known = self::route_map($route);
        foreach ($this->branchpaths[$id] as $block => $branch) {
            if (($known['id:' . $this->placements[$block]['sourceid']] ?? null) !== $this->placements[$branch]['sourceid']) {
                return false;
            }
        }
        return true;
    }

    /**
     * Возвращает исторический маршрут точного шага с тем же родством вариантов.
     *
     * @param array|null $saved Подтверждённая попытка владельца.
     * @param int $step Размещение шага.
     * @return list<array>|null Доказанный путь принятого шага.
     */
    private function historical_step_route(?array $saved, int $step): ?array {
        foreach ($saved['steps'] ?? [] as $entry) {
            if ($entry['stepid'] === $this->placements[$step]['sourceid'] && $this->route_covers($entry['route'], $step)) {
                return $entry['route'];
            }
        }
        return null;
    }

    /**
     * Возвращает серверный маршрут той же итоговой попытки, которая доказывает сдачу.
     *
     * @param int $ownerid Постоянный ID владельца.
     * @return array|null Сохранённое доказательство маршрута, если оно имеется.
     */
    private function accepted_route(int $ownerid): ?array {
        if ($this->work !== null) {
            return $this->work['accepted'][$ownerid]['steps'] ?? null;
        }
        $this->read_direct_proof($ownerid, null);
        return $this->directroutes[$ownerid] ?? null;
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
        $context = $this->work_context($this->nodeplacements[$ownerid]);
        $proof = work::answer_proofs(
            $this->cm, $this->publication['lessonid'], $this->userid, [$ownerid], $nodes, true, [$ownerid => $context],
        );
        if (!$hasattempt) {
            $this->directattempts[$ownerid] = $proof['accepted'][$ownerid] ?? null;
            $this->directroutes[$ownerid] = $proof['steps'][$ownerid] ?? null;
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
            if ($this->viewnonce !== null && $this->uses_view_proof($id)) {
                self::locate_files($data[$id]['data'], $this->viewnonce);
            }
        }
        return $selection + ['data' => $data, 'titles' => $titles, 'action' => $action];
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
            'work' => $this->display_node_work($id, $node),
            'completed' => $this->is_completed($id),
            'altcandidate' => $altplacement !== null && isset($projection['placements'][$altplacement]) ? $alt : null,
        ];
        if ($node['nodetype'] === 'multifill' && $node['checkable'] === false && !isset($this->answerancestors[$id])
                && $this->viewnonce !== null && $this->is_action_owner($this->tasks[$id] ?? $id)) {
            $display['editorcontext'] = $this->answer_editor_context();
        }
        if (isset($this->headingordinals[$id])) {
            $display['headingordinal'] = $this->headingordinals[$id];
        }
        if ($this->uses_view_proof($id)) {
            $display['viewnonce'] = $this->viewnonce;
        }
        if ($this->viewnonce !== null && $this->is_action_owner($id)) {
            $display['exportanswers'] = isset($projection['exportmenus'][$id]);
            $display['exportfree'] = $projection['exportmenus'][$id] ?? [];
            $display['workstate'] = $this->display_work_state($id, $this->branchpaths[$id] + $this->displaychoices);
            $saved = $this->work['accepted'][$node['nodeid']] ?? null;
            if ($id !== $this->incompleteworkowner && $saved !== null
                    && $saved['attemptid'] === ($display['workstate']['attemptid'] ?? null)) {
                $display['workresultattemptid'] = $saved['attemptid'];
                $display['workresult'] = $saved['result'] ?? null;
                if ($display['work'] !== null) {
                    $display['work']['attemptid'] = $saved['attemptid'];
                }
            }
            unset(
                $display['workstate']['requests'], $display['workstate']['guards'], $display['workstate']['routing'],
                $display['workstate']['baselineattemptid'],
            );
            if ($id === $this->incompleteworkowner) {
                $display['workstate'] = array_replace($display['workstate'], [
                    'stepid' => null, 'steps' => [], 'actions' => [], 'outcome' => null, 'responses' => [], 'finalized' => false,
                    'route' => $this->source_route($this->displaychoices), 'attemptid' => null, 'workversion' => null,
                ]);
            }
            $display['workstepped'] = $node['stepped'] === true;
            $assignment = $this->work_context($id);
            $display['workassignment'] = array_intersect_key($assignment, ['assignmentid' => true, 'passno' => true]);
            if ($this->preview) {
                $display['completed'] = $display['workstate']['completed'] ?? false;
            }
        }
        if (isset($projection['variants'][$id])) {
            $display += $this->project_variant($projection['variants'][$id], $projection);
            if ($projection['action'] === 'page' && $display['assignmentstate'] === 'assigned'
                    && !isset($this->answerancestors[$id])) {
                [$route] = $this->speaking_route($id);
                $display['meetingurl'] = assignments::meeting_url($this->cm, $this->publication, $this->userid, $route);
            }
            $branchid = $display['selectedbranch'];
            $branch = $this->nodeplacements[$branchid ?? 0] ?? 0;
            $selected = $this->selected_assignment($node['nodeid'], $branchid);
            if ($projection['action'] === 'page' && $branchid !== null && $selected !== null
                    && !$selected['complete'] && $this->viewnonce !== null && $this->action_mode() === 'learner'
                    && isset($projection['placements'][$branch]) && $this->can_mark_material($branch)) {
                $display['materialmarker'] = $this->material_marker($selected);
                $display['materialassignment'] = $selected['assignmentid'];
            }
        }
        if ($node['nodetype'] === 'task' && $node['speaking'] === true) {
            $speaking = $this->speaking[$node['nodeid']] ?? [];
            $display['speakingstate'] = $speaking['state'] ?? null;
            $display['speakingrows'] = $speaking['rows'] ?? [];
            if ($projection['action'] === 'page') {
                $display['meetingurl'] = $speaking['meetingurl'] ?? null;
            }
            $display['assignmentrows'] = $this->scopes[$node['nodeid']]['assignments'] ?? [];
            if (isset($display['work']['status'])) {
                $display['work']['status']['completed'] = $display['completed'];
            }
        }
        if (!empty($display['assignmentrows']) && $this->action_mode() === 'learner') {
            foreach ($display['assignmentrows'] as &$assignment) {
                if ($assignment['passcount'] > 1) {
                    $result = review_result::for_assignment($this->cm, $this->userid, $assignment['assignmentid']);
                    $assignment['detailsurl'] = $result['detailsurl'] ?? null;
                }
            }
            unset($assignment);
        }
        return $display;
    }

    /**
     * Совмещает последний учебный результат и подтверждённый ввод этого просмотра.
     *
     * @param int $id Размещение виджета или владельца.
     * @param array $node Метаданные размещения.
     * @return array|null Отображаемое состояние полей, результата и ручных статусов.
     */
    private function display_node_work(int $id, array $node): ?array {
        $saved = $this->preview ? null : ($this->work['work'][$node['nodeid']] ?? null);
        if (isset($saved['historicalwork']) && !$this->can_read_history_owner($node['nodeid'])) {
            $saved['historicalwork'] = null;
        }
        if ($this->viewnonce === null || !in_array($node['nodetype'], [...self::WIDGETS, 'task'], true)) {
            return $saved;
        }
        $owner = $this->tasks[$id] ?? $id;
        if ($owner === $this->incompleteworkowner) {
            return null;
        }
        $state = $this->display_work_state($owner, $this->branchpaths[$id] + $this->displaychoices);
        if ($state === null) {
            return $saved;
        }
        $stepid = isset($this->steps[$id]) ? $this->placements[$this->steps[$id]]['nodeid'] : null;
        $responses = $stepid === null ? $state['responses'] : ($state['steps'][$stepid]['responses'] ?? []);
        $display = submission::display_responses($responses)[$node['nodeid']] ?? null;
        if ($display !== null) {
            return array_replace($display, ['status' => $saved['status'] ?? null]);
        }
        if ($owner === $this->workvariantowner && $saved !== null && !$saved['historical']
                && !$this->history_matches_work_variant($owner)) {
            return null;
        }
        if ($state['reset'] && !$state['finalized']) {
            return $saved !== null && $saved['status'] !== null ? [
                'status' => $saved['status'], 'editable' => true, 'values' => [], 'result' => null,
            ] : null;
        }
        if ($saved !== null && !$state['finalized']) {
            $saved['editable'] = true;
        }
        return $saved;
    }

    /**
     * Разрешает сведения о прежнем владельце только при самостоятельном доступе к его размещению.
     *
     * @param int $nodeid Постоянный ID виджета с личной историей.
     * @return bool Допустимы имя и дата прежней работы.
     */
    private function can_read_history_owner(int $nodeid): bool {
        $formerid = $this->work['historicalowners'][$nodeid] ?? 0;
        $former = $this->nodeplacements[$formerid] ?? 0;
        if (!isset($this->visible[$former]) || isset($this->answerancestors[$former]) || !$this->is_work_owner($former)
                || $this->work_context($former) !== $this->work_context($this->nodeplacements[$nodeid])) {
            return false;
        }
        if ($this->inside_view_page($former)) {
            return $this->can_read_placement($former);
        }
        return $this->can_read_steps($former, $this->branchpaths[$former], useview: false);
    }

    /**
     * Сверяет маршрут последней постоянной сдачи с выбранным путём карточки.
     *
     * @param int $owner Размещение владельца локального фрагмента.
     * @return bool Сохранённые поля относятся к тому же выбранному маршруту.
     */
    private function history_matches_work_variant(int $owner): bool {
        $saved = $this->work['accepted'][$this->placements[$owner]['nodeid']]['steps'] ?? null;
        if ($saved === null) {
            return $this->displaychoices == $this->branchpaths[$owner] && $this->placements[$owner]['stepped'] !== true;
        }
        return self::compatible_paths(self::route_map($saved['route']), self::route_map($this->source_route($this->displaychoices)));
    }

    /**
     * Определяет, использован ли временный прогресс для выдачи этого материала.
     *
     * @param int $id Размещение допущенного материала.
     * @return bool Ссылки должны предъявлять локатор текущего просмотра.
     */
    private function uses_view_proof(int $id): bool {
        if ($this->viewnonce === null) {
            return false;
        }
        if ($this->in_joint_branch($id)) {
            return true;
        }
        $owners = $this->controlled_step_ancestors($id);
        if (isset($this->answerancestors[$id])) {
            $owner = $this->answer_requirement($this->answerancestors[$id])['owner'] ?? null;
            if ($owner !== null) {
                $owners[] = $owner;
            }
        }
        $path = $this->branchpaths[$id] + $this->displaychoices;
        foreach (array_unique($owners) as $owner) {
            $state = $this->display_work_state($owner, $path);
            if (($state['workversion'] ?? 0) > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Добавляет локатор только ссылкам на уже допущенные временные вложения.
     *
     * @param list<array> $data Данные допущенной ноды.
     * @param string $nonce Действующий локатор текущего просмотра.
     */
    private static function locate_files(array &$data, string $nonce): void {
        foreach ($data as &$part) {
            if ($part['datatype'] === 'collection') {
                self::locate_files($part['value'], $nonce);
            } else if ($part['datatype'] === 'media') {
                foreach (['url', 'downloadurl'] as $field) {
                    if ($part['value'][$field] instanceof \moodle_url) {
                        $part['value'][$field]->param('viewnonce', $nonce);
                    }
                }
            }
        }
        unset($part);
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
