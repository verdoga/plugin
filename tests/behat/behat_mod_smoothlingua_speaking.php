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

use Behat\Gherkin\Node\PyStringNode;
use Behat\Mink\Driver\BrowserKitDriver;
use Behat\Mink\Element\NodeElement;
use Behat\Mink\Session;
use Facebook\WebDriver\WebDriverBy;
use OAndreyev\Mink\Driver\WebDriver;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\HttpClient\HttpClient;

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Проверяет текстовую речевую практику через Moodle и открытые страницы чата.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_speaking extends behat_base {
    /** @var string Область чата. */
    private const CHAT = '[data-speaking-chat]';

    /** @var string Область сохранённой переписки. */
    private const HISTORY = '[data-speaking-history]';

    /** @var string Запись переписки. */
    private const MESSAGE = '[data-speaking-message]';

    /** @var string Строка курсового списка. */
    private const LISTROW = '[data-speaking-list-row]';

    /** @var array<string,string> Адреса из открытых чатов или курсового списка. */
    private array $urls = [];

    /** @var array<string,string> Дескрипторы браузерных вкладок. */
    private array $windows = [];

    /** @var string|null Исходный сеанс Mink. */
    private ?string $primary = null;

    /** @var list<string> Имена отдельных зарегистрированных сеансов. */
    private array $secondary = [];

    /** @var array<string,string> Начальные ноды по фактически показанным ветвям. */
    private array $sources = [];

    /** @var array<string,float> Начало загрузки документов по дескриптору вкладки. */
    private array $documents = [];

    /** @var float Положение прокрутки при последнем наблюдении. */
    private float $scrollposition = 0;

    /** @var float Начало следующего наблюдаемого опроса. */
    private float $pollstart = 0;

    /** @var array<string,list<string>> Позиции учащихся в проходах. */
    private array $positions = [];

    /** @var array<string,string> Логины, определённые по реально назначенным ветвям. */
    private array $learners = [];

    /** @var string Контрольная запись выше границы старой страницы истории. */
    private string $anchortext = '';

    /** @var float Положение контрольной записи относительно области просмотра. */
    private float $anchorposition = 0;

    /**
     * Останавливает сценарий при нарушении наблюдаемого условия.
     *
     * @param bool $condition Наблюдаемое условие.
     * @param string $message Описание ожидаемого результата.
     */
    private function check(bool $condition, string $message): void {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    /**
     * Находит единственный видимый элемент.
     *
     * @param string $selector CSS-селектор.
     * @return NodeElement Видимый элемент.
     */
    private function one(string $selector): NodeElement {
        $elements = $this->visible($this->getSession()->getPage()->findAll('css', $selector));
        $this->check(count($elements) === 1, "Expected exactly one visible element for $selector.");
        return reset($elements);
    }

    /**
     * Исключает скрытые узлы в браузере и обычном HTML-сеансе.
     *
     * @param list<NodeElement> $elements Найденные узлы.
     * @return list<NodeElement> Видимые узлы.
     */
    private function visible(array $elements): array {
        if ($this->running_javascript()) {
            return array_values(array_filter($elements, static fn(NodeElement $element): bool => $element->isVisible()));
        }
        return array_values(array_filter(
            $elements,
            static fn(NodeElement $element): bool => $element->find('xpath', 'ancestor-or-self::*[@hidden]') === null,
        ));
    }

    /**
     * Находит ссылки чатов внутри обычной строки плеера.
     *
     * @param string $source Авторский ID ноды.
     * @param string $group Название состава при наличии нескольких строк.
     * @return list<NodeElement> Видимые ссылки.
     */
    private function player_links(string $source, string $group = ''): array {
        $scope = '[data-sl-node-source="' . $source . '"]';
        $page = $this->getSession()->getPage();
        $links = $this->visible($page->findAll(
            'xpath',
            "//a[contains(@href, '/mod/smoothlingua/speaking.php?')][ancestor::*[@data-sl-node-source][1]"
                . "[@data-sl-node-source='$source']]",
        ));
        $assignmentids = [];
        if ($group !== '') {
            $rows = $this->visible($page->findAll('css', $scope . ' [data-sl-assignment-row]'));
            foreach ($rows as $row) {
                if ($row->findLink($group)?->getText() === $group) {
                    $assignmentids[] = $row->getAttribute('data-assignment-id');
                }
            }
        }
        $path = (new moodle_url('/mod/smoothlingua/speaking.php'))->get_path();
        return array_values(array_filter($links, function (NodeElement $link) use ($path, $group, $assignmentids): bool {
            $href = $link->getAttribute('href');
            if (parse_url($href, PHP_URL_PATH) !== $path) {
                return false;
            }
            $assignmentid = $this->address($href)['assignmentid'] ?? null;
            return $group === '' || ($assignmentid !== null && in_array($assignmentid, $assignmentids, true));
        }));
    }

    /**
     * Проверяет новый Moodle tab и переходит в него.
     *
     * @param NodeElement $link Живая ссылка плеера.
     */
    private function follow_player_link(NodeElement $link): void {
        $this->check($link->getAttribute('target') === '_blank', 'The player link does not declare a new tab.');
        $rel = preg_split('/\s+/', trim($link->getAttribute('rel') ?? ''));
        $this->check(in_array('noopener', $rel, true), 'The player link does not isolate the new tab.');
        if (!$this->running_javascript()) {
            $link->click();
            return;
        }
        $browser = $this->getSession()->getDriver()->getWebDriver();
        $this->windows['player'] = $browser->getWindowHandle();
        $existing = $browser->getWindowHandles();
        $link->click();
        $this->spin(
            fn(): bool => count(array_diff($browser->getWindowHandles(), $existing)) === 1,
            timeout: 10,
            exception: new RuntimeException('The speaking link did not open a separate tab.'),
        );
        $handles = array_diff($browser->getWindowHandles(), $existing);
        $browser->switchTo()->window(reset($handles));
        $loaded = self::CHAT . ', [data-rel="fatalerror"]';
        $this->spin(
            fn(): bool => $this->getSession()->getPage()->find('css', $loaded) !== null,
            timeout: 10,
            exception: new RuntimeException('The Moodle speaking tab opened without a chat.'),
        );
        $this->look_for_exceptions();
    }

    /**
     * @When /^I open the player speaking chat for "([a-z0-9-]+)"(?: in "([^"]+)")?$/
     * @param string $source Авторский ID ноды.
     * @param string $group Название состава, когда оно нужно для выбора строки.
     */
    public function open_player_chat(string $source, string $group = ''): void {
        $context = $group === '' ? $source : "$source in $group";
        $this->spin(
            fn(): bool => count($this->player_links($source, $group)) === 1,
            timeout: 10,
            exception: new RuntimeException("Expected one player speaking link for $context."),
        );
        $this->follow_player_link($this->player_links($source, $group)[0]);
    }

    /**
     * Сверяет полную локализованную подпись видимой ссылки на чат.
     *
     * @param string $source Авторский ID ноды.
     * @param string $expected Ожидаемая подпись с именем собеседника.
     * @Then /^the player speaking link for "([a-z0-9-]+)" should be named exactly "([^"]+)"$/
     */
    public function player_chat_label(string $source, string $expected): void {
        $labels = array_map(static fn(NodeElement $link): string => $link->getText(), $this->player_links($source));
        $this->check(
            $labels === [$expected],
            "Expected one player speaking link for $source named '$expected': " . implode(', ', $labels),
        );
    }

    /**
     * @When /^I return to the speaking player tab$/
     */
    public function return_player(): void {
        $browser = $this->getSession()->getDriver()->getWebDriver();
        $this->check(in_array($this->windows['player'], $browser->getWindowHandles(), true), 'The lesson tab closed.');
        $browser->switchTo()->window($this->windows['player']);
        $this->check(str_ends_with(parse_url($this->getSession()->getCurrentUrl(), PHP_URL_PATH), '/view.php'),
            'Expected the original Moodle activity tab.');
    }

    /**
     * @When /^I remember the speaking tab as "([^"]+)"$/
     * @param string $name Название вкладки в сценарии.
     */
    public function remember_tab(string $name): void {
        $this->windows[$name] = $this->getSession()->getDriver()->getWebDriver()->getWindowHandle();
    }

    /**
     * @When /^I switch to the speaking tab "([^"]+)"$/
     * @param string $name Название вкладки в сценарии.
     */
    public function switch_tab(string $name): void {
        $this->getSession()->getDriver()->getWebDriver()->switchTo()->window($this->windows[$name]);
    }

    /**
     * Разбирает устойчивый адрес с сохранением имён параметров.
     *
     * @param string $url Адрес чата.
     * @return array<string,string> Параметры и путь.
     */
    private function address(string $url): array {
        $parts = parse_url($url);
        $path = $parts['path'] ?? '';
        $this->check(str_ends_with($path, '/mod/smoothlingua/speaking.php'), 'Expected the Moodle speaking page.');
        parse_str($parts['query'] ?? '', $query);
        $query['path'] = $path;
        ksort($query);
        return $query;
    }

    /**
     * @Then /^the speaking page should show "([^"]+)" as (?:an|a) (empty personal|empty joint|saved personal|saved joint) chat$/
     * @param string $title Заголовок задания.
     * @param string $kind Вид чата.
     */
    public function chat_page(string $title, string $kind): void {
        $this->one('#page');
        $heading = $this->one(self::CHAT . ' h1');
        $this->check($heading->getText() === $title, "Expected the Moodle speaking heading for $title.");
        $address = $this->address($this->getSession()->getCurrentUrl());
        $keys = ['cmid', 'nodeid'];
        if (str_ends_with($kind, 'joint')) {
            $keys[] = 'assignmentid';
        } else {
            $this->check(!isset($address['assignmentid']), 'The personal chat has an assignment.');
        }
        if (str_starts_with($kind, 'saved')) {
            $keys[] = 'chatid';
        } else {
            $this->check(!isset($address['chatid']), 'The empty speaking URL already has a chat ID.');
            $this->message_count('0');
        }
        foreach ($keys as $key) {
            $this->check(preg_match('/^[1-9][0-9]*$/D', $address[$key] ?? '') === 1, "Expected a positive $key.");
        }
    }

    /**
     * @When /^I remember the speaking address as "([^"]+)"$/
     * @param string $name Название сохранённой ссылки.
     */
    public function remember_url(string $name): void {
        $url = $this->getSession()->getCurrentUrl();
        $this->address($url);
        $this->urls[$name] = $url;
    }

    /**
     * @When /^I visit the remembered speaking address "([^"]+)"$/
     * @param string $name Название сохранённой ссылки.
     */
    public function visit_url(string $name): void {
        $this->getSession()->visit($this->urls[$name]);
    }

    /**
     * @Then /^the speaking address should match "([^"]+)"$/
     * @param string $name Название сохранённой ссылки.
     */
    public function same_url(string $name): void {
        $this->spin(
            fn(): bool => $this->address($this->getSession()->getCurrentUrl()) === $this->address($this->urls[$name]),
            timeout: 12,
            exception: new RuntimeException("The speaking address did not match $name."),
        );
    }

    /**
     * @Then /^speaking addresses "([^"]+)" and "([^"]+)" should have (identical|different) "([^"]+)"$/
     * @param string $first Первая сохранённая ссылка.
     * @param string $second Вторая сохранённая ссылка.
     * @param string $comparison Ожидаемое совпадение.
     * @param string $keys Имена параметров через запятую.
     */
    public function compare_urls(string $first, string $second, string $comparison, string $keys): void {
        $left = $this->address($this->urls[$first]);
        $right = $this->address($this->urls[$second]);
        foreach (explode(',', $keys) as $key) {
            $same = ($left[$key] ?? null) === ($right[$key] ?? null);
            $this->check(isset($left[$key], $right[$key]) && $same === ($comparison === 'identical'),
                "Expected $comparison $key in speaking addresses $first and $second.");
        }
    }

    /**
     * @When /^I enter "([^"]*)" in the speaking message field$/
     * @param string $text Текст сообщения.
     */
    public function enter_text(string $text): void {
        $this->one(self::CHAT . ' [data-speaking-form="send"] textarea')->setValue($text);
    }

    /**
     * @When /^I send the speaking text "([^"]*)"$/
     * @param string $text Текст сообщения.
     */
    public function send_text(string $text): void {
        $this->enter_text($text);
        $this->press_action('Send');
        $this->see_message($text);
    }

    /**
     * @When /^I send this speaking text using the keyboard:$/
     * @param PyStringNode $text Точное многострочное сообщение.
     */
    public function send_keyboard(PyStringNode $text): void {
        $field = $this->one(self::CHAT . ' [data-speaking-form="send"] textarea');
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $field->click();
        $driver->getKeyboard()->sendKeys((string) $text);
        $this->await_action('Send', true);
        $button = $this->action('Send');
        $this->execute_js_on_node($button, '{{ELEMENT}}.focus();');
        $driver->getKeyboard()->sendKeys(behat_keys::ENTER);
    }

    /**
     * Возвращает видимую кнопку указанной формы.
     *
     * @param string $label Название действия.
     * @return NodeElement|null Кнопка при её наличии.
     */
    private function action(string $label): ?NodeElement {
        $formname = $label === 'Swap roles' ? 'swap' : strtolower($label);
        $form = $this->getSession()->getPage()->find('css', self::CHAT . ' [data-speaking-form="' . $formname . '"]');
        $button = $form?->findButton($label);
        if ($button === null || $this->visible([$button]) === []) {
            return null;
        }
        return $button;
    }

    /**
     * Ждёт готовности действия или её прекращения.
     *
     * @param string $label Название действия.
     * @param bool $enabled Ожидаемая доступность.
     */
    private function await_action(string $label, bool $enabled): void {
        $available = function () use ($label): bool {
            $button = $this->action($label);
            return $button !== null && $button->getAttribute('disabled') === null
                && $button->getAttribute('aria-disabled') !== 'true';
        };
        $this->spin(
            fn(): bool => $available() === $enabled,
            timeout: 12,
            exception: new RuntimeException("Unexpected availability for speaking action $label."),
        );
    }

    /**
     * @When /^I press speaking "(Send|Done|Redo|Swap roles)"$/
     * @param string $label Название действия.
     */
    public function press_action(string $label): void {
        $this->await_action($label, true);
        $this->action($label)->press();
    }

    /**
     * @Then /^speaking "(Send|Done|Redo|Swap roles)" should be (available|unavailable)$/
     * @param string $label Название действия.
     * @param string $state Ожидаемая доступность.
     */
    public function action_state(string $label, string $state): void {
        $this->await_action($label, $state === 'available');
    }

    /**
     * @Then /^the speaking history should have "(\d+)" entries$/
     * @param string $count Ожидаемое число видимых записей.
     */
    public function message_count(string $count): void {
        $this->check($this->getSession()->getPage()->find('css', self::HISTORY) !== null, 'The speaking history is missing.');
        $this->spin(
            fn(): bool => count($this->messages()) === (int) $count,
            timeout: 12,
            exception: new RuntimeException("Expected $count visible speaking entries."),
        );
    }

    /**
     * Возвращает видимые записи в порядке вывода.
     *
     * @return list<NodeElement> Записи переписки.
     */
    private function messages(): array {
        return $this->visible($this->getSession()->getPage()->findAll('css', self::HISTORY . ' ' . self::MESSAGE));
    }

    /**
     * @Then /^the speaking history should contain "([^"]+)" once$/
     * @param string $text Текст, видимый ровно в одном сообщении.
     */
    public function see_message(string $text): void {
        $this->check($this->getSession()->getPage()->find('css', self::HISTORY) !== null, 'The speaking history is missing.');
        $this->spin(
            fn(): bool => count($this->matching_messages($text)) === 1,
            timeout: 12,
            exception: new RuntimeException("Expected one speaking message with '$text'."),
        );
    }

    /**
     * @Then /^the speaking history should contain the exact message "([^"]+)" from "([^"]+)" once$/
     * @param string $text Точное содержимое текстовой записи.
     * @param string $author Имя автора в заголовке записи.
     */
    public function see_exact_message(string $text, string $author): void {
        $this->spin(function () use ($text, $author): bool {
            $matches = array_filter($this->messages(), function (NodeElement $message) use ($text, $author): bool {
                $heading = $message->find('css', 'h3');
                $body = $message->find('css', 'p');
                return $heading !== null && str_starts_with($heading->getText(), $author)
                    && $body !== null && $this->visible([$body]) !== [] && $body->getText() === $text;
            });
            return count($matches) === 1;
        }, timeout: 12, exception: new RuntimeException("Expected one visible speaking message exactly '$text' from '$author'."));
    }

    /**
     * Ищет текст только в видимой переписке.
     *
     * @param string $text Контрольный текст.
     * @return list<NodeElement> Подходящие записи.
     */
    private function matching_messages(string $text): array {
        return array_filter($this->messages(), static fn(NodeElement $message): bool => str_contains($message->getText(), $text));
    }

    /**
     * @Then /^the speaking history should omit "([^"]+)"$/
     * @param string $text Контрольный текст.
     */
    public function omit_message(string $text): void {
        $this->one(self::HISTORY);
        $this->check($this->matching_messages($text) === [], "The speaking history disclosed '$text'.");
    }

    /**
     * @Then /^the speaking history should show these texts once in order "([^"]+)"$/
     * @param string $sequence Контрольные тексты, разделённые вертикальной чертой.
     */
    public function ordered_texts(string $sequence): void {
        $position = -1;
        foreach (explode('|', $sequence) as $text) {
            $this->see_message($text);
            $current = array_key_first($this->matching_messages($text));
            $this->check($current > $position, "The speaking text '$text' is out of order.");
            $position = $current;
        }
    }

    /**
     * @Then /^the speaking status should show "([^"]+)"$/
     * @param string $text Подтверждение действия.
     */
    public function see_status(string $text): void {
        $selector = $this->running_javascript()
            ? self::CHAT . ' [data-speaking-status]'
            : '#user-notifications .alert-success[role="alert"]';
        $this->spin(function () use ($selector, $text): bool {
            $notices = $this->visible($this->getSession()->getPage()->findAll('css', $selector));
            return array_any($notices, static fn(NodeElement $notice): bool => str_contains($notice->getText(), $text));
        }, timeout: 12, exception: new RuntimeException("Expected speaking status '$text'."));
    }

    /**
     * @Then /^the speaking chat should show a text error$/
     */
    public function see_text_error(): void {
        $this->spin(
            fn(): bool => trim($this->one(self::CHAT . ' [data-speaking-errors]')->getText()) !== '',
            timeout: 12,
            exception: new RuntimeException('The rejected message did not produce a visible error.'),
        );
    }

    /**
     * @Then /^the speaking history should have "(\d+)" day headings and timed messages by "([^"]+)"$/
     * @param string $days Ожидаемое число дней.
     * @param string $authors Ожидаемые имена в порядке сообщений через вертикальную черту.
     */
    public function history_headings(string $days, string $authors): void {
        $history = $this->one(self::HISTORY);
        $this->check(count($this->visible($history->findAll('css', 'h2'))) === (int) $days, 'Unexpected day headings.');
        $messages = $this->messages();
        $names = explode('|', $authors);
        $this->check(count($names) === count($messages), 'Unexpected number of timed speaking messages.');
        foreach ($messages as $index => $message) {
            $heading = $this->visible($message->findAll('css', 'h3'));
            $name = $names[$index];
            $this->check(count($heading) === 1 && str_contains($heading[0]->getText(), $name)
                && preg_match('/\d{1,2}:\d{2}/u', $heading[0]->getText()) === 1,
                "Expected a timed h3 for $name.");
        }
    }

    /**
     * @Then /^the stored speaking text should be literal and multiline:$/
     * @param PyStringNode $expected Текст и точные переводы строк.
     */
    public function literal_text(PyStringNode $expected): void {
        $history = $this->one(self::HISTORY);
        $this->check($history->find('css', 'b') === null, 'The message became HTML markup.');
        $text = json_encode((string) $expected, JSON_THROW_ON_ERROR);
        $selector = json_encode(self::HISTORY . ' ' . self::MESSAGE, JSON_THROW_ON_ERROR);
        $matches = $this->getSession()->evaluateScript(
            "return [...document.querySelectorAll($selector)].some(message => message.innerText.includes($text));",
        );
        $this->check($matches === true, 'The saved message changed its literal text or the line break.');
    }

    /**
     * @When /^I open the speaking list in course "([^"]+)"$/
     * @param string $course Краткое имя курса Moodle.
     */
    public function open_course_list(string $course): void {
        $this->execute('behat_navigation::i_am_on_page_instance', [$course, 'course']);
        $this->execute('behat_navigation::i_navigate_to_in_current_page_administration', ['Speaking practice']);
        $path = parse_url($this->getSession()->getCurrentUrl(), PHP_URL_PATH);
        $this->check(str_ends_with($path, '/mod/smoothlingua/speakinglist.php'), 'The course link did not open the speaking list.');
        $this->one('[data-speaking-list]');
    }

    /**
     * @When /^I select the speaking list tab "(Current chats|Chat history|Common results)"$/
     * @param string $label Название представления.
     */
    public function list_tab(string $label): void {
        $link = $this->getSession()->getPage()->findLink($label);
        $this->check($link !== null, "Expected the speaking list tab '$label'.");
        $link->click();
        $this->one('[data-speaking-list]');
    }

    /**
     * Находит строки списка видимой работы по названию занятия и, когда он указан, составу.
     *
     * @param string $title Название задания.
     * @param string $group Название состава.
     * @return list<NodeElement> Подходящие строки.
     */
    private function list_rows(string $title, string $group): array {
        $rows = $this->visible($this->one('[data-speaking-list]')->findAll('css', self::LISTROW));
        return array_values(array_filter($rows, static fn(NodeElement $row): bool =>
            str_contains($row->getText(), $title) && str_contains($row->getText(), $group)));
    }

    /**
     * @Then /^the speaking list should (include|omit) "([^"]+)"(?: for "([^"]+)")?$/
     * @param string $state Ожидаемое наличие строки.
     * @param string $title Название задания.
     * @param string $group Название состава.
     */
    public function list_state(string $state, string $title, string $group = ''): void {
        $count = count($this->list_rows($title, $group));
        $this->check($count === ($state === 'include' ? 1 : 0), "Expected the speaking list to $state '$title' for '$group'.");
    }

    /**
     * @Then /^the speaking row for "([^"]+)" in "([^"]*)" should show "([^"]+)"$/
     * @param string $title Название задания.
     * @param string $group Название состава.
     * @param string $text Контрольная подпись.
     */
    public function list_text(string $title, string $group, string $text): void {
        $rows = $this->list_rows($title, $group);
        $this->check(count($rows) === 1 && str_contains($rows[0]->getText(), $text), "The row does not show '$text'.");
    }

    /**
     * @When /^I open the speaking list chat for "([^"]+)"(?: in "([^"]+)")?$/
     * @param string $title Название задания.
     * @param string $group Название состава.
     */
    public function open_list_chat(string $title, string $group = ''): void {
        $rows = $this->list_rows($title, $group);
        $this->check(count($rows) === 1, "Expected one row for '$title' in '$group'.");
        $links = $rows[0]->findAll('css', 'a[href*="/speaking.php?"]');
        $this->check(count($links) === 1, "Expected the saved chat link for '$title'.");
        $links[0]->click();
        $this->one(self::CHAT);
    }

    /**
     * @When /^I remember the only listed accepted speaking work as "([^"]+)"$/
     * @param string $name Название видимой ссылки на принятую попытку.
     */
    public function remember_accepted_work(string $name): void {
        $links = $this->accepted_work_links();
        $this->check(count($links) === 1, 'Expected exactly one link under My accepted work.');
        $this->urls[$name] = $links[0]->getAttribute('href');
    }

    /**
     * @When /^I open the listed accepted speaking work "([^"]+)"$/
     * @param string $name Название ранее увиденной ссылки.
     */
    public function open_accepted_work(string $name): void {
        $links = array_filter($this->accepted_work_links(), fn(NodeElement $link): bool =>
            $link->getAttribute('href') === $this->urls[$name]);
        $this->check(count($links) === 1, 'Expected the original accepted attempt to retain its history link.');
        reset($links)->click();
    }

    /**
     * @return list<NodeElement> Видимые ссылки личного списка принятых попыток на уроке.
     */
    private function accepted_work_links(): array {
        $history = $this->one('section[aria-labelledby$="-history"]');
        return $this->visible($history->findAll('css', 'a[href*="/workhistory.php?"]'));
    }

    /**
     * @Then /^the speaking address "([^"]+)" should deny access without revealing "([^"]+)"(?: (when Moodle hides the activity))?$/
     * @param string $name Название сохранённой ссылки.
     * @param string $private Контрольная закрытая строка.
     * @param string $hidden Признак отказа Moodle при скрытом элементе курса.
     */
    public function deny_url(string $name, string $private, string $hidden = ''): void {
        $session = $this->getSession();
        $return = $session->getCurrentUrl();
        try {
            $this->visit_url($name);
            $this->assert_denial($this->urls[$name], $private, $hidden === '' ? null : $return);
        } finally {
            $session->visit($return);
        }
    }

    /**
     * Проверяет отказ для запрошенного чата без перенаправления в другую переписку.
     *
     * @param string $url Проверяемый адрес.
     * @param string $private Контрольная закрытая строка.
     * @param string|null $listurl Список курса для проверки штатного перенаправления Moodle.
     */
    private function assert_denial(string $url, string $private, ?string $listurl = null): void {
        $session = $this->getSession();
        $page = $session->getPage();
        $this->check($page->find('css', self::CHAT) === null && !str_contains($page->getText(), $private),
            'The denied Moodle page disclosed a speaking chat.');
        if ($listurl !== null) {
            $courseid = (new moodle_url($listurl))->param('id');
            $expected = new moodle_url('/course/view.php', ['id' => $courseid]);
            $actual = new moodle_url($session->getCurrentUrl());
            $this->check($courseid !== null && $expected->compare($actual, URL_MATCH_PARAMS),
                'Moodle did not return the learner to the course containing the hidden activity.');
            $notice = $this->one('#user-notifications .alert-info[role="alert"]');
            $message = "Activity not available. You don't have access to this activity. "
                . 'If you think this is a mistake, contact your teacher or instructor.';
            $this->check(str_contains($notice->getText(), $message), 'Expected the Moodle hidden-activity notice.');
            return;
        }
        $this->check($this->address($session->getCurrentUrl()) === $this->address($url),
            'The denied Moodle page redirected to a different address.');
        $this->check($page->find('css', '.errormessage, [data-rel="fatalerror"]') !== null
            || str_contains($page->getText(), 'This assignment is unavailable to you.'),
            'Expected a Moodle access error for the speaking URL.');
    }

    /**
     * @Then /^the player speaking row for "([a-z0-9-]+)" should show "(Submitted|Submission pending)"$/
     * @param string $source Авторский ID ноды.
     * @param string $text Состояние личной сдачи.
     */
    public function player_status(string $source, string $text): void {
        $node = $this->one('[data-sl-node-source="' . $source . '"]');
        $this->check(str_contains($node->getText(), $text), "Expected '$text' in the speaking row.");
    }

    /**
     * @When /^I remember the speaking document$/
     */
    public function remember_document(): void {
        $browser = $this->getSession()->getDriver()->getWebDriver();
        $this->documents[$browser->getWindowHandle()] = $this->getSession()->evaluateScript('return performance.timeOrigin;');
    }

    /**
     * @Then /^the speaking document should still be mounted$/
     */
    public function same_document(): void {
        $browser = $this->getSession()->getDriver()->getWebDriver();
        $this->check($this->documents[$browser->getWindowHandle()] ===
            $this->getSession()->evaluateScript('return performance.timeOrigin;'), 'The speaking document reloaded.');
    }

    /**
     * @Then /^the speaking draft should still be "([^"]+)"$/
     * @param string $text Сохранённое значение для копирования.
     */
    public function draft_value(string $text): void {
        $field = $this->one(self::CHAT . ' textarea');
        $this->check($field->getValue() === $text, 'The speaking draft changed during a refresh.');
    }

    /**
     * @Then /^the read-only speaking draft should preserve "([^"]+)" and the reopened composer should be empty$/
     * @param string $text Сохранённое значение для копирования.
     */
    public function reopened_draft(string $text): void {
        $copy = $this->one(self::CHAT . ' [data-speaking-copy-area] textarea[readonly]:not([disabled])');
        $this->check($copy->getValue() === $text, 'The read-only speaking draft copy did not preserve the unsent text.');
        $composer = $this->one(self::CHAT . ' [data-speaking-form="send"] textarea:not([readonly]):not([disabled])');
        $this->check($composer->getValue() === '', 'Reopening the speaking composer restored the old draft to the input.');
    }

    /**
     * @Then /^the speaking chat should omit attachment, emoji and reaction actions$/
     */
    public function no_extra_actions(): void {
        $chat = $this->one(self::CHAT);
        $controls = $this->visible($chat->findAll('css', 'a, button, [role="button"], input[type="file"]'));
        foreach ($controls as $control) {
            $label = implode(' ', [$control->getText(), $control->getAttribute('title'), $control->getAttribute('aria-label')]);
            $this->check($control->getAttribute('type') !== 'file' && preg_match('/attach|emoji|reaction/i', $label) !== 1,
                'The speaking controls offered an attachment, an emoji picker or a reaction.');
        }
    }

    /**
     * @Then /^the speaking focus should remain useful$/
     */
    public function retained_focus(): void {
        $sensible = $this->getSession()->evaluateScript(<<<'JS'
            return (() => {
                const focused = document.activeElement;
                return focused.closest('[data-speaking-chat]') !== null
                    && !focused.matches(':disabled, [aria-disabled="true"]')
                    && focused.getClientRects().length > 0;
            })();
            JS);
        $this->check($sensible === true, 'Closing the composer lost keyboard focus from the speaking chat.');
    }

    /**
     * @Then /^the speaking chat should omit manual review controls$/
     */
    public function no_review(): void {
        $chat = $this->one(self::CHAT);
        $labels = preg_split('/\R/', $chat->getText());
        foreach ($labels as $label) {
            $this->check(preg_match('/\b(?:peer review|teacher review|reviewer|comments?)\b/i', $label) !== 1,
                'A manual review label appeared in speaking practice.');
        }
    }

    /**
     * Создаёт отдельный профиль браузера либо отдельную HTML-сессию Moodle.
     *
     * @param Session $current Активный сеанс.
     * @return Session Изолированный сеанс.
     */
    private function isolated_session(Session $current): Session {
        $driver = $current->getDriver();
        // Moodle регистрирует именованные селекторы на исходном сеансе при открытии набора.
        $selectors = clone $current->getSelectorsHandler();
        if ($driver instanceof BrowserKitDriver) {
            $client = new HttpBrowser(HttpClient::create());
            return new Session(new BrowserKitDriver($client, $this->getMinkParameter('base_url')), $selectors);
        }
        $this->check($driver instanceof WebDriver, 'Speaking live checks need Moodle WebDriver.');
        $capabilities = $driver->getDesiredCapabilities();
        $host = $driver->getWebDriver()->getCommandExecutor()->getAddressOfRemoteServer();
        return new Session(new WebDriver($capabilities->getBrowserName(), $capabilities->toArray(), $host), $selectors);
    }

    /**
     * @When /^I start a separate speaking session "([^"]+)" as "([^"]+)" for "([^"]+)"$/
     * @param string $name Пользовательское название браузерного сеанса.
     * @param string $username Логин Moodle.
     * @param string $fullname Имя в меню пользователя.
     */
    public function new_session(string $name, string $username, string $fullname): void {
        global $CFG;

        $mink = $this->getMink();
        $previous = $mink->getDefaultSessionName();
        $this->primary ??= $previous;
        $original = $this->getSession();
        $session = $this->isolated_session($original);
        $name = $this->session_name($name);
        $this->secondary[] = $name;
        $mink->registerSession($name, $session);
        $session->start();
        $mink->setDefaultSessionName($name);
        try {
            $this->execute('behat_auth::i_log_in_as', [$username]);
            $this->check_user($fullname);
            $cookie = 'MoodleSession' . $CFG->sessioncookie;
            $currentcookie = $session->getCookie($cookie);
            $this->check(is_string($currentcookie) && $currentcookie !== '' && $currentcookie !== $original->getCookie($cookie),
                'Expected independent Moodle session cookies.');
        } catch (Throwable $error) {
            $mink->setDefaultSessionName($previous);
            throw $error;
        }
    }

    /**
     * Закрывает вспомогательные сеансы после сценария.
     *
     * @AfterScenario @mod_smoothlingua_speaking
     */
    public function finish_secondary_sessions(): void {
        $mink = $this->getMink();
        foreach ($this->secondary as $name) {
            if ($mink->isSessionStarted($name)) {
                $mink->getSession($name)->stop();
            }
        }
        if ($this->primary !== null) {
            $mink->setDefaultSessionName($this->primary);
        }
    }

    /**
     * @When /^I switch to speaking session "([^"]+)" for "([^"]+)"$/
     * @param string $name Название сеанса.
     * @param string $fullname Имя Moodle.
     */
    public function switch_session(string $name, string $fullname): void {
        $this->getMink()->setDefaultSessionName($name === 'original' ? $this->primary : $this->session_name($name));
        $this->check_user($fullname);
    }

    /**
     * @param string $name Название сеанса в Gherkin.
     * @return string Отдельное имя в реестре Mink.
     */
    private function session_name(string $name): string {
        return 'smoothlingua-speaking-' . $name;
    }

    /**
     * Сверяет пользователя по меню, не читая сессию сервера.
     *
     * @param string $fullname Имя в Moodle.
     */
    private function check_user(string $fullname): void {
        $page = $this->getSession()->getPage();
        $menu = $page->find('css', '.usermenu');
        $first = explode(' ', $fullname)[0];
        $visibleuser = $this->running_javascript()
            ? $this->getSession()->evaluateScript("return document.querySelector('.usermenu .userfirstname')?.textContent.trim();")
            : $menu?->find('css', '.userfirstname')?->getText();
        $avatar = $menu?->find('css', '.avatar.current .userpicture');
        $accessible = ($avatar?->getAttribute('alt') ?? '') . ' ' . ($avatar?->getAttribute('title') ?? '');
        $this->check($visibleuser === $first || str_contains($accessible, $fullname), "Expected a Moodle session for $fullname.");
    }

    /**
     * @Given /^I install speaking composition "([^"]+)" in "(Pair|Group)" mode for "([^"]+)" in "([^"]+)" (with|without) rotation$/
     * @param string $groups Названия готовых групп Moodle.
     * @param string $mode Режим цели.
     * @param string $title Название цели.
     * @param string $course Краткое имя курса Moodle.
     * @param string $rotation Выбор обмена.
     */
    public function install_groups(string $groups, string $mode, string $title, string $course, string $rotation): void {
        $this->execute('behat_mod_smoothlingua_assignment_course::visit_assignments', ['speech', $course]);
        $this->execute('behat_forms::i_set_the_field_to', ["Select $title", '1']);
        if ($rotation === 'with') {
            $this->execute('behat_forms::i_set_the_field_to', ['Swap roles', '1']);
        }
        $this->execute('behat_mod_smoothlingua_assignment_course::preview_assignments', ['Replace groups', $mode, $groups]);
        $apply = $this->find('named_exact', ['button', 'Apply changes']);
        $this->ensure_node_is_visible($apply);
        $apply->press();
    }

    /**
     * @Given /^no groups are effective for "([^"]+)" in course "([^"]+)" through "(activity|course)"$/
     * @param string $lesson Урок Moodle.
     * @param string $course Краткое имя курса.
     * @param string $scope Источник эффективного режима.
     */
    public function nogroups(string $lesson, string $course, string $scope): void {
        global $CFG, $DB;

        if ($scope === 'activity') {
            $this->execute('behat_mod_smoothlingua_assignment_course::lesson_group_mode', [$lesson, 'No groups']);
            return;
        }
        require_once($CFG->dirroot . '/course/lib.php');
        $id = $DB->get_field('course', 'id', ['shortname' => $course], MUST_EXIST);
        update_course((object) ['id' => $id, 'groupmode' => NOGROUPS, 'groupmodeforce' => 1]);
    }

    /**
     * @When /^I choose the personal speaking branch "([^"]+)" if displayed$/
     * @param string $branch Название авторской ветви.
     */
    public function optional_branch(string $branch): void {
        $this->getSession()->getPage()->findButton($branch)?->press();
    }

    /**
     * @Then /^the player should show a waiting speaking assignment$/
     */
    public function waiting_assignment(): void {
        $node = $this->one('[data-sl-node-source="intro"]');
        $this->check(preg_match('/wait(?:ing)?/i', $node->getText()) === 1, 'Expected a speaking row waiting for a composition.');
        $this->check($this->player_links('intro') === [], 'The waiting learner received a speaking link.');
    }

    /**
     * @Then /^the speaking chat should be read-only$/
     */
    public function readonly_chat(): void {
        $this->one(self::HISTORY);
        foreach (['Send', 'Done', 'Redo', 'Swap roles'] as $action) {
            $this->await_action($action, false);
        }
        $field = $this->getSession()->getPage()->find('css', self::CHAT . ' [data-speaking-form="send"] textarea');
        $this->check($field === null || $this->visible([$field]) === [] || $field->getAttribute('disabled') !== null
            || $field->getAttribute('readonly') !== null, 'A read-only speaking history has an editable composer.');
    }

    /**
     * @When /^I focus the speaking message field$/
     */
    public function focus_composer(): void {
        $this->one(self::CHAT . ' [data-speaking-form="send"] textarea')->click();
    }

    /**
     * @Then /^the speaking message field should keep focus$/
     */
    public function composer_focus(): void {
        $this->check($this->getSession()->evaluateScript(
            <<<'JS'
            return document.activeElement.matches('[data-speaking-form="send"] textarea');
            JS,
        ) === true, 'The open speaking composer lost keyboard focus.');
    }

    /**
     * @When /^I remember the speaking scroll position$/
     */
    public function remember_scroll(): void {
        $this->scrollposition = $this->getSession()->evaluateScript('return window.scrollY;');
    }

    /**
     * @Then /^the speaking scroll position should be unchanged$/
     */
    public function stable_scroll(): void {
        $position = $this->getSession()->evaluateScript('return window.scrollY;');
        $this->check(abs($position - $this->scrollposition) <= 2, 'Live speaking history changed the scroll position.');
    }

    /**
     * @Then /^the speaking status should announce new messages$/
     */
    public function live_status(): void {
        $status = $this->one(self::CHAT . ' [data-speaking-status][role="status"]');
        $this->check(preg_match('/new.+messages?|messages?.+new/i', $status->getText()) === 1,
            'The live speaking status did not announce new messages.');
    }

    /**
     * @Then /^Moodle should show "(\d+)" notifications about new speaking messages$/
     * @param string $count Ожидаемое число уведомлений.
     */
    public function notification_count(string $count): void {
        $this->execute('behat_message_popup::i_open_the_notification_popover');
        $this->spin(
            fn(): bool => $this->getSession()->getPage()
                ->find('css', '#nav-notification-popover-container [data-region="all-notifications"]')
                ?->getAttribute('aria-busy') === 'false',
            timeout: 12,
            exception: new RuntimeException('The Moodle notification popover did not finish loading.'),
        );
        $this->check(count($this->speaking_notifications()) === (int) $count, "Expected $count Moodle speaking notifications.");
    }

    /**
     * @When /^I follow the Moodle notification to speaking address "([^"]+)" without revealing "([^"]+)"$/
     * @param string $name Сохранённый адрес чата.
     * @param string $private Контрольный текст сообщения.
     */
    public function notification_link(string $name, string $private): void {
        $items = $this->speaking_notifications();
        $this->check(count($items) === 1, 'Expected the unique Moodle speaking notification.');
        $details = $items[0]->find('css', 'a.view-more');
        $this->check($details !== null, 'Expected a link to the full Moodle notification.');
        $details->click();
        $footer = '[data-region="notification-area"] [data-region="content-area"] [data-region="footer"]';
        $context = $footer . ' a[href*="/speaking.php?"]';
        $this->spin(
            fn(): bool => $this->getSession()->getPage()->find('css', $context) !== null,
            timeout: 12,
            exception: new RuntimeException('The full notification did not offer the speaking chat.'),
        );
        $notification = $this->one('[data-region="notification-area"] [data-region="content-area"]');
        $this->check(str_contains($notification->getText(), 'New message in the speaking chat.')
            && !str_contains($notification->getText(), $private), 'The full notification exposed private text or lost its subject.');
        $link = $this->one($context);
        $this->check($this->address($link->getAttribute('href')) === $this->address($this->urls[$name]),
            'The Moodle notification points to the wrong speaking chat.');
        $link->click();
    }

    /**
     * @return list<NodeElement> Уведомления с локализованной подписью речевой практики.
     */
    private function speaking_notifications(): array {
        $items = $this->getSession()->getPage()->findAll(
            'css',
            '#nav-notification-popover-container [data-region="notification-content-item-container"]',
        );
        return array_values(array_filter($this->visible($items), static fn(NodeElement $item): bool =>
            str_contains($item->getText(), 'New message in the speaking chat.')));
    }

    /**
     * @When /^Robin and Wren send their first text concurrently in the two open speaking sessions$/
     */
    public function concurrent_first_send(): void {
        $this->enter_text('Robin first text in the other branch');
        $robin = $this->getSession();
        $this->switch_session('wren', 'Wren Finch');
        $this->enter_text('Wren original branch');
        $wren = $this->getSession();
        $this->check($this->address($robin->getCurrentUrl()) === $this->address($wren->getCurrentUrl())
            && !isset($this->address($wren->getCurrentUrl())['chatid']), 'Both speakers must start at the same empty URL.');
        $this->assert_concurrent_posts($robin, $wren, 'send');
        $this->switch_session('original', 'Robin Finch');
    }

    /**
     * @When /^Robin and Wren confirm the role swap concurrently from different speaking chats$/
     */
    public function concurrent_swap(): void {
        $this->cycle_label('Pass 1 of 2', 'pass');
        $this->await_action('Swap roles', true);
        $robin = $this->getSession();
        $this->switch_session('wren', 'Wren Finch');
        $this->cycle_label('Pass 1 of 2', 'pass');
        $this->await_action('Swap roles', true);
        $wren = $this->getSession();
        $left = $this->address($robin->getCurrentUrl());
        $right = $this->address($wren->getCurrentUrl());
        $this->check(isset($left['assignmentid'], $right['assignmentid'], $left['chatid'], $right['chatid'])
            && $left['assignmentid'] === $right['assignmentid'] && $left['chatid'] !== $right['chatid'],
            'Both learners must start in different saved chats of the same assignment.');
        $this->assert_concurrent_posts($robin, $wren, 'swap');
        $this->switch_session('original', 'Robin Finch');
    }

    /**
     * Требует пересечения двух запросов и проверяет первые ответы каждого браузера.
     *
     * @param Session $first Первый отдельный сеанс.
     * @param Session $second Второй отдельный сеанс.
     * @param string $action Запрашиваемое действие speaking.
     */
    private function assert_concurrent_posts(Session $first, Session $second, string $action): void {
        $deadline = (int) $second->evaluateScript('return Date.now() + 3000;');
        $this->arm_post($first, $action, $deadline);
        $this->arm_post($second, $action, $deadline);
        $one = $this->observed_post($first, $action);
        $two = $this->observed_post($second, $action);
        $firststatus = $one['status'];
        $secondstatus = $two['status'];
        $this->check($firststatus >= 200 && $firststatus < 300 && $secondstatus >= 200 && $secondstatus < 300,
            "The first speaking $action POST in each browser must succeed. Received $firststatus and $secondstatus.");
        $overlap = min($one['end'], $two['end']) - max($one['start'], $two['start']);
        $this->check($overlap > 0, "The speaking $action POSTs did not overlap in the browser request timeline.");
    }

    /**
     * Назначает обычное нажатие кнопки и наблюдает результат исходного fetch.
     *
     * @param Session $session Отдельный авторизованный браузер.
     * @param string $action Запрашиваемое действие speaking.
     * @param int $deadline Начало действия по часам браузеров на одном стенде.
     */
    private function arm_post(Session $session, string $action, int $deadline): void {
        $browser = $session->getDriver()->getWebDriver();
        $armed = $browser->executeScript(<<<'JS'
            const [action, deadline] = arguments;
            const form = document.querySelector('[data-speaking-chat] [data-speaking-form="' + action + '"]');
            const submit = form?.querySelector('button[type="submit"], input[type="submit"], button:not([type])');
            if (!submit || submit.disabled || !submit.getClientRects().length || Date.now() >= deadline) {
                return false;
            }
            const original = window.fetch;
            window.smoothLinguaBehatPost = null;
            window.fetch = function(input, init) {
                const endpoint = new URL(input instanceof Request ? input.url : input, window.location.href);
                if (init?.method?.toUpperCase() !== 'POST' || !endpoint.pathname.endsWith('/speaking.php')
                        || init.body?.get?.('speakingaction') !== action) {
                    return original.apply(this, arguments);
                }
                window.fetch = original;
                const start = performance.timeOrigin + performance.now();
                const request = original.apply(this, arguments);
                const record = status => {
                    window.smoothLinguaBehatPost = {start, end: performance.timeOrigin + performance.now(), status};
                };
                request.then(response => record(response.status), () => record(0));
                return request;
            };
            setTimeout(() => submit.click(), deadline - Date.now());
            return true;
            JS, [$action, $deadline]);
        $this->check($armed === true, "The speaking $action control was not ready for the shared browser deadline.");
    }

    /**
     * @param Session $session Отдельный авторизованный браузер.
     * @param string $action Запрашиваемое действие speaking.
     * @return array{start:float,end:float,status:int} Наблюдаемое время запроса.
     */
    private function observed_post(Session $session, string $action): array {
        return $this->spin(
            fn(): mixed => $session->evaluateScript('return window.smoothLinguaBehatPost;'),
            timeout: 12,
            exception: new RuntimeException("No genuine speaking $action POST completed in the browser."),
        );
    }

    /**
     * @Then /^the speaking chat should show "([^"]+)" as its "(role|pass)"$/
     * @param string $text Видимая подпись.
     * @param string $state Признак ротации.
     */
    public function cycle_label(string $text, string $state): void {
        $selector = self::CHAT . ' [data-speaking-state="' . $state . '"]';
        $this->spin(
            fn(): bool => $this->one($selector)->getText() === $text,
            timeout: 12,
            exception: new RuntimeException("Expected speaking $state '$text'."),
        );
    }

    /**
     * @Then /^the speaking history should have "(\d+)" role entries for "([^"]+)"$/
     * @param string $count Ожидаемое число служебных записей.
     * @param string $text Контрольная подпись прохода.
     */
    public function system_count(string $count, string $text): void {
        $this->one(self::HISTORY);
        $language = $this->getSession()->getPage()->find('css', 'html[lang]')?->getAttribute('lang');
        $this->check(is_string($language) && $language !== '', 'The current Moodle page has no language.');
        $author = get_string_manager()->get_string('pluginname', 'mod_smoothlingua', null, $language);
        $this->spin(function () use ($count, $text, $author): bool {
            $messages = array_filter($this->messages(), function (NodeElement $message) use ($text, $author): bool {
                $pass = $message->find('xpath', './p[1]');
                if ($pass === null || $pass->getText() !== $text) {
                    return false;
                }
                $heading = $message->find('xpath', './h3');
                $time = $heading?->find('xpath', './time[@datetime]');
                return $time !== null && count($this->visible([$pass, $time])) === 2
                    && $heading->getText() === $author . ' · ' . $time->getText();
            });
            return count($messages) === (int) $count;
        }, timeout: 12, exception: new RuntimeException("Expected $count role messages for '$text'."));
    }

    /**
     * @When /^I remember the player speaking branch with source "([a-z0-9-]+)" or "([a-z0-9-]+)" as "([^"]+)"$/
     * @param string $first Первая возможная нода.
     * @param string $second Вторая возможная нода.
     * @param string $name Название назначенной ветви в сценарии.
     */
    public function remember_branch(string $first, string $second, string $name): void {
        $find = function () use ($first, $second): array {
            return array_values(array_filter([$first, $second], fn(string $source): bool => $this->player_links($source) !== []));
        };
        $this->spin(
            fn(): bool => count($find()) === 1,
            timeout: 10,
            exception: new RuntimeException("Expected one assigned speaking branch among $first and $second."),
        );
        $this->sources[$name] = $find()[0];
    }

    /**
     * @When /^I open the remembered player speaking branch "([^"]+)"$/
     * @param string $name Название показанной ноды в сценарии.
     */
    public function open_branch(string $name): void {
        $this->open_player_chat($this->sources[$name]);
    }

    /**
     * @When /^I record the active speaking role for "([^"]+)"$/
     * @param string $person Название участника в сценарии.
     */
    public function record_role(string $person): void {
        $text = $this->one(self::CHAT . ' [data-speaking-state="role"]')->getText();
        $this->check(preg_match('/^Role: Position [1-3]$/', $text) === 1, 'Expected a numbered speaking role.');
        $this->positions[$person][] = $text;
    }

    /**
     * @Then /^speaking learner "([^"]+)" should have held three different roles$/
     * @param string $person Название участника в сценарии.
     */
    public function three_roles(string $person): void {
        $this->check(count($this->positions[$person]) === 3 && count(array_unique($this->positions[$person])) === 3,
            "$person did not hold a different position in each speaking pass.");
    }

    /**
     * @Then /^the open speaking history should revoke access without revealing "([^"]+)"$/
     * @param string $private Контрольная закрытая строка.
     */
    public function revoked(string $private): void {
        $this->spin(
            fn(): bool => str_contains($this->one(self::CHAT . ' [data-speaking-errors]')->getText(),
                'This assignment is unavailable to you.'),
            timeout: 15,
            exception: new RuntimeException('The live chat did not report revoked access.'),
        );
        $this->check($this->messages() === [] && !str_contains($this->one(self::CHAT)->getText(), $private),
            'The open speaking document retained restricted text.');
    }

    /**
     * @When /^I notice the next speaking refresh$/
     */
    public function start_poll_observation(): void {
        $this->pollstart = $this->getSession()->evaluateScript('return performance.now();');
    }

    /**
     * @Then /^the speaking browser should complete another refresh$/
     */
    public function poll_observed(): void {
        $start = json_encode($this->pollstart, JSON_THROW_ON_ERROR);
        $script = <<<JS
            return performance.getEntriesByType('resource').some(entry => {
                const url = new URL(entry.name);
                return entry.startTime >= $start && url.pathname.endsWith('/speaking.php')
                    && url.searchParams.get('format') === 'json' && url.searchParams.has('after')
                    && entry.responseStatus === 200;
            });
            JS;
        $this->spin(
            fn(): bool => $this->getSession()->evaluateScript($script) === true,
            timeout: 15,
            exception: new RuntimeException('The browser did not complete a successful speaking refresh.'),
        );
    }

    /**
     * @When /^I identify the speaking learner for "([a-z0-9-]+)" in "([^"]+)" from "([^"]+)" as "([^"]+)"$/
     * @param string $source Искомая нода ветви.
     * @param string $lesson Название опубликованного урока.
     * @param string $users Два участника, перечисленные через запятую.
     * @param string $name Название показанного соответствия.
     */
    public function identify_learner(string $source, string $lesson, string $users, string $name): void {
        foreach (explode(',', $users) as $user) {
            $this->execute('behat_navigation::i_am_on_page_instance_logged_in_as', [$lesson, 'smoothlingua activity', $user]);
            $this->execute('behat_mod_smoothlingua_assignment_player::choose', ['Pair Alder']);
            if ($this->player_links($source) !== []) {
                $this->learners[$name] = $user;
                return;
            }
            $this->execute('behat_auth::i_log_out');
        }
        throw new RuntimeException("No assigned learner could open speaking node $source.");
    }

    /**
     * @When /^I log in as the remembered speaking learner "([^"]+)"$/
     * @param string $name Название показанного соответствия.
     */
    public function log_in_learner(string $name): void {
        $this->execute('behat_auth::i_log_in_as', [$this->learners[$name]]);
    }

    /**
     * @When /^I log in as the other speaking learner from "([^"]+)" beside "([^"]+)"$/
     * @param string $users Два участника, перечисленные через запятую.
     * @param string $name Название первого показанного соответствия.
     */
    public function log_in_partner(string $users, string $name): void {
        $others = array_diff(explode(',', $users), [$this->learners[$name]]);
        $this->check(count($others) === 1, 'Expected one partner outside the observed branch.');
        $this->execute('behat_auth::i_log_in_as', [reset($others)]);
    }

    /**
     * @When /^the speaking learners "([^"]+)" send and submit in pass "(\d+)" of "([^"]+)"$/
     * @param string $users Участники, перечисленные через запятую.
     * @param string $pass Текущий проход.
     * @param string $name Сохранённый адрес чата.
     */
    public function learners_send_and_submit(string $users, string $pass, string $name): void {
        foreach (explode(',', $users) as $user) {
            $this->execute('behat_auth::i_log_in_as', [$user]);
            $this->visit_url($name);
            $this->cycle_label("Pass $pass of 3", 'pass');
            $this->record_role($user);
            $this->await_action('Done', $user === 'robin' && $pass === '1');
            $this->send_text("$user proof in pass $pass");
            $this->press_action('Done');
            $this->see_status('Speaking work submitted.');
            $this->execute('behat_auth::i_log_out');
        }
    }

    /**
     * @When /^the speaking learners "([^"]+)" confirm the shift in "([^"]+)"$/
     * @param string $users Участники, перечисленные через запятую.
     * @param string $name Сохранённый адрес чата.
     */
    public function learners_confirm(string $users, string $name): void {
        foreach (explode(',', $users) as $user) {
            $this->execute('behat_auth::i_log_in_as', [$user]);
            $this->visit_url($name);
            $this->press_action('Swap roles');
            $this->execute('behat_auth::i_log_out');
        }
    }

    /**
     * @When /^I move speaking work beyond the HTML "(Send|Done)" form at "([^"]+)"$/
     * @param string $form Действие, сохранённое в исходном сеансе.
     * @param string $name Сохранённый адрес чата.
     */
    public function move_beyond_form(string $form, string $name): void {
        $this->visit_url($name);
        $this->press_action('Done');
        if ($form === 'Done') {
            $this->press_action('Redo');
            $this->send_text('new personal draft proof');
            return;
        }
        $this->execute('behat_auth::i_log_out');
        $this->execute('behat_auth::i_log_in_as', ['wren']);
        $this->visit_url($name);
        $this->send_text('fresh partner pass one proof');
        $this->press_action('Done');
        $this->press_action('Swap roles');
        $this->execute('behat_auth::i_log_out');
        $this->execute('behat_auth::i_log_in_as', ['robin']);
        $this->visit_url($name);
        $this->press_action('Swap roles');
        $this->cycle_label('Pass 2 of 2', 'pass');
    }

    /**
     * @When /^I submit the retained speaking "(Send|Done)" form$/
     * @param string $form Действие из первоначальной HTML-страницы.
     */
    public function submit_retained_form(string $form): void {
        if ($form === 'Send') {
            $this->enter_text('stale text must never appear');
        }
        $this->press_action($form);
    }

    /**
     * @Then /^the stale speaking "(Send|Done)" form should show the current-work link$/
     * @param string $form Действие из первоначальной HTML-страницы.
     */
    public function stale_feedback(string $form): void {
        $text = $form === 'Send'
            ? 'The chat has moved to another pass. Review the current work before continuing.'
            : 'Your speaking work has changed. Review the current state before continuing.';
        $warning = $this->one('#user-notifications .alert-warning[role="alert"]');
        $this->check(str_contains($warning->getText(), $text), 'The old speaking action did not report its stale state.');
        $this->check($this->one(self::CHAT . ' [data-speaking-work]')->getText() === 'Go to current work',
            'The stale speaking form did not show a link to current work.');
    }

    /**
     * @When /^I follow the speaking link to current work$/
     */
    public function follow_current_work(): void {
        $this->one(self::CHAT . ' [data-speaking-work]')->click();
        $this->check(str_ends_with(parse_url($this->getSession()->getCurrentUrl(), PHP_URL_PATH), '/view.php'),
            'The current-work link should return to the Moodle lesson.');
    }

    /**
     * Создаёт новую вкладку для адреса из нормального входа в чат.
     *
     * @param string $url Проверяемый адрес в Moodle.
     * @param string $name Название вкладки.
     */
    private function visit_tab(string $url, string $name): void {
        $browser = $this->getSession()->getDriver()->getWebDriver();
        $browser->switchTo()->newWindow('tab');
        $this->remember_tab($name);
        $this->getSession()->visit($url);
    }

    /**
     * @When /^I visit the remembered speaking address "([^"]+)" in a new tab named "([^"]+)"$/
     * @param string $name Сохранённая ссылка.
     * @param string $tab Название новой вкладки.
     */
    public function visit_saved_tab(string $name, string $tab): void {
        $this->visit_tab($this->urls[$name], $tab);
        $this->one(self::CHAT);
    }

    /**
     * @Then /^the speaking address "([^"]+)" with a chat ID from "([^"]+)" should deny access in another tab without "([^"]+)"$/
     * @param string $first Разрешённый исходный адрес.
     * @param string $second Другой чат с несовпадающим ключом.
     * @param string $private Контрольная закрытая строка.
     */
    public function mismatched_tab(string $first, string $second, string $private): void {
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $existing = $driver->getWindowHandle();
        $url = new moodle_url($this->urls[$first], ['chatid' => $this->address($this->urls[$second])['chatid']]);
        try {
            $this->visit_tab($url->out(false), 'mismatched');
            $this->assert_denial($url->out(false), $private);
        } finally {
            $driver->close();
            $driver->switchTo()->window($existing);
        }
    }

    /**
     * @Given /^the speaking test day is away from the local midnight$/
     */
    public function day_fixture(): void {
        $hour = (int) gmdate('G');
        set_config('timezone', $hour < 4 || $hour > 19 ? 'Pacific/Honolulu' : 'UTC');
    }

    /**
     * @When /^I send speaking entries "(\d+)" to "(\d+)"$/
     * @param string $first Номер первого сообщения.
     * @param string $last Номер последнего сообщения.
     */
    public function send_entries(string $first, string $last): void {
        for ($number = (int) $first; $number <= (int) $last; $number++) {
            $this->send_text(sprintf('entry %02d', $number));
        }
    }

    /**
     * @Then /^the visible speaking range should be "(\d+)" to "(\d+)" with one day heading$/
     * @param string $first Номер первого сообщения на странице.
     * @param string $last Номер последнего сообщения на странице.
     */
    public function verify_range(string $first, string $last): void {
        $numbers = range((int) $first, (int) $last);
        $this->message_count((string) count($numbers));
        $history = $this->one(self::HISTORY);
        $this->check(count($this->visible($history->findAll('css', 'h2'))) === 1, 'The speaking day was split or duplicated.');
        foreach ($this->messages() as $index => $message) {
            $expected = sprintf('entry %02d', $numbers[$index]);
            $heading = $message->find('css', 'h3')?->getText();
            $this->check(str_contains($message->getText(), $expected) && $heading !== null
                && preg_match('/\d{1,2}:\d{2}/', $heading) === 1,
                "Expected $expected and its timestamp at the original position.");
        }
    }

    /**
     * @When /^I load earlier speaking messages$/
     */
    public function load_earlier(): void {
        $label = 'Load earlier messages';
        $chat = $this->one(self::CHAT);
        $control = $chat->findLink($label) ?? $chat->findButton($label);
        $this->check($control !== null && $this->visible([$control]) !== [], 'Expected the earlier-history control.');
        if (!$this->running_javascript() || $this->anchortext === '') {
            $control->click();
            return;
        }
        $browser = $this->getSession()->getDriver()->getWebDriver();
        $button = $browser->findElement(WebDriverBy::xpath($control->getXpath()));
        $position = $browser->executeScript(<<<'JS'
            const [button, text, selector] = arguments;
            const anchor = [...document.querySelectorAll(selector)].find(message => message.innerText.includes(text));
            const before = anchor?.getBoundingClientRect().top;
            button.click();
            return before;
            JS, [$button, $this->anchortext, self::HISTORY . ' ' . self::MESSAGE]);
        $this->check(is_numeric($position), 'The speaking anchor was absent immediately before loading earlier messages.');
        $this->anchorposition = (float) $position;
    }

    /**
     * @When /^I remember the reading anchor at "([^"]+)"$/
     * @param string $text Уникальный текст видимой записи.
     */
    public function remember_anchor(string $text): void {
        $this->see_message($text);
        $this->anchortext = $text;
        $matches = $this->matching_messages($text);
        $message = reset($matches);
        $this->execute_js_on_node($message, '{{ELEMENT}}.scrollIntoView({block: "center", behavior: "instant"});');
    }

    /**
     * @Then /^the speaking reading anchor should keep its position$/
     */
    public function stable_anchor(): void {
        $after = $this->anchor_position();
        $before = $this->anchorposition;
        $this->check(abs($after - $before) <= 4, "Paging moved the speaking reading anchor from $before px to $after px.");
    }

    /**
     * @return float Положение сохранённой видимой записи.
     */
    private function anchor_position(): float {
        $text = json_encode($this->anchortext, JSON_THROW_ON_ERROR);
        $selector = json_encode(self::HISTORY . ' ' . self::MESSAGE, JSON_THROW_ON_ERROR);
        return $this->getSession()->evaluateScript(<<<JS
            return [...document.querySelectorAll($selector)]
                .find(message => message.innerText.includes($text)).getBoundingClientRect().top;
            JS);
    }
}
