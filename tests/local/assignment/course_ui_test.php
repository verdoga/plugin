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

namespace mod_smoothlingua\local\assignment;

use advanced_testcase;
use core\context\course as course_context;
use core\context\module;
use core\exception\moodle_exception;
use core\exception\required_capability_exception;
use core\navigation\navigation_node;
use core\url;
use core_courseformat\formatactions;
use mod_smoothlingua\event\assignment_settings_changed;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\output\assignment_table;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * Проверяет границы курсовых страниц и аргументы штатного фрагмента Moodle.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class course_ui_test extends advanced_testcase {
    /** Курсовое право настройки речевой практики. */
    private const string SPEAKING = 'mod/smoothlingua:manageassignments';
    /** Курсовое право настройки взаимопроверки. */
    private const string PEER = 'mod/smoothlingua:managepeerassignments';
    /** Общий узел навигации для обеих страниц. */
    private const string NAVKEY = 'smoothlingua_assignments';

    /** Загружает точки входа Moodle и включает восстановление изменений теста. */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/smoothlingua/lib.php');
    }

    /** Проверяет регистрацию курсовых прав и штатных настроек состава элемента. */
    public function test_capabilities_and_group_support_are_registered(): void {
        foreach ([self::SPEAKING, self::PEER] as $name) {
            $capability = get_capability_info($name);
            self::assertNotNull($capability, $name);
            self::assertSame(CONTEXT_COURSE, (int) $capability->contextlevel);
            self::assertSame('write', $capability->captype);
        }
        self::assertTrue(plugin_supports('mod', 'smoothlingua', FEATURE_GROUPS));
        self::assertTrue(plugin_supports('mod', 'smoothlingua', FEATURE_GROUPINGS));
    }

    /** @return array<string, array{string, ?string, ?string}> Роль, локальное право и ожидаемая страница. */
    public static function navigation_cases(): array {
        return [
            'editingteacher' => ['editingteacher', null, 'assignments.php'],
            'manager' => ['manager', null, 'assignments.php'],
            'speaking only' => ['student', self::SPEAKING, 'assignments.php'],
            'peer only' => ['student', self::PEER, 'peerassignments.php'],
            'neither capability' => ['student', null, null],
        ];
    }

    /** Штатный callback добавляет один узел настройки с адресом разрешённой страницы курса. */
    #[DataProvider('navigation_cases')]
    public function test_navigation_points_to_allowed_course_page(string $role, ?string $grant, ?string $page): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $course->id, $role);
        if ($grant !== null) {
            $this->grant_to_students($course, $grant);
        }
        $this->setUser($user);
        $context = course_context::instance($course->id);
        self::assertSame($role !== 'student' || $grant === self::SPEAKING, has_capability(self::SPEAKING, $context));
        self::assertSame($role !== 'student' || $grant === self::PEER, has_capability(self::PEER, $context));

        $nodes = $this->assignment_navigation($course);
        self::assertCount($page === null ? 0 : 1, $nodes);
        if ($page === null) {
            return;
        }

        $node = $nodes[0];
        self::assertSame(self::NAVKEY, $node->key);
        self::assertSame(navigation_node::TYPE_SETTING, $node->type);
        self::assertInstanceOf(url::class, $node->action);
        $expected = new url('/mod/smoothlingua/' . $page, ['id' => $course->id]);
        self::assertSame($expected->out(false), $node->action->out(false));
    }

    /** Право в одном курсе не открывает пункт в соседнем курсе, а гостю и главной странице пункт недоступен. */
    public function test_navigation_is_limited_to_authorised_regular_course(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $other = $generator->create_course();
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $course->id, 'student');
        $generator->enrol_user($user->id, $other->id, 'student');
        $this->grant_to_students($course, self::PEER);

        $this->setUser($user);
        self::assertCount(1, $this->assignment_navigation($course));
        self::assertCount(0, $this->assignment_navigation($other));

        $this->setGuestUser();
        self::assertCount(0, $this->assignment_navigation($course));

        $this->setAdminUser();
        self::assertCount(0, $this->assignment_navigation(get_site()));
    }

    /** Ролевой доступ к взаимопроверке действует самостоятельно даже при пустом курсе. */
    public function test_peer_permission_does_not_open_speaking_settings(): void {
        [$course, $userid] = $this->enrol_speaking_or_peer_manager(self::PEER);
        $context = course_context::instance($course->id);
        $rules = peer_rules::read($context, 'course', (int) $course->id, 0, 10);
        self::assertSame(0, $rules['total']);

        $this->expectException(required_capability_exception::class);
        config::list_targets((int) $course->id, $userid, [], 0, 10);
    }

    /** Ролевой доступ к речевой практике действует самостоятельно даже при пустом курсе. */
    public function test_speaking_permission_does_not_open_peer_settings(): void {
        [$course, $userid] = $this->enrol_speaking_or_peer_manager(self::SPEAKING);
        $context = course_context::instance($course->id);
        $targets = config::list_targets((int) $course->id, $userid, [], 0, 10);
        self::assertSame(0, $targets['total']);

        $this->expectException(required_capability_exception::class);
        peer_rules::read($context, 'course', (int) $course->id, 0, 10);
    }

    /** Доступ к уроку и все фильтры применяются перед подсчётом строк и разбивкой на страницы. */
    public function test_target_filters_use_actual_section_and_visible_count(): void {
        [$course, $userid] = $this->enrol_speaking_or_peer_manager(self::SPEAKING);
        $courseid = (int) $course->id;
        $this->setAdminUser();
        $this->getDataGenerator()->create_course_section(['course' => $courseid, 'section' => 1]);
        $section = $this->publish_speaking_lesson($courseid, 'Section speaking', 1);
        $hidden = $this->publish_speaking_lesson($courseid, 'Hidden speaking', 0);
        $denied = $this->publish_speaking_lesson($courseid, 'Denied speaking', 0);
        $general = $this->publish_speaking_lesson($courseid, 'General speaking', 0);
        set_coursemodule_visible($hidden['cmid'], 0);
        assign_capability('mod/smoothlingua:view', CAP_PROHIBIT, $this->student_role_id(), module::instance($denied['cmid'])->id);
        $this->setUser($userid);

        $first = config::list_targets($courseid, $userid, [], 0, 1);
        $second = config::list_targets($courseid, $userid, [], 1, 1);
        self::assertSame(2, $first['total']);
        self::assertSame(2, $second['total']);
        self::assertSame([$general['nodeid']], array_column($first['rows'], 'nodeid'));
        self::assertSame([$section['nodeid']], array_column($second['rows'], 'nodeid'));

        $generalid = (int) get_fast_modinfo($courseid, $userid)->get_section_info(0)->id;
        $filters = ['sectionid' => $generalid, 'kind' => 'speaking', 'mode' => 'individual', 'state' => 'default_individual'];
        $result = config::list_targets($courseid, $userid, $filters, 0, 1);
        self::assertSame(1, $result['total']);
        self::assertSame([$general['cmid']], array_column($result['rows'], 'cmid'));

        $filters['state'] = 'explicit_individual';
        $empty = config::list_targets($courseid, $userid, $filters, 0, 1);
        self::assertSame(0, $empty['total']);
        self::assertSame([], $empty['rows']);
    }

    /** Доступный по ссылке урок скрытого раздела не участвует в каталоге и настройке. */
    public function test_stealth_lesson_requires_a_visible_section_for_configuration(): void {
        global $DB;

        [$course, $userid] = $this->enrol_speaking_or_peer_manager(self::SPEAKING);
        $courseid = (int) $course->id;
        $this->setAdminUser();
        $this->getDataGenerator()->create_course_section(['course' => $courseid, 'section' => 1]);
        $lesson = $this->publish_speaking_lesson($courseid, 'Stealth speaking', 1);
        $neighbour = $this->publish_speaking_lesson($courseid, 'Visible speaking', 0);
        $this->setUser($userid);
        $before = config::list_targets($courseid, $userid, [], 0, 10);
        $row = array_column($before['rows'], null, 'nodeid')[$lesson['nodeid']];
        $lessonid = $row['lessonid'];
        $command = [
            'nodeid' => $lesson['nodeid'], 'expected' => $row['expected'], 'operation' => 'individual', 'groupids' => [],
        ];
        [$preview] = config::preview($courseid, $userid, [$command]);
        self::assertSame('ready', $preview['status']);

        $section = get_fast_modinfo($courseid)->get_section_info(1);
        formatactions::section($courseid)->set_visibility($section, false);
        formatactions::cm($courseid)->set_visibility($lesson['cmid'], 1, 0);
        $cm = get_fast_modinfo($courseid, $userid)->get_cm($lesson['cmid']);
        self::assertTrue($cm->is_stealth());
        self::assertTrue($cm->uservisible);
        self::assertFalse($cm->get_section_info()->uservisible);

        $listed = config::list_targets($courseid, $userid, [], 0, 10);
        self::assertSame(1, $listed['total']);
        self::assertSame([$neighbour['nodeid']], array_column($listed['rows'], 'nodeid'));
        $options = config::filter_options($courseid, $userid);
        self::assertArrayNotHasKey($lessonid, $options['lessonid']);
        self::assertArrayNotHasKey((int) $section->id, $options['sectionid']);
        try {
            config::list_targets($courseid, $userid, ['lessonid' => $lessonid], 0, 10);
            self::fail('Скрытый путь принят фильтром урока.');
        } catch (moodle_exception $exception) {
            self::assertSame('assignmentinvalidfilter', $exception->errorcode);
        }

        [$deniedpreview] = config::preview($courseid, $userid, [$command]);
        self::assertSame('denied', $deniedpreview['status']);
        self::assertNull($deniedpreview['confirmtoken']);
        $events = $this->redirectEvents();
        try {
            [$deniedapply] = config::apply($courseid, $userid, [[
                'nodeid' => $lesson['nodeid'], 'confirmtoken' => $preview['confirmtoken'],
            ]]);
            self::assertSame('denied', $deniedapply['status']);
            self::assertSame([], $deniedapply['bindings']);
            self::assertFalse($DB->record_exists('smoothlingua_groupcfg', ['nodeid' => $lesson['nodeid']]));
            self::assertEmpty(array_filter(
                $events->get_events(),
                static fn($event): bool => $event instanceof assignment_settings_changed,
            ));
        } finally {
            $events->close();
        }

        formatactions::section($courseid)->set_visibility(get_fast_modinfo($courseid)->get_section_info(1), true);
        $visible = config::list_targets($courseid, $userid, ['lessonid' => $lessonid], 0, 10);
        self::assertSame([$lesson['nodeid']], array_column($visible['rows'], 'nodeid'));
        self::assertArrayHasKey($lessonid, config::filter_options($courseid, $userid)['lessonid']);
        [$restored] = config::preview($courseid, $userid, [$command]);
        self::assertSame('ready', $restored['status']);
    }

    /** Старая строка preview использует текущую видимость группы только в своём модуле. */
    public function test_saved_preview_hides_group_name_when_only_other_module_can_show_it(): void {
        [$course, $userid] = $this->enrol_speaking_or_peer_manager(self::SPEAKING);
        $courseid = (int) $course->id;
        $this->setAdminUser();
        $separate = $this->publish_speaking_lesson($courseid, 'Separate lesson', 0);
        $visible = $this->publish_speaking_lesson($courseid, 'Visible lesson', 0);
        formatactions::cm($courseid)->set_groupmode($separate['cmid'], SEPARATEGROUPS);
        formatactions::cm($courseid)->set_groupmode($visible['cmid'], VISIBLEGROUPS);
        $this->grant_to_students($course, 'moodle/site:accessallgroups');
        $generator = $this->getDataGenerator();
        $group = $generator->create_group(['courseid' => $courseid, 'name' => 'Pair visible in another module']);
        for ($i = 0; $i < 2; $i++) {
            $participant = $generator->create_user();
            $generator->enrol_user($participant->id, $courseid, 'student');
            groups_add_member($group, $participant);
        }
        $this->setUser($userid);
        $rows = config::list_targets($courseid, $userid, [], 0, 10)['rows'];
        $commands = array_map(static fn(array $row): array => [
            'nodeid' => $row['nodeid'], 'expected' => $row['expected'],
            'mode' => 'pair', 'operation' => 'add', 'groupids' => [(int) $group->id],
        ], $rows);
        $preview = config::preview($courseid, $userid, $commands);
        self::assertSame([[(int) $group->id], [(int) $group->id]], array_column($preview, 'add'));

        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $this->student_role_id(), module::instance($separate['cmid'])->id);
        $this->setUser($userid);
        $targets = array_column(config::list_targets($courseid, $userid, [], 0, 10)['rows'], null, 'nodeid');
        $html = \Dom\HTMLDocument::createFromString('<!doctype html>' . assignment_table::preview($preview, $targets));
        $restricted = $html->querySelector('tr[data-nodeid="' . $separate['nodeid'] . '"]')->textContent;
        $unrestricted = $html->querySelector('tr[data-nodeid="' . $visible['nodeid'] . '"]')->textContent;
        self::assertStringNotContainsString($group->name, $restricted);
        self::assertStringContainsString(get_string('assignmentgroupunavailable', 'mod_smoothlingua'), $restricted);
        self::assertStringContainsString($group->name, $unrestricted);
    }

    /** Другой курс и отсутствующий раздел неразличимы на границе фильтра. */
    public function test_foreign_section_filter_does_not_reveal_existence(): void {
        global $DB;

        [$course, $userid] = $this->enrol_speaking_or_peer_manager(self::SPEAKING);
        $other = $this->getDataGenerator()->create_course();
        $foreign = (int) get_fast_modinfo($other)->get_section_info(0)->id;
        $missing = (int) $DB->get_field_sql('SELECT MAX(id) FROM {course_sections}') + 1;
        $errors = [];
        foreach ([$foreign, $missing] as $sectionid) {
            try {
                config::list_targets((int) $course->id, $userid, ['sectionid' => $sectionid], 0, 10);
                self::fail('Недопустимый раздел принят фильтром.');
            } catch (moodle_exception $exception) {
                $errors[] = [$exception->errorcode, $exception->getMessage()];
            }
        }
        self::assertSame($errors[0], $errors[1]);
    }

    /** Разборщик Fragment передаёт карту состава в маршрут вместе с выбором ветви. */
    public function test_managed_fragment_preserves_assignment_selection(): void {
        [$route, $pick] = \smoothlingua_parse_managed_fragment(self::managed_fragment_arguments() + ['assignment' => '12.41,9.52']);
        self::assertSame([12 => 3], $route['choices']);
        $assignments = $route['assignments'];
        ksort($assignments, SORT_NUMERIC);
        self::assertSame([9 => 52, 12 => 41], $assignments);
        self::assertSame(12, $pick['block']);
        self::assertSame(3, $pick['branch']);
    }

    /** Строковый транспорт Moodle не допускает повторного выбора состава одной цели. */
    public function test_managed_fragment_rejects_duplicate_assignment_targets(): void {
        $this->expectException(moodle_exception::class);
        \smoothlingua_parse_managed_fragment(self::managed_fragment_arguments() + ['assignment' => '12.41,12.52']);
    }

    /** @return array<string, string> Согласованные координаты штатного фрагмента. */
    private static function managed_fragment_arguments(): array {
        return [
            'page' => str_repeat('a', 64), 'variant' => '12.3', 'block' => '12', 'branch' => '3',
            'keepkey' => str_repeat('b', 64), 'navkey' => str_repeat('c', 64), 'viewnonce' => str_repeat('d', 32),
        ];
    }

    /** @return list<navigation_node> Пункты навигации к страницам настройки назначений курса. */
    private function assignment_navigation(stdClass $course): array {
        $navigation = navigation_node::create('Course settings');
        \mod_smoothlingua_extend_navigation_course($navigation, $course, course_context::instance($course->id));
        $paths = [
            (new url('/mod/smoothlingua/assignments.php'))->get_path(),
            (new url('/mod/smoothlingua/peerassignments.php'))->get_path(),
        ];
        $nodes = [];
        foreach ($navigation->children as $node) {
            $action = $node->action;
            if ($node->key === self::NAVKEY || ($action instanceof url && in_array($action->get_path(), $paths, true))) {
                $nodes[] = $node;
            }
        }
        return $nodes;
    }

    /** @return array{stdClass, int} Курс и текущий пользователь с одним выданным правом. */
    private function enrol_speaking_or_peer_manager(string $capability): array {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['format' => 'topics']);
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $course->id, 'student');
        $this->grant_to_students($course, $capability);
        $this->setUser($user);
        return [$course, (int) $user->id];
    }

    /** Даёт редактирование только в контексте заданного курса. */
    private function grant_to_students(stdClass $course, string $capability): void {
        assign_capability($capability, CAP_ALLOW, $this->student_role_id(), course_context::instance($course->id)->id);
    }

    /** Определяет штатную роль через данные установленного Moodle. */
    private function student_role_id(): int {
        global $DB;

        return (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
    }

    /** @return array{cmid: int, nodeid: int} Размещённый Moodle CM и постоянный ID речевого задания. */
    private function publish_speaking_lesson(int $courseid, string $name, int $section): array {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/lib.php');
        $lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourceid' => text_storage::encode($name), 'sourcekey' => identity::lesson_key($name),
        ]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $courseid, 'lessonid' => $lessonid, 'name' => $name,
            'intro' => '', 'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $courseid, 'instance' => $instanceid,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($courseid, $cmid, $section);
        return ['cmid' => $cmid, 'nodeid' => $this->publish_speaking_target($lessonid, $name)];
    }

    /** Готовит минимальную текущую ревизию урока с одним самостоятельным speaking. */
    private function publish_speaking_target(int $lessonid, string $name): int {
        global $DB;

        $contentid = $DB->insert_record('smoothlingua_content', [
            'lessonid' => $lessonid, 'version' => 1, 'formatversion' => '1.0', 'renderformat' => 'multifill',
            'title' => text_storage::encode($name), 'linecount' => 1,
            'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ]);
        $pageid = $DB->insert_record('smoothlingua_page', [
            'contentid' => $contentid, 'sourceid' => text_storage::encode('page'),
            'sourcekey' => hash('sha256', 'page'), 'sortindex' => 0,
        ]);
        $nodeid = (int) $DB->insert_record('smoothlingua_node', [
            'lessonid' => $lessonid, 'sourceid' => text_storage::encode('speaking-task'),
            'sourcekey' => hash('sha256', 'speaking-task'),
        ]);
        $DB->insert_record('smoothlingua_nodecontent', [
            'nodeid' => $nodeid, 'contentid' => $contentid, 'pageid' => $pageid,
            'nodetype' => 'task', 'sortindex' => 0, 'speaking' => 1,
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $lessonid]);
        return $nodeid;
    }
}
