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

    /** Пакет возвращает ограниченный объём фактов и сохраняет отдельную идентичность каждой личной работы. */
    public function test_read_accepted_batches_personal_keys(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        [$student] = $this->assignment_users(1);
        $tree = [];
        for ($index = 1; $index <= 12; $index++) {
            $tree[] = ['speech-' . $index, 'task', null, true];
        }
        $keys = [];
        $expected = [];
        foreach ($this->publish_assignment_revision($tree) as $nodeid) {
            $timestamp = 100 + count($keys);
            $attemptid = $this->accept_personal_text($student, $nodeid, $timestamp);
            $keys[] = $this->speaking_key($student, $nodeid);
            $expected[$nodeid] = [$attemptid, $timestamp, $timestamp];
        }

        submission::read_accepted([$keys[0]]);
        $before = $DB->perf_get_reads();
        $single = submission::read_accepted([$keys[0]]);
        $singlecost = $DB->perf_get_reads() - $before;
        $before = $DB->perf_get_reads();
        $many = submission::read_accepted([...$keys, $keys[0]]);
        $batchcost = $DB->perf_get_reads() - $before;

        self::assertCount(1, $single);
        self::assertCount(count($expected), $many);
        self::assertLessThanOrEqual($singlecost + 1, $batchcost);
        foreach ($many as $fact) {
            self::assertTrue($fact['submitted']);
            self::assertSame($expected[$fact['nodeid']], [$fact['attemptid'], $fact['firstsubmitted'], $fact['lastsubmitted']]);
        }
    }

    /** Две публикации с одинаковым исходным идентификатором сохраняют независимые календарные факты. */
    public function test_read_accepted_separates_course_module_and_author(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        [$author, $other] = $this->assignment_users(2);
        $node = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $authorized = $this->speaking_key($author, $node);
        $attempt = $this->accept_personal_text($author, $node, 100);
        $this->accept_personal_text($other, $node, 10);

        $this->create_assignment_activity();
        $this->getDataGenerator()->enrol_user($author, $this->courseid, 'student');
        $secondnode = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $second = $this->speaking_key($author, $secondnode);
        $otherattempt = $this->accept_personal_text($author, $secondnode, 900);
        $facts = array_column(submission::read_accepted([$authorized, $second]), null, 'cmid');
        self::assertCount(2, $facts);
        $this->assert_range($facts[$authorized['cmid']], $attempt, 100, 100);
        $this->assert_range($facts[$second['cmid']], $otherattempt, 900, 900);

        $crossed = array_replace($authorized, ['nodeid' => $secondnode, 'targetnodeid' => $secondnode]);
        self::assertNotContains(true, array_column(submission::read_accepted([$crossed]), 'submitted'));
    }

    /** Привязывает известный момент к личной сдаче, принятой отдельными командами send и done. */
    private function accept_personal_text(int $student, int $nodeid, int $timestamp): int {
        global $DB;
        $sent = $this->send($student, $nodeid, 'Personal proof.');
        $done = $this->act($student, $nodeid, $this->done_command(), null, (int) $sent['scope']['chat']->id);
        self::assertSame('applied', $done['status']);
        $attemptid = $done['recordid'];
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', $timestamp, ['id' => $attemptid]);
        return $attemptid;
    }

    /** В MIN/MAX входят только действительные голосовые и текстовые доказательства точного прохода. */
    public function test_read_accepted_excludes_invalid_evidence_before_aggregating_joint_history(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        [$student, $partner] = $this->assignment_users(2);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $assignment = $this->make_assignment($nodeid, [$student, $partner]);
        $other = $this->send($partner, $nodeid, 'Partner proof.', $assignment, 1);
        $sent = $this->send($student, $nodeid, 'First proof.', $assignment, 1);
        $chatid = (int) $sent['scope']['chat']->id;
        $first = $this->act($student, $nodeid, $this->done_command(1), $assignment, $chatid);
        self::assertSame('applied', $first['status']);
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 100, ['id' => $first['recordid']]);
        $this->record_voice_proof($sent['recordid']);

        $later = $this->accept_joint_repeat($student, $nodeid, $assignment, $chatid, $first['recordid']);
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 120, ['id' => $later]);
        $tie = $this->accept_joint_repeat($student, $nodeid, $assignment, $chatid, $later);
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 120, ['id' => $tie]);
        self::assertGreaterThan($later, $tie);

        $this->insert_invalid_joint_proofs($first['recordid'], $other['recordid'], $sent['recordid']);
        $key = $this->speaking_key($student, $nodeid, $assignment);
        $this->assert_accepted_range($key, $tie, 100, 120);

        $DB->delete_records('smoothlingua_spvoice', ['messageid' => $sent['recordid']]);
        $this->assert_accepted_range($key, $tie, 120, 120);
    }

    /** Связывает фиксированную строку голосового доказательства с личным сообщением. */
    private function record_voice_proof(int $messageid): void {
        global $DB;
        $payload = 'Recorded voice evidence';
        $DB->set_field('smoothlingua_spmsg', 'kind', 'voice', ['id' => $messageid]);
        $DB->insert_record('smoothlingua_spvoice', [
            'messageid' => $messageid, 'payload' => $payload, 'mimetype' => 'audio/ogg', 'codec' => 'opus',
            'sizebytes' => strlen($payload), 'contenthash' => hash('sha256', $payload),
        ]);
    }

    /** Закрывает очередной черновик новой собственной репликой через команды разговора. */
    private function accept_joint_repeat(int $student, int $nodeid, int $assignment, int $chatid, int $prior): int {
        $redo = $this->act($student, $nodeid, $this->redo_command($prior, 1), $assignment, $chatid);
        self::assertSame('applied', $redo['status']);
        $this->send($student, $nodeid, 'New proof.', $assignment, 1);
        $done = $this->act($student, $nodeid, $this->done_command(1, $redo['recordid']), $assignment, $chatid);
        self::assertSame('applied', $done['status']);
        return $done['recordid'];
    }

    /** Подмешивает ранние и поздние строки с чужим доказательством или нарушенной границей. */
    private function insert_invalid_joint_proofs(int $seed, int $foreign, int $own): void {
        global $DB;
        $attempt = (array) $DB->get_record('smoothlingua_attempt', ['id' => $seed], '*', MUST_EXIST);
        $work = (array) $DB->get_record('smoothlingua_spwork', ['attemptid' => $seed], '*', MUST_EXIST);
        $group = (array) $DB->get_record('smoothlingua_grpwork', ['attemptid' => $seed], '*', MUST_EXIST);
        unset($attempt['id'], $work['id'], $group['id']);
        foreach ([
            [10, ['proofmessageid' => $foreign]],
            [900, ['throughmessageid' => $foreign]],
            [910, ['aftermessageid' => $own]],
        ] as $index => [$timestamp, $change]) {
            $id = $DB->insert_record('smoothlingua_attempt', array_replace($attempt, [
                'attemptno' => 100 + $index, 'timesubmitted' => $timestamp,
            ]));
            $DB->insert_record('smoothlingua_grpwork', array_replace($group, ['attemptid' => $id]));
            $DB->insert_record('smoothlingua_spwork', array_replace($work, ['attemptid' => $id] + $change));
        }
    }

    /** Проверяет диапазон принятых сдач и последнюю попытку в однозначном ключе. */
    private function assert_accepted_range(array $key, int $attemptid, int $first, int $last): void {
        $facts = array_values(submission::read_accepted([$key]));
        self::assertCount(1, $facts);
        $this->assert_range($facts[0], $attemptid, $first, $last);
    }

    /** Сверяет даты и идентификатор одной строки пакета. */
    private function assert_range(array $fact, int $attemptid, int $first, int $last): void {
        self::assertSame([true, $attemptid, $first, $last], [
            $fact['submitted'], $fact['attemptid'], $fact['firstsubmitted'], $fact['lastsubmitted'],
        ]);
    }

    /** Формирует ожидаемый ключ самостоятельной речевой ноды без маршрута варианта. */
    private function speaking_key(int $student, int $nodeid, ?int $assignment = null): array {
        return [
            'courseid' => $this->courseid, 'cmid' => $this->cmid, 'lessonid' => $this->lessonid, 'userid' => $student,
            'nodeid' => $nodeid, 'targetnodeid' => $nodeid, 'branchnodeid' => null, 'ownerpath' => [],
            'assignmentid' => $assignment, 'passno' => $assignment === null ? null : 1,
        ];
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
