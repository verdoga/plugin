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

use availability_profile\condition;
use core_availability\tree;
use core_calendar\local\event\container;
use core_external\external_api;
use core_calendar_external;
use core\exception\moodle_exception;
use DateTimeImmutable;
use DateTimeZone;
use Dom\HTMLDocument;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\content\identity;
use stdClass;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Готовит опубликованные уроки и проводит участников через команды и штатный календарь.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait calendar_fixture {
    use assignment_fixture;

    /** @var int Начало встречи в UTC, 15 января 2030 г., 11:20. */
    private const int START = 1894706400;

    /** @var int Длительность встречи в минутах. */
    private const int DURATION = 35;

    /** @var \frozen_clock Управляемое серверное время переходов. */
    private \frozen_clock $calendarclock;

    /** @var int Участник из Нью-Йорка. */
    private int $first;

    /** @var int Участник из Токио. */
    private int $second;

    /** @var int Учащийся курса вне состава. */
    private int $outsider;

    /** @var int Moodle-группа, используемая для всех целей. */
    private int $groupid;

    /** Создаёт курс, пару и зачисленного наблюдателя без общего задания. */
    protected function setUp(): void {
        global $CFG, $DB;

        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        require_once($CFG->dirroot . '/calendar/externallib.php');
        require_once($CFG->dirroot . '/mod/smoothlingua/lib.php');

        set_config('forcetimezone', '99');
        $this->setTimezone('UTC', 'UTC');
        $this->calendarclock = $this->mock_clock_with_frozen(self::START - 2 * DAYSECS);
        $this->create_assignment_activity();
        [$this->first, $this->second, $this->outsider] = $this->assignment_users(3);
        $DB->set_field('user', 'timezone', 'America/New_York', ['id' => $this->first]);
        $DB->set_field('user', 'timezone', 'Asia/Tokyo', ['id' => $this->second]);
        $this->groupid = $this->assignment_group([$this->first, $this->second]);
    }

    /**
     * Публикует указанные задания и подтверждает каждое назначение для группы.
     *
     * @param string ...$keys Исходные ID заданий.
     * @return list<array{cmid:int,nodeid:int,assignmentid:int}> Координаты для команд.
     */
    private function publish_calendar_goals(string ...$keys): array {
        $this->setUser($this->teacherid);
        $nodes = array_map(static fn(string $key): array => [$key, 'task', null, true], $keys);
        $goals = [];
        foreach ($this->publish_assignment_revision($nodes) as $nodeid) {
            $result = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$this->groupid]));
            self::assertSame('saved', $result['status']);
            self::assertCount(1, $result['bindings']);
            $goals[] = [
                'cmid' => $this->cmid,
                'nodeid' => $nodeid,
                'assignmentid' => (int) $result['bindings'][0]['assignmentid'],
            ];
        }
        return $goals;
    }

    /** Размещает второй урок в другом разделе текущего курса. */
    private function add_calendar_lesson(string $title): void {
        global $DB;

        $this->setUser($this->teacherid);
        $sourceid = 'Calendar-second-lesson';
        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $this->courseid, 'lessonid' => $this->lessonid, 'name' => $title,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $this->cmid = (int) add_course_module((object) [
            'course' => $this->courseid, 'instance' => $instanceid,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
            'visible' => 1, 'groupmode' => VISIBLEGROUPS,
        ]);
        course_add_cm_to_section($this->courseid, $this->cmid, 1);
    }

    /** Возвращает локальные поля формы первого участника для заданной секунды UTC. */
    private function local_interval(int $start = self::START): array {
        $local = (new DateTimeImmutable('@' . $start))->setTimezone(new DateTimeZone('America/New_York'));
        return [
            'year' => (int) $local->format('Y'), 'month' => (int) $local->format('n'), 'day' => (int) $local->format('j'),
            'hour' => (int) $local->format('G'), 'minute' => (int) $local->format('i'), 'durationmins' => self::DURATION,
        ];
    }

    /** Выполняет изменение под Moodle-сеансом действующего участника. */
    private function apply_calendar_command(int $userid, string $action, array $payload, ?string $operationkey = null): array {
        $this->setUser($userid);
        $result = command_service::execute($userid, $payload + [
            'action' => $action,
            'courseid' => $this->courseid,
            'operationkey' => $operationkey ?? bin2hex(random_bytes(16)),
        ]);
        self::assertSame('applied', $result['outcome'], var_export($result['errors'] ?? [], true));
        return $result;
    }

    /**
     * Предлагает время с согласием первого участника.
     *
     * @param array{cmid:int,nodeid:int,assignmentid:int} $goal Учебное задание.
     * @return array{meetingid:int,proposalid:int} Встреча и точная версия предложения.
     */
    private function propose_calendar_meeting(array $goal): array {
        $result = $this->apply_calendar_command($this->first, 'create', $goal + ['interval' => $this->local_interval()]);
        return ['meetingid' => (int) $result['meetingid'], 'proposalid' => (int) $result['proposalid']];
    }

    /**
     * Проводит первую встречу до последнего согласия.
     *
     * @return array{meetingid:int,proposalid:int} Встреча и подтверждённое предложение.
     */
    private function confirm_calendar_meeting(): array {
        [$goal] = $this->publish_calendar_goals('first');
        $meeting = $this->propose_calendar_meeting($goal);
        $this->apply_calendar_command($this->second, 'accept_time', $meeting);
        return $meeting;
    }

    /**
     * Возвращает отдельно проверяемую связь проекции и строки календаря.
     *
     * @return array<int,stdClass> Связи с ключом по Moodle-пользователю.
     */
    private function calendar_mappings(int $meetingid): array {
        global $DB;

        return $DB->get_records('smoothlingua_meetcal', ['meetingid' => $meetingid], 'userid', 'userid, id, proposalid, eventid');
    }

    /**
     * Читает личные события за окно встречи через штатную выборку месяца и экспорта.
     *
     * @return list<int> ID событий штатного календаря.
     */
    private function visible_calendar_ids(int $userid): array {
        $this->setUser($userid);
        $events = calendar_get_legacy_events(self::START - MINSECS, self::START + HOURSECS, $userid, false, false);
        return array_map('intval', array_keys($events));
    }

    /** Возвращает объект диалога календаря из штатного метода by-ID. */
    private function calendar_details(int $userid, int $eventid): array {
        $this->setUser($userid);
        container::set_requesting_user($userid);
        return external_api::clean_returnvalue(
            core_calendar_external::get_calendar_event_by_id_returns(),
            core_calendar_external::get_calendar_event_by_id($eventid),
        )['event'];
    }

    /** Проверяет отказ штатного диалога без зависимости от языка сообщения. */
    private function assert_calendar_details_denied(int $userid, int $eventid): void {
        try {
            $this->calendar_details($userid, $eventid);
        } catch (moodle_exception $exception) {
            self::assertContains($exception->errorcode, ['nopermissions', 'nopermissiontoviewcalendar']);
            return;
        }
        self::fail('Штатный календарь выдал недоступное событие.');
    }

    /**
     * Извлекает адреса и видимый текст из HTML календаря, сохраняя повторяющиеся ссылки.
     *
     * @return list<array{href:string,label:string}> Штатные ссылки в порядке документа.
     */
    private function calendar_anchors(string $description): array {
        $document = HTMLDocument::createFromString('<!doctype html><html><body>' . $description . '</body></html>', 0, 'UTF-8');
        $anchors = [];
        foreach ($document->getElementsByTagName('a') as $anchor) {
            $anchors[] = ['href' => $anchor->getAttribute('href'), 'label' => trim($anchor->textContent)];
        }
        return $anchors;
    }

    /** Меняет доступность Moodle без события, чтобы проверить живое чтение до фоновой сверки. */
    private function restrict_lesson_to_first(int $cmid): void {
        global $DB;

        set_config('enableavailability', 1);
        $email = $DB->get_field('user', 'email', ['id' => $this->first], MUST_EXIST);
        $condition = condition::get_json(false, 'email', condition::OP_IS_EQUAL_TO, $email);
        $availability = json_encode(tree::get_root_json([$condition], show: false), JSON_THROW_ON_ERROR);
        $DB->set_field('course_modules', 'availability', $availability, ['id' => $cmid]);
        rebuild_course_cache($this->courseid, true);
    }

    /** Запускает обычную сверку одной встречи как фоновый исполнитель. */
    private function reconcile_calendar(int $meetingid, string $reason = 'projection_repair'): void {
        $this->setAdminUser();
        reconcile::apply($this->courseid, ['kind' => 'meeting', 'id' => $meetingid], $reason, bin2hex(random_bytes(16)));
    }
}
