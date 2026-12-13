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

use core\task\manager;
use mod_smoothlingua\event\speaking_action;
use mod_smoothlingua\event\speaking_chat_created;
use mod_smoothlingua\task\speaking_notification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

require_once(__DIR__ . '/speaking_fixture.php');

/**
 * Проверяет атомарность принятия текста, повтор и курсоры истории.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(conversation::class)]
final class conversation_test extends \advanced_testcase {
    use speaking_fixture;

    /** Две вкладки открывают пустой чат, а первые запросы сходятся к одному сохранённому ключу. */
    public function test_first_posts_and_network_replay_keep_one_chat_and_one_event_per_message(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        [$a, $b] = $this->assignment_users(2);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $assignmentid = $this->make_assignment($nodeid, [$a, $b]);
        self::assertNull($this->scope($a, $nodeid, $assignmentid)['chat']);
        $empty = $this->scope($b, $nodeid, $assignmentid);
        self::assertSame([], conversation::history($empty, after: 0)['messages']);
        self::assertFalse($DB->record_exists('smoothlingua_spchat', ['nodeid' => $nodeid]));

        $events = $this->redirectEvents();
        $command = $this->send_command("<strong>Привет</strong>\r\nNext line", 1);
        $first = $this->act($a, $nodeid, $command, $assignmentid);
        self::assertSame('applied', $first['status']);
        $second = $this->send($b, $nodeid, 'A different first request.', $assignmentid, 1);
        $chatid = (int) $first['scope']['chat']->id;
        self::assertSame($chatid, (int) $second['scope']['chat']->id);
        self::assertSame($chatid, (int) $second['chaturl']->get_param('chatid'));
        $this->assert_saved_first_messages($nodeid, $chatid, $a, $first['recordid'], $second['recordid']);
        $this->assert_text_replay($a, $nodeid, $assignmentid, $command, $first);

        $names = array_map(static fn(\core\event\base $event): string => $event::class, $events->get_events());
        $events->close();
        self::assertCount(1, array_keys($names, speaking_chat_created::class, true));
        self::assertCount(3, array_keys($names, speaking_action::class, true));
        self::assertCount(2, manager::get_adhoc_tasks(speaking_notification::class));
    }

    /** Проверяет сохранённый текст, начальную строку и один чат для двух первых запросов. */
    private function assert_saved_first_messages(int $nodeid, int $chatid, int $author, int $first, int $second): void {
        global $DB;
        self::assertSame(1, $DB->count_records('smoothlingua_spchat', ['nodeid' => $nodeid]));
        $rows = $DB->get_records('smoothlingua_spmsg', ['chatid' => $chatid], 'id ASC');
        self::assertSame(['system', 'text', 'text'], array_column($rows, 'kind'));
        self::assertSame([$first, $second], array_slice(array_map('intval', array_keys($rows)), 1));
        self::assertSame($author, (int) $rows[$first]->userid);
        self::assertSame("<strong>Привет</strong>\nNext line", $rows[$first]->body);
        self::assertSame(fullname(\core_user::get_user($author, '*', MUST_EXIST)), $rows[$first]->authornick);
        $receipts = $DB->get_fieldset_select('smoothlingua_spnotify', 'messageid', '1=1');
        self::assertEqualsCanonicalizing([$first, $second], array_map('intval', $receipts));
    }

    /** Нормализованный повтор возвращает прежнюю строку, конфликт ключа ничего не добавляет. */
    private function assert_text_replay(int $author, int $nodeid, int $assignmentid, array $command, array $first): void {
        global $DB;
        $chatid = (int) $first['scope']['chat']->id;
        $same = array_replace($command, ['text' => str_replace("\r\n", "\n", $command['text'])]);
        $result = $this->act($author, $nodeid, $same, $assignmentid, $chatid);
        self::assertSame('replayed', $result['status']);
        self::assertNull($result['reason']);
        self::assertSame($first['recordid'], $result['recordid']);
        self::assertSame([['status' => 'pending', 'count' => 1]], $first['delivery']);
        self::assertSame($first['delivery'], $result['delivery']);

        $different = array_replace($command, ['text' => 'A conflicting body.']);
        $this->assert_rejected(fn(): array => $this->act($author, $nodeid, $different, $assignmentid, $chatid));
        self::assertSame(3, $DB->count_records('smoothlingua_spmsg', ['chatid' => $chatid]));
        self::assertSame(2, $DB->count_records('smoothlingua_spnotify'));
    }

    /** Сбой штатной постановки задачи откатывает чат, системную строку, текст и квитанцию. */
    public function test_queue_write_failure_rolls_back_first_joint_send(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        [$a, $b] = $this->assignment_users(2);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $assignmentid = $this->make_assignment($nodeid, [$a, $b]);
        $command = $this->send_command('Retry after a storage failure.', 1);

        $manager = $DB->get_manager();
        $manager->rename_table(new \xmldb_table('task_adhoc'), 'smoothlingua_qa_adhoc');
        try {
            $this->assert_rejected(fn(): array => $this->act($a, $nodeid, $command, $assignmentid));
        } finally {
            $manager->rename_table(new \xmldb_table('smoothlingua_qa_adhoc'), 'task_adhoc');
        }

        self::assertSame(0, $DB->count_records('smoothlingua_spchat'));
        self::assertSame(0, $DB->count_records('smoothlingua_spmsg'));
        self::assertSame(0, $DB->count_records('smoothlingua_spnotify'));
        $retried = $this->act($a, $nodeid, $command, $assignmentid);
        self::assertSame('applied', $retried['status']);
        self::assertCount(1, manager::get_adhoc_tasks(speaking_notification::class));
    }

    /** Отсекает недопустимый plain text до создания личного чата. */
    #[TestWith([" \r\n\t "])]
    #[TestWith(["Plain\0text"])]
    #[TestWith(["\xff"])]
    #[TestWith([null])]
    public function test_rejects_invalid_text_without_opening_chat(?string $body): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity(NOGROUPS);
        [$student] = $this->assignment_users(1);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $command = $this->send_command($body ?? str_repeat('я', 10001));
        $this->assert_rejected(fn(): array => $this->act($student, $nodeid, $command));
        self::assertFalse($DB->record_exists('smoothlingua_spchat', ['nodeid' => $nodeid]));
    }

    /** Хвост и обе стороны исключающего курсора дают весь текст без повторов. */
    public function test_history_walks_both_directions_from_a_previously_empty_chat(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity(NOGROUPS);
        [$student] = $this->assignment_users(1);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        self::assertSame([], conversation::history($this->scope($student, $nodeid), after: 0)['messages']);

        $ids = [];
        for ($index = 0; $index < 53; $index++) {
            $text = $index === 0 ? str_repeat('я', 10000) : "Text {$index}";
            $ids[] = $this->send($student, $nodeid, $text)['recordid'];
        }
        $scope = $this->scope($student, $nodeid);
        $this->assert_history_page(array_slice($ids, 3), true, conversation::history($scope));
        $this->assert_history_page(array_slice($ids, 0, 3), false, conversation::history($scope, before: $ids[3]));
        $this->assert_history_page(array_slice($ids, 0, 50), true, conversation::history($scope, after: 0));
        $this->assert_history_page(array_slice($ids, 50), false, conversation::history($scope, after: $ids[49]));
        $page = conversation::history($scope, after: $ids[52]);
        self::assertSame(['messages' => [], 'hasmore' => false, 'oldest' => null, 'newest' => null], $page);
    }

    /** Сверяет порядок сообщений, курсоры и флаг следующей порции. */
    private function assert_history_page(array $expected, bool $hasmore, array $page): void {
        self::assertSame($expected, $this->message_ids($page));
        self::assertSame($hasmore, $page['hasmore']);
        self::assertSame($expected[0], $page['oldest']);
        self::assertSame(end($expected), $page['newest']);
    }
}
