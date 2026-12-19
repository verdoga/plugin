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
use mod_smoothlingua\fixture_data;
use mod_smoothlingua\local\import\submissions;

require_once(__DIR__ . '/../fixture_data.php');

/**
 * Проверяет нативную семантику виджетов в рабочей карточке учащегося.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_widgets extends behat_base {
    /** @var array<string,list<string>> Исходный браузерный порядок банка каждого проверяемого виджета. */
    private array $banks = [];

    /**
     * Публикует Lesson через Moodle File API и штатный исполнитель импорта.
     *
     * @param string $shortname Краткое имя подготовленного курса Moodle.
     * @Given /^the SmoothLingua widget semantics lesson is published in course "([^"]+)"$/
     */
    public function publish_widgets(string $shortname): void {
        $fixture = fixture_data::json('behat/widgets/semantics.json', false);
        $this->publish_widget_document($shortname, $fixture->id, 'Widget semantics', $fixture->pages, 1, $fixture->subtitle);
    }

    /**
     * Публикует следующую форму того же виджета, сохраняя исходные адреса.
     *
     * @param string $mode Авторский режим multifill.
     * @param string $version Номер редакции после исходной публикации.
     * @param string $shortname Краткое имя курса Moodle.
     * @Given /^SmoothLingua publishes multifill mode "(textarea|inline)" in Field notebook revision "([23])" in course "([^"]+)"$/
     */
    public function publish_widget_mode(string $mode, string $version, string $shortname): void {
        $body = fixture_data::cases('behat/revisions.json', [$mode])[$mode];
        $widget = [
            'id' => 'changing-input',
            'type' => 'multifill',
            'flags' => ['checkable' => $mode === 'inline'],
            'data' => [['type' => 'text', 'role' => 'body', 'value' => $body, 'hint' => '', 'answers' => []]],
            'nodes' => [],
        ];
        $owner = [
            'id' => 'changing',
            'type' => 'task',
            'flags' => ['stepped' => false],
            'data' => [['type' => 'text', 'role' => 'title', 'value' => 'Changing form', 'hint' => '', 'answers' => []]],
            'nodes' => [$widget],
        ];
        $pages = [['id' => 'field', 'title' => 'Field notebook', 'nodes' => [$owner]]];
        $this->publish_widget_document($shortname, 'widgetlab', 'Field notebook', $pages, (int) $version);
    }

    /**
     * Публикует авторский документ через штатный импорт в заданный курс.
     *
     * @param string $shortname Краткое имя курса.
     * @param string $id Устойчивый исходный ID урока.
     * @param string $title Авторское название.
     * @param array $pages Исходные страницы.
     * @param int $version Номер текущей публикации.
     * @param string|null $subtitle Авторский подзаголовок.
     */
    private function publish_widget_document(
        string $shortname,
        string $id,
        string $title,
        array $pages,
        int $version,
        ?string $subtitle = null,
    ): void {
        global $CFG, $DB, $USER;
        if (!defined('BEHAT_TEST') || empty($CFG->behat_prefix) || $CFG->prefix !== $CFG->behat_prefix
                || $CFG->wwwroot !== $CFG->behat_wwwroot) {
            throw new RuntimeException('An initialised Moodle Behat site is required.');
        }
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/filelib.php');

        $course = $DB->get_record('course', ['shortname' => $shortname], '*', MUST_EXIST);
        $metadata = [
            'id' => $id, 'version' => $version, 'title' => $title, 'subtitle' => $subtitle,
            'lineCount' => 1, 'createdAt' => '2026-01-01T00:00:00Z',
        ];
        $admin = get_admin();
        $originaluser = $USER;
        \core\session\manager::set_user($admin);
        try {
            $job = $this->accept_lesson($metadata, $pages, $course->fullname, (int) $admin->id);
            $context = behat_context_helper::get('behat_mod_smoothlingua');
            $context->finish_import($job, (int) $course->id, (int) $admin->id);
            $cmid = $DB->get_field('smoothlingua_imp_lesson', 'cmid', ['importid' => $job], MUST_EXIST);
            set_coursemodule_idnumber((int) $cmid, $id);
        } finally {
            \core\session\manager::set_user($originaluser);
        }
    }

    /**
     * Передаёт один исходный документ и нормативный манифест через Moodle File API.
     *
     * @param array $metadata Метаданные урока, общие для Lesson и Manifest.
     * @param array $pages Авторские страницы Lesson в исходном порядке.
     * @param string $course Полное имя выбранного курса.
     * @param int $userid Идентификатор администратора, принимающего пакет.
     * @return int Идентификатор задания импорта.
     */
    private function accept_lesson(array $metadata, array $pages, string $course, int $userid): int {
        $manifest = ['formatVersion' => '1.0', 'createdAt' => $metadata['createdAt'], 'course' => [
            'title' => $course, 'sections' => [],
            'lessons' => [$metadata + ['fileName' => 'l001.json', 'order' => null]],
        ]];
        $lesson = ['formatVersion' => '1.0', 'document' => $metadata + ['pages' => $pages]];
        $draft = file_get_unused_draft_itemid();
        $archive = get_file_packer('application/zip')->archive_to_storage([
            'manifest.json' => [json_encode($manifest, JSON_THROW_ON_ERROR)],
            'l001.json' => [json_encode($lesson, JSON_THROW_ON_ERROR)],
        ], \core\context\user::instance($userid)->id, 'user', 'draft', $draft, '/', 'widget-semantics.zip', $userid);
        if (!$archive instanceof stored_file) {
            throw new RuntimeException('The widget lesson ZIP could not be created.');
        }
        return submissions::accept($userid, $draft);
    }

    /**
     * Выполняет наблюдение по единственной исходной ноде.
     *
     * @param string $source Исходный идентификатор ноды.
     * @param string $script Тело выражения, выполняемого в браузере.
     * @param array $args Динамические значения для наблюдения.
     * @return mixed Снимок доступных данных DOM.
     */
    private function inspect(string $source, string $script, array $args = []): mixed {
        $query = json_encode("[data-sl-node-source='$source']", JSON_THROW_ON_ERROR);
        $values = json_encode($args, JSON_THROW_ON_ERROR);
        return $this->evaluate_script(<<<JS
            ((args) => {
                const nodes = document.querySelectorAll($query);
                if (nodes.length !== 1) throw new Error('Expected one SmoothLingua source: ' + $query);
                const root = nodes[0];
                const owned = (scope, selector) => [...scope.querySelectorAll(selector)].filter(node =>
                    node.closest('[data-sl-node-source]') === scope);
                const bySource = source => [...root.querySelectorAll('[data-sl-node-source]')]
                    .find(node => node.dataset.slNodeSource === source);
                const text = node => node?.textContent.trim().replace(/\\s+/g, ' ') ?? '';
                const visible = node => Boolean(node?.getClientRects().length
                    && getComputedStyle(node).visibility === 'visible');
                const descriptions = node => (node.getAttribute('aria-describedby') ?? '').split(/\\s+/).filter(Boolean)
                    .map(id => document.getElementById(id));
                const ids = [...document.querySelectorAll('[id]')].map(node => node.id);
                const uniqueId = node => Boolean(node.id) && ids.filter(id => id === node.id).length === 1;
                const label = node => node.labels?.length === 1 && uniqueId(node)
                    && node.labels[0].htmlFor === node.id
                    && node.labels[0].control === node && visible(node.labels[0]) ? node.labels[0] : null;
                $script
            })($values)
            JS);
    }

    /**
     * Сохраняет ссылку на реальный DOM до действия.
     *
     * @param string $source Исходный идентификатор владельца.
     * @When /^I remember the rendered SmoothLingua widget owner "([a-z0-9-]+)"$/
     */
    public function remember_widget_owner(string $source): void {
        $this->inspect($source, 'window.slBehatWidgetOwner = root; return true;');
    }

    /**
     * Отличает замену карточки от GET и от обновления только текста.
     *
     * @param string $source Исходный идентификатор владельца.
     * @Then /^the SmoothLingua widget owner "([a-z0-9-]+)" should be replaced in the same document$/
     */
    public function replaced_widget_owner(string $source): void {
        $this->spin(fn(): bool => $this->inspect($source, <<<'JS'
            const previous = window.slBehatWidgetOwner;
            return Boolean(previous && previous.getAttribute('data-sl-work-owner') === root.getAttribute('data-sl-work-owner')
                && root.hasAttribute('data-sl-work-owner') && !previous.isConnected && previous !== root && visible(root));
            JS), exception: new RuntimeException("The author card $source was not replaced in the same document."));
    }

    /**
     * Сверяет весь список нативных легенд, исходный порядок, адреса и отметки.
     *
     * @param string $source Исходный идентификатор владельца.
     * @param string $state Редактируемая или принятая работа.
     * @param TableNode $expected Ожидаемые группы и варианты в авторском порядке.
     * @Then /^the SmoothLingua choice form in "([a-z0-9-]+)" should be (editable|accepted) and match:$/
     */
    public function choice_form(string $source, string $state, TableNode $expected): void {
        $actual = $this->inspect($source, <<<'JS'
            const groups = [...root.querySelectorAll('fieldset[data-sl-input-index]')];
            const names = new Set();
            return groups.map(group => {
                const legend = group.firstElementChild;
                const headings = [...group.querySelectorAll('h1,h2,h3,h4,h5,h6')];
                const heading = headings[0];
                const groupsMarks = [...heading?.querySelectorAll(':scope > [data-sl-work-mark]') ?? []];
                if (!legend?.matches('legend') || group.querySelectorAll('legend').length !== 1
                        || headings.length !== 1 || !heading.matches('h6') || heading.parentElement !== legend
                        || !visible(heading) || heading.hasAttribute('tabindex') || group.hasAttribute('aria-label')
                        || group.hasAttribute('aria-labelledby') || groupsMarks.length > 1
                        || groupsMarks.some(mark => !visible(mark))) {
                    throw new Error('One native legend and H6 must name each group.');
                }
                const options = [...group.querySelectorAll('input[data-sl-choice-index]')];
                const name = options[0]?.name;
                if (!name || names.has(name) || !name.endsWith('-input-' + group.dataset.slInputIndex)) {
                    throw new Error('Expected one distinct original input name per group.');
                }
                names.add(name);
                const labels = [], hints = [], selected = [], optionmarks = [];
                for (const [offset, option] of options.entries()) {
                    const index = String(offset + 1);
                    const nativeLabel = label(option);
                    const info = descriptions(option);
                    if (!visible(option) || !nativeLabel || option.type !== options[0].type || option.name !== name
                            || option.disabled !== args[0] || option.value !== index || option.dataset.slChoiceIndex !== index
                            || option.id !== name + '-choice-' + index
                            || info.some(node => !visible(node) || !option.parentElement.contains(node))) {
                        throw new Error('A choice lost its label, address, description or input state.');
                    }
                    labels.push(text(nativeLabel));
                    hints.push(info.filter(node => !node.hasAttribute('data-sl-work-mark')).map(text).join(' '));
                    optionmarks.push(...info.filter(node => node.hasAttribute('data-sl-work-mark'))
                        .map(node => index + ' ' + text(node)));
                    if (option.checked) selected.push(index);
                }
                const accessibleNames = options.map((option, i) => option.getAttribute('aria-label') ?? labels[i]);
                if (new Set(accessibleNames).size !== options.length) throw new Error('Repeated options lost distinct names.');
                const info = descriptions(group);
                if (info.some(node => !visible(node) || node.parentElement !== group)) {
                    throw new Error('A group description is missing or belongs to another group.');
                }
                const marks = group.querySelectorAll('[data-sl-work-mark]');
                if (marks.length !== groupsMarks.length + optionmarks.length
                        + info.filter(node => node.hasAttribute('data-sl-work-mark')).length) {
                    throw new Error('Duplicate or disconnected feedback inside the group.');
                }
                return [text(heading.querySelector('[data-sl-card-title-text]')), options[0].type, labels.join('/'),
                    hints.join('/'), info.map(text).join(' '), selected.join(','), groupsMarks.map(text).join('/'),
                    optionmarks.join('/')];
            });
            JS, [$state === 'accepted']);
        $this->require_equal($actual, array_slice($expected->getRows(), 1), "Choice groups in $source");
    }

    /**
     * Проверяет ответ штатного перехода и отдельную подпись типа в H3 материала.
     *
     * @param string $type Точная локализованная подпись вида материала.
     * @Then /^the standalone SmoothLingua widget material should have HTTP 200 and an H3 of type "([^"]+)"$/
     */
    public function widget_material_document(string $type): void {
        $expected = json_encode($type, JSON_THROW_ON_ERROR);
        $actual = $this->evaluate_script(<<<JS
            (() => {
                const navigation = performance.getEntriesByType('navigation')[0];
                const headings = document.querySelectorAll('main h3, [role="main"] h3');
                const heading = headings[0];
                const labels = heading?.querySelectorAll(':scope > .visually-hidden');
                const icon = heading?.querySelector('[data-sl-card-icon][aria-hidden="true"]');
                const title = heading?.querySelector(':scope > [data-sl-card-title-text]');
                return navigation?.responseStatus === 200 && headings.length === 1
                    && heading.closest('[data-sl-material-standalone]') !== null && labels?.length === 1
                    && labels[0].textContent.trim() === $expected && Boolean(title?.checkVisibility() && icon?.checkVisibility())
                    && Boolean(icon.compareDocumentPosition(title) & Node.DOCUMENT_POSITION_FOLLOWING);
            })()
            JS);
        if ($actual !== true) {
            throw new RuntimeException("Expected HTTP 200 and one native H3 with a visible title and type $type.");
        }
    }

    /**
     * Проверяет одну локализованную подпись типа и графический символ перед названием.
     *
     * @param string $owner Исходный идентификатор родительской карточки.
     * @param TableNode $expected Виджеты, названия и подписи значков.
     * @Then /^the SmoothLingua widget icons in "([a-z0-9-]+)" should be:$/
     */
    public function widget_icons(string $owner, TableNode $expected): void {
        $actual = $this->inspect($owner, <<<'JS'
            return args.map(({source, title}) => {
                const widget = bySource(source);
                const icons = widget && owned(widget, '[data-sl-card-icon]');
                const icon = icons?.[0];
                const heading = icon?.closest('h4,h6');
                const caption = heading?.querySelector('[data-sl-card-title-text],[data-sl-ordering-heading-text]');
                const type = heading?.querySelectorAll('span.visually-hidden');
                const graphic = icon?.querySelector('img,svg,.icon');
                if (icons?.length !== 1 || !visible(icon) || icon.getAttribute('aria-hidden') !== 'true'
                        || !visible(graphic) || graphic.tabIndex >= 0 || !visible(caption) || text(caption) !== title
                        || !(icon.compareDocumentPosition(caption) & Node.DOCUMENT_POSITION_FOLLOWING)
                        || type?.length !== 1 || icon.tabIndex >= 0) {
                    throw new Error('Missing, repeated or misplaced card icon: ' + source);
                }
                return [source, text(caption), text(type[0])];
            });
            JS, $expected->getHash());
        $this->require_equal($actual, array_slice($expected->getRows(), 1), "Widget icons in $owner");
    }

    /**
     * Сверяет H6 блока и именование двух служебных списков в обоих состояниях.
     *
     * @param string $source Исходный идентификатор ordering.
     * @param string $state Редактируемый или сохранённый блок.
     * @param string $mode Режим распределения.
     * @param string $headings Три подписи в порядке DOM, через косую черту.
     * @Then /^the SmoothLingua arrangement "([a-z0-9-]+)" should be (editable|read-only) in "(positions|groups)" with headings "([^"]+)"$/
     */
    public function arrangement_headings(string $source, string $state, string $mode, string $headings): void {
        $actual = $this->inspect($source, <<<'JS'
            const widgets = owned(root, '[data-sl-ordering]');
            const widget = widgets[0];
            const headers = widget && [...widget.querySelectorAll('h6')];
            const lists = widget && [...widget.querySelectorAll('ul[aria-labelledby]:not([data-sl-ordering-items])')];
            const controls = widget && [...widget.querySelectorAll('button')];
            const items = widget && [...widget.querySelectorAll('button[data-sl-ordering-select]')];
            const itemNames = items?.map(item => item.getAttribute('aria-label'));
            const destinations = widget && [...widget.querySelectorAll('[data-sl-ordering-destination]')];
            const namedDestinations = destinations?.every(destination => {
                const list = destination.querySelector('[data-sl-ordering-items]');
                const heading = list && document.getElementById(list.getAttribute('aria-labelledby'));
                return visible(heading) && uniqueId(heading) && heading.parentElement === destination;
            });
            const title = headers?.[0]?.querySelector('[data-sl-ordering-heading-text]');
            if (widgets.length !== 1 || headers.length !== 3 || headers.some(header => !visible(header) || header.tabIndex >= 0)
                    || !headers[0].hasAttribute('data-sl-ordering-heading') || !visible(title)
                    || lists.length !== 2 || lists.some((list, index) => !uniqueId(headers[index + 1])
                        || list.getAttribute('aria-labelledby') !== headers[index + 1].id)
                    || !namedDestinations || destinations.length !== (widget.dataset.slOrderingMode === 'groups' ? 2 : 3)
                    || (args[0] ? items.length !== 3 || itemNames.some(name => !name) || new Set(itemNames).size !== 3
                        || items.some(item => !visible(item) || !item.hasAttribute('aria-pressed')) : controls.length !== 0)) {
                throw new Error('Ordering lost a named list, native H6 or the correct controls.');
            }
            return [widget.dataset.slOrderingMode, widget.dataset.slOrderingEditable, text(title), ...headers.slice(1).map(text)];
            JS, [$state === 'editable']);
        $this->require_equal(
            $actual,
            [$mode, $state === 'editable' ? 'true' : 'false', ...explode('/', $headings)],
            "Ordering headings in $source",
        );
    }

    /**
     * Выполняет действия нативными клавишами WebDriver с исходными экземплярами.
     *
     * @param string $source Исходный идентификатор ordering.
     * @param TableNode $keys Адрес контрола и клавиша.
     * @When /^I use these SmoothLingua arrangement keys in "([a-z0-9-]+)":$/
     */
    public function arrangement_keys(string $source, TableNode $keys): void {
        $root = $this->find('css', "[data-sl-node-source='$source']");
        foreach ($keys->getHash() as $row) {
            $selector = match ($row['control']) {
                'item-1' => '[data-sl-ordering-item="1"] > button[data-sl-ordering-select]',
                'item-2' => '[data-sl-ordering-item="2"] > button[data-sl-ordering-select]',
                'return' => 'button[data-sl-ordering-return]',
                'reset' => 'button[data-sl-ordering-reset]',
                default => throw new RuntimeException("Unrecognised widget control: {$row['control']}"),
            };
            $button = $this->find('css', $selector, false, $root);
            $this->ensure_node_is_visible($button);
            $button->focus();
            $this->execute('behat_general::i_press_named_key', ['', $row['key']]);
        }
    }

    /**
     * Читает текущие исходные экземпляры в их видимом порядке.
     *
     * @param string $source Исходный идентификатор ordering.
     * @return list<string> Номера исходных элементов, оставшихся в банке.
     */
    private function arrangement_bank(string $source): array {
        return $this->inspect($source, <<<'JS'
            return owned(root, '[data-sl-ordering-bank] [data-sl-ordering-item]').map(item => item.dataset.slOrderingItem);
            JS);
    }

    /**
     * Запоминает порядок трёх исходных экземпляров до перемещений.
     *
     * @param string $source Исходный идентификатор ordering.
     * @Given /^I remember the original bank order of SmoothLingua arrangement "([a-z0-9-]+)"$/
     */
    public function remember_arrangement_bank(string $source): void {
        $order = $this->arrangement_bank($source);
        $sorted = $order;
        sort($sorted);
        $this->require_equal($sorted, ['1', '2', '3'], "Original bank members in $source");
        $this->banks[$source] = $order;
    }

    /**
     * Проверяет точное восстановление порядка и полный сброс выбора.
     *
     * @param string $source Исходный идентификатор ordering.
     * @Then /^SmoothLingua arrangement "([a-z0-9-]+)" should have its original bank order$/
     */
    public function reset_arrangement_bank(string $source): void {
        $this->require_equal($this->arrangement_bank($source), $this->banks[$source], "Reset bank in $source");
        $this->no_arrangement_selection($source);
    }

    /**
     * Проверяет выбор одного исходного экземпляра перед Escape.
     *
     * @param string $source Исходный идентификатор ordering.
     * @param string $item Исходный номер выделенного экземпляра.
     * @Then /^SmoothLingua arrangement "([a-z0-9-]+)" should have only item "([1-9][0-9]*)" selected$/
     */
    public function only_arrangement_item_selected(string $source, string $item): void {
        $actual = $this->inspect($source, <<<'JS'
            return owned(root, 'button[data-sl-ordering-select][aria-pressed="true"]')
                .map(button => button.closest('[data-sl-ordering-item]').dataset.slOrderingItem);
            JS);
        $this->require_equal($actual, [$item], "Selected arrangement item in $source");
    }

    /**
     * Проверяет снятие выбора в кнопках с сохранением их нативности.
     *
     * @param string $source Исходный идентификатор ordering.
     * @Then /^SmoothLingua arrangement "([a-z0-9-]+)" should have no selected item$/
     */
    public function no_arrangement_selection(string $source): void {
        $pressed = $this->inspect($source, "return owned(root, 'button[data-sl-ordering-select]').map(button => "
            . "button.getAttribute('aria-pressed'));");
        $this->require_equal($pressed, ['false', 'false', 'false'], "Selected arrangement item in $source");
    }

    /**
     * Проверяет отсутствие оценивания у свободного распределения, включая скрытые узлы.
     *
     * @param string $source Исходный идентификатор владельца.
     * @Then /^SmoothLingua work "([a-z0-9-]+)" should have no numeric widget result or praise$/
     */
    public function numeric_widget_result_absent(string $source): void {
        $actual = $this->inspect($source, <<<'JS'
            const results = '[data-sl-work-result], [data-sl-ordering-heading]';
            const feedback = '[data-sl-work-mark], [data-sl-work-perfect]';
            return [...root.querySelectorAll(results + ', ' + feedback)]
                .filter(node => text(node).includes('%') || node.matches(feedback))
                .map(text);
            JS);
        $this->require_equal($actual, [], "Unexpected score or praise in $source");
    }

    /**
     * Сверяет вопросы с нативными подписями и локальными отметками внутри H6.
     *
     * @param string $source Исходный идентификатор владельца.
     * @param TableNode $expected Виджеты с заголовками, подписями и отметками.
     * @Then /^the SmoothLingua question headings in "([a-z0-9-]+)" should match:$/
     */
    public function question_headings(string $source, TableNode $expected): void {
        $actual = $this->inspect($source, <<<'JS'
            const actualOrder = [...root.querySelectorAll('[data-sl-widget][data-sl-node-source]')]
                .map(node => node.dataset.slNodeSource).filter(id => args.includes(id));
            if (actualOrder.join('/') !== args.join('/')) throw new Error('Unexpected question order.');
            return args.map(id => {
                const widget = bySource(id);
                if (!widget) throw new Error('Missing question: ' + id);
                const headings = owned(widget, 'h1,h2,h3,h4,h5,h6');
                const heading = headings[0];
                const inputs = owned(widget, 'input');
                const input = inputs[0];
                const nativeLabel = input && label(input);
                const title = heading?.querySelector('span[data-sl-card-title-text]');
                const marks = owned(widget, '[data-sl-work-mark]');
                if (headings.length !== 1 || !heading.matches('h6') || !visible(heading) || heading.tabIndex >= 0
                        || inputs.length !== 1 || !visible(input) || input.type !== 'text' || input.dataset.slInputIndex !== '1'
                        || input.id !== widget.id + '-input-1' || heading.contains(input)
                        || !nativeLabel || nativeLabel.parentElement !== heading || heading.querySelectorAll('label').length !== 1
                        || (title && nativeLabel.contains(title)) || marks.length > 1
                        || marks.some(mark => !visible(mark) || mark.parentElement !== heading || nativeLabel.contains(mark)
                            || !descriptions(input).includes(mark))) {
                    throw new Error('Question lost its own heading, label, input key or mark: ' + id);
                }
                return [id, text(title), text(nativeLabel), text(marks[0])];
            });
            JS, array_column($expected->getHash(), 'source'));
        $this->require_equal($actual, array_slice($expected->getRows(), 1), "Question headings in $source");
    }

    /**
     * Сверяет нативный H6 каждого блока и адреса полей вне заголовка.
     *
     * @param string $source Исходный идентификатор владельца.
     * @param TableNode $expected Заголовки, состояние полей и авторский или принятый текст.
     * @Then /^the SmoothLingua multifill headings in "([a-z0-9-]+)" should match:$/
     */
    public function multifill_headings(string $source, TableNode $expected): void {
        $actual = $this->inspect($source, <<<'JS'
            const sources = args.map(row => row.source);
            const actualOrder = [...root.querySelectorAll('[data-sl-widget][data-sl-node-source]')]
                .map(node => node.dataset.slNodeSource).filter(id => sources.includes(id));
            if (actualOrder.join('/') !== sources.join('/')) throw new Error('Unexpected multifill order.');
            return args.map(({source: id, fields}) => {
                const widget = bySource(id);
                if (!widget) throw new Error('Missing multifill: ' + id);
                const headings = owned(widget, 'h1,h2,h3,h4,h5,h6');
                const heading = headings[0];
                const caption = heading?.querySelector('[data-sl-card-title-text]');
                const controls = owned(widget, 'input,textarea,[data-sl-answer-editor]');
                const saved = owned(widget, '.smoothlingua-saved-response');
                if (headings.length !== 1 || !heading.matches('h6') || !visible(caption) || heading.tabIndex >= 0
                        || controls.some(control => !visible(control) || heading.contains(control))
                        || owned(widget, '[data-sl-work-result]').length !== 0) {
                    throw new Error('Multifill lost its individual heading or repeats the local score: ' + id);
                }
                if (fields === 'saved') {
                    if (controls.length !== 0 || saved.length !== 1 || !visible(saved[0])
                            || heading.contains(saved[0]) || !uniqueId(heading)
                            || saved[0].closest('[aria-labelledby]')?.getAttribute('aria-labelledby') !== heading.id) {
                        throw new Error('Saved written response is not connected to its heading: ' + id);
                    }
                    return [id, text(caption), fields, text(saved[0])];
                }
                if (fields === 'textarea') {
                    const field = controls[0];
                    if (controls.length !== 1 || !field.matches('textarea') || field.dataset.slInputIndex !== '1'
                            || field.dataset.slLogicalFieldId !== widget.id + '-input-1' || field.dataset.slAnswerEditor !== 'textarea'
                            || field.readOnly || !label(field) || heading.contains(label(field))) {
                        throw new Error('The plain Moodle editor lost its address or native label: ' + id);
                    }
                    return [id, text(caption), fields, field.value.trim()];
                }
                const parts = owned(widget, '.smoothlingua-inline-text');
                const body = [...parts[0]?.childNodes ?? []].filter(node => node.nodeType === Node.TEXT_NODE)
                    .map(text).join('/');
                if (parts.length !== 1 || heading.contains(parts[0]) || !visible(parts[0])
                        || controls.length !== parseInt(fields, 10) || saved.length !== 0 || controls.some((field, i) => !parts[0].contains(field) || field.type !== 'text'
                            || !uniqueId(field) || field.dataset.slInputIndex !== String(i + 1)
                            || field.id !== widget.id + '-input-' + (i + 1))) {
                    throw new Error('An inline gap lost its original address or body: ' + id);
                }
                return [id, text(caption), fields, body];
            });
            JS, $expected->getHash());
        $rows = array_map(static function (array $row): array {
            $row[3] = str_replace(' /', '/', str_replace('/ ', '/', $row[3]));
            return $row;
        }, array_slice($expected->getRows(), 1));
        $this->require_equal($actual, $rows, "Multifill headings in $source");
    }

    /**
     * Проверяет связь прежнего ответа и отметки только с исходной строкой истории.
     *
     * @param string $source Устойчивый идентификатор виджета.
     * @param string $mode Текущий режим после публикации.
     * @param string $answer Подтверждённый текст прежней работы.
     * @param string $mark Локализованная отметка или пустая строка.
     * @param string $index Исходный номер прежнего поля.
     * @Then /^SmoothLingua multifill "([a-z0-9-]+)" in "(textarea|inline)" mode should keep "([^"]+)" and mark "([^"]*)" only in field "([1-9][0-9]*)" history$/
     */
    public function incompatible_multifill_history(string $source, string $mode, string $answer, string $mark, string $index): void {
        $actual = $this->inspect($source, <<<'JS'
            const [mode, index] = args;
            const histories = owned(root, '[data-sl-work-history="field"]');
            const history = histories[0];
            const fields = owned(root, 'textarea,input[type=text]');
            const heading = owned(root, 'h6');
            if (histories.length !== 1 || !visible(history) || history.dataset.slHistoryInput !== index
                    || heading.length !== 1 || !visible(heading[0])
                    || fields.length !== (mode === 'inline' ? 1 : 0)
                    || fields.some(field => !visible(field) || !field.classList.contains('smoothlingua-inline-gap')
                        || (!field.disabled && !field.readOnly) || field.value !== '')
                    || owned(root, '[data-sl-work-mark]').some(node => !history.contains(node))) {
                throw new Error('An incompatible saved answer is mixed with current fields or feedback.');
            }
            const details = [...history.querySelectorAll('.smoothlingua-saved-response')];
            const marks = [...history.querySelectorAll('[data-sl-work-mark]')];
            if (details.length !== 2 || details.some(detail => !visible(detail))
                    || marks.length > 1 || marks.some(mark => !visible(mark))) {
                throw new Error('The recorded field or its mark is missing from history.');
            }
            return [text(details[1]), text(marks[0])];
            JS, [$mode, $index]);
        $this->require_equal($actual, [$answer, $mark], "Incompatible multifill history in $source");
    }

    /**
     * Сверяет внешний H4 верхнего уровня без второго заголовка.
     *
     * @param TableNode $expected Виджеты и заголовки самостоятельных карточек.
     * @Then /^the SmoothLingua standalone widgets should use these H4 titles:$/
     */
    public function standalone_headings(TableNode $expected): void {
        foreach ($expected->getHash() as $row) {
            $actual = $this->inspect($row['source'], <<<'JS'
                const headings = owned(root, 'h1,h2,h3,h4,h5,h6');
                return headings.map(heading => [heading.tagName, text(heading.querySelector('[data-sl-card-title-text]'))]);
                JS);
            $this->require_equal($actual, [['H4', $row['title']]], "Standalone heading in {$row['source']}");
        }
    }

    /**
     * Сообщает фактический снимок DOM при несовпадении.
     *
     * @param mixed $actual Фактическое наблюдение.
     * @param array $expected Ожидаемые значения в исходном порядке.
     * @param string $area Диагностика области проверки.
     */
    private function require_equal(mixed $actual, array $expected, string $area): void {
        if ($actual !== $expected) {
            $observed = json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $wanted = json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            throw new RuntimeException("$area differs. Expected $wanted; observed $observed.");
        }
    }
}
