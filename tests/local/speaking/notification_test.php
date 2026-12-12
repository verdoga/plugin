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
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\task\speaking_notification;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Проверяет постановку и выполнение доставки текста через Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(notification::class)]
#[CoversClass(presence::class)]
#[CoversClass(speaking_notification::class)]
final class notification_test extends \advanced_testcase {
    use assignment_fixture;

    /** @var string Текст, который хранится в чате и отсутствует в уведомлении. */
    private const string BODY = 'Личный текст <проверка> & новый ответ';

    /** Запускает настоящие транзакции, буферизующие события до сохранения. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
    }

    /** Активная пустая вкладка подавляет доставку даже после истечения отметки. */
    public function test_presence_is_decided_when_message_is_accepted(): void {
        global $DB;
        [$nodeid, $assignmentid, $senderid, $recipientid] = $this->paired_context();
        $clock = $this->mock_clock_with_frozen();
        self::assertFalse(presence::is_current($nodeid, $assignmentid, $recipientid));
        $this->setUser($recipientid);
        presence::mark($nodeid, $assignmentid, $recipientid);
        self::assertFalse($DB->record_exists('smoothlingua_spchat', ['nodeid' => $nodeid]));
        $clock->bump(89);
        self::assertTrue(presence::is_current($nodeid, $assignmentid, $recipientid));
        self::assertFalse(presence::is_current($nodeid, $assignmentid, $senderid));

        $first = $this->send($nodeid, $assignmentid, $senderid, 'a');
        self::assertSame('applied', $first['status']);
        self::assertSame([['status' => 'present', 'count' => 1]], $first['delivery']);
        self::assertSame([], manager::get_adhoc_tasks(speaking_notification::class));

        $clock->bump(2);
        self::assertFalse(presence::is_current($nodeid, $assignmentid, $recipientid));
        $replay = $this->send($nodeid, $assignmentid, $senderid, 'a');
        self::assertSame('replayed', $replay['status']);
        self::assertSame($first['recordid'], $replay['recordid']);
        self::assertSame($first['delivery'], $replay['delivery']);
        self::assertSame([], manager::get_adhoc_tasks(speaking_notification::class));

        $second = $this->send($nodeid, $assignmentid, $senderid, 'b');
        self::assertSame([['status' => 'pending', 'count' => 1]], $second['delivery']);
        self::assertCount(1, manager::get_adhoc_tasks(speaking_notification::class));
    }

    /** Повтор задачи и запроса отправителя сохраняет один объект уведомления и исходные события. */
    public function test_moodle_notification_and_send_replay_are_idempotent(): void {
        global $DB;
        [$nodeid, $assignmentid, $senderid, $recipientid] = $this->paired_context();
        $events = $this->redirectEvents();
        $messages = $this->redirectMessages();
        $first = $this->send($nodeid, $assignmentid, $senderid, 'a');
        self::assertSame('applied', $first['status']);
        self::assertSame([['status' => 'pending', 'count' => 1]], $first['delivery']);
        $id = (int) $first['recordid'];
        $task = $this->queued_task($id, $recipientid);

        $this->setUser($recipientid);
        presence::mark($nodeid, $assignmentid, $recipientid);
        $this->setAdminUser();
        $task->execute();
        $task->execute();
        self::assertCount(1, $messages->get_messages());
        $mail = $messages->get_messages()[0];
        self::assertSame('mod_smoothlingua', $mail->component);
        self::assertSame('speakingmessage', $mail->eventtype);
        self::assertEquals(1, $mail->notification);
        self::assertEquals($recipientid, $mail->useridto);
        self::assertEquals(\core_user::get_noreply_user()->id, $mail->useridfrom);
        self::assertStringContainsString((string) $mail->contexturl, $mail->fullmessage);
        $content = implode("\n", [$mail->subject, $mail->fullmessage, $mail->fullmessagehtml, $mail->smallmessage]);
        self::assertStringNotContainsString(self::BODY, $content);
        $url = new \moodle_url($mail->contexturl);
        self::assertStringEndsWith('/mod/smoothlingua/speaking.php', $url->get_path());
        self::assertEquals($this->cmid, $url->get_param('cmid'));
        self::assertEquals($nodeid, $url->get_param('nodeid'));
        self::assertEquals($assignmentid, $url->get_param('assignmentid'));
        $receipt = $DB->get_record('smoothlingua_spnotify', ['messageid' => $id], '*', MUST_EXIST);
        self::assertEquals($mail->id, $receipt->notificationid);
        self::assertSame(1, $DB->count_records('notifications', ['component' => 'mod_smoothlingua']));

        $replay = $this->send($nodeid, $assignmentid, $senderid, 'a');
        self::assertSame('replayed', $replay['status']);
        self::assertSame($id, $replay['recordid']);
        self::assertSame([['status' => 'sent', 'count' => 1]], $replay['delivery']);
        self::assertSame(1, $DB->count_records('smoothlingua_spnotify', ['messageid' => $id]));
        self::assertCount(1, manager::get_adhoc_tasks(speaking_notification::class));
        $this->assert_single_logged_send($events->get_events(), $id, $senderid);
    }

    /** Приостановленное зачисление закрывает доставку и повтор не меняет решение. */
    public function test_task_skips_recipient_who_lost_access(): void {
        global $DB;
        [$nodeid, $assignmentid, $senderid, $recipientid] = $this->paired_context();
        $first = $this->send($nodeid, $assignmentid, $senderid, 'a');
        $id = (int) $first['recordid'];
        $task = $this->queued_task($id, $recipientid);
        $instance = $DB->get_record('enrol', ['courseid' => $this->courseid, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($instance, $recipientid, ENROL_USER_SUSPENDED);
        $messages = $this->redirectMessages();
        $this->setAdminUser();
        $task->execute();
        $task->execute();
        self::assertSame(0, $messages->count());
        self::assertSame([['status' => 'skipped', 'count' => 1]], notification::outcome($id));
        self::assertNull($DB->get_field('smoothlingua_spnotify', 'notificationid', ['messageid' => $id], MUST_EXIST));
        $DB->delete_records('smoothlingua_spnotify', ['messageid' => $id]);
        $task->execute();
        self::assertSame(0, $messages->count());
        self::assertSame([], notification::outcome($id));
    }

    /** В режиме Moodle «Нет групп» личная отправка не создаёт получателей и заданий доставки. */
    public function test_individual_send_has_no_delivery(): void {
        global $DB;
        $this->create_assignment_activity(NOGROUPS);
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        [$senderid] = $this->assignment_users(1);
        $messages = $this->redirectMessages();

        $result = $this->send($nodeid, null, $senderid, 'a');
        self::assertSame('applied', $result['status']);
        self::assertSame([], $result['delivery']);
        self::assertFalse($DB->record_exists('smoothlingua_spnotify', []));
        self::assertSame([], manager::get_adhoc_tasks(speaking_notification::class));
        self::assertSame(0, $messages->count());
    }

    /** @return array{int,int,int,int} Нода, назначение, отправитель и получатель. */
    private function paired_context(): array {
        $this->create_assignment_activity(VISIBLEGROUPS);
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        [$senderid, $recipientid] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$senderid, $recipientid]);
        $result = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$groupid]));
        self::assertSame('saved', $result['status']);
        return [$nodeid, (int) $result['bindings'][0]['assignmentid'], $senderid, $recipientid];
    }

    /** Отправляет текст участника через публичную операцию домена. */
    private function send(int $nodeid, ?int $assignmentid, int $senderid, string $tokenpart): array {
        $this->setUser($senderid);
        return conversation::act($this->assignment_cm(), $nodeid, $senderid, $assignmentid, null, [
            'action' => 'send',
            'operation' => str_repeat($tokenpart, 32),
            'passno' => $assignmentid === null ? null : 1,
            'text' => self::BODY,
            'voice' => null,
        ]);
    }

    /** Получает штатно поставленную задачу по квитанции, без ручной постановки. */
    private function queued_task(int $messageid, int $recipientid): speaking_notification {
        global $DB;
        $receipt = $DB->get_record('smoothlingua_spnotify', [
            'messageid' => $messageid, 'recipientid' => $recipientid,
        ], '*', MUST_EXIST);
        self::assertSame('pending', $receipt->status);
        self::assertNull($receipt->notificationid);
        self::assertEquals($this->cmid, $receipt->cmid);
        $tasks = array_values(manager::get_adhoc_tasks(speaking_notification::class));
        self::assertCount(1, $tasks);
        self::assertSame(['receiptid' => (int) $receipt->id], (array) $tasks[0]->get_custom_data());
        return $tasks[0];
    }

    /**
     * Проверяет публичные события и отсутствие пользовательского содержимого в журнале.
     *
     * @param list<\core\event\base> $events События Moodle за период отправки и повтора.
     * @param int $messageid Сохранённое сообщение.
     * @param int $senderid Автор сообщения.
     */
    private function assert_single_logged_send(array $events, int $messageid, int $senderid): void {
        $created = array_values(array_filter($events, static fn($event): bool => $event instanceof speaking_chat_created));
        $sent = array_values(array_filter($events, static fn($event): bool => $event instanceof speaking_action
            && $event->other['result'] === 'sent'));
        self::assertCount(1, $created);
        self::assertCount(1, $sent);
        self::assertSame($created[0]->objectid, $sent[0]->objectid);
        self::assertEquals($senderid, $sent[0]->relateduserid);
        self::assertEquals($messageid, $sent[0]->other['messageid']);
        self::assertEqualsCanonicalizing(['result', 'nodeid', 'passno', 'messageid'], array_keys($sent[0]->other));
    }
}
