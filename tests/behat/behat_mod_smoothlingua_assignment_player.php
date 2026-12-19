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

use Behat\Gherkin\Node\TableNode;
use Behat\Mink\Element\NodeElement;
use Behat\Mink\Selector\Xpath\Escaper;

/**
 * Наблюдает назначения, проходы и исходные команды в браузере учащегося.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_assignment_player extends behat_base {
    /** @var string Селектор строк допущенных составов. */
    private const ROW = '[data-sl-assignment-row]';

    /** @var string Селектор только показанной ветви. */
    private const PANEL = '[data-sl-variant-panel]:not([hidden])';

    /** @var string Селектор работ, доступных по порядку в показанной ветви. */
    private const BRANCH_WORK = self::PANEL . ' [data-sl-work-owner][data-sl-node-source]';

    /** @var array<string,array{id:string,branch:string,role:int,pass:int}> Снимки состава с экрана. */
    private array $compositions = [];

    /** @var array<string,string> Имена двух составов, ведущих в одну ветвь. */
    private array $matching = [];

    /** @var array<string,array<int,array{id:string,branch:string,role:int,pass:int}>> Наблюдения за проходами учащихся. */
    private array $roles = [];

    /** @var array<string,array{url:string,body:string}> Первоначальные POST-формы того же браузерного сеанса. */
    private array $swaps = [];

    /** @var array{url:string,body:string} Неотправленная команда прежнего прохода. */
    private array $submission = [];

    /** @var list<mixed> Параметры подлинного вызова Moodle Fragment API. */
    private array $read = [];

    /** @var string Адрес сохранённой работы. */
    private string $history = '';

    /** @var array{lesson:string,card:string,file:string,marker:string,filename:string} Ссылки и контрольные данные доступной ветви. */
    private array $resources = [];

    /**
     * @Then /^the SmoothLingua composition "([^"]+)" should show "([^"]+)"$/
     * @param string $name Имя группы Moodle.
     * @param string $text Ожидаемая надпись в строке группы.
     */
    public function composition_text(string $name, string $text): void {
        $this->spin(
            fn(): bool => str_contains($this->row($name)->getText(), $text),
            exception: new RuntimeException("Expected '$text' in the row for '$name'."),
        );
    }

    /**
     * @Then /^the SmoothLingua composition "([^"]+)" should show pass "(\d+)" as "(incomplete|complete)"$/
     * @param string $name Имя группы Moodle.
     * @param string $pass Номер прохода в видимой строке.
     * @param string $state Личная готовность текущего прохода.
     */
    public function composition_pass(string $name, string $pass, string $state): void {
        $this->composition_text($name, "Pass $pass of ");
        $this->composition_text(
            $name,
            $state === 'complete' ? 'Your work for this pass is complete' : 'Your work for this pass is pending',
        );
    }

    /**
     * @When /^I choose the SmoothLingua composition "([^"]+)"$/
     * @param string $name Имя группы Moodle.
     */
    public function choose(string $name): void {
        $this->activate_composition($name, 'pointer');
        $this->spin(
            fn(): bool => $this->composition_panel_is_open($name),
            exception: new RuntimeException("The current panel for composition '$name' did not finish opening."),
        );
    }

    /**
     * Читает выбранную строку и её панель после разрешённого ответа.
     *
     * @param string $name Имя группы Moodle.
     * @return bool Строка выбрана и её панель готова к работе.
     */
    private function composition_panel_is_open(string $name): bool {
        if (!$this->running_javascript()) {
            return $this->row($name)->find('css', 'a[aria-current="true"]') !== null;
        }
        $group = json_encode($name, JSON_THROW_ON_ERROR);
        return (bool) $this->evaluate_script(<<<JS
            (() => {
                const link = [...document.querySelectorAll('[data-sl-assignment-row] a[aria-current="true"]')]
                    .find(candidate => candidate.textContent.trim() === $group);
                if (!link || link.closest('[aria-busy="true"]')) {
                    return false;
                }
                const control = link.getAttribute('aria-controls');
                if (!control) {
                    return true;
                }
                const panel = document.getElementById(control);
                return Boolean(panel && !panel.hidden && panel.getClientRects().length);
            })()
            JS);
    }

    /**
     * @When /^I activate SmoothLingua composition "([^"]+)" with "(pointer|Enter)"$/
     * @param string $name Имя группы Moodle на выданной ссылке.
     * @param string $input Способ активации.
     */
    public function activate_composition(string $name, string $input): void {
        $link = $this->find('css', 'a[href*="assignment="]', false, $this->row($name));
        $this->ensure_node_is_visible($link);
        if ($input === 'Enter') {
            $link->focus();
            $this->execute('behat_general::i_press_named_key', ['', 'enter']);
            return;
        }
        $link->click();
    }

    /**
     * @Then /^the removed SmoothLingua composition "([^"]+)" should be unavailable$/
     * @param string $name Имя группы, удалённой после открытия урока.
     */
    public function removed_composition(string $name): void {
        $label = (new Escaper())->escapeLiteral($name);
        $this->spin(
            fn(): bool => $this->getSession()->getPage()->find(
                'xpath',
                "//*[@data-sl-assignment-row][.//a[normalize-space(.)=$label]]",
            ) === null,
            exception: new RuntimeException("The player still exposes the revoked composition '$name'."),
        );
    }

    /**
     * @Given /^I remember the SmoothLingua common field node "([a-z0-9-]+)"$/
     * @param string $source Исходный ID видимого общего поля.
     */
    public function remember_common_field(string $source): void {
        $selector = $this->common_field_selector($source);
        $this->execute_script("window.slAssignmentCommonField = document.querySelector($selector);");
        self::check((bool) $this->evaluate_script('window.slAssignmentCommonField instanceof HTMLElement'),
            'No common field was mounted before changing the composition.');
    }

    /**
     * @Then /^the SmoothLingua common field node "([a-z0-9-]+)" should still be mounted$/
     * @param string $source Исходный ID общего поля.
     */
    public function common_field_remains(string $source): void {
        $selector = $this->common_field_selector($source);
        self::check((bool) $this->evaluate_script(
            "window.slAssignmentCommonField?.isConnected && window.slAssignmentCommonField === document.querySelector($selector)",
        ), 'Selecting a composition replaced the existing common field.');
    }

    /**
     * Кодирует селектор общего поля для браузерного наблюдения.
     *
     * @param string $source Исходный ID виджета.
     * @return string JavaScript-строка.
     */
    private function common_field_selector(string $source): string {
        return json_encode('[data-sl-node-source="' . $source . '"] [data-sl-input-index="1"]', JSON_THROW_ON_ERROR);
    }

    /**
     * @Given /^I remember two SmoothLingua compositions with the same branch$/
     */
    public function remember_matching(): void {
        $bybranch = [];
        foreach ($this->find_all('css', self::ROW) as $row) {
            $branch = $this->read_row($row)['branch'];
            $bybranch[$branch][] = $row->find('css', 'a[href*="assignment="]')->getText();
            if (count($bybranch[$branch]) === 2) {
                $this->matching = array_combine(['matching first', 'matching second'], $bybranch[$branch]);
                return;
            }
        }
        throw new RuntimeException('No two assigned compositions share an authored branch.');
    }

    /**
     * @When /^I choose remembered SmoothLingua composition "(matching first|matching second)"$/
     * @param string $label Метка состава, сохранённая из списка учащегося.
     */
    public function choose_matching(string $label): void {
        $this->choose($this->matching[$label]);
    }

    /**
     * @Given /^I remember the SmoothLingua composition "([^"]+)" as "([^"]+)"$/
     * @param string $name Имя группы Moodle.
     * @param string $label Метка снимка строки.
     */
    public function remember_composition(string $name, string $label): void {
        $this->compositions[$label] = $this->read_row($this->row($name));
    }

    /**
     * @Then /^the SmoothLingua composition "([^"]+)" should (match|be a different assignment from) "([^"]+)"$/
     * @param string $name Имя группы Moodle.
     * @param string $comparison Ожидаемый вид сравнения.
     * @param string $label Метка прежнего снимка.
     */
    public function compare_composition(string $name, string $comparison, string $label): void {
        $current = $this->read_row($this->row($name));
        $previous = $this->compositions[$label];
        $same = $comparison === 'match' ? $current === $previous : $current['id'] !== $previous['id'];
        self::check($same, "Unexpected assignment, role or pass in '$name' after '$label'.");
    }

    /**
     * @Then /^the SmoothLingua composition "([^"]+)" should have the next role after "([^"]+)" in "([^"]+)"$/
     * @param string $name Имя группы Moodle.
     * @param string $label Снимок прежней роли.
     * @param string $order Авторская последовательность ветвей.
     */
    public function next_role(string $name, string $label, string $order): void {
        $this->check_role_shift(
            $this->compositions[$label],
            $this->read_row($this->row($name)),
            explode(',', $order),
        );
    }

    /**
     * @When /^I enter "([^"]*)" in SmoothLingua branch work "([1-9]\d*)"$/
     * @param string $value Текст, вводимый учащимся.
     * @param string $number Номер видимой работы в ветви.
     */
    public function type_in_work(string $value, string $number): void {
        $source = $this->open_branch_work($number);
        $this->execute('behat_mod_smoothlingua_submission::enter', [$value, '1', $this->field_source($source)]);
    }

    /**
     * @When /^I use "(Done|Redo|Redo exercise)" in SmoothLingua branch work "([1-9]\d*)"$/
     * @param string $action Видимая команда плеера.
     * @param string $number Номер видимой работы в ветви.
     */
    public function work_action(string $action, string $number): void {
        $source = $this->open_branch_work($number);
        if ($action === 'Done') {
            $this->execute('behat_mod_smoothlingua_submission::activate', [$action, $source]);
            return;
        }
        $before = $this->branch_editor_state($source);
        self::check(isset($before['version']) && ctype_digit($before['version']), "Missing work version for $source before $action.");
        $nextversion = (string) ((int) $before['version'] + 1);
        $this->execute('behat_mod_smoothlingua_submission::activate', [$action, $source]);
        $this->spin(
            function () use ($source, $before, $nextversion): bool {
                $current = $this->branch_editor_state($source);
                return $current['context'] === $before['context'] && $current['version'] === $nextversion && $current['editable'];
            },
            exception: new RuntimeException("$action did not install an editable revision of work $source in the current composition."),
        );
    }

    /**
     * Считывает версию и состояние редактора без сохранения ссылок на заменяемые элементы.
     *
     * @param string $source Исходный ID работы.
     * @return array{context:list<string>,version:string,editable:bool} Наблюдаемое состояние карточки.
     */
    private function branch_editor_state(string $source): array {
        $selector = json_encode(self::PANEL . ' [data-sl-work-owner][data-sl-node-source="' . $source . '"]', JSON_THROW_ON_ERROR);
        return $this->evaluate_script(<<<JS
            (() => {
                const visible = node => Boolean(node.getClientRects().length && getComputedStyle(node).visibility === 'visible');
                const owner = [...document.querySelectorAll($selector)].find(visible);
                if (!owner) {
                    return {context: [], version: '', editable: false};
                }
                const {slAssignmentId = '', slPassNo = '', slWorkVersion = ''} = owner.dataset;
                const fields = owner.querySelectorAll('input[type=text][data-sl-input-index], textarea[data-sl-input-index]');
                const editable = owner.getAttribute('aria-busy') !== 'true' && [...fields].some(field =>
                    field.closest('[data-sl-work-owner]') === owner && !field.disabled && !field.readOnly && visible(field));
                return {context: [owner.id, slAssignmentId, slPassNo], version: slWorkVersion, editable};
            })()
            JS);
    }

    /**
     * @When /^I submit "([^"]*)" in SmoothLingua branch work "([1-9]\d*)"$/
     * @param string $value Ответ.
     * @param string $number Номер видимой работы в ветви.
     */
    public function submit_work(string $value, string $number): void {
        $this->type_in_work($value, $number);
        $this->work_action('Done', $number);
        $this->work_value($number, 'read-only', $value);
    }

    /**
     * Дожидается подтверждённой ветви и разрешённой сдачи именно ожидаемой работы.
     *
     * @param string $number Номер видимой работы в ветви.
     * @param string $source Исходный ID ожидаемой работы.
     * @Then /^SmoothLingua branch work "([1-9]\d*)" should be ready to submit as "([a-z0-9-]+)"$/
     */
    public function branch_work_ready(string $number, string $source): void {
        $selector = json_encode(self::BRANCH_WORK, JSON_THROW_ON_ERROR);
        $expected = json_encode($source, JSON_THROW_ON_ERROR);
        $index = (int) $number - 1;
        $this->spin(
            fn(): bool => $this->evaluate_script(<<<JS
                (() => {
                    const owners = [...document.querySelectorAll($selector)].filter(node => node.getClientRects().length);
                    const owner = owners[$index];
                    if (owner?.dataset.slNodeSource !== $expected) {
                        return false;
                    }
                    const panel = owner.closest('[data-sl-variant-panel]');
                    const block = panel.closest('[data-sl-variant]');
                    return block && block.dataset.slSelectedBranch === panel.dataset.slBranch
                        && block.getAttribute('aria-busy') !== 'true'
                        && [...owner.querySelectorAll('button[data-sl-work-action="submit"]:enabled')]
                            .some(button => button.closest('[data-sl-work-owner]') === owner);
                })()
                JS) === true,
            exception: new RuntimeException("Expected $source as branch work $number ready to submit."),
        );
    }

    /**
     * @Then /^SmoothLingua branch work "([1-9]\d*)" should be (editable|read-only) with value "([^"]*)"$/
     * @param string $number Номер видимой работы в ветви.
     * @param string $mode Допустимость редактирования.
     * @param string $value Видимый ответ.
     */
    public function work_value(string $number, string $mode, string $value): void {
        $source = $this->open_branch_work($number);
        $this->execute('behat_mod_smoothlingua_submission::input_value', ['1', $this->field_source($source), $mode, $value]);
    }

    /**
     * @When /^I advance the first stage in SmoothLingua branch work "([1-9]\d*)"$/
     * @param string $number Номер двухэтапной работы в видимой ветви.
     */
    public function advance_first_stage(string $number): void {
        $this->work_stage($number, 'First stage');
        $this->check_work_step($this->open_branch_work($number));
        $this->work_stage($number, 'Second stage');
    }

    /**
     * @When /^I complete both stages in SmoothLingua branch work "([1-9]\d*)"$/
     * @param string $number Номер двухэтапной работы в видимой ветви.
     */
    public function complete_both_stages(string $number): void {
        $this->advance_first_stage($number);
        $owner = $this->open_branch_work($number);
        $this->check_work_step($owner);
        $this->execute('behat_mod_smoothlingua_submission::completed', [$owner, 'completed']);
    }

    /**
     * @Then /^SmoothLingua branch work "([1-9]\d*)" should show "(First stage|Second stage)" as the current stage$/
     * @param string $number Номер двухэтапной работы в видимой ветви.
     * @param string $title Авторское название ожидаемого этапа.
     */
    public function work_stage(string $number, string $title): void {
        $owner = $this->open_branch_work($number);
        $this->spin(
            fn(): bool => $this->current_work_step($owner)
                ->find('css', '[data-sl-title] [data-sl-card-title-text]')?->getText() === $title,
            exception: new RuntimeException("Expected $title in the current composition's work $number."),
        );
    }

    /**
     * Выполняет штатную проверку открытого этапа с авторским ответом.
     *
     * @param string $owner Исходный ID двухэтапной работы.
     */
    private function check_work_step(string $owner): void {
        $source = $this->current_work_step($owner)->getAttribute('data-sl-node-source');
        $this->execute('behat_mod_smoothlingua_submission::enter', ['red', '1', $this->field_source($source)]);
        $this->execute('behat_mod_smoothlingua_submission::activate', ['Done step', $source]);
    }

    /**
     * Возвращает этап, текущий по разметке плеера.
     *
     * @param string $owner Исходный ID двухэтапной работы.
     * @return NodeElement Показанный этап.
     */
    private function current_work_step(string $owner): NodeElement {
        return $this->find(
            'css',
            '[data-sl-active-work-step][data-sl-node-source]',
            false,
            $this->find('css', '[data-sl-node-source="' . $owner . '"]'),
        );
    }

    /**
     * @Then /^"(Done|Redo)" should be (available|unavailable) in SmoothLingua branch work "([1-9]\d*)"$/
     * @param string $action Видимая команда плеера.
     * @param string $state Её доступность.
     * @param string $number Номер видимой работы в ветви.
     */
    public function work_action_available(string $action, string $state, string $number): void {
        $this->execute('behat_mod_smoothlingua_submission::availability', [$action, $state, $this->open_branch_work($number)]);
    }

    /**
     * @When /^I open Answers in SmoothLingua branch work "([1-9]\d*)"$/
     * @param string $number Номер видимой работы в ветви.
     */
    public function open_answers(string $number): void {
        $owner = $this->find('css', '[data-sl-node-source="' . $this->open_branch_work($number) . '"]');
        $key = $this->find('css', '[data-sl-answer-key][data-sl-node-source]', false, $owner);
        $this->execute('behat_mod_smoothlingua_submission::open_answers', [$key->getAttribute('data-sl-node-source')]);
    }

    /**
     * @Then /^the stale SmoothLingua work should offer to reload the lesson$/
     */
    public function stale_work(): void {
        $this->execute('behat_mod_smoothlingua_submission::current_lesson', [$this->open_branch_work('1')]);
    }

    /**
     * @Then /^the SmoothLingua speaking branch for "([^"]+)" should list "([^"]+)" and "([^"]+)" as the only discussion partners$/
     * @param string $name Имя группы Moodle.
     * @param string $first Имя одного партнёра.
     * @param string $second Имя второго партнёра.
     */
    public function speaking_branch(string $name, string $first, string $second): void {
        $composition = $this->read_row($this->row($name));
        $branch = $composition['branch'];
        $panel = $this->find('css', self::PANEL);
        self::check(str_contains($panel->getText(), "$branch discussion"), "Expected the $branch discussion.");
        foreach (array_diff(['East', 'West', 'Coast'], [$branch]) as $other) {
            self::check(!str_contains($this->getSession()->getPage()->getText(), "$other discussion"),
                "The learner received the unassigned $other discussion.");
        }
        $links = $panel->findAll('css', 'a[href*="/mod/smoothlingua/speaking.php?"]');
        $labels = ["Show in chat: $first, $second", "Show in chat: $second, $first"];
        self::check(
            count($links) === 1 && $links[0]->isVisible() && in_array($links[0]->getText(), $labels, true),
            'Speaking did not show exactly the two partners inherited from its block composition.',
        );
        $role = $composition['role'];
        self::check($panel->find('xpath', ".//span[normalize-space(.)='$role']") !== null,
            'Speaking did not inherit the current role of its variants block.');
    }

    /**
     * @Then /^the SmoothLingua speaking link in the assigned branch for "([^"]+)" should open its chat in "([^"]+)"$/
     * @param string $name Имя состава, определяющего текущую речевую ветвь.
     * @param string $activity Имя элемента курса с опубликованными речевыми ветвями.
     */
    public function assigned_speaking_chat(string $name, string $activity): void {
        $composition = $this->read_row($this->row($name));
        $branch = $composition['branch'];
        $source = match ($branch) {
            'East' => 'easttalk',
            'West' => 'westtalk',
            'Coast' => 'coasttalk',
            default => throw new RuntimeException("Unexpected speaking branch $branch."),
        };
        $panel = $this->find('css', self::PANEL);
        $speaker = $this->find('css', '[data-sl-node-source="' . $source . '"]', false, $panel);
        $links = $speaker->findAll('css', 'a[href*="/mod/smoothlingua/speaking.php?"]');
        self::check(count($links) === 1 && $links[0]->isVisible() && str_starts_with($links[0]->getText(), 'Show in chat:'),
            'Expected one visible chat link in the assigned speaking card.');

        $cm = $this->get_cm_by_activity_name('smoothlingua', $activity);
        $expected = new moodle_url('/mod/smoothlingua/speaking.php', [
            'cmid' => $cm->id,
            'nodeid' => $speaker->getAttribute('data-sl-work-owner'),
            'assignmentid' => $composition['id'],
        ]);
        $chat = new moodle_url($links[0]->getAttribute('href'));
        self::check(count($chat->params()) === 3 && $expected->compare($chat),
            'The assigned speaking link did not name its own module, node and composition.');

        $response = $this->browser_read($chat->out(false));
        self::check($response['status'] === 200, 'The learner could not open their assigned chat.');
        $document = \Dom\HTMLDocument::createFromString($response['text'], LIBXML_NOERROR);
        $heading = $document->querySelector('[data-speaking-chat] h1');
        $group = $document->querySelector('[data-speaking-chat] [data-speaking-state="group"]');
        self::check(trim($heading?->textContent ?? '') === "$branch discussion" && trim($group?->textContent ?? '') === $name,
            'The speaking route did not open the assigned discussion and composition.');
    }

    /**
     * @When /^I open my SmoothLingua work history$/
     */
    public function work_history(): void {
        $this->find('xpath', '//section[h3[normalize-space(.)="My accepted work"]]');
    }

    /**
     * @Given /^I remember the SmoothLingua work history link for "([^"]+)"$/
     * @param string $name Контрольное имя состава в видимой ссылке истории.
     */
    public function remember_history(string $name): void {
        $label = (new Escaper())->escapeLiteral($name);
        $this->history = $this->find('xpath', "//a[contains(@href,'workhistory.php') and contains(normalize-space(.),$label)]")
            ->getAttribute('href');
    }

    /**
     * @Given /^I remember the SmoothLingua personal work history link for "([^"]+)"$/
     * @param string $name Видимый заголовок личной работы в истории.
     */
    public function remember_personal_history(string $name): void {
        $label = (new Escaper())->escapeLiteral($name);
        $this->history = $this->find('xpath', "//a[contains(@href,'workhistory.php') and normalize-space(.)=$label]")
            ->getAttribute('href');
    }

    /**
     * @Then /^my remembered SmoothLingua work history should show "([^"]+)"$/
     * @param string $answer Сохранённое значение ответа.
     */
    public function read_history(string $answer): void {
        $response = $this->browser_read($this->history);
        self::check($response['status'] === 200 && str_contains($response['text'], $answer),
            'Expected the saved response in my own work history.');
    }

    /**
     * @Then /^my remembered SmoothLingua work history should be denied like a missing work$/
     */
    public function deny_history(): void {
        global $DB;
        $missingid = (int) $DB->get_field_sql('SELECT MAX(id) FROM {smoothlingua_attempt}') + 1;
        self::check($missingid > 0 && !$DB->record_exists('smoothlingua_attempt', ['id' => $missingid]),
            'The missing work request must identify a valid unused attempt number.');
        $missing = new moodle_url($this->history, ['attemptid' => $missingid]);
        $reason = get_string('reviewsourceunavailable', 'mod_smoothlingua');
        foreach ([$this->history, $missing->out(false)] as $url) {
            $response = $this->browser_read($url);
            self::check($response['status'] === 404 && str_contains($response['text'], $reason),
                'Foreign and missing work must use the same saved submission denial.');
            foreach (['Pair A', 'North practice', 'Enter the field colour', ' · blue'] as $detail) {
                self::check(!str_contains($response['text'], $detail), 'The denied response disclosed saved work details.');
            }
        }
    }

    /**
     * @When /^"(Membership|Permission)" changes the Moodle composition "([^"]+)" for "([^"]+)" in "([^"]+)"$/
     * @param string $change Причина утраты прежнего контекста.
     * @param string $group Имя группы.
     * @param string $activity Имя опубликованного урока.
     * @param string $course Короткое имя курса.
     */
    public function change_membership_or_permission(string $change, string $group, string $activity, string $course): void {
        global $CFG, $DB;
        if ($change === 'Membership') {
            require_once($CFG->dirroot . '/group/lib.php');
            $lee = (int) $DB->get_field('user', 'id', ['username' => 'lee'], MUST_EXIST);
            self::check(groups_add_member($this->moodle_group($group, $course), $lee), 'Moodle did not add the member.');
            return;
        }
        $this->prohibit_capability('submit', 'partner', $activity);
    }

    /**
     * @When /^Moodle prohibits "(view|submit)" for role "([^"]+)" in SmoothLingua lesson "([^"]+)"$/
     * @param string $capability Имя права модуля.
     * @param string $shortname Короткое имя роли Moodle.
     * @param string $activity Имя опубликованного урока.
     */
    public function prohibit_capability(string $capability, string $shortname, string $activity): void {
        global $DB;
        $cm = $this->get_cm_by_activity_name('smoothlingua', $activity);
        $role = (int) $DB->get_field('role', 'id', ['shortname' => $shortname], MUST_EXIST);
        assign_capability('mod/smoothlingua:' . $capability, CAP_PROHIBIT, $role, $cm->context->id, true);
    }

    /**
     * @When /^Moodle replaces "([^"]+)" with "([^"]+)" in group "([^"]+)" in course "([^"]+)"$/
     * @param string $departing Прежний участник.
     * @param string $joining Новый участник.
     * @param string $name Имя группы.
     * @param string $course Короткое имя курса.
     */
    public function replace_member(string $departing, string $joining, string $name, string $course): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/group/lib.php');
        $group = $this->moodle_group($name, $course);
        $oldid = (int) $DB->get_field('user', 'id', ['username' => $departing], MUST_EXIST);
        $newid = (int) $DB->get_field('user', 'id', ['username' => $joining], MUST_EXIST);
        self::check(groups_remove_member($group, $oldid), 'Moodle did not remove the original member.');
        self::check(groups_add_member($group, $newid), 'Moodle did not keep the replacement member.');
    }

    /**
     * @When /^Moodle renames group "([^"]+)" to "([^"]+)" in course "([^"]+)"$/
     * @param string $name Исходное имя группы.
     * @param string $newname Новое имя группы.
     * @param string $course Короткое имя курса.
     */
    public function rename_group(string $name, string $newname, string $course): void {
        global $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $group = groups_get_group($this->moodle_group($name, $course), '*', MUST_EXIST);
        $group->name = $newname;
        groups_update_group($group);
    }

    /**
     * @When /^Moodle deletes group "([^"]+)" in course "([^"]+)"$/
     * @param string $name Имя группы.
     * @param string $course Короткое имя курса.
     */
    public function delete_group(string $name, string $course): void {
        global $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        self::check(groups_delete_group($this->moodle_group($name, $course)), 'Moodle did not delete the group.');
    }

    /**
     * @When /^Moodle (hides|shows) the SmoothLingua lesson "([^"]+)"$/
     * @param string $visibility Операция Moodle над видимостью.
     * @param string $activity Имя опубликованного урока.
     */
    public function lesson_visibility(string $visibility, string $activity): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $cm = $this->get_cm_by_activity_name('smoothlingua', $activity);
        set_coursemodule_visible($cm->id, $visibility === 'shows' ? 1 : 0);
    }

    /**
     * @Then /^SmoothLingua swap for "([^"]+)" should be (available|unavailable)$/
     * @param string $name Имя состава в плеере.
     * @param string $state Ожидаемая доступность.
     */
    public function swap_available(string $name, string $state): void {
        $button = $this->find_swap($name);
        self::check(($button !== null) === ($state === 'available'), "Unexpected swap availability for '$name'.");
    }

    /**
     * @When /^I confirm SmoothLingua swap for "([^"]+)" with "(pointer|Enter)"$/
     * @param string $name Имя состава в плеере.
     * @param string $input Способ активации настоящей формы.
     */
    public function confirm_swap(string $name, string $input): void {
        $button = $this->find_swap($name);
        self::check($button !== null, "No offered swap for '$name'.");
        $this->ensure_node_is_visible($button);
        if ($input === 'Enter') {
            self::check($button->getAttribute('aria-label') === "Swap roles for $name",
                'The accessible swap name must identify the composition.');
            $button->focus();
            $this->execute('behat_general::i_press_named_key', ['', 'enter']);
            return;
        }
        $button->press();
    }

    /**
     * @Given /^I remember the SmoothLingua swap form for "([^"]+)" as "([^"]+)"$/
     * @param string $name Имя состава.
     * @param string $label Метка неизменённой формы.
     */
    public function remember_swap(string $name, string $label): void {
        $button = $this->find_swap($name);
        self::check($button !== null, "No original swap form for '$name'.");
        $xpath = json_encode($button->getXpath(), JSON_THROW_ON_ERROR);
        $this->swaps[$label] = $this->evaluate_script(<<<JS
            (() => {
                const button = document.evaluate($xpath, document, null, XPathResult.FIRST_ORDERED_NODE_TYPE).singleNodeValue;
                const form = button.form;
                return {
                    url: new URL(form.getAttribute('action'), document.baseURI).href,
                    body: new URLSearchParams(new FormData(form, button)).toString()
                };
            })()
            JS);
    }

    /**
     * @Then /^the SmoothLingua swap form for "([^"]+)" should keep the version from "([^"]+)"$/
     * @param string $name Имя состава.
     * @param string $label Метка исходной формы.
     */
    public function swap_version_unchanged(string $name, string $label): void {
        parse_str($this->swaps[$label]['body'], $original);
        $form = $this->find_swap($name)?->find('xpath', './ancestor::form[1]');
        $version = $form?->find('css', 'input[name="confirmversion"]')?->getAttribute('value');
        self::check($version !== null && $version === ($original['confirmversion'] ?? null),
            'Intermediate step work changed the version of the open swap confirmations.');
    }

    /**
     * @When /^I resend the SmoothLingua swap form "([^"]+)"$/
     * @param string $label Метка исходной формы из того же сеанса.
     */
    public function resend_swap(string $label): void {
        $request = json_encode($this->swaps[$label], JSON_THROW_ON_ERROR);
        $this->execute_script(<<<JS
            const original = $request;
            const url = new URL(original.url, location.href);
            const fields = new URLSearchParams(original.body);
            if (url.origin !== location.origin || !url.pathname.endsWith('/mod/smoothlingua/assignmentaction.php')
                    || fields.get('action') !== 'swap_roles' || fields.get('sesskey') !== M.cfg.sesskey) {
                throw new Error('Expected the original swap form of this browser session');
            }
            const form = document.createElement('form');
            form.method = 'post';
            form.action = url.href;
            for (const [name, value] of fields) {
                const field = document.createElement('input');
                field.type = 'hidden';
                field.name = name;
                field.value = value;
                form.append(field);
            }
            document.body.append(form);
            form.requestSubmit();
            JS);
    }

    /**
     * @Given /^I observe the next SmoothLingua material acknowledgement$/
     */
    public function observe_material_acknowledgement(): void {
        $this->execute_script(<<<'JS'
            const send = window.fetch.bind(window);
            const records = window.slAssignmentMaterial = [];
            window.fetch = (input, options) => {
                const response = send(input, options);
                const url = new URL(input instanceof Request ? input.url : input, location.href);
                if (url.origin !== location.origin || !url.pathname.endsWith('/mod/smoothlingua/assignmentaction.php')
                        || options?.method !== 'POST') {
                    return response;
                }
                const body = new URLSearchParams(options.body);
                if (body.get('action') !== 'material_view') {
                    return response;
                }
                const record = {assignment: body.get('assignmentid'), pass: body.get('passno'),
                    visible: Array.from(document.querySelectorAll('form[data-sl-material-view]')).some(form =>
                        form.elements.namedItem('assignmentid').value === body.get('assignmentid') && form.getClientRects().length)};
                records.push(record);
                response.then(reply => reply.clone().json()).then(result => { record.status = result.status; })
                    .catch(() => { record.status = 'read_failed'; });
                return response;
            };
            JS);
    }

    /**
     * @Then /^the displayed SmoothLingua material for "([^"]+)" should be acknowledged through POST$/
     * @param string $group Имя состава, чья панель показана браузером.
     */
    public function material_acknowledged(string $group): void {
        $assignment = json_encode($this->row($group)->getAttribute('data-assignment-id'), JSON_THROW_ON_ERROR);
        $this->spin(
            fn(): bool => $this->evaluate_script(<<<JS
                (() => {
                    const records = window.slAssignmentMaterial;
                    if (records?.length !== 1) {
                        return false;
                    }
                    const [result] = records;
                    return result.assignment === $assignment && result.pass === '1' && result.visible
                        && result.status === 'recorded' && [...document.querySelectorAll('[data-sl-material-status][role=status]')]
                            .some(node => node.textContent.trim() === 'Material viewed');
                })()
                JS),
            exception: new RuntimeException('Expected one acknowledged POST and live confirmation for the displayed composition.'),
        );
    }

    /**
     * @Given /^I observe a native SmoothLingua refresh for the next revision$/
     */
    public function watch_revision_refresh(): void {
        $this->execute_script("sessionStorage.removeItem('sl-assignment-native-refresh');");
        $this->observe_managed_read(null, true);
    }

    /**
     * @Then /^the changed SmoothLingua revision should open a fresh authorised document$/
     */
    public function revised_document(): void {
        $this->spin(
            fn(): bool => $this->evaluate_script("!window.slAssignmentRead &&"
                . " sessionStorage.getItem('sl-assignment-native-refresh') === 'refresh'"
                . " && document.querySelector('[data-sl-lesson]') !== null"),
            exception: new RuntimeException('The native refresh result did not reopen the newly published lesson.'),
        );
        $this->execute_script("sessionStorage.removeItem('sl-assignment-native-refresh');");
    }

    /**
     * @Given /^I observe the SmoothLingua managed Fragment requests on this page$/
     */
    public function observe_composition_reads(): void {
        $this->observe_managed_read(null);
    }

    /**
     * @Then /^the SmoothLingua tabs should have made no managed Fragment request$/
     */
    public function local_tabs_stay_local(): void {
        self::check(
            (bool) $this->evaluate_script('window.slAssignmentRead?.request === null'),
            'The free variant tabs used a managed Fragment or replaced the current document.',
        );
    }

    /**
     * @Then /^the SmoothLingua exchange notice should be announced with focus on "([^"]+)"$/
     * @param string $name Имя состава, чей статус обновился.
     */
    public function exchange_notice(string $name): void {
        $group = json_encode($name, JSON_THROW_ON_ERROR);
        $selector = json_encode(self::ROW, JSON_THROW_ON_ERROR);
        $first = $latest = null;
        try {
            $this->spin(
                function () use ($group, $selector, &$first, &$latest): bool {
                    $latest = $this->evaluate_script(<<<JS
                        (() => {
                            const text = node => node?.textContent.trim() ?? '';
                            const visible = node => Boolean(node?.getClientRects().length
                                && getComputedStyle(node).visibility === 'visible');
                            const active = document.activeElement;
                            const row = active?.closest($selector);
                            const activeStatuses = [...(row?.querySelectorAll('[role=status]') ?? [])].map(text);
                            const links = [...document.querySelectorAll($selector + ' a[aria-current="true"]')];
                            const selected = links.find(link => text(link) === $group);
                            const rect = selected?.getBoundingClientRect();
                            return {
                                matches: text(active) === $group && Boolean(row)
                                    && activeStatuses.some(status => status.includes('Confirmation accepted')),
                                active: {tag: active?.tagName, id: active?.id, text: text(active).slice(0, 160),
                                    current: active?.getAttribute('aria-current'), row: row?.dataset.assignmentId,
                                    statuses: activeStatuses},
                                selected: {id: selected?.id, text: text(selected), visible: visible(selected),
                                    box: rect && [rect.x, rect.y, rect.width, rect.height]},
                                currentLinkIds: links.map(link => link.id),
                                hash: location.hash,
                                documentHasFocus: document.hasFocus(),
                                readyState: document.readyState,
                                visibleLiveText: [...document.querySelectorAll('[data-sl-status], [role=status]')]
                                    .filter(visible).map(text).filter(Boolean)
                            };
                        })()
                        JS);
                    $first ??= $latest;
                    return $latest['matches'];
                },
                exception: new RuntimeException('The swap did not focus the current composition and expose its live notice.'),
            );
        } catch (RuntimeException $failure) {
            $observed = $first === $latest ? $latest : ['first' => $first, 'latest' => $latest];
            throw new RuntimeException(
                $failure->getMessage() . ' Browser observations: ' . json_encode($observed, JSON_THROW_ON_ERROR),
                previous: $failure,
            );
        }
    }

    /**
     * @Then /^the stale SmoothLingua swap should explain how to reopen the lesson$/
     */
    public function stale_swap(): void {
        $stale = (new Escaper())->escapeLiteral(get_string('assignmentstale', 'mod_smoothlingua'));
        $denied = (new Escaper())->escapeLiteral(get_string('assignmentaccessdenied', 'mod_smoothlingua'));
        $this->spin(
            fn(): bool => str_ends_with((string) parse_url($this->getSession()->getCurrentUrl(), PHP_URL_PATH), '/view.php')
                && $this->getSession()->getPage()->find(
                    'xpath',
                    "//*[(@role='alert' or contains(@class,'alert-'))"
                    . " and (contains(normalize-space(.),$stale) or contains(normalize-space(.),$denied))]",
                ) !== null,
            exception: new RuntimeException('The stale swap did not reopen the lesson with an explanation.'),
        );
    }

    /**
     * @When /^the following learners complete SmoothLingua pass "(\d+)" in "([^"]+)" for "([^"]+)":$/
     * @param string $pass Номер текущего прохода.
     * @param string $activity Имя опубликованного урока.
     * @param string $group Имя состава.
     * @param TableNode $learners Учащиеся по порядку и их ответы.
     */
    public function complete_pass(string $pass, string $activity, string $group, TableNode $learners): void {
        $rows = $learners->getHash();
        foreach ($rows as $index => $user) {
            $learner = $user['learner'];
            $this->open_as($activity, $learner);
            if (!$this->composition_panel_is_open($group)) {
                $this->choose($group);
            }
            $this->composition_pass($group, $pass, 'incomplete');
            $this->roles[$learner][(int) $pass] = $this->read_row($this->row($group));
            $this->submit_work($user['answer'], '1');
            $this->getSession()->reload();
            $this->composition_pass($group, $pass, 'complete');
            $last = $index === count($rows) - 1;
            $final = (int) $pass === count($rows);
            $this->swap_available($group, $last && !$final ? 'available' : 'unavailable');
            if ($final && !$last) {
                $this->execute('behat_mod_smoothlingua_submission::navigation_completion', ['Field', 'completed']);
            }
        }
    }

    /**
     * @When /^the following learners confirm SmoothLingua pass "(\d+)" in "([^"]+)" for "([^"]+)":$/
     * @param string $pass Номер подтверждаемого прохода.
     * @param string $activity Имя опубликованного урока.
     * @param string $group Имя состава.
     * @param TableNode $learners Учащиеся в порядке подтверждения.
     */
    public function confirm_pass(string $pass, string $activity, string $group, TableNode $learners): void {
        $rows = $learners->getHash();
        foreach ($rows as $index => $user) {
            $this->open_as($activity, $user['learner']);
            $this->composition_pass($group, $pass, 'complete');
            $this->confirm_swap($group, 'pointer');
            if ($index !== count($rows) - 1) {
                $this->composition_text($group, 'Confirmation accepted. Waiting for the other participants.');
                $this->composition_pass($group, $pass, 'complete');
            }
        }
        $this->composition_pass($group, (string) ((int) $pass + 1), 'incomplete');
    }

    /**
     * Выполняет первый обмен ролями штатными формами для всех указанных учащихся.
     *
     * @param string $activity Имя опубликованного урока.
     * @param string $group Название состава Moodle.
     * @param string $participants Имена учащихся в порядке сдачи и подтверждения.
     * @When /^the learners "([a-z,]+)" submit and rotate SmoothLingua pass 1 in "([^"]+)" for "([^"]+)"$/
     */
    public function rotate_first_pass(string $participants, string $activity, string $group): void {
        $names = explode(',', $participants);
        $answers = [['learner', 'answer']];
        $confirmations = [['learner']];
        foreach ($names as $name) {
            $answers[] = [$name, 'red'];
            $confirmations[] = [$name];
        }
        $this->complete_pass('1', $activity, $group, new TableNode($answers));
        $this->initial_roles($participants);
        $this->confirm_pass('1', $activity, $group, new TableNode($confirmations));
    }

    /**
     * @Then /^the initial SmoothLingua roles should be distinct across "([^"]+)"$/
     * @param string $users Имена пользователей с первого прохода.
     */
    public function initial_roles(string $users): void {
        $learners = explode(',', $users);
        $initial = array_map(fn(string $learner): string => $this->roles[$learner][1]['branch'], $learners);
        self::check(!in_array('', $initial, true) && count(array_unique($initial)) === count($learners),
            'Initial displayed roles do not cover distinct branches.');
    }

    /**
     * @Then /^SmoothLingua should open pass "(\d+)" for "([^"]+)" with branch order "([^"]+)"$/
     * @param string $pass Номер открывшегося прохода.
     * @param string $learner Последний подтвердивший учащийся.
     * @param string $order Авторская последовательность ветвей.
     */
    public function opened_pass(string $pass, string $learner, string $order): void {
        $row = $this->find('css', self::ROW);
        $current = $this->read_row($row);
        self::check($current['pass'] === (int) $pass, 'The final confirmation did not advance exactly one pass.');
        $this->check_role_shift($this->roles[$learner][(int) $pass - 1], $current, explode(',', $order));
    }

    /**
     * @Then /^each SmoothLingua learner should have followed the authored branch order "([^"]+)"$/
     * @param string $order Авторская последовательность ветвей.
     */
    public function all_roles_followed(string $order): void {
        $branches = explode(',', $order);
        foreach ($this->roles as $history) {
            self::check(count($history) === count($branches), 'The learner did not receive every pass.');
            for ($pass = 2; $pass <= count($history); $pass++) {
                $this->check_role_shift($history[$pass - 1], $history[$pass], $branches);
            }
        }
    }

    /**
     * @When /^I deliver a late read for "(matching first|matching second)" after selecting "(matching first|matching second)" in SmoothLingua$/
     * @param string $older Первый состав, ответ которого задерживается.
     * @param string $newer Состав, который становится текущим.
     */
    public function deliver_late_read(string $older, string $newer): void {
        $oldurl = $this->row($this->matching[$older])->find('css', 'a')->getAttribute('href');
        $this->observe_managed_read($oldurl);
        $this->row($this->matching[$older])->find('css', 'a')->click();
        $this->spin(
            fn(): bool => (bool) $this->evaluate_script("window.slAssignmentRead?.ready === true"),
            exception: new RuntimeException('The earlier composition did not produce a successful native Fragment response.'),
        );
        $this->choose_matching($newer);
        $pending = json_encode(get_string('playervariantloading', 'mod_smoothlingua'), JSON_THROW_ON_ERROR);
        $this->spin(
            fn(): bool => (bool) $this->evaluate_script(
                "document.querySelector('[data-sl-status]').textContent.trim().length > 0"
                . " && document.querySelector('[data-sl-status]').textContent.trim() !== $pending",
            ),
            exception: new RuntimeException('The current composition did not finish announcing its selection.'),
        );
        $panel = json_encode(self::PANEL, JSON_THROW_ON_ERROR);
        $this->execute_script(<<<JS
            const trace = window.slAssignmentRead;
            trace.panel = document.querySelector($panel);
            trace.focus = document.activeElement;
            trace.url = location.href;
            trace.notice = document.querySelector('[data-sl-status]').textContent;
            trace.release();
            JS);
    }

    /**
     * @Then /^the late SmoothLingua read should preserve the newer panel and focus$/
     */
    public function check_late_read(): void {
        $panel = json_encode(self::PANEL, JSON_THROW_ON_ERROR);
        $this->spin(
            fn(): bool => $this->evaluate_script(<<<JS
                (() => {
                    const trace = window.slAssignmentRead;
                    return trace.released && trace.panel === document.querySelector($panel)
                        && trace.focus === document.activeElement && trace.url === location.href
                        && trace.notice === document.querySelector('[data-sl-status]').textContent;
                })()
                JS),
            exception: new RuntimeException('The older response disturbed the newer panel, status, focus or URL.'),
        );
    }

    /**
     * @Given /^I choose and remember the SmoothLingua read for composition "([^"]+)"$/
     * @param string $group Имя состава, привязанного к прежней ветви.
     */
    public function choose_and_remember_read(string $group): void {
        $this->observe_managed_read(null);
        $this->choose($group);
        $this->spin(
            fn(): bool => (bool) $this->evaluate_script("window.slAssignmentRead?.ready === true"),
            exception: new RuntimeException('No native authorised Fragment request was captured.'),
        );
        $this->read = $this->evaluate_script('window.slAssignmentRead.request');
        $id = $this->row($group)->getAttribute('data-assignment-id');
        $ids = array_map(
            static fn(string $choice): string|false => strrchr($choice, '.'),
            explode(',', $this->read[3]['assignment']),
        );
        self::check(in_array('.' . $id, $ids, true), "The observed Fragment was for a different composition than '$group'.");
    }

    /**
     * @Then /^the remembered SmoothLingua read should omit the old branch$/
     */
    public function deny_old_read(): void {
        $result = $this->browser_async(<<<'JS'
            const [request, marker, done] = arguments;
            require(['core/fragment'], fragment => {
                fragment.loadFragment(...request).done(html => {
                    const template = document.createElement('template');
                    template.innerHTML = html;
                    done({outcome: template.content.querySelector('[data-sl-fragment]')?.dataset.slOutcome,
                        leaksOldBranch: html.includes(marker)});
                }).fail(error => done({error: error?.errorcode}));
            });
            JS, [$this->read, $this->resources['filename']]);
        $denied = in_array($result['outcome'] ?? '', ['denied', 'refresh'], true) && !$result['leaksOldBranch'];
        $rejected = in_array($result['error'] ?? '', ['assignmentstale', 'assignmentaccessdenied', 'accessdenied', 'viewexpired'], true);
        self::check($denied || $rejected,
            'The old fragment still disclosed the previous branch.');
    }

    /**
     * @Given /^I remember the blocked submission for the current SmoothLingua branch$/
     */
    public function remember_blocked_submission(): void {
        $this->spin(
            fn(): bool => (bool) $this->evaluate_script('window.smoothLinguaSubmissionBehat?.ready'),
            exception: new RuntimeException('The native submission did not reach the browser delivery gate.'),
        );
        $this->submission = $this->evaluate_script(<<<'JS'
            ({
                url: document.querySelector('[data-sl-lesson]').dataset.slCheckUrl,
                body: window.smoothLinguaSubmissionBehat.bodies[0]
            })
            JS);
    }

    /**
     * @Then /^the blocked SmoothLingua submission should be rejected$/
     */
    public function reject_old_submission(): void {
        $result = $this->browser_async(<<<'JS'
            const [request, done] = arguments;
            const url = new URL(request.url, location.href);
            const fields = new URLSearchParams(request.body);
            if (url.origin !== location.origin || !url.pathname.endsWith('/mod/smoothlingua/check.php')
                    || fields.get('sesskey') !== M.cfg.sesskey) {
                return done({invalid: true});
            }
            fetch(url, {method: 'POST', body: fields}).then(async response =>
                done({ok: response.ok, payload: await response.json()})).catch(error => done({error: error.message}));
            JS, [$this->submission]);
        self::check(($result['ok'] ?? true) === false && in_array($result['payload']['kind'] ?? '', ['conflict', 'denied'], true)
            && !empty($result['payload']['refreshurl']), 'The server did not reject the original form from the departed pass.');
    }

    /**
     * @Given /^I bookmark the current SmoothLingua branch resources$/
     */
    public function bookmark_resources(): void {
        $visible = $this->find('css', self::PANEL);
        $file = $this->find('css', 'a[href*="pluginfile.php/"][href*=".txt"]', false, $visible)->getAttribute('href');
        $card = $this->find('css', 'a[href*="card.php"]', false, $visible)->getAttribute('href');
        $current = $this->getSession()->getCurrentUrl();
        $filename = rawurldecode(basename((string) parse_url($file, PHP_URL_PATH)));
        $response = $this->browser_read($file);
        self::check($response['status'] === 200 && trim($response['text']) !== '', 'The bookmarked file has no authorised bytes.');
        $this->resources = [
            'lesson' => $current, 'card' => $card, 'file' => $file, 'marker' => $response['text'], 'filename' => $filename,
        ];
    }

    /**
     * @Then /^the bookmarked SmoothLingua (lesson and )?branch resources should be (available|denied)$/
     * @param string $whole Строка, если скрыт урок целиком.
     * @param string $state Доступность исходных материалов.
     */
    public function check_resources(string $whole, string $state): void {
        $file = $this->browser_read($this->resources['file']);
        $card = $this->browser_read($this->resources['card']);
        $lesson = $this->browser_read($this->resources['lesson']);
        $filename = $this->resources['filename'];
        $marker = $this->resources['marker'];
        if ($state === 'available') {
            self::check($file['status'] === 200 && $file['text'] === $marker
                && $card['status'] === 200 && str_contains($card['text'], $filename), 'Original card or file did not open.');
            return;
        }
        self::check(!str_contains($card['text'], $filename) && !str_contains($lesson['text'], $filename)
            && !in_array($file['status'], [206, 304], true) && $file['text'] !== $marker,
            'A bookmarked URL disclosed the original branch material.');
        if ($whole !== '') {
            self::check(!str_contains($lesson['text'], 'Common field instructions'), 'A hidden lesson still served shared content.');
        }
    }

    /**
     * @Then /^the SmoothLingua protected view should recover correctly after "(revoked access|a revised owner)"$/
     */
    public function recover_cedar_view(string $reason): void {
        if ($reason === 'revoked access') {
            $this->execute('behat_mod_smoothlingua::content_unavailable');
            // Закладки принадлежат тому же контексту, который выполняет шаг текущего сценария.
            $this->check_resources('lesson and ', 'denied');
            $this->find('css', '[data-sl-exit] a[href*="/mod/smoothlingua/view.php"]')->click();
            self::check($this->getSession()->getPage()->find('css', '[data-sl-lesson]') === null,
                'Direct GET returned a protected lesson after capability revocation.');
            return;
        }
        $this->execute('behat_mod_smoothlingua_assignment_player::revised_document');
        $this->execute('behat_mod_smoothlingua::primary_heading', ['Cedar fieldwork']);
        $this->execute('behat_mod_smoothlingua_submission::open_work', ['newshared']);
        $this->execute('behat_mod_smoothlingua_submission::input_value', ['1', 'sharedq', 'editable', '']);
    }

    /**
     * Наблюдает подлинное чтение Moodle Fragment и при необходимости задерживает доставку первого ответа.
     *
     * @param string|null $url Ссылка на состав, подлинный ответ которого нужно задержать.
     * @param bool $revision Нужно ли запомнить итог смены публикации после перехода.
     */
    private function observe_managed_read(?string $url, bool $revision = false): void {
        $installed = $this->browser_async(<<<'JS'
            const [target, revision, done] = arguments;
            require(['core/fragment', 'jquery'], (fragment, $) => {
                const expected = target ? new URL(target, location.href).searchParams.get('assignment') : null;
                const trace = window.slAssignmentRead = {request: null, ready: false, released: false};
                const load = fragment.loadFragment;
                fragment.loadFragment = function(...args) {
                    const native = load.apply(this, args);
                    if (trace.request || args[0] !== 'mod_smoothlingua' || args[1] !== 'managed_variant'
                            || (expected && args[3].assignment !== expected)) {
                        return native;
                    }
                    trace.request = args;
                    const delivered = target ? $.Deferred() : null;
                    native.done((html, js) => {
                        const template = document.createElement('template');
                        template.innerHTML = html;
                        const result = template.content.querySelector('[data-sl-fragment]');
                        const outcome = result?.dataset.slOutcome;
                        trace.ready = outcome === 'selected'
                            && (!expected || expected.split(',').some(pair => pair.split('.')[1] === result.dataset.slAssignmentId));
                        if (revision && outcome === 'refresh') {
                            sessionStorage.setItem('sl-assignment-native-refresh', outcome);
                        }
                        trace.release = () => {
                            delivered.resolve(html, js);
                            requestAnimationFrame(() => { trace.released = true; });
                        };
                    });
                    if (delivered) {
                        native.fail((...error) => delivered.reject(...error));
                        return delivered.promise();
                    }
                    return native;
                };
                done(true);
            });
            JS, [$url, $revision]);
        self::check($installed === true, 'The native Moodle Fragment reader could not be observed.');
    }

    /**
     * Читает адрес в браузере учащегося, сохраняя текущий документ при активном JavaScript.
     *
     * @param string $url Ранее выданный адрес либо заведомо отсутствующая работа.
     * @return array{status:int,text:string} Ответ Moodle.
     */
    private function browser_read(string $url): array {
        if ($this->running_javascript()) {
            $response = $this->browser_async(<<<'JS'
                const [href, done] = arguments;
                const url = new URL(href, location.href);
                if (url.origin !== location.origin) {
                    return done(null);
                }
                fetch(url, {cache: 'no-store'}).then(async response =>
                    done({status: response.status, text: await response.text()})).catch(() => done(null));
                JS, [$url]);
            self::check(is_array($response), 'The browser could not read the issued Moodle URL.');
            return $response;
        }
        $session = $this->getSession();
        $original = $session->getCurrentUrl();
        try {
            $session->visit((new moodle_url($url))->out(false));
            return ['status' => $session->getStatusCode(), 'text' => $session->getDriver()->getContent()];
        } finally {
            $session->visit($original);
        }
    }

    /**
     * Выполняет асинхронное наблюдение в действующем браузере.
     *
     * @param string $script Наблюдение JavaScript.
     * @param array $args Параметры WebDriver.
     * @return mixed Фактический результат браузера.
     */
    private function browser_async(string $script, array $args): mixed {
        return $this->getSession()->getDriver()->getWebDriver()->executeAsyncScript($script, $args);
    }

    /**
     * Возвращает строку ровно с указанным именем группы.
     *
     * @param string $name Имя группы Moodle.
     * @return NodeElement Строка состава.
     */
    private function row(string $name): NodeElement {
        $label = (new Escaper())->escapeLiteral($name);
        return $this->find('xpath', "//*[@data-sl-assignment-row][.//a[normalize-space(.)=$label]]");
    }

    /**
     * Сохраняет только отображаемые координаты состава.
     *
     * @param NodeElement $row Элемент списка составов.
     * @return array{id:string,branch:string,role:int,pass:int} Снимок контекста.
     */
    private function read_row(NodeElement $row): array {
        $text = $row->getText();
        self::check(preg_match('/\bRole (\d+)\b/', $text, $role) === 1
            && preg_match('/\bPass (\d+) of \d+\b/', $text, $pass) === 1,
            'The composition row did not name its role and pass.');
        $branch = $row->find('xpath', './div[1]/span[1]/*[@data-sl-card-title-text]')?->getText() ?? '';
        return [
            'id' => $row->getAttribute('data-assignment-id'), 'branch' => $branch, 'role' => (int) $role[1], 'pass' => (int) $pass[1],
        ];
    }

    /**
     * Проверяет сдвиг соседних проходов по порядку ветвей в авторском входе.
     *
     * @param array $earlier Снимок первого из сравниваемых проходов.
     * @param array $later Снимок второго из сравниваемых проходов.
     * @param list<string> $order Авторский порядок ветвей.
     */
    private function check_role_shift(array $earlier, array $later, array $order): void {
        $origin = array_search($earlier['branch'], $order, true);
        self::check($origin !== false && $earlier['id'] === $later['id'] && $later['pass'] === $earlier['pass'] + 1
            && $later['branch'] === $order[($origin + 1) % count($order)]
            && $later['role'] === 1 + ($earlier['role'] % count($order)),
            'The observed next role did not follow the authored sequence in the same composition.');
    }

    /**
     * Находит кнопку обмена в форме конкретного состава.
     *
     * @param string $name Имя группы.
     * @return NodeElement|null Доступная кнопка либо её отсутствие.
     */
    private function find_swap(string $name): ?NodeElement {
        $label = (new Escaper())->escapeLiteral($name);
        return $this->getSession()->getPage()->find(
            'xpath',
            "//*[@data-sl-assignment-row][.//a[normalize-space(.)=$label]]"
            . "//form[contains(@action,'assignmentaction.php')][input[@name='action' and @value='swap_roles']]"
            . "//button[@type='submit' and not(@disabled)]",
        );
    }

    /**
     * Открывает указанную авторским порядком работу в уже показанной ветви.
     *
     * @param string $number Номер видимой работы.
     * @return string Исходный ID работы для имеющихся шагов сдачи.
     */
    private function open_branch_work(string $number): string {
        $selector = json_encode(self::BRANCH_WORK, JSON_THROW_ON_ERROR);
        $index = (int) $number - 1;
        $source = $this->spin(
            fn(): mixed => $this->evaluate_script(
                "Array.from(document.querySelectorAll($selector)).filter(node => node.getClientRects().length)"
                . "[$index]?.dataset.slNodeSource ?? ''",
            ),
            exception: new RuntimeException("No visible work $number in the current branch."),
        );
        $this->execute('behat_mod_smoothlingua_submission::open_work', [$source]);
        return $source;
    }

    /**
     * Возвращает исходный ID виджета поля в уже раскрытой работе.
     *
     * @param string $source Исходный ID работы.
     * @return string Исходный ID виджета.
     */
    private function field_source(string $source): string {
        $field = $this->find(
            'css',
            '[data-sl-input-index="1"]',
            false,
            $this->find('css', '[data-sl-node-source="' . $source . '"]'),
        );
        return $field->find('xpath', './ancestor::*[@data-sl-node-source][1]')->getAttribute('data-sl-node-source');
    }

    /**
     * Открывает урок штатной навигацией от лица указанного учащегося.
     *
     * @param string $activity Имя элемента курса.
     * @param string $learner Логин учащегося.
     */
    private function open_as(string $activity, string $learner): void {
        $this->execute('behat_auth::i_log_out');
        $this->execute('behat_navigation::i_am_on_page_instance_logged_in_as', [$activity, 'smoothlingua activity', $learner]);
    }

    /**
     * Получает ID обычной группы внутри конкретного курса.
     *
     * @param string $name Имя группы Moodle.
     * @param string $course Короткое имя курса.
     * @return int ID группы.
     */
    private function moodle_group(string $name, string $course): int {
        global $DB;
        $courseid = $DB->get_field('course', 'id', ['shortname' => $course], MUST_EXIST);
        return (int) $DB->get_field('groups', 'id', ['courseid' => $courseid, 'name' => $name], MUST_EXIST);
    }

    /**
     * Прерывает шаг, если наблюдаемое состояние отличается от ожидаемого.
     *
     * @param bool $condition Проверенный результат.
     * @param string $message Контекст ошибки проверки.
     */
    private static function check(bool $condition, string $message): void {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
}
