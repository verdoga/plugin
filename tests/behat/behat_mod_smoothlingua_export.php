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
use Behat\Gherkin\Node\TableNode;
use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use mod_smoothlingua\local\import\submissions;

/**
 * Проверяет выдачу файла из реальной сессии учащегося.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_export extends behat_base {
    /** @var array<string,string> Адреса из меню текущего сценария. */
    private array $links = [];

    /** @var array{id?:int,sourcekey?:string} Исходная связь страницы для восстановления публикации. */
    private array $damaged = [];

    /** @var array<string,mixed> Наблюдение одной активации. */
    private array $request = [];

    /** @var list<array{method:string,params:array}> Записи протокола текущей активации. */
    private array $network = [];

    /** @var int Пользователь текущего браузерного сеанса по данным сценария. */
    private int $actor = 0;

    /** Требует выполненного наблюдаемого условия. */
    private function demand(bool $condition, string $message): void {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    /** Ограничивает изменение данных выделенной базой Behat. */
    private function fixture_site(): void {
        global $CFG;
        $this->demand(
            defined('BEHAT_TEST') && !empty($CFG->behat_prefix)
                && $CFG->prefix === $CFG->behat_prefix && $CFG->wwwroot === $CFG->behat_wwwroot,
            'An initialised Moodle Behat site is required.',
        );
    }

    /** Возвращает активный WebDriver, который уже управляет сессией Moodle. */
    private function browser(): RemoteWebDriver {
        return $this->getSession()->getDriver()->getWebDriver();
    }

    /** Отправляет команду наблюдения Chrome к тому же браузеру. */
    private function devtools(): ChromeDevToolsDriver {
        return new ChromeDevToolsDriver($this->browser());
    }

    /** Экранирует исходный ID ноды для CSS. */
    private function node_selector(string $source): string {
        return '[data-sl-node-source=' . json_encode($source, JSON_THROW_ON_ERROR) . ']';
    }

    /** Читает собственные элементы заголовка, не захватывая меню потомков. */
    private function menu(string $source, string $script, array $args = []): mixed {
        $selector = json_encode($this->node_selector($source), JSON_THROW_ON_ERROR);
        $arguments = json_encode($args, JSON_THROW_ON_ERROR);
        return $this->evaluate_script("(function(args) {
            const root = document.querySelector($selector);
            const own = selector => [...(root?.querySelectorAll(selector) ?? [])].find(
                node => node.closest('[data-sl-node-source]') === root);
            const heading = own('h4,h5,h6');
            const trigger = own('[data-bs-toggle=dropdown][aria-controls]');
            const dropdown = trigger && document.getElementById(trigger.getAttribute('aria-controls'));
            const links = [...(dropdown?.querySelectorAll('a[href]') ?? [])];
            const visible = node => !!node?.getClientRects().length;
            $script
        })($arguments)");
    }

    /**
     * @Given /^I observe SmoothLingua answer exports as "([^"]+)"$/
     */
    public function observe_exports(string $username): void {
        global $DB;
        $this->fixture_site();
        $this->actor = (int) $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $types = $this->browser()->executeCustomCommand('/session/:sessionId/se/log/types');
        $this->demand(
            is_array($types) && in_array('performance', $types, true),
            'The Chrome Behat profile must enable goog:loggingPrefs performance logging.',
        );
    }

    /**
     * @Then /^SmoothLingua card "([a-z0-9-]+)" should offer export commands "(both|lesson only|none)"$/
     */
    public function commands(string $source, string $expected): void {
        $commands = match ($expected) {
            'both' => ['Export task answers', 'Export lesson answers'],
            'lesson only' => ['Export lesson answers'],
            'none' => [],
        };
        $this->spin(fn(): bool => $this->menu($source, <<<'JS'
            const labels = links.filter(a => new URL(a.href).pathname.endsWith('/mod/smoothlingua/export.php'))
                .map(a => a.textContent.trim());
            return !!root && JSON.stringify(labels) === JSON.stringify(args[0]);
        JS, [$commands]), exception: new RuntimeException("Unexpected export commands for $source."));
        if ($commands !== []) {
            $this->verify_menu_structure($source);
        }
    }

    /**
     * @Then /^SmoothLingua material "([a-z0-9-]+)" titled "([^"]+)" should offer no export commands$/
     */
    public function material_commands(string $source, string $title): void {
        $key = hash('sha256', $source);
        $valid = $this->browser()->executeScript(<<<'JS'
            const [key, title] = arguments;
            const links = [...document.querySelectorAll('a[href]')].filter(link => {
                const url = new URL(link.href);
                return url.pathname.endsWith('/mod/smoothlingua/card.php') && url.searchParams.get('node') === key;
            });
            if (links.length !== 1) return false;
            const menu = links[0].closest('[data-sl-material-menu]');
            const header = menu?.closest('.card-header');
            const card = header?.closest('.card');
            const heading = header?.querySelector('h4,h5,h6');
            const caption = heading?.nextElementSibling;
            const hasTitle = heading?.querySelector('[data-sl-card-title-text]')?.textContent.trim() === title
                || (caption?.matches('p') && caption.textContent.trim() === title);
            return !!card && hasTitle &&
                ![...card.querySelectorAll('a[href]')].some(link => new URL(link.href).pathname.endsWith('/mod/smoothlingua/export.php'));
        JS, [$key, $title]);
        $this->demand($valid === true, 'The named passive card is missing or has an export command.');
    }

    /** Проверяет положение меню, ссылки ARIA и уникальность ID в документе. */
    private function verify_menu_structure(string $source): void {
        $valid = $this->menu($source, <<<'JS'
            if (!trigger || !dropdown || !heading || !visible(trigger)) return false;
            const header = heading.closest('.card-header');
            const container = trigger.closest('.action-menu');
            const menubar = trigger.closest('.menubar');
            if (!header || !header.contains(trigger) || heading.contains(trigger) ||
                    trigger.closest('button[data-sl-disclosure], .card-body')) return false;
            if (!container || !container.contains(dropdown) || trigger.getAttribute('aria-describedby') !== heading.id ||
                    dropdown.getAttribute('aria-labelledby') !== trigger.id) return false;
            const unique = node => !!node?.id && document.querySelectorAll('#' + CSS.escape(node.id)).length === 1;
            return [trigger, dropdown, heading, container, menubar, root].every(unique) &&
                links.every(a => !a.hasAttribute('download') && !a.hasAttribute('target') && !a.closest('form'));
        JS);
        $this->demand($valid, "Invalid menu placement, association or IDs on $source.");
    }

    /** Получает реальный AX-узел через DOM-селектор. */
    private function accessible_node(string $selector): ?array {
        $cdp = $this->devtools();
        $document = $cdp->execute('DOM.getDocument', ['depth' => 0]);
        $node = $cdp->execute('DOM.querySelector', ['nodeId' => $document['root']['nodeId'], 'selector' => $selector]);
        $this->demand($node['nodeId'] > 0, 'A required DOM control is absent from the accessibility check.');
        $dom = $cdp->execute('DOM.describeNode', ['nodeId' => $node['nodeId']]);
        $backend = $dom['node']['backendNodeId'];
        $tree = $cdp->execute('Accessibility.getPartialAXTree', ['backendNodeId' => $backend, 'fetchRelatives' => false]);
        foreach ($tree['nodes'] as $ax) {
            if (empty($ax['ignored']) && ($ax['backendDOMNodeId'] ?? null) === $backend) {
                return $ax;
            }
        }
        return null;
    }

    /** Отправляет штатную клавишу Moodle в браузер. */
    private function key(string $key): void {
        $this->execute('behat_general::i_press_named_key', ['', $key]);
    }

    /**
     * @When /^I check the export menu keyboard and accessible names on SmoothLingua card "([a-z0-9-]+)"$/
     */
    public function keyboard_menu(string $source): void {
        $this->verify_menu_structure($source);
        $nodes = $this->menu($source, <<<'JS'
            const description = heading.textContent.replace(/[\t\n\f\r ]+/g, ' ').trim();
            return [description, trigger.id];
        JS);
        $ax = $this->accessible_node('[id=' . json_encode($nodes[1], JSON_THROW_ON_ERROR) . ']');
        $this->demand(
            ($ax['name']['value'] ?? '') === 'Actions' && ($ax['description']['value'] ?? '') === $nodes[0],
            "The export trigger has an incorrect accessible name or description for $source.",
        );
        $toggle = $this->find('css', $this->node_selector($source) . ' button[data-sl-disclosure]');
        $this->ensure_node_is_visible($toggle);
        $toggle->focus();
        $this->reach_menu_by_tab($source);
        $this->key('enter');
        $this->wait_menu($source, 'true');
        $dropdown = $this->menu($source, 'return dropdown.id;');
        $selector = '[id=' . json_encode($dropdown, JSON_THROW_ON_ERROR) . ']';
        $names = $this->menu($source, 'return links.map(link => link.textContent.trim());');
        $expected = count($names) === 1 ? ['Export lesson answers'] : ['Export task answers', 'Export lesson answers'];
        $this->demand($names === $expected, 'Incorrect labels or order in the expanded export menu.');
        foreach ($expected as $index => $name) {
            $position = $index + 1;
            $item = $this->accessible_node("$selector a[href]:nth-of-type($position)");
            $this->demand(($item['name']['value'] ?? '') === $name, 'Incorrect accessible name for an export command.');
        }
        $this->arrow_to_command('Export lesson answers');
        $this->key('escape');
        $this->wait_menu($source, 'false');
        $this->demand((bool) $this->menu($source, 'return document.activeElement === trigger;'), 'Escape did not return focus.');
    }

    /** Использует реальный Tab от кнопки сворачивания заголовка. */
    private function reach_menu_by_tab(string $source): void {
        for ($step = 0; $step < 6; $step++) {
            $this->key('tab');
            if ($this->menu($source, 'return document.activeElement === trigger;')) {
                return;
            }
        }
        throw new RuntimeException("Tab did not reach the Actions control for $source.");
    }

    /** Дожидается согласованного состояния Core-меню и его ARIA-признака. */
    private function wait_menu(string $source, string $expanded): void {
        $this->spin(fn(): bool => $this->menu($source, <<<'JS'
            return trigger?.getAttribute('aria-expanded') === args[0] && visible(dropdown) === (args[0] === 'true');
        JS, [$expanded]), exception: new RuntimeException('The export menu did not change disclosure state.'));
    }

    /** Передвигает фокус стрелками до заданной видимой команды. */
    private function arrow_to_command(string $label): void {
        $encoded = json_encode($label, JSON_THROW_ON_ERROR);
        for ($step = 0; $step < 6; $step++) {
            if ($this->evaluate_script("document.activeElement?.closest('.dropdown-menu.show') &&
                    document.activeElement.textContent.trim() === $encoded")) {
                return;
            }
            $this->key('down');
        }
        throw new RuntimeException('The export command is unreachable with the arrow keys.');
    }

    /** Открывает привязанное меню нативным Enter и находит точную ссылку. */
    private function open_export_link(string $source, string $scope): array {
        $this->verify_menu_structure($source);
        $id = $this->menu($source, 'return trigger.id;');
        $trigger = $this->getSession()->getPage()->findById($id);
        $this->ensure_node_is_visible($trigger);
        $trigger->focus();
        if ($trigger->getAttribute('aria-expanded') === 'false') {
            $this->key('enter');
        }
        $this->wait_menu($source, 'true');
        $locale = $this->evaluate_script('document.documentElement.lang');
        $labels = $locale === 'ru'
            ? ['task' => 'Экспортировать ответы к заданию', 'lesson' => 'Экспортировать ответы к уроку']
            : ['task' => 'Export task answers', 'lesson' => 'Export lesson answers'];
        $label = $labels[$scope];
        $url = $this->menu($source, <<<'JS'
            const matches = links.filter(a => visible(a) && a.textContent.trim() === args[0]);
            return matches.length === 1 ? matches[0].href : null;
        JS, [$label]);
        $this->demand(is_string($url), "A visible export link is missing for $source.");
        $params = $this->verify_url($url, $scope, $source);
        return [$label, $url, $params];
    }

    /** Проверяет обычный адрес и канонические координаты по независимым ID публикации. */
    private function verify_url(string $url, string $scope, string $source): array {
        global $CFG;
        $urlparts = parse_url($url);
        $path = $CFG->wwwroot . '/mod/smoothlingua/export.php?';
        $this->demand(str_starts_with($url, $path) && empty($urlparts['fragment']), 'Unexpected export destination.');
        parse_str($urlparts['query'] ?? '', $params);
        $expected = ['id', 'scope', 'page', 'viewnonce'];
        if ($scope === 'task') {
            $expected[] = 'ownerid';
            if (isset($params['free'])) {
                $expected[] = 'free';
                $this->demand(
                    preg_match('/\A[1-9]\d*\.[1-9]\d*(?:,[1-9]\d*\.[1-9]\d*)*\z/D', $params['free']) === 1,
                    'The free selection is not in canonical pair format.',
                );
            }
        }
        sort($expected);
        $keys = array_keys($params);
        sort($keys);
        $this->demand(
            $keys === $expected && count(explode('&', $urlparts['query'])) === count($params),
            'Unexpected export parameters.',
        );
        $this->demand(
            $params['scope'] === $scope && preg_match('/\A[1-9]\d*\z/D', $params['id']) === 1
                && preg_match('/\A[a-f0-9]{64}\z/D', $params['page']) === 1
                && preg_match('/\A[a-f0-9]{32}\z/D', $params['viewnonce']) === 1,
            'The export URL does not identify the accepted view.',
        );
        if ($scope === 'task') {
            [, $lesson] = $this->module((int) $params['id']);
            $this->demand($params['ownerid'] === (string) $this->node_id($lesson, $source), 'Unexpected owner on the task URL.');
        }
        return $params;
    }

    /** Читает экземпляр Moodle и стабильный ID урока независимо от ответа экспорта. */
    private function module(int $cmid): array {
        global $DB;
        $cm = get_coursemodule_from_id('smoothlingua', $cmid, 0, false, MUST_EXIST);
        $lesson = (int) $DB->get_field('smoothlingua', 'lessonid', ['id' => $cm->instance], MUST_EXIST);
        return [$cm, $lesson];
    }

    /** Читает постоянный ID владельца по исходному ID. */
    private function node_id(int $lesson, string $source): int {
        global $DB;
        return (int) $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $lesson,
            'sourcekey' => hash('sha256', $source),
        ], MUST_EXIST);
    }

    /**
     * @When /^I copy the SmoothLingua "(task|lesson)" export of "([a-z0-9-]+)" as "([^"]+)"$/
     */
    public function copy_export(string $scope, string $source, string $name): void {
        [, $url] = $this->open_export_link($source, $scope);
        $this->links[$name] = $url;
        $this->key('escape');
        $this->wait_menu($source, 'false');
    }

    /**
     * @When /^I activate the SmoothLingua "(task|lesson)" export of "([a-z0-9-]+)" with "(Enter|pointer)"$/
     */
    public function activate_export(string $scope, string $source, string $input): void {
        [$label, $url] = $this->open_export_link($source, $scope);
        $this->begin_request($url, 'GET');
        if ($input === 'Enter') {
            $this->arrow_to_command($label);
            self::type_keys($this->getSession(), [behat_keys::ENTER]);
            return;
        }
        $this->find('link', $label, false, $this->find('css', '.dropdown-menu.show'))->click();
    }

    /** Снимает границу журнала и очищает сбор сетевых записей до навигации. */
    private function begin_request(string $url, string $method): void {
        global $DB;
        $this->demand($this->actor > 0, 'State the expected learner before observing an export.');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        $directory = make_request_directory();
        $this->devtools()->execute('Browser.setDownloadBehavior', ['behavior' => 'allow', 'downloadPath' => $directory]);
        $this->performance_log();
        $this->network = [];
        $this->request = [
            'url' => $url,
            'method' => $method,
            'directory' => $directory,
            'cmid' => (int) $params['id'],
            'params' => $params,
            'logstart' => (int) $DB->get_field_sql('SELECT MAX(id) FROM {logstore_standard_log}'),
        ];
    }

    /**
     * @When /^I open the copied SmoothLingua export "([^"]+)"$/
     */
    public function open_copied(string $name): void {
        $this->navigate_export($this->copied_url($name), 'GET');
    }

    /** Проверяет наличие ссылки до прямого повторного чтения маршрута. */
    private function copied_url(string $name): string {
        $this->demand(isset($this->links[$name]), 'Copy the export URL from a working card first.');
        return $this->links[$name];
    }

    /** Запускает единственную навигацию в текущей сессии без второго HTTP-клиента. */
    private function navigate_export(string $url, string $method): void {
        $this->begin_request($url, $method);
        $this->browser()->executeScript(<<<'JS'
            const [url, method] = arguments;
            if (method === 'GET') {
                location.assign(url);
            } else {
                const form = Object.assign(document.createElement('form'), {action: url, method: 'post'});
                document.body.append(form);
                form.submit();
            }
        JS, [$url, $method]);
    }

    /** Строит один явно изменённый тестом запрос. */
    private function changed_request(string $name, string $change): void {
        global $DB;
        $url = $this->copied_url($name);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        [$cm, $lesson] = $this->module((int) $params['id']);
        [$key, $value] = array_pad(explode('=', $change, 2), 2, '');
        if ($key === 'POST') {
            $this->navigate_export($url, 'POST');
            return;
        }
        if ($value === 'remove') {
            unset($params[$key]);
        } else {
            $params[$key] = match ($value) {
                'array' => ['1'],
                'foreign-user' => $DB->get_field('user', 'id', ['username' => 'wren'], MUST_EXIST),
                'alternate-module' => $DB->get_field_sql(
                    "SELECT cm.id
                       FROM {course_modules} cm
                       JOIN {modules} m ON m.id = cm.module AND m.name = :module
                       JOIN {smoothlingua} sl ON sl.id = cm.instance
                      WHERE cm.course = :course AND sl.name = :name",
                    ['module' => 'smoothlingua', 'course' => $cm->course, 'name' => 'Other-export'],
                    MUST_EXIST,
                ),
                'hidden-owner' => $this->node_id($lesson, 'private-owner'),
                'foreign-pair' => $this->node_id($lesson, 'other-tabs') . '.' . $this->node_id($lesson, 'other-west'),
                default => $value,
            };
        }
        $target = new moodle_url('/mod/smoothlingua/export.php', ['id' => $cm->id]);
        $this->navigate_export(strtok($target->out(false), '?') . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986), 'GET');
    }

    /** Считывает журнал Chrome через расширение команды для W3C-сеанса. */
    private function performance_log(): array {
        return $this->browser()->executeCustomCommand('/session/:sessionId/se/log', 'POST', ['type' => 'performance']);
    }

    /** Считывает новые записи Chrome без повторения исходного запроса. */
    private function collect_network(): void {
        foreach ($this->performance_log() as $entry) {
            $message = json_decode($entry['message'], true, flags: JSON_THROW_ON_ERROR)['message'];
            if (str_starts_with($message['method'], 'Network.')) {
                $this->network[] = $message;
            }
        }
    }

    /** Находит все запросы к маршруту экспорта после активации. */
    private function requests_seen(): array {
        $this->collect_network();
        return array_values(array_filter($this->network, static fn(array $entry): bool =>
            $entry['method'] === 'Network.requestWillBeSent'
                && str_ends_with((string) parse_url($entry['params']['request']['url'], PHP_URL_PATH), '/mod/smoothlingua/export.php')));
    }

    /** Проверяет число и точный адрес запросов без раскрытия ключа просмотра в ошибке. */
    private function exact_request(): string {
        $requests = $this->requests_seen();
        $this->demand(count($requests) === 1, 'One activation should produce exactly one export request.');
        $request = $requests[0]['params'];
        $this->demand(
            $request['request']['url'] === $this->request['url'] && $request['request']['method'] === $this->request['method']
                && !isset($request['redirectResponse']),
            'The browser requested an unexpected export destination or method.',
        );
        return $request['requestId'];
    }

    /** Возвращает статус и заголовки того же запроса, включая ответ, перехваченный загрузчиком Chrome. */
    private function response(string $requestid): array {
        $response = [];
        $extra = [];
        foreach ($this->network as $entry) {
            $params = $entry['params'];
            if (($params['requestId'] ?? '') !== $requestid) {
                continue;
            }
            $this->demand(!isset($params['redirectResponse']), 'An export response redirected to another URL.');
            if ($entry['method'] === 'Network.responseReceived') {
                $response = $params['response'];
                $this->demand(empty($response['fromDiskCache']) && empty($response['fromServiceWorker']), 'An export response came from cache.');
            }
            if ($entry['method'] === 'Network.responseReceivedExtraInfo') {
                $extra = ['headers' => $params['headers'], 'status' => $params['statusCode']];
            }
        }
        return $extra + $response;
    }

    /** Возвращает полные имена файлов в отдельном каталоге активации. */
    private function download_files(): array {
        return array_values(array_diff(scandir($this->request['directory']), ['.', '..']));
    }

    /**
     * @Then /^the SmoothLingua export should download exactly these UTF-8 bytes:$/
     */
    public function downloaded(PyStringNode $reference): void {
        $expected = str_replace(['~LF~', '~TAB~'], ["\n", "\t"], $reference->getRaw()) . "\n";
        $this->verify_download($expected);
    }

    /** Проверяет реальные байты файла до любых преобразований и HTTP-метаданные той же выдачи. */
    private function verify_download(string $expected): void {
        $params = $this->request['params'];
        $scope = $params['scope'];
        [, $lesson] = $this->module($this->request['cmid']);
        $id = $scope === 'task' ? (int) $params['ownerid'] : $lesson;
        $filename = "smoothlingua-$scope-$id.txt";
        $file = $this->request['directory'] . '/' . $filename;
        $this->spin(fn(): bool => is_file($file) && $this->download_files() === [$filename],
            exception: new RuntimeException('The browser did not complete exactly one export with the expected filename.'));
        $this->spin(function (): bool {
            $requests = $this->requests_seen();
            return $requests !== [] && $this->response($requests[0]['params']['requestId']) !== [];
        }, exception: new RuntimeException('Chrome did not report the download response.'));
        $actual = file_get_contents($file);
        $this->demand(is_string($actual), 'The completed browser download could not be read.');
        $response = $this->response($this->exact_request());
        $this->verify_headers($response, $filename, strlen($actual));
        $this->demand($actual === $expected, 'The downloaded file differs from the authored byte reference.');
        $this->events('delivered', intdiv(substr_count($expected, ' → '), 3));
        $this->demand($this->download_files() === [$filename], 'A second download was created.');
    }

    /** Проверяет тип, имя, байтовую длину и единственный набор директив без сжатия. */
    private function verify_headers(array $response, string $filename, int $length): void {
        $headers = array_change_key_case($response['headers'], CASE_LOWER);
        $this->demand((int) $response['status'] === 200, 'Expected a successful export response.');
        $this->demand(
            strtolower($headers['content-type'] ?? '') === 'text/plain; charset=utf-8'
                && !isset($headers['content-encoding']) && ($headers['content-length'] ?? '') === (string) $length,
            'Export response type, transfer encoding or byte length is incorrect.',
        );
        $disposition = $headers['content-disposition'] ?? '';
        $this->demand(
            preg_match('/\Aattachment\s*;\s*filename=(?:"([^"]+)"|([^;\s]+))(?:;[^\r\n]*)?\z/iD', $disposition, $names) === 1
                && (($names[1] ?? '') ?: ($names[2] ?? '')) === $filename,
            'The export response attachment filename is incorrect.',
        );
        $cache = $headers['cache-control'] ?? '';
        $actual = array_map('trim', explode(',', strtolower($cache)));
        sort($actual);
        $this->demand(
            !str_contains($cache, "\n") && $actual === ['max-age=0', 'must-revalidate', 'no-cache', 'no-store', 'no-transform', 'private'],
            'Expected one Cache-Control header with all six export directives.',
        );
    }

    /** Читает стандартную страницу ошибки браузера и итог события. */
    private function rejected(string $outcome, string $message): void {
        $this->spin(fn(): bool => $this->evaluate_script("location.pathname.endsWith('/mod/smoothlingua/export.php') &&
                document.readyState === 'complete' && !!document.querySelector('.alert-danger')"),
            exception: new RuntimeException('The export did not open a standard Moodle error page.'));
        $text = $this->evaluate_script("document.querySelector('.alert-danger').textContent.trim()");
        $this->demand(str_contains($text, $message), 'The export error did not show the expected public reason.');
        $response = $this->response($this->exact_request());
        if ($outcome === 'failed') {
            $this->demand((int) ($response['status'] ?? 0) === 500, 'The technical export failure should return HTTP 500.');
        }
        $headers = array_change_key_case($response['headers'] ?? [], CASE_LOWER);
        $this->demand(
            str_starts_with($headers['content-type'] ?? '', 'text/html') && !isset($headers['content-disposition'])
                && $this->download_files() === [],
            'The failed export should return ordinary HTML without an attachment.',
        );
        $this->events($outcome, 0);
    }

    /** Сопоставляет начальное и терминальное события с тем же модулем, актором и областью. */
    private function events(string $outcome, int $blocks): void {
        global $DB;
        $cmid = $this->request['cmid'];
        [$cm, $lesson] = $this->module($cmid);
        $context = \core\context\module::instance($cmid);
        $params = $this->request['params'];
        $rows = array_values($DB->get_records_select('logstore_standard_log',
            'id > :start AND eventname = :name AND contextid = :contextid',
            ['start' => $this->request['logstart'], 'name' => '\mod_smoothlingua\event\answers_export_attempted',
                'contextid' => $context->id], 'id ASC'));
        $expected = $outcome === 'invalid' ? ['invalid'] : ['started', $outcome];
        $this->demand(count($rows) === count($expected), 'Incorrect event count for the export outcome.');
        $scope = in_array($params['scope'] ?? '', ['task', 'lesson'], true) ? $params['scope'] : 'unknown';
        foreach ($rows as $index => $row) {
            $result = $expected[$index];
            $this->verify_event($row, $cm, $result, $scope, $result === 'delivered' ? $blocks : 0);
        }
        if ($outcome === 'delivered') {
            $details = \logstore_standard\log\store::decode_other($rows[1]->other);
            $this->demand(($details['lessonid'] ?? null) === $lesson, 'The terminal event is missing the accepted lesson identity.');
            $this->demand(
                $scope === 'lesson' || ($details['nodeid'] ?? null) === (int) $params['ownerid'],
                'The terminal event is missing the accepted owner identity.',
            );
        }
    }

    /** Проверяет закрытый перечень записываемых данных. */
    private function verify_event(stdClass $row, stdClass $cm, string $result, string $scope, int $blocks): void {
        $details = \logstore_standard\log\store::decode_other($row->other);
        $keys = ['scope', 'result', 'blocks', 'nodeid', 'lessonid'];
        $this->demand(
            (int) $row->courseid === (int) $cm->course && (int) $row->contextinstanceid === (int) $cm->id
                && (int) $row->userid === $this->actor && (int) $row->objectid === (int) $cm->instance
                && $row->objecttable === 'smoothlingua' && $row->crud === 'r',
            'Incorrect Moodle context, actor or object on the export event.',
        );
        $this->demand(
            array_diff(array_keys($details), $keys) === [] && ($details['blocks'] ?? null) === $blocks
                && ($details['result'] ?? null) === $result && ($details['scope'] ?? null) === $scope,
            'The export event contains incorrect outcome metadata or unexpected fields.',
        );
        foreach (['lessonid', 'nodeid'] as $field) {
            if (array_key_exists($field, $details)) {
                $this->demand(is_int($details[$field]) && $details[$field] > 0, 'Invalid accepted identity in the export event.');
            }
        }
        $this->demand($scope === 'task' || !isset($details['nodeid']), 'A lesson event carries a task identity.');
        $this->demand($result !== 'invalid' || (!isset($details['nodeid']) && !isset($details['lessonid'])),
            'A malformed request carries an accepted publication identity.');
    }

    /** Проверяет рабочее действие возврата до штатной проверки исключений Behat. */
    private function return_from_error(): void {
        $cmid = $this->request['cmid'];
        $return = $this->evaluate_script(<<<'JS'
            (() => {
                const main = document.querySelector('main,[role=main]');
                const candidates = [...(main?.querySelectorAll('a[href], .continuebutton form button') ?? [])];
                const returns = candidates.filter(control => {
                    const target = control.href ?? control.form?.action;
                    return control.getClientRects().length && target &&
                        new URL(target).origin === location.origin && new URL(target).pathname.endsWith('/mod/smoothlingua/view.php');
                });
                if (returns.length !== 1) return null;
                const control = returns[0];
                const url = new URL(control.href ?? control.form.action);
                if (control.form) {
                    if (control.form.method !== 'get' || !control.id) return null;
                    url.search = new URLSearchParams(new FormData(control.form));
                }
                const selector = control.form ? '#' + CSS.escape(control.id) : 'a[href=' + JSON.stringify(control.href) + ']';
                return [url.href, selector];
            })()
        JS);
        $this->demand(is_array($return), 'Moodle did not show exactly one visible return to the lesson.');
        [$url, $selector] = $return;
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        $this->demand(
            ($params['id'] ?? null) === (string) $cmid && !array_diff(array_keys($params), ['id', 'page'])
                && (!isset($params['page']) || preg_match('/\A[a-f0-9]{64}\z/D', $params['page']) === 1),
            'The error return exposed an unapproved route coordinate.',
        );
        $this->getSession()->getPage()->find('css', $selector)->focus();
        self::type_keys($this->getSession(), [behat_keys::ENTER]);
        $this->spin(fn(): bool => $this->evaluate_script("!!document.querySelector('[data-sl-lesson]')"),
            exception: new RuntimeException('The error return did not reopen the lesson.'));
    }

    /**
     * @When /^I remember the live SmoothLingua export menu of "([a-z0-9-]+)"$/
     */
    public function remember_menu(string $source): void {
        [, $url] = $this->open_export_link($source, 'task');
        $this->links['live'] = $url;
        $this->demand($this->menu($source, <<<'JS'
            window.slBehatExportMenu = {root, trigger, dropdown, task: links[0], lesson: links[1]};
            return !!root && !!trigger && !!dropdown && links.length === 2;
        JS), 'Could not retain the original sibling elements.');
        $this->key('escape');
    }

    /**
     * @Then /^SmoothLingua export menu "([a-z0-9-]+)" should still be mounted with "(the same|a new|either)" nonce$/
     */
    public function retained_menu(string $source, string $change): void {
        $same = $this->menu($source, <<<'JS'
            const old = window.slBehatExportMenu;
            return !!old && old.root === root && old.trigger === trigger && old.dropdown === dropdown &&
                old.task === links[0] && old.lesson === links[1] && root.isConnected;
        JS);
        $this->demand($same, 'The original sibling menu or its links were replaced.');
        [, , $params] = $this->open_export_link($source, 'task');
        parse_str((string) parse_url($this->links['live'], PHP_URL_QUERY), $original);
        $this->demand(
            $change === 'either' || ($params['viewnonce'] !== $original['viewnonce']) === ($change === 'a new'),
            'The original sibling link has the wrong accepted view nonce.',
        );
        unset($params['viewnonce'], $original['viewnonce']);
        $this->demand($params === $original && !empty($params['free']), 'The sibling lost its own selection or route.');
        $this->key('escape');
    }

    /**
     * @When /^I fill the SmoothLingua export textarea "([a-z0-9-]+)" with these lines and a final LF:$/
     */
    public function fill_textarea(string $source, PyStringNode $input): void {
        $area = $this->find('css', $this->node_selector($source) . ' textarea');
        $this->ensure_node_is_visible($area);
        $area->setValue($input->getRaw() . "\n");
    }

    /** Временно меняет связь страницы в текущей публикации, сохраняя её существующей. */
    private function publication_health(string $state): void {
        global $DB;
        $this->fixture_site();
        if ($state === 'restored') {
            $this->demand(isset($this->damaged['id']), 'There is no fixture damage to restore.');
            $DB->set_field('smoothlingua_page', 'sourcekey', $this->damaged['sourcekey'], ['id' => $this->damaged['id']]);
            $this->damaged = [];
            return;
        }
        parse_str((string) parse_url($this->copied_url('before failure'), PHP_URL_QUERY), $params);
        [, $lesson] = $this->module((int) $params['id']);
        $id = $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $lesson], MUST_EXIST);
        $page = $DB->get_record('smoothlingua_page', ['contentid' => $id, 'sortindex' => 0], 'id, sourcekey', MUST_EXIST);
        $this->damaged = ['id' => $page->id, 'sourcekey' => $page->sourcekey];
        $DB->set_field('smoothlingua_page', 'sourcekey', str_repeat('0', 64), ['id' => $page->id]);
    }

    /**
     * @Given /^I publish the SmoothLingua export lesson "([^"]+)" as "([^"]+)" with these pages:$/
     */
    public function publish_fixture(string $title, string $activity, TableNode $table): void {
        global $DB;
        $this->fixture_site();
        $course = $DB->get_record('course', ['shortname' => 'EXPORT'], '*', MUST_EXIST);
        $source = 'export-' . hash('sha256', $activity);
        $existing = $DB->get_record('smoothlingua_lesson', ['courseid' => $course->id, 'sourcekey' => hash('sha256', $source)]);
        $version = $existing
            ? (int) $DB->get_field('smoothlingua_content', 'version', ['id' => $existing->currentcontentid], MUST_EXIST) + 1 : 1;
        $doc = [
            'id' => $source,
            'version' => $version,
            'title' => $title,
            'subtitle' => null,
            'lineCount' => 1,
            'createdAt' => '2026-01-01T00:00:00Z',
            'pages' => $this->pages($table),
        ];
        $this->import_document($course, $activity, $doc);
    }

    /** Формирует дерево страниц из строк в авторском порядке. */
    private function pages(TableNode $table): array {
        $pages = [];
        foreach ($table->getHash() as $row) {
            $pageid = $row['page'];
            $pages[$pageid][] = $row;
        }
        $document = [];
        foreach ($pages as $id => $rows) {
            $document[] = [
                'id' => $id,
                'title' => $id === 'untitled' ? null : ucfirst($id),
                'nodes' => $this->children($rows, ''),
            ];
        }
        return $document;
    }

    /** Соединяет только ноды одного родителя на странице. */
    private function children(array $rows, string $parent): array {
        $nodes = [];
        foreach ($rows as $row) {
            if ($row['parent'] !== $parent) {
                continue;
            }
            $children = $this->children($rows, $row['id']);
            [$type, $flags, $data] = $this->authored_node($row, $children);
            $nodes[] = ['id' => $row['id'], 'type' => $type, 'flags' => (object) $flags, 'data' => $data, 'nodes' => $children];
        }
        return $nodes;
    }

    /** Разворачивает текст, контрольные поля и вложенные коллекции из авторских строк сценария. */
    private function authored_node(array $row, array $children): array {
        $label = str_replace('~LF~', "\n", $row['label']);
        $value = str_replace('~LF~', "\n", $row['value'] ?? '');
        $type = $row['type'];
        return match ($type) {
            'task', 'speaking' => ['task', [
                'speaking' => $type === 'speaking',
                'stepped' => in_array('step', array_column($children, 'type'), true),
            ], $label === '' ? [] : [$this->text('title', $label)]],
            'heading', 'variant', 'variants', 'step' => [$type, [], [$this->text('title', $label)]],
            'text', 'instruction', 'answerKey' => [$type, [], [$this->text('body', $label)]],
            'question' => [$type, ['checkable' => $value !== ''], [$this->text('body', $label, $value === '' ? [] : [$value])]],
            'inline' => ['multifill', ['checkable' => true], [$this->text('body', $label)]],
            'textarea' => ['multifill', ['checkable' => false], [$this->text('title', $label), $this->text('body', $value)]],
            'singleChoice', 'multipleChoice', 'matching', 'ordering', 'numbered' => $this->authored_widget($type, $label, $value),
            'file', 'audio' => ['media', [], [$this->text('title', $label), $this->media($row['id'], $type, $value)]],
            default => throw new RuntimeException('Unknown authored template type.'),
        };
    }

    /** Описывает варианты, пары и банк, не меняя геометрию переданной схемы. */
    private function authored_widget(string $type, string $label, string $value): array {
        [$left, $right] = array_pad(explode(' / ', $value, 2), 2, '');
        $checked = ['checkable' => true];
        $options = $this->collection('options', $right === '' ? $left : $right, 'option');
        $items = $this->collection('items', $left, 'item');
        return match ($type) {
            'matching' => ['matching', $checked, [$items, $options]],
            'numbered' => ['ordering', $checked, [$items]],
            'ordering' => ['ordering', $checked, [$items, $this->collection('positions', $right, 'position')]],
            default => [$type, $checked, array_values(array_filter([
                $label === '' ? null : $this->text('instruction', $label), $options,
            ]))],
        };
    }

    /** Формирует коллекцию экземпляров с необязательным авторским ключом после знака равенства. */
    private function collection(string $role, string $rows, string $itemrole): array {
        $items = [];
        foreach (explode('~', $rows) as $row) {
            [$name, $answer] = array_pad(explode('=', $row, 2), 2, '');
            $items[] = $this->text($itemrole, $name, $answer === '' ? [] : explode(',', $answer));
        }
        return ['type' => 'collection', 'role' => $role, 'value' => $items, 'answers' => [], 'hint' => ''];
    }

    /** Создаёт текстовую единицу входной схемы. */
    private function text(string $role, string $value, array $answers = []): array {
        return ['type' => 'text', 'role' => $role, 'value' => $value, 'answers' => $answers, 'hint' => ''];
    }

    /** Публикует через обычный ZIP-импорт и общий исполнитель импортёра Behat. */
    private function import_document(stdClass $course, string $activity, array $doc): void {
        global $CFG, $DB, $USER;
        require_once($CFG->libdir . '/filelib.php');
        require_once($CFG->dirroot . '/course/lib.php');
        $original = $USER;
        $admin = get_admin();
        \core\session\manager::set_user($admin);
        try {
            $job = $this->submit_document($course, $doc, (int) $admin->id);
            behat_context_helper::get('behat_mod_smoothlingua')->finish_import($job, (int) $course->id, (int) $admin->id);
            $cmid = (int) $DB->get_field('smoothlingua_imp_lesson', 'cmid', ['importid' => $job], MUST_EXIST);
            $cm = get_coursemodule_from_id('smoothlingua', $cmid, $course->id, false, MUST_EXIST);
            $DB->set_field('smoothlingua', 'name', $activity, ['id' => $cm->instance, 'course' => $course->id]);
            set_coursemodule_idnumber($cmid, $activity);
        } finally {
            \core\session\manager::set_user($original);
        }
        rebuild_course_cache((int) $course->id, true);
    }

    /** Помещает манифест и урок в собственный черновой ZIP до принятия импорта. */
    private function submit_document(stdClass $course, array $doc, int $userid): int {
        $info = $doc;
        unset($info['pages']);
        $manifest = ['formatVersion' => '1.0', 'createdAt' => $doc['createdAt'], 'course' => [
            'title' => $course->fullname, 'sections' => [], 'lessons' => [$info + ['fileName' => 'l001.json', 'order' => null]],
        ]];
        $draft = file_get_unused_draft_itemid();
        $package = get_file_packer('application/zip')->archive_to_storage([
            'manifest.json' => [json_encode($manifest, JSON_THROW_ON_ERROR)],
            'l001.json' => [json_encode(['formatVersion' => '1.0', 'document' => $doc], JSON_THROW_ON_ERROR)],
        ], \core\context\user::instance($userid)->id, 'user', 'draft', $draft, '/', 'export-fixture.zip', $userid);
        $this->demand($package instanceof stored_file, 'The authored export lesson could not be packaged.');
        return submissions::accept($userid, $draft);
    }

    /**
     * @Given /^the SmoothLingua export learner "([^"]+)" loses submit access$/
     */
    public function revoke_submit(string $username): void {
        global $DB;
        $this->fixture_site();
        parse_str((string) parse_url($this->copied_url('own'), PHP_URL_QUERY), $params);
        [$cm] = $this->module((int) $params['id']);
        $userid = (int) $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $context = \core\context\module::instance($cm->id);
        $this->demand(is_enrolled($context, $userid), 'Expected an enrolled learner before revocation.');
        assign_capability('mod/smoothlingua:submit', CAP_PROHIBIT, $role, $context->id, true);
    }

    /**
     * @When /^I open copied SmoothLingua export "([^"]+)" and verify "(empty|invalid|stale|denied|failed)" with "([^"]+)"$/
     */
    public function expect_copied_error(string $name, string $outcome, string $message): void {
        $this->open_copied($name);
        $this->rejected($outcome, $message);
        $this->return_from_error();
    }

    /**
     * @When /^I open copied SmoothLingua export "([^"]+)" with change "([^"]+)" and verify "(invalid|denied|stale)" with "([^"]+)"$/
     */
    public function expect_changed_error(string $name, string $change, string $outcome, string $message): void {
        $this->changed_request($name, $change);
        $this->rejected($outcome, $message);
        if ($change === 'ownerid=hidden-owner') {
            $this->demand(
                (bool) $this->evaluate_script(
                    "(() => {
                        const main = document.querySelector('main,[role=main]');
                        return main && !main.textContent.includes('Private answer card') && !main.textContent.includes('PRIVATE_RESPONSE');
                    })()",
                ),
                'The denied response exposed the inaccessible task.',
            );
        }
        $this->return_from_error();
    }

    /**
     * @When /^I activate the SmoothLingua lesson export of "([a-z0-9-]+)" and verify the empty selection$/
     */
    public function expect_empty(string $source): void {
        $this->activate_export('lesson', $source, 'Enter');
        $this->rejected('empty', 'No exercises with exportable answers are available in this selection.');
        $this->return_from_error();
    }

    /**
     * @When /^I verify the recoverable read failure for the copied SmoothLingua export$/
     */
    public function expect_read_failure(): void {
        $this->publication_health('damaged');
        try {
            $this->open_copied('before failure');
            $this->rejected('failed', 'The answers could not be exported. Open the lesson and try again.');
            $this->demand(
                (bool) $this->evaluate_script("!document.querySelector('[data-rel=debugging], [data-rel=phpdebugmessage]') &&
                    !document.querySelector('main,[role=main]').textContent.includes('invalidcontentlink') &&
                    !document.querySelector('main,[role=main]').textContent.includes('Stack trace')"),
                'Technical export diagnostics leaked to the page.',
            );
        } finally {
            $this->publication_health('restored');
        }
        $this->return_from_error();
    }

    /**
     * @Given /^Cedar export course has the formatted name "([^"]+)"$/
     */
    public function formatted_course(string $name): void {
        global $CFG, $DB;
        $this->fixture_site();
        require_once($CFG->dirroot . '/course/lib.php');
        $course = $DB->get_record('course', ['shortname' => 'EXPORT'], 'id', MUST_EXIST);
        update_course((object) ['id' => $course->id, 'fullname' => $name]);
    }

    /**
     * @When /^I open the SmoothLingua export page "([a-z0-9-]+)" of "([^"]+)"$/
     */
    public function open_page(string $page, string $activity): void {
        $cm = $this->get_cm_by_activity_name('smoothlingua', $activity);
        $url = new moodle_url('/mod/smoothlingua/view.php', ['id' => $cm->id, 'page' => hash('sha256', $page)]);
        $this->getSession()->visit($url->out(false));
    }

    /**
     * @When /^I open copied SmoothLingua export "([^"]+)" without a local selection$/
     */
    public function without_free(string $name): void {
        $this->changed_request($name, 'free=remove');
    }

    /**
     * @Given /^SmoothLingua export composition "([^"]+)" gives "([^"]+)" the branch "([a-z0-9-]+)" in "([^"]+)"$/
     */
    public function seed_role(string $group, string $username, string $branch, string $target): void {
        global $DB;
        $this->fixture_site();
        $cm = $this->get_cm_by_activity_name('smoothlingua', 'Managed export');
        [, $lesson] = $this->module((int) $cm->id);
        $cfg = $DB->get_field('smoothlingua_groupcfg', 'id', ['nodeid' => $this->node_id($lesson, $target)], MUST_EXIST);
        $assignment = $DB->get_field('smoothlingua_grpassign', 'id',
            ['cfgid' => $cfg, 'groupname' => $group, 'timeclosed' => null], MUST_EXIST);
        $userid = (int) $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $desired = $DB->get_record('smoothlingua_grprole',
            ['assignmentid' => $assignment, 'branchnodeid' => $this->node_id($lesson, $branch)], '*', MUST_EXIST);
        if ((int) $desired->userid === $userid) {
            return;
        }
        $original = $DB->get_record('smoothlingua_grprole', ['assignmentid' => $assignment, 'userid' => $userid], '*', MUST_EXIST);
        $this->exchange_initial_roles($original, $desired);
    }

    /** Убирает случайность начального распределения версий в изолированном Behat-примере. */
    private function exchange_initial_roles(stdClass $original, stdClass $desired): void {
        global $DB;
        $tx = $DB->start_delegated_transaction();
        $DB->set_field('smoothlingua_grprole', 'userid', get_admin()->id, ['id' => $desired->id]);
        $DB->set_field('smoothlingua_grprole', 'userid', $desired->userid, ['id' => $original->id]);
        $DB->set_field('smoothlingua_grprole', 'userid', $original->userid, ['id' => $desired->id]);
        $tx->allow_commit();
    }

    /** Формирует маленький реальный PCM-файл для соседнего проигрывателя. */
    private function media(string $source, string $type, string $text): array {
        $audio = $type === 'audio';
        $samples = str_repeat("\0", 8000 * 2 * 8);
        $wave = 'RIFF' . pack('V', 36 + strlen($samples)) . 'WAVEfmt '
            . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16) . 'data' . pack('V', strlen($samples)) . $samples;
        return ['type' => 'media', 'role' => 'body', 'value' => [
            'fileName' => $source . ($audio ? '.wav' : '.txt'),
            'mimeType' => $audio ? 'audio/wav' : 'text/plain',
            'content' => base64_encode($audio ? $wave : $text),
        ], 'answers' => [], 'hint' => ''];
    }

    /**
     * @Given /^SmoothLingua export lesson "([^"]+)" allows guest view$/
     */
    public function allow_guest(string $activity): void {
        global $CFG, $DB;
        $this->fixture_site();
        $cm = $this->get_cm_by_activity_name('smoothlingua', $activity);
        $course = get_course($cm->course);
        $plugin = enrol_get_plugin('guest');
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'guest']);
        if ($instance === false) {
            $plugin->add_instance($course, ['status' => ENROL_INSTANCE_ENABLED]);
        } else {
            $plugin->update_status($instance, ENROL_INSTANCE_ENABLED);
        }
        assign_capability('mod/smoothlingua:view', CAP_ALLOW, (int) $CFG->guestroleid, $cm->context->id, true);
    }

    /**
     * Проверяет принятый ответ по исходному ID после асинхронной замены карточки.
     *
     * @param string $value Ответ ученика.
     * @param string $number Номер работы в текущей ветви.
     * @param string $owner Исходный ID владельца работы.
     * @param string $field Исходный ID поля ответа.
     * @When /^I submit "([^"]*)" for export in SmoothLingua branch work "([1-9]\d*)" owned by "([a-z0-9-]+)" using node "([a-z0-9-]+)"$/
     */
    public function submit_branch_for_export(string $value, string $number, string $owner, string $field): void {
        $this->execute('behat_mod_smoothlingua_assignment_player::branch_work_ready', [$number, $owner]);
        $this->execute('behat_mod_smoothlingua_submission::open_work', [$owner]);
        $this->execute('behat_mod_smoothlingua_submission::enter', [$value, '1', $field]);
        $this->execute('behat_mod_smoothlingua_submission::activate', ['Done', $owner]);
        $this->execute('behat_mod_smoothlingua_submission::input_value', ['1', $field, 'read-only', $value]);
    }

    /**
     * @Given /^the SmoothLingua managed export fixture is configured for "(different branches|one shared branch)"$/
     */
    public function managed_fixture(string $kind): void {
        $this->publish_fixture('Managed notes', 'Managed export', $this->managed_pages());
        $this->create_groups();
        if ($kind === 'one shared branch') {
            $this->submit_before_group_assignment();
        }
        $this->execute('behat_mod_smoothlingua_assignment_course::lesson_group_mode', ['Managed export', 'Visible groups']);
        $this->execute('behat_auth::i_log_in_as', ['coach']);
        $this->configure_assignments('Field routes', true);
        $this->configure_assignments('Other sheet routes', false);
        $this->execute('behat_auth::i_log_out');
        $this->seed_role('Pair A', 'robin', 'north', 'routes');
        $branch = $kind === 'one shared branch' ? 'north' : 'south';
        $this->seed_role('Pair B', 'robin', $branch, 'routes');
    }

    /** Описывает учебную геометрию двух независимых листов. */
    private function managed_pages(): TableNode {
        return new TableNode([
            ['page', 'id', 'parent', 'type', 'label', 'value'],
            ['field', 'routes', '', 'variants', 'Field routes', ''],
            ['field', 'north', 'routes', 'variant', 'North', ''],
            ['field', 'north-owner', 'north', 'task', 'North exercise', ''],
            ['field', 'north-q', 'north-owner', 'question', 'North answer', 'red'],
            ['field', 'south', 'routes', 'variant', 'South', ''],
            ['field', 'south-owner', 'south', 'task', 'South exercise', ''],
            ['field', 'south-q', 'south-owner', 'question', 'South answer', 'blue'],
            ['field', 'sibling', '', 'task', 'Independent notebook', ''],
            ['field', 'sibling-tabs', 'sibling', 'variants', 'Free notebooks', ''],
            ['field', 'sibling-east', 'sibling-tabs', 'variant', 'East notebook', ''],
            ['field', 'east-q', 'sibling-east', 'question', 'East note', ''],
            ['field', 'sibling-west', 'sibling-tabs', 'variant', 'West notebook', ''],
            ['field', 'west-q', 'sibling-west', 'question', 'West note', ''],
            ['field', 'audio', '', 'audio', 'Field recording', ''],
            ['notes', 'note-routes', '', 'variants', 'Other sheet routes', ''],
            ['notes', 'shared', 'note-routes', 'task', 'Shared reflection', ''],
            ['notes', 'shared-q', 'shared', 'question', 'Reflection', ''],
            ['notes', 'inner', 'note-routes', 'variant', 'Inner field', ''],
            ['notes', 'inner-owner', 'inner', 'task', 'Inner work', ''],
            ['notes', 'inner-q', 'inner-owner', 'question', 'Inner note', ''],
            ['notes', 'outer', 'note-routes', 'variant', 'Outer field', ''],
            ['notes', 'outer-owner', 'outer', 'task', 'Outer work', ''],
            ['notes', 'outer-q', 'outer-owner', 'question', 'Outer note', ''],
        ]);
    }

    /** Создаёт составы двумя обычными генераторами Moodle. */
    private function create_groups(): void {
        $this->execute('behat_data_generators::the_following_entities_exist', ['groups', new TableNode([
            ['name', 'course', 'idnumber'],
            ['Pair A', 'EXPORT', 'pair-a'],
            ['Pair B', 'EXPORT', 'pair-b'],
        ])]);
        $this->execute('behat_data_generators::the_following_entities_exist', ['group members', new TableNode([
            ['group', 'user'],
            ['pair-a', 'robin'],
            ['pair-a', 'wren'],
            ['pair-b', 'robin'],
            ['pair-b', 'jay'],
        ])]);
    }

    /** Сохраняет личный контрольный ответ через интерфейс до выдачи групповых заданий. */
    private function submit_before_group_assignment(): void {
        $this->execute('behat_navigation::i_am_on_page_instance_logged_in_as', ['Managed export', 'activity', 'robin']);
        $this->execute('behat_forms::press_button', ['North']);
        $this->execute('behat_mod_smoothlingua_submission::open_work', ['north-owner']);
        $this->execute('behat_mod_smoothlingua_submission::enter', ['PERSONAL_WORK', '1', 'north-q']);
        $this->execute('behat_mod_smoothlingua_submission::activate', ['Done', 'north-owner']);
        $this->execute('behat_mod_smoothlingua_submission::input_value', ['1', 'north-q', 'read-only', 'PERSONAL_WORK']);
        $this->execute('behat_auth::i_log_out');
    }

    /** Готовит назначение через штатную форму преподавателя. */
    private function configure_assignments(string $target, bool $rotate): void {
        $this->execute('behat_mod_smoothlingua_assignment_course::visit_assignments', ['speech', 'EXPORT']);
        $this->execute('behat_forms::i_set_the_field_to', ["Select $target", '1']);
        if ($rotate) {
            $this->execute('behat_forms::i_set_the_field_to', ['Swap roles', '1']);
        }
        $this->execute('behat_mod_smoothlingua_assignment_course::preview_assignments', ['Replace groups', 'Pair', 'Pair A,Pair B']);
        $this->execute('behat_forms::press_button', ['Apply changes']);
    }
}
