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

namespace mod_smoothlingua\local\speaking;

use mod_smoothlingua\event\role_cycle_completed;
use mod_smoothlingua\event\role_pass_advanced;
use mod_smoothlingua\local\assignment\cycle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

require_once(__DIR__ . '/speaking_fixture.php');

/**
 * Проверяет готовность всех работ и единый сдвиг ролей в связанных переписках.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(roles::class)]
final class roles_test extends \advanced_testcase {
    use speaking_fixture;

    /** Два задания ветви требуют двух сдач, а два чата учитывают одно подтверждение участника. */
    public function test_pair_waits_for_both_tasks_and_applies_each_new_role_snapshot_once(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        $members = $this->assignment_users(2);
        $nodes = $this->publish_pair_topology();
        $assignment = $this->make_assignment($nodes['choices'], $members, true);
        [$left, $right] = $this->pick_pair_by_branch($members, $nodes, $assignment);
        $events = $this->redirectEvents();

        $cross = $this->assert_cross_branch_conversation($right, $nodes['left-a'], $assignment);
        $lefta = $this->submit_joint($left, $nodes['left-a'], $assignment, 1);
        $this->submit_joint($right, $nodes['right-a'], $assignment, 1);
        $current = $this->scope($left, $nodes['left-a'], $assignment)['role'];
        self::assertSame('waiting_completion', $current['swapstate']);
        self::assertFalse($current['complete']);
        $leftb = $this->submit_joint($left, $nodes['left-b'], $assignment, 1);
        $this->advance_pair_once($left, $right, $nodes, $assignment);

        foreach (['left-a' => $lefta, 'left-b' => $leftb] as $name => $submitted) {
            $chatid = (int) $submitted['scope']['chat']->id;
            $this->assert_pass_snapshot($left, $nodes[$name], $assignment, $chatid, $nodes['right'], $nodes['left'], $right);
        }
        $this->check_old_pass_requests($right, $nodes['left-a'], $assignment, $cross);
        $revision = $this->publish_pair_topology(withlate: true);
        $this->assert_late_opening($left, $revision['right-late'], $assignment);
        $this->finish_pair($left, $right, $nodes, $assignment);
        $names = array_map(static fn(\core\event\base $event): string => $event::class, $events->get_events());
        $events->close();
        self::assertCount(1, array_keys($names, role_pass_advanced::class, true));
        self::assertCount(1, array_keys($names, role_cycle_completed::class, true));
    }

    /** Принятая работа сохраняет зачёт, но открытый повтор останавливает обмен из чата и плеера. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_repeat_blocks_swap_before_and_after_first_confirmation(bool $firstconfirmed): void {
        $this->resetAfterTest();
        $this->create_assignment_activity();
        $members = $this->assignment_users(2);
        $nodes = $this->publish_pair_topology();
        $assignment = $this->make_assignment($nodes['choices'], $members, true);
        [$left, $right] = $this->pick_pair_by_branch($members, $nodes, $assignment);
        $target = $nodes['choices'];
        $leftdone = $this->submit_joint($left, $nodes['left-a'], $assignment, 1);
        $this->submit_joint($left, $nodes['left-b'], $assignment, 1);
        $this->submit_joint($right, $nodes['right-a'], $assignment, 1);
        $version = $this->scope($left, $nodes['left-a'], $assignment)['role']['confirmversion'];
        if ($firstconfirmed) {
            self::assertSame('confirmed', $this->confirm($left, $target, $assignment, 1, $version, $nodes['left-b'])['status']);
        }

        $redo = $this->act($left, $nodes['left-a'], $this->redo_command($leftdone['recordid'], 1), $assignment);
        self::assertSame('applied', $redo['status']);
        $role = $this->scope($right, $nodes['right-a'], $assignment)['role'];
        self::assertSame('waiting_completion', $role['swapstate']);
        self::assertTrue($role['complete']);
        foreach ([$nodes['right-a'], null] as $source) {
            $blocked = $this->confirm($right, $target, $assignment, 1, $version, $source);
            self::assertSame('not_ready', $blocked['status']);
            self::assertSame(1, $blocked['context']['passno']);
            self::assertSame($version, $blocked['context']['confirmversion']);
            self::assertSame('waiting_completion', $blocked['context']['swapstate']);
            $states = array_column($blocked['participants'], null, 'userid');
            self::assertTrue($states[$left]['complete']);
            self::assertSame($firstconfirmed, $states[$left]['confirmed']);
            self::assertFalse($states[$right]['confirmed']);
        }

        $this->send($left, $nodes['left-a'], 'A line for the open repeat.', $assignment, 1);
        $done = $this->act($left, $nodes['left-a'], $this->done_command(1, $redo['recordid']), $assignment);
        self::assertSame('applied', $done['status']);
        if (!$firstconfirmed) {
            self::assertSame('confirmed', $this->confirm($left, $target, $assignment, 1, $version, null)['status']);
        }
        $advanced = $this->confirm($right, $target, $assignment, 1, $version, null);
        self::assertTrue($advanced['advanced']);
        self::assertSame(2, $advanced['context']['passno']);
        $replay = $this->confirm($right, $target, $assignment, 1, $version, $nodes['right-a']);
        self::assertSame('already_confirmed', $replay['status']);
    }

    /** Создаёт две независимые речевые ноды первой ветви и одну ноду второй. */
    private function publish_pair_topology(bool $withlate = false): array {
        $tree = [
            ['choices', 'variants', null],
            ['left', 'variant', 'choices', false, 'Left role'],
            ['left-a', 'task', 'left', true],
            ['left-b', 'task', 'left', true],
            ['right', 'variant', 'choices', false, 'Right role'],
            ['right-a', 'task', 'right', true],
        ];
        if ($withlate) {
            $tree[] = ['right-late', 'task', 'right', true];
        }
        return $this->publish_assignment_revision($tree, $withlate ? 2 : 1);
    }

    /** Определяет участников по реальному распределению, не меняя случайный порядок ролей. */
    private function pick_pair_by_branch(array $members, array $nodes, int $assignment): array {
        [$first, $second] = $members;
        $role = $this->scope($first, $nodes['left-a'], $assignment)['role'];
        return $role['branchnodeid'] === $nodes['left'] ? [$first, $second] : [$second, $first];
    }

    /** Партнёр пишет в другую ветвь и не может сдать работу этой ветви. */
    private function assert_cross_branch_conversation(int $userid, int $nodeid, int $assignment): array {
        $scope = $this->scope($userid, $nodeid, $assignment);
        self::assertTrue($scope['canwrite']);
        self::assertFalse($scope['cansubmit']);
        $command = $this->send_command('Conversation across the branches.', 1);
        $sent = $this->act($userid, $nodeid, $command, $assignment);
        self::assertSame('applied', $sent['status']);
        $chatid = (int) $sent['scope']['chat']->id;
        $this->assert_rejected(fn(): array => $this->act($userid, $nodeid, $this->done_command(1), $assignment, $chatid));
        return [$command, $sent['recordid'], $chatid];
    }

    /** Повтор подтверждения через другой чат не засчитывает второго участника. */
    private function advance_pair_once(int $left, int $right, array $nodes, int $assignment): void {
        $role = $this->scope($left, $nodes['left-a'], $assignment)['role'];
        self::assertSame('available', $role['swapstate']);
        $version = $role['confirmversion'];
        $target = $nodes['choices'];
        $first = $this->confirm($left, $target, $assignment, 1, $version, $nodes['left-a']);
        self::assertFalse($first['advanced']);
        $duplicate = $this->confirm($left, $target, $assignment, 1, $version, $nodes['left-b']);
        self::assertSame('already_confirmed', $duplicate['status']);
        self::assertFalse($duplicate['advanced']);
        $advance = $this->confirm($right, $target, $assignment, 1, $version, $nodes['left-b']);
        self::assertTrue($advance['advanced']);
        self::assertSame(2, $advance['context']['passno']);
        self::assertFalse($this->confirm($right, $target, $assignment, 1, $version, $nodes['right-a'])['advanced']);
    }

    /** Вызывает существующий цикл с точной серверной целью и источником разговора. */
    private function confirm(int $actor, int $target, int $assignment, int $passno, int $version, ?int $source): array {
        $this->setUser($actor);
        return cycle::confirm($this->cmid, $target, $actor, $assignment, $passno, $version, $source);
    }

    /** История сохраняет ID и получает ровно один снимок на проход до первой новой реплики. */
    private function assert_pass_snapshot(
        int $viewer,
        int $nodeid,
        int $assignment,
        int $chatid,
        int $viewerbranch,
        int $partnerbranch,
        int $partner,
    ): void {
        $scope = $this->scope($viewer, $nodeid, $assignment, $chatid);
        self::assertSame($chatid, (int) $scope['chat']->id);
        $messages = conversation::history($scope)['messages'];
        $system = array_values(array_filter($messages, static fn(\stdClass $message): bool => $message->kind === 'system'));
        self::assertSame(['initial', 'roleswap'], array_column($system, 'systemkind'));
        self::assertSame([1, 2], array_map('intval', array_column($system, 'passno')));
        self::assertSame(['roles:1', 'roles:2'], $this->system_operation_keys($chatid));
        self::assertNull($system[1]->userid);
        $snapshot = roles::decode($system[1]->body);
        self::assertSame('distribution', $snapshot['mode']);
        $branches = array_column($snapshot['roles'], 'branchnodeid', 'userid');
        self::assertSame($viewerbranch, $branches[$viewer]);
        self::assertSame($partnerbranch, $branches[$partner]);

        $newtext = $this->send($viewer, $nodeid, 'A line in the new pass.', $assignment, 2);
        self::assertGreaterThan((int) $system[1]->id, $newtext['recordid']);
    }

    /** Новый запрос старого прохода устаревает, точный повтор остаётся читаемым. */
    private function check_old_pass_requests(int $actor, int $nodeid, int $assignment, array $first): void {
        [$command, $messageid, $chatid] = $first;
        $replayed = $this->act($actor, $nodeid, $command, $assignment, $chatid);
        self::assertSame(['replayed', $messageid], [$replayed['status'], $replayed['recordid']]);
        $stale = $this->act($actor, $nodeid, $this->send_command('A stale send.', 1), $assignment, $chatid);
        self::assertSame(['stale', 'pass', null], [$stale['status'], $stale['reason'], $stale['recordid']]);
        self::assertSame(2, $stale['scope']['role']['passno']);
        self::assertStringEndsWith('/mod/smoothlingua/view.php', $stale['workurl']->get_path());
    }

    /** Впервые созданный во втором проходе чат начинает историю с текущего распределения. */
    private function assert_late_opening(int $actor, int $nodeid, int $assignment): void {
        $done = $this->submit_joint($actor, $nodeid, $assignment, 2);
        $messages = conversation::history($done['scope'])['messages'];
        self::assertCount(2, $messages);
        self::assertSame(['system', 'text'], array_column($messages, 'kind'));
        self::assertSame([2, 2], array_map('intval', array_column($messages, 'passno')));
        self::assertSame('initial', $messages[0]->systemkind);
        self::assertSame(['roles:2'], $this->system_operation_keys((int) $done['scope']['chat']->id));
    }

    /** Читает служебные ключи из хранилища, где применяется ограничение их уникальности. */
    private function system_operation_keys(int $chatid): array {
        global $DB;
        $records = $DB->get_records('smoothlingua_spmsg', ['chatid' => $chatid, 'kind' => 'system'], 'passno', 'id,operationkey');
        return array_column($records, 'operationkey');
    }

    /** Сдачи первого прохода не открывают завершение второй роли. */
    private function finish_pair(int $left, int $right, array $nodes, int $assignment): void {
        $next = $this->scope($right, $nodes['left-a'], $assignment)['role'];
        self::assertSame(2, $next['passno']);
        self::assertFalse($next['complete']);
        $this->submit_joint($right, $nodes['left-a'], $assignment, 2);
        $this->submit_joint($right, $nodes['left-b'], $assignment, 2);
        $this->submit_joint($left, $nodes['right-a'], $assignment, 2);
        $complete = $this->scope($left, $nodes['right-a'], $assignment)['role'];
        self::assertTrue($complete['cyclecomplete']);
        self::assertSame(2, $complete['passno']);
    }

    /** Каждый член тройки получает три позиции, два сдвига и одну итоговую готовность. */
    public function test_three_members_visit_every_role_with_only_two_advances(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity();
        $members = $this->assignment_users(3);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $assignment = $this->make_assignment($nodeid, $members, true);
        $visited = array_fill_keys($members, []);
        $events = $this->redirectEvents();
        for ($pass = 1; $pass <= 3; $pass++) {
            foreach ($members as $userid) {
                $role = $this->scope($userid, $nodeid, $assignment)['role'];
                self::assertSame($pass, $role['passno']);
                self::assertFalse($role['complete']);
                $visited[$userid][] = $role['roleindex'];
                $this->submit_joint($userid, $nodeid, $assignment, $pass);
            }
            if ($pass < 3) {
                $this->advance_trio($members, $nodeid, $assignment, $pass);
            }
        }
        foreach ($visited as $positions) {
            self::assertEqualsCanonicalizing([1, 2, 3], $positions);
        }
        $scope = $this->scope($members[0], $nodeid, $assignment);
        self::assertTrue($scope['role']['cyclecomplete']);
        self::assertSame(3, $scope['role']['passno']);
        $names = array_map(static fn(\core\event\base $event): string => $event::class, $events->get_events());
        $events->close();
        self::assertCount(2, array_keys($names, role_pass_advanced::class, true));
        self::assertCount(1, array_keys($names, role_cycle_completed::class, true));
    }

    /** Сдвиг возможен только на последнем личном подтверждении данного прохода. */
    private function advance_trio(array $members, int $nodeid, int $assignment, int $passno): void {
        $version = $this->scope($members[0], $nodeid, $assignment)['role']['confirmversion'];
        foreach ($members as $index => $userid) {
            $result = $this->confirm($userid, $nodeid, $assignment, $passno, $version, $nodeid);
            self::assertSame($index === 2, $result['advanced']);
        }
    }

    /** Неизвестный результат оставляет подтверждение, явная утрата меняет версию. */
    public function test_unknown_progress_preserves_confirmation_until_proven_incomplete(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity();
        [$actor, $peer] = $this->assignment_users(2);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $assignment = $this->make_assignment($nodeid, [$actor, $peer], true);
        $this->submit_joint($actor, $nodeid, $assignment, 1);
        $this->submit_joint($peer, $nodeid, $assignment, 1);
        $conditions = ['assignmentid' => $assignment, 'passno' => 1, 'userid' => $actor];
        $version = $this->scope($actor, $nodeid, $assignment)['role']['confirmversion'];
        $this->confirm($actor, $nodeid, $assignment, 1, $version, $nodeid);
        $time = $DB->get_field('smoothlingua_grppass', 'timeswap', $conditions, MUST_EXIST);
        self::assertNotNull($time);

        $lock = cycle::lock_assignment($assignment);
        self::assertNotFalse($lock);
        try {
            $unknown = cycle::reconcile_open_pass($assignment, [$actor => null, $peer => true], time());
            self::assertSame($version, $unknown['confirmversion']);
            self::assertSame($time, $DB->get_field('smoothlingua_grppass', 'timeswap', $conditions, MUST_EXIST));
            $lost = cycle::reconcile_open_pass($assignment, [$actor => false, $peer => true], time());
            self::assertSame($version + 1, $lost['confirmversion']);
            self::assertTrue($lost['invalidated']);
            self::assertNull($DB->get_field('smoothlingua_grppass', 'timeswap', $conditions, MUST_EXIST));
        } finally {
            $lock->release();
        }
    }
}
