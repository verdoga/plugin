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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_smoothlingua\local\meeting;

use core\cron;
use core\hook\email\before_email_to_user;
use core\task\logmanager;
use core\task\manager;
use core_user;
use mod_smoothlingua\event\meeting_created;
use mod_smoothlingua\local\assignment\reconcile as assignment_reconcile;
use mod_smoothlingua\task\deliver_meeting_notice;
use mod_smoothlingua\task\dispatch_meeting_notices;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;

require_once(__DIR__ . '/notice_fixture.php');

/**
 * Проверяет уведомления и журнал реальных переходов встречи в Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(notice::class)]
#[CoversClass(notice_message::class)]
#[CoversClass(deliver_meeting_notice::class)]
#[CoversClass(dispatch_meeting_notices::class)]
final class notices_test extends \advanced_testcase {
    use notice_fixture;

    /** Первое предложение, встречное предложение и итог получают разные снимки адресатов и действий. */
    public function test_proposal_notices_and_task_replays_use_current_versions(): void {
        global $DB;

        [$node, , $assignment, [$author, $peer, $third]] = $this->create_cohort(3);
        $sink = $this->redirectMessages();
        $created = $this->applied($author, 'create', $this->create_fields($node, $assignment));
        $initial = $this->receipts('initial', $created);
        self::assertSame([$peer, $third], array_keys($initial));
        self::assertSame(['pending'], array_values(array_unique(array_column($initial, 'status'))));
        self::assertFalse($DB->record_exists('notifications', $this->provider_conditions()));

        $this->dispatch();
        $firsttasks = $this->queued_deliveries();
        $this->dispatch();
        self::assertEqualsCanonicalizing(array_keys($firsttasks), array_keys($this->queued_deliveries()));
        self::assertEqualsCanonicalizing(array_column($initial, 'id'), array_keys($firsttasks));
        $this->runAdhocTasks(deliver_meeting_notice::class);
        $this->assert_delivered('initial', $created, [
            $peer => ['accept_time', 'counterpropose'],
            $third => ['accept_time', 'counterpropose'],
        ], $sink->get_messages());

        reset($firsttasks)->execute();
        self::assertSame(2, $sink->count());
        self::assertSame(2, $DB->count_records('notifications', $this->provider_conditions()));
        $sink->clear();

        $replacement = $this->applied($peer, 'counterpropose', $created + ['interval' => $this->interval()]);
        $this->dispatch_and_run();
        $this->assert_delivered('replacement', $replacement, [
            $author => ['accept_time', 'counterpropose'],
            $peer => ['counterpropose'],
            $third => ['accept_time', 'counterpropose'],
        ], $sink->get_messages());
        $sink->clear();

        $this->applied($author, 'accept_time', $replacement);
        self::assertSame([], $this->receipts('confirmed', $replacement));
        $this->applied($third, 'accept_time', $replacement);
        $this->dispatch_and_run();
        $this->assert_delivered('confirmed', $replacement, [
            $author => [], $peer => [], $third => [],
        ], $sink->get_messages());
        self::assertSame(8, $DB->count_records('notifications', $this->provider_conditions()));
    }

    /** Согласованная отмена истёкшего предложения доставляется по ID закрытого запроса. */
    public function test_cancellation_notices_use_the_request_snapshot_even_after_proposal_expiry(): void {
        [$node, , $assignment, [$author, $peer]] = $this->create_cohort();
        $sink = $this->redirectMessages();
        $start = (intdiv($this->clock->time(), MINSECS) + 15) * MINSECS;
        $created = $this->applied($author, 'create', $this->create_fields($node, $assignment, $start));
        $this->clock->set_to($start + 1);
        $this->dispatch_and_run();
        $this->assert_delivered('initial', $created, [$peer => ['counterpropose']], $sink->get_messages());
        self::assertStringContainsString(
            get_string('meetingstate_proposal_expired', self::COMPONENT),
            $sink->get_messages()[0]->fullmessage,
        );
        $sink->clear();

        $request = $this->applied($author, 'request_cancellation', $created);
        $this->dispatch_and_run();
        $this->assert_delivered('cancellation_requested', $request, [
            $author => [], $peer => ['accept_cancellation'],
        ], $sink->get_messages());
        $sink->clear();

        $this->applied($peer, 'accept_cancellation', $request);
        $state = reader::state($created['meetingid'], $this->clock->time());
        self::assertSame('cancelled', $state['time_state']);
        self::assertSame('expired', $state['proposalstatus']);
        self::assertNull($state['cancelid']);
        $this->dispatch_and_run();
        $this->assert_delivered('cancelled', $request, [$author => [], $peer => []], $sink->get_messages());
    }

    /** Новый состав получает отдельный запрос после штатного подтверждения назначения. */
    public function test_membership_notice_targets_new_snapshot_and_skips_superseded_initial_notice(): void {
        [$node, $group, $assignment, [$author, $departed, $newmember]] = $this->create_cohort(sparecount: 1);
        $sink = $this->redirectMessages();
        $original = $this->applied($author, 'create', $this->create_fields($node, $assignment));
        $this->setAdminUser();
        self::assertTrue(groups_remove_member($group, $departed));
        self::assertTrue(groups_add_member($group, $newmember));
        assignment_reconcile::affected_course($this->courseid, $group, null, 0, 10);
        $this->reconcile_assignment($assignment, 'membership_changed');

        $newassignment = $this->assign_cohort($node, $group);
        $this->reconcile_assignment($newassignment, 'assignment_confirmed');
        $state = reader::state($original['meetingid'], $this->clock->time());
        self::assertSame('reconfirming', $state['time_state']);
        $replacement = ['meetingid' => $original['meetingid'], 'proposalid' => $state['proposalid']];
        self::assertNotSame($original['proposalid'], $replacement['proposalid']);

        $this->dispatch_and_run();
        $this->assert_skipped('initial', $original, $departed);
        $this->assert_delivered('membership', $replacement, [
            $author => ['accept_time', 'counterpropose'],
            $newmember => ['accept_time', 'counterpropose'],
        ], $sink->get_messages());
    }

    /** @return array<string,array{string}> Причины для безопасного пропуска поставленной в очередь доставки. */
    public static function unavailable_recipients(): array {
        return [
            'утрачен допуск к видимой цели' => ['hidden'],
            'приостановлена учётная запись' => ['suspended'],
            'выключен поставщик уведомлений' => ['provider_disabled'],
            'квитанция очищена до запуска задачи' => ['deleted_receipt'],
        ];
    }

    /** Проверка допуска запускается заново после постановки в очередь. */
    #[DataProvider('unavailable_recipients')]
    public function test_pending_delivery_does_not_disclose_inaccessible_meeting(string $reason): void {
        global $DB;

        [$node, , $assignment, [$author, $peer]] = $this->create_cohort();
        $sink = $this->redirectMessages();
        $created = $this->applied($author, 'create', $this->create_fields($node, $assignment));
        $receipts = $this->receipts('initial', $created);
        $this->dispatch();
        self::assertCount(1, $this->queued_deliveries());
        $this->setAdminUser();

        match ($reason) {
            'hidden' => set_coursemodule_visible($this->cmid, 0),
            'suspended' => core_user::update_user((object) ['id' => $peer, 'suspended' => 1], false),
            'provider_disabled' => set_config(self::COMPONENT . '_' . self::PROVIDER . '_disable', 1, 'message'),
            'deleted_receipt' => $DB->delete_records('smoothlingua_meetnotice', ['id' => $receipts[$peer]->id]),
        };

        $this->runAdhocTasks(deliver_meeting_notice::class);
        if ($reason === 'deleted_receipt') {
            self::assertSame([], $this->receipts('initial', $created));
        } else {
            $this->assert_skipped('initial', $created, $peer);
        }
        self::assertSame(0, $sink->count());
        self::assertFalse($DB->record_exists('notifications', $this->provider_conditions()));
    }

    /** Прерванная внешняя транзакция отменяет квитанцию и запись в штатном журнале событий. */
    public function test_outbox_and_standard_log_are_committed_with_the_command(): void {
        global $DB;

        [$node, , $assignment, [$author, $peer]] = $this->create_cohort();
        $fields = $this->create_fields($node, $assignment);
        $key = bin2hex(random_bytes(16));
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        $manager = get_log_manager(true);
        $store = $manager->get_readers()['logstore_standard'];
        $logscope = ['eventname' => '\\' . meeting_created::class, 'courseid' => $this->courseid];

        $outer = $DB->start_delegated_transaction();
        $aborted = $this->applied($author, 'create', $fields, $key);
        self::assertArrayHasKey($peer, $this->receipts('initial', $aborted));
        $this->rollback($outer);
        $store->flush();
        self::assertSame([], $this->receipts('initial', $aborted));
        self::assertFalse($DB->record_exists('logstore_standard_log', $logscope));

        $created = $this->applied($author, 'create', $fields, $key);
        self::assertSame($created, $this->applied($author, 'create', $fields, $key, true));
        $store->flush();
        self::assertSame([$peer], array_keys($this->receipts('initial', $created)));
        self::assertSame(1, $DB->count_records('logstore_standard_log', $logscope));
        $record = $DB->get_record('logstore_standard_log', $logscope, '*', MUST_EXIST);
        self::assertSame($author, (int) $record->userid);
        self::assertSame($created['meetingid'], (int) $record->objectid);
        $events = $store->get_events_select('id = :id', ['id' => $record->id], 'id ASC', 0, 1);
        $event = reset($events);
        $this->assert_localized_creation_event($event, $created['proposalid']);
    }

    /** Внешний rollback после message_send удаляет объект Moodle и восстанавливает pending. */
    public function test_message_and_handoff_receipt_rollback_together_for_retry(): void {
        global $DB;

        [$node, , $assignment, [$author, $peer]] = $this->create_cohort();
        $created = $this->applied($author, 'create', $this->create_fields($node, $assignment));
        $receipt = $this->receipts('initial', $created)[$peer];
        $this->dispatch();
        $task = $this->queued_deliveries()[$receipt->id];
        $sink = $this->redirectMessages();

        $outer = $DB->start_delegated_transaction();
        $task->execute();
        $first = $this->receipts('initial', $created)[$peer];
        self::assertSame('handed_off', $first->status);
        self::assertTrue($DB->record_exists('notifications', ['id' => $first->notificationid]));
        $this->rollback($outer);
        $pending = $this->receipts('initial', $created)[$peer];
        self::assertSame('pending', $pending->status);
        self::assertNull($pending->notificationid);
        self::assertFalse($DB->record_exists('notifications', $this->provider_conditions()));

        $sink->clear();
        $this->runAdhocTasks(deliver_meeting_notice::class);
        $this->assert_delivered('initial', $created, [$peer => ['accept_time', 'counterpropose']], $sink->get_messages());
        self::assertSame(1, $DB->count_records('notifications', $this->provider_conditions()));
    }

    /** Языковые режимы независимы от сессии, часового пояса и локали календаря. */
    public function test_language_selection_and_dst_in_persisted_notices(): void {
        global $DB;

        $this->in_temporary_language_root(function (string $root) use ($DB): void {
            $this->install_language_configs($root);
            [$node, , $assignment, [$author, $newyork, $berlin, $defaultlang]] = $this->create_cohort(4);
            $this->set_profile($newyork, 'ru_qa', 'America/New_York');
            $this->set_profile($berlin, 'de', 'Europe/Berlin');
            $this->set_profile($defaultlang, '', 'UTC');
            set_config('lang', 'ru');
            unset_config('meetingemaillanguage', self::COMPONENT);
            $sink = $this->redirectMessages();
            $start = strtotime('2030-11-03 05:30:00 UTC');
            $this->clock->set_to($start - HOURSECS);
            $created = $this->applied($author, 'create', $this->create_fields($node, $assignment, $start));
            $this->dispatch_and_run();

            $expected = [
                $newyork => ['ru', '03.11.2030 01:30 -0400', '03.11.2030 01:30 -0500'],
                $berlin => ['en', '2030-11-03 06:30 +0100', '2030-11-03 07:30 +0100'],
                $defaultlang => ['ru', '03.11.2030 05:30 +0000', '03.11.2030 06:30 +0000'],
            ];
            $this->assert_languages('initial', $expected, $sink->get_messages());
            $sink->clear();

            $this->set_profile($author, 'ru', 'UTC');
            set_config('meetingemaillanguage', 'en', self::COMPONENT);
            foreach ([$newyork, $berlin, $defaultlang] as $member) {
                $this->applied($member, 'accept_time', $created);
            }
            $this->dispatch_and_run();
            $english = $this->localized('meetingnoticesubject_confirmed', 'en');
            self::assertCount(4, $sink->get_messages());
            self::assertSame([$english], array_values(array_unique(array_column($sink->get_messages(), 'subject'))));
            $calendarid = $DB->get_field('smoothlingua_meetcal', 'eventid', [
                'meetingid' => $created['meetingid'], 'userid' => $author,
            ], MUST_EXIST);
            self::assertSame(
                $this->localized('meetingcalendarname', 'ru'),
                $DB->get_field('event', 'name', ['id' => $calendarid], MUST_EXIST),
            );
            force_current_language('ru');
            try {
                self::assertSame($this->localized('meetingdetails', 'ru'), get_string('meetingdetails', self::COMPONENT));
            } finally {
                force_current_language('');
            }
        });
    }

    /** Штатный почтовый процессор соблюдает язык поставщика и выбор канала получателя. */
    public function test_core_email_processor_respects_forced_language_and_recipient_channel_preference(): void {
        global $DB;

        $this->in_temporary_language_root(function (string $root) use ($DB): void {
            $this->install_language_configs($root);
            [$node, , $assignment, [$author, $mailon, $mailoff]] = $this->create_cohort(3);
            $this->set_profile($author, 'ru', 'UTC');
            $this->set_profile($mailon, 'en', 'UTC');
            $this->set_profile($mailoff, 'en', 'UTC');
            $sink = $this->redirectEmails();
            $this->enable_email_for($author);
            $this->enable_email_for($mailon);
            set_user_preference('message_provider_mod_smoothlingua_meetingnotification_enabled', 'popup', $mailoff);

            set_config('meetingemaillanguage', 'ru', self::COMPONENT);
            $created = $this->applied($author, 'create', $this->create_fields($node, $assignment));
            $this->dispatch_and_run();
            self::assertCount(1, $sink->get_messages());
            $rus = $sink->get_messages()[0];
            $this->assert_email_matches_notification('initial', 'ru', $mailon, $created, $rus);
            self::assertSame(2, $DB->count_records('notifications', $this->provider_conditions()));
            $sink->clear();

            set_config('meetingemaillanguage', 'en', self::COMPONENT);
            $this->applied($mailon, 'accept_time', $created);
            $this->applied($mailoff, 'accept_time', $created);
            $this->dispatch_and_run();
            $emails = array_column($sink->get_messages(), null, 'to');
            self::assertCount(2, $emails);
            foreach ([$author, $mailon] as $userid) {
                $email = $DB->get_field('user', 'email', ['id' => $userid], MUST_EXIST);
                $this->assert_email_matches_notification('confirmed', 'en', $userid, $created, $emails[$email]);
            }
            self::assertSame(5, $DB->count_records('notifications', $this->provider_conditions()));
        });
    }

    /** Без core-пакета RU нельзя выбрать, а сохранённая квитанция остаётся для штатного повтора. */
    public function test_unavailable_forced_russian_blocks_setting_and_resumes_pending_delivery(): void {
        global $DB;

        $this->in_temporary_language_root(function (string $root) use ($DB): void {
            self::assertFalse(get_string_manager()->translation_exists('ru', true));
            $setting = $this->language_setting();
            self::assertSame('recipient', $setting->get_defaultsetting());
            self::assertSame('', $setting->write_setting('en'));
            self::assertSame(get_string('meetingemaillanguage_ruunavailable', self::COMPONENT), $setting->write_setting('ru'));
            self::assertSame('en', get_config(self::COMPONENT, 'meetingemaillanguage'));

            [$node, , $assignment, [$author, $peer]] = $this->create_cohort();
            $created = $this->applied($author, 'create', $this->create_fields($node, $assignment));
            $receipt = $this->receipts('initial', $created)[$peer];
            set_config('meetingemaillanguage', 'ru', self::COMPONENT);
            $this->dispatch();
            $task = $this->queued_deliveries()[$receipt->id];
            $sink = $this->redirectMessages();
            $this->run_with_task_log($task);
            $this->assert_task_diagnostic($task, 'language_unavailable');
            self::assertSame('pending', $this->receipts('initial', $created)[$peer]->status);
            self::assertSame(0, $sink->count());

            $this->install_language_configs($root);
            self::assertSame('', $setting->write_setting('ru'));
            self::assertSame('ru', get_config(self::COMPONENT, 'meetingemaillanguage'));
            $this->dispatch_and_run();
            self::assertSame(1, $sink->count());
            self::assertSame($this->localized('meetingnoticesubject_initial', 'ru'), $sink->get_messages()[0]->subject);
            self::assertSame(1, $DB->count_records('notifications', $this->provider_conditions()));
            self::assertSame('handed_off', $this->receipts('initial', $created)[$peer]->status);
        });
    }

    /** Исключение реального процессора после commit не дублирует объект Moodle при повторе. */
    public function test_postcommit_processor_failure_logs_safe_reason_and_keeps_handoff(): void {
        global $DB;

        [$node, , $assignment, [$author, $peer]] = $this->create_cohort();
        $this->enable_email_for($peer);
        $sink = $this->redirectEmails();
        $attempts = 0;
        $this->redirectHook(before_email_to_user::class, static function (before_email_to_user $hook) use (&$attempts): void {
            $attempts++;
            throw new RuntimeException('QA-private-processor-payload');
        });

        $created = $this->applied($author, 'create', $this->create_fields($node, $assignment));
        $receipt = $this->receipts('initial', $created)[$peer];
        $this->dispatch();
        $task = $this->queued_deliveries()[$receipt->id];
        $this->run_with_task_log($task);
        $log = $this->assert_task_diagnostic($task, 'processor_failure');
        self::assertStringNotContainsString('QA-private-processor-payload', $log);
        self::assertStringNotContainsString('/mod/smoothlingua/meeting.php', $log);

        $handedoff = $this->receipts('initial', $created)[$peer];
        self::assertSame('handed_off', $handedoff->status);
        self::assertTrue($DB->record_exists('notifications', ['id' => $handedoff->notificationid]));
        $task->execute();
        self::assertSame(1, $attempts);
        self::assertSame(0, $sink->count());
        self::assertSame(1, $DB->count_records('notifications', $this->provider_conditions()));
    }

    /** Проверяет каденцию штатного диспетчера и продвижение очереди за первые сто записей. */
    public function test_dispatcher_moves_past_initial_batch_of_pending_tasks(): void {
        global $DB;

        [$node, , $assignment, [$author, $peer]] = $this->create_cohort();
        $created = $this->applied($author, 'create', $this->create_fields($node, $assignment));
        $real = $this->receipts('initial', $created)[$peer];
        $older = (array) $real;
        unset($older['id']);
        $older['timemodified'] = $this->clock->time() - MINSECS;
        for ($index = 1; $index <= 100; $index++) {
            $older['proposalid'] = $created['proposalid'] + $index;
            $older['eventkey'] = 'initial:' . $older['proposalid'];
            $DB->insert_record('smoothlingua_meetnotice', $older);
        }

        $dispatcher = manager::get_default_scheduled_task(dispatch_meeting_notices::class, false);
        self::assertInstanceOf(dispatch_meeting_notices::class, $dispatcher);
        self::assertSame('*', $dispatcher->get_minute());
        $this->dispatch();
        $firstbatch = $this->queued_deliveries();
        self::assertCount(100, $firstbatch);
        self::assertArrayNotHasKey($real->id, $firstbatch);

        $this->clock->bump(2);
        $this->dispatch();
        $current = $this->queued_deliveries();
        self::assertCount(101, $current);
        self::assertArrayHasKey($real->id, $current);
    }

    /** Проводит смену состава через опубликованный контракт сверки. */
    private function reconcile_assignment(int $assignmentid, string $reason): void {
        reconcile::apply($this->courseid, ['kind' => 'assignment', 'id' => $assignmentid], $reason, bin2hex(random_bytes(16)));
    }

    /** Сохраняет исходный язык профиля, включая пустой код для языка сайта. */
    private function set_profile(int $userid, string $language, string $timezone): void {
        global $DB;
        $DB->update_record('user', ['id' => $userid, 'lang' => $language, 'timezone' => $timezone]);
    }

    /** Подключает реальный email-процессор с разрешённым выбором канала. */
    private function enable_email_for(int $userid): void {
        global $CFG, $DB;
        $providerkey = self::COMPONENT . '_' . self::PROVIDER;
        $CFG->noemailever = false;
        $DB->set_field('message_processors', 'enabled', 1, ['name' => 'email']);
        get_message_processors(false, true);
        set_config("email_provider_{$providerkey}_locked", 0, 'message');
        set_user_preference("message_provider_{$providerkey}_enabled", 'email', $userid);
    }

    /** @return string Строка плагина с явно выбранным языком Moodle. */
    private function localized(string $key, string $language): string {
        return get_string_manager()->get_string($key, self::COMPONENT, null, $language);
    }

    /** Откатывает внешний commit с сохранением штатного сигнала Moodle. */
    private function rollback(\moodle_transaction $transaction): void {
        $failure = new RuntimeException('Откат тестовой внешней операции');
        try {
            $transaction->rollback($failure);
            self::fail('Moodle должен вернуть причину отката');
        } catch (RuntimeException $actual) {
            self::assertSame($failure, $actual);
        }
    }

    /** Проверяет данные штатного события и отображение в двух языках. */
    private function assert_localized_creation_event(meeting_created $event, int $proposalid): void {
        $other = $event->get_data()['other'];
        self::assertSame('initial', $other['reason']);
        self::assertSame($proposalid, (int) $other['proposalid']);
        self::assertSame(
            [],
            array_diff(array_keys($other), ['kind', 'reason', 'groupid', 'goalid', 'cmid', 'nodeid', 'assignmentid', 'proposalid']),
        );

        $this->in_temporary_language_root(function (string $root) use ($event, $proposalid): void {
            $this->install_language_configs($root);
            try {
                force_current_language('en');
                self::assertSame($this->localized('meetingeventcreated', 'en'), $event::get_name());
                $english = $event->get_description();
                force_current_language('ru');
                self::assertSame($this->localized('meetingeventcreated', 'ru'), $event::get_name());
                $russian = $event->get_description();
                self::assertMatchesRegularExpression('/\p{Cyrillic}/u', $russian);
                self::assertNotSame($english, $russian);
                self::assertStringContainsString((string) $proposalid, $russian);
                self::assertStringNotContainsString('{$a', $russian);
            } finally {
                force_current_language('');
            }
        });
    }

    /** Запускает задачу стандартным cron с отдельным штатным журналом. */
    private function run_with_task_log(deliver_meeting_notice $task): void {
        set_config('task_logmode', logmanager::MODE_ALL);
        set_config('task_logtostdout', false);
        cron::run_adhoc_task((int) $task->get_id());
    }

    /** @return string Запись штатного журнала с безопасным кодом. */
    private function assert_task_diagnostic(deliver_meeting_notice $task, string $reason): string {
        global $DB;
        $params = ['classname' => get_class($task), 'component' => self::COMPONENT];
        $log = $DB->get_field('task_log', 'output', $params, MUST_EXIST);
        self::assertIsString($log);
        self::assertStringContainsString('Adhoc task id: ' . $task->get_id(), $log);
        $label = $this->localized("meetingeventreason_{$reason}", 'en');
        self::assertTrue(str_contains($log, $reason) || str_contains($log, $label), $log);
        return $log;
    }

    /** Проверяет квитанцию, для которой доставка больше неприменима. */
    private function assert_skipped(string $kind, array $versions, int $userid): void {
        $receipt = $this->receipts($kind, $versions)[$userid];
        self::assertSame('skipped', $receipt->status);
        self::assertNull($receipt->notificationid);
    }

    /**
     * Сверяет сообщения с durable receipt и ограниченным набором доступных действий.
     *
     * @param string $kind Тип уведомления.
     * @param array<string,int> $versions Идентификаторы события.
     * @param array<int,list<string>> $expected Действия по получателям.
     * @param list<stdClass> $messages Объекты уведомления Moodle.
     */
    private function assert_delivered(string $kind, array $versions, array $expected, array $messages): void {
        $byuser = array_column($messages, null, 'useridto');
        $receipts = $this->receipts($kind, $versions);
        self::assertCount(count($expected), $messages);
        self::assertEqualsCanonicalizing(array_keys($expected), array_keys($byuser));
        self::assertSame(array_keys($expected), array_keys($receipts));

        foreach ($expected as $userid => $intents) {
            $record = $receipts[$userid];
            $message = $byuser[$userid];
            self::assertSame('handed_off', $record->status);
            self::assertSame((int) $message->id, (int) $record->notificationid);
            self::assertSame(self::COMPONENT, $message->component);
            self::assertSame(self::PROVIDER, $message->eventtype);
            self::assertSame((int) FORMAT_PLAIN, (int) $message->fullmessageformat);
            self::assertSame('', (string) $message->fullmessagehtml);
            self::assertSame($this->localized("meetingnoticesubject_{$kind}", 'en'), $message->subject);
            self::assertNotEmpty($message->smallmessage);
            self::assertNotEmpty($message->contexturlname);
            self::assertStringNotContainsString('{$a', $message->fullmessage);
            $this->assert_action_links($message, $versions, $userid, $intents);
        }
    }

    /** Проверяет переход в той же системе Moodle без маркера изменяющего запроса. */
    private function assert_link(string $url, array $versions, int $userid): array {
        $details = new moodle_url('/mod/smoothlingua/meeting.php');
        $parsed = new moodle_url($url);
        self::assertSame($details->out_omit_querystring(), $parsed->out_omit_querystring());
        $parameters = $parsed->params();
        self::assertSame((string) $versions['meetingid'], (string) ($parameters['meetingid'] ?? ''));
        self::assertSame((string) $userid, (string) ($parameters['recipientid'] ?? ''));
        self::assertSame([], array_diff(array_keys($parameters), ['meetingid', 'recipientid', 'proposalid', 'cancelid', 'intent']));
        return $parameters;
    }

    /** Проверяет версию и адресата каждой доступной формы и самостоятельную ссылку деталей. */
    private function assert_action_links(stdClass $message, array $versions, int $userid, array $intents): void {
        $details = $this->assert_link(html_entity_decode($message->contexturl, ENT_QUOTES), $versions, $userid);
        self::assertArrayNotHasKey('intent', $details);
        $found = [];
        preg_match_all('~https?://[^\s<>"\']+~u', $message->fullmessage, $matches);
        foreach ($matches[0] as $raw) {
            self::assertStringNotContainsString('&amp;', $raw);
            $params = $this->assert_link($raw, $versions, $userid);
            if (isset($params['intent'])) {
                self::assertSame((string) $versions['proposalid'], (string) ($params['proposalid'] ?? ''));
                if ($params['intent'] === 'accept_cancellation') {
                    self::assertSame((string) $versions['cancelid'], (string) ($params['cancelid'] ?? ''));
                }
                $found[] = $params['intent'];
            }
        }
        self::assertEqualsCanonicalizing($intents, $found);
    }

    /** Проверяет явные границы интервала при смене смещения и ожидаемый язык получателя. */
    private function assert_languages(string $kind, array $expected, array $messages): void {
        $byuser = array_column($messages, null, 'useridto');
        self::assertCount(count($expected), $messages);
        foreach ($expected as $userid => [$language, $start, $end]) {
            self::assertArrayHasKey($userid, $byuser);
            $message = $byuser[$userid];
            self::assertSame($this->localized("meetingnoticesubject_{$kind}", $language), $message->subject);
            if ($language === 'ru') {
                self::assertMatchesRegularExpression('/\p{Cyrillic}/u', $message->subject);
            }
            self::assertStringContainsString($start, $message->fullmessage);
            self::assertStringContainsString($end, $message->fullmessage);
            self::assertSame($this->localized('meetingdetails', $language), $message->contexturlname);
        }
    }

    /** Сравнивает письмо штатного процессора с сохранённым личным уведомлением. */
    private function assert_email_matches_notification(
        string $kind,
        string $language,
        int $userid,
        array $versions,
        stdClass $email,
    ): void {
        global $DB;

        $receipt = $this->receipts($kind, $versions)[$userid];
        $message = $DB->get_record('notifications', ['id' => $receipt->notificationid], '*', MUST_EXIST);
        self::assertSame($this->localized("meetingnoticesubject_{$kind}", $language), $email->subject);
        self::assertSame($message->subject, $email->subject);
        $body = quoted_printable_decode($email->body);
        self::assertStringContainsString($this->localized('meetingdetails', $language), $body);
        self::assertStringContainsString('/mod/smoothlingua/meeting.php', $body);
    }
}
