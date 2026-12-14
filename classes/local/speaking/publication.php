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
use stdClass;

/**
 * Фиксирует разрешённую границу общих результатов речевой практики.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class publication {
    /**
     * Расширяет срез после подтверждённого завершения под блокировками и в транзакции цикла.
     *
     * @param cm_info $cm Элемент курса, которому принадлежит назначение.
     * @param int $assignmentid Действующее совместное назначение.
     * @param int $passno Подтверждённый финальный проход.
     * @param array<int,list<int>> $speakingnodesbyuser Обязательные ноды своей ветви каждого участника.
     */
    public static function freeze(cm_info $cm, int $assignmentid, int $passno, array $speakingnodesbyuser): void {
        global $DB;
        $sql = "SELECT n.lessonid
                  FROM {smoothlingua_grpassign} a
                  JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                  JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
                 WHERE a.id = :assignmentid AND a.currentpass = :passno AND a.currentpass = a.passcount
                   AND a.timeclosed IS NULL AND a.mode IN ('pair', 'group')";
        $lessonid = $DB->get_field_sql($sql, compact('assignmentid', 'passno'));
        if ($lessonid === false || self::open_repeats($assignmentid) !== []) {
            return;
        }
        $boundaries = self::completed_boundaries($cm, (int) $lessonid, $assignmentid, $passno, $speakingnodesbyuser);
        foreach ($boundaries as $chatid => $through) {
            $published = $DB->get_field('smoothlingua_spchat', 'publishedthroughid', ['id' => $chatid], MUST_EXIST);
            if ($through > (int) $published) {
                $DB->set_field('smoothlingua_spchat', 'publishedthroughid', $through, ['id' => $chatid]);
            }
        }
    }

    /**
     * Читает открытые повторы назначения, включая прежние проходы и удалённые из урока ноды.
     *
     * @param int $assignmentid Совместное назначение.
     * @param int|null $passno Ограничение текущим проходом при обмене ролями.
     * @param int|null $chatid Ограничение чатом при проверке опубликованной границы.
     * @return array<int,stdClass> Черновики с автором, нодой и проверенной нижней границей.
     */
    public static function open_repeats(int $assignmentid, ?int $passno = null, ?int $chatid = null): array {
        global $DB;
        $params = ['assignmentid' => $assignmentid];
        $scope = '';
        if ($passno !== null) {
            $scope .= ' AND gw.passno = :passno';
            $params['passno'] = $passno;
        }
        if ($chatid !== null) {
            $scope .= ' AND c.id = :chatid';
            $params['chatid'] = $chatid;
        }
        $sql = "SELECT a.id, a.userid, a.nodeid, baseline.id AS baselineid
                  FROM {smoothlingua_grpwork} gw
                  JOIN {smoothlingua_attempt} a ON a.id = gw.attemptid
                  JOIN {smoothlingua_spwork} sw ON sw.attemptid = a.id
                  JOIN {smoothlingua_spchat} c ON c.id = sw.chatid AND c.nodeid = a.nodeid
             LEFT JOIN {smoothlingua_spmsg} baseline ON baseline.id = sw.aftermessageid AND baseline.chatid = c.id
                       AND baseline.passno = gw.passno
                 WHERE gw.assignmentid = :assignmentid AND c.ownerid = gw.assignmentid AND c.ownertype = 'joint'
                   AND a.iscomplete = 0 AND a.timesubmitted IS NULL $scope";
        $DB->mark_tables_for_primary('smoothlingua_grpwork', 'smoothlingua_attempt', 'smoothlingua_spwork', 'smoothlingua_spmsg');
        return $DB->get_records_sql($sql, $params);
    }

    /**
     * Сверяет сохранённый срез, в том числе выпущенный до проверки принятых границ.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $lessonid Урок проверенного чата.
     * @param stdClass $chat Совместный чат, допущенный по правам группы.
     * @return int|null Верхняя граница общего просмотра.
     */
    public static function read_through(cm_info $cm, int $lessonid, stdClass $chat): ?int {
        global $DB;
        $chatid = (int) $chat->id;
        $through = (int) $chat->publishedthroughid;
        if ($through < 1 || !$DB->record_exists('smoothlingua_spmsg', ['id' => $through, 'chatid' => $chatid])) {
            return null;
        }
        $assignmentid = (int) $chat->ownerid;
        foreach (self::open_repeats($assignmentid, chatid: $chatid) as $repeat) {
            $through = min($through, (int) $repeat->baselineid);
        }
        if ($through < 1) {
            return null;
        }
        return self::supported_boundary($cm, $lessonid, $chat, $through);
    }

    /** Сужает старую границу по принятой работе того же чата, включая снятые с публикации ноды. */
    private static function supported_boundary(cm_info $cm, int $lessonid, stdClass $chat, int $through): ?int {
        global $DB;
        $sql = "SELECT a.id, a.userid, gw.passno
                  FROM {smoothlingua_spwork} sw
                  JOIN {smoothlingua_attempt} a ON a.id = sw.attemptid
                  JOIN {smoothlingua_grpwork} gw ON gw.attemptid = a.id
                 WHERE sw.chatid = :chatid AND a.nodeid = :nodeid AND gw.assignmentid = :assignmentid
                   AND a.iscomplete = 1 AND a.timesubmitted IS NOT NULL AND sw.throughmessageid IS NOT NULL
              ORDER BY sw.throughmessageid DESC, a.id DESC";
        $candidates = $DB->get_recordset_sql($sql, [
            'chatid' => $chat->id, 'nodeid' => $chat->nodeid, 'assignmentid' => $chat->ownerid,
        ]);
        try {
            foreach ($candidates as $candidate) {
                $boundary = submission::accepted_boundary(
                    $cm, $lessonid, (int) $chat->nodeid, (int) $candidate->userid, (int) $candidate->id,
                    (int) $chat->id, (int) $chat->ownerid, (int) $candidate->passno,
                );
                if ($boundary !== null) {
                    return min($through, $boundary);
                }
            }
        } finally {
            $candidates->close();
        }
        return null;
    }

    /** Собирает принятые границы всех текущих обязательств до первой записи среза. */
    private static function completed_boundaries(
        cm_info $cm,
        int $lessonid,
        int $assignmentid,
        int $passno,
        array $speakingnodesbyuser,
    ): array {
        global $DB;
        $sql = "SELECT r.userid, p.timecomplete
                  FROM {smoothlingua_grprole} r
             LEFT JOIN {smoothlingua_grppass} p ON p.assignmentid = r.assignmentid AND p.userid = r.userid AND p.passno = :passno
                 WHERE r.assignmentid = :assignmentid";
        $participants = $DB->get_records_sql($sql, compact('assignmentid', 'passno'));
        if ($participants === [] || count($participants) !== count($speakingnodesbyuser)) {
            return [];
        }
        $boundaries = [];
        foreach ($participants as $userid => $participant) {
            if ($participant->timecomplete === null || !isset($speakingnodesbyuser[$userid])) {
                return [];
            }
            $accepted = self::done_speaking($cm, $lessonid, $assignmentid, $userid, $passno, $speakingnodesbyuser[$userid]);
            if ($accepted === null) {
                return [];
            }
            foreach ($accepted as $chatid => $through) {
                $boundaries[$chatid] = max($boundaries[$chatid] ?? 0, $through);
            }
        }
        return $boundaries;
    }

    /** Читает подтверждённые границы речевых работ одной роли. */
    private static function done_speaking(
        cm_info $cm,
        int $lessonid,
        int $assignmentid,
        int $userid,
        int $passno,
        array $nodeids,
    ): ?array {
        global $DB;
        $boundaries = [];
        foreach ($nodeids as $nodeid) {
            $chat = $DB->get_record('smoothlingua_spchat', [
                'nodeid' => $nodeid, 'ownertype' => 'joint', 'ownerid' => $assignmentid,
            ]);
            if ($chat === false) {
                return null;
            }
            $state = submission::state($chat, $userid, $passno);
            if ($state['accepted'] === null) {
                return null;
            }
            $through = submission::accepted_boundary(
                $cm, $lessonid, $nodeid, $userid, (int) $state['accepted']->attemptid, (int) $chat->id, $assignmentid, $passno,
            );
            if ($through === null) {
                return null;
            }
            $boundaries[(int) $chat->id] = $through;
        }
        return $boundaries;
    }
}
