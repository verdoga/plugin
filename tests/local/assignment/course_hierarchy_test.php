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
use context_course;
use core\exception\moodle_exception;
use core_courseformat\formatactions;
use mod_smoothlingua\local\content\reader;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/assignment_fixture.php');

/**
 * Проверяет физический путь Moodle и области опубликованного дерева.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(course_hierarchy::class)]
final class course_hierarchy_test extends advanced_testcase {
    use assignment_fixture;

    /** Перенос подраздела и урока немедленно меняет физический путь. */
    public function test_live_path_follows_subsection_and_lesson_moves(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity();
        $this->publish_assignment_revision([['exercise', 'task', null]]);
        $generator = $this->getDataGenerator();
        $first = (int) $generator->create_course_section(['course' => $this->courseid, 'section' => 1])->id;
        $second = (int) $generator->create_course_section(['course' => $this->courseid, 'section' => 2])->id;
        $subsection = $generator->create_module('subsection', ['course' => $this->courseid, 'section' => 1]);
        $course = get_course($this->courseid);
        $general = (int) get_fast_modinfo($course)->get_section_info(0, MUST_EXIST)->id;
        $subsectioncm = get_fast_modinfo($course)->get_cm((int) $subsection->cmid);
        $delegate = (int) $subsectioncm->get_delegated_section_info()->id;

        $moves = formatactions::cm($course);
        self::assertTrue($moves->move_end_section($this->cmid, $delegate));
        $this->assert_lesson_path([$first, $delegate], ['section', 'subsection']);
        self::assertTrue($moves->move_end_section((int) $subsectioncm->id, $second));
        $this->assert_lesson_path([$second, $delegate], ['section', 'subsection']);
        self::assertTrue($moves->move_end_section((int) $subsectioncm->id, $general));
        $this->assert_lesson_path([$general, $delegate], ['section', 'subsection']);
        self::assertTrue($moves->move_end_section($this->cmid, $general));
        $this->assert_lesson_path([$general], ['section']);
    }

    /** Обычная работа получает области блока и задания в их авторском порядке. */
    public function test_work_path_uses_stable_owner_and_ancestor_ids(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity();
        $nodes = $this->publish_assignment_revision([
            ['alternatives', 'variants', null, null, 'Alternatives'],
            ['first', 'variant', 'alternatives', null, 'First'],
            ['exercise', 'task', 'first'],
            ['embedded', 'question', 'exercise'],
            ['second', 'variant', 'alternatives', null, 'Second'],
            ['standalone', 'question', 'second'],
        ]);
        $cm = $this->assignment_cm();
        $publication = reader::read_display_publication($cm);
        self::assertNotNull($publication);
        $lesson = course_hierarchy::lesson_path($cm);
        $expected = [...array_column($lesson, 'scopeid'), $nodes['alternatives']];

        foreach (['exercise', 'standalone'] as $name) {
            $path = course_hierarchy::work_path($cm, $publication, $nodes[$name]);
            self::assertSame([...$expected, $nodes[$name]], array_column($path, 'scopeid'));
            self::assertSame(['variants', 'task'], array_slice(array_column($path, 'level'), -2));
        }
        $blockpath = course_hierarchy::work_path($cm, $publication, $nodes['alternatives']);
        self::assertSame($expected, array_column($blockpath, 'scopeid'));
    }

    /** Просмотр области курса не принимает раздел соседнего курса. */
    public function test_foreign_section_cannot_be_selected(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity();
        $other = $this->getDataGenerator()->create_course();
        $foreign = (int) get_fast_modinfo($other)->get_section_info(0, MUST_EXIST)->id;

        $this->expectException(moodle_exception::class);
        course_hierarchy::for_scope(context_course::instance($this->courseid), 'section', $foreign);
    }

    /** Редактор не может выбрать вложенный виджет как самостоятельную работу. */
    public function test_nested_widget_cannot_be_selected_as_rule_scope(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity();
        $nodes = $this->publish_assignment_revision([
            ['exercise', 'task', null],
            ['embedded', 'question', 'exercise'],
        ]);

        $this->expectException(moodle_exception::class);
        course_hierarchy::for_scope(context_course::instance($this->courseid), 'node', $nodes['embedded']);
    }

    /**
     * Сверяет стабильные уровни и фактические ID после каждого перемещения.
     *
     * @param list<int> $sectionids Разделы на ожидаемом пути.
     * @param list<string> $levels Уровни ожидаемых разделов.
     */
    private function assert_lesson_path(array $sectionids, array $levels): void {
        $path = course_hierarchy::lesson_path($this->assignment_cm());
        self::assertSame([$this->courseid, ...$sectionids, $this->lessonid], array_column($path, 'scopeid'));
        self::assertSame(['course', ...$levels, 'lesson'], array_column($path, 'level'));
        self::assertSame(['course', ...array_fill(0, count($levels), 'section'), 'lesson'], array_column($path, 'scopekind'));
    }
}
