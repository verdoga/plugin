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

use Behat\Mink\Element\NodeElement;

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Проверяет входы участника в планировщик и закрытие чужих маршрутов.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_meeting_access extends behat_base {
    /** @var string Маршрут планировщика и деталей. */
    private const MEETING = '/mod/smoothlingua/meeting.php';

    /** @var array<string,string> Адреса, выданные браузеру в этом сценарии. */
    private static array $addresses = [];

    /** @var array<string,array{source:string,title:string}> Факты о показанных ветвях. */
    private array $branches = [];

    /** @var string|null Вкладка плеера, из которой открыт совместный чат для проверки ветви. */
    private ?string $setupplayerwindow = null;

    /**
     * Сбрасывает адреса, общие для контекстов сценария, перед каждым новым примером.
     *
     * @BeforeScenario
     */
    public function reset_addresses(): void {
        self::$addresses = [];
    }

    /**
     * @When /^I open the meeting planner from player card "([a-z0-9-]+)"$/
     * @param string $source Исходный ID карточки в пакете урока.
     */
    public function open_player_planner(string $source): void {
        $link = $this->player_planning_link($source);
        if ($link === null) {
            throw new RuntimeException("Card $source did not render its planning action.");
        }
        if ($this->running_javascript()) {
            $menu = $link->find('xpath', './ancestor::*[contains(concat(" ",normalize-space(@class)," ")," action-menu ")][1]');
            $trigger = $menu?->find('css', '[id^="action-menu-toggle-"]');
            if ($trigger === null) {
                throw new RuntimeException("Card $source did not put planning in its action menu.");
            }
            $trigger->click();
            $this->ensure_node_is_visible($link);
        }
        $link->click();
    }

    /**
     * @Then /^player card "([a-z0-9-]+)" should offer no meeting planning$/
     * @param string $source Исходный ID карточки.
     */
    public function no_player_planner(string $source): void {
        if ($this->player_planning_link($source) !== null) {
            throw new RuntimeException("Card $source rendered a planning action.");
        }
    }

    /**
     * Находит ссылку самой карточки, включая закрытое меню, без ссылок дочерних заданий.
     *
     * @param string $source Исходный ID карточки.
     * @return NodeElement|null Ссылка меню.
     */
    private function player_planning_link(string $source): ?NodeElement {
        $card = $this->player_card($source);
        $cardid = $card->getAttribute('id');
        $matches = [];
        foreach ($card->findAll('css', 'a[href*="' . self::MEETING . '?"]') as $link) {
            $owner = $link->find('xpath', './ancestor::*[@data-sl-node-source or @data-sl-block][1]');
            if ($owner?->getAttribute('id') === $cardid) {
                $matches[] = $link;
            }
        }
        if (count($matches) > 1) {
            throw new RuntimeException("Card $source displayed more than one planning action.");
        }
        return reset($matches) ?: null;
    }

    /**
     * Находит показанную карточку по исходному ID. Блок вариантов выдаёт числовой ID ноды.
     *
     * @param string $source Исходный ID карточки.
     * @return NodeElement Карточка текущего урока.
     */
    private function player_card(string $source): NodeElement {
        $page = $this->getSession()->getPage();
        $card = $page->find('css', '[data-sl-node-source="' . $source . '"]');
        if ($card !== null) {
            return $card;
        }
        global $DB;
        $cmid = (int) $this->find('css', '[data-sl-lesson]')->getAttribute('data-sl-cmid');
        $cm = get_coursemodule_from_id('smoothlingua', $cmid, 0, false, MUST_EXIST);
        $lessonid = $DB->get_field('smoothlingua', 'lessonid', ['id' => $cm->instance], MUST_EXIST);
        $nodeid = $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $lessonid, 'sourcekey' => hash('sha256', $source),
        ], MUST_EXIST);
        return $this->find('css', '[data-sl-variant][data-sl-block="' . $nodeid . '"]');
    }

    /**
     * @When /^I remember the meeting address as "([^"]+)"$/
     * @param string $name Имя адреса в сценарии.
     */
    public function remember_address(string $name): void {
        $url = $this->getSession()->getCurrentUrl();
        [$path] = $this->route($url);
        if (!str_ends_with($path, self::MEETING) && !str_ends_with($path, '/mod/smoothlingua/meetings.php')) {
            throw new RuntimeException('Expected an address issued by the meeting interface.');
        }
        self::$addresses[$name] = $url;
    }

    /**
     * @When /^I remember the meeting link "([^"]+)" as "([^"]+)"$/
     * @param string $text Показанная подпись ссылки.
     * @param string $name Имя адреса в сценарии.
     */
    public function remember_link(string $text, string $name): void {
        self::$addresses[$name] = $this->find('link', $text)->getAttribute('href');
    }

    /**
     * @When /^I visit the remembered meeting address "([^"]+)"$/
     * @param string $name Имя адреса в сценарии.
     */
    public function visit_address(string $name): void {
        $this->getSession()->visit($this->locate_path(self::$addresses[$name]));
    }

    /**
     * @Then /^the meeting address should match "([^"]+)"$/
     * @param string $name Имя ожидаемого адреса.
     */
    public function same_address(string $name): void {
        if ($this->route(self::$addresses[$name]) !== $this->route($this->getSession()->getCurrentUrl())) {
            throw new RuntimeException("The current destination is different from $name.");
        }
    }

    /**
     * @Then /^the meeting addresses "([^"]+)" and "([^"]+)" should have (identical|different) "([^"]+)"$/
     * @param string $first Имя первого адреса.
     * @param string $second Имя второго адреса.
     * @param string $relation Проверяемое равенство.
     * @param string $keys Параметры через запятую.
     */
    public function compare_addresses(string $first, string $second, string $relation, string $keys): void {
        [$firstpath, $firstparams] = $this->route(self::$addresses[$first]);
        [$secondpath, $secondparams] = $this->route(self::$addresses[$second]);
        if ($firstpath !== $secondpath) {
            throw new RuntimeException('The two saved meeting paths differ.');
        }
        foreach (explode(',', $keys) as $key) {
            if (!isset($firstparams[$key], $secondparams[$key]) || $firstparams[$key] === '' || $secondparams[$key] === '') {
                throw new RuntimeException("Both saved addresses must contain $key.");
            }
            if (($firstparams[$key] === $secondparams[$key]) !== ($relation === 'identical')) {
                throw new RuntimeException("Expected $relation $key in the two meeting addresses.");
            }
        }
    }

    /**
     * @Then /^the meeting address "([^"]+)" should have no "([^"]+)" parameter$/
     * @param string $name Имя адреса.
     * @param string $key Отсутствующий параметр.
     */
    public function omit_parameter(string $name, string $key): void {
        [, $params] = $this->route(self::$addresses[$name]);
        if (array_key_exists($key, $params)) {
            throw new RuntimeException("Address $name included $key.");
        }
    }

    /**
     * @When /^I open My meetings in course "([^"]+)"$/
     * @param string $shortname Краткое имя сгенерированного курса.
     */
    public function open_my_meetings(string $shortname): void {
        global $DB;
        $courseid = $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        $course = new moodle_url('/course/view.php', ['id' => $courseid]);
        $this->getSession()->visit($course->out(false));
        $expected = new moodle_url('/mod/smoothlingua/meetings.php', ['id' => $courseid]);
        $destination = $this->route($expected->out(false));
        $navigation = $this->find('css', '.secondary-navigation');
        $links = $navigation->findAll('css', 'a[href*="/mod/smoothlingua/meetings.php?"]');
        $overflow = null;
        foreach ($links as $link) {
            if ($this->route($link->getAttribute('href')) !== $destination) {
                continue;
            }
            if (!$this->running_javascript() || $link->isVisible()) {
                $link->click();
                return;
            }
            $dropdown = $link->find('xpath', './ancestor::*[contains(concat(" ",normalize-space(@class)," ")," dropdownmoremenu ")][1]');
            if ($dropdown !== null && $dropdown->isVisible()) {
                $overflow = [$dropdown, $link];
            }
        }
        if ($overflow === null) {
            throw new RuntimeException("The course navigation did not offer meetings in $shortname.");
        }
        [$dropdown, $link] = $overflow;
        $this->find('css', '.dropdown-toggle', false, $dropdown)->click();
        $this->ensure_node_is_visible($link);
        $link->click();
    }

    /**
     * @Then /^the meeting page should (include|omit) the address "([^"]+)"(?: within "([^"]+)")?$/
     * @param string $state Ожидаемое наличие.
     * @param string $name Имя сохранённого адреса.
     * @param string $region CSS-селектор проверяемого раздела.
     */
    public function address_in_markup(string $state, string $name, string $region = '[role="main"]'): void {
        $scope = $this->getSession()->getPage()->find('css', $region);
        $links = $scope === null ? [] : $scope->findAll('css', 'a[href]');
        $expected = $this->route(self::$addresses[$name]);
        $found = false;
        foreach ($links as $link) {
            if ($this->route($link->getAttribute('href')) === $expected) {
                $found = true;
                break;
            }
        }
        if ($found !== ($state === 'include')) {
            throw new RuntimeException("Expected the page to $state $name.");
        }
    }

    /**
     * @When /^I open meeting row "([^"]+)"$/
     * @param string $name Имя сохранённого адреса строки.
     */
    public function open_meeting_row(string $name): void {
        $expected = $this->route(self::$addresses[$name]);
        foreach ($this->find('css', '[role="main"]')->findAll('css', 'a[href]') as $link) {
            if ($this->route($link->getAttribute('href')) === $expected) {
                $link->click();
                return;
            }
        }
        throw new RuntimeException("Expected a navigable row for $name.");
    }

    /**
     * @Then /^the meeting address "([^"]+)" should show denial "([^"]+)"(?: without revealing "([^"]+)")?$/
     * @param string $name Имя действительного, но недоступного адреса.
     * @param string $message Локализованное сообщение.
     * @param string $private Закрытые фрагменты через вертикальную черту.
     */
    public function denied_address(string $name, string $message, string $private = ''): void {
        $session = $this->getSession();
        $return = $session->getCurrentUrl();
        try {
            $this->visit_address($name);
            $this->denial_text($message);
            if ($private !== '') {
                $this->omit_markup($private);
            }
        } finally {
            $session->visit($return);
        }
    }

    /**
     * @Then /^the denial for meeting address "([^"]+)" should also cover a missing meeting without revealing "([^"]+)"$/
     * @param string $name Имя действительного, но недоступного адреса.
     * @param string $private Закрытые фрагменты через вертикальную черту.
     */
    public function denied_missing_equally(string $name, string $private): void {
        $session = $this->getSession();
        $return = $session->getCurrentUrl();
        try {
            $this->visit_address($name);
            $denial = $this->denial_text(get_string('meetingunavailable', 'mod_smoothlingua'));
            $this->omit_markup($private);
            $missing = new moodle_url(self::MEETING, ['meetingid' => 2147483647]);
            $session->visit($missing->out(false));
            $this->denial_text($denial);
            $this->omit_markup($private);
        } finally {
            $session->visit($return);
        }
    }

    /**
     * @Then /^the meeting markup should omit "([^"]+)"$/
     * @param string $text Закрытые фрагменты, через вертикальную черту.
     */
    public function omit_markup(string $text): void {
        $html = html_entity_decode($this->getSession()->getPage()->getContent(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        foreach (explode('|', $text) as $fragment) {
            if (str_contains($html, $fragment)) {
                throw new RuntimeException("The issued markup disclosed $fragment.");
            }
        }
    }

    /**
     * @Then /^the meeting markup should omit the remembered URL "([^"]+)"$/
     * @param string $name Имя закрытого учебного адреса.
     */
    public function omit_saved_url(string $name): void {
        $this->address_in_markup('omit', $name);
        $parts = parse_url(self::$addresses[$name]);
        $path = $parts['path'] . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $this->omit_markup($path . (isset($parts['fragment']) ? '#' . $parts['fragment'] : ''));
    }

    /**
     * Читает одинаковое безопасное сообщение и исключает формы и учебные ссылки.
     *
     * @param string $expected Ожидаемый локализованный текст.
     * @return string Текст сообщения.
     */
    public function denial_text(string $expected): string {
        $main = $this->find('css', '[role="main"]');
        foreach ($main->findAll('css', '.errormessage, [role="alert"], #error-message') as $node) {
            $actual = trim($node->getText());
            if ($actual === $expected) {
                $this->assert_no_meeting_controls($main);
                return $actual;
            }
        }
        throw new RuntimeException('The response did not render the expected meeting denial.');
    }

    /**
     * @Then /^the meeting response should expose no form or teaching link$/
     */
    public function no_meeting_controls(): void {
        $this->assert_no_meeting_controls($this->find('css', '[role="main"]'));
    }

    /**
     * Исключает даже невидимые формы встреч и ссылки на работу в основном содержимом.
     *
     * @param NodeElement $main Основная область ответа.
     */
    private function assert_no_meeting_controls(NodeElement $main): void {
        $selector = 'form[action*="meeting.php"], input[name="operationkey"], a[href*="/mod/smoothlingua/view.php"], '
            . 'a[href*="/mod/smoothlingua/speaking.php"]';
        if ($main->find('css', $selector) !== null) {
            throw new RuntimeException('The denied response still contains a meeting form or teaching link.');
        }
    }

    /**
     * @Then /^the meeting candidates should omit "([^"]+)"$/
     * @param string $name Имя сохранённой встречи.
     */
    public function omit_candidate(string $name): void {
        if ($this->candidate_link($name) !== null) {
            throw new RuntimeException("The planner offered $name from a different composition.");
        }
    }

    /**
     * @When /^I open the listed join candidate "([^"]+)"$/
     * @param string $name Имя сохранённой встречи.
     */
    public function open_join_candidate(string $name): void {
        $link = $this->candidate_link($name);
        if ($link === null) {
            throw new RuntimeException("The planner did not offer $name as a join candidate.");
        }
        $link->click();
    }

    /**
     * Находит выданный переход присоединения по ID ранее открытой встречи.
     *
     * @param string $name Имя встречи.
     * @return NodeElement|null Ссылка кандидата.
     */
    private function candidate_link(string $name): ?NodeElement {
        [, $details] = $this->route(self::$addresses[$name]);
        foreach ($this->getSession()->getPage()->findAll('css', '[data-meeting-candidates] a[href]') as $link) {
            [, $params] = $this->route($link->getAttribute('href'));
            if (($params['joinid'] ?? null) === $details['meetingid']) {
                return $link;
            }
        }
        return null;
    }

    /**
     * @When /^I choose the assigned meeting branch "([^"]+)" if displayed$/
     * @param string $group Подпись группы для управляемого блока.
     */
    public function choose_branch_if_displayed(string $group): void {
        if ($this->getSession()->getPage()->find('css', 'a[data-sl-assignment-link]') !== null) {
            $this->execute('behat_mod_smoothlingua_assignment_player::choose', [$group]);
        }
    }

    /**
     * @When /^I open the setup speaking chat under meeting card "([a-z0-9-]+)"$/
     * @param string $source Авторский ID совместной карточки.
     */
    public function open_setup_chat_in_card(string $source): void {
        $this->execute('behat_mod_smoothlingua_speaking::open_player_chat', [$this->only_speaking_source($source)]);
    }

    /**
     * @When /^I open the only rendered player speaking chat for meeting setup$/
     */
    public function open_only_setup_chat(): void {
        $source = $this->only_speaking_source();
        $browser = $this->getSession()->getDriver()->getWebDriver();
        $this->setupplayerwindow = $browser->getWindowHandle();
        $this->execute('behat_mod_smoothlingua_speaking::open_player_chat', [$source]);
    }

    /**
     * @When /^I return to the player tab from the meeting setup chat$/
     */
    public function return_to_setup_player(): void {
        $browser = $this->getSession()->getDriver()->getWebDriver();
        if (!in_array($this->setupplayerwindow, $browser->getWindowHandles(), true)) {
            throw new RuntimeException('The original meeting lesson tab closed.');
        }
        $browser->switchTo()->window($this->setupplayerwindow);
        if (!str_ends_with($this->route($this->getSession()->getCurrentUrl())[0], '/mod/smoothlingua/view.php')) {
            throw new RuntimeException('Expected the original Moodle lesson.');
        }
    }

    /**
     * @When /^I choose personal branch "([^"]+)" for meeting card "([a-z0-9-]+)" if it has variants$/
     * @param string $branch Авторское имя ветви.
     * @param string $source ID проверяемой карточки, которая может быть самостоятельным заданием.
     */
    public function choose_personal_branch(string $branch, string $source): void {
        $card = $this->player_card($source);
        if ($card->getAttribute('data-sl-block') === null) {
            return;
        }
        $this->find('button', $branch, false, $card)->press();
    }

    /**
     * @When /^I remember the rendered speaking branch for meetings as "([^"]+)"$/
     * @param string $name Имя показанной ветви.
     */
    public function remember_speaking_branch(string $name): void {
        $source = $this->only_speaking_source();
        $scope = $this->find('css', '[data-sl-node-source="' . $source . '"]');
        $title = $this->find('css', '[data-sl-title] [data-sl-card-title-text]', false, $scope)->getText();
        $this->branches[$name] = ['source' => $source, 'title' => $title];
    }

    /**
     * @When /^I open the meeting planner from remembered speaking branch "([^"]+)"$/
     * @param string $name Имя показанной ветви.
     */
    public function open_branch_planner(string $name): void {
        $this->open_player_planner($this->branches[$name]['source']);
    }

    /**
     * @When /^I remember the teaching link for meeting branch "([^"]+)" as "([^"]+)"$/
     * @param string $branch Имя ранее показанной ветви.
     * @param string $name Имя адреса.
     */
    public function remember_branch_teaching_link(string $branch, string $name): void {
        $this->remember_link($this->branches[$branch]['title'], $name);
    }

    /**
     * @Then /^the meeting page should omit the title of branch "([^"]+)"$/
     * @param string $name Имя недоступной ветви.
     */
    public function omit_branch_title(string $name): void {
        $this->omit_markup($this->branches[$name]['title']);
    }

    /**
     * @Then /^meeting branches "([^"]+)" and "([^"]+)" should be different$/
     * @param string $first Имя первой ветви.
     * @param string $second Имя второй ветви.
     */
    public function compare_branches(string $first, string $second): void {
        if ($this->branches[$first]['source'] === $this->branches[$second]['source']) {
            throw new RuntimeException('Both learners received the same speaking branch.');
        }
    }

    /**
     * Находит одну выданную ссылку на чат для текущей роли.
     *
     * @param string $scope Авторский ID родительской карточки, если нужен.
     * @return string Авторский ID ноды.
     */
    private function only_speaking_source(string $scope = ''): string {
        $selector = 'a[href*="/mod/smoothlingua/speaking.php?"]';
        if ($scope !== '') {
            $root = $this->player_card($scope);
        } else {
            $root = $this->getSession()->getPage();
        }
        $matches = [];
        foreach ($root->findAll('css', $selector) as $link) {
            $owner = $link->find('xpath', './ancestor::*[@data-sl-node-source][1]');
            if ($owner !== null && (!$this->running_javascript() || $link->isVisible())) {
                $matches[] = $owner->getAttribute('data-sl-node-source');
            }
        }
        if (count($matches) !== 1) {
            throw new RuntimeException('Expected a single shown speaking card in this generated lesson.');
        }
        return reset($matches);
    }

    /**
     * @When /^meeting groups "([^"]+)" and "([^"]+)" in "([^"]+)" are both named "([^"]+)"$/
     * @param string $first Стабильный idnumber первой группы.
     * @param string $second Стабильный idnumber второй группы.
     * @param string $course Краткое имя курса.
     * @param string $name Одинаковая видимая подпись групп.
     */
    public function rename_groups(string $first, string $second, string $course, string $name): void {
        global $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        foreach ([$first, $second] as $idnumber) {
            $group = $this->fixture_group($course, $idnumber);
            $group->name = $name;
            groups_update_group($group);
        }
    }

    /**
     * @Then /^the meeting chooser should show distinct links for groups "([^"]+)" and "([^"]+)" in "([^"]+)"$/
     * @param string $first Стабильный idnumber первой группы.
     * @param string $second Стабильный idnumber второй группы.
     * @param string $course Краткое имя курса.
     */
    public function distinguish_groups(string $first, string $second, string $course): void {
        $firstlink = $this->group_link($course, $first);
        $secondlink = $this->group_link($course, $second);
        [, $firstparams] = $this->route($firstlink->getAttribute('href'));
        [, $secondparams] = $this->route($secondlink->getAttribute('href'));
        if ($firstlink->getText() === $secondlink->getText() || !isset($firstparams['assignmentid'], $secondparams['assignmentid'])
                || $firstparams['assignmentid'] === $secondparams['assignmentid']) {
            throw new RuntimeException('The chooser did not distinguish the two assigned sections.');
        }
    }

    /**
     * @When /^I choose meeting group "([^"]+)" in "([^"]+)"$/
     * @param string $idnumber Стабильный idnumber группы.
     * @param string $course Краткое имя курса.
     */
    public function choose_group(string $idnumber, string $course): void {
        $this->group_link($course, $idnumber)->click();
    }

    /**
     * Возвращает видимую ссылку выбора группы по её выданной локализованной подписи.
     *
     * @param string $course Краткое имя курса.
     * @param string $idnumber Стабильный idnumber группы.
     * @return NodeElement Ссылка выбора.
     */
    private function group_link(string $course, string $idnumber): NodeElement {
        $group = $this->fixture_group($course, $idnumber);
        $label = get_string('meetinggroupnumber', 'mod_smoothlingua', (object) ['name' => $group->name, 'id' => $group->id]);
        return $this->find('link', $label);
    }

    /**
     * Получает созданную в сценарии группу по неизменяемому idnumber.
     *
     * @param string $course Краткое имя курса.
     * @param string $idnumber Стабильный idnumber группы.
     * @return stdClass Запись для публичного Groups API.
     */
    private function fixture_group(string $course, string $idnumber): stdClass {
        global $DB;
        $courseid = $DB->get_field('course', 'id', ['shortname' => $course], MUST_EXIST);
        return $DB->get_record('groups', ['courseid' => $courseid, 'idnumber' => $idnumber], '*', MUST_EXIST);
    }

    /**
     * Сравнивает пути Moodle и точные параметры без зависимости от порядка query string.
     *
     * @param string $url Адрес полученной ссылки.
     * @return array{string,array,string} Путь, параметры и фрагмент.
     */
    private function route(string $url): array {
        $parts = parse_url(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        parse_str($parts['query'] ?? '', $params);
        ksort($params);
        return [$parts['path'] ?? '', $params, $parts['fragment'] ?? ''];
    }
}
