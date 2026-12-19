<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_smoothlingua\local\notification;

use advanced_testcase;
use core\context\system;
use core\hook\email\before_email_to_user;
use core\message\message;
use core_user;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Проверяет общую границу атомарной передачи уведомлений §§7 и 27.
 *
 * @package mod_smoothlingua
 * @category test
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(handoff::class)]
final class handoff_test extends advanced_testcase {
    /** @var array{component: string, eventtype: string} Независимый штатный провайдер Moodle. */
    private const array NOTIFICATION = ['component' => 'moodle', 'eventtype' => 'notices'];

    /** Использует настоящий commit и штатные процессоры Moodle. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /** Ошибка квитанции откатывает обе записи и буфер, а повтор передаёт один Core ID. */
    public function test_acknowledgement_and_moodle_notification_share_the_real_commit(): void {
        global $DB;

        $recipient = $this->recipient();
        $this->enable_mail((int) $recipient->id);
        $mail = $this->redirectEmails();
        $processorstates = [];
        $this->redirectHook(before_email_to_user::class, function (before_email_to_user $hook) use ($DB, &$processorstates): void {
            $processorstates[] = [$DB->is_transaction_started(), $this->saved_receipt(), $hook->email->user->id];
        });
        $failure = new RuntimeException('QA acknowledgement write failure');
        $acknowledged = [];
        try {
            handoff::send($this->notification($recipient), function (int $id) use ($DB, $failure, &$acknowledged): void {
                $acknowledged[] = [$DB->is_transaction_started(), $DB->record_exists('notifications', ['id' => $id])];
                $this->save_receipt($id);
                throw $failure;
            });
            self::fail('Операция передачи должна сообщить вызывающему о сбое квитанции');
        } catch (RuntimeException $actual) {
            self::assertSame($failure, $actual);
        }
        self::assertSame([[true, true]], $acknowledged);
        self::assertFalse($DB->is_transaction_started());
        self::assertSame('', $this->saved_receipt());
        self::assertSame(0, $DB->count_records('notifications', self::NOTIFICATION));
        self::assertSame([], $processorstates);
        self::assertSame(0, $mail->count());

        $id = handoff::send($this->notification($recipient), $this->save_receipt(...));
        self::assertGreaterThan(0, $id);
        self::assertFalse($DB->is_transaction_started());
        self::assertSame((string) $id, $this->saved_receipt());
        self::assertSame(1, $DB->count_records('notifications', self::NOTIFICATION));
        self::assertTrue($DB->record_exists('notifications', ['id' => $id, 'useridto' => $recipient->id]));
        self::assertSame([[false, (string) $id, $recipient->id]], $processorstates);
        self::assertSame(1, $mail->count());
    }

    /** Отказ Core перед созданием строки оставляет функцию подтверждения невызванной. */
    public function test_false_from_core_never_acknowledges_or_commits_a_notification(): void {
        global $DB;

        $recipient = $this->recipient();
        set_config('moodle_notices_disable', 1, 'message');
        $callbackcalls = 0;
        $failure = null;
        try {
            handoff::send($this->notification($recipient), static function (int $id) use (&$callbackcalls): void {
                $callbackcalls++;
            });
        } catch (Throwable $actual) {
            $failure = $actual;
        }

        self::assertInstanceOf(Throwable::class, $failure);
        self::assertSame(0, $callbackcalls);
        self::assertFalse($DB->is_transaction_started());
        self::assertSame(0, $DB->count_records('notifications', self::NOTIFICATION));
    }

    /** Общий handoff требует собственной границы commit и отклоняет внешнюю транзакцию. */
    public function test_outer_transaction_is_rejected_before_message_or_receipt(): void {
        global $DB;

        $recipient = $this->recipient();
        $outer = $DB->start_delegated_transaction();
        $rejection = null;
        try {
            handoff::send($this->notification($recipient), $this->save_receipt(...));
        } catch (Throwable $actual) {
            $rejection = $actual;
        } finally {
            $outer->allow_commit();
        }

        self::assertInstanceOf(Throwable::class, $rejection);
        self::assertSame('', $this->saved_receipt());
        self::assertSame(0, $DB->count_records('notifications', self::NOTIFICATION));
    }

    /** Даёт отдельному получателю системный допуск провайдера moodle/notices. */
    private function recipient(): stdClass {
        $generator = $this->getDataGenerator();
        $recipient = $generator->create_user();
        $roleid = $generator->create_role(['moodle/site:config' => 'allow']);
        $context = system::instance();
        role_assign($roleid, (int) $recipient->id, $context->id);
        self::assertTrue(has_capability('moodle/site:config', $context, (int) $recipient->id));
        set_user_preference('message_provider_moodle_notices_enabled', 'none', (int) $recipient->id);
        return $recipient;
    }

    /** Подготавливает штатное уведомление, независимое от класса импорта и проверки. */
    private function notification(stdClass $recipient): message {
        $message = new message();
        $message->courseid = SITEID;
        $message->component = self::NOTIFICATION['component'];
        $message->name = self::NOTIFICATION['eventtype'];
        $message->userfrom = core_user::get_noreply_user();
        $message->userto = $recipient;
        $message->subject = 'QA handoff subject';
        $message->fullmessage = 'QA handoff body';
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = '';
        $message->smallmessage = 'QA handoff';
        $message->notification = 1;
        return $message;
    }

    /** Включает процессор перед перехватом транспорта PHPMailer внутри PHPUnit. */
    private function enable_mail(int $recipientid): void {
        global $CFG, $DB;

        $CFG->noemailever = false;
        $DB->set_field('message_processors', 'enabled', 1, ['name' => 'email']);
        get_message_processors(false, true);
        set_config('email_provider_moodle_notices_locked', 0, 'message');
        set_user_preference('message_provider_moodle_notices_enabled', 'email', $recipientid);
    }

    /** Записывает тестовую квитанцию через DML в делегированной транзакции передачи. */
    private function save_receipt(int $id): void {
        global $DB;

        $DB->insert_record('config_plugins', ['plugin' => 'mod_smoothlingua', 'name' => 'qa_handoff_receipt', 'value' => $id]);
    }

    /** Читает квитанцию непосредственно из базы, исключая чтение из кэша настроек. */
    private function saved_receipt(): string {
        global $DB;

        return (string) $DB->get_field('config_plugins', 'value', ['plugin' => 'mod_smoothlingua', 'name' => 'qa_handoff_receipt']);
    }
}
