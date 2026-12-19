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

use core_courseformat\formatactions;
use mod_smoothlingua\local\preference\profile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use xmldb_index;
use xmldb_table;

require_once(__DIR__ . '/domain_fixture.php');

/**
 * Проверяет команды встречи с реальными связями, транзакциями и календарём Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(command_service::class)]
#[CoversClass(reader::class)]
final class command_service_test extends \advanced_testcase {
    use domain_fixture;

    /** Редактирование интервала и профиля сохраняет независимые данные и историю встречи. */
    public function test_edited_interval_is_saved_independently_of_changing_profiles(): void {
        global $DB;

        [$nodeid, , $assignmentid, [$author, $peer]] = $this->joint_goal();
        $this->setUser($author);
        profile::set_meeting($author, 0, 80);
        self::assertFalse($DB->record_exists('smoothlingua_meet', ['courseid' => $this->courseid]));
        $create = $this->create_command($nodeid, $assignmentid);
        $create['interval']['durationmins'] = 35;
        profile::set_meeting($author, 960, 20);
        $versions = $this->versions($this->applied($author, $create));
        self::assertSame(['startminute' => 960, 'durationmins' => 20], profile::get_meeting($author));

        $this->setUser($peer);
        profile::set_meeting($peer, 121, 87);
        $this->applied($peer, $this->command('accept_time', $versions));
        $state = $this->state($versions);
        self::assertSame('confirmed', $state['time_state']);
        self::assertSame($this->start, (int) $state['proposal']['timestart']);
        self::assertSame(35, (int) $state['proposal']['durationmins']);

        $scope = ['meetingid' => $versions['meetingid']];
        $mappings = $DB->get_records('smoothlingua_meetcal', $scope, 'id');
        self::assertCount(2, $mappings);
        $eventids = array_column($mappings, 'eventid');
        $events = $DB->get_records_list('event', 'id', $eventids, 'id', 'id, timestart, timeduration');
        self::assertCount(2, $events);
        foreach ($events as $event) {
            self::assertSame($this->start, (int) $event->timestart);
            self::assertSame(35 * MINSECS, (int) $event->timeduration);
        }
        $notices = $DB->get_records('smoothlingua_meetnotice', ['proposalid' => $versions['proposalid']], 'id');
        self::assertNotEmpty($notices);

        profile::set_meeting($peer, 760, 95);
        self::assertSame($state['proposal'], $this->state($versions)['proposal']);
        self::assertEquals($mappings, $DB->get_records('smoothlingua_meetcal', $scope, 'id'));
        self::assertEquals($events, $DB->get_records_list('event', 'id', $eventids, 'id', 'id, timestart, timeduration'));
        self::assertEquals($notices, $DB->get_records('smoothlingua_meetnotice', ['proposalid' => $versions['proposalid']], 'id'));

        $newstart = $this->start + HOURSECS;
        $replacement = $this->applied($peer, $this->command(
            'reschedule',
            $versions + ['interval' => ['durationmins' => 55] + $this->local_interval($newstart)],
        ));
        $history = reader::history($versions['meetingid'], $replacement['proposalid'], 0, 10)['proposals'];
        self::assertSame([$versions['proposalid'], $replacement['proposalid']], array_map('intval', array_column($history, 'id')));
        self::assertSame([$this->start, $newstart], array_map('intval', array_column($history, 'timestart')));
        self::assertSame([35, 55], array_map('intval', array_column($history, 'durationmins')));
        self::assertSame(['startminute' => 760, 'durationmins' => 95], profile::get_meeting($peer));
    }

    /** Смена эффективного пояса после открытия требует исправления и сохраняет профиль. */
    public function test_timezone_change_rejects_stale_interval_before_retry(): void {
        global $DB;

        [$nodeid, , $assignmentid, [$author]] = $this->joint_goal();
        $this->setUser($author);
        profile::set_meeting($author, 150, 63);
        $create = $this->create_command($nodeid, $assignmentid);
        $current = $create['interval'];
        set_config('forcetimezone', 'Europe/Berlin');
        $zone = \core_date::get_user_timezone_object();
        $time = (new \DateTimeImmutable('@' . $this->start))->setTimezone($zone);
        $create['interval'] = [
            'year' => $time->format('Y'), 'month' => $time->format('n'), 'day' => $time->format('j'),
            'hour' => $time->format('G'), 'minute' => $time->format('i'),
            'timezoneid' => $zone->getName(), 'offsetseconds' => (string) $time->getOffset(),
        ] + $current;

        set_config('forcetimezone', 'UTC');
        $invalid = $this->execute($author, $create);
        self::assertSame('invalid_fields', $invalid['outcome']);
        self::assertSame(['timezoneid' => 'timezone_changed'], $invalid['errors']);
        self::assertFalse($DB->record_exists('smoothlingua_meetop', ['operationkey' => $create['operationkey']]));
        self::assertFalse($DB->record_exists('smoothlingua_meet', ['courseid' => $this->courseid]));

        $create['interval'] = $current;
        $versions = $this->versions($this->applied($author, $create));
        self::assertSame($this->start, (int) $this->state($versions)['proposal']['timestart']);
        self::assertSame(['startminute' => 150, 'durationmins' => 63], profile::get_meeting($author));
    }

    /** Формы одной версии принимают разные голоса и подтверждают интервал ровно один раз. */
    public function test_independent_votes_for_one_version_confirm_only_once(): void {
        global $DB;

        [$nodeid, , $assignmentid, [$author, $second, $third]] = $this->joint_goal(3);
        $created = $this->applied($author, $this->create_command($nodeid, $assignmentid));
        $versions = $this->versions($created);
        $proposalid = $versions['proposalid'];
        $authorvote = $this->clock->time();
        self::assertSame([$author => $authorvote, $second => null, $third => null], $this->time_votes($proposalid));

        $firstform = $this->command('accept_time', $versions);
        $secondform = $this->command('accept_time', $versions);
        $this->clock->bump(1);
        $this->applied($second, $firstform);
        self::assertSame('awaiting_confirmation', $this->state($versions)['time_state']);
        self::assertSame([], $DB->get_records('smoothlingua_meetcal', ['meetingid' => $versions['meetingid']]));

        $this->clock->bump(1);
        $this->applied($third, $secondform);
        $expected = [$author => $authorvote, $second => $authorvote + 1, $third => $authorvote + 2];
        self::assertSame($expected, $this->time_votes($proposalid));
        self::assertSame('confirmed', $this->state($versions)['time_state']);
        self::assertSame($authorvote + 2, (int) $this->state($versions)['proposal']['timeconfirmed']);
        self::assertSame(3, $DB->count_records('smoothlingua_meetcal', ['meetingid' => $versions['meetingid']]));
        self::assertSame(3, $DB->count_records('smoothlingua_meetnotice', ['proposalid' => $proposalid, 'kind' => 'confirmed']));

        $this->clock->bump(1);
        $retry = $this->execute($third, $secondform);
        self::assertSame('applied', $retry['outcome']);
        self::assertTrue($retry['replayed']);
        $equivalent = $this->execute($third, $this->command('accept_time', $versions));
        self::assertContains($equivalent['outcome'], ['existing', 'applied']);
        self::assertSame($expected, $this->time_votes($proposalid));
        self::assertSame(3, $DB->count_records('smoothlingua_meetnotice', ['proposalid' => $proposalid, 'kind' => 'confirmed']));
    }

    /** Встречное предложение оставляет поданные ответы и закрывает запрос отмены прежнего интервала. */
    public function test_counterproposal_replaces_open_time_and_cancellation(): void {
        [$nodeid, , $assignmentid, [$author, $peer]] = $this->joint_goal();
        $versions = $this->versions($this->applied($author, $this->create_command($nodeid, $assignmentid)));
        $request = $this->applied($peer, $this->command('request_cancellation', $versions));
        $cancelid = $request['cancelid'];
        $oldvotes = $this->time_votes($versions['proposalid']);
        $cancellationvotes = $this->cancellation_votes($cancelid);
        $repeat = $this->execute($author, $this->command('request_cancellation', $versions));
        self::assertSame($cancelid, $repeat['cancelid']);
        self::assertSame($cancellationvotes, $this->cancellation_votes($cancelid));

        $this->clock->bump(1);
        $replacement = $this->applied($author, $this->command(
            'counterpropose',
            $versions + ['interval' => $this->local_interval($this->start + HOURSECS)],
        ));
        $this->assert_replacement($versions, $replacement, $cancelid, 'counterproposed');
        self::assertSame($oldvotes, $this->time_votes($versions['proposalid']));
        self::assertSame($cancellationvotes, $this->cancellation_votes($cancelid));
        self::assertSame([$author => $this->clock->time(), $peer => null], $this->time_votes($replacement['proposalid']));

        $stale = $this->execute($peer, $this->command('accept_time', $versions));
        self::assertSame('proposal_superseded', $stale['outcome']);
        self::assertSame($oldvotes, $this->time_votes($versions['proposalid']));
    }

    /** Интервал за пределом экспорта не занимает место встречи и не расходует ключ формы. */
    public function test_calendar_overflow_does_not_consume_operation_key(): void {
        global $DB;

        [$nodeid, , $assignmentid, [$author]] = $this->joint_goal();
        $create = $this->create_command($nodeid, $assignmentid);
        $invalid = $create;
        $invalid['interval'] = $this->local_interval(gmmktime(23, 58, 0, 12, 31, 9999));
        $result = $this->execute($author, $invalid);
        self::assertSame('invalid_fields', $result['outcome']);
        self::assertSame(['durationmins' => 'calendar_limit'], $result['errors']);
        self::assertFalse($DB->record_exists('smoothlingua_meet', ['courseid' => $this->courseid]));
        self::assertFalse($DB->record_exists('smoothlingua_meetop', ['operationkey' => $create['operationkey']]));
        $this->applied($author, $create);
    }

    /** Квитанция переживает смену версии, достижение срока и смену пояса при сохранённом доступе. */
    public function test_replay_precedes_fresh_version_deadline_and_timezone_validation(): void {
        global $DB;

        [$nodeid, , $assignmentid, [$author, $peer]] = $this->joint_goal();
        $create = $this->create_command($nodeid, $assignmentid);
        $initial = $this->versions($this->applied($author, $create));
        $newstart = $this->start + HOURSECS;
        $fields = $initial + ['interval' => $this->local_interval($newstart)];
        $replacement = $this->versions($this->applied($author, $this->command('counterpropose', $fields)));
        $this->applied($peer, $this->command('accept_time', $replacement));

        $this->clock->set_to($newstart);
        set_config('forcetimezone', 'Pacific/Auckland');
        $replayed = $this->execute($author, $create);
        self::assertSame('applied', $replayed['outcome']);
        self::assertTrue($replayed['replayed']);
        self::assertSame($initial, $this->versions($replayed));
        self::assertTrue($this->state($replacement)['historical']);

        $changed = $create;
        $changed['interval']['durationmins'] += 1;
        $collision = $this->execute($author, $changed);
        self::assertSame('operation_key_conflict', $collision['outcome']);
        self::assertNull($collision['meetingid'] ?? null);
        self::assertSame(1, $DB->count_records('smoothlingua_meetop', ['operationkey' => $create['operationkey']]));
        $staletemplate = $this->create_command($nodeid, $assignmentid, $newstart + HOURSECS);
        self::assertSame('invalid_fields', $this->execute($author, $staletemplate)['outcome']);

        $this->setAdminUser();
        set_coursemodule_visible($this->cmid, 0);
        $denied = $this->execute($author, $create);
        self::assertSame('access_denied', $denied['outcome']);
        self::assertNull($denied['meetingid'] ?? null);
        self::assertFalse($denied['replayed']);
    }

    /** Истечение незавершённого времени видно до сверки, а открытая отмена остаётся применимой. */
    public function test_effective_expiry_keeps_reservation_until_unanimous_cancellation(): void {
        global $DB;

        [$nodeid, $groupid, $assignmentid, [$author, $peer]] = $this->joint_goal();
        $versions = $this->versions($this->applied($author, $this->create_command($nodeid, $assignmentid)));
        $request = $this->applied($author, $this->command('request_cancellation', $versions));
        $this->clock->set_to($this->start);
        $state = $this->state($versions);
        self::assertSame('proposal_expired', $state['time_state']);
        self::assertTrue($state['cancellation_pending']);
        self::assertSame($this->start, (int) $state['proposal']['timeclosed']);
        self::assertSame('open', $DB->get_field('smoothlingua_meetproposal', 'status', ['id' => $versions['proposalid']]));
        self::assertSame($versions['meetingid'], $this->reservation($nodeid, $groupid));

        $vote = $this->execute($peer, $this->command('accept_time', $versions));
        self::assertSame('proposal_expired', $vote['outcome']);
        $cancel = $this->command('accept_cancellation', $versions + ['cancelid' => $request['cancelid']]);
        $this->applied($peer, $cancel);
        self::assertSame('cancelled', $this->state($versions)['time_state']);
        self::assertTrue($this->state($versions)['historical']);
        self::assertSame('expired', $this->state($versions)['proposalstatus']);
        self::assertSame($this->start, (int) $this->state($versions)['proposal']['timeclosed']);
        self::assertNull($this->reservation($nodeid, $groupid));
        $replayed = $this->execute($peer, $cancel);
        self::assertTrue($replayed['replayed']);
        self::assertSame($request['cancelid'], $replayed['cancelid']);
    }

    /** Истёкшее время можно предложить заново в той же встрече. */
    public function test_reproposal_preserves_the_original_expiry(): void {
        global $DB;

        [$nodeid, $groupid, $assignmentid, [$author, $peer]] = $this->joint_goal();
        $original = $this->versions($this->applied($author, $this->create_command($nodeid, $assignmentid)));
        $this->clock->set_to($this->start + 10);
        $command = $this->command('counterpropose', $original + ['interval' => $this->local_interval($this->start + HOURSECS)]);
        $new = $this->versions($this->applied($peer, $command));
        self::assertNotSame($original['proposalid'], $new['proposalid']);
        self::assertSame($original['meetingid'], $new['meetingid']);
        self::assertSame('reconfirming', $this->state($new)['time_state']);
        self::assertSame('reproposed', $this->state($new)['proposal']['reason']);
        self::assertSame($new['meetingid'], $this->reservation($nodeid, $groupid));
        self::assertSame([$author => null, $peer => $this->clock->time()], $this->time_votes($new['proposalid']));
        $old = $DB->get_record('smoothlingua_meetproposal', ['id' => $original['proposalid']], '*', MUST_EXIST);
        self::assertSame('expired', $old->status);
        self::assertSame($this->start, (int) $old->timeclosed);
    }

    /** Наступившее подтверждённое время освобождает место и закрывает незавершённую отмену. */
    public function test_start_of_confirmed_interval_releases_slot_without_cron(): void {
        global $DB;

        [$nodeid, $groupid, $assignmentid, [$author, $peer]] = $this->joint_goal();
        $versions = $this->versions($this->applied($author, $this->create_command($nodeid, $assignmentid)));
        $request = $this->applied($author, $this->command('request_cancellation', $versions));
        $this->applied($peer, $this->command('accept_time', $versions));
        self::assertTrue($this->state($versions)['cancellation_pending']);

        $this->clock->set_to($this->start);
        self::assertTrue($this->state($versions)['historical']);
        self::assertFalse($this->state($versions)['cancellation_pending']);
        self::assertNull($this->reservation($nodeid, $groupid));

        $subsequent = $this->applied($author, $this->create_command($nodeid, $assignmentid, $this->start + HOURSECS));
        self::assertNotSame($versions['meetingid'], $subsequent['meetingid']);
        self::assertSame($subsequent['meetingid'], $this->reservation($nodeid, $groupid));
        $old = $DB->get_record('smoothlingua_meetproposal', ['id' => $versions['proposalid']], '*', MUST_EXIST);
        self::assertSame('confirmed', $old->status);
        self::assertSame($this->start, (int) $old->timeclosed);
        $cancellation = $DB->get_record('smoothlingua_meetcancel', ['id' => $request['cancelid']], '*', MUST_EXIST);
        self::assertSame('expired', $cancellation->status);
        self::assertSame($this->start, (int) $cancellation->timeclosed);
    }

    /** Конкурирующие формы присоединения видят одного владельца учебного места. */
    public function test_attachment_keeps_unique_reservation_and_existing_time(): void {
        global $DB;

        $this->create_assignment_activity();
        $nodes = $this->publish_assignment_revision([
            ['first', 'task', null, true], ['second', 'task', null, true], ['shared', 'task', null, true],
        ]);
        [$author, $peer] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$author, $peer]);
        $first = $this->save_joint_goal($nodes['first'], $groupid);
        $second = $this->save_joint_goal($nodes['second'], $groupid);
        $shared = $this->save_joint_goal($nodes['shared'], $groupid);
        $winner = $this->versions($this->applied($author, $this->create_command($nodes['first'], $first)));
        $other = $this->versions($this->applied($author, $this->create_command($nodes['second'], $second)));
        $this->applied($peer, $this->command('accept_time', $winner));
        $cancel = $this->applied($peer, $this->command('request_cancellation', $winner));
        $votes = $this->time_votes($winner['proposalid']);

        $goal = ['cmid' => $this->cmid, 'nodeid' => $nodes['shared'], 'assignmentid' => $shared];
        $winningform = $this->command('attach', $winner + $goal);
        $losingform = $this->command('attach', $other + $goal);
        $attached = $this->applied($author, $winningform);
        $conflict = $this->execute($peer, $losingform);
        self::assertSame('goal_conflict', $conflict['outcome']);
        self::assertSame($winner['meetingid'], $conflict['conflictmeetingid']);
        $again = $this->execute($peer, $this->command('attach', $winner + $goal));
        self::assertSame('existing', $again['outcome']);
        self::assertSame($attached['goalid'], $again['goalid']);

        self::assertSame($winner['meetingid'], $this->reservation($nodes['shared'], $groupid));
        self::assertSame(1, $DB->count_records('smoothlingua_meetopen', ['goalid' => $attached['goalid']]));
        self::assertSame($winner['proposalid'], $this->state($winner)['proposalid']);
        self::assertSame($cancel['cancelid'], $this->state($winner)['cancelid']);
        self::assertSame($votes, $this->time_votes($winner['proposalid']));
    }

    /** @return array<string,array{string}> Обе допустимые очередности конкурирующих форм. */
    public static function race_orders(): array {
        return [
            'перенос фиксируется первым' => ['reschedule'],
            'отмена фиксируется первой' => ['accept_cancellation'],
        ];
    }

    /** Первое фиксируемое изменение лишает второго запроса ожидаемой действующей версии. */
    #[DataProvider('race_orders')]
    public function test_reschedule_and_final_cancel_have_one_winner(string $winner): void {
        global $DB;

        [$nodeid, $groupid, $assignmentid, [$author, $peer]] = $this->joint_goal();
        $versions = $this->versions($this->applied($author, $this->create_command($nodeid, $assignmentid)));
        $this->applied($peer, $this->command('accept_time', $versions));
        $request = $this->applied($author, $this->command('request_cancellation', $versions));
        $cancelid = $request['cancelid'];
        $forms = [
            'reschedule' => $this->command(
                'reschedule',
                $versions + ['interval' => $this->local_interval($this->start + HOURSECS)],
            ),
            'accept_cancellation' => $this->command('accept_cancellation', $versions + ['cancelid' => $cancelid]),
        ];
        $loser = $winner === 'reschedule' ? 'accept_cancellation' : 'reschedule';
        $result = $this->applied($peer, $forms[$winner]);
        $blocked = $this->execute($peer, $forms[$loser]);
        self::assertContains($blocked['outcome'], ['proposal_superseded', 'cancellation_closed', 'state_conflict']);
        self::assertFalse($DB->record_exists('smoothlingua_meetop', ['operationkey' => $forms[$loser]['operationkey']]));
        self::assertSame(0, $DB->count_records('smoothlingua_meetcal', ['meetingid' => $versions['meetingid']]));

        if ($winner === 'reschedule') {
            $this->assert_replacement($versions, $result, $cancelid, 'rescheduled');
            self::assertSame($versions['meetingid'], $this->reservation($nodeid, $groupid));
            self::assertNull($this->cancellation_votes($cancelid)[$peer]);
        } else {
            self::assertSame('cancelled', $this->state($versions)['time_state']);
            self::assertSame('cancelled', $this->state($versions)['proposalstatus']);
            self::assertSame(1, $DB->count_records('smoothlingua_meetproposal', ['meetingid' => $versions['meetingid']]));
            self::assertNotNull($this->cancellation_votes($cancelid)[$peer]);
            self::assertNull($this->reservation($nodeid, $groupid));
        }
    }

    /** Ошибка второй связи календаря откатывает первую связь, события, голос и квитанцию. */
    public function test_calendar_mapping_write_failure_rolls_back_and_allows_same_key_retry(): void {
        global $DB;

        [$nodeid, , $assignmentid, [$author, $peer]] = $this->joint_goal();
        $versions = $this->versions($this->applied($author, $this->create_command($nodeid, $assignmentid)));
        $vote = $this->command('accept_time', $versions);
        $table = new xmldb_table('smoothlingua_meetcal');
        $singlemapping = new xmldb_index('qafaultproposal', XMLDB_INDEX_UNIQUE, ['proposalid']);
        $manager = $DB->get_manager();
        $manager->add_index($table, $singlemapping);
        try {
            $failed = $this->execute($peer, $vote);
        } finally {
            $manager->drop_index($table, $singlemapping);
        }

        self::assertSame('technical_failure', $failed['outcome']);
        self::assertNull($this->time_votes($versions['proposalid'])[$peer]);
        self::assertSame('awaiting_confirmation', $this->state($versions)['time_state']);
        self::assertFalse($DB->record_exists('smoothlingua_meetcal', ['meetingid' => $versions['meetingid']]));
        self::assertFalse($DB->record_exists('event', ['component' => 'mod_smoothlingua', 'eventtype' => 'user']));
        self::assertFalse($DB->record_exists('smoothlingua_meetop', ['operationkey' => $vote['operationkey']]));
        self::assertFalse($DB->record_exists(
            'smoothlingua_meetnotice',
            ['proposalid' => $versions['proposalid'], 'kind' => 'confirmed'],
        ));

        $this->applied($peer, $vote);
        self::assertSame('confirmed', $this->state($versions)['time_state']);
        self::assertSame(2, $DB->count_records('smoothlingua_meetcal', ['meetingid' => $versions['meetingid']]));
        self::assertSame(2, $DB->count_records('event', ['component' => 'mod_smoothlingua', 'eventtype' => 'user']));
    }

    /** Обычный режим Moodle NOGROUPS исключает ранее подтверждённое совместное назначение. */
    public function test_effective_no_groups_blocks_create_before_assignment_reconciliation(): void {
        global $DB;

        [$nodeid, , $assignmentid, [$author]] = $this->joint_goal();
        $this->setAdminUser();
        formatactions::cm($this->courseid)->set_groupmode($this->cmid, NOGROUPS);
        $command = $this->create_command($nodeid, $assignmentid);
        $rejected = $this->execute($author, $command);

        self::assertContains($rejected['outcome'], ['assignment_missing', 'access_denied']);
        self::assertNull($rejected['meetingid'] ?? null);
        self::assertFalse($DB->record_exists('smoothlingua_meetopen', ['courseid' => $this->courseid]));
        self::assertFalse($DB->record_exists('smoothlingua_meetop', ['operationkey' => $command['operationkey']]));
    }

    /** Проверяет ссылку на предыдущую версию, состояние и итог её запроса отмены. */
    private function assert_replacement(array $old, array $replacement, int $cancelid, string $reason): void {
        global $DB;

        self::assertNotSame($old['proposalid'], $replacement['proposalid']);
        $state = $this->state($old);
        self::assertSame($replacement['proposalid'], $state['proposalid']);
        self::assertSame('reconfirming', $state['time_state']);
        self::assertSame($reason, $state['proposal']['reason']);
        self::assertSame($old['proposalid'], (int) $state['proposal']['replacesid']);
        self::assertFalse($state['cancellation_pending']);
        self::assertSame('superseded', $DB->get_field('smoothlingua_meetproposal', 'status', ['id' => $old['proposalid']]));
        self::assertSame('superseded', $DB->get_field('smoothlingua_meetcancel', 'status', ['id' => $cancelid]));
    }

    /** Читает актуальное состояние на той же секунде, что и проверенные действия. */
    private function state(array $ids): array {
        $state = reader::state($ids['meetingid'], $this->clock->time());
        self::assertNotNull($state);
        return $state;
    }

    /** Возвращает фактическое место открытой цели до выполнения фоновой задачи. */
    private function reservation(int $nodeid, int $groupid): ?int {
        return reader::open_target($this->courseid, $this->cmid, $nodeid, $groupid, $this->clock->time());
    }
}
