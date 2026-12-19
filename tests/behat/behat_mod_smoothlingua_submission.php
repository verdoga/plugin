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

use Behat\Gherkin\Node\PyStringNode;
use Behat\Gherkin\Node\TableNode;
use Behat\Mink\Element\NodeElement;
use mod_smoothlingua\fixture_data;
use mod_smoothlingua\local\import\submissions;

require_once(__DIR__ . '/../fixture_data.php');

/**
 * Действия учащегося и наблюдения за подтверждённой работой.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_submission extends behat_base {
    /** @var array<string,mixed> Карта одной публикации из исходного ZIP. */
    private array $production = [];

    /** @var int Идентификатор импортированного элемента, выбранного картой. */
    private int $productioncm = 0;

    /** @var array<string,string> Два сеанса Moodle с разными cookie в тестовом браузере. */
    private array $learnercookies = [];

    /** @var list<string> Исходные UTC-даты принятой устной работы. */
    private array $firstspeakingdates = [];

    /** Проверяет наблюдение, независимо от настройки zend.assertions. */
    private function check(bool $valid, string $message): void {
        if (!$valid) {
            throw new RuntimeException($message);
        }
    }

    /** Проверяет, что подготовка пишет только в изолированное окружение Behat. */
    private function fixture_site(): void {
        global $CFG;
        $this->check(defined('BEHAT_TEST') && !empty($CFG->behat_prefix) && $CFG->prefix === $CFG->behat_prefix
            && $CFG->wwwroot === $CFG->behat_wwwroot, 'An initialised Moodle Behat site is required.');
    }

    /** Выбирает опубликованную ноду по исходному идентификатору и экранирует значение. */
    private function selector(string $source): string {
        return '[data-sl-node-source=' . json_encode($source, JSON_THROW_ON_ERROR) . ']';
    }

    /** Возвращает браузерный элемент по исходной ноде и относительному CSS-селектору. */
    private function element(string $source, string $selector): NodeElement {
        return $this->find('css', $selector, false, $this->find('css', $this->selector($source)));
    }

    /** Читает наблюдаемое состояние одной ноды и её собственных элементов. */
    private function observe(string $source, string $script, array $args = []): mixed {
        $selector = json_encode($this->selector($source), JSON_THROW_ON_ERROR);
        $values = json_encode($args, JSON_THROW_ON_ERROR);
        return $this->evaluate_script("(function(args) {
            const root = document.querySelector($selector);
            const visible = node => Boolean(node?.getClientRects().length && getComputedStyle(node).visibility === 'visible');
            const owned = selector => [...(root?.querySelectorAll(selector) ?? [])].filter(node =>
                node.closest('[data-sl-node-source]') === root);
            $script
        })($values)");
    }

    /** Открывает только собственную свёрнутую панель ноды. */
    private function open_disclosure(string $source): void {
        $open = $this->observe($source, <<<'JS'
            const toggle = owned('button[data-sl-disclosure]')[0];
            return toggle?.getAttribute('aria-expanded') === 'false';
        JS);
        if ($open) {
            $toggle = $this->element($source, 'button[data-sl-disclosure][aria-expanded="false"]');
            $this->ensure_node_is_visible($toggle);
            $toggle->focus();
            $this->execute('behat_general::i_press_named_key', ['', 'enter']);
        }
    }

    /**
     * @When /^I open SmoothLingua work "([a-z0-9-]+)"$/
     */
    public function open_work(string $source): void {
        $node = $this->find('css', $this->selector($source));
        $this->ensure_node_is_visible($node);
        $this->open_disclosure($source);
    }

    /**
     * @When /^I open the SmoothLingua Answers "([a-z0-9-]+)"$/
     */
    public function open_answers(string $source): void {
        $this->spin(
            fn(): bool => $this->observe($source, "return visible(root) && root.hasAttribute('data-sl-answer-key');"),
            exception: new RuntimeException("No visible Answers in $source."),
        );
        $this->open_disclosure($source);
    }

    /** Возвращает кнопку с точной видимой надписью в пределах её собственной области. */
    private function action(string $source, string $label): ?NodeElement {
        $title = (new \Behat\Mink\Selector\Xpath\Escaper())->escapeLiteral($label);
        $root = $this->find('css', $this->selector($source));
        $expression = ".//button[@data-sl-work-action][normalize-space(.)=$title]"
            . "[ancestor::*[@data-sl-node-source][1][@data-sl-node-source='$source']]";
        return $root->find('xpath', $expression);
    }

    /**
     * @When /^I activate "(Done|Done step|Done exercise|Next step|Redo|Redo step|Redo exercise|Готово|Завершить шаг|Завершить упражнение|Следующий шаг|Выполнить заново|Выполнить шаг заново|Выполнить упражнение заново)" in SmoothLingua work "([a-z0-9-]+)"$/
     */
    public function activate(string $label, string $source): void {
        $this->availability($label, 'available', $source);
        $this->action($source, $label)->click();
    }

    /**
     * @Then /^"(Done|Done step|Done exercise|Next step|Redo|Redo step|Redo exercise|Готово|Завершить шаг|Завершить упражнение|Следующий шаг|Выполнить заново|Выполнить шаг заново|Выполнить упражнение заново)" should be (available|unavailable) in SmoothLingua work "([a-z0-9-]+)"$/
     */
    public function availability(string $label, string $availability, string $source): void {
        $this->spin(fn(): bool => $this->observe($source, <<<'JS'
            const isAvailable = owned('button[data-sl-work-action]').some(button =>
                button.textContent.trim() === args[0] && visible(button) && !button.disabled);
            return isAvailable === args[1];
        JS, [$label, $availability === 'available']),
            exception: new RuntimeException("Unexpected availability of $label in $source."),
        );
    }

    /** Строит селектор нативного текстового поля в исходной позиции. */
    private function input_selector(string $index): string {
        return "input[type=text][data-sl-input-index='$index'], textarea[data-sl-input-index='$index']";
    }

    /**
     * @When /^I enter "([^"]*)" in input "([1-9][0-9]*)" of SmoothLingua node "([a-z0-9-]+)"$/
     */
    public function enter(string $value, string $index, string $source): void {
        $this->spin(fn(): bool => $this->observe($source, <<<'JS'
            const input = owned(args[0])[0];
            return visible(input) && !input.disabled && !input.readOnly;
        JS, [$this->input_selector($index)]),
            exception: new RuntimeException("Input $index in $source did not become editable."),
        );
        $this->element($source, $this->input_selector($index))->setValue($value);
    }

    /**
     * @Then /^SmoothLingua input "([1-9][0-9]*)" of "([a-z0-9-]+)" should be (editable|read-only) with value "([^"]*)"$/
     */
    public function input_value(string $index, string $source, string $mode, string $expected): void {
        $this->spin(fn(): bool => $this->observe($source, <<<'JS'
            const inputs = owned(args[0]);
            if (inputs.length === 1) {
                return visible(inputs[0]) && inputs[0].readOnly === args[1] && inputs[0].value === args[2];
            }
            if (!args[1] || args[3] !== '1' || inputs.length !== 0) return false;
            const answers = owned('[role=region][aria-labelledby] .smoothlingua-saved-response');
            const literal = node => node.nodeName === 'BR' ? '\n' : node.nodeType === Node.TEXT_NODE
                ? node.textContent : [...node.childNodes].map(literal).join('');
            return answers.length === 1 && visible(answers[0]) && literal(answers[0]).replace(/\u00a0/g, ' ') === args[2];
        JS, [$this->input_selector($index), $mode === 'read-only', $expected, $index]),
            exception: new RuntimeException("Unexpected value or readonly state for $source input $index."),
        );
    }

    /**
     * @Then /^the SmoothLingua textarea in "([a-z0-9-]+)" should be (editable|read-only) with exact text:$/
     */
    public function exact_textarea(string $source, string $mode, PyStringNode $text): void {
        $this->input_value('1', $source, $mode, (string) $text);
        $selector = $mode === 'editable' ? 'textarea[data-sl-input-index="1"]' : '.smoothlingua-saved-response';
        $this->ensure_node_is_visible($this->element($source, $selector));
    }

    /**
     * @Then /^SmoothLingua node "([a-z0-9-]+)" should have no feedback marks$/
     */
    public function no_marks(string $source): void {
        $this->check($this->observe($source, "return visible(root) && owned('[data-sl-work-mark]').length === 0;"),
            "Unexpected feedback marks in $source.");
    }

    /**
     * @Then /^SmoothLingua saved input "([1-9][0-9]*)" of "([a-z0-9-]+)" should show "([^"]*)" with mark "([^"]+)"$/
     */
    public function saved_input(string $index, string $source, string $value, string $mark): void {
        $this->check($this->observe($source, <<<'JS'
            const rows = owned(`[data-sl-work-history="field"][data-sl-history-input="${args[0]}"]`).filter(visible);
            if (rows.length !== 1) return false;
            const details = rows[0].querySelectorAll('.smoothlingua-saved-response');
            if (details.length !== 2) return false;
            const answer = details[1];
            const mark = rows[0].querySelector('[data-sl-work-mark]');
            return visible(answer) && answer.textContent === args[1] && visible(mark) && mark.textContent === args[2];
        JS, [$index, $value, $mark]), "Incorrect saved answer or mark in $source at input $index.");
    }

    /**
     * @Then /^SmoothLingua work "([a-z0-9-]+)" should show the score "([^"]+)"$/
     */
    public function score(string $source, string $expected): void {
        $this->spin(fn(): bool => $this->observe($source, <<<'JS'
            return owned('[data-sl-work-result]').some(result => visible(result) && result.textContent.trim() === args[0]);
        JS, [$expected]),
            exception: new RuntimeException("Unexpected visible score in $source; expected $expected."),
        );
    }

    /**
     * @Then /^SmoothLingua work "([a-z0-9-]+)" should show exactly one perfect result "([^"]+)" beside "([^"]+)"$/
     */
    public function perfect_result(string $source, string $expected, string $label): void {
        $this->spin(fn(): bool => $this->observe($source, <<<'JS'
            const messages = owned('[data-sl-work-perfect]');
            if (messages.length !== 1) return false;
            const message = messages[0];
            const button = message.previousElementSibling;
            const name = button?.getAttribute('aria-label') ?? '';
            return visible(message) && message.matches('span') && message.textContent === args[0]
                && message.tabIndex === -1 && message.closest('button') === null
                && visible(button) && button.matches('button[data-sl-work-action]')
                && ['redo', 'redostep'].includes(button.dataset.slWorkAction)
                && button.textContent.trim() === args[1] && name.startsWith(args[1] + ' — ') && !name.includes(args[0]);
        JS, [$expected, $label]), exception: new RuntimeException("Incorrect perfect-result structure for $source."));
    }

    /**
     * @Then /^SmoothLingua work "([a-z0-9-]+)" should have no perfect result$/
     */
    public function no_perfect_result(string $source): void {
        $this->check($this->observe($source, "return root !== null && owned('[data-sl-work-perfect]').length === 0;"),
            "Unexpected perfect result in $source.");
    }

    /**
     * @Then /^SmoothLingua work "([a-z0-9-]+)" should have perfect result "(none|Well done!|Отлично!)" for "([^"]+)"$/
     */
    public function expected_perfect_result(string $source, string $expected, string $label): void {
        if ($expected === 'none') {
            $this->no_perfect_result($source);
        } else {
            $this->perfect_result($source, $expected, $label);
        }
    }

    /**
     * @When /^I finish SmoothLingua work "([a-z0-9-]+)" if "Done exercise" is offered$/
     */
    public function finish_if_needed(string $source): void {
        $this->spin(fn(): bool => $this->observe($source, <<<'JS'
            return owned('button[data-sl-work-action]').some(button =>
                visible(button) && !button.disabled && ['submit', 'redo'].includes(button.dataset.slWorkAction));
        JS), exception: new RuntimeException("No final work action for $source."));
        $button = $this->action($source, 'Done exercise');
        if ($button !== null && $button->isVisible() && !$button->hasAttribute('disabled')) {
            $button->click();
        }
    }

    /**
     * @When /^I advance SmoothLingua work "([a-z0-9-]+)" to "([a-z0-9-]+)" if a next step is offered$/
     */
    public function advance_if_needed(string $first, string $last): void {
        $this->spin(fn(): bool => $this->observe($first, <<<'JS'
            const finalStep = document.querySelector('[data-sl-node-source="' + args[0] + '"]');
            return owned('button[data-sl-work-action="nextstep"]').some(button => visible(button) && !button.disabled)
                || [...(finalStep?.querySelectorAll('button[data-sl-work-action="check"]') ?? [])]
                    .some(button => visible(button) && !button.disabled);
        JS, [$last]), exception: new RuntimeException("No way to advance from $first to $last."));
        $button = $this->action($first, 'Next step');
        if ($button !== null && $button->isVisible() && !$button->hasAttribute('disabled')) {
            $button->click();
        }
    }

    /**
     * @Then /^SmoothLingua ordering heading "([a-z0-9-]+)" should be "([^"]+)" and no separate score$/
     */
    public function ordering_heading(string $source, string $title): void {
        $this->spin(fn(): bool => $this->observe($source, <<<'JS'
            const headings = owned('[data-sl-ordering-heading]');
            const heading = headings[0];
            const results = owned('[data-sl-work-result]');
            return headings.length === 1 && visible(heading) && heading.matches('h6[id]')
                && heading.querySelector('[data-sl-ordering-heading-text]')?.textContent.trim() === args[0]
                && results.length === 0;
        JS, [$title]), exception: new RuntimeException("Incorrect local ordering heading or result for $source."));
    }

    /**
     * Проверяет собственный внешний H4 самостоятельного ordering.
     *
     * @param string $source Исходный идентификатор карточки.
     * @param string $title Точный видимый текст её заголовка.
     * @Then /^the standalone SmoothLingua ordering "([a-z0-9-]+)" should have the H4 title "([^"]+)"$/
     */
    public function standalone_ordering_heading(string $source, string $title): void {
        $this->check($this->observe($source, <<<'JS'
            const headings = owned('h4');
            const caption = headings[0]?.querySelector('[data-sl-card-title-text]');
            return headings.length === 1 && visible(headings[0]) && visible(caption)
                && root.matches('[data-sl-widget][data-sl-work-owner]') && owned('[data-sl-ordering]').length === 1
                && caption.textContent.trim() === args[0];
        JS, [$title]), "The visible H4 title of $source should be $title.");
    }

    /**
     * @Then /^the SmoothLingua question "([a-z0-9-]+)" should have the mark "([^"]+)" beside its H6 label$/
     */
    public function question_mark(string $source, string $expected): void {
        $this->check($this->observe($source, <<<'JS'
            const headings = owned('h6');
            if (headings.length !== 1 || !visible(headings[0])) return false;
            const labels = [...headings[0].querySelectorAll('label[for]')];
            const marks = [...headings[0].querySelectorAll('[data-sl-work-mark]')];
            const input = document.getElementById(labels[0]?.htmlFor);
            return labels.length === 1 && marks.length === 1 && visible(marks[0]) && !labels[0].contains(marks[0])
                && marks[0].textContent.trim() === args[0] && marks[0].id
                && input?.matches('input[type=text][readonly]') && !headings[0].contains(input)
                && input.getAttribute('aria-describedby')?.split(/\s+/).includes(marks[0].id);
        JS, [$expected]), "Question mark did not match its native input in $source.");
    }

    /**
     * @Then /^SmoothLingua choice headings in "([a-z0-9-]+)" should have these marks:$/
     */
    public function choice_heading_marks(string $source, TableNode $table): void {
        $marks = array_column($table->getHash(), 'mark');
        $this->check($this->observe($source, <<<'JS'
            const fields = owned('fieldset[data-sl-input-index]');
            return fields.length === args.length && fields.every((field, index) => {
                const headings = field.querySelectorAll(':scope > legend > h6');
                const marks = headings[0]?.querySelectorAll('[data-sl-work-mark]');
                return headings.length === 1 && marks.length === 1 && visible(marks[0])
                    && marks[0].textContent.trim() === args[index];
            });
        JS, $marks), "Choice marks in $source did not appear in the group heading.");
    }

    /**
     * @Then /^SmoothLingua work "([a-z0-9-]+)" should have no score$/
     */
    public function no_score(string $source): void {
        $this->check($this->observe($source, <<<'JS'
            return visible(root) && owned('[data-sl-work-result]').every(result => !visible(result) || !result.textContent.includes('%'));
        JS), "Unexpected percentage in $source.");
    }

    /**
     * @Then /^SmoothLingua work "([a-z0-9-]+)" should be (completed|not completed)$/
     */
    public function completed(string $source, string $state): void {
        $this->spin(fn(): bool => $this->observe($source,
            'return visible(root) && root.dataset.slCompleted === args[0];', [$state === 'completed' ? 'true' : 'false']),
            exception: new RuntimeException("Unexpected work completion for $source."));
    }

    /**
     * @Then /^SmoothLingua node "([a-z0-9-]+)" should be hidden$/
     */
    public function hidden(string $source): void {
        $this->check($this->observe($source, 'return !visible(root);'), "SmoothLingua node $source is visible.");
    }

    /**
     * @Then /^SmoothLingua step "([a-z0-9-]+)" should own the focus$/
     */
    public function step_focus(string $source): void {
        $this->spin(fn(): bool => $this->observe($source, <<<'JS'
            return visible(root) && root.hasAttribute('data-sl-active-work-step')
                && root.contains(document.activeElement)
                && document.activeElement.matches('h4,h5,h6,button[data-sl-work-action],button[data-sl-title]');
        JS),
            exception: new RuntimeException("Focus did not reach active step $source."),
        );
    }

    /** Проверяет адресную текстовую отметку, связанную с нативным полем. */
    private function text_mark(string $source, string $index, string $mark): void {
        $this->spin(fn(): bool => $this->observe($source, <<<'JS'
            const input = owned(args[0])[0];
            const ids = (input?.getAttribute('aria-describedby') ?? '').split(/\s+/);
            const marks = owned('[data-sl-work-mark]').filter(mark => ids.includes(mark.id));
            return visible(input) && marks.length === 1 && marks[0].id === input.id + '-mark'
                && visible(marks[0]) && marks[0].textContent.trim() === args[1];
        JS, [$this->input_selector($index), $mark]),
            exception: new RuntimeException("No $mark mark for $source input $index."),
        );
    }

    /**
     * @Then /^the SmoothLingua text feedback should match:$/
     */
    public function text_feedback(TableNode $table): void {
        foreach ($table->getHash() as $row) {
            $this->text_mark($row['node'], $row['input'], $row['mark']);
            if (array_key_exists('value', $row)) {
                $this->input_value($row['input'], $row['node'], 'read-only', $row['value']);
            }
        }
    }

    /**
     * @When /^I enter the SmoothLingua submission input "([a-z0-9_]+)"$/
     */
    public function external_inputs(string $case): void {
        foreach ($this->normalization_inputs($case) as $row) {
            $this->enter($row['value'], '1', $row['node']);
        }
    }

    /**
     * @Then /^the saved SmoothLingua fields should match submission input "([a-z0-9_]+)"$/
     */
    public function assert_external_inputs(string $case): void {
        foreach ($this->normalization_inputs($case) as $row) {
            $this->input_value('1', $row['node'], 'read-only', $row['value']);
        }
    }

    /** Читает исходный пользовательский ввод, сохраняя Unicode и крайние пробелы. */
    private function normalization_inputs(string $case): array {
        $key = 'behat/submission/normalization-input.json';
        $rows = fixture_data::cases($key, [$case])[$case];
        $this->check(is_array($rows) && array_is_list($rows) && count($rows) === 7, "Unexpected input shape for $case.");
        foreach ($rows as $row) {
            $this->check(is_string($row['node'] ?? null) && is_string($row['value'] ?? null), "Invalid row for $case.");
        }
        return $rows;
    }

    /**
     * @When /^I choose option "([1-9][0-9]*)" for input "([1-9][0-9]*)" of SmoothLingua node "([a-z0-9-]+)"$/
     */
    public function choose(string $choice, string $input, string $source): void {
        $radio = $this->element($source, "fieldset[data-sl-input-index='$input'] input[data-sl-choice-index='$choice']");
        $this->ensure_node_is_visible($radio);
        $radio->click();
    }

    /**
     * @When /^I choose original options "([1-9][0-9]*(?:,[1-9][0-9]*)*)" of SmoothLingua node "([a-z0-9-]+)"$/
     */
    public function choices(string $choices, string $source): void {
        foreach (explode(',', $choices) as $choice) {
            $this->choose($choice, '1', $source);
        }
    }

    /**
     * @Then /^only original options "([1-9][0-9]*(?:,[1-9][0-9]*)*)" should be selected for input "([1-9][0-9]*)" of "([a-z0-9-]+)"$/
     */
    public function selected_choices(string $choices, string $input, string $source): void {
        $actual = $this->observe($source, <<<'JS'
            return owned(`fieldset[data-sl-input-index="${args[0]}"] input[data-sl-choice-index]:checked`)
                .map(item => item.dataset.slChoiceIndex).sort();
        JS, [$input]);
        $expected = explode(',', $choices);
        sort($expected, SORT_STRING);
        $this->check($actual === $expected, "Incorrect radio or checkbox selection in $source input $input.");
    }

    /**
     * @Given /^I reverse the visible radio instances in SmoothLingua node "([a-z0-9-]+)"$/
     */
    public function reverse_radios(string $source): void {
        $this->check($this->observe($source, <<<'JS'
            const options = owned('input[type=radio]');
            if (options.length !== 3 || options.some(option => !visible(option))) return false;
            const containers = options.map(option => option.parentElement);
            if (!containers.every(container => container.parentElement === containers[0].parentElement)) return false;
            [...options].sort((a, b) => Number(b.dataset.slChoiceIndex) - Number(a.dataset.slChoiceIndex))
                .forEach(option => option.parentElement.parentElement.append(option.parentElement));
            return owned('input[type=radio]').map(radio => radio.dataset.slChoiceIndex).join(',') === '3,2,1';
        JS), "Radio instances in $source could not be visually reordered.");
    }

    /**
     * @Then /^the SmoothLingua group feedback in "([a-z0-9-]+)" should match:$/
     */
    public function group_feedback(string $source, TableNode $table): void {
        foreach ($table->getHash() as $row) {
            $this->check($this->observe($source, <<<'JS'
                const [index, choice, expected] = args;
                const group = owned(`fieldset[data-sl-input-index="${index}"]`)[0];
                if (!group) return false;
                if (!choice) {
                    const marks = group.querySelectorAll(':scope > legend > h6 > [data-sl-work-mark]');
                    return marks.length === 1 && visible(marks[0]) && marks[0].textContent.trim() === expected;
                }
                const field = group.querySelector(`input[data-sl-choice-index="${choice}"]`);
                const id = field?.id ? field.id + '-mark' : '';
                const mark = id ? document.getElementById(id) : null;
                const descriptions = (field?.getAttribute('aria-describedby') ?? '').split(/\s+/);
                return descriptions.includes(id) && visible(mark) && group.contains(mark)
                    && mark.hasAttribute('data-sl-work-mark') && mark.textContent.trim() === expected;
            JS, [$row['input'], $row['choice'], $row['mark']]), "Choice feedback did not match $source input {$row['input']}.");
        }
    }

    /**
     * @Then /^the read-only SmoothLingua choices in "([a-z0-9-]+)" should match:$/
     */
    public function readonly_choices(string $source, TableNode $table): void {
        $actual = $this->observe($source, <<<'JS'
            const marks = owned('[data-sl-work-mark]');
            const readDescriptions = control => {
                const ids = (control.getAttribute('aria-describedby') ?? '').split(/\s+/).filter(Boolean);
                return marks.filter(mark => visible(mark) && ids.includes(mark.id));
            };
            const groups = owned('fieldset[data-sl-input-index]');
            if (!visible(root) || groups.length === 0 || groups.some(group => !visible(group))) return null;
            const marksRead = [];
            const rows = [];
            for (const group of groups) {
                const options = [...group.querySelectorAll('input[data-sl-choice-index]')]
                    .sort((a, b) => Number(a.dataset.slChoiceIndex) - Number(b.dataset.slChoiceIndex));
                if (options.length === 0 || options.some(option => !visible(option) || !option.disabled)) return null;
                const heading = group.querySelector(':scope > legend > h6');
                const headingMarks = [...(heading?.querySelectorAll(':scope > [data-sl-work-mark]') ?? [])];
                if (!visible(heading) || headingMarks.length > 1 || headingMarks.some(mark => !visible(mark))) return null;
                const groupMarks = [...headingMarks, ...readDescriptions(group)];
                const optionMarks = options.flatMap(option => readDescriptions(option).map(mark => ({option, mark})));
                if (groupMarks.some(mark => !group.contains(mark)) ||
                        optionMarks.some(({option, mark}) => !group.contains(mark) || mark.id !== option.id + '-mark')) {
                    return null;
                }
                const selected = options.filter(option => option.checked);
                marksRead.push(...groupMarks, ...optionMarks.map(({mark}) => mark));
                rows.push([
                    group.dataset.slInputIndex,
                    selected.map(option => option.dataset.slChoiceIndex).join(','),
                    selected.map(option => option.labels[0]?.textContent.trim()).join('/'),
                    groupMarks.map(mark => mark.textContent.trim()).join('/'),
                    optionMarks.map(({option, mark}) => `${option.dataset.slChoiceIndex} ${mark.textContent.trim()}`).join('/'),
                ]);
            }
            return marksRead.length === marks.length && new Set(marksRead).size === marks.length ? rows : null;
        JS);
        $expected = array_slice($table->getRows(), 1);
        $this->check($actual === $expected, "Unexpected read-only choices or feedback in $source: " . json_encode($actual));
    }

    /**
     * @Then /^the SmoothLingua multiple choice "([a-z0-9-]+)" should show "(complete|missing|excess)"$/
     */
    public function multiple_feedback(string $source, string $kind): void {
        $actual = $this->observe($source, <<<'JS'
            const information = owned('[data-sl-work-mark]').filter(visible);
            const choices = owned('input[data-sl-choice-index]').sort((a, b) => a.dataset.slChoiceIndex - b.dataset.slChoiceIndex);
            return [
                information.some(mark => mark.textContent.trim() === 'The selection is incomplete.'),
                choices.map(choice => {
                    const mark = document.getElementById(choice.id + '-mark');
                    return visible(mark) ? mark.textContent.trim() : null;
                }),
            ];
        JS);
        $expected = match ($kind) {
            'complete' => [false, ['Correct', 'Correct', null]],
            'missing' => [true, ['Correct', null, null]],
            'excess' => [false, ['Correct', 'Correct', 'Incorrect']],
        };
        $this->check($actual === $expected, "Incorrect per-option feedback for $kind in $source.");
    }

    /**
     * @When /^I place original SmoothLingua items "([0-9:,]+)" in "([a-z0-9-]+)"$/
     */
    public function ordering_place(string $placements, string $source): void {
        foreach (explode(',', $placements) as $placement) {
            [$item, $position] = explode(':', $placement, 2);
            $this->ordering_key($source, "[data-sl-ordering-item='$item'] > button[data-sl-ordering-select]");
            $this->ordering_key($source, "[data-sl-ordering-destination='$position'] > button[data-sl-ordering-target]");
        }
    }

    /**
     * @When /^I arrange these SmoothLingua ordering widgets:$/
     */
    public function arrange_ordering_widgets(TableNode $table): void {
        foreach ($table->getHash() as $row) {
            if ($row['positions'] !== '') {
                $this->ordering_place($row['positions'], $row['node']);
            }
        }
    }

    /**
     * @When /^I enter the "(exact|inexact)" standalone response in SmoothLingua work "(perfect-[a-z]+)"$/
     */
    public function standalone_response(string $kind, string $source): void {
        $exact = $kind === 'exact';
        match ($source) {
            'perfect-question', 'perfect-inline' => $this->enter($exact ? 'cedar' : 'willow', '1', $source),
            'perfect-single' => $this->choose($exact ? '1' : '2', '1', $source),
            'perfect-multiple' => $this->choices($exact ? '1,2' : '1', $source),
            'perfect-matching' => $this->matching_response($source, $exact),
            'perfect-numbered' => $this->ordering_place($exact ? '1:1,2:2' : '1:1', $source),
            'perfect-named' => $this->ordering_place($exact ? '1:1,2:1' : '1:1', $source),
            default => throw new RuntimeException('Unknown standalone fixture source.'),
        };
    }

    /**
     * Заполняет пары по исходным адресам, оставляя последнюю пустой для неполной сдачи.
     *
     * @param string $source Исходный идентификатор виджета.
     * @param bool $exact Заполнить также последнюю пару.
     */
    private function matching_response(string $source, bool $exact): void {
        $this->choose('1', '1', $source);
        $this->choose('1', '2', $source);
        if ($exact) {
            $this->choose('2', '3', $source);
        }
    }

    /** Активирует нативную кнопку раскладки клавишей Space. */
    private function ordering_key(string $source, string $selector): void {
        $element = $this->element($source, $selector);
        $this->ensure_node_is_visible($element);
        $element->focus();
        $this->execute('behat_general::i_press_named_key', ['', 'space']);
    }

    /**
     * @Then /^the SmoothLingua ordering "([a-z0-9-]+)" should show "([0-9,\/\-]+)"$/
     */
    public function ordering_layout(string $source, string $layout): void {
        $actual = $this->observe($source, <<<'JS'
            return owned('[data-sl-ordering-destination]').map(position =>
                [...position.querySelectorAll('[data-sl-ordering-item]')].map(item => item.dataset.slOrderingItem)
                    .join(',') || '-').join('/');
        JS);
        $this->check($actual === $layout, "Unexpected ordering layout in $source.");
    }

    /**
     * @Then /^the read-only SmoothLingua ordering in "([a-z0-9-]+)" should have these addresses:$/
     */
    public function readonly_ordering(string $source, TableNode $table): void {
        $actual = $this->observe($source, <<<'JS'
            const widget = owned('[data-sl-ordering][data-sl-ordering-editable="false"]')[0];
            if (!visible(widget) || widget.querySelector('button')) return null;
            const byNumber = property => (a, b) => Number(a.dataset[property]) - Number(b.dataset[property]);
            const itemRows = owned('[data-sl-ordering-item]').sort(byNumber('slOrderingItem')).map(item => [
                `item ${item.dataset.slOrderingItem}`,
                item.querySelector(':scope > span')?.textContent.trim() ?? '',
                item.closest('[data-sl-ordering-destination]')?.dataset.slOrderingDestination ?? 'bank',
                [...item.querySelectorAll(':scope > [data-sl-work-mark]')].filter(visible)
                    .map(mark => mark.textContent.trim()).join('/'),
            ]);
            const placeRows = owned('[data-sl-ordering-destination]').sort(byNumber('slOrderingDestination')).map(place => [
                `position ${place.dataset.slOrderingDestination}`,
                place.dataset.slOrderingName,
                '',
                [...place.querySelectorAll(':scope > [data-sl-work-mark]')].filter(visible)
                    .map(mark => mark.textContent.trim()).join('/'),
            ]);
            const rows = [...itemRows, ...placeRows];
            const marksRead = rows.reduce((total, row) => total + (row[3] ? row[3].split('/').length : 0), 0);
            return marksRead === owned('[data-sl-work-mark]').length ? rows : null;
        JS);
        $expected = array_slice($table->getRows(), 1);
        $this->check($actual === $expected, "Unexpected read-only ordering or feedback in $source: " . json_encode($actual));
    }

    /**
     * @When /^I exercise the numbered SmoothLingua ordering controls in "([a-z0-9-]+)"$/
     */
    public function exercise_numbered_ordering(string $source): void {
        $item = '[data-sl-ordering-item="1"] > button[data-sl-ordering-select]';
        $this->ordering_key($source, $item);
        $this->execute('behat_general::i_press_named_key', ['', 'escape']);
        $this->check($this->element($source, $item)->getAttribute('aria-pressed') === 'false', 'Escape retained the selection.');
        $this->ordering_key($source, $item);
        $this->ordering_key($source, $item);
        $this->check($this->element($source, $item)->getAttribute('aria-pressed') === 'false', 'Re-activation retained the selection.');
        $this->ordering_place('1:1,2:2,1:2', $source);
        $this->ordering_layout($source, '2/1');
        $this->ordering_key($source, $item);
        $this->ordering_key($source, 'button[data-sl-ordering-return]');
        $this->ordering_layout($source, '2/-');
        $this->ordering_place('1:1', $source);
        $this->ordering_layout($source, '1/-');
        $this->ordering_key($source, 'button[data-sl-ordering-reset]');
        $this->ordering_layout($source, '-/-');
        $this->check($this->observe($source, <<<'JS'
            return owned('[data-sl-ordering-bank] [data-sl-ordering-item]').length === 2
                && owned('[data-sl-ordering-status]')[0]?.textContent.trim() === 'Unassigned items: 2';
        JS), 'The reset did not restore both authored instances to the bank.');
    }

    /**
     * @Then /^the SmoothLingua numbered feedback in "([a-z0-9-]+)" should show "(full|partial)"$/
     */
    public function numbered_feedback(string $source, string $kind): void {
        $actual = $this->observe($source, <<<'JS'
            const itemMarks = owned('[data-sl-ordering-item]').map(item => {
                const mark = item.querySelector('[data-sl-work-mark]');
                return [item.dataset.slOrderingItem, visible(mark) ? mark.textContent.trim() : null];
            }).sort();
            const emptyMark = owned('[data-sl-ordering-destination="2"] > [data-sl-work-mark]')[0];
            return [itemMarks, visible(emptyMark) ? emptyMark.textContent.trim() : null];
        JS);
        $expected = $kind === 'full'
            ? [[['1', 'Correct'], ['2', 'Correct']], null]
            : [[['1', 'Correct'], ['2', 'Missing']], 'Missing'];
        $this->check($actual === $expected, "Incorrect addressed item or empty-position feedback in $source.");
    }

    /**
     * @When /^I enter the SmoothLingua erroneous definition input "(bad-question|bad-matching)"$/
     */
    public function erroneous_input(string $source): void {
        if ($source === 'bad-question') {
            $this->enter('cedar', '1', $source);
            return;
        }
        $this->choose('1', '1', $source);
    }

    /**
     * @Then /^the SmoothLingua erroneous definition input "(bad-question|bad-matching)" should remain in the form$/
     */
    public function retained_input(string $source): void {
        if ($source === 'bad-question') {
            $this->input_value('1', $source, 'editable', 'cedar');
            return;
        }
        $this->selected_choices('1', '1', $source);
    }

    /**
     * @Then /^SmoothLingua work "([a-z0-9-]+)" should show the submission feedback "lessonerror"$/
     */
    public function definition_feedback(string $source): void {
        $feedback = get_string('playerworklessonerror', 'mod_smoothlingua');
        $this->spin(fn(): bool => $this->observe($source, <<<'JS'
            return owned('[data-sl-work-feedback]').some(node => visible(node) && node.textContent.includes(args[0]));
        JS, [$feedback]),
            exception: new RuntimeException("No localized lesson error for $source."),
        );
    }

    /** Проверяет видимость собственного элемента обратной связи. */
    private function feedback_control(string $source, string $selector): NodeElement {
        $this->spin(fn(): bool => $this->observe($source, 'return owned(args[0]).some(visible);', [$selector]),
            exception: new RuntimeException("Expected a visible $selector in $source."));
        return $this->element($source, $selector);
    }

    /**
     * @Then /^SmoothLingua work "([a-z0-9-]+)" should offer the current lesson$/
     */
    public function current_lesson(string $source): void {
        $this->feedback_control($source, '[data-sl-work-refresh]');
    }

    /**
     * @When /^I follow the current SmoothLingua lesson from work "([a-z0-9-]+)"$/
     */
    public function follow_current_lesson(string $source): void {
        $this->feedback_control($source, '[data-sl-work-refresh]')->click();
    }

    /**
     * Проверяет завершение единственной страницы в выделенной статистике.
     *
     * @Then /^the SmoothLingua statistics should report "(0|1)" of 1 completed pages$/
     */
    public function completed_page_statistics(string $completed): void {
        $this->spin(fn(): bool => $this->evaluate_script(<<<JS
            (() => {
                const stats = document.querySelectorAll('dl[data-sl-statistics]');
                const terms = [...(stats[0]?.querySelectorAll(':scope > dt') ?? [])];
                const pages = terms.find(term => term.textContent.trim() === 'Completed pages');
                return stats.length === 1 && pages?.nextElementSibling?.textContent.trim() === '$completed of 1';
            })()
        JS), exception: new RuntimeException("The completed page statistics should report $completed of 1."));
    }

    /**
     * Сохраняет шаг старых назначенных сценариев при переносе счётчика в статистику.
     *
     * @Then /^SmoothLingua page "([^"]+)" should be (completed|not completed) in both page navigations$/
     */
    public function navigation_completion(string $title, string $state): void {
        $this->execute('behat_mod_smoothlingua::page_heading', [$title]);
        $this->completed_page_statistics($state === 'completed' ? '1' : '0');
    }

    /**
     * @When /^I submit SmoothLingua speaking evidence "(text|voice)" named "([^"]+)"$/
     */
    public function submit_speaking_evidence(string $kind, string $text): void {
        if ($kind === 'text') {
            $this->execute('behat_mod_smoothlingua_speaking::send_text', [$text]);
            return;
        }
        $before = $this->accepted_voice_sources();
        $this->click_recording_control('[data-speaking-record]');
        $this->click_recording_control('[data-speaking-stop]');
        $this->spin(fn(): bool => $this->evaluate_script(<<<'JS'
            (() => {
                const preview = document.querySelector('audio[data-speaking-preview]');
                return preview && !preview.hidden && preview.src.startsWith('blob:');
            })()
        JS), exception: new RuntimeException('The browser did not produce a voice preview.'));
        $this->click_recording_control('[data-speaking-send]');
        $voiceurl = $this->spin(function () use ($before): ?string {
            $new = array_diff($this->accepted_voice_sources(), $before);
            return count($new) === 1 ? reset($new) : null;
        }, exception: new RuntimeException('An accepted voice attachment did not appear in the chat.'));

        $driver = $this->getSession()->getDriver()->getWebDriver();
        $readable = $driver->executeAsyncScript(<<<'JS'
            const [url, done] = arguments;
            fetch(url, {method: 'HEAD', cache: 'no-store', redirect: 'error'}).then(response => {
                const type = response.headers.get('Content-Type');
                done(response.status === 200 && ['audio/webm', 'audio/mp4'].includes(type)
                    && Number(response.headers.get('Content-Length')) > 0);
            }).catch(() => done(false));
            JS, [$voiceurl]);
        $this->check($readable === true, 'The accepted voice attachment was not readable in its chat.');
    }

    /**
     * Читает адреса видимых записей из принятой истории и сверяет связь с номером реплики.
     *
     * @return list<string> Адреса голосовых сообщений в текущем чате.
     */
    private function accepted_voice_sources(): array {
        return $this->evaluate_script(<<<'JS'
            (() => [...document.querySelectorAll('[data-speaking-history] article[data-speaking-message] > audio[controls][src]')]
                .filter(audio => {
                    const url = new URL(audio.src, location.href);
                    const message = audio.parentElement.dataset.speakingMessage;
                    return audio.getClientRects().length > 0 && url.origin === location.origin
                        && url.pathname.endsWith('/mod/smoothlingua/speakingvoice.php')
                        && /^[1-9][0-9]*$/.test(message) && url.searchParams.get('messageid') === message;
                })
                .map(audio => audio.src))()
            JS);
    }

    /**
     * Активирует нативный элемент записи после снятия состояния ожидания.
     *
     * @param string $selector Маркер элемента формы чата.
     */
    private function click_recording_control(string $selector): void {
        $button = $this->find('css', $selector);
        $this->spin(fn(): bool => $button->isVisible() && !$button->hasAttribute('disabled'),
            exception: new RuntimeException('The speaking control is not ready: ' . $selector));
        $button->click();
    }

    /**
     * @Then /^I remember the first accepted SmoothLingua speaking dates$/
     */
    public function remember_speaking_dates(): void {
        $dates = $this->speaking_date_values();
        $this->check(count($dates) === 3 && count(array_unique($dates)) === 1,
            'The initial start, completion and latest speaking dates should coincide.');
        $this->firstspeakingdates = $dates;
    }

    /**
     * @When /^the next SmoothLingua speaking submission can receive a distinct date$/
     */
    public function wait_for_later_speaking_second(): void {
        $first = $this->firstspeakingdates[2] ?? '';
        $this->check($first !== '', 'No initial speaking date has been recorded.');
        $this->spin(fn(): bool => strcmp(gmdate('Y-m-d\TH:i:s\Z'), $first) > 0,
            exception: new RuntimeException('Moodle time has not advanced past the first accepted speaking submission.'));
    }

    /**
     * @Then /^the SmoothLingua speaking dates should keep the original start and completion with a new latest submission$/
     */
    public function compare_speaking_dates(): void {
        $dates = $this->speaking_date_values();
        $first = $this->firstspeakingdates;
        $this->check(count($first) === 3 && count($dates) === 3 && $dates[0] === $first[0] && $dates[1] === $first[1]
            && strcmp($dates[2], $first[2]) > 0, 'Expected the next accepted proof to update only the latest submission date.');
    }

    /** @return list<string> Канонические даты статистики в порядке начала, завершения и последней сдачи. */
    private function speaking_date_values(): array {
        $dates = [];
        foreach ($this->getSession()->getPage()->findAll('css', 'dl[data-sl-statistics] dd > time[datetime]') as $time) {
            $date = $time->getAttribute('datetime');
            $this->check(is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $date) === 1,
                'Invalid UTC date in the speaking statistics.');
            $dates[] = $date;
        }
        return $dates;
    }

    /**
     * @Given /^SmoothLingua activity "([A-Z0-9]+)" uses automatic completion for "(all tasks|view|none)"$/
     */
    public function completion_fixture(string $activity, string $rule): void {
        global $DB;
        $this->fixture_site();
        $cm = $this->get_cm_by_activity_name('smoothlingua', $activity);
        if ($rule === 'none') {
            $this->check((int) $cm->completion === COMPLETION_TRACKING_NONE, 'Theory unexpectedly tracks completion by default.');
            return;
        }
        $DB->update_record('course_modules', [
            'id' => $cm->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionview' => (int) ($rule === 'view'),
        ]);
        $DB->set_field('smoothlingua', 'completionalltasks', (int) ($rule === 'all tasks'), ['id' => $cm->instance]);
        rebuild_course_cache((int) $cm->course, true);
    }

    /**
     * @Then /^the stock Moodle completion report should show "([^"]+)" for "([^"]+)" as "(untracked|completed)"$/
     */
    public function completion_report(string $activity, string $user, string $state): void {
        if ($state === 'untracked') {
            $this->execute('behat_general::should_not_exist_in_the',
                [$activity, 'text', '#completion-progress thead', 'css_element']);
            return;
        }
        $this->execute('behat_general::should_exist_in_the',
            ["$user, $activity: Completed", 'icon', $user, 'table_row']);
    }

    /** Параметры запроса истории в пределах элемента и указанного пользователя. */
    private function attempt_scope(string $activity, string $user): array {
        global $DB;
        $cm = $this->get_cm_by_activity_name('smoothlingua', $activity);
        $lesson = $DB->get_field('smoothlingua', 'lessonid', ['id' => $cm->instance], MUST_EXIST);
        return ['lessonid' => $lesson, 'userid' => $DB->get_field('user', 'id', ['username' => $user], MUST_EXIST)];
    }

    /**
     * @Then /^SmoothLingua has "(\d+)" submitted attempts for "([^"]+)" in activity "([^"]+)"$/
     */
    public function submitted_attempts(string $count, string $user, string $activity): void {
        global $DB;
        $params = $this->attempt_scope($activity, $user);
        $actual = $DB->count_records_sql(
            'SELECT COUNT(*)
               FROM {smoothlingua_attempt} attempt
               JOIN {smoothlingua_node} ownernode ON ownernode.id = attempt.nodeid
              WHERE ownernode.lessonid = :lessonid AND attempt.userid = :userid AND attempt.timesubmitted IS NOT NULL',
            $params,
        );
        $this->check($actual === (int) $count, "Expected $count submitted attempts in $activity; observed $actual.");
    }

    /**
     * Проверяет сохранённые счётчики. Метка NULL в таблице означает отсутствие счётчика.
     *
     * @Then /^SmoothLingua activity "([^"]+)" should have these saved scores for "([^"]+)":$/
     */
    public function saved_scores(string $activity, string $user, TableNode $table): void {
        global $DB;
        $params = $this->attempt_scope($activity, $user);
        $actual = $DB->get_records_sql(
            'SELECT attempt.id, SUM(response.correctunits) AS correct, SUM(response.totalunits) AS total
               FROM {smoothlingua_attempt} attempt
               JOIN {smoothlingua_node} ownernode ON ownernode.id = attempt.nodeid
               JOIN {smoothlingua_response} response ON response.attemptid = attempt.id
              WHERE ownernode.lessonid = :lessonid AND attempt.userid = :userid AND attempt.timesubmitted IS NOT NULL
           GROUP BY attempt.id
           ORDER BY attempt.id',
            $params,
        );
        $scores = array_map(static fn(stdClass $row): array => [
            'correct' => $row->correct === null ? 'NULL' : (string) $row->correct,
            'total' => $row->total === null ? 'NULL' : (string) $row->total,
        ], array_values($actual));
        $expected = $table->getHash();
        $this->check($scores === $expected, "Saved attempt scores for $activity do not match. Expected "
            . json_encode($expected, JSON_THROW_ON_ERROR) . ', observed ' . json_encode($scores, JSON_THROW_ON_ERROR) . '.');
    }

    /**
     * @Given /^I observe SmoothLingua submission requests$/
     */
    public function observe_requests(): void {
        $this->request_observer('');
    }

    /**
     * @Given /^I interrupt the next SmoothLingua submission "(before delivery|after commit)"$/
     */
    public function interrupt_request(string $when): void {
        $this->request_observer($when);
    }

    /** Регистрирует только POST плеера, при необходимости откладывает один обмен до сигнала из сценария. */
    private function request_observer(string $failure): void {
        $mode = json_encode($failure, JSON_THROW_ON_ERROR);
        $this->execute_script(<<<JS
            const failure = $mode;
            const trace = window.smoothLinguaSubmissionBehat = {bodies: [], ready: false};
            const send = window.fetch.bind(window);
            window.fetch = async (target, options) => {
                const url = new URL(target instanceof Request ? target.url : target, location.href);
                if (url.origin !== location.origin || !url.pathname.endsWith('/mod/smoothlingua/check.php')
                        || options?.method !== 'POST') {
                    return send(target, options);
                }
                trace.bodies.push(String(options.body));
                if (!failure || trace.bodies.length > 1) return send(target, options);
                const gate = new Promise(resolve => { trace.release = resolve; });
                if (failure === 'after commit') {
                    trace.committed = (await send(target, options)).ok;
                }
                trace.ready = true;
                await gate;
                throw new TypeError('Simulated interruption in the test browser');
            };
        JS);
    }

    /**
     * @Then /^SmoothLingua work "([a-z0-9-]+)" should hold a single busy submission$/
     */
    public function busy_submission(string $source): void {
        $this->spin(fn(): bool => $this->observe($source, <<<'JS'
            const trace = window.smoothLinguaSubmissionBehat;
            const action = owned('button[data-sl-work-action]')[0];
            return trace?.ready && trace.bodies.length === 1 && trace.committed !== false
                && root.getAttribute('aria-busy') === 'true' && Boolean(action?.disabled);
        JS),
            exception: new RuntimeException("Expected one blocked request in $source."),
        );
        $this->execute('behat_general::i_press_named_key', ['', 'space']);
        $this->request_count('1');
    }

    /**
     * @When /^I release the interrupted SmoothLingua submission$/
     */
    public function release_request(): void {
        $this->execute_script('window.smoothLinguaSubmissionBehat.release();');
    }

    /**
     * @Then /^SmoothLingua work "([a-z0-9-]+)" should offer a submission retry$/
     */
    public function retry_available(string $source): void {
        $this->feedback_control($source, '[data-sl-work-retry]');
    }

    /**
     * @When /^I retry the SmoothLingua submission in "([a-z0-9-]+)"$/
     */
    public function retry(string $source): void {
        $this->feedback_control($source, '[data-sl-work-retry]')->click();
    }

    /**
     * @Then /^the SmoothLingua submission should have retried exactly the original request body$/
     */
    public function identical_retry(): void {
        $this->check($this->evaluate_script(<<<'JS'
            (function() {
                const bodies = window.smoothLinguaSubmissionBehat.bodies;
                const intent = JSON.parse(new URLSearchParams(bodies[0]).get('payload'));
                return bodies.length === 2 && bodies[0] === bodies[1] && /^[a-f0-9]{32}$/.test(intent.requestid);
            })()
        JS), 'The retry changed the original operation, request ID or answer payload.');
    }

    /**
     * @Then /^the browser should have made "(\d+)" SmoothLingua submission requests$/
     */
    public function request_count(string $count): void {
        $actual = $this->evaluate_script('window.smoothLinguaSubmissionBehat?.bodies.length');
        $this->check($actual === (int) $count, "Expected $count SmoothLingua requests; observed $actual.");
    }

    /**
     * @Then /^the SmoothLingua submission should contain choice "(\d+)" for input "(\d+)" of "([a-z0-9-]+)"$/
     */
    public function posted_choice(string $choice, string $input, string $source): void {
        $this->request_count('1');
        $this->check($this->observe($source, <<<'JS'
            const [source, input, choice] = args;
            const [body] = window.smoothLinguaSubmissionBehat.bodies;
            const intent = JSON.parse(new URLSearchParams(body).get('payload'));
            return intent.input.some(node => node.nodeid === source && node.values.some(value =>
                Number(value.inputindex) === input && Number(value.choiceindex) === choice));
        JS, [$source, (int) $input, (int) $choice]), "Missing original choice $choice for $source at input $input.");
    }

    /**
     * @Given /^I open the same SmoothLingua activity in a separate Moodle session for "([^"]+)"$/
     */
    public function open_other_session(string $username): void {
        global $CFG;
        $session = $this->getSession();
        $cookie = 'MoodleSession' . $CFG->sessioncookie;
        $original = $session->getCookie($cookie);
        $this->check(is_string($original) && $original !== '', 'Missing original Moodle session.');
        $page = new moodle_url($session->getCurrentUrl());
        $this->execute_script("window.open('about:blank', 'smoothlingua-behat-second');");
        $this->spin(
            fn(): bool => count($session->getWindowNames()) === 2,
            exception: new RuntimeException('The separate learner window did not open.'),
        );
        $session->setCookie($cookie, null);
        $session->switchToWindow('smoothlingua-behat-second');
        $this->execute('behat_auth::i_log_in_as', [$username, $page]);
        $second = $session->getCookie($cookie);
        $this->check(is_string($second) && $second !== '' && $second !== $original, 'Expected a separate Moodle session.');
        $this->learnercookies = ['first' => $original, 'second' => $second];
    }

    /**
     * @When /^I return to the "(first|second)" SmoothLingua learner session$/
     */
    public function switch_learner_session(string $which): void {
        global $CFG;
        $this->check(isset($this->learnercookies[$which]), 'The two Moodle sessions were not created.');
        $session = $this->getSession();
        $session->switchToWindow($which === 'first' ? null : 'smoothlingua-behat-second');
        $cookie = 'MoodleSession' . $CFG->sessioncookie;
        $session->setCookie($cookie, null);
        $session->setCookie($cookie, $this->learnercookies[$which]);
    }

    /**
     * @Given /^SmoothLingua activity "([A-Z0-9]+)" has a historical score "(\d+)" of "(\d+)" for "([^"]+)"$/
     */
    public function historical_score(string $activity, string $correct, string $total, string $user): void {
        global $DB;
        $this->fixture_site();
        $params = $this->attempt_scope($activity, $user);
        $owner = $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $params['lessonid'],
            'sourcekey' => hash('sha256', 'retry-owner'),
        ], MUST_EXIST);
        $widget = $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $params['lessonid'],
            'sourcekey' => hash('sha256', 'retry-value'),
        ], MUST_EXIST);
        $time = time();
        $attempt = $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $owner, 'userid' => $params['userid'], 'attemptno' => 1, 'iscomplete' => 1,
            'timecreated' => $time, 'timemodified' => $time, 'timesubmitted' => $time,
        ]);
        $DB->insert_record('smoothlingua_response', [
            'attemptid' => $attempt, 'nodeid' => $widget, 'inputkind' => 'question',
            'correctunits' => (int) $correct, 'totalunits' => (int) $total,
            'timechecked' => $time, 'timecreated' => $time, 'timemodified' => $time,
        ]);
    }

    /**
     * @Given /^the SmoothLingua submission archive "(unit2|unit10|testunit)" is imported into course "([A-Z]+)"$/
     */
    public function import_original(string $name, string $shortcourse): void {
        global $CFG, $DB, $USER;
        $this->fixture_site();
        require_once($CFG->libdir . '/filelib.php');
        require_once($CFG->dirroot . '/course/lib.php');

        $key = 'behat/submission/production.json';
        $this->production = fixture_data::cases($key, [$name])[$name];
        foreach (['archive', 'course', 'lesson', 'page', 'entry', 'sha256', 'owner', 'node'] as $field) {
            if (!is_string($this->production[$field] ?? null) || $this->production[$field] === '') {
                throw fixture_data::missing("$key#$name/$field", 'ожидается непустая строка');
            }
        }
        $archive = $this->original_archive($this->production['archive'], $this->production['sha256']);
        $course = $DB->get_record('course', ['shortname' => $shortcourse], '*', MUST_EXIST);
        $original = $USER;
        $admin = get_admin();
        \core\session\manager::set_user($admin);
        try {
            $job = $this->submit_archive($archive, (int) $admin->id);
            $context = behat_context_helper::get('behat_mod_smoothlingua');
            $context->finish_import($job, (int) $course->id, (int) $admin->id);
            $sourcecourse = $DB->get_field('smoothlingua_import', 'coursetitle', ['id' => $job, 'userid' => $admin->id], MUST_EXIST);
            $this->check($sourcecourse === $this->production['course'], 'The archive course title differs from the original map.');
            $this->identify_imported_lesson($job, (int) $course->id);
        } finally {
            \core\session\manager::set_user($original);
        }
    }

    /** Проверяет отдельный каталог неизменённых пакетов и контрольную сумму выбранного архива. */
    private function original_archive(string $archive, string $checksum): string {
        $root = getenv('SMOOTHLINGUA_TEST_PRODUCTION_ROOT');
        $message = 'SMOOTHLINGUA_TEST_PRODUCTION_ROOT must name the absolute readable directory of the original packages.';
        $this->check(is_string($root) && str_starts_with($root, '/') && is_dir($root), $message);
        $directory = realpath($root);
        $file = realpath($directory . '/' . $archive);
        $this->check($directory !== false && $directory !== '/' && $file !== false && str_starts_with($file, $directory . '/')
            && is_readable($file) && is_file($file), "$message Missing package: $archive.");
        $this->check(hash_file('sha256', $file) === $checksum, "The original package checksum differs: $archive.");
        return $file;
    }

    /** Копирует исходный архив в File API и передаёт штатному приёмщику. */
    private function submit_archive(string $file, int $userid): int {
        $draft = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_pathname([
            'contextid' => \core\context\user::instance($userid)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draft,
            'filepath' => '/',
            'filename' => basename($file),
            'userid' => $userid,
        ], $file);
        return submissions::accept($userid, $draft);
    }

    /** Связывает карту с реально опубликованным уроком и стабильным тестовым idnumber. */
    private function identify_imported_lesson(int $job, int $courseid): void {
        global $DB;
        $row = $DB->get_record('smoothlingua_imp_lesson', [
            'importid' => $job,
            'entryname' => $this->production['entry'],
        ], '*', MUST_EXIST);
        $this->check($row->sourceid === $this->production['lesson'], 'The archived lesson ID differs from the original map.');
        $this->productioncm = (int) $row->cmid;
        get_coursemodule_from_id('smoothlingua', $this->productioncm, $courseid, false, MUST_EXIST);
        set_coursemodule_idnumber($this->productioncm, $this->production['lesson']);
        rebuild_course_cache($courseid, true);
    }

    /** Возвращает обязательное строковое значение внешней карты. */
    private function mapped(string $field): string {
        $value = $this->production[$field] ?? null;
        if (!is_string($value)) {
            throw fixture_data::missing('behat/submission/production.json#' . $field, 'отсутствует строковое значение карты');
        }
        return $value;
    }

    /**
     * @When /^I open the mapped SmoothLingua production page$/
     */
    public function open_mapped_page(): void {
        $this->check($this->productioncm > 0, 'No original lesson has been imported.');
        $url = new moodle_url('/mod/smoothlingua/view.php', ['id' => $this->productioncm, 'pageid' => $this->mapped('page')]);
        $this->getSession()->visit($url->out(false));
    }

    /**
     * @When /^I open mapped SmoothLingua production work "(owner|stepowner)"$/
     */
    public function mapped_work(string $field): void {
        $this->open_work($this->mapped($field));
    }

    /**
     * @When /^I activate "(Done|Redo|Готово|Выполнить заново)" in mapped SmoothLingua production work "(owner)"$/
     */
    public function mapped_action(string $label, string $field): void {
        $source = $this->mapped($field);
        $this->activate($label, $source);
        if ($label === 'Redo') {
            $this->availability('Done', 'available', $source);
            $this->input_value('1', $this->mapped('node'), 'editable', $this->mapped('original'));
        }
    }

    /**
     * @Then /^mapped SmoothLingua production work "owner" should have perfect result "(none|Well done!|Отлично!)" for "([^"]+)"$/
     */
    public function mapped_perfect_result(string $expected, string $label): void {
        $this->expected_perfect_result($this->mapped('owner'), $expected, $label);
    }

    /**
     * @Then /^mapped SmoothLingua production work "owner" should show the score "([^"]+)"$/
     */
    public function mapped_score(string $score): void {
        $this->score($this->mapped('owner'), $score);
    }

    /**
     * @Then /^mapped SmoothLingua production work "owner" should be completed$/
     */
    public function mapped_completed(): void {
        $this->completed($this->mapped('owner'), 'completed');
    }

    /**
     * @Then /^mapped SmoothLingua production work "owner" should have no score$/
     */
    public function mapped_no_score(): void {
        $this->no_score($this->mapped('owner'));
    }

    /**
     * @When /^I enter mapped SmoothLingua production answers "([a-z]+)"$/
     */
    public function mapped_answers(string $case): void {
        $source = $this->mapped('node');
        if ($case === 'placements') {
            $this->ordering_place($this->mapped($case), $source);
            return;
        }
        if ($case === 'submitted') {
            $this->enter($this->mapped($case), '1', $source);
            return;
        }
        foreach ($this->mapped_gap_inputs($case) as $index => $value) {
            if ($value !== null) {
                $this->enter($value, (string) ($index + 1), $source);
            }
        }
    }

    /** Возвращает семь исходных ответов, включая явно пропущенную позицию. */
    private function mapped_gap_inputs(string $case): array {
        $inputs = $this->production['cases'][$case] ?? null;
        $this->check(is_array($inputs) && array_is_list($inputs) && count($inputs) === 7, "Missing original gap case $case.");
        foreach ($inputs as $value) {
            $this->check($value === null || is_string($value), "Invalid original gap input for case $case.");
        }
        return $inputs;
    }

    /**
     * @Then /^the mapped SmoothLingua production gaps should retain "([a-z]+)" with mark "(Correct|Incorrect|Missing)" at gap 4$/
     */
    public function mapped_saved_gaps(string $case, string $fourthmark): void {
        $source = $this->mapped('node');
        foreach ($this->mapped_gap_inputs($case) as $index => $value) {
            $position = (string) ($index + 1);
            $this->input_value($position, $source, 'read-only', $value ?? '');
            $this->text_mark($source, $position, $position === '4' ? $fourthmark : 'Correct');
        }
    }

    /**
     * @Then /^the mapped SmoothLingua production phrase should contain its seven original inline fields$/
     */
    public function mapped_phrase(): void {
        $this->check($this->observe($this->mapped('node'), <<<'JS'
            const phrase = owned('.smoothlingua-inline-text')[0];
            const inputs = owned('.smoothlingua-inline-gap');
            return visible(phrase) && inputs.length === 7 && inputs.every((input, index) =>
                visible(input) && input.value === '' && Number(input.dataset.slInputIndex) === index + 1 && input.labels.length === 0
                && !input.getAttribute('aria-label') && !input.getAttribute('aria-labelledby')
                && !input.getAttribute('aria-describedby') && !input.title && !input.placeholder)
                && phrase.textContent === args[0].join('')
                && !/\{[FZ]\}/.test(root.innerHTML);
        JS, [$this->production['phrase_parts'] ?? []]), 'The original phrase or its seven unlabeled inline fields changed.');
    }

    /**
     * @Then /^the mapped SmoothLingua production gaps "4" and "5" should show "(Correct|Incorrect|Missing)" and "Correct"$/
     */
    public function mapped_pair(string $mark): void {
        $this->mapped_mark('4', $mark);
        $this->mapped_mark('5', 'Correct');
    }

    /**
     * @Then /^the mapped SmoothLingua production gap "(\d+)" should show "(Correct|Incorrect|Missing)"$/
     */
    public function mapped_mark(string $index, string $mark): void {
        $this->text_mark($this->mapped('node'), $index, $mark);
    }

    /**
     * @Then /^the mapped SmoothLingua production textarea should contain "(original|submitted)"$/
     */
    public function mapped_textarea(string $value): void {
        $this->input_value('1', $this->mapped('node'), $value === 'original' ? 'editable' : 'read-only', $this->mapped($value));
    }

    /**
     * @Then /^the mapped SmoothLingua production textarea should be (editable|read-only) without marks and contain "(original|submitted)"$/
     */
    public function mapped_textarea_state(string $mode, string $value): void {
        $source = $this->mapped('node');
        $this->input_value('1', $source, $mode, $this->mapped($value));
        $this->no_marks($source);
    }

    /**
     * @Then /^the mapped SmoothLingua production node should have saved "(\d+)" of "(\d+)" checked units for "([^"]+)"$/
     */
    public function mapped_units(string $correct, string $total, string $user): void {
        $saved = $this->mapped_accepted_response($user);
        $this->check($saved !== null && $saved->correctunits !== null && $saved->totalunits !== null
            && (int) $saved->correctunits === (int) $correct && (int) $saved->totalunits === (int) $total,
            "The original package node should have saved $correct of $total checked units.");
    }

    /**
     * Проверяет хранимое состояние принятого письменного ответа без автопроверки.
     *
     * @param string $user Имя учащегося.
     * @Then /^the mapped SmoothLingua production node should have an accepted ungraded response for "([^"]+)"$/
     */
    public function mapped_ungraded_response(string $user): void {
        $saved = $this->mapped_accepted_response($user);
        $this->check($saved !== null && $saved->inputkind === 'multifill' && $saved->timechecked === null
            && $saved->correctunits === null && $saved->totalunits === null,
            'The original package node should have an accepted written response without automatic checking or scores.');
    }

    /**
     * Читает последний принятый ответ учащегося на исходную ноду опубликованного урока.
     *
     * @param string $user Имя учащегося.
     * @return stdClass|null Сохранённая запись ответа или её отсутствие.
     */
    private function mapped_accepted_response(string $user): ?stdClass {
        global $DB;
        $params = $this->attempt_scope($this->mapped('lesson'), $user);
        $params['sourcekey'] = hash('sha256', $this->mapped('node'));
        $rows = $DB->get_records_sql(
            'SELECT response.id, response.inputkind, response.correctunits, response.totalunits, response.timechecked
               FROM {smoothlingua_response} response
               JOIN {smoothlingua_node} widget ON widget.id = response.nodeid
               JOIN {smoothlingua_attempt} attempt ON attempt.id = response.attemptid
              WHERE widget.lessonid = :lessonid AND widget.sourcekey = :sourcekey
                AND attempt.userid = :userid AND attempt.timesubmitted IS NOT NULL
           ORDER BY attempt.attemptno DESC',
            $params, 0, 1,
        );
        $saved = reset($rows);
        return $saved === false ? null : $saved;
    }

    /**
     * @Then /^the mapped SmoothLingua production ordering should have its original named positions$/
     */
    public function mapped_positions(): void {
        $actual = $this->observe($this->mapped('node'), <<<'JS'
            return owned('[data-sl-ordering-destination]').map(position =>
                position.querySelector('[id$="-heading"]').textContent.trim());
        JS);
        $this->check($actual === ($this->production['positions'] ?? null), 'The published ordering positions differ from the map.');
    }

    /**
     * @Then /^the mapped SmoothLingua production ordering should show its saved group order$/
     */
    public function mapped_layout(): void {
        $source = $this->mapped('node');
        $this->ordering_layout($source, $this->mapped('layout'));
        $this->check($this->observe($source, <<<'JS'
            const widget = owned('[data-sl-ordering][data-sl-ordering-editable="false"]')[0];
            const items = owned('[data-sl-ordering-item]');
            const marks = owned('[data-sl-work-mark]');
            return visible(widget) && !widget.querySelector('button') && items.length === 11 && marks.length === 11
                && items.every(item => {
                    const mark = item.querySelector(':scope > [data-sl-work-mark]');
                    return visible(mark) && mark.textContent.trim() === 'Correct';
                });
        JS), 'The original named ordering did not preserve eleven correct read-only placements.');
    }

    /**
     * @Then /^the mapped SmoothLingua speaking exercise should offer no local Done controls$/
     */
    public function speaking_without_local_submission(): void {
        $source = $this->mapped('stepowner');
        $this->check($this->observe($source, <<<'JS'
            return visible(root) && visible(root.querySelector(args[0]))
                && ![...root.querySelectorAll('button[data-sl-work-action]')].some(visible);
        JS, [$this->selector($this->mapped('step'))]), 'The authored speaking step should appear without local submission actions.');
    }
}
