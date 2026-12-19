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

namespace mod_smoothlingua\local\review;

use cm_info;
use core\context;
use core\cron;
use core\exception\moodle_exception;
use core\message\message;
use core_user;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\notification\handoff;
use moodle_url;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Повторно подтверждает источник и авторский допуск, затем передаёт одно сообщение группы.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class notice_delivery {
    /** @var string Компонент сообщений и локализации. */
    private const string COMPONENT = 'mod_smoothlingua';

    /** @var array<string,string> Независимые провайдеры каждой стадии. */
    private const array PROVIDERS = ['peer' => 'peerreviewcompleted', 'teacher' => 'teacherreviewcompleted'];

    /** @var int Срок ограждения курса, как при доставке встречи. */
    private const int LOCK_LIFETIME = 900;

    /**
     * @param stdClass $candidate Представитель ожидающей группы.
     * @param int $now Время попытки доставки.
     */
    public static function deliver(stdClass $candidate, int $now): void {
        global $DB;

        if ($DB->is_transaction_started()) {
            throw new RuntimeException('handoff_failed');
        }
        $lock = deletion_fence::lock_course((int) $candidate->courseid, 0, self::LOCK_LIFETIME);
        if ($lock === false) {
            notice::defer($candidate, $now);
            return;
        }
        try {
            access::primary_reads();
            $DB->mark_tables_for_primary(notice::TABLE, 'modules', 'smoothlingua_nodecontent', 'smoothlingua_data');
            $group = notice::group($candidate);
            $current = self::first_pending($group);
            if ($current === null || (int) $current->nextattempt > $now) {
                return;
            }
            try {
                self::process($current, $group, $now);
            } catch (Throwable) {
                self::resolve_failure($current, $now);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * @param stdClass $receipt Первая ожидающая квитанция под ограждением.
     * @param array<int,stdClass> $group Свежие квитанции точной группы.
     * @param int $now Время попытки.
     */
    private static function process(stdClass $receipt, array $group, int $now): void {
        global $DB;

        if (self::accepted($group)) {
            notice::skip($receipt, 'source_unavailable', $now);
            return;
        }

        $provider = self::PROVIDERS[$receipt->kind] ?? null;
        $row = $receipt->workid === null ? null : work::record((int) $receipt->workid);
        $course = $DB->get_record('course', ['id' => $receipt->courseid]);
        if ($provider === null || $row === null || $course === false || (int) $course->id === (int) SITEID
                || (int) $course->deletioninprogress !== 0
                || (int) $row->courseid !== (int) $course->id || (int) $row->lessonid !== (int) $receipt->lessonid) {
            notice::skip($receipt, 'source_unavailable', $now);
            return;
        }

        $cm = work::module((int) $course->id, (int) $row->cmid, (int) $row->instanceid);
        $eligible = $cm === null || !work::matches_module($cm, $row) ? [] : self::eligible($row, $receipt->kind, $group);
        if ($eligible === []) {
            notice::skip($receipt, 'source_unavailable', $now);
            return;
        }

        $recipient = self::active_recipient((int) $receipt->recipientid);
        if ($recipient === null) {
            notice::skip($receipt, 'recipient_unavailable', $now);
            return;
        }
        if (!self::provider_enabled($provider, (int) $recipient->id)) {
            notice::skip($receipt, 'provider_disabled', $now);
            return;
        }
        $notification = self::for_author($row, $course, $recipient, $provider);
        if ($notification === null) {
            notice::skip($receipt, 'recipient_unavailable', $now);
            return;
        }
        handoff::send($notification, static function (int $notificationid) use ($receipt, $eligible, $now): void {
            notice::acknowledge($receipt, $eligible, $notificationid, $now);
        });
    }

    /**
     * @param stdClass $row Точная версия работы.
     * @param string $kind Стадия группы.
     * @param array<int,stdClass> $group Квитанции одной работы и адресата.
     * @return list<int> ID ожидающих квитанций с собственными действительными отметками.
     */
    private static function eligible(stdClass $row, string $kind, array $group): array {
        $links = coverage::marked_links($row, $kind, work::links($row));
        $eligible = [];
        foreach ($group as $receipt) {
            $link = $links[(int) $receipt->attemptid] ?? null;
            if ($receipt->status === 'pending' && $link !== null && (int) $link->userid === (int) $receipt->recipientid) {
                $eligible[] = (int) $receipt->id;
            }
        }
        return $eligible;
    }

    /**
     * @param int $userid Владелец подтверждённой попытки.
     * @return stdClass|null Действующая учётная запись Moodle.
     */
    private static function active_recipient(int $userid): ?stdClass {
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
        return $recipient;
    }

    /**
     * @param string $name Провайдер принятой стадии.
     * @param int $userid Прямой адресат.
     * @return bool Провайдер сайта доступен адресату по штатным правилам Moodle.
     */
    private static function provider_enabled(string $name, int $userid): bool {
        $defaults = get_message_output_default_preferences();
        if (!empty($defaults->{self::COMPONENT . '_' . $name . '_disable'})) {
            return false;
        }
        foreach (message_get_providers_for_user($userid) as $provider) {
            if ($provider->component === self::COMPONENT && $provider->name === $name) {
                return true;
            }
        }
        return false;
    }

    /**
     * Проверяет адрес от лица его получателя, затем возвращает стандартную сессию задачи.
     *
     * @param stdClass $row Подтверждённая версия.
     * @param stdClass $course Подтверждённый курс.
     * @param stdClass $recipient Действующий адресат.
     * @param string $provider Провайдер завершённой стадии.
     * @return message|null Сообщение только при текущем доступе к авторскому результату.
     */
    private static function for_author(stdClass $row, stdClass $course, stdClass $recipient, string $provider): ?message {
        try {
            cron::setup_user($recipient, $course);
            $cm = get_fast_modinfo($course, (int) $recipient->id)->get_cms()[(int) $row->cmid] ?? null;
            if ($cm === null || !work::matches_module($cm, $row)
                    || result::for_author_review($cm, (int) $recipient->id, (int) $row->id) === null) {
                return null;
            }
            return self::message($row, $course, $cm, $recipient, $provider);
        } finally {
            cron::setup_user();
        }
    }

    /**
     * @param stdClass $row Подтверждённая версия.
     * @param stdClass $course Подтверждённый курс.
     * @param cm_info $cm Допущенный адресату модуль.
     * @param stdClass $recipient Действующий адресат.
     * @param string $provider Провайдер завершённой стадии.
     * @return message Одна доставка Moodle с обычным текстом и авторской ссылкой.
     */
    private static function message(stdClass $row, stdClass $course, cm_info $cm, stdClass $recipient, string $provider): message {
        $strings = get_string_manager();
        $lang = $recipient->lang ?: (get_config('core', 'lang') ?: 'en');
        $labels = work::labels($cm, $row);
        $subject = $strings->get_string('messageprovider:' . $provider, self::COMPONENT, null, $lang);
        $body = $strings->get_string('reviewnoticebody', self::COMPONENT, (object) [
            'stage' => $subject,
            'course' => self::plain_name($course->fullname, context\course::instance((int) $course->id)),
            'lesson' => self::plain_name($labels['lesson'], $cm->context),
            'assignment' => self::plain_name($labels['title'], $cm->context),
        ], $lang);
        $link = new moodle_url('/mod/smoothlingua/review.php', ['cmid' => (int) $cm->id, 'reviewid' => (int) $row->id]);

        $notification = new message();
        $notification->component = self::COMPONENT;
        $notification->name = $provider;
        $notification->notification = 1;
        $notification->userfrom = core_user::get_noreply_user();
        $notification->userto = $recipient;
        $notification->courseid = (int) $course->id;
        $notification->subject = $subject;
        $notification->smallmessage = $subject;
        $notification->fullmessageformat = FORMAT_PLAIN;
        $notification->fullmessagehtml = '';
        $notification->contexturl = $link->out(false);
        $notification->contexturlname = $strings->get_string('reviewnoticelink', self::COMPONENT, null, $lang);
        $notification->fullmessage = $body . "\n" . $notification->contexturlname . "\n" . $notification->contexturl;
        return $notification;
    }

    /**
     * @param string $name Авторское название.
     * @param context $context Контекст форматирования названия.
     * @return string Название без разметки в одной строке.
     */
    private static function plain_name(string $name, context $context): string {
        $formatted = format_string($name, true, ['context' => $context]);
        $text = html_to_text($formatted, 0, false);
        return trim(preg_replace('/\R+/u', ' ', $text) ?? $text);
    }

    /**
     * @param array<int,stdClass> $group Квитанции группы по возрастанию ID.
     * @return stdClass|null Первая ожидающая квитанция.
     */
    private static function first_pending(array $group): ?stdClass {
        return array_find($group, static fn(stdClass $receipt): bool => $receipt->status === 'pending');
    }

    /**
     * @param array<int,stdClass> $group Квитанции группы из основной базы.
     * @return bool Передачу хотя бы одной действительной попытки уже принял Moodle.
     */
    private static function accepted(array $group): bool {
        return array_any($group, static fn(stdClass $receipt): bool =>
            $receipt->status === 'handedoff' && (int) $receipt->notificationid > 0);
    }

    /**
     * @param stdClass $receipt Группа после попытки под тем же ограждением.
     * @param int $now Время наблюдаемого сбоя.
     */
    private static function resolve_failure(stdClass $receipt, int $now): void {
        global $DB;

        if ($DB->is_transaction_started()) {
            // Moodle Task API завершает оставшуюся транзакцию перед новым запуском.
            throw new RuntimeException('handoff_failed');
        }
        $DB->mark_tables_for_primary(notice::TABLE);
        $group = notice::group($receipt);
        if (self::accepted($group)) {
            notice::processor_failure($receipt, $now);
            mtrace("processor_failure {$receipt->id} $now");
            return;
        }
        $pending = self::first_pending($group);
        if ($pending !== null) {
            notice::retry($pending, $now);
            mtrace("handoff_failed {$receipt->id} $now");
        }
    }
}
