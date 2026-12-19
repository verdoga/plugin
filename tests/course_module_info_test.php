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

namespace mod_smoothlingua;

use advanced_testcase;
use availability_group\condition;
use core_availability\tree;
use core_course_external;
use core_course\cm_info;
use Dom\HTMLDocument;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\text_storage;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * Проверяет подзаголовок опубликованного урока в штатных данных карточки курса.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('smoothlingua_get_coursemodule_info')]
final class course_module_info_test extends advanced_testcase {
    /** Включает штатные механизмы ограничений доступа и завершения. */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/course/externallib.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/filterlib.php');
        set_config('enableavailability', 1);
        set_config('enablecompletion', 1);
        $this->setAdminUser();
    }

    /** Отличает ноль и авторский текст от пустых вариантов в одном кэше курса. */
    public function test_only_nonempty_published_subtitles_appear_in_the_course_cache(): void {
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $section = course_create_section($course);
        filter_set_global_state('urltolink', TEXTFILTER_ON);
        $literal = 'Русский  текст & &#65; <em>автор</em> https://example.invalid';
        $cases = [
            [$this->activity($course, $section, str_replace('&', "\0&", $literal)), $literal],
            [$this->activity($course, $section, null), null],
            [$this->activity($course, $section, ''), null],
            [$this->activity($course, $section, "\u{00A0}\u{202F}\u{3000}\n\t\0\x07"), null],
            [$this->activity($course, $section, '0'), '0'],
            [$this->activity($course, $section, 'Prepared text', status: 'ready'), null],
        ];

        $info = get_fast_modinfo($course->id);
        foreach ($cases as [$activity, $expected]) {
            $cm = $info->get_cm($activity->cmid);
            $this->assert_subtitle($cm, $expected);
            self::assertSame($activity->name, $cm->name);
            self::assertSame($activity->instanceid, (int) $cm->instance);
            $url = new moodle_url('/mod/smoothlingua/view.php', ['id' => $cm->id]);
            self::assertSame($url->out(false), $cm->url->out(false));
            self::assertSame(1, $cm->customdata['customcompletionrules']['completionalltasks']);
        }
    }

    /** У интро и подзаголовка независимые условия вывода. */
    public static function intro_cases(): array {
        return [
            'both' => [true, 'Author subtitle'],
            'intro only' => [true, null],
            'subtitle only' => [false, 'Author subtitle'],
            'neither' => [false, null],
        ];
    }

    /** Нативное интро сохраняет разметку и ссылку File API при любом подзаголовке. */
    #[DataProvider('intro_cases')]
    public function test_introduction_remains_controlled_by_showdescription(bool $show, ?string $subtitle): void {
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->activity($course, course_create_section($course), $subtitle, [
            'showdescription' => (int) $show,
        ]);
        $context = \context_module::instance($activity->cmid);
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_smoothlingua', 'filearea' => 'intro',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'note.txt',
        ], 'Introduction attachment');
        $cm = get_fast_modinfo($course->id)->get_cm($activity->cmid);

        $this->assert_subtitle($cm, $subtitle);
        $html = $this->html($cm->get_formatted_content());
        if (!$show) {
            self::assertCount(0, $html->querySelectorAll('strong, a'));
            if ($subtitle === null) {
                self::assertSame('', $cm->get_formatted_content());
            }
            return;
        }
        self::assertSame('Formatted introduction', $html->querySelector('strong')?->textContent);
        $url = moodle_url::make_pluginfile_url($context->id, 'mod_smoothlingua', 'intro', null, '/', 'note.txt');
        self::assertSame($url->out(false), $html->querySelector('a')?->getAttribute('href'));
        if ($subtitle !== null) {
            self::assertSame('Author subtitle', $html->querySelector('body')?->firstElementChild?->textContent);
        }
    }

    /** Проверяет оба порядка первого чтения общего кэша курса. */
    public static function restriction_cache_orders(): array {
        return ['teacher warms cache' => [true], 'restricted student warms cache' => [false]];
    }

    /** Видимая карточка ограничения сохраняет интро, не раскрывая авторский текст ученику вне группы. */
    #[DataProvider('restriction_cache_orders')]
    public function test_restriction_preserves_card_and_filters_subtitle_per_user(bool $teacherfirst): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 0]);
        $section = course_create_section($course);
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $denied = $generator->create_and_enrol($course);
        $allowed = $generator->create_and_enrol($course);
        $group = $generator->create_group(['courseid' => $course->id]);
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $allowed->id]);
        $availability = json_encode(tree::get_root_json([condition::get_json($group->id)]), JSON_THROW_ON_ERROR);
        $subtitle = 'Author text for the allowed group';
        $activity = $this->activity($course, $section, $subtitle, ['showdescription' => 1, 'availability' => $availability]);

        $first = $teacherfirst ? $teacher : $denied;
        $second = $teacherfirst ? $denied : $teacher;
        foreach ([$first, $second, $allowed, $first] as $user) {
            $this->setUser($user);
            $cm = get_fast_modinfo($course->id)->get_cm($activity->cmid);
            self::assertTrue($cm->is_visible_on_course_page());
            self::assertSame($user->id !== $denied->id, $cm->uservisible);
            $this->assert_subtitle($cm, $user->id === $denied->id ? null : $subtitle);
        }
        $this->assert_restricted_course_export($denied, $course, $activity->cmid, $subtitle);
    }

    /** Внешний штатный список сохраняет условия и описание карточки без авторского подзаголовка. */
    private function assert_restricted_course_export(stdClass $denied, stdClass $course, int $cmid, string $subtitle): void {
        $this->setUser($denied);
        $cm = get_fast_modinfo($course->id)->get_cm($cmid);
        self::assertNotEmpty($cm->availableinfo);
        self::assertStringContainsString('<strong>Formatted introduction</strong>', $cm->get_formatted_content());

        $sections = core_course_external::get_course_contents($course->id, [['name' => 'cmid', 'value' => (string) $cmid]]);
        $modules = array_merge(...array_column($sections, 'modules'));
        self::assertCount(1, $modules);
        self::assertSame($cmid, (int) $modules[0]['id']);
        self::assertNotEmpty($modules[0]['availabilityinfo']);
        self::assertStringContainsString('Formatted introduction', $modules[0]['description']);
        self::assertStringNotContainsString($subtitle, $modules[0]['description']);
        self::assertStringNotContainsString($subtitle, $modules[0]['customdata']);
    }

    /** Карточка не использует опубликованную ревизию соседнего урока при повреждённой связи. */
    public function test_subtitle_must_belong_to_the_exact_lesson_and_course(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $section = course_create_section($course);
        $othercourse = $this->getDataGenerator()->create_course();
        $othersection = course_create_section($othercourse);
        $victim = $this->activity($course, $section, 'Original subtitle');
        $foreign = $this->activity($othercourse, $othersection, 'Subtitle from another course');
        $foreignlesson = $this->activity($othercourse, $othersection, 'Subtitle of a foreign lesson');

        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $foreign->contentid, ['id' => $victim->lessonid]);
        $DB->set_field('smoothlingua_lesson', 'courseid', $course->id, ['id' => $foreignlesson->lessonid]);
        $cm = get_fast_modinfo($course->id)->get_cm($victim->cmid);
        $foreigncm = get_fast_modinfo($othercourse->id)->get_cm($foreignlesson->cmid);
        $this->assert_subtitle($cm, null);
        $this->assert_subtitle($foreigncm, null);
        self::assertSame($victim->name, $cm->name);
        self::assertSame($foreignlesson->name, $foreigncm->name);
        $this->assert_subtitle(get_fast_modinfo($othercourse->id)->get_cm($foreign->cmid), 'Subtitle from another course');
    }

    /** Создаёт данные импортированного урока и размещает его нативным Course API. */
    private function activity(
        stdClass $course,
        stdClass $section,
        ?string $subtitle,
        array $cmfields = [],
        string $status = 'published',
    ): stdClass {
        global $DB;

        $sourceid = 'lesson-' . $DB->count_records('smoothlingua_lesson');
        $name = 'Activity ' . $sourceid;
        $lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $course->id, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $lessonid, 'version' => 1, 'formatversion' => '1.0', 'renderformat' => 'multifill',
            'title' => $name, 'subtitle' => text_storage::encode($subtitle), 'linecount' => 1,
            'sourcecreatedat' => '2025-03-02T03:04:05Z', 'status' => $status,
        ]);
        if ($status === 'published') {
            $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $lessonid]);
        }
        $instanceid = (int) $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $lessonid, 'name' => $name, 'introformat' => FORMAT_HTML,
            'intro' => '<strong>Formatted introduction</strong> <a href="@@PLUGINFILE@@/note.txt">Attachment</a>',
            'completionalltasks' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $cmid = (int) add_course_module((object) ($cmfields + [
            'course' => $course->id, 'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
            'instance' => $instanceid, 'section' => $section->id, 'showdescription' => 0,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'visible' => 1,
        ]));
        course_add_cm_to_section($course, $cmid, $section->section, null, 'smoothlingua');
        return (object) compact('cmid', 'instanceid', 'lessonid', 'contentid', 'name');
    }

    /** Проверяет один абзац авторского текста и отсутствие вложенных тегов из исходника. */
    private function assert_subtitle(cm_info $cm, ?string $expected): void {
        $html = $this->html($cm->get_formatted_content());
        $subtitles = $html->querySelectorAll('.smoothlingua-course-subtitle');
        self::assertCount($expected === null ? 0 : 1, $subtitles);
        if ($expected !== null) {
            $subtitle = $subtitles->item(0);
            self::assertSame('p', $subtitle->localName);
            self::assertSame($expected, $subtitle->textContent);
            self::assertCount(0, $subtitle->querySelectorAll('em, a'));
        }
    }

    /** Даёт DOM HTML Moodle для точного сравнения UTF-8 и буквальных сущностей. */
    private function html(string $fragment): HTMLDocument {
        return HTMLDocument::createFromString(
            '<!doctype html><html><body>' . $fragment . '</body></html>',
            LIBXML_NOERROR,
            'UTF-8',
        );
    }
}
