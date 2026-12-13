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
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\observer;
use moodle_exception;
use stdClass;
use Throwable;

/**
 * Восстанавливает прерванные порции и очищает устаревшие связи курсов.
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

    /** @var string Подтверждённая позиция обхода курсов с устаревшими связями. */
    private const string COURSE_LINK_CURSOR = 'recoverylinksaftercourseid';

    /** @var string Предикат отсутствующего физического раздела плана p. */
    private const string MISSING_PLAN_SECTION = 'p.sectionid IS NOT NULL AND cs.id IS NULL';

    /** @var string Предикат отсутствующей привязки плана p. */
    private const string MISSING_PLAN_SCOPE = 'p.scopeid IS NOT NULL AND s.id IS NULL';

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
        $budget = $deadlinens - $now;
        try {
            self::recover_deleted_courses($factory, $now + intdiv($budget, 8));
        } finally {
            try {
                self::recover_course_links($now + intdiv($budget, 4));
            } finally {
                self::recover_due_pieces($factory, $cutoff, $deadlinens);
            }
        }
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
        $cursor = max(0, (int) get_config('mod_smoothlingua', self::DELETED_COURSE_CURSOR));
        $afterid = $cursor;
        $DB->mark_tables_for_primary(
            'smoothlingua_import',
            'smoothlingua_imp_scope',
            'smoothlingua_imp_lesson',
            'smoothlingua_scope',
            'smoothlingua_lesson',
            'smoothlingua_content',
            'smoothlingua',
            'course',
            'course_sections',
            'course_modules',
            'context',
        );
        $jobs = self::deleted_course_jobs($cursor);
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
                    $courseid = $job->courseid === null ? null : (int) $job->courseid;
                    self::reconcile_deleted_course($afterid, $courseid, $deadlinens);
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
     * Выбирает задания с удалённым курсом и старые терминальные планы без курса.
     *
     * @param int $afterid Подтверждённая позиция обхода заданий.
     * @return stdClass[] Страница заданий в порядке ID.
     */
    private static function deleted_course_jobs(int $afterid): array {
        global $DB;

        $missingsection = self::MISSING_PLAN_SECTION;
        $missingscope = self::MISSING_PLAN_SCOPE;
        $sql = "SELECT j.id, j.courseid
                  FROM {smoothlingua_import} j
                 WHERE j.id > :afterid
                   AND ((j.courseid > 0
                         AND NOT EXISTS (SELECT 1 FROM {course} c WHERE c.id = j.courseid)
                         AND (j.status IN (:done, :failed) OR j.phase <> :cleaning
                              OR j.terminaltarget IS NULL OR j.terminaltarget <> :failuretarget))
                        OR (j.courseid IS NULL AND j.status IN (:olddone, :oldfailed)
                            AND EXISTS (SELECT 1 FROM {smoothlingua_imp_scope} p
                                   LEFT JOIN {course_sections} cs ON cs.id = p.sectionid
                                   LEFT JOIN {smoothlingua_scope} s ON s.id = p.scopeid
                                        WHERE p.importid = j.id AND (($missingsection) OR ($missingscope)))))
              ORDER BY j.id ASC";
        $params = [
            'afterid' => $afterid,
            'done' => 'done',
            'failed' => 'failed',
            'cleaning' => 'cleaning',
            'failuretarget' => 'failed',
            'olddone' => 'done',
            'oldfailed' => 'failed',
        ];
        return $DB->get_records_sql($sql, $params, 0, self::PAGE_SIZE);
    }

    /**
     * Запрещает публикацию или отвязывает завершённую историю под блокировкой задания.
     *
     * @param int $importid Задание, на которое получена блокировка.
     * @param int|null $courseid Удалённый курс либо отсутствие ссылки на курс.
     * @param int $deadlinens Рабочий дедлайн обхода.
     */
    private static function reconcile_deleted_course(int $importid, ?int $courseid, int $deadlinens): void {
        global $DB;

        $job = $DB->get_record('smoothlingua_import', ['id' => $importid, 'courseid' => $courseid], 'id, status');
        if ($job === false || hrtime(true) >= $deadlinens) {
            return;
        }
        if ($courseid === null) {
            self::repair_terminal_job($importid, null);
            return;
        }
        if ($job->status !== 'done' && $job->status !== 'failed') {
            workflow::cancel_deleted_course_job($importid, $courseid);
            return;
        }

        $courselock = deletion_fence::lock_course($courseid, 0, 15);
        if ($courselock === false) {
            return;
        }
        try {
            if (hrtime(true) < $deadlinens) {
                self::repair_terminal_job($importid, $courseid);
            }
        } finally {
            $courselock->release();
        }
    }

    /**
     * Снимает ссылки одной порции завершённого задания и сохраняет курс для живых связей.
     *
     * @param int $importid Задание под его блокировкой.
     * @param int|null $courseid Известный курс под course lock либо отсутствие ссылки.
     */
    private static function repair_terminal_job(int $importid, ?int $courseid): void {
        global $DB;

        $job = $DB->get_record(
            'smoothlingua_import',
            ['id' => $importid, 'courseid' => $courseid],
            'id, status, activepieceid',
        );
        if ($job === false || $job->activepieceid !== null || !in_array($job->status, ['done', 'failed'], true)
                || ($courseid !== null && $DB->record_exists('course', ['id' => $courseid]))) {
            return;
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            self::detach_plan_sections($importid, $courseid);
            if ($courseid !== null) {
                self::detach_plan_lessons($importid, $courseid);
                self::detach_job_course($importid);
            }
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Снимает отдельно отсутствующий раздел и отсутствующую привязку плана.
     *
     * @param int $importid Точное задание под его блокировкой.
     * @param int|null $courseid Курс, в котором должен находиться раздел, если владелец известен.
     */
    private static function detach_plan_sections(int $importid, ?int $courseid): void {
        global $DB;

        $sectioncourse = $courseid === null ? '' : ' AND cs.course = :courseid';
        $params = ['importid' => $importid];
        if ($courseid !== null) {
            $params['courseid'] = $courseid;
        }
        $missingsection = self::MISSING_PLAN_SECTION;
        $missingscope = self::MISSING_PLAN_SCOPE;
        $sql = "SELECT p.id, CASE WHEN $missingsection THEN 1 ELSE 0 END AS detachsection,
                             CASE WHEN $missingscope THEN 1 ELSE 0 END AS detachscope
                  FROM {smoothlingua_imp_scope} p
             LEFT JOIN {course_sections} cs ON cs.id = p.sectionid$sectioncourse
             LEFT JOIN {smoothlingua_scope} s ON s.id = p.scopeid
                 WHERE p.importid = :importid AND (($missingsection) OR ($missingscope))
              ORDER BY p.id ASC";
        foreach ($DB->get_records_sql($sql, $params, 0, self::PAGE_SIZE) as $plan) {
            $changes = ['id' => $plan->id];
            if ((int) $plan->detachsection === 1) {
                $changes['sectionid'] = null;
            }
            if ((int) $plan->detachscope === 1) {
                $changes['scopeid'] = null;
            }
            $DB->update_record('smoothlingua_imp_scope', $changes);
        }
    }

    /**
     * Отвязывает исчезнувшие объекты планов завершённого задания.
     *
     * @param int $importid Точное задание под его блокировкой.
     * @param int $courseid Удалённый курс под его блокировкой.
     */
    private static function detach_plan_lessons(int $importid, int $courseid): void {
        global $DB;

        // Пока маркер существует, его обрабатывает владелец нативной уборки.
        $missingcm = 'p.cmid IS NOT NULL AND cm.id IS NULL AND cx.id IS NULL AND sm.id IS NULL';
        $missinglesson = 'p.lessonid IS NOT NULL AND l.id IS NULL';
        $missingcontent = 'p.previouscontentid IS NOT NULL AND rev.id IS NULL';
        $sql = "SELECT DISTINCT p.id, CASE WHEN $missingcm THEN 1 ELSE 0 END AS detachcm,
                             CASE WHEN $missinglesson THEN 1 ELSE 0 END AS detachlesson,
                             CASE WHEN $missingcontent THEN 1 ELSE 0 END AS detachcontent
                  FROM {smoothlingua_imp_lesson} p
             LEFT JOIN {course_modules} cm ON cm.id = p.cmid
             LEFT JOIN {context} cx ON cx.contextlevel = :modulelevel AND cx.instanceid = p.cmid
             LEFT JOIN {smoothlingua} sm ON sm.course = :courseid AND sm.deletioncmid = p.cmid
             LEFT JOIN {smoothlingua_lesson} l ON l.id = p.lessonid
             LEFT JOIN {smoothlingua_content} rev ON rev.id = p.previouscontentid
                 WHERE p.importid = :importid AND (($missingcm) OR ($missinglesson) OR ($missingcontent))
              ORDER BY p.id ASC";
        $params = ['importid' => $importid, 'courseid' => $courseid, 'modulelevel' => CONTEXT_MODULE];
        foreach ($DB->get_records_sql($sql, $params, 0, self::PAGE_SIZE) as $plan) {
            $changes = ['id' => $plan->id];
            if ((int) $plan->detachcm === 1) {
                $changes['cmid'] = null;
            }
            if ((int) $plan->detachlesson === 1) {
                $changes['lessonid'] = null;
            }
            if ((int) $plan->detachcontent === 1) {
                $changes['previouscontentid'] = null;
            }
            $DB->update_record('smoothlingua_imp_lesson', $changes);
        }
    }

    /**
     * Отвязывает удалённый курс после завершения уборки ссылок плана.
     *
     * @param int $importid Терминальное задание под блокировкой задания и курса.
     */
    private static function detach_job_course(int $importid): void {
        global $DB;

        $params = ['importid' => $importid];
        if ($DB->record_exists_select(
            'smoothlingua_imp_scope',
            'importid = :importid AND (sectionid IS NOT NULL OR scopeid IS NOT NULL)',
            $params,
        ) || $DB->record_exists_select(
            'smoothlingua_imp_lesson',
            'importid = :importid AND (cmid IS NOT NULL OR lessonid IS NOT NULL OR previouscontentid IS NOT NULL)',
            $params,
        )) {
            return;
        }
        $DB->set_field('smoothlingua_import', 'courseid', null, ['id' => $importid]);
    }

    /**
     * Обходит независимую страницу курсов с доказанно устаревшими связями.
     *
     * @param int $deadlinens Рабочий дедлайн обхода.
     */
    private static function recover_course_links(int $deadlinens): void {
        if (hrtime(true) >= $deadlinens) {
            return;
        }
        $cursor = max(0, (int) get_config('mod_smoothlingua', self::COURSE_LINK_CURSOR));
        $afterid = $cursor;
        $courses = self::courses_with_dangling_links($cursor);
        try {
            foreach ($courses as $course) {
                if (hrtime(true) >= $deadlinens) {
                    return;
                }
                $afterid = (int) $course->courseid;
                // Наблюдатель сам берёт блокировки, а пропущенный курс останется в выборке следующего оборота.
                observer::repair_course_links($afterid, self::PAGE_SIZE);
            }
            if (count($courses) < self::PAGE_SIZE) {
                $afterid = 0;
            }
        } finally {
            if ($afterid !== $cursor) {
                set_config(self::COURSE_LINK_CURSOR, (string) $afterid, 'mod_smoothlingua');
            }
        }
    }

    /**
     * Ищет курсы по независимым признакам отсутствия нативных объектов и их привязок.
     *
     * @param int $afterid Подтверждённая позиция обхода курсов.
     * @return stdClass[] Страница различных курсов в порядке ID.
     */
    private static function courses_with_dangling_links(int $afterid): array {
        global $DB;

        $DB->mark_tables_for_primary(
            'smoothlingua',
            'smoothlingua_coursecfg',
            'smoothlingua_reviewwork',
            'smoothlingua_peerrule',
            'smoothlingua_scope',
            'smoothlingua_lesson',
            'smoothlingua_imp_scope',
            'smoothlingua_import',
            'course',
            'course_sections',
            'course_modules',
            'context',
            'subsection',
            'modules',
        );
        $unplacedscopes = self::courses_with_dangling_scopes_sql();
        $missingsection = self::MISSING_PLAN_SECTION;
        $missingscope = self::MISSING_PLAN_SCOPE;
        $sql = "SELECT sm.course AS courseid
                  FROM {smoothlingua} sm
                 WHERE sm.course > :aftermarker AND sm.deletioncmid > 0
                   AND NOT EXISTS (SELECT 1 FROM {course_modules} cm WHERE cm.id = sm.deletioncmid)
                   AND NOT EXISTS (SELECT 1 FROM {context} cx
                                    WHERE cx.contextlevel = :modulelevel AND cx.instanceid = sm.deletioncmid)
                 UNION
                SELECT cfg.courseid
                  FROM {smoothlingua_coursecfg} cfg
                 WHERE cfg.courseid > :aftercfg AND NOT EXISTS (SELECT 1 FROM {course} c WHERE c.id = cfg.courseid)
                 UNION
                SELECT w.courseid
                  FROM {smoothlingua_reviewwork} w
                 WHERE w.courseid > :afterreview AND NOT EXISTS (SELECT 1 FROM {course} c WHERE c.id = w.courseid)
                 UNION
                SELECT peer.courseid
                  FROM {smoothlingua_peerrule} peer
                 WHERE peer.courseid > :afterpeer
                   AND (NOT EXISTS (SELECT 1 FROM {course} c WHERE c.id = peer.courseid)
                        OR (peer.scopekind = :peersection
                            AND NOT EXISTS (SELECT 1 FROM {course_sections} cs WHERE cs.id = peer.scopeid)))
                 UNION
                $unplacedscopes
                 UNION
                SELECT j.courseid
                  FROM {smoothlingua_imp_scope} p
                  JOIN {smoothlingua_import} j ON j.id = p.importid
             LEFT JOIN {course_sections} cs ON cs.id = p.sectionid AND cs.course = j.courseid
             LEFT JOIN {smoothlingua_scope} s ON s.id = p.scopeid
                 WHERE j.courseid > :afterplan AND (($missingsection) OR ($missingscope))
              ORDER BY courseid ASC";
        $params = [
            'aftermarker' => $afterid,
            'modulelevel' => CONTEXT_MODULE,
            'aftercfg' => $afterid,
            'afterpeer' => $afterid,
            'afterreview' => $afterid,
            'peersection' => 'section',
            'afterscope' => $afterid,
            'sectionkind' => 'section',
            'component' => 'mod_subsection',
            'subsection' => 'subsection',
            'afterplan' => $afterid,
        ];
        return $DB->get_records_sql($sql, $params, 0, self::PAGE_SIZE);
    }

    /**
     * Выбирает курсы с устаревшим физическим размещением постоянной привязки.
     *
     * @return string Ветвь общей выборки курсов, без записи в нативные таблицы.
     */
    private static function courses_with_dangling_scopes_sql(): string {
        // Удаление выполняет наблюдатель после повторной проверки этого родителя под блокировкой.
        $subsectionmoved = "cs.component = :component
                        AND EXISTS (SELECT 1 FROM {subsection} sub
                                      JOIN {course_modules} cm ON cm.instance = sub.id AND cm.course = sub.course
                                      JOIN {modules} m ON m.id = cm.module AND m.name = :subsection
                                     WHERE sub.id = cs.itemid AND sub.course = cs.course AND cm.section <> ps.id
                                       AND NOT EXISTS (SELECT 1 FROM {course_modules} othercm
                                                        WHERE othercm.module = cm.module
                                                          AND othercm.instance = cm.instance
                                                          AND othercm.id <> cm.id))
                        AND NOT EXISTS (SELECT 1 FROM {course_sections} othercs
                                         WHERE othercs.component = cs.component AND othercs.itemid = cs.itemid
                                           AND othercs.id <> cs.id)";
        return "SELECT s.courseid
                  FROM {smoothlingua_scope} s
             LEFT JOIN {course} c ON c.id = s.courseid
             LEFT JOIN {course_sections} cs ON cs.id = s.sectionid AND cs.course = s.courseid
             LEFT JOIN {smoothlingua_scope} p ON p.id = s.parentid AND p.courseid = s.courseid
             LEFT JOIN {course_sections} ps ON ps.id = p.sectionid AND ps.course = s.courseid
                 WHERE s.courseid > :afterscope
                   AND (c.id IS NULL OR cs.id IS NULL OR (s.parentid IS NOT NULL AND ps.id IS NULL)
                        OR (s.kind = :sectionkind AND (s.parentid IS NULL OR ($subsectionmoved))))
                   AND NOT EXISTS (SELECT 1 FROM {smoothlingua_scope} child
                                    WHERE child.parentid = s.id AND child.courseid = s.courseid AND child.id <> s.id)";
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
