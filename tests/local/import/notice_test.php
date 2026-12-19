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

namespace mod_smoothlingua\local\import;

use advanced_testcase;
use Closure;
use core\context\course;
use core\context\coursecat;
use core\context\system;
use core\context\user;
use core\event\notification_sent;
use core\hook\email\before_email_to_user;
use core\lock\file_lock_factory;
use core\lock\lock;
use core\lock\lock_config;
use core\task\manager;
use core_privacy\local\request\approved_contextlist;
use core_user;
use mod_smoothlingua\fixture_data;
use mod_smoothlingua\privacy\provider;
use mod_smoothlingua\task\dispatch_import_notices;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;

require_once(__DIR__ . '/../../fixture_data.php');

/**
 * Проверяет запись и доставку уведомлений импорта через штатные границы Moodle.
 *
 * @package mod_smoothlingua
 * @category test
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(notice::class)]
#[CoversClass(notice_delivery::class)]
#[CoversClass(dispatch_import_notices::class)]
final class notice_test extends advanced_testcase {
    /** @var string Таблица постоянных квитанций импорта. */
    private const string RECEIPTS = 'smoothlingua_imp_notice';

    /** @var string Ключ регистрации и настроек провайдера. */
    private const string PROVIDER = 'mod_smoothlingua_importnotification';

    /** @var string|null Настроенный корень языковых пакетов Moodle до подстановки фикстуры. */
    private ?string $originallangotherroot = null;

    /** Обеспечивает физические границы commit для очереди и процессоров Moodle. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /** Возвращает языковой корень и обновляет кэши Moodle после теста локалей. */
    protected function tearDown(): void {
        global $CFG;

        if ($this->originallangotherroot !== null) {
            $CFG->langotherroot = $this->originallangotherroot;
            get_string_manager(true)->reset_caches(true);
        }
        parent::tearDown();
    }

    /** Переходы двух инициаторов доходят по своим адресам, с локалью и доступной целью. */
    public function test_three_public_states_reach_only_the_original_administrators(): void {
        global $USER;

        $this->install_russian_language();
        $english = $this->admin('en');
        $russian = $this->admin('ru');
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Author Course & Dialogue']);
        $done = $this->job((int) $english->id, ['courseid' => $course->id, 'coursetitle' => 'Manifest title']);
        $failed = $this->job((int) $russian->id, ['coursetitle' => 'Private former course']);
        $choice = $this->job((int) $russian->id, ['pendingaction' => 'course']);
        $sink = $this->redirectMessages();

        $this->finish($done, 'done');
        $this->finish($failed, 'failed');
        $this->confirm_choice($choice);
        self::assertSame(0, $sink->count());
        self::assertSame(0, $this->core_count());

        $cronuserid = (int) $USER->id;
        $this->dispatch();
        self::assertSame($cronuserid, (int) $USER->id);
        self::assertSame(3, $sink->count());
        $complete = $this->delivered($done, 'complete', 0, (int) $english->id, 'Import completed');
        self::assertStringContainsString($course->fullname, $complete->fullmessage);
        self::assertStringContainsString((string) $course->id, $complete->fullmessage);
        self::assertStringNotContainsString('Manifest title', $complete->fullmessage);
        $error = $this->delivered($failed, 'failed', 0, (int) $russian->id, 'Ошибка импорта');
        self::assertStringNotContainsString('Private former course', $error->fullmessage);
        $this->delivered(
            $choice,
            'needschoice',
            (int) $this->receipt($choice, 'needschoice')->occurrenceid,
            (int) $russian->id,
            'Для импорта требуется решение',
        );

        $this->dispatch();
        self::assertSame(3, $this->core_count());
        self::assertSame(3, $sink->count());
    }

    /** @return array<string, array{string, string, string}> Эпизод, заголовок и локализованное действие. */
    public static function hidden_target_notice_cases(): array {
        return [
            'завершённый отказ' => ['failed', 'Ошибка импорта', 'inspect'],
            'блокировка удаления' => ['blockedpurge', 'Ошибка импорта', 'retrypurge'],
            'действующий выбор раздела' => ['needschoice', 'Для импорта требуется решение', 'root'],
        ];
    }

    /** Штатное уведомление раскрывает скрытую цель только в действующем выборе создателя. */
    #[DataProvider('hidden_target_notice_cases')]
    public function test_native_notice_respects_created_hidden_target_scope(string $kind, string $subject, string $action): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/lib.php');
        $this->install_russian_language();
        [$job, $courseid, $owner] = $this->provision_restricted_import_target();
        update_course((object) ['id' => $courseid, 'fullname' => 'Restricted renamed import target']);
        $target = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $context = course::instance($courseid);
        self::assertSame(0, (int) $target->visible);
        self::assertFalse(is_siteadmin($owner));
        self::assertFalse(has_capability('moodle/course:viewhiddencourses', $context, $owner));
        self::assertTrue(has_capability('moodle/course:manageactivities', $context, $owner));
        self::assertSame((int) $target->id, (int) $this->state($job)->courseid);
        self::assertContains('importnotification', array_column(message_get_providers_for_user($owner), 'name'));

        $occurrence = $this->reach_hidden_target_notice($job, $kind);
        self::assertSame('pending', $this->receipt($job, $kind, $occurrence)->status);
        self::assertSame(0, $this->core_count());
        set_user_preference('message_provider_' . self::PROVIDER . '_enabled', 'popup', $owner);
        $DB->set_field('message_processors', 'enabled', 1, ['name' => 'popup']);
        get_message_processors(false, true);
        $events = $this->redirectEvents();

        $this->dispatch();
        $this->dispatch();
        $message = $this->delivered($job, $kind, $occurrence, $owner, $subject);
        self::assertSame(1, $this->core_count());
        self::assertTrue($DB->record_exists('message_popup_notifications', ['notificationid' => $message->id]));
        $strings = get_string_manager();
        self::assertStringContainsString(
            $strings->get_string('importnotice_task', 'mod_smoothlingua', $job, 'ru'),
            $message->fullmessage,
        );
        $actiontext = $strings->get_string('importnotice_action_' . $action, 'mod_smoothlingua', null, 'ru');
        self::assertStringContainsString($actiontext, $message->fullmessage);
        $courseinfo = $strings->get_string('importnotice_course', 'mod_smoothlingua', (object) [
            'id' => $courseid, 'name' => $target->fullname,
        ], 'ru');
        $this->assert_scoped_notification($message, $events->get_events(), $target, $courseinfo, $kind === 'needschoice');
    }

    /**
     * Проверяет видимость текста и курс маршрутизации в подлинном событии Moodle.
     *
     * @param stdClass $message Сохранённое Core уведомление.
     * @param list<\core\event\base> $events События штатной доставки.
     * @param stdClass $target Подготовленный курс.
     * @param string $courseinfo Локализованная строка с именем и номером курса.
     * @param bool $authoring Действует ли исключение для продолжающегося выбора автора.
     */
    private function assert_scoped_notification(
        stdClass $message,
        array $events,
        stdClass $target,
        string $courseinfo,
        bool $authoring,
    ): void {
        $sent = array_values(array_filter($events, static fn($event): bool => $event instanceof notification_sent));
        self::assertCount(1, $sent);
        self::assertSame((int) $message->id, (int) $sent[0]->objectid);
        self::assertSame((int) $message->useridto, (int) $sent[0]->relateduserid);
        self::assertSame($authoring ? (int) $target->id : (int) SITEID, (int) $sent[0]->other['courseid']);
        self::assertStringNotContainsString($target->fullname, $message->smallmessage);
        if ($authoring) {
            self::assertStringContainsString($courseinfo, $message->fullmessage);
            return;
        }
        self::assertStringNotContainsString($target->fullname, $message->fullmessage);
        self::assertStringNotContainsString('Курс:', $message->fullmessage);
    }

    /** @return array{int, int, int} Задание, скрытый курс и его инициатор после отзыва права просмотра. */
    private function provision_restricted_import_target(): array {
        set_config('creatornewroleid', 0);
        $generator = $this->getDataGenerator();
        $owner = (int) $generator->create_user(['lang' => 'ru'])->id;
        $role = $generator->create_role([
            'moodle/site:config' => 'allow',
            'mod/smoothlingua:import' => 'allow',
            'moodle/course:create' => 'allow',
            'moodle/course:update' => 'allow',
            'moodle/course:manageactivities' => 'allow',
            'moodle/course:activityvisibility' => 'allow',
            'mod/smoothlingua:addinstance' => 'allow',
        ]);
        role_assign($role, $owner, system::instance()->id);
        $categoryid = (int) $generator->create_category()->id;
        $viewrole = $generator->create_role(['moodle/course:viewhiddencourses' => 'allow']);
        $categorycontext = coursecat::instance($categoryid);
        role_assign($viewrole, $owner, $categorycontext->id);

        $job = $this->submit_target_archive($owner);
        $this->run_through_import_phase($job, 'coursechoice');
        $waiting = $this->state($job);
        self::assertSame('awaitingchoice', $waiting->status);
        self::assertSame('course', $waiting->pendingaction);
        $this->setUser($owner);
        self::assertSame('accepted', choices::submit($job, $owner, (int) $waiting->choiceversion, [
            'type' => 'createcourse', 'categoryid' => $categoryid, 'fullname' => 'Original import target',
            'shortname' => 'native-notice-scope', 'visible' => false,
            'summaryeditor' => ['text' => '', 'format' => (int) FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()],
        ]));
        $this->run_through_import_phase($job, 'createcourse');
        $created = $this->state($job);
        $courseid = (int) $created->courseid;
        self::assertGreaterThan(0, $courseid);
        self::assertSame(1, (int) $created->createdcourse);
        self::assertTrue(has_capability('moodle/course:viewhiddencourses', course::instance($courseid), $owner));
        $this->setAdminUser();
        role_unassign($viewrole, $owner, $categorycontext->id);
        return [$job, $courseid, $owner];
    }

    /** Загружает известный ZIP из черновика действующего инициатора. */
    private function submit_target_archive(int $owner): int {
        $this->setUser($owner);
        $draftitemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => user::instance($owner)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draftitemid, 'filepath' => '/', 'filename' => 'trail.zip', 'userid' => $owner,
        ], fixture_data::bytes('behat/import/trail.zip'));
        return submissions::accept($owner, $draftitemid);
    }

    /** Выполняет штатные порции по их текущим ID задач и возвращает ID названной порции. */
    private function run_through_import_phase(int $job, string $phase): int {
        global $DB;

        for ($count = 0; $count < 60; $count++) {
            $state = $this->state($job);
            self::assertNotNull($state->activepieceid, "$state->status $state->errorcode $state->errorparams");
            $piece = $DB->get_record('smoothlingua_imp_piece', [
                'id' => $state->activepieceid, 'importid' => $job,
            ], '*', MUST_EXIST);
            worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + deadline::profile()['maxfreshworkns']);
            if ($piece->phase === $phase) {
                return (int) $piece->id;
            }
        }
        self::fail("Импорт не достиг порции {$phase}.");
    }

    /** Подтверждает ожидаемый переход и возвращает его предметный ключ в очереди. */
    private function reach_hidden_target_notice(int $job, string $kind): int {
        if ($kind === 'needschoice') {
            $piece = $this->run_through_import_phase($job, 'scopechoice');
            $waiting = $this->state($job);
            self::assertSame('awaitingchoice', $waiting->status);
            self::assertSame('root', $waiting->pendingaction);
            self::assertGreaterThan(0, (int) $waiting->choicescopeid);
            self::assertNull($waiting->terminaltarget);
            self::assertNull($waiting->timefinished);
            return $piece;
        }

        $piece = (int) $this->state($job)->activepieceid;
        $this->under_job_lock($job, static fn() => workflow::fail($piece, 'importio', []));
        $this->run_through_import_phase($job, 'finish');
        self::assertSame('failed', $this->state($job)->status);
        if ($kind === 'blockedpurge') {
            self::assertSame('accepted', workflow::request_cleanup($job, (int) get_admin()->id));
            self::assertSame('purging', $this->state($job)->status);
            $this->under_job_lock($job, static fn() => workflow::block_purge($job, 'importpurgefailed'));
            self::assertSame('cleanupblocked', $this->state($job)->status);
            self::assertSame('purged', $this->state($job)->terminaltarget);
        }
        return 0;
    }

    /** Rollback возвращает исходную порцию, а подтверждённый переход сохраняется до запуска диспетчера. */
    public function test_workflow_confirmation_and_outbox_commit_together(): void {
        global $DB, $USER;

        $job = $this->job((int) $USER->id, ['pendingaction' => 'course']);
        $piece = $this->piece($job, 'coursechoice');
        $failure = new RuntimeException('test source rollback');
        $this->under_job_lock($job, function () use ($DB, $job, $piece, $failure): void {
            $transaction = $DB->start_delegated_transaction();
            workflow::advance($piece, null, []);
            self::assertSame('awaitingchoice', $this->state($job)->status);
            self::assertSame('pending', $this->receipt($job, 'needschoice', $piece)->status);
            self::assertSame(0, $this->core_count());
            try {
                $transaction->rollback($failure);
            } catch (RuntimeException $actual) {
                self::assertSame($failure, $actual);
            }
        });
        self::assertSame('running', $this->state($job)->status);
        self::assertSame($piece, (int) $this->state($job)->activepieceid);
        self::assertSame(0, $DB->count_records(self::RECEIPTS, ['importid' => $job]));

        $this->under_job_lock($job, static fn() => workflow::advance($piece, null, []));
        $before = $this->state($job);
        $pieces = $DB->get_records('smoothlingua_imp_piece', ['importid' => $job]);
        self::assertSame('pending', $this->receipt($job, 'needschoice', $piece)->status);
        $this->under_job_lock($job, static fn() => workflow::advance($piece, null, []));
        $sink = $this->redirectMessages();
        $this->dispatch();
        $this->dispatch();

        self::assertSame(1, $sink->count());
        self::assertSame(1, $this->core_count());
        self::assertSame(1, $DB->count_records(self::RECEIPTS, ['importid' => $job]));
        self::assertEquals($before, $this->state($job));
        self::assertEquals($pieces, $DB->get_records('smoothlingua_imp_piece', ['importid' => $job]));
    }

    /** Пауза инвалидирует форму, сохраняя ID эпизода и возможность доставки после возобновления. */
    public function test_pause_and_resume_keep_one_choice_episode_even_when_form_version_changes(): void {
        global $DB, $USER;

        $userid = (int) $USER->id;
        $course = $this->getDataGenerator()->create_course();
        $job = $this->job($userid, ['pendingaction' => 'course']);
        $piece = $this->confirm_choice($job);
        $version = (int) $this->state($job)->choiceversion;
        $sink = $this->redirectMessages();

        self::assertSame('accepted', workflow::pause($job, $userid));
        self::assertGreaterThan($version, (int) $this->state($job)->choiceversion);
        $this->dispatch();
        $deferred = $this->receipt($job, 'needschoice', $piece);
        self::assertSame('pending', $deferred->status);
        self::assertSame(0, (int) $deferred->attempts);
        self::assertSame(0, $sink->count());
        self::assertSame('accepted', workflow::resume($job, $userid));
        $choice = ['type' => 'course', 'courseid' => (int) $course->id, 'visible' => null];
        self::assertSame('stale', choices::submit($job, $userid, $version, $choice));
        self::assertSame('awaitingchoice', $this->state($job)->status);

        $this->make_due((int) $deferred->id);
        $this->dispatch();
        $this->dispatch();
        self::assertSame(1, $sink->count());
        self::assertSame('handedoff', $this->receipt($job, 'needschoice', $piece)->status);
        self::assertSame(1, $DB->count_records(self::RECEIPTS, ['importid' => $job]));
    }

    /** Принятый выбор устаревает, а следующий эпизод того же действия имеет собственную квитанцию. */
    public function test_next_choice_episode_supersedes_an_undelivered_request(): void {
        global $DB, $USER;

        $job = $this->job((int) $USER->id, ['pendingaction' => 'course']);
        $first = $this->confirm_choice($job);
        $sink = $this->redirectMessages();
        // Сохранённый результат принятия выбора, наблюдаемый диспетчером до следующей порции.
        $this->change_job($job, ['status' => 'running', 'pendingaction' => null]);
        $this->dispatch();
        $this->assert_skipped($job, 'needschoice', $first);
        self::assertSame(0, $sink->count());

        $this->change_job($job, ['pendingaction' => 'course']);
        $second = $this->confirm_choice($job);
        $this->change_job($job, ['status' => 'running', 'pendingaction' => 'course']);
        $third = $this->confirm_choice($job);
        $this->assert_skipped($job, 'needschoice', $second);
        self::assertSame('pending', $this->receipt($job, 'needschoice', $third)->status);

        $this->dispatch();
        self::assertSame(1, $sink->count());
        self::assertSame(3, $DB->count_records(self::RECEIPTS, ['importid' => $job]));
        $this->delivered($job, 'needschoice', $third, (int) $USER->id, 'Import needs your decision');
    }

    /** Начало уборки, служебный повтор и успешная уборка не повторяют инцидент отказа. */
    public function test_failed_cleanup_and_terminal_failure_share_one_receipt(): void {
        global $DB, $USER;

        $job = $this->job((int) $USER->id);
        $first = $this->piece($job, 'coursechoice');
        $sink = $this->redirectMessages();
        $this->under_job_lock($job, static fn() => workflow::fail($first, 'importio', []));
        $cleaning = $this->state($job);
        self::assertSame('failed', $cleaning->terminaltarget);
        self::assertSame(0, $DB->count_records(self::RECEIPTS, ['importid' => $job]));

        $active = (int) $cleaning->activepieceid;
        $this->under_job_lock($job, static fn() => workflow::fail($active, 'importio', []));
        self::assertSame('cleanupblocked', $this->state($job)->status);
        $receipt = $this->receipt($job, 'failed', 0);
        // Повторяемая уборка сохраняет намерение failed до подтверждения результата.
        $this->change_job($job, ['status' => 'retrying']);
        $this->dispatch();
        self::assertSame(0, $sink->count());
        self::assertSame('pending', $this->receipt($job, 'failed', 0)->status);
        self::assertSame(0, (int) $this->receipt($job, 'failed', 0)->attempts);

        $this->finish($job, 'failed');
        $this->make_due((int) $receipt->id);
        $this->dispatch();
        $this->dispatch();
        self::assertSame(1, $sink->count());
        self::assertSame(1, $DB->count_records(self::RECEIPTS, ['importid' => $job]));
        $this->delivered($job, 'failed', 0, (int) $USER->id, 'Import error');
    }

    /** Блокирующая уборка публикации и блокирующее удаление различают ключ порции и ключ намерения. */
    public function test_blocking_cleanup_and_purge_have_distinct_delivery_keys(): void {
        global $DB, $USER;

        $userid = (int) $USER->id;
        $job = $this->job($userid, ['phase' => 'cleaning', 'terminaltarget' => 'done']);
        $piece = $this->piece($job, 'cleantree');
        $this->under_job_lock($job, static fn() => workflow::fail($piece, 'importio', []));
        $blocked = $this->receipt($job, 'blockedcleanup', $piece);
        $this->change_job($job, ['status' => 'retrying']);
        $this->dispatch();
        self::assertSame(0, $this->core_count());
        self::assertSame('pending', $this->receipt($job, 'blockedcleanup', $piece)->status);
        self::assertSame(0, (int) $this->receipt($job, 'blockedcleanup', $piece)->attempts);

        $this->change_job($job, ['status' => 'cleanupblocked']);
        $sink = $this->redirectMessages();
        $this->make_due((int) $blocked->id);
        $this->dispatch();
        $this->delivered($job, 'blockedcleanup', $piece, $userid, 'Import error');
        $this->finish($job, 'done');
        $this->change_job($job, ['status' => 'purging', 'terminaltarget' => 'purged']);

        $this->under_job_lock($job, static fn() => workflow::block_purge($job, 'importpurgefailed'));
        $this->change_job($job, ['status' => 'purging']);
        $this->under_job_lock($job, static fn() => workflow::block_purge($job, 'importpurgefailed'));
        $this->dispatch();
        $this->dispatch();
        $this->assert_skipped($job, 'complete', 0);
        $this->delivered($job, 'blockedpurge', 0, $userid, 'Import error');
        self::assertSame(2, $sink->count());
        self::assertSame(1, $DB->count_records(self::RECEIPTS, ['importid' => $job, 'eventkind' => 'blockedpurge']));
    }

    /** @return array<string, array{string}> Независимые причины погасить ожидающую доставку. */
    public static function ineligible_recipients(): array {
        return [
            'приостановка' => ['suspended'],
            'отзыв права импорта' => ['mod/smoothlingua:import'],
            'отзыв права настройки сайта' => ['moodle/site:config'],
            'смена владельца' => ['owner'],
            'провайдер выключен на сайте' => ['disabled'],
        ];
    }

    /** Повторная проверка использует владельца и действующие полномочия, пока запущен другой администратор. */
    #[DataProvider('ineligible_recipients')]
    public function test_ineligible_recipient_never_falls_back_to_current_administrator(string $reason): void {
        global $USER;

        $owner = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        $context = system::instance();
        role_assign($role, (int) $owner->id, $context->id);
        assign_capability('moodle/site:config', CAP_ALLOW, $role, $context->id);
        assign_capability('mod/smoothlingua:import', CAP_ALLOW, $role, $context->id);
        $job = $this->job((int) $owner->id);
        $sink = $this->redirectMessages();
        $this->finish($job, 'done');

        match ($reason) {
            'suspended' => core_user::update_user((object) ['id' => $owner->id, 'suspended' => 1], false),
            'owner' => $this->change_job($job, ['userid' => $USER->id]),
            'disabled' => set_config(self::PROVIDER . '_disable', 1, 'message'),
            default => unassign_capability($reason, $role, $context->id),
        };

        $this->dispatch();
        $this->assert_skipped($job, 'complete', 0);
        self::assertSame(0, $sink->count());
        self::assertSame(0, $this->core_count());
    }

    /** Утрата регистрации провайдера откладывает передачу до восстановления без изменения импорта. */
    public function test_missing_provider_remains_retryable_and_reuses_the_receipt(): void {
        global $DB, $USER;

        $job = $this->job((int) $USER->id);
        $this->finish($job, 'done');
        $before = $this->state($job);
        $receipt = $this->receipt($job, 'complete', 0);
        $provider = ['component' => 'mod_smoothlingua', 'name' => 'importnotification'];
        $registration = $DB->get_record('message_providers', $provider, '*', MUST_EXIST);
        $DB->delete_records('message_providers', $provider);
        $started = time();
        $this->dispatch();

        $retry = $this->receipt($job, 'complete', 0);
        self::assertSame('pending', $retry->status);
        self::assertSame(1, (int) $retry->attempts);
        self::assertNull($retry->notificationid);
        self::assertNotEmpty($retry->diagnostic);
        self::assertGreaterThanOrEqual($started + MINSECS, (int) $retry->nextattempt);
        self::assertLessThanOrEqual(time() + HOURSECS, (int) $retry->nextattempt);
        self::assertSame(0, $this->core_count());
        $this->dispatch();
        self::assertSame(1, (int) $this->receipt($job, 'complete', 0)->attempts);
        $this->make_due((int) $retry->id);
        $this->dispatch();
        $secondretry = $this->receipt($job, 'complete', 0);
        self::assertSame(2, (int) $secondretry->attempts);
        self::assertGreaterThan((int) $retry->nextattempt, (int) $secondretry->nextattempt);
        self::assertSame(0, $this->core_count());

        unset($registration->id);
        $DB->insert_record('message_providers', $registration);
        $sink = $this->redirectMessages();
        $this->make_due((int) $retry->id);
        $this->dispatch();
        $this->dispatch();
        self::assertSame((int) $receipt->id, (int) $this->receipt($job, 'complete', 0)->id);
        self::assertSame(1, $sink->count());
        self::assertSame(1, $this->core_count());
        self::assertEquals($before, $this->state($job));
    }

    /** Занятая блокировка переносит только своё задание и не считается отказом передачи. */
    public function test_busy_job_does_not_block_dispatch_of_another_job(): void {
        global $CFG, $USER;

        // Отдельные файловые дескрипторы дают конкуренцию двух фабрик в одном процессе PHPUnit.
        $CFG->lock_factory = file_lock_factory::class;
        $owner = (int) $USER->id;
        $busy = $this->job($owner);
        $other = $this->job($owner);
        $this->finish($busy, 'done');
        $this->finish($other, 'done');
        $sink = $this->redirectMessages();
        $this->under_job_lock($busy, fn() => $this->dispatch());

        $receipt = $this->receipt($busy, 'complete', 0);
        self::assertSame('pending', $receipt->status);
        self::assertSame(0, (int) $receipt->attempts);
        self::assertNull($receipt->notificationid);
        self::assertSame(1, $sink->count());
        $this->delivered($other, 'complete', 0, $owner, 'Import completed');
        $this->make_due((int) $receipt->id);
        $this->dispatch();
        $this->dispatch();
        $this->delivered($busy, 'complete', 0, $owner, 'Import completed');
        self::assertSame(2, $this->core_count());
        self::assertSame(2, $sink->count());
    }

    /** Штатная очистка удаляет и ожидающие, и переданные квитанции, сохраняя историю Core и курс. */
    public function test_retention_removes_outbox_with_job_and_preserves_the_core_notification(): void {
        global $DB, $USER;

        $owner = (int) $USER->id;
        $course = $this->getDataGenerator()->create_course();
        $sent = $this->job($owner, ['courseid' => $course->id]);
        $pending = $this->job($owner, ['courseid' => $course->id]);
        $kept = $this->job($owner, ['courseid' => $course->id]);
        $sink = $this->redirectMessages();
        $this->finish($sent, 'done');
        $this->dispatch();
        $sentid = (int) $this->receipt($sent, 'complete', 0)->notificationid;
        $this->finish($pending, 'failed');
        $this->finish($kept, 'done');

        foreach ([$sent, $pending] as $job) {
            $this->change_job($job, ['timefinished' => 20, 'timecleaned' => 19]);
        }
        retention::purge(100);
        self::assertFalse($DB->record_exists('smoothlingua_import', ['id' => $sent]));
        self::assertFalse($DB->record_exists('smoothlingua_import', ['id' => $pending]));
        self::assertSame([$kept], array_map('intval', array_values($DB->get_fieldset_select(self::RECEIPTS, 'importid', '1=1'))));
        self::assertTrue($DB->record_exists('course', ['id' => $course->id]));
        self::assertTrue($DB->record_exists('notifications', ['id' => $sentid]));

        $this->dispatch();
        self::assertSame(2, $sink->count());
        self::assertSame(2, $this->core_count());
    }

    /** Ручное удаление и обезличивание гасят только квитанции соответствующих заданий. */
    public function test_manual_purge_and_privacy_removal_prevent_pending_delivery(): void {
        global $DB, $USER;

        $owner = $this->admin('en');
        $kept = $this->job((int) $USER->id);
        $anonymised = $this->job((int) $owner->id);
        $deleted = $this->job((int) $owner->id);
        foreach ([$kept, $anonymised, $deleted] as $job) {
            $this->finish($job, 'done');
        }
        self::assertSame('accepted', workflow::request_cleanup($deleted, (int) $USER->id));
        $this->under_job_lock($deleted, function () use ($deleted): void {
            self::assertSame('removed', retention::purge_requested($this->state($deleted), hrtime(true) + 4_000_000_000));
        });
        provider::delete_data_for_user(new approved_contextlist($owner, 'mod_smoothlingua', [system::instance()->id]));

        self::assertFalse($DB->record_exists('smoothlingua_import', ['id' => $deleted]));
        self::assertSame((int) guest_user()->id, (int) $this->state($anonymised)->userid);
        self::assertFalse($DB->record_exists(self::RECEIPTS, ['importid' => $deleted]));
        self::assertFalse($DB->record_exists(self::RECEIPTS, ['importid' => $anonymised]));
        $sink = $this->redirectMessages();
        $this->dispatch();
        self::assertSame(1, $sink->count());
        $this->delivered($kept, 'complete', 0, (int) $USER->id, 'Import completed');
    }

    /** Повтор идентичного ключа после handoff не открывает квитанцию заново. */
    public function test_record_replay_does_not_reopen_a_handed_off_occurrence(): void {
        global $DB, $USER;

        $job = $this->job((int) $USER->id);
        $this->finish($job, 'done');
        $sink = $this->redirectMessages();
        $this->dispatch();
        $before = $this->receipt($job, 'complete', 0);

        $this->under_job_lock($job, static function () use ($DB, $job): void {
            $transaction = $DB->start_delegated_transaction();
            notice::record($job, 'complete', 0, time());
            $transaction->allow_commit();
        });
        $this->dispatch();
        self::assertEquals($before, $this->receipt($job, 'complete', 0));
        self::assertSame(1, $sink->count());
        self::assertSame(1, $this->core_count());
    }

    /** @return array<string, array{string, bool, bool}> Выбранные в Moodle каналы и наблюдаемые эффекты. */
    public static function channel_preferences(): array {
        return [
            'оба' => ['popup,email', true, true],
            'только почта' => ['email', false, true],
            'только встроенный канал' => ['popup', true, false],
            'оба выключены' => ['none', false, false],
        ];
    }

    /** Один Core ID обслуживает выбранные пользователем процессоры Moodle. */
    #[DataProvider('channel_preferences')]
    public function test_registered_provider_uses_standard_channel_preferences(string $preference, bool $popup, bool $email): void {
        global $DB, $USER;

        $defaults = get_message_output_default_preferences();
        $channels = 'message_provider_' . self::PROVIDER . '_enabled';
        self::assertEqualsCanonicalizing(['popup', 'email'], explode(',', $defaults->{$channels}));
        foreach (['popup', 'email'] as $channel) {
            self::assertEquals(0, $defaults->{$channel . '_provider_' . self::PROVIDER . '_locked'});
        }
        $registration = $DB->get_record(
            'message_providers',
            ['component' => 'mod_smoothlingua', 'name' => 'importnotification'],
            '*',
            MUST_EXIST,
        );
        self::assertSame('mod/smoothlingua:import', $registration->capability);
        self::assertSame('*', manager::get_default_scheduled_task(dispatch_import_notices::class)->get_minute());
        $this->enable_processors();
        set_user_preference($channels, $preference, (int) $USER->id);
        $mails = $this->redirectEmails();
        $job = $this->job((int) $USER->id);

        $this->finish($job, 'done');
        $this->dispatch();
        $this->dispatch();
        $message = $this->delivered($job, 'complete', 0, (int) $USER->id, 'Import completed');
        self::assertSame(1, $this->core_count());
        self::assertSame($popup, $DB->record_exists('message_popup_notifications', ['notificationid' => $message->id]));
        if (!$popup && !$email) {
            self::assertGreaterThan(0, (int) $message->timeread);
        }
        self::assertSame((int) $email, $mails->count());
        if ($email) {
            self::assertSame($USER->email, $mails->get_messages()[0]->to);
            self::assertSame($message->subject, $mails->get_messages()[0]->subject);
            self::assertStringContainsString($message->contexturl, quoted_printable_decode($mails->get_messages()[0]->body));
        }
    }

    /** После commit отказ процессора сохраняет Core ID, а остальные кандидаты продолжают обрабатываться. */
    public function test_postcommit_failure_keeps_receipt_and_never_republishes_or_resends(): void {
        global $DB, $USER;

        $this->enable_processors();
        $owner = (int) $USER->id;
        $other = $this->admin('en');
        set_user_preference('message_provider_' . self::PROVIDER . '_enabled', 'email', $owner);
        set_user_preference('message_provider_' . self::PROVIDER . '_enabled', 'popup', (int) $other->id);
        $job = $this->job($owner);
        $independent = $this->job((int) $other->id);
        $observations = [];
        $this->redirectHook(
            before_email_to_user::class,
            function (before_email_to_user $hook) use ($DB, $job, &$observations): void {
                $observations[] = [$DB->is_transaction_started(), $this->receipt($job, 'complete', 0)->status];
                throw new RuntimeException('QA private exception and email x@example.invalid');
            },
        );
        $mails = $this->redirectEmails();
        $this->finish($job, 'done');
        $state = $this->state($job);
        $this->finish($independent, 'done');
        $log = $this->dispatch();

        $diagnostic = $log . $this->receipt($job, 'complete', 0)->diagnostic;
        self::assertStringContainsString('processor_failure', $diagnostic);
        self::assertStringNotContainsString('x@example.invalid', $diagnostic);
        $one = $this->delivered($job, 'complete', 0, $owner, 'Import completed');
        $two = $this->delivered($independent, 'complete', 0, (int) $other->id, 'Import completed');
        self::assertNotSame($one->id, $two->id);
        $this->dispatch();
        self::assertSame([[false, 'handedoff']], $observations);
        self::assertSame(0, $mails->count());
        self::assertSame(2, $this->core_count());
        self::assertEquals($state, $this->state($job));
        self::assertSame((int) $one->id, (int) $this->receipt($job, 'complete', 0)->notificationid);
    }

    /** Подключает язык Moodle, оставляя строки перевода во владении плагина. */
    private function install_russian_language(): void {
        global $CFG;

        $root = make_request_directory();
        self::assertTrue(mkdir($root . '/ru'));
        self::assertNotFalse(file_put_contents($root . '/ru/langconfig.php', "<?php\n\$string['thislanguage'] = 'Русский';\n"));
        $this->originallangotherroot = $CFG->langotherroot;
        $CFG->langotherroot = $root;
        $strings = get_string_manager(true);
        $strings->reset_caches(true);
        self::assertTrue($strings->translation_exists('ru', true));
    }

    /** Создаёт отдельного администратора с предпочтительной локалью. */
    private function admin(string $language): stdClass {
        global $CFG;

        $user = $this->getDataGenerator()->create_user(['lang' => $language]);
        set_config('siteadmins', $CFG->siteadmins . ',' . $user->id);
        return $user;
    }

    /** Записывает сохранённое задание с безопасными контрольными маркерами диагностики. */
    private function job(int $userid, array $fields = []): int {
        global $DB;

        return (int) $DB->insert_record('smoothlingua_import', $fields + [
            'userid' => $userid, 'draftitemid' => file_get_unused_draft_itemid(), 'zipname' => 'qa-private-input.zip',
            'zipbytes' => 200, 'mode' => 'add', 'phase' => 'planning', 'status' => 'running',
            'timecreated' => time(), 'timemodified' => time(), 'errorcode' => 'importio',
            'errormessage' => '/private/qa-hidden-diagnostic',
        ]);
    }

    /** Подготавливает активную порцию в допустимом состоянии владельца. */
    private function piece(int $job, string $phase): int {
        global $DB;

        $sortindex = $DB->count_records('smoothlingua_imp_piece', ['importid' => $job]) + 1;
        $piece = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $job, 'sortindex' => $sortindex, 'phase' => $phase,
            'status' => 'running', 'operationstarted' => 1, 'timemodified' => time(),
        ]);
        $this->change_job($job, ['activepieceid' => $piece]);
        return $piece;
    }

    /** Использует блокировку задания, которую удерживает штатный исполнитель workflow. */
    private function under_job_lock(int $job, Closure $action): void {
        $joblock = lock_config::get_lock_factory('mod_smoothlingua_import')->get_lock('job:' . $job, 0, 15);
        self::assertInstanceOf(lock::class, $joblock);
        try {
            $action();
        } finally {
            $joblock->release();
        }
    }

    /** Подтверждает остановку рабочего задания через workflow. */
    private function confirm_choice(int $job): int {
        $piece = $this->piece($job, 'coursechoice');
        $this->under_job_lock($job, static fn() => workflow::advance($piece, null, []));
        self::assertSame('awaitingchoice', $this->state($job)->status);
        return $piece;
    }

    /** Предоставляет подтверждённую финальную уборку и вызывает её завершающий переход. */
    private function finish(int $job, string $target): void {
        $this->change_job($job, [
            'phase' => 'cleaning', 'status' => 'running', 'terminaltarget' => $target, 'timecleaned' => time(),
        ]);
        $piece = $this->piece($job, 'finish');
        $this->under_job_lock($job, static fn() => workflow::advance($piece, null, []));
        self::assertSame($target, $this->state($job)->status);
    }

    /** Меняет сохранённое состояние фикстуры в интервале между фоновыми запусками. */
    private function change_job(int $job, array $fields): void {
        global $DB;

        $DB->update_record('smoothlingua_import', ['id' => $job] + $fields);
    }

    /** Возвращает сохранённое состояние задания. */
    private function state(int $job): stdClass {
        global $DB;

        return $DB->get_record('smoothlingua_import', ['id' => $job], '*', MUST_EXIST);
    }

    /** Воспроизводит наступление срока повторной попытки без реального ожидания. */
    private function make_due(int $receiptid): void {
        global $DB;

        $DB->set_field(self::RECEIPTS, 'nextattempt', 1, ['id' => $receiptid]);
    }

    /** Запускает отдельную запланированную задачу и возвращает её технический вывод. */
    private function dispatch(): string {
        ob_start();
        try {
            (new dispatch_import_notices())->execute();
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /** Включает процессоры для наблюдения эффектов Core внутри PHPUnit. */
    private function enable_processors(): void {
        global $CFG, $DB;

        $CFG->noemailever = false;
        [$sql, $params] = $DB->get_in_or_equal(['popup', 'email']);
        $DB->set_field_select('message_processors', 'enabled', 1, "name {$sql}", $params);
        get_message_processors(false, true);
    }

    /** Считает уведомления только тестируемого провайдера. */
    private function core_count(): int {
        global $DB;

        return $DB->count_records('notifications', ['component' => 'mod_smoothlingua', 'eventtype' => 'importnotification']);
    }

    /** Возвращает квитанцию по предметному ключу. */
    private function receipt(int $job, string $event, ?int $occurrence = null): stdClass {
        global $DB;

        $key = ['importid' => $job, 'eventkind' => $event];
        if ($occurrence !== null) {
            $key['occurrenceid'] = $occurrence;
        }
        return $DB->get_record(self::RECEIPTS, $key, '*', MUST_EXIST);
    }

    /** Проверяет, что погашенная квитанция не содержит Core ID. */
    private function assert_skipped(int $job, string $event, int $occurrence): void {
        $receipt = $this->receipt($job, $event, $occurrence);
        self::assertSame('skipped', $receipt->status);
        self::assertNull($receipt->notificationid);
    }

    /** Сверяет квитанцию и запись штатного уведомления с каноническим URL карточки. */
    private function delivered(int $job, string $event, int $occurrence, int $userid, string $subject): stdClass {
        global $DB;

        $receipt = $this->receipt($job, $event, $occurrence);
        self::assertSame('handedoff', $receipt->status);
        self::assertSame($userid, (int) $receipt->recipientid);
        self::assertGreaterThan(0, (int) $receipt->notificationid);
        $message = $DB->get_record('notifications', ['id' => $receipt->notificationid], '*', MUST_EXIST);
        $url = (new moodle_url('/mod/smoothlingua/imports.php', ['id' => $job]))->out(false);
        self::assertSame('mod_smoothlingua', $message->component);
        self::assertSame('importnotification', $message->eventtype);
        self::assertSame((int) core_user::get_noreply_user()->id, (int) $message->useridfrom);
        self::assertSame($userid, (int) $message->useridto);
        self::assertSame($subject, $message->subject);
        self::assertSame($url, $message->contexturl);
        self::assertNotEmpty($message->contexturlname);
        self::assertStringContainsString($url, $message->fullmessage);
        self::assertSame((int) FORMAT_PLAIN, (int) $message->fullmessageformat);
        self::assertSame('', (string) $message->fullmessagehtml);
        self::assertStringNotContainsString('qa-private-input.zip', $message->fullmessage . $message->smallmessage);
        self::assertStringNotContainsString('/private/qa-hidden-diagnostic', $message->fullmessage . $message->smallmessage);
        return $message;
    }
}
