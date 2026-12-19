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

namespace mod_smoothlingua\completion;

use advanced_testcase;
use completion_info;
use core\task\manager;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\assignment\context;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\player\page_view;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\local\player\work;
use mod_smoothlingua\task\refresh_assignment_completion;
use PHPUnit\Framework\Attributes\CoversClass;
use Throwable;

require_once(__DIR__ . '/../local/assignment/assignment_fixture.php');

/**
 * Проверяет выполнение материальных ветвей через штатный учёт Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(custom_completion::class)]
#[CoversClass(refresh_assignment_completion::class)]
#[CoversClass(work::class)]
final class group_assignment_completion_test extends advanced_testcase {
    use assignment_fixture;

    /** Включает учёт выполнения для реального элемента Moodle. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        set_config('enablecompletion', 1);
        $this->create_assignment_activity(completion: true);
    }

    /** Ветвь без заданий остаётся обязательной до принятого подтверждения просмотра. */
    public function test_material_only_branch_requires_personal_confirmation(): void {
        [$student, $partner] = $this->assignment_users(2);
        $nodes = $this->publish_materials();
        $target = $nodes['choice'];
        $assignment = $this->bind_material_pair($target, [$student, $partner]);
        $this->assert_recorded_completion($student, COMPLETION_INCOMPLETE);

        $this->setUser($partner);
        $partnerrole = $this->role($partner, $target, $assignment);
        $this->setUser($student);
        $role = $this->role($student, $target, $assignment);
        $this->open_material_view($student, $role);
        $this->assert_material_statistics($student);
        $this->assert_recorded_completion($student, COMPLETION_INCOMPLETE);
        self::assertFalse($this->role($student, $target, $assignment)['complete']);

        $this->assert_material_evidence([$student => $role, $partner => $partnerrole], [$student => false, $partner => false]);
        $this->record_material_view($student, $role);
        $this->assert_material_statistics($student);
        $this->assert_material_evidence([$student => $role, $partner => $partnerrole], [$student => true, $partner => false]);
        $this->setUser($this->teacherid);
        $this->assert_recorded_completion($student, COMPLETION_COMPLETE);
        $this->assert_recorded_completion($partner, COMPLETION_INCOMPLETE);
    }

    /** Подтверждение материала не добавляет упражнение или время сдачи. */
    private function assert_material_statistics(int $student): void {
        $cm = $this->assignment_cm($student);
        $stats = snapshot::read($cm, $cm->context, $student)->statistics();
        self::assertTrue($stats['known']);
        self::assertSame([0, 0, 0, 0], [
            $stats['requiredwork'], $stats['completedwork'], $stats['requiredpages'], $stats['completedpages'],
        ]);
        self::assertSame([null, null, null], [
            $stats['firstsubmitted'], $stats['lastsubmitted'], $stats['finishedsubmitted'],
        ]);
    }

    /** Отсутствие действующего состава оставляет требование открытым даже в теоретическом уроке. */
    public function test_waiting_for_a_material_assignment_is_incomplete(): void {
        [$student] = $this->assignment_users(1);
        $nodes = $this->publish_materials();
        $this->assert_recorded_completion($student, COMPLETION_COMPLETE);
        $result = $this->apply_assignment($this->assignment_command($nodes['choice'], 'pair', [], waitconfirmed: true));
        self::assertSame('saved', $result['status']);
        $this->assert_recorded_completion($student, COMPLETION_INCOMPLETE);
    }

    /** Граница порции учитывает активное зачисление и сохраняет точный курсор продолжения. */
    public function test_completion_task_continues_after_last_eligible_user(): void {
        $early = $this->assignment_users(49);
        $generator = $this->getDataGenerator();
        $inactive = $generator->create_user();
        self::assertTrue($generator->enrol_user($inactive->id, $this->courseid, 'student', status: ENROL_USER_SUSPENDED));
        $late = $this->assignment_users(3);
        $firstbatch = [...$early, $late[0]];
        $remaining = array_slice($late, 1);
        $this->publish_assignment_revision([['material', 'text', null]]);

        $task = new refresh_assignment_completion();
        $task->set_custom_data(['cmid' => $this->cmid, 'afteruserid' => 0]);
        $task->execute();
        self::assertSame($firstbatch, $this->completed_userids());
        $continuations = manager::get_adhoc_tasks(refresh_assignment_completion::class);
        self::assertCount(1, $continuations);
        $next = reset($continuations);
        self::assertSame(['cmid' => $this->cmid, 'afteruserid' => $late[0]], (array) $next->get_custom_data());

        // Повторный обход первой порции теперь сбросит уже сохранённое выполнение её участников.
        $this->publish_work_for($remaining);
        $next->execute();
        manager::delete_adhoc_task((int) $next->get_id());
        self::assertSame([...$firstbatch, ...$remaining], $this->completed_userids());
        self::assertSame([], manager::get_adhoc_tasks(refresh_assignment_completion::class));
    }

    /** @return list<int> Пользователи со штатной записью о выполнении урока. */
    private function completed_userids(): array {
        global $DB;
        $users = $DB->get_fieldset_select(
            'course_modules_completion',
            'userid',
            'coursemoduleid = :cmid AND completionstate = :state',
            ['cmid' => $this->cmid, 'state' => COMPLETION_COMPLETE],
        );
        $users = array_map('intval', $users);
        sort($users, SORT_NUMERIC);
        return $users;
    }

    /** Публикует обязательное задание с принятыми работами только у оставшихся учащихся. */
    private function publish_work_for(array $userids): void {
        global $DB;
        $nodes = $this->publish_assignment_revision([['practice', 'task', null]], 2);
        $now = time();
        foreach ($userids as $userid) {
            $DB->insert_record('smoothlingua_attempt', [
                'nodeid' => $nodes['practice'], 'userid' => $userid, 'attemptno' => 1, 'iscomplete' => 1,
                'timecreated' => $now, 'timemodified' => $now, 'timesubmitted' => $now,
            ]);
        }
    }

    /** @return array<string,int> Постоянные ID блока и двух ветвей из материалов. */
    private function publish_materials(): array {
        return $this->publish_assignment_revision([
            ['choice', 'variants', null],
            ['left', 'variant', 'choice', null, 'Left branch'],
            ['left-text', 'text', 'left'],
            ['right', 'variant', 'choice', null, 'Right branch'],
            ['right-text', 'text', 'right'],
        ]);
    }

    /** Настраивает парный режим с одним обязательным проходом. */
    private function bind_material_pair(int $target, array $userids): int {
        $groupid = $this->assignment_group($userids);
        $result = $this->apply_assignment($this->assignment_command($target, 'pair', [$groupid]));
        self::assertSame('saved', $result['status']);
        return array_column($result['bindings'], 'assignmentid', 'groupid')[$groupid];
    }

    /** Проверяет сохранённое состояние Moodle после запуска обновления для указанного учащегося. */
    private function assert_recorded_completion(int $userid, int $expected): void {
        $cm = $this->assignment_cm($userid);
        $completion = new completion_info(get_course($this->courseid));
        $custom = new custom_completion($cm, $userid);
        self::assertSame($expected, $custom->get_state('completionalltasks'));
        custom_completion::refresh($this->cmid, $userid);
        self::assertSame($expected, (int) $completion->get_data($cm, false, $userid)->completionstate);
    }

    /** Читает для учащегося точную роль в активном составе. */
    private function role(int $userid, int $target, int $assignment): array {
        $cm = $this->assignment_cm($userid);
        $publication = reader::read_display_publication($cm);
        self::assertNotNull($publication);
        $result = context::resolve($cm, $publication, $userid, [$target]);
        self::assertSame('assigned', $result[$target]['state']);
        return array_column($result[$target]['assignments'], null, 'assignmentid')[$assignment];
    }

    /** Открывает разрешённую панель без отправки команды подтверждения. */
    private function open_material_view(int $userid, array $role): void {
        $cm = $this->assignment_cm($userid);
        $target = $role['targetnodeid'];
        $branch = $role['branchnodeid'];
        $route = page_view::parse_request([
            'pageid' => 'Page', 'variant' => "$target.$branch", 'assignment' => "$target.{$role['assignmentid']}",
        ]);
        $prepared = page_view::prepare($cm, $cm->context, $userid, $route, openview: true);
        self::assertSame([$target => $branch], $prepared['page']['selectedchoices']);
    }

    /** Проверяет результат чистого чтения обязательства для точной ветви и прохода. */
    private function assert_material_evidence(array $roles, array $viewed): void {
        $cm = $this->assignment_cm();
        $publication = reader::read_display_publication($cm);
        self::assertNotNull($publication);
        $role = reset($roles);
        $contextroles = [];
        foreach ($roles as $userid => $member) {
            $contextroles[$userid] = [
                'roleindex' => $member['roleindex'], 'branchnodeid' => $member['branchnodeid'],
                'materialviewed' => $viewed[$userid],
            ];
        }
        $evidence = work::assignment_completion($cm, $publication, [
            'assignmentid' => $role['assignmentid'], 'targetnodeid' => $role['targetnodeid'], 'passno' => $role['passno'],
            'roles' => $contextroles,
        ]);
        ksort($viewed);
        ksort($evidence);
        self::assertSame($viewed, $evidence);
    }

    /** Передаёт подтверждённый факт просмотра в общую транзакцию владельца цикла. */
    private function record_material_view(int $userid, array $role): void {
        global $DB;
        $cm = $this->assignment_cm($userid);
        $publication = reader::read_display_publication($cm);
        self::assertNotNull($publication);
        $lock = cycle::lock_assignment($role['assignmentid']);
        self::assertNotFalse($lock);
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $current = context::require_current(
                    $cm, $publication, $role['targetnodeid'], $userid, $role['assignmentid'], $role['passno'],
                );
                $saved = cycle::record_completion($current, true, time());
                self::assertTrue($saved['changed']);
                self::assertTrue($saved['context']['complete']);
                $transaction->allow_commit();
            } catch (Throwable $exception) {
                $transaction->rollback($exception);
            }
        } finally {
            $lock->release();
        }
    }
}
