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

use Behat\Mink\Element\NodeElement;
use message_popup\api as popup_api;

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Проверяет использование штатного календаря, русского и английского интерфейсов и уведомлений Moodle.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_meeting_moodle extends behat_base {
    /** @var string Штатная область календаря для модального и дневного отображения. */
    private const EVENT = '.modal.show [data-region="summary-modal-container"], '
        . '[data-type="event"][data-event-component="mod_smoothlingua"]';

    /** @var array<string,array{id:string,time:string}> Видимые идентификаторы и время календарных событий. */
    private array $events = [];

    /** @var string|null Выданный адрес формы из пользовательского уведомления. */
    private ?string $invitation = null;

    /**
     * Открывает месяц Moodle, содержащий день встречи в тестовом поясе UTC.
     *
     * @param string $days Число дней до даты встречи.
     * @When /^I open the Moodle calendar month (\d+) days from today$/
     */
    public function open_month(string $days): void {
        $date = (new DateTimeImmutable('today UTC'))->modify("+$days days")->setTime(12, 0);
        $url = new moodle_url('/calendar/view.php', ['view' => 'month', 'time' => $date->getTimestamp()]);
        $this->getSession()->visit($url->out(false));
    }

    /**
     * Запоминает ID и время события из штатной карточки Moodle.
     *
     * @param string $title Название события календаря.
     * @param string $name Имя снимка в сценарии.
     * @When /^I remember the Moodle calendar event "([^"]+)" as "([^"]+)"$/
     */
    public function remember_event(string $title, string $name): void {
        $this->events[$name] = $this->event_snapshot($title);
    }

    /**
     * Проверяет прежний ID события и время после смены прав или привязок.
     *
     * @param string $title Название события календаря.
     * @param string $name Имя сохранённого снимка.
     * @Then /^the Moodle calendar event "([^"]+)" should match "([^"]+)"$/
     */
    public function same_event(string $title, string $name): void {
        if ($this->event_snapshot($title) !== $this->events[$name]) {
            throw new RuntimeException('The Moodle event ID or its calendar time changed.');
        }
    }

    /**
     * Считает только прямые учебные ссылки из описания одного события.
     *
     * @param string $expected Ожидаемое число ссылок на разные уроки.
     * @Then /^the Moodle calendar event should have (\d+) lesson links$/
     */
    public function count_lesson_links(string $expected): void {
        $lessonpath = (new moodle_url('/mod/smoothlingua/view.php'))->get_path();
        $links = array_filter(
            $this->event_body()->findAll('css', 'a[href]'),
            static fn(NodeElement $link): bool => parse_url($link->getAttribute('href'), PHP_URL_PATH) === $lessonpath,
        );
        if (count($links) !== (int) $expected) {
            throw new RuntimeException("Expected $expected direct lesson links in the Moodle event.");
        }
    }

    /**
     * Сверяет подпись и адрес ссылки из события по фактическому CM курса.
     *
     * @param string $label Локализованная подпись ссылки.
     * @param string $lesson Название опубликованного урока.
     * @param string $course Краткое имя курса.
     * @Then /^the Moodle calendar should show "([^"]+)" opening lesson "([^"]+)" in "([^"]+)"$/
     */
    public function calendar_lesson_link(string $label, string $lesson, string $course): void {
        $expected = $this->lesson_url($lesson, $course);
        $link = $this->event_body()->findLink($label);
        if ($link === null || !$expected->compare(new moodle_url($link->getAttribute('href')))) {
            throw new RuntimeException("The Moodle event did not offer the direct link to $lesson.");
        }
    }

    /**
     * Сверяет адрес урока после активации ссылки в браузере.
     *
     * @param string $lesson Название опубликованного урока.
     * @param string $course Краткое имя курса.
     * @Then /^the Moodle calendar lesson address should open lesson "([^"]+)" in "([^"]+)"$/
     */
    public function opened_lesson(string $lesson, string $course): void {
        $expected = $this->lesson_url($lesson, $course);
        if (!$expected->compare(new moodle_url($this->getSession()->getCurrentUrl()))) {
            throw new RuntimeException("The browser did not reach the direct player address for $lesson.");
        }
    }

    /**
     * Читает штатный список уведомлений текущей браузерной сессии.
     *
     * @param string $expected Ожидаемое число записей.
     * @param string $subject Тема уведомления.
     * @Then /^Moodle should show (\d+) notifications with subject "([^"]+)"$/
     */
    public function notification_count(string $expected, string $subject): void {
        $this->execute('behat_message_popup::i_open_the_notification_popover');
        $list = '#nav-notification-popover-container [data-region="all-notifications"]';
        $this->spin(
            fn(): bool => $this->getSession()->getPage()->find('css', $list)?->getAttribute('aria-busy') === 'false',
            timeout: 12,
            exception: new RuntimeException('The Moodle notifications did not finish loading.'),
        );
        $notifications = $this->getSession()->getPage()->findAll('css', $list . ' .notification-message');
        $matching = array_filter($notifications, static fn(NodeElement $item): bool => $item->getText() === $subject);
        if (count($matching) !== (int) $expected) {
            throw new RuntimeException("Expected $expected Moodle notifications with subject '$subject'.");
        }
    }

    /**
     * Извлекает действительную ссылку из сохранённого plain text, переданного Moodle Message API.
     *
     * @param string $subject Тема переданного уведомления.
     * @param string $username Имя его получателя.
     * @When /^I remember the plain text acceptance link in "([^"]+)" for "([^"]+)"$/
     */
    public function remember_invitation(string $subject, string $username): void {
        global $DB;

        $userid = (int) $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $notifications = array_values(array_filter(
            popup_api::get_popup_notifications($userid),
            static fn(stdClass $item): bool => $item->component === 'mod_smoothlingua'
                && $item->eventtype === 'meetingnotification' && $item->subject === $subject,
        ));
        if (count($notifications) !== 1 || (int) $notifications[0]->fullmessageformat !== (int) FORMAT_PLAIN) {
            throw new RuntimeException('Moodle did not receive exactly one plain text invitation for the recipient.');
        }
        $label = preg_quote(get_string('meetingaction_accept_time', 'mod_smoothlingua'), '~');
        if (preg_match("~^$label\\R(https?://[^\\s]+)$~m", $notifications[0]->fullmessage, $found) !== 1) {
            throw new RuntimeException('The delivered plain text did not contain an acceptance URL.');
        }
        $url = new moodle_url($found[1]);
        $params = $url->params();
        $expected = new moodle_url('/mod/smoothlingua/meeting.php', $params);
        if (!$url->compare($expected) || ($params['intent'] ?? null) !== 'accept_time'
                || (int) ($params['recipientid'] ?? 0) !== $userid
                || (int) ($params['meetingid'] ?? 0) < 1 || (int) ($params['proposalid'] ?? 0) < 1
                || array_diff(array_keys($params), ['intent', 'recipientid', 'meetingid', 'proposalid']) !== []) {
            throw new RuntimeException('The invitation URL did not specify the expected Moodle recipient and meeting action.');
        }
        $this->invitation = $found[1];
    }

    /**
     * Открывает сохранённую ссылку без изменения параметров.
     *
     * @When /^I open the saved meeting notification link$/
     */
    public function open_invitation(): void {
        if ($this->invitation === null) {
            throw new RuntimeException('No delivered Moodle invitation was saved.');
        }
        $this->getSession()->visit($this->invitation);
    }

    /**
     * Проверяет отказ по сохранённой ссылке уведомления и возвращает браузер на допустимую страницу.
     *
     * @Then /^the saved meeting notification link should deny access to the current user$/
     */
    public function denied_invitation(): void {
        $session = $this->getSession();
        $before = $session->getCurrentUrl();
        try {
            $this->open_invitation();
            $access = behat_context_helper::get('behat_mod_smoothlingua_meeting_access');
            $access->denial_text(get_string('meetingunavailable', 'mod_smoothlingua'));
            $access->omit_markup('Boris Moss|Cedar pair|Field task|12:45 PM');
        } finally {
            $session->visit($before);
        }
    }

    /**
     * Заполняет видимые локальные компоненты для даты перехода часов в Берлине.
     *
     * @param string $month Март или октябрь.
     * @When /^I enter the Berlin meeting time on the last Sunday of "(March|October)" next year$/
     */
    public function enter_berlin_time(string $month): void {
        foreach ($this->berlin_fields($month) as $label => $value) {
            $this->execute('behat_forms::i_set_the_field_to', [$label, $value]);
        }
    }

    /**
     * Сверяет сохранённый ввод после ошибки проверки даты или смещения.
     *
     * @param string $month Март или октябрь.
     * @Then /^the Berlin meeting form should retain the last Sunday of "(March|October)" next year$/
     */
    public function retained_berlin_time(string $month): void {
        foreach ($this->berlin_fields($month) as $label => $value) {
            $this->execute('behat_forms::the_field_matches_value', [$label, $value]);
        }
    }

    /**
     * Сверяет оба видимых варианта смещения и отсутствие предвыбранного значения.
     *
     * @param string $first Первая подпись смещения.
     * @param string $second Вторая подпись смещения.
     * @Then /^the meeting offset choices should be "([^"]+)" and "([^"]+)"$/
     */
    public function offset_choices(string $first, string $second): void {
        $field = $this->find('css', 'select[name="offsetseconds"]');
        $options = $field->findAll('css', 'option[value]:not([value=""])');
        $labels = array_map(static fn(NodeElement $option): string => $option->getText(), $options);
        sort($labels);
        $expected = [$first, $second];
        sort($expected);
        if ($field->getValue() !== '' || $labels !== $expected) {
            throw new RuntimeException('The local time form did not require a choice between the two UTC offsets.');
        }
    }

    /**
     * Сверяет отображение согласуемого времени и пояса зрителя.
     *
     * @param string $start Отображаемое начало.
     * @param string $end Отображаемое окончание.
     * @param string $zone Название часового пояса.
     * @Then /^the current meeting time should show "([^"]+)" to "([^"]+)" in "([^"]+)"$/
     */
    public function local_interval(string $start, string $end, string $zone): void {
        $interval = $this->find('xpath', '//*[@data-meeting-current]/dl/dt[normalize-space(.)="Meeting time"]/following-sibling::dd[1]');
        $suffix = '· ' . $zone;
        $text = preg_replace('/\s+/u', ' ', $interval->getText());
        if (!preg_match('~' . preg_quote($start, '~') . '.*' . preg_quote($end, '~') . '~i', $text)
                || !str_ends_with($text, $suffix)) {
            throw new RuntimeException("The meeting did not show the expected local interval in $zone.");
        }
    }

    /**
     * Проверяет доступное имя активного поля, ссылки или кнопки.
     *
     * @param string $name Ожидаемая подпись.
     * @Then /^the focused meeting control should be named "([^"]+)"$/
     */
    public function focused_control_name(string $name): void {
        $this->spin(
            fn(): bool => $this->getSession()->evaluateScript(<<<'JS'
                (() => {
                    const control = document.activeElement;
                    const ids = control.getAttribute('aria-labelledby')?.trim().split(/\s+/) || [];
                    const normalize = text => text.trim().replace(/\s+/g, ' ');
                    const labels = nodes => nodes.map(node => node?.textContent || '').join(' ');
                    return normalize(labels(ids.map(id => document.getElementById(id))) ||
                        control.getAttribute('aria-label') || labels(Array.from(control.labels || [])) ||
                        (control.matches('input[type="submit"]') ? control.value : control.textContent));
                })()
                JS) === $name,
            timeout: 5,
            exception: new RuntimeException("The focused control was not named '$name'."),
        );
    }

    /**
     * Проверяет программную связь ошибки проверки с полем формы.
     *
     * @param string $field Имя поля формы.
     * @param string $message Видимый текст ошибки.
     * @Then /^the meeting field "([a-z]+)" should describe the error "([^"]+)"$/
     */
    public function field_error(string $field, string $message): void {
        $name = json_encode($field, JSON_THROW_ON_ERROR);
        $expected = json_encode($message, JSON_THROW_ON_ERROR);
        $linked = $this->getSession()->evaluateScript(<<<JS
            (() => {
                const field = document.querySelector('form.mform [name="' + $name + '"]');
                const ids = field?.getAttribute('aria-describedby')?.trim().split(/\s+/) || [];
                return ids.some(id => document.getElementById(id)?.textContent.trim() === $expected);
            })()
            JS);
        if ($linked !== true) {
            throw new RuntimeException('The meeting field did not reference the visible validation error.');
        }
    }

    /**
     * Проверяет реальный фокус после перенаправления и живую область объявления.
     *
     * @param string $message Текст результата команды.
     * @Then /^the meeting result "([^"]+)" should receive focus and be announced$/
     */
    public function announced_result(string $message): void {
        $expected = json_encode($message, JSON_THROW_ON_ERROR);
        $this->spin(
            fn(): bool => $this->getSession()->evaluateScript(<<<JS
                (() => {
                    const result = document.getElementById('smoothlingua-meeting-notice');
                    const live = result?.querySelector('[role="status"],[role="alert"]');
                    return !!live && live.textContent.includes($expected) &&
                        (document.activeElement === result || result.contains(document.activeElement));
                })()
                JS) === true,
            timeout: 5,
            exception: new RuntimeException('The command result did not receive focus with a live status or alert.'),
        );
    }

    /**
     * Проверяет отсутствие отсутствующих строк Moodle и подстановки другой локали в нужной области.
     *
     * @param string $selector CSS-селектор области.
     * @param string $fallback Подпись неактивного языка.
     * @Then /^the Moodle meeting region "([^"]+)" should omit untranslated strings and "([^"]+)"$/
     */
    public function localized_region(string $selector, string $fallback): void {
        $text = $this->find('css', $selector)->getText();
        if (str_contains($text, $fallback) || preg_match('/\[\[[a-zA-Z0-9_:,-]+\]\]/', $text) === 1) {
            throw new RuntimeException('The rendered Moodle meeting region contained a missing or fallback string.');
        }
    }

    /**
     * Получает видимую карточку календаря.
     *
     * @return NodeElement Карточка из дня календаря или окна просмотра месяца.
     */
    private function event_body(): NodeElement {
        return $this->find('css', self::EVENT);
    }

    /**
     * Читает ID и время из общей проекции карточки Core.
     *
     * @param string $title Ожидаемое название события.
     * @return array{id:string,time:string}
     */
    private function event_snapshot(string $title): array {
        $body = $this->event_body();
        $id = $body->getAttribute('data-event-id');
        $time = $body->find('xpath', '(.//div[contains(concat(" ", normalize-space(@class), " "), " col-11 ")])[1]');
        if ($body->getAttribute('data-event-title') !== $title || $id === null || !ctype_digit($id) || $time === null) {
            throw new RuntimeException('The visible calendar event is missing its title, event ID or time.');
        }
        return ['id' => $id, 'time' => $time->getText()];
    }

    /**
     * Находит штатный прямой адрес опубликованного урока.
     *
     * @param string $lesson Название урока.
     * @param string $shortname Краткое имя курса.
     * @return moodle_url Точный URL размещения урока.
     */
    private function lesson_url(string $lesson, string $shortname): moodle_url {
        global $DB;

        $courseid = (int) $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        $instanceid = (int) $DB->get_field('smoothlingua', 'id', ['course' => $courseid, 'name' => $lesson], MUST_EXIST);
        $cm = get_coursemodule_from_instance('smoothlingua', $instanceid, $courseid, false, MUST_EXIST);
        return new moodle_url('/mod/smoothlingua/view.php', ['id' => $cm->id]);
    }

    /**
     * Рассчитывает учебную дату последнего воскресенья без изменения серверных часов.
     *
     * @param string $month Месяц сезонного перевода часов на английском.
     * @return array<string,string> Локальные строки формы с исходным вводом ученика.
     */
    private function berlin_fields(string $month): array {
        $zone = new DateTimeZone('Europe/Berlin');
        $year = (int) (new DateTimeImmutable('today', $zone))->format('Y') + 1;
        $date = new DateTimeImmutable("last Sunday of $month $year", $zone);
        return [
            'Local year' => $date->format('Y'),
            'Local month' => $date->format('n'),
            'Local day' => $date->format('j'),
            'Local hour (24-hour clock)' => '2',
            'Local minute' => '30',
            'Duration in minutes' => '45',
        ];
    }
}
