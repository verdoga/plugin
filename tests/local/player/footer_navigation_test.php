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

use availability_group\condition as group_condition;
use core\context\course as course_context;
use core\context\module as module_context;
use core\exception\moodle_exception;
use core\exception\require_login_exception;
use core_availability\tree;
use core_courseformat\formatactions;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\text_storage;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Проверяет нижние цели на разрешённых публикациях, штатном порядке и доступе Moodle.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(page_view::class)]
final class footer_navigation_test extends \advanced_testcase {
    use assignment_fixture;

    /** Подключает API курса и групп для создания Moodle-фикстур. */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/group/lib.php');
    }

    /** Обход включает секцию 0, вложенные подразделы и порядок после перемещения. */
    public function test_linear_order_across_nested_subsections(): void {
        $course = $this->create_course();
        $actor = $this->assignment_users(1)[0];
        $a = $this->create_lesson('A', ['z' => 'First A', 'a' => null, 'm' => 'Last A'], section: 0);
        $e = $this->create_lesson('E', section: 1);
        $subsection = $this->create_subsection(1);
        $b = $this->create_lesson('B', ['first' => 'First B', 'last' => 'Last B'], section: $subsection);
        $nested = $this->create_subsection($subsection);
        $c = $this->create_lesson('C', section: $nested);
        $this->getDataGenerator()->create_module('page', [
            'course' => $this->courseid, 'section' => $subsection, 'name' => 'Ordinary Moodle page',
        ]);
        $d = $this->create_lesson('D', section: $subsection);
        $f = $this->create_lesson('F', section: 2);

        // Созданный позднее подраздел расположен до E, а не после него.
        $owner = get_fast_modinfo($course)->get_section_info($subsection)->get_component_instance();
        self::assertNotNull($owner);
        self::assertTrue(formatactions::cm($course)->move_before((int) $owner->get_cm()->id, $e));

        $this->setUser($actor);
        $this->assert_targets($this->prepare($a), null, ['page', $a, 'a']);
        $this->assert_targets($this->prepare($a, 'a'), ['page', $a, 'z'], ['page', $a, 'm']);
        $this->assert_targets($this->prepare($a, 'm'), ['page', $a, 'a'], ['lesson', $b, 'first']);
        $this->assert_targets($this->prepare($b), ['lesson', $a, 'm'], ['page', $b, 'last']);
        $this->assert_targets($this->prepare($b, 'last'), ['page', $b, 'first'], ['lesson', $c, 'only']);
        $this->assert_targets($this->prepare($c), ['lesson', $b, 'last'], ['lesson', $d, 'only']);
        $this->assert_targets($this->prepare($d), ['lesson', $c, 'only'], ['lesson', $e, 'only']);
        $this->assert_targets($this->prepare($e), ['lesson', $d, 'only'], ['lesson', $f, 'only']);
        $this->assert_targets($this->prepare($f), ['lesson', $e, 'only'], null);

        $this->setAdminUser();
        self::assertTrue(formatactions::cm($course)->move_before($d, $b));
        $this->setUser($actor);
        $this->assert_targets($this->prepare($a, 'm'), ['page', $a, 'a'], ['lesson', $d, 'only']);
        $this->assert_targets($this->prepare($c), ['lesson', $b, 'last'], ['lesson', $e, 'only']);
    }

    /** Фиксирует раздельный допуск для группы, роли, скрытия, раздела, stealth и удаления. */
    public function test_inaccessible_and_unpublished_candidates_are_skipped(): void {
        global $DB;

        set_config('allowstealth', 1);
        $course = $this->create_course();
        [$actor, $member] = $this->assignment_users(2);
        $group = $this->assignment_group([$member]);
        $start = $this->create_lesson('Start', section: 0);
        $hidden = $this->create_lesson('Hidden', section: 0);
        $stealth = $this->create_lesson('Stealth', section: 0);
        $forbidden = $this->create_lesson('Forbidden', section: 0);
        $deleting = $this->create_lesson('Deleting', section: 0);
        $this->create_lesson('Unpublished', section: 0, published: false);
        $this->create_lesson('No pages', [], section: 0);
        $restricted = $this->create_lesson('Group only', section: 0);
        $this->create_lesson('Hidden section', section: 1);
        $subsection = $this->create_subsection(1);
        $hiddenchild = $this->create_lesson('Hidden subsection child', section: $subsection);
        $end = $this->create_lesson('End', section: 2);

        $actions = formatactions::cm($course);
        self::assertTrue($actions->set_visibility($hidden, 0));
        self::assertTrue($actions->set_visibility($stealth, 1, 0));
        formatactions::section($course)->set_visibility(get_fast_modinfo($course)->get_section_info(1), false);
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/smoothlingua:view', CAP_PROHIBIT, $studentrole, module_context::instance($forbidden)->id);
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $deleting]);
        $DB->set_field('course_modules', 'availability', json_encode(
            tree::get_root_json([group_condition::get_json($group)]),
            JSON_THROW_ON_ERROR,
        ), ['id' => $restricted]);
        rebuild_course_cache($this->courseid, true);

        $this->setUser($actor);
        $modinfo = get_fast_modinfo($course);
        self::assertNotEmpty($modinfo->get_cm($restricted)->availableinfo);
        self::assertTrue($modinfo->get_cm($stealth)->is_stealth());
        self::assertTrue($modinfo->get_cm($stealth)->uservisible);
        $section = $modinfo->get_cm($hiddenchild)->get_section_info();
        self::assertFalse($section->uservisible);
        $this->assert_targets($this->prepare($stealth), ['lesson', $start, 'only'], ['lesson', $end, 'only']);
        $this->assert_targets($this->prepare($start), null, ['lesson', $end, 'only']);
        $this->assert_targets($this->prepare($end), ['lesson', $start, 'only'], null);

        $this->setUser($member);
        $this->assert_targets($this->prepare($start), null, ['lesson', $restricted, 'only']);
        $this->assert_targets($this->prepare($end), ['lesson', $restricted, 'only'], null);

        $this->setUser($this->teacherid);
        $this->assert_targets($this->prepare($start), null, ['lesson', $hidden, 'only']);
        $this->assert_targets($this->prepare($hidden), ['lesson', $start, 'only'], ['lesson', $stealth, 'only']);
        $context = course_context::instance($this->courseid);
        role_switch($studentrole, $context);
        try {
            // После переключения роли штатный маршрут Moodle открывает урок новым запросом.
            get_fast_modinfo($this->courseid, 0, true);
            $hiddencontext = module_context::instance($hidden);
            self::assertTrue(has_capability('mod/smoothlingua:view', $hiddencontext));
            self::assertFalse(has_capability('moodle/course:viewhiddenactivities', $hiddencontext));
            self::assertFalse(get_fast_modinfo($this->courseid)->get_cm($hidden)->uservisible);
            $this->assert_targets($this->prepare($start), null, ['lesson', $end, 'only']);
        } finally {
            role_switch(0, $context);
            get_fast_modinfo($this->courseid, 0, true);
        }

        $this->setUser($actor);
        $this->expectException(require_login_exception::class);
        $this->prepare($forbidden);
    }

    /** По межурочной ссылке открывается точный разрешённый край, включая пустой авторский лист. */
    public function test_edges_are_resolved_using_target_variant_access(): void {
        $this->create_course();
        $actor = $this->assignment_users(1)[0];
        $a = $this->create_lesson('Previous lesson', ['only' => null, 'private' => 'Restricted end']);
        $this->close_variant_page('private');
        $this->create_lesson('No admitted pages', ['private' => 'Restricted lesson']);
        $this->close_variant_page('private');
        $b = $this->create_lesson('Current lesson');
        $c = $this->create_lesson('Next lesson', ['private' => 'Restricted start', 'only' => 'Admitted start']);
        $this->close_variant_page('private');

        $this->setUser($actor);
        $prepared = $this->prepare($b);
        $this->assert_targets($prepared, ['lesson', $a, 'only'], ['lesson', $c, 'only']);
        $previous = $this->open_target($prepared['footernavigation']['previous']);
        self::assertSame('only', $previous['page']['sourceid']);
        self::assertSame([], $previous['page']['nodes']);
        $next = $this->open_target($prepared['footernavigation']['next']);
        self::assertSame('only', $next['page']['sourceid']);
        self::assertSame([], $next['page']['selectedchoices']);
        self::assertSame([], $next['page']['assignmentchoices'] ?? []);

        try {
            $this->prepare($c, 'private');
            self::fail('Закрытая страница открылась по прямому локатору.');
        } catch (moodle_exception $exception) {
            self::assertSame('mod_smoothlingua', $exception->module);
            self::assertSame('lessonpagenotfound', $exception->errorcode);
        }
    }

    /** Изменение подписи и доступности соседнего урока меняет navkey при прежнем списке страниц. */
    public function test_navigation_key_follows_neighbour_changes(): void {
        global $DB;

        $course = $this->create_course();
        $actor = $this->assignment_users(1)[0];
        $start = $this->create_lesson('Start');
        $next = $this->create_lesson('Next');
        $this->setUser($actor);
        $before = $this->prepare($start);
        $this->assert_targets($before, null, ['lesson', $next, 'only']);
        self::assertSame(
            get_string('lessonnextlesson', 'mod_smoothlingua', 'Next'),
            $before['footernavigation']['next']['label'],
        );

        $this->setAdminUser();
        $DB->set_field('smoothlingua_content', 'title', 'New title', ['id' => $this->contentid]);
        $this->setUser($actor);
        $renamed = $this->prepare($start);
        self::assertSame($before['pages'], $renamed['pages']);
        self::assertNotSame($before['page']['navkey'], $renamed['page']['navkey']);
        $this->assert_targets($renamed, null, ['lesson', $next, 'only']);
        self::assertSame(
            get_string('lessonnextlesson', 'mod_smoothlingua', 'New title'),
            $renamed['footernavigation']['next']['label'],
        );

        $this->setAdminUser();
        self::assertTrue(formatactions::cm($course)->set_visibility($next, 0));
        $this->setUser($actor);
        $removed = $this->prepare($start);
        self::assertSame($renamed['pages'], $removed['pages']);
        self::assertNotSame($renamed['page']['navkey'], $removed['page']['navkey']);
        $this->assert_targets($removed, null, null);
    }

    /** Один урок из одноимённых источников в разных курсах не получает межкурсовые ссылки. */
    public function test_single_lesson_is_isolated_from_same_source_in_another_course(): void {
        $first = $this->create_course();
        $actor = $this->assignment_users(1)[0];
        $lesson = $this->create_lesson('Same lesson');
        $second = $this->create_course();
        self::assertTrue($this->getDataGenerator()->enrol_user($actor, $second->id, 'student'));
        $copy = $this->create_lesson('Same lesson');

        $this->setUser($actor);
        $this->courseid = (int) $first->id;
        $this->assert_targets($this->prepare($lesson), null, null);
        $this->courseid = (int) $second->id;
        $this->assert_targets($this->prepare($copy), null, null);
    }

    /** Пустой опубликованный урок не предлагает перескочить к произвольному соседу. */
    public function test_empty_current_lesson_has_no_targets(): void {
        $this->create_course();
        $actor = $this->assignment_users(1)[0];
        $this->create_lesson('Previous');
        $empty = $this->create_lesson('Empty', []);
        $this->create_lesson('Next');

        $this->setUser($actor);
        $prepared = $this->prepare($empty);
        self::assertNull($prepared['page']);
        $this->assert_targets($prepared, null, null);
    }

    /** Создаёт штатный Topics с секциями 0, 1 и 2 и преподавателем для команд назначения. */
    private function create_course(): \stdClass {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['format' => 'topics', 'numsections' => 2]);
        $this->courseid = (int) $course->id;
        $this->teacherid = (int) $generator->create_user()->id;
        self::assertTrue($generator->enrol_user($this->teacherid, $this->courseid, 'editingteacher'));
        return $course;
    }

    /** Возвращает номер делегированной секции, а не ID экземпляра или CM. */
    private function create_subsection(int $parent): int {
        $subsection = $this->getDataGenerator()->create_module('subsection', [
            'course' => $this->courseid, 'section' => $parent,
        ]);
        $section = get_fast_modinfo($this->courseid)->get_cm($subsection->cmid)->get_delegated_section_info();
        self::assertNotNull($section);
        return (int) $section->sectionnum;
    }

    /**
     * Создаёт CM и при необходимости записывает опубликованную ревизию для настоящего snapshot.
     *
     * @param string $source Исходный идентификатор и авторское название.
     * @param array<string,?string> $pages Страницы в авторском порядке.
     * @param int $section Номер секции, включая делегированные.
     * @param bool $published Есть ли активная ревизия.
     * @return int Идентификатор CM.
     */
    private function create_lesson(
        string $source,
        array $pages = ['only' => 'Only page'],
        int $section = 0,
        bool $published = true,
    ): int {
        global $DB;

        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->courseid, 'sourceid' => $source, 'sourcekey' => identity::lesson_key($source),
        ]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $this->courseid, 'lessonid' => $this->lessonid, 'name' => 'Administrative ' . $source,
            'intro' => '', 'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $this->cmid = (int) add_course_module((object) [
            'course' => $this->courseid, 'instance' => $instanceid, 'visible' => 1, 'groupmode' => VISIBLEGROUPS,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($this->courseid, $this->cmid, $section, null, 'smoothlingua');
        if ($published) {
            $this->publish_pages($source, $pages);
        }
        return $this->cmid;
    }

    /**
     * Записывает строки ревизии в обратном порядке вставки при сохранении авторского индекса.
     *
     * @param string $title Заголовок публикации.
     * @param array<string,?string> $pages Страницы в авторском порядке.
     */
    private function publish_pages(string $title, array $pages): void {
        global $DB;

        $this->contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $this->lessonid, 'version' => 1, 'formatversion' => '1.0', 'renderformat' => 'multifill',
            'title' => $title, 'linecount' => 1, 'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ]);
        $indices = array_flip(array_keys($pages));
        foreach (array_reverse($pages, true) as $id => $pagetitle) {
            $DB->insert_record('smoothlingua_page', [
                'contentid' => $this->contentid, 'sourceid' => text_storage::encode($id), 'sourcekey' => hash('sha256', $id),
                'sortindex' => $indices[$id], 'title' => $pagetitle,
            ]);
        }
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $this->contentid, ['id' => $this->lessonid]);
    }

    /** Закрывает содержащую лишь вариант страницу через действительную команду преподавателя. */
    private function close_variant_page(string $source): void {
        global $DB, $USER;

        $pageid = (int) $DB->get_field('smoothlingua_page', 'id', [
            'contentid' => $this->contentid, 'sourcekey' => hash('sha256', $source),
        ], MUST_EXIST);
        $nodes = [
            ['scope', 'variants', null],
            ['alpha', 'variant', 'scope', null, 'First role'],
            ['text', 'text', 'alpha'],
            ['beta', 'variant', 'scope', null, 'Second role'],
        ];
        $placements = [];
        $nodeids = [];
        foreach ($nodes as $index => $node) {
            [$id, , $parent] = $node;
            $nodeids[$id] = $this->assignment_node($id, false);
            $placements[$id] = $this->place_assignment_node(
                $this->contentid, $pageid, $nodeids[$id], $parent === null ? null : $placements[$parent], $index, $node,
            );
        }
        $prioruser = (int) $USER->id;
        $this->setUser($this->teacherid);
        $result = $this->apply_assignment($this->assignment_command($nodeids['scope'], 'pair', waitconfirmed: true));
        self::assertSame('saved', $result['status']);
        $this->setUser($prioruser);
    }

    /**
     * Вызывает принятие страницы тем же методом, что и GET, с новым modinfo текущего пользователя.
     *
     * @param int $cmid Элемент урока.
     * @param string|null $source Необязательный исходный идентификатор страницы.
     * @return array Принятая модель страницы.
     */
    private function prepare(int $cmid, ?string $source = null): array {
        $query = $source === null ? [] : ['page' => hash('sha256', $source)];
        return $this->open_route($cmid, $query);
    }

    /**
     * Повторно применяет обычный допуск по точным координатам выданной ссылки.
     *
     * @param array{kind:string,url:string,label:string} $target Выданная ссылка.
     * @return array Принятая модель страницы.
     */
    private function open_target(array $target): array {
        $params = (new moodle_url($target['url']))->params();
        return $this->open_route((int) $params['id'], $params);
    }

    /**
     * Получает проектируемый результат с нативным модульным контекстом.
     *
     * @param int $cmid Элемент урока.
     * @param array<string,string> $query Параметры маршрута.
     * @return array Принятая модель страницы.
     */
    private function open_route(int $cmid, array $query): array {
        global $USER;

        $cm = get_fast_modinfo($this->courseid)->get_cm($cmid);
        return page_view::prepare($cm, module_context::instance($cmid), (int) $USER->id, page_view::parse_request($query));
    }

    /**
     * Сравнивает обе стороны, вид цели и точный SHA-256 исходного листа.
     *
     * @param array $prepared Принятая модель страницы.
     * @param array{string,int,string}|null $previous Предыдущая цель.
     * @param array{string,int,string}|null $next Следующая цель.
     */
    private function assert_targets(array $prepared, ?array $previous, ?array $next): void {
        self::assertArrayHasKey('footernavigation', $prepared);
        $footer = $prepared['footernavigation'];
        self::assertIsArray($footer);
        $view = new moodle_url('/mod/smoothlingua/view.php');
        foreach (['previous' => $previous, 'next' => $next] as $side => $expected) {
            self::assertArrayHasKey($side, $footer);
            $target = $footer[$side];
            if ($expected === null) {
                self::assertNull($target, $side);
                continue;
            }
            [$kind, $cmid, $source] = $expected;
            self::assertIsArray($target, $side);
            self::assertEqualsCanonicalizing(['kind', 'url', 'label'], array_keys($target), $side);
            self::assertSame($kind, $target['kind'], $side);
            self::assertIsString($target['url'], $side);
            $url = new moodle_url($target['url']);
            self::assertSame($view->out_omit_querystring(), $url->out_omit_querystring(true), $side);
            $query = $url->params();
            ksort($query);
            self::assertSame(['id' => (string) $cmid, 'page' => hash('sha256', $source)], $query, $side);
            self::assertIsString($target['label'], $side);
            self::assertNotSame('', $target['label'], $side);
        }
    }
}
