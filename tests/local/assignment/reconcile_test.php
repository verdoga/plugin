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
use core\task\manager;
use mod_smoothlingua\local\content\multifill_preparation;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\import\queue;
use mod_smoothlingua\local\import\worker;
use mod_smoothlingua\task\reconcile_assignments;
use mod_smoothlingua\task\refresh_assignment_completion;
use mod_smoothlingua\task\sweep_assignments;
use moodle_database;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
#[CoversClass(reconcile_assignments::class)]
#[CoversClass(sweep_assignments::class)]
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

    /** @return array<string,array{bool}> Сверка от события и обход по расписанию. */
    public static function reconciliation_tasks(): array {
        return ['событие Moodle' => [false], 'плановый обход' => [true]];
    }

    /** Обе задачи сверяют обычный курс Moodle с пустым маркером удаления. */
    #[DataProvider('reconciliation_tasks')]
    public function test_tasks_close_stale_binding_in_course_with_null_deletion_marker(bool $scheduled): void {
        global $DB;

        $this->create_assignment_activity();
        self::assertNull($DB->get_field('course', 'deletioninprogress', ['id' => $this->courseid], MUST_EXIST));
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        [$learner, $partner] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$learner, $partner]);
        $assignmentid = $this->save_pair($nodeid, $groupid);
        $before = manager::get_adhoc_tasks(reconcile_assignments::class);
        self::assertTrue(groups_remove_member($groupid, $partner));
        $this->setAdminUser();

        if ($scheduled) {
            $before = manager::get_adhoc_tasks(reconcile_assignments::class);
            (new sweep_assignments())->execute();
            $scans = $this->new_course_reconciliations($before, 0);
            self::assertCount(1, $scans);
            $before = manager::get_adhoc_tasks(reconcile_assignments::class);
            $scans[0]->execute();
        }
        $tasks = $this->new_course_reconciliations($before, $this->courseid);
        self::assertCount(1, $tasks);
        $tasks[0]->execute();
        $where = ['groupid' => $groupid];
        self::assertNull($DB->get_field('smoothlingua_groupbind', 'assignmentid', $where, MUST_EXIST));
        self::assertSame('membership_changed', $DB->get_field('smoothlingua_groupbind', 'reason', $where, MUST_EXIST));

        self::assertTrue(groups_add_member($groupid, $partner));
        $this->setUser($this->teacherid);
        self::assertSame('needs_reassignment', $this->assignment_row($nodeid)['state']);
        $this->assert_stale_action($learner, $nodeid, $assignmentid);
    }

    /** Возвращение группового режима обновляет Moodle-выполнение, даже если все связи закрыты. */
    public function test_course_mode_return_refreshes_completion_for_closed_binding(): void {
        $this->create_assignment_activity(completion: true);
        $nodeid = $this->publish_assignment_revision($this->variant_tree('second'))['block'];
        [$learner, $partner] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$learner, $partner]);
        $this->save_pair($nodeid, $groupid);

        $this->change_course_groupmode_and_refresh(NOGROUPS);
        self::assertSame(COMPLETION_COMPLETE, $this->stored_completion($learner));
        $this->setUser($this->teacherid);
        $row = $this->assignment_row($nodeid);
        self::assertSame('moodle_no_groups', $row['reason']);
        self::assertNull($row['bindings'][0]['assignmentid']);

        $this->change_course_groupmode_and_refresh(VISIBLEGROUPS);
        self::assertSame(COMPLETION_INCOMPLETE, $this->stored_completion($learner));
        $this->setUser($this->teacherid);
        $row = $this->assignment_row($nodeid);
        self::assertSame('needs_reassignment', $row['state']);
        self::assertNull($row['bindings'][0]['assignmentid']);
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

    /** @return array<string,array{string,string}> Оба направления смены применимого вида цели. */
    public static function changed_target_kinds(): array {
        return [
            'речь стала блоком ветвей' => ['speaking', 'variants'],
            'блок ветвей стал речью' => ['variants', 'speaking'],
        ];
    }

    /** Смена вида при том же постоянном ID отделяет прежнее назначение от новой настройки. */
    #[DataProvider('changed_target_kinds')]
    public function test_worker_exposes_current_and_historical_target_when_kind_changes(string $before, string $after): void {
        $this->create_assignment_activity();
        $trees = ['speaking' => [['block', 'task', null, true]], 'variants' => $this->variant_tree('second')];
        $nodeid = $this->publish_assignment_revision($trees[$before])['block'];
        [$learner, $partner] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$learner, $partner]);
        $oldid = $this->save_pair($nodeid, $groupid);
        $roles = $this->saved_roles($oldid);
        $oldcommand = $this->assignment_command($nodeid, 'pair', [$groupid]);
        [$preview] = config::preview($this->courseid, $this->teacherid, [$oldcommand]);
        $oldconfirmation = ['nodeid' => $nodeid, 'confirmtoken' => $preview['confirmtoken']];

        $nodes = $this->run_replacement($trees[$after], 2);
        self::assertSame($nodeid, $nodes['block']);
        $live = $this->assert_changed_target_rows($nodeid, $groupid, $before, $after);
        [$stale] = config::apply($this->courseid, $this->teacherid, [$oldconfirmation]);
        self::assertSame('stale', $stale['status']);
        self::assertSame('stale_settings', $stale['reason']);

        $saved = $this->apply_assignment(array_replace($oldcommand, ['expected' => $live['expected'], 'swaproles' => true]));
        self::assertSame('saved', $saved['status']);
        $newid = array_column($saved['bindings'], 'assignmentid', 'groupid')[$groupid];
        self::assertNotSame($oldid, $newid);
        $this->assert_role_history_after_kind_change($learner, $nodeid, $oldid, $roles, $newid, $after);
    }

    /** Замена цели нового вида не позволяет преподавателю снять закрытую скрытую связь прежнего вида. */
    public function test_kind_change_preserves_hidden_binding_when_replacement_is_denied(): void {
        global $DB;

        $this->create_assignment_activity(SEPARATEGROUPS);
        $nodeid = $this->publish_assignment_revision([['block', 'task', null, true]])['block'];
        [$learner, $partner, $other] = $this->assignment_users(3);
        $hidden = $this->assignment_group([$learner, $partner]);
        $visible = $this->assignment_group([$learner, $other, $this->teacherid]);
        $assignmentid = $this->save_pair($nodeid, $hidden);
        $roles = $this->saved_roles($assignmentid);
        $replacement = $this->run_replacement($this->variant_tree('second'), 2);
        self::assertSame($nodeid, $replacement['block']);
        $where = ['groupid' => $hidden];
        $binding = $DB->get_record('smoothlingua_groupbind', $where, '*', MUST_EXIST);
        self::assertNull($binding->assignmentid);
        self::assertSame('target_kind_changed', $binding->reason);

        $this->assert_hidden_replacement_denied($nodeid, $hidden, $visible);
        self::assertSame((array) $binding, (array) $DB->get_record('smoothlingua_groupbind', $where, '*', MUST_EXIST));
        self::assertFalse($DB->record_exists('smoothlingua_groupbind', ['groupid' => $visible]));
        self::assertSame($roles, $this->saved_roles($assignmentid));
        $this->setUser($learner);
        $history = context::history($this->cmid, $nodeid, $learner, $assignmentid, 1);
        self::assertNotNull($history);
        self::assertSame($hidden, $history['groupid']);
        self::assertNotNull($history['timeclosed']);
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

    /** @return list<reconcile_assignments> Новые задачи нужного курса от проверяемого Moodle-действия. */
    private function new_course_reconciliations(array $before, int $courseid): array {
        $new = array_diff_key(manager::get_adhoc_tasks(reconcile_assignments::class), $before);
        return array_values(array_filter(
            $new,
            static fn(reconcile_assignments $task): bool => $task->get_custom_data()->courseid === $courseid,
        ));
    }

    /** Меняет принудительный режим курса и выполняет новые задачи, поставленные по реальному событию. */
    private function change_course_groupmode_and_refresh(int $mode): void {
        global $DB;

        $this->setAdminUser();
        $reconciliations = manager::get_adhoc_tasks(reconcile_assignments::class);
        $refreshes = manager::get_adhoc_tasks(refresh_assignment_completion::class);
        $course = $DB->get_record('course', ['id' => $this->courseid], '*', MUST_EXIST);
        $course->groupmode = $mode;
        $course->groupmodeforce = 1;
        update_course($course);
        $tasks = $this->new_course_reconciliations($reconciliations, $this->courseid);
        self::assertNotEmpty($tasks);
        foreach ($tasks as $task) {
            $task->execute();
        }
        $new = array_diff_key(manager::get_adhoc_tasks(refresh_assignment_completion::class), $refreshes);
        $own = array_filter(
            $new,
            fn(refresh_assignment_completion $task): bool => $task->get_custom_data()->cmid === $this->cmid,
        );
        self::assertNotEmpty($own);
        foreach ($own as $task) {
            $task->execute();
        }
    }

    /** Читает сохранённое Moodle-выполнение без нового пересчёта. */
    private function stored_completion(int $userid): int {
        $completion = new \completion_info(get_course($this->courseid));
        return (int) $completion->get_data($this->assignment_cm($userid), false, $userid)->completionstate;
    }

    /** Две строки с одним постоянным ID имеют разное назначение и область допустимого действия. */
    private function assert_changed_target_rows(int $nodeid, int $groupid, string $before, string $after): array {
        $targets = config::list_targets($this->courseid, $this->teacherid, [], 0, 100);
        self::assertSame(2, $targets['total']);
        $rows = array_column($targets['rows'], null, 'kind');
        self::assertSame($nodeid, $rows[$before]['nodeid']);
        self::assertSame($nodeid, $rows[$after]['nodeid']);
        self::assertSame($this->cmid, $rows[$before]['cmid']);
        self::assertFalse($rows[$before]['selectable']);
        self::assertSame('needs_reassignment', $rows[$before]['state']);
        self::assertSame('target_kind_changed', $rows[$before]['reason']);
        $old = array_column($rows[$before]['bindings'], null, 'groupid')[$groupid];
        self::assertNull($old['assignmentid']);
        self::assertSame('target_kind_changed', $old['reason']);
        self::assertTrue($rows[$after]['selectable']);
        self::assertSame('default_individual', $rows[$after]['state']);
        self::assertSame('individual', $rows[$after]['mode']);
        self::assertFalse($rows[$after]['explicit']);
        self::assertSame([], $rows[$after]['bindings']);
        return $rows[$after];
    }

    /** Повторяет замену через предварительный просмотр актуальной строки при ограниченном доступе к составам. */
    private function assert_hidden_replacement_denied(int $nodeid, int $hidden, int $visible): void {
        global $DB;

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $this->assignment_cm()->context->id, true);
        $this->setUser($this->teacherid);
        self::assertSame([$visible], array_column(groups::visible_groups($this->assignment_cm(), $this->teacherid), 'id'));
        $catalog = config::list_targets($this->courseid, $this->teacherid, [], 0, 100);
        $rows = array_column($catalog['rows'], null, 'kind');
        self::assertSame([], $rows['speaking']['bindings']);
        self::assertTrue($rows['variants']['selectable']);

        $result = $this->apply_assignment([
            'nodeid' => $nodeid, 'operation' => 'replace', 'mode' => 'pair', 'groupids' => [$visible],
            'swaproles' => true, 'waitconfirmed' => false, 'expected' => $rows['variants']['expected'],
        ]);
        self::assertSame('denied', $result['status']);
        self::assertSame('hidden_bindings', $result['reason']);
        self::assertNotContains($hidden, array_column($result['bindings'], 'groupid'));
    }

    /** Старая роль доступна в истории, а учебный допуск использует только вновь выданное назначение. */
    private function assert_role_history_after_kind_change(
        int $learner,
        int $nodeid,
        int $oldid,
        array $roles,
        int $newid,
        string $kind,
    ): void {
        self::assertSame($roles, $this->saved_roles($oldid));
        $role = array_column($roles, null, 'userid')[$learner];
        $oldbranch = $role['branchnodeid'] === null ? null : (int) $role['branchnodeid'];
        $this->setUser($learner);
        $history = context::history($this->cmid, $nodeid, $learner, $oldid, 1);
        self::assertNotNull($history);
        self::assertNotNull($history['timeclosed']);
        self::assertSame((int) $role['roleindex'], $history['roleindex']);
        self::assertSame($oldbranch, $history['branchnodeid']);

        $cm = $this->assignment_cm($learner);
        $publication = reader::read_display_publication($cm, true);
        self::assertNotNull($publication);
        $scope = context::resolve($cm, $publication, $learner, [$nodeid])[$nodeid];
        self::assertSame('assigned', $scope['state']);
        self::assertSame([$newid], array_column($scope['assignments'], 'assignmentid'));
        $newbranch = $scope['assignments'][0]['branchnodeid'];
        self::assertSame($kind === 'speaking', $newbranch === null);
        self::assertNotSame($oldbranch, $newbranch);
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
