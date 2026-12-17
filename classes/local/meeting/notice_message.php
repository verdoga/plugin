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

namespace mod_smoothlingua\local\meeting;

use core\message\message;
use core\url as moodle_url;
use core_date;
use core_user;
use stdClass;

/**
 * Форматирует уведомление о встрече в языке и часовом поясе адресата.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class notice_message {
    /** @var string Компонент сообщений, настроек и языковых строк. */
    public const string COMPONENT = 'mod_smoothlingua';

    /** @var string Имя провайдера в db/messages.php. */
    public const string PROVIDER = 'meetingnotification';

    /**
     * Собирает объект штатного Message API только из проверенных данных.
     *
     * @param stdClass $recipient Пользователь Moodle.
     * @param int $courseid Курс встречи.
     * @param string $language Проверенный язык уведомления.
     * @param string $kind Код предметного перехода из квитанции.
     * @param string $state Эффективное состояние времени.
     * @param array{timestart:int,durationmins:int,reason?:string} $interval Интервал в UTC и причина создания версии.
     * @param moodle_url $details Проверенный URL деталей встречи.
     * @param array<string,moodle_url> $actions Доступные формы по URL.
     * @return message Уведомление для отправки через Moodle.
     */
    public static function compose(
        stdClass $recipient,
        int $courseid,
        string $language,
        string $kind,
        string $state,
        array $interval,
        moodle_url $details,
        array $actions,
    ): message {
        $notification = new message();
        $notification->component = self::COMPONENT;
        $notification->name = self::PROVIDER;
        $notification->courseid = $courseid;
        $notification->userfrom = core_user::get_noreply_user();
        $notification->userto = $recipient;
        $notification->notification = 1;
        $notification->subject = self::label('meetingnoticesubject_' . $kind, $language);
        $notification->smallmessage = $notification->subject;
        $notification->contexturl = $details->out(false);
        $notification->contexturlname = self::label('meetingdetails', $language);
        $notification->fullmessageformat = FORMAT_PLAIN;
        $notification->fullmessagehtml = '';
        $notification->fullmessage = self::body(
            $kind, $state, $language, $interval, core_date::get_user_timezone($recipient), $details, $actions,
        );
        return $notification;
    }

    /**
     * Собирает текст из статуса, интервала и разрешённых ссылок.
     *
     * @param string $kind Код перехода.
     * @param string $state Эффективное состояние времени.
     * @param string $language Язык уведомления.
     * @param array $interval Интервал встречи.
     * @param string $timezone Эффективный часовой пояс получателя.
     * @param moodle_url $details URL деталей встречи.
     * @param array<string,moodle_url> $actions Доступные адресату формы.
     * @return string Текст уведомления в формате plain text.
     */
    private static function body(
        string $kind,
        string $state,
        string $language,
        array $interval,
        string $timezone,
        moodle_url $details,
        array $actions,
    ): string {
        $lines = [self::label('meetingnoticesubject_' . $kind, $language)];
        $explanation = match ($kind) {
            'replacement' => ($interval['reason'] ?? '') === 'reproposed' ? 'reproposed' : 'replacement',
            'membership' => $state === 'proposal_expired' ? 'membershipexpired' : ($state === 'confirmed' ? null : 'membership'),
            default => null,
        };
        if ($explanation !== null) {
            $lines[] = self::label('meetingnoticebody_' . $explanation, $language);
        }
        $lines[] = self::label('meetingstate_' . $state, $language);
        $lines[] = self::interval($interval, $timezone, $language);
        $lines[] = self::label('meetingdetails', $language) . "\n" . $details->out(false);
        foreach ($actions as $action => $url) {
            $lines[] = self::label('meetingaction_' . $action, $language) . "\n" . $url->out(false);
        }
        return implode("\n\n", $lines);
    }

    /**
     * Сочетает локальные начало и конец с длительностью в минутах.
     *
     * @param array{timestart:int,durationmins:int,reason?:string} $interval Интервал в UTC.
     * @param string $timezone Штатный часовой пояс Moodle.
     * @param string $language Язык уведомления.
     * @return string Интервал с числовыми смещениями каждого конца.
     */
    private static function interval(array $interval, string $timezone, string $language): string {
        $format = self::label('meetingnoticedatetimeformat', $language);
        $start = $interval['timestart'];
        $end = $start + $interval['durationmins'] * MINSECS;
        return self::label('meetingnoticeinterval', $language, (object) [
            'start' => date_format_string($start, $format, $timezone),
            'end' => date_format_string($end, $format, $timezone),
            'timezone' => $timezone,
            'minutes' => $interval['durationmins'],
        ]);
    }

    /**
     * Читает строку выбранного языка без изменения языка cron.
     *
     * @param string $key Языковой идентификатор.
     * @param string $language Язык уведомления.
     * @param stdClass|null $data Значения подстановок.
     * @return string Локализованная строка уведомления.
     */
    private static function label(string $key, string $language, ?stdClass $data = null): string {
        return get_string_manager()->get_string($key, self::COMPONENT, $data, $language);
    }
}
