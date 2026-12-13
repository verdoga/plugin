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

namespace mod_smoothlingua\local\speaking;

use advanced_testcase;
use core\context\course as course_context;
use core\navigation\navigation_node;
use core\url;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет допуск к ссылке на рабочий список из курсовой навигации Moodle.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class navigation_ui_test extends advanced_testcase {
    /** @return array<string, array{string, bool}> Роль и принадлежность проверяемому курсу. */
    public static function navigation_cases(): array {
        return [
            'current course student' => ['student', true],
            'current course manager without enrolment' => ['manager', true],
            'other course student' => ['student', false],
            'other course manager without enrolment' => ['manager', false],
        ];
    }

    /** Штатная ссылка выдаётся зачисленному учащемуся или курсовому управляющему в своём курсе. */
    #[DataProvider('navigation_cases')]
    public function test_working_list_link_is_scoped_to_the_course(string $role, bool $samecourse): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/smoothlingua/lib.php');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $user = $generator->create_user();
        $grantcourse = $samecourse ? $course : $generator->create_course();
        if ($role === 'student') {
            $generator->enrol_user($user->id, $grantcourse->id, 'student');
        } else {
            $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
            role_assign($roleid, $user->id, course_context::instance($grantcourse->id)->id);
        }
        $this->setUser($user);

        $context = course_context::instance($course->id);
        self::assertSame($samecourse && $role === 'student', is_enrolled($context, $user, '', true));
        self::assertSame($samecourse && $role === 'manager', has_capability('mod/smoothlingua:manageassignments', $context));

        $navigation = navigation_node::create('Course settings');
        \mod_smoothlingua_extend_navigation_course($navigation, $course, $context);
        $expected = new url('/mod/smoothlingua/speakinglist.php', ['id' => $course->id]);
        $links = [];
        foreach ($navigation->children as $node) {
            if ($node->action instanceof url && $node->action->get_path() === $expected->get_path()) {
                $links[] = $node->action->out(false);
            }
        }
        self::assertSame($samecourse ? [$expected->out(false)] : [], $links);
    }
}
