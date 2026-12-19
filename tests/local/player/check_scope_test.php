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

declare(strict_types=1);

namespace mod_smoothlingua\local\player;

use advanced_testcase;
use context_module;
use core\exception\moodle_exception;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\content\asset_file;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\multifill_markup;
use mod_smoothlingua\local\content\text_storage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;
use stored_file;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Проверяет привязку действий и прямого чтения к допущенной работе и просмотру.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(snapshot::class)]
#[CoversClass(submission::class)]
#[CoversClass(asset_file::class)]
final class check_scope_test extends advanced_testcase {
    use assignment_fixture;

    /** @var stdClass Участник с учебными правами. */
    private stdClass $student;
    /** @var int Порядок размещения внутри страницы. */
    private int $nodesort = 0;

    /** Создаёт обычный видимый CM со связью на урок и текущую ревизию. */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        $this->resetAfterTest();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/group/lib.php');
        require_once($CFG->dirroot . '/mod/smoothlingua/lib.php');
        $this->courseid = (int) $this->getDataGenerator()->create_course()->id;
        $this->student = $this->enrolled('student');
        $sourceid = 'lesson-' . $this->courseid;
        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->courseid, 'sourceid' => text_storage::encode($sourceid),
            'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $this->courseid, 'lessonid' => $this->lessonid, 'name' => $sourceid,
            'intro' => '', 'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $this->cmid = (int) add_course_module((object) [
            'course' => $this->courseid, 'instance' => $instanceid, 'groupmode' => VISIBLEGROUPS,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($this->courseid, $this->cmid, 0);
        $this->publish();
        $this->setUser($this->student);
    }

    /** Зачисляет отдельного участника со штатной ролью Moodle. */
    private function enrolled(string $role): stdClass {
        $generator = $this->getDataGenerator();
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $this->courseid, $role);
        return $user;
    }

    /** Переключает текущую публикацию, сохраняя прежние записи истории. */
    private function publish(int $version = 1): void {
        global $DB;
        $this->contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $this->lessonid, 'version' => $version, 'formatversion' => '1.0',
            'renderformat' => 'multifill', 'title' => 'v' . $version, 'linecount' => 1,
            'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $this->contentid, ['id' => $this->lessonid]);
    }

    /** Помещает страницу в дерево текущей ревизии. */
    private function page(string $sourceid = 'page', int $order = 0): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_page', [
            'contentid' => $this->contentid, 'sourceid' => text_storage::encode($sourceid),
            'sourcekey' => hash('sha256', $sourceid), 'sortindex' => $order,
        ]);
    }

    /** Размещает постоянную ноду с точным авторским идентификатором. */
    private function node(
        int $pageid,
        string $type,
        ?stdClass $parent = null,
        array $flags = [],
        ?string $sourceid = null,
    ): stdClass {
        global $DB;
        $order = $this->nodesort++;
        $sourceid ??= $type . '-' . $order;
        $key = ['lessonid' => $this->lessonid, 'sourcekey' => hash('sha256', $sourceid)];
        $nodeid = $DB->get_field('smoothlingua_node', 'id', $key);
        if ($nodeid === false) {
            $nodeid = $DB->insert_record('smoothlingua_node', $key + ['sourceid' => text_storage::encode($sourceid)]);
        }
        $placementid = $DB->insert_record('smoothlingua_nodecontent', [
            'nodeid' => $nodeid, 'contentid' => $this->contentid, 'pageid' => $pageid,
            'parentid' => $parent?->placementid, 'nodetype' => $type, 'sortindex' => $order,
        ] + $flags);
        return (object) ['id' => (int) $nodeid, 'placementid' => (int) $placementid, 'sourceid' => $sourceid];
    }

    /** Создаёт одну опубликованную часть данных. */
    private function data(
        stdClass $node,
        int $order,
        string $type,
        ?string $role,
        ?string $value = null,
        ?int $parent = null,
    ): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $node->placementid, 'parentid' => $parent, 'sortindex' => $order,
            'datatype' => $type, 'datarole' => $role, 'textvalue' => $value === null ? null : text_storage::encode($value),
            'hint' => '',
        ]);
    }

    /** Добавляет единственную альтернативу к опорной записи виджета. */
    private function key(int $dataid, string $value): void {
        global $DB;
        $DB->insert_record('smoothlingua_answerkey', [
            'dataid' => $dataid, 'sortindex' => 0, 'answertext' => text_storage::encode($value),
        ]);
    }

    /** Даёт переключаемой ветви отображаемый заголовок. */
    private function variant(int $pageid, stdClass $parent): stdClass {
        $variant = $this->node($pageid, 'variant', $parent);
        $this->data($variant, 0, 'text', 'title', $variant->sourceid);
        return $variant;
    }

    /** Создаёт вопрос с единственным полем и эталоном. */
    private function question(int $pageid, ?stdClass $parent = null, ?string $sourceid = null): stdClass {
        $question = $this->node($pageid, 'question', $parent, ['checkable' => 1], $sourceid);
        $this->key($this->data($question, 0, 'text', 'body', $question->sourceid), '1');
        return $question;
    }

    /** Создаёт двухэлементную коллекцию с исходными номерами, отличными от sortindex. */
    private function collection(stdClass $node, int $order, string $role, string $member): array {
        $parent = $this->data($node, $order, 'collection', $role);
        $entries = [];
        foreach ([2, 4] as $offset) {
            $entries[] = $this->data($node, $order + $offset, 'text', $member, (string) $offset, $parent);
        }
        return $entries;
    }

    /** Добавляет структуру виджета по его опубликованному типу. */
    private function widget(int $pageid, string $type, stdClass $owner): stdClass {
        $node = $this->node($pageid, $type, $owner, ['checkable' => 1]);
        if ($type === 'multifill') {
            $placeholder = multifill_markup::PLACEHOLDER;
            $this->data($node, 0, 'text', 'body', $placeholder);
            $this->key($this->data($node, multifill_markup::GAP_SORT_BASE, 'text', 'gap', $placeholder), '1');
            return $node;
        }
        if ($type !== 'ordering') {
            [$first] = $this->collection($node, 0, 'options', 'option');
            if ($type !== 'matching') {
                $this->key($first, '2');
                return $node;
            }
        }
        foreach ($this->collection($node, 10, 'items', 'item') as $index => $item) {
            $this->key($item, $type === 'matching' ? '2' : (string) ($index + 1));
        }
        return $node;
    }

    /** Возвращает новый снимок с настоящим modinfo текущего пользователя. */
    private function read(bool $foraction = false): snapshot {
        global $USER;
        [, $cm] = get_course_and_cm_from_cmid($this->cmid, 'smoothlingua');
        return snapshot::read($cm, context_module::instance($this->cmid), (int) $USER->id, $foraction);
    }

    /** Подготавливает запрос с нулевой версией из открытого просмотра. */
    private function request(stdClass $owner, ?stdClass $step = null): array {
        $page = hash('sha256', 'page');
        $viewnonce = $this->read()->open_view($page);
        $this->assertIsString($viewnonce);
        $request = [
            'operation' => $step === null ? 'submit' : 'check', 'page' => $page, 'contentid' => $this->contentid,
            'viewnonce' => $viewnonce, 'ownerid' => $owner->id, 'workversion' => 0, 'requestid' => $this->nonce(),
            'managedchoices' => [], 'freechoices' => [], 'input' => [],
        ];
        return $step === null ? $request : $request + ['stepid' => $step->id];
    }

    /** Обозначает отдельное намерение или неизвестный просмотр. */
    private function nonce(): string {
        return bin2hex(random_bytes(16));
    }

    /** Возвращает ввод по точному авторскому ID, без числового приведения. */
    private function answer(stdClass $node, string $value = '1'): array {
        return ['nodeid' => $node->sourceid, 'values' => [['inputindex' => 1, 'textvalue' => $value]]];
    }

    /** Проверяет конкретный публичный отказ допуска. */
    private function assert_refused(callable $action, string ...$codes): void {
        try {
            $action();
            self::fail('Ожидался отказ допуска.');
        } catch (moodle_exception $exception) {
            self::assertContains($exception->errorcode, $codes);
        }
    }

    /** Отклонённый источник не появляется в ответе и не создаёт учебную запись. */
    private function assert_input_refused(array $request, stdClass $outside): void {
        global $DB;
        $request['input'] = [$this->answer($outside)];
        $result = submission::execute($this->read(foraction: true), $request);
        self::assertSame('error', $result['state']);
        self::assertSame('requesterror', $result['kind']);
        self::assertSame('outsidescope', $result['reason']);
        self::assertArrayNotHasKey('nodeid', $result);
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['nodeid' => $request['ownerid']]));
    }

    /** Частичный ввод даёт область из всех шести видов, включая пропущенные проверяемые виджеты. */
    public function test_partial_scope_contains_all_authorised_widgets(): void {
        $pageid = $this->page();
        $owner = $this->node($pageid, 'task');
        $question = $this->question($pageid, $owner, '01');
        $expected = ['question' => $question];
        foreach (['multifill', 'singleChoice', 'multipleChoice', 'matching', 'ordering'] as $type) {
            $expected[$type] = $this->widget($pageid, $type, $owner);
        }
        $request = $this->request($owner);
        $request['input'] = [$this->answer($question)];
        $scope = $this->read(foraction: true)->check_scope($request);
        self::assertSame($this->cmid, $scope['cmid']);
        self::assertSame($this->contentid, $scope['contentid']);
        self::assertSame($owner->id, $scope['ownerid']);
        self::assertSame('learner', $scope['mode']);
        self::assertSame(array_keys($expected), array_column($scope['widgets'], 'nodetype'));
        self::assertSame(array_column($expected, 'sourceid'), array_column($scope['widgets'], 'sourceid'));
        self::assertSame(array_column($expected, 'id'), array_column($scope['widgets'], 'nodeid'));
        self::assertSame(array_column($expected, 'placementid'), array_column($scope['widgets'], 'placementid'));
        self::assertSame(array_fill(0, count($expected), true), array_column($scope['widgets'], 'checkable'));
    }

    /** Родство выбранных вариантов и ближайший владелец определяют области сдачи. */
    public function test_nested_free_branch_and_nearest_owner_limit_scope(): void {
        $pageid = $this->page();
        $owner = $this->node($pageid, 'task');
        $common = $this->question($pageid, $owner);
        $block = $this->node($pageid, 'variants', $owner);
        $left = $this->variant($pageid, $block);
        $inner = $this->node($pageid, 'variants', $left);
        $leaf = $this->variant($pageid, $inner);
        $selected = $this->question($pageid, $leaf);
        $other = $this->variant($pageid, $block);
        $outside = $this->question($pageid, $other);
        $nested = $this->node($pageid, 'task', $leaf);
        $nestedfield = $this->question($pageid, $nested);
        $request = $this->request($owner);
        $request['freechoices'] = [
            ['blockid' => $block->id, 'branchid' => $left->id],
            ['blockid' => $inner->id, 'branchid' => $leaf->id],
        ];
        $request['input'] = [$this->answer($common)];

        $scope = $this->read(foraction: true)->check_scope($request);
        self::assertSame([$common->id, $selected->id], array_column($scope['widgets'], 'nodeid'));
        $this->assert_refused(fn() => $this->read(foraction: true)->submission_owner($selected->id), 'accessdenied');
        $wrongpath = $request;
        $wrongpath['freechoices'][0]['branchid'] = $other->id;
        $this->assert_refused(fn() => $this->read(foraction: true)->check_scope($wrongpath), 'accessdenied');

        $this->assert_input_refused($request, $outside);
        $this->assert_input_refused($request, $nestedfield);
    }

    /** Локальный выбор обновляет одну карточку и сохраняет состояние предыдущего маршрута. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_native_work_variant_fragment_keeps_other_route_state(bool $differentsteps): void {
        global $DB;

        $pageid = $this->page();
        $owner = $this->node($pageid, 'task', flags: ['stepped' => 1]);
        $shared = $differentsteps ? null : $this->node($pageid, 'step', $owner);
        $block = $this->node($pageid, 'variants', $shared ?? $owner);
        $left = $this->variant($pageid, $block);
        $leftstep = $shared ?? $this->node($pageid, 'step', $left);
        $leftfield = $this->question($pageid, $shared === null ? $leftstep : $left);
        $right = $this->variant($pageid, $block);
        $rightstep = $shared ?? $this->node($pageid, 'step', $right);
        $rightfield = $this->question($pageid, $shared === null ? $rightstep : $right);
        $key = $this->node($pageid, 'answerKey', $leftstep);
        $this->data($key, 0, 'text', 'body', $key->sourceid);
        $request = $this->request($owner, $leftstep);
        $request['freechoices'] = [['blockid' => $block->id, 'branchid' => $left->id]];
        $request['input'] = [$this->answer($leftfield, '0')];
        $checked = submission::execute($this->read(foraction: true), $request);
        self::assertSame('accepted', $checked['state']);
        self::assertContains('redostep', $checked['actions']);
        $redo = array_replace($request, [
            'operation' => 'redostep', 'workversion' => $checked['workversion'], 'requestid' => $this->nonce(), 'input' => [],
        ]);
        $before = $this->read(foraction: true)->check_scope($redo);

        $html = $this->work_variant_fragment($request, $block->id, $right->id);
        self::assertStringContainsString('data-sl-work-response', $html);
        self::assertSame(1, substr_count($html, 'data-sl-work-owner="' . $owner->id . '"'));
        self::assertStringContainsString('data-sl-node-source="' . $rightfield->sourceid . '"', $html);
        self::assertStringContainsString('data-sl-work-action="check"', $html);
        self::assertStringNotContainsString('data-sl-work-action="redostep"', $html);
        self::assertStringNotContainsString($key->sourceid, $html);
        self::assertStringNotContainsString('aria-current="page"', $html);
        self::assertEquals($before, $this->read(foraction: true)->check_scope($redo));
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['nodeid' => $owner->id]));

        $reset = submission::execute($this->read(foraction: true), $redo);
        self::assertSame('accepted', $reset['state']);
        $rightrequest = array_replace($request, [
            'stepid' => $rightstep->id, 'freechoices' => [['blockid' => $block->id, 'branchid' => $right->id]], 'input' => [],
        ]);
        $this->assert_fresh_other_route($rightrequest, $rightfield, $key);
        $resubmit = array_replace($request, [
            'workversion' => $reset['workversion'], 'requestid' => $this->nonce(), 'input' => [$this->answer($leftfield)],
        ]);
        $finished = submission::execute($this->read(foraction: true), $resubmit);
        self::assertSame('accepted', $finished['state']);
        self::assertNotNull($finished['attemptid']);
        $restart = array_replace($redo, [
            'operation' => 'redo', 'workversion' => $finished['workversion'], 'requestid' => $this->nonce(),
        ]);
        unset($restart['stepid']);
        self::assertSame('accepted', submission::execute($this->read(foraction: true), $restart)['state']);
        $this->assert_fresh_other_route($rightrequest, $rightfield, $key);
        $replay = submission::execute($this->read(foraction: true), $resubmit);
        self::assertSame('replayed', $replay['state']);
        self::assertSame($finished['attemptid'], $replay['attemptid']);
        self::assertSame(1, $DB->count_records('smoothlingua_attempt', ['nodeid' => $owner->id]));
    }

    /** Проверяет исходный шаг и отсутствие результата соседнего маршрута после сброса. */
    private function assert_fresh_other_route(array $request, stdClass $field, stdClass $key): void {
        ['blockid' => $block, 'branchid' => $branch] = $request['freechoices'][0];
        $html = $this->work_variant_fragment($request, $block, $branch);
        self::assertStringContainsString('data-sl-node-source="' . $field->sourceid . '"', $html);
        self::assertStringContainsString('data-sl-work-action="check"', $html);
        self::assertStringNotContainsString($key->sourceid, $html);
        $scope = $this->read(foraction: true)->check_scope($request);
        self::assertSame($request['stepid'], $scope['state']['stepid']);
        self::assertSame([], $scope['state']['steps']);
        self::assertNull($scope['state']['outcome']);
    }

    /** Вызывает чтение с аргументами штатного Fragment API Moodle. */
    private function work_variant_fragment(array $request, int $blockid, int $branchid): string {
        global $CFG, $OUTPUT, $PAGE;
        require_once($CFG->dirroot . '/lib/external/externallib.php');
        $choices = [['blockid' => (string) $blockid, 'branchid' => (string) $branchid]];
        $args = [
            'page' => $request['page'], 'contentid' => (string) $request['contentid'], 'ownerid' => (string) $request['ownerid'],
            'viewnonce' => $request['viewnonce'], 'managedchoices' => '[]',
            'freechoices' => json_encode($choices, JSON_THROW_ON_ERROR),
        ];
        $arguments = [];
        foreach ($args as $name => $value) {
            $arguments[] = ['name' => $name, 'value' => $value];
        }
        [$originalpage, $originaloutput] = [$PAGE, $OUTPUT];
        $PAGE = new \moodle_page();
        $OUTPUT = new \core\output\bootstrap_renderer();
        try {
            return \core_external::get_fragment(
                'mod_smoothlingua',
                'work_variant',
                context_module::instance($this->cmid)->id,
                $arguments,
            )['html'];
        } finally {
            [$PAGE, $OUTPUT] = [$originalpage, $originaloutput];
        }
    }

    /** На исходной версии допускается только первый шаг и его поля. */
    public function test_current_step_binds_scope_and_input(): void {
        $pageid = $this->page();
        $owner = $this->node($pageid, 'task', flags: ['stepped' => 1]);
        $first = $this->node($pageid, 'step', $owner);
        $firstfield = $this->question($pageid, $first);
        $second = $this->node($pageid, 'step', $owner);
        $secondfield = $this->question($pageid, $second);
        $request = $this->request($owner, $first);
        $request['input'] = [$this->answer($firstfield)];

        $scope = $this->read(foraction: true)->check_scope($request);
        self::assertSame($first->id, $scope['stepid']);
        self::assertSame([$firstfield->id], array_column($scope['widgets'], 'nodeid'));
        $later = array_replace($request, ['stepid' => $second->id]);
        $this->assert_refused(fn() => $this->read(foraction: true)->check_scope($later), 'accessdenied', 'workchanged');
        $this->assert_input_refused($request, $secondfield);
    }

    /** Назначенная ветвь допускает вложенную работу после открытия её внешнего шага. */
    public function test_nested_owner_requires_open_ancestor_step(): void {
        global $DB;
        $this->preventResetByRollback();
        $pageid = $this->page();
        $block = $this->node($pageid, 'variants');
        $branch = $this->variant($pageid, $block);
        $this->variant($pageid, $block);
        $outer = $this->node($pageid, 'task', $branch, ['stepped' => 1]);
        $first = $this->node($pageid, 'step', $outer);
        $later = $this->node($pageid, 'step', $outer);
        $nested = $this->node($pageid, 'task', $later);
        $field = $this->question($pageid, $nested);
        $card = $this->node($pageid, 'note', $nested);
        $this->data($card, 0, 'text', 'body', $card->sourceid);
        [$assignment] = $this->managed_assignment($block->id, $branch->id);
        $firstrequest = $this->managed_request($outer, $block->id, $branch->id, $assignment, $first);
        $nestedrequest = array_replace($firstrequest, [
            'operation' => 'submit', 'ownerid' => $nested->id, 'requestid' => $this->nonce(), 'input' => [$this->answer($field)],
        ]);
        unset($nestedrequest['stepid']);
        $this->assert_refused(fn() => $this->read(foraction: true)->check_scope($nestedrequest), 'accessdenied');
        $coordinates = ['page', 'contentid', 'ownerid', 'viewnonce', 'managedchoices', 'freechoices'];
        $fragment = array_intersect_key($nestedrequest, array_fill_keys($coordinates, true));
        $this->assert_refused(fn() => $this->read(foraction: true)->work_variant_page($fragment), 'accessdenied');
        self::assertNull($this->view($firstrequest)->card($card->sourceid));
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['nodeid' => $nested->id]));

        $advance = submission::execute($this->read(foraction: true), $firstrequest);
        self::assertSame('accepted', $advance['state']);
        self::assertSame((string) $later->id, $advance['stepid']);
        $scope = $this->read(foraction: true)->check_scope($nestedrequest);
        self::assertSame($nested->id, $scope['ownerid']);
        self::assertSame([$field->id], array_column($scope['widgets'], 'nodeid'));
        self::assertSame($card->id, $this->view($firstrequest)->card($card->sourceid)['node']['nodeid']);
        $this->assert_nested_receipt_requires_open_ancestor($nestedrequest, $outer->id);
    }

    /** После закрытия охватывающего шага остаётся квитанция о ранее принятой сдаче. */
    private function assert_nested_receipt_requires_open_ancestor(array $request, int $outerid): void {
        global $DB;
        $accepted = submission::execute($this->read(foraction: true), $request);
        self::assertSame('accepted', $accepted['state']);
        self::assertIsString($accepted['attemptid']);
        $replay = submission::execute($this->read(foraction: true), $request);
        self::assertSame('replayed', $replay['state']);
        self::assertSame($accepted['attemptid'], $replay['attemptid']);
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['nodeid' => $outerid]));

        $this->setUser($this->student);
        $fresh = $this->display_page();
        self::assertNotSame($request['viewnonce'], $fresh['viewnonce']);
        $this->assert_refused(
            fn() => $this->read(foraction: true)->submission_owner($request['ownerid'], $fresh['viewnonce']),
            'accessdenied',
        );
        $receipt = submission::execute($this->read(foraction: true), $request);
        self::assertSame('replayed', $receipt['state']);
        self::assertSame($accepted['attemptid'], $receipt['attemptid']);
        self::assertNull($receipt['outcome']);
        self::assertNull($receipt['cardhtml']);
        self::assertSame(1, $DB->count_records('smoothlingua_attempt', ['nodeid' => $request['ownerid']]));
    }

    /** Личный ответ перемещённого поля не раскрывает прежнего владельца в закрытом шаге. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_moved_widget_history_guards_former_owner_in_ancestor_step(bool $formeropen): void {
        $oldpage = $this->page();
        $oldblock = $this->node($oldpage, 'variants');
        $oldbranch = $this->variant($oldpage, $oldblock);
        $oldother = $this->variant($oldpage, $oldblock);
        $former = $this->node($oldpage, 'task', $oldbranch);
        $filed = $this->node($oldpage, 'question', $former, ['checkable' => 1]);
        $text = $filed->sourceid . '-answer';
        $this->key($this->data($filed, 0, 'text', 'body', $filed->sourceid), $text);
        $submitted = time() - DAYSECS;
        [$assignment] = $this->managed_assignment($oldblock->id, $oldbranch->id);
        $this->save_question_history($former->id, $filed->id, $text, $submitted, $assignment);

        $this->publish(2);
        $pageid = $this->page();
        $block = $this->node($pageid, 'variants', sourceid: $oldblock->sourceid);
        $branch = $this->node($pageid, 'variant', $block, sourceid: $oldbranch->sourceid);
        $this->node($pageid, 'variant', $block, sourceid: $oldother->sourceid);
        $outer = $this->node($pageid, 'task', $branch, ['stepped' => 1]);
        $first = $this->node($pageid, 'step', $outer);
        $later = $this->node($pageid, 'step', $outer);
        $formerplace = $this->node($pageid, 'task', $formeropen ? $first : $later, sourceid: $former->sourceid);
        $this->question($pageid, $formerplace);
        $owner = $this->node($pageid, 'task', $branch);
        $moved = $this->question($pageid, $owner, $filed->sourceid);
        self::assertSame($filed->id, $moved->id);
        self::assertNotSame($filed->placementid, $moved->placementid);
        $page = $this->display_page();
        self::assertSame([$block->id => $branch->id], $page['selectedchoices']);
        $owners = array_column($page['nodes'][0]['nodes'][0]['nodes'], null, 'nodeid');
        $widget = $owners[$owner->id]['nodes'][0];
        self::assertSame($moved->id, $widget['nodeid']);
        $history = $widget['work'];
        self::assertTrue($history['historical']);
        self::assertSame([$text], array_column($history['values'], 'textvalue'));
        self::assertSame(['correctunits' => 1, 'totalunits' => 1], $history['result']);
        $expected = $formeropen ? ['ownerlabel' => $former->sourceid, 'timesubmitted' => $submitted] : null;
        self::assertSame($expected, $history['historicalwork']);
    }

    /** Сохраняет итог прежней ревизии для одного проверенного ответа. */
    private function save_question_history(int $ownerid, int $nodeid, string $text, int $submitted, int $assignmentid): void {
        global $DB;
        $attemptid = $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $ownerid, 'userid' => $this->student->id, 'attemptno' => 1, 'contentversion' => 1,
            'iscomplete' => 1, 'timecreated' => $submitted, 'timemodified' => $submitted, 'timesubmitted' => $submitted,
        ]);
        $DB->insert_record('smoothlingua_grpwork', ['attemptid' => $attemptid, 'assignmentid' => $assignmentid, 'passno' => 1]);
        $responseid = $DB->insert_record('smoothlingua_response', [
            'attemptid' => $attemptid, 'nodeid' => $nodeid, 'inputkind' => 'question', 'correctunits' => 1, 'totalunits' => 1,
            'timechecked' => $submitted, 'timecreated' => $submitted, 'timemodified' => $submitted,
        ]);
        $DB->insert_record('smoothlingua_responsevalue', [
            'responseid' => $responseid, 'sortindex' => 0, 'inputindex' => 1, 'textvalue' => text_storage::encode($text),
            'iscorrect' => 1,
        ]);
    }

    /** Читает ученическую страницу через штатную подготовку GET и выдачу нового просмотра. */
    private function display_page(): array {
        [, $cm] = get_course_and_cm_from_cmid($this->cmid, 'smoothlingua');
        $route = ['sourceid' => 'page', 'locator' => null, 'choices' => []];
        return page_view::prepare($cm, $cm->context, (int) $this->student->id, $route, openview: true)['page'];
    }

    /** Повторное чтение с иным назначением не принимает ключ выдачи старой ветви. */
    public function test_managed_choice_uses_current_assignment_and_issued_view_key(): void {
        global $SESSION;
        $pageid = $this->page();
        $block = $this->node($pageid, 'variants');
        $assigned = $this->variant($pageid, $block);
        $owner = $this->question($pageid, $assigned);
        $other = $this->variant($pageid, $block);
        $closed = $this->question($pageid, $other);

        [$assignment, $group] = $this->managed_assignment($block->id, $assigned->id);
        $page = $this->read()->page('page');
        self::assertSame([$block->id => $assigned->id], $page['selectedchoices']);
        $viewkey = $page['viewkeys'][$block->id];
        $request = $this->managed_request($owner, $block->id, $assigned->id, $assignment);
        $request['input'] = [$this->answer($owner)];
        $scope = $this->read(foraction: true)->check_scope($request);
        self::assertSame([$owner->id], array_column($scope['widgets'], 'nodeid'));
        $this->assert_refused(fn() => $this->read(foraction: true)->submission_owner($closed->id), 'accessdenied');

        $views = $SESSION->smoothlinguaviews;
        [$replacement] = $this->managed_assignment($block->id, $assigned->id, $group, swaproles: true);
        $SESSION->smoothlinguaviews = $views;
        self::assertNotSame($assignment, $replacement);
        $this->assert_refused(fn() => $this->read(foraction: true)->check_scope($request), 'lessonchanged');
        $fresh = $this->managed_request($owner, $block->id, $assigned->id, $replacement);
        self::assertNotSame($viewkey, $fresh['managedchoices'][0]['viewkey']);
        $fresh['managedchoices'][0]['viewkey'] = $viewkey;
        $this->assert_refused(fn() => $this->read(foraction: true)->check_scope($fresh), 'lessonchanged');
    }

    /** @return array{int,int} Штатное назначение с заданной тестовой ролью и ID группы. */
    private function managed_assignment(int $target, int $branch, ?int $group = null, bool $swaproles = false): array {
        $this->teacherid ??= (int) $this->enrolled('editingteacher')->id;
        $this->setUser($this->teacherid);
        $group ??= $this->assignment_group([(int) $this->student->id, ...$this->assignment_users(1)]);
        $result = $this->apply_assignment($this->assignment_command($target, 'pair', [$group], $swaproles));
        self::assertSame('saved', $result['status']);
        $assignment = $result['bindings'][0]['assignmentid'];
        $this->choose_pair_role($assignment, $branch);
        $this->setUser($this->student);
        return [$assignment, $group];
    }

    /** Выбирает допустимую перестановку ролей независимо от случайного распределения. */
    private function choose_pair_role(int $assignment, int $branch): void {
        global $DB;
        $roles = $DB->get_records('smoothlingua_grprole', ['assignmentid' => $assignment], 'roleindex');
        self::assertCount(2, $roles);
        $users = array_reverse(array_column($roles, 'userid'));
        foreach ($roles as $role) {
            if ((int) $role->userid === (int) $this->student->id && (int) $role->branchnodeid === $branch) {
                return;
            }
        }
        $DB->delete_records('smoothlingua_grprole', ['assignmentid' => $assignment]);
        foreach ($roles as $role) {
            unset($role->id);
            $role->userid = array_shift($users);
            $DB->insert_record('smoothlingua_grprole', $role);
        }
    }

    /** Возвращает рабочую команду с точной ветвью и канонической связкой назначения. */
    private function managed_request(stdClass $owner, int $block, int $branch, int $assignment, ?stdClass $step = null): array {
        $request = $this->request($owner, $step);
        $viewkey = $this->view($request)->page('page')['viewkeys'][$block];
        $request['managedchoices'] = [['blockid' => $block, 'branchid' => $branch, 'viewkey' => $viewkey]];
        return $request + ['assignmentid' => $assignment, 'passno' => 1];
    }

    /** Проверяет версию работы, локатор просмотра и текущую ревизию отдельно. */
    public function test_scope_rejects_stale_version_nonce_and_publication(): void {
        $pageid = $this->page();
        $owner = $this->question($pageid);
        $request = $this->request($owner);
        $request['input'] = [$this->answer($owner)];
        $this->read(foraction: true)->check_scope($request);
        $future = array_replace($request, ['workversion' => 1]);
        $this->assert_refused(fn() => $this->read(foraction: true)->check_scope($future), 'workchanged');

        $unknown = array_replace($request, ['viewnonce' => $this->nonce()]);
        $this->assert_refused(fn() => $this->read(foraction: true)->check_scope($unknown), 'viewexpired');
        $this->publish(2);
        $newowner = $this->question($this->page(), sourceid: $owner->sourceid);
        self::assertSame($owner->id, $newowner->id);
        self::assertNotSame($owner->placementid, $newowner->placementid);
        $this->assert_refused(fn() => $this->read(foraction: true)->check_scope($request), 'lessonchanged');
        $fresh = $this->request($newowner);
        $fresh['input'] = [$this->answer($newowner)];
        $scope = $this->read(foraction: true)->check_scope($fresh);
        self::assertSame([$newowner->placementid], array_column($scope['widgets'], 'placementid'));
    }

    /** Повреждённая публикация позволяет сверить постоянного владельца и закрывает выдачу. */
    public function test_invalid_renderformat_keeps_stable_owner_identity_and_blocks_display(): void {
        global $DB;
        $owner = $this->question($this->page());
        $this->publish(2);
        $currentowner = $this->question($this->page(), sourceid: $owner->sourceid);
        self::assertSame($owner->id, $currentowner->id);
        self::assertNotSame($owner->placementid, $currentowner->placementid);
        $DB->set_field('smoothlingua_content', 'renderformat', 'invalid-marker', ['id' => $this->contentid]);

        $snapshot = $this->read(foraction: true);
        $identity = $snapshot->submission_owner($owner->id);
        self::assertSame($owner->id, $identity['ownerid']);
        self::assertSame($this->contentid, $identity['contentid']);
        $this->assert_refused(fn() => $snapshot->open_view(hash('sha256', 'page')), 'invalidcontentlink');
        $this->assert_refused(fn() => $this->read()->page('page'), 'invalidcontentlink');
    }

    /** Нативная выдача сессии прекращается после выхода даже для того же участника. */
    public function test_view_nonce_is_local_to_moodle_session(): void {
        $owner = $this->question($this->page());
        $request = $this->request($owner);
        $this->read()->use_view($request['viewnonce'], $request['page']);
        $this->setUser($this->student);
        $this->assert_refused(fn() => $this->read()->use_view($request['viewnonce'], $request['page']), 'viewexpired');
    }

    /** Регистрация семнадцатого просмотра удаляет только самый старый локатор. */
    public function test_view_nonce_limit_keeps_newest_views(): void {
        $owner = $this->question($this->page());
        $views = [];
        for ($index = 0; $index < 17; $index++) {
            $views[] = $this->request($owner);
        }
        $this->assert_refused(fn() => $this->view($views[0]), 'viewexpired');
        $this->view($views[1]);
        $this->view($views[16]);
    }

    /** Предъявленный nonce не заменяет эффективное право Moodle на учебное действие. */
    public function test_action_requires_learner_submit_or_effective_preview(): void {
        global $DB;
        $pageid = $this->page();
        $owner = $this->question($pageid);
        $block = $this->node($pageid, 'variants');
        $branch = $this->variant($pageid, $block);
        $this->variant($pageid, $block);
        $staffonly = $this->question($pageid, $branch, '1');
        $this->teacherid = (int) $this->enrolled('editingteacher')->id;
        $this->setUser($this->teacherid);
        $waiting = $this->apply_assignment($this->assignment_command($block->id, 'pair', waitconfirmed: true));
        self::assertSame('saved', $waiting['status']);
        $this->setUser($this->student);
        $this->assert_refused(fn() => $this->read(foraction: true)->submission_owner($staffonly->id), 'accessdenied');
        $learner = $this->request($owner);
        $context = context_module::instance($this->cmid);
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/smoothlingua:submit', CAP_PROHIBIT, $studentrole, $context->id);
        $this->setUser($this->student);
        self::assertNotNull($this->read()->page('page'));
        self::assertNull($this->read()->open_view($learner['page']));
        $this->assert_refused(fn() => $this->read(foraction: true)->submission_owner($owner->id), 'accessdenied');

        $this->setUser($this->enrolled('editingteacher'));
        self::assertTrue(has_capability('mod/smoothlingua:viewallvariants', $context));
        self::assertFalse(has_capability('mod/smoothlingua:submit', $context));
        $preview = $this->request($staffonly);
        $preview['freechoices'] = [['blockid' => $block->id, 'branchid' => $branch->id]];
        $preview['input'] = [$this->answer($staffonly)];
        $scope = $this->read(foraction: true)->check_scope($preview);
        self::assertSame('preview', $scope['mode']);
        self::assertSame([$staffonly->id], array_column($scope['widgets'], 'nodeid'));
        $result = submission::execute($this->read(foraction: true), $preview);
        self::assertSame('accepted', $result['state']);
        self::assertNull($result['attemptid']);
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['nodeid' => $staffonly->id]));
    }

    /** Минимальный ввод отличает прежний авторский текст от явно отправленной очистки. */
    public function test_minimum_input_accepts_cleared_author_prefill(): void {
        $this->setUser($this->enrolled('editingteacher'));
        set_user_preference('htmleditor', 'textarea');
        $pageid = $this->page();
        $field = $this->node($pageid, 'multifill', flags: ['checkable' => 0]);
        $initial = 'Écrit 一 & &#8212;';
        $this->data($field, 0, 'text', 'body', $initial);
        $omitted = $this->request($field);
        $rejected = submission::execute($this->read(foraction: true), $omitted);
        self::assertSame(['requesterror', 'emptyinput'], [$rejected['kind'], $rejected['reason']]);

        $unchanged = $this->request($field);
        $unchanged['input'] = [$this->formatted_answer($field, $initial, (int) FORMAT_PLAIN)];
        $rejected = submission::execute($this->read(foraction: true), $unchanged);
        self::assertSame(['requesterror', 'emptyinput'], [$rejected['kind'], $rejected['reason']]);

        $equivalent = $this->request($field);
        $equivalent['input'] = [$this->formatted_answer($field, '<p>Écrit 一 &amp; &amp;#8212;</p>', (int) FORMAT_HTML)];
        $rejected = submission::execute($this->read(foraction: true), $equivalent);
        self::assertSame(['requesterror', 'emptyinput'], [$rejected['kind'], $rejected['reason']]);

        $cleared = $this->request($field);
        $cleared['input'] = [$this->formatted_answer($field, '', (int) FORMAT_PLAIN)];
        $accepted = submission::execute($this->read(foraction: true), $cleared);
        self::assertSame('accepted', $accepted['state']);
        self::assertSame('nocheck', $accepted['outcome']['state']);
        self::assertNull($accepted['attemptid']);
    }

    /** Форма виджета разрешает числовой формат только адресу свободного multifill. */
    public function test_format_is_bound_to_the_manual_multifill_address(): void {
        global $DB;
        set_user_preference('htmleditor', 'textarea');
        $pageid = $this->page();
        $task = $this->node($pageid, 'task');
        $manual = $this->node($pageid, 'multifill', $task, ['checkable' => 0]);
        $question = $this->question($pageid, $task);
        $inline = $this->widget($pageid, 'multifill', $task);
        $plain = (int) FORMAT_PLAIN;
        $files = ['contextid' => context_module::instance($this->cmid)->id, 'component' => 'mod_smoothlingua'];
        $originalfiles = $DB->count_records('files', $files);
        $answer = $this->formatted_answer($manual, 'My answer', $plain);
        $extra = $answer;
        $extra['values'][0]['itemid'] = 12;
        foreach ([
            'отсутствующий формат' => $this->answer($manual),
            'null' => $this->formatted_answer($manual, 'My answer', null),
            'формат строкой' => $this->formatted_answer($manual, 'My answer', (string) $plain),
            'неизвестный формат' => $this->formatted_answer($manual, 'My answer', 99),
            'формат question' => $this->formatted_answer($question, '1', $plain),
            'формат пропуска multifill' => $this->formatted_answer($inline, '1', $plain),
            'адрес файла' => $extra,
        ] as $case => $forged) {
            $request = $this->request($task);
            $request['input'] = [$forged];
            $result = submission::execute($this->read(foraction: true), $request);
            self::assertSame('error', $result['state'], $case);
            self::assertSame('requesterror', $result['kind'], $case);
            self::assertContains($result['reason'], ['invalidrequest', 'invalidinput'], $case);
            self::assertFalse($DB->record_exists('smoothlingua_attempt', ['nodeid' => $task->id]), $case);
        }

        $double = $answer;
        $double['values'][] = $answer['values'][0];
        $request = $this->request($task);
        $request['input'] = [$double];
        $result = submission::execute($this->read(foraction: true), $request);
        self::assertSame('error', $result['state']);
        self::assertSame('requesterror', $result['kind']);
        self::assertSame('duplicateinput', $result['reason']);
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['nodeid' => $task->id]));

        self::assertSame($originalfiles, $DB->count_records('files', $files));
        $valid = $this->request($task);
        $valid['input'] = [$answer, $this->answer($question), $this->answer($inline)];
        $accepted = submission::execute($this->read(foraction: true), $valid);
        self::assertSame('accepted', $accepted['state']);
        self::assertSame([2, 2], [$accepted['outcome']['correctunits'], $accepted['outcome']['totalunits']]);
        foreach ([$question, $inline] as $widget) {
            $responseid = $DB->get_field('smoothlingua_response', 'id', [
                'attemptid' => $accepted['attemptid'], 'nodeid' => $widget->id,
            ], MUST_EXIST);
            $format = $DB->get_field('smoothlingua_responsevalue', 'textformat', ['responseid' => $responseid], MUST_EXIST);
            self::assertNull($format);
        }
    }

    /**
     * @param stdClass $node Нода для передачи ответа.
     * @param string $value Исходный текст ответа.
     * @param int|string|null $format Формат или проверяемое недопустимое значение.
     * @return array Значение команды с явно заданным форматом.
     */
    private function formatted_answer(stdClass $node, string $value, int|string|null $format): array {
        return ['nodeid' => $node->sourceid, 'values' => [['inputindex' => 1, 'textvalue' => $value, 'textformat' => $format]]];
    }

    /** Пустой и непройденный шаг открывают только собственный ключ связанного просмотра. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_step_answers_card_and_file_follow_temporary_view_proof(bool $checkable): void {
        global $DB;
        $pageid = $this->page();
        $owner = $this->node($pageid, 'task', flags: ['stepped' => 1]);
        $ownerkey = $this->node($pageid, 'answerKey', $owner);
        $summary = $this->node($pageid, 'text', $ownerkey);
        $this->data($summary, 0, 'text', 'body', $summary->sourceid);
        $first = $this->node($pageid, 'step', $owner);
        $field = $checkable ? $this->question($pageid, $first) : null;
        $key = $this->node($pageid, 'answerKey', $first);
        $card = $this->node($pageid, 'media', $key);
        $assetid = $this->attachment($card);
        $later = $this->node($pageid, 'step', $owner);
        $futurecard = $this->node($pageid, 'media', $later);
        $futureasset = $this->attachment($futurecard);
        $request = $this->request($owner, $first);
        $request['input'] = $field === null ? [] : [$this->answer($field, '0')];
        $scope = $this->read(foraction: true)->check_scope($request);
        self::assertSame($field === null ? [] : [$field->id], array_column($scope['widgets'], 'nodeid'));
        $this->assert_material_closed($this->view($request), $card, $assetid);
        $this->assert_file_requires_view($assetid);

        $result = submission::execute($this->read(foraction: true), $request);
        self::assertSame('accepted', $result['state']);
        self::assertSame($checkable ? 'checked' : 'nocheck', $result['outcome']['state']);
        self::assertSame(0, $result['outcome']['correctunits']);
        self::assertSame((int) $checkable, $result['outcome']['totalunits']);
        self::assertSame(1, $result['workversion']);
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['nodeid' => $owner->id]));
        $this->assert_material_closed($this->read(), $card, $assetid);
        $this->assert_file_requires_view($assetid);
        $open = $this->view($request);
        self::assertNull($open->card(locator: hash('sha256', $ownerkey->sourceid)));
        $this->assert_material_closed($open, $futurecard, $futureasset);
        $this->assert_material_open($open, $card, $assetid);

        $reset = array_replace($request, [
            'operation' => 'redostep', 'workversion' => $result['workversion'], 'requestid' => $this->nonce(), 'input' => [],
        ]);
        self::assertSame('accepted', submission::execute($this->read(foraction: true), $reset)['state']);
        $this->assert_material_closed($this->view($request), $card, $assetid);
    }

    /** Новый первый шаг завершённой работы недоступен для карточки и файла без локатора просмотра. */
    public function test_republished_first_step_material_requires_saved_step_proof(): void {
        global $DB;

        $pageid = $this->page();
        $owner = $this->node($pageid, 'task', flags: ['stepped' => 1]);
        $step = $this->node($pageid, 'step', $owner);
        $question = $this->question($pageid, $step);
        $request = $this->request($owner, $step);
        $request['input'] = [$this->answer($question)];
        $accepted = submission::execute($this->read(foraction: true), $request);
        self::assertNotNull($accepted['attemptid']);

        $this->publish(2);
        $pageid = $this->page();
        $owner = $this->node($pageid, 'task', flags: ['stepped' => 1], sourceid: $owner->sourceid);
        $newstep = $this->node($pageid, 'step', $owner);
        $newcard = $this->node($pageid, 'media', $newstep);
        $newasset = $this->attachment($newcard);
        $step = $this->node($pageid, 'step', $owner, sourceid: $step->sourceid);
        $card = $this->node($pageid, 'media', $step);
        $asset = $this->attachment($card);

        $direct = $this->read();
        $withview = $this->view($this->request($owner));
        foreach ([$direct, $withview] as $snapshot) {
            $this->assert_material_closed($snapshot, $newcard, $newasset);
            $this->assert_material_open($snapshot, $card, $asset);
        }

        $context = context_module::instance($this->cmid);
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/smoothlingua:viewallvariants', CAP_ALLOW, $studentrole, $context->id);
        $this->setUser($this->student);
        $preview = $this->read();
        self::assertSame('preview', $preview->action_mode());
        $this->assert_material_open($preview, $newcard, $newasset);
    }

    /** Создаёт опубликованный файл средствами Moodle File API. */
    private function attachment(stdClass $card): int {
        global $DB;
        $dataid = $this->data($card, 0, 'media', 'body');
        $assetid = (int) $DB->insert_record('smoothlingua_asset', [
            'dataid' => $dataid, 'filename' => 'asset.txt', 'sourcefilename' => $card->sourceid . '.txt',
            'mimetype' => 'text/plain', 'filesize' => strlen($card->sourceid), 'contenthash' => sha1($card->sourceid),
        ]);
        get_file_storage()->create_file_from_string([
            'contextid' => context_module::instance($this->cmid)->id, 'component' => 'mod_smoothlingua',
            'filearea' => 'lessonasset', 'itemid' => $assetid, 'filepath' => '/', 'filename' => 'asset.txt',
            'mimetype' => 'text/plain',
        ], $card->sourceid);
        return $assetid;
    }

    /** Повторяет чтение страницы или вложения с локатором исходного просмотра. */
    private function view(array $request): snapshot {
        $snapshot = $this->read();
        $snapshot->use_view($request['viewnonce'], $request['page']);
        return $snapshot;
    }

    /** Отказ одинаков для отдельной карточки и метаданных вложения. */
    private function assert_material_closed(snapshot $snapshot, stdClass $card, int $assetid): void {
        self::assertNull($snapshot->card(locator: hash('sha256', $card->sourceid)));
        self::assertNull($snapshot->asset($assetid));
    }

    /** Временный допуск разрешает карточку и существующий файл точного размещения. */
    private function assert_material_open(snapshot $snapshot, stdClass $card, int $assetid): void {
        self::assertSame($card->id, $snapshot->card(locator: hash('sha256', $card->sourceid))['node']['nodeid']);
        $asset = $snapshot->asset($assetid);
        self::assertSame($card->placementid, $asset['placementid']);
        $file = asset_file::resolve((int) context_module::instance($this->cmid)->id, $asset);
        self::assertInstanceOf(stored_file::class, $file);
        self::assertSame($card->sourceid, $file->get_content());
    }

    /** Callback Moodle закрывает прямое чтение рабочего файла без локатора просмотра. */
    private function assert_file_requires_view(int $assetid): void {
        [$course, $cm] = get_course_and_cm_from_cmid($this->cmid, 'smoothlingua');
        self::assertFalse(smoothlingua_pluginfile(
            $course,
            $cm,
            context_module::instance($this->cmid),
            'lessonasset',
            [(string) $assetid, 'asset.txt'],
            false,
        ));
    }
}
