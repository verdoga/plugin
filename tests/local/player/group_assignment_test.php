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
use core\task\manager;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\assignment\context;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\output\exercise_fields;
use mod_smoothlingua\task\refresh_assignment_completion;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Проверяет выдачу, сдачу и личную историю совместной работы.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(page_view::class)]
#[CoversClass(snapshot::class)]
#[CoversClass(submission::class)]
#[CoversClass(work::class)]
#[CoversClass(exercise_fields::class)]
final class group_assignment_test extends advanced_testcase {
    use assignment_fixture;

    /** Ответ, сохранённый только в попытке второго состава. */
    private const string SECOND_ANSWER = 'different submitted text';

    /** Создаёт видимые группы с реальной активностью и разрешает фиксацию учебных транзакций. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        set_config('enablecompletion', 1);
        $this->create_assignment_activity(completion: true);
    }

    /** Одна ветвь в двух составах имеет независимые формы, попытки и историю. */
    public function test_same_branch_has_independent_submissions_and_receipts(): void {
        global $DB;
        [$author, $partner, $outsider] = $this->assignment_users(3);
        $nodes = $this->publish_questions();
        $firstgroup = $this->assignment_group([$author, $partner]);
        $secondgroup = $this->assignment_group([$author, $partner]);
        [$first, $second] = $this->bind_groups($nodes['choice'], [$firstgroup, $secondgroup]);
        $this->use_same_role_order($first, $second);

        $this->setUser($author);
        $roles = $this->roles($author, $nodes['choice']);
        self::assertCount(2, $roles);
        self::assertSame($roles[$first]['branchnodeid'], $roles[$second]['branchnodeid']);
        $firstrequest = $this->submit_request($author, $nodes, $roles[$first]);
        $before = $this->completion_tasks($author);
        $firstattempt = $this->accepted_attempt($author, $firstrequest, $first, 1);
        self::assertSame($before + 1, $this->completion_tasks($author));

        $secondrequest = $this->submit_request($author, $nodes, $roles[$second], self::SECOND_ANSWER);
        self::assertSame($firstrequest['ownerid'], $secondrequest['ownerid']);
        $conflict = $this->execute($author, array_replace($secondrequest, [
            'requestid' => $firstrequest['requestid'], 'input' => $firstrequest['input'],
        ]));
        self::assertSame('conflict', $conflict['kind'] ?? null);
        $secondattempt = $this->accepted_attempt($author, $secondrequest, $second, 1, complete: false);
        $roles = $this->roles($author, $nodes['choice']);
        self::assertTrue($roles[$first]['complete']);
        self::assertFalse($roles[$second]['complete']);
        $this->assert_receipt($author, $firstrequest, $firstattempt);
        self::assertSame($before + 2, $this->completion_tasks($author));
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 100, ['id' => $firstattempt]);
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 200, ['id' => $secondattempt]);
        $this->assert_assignment_statistics($author, [2, 1, 100, 200, null]);

        $this->assert_history($author, $first, $second, $firstattempt, $secondattempt, $firstrequest['ownerid']);
        $this->setUser($this->teacherid);
        $removed = $this->apply_assignment($this->assignment_command($nodes['choice'], 'pair', [$firstgroup], operation: 'remove'));
        self::assertSame('saved', $removed['status']);
        $this->setUser($author);
        self::assertNotNull(context::history($this->cmid, $firstrequest['ownerid'], $author, $first, 1)['timeclosed']);
        self::assertNotNull(work::read_history_attempt($this->assignment_cm($author), $author, $firstattempt));
        $this->assert_receipt($author, $firstrequest, $firstattempt);
        $this->assert_assignment_statistics($author, [1, 0, 200, 200, null]);

        $this->setUser($outsider);
        self::assertNull(work::read_history_attempt($this->assignment_cm($outsider), $outsider, $firstattempt));
        self::assertSame('error', $this->execute($outsider, $firstrequest)['state']);
        $cm = $this->assignment_cm($outsider);
        $stats = snapshot::read($cm, $cm->context, $outsider)->statistics();
        self::assertFalse($stats['known']);
        self::assertSame([0, null, null, null], [
            $stats['completedwork'], $stats['firstsubmitted'], $stats['lastsubmitted'], $stats['finishedsubmitted'],
        ]);
    }

    /** Сдвиг закрывает старый маршрут и старую форму, сохраняя квитанцию и историю. */
    public function test_role_rotation_rejects_new_submission_from_old_view(): void {
        global $DB;
        [$author, $partner] = $this->assignment_users(2);
        $nodes = $this->publish_questions();
        [$assignment] = $this->bind_groups($nodes['choice'], [$this->assignment_group([$author, $partner])], true);
        $this->submit_first_role($partner, $nodes, $assignment);
        [$receipt, $firstattempt] = $this->submit_first_role($author, $nodes, $assignment);
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 100, ['id' => $firstattempt]);

        $this->setUser($partner);
        $this->assert_confirmation($partner, $nodes['choice'], $assignment, false);
        $this->setUser($author);
        $oldrole = $this->roles($author, $nodes['choice'])[$assignment];
        $pending = $this->pending_submission($author, $nodes, $oldrole);
        $this->assert_confirmation($author, $nodes['choice'], $assignment, true);

        $latest = $this->roles($author, $nodes['choice'])[$assignment];
        self::assertNotSame($oldrole['branchnodeid'], $latest['branchnodeid']);
        self::assertSame(2, $latest['passno']);
        self::assertFalse($latest['complete']);
        $rejected = $this->execute($author, $pending);
        self::assertSame('error', $rejected['state']);
        self::assertContains($rejected['kind'] ?? null, ['conflict', 'denied']);
        $this->assert_receipt($author, $receipt, $firstattempt);
        $this->assert_rotated_access($author, $nodes, $oldrole, $latest);
        $this->assert_assignment_statistics($author, [2, 1, 100, 100, null]);

        $newrequest = $this->submit_request($author, $nodes, $latest);
        $secondattempt = $this->accepted_attempt($author, $newrequest, $assignment, 2);
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 200, ['id' => $secondattempt]);
        $this->assert_assignment_statistics($author, [2, 2, 100, 200, 200]);
        self::assertCount(2, work::list_history($this->assignment_cm($author), $author, null, 10));
        self::assertNotNull(work::read_history_attempt($this->assignment_cm($author), $author, $firstattempt));
        self::assertNotNull(work::read_history_attempt($this->assignment_cm($author), $author, $secondattempt));
    }

    /** Сверяет применимые ключи и даты с нативным снимком после ответа команды. */
    private function assert_assignment_statistics(int $author, array $expected): void {
        $cm = $this->assignment_cm($author);
        $stats = snapshot::read($cm, $cm->context, $author)->statistics();
        self::assertTrue($stats['known']);
        self::assertSame($expected, [
            $stats['requiredwork'], $stats['completedwork'], $stats['firstsubmitted'],
            $stats['lastsubmitted'], $stats['finishedsubmitted'],
        ]);
    }

    /** Архив закрытого состава сохраняет пары и координаты размещений одной принятой работы. */
    public function test_closed_assignment_history_preserves_matching_and_ordering(): void {
        [$first, $second] = $this->assignment_users(2);
        $nodes = $this->publish_arrangement_work();
        $group = $this->assignment_group([$first, $second]);
        [$assignment] = $this->bind_groups($nodes['choice'], [$group]);

        $this->setUser($first);
        $firstrole = $this->roles($first, $nodes['choice'])[$assignment];
        $author = $firstrole['branchnodeid'] === $nodes['left'] ? $first : $second;
        $this->setUser($author);
        $role = $this->roles($author, $nodes['choice'])[$assignment];
        self::assertSame($nodes['left'], $role['branchnodeid']);
        $attemptid = $this->submit_arrangement_work($author, $nodes, $role);

        $this->setUser($this->teacherid);
        $change = $this->assignment_command($nodes['choice'], 'pair', [$group], operation: 'remove', waitconfirmed: true);
        self::assertSame('saved', $this->apply_assignment($change)['status']);
        $this->setUser($author);
        $history = work::read_history_attempt($this->assignment_cm($author), $author, $attemptid);
        self::assertNotNull($history);
        self::assertSame($assignment, $history['context']['assignmentid']);
        self::assertSame(1, $history['context']['passno']);
        self::assertNotNull($history['context']['timeclosed']);
        $this->assert_arrangement_history(array_column($history['answers'], null, 'label'));
    }

    /** Публикует парную работу с сопоставлением и двумя способами размещения. */
    private function publish_arrangement_work(): array {
        $nodes = $this->publish_assignment_revision([
            ['choice', 'variants', null],
            ['left', 'variant', 'choice', null, 'Work branch'],
            ['left-answer', 'task', 'left'],
            ['matching', 'matching', 'left-answer'],
            ['numbered', 'ordering', 'left-answer'],
            ['named', 'ordering', 'left-answer'],
            ['right', 'variant', 'choice', null, 'Material branch'],
            ['right-text', 'text', 'right'],
        ]);
        $this->author_collection($nodes['matching'], 0, 'items', 'item', ['Prompt <one>', 'Prompt two']);
        $this->author_collection($nodes['matching'], 10, 'options', 'option', ['Choice A', 'Choice B']);
        $this->author_collection($nodes['numbered'], 0, 'items', 'item', ['Late item', 'Early item']);
        $this->author_collection($nodes['named'], 0, 'items', 'item', ['Second step', 'First step']);
        $this->author_collection($nodes['named'], 10, 'positions', 'position', ['Unused group', 'Chosen group']);
        return $nodes;
    }

    /** Сохраняет коллекцию в авторском порядке с независимыми координатами размещений. */
    private function author_collection(int $nodeid, int $order, string $role, string $member, array $labels): void {
        global $DB;
        $placementid = $DB->get_field('smoothlingua_nodecontent', 'id', [
            'nodeid' => $nodeid, 'contentid' => $this->contentid,
        ], MUST_EXIST);
        $data = ['nodecontentid' => $placementid, 'hint' => ''];
        $parent = $DB->insert_record('smoothlingua_data', $data + [
            'sortindex' => $order, 'datatype' => 'collection', 'datarole' => $role,
        ]);
        foreach ($labels as $index => $label) {
            $DB->insert_record('smoothlingua_data', $data + [
                'parentid' => $parent, 'sortindex' => $order + $index + 1, 'datatype' => 'text',
                'datarole' => $member, 'textvalue' => text_storage::encode($label),
            ]);
        }
    }

    /** Сдаёт оба вида ввода в одной штатной команде совместного задания. */
    private function submit_arrangement_work(int $userid, array $nodes, array $role): int {
        $request = $this->submit_request($userid, $nodes, $role);
        $reversed = [['inputindex' => 1, 'choiceindex' => 2], ['inputindex' => 2, 'choiceindex' => 1]];
        $request['input'] = [
            ['nodeid' => 'matching', 'values' => $reversed],
            ['nodeid' => 'numbered', 'values' => $reversed],
            ['nodeid' => 'named', 'values' => [
                ['inputindex' => 1, 'choiceindex' => 2, 'placeindex' => 2],
                ['inputindex' => 2, 'choiceindex' => 2, 'placeindex' => 1],
            ]],
        ];
        $receipt = $this->execute($userid, $request);
        self::assertSame('accepted', $receipt['state'], var_export($receipt, true));
        self::assertIsString($receipt['attemptid']);
        return (int) $receipt['attemptid'];
    }

    /** Сопоставляет исходную сторону, адрес выбора, место и сохранённые подписи. */
    private function assert_arrangement_history(array $answers): void {
        self::assertCount(3, $answers);
        self::assertSame('matching', $answers['matching']['inputkind']);
        self::assertSame('ordering', $answers['numbered']['inputkind']);
        self::assertSame('ordering', $answers['named']['inputkind']);
        self::assertSame([
            [1, 2, null, 'Prompt <one>', 'Choice B'],
            [2, 1, null, 'Prompt two', 'Choice A'],
        ], $this->arrangement_values($answers['matching']));
        self::assertSame([
            [1, 2, null, 'Late item', null],
            [2, 1, null, 'Early item', null],
        ], $this->arrangement_values($answers['numbered']));
        self::assertSame([
            [1, 2, 2, 'Second step', 'Chosen group'],
            [2, 2, 1, 'First step', 'Chosen group'],
        ], $this->arrangement_values($answers['named']));
        $this->assert_arrangement_details($answers);
    }

    /** @return list<array{int,?int,?int,?string,?string}> Координаты и исходные подписи сохранённых значений. */
    private function arrangement_values(array $answer): array {
        return array_map(static fn(array $value): array => [
            $value['inputindex'], $value['choiceindex'], $value['placeindex'], $value['itemlabel'], $value['choicelabel'],
        ], $answer['values']);
    }

    /** Проверяет подробности строки, которые выводит страница принятой работы. */
    private function assert_arrangement_details(array $answers): void {
        $item = get_string('responseitem', 'mod_smoothlingua', 1);
        $option = get_string('responseoption', 'mod_smoothlingua', 2);
        $position = get_string('responseposition', 'mod_smoothlingua', 2);
        $order = get_string('order');
        self::assertSame(
            [$item, 'Prompt <one>', $option, 'Choice B'],
            exercise_fields::saved_value_details($answers['matching']['inputkind'], $answers['matching']['values'][0]),
        );
        self::assertSame(
            [$item, 'Late item', $position, null, null],
            exercise_fields::saved_value_details($answers['numbered']['inputkind'], $answers['numbered']['values'][0]),
        );
        self::assertSame(
            [$item, 'Second step', $position, 'Chosen group', $order . ' 2'],
            exercise_fields::saved_value_details($answers['named']['inputkind'], $answers['named']['values'][0]),
        );
        self::assertSame(
            [get_string('responseitem', 'mod_smoothlingua', 2), 'First step', $position, 'Chosen group', $order . ' 1'],
            exercise_fields::saved_value_details($answers['named']['inputkind'], $answers['named']['values'][1]),
        );
    }

    /** @return array<string,int> ID блока, ветвей, видимых карточек и проверяемых полей. */
    private function publish_questions(): array {
        $nodes = $this->publish_assignment_revision([
            ['choice', 'variants', null],
            ['left', 'variant', 'choice', null, 'Left branch'],
            ['left-card', 'text', 'left'],
            ['left-answer', 'question', 'left'],
            ['right', 'variant', 'choice', null, 'Right branch'],
            ['right-card', 'text', 'right'],
            ['right-answer', 'question', 'right'],
        ]);
        $this->author_question($nodes['left-answer']);
        $this->author_question($nodes['right-answer']);
        return $nodes;
    }

    /** Записывает вопрос с одним точным эталоном в текущей публикации. */
    private function author_question(int $nodeid): void {
        global $DB;
        $placementid = $DB->get_field('smoothlingua_nodecontent', 'id', [
            'nodeid' => $nodeid, 'contentid' => $this->contentid,
        ], MUST_EXIST);
        $DB->set_field('smoothlingua_nodecontent', 'checkable', 1, ['id' => $placementid]);
        $dataid = (int) $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $placementid, 'sortindex' => 0, 'datatype' => 'text', 'datarole' => 'body',
            'textvalue' => text_storage::encode('Enter the answer.'), 'hint' => '',
        ]);
        $DB->insert_record('smoothlingua_answerkey', [
            'dataid' => $dataid, 'sortindex' => 0, 'answertext' => text_storage::encode('answer'),
        ]);
    }

    /** @return list<int> ID действующих назначений в порядке переданных групп. */
    private function bind_groups(int $target, array $groupids, bool $swaproles = false): array {
        $result = $this->apply_assignment($this->assignment_command($target, 'pair', $groupids, $swaproles));
        self::assertSame('saved', $result['status']);
        $bindings = array_column($result['bindings'], 'assignmentid', 'groupid');
        return array_map(static fn(int $groupid): int => $bindings[$groupid], $groupids);
    }

    /** Задаёт один из допустимых результатов случайного распределения ролей в обеих группах. */
    private function use_same_role_order(int $first, int $second): void {
        global $DB;
        $roles = $DB->get_records('smoothlingua_grprole', ['assignmentid' => $first], 'roleindex ASC');
        $DB->delete_records('smoothlingua_grprole', ['assignmentid' => $second]);
        foreach ($roles as $role) {
            unset($role->id);
            $role->assignmentid = $second;
            $DB->insert_record('smoothlingua_grprole', $role);
        }
    }

    /** @return array<int,array> Действующие роли субъекта по идентификатору назначения. */
    private function roles(int $userid, int $target): array {
        $cm = $this->assignment_cm($userid);
        $publication = reader::read_display_publication($cm);
        self::assertNotNull($publication);
        $result = context::resolve($cm, $publication, $userid, [$target]);
        self::assertSame('assigned', $result[$target]['state']);
        return array_column($result[$target]['assignments'], null, 'assignmentid');
    }

    /** Открывает тот же выбор состава и ветви, что передаёт ссылка плеера. */
    private function submit_request(int $userid, array $nodes, array $role, string $answer = 'answer'): array {
        $cm = $this->assignment_cm($userid);
        $target = $nodes['choice'];
        $branch = $role['branchnodeid'];
        $source = array_search($branch, $nodes, true) . '-answer';
        $route = page_view::parse_request([
            'pageid' => 'Page', 'variant' => "$target.$branch", 'assignment' => "$target.{$role['assignmentid']}",
        ]);
        $prepared = page_view::prepare($cm, $cm->context, $userid, $route, openview: true);
        self::assertNotNull($prepared['viewnonce']);
        $page = $prepared['page'];
        return [
            'operation' => 'submit', 'page' => $page['locator'], 'contentid' => $this->contentid, 'ownerid' => $nodes[$source],
            'assignmentid' => $role['assignmentid'], 'passno' => $role['passno'],
            'viewnonce' => $prepared['viewnonce'], 'workversion' => 0, 'requestid' => bin2hex(random_bytes(16)),
            'managedchoices' => [['blockid' => $target, 'branchid' => $branch, 'viewkey' => $page['viewkeys'][$target]]],
            'freechoices' => [], 'input' => [['nodeid' => $source, 'values' => [['inputindex' => 1, 'textvalue' => $answer]]]],
        ];
    }

    /** Выполняет штатную команду после разбора запроса. */
    private function execute(int $userid, array $request): array {
        $cm = $this->assignment_cm($userid);
        return submission::execute(snapshot::read($cm, $cm->context, $userid, true), $request);
    }

    /** Возвращает сохранённую попытку после проверки точной связки с исходным проходом. */
    private function accepted_attempt(int $userid, array $request, int $assignmentid, int $passno, bool $complete = true): int {
        global $DB;
        $result = $this->execute($userid, $request);
        self::assertSame('accepted', $result['state'], var_export($result, true));
        self::assertSame((int) $complete, $result['outcome']['correctunits']);
        $attemptid = (int) $result['attemptid'];
        self::assertTrue($DB->record_exists('smoothlingua_grpwork', compact('attemptid', 'assignmentid', 'passno')));
        return $attemptid;
    }

    /** Проверяет идемпотентную квитанцию о приёме исходного результата. */
    private function assert_receipt(int $userid, array $request, int $attemptid): void {
        $receipt = $this->execute($userid, $request);
        self::assertSame('replayed', $receipt['state']);
        self::assertSame((string) $attemptid, $receipt['attemptid']);
    }

    /** Сверяет историю, постраничное чтение и сохранённые контексты одной работы. */
    private function assert_history(int $author, int $first, int $second, int $firstattempt, int $secondattempt, int $owner): void {
        $cm = $this->assignment_cm($author);
        self::assertCount(2, work::list_history($cm, $author, null, 10));
        self::assertCount(1, work::list_history($cm, $author, $secondattempt, 10));
        $firsthistory = work::read_history_attempt($cm, $author, $firstattempt);
        $secondhistory = work::read_history_attempt($cm, $author, $secondattempt);
        self::assertNotNull($firsthistory);
        self::assertNotNull($secondhistory);
        self::assertSame('answer', $firsthistory['answers'][0]['values'][0]['textvalue']);
        self::assertSame(self::SECOND_ANSWER, $secondhistory['answers'][0]['values'][0]['textvalue']);
        self::assertSame($first, context::history($this->cmid, $owner, $author, $first, 1)['assignmentid']);
        self::assertSame($second, context::history($this->cmid, $owner, $author, $second, 1)['assignmentid']);
        self::assertNull(context::history($this->cmid, $owner, $author, $first, 2));
    }

    /** Считает новые возможности Moodle для обновления состояния конкретного учащегося. */
    private function completion_tasks(int $userid): int {
        $count = 0;
        foreach (manager::get_adhoc_tasks(refresh_assignment_completion::class) as $task) {
            $data = $task->get_custom_data();
            if (($data->cmid ?? null) === $this->cmid && ($data->userid ?? null) === $userid) {
                $count++;
            }
        }
        return $count;
    }

    /** @return array{array,int} Команда и сохранённый результат первого прохода. */
    private function submit_first_role(int $userid, array $nodes, int $assignment): array {
        $this->setUser($userid);
        $role = $this->roles($userid, $nodes['choice'])[$assignment];
        $request = $this->submit_request($userid, $nodes, $role);
        return [$request, $this->accepted_attempt($userid, $request, $assignment, 1)];
    }

    /** Оставляет в старой вкладке рабочую форму повторной сдачи с актуальной версией. */
    private function pending_submission(int $userid, array $nodes, array $role): array {
        $request = $this->submit_request($userid, $nodes, $role);
        $redo = $this->execute($userid, array_replace($request, ['operation' => 'redo', 'input' => []]));
        self::assertSame('accepted', $redo['state']);
        return array_replace($request, ['workversion' => $redo['workversion'], 'requestid' => bin2hex(random_bytes(16))]);
    }

    /** Подтверждает обмен как сам участник и проверяет момент общего сдвига. */
    private function assert_confirmation(int $userid, int $target, int $assignment, bool $advanced): void {
        $role = $this->roles($userid, $target)[$assignment];
        $result = cycle::confirm($this->cmid, $target, $userid, $assignment, 1, $role['confirmversion']);
        self::assertSame($advanced ? 'advanced' : 'confirmed', $result['status']);
        self::assertSame($advanced, $result['advanced']);
    }

    /** Прямой доступ к карточке следует действующей роли, в том числе после повтора старой квитанции. */
    private function assert_rotated_access(int $userid, array $nodes, array $oldrole, array $latest): void {
        $cm = $this->assignment_cm($userid);
        $view = snapshot::read($cm, $cm->context, $userid);
        $oldbranch = array_search($oldrole['branchnodeid'], $nodes, true);
        $newbranch = array_search($latest['branchnodeid'], $nodes, true);
        self::assertNull($view->card($oldbranch . '-card'));
        self::assertNotNull($view->card($newbranch . '-card'));
    }
}
