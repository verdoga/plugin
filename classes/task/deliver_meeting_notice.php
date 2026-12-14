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
use core\url;
use core_user;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\meeting\access;
use mod_smoothlingua\local\meeting\audit;
use mod_smoothlingua\local\meeting\notice_message;
use mod_smoothlingua\local\meeting\reader;
use mod_smoothlingua\output\meeting_view;
use stdClass;
use Throwable;

/**
 * Передаёт проверенное уведомление о встрече штатному Moodle Message API.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class deliver_meeting_notice extends adhoc_task {
    /** @var int Время ожидания занятой блокировки. */
    private const int LOCK_WAIT = 3;

    /** @var int Срок удержания, включая передачу настроенными средствами Moodle. */
    private const int LOCK_LIFETIME = 900;

    /** @var string Компонент языковых строк. */
    private const string COMPONENT = 'mod_smoothlingua';

    /** Возвращает название штатной задачи Moodle. */
    #[\Override]
    public function get_name(): string {
        return get_string('taskmeetingnoticedeliver', self::COMPONENT);
    }

    /** Передаёт одну квитанцию и выводит безопасный результат в журнал задачи. */
    #[\Override]
    public function execute(): void {
        global $DB;
        $noticeid = $this->get_custom_data()->noticeid ?? null;
        if (!is_int($noticeid) || $noticeid < 1) {
            return;
        }
        try {
            $courseid = self::pending_course($noticeid);
            if ($courseid !== null) {
                self::with_locks($noticeid, $courseid);
            }
        } catch (Throwable $failure) {
            $reason = self::failure_reason($failure);
            if (!$DB->is_transaction_started()) {
                audit::notice_failure($noticeid, 'deliver_notice', $reason);
            }
            throw new moodle_exception('meetingnoticeerror', self::COMPONENT, '', (object) [
                'id' => $noticeid, 'reason' => get_string('meetingeventreason_' . $reason, self::COMPONENT),
            ]);
        }
    }

    /**
     * Определяет курс ожидающей квитанции, чтобы взять ограждение перед повторным чтением.
     *
     * @param int $noticeid ID квитанции.
     * @return int|null Курс или отсутствие ожидающей квитанции.
     */
    private static function pending_course(int $noticeid): ?int {
        global $DB;
        $DB->mark_tables_for_primary('smoothlingua_meetnotice', 'smoothlingua_meet');
        $sql = 'SELECT m.courseid
                  FROM {smoothlingua_meetnotice} n
                  JOIN {smoothlingua_meet} m ON m.id = n.meetingid
                 WHERE n.id = :id AND n.status = :status';
        $courseid = $DB->get_field_sql($sql, ['id' => $noticeid, 'status' => 'pending']);
        return $courseid === false ? null : (int) $courseid;
    }

    /**
     * Применяет порядок блокировок курса и квитанции, общий с удалением данных.
     *
     * @param int $noticeid ID квитанции.
     * @param int $courseid Курс, найденный на основной БД.
     */
    private static function with_locks(int $noticeid, int $courseid): void {
        $course = deletion_fence::lock_course($courseid, self::LOCK_WAIT, self::LOCK_LIFETIME);
        if ($course === false) {
            throw self::problem('busy');
        }
        try {
            $factory = lock_config::get_lock_factory(self::COMPONENT);
            $receipt = $factory->get_lock('meetingnotice:' . $noticeid, self::LOCK_WAIT, self::LOCK_LIFETIME);
            if ($receipt === false) {
                throw self::problem('busy');
            }
            try {
                self::deliver($noticeid, $courseid);
            } finally {
                $receipt->release();
            }
        } finally {
            $course->release();
        }
    }

    /**
     * Перепроверяет ожидающую квитанцию и завершает только актуальную передачу.
     *
     * @param int $noticeid Квитанция под блокировкой.
     * @param int $courseid Курс под ограждением удаления.
     */
    private static function deliver(int $noticeid, int $courseid): void {
        global $DB;
        $DB->mark_tables_for_primary(
            'smoothlingua_meetnotice', 'smoothlingua_meet', 'smoothlingua_meetproposal', 'smoothlingua_meetcancel',
            'smoothlingua_meetaccept', 'smoothlingua_meetcaccept', 'smoothlingua_meetgoal', 'smoothlingua_grpassign',
            'smoothlingua_groupbind', 'smoothlingua_groupcfg', 'smoothlingua_grprole', 'user',
        );
        $receipt = $DB->get_record('smoothlingua_meetnotice', ['id' => $noticeid, 'status' => 'pending']);
        if ($receipt === false) {
            return;
        }
        $now = di::get(clock::class)->time();
        $notification = self::notification($receipt, $courseid, $now);
        if ($notification === null) {
            self::finish($noticeid, null, $now);
            return;
        }
        self::handoff($noticeid, $notification, $now);
    }

    /**
     * Формирует уведомление только после проверки адресата, вида перехода и версии.
     *
     * @param stdClass $receipt Ожидающая квитанция.
     * @param int $courseid Курс под ограждением удаления.
     * @param int $now Время проверки.
     * @return message|null Допущенное уведомление или завершение без передачи.
     */
    private static function notification(stdClass $receipt, int $courseid, int $now): ?message {
        $userid = (int) $receipt->userid;
        $state = reader::state((int) $receipt->meetingid, $now);
        if ($state === null || $state['courseid'] !== $courseid || !self::applicable($state, $receipt)) {
            return null;
        }
        $admission = access::meeting($state, $userid);
        $recipient = $admission === null ? null : self::recipient($userid);
        if ($recipient === null || !self::provider_enabled($userid)) {
            return null;
        }
        $details = new url('/mod/smoothlingua/meeting.php', ['meetingid' => $state['meetingid'], 'recipientid' => $userid]);
        $actions = $admission['canmutate'] ? self::links($details, $state, $userid, $receipt->kind) : [];
        $interval = array_intersect_key($state['proposal'], ['timestart' => true, 'durationmins' => true, 'reason' => true]);
        return notice_message::compose(
            $recipient, $courseid, self::language($recipient), $receipt->kind, $state['time_state'], $interval, $details, $actions,
        );
    }

    /**
     * Проверяет, имеет ли сохранённый переход силу после обновления версий и сроков.
     *
     * @param array $state Эффективный текущий снимок встречи.
     * @param stdClass $receipt Квитанция конкретного перехода.
     * @return bool Уведомление по версии ещё применимо.
     */
    private static function applicable(array $state, stdClass $receipt): bool {
        global $DB;
        if ((int) $receipt->proposalid !== $state['proposalid']) {
            return false;
        }
        $cancelled = $state['time_state'] === 'cancelled';
        return match ($receipt->kind) {
            'initial', 'replacement', 'membership' => !$cancelled,
            'confirmed' => !$cancelled && $state['proposalstatus'] === 'confirmed',
            'cancellation_requested' => !$cancelled && $state['cancellation_pending']
                && (int) $receipt->cancelid === $state['cancelid'],
            'cancelled' => $cancelled && $DB->record_exists('smoothlingua_meetcancel', [
                'id' => (int) $receipt->cancelid, 'meetingid' => $state['meetingid'],
                'proposalid' => $state['proposalid'], 'status' => 'agreed',
            ]),
            default => false,
        };
    }

    /**
     * Строит только актуальные формы, предусмотренные для перехода уведомления.
     *
     * @param url $details Уже проверенные детали с адресатом.
     * @param array $state Текущее предметное состояние.
     * @param int $userid Адресат.
     * @param string $kind Переход из квитанции.
     * @return array<string,url> Действия с точными ожидаемыми версиями.
     */
    private static function links(url $details, array $state, int $userid, string $kind): array {
        $candidates = match ($kind) {
            'initial', 'replacement', 'membership' => ['accept_time', 'counterpropose'],
            'cancellation_requested' => ['accept_cancellation'],
            default => [],
        };
        $links = [];
        foreach (array_intersect($candidates, meeting_view::actions($state, $userid)) as $action) {
            $link = clone $details;
            $link->params(['intent' => $action, 'proposalid' => $state['proposalid']]);
            if ($action === 'accept_cancellation') {
                $link->param('cancelid', $state['cancelid']);
            }
            $links[$action] = $link;
        }
        return $links;
    }

    /**
     * Возвращает активную запись адресата Moodle.
     *
     * @param int $userid Субъект уведомления.
     * @return stdClass|null Учётная запись для Message API.
     */
    private static function recipient(int $userid): ?stdClass {
        $recipient = core_user::get_user($userid);
        if (!$recipient) {
            return null;
        }
        try {
            core_user::require_active_user($recipient, true, true);
        } catch (moodle_exception) {
            return null;
        }
        return $recipient;
    }

    /**
     * Проверяет штатное отключение провайдера с учётом прав получателя.
     *
     * @param int $userid Субъект уведомления.
     * @return bool Message API допускает провайдер.
     */
    private static function provider_enabled(int $userid): bool {
        $defaults = get_message_output_default_preferences();
        if (!empty($defaults->{self::COMPONENT . '_' . notice_message::PROVIDER . '_disable'})) {
            return false;
        }
        foreach (message_get_providers_for_user($userid) as $provider) {
            if ($provider->component === self::COMPONENT && $provider->name === notice_message::PROVIDER) {
                return true;
            }
        }
        return false;
    }

    /**
     * Определяет язык письма по настройке плагина и эффективному языку профиля.
     *
     * @param stdClass $recipient Действующий адресат.
     * @return string Установленный подходящий язык уведомления.
     */
    private static function language(stdClass $recipient): string {
        $setting = get_config(self::COMPONENT, 'meetingemaillanguage');
        $strings = get_string_manager();
        if ($setting === false || $setting === 'recipient') {
            $preferred = $recipient->lang ?: (get_config('core', 'lang') ?: 'en');
            return in_array('ru', $strings->get_language_dependencies($preferred), true) ? 'ru' : 'en';
        }
        if ($setting === 'en' || ($setting === 'ru' && $strings->translation_exists('ru', true))) {
            return $setting;
        }
        throw self::problem('language_unavailable');
    }

    /**
     * Фиксирует объект Moodle и ID квитанции до вызова внешних процессоров.
     *
     * @param int $noticeid Квитанция под блокировкой.
     * @param message $notification Проверенное уведомление.
     * @param int $now Время попытки передачи.
     */
    private static function handoff(int $noticeid, message $notification, int $now): void {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            $notificationid = message_send($notification);
            if ($notificationid === false || (int) $notificationid < 1) {
                throw self::problem('technical_failure');
            }
            self::finish($noticeid, (int) $notificationid, $now);
        } catch (Throwable $failure) {
            $transaction->rollback($failure);
        }
        try {
            $transaction->allow_commit();
        } catch (Throwable $failure) {
            if ($DB->is_transaction_started()) {
                throw $failure;
            }
            // Объект Moodle уже сохранён. Повторная задача не должна создавать его снова.
            throw self::problem('processor_failure');
        }
    }

    /**
     * Записывает конечный исход квитанции.
     *
     * @param int $noticeid Квитанция под блокировкой.
     * @param int|null $notificationid Созданный объект Moodle, если передача состоялась.
     * @param int $now Время исхода.
     */
    private static function finish(int $noticeid, ?int $notificationid, int $now): void {
        global $DB;
        $DB->update_record('smoothlingua_meetnotice', [
            'id' => $noticeid, 'status' => $notificationid === null ? 'skipped' : 'handed_off',
            'notificationid' => $notificationid, 'timemodified' => $now,
        ]);
    }

    /**
     * Создаёт безопасное исключение с кодом ошибки фоновой операции.
     *
     * @param string $reason Код сбоя без данных письма.
     * @return moodle_exception Исключение для обработки на границе задачи.
     */
    private static function problem(string $reason): moodle_exception {
        return new moodle_exception('meetingeventreason_' . $reason, self::COMPONENT);
    }

    /**
     * Возвращает безопасный служебный код причины для Task log и Moodle Events.
     *
     * @param Throwable $failure Исключение операции доставки.
     * @return string Закрытый код причины.
     */
    private static function failure_reason(Throwable $failure): string {
        if ($failure instanceof moodle_exception && $failure->module === self::COMPONENT) {
            return match ($failure->errorcode) {
                'meetingeventreason_busy' => 'busy',
                'meetingeventreason_language_unavailable' => 'language_unavailable',
                'meetingeventreason_processor_failure' => 'processor_failure',
                default => 'technical_failure',
            };
        }
        return 'technical_failure';
    }
}
