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

use context_course;
use core_courseformat\formatactions;
use mod_smoothlingua\local\assignment\context as assignment_context;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\local\speaking\access as speaking_access;
use mod_smoothlingua\output\meeting_view;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

require_once(__DIR__ . '/scope_fixture.php');

/**
 * Проверяет текущий учебный допуск к встрече и происхождение назначения.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(access::class)]
#[CoversClass(links::class)]
#[CoversClass(assignment_context::class)]
final class access_test extends \advanced_testcase {
    use scope_fixture;

    /** Создаёт обычный курс и настоящие зачисления Moodle. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->create_assignment_activity(SEPARATEGROUPS);
    }

    /** Проверяет право на список и точное назначение раздельно для участников и других аккаунтов. */
    public function test_course_listing_and_pair_admission_require_real_learner(): void {
        global $DB;

        [$first, $second, $nodeid, $groupid, $assignmentid] = $this->assigned_pair();
        [$outsider] = $this->assignment_users(1);
        $unenrolled = (int) $this->getDataGenerator()->create_user()->id;
        $course = $DB->get_record('course', ['id' => $this->courseid], '*', MUST_EXIST);
        $this->setUser($first);
        self::assertTrue(access::can_list($course, $first));
        self::assertTrue(access::can_list($course, $outsider));
        self::assertTrue(access::in_learner_mode($this->assignment_cm($first), $first));
        $goal = access::goal($this->courseid, $this->cmid, $nodeid, $groupid, $first);
        self::assertNotNull($goal);
        self::assertSame([$first, $second], $goal['members']);
        self::assertSame($assignmentid, $goal['assignmentid']);
        self::assertNull(access::goal($this->courseid, $this->cmid, $nodeid, $groupid, $outsider));

        $this->setGuestUser();
        self::assertFalse(access::can_list($course, (int) guest_user()->id));
        $this->setAdminUser();
        self::assertFalse(access::can_list($course, $unenrolled));
        self::assertFalse(access::can_list($course, (int) get_admin()->id));
        self::assertFalse(access::can_list($course, $this->teacherid));
        self::assertNull(access::goal($this->courseid, $this->cmid, $nodeid, $groupid, $unenrolled));
        self::assertNotNull(access::goal($this->courseid, $this->cmid, $nodeid, $groupid, $second));
    }

    /** Сопоставляет браузерный допуск порции с отдельным чтением точных групп и версий. */
    public function test_batch_matches_separate_admissions_and_rejects_stale_state(): void {
        global $DB;
        [$author, $peer, $nodeid, $groupid, $assignmentid] = $this->assigned_pair();
        $othergroup = $this->assignment_group([$author, $peer], [
            'name' => $DB->get_field('groups', 'name', ['id' => $groupid], MUST_EXIST),
        ]);
        $otherassignment = $this->bind_pairs($nodeid, [$groupid, $othergroup])[$othergroup];
        $one = $this->create_meeting($author, $nodeid, $assignmentid);
        $two = $this->create_meeting($author, $nodeid, $otherassignment);
        $keys = ['meetingid' => $two['meetingid'], 'proposalid' => $two['proposalid']];
        $this->command($peer, 'accept_time', $keys);
        $request = $this->command($author, 'request_cancellation', $keys);
        self::assertSame('applied', $request['outcome']);
        $now = time();
        $ids = [$one['meetingid'], $two['meetingid']];
        $raw = reader::list_for_user($this->courseid, $peer, 0, 25, $now);
        $batch = reader::states($this->courseid, $raw['meetingids'], $now);
        self::assertSame($ids, array_keys($batch['states']));
        $states = [];
        $goals = [];
        foreach ($ids as $id) {
            $individual = meeting_view::admitted($id, $peer, $now);
            self::assertNotNull($individual);
            $states[$id] = $individual['state'];
            $goals[$id] = $individual['goals'][0]['groupid'];
        }
        self::assertSame($states, $batch['states']);
        self::assertSame([$groupid, $othergroup], array_values($goals));
        $listing = meeting_view::admitted_batch($this->courseid, $peer, $now, $raw, static fn(array $state): bool => true);
        self::assertSame($goals, array_map(static fn(array $row): int => $row['goals'][0]['groupid'], $listing['admitted']));

        $started = $states[$two['meetingid']]['proposal']['timestart'];
        $history = meeting_view::admitted_batch($this->courseid, $peer, $started, $raw, static fn(array $state): bool =>
            $state['historical']);
        self::assertSame([$two['meetingid']], array_keys($history['admitted']));
        self::assertSame('expired', $history['admitted'][$two['meetingid']]['state']['cancelstatus']);

        // Чужой указатель должен отклоняться даже при наличии его законного владельца в той же порции.
        $DB->set_field('smoothlingua_meet', 'proposalid', $two['proposalid'], ['id' => $one['meetingid']]);
        $DB->set_field('smoothlingua_meet', 'cancelid', $request['cancelid'], ['id' => $one['meetingid']]);
        self::assertSame([$two['meetingid'] => true], reader::unchanged($this->courseid, $peer, $batch['versions']));
        self::assertSame([$two['meetingid']], array_keys(reader::states($this->courseid, $ids, $now)['states']));
        $DB->set_field('smoothlingua_meet', 'proposalid', $one['proposalid'], ['id' => $one['meetingid']]);
        $fresh = reader::states($this->courseid, $ids, $now);
        self::assertNull($fresh['states'][$one['meetingid']]['cancellation']);

        // Состав Moodle меняется между объективным и пользовательским чтением.
        groups_remove_member($groupid, $peer);
        $admitted = access::browser_meetings($this->courseid, $batch['states'], $batch['publications'], $peer);
        self::assertSame([$two['meetingid']], array_keys($admitted));

        // Старая ревизия не подходит для допуска даже при том же устойчивом ID цели.
        $this->publish_assignment_revision([['speech', 'task', null, true]], 2);
        self::assertSame([], access::browser_meetings($this->courseid, $batch['states'], $batch['publications'], $peer));
    }

    /** Длинная цепочка попеременного обмена ролями сохраняет состав через границу порций. */
    public function test_batch_preserves_role_handoff_across_assignment_batches(): void {
        global $DB;
        [$author, $peer, $nodeid, $groupid, $assignmentid] = $this->assigned_pair();
        $meeting = $this->create_meeting($author, $nodeid, $assignmentid);
        $original = (array) $DB->get_record('smoothlingua_grpassign', ['id' => $assignmentid], '*', MUST_EXIST);
        $roles = $DB->get_records('smoothlingua_grprole', ['assignmentid' => $assignmentid], 'userid');
        $boundid = $assignmentid;
        for ($version = 1; $version <= 27; $version++) {
            $changed = (int) $original['timecreated'] + $version;
            $DB->update_record('smoothlingua_grpassign', [
                'id' => $boundid, 'closereason' => 'roles_changed', 'timeclosed' => $changed,
            ]);
            $boundid = (int) $DB->insert_record('smoothlingua_grpassign', [
                'swaproles' => $version % 2, 'timecreated' => $changed,
            ] + $original);
            foreach ($roles as $role) {
                $DB->insert_record('smoothlingua_grprole', ['assignmentid' => $boundid] + (array) $role);
            }
        }
        $DB->set_field('smoothlingua_groupcfg', 'swaproles', 1, ['id' => $original['cfgid']]);
        $DB->set_field('smoothlingua_groupbind', 'assignmentid', $boundid, ['cfgid' => $original['cfgid'], 'groupid' => $groupid]);

        $now = time();
        $id = $meeting['meetingid'];
        $state = reader::state($id, $now);
        $batch = reader::states($this->courseid, [$id], $now);
        self::assertSame($boundid, $state['goals'][0]['assignmentid']);
        self::assertTrue($state['goals'][0]['facts']['current']['rolehandoff']);
        self::assertSame($state, $batch['states'][$id]);
        self::assertSame([$id], array_keys(access::browser_meetings($this->courseid, $batch['states'], $batch['publications'], $peer)));
    }

    /** Обычная запись зачисления начинает и прекращает действовать независимо от кэша сеанса. */
    #[TestWith(['suspended enrolment'])]
    #[TestWith(['expired enrolment'])]
    #[TestWith(['future enrolment'])]
    #[TestWith(['suspended account'])]
    #[TestWith(['deleted account'])]
    public function test_stale_moodle_session_does_not_keep_meeting_access(string $condition): void {
        global $DB;

        [$author, $peer, $nodeid, $groupid, $assignmentid] = $this->assigned_pair();
        $created = $this->create_meeting($author, $nodeid, $assignmentid);
        $meetingid = $created['meetingid'];
        $proposalid = $created['proposalid'];
        $this->setUser($peer);
        self::assertNotNull(access::meeting($this->meeting_state($meetingid), $peer));
        self::assertTrue(is_enrolled(context_course::instance($this->courseid), $peer, '', true));
        $this->change_live_eligibility($peer, $condition);

        self::assertNull(access::meeting($this->meeting_state($meetingid), $peer));
        self::assertNull(access::goal($this->courseid, $this->cmid, $nodeid, $groupid, $peer));
        $this->assert_vote_denied($peer, $meetingid, $proposalid);
        self::assertNull($DB->get_field('smoothlingua_meetaccept', 'timeaccepted', [
            'proposalid' => $proposalid, 'userid' => $peer,
        ], MUST_EXIST));
    }

    /** Предпросмотр и штатное переключение роли дают разные права одной учётной записи. */
    public function test_teacher_with_own_assignment_can_vote_only_in_switched_learner_mode(): void {
        global $DB;

        [$learner] = $this->assignment_users(1);
        $context = context_course::instance($this->courseid);
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        role_assign($studentrole, $this->teacherid, $context->id);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $groupid = $this->assignment_group([$this->teacherid, $learner]);
        $assignmentid = $this->bind_pairs($nodeid, [$groupid])[$groupid];
        $meeting = $this->create_meeting($learner, $nodeid, $assignmentid);
        $this->setUser($this->teacherid);

        $course = $DB->get_record('course', ['id' => $this->courseid], '*', MUST_EXIST);
        self::assertNotNull(access::meeting($this->meeting_state($meeting['meetingid']), $this->teacherid));
        self::assertFalse(access::in_learner_mode($this->assignment_cm(), $this->teacherid));
        self::assertFalse(access::can_list($course, $this->teacherid));
        $this->assert_vote_denied($this->teacherid, $meeting['meetingid'], $meeting['proposalid']);

        self::assertTrue(role_switch($studentrole, $context));
        try {
            self::assertTrue(access::in_learner_mode($this->assignment_cm(), $this->teacherid));
            self::assertTrue(access::can_list($course, $this->teacherid));
            $accepted = $this->command($this->teacherid, 'accept_time', [
                'meetingid' => $meeting['meetingid'], 'proposalid' => $meeting['proposalid'],
            ]);
            self::assertSame('applied', $accepted['outcome']);
            self::assertSame('confirmed', $this->meeting_state($meeting['meetingid'])['time_state']);
        } finally {
            role_switch(0, $context);
        }
    }

    /** Две группы одного имени и состава не делят ключ встречи. */
    public function test_exact_group_separates_equal_names_and_equal_members(): void {
        [$author, $peer] = $this->assignment_users(2);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $properties = ['name' => 'Equal names'];
        $first = $this->assignment_group([$author, $peer], $properties);
        $second = $this->assignment_group([$author, $peer], $properties);
        $assignments = $this->bind_pairs($nodeid, [$first, $second]);

        $this->setUser($author);
        $plan = access::plan($this->courseid, $this->cmid, $nodeid, $author);
        self::assertEqualsCanonicalizing(array_values($assignments), array_column($plan['assignments'], 'assignmentid'));
        foreach ([$first, $second] as $groupid) {
            $goal = access::goal($this->courseid, $this->cmid, $nodeid, $groupid, $author);
            self::assertNotNull($goal);
            self::assertSame($groupid, $goal['groupid']);
            self::assertSame($assignments[$groupid], $goal['assignmentid']);
            self::assertSame([$author, $peer], $goal['members']);
        }
        $one = $this->create_meeting($author, $nodeid, $assignments[$first]);
        $two = $this->create_meeting($author, $nodeid, $assignments[$second]);
        self::assertNotSame($one['meetingid'], $two['meetingid']);
        self::assertSame($first, $this->meeting_state($one['meetingid'])['groupid']);
        self::assertSame($second, $this->meeting_state($two['meetingid'])['groupid']);
    }

    /** Изменение режима Moodle и ограничений группы сразу выключает старую учебную привязку. */
    #[TestWith(['module no groups'])]
    #[TestWith(['forced no groups'])]
    #[TestWith(['excluded by grouping'])]
    #[TestWith(['participation disabled'])]
    public function test_group_limits_revoke_a_previously_valid_assignment(string $condition): void {
        [$author, $peer, $nodeid, $groupid, $assignmentid] = $this->assigned_pair();
        $meeting = $this->create_meeting($author, $nodeid, $assignmentid);
        self::assertNotNull(access::goal($this->courseid, $this->cmid, $nodeid, $groupid, $author));

        $this->limit_group($groupid, $condition);
        $this->setUser($peer);
        self::assertNull(access::goal($this->courseid, $this->cmid, $nodeid, $groupid, $peer));
        $this->assert_vote_denied($peer, $meeting['meetingid'], $meeting['proposalid']);
    }

    /** Скрытая группа с видимым для участников составом не видна посторонним и не зависит от фонового актора. */
    public function test_members_only_group_requires_the_subject_own_membership(): void {
        [$first, $second, $outsider] = $this->assignment_users(3);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $groupid = $this->assignment_group([$first, $second], ['visibility' => GROUPS_VISIBILITY_MEMBERS]);
        $assignmentid = $this->bind_pairs($nodeid, [$groupid])[$groupid];
        $meeting = $this->create_meeting($first, $nodeid, $assignmentid);

        $this->setUser($outsider);
        self::assertNull(access::meeting($this->meeting_state($meeting['meetingid']), $outsider));
        self::assertNotNull(access::meeting($this->meeting_state($meeting['meetingid']), $second));
        $this->setAdminUser();
        self::assertNull(access::meeting($this->meeting_state($meeting['meetingid']), $outsider));
    }

    /** Нода speaking и назначение блока различаются, участник другой ветви сохраняет голос. */
    public function test_variant_pair_can_vote_across_branches_without_granting_the_other_speaking_path(): void {
        [$first, $second, $outsider] = $this->assignment_users(3);
        $nodes = $this->publish_assignment_revision([
            ['block', 'variants', null],
            ['left', 'variant', 'block'],
            ['left-speech', 'task', 'left', true, 'Left speech'],
            ['right', 'variant', 'block'],
            ['right-speech', 'task', 'right', true, 'Right speech'],
            ['individual', 'task', null, true, 'Individual speech'],
        ]);
        $groupid = $this->assignment_group([$first, $second]);
        $assignmentid = $this->bind_pairs($nodes['block'], [$groupid])[$groupid];
        $speech = $nodes['left-speech'];
        $firsthaspath = $this->assert_variant_goal($first, $nodes, $groupid, $assignmentid);
        $secondhaspath = $this->assert_variant_goal($second, $nodes, $groupid, $assignmentid);
        self::assertNotSame($firsthaspath, $secondhaspath);
        self::assertNull(speaking_access::meeting_chat_url($this->assignment_cm($outsider), $speech, $outsider, $assignmentid));

        [$author, $peer] = $firsthaspath ? [$first, $second] : [$second, $first];
        $this->setUser($author);
        self::assertNull(access::goal($this->courseid, $this->cmid, $nodes['individual'], $groupid, $author));
        $meeting = $this->create_meeting($author, $speech, $assignmentid);
        $accepted = $this->command($peer, 'accept_time', [
            'meetingid' => $meeting['meetingid'], 'proposalid' => $meeting['proposalid'],
        ]);
        self::assertSame('applied', $accepted['outcome']);
        self::assertSame('confirmed', $this->meeting_state($meeting['meetingid'])['time_state']);
    }

    /** Смена видимости сохраняет действующее согласование и оставляет только допущенные адреса уроков. */
    public function test_meeting_links_are_deduplicated_and_filtered_per_learner(): void {
        [$author, $peer] = $this->assignment_users(2);
        $nodes = $this->publish_assignment_revision([['one', 'task', null, true], ['two', 'task', null, true]]);
        $groupid = $this->assignment_group([$author, $peer]);
        $first = $this->bind_pairs($nodes['one'], [$groupid])[$groupid];
        $second = $this->bind_pairs($nodes['two'], [$groupid])[$groupid];
        [$othercmid, $othernode, $otherassignment] = $this->another_lesson($groupid);

        $meeting = $this->create_meeting($author, $nodes['one'], $first);
        $this->attach_lesson($author, $meeting, $this->cmid, $nodes['two'], $second);
        $this->attach_lesson($author, $meeting, $othercmid, $othernode, $otherassignment);
        $this->assert_allowed_lesson_links($meeting['meetingid'], $peer, 3, [$this->cmid, $othercmid]);

        $this->setAdminUser();
        set_coursemodule_visible($othercmid, 0);
        $this->assert_allowed_lesson_links($meeting['meetingid'], $peer, 2, [$this->cmid]);
        $this->setAdminUser();
        set_coursemodule_visible($this->cmid, 0);
        $this->setUser($peer);
        self::assertNull(access::meeting($this->meeting_state($meeting['meetingid']), $peer));
    }

    /** Старая и новая версии назначения выдают самостоятельные доказательства причины и времени. */
    public function test_source_facts_preserve_exact_timestamps_and_membership_closure(): void {
        global $DB;

        [$first, $former, $nodeid, $groupid, $old] = $this->assigned_pair();
        [$replacement] = $this->assignment_users(1);
        $oldcreated = time() - 2 * DAYSECS;
        $DB->set_field('smoothlingua_grpassign', 'timecreated', $oldcreated, ['id' => $old]);
        $published = $this->source_facts($nodeid, $groupid, $old);
        self::assertSame([$first, $former], $published['current']['members']);
        self::assertSame($oldcreated, $published['current']['timecreated']);
        self::assertFalse($published['previous']['closed']);
        self::assertNull($published['previous']['timeclosed']);

        $this->replace_member($groupid, $former, $replacement);
        $pending = $this->source_facts($nodeid, $groupid, $old);
        self::assertNull($pending['current']);
        self::assertSame('membership_changed', $pending['previous']['invalidreason']);

        $new = $this->bind_pairs($nodeid, [$groupid])[$groupid];
        self::assertNotSame($old, $new);
        self::assertNull($DB->get_field('smoothlingua_groupbind', 'reason', ['groupid' => $groupid], MUST_EXIST));
        $newcreated = $this->assignment_timestamp($new, 'timecreated');
        self::assertGreaterThan($oldcreated, $newcreated);
        self::assertGreaterThan($oldcreated, $this->assignment_timestamp($old, 'timeclosed'));
        $restored = $this->source_facts($nodeid, $groupid, $old);
        self::assertSame([$first, $replacement], $restored['current']['members']);
        self::assertSame($new, $restored['current']['assignmentid']);
        self::assertSame($newcreated, $restored['current']['timecreated']);
        self::assertSame($old, $restored['previous']['assignmentid']);
        self::assertSame([$first, $former], $restored['previous']['members']);
        self::assertTrue($restored['previous']['closed']);
        self::assertSame('membership_changed', $restored['previous']['closereason']);
        self::assertSame($this->assignment_timestamp($old, 'timeclosed'), $restored['previous']['timeclosed']);
    }

    /** История требует одновременно итогового участия и действующего учебного допуска. */
    public function test_previous_meeting_history_requires_final_snapshot_and_fresh_own_assignment(): void {
        [$author, $former, $nodeid, $groupid, $old] = $this->assigned_pair();
        [$newpeer] = $this->assignment_users(1);
        $meeting = $this->create_meeting($author, $nodeid, $old);
        $keys = ['meetingid' => $meeting['meetingid'], 'proposalid' => $meeting['proposalid']];
        $request = $this->command($author, 'request_cancellation', $keys);
        self::assertSame('applied', $request['outcome']);
        $cancelled = $this->command($former, 'accept_cancellation', $keys + ['cancelid' => $request['cancelid']]);
        self::assertSame('applied', $cancelled['outcome']);
        $historical = $this->meeting_state($meeting['meetingid']);
        self::assertTrue($historical['historical']);
        $formeraccess = access::meeting($historical, $former);
        self::assertNotNull($formeraccess);
        self::assertFalse($formeraccess['canmutate']);

        $this->replace_member($groupid, $former, $newpeer);
        $new = $this->bind_pairs($nodeid, [$groupid])[$groupid];
        $historical = $this->meeting_state($meeting['meetingid']);
        self::assertNotNull(access::goal($this->courseid, $this->cmid, $nodeid, $groupid, $newpeer));
        self::assertNull(access::meeting($historical, $newpeer));
        self::assertNull(access::meeting($historical, $former));
        $remaining = access::meeting($historical, $author);
        self::assertNotNull($remaining);
        self::assertFalse($remaining['canmutate']);
        self::assertSame([$new], array_column($remaining['goals'], 'assignmentid'));
    }

    /** Обновляет первичный источник без очистки положительных результатов текущего Moodle-сеанса. */
    private function change_live_eligibility(int $userid, string $condition): void {
        global $DB;

        if ($condition === 'suspended account' || $condition === 'deleted account') {
            $field = $condition === 'suspended account' ? 'suspended' : 'deleted';
            $DB->set_field('user', $field, 1, ['id' => $userid]);
            return;
        }
        $enrolid = $DB->get_field('enrol', 'id', ['courseid' => $this->courseid, 'enrol' => 'manual'], MUST_EXIST);
        [$field, $value] = match ($condition) {
            'suspended enrolment' => ['status', ENROL_USER_SUSPENDED],
            'expired enrolment' => ['timeend', time() - DAYSECS],
            'future enrolment' => ['timestart', time() + DAYSECS],
        };
        $DB->set_field('user_enrolments', $field, $value, ['enrolid' => $enrolid, 'userid' => $userid]);
    }

    /** Проверяет отказ от голоса без выдачи защищённого ресурса. */
    private function assert_vote_denied(int $userid, int $meetingid, int $proposalid): void {
        $result = $this->command($userid, 'accept_time', compact('meetingid', 'proposalid'));
        self::assertSame('access_denied', $result['outcome']);
        self::assertNull($result['meetingid'] ?? null);
        self::assertNull($result['state'] ?? null);
    }

    /** Применяет изменение Moodle, которое исключает выбранную группу. */
    private function limit_group(int $groupid, string $condition): void {
        global $DB;

        $this->setAdminUser();
        switch ($condition) {
            case 'module no groups':
                self::assertTrue(formatactions::cm($this->courseid)->set_groupmode($this->cmid, NOGROUPS));
                return;
            case 'forced no groups':
                $DB->update_record('course', ['id' => $this->courseid, 'groupmode' => NOGROUPS, 'groupmodeforce' => 1]);
                break;
            case 'excluded by grouping':
                $grouping = $this->getDataGenerator()->create_grouping(['courseid' => $this->courseid]);
                $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $this->cmid]);
                break;
            case 'participation disabled':
                $group = groups_get_group($groupid);
                $group->participation = 0;
                groups_update_group($group);
                break;
        }
        rebuild_course_cache($this->courseid, true);
    }

    /** Проверяет разные учебные ключи блока и speaking и возвращает право на путь к speaking. */
    private function assert_variant_goal(int $userid, array $nodes, int $groupid, int $assignmentid): bool {
        $this->setUser($userid);
        $block = access::goal($this->courseid, $this->cmid, $nodes['block'], $groupid, $userid);
        $speech = access::goal($this->courseid, $this->cmid, $nodes['left-speech'], $groupid, $userid);
        self::assertNotNull($block);
        self::assertNotNull($speech);
        self::assertSame($nodes['block'], $block['nodeid']);
        self::assertSame($nodes['block'], $speech['targetnodeid']);
        self::assertSame($nodes['left-speech'], $speech['nodeid']);
        self::assertSame($assignmentid, $speech['assignmentid']);
        $scope = speaking_access::resolve($speech['cm'], $speech['nodeid'], $userid, $assignmentid, null);
        self::assertSame('assignment', $scope['readtier']);
        self::assertTrue($scope['canwrite']);
        $chaturl = speaking_access::meeting_chat_url($speech['cm'], $speech['nodeid'], $userid, $assignmentid);
        self::assertNotNull($chaturl);
        self::assertSame(speaking_access::chat_url($scope)->out(false), $chaturl->out(false));
        $haspath = snapshot::can_access_speaking($speech['cm'], $speech['publication'], $userid, $speech['nodeid'], $assignmentid);
        self::assertSame($haspath, $scope['cansubmit']);
        return $haspath;
    }

    /** Присоединяет ещё одну цель к существующему интервалу через обычную команду. */
    private function attach_lesson(int $actor, array $meeting, int $cmid, int $nodeid, int $assignmentid): void {
        $attached = $this->command($actor, 'attach', compact('cmid', 'nodeid', 'assignmentid') + [
            'meetingid' => $meeting['meetingid'], 'proposalid' => $meeting['proposalid'],
        ]);
        self::assertSame('applied', $attached['outcome']);
    }

    /** Проверяет точный список прямых адресов к учебным элементам. */
    private function assert_allowed_lesson_links(int $meetingid, int $userid, int $goals, array $expectedcmids): void {
        $this->setUser($userid);
        $admitted = access::meeting($this->meeting_state($meetingid), $userid);
        self::assertNotNull($admitted);
        self::assertTrue($admitted['canmutate']);
        self::assertCount($goals, $admitted['goals']);
        $lessons = links::lessons($admitted['goals']);
        self::assertEqualsCanonicalizing($expectedcmids, array_keys($lessons));
        foreach ($lessons as $cmid => $lesson) {
            self::assertSame($cmid, $lesson['cmid']);
            self::assertSame(
                (new \moodle_url('/mod/smoothlingua/view.php', ['id' => $cmid]))->out(false),
                $lesson['url']->out(false),
            );
        }
    }

    /** Возвращает объективные факты происхождения учебной цели. */
    private function source_facts(int $nodeid, int $groupid, int $old): array {
        $facts = assignment_context::meeting_facts($this->courseid, $this->cmid, $nodeid, $groupid, $old);
        self::assertNotNull($facts);
        self::assertSame($nodeid, $facts['targetnodeid']);
        self::assertSame($groupid, $facts['groupid']);
        return $facts;
    }

    /** Сравнивает выдачу с первичной отметкой назначения. */
    private function assignment_timestamp(int $assignmentid, string $field): int {
        global $DB;
        $timestamp = (int) $DB->get_field('smoothlingua_grpassign', $field, ['id' => $assignmentid], MUST_EXIST);
        self::assertGreaterThan(0, $timestamp);
        return $timestamp;
    }

    /** Меняет участника через Moodle Groups API до запуска отложенной сверки. */
    private function replace_member(int $groupid, int $former, int $replacement): void {
        $this->setUser($this->teacherid);
        self::assertTrue(groups_remove_member($groupid, $former));
        self::assertTrue(groups_add_member($groupid, $replacement));
    }
}
