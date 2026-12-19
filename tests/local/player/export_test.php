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

namespace mod_smoothlingua\local\player;

use advanced_testcase;
use core\exception\moodle_exception;
use core\exception\required_capability_exception;
use DOMDocument;
use DOMXPath;
use Dom\HTMLDocument;
use Dom\XPath;
use mod_smoothlingua\fixture_data;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\assignment\context;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\export\text;
use mod_smoothlingua\output\lesson;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../../fixture_data.php');
require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Проверяет область выгрузки через допущенный просмотр и штатную запись ответов.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(page_view::class)]
#[CoversClass(snapshot::class)]
#[CoversClass(work::class)]
final class export_test extends advanced_testcase {
    use assignment_fixture;

    /** Читаемые заголовки принятого ответа в порядке уровней. */
    private const array ANSWER_HEADINGS = [
        'ЗАПИСЬ 1 ÉCRIT', 'ЗАПИСЬ 2 ÉCRIT', 'ЗАПИСЬ 3 ÉCRIT',
        'ЗАПИСЬ 4 ÉCRIT', 'ЗАПИСЬ 5 ÉCRIT', 'ЗАПИСЬ 6 ÉCRIT',
    ];

    /** ID зачисленного учащегося. */
    private int $studentid;

    /** Создаёт активность и зачисление средствами Moodle. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->create_assignment_activity();
        [$this->studentid] = $this->assignment_users(1);
        $this->setUser($this->studentid);
    }

    /** Выгрузка по одной ссылке видит новую личную сдачу и пустые поля, включая пропуски. */
    public function test_empty_and_latest_partial_own_attempt_in_same_second(): void {
        global $DB;

        $nodes = $this->publish_pair_of_questions();
        $view = $this->prepare();
        $this->assert_fields($view, $nodes['task'], ['First prompt' => [], 'Second prompt' => []]);
        $request = $this->request($view, $nodes['task'], [$this->answer('first', 'one'), $this->answer('second', 'two')]);
        $first = $this->execute($request);
        self::assertSame(2, $first['outcome']['correctunits']);
        $before = ['First prompt' => ['one'], 'Second prompt' => ['two']];
        $this->assert_fields($view, $nodes['task'], $before);

        $redo = $this->turn($request, $first, 'redo');
        $reset = $this->execute($redo);
        $this->assert_fields($view, $nodes['task'], $before);
        $second = $this->execute($this->turn($redo, $reset, 'submit', [$this->answer('second', 'new wrong text')]));
        self::assertSame([0, 2], [$second['outcome']['correctunits'], $second['outcome']['totalunits']]);
        self::assertGreaterThan((int) $first['attemptid'], (int) $second['attemptid']);

        // Фиксируем ничью по времени независимо от скорости выполнения штатных двух сдач.
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 100, ['id' => $first['attemptid']]);
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 100, ['id' => $second['attemptid']]);
        $DB->set_field('smoothlingua_attempt', 'reviewsnapshot', null, ['id' => $second['attemptid']]);
        $latest = ['First prompt' => [], 'Second prompt' => ['new wrong text']];
        $this->assert_fields($view, $nodes['task'], $latest);
        $this->submit_as_other_student($nodes['task']);
        $this->setUser($this->studentid);
        $this->assert_fields($this->prepare(), $nodes['task'], $latest);
    }

    /** @return array<string,array{array}> Сданные пары, явная очистка и отсутствующее значение. */
    public static function written_answer_cases(): array {
        $cases = fixture_data::cases('phpunit/written_response/roundtrip.json', ['plain', 'html', 'markdown', 'empty', 'absent']);
        return array_map(static fn(array $case): array => [$case], $cases);
    }

    /**
     * Проверяет начальный HTML, открытие сохранённой работы и TXT задания и урока.
     *
     * @param array $case Сданная пара или отсутствие значения и независимый эталон.
     */
    #[DataProvider('written_answer_cases')]
    public function test_written_answer_reopens_and_exports_from_accepted_values(array $case): void {
        set_user_preference('htmleditor', 'textarea');
        $nodes = $this->publish_assignment_revision([
            ['written-task', 'task', null], ['written-field', 'multifill', 'written-task'],
            ['native-question', 'question', 'written-task'],
        ]);
        $this->text($nodes['written-field'], 'Written fixture', 'title');
        foreach ($case['body'] ?? [] as $index => $body) {
            $this->text($nodes['written-field'], $body, 'body', $index + 1);
        }
        $this->question($nodes['native-question'], 'Native question', 'yes');
        $view = $this->prepare();
        $this->assert_initial_written_editor($view, $case['seed'] ?? '');

        $input = [$this->answer('native-question', 'yes')];
        if ($case['pair'] !== null) {
            $input[] = ['nodeid' => 'written-field', 'values' => [['inputindex' => 1] + $case['pair']]];
        }
        $accepted = $this->execute($this->request($view, $nodes['written-task'], $input));
        self::assertSame([1, 1], [$accepted['outcome']['correctunits'], $accepted['outcome']['totalunits']]);
        $reopened = $this->prepare();
        if ($case['pair'] !== null) {
            $this->assert_readonly_written_answer($reopened, $case);
        }
        foreach ([$nodes['written-task'], null] as $owner) {
            $this->assert_written_export($reopened, $owner, $case);
        }
    }

    /** Проверяет textarea по правилам HTML5, в том числе первый авторский LF. */
    private function assert_initial_written_editor(array $view, string $seed): void {
        $dom = new XPath(HTMLDocument::createFromString($this->render_page($view), LIBXML_NOERROR, 'UTF-8'));
        $fields = $dom->query('//*[local-name()="textarea" and @data-sl-answer-editor]');
        self::assertCount(1, $fields);
        $field = $fields->item(0);
        self::assertSame($seed, $field->textContent);
        self::assertSame((string) FORMAT_PLAIN, $field->getAttribute('data-sl-text-format'));
        self::assertFalse($field->hasAttribute('readonly'));
        $id = $field->getAttribute('id');
        self::assertNotSame('', $id);
        self::assertCount(1, $dom->query('//*[local-name()="label" and @for=' . DOMXPath::quote($id) . ']'));
        self::assertCount(1, $dom->query('//*[local-name()="input" and @type="text" and @data-sl-field]'));
    }

    /** Проверяет безопасную структуру принятого ответа, загруженного новым просмотром. */
    private function assert_readonly_written_answer(array $view, array $case): void {
        $dom = $this->render($view);
        self::assertCount(0, $dom->query('//textarea[@data-sl-answer-editor]'));
        foreach ($case['structure'] ?? [] as $path => $expected) {
            $actual = [];
            foreach ($dom->query($path) as $element) {
                $actual[] = $element->textContent;
            }
            self::assertContains($expected, $actual, $path);
        }
        foreach ($case['visible'] ?? [] as $marker) {
            self::assertStringContainsString($marker, $dom->query('//body')->item(0)->textContent);
        }
        self::assertStringNotContainsString('Исходный &#8212;', $dom->query('//body')->item(0)->textContent);
    }

    /** Сверяет точную принятую пару и независимые строки выгрузки. */
    private function assert_written_export(array $view, ?int $owner, array $case): void {
        $cards = $this->cards($view, $owner);
        self::assertCount(1, $cards);
        $fields = array_column($cards[0]['fields'], null, 'key');
        $values = $fields['Written fixture']['values'];
        if ($case['pair'] === null) {
            self::assertSame([], $values);
        } else {
            self::assertCount(1, $values);
            self::assertSame($case['pair']['textvalue'], $values[0]['textvalue']);
            self::assertSame($case['pair']['textformat'], $values[0]['textformat']);
        }
        $txt = text::render('Course', 'Lesson', $cards, $this->assignment_cm()->context);
        self::assertStringContainsString('Native question: yes', $txt);
        self::assertStringNotContainsString('Исходный &#8212;', $txt);
        if (($case['plain'] ?? '') !== '') {
            self::assertStringContainsString('Written fixture: ' . $case['plain'], $txt);
        }
        $position = 0;
        foreach ($case['plainlines'] ?? [] as $line) {
            $next = strpos($txt, $line, $position);
            self::assertNotFalse($next, $line);
            $position = $next + strlen($line);
        }
        if (isset($case['plainlines'])) {
            self::assertDoesNotMatchRegularExpression('~<[^>]+>~', $txt);
        }
    }

    /** @return array<string,array{string,int}> Шесть уровней структуры в каждом поддерживаемом формате. */
    public static function written_heading_cases(): array {
        $html = '';
        $markdown = [];
        foreach (self::ANSWER_HEADINGS as $index => $heading) {
            $level = $index + 1;
            $html .= "<h$level>$heading</h$level>";
            $markdown[] = str_repeat('#', $level) . ' ' . $heading;
        }
        return [
            'HTML' => [$html . '<p>После заголовков.</p>', (int) FORMAT_HTML],
            'Markdown' => [implode("\n\n", [...$markdown, 'После заголовков.']), (int) FORMAT_MARKDOWN],
        ];
    }

    /**
     * Проверяет принятую работу в реальном GET, Core Fragment API, истории и выгрузке.
     *
     * @param string $answer Ответ учащегося с собственными заголовками.
     * @param int $format Формат Moodle, присланный вместе с ответом.
     */
    #[DataProvider('written_heading_cases')]
    public function test_written_answer_does_not_add_headings_to_the_live_lesson(string $answer, int $format): void {
        global $DB;

        set_config('theme', 'boost');
        set_user_preference('htmleditor', 'textarea');
        $nodes = $this->publish_assignment_revision([
            ['heading-owner', 'task', null, null, 'Written exercise'],
            ['heading-answer', 'multifill', 'heading-owner', null, 'Learner response'],
        ]);
        $DB->set_field('smoothlingua_content', 'title', 'Written response audit', ['id' => $this->contentid]);
        $seed = 'Авторское предзаполнение <h1>как текст</h1>.';
        $this->text($nodes['heading-answer'], $seed, 'body', 1);
        $owner = $nodes['heading-owner'];
        $initial = $this->audit_get('view.php');
        $field = $initial->query('//textarea[@data-sl-answer-editor]');
        self::assertCount(1, $field);
        self::assertSame($seed, $field->item(0)->textContent);
        self::assertSame('textarea', $field->item(0)->getAttribute('data-sl-answer-editor'));
        $value = ['inputindex' => 1, 'textvalue' => $answer, 'textformat' => $format];
        $request = $this->request($this->audit_view_scope($initial), $owner, [
            ['nodeid' => 'heading-answer', 'values' => [$value]],
        ]);
        $accepted = $this->execute($request);
        self::assertSame('nocheck', $accepted['outcome']['state']);
        $attemptid = (int) $accepted['attemptid'];
        self::assertGreaterThan(0, $attemptid);
        $saved = $this->audit_written_row($attemptid, $nodes['heading-answer']);
        self::assertSame($answer, text_storage::decode($saved->textvalue));
        self::assertNotNull($saved->textformat);
        self::assertSame($format, (int) $saved->textformat);

        $full = $this->audit_get('view.php');
        $scope = $this->audit_view_scope($full);
        $fragment = $this->audit_work_fragment($scope, $owner);
        self::assertCount(1, $fragment->query('//*[@data-sl-work-response]'));
        $this->assert_audit_history_and_export($attemptid, $scope, $owner, $answer, $format);
        $this->assert_audit_other_learner_cannot_read($attemptid, $owner);
        self::assertEquals($saved, $this->audit_written_row($attemptid, $nodes['heading-answer']));

        self::assertSame([1, 0], [$full->query('//h1')->length, $fragment->query('//h1')->length]);
        self::assertSame('Written response audit', $full->evaluate('normalize-space(//h1)'));
        $this->assert_inset_written_headings($full);
        $this->assert_inset_written_headings($fragment);
    }

    /** Читает сохранённую пару именно с принятого виджета и проверяет отсутствие автооценки. */
    private function audit_written_row(int $attempt, int $widget): \stdClass {
        global $DB;
        $response = $DB->get_record('smoothlingua_response', ['attemptid' => $attempt, 'nodeid' => $widget], '*', MUST_EXIST);
        self::assertNull($response->timechecked);
        self::assertNull($response->correctunits);
        self::assertNull($response->totalunits);
        return $DB->get_record('smoothlingua_responsevalue', ['responseid' => $response->id, 'inputindex' => 1], '*', MUST_EXIST);
    }

    /** Читает допустимые координаты прямо из документа Moodle. */
    private function audit_view_scope(XPath $dom): array {
        $root = $dom->query('//*[@data-sl-lesson and @data-sl-view-nonce]');
        self::assertCount(1, $root);
        $root = $root->item(0);
        $nonce = $root->getAttribute('data-sl-view-nonce');
        $page = $root->getAttribute('data-sl-locator');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $nonce);
        self::assertSame(hash('sha256', 'Page'), $page);
        self::assertSame((string) $this->contentid, $root->getAttribute('data-sl-content-id'));
        return ['viewnonce' => $nonce, 'page' => ['locator' => $page]];
    }

    /** Выполняет штатный GET с реальным Boost-рендерером и отдельными глобалами запроса. */
    private function audit_get(string $script, array $parameters = []): XPath {
        global $CFG, $DB, $OUTPUT, $PAGE, $USER;

        $old = [$_GET, $_POST, $_SERVER, $PAGE, $OUTPUT];
        $PAGE = new class extends \moodle_page {
            /** Выбирает веб-рендерер темы и в консольном PHPUnit. */
            public function get_renderer($component, $subtype = null, $target = null) {
                return parent::get_renderer($component, $subtype, $target ?? RENDERER_TARGET_GENERAL);
            }
        };
        $OUTPUT = new \core\output\bootstrap_renderer();
        $_GET = ['id' => (string) $this->cmid] + $parameters;
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        try {
            require($CFG->dirroot . '/mod/smoothlingua/' . $script);
            return $this->audit_dom((string) ob_get_contents());
        } finally {
            ob_end_clean();
            [$_GET, $_POST, $_SERVER, $PAGE, $OUTPUT] = $old;
        }
    }

    /** Просит ядро выполнить callback чтения работы по координатам из настоящего GET. */
    private function audit_work_fragment(array $view, int $owner): XPath {
        global $CFG, $OUTPUT, $PAGE;

        require_once($CFG->dirroot . '/lib/external/externallib.php');
        $params = [];
        foreach ([
            'page' => $view['page']['locator'], 'viewnonce' => $view['viewnonce'],
            'ownerid' => (string) $owner, 'contentid' => (string) $this->contentid,
            'managedchoices' => '[]', 'freechoices' => '[]',
        ] as $name => $value) {
            $params[] = ['name' => $name, 'value' => $value];
        }
        $old = [$PAGE, $OUTPUT];
        $PAGE = new \moodle_page();
        $OUTPUT = new \core\output\bootstrap_renderer();
        try {
            $context = $this->assignment_cm()->context;
            $fragment = \core_external::get_fragment('mod_smoothlingua', 'work_variant', $context->id, $params);
            return $this->audit_dom($fragment['html']);
        } finally {
            [$PAGE, $OUTPUT] = $old;
        }
    }

    /** Возвращает DOM ответного HTML с заданным UTF-8 и одинаковыми правилами XPath. */
    private function audit_dom(string $html): XPath {
        $document = HTMLDocument::createFromString($html, \Dom\HTML_NO_DEFAULT_NS | LIBXML_NOERROR, 'UTF-8');
        return new XPath($document);
    }

    /** Сверяет настоящую точку навигации упражнения и визуальные уровни внутри принятого ответа. */
    private function assert_inset_written_headings(XPath $dom): void {
        $card = '//*[@data-sl-node-source="heading-answer"]';
        $heading = "$card//h6";
        $region = "$card//*[@role='region' and @aria-labelledby]";
        $response = "$region//*[contains(concat(' ', normalize-space(@class), ' '), ' smoothlingua-saved-response ')]";
        self::assertCount(1, $dom->query($heading));
        self::assertSame('Learner response', $dom->evaluate("normalize-space($heading//*[@data-sl-card-title-text])"));
        $id = $dom->evaluate("string($heading/@id)");
        self::assertNotSame('', $id);
        self::assertCount(1, $dom->query($region));
        self::assertSame($id, $dom->evaluate("string($region/@aria-labelledby)"));
        self::assertCount(1, $dom->query($response));
        $scope = $dom->query($response)->item(0);
        $headingtag = 'contains("|h1|h2|h3|h4|h5|h6|", concat("|", local-name(), "|"))';
        $headingrole = 'contains(concat(" ", normalize-space(@role), " "), " heading ")';
        self::assertCount(0, $dom->query("descendant-or-self::*[$headingtag or $headingrole]", $scope));
        self::assertCount(0, $dom->query("$card//textarea"));
        foreach (self::ANSWER_HEADINGS as $index => $expected) {
            $size = 'h' . ($index + 1);
            $line = $dom->query(".//*[contains(concat(' ', normalize-space(@class), ' '), ' $size ')]", $scope);
            self::assertCount(1, $line, $size);
            self::assertSame($expected, $line->item(0)->textContent, $size);
        }
        self::assertSame('После заголовков.', $dom->evaluate('string(.//p[.="После заголовков."])', $scope));
    }

    /** История хранит собственную структуру ответа, а TXT использует точную сохранённую пару. */
    private function assert_audit_history_and_export(int $attemptid, array $scope, int $owner, string $answer, int $format): void {
        $history = $this->audit_get('workhistory.php', ['attemptid' => (string) $attemptid]);
        $scopepath = '//*[contains(concat(" ", normalize-space(@class), " "), " sl-written-answer ")]';
        self::assertCount(1, $history->query($scopepath));
        foreach (self::ANSWER_HEADINGS as $index => $expected) {
            $path = "$scopepath//h" . ($index + 1);
            self::assertCount(1, $history->query($path));
            self::assertSame($expected, $history->evaluate("string($path)"));
        }
        $cards = $this->cards($scope, $owner);
        self::assertCount(1, $cards);
        self::assertCount(1, $cards[0]['fields']);
        $values = $cards[0]['fields'][0]['values'];
        self::assertCount(1, $values);
        self::assertSame($answer, $values[0]['textvalue']);
        self::assertSame($format, $values[0]['textformat']);
        $txt = text::render('Course', 'Lesson', $cards, $this->assignment_cm()->context);
        $lines = implode('[^\n]*\n+[^\n]*', array_map(static fn(string $line): string => preg_quote($line, '~'), self::ANSWER_HEADINGS));
        self::assertMatchesRegularExpression("~{$lines}[^\n]*\n+После заголовков\.~u", $txt);
        self::assertDoesNotMatchRegularExpression('~<[^>]+>~', $txt);
    }

    /** Проверяет разрешённое чтение урока вторым учащимся и отказ в прямом чтении чужой работы. */
    private function assert_audit_other_learner_cannot_read(int $attemptid, int $owner): void {
        [$other] = $this->assignment_users(1);
        $this->setUser($other);
        set_user_preference('htmleditor', 'textarea');
        $otherpage = $this->audit_get('view.php');
        $scope = $this->audit_view_scope($otherpage);
        $fragment = $this->audit_work_fragment($scope, $owner);
        self::assertCount(1, $fragment->query('//*[@data-sl-work-response]'));
        foreach ([$otherpage, $fragment] as $dom) {
            self::assertCount(1, $dom->query('//textarea[@data-sl-answer-editor]'));
            self::assertStringNotContainsString(self::ANSWER_HEADINGS[0], $dom->evaluate('string(//body)'));
        }
        $this->assert_fields($scope, $owner, ['Learner response' => []]);
        $this->assert_refused(
            fn() => $this->audit_get('workhistory.php', ['attemptid' => (string) $attemptid]),
            'reviewsourceunavailable',
        );
    }

    /** Переопубликованные поля читаются только у того же владельца и с совместимым типом. */
    public function test_republished_fields_follow_current_owner_and_input_kind(): void {
        $nodes = $this->publish_assignment_revision([
            ['original', 'task', null], ['keep', 'question', 'original'], ['move', 'question', 'original'],
            ['retype', 'question', 'original'], ['other', 'task', null], ['anchor', 'question', 'other'],
        ]);
        foreach (['keep', 'move', 'retype', 'anchor'] as $field) {
            $this->text($nodes[$field], $field);
        }
        $oldview = $this->prepare();
        $this->execute($this->request($oldview, $nodes['other'], [$this->answer('anchor', 'own anchor')]));
        $this->execute($this->request($oldview, $nodes['original'], [
            $this->answer('keep', 'kept historical response'), $this->answer('move', 'previous owner only'),
            $this->answer('retype', 'incompatible historical response'),
        ]));
        $current = $this->publish_assignment_revision([
            ['original', 'task', null], ['keep', 'question', 'original'], ['retype', 'multifill', 'original'],
            ['other', 'task', null], ['move', 'question', 'other'], ['anchor', 'question', 'other'],
        ], 2);
        self::assertEquals($nodes, $current);
        $this->text($current['keep'], 'New question');
        $this->text($current['retype'], 'New textarea', 'title');
        $this->text($current['move'], 'Moved question');
        $this->text($current['anchor'], 'Anchor question');

        $this->assert_refused(fn() => $this->cards($oldview, $nodes['original']), 'lessonchanged', 'viewexpired');
        $view = $this->prepare();
        $this->assert_fields($view, $current['original'], [
            'New question' => ['kept historical response'], 'New textarea' => [],
        ]);
        $this->assert_fields($view, $current['other'], ['Moved question' => [], 'Anchor question' => ['own anchor']]);
    }

    /** Промежуточные ответы становятся значениями только после итоговой сдачи, включая второй шаг после Redo. */
    public function test_step_answers_require_final_attempt_and_survive_redo(): void {
        global $DB;

        $nodes = $this->publish_assignment_revision([
            ['task', 'task', null], ['start', 'step', 'task'], ['first', 'question', 'start'],
            ['finish', 'step', 'task'], ['second', 'question', 'finish'],
        ]);
        $DB->set_field('smoothlingua_nodecontent', 'stepped', 1, ['id' => $this->placement($nodes['task'])]);
        $this->question($nodes['first'], 'First step', 'one');
        $this->question($nodes['second'], 'Second step', 'two');
        $view = $this->prepare();
        $this->assert_fields($view, $nodes['task'], ['First step' => []]);

        $first = $this->request($view, $nodes['task'], [$this->answer('first', 'one')]);
        $first = array_replace($first, ['operation' => 'check', 'stepid' => $nodes['start']]);
        $advanced = $this->execute($first);
        self::assertNull($advanced['attemptid']);
        self::assertSame((string) $nodes['finish'], $advanced['stepid']);
        $this->assert_fields($view, $nodes['task'], ['First step' => [], 'Second step' => []]);

        $last = $this->turn($first, $advanced, 'check', [$this->answer('second', 'two')]);
        $last['stepid'] = $nodes['finish'];
        $accepted = $this->execute($last);
        self::assertNotNull($accepted['attemptid']);
        $expected = ['First step' => ['one'], 'Second step' => ['two']];
        $this->assert_fields($view, $nodes['task'], $expected);
        $restart = $this->turn($last, $accepted, 'redo');
        unset($restart['stepid']);
        $this->execute($restart);
        $this->assert_fields($view, $nodes['task'], $expected);
        $this->assert_remapped_step_is_closed($nodes);
    }

    /** Поле с прежним постоянным ID не открывает шаг, появившийся после сохранения работы. */
    private function assert_remapped_step_is_closed(array $previous): void {
        global $DB;

        $nodes = $this->publish_assignment_revision([
            ['task', 'task', null], ['start', 'step', 'task'], ['first', 'question', 'start'],
            ['finish', 'step', 'task'], ['new-step', 'step', 'task'], ['second', 'question', 'new-step'],
        ], 2);
        self::assertSame($previous['second'], $nodes['second']);
        $DB->set_field('smoothlingua_nodecontent', 'stepped', 1, ['id' => $this->placement($nodes['task'])]);
        $this->question($nodes['first'], 'First step', 'one');
        $this->question($nodes['second'], 'New step', 'two');
        $this->assert_fields($this->prepare(), $nodes['task'], ['First step' => ['one']]);
    }

    /** Новый первый шаг после переиздания закрыт в завершённой работе даже для ранее сохранённого поля. */
    public function test_republished_first_step_requires_proof_in_fresh_finalized_view(): void {
        global $DB;

        $nodes = $this->publish_assignment_revision([
            ['task', 'task', null], ['start', 'step', 'task'], ['first', 'question', 'start'],
            ['finish', 'step', 'task'], ['second', 'question', 'finish'],
        ]);
        $DB->set_field('smoothlingua_nodecontent', 'stepped', 1, ['id' => $this->placement($nodes['task'])]);
        $this->question($nodes['first'], 'Original prompt', 'original answer');
        $this->question($nodes['second'], 'Prior closing prompt', 'saved answer for moved field');
        $request = $this->request($this->prepare(), $nodes['task'], [$this->answer('first', 'original answer')]);
        $request = array_replace($request, ['operation' => 'check', 'stepid' => $nodes['start']]);
        $advance = $this->execute($request);
        self::assertSame((string) $nodes['finish'], $advance['stepid']);
        $final = $this->turn($request, $advance, 'check', [$this->answer('second', 'saved answer for moved field')]);
        $final['stepid'] = $nodes['finish'];
        self::assertNotNull($this->execute($final)['attemptid']);

        $revised = $this->publish_assignment_revision([
            ['task', 'task', null], ['new-first', 'step', 'task'], ['second', 'question', 'new-first'],
            ['start', 'step', 'task'], ['first', 'question', 'start'], ['finish', 'step', 'task'],
        ], 2);
        self::assertSame($nodes['task'], $revised['task']);
        self::assertSame($nodes['second'], $revised['second']);
        $DB->set_field('smoothlingua_nodecontent', 'stepped', 1, ['id' => $this->placement($revised['task'])]);
        $this->question($revised['first'], 'Original prompt', 'original answer');
        $this->question($revised['second'], 'New first step prompt', 'saved answer for moved field');
        $DB->insert_record('smoothlingua_page', [
            'contentid' => $this->contentid, 'sourceid' => 'Later page', 'sourcekey' => hash('sha256', 'Later page'),
            'title' => 'Later page', 'sortindex' => 2,
        ]);
        $this->assert_fresh_finalized_step_scope($revised['task']);
    }

    /** Сверяет допуск видимых полей плеера и обеих областей экспорта в новом просмотре. */
    private function assert_fresh_finalized_step_scope(int $ownerid): void {
        $view = $this->prepare();
        $state = $view['page']['nodes'][0]['workstate'];
        self::assertTrue($state['finalized']);
        self::assertSame(0, $state['workversion']);
        self::assertNull($state['stepid']);

        $page = $this->render($view);
        self::assertCount(0, $page->query("//*[@data-sl-node-source='new-first' or @data-sl-node-source='second']"));
        $question = "//*[@data-sl-node-source='start']//*[@data-sl-node-source='first']";
        $history = "$question//*[@data-sl-work-history='field'][@data-sl-history-input='1']";
        self::assertCount(1, $page->query("$history/p[normalize-space()='original answer']"));
        self::assertSame(['task', 'lesson'], $this->menu_scopes($page, $ownerid));

        $expected = ['Original prompt' => ['original answer']];
        $this->assert_fields($view, $ownerid, $expected);
        $this->assert_fields($view, null, $expected);
        $this->assert_fields($this->prepare(['pageid' => 'Later page']), null, $expected);
    }

    /** Урок обходит страницы и свободные ветви в авторском порядке, а отдельный владелец учитывает локальную пару. */
    public function test_lesson_traverses_other_pages_and_checks_task_free_scope(): void {
        global $DB;

        $nodes = $this->publish_assignment_revision([
            ['outer', 'task', null, null, 'Outer'], ['block', 'variants', 'outer'],
            ['left', 'variant', 'block'], ['left-question', 'question', 'left'],
            ['right', 'variant', 'block'], ['right-question', 'question', 'right'],
            ['hidden-key', 'answerKey', 'outer'], ['never', 'task', 'hidden-key'],
            ['private', 'question', 'never'], ['passive', 'task', null, null, 'Acknowledgement'],
            ['late', 'task', null, null, 'Later'], ['late-question', 'question', 'late'],
        ]);
        $later = $DB->insert_record('smoothlingua_page', [
            'contentid' => $this->contentid, 'sourceid' => 'Later page', 'sourcekey' => hash('sha256', 'Later page'),
            'title' => 'Later page', 'sortindex' => 2,
        ]);
        foreach (['late', 'late-question'] as $source) {
            $DB->set_field('smoothlingua_nodecontent', 'pageid', $later, ['id' => $this->placement($nodes[$source])]);
        }
        foreach (['left-question', 'right-question', 'private', 'late-question'] as $source) {
            $this->text($nodes[$source], $source);
        }

        $view = $this->prepare();
        $this->assert_lesson_and_free_scope($nodes, $view);
        $this->assert_refused(fn() => $this->cards($view, $nodes['never']), 'accessdenied');
        $this->assert_refused(fn() => $this->cards($view, $nodes['late']), 'accessdenied');
        $this->assert_refused(fn() => $this->cards($view, $nodes['outer'], [$nodes['block'] => $nodes['late']]), 'accessdenied');
        $this->assert_refused(fn() => $this->cards(
            array_replace($view, ['viewnonce' => str_repeat('f', 32)]), $nodes['outer'],
        ), 'viewexpired');
    }

    /** Проверяет обе области без влияния порядка открытия страниц и экранного раскрытия. */
    private function assert_lesson_and_free_scope(array $nodes, array $view): void {
        $cards = $this->cards($view);
        self::assertSame(['Outer', 'Later'], array_column($cards, 'tasktitle'));
        self::assertSame(['Page 1', 'Later page'], array_column($cards, 'pagetitle'));
        self::assertSame(['left-question', 'right-question'], array_column($cards[0]['fields'], 'key'));
        $right = $this->cards($view, $nodes['outer'], [$nodes['block'] => $nodes['right']]);
        self::assertCount(1, $right);
        self::assertSame(['right-question'], array_column($right[0]['fields'], 'key'));
        self::assertSame([], $this->cards($view, $nodes['passive']));
        self::assertSame(['Outer', 'Later'], array_column($this->cards($this->prepare(['pageid' => 'Later page'])), 'tasktitle'));
    }

    /** Ссылки для учащегося соответствуют области карточки и пропадают при потере разрешения Moodle. */
    public function test_menu_eligibility_and_required_capability_are_live(): void {
        global $DB;

        $nodes = $this->publish_assignment_revision([
            ['eligible', 'question', null], ['acknowledge', 'task', null], ['speak', 'task', null, true],
            ['material', 'text', null],
        ]);
        $this->text($nodes['eligible'], 'Eligible prompt');
        $view = $this->prepare();
        $menu = $this->render($view);
        self::assertSame(['task', 'lesson'], $this->menu_scopes($menu, $nodes['eligible']));
        self::assertSame(['lesson'], $this->menu_scopes($menu, $nodes['acknowledge']));
        self::assertSame(['lesson'], $this->menu_scopes($menu, $nodes['speak']));
        self::assertSame([], $this->menu_scopes($menu, $nodes['material']));

        $cm = $this->assignment_cm();
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/smoothlingua:submit', CAP_PROHIBIT, $role, (int) $cm->context->id);
        $this->setUser($this->studentid);
        $this->assert_refused(fn() => $this->cards($view, $nodes['eligible']), 'accessdenied');
        self::assertSame([], $this->menu_scopes($this->render($this->prepare()), $nodes['eligible']));
        assign_capability('mod/smoothlingua:view', CAP_PROHIBIT, $role, (int) $cm->context->id);
        $this->setUser($this->studentid);
        $this->expectException(required_capability_exception::class);
        $this->cards($view, $nodes['eligible']);
    }

    /** Возможность submit в Moodle без активного зачисления не разрешает выгрузку. */
    public function test_submit_capability_without_active_enrolment_does_not_allow_export(): void {
        global $DB;

        $nodes = $this->publish_pair_of_questions();
        $view = $this->prepare();
        $cm = $this->assignment_cm();
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        role_assign($role, $this->studentid, (int) $cm->context->id);

        $manual = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['enrol' => 'manual', 'courseid' => $this->courseid], '*', MUST_EXIST);
        $manual->update_user_enrol($instance, $this->studentid, ENROL_USER_SUSPENDED);
        self::assertTrue(has_capability('mod/smoothlingua:submit', $cm->context));
        self::assertFalse(is_enrolled($cm->context, $this->studentid, 'mod/smoothlingua:submit', true));
        $this->assert_refused(fn() => $this->cards($view, $nodes['task']), 'accessdenied');
        self::assertSame([], $this->menu_scopes($this->render($this->prepare()), $nodes['task']));
    }

    /** Личная работа не подменяет сдачу выбранного состава и прохода. */
    public function test_assigned_attempts_use_exact_group_and_pass(): void {
        [$partner] = $this->assignment_users(1);
        $nodes = $this->publish_managed_questions();
        foreach (['left', 'right'] as $branch) {
            $field = $branch . '-field';
            $request = $this->request($this->prepare(), $nodes[$field], [$this->answer($field, 'personal ' . $branch)]);
            $request['freechoices'] = [['blockid' => $nodes['choice'], 'branchid' => $nodes[$branch]]];
            $this->execute($request);
        }
        [$first, $second] = $this->create_pair_assignments($nodes['choice'], $partner);
        $this->setUser($this->studentid);
        $roles = $this->roles($nodes['choice'], $this->studentid);
        $firstview = $this->managed_view($nodes['choice'], $roles[$first]);
        $owner = $this->role_field($nodes, $roles[$first]);
        $this->assert_fields($firstview, $nodes[$owner], [$owner => []]);
        $this->submit_managed($nodes, $roles[$first], 'accepted', $this->studentid);
        $secondview = $this->managed_view($nodes['choice'], $roles[$second]);
        $this->assert_fields($secondview, $nodes[$owner], [$owner => []]);
        $this->submit_managed($nodes, $roles[$second], 'other group', $this->studentid);
        $this->assert_fields($firstview, $nodes[$owner], [$owner => ['accepted']]);
        $this->assert_fields($secondview, $nodes[$owner], [$owner => ['other group']]);
        $this->assert_rotated_export($nodes, $partner, $first, $firstview);
    }

    /** Проверяет отказ по старой ссылке и отсутствие ответов от личной работы во втором проходе. */
    private function assert_rotated_export(array $nodes, int $partner, int $assignment, array $oldview): void {
        $target = $nodes['choice'];
        $this->setUser($partner);
        $peerrole = $this->roles($target, $partner)[$assignment];
        $this->submit_managed($nodes, $peerrole, 'accepted', $partner);
        $this->confirm_pass($target, $partner, $assignment, 'confirmed');
        $this->setUser($this->studentid);
        $this->confirm_pass($target, $this->studentid, $assignment, 'advanced');

        $this->assert_refused(fn() => $this->cards($oldview), 'assignmentstale', 'lessonchanged', 'viewexpired');
        $newrole = $this->roles($target, $this->studentid)[$assignment];
        self::assertSame(2, $newrole['passno']);
        $owner = $this->role_field($nodes, $newrole);
        $view = $this->managed_view($target, $newrole);
        $this->assert_fields($view, $nodes[$owner], [$owner => []]);
        $this->submit_managed($nodes, $newrole, 'pass two answer', $this->studentid);
        $this->assert_fields($view, $nodes[$owner], [$owner => ['pass two answer']]);
    }

    /** Создаёт два назначения с одинаковой проверяемой ветвью для каждого участника. */
    private function create_pair_assignments(int $target, int $partner): array {
        global $DB;

        $this->setUser($this->teacherid);
        $members = [$this->studentid, $partner];
        $groups = [$this->assignment_group($members), $this->assignment_group($members)];
        $result = $this->apply_assignment($this->assignment_command($target, 'pair', $groups, true));
        self::assertSame('saved', $result['status']);
        $bindings = array_column($result['bindings'], 'assignmentid', 'groupid');
        [$first, $second] = [$bindings[$groups[0]], $bindings[$groups[1]]];
        $roles = $DB->get_records('smoothlingua_grprole', ['assignmentid' => $first], 'roleindex ASC');
        $DB->delete_records('smoothlingua_grprole', ['assignmentid' => $second]);
        foreach ($roles as $role) {
            unset($role->id);
            $role->assignmentid = $second;
            $DB->insert_record('smoothlingua_grprole', $role);
        }
        return [$first, $second];
    }

    /** Публикует назначаемую область с отдельными владельцами в двух ветвях. */
    private function publish_managed_questions(): array {
        $nodes = $this->publish_assignment_revision([
            ['choice', 'variants', null],
            ['left', 'variant', 'choice', null, 'Left branch'], ['left-field', 'question', 'left'],
            ['right', 'variant', 'choice', null, 'Right branch'], ['right-field', 'question', 'right'],
        ]);
        foreach (['left-field', 'right-field'] as $source) {
            $this->question($nodes[$source], $source, 'accepted');
        }
        return $nodes;
    }

    /** Получает действующие роли участника через канонический источник назначения. */
    private function roles(int $target, int $userid): array {
        $cm = $this->assignment_cm($userid);
        $publication = reader::read_display_publication($cm);
        self::assertNotNull($publication);
        $state = context::resolve($cm, $publication, $userid, [$target]);
        self::assertSame('assigned', $state[$target]['state']);
        return array_column($state[$target]['assignments'], null, 'assignmentid');
    }

    /** Открывает принятую страницу с выбранным составом. */
    private function managed_view(int $target, array $role): array {
        return $this->prepare([
            'pageid' => 'Page',
            'variant' => "$target.{$role['branchnodeid']}",
            'assignment' => "$target.{$role['assignmentid']}",
        ]);
    }

    /** Возвращает исходный ID самостоятельного вопроса текущей ветви. */
    private function role_field(array $nodes, array $role): string {
        return array_search($role['branchnodeid'], $nodes, true) . '-field';
    }

    /** Сдаёт ответ в указанном составе и проходе посредством формы плеера. */
    private function submit_managed(array $nodes, array $role, string $answer, int $userid): void {
        global $DB;

        $target = $nodes['choice'];
        $source = $this->role_field($nodes, $role);
        $view = $this->managed_view($target, $role);
        $request = $this->request($view, $nodes[$source], [$this->answer($source, $answer)]);
        $result = $this->execute(array_replace($request, [
            'assignmentid' => $role['assignmentid'], 'passno' => $role['passno'],
            'managedchoices' => [[
                'blockid' => $target, 'branchid' => $role['branchnodeid'], 'viewkey' => $view['page']['viewkeys'][$target],
            ]],
        ]));
        self::assertTrue($DB->record_exists('smoothlingua_grpwork', [
            'attemptid' => $result['attemptid'], 'assignmentid' => $role['assignmentid'], 'passno' => $role['passno'],
        ]));
        self::assertSame($userid, (int) $DB->get_field('smoothlingua_attempt', 'userid', ['id' => $result['attemptid']]));
    }

    /** Подтверждает обмен участников через штатную операцию. */
    private function confirm_pass(int $target, int $userid, int $assignment, string $expected): void {
        $role = $this->roles($target, $userid)[$assignment];
        $result = cycle::confirm($this->cmid, $target, $userid, $assignment, $role['passno'], $role['confirmversion']);
        self::assertSame($expected, $result['status']);
    }

    /** Проверяет конкурирующую настоящую сдачу другого учащегося. */
    private function submit_as_other_student(int $ownerid): void {
        [$other] = $this->assignment_users(1);
        $this->setUser($other);
        $view = $this->prepare();
        $this->execute($this->request($view, $ownerid, [$this->answer('first', 'Only the other learner')]));
    }

    /** Публикует два обычных проверяемых вопроса одного владельца. */
    private function publish_pair_of_questions(): array {
        $nodes = $this->publish_assignment_revision([
            ['task', 'task', null], ['first', 'question', 'task'], ['second', 'question', 'task'],
        ]);
        $this->question($nodes['first'], 'First prompt', 'one');
        $this->question($nodes['second'], 'Second prompt', 'two');
        return $nodes;
    }

    /** Возвращает размещение стабильной ноды в текущей публикации. */
    private function placement(int $nodeid): int {
        global $DB;

        return (int) $DB->get_field(
            'smoothlingua_nodecontent', 'id', ['nodeid' => $nodeid, 'contentid' => $this->contentid], MUST_EXIST,
        );
    }

    /** Записывает один отображаемый фрагмент авторских данных. */
    private function text(int $nodeid, string $text, string $role = 'body', int $order = 0): int {
        global $DB;

        return (int) $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $this->placement($nodeid), 'sortindex' => $order, 'datatype' => 'text',
            'datarole' => $role, 'textvalue' => text_storage::encode($text), 'hint' => '',
        ]);
    }

    /** Создаёт текст проверяемого вопроса и его точный эталон. */
    private function question(int $nodeid, string $prompt, string $answer): void {
        global $DB;

        $DB->set_field('smoothlingua_nodecontent', 'checkable', 1, ['id' => $this->placement($nodeid)]);
        $DB->insert_record('smoothlingua_answerkey', [
            'dataid' => $this->text($nodeid, $prompt), 'sortindex' => 0, 'answertext' => text_storage::encode($answer),
        ]);
    }

    /** Открывает настоящий интерактивный просмотр, включая навигационные ключи. */
    private function prepare(array $route = ['pageid' => 'Page']): array {
        global $USER;

        $cm = $this->assignment_cm();
        return page_view::prepare($cm, $cm->context, (int) $USER->id, page_view::parse_request($route), openview: true);
    }

    /** Задаёт первую операцию, привязанную к подтверждённой странице. */
    private function request(array $view, int $ownerid, array $input): array {
        self::assertIsString($view['viewnonce']);
        return [
            'operation' => 'submit', 'page' => $view['page']['locator'], 'viewnonce' => $view['viewnonce'],
            'contentid' => $this->contentid, 'ownerid' => $ownerid, 'managedchoices' => [], 'freechoices' => [],
            'workversion' => 0, 'requestid' => bin2hex(random_bytes(16)), 'input' => $input,
        ];
    }

    /** Формирует следующую операцию с версией принятого действия. */
    private function turn(array $request, array $previous, string $operation, array $input = []): array {
        return array_replace($request, [
            'operation' => $operation, 'workversion' => $previous['workversion'],
            'requestid' => bin2hex(random_bytes(16)), 'input' => $input,
        ]);
    }

    /** Привязывает текст к точному исходному ID и координате вопроса. */
    private function answer(string $source, string $text): array {
        return ['nodeid' => $source, 'values' => [['inputindex' => 1, 'textvalue' => $text]]];
    }

    /** Вызывает штатную операцию и требует принятого результата. */
    private function execute(array $request): array {
        global $USER;

        $cm = $this->assignment_cm();
        $snapshot = snapshot::read($cm, $cm->context, (int) $USER->id, true);
        $result = submission::execute($snapshot, $request);
        self::assertSame('accepted', $result['state'], var_export($result, true));
        return $result;
    }

    /** Вызывает вход экспортной области, которой пользуется прямой маршрут Moodle. */
    private function cards(array $view, ?int $ownerid = null, array $free = []): array {
        global $USER;

        $cm = $this->assignment_cm();
        return page_view::prepare_export(
            $cm, $cm->context, (int) $USER->id, $view['page']['locator'], $view['viewnonce'], $ownerid, $free,
        )['cards'];
    }

    /** Сверяет полную карту ключей и фактических значений одной карточки. */
    private function assert_fields(array $view, ?int $ownerid, array $expected): void {
        $cards = $this->cards($view, $ownerid);
        self::assertCount(1, $cards);
        $values = [];
        foreach ($cards[0]['fields'] as $field) {
            $values[$field['key']] = array_column($field['values'], 'textvalue');
        }
        self::assertSame($expected, $values);
    }

    /** Требует точную причину отказа с учётом допустимых причин смены контекста. */
    private function assert_refused(callable $read, string ...$codes): void {
        try {
            $read();
            self::fail('Expected refusal: ' . implode(', ', $codes));
        } catch (moodle_exception $exception) {
            self::assertContains($exception->errorcode, $codes);
        }
    }

    /** Рендерит реальную страницу Moodle с живым допуском карточек. */
    private function render(array $view): DOMXPath {
        $document = new DOMDocument();
        $html = '<meta charset="utf-8">' . $this->render_page($view);
        self::assertTrue($document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING));
        return new DOMXPath($document);
    }

    /** Подготавливает исходный HTML для проверки серверной разметки. */
    private function render_page(array $view): string {
        global $PAGE, $USER;

        $cm = $this->assignment_cm();
        $PAGE->set_cm($cm, get_course($this->courseid));
        $PAGE->set_url('/mod/smoothlingua/view.php', ['id' => $this->cmid]);
        $renderer = $PAGE->get_renderer('core');
        $preferences = preferences::effective($this->lessonid, (int) $USER->id)
            + ['editable' => true, 'navigation' => 'contents'];
        $courseurl = new moodle_url('/course/view.php', ['id' => $this->courseid]);
        $data = lesson::export($renderer, $this->cmid, $courseurl, $view, $preferences);
        return $renderer->render_from_template('mod_smoothlingua/lesson', $data);
    }

    /** Извлекает команды только из оболочки запрошенного владельца. */
    private function menu_scopes(DOMXPath $dom, int $ownerid): array {
        $path = "//*[@id='smoothlingua-node-{$this->cmid}-$ownerid']";
        self::assertCount(1, $dom->query($path), $path);
        $scopes = [];
        foreach ($dom->query("$path//a[contains(@href, '/mod/smoothlingua/export.php?')]") as $link) {
            parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
            $scopes[] = $query['scope'];
        }
        return $scopes;
    }
}
