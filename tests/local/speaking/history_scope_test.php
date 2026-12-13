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

namespace mod_smoothlingua\local\speaking;

use cm_info;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\player\work;
use mod_smoothlingua\local\review\access as review_access;
use mod_smoothlingua\local\review\confirmation;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\intake;
use mod_smoothlingua\local\review\result;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/speaking_fixture.php');

/**
 * Проверяет срез принятой речевой работы в истории плеера.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(work::class)]
final class history_scope_test extends \advanced_testcase {
    use speaking_fixture;

    /** Повтор добавляет реплику в живой чат, а прежняя принятая работа сохраняет свой срез. */
    public function test_personal_history_is_frozen_across_redo_and_new_acceptance(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity(NOGROUPS);
        [$author] = $this->assignment_users(1);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $first = $this->send($author, $nodeid, 'Text from the first accepted version.');
        $chatid = (int) $first['scope']['chat']->id;
        $done = $this->act($author, $nodeid, $this->done_command(), chatid: $chatid);
        self::assertSame('applied', $done['status']);
        $acceptedid = $done['recordid'];

        $redo = $this->act($author, $nodeid, $this->redo_command($acceptedid), chatid: $chatid);
        self::assertSame('applied', $redo['status']);
        $draftid = $redo['recordid'];
        $new = $this->send($author, $nodeid, 'Text written after reopening the work.');
        $cm = $this->assignment_cm($author);
        self::assertSame($new['recordid'], conversation::history($new['scope'])['newest']);
        $this->assert_saved_history($cm, $author, $acceptedid, $chatid, 'individual', $first['recordid']);
        $this->assert_unavailable($cm, $author, $draftid);

        $repeat = $this->act($author, $nodeid, $this->done_command(workid: $draftid), chatid: $chatid);
        self::assertSame(['applied', $draftid], [$repeat['status'], $repeat['recordid']]);
        $this->assert_saved_history($cm, $author, $acceptedid, $chatid, 'individual', $first['recordid']);
        $this->assert_saved_history($cm, $author, $draftid, $chatid, 'individual', $new['recordid']);
    }

    /** Чужой учащийся и другой допущенный урок не открывают сохранённую работу автора. */
    public function test_history_requires_the_current_author_and_original_course_module(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity(NOGROUPS);
        [$author, $peer] = $this->assignment_users(2);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $sent = $this->send($author, $nodeid, 'An individual accepted response.');
        $chatid = (int) $sent['scope']['chat']->id;
        $accepted = $this->act($author, $nodeid, $this->done_command(), chatid: $chatid);
        self::assertSame('applied', $accepted['status']);
        $attemptid = $accepted['recordid'];
        $original = $this->assignment_cm($author);
        $this->assert_saved_history($original, $author, $attemptid, $chatid, 'individual', $sent['recordid']);

        $this->setUser($peer);
        $this->assert_unavailable($this->assignment_cm($peer), $peer, $attemptid);
        $this->assert_unavailable($original, $author, $attemptid);
        $this->setUser($this->teacherid);
        $this->assert_unavailable($this->assignment_cm($this->teacherid), $this->teacherid, $attemptid);

        $this->create_assignment_activity(NOGROUPS);
        self::assertTrue($this->getDataGenerator()->enrol_user($author, $this->courseid, 'student'));
        $other = $this->publish_assignment_revision([['another-speech', 'task', null, true]])['another-speech'];
        $scope = $this->scope($author, $other);
        self::assertNotSame((int) $original->id, (int) $scope['cm']->id);
        $this->assert_unavailable($scope['cm'], $author, $attemptid);
    }

    /** История старого прохода держит исходную границу и отвергает несовместимые связи. */
    public function test_joint_history_rejects_a_mismatched_node_chat_pass_or_boundary(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity();
        [$author, $partner] = $this->assignment_users(2);
        $nodes = $this->publish_assignment_revision([
            ['speech', 'task', null, true],
            ['separate-speech', 'task', null, true],
        ]);
        $nodeid = $nodes['speech'];
        $assignment = $this->make_assignment($nodeid, [$author, $partner], swaproles: true);
        [$attemptid, $chatid, $through] = $this->submit_first_joint_pass($author, $partner, $nodeid, $assignment);
        $alternate = $this->send($author, $nodes['separate-speech'], 'This line belongs to another chat.');
        $otherchat = (int) $alternate['scope']['chat']->id;
        $this->send($author, $nodeid, 'Text after the shared role changed.', $assignment, 2);
        $cm = $this->assignment_cm($author);
        $this->assert_saved_history($cm, $author, $attemptid, $chatid, 'assignment', $through);

        $workid = (int) $DB->get_field('smoothlingua_spwork', 'id', ['attemptid' => $attemptid], MUST_EXIST);
        $groupworkid = (int) $DB->get_field('smoothlingua_grpwork', 'id', ['attemptid' => $attemptid], MUST_EXIST);
        $invalid = [
            ['smoothlingua_attempt', $attemptid, 'nodeid', $nodes['separate-speech']],
            ['smoothlingua_spwork', $workid, 'chatid', $otherchat],
            ['smoothlingua_grpwork', $groupworkid, 'passno', 2],
            ['smoothlingua_spwork', $workid, 'throughmessageid', $alternate['recordid']],
        ];
        $this->assert_invalid_bindings($cm, $author, $attemptid, $invalid);
        $this->assert_saved_history($cm, $author, $attemptid, $chatid, 'assignment', $through);
    }

    /** Сохраняет обе сдачи и открывает второй проход после личных подтверждений. */
    private function submit_first_joint_pass(int $author, int $partner, int $nodeid, int $assignment): array {
        $first = $this->send($author, $nodeid, 'Author proof.', $assignment, 1);
        $last = $this->send($partner, $nodeid, 'Partner line before the author submitted.', $assignment, 1);
        $chatid = (int) $first['scope']['chat']->id;
        $accepted = $this->act($author, $nodeid, $this->done_command(1), $assignment, $chatid);
        self::assertSame('applied', $accepted['status']);
        $partnerdone = $this->act($partner, $nodeid, $this->done_command(1), $assignment, $chatid);
        self::assertSame('applied', $partnerdone['status']);

        $role = $this->scope($author, $nodeid, $assignment, $chatid)['role'];
        self::assertSame('available', $role['swapstate']);
        $version = $role['confirmversion'];
        self::assertFalse(cycle::confirm($this->cmid, $nodeid, $author, $assignment, 1, $version, $nodeid)['advanced']);
        $this->setUser($partner);
        self::assertTrue(cycle::confirm($this->cmid, $nodeid, $partner, $assignment, 1, $version, $nodeid)['advanced']);
        return [$accepted['recordid'], $chatid, $last['recordid']];
    }

    /** Подменяет по одной связи настоящей сдачи и восстанавливает её перед следующим чтением. */
    private function assert_invalid_bindings(cm_info $cm, int $author, int $attemptid, array $bindings): void {
        global $DB;
        foreach ($bindings as [$table, $id, $field, $foreign]) {
            $condition = ['id' => $id];
            $original = $DB->get_field($table, $field, $condition, MUST_EXIST);
            $DB->set_field($table, $field, $foreign, $condition);
            try {
                $this->assert_unavailable($cm, $author, $attemptid, "$table.$field");
            } finally {
                $DB->set_field($table, $field, $original, $condition);
            }
        }
    }

    /** Нативная проверка отдельного автора использует ту же принятую границу в общем чате. */
    public function test_native_review_binds_single_pass_speech_and_preserves_author_history(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        [$author, $partner] = $this->assignment_users(2);
        $nodeid = $this->publish_assignment_revision([['review-speech', 'task', null, true]])['review-speech'];
        $assignmentid = $this->make_assignment($nodeid, [$author, $partner]);
        self::assertTrue(course_settings::save($this->courseid, false, true, $this->teacherid, [
            'peerreviewenabled' => false, 'teacherreviewenabled' => false,
        ]));

        $first = $this->send($author, $nodeid, 'First accepted reply.', $assignmentid, 1);
        $chatid = (int) $first['scope']['chat']->id;
        $done = $this->act($author, $nodeid, $this->done_command(1), $assignmentid, $chatid);
        self::assertSame('applied', $done['status']);
        $attemptid = $done['recordid'];
        $reviewid = $this->accept_review_attempt($attemptid);
        $row = $DB->get_record('smoothlingua_reviewwork', ['id' => $reviewid], '*', MUST_EXIST);
        self::assertSame('attempt', $row->sourcekind);
        self::assertNull($row->assignmentid);

        $redo = $this->act($author, $nodeid, $this->redo_command($attemptid, 1), $assignmentid, $chatid);
        self::assertSame('applied', $redo['status']);
        $latest = $this->send($author, $nodeid, 'Reply after reopening the work.', $assignmentid, 1);
        $this->assert_saved_history($this->assignment_cm($author), $author, $attemptid, $chatid, 'assignment', $first['recordid']);
        $this->assert_review_boundary($reviewid, $attemptid, $redo['recordid'], $assignmentid, $chatid, $first['recordid']);

        $repeat = $this->act($author, $nodeid, $this->done_command(1, $redo['recordid']), $assignmentid, $chatid);
        self::assertSame(['applied', $redo['recordid']], [$repeat['status'], $repeat['recordid']]);
        $newreview = $this->accept_review_attempt($repeat['recordid']);
        self::assertNotSame($reviewid, $newreview);
        $cm = $this->assignment_cm($author);
        $this->assert_saved_history($cm, $author, $repeat['recordid'], $chatid, 'assignment', $latest['recordid']);
        $this->assert_review_history($author, $attemptid, $reviewid, $repeat['recordid'], $newreview);
    }

    /** Выполняет повторяемый приём уже принятого источника. */
    private function accept_review_attempt(int $attemptid): int {
        $accepted = intake::accept_attempt($attemptid);
        self::assertContains($accepted['status'], ['accepted', 'replayed']);
        self::assertIsInt($accepted['reviewid']);
        return $accepted['reviewid'];
    }

    /** Преподаватель получает только точную принятую попытку и её сохранённый срез. */
    private function assert_review_boundary(
        int $reviewid,
        int $attemptid,
        int $draftid,
        int $assignmentid,
        int $chatid,
        int $through,
    ): void {
        $this->setUser($this->teacherid);
        $teacher = $this->teacherid;
        $cm = $this->assignment_cm($teacher);
        $grant = review_access::for_source($cm, $teacher, $reviewid, 'teacher', $attemptid);
        self::assertNotNull($grant);
        self::assertSame($attemptid, $grant['attemptid']);
        self::assertSame($assignmentid, $grant['assignmentid']);
        self::assertSame(1, $grant['passno']);
        self::assertTrue($grant['speaking']);
        self::assertSame($chatid, $grant['chatid']);
        self::assertSame($through, $grant['throughmessageid']);
        self::assertNull(review_access::for_source($cm, $teacher, $reviewid, 'teacher', $draftid));
        self::assertNull(review_access::for_source($cm, $teacher, $reviewid, 'peer', $attemptid));
        self::assertNull(work::speaking_history_scope($cm, $teacher, $attemptid));
        $detail = result::for_review($cm, $teacher, $reviewid, 'teacher');
        self::assertSame([$attemptid], array_column($detail['members'], 'attemptid'));
        self::assertSame('accepted', confirmation::confirm(
            $cm, $teacher, $reviewid, 'teacher', 'Feedback for the first reply.', $detail['operationkey'],
        )['status']);
    }

    /** После новой сдачи личная история удерживает отзыв только у первой записи. */
    private function assert_review_history(int $author, int $attemptid, int $reviewid, int $latest, int $newreview): void {
        $old = result::for_attempt($this->assignment_cm($author), $author, $attemptid, $reviewid);
        self::assertSame('superseded', $old['state']);
        self::assertSame(['Feedback for the first reply.'], array_column($old['stages']['teacher']['confirmations'], 'comment'));
        $current = result::for_attempt($this->assignment_cm($author), $author, $latest);
        self::assertSame($newreview, $current['workid']);
        self::assertSame('pending', $current['stages']['teacher']['state']);
        self::assertSame([], $current['stages']['teacher']['confirmations']);
        $this->setUser($this->teacherid);
        $cm = $this->assignment_cm($this->teacherid);
        self::assertNull(review_access::for_source($cm, $this->teacherid, $reviewid, 'teacher', $attemptid));
        self::assertNull(review_access::for_source($cm, $this->teacherid, $newreview, 'teacher', $attemptid));
        self::assertNotNull(review_access::for_source($cm, $this->teacherid, $newreview, 'teacher', $latest));
    }

    /** Оба входа читают тот же чат только до сохранённой границы и без учебных действий. */
    private function assert_saved_history(cm_info $cm, int $userid, int $attemptid, int $chatid, string $tier, int $through): void {
        $scope = work::speaking_history_scope($cm, $userid, $attemptid);
        $work = work::read_history_attempt($cm, $userid, $attemptid);
        self::assertNotNull($work);
        self::assertSame($attemptid, $work['attemptid']);
        foreach ([$scope, $work['speaking']] as $history) {
            self::assertNotNull($history);
            self::assertSame($userid, $history['userid']);
            self::assertSame($chatid, (int) $history['chat']->id);
            self::assertSame($tier, $history['readtier']);
            self::assertSame($through, $history['through']);
            self::assertFalse($history['canwrite']);
            self::assertFalse($history['cansubmit']);
            $page = conversation::history($history);
            self::assertSame($through, $page['newest']);
            self::assertSame([], conversation::history($history, after: $through)['messages']);
        }
    }

    /** Чужой, черновой или несогласованный результат не получает обычный обходной просмотр. */
    private function assert_unavailable(cm_info $cm, int $userid, int $attemptid, string $message = ''): void {
        self::assertNull(work::speaking_history_scope($cm, $userid, $attemptid), $message);
        self::assertNull(work::read_history_attempt($cm, $userid, $attemptid), $message);
    }
}
