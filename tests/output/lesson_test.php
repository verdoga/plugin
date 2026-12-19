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
use core\plugininfo\media;
use DOMDocument;
use DOMElement;
use DOMXPath;
use mod_smoothlingua\fixture_data;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../fixture_data.php');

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
            'statistics' => [
                'known' => true, 'requiredwork' => 0, 'completedwork' => 0, 'requiredpages' => 0, 'completedpages' => 0,
                'firstsubmitted' => null, 'lastsubmitted' => null, 'finishedsubmitted' => null,
            ],
            'footernavigation' => ['previous' => null, 'next' => null, 'haslinks' => false],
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

    /** @return array Полный набор флажков и два отдельных параметра контекста рендера. */
    private function preferences(bool $hide = false, bool $expand = false, string $mode = 'contents'): array {
        return [
            'hidecompleted' => $hide, 'autoexpand' => $expand, 'expandmedia' => true, 'subtitles' => false,
            'editable' => true, 'navigation' => $mode,
        ];
    }

    /** @return array Экспорт через единственный публичный вход представления. */
    private function export(array $prepared, bool $hide = false, bool $expand = false, string $mode = 'contents'): array {
        return lesson::export($this->output, $this->cmid, $this->courseurl, $prepared, $this->preferences($hide, $expand, $mode));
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

    /** Сохраняет авторский текст в настоящих H1–H3 и держит личные блоки вне урока. */
    #[DataProvider('titles')]
    public function test_native_page_headings_and_shell(string $title): void {
        $prepared = $this->prepared([$this->page('current', $title, 0, true, true)]);
        $prepared['metadata']['title'] = $title;
        $context = $this->export($prepared);
        $context['showlessonheading'] = true;
        $dom = $this->dom('lesson', $context);
        $h1 = $this->element($dom, '//h1');
        self::assertSame($title, trim($h1->textContent));
        self::assertSame('smoothlingua-lesson-title-' . $this->cmid, $h1->getAttribute('id'));
        self::assertSame('Subtitle &#65; <&>', trim($this->element($dom, '//h2')->textContent));
        $h3 = $this->element($dom, '//h3');
        self::assertSame($title, trim($h3->textContent));
        self::assertSame('smoothlingua-page-title-' . $this->cmid, $h3->getAttribute('id'));
        self::assertSame('-1', $h3->getAttribute('tabindex'));
        $root = $this->element($dom, '//*[@data-sl-lesson]');
        self::assertSame('smoothlingua-lesson-' . $this->cmid, $root->getAttribute('id'));
        self::assertSame((string) $this->cmid, $root->getAttribute('data-sl-cmid'));
        self::assertSame((string) \context_module::instance($this->cmid)->id, $root->getAttribute('data-sl-contextid'));
        self::assertSame($prepared['page']['locator'], $root->getAttribute('data-sl-locator'));
        self::assertSame($prepared['page']['navkey'], $root->getAttribute('data-sl-nav-key'));
        self::assertCount(0, $dom->query('//select | //*[@data-sl-settings or @data-sl-statistics or @data-sl-nav]'));
    }

    /** @return array<string,array{?string,?string}> Авторский подзаголовок после удаления непечатаемых знаков. */
    public static function subtitles(): array {
        return [
            'отсутствует' => [null, null],
            'пустой' => ['', null],
            'пробельный' => [" \u{00a0}\u{200b}\0", null],
            'ноль' => ['0', '0'],
            'литерал' => ['Подзаголовок &#65; & <em>', 'Подзаголовок &#65; & <em>'],
        ];
    }

    /** Каждое непустое название или подзаголовок использует собственный семантический уровень. */
    #[DataProvider('subtitles')]
    public function test_native_subtitle_uses_only_meaningful_author_text(?string $subtitle, ?string $expected): void {
        $prepared = $this->prepared([$this->page('practice', 'Practice', 0, true, false)]);
        $prepared['metadata']['subtitle'] = $subtitle;
        $dom = $this->dom('lesson', $this->export($prepared));
        self::assertCount((int) ($expected !== null), $dom->query('//h2'));
        if ($expected !== null) {
            self::assertSame($expected, trim($this->element($dom, '//h2')->textContent));
        }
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
            $heading = $this->element($dom, $this->at($id) . '//h4//*[@data-sl-card-title-text]');
            self::assertSame($expected, trim($heading->textContent));
        }
        $heading = $this->element($dom, $this->at(13) . '//h6//*[@data-sl-card-title-text]');
        self::assertSame('Heading', trim($heading->textContent));
    }

    /** У пустого урока нет формы перехода; единственная страница остаётся допустимой целью. */
    #[DataProvider('profile_navigation_modes')]
    public function test_empty_and_single_page(string $mode): void {
        $theory = $this->page('theory', '', 2, false, false);
        $prepared = $this->prepared([$theory]);
        $dom = $this->dom('lesson', $this->export($prepared, mode: $mode));
        self::assertStringContainsString(get_string('lessonemptypage', 'mod_smoothlingua'), $dom->evaluate('string(//body)'));
        $pageheading = $this->element($dom, "//*[@id='smoothlingua-page-title-{$this->cmid}']");
        self::assertSame(get_string('lessonpage', 'mod_smoothlingua', 3), trim($pageheading->textContent));
        self::assertCount($mode === 'panel' ? 1 : 0, $dom->query('//select[@name="jump"]/option[@selected]'));
        self::assertCount(0, $dom->query('//*[@data-sl-footer-navigation]//nav'));
        $dom = $this->dom('lesson', $this->export($this->prepared([]), mode: $mode));
        self::assertStringContainsString(get_string('lessonemptypages', 'mod_smoothlingua'), $dom->evaluate('string(//body)'));
        self::assertCount(0, $dom->query('//select[@name="jump"] | //*[@data-sl-footer-navigation]//nav'));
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
        $this->assert_disclosure($expanded, 32, 5, true);
    }

    /** @return array Крайние и совместные состояния флажков раскрытия. */
    public static function disclosure_preferences(): array {
        return ['none' => [false, false], 'cards' => [true, false], 'media' => [false, true], 'both' => [true, true]];
    }

    /** Сверяет раскрытие и клиентские признаки политики для каждой допущенной карточки. */
    #[DataProvider('disclosure_preferences')]
    public function test_expand_flags_cover_all_authorized_card_types(bool $cards, bool $media): void {
        media::set_enabled_plugins([]);
        $nodes = [
            $this->node(11, 'script', 'Transcript'), $this->node(12, 'answerKey', 'Explanation'),
            $this->node(13, 'note', 'Note'), $this->audio_node(),
        ];
        $prepared = $this->prepared([$this->page('disclosure', 'Practice', 0, true, true)], $nodes);
        $flags = array_replace($this->preferences(expand: $cards), ['expandmedia' => $media]);
        $dom = $this->dom('lesson', lesson::export($this->output, $this->cmid, $this->courseurl, $prepared, $flags));
        foreach ([11 => $cards, 12 => $cards, 13 => true, 14 => $cards || $media] as $id => $expanded) {
            $this->assert_disclosure($dom, $id, 5, $expanded);
            $button = $this->element($dom, $this->at($id) . '//h5//button[@data-sl-disclosure]');
            self::assertSame($id === 14 ? 'media' : 'card', $button->getAttribute('data-sl-preference-disclosure'));
            self::assertSame($id === 13, $button->hasAttribute('data-sl-open-by-default'));
        }
        $this->element($dom, $this->at(14) . '//audio');
        self::assertCount(0, $dom->query('//audio[@autoplay]'));
    }

    /** @return array Допущённая медиакарточка с настоящим аудиофайлом Moodle. */
    private function audio_node(): array {
        $contextid = \context_module::instance($this->cmid)->id;
        $bytes = fixture_data::bytes('assets/output-id3.mp3');
        $record = [
            'contextid' => $contextid, 'component' => 'mod_smoothlingua', 'filearea' => 'lessonasset', 'itemid' => 14,
            'filepath' => '/', 'filename' => 'sample.mp3', 'mimetype' => 'audio/mpeg',
        ];
        $file = get_file_storage()->create_file_from_string($record, $bytes);
        $path = [$contextid, 'mod_smoothlingua', 'lessonasset', 14, '/', 'sample.mp3'];
        $node = $this->node(14, 'media', 'Audio card');
        $node['data'][1] = [
            'sortindex' => 1, 'datatype' => 'media', 'datarole' => 'body', 'hint' => null, 'value' => [
                'assetid' => 14, 'sourcefilename' => 'sample.mp3', 'mimetype' => 'audio/mpeg', 'filesize' => strlen($bytes),
                'file' => $file, 'url' => moodle_url::make_pluginfile_url(...$path),
                'downloadurl' => moodle_url::make_pluginfile_url(...$path, forcedownload: true),
            ],
        ];
        return $node;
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
        $action = lesson::export_action(
            $this->output,
            $this->cmid,
            $page,
            $prepared['pages'],
            20,
            null,
            $this->preferences(),
            $prepared['footernavigation'],
        );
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

    /** @return array Состояния итогового действия и ожидаемое сообщение. */
    public static function perfect_owner_results(): array {
        return [
            'exact' => ['checked', 25000, 25000, 'Well done!'],
            'rounded' => ['checked', 24999, 25000, null],
            'zero correct' => ['checked', 0, 4, null],
            'zero units' => ['nocheck', 0, 0, null],
            'no outcome' => [null, null, null, null],
            'missing total' => ['checked', 1, null, null],
            'untyped counts' => ['checked', '1', '1', null],
            'out of range' => ['checked', 2, 1, null],
        ];
    }

    /** Итог владельца подтверждает похвалу только точными целыми счётчиками. */
    #[DataProvider('perfect_owner_results')]
    public function test_perfect_result_uses_confirmed_owner_counts(
        ?string $state,
        int|string|null $correct,
        int|string|null $total,
        ?string $message,
    ): void {
        $owner = $this->node(60, 'task', 'Practice');
        $owner['completed'] = true;
        $owner['workstate'] = [
            'workversion' => 1, 'finalized' => true, 'actions' => ['redo'], 'attemptid' => 43,
            'outcome' => $state === null ? null : ['state' => $state, 'correctunits' => $correct, 'totalunits' => $total],
        ];
        $owner['work'] = ['result' => $total === 25000
            ? ['correctunits' => $correct, 'totalunits' => $total]
            : ['correctunits' => 1, 'totalunits' => 1]];
        $prepared = $this->prepared([$this->page('p', 'P', 0, true, true)], [$owner]);
        $dom = $this->dom('lesson', $this->export($prepared));
        $this->assert_perfect_action($dom, $this->at(60), 'redo', 'Redo', $message);
        if ($total === 25000) {
            $score = $this->element($dom, $this->at(60) . '//*[@data-sl-work-result]');
            self::assertSame("$correct of 25000 correct (100.00%)", trim($score->textContent));
        }
    }

    /** @return array Состояния текущего шага при идеально завершённом соседнем шаге. */
    public static function perfect_step_results(): array {
        return [
            'own exact repeat' => ['redostep', 'Redo step', 2, 'Well done!'],
            'own partial repeat' => ['redostep', 'Redo step', 1, null],
            'neighbor exact only' => ['redostep', 'Redo step', null, null],
            'own exact with next' => ['nextstep', 'Next step', 2, null],
        ];
    }

    /** При выданной кнопке шага источником служит результат именно этого шага. */
    #[DataProvider('perfect_step_results')]
    public function test_perfect_result_belongs_to_current_step_action(
        string $action,
        string $label,
        ?int $correct,
        ?string $message,
    ): void {
        $owner = $this->node(60, 'task', 'Practice', [
            $this->node(61, 'step', 'Earlier'), $this->node(62, 'step', 'Current'),
        ]);
        $owner['workstepped'] = true;
        $owner['workstate'] = [
            'workversion' => 2, 'stepid' => 62, 'finalized' => false, 'actions' => [$action],
            'steps' => [
                61 => ['outcome' => ['state' => 'checked', 'correctunits' => 2, 'totalunits' => 2]],
                62 => ['outcome' => $correct === null ? null : ['state' => 'checked', 'correctunits' => $correct, 'totalunits' => 2]],
            ],
        ];
        $prepared = $this->prepared([$this->page('p', 'P', 0, true, false)], [$owner]);
        $dom = $this->dom('lesson', $this->export($prepared));
        $this->assert_perfect_action($dom, $this->at(62), $action, $label, $message);
    }

    /** Проверяет штатное имя кнопки и отдельный текст в том же слоте действия. */
    private function assert_perfect_action(DOMXPath $dom, string $card, string $action, string $label, ?string $message): void {
        $buttonpath = "$card//*[@data-sl-work-slot]//button[@data-sl-work-action='$action']";
        $button = $this->element($dom, $buttonpath);
        self::assertSame($label, trim($button->textContent));
        self::assertStringStartsWith($label, $button->getAttribute('aria-label'));
        self::assertSame($message === null ? 0.0 : 1.0, $dom->evaluate('count(//*[@data-sl-work-perfect])'));
        if ($message !== null) {
            $praise = $this->element($dom, "$buttonpath/following-sibling::*[1][self::span and @data-sl-work-perfect]");
            self::assertSame($message, trim($praise->textContent));
            self::assertFalse($praise->hasAttribute('aria-live'));
            self::assertFalse($praise->hasAttribute('tabindex'));
            self::assertSame(0.0, $dom->evaluate('count(ancestor::button | ancestor::h4 | ancestor::h5 | ancestor::h6)', $praise));
        }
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

    /** После выбора ветви фильтр действует на принятый узел, а соседнее дерево не заменяется. */
    public function test_fragment_hides_completed_owner_with_effective_preference(): void {
        $prepared = $this->managed_page(true);
        $fragment = $this->fragment($prepared, 'selected');
        foreach ([false, true] as $hide) {
            $dom = $this->dom('lesson_managed_fragment', $this->export($fragment, hide: $hide));
            $owner = $this->element($dom, '//*[@data-sl-fragment-target]' . $this->at(21));
            self::assertSame($hide, $owner->hasAttribute('hidden'));
            self::assertCount(0, $dom->query($this->at(40)));
        }
    }

    /** @return \Generator<string,array{string,bool}> Независимые параметры режима и изменения навигации. */
    public static function navigation_changes(): \Generator {
        foreach (['contents', 'panel'] as $mode) {
            yield "$mode без изменения" => [$mode, false];
            yield "$mode с изменением" => [$mode, true];
        }
    }

    /** Сверяет один и тот же подграф SSR и Fragment, включая фактический HTML ссылок, вкладок и слотов. */
    #[DataProvider('navigation_changes')]
    public function test_selected_fragment_uses_same_target(string $mode, bool $navchanged): void {
        $prepared = $this->managed_page(true);
        $next = new moodle_url('/mod/smoothlingua/view.php', ['id' => $this->cmid, 'page' => hash('sha256', 'other')]);
        $prepared['footernavigation'] = [
            'previous' => null, 'next' => ['kind' => 'page', 'url' => $next->out(false), 'label' => 'Next sheet'],
            'haslinks' => true,
        ];
        $ssr = $this->export($prepared, mode: $mode);
        $context = $this->export($this->fragment($prepared, 'selected', $navchanged), mode: $mode);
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
        $this->assert_fragment_slots($dom, $mode, $navchanged, $next);
        $stat = $this->element($dom, '//*[@data-sl-fragment-statistics]/descendant-or-self::*[@data-sl-statistics]');
        self::assertSame((string) $this->cmid, $stat->getAttribute('data-sl-cmid'));
        $flags = json_decode($envelope->getAttribute('data-sl-player-preferences'), true, flags: JSON_THROW_ON_ERROR);
        $expected = array_diff_key($this->preferences(), ['editable' => true, 'navigation' => true]);
        ksort($flags);
        ksort($expected);
        self::assertSame($expected, $flags);
    }

    /** Сверяет единственный слот навигации и ту же нижнюю цель в атомарном ответе. */
    private function assert_fragment_slots(DOMXPath $dom, string $mode, bool $navchanged, moodle_url $url): void {
        self::assertCount((int) ($navchanged && $mode === 'panel'), $dom->query('//*[@data-sl-fragment-select]'));
        self::assertCount((int) ($navchanged && $mode === 'contents'), $dom->query('//*[@data-sl-fragment-nav]'));
        self::assertCount((int) $navchanged, $dom->query('//*[@data-sl-fragment-footer]'));
        if ($navchanged) {
            $footer = $this->element($dom, '//*[@data-sl-fragment-footer]//a');
            self::assertSame($url->out(false), $footer->getAttribute('href'));
            self::assertStringContainsString('Next sheet', $footer->textContent);
        }
    }

    /** @return array<string,array{string}> Два значения профиля для одного и того же листа. */
    public static function profile_navigation_modes(): array {
        return ['содержание' => ['contents'], 'панель' => ['panel']];
    }

    /** Слот фрагмента сохраняет авторские подписи, текущую ветвь и состав, оставаясь единственным. */
    #[DataProvider('profile_navigation_modes')]
    public function test_profile_navigation_projects_same_page_targets_in_each_mode(string $mode): void {
        $prepared = $this->assignment_page();
        $title = 'Урок &#65; & <tag>';
        $prepared['page']['title'] = $title;
        $prepared['pages'][0]['title'] = $title;
        array_unshift($prepared['pages'], $this->page('intro', 'Введение', 0, true, true));
        $preferences = [
            'hidecompleted' => false, 'autoexpand' => false, 'expandmedia' => true, 'subtitles' => true,
            'editable' => true, 'navigation' => $mode,
        ];
        $context = lesson::export($this->output, $this->cmid, $this->courseurl, $prepared, $preferences);
        $shell = $this->dom('lesson', $context);
        $root = $this->element($shell, '//*[@data-sl-lesson]');
        self::assertSame($mode, $root->getAttribute('data-sl-navigation-mode'));
        self::assertSame($prepared['page']['locator'], $root->getAttribute('data-sl-locator'));
        self::assertCount($mode === 'panel' ? 1 : 0, $shell->query('//select[@name="jump"]'));
        self::assertCount(0, $shell->query('//*[@name="navigationmode"]'));

        $fragment = $this->fragment($prepared, 'selected', true);
        $context = lesson::export($this->output, $this->cmid, $this->courseurl, $fragment, $preferences);
        $dom = $this->dom('lesson_managed_fragment', $context);
        self::assertCount($mode === 'panel' ? 1 : 0, $dom->query('//*[@data-sl-fragment-select]'));
        self::assertCount($mode === 'contents' ? 1 : 0, $dom->query('//*[@data-sl-fragment-nav]'));
        $this->assert_profile_navigation_targets($dom, $prepared, $mode, $title);
    }

    /** Сверяет точные ссылки допущенных страниц и нативную семантику активного способа. */
    private function assert_profile_navigation_targets(DOMXPath $dom, array $prepared, string $mode, string $title): void {
        $panel = $mode === 'panel';
        $slot = $panel ? '//*[@data-sl-fragment-select]' : '//*[@data-sl-fragment-nav]';
        if ($panel) {
            $form = $this->element($dom, "$slot//form[select[@name='jump']]");
            self::assertStringEndsWith('/course/jumpto.php', $form->getAttribute('action'));
            self::assertSame('post', $form->getAttribute('method'));
            $select = $this->element($dom, "$slot//select[@name='jump']");
            $this->element($dom, "$slot//label[@for='{$select->getAttribute('id')}']");
            $submit = $this->element($dom, "$slot//input[@type='submit' and not(ancestor::noscript)]");
            self::assertSame(get_string('lessonpageshow', 'mod_smoothlingua'), $submit->getAttribute('value'));
            $this->element($dom, "$slot//input[@type='hidden' and @name='sesskey']");
        }
        $entries = $dom->query($slot . ($panel ? '//option' : '//a'));
        self::assertCount(2, $entries);
        foreach ($entries as $index => $entry) {
            self::assertInstanceOf(DOMElement::class, $entry);
            $current = $index === 1;
            $query = ['id' => $this->cmid, 'page' => $prepared['pages'][$index]['locator']];
            if ($current) {
                $query['variant'] = \mod_smoothlingua\local\player\page_view::encode_choices($prepared['page']['selectedchoices']);
                $query['assignment'] = \mod_smoothlingua\local\player\page_view::encode_choices($prepared['page']['assignmentchoices']);
            }
            $expected = new moodle_url('/mod/smoothlingua/view.php', $query);
            $actual = new moodle_url($entry->getAttribute($panel ? 'value' : 'href'));
            self::assertTrue($expected->compare($actual, URL_MATCH_EXACT), $actual->out(false));
            self::assertNull($actual->get_param('sesskey'));
            self::assertSame($current ? $title : 'Введение', trim($entry->textContent));
            self::assertSame($current, $panel ? $entry->hasAttribute('selected') : $entry->getAttribute('aria-current') === 'page');
        }
    }

    /** Карточка отдельного чтения не получает ни форму, ни оглавление при любом режиме. */
    #[DataProvider('profile_navigation_modes')]
    public function test_profile_navigation_is_absent_from_card_only_response(string $mode): void {
        $owner = $this->node(20, 'task', 'Самостоятельное задание');
        $prepared = $this->prepared([$this->page('practice', 'Упражнение', 0, true, false)], [$owner]);
        $page = $prepared['page'] + ['viewnonce' => str_repeat('a', 32)];
        $preferences = [
            'hidecompleted' => false, 'autoexpand' => true, 'expandmedia' => false, 'subtitles' => true,
            'editable' => true, 'navigation' => $mode,
        ];
        $response = lesson::export_action($this->output, $this->cmid, $page, [], 20, null, $preferences, null);
        self::assertNotNull($response);
        self::assertNull($response['navigation']);
        $dom = $this->html_dom($response['cardhtml']);
        $this->element($dom, $this->at(20));
        self::assertCount(0, $dom->query('//*[@data-sl-nav or @data-sl-page-select or @data-sl-fragment-nav or @data-sl-fragment-select]'));
    }

    /** Нижние ссылки идут после материалов и открывают точные цели в обоих режимах. */
    #[DataProvider('profile_navigation_modes')]
    public function test_footer_follows_materials_in_author_order(string $mode): void {
        $prepared = $this->assignment_page();
        $previous = new moodle_url('/mod/smoothlingua/view.php', ['id' => $this->cmid, 'page' => hash('sha256', 'previous')]);
        $next = new moodle_url('/mod/smoothlingua/view.php', ['id' => $this->cmid + 1, 'page' => hash('sha256', 'first')]);
        $labels = [
            'prev' => get_string('lessonpreviouspage', 'mod_smoothlingua', '0'),
            'next' => get_string('lessonnextlesson', 'mod_smoothlingua', 'A & B <em>C</em>'),
        ];
        $prepared['footernavigation'] = [
            'previous' => ['kind' => 'page', 'url' => $previous->out(false), 'label' => $labels['prev']],
            'next' => ['kind' => 'lesson', 'url' => $next->out(false), 'label' => $labels['next']],
            'haslinks' => true,
        ];
        $dom = $this->dom('lesson', $this->export($prepared, mode: $mode));
        $nav = '//*[@data-sl-lesson]//*[@data-sl-scope]/following-sibling::*[@data-sl-footer-navigation]/nav';
        $element = $this->element($dom, $nav);
        self::assertSame(get_string('lessonfooternavigation', 'mod_smoothlingua'), $element->getAttribute('aria-label'));
        $links = $dom->query("$nav/a");
        self::assertCount(2, $links);
        foreach (['prev' => $previous, 'next' => $next] as $position => $url) {
            $index = $position === 'prev' ? 0 : 1;
            $link = $links->item($index);
            self::assertInstanceOf(DOMElement::class, $link);
            self::assertSame($position, $link->getAttribute('rel'));
            self::assertSame($labels[$position], trim($link->textContent));
            $actual = new moodle_url($link->getAttribute('href'));
            self::assertSame($url->get_path(), $actual->get_path());
            self::assertTrue($url->compare($actual, URL_MATCH_EXACT), $actual->out(false));
            self::assertNull($actual->get_param('sesskey'));
        }
        self::assertCount(0, $dom->query("$nav//select | $nav//em"));
    }

    /** Смена навигационного ключа передаёт footer и только один вид перехода вместе с карточкой. */
    #[DataProvider('profile_navigation_modes')]
    public function test_action_navigation_pairs_active_slot_with_footer(string $mode): void {
        $pages = [$this->page('first', 'First', 0, true, false), $this->page('last', 'Last', 1, false, false)];
        $prepared = $this->prepared($pages, [$this->node(20, 'task', 'Work')]);
        $prepared['page']['viewnonce'] = str_repeat('a', 32);
        $basekey = hash('sha256', 'old-navigation');
        $next = new moodle_url('/mod/smoothlingua/view.php', ['id' => $this->cmid, 'page' => $pages[1]['locator']]);
        $footer = [
            'previous' => null,
            'next' => ['kind' => 'page', 'url' => $next->out(false), 'label' => 'Last'],
            'haslinks' => true,
        ];
        $response = lesson::export_action(
            $this->output,
            $this->cmid,
            $prepared['page'],
            $pages,
            20,
            $basekey,
            $this->preferences(mode: $mode),
            $footer,
        );
        self::assertNotNull($response);
        $navigation = $response['navigation'];
        self::assertSame($basekey, $navigation['basekey']);
        self::assertSame($prepared['page']['navkey'], $navigation['key']);
        self::assertSame($mode, $navigation['mode']);
        $dom = $this->html_dom($navigation['html']);
        self::assertCount($mode === 'contents' ? 1 : 0, $dom->query('//*[@data-sl-nav]//a[@aria-current="page"]'));
        self::assertCount($mode === 'panel' ? 1 : 0, $dom->query('//*[@data-sl-page-select]//select[@name="jump"]'));
        $footerlink = $this->element($this->html_dom($navigation['footer']), '//a');
        self::assertSame($next->out(false), $footerlink->getAttribute('href'));
        $response = lesson::export_action(
            $this->output,
            $this->cmid,
            $prepared['page'],
            $pages,
            20,
            $prepared['page']['navkey'],
            $this->preferences(mode: $mode),
            $footer,
        );
        self::assertNotNull($response);
        self::assertNull($response['navigation']);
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
        $dom = $this->dom('lesson_managed_fragment', $context);
        self::assertCount(0, $dom->query('//*[@data-sl-fragment-nav or @data-sl-fragment-select or @data-sl-fragment-footer]'));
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
        self::assertCount(0, $dom->query('//*[@data-sl-fragment-target or @data-sl-fragment-nav or @data-sl-fragment-select'
            . ' or @data-sl-fragment-footer or @data-sl-fragment-statistics or @data-sl-player-preferences]'));
        self::assertStringNotContainsString('Outside', $envelope->textContent);
        self::assertStringNotContainsString('Target common', $envelope->textContent);
        self::assertSame(0.0, $dom->evaluate('count(//*[@data-sl-entry or @data-sl-lesson])'));
    }
}
