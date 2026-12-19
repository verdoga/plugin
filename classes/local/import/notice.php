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

use core\exception\coding_exception;
use core_user;
use stdClass;

/**
 * Сохраняет квитанции подтверждённых состояний задания импорта.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class notice {
    /** @var string Таблица квитанций. */
    public const string TABLE = 'smoothlingua_imp_notice';

    /**
     * Записывает событие в транзакции подтверждения под удерживаемым job lock.
     *
     * @param int $importid Задание, состояние которого уже обновлено.
     * @param string $eventkind Согласованный вид события.
     * @param int $occurrenceid Идентификатор подтверждающей порции или 0 для единичного эпизода.
     * @param int $now Время подтверждения.
     */
    public static function record(int $importid, string $eventkind, int $occurrenceid, int $now): void {
        global $DB;

        if (!$DB->is_transaction_started()) {
            throw new coding_exception('Import notice must be recorded in the workflow transaction');
        }
        $DB->mark_tables_for_primary('smoothlingua_import', self::TABLE);
        $job = $DB->get_record(
            'smoothlingua_import',
            ['id' => $importid],
            'id, userid, status, terminaltarget, activepieceid, pendingaction',
            MUST_EXIST,
        );
        if (!self::valid_event($job, $eventkind, $occurrenceid)) {
            throw new coding_exception('Import notice does not match the confirmed workflow state');
        }

        $recipientid = (int) $job->userid;
        if (!core_user::is_real_user($recipientid) || isguestuser($recipientid)) {
            return;
        }

        $key = ['importid' => $importid, 'eventkind' => $eventkind, 'occurrenceid' => $occurrenceid];
        if ($DB->record_exists(self::TABLE, $key)) {
            return;
        }
        if ($eventkind === 'needschoice') {
            $DB->execute(
                'UPDATE {' . self::TABLE . '}
                    SET status = :skipped, diagnostic = :diagnostic, timemodified = :now
                  WHERE importid = :importid AND eventkind = :kind AND status = :pending',
                [
                    'skipped' => 'skipped', 'diagnostic' => 'source_unavailable', 'now' => $now,
                    'importid' => $importid, 'kind' => 'needschoice', 'pending' => 'pending',
                ],
            );
        }
        $DB->insert_record(self::TABLE, $key + [
            'recipientid' => $recipientid,
            'actioncode' => $eventkind === 'needschoice' ? $job->pendingaction : null,
            'status' => 'pending',
            'attempts' => 0,
            'nextattempt' => $now,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Проверяет, что состояние задания подтверждает предметный ключ.
     *
     * @param stdClass $job Текущая строка задания.
     * @param string $eventkind Вид события.
     * @param int $occurrenceid Идентификатор эпизода.
     * @return bool Допустимость записи события.
     */
    private static function valid_event(stdClass $job, string $eventkind, int $occurrenceid): bool {
        return match ($eventkind) {
            'needschoice' => $occurrenceid > 0 && $job->status === 'awaitingchoice' && $job->terminaltarget === null
                && in_array($job->pendingaction, ['course', 'root', 'scope'], true),
            'complete' => $occurrenceid === 0 && $job->status === 'done',
            'failed' => $occurrenceid === 0 && ($job->status === 'failed'
                || ($job->status === 'cleanupblocked' && $job->terminaltarget === 'failed')),
            'blockedcleanup' => $occurrenceid > 0 && $occurrenceid === (int) $job->activepieceid
                && $job->status === 'cleanupblocked' && $job->terminaltarget === 'done',
            'blockedpurge' => $occurrenceid === 0 && $job->status === 'cleanupblocked' && $job->terminaltarget === 'purged',
            default => false,
        };
    }

    /**
     * Удаляет квитанции в транзакции очистки или обезличивания под удерживаемым job lock.
     *
     * @param int $importid Задание, квитанции которого удаляются.
     */
    public static function delete_for_job(int $importid): void {
        global $DB;

        if (!$DB->is_transaction_started()) {
            throw new coding_exception('Import notices must be removed in the job transaction');
        }
        $DB->delete_records(self::TABLE, ['importid' => $importid]);
    }
}
