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
use core\task\manager;
use core_privacy\local\request\approved_contextlist;
use mod_smoothlingua\event\review_action_failed;
use mod_smoothlingua\local\assignment\peer_rules;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\local\player\submission;
use mod_smoothlingua\local\speaking\speaking_fixture;
use mod_smoothlingua\privacy\provider as privacy_provider;
use mod_smoothlingua\task\reconcile_reviews;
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
#[CoversClass(reviewer::class)]
#[CoversClass(reconcile_reviews::class)]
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
        $this->assert_notice_kinds($reviewid, $attemptid, $author, []);

        $firstform = $this->review_form($first, $reviewid, 'peer');
        $firstreceipt = $this->confirm($first, $reviewid, 'peer', "One\r\nTwo", $firstform);
        self::assertSame('accepted', $firstreceipt['status']);
        self::assertSame('replayed', $this->confirm($first, $reviewid, 'peer', "One\nTwo", $firstform)['status']);
        self::assertSame('conflict', $this->confirm($first, $reviewid, 'peer', 'A different comment', $firstform)['status']);
        self::assertSame(0, $this->review_queue($this->teacherid, 'teacher')['total']);
        self::assertSame(0, (int) $DB->get_field('smoothlingua_attempt', 'ispeerreviewed', ['id' => $attemptid]));

        $this->assert_notice_kinds($reviewid, $attemptid, $author, []);

        $secondform = $this->review_form($second, $reviewid, 'peer');
        self::assertSame('accepted', $this->confirm($second, $reviewid, 'peer', 'Second reader', $secondform)['status']);
        self::assertSame(1, (int) $DB->get_field('smoothlingua_attempt', 'ispeerreviewed', ['id' => $attemptid]));
        $this->assert_notice_kinds($reviewid, $attemptid, $author, ['peer']);
        self::assertSame('replayed', $this->confirm($second, $reviewid, 'peer', 'Second reader', $secondform)['status']);
        $this->assert_shared_teacher_receipt($otherteacher, $reviewid);
        $this->assert_finished_result($author, $attemptid, $reviewid);
        coverage::reproject($this->cmid, [$attemptid]);
        intake::reconcile($reviewid, null);
        $this->assert_notice_kinds($reviewid, $attemptid, $author, ['peer', 'teacher']);
    }

    /**
     * Сверяет все квитанции работы с реальными переходами попытки её автора.
     *
     * @param int $reviewid Версия работы.
     * @param int $attemptid Попытка.
     * @param int $author Владелец попытки.
     * @param list<string> $kinds Стадии в порядке записи.
     */
    private function assert_notice_kinds(int $reviewid, int $attemptid, int $author, array $kinds): void {
        global $DB;
        $rows = $DB->get_records('smoothlingua_reviewnotice', ['workid' => $reviewid], 'id');
        self::assertSame($kinds, array_values(array_column($rows, 'kind')));
        foreach ($rows as $row) {
            self::assertSame([$attemptid, $author, 'pending', null], [
                (int) $row->attemptid, (int) $row->recipientid, $row->status, $row->notificationid,
            ]);
        }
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

    /** Повреждённая граница переписки закрывает доступ только к одной работе. */
    public function test_missing_speaking_boundary_isolated_in_queue_and_reconciliation(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity(NOGROUPS);
        $node = $this->publish_assignment_revision([['speaking-boundary', 'task', null, true]])['speaking-boundary'];
        $this->enable_routes();
        $reviews = [];
        foreach ($this->assignment_users(65) as $author) {
            $attempt = $this->accepted_text($author, $node);
            $reviews[$attempt] = $this->open_route($attempt);
        }
        $attempt = array_key_first($reviews);
        $badreview = $reviews[$attempt];
        $lastreview = end($reviews);
        $oldform = $this->review_form($this->teacherid, $badreview, 'teacher');
        $source = $DB->get_record('smoothlingua_spwork', ['attemptid' => $attempt], '*', MUST_EXIST);
        $DB->set_field('smoothlingua_spwork', 'throughmessageid', 0, ['id' => $source->id]);

        $listing = $this->review_queue($this->teacherid, 'teacher');
        self::assertSame(64, $listing['total']);
        self::assertNotContains($badreview, array_column($listing['rows'], 'reviewid'));
        $after = array_intersect_key(end($listing['rows']), ['timequeued' => true, 'positionid' => true]);
        $next = queue::for_reviewer($this->courseid, $this->teacherid, 'teacher', $this->cmid, 0, 20, $after);
        self::assertSame([64, 1, $next['rows'][0]['positionid']], [$next['total'], $next['page'], $next['focusid']]);
        $cm = $this->assignment_cm($this->teacherid);
        self::assertNull(result::for_review($cm, $this->teacherid, $badreview, 'teacher'));
        self::assertNull(access::for_source($cm, $this->teacherid, $badreview, 'teacher', $attempt));
        self::assertNotContains($this->confirm($this->teacherid, $badreview, 'teacher', 'Rejected', $oldform)['status'], [
            'accepted', 'replayed',
        ]);
        self::assertSame(0, (int) $DB->get_field('smoothlingua_attempt', 'isteacherreviewed', ['id' => $attempt]));

        $this->setAdminUser();
        $sink = $this->redirectEvents();
        $writes = $DB->perf_get_writes();
        $overview = queue::overview((int) $USER->id, $this->courseid, 'closed', 0, 20);
        self::assertSame([$badreview], array_column($overview['rows'], 'reviewid'));
        self::assertSame(1, $overview['total']);
        self::assertSame('source_unavailable', $overview['rows'][0]['reason']);
        self::assertArrayNotHasKey('operationkey', $overview['rows'][0]);
        $lastpage = queue::overview((int) $USER->id, $this->courseid, null, 64, 25);
        self::assertSame(['rows' => $overview['rows'], 'total' => 65, 'page' => 2, 'focusid' => null], $lastpage);
        self::assertSame($writes, $DB->perf_get_writes());
        self::assertSame([], $sink->get_events());
        $sink->close();

        $this->assert_reconciliation_continues($badreview, $lastreview);
        $DB->set_field('smoothlingua_spwork', 'throughmessageid', $source->throughmessageid, ['id' => $source->id]);
        $DB->set_field('user', 'suspended', 0, ['id' => $this->teacherid]);
        intake::reconcile($badreview, null);
        $restored = $this->review_form($this->teacherid, $badreview, 'teacher');
        self::assertSame($oldform['operationkey'], $restored['operationkey']);
        self::assertSame(1, $DB->count_records('smoothlingua_reviewdecision', ['workid' => $badreview, 'kind' => 'teacher']));
    }

    /** Посторонняя незамкнутая связь не делает укороченный состав версии допустимым. */
    public function test_overview_counts_invalid_members_before_projecting_routes(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity(NOGROUPS);
        [$author] = $this->assignment_users(1);
        $node = $this->publish_assignment_revision([['review-speech', 'task', null, true]])['review-speech'];
        $this->enable_routes();
        $attempt = $this->accepted_text($author, $node);
        $reviewid = $this->open_route($attempt);
        $extra = (int) $DB->get_field_sql('SELECT MAX(id) FROM {smoothlingua_attempt}') + 1;
        $this->setAdminUser();
        self::assertSame([$reviewid], array_column(queue::overview((int) $USER->id, null, 'open', 0, 25)['rows'], 'reviewid'));

        $DB->insert_record('smoothlingua_reviewattempt', ['workid' => $reviewid, 'attemptid' => $extra, 'requiresreview' => 0]);
        $listing = queue::overview((int) $USER->id, null, 'closed', 0, 25);
        self::assertSame([$reviewid], array_column($listing['rows'], 'reviewid'));
        self::assertSame('source_unavailable', $listing['rows'][0]['reason']);
        self::assertSame(0, queue::overview((int) $USER->id, null, 'open', 0, 25)['total']);
        self::assertSame(['rows' => [], 'total' => 0, 'page' => 0, 'focusid' => null], queue::overview($author, null, null, 0, 25));
    }

    /** Утрата части обычного снимка закрывает review, сохраняя разрешённые авторские метаданные. */
    public function test_missing_exercise_snapshot_is_reported_to_its_author(): void {
        global $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity(NOGROUPS);
        [$author] = $this->assignment_users(1);
        $nodes = $this->publish_assignment_revision([['exercise', 'task', null], ['prompt', 'question', 'exercise']]);
        $placement = ['nodeid' => $nodes['prompt'], 'contentid' => $this->contentid];
        $DB->set_field('smoothlingua_nodecontent', 'checkable', 0, $placement);
        $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $DB->get_field('smoothlingua_nodecontent', 'id', $placement, MUST_EXIST),
            'sortindex' => 0, 'datatype' => 'text', 'datarole' => 'body', 'textvalue' => 'Manual feedback.', 'hint' => '',
        ]);
        $this->enable_routes();
        $this->setUser($author);
        $cm = $this->assignment_cm($author);
        $view = snapshot::read($cm, $cm->context, $author, true);
        $page = $view->page('Page')['locator'];
        $accepted = submission::execute($view, [
            'operation' => 'submit', 'page' => $page, 'contentid' => $this->contentid, 'ownerid' => $nodes['exercise'],
            'managedchoices' => [], 'freechoices' => [], 'viewnonce' => $view->open_view($page), 'workversion' => 0,
            'requestid' => bin2hex(random_bytes(16)),
            'input' => [['nodeid' => 'prompt', 'values' => [['inputindex' => 1, 'textvalue' => 'Saved response.']]]],
        ]);
        self::assertSame('accepted', $accepted['state']);
        $attempt = (int) $accepted['attemptid'];
        $review = $this->open_route($attempt);
        self::assertSame(1, $this->review_queue($this->teacherid, 'teacher')['total']);
        $DB->delete_records('smoothlingua_attemptpart', ['attemptid' => $attempt, 'partno' => 1]);

        self::assertSame(0, $this->review_queue($this->teacherid, 'teacher')['total']);
        $this->setUser($author);
        $details = result::for_attempt($cm, $author, $attempt, $review);
        self::assertSame([$review, 'closed', 'source_unavailable'], [$details['workid'], $details['state'], $details['reason']]);
        self::assertSame([], $details['stages']['teacher']['confirmations']);
    }

    /**
     * Проверяет диагностическое событие, состояние повреждённой работы и продолжение по следующему ID.
     *
     * @param int $badreview Работа с повреждённым источником.
     * @param int $lastreview Работа за пределами первой порции.
     */
    private function assert_reconciliation_continues(int $badreview, int $lastreview): void {
        global $DB;

        $DB->set_field('user', 'suspended', 1, ['id' => $this->teacherid]);
        $sink = $this->redirectEvents();
        $task = new reconcile_reviews();
        $task->set_custom_data(['courseid' => $this->courseid, 'cmid' => $this->cmid, 'cursor' => 0]);
        $task->execute();
        $errors = array_filter($sink->get_events(), static fn(\core\event\base $event): bool => $event instanceof review_action_failed);
        $sink->close();
        self::assertCount(1, $errors);
        self::assertSame(
            ['operation' => 'reconcile', 'kind' => 'work', 'reason' => 'technical_failure'],
            reset($errors)->other,
        );
        self::assertSame('open', work::record($badreview)->state);
        self::assertSame('open', work::record($lastreview)->state);
        $continuations = array_filter(
            manager::get_adhoc_tasks(reconcile_reviews::class),
            fn(reconcile_reviews $task): bool => (int) ($task->get_custom_data()->courseid ?? 0) === $this->courseid
                && (int) ($task->get_custom_data()->cmid ?? 0) === $this->cmid
                && ($task->get_custom_data()->cursor ?? 0) > 0,
        );
        self::assertCount(1, $continuations);
        reset($continuations)->execute();
        self::assertSame('blocked', work::record($lastreview)->state);
    }

    /** Подбор проверяющего использует границы зачисления с точностью до секунды. */
    public function test_teacher_route_uses_exact_enrolment_window(): void {
        global $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity(NOGROUPS);
        [$author] = $this->assignment_users(1);
        $node = $this->publish_assignment_revision([['teacher-enrolment', 'task', null, true]])['teacher-enrolment'];
        $this->enable_routes();
        $review = $this->open_route($this->accepted_text($author, $node));
        $enrolid = $DB->get_field('enrol', 'id', ['courseid' => $this->courseid, 'enrol' => 'manual'], MUST_EXIST);
        $enrolment = $DB->get_record('user_enrolments', ['enrolid' => $enrolid, 'userid' => $this->teacherid], '*', MUST_EXIST);
        $now = time();
        $rounded = (int) round($now, -2);
        $enrolment->timestart = $rounded <= $now ? $now : $now - 100;
        $enrolment->timeend = $rounded > $now + 5 ? $rounded : 0;
        $DB->update_record('user_enrolments', $enrolment);
        self::assertSame([$review], array_column($this->review_queue($this->teacherid, 'teacher')['rows'], 'reviewid'));

        $enrolment->timestart = $now + 100;
        $enrolment->timeend = 0;
        $DB->update_record('user_enrolments', $enrolment);
        self::assertSame(0, $this->review_queue($this->teacherid, 'teacher')['total']);
        $enrolment->timestart = $now - 100;
        $enrolment->timeend = $now - 1;
        $DB->update_record('user_enrolments', $enrolment);
        self::assertSame(0, $this->review_queue($this->teacherid, 'teacher')['total']);
        $enrolment->timeend = 0;
        $enrolment->status = ENROL_USER_SUSPENDED;
        $DB->update_record('user_enrolments', $enrolment);
        self::assertSame(0, $this->review_queue($this->teacherid, 'teacher')['total']);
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
