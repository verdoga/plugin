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
use core\lock\lock_config;
use mod_smoothlingua\local\content\multifill_preparation;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\import\queue;
use mod_smoothlingua\local\import\worker;
use moodle_database;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

require_once(__DIR__ . '/assignment_fixture.php');

/**
 * Проверяет сверку совместных связей с Moodle и подтверждённой публикацией.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(reconcile::class)]
final class reconcile_test extends \advanced_testcase {
    use assignment_fixture;

    /** Даёт импорту подтвердить внешнюю транзакцию порции. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
    }

    /** Перемена состава сразу отвергает старую сдачу и затем закрывает только затронутую связь. */
    public function test_membership_change_is_stale_before_filtered_reconciliation(): void {
        global $DB;

        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        [$learner, $old, $new, $other] = $this->assignment_users(4);
        $changed = $this->assignment_group([$learner, $old]);
        $stable = $this->assignment_group([$learner, $other]);
        $saved = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$changed, $stable]));
        self::assertSame('saved', $saved['status']);
        $assignments = array_column($saved['bindings'], 'assignmentid', 'groupid');
        self::assertTrue(groups_remove_member($changed, $old));
        self::assertTrue(groups_add_member($changed, $new));
        $where = ['groupid' => $changed];
        self::assertSame($assignments[$changed], (int) $DB->get_field(
            'smoothlingua_groupbind', 'assignmentid', $where, MUST_EXIST,
        ));
        $this->assert_stale_action($learner, $nodeid, $assignments[$changed]);

        $this->setAdminUser();
        reconcile::affected_course($this->courseid, null, $new, 0, 10);
        self::assertNull($DB->get_field('smoothlingua_groupbind', 'assignmentid', $where, MUST_EXIST));
        self::assertSame('membership_changed', $DB->get_field('smoothlingua_groupbind', 'reason', $where, MUST_EXIST));
        self::assertNotNull($DB->get_field(
            'smoothlingua_grpassign', 'timeclosed', ['id' => $assignments[$changed]], MUST_EXIST,
        ));
        self::assertSame(2, $DB->count_records('smoothlingua_grprole', ['assignmentid' => $assignments[$changed]]));
        self::assertSame($assignments[$stable], (int) $DB->get_field(
            'smoothlingua_groupbind', 'assignmentid', ['groupid' => $stable], MUST_EXIST,
        ));

        $this->setUser($this->teacherid);
        self::assertSame('needs_reassignment', $this->assignment_row($nodeid)['state']);
        $updated = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$changed, $stable]));
        self::assertSame('saved', $updated['status']);
        $newids = array_column($updated['bindings'], 'assignmentid', 'groupid');
        self::assertSame($assignments[$stable], $newids[$stable]);
        self::assertNotSame($assignments[$changed], $newids[$changed]);
    }

    /** Переименование сохраняет назначение и меняет только актуальную подпись Moodle. */
    public function test_rename_preserves_roles_and_historical_group_label(): void {
        global $DB;

        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        [$learner, $partner] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$learner, $partner], ['name' => 'Original pair']);
        $saved = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$groupid]));
        self::assertSame('saved', $saved['status']);
        $assignmentid = $saved['bindings'][0]['assignmentid'];
        $group = $DB->get_record('groups', ['id' => $groupid], '*', MUST_EXIST);
        $group->name = 'Renamed pair';
        groups_update_group($group);
        $this->setAdminUser();
        reconcile::affected_course($this->courseid, $groupid, null, 0, 10);
        $this->setUser($this->teacherid);

        $binding = $this->assignment_row($nodeid)['bindings'][0];
        self::assertSame($assignmentid, $binding['assignmentid']);
        self::assertSame('Renamed pair', $binding['groupname']);
        self::assertSame('Original pair', $DB->get_field(
            'smoothlingua_grpassign', 'groupname', ['id' => $assignmentid], MUST_EXIST,
        ));
    }

    /** Публикация сохраняет распределение при переименовании и перестановке постоянных ветвей. */
    public function test_worker_keeps_roles_for_stable_branch_ids_then_closes_changed_scope(): void {
        $this->create_assignment_activity();
        $initial = $this->variant_tree('second');
        $nodeid = $this->publish_assignment_revision($initial)['block'];
        $groupid = $this->assignment_group($this->assignment_users(2));
        $assignmentid = $this->save_pair($nodeid, $groupid);
        $roles = $this->saved_roles($assignmentid);
        $neworder = [
            ['block', 'variants', null], ['second', 'variant', 'block', null, 'Renamed second'],
            ['second-material', 'text', 'second'], ['first', 'variant', 'block', null, 'Renamed first'],
            ['first-material', 'text', 'first'],
        ];
        $this->run_replacement($neworder, 2);
        self::assertSame($assignmentid, $this->assignment_row($nodeid)['bindings'][0]['assignmentid']);
        self::assertSame($roles, $this->saved_roles($assignmentid));

        $tree = [...$this->variant_tree('third'), ['new-speaking', 'task', null, true]];
        $newnodes = $this->run_replacement($tree, 3);
        $this->assert_closed_by_publication($nodeid, $assignmentid, 'branches_changed');
        self::assertSame('default_individual', $this->assignment_row($newnodes['new-speaking'])['state']);
        self::assertSame($roles, $this->saved_roles($assignmentid));
    }

    /** Удаление цели оставляет известный преподавателю путь урока и историю назначения. */
    public function test_worker_retains_missing_target_for_teacher(): void {
        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['old-speaking', 'task', null, true]])['old-speaking'];
        $groupid = $this->assignment_group($this->assignment_users(2));
        $assignmentid = $this->save_pair($nodeid, $groupid);

        $newnodes = $this->run_replacement([['new-speaking', 'task', null, true]], 2);
        $this->assert_closed_by_publication($nodeid, $assignmentid, 'target_missing');
        self::assertSame($this->cmid, $this->assignment_row($nodeid)['cmid']);
        self::assertSame('default_individual', $this->assignment_row($newnodes['new-speaking'])['state']);
    }

    /** Новое обязательное упражнение пересчитывает открытый проход и отменяет принятый обмен. */
    public function test_worker_reopens_completion_when_stable_branch_gains_required_work(): void {
        global $DB;

        $this->create_assignment_activity();
        $initial = $this->variant_tree('second');
        $nodes = $this->publish_assignment_revision($initial);
        $groupid = $this->assignment_group($this->assignment_users(2));
        $assignmentid = $this->save_pair($nodes['block'], $groupid);
        $roles = $DB->get_records('smoothlingua_grprole', ['assignmentid' => $assignmentid]);
        $usersbybranch = array_column($roles, 'userid', 'branchnodeid');
        $opened = ['assignmentid' => $assignmentid, 'passno' => 1];
        $first = $opened + ['userid' => (int) $usersbybranch[$nodes['first']]];
        $second = $opened + ['userid' => (int) $usersbybranch[$nodes['second']]];
        $viewed = time();
        $DB->set_field('smoothlingua_grppass', 'timecomplete', $viewed, $opened);
        $DB->set_field('smoothlingua_grppass', 'timeswap', $viewed, $second);

        array_splice($initial, 3, 0, [['new-work', 'question', 'first', null, 'Answer this question.']]);
        $this->run_replacement($initial, 2);
        self::assertSame($assignmentid, $this->assignment_row($nodes['block'])['bindings'][0]['assignmentid']);
        self::assertNull($DB->get_field('smoothlingua_grppass', 'timecomplete', $first, MUST_EXIST));
        self::assertSame($viewed, (int) $DB->get_field('smoothlingua_grppass', 'timecomplete', $second, MUST_EXIST));
        self::assertNull($DB->get_field('smoothlingua_grppass', 'timeswap', $second, MUST_EXIST));
        self::assertSame(2, (int) $DB->get_field('smoothlingua_grpassign', 'confirmversion', ['id' => $assignmentid], MUST_EXIST));
    }

    /** Занятая блокировка назначения оставляет публикацию и контрольную точку открытыми для повтора. */
    public function test_worker_defers_replacement_until_assignment_lock_is_available(): void {
        global $DB;

        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision($this->variant_tree('second'))['block'];
        $groupid = $this->assignment_group($this->assignment_users(2));
        $assignmentid = $this->save_pair($nodeid, $groupid);
        $previous = $this->contentid;
        [$pieceid, $taskid, $contentid] = $this->prepare_replacement($this->variant_tree('third'), 2);
        $this->run_worker_with_occupied_assignment($assignmentid, $pieceid, $taskid);
        $piece = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);
        self::assertSame('retrying', $piece->status);
        self::assertSame('importdefer_lock', $piece->errorcode);
        self::assertSame($previous, $this->published_id());
        self::assertNotSame($taskid, (int) $piece->taskid);
        worker::run($pieceid, (int) $piece->taskid, hrtime(true) + 4_000_000_000);
        self::assertSame($contentid, $this->published_id());
        $this->setUser($this->teacherid);
        $this->assert_closed_by_publication($nodeid, $assignmentid, 'branches_changed');
    }

    /** Возвращает значения снимка ролей в исходном порядке для сравнения после публикации. */
    private function saved_roles(int $assignmentid): array {
        global $DB;

        $roles = $DB->get_records('smoothlingua_grprole', ['assignmentid' => $assignmentid], 'roleindex ASC');
        return array_map(static fn(stdClass $role): array => (array) $role, $roles);
    }

    /** Удерживает ресурс назначения в отдельной сессии, пока worker работает в исходной. */
    private function run_worker_with_occupied_assignment(int $assignmentid, int $pieceid, int $taskid): void {
        global $DB;

        $config = $DB->export_dbconfig();
        $connection = moodle_database::get_driver_instance($config->dbtype, $config->dblibrary);
        self::assertNotNull($connection);
        $connection->connect(
            $config->dbhost,
            $config->dbuser,
            $config->dbpass,
            $config->dbname,
            $config->prefix,
            $config->dboptions ?? null,
        );
        try {
            $original = $DB;
            try {
                $DB = $connection;
                $factory = lock_config::get_lock_factory('mod_smoothlingua_assignment');
            } finally {
                $DB = $original;
            }
            $lock = $factory->get_lock('assignment:' . $assignmentid, 0, 30);
            self::assertNotFalse($lock);
            try {
                worker::run($pieceid, $taskid, hrtime(true) + 4_000_000_000);
            } finally {
                $lock->release();
            }
        } finally {
            $connection->dispose();
        }
    }

    /** Повторяет текущую проверку участника с актуальным Moodle-составом. */
    private function assert_stale_action(int $userid, int $nodeid, int $assignmentid): void {
        $this->setUser($userid);
        $cm = $this->assignment_cm();
        $publication = reader::read_display_publication($cm, true);
        self::assertNotNull($publication);
        $lock = cycle::lock_assignment($assignmentid);
        self::assertNotFalse($lock);
        try {
            context::require_current($cm, $publication, $nodeid, $userid, $assignmentid, 1);
            self::fail('Старое назначение не должно принимать сдачу.');
        } catch (moodle_exception $exception) {
            self::assertSame('assignmentstale', $exception->errorcode);
        } finally {
            $lock->release();
        }
    }

    /** Сохраняет пару через настройки преподавателя, возвращая ID действующего экземпляра. */
    private function save_pair(int $nodeid, int $groupid): int {
        $saved = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$groupid], true));
        self::assertSame('saved', $saved['status']);
        return $saved['bindings'][0]['assignmentid'];
    }

    /** Создаёт двухветвевой блок, где второй постоянный ID может быть заменён. */
    private function variant_tree(string $second): array {
        return [
            ['block', 'variants', null],
            ['first', 'variant', 'block', null, 'First branch'], ['first-material', 'text', 'first'],
            [$second, 'variant', 'block', null, 'Alternative branch'], [$second . '-material', 'text', $second],
        ];
    }

    /** Проверяет закрытие назначений по итогам реально выполненного switchlesson. */
    private function assert_closed_by_publication(int $nodeid, int $assignmentid, string $reason): void {
        global $DB;

        $row = $this->assignment_row($nodeid);
        self::assertSame('needs_reassignment', $row['state']);
        self::assertSame($reason, $row['reason']);
        self::assertNull($row['bindings'][0]['assignmentid']);
        self::assertSame($reason, $row['bindings'][0]['reason']);
        self::assertNotNull($DB->get_field('smoothlingua_grpassign', 'timeclosed', ['id' => $assignmentid], MUST_EXIST));
    }

    /** Выполняет штатную порцию публикации рабочего импорта из подготовленного состояния. */
    private function run_replacement(array $tree, int $version): array {
        global $DB;

        [$pieceid, $taskid, $contentid, $nodes] = $this->prepare_replacement($tree, $version);
        worker::run($pieceid, $taskid, hrtime(true) + 4_000_000_000);
        self::assertSame('done', $DB->get_field('smoothlingua_imp_piece', 'status', ['id' => $pieceid], MUST_EXIST));
        self::assertSame($contentid, $this->published_id());
        $this->contentid = $contentid;
        $this->setUser($this->teacherid);
        return $nodes;
    }

    /** @return array{int,int,int,array<string,int>} Порция, задача, новая редакция и её постоянные ID. */
    private function prepare_replacement(array $tree, int $version): array {
        global $DB, $USER;

        $this->setAdminUser();
        $jobid = (int) $DB->insert_record('smoothlingua_import', [
            'courseid' => $this->courseid, 'userid' => $USER->id, 'mode' => 'replace', 'phase' => 'publishing',
            'status' => 'queued', 'draftitemid' => file_get_unused_draft_itemid(), 'zipname' => 'assignment.zip',
            'zipbytes' => 100, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $scopeid = (int) $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $jobid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
        ]);
        $lesson = $DB->get_record('smoothlingua_lesson', ['id' => $this->lessonid], 'id, sourceid, sourcekey', MUST_EXIST);
        $planid = (int) $DB->insert_record('smoothlingua_imp_lesson', [
            'importid' => $jobid, 'planscopeid' => $scopeid, 'lessonid' => $this->lessonid, 'cmid' => $this->cmid,
            'sourceid' => $lesson->sourceid, 'sourcekey' => $lesson->sourcekey, 'entryname' => 'lesson.json',
            'version' => $version, 'expectedversion' => $version - 1, 'sortindex' => 0, 'title' => 'Assignment lesson',
            'linecount' => 1, 'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'publishing', 'timeprepared' => time(),
        ]);
        [$contentid, $nodes] = $this->stage_assignment_revision($tree, $version, $planid);
        $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $jobid, 'phase' => 'copyzip', 'sortindex' => 1, 'status' => 'done',
            'cursorstate' => multifill_preparation::IMPORT_CURSOR, 'timemodified' => time(),
        ]);
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $jobid, 'planscopeid' => $scopeid, 'importlessonid' => $planid,
            'phase' => 'switchlesson', 'sortindex' => 2, 'status' => 'queued', 'timemodified' => time(),
        ]);
        $taskid = queue::enqueue($pieceid);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', $taskid, ['id' => $pieceid]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $pieceid, ['id' => $jobid]);
        return [$pieceid, $taskid, $contentid, $nodes];
    }

    /** Читает действующий указатель урока после работы порции. */
    private function published_id(): int {
        global $DB;

        return (int) $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $this->lessonid], MUST_EXIST);
    }
}
