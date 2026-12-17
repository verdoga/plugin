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

use context_course;
use context_system;
use core\clock;
use core\di;
use core\exception\moodle_exception;
use InvalidArgumentException;
use mod_smoothlingua\event\meeting_action_failed;
use mod_smoothlingua\event\meeting_changed;
use mod_smoothlingua\event\meeting_deleted;
use mod_smoothlingua\local\content\deletion_fence;
use RuntimeException;
use Throwable;

/**
 * Сверяет сохранённые встречи с действующей учебной областью и сроками.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reconcile {
    /** @var int Максимум обрабатываемых встреч при одной блокировке курса. */
    private const int BATCH = 25;

    /**
     * Сверяет ограниченную область по действующим назначениям.
     *
     * @param int $courseid Курс.
     * @param array $scope Тип, точный ID, факультативные нода и курсор.
     * @param string $reason Код исходной операции.
     * @param string $operationkey Доверенный ключ исходной операции.
     * @return array Структурные изменения и курсор продолжения.
     */
    public static function apply(int $courseid, array $scope, string $reason, string $operationkey): array {
        global $DB;
        if ($courseid < 1 || !is_int($scope['id'] ?? null) || $scope['id'] < 1
                || !is_int($scope['afterid'] ?? 0) || ($scope['afterid'] ?? 0) < 0
                || !preg_match('/\A[a-f0-9]{32}\z/D', $operationkey)) {
            throw new InvalidArgumentException('Invalid SmoothLingua meeting scope');
        }
        try {
            return self::apply_fenced($courseid, $scope, $reason);
        } catch (Throwable $error) {
            if (!$DB->is_transaction_started()) {
                $reason = $error instanceof moodle_exception && $error->errorcode === 'importdefer_lock'
                    ? 'busy' : 'technical_failure';
                meeting_action_failed::create([
                    'context' => context_system::instance(), 'userid' => 0,
                    'other' => ['action' => 'reconcile', 'outcome' => 'technical_failure', 'reason' => $reason],
                ])->trigger();
            }
            throw $error;
        }
    }

    /**
     * Обрабатывает порцию встреч под собственной блокировкой курса.
     *
     * @param int $courseid Курс.
     * @param array $scope Проверенная область и её курсор.
     * @param string $reason Код исходной операции.
     * @return array Структурные изменения и курсор продолжения.
     */
    private static function apply_fenced(int $courseid, array $scope, string $reason): array {
        $course = deletion_fence::lock_course($courseid, 2, 60);
        if ($course === false) {
            throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
        }
        try {
            locks::primary();
            $ids = self::scope_ids($courseid, $scope);
            $result = self::changes();
            $batch = array_slice($ids, 0, self::BATCH);
            foreach ($batch as $meetingid) {
                $changes = self::reconcile_one($courseid, (int) $meetingid, $scope, $reason);
                $changes['affected'] = [(int) $meetingid];
                foreach ($changes as $type => $items) {
                    if ($type !== 'nextafterid') {
                        $result[$type] = array_merge($result[$type], $items);
                    }
                }
            }
            sort($result['removedgoals'], SORT_NUMERIC);
            $result['nextafterid'] = count($ids) > self::BATCH ? (int) end($batch) : null;
            return $result;
        } finally {
            $course->release();
        }
    }

    /**
     * Сверяет встречу под блокировками и транзакцией вызывающей стороны.
     *
     * @param int $meetingid Встреча.
     * @param int $now Время принятия решения.
     * @param string $reason Источник установленного удаления цели.
     * @return array Структурные изменения.
     */
    public static function refresh_locked(int $meetingid, int $now, string $reason = 'assignment_removed'): array {
        $state = reader::stored($meetingid);
        return $state === null ? self::delete_orphan($meetingid, $reason, [])
            : self::refresh($state, $now, null, $reason);
    }

    /**
     * Удаляет точные привязки под уже принадлежащими вызывающей стороне блокировками.
     *
     * @param int $meetingid Встреча.
     * @param list<int> $goalids Точные удаляемые цели.
     * @param int $now Время принятия решения.
     * @param string $reason Проверенный источник удаления.
     * @return array Структурные изменения.
     */
    public static function remove_goals_locked(int $meetingid, array $goalids, int $now, string $reason): array {
        $state = reader::stored($meetingid);
        if ($state === null) {
            return self::delete_orphan($meetingid, $reason, $goalids);
        }
        if (!$state['goals'] && !$goalids) {
            self::delete($state, $reason);
            return self::changes($meetingid, false, [], true);
        }
        $removed = array_intersect(array_column($state['goals'], 'id'), $goalids);
        if (!$removed) {
            return self::changes();
        }
        if (self::remove($state, $removed, $reason)) {
            return self::changes($meetingid, false, array_values($removed), true);
        }
        $result = self::refresh_locked($meetingid, $now, $reason);
        if (!$result['deletedmeetings']) {
            calendar::sync_locked($meetingid, $now);
        }
        $removed = array_merge($removed, $result['removedgoals']);
        sort($removed, SORT_NUMERIC);
        return self::changes($meetingid, (bool) $result['reconfirmed'], $removed, (bool) $result['deletedmeetings']);
    }

    /**
     * Загружает порцию встреч, соответствующих области курса.
     *
     * @param int $courseid Ограждённый курс.
     * @param array $scope Область и её курсор.
     * @return list<int|string> ID встреч и один контрольный ID продолжения.
     */
    private static function scope_ids(int $courseid, array $scope): array {
        global $DB;
        $id = $scope['id'];
        $params = ['courseid' => $courseid, 'afterid' => $scope['afterid'] ?? 0];
        $condition = match ($scope['kind'] ?? null) {
            'course' => $id === $courseid ? '1 = 1' : '1 = 0',
            'meeting' => 'm.id = :subject',
            'group' => 'm.groupid = :subject',
            'user' => self::user_scope($id, $params),
            'module' => 'EXISTS (SELECT 1 FROM {smoothlingua_meetgoal} g WHERE g.meetingid = m.id AND g.cmid = :subject)',
            'goal' => self::goal_scope($scope['nodeid'] ?? null, $params),
            'assignment' => self::assignment_scope($courseid, $id, $params),
            default => throw new InvalidArgumentException('Invalid SmoothLingua meeting scope'),
        };
        if (str_contains($condition, ':subject')) {
            $params['subject'] = $id;
        }
        return array_keys($DB->get_records_sql(
            "SELECT m.id FROM {smoothlingua_meet} m
              WHERE m.courseid = :courseid AND m.id > :afterid AND ($condition)
           ORDER BY m.id",
            $params,
            0,
            self::BATCH + 1,
        ));
    }

    /**
     * Находит все версии и вспомогательные записи указанного пользователя.
     *
     * @param int $userid Субъект сигнала Moodle.
     * @param array $params Параметры запроса области.
     * @return string Предикат области.
     */
    private static function user_scope(int $userid, array &$params): string {
        $subjects = [
            'p', 'a', 'c', 'v', 'cal', 'notice', 'op',
        ];
        foreach ($subjects as $subject) {
            $params['user' . $subject] = $userid;
        }
        return "m.id IN (
            SELECT p.meetingid FROM {smoothlingua_meetproposal} p WHERE p.authorid = :userp
            UNION SELECT p.meetingid FROM {smoothlingua_meetaccept} a
                  JOIN {smoothlingua_meetproposal} p ON p.id = a.proposalid WHERE a.userid = :usera
            UNION SELECT c.meetingid FROM {smoothlingua_meetcancel} c WHERE c.authorid = :userc
            UNION SELECT c.meetingid FROM {smoothlingua_meetcaccept} v
                  JOIN {smoothlingua_meetcancel} c ON c.id = v.cancelid WHERE v.userid = :userv
            UNION SELECT x.meetingid FROM {smoothlingua_meetcal} x WHERE x.userid = :usercal
            UNION SELECT x.meetingid FROM {smoothlingua_meetnotice} x WHERE x.userid = :usernotice
            UNION SELECT x.meetingid FROM {smoothlingua_meetop} x WHERE x.userid = :userop
        )";
    }

    /**
     * Строит область цели с поддержкой speaking внутри общего блока.
     *
     * @param mixed $nodeid Стабильная нода из внутреннего сигнала.
     * @param array $params Параметры запроса области.
     * @return string Предикат области.
     */
    private static function goal_scope(mixed $nodeid, array &$params): string {
        if (!is_int($nodeid) || $nodeid < 1) {
            throw new InvalidArgumentException('Invalid SmoothLingua goal scope');
        }
        $params += ['nodeid' => $nodeid, 'targetnodeid' => $nodeid];
        return "EXISTS (
            SELECT 1 FROM {smoothlingua_meetgoal} g
             WHERE g.meetingid = m.id AND g.cmid = :subject
               AND (g.nodeid = :nodeid OR EXISTS (
                   SELECT 1 FROM {smoothlingua_grpassign} a
                     JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                    WHERE a.id = g.assignmentid AND cfg.nodeid = :targetnodeid
               ))
        )";
    }

    /**
     * Находит старую привязку и новые назначения того же источника и группы.
     *
     * @param int $courseid Курс.
     * @param int $id ID назначения из внутреннего сигнала.
     * @param array $params Параметры запроса области.
     * @return string Предикат области.
     */
    private static function assignment_scope(int $courseid, int $id, array &$params): string {
        global $DB;
        $source = $DB->get_record_sql(
            "SELECT a.groupid, cfg.id AS cfgid
               FROM {smoothlingua_grpassign} a
               JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
               JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
               JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
              WHERE a.id = :id AND l.courseid = :courseid",
            ['id' => $id, 'courseid' => $courseid],
        );
        if ($source === false) {
            return "EXISTS (SELECT 1 FROM {smoothlingua_meetgoal} g WHERE g.meetingid = m.id AND g.assignmentid = :subject)";
        }
        $params += ['groupid' => $source->groupid, 'cfgid' => $source->cfgid];
        return "m.groupid = :groupid AND EXISTS (
            SELECT 1 FROM {smoothlingua_meetgoal} g
              LEFT JOIN {smoothlingua_grpassign} a ON a.id = g.assignmentid
             WHERE g.meetingid = m.id AND (g.assignmentid = :subject OR a.cfgid = :cfgid)
        )";
    }

    /**
     * Применяет одну сверку и синхронизацию календаря под курсным ограждением.
     *
     * @param int $courseid Курс.
     * @param int $meetingid Проверенная встреча области.
     * @param array $scope Исходный точный сигнал операции.
     * @param string $reason Безопасная причина удаления цели.
     * @return array Структурные изменения.
     */
    private static function reconcile_one(int $courseid, int $meetingid, array $scope, string $reason): array {
        global $DB;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $keys = locks::discover($courseid, [$meetingid]);
            $held = locks::take_sources($keys['lessons'], $keys['assignments']);
            try {
                array_push($held, ...locks::take_goals_and_meetings($keys['goals'], $keys['meetings']));
                $transaction = $DB->start_delegated_transaction();
                try {
                    if ($keys !== locks::discover($courseid, [$meetingid])) {
                        $transaction->allow_commit();
                        continue;
                    }
                    $state = reader::stored($meetingid);
                    $now = di::get(clock::class)->time();
                    $preferred = self::preferred_assignment($scope, $state, $reason);
                    $result = $state === null ? self::delete_orphan($meetingid, $reason, [])
                        : self::refresh($state, $now, $preferred, $reason);
                    if ($state !== null && !$result['deletedmeetings'] && reader::assess($state, $now)['historical']) {
                        $missing = self::physically_missing($meetingid);
                        if ($missing) {
                            $deleted = self::remove($state, $missing, 'source_deleted');
                            $result = self::changes($meetingid, false, $missing, $deleted);
                        }
                    }
                    if ($state !== null && !$result['deletedmeetings']) {
                        calendar::sync_locked($meetingid, $now);
                    }
                } catch (Throwable $error) {
                    if (!$transaction->is_disposed()) {
                        $transaction->rollback($error);
                    }
                    throw $error;
                }
                $transaction->allow_commit();
                return $result;
            } finally {
                locks::release($held);
            }
        }
        throw new RuntimeException('SmoothLingua meeting sources changed during locking');
    }

    /**
     * Находит физически исчезнувшие источники исторических привязок.
     *
     * @param int $meetingid Встреча под блокировкой.
     * @return list<int> Исторические цели без ноды или без модуля и контекста.
     */
    private static function physically_missing(int $meetingid): array {
        global $DB;
        $sql = "SELECT g.id
                  FROM {smoothlingua_meetgoal} g
             LEFT JOIN {smoothlingua_node} n ON n.id = g.nodeid
             LEFT JOIN {course_modules} cm ON cm.id = g.cmid
             LEFT JOIN {context} ctx ON ctx.contextlevel = :level AND ctx.instanceid = g.cmid
                 WHERE g.meetingid = :meetingid
                   AND (n.id IS NULL OR (cm.id IS NULL AND ctx.id IS NULL))
              ORDER BY g.id";
        return array_map('intval', $DB->get_fieldset_sql($sql, ['level' => CONTEXT_MODULE, 'meetingid' => $meetingid]));
    }

    /**
     * Разрешает точный сигнал подтверждения к соответствующему действующему назначению.
     *
     * @param array $scope Исходная область сверки.
     * @param array|null $state Снимок встречи.
     * @param string $reason Причина исходного сигнала.
     * @return int|null Назначение, которое вызвало подтверждение.
     */
    private static function preferred_assignment(array $scope, ?array $state, string $reason): ?int {
        if ($scope['kind'] === 'assignment') {
            return $scope['id'];
        }
        if ($scope['kind'] !== 'goal' || $reason !== 'assignment_confirmed') {
            return null;
        }
        foreach ($state['goals'] ?? [] as $goal) {
            if (isset($goal['facts']['current']['assignmentid']) && $goal['cmid'] === $scope['id']
                    && ($goal['nodeid'] === $scope['nodeid'] || ($goal['facts']['targetnodeid'] ?? null) === $scope['nodeid'])) {
                return $goal['facts']['current']['assignmentid'];
            }
        }
        return null;
    }

    /**
     * Обновляет привязки и выполняет обусловленный ими переход.
     *
     * @param array $state Сохранённый снимок с актуальными фактами.
     * @param int $now Время принятия решения.
     * @param int|null $preferred Точное назначение из запроса сверки.
     * @param string $reason Безопасная причина исключения цели.
     * @return array Структурные изменения.
     */
    private static function refresh(array $state, int $now, ?int $preferred, string $reason): array {
        $meetingid = $state['meetingid'];
        if (!$state['goals']) {
            self::delete($state, $reason);
            return self::changes($meetingid, false, [], true);
        }
        if ($state['historical']) {
            return self::changes();
        }
        $assessment = reader::assess($state, $now);
        if ($assessment['historical']) {
            self::settle_started($state, $now);
            return self::changes($meetingid);
        }
        $removed = array_values(array_diff(array_column($state['goals'], 'id'), array_column($assessment['goals'], 'id')));
        if ($removed && self::remove($state, $removed, $reason)) {
            return self::changes($meetingid, false, $removed, true);
        }
        $suspended = $state['time_state'] === 'assignment_pending' || !$assessment['continuous'];
        $choice = $suspended ? self::cohort($assessment['candidates'], $preferred) : null;
        $changed = self::update_goals($state['goals'], $assessment['goals'], $assessment['candidates'], $choice, $now);
        $changed = self::settle_open($state, $assessment, $choice, $suspended, $now) || $changed || $removed;
        return self::changes($changed ? $meetingid : null, $choice !== null, $removed);
    }

    /**
     * Переносит старый цикл в ожидание, новый цикл или истёкшее состояние.
     *
     * @param array $state Сохранённый снимок встречи.
     * @param array $assessment Решение по учебным целям.
     * @param array|null $choice Подтверждённый новый состав.
     * @param bool $suspended Утрата непрерывного цикла.
     * @param int $now Время принятия решения.
     * @return bool Был предметный переход.
     */
    private static function settle_open(array $state, array $assessment, ?array $choice, bool $suspended, int $now): bool {
        $start = $state['proposal']['timestart'];
        $expired = $state['proposalstatus'] === 'open' && $start <= $now;
        if ($expired) {
            self::close_proposal_locked($state, $start, 'expired');
            $state['proposal']['status'] = $state['proposalstatus'] = 'expired';
            $state['proposal']['timeclosed'] = $start;
            self::changed_event($state, 'proposal_expired', 'expired', 0, ['proposalid' => $state['proposalid']]);
        }
        if ($choice !== null) {
            self::promote($state, $choice['members'], $assessment['suspendedat'], $now);
            return true;
        }
        if ($suspended && ($state['time_state'] !== 'assignment_pending' || $expired)) {
            if ($state['proposalstatus'] === 'confirmed') {
                self::close_proposal_locked($state, $assessment['suspendedat'] ?? $now, 'superseded');
            }
            self::set_meeting($state['meetingid'], 'assignment_pending', $now);
            return true;
        }
        if ($expired) {
            self::set_meeting($state['meetingid'], 'proposal_expired', $now);
        }
        return $expired;
    }

    /**
     * Завершает резервирование начавшейся подтверждённой встречи.
     *
     * @param array $state Снимок до наступления подтверждённого начала.
     * @param int $now Время материализации перехода.
     */
    private static function settle_started(array $state, int $now): void {
        global $DB;
        $start = $state['proposal']['timestart'];
        $DB->set_field('smoothlingua_meetproposal', 'timeclosed', $start, ['id' => $state['proposalid']]);
        $DB->set_field('smoothlingua_meet', 'timemodified', $now, ['id' => $state['meetingid']]);
        self::release_slots($state['meetingid']);
        if ($state['cancelid'] !== null) {
            self::close_cancellation_locked($state, $start, 'expired', 0);
        }
    }

    /**
     * Выбирает проверенное назначение новой группы голосования.
     *
     * @param array<int,array> $candidates Назначения по сохранённой цели.
     * @param int|null $preferred Назначение точного сигнала.
     * @return array|null Победивший кандидат.
     */
    private static function cohort(array $candidates, ?int $preferred): ?array {
        if (!$candidates) {
            return null;
        }
        foreach ($candidates as $candidate) {
            if ($candidate['assignmentid'] === $preferred) {
                return $candidate;
            }
        }
        usort($candidates, static fn(array $a, array $b): int =>
            [$a['timecreated'], $a['assignmentid']] <=> [$b['timecreated'], $b['assignmentid']]);
        return reset($candidates);
    }

    /**
     * Обновляет активность и последнее проверенное назначение оставшихся целей.
     *
     * @param list<array> $old Сохранённые привязки.
     * @param list<array> $goals Эффективные привязки.
     * @param array<int,array> $candidates Новые назначения по ID привязки.
     * @param array|null $choice Назначение для нового состава.
     * @param int $now Время принятия решения.
     * @return bool Изменились сохранённые цели.
     */
    private static function update_goals(array $old, array $goals, array $candidates, ?array $choice, int $now): bool {
        global $DB;
        $changed = false;
        $previous = array_column($old, null, 'id');
        foreach ($goals as $goal) {
            if ($choice !== null) {
                $candidate = $candidates[$goal['id']] ?? null;
                $goal['state'] = $candidate !== null && $candidate['members'] === $choice['members'] ? 'active' : 'pending';
                if ($goal['state'] === 'active') {
                    $goal['assignmentid'] = $candidate['assignmentid'];
                }
            }
            $stored = $previous[$goal['id']];
            if ($goal['state'] !== $stored['state'] || $goal['assignmentid'] !== $stored['assignmentid']) {
                $DB->update_record('smoothlingua_meetgoal', [
                    'id' => $goal['id'], 'state' => $goal['state'],
                    'assignmentid' => $goal['assignmentid'], 'timemodified' => $now,
                ]);
                $changed = true;
            }
        }
        return $changed;
    }

    /**
     * Создаёт новый снимок голосования при разрешённой замене состава.
     *
     * @param array $state Старый снимок встречи.
     * @param list<int> $members Подтверждённый новый состав.
     * @param int|null $suspendedat Подтверждённое время утраты старого состава.
     * @param int $now Время принятия решения.
     */
    private static function promote(array $state, array $members, ?int $suspendedat, int $now): void {
        $interval = array_intersect_key($state['proposal'], ['timestart' => true, 'durationmins' => true]);
        $expired = $interval['timestart'] <= $now;
        self::close_proposal_locked($state, $suspendedat ?? $now, 'superseded');
        self::close_cancellation_locked($state, $now, 'superseded', 0);
        $id = self::new_proposal_locked(
            $state['meetingid'], $state['proposalid'], null, $members, $interval, 'membership_changed',
            $expired ? 'proposal_expired' : 'reconfirming', $now,
        );
        notice::record($state['meetingid'], 'membership', $id, null, $members, $now);
        self::changed_event($state, 'membership_reopened', 'membership_changed', 0, [
            'proposalid' => $id, 'replacesid' => $state['proposalid'],
        ]);
    }

    /**
     * Записывает предложение со всем снимком голосов и переключает текущую ссылку встречи.
     *
     * @param int $meetingid Заблокированная встреча.
     * @param int|null $replacesid Предшественник этой встречи.
     * @param int|null $authorid Автор или системный переход.
     * @param list<int> $members Полный снимок ролей.
     * @param array $interval Проверенный UTC-интервал.
     * @param string $reason Код причины предложения.
     * @param string $timestate Новое состояние встречи.
     * @param int $now Время принятия решения.
     * @return int Записанное предложение.
     */
    public static function new_proposal_locked(
        int $meetingid,
        ?int $replacesid,
        ?int $authorid,
        array $members,
        array $interval,
        string $reason,
        string $timestate,
        int $now,
    ): int {
        global $DB;
        $expired = $timestate === 'proposal_expired';
        $proposalid = (int) $DB->insert_record('smoothlingua_meetproposal', [
            'meetingid' => $meetingid, 'authorid' => $authorid, 'replacesid' => $replacesid, 'reason' => $reason,
            'timestart' => $interval['timestart'], 'durationmins' => $interval['durationmins'],
            'status' => $expired ? 'expired' : 'open', 'timecreated' => $now, 'timeconfirmed' => null,
            'timeclosed' => $expired ? $now : null,
        ]);
        $responses = [];
        foreach ($members as $member) {
            $responses[] = ['proposalid' => $proposalid, 'userid' => $member, 'timeaccepted' => $member === $authorid ? $now : null];
        }
        $DB->insert_records('smoothlingua_meetaccept', $responses);
        $DB->update_record('smoothlingua_meet', [
            'id' => $meetingid, 'state' => $timestate, 'proposalid' => $proposalid, 'cancelid' => null, 'timemodified' => $now,
        ]);
        return $proposalid;
    }

    /**
     * Закрывает действующее предложение, сохраняя уже сформированную историю.
     *
     * @param array $state Проверенный снимок текущего предложения.
     * @param int $closedat Проверенная граница закрытия.
     * @param string $status Новый статус действующего предложения.
     */
    public static function close_proposal_locked(array $state, int $closedat, string $status): void {
        global $DB;
        if (in_array($state['proposalstatus'], ['open', 'confirmed'], true)) {
            $DB->update_record('smoothlingua_meetproposal', [
                'id' => $state['proposalid'], 'status' => $status, 'timeclosed' => $closedat,
            ]);
        }
    }

    /**
     * Завершает текущий запрос отмены при замене, наступлении срока или общем согласии.
     *
     * @param array $state Проверенный снимок текущего запроса.
     * @param int $closedat Проверенная граница закрытия.
     * @param string $status Итог запроса.
     * @param int $userid Автор события либо системный пользователь.
     */
    public static function close_cancellation_locked(array $state, int $closedat, string $status, int $userid): void {
        global $DB;
        if ($state['cancelid'] === null) {
            return;
        }
        $DB->update_record('smoothlingua_meetcancel', ['id' => $state['cancelid'], 'status' => $status, 'timeclosed' => $closedat]);
        $DB->set_field('smoothlingua_meet', 'cancelid', null, ['id' => $state['meetingid']]);
        if ($status !== 'agreed') {
            self::changed_event($state, $status === 'expired' ? 'cancellation_expired' : 'cancellation_closed', $status, $userid, [
                'proposalid' => $state['proposalid'], 'cancelid' => $state['cancelid'],
            ]);
        }
    }

    /**
     * Регистрирует проверенный предметный переход средствами Moodle.
     *
     * @param array $state Проверенные идентификаторы встречи.
     * @param string $kind Код перехода.
     * @param string $reason Код причины.
     * @param int $userid Инициатор перехода.
     * @param array<string,int> $ids Проверенные идентификаторы перехода.
     */
    public static function changed_event(array $state, string $kind, string $reason, int $userid, array $ids): void {
        $context = context_course::instance($state['courseid'], IGNORE_MISSING);
        if ($context === false) {
            return;
        }
        meeting_changed::create([
            'objectid' => $state['meetingid'], 'context' => $context, 'userid' => $userid,
            'other' => ['kind' => $kind, 'reason' => $reason, 'groupid' => $state['groupid']] + $ids,
        ])->trigger();
    }

    /**
     * Освобождает все учебные слоты завершившегося цикла.
     *
     * @param int $meetingid Встреча под блокировкой.
     */
    public static function release_slots(int $meetingid): void {
        global $DB;
        $DB->delete_records_subquery(
            'smoothlingua_meetopen',
            'goalid',
            'id',
            'SELECT id FROM {smoothlingua_meetgoal} WHERE meetingid = :meetingid',
            ['meetingid' => $meetingid],
        );
    }

    /**
     * Вносит новый статус и время изменения агрегата.
     *
     * @param int $meetingid Встреча под блокировкой.
     * @param string $timestate Код предметного состояния.
     * @param int $now Время принятия решения.
     */
    private static function set_meeting(int $meetingid, string $timestate, int $now): void {
        global $DB;
        $DB->update_record('smoothlingua_meet', ['id' => $meetingid, 'state' => $timestate, 'timemodified' => $now]);
    }

    /**
     * Удаляет точные цели после снятия их резерва и ссылки из квитанций.
     *
     * @param array $state Снимок встречи перед удалением.
     * @param list<int> $ids Проверенные ID целей этой встречи.
     * @param string $reason Безопасная причина.
     * @return bool Встреча полностью удалена.
     */
    private static function remove(array $state, array $ids, string $reason): bool {
        global $DB;
        if (count($ids) === count($state['goals'])) {
            self::delete($state, $reason);
            return true;
        }
        foreach ($state['goals'] as $goal) {
            if (!in_array($goal['id'], $ids, true)) {
                continue;
            }
            $DB->set_field('smoothlingua_meetop', 'goalid', null, ['meetingid' => $state['meetingid'], 'goalid' => $goal['id']]);
            $DB->delete_records('smoothlingua_meetopen', ['goalid' => $goal['id']]);
            $DB->delete_records('smoothlingua_meetgoal', ['meetingid' => $state['meetingid'], 'id' => $goal['id']]);
            self::goal_detached($state, $goal, $reason);
        }
        return false;
    }

    /**
     * Удаляет осиротевшую встречу без целей при физической очистке.
     *
     * @param int $meetingid Встреча под блокировкой.
     * @param string $reason Причина очистки.
     * @param list<int> $goalids Точные цели, если очистка вызвана для существующих связей.
     * @return array Структурные изменения.
     */
    private static function delete_orphan(int $meetingid, string $reason, array $goalids): array {
        global $DB;
        $meeting = $DB->get_record('smoothlingua_meet', ['id' => $meetingid], 'id,courseid,groupid');
        if ($meeting === false) {
            return self::changes();
        }
        if ($goalids || $DB->record_exists('smoothlingua_meetgoal', ['meetingid' => $meetingid])) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        self::delete([
            'meetingid' => $meetingid, 'courseid' => (int) $meeting->courseid, 'groupid' => (int) $meeting->groupid,
        ], $reason);
        return self::changes($meetingid, false, [], true);
    }

    /**
     * Удаляет проекции и дочерние снимки встречи, потерявшей последнюю цель.
     *
     * @param array $state Проверенная встреча из сохранённых записей.
     * @param string $reason Безопасная причина.
     */
    private static function delete(array $state, string $reason): void {
        global $DB;
        $meetingid = $state['meetingid'];
        $scope = ['meetingid' => $meetingid];
        calendar::delete_locked($meetingid);
        $DB->delete_records('smoothlingua_meetnotice', $scope);
        $DB->delete_records('smoothlingua_meetop', $scope);
        self::release_slots($meetingid);
        $DB->delete_records('smoothlingua_meetgoal', $scope);
        $DB->update_record('smoothlingua_meet', ['id' => $meetingid, 'proposalid' => null, 'cancelid' => null]);
        $DB->delete_records_subquery(
            'smoothlingua_meetcaccept',
            'cancelid',
            'id',
            'SELECT id FROM {smoothlingua_meetcancel} WHERE meetingid = :meetingid',
            $scope,
        );
        $DB->delete_records('smoothlingua_meetcancel', $scope);
        $DB->delete_records_subquery(
            'smoothlingua_meetaccept',
            'proposalid',
            'id',
            'SELECT id FROM {smoothlingua_meetproposal} WHERE meetingid = :meetingid',
            $scope,
        );
        $DB->delete_records('smoothlingua_meetproposal', $scope);
        $DB->delete_records('smoothlingua_meet', ['id' => $meetingid]);
        foreach ($state['goals'] ?? [] as $goal) {
            self::goal_detached($state, $goal, $reason);
        }
        $context = context_course::instance($state['courseid'], IGNORE_MISSING);
        $other = ['groupid' => $state['groupid'], 'reason' => audit::removal_reason($reason)];
        if ($context === false) {
            $context = context_system::instance();
            $other['courseid'] = $state['courseid'];
        }
        meeting_deleted::create(['objectid' => $meetingid, 'context' => $context, 'userid' => 0, 'other' => $other])->trigger();
    }

    /**
     * Фиксирует исключение цели в том числе при удалении последней привязки.
     *
     * @param array $state Проверенные идентификаторы встречи.
     * @param array $goal Удалённая привязка из сохранённых записей.
     * @param string $reason Причина владельца операции.
     */
    private static function goal_detached(array $state, array $goal, string $reason): void {
        self::changed_event($state, 'goal_detached', audit::removal_reason($reason), 0, [
            'goalid' => $goal['id'], 'cmid' => $goal['cmid'], 'nodeid' => $goal['nodeid'], 'assignmentid' => $goal['assignmentid'],
        ]);
    }

    /**
     * Возвращает устойчивую форму результата сверки.
     *
     * @param int|null $meetingid Изменённая встреча.
     * @param bool $reconfirmed Создано согласование нового состава.
     * @param list<int> $removed Удалённые цели.
     * @param bool $deleted Удалена встреча.
     * @return array Структурные изменения.
     */
    private static function changes(?int $meetingid = null, bool $reconfirmed = false, array $removed = [], bool $deleted = false): array {
        return [
            'affected' => $meetingid === null ? [] : [$meetingid], 'reconfirmed' => $reconfirmed ? [$meetingid] : [],
            'removedgoals' => $removed, 'deletedmeetings' => $deleted ? [$meetingid] : [], 'nextafterid' => null,
        ];
    }
}
