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
use dml_exception;
use file_exception;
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

    /** @var array Состояния с правом на продолжение. */
    private const array ACTIVE = ['queued', 'running', 'retrying'];

    /** @var string Позиция обхода активных заданий без сигнала. */
    private const string UNSIGNALED_CURSOR = 'recoveryunsignaledafterid';

    /** @var string Позиция обхода удаляемой истории. */
    private const string PURGE_CURSOR = 'recoverypurgeafterid';

    /** @var int Допуск отсутствия продвижения при удалении истории. */
    private const int PURGE_WAIT = 1800;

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
                try {
                    self::recover_due_pieces($factory, $cutoff, $now + intdiv($budget, 2));
                } finally {
                    try {
                        self::recover_by_id($factory, self::UNSIGNALED_CURSOR, $cutoff, $now + intdiv($budget * 3, 4));
                    } finally {
                        self::recover_by_id($factory, self::PURGE_CURSOR, $cutoff, $deadlinens);
                    }
                }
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
                         AND (j.status IN (:done, :failed, :purging, :paused)
                              OR (j.status <> :blocked AND (j.terminaltarget IS NULL
                                  OR j.terminaltarget NOT IN (:failuretarget, :purgetarget)))))
                        OR (j.courseid IS NULL AND j.status IN (:olddone, :oldfailed, :oldpurging)
                            AND EXISTS (SELECT 1 FROM {smoothlingua_imp_scope} p
                                   LEFT JOIN {course_sections} cs ON cs.id = p.sectionid
                                   LEFT JOIN {smoothlingua_scope} s ON s.id = p.scopeid
                                        WHERE p.importid = j.id AND (($missingsection) OR ($missingscope)))))
              ORDER BY j.id ASC";
        $params = [
            'afterid' => $afterid,
            'done' => 'done',
            'failed' => 'failed',
            'purging' => 'purging',
            'paused' => 'paused',
            'blocked' => 'cleanupblocked',
            'purgetarget' => 'purged',
            'failuretarget' => 'failed',
            'olddone' => 'done',
            'oldfailed' => 'failed',
            'oldpurging' => 'purging',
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

        $DB->mark_tables_for_primary('smoothlingua_import');
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid, 'courseid' => $courseid], 'id, status');
        if ($job === false || hrtime(true) >= $deadlinens) {
            return;
        }
        if ($courseid === null) {
            self::repair_terminal_job($importid, null);
            return;
        }
        if (!in_array($job->status, ['done', 'failed', 'purging'], true)) {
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

        $DB->mark_tables_for_primary('smoothlingua_import', 'course');
        $job = $DB->get_record(
            'smoothlingua_import',
            ['id' => $importid, 'courseid' => $courseid],
            'id, status, activepieceid',
        );
        if ($job === false || $job->activepieceid !== null || !in_array($job->status, ['done', 'failed', 'purging'], true)
                || ($courseid !== null && $DB->record_exists('course', ['id' => $courseid]))) {
            return;
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            $sectionschanged = self::detach_plan_sections($importid);
            $lessonschanged = false;
            $coursechanged = false;
            if ($courseid !== null) {
                $lessonschanged = self::detach_plan_lessons($importid);
                $coursechanged = self::detach_job_course($importid);
            }
            if ($job->status === 'purging' && ($sectionschanged || $lessonschanged || $coursechanged)) {
                $DB->set_field('smoothlingua_import', 'timemodified', time(), ['id' => $importid]);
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
     * @return bool Снята хотя бы одна связь.
     */
    private static function detach_plan_sections(int $importid): bool {
        global $DB;

        // Раздел другого курса остаётся живой ссылкой и не считается исчезнувшим.
        $DB->mark_tables_for_primary('smoothlingua_imp_scope', 'course_sections', 'smoothlingua_scope');
        $missingsection = self::MISSING_PLAN_SECTION;
        $missingscope = self::MISSING_PLAN_SCOPE;
        $sql = "SELECT p.id, CASE WHEN $missingsection THEN 1 ELSE 0 END AS detachsection,
                             CASE WHEN $missingscope THEN 1 ELSE 0 END AS detachscope
                  FROM {smoothlingua_imp_scope} p
             LEFT JOIN {course_sections} cs ON cs.id = p.sectionid
             LEFT JOIN {smoothlingua_scope} s ON s.id = p.scopeid
                 WHERE p.importid = :importid AND (($missingsection) OR ($missingscope))
              ORDER BY p.id ASC";
        $plans = $DB->get_records_sql($sql, ['importid' => $importid], 0, self::PAGE_SIZE);
        foreach ($plans as $plan) {
            $changes = ['id' => $plan->id];
            if ((int) $plan->detachsection === 1) {
                $changes['sectionid'] = null;
            }
            if ((int) $plan->detachscope === 1) {
                $changes['scopeid'] = null;
            }
            $DB->update_record('smoothlingua_imp_scope', $changes);
        }
        return $plans !== [];
    }

    /**
     * Отвязывает исчезнувшие объекты планов завершённого задания.
     *
     * @param int $importid Точное задание под его блокировкой.
     * @return bool Снята хотя бы одна связь.
     */
    private static function detach_plan_lessons(int $importid): bool {
        global $DB;

        $DB->mark_tables_for_primary(
            'smoothlingua_imp_lesson', 'smoothlingua_lesson', 'smoothlingua_content', 'smoothlingua',
            'smoothlingua_node', 'course_modules', 'context',
        );
        // Пока маркер существует, его обрабатывает владелец нативной уборки.
        $missingcm = 'p.cmid IS NOT NULL AND cm.id IS NULL AND cx.id IS NULL AND sm.id IS NULL';
        $missinglesson = 'p.lessonid IS NOT NULL AND l.id IS NULL
            AND NOT EXISTS (SELECT 1 FROM {smoothlingua} carrier WHERE carrier.lessonid = p.lessonid)
            AND NOT EXISTS (SELECT 1 FROM {smoothlingua_content} c WHERE c.lessonid = p.lessonid OR c.importlessonid = p.id)
            AND NOT EXISTS (SELECT 1 FROM {smoothlingua_node} n WHERE n.lessonid = p.lessonid)';
        $missingcontent = 'p.previouscontentid IS NOT NULL AND rev.id IS NULL';
        $sql = "SELECT DISTINCT p.id, CASE WHEN $missingcm THEN 1 ELSE 0 END AS detachcm,
                             CASE WHEN $missinglesson THEN 1 ELSE 0 END AS detachlesson,
                             CASE WHEN $missingcontent THEN 1 ELSE 0 END AS detachcontent
                  FROM {smoothlingua_imp_lesson} p
             LEFT JOIN {course_modules} cm ON cm.id = p.cmid
             LEFT JOIN {context} cx ON cx.contextlevel = :modulelevel AND cx.instanceid = p.cmid
             LEFT JOIN {smoothlingua} sm ON sm.deletioncmid = p.cmid
             LEFT JOIN {smoothlingua_lesson} l ON l.id = p.lessonid
             LEFT JOIN {smoothlingua_content} rev ON rev.id = p.previouscontentid
                 WHERE p.importid = :importid AND (($missingcm) OR ($missinglesson) OR ($missingcontent))
              ORDER BY p.id ASC";
        $params = ['importid' => $importid, 'modulelevel' => CONTEXT_MODULE];
        $plans = $DB->get_records_sql($sql, $params, 0, self::PAGE_SIZE);
        foreach ($plans as $plan) {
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
        return $plans !== [];
    }

    /**
     * Отвязывает удалённый курс после завершения уборки ссылок плана.
     *
     * @param int $importid Терминальное задание под блокировкой задания и курса.
     * @return bool Снята связь с курсом.
     */
    private static function detach_job_course(int $importid): bool {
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
            return false;
        }
        $DB->set_field('smoothlingua_import', 'courseid', null, ['id' => $importid]);
        return true;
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
            'smoothlingua_reviewnotice',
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
                SELECT n.courseid
                  FROM {smoothlingua_reviewnotice} n
                 WHERE n.courseid > :afterreviewnotice AND NOT EXISTS (SELECT 1 FROM {course} c WHERE c.id = n.courseid)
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
             LEFT JOIN {course_sections} cs ON cs.id = p.sectionid
             LEFT JOIN {smoothlingua_scope} s ON s.id = p.scopeid
                 WHERE j.courseid > :afterplan AND (($missingsection) OR ($missingscope))
              ORDER BY courseid ASC";
        $params = [
            'aftermarker' => $afterid,
            'modulelevel' => CONTEXT_MODULE,
            'aftercfg' => $afterid,
            'afterpeer' => $afterid,
            'afterreview' => $afterid,
            'afterreviewnotice' => $afterid,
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

        $DB->mark_tables_for_primary('smoothlingua_import', 'smoothlingua_imp_piece');
        $aftertime = 0;
        $afterid = 0;
        for ($count = 0; $count < self::SCAN_LIMIT && hrtime(true) < $deadlinens; $count += count($jobs)) {
            $jobs = $DB->get_records_select(
                'smoothlingua_import',
                'status IN (:queued, :running, :retrying) AND nextcheck <= :cutoff
                    AND (nextcheck > :aftertime OR (nextcheck = :sametime AND id > :afterid))',
                ['cutoff' => $cutoff, 'aftertime' => $aftertime, 'sametime' => $aftertime, 'afterid' => $afterid,
                    'queued' => 'queued', 'running' => 'running', 'retrying' => 'retrying'],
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
     * Независимо обходит задания без сигнала или явно удаляемую историю.
     *
     * @param lock_factory $factory Фабрика блокировок импорта.
     * @param string $key Настройка подтверждённого курсора обхода.
     * @param int $cutoff Верхняя граница сигналов текущего обхода.
     * @param int $deadlinens Рабочий дедлайн обхода.
     */
    private static function recover_by_id(lock_factory $factory, string $key, int $cutoff, int $deadlinens): void {
        global $DB;

        if (hrtime(true) >= $deadlinens) {
            return;
        }
        $DB->mark_tables_for_primary('smoothlingua_import', 'smoothlingua_imp_piece');
        $cursor = max(0, (int) get_config('mod_smoothlingua', $key));
        $afterid = $cursor;
        $purging = $key === self::PURGE_CURSOR;
        if ($purging) {
            $filter = 'status = :purging AND (nextcheck IS NULL OR nextcheck <= :cutoff)';
            $params = ['purging' => 'purging', 'cutoff' => $cutoff];
        } else {
            $filter = 'status IN (:queued, :running, :retrying) AND (nextcheck IS NULL OR nextcheck < 0)';
            $params = ['queued' => 'queued', 'running' => 'running', 'retrying' => 'retrying'];
        }
        $jobs = $DB->get_records_select('smoothlingua_import', "id > :afterid AND $filter", ['afterid' => $cursor] + $params,
            'id ASC', 'id', 0, self::PAGE_SIZE);
        try {
            foreach ($jobs as $job) {
                if (hrtime(true) >= $deadlinens) {
                    return;
                }
                $afterid = (int) $job->id;
                $lock = $factory->get_lock('job:' . $afterid, 0, 15);
                if ($lock === false) {
                    continue;
                }
                try {
                    if ($purging) {
                        self::reconcile_purge($afterid, $cutoff, $deadlinens);
                    } else {
                        self::reconcile($afterid, $cutoff);
                    }
                } finally {
                    $lock->release();
                }
            }
            if (count($jobs) < self::PAGE_SIZE) {
                $afterid = 0;
            }
        } finally {
            if ($afterid !== $cursor) {
                set_config($key, (string) $afterid, 'mod_smoothlingua');
            }
        }
    }

    /**
     * Продвигает удаление истории или сохраняет конечную безопасную диагностику.
     *
     * @param int $importid Задание под блокировкой.
     * @param int $cutoff Верхняя граница сигналов текущего обхода.
     * @param int $deadlinens Рабочий дедлайн обхода.
     */
    private static function reconcile_purge(int $importid, int $cutoff, int $deadlinens): void {
        global $DB;

        $DB->mark_tables_for_primary('smoothlingua_import');
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid, 'status' => 'purging'],
            'id, courseid, nextcheck, timemodified');
        if ($job === false || (int) $job->nextcheck > $cutoff || hrtime(true) >= $deadlinens) {
            return;
        }
        try {
            $result = retention::purge_requested($job, $deadlinens);
        } catch (dml_exception | file_exception $exception) {
            if ($DB->is_transaction_started()) {
                throw $exception;
            }
            $result = 'deferred';
        }
        if ($result === 'removed') {
            return;
        }
        if ($result === 'blocked') {
            workflow::block_purge($importid, 'importpurgeconflict');
            return;
        }
        $now = time();
        if ($result === 'deferred') {
            $lastprogress = $DB->get_field('smoothlingua_import', 'timemodified', ['id' => $importid, 'status' => 'purging']);
            if ($lastprogress === false) {
                return;
            }
            if ($now - (int) $lastprogress >= self::PURGE_WAIT) {
                workflow::block_purge($importid, 'importpurgefailed');
                return;
            }
        }
        $delay = $result === 'deferred' ? 60 : 5;
        $DB->set_field('smoothlingua_import', 'nextcheck', $now + $delay, ['id' => $importid, 'status' => 'purging']);
    }

    /**
     * Перечитывает сигнал, порцию и исполнителя под блокировкой задания.
     *
     * @param int $importid Задание, на которое получена блокировка.
     * @param int $cutoff Верхняя граница сигналов текущего обхода.
     */
    private static function reconcile(int $importid, int $cutoff): void {
        global $DB;

        $DB->mark_tables_for_primary(
            'smoothlingua_import', 'smoothlingua_imp_piece', 'smoothlingua_imp_lesson', 'smoothlingua_imp_scope',
        );
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid]);
        if ($job === false || !in_array($job->status, self::ACTIVE, true) || (int) $job->nextcheck > $cutoff) {
            return;
        }
        $piece = workflow::owned_piece($job);
        if ($piece === null || !workflow::valid_checkpoint($job, $piece)) {
            workflow::recover_invalid_checkpoint($job, $piece);
            return;
        }

        $now = time();
        $task = queue::find((int) $piece->id, (int) $piece->taskid);
        $started = (int) ($task->timestarted ?? 0);
        if ($started > $now - self::START_GRACE) {
            $DB->set_field('smoothlingua_import', 'nextcheck', $started + self::START_GRACE, ['id' => $importid]);
            return;
        }
        $remaining = workflow::reconcile_retry($job, $piece, $task);
        if ($remaining === 0) {
            return;
        }
        if ($task !== null && $started === 0) {
            $nextruntime = (int) $task->nextruntime;
            $nextcheck = $nextruntime > $now ? $nextruntime : $now + self::START_GRACE;
            $DB->set_field('smoothlingua_import', 'nextcheck', $nextcheck, ['id' => $importid]);
            return;
        }

        self::recover_piece($job, $piece, $remaining, $now);
    }

    /**
     * Перепроверяет автора и выдаёт исполнителя для допущенного повтора.
     *
     * @param stdClass $job Задание под блокировкой.
     * @param stdClass $piece Действующая порция с неизменным курсором.
     * @param int $remaining Сохранившийся предел аварийных попыток.
     * @param int $now Время проверки.
     */
    private static function recover_piece(stdClass $job, stdClass $piece, int $remaining, int $now): void {
        global $DB;

        $code = self::actor_failure($job, $piece->phase);
        if ($code !== null) {
            workflow::fail((int) $piece->id, $code, self::diagnostic($job, $piece));
            return;
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            self::replace_task((int) $job->id, (int) $piece->id, $remaining, $now);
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
        global $DB;

        if ($job->phase === 'cleaning' && ($operation !== 'finish' || $job->terminaltarget !== 'done')) {
            return null;
        }
        $userid = (int) $job->userid;
        $DB->mark_tables_for_primary('user');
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
