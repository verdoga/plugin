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

namespace mod_smoothlingua\output;

use core\context\course;
use core\context\system;
use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use core\output\notification;
use core\url;
use core_date as date;
use DateTimeImmutable;
use DateTimeZone;
use mod_smoothlingua\event\meeting_action_failed;
use mod_smoothlingua\form\meeting_command;
use mod_smoothlingua\local\meeting\local_time;
use mod_smoothlingua\local\preference\profile;
use stdClass;

/**
 * Общие границы отображения страниц планировщика встреч.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_page {
    /** @var string Компонент локализации. */
    public const string COMPONENT = 'mod_smoothlingua';

    /** @var string Канонический маршрут планировщика. */
    public const string PATH = '/mod/smoothlingua/meeting.php';

    /**
     * Проверяет точно представимый положительный идентификатор.
     *
     * @param array $source Поля GET или POST.
     * @param string $name Имя поля.
     * @param bool $required Должно ли поле присутствовать.
     * @return int|null Проверенное значение либо отсутствие.
     */
    public static function number(array $source, string $name, bool $required = false): ?int {
        if (!$required && !array_key_exists($name, $source)) {
            return null;
        }
        $value = $source[$name] ?? null;
        if (!is_string($value) || !preg_match('/\A[1-9][0-9]*\z/D', $value)
                || (string) clean_param($value, PARAM_INT) !== $value) {
            throw new invalid_parameter_exception();
        }
        return (int) $value;
    }

    /**
     * Готовит приватную страницу курса с общей точкой входа в навигации.
     *
     * @param stdClass $course Допущенный курс.
     * @param url $url Канонический адрес.
     * @param string $title Локализованный заголовок.
     * @param bool $islist Используется ли сама страница списка.
     */
    public static function configure(stdClass $course, url $url, string $title, bool $islist = false): void {
        global $PAGE;

        $context = course::instance($course->id);
        $PAGE->set_url($url);
        $PAGE->set_pagelayout('incourse');
        $PAGE->set_cacheable(false);
        $PAGE->set_secondary_active_tab('smoothlingua_meetings');
        $PAGE->set_title($title);
        $PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
        $listtitle = get_string('meetings', self::COMPONENT);
        $PAGE->navbar->add($listtitle, $islist ? null : new url('/mod/smoothlingua/meetings.php', ['id' => $course->id]));
        if (!$islist) {
            $PAGE->navbar->add($title);
        }
        header('Cache-Control: private, no-store, max-age=0');
    }

    /**
     * Отказывает единым сообщением и сохраняет безопасный результат чтения в журнале.
     *
     * @param string $action Проверенное обозначение действия.
     */
    public static function unavailable(string $action = 'read'): never {
        self::rejected($action, 'denied', 'denied');
        throw self::unavailable_error();
    }

    /**
     * Создаёт одинаковый отказ с переходом на главную страницу Moodle.
     *
     * @return moodle_exception Ошибка для недоступного планирования или встречи.
     */
    public static function unavailable_error(): moodle_exception {
        return new moodle_exception('meetingunavailable', self::COMPONENT, (new url('/'))->out(false));
    }

    /**
     * Регистрирует отклонение на HTTP-границе без пользовательских данных источника.
     *
     * @param string $action Код действия.
     * @param string $outcome Класс результата.
     * @param string $reason Безопасная причина журнала.
     */
    public static function rejected(string $action, string $outcome, string $reason): void {
        meeting_action_failed::create([
            'context' => system::instance(),
            'other' => compact('action', 'outcome', 'reason'),
        ])->trigger();
    }

    /**
     * Готовит форму команды на основе серверного допуска или формы повторной отправки.
     *
     * @param string $action Действие.
     * @param array $ids Проверенные поля маршрута.
     * @param int $now Время вывода.
     * @param string|null $operationkey Квитанция повторной формы.
     * @param array $interval Сохранённые компоненты местного времени.
     * @param list<int> $offsets Возможные смещения.
     * @param bool $redisplay Повторное отображение после предметной ошибки.
     * @return meeting_command Форма Moodle.
     */
    public static function form(
        string $action,
        array $ids,
        int $now,
        ?string $operationkey = null,
        array $interval = [],
        array $offsets = [],
        bool $redisplay = false,
    ): meeting_command {
        global $USER;

        $data = ['action' => $action, 'ids' => $ids, 'operationkey' => $operationkey ?? bin2hex(random_bytes(16))];
        if (meeting_command::has_interval($action)) {
            $zone = date::get_user_timezone_object();
            if ($interval === [] && $operationkey === null && !$redisplay) {
                $preferences = profile::get_meeting((int) $USER->id);
                $interval = self::initial_interval($now, $zone, $preferences);
                if ($preferences['startminute'] !== null || $preferences['durationmins'] !== null) {
                    $offsets = local_time::resolve($interval, $zone, $now)['offsets'];
                }
            }
            $data += [
                'interval' => $interval + ['timezoneid' => $zone->getName()],
                'timezone' => empty($interval['timezoneid']) ? $zone->getName() : $interval['timezoneid'],
                'offsets' => $offsets,
            ];
        }
        // При повторной выдаче ввод уже нормализован, старый POST не загружается в новую форму.
        return new meeting_command(new url(self::PATH), $data, 'post', '', null, true, $redisplay ? ['display' => 1] : null);
    }

    /**
     * Совмещает местную дату стартовой формы с личными часами и длительностью.
     *
     * @param int $now Серверный момент открытия формы.
     * @param DateTimeZone $zone Эффективный часовой пояс пользователя.
     * @param array{startminute:?int,durationmins:?int} $preferences Личные значения.
     * @return array{year:int,month:int,day:int,hour:int,minute:int,durationmins:int,timezoneid:string}
     */
    private static function initial_interval(int $now, DateTimeZone $zone, array $preferences): array {
        $date = (new DateTimeImmutable('@' . ($now + HOURSECS)))->setTimezone($zone);
        $startminute = $preferences['startminute'];
        // Сохраняем компоненты местных часов буквально, в том числе внутри разрыва DST.
        return [
            'year' => (int) $date->format('Y'),
            'month' => (int) $date->format('n'),
            'day' => (int) $date->format('j'),
            'hour' => $startminute === null ? (int) $date->format('G') : intdiv($startminute, 60),
            'minute' => $startminute === null ? (int) $date->format('i') : $startminute % 60,
            'durationmins' => $preferences['durationmins'] ?? 30,
            'timezoneid' => $zone->getName(),
        ];
    }

    /**
     * Показывает страницу с формой Moodle и локализованной обратной связью.
     *
     * @param string $template Шаблон модуля.
     * @param string $heading Заголовок страницы.
     * @param array $data Контекст шаблона.
     * @param meeting_command|null $form Форма выбранного действия.
     * @param array|null $message Сообщение с типом Moodle.
     */
    public static function render(
        string $template,
        string $heading,
        array $data,
        ?meeting_command $form = null,
        ?array $message = null,
    ): void {
        global $OUTPUT, $PAGE;

        if ($message !== null) {
            $PAGE->set_focuscontrol('smoothlingua-meeting-notice');
        } else if ($template === 'meeting_detail' && $form !== null) {
            $PAGE->set_focuscontrol('smoothlingua-meeting-action');
        }
        if ($template === 'meeting_detail' && $form !== null) {
            $data['formhtml'] = $form->render();
            $form = null;
        }
        echo $OUTPUT->header();
        echo $OUTPUT->heading(s($heading));
        if ($message !== null) {
            $type = $message['type'] ?? notification::NOTIFY_WARNING;
            $notification = $OUTPUT->notification(s($message['text']), $type, false);
            echo \html_writer::div($notification, '', ['id' => 'smoothlingua-meeting-notice', 'tabindex' => '-1']);
        }
        echo $OUTPUT->render_from_template(self::COMPONENT . '/' . $template, $data);
        if ($form !== null) {
            $form->display();
        }
        echo $OUTPUT->footer();
    }

    /**
     * Сохраняет уведомление до канонической страницы ровно для текущей сессии и адреса.
     *
     * @param url $url Канонический адрес.
     * @param string $text Локализованное сообщение.
     * @param string $type Тип штатного уведомления.
     */
    public static function redirect(url $url, string $text, string $type = notification::NOTIFY_SUCCESS): never {
        global $SESSION, $USER;
        $SESSION->smoothlingua_meeting_notice = [
            'userid' => (int) $USER->id, 'url' => $url->out(false), 'text' => $text, 'type' => $type,
        ];
        redirect($url);
    }

    /**
     * Получает и удаляет сообщение только на соответствующей странице.
     *
     * @param url $url Канонический адрес.
     * @return array|null Сообщение или его отсутствие.
     */
    public static function flash(url $url): ?array {
        global $SESSION, $USER;
        $message = $SESSION->smoothlingua_meeting_notice ?? null;
        if ($message === null || $message['userid'] !== (int) $USER->id || $message['url'] !== $url->out(false)) {
            return null;
        }
        unset($SESSION->smoothlingua_meeting_notice);
        return $message;
    }
}
