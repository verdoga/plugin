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

namespace mod_smoothlingua\local\review;

use core\context\course;
use core_enrol\hook\before_user_enrolment_removed;
use core\event\role_unassigned;
use core\event\user_enrolment_deleted;
use mod_smoothlingua\event\review_action_failed;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\task\reconcile_reviews;

/**
 * Сохраняет переключатели курса и их поколение под барьером удаления.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_settings {
    private const string APPOINTMENT = 'mod/smoothlingua:teacherreview';

    /** @var array<int,array{courseid:int,userid:int,generation:int}|null> Доказательства до снятия зачисления. */
    private static array $unenrolments = [];
    /** @var \WeakMap<role_unassigned,array{id:int,courses:array<int,int>}>|null Доказательства точных событий Core. */
    private static ?\WeakMap $removedroles = null;

    /**
     * Сравнивает форму с действующими настройками и применяет изменение.
     *
     * @param int $courseid Курс.
     * @param bool $peer Взаимопроверка.
     * @param bool $teacher Проверка преподавателем.
     * @param int $actorid Инициатор.
     * @param array{peerreviewenabled:bool,teacherreviewenabled:bool} $expected Исходные значения формы.
     * @return bool Совпали ли исходные значения.
     */
    public static function save(int $courseid, bool $peer, bool $teacher, int $actorid, array $expected): bool {
        $context = course::instance($courseid);
        self::authorize($context, $actorid);
        $lock = deletion_fence::lock_course($courseid, 10, 60);
        if ($lock === false) {
            self::failed($context, $actorid, 'busy');
            throw new \moodle_exception('locktimeout');
        }
        try {
            self::authorize(course::instance($courseid), $actorid);
            $record = self::record($courseid);
            if (($expected['peerreviewenabled'] ?? null) !== (bool) ($record->peerreviewenabled ?? false)
                    || ($expected['teacherreviewenabled'] ?? null) !== (bool) ($record->teacherreviewenabled ?? false)) {
                self::failed($context, $actorid, 'stale');
                return false;
            }
            try {
                self::write_fenced($courseid, $peer, $teacher, $actorid);
            } catch (\dml_exception | \moodle_exception $failure) {
                self::failed($context, $actorid, 'technical_failure');
                throw $failure;
            }
            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Возвращает положительное поколение допуска или ноль при выключенных режимах.
     *
     * @param int $courseid Курс источника.
     * @return int Поколение допуска.
     */
    public static function epoch(int $courseid): int {
        $record = self::record($courseid);
        return !empty($record->peerreviewenabled) || !empty($record->teacherreviewenabled) ? (int) $record->reviewepoch : 0;
    }

    /**
     * Возвращает поколение для заголовка архива.
     *
     * @param int $courseid Курс источника.
     * @return int Сохранённое поколение.
     */
    public static function stored_epoch(int $courseid): int {
        return (int) (self::record($courseid)->reviewepoch ?? 1);
    }

    /**
     * Применяет настройки под уже удерживаемой блокировкой курса.
     *
     * @param int $courseid Курс.
     * @param bool $peer Взаимопроверка.
     * @param bool $teacher Проверка преподавателем.
     * @param int|null $actorid Инициатор.
     * @return bool Была ли запись изменена.
     */
    public static function write_fenced(int $courseid, bool $peer, bool $teacher, ?int $actorid): bool {
        global $DB;
        $record = self::record($courseid);
        $oldpeer = (bool) ($record->peerreviewenabled ?? false);
        $oldteacher = (bool) ($record->teacherreviewenabled ?? false);
        if ($oldpeer === $peer && $oldteacher === $teacher) {
            return false;
        }
        $epoch = (int) ($record->reviewepoch ?? 1) + (int) (($oldpeer || $oldteacher) && !$peer && !$teacher);
        $teachergeneration = $record === false ? 1 : (int) $record->teacherreviewgeneration + (int) ($oldteacher !== $teacher);
        $fields = [
            'peerreviewenabled' => (int) $peer, 'teacherreviewenabled' => (int) $teacher, 'reviewepoch' => $epoch,
            'teacherreviewgeneration' => $teachergeneration,
        ];
        $transaction = $DB->start_delegated_transaction();
        try {
            if ($record === false) {
                $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $courseid] + $fields);
            } else {
                $DB->update_record('smoothlingua_coursecfg', ['id' => $record->id] + $fields);
            }
            reconcile_reviews::queue($courseid, null, $actorid);
            $transaction->allow_commit();
        } catch (\Throwable $failure) {
            $transaction->rollback($failure);
        }
        return true;
    }

    /**
     * Запоминает назначение и поколение до снятия ролей и записи зачисления Moodle.
     *
     * @param before_user_enrolment_removed $hook Предстоящее изменение.
     */
    public static function before_user_enrolment_removed(before_user_enrolment_removed $hook): void {
        $id = (int) $hook->userenrolmentinstance->id;
        $courseid = (int) $hook->enrolinstance->courseid;
        $userid = $hook->get_userid();
        $generation = self::active_teacher_generation($courseid);
        $context = $generation === null ? false : course::instance($courseid, IGNORE_MISSING);
        self::$unenrolments[$id] = $context !== false && self::has_appointment($context, $userid)
            ? compact('courseid', 'userid', 'generation') : null;
    }

    /**
     * Принимает только подтверждённое удаление последнего зачисления того же субъекта.
     *
     * @param user_enrolment_deleted $event Подтверждённое удаление зачисления.
     */
    public static function enrolment_removed(user_enrolment_deleted $event): void {
        global $DB;
        $id = (int) $event->objectid;
        $proof = self::$unenrolments[$id] ?? null;
        unset(self::$unenrolments[$id]);
        $DB->mark_tables_for_primary('user_enrolments');
        if ($proof !== null && !$event->is_restored()
                && !empty($event->other['userenrolment']['lastenrol'])
                && (int) $event->courseid === $proof['courseid'] && (int) $event->relateduserid === $proof['userid']
                && !$DB->record_exists('user_enrolments', ['id' => $id])) {
            self::apply_committed_removal($proof['courseid'], $proof['generation'], (int) $event->userid ?: null);
        }
    }

    /**
     * До commit фиксирует действующее поколение для доказанного удаления назначения.
     *
     * @param role_unassigned $event Нативное событие снятия роли.
     */
    public static function capture_role_removal(role_unassigned $event): void {
        $id = (int) ($event->other['id'] ?? 0);
        $level = (int) $event->contextlevel;
        if ($event->is_restored() || $id < 1 || !in_array($level, [CONTEXT_SYSTEM, CONTEXT_COURSECAT, CONTEXT_COURSE], true)) {
            return;
        }
        $role = $event->get_record_snapshot('role_assignments', $id);
        if (!$role || (int) $role->contextid !== (int) $event->contextid
                || (int) $role->userid !== (int) $event->relateduserid || (int) $role->roleid !== (int) $event->objectid) {
            return;
        }
        $courses = [];
        $candidates = $level === CONTEXT_COURSE ? [(int) $event->courseid] : self::appointment_courses((int) $role->userid);
        foreach ($candidates as $courseid) {
            $generation = self::removed_appointment_generation((int) $courseid, $role);
            if ($generation !== null) {
                $courses[(int) $courseid] = $generation;
            }
        }
        if ($courses !== []) {
            self::$removedroles ??= new \WeakMap();
            self::$removedroles[$event] = compact('id', 'courses');
        }
    }

    /**
     * Потребляет доказательство только после commit и повторно проверяет удаление самой записи.
     *
     * @param role_unassigned $event Подтверждённое снятие роли.
     */
    public static function role_removed(role_unassigned $event): void {
        global $DB;
        $proof = self::$removedroles[$event] ?? null;
        if ($proof === null || $event->is_restored()) {
            return;
        }
        unset(self::$removedroles[$event]);
        $DB->mark_tables_for_primary('role_assignments');
        if ($DB->record_exists('role_assignments', ['id' => $proof['id']])) {
            return;
        }
        foreach ($proof['courses'] as $courseid => $generation) {
            self::apply_committed_removal($courseid, $generation, (int) $event->userid ?: null);
        }
    }

    /**
     * Выбирает курсы кандидата с включённой настройкой для снятия роли предка.
     *
     * @param int $userid Субъект снятия назначения.
     * @return array<int,int|string> Курсы с существующим зачислением.
     */
    private static function appointment_courses(int $userid): array {
        global $DB;
        $DB->mark_tables_for_primary('smoothlingua_coursecfg', 'user_enrolments', 'enrol');
        return $DB->get_fieldset_sql(
            'SELECT DISTINCT cfg.courseid FROM {smoothlingua_coursecfg} cfg
              JOIN {enrol} e ON e.courseid = cfg.courseid
              JOIN {user_enrolments} ue ON ue.enrolid = e.id AND ue.userid = :userid
             WHERE cfg.teacherreviewenabled = 1 ORDER BY cfg.courseid',
            ['userid' => $userid],
        );
    }

    /**
     * Подтверждает, что роль составляла номинальное назначение в курсе наблюдаемого поколения.
     *
     * @param int $courseid Курс.
     * @param \stdClass $role Снимок снятой роли.
     * @return int|null Доказанное поколение включённой настройки.
     */
    private static function removed_appointment_generation(int $courseid, \stdClass $role): ?int {
        $generation = self::active_teacher_generation($courseid);
        $context = $generation === null ? false : course::instance($courseid, IGNORE_MISSING);
        if ($context === false || !in_array((int) $role->contextid, array_map('intval', $context->get_parent_context_ids(true)), true)
                || !self::qualifying_role((int) $role->roleid, $context)
                || !self::has_enrolment($courseid, (int) $role->userid)) {
            return null;
        }
        return $generation;
    }

    /**
     * Сохраняет точное подтверждённое намерение, если курс занят.
     *
     * @param int $courseid Курс.
     * @param int $teachergeneration Поколение в момент доказанного снятия.
     * @param int|null $actorid Инициатор.
     */
    private static function apply_committed_removal(int $courseid, int $teachergeneration, ?int $actorid): void {
        if (!self::disable_teacher_after_removal($courseid, $teachergeneration, $actorid)) {
            reconcile_reviews::queue_teacher_removal($courseid, $teachergeneration, $actorid);
        }
    }

    /**
     * Сверяет номинальный состав и исходное поколение под общей блокировкой.
     *
     * @param int $courseid Курс.
     * @param int $teachergeneration Поколение, сохранённое при доказанном снятии.
     * @param int|null $actorid Инициатор.
     * @return bool Переход завершён либо доказательство окончательно неприменимо.
     */
    public static function disable_teacher_after_removal(int $courseid, int $teachergeneration, ?int $actorid): bool {
        if (self::active_teacher_generation($courseid) !== $teachergeneration) {
            return true;
        }
        $lock = deletion_fence::lock_course($courseid, 0, 60);
        if ($lock === false) {
            return false;
        }
        try {
            $context = course::instance($courseid, IGNORE_MISSING);
            $record = self::record($courseid);
            if ($context !== false && self::live_course($courseid) && !empty($record->teacherreviewenabled)
                    && (int) $record->teacherreviewgeneration === $teachergeneration && !self::has_appointment($context)) {
                self::write_fenced($courseid, (bool) $record->peerreviewenabled, false, $actorid);
            }
            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Читает поколение ещё действующего включённого учительского режима.
     *
     * @param int $courseid Курс.
     * @return int|null Поколение при наличии режима.
     */
    private static function active_teacher_generation(int $courseid): ?int {
        $record = self::record($courseid);
        return !empty($record->teacherreviewenabled) && self::live_course($courseid)
            ? (int) $record->teacherreviewgeneration : null;
    }

    /**
     * Проверяет фактическое присутствие роли у зачисленного пользователя.
     *
     * @param course $context Контекст курса.
     * @param int|null $userid При необходимости ограничение одним пользователем.
     * @return bool Есть ли назначение.
     */
    private static function has_appointment(course $context, ?int $userid = null): bool {
        global $DB;
        $DB->mark_tables_for_primary('user', 'role_assignments', 'role_capabilities', 'user_enrolments', 'enrol');
        [$contextsql, $params] = $DB->get_in_or_equal($context->get_parent_context_ids(true), SQL_PARAMS_NAMED, 'ancestor');
        $params += ['courseid' => $context->instanceid, 'guest' => (int) (guest_user()->id ?? 0)];
        $usersql = '';
        if ($userid !== null) {
            $usersql = 'AND u.id = :userid';
            $params['userid'] = $userid;
        }
        $ids = $DB->get_fieldset_sql(
            "SELECT DISTINCT ra.roleid FROM {role_assignments} ra
              JOIN {user} u ON u.id = ra.userid
              JOIN {user_enrolments} ue ON ue.userid = u.id
              JOIN {enrol} e ON e.id = ue.enrolid
             WHERE e.courseid = :courseid AND u.deleted = 0 AND u.id <> :guest AND ra.contextid $contextsql $usersql",
            $params,
        );
        foreach ($ids as $roleid) {
            if (self::qualifying_role((int) $roleid, $context)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Проверяет действительность участника и наличие хотя бы одного зачисления.
     *
     * @param int $courseid Курс.
     * @param int $userid Пользователь.
     * @return bool Доказана ли связь с курсом.
     */
    private static function has_enrolment(int $courseid, int $userid): bool {
        global $DB;
        $DB->mark_tables_for_primary('user', 'user_enrolments', 'enrol');
        return $userid > 0 && $userid !== (int) (guest_user()->id ?? 0) && $DB->record_exists_sql(
            'SELECT 1 FROM {user} u
              JOIN {user_enrolments} ue ON ue.userid = u.id
              JOIN {enrol} e ON e.id = ue.enrolid
             WHERE u.id = :userid AND u.deleted = 0 AND e.courseid = :courseid',
            ['userid' => $userid, 'courseid' => $courseid],
        );
    }

    /**
     * Проверяет допуск конкретной назначенной роли на уровне курса.
     *
     * @param int $roleid Роль.
     * @param course $context Курс.
     * @return bool Даёт ли роль назначение преподавателя.
     */
    private static function qualifying_role(int $roleid, course $context): bool {
        global $DB;
        $DB->mark_tables_for_primary('role_capabilities');
        $permissions = role_context_capabilities($roleid, $context, self::APPOINTMENT);
        return (int) ($permissions[self::APPOINTMENT] ?? CAP_INHERIT) === CAP_ALLOW;
    }

    /**
     * Проверяет существование курса и право явного инициатора.
     *
     * @param course $context Контекст уже идентифицированного курса.
     * @param int $actorid Субъект настройки.
     */
    private static function authorize(course $context, int $actorid): void {
        if (!self::live_course((int) $context->instanceid)) {
            self::failed($context, $actorid, 'stale');
            throw new \moodle_exception('invalidcourseid');
        }
        try {
            require_capability('mod/smoothlingua:managereviewsettings', $context, $actorid);
        } catch (\required_capability_exception $failure) {
            self::failed($context, $actorid, 'denied');
            throw $failure;
        }
    }

    /**
     * Проверяет существование курса, исключая начатое штатное удаление.
     *
     * @param int $courseid Курс.
     * @return bool Можно ли изменять настройки.
     */
    private static function live_course(int $courseid): bool {
        global $DB;
        $DB->mark_tables_for_primary('course');
        $course = $DB->get_record('course', ['id' => $courseid], 'id,deletioninprogress');
        return $courseid !== SITEID && $course !== false && empty($course->deletioninprogress);
    }

    /**
     * Регистрирует отказ настройки в доказанном контексте.
     *
     * @param course $context Проверенный контекст курса.
     * @param int $actorid Инициатор.
     * @param string $reason Код отказа.
     */
    private static function failed(course $context, int $actorid, string $reason): void {
        review_action_failed::create([
            'context' => $context, 'userid' => $actorid,
            'other' => ['operation' => 'settings', 'kind' => 'work', 'reason' => $reason],
        ])->trigger();
    }

    /**
     * Загружает только состояние переключателей и поколения.
     *
     * @param int $courseid Курс.
     * @return \stdClass|false Запись настроек при её наличии.
     */
    private static function record(int $courseid): \stdClass|false {
        global $DB;
        $DB->mark_tables_for_primary('smoothlingua_coursecfg');
        return $DB->get_record('smoothlingua_coursecfg', ['courseid' => $courseid],
            'id,peerreviewenabled,teacherreviewenabled,reviewepoch,teacherreviewgeneration');
    }
}
