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

use core\context;
use mod_smoothlingua\event\review_queue_cleaned;

/**
 * Удаляет доказанно принадлежащий модулю граф ручной проверки.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class review_erasure {
    /** @var int Предел порции ID для проверки и удаления графа. */
    private const int BATCH_SIZE = 200;

    /**
     * Читает граф по обеим сторонам владения и отклоняет чужие ссылки.
     *
     * @param int $courseid Курс.
     * @param int|null $cmid Доказанный CM либо неизвестный для незавершённого носителя.
     * @param int $lessonid Постоянный урок.
     * @return array<int, \stdClass> Записи графа по возрастанию ID.
     */
    public static function module_works(int $courseid, ?int $cmid, int $lessonid): array {
        global $DB;
        $scope = 'n.lessonid = :nodelesson OR cfg.ownerlesson = :assignmentlesson OR attemptowner.ownerlesson = :attemptlesson';
        $params = ['nodelesson' => $lessonid, 'assignmentlesson' => $lessonid, 'attemptlesson' => $lessonid];
        if ($cmid !== null) {
            $scope .= ' OR w.cmid = :cmid';
            $params['cmid'] = $cmid;
        }
        // Подзапрос оставляет одну строку на работу независимо от числа её попыток.
        $rows = $DB->get_records_sql(
            "SELECT w.*, n.lessonid AS ownlesson, a.id AS ownassignment, cfg.nodeid AS assignmentnode
               FROM {smoothlingua_reviewwork} w
          LEFT JOIN {smoothlingua_node} n ON n.id = w.nodeid
          LEFT JOIN {smoothlingua_grpassign} a ON a.id = w.assignmentid
          LEFT JOIN (SELECT gc.id, gc.nodeid, ns.lessonid AS ownerlesson FROM {smoothlingua_groupcfg} gc
                 JOIN {smoothlingua_node} ns ON ns.id = gc.nodeid) cfg ON cfg.id = a.cfgid
          LEFT JOIN (SELECT DISTINCT ra.workid, ns.lessonid AS ownerlesson FROM {smoothlingua_reviewattempt} ra
                 JOIN {smoothlingua_attempt} at ON at.id = ra.attemptid
                 JOIN {smoothlingua_node} ns ON ns.id = at.nodeid WHERE ns.lessonid = :filterlesson) attemptowner
                 ON attemptowner.workid = w.id
              WHERE ($scope)
           ORDER BY w.id",
            $params + ['filterlesson' => $lessonid],
        );
        foreach ($rows as $work) {
            if ($cmid === null || (int) $work->courseid !== $courseid || (int) $work->cmid !== $cmid
                    || (int) $work->ownlesson !== $lessonid
                    || ($work->sourcekind === 'cycle' ? ((int) $work->ownassignment < 1
                        || (int) $work->assignmentnode !== (int) $work->nodeid) : $work->assignmentid !== null)) {
                throw new \moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            unset($work->ownlesson, $work->ownassignment, $work->assignmentnode);
        }
        foreach (array_chunk(array_keys($rows), self::BATCH_SIZE) as $workids) {
            if (self::has_foreign_link($workids, $lessonid)) {
                throw new \moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
        }
        return $rows;
    }

    /**
     * Проверяет существование и принадлежность всех связанных попыток.
     *
     * @param list<int> $workids Непустая порция работ.
     * @param int $lessonid Урок.
     * @return bool Найдена ли чужая ссылка.
     */
    private static function has_foreign_link(array $workids, int $lessonid): bool {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal($workids, SQL_PARAMS_NAMED, 'reviewwork');
        return $DB->record_exists_sql(
            "SELECT 1 FROM {smoothlingua_reviewattempt} ra
              LEFT JOIN {smoothlingua_attempt} at ON at.id = ra.attemptid
              LEFT JOIN {smoothlingua_node} n ON n.id = at.nodeid
             WHERE ra.workid $in AND (n.id IS NULL OR n.lessonid <> :lessonid)",
            $params + ['lessonid' => $lessonid],
        );
    }

    /**
     * Удаляет граф, снимки указанных попыток и их файлы под внешними блокировками.
     *
     * @param int $courseid Курс.
     * @param int|null $cmid Проверенный CM.
     * @param int $lessonid Урок.
     * @param context|false $context Действующий модульный контекст, либо курс для журнала.
     * @param list<int>|null $userids Субъекты Privacy, либо все.
     * @param string $reason Код удаления.
     */
    public static function module_fenced(
        int $courseid,
        ?int $cmid,
        int $lessonid,
        context|false $context,
        ?array $userids,
        string $reason,
    ): void {
        global $DB;
        if ($userids === []) {
            return;
        }
        $works = self::module_works($courseid, $cmid, $lessonid);
        $noticewhere = 'courseid = :courseid AND lessonid = :lessonid';
        $noticeparams = compact('courseid', 'lessonid');
        if ($userids !== null) {
            [$recipients, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'noticeuser');
            $noticewhere .= " AND recipientid $recipients";
            $noticeparams += $params;
        }
        $DB->delete_records_select(notice::TABLE, $noticewhere, $noticeparams);
        if ($userids === null) {
            self::remove_all_works(array_keys($works), $context, $reason);
            self::remove_snapshots($lessonid, $context, null);
            return;
        }

        $affected = [];
        $survivors = [];
        foreach ($works as $work) {
            $links = $DB->get_records_sql(
                'SELECT ra.id, ra.attemptid, a.userid FROM {smoothlingua_reviewattempt} ra
                  JOIN {smoothlingua_attempt} a ON a.id = ra.attemptid WHERE ra.workid = :id',
                ['id' => $work->id],
            );
            if (self::has_subject_author($work, $links, $userids)) {
                foreach ($links as $link) {
                    $attemptid = (int) $link->attemptid;
                    $affected[$attemptid] = $attemptid;
                }
                self::remove_work((int) $work->id, $context, $reason);
            } else {
                $survivors[] = (int) $work->id;
            }
        }
        self::remove_snapshots($lessonid, $context, $userids);
        if ($cmid !== null) {
            foreach (array_chunk($affected, 64) as $attemptids) {
                intake::reproject_fenced($cmid, $attemptids, 'reviewer_erased');
            }
            foreach ($survivors as $id) {
                self::remove_subject_decisions($id, $userids);
            }
        }
    }

    /**
     * Удаляет проверенный граф, сохраняя видимость каждой работы для наблюдателей следующего события.
     *
     * @param list<int> $workids ID работ по возрастанию.
     * @param context|false $context Контекст для журналирования.
     * @param string $reason Причина удаления.
     */
    private static function remove_all_works(array $workids, context|false $context, string $reason): void {
        global $DB;
        if ($context !== false) {
            foreach ($workids as $id) {
                self::remove_work($id, $context, $reason);
            }
            return;
        }
        foreach (array_chunk($workids, self::BATCH_SIZE) as $ids) {
            $DB->delete_records_list('smoothlingua_reviewdecision', 'workid', $ids);
            $DB->delete_records_list('smoothlingua_reviewattempt', 'workid', $ids);
            $DB->delete_records_list('smoothlingua_reviewwork', 'id', $ids);
        }
    }

    /**
     * Проверяет наличие субъекта среди авторов попыток или полного состава цикла.
     *
     * @param \stdClass $work Работа.
     * @param array<int, \stdClass> Связанные попытки.
     * @param list<int> $userids Субъекты.
     * @return bool Есть ли затронутый автор.
     */
    private static function has_subject_author(\stdClass $work, array $links, array $userids): bool {
        global $DB;
        if (array_intersect(array_column($links, 'userid'), $userids) !== []) {
            return true;
        }
        if ($work->assignmentid === null) {
            return false;
        }
        [$sql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'author');
        return $DB->record_exists_select('smoothlingua_grprole', "assignmentid = :assignmentid AND userid $sql",
            ['assignmentid' => $work->assignmentid] + $params);
    }

    /**
     * Стирает решения субъекта и передаёт утраченные стадии единственной доменной операции.
     *
     * @param int $workid Работа.
     * @param list<int> $userids Субъекты.
     */
    private static function remove_subject_decisions(int $workid, array $userids): void {
        global $DB;
        [$recipients, $recipientparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'recipient');
        [$reviewers, $reviewerparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'reviewer');
        $where = "workid = :workid AND (recipientid $recipients OR reviewerid $reviewers)";
        $params = ['workid' => $workid] + $recipientparams + $reviewerparams;
        $rows = $DB->get_records_select('smoothlingua_reviewdecision', $where, $params, 'id', 'id,kind,counted');
        if ($rows === []) {
            return;
        }
        $lost = [];
        foreach ($rows as $receipt) {
            if ((int) $receipt->counted === 1) {
                $lost[$receipt->kind] = true;
            }
        }
        $DB->delete_records_select('smoothlingua_reviewdecision', $where, $params);
        intake::invalidate_fenced($workid, array_keys($lost), 'reviewer_erased');
    }

    /**
     * Удаляет физическую работу и фиксирует переход в действующем контексте.
     *
     * @param int $id Работа.
     * @param context|false $context Контекст для журналирования.
     * @param string $reason Причина удаления.
     */
    private static function remove_work(int $id, context|false $context, string $reason): void {
        global $DB;
        notice::detach($id, time());
        $DB->delete_records('smoothlingua_reviewdecision', ['workid' => $id]);
        $DB->delete_records('smoothlingua_reviewattempt', ['workid' => $id]);
        $DB->delete_records('smoothlingua_reviewwork', ['id' => $id]);
        if ($context !== false) {
            review_queue_cleaned::create([
                'objectid' => $id,
                'context' => $context,
                'userid' => 0,
                'other' => ['kind' => 'work', 'reason' => $reason],
            ])->trigger();
        }
    }

    /**
     * Завершает зависшие удаления после исчезновения курса и его нативных модулей.
     *
     * @param int $courseid Доказанно исчезнувший курс под барьером.
     * @param int $limit Верхняя граница порции.
     * @return bool Обнаружены и обработаны все кандидаты.
     */
    public static function orphaned_course_fenced(int $courseid, int $limit): bool {
        global $DB;
        if ($DB->record_exists('course', ['id' => $courseid])) {
            throw new \moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $works = $DB->get_records('smoothlingua_reviewwork', ['courseid' => $courseid], 'id', 'id,cmid,nodeid,assignmentid', 0, $limit);
        foreach ($works as $work) {
            self::require_orphan($work, $courseid);
            $attemptids = $DB->get_fieldset_sql(
                'SELECT DISTINCT ra.attemptid FROM {smoothlingua_reviewattempt} ra
                  JOIN {smoothlingua_attempt} a ON a.id = ra.attemptid
                  JOIN {smoothlingua_node} n ON n.id = a.nodeid
                  JOIN {smoothlingua_lesson} l ON l.id = n.lessonid AND l.courseid = :courseid
                 WHERE ra.workid = :workid',
                ['workid' => $work->id, 'courseid' => $courseid],
            );
            self::remove_work((int) $work->id, false, 'course_deleted');
            $context = context\module::instance((int) $work->cmid, IGNORE_MISSING);
            foreach (array_chunk($attemptids, 200) as $ids) {
                $DB->delete_records_list('smoothlingua_attemptpart', 'attemptid', $ids);
                if ($context !== false) {
                    $storage = get_file_storage();
                    foreach ($ids as $id) {
                        $storage->delete_area_files($context->id, 'mod_smoothlingua', 'attemptasset', $id);
                    }
                }
            }
        }
        $notices = $DB->get_records(notice::TABLE, ['courseid' => $courseid], 'id', 'id', 0, $limit);
        if ($notices !== []) {
            $DB->delete_records_list(notice::TABLE, 'id', array_keys($notices));
        }
        return (count($works) < $limit || !$DB->record_exists('smoothlingua_reviewwork', ['courseid' => $courseid]))
            && (count($notices) < $limit || !$DB->record_exists(notice::TABLE, ['courseid' => $courseid]));
    }

    /**
     * Проверяет, что остаточная работа не ссылается на действующий чужой носитель или курс.
     *
     * @param \stdClass $work Остаточная работа.
     * @param int $courseid Исчезнувший курс.
     */
    private static function require_orphan(\stdClass $work, int $courseid): void {
        global $DB;
        if ($DB->record_exists('course', ['id' => $courseid])
                || $DB->record_exists('course_modules', ['id' => $work->cmid])
                || $DB->record_exists_sql(
                    'SELECT 1 FROM {smoothlingua_node} n JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                      WHERE n.id = :nodeid AND l.courseid <> :courseid',
                    ['nodeid' => $work->nodeid, 'courseid' => $courseid],
                ) || $DB->record_exists_sql(
                    'SELECT 1 FROM {smoothlingua_reviewattempt} ra
                      JOIN {smoothlingua_attempt} a ON a.id = ra.attemptid
                      JOIN {smoothlingua_node} n ON n.id = a.nodeid JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                     WHERE ra.workid = :workid AND l.courseid <> :courseid',
                    ['workid' => $work->id, 'courseid' => $courseid],
                ) || $DB->record_exists_sql(
                    'SELECT 1 FROM {smoothlingua_reviewattempt} ra
                      JOIN {smoothlingua_attempt} a ON a.id = ra.attemptid
                      JOIN {smoothlingua_node} n ON n.id = a.nodeid
                      JOIN {smoothlingua_node} wn ON wn.id = :nodeid
                     WHERE ra.workid = :workid AND n.lessonid <> wn.lessonid',
                    ['workid' => $work->id, 'nodeid' => $work->nodeid],
                ) || ($work->assignmentid !== null && $DB->record_exists_sql(
                    'SELECT 1 FROM {smoothlingua_grpassign} ga JOIN {smoothlingua_groupcfg} cfg ON cfg.id = ga.cfgid
                      JOIN {smoothlingua_node} n ON n.id = cfg.nodeid JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                     WHERE ga.id = :assignmentid AND l.courseid <> :courseid',
                    ['assignmentid' => $work->assignmentid, 'courseid' => $courseid],
                ))) {
            throw new \moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * Убирает части и файлы снимков, принадлежащие попыткам удаляемых субъектов.
     *
     * @param int $lessonid Урок.
     * @param context|false $context Модульный контекст при его наличии.
     * @param list<int>|null $userids Субъекты, либо все.
     */
    private static function remove_snapshots(int $lessonid, context|false $context, ?array $userids): void {
        global $DB;
        $params = ['lessonid' => $lessonid];
        $sql = 'SELECT a.id FROM {smoothlingua_attempt} a JOIN {smoothlingua_node} n ON n.id = a.nodeid WHERE n.lessonid = :lessonid';
        if ($userids !== null) {
            [$users, $userparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'owner');
            $sql .= " AND a.userid $users";
            $params += $userparams;
        }
        $DB->delete_records_subquery('smoothlingua_attemptpart', 'attemptid', 'id', $sql, $params);
        if (!$context instanceof context\module) {
            return;
        }
        $storage = get_file_storage();
        if ($userids === null) {
            $storage->delete_area_files($context->id, 'mod_smoothlingua', 'attemptasset');
        } else {
            $storage->delete_area_files_select($context->id, 'mod_smoothlingua', 'attemptasset', "IN ($sql)", $params);
        }
    }
}
