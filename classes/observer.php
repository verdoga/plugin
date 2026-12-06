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

use mod_smoothlingua\local\import\workflow;
use moodle_exception;
use Throwable;

/**
 * Убирает связи плагина с удалёнными курсами и разделами Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class observer {
    /** @var int Максимальное число идентификаторов привязок в одной выборке. */
    private const int SCOPE_BATCH_SIZE = 64;

    /**
     * Запрещает публикацию в удалённом курсе и убирает его связи с журналом.
     *
     * @param \core\event\course_deleted $event Штатное событие удаления курса.
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;

        $courseid = (int) $event->objectid;
        if ($courseid <= 0 || $courseid !== (int) $event->courseid || $DB->record_exists('course', ['id' => $courseid])) {
            return;
        }

        try {
            workflow::cancel_for_deleted_course($courseid);
        } catch (moodle_exception $exception) {
            if ($exception->errorcode !== 'importdefer_lock') {
                throw $exception;
            }
            // Ссылка занятого задания остаётся сигналом для фонового восстановления.
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            self::detach_plan_scopes($courseid);
            self::delete_scopes($courseid);
            self::detach_course_history($courseid);
            $DB->delete_records('smoothlingua_coursecfg', ['courseid' => $courseid]);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Отвязывает физический раздел, используя его ID и курс-владелец.
     *
     * @param \core\event\course_section_deleted $event Штатное событие удаления раздела.
     */
    public static function course_section_deleted(\core\event\course_section_deleted $event): void {
        global $DB;

        $courseid = (int) $event->courseid;
        $sectionid = (int) $event->objectid;
        if ($courseid <= 0 || $sectionid <= 0 || $DB->record_exists('course_sections', ['id' => $sectionid])) {
            return;
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            self::detach_plan_scopes($courseid, $sectionid);
            self::delete_scopes($courseid, $sectionid);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Сохраняет строки плана, обнуляя связи с удалённым размещением.
     *
     * @param int $courseid Курс заданий.
     * @param int|null $sectionid Раздел или null при удалении всего курса.
     */
    private static function detach_plan_scopes(int $courseid, ?int $sectionid = null): void {
        global $DB;

        $select = 'importid IN (SELECT id FROM {smoothlingua_import} WHERE courseid = :courseid)';
        $params = ['courseid' => $courseid];
        if ($sectionid !== null) {
            $select .= ' AND sectionid = :sectionid';
            $params['sectionid'] = $sectionid;
        }

        $DB->set_field_select('smoothlingua_imp_scope', 'scopeid', null, "$select AND scopeid IS NOT NULL", $params);
        $DB->set_field_select('smoothlingua_imp_scope', 'sectionid', null, "$select AND sectionid IS NOT NULL", $params);
    }

    /**
     * Удаляет привязки и отвязывает от них уроки, планы и сохранившиеся подразделы.
     *
     * @param int $courseid Курс привязок.
     * @param int|null $sectionid Раздел или null при удалении всего курса.
     */
    private static function delete_scopes(int $courseid, ?int $sectionid = null): void {
        global $DB;

        $conditions = ['courseid' => $courseid];
        if ($sectionid !== null) {
            $conditions['sectionid'] = $sectionid;
        }
        do {
            $scopes = $DB->get_records('smoothlingua_scope', $conditions, 'id ASC', 'id', 0, self::SCOPE_BATCH_SIZE);
            if ($scopes === []) {
                return;
            }
            $scopeids = array_keys($scopes);
            [$insql, $params] = $DB->get_in_or_equal($scopeids, SQL_PARAMS_NAMED);
            $DB->set_field_select('smoothlingua_imp_scope', 'scopeid', null, "scopeid $insql", $params);
            $DB->set_field_select('smoothlingua_lesson', 'scopeid', null, "scopeid $insql", $params);
            $DB->set_field_select('smoothlingua_scope', 'parentid', null, "parentid $insql", $params);
            $DB->delete_records_list('smoothlingua_scope', 'id', $scopeids);
        } while (count($scopes) === self::SCOPE_BATCH_SIZE);
    }

    /**
     * Отвязывает исчезнувшие объекты и сохраняет ссылки на данные для уборки задания.
     *
     * @param int $courseid Удалённый курс.
     */
    private static function detach_course_history(int $courseid): void {
        global $DB;

        $params = ['courseid' => $courseid];
        $owner = 'importid IN (SELECT id FROM {smoothlingua_import} WHERE courseid = :courseid)';
        $targets = [
            'cmid' => 'course_modules',
            'lessonid' => 'smoothlingua_lesson',
            'previouscontentid' => 'smoothlingua_content',
        ];
        foreach ($targets as $field => $table) {
            $reference = '{smoothlingua_imp_lesson}.' . $field;
            $DB->set_field_select(
                'smoothlingua_imp_lesson',
                $field,
                null,
                "$owner AND $field IS NOT NULL AND NOT EXISTS (SELECT 1 FROM {{$table}} t WHERE t.id = $reference)",
                $params,
            );
        }

        $DB->set_field_select(
            'smoothlingua_import',
            'courseid',
            null,
            'courseid = :courseid AND status IN (:done, :failed)',
            $params + ['done' => 'done', 'failed' => 'failed'],
        );
    }
}
