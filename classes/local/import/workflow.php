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

declare(strict_types=1);

namespace mod_smoothlingua\local\import;

use core\lock\lock_config;
use mod_smoothlingua\local\content\multifill_preparation;
use stdClass;
use Throwable;

/**
 * Фиксирует переходы задания импорта и разрешённые продолжения его порций.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class workflow {
    /** @var array Поля курсора и начальные значения новой операции. */
    private const array CHECKPOINT = [
        'planscopeid' => null,
        'importlessonid' => null,
        'nodecontentid' => null,
        'dataid' => null,
        'assetid' => null,
        'assetstart' => null,
        'assetend' => null,
        'inputoffset' => 0,
        'outputoffset' => 0,
        'cursorstate' => null,
        'snapshotpieceid' => null,
    ];

    /** @var array Строковые и числовые поля диагностики карточки задания. */
    private const array DIAGNOSTIC_FIELDS = [
        'operation' => 'string',
        'entryname' => 'string',
        'pointer' => 'string',
        'field' => 'string',
        'subjectid' => 'int',
        'limit' => 'int',
        'actual' => 'int',
        'reason' => 'string',
        'firstindex' => 'int',
        'secondindex' => 'int',
        'nodesourceid' => 'sourceid',
        'bodyindex' => 'int',
        'byteoffset' => 'int',
        'line' => 'int',
        'column' => 'int',
    ];

    /** @var int Число попыток в одной серии. */
    private const int ATTEMPTS = 5;

    /** @var int Число аварийных прерываний на одной позиции. */
    private const int INTERRUPTION_LIMIT = 3;

    /** @var array Состояния, в которых Core может исполнить текущую порцию. */
    private const array RUNNABLE = ['queued', 'running', 'retrying'];

    /** @var int Максимальное ожидание чужой резервации или ресурса в секундах. */
    private const int RESERVATION_WAIT = 1800;

    /** @var int Максимальное ожидание штатного удаления скрытого элемента. */
    private const int NATIVE_DELETE_WAIT = 1800;

    /**
     * Проверяет системные возможности и возвращает условия владения заданием.
     *
     * @param int $userid Идентификатор пользователя.
     * @return array{}|array{userid:int} Условия доступа к заданиям.
     */
    public static function access_conditions(int $userid): array {
        if ($userid <= 0) {
            throw new \invalid_parameter_exception();
        }
        $context = \core\context\system::instance();
        require_capability('moodle/site:config', $context, $userid);
        require_capability('mod/smoothlingua:import', $context, $userid);
        return is_siteadmin($userid) ? [] : ['userid' => $userid];
    }

    /**
     * Выбирает доступные команды по текущему состоянию и намерению уборки.
     *
     * @param string $status Состояние задания.
     * @param string|null $terminaltarget Намерение завершения.
     * @return list<string> Допустимые команды.
     */
    public static function available_actions(string $status, ?string $terminaltarget): array {
        if ($status === 'cleanupblocked') {
            return ['cleanup'];
        }
        if ($terminaltarget === 'purged' || $status === 'purging') {
            return [];
        }
        return match ($status) {
            'queued', 'running', 'retrying', 'awaitingchoice' => ['pause'],
            'paused' => ['resume', 'cleanup'],
            'done', 'failed' => ['cleanup'],
            default => [],
        };
    }

    /**
     * Приостанавливает импорт, сохраняя исходный курсор.
     *
     * @param int $importid Идентификатор задания.
     * @param int $userid Идентификатор текущего пользователя.
     * @return string Исход команды accepted, stale или busy.
     */
    public static function pause(int $importid, int $userid): string {
        return self::control($importid, $userid, 'pause');
    }

    /**
     * Возвращает приостановленный импорт в очередь или к выбору.
     *
     * @param int $importid Идентификатор задания.
     * @param int $userid Идентификатор текущего пользователя.
     * @return string Исход команды accepted, stale или busy.
     */
    public static function resume(int $importid, int $userid): string {
        return self::control($importid, $userid, 'resume');
    }

    /**
     * Необратимо направляет задание к уборке рабочих данных и истории.
     *
     * @param int $importid Идентификатор задания.
     * @param int $userid Идентификатор текущего пользователя.
     * @return string Исход команды accepted, stale или busy.
     */
    public static function request_cleanup(int $importid, int $userid): string {
        return self::control($importid, $userid, 'cleanup');
    }

    /**
     * Проверяет текущего пользователя и применяет команду под блокировкой.
     *
     * @param int $importid Идентификатор задания.
     * @param int $userid Идентификатор текущего пользователя.
     * @param string $action Допустимое имя команды.
     * @return string Исход команды.
     */
    private static function control(int $importid, int $userid, string $action): string {
        global $DB, $USER;

        if ($importid <= 0 || $userid <= 0 || (int) $USER->id !== $userid || !isloggedin()) {
            throw new \invalid_parameter_exception();
        }
        $DB->mark_tables_for_primary('user');
        $actor = \core_user::get_user($userid, 'id, username, deleted, confirmed, suspended, auth', MUST_EXIST);
        \core_user::require_active_user($actor, true, true);
        $conditions = ['id' => $importid] + self::access_conditions($userid);
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lock = $factory->get_lock('job:' . $importid, 0, 15);
        if ($lock === false) {
            $DB->mark_tables_for_primary('smoothlingua_import');
            if (!$DB->record_exists('smoothlingua_import', $conditions)) {
                self::reject_control();
            }
            return 'busy';
        }
        try {
            $conditions = ['id' => $importid] + self::access_conditions($userid);
            $DB->mark_tables_for_primary(
                'smoothlingua_import', 'smoothlingua_imp_piece', 'smoothlingua_imp_lesson', 'smoothlingua_imp_scope',
            );
            $job = $DB->get_record('smoothlingua_import', $conditions);
            if ($job === false) {
                self::reject_control();
            }
            if (!in_array($action, self::available_actions($job->status, $job->terminaltarget), true)) {
                return 'stale';
            }
            self::apply_control($job, $action, time());
            return 'accepted';
        } finally {
            $lock->release();
        }
    }

    /** Сообщает об отсутствии доступа независимо от существования задания. */
    private static function reject_control(): never {
        throw new \moodle_exception('nopermissions', 'error', '', get_string('smoothlingua:import', 'mod_smoothlingua'));
    }

    /**
     * Фиксирует переход порции, состояние задания и новый Core task ID вместе.
     *
     * @param stdClass $job Актуальное задание под блокировкой.
     * @param string $action Проверенная команда.
     * @param int $now Время перехода.
     */
    private static function apply_control(stdClass $job, string $action, int $now): void {
        global $DB;

        $piece = self::owned_piece($job);
        $transaction = $DB->start_delegated_transaction();
        try {
            match ($action) {
                'pause' => self::pause_locked($job, $piece, $now),
                'resume' => self::resume_locked($job, $piece, $now),
                'cleanup' => self::request_cleanup_locked($job, $piece, $now),
            };
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Снимает разрешение исполнителя и при необходимости обновляет версию формы.
     *
     * @param stdClass $job Актуальное задание под блокировкой.
     * @param stdClass|null $piece Активная порция того же задания.
     * @param int $now Время приостановки.
     */
    private static function pause_locked(stdClass $job, ?stdClass $piece, int $now): void {
        global $DB;

        if ($piece !== null) {
            $DB->set_field('smoothlingua_imp_piece', 'taskid', null, ['id' => $piece->id, 'importid' => $job->id]);
        }
        $choice = $job->status === 'awaitingchoice'
            ? ['choiceversion' => (int) $job->choiceversion + 1, 'lastchoice' => null]
            : [];
        $DB->update_record('smoothlingua_import', $choice + [
            'id' => $job->id, 'status' => 'paused', 'nextcheck' => null, 'timemodified' => $now,
        ]);
    }

    /**
     * Возобновляет выбор или точную незавершённую порцию под тем же владельцем.
     *
     * @param stdClass $job Приостановленное задание под блокировкой.
     * @param stdClass|null $piece Активная порция того же задания.
     * @param int $now Время возобновления.
     */
    private static function resume_locked(stdClass $job, ?stdClass $piece, int $now): void {
        global $DB;

        if ($job->activepieceid === null && $job->phase === 'planning' && $job->terminaltarget === null
                && in_array($job->pendingaction, ['course', 'root', 'scope'], true)
                && ($job->pendingaction !== 'scope' || $DB->record_exists('smoothlingua_imp_scope', [
                    'id' => $job->choicescopeid, 'importid' => $job->id,
                ]))) {
            $DB->update_record('smoothlingua_import', [
                'id' => $job->id, 'status' => 'awaitingchoice', 'nextcheck' => null, 'timemodified' => $now,
            ]);
            return;
        }
        if ($piece === null || !self::valid_checkpoint($job, $piece)) {
            self::restart_cleanup($job, $piece, 'importworkspacemissing', ['operation' => $piece->phase ?? null], $now);
            return;
        }
        self::requeue_checkpoint($job, $piece, $now);
    }

    /**
     * Сохраняет подтверждённое намерение и выбирает безопасную исходную точку уборки.
     *
     * @param stdClass $job Актуальное задание под блокировкой.
     * @param stdClass|null $piece Активная порция того же задания.
     * @param int $now Время подтверждения.
     */
    private static function request_cleanup_locked(stdClass $job, ?stdClass $piece, int $now): void {
        global $DB;

        if ($job->activepieceid === null && $job->pendingaction === null && $job->choicescopeid === null
                && (int) $job->timecleaned > 0 && (int) $job->timefinished > 0
                && (self::terminal($job) || ($job->status === 'cleanupblocked' && $job->terminaltarget === 'purged'))) {
            self::finish_job($job, 'purged', $now);
            return;
        }
        if ($job->phase !== 'cleaning' || $piece === null || !self::valid_checkpoint($job, $piece)) {
            self::restart_cleanup($job, $piece, null, [], $now, 'purged');
            return;
        }

        $DB->update_record('smoothlingua_import', [
            'id' => $job->id, 'terminaltarget' => 'purged', 'pendingaction' => null, 'choicescopeid' => null,
            'lastchoice' => null, 'nextcheck' => $job->nextcheck ?? $now, 'timemodified' => $now,
        ]);
        $job->terminaltarget = 'purged';
        if ($job->status === 'paused' || $job->status === 'cleanupblocked') {
            self::requeue_checkpoint($job, $piece, $now);
        }
    }

    /**
     * Возвращает исполнителя на сохранённую позицию и учитывает прерывание до паузы.
     *
     * @param stdClass $job Задание под блокировкой.
     * @param stdClass $piece Проверенная порция.
     * @param int $now Время постановки.
     */
    private static function requeue_checkpoint(stdClass $job, stdClass $piece, int $now): void {
        global $DB;

        $retry = $job->status === 'cleanupblocked';
        $failures = $retry ? 0 : (int) $piece->failures;
        $interruptions = $retry ? 0 : (int) $piece->interruptions + (int) ((int) $piece->operationstarted === 1);
        $remaining = self::ATTEMPTS - $failures;
        $code = self::retry_limit($interruptions, $remaining);
        $changes = ['failures' => $failures, 'interruptions' => $interruptions, 'operationstarted' => 0];
        if ($code !== null) {
            $DB->update_record('smoothlingua_imp_piece', ['id' => $piece->id] + $changes);
            $params = self::piece_diagnostic($job, $piece, 'resume');
            if ($job->phase === 'cleaning') {
                self::block_cleanup($job, $piece, $code, $params, $now);
            } else {
                self::restart_cleanup($job, $piece, $code, $params, $now);
            }
            return;
        }
        $waitsince = $retry || $piece->reservationwaitsince === null ? null
            : (int) $piece->reservationwaitsince + max(0, $now - (int) $job->timemodified);
        $taskid = queue::enqueue((int) $piece->id, 0, $remaining);
        $DB->update_record('smoothlingua_imp_piece', $changes + [
            'id' => $piece->id, 'status' => 'queued', 'taskid' => $taskid, 'timemodified' => $now,
            'reservationwaitsince' => $waitsince, 'budgetdeferrals' => $retry ? 0 : $piece->budgetdeferrals,
        ]);
        $DB->update_record('smoothlingua_import', [
            'id' => $job->id, 'status' => 'queued', 'nextcheck' => $now + 10, 'timemodified' => $now,
        ]);
    }

    /**
     * Читает связанный указателем курсор только в пределах исходного задания.
     *
     * @param stdClass $job Задание под блокировкой.
     * @return stdClass|null Своя порция, если она доступна.
     */
    public static function owned_piece(stdClass $job): ?stdClass {
        global $DB;

        if ($job->activepieceid === null) {
            return null;
        }
        return $DB->get_record('smoothlingua_imp_piece', ['id' => $job->activepieceid, 'importid' => $job->id]) ?: null;
    }

    /**
     * Проверяет связь этапа задания с разрешённым незавершённым курсором.
     *
     * @param stdClass $job Задание под блокировкой.
     * @param stdClass $piece Порция, связанная указателем задания.
     * @return bool Можно ли сохранить исходную позицию.
     */
    public static function valid_checkpoint(stdClass $job, stdClass $piece): bool {
        global $DB;

        $validstates = $job->status === 'cleanupblocked' ? ['failed'] : self::RUNNABLE;
        if ((int) $job->activepieceid !== (int) $piece->id || (int) $piece->importid !== (int) $job->id
                || !in_array($piece->status, $validstates, true) || self::job_phase($piece->phase) !== $job->phase) {
            return false;
        }
        if ($job->phase === 'cleaning') {
            if (!in_array($job->terminaltarget, ['done', 'failed', 'purged'], true)
                    || ($piece->phase === 'finish' && (int) $job->timecleaned <= 0)) {
                return false;
            }
        } else if ($job->terminaltarget !== null) {
            return false;
        }
        if ($piece->importlessonid !== null && !$DB->record_exists('smoothlingua_imp_lesson', [
                'id' => $piece->importlessonid, 'importid' => $job->id,
        ])) {
            return false;
        }
        if ($piece->planscopeid !== null && !$DB->record_exists('smoothlingua_imp_scope', [
                'id' => $piece->planscopeid, 'importid' => $job->id,
        ])) {
            return false;
        }
        return (int) $piece->inputoffset >= 0 && (int) $piece->outputoffset >= 0;
    }

    /**
     * Снимает повреждённый указатель и запускает проверяемую уборку.
     *
     * @param stdClass $job Активное задание под блокировкой.
     * @param stdClass|null $piece Собственная порция с повреждённой контрольной точкой.
     */
    public static function recover_invalid_checkpoint(stdClass $job, ?stdClass $piece): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            self::restart_cleanup($job, $piece, 'importworkspacemissing', [
                'operation' => $piece->phase ?? null,
            ], time());
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Проверяет квитанцию копирования ZIP под блокировкой задания.
     *
     * @param int $importid Задание, которому принадлежит первая порция.
     * @param stdClass|null $piece Допущенная активная порция или NULL при ожидании выбора.
     * @return string|null Диагностика неподтверждённой квитанции.
     */
    public static function import_format_issue(int $importid, ?stdClass $piece): ?string {
        global $DB;

        $first = $DB->get_record(
            'smoothlingua_imp_piece',
            ['importid' => $importid, 'sortindex' => 1],
            'id, phase, status, cursorstate',
        );
        if ($first === false || $first->phase !== 'copyzip') {
            return 'importworkspacemissing';
        }
        $activefirst = $piece !== null && (int) $first->id === (int) $piece->id;
        $allowedstatus = $activefirst ? ['queued', 'running', 'retrying'] : ['done'];
        if (!in_array($first->status, $allowedstatus, true)) {
            return 'importworkspacemissing';
        }
        if ($piece !== null && $piece->phase === 'copyzip' && $piece->cursorstate !== $first->cursorstate) {
            return 'importworkspacemissing';
        }
        return $first->cursorstate === multifill_preparation::IMPORT_CURSOR ? null : 'importworkspacemissing';
    }

    /**
     * Закрывает задание без активной порции перед записью выбора под job lock.
     *
     * @param stdClass $job Задание с подтверждённым ожиданием выбора.
     * @return bool Задание переведено к уборке из-за формата импорта.
     */
    public static function reject_waiting_choice_format(stdClass $job): bool {
        $issue = self::import_format_issue((int) $job->id, null);
        if ($issue === null) {
            return false;
        }
        self::cancel_locked($job, $issue, ['operation' => 'copyzip', 'reason' => 'importformat']);
        return true;
    }

    /**
     * Подтверждает результат порции и продолжение одним коммитом.
     *
     * Вызывающий удерживает job lock и проверяет taskid. DML самой операции при
     * необходимости находится во внешней транзакции вызывающего.
     *
     * @param int $pieceid Активная порция.
     * @param string|null $nextphase Следующая операция либо остановка на выборе или в finish.
     * @param array $checkpoint Подтверждённые поля курсора из результата порции.
     */
    public static function advance(int $pieceid, ?string $nextphase, array $checkpoint): void {
        global $DB;

        $active = self::active_piece($pieceid);
        if ($active === null) {
            return;
        }
        [$job, $piece] = $active;
        if (($checkpoint['status'] ?? null) === 'deferred') {
            throw new \coding_exception('Deferred import steps must keep their input checkpoint');
        }

        $now = time();
        $position = self::checkpoint($piece, $checkpoint);
        $transaction = $DB->start_delegated_transaction();
        try {
            self::close_piece($pieceid, 'done', $now, $position);
            if ($nextphase === null) {
                self::confirm_stop($job, $piece, $now);
            } else {
                self::continue_job($job, $piece, $nextphase, $position, $now);
            }
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Учитывает незавершённый вход и проверяет допуск к повтору под job lock.
     *
     * @param stdClass $job Задание с проверенной активной порцией.
     * @param stdClass $piece Порция, разрешённая активным указателем.
     * @param stdClass|null $task Точная запись разрешённого исполнителя в очереди.
     * @return int Оставшиеся попытки либо 0, если отказ уже зафиксирован.
     */
    public static function reconcile_retry(stdClass $job, stdClass $piece, ?stdClass $task): int {
        global $DB;

        $remaining = self::remaining_attempts($piece, $task);
        $interrupted = (int) $piece->operationstarted === 1;
        $interruptions = (int) $piece->interruptions + (int) $interrupted;
        $code = self::retry_limit($interruptions, $remaining);
        if (!$interrupted && $code === null) {
            return $remaining;
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            if ($interrupted) {
                $DB->update_record('smoothlingua_imp_piece', [
                    'id' => $piece->id, 'operationstarted' => 0, 'interruptions' => $interruptions,
                ]);
            }
            if ($code !== null) {
                self::fail((int) $piece->id, $code, self::piece_diagnostic($job, $piece));
            }
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
        return $code === null ? $remaining : 0;
    }

    /**
     * Сохраняет оба предела при замене исполнителя.
     *
     * @param stdClass $piece Активная порция.
     * @param stdClass|null $task Запись разрешённой задачи, если она существует.
     * @return int Лимит аварийных попыток с учётом остатка в Core.
     */
    private static function remaining_attempts(stdClass $piece, ?stdClass $task): int {
        return min(self::ATTEMPTS - (int) $piece->failures, (int) ($task->attemptsavailable ?? self::ATTEMPTS));
    }

    /**
     * Прерывания одной позиции определяют диагноз при достижении обоих пределов.
     *
     * @param int $interruptions Учтённые жёсткие прерывания.
     * @param int $remaining Сохранившийся предел аварийных попыток.
     * @return string|null Диагноз или допуск к повтору.
     */
    private static function retry_limit(int $interruptions, int $remaining): ?string {
        return match (true) {
            $interruptions >= self::INTERRUPTION_LIMIT => 'operationinterrupted',
            $remaining <= 0 => 'importretryexhausted',
            default => null,
        };
    }

    /**
     * Переносит ту же порцию без подтверждения нового результата.
     *
     * Вызывающий удерживает job lock и проверяет taskid.
     *
     * @param int $pieceid Активная порция.
     * @param string $reason Причина lock, reservation или budget.
     * @param int $nextruntime Unix-время запуска замещающей задачи.
     */
    public static function defer(int $pieceid, string $reason, int $nextruntime): void {
        global $DB;

        $active = self::active_piece($pieceid);
        if ($active === null) {
            return;
        }
        [$job, $piece] = $active;
        $remaining = self::remaining_attempts($piece, queue::find($pieceid, (int) $piece->taskid));
        $now = time();
        $changes = self::deferral_changes($piece, $reason, $now);
        $code = self::retry_limit((int) $piece->interruptions, $remaining)
            ?? self::deferral_limit($piece, $reason, $changes['reservationwaitsince'], $now);
        $params = self::piece_diagnostic($job, $piece, $reason);
        if ($code !== null) {
            self::fail($pieceid, $code, $params);
            return;
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            self::reschedule($job, $piece, 'importdefer_' . $reason, $params, $nextruntime, $changes, $now, $remaining);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Записывает отказ порции и переводит задание к уборке.
     *
     * Неустранимый отказ уборки сохраняет курсор для явного повтора.
     * Вызывающий удерживает job lock.
     *
     * @param int $pieceid Активная порция.
     * @param string $code Локализуемый код ошибки.
     * @param array $params Безопасные параметры по контракту диагностики.
     */
    public static function fail(int $pieceid, string $code, array $params): void {
        global $DB;

        $active = self::active_piece($pieceid);
        if ($active === null) {
            return;
        }
        [$job, $piece] = $active;
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        try {
            if ($job->phase !== 'cleaning') {
                self::restart_cleanup($job, $piece, $code, $params, $now);
            } else if (self::can_fail_after_cleanup($job, $piece, $code)) {
                self::close_piece($pieceid, 'failed', $now, self::diagnostic_fields($code, $params));
                self::finish_job($job, 'failed', $now, self::first_failure($job, $code, $params));
            } else {
                self::block_cleanup($job, $piece, $code, $params, $now);
            }
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Запрещает дальнейшую публикацию задания перед обезличиванием.
     *
     * Вызывающий удерживает job lock и общую транзакцию Privacy API.
     *
     * @param int $importid Идентификатор задания.
     * @param int $userid Подтверждённый владелец задания.
     */
    public static function cancel_for_privacy_fenced(int $importid, int $userid): void {
        global $DB;

        $DB->mark_tables_for_primary(
            'smoothlingua_import', 'smoothlingua_imp_piece', 'smoothlingua_imp_lesson', 'smoothlingua_imp_scope',
        );
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid, 'userid' => $userid]);
        if ($job !== false && !self::terminal($job)) {
            self::cancel_locked($job, 'importactorunavailable', []);
        }
    }

    /**
     * Отменяет живые задания удалённого курса ограниченными выборками.
     *
     * Обработчик события вызывает метод без course и lesson locks.
     *
     * @param int $courseid Идентификатор удалённого курса.
     * @throws \moodle_exception Если одно из заданий занято.
     */
    public static function cancel_for_deleted_course(int $courseid): void {
        global $DB;

        if ($courseid <= 0) {
            return;
        }
        $DB->mark_tables_for_primary('smoothlingua_import');
        $afterid = 0;
        $busy = false;
        do {
            $jobs = $DB->get_records_select(
                'smoothlingua_import',
                'courseid = :courseid AND id > :afterid AND status NOT IN (:done, :failed)',
                ['courseid' => $courseid, 'afterid' => $afterid, 'done' => 'done', 'failed' => 'failed'],
                'id ASC',
                'id',
                0,
                32,
            );
            foreach ($jobs as $job) {
                $afterid = (int) $job->id;
                if (!self::cancel_job($afterid, $courseid, 'coursetargetchanged', ['subjectid' => $courseid])) {
                    $busy = true;
                }
            }
        } while (count($jobs) === 32);
        if ($busy) {
            throw new \moodle_exception('importdefer_lock', 'mod_smoothlingua');
        }
    }

    /**
     * Отменяет одно задание после подтверждения удаления его курса.
     *
     * Восстановитель удерживает job lock. Связь с курсом сохраняется для уборки.
     * @param int $importid Идентификатор задания.
     * @param int $courseid Идентификатор курса из выборки восстановителя.
     */
    public static function cancel_deleted_course_job(int $importid, int $courseid): void {
        global $DB;

        if ($courseid <= 0) {
            return;
        }
        $DB->mark_tables_for_primary(
            'course', 'smoothlingua_import', 'smoothlingua_imp_piece', 'smoothlingua_imp_lesson', 'smoothlingua_imp_scope',
        );
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid, 'courseid' => $courseid]);
        if ($job === false || self::terminal($job)) {
            return;
        }
        if ($DB->record_exists('course', ['id' => $courseid])) {
            return;
        }

        self::cancel_locked($job, 'coursetargetchanged', ['subjectid' => $courseid]);
    }

    /**
     * Читает действующую связь задания и порции под job lock.
     *
     * @param int $pieceid Идентификатор порции.
     * @return array{stdClass,stdClass}|null Задание и порция либо отсутствие работы.
     */
    private static function active_piece(int $pieceid): ?array {
        global $DB;

        $DB->mark_tables_for_primary('smoothlingua_imp_piece', 'smoothlingua_import');
        $piece = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid]);
        if ($piece === false || self::terminal($piece)) {
            return null;
        }
        $job = $DB->get_record('smoothlingua_import', ['id' => $piece->importid]);
        if ($job === false || !in_array($job->status, self::RUNNABLE, true) || (int) $job->activepieceid !== $pieceid) {
            return null;
        }
        return [$job, $piece];
    }

    /**
     * Проверяет терминальное состояние строки журнала.
     *
     * @param stdClass $record Задание или порция.
     * @return bool Завершена ли работа.
     */
    private static function terminal(stdClass $record): bool {
        return $record->status === 'done' || $record->status === 'failed';
    }

    /**
     * Нормализует поля позиции, сохраняя различие явного NULL и отсутствующего поля.
     *
     * @param stdClass $piece Строка порции.
     * @param array $checkpoint Изменения позиции от исполнителя.
     * @return array Поля курсора для DML.
     */
    private static function checkpoint(stdClass $piece, array $checkpoint = []): array {
        $position = self::CHECKPOINT;
        foreach ($position as $field => $default) {
            $value = array_key_exists($field, $checkpoint) ? $checkpoint[$field] : $piece->$field;
            if ($value !== null && $field !== 'cursorstate') {
                $value = (int) $value;
            }
            $position[$field] = $value ?? $default;
        }
        return $position;
    }

    /**
     * Подтверждает остановку для выбора пользователя или итог уборки.
     *
     * @param stdClass $job Задание под job lock.
     * @param stdClass $piece Подтверждённая порция.
     * @param int $now Время подтверждения.
     */
    private static function confirm_stop(stdClass $job, stdClass $piece, int $now): void {
        global $DB;

        if ($piece->phase === 'finish' && $job->phase === 'cleaning'
                && in_array($job->terminaltarget, ['done', 'failed', 'purged'], true)) {
            self::finish_job($job, $job->terminaltarget, $now);
            return;
        }
        if ($job->terminaltarget !== null || !in_array($job->pendingaction, ['course', 'root', 'scope'], true)
                || ($job->pendingaction === 'scope' && (int) $job->choicescopeid <= 0)) {
            throw new \coding_exception('Import step has no continuation or valid choice');
        }

        $DB->update_record('smoothlingua_import', [
            'id' => $job->id,
            'phase' => 'planning',
            'status' => 'awaitingchoice',
            'activepieceid' => null,
            'nextcheck' => null,
            'choiceversion' => (int) $job->choiceversion + 1,
            'lastchoice' => null,
            'timemodified' => $now,
        ]);
        notice::record((int) $job->id, 'needschoice', (int) $piece->id, $now);
    }

    /**
     * Публикует следующее разрешённое поручение и сводное состояние задания.
     *
     * @param stdClass $job Задание под job lock.
     * @param stdClass $piece Подтверждённая порция.
     * @param string $nextphase Следующая операция.
     * @param array $position Подтверждённый курсор предыдущей порции.
     * @param int $now Время подтверждения.
     */
    private static function continue_job(
        stdClass $job,
        stdClass $piece,
        string $nextphase,
        array $position,
        int $now,
    ): void {
        global $DB;

        $phase = self::job_phase($nextphase) ?? throw new \coding_exception('Unknown import operation');
        if ($job->phase === 'cleaning' && $phase !== 'cleaning') {
            throw new \coding_exception('Import cleanup cannot return to publication');
        }

        $changes = [];
        if ($job->phase !== 'cleaning') {
            $changes = ['errorcode' => null, 'errorparams' => null, 'errormessage' => null];
            if ($phase === 'cleaning') {
                $changes['terminaltarget'] = 'done';
                $position = self::CHECKPOINT;
            }
        }
        if ($piece->phase === 'cleanzip' && $nextphase === 'finish') {
            $changes['timecleaned'] = $job->timecleaned ?? $now;
        }
        $position = self::continuation_checkpoint($piece, $nextphase, $position);
        $nextid = self::queue_piece((int) $job->id, $nextphase, $position, $now);
        $DB->update_record('smoothlingua_import', $changes + [
            'id' => $job->id,
            'phase' => $phase,
            'status' => 'queued',
            'activepieceid' => $nextid,
            'nextcheck' => $now + 10,
            'timemodified' => $now,
        ]);
    }

    /**
     * Выбирает общий этап по конкретной операции порции.
     *
     * @param string $operation Операция из исполняемого плана.
     * @return string|null Этап задания либо неизвестная операция.
     */
    private static function job_phase(string $operation): ?string {
        return match ($operation) {
            'copyzip', 'zipindex', 'extractmanifest', 'buildplan', 'manifest' => 'checking',
            'coursechoice', 'classify', 'scopetitles', 'createcourse', 'scopechoice' => 'planning',
            'extractlesson', 'lessonindex', 'lessonvalidate', 'lessonbegin',
                'lessonemit', 'decodeasset', 'storeasset', 'lessonready' => 'preparing',
            'coursepreflight', 'placescope', 'stagecm', 'copyasset', 'switchlesson', 'orderscope' => 'publishing',
            'cleantree', 'cleanstagecm', 'cleanreserve', 'cleanasset', 'cleanspool', 'cleanzip', 'finish' => 'cleaning',
            default => null,
        };
    }

    /**
     * Формирует вход новой порции при смене ресурса или переходе к вложенному файлу.
     *
     * @param stdClass $piece Подтверждённая порция.
     * @param string $nextphase Следующая операция.
     * @param array $position Подтверждённые поля позиции.
     * @return array Начальная позиция новой порции.
     */
    private static function continuation_checkpoint(stdClass $piece, string $nextphase, array $position): array {
        $newresource = match ([$piece->phase, $nextphase]) {
            ['copyzip', 'zipindex'],
            ['zipindex', 'extractmanifest'],
            ['buildplan', 'manifest'],
            ['classify', 'scopetitles'],
            ['classify', 'extractlesson'],
            ['extractlesson', 'lessonindex'],
            ['lessonindex', 'lessonvalidate'] => true,
            default => false,
        };
        if ($newresource) {
            return [
                'planscopeid' => $position['planscopeid'],
                'importlessonid' => $position['importlessonid'],
            ] + self::CHECKPOINT;
        }
        if ($piece->phase === 'lessonemit' && $nextphase === 'decodeasset') {
            foreach (['importlessonid', 'assetid', 'nodecontentid', 'dataid'] as $field) {
                if ($position[$field] <= 0) {
                    throw new \moodle_exception('importworkspacemissing', 'mod_smoothlingua');
                }
            }
            if ($position['assetstart'] === null || $position['assetend'] === null
                    || $position['assetstart'] < 0 || $position['assetend'] <= $position['assetstart']) {
                throw new \moodle_exception('importworkspacemissing', 'mod_smoothlingua');
            }
            $position['inputoffset'] = $position['assetstart'] + 1;
            $position['outputoffset'] = 0;
            $position['cursorstate'] = null;
            $position['snapshotpieceid'] = null;
        }
        if ($piece->phase === 'storeasset' && $nextphase === 'lessonemit') {
            return self::emit_checkpoint($piece, $position);
        }
        return $position;
    }

    /**
     * Восстанавливает позицию чтения JSON из подтверждённой файловой развилки.
     *
     * @param stdClass $piece Порция сохранения медиа.
     * @param array $position Позиция с идентификаторами медиа и урока.
     * @return array Подтверждённая позиция порции lessonemit.
     */
    private static function emit_checkpoint(stdClass $piece, array $position): array {
        global $DB;

        // Сохранённые в storeasset входные идентификаторы относятся к проверенному файлу.
        $lessonid = (int) $piece->importlessonid;
        $assetid = (int) $piece->assetid;
        $emit = $DB->get_record('smoothlingua_imp_piece', [
            'importid' => $piece->importid,
            'importlessonid' => $lessonid,
            'phase' => 'lessonemit',
            'assetid' => $assetid,
            'status' => 'done',
        ]);
        if ($lessonid <= 0 || $assetid <= 0 || $emit === false || $emit->snapshotpieceid === null
                || (int) $emit->sortindex >= (int) $piece->sortindex || $emit->assetstart === null || $emit->assetend === null
                || (int) $emit->dataid !== (int) $position['dataid']
                || (int) $emit->nodecontentid !== (int) $position['nodecontentid']) {
            throw new \moodle_exception('importworkspacemissing', 'mod_smoothlingua');
        }
        return self::checkpoint($emit);
    }

    /**
     * Вставляет новую порцию и сохраняет разрешённый Core task ID.
     *
     * @param int $importid Задание под job lock.
     * @param string $phase Операция порции.
     * @param array $position Входная позиция.
     * @param int $now Время постановки.
     * @return int Идентификатор новой порции.
     */
    private static function queue_piece(int $importid, string $phase, array $position, int $now): int {
        global $DB;

        $lastindex = $DB->get_field_sql(
            'SELECT MAX(sortindex) FROM {smoothlingua_imp_piece} WHERE importid = :importid',
            ['importid' => $importid],
        );
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', $position + [
            'importid' => $importid,
            'sortindex' => (int) $lastindex + 1,
            'phase' => $phase,
            'status' => 'queued',
            'timemodified' => $now,
        ]);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', queue::enqueue($pieceid), ['id' => $pieceid]);
        return $pieceid;
    }

    /**
     * Закрывает порцию и снимает разрешение её исполнителя.
     *
     * @param int $pieceid Идентификатор порции.
     * @param string $status Состояние done или failed.
     * @param int $now Время подтверждения.
     * @param array $changes Подтверждённая позиция или диагностические поля.
     */
    private static function close_piece(int $pieceid, string $status, int $now, array $changes): void {
        global $DB;

        $DB->update_record('smoothlingua_imp_piece', $changes + [
            'id' => $pieceid,
            'status' => $status,
            'taskid' => null,
            'operationstarted' => 0,
            'timemodified' => $now,
            'errorcode' => null,
            'errorparams' => null,
        ]);
    }

    /**
     * Закрывает собственную порцию и начинает новую проверяемую уборку.
     *
     * @param stdClass $job Задание под job lock.
     * @param stdClass|null $piece Порция того же задания.
     * @param string|null $code Код отказа либо отсутствие нового отказа.
     * @param array $params Безопасные диагностические параметры.
     * @param int $now Время перехода.
     * @param string|null $target Явное намерение либо автоматический переход к уборке.
     */
    private static function restart_cleanup(
        stdClass $job,
        ?stdClass $piece,
        ?string $code,
        array $params,
        int $now,
        ?string $target = null,
    ): void {
        global $DB;

        if ($piece !== null && !self::terminal($piece)) {
            $diagnostic = $code === null ? [] : self::diagnostic_fields($code, $params);
            self::close_piece((int) $piece->id, 'failed', $now, $diagnostic);
        } else if ($piece !== null && $piece->taskid !== null) {
            $DB->set_field('smoothlingua_imp_piece', 'taskid', null, ['id' => $piece->id, 'importid' => $job->id]);
        }
        $nextid = self::queue_piece((int) $job->id, 'cleantree', self::CHECKPOINT, $now);
        $diagnostic = $code === null ? [] : self::first_failure($job, $code, $params);
        $DB->update_record('smoothlingua_import', $diagnostic + [
            'id' => $job->id,
            'terminaltarget' => $target ?? ($job->terminaltarget === 'purged' ? 'purged' : 'failed'),
            'phase' => 'cleaning',
            'status' => 'queued',
            'activepieceid' => $nextid,
            'pendingaction' => null,
            'choicescopeid' => null,
            'lastchoice' => null,
            'timecleaned' => null,
            'timefinished' => null,
            'nextcheck' => $now + 10,
            'timemodified' => $now,
        ]);
    }

    /**
     * Оставляет порцию уборки с точным диагнозом для явного повтора.
     *
     * @param stdClass $job Задание под блокировкой.
     * @param stdClass $piece Порция, которая не смогла подтвердить уборку.
     * @param string $code Код ошибки.
     * @param array $params Безопасные диагностические параметры.
     * @param int $now Время остановки.
     */
    private static function block_cleanup(stdClass $job, stdClass $piece, string $code, array $params, int $now): void {
        global $DB;

        self::close_piece((int) $piece->id, 'failed', $now, self::diagnostic_fields($code, $params));
        $DB->update_record('smoothlingua_import', [
            'id' => $job->id, 'status' => 'cleanupblocked', 'nextcheck' => null, 'timemodified' => $now,
        ]);
        match ($job->terminaltarget) {
            'failed' => notice::record((int) $job->id, 'failed', 0, $now),
            'done' => notice::record((int) $job->id, 'blockedcleanup', (int) $piece->id, $now),
            'purged' => notice::record((int) $job->id, 'blockedpurge', 0, $now),
        };
    }

    /**
     * Останавливает удаление истории, сохраняя подтверждение уборки рабочих данных.
     *
     * @param int $importid Задание в фазе удаления истории под job lock.
     * @param string $code Код ошибки удаления истории.
     */
    public static function block_purge(int $importid, string $code): void {
        global $DB;

        $now = time();
        $transaction = $DB->start_delegated_transaction();
        try {
            $DB->update_record('smoothlingua_import', self::job_diagnostic($code, ['subjectid' => $importid]) + [
                'id' => $importid, 'status' => 'cleanupblocked', 'nextcheck' => null, 'timemodified' => $now,
            ]);
            notice::record($importid, 'blockedpurge', 0, $now);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Сохраняет подтверждённый итог работы.
     *
     * @param stdClass $job Задание под job lock.
     * @param string $target Намерение done, failed или purged.
     * @param int $now Время окончательного подтверждения.
     * @param array $diagnostic Диагностика результата при первом отказе.
     */
    private static function finish_job(stdClass $job, string $target, int $now, array $diagnostic = []): void {
        global $DB;

        if ((int) $job->timecleaned <= 0) {
            throw new \coding_exception('Import cleanup was not confirmed');
        }
        $DB->update_record('smoothlingua_import', $diagnostic + [
            'id' => $job->id,
            'phase' => 'cleaning',
            'terminaltarget' => $target,
            'status' => $target === 'purged' ? 'purging' : $target,
            'activepieceid' => null,
            'pendingaction' => null,
            'choicescopeid' => null,
            'lastchoice' => null,
            'nextcheck' => $target === 'purged' ? $now : null,
            'timefinished' => $job->timefinished ?? $now,
            'timemodified' => $now,
        ]);
        if ($target !== 'purged') {
            notice::record((int) $job->id, $target === 'done' ? 'complete' : 'failed', 0, $now);
        }
    }

    /**
     * Отличает постоянный отказ финального шага от повторяемой ошибки уборки.
     *
     * @param stdClass $job Задание под job lock.
     * @param stdClass $piece Активная порция.
     * @param string $code Код отказа.
     * @return bool Подтверждена ли уборка перед окончательным отказом.
     */
    private static function can_fail_after_cleanup(stdClass $job, stdClass $piece, string $code): bool {
        return $job->terminaltarget === 'done' && $piece->phase === 'finish' && (int) $job->timecleaned > 0
            && !in_array($code, ['importretryexhausted', 'operationinterrupted', 'importprofilelimit'], true);
    }

    /**
     * Обновляет только счётчики штатной отсрочки.
     *
     * @param stdClass $piece Активная порция.
     * @param string $reason Причина переноса.
     * @param int $now Время проверки.
     * @return array{budgetdeferrals:int,reservationwaitsince:?int} Новые счётчики.
     */
    private static function deferral_changes(stdClass $piece, string $reason, int $now): array {
        if (!in_array($reason, ['lock', 'reservation', 'budget', 'nativedelete'], true)) {
            throw new \coding_exception('Unknown import deferral reason');
        }
        $waitsince = $piece->reservationwaitsince === null ? null : (int) $piece->reservationwaitsince;
        return [
            'budgetdeferrals' => $reason === 'budget' ? 1 : (int) $piece->budgetdeferrals,
            'reservationwaitsince' => $reason !== 'budget' ? ($waitsince ?? $now) : $waitsince,
        ];
    }

    /**
     * Применяет предел свежего процесса и максимального ожидания резервации.
     *
     * @param stdClass $piece Активная порция.
     * @param string $reason Причина переноса.
     * @param int|null $waitsince Время начала ожидания резервации.
     * @param int $now Время проверки.
     * @return string|null Код достигнутого предела.
     */
    private static function deferral_limit(stdClass $piece, string $reason, ?int $waitsince, int $now): ?string {
        if ($reason === 'budget' && (int) $piece->budgetdeferrals >= 1) {
            return 'importprofilelimit';
        }
        if ($waitsince !== null && $reason === 'nativedelete' && $now - $waitsince >= self::NATIVE_DELETE_WAIT) {
            return 'importnativedeletetimeout';
        }
        if ($waitsince !== null && $now - $waitsince >= self::RESERVATION_WAIT) {
            return match ($reason) {
                'reservation' => 'reservationconflict',
                'lock' => 'importdefer_lock',
                default => null,
            };
        }
        return null;
    }

    /**
     * Выдаёт новый Core task ID для того же входного курсора.
     *
     * @param stdClass $job Задание под job lock.
     * @param stdClass $piece Активная порция.
     * @param string $code Код причины продолжения.
     * @param array $params Безопасные диагностические параметры.
     * @param int $nextruntime Время запуска.
     * @param array $changes Обновляемые счётчики порции.
     * @param int $now Время записи.
     * @param int $remaining Оставшиеся аварийные попытки.
     */
    private static function reschedule(
        stdClass $job,
        stdClass $piece,
        string $code,
        array $params,
        int $nextruntime,
        array $changes,
        int $now,
        int $remaining,
    ): void {
        global $DB;

        $taskid = queue::enqueue((int) $piece->id, $nextruntime, $remaining);
        $DB->update_record('smoothlingua_imp_piece', $changes + self::diagnostic_fields($code, $params) + [
            'id' => $piece->id,
            'status' => 'retrying',
            'taskid' => $taskid,
            'operationstarted' => 0,
            'timemodified' => $now,
        ]);
        $diagnostic = $job->phase === 'cleaning' ? [] : self::job_diagnostic($code, $params);
        $DB->update_record('smoothlingua_import', $diagnostic + [
            'id' => $job->id,
            'status' => 'retrying',
            'nextcheck' => $nextruntime,
            'timemodified' => $now,
        ]);
    }

    /**
     * Находит операцию и связанный файл или объект курса для диагностики.
     *
     * @param stdClass $job Задание под job lock.
     * @param stdClass $piece Активная порция.
     * @param string|null $reason Причина команды или отсрочки.
     * @return array Безопасные диагностические параметры.
     */
    private static function piece_diagnostic(stdClass $job, stdClass $piece, ?string $reason = null): array {
        global $DB;

        $entryname = null;
        if ($piece->importlessonid !== null) {
            $entryname = $DB->get_field('smoothlingua_imp_lesson', 'entryname', [
                'id' => $piece->importlessonid,
                'importid' => $piece->importid,
            ]);
        }
        $entryname = match ($piece->phase) {
            'copyzip', 'zipindex' => $reason === null ? $job->zipname : $entryname,
            'extractmanifest', 'buildplan', 'manifest' => 'manifest.json',
            default => $entryname,
        };
        $scopeid = $reason === null ? $piece->planscopeid : null;
        return [
            'operation' => $piece->phase,
            'entryname' => is_string($entryname) ? $entryname : null,
            'subjectid' => (int) ($scopeid ?? $job->courseid ?? $job->id),
        ] + ($reason === null ? [] : ['reason' => $reason]);
    }

    /**
     * Формирует поля основной диагностики, сохраняя первый подтверждённый отказ.
     *
     * @param stdClass $job Задание под job lock.
     * @param string $code Код новой ошибки.
     * @param array $params Безопасные диагностические параметры.
     * @return array Поля основной диагностики.
     */
    private static function first_failure(stdClass $job, string $code, array $params): array {
        return in_array($job->terminaltarget, ['failed', 'purged'], true) && $job->errorcode !== null
            ? [] : self::job_diagnostic($code, $params);
    }

    /**
     * Формирует поля диагностики задания с локализованным запасным сообщением.
     *
     * @param string $code Код диагностики.
     * @param array $params Безопасные диагностические параметры.
     * @return array Поля диагностики задания.
     */
    private static function job_diagnostic(string $code, array $params): array {
        $fields = self::diagnostic_fields($code, $params);
        $languagekey = get_string_manager()->string_exists($fields['errorcode'], 'mod_smoothlingua')
            ? $fields['errorcode']
            : 'importio';
        return $fields + ['errormessage' => get_string($languagekey, 'mod_smoothlingua', json_decode($fields['errorparams']))];
    }

    /**
     * Сериализует только поля и типы согласованной диагностики.
     *
     * @param string $code Код диагностики.
     * @param array $params Исходные параметры.
     * @return array{errorcode:string,errorparams:string} Поля журнала.
     */
    private static function diagnostic_fields(string $code, array $params): array {
        $safe = [];
        foreach (self::DIAGNOSTIC_FIELDS as $field => $type) {
            $value = $params[$field] ?? null;
            $safe[$field] = match (true) {
                $type === 'sourceid' && is_string($value) && strlen($value) <= deadline::profile()['maxscalarbytes']
                    && mb_check_encoding($value, 'UTF-8') => $value,
                $type === 'string' && is_string($value) => mb_substr($value, 0, 1024, 'UTF-8'),
                $type === 'int' && is_int($value) => $value,
                default => null,
            };
        }
        return [
            'errorcode' => preg_match('/\A[a-z][a-z0-9_]{0,47}\z/', $code) === 1 ? $code : 'importio',
            'errorparams' => json_encode($safe, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
        ];
    }

    /**
     * Владеет блокировкой задания при отмене из события курса.
     *
     * @param int $importid Идентификатор задания.
     * @param int $courseid Ожидаемый курс.
     * @param string $code Код отказа.
     * @param array $params Безопасные диагностические параметры.
     * @return bool Получена ли блокировка.
     */
    private static function cancel_job(int $importid, int $courseid, string $code, array $params): bool {
        global $DB;

        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lock = $factory->get_lock('job:' . $importid, 0, 15);
        if ($lock === false) {
            return false;
        }
        try {
            $DB->mark_tables_for_primary(
                'smoothlingua_import', 'smoothlingua_imp_piece', 'smoothlingua_imp_lesson', 'smoothlingua_imp_scope',
            );
            $job = $DB->get_record('smoothlingua_import', ['id' => $importid]);
            if ($job !== false && !self::terminal($job) && (int) $job->courseid === $courseid) {
                self::cancel_locked($job, $code, $params);
            }
        } finally {
            $lock->release();
        }
        return true;
    }

    /**
     * Останавливает активную работу либо сохраняет уже начавшуюся уборку.
     *
     * @param stdClass $job Задание под job lock.
     * @param string $code Код отказа.
     * @param array $params Безопасные диагностические параметры.
     */
    private static function cancel_locked(stdClass $job, string $code, array $params): void {
        global $DB;

        if ($job->terminaltarget === 'purged' || in_array($job->status, ['purging', 'cleanupblocked'], true)) {
            return;
        }
        $piece = self::owned_piece($job);
        $cleaning = $job->phase === 'cleaning' && $piece !== null && self::valid_checkpoint($job, $piece);
        if ($cleaning && $job->terminaltarget === 'failed' && $job->status !== 'paused') {
            return;
        }
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        try {
            if ($cleaning) {
                $DB->update_record('smoothlingua_import', self::first_failure($job, $code, $params) + [
                    'id' => $job->id,
                    'terminaltarget' => 'failed',
                    'timemodified' => $now,
                ]);
                $job->terminaltarget = 'failed';
                if ($job->status === 'paused') {
                    self::requeue_checkpoint($job, $piece, $now);
                }
            } else {
                self::restart_cleanup($job, $piece, $code, $params, $now);
            }
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }
}
