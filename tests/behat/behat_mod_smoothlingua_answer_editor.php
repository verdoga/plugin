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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

use Behat\Gherkin\Node\PyStringNode;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverKeys;

/**
 * Штатное редактирование и проверка сохранённых свободных ответов.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_answer_editor extends behat_base {
    /** @var string Первый абзац независимого эталона, включая литеральные символы. */
    private const string FIRST = 'Первая строка <_& "цитата"';

    /** @var array{string,array}|null Координаты реального запроса автора для проверки изоляции. */
    private ?array $answerfragment = null;

    /** @var string Обычный текст независимого эталона, включая пустую строку. */
    private const string PLAIN = self::FIRST . "\n\nSecond paragraph\nList item";

    /** @var string Литерал многострочного авторского текста с ведущим и последним переводами строки. */
    private const string MULTILINE_SEED = "\nAuthor <tag> & \"0\" _\n\nLine two &#60;\n";

    /**
     * @When /^I choose the Moodle answer editor "(TinyMCE|Plain text area)"$/
     */
    public function choose_editor(string $editor): void {
        $this->execute('behat_general::i_visit', ['/user/editor.php']);
        $form = $this->find('css', 'form[method="post"][action$="/user/editor.php"]');
        $field = $this->find('css', 'select[name="preference_htmleditor"]', false, $form);
        $field->selectOption($editor === 'TinyMCE' ? 'tiny' : 'textarea');
        $this->find('css', 'input[type="submit"][name="submitbutton"]', false, $form)->click();
        $this->spin(fn(): bool => str_contains($this->getSession()->getCurrentUrl(), '/user/preferences.php'),
            exception: new RuntimeException('Moodle did not save the chosen editor preference.'));
    }

    /**
     * @When /^I save SmoothLingua answer navigation as "(contents|panel)"$/
     */
    public function navigation(string $mode): void {
        $this->execute('behat_general::i_visit', ['/mod/smoothlingua/preferences.php?section=player']);
        $form = $this->find('css', 'form[method="post"][action$="/mod/smoothlingua/preferences.php"]');
        $this->find('css', 'input[type="hidden"][name="section"][value="player"]', false, $form);
        $this->find('css', 'select[name="navigationmode"]', false, $form)->selectOption($mode);
        $this->find('css', 'input[type="submit"][name="submitbutton"]', false, $form)->click();
        $this->spin(fn(): bool => str_contains($this->getSession()->getCurrentUrl(), '/user/preferences.php'),
            exception: new RuntimeException('Moodle did not save the chosen navigation preference.'));
    }

    /** Получает активный браузер без второго сеанса. */
    private function browser(): RemoteWebDriver {
        return $this->getSession()->getDriver()->getWebDriver();
    }

    /** Ограничивает DOM-проверки одной опубликованной нодой. */
    private function observe(string $node, string $script, array $arguments = []): mixed {
        $selector = json_encode('[data-sl-node-source="' . $node . '"]', JSON_THROW_ON_ERROR);
        $args = json_encode($arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return $this->evaluate_script(<<<JS
            ((args) => {
                const root = document.querySelector($selector);
                const own = selector => [...(root?.querySelectorAll(selector) ?? [])].filter(
                    element => element.closest('[data-sl-node-source]') === root);
                const visible = element => !!element?.getClientRects().length
                    && getComputedStyle(element).visibility === 'visible';
                const fields = own('textarea[data-sl-answer-editor]');
                const field = fields[0];
                const editor = field ? window.tinyMCE?.get(field.id) : null;
                const text = node => node.nodeType === Node.TEXT_NODE ? node.data
                    : node.nodeName === 'BR' ? String.fromCharCode(10)
                    : [...node.childNodes].map(text).join('');
                $script
            })($args)
            JS);
    }

    /** Ждёт связанного редактора и проверяет его нативный элемент. */
    private function target(string $node): array {
        return $this->spin(fn(): mixed => $this->observe($node, <<<'JS'
            if (fields.length !== 1 || field.disabled || field.readOnly) {
                return false;
            }
            if (field.dataset.slAnswerEditor === 'tiny' && editor?.initialized && visible(editor.iframeElement)) {
                return [field.id, editor.iframeElement.id];
            }
            return field.dataset.slAnswerEditor === 'textarea' && visible(field) ? [field.id, null] : false;
            JS), exception: new RuntimeException("No mounted editable Moodle answer for $node."));
    }

    /**
     * @Then /^SmoothLingua node "([a-z0-9-]+)" should use "(TinyMCE|Plain text area)" with label "([^"]+)"$/
     */
    public function editor_dom(string $node, string $choice, string $label): void {
        $this->target($node);
        $valid = $this->observe($node, <<<'JS'
            const tiny = args[0] === 'TinyMCE';
            const labels = [...field.labels];
            return fields.length === 1 && own('h6').length === 1 && visible(own('h6')[0])
                && document.querySelectorAll('[id=' + CSS.escape(field.id) + ']').length === 1
                && labels.length === 1 && labels[0].textContent.trim() === args[1]
                && labels[0].control === field && visible(labels[0])
                && field.dataset.slTextFormat === (tiny ? '1' : '2')
                && (tiny
                    ? editor?.targetElm === field && visible(editor.iframeElement) && own('iframe').length === 1
                    : !editor && visible(field) && own('iframe').length === 0);
            JS, [$choice, $label]);
        if (!$valid) {
            throw new RuntimeException("Unexpected editor, heading, label, or format for $node.");
        }
    }

    /**
     * @Then /^the SmoothLingua answer "([a-z0-9-]+)" should show author seed "(multiline|empty|Ridge seed)"$/
     */
    public function seed(string $node, string $seed): void {
        $this->target($node);
        $this->wait_text($node, match ($seed) {
            'multiline' => self::MULTILINE_SEED,
            'empty' => '',
            'Ridge seed' => $seed,
        });
        if ($this->observe($node, "return Boolean(editor?.getBody().querySelector('tag'));")) {
            throw new RuntimeException('The author seed was interpreted as an HTML element.');
        }
    }

    /** Вводит данные клавиатурой в textarea или тело активного редактора. */
    private function type_answer(string $node, string $value, bool $replace): void {
        [$id, $frame] = $this->target($node);
        $browser = $this->browser();
        if ($frame !== null) {
            $browser->switchTo()->frame($browser->findElement(WebDriverBy::id($frame)));
        }
        try {
            $target = $browser->findElement(WebDriverBy::id($frame === null ? $id : 'tinymce'));
            if ($replace) {
                $target->click();
                $target->sendKeys(WebDriverKeys::CONTROL . 'a' . WebDriverKeys::NULL);
                $target->sendKeys(WebDriverKeys::BACKSPACE);
            }
            if ($value !== '') {
                $target->sendKeys(str_replace("\n", WebDriverKeys::ENTER, $value));
            }
        } finally {
            if ($frame !== null) {
                $browser->switchTo()->defaultContent();
            }
        }
    }

    /**
     * @When /^I replace the SmoothLingua answer in node "([a-z0-9-]+)" with:$/
     */
    public function replace_answer(string $node, PyStringNode $input): void {
        $this->type_answer($node, $input->getRaw(), true);
    }

    /**
     * @When /^I clear the SmoothLingua answer in node "([a-z0-9-]+)"$/
     */
    public function clear_answer(string $node): void {
        $this->type_answer($node, '', true);
    }

    /**
     * @When /^I write a formatted SmoothLingua answer in node "([a-z0-9-]+)"$/
     */
    public function formatted_answer(string $node): void {
        [, $frame] = $this->target($node);
        if ($frame === null) {
            throw new RuntimeException('TinyMCE must be selected to write a formatted answer.');
        }
        $this->type_answer($node, self::FIRST . "\nSecond paragraph\n", true);
        $lang = (string) $this->evaluate_script('document.documentElement.lang');
        $strings = get_string_manager();
        $escaper = new \Behat\Mink\Selector\Xpath\Escaper();
        $label = $escaper->escapeLiteral($strings->get_string('tiny:bullet_list', 'editor_tiny', null, $lang));
        $listlocator = ".//button[@data-mce-name='bullist' and @aria-label=$label]";
        $root = $this->find('css', '[data-sl-node-source="' . $node . '"]');
        if (!$root->find('xpath', $listlocator)?->isVisible()) {
            $more = $escaper->escapeLiteral(
                $strings->get_string('tiny:reveal_or_hide_additional_toolbar_items', 'editor_tiny', null, $lang),
            );
            $this->find('xpath', ".//button[@data-mce-name='overflow-button' and @aria-label=$more and @aria-expanded='false']",
                false, $root)->click();
        }
        $button = $this->find('xpath', $listlocator, false, $root);
        $this->ensure_node_is_visible($button);
        $button->click();
        $this->spin(fn(): bool => $this->observe($node, <<<'JS'
            return !!editor?.hasFocus() && Boolean(editor.selection.getNode().closest('ul > li'));
            JS), exception: new RuntimeException('TinyMCE did not focus a bullet list item.'));
        $this->type_answer($node, 'List item', false);
    }

    /**
     * @When /^I write the "(TinyMCE|Plain text area)" SmoothLingua answer in node "([a-z0-9-]+)"$/
     */
    public function reference_answer(string $choice, string $node): void {
        if ($choice === 'TinyMCE') {
            $this->formatted_answer($node);
        } else {
            $this->type_answer($node, self::PLAIN, true);
        }
    }

    /**
     * @Then /^the SmoothLingua answer draft in "([a-z0-9-]+)" should be "([^"]*)"$/
     */
    public function wait_text(string $node, string $expected): void {
        $this->spin(fn(): bool => $this->observe($node, <<<'JS'
            if (!field) {
                return false;
            }
            const body = editor?.getBody();
            if (field.dataset.slAnswerEditor === 'tiny' && !body) {
                return false;
            }
            const textValue = body
                ? (body.querySelector('br[data-mce-bogus]') && body.textContent === '' ? '' : text(body))
                : field.value;
            return textValue === args[0];
            JS, [$expected]), exception: new RuntimeException("The draft for $node did not retain the expected literal text."));
    }

    /**
     * @When /^I submit the SmoothLingua editor work "([a-z0-9-]+)" using "(submit|redo|check|nextstep|redostep)"$/
     */
    public function editor_action(string $node, string $action): void {
        $root = $this->find('css', '[data-sl-node-source="' . $node . '"]');
        $button = $this->find('xpath', ".//button[@data-sl-work-action='$action' and not(@disabled)]"
            . "[ancestor::*[@data-sl-node-source][1][@data-sl-node-source='$node']]", false, $root);
        $this->ensure_node_is_visible($button);
        $button->click();
    }

    /**
     * @Then /^SmoothLingua node "([a-z0-9-]+)" should render the accepted "(TinyMCE|Plain text area|empty)" answer$/
     */
    public function accepted(string $node, string $kind): void {
        $this->spin(fn(): bool => $this->observe($node, <<<'JS'
            const [answer] = own('.smoothlingua-saved-response');
            if (!visible(answer) || own('.smoothlingua-saved-response').length !== 1 ||
                    own('textarea, iframe, label, [data-sl-work-mark], [data-sl-work-result]').length) {
                return false;
            }
            const region = answer.closest('[role="region"]');
            const title = document.getElementById(region?.getAttribute('aria-labelledby'));
            if (!visible(title) || title.tagName !== 'H6') {
                return false;
            }
            if (args[0] === 'TinyMCE') {
                return [...answer.querySelectorAll('p, ul > li')].map(node => node.textContent)
                    .join('\n') === args[1];
            }
            return text(answer) === (args[0] === 'empty' ? '' : args[2]) && !answer.querySelector('ul, tag, em');
            JS, [$kind, self::FIRST . "\nSecond paragraph\nList item", self::PLAIN]),
            exception: new RuntimeException("The accepted $kind answer in $node has incorrect text, structure, or controls."));
    }

    /**
     * @Then /^the SmoothLingua history should render the "(TinyMCE|Plain text area|empty)" answer$/
     */
    public function historical(string $kind): void {
        $expected = json_encode([$kind, self::FIRST . "\nSecond paragraph\nList item", self::PLAIN], JSON_THROW_ON_ERROR);
        $valid = $this->evaluate_script(<<<JS
            (([kind, rich, plain]) => {
                const answer = document.querySelector('main .sl-written-answer, [role="main"] .sl-written-answer');
                const text = node => node.nodeType === Node.TEXT_NODE ? node.data
                    : node.nodeName === 'BR' ? String.fromCharCode(10) : [...node.childNodes].map(text).join('');
                const paragraphs = [...(answer?.querySelectorAll('p, ul > li') ?? [])].map(node => node.textContent);
                return !!answer?.getClientRects().length && !answer.querySelector('textarea, iframe, script, img')
                    && (kind === 'TinyMCE' ? paragraphs.join(String.fromCharCode(10)) === rich
                        : text(answer) === (kind === 'empty' ? '' : plain) && !answer.querySelector('tag, ul'));
            })($expected)
            JS);
        if (!$valid) {
            throw new RuntimeException('The accepted history lacks the expected safe written answer.');
        }
    }

    /**
     * Открывает новейшую принятую работу с указанным исходным ID владельца.
     *
     * @When /^I open the latest SmoothLingua answer history for "([^"]+)"$/
     * @param string $source Исходный ID, отображаемый как подпись ссылки личной истории.
     */
    public function history_link(string $source): void {
        $list = $this->find('css', 'section[aria-labelledby$="-history"] > ul');
        $link = $this->find('link_exact', $source, false, $list);
        $link->click();
    }

    /**
     * @Then /^the saved SmoothLingua "(TinyMCE|Plain text area)" pair for node "([a-z0-9-]+)" in "([^"]+)" by "([^"]+)" should be "(reference|empty)"$/
     */
    public function saved_pair(string $kind, string $node, string $activity, string $user, string $state): void {
        global $DB;
        $lesson = $DB->get_field('smoothlingua', 'lessonid', ['name' => $activity], MUST_EXIST);
        $userid = $DB->get_field('user', 'id', ['username' => $user], MUST_EXIST);
        $sql = "SELECT av.id, av.textvalue, av.textformat, av.iscorrect
                  FROM {smoothlingua_responsevalue} av
                  JOIN {smoothlingua_response} r ON r.id = av.responseid
                  JOIN {smoothlingua_attempt} a ON a.id = r.attemptid
                  JOIN {smoothlingua_node} n ON n.id = r.nodeid
                 WHERE n.lessonid = :lesson AND a.userid = :author AND a.timesubmitted > 0
                   AND n.sourcekey = :nodekey AND av.inputindex = 1
              ORDER BY a.timesubmitted DESC, a.id DESC";
        $rows = $DB->get_records_sql($sql, ['lesson' => $lesson, 'author' => $userid, 'nodekey' => hash('sha256', $node)], 0, 1);
        $row = reset($rows);
        $format = (int) ($kind === 'TinyMCE' ? FORMAT_HTML : FORMAT_PLAIN);
        if ($row === false || (int) $row->textformat !== $format || $row->iscorrect !== null) {
            throw new RuntimeException('No accepted answer pair with the expected Moodle format and absence of grading.');
        }
        $expected = $state === 'empty' ? '' : self::PLAIN;
        $actual = $row->textvalue;
        if ($state === 'reference' && $format === (int) FORMAT_HTML) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><meta charset="utf-8"><body>' . $actual);
            // TinyMCE добавляет переносы между блоками и пунктами списка при сериализации HTML.
            $layout = (new \Dom\XPath($document))->query(
                './text()[normalize-space(.) = ""] | ./*[local-name() = "ul"]/text()[normalize-space(.) = ""]',
                $document->body,
            );
            foreach ($layout as $whitespace) {
                $whitespace->remove();
            }
            $actual = $document->body->innerHTML;
            $first = htmlspecialchars(self::FIRST, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $expected = '<p>' . $first . '</p><p>Second paragraph</p><ul><li>List item</li></ul>';
        }
        if ($actual !== $expected) {
            throw new RuntimeException('The actual saved answer text differs from the independent reference.');
        }
    }

    /**
     * @Given /^I remember the live SmoothLingua answer "([a-z0-9-]+)"$/
     */
    public function remember_answer(string $node): void {
        [$id] = $this->target($node);
        $value = json_encode($id, JSON_THROW_ON_ERROR);
        $this->execute_script("window.slRememberedEditorField = document.getElementById($value);");
    }

    /**
     * @Then /^the same SmoothLingua answer "([a-z0-9-]+)" should still be mounted$/
     */
    public function same_answer(string $node): void {
        $this->target($node);
        if (!$this->observe($node, 'return field === window.slRememberedEditorField;')) {
            throw new RuntimeException('The unaffected answer was replaced.');
        }
    }

    /** Возвращает активную тетрадь управляемого блока независимо от выданной ветви. */
    private function composition_answer(): string {
        $root = $this->find('xpath', "//*[@data-sl-variant and @data-sl-mode='managed']"
            . "[.//*[@data-sl-title]/*[@data-sl-card-title-text][normalize-space(.)='Managed notebooks']]");
        $selected = $this->find('css', 'a[data-sl-assignment-link][aria-current="true"]', false, $root);
        $panelid = json_encode($selected->getAttribute('aria-controls'), JSON_THROW_ON_ERROR);
        $panel = $this->find('css', '[data-sl-variant-panel][id=' . $panelid . ']', false, $root);
        $owner = $this->find('css', '[data-sl-work-owner][data-sl-node-source]', false, $panel);
        if ($owner->getAttribute('data-sl-assignment-id') !== $selected->getAttribute('data-sl-assignment-id')
                || $owner->getAttribute('data-sl-pass-no') !== $selected->getAttribute('data-sl-pass-no')) {
            throw new RuntimeException('The notebook belongs to a different composition or pass.');
        }
        $this->ensure_node_is_visible($owner);
        $source = $owner->getAttribute('data-sl-node-source');
        $this->execute('behat_mod_smoothlingua_submission::open_work', [$source]);
        $node = $this->find('css', '[data-sl-editor-node][data-sl-node-source]', false, $owner);
        return $node->getAttribute('data-sl-node-source');
    }

    /**
     * @When /^I write "([^"]+)" in the active SmoothLingua composition answer$/
     */
    public function type_composition_answer(string $value): void {
        $this->type_answer($this->composition_answer(), $value, true);
    }

    /**
     * @Then /^the active SmoothLingua composition answer should retain "([^"]+)"$/
     */
    public function composition_draft(string $value): void {
        $this->wait_text($this->composition_answer(), $value);
    }

    /**
     * @Given /^I delay the next real SmoothLingua editor Fragment$/
     */
    public function delay_editor_fragment(): void {
        $installed = $this->browser()->executeAsyncScript(<<<'JS'
            const done = arguments[arguments.length - 1];
            require(['core/fragment', 'core/templates', 'jquery'], (fragment, templates, $) => {
                const trace = window.slEditorFragment = {calls: [], page: document.documentElement, held: null, staleJs: false};
                const run = templates.runTemplateJS;
                templates.runTemplateJS = function(js) {
                    if (trace.held?.js === js) {
                        trace.staleJs = true;
                    }
                    return run.apply(this, arguments);
                };
                const original = fragment.loadFragment;
                fragment.loadFragment = function(...args) {
                    const native = original.apply(this, args);
                    if (args[0] !== 'mod_smoothlingua' || args[1] !== 'answer_editors') {
                        return native;
                    }
                    trace.calls.push(args);
                    if (trace.calls.length !== 1) {
                        return native;
                    }
                    const delivered = $.Deferred();
                    native.done((html, js) => {
                        trace.held = {html, js, release: () => delivered.resolve(html, js)};
                    }).fail((...error) => delivered.reject(...error));
                    return delivered.promise();
                };
                done(true);
            }, () => done(false));
            JS);
        if ($installed !== true) {
            throw new RuntimeException('The native Moodle Fragment module could not be observed.');
        }
    }

    /**
     * @Then /^the held SmoothLingua editor Fragment should describe the live field "([a-z0-9-]+)"$/
     */
    public function held_fragment(string $node): void {
        $this->spin(fn(): bool => $this->observe($node, <<<'JS'
            const trace = window.slEditorFragment;
            const [call] = trace.calls;
            if (!trace.held || trace.calls.length !== 1 || !field) {
                return false;
            }
            const request = call[3];
            const [address] = JSON.parse(request.fields);
            const owner = field.closest('[data-sl-work-owner]');
            const player = owner.closest('[data-sl-view-nonce]');
            const marker = new DOMParser().parseFromString(trace.held.html, 'text/html')
                .querySelector('[data-sl-answer-editors]');
            return trace.page === document.documentElement && !!marker && trace.held.js.trim() !== ''
                && String(call[2]) === player.dataset.slContextid
                && request.viewnonce === player.dataset.slViewNonce && request.page === player.dataset.slLocator
                && String(request.contentid) === player.dataset.slContentId
                && address.workversion === Number(owner.dataset.slWorkVersion)
                && address.ownerid === owner.dataset.slWorkOwner
                && address.nodeid === root.dataset.slEditorNode
                && address.mount === root.dataset.slEditorMount && marker.children.length === 1
                && marker.firstElementChild.dataset.slEditorMount === address.mount
                && Object.keys(address.freechoices).length > 0
                && !editor;
            JS), exception: new RuntimeException('The real held Fragment did not describe one current editor mount.'));
    }

    /**
     * @When /^I deliver the held SmoothLingua editor Fragment after "([a-z0-9-]+)" mounts$/
     */
    public function release_editor_fragment(string $node): void {
        [$id] = $this->target($node);
        $result = $this->browser()->executeAsyncScript(<<<'JS'
            const [id, done] = arguments;
            const trace = window.slEditorFragment;
            const field = document.getElementById(id);
            const focus = document.activeElement;
            const current = window.tinyMCE?.get(id);
            const oldMount = JSON.parse(trace.calls[0][3].fields)[0].mount;
            trace.held.release();
            requestAnimationFrame(() => requestAnimationFrame(() => {
                const active = window.tinyMCE?.get(id);
                const registered = window.tinyMCE?.get() ?? [];
                done({
                    document: trace.page === document.documentElement,
                    field: document.getElementById(id) === field,
                    focus: document.activeElement === focus,
                    currentEditor: !!active && active === current && active.getElement() === field,
                    noStaleJavascript: !trace.staleJs,
                    uniqueEditor: registered.filter(editor => editor.id === id).length === 1,
                    connectedRegistry: registered.every(editor => !editor.id.endsWith('-' + oldMount)
                        && document.contains(editor.getElement()) && document.contains(editor.iframeElement)),
                    noDiscardedIframe: ![...document.querySelectorAll('iframe')].some(frame => frame.id.includes(oldMount)),
                });
            }));
            JS, [$id]);
        if (!is_array($result)) {
            throw new RuntimeException('The stale editor Fragment produced no browser observations.');
        }
        $failed = array_keys(array_filter($result, static fn(bool $passed): bool => !$passed));
        if ($failed !== []) {
            throw new RuntimeException('The stale answer Fragment failed checks ' . implode(', ', $failed));
        }
    }

    /**
     * @When /^I fail only the next accepted SmoothLingua editor initialisation$/
     */
    public function interrupt_editor_initialisation(): void {
        $installed = $this->browser()->executeAsyncScript(<<<'JS'
            const done = arguments[arguments.length - 1];
            require(['core/fragment', 'core/templates'], (fragment, templates) => {
                window.slFailedEditorMounts = [];
                const load = fragment.loadFragment;
                fragment.loadFragment = function(...args) {
                    const native = load.apply(this, args);
                    if (args[0] === 'mod_smoothlingua' && args[1] === 'answer_editors') {
                        fragment.loadFragment = load;
                        native.done((html, editorJs) => {
                            const marker = new DOMParser().parseFromString(html, 'text/html')
                                .querySelector('[data-sl-answer-editors]');
                            if (!marker) {
                                return;
                            }
                            const run = templates.runTemplateJS;
                            templates.runTemplateJS = function(js) {
                                if (js === editorJs) {
                                    window.slFailedEditorMounts = [...marker.children].map(child => child.dataset.slEditorMount);
                                    templates.runTemplateJS = run;
                                    throw new Error('Controlled editor initialisation failure');
                                }
                                return run.apply(this, arguments);
                            };
                        });
                    }
                    return native;
                };
                done(true);
            }, () => done(false));
            JS);
        if ($installed !== true) {
            throw new RuntimeException('Could not observe the native editor initialisation.');
        }
    }

    /**
     * @Then /^SmoothLingua answer "([a-z0-9-]+)" should retain its multiline author seed after editor initialisation failed$/
     */
    public function after_editor_failure(string $node): void {
        $this->spin(fn(): bool => $this->observe($node, <<<'JS'
            const mount = root?.dataset.slEditorMount;
            if (!mount || !window.slFailedEditorMounts?.includes(mount) || fields.length !== 1
                    || !visible(field) || field.readOnly || field.disabled || editor || own('iframe').length !== 0) {
                return false;
            }
            const registered = window.tinyMCE?.get() ?? [];
            const fallback = document.createElement('template');
            fallback.innerHTML = field.value;
            return field.dataset.slTextFormat === '1' && field.value === field.defaultValue
                && text(fallback.content) === args[0] && !fallback.content.querySelector('tag')
                && registered.every(instance => document.contains(instance.getElement())
                    && document.contains(instance.iframeElement));
            JS, [self::MULTILINE_SEED]),
            exception: new RuntimeException('The failed editor mount did not retain its literal seed in an editable textarea.'));
    }

    /**
     * @When /^I remember the real authorised SmoothLingua editor Fragment$/
     */
    public function remember_author_fragment(): void {
        $this->answerfragment = $this->spin(fn(): mixed => $this->evaluate_script(<<<'JS'
            (() => {
                const trace = window.slEditorFragment;
                if (!trace?.held?.js || !trace.held.html.includes('data-sl-answer-editors')) {
                    return false;
                }
                const [call] = trace.calls;
                trace.held.release();
                return [String(call[2]), call[3]];
            })()
            JS), exception: new RuntimeException('No successful authorised editor Fragment was captured.'));
    }

    /**
     * @Then /^the remembered SmoothLingua editor Fragment should reject this viewer$/
     */
    public function unauthorized_fragment(): void {
        if ($this->answerfragment === null) {
            throw new RuntimeException('The authorised editor Fragment was not captured.');
        }
        $result = $this->browser()->executeAsyncScript(<<<'JS'
            const [context, args, done] = arguments;
            require(['core/fragment'], fragment => {
                fragment.loadFragment('mod_smoothlingua', 'answer_editors', context, args)
                    .done((html, js) => done({denied: false, html: html.trim(), js: js.trim()}))
                    .fail(() => done({denied: true}));
            }, () => done({missing: true}));
            JS, $this->answerfragment);
        if (!($result['denied'] ?? false) && ($result['html'] ?? null) !== '') {
            throw new RuntimeException('Moodle returned editor content to another viewer.');
        }
        if (!($result['denied'] ?? false) && ($result['js'] ?? null) !== '') {
            throw new RuntimeException('Moodle returned editor JavaScript to another viewer.');
        }
    }

    /**
     * @Then /^SmoothLingua answer "([a-z0-9-]+)" should offer no attachment tools$/
     */
    public function no_attachment_tools(string $node): void {
        $this->target($node);
        if (!$this->observe($node, <<<'JS'
            const plugins = Object.keys(editor?.plugins ?? {});
            return Boolean(editor?.initialized) &&
                !plugins.some(name => ['tiny_media', 'tiny_recordrtc', 'image', 'media'].includes(name)) &&
                own('input[type=file], [data-filemanager], .filemanager, .file-picker, .fp-repo-area').length === 0;
            JS)) {
            throw new RuntimeException('TinyMCE exposed an attachment or recording control for an answer.');
        }
    }

    /**
     * @Given /^I change only the outgoing SmoothLingua answer "(format|attachment)" once$/
     */
    public function invalidate_submission(string $which): void {
        $mode = json_encode($which, JSON_THROW_ON_ERROR);
        $this->execute_script(<<<JS
            (() => {
                const mode = $mode;
                const original = window.fetch;
                window.slRejectedEditorCommand = null;
                window.fetch = function(url, options) {
                    if (!String(url).includes('/mod/smoothlingua/check.php') || options?.method !== 'POST') {
                        return original.apply(this, arguments);
                    }
                    window.fetch = original;
                    const body = new URLSearchParams(options.body);
                    const payload = JSON.parse(body.get('payload'));
                    const value = payload.input.flatMap(item => item.values).find(item =>
                        Object.hasOwn(item, 'textformat'));
                    if (mode === 'format') {
                        value.textformat = 99;
                    } else {
                        value.itemid = 234567;
                    }
                    body.set('payload', JSON.stringify(payload));
                    return original.call(this, url, {...options, body}).then(response => {
                        response.clone().json().then(data => {
                            window.slRejectedEditorCommand = {status: response.status, data};
                        });
                        return response;
                    });
                };
            })();
            JS);
    }

    /**
     * @Then /^Moodle should reject the changed SmoothLingua answer without accepting work$/
     */
    public function rejected_submission(): void {
        $this->spin(fn(): bool => (bool) $this->evaluate_script(<<<'JS'
            (() => {
                const result = window.slRejectedEditorCommand;
                return result?.status >= 400 && result.data?.state === 'error' &&
                    !result.data.cardhtml && !result.data.statisticshtml;
            })()
            JS), exception: new RuntimeException('The altered answer command was not rejected safely by Moodle.'));
    }
}
