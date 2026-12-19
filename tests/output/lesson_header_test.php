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
use DOMXPath;
use html_writer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет границы замены нативного заголовка Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(lesson_header::class)]
final class lesson_header_test extends \advanced_testcase {
    /** @var int CM для шаблонных проверок. */
    private const int FIXTURE_CMID = 42;

    /** @var string ID для шаблонных проверок. */
    private const string HEADING_ID = 'smoothlingua-lesson-title-' . self::FIXTURE_CMID;

    /** @var string Авторское название и его ожидаемая HTML-проекция. */
    private const string TITLE = 'Урок: A & B <em>&#65;</em> "Ё"';

    /** @var string Заранее экранированный литерал для входа операции. */
    private const string TITLE_HTML = 'Урок: A &amp; B &lt;em&gt;&amp;#65;&lt;/em&gt; &quot;Ё&quot;';

    /** Готовит страницу Boost для действительного элемента SmoothLingua. */
    private function singleactivity_page(): int {
        global $DB, $PAGE;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('theme', 'boost');
        $course = $this->getDataGenerator()->create_course([
            'format' => 'singleactivity', 'activitytype' => 'smoothlingua', 'fullname' => 'Course Cedar',
        ]);
        $lessonid = $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $course->id, 'sourceid' => 'pine', 'sourcekey' => hash('sha256', 'pine'),
        ]);
        $instance = $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $lessonid, 'name' => 'Activity Maple',
            'intro' => '', 'introformat' => FORMAT_HTML, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $course->id, 'instance' => $instance, 'visible' => 1,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($course, $cmid, 0, null, 'smoothlingua');
        $PAGE->set_url('/mod/smoothlingua/view.php', ['id' => $cmid]);
        $PAGE->set_pagelayout('standard');
        $record = $DB->get_record('smoothlingua', ['id' => $instance], '*', MUST_EXIST);
        $PAGE->set_cm(get_fast_modinfo($course)->get_cm($cmid), $course, $record);
        $PAGE->set_title('Activity Maple');
        $PAGE->set_heading(self::TITLE_HTML, false, false);
        $PAGE->activityheader->set_title('');
        return $cmid;
    }

    /** Готовит штатный рендерер для проверок отдельных шаблонов Moodle. */
    private function template_renderer(): core_renderer {
        global $PAGE;

        $PAGE->set_context(\context_system::instance());
        $PAGE->set_url('/index.php');
        return new core_renderer($PAGE, RENDERER_TARGET_GENERAL);
    }

    /** Собирает DOM целого документа с заголовком и телом страницы. */
    private function dom(string $html): DOMXPath {
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING));
        return new DOMXPath($document);
    }

    /** Рендерит минимальный плеер с флагами шапки и идентификаторами того же CM. */
    private function player(core_renderer $output, array $result, int $cmid): string {
        return $output->render_from_template('mod_smoothlingua/lesson', [
            'rootid' => 'smoothlingua-lesson-' . $cmid,
            'cmid' => $cmid,
            'headingid' => 'smoothlingua-page-title-' . $cmid,
            'pagetitlehtml' => 'Page One',
            'lessonheadingid' => 'smoothlingua-lesson-title-' . $cmid,
            'lessontitlehtml' => self::TITLE_HTML,
            'showlessonheading' => $result['showlessonheading'],
            'corelessonheading' => $result['corelessonheading'],
        ]);
    }

    /** Boost в singleactivity выбирает имя курса. Меняться должен только текст внутри его H1. */
    public function test_replaces_singleactivity_heading_in_boost_header(): void {
        global $PAGE;

        $cmid = $this->singleactivity_page();
        $id = 'smoothlingua-lesson-title-' . $cmid;
        $output = $PAGE->get_renderer('core', null, RENDERER_TARGET_GENERAL);
        $header = $output->header();
        $native = $output->context_header();
        $replacement = html_writer::span(self::TITLE_HTML, '', ['id' => $id]);
        $expectednative = str_replace('>Course Cedar</h1>', '>' . $replacement . '</h1>', $native, $count);
        self::assertSame(1, $count);
        $expectedheader = str_replace($native, $expectednative, $header, $count);
        self::assertSame(1, $count);

        $result = lesson_header::apply($header, $native, self::TITLE_HTML, $id);
        self::assertSame($expectedheader, $result['headerhtml']);
        self::assertFalse($result['showlessonheading']);
        self::assertFalse($result['corelessonheading']);

        $html = $result['headerhtml'] . $this->player($output, $result, $cmid) . $output->footer();
        $dom = $this->dom($html);
        self::assertSame(1.0, $dom->evaluate('count(//h1)'));
        self::assertSame(self::TITLE, $dom->evaluate('string(//header[@data-for="page-heading"]//h1)'));
        self::assertSame(1.0, $dom->evaluate("count(//h1/span[@id='$id'])"));
        self::assertSame(0.0, $dom->evaluate('count(//h1//em | //*[@data-sl-core-lesson-title])'));
        self::assertSame(1.0, $dom->evaluate('count(//*[@id="region-main"]//*[@data-sl-lesson])'));
        // Moodle выводит закрывающие теги документа при завершении запроса.
        self::assertSame(1.0, $dom->evaluate('count(//*[@id="region-main"]/following::footer[@id="page-footer"])'));
    }

    /** При том же DOM-тексте сохраняется исходная запись сущностей и используется флаг штатной шапки. */
    public function test_equal_native_heading_keeps_original_bytes(): void {
        global $PAGE;

        $output = $this->template_renderer();
        $PAGE->set_heading(str_replace('&amp;', '&#38;', self::TITLE_HTML), false, false);
        $native = $output->context_header();
        $header = $output->render_from_template('core/full_header', ['contextheader' => $native]);
        $result = lesson_header::apply($header, $native, self::TITLE_HTML, self::HEADING_ID);
        self::assertSame($header, $result['headerhtml']);
        self::assertFalse($result['showlessonheading']);
        self::assertTrue($result['corelessonheading']);

        $player = $this->player($output, $result, self::FIXTURE_CMID);
        $dom = $this->dom('<meta charset="utf-8"><body>' . $header . $player . '</body>');
        self::assertSame(1.0, $dom->evaluate('count(//h1)'));
        self::assertSame(self::TITLE, $dom->evaluate('string(//h1)'));
        self::assertSame(1.0, $dom->evaluate('count(//*[@data-sl-lesson and @data-sl-core-lesson-title])'));
        self::assertStringNotContainsString(self::HEADING_ID, $header . $player);
    }

    /** Ложные совпадения в текстовых областях и настоящее H1 интро сохраняются побайтно. */
    public function test_only_live_context_is_changed(): void {
        $output = $this->template_renderer();
        $opening = '<h1 class="native" data-value="x > y">';
        $old = '<b>Course</b> &#65;';
        $native = $output->render_from_template('core/context_header', ['heading' => $opening . $old . '</h1>']);
        $decoys = "<!-- $native </header> -->\n<script type=\"text/plain\">$native </header></script>\n"
            . "<template>$native</template><div data-copy='$native'></div>";
        $forgery = '<header data-for="page-heading">' . $native . '</header>';
        $before = "<!DoCTYPE html>\n<html><body><!-- $forgery --><template>$forgery</template><div id='open-wrapper'>";
        $after = '<section data-for="intro"><h1>Independent intro &#65;</h1></section><main>';
        $full = static fn(string $context): string => $output->render_from_template('core/full_header', [
            'navbar' => $decoys, 'hasnavbar' => true, 'contextheader' => $context,
            'headerextras' => ['<h1>Independent heading</h1>'],
        ]);
        $header = $before . $full($native) . $after;
        $original = $opening . $old . '</h1>';
        $changed = $opening . html_writer::span(self::TITLE_HTML, '', ['id' => self::HEADING_ID]) . '</h1>';
        $expected = $before . $full(str_replace($original, $changed, $native)) . $after;

        $result = lesson_header::apply($header, $native, self::TITLE_HTML, self::HEADING_ID);
        self::assertSame($expected, $result['headerhtml']);
        self::assertFalse($result['showlessonheading']);
        self::assertFalse($result['corelessonheading']);
    }

    /** @return array<string, array{string, bool}> Форма шапки и допустимость резервного H1. */
    public static function layouts(): array {
        return [
            'без нативной области' => ['missing', true],
            'пустая нативная область' => ['empty', true],
            'совпадение только в комментарии и script' => ['inert', true],
            'чужой H1 в нативной области' => ['foreign', false],
            'повтор нативного фрагмента' => ['duplicate', false],
            'две нативные области' => ['two-landmarks', false],
            'незамкнутая нативная область' => ['unclosed', false],
            'нативный фрагмент за пределами области' => ['outside', false],
        ];
    }

    /** Резервный H1 появляется ровно один раз в макете, где штатного заголовка нет. */
    #[DataProvider('layouts')]
    public function test_fallback_requires_absence_of_native_heading(string $layout, bool $fallback): void {
        $output = $this->template_renderer();
        $native = $output->render_from_template('core/context_header', ['heading' => '<h1>Course Cedar</h1>']);
        $header = '<header data-for="page-heading">';
        $prefix = match ($layout) {
            'missing' => '<div class="layout-wrapper">',
            'empty' => $header . '<h2>Compact module</h2></header>',
            'inert' => $header . "<!-- $native --><script type=\"text/plain\">$native</script></header>",
            'foreign' => $header . '<h1>Other module</h1></header>',
            'duplicate' => $header . $native . $native . '</header>',
            'two-landmarks' => $header . '</header>' . $header . $native . '</header>',
            'unclosed' => $header . $native,
            'outside' => $header . '</header><aside>' . $native . '</aside>',
        };
        $result = lesson_header::apply($prefix, $native, self::TITLE_HTML, self::HEADING_ID);
        self::assertSame($prefix, $result['headerhtml']);
        self::assertSame($fallback, $result['showlessonheading']);
        self::assertFalse($result['corelessonheading']);

        $player = $this->player($output, $result, self::FIXTURE_CMID);
        $dom = $this->dom('<meta charset="utf-8"><body>' . $prefix . $player . '</body>');
        self::assertSame((float) $fallback, $dom->evaluate('count(//*[@data-sl-lesson]//h1)'));
        self::assertSame((float) $fallback, $dom->evaluate('count(//*[@id="' . self::HEADING_ID . '"])'));
        if ($fallback) {
            self::assertSame(1.0, $dom->evaluate('count(//h1)'));
            self::assertSame(self::TITLE, $dom->evaluate('string(//h1)'));
            self::assertSame(0.0, $dom->evaluate('count(//h1//em)'));
        }
    }
}
