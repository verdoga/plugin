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

namespace mod_smoothlingua\local\review;

use stdClass;

/**
 * Хранит квитанции по попыткам и управляет состоянием групп доставки.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class notice {
    /** @var string Таблица квитанций. */
    public const string TABLE = 'smoothlingua_reviewnotice';

    /** @var int Верхняя граница числа ID в одном запросе. */
    private const int BATCH_SIZE = 200;

    /**
     * Записывает фактически выставленные отметки в транзакции маршрута под ограждением курса.
     *
     * @param int $courseid Подтверждённый курс.
     * @param int $lessonid Подтверждённый урок.
     * @param int $workid Версия, которая выставила отметки.
     * @param string $kind Завершённая стадия.
     * @param array<int,int> $authorsbyattempt Владельцы впервые отмеченных попыток по ID попытки.
     * @param int $now Время события.
     */
    public static function record(int $courseid, int $lessonid, int $workid, string $kind, array $authorsbyattempt, int $now): void {
        global $DB;

        $new = self::unrecorded($kind, $authorsbyattempt);
        if ($new === []) {
            return;
        }
        $groups = self::existing_groups($workid, $kind, array_values(array_unique($new)));
        $rows = [];
        foreach ($new as $attemptid => $recipientid) {
            $group = $groups[$recipientid] ?? null;
            $rows[] = compact('courseid', 'lessonid', 'workid', 'kind', 'attemptid', 'recipientid') + [
                'status' => $group->status ?? 'pending',
                'notificationid' => $group->notificationid ?? null,
                'attempts' => $group->attempts ?? 0,
                'nextattempt' => $group->nextattempt ?? $now,
                'diagnostic' => $group->diagnostic ?? null,
                'timecreated' => $now,
                'timemodified' => $now,
            ];
        }
        foreach (array_chunk($rows, self::BATCH_SIZE) as $batch) {
            $DB->insert_records(self::TABLE, $batch);
        }
    }

    /**
     * @param string $kind Стадия проверки.
     * @param array<int,int> $authors Владельцы попыток с новыми отметками.
     * @return array<int,int> Попытки, для которых ещё нет квитанции этого адресата и стадии.
     */
    private static function unrecorded(string $kind, array $authors): array {
        global $DB;

        foreach (array_chunk(array_keys($authors), self::BATCH_SIZE) as $batch) {
            [$in, $params] = $DB->get_in_or_equal($batch, SQL_PARAMS_NAMED);
            $existing = $DB->get_records_select(self::TABLE, "kind = :kind AND attemptid $in", ['kind' => $kind] + $params,
                '', 'id, attemptid, recipientid');
            foreach ($existing as $receipt) {
                if (($authors[$receipt->attemptid] ?? null) === (int) $receipt->recipientid) {
                    unset($authors[$receipt->attemptid]);
                }
            }
        }
        return $authors;
    }

    /**
     * Возвращает состояние каждой группы, предпочитая принятую квитанцию, затем ожидающую.
     *
     * @param int $workid Версия.
     * @param string $kind Стадия.
     * @param list<int> $recipients Владельцы новых отметок.
     * @return array<int,stdClass> Квитанции представителей групп по адресатам.
     */
    private static function existing_groups(int $workid, string $kind, array $recipients): array {
        global $DB;

        $groups = [];
        foreach (array_chunk($recipients, self::BATCH_SIZE) as $batch) {
            [$in, $params] = $DB->get_in_or_equal($batch, SQL_PARAMS_NAMED);
            $receipts = $DB->get_records_select(self::TABLE, "workid = :workid AND kind = :kind AND recipientid $in",
                compact('workid', 'kind') + $params, 'id');
            foreach ($receipts as $receipt) {
                $current = $groups[$receipt->recipientid]->status ?? null;
                if ($current === null || ($current !== 'handedoff'
                        && ($receipt->status === 'handedoff' || ($current === 'skipped' && $receipt->status === 'pending')))) {
                    $groups[$receipt->recipientid] = $receipt;
                }
            }
        }
        return $groups;
    }

    /**
     * @param int $now Текущее время.
     * @return array<int,stdClass> Не более 32 первых ожидающих квитанций разных групп.
     */
    public static function candidates(int $now): array {
        global $DB;

        $DB->mark_tables_for_primary(self::TABLE);
        return $DB->get_records_sql(
            'SELECT n.* FROM {smoothlingua_reviewnotice} n
              WHERE n.status = :pending AND n.nextattempt <= :now
                AND NOT EXISTS (
                    SELECT 1 FROM {smoothlingua_reviewnotice} prior
                     WHERE prior.workid = n.workid AND prior.recipientid = n.recipientid AND prior.kind = n.kind
                       AND prior.status = :priorpending AND prior.id < n.id
                )
           ORDER BY n.nextattempt, n.id',
            ['pending' => 'pending', 'priorpending' => 'pending', 'now' => $now],
            0,
            32,
        );
    }

    /**
     * @param stdClass $candidate Запись из ограниченной выборки.
     * @return array<int,stdClass> Квитанции точной группы из основной базы.
     */
    public static function group(stdClass $candidate): array {
        global $DB;

        return $DB->get_records(self::TABLE, self::group_key($candidate), 'id');
    }

    /**
     * @param stdClass $candidate Квитанция группы.
     * @return array<string,int|string> Граница DML для группы, либо ID отвязанной записи.
     */
    private static function group_key(stdClass $candidate): array {
        if ($candidate->workid === null) {
            return ['id' => $candidate->id, 'workid' => null, 'courseid' => $candidate->courseid];
        }
        return [
            'workid' => $candidate->workid, 'recipientid' => $candidate->recipientid, 'kind' => $candidate->kind,
            'courseid' => $candidate->courseid, 'lessonid' => $candidate->lessonid,
        ];
    }

    /**
     * Откладывает занятую группу без учёта сбоя и защищает уже изменённый срок.
     *
     * @param stdClass $candidate Квитанция из выборки до ограждения.
     * @param int $now Текущее время.
     */
    public static function defer(stdClass $candidate, int $now): void {
        self::update(self::group_key($candidate) + ['status' => 'pending', 'nextattempt' => $candidate->nextattempt], [
            'nextattempt' => $now + 60, 'timemodified' => $now,
        ]);
    }

    /**
     * @param stdClass $candidate Свежая ожидающая квитанция под ограждением.
     * @param string $diagnostic Причина окончания ожидания.
     * @param int $now Время изменения.
     */
    public static function skip(stdClass $candidate, string $diagnostic, int $now): void {
        self::update(self::group_key($candidate) + ['status' => 'pending'], [
            'status' => 'skipped', 'diagnostic' => $diagnostic, 'timemodified' => $now,
        ]);
    }

    /**
     * Привязывает принятую Core-запись к действительным попыткам и закрывает остальную группу.
     *
     * @param stdClass $candidate Точная группа под ограждением.
     * @param list<int> $eligible ID действительных квитанций.
     * @param int $notificationid Положительная квитанция Core.
     * @param int $now Время передачи.
     */
    public static function acknowledge(stdClass $candidate, array $eligible, int $notificationid, int $now): void {
        foreach (array_chunk($eligible, self::BATCH_SIZE) as $batch) {
            self::update(self::group_key($candidate) + ['status' => 'pending', 'id' => $batch], [
                'status' => 'handedoff', 'notificationid' => $notificationid, 'diagnostic' => null, 'timemodified' => $now,
            ]);
        }
        self::skip($candidate, 'source_unavailable', $now);
    }

    /**
     * @param stdClass $candidate Свежая ожидающая квитанция под ограждением.
     * @param int $now Время неудачной передачи.
     */
    public static function retry(stdClass $candidate, int $now): void {
        $attempts = (int) $candidate->attempts + 1;
        self::update(self::group_key($candidate) + ['status' => 'pending'], [
            'attempts' => $attempts, 'nextattempt' => $now + min(3600, 60 * (2 ** min(6, $attempts - 1))),
            'diagnostic' => 'handoff_failed', 'timemodified' => $now,
        ]);
    }

    /**
     * @param stdClass $candidate Группа с принятой Core-квитанцией.
     * @param int $now Время наблюдаемого сбоя после commit.
     */
    public static function processor_failure(stdClass $candidate, int $now): void {
        self::update(self::group_key($candidate) + ['status' => 'handedoff'], [
            'diagnostic' => 'processor_failure', 'timemodified' => $now,
        ]);
    }

    /**
     * @param int $workid Версия, утратившая доказательство стадии.
     * @param string $kind Утраченная стадия.
     * @param int $now Время снятия доказательства.
     */
    public static function retract(int $workid, string $kind, int $now): void {
        self::update(['workid' => $workid, 'kind' => $kind, 'status' => 'pending'], [
            'status' => 'skipped', 'diagnostic' => 'source_unavailable', 'timemodified' => $now,
        ]);
    }

    /**
     * Отвязывает оставшиеся квитанции перед удалением подтверждённой работы.
     *
     * @param int $workid Версия, удаляемая в текущей транзакции.
     * @param int $now Время удаления.
     */
    public static function detach(int $workid, int $now): void {
        self::update(['workid' => $workid, 'status' => 'pending'], [
            'status' => 'skipped', 'diagnostic' => 'source_unavailable', 'timemodified' => $now,
        ]);
        self::update(['workid' => $workid], ['workid' => null, 'timemodified' => $now]);
    }

    /**
     * Меняет поля квитанций одной DML-операцией.
     *
     * @param array<string,int|string|list<int>|null> $conditions Точные условия.
     * @param array<string,int|string|null> $changes Записываемые поля.
     */
    private static function update(array $conditions, array $changes): void {
        global $DB;

        $where = [];
        $params = [];
        foreach ($conditions as $field => $value) {
            if ($value === null) {
                $where[] = "$field IS NULL";
            } else if (is_array($value)) {
                [$in, $values] = $DB->get_in_or_equal($value, SQL_PARAMS_NAMED, 'row');
                $where[] = "$field $in";
                $params += $values;
            } else {
                $where[] = "$field = :where_$field";
                $params['where_' . $field] = $value;
            }
        }
        $set = [];
        foreach ($changes as $field => $value) {
            $set[] = "$field = :set_$field";
            $params['set_' . $field] = $value;
        }
        $DB->execute('UPDATE {smoothlingua_reviewnotice} SET ' . implode(', ', $set) . ' WHERE ' . implode(' AND ', $where), $params);
    }
}
