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
use mod_smoothlingua\integration\review_provider;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\player\work;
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

    /** Сохраняет обычного поставщика проверок при чтении истории без вызова для речевой работы. */
    public function test_manual_review_provider_receives_only_the_ordinary_history_request(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity(NOGROUPS);
        [$author] = $this->assignment_users(1);
        $nodes = $this->publish_assignment_revision([['speech', 'task', null, true], ['ordinary', 'task', null]]);
        $sent = $this->send($author, $nodes['speech'], 'A text answer for speaking.');
        $chatid = (int) $sent['scope']['chat']->id;
        $done = $this->act($author, $nodes['speech'], $this->done_command(), chatid: $chatid);
        self::assertSame('applied', $done['status']);
        $savedanswer = $this->store_ordinary_attempt($author, $nodes['ordinary']);
        $DB->insert_record('smoothlingua_coursecfg', [
            'courseid' => $this->courseid, 'peerreviewenabled' => 1, 'teacherreviewenabled' => 1,
        ]);

        $this->bind_review_provider();
        try {
            $cm = $this->assignment_cm($author);
            $speech = work::read_history_attempt($cm, $author, $done['recordid']);
            self::assertNotNull($speech);
            self::assertSame([], $speech['reviews'] ?? []);
            self::assertSame([], history_scope_review_provider::$requests);
            self::assertSame($sent['recordid'], $speech['speaking']['through']);
            $this->assert_ordinary_history($cm, $author, $savedanswer);
        } finally {
            history_scope_review_provider::$requests = [];
        }
    }

    /** Подключает наблюдаемый внешний контракт без подмены владельца речевой работы. */
    private function bind_review_provider(): void {
        $class = 'mod_page\\smoothlingua\\review_provider';
        if (!class_exists($class, false)) {
            class_alias(history_scope_review_provider::class, $class);
        }
        history_scope_review_provider::$requests = [];
        set_config('reviewprovider', 'mod_page', 'mod_smoothlingua');
    }

    /** Создаёт принятый обычный ответ, чтобы проверить прежний формат результата. */
    private function store_ordinary_attempt(int $author, int $nodeid): int {
        global $DB;
        $attemptid = (int) $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $author, 'attemptno' => 1, 'iscomplete' => 1,
            'timesubmitted' => 200, 'timecreated' => 100, 'timemodified' => 200,
        ]);
        $responseid = (int) $DB->insert_record('smoothlingua_response', [
            'attemptid' => $attemptid, 'nodeid' => $nodeid, 'inputkind' => 'question',
            'timecreated' => 100, 'timemodified' => 200,
        ]);
        $DB->insert_record('smoothlingua_responsevalue', [
            'responseid' => $responseid, 'sortindex' => 0, 'inputindex' => 1,
            'textvalue' => text_storage::encode('An ordinary saved answer.'),
        ]);
        return $attemptid;
    }

    /** Обычный ответ и его проверки остаются в истории по прежнему контракту. */
    private function assert_ordinary_history(cm_info $cm, int $author, int $attemptid): void {
        self::assertNull(work::speaking_history_scope($cm, $author, $attemptid));
        $ordinary = work::read_history_attempt($cm, $author, $attemptid);
        self::assertNotNull($ordinary);
        self::assertNull($ordinary['speaking'] ?? null);
        self::assertSame('An ordinary saved answer.', $ordinary['answers'][0]['values'][0]['textvalue']);
        self::assertSame('reviewed', $ordinary['reviews']['peer']['state']);
        self::assertSame('reviewed', $ordinary['reviews']['teacher']['state']);
        self::assertCount(1, history_scope_review_provider::$requests);
        self::assertSame([$attemptid, $attemptid], array_column(history_scope_review_provider::$requests[0], 'attemptid'));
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

/**
 * Наблюдает обращения к действующему порту ручных проверок.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class history_scope_review_provider implements review_provider {
    /** @var list<list<array>> Пакеты действительно запрошенных проверок. */
    public static array $requests = [];

    /** Записывает вход и возвращает подходящий результат для каждого запрошенного ключа. */
    public function outcomes(array $context, array $works): array {
        self::$requests[] = $works;
        return array_map(static fn(array $work): array => $context + $work + ['state' => 'reviewed', 'url' => null], $works);
    }
}
