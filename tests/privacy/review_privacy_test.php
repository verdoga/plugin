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

namespace mod_smoothlingua\privacy;

use context_course;
use context_module;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use mod_smoothlingua\local\assignment\peer_rules;
use mod_smoothlingua\local\review\confirmation;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\intake;
use mod_smoothlingua\local\review\result;
use mod_smoothlingua\local\speaking\speaking_fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use ZipArchive;

require_once(__DIR__ . '/../local/speaking/speaking_fixture.php');

/**
 * Проверяет обнаружение, экспорт и стирание ручной проверки через Privacy API.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
final class review_privacy_test extends provider_testcase {
    use speaking_fixture;

    /** @var string Компонент в списке одобренных контекстов. */
    private const string COMPONENT = 'mod_smoothlingua';
    /** @var string Текст автора, отсутствующий в экспорте проверяющего. */
    private const string SUBMISSION = 'My distinct submitted transcript.';
    /** @var string Личный отзыв студента. */
    private const string PEER_COMMENT = 'Peer confirms the argument.';
    /** @var string Независимый отзыв преподавателя. */
    private const string TEACHER_COMMENT = 'Teacher confirms the result.';

    /** Стирание отзыва без попытки очищает только зависимую стадию и открывает новую позицию. */
    public function test_reviewer_export_and_erasure_preserve_independent_confirmation(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity(NOGROUPS);
        [$author, $peer] = $this->assignment_users(2);
        $context = context_module::instance($this->cmid);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $this->enable_reviews();
        $this->add_course_pair($author, $peer);
        [$attemptid, $reviewid] = $this->accepted_work($author, $nodeid);
        $contextids = provider::get_contexts_for_userid($peer)->get_contextids();
        self::assertSame([$context->id], array_map('intval', $contextids));
        $users = new userlist($context, self::COMPONENT);
        provider::get_users_in_context($users);
        self::assertEqualsCanonicalizing([$author, $peer], $users->get_userids());

        $peerkey = $this->confirm_review($peer, $reviewid, 'peer', self::PEER_COMMENT);
        $teacherkey = $this->confirm_review($this->teacherid, $reviewid, 'teacher', self::TEACHER_COMMENT);
        self::assertSame([1, 1], $this->attempt_flags($attemptid));
        $this->assert_pending_notice_states($reviewid, $author, $attemptid, ['peer' => 'pending', 'teacher' => 'pending']);
        $this->setAdminUser();
        $peeruser = \core_user::get_user($peer, '*', MUST_EXIST);
        $approved = new approved_contextlist($peeruser, self::COMPONENT, [$context->id]);
        $this->assert_exports($approved, \core_user::get_user($author, '*', MUST_EXIST), $context, $peerkey, $teacherkey);

        provider::delete_data_for_user($approved);
        self::assertSame([0, 1], $this->attempt_flags($attemptid));
        $this->assert_pending_notice_states($reviewid, $author, $attemptid, ['peer' => 'skipped', 'teacher' => 'pending']);
        $fresh = $this->decision($reviewid, 'peer');
        self::assertSame('pending', $fresh->state);
        self::assertSame($peer, (int) $fresh->recipientid);
        self::assertSame([null, null, null, null], [$fresh->reviewerid, $fresh->comment, $fresh->timeconfirmed, $fresh->operationkey]);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $fresh->queuekey);
        self::assertNotSame($peerkey, $fresh->queuekey);
        $teacher = $this->decision($reviewid, 'teacher');
        self::assertSame(['reviewed', 1, self::TEACHER_COMMENT], [$teacher->state, (int) $teacher->counted, $teacher->comment]);
        self::assertSame($teacherkey, $teacher->operationkey);
        $this->setUser($peer);
        $replay = confirmation::confirm($this->assignment_cm($peer), $peer, $reviewid, 'peer', self::PEER_COMMENT, $peerkey);
        self::assertNotContains($replay['status'], ['accepted', 'replayed']);
        self::assertSame([0, 1], $this->attempt_flags($attemptid));

        $this->setAdminUser();
        provider::delete_data_for_users(new approved_userlist($context, self::COMPONENT, [$author]));
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['id' => $attemptid]));
        $this->assert_review_removed($reviewid);
        self::assertFalse($DB->record_exists('smoothlingua_reviewnotice', ['attemptid' => $attemptid]));
    }

    /**
     * Сверяет независимые статусы квитанций при стирании доказательства.
     *
     * @param int $work Версия.
     * @param int $author Владелец.
     * @param int $attempt Попытка.
     * @param array<string, string> $expected Статусы по стадии.
     */
    private function assert_pending_notice_states(int $work, int $author, int $attempt, array $expected): void {
        global $DB;
        $rows = $DB->get_records('smoothlingua_reviewnotice', ['workid' => $work], 'kind,id');
        self::assertCount(count($expected), $rows);
        self::assertSame($expected, array_column($rows, 'status', 'kind'));
        foreach ($rows as $row) {
            self::assertSame([$author, $attempt, null], [(int) $row->recipientid, (int) $row->attemptid, $row->notificationid]);
        }
    }

    /** Включает обе стадии штатным владельцем конфигурации. */
    private function enable_reviews(): void {
        self::assertTrue(course_settings::save($this->courseid, true, true, $this->teacherid, [
            'peerreviewenabled' => false,
            'teacherreviewenabled' => false,
        ]));
    }

    /** Добавляет действующую пару через тот же API, что использует курсовая форма. */
    private function add_course_pair(int $author, int $peer): void {
        $groupid = $this->assignment_group([$author, $peer]);
        $context = context_course::instance($this->courseid);
        $candidates = peer_rules::candidate_groups($context, 'course', $this->courseid, 0, 10)['rows'];
        $expected = array_column($candidates, 'expected', 'groupid')[$groupid];
        $result = peer_rules::change($context, 'course', $this->courseid, $groupid, 'add', $expected);
        self::assertSame('saved', $result['status']);
    }

    /** @return array{int,int} Принятый текстовый источник и его точная работа. */
    private function accepted_work(int $author, int $nodeid): array {
        $sent = $this->send($author, $nodeid, self::SUBMISSION);
        $done = $this->act($author, $nodeid, $this->done_command(), chatid: (int) $sent['scope']['chat']->id);
        self::assertSame('applied', $done['status']);
        self::assertIsInt($done['recordid']);
        $review = intake::accept_attempt($done['recordid']);
        self::assertContains($review['status'], ['accepted', 'replayed']);
        self::assertIsInt($review['reviewid']);
        return [$done['recordid'], $review['reviewid']];
    }

    /** Подтверждает именно выданную пользователю позицию и возвращает её прежний ключ. */
    private function confirm_review(int $userid, int $reviewid, string $kind, string $comment): string {
        $this->setUser($userid);
        $cm = $this->assignment_cm($userid);
        $detail = result::for_review($cm, $userid, $reviewid, $kind);
        self::assertNotNull($detail);
        $key = $detail['operationkey'];
        self::assertSame('accepted', confirmation::confirm($cm, $userid, $reviewid, $kind, $comment, $key)['status']);
        return $key;
    }

    /** Проверяет фактический ZIP-экспорт двух субъектов и недоступность секретов позиции. */
    private function assert_exports(
        approved_contextlist $peer,
        stdClass $author,
        context_module $context,
        string $peerkey,
        string $teacherkey,
    ): void {
        $own = $this->export_contents($peer, $context);
        self::assertStringContainsString(self::PEER_COMMENT, $own);
        self::assertStringNotContainsString(self::TEACHER_COMMENT, $own);
        self::assertStringNotContainsString(self::SUBMISSION, $own);
        $received = $this->export_contents(new approved_contextlist($author, self::COMPONENT, [$context->id]), $context);
        self::assertStringContainsString(self::PEER_COMMENT, $received);
        self::assertStringContainsString(self::TEACHER_COMMENT, $received);
        $teacher = \core_user::get_user($this->teacherid, '*', MUST_EXIST);
        foreach ([$peer->get_user(), $teacher] as $reviewer) {
            $displayname = json_encode(fullname($reviewer), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            self::assertStringContainsString('"displayname": ' . $displayname, $received);
        }
        foreach ([$own, $received] as $contents) {
            self::assertStringNotContainsString($peerkey, $contents);
            self::assertStringNotContainsString($teacherkey, $contents);
        }
    }

    /** Возвращает данные реально сформированного штатным writer экспорта. */
    private function export_contents(approved_contextlist $approved, context_module $context): string {
        writer::reset();
        writer::setup_real_writer_instance();
        provider::export_user_data($approved);
        $file = writer::with_context($context)->finalise_content();
        $zip = new ZipArchive();
        self::assertTrue($zip->open($file));
        $contents = '';
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $contents .= $zip->getFromIndex($index);
        }
        $zip->close();
        return $contents;
    }

    /** @return array{int,int} Установленные доказательствами флаги попытки. */
    private function attempt_flags(int $attemptid): array {
        global $DB;
        $attempt = $DB->get_record('smoothlingua_attempt', ['id' => $attemptid], '*', MUST_EXIST);
        return [(int) $attempt->ispeerreviewed, (int) $attempt->isteacherreviewed];
    }

    /** Читает единственную позицию стадии в проверяемой работе. */
    private function decision(int $reviewid, string $kind): stdClass {
        global $DB;
        return $DB->get_record('smoothlingua_reviewdecision', ['workid' => $reviewid, 'kind' => $kind], '*', MUST_EXIST);
    }

    /** Проверяет очистку связанных записей после стирания автора. */
    private function assert_review_removed(int $reviewid): void {
        global $DB;
        self::assertFalse($DB->record_exists('smoothlingua_reviewwork', ['id' => $reviewid]));
        self::assertFalse($DB->record_exists('smoothlingua_reviewattempt', ['workid' => $reviewid]));
        self::assertFalse($DB->record_exists('smoothlingua_reviewdecision', ['workid' => $reviewid]));
    }
}
