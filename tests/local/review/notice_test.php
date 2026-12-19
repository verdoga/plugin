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

namespace mod_smoothlingua\local\review;

use advanced_testcase;
use backup;
use backup_controller;
use context_module;
use core\hook\email\before_email_to_user;
use core_user;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\speaking\speaking_fixture;
use mod_smoothlingua\task\dispatch_review_notices;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use restore_controller;
use RuntimeException;
use stdClass;

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once(__DIR__ . '/../speaking/speaking_fixture.php');

/**
 * Проверяет доставку после принятия настоящей учительской проверки.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(notice::class)]
#[CoversClass(notice_delivery::class)]
#[CoversClass(dispatch_review_notices::class)]
final class notice_test extends advanced_testcase {
    use speaking_fixture;

    /** @var string Название компонента Moodle. */
    private const string COMPONENT = 'mod_smoothlingua';
    /** @var string Провайдер учительской стадии. */
    private const string PROVIDER = 'teacherreviewcompleted';
    /** @var string Отзыв, видимый в результате, без переноса в сообщение. */
    private const string COMMENT = 'Private teacher feedback 53C1.';
    /** @var string Ответ автора, видимый в результате, без переноса в сообщение. */
    private const string SUBMISSION = 'Private student submission 5E1A.';
    /** @var string Название задания в исходной публикации. */
    private const string TASK = 'Telling a story & listening';

    /** Проверяет состав сообщения, штатный допуск автора и неизменность принятой квитанции. */
    public function test_teacher_notice_links_to_exact_author_result_and_dispatches_once(): void {
        global $DB;
        [$author, $attempt, $work] = $this->pending_work();
        $DB->set_field('user', 'lang', 'en', ['id' => $author]);
        $this->setAdminUser();
        update_course((object) ['id' => $this->courseid, 'fullname' => 'QA & practice']);
        $sink = $this->redirectMessages();
        self::assertSame('accepted', $this->confirm_teacher($work)['status']);
        self::assertSame('pending', $this->notice_row($attempt)->status);
        self::assertSame(0, $sink->count());

        $this->dispatch();
        $messages = $sink->get_messages_by_component(self::COMPONENT);
        self::assertCount(1, $messages);
        $message = reset($messages);
        $this->assert_teacher_message($message, $author, $work);
        $receipt = $this->notice_row($attempt);
        self::assertSame('handedoff', $receipt->status);
        self::assertGreaterThan(0, (int) $receipt->notificationid);
        self::assertSame((int) $message->id, (int) $receipt->notificationid);

        $this->assert_result_scope($author, $message->contexturl);
        $this->dispatch();
        self::assertCount(1, $sink->get_messages_by_component(self::COMPONENT));
        self::assertEquals($receipt, $this->notice_row($attempt));
    }

    /** Внешний откат возвращает флаг, подтверждение и outbox к состоянию до операции. */
    public function test_confirmation_rollback_removes_notice_and_preserves_valid_form_for_retry(): void {
        global $DB;
        [$author, $attempt, $work] = $this->pending_work();
        $this->setUser($this->teacherid);
        $key = result::for_review($this->assignment_cm(), $this->teacherid, $work, 'teacher')['operationkey'];
        $transaction = $DB->start_delegated_transaction();
        try {
            self::assertSame('accepted', $this->confirm_teacher($work, $key)['status']);
            self::assertSame(1, $this->teacher_mark($attempt));
            self::assertSame('pending', $this->notice_row($attempt)->status);
        } finally {
            $rollback = new RuntimeException('QA rollback');
            try {
                $transaction->rollback($rollback);
            } catch (RuntimeException $caught) {
                self::assertSame($rollback, $caught);
            }
        }
        self::assertSame(0, $this->teacher_mark($attempt));
        self::assertFalse($DB->record_exists('smoothlingua_reviewnotice', ['attemptid' => $attempt]));
        $this->dispatch();
        self::assertSame(0, $DB->count_records('notifications', $this->core_conditions($author)));

        self::assertSame('accepted', $this->confirm_teacher($work, $key)['status']);
        $this->dispatch();
        self::assertSame(1, $this->teacher_mark($attempt));
        self::assertSame(1, $DB->count_records('notifications', $this->core_conditions($author)));
    }

    /** Занятое ограждение оставляет квитанцию доступной следующему запуску. */
    public function test_busy_course_retries_without_incrementing_failure_counter(): void {
        global $DB;
        [$author, $attempt, $work] = $this->pending_work();
        self::assertSame('accepted', $this->confirm_teacher($work)['status']);
        $before = $this->notice_row($attempt);
        $lock = deletion_fence::lock_course($this->courseid, 0, 30);
        self::assertNotFalse($lock);
        try {
            $this->dispatch();
            $waiting = $this->notice_row($attempt);
            self::assertSame('pending', $waiting->status);
            self::assertSame((int) $before->attempts, (int) $waiting->attempts);
            self::assertSame(0, $DB->count_records('notifications', $this->core_conditions($author)));
        } finally {
            $lock->release();
        }
        $DB->set_field('smoothlingua_reviewnotice', 'nextattempt', time() - 1, ['id' => $before->id]);
        $this->dispatch();
        $this->dispatch();
        self::assertSame('handedoff', $this->notice_row($attempt)->status);
        self::assertSame(1, $DB->count_records('notifications', $this->core_conditions($author)));
    }

    /** @return array<string, array{string, string}> Причины прекращения доставки и их безопасные коды. */
    public static function withdrawn_source_cases(): array {
        return [
            'suspended' => ['suspended', 'recipient_unavailable'],
            'hidden activity' => ['hidden', 'recipient_unavailable'],
            'capability withdrawn' => ['capability', 'recipient_unavailable'],
            'disabled provider' => ['provider', 'provider_disabled'],
        ];
    }

    /** Между подтверждением и доставкой проверяется актуальный доступ получателя. */
    #[DataProvider('withdrawn_source_cases')]
    public function test_withdrawn_source_is_skipped_after_confirmation(string $reason, string $diagnostic): void {
        global $DB;
        [$author, $attempt, $work] = $this->pending_work();
        self::assertSame('accepted', $this->confirm_teacher($work)['status']);
        $this->revoke_source($reason, $author);
        $this->dispatch();
        $this->dispatch();
        $receipt = $this->notice_row($attempt);
        self::assertSame('skipped', $receipt->status);
        self::assertSame($diagnostic, $receipt->diagnostic);
        self::assertNull($receipt->notificationid);
        self::assertSame(1, $this->teacher_mark($attempt));
        self::assertSame(0, $DB->count_records('notifications', $this->core_conditions($author)));
    }

    /** Ошибка почтового процессора после commit сохраняет принятый Core ID и отметку. */
    public function test_email_processor_failure_does_not_repeat_committed_handoff(): void {
        global $CFG, $DB;
        [$author, $attempt, $work] = $this->pending_work();
        self::assertSame('accepted', $this->confirm_teacher($work)['status']);
        $CFG->noemailever = false;
        $DB->set_field('message_processors', 'enabled', 1, ['name' => 'email']);
        get_message_processors(false, true);
        set_config('email_provider_mod_smoothlingua_teacherreviewcompleted_locked', 0, 'message');
        set_user_preference('message_provider_mod_smoothlingua_teacherreviewcompleted_enabled', 'email', $author);
        $mail = $this->redirectEmails();
        $calls = 0;
        $this->redirectHook(before_email_to_user::class, static function (before_email_to_user $hook) use (&$calls): void {
            $calls++;
            throw new RuntimeException('QA private transport fault.');
        });

        $this->dispatch();
        $receipt = $this->notice_row($attempt);
        self::assertSame('handedoff', $receipt->status);
        self::assertSame('processor_failure', $receipt->diagnostic);
        self::assertTrue($DB->record_exists('notifications', ['id' => $receipt->notificationid] + $this->core_conditions($author)));
        $this->dispatch();
        self::assertSame(1, $calls);
        self::assertCount(0, $mail->get_messages());
        self::assertSame(1, $this->teacher_mark($attempt));
        self::assertSame(1, $DB->count_records('notifications', $this->core_conditions($author)));
        self::assertEquals($receipt, $this->notice_row($attempt));
    }

    /** Настоящая копия курса сохраняет отметку, а восстановленная версия допускает новую сдачу. */
    public function test_course_restore_preserves_reviews_without_recreating_notices(): void {
        global $DB;
        [$author, $attempt, $work] = $this->pending_work();
        self::assertSame('accepted', $this->confirm_teacher($work)['status']);
        self::assertSame('pending', $this->notice_row($attempt)->status);

        $this->setAdminUser();
        $target = (int) $this->getDataGenerator()->create_course()->id;
        $this->restore_review_course($target);
        $restoredid = (int) $DB->get_field('smoothlingua_reviewwork', 'id', ['courseid' => $target], MUST_EXIST);
        $restored = work::record($restoredid);
        self::assertNotNull($restored);
        $link = $DB->get_record('smoothlingua_reviewattempt', ['workid' => $restoredid], '*', MUST_EXIST);
        self::assertNotSame($attempt, (int) $link->attemptid);
        self::assertSame(1, $this->teacher_mark((int) $link->attemptid));
        self::assertSame('reviewed', $restored->teacherstate);
        self::assertFalse($DB->record_exists('smoothlingua_reviewnotice', ['courseid' => $target]));

        // Пересчёт чинит сохранённую отметку с доказательством, для которого очередь никогда не создавалась.
        $DB->set_field('smoothlingua_attempt', 'isteacherreviewed', 0, ['id' => $link->attemptid]);
        $lock = deletion_fence::lock_course($target, 0, 30);
        self::assertNotFalse($lock);
        try {
            coverage::reproject((int) $restored->cmid, [(int) $link->attemptid]);
        } finally {
            $lock->release();
        }
        self::assertSame(1, $this->teacher_mark((int) $link->attemptid));
        self::assertFalse($DB->record_exists('smoothlingua_reviewnotice', ['courseid' => $target]));

        $this->dispatch();
        self::assertSame(1, $DB->count_records('notifications', $this->core_conditions($author)));
        self::assertSame('handedoff', $this->notice_row($attempt)->status);
        self::assertFalse($DB->record_exists('smoothlingua_reviewnotice', ['courseid' => $target]));

        [$newattempt, $newwork] = $this->submit_in_restored_course($target, $author, $restored);
        self::assertSame('accepted', $this->confirm_teacher($newwork)['status']);
        self::assertSame('pending', $this->notice_row($newattempt)->status);
        $this->dispatch();
        self::assertSame('handedoff', $this->notice_row($newattempt)->status);
        self::assertSame(2, $DB->count_records('notifications', $this->core_conditions($author)));
    }

    /** Создаёт и восстанавливает полноценную копию Moodle с данными пользователей. */
    private function restore_review_course(int $target): void {
        global $USER;
        $backup = new backup_controller(
            backup::TYPE_1COURSE, $this->courseid, backup::FORMAT_MOODLE, backup::INTERACTIVE_NO, backup::MODE_GENERAL, $USER->id,
        );
        $tempdir = restore_controller::get_tempdir_name($target, $USER->id);
        $path = make_backup_temp_directory($tempdir);
        try {
            $plan = $backup->get_plan();
            $plan->get_setting('users')->set_value(true);
            $plan->get_setting('smoothlingua_' . $this->cmid . '_userinfo')->set_value(true);
            $backup->execute_plan();
            $archive = $backup->get_results()['backup_destination'];
            self::assertNotFalse($archive->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $path));
        } finally {
            $backup->destroy();
        }
        $restore = new restore_controller(
            $tempdir, $target, backup::INTERACTIVE_NO, backup::MODE_GENERAL, $USER->id, backup::TARGET_EXISTING_ADDING,
        );
        try {
            $restore->execute_precheck();
            self::assertArrayNotHasKey('errors', $restore->get_precheck_results());
            $restore->execute_plan();
        } finally {
            $restore->destroy();
        }
    }

    /**
     * Сдаёт новый источник в восстановленном уроке.
     *
     * @return array{int,int} Новая попытка и точная версия.
     */
    private function submit_in_restored_course(int $target, int $author, stdClass $restored): array {
        global $DB;
        $this->courseid = $target;
        $this->cmid = (int) $restored->cmid;
        $this->lessonid = (int) $restored->lessonid;
        $generator = $this->getDataGenerator();
        $this->teacherid = (int) $generator->create_user()->id;
        self::assertTrue($generator->enrol_user($this->teacherid, $target, 'editingteacher'));
        $this->setUser($this->teacherid);
        $modes = work::modes($target);
        if (!$modes['teacher']) {
            self::assertTrue(course_settings::save($target, $modes['peer'], true, $this->teacherid, [
                'peerreviewenabled' => $modes['peer'],
                'teacherreviewenabled' => false,
            ]));
        }
        // Вторая нода уже перенесена штатным Restore вместе с первой.
        $node = (int) $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $this->lessonid, 'sourcekey' => hash('sha256', 'fresh-story'),
        ], MUST_EXIST);
        return $this->submit_work($author, $node);
    }

    /** @return array{int,int,int} Автор, реальная попытка и допущенная версия проверки. */
    private function pending_work(): array {
        global $CFG;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $CFG->noemailever = true;
        $this->create_assignment_activity(NOGROUPS);
        [$author] = $this->assignment_users(1);
        set_user_preference('message_provider_mod_smoothlingua_teacherreviewcompleted_enabled', 'popup', $author);
        $node = $this->publish_assignment_revision([
            ['story', 'task', null, true, self::TASK],
            ['fresh-story', 'task', null, true],
        ])['story'];
        self::assertTrue(course_settings::save($this->courseid, false, true, $this->teacherid, [
            'peerreviewenabled' => false,
            'teacherreviewenabled' => false,
        ]));
        return [$author, ...$this->submit_work($author, $node)];
    }

    /** @return array{int,int} Принятая попытка и точная версия. */
    private function submit_work(int $author, int $node): array {
        $sent = $this->send($author, $node, self::SUBMISSION);
        $done = $this->act($author, $node, $this->done_command(), chatid: (int) $sent['scope']['chat']->id);
        self::assertSame('applied', $done['status']);
        $this->setUser(0);
        $accepted = intake::accept_attempt($done['recordid']);
        self::assertContains($accepted['status'], ['accepted', 'replayed']);
        return [$done['recordid'], $accepted['reviewid']];
    }

    /** Подтверждает открытую учительскую позицию через обычный серверный вход формы. */
    private function confirm_teacher(int $work, ?string $key = null): array {
        $this->setUser($this->teacherid);
        $cm = $this->assignment_cm($this->teacherid);
        if ($key === null) {
            $form = result::for_review($cm, $this->teacherid, $work, 'teacher');
            self::assertNotNull($form);
            $key = $form['operationkey'];
        }
        return confirmation::confirm($cm, $this->teacherid, $work, 'teacher', self::COMMENT, $key);
    }

    /** Выполняет запланированную задачу с окружением пользователя cron. */
    private function dispatch(): void {
        \core\cron::setup_user();
        ob_start();
        try {
            (new dispatch_review_notices())->execute();
        } finally {
            ob_end_clean();
        }
    }

    /** Проверяет допустимый текст и штатную ссылку переданной Core-строки. */
    private function assert_teacher_message(stdClass $message, int $author, int $work): void {
        global $CFG;
        $expectedurl = "{$CFG->wwwroot}/mod/smoothlingua/review.php?cmid={$this->cmid}&reviewid={$work}";
        self::assertSame(self::PROVIDER, $message->eventtype);
        self::assertSame($author, (int) $message->useridto);
        self::assertSame((int) core_user::get_noreply_user()->id, (int) $message->useridfrom);
        self::assertSame('Teacher review completed', $message->subject);
        self::assertSame($message->subject, $message->smallmessage);
        self::assertSame('View result', $message->contexturlname);
        self::assertSame($expectedurl, $message->contexturl);
        self::assertSame((int) FORMAT_PLAIN, (int) $message->fullmessageformat);
        self::assertSame('', $message->fullmessagehtml);
        foreach (['QA & practice', 'Assignment lesson', self::TASK, $expectedurl] as $expected) {
            self::assertStringContainsString($expected, $message->fullmessage);
        }
        self::assertStringNotContainsString(self::COMMENT, $message->fullmessage);
        self::assertStringNotContainsString(self::SUBMISSION, $message->fullmessage);
    }

    /** Запрашивает точный результат из полученной ссылки под автором и посторонним. */
    private function assert_result_scope(int $author, string $contexturl): void {
        $url = new moodle_url($contexturl);
        $cmid = (int) $url->get_param('cmid');
        $work = (int) $url->get_param('reviewid');
        [$outsider] = $this->assignment_users(1);
        $this->setUser($outsider);
        $cm = get_fast_modinfo($this->courseid, $outsider)->get_cm($cmid);
        self::assertNull(result::for_author_review($cm, $outsider, $work));
        $this->setUser($author);
        $cm = get_fast_modinfo($this->courseid, $author)->get_cm($cmid);
        $own = result::for_author_review($cm, $author, $work);
        self::assertNotNull($own);
        self::assertSame($work, $own['workid']);
        self::assertSame('reviewed', $own['stages']['teacher']['state']);

        $this->setAdminUser();
        $this->revoke_source('hidden', $author);
        $this->setUser($author);
        $cm = get_fast_modinfo($this->courseid, $author)->get_cm($cmid);
        self::assertNull(result::for_author_review($cm, $author, $work));
    }

    /** Меняет ровно один источник допуска штатным API или состоянием учётной записи. */
    private function revoke_source(string $reason, int $author): void {
        global $DB;
        switch ($reason) {
            case 'suspended':
                $DB->set_field('user', 'suspended', 1, ['id' => $author]);
                break;
            case 'hidden':
                set_coursemodule_visible($this->cmid, 0);
                break;
            case 'capability':
                $role = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
                assign_capability('mod/smoothlingua:view', CAP_PROHIBIT, $role, context_module::instance($this->cmid)->id);
                break;
            case 'provider':
                set_config('mod_smoothlingua_teacherreviewcompleted_disable', 1, 'message');
                break;
        }
    }

    /** Возвращает точную учительскую квитанцию. */
    private function notice_row(int $attempt): stdClass {
        global $DB;
        return $DB->get_record('smoothlingua_reviewnotice', ['attemptid' => $attempt, 'kind' => 'teacher'], '*', MUST_EXIST);
    }

    /** Читает фактический флаг попытки. */
    private function teacher_mark(int $attempt): int {
        global $DB;
        return (int) $DB->get_field('smoothlingua_attempt', 'isteacherreviewed', ['id' => $attempt], MUST_EXIST);
    }

    /** Ограничивает выборку таблицы Core конкретным поставщиком и автором. */
    private function core_conditions(int $author): array {
        return ['component' => self::COMPONENT, 'eventtype' => self::PROVIDER, 'useridto' => $author];
    }
}
