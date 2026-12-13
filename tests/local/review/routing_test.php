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

namespace mod_smoothlingua\local\review;

use advanced_testcase;
use context_course;
use core_privacy\local\request\approved_contextlist;
use mod_smoothlingua\local\assignment\peer_rules;
use mod_smoothlingua\local\speaking\speaking_fixture;
use mod_smoothlingua\privacy\provider as privacy_provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../speaking/speaking_fixture.php');

/**
 * Проверяет переходы очереди на реальной текстовой речевой сдаче.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(intake::class)]
#[CoversClass(queue::class)]
#[CoversClass(result::class)]
#[CoversClass(confirmation::class)]
#[CoversClass(access::class)]
final class routing_test extends advanced_testcase {
    use speaking_fixture;

    /** Одно подтверждение общей позиции возможно только после всех назначенных студентов. */
    public function test_two_peers_gate_one_shared_teacher_receipt(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity(NOGROUPS);
        [$author, $first, $second, $unassigned] = $this->assignment_users(4);
        $node = $this->publish_assignment_revision([['review-speech', 'task', null, true]])['review-speech'];
        $otherteacher = (int) $this->getDataGenerator()->create_user()->id;
        self::assertTrue($this->getDataGenerator()->enrol_user($otherteacher, $this->courseid, 'teacher'));
        $this->enable_routes();
        $this->add_pair($author, $first);
        $this->add_pair($author, $first);
        $this->add_pair($author, $second);
        $attemptid = $this->accepted_text($author, $node);
        $reviewid = $this->open_route($attemptid);
        $this->assert_initial_roster($author, $first, $second, $unassigned, $otherteacher, $attemptid, $reviewid);

        $firstform = $this->review_form($first, $reviewid, 'peer');
        $firstreceipt = $this->confirm($first, $reviewid, 'peer', "One\r\nTwo", $firstform);
        self::assertSame('accepted', $firstreceipt['status']);
        self::assertSame('replayed', $this->confirm($first, $reviewid, 'peer', "One\nTwo", $firstform)['status']);
        self::assertSame('conflict', $this->confirm($first, $reviewid, 'peer', 'A different comment', $firstform)['status']);
        self::assertSame(0, $this->review_queue($this->teacherid, 'teacher')['total']);
        self::assertSame(0, (int) $DB->get_field('smoothlingua_attempt', 'ispeerreviewed', ['id' => $attemptid]));

        $secondform = $this->review_form($second, $reviewid, 'peer');
        self::assertSame('accepted', $this->confirm($second, $reviewid, 'peer', 'Second reader', $secondform)['status']);
        self::assertSame(1, (int) $DB->get_field('smoothlingua_attempt', 'ispeerreviewed', ['id' => $attemptid]));
        $this->assert_shared_teacher_receipt($otherteacher, $reviewid);
        $this->assert_finished_result($author, $attemptid, $reviewid);
    }

    /** Снятый допуск закрывает прямые чтения и устаревший вызов до следующей сверки. */
    public function test_removed_peer_recovers_with_a_fresh_challenge(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity(NOGROUPS);
        [$author, $peer, $otherpeer] = $this->assignment_users(3);
        $node = $this->publish_assignment_revision([['peer-speech', 'task', null, true]])['peer-speech'];
        $this->enable_routes();
        $groupid = $this->add_pair($author, $peer);
        $this->add_pair($author, $otherpeer);
        $attemptid = $this->accepted_text($author, $node);
        $reviewid = $this->open_route($attemptid);
        $oldform = $this->review_form($peer, $reviewid, 'peer');
        self::assertNotNull(access::for_source($this->assignment_cm($peer), $peer, $reviewid, 'peer', $attemptid));

        $this->setUser($this->teacherid);
        self::assertTrue(groups_remove_member($groupid, $peer));
        $this->assert_access_revoked($peer, $reviewid, $attemptid, $oldform);
        intake::reconcile($reviewid, $this->teacherid);
        self::assertSame(1, $this->review_queue($otherpeer, 'peer')['total']);
        self::assertSame(0, $this->review_queue($this->teacherid, 'teacher')['total']);

        $this->setUser($this->teacherid);
        self::assertTrue(groups_add_member($groupid, $peer));
        intake::reconcile($reviewid, $this->teacherid);
        $freshform = $this->review_form($peer, $reviewid, 'peer');
        self::assertNotSame($oldform['operationkey'], $freshform['operationkey']);
        self::assertNotContains($this->confirm($peer, $reviewid, 'peer', 'Stale', $oldform)['status'], ['accepted', 'replayed']);
        self::assertSame('accepted', $this->confirm($peer, $reviewid, 'peer', 'Fresh', $freshform)['status']);
    }

    /** Отсутствующая учебная пара сразу открывает применимую учительскую стадию. */
    public function test_no_pairs_routes_to_teacher_with_a_distinct_peer_reason(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity(NOGROUPS);
        [$author] = $this->assignment_users(1);
        $node = $this->publish_assignment_revision([['unpaired', 'task', null, true]])['unpaired'];
        $this->enable_routes();
        $attemptid = $this->accepted_text($author, $node);
        $reviewid = $this->open_route($attemptid);

        $this->setUser($author);
        $result = result::for_attempt($this->assignment_cm($author), $author, $attemptid);
        self::assertSame($reviewid, $result['workid']);
        self::assertSame('open', $result['state']);
        self::assertNull($result['reason']);
        self::assertSame('unavailable', $result['stages']['peer']['state']);
        self::assertSame('peer_no_pairs', $result['stages']['peer']['reason']);
        self::assertSame('pending', $result['stages']['teacher']['state']);
        self::assertSame(1, $this->review_queue($this->teacherid, 'teacher')['total']);
    }

    /** Проверяет потерю единственного доказательства и сохранение независимой стадии. */
    public static function historical_completion_cases(): array {
        return [
            'only teacher evidence' => [false, 'closed', 'review_disabled'],
            'independent peer evidence' => [true, 'reviewed', null],
        ];
    }

    /** Стирание отзыва не возобновляет исторический маршрут после смены поколения. */
    #[DataProvider('historical_completion_cases')]
    public function test_erased_teacher_evidence_in_disabled_epoch(bool $peer, string $expectedstate, ?string $reason): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity(NOGROUPS);
        [$author, $peerreviewer] = $this->assignment_users(2);
        $node = $this->publish_assignment_revision([['erased-review', 'task', null, true]])['erased-review'];
        $modes = ['peerreviewenabled' => $peer, 'teacherreviewenabled' => true];
        $disabled = ['peerreviewenabled' => false, 'teacherreviewenabled' => false];
        $this->save_review_modes($modes, $disabled);
        $epoch = course_settings::epoch($this->courseid);
        self::assertGreaterThan(0, $epoch);
        if ($peer) {
            $this->add_pair($author, $peerreviewer);
        }
        $attemptid = $this->accepted_text($author, $node);
        $reviewid = $this->open_route($attemptid);
        $this->complete_review_for_erasure($peer ? $peerreviewer : null, $reviewid);

        $this->save_review_modes($disabled, $modes);
        self::assertSame(0, course_settings::epoch($this->courseid));
        $this->assert_teacher_evidence_before_erasure($author, $attemptid, $reviewid);
        $this->erase_teacher_context();
        $this->assert_erased_teacher_history($author, $attemptid, $reviewid, $peer, $expectedstate, $reason);

        $this->save_review_modes($modes, $disabled);
        self::assertGreaterThan($epoch, course_settings::epoch($this->courseid));
        intake::reconcile($reviewid, $this->teacherid);
        self::assertSame($reviewid, $this->open_route($attemptid));
        $this->assert_erased_teacher_history($author, $attemptid, $reviewid, $peer, $expectedstate, $reason);
        self::assertSame(0, $this->review_queue($this->teacherid, 'teacher')['total']);
        self::assertSame(0, $this->review_queue($peerreviewer, 'peer')['total']);
    }

    /** Сохраняет независимые решения разных проверяющих штатным подтверждением. */
    private function complete_review_for_erasure(?int $peerreviewer, int $reviewid): void {
        if ($peerreviewer !== null) {
            $form = $this->review_form($peerreviewer, $reviewid, 'peer');
            $peerreceipt = $this->confirm($peerreviewer, $reviewid, 'peer', 'Independent peer feedback.', $form);
            self::assertSame('accepted', $peerreceipt['status']);
        }
        $form = $this->review_form($this->teacherid, $reviewid, 'teacher');
        $receipt = $this->confirm($this->teacherid, $reviewid, 'teacher', 'Teacher feedback to erase.', $form);
        self::assertSame('accepted', $receipt['status']);
    }

    /** Одно отключение удерживает подтверждённый результат и его засчитанное решение в истории. */
    private function assert_teacher_evidence_before_erasure(int $author, int $attemptid, int $reviewid): void {
        global $DB;
        $this->setUser($author);
        $history = result::for_attempt($this->assignment_cm($author), $author, $attemptid, $reviewid);
        self::assertSame('reviewed', $history['state']);
        self::assertSame('reviewed', $history['stages']['teacher']['state']);
        self::assertSame(['Teacher feedback to erase.'], array_column($history['stages']['teacher']['confirmations'], 'comment'));
        self::assertSame(1, (int) $DB->get_field('smoothlingua_reviewdecision', 'counted', [
            'workid' => $reviewid, 'kind' => 'teacher', 'reviewerid' => $this->teacherid,
        ], MUST_EXIST));
    }

    /** Стирает данные преподавателя через нативный Privacy API с утверждённым контекстом урока. */
    private function erase_teacher_context(): void {
        $this->setAdminUser();
        $teacher = \core_user::get_user($this->teacherid, '*', MUST_EXIST);
        $context = \context_module::instance($this->cmid);
        $approved = new approved_contextlist($teacher, 'mod_smoothlingua', [$context->id]);
        privacy_provider::delete_data_for_user($approved);
    }

    /** Точная история и проекции сохраняют только доказанные стадии, без ожидающих позиций. */
    private function assert_erased_teacher_history(
        int $author,
        int $attemptid,
        int $reviewid,
        bool $peer,
        string $expectedstate,
        ?string $reason,
    ): void {
        global $DB;
        $this->setUser($author);
        $history = result::for_attempt($this->assignment_cm($author), $author, $attemptid, $reviewid);
        self::assertNotNull($history);
        self::assertSame([$reviewid, $expectedstate, $reason], [$history['workid'], $history['state'], $history['reason']]);
        $row = $DB->get_record('smoothlingua_reviewwork', ['id' => $reviewid], 'state, reason', MUST_EXIST);
        self::assertSame([$expectedstate, $reason], [$row->state, $row->reason]);
        $teacher = $history['stages']['teacher'];
        self::assertSame(['unavailable', 'reviewer_erased', []], [$teacher['state'], $teacher['reason'], $teacher['confirmations']]);
        $peerstage = $history['stages']['peer'];
        self::assertSame($peer ? 'reviewed' : 'off', $peerstage['state']);
        self::assertSame($peer ? ['Independent peer feedback.'] : [], array_column($peerstage['confirmations'], 'comment'));
        $attempt = $DB->get_record('smoothlingua_attempt', ['id' => $attemptid], '*', MUST_EXIST);
        self::assertSame([(int) $peer, 0], [(int) $attempt->ispeerreviewed, (int) $attempt->isteacherreviewed]);
        $link = $DB->get_record('smoothlingua_reviewattempt', ['workid' => $reviewid, 'attemptid' => $attemptid], '*', MUST_EXIST);
        self::assertSame([(int) $peer, 0], [(int) $link->peercovered, (int) $link->teachercovered]);
        self::assertFalse($DB->record_exists('smoothlingua_reviewdecision', ['workid' => $reviewid, 'kind' => 'teacher']));
        self::assertFalse($DB->record_exists('smoothlingua_reviewdecision', ['workid' => $reviewid, 'state' => 'pending']));
    }

    /** Сверяет оба исходных режима и записывает новое состояние от имени преподавателя. */
    private function save_review_modes(array $modes, array $expected): void {
        $this->setUser($this->teacherid);
        self::assertTrue(course_settings::save(
            $this->courseid, $modes['peerreviewenabled'], $modes['teacherreviewenabled'], $this->teacherid, $expected,
        ));
    }

    /** Включает режимы через владельца настроек курса. */
    private function enable_routes(): void {
        self::assertTrue(course_settings::save($this->courseid, true, true, $this->teacherid, [
            'peerreviewenabled' => false, 'teacherreviewenabled' => false,
        ]));
    }

    /** Добавляет допустимую пару через штатное правило курса. */
    private function add_pair(int $author, int $peer): int {
        $groupid = $this->assignment_group([$author, $peer]);
        $context = context_course::instance($this->courseid);
        $candidates = peer_rules::candidate_groups($context, 'course', $this->courseid, 0, 20);
        $candidate = array_column($candidates['rows'], null, 'groupid')[$groupid];
        $result = peer_rules::change($context, 'course', $this->courseid, $groupid, 'add', $candidate['expected']);
        self::assertSame('saved', $result['status']);
        return $groupid;
    }

    /** Отправляет текст и принимает его обычной командой Done. */
    private function accepted_text(int $author, int $nodeid): int {
        $sent = $this->send($author, $nodeid, 'Text for manual feedback.');
        $done = $this->act($author, $nodeid, $this->done_command(), chatid: (int) $sent['scope']['chat']->id);
        self::assertSame('applied', $done['status']);
        return $done['recordid'];
    }

    /** Проводит серверный приём без Moodle-прав браузерного преподавателя. */
    private function open_route(int $attemptid): int {
        $this->setUser(0);
        $accepted = intake::accept_attempt($attemptid);
        self::assertContains($accepted['status'], ['accepted', 'replayed']);
        self::assertIsInt($accepted['reviewid']);
        self::assertSame(['status' => 'replayed', 'reviewid' => $accepted['reviewid']], intake::accept_attempt($attemptid));
        return $accepted['reviewid'];
    }

    /** Проверяет только ожидающие позиции, доступные реальному актору. */
    private function review_queue(int $userid, string $kind): array {
        $this->setUser($userid);
        return queue::for_reviewer($this->courseid, $userid, $kind, $this->cmid, 0, 20);
    }

    /** Получает одноразовый ключ из допущенной формы. */
    private function review_form(int $userid, int $reviewid, string $kind): array {
        $this->setUser($userid);
        $form = result::for_review($this->assignment_cm($userid), $userid, $reviewid, $kind);
        self::assertNotNull($form);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $form['operationkey']);
        return $form;
    }

    /** Передаёт комментарий и точный ключ назначения от того же пользователя. */
    private function confirm(int $userid, int $reviewid, string $kind, string $comment, array $form): array {
        $this->setUser($userid);
        return confirmation::confirm($this->assignment_cm($userid), $userid, $reviewid, $kind, $comment, $form['operationkey']);
    }

    /** Два неповторяющихся получателя блокируют общую учительскую позицию. */
    private function assert_initial_roster(int $author, int $first, int $second, int $other, int $teacher, int $attempt, int $work): void {
        foreach ([$first, $second] as $peer) {
            $queue = $this->review_queue($peer, 'peer');
            self::assertSame(1, $queue['total']);
            self::assertSame([$work], array_column($queue['rows'], 'reviewid'));
            self::assertArrayNotHasKey('operationkey', $queue['rows'][0]);
            self::assertArrayNotHasKey('queuekey', $queue['rows'][0]);
        }
        self::assertSame(0, $this->review_queue($other, 'peer')['total']);
        self::assertSame(0, $this->review_queue($author, 'peer')['total']);
        self::assertSame(0, $this->review_queue($teacher, 'teacher')['total']);
        self::assertNull(access::for_source($this->assignment_cm($teacher), $teacher, $work, 'teacher', $attempt));
        $this->setUser($author);
        $result = result::for_attempt($this->assignment_cm($author), $author, $attempt);
        self::assertSame('pending', $result['stages']['peer']['state']);
        self::assertSame('waiting', $result['stages']['teacher']['state']);
        self::assertSame('waiting_peer', $result['stages']['teacher']['reason']);
    }

    /** Оба преподавателя читают одну позицию, и только первый подтверждает её. */
    private function assert_shared_teacher_receipt(int $otherteacher, int $reviewid): void {
        $winning = $this->review_form($this->teacherid, $reviewid, 'teacher');
        $losing = $this->review_form($otherteacher, $reviewid, 'teacher');
        self::assertSame($winning['positionid'], $losing['positionid']);
        self::assertSame($winning['operationkey'], $losing['operationkey']);
        $comments = array_column($winning['result']['stages']['peer']['confirmations'], 'comment');
        self::assertEqualsCanonicalizing(["One\nTwo", 'Second reader'], $comments);
        $receipt = $this->confirm($this->teacherid, $reviewid, 'teacher', ' ', $winning);
        self::assertSame('accepted', $receipt['status']);
        $replay = $this->confirm($this->teacherid, $reviewid, 'teacher', '', $winning);
        self::assertSame('replayed', $replay['status']);
        self::assertSame($receipt['after'], $replay['after']);
        $loser = $this->confirm($otherteacher, $reviewid, 'teacher', '', $losing);
        self::assertSame(['status' => 'denied', 'after' => null, 'successor' => null], $loser);
        self::assertNull(result::for_review($this->assignment_cm($otherteacher), $otherteacher, $reviewid, 'teacher'));
    }

    /** Автор получает обе завершённые стадии без ключей подтверждения. */
    private function assert_finished_result(int $author, int $attemptid, int $reviewid): void {
        global $DB;
        $this->setUser($author);
        $result = result::for_attempt($this->assignment_cm($author), $author, $attemptid);
        self::assertSame($reviewid, $result['workid']);
        self::assertSame('reviewed', $result['state']);
        self::assertSame('reviewed', $result['stages']['peer']['state']);
        $teacher = $result['stages']['teacher']['confirmations'];
        self::assertCount(1, $teacher);
        self::assertSame('teacher', $teacher[0]['kind']);
        self::assertNull($teacher[0]['comment']);
        self::assertGreaterThan(0, $teacher[0]['timeconfirmed']);
        self::assertArrayNotHasKey('operationkey', $teacher[0]);
        self::assertSame(1, (int) $DB->get_field('smoothlingua_attempt', 'isteacherreviewed', ['id' => $attemptid]));
        self::assertSame(1, $DB->count_records('smoothlingua_reviewdecision', ['workid' => $reviewid, 'kind' => 'teacher']));
    }

    /** Удалённый получатель не может прочитать материал или подтвердить старую форму. */
    private function assert_access_revoked(int $peer, int $reviewid, int $attemptid, array $oldform): void {
        self::assertSame(0, $this->review_queue($peer, 'peer')['total']);
        self::assertNull(result::for_review($this->assignment_cm($peer), $peer, $reviewid, 'peer'));
        self::assertNull(access::for_source($this->assignment_cm($peer), $peer, $reviewid, 'peer', $attemptid));
        self::assertSame('denied', $this->confirm($peer, $reviewid, 'peer', 'Revoked', $oldform)['status']);
    }
}
