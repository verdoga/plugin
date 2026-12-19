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

namespace mod_smoothlingua\local\import;

use core\context\system;
use core\lock\db_record_lock_factory;
use core\lock\lock_config;
use core\task\manager;
use mod_smoothlingua\local\content\multifill_preparation;
use mod_smoothlingua\task\process_import_piece;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

/**
 * Проверки управления заданиями и действительности поставленных задач.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(workflow::class)]
#[CoversClass(process_import_piece::class)]
final class lifecycle_test extends \advanced_testcase {
    /** Даёт исполнителю фиксировать результаты вне тестовой транзакции. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /** Пауза отзывает ещё не запущенную задачу и не теряет входные данные. */
    public function test_pause_before_dispatch_revokes_original_task(): void {
        $author = (int) get_admin()->id;
        $jobid = $this->create_job($author);
        $piece = $this->queue_copy($jobid);
        $task = $this->queued_task((int) $piece->taskid);

        $this->assertSame('accepted', workflow::pause($jobid, $author));
        $this->assertSame('stale', workflow::pause($jobid, $author));
        $paused = $this->job($jobid);
        $checkpoint = $this->active_piece($jobid);
        $this->assertSame('paused', $paused->status);
        $this->assertNull($paused->nextcheck);
        $this->assertNull($checkpoint->taskid);
        $this->assertSame((int) $piece->id, (int) $checkpoint->id);
        $this->assertSame(0, (int) $checkpoint->inputoffset);
        $this->assertSame((int) $piece->taskid, (int) $this->queued_task((int) $piece->taskid)->get_id());

        $task->execute();
        $this->assertEquals($paused, $this->job($jobid));
        $this->assertEquals($checkpoint, $this->active_piece($jobid));
    }

    /** Старая задача не может продолжить реальное частичное копирование после возобновления. */
    public function test_resume_continues_confirmed_copy_cursor_with_fresh_task(): void {
        $author = (int) get_admin()->id;
        $slicebytes = (int) deadline::profile()['maxsliceinputbytes'];
        $bytes = str_repeat("\x00\xff", intdiv($slicebytes + 8192, 2));
        $jobid = $this->create_job($author, ['zipbytes' => strlen($bytes)]);
        get_file_storage()->create_file_from_string([
            'contextid' => system::instance()->id, 'component' => 'mod_smoothlingua', 'filearea' => 'importzip',
            'itemid' => $jobid, 'filepath' => '/', 'filename' => 'lesson.zip',
        ], $bytes);
        $initial = $this->queue_copy($jobid);
        $workdir = workspace_path::job($jobid);
        try {
            $this->with_old_request($this->queued_task((int) $initial->taskid));
            $checkpoint = $this->active_piece($jobid);
            $revoked = $this->queued_task((int) $checkpoint->taskid);
            $this->assertSame('copyzip', $checkpoint->phase);
            $this->assertGreaterThan(0, (int) $checkpoint->inputoffset);
            $this->assertLessThan(strlen($bytes), (int) $checkpoint->inputoffset);
            $partial = $workdir . '/package.zip.part';
            $this->assertSame((int) $checkpoint->inputoffset, filesize($partial));
            $this->assert_resumed_checkpoint($jobid, $author, $checkpoint, $revoked);

            $next = $this->active_piece($jobid);
            $this->with_old_request($this->queued_task((int) $next->taskid));
            $this->assertSame('zipindex', $this->active_piece($jobid)->phase);
            $this->assertSame(hash('sha256', $bytes), hash_file('sha256', $workdir . '/package.zip'));
            $this->assertFileDoesNotExist($partial);
        } finally {
            (new package_reader($workdir, deadline::profile()))->cleanup(hrtime(true) + 4_000_000_000);
        }
    }

    /** Новая версия выбора сохраняет ожидание и не допускает ответ старой формы. */
    public function test_pause_and_resume_invalidate_previous_choice_form(): void {
        $author = (int) get_admin()->id;
        $course = $this->getDataGenerator()->create_course();
        $choice = ['type' => 'course', 'courseid' => (int) $course->id, 'visible' => null];
        $jobid = $this->create_job($author, [
            'phase' => 'planning', 'status' => 'awaitingchoice', 'pendingaction' => 'course',
            'choiceversion' => 7, 'lastchoice' => json_encode($choice, JSON_THROW_ON_ERROR), 'nextcheck' => null,
        ]);
        $this->assertSame('accepted', workflow::pause($jobid, $author));
        $paused = $this->job($jobid);
        $this->assertSame('paused', $paused->status);
        $this->assertSame('course', $paused->pendingaction);
        $this->assertGreaterThan(7, (int) $paused->choiceversion);
        $this->assertNull($paused->lastchoice);
        $this->assertSame('stale', choices::submit($jobid, $author, 7, $choice));

        $this->assertSame('accepted', workflow::resume($jobid, $author));
        $resumed = $this->job($jobid);
        $this->assertSame('awaitingchoice', $resumed->status);
        $this->assertSame('course', $resumed->pendingaction);
        $this->assertNull($resumed->activepieceid);
        $this->assertNull($resumed->nextcheck);
        $this->assertSame('stale', choices::submit($jobid, $author, 7, $choice));
        $this->assertSame([], manager::get_adhoc_tasks(process_import_piece::class));
    }

    /** Возобновление сохраняет приоритет прерывания даже при исчерпанных попытках. */
    public function test_resume_counts_interruption_at_both_limits(): void {
        global $DB;

        $author = (int) get_admin()->id;
        $jobid = $this->create_job($author);
        $piece = $this->queue_copy($jobid);
        $DB->update_record('smoothlingua_imp_piece', [
            'id' => $piece->id, 'interruptions' => 2, 'operationstarted' => 1, 'failures' => 5,
        ]);
        $this->assertSame('accepted', workflow::pause($jobid, $author));
        $this->assertSame('accepted', workflow::resume($jobid, $author));

        $failed = $DB->get_record('smoothlingua_imp_piece', ['id' => $piece->id], '*', MUST_EXIST);
        $this->assertSame('operationinterrupted', $failed->errorcode);
        $this->assertSame(3, (int) $failed->interruptions);
        $this->assertSame(0, (int) $failed->operationstarted);
        $this->assertSame('failed', $this->job($jobid)->terminaltarget);
        $this->assertSame('cleantree', $this->active_piece($jobid)->phase);
    }

    /** Исчерпанная порция finish сохраняет квитанцию уборки и допускает явный повтор. */
    public function test_exhausted_finish_keeps_cleanup_receipt_for_manual_retry(): void {
        global $DB;

        $author = (int) get_admin()->id;
        $jobid = $this->create_job($author, [
            'phase' => 'cleaning', 'terminaltarget' => 'failed', 'timecleaned' => 20, 'errorcode' => 'importio',
        ]);
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $jobid, 'sortindex' => 1, 'phase' => 'finish', 'status' => 'queued',
            'failures' => 5, 'timemodified' => 20,
        ]);
        $oldtaskid = queue::enqueue($pieceid, 0, 0);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', $oldtaskid, ['id' => $pieceid]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $pieceid, ['id' => $jobid]);
        $this->queued_task($oldtaskid)->execute();

        $blocked = $this->job($jobid);
        $this->assertSame('cleanupblocked', $blocked->status);
        $this->assertSame(20, (int) $blocked->timecleaned);
        $this->assertSame('importio', $blocked->errorcode);
        $this->assertSame('importretryexhausted', $this->active_piece($jobid)->errorcode);
        $this->assertSame('accepted', workflow::request_cleanup($jobid, $author));
        $retry = $this->active_piece($jobid);
        $this->assertSame($pieceid, (int) $retry->id);
        $this->assertSame(0, (int) $retry->failures);
        $this->assertNotEquals($oldtaskid, $retry->taskid);
        $this->queued_task($oldtaskid)->execute();
        $this->assertEquals($retry, $this->active_piece($jobid));

        $this->with_old_request($this->queued_task((int) $retry->taskid));
        $confirmed = $this->job($jobid);
        $this->assertSame('purging', $confirmed->status);
        $this->assertSame(20, (int) $confirmed->timecleaned);
        $this->assertNull($confirmed->activepieceid);
    }

    /** Владелец видит занятую блокировку, а другой оператор не узнаёт о чужом задании. */
    public function test_busy_job_preserves_owner_scope_for_operator_and_site_admin(): void {
        set_config('lock_factory', db_record_lock_factory::class);
        $generator = $this->getDataGenerator();
        $roleid = $generator->create_role();
        $contextid = system::instance()->id;
        assign_capability('moodle/site:config', CAP_ALLOW, $roleid, $contextid);
        assign_capability('mod/smoothlingua:import', CAP_ALLOW, $roleid, $contextid);
        $author = (int) $generator->create_user()->id;
        $operator = (int) $generator->create_user()->id;
        $generator->role_assign($roleid, $author, $contextid);
        $generator->role_assign($roleid, $operator, $contextid);
        $jobid = $this->create_job($author);
        $this->queue_copy($jobid);
        $lock = lock_config::get_lock_factory('mod_smoothlingua_import')->get_lock('job:' . $jobid, 0, 15);
        $this->assertNotFalse($lock);
        try {
            $this->setUser($author);
            $this->assertSame('busy', workflow::pause($jobid, $author));
            $this->setUser($operator);
            $this->assert_same_access_denial($jobid, $operator);
            $this->assert_same_access_denial($jobid + 1000, $operator);
            $this->assertSame('queued', $this->job($jobid)->status);
        } finally {
            $lock->release();
        }
        $this->setAdminUser();
        $this->assertSame('accepted', workflow::pause($jobid, (int) get_admin()->id));
        $this->setUser($author);
        $this->assertSame('accepted', workflow::resume($jobid, $author));
        $this->assertSame($author, (int) $this->job($jobid)->userid);
    }

    /** Даже владение строкой не даёт права менять задание участнику курса. */
    public function test_enrolled_student_cannot_pause_owned_row(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = (int) $generator->create_user()->id;
        $generator->enrol_user($student, (int) $course->id, 'student');
        $jobid = $this->create_job($student, ['courseid' => $course->id]);
        $this->setUser($student);
        $this->expectException(\required_capability_exception::class);
        workflow::pause($jobid, $student);
    }

    /** Проверяет отзыв текущей задачи и сохранение всех подтверждённых позиций. */
    private function assert_resumed_checkpoint(
        int $jobid,
        int $author,
        stdClass $checkpoint,
        process_import_piece $revoked,
    ): void {
        $this->assertSame('accepted', workflow::pause($jobid, $author));
        $this->assertSame('accepted', workflow::resume($jobid, $author));
        $resumed = $this->active_piece($jobid);
        $this->assertNotEquals($checkpoint->taskid, $resumed->taskid);
        foreach (['id', 'phase', 'inputoffset', 'outputoffset', 'cursorstate', 'failures', 'interruptions'] as $field) {
            $this->assertSame($checkpoint->$field, $resumed->$field, $field);
        }
        $job = $this->job($jobid);
        $revoked->execute();
        $this->assertEquals($job, $this->job($jobid));
        $this->assertEquals($resumed, $this->active_piece($jobid));
    }

    /** Запускает полученную из очереди задачу в давно начавшемся процессе cron. */
    private function with_old_request(process_import_piece $task): void {
        $present = array_key_exists('REQUEST_TIME_FLOAT', $_SERVER);
        $previous = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 120.0;
        try {
            $task->execute();
        } finally {
            if ($present) {
                $_SERVER['REQUEST_TIME_FLOAT'] = $previous;
            } else {
                unset($_SERVER['REQUEST_TIME_FLOAT']);
            }
        }
    }

    /** Сверяет ошибку доступа для чужого задания и отсутствующего идентификатора. */
    private function assert_same_access_denial(int $jobid, int $userid): void {
        try {
            workflow::pause($jobid, $userid);
        } catch (\moodle_exception $exception) {
            $this->assertSame('nopermissions', $exception->errorcode);
            return;
        }
        $this->fail('Оператор получил ответ на запрос чужого или отсутствующего задания.');
    }

    /** Создаёт задание непосредственно перед первой рабочей порцией или выбором. */
    private function create_job(int $userid, array $fields = []): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_import', $fields + [
            'userid' => $userid, 'draftitemid' => file_get_unused_draft_itemid(), 'zipname' => 'lesson.zip',
            'zipbytes' => 128, 'phase' => 'checking', 'status' => 'queued', 'nextcheck' => time(),
            'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /** Ставит порцию в штатную очередь и записывает разрешённый ID задачи. */
    private function queue_copy(int $jobid): stdClass {
        global $DB;
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $jobid, 'sortindex' => 1, 'phase' => 'copyzip', 'status' => 'queued',
            'cursorstate' => multifill_preparation::IMPORT_CURSOR, 'timemodified' => time(),
        ]);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', queue::enqueue($pieceid), ['id' => $pieceid]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $pieceid, ['id' => $jobid]);
        return $this->active_piece($jobid);
    }

    /** Читает сохранённое задание. */
    private function job(int $jobid): stdClass {
        global $DB;
        return $DB->get_record('smoothlingua_import', ['id' => $jobid], '*', MUST_EXIST);
    }

    /** Читает точную активную порцию задания. */
    private function active_piece(int $jobid): stdClass {
        global $DB;
        return $DB->get_record('smoothlingua_imp_piece', [
            'id' => $this->job($jobid)->activepieceid, 'importid' => $jobid,
        ], '*', MUST_EXIST);
    }

    /** Получает реальный экземпляр задачи по выданному Moodle идентификатору. */
    private function queued_task(int $taskid): process_import_piece {
        $tasks = manager::get_adhoc_tasks(process_import_piece::class);
        $this->assertArrayHasKey($taskid, $tasks);
        return $tasks[$taskid];
    }
}
