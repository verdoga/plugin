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

namespace mod_smoothlingua\local\meeting;

use core_date as date;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\content\identity;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Готовит учебные назначения и открывает встречи через команды слушателей.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait scope_fixture {
    use assignment_fixture;

    /** Применяет подтверждённую преподавателем настройку для одного или нескольких составов. */
    private function bind_pairs(int $nodeid, array $groupids): array {
        $this->setUser($this->teacherid);
        $result = $this->apply_assignment($this->assignment_command($nodeid, 'pair', $groupids));
        self::assertSame('saved', $result['status']);
        $assignments = array_column($result['bindings'], 'assignmentid', 'groupid');
        self::assertEqualsCanonicalizing($groupids, array_keys($assignments));
        foreach ($assignments as $assignmentid) {
            self::assertGreaterThan(0, (int) $assignmentid);
        }
        return array_map('intval', $assignments);
    }

    /** @return array{int,int,int,int,int} Слушатели, нода, группа и действующее назначение. */
    private function assigned_pair(): array {
        [$first, $second] = $this->assignment_users(2);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $groupid = $this->assignment_group([$second, $first]);
        $assignmentid = $this->bind_pairs($nodeid, [$groupid])[$groupid];
        return [$first, $second, $nodeid, $groupid, $assignmentid];
    }

    /** Создаёт предложение в часовом поясе автора. */
    private function create_meeting(int $userid, int $nodeid, int $assignmentid): array {
        global $USER;

        $this->setUser($userid);
        $start = (new \DateTimeImmutable('now', date::get_user_timezone_object($USER)))->modify('+7 days');
        $interval = [
            'year' => (int) $start->format('Y'), 'month' => (int) $start->format('n'), 'day' => (int) $start->format('j'),
            'hour' => 12, 'minute' => 0, 'durationmins' => 30,
        ];
        $result = $this->command($userid, 'create', [
            'cmid' => $this->cmid, 'nodeid' => $nodeid, 'assignmentid' => $assignmentid, 'interval' => $interval,
        ]);
        self::assertSame('applied', $result['outcome']);
        self::assertGreaterThan(0, $result['meetingid']);
        self::assertGreaterThan(0, $result['proposalid']);
        return $result;
    }

    /** Выполняет команду под указанной учётной записью. */
    private function command(int $userid, string $action, array $fields): array {
        global $USER;
        if ((int) $USER->id !== $userid) {
            $this->setUser($userid);
        }
        return command_service::execute($userid, $fields + [
            'action' => $action, 'courseid' => $this->courseid, 'operationkey' => bin2hex(random_bytes(16)),
        ]);
    }

    /** Читает состояние с текущими фактами источника. */
    private function meeting_state(int $meetingid): array {
        $state = reader::state($meetingid, time());
        self::assertNotNull($state);
        return $state;
    }

    /** @return array{int,int,int} Размещение, нода и назначение второй публикации того же курса. */
    private function another_lesson(int $groupid): array {
        global $DB;

        $this->setAdminUser();
        $original = [$this->lessonid, $this->cmid, $this->contentid];
        $sourceid = 'Other-scope-lesson';
        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $this->courseid, 'lessonid' => $this->lessonid, 'name' => 'Other lesson',
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $this->cmid = (int) add_course_module((object) [
            'course' => $this->courseid, 'instance' => $instanceid,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
            'visible' => 1, 'groupmode' => VISIBLEGROUPS,
        ]);
        course_add_cm_to_section($this->courseid, $this->cmid, 0);

        $nodeid = $this->publish_assignment_revision([['another', 'task', null, true]])['another'];
        $assignmentid = $this->bind_pairs($nodeid, [$groupid])[$groupid];
        $othercmid = $this->cmid;
        [$this->lessonid, $this->cmid, $this->contentid] = $original;
        return [$othercmid, $nodeid, $assignmentid];
    }
}
