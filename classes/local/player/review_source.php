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

/**
 * Чтение принятых работ для отображения урока.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\player;

use cm_info;
use mod_smoothlingua\local\assignment\cycle as assignment_cycle;
use mod_smoothlingua\local\assignment\groups;
use mod_smoothlingua\local\assignment\targets;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\content\work_tree;
use mod_smoothlingua\local\speaking\submission as speaking_submission;
use stdClass;
use UnexpectedValueException;

/**
 * Доказывает конкретные источники ручной проверки из данных их владельцев.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class review_source {
    /** Читает точную принятую попытку и её действующую область. */
    public static function attempt(int $attemptid): array {
        $row = self::attempt_row($attemptid);
        if ($row === null) {
            return self::reply('deleted');
        }
        if ($row->timesubmitted === null) {
            return self::reply('source_unavailable');
        }
        $cm = self::cm($row);
        if ($cm === null) {
            return self::reply('deleted');
        }
        $assignmentid = self::nullable_id($row->assignmentid);
        $passno = self::nullable_id($row->passno);
        $assignment = $assignmentid === null ? null : self::assignment_row((int) $cm->id, $assignmentid);
        if ($assignmentid !== null && ($assignment === null || $passno === null)) {
            return self::reply('source_unavailable');
        }
        $userid = (int) $row->userid;
        $roster = $assignment === null ? [] : self::roster($assignment);
        if ($assignment !== null && !isset($roster[$userid])) {
            return self::reply('source_unavailable');
        }
        if ($assignment !== null && (bool) $assignment->swaproles) {
            if ($passno > (int) $assignment->currentpass || !self::has_pass($assignmentid, $userid, $passno)) {
                return self::reply('source_unavailable');
            }
            return self::cycle((int) $cm->id, $assignmentid);
        }

        $scope = self::scope($row, 'attempt', [$userid], $assignmentid, $passno, self::nullable_id($assignment->groupid ?? null));
        $context = $assignmentid === null ? [] : ['assignmentid' => $assignmentid, 'passno' => $passno];
        if (work::latest_id($cm, (int) $row->lessonid, $userid, (int) $row->nodeid, $context) !== $attemptid) {
            return self::reply('stale', $scope);
        }
        $publication = reader::read_display_publication($cm, true);
        $graph = self::graph($publication);
        $placement = $graph['nodes'][(int) $row->nodeid] ?? null;
        if ($placement === null || ($placement['speaking'] === true) !== ($row->speakingchatid !== null)) {
            return self::reply('target_unavailable', $scope);
        }
        if ($assignment !== null && (!self::live_assignment($cm, $assignment, $roster, $graph)
                || (int) $assignment->passcount !== 1 || $passno !== 1 || !self::has_pass($assignmentid, $userid, $passno)
                || !self::on_role($graph, (int) $row->nodeid, $assignment, $roster[$userid]->branchnodeid)
                || !self::role_evidence($row, $assignment, $roster[$userid], $graph))) {
            return self::reply('source_unavailable', $scope);
        }
        if ($assignment === null && self::joint_target($graph, (int) $row->nodeid, $cm)) {
            return self::reply('target_unavailable', $scope);
        }
        $evidence = self::evidence($cm, $row);
        return self::reply($evidence['requiresreview'] ? 'ready' : 'inapplicable', $scope, [$attemptid => $evidence]);
    }

    /** Доказывает полный текущий цикл из неизменяемого состава, проходов и точно сохранённых попыток. */
    public static function cycle(int $cmid, int $assignmentid): array {
        $assignment = self::assignment_row($cmid, $assignmentid);
        $cm = $assignment === null ? null : self::cm($assignment);
        if ($cm === null) {
            return self::reply('deleted');
        }
        $roster = self::roster($assignment);
        $authors = array_keys($roster);
        sort($authors, SORT_NUMERIC);
        $final = (int) $assignment->passcount;
        $scope = self::scope($assignment, 'cycle', $authors, $assignmentid, $final, (int) $assignment->groupid);
        if (!(bool) $assignment->swaproles || $final < 2 || $final !== count($roster)
                || !self::pass_matrix($assignment, $roster)) {
            return self::reply('source_unavailable', $scope);
        }
        $publication = reader::read_display_publication($cm, true);
        $graph = self::graph($publication);
        if (!isset($graph['targets'][(int) $assignment->nodeid])) {
            return self::reply('target_unavailable', $scope);
        }
        if (!self::live_assignment($cm, $assignment, $roster, $graph)) {
            return self::reply('source_unavailable', $scope);
        }
        if ((int) $assignment->currentpass !== $final) {
            return self::reply('awaiting', $scope);
        }
        $pass = assignment_cycle::evidence_context($assignment, (int) $assignment->nodeid);
        $progress = work::assignment_completion($cm, $publication, $pass);
        if ($progress !== array_fill_keys(array_keys($pass['roles']), true)) {
            return self::reply('awaiting', $scope);
        }
        $attempts = [];
        foreach (self::cycle_rows($assignment, $roster, $graph) as $row) {
            $attempts[(int) $row->id] = self::evidence($cm, $row);
        }
        ksort($attempts, SORT_NUMERIC);
        $applicable = in_array(true, array_column($attempts, 'requiresreview'), true);
        return self::reply($applicable ? 'ready' : 'inapplicable', $scope, $attempts);
    }

    /** Проверяет, что при новом материальном доказательстве смена ключа вызвана новой принятой попыткой. */
    public static function advances_cycle(int $cmid, int $assignmentid, string $oldkey, array $newids): bool {
        $assignment = self::assignment_row($cmid, $assignmentid);
        $cm = $assignment === null ? null : self::cm($assignment);
        if ($cm === null) {
            return false;
        }
        if (hash_equals($oldkey, self::cycle_key([]))) {
            return $newids !== [];
        }

        $graph = self::graph(reader::read_display_publication($cm, true));
        $manifest = [];
        foreach (self::cycle_rows($assignment, self::roster($assignment), $graph, history: true) as $slot => $attempt) {
            $manifest[$slot] = (int) $attempt->id;
            if (hash_equals($oldkey, self::cycle_key(array_values($manifest)))) {
                return array_diff($newids, $manifest) !== [];
            }
        }
        return false;
    }

    /** Строит ключ точного множества принятых попыток. */
    public static function cycle_key(array $ids): string {
        sort($ids, SORT_NUMERIC);
        return hash('sha256', json_encode([1, array_values(array_unique($ids))], JSON_THROW_ON_ERROR));
    }

    /** Выбирает владельца попытки по штатной связи модуля, курса и урока. */
    public static function attempt_row(int $attemptid): ?stdClass {
        global $DB;
        $DB->mark_tables_for_primary('smoothlingua_attempt', 'smoothlingua_grpwork', 'smoothlingua_spwork', 'course_modules');
        $sql = "SELECT a.*, n.lessonid, n.sourceid, l.sourcekey AS lessonsourcekey, cm.id AS cmid, cm.course AS courseid,
                       g.assignmentid, g.passno, w.chatid AS speakingchatid
                  FROM {smoothlingua_attempt} a
                  JOIN {smoothlingua_node} n ON n.id = a.nodeid
                  JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                  JOIN {smoothlingua} s ON s.lessonid = l.id AND s.course = l.courseid
                  JOIN {course_modules} cm ON cm.instance = s.id AND cm.course = s.course
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'smoothlingua'
             LEFT JOIN {smoothlingua_grpwork} g ON g.attemptid = a.id
             LEFT JOIN {smoothlingua_spwork} w ON w.attemptid = a.id
                 WHERE a.id = :attemptid AND cm.deletioninprogress = 0";
        return $DB->get_record_sql($sql, ['attemptid' => $attemptid]) ?: null;
    }

    /** Выбирает постоянную цель только из указанного модуля. */
    private static function assignment_row(int $cmid, int $assignmentid): ?stdClass {
        global $DB;
        $DB->mark_tables_for_primary('smoothlingua_grpassign', 'smoothlingua_groupcfg', 'course_modules');
        $sql = "SELECT a.*, n.id AS nodeid, n.lessonid, l.sourcekey AS lessonsourcekey, cm.id AS cmid, cm.course AS courseid,
                       cfg.targetkind, cfg.variantmode, cfg.swaproles AS cfgswaproles, cfg.reason AS cfgreason
                  FROM {smoothlingua_grpassign} a
                  JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                  JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
                  JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                  JOIN {smoothlingua} s ON s.lessonid = l.id AND s.course = l.courseid
                  JOIN {course_modules} cm ON cm.instance = s.id AND cm.course = s.course
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'smoothlingua'
                 WHERE a.id = :assignmentid AND cm.id = :cmid AND cm.deletioninprogress = 0";
        return $DB->get_record_sql($sql, compact('cmid', 'assignmentid')) ?: null;
    }

    /** Возвращает топологию модуля без подстановки пользователя в глобальную сессию. */
    private static function cm(stdClass $row): ?cm_info {
        $cm = get_fast_modinfo((int) $row->courseid, -1)->get_cms()[(int) $row->cmid] ?? null;
        return $cm !== null && $cm->modname === 'smoothlingua' && !$cm->deletioninprogress ? $cm : null;
    }

    /** Индексирует те же постоянные узлы и роли, что использует учебный плеер. */
    private static function graph(?array $publication): array {
        if ($publication === null || $publication['format'] === null) {
            return ['nodes' => [], 'areas' => [], 'targets' => [], 'version' => 0];
        }
        $tree = work_tree::classify($publication);
        return [
            'nodes' => array_filter(array_column($publication['placements'], null, 'nodeid'), static fn(array $node): bool =>
                ($tree[$node['nodeid']]['ownerid'] ?? null) === $node['nodeid']),
            'areas' => targets::areas($publication), 'targets' => targets::from_publication($publication, false),
            'version' => $publication['contentversion'],
        ];
    }

    /** Сверяет действующую настройку и точную привязку роли к участвующей группе. */
    private static function live_assignment(cm_info $cm, stdClass $assignment, array $roster, array $graph): bool {
        global $DB;
        $target = $graph['targets'][(int) $assignment->nodeid] ?? null;
        if ($target === null || !$target['compatible'] || $target['kind'] !== $assignment->targetkind
                || $assignment->timeclosed !== null || $assignment->cfgreason !== null || $roster === []
                || $assignment->mode !== ($assignment->variantmode ?? $target['mode'])
                || (bool) $assignment->swaproles !== (bool) $assignment->cfgswaproles
                || groups::joint_group_reason($cm, (int) $assignment->groupid) !== null
                || !$DB->record_exists('smoothlingua_groupbind', [
                    'assignmentid' => $assignment->id, 'cfgid' => $assignment->cfgid, 'groupid' => $assignment->groupid,
                ])) {
            return false;
        }
        $expected = array_map('intval', array_column($target['branches'], 'nodeid'));
        $saved = array_map('intval', array_filter(array_column($roster, 'branchnodeid'), static fn(mixed $id): bool => $id !== null));
        sort($saved, SORT_NUMERIC);
        sort($expected, SORT_NUMERIC);
        if ($saved !== $expected) {
            return false;
        }
        $groupid = (int) $assignment->groupid;
        $authors = array_keys($roster);
        foreach ($authors as $userid) {
            if (!groups::permits_explicit_group($cm, $userid, $groupid)) {
                return false;
            }
        }
        sort($authors, SORT_NUMERIC);
        [$enrolled, $params] = get_enrolled_sql($cm->context, 'mod/smoothlingua:submit', 0, true);
        $sql = "SELECT u.id
                  FROM {user} u
                  JOIN {groups_members} gm ON gm.userid = u.id
                  JOIN ($enrolled) e ON e.id = u.id
                 WHERE gm.groupid = :sourcegroup AND u.deleted = 0 AND u.suspended = 0
              ORDER BY u.id";
        $DB->mark_tables_for_primary('groups_members', 'user_enrolments', 'enrol');
        $members = array_map('intval', $DB->get_fieldset_sql($sql, $params + ['sourcegroup' => $groupid]));
        return $authors === $members;
    }

    /** Определяет, требует ли действующая цель отдельного совместного ключа. */
    private static function joint_target(array $graph, int $nodeid, cm_info $cm): bool {
        global $DB;
        $targetid = $graph['areas'][$nodeid]['targetnodeid'] ?? null;
        if ($targetid === null || groups_get_activity_groupmode($cm) === NOGROUPS) {
            return false;
        }
        $target = $graph['targets'][$targetid];
        if ($target['kind'] === 'variants' && $graph['areas'][$nodeid]['branchnodeid'] === null) {
            return false;
        }
        $cfg = $DB->get_record('smoothlingua_groupcfg', ['nodeid' => $targetid], 'id,targetkind,variantmode');
        $mode = $cfg === false || $cfg->targetkind === $target['kind'] ? ($cfg->variantmode ?? $target['mode']) : 'individual';
        return in_array($mode, ['pair', 'group'], true);
    }

    /** Возвращает полный неизменяемый состав с непрерывными номерами ролей. */
    private static function roster(stdClass $assignment): array {
        global $DB;
        $roster = [];
        foreach ($DB->get_records('smoothlingua_grprole', ['assignmentid' => $assignment->id], 'roleindex') as $role) {
            $userid = (int) $role->userid;
            if ($userid < 1 || isset($roster[$userid]) || (int) $role->roleindex !== count($roster) + 1) {
                return [];
            }
            $roster[$userid] = $role;
        }
        return $roster;
    }

    /** Сверяет сохранённую матрицу проходов и неизменяемые подтверждения закрытых проходов. */
    private static function pass_matrix(stdClass $assignment, array $roster): bool {
        global $DB;
        $active = (int) $assignment->currentpass;
        if ($active < 1 || $active > (int) $assignment->passcount) {
            return false;
        }
        $found = [];
        foreach ($DB->get_records('smoothlingua_grppass', ['assignmentid' => $assignment->id], 'passno, userid') as $pass) {
            $passno = (int) $pass->passno;
            $userid = (int) $pass->userid;
            if ($passno < 1 || $passno > $active || !isset($roster[$userid]) || isset($found[$passno][$userid])
                    || ($passno < $active && ($pass->timecomplete === null || $pass->timeswap === null))) {
                return false;
            }
            $found[$passno][$userid] = true;
        }
        return count($found) === $active
            && array_values(array_unique(array_map('count', $found))) === [count($roster)];
    }

    /** Сверяет запись конкретного сохранённого прохода автора. */
    private static function has_pass(int $assignmentid, int $userid, int $passno): bool {
        global $DB;
        return $DB->record_exists('smoothlingua_grppass', compact('assignmentid', 'userid', 'passno'));
    }

    /** Перебирает актуальные записи каждого слота, включая неизменяемых владельцев прежней публикации. */
    private static function cycle_rows(stdClass $assignment, array $roster, array $graph, bool $history = false): iterable {
        global $DB;
        $sql = "SELECT a.*, n.sourceid, n.lessonid, gw.passno, gw.assignmentid, sw.chatid AS speakingchatid
                  FROM {smoothlingua_grpwork} gw
                  JOIN {smoothlingua_attempt} a ON a.id = gw.attemptid
                  JOIN {smoothlingua_node} n ON n.id = a.nodeid AND n.lessonid = :lessonid
                  JOIN {smoothlingua_grppass} p ON p.assignmentid = gw.assignmentid AND p.passno = gw.passno AND p.userid = a.userid
             LEFT JOIN {smoothlingua_spwork} sw ON sw.attemptid = a.id
                 WHERE gw.assignmentid = :assignmentid AND a.timesubmitted IS NOT NULL AND gw.passno <= :lastpass
              ORDER BY a.timesubmitted " . ($history ? 'ASC, a.id ASC' : 'DESC, a.id DESC');
        $rows = $DB->get_recordset_sql($sql, [
            'lessonid' => $assignment->lessonid, 'assignmentid' => $assignment->id, 'lastpass' => $assignment->currentpass,
        ]);
        $seen = [];
        $roles = array_values($roster);
        try {
            foreach ($rows as $row) {
                $initial = $roster[(int) $row->userid] ?? null;
                if ($initial === null) {
                    continue;
                }
                $index = assignment_cycle::role_index((int) $initial->roleindex, (int) $row->passno, count($roles));
                $slot = "$row->userid:$row->passno:$row->nodeid";
                if ((!$history && isset($seen[$slot])) || !self::role_evidence($row, $assignment, $roles[$index - 1], $graph)) {
                    continue;
                }
                $seen[$slot] = true;
                yield $slot => $row;
            }
        } finally {
            $rows->close();
        }
    }

    /** Проверяет роль текущей публикации или неизменяемый доказанный маршрут ранней сдачи. */
    private static function role_evidence(stdClass $row, stdClass $assignment, stdClass $role, array $graph): bool {
        global $DB;
        if ($row->speakingchatid !== null) {
            if ($role->branchnodeid === null) {
                return (int) $row->nodeid === (int) $assignment->nodeid;
            }
            if (self::on_role($graph, (int) $row->nodeid, $assignment, $role->branchnodeid)) {
                return true;
            }
            return (int) $row->contentversion < $graph['version']
                && (bool) $row->iscomplete && $row->reviewsnapshot === null;
        }
        $proof = work::decode_steps($row->steps);
        if ($proof === null || $role->branchnodeid === null) {
            return false;
        }
        $target = text_storage::decode($DB->get_field('smoothlingua_node', 'sourceid', ['id' => $assignment->nodeid], MUST_EXIST));
        $branch = text_storage::decode($DB->get_field('smoothlingua_node', 'sourceid', ['id' => $role->branchnodeid], MUST_EXIST));
        $route = array_column($proof['route'], 'branchid', 'blockid');
        return ($route[$target] ?? null) === $branch
            && (self::on_role($graph, (int) $row->nodeid, $assignment, $role->branchnodeid)
                || (int) $row->contentversion < $graph['version']);
    }

    /** Проверяет точную текущую ветвь работы в ожидаемой сохранённой роли. */
    private static function on_role(array $graph, int $nodeid, stdClass $assignment, mixed $branch): bool {
        $area = $graph['areas'][$nodeid] ?? null;
        return isset($graph['nodes'][$nodeid]) && $area !== null && $area['targetnodeid'] === (int) $assignment->nodeid
            && $area['branchnodeid'] === self::nullable_id($branch);
    }

    /** Получает одинаковые факты из обычного или речевого владельца. */
    private static function evidence(cm_info $cm, stdClass $row): array {
        $userid = (int) $row->userid;
        $nodeid = (int) $row->nodeid;
        $chatid = self::nullable_id($row->speakingchatid);
        $passno = self::nullable_id($row->passno);
        $speaking = $chatid !== null;
        $through = null;
        if ($speaking) {
            $through = speaking_submission::accepted_boundary(
                $cm, (int) $row->lessonid, $nodeid, $userid, (int) $row->id,
                $chatid, self::nullable_id($row->assignmentid), $passno,
            );
            if ($through === null) {
                throw new UnexpectedValueException('Invalid SmoothLingua speaking source boundary.');
            }
            $requiresreview = true;
        } else {
            $requiresreview = work::accepted_ordinary((int) $row->id, (int) $row->lessonid, text_storage::decode($row->sourceid))[
                'requiresreview'
            ];
        }
        return compact('userid', 'nodeid', 'passno', 'requiresreview', 'speaking', 'chatid') + ['throughmessageid' => $through];
    }

    /** Возвращает координаты владельца, пригодные для повторной проверки после блокировки. */
    private static function scope(
        stdClass $row,
        string $sourcekind,
        array $authorids,
        ?int $assignmentid,
        ?int $passno,
        ?int $groupid,
    ): array {
        return [
            'courseid' => (int) $row->courseid, 'cmid' => (int) $row->cmid, 'lessonid' => (int) $row->lessonid,
            'lessonsourcekey' => $row->lessonsourcekey, 'nodeid' => (int) $row->nodeid, 'sourcekind' => $sourcekind,
            'assignmentid' => $assignmentid, 'passno' => $passno, 'groupid' => $groupid, 'authorids' => $authorids,
            'reviewepoch' => (int) $row->reviewepoch, 'reviewproofkey' => $row->reviewproofkey ?? null,
        ];
    }

    /** Преобразует необязательный DML ID. */
    private static function nullable_id(mixed $id): ?int {
        return $id === null ? null : (int) $id;
    }

    /** Формирует общий контракт доказательства. */
    private static function reply(string $status, ?array $scope = null, array $attempts = []): array {
        return compact('status', 'scope', 'attempts');
    }
}
