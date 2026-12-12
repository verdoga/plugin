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

namespace mod_smoothlingua\local\assignment;

use core\exception\moodle_exception;
use core_courseformat\formatactions;
use mod_smoothlingua\local\content\reader;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/assignment_fixture.php');

/**
 * Проверяет учебный допуск по связи, назначению, ветви и текущим фактам Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(context::class)]
#[CoversClass(groups::class)]
final class context_test extends \advanced_testcase {
    use assignment_fixture;

    /** Проверяет доступ на штатном CM Moodle. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /** Две разные группы с одним составом дают две отдельные строки и независимую историю. */
    public function test_multiple_group_ids_are_independent_even_with_identical_members(): void {
        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        [$student, $partner, $other] = $this->assignment_users(3);
        $left = $this->assignment_group([$student, $partner]);
        $right = $this->assignment_group([$student, $partner]);
        $result = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$left, $right]));
        self::assertSame('saved', $result['status']);
        $ids = array_column($result['bindings'], 'assignmentid', 'groupid');
        self::assertNotSame($ids[$left], $ids[$right]);

        $this->setUser($student);
        $scope = $this->resolved($student, [$nodeid])[$nodeid];
        self::assertSame('assigned', $scope['state']);
        self::assertEquals($ids, array_column($scope['assignments'], 'assignmentid', 'groupid'));
        $this->setUser($other);
        self::assertSame([], $this->resolved($other, [$nodeid])[$nodeid]['assignments']);

        $this->setUser($this->teacherid);
        $removed = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$left], operation: 'remove'));
        self::assertSame('saved', $removed['status']);
        $this->setUser($student);
        $scope = $this->resolved($student, [$nodeid])[$nodeid];
        self::assertSame([$ids[$right]], array_column($scope['assignments'], 'assignmentid'));
        $history = context::history($this->cmid, $nodeid, $student, $ids[$left], 1);
        self::assertSame($left, $history['groupid']);
        self::assertNotNull($history['timeclosed']);
        $this->setUser($other);
        self::assertNull(context::history($this->cmid, $nodeid, $other, $ids[$left], 1));
    }

    /** Вложенная речь получает назначение выбранной ветви родительского блока. */
    public function test_only_current_branch_discloses_nested_speaking(): void {
        $this->create_assignment_activity();
        $nodes = $this->publish_assignment_revision([
            ['block', 'variants', null],
            ['first', 'variant', 'block'], ['speech1', 'task', 'first', true],
            ['second', 'variant', 'block'], ['speech2', 'task', 'second', true],
        ]);
        [$student, $partner] = $this->assignment_users(2);
        $group = $this->assignment_group([$student, $partner]);
        $result = $this->apply_assignment($this->assignment_command($nodes['block'], 'pair', [$group]));
        self::assertSame('saved', $result['status']);
        $assignmentid = $result['bindings'][0]['assignmentid'];
        $this->setUser($student);

        $scopes = $this->resolved($student, [$nodes['block'], $nodes['speech1'], $nodes['speech2']]);
        $assignment = $scopes[$nodes['block']]['assignments'][0];
        $first = $assignment['branchnodeid'] === $nodes['first'];
        $allowed = $first ? $nodes['speech1'] : $nodes['speech2'];
        $denied = $first ? $nodes['speech2'] : $nodes['speech1'];
        self::assertSame($nodes['block'], $scopes[$allowed]['targetnodeid']);
        self::assertSame([$assignmentid], array_column($scopes[$allowed]['assignments'], 'assignmentid'));
        self::assertSame([], $scopes[$denied]['assignments']);
        self::assertSame($assignmentid, $this->require_assignment($student, $allowed, $assignmentid)['assignmentid']);
        $this->assert_rejected_assignment($student, $denied, $assignmentid, 'assignmentaccessdenied');
    }

    /** Видимость Moodle не даёт постороннему учащемуся права открыть чужое назначение. */
    public function test_visible_groups_do_not_grant_submission_access(): void {
        $this->create_assignment_activity(VISIBLEGROUPS);
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        [$member, $partner, $outsider] = $this->assignment_users(3);
        $group = $this->assignment_group([$member, $partner]);
        $result = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$group]));
        self::assertSame('saved', $result['status']);

        $this->setUser($outsider);
        self::assertArrayHasKey($group, groups_get_activity_allowed_groups($this->assignment_cm(), $outsider));
        $this->assert_rejected_assignment($outsider, $nodeid, $result['bindings'][0]['assignmentid'], 'assignmentaccessdenied');
    }

    /** При NOGROUPS новый вход личный, а старое совместное действие устарело до сверки. */
    public function test_no_groups_changes_live_context_before_reconciliation(): void {
        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        [$student, $partner] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$student, $partner]);
        $result = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$groupid]));
        self::assertSame('saved', $result['status']);
        $assignmentid = $result['bindings'][0]['assignmentid'];
        formatactions::cm($this->courseid)->set_groupmode($this->cmid, NOGROUPS);
        $row = $this->assignment_row($nodeid);
        self::assertSame('pair', $row['mode']);
        self::assertSame('individual', $row['effectivemode']);
        self::assertSame('needs_reassignment', $row['state']);
        self::assertSame('moodle_no_groups', $row['reason']);

        $this->setUser($student);
        $scope = $this->resolved($student, [$nodeid])[$nodeid];
        self::assertSame('individual', $scope['state']);
        self::assertSame([], $scope['assignments']);
        $this->assert_rejected_assignment($student, $nodeid, $assignmentid, 'assignmentstale');
    }

    /** Временная недоступность CM блокирует действие даже при собственном составе. */
    public function test_hidden_lesson_denies_actions_until_moodle_access_returns(): void {
        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        [$student, $partner] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$student, $partner]);
        $result = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$groupid]));
        self::assertSame('saved', $result['status']);
        $assignmentid = $result['bindings'][0]['assignmentid'];

        $actions = formatactions::cm($this->courseid);
        $actions->set_visibility($this->cmid, 0);
        $this->setUser($student);
        $this->assert_rejected_assignment($student, $nodeid, $assignmentid, 'assignmentaccessdenied');

        $this->setUser($this->teacherid);
        $actions->set_visibility($this->cmid, 1);
        $this->setUser($student);
        self::assertSame($assignmentid, $this->require_assignment($student, $nodeid, $assignmentid)['assignmentid']);
    }

    /** Читает допуск на актуальной публикации для текущего пользователя. */
    private function resolved(int $userid, array $nodeids): array {
        $cm = $this->assignment_cm($userid);
        $publication = reader::read_display_publication($cm, true);
        self::assertNotNull($publication);
        return context::resolve($cm, $publication, $userid, $nodeids);
    }

    /** Повторяет защищённую проверку владельца работы с удерживаемым ресурсом назначения. */
    private function require_assignment(int $userid, int $nodeid, int $assignmentid): array {
        $cm = $this->assignment_cm($userid);
        $publication = reader::read_display_publication($cm, true);
        self::assertNotNull($publication);
        $lock = cycle::lock_assignment($assignmentid);
        self::assertNotFalse($lock);
        try {
            return context::require_current($cm, $publication, $nodeid, $userid, $assignmentid, 1);
        } finally {
            $lock->release();
        }
    }

    /** Проверяет машинный код отказа, который получает вызывающая точка плеера. */
    private function assert_rejected_assignment(int $userid, int $nodeid, int $assignmentid, string $errorcode): void {
        try {
            $this->require_assignment($userid, $nodeid, $assignmentid);
            self::fail('Защищённый контекст не должен быть доступен.');
        } catch (moodle_exception $exception) {
            self::assertSame('mod_smoothlingua', $exception->module);
            self::assertSame($errorcode, $exception->errorcode);
        }
    }
}
