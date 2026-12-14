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

namespace mod_smoothlingua\local\meeting;

use core\clock;
use core\di;
use core_date as date;
use DateTimeImmutable;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\content\identity;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Готовит реальные назначения, ответы и личные события для проверок жизненного цикла.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait lifecycle_fixture {
    use assignment_fixture;

    /** @var string Компонент календаря и Privacy API. */
    private const string COMPONENT = 'mod_smoothlingua';

    /** @return array{members:list<int>,groupid:int,nodeid:int,assignmentid:int} Зарегистрированный состав и цель. */
    private function prepare_meeting_assignment(): array {
        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speaking', 'task', null, true]])['speaking'];
        $members = $this->assignment_users(2);
        $groupid = $this->assignment_group($members);
        $assignmentid = $this->save_meeting_assignment($nodeid, $groupid);
        return compact('members', 'groupid', 'nodeid', 'assignmentid');
    }

    /**
     * Подтверждает пару через API настроек назначения.
     *
     * @param int $nodeid Постоянная цель.
     * @param int $groupid Группа Moodle.
     * @param bool $swaproles Менять роли после прохода.
     * @return int Точная версия назначения.
     */
    private function save_meeting_assignment(int $nodeid, int $groupid, bool $swaproles = false): int {
        $this->setUser($this->teacherid);
        $saved = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$groupid], $swaproles));
        self::assertSame('saved', $saved['status'], json_encode($saved, JSON_THROW_ON_ERROR));
        self::assertNotEmpty($saved['bindings'][0]['assignmentid']);
        return (int) $saved['bindings'][0]['assignmentid'];
    }

    /** Создаёт второй штатный CM того же курса и назначение той же группы. */
    private function add_meeting_lesson(int $groupid, int $section): int {
        global $DB;

        $this->setAdminUser();
        $sourceid = "Lesson-{$this->courseid}-section-$section";
        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $this->courseid, 'lessonid' => $this->lessonid, 'name' => "Lesson $section",
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $this->cmid = (int) add_course_module((object) [
            'course' => $this->courseid, 'instance' => $instanceid,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
            'visible' => 1, 'groupmode' => VISIBLEGROUPS,
        ]);
        course_add_cm_to_section($this->courseid, $this->cmid, $section);
        $nodeid = $this->publish_assignment_revision([['speaking', 'task', null, true]])['speaking'];
        return $this->save_meeting_assignment($nodeid, $groupid);
    }

    /**
     * Создаёт встречу через предметную команду и получает согласие второго участника.
     *
     * @param array{members:list<int>,groupid:int,nodeid:int,assignmentid:int} $source Цель и назначение.
     * @return array{meetingid:int,proposalid:int,goalid:int,timestart:int,operationkey:string} Идентификаторы результата.
     */
    private function confirm_meeting(array $source): array {
        [$author, $peer] = $source['members'];
        $timestart = (intdiv(di::get(clock::class)->time(), 60) + 120) * 60;
        $timezone = date::get_user_timezone_object(\core_user::get_user($author, '*', MUST_EXIST));
        $local = (new DateTimeImmutable('@' . $timestart))->setTimezone($timezone);
        $interval = array_map('intval', array_combine(
            ['year', 'month', 'day', 'hour', 'minute'],
            explode('-', $local->format('Y-n-j-G-i')),
        ));
        $operationkey = bin2hex(random_bytes(16));
        $created = $this->meeting_command($author, 'create', [
            'cmid' => $this->cmid, 'nodeid' => $source['nodeid'], 'assignmentid' => $source['assignmentid'],
            'interval' => $interval + [
                'durationmins' => 45, 'timezoneid' => $timezone->getName(), 'offsetseconds' => $local->getOffset(),
            ],
            'operationkey' => $operationkey,
        ]);
        $meetingid = (int) $created['meetingid'];
        $proposalid = (int) $created['proposalid'];
        $goalid = (int) $created['goalid'];
        $this->meeting_command($peer, 'accept_time', compact('meetingid', 'proposalid'));
        return compact('meetingid', 'proposalid', 'goalid', 'timestart', 'operationkey');
    }

    /**
     * Применяет подтверждённую команду от имени реального зачисленного пользователя.
     *
     * @param int $userid Учащийся.
     * @param string $action Команда встречи.
     * @param array<string,mixed> $fields Поля команды в её области.
     * @return array<string,mixed> Результат предметного сервиса.
     */
    private function meeting_command(int $userid, string $action, array $fields): array {
        $this->setUser($userid);
        $result = command_service::execute($userid, $fields + [
            'action' => $action, 'courseid' => $this->courseid, 'operationkey' => bin2hex(random_bytes(16)),
        ]);
        self::assertSame('applied', $result['outcome'], json_encode($result['errors'] ?? [], JSON_THROW_ON_ERROR));
        return $result;
    }

    /** @return array<int,int> ID личных событий с ключами получателей. */
    private function meeting_events(int $meetingid): array {
        global $DB;

        $events = $DB->get_records('smoothlingua_meetcal', ['meetingid' => $meetingid], 'userid', 'userid,eventid');
        return array_map(static fn(\stdClass $row): int => (int) $row->eventid, $events);
    }

    /**
     * Сохраняет ключи всех строк до удаления встречи.
     *
     * @param int $meetingid ID встречи.
     * @return array<string,list<int>> Затронутые таблицы и ключи.
     */
    private function meeting_rows(int $meetingid): array {
        global $DB;

        $rows = ['smoothlingua_meet' => [$meetingid]];
        foreach (['meetgoal', 'meetproposal', 'meetcancel', 'meetcal', 'meetnotice', 'meetop'] as $suffix) {
            $table = "smoothlingua_$suffix";
            $rows[$table] = $DB->get_fieldset_select($table, 'id', 'meetingid = ?', [$meetingid]);
        }
        foreach ([
            'meetopen' => ['goalid', 'meetgoal'],
            'meetaccept' => ['proposalid', 'meetproposal'],
            'meetcaccept' => ['cancelid', 'meetcancel'],
        ] as $suffix => [$ownerfield, $owner]) {
            $table = "smoothlingua_$suffix";
            $owners = $rows["smoothlingua_$owner"];
            $rows[$table] = [];
            if ($owners !== []) {
                [$sql, $params] = $DB->get_in_or_equal($owners);
                $rows[$table] = $DB->get_fieldset_select($table, 'id', "$ownerfield $sql", $params);
            }
        }
        return $rows + ['event' => array_values($this->meeting_events($meetingid))];
    }

    /**
     * Проверяет фактическое удаление всех ранее существовавших строк, включая личный календарь.
     *
     * @param array<string,list<int>> $rows Снимок ключей до удаления.
     */
    private function assert_meeting_erased(array $rows): void {
        global $DB;

        foreach ($rows as $table => $ids) {
            if ($ids !== []) {
                self::assertSame([], $DB->get_records_list($table, 'id', $ids, '', 'id'), $table);
            }
        }
    }
}
