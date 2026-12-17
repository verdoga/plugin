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

namespace mod_smoothlingua\privacy;

use core\context\course;
use core\context\module;
use core\task\manager;
use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\metadata\types\subsystem_link;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use mod_smoothlingua\local\meeting\access;
use mod_smoothlingua\local\meeting\lifecycle_fixture;
use mod_smoothlingua\local\meeting\reader;
use mod_smoothlingua\task\reconcile_meetings;
use mod_smoothlingua\task\sweep_meetings;
use PHPUnit\Framework\Attributes\CoversClass;
use ZipArchive;

require_once(__DIR__ . '/../local/meeting/lifecycle_fixture.php');

/**
 * Проверяет Moodle Privacy API для курсовых встреч и личных календарных событий.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
final class meeting_privacy_test extends provider_testcase {
    use lifecycle_fixture;

    /** Внешние наблюдатели выполняются после настоящих коммитов. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
    }

    /** Каждая таблица встреч описывает существенные поля с действующими строками Privacy API. */
    public function test_meeting_storage_is_declared_in_privacy_metadata(): void {
        $fields = [
            'meet' => ['courseid', 'groupid', 'state'],
            'meetgoal' => ['cmid', 'nodeid', 'assignmentid'],
            'meetopen' => ['goalid'],
            'meetproposal' => ['authorid', 'timestart', 'durationmins', 'status'],
            'meetaccept' => ['userid', 'timeaccepted'],
            'meetcancel' => ['authorid', 'proposalid', 'status'],
            'meetcaccept' => ['userid', 'timeaccepted'],
            'meetcal' => ['userid', 'eventid'],
            'meetnotice' => ['userid', 'status', 'notificationid'],
            'meetop' => ['userid', 'operationkey', 'payloadhash', 'outcome'],
        ];
        $expected = [];
        foreach ($fields as $suffix => $columns) {
            $expected['smoothlingua_' . $suffix] = $columns;
        }
        $items = provider::get_metadata(new collection(self::COMPONENT))->get_collection();
        $strings = get_string_manager();
        $links = ['core_calendar', 'core_message'];
        foreach ($items as $item) {
            if ($item instanceof subsystem_link && in_array($item->get_name(), $links, true)) {
                self::assertTrue($strings->string_exists($item->get_summary(), self::COMPONENT), $item->get_name());
                $links = array_diff($links, [$item->get_name()]);
            }
            if ($item instanceof database_table && isset($expected[$item->get_name()])) {
                $table = $item->get_name();
                self::assertTrue($strings->string_exists($item->get_summary(), self::COMPONENT), $table);
                foreach ($expected[$table] as $column) {
                    $declared = $item->get_privacy_fields();
                    self::assertArrayHasKey($column, $declared, "$table.$column");
                    self::assertTrue($strings->string_exists($declared[$column], self::COMPONENT), "$table.$column");
                }
                unset($expected[$table]);
            }
        }
        self::assertSame([], $expected);
        self::assertSame([], $links);
    }

    /** История находится по бывшему участнику, а экспорт в курсе скрывает сведения другого участника. */
    public function test_historical_discovery_and_approved_course_export(): void {
        global $DB;

        $source = $this->prepare_meeting_assignment();
        $meeting = $this->confirm_meeting($source);
        [$former, $peer] = $source['members'];
        $context = course::instance($this->courseid);
        $this->settle_start($meeting['timestart']);
        self::assertTrue(groups_remove_member($source['groupid'], $former));
        $this->runAdhocTasks(reconcile_meetings::class);

        $contexts = provider::get_contexts_for_userid($former)->get_contextids();
        self::assertContains((int) $context->id, array_map('intval', $contexts));
        $users = new userlist($context, self::COMPONENT);
        provider::get_users_in_context($users);
        self::assertEqualsCanonicalizing([$former, $peer], $users->get_userids());
        $peerkey = $DB->get_field('smoothlingua_meetop', 'operationkey', [
            'meetingid' => $meeting['meetingid'], 'userid' => $peer,
        ], MUST_EXIST);

        $this->setAdminUser();
        $user = \core_user::get_user($former, '*', MUST_EXIST);
        writer::setup_real_writer_instance();
        provider::export_user_data(new approved_contextlist($user, self::COMPONENT, [$context->id]));
        $contents = $this->export_json(writer::with_context($context)->finalise_content());
        $formatted = (string) transform::datetime($meeting['timestart']);
        self::assertStringContainsString($formatted, $contents);
        self::assertStringNotContainsString($peerkey, $contents);
        self::assertStringNotContainsString(fullname(\core_user::get_user($peer, '*', MUST_EXIST)), $contents);
    }

    /** Стирание бывшего автора в одном курсе сохраняет общее подтверждение и голос другого участника. */
    public function test_individual_historical_erasure_keeps_anonymous_agreement(): void {
        global $DB;

        $source = $this->prepare_meeting_assignment();
        $meeting = $this->confirm_meeting($source);
        [$removed, $kept] = $source['members'];
        $context = course::instance($this->courseid);
        $meetingid = $meeting['meetingid'];
        $proposalid = $meeting['proposalid'];
        $cancel = $this->meeting_command($removed, 'request_cancellation', compact('meetingid', 'proposalid'));
        $events = $this->meeting_events($meetingid);
        self::assertCount(2, $events);
        $this->settle_start($meeting['timestart']);
        $user = \core_user::get_user($removed, '*', MUST_EXIST);

        $approved = new approved_contextlist($user, self::COMPONENT, [$context->id]);
        provider::delete_data_for_user($approved);
        provider::delete_data_for_user($approved);

        $proposal = $DB->get_record('smoothlingua_meetproposal', ['id' => $proposalid], '*', MUST_EXIST);
        self::assertNull($proposal->authorid);
        self::assertNotNull($proposal->timeconfirmed);
        self::assertSame('confirmed', $proposal->status);
        $cancellation = $DB->get_record('smoothlingua_meetcancel', ['id' => $cancel['cancelid']], '*', MUST_EXIST);
        self::assertNull($cancellation->authorid);
        self::assertSame('expired', $cancellation->status);
        $this->assert_history_subject_removed($meetingid, $proposalid, (int) $cancellation->id, $removed);
        self::assertEquals([$kept => $events[$kept]], $this->meeting_events($meetingid));
        self::assertFalse($DB->record_exists('event', ['id' => $events[$removed]]));
        $keptvote = ['proposalid' => $proposalid, 'userid' => $kept];
        self::assertTrue($DB->record_exists('smoothlingua_meetaccept', $keptvote));
        $contexts = provider::get_contexts_for_userid($removed)->get_contextids();
        self::assertNotContains((int) $context->id, array_map('intval', $contexts));

        $module = module::instance($this->cmid);
        $peer = \core_user::get_user($kept, '*', MUST_EXIST);
        provider::delete_data_for_user(new approved_contextlist($peer, self::COMPONENT, [$module->id]));
        self::assertTrue($DB->record_exists('smoothlingua_meetaccept', $keptvote));
    }

    /** Массовый запрос удаляет только действующий состав своего курса, а очистка курса также ограничена его ID. */
    public function test_bulk_subject_erasure_and_course_erasure_are_scoped(): void {
        global $DB;

        $source = $this->prepare_meeting_assignment();
        $firstcontext = course::instance($this->courseid);
        $first = $this->confirm_meeting($source);
        $firstrows = $this->meeting_rows($first['meetingid']);
        $other = $this->prepare_meeting_assignment();
        $secondcontext = course::instance($this->courseid);
        $second = $this->confirm_meeting($other);
        $secondrows = $this->meeting_rows($second['meetingid']);

        $this->setAdminUser();
        $wrongcourse = new approved_userlist($firstcontext, self::COMPONENT, [$other['members'][0]]);
        provider::delete_data_for_users($wrongcourse);
        self::assertTrue($DB->record_exists('smoothlingua_meet', ['id' => $first['meetingid']]));
        self::assertTrue($DB->record_exists('smoothlingua_meet', ['id' => $second['meetingid']]));

        $approved = new approved_userlist($firstcontext, self::COMPONENT, [$source['members'][0]]);
        provider::delete_data_for_users($approved);
        provider::delete_data_for_users($approved);
        $this->assert_meeting_erased($firstrows);
        provider::delete_data_for_all_users_in_context($firstcontext);
        self::assertTrue($DB->record_exists('smoothlingua_meet', ['id' => $second['meetingid']]));
        self::assertCount(2, $this->meeting_events($second['meetingid']));

        provider::delete_data_for_all_users_in_context($secondcontext);
        $this->assert_meeting_erased($secondrows);
    }

    /** Удаление участника лишает пару действующего назначения и сохраняет историческое решение. */
    public function test_native_account_deletion_scrubs_past_calendar_and_authorship(): void {
        global $DB;

        $source = $this->prepare_meeting_assignment();
        $meeting = $this->confirm_meeting($source);
        [$removed, $kept] = $source['members'];
        $events = $this->meeting_events($meeting['meetingid']);
        self::assertCount(2, $events);
        $this->settle_start($meeting['timestart']);
        self::assertTrue(delete_user(\core_user::get_user($removed, '*', MUST_EXIST)));
        $this->complete_queued_reconciliations();

        self::assertSame([], $this->meeting_events($meeting['meetingid']));
        self::assertSame([], $DB->get_records_list('event', 'id', array_values($events), '', 'id'));
        self::assertNull($DB->get_field('smoothlingua_meetproposal', 'authorid', ['id' => $meeting['proposalid']], MUST_EXIST));
        $this->assert_history_subject_removed($meeting['meetingid'], $meeting['proposalid'], null, $removed);
        $state = reader::state($meeting['meetingid'], $meeting['timestart']);
        self::assertNotNull($state);
        self::assertTrue($state['historical']);
        self::assertSame('confirmed', $state['time_state']);
        self::assertEquals($meeting['proposalid'], $state['proposalid']);
        self::assertNotNull($DB->get_field('smoothlingua_meetaccept', 'timeaccepted', [
            'proposalid' => $meeting['proposalid'], 'userid' => $kept,
        ], MUST_EXIST));
        self::assertTrue(is_enrolled(course::instance($this->courseid), $kept, '', true));
        self::assertNull(access::meeting($state, $kept));
    }

    /** Выполняет задачу поиска курсов пользователя и адресные задачи, которые она поставила. */
    private function complete_queued_reconciliations(): void {
        for ($pass = 0; $pass < 8; $pass++) {
            if (manager::get_adhoc_tasks(reconcile_meetings::class) === []) {
                return;
            }
            $this->runAdhocTasks(reconcile_meetings::class);
        }
        self::assertSame([], manager::get_adhoc_tasks(reconcile_meetings::class));
    }

    /** Ищет все поддерживаемые пути к строкам стёртого субъекта в проверяемой версии. */
    private function assert_history_subject_removed(int $meetingid, int $proposalid, ?int $cancelid, int $userid): void {
        global $DB;

        $scope = ['userid' => $userid];
        self::assertFalse($DB->record_exists('smoothlingua_meetaccept', $scope + ['proposalid' => $proposalid]));
        if ($cancelid !== null) {
            self::assertFalse($DB->record_exists('smoothlingua_meetcaccept', $scope + ['cancelid' => $cancelid]));
        }
        foreach (['smoothlingua_meetcal', 'smoothlingua_meetnotice', 'smoothlingua_meetop'] as $table) {
            self::assertFalse($DB->record_exists($table, $scope + ['meetingid' => $meetingid]), $table);
        }
    }

    /** Переводит только часы домена к началу подтверждённого интервала. */
    private function settle_start(int $timestart): void {
        $this->setAdminUser();
        $this->mock_clock_with_frozen($timestart);
        $task = manager::get_scheduled_task(sweep_meetings::class);
        self::assertInstanceOf(sweep_meetings::class, $task);
        $task->execute();
    }

    /** Объединяет данные из выгрузки независимо от локализованного пути. */
    private function export_json(string $filename): string {
        $archive = new ZipArchive();
        self::assertTrue($archive->open($filename));
        try {
            $data = [];
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = $archive->getNameIndex($index);
                if ($entry !== false && basename($entry) === 'data.json') {
                    $data[] = $archive->getFromIndex($index);
                }
            }
            self::assertNotEmpty($data);
            return implode("\n", $data);
        } finally {
            $archive->close();
        }
    }
}
