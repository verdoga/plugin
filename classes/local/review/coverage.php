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

namespace mod_smoothlingua\local\review;

use invalid_parameter_exception;
use stdClass;

/**
 * Связывает фактические подтверждения стадии с отметками точных попыток.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class coverage {
    /**
     * @param stdClass $decision Запись принятого подтверждения.
     * @return bool Подтверждение содержит минимальное валидное доказательство факта.
     */
    public static function is_receipt(stdClass $decision): bool {
        return $decision->state === 'reviewed' && (int) $decision->reviewerid > 0 && (int) $decision->timeconfirmed > 0
            && $decision->queuekey === null && identity::is_digest($decision->operationkey)
            && ($decision->kind === 'teacher'
                ? (int) $decision->recipientid === 0
                : $decision->kind === 'peer' && (int) $decision->recipientid === (int) $decision->reviewerid);
    }

    /**
     * @param array<int,stdClass> $decisions Записи одной стадии.
     * @return bool Остался непустой и валидный набор засчитанных подтверждений.
     */
    public static function has_counted_proof(array $decisions): bool {
        $counted = array_filter($decisions, static fn(stdClass $decision): bool => (bool) $decision->counted);
        return $counted !== [] && array_all($counted, self::is_receipt(...));
    }

    /**
     * @param string $kind Завершённая стадия.
     * @param array<int,stdClass> $links Принятые попытки версии.
     * @param list<int> $decisions Подтверждения, которыми завершена стадия.
     * @return array<int,int> Попытки с новой отметкой и их владельцы.
     */
    public static function stamp(string $kind, array $links, array $decisions): array {
        global $DB;

        foreach ($decisions as $decisionid) {
            $DB->set_field('smoothlingua_reviewdecision', 'counted', 1, ['id' => $decisionid]);
        }
        $flag = work::FLAGS[$kind];
        $authors = [];
        foreach ($links as $link) {
            if ((int) $link->requiresreview !== 1 || (int) $link->$flag !== 0) {
                continue;
            }
            $DB->set_field('smoothlingua_reviewattempt', $kind . 'covered', 1, ['id' => $link->id]);
            $DB->set_field('smoothlingua_attempt', $flag, 1, ['id' => $link->attemptid]);
            $authors[(int) $link->attemptid] = (int) $link->userid;
        }
        return $authors;
    }

    /**
     * @param stdClass $row Работа, потерявшая доказательство стадии.
     * @param string $kind Стадия с удалённым или несопоставленным подтверждением.
     * @param array<int,stdClass> $links Точный состав работы.
     * @return list<int> Попытки, отметка которых зависела от этого доказательства.
     */
    public static function clear(stdClass $row, string $kind, array $links): array {
        global $DB;

        $DB->set_field('smoothlingua_reviewdecision', 'counted', 0, ['workid' => $row->id, 'kind' => $kind, 'counted' => 1]);
        $covered = $kind . 'covered';
        $affected = [];
        foreach ($links as $attemptid => $link) {
            if ((bool) $link->requiresreview && (bool) $link->$covered) {
                $DB->set_field('smoothlingua_reviewattempt', $covered, 0, ['id' => $link->id]);
                $affected[] = $attemptid;
            }
        }
        return $affected;
    }

    /**
     * @param stdClass $row Подтверждённая версия.
     * @param int $attemptid Проверяемая попытка.
     * @param string $kind Стадия, фактически отметившая попытку.
     * @return bool Связь и принятое доказательство сохранились.
     */
    public static function has_mark(stdClass $row, int $attemptid, string $kind): bool {
        global $DB;

        return $row->{$kind . 'state'} === 'reviewed' && $DB->record_exists('smoothlingua_reviewattempt', [
            'workid' => $row->id, 'attemptid' => $attemptid, 'requiresreview' => 1, $kind . 'covered' => 1,
        ]) && self::has_stage_proof($row, $kind);
    }

    /**
     * @param stdClass $row Подтверждённая версия.
     * @param string $kind Стадия, фактически отметившая попытки.
     * @param array<int,stdClass> $links Связи этого снимка версии по ID попытки.
     * @return array<int,stdClass> Связи с сохранённой отметкой, покрытием и доказательством.
     */
    public static function marked_links(stdClass $row, string $kind, array $links): array {
        if ($row->{$kind . 'state'} !== 'reviewed' || !self::has_stage_proof($row, $kind)) {
            return [];
        }
        $covered = $kind . 'covered';
        $flag = work::FLAGS[$kind];
        return array_filter($links, static fn(stdClass $link): bool =>
            (int) $link->requiresreview === 1 && (int) $link->$covered === 1 && (int) $link->$flag === 1);
    }

    /**
     * @param stdClass $row Подтверждённая версия.
     * @param string $kind Стадия с засчитанными подтверждениями.
     * @return bool Действующий набор засчитанных подтверждений.
     */
    private static function has_stage_proof(stdClass $row, string $kind): bool {
        global $DB;

        $decisions = $DB->get_records('smoothlingua_reviewdecision', ['workid' => $row->id, 'kind' => $kind, 'counted' => 1]);
        return self::has_counted_proof($decisions);
    }

    /**
     * Возвращает поля покрытия кандидатов в порядке убывания версий.
     *
     * @param int $cmid Точный элемент.
     * @param int $attemptid Принятая попытка.
     * @param int|null $beforeid Верхняя исключающая граница ID версии.
     * @param int $limit Ограничение размера порции.
     * @return array<int,stdClass> Связанные версии.
     */
    public static function versions(int $cmid, int $attemptid, ?int $beforeid, int $limit): array {
        global $DB;

        $sql = "SELECT w.id, ra.requiresreview, ra.peercovered, ra.teachercovered
                  FROM {smoothlingua_reviewattempt} ra
                  JOIN {smoothlingua_reviewwork} w ON w.id = ra.workid
                 WHERE ra.attemptid = :attemptid AND w.cmid = :cmid";
        $params = compact('attemptid', 'cmid');
        if ($beforeid !== null) {
            $sql .= ' AND w.id < :beforeid';
            $params['beforeid'] = $beforeid;
        }
        return $DB->get_records_sql($sql . ' ORDER BY w.id DESC', $params, 0, $limit);
    }

    /**
     * @param int $cmid Подтверждённый элемент.
     * @param list<int> $attemptids Попытки после ограниченного пересчёта отметок.
     * @return \Generator<int> Версии с унаследованной стадией и точной применимой связью.
     */
    public static function dependent_versions(int $cmid, array $attemptids): \Generator {
        global $DB;

        if ($attemptids === []) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($attemptids, SQL_PARAMS_NAMED, 'inheritedattempt');
        $params += [
            'cmid' => $cmid,
            'peeroff' => 'off', 'peerinheritance' => 'already_reviewed',
            'teacheroff' => 'off', 'teacherinheritance' => 'already_reviewed',
        ];
        $sql = "SELECT w.id
                  FROM {smoothlingua_reviewwork} w
                 WHERE w.cmid = :cmid AND w.id > :cursor
                   AND ((w.peerstate = :peeroff AND w.peerreason = :peerinheritance)
                        OR (w.teacherstate = :teacheroff AND w.teacherreason = :teacherinheritance))
                   AND EXISTS (
                       SELECT 1 FROM {smoothlingua_reviewattempt} ra
                        WHERE ra.workid = w.id AND ra.requiresreview = 1 AND ra.attemptid $insql
                   )
              ORDER BY w.id";
        $cursor = 0;
        do {
            $rows = $DB->get_records_sql($sql, $params + ['cursor' => $cursor], 0, 64);
            foreach (array_keys($rows) as $id) {
                $cursor = (int) $id;
                yield $cursor;
            }
        } while (count($rows) === 64);
    }

    /**
     * @param stdClass $row Точная версия с унаследованной стадией.
     * @param array<int,stdClass> $links Доказанный состав версии.
     * @param string $kind Стадия, претендующая на прежнее покрытие.
     * @return bool Каждую применимую попытку фактически отметила более ранняя работа той же области.
     */
    public static function supports_inherited(stdClass $row, array $links, string $kind): bool {
        $applicable = false;
        foreach ($links as $attemptid => $link) {
            if (!(bool) $link->requiresreview) {
                continue;
            }
            $applicable = true;
            if (!self::surviving_flags((int) $row->cmid, $attemptid, $row)[$kind]) {
                return false;
            }
        }
        return $applicable;
    }

    /**
     * @param int $cmid Доказанный элемент.
     * @param list<int> $attemptids Ограниченный точный список попыток для пересчёта.
     */
    public static function reproject(int $cmid, array $attemptids): void {
        global $DB;

        if (count($attemptids) > 64 || count(array_unique($attemptids, SORT_NUMERIC)) !== count($attemptids)) {
            throw new invalid_parameter_exception();
        }
        if ($attemptids === []) {
            return;
        }
        foreach ($attemptids as $attemptid) {
            if (!is_int($attemptid) || $attemptid < 1) {
                throw new invalid_parameter_exception();
            }
        }
        $attempts = self::module_attempts($cmid, $attemptids);
        if (count($attempts) !== count($attemptids)) {
            throw new invalid_parameter_exception();
        }
        foreach ($attempts as $id => $attempt) {
            $flags = self::surviving_flags($cmid, (int) $id);
            if ((bool) $attempt->ispeerreviewed !== $flags['peer'] || (bool) $attempt->isteacherreviewed !== $flags['teacher']) {
                $DB->update_record('smoothlingua_attempt', [
                    'id' => $id, 'ispeerreviewed' => (int) $flags['peer'], 'isteacherreviewed' => (int) $flags['teacher'],
                ]);
            }
        }
    }

    /**
     * @param int $cmid Подтверждённый элемент.
     * @param list<int> $attemptids Список попыток.
     * @return array<int,stdClass> Ровно те попытки, которые принадлежат уроку.
     */
    private static function module_attempts(int $cmid, array $attemptids): array {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal($attemptids, SQL_PARAMS_NAMED, 'reprojectattempt');
        $sql = "SELECT a.id, a.ispeerreviewed, a.isteacherreviewed
                  FROM {smoothlingua_attempt} a
                  JOIN {smoothlingua_node} n ON n.id = a.nodeid
                  JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                  JOIN {smoothlingua} s ON s.lessonid = l.id AND s.course = l.courseid
                  JOIN {course_modules} cm ON cm.instance = s.id AND cm.course = s.course
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                 WHERE cm.id = :cmid AND a.id $insql AND a.timesubmitted > 0
              ORDER BY a.id";
        return $DB->get_records_sql($sql, $params + ['cmid' => $cmid, 'modname' => 'smoothlingua']);
    }

    /**
     * @param int $cmid Элемент попытки.
     * @param int $attemptid Попытка, отметки которой пересчитываются.
     * @param stdClass|null $dependent Версия, которая может опираться только на более раннюю работу той же области.
     * @return array{peer:bool,teacher:bool} Сохранившиеся подтверждённые отметки.
     */
    private static function surviving_flags(int $cmid, int $attemptid, ?stdClass $dependent = null): array {
        $flags = ['peer' => false, 'teacher' => false];
        $before = $dependent === null ? null : (int) $dependent->id;
        do {
            $versions = self::versions($cmid, $attemptid, $before, 64);
            foreach ($versions as $id => $version) {
                $before = (int) $id;
                if (!(bool) $version->requiresreview || (!(bool) $version->peercovered && !(bool) $version->teachercovered)) {
                    continue;
                }
                $row = work::record($before);
                if ($row === null || ($dependent !== null && $row->scopekey !== $dependent->scopekey)
                        || work::stored_scope($row, work::links($row)) === null) {
                    continue;
                }
                foreach (work::KINDS as $kind) {
                    $flags[$kind] = $flags[$kind] || self::has_mark($row, $attemptid, $kind);
                }
                if ($flags['peer'] && $flags['teacher']) {
                    return $flags;
                }
            }
        } while (count($versions) === 64);
        return $flags;
    }
}
