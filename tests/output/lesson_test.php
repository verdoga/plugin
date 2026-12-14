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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_smoothlingua\output;

use core\output\core_renderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет представление уже принятых данных урока для зачисленного учащегося.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(lesson::class)]
final class lesson_test extends \advanced_testcase {
    /** @var int ID действительного элемента SmoothLingua. */
    private int $cmid;
    /** @var int ID стабильного урока в этом курсе. */
    private int $lessonid;
    /** @var moodle_url Штатное оглавление курса. */
    private moodle_url $courseurl;
    /** @var core_renderer Рендерер темы страницы в контексте элемента. */
    private core_renderer $output;

    /** Создаёт обычный элемент курса и открывает страницу от имени учащегося. */
    protected function setUp(): void {
        parent::setUp();
        global $CFG, $DB, $PAGE;

        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['fullname' => 'Course Cedar']);
        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $course->id, 'sourceid' => 'pine', 'sourcekey' => hash('sha256', 'pine'),
        ]);
        $instance = $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $this->lessonid, 'name' => 'Activity Maple',
            'intro' => '', 'introformat' => FORMAT_HTML, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $this->cmid = (int) add_course_module((object) [
            'course' => $course->id, 'instance' => $instance, 'visible' => 1,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($course, $this->cmid, 0, null, 'smoothlingua');
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        $cm = get_fast_modinfo($course)->get_cm($this->cmid);
        $PAGE->set_cm($cm, $course);
        $PAGE->set_url('/mod/smoothlingua/view.php', ['id' => $this->cmid]);
        $PAGE->set_pagelayout('incourse');
        $this->courseurl = course_get_url($course);
        $this->output = $PAGE->get_renderer('core', null, RENDERER_TARGET_GENERAL);
    }

    /** @return array Метаданные листа; пропуски исходных позиций разрешены. */
    private function page(string $source, ?string $title, int $position, bool $required, bool $completed): array {
        return [
            'sourceid' => $source, 'locator' => hash('sha256', $source), 'title' => $title,
            'sortindex' => $position, 'required' => $required, 'completed' => $completed,
        ];
    }

    /** @return array Принятый Prepared S4, включая непрозрачные ключи текущего листа. */
    private function prepared(array $pages, array $nodes = []): array {
        $page = $pages ? $pages[0] + [
            'nodes' => $nodes, 'selectedchoices' => [], 'viewkeys' => [], 'keepkeys' => [],
            'branchkeys' => [], 'navkey' => hash('sha256', 'authorized-navigation'),
        ] : null;
        return [
            'metadata' => [
                'lessonid' => $this->lessonid, 'contentid' => 170, 'sourceid' => 'pine',
                'title' => 'Lesson Pine', 'subtitle' => 'Subtitle &#65; <&>', 'instancename' => 'Activity Maple',
            ],
            'pages' => $pages, 'page' => $page, 'managed' => null, 'failures' => [],
        ];
    }

    /** @return array Принятая нода S2 с исходным заголовком и независимым телом. */
    private function node(int $id, string $kind, string $title, array $children = []): array {
        return [
            'sourceid' => "source-$id", 'locator' => hash('sha256', "source-$id"), 'nodeid' => $id,
            'nodetype' => $kind, 'sortindex' => $id, 'speaking' => null, 'stepped' => null, 'checkable' => null,
            'speakingmode' => null, 'data' => [
                ['sortindex' => 0, 'datatype' => 'text', 'datarole' => 'title', 'hint' => null, 'value' => $title],
                ['sortindex' => 1, 'datatype' => 'text', 'datarole' => 'body', 'hint' => null, 'value' => "Body-$id"],
            ],
            'nodes' => $children, 'gaps' => [], 'widgeterror' => false, 'work' => null, 'completed' => false,
            'altcandidate' => null,
        ];
    }

    /** @return array Экспорт через единственный публичный вход представления. */
    private function export(array $prepared, bool $hide = false, bool $expand = false): array {
        return lesson::export($this->output, $this->cmid, $this->courseurl, $prepared, [
            'hidecompleted' => $hide, 'autoexpand' => $expand, 'editable' => true,
        ]);
    }

    /** Читает настоящий результат рендеринга Moodle как HTML, сохраняя Unicode и литеральные сущности. */
    private function dom(string $template, array $context): DOMXPath {
        $html = $this->output->render_from_template("mod_smoothlingua/$template", $context);
        return $this->html_dom($html);
    }

    /** @return DOMXPath Элементы страницы либо отдельного ответа действия. */
    private function html_dom(string $html): DOMXPath {
        $doc = new DOMDocument();
        self::assertTrue($doc->loadHTML('<meta charset="utf-8"><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING));
        return new DOMXPath($doc);
    }

    /** Требует ровно одного элемента: повторная оболочка тоже является дефектом. */
    private function element(DOMXPath $dom, string $path): DOMElement {
        $matches = $dom->query($path);
        self::assertNotFalse($matches);
        self::assertCount(1, $matches, $path);
        $element = $matches->item(0);
        self::assertInstanceOf(DOMElement::class, $element);
        return $element;
    }

    /** @return string XPath стабильной оболочки в текущем CM. */
    private function at(int $nodeid): string {
        return "//*[@id='smoothlingua-node-{$this->cmid}-$nodeid']";
    }

    /** @return array<string,array{string}> Литеральные подписи с различными ошибками при повторной интерпретации. */
    public static function titles(): array {
        return ['zero' => ['0'], 'entities' => ['Unit &#65; &#x41; & <tag> — Ё']];
    }

    /** Проверяет контракт проекции отдельно от шаблонов плагина и рекурсии материалов. */
    #[DataProvider('titles')]
    public function test_export_navigation_literals(string $title): void {
        $pages = [
            $this->page('current', $title, 1, false, false), $this->page('other', $title, 2, true, true),
            $this->page('empty-title', '', 6, true, false),
        ];
        $context = $this->export($this->prepared($pages));
        $navigation = $context['navigation'];
        self::assertSame(htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $context['pagetitlehtml']);
        self::assertSame('smoothlingua-lesson-' . $this->cmid, $context['rootid']);
        self::assertSame(1, $navigation['done']);
        self::assertSame(2, $navigation['total']);
        self::assertTrue($navigation['hasrequired']);
        self::assertSame([true, false, false], array_column($navigation['pages'], 'current'));
        self::assertSame([false, true, true], array_column($navigation['pages'], 'required'));
        self::assertSame([false, true, false], array_column($navigation['pages'], 'completed'));
        self::assertSame('1 of 2 practice pages completed', $navigation['progresslabel']);
        self::assertSame(get_string('lessonpage', 'mod_smoothlingua', 7), $navigation['pages'][2]['labelhtml']);
        foreach ($pages as $i => $page) {
            $url = new moodle_url('/mod/smoothlingua/view.php', ['id' => $this->cmid, 'page' => $page['locator']]);
            self::assertSame($url->out(false), $navigation['pages'][$i]['url']);
        }
    }

    /** Проверяет совпадение адресов, подписей и прогресса у основного селектора и оглавления. */
    #[DataProvider('titles')]
    public function test_native_page_and_sidebar(string $title): void {
        $pages = [$this->page('current', $title, 0, true, true), $this->page('other', $title, 2, false, false)];
        $owner = $this->node(1, 'task', 'Completed activity');
        $owner['completed'] = true;
        $context = $this->export($this->prepared($pages, [$owner]));
        // Запасной h2 поступает в готовом слоте от контроллера, как при отключённой шапке активности.
        $lessonheadingid = 'smoothlingua-lesson-title-' . $this->cmid;
        $context['lessonheadinghtml'] = $this->output->heading(
            htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 2, null, $lessonheadingid,
        );
        $page = $this->dom('lesson', $context);
        self::assertSame($title, $this->element($page, '//h2')->textContent);
        self::assertSame($lessonheadingid, $this->element($page, '//h2')->getAttribute('id'));
        $root = $this->element($page, '//*[@data-sl-lesson]');
        self::assertSame($context['rootid'], $root->getAttribute('id'));
        self::assertSame((string) $this->cmid, $root->getAttribute('data-sl-cmid'));
        self::assertSame((string) \context_module::instance($this->cmid)->id, $root->getAttribute('data-sl-contextid'));
        self::assertSame($pages[0]['locator'], $root->getAttribute('data-sl-locator'));
        self::assertSame($context['navkey'], $root->getAttribute('data-sl-nav-key'));
        self::assertSame(0.0, $page->evaluate('count(//ul[contains(concat(" ", @class, " "), " nav-pills ")])'));
        $this->element($page, '//input[@type="checkbox" and @data-sl-preference="hidecompleted"]');
        $this->element($page, '//input[@type="checkbox" and @data-sl-preference="autoexpand"]');
        $this->element($page, '//*[@data-sl-status]');
        $h3 = $this->element($page, '//h3');
        self::assertSame($title, trim($h3->textContent));
        self::assertSame('smoothlingua-page-title-' . $this->cmid, $h3->getAttribute('id'));
        self::assertSame('-1', $h3->getAttribute('tabindex'));
        self::assertStringContainsString('Subtitle &#65; <&>', $root->textContent);
        $form = $this->element($page, '//form[select[@name="jump"]]');
        self::assertStringEndsWith('/course/jumpto.php', $form->getAttribute('action'));
        self::assertSame('post', strtolower($form->getAttribute('method')));
        $select = $this->element($page, '//select');
        $this->element($page, "//label[@for='{$select->getAttribute('id')}']");
        $this->element($page, '//form/input[@type="submit" and @value="Go" and not(ancestor::noscript)]');
        $this->element($page, '//form/input[@type="hidden" and @name="sesskey"]');
        self::assertSame($title . ' (Completed)', $this->element($page, '//option[@selected]')->textContent);
        self::assertSame($title, $this->element($page, '//option[not(@selected)]')->textContent);
        $sidebar = $this->dom('lesson_navigation', $context['navigation']);
        self::assertSame(0.0, $sidebar->evaluate('count(//select)'));
        foreach ($pages as $index => $item) {
            $href = new moodle_url('/mod/smoothlingua/view.php', ['id' => $this->cmid, 'page' => $item['locator']]);
            $link = $this->element($sidebar, "//a[@href='{$href->out(false)}']");
            self::assertStringContainsString($title, $link->textContent);
            self::assertSame($index === 0, $link->getAttribute('aria-current') === 'page');
            $opt = $this->element($page, '//option[' . ($index + 1) . ']');
            self::assertSame($href->out_as_local_url(false), $opt->getAttribute('value'));
        }
        $courselink = "//a[@href='{$this->courseurl->out(false)}' and normalize-space(.)='Go to contents']";
        foreach (['data-sl-page-select' => $page, 'data-sl-nav' => $sidebar] as $region => $dom) {
            self::assertStringContainsString('1 of 1 practice pages completed', $dom->evaluate('string(//body)'));
            $this->element($dom, "//*[@$region]" . $courselink . '[not(ancestor-or-self::*[@hidden])]');
        }
        $this->element($page, '//*[@data-sl-exit and @hidden]' . $courselink);
    }

    /** Проверяет источники подписи структурного заголовка и его уровень внутри шага. */
    public function test_structural_heading_labels_and_levels(): void {
        $missing = $this->node(10, 'heading', '');
        $missing['data'] = [];
        $title = 'Unit &#65; & <b>One</b>';
        $authored = $this->node(11, 'heading', $title);
        $legacy = $this->node(12, 'heading', '');
        $legacy['data'] = [array_replace($legacy['data'][1], ['value' => '0'])];
        $nested = $this->node(13, 'heading', '');
        $nested['data'] = [];
        $step = $this->node(14, 'step', 'Step one', [$nested]);
        $exercise = $this->node(15, 'task', 'Exercise', [$step]);
        $exercise['stepped'] = true;
        $prepared = $this->prepared([$this->page('practice', 'Practice', 0, true, false)], [
            $missing, $authored, $legacy, $exercise,
        ]);
        $dom = $this->dom('lesson', $this->export($prepared, expand: true));
        foreach ([10 => 'Heading', 11 => $title, 12 => '0'] as $id => $expected) {
            self::assertSame($expected, trim($this->element($dom, $this->at($id) . '//h4')->textContent));
        }
        self::assertSame('Heading', trim($this->element($dom, $this->at(13) . '//h6')->textContent));
    }

    /** Чистая теория, пустой лист и урок без страниц имеют разные наблюдаемые состояния. */
    public function test_empty_and_optional_progress(): void {
        $theory = $this->page('theory', 'Theory only', 2, false, false);
        $prepared = $this->prepared([$theory]);
        $context = $this->export($prepared, true);
        self::assertFalse($context['navigation']['hasrequired']);
        self::assertSame(0, $context['navigation']['total']);
        $dom = $this->dom('lesson', $context);
        self::assertStringContainsString(get_string('lessonemptypage', 'mod_smoothlingua'), $dom->evaluate('string(//body)'));
        self::assertStringNotContainsString('practice pages completed', $dom->evaluate('string(//body)'));
        $dom = $this->dom('lesson', $this->export($this->prepared([])));
        self::assertStringContainsString(get_string('lessonemptypages', 'mod_smoothlingua'), $dom->evaluate('string(//body)'));
        self::assertSame(0.0, $dom->evaluate('count(//select)'));
    }

    /** Проверяет уровень и штатную связь кнопки раскрытия с её единственной панелью. */
    private function assert_disclosure(DOMXPath $dom, int $id, int $level, bool $expanded): void {
        $panelid = "smoothlingua-node-{$this->cmid}-$id-panel";
        $button = $this->element($dom, $this->at($id) . "//h{$level}//button[@type='button' and @data-sl-disclosure"
            . " and @aria-controls='$panelid']");
        self::assertSame($expanded ? 'true' : 'false', $button->getAttribute('aria-expanded'));
        $panel = $this->element($dom, "//*[@id='{$button->getAttribute('aria-controls')}']");
        self::assertSame(!$expanded, $panel->hasAttribute('hidden'));
    }

    /** @return array Подтверждённое состояние владельца, с независимо применимыми проверками. */
    private function work(bool $completed, ?string $peer, ?string $teacher): array {
        return [
            'status' => [
                'completed' => $completed, 'peerreview' => $peer, 'teacherreview' => $teacher,
                'peerreviewurl' => null, 'teacherreviewurl' => null,
            ],
            'result' => null, 'inputkind' => null, 'values' => [], 'historical' => false, 'historicalwork' => null,
        ];
    }

    /** Сверяет заголовки, шаги, область владельца, две независимые проверки и штатные карточки. */
    public function test_tree_disclosures_and_ownership(): void {
        $question = $this->node(31, 'question', 'Question inside task');
        $first = $this->node(21, 'step', 'Step one', [
            $this->node(23, 'instruction', 'Instruction'), $this->node(24, 'example', 'Example'),
            $question, $this->node(32, 'answerKey', 'Answers'),
        ]);
        $task = $this->node(20, 'task', 'Exercise &#65;', [$first, $this->node(35, 'step', 'Step two')]);
        $task['stepped'] = true;
        $task['work'] = $this->work(false, 'pending', 'reviewed');
        $task['work']['status']['teacherreviewurl'] = new moodle_url('/course/view.php', ['id' => 702]);
        $standalone = $this->node(40, 'question', 'Independent question');
        $standalone['completed'] = true;
        $standalone['work'] = $this->work(true, null, null);
        $nodes = [$this->node(10, 'note', 'Note'), $task, $standalone];
        $prepared = $this->prepared([$this->page('exercise', 'Practice', 0, true, false)], $nodes);
        $dom = $this->dom('lesson', $this->export($prepared));
        $this->assert_disclosure($dom, 10, 5, true);
        $this->assert_disclosure($dom, 20, 4, false);
        $this->assert_disclosure($dom, 21, 5, true);
        $this->assert_disclosure($dom, 23, 5, true);
        $this->assert_disclosure($dom, 24, 5, true);
        $this->assert_disclosure($dom, 32, 5, false);
        $this->assert_disclosure($dom, 35, 5, false);
        $this->assert_disclosure($dom, 40, 4, false);
        $owner = $this->element($dom, $this->at(20));
        self::assertSame('exercise', $owner->getAttribute('data-sl-entry'));
        self::assertSame('false', $owner->getAttribute('data-sl-completed'));
        self::assertSame(2.0, $dom->evaluate('count(//*[@data-sl-entry="exercise"])'));
        self::assertSame(2.0, $dom->evaluate('count(//input[@type="text"])'));
        self::assertSame(0.0, $dom->evaluate('count(' . $this->at(20) . '//form)'));
        self::assertSame(0.0, $dom->evaluate('count(' . $this->at(20) . '//pre/span)'));
        $this->element($dom, $this->at(31) . '//h6');
        $this->element($dom, $this->at(31) . '//input[@type="text"]');
        $this->element($dom, $this->at(40) . '//input[@type="text"]');
        self::assertStringContainsString('Exercise &#65;', $owner->textContent);
        self::assertSame(1, substr_count($owner->textContent, 'Peer review pending'));
        self::assertSame(1, substr_count($owner->textContent, 'Teacher review completed'));
        $teacherlink = $this->element(
            $dom,
            $this->at(20) . "//a[@href='{$task['work']['status']['teacherreviewurl']->out(false)}']"
        );
        self::assertSame('View teacher review', $dom->evaluate('normalize-space(.)', $teacherlink));
        self::assertSame(0.0, $dom->evaluate('count(' . $this->at(20) . '//a[contains(., "Peer review pending")])'));
        $independent = $this->element($dom, $this->at(40));
        self::assertSame('true', $independent->getAttribute('data-sl-completed'));
        self::assertSame(1, substr_count($independent->textContent, 'Completed'));
        self::assertStringNotContainsString('review', $independent->textContent);
        self::assertSame(0.0, $dom->evaluate('count(' . $this->at(40) . '//a[contains(@href, "card.php")])'));
        $expanded = $this->dom('lesson', $this->export($prepared, expand: true));
        $this->assert_disclosure($expanded, 20, 4, true);
        $this->assert_disclosure($expanded, 35, 5, true);
        $this->assert_disclosure($expanded, 32, 5, false);
    }

    /** Меню остаётся в заголовке и получает точные координаты при полной выдаче и замене карточки. */
    public function test_export_menu_uses_native_controls_and_current_view(): void {
        $field = $this->node(31, 'question', 'Поле');
        $owner = $this->node(20, 'task', 'Ответ &amp; <em>текст</em>', [$field]) + [
            'exportanswers' => true, 'exportfree' => [100 => 120],
        ];
        $confirm = $this->node(40, 'task', 'Подтверждение') + ['exportanswers' => false, 'exportfree' => []];
        $passive = $this->node(50, 'note', 'Соседний материал');
        $prepared = $this->prepared([$this->page('exports', null, 2, true, false)], [$owner, $confirm, $passive]);
        $prepared['page'] += ['exportlesson' => true, 'viewnonce' => str_repeat('a', 32)];
        $page = $prepared['page'];
        $common = ['id' => (string) $this->cmid, 'page' => $page['locator'], 'viewnonce' => $page['viewnonce']];
        $task = ['scope' => 'task', 'ownerid' => '20', 'free' => '100.120'];

        $dom = $this->dom('lesson', $this->export($prepared));
        $this->assert_disclosure($dom, 20, 4, false);
        $this->assert_export_menu($dom, 20, $common, $task);
        $this->assert_export_menu($dom, 40, $common);
        $links = $dom->query($this->at(31) . '//a[contains(@href, "export.php")]'
            . ' | ' . $this->at(50) . '//a[contains(@href, "export.php")]');
        self::assertCount(0, $links);

        $page['viewnonce'] = str_repeat('b', 32);
        $page['nodes'][0]['exportfree'] = [100 => 121];
        $common['viewnonce'] = $page['viewnonce'];
        $task['free'] = '100.121';
        $action = lesson::export_action($this->output, $this->cmid, $page, $prepared['pages'], 20, null);
        self::assertNotNull($action);
        $replacement = $this->html_dom($action['cardhtml']);
        $this->assert_disclosure($replacement, 20, 4, true);
        $this->assert_export_menu($replacement, 20, $common, $task);
    }

    /** Сверяет нативные связи ARIA, порядок подписей и точный набор разрешённых параметров. */
    private function assert_export_menu(DOMXPath $dom, int $ownerid, array $common, ?array $task = null): void {
        $owner = "smoothlingua-node-{$this->cmid}-$ownerid";
        $base = "action-menu-$owner-actions";
        $header = $this->at($ownerid) . '//*[contains(concat(" ", normalize-space(@class), " "), " card-header ")]';
        $this->element($dom, $header . "//*[@id='$base']");
        $triggerid = "action-menu-toggle-$owner-actions";
        $trigger = $this->element($dom, "//*[@id='$base-menubar']//*[@id='$triggerid']");
        self::assertSame("$owner-title", $trigger->getAttribute('aria-describedby'));
        self::assertSame("$base-menu", $trigger->getAttribute('aria-controls'));
        self::assertStringContainsString('Actions', $trigger->textContent);
        $this->element($dom, "//*[@id='$owner-title']");
        $menu = $this->element($dom, "//*[@id='$base-menu' and @aria-labelledby='$triggerid']");
        $links = $dom->query('.//a', $menu);
        $routes = $task === null ? [] : ['Export task answers' => $common + $task];
        $routes['Export lesson answers'] = $common + ['scope' => 'lesson'];
        self::assertCount(count($routes), $links);
        foreach ($links as $link) {
            $label = $dom->evaluate('normalize-space(.)', $link);
            self::assertSame(array_key_first($routes), $label);
            $expected = array_shift($routes);
            self::assertFalse($link->hasAttribute('target'));
            self::assertFalse($link->hasAttribute('download'));
            $url = parse_url($link->getAttribute('href'));
            self::assertStringEndsWith('/mod/smoothlingua/export.php', $url['path']);
            parse_str($url['query'], $params);
            ksort($expected);
            ksort($params);
            self::assertSame($expected, $params);
        }
    }

    /** Карточки без разрешённого экспорта не получают пустого меню или ссылок на маршрут. */
    public function test_export_menu_is_absent_without_scope_flags(): void {
        $owner = $this->node(30, 'question', 'Пробная карточка') + ['exportanswers' => false, 'exportfree' => []];
        $prepared = $this->prepared([$this->page('practice', 'Практика', 0, true, false)], [$owner]);
        $prepared['page'] += ['exportlesson' => false, 'viewnonce' => str_repeat('a', 32)];
        $dom = $this->dom('lesson', $this->export($prepared, expand: true));
        $this->assert_disclosure($dom, 30, 4, true);
        $ownerpath = $this->at(30);
        self::assertCount(0, $dom->query($ownerpath . '//*[starts-with(@id, "action-menu-")]'));
        self::assertCount(0, $dom->query($ownerpath . '//a[contains(@href, "export.php")]'));
    }

    /** Метки для TXT совпадают с литеральными метками плеера, включая авторский ноль. */
    public function test_shared_export_titles_preserve_authored_labels_and_fallbacks(): void {
        $page = $this->page('no-title', null, 2, true, false);
        self::assertSame('Page 3', lesson::page_title($page));
        $page['title'] = '0';
        self::assertSame('0', lesson::page_title($page));

        $owner = $this->node(20, 'question', '');
        self::assertSame('Exercise 21', lesson::task_title($owner));
        $owner['data'][0]['value'] = 'Название <em> &amp;';
        self::assertSame('Название <em> &amp;', lesson::task_title($owner));

        $metadata = ['title' => '0', 'instancename' => 'Имя элемента'];
        self::assertSame('0', lesson::lesson_title($metadata));
        $metadata['title'] = '';
        self::assertSame('Имя элемента', lesson::lesson_title($metadata));
        $metadata['instancename'] = '';
        self::assertSame(get_string('modulename', 'mod_smoothlingua'), lesson::lesson_title($metadata));
    }

    /** Только доказанные переходы принадлежат конкретной строке speaking. */
    public function test_speaking_rows_keep_their_own_links(): void {
        $task = $this->node(8, 'task', 'Conversations');
        $task['speaking'] = true;
        $task['speakingmode'] = 'pair';
        $task['speakingstate'] = 'ready';
        $chat = new moodle_url('/message/index.php', ['id' => 42]);
        $task['speakingrows'] = [
            ['label' => 'Team &#65;', 'role' => 'Reader & <listener>', 'submitted' => true,
                'links' => [['kind' => 'chat', 'url' => $chat]]],
            ['label' => 'Team B', 'role' => 'Speaker', 'submitted' => false, 'links' => []],
        ];
        $prepared = $this->prepared([$this->page('p', 'Speaking', 0, true, false)], [$task]);
        $context = $this->export($prepared);
        $rows = $context['nodes'][0]['speakingrows'];
        self::assertCount(2, $rows);
        self::assertNotSame($rows[0]['submissionlabel'], $rows[1]['submissionlabel']);
        self::assertNotSame('', $rows[0]['submissionlabel']);
        self::assertNotSame('', $rows[1]['submissionlabel']);
        self::assertCount(1, $rows[0]['links']);
        self::assertSame([], $rows[1]['links']);
        $dom = $this->dom('lesson', $context);
        $owner = $this->element($dom, $this->at(8));
        self::assertStringContainsString('Reader & <listener>', $owner->textContent);
        self::assertStringContainsString('Team B', $owner->textContent);
        $link = $this->element($dom, $this->at(8) . "//a[@href='{$chat->out(false)}']");
        self::assertStringContainsString('Show in chat: Team &#65;', $link->textContent);
        self::assertSame(1.0, $dom->evaluate('count(.//a[@href])', $owner));
    }

    /** Проверяет поля вложенного упражнения при реальной композиции шаблонов P, M и W. */
    public function test_inline_and_choice_hints_in_owner(): void {
        $inline = $this->node(62, 'multifill', 'Inline fields');
        $inline['checkable'] = true;
        $inline['data'][1]['value'] = 'Say _____ then _____.';
        $inline['gaps'] = [
            ['sortindex' => 1, 'inputindex' => 1, 'byteoffset' => 4],
            ['sortindex' => 1, 'inputindex' => 2, 'byteoffset' => 15],
        ];
        $choice = $this->node(63, 'singleChoice', 'Pick one');
        $choice['data'][1] = ['sortindex' => 1, 'datatype' => 'collection', 'datarole' => 'options', 'hint' => null, 'value' => [
            ['sortindex' => 0, 'datatype' => 'text', 'datarole' => 'option', 'hint' => 'First hint', 'value' => 'Alpha'],
            ['sortindex' => 1, 'datatype' => 'text', 'datarole' => 'option', 'hint' => 'Second hint', 'value' => 'Beta'],
        ]];
        $task = $this->node(60, 'task', 'Practice', [$inline, $choice]);
        $dom = $this->dom('lesson', $this->export($this->prepared([$this->page('p', 'P', 0, true, false)], [$task])));
        $fields = $dom->query($this->at(62) . '//input[@type="text"]');
        self::assertCount(2, $fields);
        foreach ($fields as $field) {
            foreach (['aria-label', 'aria-labelledby', 'aria-describedby', 'title', 'placeholder'] as $label) {
                self::assertFalse($field->hasAttribute($label), $label);
            }
            self::assertSame(0.0, $dom->evaluate("count(//label[@for='{$field->getAttribute('id')}'])"));
            self::assertSame(0.0, $dom->evaluate('count(ancestor::label)', $field));
        }
        $group = $this->element($dom, $this->at(63) . '//fieldset[legend]');
        self::assertSame(2.0, $dom->evaluate('count(.//input[@type="radio"])', $group));
        foreach (['First hint', 'Second hint'] as $hint) {
            self::assertSame(1, substr_count($group->textContent, $hint));
        }
        self::assertLessThan(strpos($group->textContent, 'Second hint'), strpos($group->textContent, 'First hint'));
        self::assertSame(1.0, $dom->evaluate('count(//*[@data-sl-entry="exercise"])'));
    }

    /** Сохраняет разные авторские адреса полей и точное имя кнопки работы в DOM. */
    public function test_answer_addresses_and_action_name_are_literal(): void {
        $sources = [61 => 'Field &#65;', 62 => 'Field A', 63 => 'Поле "Б" & <tag>', 64 => '0'];
        $widgets = [];
        foreach ($sources as $id => $source) {
            $widget = $this->node($id, 'question', 'Field');
            $widget['sourceid'] = $source;
            $widgets[] = $widget;
        }
        $title = 'Title &#65; "Б" & <tag>';
        $task = $this->node(60, 'task', $title, $widgets);
        $task['workstate'] = ['workversion' => 'current', 'actions' => ['submit']];
        $prepared = $this->prepared([$this->page('p', 'P', 0, true, false)], [$task]);
        $dom = $this->dom('lesson', $this->export($prepared));
        foreach ($sources as $id => $source) {
            self::assertSame($source, $this->element($dom, $this->at($id))->getAttribute('data-sl-node-source'));
        }
        $button = $this->element($dom, $this->at(60) . '//button[@data-sl-work-action="submit"]');
        self::assertSame(get_string('playerworkactionname', 'mod_smoothlingua', (object) [
            'action' => get_string('playerdone', 'mod_smoothlingua'), 'title' => $title,
        ]), $button->getAttribute('aria-label'));
    }

    /** @return array<string,array{bool,bool}> Все комбинации двух независимых подтверждений. */
    public static function completions(): array {
        return [
            'neither' => [false, false], 'second' => [false, true],
            'first' => [true, false], 'both' => [true, true],
        ];
    }

    /** Фильтр следует следующему упражнению, изолирует хвост и не меняет раскрытие карточек. */
    #[DataProvider('completions')]
    public function test_ordered_theory_filter(bool $firstdone, bool $seconddone): void {
        $first = $this->node(2, 'task', 'First');
        $first['completed'] = $firstdone;
        $second = $this->node(4, 'task', 'Second');
        $second['completed'] = $seconddone;
        $nodes = [$this->node(1, 'note', 'Before A'), $first, $this->node(3, 'note', 'Before B'),
            $second, $this->node(5, 'note', 'Tail')];
        $prepared = $this->prepared([$this->page('p', 'P', 0, true, $firstdone && $seconddone)], $nodes);
        $context = $this->export($prepared, true);
        $expected = [$firstdone, $firstdone, $seconddone, $seconddone, true];
        self::assertSame($expected, array_column($context['nodes'], 'filtered'));
        self::assertSame($firstdone && $seconddone, $context['showfilterempty']);
        $dom = $this->dom('lesson', $context);
        foreach ($expected as $index => $hidden) {
            self::assertSame($hidden, $this->element($dom, $this->at($index + 1))->hasAttribute('hidden'));
        }
        $this->assert_disclosure($dom, 2, 4, false);
        $this->assert_disclosure($dom, 1, 5, true);
        self::assertSame(array_fill(0, 5, false), array_column($this->export($prepared)['nodes'], 'filtered'));
        $theoryonly = $this->prepared([$this->page('t', 'Theory', 0, false, false)], [$nodes[0], $nodes[2]]);
        $theorycontext = $this->export($theoryonly, true);
        self::assertSame([false, false], array_column($theorycontext['nodes'], 'filtered'));
        self::assertFalse($theorycontext['showfilterempty']);
    }

    /** @return array Принятая область managed с общей частью и только текущей выдаваемой ветвью. */
    private function managed_page(bool $granted): array {
        $common = $this->node(11, 'heading', 'Target common');
        $inside = $this->node(21, 'task', 'Accepted exercise');
        $inside['completed'] = true;
        $branch = $this->node(20, 'variant', 'Chosen', [
            $this->node(19, 'heading', 'Branch preface'), $inside, $this->node(22, 'heading', 'Branch tail'),
        ]);
        $block = $this->node(10, 'variants', 'Choose scope', $granted ? [$common, $branch] : [$common]);
        $block += [
            'variantmode' => 'managed', 'assignmentstate' => $granted ? 'assigned' : 'waiting',
            'choices' => $granted ? [['nodeid' => 20, 'title' => 'Chosen'], ['nodeid' => 30, 'title' => 'Alternative']] : [],
            'selectedbranch' => $granted ? 20 : null,
        ];
        $prepared = $this->prepared([$this->page('managed-page', 'Practice', 0, true, false)], [
            $this->node(7, 'note', 'Outside preface'), $block, $this->node(40, 'task', 'Outside exercise'),
        ]);
        $page = &$prepared['page'];
        $page['selectedchoices'] = $granted ? [10 => 20] : [];
        $page['viewkeys'] = $granted ? [10 => hash('sha256', 'confirmed-personal-scope')] : [];
        $page['keepkeys'] = [10 => hash('sha256', 'same-outside-content')];
        $page['branchkeys'] = $granted ? [10 => hash('sha256', 'branch-20-in-this-scope')] : [];
        return $prepared;
    }

    /** @return array Безопасный итог: ключи, CM и локатор согласованы с тем же Prepared. */
    private function fragment(array $prepared, string $outcome, bool $navchanged = false): array {
        $page = $prepared['page'];
        $selected = $outcome === 'selected';
        $params = ['id' => $this->cmid, 'page' => $page['locator']];
        if ($selected) {
            $params['variant'] = '10.20';
        }
        $prepared['managed'] = [
            'outcome' => $outcome, 'page' => $page['locator'], 'block' => 10, 'branch' => $selected ? 20 : null,
            'canonicalurl' => new moodle_url('/mod/smoothlingua/view.php', $params),
            'selectedchoices' => $selected ? $page['selectedchoices'] : [],
            'keepkeys' => $outcome === 'refresh' ? [] : $page['keepkeys'],
            'navkey' => $outcome === 'refresh' ? null : $page['navkey'],
            'branchkey' => $selected ? $page['branchkeys'][10] : null, 'navchanged' => $navchanged,
            'reason' => $selected ? null : ($outcome === 'denied' ? 'lessonvariantunavailable' : 'lessonchanged'),
        ];
        return $prepared;
    }

    /** @return array Два состава одной ветви, другой состав и свободный выбор внутри текущей ветви. */
    private function assignment_page(): array {
        $prepared = $this->managed_page(true);
        $page = &$prepared['page'];
        $page['selectedchoices'] += [50 => 51, 24 => 25];
        $page['assignmentchoices'] = [10 => 80, 50 => 90];
        $page['viewnonce'] = hash('sha256', 'confirmed-composition');
        $inner = $this->node(24, 'variants', 'Free choice', [
            $this->node(25, 'variant', 'First option'), $this->node(26, 'variant', 'Second option'),
        ]) + [
            'variantmode' => 'free', 'assignmentstate' => 'free', 'selectedbranch' => 25,
            'choices' => [['nodeid' => 25, 'title' => 'First option'], ['nodeid' => 26, 'title' => 'Second option']],
        ];
        $block = &$page['nodes'][1];
        $block['nodes'][1]['nodes'][] = $inner;
        $block['materialassignment'] = 80;
        $block['materialmarker'] = hash('sha256', 'branch-material');
        foreach ([80 => 20, 81 => 20, 82 => 30] as $assignment => $branch) {
            $block['assignmentrows'][] = [
                'targetnodeid' => 10, 'assignmentid' => $assignment, 'branchnodeid' => $branch,
                'passno' => 1, 'passcount' => 2, 'groupname' => "Group $assignment", 'members' => [],
                'roleindex' => 1, 'complete' => false, 'swapstate' => 'waiting_completion',
            ];
        }
        return $prepared;
    }

    /** Согласует назначение со своей ветвью в GET, сохраняя соседний выбор. */
    public function test_assignment_links_use_each_groups_branch(): void {
        $dom = $this->dom('lesson', $this->export($this->assignment_page()));
        foreach ([80 => 20, 81 => 20, 82 => 30] as $id => $branch) {
            $link = $this->element($dom, "//a[@data-sl-assignment-id='$id']");
            $url = new moodle_url($link->getAttribute('href'));
            self::assertSame("10.$branch,50.51", $url->get_param('variant'));
            self::assertSame("10.$id,50.90", $url->get_param('assignment'));
        }
    }

    /** Форма показа относится только к выбранному составу и не переходит во вложенные панели. */
    public function test_nested_free_panels_have_own_role_without_assignment_form(): void {
        $prepared = $this->assignment_page();
        $fragment = $this->fragment($prepared, 'selected');
        foreach (['lesson' => $prepared, 'lesson_managed_fragment' => $fragment] as $template => $model) {
            $dom = $this->dom($template, $this->export($model));
            $link = $this->element($dom, '//a[@data-sl-assignment-id="80" and @aria-current="true"]');
            $panel = $this->element($dom, "//*[@id='{$link->getAttribute('aria-controls')}' and @role='region']");
            self::assertSame('0', $panel->getAttribute('tabindex'));
            self::assertSame($link->getAttribute('id'), $panel->getAttribute('aria-labelledby'));
            $this->element($dom, "//*[@id='{$panel->getAttribute('id')}']/form[@data-sl-material-view]");
            self::assertSame(1.0, $dom->evaluate('count(//form[@data-sl-material-view])'));
            foreach ([25, 26] as $branch) {
                $tab = $this->element($dom, "//button[@data-sl-tab and @data-sl-branch='$branch']");
                $free = $this->element($dom, "//*[@id='{$tab->getAttribute('aria-controls')}' and @role='tabpanel']");
                self::assertSame('0', $free->getAttribute('tabindex'));
                self::assertSame($tab->getAttribute('id'), $free->getAttribute('aria-labelledby'));
            }
            $inactive = $this->element($dom, '//*[@data-sl-variant-panel and @data-sl-branch="30" and @hidden]');
            self::assertFalse($inactive->hasAttribute('aria-labelledby'));
        }
    }

    /** Соседняя невыполненная задача не делает видимым хвост выбранной завершённой ветви. */
    public function test_filter_selected_and_undetermined_scope(): void {
        $selected = $this->managed_page(true);
        // Пустая общая часть изолирует зависимость первой теории от выбранной ветви.
        $inside = $selected['page']['nodes'][1]['nodes'][1];
        $inside['nodes'][0] = $this->node(19, 'note', 'Branch preface');
        $inside['nodes'][2] = $this->node(22, 'note', 'Branch tail');
        $selected['page']['nodes'][1]['nodes'] = [$inside];
        $context = $this->export($selected, true);
        self::assertSame([true, false, false], array_column($context['nodes'], 'filtered'));
        $panels = $context['nodes'][1]['variant']['panels'];
        $chosen = array_values(array_filter($panels, static fn(array $panel): bool => $panel['selected']));
        self::assertCount(1, $chosen);
        self::assertSame([true, true, true], array_column($chosen[0]['children'], 'filtered'));
        $block = $this->node(10, 'variants', 'Open choice', [
            $this->node(20, 'variant', 'A', [$this->node(21, 'task', 'A exercise')]),
            $this->node(30, 'variant', 'B', [$this->node(31, 'note', 'B theory')]),
        ]) + [
            'variantmode' => 'free', 'assignmentstate' => 'free', 'selectedbranch' => null,
            'choices' => [['nodeid' => 20, 'title' => 'A'], ['nodeid' => 30, 'title' => 'B']],
        ];
        $unselected = $this->prepared([$this->page('free', 'Free choice', 0, true, false)], [
            $this->node(7, 'note', 'Shared preface'), $block,
        ]);
        $free = $this->export($unselected, true);
        self::assertSame([false, false], array_column($free['nodes'], 'filtered'));
        $dom = $this->dom('lesson', $free);
        self::assertSame(2.0, $dom->evaluate('count(//*[@data-sl-variant-panel and @hidden])'));
        self::assertFalse($this->element($dom, $this->at(31))->hasAttribute('hidden'));
    }

    /** @return array<string,array{bool}> Независимая совместимость навигации и области выбора. */
    public static function navigation_changes(): array {
        return ['unchanged' => [false], 'changed' => [true]];
    }

    /** Сверяет один и тот же подграф SSR и Fragment, включая фактический HTML ссылок, вкладок и слотов. */
    #[DataProvider('navigation_changes')]
    public function test_selected_fragment_uses_same_target(bool $navchanged): void {
        $prepared = $this->managed_page(true);
        $ssr = $this->export($prepared);
        $context = $this->export($this->fragment($prepared, 'selected', $navchanged));
        self::assertSame($ssr['nodes'][1]['variant'], $context['target']);
        self::assertSame($prepared['page']['branchkeys'][10], $context['branchkey']);
        self::assertSame($prepared['page']['navkey'], $context['navkey']);
        $dom = $this->dom('lesson_managed_fragment', $context);
        $envelope = $this->element($dom, '//*[@data-sl-fragment]');
        self::assertSame('selected', $envelope->getAttribute('data-sl-outcome'));
        self::assertSame('10', $envelope->getAttribute('data-sl-block'));
        self::assertSame('20', $envelope->getAttribute('data-sl-branch'));
        self::assertSame($prepared['page']['locator'], $envelope->getAttribute('data-sl-page'));
        self::assertSame($prepared['page']['branchkeys'][10], $envelope->getAttribute('data-sl-branch-key'));
        self::assertSame($prepared['page']['navkey'], $envelope->getAttribute('data-sl-nav-key'));
        $keepkeys = json_decode($envelope->getAttribute('data-sl-keep-keys'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($prepared['page']['keepkeys'], $keepkeys);
        $target = $this->element($dom, '//*[@data-sl-fragment-target]');
        self::assertStringContainsString('Accepted exercise', $target->textContent);
        self::assertStringContainsString('Target common', $target->textContent);
        self::assertStringNotContainsString('Outside', $envelope->textContent);
        $tab = $this->element($dom, '//a[@data-sl-tab and @data-sl-branch="20"]');
        $this->element($dom, "//*[@id='{$tab->getAttribute('aria-controls')}' and @aria-labelledby='{$tab->getAttribute('id')}']");
        $other = $this->element($dom, '//a[@data-sl-tab and @data-sl-branch="30"]');
        $url = new moodle_url($other->getAttribute('href'));
        self::assertSame((string) $this->cmid, (string) $url->get_param('id'));
        self::assertSame($prepared['page']['locator'], $url->get_param('page'));
        self::assertSame('10.30', $url->get_param('variant'));
        foreach (['select', 'nav'] as $slot) {
            self::assertSame((float) $navchanged, $dom->evaluate("count(//*[@data-sl-fragment-$slot])"));
        }
        if ($navchanged) {
            self::assertSame($ssr['navigation'], $context['navigation']);
            $this->element($dom, '//*[@data-sl-fragment-select]//form[select[@name="jump"]]');
            $this->element($dom, '//*[@data-sl-fragment-nav]//a[@aria-current="page"]');
        }
    }

    /** За пределами цели уже принятое действие не должно даже материализовать свой Moodle URL. */
    public function test_fragment_does_not_format_sibling_action(): void {
        $unused = $this->getMockBuilder(\core\url::class)
            ->setConstructorArgs(['/message/index.php', ['id' => 43]])
            ->onlyMethods(['out'])
            ->getMock();
        $unused->expects($this->never())->method('out');
        foreach (['selected', 'denied', 'refresh'] as $outcome) {
            $prepared = $this->managed_page($outcome === 'selected');
            $other = &$prepared['page']['nodes'][2];
            $other['speaking'] = true;
            $other['speakingmode'] = 'pair';
            $other['speakingstate'] = 'ready';
            $other['speakingrows'] = [[
                'label' => 'Other team', 'role' => 'Reader', 'submitted' => false,
                'links' => [['kind' => 'chat', 'url' => $unused]],
            ]];
            unset($other);
            $result = $this->export($this->fragment($prepared, $outcome));
            self::assertSame($outcome, $result['outcome']);
        }
    }

    /** Проверяет минимальный конверт refresh независимо от наличия шаблонов страницы или карточек. */
    public function test_export_refresh_without_material(): void {
        $prepared = $this->fragment($this->managed_page(false), 'refresh');
        $prepared['page'] = null;
        $prepared['pages'] = [];
        $prepared['managed']['page'] = null;
        $returnurl = new moodle_url('/mod/smoothlingua/view.php', ['id' => $this->cmid]);
        $prepared['managed']['canonicalurl'] = $returnurl;
        $context = $this->export($prepared);
        self::assertSame('refresh', $context['outcome']);
        self::assertTrue($context['refresh']);
        self::assertFalse($context['selected']);
        self::assertFalse($context['denied']);
        self::assertFalse($context['target']);
        self::assertFalse($context['navigation']);
        self::assertSame('', $context['selecthtml']);
        self::assertSame($returnurl->out(false), $context['canonicalurl']);
    }

    /** Отказ и несовместимость не возвращают старую панель или окружающее дерево страницы. */
    public function test_denied_and_refresh_fragments(): void {
        $denied = $this->export($this->fragment($this->managed_page(false), 'denied'));
        $dom = $this->dom('lesson_managed_fragment', $denied);
        $envelope = $this->element($dom, '//*[@data-sl-fragment and @data-sl-outcome="denied"]');
        self::assertSame('', $envelope->getAttribute('data-sl-branch'));
        self::assertSame('', $envelope->getAttribute('data-sl-branch-key'));
        $target = $this->element($dom, '//*[@data-sl-fragment-target]');
        self::assertStringContainsString('Target common', $target->textContent);
        self::assertStringNotContainsString('Outside', $envelope->textContent);
        self::assertSame(0.0, $dom->evaluate('count(//*[@data-sl-variant-panel])'));
        $fresh = $this->export($this->fragment($this->managed_page(false), 'refresh'));
        $dom = $this->dom('lesson_managed_fragment', $fresh);
        $envelope = $this->element($dom, '//*[@data-sl-fragment and @data-sl-outcome="refresh"]');
        self::assertSame(0.0, $dom->evaluate('count(//*[@data-sl-fragment-target or @data-sl-fragment-nav or @data-sl-fragment-select])'));
        self::assertStringNotContainsString('Outside', $envelope->textContent);
        self::assertStringNotContainsString('Target common', $envelope->textContent);
        self::assertSame(0.0, $dom->evaluate('count(//*[@data-sl-entry or @data-sl-lesson])'));
    }
}
