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

use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/speaking_fixture.php');

/**
 * Проверяет собственное доказательство, устойчивый повтор и границы принятой работы.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(submission::class)]
final class submission_test extends \advanced_testcase {
    use speaking_fixture;

    /** Чужой текст не доказывает сдачу, а повторная работа требует новую собственную реплику. */
    public function test_done_redo_and_stale_first_form_use_the_exact_chat_and_proof(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        [$student, $partner] = $this->assignment_users(2);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $assignmentid = $this->make_assignment($nodeid, [$student, $partner]);
        $partnerfirst = $this->send($partner, $nodeid, 'Only my partner has spoken.', $assignmentid, 1);
        $chat = $partnerfirst['scope']['chat'];
        $chatid = (int) $chat->id;
        $firstform = $this->done_command(1);
        self::assertSame(0, submission::state($chat, $student, 1)['proof']);
        $this->assert_rejected(fn(): array => $this->act($student, $nodeid, $firstform, $assignmentid, $chatid));

        $own = $this->send($student, $nodeid, 'I have spoken.', $assignmentid, 1);
        $first = $this->act($student, $nodeid, $firstform, $assignmentid, $chatid);
        self::assertSame('applied', $first['status']);
        $accepted = $first['recordid'];
        $this->assert_work($accepted, $chatid, null, $own['recordid'], $own['recordid']);
        $this->assert_joined_pass($accepted, $assignmentid, $student, 1, $nodeid);
        $this->assert_rejected(fn(): array => $this->act($student, $nodeid, $this->send_command('Closed input.', 1), $assignmentid, $chatid));
        $this->check_repeat($student, $partner, $nodeid, $assignmentid, $chatid, $firstform, $accepted, $own['recordid']);
    }

    /** Проверяет открытие единственного черновика и отказ повторного использования старой формы. */
    private function check_repeat(
        int $student,
        int $partner,
        int $nodeid,
        int $assignmentid,
        int $chatid,
        array $firstform,
        int $accepted,
        int $boundary,
    ): void {
        $redo = $this->redo_command($accepted, 1);
        $opened = $this->act($student, $nodeid, $redo, $assignmentid, $chatid);
        self::assertSame('applied', $opened['status']);
        $draft = $opened['recordid'];
        self::assertNotSame($accepted, $draft);
        $this->assert_work($draft, $chatid, $boundary, null, null);
        $this->assert_replay($accepted, $this->act($student, $nodeid, $firstform, $assignmentid, $chatid));
        $this->assert_replay($draft, $this->act($student, $nodeid, $redo, $assignmentid, $chatid));
        $stale = $this->act($student, $nodeid, $this->done_command(1), $assignmentid, $chatid);
        self::assertSame(['stale', 'attempt', null], [$stale['status'], $stale['reason'], $stale['recordid']]);

        $latepartner = $this->send($partner, $nodeid, 'Partner after the boundary.', $assignmentid, 1);
        $form = $this->done_command(1, $draft);
        $state = submission::state($latepartner['scope']['chat'], $student, 1);
        self::assertSame(0, $state['proof']);
        self::assertNotNull($state['accepted']);
        $this->assert_rejected(fn(): array => $this->act($student, $nodeid, $form, $assignmentid, $chatid));

        $latest = $this->send($student, $nodeid, 'A new personal proof.', $assignmentid, 1);
        $this->accept_repeat($student, $nodeid, $assignmentid, $chatid, $form, $redo, $draft, $boundary, $latest['recordid']);
    }

    /** После принятия черновика сетевые повторы не создают работу повторно. */
    private function accept_repeat(
        int $student,
        int $nodeid,
        int $assignmentid,
        int $chatid,
        array $form,
        array $redo,
        int $draft,
        int $boundary,
        int $proof,
    ): void {
        global $DB;
        $accepted = $this->act($student, $nodeid, $form, $assignmentid, $chatid);
        self::assertSame(['applied', $draft], [$accepted['status'], $accepted['recordid']]);
        $this->assert_work($draft, $chatid, $boundary, $proof, $proof);
        $this->assert_joined_pass($draft, $assignmentid, $student, 1, $nodeid);
        $this->assert_replay($draft, $this->act($student, $nodeid, $form, $assignmentid, $chatid));
        $this->assert_replay($draft, $this->act($student, $nodeid, $redo, $assignmentid, $chatid));
        self::assertSame(2, $DB->count_records('smoothlingua_attempt', ['nodeid' => $nodeid, 'userid' => $student]));
    }

    /** Сверяет стабильный ID и формат результата без новой записи. */
    private function assert_replay(int $id, array $result): void {
        self::assertSame(['replayed', null, $id, []], [$result['status'], $result['reason'], $result['recordid'], $result['delivery']]);
    }

    /** Проверяет сохранённые границы и доказательство принятой работы или черновика. */
    private function assert_work(int $attemptid, int $chatid, ?int $after, ?int $proof, ?int $through): void {
        global $DB;
        $work = $DB->get_record('smoothlingua_spwork', ['attemptid' => $attemptid], '*', MUST_EXIST);
        self::assertSame($chatid, (int) $work->chatid);
        $boundary = static fn(int|string|null $value): ?int => $value === null ? null : (int) $value;
        self::assertSame($after, $boundary($work->aftermessageid));
        self::assertSame($proof, $boundary($work->proofmessageid));
        self::assertSame($through, $boundary($work->throughmessageid));
    }

    /** Попытка связана с точной нодой, автором, назначением и проходом. */
    private function assert_joined_pass(int $id, int $assignmentid, int $author, int $passno, int $nodeid): void {
        global $DB;
        $attempt = $DB->get_record('smoothlingua_attempt', ['id' => $id], '*', MUST_EXIST);
        self::assertNotNull($attempt->timesubmitted);
        self::assertSame([$nodeid, $author], [(int) $attempt->nodeid, (int) $attempt->userid]);
        $groupwork = $DB->get_record('smoothlingua_grpwork', ['attemptid' => $id], '*', MUST_EXIST);
        self::assertSame([$assignmentid, $passno], [(int) $groupwork->assignmentid, (int) $groupwork->passno]);
    }
}
