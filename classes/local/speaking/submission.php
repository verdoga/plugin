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

namespace mod_smoothlingua\local\speaking;

use cm_info;
use core\exception\moodle_exception;
use mod_smoothlingua\local\assignment\cycle;
use stdClass;

/**
 * Связывает личные попытки с доказательством и сохранёнными границами переписки.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class submission {
    /**
     * Читает принятые факты по каноническим SpeakingKey плеера.
     *
     * @param list<array> $keys Ключи автора, урока, ноды, пути и прохода.
     * @param bool $withopeningid Приложить ID первой сдачи для точного порядка границ готовности снимка.
     * @return list<array> Полные ключи с подтверждением, календарными границами и ID последней сдачи.
     */
    public static function read_accepted(array $keys, bool $withopeningid = false): array {
        $groups = [];
        foreach ($keys as $key) {
            if (!self::valid_key($key)) {
                continue;
            }
            $binding = implode(':', [$key['courseid'], $key['cmid'], $key['lessonid'], $key['userid']]);
            $group = self::speech_group($key['nodeid'], $key['assignmentid'], $key['passno']);
            ksort($key);
            $groups[$binding][$group][serialize($key)] = $key;
        }
        $results = [];
        foreach ($groups as $group) {
            $unambiguous = [];
            foreach ($group as $index => $matches) {
                if (count($matches) === 1) {
                    $unambiguous[$index] = reset($matches);
                }
            }
            foreach (array_chunk($unambiguous, 100, true) as $batch) {
                $batch = self::admitted_roles($batch);
                $proofs = self::accepted_batch($batch);
                foreach ($batch as $index => $key) {
                    $record = $proofs[$index] ?? null;
                    $fact = $key + [
                        'submitted' => $record !== null,
                        'firstsubmitted' => $record === null ? null : (int) $record->firstsubmitted,
                        'lastsubmitted' => $record === null ? null : (int) $record->lastsubmitted,
                        'attemptid' => $record === null ? null : (int) $record->id,
                    ];
                    if ($withopeningid) {
                        $fact['firstattemptid'] = $record === null ? null : (int) $record->firstattemptid;
                    }
                    $results[] = $fact;
                }
            }
        }
        return $results;
    }

    /** Группа SQL внутри фиксированного курса, элемента, урока и автора. */
    private static function speech_group(int $nodeid, ?int $assignmentid, ?int $passno): string {
        return $nodeid . ':' . $assignmentid . ':' . $passno;
    }

    /** Выбирает последние доказательства после агрегации всей действительной истории. */
    private static function accepted_batch(array $keys): array {
        global $DB;

        if ($keys === []) {
            return [];
        }
        $params = array_intersect_key(reset($keys), array_flip(['courseid', 'cmid', 'lessonid', 'userid']));
        $predicates = [];
        foreach (array_values($keys) as $index => $key) {
            $params["speechnode$index"] = $key['nodeid'];
            $params["speechowner$index"] = $key['assignmentid'] ?? $key['userid'];
            $joint = $key['assignmentid'] !== null;
            $type = $joint ? 'joint' : 'individual';
            $passparam = "speechpass$index";
            $pass = self::proof_scope($joint, $passparam);
            if ($joint) {
                $params[$passparam] = $key['passno'];
            }
            $predicates[] = "(a.nodeid = :speechnode$index AND c.ownertype = '$type' AND c.ownerid = :speechowner$index AND $pass)";
        }
        $allowed = implode(' OR ', $predicates);
        $from = self::accepted_proofs_sql();
        $partition = 'PARTITION BY a.nodeid, c.ownertype, c.ownerid, gw.passno';
        $sql = "SELECT id, nodeid, assignmentid, passno, firstsubmitted, lastsubmitted, firstattemptid
                  FROM (
                        SELECT a.id, a.nodeid, gw.assignmentid, gw.passno,
                               MIN(a.timesubmitted) OVER ($partition) AS firstsubmitted,
                               FIRST_VALUE(a.id) OVER ($partition ORDER BY a.timesubmitted, a.id) AS firstattemptid,
                               MAX(a.timesubmitted) OVER ($partition) AS lastsubmitted,
                               ROW_NUMBER() OVER ($partition ORDER BY a.timesubmitted DESC, a.id DESC) AS rownumber
                          $from AND ($allowed)
                       ) history
                 WHERE rownumber = 1";
        self::mark_proof_tables();
        $results = [];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
            $assignmentid = $row->assignmentid === null ? null : (int) $row->assignmentid;
            $passno = $row->passno === null ? null : (int) $row->passno;
            $results[self::speech_group((int) $row->nodeid, $assignmentid, $passno)] = $row;
        }
        return $results;
    }

    /** Проверяет наличие всех компонентов доверенного ключа. */
    private static function valid_key(mixed $key): bool {
        if (!is_array($key) || count($key) !== 10 || !is_array($key['ownerpath'] ?? null) || !array_is_list($key['ownerpath'])) {
            return false;
        }
        foreach (['courseid', 'cmid', 'lessonid', 'nodeid', 'userid', 'targetnodeid'] as $name) {
            if (!is_int($key[$name] ?? null) || $key[$name] < 1) {
                return false;
            }
        }
        foreach (['branchnodeid', 'assignmentid', 'passno'] as $name) {
            if (!array_key_exists($name, $key) || ($key[$name] !== null && (!is_int($key[$name]) || $key[$name] < 1))) {
                return false;
            }
        }
        foreach ($key['ownerpath'] as $nodeid) {
            if (!is_int($nodeid) || $nodeid < 1) {
                return false;
            }
        }
        return ($key['assignmentid'] === null) === ($key['passno'] === null);
    }

    /** Возвращает точную принятую границу авторской переписки. */
    public static function accepted_boundary(
        cm_info $cm,
        int $lessonid,
        int $nodeid,
        int $userid,
        int $attemptid,
        int $chatid,
        ?int $assignmentid,
        ?int $passno,
    ): ?int {
        $key = [
            'cmid' => (int) $cm->id, 'courseid' => (int) $cm->course, 'lessonid' => $lessonid,
            'nodeid' => $nodeid, 'userid' => $userid, 'assignmentid' => $assignmentid, 'passno' => $passno,
        ];
        $record = self::boundary_record($key, $attemptid, $chatid);
        return $record === null ? null : (int) $record->throughmessageid;
    }

    /** Находит принятую запись проверенного ключа плеера. */
    public static function accepted_record(array $key): ?stdClass {
        if (!self::valid_key($key) || ($key['assignmentid'] !== null && !self::matches_joint_role($key))) {
            return null;
        }
        return self::boundary_record($key);
    }

    /** Сверяет точный чат, владельца, проход и включительную границу сохранённого источника. */
    private static function boundary_record(array $key, ?int $attemptid = null, ?int $chatid = null): ?stdClass {
        global $DB;
        $joint = $key['assignmentid'] !== null;
        if ($joint !== ($key['passno'] !== null) || ($joint && $key['passno'] < 1)) {
            return null;
        }
        $params = [
            'nodeid' => $key['nodeid'], 'userid' => $key['userid'], 'lessonid' => $key['lessonid'],
            'courseid' => $key['courseid'], 'cmid' => $key['cmid'],
            'ownertype' => $joint ? 'joint' : 'individual', 'ownerid' => $key['assignmentid'] ?? $key['userid'],
        ];
        $pass = self::proof_scope($joint, 'passno');
        if ($joint) {
            $params['passno'] = $key['passno'];
        }
        $specific = '';
        if ($attemptid !== null) {
            $specific = 'AND a.id = :attemptid AND c.id = :chatid';
            $params += compact('attemptid', 'chatid');
        }
        $from = self::accepted_proofs_sql();
        $sql = "SELECT a.id, sw.chatid, sw.throughmessageid
                 $from AND a.nodeid = :nodeid AND c.ownertype = :ownertype AND c.ownerid = :ownerid
                   AND $pass $specific
              ORDER BY a.timesubmitted DESC, a.id DESC";
        self::mark_proof_tables();
        return array_values($DB->get_records_sql($sql, $params, 0, 1))[0] ?? null;
    }

    /** Общий скоуп чтения действительных речевых доказательств. */
    private static function accepted_proofs_sql(): string {
        return "FROM {smoothlingua_attempt} a
                  JOIN {smoothlingua_node} n ON n.id = a.nodeid
                  JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                  JOIN {smoothlingua} s ON s.lessonid = l.id AND s.course = l.courseid
                  JOIN {course_modules} cm ON cm.instance = s.id AND cm.course = l.courseid
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'smoothlingua'
                  JOIN {smoothlingua_spwork} sw ON sw.attemptid = a.id
                  JOIN {smoothlingua_spchat} c ON c.id = sw.chatid AND c.nodeid = a.nodeid
                  JOIN {smoothlingua_spmsg} proof ON proof.id = sw.proofmessageid AND proof.chatid = c.id
                       AND proof.userid = a.userid
                  JOIN {smoothlingua_spmsg} boundary ON boundary.id = sw.throughmessageid AND boundary.chatid = c.id
             LEFT JOIN {smoothlingua_spmsg} baseline ON baseline.id = sw.aftermessageid AND baseline.chatid = c.id
             LEFT JOIN {smoothlingua_spvoice} v ON v.messageid = proof.id
             LEFT JOIN {smoothlingua_grpwork} gw ON gw.attemptid = a.id
                 WHERE a.userid = :userid AND a.iscomplete = 1 AND a.timesubmitted > 0
                   AND l.id = :lessonid AND l.courseid = :courseid AND cm.id = :cmid AND cm.deletioninprogress = 0
                   AND (proof.kind = 'text' OR (proof.kind = 'voice' AND v.id IS NOT NULL))
                   AND boundary.id > 0 AND proof.id <= boundary.id
                   AND (sw.aftermessageid IS NULL OR proof.id > baseline.id)";
    }

    /** Ограничивает доказательство личным или точным совместным проходом. */
    private static function proof_scope(bool $joint, string $passparam): string {
        if (!$joint) {
            return 'gw.id IS NULL AND proof.passno IS NULL';
        }
        return "gw.assignmentid = c.ownerid AND gw.passno = :$passparam AND proof.passno = gw.passno AND EXISTS (
                    SELECT 1 FROM {smoothlingua_grppass} p
                     WHERE p.assignmentid = gw.assignmentid AND p.passno = gw.passno AND p.userid = a.userid)";
    }

    /** Читает результаты последней принятой транзакции. */
    private static function mark_proof_tables(): void {
        global $DB;

        $DB->mark_tables_for_primary(
            'smoothlingua_attempt', 'smoothlingua_grpwork', 'smoothlingua_grppass',
            'smoothlingua_spwork', 'smoothlingua_spchat', 'smoothlingua_spmsg', 'smoothlingua_spvoice',
        );
    }

    /** Находит последнюю принятую работу автора из закрытого собственного чата. */
    public static function history_attemptid(array $scope): ?int {
        global $DB;
        if ($scope['chat'] === null || !in_array($scope['readtier'], ['assignment', 'individual'], true)) {
            return null;
        }
        $sql = "SELECT a.id, gw.passno
                  FROM {smoothlingua_spwork} sw
                  JOIN {smoothlingua_attempt} a ON a.id = sw.attemptid
             LEFT JOIN {smoothlingua_grpwork} gw ON gw.attemptid = a.id
                 WHERE a.nodeid = :nodeid AND a.userid = :userid AND a.timesubmitted IS NOT NULL AND sw.chatid = :chatid
              ORDER BY a.timesubmitted DESC, a.id DESC";
        $nodeid = $scope['identity']['nodeid'];
        $userid = $scope['userid'];
        $chatid = (int) $scope['chat']->id;
        $DB->mark_tables_for_primary('smoothlingua_attempt', 'smoothlingua_spwork', 'smoothlingua_grpwork');
        $row = array_values($DB->get_records_sql($sql, compact('nodeid', 'userid', 'chatid'), 0, 1))[0] ?? null;
        if ($row === null) {
            return null;
        }
        $attemptid = (int) $row->id;
        $through = self::accepted_boundary(
            $scope['cm'], (int) $scope['lessonid'], $nodeid, $userid, $attemptid, $chatid,
            $scope['assignment']['assignmentid'] ?? null, $row->passno === null ? null : (int) $row->passno,
        );
        return $through === null ? null : $attemptid;
    }

    /** Сверяет сохранённое назначение, позицию автора и ветвь данного прохода. */
    private static function matches_joint_role(array $key): bool {
        return self::admitted_roles([$key], allowclosed: true) !== [];
    }

    /** Читает допущенные роли всех совместных ключей одной пачки автора. */
    private static function admitted_roles(array $keys, bool $allowclosed = false): array {
        global $DB;

        $joint = array_filter($keys, static fn(array $key): bool => $key['assignmentid'] !== null);
        if ($joint === []) {
            return $keys;
        }
        $binding = reset($joint);
        $params = array_intersect_key($binding, array_flip(['lessonid', 'userid']));
        $predicates = [];
        foreach (array_values($joint) as $index => $key) {
            $params["roleassignment$index"] = $key['assignmentid'];
            $params["roletarget$index"] = $key['targetnodeid'];
            $params["rolepass$index"] = $key['passno'];
            $predicates[] = "(a.id = :roleassignment$index AND cfg.nodeid = :roletarget$index AND p.passno = :rolepass$index)";
        }
        $allowed = implode(' OR ', $predicates);
        $active = $allowclosed ? '' : 'AND a.timeclosed IS NULL';
        $sql = "SELECT p.id, p.assignmentid, p.passno, cfg.nodeid
                  FROM {smoothlingua_grpassign} a
                  JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                  JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
                  JOIN {smoothlingua_grppass} p ON p.assignmentid = a.id
                 WHERE n.lessonid = :lessonid AND p.userid = :userid
                   AND p.passno >= 1 AND p.passno <= a.currentpass AND p.passno <= a.passcount
                   AND a.mode IN ('pair', 'group') $active AND ($allowed)";
        $DB->mark_tables_for_primary('smoothlingua_grpassign', 'smoothlingua_grppass', 'smoothlingua_grprole', 'smoothlingua_groupcfg');
        $passes = [];
        foreach ($DB->get_records_sql($sql, $params) as $pass) {
            $passes[$pass->assignmentid][$pass->passno] = (int) $pass->nodeid;
        }
        if ($passes === []) {
            return array_diff_key($keys, $joint);
        }
        $positions = [];
        foreach ($DB->get_records_list('smoothlingua_grprole', 'assignmentid', array_keys($passes)) as $row) {
            $positions[$row->assignmentid][$row->roleindex] = $row;
        }
        foreach ($joint as $index => $key) {
            $roles = $positions[$key['assignmentid']] ?? [];
            $initial = (int) (array_column($roles, 'roleindex', 'userid')[$key['userid']] ?? 0);
            $position = $initial >= 1 && $initial <= count($roles)
                ? ($roles[cycle::role_index($initial, $key['passno'], count($roles))] ?? null)
                : null;
            if (($passes[$key['assignmentid']][$key['passno']] ?? null) !== $key['targetnodeid'] || $position === null
                    || ($position->branchnodeid === null ? null : (int) $position->branchnodeid) !== $key['branchnodeid']) {
                unset($keys[$index]);
            }
        }
        return $keys;
    }

    /**
     * Читает принятую попытку, открытый повтор и собственное доказательство.
     *
     * @param stdClass $chat Проверенный чат.
     * @param int $userid Автор.
     * @param int|null $passno Проход или null при личной работе.
     * @return array{accepted:?stdClass,draft:?stdClass,proof:int} Состояние текущего ключа.
     */
    public static function state(stdClass $chat, int $userid, ?int $passno): array {
        $accepted = self::find_work($chat, $userid, $passno, 'a.iscomplete = 1 AND a.timesubmitted IS NOT NULL');
        $draft = self::find_work($chat, $userid, $passno, 'a.iscomplete = 0 AND a.timesubmitted IS NULL');
        return [
            'accepted' => $accepted,
            'draft' => $draft,
            'proof' => self::proof($chat, $userid, $passno, (int) ($draft->aftermessageid ?? 0)),
        ];
    }

    /**
     * Находит принятую команду Done до сверки показанного состоянием формы черновика.
     *
     * @param stdClass $chat Проверенный чат.
     * @param int $userid Автор.
     * @param int|null $passno Проход или null при личной работе.
     * @param string $operation Ключ команды формы.
     * @param int $workid Показанный ID черновика или 0 для первой работы.
     * @return int|null Принятая попытка, если уже записана.
     */
    public static function replay_done(stdClass $chat, int $userid, ?int $passno, string $operation, int $workid): ?int {
        $prior = self::find_work(
            $chat,
            $userid,
            $passno,
            'a.iscomplete = 1 AND a.timesubmitted IS NOT NULL AND a.submissionkey = :operation',
            ['operation' => $operation],
        );
        if ($prior === null) {
            return null;
        }
        if ($prior->submissionhash !== self::done_hash($workid) || ($workid > 0 && $workid !== (int) $prior->attemptid)) {
            throw new moodle_exception('invalidrequest');
        }
        return (int) $prior->attemptid;
    }

    /**
     * Находит первый повтор после указанной сдачи, даже когда он уже принят.
     *
     * @param stdClass $chat Проверенный чат.
     * @param int $userid Автор.
     * @param int|null $passno Проход или null при личной работе.
     * @param int $acceptedid ID принятой попытки, от которой выполнен повтор.
     * @return int|null ID первоначальной повторной попытки.
     */
    public static function replay_redo(stdClass $chat, int $userid, ?int $passno, int $acceptedid): ?int {
        $prior = self::find_work(
            $chat,
            $userid,
            $passno,
            'a.id = :acceptedid AND a.iscomplete = 1 AND a.timesubmitted IS NOT NULL',
            ['acceptedid' => $acceptedid],
        );
        if ($prior === null) {
            return null;
        }
        $next = self::find_work($chat, $userid, $passno, 'a.attemptno > :priorno', ['priorno' => $prior->attemptno], true);
        return $next === null ? null : (int) $next->attemptid;
    }

    /**
     * Открывает повтор от предъявленной принятой работы под блокировкой вызывающего.
     *
     * @param stdClass $chat Проверенный чат.
     * @param int $userid Автор.
     * @param int|null $passno Проход или null при личной работе.
     * @param int $contentversion Версия текущей публикации.
     * @param int $acceptedid Показанный ID принятой попытки.
     * @param int $now Момент записи.
     * @return int|null Новый черновик или null для устаревшей формы.
     */
    public static function redo(
        stdClass $chat,
        int $userid,
        ?int $passno,
        int $contentversion,
        int $acceptedid,
        int $now,
    ): ?int {
        global $DB;
        $state = self::state($chat, $userid, $passno);
        if ($state['draft'] !== null || (int) ($state['accepted']->attemptid ?? 0) !== $acceptedid) {
            return null;
        }
        $id = self::create_attempt($chat, $userid, $passno, $contentversion, $now);
        $DB->insert_record('smoothlingua_spwork', [
            'attemptid' => $id, 'chatid' => $chat->id, 'aftermessageid' => self::last_message($chat),
        ]);
        return $id;
    }

    /**
     * Принимает первую работу или показанный повтор под блокировкой вызывающего.
     *
     * @param stdClass $chat Проверенный чат.
     * @param int $userid Автор.
     * @param int|null $passno Проход или null при личной работе.
     * @param int $contentversion Версия текущей публикации.
     * @param string $operation Ключ команды формы.
     * @param int $workid Показанный ID черновика или 0 для первой работы.
     * @param int $now Момент записи.
     * @return int|null Принятая попытка или null для устаревшей формы.
     */
    public static function done(
        stdClass $chat,
        int $userid,
        ?int $passno,
        int $contentversion,
        string $operation,
        int $workid,
        int $now,
        int $reviewepoch = 0,
    ): ?int {
        global $DB;
        $state = self::state($chat, $userid, $passno);
        $draft = $state['draft'];
        if (($draft === null && $state['accepted'] !== null) || (int) ($draft->attemptid ?? 0) !== $workid) {
            return null;
        }
        if ($state['proof'] === 0) {
            throw new moodle_exception('speakingworknotready', 'mod_smoothlingua');
        }

        $id = $draft === null ? self::create_attempt($chat, $userid, $passno, $contentversion, $now) : $workid;
        $work = [
            'attemptid' => $id, 'chatid' => $chat->id, 'proofmessageid' => $state['proof'],
            'throughmessageid' => self::last_message($chat),
        ];
        if ($draft === null) {
            $DB->insert_record('smoothlingua_spwork', $work);
        } else {
            $DB->update_record('smoothlingua_spwork', $work + ['id' => $draft->id]);
        }
        $DB->update_record('smoothlingua_attempt', [
            'id' => $id, 'contentversion' => $contentversion, 'iscomplete' => 1, 'timesubmitted' => $now,
            'reviewepoch' => $reviewepoch, 'timemodified' => $now, 'submissionkey' => $operation, 'submissionhash' => self::done_hash($workid),
        ]);
        return $id;
    }

    /** Находит попытку в точном чате, проходе и направлении, дополняя проверку условием вызывающего. */
    private static function find_work(
        stdClass $chat,
        int $userid,
        ?int $passno,
        string $filter,
        array $params = [],
        bool $ascending = false,
    ): ?stdClass {
        global $DB;
        $params += ['chatid' => $chat->id, 'nodeid' => $chat->nodeid, 'userid' => $userid];
        $scope = 'gw.id IS NULL';
        if ($passno !== null) {
            $scope = 'gw.assignmentid = :assignmentid AND gw.passno = :passno';
            $params += ['assignmentid' => $chat->ownerid, 'passno' => $passno];
        }
        $direction = $ascending ? 'ASC' : 'DESC';
        $sql = "SELECT sw.*, a.attemptno, a.submissionhash
                  FROM {smoothlingua_spwork} sw
                  JOIN {smoothlingua_attempt} a ON a.id = sw.attemptid
             LEFT JOIN {smoothlingua_grpwork} gw ON gw.attemptid = a.id
                 WHERE sw.chatid = :chatid AND a.nodeid = :nodeid AND a.userid = :userid AND $scope AND $filter
              ORDER BY a.attemptno $direction";
        return array_values($DB->get_records_sql($sql, $params, 0, 1))[0] ?? null;
    }

    /** Распределяет очередной номер под общей блокировкой курса. */
    private static function create_attempt(stdClass $chat, int $userid, ?int $passno, int $contentversion, int $now): int {
        global $DB;
        $params = ['nodeid' => $chat->nodeid, 'userid' => $userid];
        $highest = $DB->get_field_select(
            'smoothlingua_attempt',
            'MAX(attemptno)',
            'nodeid = :nodeid AND userid = :userid',
            $params,
        );
        $id = (int) $DB->insert_record('smoothlingua_attempt', $params + [
            'attemptno' => (int) $highest + 1, 'timecreated' => $now, 'timemodified' => $now,
            'contentversion' => $contentversion,
        ]);
        if ($passno !== null) {
            $DB->insert_record('smoothlingua_grpwork', ['attemptid' => $id, 'assignmentid' => $chat->ownerid, 'passno' => $passno]);
        }
        return $id;
    }

    /** Находит собственное пользовательское сообщение прохода после сохранённой границы. */
    private static function proof(stdClass $chat, int $userid, ?int $passno, int $after): int {
        global $DB;
        $params = ['chatid' => $chat->id, 'userid' => $userid, 'afterid' => $after];
        $scope = 'm.passno IS NULL';
        if ($passno !== null) {
            $scope = 'm.passno = :passno';
            $params['passno'] = $passno;
        }
        $sql = "SELECT MAX(m.id)
                  FROM {smoothlingua_spmsg} m
             LEFT JOIN {smoothlingua_spvoice} v ON v.messageid = m.id
                 WHERE m.chatid = :chatid AND m.userid = :userid AND m.id > :afterid AND $scope
                   AND (m.kind = 'text' OR (m.kind = 'voice' AND v.id IS NOT NULL))";
        return (int) $DB->get_field_sql($sql, $params);
    }

    /** Возвращает ID последней строки чата либо отсутствие границы. */
    private static function last_message(stdClass $chat): ?int {
        global $DB;
        $id = (int) $DB->get_field_select('smoothlingua_spmsg', 'MAX(id)', 'chatid = :chatid', ['chatid' => $chat->id]);
        return $id > 0 ? $id : null;
    }

    /** Связывает сохранённую команду с показанным на форме ID работы. */
    private static function done_hash(int $workid): string {
        return hash('sha256', $workid === 0 ? 'speaking:done:initial' : 'speaking:done:repeat');
    }
}
