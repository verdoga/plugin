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

namespace mod_smoothlingua;

use core\event\base;
use core\event\course_content_deleted;
use mod_smoothlingua\local\assignment\peer_rules;
use mod_smoothlingua\task\reconcile_assignments;
use core\event\course_deleted;
use core\event\course_module_deleted;
use core\event\course_section_deleted;
use mod_smoothlingua\local\content\cleanup;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\import\workflow;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\review_erasure;
use mod_smoothlingua\task\reconcile_reviews;
use moodle_exception;
use Throwable;

/**
 * Завершает уборку плагина после подтверждённого удаления в Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class observer {
    /** @var int Предел кандидатов каждого вида при обработке событий Moodle. */
    private const int EVENT_ROW_LIMIT = 64;

    /** @var int Срок короткой блокировки курса для ремонта привязок. */
    private const int LOCK_LIFETIME = 15;

    /**
     * Ставит сверку подтверждённых изменений источников состава и полномочий Moodle.
     *
     * @param base $event Событие после подтверждения транзакции Core.
     */
    public static function assignment_sources_changed(base $event): void {
        global $DB;
        if ($event->is_restored() || $DB->is_transaction_started()) {
            return;
        }
        $name = $event->get_data()['eventname'];
        $level = (int) $event->contextlevel;
        $courseid = $level >= CONTEXT_COURSE ? self::positive_id($event->courseid) : 0;
        $cmid = $level === CONTEXT_MODULE ? self::positive_id($event->contextinstanceid) : 0;
        if ($level === CONTEXT_MODULE) {
            $sql = "SELECT 1 FROM {course_modules} cm
                      JOIN {modules} m ON m.id = cm.module
                     WHERE cm.id = :cmid AND cm.course = :courseid AND m.name = 'smoothlingua'";
            if (!$DB->record_exists_sql($sql, ['cmid' => $cmid, 'courseid' => $courseid])) {
                return;
            }
        }
        $shortname = substr($name, strrpos($name, '\\') + 1);
        $groupid = match ($shortname) {
            'group_member_added', 'group_member_removed', 'group_deleted', 'group_updated' => self::positive_id($event->objectid),
            'grouping_group_assigned', 'grouping_group_unassigned' => self::positive_id($event->other['groupid'] ?? null),
            default => 0,
        };
        $userid = match ($shortname) {
            'user_enrolment_created', 'user_enrolment_updated', 'user_enrolment_deleted', 'role_assigned', 'role_unassigned'
                => self::positive_id($event->relateduserid),
            'user_updated', 'user_deleted' => self::positive_id($event->objectid),
            default => 0,
        };
        $categoryid = $level === CONTEXT_COURSECAT ? self::positive_id($event->contextinstanceid) : 0;
        $actorid = self::positive_id($event->userid);
        self::review_sources_changed($event);
        reconcile_assignments::queue($courseid, $groupid, $userid, $categoryid, $actorid, cmid: $cmid);
        if ($courseid > 0 && in_array($shortname, ['course_updated', 'course_module_updated'], true)) {
            // Смена группового режима затрагивает и цели без действующего состава.
            reconcile_assignments::queue($courseid, 0, 0, 0, $actorid, cmid: $cmid, refresh: true);
        }
    }

    /**
     * Ставит сверку ручной очереди по фактической области события.
     *
     * @param base $event Подтверждённое событие Moodle или SmoothLingua.
     */
    public static function review_sources_changed(base $event): void {
        global $DB;
        if ($event->is_restored() || $DB->is_transaction_started()) {
            return;
        }
        $actorid = self::positive_id($event->userid) ?: null;
        $level = (int) $event->contextlevel;
        $courseid = $level >= CONTEXT_COURSE ? self::positive_id($event->courseid) : 0;
        $cmid = $level === CONTEXT_MODULE ? self::positive_id($event->contextinstanceid) : null;
        if ($cmid !== null && !$DB->record_exists_sql(
            "SELECT 1 FROM {course_modules} cm JOIN {modules} m ON m.id = cm.module
              WHERE cm.id = :cmid AND cm.course = :courseid AND m.name = 'smoothlingua'",
            ['cmid' => $cmid, 'courseid' => $courseid],
        )) {
            return;
        }
        if ($event instanceof \core\event\role_unassigned) {
            course_settings::role_removed($event);
        }
        if ($event instanceof \core\event\user_enrolment_deleted) {
            course_settings::enrolment_removed($event);
        }
        $conditions = "state IN ('open', 'blocked')";
        $params = [];
        if ($courseid > 0) {
            $conditions .= ' AND courseid = :courseid';
            $params['courseid'] = $courseid;
        }
        if ($cmid !== null) {
            $conditions .= ' AND cmid = :cmid';
            $params['cmid'] = $cmid;
        }
        if (!$DB->record_exists_select('smoothlingua_reviewwork', $conditions, $params)) {
            return;
        }
        if ($level === CONTEXT_COURSECAT) {
            reconcile_reviews::queue_category((int) $event->contextinstanceid, $actorid);
            return;
        }
        reconcile_reviews::queue($courseid, $cmid, $actorid);
    }

    /**
     * Завершает удаление точного экземпляра после исчезновения модуля и его контекста.
     *
     * @param course_module_deleted $event Штатное событие удаления модуля.
     */
    public static function course_module_deleted(course_module_deleted $event): void {
        global $DB;

        $courseid = self::positive_id($event->courseid);
        $cmid = self::positive_id($event->objectid);
        $instanceid = self::positive_id($event->other['instanceid'] ?? null);
        if (min($courseid, $cmid, $instanceid) < 1 || $event->is_restored() || $DB->is_transaction_started()
                || ($event->other['modulename'] ?? null) !== 'smoothlingua' || (int) $event->contextlevel !== CONTEXT_MODULE
                || (int) $event->contextinstanceid !== $cmid || $DB->record_exists('course_modules', ['id' => $cmid])
                || $DB->record_exists('context', ['contextlevel' => CONTEXT_MODULE, 'instanceid' => $cmid])) {
            return;
        }

        $cm = $event->get_record_snapshot('course_modules', $cmid);
        $moduleid = self::positive_id($cm->module ?? null);
        if (self::positive_id($cm->id ?? null) !== $cmid || self::positive_id($cm->course ?? null) !== $courseid
                || self::positive_id($cm->instance ?? null) !== $instanceid
                || !$DB->record_exists('modules', ['id' => $moduleid, 'name' => 'smoothlingua'])) {
            return;
        }

        deletion_fence::end_module($courseid, $cmid);
        // Если курс тоже исчез в этой транзакции, курсный обработчик сначала завершит его охват.
        if ($DB->record_exists('course', ['id' => $courseid])
                && $DB->record_exists('smoothlingua', ['id' => $instanceid, 'course' => $courseid, 'deletioncmid' => $cmid])) {
            cleanup::finish_deleted_module($courseid, $cmid, $instanceid);
        }
    }

    /**
     * Завершает удалённые экземпляры и привязки содержимого действующего курса.
     *
     * @param course_content_deleted $event Штатное событие очистки содержимого курса.
     */
    public static function course_content_deleted(course_content_deleted $event): void {
        global $DB;

        $courseid = self::course_event_id($event);
        if ($courseid === 0) {
            return;
        }
        $course = $DB->get_record('course', ['id' => $courseid], 'id, deletioninprogress');
        if ($course === false) {
            return;
        }
        if ((int) $course->deletioninprogress === 0) {
            self::repair_course_links($courseid, self::EVENT_ROW_LIMIT);
        } else if (deletion_fence::owns_course($courseid, null)) {
            // Синхронный владелец курса сохранит охват до удаления самого курса.
            self::finish_course_modules($courseid, self::EVENT_ROW_LIMIT);
        }
    }

    /**
     * Отменяет публикацию в удалённом курсе и запускает уборку оставшихся связей.
     *
     * @param course_deleted $event Штатное событие удаления курса.
     */
    public static function course_deleted(course_deleted $event): void {
        global $DB;

        $courseid = self::course_event_id($event);
        if ($courseid === 0 || $DB->record_exists('course', ['id' => $courseid])
                || $DB->record_exists('context', ['contextlevel' => CONTEXT_COURSE, 'instanceid' => $courseid])) {
            return;
        }

        deletion_fence::end_course($courseid);
        try {
            workflow::cancel_for_deleted_course($courseid);
        } catch (moodle_exception $exception) {
            if ($exception->errorcode !== 'importdefer_lock') {
                throw $exception;
            }
            // Ссылка занятого задания остаётся сигналом для фонового восстановления.
        }

        self::repair_course_links($courseid, self::EVENT_ROW_LIMIT);
    }

    /**
     * Отвязывает физический раздел, используя его ID и курс-владелец.
     *
     * @param course_section_deleted $event Штатное событие удаления раздела.
     */
    public static function course_section_deleted(course_section_deleted $event): void {
        global $DB;

        $courseid = self::positive_id($event->courseid);
        $sectionid = self::positive_id($event->objectid);
        if (min($courseid, $sectionid) < 1 || $event->is_restored() || $DB->is_transaction_started()
                || (int) $event->contextlevel !== CONTEXT_COURSE || (int) $event->contextinstanceid !== $courseid
                || $DB->record_exists('course_sections', ['id' => $sectionid])) {
            return;
        }
        $section = $event->get_record_snapshot('course_sections', $sectionid);
        if (self::positive_id($section->id ?? null) !== $sectionid || self::positive_id($section->course ?? null) !== $courseid) {
            return;
        }
        $course = $DB->get_record('course', ['id' => $courseid], 'id, deletioninprogress');
        if ($course === false || !empty($course->deletioninprogress)) {
            return;
        }
        self::repair_course_links($courseid, self::EVENT_ROW_LIMIT, $sectionid);
    }

    /**
     * Обрабатывает порцию доказанно устаревших связей курса из события или восстановления.
     *
     * @param int $courseid Курс, выбранный по устойчивым признакам в БД.
     * @param int $rowlimit Максимум кандидатов каждого вида.
     * @param int|null $sectionid ID подтверждённо удалённого раздела.
     * @return bool Все выбранные связи обработаны и оставшихся кандидатов нет.
     */
    public static function repair_course_links(int $courseid, int $rowlimit, ?int $sectionid = null): bool {
        global $DB;

        if (min($courseid, $rowlimit) < 1 || $DB->is_transaction_started()) {
            return false;
        }
        $modulesfinished = self::finish_course_modules($courseid, $rowlimit);
        $lock = deletion_fence::lock_course($courseid, 0, self::LOCK_LIFETIME);
        if ($lock === false) {
            return false;
        }
        try {
            return self::repair_locked_course_links($courseid, $rowlimit, $sectionid) && $modulesfinished;
        } finally {
            $lock->release();
        }
    }

    /**
     * Подтверждает принадлежность события курсу по контексту и снимку Moodle.
     *
     * @param course_content_deleted|course_deleted $event Штатное событие удаления курса или его содержимого.
     * @return int Идентификатор подтверждённого курса либо ноль.
     */
    private static function course_event_id(course_content_deleted|course_deleted $event): int {
        global $DB;

        $courseid = self::positive_id($event->courseid);
        if ($courseid === 0 || self::positive_id($event->objectid) !== $courseid || $event->is_restored()
                || $DB->is_transaction_started() || (int) $event->contextlevel !== CONTEXT_COURSE
                || (int) $event->contextinstanceid !== $courseid) {
            return 0;
        }
        $course = $event->get_record_snapshot('course', $courseid);
        return self::positive_id($course->id ?? null) === $courseid ? $courseid : 0;
    }

    /**
     * Принимает идентификаторы Moodle из PHP и из результата DML.
     *
     * @param mixed $value Значение поля события.
     * @return int Положительный целочисленный ID либо ноль.
     */
    private static function positive_id(mixed $value): int {
        if (!is_int($value) && (!is_string($value) || (string) (int) $value !== $value)) {
            return 0;
        }
        return max(0, (int) $value);
    }

    /**
     * Завершает только сохранённые маркеры, у которых исчезли точный CM и все его контексты.
     *
     * @param int $courseid Курс экземпляров.
     * @param int $rowlimit Максимум экземпляров для отдельной блокировки курса и урока.
     * @return bool В курсе больше нет пригодных для завершения маркеров.
     */
    private static function finish_course_modules(int $courseid, int $rowlimit): bool {
        global $DB;

        $sql = 'SELECT s.id, s.deletioncmid
                  FROM {smoothlingua} s
                 WHERE s.course = :courseid AND s.deletioncmid > 0
                   AND NOT EXISTS (SELECT 1 FROM {course_modules} cm WHERE cm.id = s.deletioncmid)
                   AND NOT EXISTS (SELECT 1 FROM {context} cx
                                    WHERE cx.contextlevel = :modulelevel AND cx.instanceid = s.deletioncmid)';
        $params = ['courseid' => $courseid, 'modulelevel' => CONTEXT_MODULE];
        $instances = $DB->get_records_sql("$sql ORDER BY s.id", $params, 0, $rowlimit);
        foreach ($instances as $instance) {
            cleanup::finish_deleted_module($courseid, (int) $instance->deletioncmid, (int) $instance->id);
        }
        return $instances === [] || !$DB->record_exists_sql($sql, $params);
    }

    /**
     * Ремонтирует собственные настройки и привязки одной транзакцией под блокировкой курса.
     *
     * @param int $courseid Курс привязок.
     * @param int $rowlimit Максимум записей каждого вида.
     * @param int|null $sectionid ID подтверждённо удалённого раздела.
     * @return bool Не осталось кандидатов на следующую порцию.
     */
    private static function repair_locked_course_links(int $courseid, int $rowlimit, ?int $sectionid): bool {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $reviewsfinished = true;
            if (!$DB->record_exists('course', ['id' => $courseid])) {
                $reviewsfinished = review_erasure::orphaned_course_fenced($courseid, $rowlimit);
                peer_rules::delete_course($courseid);
                $DB->delete_records('smoothlingua_coursecfg', ['courseid' => $courseid]);
                $peerfinished = true;
            } else {
                if ($sectionid !== null && !$DB->record_exists('course_sections', ['id' => $sectionid])) {
                    peer_rules::delete_section($courseid, $sectionid);
                    reconcile_reviews::queue($courseid, null, null);
                }
                $peerfinished = self::remove_dangling_peer_sections($courseid, $rowlimit);
            }
            $scopesfinished = self::remove_dangling_scopes($courseid, $rowlimit);
            $plansfinished = self::detach_dangling_plan_scopes($courseid, $rowlimit);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
        return $reviewsfinished && $peerfinished && $scopesfinished && $plansfinished;
    }

    /**
     * Снимает правила разделов, которых больше нет в Moodle, после пропущенного события удаления.
     *
     * @param int $courseid Курс под блокировкой.
     * @param int $rowlimit Максимум разделов за порцию.
     * @return bool Все исчезнувшие разделы обработаны.
     */
    private static function remove_dangling_peer_sections(int $courseid, int $rowlimit): bool {
        global $DB;
        $sql = "SELECT DISTINCT p.scopeid
                  FROM {smoothlingua_peerrule} p
                 WHERE p.courseid = :courseid AND p.scopekind = :sectionkind
                   AND NOT EXISTS (SELECT 1 FROM {course_sections} cs WHERE cs.id = p.scopeid)";
        $params = ['courseid' => $courseid, 'sectionkind' => 'section'];
        $sections = $DB->get_records_sql("$sql ORDER BY p.scopeid", $params, 0, $rowlimit);
        foreach (array_keys($sections) as $sectionid) {
            peer_rules::delete_section($courseid, (int) $sectionid);
        }
        if ($sections !== []) {
            reconcile_reviews::queue($courseid, null, null);
        }
        return count($sections) < $rowlimit || !$DB->record_exists_sql($sql, $params);
    }

    /**
     * Удаляет доказанно устаревшие привязки и отдельно проверяет ставших доступными родителей.
     *
     * @param int $courseid Курс привязок.
     * @param int $rowlimit Максимум удаляемых привязок.
     * @return bool Не осталось кандидатов на следующую порцию.
     */
    private static function remove_dangling_scopes(int $courseid, int $rowlimit): bool {
        global $DB;

        $subsectionmoved = self::subsection_moved_sql();
        $sql = "SELECT s.id
                  FROM {smoothlingua_scope} s
             LEFT JOIN {course} c ON c.id = s.courseid
             LEFT JOIN {course_sections} cs ON cs.id = s.sectionid AND cs.course = s.courseid
             LEFT JOIN {smoothlingua_scope} p ON p.id = s.parentid AND p.courseid = s.courseid
             LEFT JOIN {course_sections} ps ON ps.id = p.sectionid AND ps.course = s.courseid
                 WHERE s.courseid = :courseid
                   AND (c.id IS NULL OR cs.id IS NULL OR (s.parentid IS NOT NULL AND ps.id IS NULL)
                        OR (s.kind = :sectionkind AND (s.parentid IS NULL OR ($subsectionmoved))))
                   AND NOT EXISTS (SELECT 1 FROM {smoothlingua_scope} child
                                    WHERE child.parentid = s.id AND child.courseid = s.courseid AND child.id <> s.id)";
        $params = [
            'courseid' => $courseid,
            'sectionkind' => 'section',
            'subsection' => 'subsection',
            'component' => 'mod_subsection',
        ];
        do {
            $scopes = $DB->get_records_sql("$sql ORDER BY s.id", $params, 0, $rowlimit);
            if ($scopes === []) {
                return true;
            }
            self::detach_and_delete_scopes($courseid, array_keys($scopes));
            $rowlimit -= count($scopes);
        } while ($rowlimit > 0);
        return !$DB->record_exists_sql($sql, $params);
    }

    /**
     * Проверяет смену физического родителя по единственному владельцу делегированного раздела.
     *
     * @return string Предикат для текущего раздела cs и записанного родителя ps.
     */
    private static function subsection_moved_sql(): string {
        return 'cs.component = :component
                AND EXISTS (SELECT 1 FROM {subsection} sub
                              JOIN {course_modules} cm ON cm.instance = sub.id AND cm.course = sub.course
                              JOIN {modules} m ON m.id = cm.module AND m.name = :subsection
                             WHERE sub.id = cs.itemid AND sub.course = cs.course AND cm.section <> ps.id
                               AND NOT EXISTS (SELECT 1 FROM {course_modules} othercm
                                                WHERE othercm.module = cm.module AND othercm.instance = cm.instance
                                                  AND othercm.id <> cm.id))
                AND NOT EXISTS (SELECT 1 FROM {course_sections} othercs
                                 WHERE othercs.component = cs.component AND othercs.itemid = cs.itemid AND othercs.id <> cs.id)';
    }

    /**
     * Снимает ссылки на точные удаляемые привязки, сохраняя физические места уроков.
     *
     * @param int $courseid Курс привязок.
     * @param int[] $scopeids Идентификаторы проверенных привязок без дочерних записей этого курса.
     */
    private static function detach_and_delete_scopes(int $courseid, array $scopeids): void {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal($scopeids, SQL_PARAMS_NAMED);
        $params['courseid'] = $courseid;
        $DB->set_field_select('smoothlingua_lesson', 'scopeid', null, "courseid = :courseid AND scopeid $insql", $params);
        $DB->set_field_select(
            'smoothlingua_imp_scope',
            'scopeid',
            null,
            "scopeid $insql AND importid IN (SELECT id FROM {smoothlingua_import} WHERE courseid = :courseid)",
            $params,
        );
        $DB->delete_records_select('smoothlingua_scope', "courseid = :courseid AND id $insql", $params);
    }

    /**
     * Снимает независимо исчезнувший физический раздел и ссылку на исчезнувшую привязку плана.
     *
     * @param int $courseid Курс заданий, сохраняемый до завершения уборки связей.
     * @param int $rowlimit Максимум строк плана для изменения.
     * @return bool Не осталось кандидатов на следующую порцию.
     */
    private static function detach_dangling_plan_scopes(int $courseid, int $rowlimit): bool {
        global $DB;

        $missingsection = 'p.sectionid IS NOT NULL AND cs.id IS NULL';
        $missingscope = 'p.scopeid IS NOT NULL AND s.id IS NULL';
        $sql = "SELECT p.id, CASE WHEN $missingsection THEN 1 ELSE 0 END AS detachsection,
                             CASE WHEN $missingscope THEN 1 ELSE 0 END AS detachscope
                  FROM {smoothlingua_imp_scope} p
                  JOIN {smoothlingua_import} j ON j.id = p.importid
             LEFT JOIN {course_sections} cs ON cs.id = p.sectionid AND cs.course = j.courseid
             LEFT JOIN {smoothlingua_scope} s ON s.id = p.scopeid
                 WHERE j.courseid = :courseid AND (($missingsection) OR ($missingscope))";
        $params = ['courseid' => $courseid];
        $plans = $DB->get_records_sql("$sql ORDER BY p.id", $params, 0, $rowlimit);
        foreach ($plans as $plan) {
            $changes = ['id' => $plan->id];
            if ((int) $plan->detachsection === 1) {
                $changes['sectionid'] = null;
            }
            if ((int) $plan->detachscope === 1) {
                $changes['scopeid'] = null;
            }
            $DB->update_record('smoothlingua_imp_scope', $changes);
        }
        return count($plans) < $rowlimit || !$DB->record_exists_sql($sql, $params);
    }
}
