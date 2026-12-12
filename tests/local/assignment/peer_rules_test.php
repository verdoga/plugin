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
use core\exception\required_capability_exception;
use core_courseformat\formatactions;
use mod_smoothlingua\event\peer_rule_changed;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/assignment_fixture.php');

/**
 * Проверяет настройку правил, приоритет областей и пределы доступа.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(peer_rules::class)]
final class peer_rules_test extends advanced_testcase {
    use assignment_fixture;

    /** Ближайшее решение действует отдельно для каждого ID группы. */
    public function test_local_exclusion_and_removal_keep_other_group_decisions(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity(NOGROUPS);
        $nodes = $this->publish_assignment_revision([['exercise', 'task', null], ['other', 'task', null]]);
        [$first, $second, $third] = $this->assignment_users(3);
        $alpha = $this->assignment_group([$first, $second]);
        $beta = $this->assignment_group([$first, $second]);
        $gamma = $this->assignment_group([$first, $third]);
        $this->change_rule('course', $this->courseid, $alpha, 'add');
        $this->change_rule('course', $this->courseid, $beta, 'add');
        $this->change_rule('lesson', $this->lessonid, $alpha, 'exclude');
        $this->change_rule('node', $nodes['exercise'], $gamma, 'add');

        $target = $this->rule_rows('node', $nodes['exercise']);
        self::assertSame('exclude', $target[$alpha]['effectiveaction']);
        self::assertSame($this->lessonid, $target[$alpha]['source']['scopeid']);
        self::assertNull($target[$alpha]['localaction']);
        self::assertSame('add', $target[$beta]['effectiveaction']);
        self::assertSame('course', $target[$beta]['source']['level']);
        self::assertSame('add', $target[$gamma]['localaction']);
        self::assertSame('task', $target[$gamma]['source']['level']);
        self::assertArrayNotHasKey($gamma, $this->rule_rows('node', $nodes['other']));

        $this->change_rule('lesson', $this->lessonid, $alpha, 'remove');
        $after = $this->rule_rows('node', $nodes['other']);
        self::assertSame('add', $after[$alpha]['effectiveaction']);
        self::assertSame('course', $after[$alpha]['source']['level']);
        self::assertSame('add', $after[$beta]['effectiveaction']);
    }

    /** Правило раздела остаётся на физическом ID, локальное правило следует за уроком. */
    public function test_move_applies_general_section_and_keeps_lesson_rule(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity();
        $node = $this->publish_assignment_revision([['exercise', 'task', null]])['exercise'];
        $course = get_course($this->courseid);
        $general = (int) get_fast_modinfo($course)->get_section_info(0, MUST_EXIST)->id;
        $unit = (int) $this->getDataGenerator()->create_course_section(['course' => $this->courseid, 'section' => 1])->id;
        $moves = formatactions::cm($course);
        self::assertTrue($moves->move_end_section($this->cmid, $unit));
        $students = $this->assignment_users(2);
        $original = $this->assignment_group($students);
        $inherited = $this->assignment_group($students);
        $local = $this->assignment_group($students);
        $this->change_rule('section', $unit, $original, 'add');
        $this->change_rule('section', $general, $inherited, 'add');
        $this->change_rule('lesson', $this->lessonid, $local, 'add');
        $before = $this->rule_rows('node', $node);
        self::assertArrayHasKey($original, $before);
        self::assertArrayNotHasKey($inherited, $before);

        self::assertTrue($moves->move_end_section($this->cmid, $general));
        $after = $this->rule_rows('node', $node);
        self::assertArrayNotHasKey($original, $after);
        self::assertSame($general, $after[$inherited]['source']['scopeid']);
        self::assertSame('section', $after[$inherited]['source']['level']);
        self::assertSame($this->lessonid, $after[$local]['source']['scopeid']);
        self::assertSame('lesson', $after[$local]['source']['level']);
    }

    /** Допуск третьего участника после предпросмотра делает команду устаревшей. */
    public function test_changed_membership_invalidates_confirmation(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity();
        $this->publish_assignment_revision([['exercise', 'task', null]]);
        [$first, $second, $third] = $this->assignment_users(3);
        $groupid = $this->assignment_group([$first, $second]);
        $course = context_course::instance($this->courseid);
        $candidate = peer_rules::candidate_groups($course, 'lesson', $this->lessonid, 0, 20)['rows'][0];
        self::assertSame($groupid, $candidate['groupid']);
        self::assertTrue(groups_add_member($groupid, $third));

        $result = peer_rules::change($course, 'lesson', $this->lessonid, $groupid, 'add', $candidate['expected']);
        self::assertSame('stale', $result['status']);
        self::assertFalse($DB->record_exists('smoothlingua_peerrule', ['courseid' => $this->courseid]));
    }

    /** При выключенном флаге правило настраивается, а повтор не создаёт второе событие. */
    public function test_disabled_flag_allows_configuration_and_idempotent_retry(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity(NOGROUPS);
        $this->publish_assignment_revision([['exercise', 'task', null]]);
        $groupid = $this->assignment_group($this->assignment_users(2));
        $course = context_course::instance($this->courseid);
        $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $this->courseid, 'teacherreviewenabled' => 1]);
        self::assertFalse(peer_rules::read($course, 'lesson', $this->lessonid, 0, 20)['enabled']);
        $candidate = peer_rules::candidate_groups($course, 'lesson', $this->lessonid, 0, 20)['rows'][0];
        self::assertSame($groupid, $candidate['groupid']);

        $sink = $this->redirectEvents();
        $saved = peer_rules::change($course, 'lesson', $this->lessonid, $groupid, 'add', $candidate['expected']);
        $retry = peer_rules::change($course, 'lesson', $this->lessonid, $groupid, 'add', $candidate['expected']);
        $events = array_filter($sink->get_events(), static fn(object $event): bool => $event instanceof peer_rule_changed);
        $sink->close();

        self::assertSame('saved', $saved['status']);
        self::assertSame('unchanged', $retry['status']);
        self::assertCount(1, $events);
        self::assertSame('add', $this->rule_rows('lesson', $this->lessonid)[$groupid]['localaction']);
    }

    /** Учащийся не получает строки настройки даже для собственной группы. */
    public function test_student_cannot_read_rule_settings(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity();
        [$student, $partner] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$student, $partner]);
        $this->change_rule('course', $this->courseid, $groupid, 'add');
        $this->setUser($student);

        $this->expectException(required_capability_exception::class);
        peer_rules::read(context_course::instance($this->courseid), 'course', $this->courseid, 0, 20);
    }

    /** Ранее выданный отпечаток не заменяет полномочие при записи. */
    public function test_student_cannot_use_teacher_confirmation(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity();
        [$student, $partner] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$student, $partner]);
        $course = context_course::instance($this->courseid);
        $candidate = peer_rules::candidate_groups($course, 'course', $this->courseid, 0, 20)['rows'][0];
        self::assertSame($groupid, $candidate['groupid']);
        $this->setUser($student);

        $this->expectException(required_capability_exception::class);
        peer_rules::change($course, 'course', $this->courseid, $groupid, 'add', $candidate['expected']);
    }

    /** Возвращает видимые строки по ID группы. */
    private function rule_rows(string $kind, int $id): array {
        $context = context_course::instance($this->courseid);
        return array_column(peer_rules::read($context, $kind, $id, 0, 20)['rows'], null, 'groupid');
    }

    /** Сохраняет настройку с отпечатком из допустимой строки формы. */
    private function change_rule(string $kind, int $id, int $groupid, string $action): void {
        $context = context_course::instance($this->courseid);
        $rows = $action === 'add'
            ? array_column(peer_rules::candidate_groups($context, $kind, $id, 0, 20)['rows'], null, 'groupid')
            : $this->rule_rows($kind, $id);
        self::assertArrayHasKey($groupid, $rows);
        $result = peer_rules::change($context, $kind, $id, $groupid, $action, $rows[$groupid]['expected']);
        self::assertSame('saved', $result['status']);
    }
}
