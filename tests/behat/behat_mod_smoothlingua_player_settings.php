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
use Facebook\WebDriver\WebDriverBy;
use mod_smoothlingua\local\content\identity;

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Наблюдает реальные сохранения настроек и реакцию текущего документа.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_player_settings extends behat_base {
    /** @var string Корень настроек текущего урока в штатной области Moodle. */
    private const string SETTINGS = '#theme_boost-drawers-blocks [data-sl-settings]';

    /** @var array<string> Порядок флажков в верстке и в записи сценариев. */
    private const array FLAGS = ['hidecompleted', 'autoexpand', 'expandmedia', 'subtitles'];

    /** Проверяет наблюдение независимо от настройки PHP assertions. */
    private function check(bool $passed, string $message): void {
        if (!$passed) {
            throw new RuntimeException($message);
        }
    }

    /** Возвращает опубликованный экземпляр и штатный CM по уникальному имени сценария. */
    private function activity(string $name): stdClass {
        global $DB;
        $instance = $DB->get_record('smoothlingua', ['name' => $name], 'id,course,lessonid', MUST_EXIST);
        $instance->cmid = (int) get_coursemodule_from_instance(
            'smoothlingua',
            $instance->id,
            $instance->course,
            false,
            MUST_EXIST,
        )->id;
        return $instance;
    }

    /**
     * @When /^I open the published SmoothLingua settings lesson "([^"]+)"$/
     * @param string $name Имя опубликованного экземпляра.
     */
    public function open_lesson(string $name): void {
        $url = new moodle_url('/mod/smoothlingua/view.php', ['id' => $this->activity($name)->cmid]);
        $this->getSession()->visit($url->out(false));
    }

    /**
     * @When /^I save SmoothLingua profile player flags "([01]{4})" and navigation "(contents|panel)"$/
     * @param string $bits Четыре флажка в порядке урока.
     * @param string $navigation Режим навигации в штатной форме Moodle.
     */
    public function save_profile(string $bits, string $navigation): void {
        $this->getSession()->visit((new moodle_url('/user/preferences.php'))->out(false));
        $this->find('css', 'a[href*="/mod/smoothlingua/preferences.php"][href*="section=player"]')->click();
        foreach (self::FLAGS as $index => $flag) {
            $field = $this->find('css', 'input[type=checkbox][name="' . $flag . '"]');
            if ($field->isChecked() !== ($bits[$index] === '1')) {
                $field->click();
            }
        }
        $this->find('css', 'select[name="navigationmode"]')->selectOption($navigation);
        $this->find('css', '[name="submitbutton"]')->click();
        $this->spin(
            fn(): bool => str_contains($this->getSession()->getCurrentUrl(), '/user/preferences.php'),
            exception: new RuntimeException('Profile save did not finish.'),
        );
    }

    /** Возвращает селектор одного нативного флажка. */
    private function flag_selector(string $flag): string {
        return self::SETTINGS . ' input[type=checkbox][data-sl-preference="' . $flag . '"]';
    }

    /**
     * @When /^I toggle the SmoothLingua lesson setting "(hidecompleted|autoexpand|expandmedia|subtitles)"$/
     * @param string $flag Флажок в открытой штатной области Moodle.
     */
    public function toggle_flag(string $flag): void {
        $this->native_click($this->flag_selector($flag));
    }

    /** Посылает клик WebDriver, который можно выполнять и до завершения текущего AJAX. */
    private function native_click(string $selector): void {
        $this->getSession()->getDriver()->getWebDriver()->findElement(WebDriverBy::cssSelector($selector))->click();
    }

    /** Сверяет состояние текущих флажков через DOM-свойства, включая disabled. */
    private function flags_are(string $bits, bool $enabled = true): bool {
        $expected = json_encode($bits, JSON_THROW_ON_ERROR);
        $disabled = $enabled ? 'false' : 'true';
        return (bool) $this->evaluate_script(<<<JS
            (() => {
                const inputs = [...document.querySelectorAll('[data-sl-settings] input[type=checkbox]')];
                return inputs.length === 4 && inputs.every(input => input.disabled === $disabled)
                    && inputs.map(input => Number(input.checked)).join('') === $expected;
            })()
            JS);
    }

    /**
     * @Then /^the SmoothLingua lesson settings should be "([01]{4})" and (enabled|disabled)$/
     * @param string $bits Ожидаемые живые отметки.
     * @param string $access Доступность всех четырёх флажков.
     */
    public function assert_flags(string $bits, string $access): void {
        $this->spin(fn(): bool => $this->flags_are($bits, $access === 'enabled'), exception: new RuntimeException(
            "Incorrect SmoothLingua settings state: expected $bits and $access.",
        ));
    }

    /**
     * @Then /^the SmoothLingua settings drawer should have the exact "(en|ru)" controls:$/
     * @param string $language Ожидаемая локаль документа.
     * @param TableNode $table Четыре подписи и ключа в визуальном порядке.
     */
    public function drawer_contract(string $language, TableNode $table): void {
        $expected = json_encode($table->getRows(), JSON_THROW_ON_ERROR);
        $this->check((bool) $this->evaluate_script(<<<JS
            (() => {
                const expected = $expected;
                const roots = [...document.querySelectorAll('[data-sl-settings]')];
                const player = document.querySelector('[data-sl-lesson]');
                const block = roots[0];
                if (roots.length !== 1 || !block?.closest('#theme_boost-drawers-blocks') ||
                        !block.getClientRects().length || !player?.dataset.slCmid ||
                        player.dataset.slCmid !== block.dataset.slCmid ||
                        document.documentElement.lang !== '$language' ||
                        player.querySelector('[data-sl-preference], [data-sl-preference-retry]') ||
                        document.querySelector('[name=navigationmode], [name=preference_htmleditor]')) {
                    return false;
                }
                const fields = [...block.querySelectorAll('input, select, textarea')];
                const labels = block.querySelectorAll('label');
                const status = block.querySelectorAll('[role=status][data-sl-preference-status]');
                const buttons = block.querySelectorAll('button');
                return fields.length === 4 && labels.length === 4 && status.length === 1 &&
                    buttons.length === 1 && buttons[0].type === 'button' &&
                    buttons[0].matches('[data-sl-preference-retry][hidden]') &&
                    document.querySelectorAll('[data-sl-preference]').length === 4 &&
                    fields.every((field, i) => {
                        const [flag, label] = expected[i];
                        return field.type === 'checkbox' && field.dataset.slPreference === flag &&
                            field.id && document.querySelectorAll('#' + CSS.escape(field.id)).length === 1 &&
                            field.labels.length === 1 && field.labels[0] === labels[i] &&
                            labels[i].htmlFor === field.id && labels[i].innerText.trim() === label;
                    });
            })()
            JS), 'Settings markup, labels or drawer/CM placement do not match the contract.');
    }

    /** Читает только строки целевого урока и пользователя из Behat DB. */
    private function saved_flags(string $name, string $username): array {
        global $DB;
        $userid = $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $rows = $DB->get_records('smoothlingua_player_pref', [
            'lessonid' => $this->activity($name)->lessonid,
            'userid' => $userid,
        ], 'id ASC', 'id,flag,value');
        $flags = array_column($rows, 'value', 'flag');
        $this->check(count($flags) === count($rows), 'Duplicate preference keys for one lesson and user.');
        return array_map(strval(...), $flags);
    }

    /**
     * @Then /^the stored SmoothLingua flags for "([^"]+)" in "([^"]+)" should be "([01-]{4})"$/
     * @param string $username Пользователь Moodle.
     * @param string $name Имя экземпляра урока.
     * @param string $bits Дефис соответствует отсутствующей строке, ноль — сохранённому false.
     */
    public function assert_saved_flags(string $username, string $name, string $bits): void {
        $flags = $this->saved_flags($name, $username);
        $actual = '';
        foreach (self::FLAGS as $flag) {
            $actual .= $flags[$flag] ?? '-';
        }
        $this->check($bits === $actual && array_diff_key($flags, array_flip(self::FLAGS)) === [],
            "Incorrect persisted flags for $username in $name: expected $bits, got $actual.");
    }

    /**
     * @Given /^I observe the SmoothLingua lesson preference requests$/
     */
    public function observe_requests(): void {
        $this->execute_script(<<<'JS'
            const method = 'mod_smoothlingua_set_lesson_preference';
            const trace = window.slSettingsBehat = {
                requests: [], otherWrites: [], editorAutosaves: 0, holdNext: false, release: null,
            };
            const send = window.fetch.bind(window);
            const lesson = document.querySelector('[data-sl-lesson]');
            const cmid = lesson.dataset.slCmid;
            window.fetch = async (target, init) => {
                const url = new URL(target instanceof Request ? target.url : target, location.href);
                if (url.origin !== location.origin || init?.method !== 'POST') {
                    return send(target, init);
                }
                const ajax = url.pathname.endsWith('/lib/ajax/service.php');
                const calls = ajax ? JSON.parse(init.body || '[]') : [];
                const session = Boolean(M.cfg.sesskey) && url.searchParams.get('sesskey') === M.cfg.sesskey &&
                    init.credentials === 'same-origin';
                if (calls.some(call => call.methodname === method)) {
                    const request = {calls, cmid, route: ajax, session};
                    trace.requests.push(request);
                    const hold = trace.holdNext;
                    trace.holdNext = false;
                    const response = await send(target, init);
                    request.response = await response.clone().json();
                    if (hold) {
                        await new Promise(resolve => { trace.release = resolve; });
                    }
                    return response;
                }
                const call = calls[0];
                if (session && calls.length === 1 && call.index === 0 && call.methodname === 'tiny_autosave_update_session') {
                    const editor = document.getElementById(call.args?.elementid);
                    if (editor?.matches('textarea[data-sl-answer-editor="tiny"]') && editor.closest('[data-sl-lesson]') === lesson) {
                        trace.editorAutosaves++;
                        return send(target, init);
                    }
                }
                const allowed = new Set(['core_get_fragment', 'core_get_string', 'core_get_strings',
                    'core_get_component_strings', 'core_output_load_template_with_dependencies', 'core_session_touch',
                    'core_user_update_user_preferences']);
                if ((url.pathname.includes('/mod/smoothlingua/') && !ajax) ||
                        calls.some(call => !allowed.has(call.methodname) ||
                            (call.methodname === 'core_user_update_user_preferences' &&
                                JSON.stringify(call.args).includes('smoothlingua')))) {
                    const methods = calls.map(({methodname}) => /^[a-z0-9_]+$/.test(methodname ?? '') ? methodname : '(invalid)');
                    trace.otherWrites.push({path: url.pathname, methods});
                }
                return send(target, init);
            };
            JS);
    }

    /**
     * @Then /^the observed SmoothLingua preference writes should be:$/
     * @param TableNode $writes Порядок точных вызовов в текущем документе.
     */
    public function assert_requests(TableNode $writes): void {
        $trace = $this->evaluate_script('JSON.parse(JSON.stringify(window.slSettingsBehat))');
        $this->check(empty($trace['otherWrites']), 'Unexpected request during lesson preferences: '
            . json_encode($trace['otherWrites'], JSON_THROW_ON_ERROR));
        $this->check(count($trace['requests']) === count($writes->getRows()), 'Unexpected number of AJAX preference requests.');
        foreach ($writes->getRows() as $index => [$flag, $value]) {
            $request = $trace['requests'][$index];
            $expected = ['cmid' => $request['cmid'], 'flag' => $flag, 'value' => $value];
            $calls = $request['calls'];
            $responses = $request['response'] ?? [];
            $this->check($request['route'] && $request['session'] && count($calls) === 1 && count($responses) === 1 &&
                $calls[0]['index'] === 0 && $calls[0]['methodname'] === 'mod_smoothlingua_set_lesson_preference' &&
                $this->same_tuple($expected, $calls[0]['args']) && $responses[0]['error'] === false &&
                $this->same_tuple($expected, $responses[0]['data']), "Incorrect AJAX envelope for $flag at index $index.");
        }
    }

    /** Сопоставляет точные ключи и типы, независимо от порядка ключей JSON. */
    private function same_tuple(array $expected, array $actual): bool {
        ksort($expected);
        ksort($actual);
        return $actual === $expected;
    }

    /**
     * @Given /^I remember the open SmoothLingua settings exercise draft:$/
     * @param TableNode $table Вид контрола, исходный ID ноды и значения несданного ввода.
     */
    public function remember_draft(TableNode $table): void {
        $expected = json_encode($table->getRows(), JSON_THROW_ON_ERROR);
        $missing = $this->evaluate_script('(expected => {' . <<<'JS'
            const root = document.querySelector('[data-sl-lesson]');
            const settings = document.querySelector('[data-sl-settings]');
            if (!root || !settings) return 'the current lesson and its settings';
            for (const [kind, source, value] of expected) {
                const matches = root.querySelectorAll('[data-sl-node-source="' + CSS.escape(source) + '"]');
                if (matches.length !== 1 || !hasDraft(matches[0], kind, value)) return kind + ' in ' + source;
            }

            const scope = '[data-sl-field], button[data-sl-tab], [data-sl-ordering-item], iframe';
            const snapshot = element => {
                const editor = element instanceof HTMLIFrameElement ? element.contentDocument?.body : null;
                return [
                    element.value, element.checked, element.getAttribute('aria-selected'),
                    element.closest('[data-sl-ordering-destination], [data-sl-ordering-bank]'),
                    editor, editor?.innerHTML,
                ];
            };
            const fields = [...root.querySelectorAll(scope)];
            const before = fields.map(snapshot);
            window.slSettingsDraft = {check: () =>
                root === document.querySelector('[data-sl-lesson]') &&
                settings === document.querySelector('[data-sl-settings]') &&
                fields.every((element, index) => element.isConnected &&
                    snapshot(element).every((value, part) => value === before[index][part]))};
            return null;

            function hasDraft(node, kind, value) {
                switch (kind) {
                    case 'text':
                        return node.querySelector('input[type=text][data-sl-field]')?.value === value;
                    case 'radio': {
                        const selected = node.querySelectorAll('input[type=radio][data-sl-field]:checked');
                        return selected.length === 1 && selected[0].value === value;
                    }
                    case 'ordering': {
                        const [item, position] = value.split(':');
                        const placed = node.querySelector('[data-sl-ordering-item="' + CSS.escape(item) + '"]');
                        return placed?.closest('[data-sl-ordering-destination]')?.dataset.slOrderingDestination === position;
                    }
                    case 'TinyMCE': {
                        const textarea = node.querySelector('textarea[data-sl-answer-editor]');
                        const body = textarea && document.getElementById(textarea.id + '_ifr')?.contentDocument?.body;
                        return body?.isContentEditable && body.textContent.includes(value);
                    }
                    default:
                        return false;
                }
            }
            JS . '})(' . $expected . ')');
        $this->check($missing === null, 'Missing expected unsent lesson draft: ' . $missing);
    }

    /**
     * @Then /^the remembered SmoothLingua settings exercise draft should still be mounted and unchanged$/
     */
    public function unchanged_draft(): void {
        $this->check((bool) $this->evaluate_script('window.slSettingsDraft?.check()'), 'The current exercise draft was lost.');
    }

    /**
     * Проверяет последнее намерение, пока Moodle ещё не доставил более ранний ответ.
     *
     * @param string $name Урок, сохраняющий первый и последний флажок.
     */
    private function rapid_toggle(string $name): void {
        $this->execute_script('window.slSettingsBehat.holdNext = true;');
        try {
            $this->toggle_flag('expandmedia');
            $this->spin(fn(): bool => (bool) $this->evaluate_script('Boolean(window.slSettingsBehat.release)'),
                exception: new RuntimeException('The original Moodle AJAX response did not arrive.'));
            $this->check($this->flags_are('0010'), 'The selected preference was not applied before its response.');
            $this->assert_requests(new TableNode([['expandmedia', '1']]));
            $this->assert_saved_flags('robin', $name, '--1-');
            $this->assert_live_video_disclosure(true);
            $this->toggle_flag('expandmedia');
            $this->check($this->flags_are('0000'), 'The later intent did not immediately replace the earlier selection.');
            $this->assert_live_video_disclosure(false);
            $this->check($this->evaluate_script('window.slSettingsBehat.requests.length') === 1,
                'The same flag sent a second request before the previous response was released.');
        } finally {
            $this->execute_script('window.slSettingsBehat.release?.(); window.slSettingsBehat.holdNext = false;');
        }
    }

    /** Читает открытие сохранённого video-узла до освобождения удержанного ответа. */
    private function assert_live_video_disclosure(bool $expanded): void {
        $expected = $expanded ? 'true' : 'false';
        $this->check((bool) $this->evaluate_script(<<<JS
            (() => {
                const video = window.slSettingsMedia?.media;
                const owner = video?.closest('[data-sl-entry]');
                const toggles = [...(owner?.querySelectorAll('button[data-sl-disclosure]') ?? [])]
                    .filter(button => button.closest('[data-sl-entry]') === owner);
                const id = toggles[0]?.getAttribute('aria-controls');
                const panel = id && document.getElementById(id);
                return toggles.length === 1 && panel?.contains(video) &&
                    toggles[0].getAttribute('aria-expanded') === '$expected' && panel.hidden === !$expected;
            })()
            JS), 'The mounted video disclosure did not reflect the pending preference.');
    }

    /**
     * Занимает блокировку другого процесса для реального отказа сервиса.
     * @param string $name Урок, чей настоящий замок временно занят другим соединением.
     */
    private function fail_locked_write(string $name): void {
        global $DB;
        $activity = $this->activity($name);
        $source = $DB->get_field('smoothlingua_lesson', 'sourcekey', ['id' => $activity->lessonid], MUST_EXIST);
        $lock = \core\lock\lock_config::get_lock_factory('mod_smoothlingua_import')->get_lock(
            identity::lesson_lock_key((int) $activity->course, $source),
            0,
        );
        $this->check($lock !== false, 'Could not arrange the independent Moodle lesson lock.');
        try {
            $this->toggle_flag('expandmedia');
            $this->spin(fn(): bool => (bool) $this->evaluate_script(<<<'JS'
                window.slSettingsBehat.requests[0]?.response?.[0]?.exception?.errorcode === 'lessonpreferencesbusy'
                JS), exception: new RuntimeException('Moodle did not reject the locked preference request.'));
        } finally {
            $lock->release();
        }
    }

    /**
     * Нажимает существующую нижнюю ссылку, держащую канонический URL Moodle.
     * @param string $name Имя разрешённого соседнего урока.
     */
    private function follow_adjacent_lesson(string $name): void {
        $target = $this->activity($name)->cmid;
        $targetid = (string) $target;
        $link = $this->getSession()->getPage()->find('xpath',
            "//*[@data-sl-footer-navigation]//a[contains(concat(@href,'&'),'id=$targetid&')]");
        $this->check($link !== null && $link->isVisible(), 'Missing visible lower navigation to the other lesson.');
        $link->click();
    }
    /**
     * @When /^I type "([^"]+)" into the mounted SmoothLingua TinyMCE answer in "([a-z0-9-]+)"$/
     * @param string $text Набираемый несданный ответ.
     * @param string $source Исходный ID ноды, которой принадлежит редактор.
     */
    public function type_editor_draft(string $text, string $source): void {
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $closed = $driver->findElements(WebDriverBy::xpath(
            "//*[@data-sl-lesson]//*[@data-sl-node-source='$source']//button[@data-sl-disclosure and @aria-expanded='false']"
                . "[ancestor::*[@data-sl-node-source][1][@data-sl-node-source='$source']]",
        ));
        $this->check(count($closed) <= 1, 'Expected at most one closed disclosure for the specified answer.');
        if ($closed !== []) {
            $closed[0]->click();
        }

        $selector = '[data-sl-lesson] [data-sl-node-source="' . $source . '"] textarea[data-sl-answer-editor]';
        $frameid = $this->spin(fn(): ?string => $driver->executeScript(<<<'JS'
            const fields = document.querySelectorAll(arguments[0]);
            if (fields.length !== 1 || !fields[0].id) return null;
            const owner = fields[0].closest('[data-sl-node-source]');
            const frame = document.getElementById(fields[0].id + '_ifr');
            return frame && owner.contains(frame) && !frame.closest('[hidden]') && frame.getClientRects().length &&
                getComputedStyle(frame).visibility === 'visible' && frame.contentDocument?.body?.isContentEditable
                ? frame.id : null;
            JS, [$selector]), exception: new RuntimeException('The specified TinyMCE answer did not become visible and editable.'));
        $frame = $driver->findElement(WebDriverBy::id($frameid));
        $driver->switchTo()->frame($frame);
        try {
            $body = $driver->findElement(WebDriverBy::cssSelector('body[contenteditable=true]'));
            $body->click();
            $body->sendKeys($text);
        } finally {
            $driver->switchTo()->defaultContent();
        }
        $this->spin(fn(): bool => $driver->executeScript(
            'return arguments[0].contentDocument.body.textContent.includes(arguments[1]);',
            [$frame, $text],
        ), exception: new RuntimeException('The typed draft is absent from the specified TinyMCE editor.'));
    }

    /**
     * @When /^I play, pause and close the stock SmoothLingua video "([a-z0-9-]+)"$/
     * @param string $source Исходный ID опубликованной медиакарточки.
     */
    public function play_pause_and_close(string $source): void {
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $hash = hash('sha256', $source);
        $cards = $driver->findElements(WebDriverBy::xpath(
            "//*[@data-sl-lesson]//a[contains(@href, '/mod/smoothlingua/card.php?')"
                . " and contains(concat(@href, '&'), 'node=$hash&')]/ancestor::*[@data-sl-entry][1]",
        ));
        $this->check(count($cards) === 1, 'Expected one card for the published video.');
        $card = $cards[0];
        $media = $card->findElement(WebDriverBy::cssSelector('video.vjs-tech'));
        $this->spin(fn(): bool => $driver->executeScript(
            'const video = arguments[0]; return video.readyState >= 1 && video.paused && !video.autoplay && video.currentTime === 0;',
            [$media],
        ), exception: new RuntimeException('The opened video did not wait paused at zero for the first play.'));
        $card->findElement(WebDriverBy::cssSelector('.vjs-big-play-button'))->click();
        $this->spin(fn(): bool => $driver->executeScript(
            'const video = arguments[0]; return !video.paused && video.currentTime > 0.12;',
            [$media],
        ), exception: new RuntimeException('The stock first-play button did not start the video.'));
        $card->findElement(WebDriverBy::cssSelector('.vjs-control-bar .vjs-play-control'))->click();
        $this->spin(fn(): bool => $driver->executeScript(<<<'JS'
            const media = arguments[0];
            if (!media.paused || media.currentTime <= 0 || media.seeking) return false;
            window.slSettingsMedia = {media, time: media.currentTime};
            return true;
            JS, [$media]), exception: new RuntimeException('The stock pause button did not retain the playback position.'));
        $card->findElement(WebDriverBy::cssSelector('button[data-sl-disclosure][aria-expanded=true]'))->click();
        $this->assert_video();
    }

    /** Сверяет исходный video-узел, позицию и невозможность скрытого перезапуска. */
    private function assert_video(): void {
        $this->check((bool) $this->evaluate_script(<<<'JS'
            (() => {
                const s = window.slSettingsMedia;
                return s?.media.isConnected && s.media.paused && !s.media.seeking &&
                    Math.abs(s.media.currentTime - s.time) < 0.05 && !s.media.autoplay;
            })()
            JS), 'The mounted video resumed, was replaced, or lost its playback position.');
    }

    /**
     * @When /^I exercise the real SmoothLingua settings race "(delayed response|lesson lock)" in "([^"]+)" towards "([^"]+)"$/
     * @param string $condition Задержка доставки успешного POST или серверный отказ.
     * @param string $name Урок, сохраняющий локальный флажок.
     * @param string $adjacent Видимая цель нижней навигации.
     */
    public function exercise_race(string $condition, string $name, string $adjacent): void {
        if ($condition === 'delayed response') {
            $this->rapid_toggle($name);
            $this->spin(fn(): bool => (bool) $this->evaluate_script(
                "Boolean(window.slSettingsBehat.requests[1]?.response && "
                    . "!document.querySelector('[data-sl-preference-status]').textContent.trim())",
            ), exception: new RuntimeException('The newest request was not confirmed.'));
            $this->assert_requests(new TableNode([['expandmedia', '1'], ['expandmedia', '0']]));
            $this->assert_flags('0000', 'enabled');
            $this->unchanged_draft();
            $this->assert_video();
            return;
        }
        $this->fail_locked_write($name);
        $this->assert_recoverable_error();
        $this->assert_saved_flags('robin', $name, '----');
        $url = $this->getSession()->getCurrentUrl();
        $this->follow_adjacent_lesson($adjacent);
        $this->check($url === $this->getSession()->getCurrentUrl(), 'Lower navigation discarded the unconfirmed setting.');
        $this->unchanged_draft();
        $this->assert_video();
        $this->verify_retry_before_navigation($url);
        $target = $this->activity($adjacent)->cmid;
        $this->spin(fn(): bool => (int) $this->evaluate_script(
            "document.querySelector('[data-sl-lesson]')?.dataset.slCmid",
        ) === $target, exception: new RuntimeException('Navigation did not resume at its original target after retry.'));
    }

    /** Сверяет точный повтор до доставки подтверждения и разрешения перехода. */
    private function verify_retry_before_navigation(string $url): void {
        $this->execute_script('window.slSettingsBehat.holdNext = true;');
        try {
            $this->native_click(self::SETTINGS . ' [data-sl-preference-retry]');
            $this->spin(fn(): bool => (bool) $this->evaluate_script('Boolean(window.slSettingsBehat.release)'),
                exception: new RuntimeException('Moodle did not return the retry confirmation.'));
            $trace = $this->evaluate_script('JSON.parse(JSON.stringify(window.slSettingsBehat.requests))');
            $this->check(count($trace) === 2 && $trace[0]['calls'] === $trace[1]['calls'],
                'Retry did not resend the single rejected intention.');
            $expected = ['cmid' => $trace[0]['cmid'], 'flag' => 'expandmedia', 'value' => '1'];
            $this->check($trace[1]['response'][0]['error'] === false &&
                $this->same_tuple($expected, $trace[1]['response'][0]['data']), 'Moodle did not confirm the retry.');
            $this->check($url === $this->getSession()->getCurrentUrl(), 'Navigation started before delivery of the retry result.');
        } finally {
            $this->execute_script('window.slSettingsBehat.release?.(); window.slSettingsBehat.holdNext = false;');
        }
    }

    /** Проверяет локализованное сообщение, доступную кнопку и сохранённое оптимистичное состояние. */
    private function assert_recoverable_error(): void {
        $this->spin(fn(): bool => (bool) $this->evaluate_script(<<<'JS'
            (() => {
                const status = document.querySelector('[data-sl-preference-status]');
                const retry = document.querySelector('[data-sl-preference-retry]');
                return status?.innerText.trim() === 'Could not save the lesson setting.' &&
                    retry?.innerText.trim() === 'Try again' && !retry.disabled && !retry.hidden;
            })()
            JS), exception: new RuntimeException('Missing localized retry after the rejected save.'));
        $this->check($this->flags_are('0010'), 'The rejected save lost the current intent.');
    }

    /**
     * @When /^I accept an earlier work fragment after editing settings in two browser tabs for "([^"]+)"$/
     * @param string $name Тот же опубликованный урок в двух вкладках.
     */
    public function accept_earlier_work_fragment(string $name): void {
        $this->store_clean_key_in_second_tab($name);
        $this->assert_flags('1111', 'enabled');
        $this->observe_requests();
        $this->hold_work_fragment();
        try {
            $driver = $this->getSession()->getDriver()->getWebDriver();
            $tabs = $driver->findElements(WebDriverBy::xpath(
                '//*[@data-sl-lesson]//button[@data-sl-tab and @role="tab" and @data-sl-branch]'
                    . '[ancestor::*[@data-sl-work-owner][1][@data-sl-node-source="route-owner"]]'
                    . '[span[@data-sl-card-title-text and normalize-space(.)="Marsh route"]]',
            ));
            $this->check(count($tabs) === 1, 'Expected one Marsh route tab in the route owner.');
            $tabs[0]->click();
            $this->spin(fn(): bool => (bool) $this->evaluate_script('Boolean(window.slSettingsReleaseWork)'),
                exception: new RuntimeException('Moodle did not return the work fragment to hold.'));
            $this->toggle_flag('subtitles');
            $this->spin(fn(): bool => (bool) $this->evaluate_script(
                "Boolean(window.slSettingsBehat.requests[0]?.response?.[0]?.data?.value === '0' && "
                    . "!document.querySelector('[data-sl-preference-status]').textContent.trim())",
            ), exception: new RuntimeException('The later write was not confirmed before fragment delivery.'));
            $this->assert_requests(new TableNode([['subtitles', '0']]));
        } finally {
            $this->execute_script('window.slSettingsReleaseWork?.();');
        }
    }

    /** Меняет другой флажок штатным действием на той же странице во второй вкладке. */
    private function store_clean_key_in_second_tab(string $name): void {
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $original = $driver->getWindowHandle();
        $url = $this->getSession()->getCurrentUrl();
        $driver->switchTo()->newWindow();
        try {
            $driver->get($url);
            $this->assert_flags('1111', 'enabled');
            $this->execute('behat_mod_smoothlingua::open_settings_drawer', []);
            $this->toggle_flag('hidecompleted');
            $this->spin(fn(): bool => ($this->saved_flags($name, 'robin')['hidecompleted'] ?? null) === '0',
                exception: new RuntimeException('The other tab did not store the clean key.'));
        } finally {
            $driver->close();
            $driver->switchTo()->window($original);
        }
    }

    /** Задерживает доставку действительного ответа work_variant без изменения его тела. */
    private function hold_work_fragment(): void {
        $this->execute_script(<<<'JS'
            const send = window.fetch.bind(window);
            window.fetch = async (target, init) => {
                const url = new URL(target instanceof Request ? target.url : target, location.href);
                const observed = url.origin === location.origin && url.pathname.endsWith('/lib/ajax/service.php') &&
                    init?.method === 'POST' && JSON.parse(init.body || '[]').some(call =>
                        call.methodname === 'core_get_fragment' && call.args.component === 'mod_smoothlingua'
                            && call.args.callback === 'work_variant');
                const response = await send(target, init);
                if (observed && !window.slSettingsReleaseWork) {
                    const envelope = await response.clone().json();
                    if (envelope[0]?.error === false && typeof envelope[0].data?.html === 'string') {
                        await new Promise(resolve => { window.slSettingsReleaseWork = resolve; });
                    }
                }
                return response;
            };
            JS);
    }

    /**
     * @Then /^Moodle should allow "([^"]+)" to view "([^"]+)" without submitting work$/
     * @param string $username Пользователь, которому разрешён просмотр.
     * @param string $name Проверяемый опубликованный урок.
     */
    public function assert_view_only(string $username, string $name): void {
        global $DB;
        $userid = (int) $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $context = \core\context\module::instance($this->activity($name)->cmid);
        $this->check(has_capability('mod/smoothlingua:view', $context, $userid)
            && !has_capability('mod/smoothlingua:submit', $context, $userid),
            'Expected Moodle view permission without submit permission in the specified activity.');
    }

    /**
     * @When /^the real Moodle preference transport for "([^"]+)" rejects:$/
     * @param string $name Урок, используемый как цель запроса.
     * @param TableNode $cases По одному независимому недопустимому условию на запрос.
     */
    public function assert_rejections(string $name, TableNode $cases): void {
        global $CFG, $DB;
        $snapshot = $DB->get_records('smoothlingua_player_pref', [], 'id ASC');
        $cmid = (string) $this->activity($name)->cmid;
        $endpoint = $CFG->wwwroot . '/lib/ajax/service.php';
        foreach ($cases->getRows() as [$failure]) {
            [$expectedshape, $expectedcode] = match ($failure) {
                'GET' => ['moodle_fatal', 'codingerror'],
                'missing sesskey' => ['service_exception', 'missingparam'],
                'bad sesskey' => ['service_exception', 'invalidsesskey'],
                'no cookie' => ['service_exception', 'servicerequireslogin'],
                'inaccessible course' => ['service_exception', 'requireloginerror'],
                'guest' => ['service_exception', 'guestsarenotallowed'],
                'unknown flag', 'noncanonical cmid', 'numeric value', 'boolean value', 'array value', 'object value',
                    'null value', 'missing value', 'foreign user', 'foreign lesson', 'unknown value' =>
                        ['service_exception', 'invalidparameter'],
                default => throw new InvalidArgumentException("Unknown preference rejection case: $failure."),
            };
            $result = $this->preference_rejection_result($endpoint, $cmid, $failure);
            $this->check($snapshot == $DB->get_records('smoothlingua_player_pref', [], 'id ASC'),
                "Preference transport case '$failure' changed stored flags.");
            $this->check($result['shape'] === $expectedshape && $result['code'] === $expectedcode, sprintf(
                'Preference transport case "%s": expected %s/%s, received %s/%s (HTTP %s).',
                $failure,
                $expectedshape,
                $expectedcode,
                $result['shape'],
                $result['code'] ?? 'none',
                $result['status'] ?? 'none',
            ));
        }
    }

    /**
     * Посылает один отрицательный запрос из текущего браузера и возвращает безопасную форму ответа без его текста.
     *
     * @param string $endpoint Штатный сессионный AJAX маршрут Moodle.
     * @param string $cmid Проверяемый элемент курса.
     * @param string $failure Одно отклонение от действительного запроса.
     * @return array{shape:string,code:?string,status:?int}
     */
    private function preference_rejection_result(string $endpoint, string $cmid, string $failure): array {
        $driver = $this->getSession()->getDriver()->getWebDriver();
        return $driver->executeAsyncScript(<<<'JS'
            const [endpoint, cmid, failure, done] = arguments;
            (async () => {
                const url = new URL(endpoint);
                if (failure !== 'missing sesskey') {
                    url.searchParams.set('sesskey', failure === 'bad sesskey' ? 'bad-key' : M.cfg.sesskey);
                }
                const args = {cmid, flag: 'autoexpand', value: '0'};
                switch (failure) {
                    case 'unknown flag': args.flag = 'navigationmode'; break;
                    case 'noncanonical cmid': args.cmid = '0' + cmid; break;
                    case 'numeric value': args.value = 0; break;
                    case 'boolean value': args.value = true; break;
                    case 'array value': args.value = ['0']; break;
                    case 'object value': args.value = {value: '0'}; break;
                    case 'null value': args.value = null; break;
                    case 'missing value': delete args.value; break;
                    case 'foreign user': args.userid = '1'; break;
                    case 'foreign lesson': args.lessonid = '1'; break;
                    case 'unknown value': args.value = 'false'; break;
                }
                const body = JSON.stringify([{index: 0, methodname: 'mod_smoothlingua_set_lesson_preference', args}]);
                const init = {
                    method: 'POST',
                    credentials: failure === 'no cookie' ? 'omit' : 'same-origin',
                    headers: {'Content-Type': 'application/json'},
                    body,
                };
                if (failure === 'GET') {
                    url.searchParams.set('args', body);
                    init.method = 'GET';
                    delete init.body;
                }
                const response = await fetch(url, init);
                const result = await response.json().catch(() => null);
                const status = response.status;
                if (result && !Array.isArray(result) && typeof result.error === 'string' && result.error.trim() &&
                        !Object.hasOwn(result, 'data')) {
                    return {status, shape: 'moodle_fatal', code: nativeCode(result.errorcode)};
                }
                if (Array.isArray(result) && result.length === 1 && result[0]?.error === true &&
                        !Object.hasOwn(result[0], 'data')) {
                    return {status, shape: 'service_exception', code: nativeCode(result[0].exception?.errorcode)};
                }
                return {status, shape: result === null ? 'invalid_json' : 'unexpected_envelope', code: null};
            })().then(done, () => done({status: null, shape: 'request_error', code: null}));

            function nativeCode(value) {
                return typeof value === 'string' && /^[a-z][a-z0-9_]{0,63}$/.test(value) ? value : null;
            }
            JS, [$endpoint, $cmid, $failure]);
    }
}
