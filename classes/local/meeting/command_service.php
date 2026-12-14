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
use core\clock;
use core\di;
use core\lock\lock_config;
use core_date as date;
use core_user;
use dml_write_exception;
use mod_smoothlingua\event\meeting_created;
use mod_smoothlingua\local\content\deletion_fence;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Выполняет команды планировщика в единой транзакции с их квитанциями.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class command_service {
    /** @var array<string,list<string>> Точные входные поля каждой команды. */
    private const array FIELDS = [
        'create' => ['cmid', 'nodeid', 'assignmentid', 'interval'],
        'attach' => ['meetingid', 'cmid', 'nodeid', 'assignmentid', 'proposalid'],
        'accept_time' => ['meetingid', 'proposalid'],
        'counterpropose' => ['meetingid', 'proposalid', 'interval'],
        'reschedule' => ['meetingid', 'proposalid', 'interval'],
        'request_cancellation' => ['meetingid', 'proposalid'],
        'accept_cancellation' => ['meetingid', 'proposalid', 'cancelid'],
    ];

    /**
     * Применяет одну команду авторизованного пользователя или возвращает её квитанцию.
     *
     * @param int $userid Автор подтверждённой Moodle-формы.
     * @param array $command Нормализуемое предметное действие.
     * @return array Исход, проверенные ID и доступное состояние либо ошибки.
     */
    public static function execute(int $userid, array $command): array {
        global $USER;
        if ($userid <= 0 || (int) $USER->id !== $userid) {
            return self::result('access_denied');
        }
        [$input, $errors] = self::normalize($command);
        if ($errors) {
            return self::result('invalid_fields', ['errors' => $errors]);
        }
        $factory = lock_config::get_lock_factory('mod_smoothlingua_meeting');
        try {
            $oplock = $factory->get_lock('op:' . $userid . ':' . $input['operationkey'], 2, 60);
            if ($oplock === false) {
                return self::result('technical_failure');
            }
            try {
                return self::execute_fenced($userid, $input, self::digest($input));
            } finally {
                $oplock->release();
            }
        } catch (Throwable) {
            return self::result('technical_failure');
        }
    }

    /**
     * Проверяет тип, точный состав полей и стабильное представление команды.
     *
     * @param array $command Вход планировщика.
     * @return array{array,array<string,string>} Нормализованный порядок полей и ошибки.
     */
    private static function normalize(array $command): array {
        $action = $command['action'] ?? null;
        if (!is_string($action) || !isset(self::FIELDS[$action])) {
            return [[], ['action' => 'invalid_fields']];
        }
        $required = ['action', 'courseid', 'operationkey', ...self::FIELDS[$action]];
        if (array_diff(array_keys($command), $required)) {
            return [[], ['action' => 'invalid_fields']];
        }
        $errors = [];
        $input = [];
        foreach ($required as $key) {
            $value = $command[$key] ?? null;
            if ($key === 'operationkey') {
                if (!is_string($value) || !preg_match('/\A[a-f0-9]{32}\z/D', $value)) {
                    $errors[$key] = 'invalid_fields';
                }
            } else if ($key === 'interval') {
                $normalized = is_array($value) ? local_time::normalize($value)
                    : ['fields' => [], 'errors' => ['interval' => 'invalid_fields']];
                $value = $normalized['fields'];
                $errors += $normalized['errors'];
            } else if ($key !== 'action' && (!is_int($value) || $value < 1)) {
                $errors[$key] = 'invalid_integer';
            }
            $input[$key] = $value;
        }
        return [$input, $errors];
    }

    /**
     * Хеширует только данные операции в предопределённом порядке.
     *
     * @param array $input Нормализованная команда.
     * @return string SHA-256 от типизированных входных полей.
     */
    private static function digest(array $input): string {
        unset($input['operationkey']);
        return hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    }

    /**
     * Устанавливает курсную область по подтверждённой квитанции либо новой команде.
     *
     * @param int $userid Автор операции.
     * @param array $input Нормализованная команда.
     * @param string $digest Отпечаток команды.
     * @return array Ответ интерфейсу.
     */
    private static function execute_fenced(int $userid, array $input, string $digest): array {
        global $DB;
        locks::primary();
        $receipt = self::receipt($userid, $input['operationkey']);
        $courseid = $receipt === null ? $input['courseid'] : (int) $DB->get_field('smoothlingua_meet', 'courseid', [
            'id' => $receipt->meetingid,
        ]);
        if ($courseid < 1) {
            return self::result('access_denied');
        }
        $course = deletion_fence::lock_course($courseid, 2, 60);
        if ($course === false) {
            return self::result('technical_failure');
        }
        try {
            $result = self::apply_fenced($userid, $input, $digest, $courseid, $receipt);
            return self::hydrate($result, $userid);
        } finally {
            $course->release();
        }
    }

    /**
     * Собирает ресурсы и применяет одну короткую транзакцию.
     *
     * @param int $userid Автор операции.
     * @param array $input Нормализованная команда.
     * @param string $digest Отпечаток команды.
     * @param int $courseid Ограждённый курс.
     * @param stdClass|null $receipt Квитанция, если команда уже применялась.
     * @return array Внутренний исход команды.
     */
    private static function apply_fenced(int $userid, array $input, string $digest, int $courseid, ?stdClass $receipt): array {
        $meetingids = $receipt !== null ? [(int) $receipt->meetingid] : (isset($input['meetingid']) ? [$input['meetingid']] : []);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $target = $receipt === null && isset($input['cmid']) ? self::target($input, $userid)['goal'] : null;
            $keys = locks::discover($courseid, $meetingids, $target);
            $held = locks::take_sources($keys['lessons'], $keys['assignments']);
            try {
                array_push($held, ...locks::take_goals_and_meetings($keys['goals'], $keys['meetings']));
                $result = self::transaction($userid, $input, $digest, $courseid, $receipt, $meetingids, $keys, $target);
                if ($result !== null) {
                    return $result;
                }
            } catch (dml_write_exception $failure) {
                $winner = self::receipt($userid, $input['operationkey']);
                if ($receipt === null && $winner !== null && self::receipt_course($winner, $courseid)) {
                    $receipt = $winner;
                    $meetingids = [(int) $winner->meetingid];
                } else if ($target === null || locks::discover($courseid, $meetingids, $target) === $keys) {
                    throw $failure;
                }
            } finally {
                locks::release($held);
            }
        }
        throw new RuntimeException('SmoothLingua meeting sources changed during locking');
    }

    /**
     * Применяет новые записи либо проверяет квитанцию на свежих данных основного подключения.
     *
     * @param int $userid Автор операции.
     * @param array $input Нормализованная команда.
     * @param string $digest Отпечаток команды.
     * @param int $courseid Ограждённый курс.
     * @param stdClass|null $receipt Квитанция повтора.
     * @param list<int> $meetingids Встречи команды.
     * @param array $keys Уже захваченные ключи.
     * @param array|null $target Ожидаемая учебная цель.
     * @return array|null Исход либо признак необходимости собрать ключи заново.
     */
    private static function transaction(
        int $userid,
        array $input,
        string $digest,
        int $courseid,
        ?stdClass $receipt,
        array $meetingids,
        array $keys,
        ?array $target,
    ): ?array {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            $incoming = $receipt === null && isset($input['cmid']) ? self::target($input, $userid) : ['goal' => null, 'outcome' => null];
            if (($incoming['goal']['groupid'] ?? null) !== ($target['groupid'] ?? null)
                    || $keys !== locks::discover($courseid, $meetingids, $incoming['goal'])) {
                $transaction->allow_commit();
                return null;
            }
            $meetingid = $meetingids[0] ?? null;
            $owner = self::reservation($courseid, $incoming['goal']);
            $sources = self::fresh_sources($meetingid, $owner, $courseid);
            $now = di::get(clock::class)->time();
            if ($receipt !== null) {
                $result = self::replay($receipt, $digest, $sources[$meetingid] ?? null, $userid, $now);
            } else {
                $result = self::apply_new($input, $userid, $incoming, $owner, $sources, $now);
                if (in_array($result['outcome'], ['applied', 'existing'], true)) {
                    self::record($userid, $input, $digest, $result, $now);
                }
            }
            $transaction->allow_commit();
            return $result;
        } catch (Throwable $failure) {
            if (!$transaction->is_disposed()) {
                $transaction->rollback($failure);
            }
            throw $failure;
        }
    }

    /**
     * Проверяет серверный допуск к точно указанному активному назначению.
     *
     * @param array $input Нормализованная команда с целью.
     * @param int $userid Автор операции.
     * @return array{goal:?array,outcome:?string} Допущенная цель или безопасная причина.
     */
    private static function target(array $input, int $userid): array {
        $plan = access::plan($input['courseid'], $input['cmid'], $input['nodeid'], $userid);
        foreach ($plan['assignments'] as $assignment) {
            if ($assignment['assignmentid'] !== $input['assignmentid']) {
                continue;
            }
            $goal = access::goal($input['courseid'], $input['cmid'], $input['nodeid'], $assignment['groupid'], $userid);
            if ($goal !== null && $goal['assignmentid'] === $input['assignmentid']
                    && in_array($userid, $goal['members'], true) && access::in_learner_mode($goal['cm'], $userid)) {
                return ['goal' => $goal, 'outcome' => null];
            }
        }
        return ['goal' => null, 'outcome' => $plan['status'] === 'denied' ? 'access_denied' : 'assignment_missing'];
    }

    /**
     * Читает проверенные факты встреч до получения серверного времени перехода.
     *
     * @param int|null $meetingid Выбранная встреча.
     * @param array|null $owner Физический владелец входящего слота.
     * @param int $courseid Ограждённый курс.
     * @return array<int,array> Снимки непосредственно затронутых встреч.
     */
    private static function fresh_sources(?int $meetingid, ?array $owner, int $courseid): array {
        $sources = [];
        foreach (array_unique([$meetingid, $owner['meetingid'] ?? null]) as $id) {
            if ($id !== null && ($state = reader::stored($id)) !== null && $state['courseid'] === $courseid) {
                $sources[$id] = $state;
            }
        }
        return $sources;
    }

    /**
     * Проверяет продолжающийся допуск прежде, чем сравнить нагрузку и показать квитанцию.
     *
     * @param stdClass $receipt Квитанция автора.
     * @param string $digest Отпечаток новой подачи.
     * @param array|null $source Снимок встречи квитанции из ограждённого курса.
     * @param int $userid Автор операции.
     * @param int $now Время проверки.
     * @return array Безопасный исход повтора.
     */
    private static function replay(stdClass $receipt, string $digest, ?array $source, int $userid, int $now): array {
        $state = $source === null ? null : reader::state($source['meetingid'], $now);
        $access = self::admission($state, $userid);
        $goalcommand = in_array($receipt->action, ['create', 'attach'], true);
        if ($access === null || ($goalcommand && !self::can_replay_goal($source, (int) $receipt->goalid, $userid))
                || !self::owned_receipt($receipt)) {
            return self::result('access_denied');
        }
        if (!hash_equals($receipt->payloadhash, $digest)) {
            return self::result('operation_key_conflict');
        }
        return self::result($receipt->outcome, [
            'meetingid' => (int) $receipt->meetingid, 'goalid' => $receipt->goalid === null ? null : (int) $receipt->goalid,
            'proposalid' => $receipt->proposalid === null ? null : (int) $receipt->proposalid,
            'cancelid' => $receipt->cancelid === null ? null : (int) $receipt->cancelid, 'replayed' => true,
        ]);
    }

    /**
     * Проверяет продолжающийся доступ к сохранённым координатам исходной команды.
     *
     * @param array $source Сохранённые привязки уже допущенной встречи.
     * @param int $goalid Учебная цель из квитанции.
     * @param int $userid Автор операции.
     * @return bool Сохранился учебный допуск к точной цели.
     */
    private static function can_replay_goal(array $source, int $goalid, int $userid): bool {
        $goal = array_column($source['goals'], null, 'id')[$goalid] ?? null;
        if ($goal === null) {
            return false;
        }
        $admitted = access::goal($source['courseid'], $goal['cmid'], $goal['nodeid'], $source['groupid'], $userid);
        return $admitted !== null && access::in_learner_mode($admitted['cm'], $userid);
    }

    /**
     * Проверяет принадлежность версий, сохранённых в квитанции этой встречи.
     *
     * @param stdClass $receipt Квитанция из базы данных.
     * @return bool Версии и привязка принадлежат встрече.
     */
    private static function owned_receipt(stdClass $receipt): bool {
        global $DB;
        $scope = ['meetingid' => $receipt->meetingid];
        return ($receipt->goalid === null || $DB->record_exists('smoothlingua_meetgoal', $scope + ['id' => $receipt->goalid]))
            && ($receipt->proposalid === null || $DB->record_exists('smoothlingua_meetproposal', $scope + ['id' => $receipt->proposalid]))
            && ($receipt->cancelid === null || $DB->record_exists('smoothlingua_meetcancel', $scope + [
                'id' => $receipt->cancelid, 'proposalid' => $receipt->proposalid,
            ]));
    }

    /**
     * Проверяет текущий допуск и применяет команду к установленным срокам и связям.
     *
     * @param array $input Нормализованная команда.
     * @param int $userid Автор операции.
     * @param array $incoming Авторизованная входящая цель или причина отказа.
     * @param array|null $owner Владелец физического резерва цели.
     * @param array<int,array> $sources Свежие факты встреч.
     * @param int $now Авторитетное время операции.
     * @return array Внутренний исход.
     */
    private static function apply_new(array $input, int $userid, array $incoming, ?array $owner, array $sources, int $now): array {
        $meetingid = $input['meetingid'] ?? null;
        $current = isset($sources[$meetingid]) ? reader::state($meetingid, $now) : null;
        if ($meetingid !== null && self::admission($current, $userid) === null) {
            return self::result('access_denied');
        }
        if ($incoming['outcome'] !== null) {
            return self::result($incoming['outcome']);
        }
        $project = [];
        foreach (array_keys($sources) as $id) {
            $changes = reconcile::refresh_locked($id, $now);
            if ($changes['affected'] && !$changes['deletedmeetings']) {
                $project[$id] = true;
            }
        }
        $current = $meetingid === null ? null : reader::state($meetingid, $now);
        $access = self::admission($current, $userid);
        if ($meetingid !== null && $access === null) {
            $result = self::result('access_denied');
        } else {
            $owner = self::reservation($input['courseid'], $incoming['goal']);
            $result = self::transition($input, $current, $access, $incoming['goal'], $owner, $userid, $now, $project);
        }
        foreach (array_keys($project) as $id) {
            calendar::sync_locked($id, $now);
        }
        return $result;
    }

    /**
     * Выбирает предметное действие после проверки действующего предложения.
     *
     * @param array $input Нормализованная команда.
     * @param array|null $state Состояние встречи.
     * @param array|null $access Проверенный допуск.
     * @param array|null $goal Точное входящее назначение.
     * @param array|null $owner Сохранившийся резерв входящей цели.
     * @param int $userid Автор операции.
     * @param int $now Авторитетное время операции.
     * @param array<int,true> $project Встречи для итоговой синхронизации.
     * @return array Внутренний исход.
     */
    private static function transition(
        array $input,
        ?array $state,
        ?array $access,
        ?array $goal,
        ?array $owner,
        int $userid,
        int $now,
        array &$project,
    ): array {
        if ($input['action'] === 'create') {
            return self::create($input, $goal, $owner, $userid, $now);
        }
        if ($input['proposalid'] !== $state['proposalid']) {
            return self::current_result('proposal_superseded', $state);
        }
        if (!$access['canmutate']) {
            return self::closed_transition($input, $state, $userid);
        }
        return match ($input['action']) {
            'attach' => self::attach($state, $goal, $owner, $userid, $now, $project),
            'accept_time' => self::accept_time($state, $userid, $now, $project),
            'counterpropose', 'reschedule' => self::replace($input, $state, $userid, $now, $project),
            'request_cancellation' => self::request_cancellation($state, $userid, $now),
            'accept_cancellation' => self::accept_cancellation($state, $input['cancelid'], $userid, $now, $project),
        };
    }

    /**
     * Создаёт встречу с начальным предложением и резервом цели.
     *
     * @param array $input Нормализованная команда.
     * @param array $goal Допущенное активное назначение.
     * @param array|null $owner Владелец резерва.
     * @param int $userid Автор предложения.
     * @param int $now Авторитетное время операции.
     * @return array Внутренний исход.
     */
    private static function create(array $input, array $goal, ?array $owner, int $userid, int $now): array {
        global $DB;
        if ($owner !== null) {
            $state = reader::state($owner['meetingid'], $now);
            $access = self::admission($state, $userid);
            if ($access !== null && in_array($owner['goalid'], array_column($access['goals'], 'goalid'), true)) {
                return self::current_result('existing', $state, ['goalid' => $owner['goalid']]);
            }
            return self::result('goal_conflict');
        }
        $resolved = self::resolve_interval($input, $userid, $now);
        if ($resolved['interval'] === null) {
            return self::invalid_interval($resolved);
        }
        $meetingid = (int) $DB->insert_record('smoothlingua_meet', [
            'courseid' => $goal['courseid'], 'groupid' => $goal['groupid'], 'proposalid' => null, 'cancelid' => null,
            'state' => 'awaiting_confirmation', 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $goalid = self::insert_goal($meetingid, $goal, $now);
        $proposalid = reconcile::new_proposal_locked(
            $meetingid, null, $userid, $goal['members'], $resolved['interval'], 'initial', 'awaiting_confirmation', $now,
        );
        $invitees = array_values(array_diff($goal['members'], [$userid]));
        notice::record($meetingid, 'initial', $proposalid, null, $invitees, $now);
        meeting_created::create([
            'objectid' => $meetingid, 'context' => context_course::instance($goal['courseid']), 'userid' => $userid,
            'other' => self::goal_ids($goal, $goalid) + ['groupid' => $goal['groupid'], 'proposalid' => $proposalid, 'reason' => 'initial'],
        ])->trigger();
        return self::result('applied', ['meetingid' => $meetingid, 'goalid' => $goalid, 'proposalid' => $proposalid]);
    }

    /**
     * Присоединяет точную цель к совместимому действующему времени.
     *
     * @param array $state Проверенная встреча.
     * @param array $goal Допущенное активное назначение.
     * @param array|null $owner Владелец резерва.
     * @param int $userid Автор операции.
     * @param int $now Авторитетное время операции.
     * @param array<int,true> $project Встречи для итоговой синхронизации.
     * @return array Внутренний исход.
     */
    private static function attach(array $state, array $goal, ?array $owner, int $userid, int $now, array &$project): array {
        global $DB;
        if ($goal['groupid'] !== $state['groupid'] || $goal['members'] !== $state['members']
                || !in_array($state['time_state'], ['awaiting_confirmation', 'reconfirming', 'confirmed'], true)) {
            return self::current_result('state_conflict', $state);
        }
        if ($owner !== null) {
            if ($owner['meetingid'] === $state['meetingid']) {
                return self::current_result('existing', $state, ['goalid' => $owner['goalid']]);
            }
            $conflict = reader::state($owner['meetingid'], $now);
            $link = self::admission($conflict, $userid) === null ? null : $owner['meetingid'];
            return self::current_result('goal_conflict', $state, ['conflictmeetingid' => $link]);
        }
        $goalid = self::insert_goal($state['meetingid'], $goal, $now);
        $DB->set_field('smoothlingua_meet', 'timemodified', $now, ['id' => $state['meetingid']]);
        $project[$state['meetingid']] = true;
        reconcile::changed_event($state, 'goal_attached', 'attach', $userid, self::goal_ids($goal, $goalid) + [
            'proposalid' => $state['proposalid'],
        ]);
        return self::current_result('applied', $state, ['goalid' => $goalid]);
    }

    /**
     * Записывает персональный голос и завершает согласование при единогласии.
     *
     * @param array $state Проверенная встреча.
     * @param int $userid Владелец строки ответа.
     * @param int $now Авторитетное время операции.
     * @param array<int,true> $project Встречи для итоговой синхронизации.
     * @return array Внутренний исход.
     */
    private static function accept_time(array $state, int $userid, int $now, array &$project): array {
        global $DB;
        if ($state['proposalstatus'] === 'expired') {
            return self::current_result('proposal_expired', $state);
        }
        $responses = array_column($state['proposal']['responses'], 'timeaccepted', 'userid');
        if (isset($responses[$userid])) {
            return self::current_result('existing', $state);
        }
        if ($state['proposalstatus'] !== 'open' || !array_key_exists($userid, $responses)) {
            return self::current_result('state_conflict', $state);
        }
        $DB->set_field_select('smoothlingua_meetaccept', 'timeaccepted', $now,
            'proposalid = :proposalid AND userid = :userid AND timeaccepted IS NULL',
            ['proposalid' => $state['proposalid'], 'userid' => $userid]);
        $version = ['proposalid' => $state['proposalid']];
        reconcile::changed_event($state, 'time_accepted', 'accept_time', $userid, $version);
        if (count(array_filter($responses, static fn(?int $time): bool => $time === null)) === 1) {
            self::confirm($state, $userid, $now);
            $project[$state['meetingid']] = true;
        } else {
            $DB->set_field('smoothlingua_meet', 'timemodified', $now, ['id' => $state['meetingid']]);
        }
        return self::current_result('applied', $state);
    }

    /**
     * Подтверждает интервал последним единогласным голосом.
     *
     * @param array $state Проверенная встреча.
     * @param int $userid Автор последнего ответа.
     * @param int $now Авторитетное время операции.
     */
    private static function confirm(array $state, int $userid, int $now): void {
        global $DB;
        $DB->update_record('smoothlingua_meetproposal', [
            'id' => $state['proposalid'], 'status' => 'confirmed', 'timeconfirmed' => $now,
        ]);
        $DB->update_record('smoothlingua_meet', ['id' => $state['meetingid'], 'state' => 'confirmed', 'timemodified' => $now]);
        notice::record($state['meetingid'], 'confirmed', $state['proposalid'], null, $state['members'], $now);
        reconcile::changed_event($state, 'time_confirmed', 'last_acceptance', $userid, ['proposalid' => $state['proposalid']]);
    }

    /**
     * Записывает новое время и сбрасывает цикл голосования и запрос отмены.
     *
     * @param array $input Нормализованная команда.
     * @param array $state Проверенная встреча.
     * @param int $userid Автор нового предложения.
     * @param int $now Авторитетное время операции.
     * @param array<int,true> $project Встречи для итоговой синхронизации.
     * @return array Внутренний исход.
     */
    private static function replace(array $input, array $state, int $userid, int $now, array &$project): array {
        $reschedule = $input['action'] === 'reschedule';
        $allowed = $reschedule ? $state['time_state'] === 'confirmed'
            : in_array($state['time_state'], ['awaiting_confirmation', 'reconfirming', 'proposal_expired'], true);
        if (!$allowed) {
            return self::current_result('state_conflict', $state);
        }
        $resolved = self::resolve_interval($input, $userid, $now);
        if ($resolved['interval'] === null) {
            return self::invalid_interval($resolved);
        }
        $reason = $reschedule ? 'rescheduled' : ($state['proposalstatus'] === 'expired' ? 'reproposed' : 'counterproposed');
        reconcile::close_proposal_locked($state, $now, 'superseded');
        reconcile::close_cancellation_locked($state, $now, 'superseded', $userid);
        $proposalid = reconcile::new_proposal_locked(
            $state['meetingid'], $state['proposalid'], $userid, $state['members'], $resolved['interval'], $reason, 'reconfirming', $now,
        );
        notice::record($state['meetingid'], 'replacement', $proposalid, null, $state['members'], $now);
        reconcile::changed_event($state, 'proposal_replaced', $reason, $userid, [
            'proposalid' => $proposalid, 'replacesid' => $state['proposalid'],
        ]);
        $project[$state['meetingid']] = true;
        return self::result('applied', ['meetingid' => $state['meetingid'], 'proposalid' => $proposalid]);
    }

    /**
     * Открывает отдельный снимок согласования отмены для действующего предложения.
     *
     * @param array $state Проверенная встреча.
     * @param int $userid Инициатор отмены.
     * @param int $now Авторитетное время операции.
     * @return array Внутренний исход.
     */
    private static function request_cancellation(array $state, int $userid, int $now): array {
        global $DB;
        if ($state['cancellation_pending']) {
            return self::current_result('existing', $state, ['cancelid' => $state['cancelid']]);
        }
        $cancelid = (int) $DB->insert_record('smoothlingua_meetcancel', [
            'meetingid' => $state['meetingid'], 'proposalid' => $state['proposalid'], 'authorid' => $userid,
            'status' => 'pending', 'timecreated' => $now, 'timeclosed' => null,
        ]);
        $responses = [];
        foreach ($state['members'] as $member) {
            $responses[] = ['cancelid' => $cancelid, 'userid' => $member, 'timeaccepted' => $member === $userid ? $now : null];
        }
        $DB->insert_records('smoothlingua_meetcaccept', $responses);
        $DB->update_record('smoothlingua_meet', ['id' => $state['meetingid'], 'cancelid' => $cancelid, 'timemodified' => $now]);
        notice::record($state['meetingid'], 'cancellation_requested', $state['proposalid'], $cancelid, $state['members'], $now);
        reconcile::changed_event($state, 'cancellation_requested', 'request_cancellation', $userid, [
            'proposalid' => $state['proposalid'], 'cancelid' => $cancelid,
        ]);
        return self::current_result('applied', $state, ['cancelid' => $cancelid]);
    }

    /**
     * Записывает персональное согласие на точный запрос отмены.
     *
     * @param array $state Проверенная встреча.
     * @param int $cancelid Ожидаемый действующий запрос.
     * @param int $userid Автор ответа.
     * @param int $now Авторитетное время операции.
     * @param array<int,true> $project Встречи для итоговой синхронизации.
     * @return array Внутренний исход.
     */
    private static function accept_cancellation(array $state, int $cancelid, int $userid, int $now, array &$project): array {
        global $DB;
        if (!$state['cancellation_pending'] || $state['cancelid'] !== $cancelid) {
            return self::current_result('cancellation_closed', $state);
        }
        $responses = array_column($state['cancellation']['responses'], 'timeaccepted', 'userid');
        if (!array_key_exists($userid, $responses)) {
            return self::result('access_denied');
        }
        if ($responses[$userid] !== null) {
            return self::current_result('existing', $state, ['cancelid' => $cancelid]);
        }
        $DB->set_field_select('smoothlingua_meetcaccept', 'timeaccepted', $now,
            'cancelid = :cancelid AND userid = :userid AND timeaccepted IS NULL', ['cancelid' => $cancelid, 'userid' => $userid]);
        reconcile::changed_event($state, 'cancellation_accepted', 'accept_cancellation', $userid, [
            'proposalid' => $state['proposalid'], 'cancelid' => $cancelid,
        ]);
        if (count(array_filter($responses, static fn(?int $time): bool => $time === null)) === 1) {
            self::cancel($state, $userid, $now);
            $project[$state['meetingid']] = true;
        } else {
            $DB->set_field('smoothlingua_meet', 'timemodified', $now, ['id' => $state['meetingid']]);
        }
        return self::current_result('applied', $state, ['cancelid' => $cancelid]);
    }

    /**
     * Фиксирует согласованную отмену и освобождает цели для нового планирования.
     *
     * @param array $state Встреча с текущим запросом.
     * @param int $userid Автор последнего согласия.
     * @param int $now Авторитетное время операции.
     */
    private static function cancel(array $state, int $userid, int $now): void {
        global $DB;
        reconcile::close_cancellation_locked($state, $now, 'agreed', $userid);
        reconcile::close_proposal_locked($state, $now, 'cancelled');
        $DB->update_record('smoothlingua_meet', ['id' => $state['meetingid'], 'state' => 'cancelled', 'timemodified' => $now]);
        reconcile::release_slots($state['meetingid']);
        notice::record($state['meetingid'], 'cancelled', $state['proposalid'], $state['cancelid'], $state['members'], $now);
        reconcile::changed_event($state, 'cancelled', 'last_acceptance', $userid, [
            'proposalid' => $state['proposalid'], 'cancelid' => $state['cancelid'],
        ]);
    }

    /**
     * Возвращает эквивалент ранее принятого голоса на сохранённой исторической версии.
     *
     * @param array $input Нормализованная команда.
     * @param array $state Допущенная историческая встреча.
     * @param int $userid Владелец голоса.
     * @return array Внутренний исход.
     */
    private static function closed_transition(array $input, array $state, int $userid): array {
        global $DB;
        if ($input['action'] === 'accept_cancellation') {
            $cancelid = $input['cancelid'];
            $accepted = $state['time_state'] === 'cancelled' && $DB->record_exists('smoothlingua_meetcancel', [
                'id' => $cancelid, 'meetingid' => $state['meetingid'], 'proposalid' => $state['proposalid'], 'status' => 'agreed',
            ]) && $DB->record_exists_select('smoothlingua_meetcaccept',
                'cancelid = :cancelid AND userid = :userid AND timeaccepted IS NOT NULL', ['cancelid' => $cancelid, 'userid' => $userid]);
            return $accepted ? self::current_result('existing', $state, ['cancelid' => $cancelid])
                : self::current_result('cancellation_closed', $state);
        }
        if ($input['action'] === 'accept_time' && $state['proposalstatus'] === 'confirmed'
                && isset(array_column($state['proposal']['responses'], 'timeaccepted', 'userid')[$userid])) {
            return self::current_result('existing', $state);
        }
        return self::current_result('state_conflict', $state);
    }

    /**
     * Записывает новую цель и единственный открытый слот.
     *
     * @param int $meetingid Встреча под блокировкой.
     * @param array $goal Точное назначение, проверенное для команды.
     * @param int $now Авторитетное время операции.
     * @return int ID сохранённой цели.
     */
    private static function insert_goal(int $meetingid, array $goal, int $now): int {
        global $DB;
        $goalid = (int) $DB->insert_record('smoothlingua_meetgoal', [
            'meetingid' => $meetingid, 'cmid' => $goal['cmid'], 'nodeid' => $goal['nodeid'], 'assignmentid' => $goal['assignmentid'],
            'state' => 'active', 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $DB->insert_record('smoothlingua_meetopen', [
            'courseid' => $goal['courseid'], 'cmid' => $goal['cmid'], 'nodeid' => $goal['nodeid'],
            'groupid' => $goal['groupid'], 'goalid' => $goalid,
        ]);
        return $goalid;
    }

    /**
     * Добавляет проверенные машинные ID учебной цели в журнал.
     *
     * @param array $goal Проверенные координаты цели.
     * @param int $goalid Сохранённое значение связи.
     * @return array<string,int> Разрешённые поля журнала.
     */
    private static function goal_ids(array $goal, int $goalid): array {
        return [
            'goalid' => $goalid, 'cmid' => $goal['cmid'], 'nodeid' => $goal['nodeid'], 'assignmentid' => $goal['assignmentid'],
        ];
    }

    /**
     * Повторно разрешает локальное время новой команды по профилю Moodle.
     *
     * @param array $input Нормализованная команда.
     * @param int $userid Автор выбора времени.
     * @param int $now Авторитетное время операции.
     * @return array Разрешённый интервал или ошибки.
     */
    private static function resolve_interval(array $input, int $userid, int $now): array {
        $user = core_user::get_user($userid, '*', MUST_EXIST);
        return local_time::resolve($input['interval'], date::get_user_timezone_object($user), $now);
    }

    /**
     * Оформляет полевые ошибки разрешения интервала.
     *
     * @param array $resolved Исход часов пользователя.
     * @return array Исход команды для показа формы.
     */
    private static function invalid_interval(array $resolved): array {
        return self::result('invalid_fields', ['errors' => $resolved['errors'], 'offsets' => $resolved['offsets']]);
    }

    /**
     * Находит физический резерв допущенной входящей цели.
     *
     * @param int $courseid Курс.
     * @param array|null $goal Точная входящая цель если она есть.
     * @return array|null Проверенный владелец резерва.
     */
    private static function reservation(int $courseid, ?array $goal): ?array {
        return $goal === null ? null : reader::reservation($courseid, $goal['cmid'], $goal['nodeid'], $goal['groupid']);
    }

    /**
     * Ограничивает текущий допуск целями, подходящими для ученического режима.
     *
     * @param array|null $state Состояние встречи.
     * @param int $userid Автор браузерного действия.
     * @return array|null Действие разрешено через одну или несколько целей.
     */
    private static function admission(?array $state, int $userid): ?array {
        $access = $state === null ? null : access::meeting($state, $userid);
        if ($access === null) {
            return null;
        }
        $access['goals'] = array_values(array_filter(
            $access['goals'],
            static fn(array $goal): bool => access::in_learner_mode($goal['cm'], $userid),
        ));
        return $access['goals'] ? $access : null;
    }

    /**
     * Читает квитанцию этого пользователя по поданному ключу операции.
     *
     * @param int $userid Автор операции.
     * @param string $key Проверенный ключ формы.
     * @return stdClass|null Квитанция успешной операции.
     */
    private static function receipt(int $userid, string $key): ?stdClass {
        global $DB;
        $receipt = $DB->get_record('smoothlingua_meetop', ['userid' => $userid, 'operationkey' => $key]);
        return $receipt === false ? null : $receipt;
    }

    /**
     * Проверяет принадлежность свежей квитанции уже захваченному курсу.
     *
     * @param stdClass $receipt Квитанция, полученная после отката.
     * @param int $courseid Ограждённый курс.
     * @return bool Квитанция принадлежит встрече этого курса.
     */
    private static function receipt_course(stdClass $receipt, int $courseid): bool {
        global $DB;
        return $DB->record_exists('smoothlingua_meet', ['id' => $receipt->meetingid, 'courseid' => $courseid]);
    }

    /**
     * Сохраняет успешный результат команды в той же транзакции.
     *
     * @param int $userid Автор операции.
     * @param array $input Нормализованная команда.
     * @param string $digest Отпечаток данных.
     * @param array $result Исход с сохранёнными предметными ID.
     * @param int $now Авторитетное время операции.
     */
    private static function record(int $userid, array $input, string $digest, array $result, int $now): void {
        global $DB;
        $DB->insert_record('smoothlingua_meetop', [
            'meetingid' => $result['meetingid'], 'userid' => $userid, 'operationkey' => $input['operationkey'],
            'action' => $input['action'], 'payloadhash' => $digest, 'outcome' => $result['outcome'],
            'goalid' => $result['goalid'], 'proposalid' => $result['proposalid'], 'cancelid' => $result['cancelid'], 'timecreated' => $now,
        ]);
    }

    /**
     * Возвращает актуальный снимок после фиксации, оставляя только допущенные цели.
     *
     * @param array $result Внутренний исход команды.
     * @param int $userid Автор операции.
     * @return array Безопасный ответ контроллеру.
     */
    private static function hydrate(array $result, int $userid): array {
        if ($result['meetingid'] === null) {
            return $result;
        }
        locks::primary();
        $now = di::get(clock::class)->time();
        $state = reader::state($result['meetingid'], $now);
        $access = self::admission($state, $userid);
        if ($access === null) {
            return self::result('access_denied');
        }
        $fields = array_fill_keys(['id', 'cmid', 'nodeid', 'assignmentid', 'state'], true);
        $admitted = array_column($access['goals'], null, 'goalid');
        $state['goals'] = array_values(array_map(
            static fn(array $goal): array => array_intersect_key($goal, $fields),
            array_filter($state['goals'], static fn(array $goal): bool => isset($admitted[$goal['id']])),
        ));
        $result['state'] = $state + ['canmutate' => $access['canmutate']];
        if ($result['conflictmeetingid'] !== null && self::admission(reader::state($result['conflictmeetingid'], $now), $userid) === null) {
            $result['conflictmeetingid'] = null;
        }
        return $result;
    }

    /**
     * Добавляет проверенную текущую версию к исходу.
     *
     * @param string $outcome Код исхода.
     * @param array $state Допущенная встреча.
     * @param array $fields Допустимые значения результата.
     * @return array Исход команды.
     */
    private static function current_result(string $outcome, array $state, array $fields = []): array {
        return self::result($outcome, $fields + ['meetingid' => $state['meetingid'], 'proposalid' => $state['proposalid']]);
    }

    /**
     * Формирует стабильный результат обработки.
     *
     * @param string $outcome Код исхода.
     * @param array $fields Допустимые значения конкретного результата.
     * @return array Исход команды.
     */
    private static function result(string $outcome, array $fields = []): array {
        return ['outcome' => $outcome] + $fields + [
            'meetingid' => null, 'goalid' => null, 'proposalid' => null, 'cancelid' => null,
            'replayed' => false, 'state' => null, 'conflictmeetingid' => null, 'errors' => [], 'offsets' => [],
        ];
    }
}
