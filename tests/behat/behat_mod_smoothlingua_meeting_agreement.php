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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

declare(strict_types=1);

use Behat\Mink\Driver\BrowserKitDriver;
use Behat\Mink\Element\NodeElement;

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Проверяет согласование встречи через выданные Moodle формы и страницы.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_meeting_agreement extends behat_base {
    /** @var string Контейнер текущего предложения. */
    private const CURRENT = '[data-meeting-current]';

    /** @var string Запрос отмены, вложенный в текущее предложение или историю. */
    private const CANCELLATION = '[data-meeting-cancellation]';

    /** @var DateTimeImmutable|null Начало суток UTC для относительных дат этого сценария. */
    private ?DateTimeImmutable $utcday = null;

    /** @var array<string,array{url:string,fields:array<string,string>,session:string}> Исходные формы сценария. */
    private array $forms = [];

    /** @var array<string,int> Версии, прочитанные с действительной карточки. */
    private array $proposals = [];

    /** @var array<string,int> Запросы отмены, прочитанные с открытой карточки. */
    private array $cancellations = [];

    /** @var array<string,string> Отображённые ответы и их моменты до замены предложения. */
    private array $votes = [];

    /** @var array<string,string> ID событий, выданных штатным календарём. */
    private array $events = [];

    /**
     * @When /^I fill the meeting interval (-?\d+) days from today at "(\d{2}):(\d{2})" for (\d+) minutes$/
     * @param string $days Смещение от начала суток UTC.
     * @param string $hour Локальный час в профиле UTC.
     * @param string $minute Локальная минута.
     * @param string $duration Длительность в минутах.
     */
    public function fill_interval(string $days, string $hour, string $minute, string $duration): void {
        $date = $this->day((int) $days);
        $fields = [
            'year' => $date->format('Y'),
            'month' => $date->format('n'),
            'day' => $date->format('j'),
            'hour' => (string) (int) $hour,
            'minute' => (string) (int) $minute,
            'durationmins' => $duration,
        ];
        foreach ($fields as $name => $value) {
            $this->execute('behat_forms::i_set_the_field_to', [$name, $value]);
        }
    }

    /**
     * @When /^I confirm the meeting action "([^"]+)"$/
     * @param string $label Видимая подпись ссылки и кнопки подтверждения.
     */
    public function confirm_action(string $label): void {
        $this->find('link', $label)->click();
        $form = $this->find('css', '#smoothlingua-meeting-action form.mform');
        $this->find('button', $label, false, $form)->press();
        $this->find('css', '#smoothlingua-meeting-notice');
    }

    /**
     * @Given /^the meeting fixture learners "([^"]+)" confirm the time at "([^"]+)"$/
     * @param string $learners Логины тех, кто ещё не ответил, через запятую.
     * @param string $name Адрес созданной в браузере встречи.
     */
    public function confirm_fixture_time(string $learners, string $name): void {
        foreach (explode(',', $learners) as $username) {
            $this->execute('behat_auth::i_log_in_as', [$username]);
            $this->execute('behat_mod_smoothlingua_meeting_access::visit_address', [$name]);
            $this->confirm_action('Accept time');
            $this->execute('behat_auth::i_log_out');
        }
    }

    /**
     * @When /^I open the join form for meeting "([^"]+)"$/
     * @param string $name Имя адреса ранее созданной встречи.
     */
    public function open_join_form(string $name): void {
        $this->execute('behat_mod_smoothlingua_meeting_access::open_join_candidate', [$name]);
        $this->find('button', get_string('meetingaction_attach', 'mod_smoothlingua'));
    }

    /**
     * @When /^I retain the meeting form as "([^"]+)"$/
     * @param string $name Имя формы в сценарии.
     */
    public function retain_form(string $name): void {
        $form = $this->find('css', 'form.mform', false, $this->find('css', '[role="main"]'));
        $driver = $this->getSession()->getDriver();
        if ($driver instanceof BrowserKitDriver) {
            $button = $driver->getClient()->getCrawler()->filter('[role="main"] form.mform [name="submitbutton"]');
            $browserform = $button->form();
            $url = $browserform->getUri();
            $fields = $browserform->getPhpValues();
        } else {
            [$url, $fields] = $this->getSession()->evaluateScript(<<<'JS'
                (() => {
                    const form = document.querySelector('[role="main"] form.mform');
                    const button = form.querySelector('[name="submitbutton"]');
                    const action = new URL(form.getAttribute('action'), document.baseURI).href;
                    return [action, Object.fromEntries(new FormData(form, button))];
                })()
                JS);
        }
        $this->check_captured_form($form, $url, $fields);
        $this->forms[$name] = ['url' => $url, 'fields' => $fields, 'session' => $this->getMink()->getDefaultSessionName()];
    }

    /**
     * Останавливает сценарий, если сохранённая форма не соответствует настоящему POST Moodle.
     *
     * @param NodeElement $form Форма страницы.
     * @param string $url Штатный адрес формы.
     * @param array<string,string> Успешные элементы формы.
     */
    private function check_captured_form(NodeElement $form, string $url, array $fields): void {
        if (strtolower($form->getAttribute('method') ?? '') !== 'post'
                || !str_ends_with(parse_url($url, PHP_URL_PATH) ?? '', '/mod/smoothlingua/meeting.php')
                || !isset($fields['sesskey'], $fields['operationkey'], $fields['action'], $fields['submitbutton'])) {
            throw new RuntimeException('The visible form did not issue a complete Moodle meeting POST.');
        }
    }

    /**
     * @When /^I submit the retained meeting form "([^"]+)"$/
     * @param string $name Имя исходной формы.
     */
    public function submit_retained(string $name): void {
        $this->submit_snapshot($name);
    }

    /**
     * @When /^I submit the retained meeting form "([^"]+)" without its session key and Moodle rejects it$/
     * @param string $name Имя исходной формы.
     */
    public function submit_without_session_key(string $name): void {
        $session = $this->getSession();
        $return = $session->getCurrentUrl();
        try {
            $this->submit_snapshot($name, 'sesskey');
            $error = $session->getPage()->find('css', '[data-rel="fatalerror"] .errormessage');
            if ($error?->getText() !== get_string('invalidsesskey', 'error')) {
                throw new RuntimeException('Moodle did not report a session verification error for the retained form.');
            }
        } finally {
            $session->visit($return);
        }
    }

    /**
     * @Then /^submitting retained meeting form "([^"]+)" should deny access(?: without revealing "([^"]+)")?$/
     * @param string $name Имя исходной формы.
     * @param string $private Закрытые фрагменты через вертикальную черту.
     */
    public function submit_denied(string $name, string $private = ''): void {
        $session = $this->getSession();
        try {
            $this->submit_snapshot($name);
            $access = behat_context_helper::get('behat_mod_smoothlingua_meeting_access');
            $access->denial_text(get_string('meetingunavailable', 'mod_smoothlingua'));
            if ($private !== '') {
                $access->omit_markup($private);
            }
        } finally {
            $session->visit($this->locate_path('/my/'));
        }
    }

    /**
     * @When /^I submit the retained meeting form "([^"]+)" with duration changed to (\d+) minutes$/
     * @param string $name Имя исходной формы.
     * @param string $minutes Другая длительность для контрольного конфликта.
     */
    public function submit_changed_duration(string $name, string $minutes): void {
        $this->submit_snapshot($name, 'durationmins', $minutes);
    }

    /**
     * Отправляет исходную форму в исходном сеансе через обычную браузерную навигацию.
     *
     * @param string $name Имя исходной формы.
     * @param string|null $field Проверяемое изменение одного поля.
     * @param string|null $value Новое значение или исключение поля.
     */
    private function submit_snapshot(string $name, ?string $field = null, ?string $value = null): void {
        ['url' => $url, 'fields' => $fields, 'session' => $session] = $this->forms[$name];
        if ($session !== $this->getMink()->getDefaultSessionName()) {
            throw new RuntimeException('A retained form must be submitted in its original Moodle browser session.');
        }
        if ($field !== null) {
            if ($value === null) {
                unset($fields[$field]);
            } else {
                $fields[$field] = $value;
            }
        }
        $driver = $this->getSession()->getDriver();
        if ($driver instanceof BrowserKitDriver) {
            $driver->getClient()->request('POST', $url, $fields);
            return;
        }
        $this->submit_webdriver_form($url, $fields);
    }

    /**
     * Передаёт выданные поля обратно тому же маршруту, сохраняя cookies WebDriver.
     *
     * @param string $url Штатный адрес исходной формы.
     * @param array<string,string> Поля исходной формы.
     */
    private function submit_webdriver_form(string $url, array $fields): void {
        $payload = json_encode([$url, $fields], JSON_THROW_ON_ERROR | JSON_HEX_TAG);
        $this->getSession()->executeScript(<<<JS
            (() => {
                const [url, fields] = $payload;
                const form = document.createElement('form');
                form.action = url;
                form.method = 'post';
                for (const [name, value] of Object.entries(fields)) {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = name;
                    input.value = value;
                    form.append(input);
                }
                document.body.append(form);
                HTMLFormElement.prototype.submit.call(form);
            })()
            JS);
    }

    /**
     * @When /^I remember the current meeting proposal as "([^"]+)"$/
     * @param string $name Имя версии из браузера.
     */
    public function remember_proposal(string $name): void {
        $this->proposals[$name] = $this->current_proposal_id();
    }

    /**
     * @Then /^the current meeting proposal should (match|differ from) "([^"]+)"$/
     * @param string $relation Вид сравнения.
     * @param string $name Имя версии.
     */
    public function compare_proposal(string $relation, string $name): void {
        if (($this->current_proposal_id() === $this->proposals[$name]) !== ($relation === 'match')) {
            throw new RuntimeException("The current proposal should $relation the saved $name proposal.");
        }
    }

    /**
     * @Then /^the current meeting interval should be (-?\d+) days from today at "(\d{2}):(\d{2})" for (\d+) minutes$/
     * @param string $days Смещение начала в сутках UTC.
     * @param string $hour Ожидаемый локальный час.
     * @param string $minute Ожидаемая минута.
     * @param string $duration Длительность в минутах.
     */
    public function current_interval(string $days, string $hour, string $minute, string $duration): void {
        $start = $this->day((int) $days)->setTime((int) $hour, (int) $minute)->getTimestamp();
        $end = $start + (int) $duration * MINSECS;
        $expected = get_string('meetinginterval', 'mod_smoothlingua', (object) [
            'start' => userdate($start, '', 'UTC') . ' ' . date_format_string($start, '%z', 'UTC'),
            'end' => userdate($end, '', 'UTC') . ' ' . date_format_string($end, '%z', 'UTC'),
            'minutes' => $duration,
        ]);
        $label = behat_context_helper::escape(get_string('meetingtime', 'mod_smoothlingua'));
        $current = $this->find('xpath', "//*[@data-meeting-current]/dl/dt[normalize-space(.)=$label]/following-sibling::dd[1]");
        if ($current->getText() !== $expected . ' · UTC') {
            throw new RuntimeException('The meeting does not display the expected UTC start, end, duration, and endpoint offsets.');
        }
    }

    /**
     * @Then /^the current meeting should show (\d+) links named "([^"]+)"$/
     * @param string $count Ожидаемое число ссылок.
     * @param string $label Точная подпись учебной ссылки.
     */
    public function count_current_links(string $count, string $label): void {
        $links = $this->find('css', self::CURRENT)->findAll('css', 'a[href]');
        $matched = array_filter($links, static fn(NodeElement $link): bool => $link->getText() === $label);
        if (count($matched) !== (int) $count) {
            throw new RuntimeException("Expected $count current meeting links named $label.");
        }
    }

    /**
     * @Then /^the current meeting should offer no agreement commands$/
     */
    public function no_agreement_commands(): void {
        $main = $this->find('css', '[role="main"]');
        if ($main->find('css', 'a[href*="intent="], form.mform [name="operationkey"]') !== null) {
            throw new RuntimeException('The historical meeting still offers a command or command form.');
        }
    }

    /**
     * @When /^I remember the current meeting cancellation as "([^"]+)"$/
     * @param string $name Имя запроса из браузера.
     */
    public function remember_cancellation(string $name): void {
        $this->cancellations[$name] = $this->current_cancellation_id();
    }

    /**
     * @Then /^the current meeting cancellation should match "([^"]+)"$/
     * @param string $name Имя запроса из браузера.
     */
    public function compare_cancellation(string $name): void {
        if ($this->current_cancellation_id() !== $this->cancellations[$name]) {
            throw new RuntimeException("The current cancellation request changed after saving $name.");
        }
    }

    /**
     * Читает ID активного запроса отмены на карточке.
     *
     * @return int ID запроса, показанного участнику.
     */
    private function current_cancellation_id(): int {
        $id = (int) $this->find('css', self::CURRENT . ' ' . self::CANCELLATION)->getAttribute('data-cancellation-id');
        if ($id < 1) {
            throw new RuntimeException('The meeting detail did not identify its active cancellation request.');
        }
        return $id;
    }

    /**
     * @When /^I remember the history vote text for proposal "([^"]+)"$/
     * @param string $name Имя сохранённой версии предложения.
     */
    public function remember_vote_text(string $name): void {
        $this->votes[$name] = $this->history_proposal($name)->find('xpath', './ul[1]')->getText();
    }

    /**
     * @Then /^the history vote text for proposal "([^"]+)" should be unchanged$/
     * @param string $name Имя сохранённой версии предложения.
     */
    public function compare_vote_text(string $name): void {
        if ($this->history_proposal($name)->find('xpath', './ul[1]')->getText() !== $this->votes[$name]) {
            throw new RuntimeException("The historical responses or their acceptance times changed on $name.");
        }
    }

    /**
     * @Then /^the meeting history should contain (\d+) proposals$/
     * @param string $count Число версий в отданной истории.
     */
    public function count_proposals(string $count): void {
        $entries = $this->getSession()->getPage()->findAll('css', '[data-meeting-history] article[id^="meeting-proposal-"]');
        if (count($entries) !== (int) $count) {
            throw new RuntimeException("Expected $count proposal versions in the meeting history.");
        }
    }

    /**
     * @Then /^current (time|cancellation) votes should be accepted by "([^"]*)" and pending for "([^"]*)"$/
     * @param string $kind Вид голосования.
     * @param string $accepted Имена принявших через вертикальную черту.
     * @param string $pending Имена ожидающих через вертикальную черту.
     */
    public function current_votes(string $kind, string $accepted, string $pending): void {
        $scope = $this->find('css', self::CURRENT);
        if ($kind === 'cancellation') {
            $scope = $this->find('css', self::CANCELLATION, false, $scope);
        }
        $this->assert_votes($scope, $accepted, $pending);
    }

    /**
     * @Then /^history "([^"]+)" (time|cancellation) votes should be accepted by "([^"]*)" and pending for "([^"]*)"$/
     * @param string $name Имя наблюдавшейся версии предложения.
     * @param string $kind Вид голосования.
     * @param string $accepted Имена принявших через вертикальную черту.
     * @param string $pending Имена ожидающих через вертикальную черту.
     */
    public function history_votes(string $name, string $kind, string $accepted, string $pending): void {
        $scope = $this->history_proposal($name);
        if ($kind === 'cancellation') {
            $scope = $this->find('css', self::CANCELLATION, false, $scope);
        }
        $this->assert_votes($scope, $accepted, $pending);
    }

    /**
     * Проверяет полный снимок голосов и наличие отметок времени у принявших.
     *
     * @param NodeElement $scope Текущее предложение, историческая версия или запрос отмены.
     * @param string $accepted Согласившиеся.
     * @param string $pending Ожидаемые.
     */
    private function assert_votes(NodeElement $scope, string $accepted, string $pending): void {
        $responses = $scope->findAll('xpath', './ul[1]/li');
        $waiting = get_string('meetingresponsepending', 'mod_smoothlingua');
        $acceptedprefix = trim(get_string('meetingacceptedat', 'mod_smoothlingua', ''));
        $actualaccepted = [];
        $actualpending = [];
        foreach ($responses as $response) {
            $parts = explode(' — ', preg_replace('/\s+/u', ' ', trim($response->getText())), 2);
            $status = $parts[1] ?? '';
            if ($status === $waiting) {
                $actualpending[] = $parts[0];
            } else if (str_starts_with($status, "$acceptedprefix ") && preg_match('/\d/u', $status)) {
                $actualaccepted[] = $parts[0];
            } else {
                throw new RuntimeException('A rendered response lacks its state or acceptance time.');
            }
        }
        $this->assert_people($actualaccepted, $accepted);
        $this->assert_people($actualpending, $pending);
    }

    /**
     * Сравнивает полные списки, включая отсутствие лишних ответов.
     *
     * @param list<string> $actual Отображённые имена.
     * @param string $expected Имена в сценарии.
     */
    private function assert_people(array $actual, string $expected): void {
        $names = $expected === '' ? [] : explode('|', $expected);
        sort($actual);
        sort($names);
        if ($actual !== $names) {
            throw new RuntimeException('Unexpected set of meeting respondents. Expected ' . implode(', ', $names) . '.');
        }
    }

    /**
     * @Then /^history proposal "([^"]+)" should show "([^"]+)"$/
     * @param string $name Имя зарегистрированной версии.
     * @param string $text Ожидаемый факт.
     */
    public function history_text(string $name, string $text): void {
        if (!str_contains($this->history_proposal($name)->getText(), $text)) {
            throw new RuntimeException("The history for $name did not show $text.");
        }
    }

    /**
     * @Then /^history proposal "([^"]+)" should link to proposal "([^"]+)"$/
     * @param string $first Имя старой версии.
     * @param string $next Имя следующей версии.
     */
    public function history_successor(string $first, string $next): void {
        $target = '#meeting-proposal-' . $this->proposals[$next];
        foreach ($this->history_proposal($first)->findAll('css', 'a[href]') as $link) {
            if (str_ends_with($link->getAttribute('href'), $target)) {
                return;
            }
        }
        throw new RuntimeException("The history for $first has no link to $next.");
    }

    /**
     * Читает ID текущей версии из основного блока карточки.
     *
     * @return int Выданный ID предложения.
     */
    private function current_proposal_id(): int {
        $id = (int) $this->find('css', self::CURRENT)->getAttribute('data-proposal-id');
        if ($id < 1) {
            throw new RuntimeException('The detail page did not identify its current proposal.');
        }
        return $id;
    }

    /**
     * Находит нужную версию в видимой истории.
     *
     * @param string $name Имя наблюдавшейся версии.
     * @return NodeElement Историческая запись.
     */
    private function history_proposal(string $name): NodeElement {
        return $this->find('css', '[data-meeting-history] article#meeting-proposal-' . $this->proposals[$name]);
    }

    /**
     * @When /^I open the Moodle calendar day (-?\d+) days from today$/
     * @param string $days Смещение от даты UTC.
     */
    public function open_calendar_day(string $days): void {
        $time = $this->day((int) $days)->setTime(12, 0)->getTimestamp();
        $url = new moodle_url('/calendar/view.php', ['view' => 'day', 'time' => $time]);
        $this->getSession()->visit($url->out(false));
    }

    /**
     * @Then /^the calendar day should show (\d+) SmoothLingua meeting events$/
     * @param string $expected Число личных записей в штатном календаре.
     */
    public function count_calendar_meetings(string $expected): void {
        if (count($this->calendar_events()) !== (int) $expected) {
            throw new RuntimeException("Expected $expected SmoothLingua meeting entries in the Moodle calendar day.");
        }
    }

    /**
     * @When /^I remember the only SmoothLingua calendar event as "([^"]+)"$/
     * @param string $name Имя календарной записи.
     */
    public function remember_calendar_event(string $name): void {
        $this->events[$name] = $this->only_calendar_event_id();
    }

    /**
     * @Then /^the only SmoothLingua calendar event should match "([^"]+)"$/
     * @param string $name Имя ранее показанной записи.
     */
    public function compare_calendar_event(string $name): void {
        if ($this->only_calendar_event_id() !== $this->events[$name]) {
            throw new RuntimeException('The original personal event was replaced.');
        }
    }

    /**
     * Получает элементы личной проекции на странице штатного календаря.
     *
     * @return list<NodeElement> События компонента в открытом дне.
     */
    private function calendar_events(): array {
        $calendar = $this->find('css', '[data-view="day"][data-region="day"]');
        return $calendar->findAll('css', '[data-event-id][data-event-component="mod_smoothlingua"]');
    }

    /**
     * Читает идентификатор единственной записи в HTML дня.
     *
     * @return string ID календарной записи.
     */
    private function only_calendar_event_id(): string {
        $events = $this->calendar_events();
        if (count($events) !== 1) {
            throw new RuntimeException('Expected a single SmoothLingua entry in the Moodle calendar day.');
        }
        return reset($events)->getAttribute('data-event-id');
    }

    /**
     * @When /^I move the meeting start at "([^"]+)" into the past before reconciliation$/
     * @param string $name Сохранённый адрес встречи, созданной обычными командами.
     */
    public function age_meeting(string $name): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/calendar/lib.php');
        $this->execute('behat_mod_smoothlingua_meeting_access::visit_address', [$name]);
        parse_str(parse_url($this->getSession()->getCurrentUrl(), PHP_URL_QUERY) ?? '', $query);
        $meeting = $DB->get_record('smoothlingua_meet', ['id' => (int) $query['meetingid']], '*', MUST_EXIST);
        $proposal = $DB->get_record('smoothlingua_meetproposal', ['id' => $meeting->proposalid], '*', MUST_EXIST);
        $start = $this->day(-1)->setTime(12, 0)->getTimestamp();
        $difference = (int) $proposal->timestart - $start;
        if ($difference <= 0) {
            throw new RuntimeException('The expiry fixture needs an initially future proposal.');
        }
        $transaction = $DB->start_delegated_transaction();
        $this->age_proposal($proposal, $start, $difference);
        foreach ($DB->get_records('smoothlingua_meetcal', ['meetingid' => $meeting->id]) as $projection) {
            $event = calendar_event::load((int) $projection->eventid);
            if (!$event->update((object) ['timestart' => $start, 'timesort' => null], false)) {
                throw new RuntimeException('Calendar API did not move the pre-existing test event.');
            }
        }
        $transaction->allow_commit();
    }

    /**
     * Переносит исходные факты времени, сохраняя их порядок и нерешённые статусы.
     *
     * @param stdClass $proposal Ранее сохранённое предложение.
     * @param int $start Начало интервала в прошлом.
     * @param int $difference Смещение всех сохранённых моментов в прошлое.
     */
    private function age_proposal(stdClass $proposal, int $start, int $difference): void {
        global $DB;
        $proposal->timestart = $start;
        $this->shift_times($proposal, ['timecreated', 'timeconfirmed', 'timeclosed'], $difference);
        $DB->update_record('smoothlingua_meetproposal', $proposal);
        $this->age_responses('smoothlingua_meetaccept', 'proposalid', (int) $proposal->id, $difference);
        foreach ($DB->get_records('smoothlingua_meetcancel', ['proposalid' => $proposal->id]) as $request) {
            $this->shift_times($request, ['timecreated', 'timeclosed'], $difference);
            $DB->update_record('smoothlingua_meetcancel', $request);
            $this->age_responses('smoothlingua_meetcaccept', 'cancelid', (int) $request->id, $difference);
        }
    }

    /**
     * Сдвигает фактические ответы, сохраняя NULL для участников без ответа.
     *
     * @param string $table Таблица ответов.
     * @param string $key Поле родительского ID.
     * @param int $id Версия предложения или отмены.
     * @param int $difference Смещение момента ответа.
     */
    private function age_responses(string $table, string $key, int $id, int $difference): void {
        global $DB;
        $DB->execute(
            "UPDATE {{$table}} SET timeaccepted = timeaccepted - :difference WHERE $key = :id AND timeaccepted IS NOT NULL",
            ['difference' => $difference, 'id' => $id],
        );
    }

    /**
     * Сохраняет исходную последовательность событий и отсутствие момента закрытия.
     *
     * @param stdClass $record Запись фикстуры.
     * @param list<string> $fields Поля времени.
     * @param int $difference Смещение.
     */
    private function shift_times(stdClass $record, array $fields, int $difference): void {
        foreach ($fields as $field) {
            if ($record->{$field} !== null) {
                $record->{$field} = (int) $record->{$field} - $difference;
            }
        }
    }

    /**
     * @When /^I open the Moodle site log for learner "([^"]+)"$/
     * @param string $username Логин автора проверяемых запросов.
     */
    public function open_site_log(string $username): void {
        global $DB;
        $userid = $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $url = new moodle_url('/report/log/index.php', ['user' => $userid, 'chooselog' => 1]);
        $this->getSession()->visit($url->out(false));
    }

    /**
     * @Then /^a Moodle meeting rejection log row should show "([^"]+)" without action URLs or invitation copy$/
     * @param string $reason Ожидаемая безопасная локализованная причина.
     */
    public function audit_rejection(string $reason): void {
        $title = get_string('meetingeventactionfailed', 'mod_smoothlingua');
        $rows = $this->find('css', '[role="main"]')->findAll('css', 'table tbody tr');
        foreach ($rows as $row) {
            $text = $row->getText();
            if (!str_contains($text, $title) || !str_contains($text, $reason) || !str_contains($text, 'Action rejected')) {
                continue;
            }
            $html = html_entity_decode($row->getHtml(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $actionurl = preg_match('~[?&](?:intent|recipientid|operationkey|sesskey)=~i', $html);
            if ($actionurl || str_contains($text, 'Meeting time proposed')
                    || str_contains($text, 'The previous meeting time is no longer valid.')) {
                throw new RuntimeException('The Moodle audit row exposed a command link or invitation copy.');
            }
            return;
        }
        throw new RuntimeException("The Moodle log did not show a rejected meeting action for $reason.");
    }

    /**
     * Возвращает сутки относительно первого ввода в этом сценарии.
     *
     * @param int $days Количество суток до или после текущей даты.
     * @return DateTimeImmutable Начало выбранных суток UTC.
     */
    private function day(int $days): DateTimeImmutable {
        $this->utcday ??= new DateTimeImmutable('today', new DateTimeZone('UTC'));
        return $this->utcday->modify(sprintf('%+d days', $days));
    }
}
