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

use mod_smoothlingua\event\role_cycle_completed;
use mod_smoothlingua\event\role_pass_advanced;
use mod_smoothlingua\local\content\reader;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/assignment_fixture.php');

/**
 * Проверяет сохранённые проходы, общий сдвиг ролей и устаревание подтверждений.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(cycle::class)]
final class cycle_test extends \advanced_testcase {
    use assignment_fixture;

    /** @var int Совместный блок. */
    private int $targetid;

    /** @var int Назначенный состав. */
    private int $assignmentid;

    /** @var list<int> Учащиеся в исходном составе. */
    private array $members;

    /** Начинает проверки с реальной границей транзакции для событий смены ролей. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
    }

    /** Три участника проходят все ветви, а повтор последнего подтверждения не совершает второй сдвиг. */
    public function test_three_member_rotation_and_replayed_confirmation(): void {
        global $DB;

        $this->create_material_cycle();
        $initial = array_column($this->current_assignments(), 'roleindex', 'userid');
        $initialbranches = array_column($this->current_assignments(), 'branchnodeid', 'roleindex');
        self::assertCount(3, array_unique($initial));
        self::assertCount(3, array_unique($initialbranches));

        $events = $this->redirectEvents();
        try {
            $this->confirm_complete_pass(1, 1);
            $this->assert_rotation($initial, $initialbranches, 2);
            $this->confirm_complete_pass(2, 2);
            $this->assert_rotation($initial, $initialbranches, 3);
            $latest = $this->complete_pass(3);
            self::assertTrue($latest['cyclecompleted']);
            self::assertTrue($latest['context']['cyclecomplete']);
            self::assertSame('finished', $latest['context']['swapstate']);
            $this->assert_pass_counts();
            self::assertSame(3, (int) $DB->get_field(
                'smoothlingua_grpassign', 'currentpass', ['id' => $this->assignmentid], MUST_EXIST,
            ));
            self::assertCount(2, array_filter(
                $events->get_events(),
                static fn($event): bool => $event instanceof role_pass_advanced,
            ));
            self::assertCount(1, array_filter(
                $events->get_events(),
                static fn($event): bool => $event instanceof role_cycle_completed,
            ));
        } finally {
            $events->close();
        }
    }

    /** Недоступное доказательство сохраняет отметки, а доказанный регресс сбрасывает подтверждения всего прохода. */
    public function test_reconcile_invalidates_once_when_multiple_members_lose_completion(): void {
        global $DB;

        $this->create_material_cycle();
        [$first, $second, $third] = $this->members;
        $this->complete_pass(1);
        self::assertSame('confirmed', $this->confirm_for($first, 1, 1)['status']);
        $unknown = $this->reconcile_pass([$first => null, $second => true, $third => true]);
        self::assertFalse($unknown['changed']);
        self::assertFalse($unknown['invalidated']);
        self::assertSame(1, $unknown['confirmversion']);
        $firstpass = ['assignmentid' => $this->assignmentid, 'passno' => 1, 'userid' => $first];
        self::assertNotNull($DB->get_field('smoothlingua_grppass', 'timecomplete', $firstpass, MUST_EXIST));
        self::assertNotNull($DB->get_field('smoothlingua_grppass', 'timeswap', $firstpass, MUST_EXIST));

        $completion = [$first => false, $second => false, $third => true];
        $changed = $this->reconcile_pass($completion);
        self::assertTrue($changed['changed']);
        self::assertTrue($changed['invalidated']);
        self::assertSame(2, $changed['confirmversion']);
        self::assertNull($DB->get_field('smoothlingua_grppass', 'timeswap', $firstpass, MUST_EXIST));
        $duplicate = $this->reconcile_pass($completion);
        self::assertFalse($duplicate['changed']);
        self::assertSame(2, $duplicate['confirmversion']);
        self::assertSame('stale', $this->confirm_for($third, 1, 1)['status']);
    }

    /** Режим без обмена завершает один проход и сохраняет действующее назначение. */
    public function test_swap_disabled_completes_after_one_pass(): void {
        $this->create_material_cycle(false);
        $latest = $this->complete_pass(1);
        self::assertTrue($latest['cyclecompleted']);
        self::assertTrue($latest['context']['cyclecomplete']);
        self::assertSame(1, $latest['context']['passcount']);
        foreach ($this->current_assignments() as $assignment) {
            self::assertSame(1, $assignment['passno']);
            self::assertTrue($assignment['cyclecomplete']);
        }
    }

    /** Создаёт три роли с материалами, чтобы проверяемый факт принадлежал текущему проходу. */
    private function create_material_cycle(bool $swaproles = true): void {
        $this->create_assignment_activity();
        $nodes = [['block', 'variants', null]];
        foreach (['first', 'second', 'third'] as $branch) {
            $nodes[] = [$branch, 'variant', 'block'];
            $nodes[] = [$branch . '-material', 'text', $branch];
        }
        $this->targetid = $this->publish_assignment_revision($nodes)['block'];
        $this->members = $this->assignment_users(3);
        $groupid = $this->assignment_group($this->members);
        $result = $this->apply_assignment($this->assignment_command($this->targetid, 'group', [$groupid], $swaproles));
        self::assertSame('saved', $result['status']);
        $this->assignmentid = $result['bindings'][0]['assignmentid'];
    }

    /** @return list<array> Роли всех собственных контекстов, прочитанные под своими пользователями. */
    private function current_assignments(): array {
        $assignments = [];
        foreach ($this->members as $userid) {
            $this->setUser($userid);
            $cm = $this->assignment_cm();
            $publication = reader::read_display_publication($cm, true);
            self::assertNotNull($publication);
            $scopes = context::resolve($cm, $publication, $userid, [$this->targetid]);
            self::assertSame('assigned', $scopes[$this->targetid]['state']);
            [$assignment] = $scopes[$this->targetid]['assignments'];
            $assignments[] = $assignment + ['userid' => $userid];
        }
        return $assignments;
    }

    /** Записывает факт разрешённого просмотра так, как его передаёт владелец материала. */
    private function complete_pass(int $passno): array {
        $result = null;
        foreach ($this->current_assignments() as $assignment) {
            self::assertSame($passno, $assignment['passno']);
            $result = $this->complete_material($assignment['userid'], $assignment['branchnodeid'], $passno);
            self::assertTrue($result['changed']);
        }
        self::assertNotNull($result);
        return $result;
    }

    /** Сохраняет результат в транзакции вызывающей стороны под блокировкой назначения. */
    private function complete_material(int $userid, int $branchid, int $passno): array {
        global $DB;

        $this->setUser($userid);
        $cm = $this->assignment_cm();
        $publication = reader::read_display_publication($cm, true);
        self::assertNotNull($publication);
        $lock = cycle::lock_assignment($this->assignmentid);
        self::assertNotFalse($lock);
        $transaction = $DB->start_delegated_transaction();
        try {
            $current = context::require_current($cm, $publication, $branchid, $userid, $this->assignmentid, $passno);
            $result = cycle::record_completion($current, true, time());
            $transaction->allow_commit();
            return $result;
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        } finally {
            $lock->release();
        }
    }

    /** Проверяет ожидание, единственный переход и повторного отправителя из предыдущего прохода. */
    private function confirm_complete_pass(int $passno, int $version): void {
        [$first, $second, $last] = $this->members;
        self::assertSame('not_ready', $this->confirm_for($first, $passno, $version)['status']);
        self::assertFalse($this->complete_pass($passno)['cyclecompleted']);
        $confirmed = $this->confirm_for($first, $passno, $version);
        self::assertSame('confirmed', $confirmed['status']);
        self::assertFalse($confirmed['advanced']);
        self::assertSame('already_confirmed', $this->confirm_for($first, $passno, $version)['status']);
        self::assertFalse($this->confirm_for($second, $passno, $version)['advanced']);
        $advanced = $this->confirm_for($last, $passno, $version);
        self::assertSame('advanced', $advanced['status']);
        self::assertTrue($advanced['advanced']);
        self::assertSame($passno + 1, $advanced['context']['passno']);

        $repeat = $this->confirm_for($last, $passno, $version);
        self::assertFalse($repeat['advanced']);
        self::assertSame($passno + 1, $repeat['context']['passno']);
        self::assertSame($version + 1, $repeat['context']['confirmversion']);
    }

    /** Участник подтверждает обмен через публичный вход цикла. */
    private function confirm_for(int $userid, int $passno, int $version): array {
        $this->setUser($userid);
        return cycle::confirm($this->cmid, $this->targetid, $userid, $this->assignmentid, $passno, $version);
    }

    /** Сверяет общий сдвиг и исходное соответствие роли постоянной ветви. */
    private function assert_rotation(array $initial, array $branches, int $passno): void {
        foreach ($this->current_assignments() as $assignment) {
            $role = 1 + (($initial[$assignment['userid']] - 1 + $passno - 1) % count($this->members));
            self::assertSame($passno, $assignment['passno']);
            self::assertSame($role, $assignment['roleindex']);
            self::assertSame($branches[$role], $assignment['branchnodeid']);
            self::assertFalse($assignment['complete']);
        }
    }

    /** Проверяет историю подтверждений всех проходов и отсутствие обмена в последнем. */
    private function assert_pass_counts(): void {
        global $DB;

        foreach ([1, 2, 3] as $passno) {
            $rows = $DB->get_records('smoothlingua_grppass', ['assignmentid' => $this->assignmentid, 'passno' => $passno]);
            self::assertCount(3, $rows);
            foreach ($rows as $row) {
                self::assertNotNull($row->timecomplete);
                self::assertSame($passno < 3, $row->timeswap !== null);
            }
        }
    }

    /** Передаёт один набор доказательств под общей блокировкой открытого прохода. */
    private function reconcile_pass(array $completion): array {
        global $DB;

        $lock = cycle::lock_assignment($this->assignmentid);
        self::assertNotFalse($lock);
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = cycle::reconcile_open_pass($this->assignmentid, $completion, time());
            $transaction->allow_commit();
            return $result;
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        } finally {
            $lock->release();
        }
    }
}
