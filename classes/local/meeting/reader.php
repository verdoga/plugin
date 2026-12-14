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

namespace mod_smoothlingua\local\meeting;

use mod_smoothlingua\local\assignment\context;
use stdClass;

/**
 * Читает снимки встречи и вычисляет фактическое состояние без записи.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reader {
    /** @var int Предельный размер порции чтения. */
    private const int MAX_BATCH = 100;

    /**
     * Возвращает текущие версии и проверенные источники для явной проверки допуска.
     *
     * @param int $meetingid Предметный ID встречи.
     * @param int $now Текущее серверное время.
     * @return array|null Эффективное состояние встречи.
     */
    public static function state(int $meetingid, int $now): ?array {
        $state = self::stored($meetingid);
        if ($state === null) {
            return null;
        }
        $assessment = self::assess($state, $now);
        if (!$assessment['historical']) {
            $state['goals'] = $assessment['goals'];
        }
        $state = self::with_deadlines($state, $assessment, $now);
        if ($state['time_state'] === 'assignment_pending') {
            foreach ($state['goals'] as &$goal) {
                $goal['state'] = 'pending';
            }
        }
        return $state;
    }

    /**
     * Загружает фактические сохранённые ссылки и свежие факты назначения.
     *
     * @param int $meetingid Предметный ID встречи.
     * @return array|null Снимок для расчёта перехода в пределах транзакции.
     */
    public static function stored(int $meetingid): ?array {
        global $DB;
        $meeting = $DB->get_record('smoothlingua_meet', ['id' => $meetingid]);
        if ($meeting === false || $meeting->proposalid === null) {
            return null;
        }
        $proposal = $DB->get_record('smoothlingua_meetproposal', ['id' => $meeting->proposalid, 'meetingid' => $meetingid]);
        if ($proposal === false) {
            return null;
        }
        $cancellation = $meeting->cancelid === null ? false : $DB->get_record('smoothlingua_meetcancel', [
            'id' => $meeting->cancelid, 'meetingid' => $meetingid, 'proposalid' => $proposal->id, 'status' => 'pending',
        ]);
        $proposals = self::with_responses([$proposal], 'smoothlingua_meetaccept', 'proposalid');
        $proposal = reset($proposals);
        $cancellations = $cancellation === false ? [] : self::with_responses([$cancellation], 'smoothlingua_meetcaccept', 'cancelid');
        $cancellation = $cancellations ? reset($cancellations) : null;
        $courseid = (int) $meeting->courseid;
        $groupid = (int) $meeting->groupid;
        return [
            'meetingid' => $meetingid, 'courseid' => $courseid, 'groupid' => $groupid,
            'proposalid' => $proposal['id'], 'cancelid' => $cancellation['id'] ?? null,
            'time_state' => $meeting->state, 'proposalstatus' => $proposal['status'],
            'cancelstatus' => $cancellation['status'] ?? null, 'cancellation_pending' => $cancellation !== null,
            'historical' => $meeting->state === 'cancelled' || ($proposal['status'] === 'confirmed' && $proposal['timeclosed'] !== null),
            'members' => array_column($proposal['responses'], 'userid'),
            'goals' => self::goals($meetingid, $courseid, $groupid),
            'proposal' => $proposal, 'cancellation' => $cancellation,
        ];
    }

    /**
     * Разрешает текущую действительность каждой цели и непрерывность прежнего состава.
     *
     * @param array $state Сохранённый снимок с проверенными фактами.
     * @param int $now Текущее серверное время.
     * @return array{historical:bool,goals:list<array>,candidates:array<int,array>,continuous:bool,suspendedat:?int}
     */
    public static function assess(array $state, int $now): array {
        $result = [
            'historical' => $state['historical'], 'goals' => $state['goals'],
            'candidates' => [], 'continuous' => false, 'suspendedat' => null,
        ];
        if ($result['historical']) {
            return $result;
        }
        $result['goals'] = [];
        foreach ($state['goals'] as $goal) {
            $decision = self::assess_goal($goal, $state['members']);
            if ($decision === null) {
                continue;
            }
            if ($decision['candidate'] !== null) {
                $result['candidates'][$goal['id']] = $decision['candidate'];
            }
            $result['continuous'] = $result['continuous'] || $decision['continuous'];
            $result['goals'][] = $decision['goal'];
        }
        $result['suspendedat'] = self::suspension_time($state, $result);
        if ($state['proposalstatus'] === 'confirmed' && $state['proposal']['timestart'] <= $now
                && ($result['suspendedat'] === null || $result['suspendedat'] >= $state['proposal']['timestart'])) {
            $result['historical'] = true;
        }
        if ($result['continuous'] && $state['time_state'] !== 'assignment_pending' && !$result['historical']) {
            foreach ($result['goals'] as &$goal) {
                $candidate = $result['candidates'][$goal['id']] ?? null;
                if ($candidate !== null && $candidate['members'] === $state['members']) {
                    $goal['state'] = 'active';
                    $goal['assignmentid'] = $candidate['assignmentid'];
                }
            }
        }
        return $result;
    }

    /**
     * Проверяет сохранённую привязку или точное преемство назначения.
     *
     * @param array $goal Сохранённая привязка с фактами владельца.
     * @param list<int> $members Снимок текущего предложения.
     * @return array|null Читаемая цель, кандидат восстановления и непрерывность.
     */
    private static function assess_goal(array $goal, array $members): ?array {
        $previous = $goal['facts']['previous'] ?? null;
        $current = $goal['facts']['current'] ?? null;
        $sameassignment = $current !== null && $current['assignmentid'] === $goal['assignmentid'];
        $rolehandoff = $current !== null && !empty($current['rolehandoff']);
        if (($sameassignment || $rolehandoff) && $current['members'] === $members) {
            $goal['state'] = 'active';
            $goal['assignmentid'] = $current['assignmentid'];
            return ['goal' => $goal, 'candidate' => $current, 'continuous' => true];
        }
        $closedformembership = !empty($previous['closed']) && ($previous['closereason'] ?? null) === 'membership_changed';
        $waitingformembership = ($previous['invalidreason'] ?? null) === 'membership_changed' && $current === null;
        if ($goal['facts'] === null || (!$closedformembership && !$waitingformembership)) {
            return null;
        }
        $goal['state'] = 'pending';
        return ['goal' => $goal, 'candidate' => $closedformembership ? $current : null, 'continuous' => false];
    }

    /**
     * Находит подтверждённое время потери последней активной цели.
     *
     * @param array $state Сохранённые привязки и предыдущий состав.
     * @param array $assessment Результат проверки привязок.
     * @return int|null Полностью подтверждённая граница потери состава.
     */
    private static function suspension_time(array $state, array $assessment): ?int {
        if ($assessment['continuous'] || !$assessment['goals']) {
            return null;
        }
        $times = [];
        foreach ($state['goals'] as $goal) {
            if ($goal['state'] !== 'active') {
                continue;
            }
            $previous = $goal['facts']['previous'] ?? null;
            if ($previous === null || !$previous['closed'] || $previous['members'] !== $state['members']
                    || !isset($previous['timeclosed'], $previous['closereason'])) {
                return null;
            }
            $times[] = $previous['timeclosed'];
        }
        return $times ? max($times) : null;
    }

    /**
     * Применяет сроки чтения к сохранённому снимку встречи.
     *
     * @param array $state Сохранённое состояние.
     * @param array $assessment Факты непрерывности состава.
     * @param int $now Текущее серверное время.
     * @return array Снимок с действующими статусами и временем закрытия.
     */
    private static function with_deadlines(array $state, array $assessment, int $now): array {
        $state['historical'] = $assessment['historical'];
        $start = $state['proposal']['timestart'];
        $suspended = !$state['historical'] && (!$assessment['continuous'] || $state['time_state'] === 'assignment_pending');
        if (!$state['historical'] && $state['proposalstatus'] === 'open' && $start <= $now) {
            $state['time_state'] = 'proposal_expired';
            $state['proposal']['status'] = $state['proposalstatus'] = 'expired';
            $state['proposal']['timeclosed'] = $start;
        }
        if ($state['historical'] && $state['proposalstatus'] === 'confirmed') {
            $state['proposal']['timeclosed'] ??= $start;
            if ($state['cancellation_pending']) {
                $state['cancellation']['status'] = $state['cancelstatus'] = 'expired';
                $state['cancellation']['timeclosed'] = $start;
                $state['cancelid'] = null;
                $state['cancellation_pending'] = false;
            }
        } else if ($suspended) {
            $state['time_state'] = 'assignment_pending';
            $state['cancellation_pending'] = false;
            if ($state['proposalstatus'] === 'confirmed') {
                $state['proposal']['status'] = $state['proposalstatus'] = 'superseded';
                $state['proposal']['timeclosed'] = $assessment['suspendedat'] ?? $now;
            }
        }
        return $state;
    }

    /**
     * Читает физический слот с проверкой принадлежности всех частей ключа.
     *
     * @param int $courseid Курс.
     * @param int $cmid Элемент курса.
     * @param int $nodeid Стабильная учебная цель.
     * @param int $groupid Группа Moodle.
     * @return array{meetingid:int,goalid:int}|null Проверенное владение слотом.
     */
    public static function reservation(int $courseid, int $cmid, int $nodeid, int $groupid): ?array {
        global $DB;
        $owner = $DB->get_record_sql(
            "SELECT m.id AS meetingid, g.id AS goalid
               FROM {smoothlingua_meetopen} s
               JOIN {smoothlingua_meetgoal} g ON g.id = s.goalid AND g.cmid = s.cmid AND g.nodeid = s.nodeid
               JOIN {smoothlingua_meet} m ON m.id = g.meetingid AND m.courseid = s.courseid AND m.groupid = s.groupid
              WHERE s.courseid = :courseid AND s.cmid = :cmid AND s.nodeid = :nodeid AND s.groupid = :groupid",
            ['courseid' => $courseid, 'cmid' => $cmid, 'nodeid' => $nodeid, 'groupid' => $groupid],
        );
        return $owner === false ? null : ['meetingid' => (int) $owner->meetingid, 'goalid' => (int) $owner->goalid];
    }

    /**
     * Находит встречу, которая эффективно занимает конкретный слот.
     *
     * @param int $courseid Курс.
     * @param int $cmid Элемент курса.
     * @param int $nodeid Стабильная учебная цель.
     * @param int $groupid Группа Moodle.
     * @param int $now Текущее серверное время.
     * @return int|null ID кандидата до проверки пользовательского допуска.
     */
    public static function open_target(int $courseid, int $cmid, int $nodeid, int $groupid, int $now): ?int {
        $owner = self::reservation($courseid, $cmid, $nodeid, $groupid);
        if ($owner === null) {
            return null;
        }
        $state = self::state($owner['meetingid'], $now);
        if ($state === null || $state['historical'] || !in_array($owner['goalid'], array_column($state['goals'], 'id'), true)) {
            return null;
        }
        return $owner['meetingid'];
    }

    /**
     * Выбирает порцию встреч по сохранённому снимку участника.
     *
     * @param int $courseid Курс.
     * @param int $userid Пользователь.
     * @param int $afterid Исключающая нижняя граница.
     * @param int $limit Размер порции.
     * @param int $now Текущее серверное время страницы.
     * @return array{meetingids:list<int>,nextafterid:?int}
     */
    public static function list_for_user(int $courseid, int $userid, int $afterid, int $limit, int $now): array {
        global $DB;
        locks::primary();
        $limit = self::limit($limit);
        $sql = "SELECT m.id
                  FROM {smoothlingua_meet} m
                 WHERE m.courseid = :courseid AND m.id > :afterid
                   AND EXISTS (
                       SELECT 1 FROM {smoothlingua_meetproposal} p
                         JOIN {smoothlingua_meetaccept} a ON a.proposalid = p.id
                        WHERE p.id = m.proposalid AND p.meetingid = m.id AND a.userid = :userid
                   )
              ORDER BY m.id";
        $ids = array_keys($DB->get_records_sql(
            $sql,
            ['courseid' => $courseid, 'userid' => $userid, 'afterid' => $afterid],
            0,
            $limit + 1,
        ));
        return self::batch($ids, $limit);
    }

    /**
     * Выбирает активные интервалы с равным полным снимком группы.
     *
     * @param int $courseid Курс.
     * @param int $groupid Группа Moodle.
     * @param list<int> $members Проверенный полный состав.
     * @param int $afterid Исключающая нижняя граница.
     * @param int $limit Размер порции.
     * @param int $now Текущее серверное время.
     * @return array{meetingids:list<int>,nextafterid:?int}
     */
    public static function compatible(int $courseid, int $groupid, array $members, int $afterid, int $limit, int $now): array {
        global $DB;
        $limit = self::limit($limit);
        $ids = array_keys($DB->get_records_sql(
            "SELECT id
               FROM {smoothlingua_meet}
              WHERE courseid = :courseid AND groupid = :groupid AND id > :afterid
                AND state IN ('awaiting_confirmation', 'reconfirming', 'confirmed')
           ORDER BY id",
            ['courseid' => $courseid, 'groupid' => $groupid, 'afterid' => $afterid],
            0,
            $limit + 1,
        ));
        $result = self::batch($ids, $limit);
        $members = array_unique($members);
        sort($members, SORT_NUMERIC);
        $result['meetingids'] = array_values(array_filter($result['meetingids'], static function (int $id) use ($now, $members): bool {
            $state = self::state($id, $now);
            return $state !== null && !$state['historical'] && $state['members'] === $members
                && in_array($state['time_state'], ['awaiting_confirmation', 'reconfirming', 'confirmed'], true);
        }));
        return $result;
    }

    /**
     * Читает порцию истории и связанные снимки одним запросом на каждый тип.
     *
     * @param int $meetingid Встреча после явной проверки допуска.
     * @param int $authorizedproposalid Верхняя граница истории из проверенного состояния.
     * @param int $afterid Исключающая нижняя граница предложений.
     * @param int $limit Размер порции.
     * @return array{proposals:list<array>,nextafterid:?int}
     */
    public static function history(int $meetingid, int $authorizedproposalid, int $afterid, int $limit): array {
        global $DB;
        $limit = self::limit($limit);
        $rows = $DB->get_records_select(
            'smoothlingua_meetproposal',
            'meetingid = :meetingid AND id > :afterid AND id <= :authorizedproposalid',
            ['meetingid' => $meetingid, 'afterid' => $afterid, 'authorizedproposalid' => $authorizedproposalid],
            'id',
            '*',
            0,
            $limit + 1,
        );
        $batch = self::batch(array_keys($rows), $limit);
        if (!$batch['meetingids']) {
            return ['proposals' => [], 'nextafterid' => null];
        }
        $proposals = self::with_responses(array_intersect_key($rows, array_flip($batch['meetingids'])),
            'smoothlingua_meetaccept', 'proposalid');
        [$insql, $params] = $DB->get_in_or_equal($batch['meetingids'], SQL_PARAMS_NAMED, 'proposal');
        $requests = $DB->get_records_select('smoothlingua_meetcancel', "meetingid = :meetingid AND proposalid $insql",
            $params + ['meetingid' => $meetingid], 'id');
        $cancellations = [];
        foreach (self::with_responses($requests, 'smoothlingua_meetcaccept', 'cancelid') as $request) {
            $cancellations[$request['proposalid']][] = $request;
        }
        foreach ($proposals as &$proposal) {
            $proposal['cancellations'] = $cancellations[$proposal['id']] ?? [];
        }
        return ['proposals' => array_values($proposals), 'nextafterid' => $batch['nextafterid']];
    }

    /**
     * Читает привязки и сопоставляет их с текущими фактами назначения.
     *
     * @param int $meetingid Встреча.
     * @param int $courseid Курс встречи.
     * @param int $groupid Группа встречи.
     * @return list<array> Привязки с актуальными данными владельца.
     */
    private static function goals(int $meetingid, int $courseid, int $groupid): array {
        global $DB;
        $goals = [];
        foreach ($DB->get_records('smoothlingua_meetgoal', ['meetingid' => $meetingid], 'id') as $row) {
            $id = (int) $row->id;
            $cmid = (int) $row->cmid;
            $nodeid = (int) $row->nodeid;
            $assignmentid = (int) $row->assignmentid;
            $goals[] = [
                'id' => $id, 'goalid' => $id, 'cmid' => $cmid, 'nodeid' => $nodeid, 'groupid' => $groupid,
                'assignmentid' => $assignmentid, 'state' => $row->state,
                'facts' => context::meeting_facts($courseid, $cmid, $nodeid, $groupid, $assignmentid),
            ];
        }
        return $goals;
    }

    /**
     * Загружает полный снимок голосов для ограниченной порции версий.
     *
     * @param array<int,stdClass> $rows Проверенные строки версий.
     * @param string $table Таблица голосов данного типа.
     * @param string $versionfield Поле версии данного типа.
     * @return array<int,array> Версии с отсортированными снимками ответов.
     */
    private static function with_responses(array $rows, string $table, string $versionfield): array {
        global $DB;
        if (!$rows) {
            return [];
        }
        $result = [];
        foreach ($rows as $row) {
            $version = (array) $row;
            foreach (['id', 'meetingid', 'authorid', 'replacesid', 'proposalid', 'timestart', 'durationmins',
                'timecreated', 'timeconfirmed', 'timeclosed'] as $field) {
                if (isset($version[$field])) {
                    $version[$field] = (int) $version[$field];
                }
            }
            $result[$version['id']] = $version + ['responses' => []];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($result), SQL_PARAMS_NAMED, 'version');
        $votes = $DB->get_records_select($table, "$versionfield $insql", $params, "$versionfield,userid",
            "id,$versionfield,userid,timeaccepted");
        foreach ($votes as $vote) {
            $result[$vote->$versionfield]['responses'][] = [
                'userid' => (int) $vote->userid, 'timeaccepted' => $vote->timeaccepted === null ? null : (int) $vote->timeaccepted,
            ];
        }
        return $result;
    }

    /**
     * Выполняет нормализацию границы порции.
     *
     * @param int $limit Запрошенное число строк.
     * @return int Допустимый размер порции.
     */
    private static function limit(int $limit): int {
        return max(1, min(self::MAX_BATCH, $limit));
    }

    /**
     * Строит курсор из последней строки порции до проверки фактических кандидатов.
     *
     * @param list<int|string> $ids Кандидаты в порядке ID.
     * @param int $limit Размер порции.
     * @return array{meetingids:list<int>,nextafterid:?int}
     */
    private static function batch(array $ids, int $limit): array {
        $batch = array_map('intval', array_slice($ids, 0, $limit));
        return ['meetingids' => $batch, 'nextafterid' => count($ids) > $limit ? end($batch) : null];
    }
}
