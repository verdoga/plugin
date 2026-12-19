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

namespace mod_smoothlingua\local\assignment;

use advanced_testcase;
use core_privacy\local\request\approved_contextlist;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\player\page_view;
use mod_smoothlingua\local\player\review_source;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\local\player\submission;
use mod_smoothlingua\local\player\work;
use mod_smoothlingua\local\review\access;
use mod_smoothlingua\local\review\confirmation;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\intake;
use mod_smoothlingua\local\review\result;
use mod_smoothlingua\local\speaking\speaking_fixture;
use mod_smoothlingua\privacy\provider as privacy_provider;
use mod_smoothlingua\task\dispatch_review_notices;
use mod_smoothlingua\task\process_review_source;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/../speaking/speaking_fixture.php');

/**
 * Проверяет полную матрицу назначенных проходов на настоящих сдачах.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(review_source::class)]
#[CoversClass(cycle::class)]
final class review_cycle_test extends advanced_testcase {
    use speaking_fixture;

    /** Только последний обязательный результат открывает работу обоих проходов. */
    public function test_full_cycle_binds_both_passes_and_preserves_prior_attempt_coverage(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        $users = $this->assignment_users(2);
        $nodes = $this->publish_mixed_cycle();
        $assignment = $this->make_assignment($nodes['cycle'], $users, true);
        $this->enable_teacher_review();
        [$speaker, $writer] = $this->order_first_pass($users, $nodes, $assignment);
        $speech1 = $this->submit_joint($speaker, $nodes['utterance'], $assignment, 1);
        $this->assert_cycle_waits($assignment, $speaker, $speech1['recordid']);
        $auto1 = $this->submit_automatic($writer, $nodes, $assignment, 1);
        $this->advance_roles($users, $nodes['cycle'], $assignment);
        $auto2 = $this->submit_automatic($speaker, $nodes, $assignment, 2);
        $this->assert_cycle_waits($assignment, $speaker, $speech1['recordid']);

        $speech2 = $this->submit_joint($writer, $nodes['utterance'], $assignment, 2);
        $ids = [$speech1['recordid'], $auto1, $auto2, $speech2['recordid']];
        $this->assert_cycle_pin($assignment, $nodes['cycle'], $users, $ids);
        $this->assert_cycle_intent($assignment);
        $reviewid = $this->admit_cycle($assignment);
        $this->assert_mixed_detail($reviewid, $assignment, $ids);
        $this->assert_cycle_notices($reviewid, []);
        $this->confirm_cycle($reviewid, 'First cycle feedback.');
        $this->assert_marks($ids, [1, 0, 0, 1]);
        $this->assert_cycle_notices($reviewid, [$ids[0] => $speaker, $ids[3] => $writer]);

        $this->assert_cycle_replacement($speaker, $writer, $nodes, $assignment, $reviewid, $ids, $speech2);
    }

    /** Две речевые попытки каждого автора одной версии используют одну квитанцию Core. */
    public function test_collective_attempts_of_each_author_share_one_core_notification(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        $users = $this->assignment_users(2);
        $nodes = $this->publish_assignment_revision([
            ['cycle', 'variants', null],
            ['spoken', 'variant', 'cycle'],
            ['first-task', 'task', 'spoken', true],
            ['second-task', 'task', 'spoken', true],
            ['material', 'variant', 'cycle'],
            ['reading', 'text', 'material'],
        ]);
        $target = $nodes['cycle'];
        $assignment = $this->make_assignment($target, $users, true);
        $this->enable_teacher_review();
        $authors = $this->submit_collective_speech_pass($users, $nodes, $assignment, 1);
        $this->advance_roles($users, $target, $assignment);
        $authors += $this->submit_collective_speech_pass($users, $nodes, $assignment, 2);
        $reviewid = $this->admit_cycle($assignment);
        $this->assert_cycle_pin($assignment, $target, $users, array_keys($authors));
        $this->confirm_cycle($reviewid, 'Feedback on the two tasks.');
        $this->assert_cycle_notices($reviewid, $authors);

        $sink = $this->redirectMessages();
        \core\cron::setup_user();
        (new dispatch_review_notices())->execute();
        (new dispatch_review_notices())->execute();
        $messages = $sink->get_messages_by_component_and_type('mod_smoothlingua', 'teacherreviewcompleted');
        self::assertCount(2, $messages);
        self::assertEqualsCanonicalizing($users, array_map('intval', array_column($messages, 'useridto')));
        $messagesbyuser = array_column($messages, null, 'useridto');
        foreach ($authors as $attempt => $author) {
            $row = $DB->get_record('smoothlingua_reviewnotice', ['attemptid' => $attempt], '*', MUST_EXIST);
            self::assertSame('handedoff', $row->status);
            self::assertSame((int) $messagesbyuser[$author]->id, (int) $row->notificationid);
        }
        $this->assert_collective_notice_erasure($users, $reviewid, (int) $messagesbyuser[$users[1]]->id);
    }

    /**
     * Проверяет сохранение дедупликации второго автора после каскадного удаления версии.
     *
     * @param list<int> $users Авторы общего результата.
     * @param int $reviewid Точная версия.
     * @param int $notificationid Квитанция Core второго автора.
     */
    private function assert_collective_notice_erasure(array $users, int $reviewid, int $notificationid): void {
        global $DB;
        $this->setAdminUser();
        $context = \context_module::instance($this->cmid);
        privacy_provider::delete_data_for_user(new approved_contextlist(
            \core_user::get_user($users[0], '*', MUST_EXIST), 'mod_smoothlingua', [$context->id],
        ));
        self::assertFalse($DB->record_exists('smoothlingua_reviewwork', ['id' => $reviewid]));
        self::assertFalse($DB->record_exists('smoothlingua_reviewnotice', ['recipientid' => $users[0]]));
        $survivors = $DB->get_records('smoothlingua_reviewnotice', ['recipientid' => $users[1]]);
        self::assertCount(2, $survivors);
        foreach ($survivors as $row) {
            self::assertNull($row->workid);
            self::assertSame('handedoff', $row->status);
            self::assertSame($notificationid, (int) $row->notificationid);
            self::assertTrue($DB->record_exists('smoothlingua_attempt', ['id' => $row->attemptid, 'userid' => $users[1]]));
        }
    }

    /**
     * Выполняет все обязательные задачи речевой роли и подтверждает просмотр материала другой роли.
     *
     * @return array<int, int> Сданные попытки и их владельцы.
     */
    private function submit_collective_speech_pass(array $users, array $nodes, int $assignment, int $pass): array {
        $authors = [];
        foreach ($users as $user) {
            $role = $this->current_role($user, $nodes['cycle'], $assignment, $pass);
            if ($role['branchnodeid'] !== $nodes['spoken']) {
                $this->view_material_role($user, $nodes['cycle'], $assignment, $pass);
                continue;
            }
            foreach (['first-task', 'second-task'] as $key) {
                $done = $this->submit_joint($user, $nodes[$key], $assignment, $pass);
                $authors[$done['recordid']] = $user;
            }
        }
        return $authors;
    }

    /** Сдача фиксирует ключ цикла, когда точный срок зачисления исключает округлённые границы. */
    public function test_cycle_pins_review_proof_with_enrolment_between_rounded_boundaries(): void {
        global $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        $users = $this->assignment_users(2);
        $nodes = $this->publish_mixed_cycle();
        $assignment = $this->make_assignment($nodes['cycle'], $users, true);
        $this->enable_teacher_review();
        [$speaker, $writer] = $this->order_first_pass($users, $nodes, $assignment);
        $first = $this->submit_joint($speaker, $nodes['utterance'], $assignment, 1)['recordid'];
        $auto1 = $this->submit_automatic($writer, $nodes, $assignment, 1);
        $this->advance_roles($users, $nodes['cycle'], $assignment);
        $auto2 = $this->submit_automatic($speaker, $nodes, $assignment, 2);
        $sent = $this->send($writer, $nodes['utterance'], 'My last text.', $assignment, 2);

        $enrolment = $DB->get_record('user_enrolments', ['userid' => $writer], 'id,timestart,timeend', MUST_EXIST);
        $now = time();
        $remaining = 100 - $now % 100;
        if ($remaining < 5) {
            // Сдача должна успеть до конца периода даже при запуске теста на его границе.
            sleep($remaining);
            $now = time();
        }
        $start = intdiv($now, 100) * 100;
        $end = $start + 100;
        $DB->update_record('user_enrolments', ['id' => $enrolment->id, 'timestart' => $start, 'timeend' => $end]);
        self::assertSame($end, enrol_get_enrolment_end($this->courseid, $writer));
        $done = $this->act($writer, $nodes['utterance'], $this->done_command(2), $assignment, (int) $sent['scope']['chat']->id);
        $DB->update_record('user_enrolments', $enrolment);
        self::assertSame('applied', $done['status']);
        $last = $done['recordid'];
        $this->assert_cycle_pin($assignment, $nodes['cycle'], $users, [$first, $auto1, $auto2, $last]);
        $reviewid = $this->admit_cycle($assignment);
        self::assertSame($reviewid, $this->admit_cycle($assignment));
        self::assertSame(1, $DB->count_records('smoothlingua_reviewwork'));
    }

    /** Стирание старого подтверждения отменяет только унаследованное завершение текущего цикла. */
    public function test_erasure_reopens_current_cycle_when_only_inherited_coverage_was_lost(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        $users = $this->assignment_users(2);
        $nodes = $this->publish_mixed_cycle();
        $assignment = $this->make_assignment($nodes['cycle'], $users, true);
        $this->enable_teacher_review();
        [$speaker, $writer] = $this->order_first_pass($users, $nodes, $assignment);
        $first = $this->submit_joint($speaker, $nodes['utterance'], $assignment, 1)['recordid'];
        $auto1 = $this->submit_automatic($writer, $nodes, $assignment, 1);
        $this->advance_roles($users, $nodes['cycle'], $assignment);
        $auto2 = $this->submit_automatic($speaker, $nodes, $assignment, 2);
        $last = $this->submit_joint($writer, $nodes['utterance'], $assignment, 2)['recordid'];
        $origin = $this->admit_cycle($assignment);
        $this->confirm_cycle($origin, 'First cycle feedback.');
        $this->assert_marks([$first, $last], [1, 1]);

        $replaced = $this->submit_automatic($speaker, $nodes, $assignment, 2, repeat: true);
        self::assertNotSame($auto2, $replaced);
        $current = $this->admit_cycle($assignment);
        self::assertNotSame($origin, $current);
        $this->assert_cycle_pin($assignment, $nodes['cycle'], $users, [$first, $auto1, $replaced, $last]);
        $history = $this->exact_author_result($speaker, $first, $current);
        $stage = $history['stages']['teacher'];
        self::assertSame(['reviewed', 'off', 'already_reviewed'], [$history['state'], $stage['state'], $stage['reason']]);
        $this->assert_prior_coverage($speaker, $current, $origin, $first);
        $this->assert_cycle_notices($origin, [$first => $speaker, $last => $writer]);
        $this->assert_cycle_notices($current, []);

        $this->erase_teacher_feedback();
        $this->assert_marks([$first, $last, $replaced], [0, 0, 0]);
        $this->assert_inherited_route_reopened($speaker, $first, $origin, $current);
        self::assertSame($current, $this->admit_cycle($assignment));
        $this->assert_cycle_notices($origin, [$first => $speaker, $last => $writer], 'skipped');
        $this->assert_cycle_notices($current, []);
    }

    /** Новый маршрут не приписывает стёртое доказательство ни одной версии. */
    private function assert_inherited_route_reopened(int $author, int $attemptid, int $origin, int $current): void {
        $former = $this->exact_author_result($author, $attemptid, $origin);
        $previous = $former['stages']['teacher'];
        self::assertSame(['superseded', 'unavailable', 'reviewer_erased', []], [
            $former['state'], $previous['state'], $previous['reason'], $previous['confirmations'],
        ]);

        $currentresult = $this->exact_author_result($author, $attemptid, $current);
        $stage = $currentresult['stages']['teacher'];
        self::assertSame(['open', 'pending', null, null, []], [
            $currentresult['state'], $stage['state'], $stage['reason'], $stage['coveredby'], $stage['confirmations'],
        ]);
        $this->setUser($this->teacherid);
        $cm = $this->assignment_cm($this->teacherid);
        self::assertNotNull(access::for_source($cm, $this->teacherid, $current, 'teacher', $attemptid));
        self::assertNull(access::for_source($cm, $this->teacherid, $origin, 'teacher', $attemptid));
    }

    /** Читает результат автора по точным идентификаторам попытки и версии. */
    private function exact_author_result(int $author, int $attemptid, int $reviewid): array {
        $this->setUser($author);
        $history = result::for_attempt($this->assignment_cm($author), $author, $attemptid, $reviewid);
        self::assertNotNull($history);
        self::assertSame($reviewid, $history['workid']);
        return $history;
    }

    /** Стирает отзыв преподавателя из одобренного контекста урока. */
    private function erase_teacher_feedback(): void {
        $this->setAdminUser();
        $reviewer = \core_user::get_user($this->teacherid, '*', MUST_EXIST);
        $context = \context_module::instance($this->cmid);
        privacy_provider::delete_data_for_user(new approved_contextlist($reviewer, 'mod_smoothlingua', [$context->id]));
    }

    /** У полностью просмотренного цикла есть доказательство владельца без искусственной попытки. */
    public function test_material_only_cycle_pins_empty_manifest_without_creating_review(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        $users = $this->assignment_users(2);
        $nodes = $this->publish_assignment_revision([
            ['cycle', 'variants', null],
            ['left', 'variant', 'cycle'],
            ['left-reading', 'text', 'left'],
            ['right', 'variant', 'cycle'],
            ['right-reading', 'text', 'right'],
        ]);
        $assignment = $this->make_assignment($nodes['cycle'], $users, true);
        $this->enable_teacher_review();
        foreach ($users as $userid) {
            $this->view_material_role($userid, $nodes['cycle'], $assignment, 1);
        }
        $this->advance_roles($users, $nodes['cycle'], $assignment);
        $this->view_material_role($users[0], $nodes['cycle'], $assignment, 2);
        self::assertSame('awaiting', review_source::cycle($this->cmid, $assignment)['status']);
        $this->view_material_role($users[1], $nodes['cycle'], $assignment, 2);
        $this->assert_cycle_pin($assignment, $nodes['cycle'], $users, []);
        $this->assert_cycle_intent($assignment);
        self::assertSame(['status' => 'inapplicable', 'reviewid' => null], intake::accept_cycle($this->cmid, $assignment));
        self::assertSame(0, $DB->count_records('smoothlingua_grpwork', ['assignmentid' => $assignment]));
        self::assertSame(0, $DB->count_records('smoothlingua_reviewwork', ['cmid' => $this->cmid]));
    }

    /** Автор материалов открывает последнюю общую версию без доступа к чужой сдаче. */
    public function test_material_author_discovers_latest_exact_collective_result(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        [$first, $second, $outsider] = $this->assignment_users(3);
        [$nodes, $assignment] = $this->open_final_material_pass([$first, $second]);
        $target = $nodes['cycle'];
        $firstrole = $this->current_role($first, $target, $assignment, 2);
        [$author, $speaker] = $firstrole['branchnodeid'] === $nodes['left'] ? [$first, $second] : [$second, $first];
        $this->view_material_role($author, $target, $assignment, 2);
        self::assertNull(result::for_assignment($this->assignment_cm($author), $author, $assignment));

        $speech = $this->submit_joint($speaker, $nodes['speech'], $assignment, 2);
        $firstreview = $this->admit_cycle($assignment);
        $this->assert_author_assignment_result($author, $target, $assignment, $firstreview);
        $replacement = $this->replace_final_speech($speaker, $nodes['speech'], $assignment, $speech);
        $reviewid = $this->admit_cycle($assignment);
        self::assertNotSame($firstreview, $reviewid);
        $this->assert_author_assignment_result($author, $target, $assignment, $reviewid);
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['userid' => $author]));
        $this->confirm_cycle($reviewid, 'Feedback for the final version.');
        $this->assert_cycle_notices($reviewid, [$replacement => $speaker]);
        $this->setUser($author);

        $this->assert_collective_access_boundaries($author, $outsider, $assignment, $reviewid, $replacement);
        $this->create_assignment_activity();
        self::assertTrue($this->getDataGenerator()->enrol_user($author, $this->courseid, 'student'));
        $this->publish_assignment_revision([['unrelated', 'task', null]]);
        $this->setUser($author);
        self::assertNull(result::for_assignment($this->assignment_cm($author), $author, $assignment));
    }

    /** Первый проход подтверждает просмотр у всех, затем новая редакция добавляет одну речевую роль. */
    private function open_final_material_pass(array $users): array {
        $tree = [
            ['cycle', 'variants', null],
            ['left', 'variant', 'cycle'],
            ['left-reading', 'text', 'left'],
            ['right', 'variant', 'cycle'],
            ['right-reading', 'text', 'right'],
        ];
        $nodes = $this->publish_assignment_revision($tree);
        $assignment = $this->make_assignment($nodes['cycle'], $users, true);
        $this->enable_teacher_review();
        foreach ($users as $userid) {
            $this->view_material_role($userid, $nodes['cycle'], $assignment, 1);
        }
        $this->advance_roles($users, $nodes['cycle'], $assignment);
        $nodes = $this->publish_assignment_revision([...$tree, ['speech', 'task', 'right', true]], 2);
        return [$nodes, $assignment];
    }

    /** Возвращает точный текущий результат и ту же ссылку в допущенной строке плеера. */
    private function assert_author_assignment_result(int $author, int $target, int $assignment, int $reviewid): void {
        $role = $this->current_role($author, $target, $assignment, 2);
        $cm = $this->assignment_cm($author);
        $result = result::for_assignment($cm, $author, $assignment);
        self::assertNotNull($result);
        self::assertSame($reviewid, $result['workid']);
        self::assertInstanceOf(\moodle_url::class, $result['detailsurl']);
        $expected = "/mod/smoothlingua/review.php?cmid={$this->cmid}&reviewid={$reviewid}";
        self::assertSame($expected, $result['detailsurl']->out_as_local_url(false));
        self::assertSame($reviewid, result::for_author_review($cm, $author, $reviewid)['workid']);

        $page = $this->prepare_cycle_page($author, $target, $role['branchnodeid'], $assignment)['page'];
        $block = array_column($page['nodes'], null, 'nodeid')[$target];
        $row = array_column($block['assignmentrows'], null, 'assignmentid')[$assignment];
        self::assertInstanceOf(\moodle_url::class, $row['detailsurl']);
        self::assertSame($expected, $row['detailsurl']->out_as_local_url(false));
    }

    /** Открывает черновик и сдаёт новую собственную реплику последнего прохода. */
    private function replace_final_speech(int $speaker, int $node, int $assignment, array $speech): int {
        $chatid = (int) $speech['scope']['chat']->id;
        $redo = $this->act($speaker, $node, $this->redo_command($speech['recordid'], 2), $assignment, $chatid);
        self::assertSame('applied', $redo['status']);
        $this->send($speaker, $node, 'Another accepted version of the final role.', $assignment, 2);
        $accepted = $this->act($speaker, $node, $this->done_command(2, $redo['recordid']), $assignment, $chatid);
        self::assertSame('applied', $accepted['status']);
        return $accepted['recordid'];
    }

    /** Общий результат проверяет состав и не предоставляет отдельную чужую историю. */
    private function assert_collective_access_boundaries(
        int $author,
        int $outsider,
        int $assignment,
        int $reviewid,
        int $siblingattempt,
    ): void {
        $cm = $this->assignment_cm($author);
        self::assertNull(result::for_assignment($cm, $author, $assignment + 1));
        self::assertNull(result::for_attempt($cm, $author, $siblingattempt, $reviewid));
        self::assertNull(work::read_history_attempt($cm, $author, $siblingattempt));
        self::assertNull(access::for_source($cm, $author, $reviewid, 'teacher', $siblingattempt));

        $this->setUser($outsider);
        $foreigncm = $this->assignment_cm($outsider);
        self::assertNull(result::for_assignment($foreigncm, $outsider, $assignment));
        self::assertNull(result::for_author_review($foreigncm, $outsider, $reviewid));
    }

    /** Одна ветвь задаёт речь, другая проверяет одно точное текстовое значение. */
    private function publish_mixed_cycle(): array {
        global $DB;
        $nodes = $this->publish_assignment_revision([
            ['cycle', 'variants', null],
            ['speak', 'variant', 'cycle', null, 'Speech role'],
            ['utterance', 'task', 'speak', true],
            ['write', 'variant', 'cycle', null, 'Written role'],
            ['answer', 'question', 'write'],
        ]);
        $placement = $DB->get_field('smoothlingua_nodecontent', 'id', [
            'nodeid' => $nodes['answer'], 'contentid' => $this->contentid,
        ], MUST_EXIST);
        $DB->set_field('smoothlingua_nodecontent', 'checkable', 1, ['id' => $placement]);
        $dataid = $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $placement, 'sortindex' => 0, 'datatype' => 'text', 'datarole' => 'body',
            'textvalue' => text_storage::encode('Enter the example.'), 'hint' => '',
        ]);
        $DB->insert_record('smoothlingua_answerkey', [
            'dataid' => $dataid, 'sortindex' => 0, 'answertext' => text_storage::encode('example'),
        ]);
        return $nodes;
    }

    /** Сохраняет курс с включённой учительской стадией. */
    private function enable_teacher_review(): void {
        self::assertTrue(course_settings::save($this->courseid, false, true, $this->teacherid, [
            'peerreviewenabled' => false, 'teacherreviewenabled' => false,
        ]));
    }

    /** Подстраивает сценарий под фактическое начальное распределение, не меняя роли. */
    private function order_first_pass(array $users, array $nodes, int $assignment): array {
        [$first, $second] = $users;
        $role = $this->current_role($first, $nodes['cycle'], $assignment, 1);
        return $role['branchnodeid'] === $nodes['speak'] ? [$first, $second] : [$second, $first];
    }

    /** Проверяет актуальную серверную роль участника. */
    private function current_role(int $userid, int $target, int $assignment, int $pass): array {
        $this->setUser($userid);
        $cm = $this->assignment_cm($userid);
        $publication = reader::read_display_publication($cm);
        self::assertNotNull($publication);
        return context::require_current($cm, $publication, $target, $userid, $assignment, $pass);
    }

    /** Открывает страницу с точным составом и текущей ролью. */
    private function prepare_cycle_page(int $userid, int $target, int $branch, int $assignment): array {
        $cm = $this->assignment_cm($userid);
        $route = page_view::parse_request([
            'pageid' => 'Page', 'variant' => "$target.$branch", 'assignment' => "$target.$assignment",
        ]);
        $page = page_view::prepare($cm, $cm->context, $userid, $route, openview: true);
        self::assertNotNull($page['viewnonce']);
        return $page;
    }

    /** Сдаёт автопроверяемую роль из допущенной формы плеера. */
    private function submit_automatic(int $userid, array $nodes, int $assignment, int $pass, bool $repeat = false): int {
        $target = $nodes['cycle'];
        $branch = $nodes['write'];
        $role = $this->current_role($userid, $target, $assignment, $pass);
        self::assertSame($branch, $role['branchnodeid']);
        $prepared = $this->prepare_cycle_page($userid, $target, $branch, $assignment);
        $page = $prepared['page'];
        $cm = $this->assignment_cm($userid);
        $request = [
            'operation' => 'submit', 'page' => $page['locator'], 'contentid' => $this->contentid, 'ownerid' => $nodes['answer'],
            'assignmentid' => $assignment, 'passno' => $pass, 'viewnonce' => $prepared['viewnonce'],
            'workversion' => 0, 'requestid' => bin2hex(random_bytes(16)),
            'managedchoices' => [['blockid' => $target, 'branchid' => $branch, 'viewkey' => $page['viewkeys'][$target]]],
            'freechoices' => [], 'input' => [['nodeid' => 'answer', 'values' => [['inputindex' => 1, 'textvalue' => 'example']]]],
        ];
        if ($repeat) {
            $redo = ['operation' => 'redo', 'input' => []] + $request;
            $opened = submission::execute(snapshot::read($cm, $cm->context, $userid, true), $redo);
            self::assertSame('accepted', $opened['state']);
            $request['workversion'] = $opened['workversion'];
            $request['requestid'] = bin2hex(random_bytes(16));
        }
        $accepted = submission::execute(snapshot::read($cm, $cm->context, $userid, true), $request);
        self::assertSame('accepted', $accepted['state']);
        self::assertSame(1, $accepted['outcome']['correctunits']);
        $attemptid = (int) $accepted['attemptid'];
        self::assertGreaterThan(0, $attemptid);
        return $attemptid;
    }

    /** Записывает разрешённый просмотр материала через выданный плеером маркер. */
    private function view_material_role(int $userid, int $target, int $assignment, int $pass): void {
        $role = $this->current_role($userid, $target, $assignment, $pass);
        $prepared = $this->prepare_cycle_page($userid, $target, $role['branchnodeid'], $assignment);
        $page = $prepared['page'];
        $block = array_column($page['nodes'], null, 'nodeid')[$target];
        self::assertSame($assignment, $block['materialassignment']);
        $cm = $this->assignment_cm($userid);
        $saved = submission::record_material_view(snapshot::read($cm, $cm->context, $userid, true), [
            'nodeid' => $target, 'assignmentid' => $assignment, 'passno' => $pass,
            'page' => $page['locator'], 'viewnonce' => $prepared['viewnonce'], 'marker' => $block['materialmarker'],
        ]);
        self::assertSame('recorded', $saved['status']);
    }

    /** Оба участника подтверждают обмен после завершения своих ролей. */
    private function advance_roles(array $users, int $target, int $assignment): void {
        foreach ($users as $index => $userid) {
            $role = $this->current_role($userid, $target, $assignment, 1);
            $reply = cycle::confirm($this->cmid, $target, $userid, $assignment, 1, $role['confirmversion']);
            self::assertSame($index === 1 ? 'advanced' : 'confirmed', $reply['status']);
        }
    }

    /** Неоконченный цикл не допускает отдельную работу по попытке участника. */
    private function assert_cycle_waits(int $assignment, int $author, int $attemptid): void {
        $this->setUser(0);
        self::assertSame(['status' => 'awaiting', 'reviewid' => null], intake::accept_cycle($this->cmid, $assignment));
        self::assertSame(['status' => 'awaiting', 'reviewid' => null], intake::accept_attempt($attemptid));
        $this->setUser($author);
        $state = result::for_attempt($this->assignment_cm($author), $author, $attemptid);
        self::assertSame('awaiting', $state['state']);
        self::assertSame('cycle_not_ready', $state['reason']);
        self::assertSame('waiting', $state['stages']['teacher']['state']);
    }

    /** Сверяет точное множество ID и его отдельный ключ на записи назначения владельца. */
    private function assert_cycle_pin(int $assignment, int $target, array $users, array $ids): void {
        global $DB;
        $source = review_source::cycle($this->cmid, $assignment);
        self::assertEqualsCanonicalizing($ids, array_keys($source['attempts']));
        self::assertSame($target, $source['scope']['nodeid']);
        self::assertEqualsCanonicalizing($users, $source['scope']['authorids']);
        $row = $DB->get_record('smoothlingua_grpassign', ['id' => $assignment], '*', MUST_EXIST);
        sort($ids, SORT_NUMERIC);
        $expected = hash('sha256', json_encode([1, $ids], JSON_THROW_ON_ERROR));
        self::assertSame($expected, $row->reviewproofkey);
        self::assertSame(course_settings::epoch($this->courseid), (int) $row->reviewepoch);
        self::assertGreaterThan(0, (int) $row->reviewepoch);
    }

    /** Нативная транзакция владельца оставляет отдельное задание по идентификаторам назначения. */
    private function assert_cycle_intent(int $assignmentid): void {
        global $DB;
        $rows = $DB->get_records('task_adhoc', ['classname' => '\\' . process_review_source::class]);
        $arguments = array_map(static fn(\stdClass $row): array => json_decode($row->customdata, true), array_values($rows));
        self::assertContains(['cmid' => $this->cmid, 'assignmentid' => $assignmentid], $arguments);
    }

    /** Повторно выполняет приём в фоновом контексте и сохраняет один ID версии. */
    private function admit_cycle(int $assignment): int {
        $this->setUser(0);
        $task = new process_review_source();
        $task->set_custom_data(['cmid' => $this->cmid, 'assignmentid' => $assignment]);
        $task->execute();
        $task->execute();
        $replay = intake::accept_cycle($this->cmid, $assignment);
        self::assertSame('replayed', $replay['status']);
        self::assertIsInt($replay['reviewid']);
        return $replay['reviewid'];
    }

    /** Проверяющему доступны принятые контексты всех проходов с точной применимостью. */
    private function assert_mixed_detail(int $reviewid, int $assignment, array $ids): void {
        $this->setUser($this->teacherid);
        $cm = $this->assignment_cm($this->teacherid);
        $detail = result::for_review($cm, $this->teacherid, $reviewid, 'teacher');
        self::assertNotNull($detail);
        self::assertSame('cycle', $detail['sourcekind']);
        $members = array_column($detail['members'], null, 'attemptid');
        self::assertEqualsCanonicalizing($ids, array_keys($members));
        foreach ($ids as $index => $attemptid) {
            $member = $members[$attemptid];
            self::assertSame($assignment, $member['assignmentid']);
            self::assertSame($index < 2 ? 1 : 2, $member['passno']);
            $manual = $index === 0 || $index === 3;
            self::assertSame($manual, $member['requiresreview']);
            self::assertSame($manual, $member['speaking']);
            $grant = access::for_source($cm, $this->teacherid, $reviewid, 'teacher', $attemptid);
            self::assertNotNull($grant);
            self::assertSame($member['attemptid'], $grant['attemptid']);
            self::assertSame($member['throughmessageid'], $grant['throughmessageid']);
        }
    }

    /** Подтверждает общую позицию преподавателя для точной версии. */
    private function confirm_cycle(int $reviewid, string $comment, ?int $teacherid = null): void {
        $teacherid ??= $this->teacherid;
        $this->setUser($teacherid);
        $cm = $this->assignment_cm($teacherid);
        $detail = result::for_review($cm, $teacherid, $reviewid, 'teacher');
        self::assertNotNull($detail);
        $recorded = confirmation::confirm($cm, $teacherid, $reviewid, 'teacher', $comment, $detail['operationkey']);
        self::assertSame('accepted', $recorded['status']);
    }

    /** Проверяет отметки на попытках независимо от членства в общей версии. */
    private function assert_marks(array $attempts, array $flags): void {
        global $DB;
        foreach ($attempts as $index => $id) {
            self::assertSame($flags[$index], (int) $DB->get_field('smoothlingua_attempt', 'isteacherreviewed', ['id' => $id]));
        }
    }

    /** Черновик не заменяет готовый источник, принятая пересдача заменяет только одну связь. */
    private function assert_cycle_replacement(
        int $speaker,
        int $writer,
        array $nodes,
        int $assignment,
        int $oldreview,
        array $ids,
        array $speech2,
    ): void {
        $nodeid = $nodes['utterance'];
        $chat = (int) $speech2['scope']['chat']->id;
        $draft = $this->act($writer, $nodeid, $this->redo_command($ids[3], 2), $assignment, $chat);
        self::assertSame('applied', $draft['status']);
        self::assertSame($oldreview, $this->admit_cycle($assignment));

        $this->send($writer, $nodeid, 'Replacement speech for the final pass.', $assignment, 2);
        $new = $this->act($writer, $nodeid, $this->done_command(2, $draft['recordid']), $assignment, $chat);
        self::assertSame('applied', $new['status']);
        $newids = [$ids[0], $ids[1], $ids[2], $new['recordid']];
        $this->assert_cycle_pin($assignment, $nodes['cycle'], [$speaker, $writer], $newids);
        $newreview = $this->admit_cycle($assignment);
        self::assertNotSame($oldreview, $newreview);
        $this->assert_mixed_detail($newreview, $assignment, $newids);
        self::assertNull(access::for_source($this->assignment_cm($this->teacherid), $this->teacherid, $newreview, 'teacher', $ids[3]));
        $this->assert_marks($newids, [1, 0, 0, 0]);
        $this->assert_cycle_notices($newreview, []);
        $this->assert_prior_coverage($speaker, $newreview, $oldreview, $ids[0]);
        $this->assert_independent_replacement_survives_erasure($speaker, $writer, $newreview, $newids);
    }

    /** Независимый отзыв нового проверяющего не наследует доказательство старой версии. */
    private function assert_independent_replacement_survives_erasure(
        int $speaker,
        int $writer,
        int $reviewid,
        array $attempts,
    ): void {
        $generator = $this->getDataGenerator();
        $teacherid = (int) $generator->create_user()->id;
        self::assertTrue($generator->enrol_user($teacherid, $this->courseid, 'teacher'));
        $this->confirm_cycle($reviewid, 'Replacement feedback.', $teacherid);
        $this->assert_marks($attempts, [1, 0, 0, 1]);
        $this->assert_cycle_notices($reviewid, [$attempts[3] => $writer]);

        $sink = $this->redirectMessages();
        (new dispatch_review_notices())->execute();
        $messages = $sink->get_messages_by_component('mod_smoothlingua');
        $current = array_filter(
            $messages,
            static fn(\stdClass $message): bool => str_ends_with($message->contexturl, '&reviewid=' . $reviewid),
        );
        self::assertCount(1, $current);
        self::assertSame($writer, (int) reset($current)->useridto);
        self::assertSame('teacherreviewcompleted', reset($current)->eventtype);

        $this->erase_teacher_feedback();
        $this->assert_marks($attempts, [0, 0, 0, 1]);
        $carried = $this->exact_author_result($speaker, $attempts[0], $reviewid);
        self::assertNull($carried['stages']['teacher']['coveredby']);
        $new = $this->exact_author_result($writer, $attempts[3], $reviewid);
        self::assertSame('reviewed', $new['state']);
        self::assertSame('reviewed', $new['stages']['teacher']['state']);
        self::assertSame(['Replacement feedback.'], array_column($new['stages']['teacher']['confirmations'], 'comment'));
    }

    /**
     * Сверяет полное множество попыток и адресатов точной версии.
     *
     * @param int $reviewid Версия.
     * @param array<int, int> $authors Владельцы попыток с новой отметкой.
     * @param string $status Состояние квитанций.
     */
    private function assert_cycle_notices(int $reviewid, array $authors, string $status = 'pending'): void {
        global $DB;
        $rows = $DB->get_records('smoothlingua_reviewnotice', ['workid' => $reviewid], 'id');
        $actual = [];
        foreach ($rows as $row) {
            self::assertSame(['teacher', $status, null], [$row->kind, $row->status, $row->notificationid]);
            $actual[(int) $row->attemptid] = (int) $row->recipientid;
        }
        self::assertCount(count($authors), $rows);
        self::assertEquals($authors, $actual);
    }

    /** Историческая отметка от другой версии отображается с её собственным отзывом. */
    private function assert_prior_coverage(int $author, int $newreview, int $oldreview, int $attemptid): void {
        $this->setUser($author);
        $cm = $this->assignment_cm($author);
        $result = result::for_attempt($cm, $author, $attemptid, $newreview);
        self::assertSame([], $result['stages']['teacher']['confirmations']);
        $coverage = $result['stages']['teacher']['coveredby'];
        self::assertSame($oldreview, $coverage['reviewid']);
        self::assertSame(['First cycle feedback.'], array_column($coverage['confirmations'], 'comment'));
        self::assertSame([$oldreview], array_column($result['history'], 'reviewid'));
        self::assertSame('superseded', result::for_author_review($cm, $author, $oldreview)['state']);
    }
}
