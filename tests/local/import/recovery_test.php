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

use core\context\module;
use core\event\course_module_deleted;
use core\task\manager;
use core_courseformat\formatactions;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\multifill_preparation;
use mod_smoothlingua\task\process_import_piece;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверки повторной уборки после пропущенных событий Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recovery::class)]
#[CoversClass(worker::class)]
final class recovery_test extends \advanced_testcase {
    /** Запускает Moodle API и наблюдатели без внешней тестовой транзакции. */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
    }

    /** До ухода CM сохраняется ключ. После пропущенного события ключ освобождает следующий запуск. */
    public function test_missed_module_event_releases_exact_clean_marker(): void {
        global $DB;
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $sourceid = 'Recovery-Урок';
        $lessonid = $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $courseid, 'lessonid' => $lessonid, 'name' => get_string('pluginname', 'mod_smoothlingua'),
            'timecreated' => 1, 'timemodified' => 1,
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $courseid, 'instance' => $instanceid,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($courseid, $cmid, 0);
        $contextid = module::instance($cmid)->id;
        $DB->set_field('smoothlingua', 'deletioncmid', $cmid, ['id' => $instanceid]);
        $this->run_recovery();
        $this->assertSame($cmid, (int) $DB->get_field('smoothlingua', 'deletioncmid', ['id' => $instanceid], MUST_EXIST));
        $this->assertTrue($DB->record_exists('smoothlingua_lesson', ['id' => $lessonid]));

        $sink = $this->redirectEvents();
        try {
            formatactions::cm($courseid)->delete($cmid);
            $events = array_filter($sink->get_events(), static fn ($event): bool =>
                $event instanceof course_module_deleted && (int) $event->objectid === $cmid);
            $this->assertCount(1, $events);
        } finally {
            $sink->close();
            // При новом запуске cron не остаётся процессной блокировки завершившегося запроса Moodle.
            deletion_fence::end_module($courseid, $cmid);
        }
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $cmid]));
        $this->assertFalse($DB->record_exists('context', ['id' => $contextid]));
        $this->assertFalse($DB->record_exists('context', ['contextlevel' => CONTEXT_MODULE, 'instanceid' => $cmid]));
        $this->assertTrue($DB->record_exists('smoothlingua', ['id' => $instanceid, 'deletioncmid' => $cmid]));
        $this->run_recovery();
        $this->assertFalse($DB->record_exists('smoothlingua', ['id' => $instanceid]));
        $this->assertFalse($DB->record_exists('smoothlingua_lesson', ['sourcekey' => identity::lesson_key($sourceid)]));
    }

    /** Независимые ссылки плана сверяются с их владельцами, сохранённый выбор пользователя остаётся действующим. */
    public function test_section_links_are_repaired_independently_on_live_course(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $lost = (int) formatactions::section($courseid)->create()->id;
        $kept = (int) formatactions::section($courseid)->create()->id;
        $oldmapping = $this->mapping($courseid, $lost);
        $livemapping = $this->mapping($courseid, $kept);
        $job = $this->job($courseid, ['phase' => 'planning', 'status' => 'awaitingchoice', 'pendingaction' => 'scope']);
        $lostsection = $this->plan_scope($job, 1, $lost, $livemapping);
        $lostmapping = $this->plan_scope($job, 2, $kept, $oldmapping);
        $DB->set_field('smoothlingua_import', 'choicescopeid', $lostmapping, ['id' => $job]);
        $before = $DB->get_record('smoothlingua_import', ['id' => $job], '*', MUST_EXIST);
        $sink = $this->redirectEvents();
        try {
            $section = get_fast_modinfo($courseid)->get_section_info_by_id($lost);
            $this->assertTrue(formatactions::section($courseid)->delete($section));
        } finally {
            $sink->close();
        }
        $this->assertTrue($DB->record_exists('smoothlingua_scope', ['id' => $oldmapping]));
        $this->run_recovery();
        $this->assertFalse($DB->record_exists('smoothlingua_scope', ['id' => $oldmapping]));
        $this->assertTrue($DB->record_exists('smoothlingua_scope', ['id' => $livemapping, 'sectionid' => $kept]));
        $this->assertTrue($DB->record_exists('course_sections', ['id' => $kept, 'course' => $courseid]));
        $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', [
            'id' => $lostsection, 'scopeid' => $livemapping, 'sectionid' => null,
        ]));
        $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', [
            'id' => $lostmapping, 'scopeid' => null, 'sectionid' => $kept,
        ]));
        $this->assertEquals($before, $DB->get_record('smoothlingua_import', ['id' => $job], '*', MUST_EXIST));
    }

    /** Один sectionid плана служит сигналом даже без постоянного mapping, настроек и удалённого курса. */
    public function test_standalone_plan_section_waits_for_available_budget(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $sectionid = (int) formatactions::section($courseid)->create()->id;
        $job = $this->job($courseid);
        $plan = $this->plan_scope($job, 1, $sectionid);
        $sink = $this->redirectEvents();
        try {
            $section = get_fast_modinfo($courseid)->get_section_info_by_id($sectionid);
            $this->assertTrue(formatactions::section($courseid)->delete($section));
        } finally {
            $sink->close();
        }
        recovery::run(hrtime(true) - 1);
        $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', ['id' => $plan, 'sectionid' => $sectionid]));
        $this->run_recovery();
        $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', ['id' => $plan, 'sectionid' => null]));
        $this->assertTrue($DB->record_exists('smoothlingua_import', ['id' => $job, 'courseid' => $courseid]));
    }

    /** Уже отвязанный журнал очищается порциями и сохраняет существующую физическую связь. */
    public function test_old_terminal_job_detaches_dangling_rows_in_bounded_slices(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $lost = (int) formatactions::section($courseid)->create()->id;
        $kept = (int) formatactions::section($courseid)->create()->id;
        $job = $this->job(null);
        for ($i = 1; $i <= 11; $i++) {
            $this->plan_scope($job, $i, $lost);
        }
        $liveplan = $this->plan_scope($job, 12, $kept);
        $section = get_fast_modinfo($courseid)->get_section_info_by_id($lost);
        $this->assertTrue(formatactions::section($courseid)->delete($section));
        $stale = ['importid' => $job, 'sectionid' => $lost];
        $this->run_recovery();
        $remaining = $DB->count_records('smoothlingua_imp_scope', $stale);
        $this->assertGreaterThanOrEqual(3, $remaining);
        $this->assertLessThan(11, $remaining);
        for ($i = 0; $i < 11 && $DB->record_exists('smoothlingua_imp_scope', $stale); $i++) {
            $this->run_recovery();
        }
        $this->assertSame(11, $DB->count_records('smoothlingua_imp_scope', ['importid' => $job, 'sectionid' => null]));
        $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', ['id' => $liveplan, 'sectionid' => $kept]));
        $this->assertTrue($DB->record_exists('smoothlingua_import', ['id' => $job, 'status' => 'done']));
    }

    /** Занятый первый курс сохраняет свои ссылки, а независимая уборка и очередь порций успевают продолжиться. */
    public function test_busy_first_course_allows_other_repairs_and_due_piece(): void {
        global $DB;
        set_config('categorybinenable', 0, 'tool_recyclebin');
        $generator = $this->getDataGenerator();
        $busy = (int) $generator->create_course()->id;
        $second = (int) $generator->create_course()->id;
        $live = (int) $generator->create_course()->id;
        $section = (int) formatactions::section($busy)->create()->id;
        foreach ([$busy, $second, $live] as $courseid) {
            $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $courseid, 'teacherreviewenabled' => 1]);
        }
        $terminal = $this->job($busy);
        $plan = $this->plan_scope($terminal, 1, $section);
        $sink = $this->redirectEvents();
        try {
            foreach ([$busy, $second] as $courseid) {
                try {
                    $this->assertTrue(delete_course($courseid, false, false));
                } finally {
                    deletion_fence::end_course($courseid);
                }
            }
        } finally {
            $sink->close();
        }
        $this->assertTrue($DB->record_exists('smoothlingua_coursecfg', ['courseid' => $second]));
        $active = $this->job($live, [
            'phase' => 'cleaning', 'status' => 'running', 'terminaltarget' => 'failed', 'nextcheck' => 1,
        ]);
        $piece = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $active, 'phase' => 'cleanasset', 'status' => 'running', 'inputoffset' => 17,
            'sortindex' => 1, 'timemodified' => 1,
        ]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $piece, ['id' => $active]);
        $lock = deletion_fence::lock_course($busy, 0, 60);
        $this->assertNotFalse($lock);
        try {
            $this->run_recovery();
            $this->assertTrue($DB->record_exists('smoothlingua_coursecfg', ['courseid' => $busy]));
            $this->assertFalse($DB->record_exists('smoothlingua_coursecfg', ['courseid' => $second]));
            $this->assertTrue($DB->record_exists('smoothlingua_import', ['id' => $terminal, 'courseid' => $busy]));
            $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', ['id' => $plan, 'sectionid' => $section]));
            $this->assertTrue($DB->record_exists('smoothlingua_import', [
                'id' => $active, 'phase' => 'cleaning', 'activepieceid' => $piece, 'terminaltarget' => 'failed',
            ]));
            $retry = $DB->get_record('smoothlingua_imp_piece', ['id' => $piece], '*', MUST_EXIST);
            $this->assertSame('cleanasset', $retry->phase);
            $this->assertSame(17, (int) $retry->inputoffset);
            $this->assertNotNull(queue::find($piece, (int) $retry->taskid));
        } finally {
            $lock->release();
        }
        for ($i = 0; $i < 3; $i++) {
            $this->run_recovery();
        }
        $this->assertFalse($DB->record_exists('smoothlingua_coursecfg', ['courseid' => $busy]));
        $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', ['id' => $plan, 'sectionid' => null]));
        $this->assertTrue($DB->record_exists('smoothlingua_import', ['id' => $terminal, 'courseid' => null, 'status' => 'done']));
        $this->assertTrue($DB->record_exists('smoothlingua_coursecfg', ['courseid' => $live, 'teacherreviewenabled' => 1]));
    }

    /** Новый экземпляр с тем же payload не скрывает разрешённую задачу в очереди. */
    public function test_pending_authorized_task_survives_newer_duplicate(): void {
        global $DB;
        $jobid = $this->job(null, ['phase' => 'checking', 'status' => 'retrying', 'nextcheck' => 1]);
        $pieceid = $this->copy_piece($jobid);
        $nextruntime = time() + 600;
        $authorized = queue::enqueue($pieceid, $nextruntime, 3);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', $authorized, ['id' => $pieceid]);
        $duplicate = queue::enqueue($pieceid);
        $this->assertGreaterThan($authorized, $duplicate);

        $this->run_recovery();
        $this->assertSame($authorized, (int) $DB->get_field('smoothlingua_imp_piece', 'taskid', ['id' => $pieceid]));
        $this->assertSame($nextruntime, (int) $DB->get_field('smoothlingua_import', 'nextcheck', ['id' => $jobid]));
        $this->assertCount(2, manager::get_adhoc_tasks(process_import_piece::class));
    }

    /** Исчезнувшая задача с отметкой старта учитывается один раз даже без сигнала nextcheck. */
    public function test_missing_signal_recovers_hard_interruption_once(): void {
        global $DB;
        $jobid = $this->job(null, ['phase' => 'checking', 'status' => 'running', 'nextcheck' => null]);
        $pieceid = $this->copy_piece($jobid, ['operationstarted' => 1, 'interruptions' => 1, 'failures' => 2]);
        $oldtaskid = queue::enqueue($pieceid);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', $oldtaskid, ['id' => $pieceid]);
        manager::delete_adhoc_task($oldtaskid);

        $this->run_recovery();
        $piece = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);
        $this->assertSame(2, (int) $piece->interruptions);
        $this->assertSame(0, (int) $piece->operationstarted);
        $this->assertSame(2, (int) $piece->failures);
        $this->assertSame(32, (int) $piece->inputoffset);
        $this->assertSame(32, (int) $piece->outputoffset);
        $this->assertNotEquals($oldtaskid, $piece->taskid);
        $this->assertSame($pieceid, (int) $DB->get_field('smoothlingua_import', 'activepieceid', ['id' => $jobid]));
        $tasks = manager::get_adhoc_tasks(process_import_piece::class);
        $this->assertCount(1, $tasks);
        $this->assertSame(3, $tasks[$piece->taskid]->get_attempts_available());

        $DB->set_field('smoothlingua_import', 'nextcheck', 1, ['id' => $jobid]);
        $this->run_recovery();
        $this->assertEquals($piece, $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST));
        $this->assertCount(1, manager::get_adhoc_tasks(process_import_piece::class));
    }

    /** @return array<string, array{bool, int}> Очерёдность проверки и исходный лимит Core. */
    public static function same_task_retry_provider(): array {
        return [
            'сначала исполнитель' => [false, 4],
            'сначала восстановитель' => [true, 4],
            'исполнитель при обоих пределах' => [false, 1],
            'восстановитель при обоих пределах' => [true, 1],
        ];
    }

    /** После возврата того же ID в очередь третье прерывание закрывает порцию без повторной операции. */
    #[DataProvider('same_task_retry_provider')]
    public function test_core_retry_counts_third_interruption(bool $recoverfirst, int $attemptsavailable): void {
        global $DB;

        $jobid = $this->job(null, ['phase' => 'checking', 'status' => 'running', 'nextcheck' => 1]);
        $pieceid = $this->copy_piece($jobid, ['operationstarted' => 1, 'interruptions' => 2, 'attempts' => 2]);
        $taskid = $this->authorize_task($pieceid, $attemptsavailable);
        $this->simulate_core_retry($pieceid, $taskid, $attemptsavailable - 1);
        if ($recoverfirst) {
            $this->run_recovery();
        }

        $this->run_core_task($taskid);
        $this->run_recovery();

        $piece = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);
        $this->assertSame('failed', $piece->status);
        $this->assertSame('operationinterrupted', $piece->errorcode);
        $this->assertSame(3, (int) $piece->interruptions);
        $this->assertSame(0, (int) $piece->operationstarted);
        $this->assertSame(2, (int) $piece->attempts);
        $this->assertSame(32, (int) $piece->inputoffset);
        $this->assertNull($piece->taskid);
        $this->assertSame(1, $DB->count_records('smoothlingua_imp_piece', ['importid' => $jobid, 'phase' => 'cleantree']));
    }

    /** @return array<string, array{bool}> Порядок проверок перед штатной отсрочкой. */
    public static function deferral_after_core_retry_provider(): array {
        return ['сначала исполнитель' => [false], 'сначала восстановитель' => [true]];
    }

    /** Штатная отсрочка сохраняет учтённое прерывание и остаток попыток Core. */
    #[DataProvider('deferral_after_core_retry_provider')]
    public function test_deferral_after_core_retry_preserves_remaining_attempts(bool $recoverfirst): void {
        global $DB;

        $jobid = $this->job(null, ['phase' => 'checking', 'status' => 'running', 'nextcheck' => 1]);
        $pieceid = $this->copy_piece($jobid, ['operationstarted' => 1, 'attempts' => 1]);
        $taskid = $this->authorize_task($pieceid, 3);
        $this->simulate_core_retry($pieceid, $taskid, 2);
        if ($recoverfirst) {
            $this->run_recovery();
            $queued = queue::find($pieceid, $taskid);
            $this->assertNotNull($queued);
            $nextcheck = $DB->get_field('smoothlingua_import', 'nextcheck', ['id' => $jobid]);
            $this->assertSame((int) $queued->nextruntime, (int) $nextcheck);
            $this->assertSame(1, (int) $DB->get_field('smoothlingua_imp_piece', 'interruptions', ['id' => $pieceid]));
        }

        worker::run($pieceid, $taskid, 0);

        $piece = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);
        $this->assertSame('retrying', $piece->status);
        $this->assertSame('importdefer_budget', $piece->errorcode);
        $this->assertSame(1, (int) $piece->interruptions);
        $this->assertSame(0, (int) $piece->operationstarted);
        $this->assertSame(1, (int) $piece->attempts);
        $this->assertSame(0, (int) $piece->failures);
        $this->assertSame(32, (int) $piece->inputoffset);
        $this->assertNotEquals($taskid, $piece->taskid);
        $replacement = queue::find($pieceid, (int) $piece->taskid);
        $this->assertNotNull($replacement);
        $this->assertSame(2, (int) $replacement->attemptsavailable);
    }

    /** @return array<string, array{int, int}> Независимые причины исчерпания попыток. */
    public static function exhausted_attempts_provider(): array {
        return ['предел плагина' => [5, 1], 'предел Core' => [1, 0]];
    }

    /** Ручной запуск точного ID с исчерпанным лимитом не повторяет операцию. */
    #[DataProvider('exhausted_attempts_provider')]
    public function test_manual_run_cannot_exceed_attempt_limit(int $failures, int $attemptsavailable): void {
        global $DB;

        $jobid = $this->job(null, ['phase' => 'checking', 'status' => 'retrying', 'nextcheck' => 1]);
        $pieceid = $this->copy_piece($jobid, ['failures' => $failures, 'attempts' => $failures]);
        $taskid = $this->authorize_task($pieceid, $attemptsavailable);
        $this->run_core_task($taskid);

        $piece = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);
        $this->assertSame('importretryexhausted', $piece->errorcode);
        $this->assertSame('failed', $piece->status);
        $this->assertSame($failures, (int) $piece->attempts);
        $this->assertSame(0, (int) $piece->interruptions);
    }

    /** @return array<string, array{string}> Причины недействительности указателя. */
    public static function damaged_pointer_provider(): array {
        return [
            'нет указателя' => ['null'],
            'нет строки' => ['missing'],
            'чужая порция' => ['foreign'],
            'закрытая порция' => ['closed'],
            'неподходящая операция' => ['operation'],
        ];
    }

    /** Повреждённый курсор ведёт только к уборке и не отзывает разрешение чужого исполнителя. */
    #[DataProvider('damaged_pointer_provider')]
    public function test_damaged_pointer_cannot_resume_publication(string $damage): void {
        global $DB;
        $jobid = $this->job(null, ['phase' => 'checking', 'status' => 'running', 'nextcheck' => 1]);
        $other = $this->job(null, ['phase' => 'checking', 'status' => 'queued', 'nextcheck' => time() + DAYSECS]);
        $foreignid = $this->copy_piece($other);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', queue::enqueue($foreignid), ['id' => $foreignid]);
        $foreign = $DB->get_record('smoothlingua_imp_piece', ['id' => $foreignid], '*', MUST_EXIST);
        $pointer = match ($damage) {
            'null' => null,
            'missing' => $foreignid + 1000,
            'foreign' => $foreignid,
            'closed' => $this->copy_piece($jobid, ['status' => 'done']),
            'operation' => $this->copy_piece($jobid, ['phase' => 'cleanzip']),
        };
        $DB->set_field('smoothlingua_import', 'activepieceid', $pointer, ['id' => $jobid]);

        $this->run_recovery();
        $job = $DB->get_record('smoothlingua_import', ['id' => $jobid], '*', MUST_EXIST);
        $this->assertSame('cleaning', $job->phase);
        $this->assertSame('failed', $job->terminaltarget);
        $this->assertSame('importworkspacemissing', $job->errorcode);
        $this->assertNull($job->timecleaned);
        $this->assertNotEquals($pointer, $job->activepieceid);
        $cleanup = $DB->get_record('smoothlingua_imp_piece', [
            'id' => $job->activepieceid, 'importid' => $jobid, 'phase' => 'cleantree',
        ], '*', MUST_EXIST);
        $tasks = manager::get_adhoc_tasks(process_import_piece::class);
        $this->assertSame(['pieceid' => (int) $cleanup->id], (array) $tasks[$cleanup->taskid]->get_custom_data());
        $this->assertEquals($foreign, $DB->get_record('smoothlingua_imp_piece', ['id' => $foreignid], '*', MUST_EXIST));
        $this->assertArrayHasKey($foreign->taskid, $tasks);
    }

    /** Старая отметка проверки не превращает ожидание выбора или паузу в рабочую порцию. */
    public function test_recovery_does_not_dispatch_waiting_or_paused_jobs(): void {
        global $DB;
        $waiting = $this->job(null, [
            'phase' => 'planning', 'status' => 'awaitingchoice', 'pendingaction' => 'course', 'choiceversion' => 3,
            'nextcheck' => 1,
        ]);
        $paused = $this->job(null, ['phase' => 'checking', 'status' => 'paused', 'nextcheck' => 1]);
        $pieceid = $this->copy_piece($paused);

        $this->run_recovery();
        $this->assertTrue($DB->record_exists('smoothlingua_import', [
            'id' => $waiting, 'status' => 'awaitingchoice', 'pendingaction' => 'course', 'choiceversion' => 3,
            'activepieceid' => null,
        ]));
        $this->assertTrue($DB->record_exists('smoothlingua_import', [
            'id' => $paused, 'status' => 'paused', 'activepieceid' => $pieceid,
        ]));
        $this->assertSame([], manager::get_adhoc_tasks(process_import_piece::class));
    }

    /** Записывает курсор первой порции и связывает его с владельцем. */
    private function copy_piece(int $jobid, array $fields = []): int {
        global $DB;
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', $fields + [
            'importid' => $jobid, 'phase' => 'copyzip', 'status' => 'running', 'sortindex' => 1,
            'inputoffset' => 32, 'outputoffset' => 32, 'cursorstate' => multifill_preparation::IMPORT_CURSOR,
            'timemodified' => 1,
        ]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $pieceid, ['id' => $jobid]);
        return $pieceid;
    }

    /** Сохраняет ID настоящей задачи с заданным остатком попыток. */
    private function authorize_task(int $pieceid, int $attemptsavailable): int {
        global $DB;
        $taskid = queue::enqueue($pieceid, 0, $attemptsavailable);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', $taskid, ['id' => $pieceid]);
        return $taskid;
    }

    /** Воспроизводит штатный возврат выполнявшейся задачи Core в очередь. */
    private function simulate_core_retry(int $pieceid, int $taskid, int $remaining): void {
        $task = manager::get_adhoc_task($taskid);
        $this->assertInstanceOf(process_import_piece::class, $task);
        manager::adhoc_task_starting($task);
        manager::adhoc_task_failed($task, false);
        $queued = queue::find($pieceid, $taskid);
        $this->assertNotNull($queued);
        $this->assertNull($queued->timestarted);
        $this->assertSame($remaining, (int) $queued->attemptsavailable);
        $this->assertGreaterThan(time(), (int) $queued->nextruntime);
    }

    /** Запускает точный ID напрямую, как при ручном запуске Moodle. */
    private function run_core_task(int $taskid): void {
        $task = manager::get_adhoc_task($taskid);
        $this->assertInstanceOf(process_import_piece::class, $task);
        manager::adhoc_task_starting($task);
        try {
            $task->execute();
        } finally {
            manager::adhoc_task_complete($task);
        }
    }

    /** Запускает рабочую проверку с новым абсолютным дедлайном. */
    private function run_recovery(): void {
        recovery::run(hrtime(true) + 4_000_000_000);
    }

    /** Создаёт строку журнала с подтверждённым завершением либо переданным состоянием исполнения. */
    private function job(?int $courseid, array $fields = []): int {
        global $DB;
        if (!isset($fields['status'])) {
            $fields += ['status' => 'done', 'terminaltarget' => 'done', 'timefinished' => 2, 'timecleaned' => 2];
        }
        return (int) $DB->insert_record('smoothlingua_import', $fields + [
            'courseid' => $courseid, 'userid' => get_admin()->id, 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'recovery.zip', 'zipbytes' => 128, 'phase' => 'cleaning',
            'timecreated' => 1, 'timemodified' => 2,
        ]);
    }

    /** Создаёт одну историческую привязку плана, независимо задавая физический раздел и собственное сопоставление. */
    private function plan_scope(int $job, int $position, int $sectionid, ?int $mapping = null): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $job, 'sortindex' => $position, 'kind' => 'root', 'status' => 'resolved',
            'sectionid' => $sectionid, 'scopeid' => $mapping,
        ]);
    }

    /** Сохраняет постоянное сопоставление для указанного физического раздела. */
    private function mapping(int $courseid, int $sectionid): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_scope', [
            'courseid' => $courseid, 'kind' => 'root', 'sectionid' => $sectionid,
            'sourcetitle' => 'Recovery', 'scopekey' => hash('sha256', "flat\0" . $sectionid),
        ]);
    }
}
