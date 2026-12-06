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

use core\context\system as context_system;
use core\lock\lock_config;
use core\lock\lock_factory;
use core_user;
use moodle_exception;
use stdClass;
use Throwable;

/**
 * Восстанавливает прерванные порции и отменяет импорты удалённых курсов.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class recovery {
    /** @var int Число заданий в одной выборке сигналов. */
    private const int PAGE_SIZE = 8;

    /** @var int Максимальное число проверяемых заданий за один запуск. */
    private const int SCAN_LIMIT = 16;

    /** @var string Подтверждённая позиция обхода заданий удалённых курсов. */
    private const string DELETED_COURSE_CURSOR = 'recoverydeletedcourseafterid';

    /** @var int Окно запуска Core при ограничении процесса пятью секундами. */
    private const int START_GRACE = 10;

    /** @var int Число аварийных попыток одной серии. */
    private const int ATTEMPTS = 5;

    /** @var int Число жёстких остановок у одной подтверждённой позиции. */
    private const int INTERRUPTION_LIMIT = 3;

    /** @var array Состояния с правом на продолжение. */
    private const array ACTIVE = ['queued', 'running', 'retrying'];

    /** @var array Операции, допустимые после перехода к уборке. */
    private const array CLEANUP = ['cleantree', 'cleanstagecm', 'cleanreserve', 'cleanasset', 'cleanspool', 'cleanzip', 'finish'];

    /**
     * Проверяет ограниченную очередь сигналов восстановления.
     *
     * @param int $deadlinens Рабочий абсолютный дедлайн по hrtime в наносекундах.
     */
    public static function run(int $deadlinens): void {
        $now = hrtime(true);
        if ($now >= $deadlinens) {
            return;
        }
        $cutoff = time();
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        // Оставляем основную часть бюджета для восстановления действующих порций.
        self::recover_deleted_courses($factory, $now + intdiv($deadlinens - $now, 4));
        self::recover_due_pieces($factory, $cutoff, $deadlinens);
    }

    /**
     * Обходит одну страницу сохранённых ссылок на удалённые курсы.
     *
     * @param lock_factory $factory Фабрика блокировок импорта.
     * @param int $deadlinens Рабочий дедлайн обхода.
     */
    private static function recover_deleted_courses(lock_factory $factory, int $deadlinens): void {
        global $DB;

        if (hrtime(true) >= $deadlinens) {
            return;
        }
        $cursor = (int) get_config('mod_smoothlingua', self::DELETED_COURSE_CURSOR);
        $afterid = $cursor;
        $sql = "SELECT job.id, job.courseid
                  FROM {smoothlingua_import} job
                 WHERE job.id > :afterid AND job.courseid > 0
                   AND NOT EXISTS (SELECT 1 FROM {course} c WHERE c.id = job.courseid)
                   AND (job.status IN (:done, :failed) OR job.phase <> :cleaning
                        OR job.terminaltarget IS NULL OR job.terminaltarget <> :failuretarget)
              ORDER BY job.id ASC";
        $jobs = $DB->get_records_sql($sql, [
            'afterid' => $cursor, 'done' => 'done', 'failed' => 'failed', 'cleaning' => 'cleaning', 'failuretarget' => 'failed',
        ], 0, self::PAGE_SIZE);
        try {
            foreach ($jobs as $job) {
                if (hrtime(true) >= $deadlinens) {
                    return;
                }
                $afterid = (int) $job->id;
                $lock = $factory->get_lock('job:' . $afterid, 0, 15);
                if ($lock === false) {
                    // Ссылка сохраняется. Повтор после обхода пропустит вперёд другие задания.
                    continue;
                }
                try {
                    if (hrtime(true) >= $deadlinens) {
                        return;
                    }
                    self::reconcile_deleted_course($afterid, (int) $job->courseid);
                } finally {
                    $lock->release();
                }
            }
            if (count($jobs) < self::PAGE_SIZE) {
                $afterid = 0;
            }
        } finally {
            if ($afterid !== $cursor) {
                set_config(self::DELETED_COURSE_CURSOR, (string) $afterid, 'mod_smoothlingua');
            }
        }
    }

    /**
     * Запрещает публикацию или отвязывает завершённую историю под блокировкой задания.
     *
     * @param int $importid Задание, на которое получена блокировка.
     * @param int $courseid Удалённый курс из выборки.
     */
    private static function reconcile_deleted_course(int $importid, int $courseid): void {
        global $DB;

        $job = $DB->get_record(
            'smoothlingua_import',
            ['id' => $importid, 'courseid' => $courseid],
            'id, status, phase, terminaltarget',
        );
        if ($job === false) {
            return;
        }
        if (in_array($job->status, ['done', 'failed'], true)) {
            // Сохраняем ID курса до конца уборки для проверок принадлежности её объектов.
            $DB->set_field_select(
                'smoothlingua_import',
                'courseid',
                null,
                'id = :id AND courseid = :courseid AND NOT EXISTS (SELECT 1 FROM {course} WHERE id = :missingcourse)',
                ['id' => $importid, 'courseid' => $courseid, 'missingcourse' => $courseid],
            );
        } else if ($job->phase !== 'cleaning' || $job->terminaltarget !== 'failed') {
            workflow::cancel_deleted_course_job($importid, $courseid);
        }
    }

    /**
     * Обходит очередь сигналов активных порций в пределах общего бюджета.
     *
     * @param lock_factory $factory Фабрика блокировок импорта.
     * @param int $cutoff Верхняя граница сигналов текущего обхода.
     * @param int $deadlinens Рабочий дедлайн обхода.
     */
    private static function recover_due_pieces(lock_factory $factory, int $cutoff, int $deadlinens): void {
        global $DB;

        $aftertime = PHP_INT_MIN;
        $afterid = 0;
        for ($count = 0; $count < self::SCAN_LIMIT && hrtime(true) < $deadlinens; $count += count($jobs)) {
            $jobs = $DB->get_records_select(
                'smoothlingua_import',
                'nextcheck <= :cutoff AND (nextcheck > :aftertime OR (nextcheck = :sametime AND id > :afterid))',
                ['cutoff' => $cutoff, 'aftertime' => $aftertime, 'sametime' => $aftertime, 'afterid' => $afterid],
                'nextcheck ASC, id ASC',
                'id, nextcheck',
                0,
                self::PAGE_SIZE,
            );
            foreach ($jobs as $job) {
                if (hrtime(true) >= $deadlinens) {
                    return;
                }
                $aftertime = (int) $job->nextcheck;
                $afterid = (int) $job->id;
                $lock = $factory->get_lock('job:' . $afterid, 0, 15);
                if ($lock === false) {
                    continue;
                }
                try {
                    if (hrtime(true) >= $deadlinens) {
                        return;
                    }
                    self::reconcile($afterid, $cutoff);
                } finally {
                    $lock->release();
                }
            }
            if (count($jobs) < self::PAGE_SIZE) {
                return;
            }
        }
    }

    /**
     * Перечитывает сигнал, порцию и исполнителя под блокировкой задания.
     *
     * @param int $importid Задание, на которое получена блокировка.
     * @param int $cutoff Верхняя граница сигналов текущего обхода.
     */
    private static function reconcile(int $importid, int $cutoff): void {
        global $DB;

        $job = $DB->get_record(
            'smoothlingua_import',
            ['id' => $importid],
            'id, nextcheck, activepieceid, status, phase, terminaltarget, userid, courseid, zipname',
        );
        if ($job === false || $job->nextcheck === null || (int) $job->nextcheck > $cutoff) {
            return;
        }
        $piece = self::active_piece($job);
        if ($piece === null) {
            $DB->set_field('smoothlingua_import', 'nextcheck', null, ['id' => $importid]);
            return;
        }

        $now = time();
        $task = queue::find((int) $piece->id, (int) $piece->taskid);
        $started = (int) ($task->timestarted ?? 0);
        if ($started > $now - self::START_GRACE) {
            $DB->set_field('smoothlingua_import', 'nextcheck', $started + self::START_GRACE, ['id' => $importid]);
            return;
        }
        $remaining = isset($task->attemptsavailable) ? (int) $task->attemptsavailable : self::ATTEMPTS;
        $remaining = min($remaining, self::ATTEMPTS - (int) $piece->failures);
        if ($remaining > 0 && $task !== null && $started === 0) {
            $nextruntime = (int) $task->nextruntime;
            $nextcheck = $nextruntime > $now ? $nextruntime : $now + self::START_GRACE;
            $DB->set_field('smoothlingua_import', 'nextcheck', $nextcheck, ['id' => $importid]);
            return;
        }

        self::recover_piece($job, $piece, $remaining, $now);
    }

    /**
     * Разрешает только текущую незавершённую порцию из области задания.
     *
     * @param stdClass $job Запись задания под блокировкой.
     * @return stdClass|null Разрешённая порция либо отсутствие работы.
     */
    private static function active_piece(stdClass $job): ?stdClass {
        global $DB;

        $cleaning = $job->phase === 'cleaning';
        if ($job->activepieceid === null || !in_array($job->status, self::ACTIVE, true)
                || (!$cleaning && $job->terminaltarget !== null)) {
            return null;
        }
        $piece = $DB->get_record(
            'smoothlingua_imp_piece',
            ['id' => $job->activepieceid, 'importid' => $job->id],
            'id, taskid, status, phase, failures, operationstarted, interruptions, importlessonid, planscopeid',
        );
        if ($piece === false || !in_array($piece->status, self::ACTIVE, true)
                || $cleaning !== in_array($piece->phase, self::CLEANUP, true)) {
            return null;
        }
        return $piece;
    }

    /**
     * Атомарно учитывает жёсткое прерывание и меняет исполнителя или состояние.
     *
     * @param stdClass $job Задание под блокировкой.
     * @param stdClass $piece Действующая порция с неизменным курсором.
     * @param int $remaining Сохранившийся предел аварийных попыток.
     * @param int $now Время проверки.
     */
    private static function recover_piece(stdClass $job, stdClass $piece, int $remaining, int $now): void {
        global $DB;

        $interrupted = (int) $piece->operationstarted === 1;
        $interruptions = (int) $piece->interruptions + (int) $interrupted;
        $code = match (true) {
            $interrupted && $interruptions >= self::INTERRUPTION_LIMIT => 'operationinterrupted',
            $remaining <= 0 => 'importretryexhausted',
            default => self::actor_failure($job, $piece->phase),
        };
        $diagnostic = $code === null ? [] : self::diagnostic($job, $piece);
        $transaction = $DB->start_delegated_transaction();
        try {
            if ($interrupted) {
                $DB->update_record('smoothlingua_imp_piece', [
                    'id' => $piece->id, 'operationstarted' => 0, 'interruptions' => $interruptions,
                ]);
            }
            if ($code !== null) {
                workflow::fail((int) $piece->id, $code, $diagnostic);
            } else {
                self::replace_task((int) $job->id, (int) $piece->id, $remaining, $now);
            }
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Выдаёт новый ID Moodle в транзакции вызывающего, сохраняя позицию и счётчики.
     *
     * @param int $importid Задание под блокировкой.
     * @param int $pieceid Действующая порция.
     * @param int $remaining Доступные аварийные попытки.
     * @param int $now Время постановки.
     */
    private static function replace_task(int $importid, int $pieceid, int $remaining, int $now): void {
        global $DB;

        $taskid = queue::enqueue($pieceid, 0, $remaining);
        $DB->update_record('smoothlingua_imp_piece', [
            'id' => $pieceid,
            'taskid' => $taskid,
            'status' => 'retrying',
            'timemodified' => $now,
        ]);
        $DB->update_record('smoothlingua_import', [
            'id' => $importid,
            'status' => 'retrying',
            'nextcheck' => $now + self::START_GRACE,
            'timemodified' => $now,
        ]);
    }

    /**
     * Проверяет инициатора перед выдачей новой задачи для защищённой операции.
     *
     * @param stdClass $job Запись задания с сохранённым инициатором.
     * @param string $operation Операция активной порции.
     * @return string|null Диагноз либо допуск к повторной постановке.
     */
    private static function actor_failure(stdClass $job, string $operation): ?string {
        if ($job->phase === 'cleaning' && ($operation !== 'finish' || $job->terminaltarget !== 'done')) {
            return null;
        }
        $userid = (int) $job->userid;
        $actor = $userid > 0 ? core_user::get_user($userid, 'id, username, deleted, confirmed, suspended, auth') : false;
        if ($actor === false) {
            return 'importactorunavailable';
        }
        try {
            core_user::require_active_user($actor, true, true);
        } catch (moodle_exception $exception) {
            if (!in_array($exception->errorcode, [
                'invaliduser', 'userdeleted', 'usernotconfirmed', 'guestsarenotallowed', 'suspended',
            ], true)) {
                throw $exception;
            }
            return 'importactorunavailable';
        }
        // Права на ресурсы курса проверяет порция под соответствующими блокировками.
        $context = context_system::instance();
        if (!has_capability('moodle/site:config', $context, $userid)
                || !has_capability('mod/smoothlingua:import', $context, $userid)) {
            return 'importpermissiondenied';
        }
        return null;
    }

    /**
     * Привязывает диагноз только к записи ZIP и месту текущего задания.
     *
     * @param stdClass $job Запись задания под блокировкой.
     * @param stdClass $piece Действующая порция.
     * @return array{operation:string,entryname:?string,subjectid:int} Параметры диагностики.
     */
    private static function diagnostic(stdClass $job, stdClass $piece): array {
        global $DB;

        $entryname = match ($piece->phase) {
            'copyzip', 'zipindex' => $job->zipname,
            'extractmanifest', 'buildplan', 'manifest' => 'manifest.json',
            default => $piece->importlessonid === null ? null : $DB->get_field('smoothlingua_imp_lesson', 'entryname', [
                'id' => $piece->importlessonid,
                'importid' => $job->id,
            ]),
        };
        return [
            'operation' => $piece->phase,
            'entryname' => is_string($entryname) ? $entryname : null,
            'subjectid' => (int) ($piece->planscopeid ?? $job->courseid ?? $job->id),
        ];
    }
}
