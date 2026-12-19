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
use mod_smoothlingua\local\content\deletion_fence;
use moodle_exception;
use stdClass;
use Throwable;

/**
 * Удаляет подтверждённо очищенную историю импорта с истёкшим сроком хранения.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class retention {
    /** @var int Число кандидатов на один терминальный статус. */
    private const int PAGE_SIZE = 50;

    /** @var int Число подтверждённых групп на статус за один запуск. */
    private const int STATUS_GROUP_LIMIT = 100;

    /** @var int Число подтверждённых групп на задание за один запуск. */
    private const int JOB_GROUP_LIMIT = 4;

    /** @var int Число удаляемых строк в одной группе. */
    private const int GROUP_SIZE = 200;

    /** @var int Верхняя граница известных рабочих вложений по профилю импорта. */
    private const int ASSET_LIMIT = 4096;

    /** @var int Число файловых проверок вложений на задание, включая повторные. */
    private const int ASSET_CHECK_LIMIT = 21;

    /** @var int Срок удержания блокировки в секундах. */
    private const int LOCK_LIFETIME = 300;

    /** @var string Позиция перед началом нового обхода. */
    private const string START_CURSOR = '0:0:0';

    /** @var array<string, string> Стадии очистки и порядок удаления дочерних строк. */
    private const array CHILD_ORDER = [
        'smoothlingua_imp_piece' => 'sortindex DESC',
        'smoothlingua_imp_lesson' => 'sourcekey ASC',
        'smoothlingua_imp_scope' => 'sortindex DESC',
    ];

    /** @var array<string, list<array{string, string}>> Таблицы и поля входящих служебных ссылок. */
    private const array CHILD_REFERENCES = [
        'smoothlingua_imp_piece' => [
            ['smoothlingua_import', 'activepieceid'],
            ['smoothlingua_imp_piece', 'snapshotpieceid'],
        ],
        'smoothlingua_imp_lesson' => [
            ['smoothlingua_imp_piece', 'importlessonid'],
        ],
        'smoothlingua_imp_scope' => [
            ['smoothlingua_import', 'choicescopeid'],
            ['smoothlingua_imp_piece', 'planscopeid'],
            ['smoothlingua_imp_lesson', 'planscopeid'],
            ['smoothlingua_imp_scope', 'parentid'],
        ],
    ];

    /**
     * Обходит часть истории каждого терминального статуса.
     *
     * @param int $cutoff Исключающая верхняя граница обоих времён завершения.
     */
    public static function purge(int $cutoff): void {
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        self::purge_status($factory, 'done', $cutoff);
        self::purge_status($factory, 'failed', $cutoff);
    }

    /**
     * Удаляет часть явно запрошенной истории под блокировкой задания.
     *
     * @param stdClass $job Задание с действующим намерением удаления.
     * @param int $deadlinens Рабочий дедлайн проверки и удаления.
     * @return string Исход removed, progress, deferred или blocked.
     */
    public static function purge_requested(stdClass $job, int $deadlinens): string {
        if (hrtime(true) >= $deadlinens) {
            return 'deferred';
        }
        if ($job->courseid === null) {
            return self::purge_locked((int) $job->id, null, 'purging', null, self::JOB_GROUP_LIMIT, $deadlinens)[1];
        }
        $courseid = (int) $job->courseid;
        if ($courseid <= 0 || $courseid === SITEID) {
            return 'blocked';
        }
        $courselock = deletion_fence::lock_course($courseid, 0, self::LOCK_LIFETIME);
        if ($courselock === false) {
            return 'deferred';
        }
        try {
            return self::purge_locked((int) $job->id, $courseid, 'purging', null, self::JOB_GROUP_LIMIT, $deadlinens)[1];
        } finally {
            $courselock->release();
        }
    }

    /**
     * Обрабатывает страницу и сохраняет позицию последней начатой попытки.
     *
     * @param lock_factory $factory Фабрика блокировок заданий.
     * @param string $status Терминальный статус обхода.
     * @param int $cutoff Порог очистки.
     */
    private static function purge_status(lock_factory $factory, string $status, int $cutoff): void {
        global $DB;

        $key = 'purgecursor_' . $status;
        $stored = get_config('mod_smoothlingua', $key);
        [$aftertime, $afterid, $upperid] = self::read_cursor($stored);
        if ($upperid === 0) {
            $upperid = (int) $DB->get_field_sql('SELECT MAX(id) FROM {smoothlingua_import}');
        }

        $jobs = self::candidates($status, $cutoff, $aftertime, $afterid, $upperid);
        $remaining = self::STATUS_GROUP_LIMIT;
        $started = 0;
        $position = $stored;
        try {
            foreach ($jobs as $job) {
                if ($remaining === 0) {
                    break;
                }
                $position = $job->timefinished . ':' . $job->id . ':' . $upperid;
                $started++;
                $remaining -= self::purge_job($factory, (int) $job->id, $status, $cutoff, min($remaining, self::JOB_GROUP_LIMIT));
            }
            if ($started === count($jobs) && $started < self::PAGE_SIZE) {
                $position = self::START_CURSOR;
            }
        } finally {
            if ($position !== $stored) {
                set_config($key, $position, 'mod_smoothlingua');
            }
        }
    }

    /**
     * Разбирает один сохранённый курсор, проверяя диапазон целых и границу обхода.
     *
     * @param string|false $stored Значение Configuration API.
     * @return array{int, int, int} Время, ID последней попытки и верхняя граница ID.
     */
    private static function read_cursor(string|false $stored): array {
        if ($stored === false || !preg_match('/\A([1-9][0-9]*):([1-9][0-9]*):([1-9][0-9]*)\z/', $stored, $parts)) {
            return [0, 0, 0];
        }
        $time = filter_var($parts[1], FILTER_VALIDATE_INT);
        $id = filter_var($parts[2], FILTER_VALIDATE_INT);
        $upperid = filter_var($parts[3], FILTER_VALIDATE_INT);
        if ($time === false || $id === false || $upperid === false || $id > $upperid) {
            return [0, 0, 0];
        }
        return [$time, $id, $upperid];
    }

    /**
     * Читает одну ограниченную страницу после последней позиции обхода.
     *
     * @param string $status Терминальный статус.
     * @param int $cutoff Порог очистки.
     * @param int $aftertime Время по курсору.
     * @param int $afterid ID по курсору.
     * @param int $upperid Верхняя граница ID для текущего обхода.
     * @return array<int, stdClass> Кандидаты, упорядоченные по времени и ID.
     */
    private static function candidates(string $status, int $cutoff, int $aftertime, int $afterid, int $upperid): array {
        global $DB;

        $sql = "SELECT id, timefinished
                  FROM {smoothlingua_import}
                 WHERE status = :status
                   AND timefinished > 0 AND timefinished < :finishcutoff
                   AND timecleaned > 0 AND timecleaned < :cleancutoff
                   AND activepieceid IS NULL AND pendingaction IS NULL AND choicescopeid IS NULL
                   AND (timefinished > :aftertime OR (timefinished = :sameaftertime AND id > :afterid))
                   AND id <= :upperid
              ORDER BY timefinished ASC, id ASC";
        return $DB->get_records_sql($sql, [
            'status' => $status,
            'finishcutoff' => $cutoff,
            'cleancutoff' => $cutoff,
            'aftertime' => $aftertime,
            'sameaftertime' => $aftertime,
            'afterid' => $afterid,
            'upperid' => $upperid,
        ], 0, self::PAGE_SIZE);
    }

    /**
     * Получает блокировки в порядке job → course и удерживает их до окончания записи.
     *
     * @param lock_factory $factory Фабрика блокировок заданий.
     * @param int $importid ID кандидата.
     * @param string $status Ожидаемый терминальный статус.
     * @param int $cutoff Порог очистки.
     * @param int $grouplimit Остаток допуска групп.
     * @return int Число подтверждённых групп.
     */
    private static function purge_job(lock_factory $factory, int $importid, string $status, int $cutoff, int $grouplimit): int {
        global $DB;

        $joblock = $factory->get_lock('job:' . $importid, 0, self::LOCK_LIFETIME);
        if ($joblock === false) {
            return 0;
        }
        try {
            $DB->mark_tables_for_primary('smoothlingua_import');
            $owner = $DB->get_record('smoothlingua_import', ['id' => $importid], 'id, courseid');
            if ($owner === false) {
                return 0;
            }
            if ($owner->courseid === null) {
                return self::purge_locked($importid, null, $status, $cutoff, $grouplimit, PHP_INT_MAX)[0];
            }
            $courseid = (int) $owner->courseid;
            if ($courseid <= 0 || $courseid === SITEID) {
                mtrace(get_string('importlogpurgeskipped', 'mod_smoothlingua', $importid));
                return 0;
            }
            $courselock = deletion_fence::lock_course($courseid, 0, self::LOCK_LIFETIME);
            if ($courselock === false) {
                return 0;
            }
            try {
                return self::purge_locked($importid, $courseid, $status, $cutoff, $grouplimit, PHP_INT_MAX)[0];
            } finally {
                $courselock->release();
            }
        } finally {
            $joblock->release();
        }
    }

    /**
     * Перепроверяет пригодность задания и подтверждает группы под блокировками.
     *
     * @param int $importid ID кандидата.
     * @param int|null $courseid ID курса исходного чтения или SQL NULL.
     * @param string $status Ожидаемый статус.
     * @param int|null $cutoff Порог обычной очистки, либо NULL для явного удаления.
     * @param int $grouplimit Остаток допуска групп.
     * @param int $deadlinens Рабочий дедлайн.
     * @return array{int,string} Число подтверждённых групп и исход шага.
     */
    private static function purge_locked(
        int $importid,
        ?int $courseid,
        string $status,
        ?int $cutoff,
        int $grouplimit,
        int $deadlinens,
    ): array {
        global $DB;

        if (hrtime(true) >= $deadlinens) {
            return [0, 'deferred'];
        }
        self::mark_guard_reads_for_primary();
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid, 'courseid' => $courseid],
            'id, status, phase, terminaltarget, courseid, activepieceid, pendingaction, choicescopeid, lastchoice,
                timefinished, timecleaned, newsummary, newsummaryformat');
        if ($job === false || $job->status !== $status || $job->activepieceid !== null || $job->pendingaction !== null
                || $job->choicescopeid !== null || $job->lastchoice !== null
                || (int) $job->timefinished <= 0 || (int) $job->timecleaned <= 0
                || ($cutoff !== null && ((int) $job->timefinished >= $cutoff || (int) $job->timecleaned >= $cutoff))
                || ($cutoff === null && ($job->phase !== 'cleaning' || $job->terminaltarget !== 'purged'))) {
            return [0, 'blocked'];
        }
        if (self::has_deleting_course($importid)) {
            return [0, 'deferred'];
        }
        if (self::has_unsafe_links($importid)) {
            mtrace(get_string('importlogpurgeskipped', 'mod_smoothlingua', $importid));
            return [0, 'blocked'];
        }
        if ($courseid !== null && !$DB->record_exists('course', ['id' => $courseid])) {
            // Восстановитель снимает только ссылки на подтверждённо исчезнувшие объекты.
            return [0, 'deferred'];
        }
        $issue = self::workspace_issue($job, $deadlinens);
        if ($issue !== null) {
            return [0, $issue];
        }

        return self::purge_groups($job, $grouplimit, $deadlinens, $cutoff === null);
    }

    /**
     * Удаляет ограниченное число групп и подтверждает продвижение рядом с записью.
     *
     * @param stdClass $job Задание под блокировками.
     * @param int $grouplimit Количество допустимых групп.
     * @param int $deadlinens Рабочий дедлайн.
     * @param bool $explicit Нужна отметка продвижения явно запрошенного удаления.
     * @return array{int,string} Число подтверждённых групп и исход шага.
     */
    private static function purge_groups(stdClass $job, int $grouplimit, int $deadlinens, bool $explicit): array {
        $assetchecks = self::ASSET_CHECK_LIMIT;
        for ($groups = 0; $groups < $grouplimit && hrtime(true) < $deadlinens; $groups++) {
            $finished = self::purge_group($job, $groups === 0, $assetchecks, $explicit, $deadlinens);
            if ($finished === true) {
                return [$groups + 1, 'removed'];
            }
            if (is_string($finished)) {
                return [$groups, $finished === 'deferred' && $groups > 0 ? 'progress' : $finished];
            }
        }
        return [$groups, $groups > 0 ? 'progress' : 'deferred'];
    }

    /** Направляет критичные проверки текущих записей на основной сервер БД. */
    private static function mark_guard_reads_for_primary(): void {
        global $DB;

        $DB->mark_tables_for_primary(
            'smoothlingua_import',
            'smoothlingua_imp_piece',
            'smoothlingua_imp_lesson',
            'smoothlingua_imp_scope',
            'smoothlingua',
            'smoothlingua_lesson',
            'smoothlingua_scope',
            'smoothlingua_content',
            'smoothlingua_nodecontent',
            'smoothlingua_data',
            'smoothlingua_asset',
            'course',
            'course_sections',
            'course_modules',
            'modules',
            'context',
        );
    }

    /**
     * Ищет препятствия во всех оставшихся строках перед первой записью.
     *
     * @param int $importid Актуальное задание под блокировками.
     * @return bool Есть связь, которая защищает задание.
     */
    private static function has_unsafe_links(int $importid): bool {
        if (self::has_unsafe_plan_links($importid)
                || self::has_unsafe_scope_links($importid) || self::has_unsafe_piece_links($importid)) {
            return true;
        }
        foreach (array_keys(self::CHILD_ORDER) as $table) {
            if (self::has_incoming_reference($importid, $table) || self::has_foreign_target($importid, $table)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Проверяет признак живого курса, ожидающего штатного удаления.
     *
     * @param int $importid ID задания.
     * @return bool Курс помечен для удаления.
     */
    private static function has_deleting_course(int $importid): bool {
        global $DB;

        $sql = "SELECT job.id
                  FROM {smoothlingua_import} job
                  JOIN {course} c ON c.id = job.courseid
                 WHERE job.id = :importid AND c.deletioninprogress <> 0";
        return $DB->record_exists_sql($sql, ['importid' => $importid]);
    }

    /**
     * Подтверждает принадлежность ревизий и отсутствие незаконченной уборки уроков.
     *
     * @param int $importid ID задания.
     * @param int[]|null $planids Фактическая группа планов или все планы задания.
     * @return bool Принадлежность или состояние хотя бы одной связи не подтверждены.
     */
    private static function has_unsafe_plan_links(int $importid, ?array $planids = null): bool {
        global $DB;

        $params = ['importid' => $importid, 'modname' => 'smoothlingua', 'contextlevel' => CONTEXT_MODULE,
            'published' => 'published', 'currentpublished' => 'published', 'priorpublished' => 'published'];
        $planfilter = '';
        if ($planids !== null) {
            [$in, $planparams] = $DB->get_in_or_equal($planids, SQL_PARAMS_NAMED, 'guardplan');
            $planfilter = "AND p.id $in";
            $params += $planparams;
        }
        $sourcechanged = $DB->sql_equal('l.sourcekey', 'p.sourcekey', true, true, true);
        $notpublished = $DB->sql_equal('c.status', ':published', true, true, true);
        $notcurrentpublished = $DB->sql_equal('currentrev.status', ':currentpublished', true, true, true);
        $notpriorpublished = $DB->sql_equal('prior.status', ':priorpublished', true, true, true);
        $sql = "SELECT p.id
                  FROM {smoothlingua_imp_lesson} p
                  JOIN {smoothlingua_import} job ON job.id = p.importid
             LEFT JOIN {smoothlingua_lesson} l ON l.id = p.lessonid
             LEFT JOIN {smoothlingua_content} c ON c.importlessonid = p.id
             LEFT JOIN {smoothlingua_content} currentrev ON currentrev.id = l.currentcontentid
             LEFT JOIN {smoothlingua_content} prior ON prior.id = p.previouscontentid
             LEFT JOIN {smoothlingua} instance ON instance.lessonid = p.lessonid
             LEFT JOIN {modules} m ON m.name = :modname
             LEFT JOIN {course_modules} cm ON cm.id = p.cmid
             LEFT JOIN {course_modules} ownercm ON ownercm.module = m.id AND ownercm.instance = instance.id
             LEFT JOIN {context} ctx ON ctx.contextlevel = :contextlevel AND ctx.instanceid = p.cmid
                 WHERE p.importid = :importid $planfilter
                   AND ((prior.id IS NOT NULL AND (p.timepublished IS NULL OR l.id IS NULL OR p.expectedversion IS NULL
                            OR prior.lessonid <> l.id OR prior.version <> p.expectedversion OR $notpriorpublished
                            OR prior.id = l.currentcontentid))
                        OR (c.id IS NOT NULL AND (l.id IS NULL OR p.timepublished IS NULL
                            OR c.lessonid <> l.id OR c.version <> p.version OR $notpublished))
                        OR (l.id IS NOT NULL AND (job.courseid IS NULL OR l.courseid <> job.courseid OR $sourcechanged
                            OR currentrev.id IS NULL OR currentrev.lessonid <> l.id OR $notcurrentpublished))
                        OR (instance.id IS NOT NULL AND (job.courseid IS NULL OR instance.course <> job.courseid
                            OR instance.deletioncmid IS NOT NULL))
                        OR (cm.id IS NOT NULL AND (job.courseid IS NULL OR cm.course <> job.courseid OR cm.deletioninprogress <> 0
                            OR m.id IS NULL OR cm.module <> m.id OR instance.id IS NULL OR cm.instance <> instance.id))
                        OR (ownercm.id IS NOT NULL AND (ownercm.course <> job.courseid OR ownercm.deletioninprogress <> 0))
                        OR (ctx.id IS NOT NULL AND cm.id IS NULL)
                        OR (p.createdcm = 1 AND p.timepublished IS NULL
                            AND (instance.id IS NOT NULL OR cm.id IS NOT NULL OR ctx.id IS NOT NULL)))";
        return $DB->record_exists_sql($sql, $params);
    }

    /**
     * Проверяет принадлежность сохранившихся постоянных связей планов размещения.
     *
     * @param int $importid ID задания.
     * @return bool Найдена живая связь вне курса задания.
     */
    private static function has_unsafe_scope_links(int $importid): bool {
        global $DB;

        $sql = "SELECT p.id
                  FROM {smoothlingua_imp_scope} p
                  JOIN {smoothlingua_import} job ON job.id = p.importid
             LEFT JOIN {smoothlingua_scope} s ON s.id = p.scopeid
             LEFT JOIN {course_sections} cs ON cs.id = p.sectionid
                 WHERE p.importid = :importid
                   AND ((s.id IS NOT NULL AND (job.courseid IS NULL OR s.courseid <> job.courseid))
                        OR (cs.id IS NOT NULL AND (job.courseid IS NULL OR cs.course <> job.courseid)))";
        return $DB->record_exists_sql($sql, ['importid' => $importid]);
    }

    /**
     * Проверяет владельца каждого живого учебного объекта из контрольной точки.
     *
     * @param int $importid ID владельца квитанций.
     * @param int[]|null $ids Квитанции текущей группы или все квитанции задания.
     * @return bool Найдена чужая или повреждённая связь живого объекта.
     */
    private static function has_unsafe_piece_links(int $importid, ?array $ids = null): bool {
        global $DB;

        $params = ['importid' => $importid];
        $groupfilter = '';
        if ($ids !== null) {
            [$in, $groupparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'receipt');
            $groupfilter = "AND w.id $in";
            $params += $groupparams;
        }
        $links = [
            'JOIN {smoothlingua_nodecontent} n ON n.id = w.nodecontentid',
            'JOIN {smoothlingua_data} d ON d.id = w.dataid
             LEFT JOIN {smoothlingua_nodecontent} n ON n.id = d.nodecontentid',
            'JOIN {smoothlingua_asset} a ON a.id = w.assetid
             LEFT JOIN {smoothlingua_data} d ON d.id = a.dataid
             LEFT JOIN {smoothlingua_nodecontent} n ON n.id = d.nodecontentid',
        ];
        foreach ($links as $link) {
            $sql = "SELECT w.id
                      FROM {smoothlingua_imp_piece} w
                      JOIN {smoothlingua_import} job ON job.id = w.importid
                      $link
                 LEFT JOIN {smoothlingua_content} c ON c.id = n.contentid
                 LEFT JOIN {smoothlingua_lesson} l ON l.id = c.lessonid
                 LEFT JOIN {smoothlingua_imp_lesson} p ON p.id = w.importlessonid AND p.importid = w.importid
                     WHERE w.importid = :importid $groupfilter
                       AND (c.id IS NULL OR l.id IS NULL OR job.courseid IS NULL OR l.courseid <> job.courseid
                            OR p.id IS NULL OR p.lessonid IS NULL OR p.lessonid <> l.id
                            OR (c.importlessonid IS NOT NULL AND c.importlessonid <> p.id))";
            if ($DB->record_exists_sql($sql, $params)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ищет входящую ссылку из чужого задания или из строки за пределами группы.
     *
     * @param int $importid ID владельца цели.
     * @param string $table Таблица целей, выбранная из CHILD_REFERENCES.
     * @param int[]|null $ids Цели группы или все цели задания.
     * @return bool Ссылка переживёт удаление цели или принадлежит чужому заданию.
     */
    private static function has_incoming_reference(int $importid, string $table, ?array $ids = null): bool {
        global $DB;

        foreach (self::CHILD_REFERENCES[$table] as [$source, $field]) {
            $owner = $source === 'smoothlingua_import' ? 'src.id' : 'src.importid';
            $params = ['importid' => $importid];
            $targetfilter = '';
            $sourcefilter = "$owner <> target.importid";
            if ($ids !== null) {
                [$in, $targetparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'target');
                $targetfilter = "AND target.id $in";
                $params += $targetparams;
                $sourcefilter = '1 = 1';
                if ($source === $table) {
                    [$outside, $sourceparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'src', false);
                    $sourcefilter = "src.id $outside";
                    $params += $sourceparams;
                }
            }
            $sql = "SELECT target.id
                      FROM {{$table}} target
                      JOIN {{$source}} src ON src.$field = target.id
                     WHERE target.importid = :importid $targetfilter AND $sourcefilter";
            if ($DB->record_exists_sql($sql, $params)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ищет существующую чужую цель в исходящих служебных ссылках задания.
     *
     * @param int $importid ID владельца источника.
     * @param string $table Таблица целей, выбранная из CHILD_REFERENCES.
     * @return bool Собственная строка ссылается на служебную строку другого задания.
     */
    private static function has_foreign_target(int $importid, string $table): bool {
        global $DB;

        foreach (self::CHILD_REFERENCES[$table] as [$source, $field]) {
            if ($source === 'smoothlingua_import') {
                // Активная порция и ожидающий выбор уже должны быть SQL NULL.
                continue;
            }
            $sql = "SELECT src.id
                      FROM {{$source}} src
                      JOIN {{$table}} target ON target.id = src.$field
                     WHERE src.importid = :importid AND target.importid <> src.importid";
            if ($DB->record_exists_sql($sql, ['importid' => $importid])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Проверяет рабочий каталог, ZIP и снимок описания без изменений.
     *
     * @param stdClass $job Задание с подтверждённым владельцем снимка.
     * @param int $deadlinens Рабочий дедлайн проверки.
     * @return string|null Причина остановки или перенос. NULL подтверждает отсутствие остатков.
     */
    private static function workspace_issue(stdClass $job, int $deadlinens): ?string {
        global $DB;

        if (hrtime(true) >= $deadlinens) {
            return 'deferred';
        }
        $importid = (int) $job->id;
        try {
            $spool = workspace_path::node(workspace_path::job($importid), 'cleanspool', $deadlinens);
        } catch (moodle_exception $exception) {
            if ($exception->module !== 'mod_smoothlingua'
                    || !in_array($exception->errorcode, ['importprofilelimit', 'importio', 'importworkspacemissing'], true)) {
                throw $exception;
            }
            if ($exception->errorcode === 'importprofilelimit') {
                return 'deferred';
            }
            mtrace(get_string('importlogpurgeskipped', 'mod_smoothlingua', $importid));
            return 'blocked';
        }
        if ($spool !== null || $job->newsummary !== null || $job->newsummaryformat !== null) {
            mtrace(get_string('importlogpurgeskipped', 'mod_smoothlingua', $importid));
            return 'blocked';
        }
        $systemid = context_system::instance()->id;
        $DB->mark_tables_for_primary('files', 'files_reference');
        $storage = get_file_storage();
        if ($storage->get_area_files($systemid, 'mod_smoothlingua', 'importzip', $importid, '', true, 0, 0, 1) !== []) {
            mtrace(get_string('importlogpurgezipremains', 'mod_smoothlingua', $importid));
            return 'blocked';
        }
        if ($storage->get_area_files($systemid, 'mod_smoothlingua', 'importsummary', $importid, '', true, 0, 0, 1) !== []) {
            mtrace(get_string('importlogpurgeskipped', 'mod_smoothlingua', $importid));
            return 'blocked';
        }
        return hrtime(true) >= $deadlinens ? 'deferred' : null;
    }

    /**
     * Проверяет рабочую область каждого известного вложения через File API.
     *
     * @param int $importid ID задания.
     * @param int $assetchecks Остаток допуска обращений к File API.
     * @param string|null $table Таблица удаляемых локаторов, NULL для всех локаторов задания.
     * @param int[] $ids ID строк текущей группы при проверке одной таблицы.
     * @return string|null Причина отказа или подтверждённое отсутствие рабочих файлов.
     */
    private static function staged_asset_issue(int $importid, int &$assetchecks, ?string $table = null, array $ids = []): ?string {
        global $DB;

        $itemids = self::staged_itemids($importid, $table, $ids);
        if (count($itemids) > self::ASSET_LIMIT) {
            mtrace(get_string('importlogpurgeskipped', 'mod_smoothlingua', $importid));
            return 'blocked';
        }
        if ($itemids === []) {
            return null;
        }
        $groups = array_chunk($itemids, self::GROUP_SIZE);
        if (count($groups) > $assetchecks) {
            // Сохраняем локаторы до следующего полного обхода с новым допуском.
            return 'deferred';
        }
        $systemid = context_system::instance()->id;
        $storage = get_file_storage();
        foreach ($groups as $itemgroup) {
            $assetchecks--;
            $DB->mark_tables_for_primary('files', 'files_reference');
            if ($storage->get_area_files($systemid, 'mod_smoothlingua', 'importasset', $itemgroup, '', true, 0, 0, 1) !== []) {
                mtrace(get_string('importlogpurgestagedremains', 'mod_smoothlingua', $importid));
                return 'blocked';
            }
        }
        return null;
    }

    /**
     * Читает ограниченное множество ID из дерева и квитанций либо из выбранной группы одного вида.
     *
     * @param int $importid ID задания.
     * @param string|null $table Таблица удаляемых локаторов, NULL для проверки обоих видов.
     * @param int[] $ids ID строк текущей группы при проверке одной таблицы.
     * @return int[] Положительные ID вложений по возрастанию.
     */
    private static function staged_itemids(int $importid, ?string $table, array $ids): array {
        global $DB;

        $plans = "SELECT DISTINCT a.id AS id
                    FROM {smoothlingua_imp_lesson} p
                    JOIN {smoothlingua_content} c ON c.importlessonid = p.id
                    JOIN {smoothlingua_nodecontent} n ON n.contentid = c.id
                    JOIN {smoothlingua_data} d ON d.nodecontentid = n.id
                    JOIN {smoothlingua_asset} a ON a.dataid = d.id
                   WHERE p.importid = :planjob AND a.id > 0";
        $pieces = "SELECT DISTINCT p.assetid AS id
                     FROM {smoothlingua_imp_piece} p
                    WHERE p.importid = :piecejob AND p.assetid > 0";
        $params = ['planjob' => $importid, 'piecejob' => $importid];
        $sql = "$plans UNION $pieces";
        if ($table !== null) {
            [$in, $group] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'assetowner');
            if ($table === 'smoothlingua_imp_piece') {
                $sql = "$pieces AND p.id $in";
                $params = ['piecejob' => $importid] + $group;
            } else {
                $sql = "$plans AND p.id $in";
                $params = ['planjob' => $importid] + $group;
            }
        }
        return array_keys($DB->get_records_sql($sql . ' ORDER BY id ASC', $params, 0, self::ASSET_LIMIT + 1));
    }

    /**
     * Выбирает следующую стадию и повторно проверяет её связи до начала транзакции.
     *
     * @param stdClass $job Задание под блокировками.
     * @param bool $firstgroup Перед первой записью нужна проверка всех рабочих локаторов.
     * @param int $assetchecks Остаток допуска обращений к File API.
     * @param bool $explicit Сохраняет продвижение явно запрошенного удаления.
     * @param int $deadlinens Рабочий дедлайн.
     * @return bool|string Завершено задание, завершена дочерняя группа или причина отказа.
     */
    private static function purge_group(
        stdClass $job,
        bool $firstgroup,
        int &$assetchecks,
        bool $explicit,
        int $deadlinens,
    ): bool|string {
        global $DB;

        $importid = (int) $job->id;
        self::mark_guard_reads_for_primary();
        if (self::has_deleting_course($importid)) {
            mtrace(get_string('importlogpurgeskipped', 'mod_smoothlingua', $importid));
            return 'deferred';
        }
        foreach (self::CHILD_ORDER as $table => $order) {
            $records = $DB->get_records($table, ['importid' => $importid], $order, 'id', 0, self::GROUP_SIZE);
            if ($records !== []) {
                return self::purge_children(
                    $importid, $table, array_keys($records), $firstgroup, $assetchecks, $explicit, $deadlinens,
                );
            }
        }
        $issue = self::workspace_issue($job, $deadlinens);
        if ($issue !== null) {
            return $issue;
        }
        self::commit_group('smoothlingua_import', [$importid]);
        return true;
    }

    /**
     * Удаляет группу только после проверки повторно прочитанных связей и файловых локаторов.
     *
     * @param int $importid ID владельца группы.
     * @param string $table Собственная дочерняя таблица.
     * @param int[] $ids ID строк группы.
     * @param bool $firstgroup Перед первой записью нужна проверка всех рабочих локаторов.
     * @param int $assetchecks Остаток допуска обращений к File API.
     * @param bool $explicit Сохраняет продвижение явно запрошенного удаления.
     * @param int $deadlinens Рабочий дедлайн.
     * @return false|string Дочерняя группа подтверждена или причина отказа.
     */
    private static function purge_children(
        int $importid,
        string $table,
        array $ids,
        bool $firstgroup,
        int &$assetchecks,
        bool $explicit,
        int $deadlinens,
    ): false|string {
        if (self::has_incoming_reference($importid, $table, $ids)
                || ($table === 'smoothlingua_imp_lesson' && self::has_unsafe_plan_links($importid, $ids))) {
            mtrace(get_string('importlogpurgeskipped', 'mod_smoothlingua', $importid));
            return 'blocked';
        }
        if ($table !== 'smoothlingua_imp_scope') {
            $issue = self::staged_asset_issue($importid, $assetchecks, $firstgroup ? null : $table, $ids);
            if ($issue !== null) {
                return $issue;
            }
        }
        if ($table === 'smoothlingua_imp_piece' && self::has_unsafe_piece_links($importid, $ids)) {
            mtrace(get_string('importlogpurgeskipped', 'mod_smoothlingua', $importid));
            return 'blocked';
        }
        if (hrtime(true) >= $deadlinens) {
            return 'deferred';
        }
        self::commit_group($table, $ids, $explicit ? $importid : null);
        return false;
    }

    /**
     * Атомарно снимает происхождение опубликованных ревизий и удаляет проверенные строки журнала.
     *
     * @param string $table Собственная таблица истории импорта.
     * @param int[] $ids Проверенные ID группы.
     * @param int|null $progressid Отметка продвижения задания при явном удалении.
     */
    private static function commit_group(string $table, array $ids, ?int $progressid = null): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            if ($table === 'smoothlingua_import') {
                notice::delete_for_job($ids[0]);
            }
            if ($table === 'smoothlingua_imp_lesson') {
                [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'publishedplan');
                $DB->set_field_select(
                    'smoothlingua_content',
                    'importlessonid',
                    null,
                    "importlessonid $in AND status = :published",
                    ['published' => 'published'] + $params,
                );
            }
            $DB->delete_records_list($table, 'id', $ids);
            if ($progressid !== null) {
                $DB->set_field('smoothlingua_import', 'timemodified', time(), ['id' => $progressid]);
            }
            $transaction->allow_commit();
        } catch (Throwable $exception) {
            if (!$transaction->is_disposed()) {
                $transaction->rollback($exception);
            }
            throw $exception;
        }
    }
}
