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
     * @param int $assignmentid Действующее совместное назначение.
     * @param int $passno Подтверждённый финальный проход.
     * @param array<int,list<int>> $speakingnodesbyuser Обязательные ноды своей ветви каждого участника.
     */
    public static function freeze(int $assignmentid, int $passno, array $speakingnodesbyuser): void {
        global $DB;
        $sql = "SELECT n.lessonid
                  FROM {smoothlingua_grpassign} a
                  JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                  JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
                 WHERE a.id = :assignmentid AND a.currentpass = :passno AND a.currentpass = a.passcount
                   AND a.timeclosed IS NULL AND a.mode IN ('pair', 'group')";
        $lessonid = $DB->get_field_sql($sql, compact('assignmentid', 'passno'));
        if ($lessonid === false || !self::all_complete($assignmentid, $passno, $speakingnodesbyuser)) {
            return;
        }

        $sql = "SELECT c.id, c.publishedthroughid, MAX(m.id) AS throughid
                  FROM {smoothlingua_spchat} c
                  JOIN {smoothlingua_node} n ON n.id = c.nodeid
                  JOIN {smoothlingua_spmsg} m ON m.chatid = c.id
                 WHERE c.ownertype = 'joint' AND c.ownerid = :assignmentid AND n.lessonid = :lessonid
              GROUP BY c.id, c.publishedthroughid";
        foreach ($DB->get_records_sql($sql, compact('assignmentid', 'lessonid')) as $chat) {
            if ((int) $chat->throughid > (int) $chat->publishedthroughid) {
                $DB->set_field('smoothlingua_spchat', 'publishedthroughid', (int) $chat->throughid, ['id' => $chat->id]);
            }
        }
    }

    /** Не расширяет срез при пропущенных участниках, незавершённой работе или открытом повторе. */
    private static function all_complete(int $assignmentid, int $passno, array $speakingnodesbyuser): bool {
        global $DB;
        $sql = "SELECT r.userid, p.timecomplete
                  FROM {smoothlingua_grprole} r
             LEFT JOIN {smoothlingua_grppass} p ON p.assignmentid = r.assignmentid AND p.userid = r.userid AND p.passno = :passno
                 WHERE r.assignmentid = :assignmentid";
        $participants = $DB->get_records_sql($sql, compact('assignmentid', 'passno'));
        if ($participants === [] || count($participants) !== count($speakingnodesbyuser)) {
            return false;
        }
        foreach ($participants as $userid => $participant) {
            if ($participant->timecomplete === null || !isset($speakingnodesbyuser[$userid])
                    || !self::done_speaking($assignmentid, $userid, $passno, $speakingnodesbyuser[$userid])) {
                return false;
            }
        }
        return true;
    }

    /** Проверяет, что все доказанные речевые работы завершены без открытого повторного черновика. */
    private static function done_speaking(int $assignmentid, int $userid, int $passno, array $nodeids): bool {
        global $DB;
        foreach ($nodeids as $nodeid) {
            $chat = $DB->get_record('smoothlingua_spchat', [
                'nodeid' => $nodeid, 'ownertype' => 'joint', 'ownerid' => $assignmentid,
            ]);
            if ($chat === false) {
                return false;
            }
            $state = submission::state($chat, $userid, $passno);
            if ($state['accepted'] === null || $state['draft'] !== null) {
                return false;
            }
        }
        return true;
    }
}
