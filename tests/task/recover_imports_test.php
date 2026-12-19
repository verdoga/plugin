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

namespace mod_smoothlingua\task;

use core\context\system;
use core\lock\lock_config;
use core\task\manager;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\import\workflow;
use PHPUnit\Framework\Attributes\CoversClass;
use stored_file;

/**
 * Проверки штатной задачи восстановления импортов и уборки файлов прерванного Restore.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recover_imports::class)]
final class recover_imports_test extends \advanced_testcase {
    /** Готовит изолированные данные для запуска задачи вне транзакции. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
    }

    /** Проверяет регистрацию и ежеминутное расписание через Task API. */
    public function test_schedule_is_every_minute(): void {
        $task = manager::get_default_scheduled_task(recover_imports::class, false);
        $this->assertInstanceOf(recover_imports::class, $task);
        $this->assertSame('mod_smoothlingua', $task->get_component());
        $this->assertFalse((bool) $task->get_disabled());
        $this->assertSame(['*', '*', '*', '*', '*'], [
            $task->get_minute(), $task->get_hour(), $task->get_day(), $task->get_month(), $task->get_day_of_week(),
        ]);
    }

    /** Уборка просроченной ссылки сохраняет байты действующего владельца и чужих ссылок. */
    public function test_reclaims_only_expired_owned_reference(): void {
        $old = time() - 3 * DAYSECS;
        $orphan = $this->reference(201, $old);
        $live = $this->reference(202, time());
        $foreign = $this->reference(201, $old, ['filename' => 'foreign.txt']);
        $userfile = $this->reference(203, $old, ['userid' => get_admin()->id]);
        $otherarea = $this->reference(201, $old, ['filearea' => 'importzip']);

        $factory = lock_config::get_lock_factory('mod_smoothlingua_restorehold');
        $lock = $factory->get_lock('smoothlingua_restorehold:' . (202 % 64), 0);
        $this->assertNotFalse($lock);
        try {
            $this->execute_task();
            $fs = get_file_storage();
            $this->assertFalse($fs->get_file_by_id($orphan->get_id()));
            foreach ([$live, $foreign, $userfile, $otherarea] as $expected) {
                $actual = $fs->get_file_by_id($expected->get_id());
                $this->assertInstanceOf(stored_file::class, $actual);
                $this->assertSame('shared bytes', $actual->get_content());
            }
            $root = $fs->get_file(system::instance()->id, 'mod_smoothlingua', 'restorehold', 201, '/', '.');
            $this->assertInstanceOf(stored_file::class, $root);
        } finally {
            $lock->release();
        }
    }

    /** Старый запрос cron не расходует рабочее окно новой задачи. */
    public function test_old_cron_request_does_not_defer_reclaim(): void {
        $orphan = $this->reference(301, time() - 3 * DAYSECS);
        $this->execute_task(120.0);
        $this->assertFalse(get_file_storage()->get_file_by_id($orphan->get_id()));
    }

    /** Порция до 128 просмотренных записей продвигается мимо молодых файлов к старому остатку. */
    public function test_bounded_scan_resumes_at_expired_reference(): void {
        $now = time();
        // 127 файлов и корень одного itemid занимают первую страницу.
        for ($i = 1; $i <= 127; $i++) {
            $this->reference(401, $now, ['filename' => sprintf('%032x-%s', $i, sha1('shared bytes'))]);
        }
        $orphan = $this->reference(402, $now - 3 * DAYSECS);
        $this->execute_task();
        $fs = get_file_storage();
        $this->assertInstanceOf(stored_file::class, $fs->get_file_by_id($orphan->get_id()));
        $cursor = (int) get_config('mod_smoothlingua', 'restoreholdreclaimoffset');
        $this->assertGreaterThan(0, $cursor);
        $this->assertLessThanOrEqual(128, $cursor);

        // Даже если лимит времени остановил проход раньше лимита строк, новые запуски достигают хвоста.
        for ($i = 0; $i < 129 && $fs->get_file_by_id($orphan->get_id()) !== false; $i++) {
            $this->execute_task();
        }
        $this->assertFalse($fs->get_file_by_id($orphan->get_id()));
        $this->assertCount(128, $fs->get_area_files(system::instance()->id, 'mod_smoothlingua', 'restorehold', 401));
    }

    /** Задача после уборки один раз ставит порцию копирования в очередь, сохраняя позицию и остаток попыток. */
    public function test_recovery_requeues_due_copy_piece_once_after_reclaim(): void {
        global $DB;
        $this->setAdminUser();
        $old = time() - 3 * DAYSECS;
        $orphan = $this->reference(501, $old);
        $jobid = (int) $DB->insert_record('smoothlingua_import', [
            'userid' => get_admin()->id, 'draftitemid' => 51, 'zipname' => 'lesson.zip', 'zipbytes' => 256,
            'phase' => 'checking', 'status' => 'retrying', 'nextcheck' => $old, 'timecreated' => $old, 'timemodified' => $old,
        ]);
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $jobid, 'sortindex' => 1, 'phase' => 'copyzip', 'status' => 'retrying',
            'inputoffset' => 32, 'outputoffset' => 32, 'cursorstate' => 'multifill-v1',
            'failures' => 2, 'timemodified' => $old,
        ]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $pieceid, ['id' => $jobid]);

        $this->execute_task(120.0);
        $this->assertFalse(get_file_storage()->get_file_by_id($orphan->get_id()));
        $piece = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid, 'importid' => $jobid], '*', MUST_EXIST);
        $this->assertSame('multifill-v1', $piece->cursorstate);
        $this->assertSame(32, (int) $piece->inputoffset);
        $this->assertSame(32, (int) $piece->outputoffset);
        $this->assertSame(2, (int) $piece->failures);
        $this->assertSame($pieceid, (int) $DB->get_field('smoothlingua_import', 'activepieceid', ['id' => $jobid]));
        $tasks = manager::get_adhoc_tasks(process_import_piece::class);
        $this->assertCount(1, $tasks);
        $task = reset($tasks);
        $this->assertSame(['pieceid' => $pieceid], (array) $task->get_custom_data());
        $this->assertSame((int) $piece->taskid, (int) $task->get_id());
        $this->assertSame(3, $task->get_attempts_available());

        $this->execute_task();
        $tasks = manager::get_adhoc_tasks(process_import_piece::class);
        $this->assertCount(1, $tasks);
        $this->assertSame((int) $task->get_id(), (int) reset($tasks)->get_id());
    }

    /** Занятый курс откладывает свою очистку, не задерживая подтверждённую задачу другого курса. */
    public function test_scheduled_recovery_defers_only_the_locked_course(): void {
        global $DB;
        $this->setAdminUser();
        $busycourse = (int) $this->getDataGenerator()->create_course()->id;
        $othercourse = (int) $this->getDataGenerator()->create_course()->id;
        $busyjob = $this->request_history_removal($busycourse);
        $otherjob = $this->request_history_removal($othercourse);
        $lock = deletion_fence::lock_course($busycourse, 0, 30);
        $this->assertNotFalse($lock);
        try {
            $this->execute_task();
            $job = $DB->get_record('smoothlingua_import', ['id' => $busyjob], '*', MUST_EXIST);
            $this->assertSame('purging', $job->status);
            $this->assertSame('purged', $job->terminaltarget);
            $this->assertGreaterThan(time(), (int) $job->nextcheck);
            $this->assertTrue($DB->record_exists('smoothlingua_imp_piece', ['importid' => $busyjob]));
            $this->assertFalse($DB->record_exists('smoothlingua_import', ['id' => $otherjob]));
        } finally {
            $lock->release();
        }
        $DB->set_field('smoothlingua_import', 'nextcheck', time(), ['id' => $busyjob]);
        $this->execute_task();
        $this->execute_task();
        $this->assertFalse($DB->record_exists('smoothlingua_import', ['id' => $busyjob]));
        $this->assertFalse($DB->record_exists('smoothlingua_imp_piece', ['importid' => $busyjob]));
        $this->assertFalse($DB->record_exists('smoothlingua_imp_piece', ['importid' => $otherjob]));
        $this->assertTrue($DB->record_exists('course', ['id' => $busycourse]));
        $this->assertTrue($DB->record_exists('course', ['id' => $othercourse]));
    }

    /** Создаёт недавний завершённый журнал с квитанцией и подтверждает удаление штатной командой. */
    private function request_history_removal(int $courseid): int {
        global $DB;
        $author = (int) get_admin()->id;
        $finished = time() - 30;
        $id = (int) $DB->insert_record('smoothlingua_import', [
            'userid' => $author, 'courseid' => $courseid, 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'lesson.zip', 'zipbytes' => 128, 'phase' => 'cleaning', 'status' => 'done',
            'terminaltarget' => 'done', 'timecreated' => $finished - 1, 'timemodified' => $finished,
            'timefinished' => $finished, 'timecleaned' => $finished,
        ]);
        $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $id, 'sortindex' => 1, 'phase' => 'cleanzip', 'status' => 'done', 'timemodified' => $finished,
        ]);
        $this->assertSame('accepted', workflow::request_cleanup($id, $author));
        $DB->set_field('smoothlingua_import', 'nextcheck', time(), ['id' => $id]);
        return $id;
    }

    /**
     * Создаёт логическую ссылку с общими байтами и собственным временем создания через Moodle File API.
     *
     * @param int $itemid Идентификатор группы ссылок.
     * @param int $created Время создания ссылки.
     * @param array<string,int|string> $fields Отличия от служебного файла Restore.
     */
    private function reference(int $itemid, int $created, array $fields = []): stored_file {
        return get_file_storage()->create_file_from_string($fields + [
            'contextid' => system::instance()->id, 'component' => 'mod_smoothlingua', 'filearea' => 'restorehold',
            'itemid' => $itemid, 'filepath' => '/', 'filename' => str_repeat('a', 32) . '-' . sha1('shared bytes'),
            'timecreated' => $created,
        ], 'shared bytes');
    }

    /** Задаёт возраст отдельного запроса cron и возвращает часы процесса PHPUnit даже при исключении. */
    private function execute_task(float $elapsed = 0.0): void {
        $present = array_key_exists('REQUEST_TIME_FLOAT', $_SERVER);
        $previous = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - $elapsed;
        try {
            (new recover_imports())->execute();
        } finally {
            if ($present) {
                $_SERVER['REQUEST_TIME_FLOAT'] = $previous;
            } else {
                unset($_SERVER['REQUEST_TIME_FLOAT']);
            }
        }
    }
}
