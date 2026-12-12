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

namespace mod_smoothlingua\task;

use core\clock;
use core\di;
use core\exception\moodle_exception;
use core\lock\lock_config;
use core\message\message;
use core\task\adhoc_task;
use core_user;
use mod_smoothlingua\local\assignment\context;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\speaking\access;
use moodle_url;
use stdClass;
use Throwable;

/**
 * Создаёт уведомление Moodle по ожидающей квитанции доставки.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class speaking_notification extends adhoc_task {
    private const string COMPONENT = 'mod_smoothlingua';
    private const string PROVIDER = 'speakingmessage';

    #[\Override]
    public function execute(): void {
        $receiptid = $this->get_custom_data()->receiptid ?? null;
        if (!is_int($receiptid) || $receiptid < 1) {
            return;
        }
        $courseid = self::pending_course($receiptid);
        if ($courseid === null) {
            return;
        }
        $courselock = deletion_fence::lock_course($courseid, 3, 30);
        if ($courselock === false) {
            throw new moodle_exception('temporarilyunavailable', self::COMPONENT);
        }
        try {
            $receiptlock = lock_config::get_lock_factory(self::COMPONENT)->get_lock('speakingnotification:' . $receiptid, 3, 30);
            if ($receiptlock === false) {
                throw new moodle_exception('temporarilyunavailable', self::COMPONENT);
            }
            try {
                self::deliver_pending($receiptid, $courseid);
            } finally {
                $receiptlock->release();
            }
        } finally {
            $courselock->release();
        }
    }

    /**
     * Находит курс для блокировки, после которой квитанция будет прочитана повторно.
     *
     * @param int $receiptid Квитанция задачи.
     * @return int|null Курс ожидающей квитанции, если работа ещё возможна.
     */
    private static function pending_course(int $receiptid): ?int {
        global $DB;

        $DB->mark_tables_for_primary('smoothlingua_spnotify');
        $sql = "SELECT COALESCE(cm.course, l.courseid)
                  FROM {smoothlingua_spnotify} r
             LEFT JOIN {course_modules} cm ON cm.id = r.cmid
             LEFT JOIN {smoothlingua_spmsg} m ON m.id = r.messageid
             LEFT JOIN {smoothlingua_spchat} c ON c.id = m.chatid
             LEFT JOIN {smoothlingua_node} n ON n.id = c.nodeid
             LEFT JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                 WHERE r.id = :id AND r.status = :pending";
        $courseid = $DB->get_field_sql($sql, ['id' => $receiptid, 'pending' => 'pending']);
        return (int) $courseid > 0 ? (int) $courseid : null;
    }

    /**
     * Перепроверяет ожидающую запись под двумя блокировками и фиксирует исход.
     *
     * @param int $receiptid Квитанция задачи.
     * @param int $courseid Курс под ограждением удаления.
     */
    private static function deliver_pending(int $receiptid, int $courseid): void {
        global $DB;

        $DB->mark_tables_for_primary('smoothlingua_spnotify', 'smoothlingua_spmsg', 'user', 'enrol', 'user_enrolments');
        $receipt = $DB->get_record('smoothlingua_spnotify', ['id' => $receiptid, 'status' => 'pending']);
        if ($receipt === false) {
            return;
        }
        $url = self::permitted_url($receipt, $courseid);
        if ($url === null || !self::provider_enabled((int) $receipt->recipientid)) {
            self::finish($receiptid, null);
            return;
        }
        $recipient = core_user::get_user((int) $receipt->recipientid);
        if (!$recipient || $recipient->deleted || $recipient->suspended
                || !$recipient->confirmed || $recipient->auth === 'nologin') {
            self::finish($receiptid, null);
            return;
        }
        self::send($receiptid, self::compose($recipient, $url, $courseid));
    }

    /**
     * Проверяет тип записи и полный допуск к переписке исходного состава.
     *
     * @param stdClass $receipt Ожидающая квитанция.
     * @param int $courseid Курс под ограждением удаления.
     * @return moodle_url|null Проверенная ссылка на чат получателя.
     */
    private static function permitted_url(stdClass $receipt, int $courseid): ?moodle_url {
        global $DB;

        $sql = "SELECT c.id, c.nodeid, c.ownerid
                  FROM {smoothlingua_spmsg} m
                  JOIN {smoothlingua_spchat} c ON c.id = m.chatid
                 WHERE m.id = :messageid AND m.kind IN (:textkind, :voicekind)
                       AND m.userid <> :recipientid AND c.ownertype = :joint";
        $chat = $DB->get_record_sql($sql, [
            'messageid' => $receipt->messageid, 'textkind' => 'text', 'voicekind' => 'voice',
            'recipientid' => $receipt->recipientid, 'joint' => 'joint',
        ]);
        if ($chat === false) {
            return null;
        }
        $userid = (int) $receipt->recipientid;
        $cm = context::visible_cm((int) $receipt->cmid, $courseid, $userid);
        if ($cm === null) {
            return null;
        }
        try {
            $scope = access::resolve($cm, (int) $chat->nodeid, $userid, (int) $chat->ownerid, (int) $chat->id);
        } catch (moodle_exception $failure) {
            if ($failure->errorcode === 'assignmentaccessdenied' && $failure->module === self::COMPONENT) {
                return null;
            }
            throw $failure;
        }
        if ($scope['readtier'] !== 'assignment') {
            return null;
        }
        return new moodle_url('/mod/smoothlingua/speaking.php', [
            'cmid' => $cm->id, 'nodeid' => $chat->nodeid, 'assignmentid' => $chat->ownerid, 'chatid' => $chat->id,
        ]);
    }

    /**
     * Отличает явное отключение поставщика от временного сбоя отправки.
     *
     * @param int $userid Получатель с действующим учебным допуском.
     * @return bool Может ли поставщик создать уведомление.
     */
    private static function provider_enabled(int $userid): bool {
        $defaults = get_message_output_default_preferences();
        $disabled = self::COMPONENT . '_' . self::PROVIDER . '_disable';
        if (!empty($defaults->{$disabled})) {
            return false;
        }
        foreach (message_get_providers_for_user($userid) as $provider) {
            if ($provider->component === self::COMPONENT && $provider->name === self::PROVIDER) {
                return true;
            }
        }
        return false;
    }

    /**
     * Формирует локализованное уведомление со ссылкой и без содержимого чата.
     *
     * @param stdClass $recipient Действующий пользователь Moodle.
     * @param moodle_url $url Канонический адрес чата.
     * @param int $courseid Курс уведомления.
     * @return message Уведомление для Message API.
     */
    private static function compose(stdClass $recipient, moodle_url $url, int $courseid): message {
        $strings = get_string_manager();
        $notification = new message();
        $notification->component = self::COMPONENT;
        $notification->name = self::PROVIDER;
        $notification->courseid = $courseid;
        $notification->userfrom = core_user::get_noreply_user();
        $notification->userto = $recipient;
        $notification->subject = $strings->get_string('speakingnewmessage', self::COMPONENT, null, $recipient->lang);
        $notification->contexturl = $url->out(false);
        $notification->contexturlname = $strings->get_string('speakingchat', self::COMPONENT, null, $recipient->lang);
        $notification->fullmessage = $notification->subject . "\n\n" . $notification->contexturl;
        $notification->fullmessageformat = FORMAT_PLAIN;
        $notification->fullmessagehtml = '';
        $notification->smallmessage = $notification->subject;
        $notification->notification = 1;
        return $notification;
    }

    /**
     * Фиксирует объект Moodle и его квитанцию атомарно до вызова внешних процессоров.
     *
     * @param int $receiptid Ожидающая квитанция.
     * @param message $notification Проверенное уведомление.
     */
    private static function send(int $receiptid, message $notification): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $notificationid = message_send($notification);
            if ($notificationid === false) {
                throw new moodle_exception('temporarilyunavailable', self::COMPONENT);
            }
            self::finish($receiptid, (int) $notificationid);
        } catch (Throwable $failure) {
            $transaction->rollback($failure);
        }
        // После commit сбой процессора оставляет подтверждённую квитанцию для повтора задачи.
        $transaction->allow_commit();
    }

    /**
     * Записывает терминальный исход ожидающей доставки под блокировкой квитанции.
     *
     * @param int $receiptid Ожидающая квитанция.
     * @param int|null $notificationid ID созданного уведомления Moodle или пропуск отправки.
     */
    private static function finish(int $receiptid, ?int $notificationid): void {
        global $DB;

        $DB->update_record('smoothlingua_spnotify', [
            'id' => $receiptid,
            'status' => $notificationid === null ? 'skipped' : 'sent',
            'notificationid' => $notificationid,
            'timemodified' => di::get(clock::class)->time(),
        ]);
    }
}
