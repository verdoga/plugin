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

use cm_info;
use mod_smoothlingua\local\assignment\context as assignment_context;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\player\review_source;
use stdClass;
use UnexpectedValueException;

/**
 * Связывает зарегистрированную версию с точным элементом и доказательством источника.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class work {
    /** @var list<string> Стадии в порядке маршрута. */
    public const array KINDS = ['peer', 'teacher'];

    /** @var list<string> Хранимые состояния работы. */
    public const array STATES = ['open', 'reviewed', 'blocked', 'closed', 'superseded'];

    /** @var array<string,string> Поле отметки принятой попытки для каждой стадии. */
    public const array FLAGS = ['peer' => 'ispeerreviewed', 'teacher' => 'isteacherreviewed'];

    /**
     * @param int $reviewid ID версии.
     * @return stdClass|null Работа и координаты её постоянного урока.
     */
    public static function record(int $reviewid): ?stdClass {
        global $DB;

        $sql = self::record_select() . ' AND w.id = :reviewid';
        $row = $DB->get_record_sql($sql, ['reviewid' => $reviewid, 'modname' => 'smoothlingua']);
        return $row === false ? null : $row;
    }

    /**
     * @param list<int> $reviewids Версии из допущенной порции обзора.
     * @return array<int,stdClass> Работы и координаты подтверждённых уроков по ID версии.
     */
    public static function overview_records(array $reviewids): array {
        global $DB;

        if ($reviewids === []) {
            return [];
        }
        [$condition, $params] = $DB->get_in_or_equal($reviewids, SQL_PARAMS_NAMED, 'reviewid');
        $sql = self::record_select() . " AND w.id $condition";
        return $DB->get_records_sql($sql, $params + ['modname' => 'smoothlingua']);
    }

    /** Возвращает общую проверку координат и владельца постоянного узла. */
    private static function record_select(): string {
        return "SELECT w.*, s.id AS instanceid, n.lessonid, l.sourcekey AS lessonsourcekey
                  FROM {smoothlingua_reviewwork} w
                  JOIN {course_modules} cm ON cm.id = w.cmid AND cm.course = w.courseid
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {course} c ON c.id = w.courseid
                  JOIN {smoothlingua} s ON s.id = cm.instance AND s.course = w.courseid
                  JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = w.courseid
                  JOIN {smoothlingua_node} n ON n.id = w.nodeid AND n.lessonid = l.id
                 WHERE cm.deletioninprogress = 0";
    }

    /**
     * @param int $courseid Курс зарегистрированной области.
     * @param int $cmid Элемент курса.
     * @param int|null $instanceid Подтверждённый экземпляр, если уже известен.
     * @return cm_info|null Элемент для внутренних вычислений без подмены проверяемого пользователя.
     */
    public static function module(int $courseid, int $cmid, ?int $instanceid = null): ?cm_info {
        global $DB;

        if (!$DB->record_exists('course', ['id' => $courseid])) {
            return null;
        }
        $cm = get_fast_modinfo($courseid, -1)->get_cms()[$cmid] ?? null;
        if ($cm === null || $cm->modname !== 'smoothlingua' || $cm->deletioninprogress
                || ($instanceid !== null && (int) $cm->instance !== $instanceid)) {
            return null;
        }
        return $cm;
    }

    /**
     * @param cm_info $cm Запрошенный элемент.
     * @param stdClass $row Проверенная область версии.
     * @return bool Версия относится к этому элементу.
     */
    public static function matches_module(cm_info $cm, stdClass $row): bool {
        return $cm->modname === 'smoothlingua' && !$cm->deletioninprogress && (int) $cm->id === (int) $row->cmid
            && (int) $cm->instance === (int) $row->instanceid && (int) $cm->course === (int) $row->courseid;
    }

    /**
     * @param stdClass $row Версия с доказанным уроком.
     * @return array<int,stdClass> Принадлежащие версии попытки по ID.
     */
    public static function links(stdClass $row): array {
        global $DB;

        $sql = "SELECT ra.attemptid, ra.id, ra.requiresreview, ra.peercovered, ra.teachercovered,
                       a.nodeid, a.userid, a.ispeerreviewed, a.isteacherreviewed, g.assignmentid, g.passno
                  FROM {smoothlingua_reviewattempt} ra
                  JOIN {smoothlingua_attempt} a ON a.id = ra.attemptid
                  JOIN {smoothlingua_node} n ON n.id = a.nodeid AND n.lessonid = :lessonid
             LEFT JOIN {smoothlingua_grpwork} g ON g.attemptid = a.id
                 WHERE ra.workid = :workid AND a.timesubmitted > 0
              ORDER BY ra.attemptid";
        return $DB->get_records_sql($sql, ['lessonid' => $row->lessonid, 'workid' => $row->id]);
    }

    /**
     * Читает сохранённую область версии до получения блокировок или исторического результата.
     *
     * @param stdClass $row Версия с доказанным уроком.
     * @param array<int,stdClass> $links Сохранённые связи с принятыми попытками.
     * @return array{assignmentid:?int,groupid:?int,authorids:list<int>,passno:?int}|null Проверенная область.
     */
    public static function stored_scope(stdClass $row, array $links): ?array {
        global $DB;

        if (!self::matches_stored_key($row, $links)
                || count($links) !== $DB->count_records('smoothlingua_reviewattempt', ['workid' => $row->id])) {
            return null;
        }
        return self::scope_for_links($row, $links);
    }

    /**
     * Читает все связи порции в одном снимке SQL, включая незамкнутые ссылки для проверки полноты.
     *
     * @param array<int,stdClass> $rows Допущенные действующие версии с подтверждённым уроком.
     * @return array<int,array{links:array<int,stdClass>,validscope:bool}> Связи и результат проверки исторической области.
     */
    public static function overview_sources(array $rows): array {
        global $DB;

        if ($rows === []) {
            return [];
        }
        [$condition, $params] = $DB->get_in_or_equal(array_keys($rows), SQL_PARAMS_NAMED, 'workid');
        $sql = "SELECT ra.id, ra.workid, ra.attemptid, ra.requiresreview, ra.peercovered, ra.teachercovered,
                       a.nodeid, a.userid, a.ispeerreviewed, a.isteacherreviewed, g.assignmentid, g.passno,
                       wn.lessonid
                  FROM {smoothlingua_reviewattempt} ra
                  JOIN {smoothlingua_reviewwork} w ON w.id = ra.workid
                  JOIN {smoothlingua_node} wn ON wn.id = w.nodeid
             LEFT JOIN {smoothlingua_attempt} a ON a.id = ra.attemptid AND a.timesubmitted > 0
                       AND EXISTS (SELECT 1 FROM {smoothlingua_node} n WHERE n.id = a.nodeid AND n.lessonid = wn.lessonid)
             LEFT JOIN {smoothlingua_grpwork} g ON g.attemptid = a.id
                 WHERE ra.workid $condition
              ORDER BY ra.workid, ra.attemptid";
        $links = [];
        $counts = [];
        foreach ($DB->get_records_sql($sql, $params) as $link) {
            $workid = (int) $link->workid;
            $counts[$workid] = ($counts[$workid] ?? 0) + 1;
            if ($link->nodeid !== null && (int) $link->lessonid === (int) $rows[$workid]->lessonid) {
                $links[$workid][(int) $link->attemptid] = $link;
            }
        }
        $sources = [];
        foreach ($rows as $workid => $row) {
            $members = $links[$workid] ?? [];
            $sources[$workid] = [
                'links' => $members,
                'validscope' => self::matches_stored_key($row, $members) && count($members) === $counts[$workid]
                    && self::scope_for_links($row, $members) !== null,
            ];
        }
        return $sources;
    }

    /**
     * @param stdClass $row Версия с подтверждённым уроком.
     * @param array<int,stdClass> $links Связи по ID принятой попытки.
     * @return bool Ключ версии охватывает все отобранные связи.
     */
    private static function matches_stored_key(stdClass $row, array $links): bool {
        return $links !== [] && identity::is_digest($row->scopekey)
            && identity::sourcekey($row->scopekey, array_keys($links)) === $row->sourcekey;
    }

    /**
     * @param stdClass $row Версия с доказанным уроком.
     * @param array<int,stdClass> $links Связи после проверки ключа и полноты.
     * @return array{assignmentid:?int,groupid:?int,authorids:list<int>,passno:?int}|null Проверенная область.
     */
    private static function scope_for_links(stdClass $row, array $links): ?array {
        if ($row->sourcekind === 'attempt' && $row->assignmentid === null && count($links) === 1) {
            $link = reset($links);
            return (int) $link->nodeid === (int) $row->nodeid ? self::personal_scope($row, $link) : null;
        }
        if ($row->sourcekind !== 'cycle' || $row->assignmentid === null) {
            return null;
        }
        return self::cycle_scope($row, $links);
    }

    /**
     * @param stdClass $row Зарегистрированная версия.
     * @param stdClass $link Сохранённая попытка её автора.
     * @return array|null Историческая область личной сдачи.
     */
    private static function personal_scope(stdClass $row, stdClass $link): ?array {
        global $DB;

        $authorid = (int) $link->userid;
        $assignmentid = $link->assignmentid === null ? null : (int) $link->assignmentid;
        $passno = $link->passno === null ? null : (int) $link->passno;
        $assignment = $assignmentid === null ? null : self::assignment($row, $assignmentid);
        if ($authorid < 1 || ($assignmentid !== null
                && ($assignment === null || (int) $assignment->swaproles !== 0 || $passno !== 1))) {
            return null;
        }
        if ($assignmentid !== null && (!$DB->record_exists('smoothlingua_grprole', [
            'assignmentid' => $assignmentid, 'userid' => $authorid,
        ]) || !$DB->record_exists('smoothlingua_grppass', [
            'assignmentid' => $assignmentid, 'userid' => $authorid, 'passno' => $passno,
        ]))) {
            return null;
        }
        $key = identity::scopekey((int) $row->courseid, (int) $row->cmid, (int) $row->nodeid, $assignmentid, $authorid, $passno);
        if ($key !== $row->scopekey) {
            return null;
        }
        $groupid = $assignment === null ? null : (int) $assignment->groupid;
        return ['authorids' => [$authorid]] + compact('assignmentid', 'groupid', 'passno');
    }

    /**
     * @param stdClass $row Зарегистрированная версия.
     * @param array<int,stdClass> $links Принятые попытки версии.
     * @return array|null Историческая область полного состава, включая авторов без попытки.
     */
    private static function cycle_scope(stdClass $row, array $links): ?array {
        global $DB;

        $assignmentid = (int) $row->assignmentid;
        $assignment = self::assignment($row, $assignmentid);
        if ($assignment === null || (int) $assignment->swaproles !== 1 || (int) $assignment->targetid !== (int) $row->nodeid) {
            return null;
        }
        $key = identity::scopekey((int) $row->courseid, (int) $row->cmid, (int) $row->nodeid, $assignmentid, null, null);
        if ($key !== $row->scopekey) {
            return null;
        }
        $authorids = array_map('intval', $DB->get_fieldset_select(
            'smoothlingua_grprole',
            'userid',
            'assignmentid = :assignmentid ORDER BY userid',
            ['assignmentid' => $assignmentid],
        ));
        $passno = (int) $assignment->passcount;
        if ($passno < 2 || count($authorids) !== $passno || count(array_unique($authorids)) !== $passno) {
            return null;
        }
        foreach ($links as $link) {
            if ((int) $link->assignmentid !== $assignmentid || !in_array((int) $link->userid, $authorids, true)
                    || (int) $link->passno < 1 || (int) $link->passno > $passno) {
                return null;
            }
        }
        $groupid = (int) $assignment->groupid;
        return compact('assignmentid', 'groupid', 'authorids', 'passno');
    }

    /**
     * @param stdClass $row Версия с доказанным уроком.
     * @param int $assignmentid Историческое назначение.
     * @return stdClass|null Принадлежащее тому же уроку назначение.
     */
    private static function assignment(stdClass $row, int $assignmentid): ?stdClass {
        global $DB;

        $sql = "SELECT a.id, a.groupid, a.passcount, a.swaproles, cfg.nodeid AS targetid
                  FROM {smoothlingua_grpassign} a
                  JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                  JOIN {smoothlingua_node} n ON n.id = cfg.nodeid AND n.lessonid = :lessonid
                 WHERE a.id = :assignmentid";
        $assignment = $DB->get_record_sql($sql, ['lessonid' => $row->lessonid, 'assignmentid' => $assignmentid]);
        return $assignment === false ? null : $assignment;
    }

    /**
     * @param stdClass $row Работа с подтверждённым уроком.
     * @param array<int,stdClass> $links Точные сохранённые связи.
     * @return array Доказательство текущего источника владельца.
     */
    public static function proof(stdClass $row, array $links): array {
        if ($row->sourcekind === 'cycle' && (int) $row->assignmentid > 0) {
            return review_source::cycle((int) $row->cmid, (int) $row->assignmentid);
        }
        if ($row->sourcekind === 'attempt' && count($links) === 1) {
            return review_source::attempt((int) array_key_first($links));
        }
        return ['status' => 'source_unavailable', 'scope' => null, 'attempts' => []];
    }

    /**
     * @param stdClass $row Работа с подтверждённым уроком.
     * @param array<int,stdClass> $links Точные сохранённые связи.
     * @return array Доказательство для чтения, с отказом при нарушении целостности источника.
     */
    public static function read_proof(stdClass $row, array $links): array {
        try {
            return self::proof($row, $links);
        } catch (UnexpectedValueException) {
            return ['status' => 'source_unavailable', 'scope' => null, 'attempts' => []];
        }
    }

    /**
     * @param array $proof Доказательство полного набора.
     * @return bool Последний полный набор совпадает с ключом, который принял владелец.
     */
    public static function has_cycle_pin(array $proof): bool {
        if ($proof['scope']['sourcekind'] !== 'cycle') {
            return true;
        }
        return $proof['scope']['reviewproofkey'] === review_source::cycle_key(array_keys($proof['attempts']));
    }

    /**
     * @param stdClass $row Версия с доказанным уроком.
     * @param array $scope Область, подтверждённая владельцем.
     * @return bool Область принадлежит этой неизменяемой версии.
     */
    public static function matches_scope(stdClass $row, array $scope): bool {
        return $scope['courseid'] === (int) $row->courseid && $scope['cmid'] === (int) $row->cmid
            && $scope['lessonid'] === (int) $row->lessonid && $scope['lessonsourcekey'] === $row->lessonsourcekey
            && $scope['nodeid'] === (int) $row->nodeid && $scope['sourcekind'] === $row->sourcekind
            && identity::owner_scope($scope) === $row->scopekey;
    }

    /**
     * @param stdClass $row Зарегистрированная версия.
     * @param array $proof Текущий ответ владельца.
     * @param array<int,stdClass> $links Связи точной версии.
     * @return bool Каждая сохранённая попытка совпадает с текущим принятым набором.
     */
    public static function matches_version(stdClass $row, array $proof, array $links): bool {
        if ($proof['status'] !== 'ready' || $proof['scope'] === null || !self::matches_scope($row, $proof['scope'])
                || !self::has_cycle_pin($proof) || count($links) !== count($proof['attempts'])) {
            return false;
        }
        foreach ($links as $attemptid => $link) {
            $member = $proof['attempts'][$attemptid] ?? null;
            $assignmentid = $link->assignmentid === null ? null : (int) $link->assignmentid;
            $passno = $link->passno === null ? null : (int) $link->passno;
            if ($member === null || $member['userid'] !== (int) $link->userid || $member['nodeid'] !== (int) $link->nodeid
                    || $member['passno'] !== $passno || $proof['scope']['assignmentid'] !== $assignmentid
                    || $member['requiresreview'] !== (bool) $link->requiresreview) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param int $courseid Действующий курс.
     * @return array{epoch:int,peer:bool,teacher:bool} Действующее поколение и независимые режимы.
     */
    public static function modes(int $courseid): array {
        global $DB;

        $epoch = course_settings::epoch($courseid);
        $cfg = $DB->get_record(
            'smoothlingua_coursecfg',
            ['courseid' => $courseid],
            'id, peerreviewenabled, teacherreviewenabled, reviewepoch',
        );
        $peer = !empty($cfg->peerreviewenabled);
        $teacher = !empty($cfg->teacherreviewenabled);
        // Смена поколения между чтениями не выдаёт старую позицию.
        if (!$peer && !$teacher || $cfg === false || $epoch !== (int) $cfg->reviewepoch) {
            return ['epoch' => 0, 'peer' => false, 'teacher' => false];
        }
        return compact('epoch', 'peer', 'teacher');
    }

    /**
     * @param list<int> $courseids Курсы допущенных действующих версий порции.
     * @return array<int,array{epoch:int,peer:bool,teacher:bool}> Согласованные режимы каждого курса.
     */
    public static function overview_modes(array $courseids): array {
        global $DB;

        $DB->mark_tables_for_primary('smoothlingua_coursecfg');
        $records = $DB->get_records_list(
            'smoothlingua_coursecfg',
            'courseid',
            $courseids,
            '',
            'courseid, peerreviewenabled, teacherreviewenabled, reviewepoch',
        );
        $modes = [];
        foreach ($courseids as $courseid) {
            $cfg = $records[$courseid] ?? null;
            $peer = !empty($cfg->peerreviewenabled);
            $teacher = !empty($cfg->teacherreviewenabled);
            $epoch = $peer || $teacher ? (int) $cfg->reviewepoch : 0;
            $modes[$courseid] = compact('epoch', 'peer', 'teacher');
        }
        return $modes;
    }

    /**
     * @param cm_info $cm Авторизованный урок.
     * @param int $userid Автор.
     * @param stdClass $row Версия с доказанным уроком и составом.
     * @param array $scope Сохранённая область.
     * @return bool Владелец разрешил общую историю, в том числе автору без своей попытки.
     */
    public static function can_read_cycle(cm_info $cm, int $userid, stdClass $row, array $scope): bool {
        return $row->sourcekind === 'cycle' && in_array($userid, $scope['authorids'], true)
            && assignment_context::history(
                (int) $cm->id, (int) $row->nodeid, $userid, $scope['assignmentid'], $scope['passno'],
            ) !== null;
    }

    /**
     * @param cm_info $cm Авторизованный урок.
     * @param stdClass $row Версия с доказанным уроком.
     * @return array{title:string,lesson:string} Метаданные задания без чтения ответов или состава.
     */
    public static function labels(cm_info $cm, stdClass $row): array {
        global $DB;

        $sql = "SELECT n.id, n.sourceid, c.title, d.textvalue
                  FROM {smoothlingua_node} n
                  JOIN {smoothlingua_lesson} l ON l.id = n.lessonid AND l.courseid = :courseid
             LEFT JOIN {smoothlingua_content} c ON c.id = l.currentcontentid AND c.lessonid = l.id
             LEFT JOIN {smoothlingua_nodecontent} nc ON nc.nodeid = n.id AND nc.contentid = c.id
             LEFT JOIN {smoothlingua_data} d ON d.nodecontentid = nc.id AND d.parentid IS NULL
                       AND d.datatype = :datatype AND d.datarole = :datarole
                 WHERE n.id = :nodeid AND l.id = :lessonid
              ORDER BY d.sortindex, d.id";
        $rows = $DB->get_records_sql($sql, [
            'nodeid' => $row->nodeid, 'lessonid' => $row->lessonid, 'courseid' => $row->courseid,
            'datatype' => 'text', 'datarole' => 'title',
        ], 0, 1);
        $metadata = reset($rows);
        $lesson = text_storage::decode($metadata->title ?? null) ?? (string) $cm->name;
        $title = text_storage::decode($metadata->textvalue ?? $metadata->sourceid ?? null) ?? $lesson;
        return compact('title', 'lesson');
    }
}
