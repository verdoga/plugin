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

use frozen_clock;
use mod_smoothlingua\local\assignment\assignment_fixture;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Создаёт проверяемую встречу через штатные назначения и публичный вход команд.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait domain_fixture {
    use assignment_fixture;

    /** @var frozen_clock Управляемые серверные часы встреч. */
    private frozen_clock $clock;

    /** @var int Начало первого интервала в секундах UTC. */
    private int $start;

    /** Позволяет командам самостоятельно фиксировать и откатывать транзакции. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('forcetimezone', 'UTC');
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->clock = $this->mock_clock_with_frozen();
        $this->start = (intdiv($this->clock->time(), MINSECS) + 60) * MINSECS;
    }

    /** @return array{int,int,int,list<int>} Цель, состав, назначение и зачисленные участники. */
    private function joint_goal(int $membercount = 2, int $sparecount = 0): array {
        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $users = $this->assignment_users($membercount + $sparecount);
        $groupid = $this->assignment_group(array_slice($users, 0, $membercount));
        $assignmentid = $this->save_joint_goal($nodeid, $groupid, $membercount);
        return [$nodeid, $groupid, $assignmentid, $users];
    }

    /** Подтверждает действующий состав через API преподавателя. */
    private function save_joint_goal(int $nodeid, int $groupid, int $membercount = 2): int {
        $this->setUser($this->teacherid);
        $saved = $this->apply_assignment($this->assignment_command($nodeid, $membercount === 2 ? 'pair' : 'group', [$groupid]));
        self::assertSame('saved', $saved['status']);
        self::assertCount(1, $saved['bindings']);
        return (int) $saved['bindings'][0]['assignmentid'];
    }

    /** @return array<string,int|string> Компоненты формы для действующего пояса пользователя. */
    private function local_interval(int $start): array {
        return [
            'year' => (int) gmdate('Y', $start),
            'month' => (int) gmdate('n', $start),
            'day' => (int) gmdate('j', $start),
            'hour' => (int) gmdate('G', $start),
            'minute' => (int) gmdate('i', $start),
            'durationmins' => 45,
            'timezoneid' => 'UTC',
        ];
    }

    /** @return array<string,mixed> Команда с собственным ключом формы. */
    private function command(string $action, array $fields = []): array {
        return ['action' => $action, 'courseid' => $this->courseid, 'operationkey' => bin2hex(random_bytes(16))] + $fields;
    }

    /** @return array<string,mixed> Полная форма первого предложения. */
    private function create_command(int $nodeid, int $assignmentid, ?int $start = null): array {
        return $this->command('create', [
            'cmid' => $this->cmid,
            'nodeid' => $nodeid,
            'assignmentid' => $assignmentid,
            'interval' => $this->local_interval($start ?? $this->start),
        ]);
    }

    /** @return array{meetingid:int,proposalid:int} Версии, запомненные формой для существующей встречи. */
    private function versions(array $result): array {
        return ['meetingid' => $result['meetingid'], 'proposalid' => $result['proposalid']];
    }

    /** Выполняет команду для зачисленного пользователя и возвращает исход. */
    private function execute(int $userid, array $command): array {
        $this->setUser($userid);
        return command_service::execute($userid, $command);
    }

    /** Проверяет успешную фиксацию и возвращает точный результат команды. */
    private function applied(int $userid, array $command): array {
        $res = $this->execute($userid, $command);
        self::assertSame('applied', $res['outcome']);
        self::assertFalse($res['replayed']);
        return $res;
    }

    /** @return array<int,int|null> Снимок ответов времени с точностью до секунды. */
    private function time_votes(int $proposalid): array {
        return $this->votes('smoothlingua_meetaccept', ['proposalid' => $proposalid]);
    }

    /** @return array<int,int|null> Снимок ответов на запрос отмены. */
    private function cancellation_votes(int $cancelid): array {
        return $this->votes('smoothlingua_meetcaccept', ['cancelid' => $cancelid]);
    }

    /** @return array<int,int|null> Ответы в порядке устойчивых ID участников. */
    private function votes(string $table, array $scope): array {
        global $DB;

        $records = $DB->get_records($table, $scope, 'userid ASC', 'userid, timeaccepted');
        return array_map(static fn(\stdClass $record): ?int => $record->timeaccepted === null ? null :
            (int) $record->timeaccepted, $records);
    }
}
