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
use mod_smoothlingua\fixture_data;

require_once(__DIR__ . '/../fixture_data.php');

/**
 * Проверяет опубликованные карточки, меню Moodle Video.js и нативные дорожки браузера.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_materials extends behat_base {
    /**
     * Связывает канонический ID текущего документа с опубликованной нодой fixture.
     *
     * @return array{int,int} ID модуля и ID урока.
     */
    private function lesson_ids(): array {
        global $DB;

        $lesson = $this->getSession()->getPage()->find('css', '[data-sl-lesson][data-sl-cmid]');
        if ($lesson === null) {
            throw new RuntimeException('Expected the current SmoothLingua lesson document.');
        }
        $cmid = (int) $lesson->getAttribute('data-sl-cmid');
        $cm = get_coursemodule_from_id('smoothlingua', $cmid, 0, false, MUST_EXIST);
        $lessonid = (int) $DB->get_field('smoothlingua', 'lessonid', ['id' => $cm->instance], MUST_EXIST);
        return [$cmid, $lessonid];
    }

    /** Возвращает точный DOM ID ноды по её исходному ключу в этом уроке. */
    private function node_selector(int $cmid, int $lessonid, string $node): string {
        global $DB;

        $id = (int) $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $lessonid,
            'sourcekey' => hash('sha256', $node),
        ], MUST_EXIST);
        return "#smoothlingua-node-$cmid-$id";
    }

    /** Возвращает селектор оболочки ноды или точно адресованного отдельного документа. */
    private function selector(string $node): string {
        $url = new moodle_url($this->getSession()->getCurrentUrl());
        if (str_ends_with($url->get_path(), '/mod/smoothlingua/card.php')) {
            if ($url->get_param('node') !== hash('sha256', $node)) {
                throw new RuntimeException("The standalone document does not belong to '$node'.");
            }
            return '[data-sl-material-standalone]';
        }
        [$cmid, $lessonid] = $this->lesson_ids();
        if ($node === 'branch-media') {
            $north = $this->node_selector($cmid, $lessonid, 'north-audio');
            $south = $this->node_selector($cmid, $lessonid, 'south-video');
            return "[data-sl-variant-panel]:not([hidden]) :is($north, $south)";
        }
        return $this->node_selector($cmid, $lessonid, $node);
    }

    /** Читает DOM своей карточки в текущем документе. */
    private function inspect(string $node, string $script, array $args = []): mixed {
        $selector = json_encode($this->selector($node), JSON_THROW_ON_ERROR);
        $values = json_encode($args, JSON_THROW_ON_ERROR);
        return $this->evaluate_script(<<<JS
            (() => {
                const cards = document.querySelectorAll($selector);
                if (cards.length !== 1) {
                    return false;
                }
                const root = cards[0];
                const title = root.querySelector('[data-sl-card-title-text]');
                const media = root.querySelector('audio,video');
                const stock = root.querySelector('.video-js');
                const args = $values;
                $script
            })()
            JS);
    }

    /** Ожидает изменения наблюдаемого состояния браузера. */
    private function await_card(string $node, string $script, array $args = []): void {
        $this->spin(
            fn(): bool => (bool) $this->inspect($node, $script, $args),
            exception: new RuntimeException("Unexpected browser state for SmoothLingua node '$node'."),
        );
    }

    /** Возвращает единственный видимый контроль собственной карточки. */
    private function control(string $node, string $css): NodeElement {
        $control = $this->getSession()->getPage()->find('css', $this->selector($node) . ' ' . $css);
        if (!$control || !$control->isVisible()) {
            throw new RuntimeException("Missing visible '$css' on SmoothLingua node '$node'.");
        }
        return $control;
    }

    /** Возвращает исходную ноду fixture по ID во вложенном дереве. */
    private function fixture_node(array $nodes, string $id): ?array {
        foreach ($nodes as $node) {
            if ($node['id'] === $id) {
                return $node;
            }
            $found = $this->fixture_node($node['nodes'], $id);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    /**
     * @Then /^the visible literal material title of "([a-z0-9-]+)" is "([^"]*)"$/
     */
    public function visible_title(string $node, string $text): void {
        $this->await_card(
            $node, 'return title?.checkVisibility() && title.textContent.trim() === args[0] && !title.children.length;', [$text],
        );
    }

    /**
     * @Then /^the published "([a-z0-9-]+)" AV has its own localized name and separate literal author text in "(en|ru)"$/
     */
    public function av_name(string $node, string $language): void {
        $entry = $this->fixture_node(fixture_data::json('behat/materials.json')['pages'][0]['nodes'], $node);
        $author = '';
        foreach ($entry['data'] as $datum) {
            if ($datum['role'] === 'title' && $datum['type'] === 'text') {
                $author = $datum['value'];
            }
        }
        $label = $language === 'ru' ? 'Медиа' : 'Media';
        $this->await_card($node, <<<'JS'
            if (!document.documentElement.lang.startsWith(args[0]) || title?.textContent.trim() !== args[1] || !media) {
                return false;
            }
            const disclosure = title.closest('button');
            if (media.getAttribute('aria-label') !== args[1] || media.getAttribute('title') !== args[1] ||
                    (disclosure && disclosure.textContent.trim() !== args[1])) {
                return false;
            }
            const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
            const matches = [];
            while (walker.nextNode()) {
                if (walker.currentNode.textContent.trim() === args[2]) {
                    matches.push(walker.currentNode.parentElement);
                }
            }
            return args[2] === ''
                ? !root.innerText.includes(args[3])
                : matches.length === 1 && matches[0].checkVisibility({visibilityProperty: true}) &&
                    !matches[0].closest('h3,h4,h5,h6,button,[aria-hidden=true]') &&
                    !matches[0].children.length;
            JS, [$language, $label, $author, 'Technical video.mp4']);
    }

    /**
     * @Then /^the "(stock|native)" player on "([a-z0-9-]+)" is ready and starts paused without autoplay$/
     */
    public function ready_paused(string $engine, string $node): void {
        $this->await_card($node, <<<'JS'
            return media?.readyState >= HTMLMediaElement.HAVE_METADATA && !!media.currentSrc &&
                media.paused && media.currentTime === 0 && !media.autoplay && !media.hasAttribute('autoplay') &&
                (args[0] === 'stock' ? !!stock?.player && !stock.player.autoplay() : !stock && media.controls);
            JS, [$engine]);
    }

    /** Из fixture и опубликованных связей получает упорядоченные допустимые файлы дорожек. */
    private function published_tracks(string $node): array {
        global $DB;

        if ($node === 'branch-media') {
            $node = $this->current_branch_node();
        }
        [, $lessonid] = $this->lesson_ids();
        $fixture = $this->fixture_node(fixture_data::json('behat/materials.json')['pages'][0]['nodes'], $node);
        $records = $DB->get_records_sql(
            "SELECT a.id, a.sourcefilename
               FROM {smoothlingua_asset} a
               JOIN {smoothlingua_data} d ON d.id = a.dataid
               JOIN {smoothlingua_nodecontent} nc ON nc.id = d.nodecontentid
               JOIN {smoothlingua_node} n ON n.id = nc.nodeid
               JOIN {smoothlingua_lesson} l ON l.id = n.lessonid AND l.currentcontentid = nc.contentid
              WHERE n.sourcekey = :node AND d.datarole = :role AND l.id = :lesson",
            ['node' => hash('sha256', $node), 'role' => 'subtitles', 'lesson' => $lessonid],
        );
        $tracks = [];
        foreach ($fixture['data'] as $datum) {
            if ($datum['role'] === 'subtitles' && $datum['value']['mimeType'] === 'text/vtt') {
                $name = $datum['value']['fileName'];
                $matches = array_filter($records, static fn(stdClass $asset): bool => $asset->sourcefilename === $name);
                if (count($matches) !== 1) {
                    throw new RuntimeException("Expected one published asset for '$node' / '$name'.");
                }
                $tracks[] = ['/lessonasset/' . array_key_first($matches) . '/', $name];
            }
        }
        return $tracks;
    }

    /**
     * @Then /^the "(stock|native)" tracks on "([a-z0-9-]+)" in "(en|ru)" follow publication order with "(none|first)" default$/
     */
    public function track_order(string $engine, string $node, string $language, string $default): void {
        $tracks = $this->published_tracks($node);
        $labels = $this->labels(count($tracks), $language);
        $this->await_card($node, <<<'JS'
            if (!media || (args[0] === 'stock' && !stock?.player)) return false;
            const tracks = args[0] === 'stock'
                ? Array.from(stock.player.remoteTextTrackEls())
                : Array.from(media.querySelectorAll('track'));
            if (tracks.length !== args[1].length) return false;
            const seen = new Set();
            return tracks.every((element, index) => {
                const track = element.track;
                const url = new URL(element.src, location.href);
                const path = url.searchParams.get('file') ?? url.pathname;
                const own = !seen.has(url.href) && url.origin === location.origin && path.includes(args[1][index][0]);
                seen.add(url.href);
                return own && track.kind === 'subtitles' && track.language === 'und' &&
                    track.label === args[2][index] && !track.label.includes(args[1][index][1]) &&
                    Boolean(element.default) === (index === 0 && args[3]);
            });
            JS, [$engine, $tracks, $labels, $default === 'first']);
    }

    /** Возвращает контрольные подписи, выведенные в контракте для обоих языков. */
    private function labels(int $count, string $language): array {
        if ($count === 0) {
            return [];
        }
        if ($count === 1) {
            return [$language === 'ru' ? 'Субтитры' : 'Subtitles'];
        }
        $prefix = $language === 'ru' ? 'Вариант ' : 'Version ';
        return array_map(static fn(int $position): string => $prefix . $position, range(1, $count));
    }

    /**
     * @When /^I manually start the "(stock|native)" player on "([a-z0-9-]+)"$/
     */
    public function play(string $engine, string $node): void {
        if ($engine === 'native') {
            $this->execute('behat_mod_smoothlingua::focus_menu', [$node === 'branch-media' ? $this->current_branch_node() : $node]);
            $this->execute('behat_general::i_press_named_key', ['', 'enter']);
            $action = $this->control($node, '.dropdown-menu.show a');
            foreach ($this->getSession()->getPage()->findAll('css', $this->selector($node) . ' .dropdown-menu.show a') as $link) {
                if ($link->getText() === 'Start from beginning') {
                    $action = $link;
                    break;
                }
            }
            if ($action->getText() !== 'Start from beginning') {
                throw new RuntimeException("Missing playback action for '$node'.");
            }
            $action->click();
        } else {
            $big = '.vjs-big-play-button';
            $button = $this->inspect($node, 'return stock?.querySelector(args[0])?.checkVisibility() ? args[0] : args[1];',
                [$big, '.vjs-play-control']);
            $this->control($node, $button)->click();
        }
        $this->await_card($node, 'return !media.paused && media.currentTime > 0.12;');
    }

    /** Возвращает ID материала, реально выданного текущему составу. */
    private function current_branch_node(): string {
        [$cmid, $lessonid] = $this->lesson_ids();
        $north = $this->node_selector($cmid, $lessonid, 'north-audio');
        $south = $this->node_selector($cmid, $lessonid, 'south-video');
        $match = $this->inspect('branch-media', 'return args.findIndex(selector => root.matches(selector));', [$north, $south]);
        return match ($match) {
            0 => 'north-audio',
            1 => 'south-video',
            default => throw new RuntimeException('No media in the current assigned caption branch.'),
        };
    }

    /**
     * @When /^I open the material in the current assigned caption branch$/
     */
    public function open_assigned_material(): void {
        $this->await_card('branch-media', 'return !!media;');
        $this->execute('behat_mod_smoothlingua::open_material', [$this->current_branch_node()]);
    }

    /**
     * @When /^I toggle the disclosure of published material "([a-z0-9-]+)"$/
     */
    public function toggle_material(string $node): void {
        $this->control($node, '[data-sl-disclosure]')->click();
    }

    /**
     * @Then /^the published media disclosure on "([a-z0-9-]+)" is "(collapsed|expanded)"$/
     */
    public function disclosure_state(string $node, string $state): void {
        $actual = $this->inspect($node, <<<'JS'
            const button = title?.closest('button[data-sl-disclosure][data-sl-preference-disclosure="media"]');
            const panel = button && document.getElementById(button.getAttribute('aria-controls'));
            if (!panel || !root.contains(panel) || !button.checkVisibility()) {
                return null;
            }
            return {
                expanded: button.getAttribute('aria-expanded'),
                hidden: panel.hidden,
                visible: panel.checkVisibility(),
            };
            JS);
        $expanded = $state === 'expanded';
        if (($actual['expanded'] ?? null) !== ($expanded ? 'true' : 'false')
                || ($actual['hidden'] ?? null) !== !$expanded
                || ($actual['visible'] ?? null) !== $expanded) {
            throw new RuntimeException("Expected '$node' $state, found " . json_encode($actual, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @When /^I press Enter on the published media disclosure on "([a-z0-9-]+)"$/
     */
    public function disclosure_enter(string $node): void {
        $this->control($node, 'button[data-sl-disclosure][data-sl-preference-disclosure="media"]')->focus();
        $this->await_card($node, <<<'JS'
            return !!title?.closest('button[data-sl-disclosure]') &&
                document.activeElement === title.closest('button[data-sl-disclosure]');
            JS);
        $this->execute('behat_general::i_press_named_key', ['', 'enter']);
    }

    /**
     * @Then /^the only visible material error in "([a-z0-9-]+)" is "([^"]+)"$/
     */
    public function visible_error(string $node, string $message): void {
        $this->await_card($node, <<<'JS'
            const errors = [...root.querySelectorAll('p.text-danger')]
                .filter(paragraph => paragraph.checkVisibility({visibilityProperty: true}));
            return errors.length === 1 && errors[0].textContent.trim() === args[0];
            JS, [$message]);
    }

    /**
     * @Then /^the only new-tab material action in exercise "([a-z0-9-]+)" belongs to node "([a-z0-9-]+)"$/
     */
    public function exercise_child_link(string $exercise, string $node): void {
        $this->await_card($exercise, <<<'JS'
            if (!root.matches('[data-sl-entry=exercise]')) {
                return false;
            }
            const destinations = [...root.querySelectorAll('a[target=_blank][href]')].filter(link =>
                new URL(link.href).pathname.endsWith('/mod/smoothlingua/card.php'));
            if (destinations.length !== 1) {
                return false;
            }
            const link = destinations[0];
            const url = new URL(link.href);
            return url.origin === location.origin && link.relList.contains('noopener') &&
                url.searchParams.get('node') === args[0] && url.searchParams.get('id') === args[1];
            JS, [hash('sha256', $node), (string) $this->lesson_ids()[0]]);
    }

    /**
     * @Then /^I should receive one material menu announcement "([^"]+)"$/
     */
    public function literal_menu_announcement(string $expected): void {
        $this->getSession()->wait(3000, 'window.slBehatAV?.notes.length > 0');
        usleep(250000);
        $notes = $this->evaluate_script('window.slBehatAV?.notes');
        if ($notes !== [$expected]) {
            throw new RuntimeException('Unexpected material menu announcements: ' . json_encode($notes, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @Then /^the original published filename of "([a-z0-9-]+)" is "([^"]+)"$/
     */
    public function original_filename(string $node, string $filename): void {
        global $DB;

        [, $lessonid] = $this->lesson_ids();
        $original = $DB->get_field_sql(
            "SELECT a.sourcefilename
               FROM {smoothlingua_asset} a
               JOIN {smoothlingua_data} d ON d.id = a.dataid
               JOIN {smoothlingua_nodecontent} nc ON nc.id = d.nodecontentid
               JOIN {smoothlingua_node} n ON n.id = nc.nodeid
               JOIN {smoothlingua_lesson} l ON l.id = n.lessonid AND l.currentcontentid = nc.contentid
              WHERE l.id = :lesson AND n.sourcekey = :sourcekey AND d.datarole = :role",
            ['lesson' => $lessonid, 'sourcekey' => hash('sha256', $node), 'role' => 'body'],
            MUST_EXIST,
        );
        if ($original !== $filename) {
            throw new RuntimeException("Expected literal filename '$filename', found '$original'.");
        }
    }

    /**
     * @Then /^the open original download of "([a-z0-9-]+)" serves literal filename "([^"]+)" and bytes from "([a-z0-9-]+)"$/
     */
    public function original_download(string $node, string $filename, string $fixture): void {
        $href = $this->inspect($node, <<<'JS'
            const menus = root.querySelectorAll('.dropdown-menu.show');
            const actions = menus.length === 1 ? menus[0].querySelectorAll('a[href]') : [];
            if (actions.length !== 1 || actions[0].textContent.trim() !== 'Download media' || !actions[0].checkVisibility()) {
                return null;
            }
            const url = new URL(actions[0].href);
            return url.origin === location.origin && /\/pluginfile\.php(?:\/|$)/.test(url.pathname) &&
                url.searchParams.get('forcedownload') === '1' ? url.href : null;
            JS);
        if (!is_string($href)) {
            throw new RuntimeException("Expected one visible original download on '$node'.");
        }
        $bytes = fixture_data::bytes('assets/behat/' . $fixture);
        $response = $this->read_original_download($href, strlen($bytes));
        if (($response['status'] ?? null) !== 200 || ($response['size'] ?? null) !== strlen($bytes)
                || ($response['base64'] ?? null) !== base64_encode($bytes)
                || $this->attachment_name($response['disposition'] ?? '') !== $filename) {
            unset($response['base64']);
            throw new RuntimeException("Download of '$node' differs from the original: " . json_encode($response, JSON_THROW_ON_ERROR));
        }
    }

    /** Читает фактический ответ File API в текущем сеансе учащегося. */
    private function read_original_download(string $href, int $expectedsize): array {
        $driver = $this->getSession()->getDriver()->getWebDriver();
        return $driver->executeAsyncScript(<<<'JS'
            const [href, expectedSize, done] = arguments;
            fetch(href, {credentials: 'same-origin', cache: 'no-store'}).then(async response => {
                const bytes = new Uint8Array(await response.arrayBuffer());
                done({
                    status: response.status,
                    disposition: response.headers.get('Content-Disposition'),
                    size: bytes.length,
                    base64: bytes.length === expectedSize ? btoa(String.fromCharCode(...bytes)) : null,
                });
            }).catch(error => done({error: error.name}));
            JS, [$href, $expectedsize]);
    }

    /** Извлекает выданное имя, сохраняя точку с запятой внутри кавычек. */
    private function attachment_name(string $header): ?string {
        $separator = explode(';', $header, 2);
        if (strcasecmp(trim($separator[0]), 'attachment') !== 0) {
            return null;
        }
        if (preg_match("/;\s*filename\*=UTF-8''([^;]+)/i", $header, $name)) {
            return rawurldecode(trim($name[1]));
        }
        if (preg_match('/;\s*filename="([^"]*)"(?:\s*;|\s*$)/i', $header, $name)) {
            return $name[1];
        }
        return null;
    }

    /** Открывает штатное меню Video.js реальным нажатием клавиши. */
    private function open_caption_menu(string $node): void {
        $this->control($node, '.vjs-subs-caps-button button')->focus();
        $this->execute('behat_general::i_press_named_key', ['', 'enter']);
        $this->await_card($node, <<<'JS'
            return [...stock.querySelectorAll('.vjs-subs-caps-button [role=menuitemradio]')].some(
                item => item.checkVisibility({visibilityProperty: true}));
            JS);
    }

    /**
     * @Then /^the stock caption menu and cues on "([a-z0-9-]+)" follow the "(en|ru)" publication$/
     */
    public function keyboard_caption_menu(string $node, string $language): void {
        $tracks = $this->published_tracks($node);
        if ($tracks === []) {
            $this->await_card($node, <<<'JS'
                const button = stock.querySelector('.vjs-subs-caps-button button');
                return (!button || !button.checkVisibility({visibilityProperty: true})) &&
                    Array.from(stock.player.textTracks()).every(track => track.kind !== 'subtitles') && !media.error;
                JS);
            return;
        }
        $this->play('stock', $node);
        $this->execute('behat_mod_smoothlingua::stock_action', ['pause', $node]);
        $this->inspect($node, 'media.currentTime = 3;');
        $labels = [$language === 'ru' ? 'Субтитры выкл.' : 'captions off', ...$this->labels(count($tracks), $language)];
        $this->open_caption_menu($node);
        $this->require_visible_menu($node, $labels);
        $this->execute('behat_general::i_press_named_key', ['', 'escape']);
        $entry = $this->fixture_node(fixture_data::json('behat/materials.json')['pages'][0]['nodes'], $node);
        $number = 0;
        foreach ($entry['data'] as $datum) {
            if ($datum['role'] !== 'subtitles' || $datum['value']['mimeType'] !== 'text/vtt') {
                continue;
            }
            $number++;
            $vtt = fixture_data::bytes('assets/behat/' . $datum['value']['source']);
            $cue = trim(explode('-->', $vtt, 2)[1]);
            $cue = trim(explode("\n", $cue, 2)[1]);
            $this->select_stock_track((string) $number, $node);
            $this->await_cue($node, $cue);
        }
        $this->select_stock_track('0', $node);
        $this->await_card($node, 'return media.paused && Math.abs(media.currentTime - 3) < 0.1 &&
            !stock.querySelector(".vjs-text-track-display")?.innerText.trim();');
    }

    /** Сопоставляет видимые пункты, включая штатное выключение, с ожидаемыми подписями. */
    private function require_visible_menu(string $node, array $labels): void {
        $visible = $this->inspect($node, <<<'JS'
            const items = [...stock.querySelectorAll('.vjs-subs-caps-button [role=menuitemradio]')]
                .filter(item => item.checkVisibility({visibilityProperty: true}));
            return items.map(item => item.querySelector('.vjs-menu-item-text')?.textContent.trim());
            JS);
        if ($visible !== $labels) {
            $observed = json_encode($visible, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $expected = json_encode($labels, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            throw new RuntimeException("Unexpected visible Video.js menu on '$node': expected $expected, found $observed.");
        }
    }

    /** Проверяет одновременно активный cue дорожки и видимую штатную область субтитров. */
    private function await_cue(string $node, string $cue): void {
        $this->await_card($node, <<<'JS'
            const showing = Array.from(stock.player.textTracks()).filter(
                track => track.kind === 'subtitles' && track.mode === 'showing');
            const display = stock.querySelector('.vjs-text-track-display');
            return showing.length === 1 && media.paused && Math.abs(media.currentTime - 3) < 0.1 &&
                Array.from(showing[0].activeCues ?? []).some(cue => cue.text === args[0]) &&
                display?.checkVisibility() && display.innerText.trim() === args[0];
            JS, [$cue]);
    }

    /** Выбирает указанный пункт штатного меню клавиатурой. */
    private function select_stock_track(string $position, string $node): void {
        $this->open_caption_menu($node);
        $selector = $this->selector($node) . ' .vjs-subs-caps-button [role=menuitemradio]';
        $items = $this->getSession()->getPage()->findAll('css', $selector);
        $item = $items[(int) $position] ?? null;
        if ($item === null || !$item->isVisible()) {
            throw new RuntimeException("Missing visible stock caption '$position' on '$node'.");
        }
        $item->focus();
        $this->execute('behat_general::i_press_named_key', ['', 'enter']);
        $this->active_tracks($position, $node);
    }

    /**
     * @Then /^only caption "([0-9]+)" is showing on "([a-z0-9-]+)"$/
     */
    public function active_tracks(string $position, string $node): void {
        $this->await_card($node, <<<'JS'
            if (!media || (stock && !stock.player)) {
                return false;
            }
            const tracks = Array.from(stock ? stock.player.textTracks() : media.textTracks)
                .filter(track => track.kind === 'subtitles');
            return args[0] === 0 ? tracks.every(track => track.mode === 'disabled')
                : tracks.length >= args[0] && tracks.every((track, index) =>
                    track.mode === (index + 1 === args[0] ? 'showing' : 'disabled'));
            JS, [(int) $position]);
    }

    /**
     * @When /^I select "(stock|native)" caption "([0-9]+)" on "([a-z0-9-]+)"$/
     */
    public function select_caption(string $engine, string $position, string $node): void {
        if ($engine === 'stock') {
            $this->select_stock_track($position, $node);
            return;
        }
        $this->inspect($node, <<<'JS'
            if (stock || !media.controls || args[0] > media.textTracks.length) throw Error('Native track control unavailable.');
            [...media.textTracks].forEach((track, index) => track.mode = index + 1 === args[0] ? 'showing' : 'disabled');
            JS, [(int) $position]);
        $this->active_tracks($position, $node);
    }

    /**
     * @When /^I remember the browser player on "([a-z0-9-]+)"$/
     */
    public function remember_player(string $node): void {
        $this->inspect($node, <<<'JS'
            if (!media) throw Error('Missing player to remember.');
            const sample = {
                root, media, stock, time: media.currentTime, volume: media.volume, muted: media.muted, starts: 0,
                assignment: root.closest('[data-sl-selected-assignment]')?.dataset.slSelectedAssignment,
            };
            window.slMaterialPlayer = sample;
            media.addEventListener('play', () => sample.starts++);
            JS);
    }

    /**
     * @Then /^the remembered player on "([a-z0-9-]+)" stays paused in place without playback$/
     */
    public function remembered_paused(string $node): void {
        $this->await_card($node, <<<'JS'
            const saved = window.slMaterialPlayer;
            if (!saved || saved.root !== root || saved.media !== media || !media.paused || saved.starts !== 0) return false;
            return Math.abs(media.currentTime - saved.time) < 0.05 &&
                media.volume === saved.volume && media.muted === saved.muted;
            JS);
    }

    /**
     * @Then /^the remembered player on "([a-z0-9-]+)" is paused at its playing position$/
     */
    public function remember_stopped_time(string $node): void {
        $this->await_card($node, <<<'JS'
            const saved = window.slMaterialPlayer;
            return saved && saved.media === media && media.paused && saved.starts === 0 &&
                media.currentTime >= saved.time - 0.05 && media.currentTime > 0.12;
            JS);
        $this->inspect($node, 'window.slMaterialPlayer.time = media.currentTime;');
        $this->remembered_paused($node);
    }

    /**
     * @Then /^"([a-z0-9-]+)" in the accepted material fragment has a new player$/
     */
    public function replaced_player(string $node): void {
        $this->await_card($node, <<<'JS'
            const saved = window.slMaterialPlayer;
            return !!saved && !saved.root.isConnected && !saved.media.isConnected && saved.media.paused &&
                (!saved.stock || !saved.stock.player || saved.stock.player.isDisposed()) &&
                media && media !== saved.media && media.currentSrc && saved.assignment &&
                root.closest('[data-sl-selected-assignment]')?.dataset.slSelectedAssignment !== saved.assignment;
            JS);
    }

    /**
     * @Then /^the material icon register in "(en|ru)" is visible in its card and title order:$/
     */
    public function icon_register(string $language, TableNode $table): void {
        foreach ($table->getHash() as $row) {
            $this->await_card($row['node'], <<<'JS'
                const [language, text, type, icon] = args;
                const label = [...root.querySelectorAll('[data-sl-card-title-text]')].find(candidate =>
                    candidate.textContent.trim() === text && candidate.checkVisibility({visibilityProperty: true}));
                const graph = label?.previousElementSibling?.matches('[data-sl-card-icon]')
                    ? label.previousElementSibling
                    : label?.previousElementSibling?.previousElementSibling;
                if (!document.documentElement.lang.startsWith(language) || !label || !graph?.matches('[data-sl-card-icon]')) return false;
                const target = label.parentElement;
                const glyph = graph.querySelector('.icon');
                const visual = graph.getBoundingClientRect();
                const textBox = label.getBoundingClientRect();
                const hiddenTypes = [...target.querySelectorAll('.visually-hidden')].map(el => el.textContent.trim());
                return visual.width > 0 && visual.height > 0 && visual.right <= textBox.left + 1 &&
                    graph.getAttribute('aria-hidden') === 'true' && !graph.matches('[tabindex]') &&
                    glyph?.classList.contains(icon) &&
                    getComputedStyle(glyph, '::before').color === getComputedStyle(glyph).color &&
                    !glyph.matches('[title],[aria-label],[tabindex]') &&
                    (!glyph.hasAttribute('alt') || glyph.getAttribute('alt') === '') &&
                    target.textContent.replace(/\s+/g, ' ').trim() === (text === type ? text : type + ' ' + text) &&
                    (text === type ? !hiddenTypes.includes(type) : hiddenTypes.filter(name => name === type).length === 1);
                JS, [$language, $row['title'], $row[$language], $row['icon']]);
        }
    }

    /**
     * @Then /^the published image "([a-z0-9-]+)" retains its alternative text and description link$/
     */
    public function image_description(string $node): void {
        $this->await_card($node, <<<'JS'
            const image = root.querySelector('img[alt="A square pixel."]');
            return image?.complete && image.naturalWidth > 0 &&
                document.getElementById(image.getAttribute('aria-describedby'))?.textContent.trim() ===
                    'A sample image for the weather map.';
            JS);
    }

    /**
     * @Then /^the original VTT for "([a-z0-9-]+)" in course "([^"]+)" is denied by Moodle File API$/
     */
    public function denied_original(string $node, string $course): void {
        global $DB;

        $asset = $DB->get_record_sql(
            "SELECT a.id, a.filename, cm.id AS cmid
               FROM {smoothlingua_asset} a
               JOIN {smoothlingua_data} d ON d.id = a.dataid
               JOIN {smoothlingua_nodecontent} nc ON nc.id = d.nodecontentid
               JOIN {smoothlingua_node} n ON n.id = nc.nodeid
               JOIN {smoothlingua_lesson} l ON l.id = n.lessonid AND l.currentcontentid = nc.contentid
               JOIN {course} c ON c.id = l.courseid
               JOIN {smoothlingua} sl ON sl.lessonid = l.id
               JOIN {modules} m ON m.name = :module
               JOIN {course_modules} cm ON cm.module = m.id AND cm.instance = sl.id AND cm.course = c.id
              WHERE n.sourcekey = :node AND d.datarole = :role AND c.shortname = :course",
            ['module' => 'smoothlingua', 'node' => hash('sha256', $node), 'role' => 'subtitles', 'course' => $course],
            MUST_EXIST,
        );
        $context = \core\context\module::instance($asset->cmid);
        $url = moodle_url::make_pluginfile_url(
            $context->id, 'mod_smoothlingua', 'lessonasset', $asset->id, '/', $asset->filename, true,
        );
        $encoded = json_encode($url->out(false), JSON_THROW_ON_ERROR);
        $this->execute_script(<<<JS
            window.slMaterialDenied = null;
            fetch($encoded, {credentials: 'same-origin'}).then(async response => {
                window.slMaterialDenied = [response.status, (await response.text()).startsWith('WEBVTT')];
            });
            JS);
        $this->spin(
            fn(): bool => (bool) $this->evaluate_script('Array.isArray(window.slMaterialDenied)'),
            exception: new RuntimeException('Moodle did not return a response for the original VTT URL.'),
        );
        [$status, $vtt] = $this->evaluate_script('window.slMaterialDenied');
        if (!in_array($status, [403, 404], true) || $vtt) {
            throw new RuntimeException("Expected Moodle to deny VTT '$node' in '$course', got HTTP $status.");
        }
    }
}
