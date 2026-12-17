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
use core\exception\moodle_exception;
use core\exception\required_capability_exception;
use DOMDocument;
use DOMXPath;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\assignment\context;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\output\lesson;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Проверяет область выгрузки через допущенный просмотр и штатную запись ответов.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(page_view::class)]
#[CoversClass(snapshot::class)]
#[CoversClass(work::class)]
final class export_test extends advanced_testcase {
    use assignment_fixture;

    /** ID зачисленного учащегося. */
    private int $studentid;

    /** Создаёт активность и зачисление средствами Moodle. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->create_assignment_activity();
        [$this->studentid] = $this->assignment_users(1);
        $this->setUser($this->studentid);
    }

    /** Выгрузка по одной ссылке видит новую личную сдачу и пустые поля, включая пропуски. */
    public function test_empty_and_latest_partial_own_attempt_in_same_second(): void {
        global $DB;

        $nodes = $this->publish_pair_of_questions();
        $view = $this->prepare();
        $this->assert_fields($view, $nodes['task'], ['First prompt' => [], 'Second prompt' => []]);
        $request = $this->request($view, $nodes['task'], [$this->answer('first', 'one'), $this->answer('second', 'two')]);
        $first = $this->execute($request);
        self::assertSame(2, $first['outcome']['correctunits']);
        $before = ['First prompt' => ['one'], 'Second prompt' => ['two']];
        $this->assert_fields($view, $nodes['task'], $before);

        $redo = $this->turn($request, $first, 'redo');
        $reset = $this->execute($redo);
        $this->assert_fields($view, $nodes['task'], $before);
        $second = $this->execute($this->turn($redo, $reset, 'submit', [$this->answer('second', 'new wrong text')]));
        self::assertSame([0, 2], [$second['outcome']['correctunits'], $second['outcome']['totalunits']]);
        self::assertGreaterThan((int) $first['attemptid'], (int) $second['attemptid']);

        // Фиксируем ничью по времени независимо от скорости выполнения штатных двух сдач.
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 100, ['id' => $first['attemptid']]);
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 100, ['id' => $second['attemptid']]);
        $DB->set_field('smoothlingua_attempt', 'reviewsnapshot', null, ['id' => $second['attemptid']]);
        $latest = ['First prompt' => [], 'Second prompt' => ['new wrong text']];
        $this->assert_fields($view, $nodes['task'], $latest);
        $this->submit_as_other_student($nodes['task']);
        $this->setUser($this->studentid);
        $this->assert_fields($this->prepare(), $nodes['task'], $latest);
    }

    /** Переопубликованные поля читаются только у того же владельца и с совместимым типом. */
    public function test_republished_fields_follow_current_owner_and_input_kind(): void {
        $nodes = $this->publish_assignment_revision([
            ['original', 'task', null], ['keep', 'question', 'original'], ['move', 'question', 'original'],
            ['retype', 'question', 'original'], ['other', 'task', null], ['anchor', 'question', 'other'],
        ]);
        foreach (['keep', 'move', 'retype', 'anchor'] as $field) {
            $this->text($nodes[$field], $field);
        }
        $oldview = $this->prepare();
        $this->execute($this->request($oldview, $nodes['other'], [$this->answer('anchor', 'own anchor')]));
        $this->execute($this->request($oldview, $nodes['original'], [
            $this->answer('keep', 'kept historical response'), $this->answer('move', 'previous owner only'),
            $this->answer('retype', 'incompatible historical response'),
        ]));
        $current = $this->publish_assignment_revision([
            ['original', 'task', null], ['keep', 'question', 'original'], ['retype', 'multifill', 'original'],
            ['other', 'task', null], ['move', 'question', 'other'], ['anchor', 'question', 'other'],
        ], 2);
        self::assertEquals($nodes, $current);
        $this->text($current['keep'], 'New question');
        $this->text($current['retype'], 'New textarea', 'title');
        $this->text($current['move'], 'Moved question');
        $this->text($current['anchor'], 'Anchor question');

        $this->assert_refused(fn() => $this->cards($oldview, $nodes['original']), 'lessonchanged', 'viewexpired');
        $view = $this->prepare();
        $this->assert_fields($view, $current['original'], [
            'New question' => ['kept historical response'], 'New textarea' => [],
        ]);
        $this->assert_fields($view, $current['other'], ['Moved question' => [], 'Anchor question' => ['own anchor']]);
    }

    /** Промежуточные ответы становятся значениями только после итоговой сдачи, включая второй шаг после Redo. */
    public function test_step_answers_require_final_attempt_and_survive_redo(): void {
        global $DB;

        $nodes = $this->publish_assignment_revision([
            ['task', 'task', null], ['start', 'step', 'task'], ['first', 'question', 'start'],
            ['finish', 'step', 'task'], ['second', 'question', 'finish'],
        ]);
        $DB->set_field('smoothlingua_nodecontent', 'stepped', 1, ['id' => $this->placement($nodes['task'])]);
        $this->question($nodes['first'], 'First step', 'one');
        $this->question($nodes['second'], 'Second step', 'two');
        $view = $this->prepare();
        $this->assert_fields($view, $nodes['task'], ['First step' => []]);

        $first = $this->request($view, $nodes['task'], [$this->answer('first', 'one')]);
        $first = array_replace($first, ['operation' => 'check', 'stepid' => $nodes['start']]);
        $advanced = $this->execute($first);
        self::assertNull($advanced['attemptid']);
        self::assertSame((string) $nodes['finish'], $advanced['stepid']);
        $this->assert_fields($view, $nodes['task'], ['First step' => [], 'Second step' => []]);

        $last = $this->turn($first, $advanced, 'check', [$this->answer('second', 'two')]);
        $last['stepid'] = $nodes['finish'];
        $accepted = $this->execute($last);
        self::assertNotNull($accepted['attemptid']);
        $expected = ['First step' => ['one'], 'Second step' => ['two']];
        $this->assert_fields($view, $nodes['task'], $expected);
        $restart = $this->turn($last, $accepted, 'redo');
        unset($restart['stepid']);
        $this->execute($restart);
        $this->assert_fields($view, $nodes['task'], $expected);
        $this->assert_remapped_step_is_closed($nodes);
    }

    /** Поле с прежним постоянным ID не открывает шаг, появившийся после сохранения работы. */
    private function assert_remapped_step_is_closed(array $previous): void {
        global $DB;

        $nodes = $this->publish_assignment_revision([
            ['task', 'task', null], ['start', 'step', 'task'], ['first', 'question', 'start'],
            ['finish', 'step', 'task'], ['new-step', 'step', 'task'], ['second', 'question', 'new-step'],
        ], 2);
        self::assertSame($previous['second'], $nodes['second']);
        $DB->set_field('smoothlingua_nodecontent', 'stepped', 1, ['id' => $this->placement($nodes['task'])]);
        $this->question($nodes['first'], 'First step', 'one');
        $this->question($nodes['second'], 'New step', 'two');
        $this->assert_fields($this->prepare(), $nodes['task'], ['First step' => ['one']]);
    }

    /** Новый первый шаг после переиздания закрыт в завершённой работе даже для ранее сохранённого поля. */
    public function test_republished_first_step_requires_proof_in_fresh_finalized_view(): void {
        global $DB;

        $nodes = $this->publish_assignment_revision([
            ['task', 'task', null], ['start', 'step', 'task'], ['first', 'question', 'start'],
            ['finish', 'step', 'task'], ['second', 'question', 'finish'],
        ]);
        $DB->set_field('smoothlingua_nodecontent', 'stepped', 1, ['id' => $this->placement($nodes['task'])]);
        $this->question($nodes['first'], 'Original prompt', 'original answer');
        $this->question($nodes['second'], 'Prior closing prompt', 'saved answer for moved field');
        $request = $this->request($this->prepare(), $nodes['task'], [$this->answer('first', 'original answer')]);
        $request = array_replace($request, ['operation' => 'check', 'stepid' => $nodes['start']]);
        $advance = $this->execute($request);
        self::assertSame((string) $nodes['finish'], $advance['stepid']);
        $final = $this->turn($request, $advance, 'check', [$this->answer('second', 'saved answer for moved field')]);
        $final['stepid'] = $nodes['finish'];
        self::assertNotNull($this->execute($final)['attemptid']);

        $revised = $this->publish_assignment_revision([
            ['task', 'task', null], ['new-first', 'step', 'task'], ['second', 'question', 'new-first'],
            ['start', 'step', 'task'], ['first', 'question', 'start'], ['finish', 'step', 'task'],
        ], 2);
        self::assertSame($nodes['task'], $revised['task']);
        self::assertSame($nodes['second'], $revised['second']);
        $DB->set_field('smoothlingua_nodecontent', 'stepped', 1, ['id' => $this->placement($revised['task'])]);
        $this->question($revised['first'], 'Original prompt', 'original answer');
        $this->question($revised['second'], 'New first step prompt', 'saved answer for moved field');
        $DB->insert_record('smoothlingua_page', [
            'contentid' => $this->contentid, 'sourceid' => 'Later page', 'sourcekey' => hash('sha256', 'Later page'),
            'title' => 'Later page', 'sortindex' => 2,
        ]);
        $this->assert_fresh_finalized_step_scope($revised['task']);
    }

    /** Сверяет допуск видимых полей плеера и обеих областей экспорта в новом просмотре. */
    private function assert_fresh_finalized_step_scope(int $ownerid): void {
        $view = $this->prepare();
        $state = $view['page']['nodes'][0]['workstate'];
        self::assertTrue($state['finalized']);
        self::assertSame(0, $state['workversion']);
        self::assertNull($state['stepid']);

        $page = $this->render($view);
        self::assertCount(0, $page->query("//*[@data-sl-node-source='new-first' or @data-sl-node-source='second']"));
        $question = "//*[@data-sl-node-source='start']//*[@data-sl-node-source='first']";
        $history = "$question//*[@data-sl-work-history='field'][@data-sl-history-input='1']";
        self::assertCount(1, $page->query("$history/p[normalize-space()='original answer']"));
        self::assertSame(['task', 'lesson'], $this->menu_scopes($page, $ownerid));

        $expected = ['Original prompt' => ['original answer']];
        $this->assert_fields($view, $ownerid, $expected);
        $this->assert_fields($view, null, $expected);
        $this->assert_fields($this->prepare(['pageid' => 'Later page']), null, $expected);
    }

    /** Урок обходит страницы и свободные ветви в авторском порядке, а отдельный владелец учитывает локальную пару. */
    public function test_lesson_traverses_other_pages_and_checks_task_free_scope(): void {
        global $DB;

        $nodes = $this->publish_assignment_revision([
            ['outer', 'task', null, null, 'Outer'], ['block', 'variants', 'outer'],
            ['left', 'variant', 'block'], ['left-question', 'question', 'left'],
            ['right', 'variant', 'block'], ['right-question', 'question', 'right'],
            ['hidden-key', 'answerKey', 'outer'], ['never', 'task', 'hidden-key'],
            ['private', 'question', 'never'], ['passive', 'task', null, null, 'Acknowledgement'],
            ['late', 'task', null, null, 'Later'], ['late-question', 'question', 'late'],
        ]);
        $later = $DB->insert_record('smoothlingua_page', [
            'contentid' => $this->contentid, 'sourceid' => 'Later page', 'sourcekey' => hash('sha256', 'Later page'),
            'title' => 'Later page', 'sortindex' => 2,
        ]);
        foreach (['late', 'late-question'] as $source) {
            $DB->set_field('smoothlingua_nodecontent', 'pageid', $later, ['id' => $this->placement($nodes[$source])]);
        }
        foreach (['left-question', 'right-question', 'private', 'late-question'] as $source) {
            $this->text($nodes[$source], $source);
        }

        $view = $this->prepare();
        $this->assert_lesson_and_free_scope($nodes, $view);
        $this->assert_refused(fn() => $this->cards($view, $nodes['never']), 'accessdenied');
        $this->assert_refused(fn() => $this->cards($view, $nodes['late']), 'accessdenied');
        $this->assert_refused(fn() => $this->cards($view, $nodes['outer'], [$nodes['block'] => $nodes['late']]), 'accessdenied');
        $this->assert_refused(fn() => $this->cards(
            array_replace($view, ['viewnonce' => str_repeat('f', 32)]), $nodes['outer'],
        ), 'viewexpired');
    }

    /** Проверяет обе области без влияния порядка открытия страниц и экранного раскрытия. */
    private function assert_lesson_and_free_scope(array $nodes, array $view): void {
        $cards = $this->cards($view);
        self::assertSame(['Outer', 'Later'], array_column($cards, 'tasktitle'));
        self::assertSame(['Page 1', 'Later page'], array_column($cards, 'pagetitle'));
        self::assertSame(['left-question', 'right-question'], array_column($cards[0]['fields'], 'key'));
        $right = $this->cards($view, $nodes['outer'], [$nodes['block'] => $nodes['right']]);
        self::assertCount(1, $right);
        self::assertSame(['right-question'], array_column($right[0]['fields'], 'key'));
        self::assertSame([], $this->cards($view, $nodes['passive']));
        self::assertSame(['Outer', 'Later'], array_column($this->cards($this->prepare(['pageid' => 'Later page'])), 'tasktitle'));
    }

    /** Ссылки для учащегося соответствуют области карточки и пропадают при потере разрешения Moodle. */
    public function test_menu_eligibility_and_required_capability_are_live(): void {
        global $DB;

        $nodes = $this->publish_assignment_revision([
            ['eligible', 'question', null], ['acknowledge', 'task', null], ['speak', 'task', null, true],
            ['material', 'text', null],
        ]);
        $this->text($nodes['eligible'], 'Eligible prompt');
        $view = $this->prepare();
        $menu = $this->render($view);
        self::assertSame(['task', 'lesson'], $this->menu_scopes($menu, $nodes['eligible']));
        self::assertSame(['lesson'], $this->menu_scopes($menu, $nodes['acknowledge']));
        self::assertSame(['lesson'], $this->menu_scopes($menu, $nodes['speak']));
        self::assertSame([], $this->menu_scopes($menu, $nodes['material']));

        $cm = $this->assignment_cm();
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/smoothlingua:submit', CAP_PROHIBIT, $role, (int) $cm->context->id);
        $this->setUser($this->studentid);
        $this->assert_refused(fn() => $this->cards($view, $nodes['eligible']), 'accessdenied');
        self::assertSame([], $this->menu_scopes($this->render($this->prepare()), $nodes['eligible']));
        assign_capability('mod/smoothlingua:view', CAP_PROHIBIT, $role, (int) $cm->context->id);
        $this->setUser($this->studentid);
        $this->expectException(required_capability_exception::class);
        $this->cards($view, $nodes['eligible']);
    }

    /** Возможность submit в Moodle без активного зачисления не разрешает выгрузку. */
    public function test_submit_capability_without_active_enrolment_does_not_allow_export(): void {
        global $DB;

        $nodes = $this->publish_pair_of_questions();
        $view = $this->prepare();
        $cm = $this->assignment_cm();
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        role_assign($role, $this->studentid, (int) $cm->context->id);

        $manual = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['enrol' => 'manual', 'courseid' => $this->courseid], '*', MUST_EXIST);
        $manual->update_user_enrol($instance, $this->studentid, ENROL_USER_SUSPENDED);
        self::assertTrue(has_capability('mod/smoothlingua:submit', $cm->context));
        self::assertFalse(is_enrolled($cm->context, $this->studentid, 'mod/smoothlingua:submit', true));
        $this->assert_refused(fn() => $this->cards($view, $nodes['task']), 'accessdenied');
        self::assertSame([], $this->menu_scopes($this->render($this->prepare()), $nodes['task']));
    }

    /** Личная работа не подменяет сдачу выбранного состава и прохода. */
    public function test_assigned_attempts_use_exact_group_and_pass(): void {
        [$partner] = $this->assignment_users(1);
        $nodes = $this->publish_managed_questions();
        foreach (['left', 'right'] as $branch) {
            $field = $branch . '-field';
            $request = $this->request($this->prepare(), $nodes[$field], [$this->answer($field, 'personal ' . $branch)]);
            $request['freechoices'] = [['blockid' => $nodes['choice'], 'branchid' => $nodes[$branch]]];
            $this->execute($request);
        }
        [$first, $second] = $this->create_pair_assignments($nodes['choice'], $partner);
        $this->setUser($this->studentid);
        $roles = $this->roles($nodes['choice'], $this->studentid);
        $firstview = $this->managed_view($nodes['choice'], $roles[$first]);
        $owner = $this->role_field($nodes, $roles[$first]);
        $this->assert_fields($firstview, $nodes[$owner], [$owner => []]);
        $this->submit_managed($nodes, $roles[$first], 'accepted', $this->studentid);
        $secondview = $this->managed_view($nodes['choice'], $roles[$second]);
        $this->assert_fields($secondview, $nodes[$owner], [$owner => []]);
        $this->submit_managed($nodes, $roles[$second], 'other group', $this->studentid);
        $this->assert_fields($firstview, $nodes[$owner], [$owner => ['accepted']]);
        $this->assert_fields($secondview, $nodes[$owner], [$owner => ['other group']]);
        $this->assert_rotated_export($nodes, $partner, $first, $firstview);
    }

    /** Проверяет отказ по старой ссылке и отсутствие ответов от личной работы во втором проходе. */
    private function assert_rotated_export(array $nodes, int $partner, int $assignment, array $oldview): void {
        $target = $nodes['choice'];
        $this->setUser($partner);
        $peerrole = $this->roles($target, $partner)[$assignment];
        $this->submit_managed($nodes, $peerrole, 'accepted', $partner);
        $this->confirm_pass($target, $partner, $assignment, 'confirmed');
        $this->setUser($this->studentid);
        $this->confirm_pass($target, $this->studentid, $assignment, 'advanced');

        $this->assert_refused(fn() => $this->cards($oldview), 'assignmentstale', 'lessonchanged', 'viewexpired');
        $newrole = $this->roles($target, $this->studentid)[$assignment];
        self::assertSame(2, $newrole['passno']);
        $owner = $this->role_field($nodes, $newrole);
        $view = $this->managed_view($target, $newrole);
        $this->assert_fields($view, $nodes[$owner], [$owner => []]);
        $this->submit_managed($nodes, $newrole, 'pass two answer', $this->studentid);
        $this->assert_fields($view, $nodes[$owner], [$owner => ['pass two answer']]);
    }

    /** Создаёт два назначения с одинаковой проверяемой ветвью для каждого участника. */
    private function create_pair_assignments(int $target, int $partner): array {
        global $DB;

        $this->setUser($this->teacherid);
        $members = [$this->studentid, $partner];
        $groups = [$this->assignment_group($members), $this->assignment_group($members)];
        $result = $this->apply_assignment($this->assignment_command($target, 'pair', $groups, true));
        self::assertSame('saved', $result['status']);
        $bindings = array_column($result['bindings'], 'assignmentid', 'groupid');
        [$first, $second] = [$bindings[$groups[0]], $bindings[$groups[1]]];
        $roles = $DB->get_records('smoothlingua_grprole', ['assignmentid' => $first], 'roleindex ASC');
        $DB->delete_records('smoothlingua_grprole', ['assignmentid' => $second]);
        foreach ($roles as $role) {
            unset($role->id);
            $role->assignmentid = $second;
            $DB->insert_record('smoothlingua_grprole', $role);
        }
        return [$first, $second];
    }

    /** Публикует назначаемую область с отдельными владельцами в двух ветвях. */
    private function publish_managed_questions(): array {
        $nodes = $this->publish_assignment_revision([
            ['choice', 'variants', null],
            ['left', 'variant', 'choice', null, 'Left branch'], ['left-field', 'question', 'left'],
            ['right', 'variant', 'choice', null, 'Right branch'], ['right-field', 'question', 'right'],
        ]);
        foreach (['left-field', 'right-field'] as $source) {
            $this->question($nodes[$source], $source, 'accepted');
        }
        return $nodes;
    }

    /** Получает действующие роли участника через канонический источник назначения. */
    private function roles(int $target, int $userid): array {
        $cm = $this->assignment_cm($userid);
        $publication = reader::read_display_publication($cm);
        self::assertNotNull($publication);
        $state = context::resolve($cm, $publication, $userid, [$target]);
        self::assertSame('assigned', $state[$target]['state']);
        return array_column($state[$target]['assignments'], null, 'assignmentid');
    }

    /** Открывает принятую страницу с выбранным составом. */
    private function managed_view(int $target, array $role): array {
        return $this->prepare([
            'pageid' => 'Page',
            'variant' => "$target.{$role['branchnodeid']}",
            'assignment' => "$target.{$role['assignmentid']}",
        ]);
    }

    /** Возвращает исходный ID самостоятельного вопроса текущей ветви. */
    private function role_field(array $nodes, array $role): string {
        return array_search($role['branchnodeid'], $nodes, true) . '-field';
    }

    /** Сдаёт ответ в указанном составе и проходе посредством формы плеера. */
    private function submit_managed(array $nodes, array $role, string $answer, int $userid): void {
        global $DB;

        $target = $nodes['choice'];
        $source = $this->role_field($nodes, $role);
        $view = $this->managed_view($target, $role);
        $request = $this->request($view, $nodes[$source], [$this->answer($source, $answer)]);
        $result = $this->execute(array_replace($request, [
            'assignmentid' => $role['assignmentid'], 'passno' => $role['passno'],
            'managedchoices' => [[
                'blockid' => $target, 'branchid' => $role['branchnodeid'], 'viewkey' => $view['page']['viewkeys'][$target],
            ]],
        ]));
        self::assertTrue($DB->record_exists('smoothlingua_grpwork', [
            'attemptid' => $result['attemptid'], 'assignmentid' => $role['assignmentid'], 'passno' => $role['passno'],
        ]));
        self::assertSame($userid, (int) $DB->get_field('smoothlingua_attempt', 'userid', ['id' => $result['attemptid']]));
    }

    /** Подтверждает обмен участников через штатную операцию. */
    private function confirm_pass(int $target, int $userid, int $assignment, string $expected): void {
        $role = $this->roles($target, $userid)[$assignment];
        $result = cycle::confirm($this->cmid, $target, $userid, $assignment, $role['passno'], $role['confirmversion']);
        self::assertSame($expected, $result['status']);
    }

    /** Проверяет конкурирующую настоящую сдачу другого учащегося. */
    private function submit_as_other_student(int $ownerid): void {
        [$other] = $this->assignment_users(1);
        $this->setUser($other);
        $view = $this->prepare();
        $this->execute($this->request($view, $ownerid, [$this->answer('first', 'Only the other learner')]));
    }

    /** Публикует два обычных проверяемых вопроса одного владельца. */
    private function publish_pair_of_questions(): array {
        $nodes = $this->publish_assignment_revision([
            ['task', 'task', null], ['first', 'question', 'task'], ['second', 'question', 'task'],
        ]);
        $this->question($nodes['first'], 'First prompt', 'one');
        $this->question($nodes['second'], 'Second prompt', 'two');
        return $nodes;
    }

    /** Возвращает размещение стабильной ноды в текущей публикации. */
    private function placement(int $nodeid): int {
        global $DB;

        return (int) $DB->get_field(
            'smoothlingua_nodecontent', 'id', ['nodeid' => $nodeid, 'contentid' => $this->contentid], MUST_EXIST,
        );
    }

    /** Записывает один отображаемый фрагмент авторских данных. */
    private function text(int $nodeid, string $text, string $role = 'body'): int {
        global $DB;

        return (int) $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $this->placement($nodeid), 'sortindex' => 0, 'datatype' => 'text',
            'datarole' => $role, 'textvalue' => text_storage::encode($text), 'hint' => '',
        ]);
    }

    /** Создаёт текст проверяемого вопроса и его точный эталон. */
    private function question(int $nodeid, string $prompt, string $answer): void {
        global $DB;

        $DB->set_field('smoothlingua_nodecontent', 'checkable', 1, ['id' => $this->placement($nodeid)]);
        $DB->insert_record('smoothlingua_answerkey', [
            'dataid' => $this->text($nodeid, $prompt), 'sortindex' => 0, 'answertext' => text_storage::encode($answer),
        ]);
    }

    /** Открывает настоящий интерактивный просмотр, включая навигационные ключи. */
    private function prepare(array $route = ['pageid' => 'Page']): array {
        global $USER;

        $cm = $this->assignment_cm();
        return page_view::prepare($cm, $cm->context, (int) $USER->id, page_view::parse_request($route), openview: true);
    }

    /** Задаёт первую операцию, привязанную к подтверждённой странице. */
    private function request(array $view, int $ownerid, array $input): array {
        self::assertIsString($view['viewnonce']);
        return [
            'operation' => 'submit', 'page' => $view['page']['locator'], 'viewnonce' => $view['viewnonce'],
            'contentid' => $this->contentid, 'ownerid' => $ownerid, 'managedchoices' => [], 'freechoices' => [],
            'workversion' => 0, 'requestid' => bin2hex(random_bytes(16)), 'input' => $input,
        ];
    }

    /** Формирует следующую операцию с версией принятого действия. */
    private function turn(array $request, array $previous, string $operation, array $input = []): array {
        return array_replace($request, [
            'operation' => $operation, 'workversion' => $previous['workversion'],
            'requestid' => bin2hex(random_bytes(16)), 'input' => $input,
        ]);
    }

    /** Привязывает текст к точному исходному ID и координате вопроса. */
    private function answer(string $source, string $text): array {
        return ['nodeid' => $source, 'values' => [['inputindex' => 1, 'textvalue' => $text]]];
    }

    /** Вызывает штатную операцию и требует принятого результата. */
    private function execute(array $request): array {
        global $USER;

        $cm = $this->assignment_cm();
        $snapshot = snapshot::read($cm, $cm->context, (int) $USER->id, true);
        $result = submission::execute($snapshot, $request);
        self::assertSame('accepted', $result['state'], var_export($result, true));
        return $result;
    }

    /** Вызывает вход экспортной области, которой пользуется прямой маршрут Moodle. */
    private function cards(array $view, ?int $ownerid = null, array $free = []): array {
        global $USER;

        $cm = $this->assignment_cm();
        return page_view::prepare_export(
            $cm, $cm->context, (int) $USER->id, $view['page']['locator'], $view['viewnonce'], $ownerid, $free,
        )['cards'];
    }

    /** Сверяет полную карту ключей и фактических значений одной карточки. */
    private function assert_fields(array $view, ?int $ownerid, array $expected): void {
        $cards = $this->cards($view, $ownerid);
        self::assertCount(1, $cards);
        $values = [];
        foreach ($cards[0]['fields'] as $field) {
            $values[$field['key']] = array_column($field['values'], 'textvalue');
        }
        self::assertSame($expected, $values);
    }

    /** Требует точную причину отказа с учётом допустимых причин смены контекста. */
    private function assert_refused(callable $read, string ...$codes): void {
        try {
            $read();
            self::fail('Expected refusal: ' . implode(', ', $codes));
        } catch (moodle_exception $exception) {
            self::assertContains($exception->errorcode, $codes);
        }
    }

    /** Рендерит реальную страницу Moodle с живым допуском карточек. */
    private function render(array $view): DOMXPath {
        global $PAGE;

        $cm = $this->assignment_cm();
        $PAGE->set_cm($cm, get_course($this->courseid));
        $PAGE->set_url('/mod/smoothlingua/view.php', ['id' => $this->cmid]);
        $renderer = $PAGE->get_renderer('core');
        $data = lesson::export($renderer, $this->cmid, new moodle_url('/course/view.php', ['id' => $this->courseid]), $view, [
            'hidecompleted' => false, 'autoexpand' => false, 'editable' => true,
        ]);
        $html = $renderer->render_from_template('mod_smoothlingua/lesson', $data);
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING));
        return new DOMXPath($document);
    }

    /** Извлекает команды только из оболочки запрошенного владельца. */
    private function menu_scopes(DOMXPath $dom, int $ownerid): array {
        $path = "//*[@id='smoothlingua-node-{$this->cmid}-$ownerid']";
        self::assertCount(1, $dom->query($path), $path);
        $scopes = [];
        foreach ($dom->query("$path//a[contains(@href, '/mod/smoothlingua/export.php?')]") as $link) {
            parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
            $scopes[] = $query['scope'];
        }
        return $scopes;
    }
}
