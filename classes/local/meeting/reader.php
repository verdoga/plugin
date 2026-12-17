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
        return self::effective($state, $now);
    }

    /**
     * Вычисляет сроки и непрерывность по уже прочитанным фактам.
     *
     * @param array $state Сохранённое состояние.
     * @param int $now Серверное время операции.
     * @return array Эффективный снимок.
     */
    private static function effective(array $state, int $now): array {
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
        return self::snapshot(
            $meeting,
            $proposal,
            $cancellation,
            self::goals($meetingid, (int) $meeting->courseid, (int) $meeting->groupid),
        );
    }

    /**
     * Собирает снимок из привязок и проверенных версий на обоих путях чтения.
     *
     * @param stdClass $meeting Строка встречи.
     * @param array $proposal Текущее предложение с голосами.
     * @param array|null $cancellation Действующая отмена с голосами.
     * @param list<array> $goals Привязки с фактами источника.
     * @return array Сохранённый снимок.
     */
    private static function snapshot(stdClass $meeting, array $proposal, ?array $cancellation, array $goals): array {
        return [
            'meetingid' => (int) $meeting->id, 'courseid' => (int) $meeting->courseid, 'groupid' => (int) $meeting->groupid,
            'proposalid' => $proposal['id'], 'cancelid' => $cancellation['id'] ?? null,
            'time_state' => $meeting->state, 'proposalstatus' => $proposal['status'],
            'cancelstatus' => $cancellation['status'] ?? null, 'cancellation_pending' => $cancellation !== null,
            'historical' => $meeting->state === 'cancelled' || ($proposal['status'] === 'confirmed' && $proposal['timeclosed'] !== null),
            'members' => array_column($proposal['responses'], 'userid'),
            'goals' => $goals,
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
        return self::occupied_target($courseid, $cmid, $nodeid, $groupid, $now)['meetingid'] ?? null;
    }

    /**
     * Возвращает эффективного владельца точного слота до проверки пользователя.
     *
     * @param int $courseid Курс.
     * @param int $cmid Элемент курса.
     * @param int $nodeid Цель встречи.
     * @param int $groupid Группа участника.
     * @param int $now Время чтения.
     * @return array|null Снимок владельца.
     */
    public static function occupied_target(int $courseid, int $cmid, int $nodeid, int $groupid, int $now): ?array {
        $owner = self::reservation($courseid, $cmid, $nodeid, $groupid);
        if ($owner === null) {
            return null;
        }
        $state = self::state($owner['meetingid'], $now);
        if ($state === null || $state['courseid'] !== $courseid || $state['groupid'] !== $groupid || $state['historical']
                || !in_array($owner['goalid'], array_column($state['goals'], 'id'), true)) {
            return null;
        }
        return $state;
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
     * @param int $afterid Исключающая нижняя граница.
     * @param int $limit Размер порции.
     * @return array{meetingids:list<int>,nextafterid:?int}
     */
    public static function compatible_candidates(int $courseid, int $groupid, int $afterid, int $limit): array {
        locks::primary();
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
        return self::batch($ids, $limit);
    }

    /**
     * Сравнивает проверенный снимок с точным входящим назначением.
     *
     * @param array $state Снимок встречи.
     * @param array $assignment Назначение с упорядоченным полным составом.
     * @return bool Встреча подходит для присоединения.
     */
    public static function matches_assignment(array $state, array $assignment): bool {
        return !$state['historical'] && $state['courseid'] === $assignment['courseid']
            && $state['groupid'] === $assignment['groupid'] && $state['members'] === $assignment['members']
            && in_array($state['time_state'], ['awaiting_confirmation', 'reconfirming', 'confirmed'], true);
    }

    /**
     * Читает курс, версии и цели одной сырой порции встреч.
     *
     * @param int $courseid Допущенный курс.
     * @param list<int> $ids Кандидаты в исходном порядке.
     * @param int $now Время страницы.
     * @return array{states:array<int,array>,versions:array<int,array>,publications:array<int,array>}
     */
    public static function states(int $courseid, array $ids, int $now): array {
        global $DB;
        locks::primary();
        $result = ['states' => [], 'versions' => [], 'publications' => []];
        if ($ids === []) {
            return $result;
        }
        [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'meeting');
        $meetings = $DB->get_records_select(
            'smoothlingua_meet',
            "courseid = :courseid AND id $in",
            $params + ['courseid' => $courseid],
        );
        [$proposals, $cancellations] = self::current_versions($meetings);
        $meetings = array_filter(
            $meetings,
            static fn(stdClass $row): bool => ($proposals[$row->proposalid]['meetingid'] ?? null) === (int) $row->id,
        );
        if ($meetings === []) {
            return $result;
        }
        $rows = $DB->get_records_list('smoothlingua_meetgoal', 'meetingid', array_keys($meetings), 'meetingid,id');
        $goals = [];
        foreach ($rows as $row) {
            $goals[(int) $row->id] = self::goal_record($row, (int) $meetings[$row->meetingid]->groupid);
        }
        $sources = context::meeting_facts_batch($courseid, $goals);
        $bymeeting = [];
        foreach ($goals as $id => $goal) {
            $bymeeting[$rows[$id]->meetingid][] = $goal + ['facts' => $sources['facts'][$id] ?? null];
        }
        foreach ($ids as $id) {
            $meeting = $meetings[$id] ?? null;
            if ($meeting === null) {
                continue;
            }
            $proposal = $proposals[$meeting->proposalid];
            $cancellation = $cancellations[$meeting->cancelid] ?? null;
            if (($cancellation['meetingid'] ?? null) !== $id) {
                $cancellation = null;
            }
            $state = self::snapshot($meeting, $proposal, $cancellation, $bymeeting[$id] ?? []);
            $result['versions'][$id] = self::version_signature($meeting, $proposal, $cancellation);
            $result['states'][$id] = self::effective($state, $now);
        }
        $result['publications'] = $sources['publications'];
        return $result;
    }

    /**
     * Читает только принадлежащие встречам предложения и действующие отмены.
     *
     * @param array<int,stdClass> $meetings Сохранённые агрегаты курса.
     * @return array{array<int,array>,array<int,array>} Версии обоих видов с полными снимками ответов.
     */
    private static function current_versions(array $meetings): array {
        global $DB;
        $proposalids = array_values(array_unique(array_filter(array_column($meetings, 'proposalid'))));
        if ($proposalids === []) {
            return [[], []];
        }
        $proposals = $DB->get_records_list('smoothlingua_meetproposal', 'id', $proposalids);
        $proposals = array_filter($proposals, static fn(stdClass $row): bool =>
            (int) ($meetings[$row->meetingid]->proposalid ?? 0) === (int) $row->id);
        $cancelids = array_values(array_unique(array_filter(
            array_column($meetings, 'cancelid'),
            static fn(int|string|null $id): bool => $id !== null,
        )));
        $cancellations = $cancelids === [] ? [] : $DB->get_records_list('smoothlingua_meetcancel', 'id', $cancelids);
        $cancellations = array_filter($cancellations, static fn(stdClass $row): bool =>
            (int) ($meetings[$row->meetingid]->cancelid ?? 0) === (int) $row->id && isset($proposals[$row->proposalid])
            && (int) $proposals[$row->proposalid]->meetingid === (int) $row->meetingid && $row->status === 'pending');
        return [
            self::with_responses($proposals, 'smoothlingua_meetaccept', 'proposalid'),
            self::with_responses($cancellations, 'smoothlingua_meetcaccept', 'cancelid'),
        ];
    }

    /**
     * Сравнивает действующие ключи после чтения версий и допуска; исключает изменившиеся строки.
     *
     * @param int $courseid Допущенный курс.
     * @param int $userid Участник.
     * @param array<int,array> $versions Ключи и признаки сохранённых версий по ID встречи.
     * @return array<int,true> Сохранившиеся версии с текущим голосом участника.
     */
    public static function unchanged(int $courseid, int $userid, array $versions): array {
        global $DB;
        if ($versions === []) {
            return [];
        }
        locks::primary();
        [$in, $params] = $DB->get_in_or_equal(array_keys($versions), SQL_PARAMS_NAMED, 'version');
        $rows = $DB->get_records_sql(
            "SELECT m.id, m.courseid, m.groupid, m.state, m.timemodified, m.proposalid, m.cancelid,
                    p.status AS proposalstatus, p.timeclosed AS proposalclosed, p.timestart, p.durationmins,
                    c.id AS activecancelid, c.status AS cancelstatus, c.timeclosed AS cancelclosed
               FROM {smoothlingua_meet} m
               JOIN {smoothlingua_meetproposal} p ON p.id = m.proposalid AND p.meetingid = m.id
          LEFT JOIN {smoothlingua_meetcancel} c ON c.id = m.cancelid AND c.meetingid = m.id AND c.proposalid = p.id
              WHERE m.courseid = :courseid AND m.id $in
                AND EXISTS (SELECT 1 FROM {smoothlingua_meetaccept} a WHERE a.proposalid = p.id AND a.userid = :userid)",
            $params + ['courseid' => $courseid, 'userid' => $userid],
        );
        $current = [];
        foreach ($rows as $id => $row) {
            $proposal = [
                'status' => $row->proposalstatus, 'timeclosed' => $row->proposalclosed,
                'timestart' => $row->timestart, 'durationmins' => $row->durationmins,
            ];
            $cancel = $row->cancelstatus === 'pending' ? ['id' => $row->activecancelid, 'timeclosed' => $row->cancelclosed] : null;
            if (self::version_signature($row, $proposal, $cancel) === $versions[$id]) {
                $current[(int) $id] = true;
            }
        }
        return $current;
    }

    /**
     * Нормализует признаки сохранённых текущих версий для сравнения результатов DML.
     *
     * @param stdClass $meeting Агрегат встречи.
     * @param array $proposal Сохранённое предложение.
     * @param array|null $cancellation Допустимая текущая отмена.
     * @return array Признаки неизменности.
     */
    private static function version_signature(stdClass $meeting, array $proposal, ?array $cancellation): array {
        return [
            (int) $meeting->courseid, (int) $meeting->groupid, $meeting->state,
            (int) $meeting->timemodified, (int) $meeting->proposalid,
            (int) $meeting->cancelid, $proposal['status'], (int) $proposal['timestart'], (int) $proposal['durationmins'],
            isset($proposal['timeclosed']) ? (int) $proposal['timeclosed'] : null,
            (int) ($cancellation['id'] ?? 0), isset($cancellation['timeclosed']) ? (int) $cancellation['timeclosed'] : null,
        ];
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
            $goal = self::goal_record($row, $groupid);
            $goals[] = $goal + [
                'facts' => context::meeting_facts($courseid, $goal['cmid'], $goal['nodeid'], $groupid, $goal['assignmentid']),
            ];
        }
        return $goals;
    }

    /**
     * Нормализует устойчивые идентификаторы сохранённой привязки.
     *
     * @param stdClass $row Сохранённая цель.
     * @param int $groupid Группа встречи.
     * @return array{id:int,goalid:int,cmid:int,nodeid:int,groupid:int,assignmentid:int,state:string}
     */
    private static function goal_record(stdClass $row, int $groupid): array {
        return [
            'id' => (int) $row->id, 'goalid' => (int) $row->id, 'cmid' => (int) $row->cmid, 'nodeid' => (int) $row->nodeid,
            'groupid' => $groupid, 'assignmentid' => (int) $row->assignmentid, 'state' => $row->state,
        ];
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
        foreach (array_chunk(array_keys($result), 500) as $ids) {
            [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'version');
            $votes = $DB->get_recordset_select($table, "$versionfield $insql", $params, "$versionfield,userid",
                "id,$versionfield,userid,timeaccepted");
            try {
                foreach ($votes as $vote) {
                    $result[$vote->$versionfield]['responses'][] = [
                        'userid' => (int) $vote->userid,
                        'timeaccepted' => $vote->timeaccepted === null ? null : (int) $vote->timeaccepted,
                    ];
                }
            } finally {
                $votes->close();
            }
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
