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

    /** @var int Максимальное ожидание чужой резервации в секундах. */
    private const int RESERVATION_WAIT = 1800;

    /** @var int Задержка до новой серии уборки в секундах. */
    private const int CLEANUP_DELAY = 900;

    /**
     * Проверяет квитанцию копирования ZIP под блокировкой задания.
     *
     * @param int $importid Задание, которому принадлежит первая порция.
     * @param stdClass|null $piece Допущенная активная порция или NULL при ожидании выбора.
     * @return string|null Диагностика старого задания или повреждённой квитанции.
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
        return match ($first->cursorstate) {
            multifill_preparation::IMPORT_CURSOR => null,
            'copy' => 'importreimportrequired',
            null => $activefirst ? 'importreimportrequired' : 'importworkspacemissing',
            default => 'importworkspacemissing',
        };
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
        $now = time();
        $changes = self::deferral_changes($piece, $reason, $now);
        $code = self::deferral_limit($piece, $reason, $changes['reservationwaitsince'], $now);
        $params = self::piece_diagnostic($job, $piece, $reason);
        if ($code !== null) {
            self::fail($pieceid, $code, $params);
            return;
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            self::reschedule($job, $piece, 'importdefer_' . $reason, $params, $nextruntime, $changes, $now);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Записывает отказ порции и переводит задание к уборке.
     *
     * Если операция уборки исчерпала попытки, сохраняет её курсор для новой
     * серии. Вызывающий удерживает job lock.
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
                self::begin_failure($job, $piece, $code, $params, $now);
            } else if (self::can_fail_after_cleanup($job, $piece, $code)) {
                self::close_piece($pieceid, 'failed', $now, self::diagnostic_fields($code, $params));
                self::finish_job($job, 'failed', $now, self::first_failure($job, $code, $params));
            } else {
                self::reschedule($job, $piece, $code, $params, $now + self::CLEANUP_DELAY, ['failures' => 0], $now);
            }
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Запрещает дальнейшую публикацию задания перед обезличиванием.
     *
     * @param int $importid Идентификатор задания.
     * @throws \moodle_exception Если блокировка занята и операцию нужно повторить.
     */
    public static function cancel_for_privacy(int $importid): void {
        if (!self::cancel_job($importid, null, 'importactorunavailable', [])) {
            throw new \moodle_exception('importdefer_lock', 'mod_smoothlingua');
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
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid, 'courseid' => $courseid]);
        if ($job === false || self::terminal($job) || ($job->phase === 'cleaning' && $job->terminaltarget === 'failed')) {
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

        $piece = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid]);
        if ($piece === false || self::terminal($piece)) {
            return null;
        }
        $job = $DB->get_record('smoothlingua_import', ['id' => $piece->importid]);
        if ($job === false || self::terminal($job) || (int) $job->activepieceid !== $pieceid) {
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
                && in_array($job->terminaltarget, ['done', 'failed'], true)) {
            self::finish_job($job, $job->terminaltarget, $now);
            return;
        }
        if ($job->terminaltarget !== null || !in_array($job->pendingaction, ['course', 'createcourse', 'root', 'scope'], true)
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

        $phase = self::job_phase($nextphase);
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
     * @return string Этап задания.
     */
    private static function job_phase(string $operation): string {
        return match ($operation) {
            'copyzip', 'zipindex', 'extractmanifest', 'buildplan', 'manifest' => 'checking',
            'coursechoice', 'classify', 'scopetitles', 'createcourse', 'scopechoice' => 'planning',
            'extractlesson', 'lessonindex', 'lessonvalidate', 'lessonbegin',
                'lessonemit', 'decodeasset', 'storeasset', 'lessonready' => 'preparing',
            'coursepreflight', 'placescope', 'stagecm', 'copyasset', 'switchlesson', 'orderscope' => 'publishing',
            'cleantree', 'cleanstagecm', 'cleanreserve', 'cleanasset', 'cleanspool', 'cleanzip', 'finish' => 'cleaning',
            default => throw new \coding_exception('Unknown import operation'),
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
     * Переводит работу на первую порцию уборки и сохраняет причину отказа.
     *
     * @param stdClass $job Задание под job lock.
     * @param stdClass|null $piece Действующая порция, если она есть.
     * @param string $code Код отказа.
     * @param array $params Безопасные диагностические параметры.
     * @param int $now Время перехода.
     */
    private static function begin_failure(stdClass $job, ?stdClass $piece, string $code, array $params, int $now): void {
        global $DB;

        if ($piece !== null) {
            self::close_piece((int) $piece->id, 'failed', $now, self::diagnostic_fields($code, $params));
        }
        $nextid = self::queue_piece((int) $job->id, 'cleantree', self::CHECKPOINT, $now);
        $DB->update_record('smoothlingua_import', self::first_failure($job, $code, $params) + [
            'id' => $job->id,
            'terminaltarget' => 'failed',
            'phase' => 'cleaning',
            'status' => 'queued',
            'activepieceid' => $nextid,
            'pendingaction' => null,
            'choicescopeid' => null,
            'nextcheck' => $now + 10,
            'timemodified' => $now,
        ]);
    }

    /**
     * Сохраняет подтверждённый итог работы.
     *
     * @param stdClass $job Задание под job lock.
     * @param string $status Состояние done или failed.
     * @param int $now Время окончательного подтверждения.
     * @param array $diagnostic Диагностика результата при первом отказе.
     */
    private static function finish_job(stdClass $job, string $status, int $now, array $diagnostic = []): void {
        global $DB;

        $DB->update_record('smoothlingua_import', $diagnostic + [
            'id' => $job->id,
            'terminaltarget' => $status,
            'status' => $status,
            'activepieceid' => null,
            'pendingaction' => null,
            'choicescopeid' => null,
            'nextcheck' => null,
            'timecleaned' => $job->timecleaned ?? $now,
            'timefinished' => $now,
            'timemodified' => $now,
        ]);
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
        return $piece->phase === 'finish' && $job->timecleaned !== null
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
        if (!in_array($reason, ['lock', 'reservation', 'budget'], true)) {
            throw new \coding_exception('Unknown import deferral reason');
        }
        $waitsince = $piece->reservationwaitsince === null ? null : (int) $piece->reservationwaitsince;
        return [
            'budgetdeferrals' => $reason === 'budget' ? 1 : (int) $piece->budgetdeferrals,
            'reservationwaitsince' => $reason === 'reservation' ? ($waitsince ?? $now) : $waitsince,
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
        if ($reason === 'reservation' && $waitsince !== null && $now - $waitsince >= self::RESERVATION_WAIT) {
            return 'reservationconflict';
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
     */
    private static function reschedule(
        stdClass $job,
        stdClass $piece,
        string $code,
        array $params,
        int $nextruntime,
        array $changes,
        int $now,
    ): void {
        global $DB;

        $attemptsavailable = max(1, self::ATTEMPTS - (int) ($changes['failures'] ?? $piece->failures));
        $taskid = queue::enqueue((int) $piece->id, $nextruntime, $attemptsavailable);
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
     * Находит точную операцию и связанный файл или объект курса для отсрочки.
     *
     * @param stdClass $job Задание под job lock.
     * @param stdClass $piece Активная порция.
     * @param string $reason Причина отсрочки.
     * @return array Безопасные диагностические параметры.
     */
    private static function piece_diagnostic(stdClass $job, stdClass $piece, string $reason): array {
        global $DB;

        $entryname = null;
        if ($piece->importlessonid !== null) {
            $entryname = $DB->get_field('smoothlingua_imp_lesson', 'entryname', [
                'id' => $piece->importlessonid,
                'importid' => $piece->importid,
            ]);
        }
        if (in_array($piece->phase, ['extractmanifest', 'buildplan', 'manifest'], true)) {
            $entryname = 'manifest.json';
        }
        return [
            'operation' => $piece->phase,
            'entryname' => is_string($entryname) ? $entryname : null,
            'subjectid' => (int) ($job->courseid ?? $job->id),
            'reason' => $reason,
        ];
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
        return $job->terminaltarget === 'failed' && $job->errorcode !== null ? [] : self::job_diagnostic($code, $params);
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
     * Владеет блокировкой задания при отмене из Privacy API или события курса.
     *
     * @param int $importid Идентификатор задания.
     * @param int|null $courseid Ожидаемый курс при отмене из события.
     * @param string $code Код отказа.
     * @param array $params Безопасные диагностические параметры.
     * @return bool Получена ли блокировка.
     */
    private static function cancel_job(int $importid, ?int $courseid, string $code, array $params): bool {
        global $DB;

        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lock = $factory->get_lock('job:' . $importid, 0, 15);
        if ($lock === false) {
            return false;
        }
        try {
            $job = $DB->get_record('smoothlingua_import', ['id' => $importid]);
            if ($job !== false && !self::terminal($job) && ($courseid === null || (int) $job->courseid === $courseid)) {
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

        $active = $job->activepieceid === null ? null : self::active_piece((int) $job->activepieceid);
        $piece = $active === null || (int) $active[0]->id !== (int) $job->id ? null : $active[1];
        $cleaning = $job->phase === 'cleaning' && $piece !== null && self::job_phase($piece->phase) === 'cleaning';
        if ($cleaning && $job->terminaltarget === 'failed') {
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
            } else {
                self::begin_failure($job, $piece, $code, $params, $now);
            }
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }
}
