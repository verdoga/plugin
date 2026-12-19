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

namespace mod_smoothlingua\local\import;

use core\context\course as course_context;
use core\context\system as system_context;
use core\exception\moodle_exception;
use core\lock\lock_config;
use core\message\message;
use core_user;
use mod_smoothlingua\local\notification\handoff;
use moodle_url;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Перепроверяет импортное событие и передаёт его только действующему инициатору.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class notice_delivery {
    /** @var string Компонент Moodle. */
    private const string COMPONENT = 'mod_smoothlingua';

    /** @var string Имя провайдера импорта. */
    private const string PROVIDER = 'importnotification';

    /** @var int Отсрочка без регистрации сбоя, в секундах. */
    private const int DEFERRAL = 60;

    /**
     * Обрабатывает квитанцию и удерживает job lock до выхода из commit.
     *
     * @param int $noticeid Кандидат из фоновой выборки.
     * @param int $now Время начала попытки.
     */
    public static function deliver(int $noticeid, int $now): void {
        global $DB;

        $DB->mark_tables_for_primary(notice::TABLE);
        $receipt = $DB->get_record(notice::TABLE, ['id' => $noticeid, 'status' => 'pending'], 'id, importid, nextattempt');
        if ($receipt === false || (int) $receipt->nextattempt > $now) {
            return;
        }

        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lock = $factory->get_lock('job:' . $receipt->importid, 0, 600);
        if ($lock === false) {
            self::defer($receipt, $now);
            return;
        }

        try {
            $DB->mark_tables_for_primary(notice::TABLE, 'smoothlingua_import', 'user', 'course', 'course_categories', 'context');
            $receipt = $DB->get_record(notice::TABLE, [
                'id' => $noticeid, 'importid' => $receipt->importid, 'status' => 'pending',
            ]);
            if ($receipt === false || (int) $receipt->nextattempt > $now) {
                return;
            }
            try {
                self::process($receipt, $now);
            } catch (Throwable) {
                self::resolve_failure($receipt, $now);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Выбирает действие по актуальному источнику и проверяет допуск перед отправкой.
     *
     * @param stdClass $receipt Ожидающая квитанция под job lock.
     * @param int $now Время попытки.
     */
    private static function process(stdClass $receipt, int $now): void {
        global $DB;

        $job = $DB->get_record(
            'smoothlingua_import',
            ['id' => $receipt->importid],
            'id, userid, status, terminaltarget, activepieceid, pendingaction, courseid, createdcourse, timefinished',
        );
        if ($job === false || (int) $job->userid !== (int) $receipt->recipientid) {
            self::skip((int) $receipt->id, 'source_unavailable', $now);
            return;
        }
        $applicability = self::applicability($job, $receipt);
        if ($applicability === 'skip') {
            self::skip((int) $receipt->id, 'source_unavailable', $now);
            return;
        }

        $recipient = self::recipient((int) $receipt->recipientid);
        if ($recipient === null) {
            self::skip((int) $receipt->id, 'recipient_unavailable', $now);
            return;
        }
        $defaults = get_message_output_default_preferences();
        if (!empty($defaults->{self::COMPONENT . '_' . self::PROVIDER . '_disable'})) {
            self::skip((int) $receipt->id, 'provider_disabled', $now);
            return;
        }
        if ($applicability === 'wait') {
            self::defer($receipt, $now);
            return;
        }

        self::require_provider((int) $recipient->id);
        $notification = self::notification($job, $receipt, $recipient);
        handoff::send($notification, static function (int $notificationid) use ($receipt, $now): void {
            global $DB;
            $DB->update_record(notice::TABLE, [
                'id' => $receipt->id, 'status' => 'handedoff', 'notificationid' => $notificationid,
                'diagnostic' => null, 'timemodified' => $now,
            ]);
        });
    }

    /**
     * Устанавливает, актуально ли событие, исходя из текущего состояния задания.
     *
     * @param stdClass $job Подтверждённое состояние задачи.
     * @param stdClass $receipt Квитанция события.
     * @return 'send'|'wait'|'skip' Передать, отложить или закрыть.
     */
    private static function applicability(stdClass $job, stdClass $receipt): string {
        if (($job->terminaltarget === 'purged' || $job->status === 'purging') && $receipt->eventkind !== 'blockedpurge') {
            return 'skip';
        }

        switch ($receipt->eventkind) {
            case 'needschoice':
                if ($job->pendingaction !== $receipt->actioncode
                        || !in_array($receipt->actioncode, ['course', 'root', 'scope'], true)
                        || $job->terminaltarget !== null || $job->activepieceid !== null) {
                    return 'skip';
                }
                return match ($job->status) {
                    'awaitingchoice' => 'send',
                    'paused' => 'wait',
                    default => 'skip',
                };

            case 'complete':
                return $job->status === 'done' ? 'send' : 'skip';

            case 'failed':
                if ($job->status === 'failed') {
                    return 'send';
                }
                return $job->terminaltarget === 'failed' ? self::cleanup_state($job->status) : 'skip';

            case 'blockedcleanup':
                if ($job->terminaltarget !== 'done' || (int) $job->activepieceid !== (int) $receipt->occurrenceid) {
                    return 'skip';
                }
                return self::cleanup_state($job->status);

            case 'blockedpurge':
                return $job->terminaltarget === 'purged' ? self::cleanup_state($job->status) : 'skip';

            default:
                return 'skip';
        }
    }

    /**
     * Отличает блокирующий результат уборки от её обрабатываемого повтора.
     *
     * @param string $status Состояние импортного задания.
     * @return 'send'|'wait'|'skip' Состояние текущего эпизода уборки.
     */
    private static function cleanup_state(string $status): string {
        return match ($status) {
            'cleanupblocked' => 'send',
            'paused', 'queued', 'running', 'retrying', 'purging' => 'wait',
            default => 'skip',
        };
    }

    /**
     * Читает текущий профиль инициатора и проверяет допуск к карточке.
     *
     * @param int $userid Идентификатор адресата.
     * @return stdClass|null Действующий адресат.
     */
    private static function recipient(int $userid): ?stdClass {
        if (!core_user::is_real_user($userid)) {
            return null;
        }
        $recipient = core_user::get_user($userid);
        if ($recipient === false) {
            return null;
        }
        try {
            core_user::require_active_user($recipient, true, true);
        } catch (moodle_exception) {
            return null;
        }
        $context = system_context::instance();
        if (!has_all_capabilities(['moodle/site:config', 'mod/smoothlingua:import'], $context, $userid)) {
            return null;
        }
        return $recipient;
    }

    /**
     * Подтверждает регистрацию включённого провайдера для допущенного получателя.
     *
     * @param int $userid Инициатор импорта.
     */
    private static function require_provider(int $userid): void {
        foreach (message_get_providers_for_user($userid) as $provider) {
            if ($provider->component === self::COMPONENT && $provider->name === self::PROVIDER) {
                return;
            }
        }
        throw new RuntimeException('handoff_failed');
    }

    /**
     * Собирает уведомление на языке получателя из разрешённых сведений.
     *
     * @param stdClass $job Текущее задание импорта.
     * @param stdClass $receipt Действующая квитанция.
     * @param stdClass $recipient Проверенный адресат.
     * @return message Уведомление для передачи Message API.
     */
    private static function notification(stdClass $job, stdClass $receipt, stdClass $recipient): message {
        $lang = $recipient->lang ?: (get_config('core', 'lang') ?: 'en');
        $strings = get_string_manager();
        [$kind, $action] = match ($receipt->eventkind) {
            'complete' => ['complete', null],
            'needschoice' => ['needschoice', $receipt->actioncode],
            'failed' => ['error', $job->status === 'failed' ? 'inspect' : 'retrycleanup'],
            'blockedcleanup' => ['error', 'retrycleanup'],
            'blockedpurge' => ['error', 'retrypurge'],
        };
        $url = new moodle_url('/mod/smoothlingua/imports.php', ['id' => (int) $job->id]);
        $course = self::course_info($job, (int) $recipient->id);
        $details = $strings->get_string('importnotice_details', self::COMPONENT, null, $lang);
        $body = [$strings->get_string('importnotice_body_' . $kind, self::COMPONENT, null, $lang)];
        $body[] = $strings->get_string('importnotice_task', self::COMPONENT, (int) $job->id, $lang);
        if ($course !== null) {
            $body[] = $strings->get_string('importnotice_course', self::COMPONENT, $course, $lang);
        }
        if ($action !== null) {
            $body[] = $strings->get_string('importnotice_action_' . $action, self::COMPONENT, null, $lang);
        }
        $body[] = $details . ': ' . $url->out(false);

        $notification = new message();
        $notification->component = self::COMPONENT;
        $notification->name = self::PROVIDER;
        $notification->notification = 1;
        $notification->userfrom = core_user::get_noreply_user();
        $notification->userto = $recipient;
        $notification->courseid = $course->id ?? SITEID;
        $notification->subject = $strings->get_string('importnotice_subject_' . $kind, self::COMPONENT, null, $lang);
        $notification->smallmessage = $notification->subject;
        $notification->fullmessage = implode("\n", $body);
        $notification->fullmessageformat = FORMAT_PLAIN;
        $notification->fullmessagehtml = '';
        $notification->contexturl = $url->out(false);
        $notification->contexturlname = $details;
        return $notification;
    }

    /**
     * Читает живую цель и возвращает сведения, допустимые для показа инициатору.
     *
     * @param stdClass $job Задание с сохранённой целью.
     * @param int $userid Проверенный инициатор.
     * @return stdClass|null Открываемый курс с ID и простым текстом названия.
     */
    private static function course_info(stdClass $job, int $userid): ?stdClass {
        global $DB;

        $courseid = (int) $job->courseid;
        if ($courseid <= 0 || $courseid === SITEID) {
            return null;
        }
        $course = $DB->get_record('course', ['id' => $courseid]);
        if ($course === false) {
            return null;
        }
        // Скрытая временная цель нужна инициатору, пока от него ждут решения для продолжения.
        $mayviewstaged = (int) $job->userid === $userid && (bool) $job->createdcourse
            && $job->status === 'awaitingchoice' && $job->terminaltarget === null && $job->timefinished === null;
        if (!choices::can_use_course($course, $userid, $mayviewstaged)) {
            return null;
        }
        $context = course_context::instance($courseid, IGNORE_MISSING);
        if ($context === false) {
            return null;
        }
        $name = format_string($course->fullname, true, ['context' => $context, 'filter' => false]);
        return (object) ['id' => $courseid, 'name' => html_to_text($name, 0, false)];
    }

    /**
     * Закрывает недействующее событие с безопасной отметкой.
     *
     * @param int $noticeid Идентификатор квитанции под job lock.
     * @param string $diagnostic Код недоступности источника, получателя или провайдера.
     * @param int $now Время исхода.
     */
    private static function skip(int $noticeid, string $diagnostic, int $now): void {
        global $DB;

        $DB->update_record(notice::TABLE, [
            'id' => $noticeid, 'status' => 'skipped', 'diagnostic' => $diagnostic, 'timemodified' => $now,
        ]);
    }

    /**
     * Переносит занятого кандидата, если его срок за это время не изменился.
     *
     * @param stdClass $receipt Кандидат, прочитанный с primary.
     * @param int $now Время назначения нового срока.
     */
    private static function defer(stdClass $receipt, int $now): void {
        global $DB;

        $DB->execute(
            'UPDATE {' . notice::TABLE . '}
                SET nextattempt = :nextattempt, timemodified = :now
              WHERE id = :id AND status = :pending AND nextattempt = :previous',
            [
                'nextattempt' => $now + self::DEFERRAL, 'now' => $now, 'id' => $receipt->id,
                'pending' => 'pending', 'previous' => $receipt->nextattempt,
            ],
        );
    }

    /**
     * Проверяет принятую квитанцию на primary перед назначением повтора.
     *
     * @param stdClass $receipt Квитанция под прежним job lock.
     * @param int $now Время попытки.
     */
    private static function resolve_failure(stdClass $receipt, int $now): void {
        global $DB;

        if ($DB->is_transaction_started()) {
            // Task API откатит незавершённую транзакцию перед следующим запуском.
            throw new RuntimeException('handoff_failed importid=' . $receipt->importid . ' noticeid=' . $receipt->id);
        }
        $DB->mark_tables_for_primary(notice::TABLE);
        $current = $DB->get_record(notice::TABLE, ['id' => $receipt->id, 'importid' => $receipt->importid]);
        if ($current === false || $current->status === 'skipped') {
            return;
        }
        if ($current->status === 'handedoff' && (int) $current->notificationid > 0) {
            $diagnostic = 'processor_failure';
            $change = [];
        } else if ($current->status === 'pending') {
            $diagnostic = 'handoff_failed';
            $attempts = (int) $current->attempts + 1;
            $change = ['attempts' => $attempts, 'nextattempt' => $now + min(3600, self::DEFERRAL * (2 ** min(6, $attempts - 1)))];
        } else {
            throw new RuntimeException('invalid_receipt');
        }
        mtrace("$diagnostic importid={$current->importid} noticeid={$current->id} time=$now");
        $DB->update_record(notice::TABLE, $change + [
            'id' => $current->id, 'diagnostic' => $diagnostic, 'timemodified' => $now,
        ]);
    }
}
