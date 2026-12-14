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

namespace mod_smoothlingua\privacy;

use core\clock;
use core\context\course;
use core\di;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\meeting\calendar;
use mod_smoothlingua\local\meeting\erasure;
use mod_smoothlingua\local\meeting\locks;
use mod_smoothlingua\local\meeting\reader;
use mod_smoothlingua\local\meeting\reconcile;
use moodle_exception;
use stdClass;
use Throwable;

/**
 * Находит, выгружает и стирает данные участников встреч в границах одобренного курса.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting {
    /** @var int Размер порции встреч либо удалённых пользователей. */
    private const int BATCH = 32;

    /** @var array<string, array{string, string, string}> Таблица, личное поле и путь к владельцу встречи. */
    private const array PARTICIPANT_PATHS = [
        'p' => ['smoothlingua_meetproposal', 'authorid', 'x.meetingid'],
        'a' => ['smoothlingua_meetaccept', 'userid', 'o.meetingid'],
        'c' => ['smoothlingua_meetcancel', 'authorid', 'x.meetingid'],
        'v' => ['smoothlingua_meetcaccept', 'userid', 'o.meetingid'],
        'k' => ['smoothlingua_meetcal', 'userid', 'x.meetingid'],
        'n' => ['smoothlingua_meetnotice', 'userid', 'x.meetingid'],
        'r' => ['smoothlingua_meetop', 'userid', 'x.meetingid'],
    ];

    /**
     * Добавляет курсовые контексты, включая историю и бывших участников.
     *
     * @param contextlist $contexts Список контекстов.
     * @param int $userid Субъект данных.
     */
    public static function add_contexts(contextlist $contexts, int $userid): void {
        [$participants, $params] = self::participants(null, null, [$userid]);
        $contexts->add_from_sql(
            "SELECT DISTINCT ctx.id FROM ($participants) p
               JOIN {smoothlingua_meet} m ON m.id = p.meetingid
               JOIN {course} c ON c.id = m.courseid
               JOIN {context} ctx ON ctx.instanceid = c.id
              WHERE ctx.contextlevel = :level",
            $params + ['level' => CONTEXT_COURSE],
        );
    }

    /**
     * Добавляет участников по тем же путям, что и запрос курсовых контекстов.
     *
     * @param userlist $users Список пользователей.
     * @param course $context Проверяемый курс.
     * @param int $guestid Системный гость.
     */
    public static function add_users(userlist $users, course $context, int $guestid): void {
        [$participants, $params] = self::participants((int) $context->instanceid);
        $users->add_from_sql(
            'userid',
            "SELECT DISTINCT p.userid FROM ($participants) p
               JOIN {course} c ON c.id = :courseid
               JOIN {context} ctx ON ctx.instanceid = c.id AND ctx.contextlevel = :level
              WHERE ctx.id = :contextid AND p.userid > 0 AND p.userid <> :guest",
            $params + ['courseid' => $context->instanceid, 'level' => CONTEXT_COURSE, 'contextid' => $context->id, 'guest' => $guestid],
        );
    }

    /**
     * Находит порцию курсов с данными определённого субъекта для наблюдателя.
     *
     * @param int $userid Субъект данных.
     * @param int $afterid Предыдущий ID курса.
     * @param int $limit Верхняя граница порции.
     * @return list<int> Курсы в порядке ID.
     */
    public static function course_ids_for_user(int $userid, int $afterid, int $limit): array {
        global $DB;

        [$participants, $params] = self::participants(null, null, [$userid]);
        $ids = $DB->get_records_sql(
            "SELECT DISTINCT m.courseid FROM ($participants) p JOIN {smoothlingua_meet} m ON m.id = p.meetingid
              WHERE m.courseid > :cursor ORDER BY m.courseid",
            $params + ['cursor' => $afterid],
            0,
            $limit,
        );
        return array_map('intval', array_keys($ids));
    }

    /**
     * Выгружает личные ответы и служебные данные без ответов других пользователей.
     *
     * @param course $context Одобренный контекст.
     * @param int $userid Одобренный получатель выгрузки.
     */
    public static function export(course $context, int $userid): void {
        global $DB;

        $courseid = (int) $context->instanceid;
        $cursor = 0;
        do {
            $ids = self::meeting_ids($courseid, [$userid], $cursor);
            foreach ($ids as $id) {
                $cursor = $id;
                $record = $DB->get_record('smoothlingua_meet', ['id' => $id, 'courseid' => $courseid]);
                if ($record !== false) {
                    $path = [get_string('privacy:meeting', 'mod_smoothlingua'), (string) $id];
                    writer::with_context($context)->export_data($path, self::export_record($record, $userid));
                }
            }
        } while (count($ids) === self::BATCH);
    }

    /**
     * Стирает данные субъектов порциями под курсной блокировкой.
     *
     * @param course $context Одобренный контекст.
     * @param list<int>|null $userids Одобренные субъекты или весь курс.
     */
    public static function delete(course $context, ?array $userids): void {
        $courseid = (int) $context->instanceid;
        $cursor = 0;
        do {
            $courselock = deletion_fence::lock_course($courseid, 30, 60);
            if ($courselock === false) {
                throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
            }
            try {
                $current = course::instance($courseid, IGNORE_MISSING);
                if ($current === false || (int) $current->id !== (int) $context->id) {
                    return;
                }
                $ids = self::meeting_ids($courseid, $userids, $cursor);
                foreach ($ids as $id) {
                    self::erase_in_meeting($courseid, $id, $userids, false);
                    $cursor = $id;
                }
            } finally {
                $courselock->release();
            }
        } while (count($ids) === self::BATCH);
    }

    /**
     * Стирает доказанно удалённые аккаунты после обработки смены состава.
     *
     * @param int $courseid Курс встречи.
     * @param int $meetingid Проверенная фоновая сверка встречи.
     * @param int|null $userid Точный удалённый пользователь, если известен.
     */
    public static function erase_deleted_users(int $courseid, int $meetingid, ?int $userid = null): void {
        $deleted = self::deleted_users($courseid, $meetingid, $userid);
        if ($deleted === []) {
            return;
        }
        $courselock = deletion_fence::lock_course($courseid, 2, 60);
        if ($courselock === false) {
            throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
        }
        try {
            $deleted = self::deleted_users($courseid, $meetingid, $userid);
            if ($deleted !== []) {
                self::erase_in_meeting($courseid, $meetingid, $deleted, true);
            }
        } finally {
            $courselock->release();
        }
    }

    /**
     * Формирует общий UNION с фильтром источника в каждой ветви.
     *
     * @param int|null $courseid Ограничение владельца.
     * @param int|null $meetingid Ограничение встречи.
     * @param list<int>|null $userids Ограничение субъекта.
     * @return array{string, array} SQL и параметры.
     */
    private static function participants(?int $courseid = null, ?int $meetingid = null, ?array $userids = null): array {
        global $DB;

        $sql = [];
        $params = [];
        foreach (self::PARTICIPANT_PATHS as $key => [$table, $field, $owner]) {
            $from = 'FROM {' . $table . '} x';
            $from .= match ($key) {
                'a' => ' JOIN {smoothlingua_meetproposal} o ON o.id = x.proposalid',
                'v' => ' JOIN {smoothlingua_meetcancel} o ON o.id = x.cancelid',
                default => '',
            };
            $where = ["x.$field IS NOT NULL"];
            if ($courseid !== null) {
                $from .= " JOIN {smoothlingua_meet} m ON m.id = $owner";
                $where[] = "m.courseid = :course$key";
                $params['course' . $key] = $courseid;
            }
            if ($meetingid !== null) {
                $where[] = "$owner = :meeting$key";
                $params['meeting' . $key] = $meetingid;
            }
            if ($userids !== null) {
                [$in, $bound] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'user' . $key);
                $where[] = "x.$field $in";
                $params += $bound;
            }
            $sql[] = "SELECT $owner AS meetingid, x.$field AS userid $from WHERE " . implode(' AND ', $where);
        }
        return [implode(' UNION ', $sql), $params];
    }

    /**
     * Получает следующую порцию встреч курса, в которых есть данные выбранных лиц.
     *
     * @param int $courseid Одобренный курс.
     * @param list<int>|null $userids Одобренные субъекты или весь курс.
     * @param int $afterid Предыдущий ID встречи.
     * @return list<int> ID встреч.
     */
    private static function meeting_ids(int $courseid, ?array $userids, int $afterid): array {
        global $DB;

        $sql = 'SELECT id FROM {smoothlingua_meet} WHERE courseid = :courseid AND id > :cursor';
        $params = ['courseid' => $courseid, 'cursor' => $afterid];
        if ($userids !== null) {
            [$participants, $bound] = self::participants($courseid, null, $userids);
            $sql .= " AND id IN (SELECT p.meetingid FROM ($participants) p)";
            $params += $bound;
        }
        return array_map('intval', array_keys($DB->get_records_sql($sql . ' ORDER BY id', $params, 0, self::BATCH)));
    }

    /**
     * Возвращает только действительно исчезнувшие или удалённые аккаунты встречи.
     *
     * @param int $courseid Курс встречи.
     * @param int $meetingid Точная встреча.
     * @param int|null $userid Субъект наблюдаемого удаления.
     * @return list<int> ID удалённых пользователей.
     */
    private static function deleted_users(int $courseid, int $meetingid, ?int $userid): array {
        global $DB;

        [$participants, $params] = self::participants($courseid, $meetingid, $userid === null ? null : [$userid]);
        $ids = $DB->get_records_sql(
            "SELECT p.userid FROM ($participants) p LEFT JOIN {user} u ON u.id = p.userid
              WHERE p.userid > 0 AND (u.id IS NULL OR u.deleted = 1) ORDER BY p.userid",
            $params,
            0,
            self::BATCH,
        );
        return array_map('intval', array_keys($ids));
    }

    /**
     * Выбирает только личные записи и общие учебные сведения одной встречи.
     *
     * @param stdClass $record Встреча из одобренного контекста.
     * @param int $userid Субъект данных.
     * @return stdClass Представление экспорта.
     */
    private static function export_record(stdClass $record, int $userid): stdClass {
        global $DB;

        $params = ['meetingid' => $record->id];
        $personal = $params + ['userid' => $userid];
        $record->goals = self::format_times($DB->get_records(
            'smoothlingua_meetgoal', $params, 'id', 'id,cmid,nodeid,assignmentid,state,timecreated,timemodified',
        ));
        $record->proposals = self::export_rounds((int) $record->id, $userid, false);
        $record->cancellations = self::export_rounds((int) $record->id, $userid, true);
        $record->calendar = array_values($DB->get_records(
            'smoothlingua_meetcal', $personal, 'id', 'id,proposalid,eventid',
        ));
        $record->notifications = self::format_times($DB->get_records(
            'smoothlingua_meetnotice', $personal, 'id', 'id,proposalid,cancelid,kind,status,notificationid,timecreated,timemodified',
        ));
        $record->commands = self::format_times($DB->get_records(
            'smoothlingua_meetop', $personal, 'id', 'id,action,operationkey,payloadhash,outcome,goalid,proposalid,cancelid,timecreated',
        ));
        return self::format_times([$record])[0];
    }

    /**
     * Читает версии с личным голосом или авторством без идентификаторов других лиц.
     *
     * @param int $meetingid Встреча из одобренного контекста.
     * @param int $userid Субъект данных.
     * @param bool $cancellation Выбирать запросы отмены вместо предложений.
     * @return list<stdClass> Собственные записи участия.
     */
    private static function export_rounds(int $meetingid, int $userid, bool $cancellation): array {
        global $DB;

        $table = $cancellation ? 'smoothlingua_meetcancel' : 'smoothlingua_meetproposal';
        $votes = $cancellation ? 'smoothlingua_meetcaccept' : 'smoothlingua_meetaccept';
        $key = $cancellation ? 'cancelid' : 'proposalid';
        $details = $cancellation ? 'r.proposalid' : 'r.replacesid, r.reason, r.timestart, r.durationmins, r.timeconfirmed';
        $rows = $DB->get_records_sql(
            "SELECT r.id, $details, r.status, r.timecreated, r.timeclosed, v.timeaccepted,
                    CASE WHEN r.authorid = :author THEN 1 ELSE 0 END AS authored,
                    CASE WHEN v.id IS NOT NULL THEN 1 ELSE 0 END AS voter
               FROM {{$table}} r LEFT JOIN {{$votes}} v ON v.$key = r.id AND v.userid = :voter
              WHERE r.meetingid = :meetingid AND (r.authorid = :authorfilter OR v.id IS NOT NULL)
              ORDER BY r.id",
            ['author' => $userid, 'voter' => $userid, 'authorfilter' => $userid, 'meetingid' => $meetingid],
        );
        return self::format_times($rows);
    }

    /**
     * Форматирует реально сохранённые даты средствами Privacy API.
     *
     * @param array<int, stdClass> $rows Данные выгрузки.
     * @return list<stdClass> Форматированные строки.
     */
    private static function format_times(array $rows): array {
        foreach ($rows as $row) {
            foreach (['timestart', 'timecreated', 'timemodified', 'timeconfirmed', 'timeclosed', 'timeaccepted'] as $field) {
                if (isset($row->$field)) {
                    $row->$field = transform::datetime((int) $row->$field);
                }
            }
        }
        return array_values($rows);
    }

    /**
     * Стирает граф встречи или личные строки в одной транзакции.
     *
     * @param int $courseid Курс под блокировкой.
     * @param int $meetingid Выбранная встреча.
     * @param list<int>|null $userids Одобренные субъекты или все участники.
     * @param bool $deleted Субъекты с уже удалёнными аккаунтами.
     */
    private static function erase_in_meeting(int $courseid, int $meetingid, ?array $userids, bool $deleted): void {
        global $DB;

        $held = erasure::meeting_locks_fenced($courseid, [$meetingid]);
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $now = di::get(clock::class)->time();
                if ($DB->record_exists('smoothlingua_meet', ['id' => $meetingid, 'courseid' => $courseid])) {
                    self::erase_locked($meetingid, $userids, $deleted, $now);
                }
                $transaction->allow_commit();
            } catch (Throwable $exception) {
                $transaction->rollback($exception);
            }
        } finally {
            locks::release($held);
        }
    }

    /**
     * Закрепляет переход встречи до стирания голосов, доказывающих прежний состав.
     *
     * @param int $meetingid Проверенная встреча под блокировками.
     * @param list<int>|null $userids Одобренные субъекты или все участники.
     * @param bool $deleted Субъекты с уже удалёнными аккаунтами.
     * @param int $now Время принятия решения.
     */
    private static function erase_locked(int $meetingid, ?array $userids, bool $deleted, int $now): void {
        if ($userids === null) {
            reconcile::remove_goals_locked($meetingid, erasure::goal_ids($meetingid), $now, 'privacy_erased');
            return;
        }
        $state = reader::state($meetingid, $now);
        if ($state === null || $state['time_state'] === 'assignment_pending') {
            $refresh = reconcile::refresh_locked($meetingid, $now);
            if ($refresh['deletedmeetings']) {
                return;
            }
            $state = reader::state($meetingid, $now);
        }
        if (!$deleted && self::needs_unanimity($state, $userids)) {
            reconcile::remove_goals_locked($meetingid, erasure::goal_ids($meetingid), $now, 'privacy_erased');
            return;
        }
        self::delete_personal_rows($meetingid, $userids);
        calendar::sync_locked($meetingid, $now);
    }

    /**
     * Определяет, считается ли голос субъекта обязательным в действующем цикле.
     *
     * @param array|null $state Фактическое состояние встречи.
     * @param list<int> $userids Одобренные субъекты.
     * @return bool Стирание требует закрыть встречу целиком.
     */
    private static function needs_unanimity(?array $state, array $userids): bool {
        if ($state === null || $state['historical'] || $state['time_state'] === 'assignment_pending') {
            return false;
        }
        return array_intersect($userids, $state['members']) !== []
            || array_intersect($userids, array_column($state['cancellation']['responses'] ?? [], 'userid')) !== [];
    }

    /**
     * Удаляет снимки, авторство и квитанции субъекта. Связи календаря снимает Calendar API.
     *
     * @param int $meetingid Проверенная встреча.
     * @param list<int> $userids Пользователи, чьи данные стираются.
     */
    private static function delete_personal_rows(int $meetingid, array $userids): void {
        global $DB;

        [$in, $users] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'user');
        $params = $users + ['meetingid' => $meetingid];
        foreach (['proposal' => 'accept', 'cancel' => 'caccept'] as $version => $vote) {
            $table = 'smoothlingua_meet' . $version;
            $id = $version . 'id';
            $DB->delete_records_select(
                'smoothlingua_meet' . $vote,
                "userid $in AND $id IN (SELECT id FROM {{$table}} WHERE meetingid = :meetingid)",
                $params,
            );
            $DB->set_field_select($table, 'authorid', null, "authorid $in AND meetingid = :meetingid", $params);
        }
        foreach (['smoothlingua_meetnotice', 'smoothlingua_meetop'] as $table) {
            $DB->delete_records_select($table, "userid $in AND meetingid = :meetingid", $params);
        }
    }
}
