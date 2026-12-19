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

use coding_exception;
use completion_info;
use core\context\course as course_context;
use core\context\module as module_context;
use core_completion\manager as completion_manager;
use core_courseformat\formatactions;
use dml_missing_record_exception;
use dml_multiple_records_exception;
use mod_smoothlingua\local\assignment\reconcile;
use mod_smoothlingua\local\assignment\targets;
use mod_smoothlingua\local\content\publication;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\meeting\erasure;
use mod_smoothlingua\task\reconcile_meetings;
use mod_smoothlingua\task\reconcile_reviews;
use moodle_exception;
use stdClass;

/**
 * Подготавливает штатный элемент Moodle и публикует готовый урок в нём.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class publisher {
    /**
     * Находит либо создаёт элемент для готового урока в транзакции порции под блокировками курса и урока.
     *
     * @param int $importlessonid Идентификатор записи плана урока.
     * @return int Идентификатор Moodle CM для копирования файлов и публикации.
     */
    public static function stage_module(int $importlessonid): int {
        global $DB;

        [$plan, $course] = self::load_target($importlessonid, 'stagecm');
        if ($plan->timepublished !== null) {
            return (int) self::saved_module($plan, 'stagecm')->id;
        }
        if ($plan->mode === 'add') {
            $cm = self::stage_addition($plan, $course);
        } else {
            $cm = self::saved_module($plan, 'stagecm');
            self::require_module_capability('moodle/course:manageactivities', (int) $cm->id, (int) $plan->userid);
        }

        $DB->update_record('smoothlingua_imp_lesson', [
            'id' => $importlessonid,
            'cmid' => $cm->id,
            'createdcm' => (int) ($plan->mode === 'add'),
            'status' => 'publishing',
        ]);
        return (int) $cm->id;
    }

    /**
     * Переключает готовый урок, применяет видимость нового элемента и подтверждает результат в транзакции порции.
     *
     * @param int $importlessonid Идентификатор записи плана урока.
     * @param int $deadlinens Абсолютный дедлайн рабочей порции.
     */
    public static function switch_lesson(int $importlessonid, int $deadlinens): void {
        global $DB;

        [$plan, $course] = self::load_target($importlessonid, 'switchlesson');
        $cm = self::saved_module($plan, 'switchlesson');
        if ($plan->timepublished !== null) {
            return;
        }
        $cmid = (int) $cm->id;
        $userid = (int) $plan->userid;
        $section = null;
        if ($plan->mode === 'add') {
            self::require_addition_capability($course, $userid);
            self::require_module_capability('moodle/course:activityvisibility', $cmid, $userid);
            $section = self::addition_section($plan);
            self::check_staging_module($cm, $section);
        } else {
            self::require_module_capability('moodle/course:manageactivities', $cmid, $userid);
        }

        $withassignments = $DB->record_exists_sql(
            'SELECT 1 FROM {smoothlingua_groupcfg} c JOIN {smoothlingua_node} n ON n.id = c.nodeid WHERE n.lessonid = ?',
            [$plan->lessonid],
        );
        $withmeetings = $DB->record_exists_sql(
            'SELECT 1 FROM {smoothlingua_meetgoal} g JOIN {smoothlingua_meet} m ON m.id = g.meetingid
              WHERE g.cmid = ? AND m.courseid = ?',
            [$cmid, $plan->courseid],
        );
        $displaycm = $withassignments || $withmeetings ? get_fast_modinfo($course, $userid)->get_cm($cmid) : null;
        $before = $displaycm === null ? null : reader::read_display_publication($displaycm, true);
        $current = $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $plan->lessonid]);
        $previousid = publication::switch_current($importlessonid, $cmid);
        $published = $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $plan->lessonid]);
        if ($current !== $published) {
            reconcile_reviews::queue((int) $plan->courseid, $cmid, $userid);
        }
        $after = null;
        $invalidatedareas = [];
        if ($displaycm !== null && $current !== $published) {
            $after = self::switched_publication($displaycm, $plan, $before, $previousid);
            if ($withassignments) {
                $assignmentchanges = reconcile::publication($displaycm, $before, $after, $deadlinens);
                $invalidatedareas = array_column($assignmentchanges['targets'], 'nodeid');
            }
        }
        if ($section !== null) {
            self::apply_visibility($course, $cm, (int) $section->visible);
        }
        if ($current !== $published) {
            if ($withmeetings && $before !== null && $after !== null) {
                self::remove_invalidated_meeting_goals((int) $plan->courseid, $cmid, $before, $after, $invalidatedareas);
            }
            reconcile_meetings::queue(
                (int) $plan->courseid,
                ['kind' => 'module', 'id' => $cmid, 'nodeid' => null],
                'source_publication',
                substr(hash('sha256', 'publication:' . $importlessonid . ':' . $published), 0, 32),
            );
        }
        $DB->update_record('smoothlingua_imp_lesson', [
            'id' => $importlessonid,
            'previouscontentid' => $previousid,
            'timepublished' => time(),
            'status' => 'published',
        ]);
        if ($current !== $published) {
            rebuild_course_cache((int) $plan->courseid, true);
        }
    }

    /**
     * Перечитывает обе стороны переключения под блокировками worker.
     *
     * @param \cm_info $cm Элемент урока.
     * @param stdClass $plan Подтверждённый план.
     * @param array|null $before Прежняя публикация.
     * @param int|null $previousid Вытесненная публикация.
     * @return array Проверенная новая публикация.
     */
    private static function switched_publication(
        \cm_info $cm,
        stdClass $plan,
        ?array $before,
        ?int $previousid,
    ): array {
        $after = reader::read_display_publication($cm, true);
        if ($after === null || $after['lessonid'] !== (int) $plan->lessonid || $after['courseid'] !== (int) $plan->courseid
                || $after['cmid'] !== (int) $cm->id || $after['contentversion'] !== (int) $plan->version
                || $after['sourcekey'] !== $plan->sourcekey) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        if (($before['contentid'] ?? null) !== $previousid) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return $after;
    }

    /**
     * Снимает окончательно утраченные открытые привязки в транзакции публикации.
     *
     * @param int $courseid Курс под блокировкой.
     * @param int $cmid Проверенный элемент урока.
     * @param array $before Прежняя публикация.
     * @param array $after Новая публикация.
     * @param list<int> $invalidatedareas Несовместимые области по сверке назначений.
     */
    private static function remove_invalidated_meeting_goals(
        int $courseid,
        int $cmid,
        array $before,
        array $after,
        array $invalidatedareas,
    ): void {
        $previous = self::published_meeting_goals($before);
        $current = self::published_meeting_goals($after);
        $removed = [];
        $invalidated = array_fill_keys($invalidatedareas, true);
        foreach ($previous as $id => $goal) {
            if (($current[$id] ?? null) !== $goal || isset($invalidated[$goal[1]])) {
                $removed[] = $id;
            }
        }
        erasure::invalidated_goals_fenced($courseid, $cmid, $removed, null, 'source_deleted');
    }

    /**
     * Выделяет осмысленные цели и их общие области по стабильным идентификаторам.
     *
     * @param array $publication Проверенная публикация урока.
     * @return array<int, array{string, int}> Тип цели и корень совместной области.
     */
    private static function published_meeting_goals(array $publication): array {
        if ($publication['format'] === null) {
            return [];
        }
        $areas = targets::areas($publication);
        $targets = targets::from_publication($publication, false);
        $goals = [];
        foreach ($publication['placements'] as $node) {
            $id = (int) $node['nodeid'];
            $owner = $areas[$id]['targetnodeid'] ?? null;
            if ($owner === null || !($targets[$owner]['compatible'] ?? false)) {
                continue;
            }
            if ($node['nodetype'] === 'variants' && $id === $owner) {
                $goals[$id] = ['variants', $owner];
            } else if ($node['nodetype'] === 'task' && $node['speaking'] === true
                    && ($owner === $id ? in_array($targets[$owner]['mode'], ['pair', 'group'], true)
                        : $areas[$id]['branchnodeid'] !== null)) {
                $goals[$id] = ['speaking', $owner];
            }
        }
        return $goals;
    }

    /**
     * Проверяет барьер подготовки, принадлежность плана и курс текущего инициатора.
     *
     * @param int $importlessonid Идентификатор записи плана урока.
     * @param 'stagecm'|'switchlesson' $operation Фаза порции.
     * @return array{stdClass,stdClass} План урока и актуальная запись курса для Moodle.
     */
    private static function load_target(int $importlessonid, string $operation): array {
        global $CFG, $DB, $USER;

        if (!$DB->is_transaction_started()) {
            throw new coding_exception('SmoothLingua publication requires the import worker transaction');
        }
        $DB->mark_tables_for_primary(
            'course', 'course_categories', 'context', 'course_sections', 'course_modules', 'modules', 'subsection',
            'smoothlingua_import', 'smoothlingua_imp_lesson', 'smoothlingua_imp_scope', 'smoothlingua_scope',
            'smoothlingua', 'smoothlingua_lesson', 'smoothlingua_content', 'smoothlingua_node',
            'smoothlingua_groupcfg', 'smoothlingua_meetgoal', 'smoothlingua_meet',
        );
        $sql = "SELECT p.id, p.importid, p.planscopeid, p.lessonid, p.sourcekey, p.version,
                       p.expectedversion, p.status, p.cmid, p.createdcm, p.timeprepared, p.timepublished,
                       i.courseid, i.createdcourse, i.userid, i.mode
                  FROM {smoothlingua_imp_lesson} p
                  JOIN {smoothlingua_import} i ON i.id = p.importid
                 WHERE p.id = :id AND i.phase = 'publishing' AND i.status = 'running'";
        $plan = $DB->get_record_sql($sql, ['id' => $importlessonid]);
        $states = $operation === 'stagecm' ? ['ready', 'publishing', 'published'] : ['publishing', 'published'];
        if ($plan === false || !in_array($plan->status, $states, true)
                || ($plan->timepublished !== null) !== ($plan->status === 'published')
                || $plan->timeprepared === null || $DB->record_exists_select(
                    'smoothlingua_imp_lesson',
                    'importid = :importid AND timeprepared IS NULL',
                    ['importid' => $plan->importid],
                )) {
            throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua');
        }
        $courseid = (int) $plan->courseid;
        $course = $courseid > 0 && $courseid !== SITEID ? $DB->get_record('course', ['id' => $courseid]) : false;
        // Worker устанавливает инициатора и перед каждой порцией перепроверяет его системные права.
        if ((int) $plan->userid <= 0 || (int) $plan->userid !== (int) $USER->id) {
            throw new moodle_exception('importactorunavailable', 'mod_smoothlingua');
        }
        if ($course === false || !choices::can_use_course($course, (int) $plan->userid, !empty($plan->createdcourse))) {
            throw new moodle_exception('importtargetunavailable', 'mod_smoothlingua');
        }
        self::check_content($plan);
        placement::require_course_bounds($courseid, $operation);
        require_once($CFG->dirroot . '/course/modlib.php');
        return [$plan, $course];
    }

    /**
     * Сверяет готовую ревизию и исходный указатель, чтобы не публиковать устаревший план.
     *
     * @param stdClass $plan План урока с режимом и курсом задания.
     */
    private static function check_content(stdClass $plan): void {
        global $DB;

        $version = (int) $plan->version;
        $expected = $plan->expectedversion === null ? null : (int) $plan->expectedversion;
        if ($plan->mode === 'replace') {
            if ($expected === null || $expected < 1 || $expected === PHP_INT_MAX || $version !== $expected + 1) {
                throw new moodle_exception('revisionconflict', 'mod_smoothlingua');
            }
        } else if ($plan->mode !== 'add' || $expected !== null || $version < 1) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $lesson = $DB->get_record('smoothlingua_lesson', [
            'id' => $plan->lessonid, 'courseid' => $plan->courseid, 'sourcekey' => $plan->sourcekey,
        ], 'id,currentcontentid');
        if ($lesson === false) {
            throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
        }
        $contentid = $DB->get_field('smoothlingua_content', 'id', [
            'importlessonid' => $plan->id,
            'lessonid' => $lesson->id,
            'version' => $version,
            'status' => $plan->timepublished === null ? 'ready' : 'published',
        ]);
        if ($contentid === false) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        if ($plan->timepublished !== null) {
            $matches = (int) $lesson->currentcontentid === (int) $contentid;
        } else if ($expected === null) {
            $matches = $lesson->currentcontentid === null;
        } else {
            $matches = $lesson->currentcontentid !== null && $DB->record_exists('smoothlingua_content', [
                'id' => $lesson->currentcontentid, 'lessonid' => $lesson->id, 'version' => $expected, 'status' => 'published',
            ]);
        }
        if (!$matches) {
            throw new moodle_exception('revisionconflict', 'mod_smoothlingua');
        }
    }

    /**
     * Подтверждает принадлежность ранее записанного элемента и его фактическую секцию.
     *
     * @param stdClass $plan План с подтверждённым CM.
     * @param 'stagecm'|'switchlesson' $operation Фаза порции.
     * @return stdClass Действующий CM Moodle в целевом курсе.
     */
    private static function saved_module(stdClass $plan, string $operation): stdClass {
        global $DB;

        $cmid = (int) $plan->cmid;
        if ($cmid <= 0 || (int) $plan->createdcm !== (int) ($plan->mode === 'add')) {
            throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
        }
        $instanceid = (int) $DB->get_field('smoothlingua', 'id', ['lessonid' => $plan->lessonid, 'course' => $plan->courseid]);
        return self::lesson_module($instanceid, (int) $plan->courseid, $operation, $cmid);
    }

    /**
     * Восстанавливает собственный скрытый элемент по ID урока или создаёт его штатным API.
     *
     * @param stdClass $plan План добавления.
     * @param stdClass $course Проверенный курс Moodle.
     * @return stdClass Скрытый CM в подтверждённом месте.
     */
    private static function stage_addition(stdClass $plan, stdClass $course): stdClass {
        global $DB;

        self::require_addition_capability($course, (int) $plan->userid);
        $section = self::addition_section($plan);
        if ($plan->cmid !== null) {
            $cm = self::saved_module($plan, 'stagecm');
        } else {
            $instance = $DB->get_record('smoothlingua', ['lessonid' => $plan->lessonid], 'id,course');
            if ($instance === false) {
                if ($plan->status !== 'ready' || (int) $plan->createdcm !== 0) {
                    throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
                }
                $cm = self::create_module($course, $section, (int) $plan->lessonid, (int) $plan->id);
            } else {
                if ((int) $instance->course !== (int) $course->id) {
                    throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
                }
                $cm = self::lesson_module((int) $instance->id, (int) $course->id, 'stagecm');
            }
        }
        self::check_staging_module($cm, $section);
        return $cm;
    }

    /**
     * Сверяет сохранённое место с физическим разделом Moodle и его делегирующим элементом.
     *
     * @param stdClass $plan План добавления урока с привязкой к месту.
     * @return stdClass Актуальное место в курсе с номером и видимостью.
     */
    private static function addition_section(stdClass $plan): stdClass {
        global $DB;

        $sql = "SELECT p.id, p.kind, p.sectionid, p.parentid, s.kind AS scopekind, s.parentid AS scopeparentid
                  FROM {smoothlingua_imp_scope} p
                  JOIN {smoothlingua_scope} s ON s.id = p.scopeid AND s.sectionid = p.sectionid
                 WHERE p.id = :scopeid AND p.importid = :importid AND s.courseid = :courseid
                   AND p.status IN ('materialized', 'ordered')";
        $scope = $DB->get_record_sql($sql, [
            'scopeid' => $plan->planscopeid, 'importid' => $plan->importid, 'courseid' => $plan->courseid,
        ]);
        if ($scope === false || $scope->scopekind !== ($scope->kind === 'root' ? 'flat' : $scope->kind)) {
            throw new moodle_exception('placementchanged', 'mod_smoothlingua');
        }
        $section = self::physical_section((int) $scope->sectionid, (int) $plan->courseid, 'placementchanged');
        $context = course_context::instance((int) $plan->courseid);
        $userid = (int) $plan->userid;
        if (!placement::can_view_section((bool) $section->visible, $context, $userid)) {
            throw new moodle_exception('importpermissiondenied', 'mod_smoothlingua');
        }
        if ($scope->kind === 'section') {
            self::check_subsection($scope, $section, (int) $plan->importid, $context, $userid);
        } else if (!in_array($scope->kind, ['root', 'unit'], true) || !empty($section->component)
                || ($scope->kind === 'unit' && (int) $section->section === 0)) {
            throw new moodle_exception('placementchanged', 'mod_smoothlingua');
        }
        return $section;
    }

    /**
     * Подтверждает живой Subsection в том же физическом родительском разделе.
     *
     * @param stdClass $scope Подтверждённое место с двумя ссылками на родителя.
     * @param stdClass $section Делегированный физический раздел.
     * @param int $importid Задание, которому принадлежат оба места плана.
     * @param course_context $context Контекст подтверждённого курса.
     * @param int $userid Инициатор импорта.
     */
    private static function check_subsection(
        stdClass $scope,
        stdClass $section,
        int $importid,
        course_context $context,
        int $userid,
    ): void {
        global $DB;

        $sql = "SELECT cm.id, cm.section, cm.visible
                  FROM {subsection} sub
                  JOIN {course_modules} cm ON cm.instance = sub.id AND cm.course = sub.course
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'subsection'
                  JOIN {smoothlingua_imp_scope} p ON p.sectionid = cm.section
                  JOIN {smoothlingua_scope} s ON s.sectionid = cm.section AND s.courseid = cm.course
                 WHERE sub.id = :itemid AND sub.course = :courseid AND cm.deletioninprogress = 0
                   AND p.id = :parentid AND p.importid = :importid AND p.kind IN ('root', 'unit')
                   AND p.status IN ('materialized', 'ordered') AND s.id = :scopeparentid";
        $modules = $section->component === 'mod_subsection' && (int) $section->itemid > 0 ? $DB->get_records_sql($sql, [
            'itemid' => $section->itemid,
            'courseid' => $section->course,
            'parentid' => $scope->parentid,
            'importid' => $importid,
            'scopeparentid' => $scope->scopeparentid,
        ], 0, 2) : [];
        if (count($modules) !== 1) {
            throw new moodle_exception('placementchanged', 'mod_smoothlingua');
        }
        $cm = reset($modules);
        $parent = self::physical_section((int) $cm->section, (int) $section->course, 'placementchanged');
        if (!empty($parent->component) || !self::contains_module($parent, (int) $cm->id)) {
            throw new moodle_exception('placementchanged', 'mod_smoothlingua');
        }
        if (!placement::can_view_section((bool) $parent->visible, $context, $userid)
                || !placement::can_view_subsection_module((bool) $cm->visible, (int) $cm->id, $userid)) {
            throw new moodle_exception('importpermissiondenied', 'mod_smoothlingua');
        }
    }

    /**
     * Возвращает текущее состояние физического раздела данного курса.
     *
     * @param int $sectionid Постоянный ID записи раздела.
     * @param int $courseid Курс проверяемого места.
     * @param string $errorcode Диагноз при исчезновении раздела.
     * @return stdClass Данные места после проверки профильных ограничений курса.
     */
    private static function physical_section(int $sectionid, int $courseid, string $errorcode): stdClass {
        global $DB;

        $section = $DB->get_record(
            'course_sections',
            ['id' => $sectionid, 'course' => $courseid],
            'id,course,section,sequence,visible,component,itemid',
        );
        if ($section === false) {
            throw new moodle_exception($errorcode, 'mod_smoothlingua');
        }
        return $section;
    }

    /**
     * Проверяет обе штатные связи экземпляра, CM и физического раздела.
     *
     * @param int $instanceid Запись SmoothLingua, связанная с уроком.
     * @param int $courseid Целевой курс урока.
     * @param 'stagecm'|'switchlesson' $operation Фаза порции.
     * @param int|null $cmid Сохранённый ID элемента, если он уже подтверждён.
     * @return stdClass Актуальный элемент Moodle.
     */
    private static function lesson_module(int $instanceid, int $courseid, string $operation, ?int $cmid = null): stdClass {
        try {
            $cm = get_coursemodule_from_instance('smoothlingua', $instanceid, $courseid, false, MUST_EXIST);
        } catch (dml_missing_record_exception | dml_multiple_records_exception) {
            throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
        }
        if (($cmid !== null && (int) $cm->id !== $cmid) || (int) $cm->course !== $courseid
                || !empty($cm->deletioninprogress)) {
            throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
        }
        $section = self::physical_section((int) $cm->section, $courseid, 'lessontargetchanged');
        self::require_capacity($section, $operation, 0);
        if (!self::contains_module($section, (int) $cm->id)) {
            throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
        }
        return $cm;
    }

    /**
     * Проверяет, что CM числится в штатной последовательности секции.
     *
     * @param stdClass $section Физический раздел Moodle.
     * @param int $cmid Идентификатор элемента.
     * @return bool Есть ли CM в секции.
     */
    private static function contains_module(stdClass $section, int $cmid): bool {
        return in_array((string) $cmid, explode(',', (string) $section->sequence), true);
    }

    /**
     * Проверяет место и скрытое состояние подготовленного элемента перед публикацией.
     *
     * @param stdClass $cm Подготовленный элемент Moodle.
     * @param stdClass $section Подтверждённое место добавления.
     */
    private static function check_staging_module(stdClass $cm, stdClass $section): void {
        if ((int) $cm->section !== (int) $section->id) {
            throw new moodle_exception('placementchanged', 'mod_smoothlingua');
        }
        if ((int) $cm->visible !== 0) {
            throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет разрешение автора на добавление включённого модуля в данном курсе.
     *
     * @param stdClass $course Курс Moodle.
     * @param int $userid Идентификатор инициатора задания.
     */
    private static function require_addition_capability(stdClass $course, int $userid): void {
        global $USER;

        require_capability('mod/smoothlingua:addinstance', course_context::instance((int) $course->id), $userid);
        if (!\core\plugininfo\mod::get_enabled_plugin('smoothlingua')) {
            throw new moodle_exception('importcourseformatunsupported', 'mod_smoothlingua');
        }
        if (!course_allowed_module($course, 'smoothlingua', $USER)) {
            throw new moodle_exception('importpermissiondenied', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет право автора в контексте фактического элемента Moodle.
     *
     * @param string $capability Право, нужное для операции с элементом.
     * @param int $cmid Идентификатор подтверждённого CM.
     * @param int $userid Идентификатор инициатора задания.
     */
    private static function require_module_capability(string $capability, int $cmid, int $userid): void {
        $context = module_context::instance($cmid, IGNORE_MISSING);
        if ($context === false) {
            throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
        }
        require_capability($capability, $context, $userid);
    }

    /**
     * Создаёт скрытый элемент через жизненный цикл Moodle, применяя штатные настройки модуля.
     *
     * @param stdClass $course Курс Moodle.
     * @param stdClass $section Подтверждённый физический раздел.
     * @param int $lessonid Постоянный ID зарезервированного урока.
     * @param int $importlessonid Запись плана для проверки владельца в callback модуля.
     * @return stdClass Созданный и проверенный CM Moodle.
     */
    private static function create_module(stdClass $course, stdClass $section, int $lessonid, int $importlessonid): stdClass {
        global $DB;

        self::require_capacity($section, 'stagecm', 1);
        $module = $DB->get_record('modules', ['name' => 'smoothlingua', 'visible' => 1], 'id,name');
        if ($module === false) {
            throw new moodle_exception('importpermissiondenied', 'mod_smoothlingua');
        }
        $moduleinfo = (object) [
            'module' => (int) $module->id,
            'modulename' => 'smoothlingua',
            'section' => (int) $section->section,
            'course' => (int) $course->id,
            'lessonid' => $lessonid,
            'importlessonid' => $importlessonid,
            'name' => get_string('modulename', 'mod_smoothlingua'),
            'visible' => 0,
            'visibleoncoursepage' => 1,
            'groupmode' => plugin_supports('mod', 'smoothlingua', FEATURE_GROUPS, false) ? (int) $course->groupmode : 0,
            'groupingid' => plugin_supports('mod', 'smoothlingua', FEATURE_GROUPINGS, false) ? (int) $course->defaultgroupingid : 0,
            'completion' => COMPLETION_TRACKING_NONE,
            'intro' => '',
            'introformat' => FORMAT_HTML,
        ];
        $defaults = self::completion_defaults($course, $module, $importlessonid);
        $completionfields = [
            'completion', 'completionview', 'completionexpected', 'completionusegrade', 'completionpassgrade', 'completionalltasks',
        ];
        foreach ($completionfields as $name) {
            if (isset($defaults->$name)) {
                $moduleinfo->$name = $defaults->$name;
            }
        }
        $created = add_moduleinfo($moduleinfo, $course);
        $instanceid = (int) $DB->get_field('smoothlingua', 'id', ['lessonid' => $lessonid, 'course' => $course->id]);
        if ($instanceid <= 0 || $instanceid !== (int) $created->instance || (int) $created->coursemodule <= 0) {
            throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
        }
        return self::lesson_module($instanceid, (int) $course->id, 'stagecm', (int) $created->coursemodule);
    }

    /**
     * Устанавливает автоматическое условие для нового урока с заданиями при отсутствии настроек курса или сайта.
     *
     * @param stdClass $course Курс назначения.
     * @param stdClass $module Запись типа модуля Moodle.
     * @param int $importlessonid План подготовленного урока.
     * @return stdClass Настройки выполнения для создания элемента Moodle.
     */
    private static function completion_defaults(stdClass $course, stdClass $module, int $importlessonid): stdClass {
        $defaults = completion_manager::get_default_completion($course, $module);
        // При отсутствии сохранённых настроек Moodle возвращает только completion.
        if (!isset($defaults->completionview) && (new completion_info($course))->is_enabled()
                && self::has_authored_work($importlessonid)) {
            $defaults->completion = COMPLETION_TRACKING_AUTOMATIC;
            $defaults->completionalltasks = 1;
        }
        return $defaults;
    }

    /**
     * Определяет наличие учебной работы в подготовленной топологии до создания элемента курса.
     *
     * @param int $importlessonid План подготовленного урока.
     * @return bool В учебной части есть задание или виджет ввода.
     */
    private static function has_authored_work(int $importlessonid): bool {
        global $DB;

        $sql = "SELECT nc.id, nc.parentid, nc.nodetype
                  FROM {smoothlingua_nodecontent} nc
                  JOIN {smoothlingua_content} c ON c.id = nc.contentid
                 WHERE c.importlessonid = :importlessonid AND c.status = :status
              ORDER BY nc.pageid, nc.sortindex";
        $records = $DB->get_recordset_sql($sql, ['importlessonid' => $importlessonid, 'status' => 'ready']);
        $admitted = [];
        $worktypes = ['task', 'question', 'multifill', 'singleChoice', 'multipleChoice', 'matching', 'ordering'];
        try {
            foreach ($records as $node) {
                $parent = $node->parentid === null ? null : ($admitted[(int) $node->parentid] ?? false);
                if ($parent === false || $node->nodetype === 'answerKey'
                        || ($node->nodetype === 'variant' && $parent !== 'variants')) {
                    continue;
                }
                if (in_array($node->nodetype, $worktypes, true)) {
                    return true;
                }
                $admitted[(int) $node->id] = $node->nodetype;
            }
        } finally {
            $records->close();
        }
        return false;
    }

    /**
     * Проверяет число элементов секции и запас для создания CM после возможных изменений курса.
     *
     * @param stdClass $section Подтверждённый физический раздел.
     * @param 'stagecm'|'switchlesson' $operation Фаза порции.
     * @param 0|1 $additional Сколько новых элементов создаёт шаг.
     */
    private static function require_capacity(stdClass $section, string $operation, int $additional): void {
        global $DB;

        $profile = deadline::profile();
        $sequence = (string) $section->sequence;
        $sequencecount = $sequence === '' ? 0 : substr_count($sequence, ',') + 1;
        $sectioncount = $DB->count_records('course_modules', ['course' => $section->course, 'section' => $section->id]);
        $bounds = ['maxsectioncms' => max($sectioncount, $sequencecount) + $additional];
        if ($additional === 1) {
            $bounds['maxcoursecms'] = $DB->count_records('course_modules', ['course' => $section->course]) + 1;
            // До выделения ID резервируем его максимальную длину и разделитель при непустой последовательности.
            $bounds['maxsequencebytes'] = strlen($sequence) + strlen((string) PHP_INT_MAX) + (int) ($sequencecount > 0);
        }
        foreach ($bounds as $limit => $actual) {
            if ($actual > $profile[$limit]) {
                throw new moodle_exception('importprofilelimit', 'mod_smoothlingua', '', [
                    'operation' => $operation,
                    'reason' => $limit,
                    'subjectid' => $limit === 'maxcoursecms' ? (int) $section->course : (int) $section->id,
                    'limit' => $profile[$limit],
                    'actual' => $actual,
                ]);
            }
        }
    }

    /**
     * Применяет начальную видимость по настройке физического раздела через Course Format API.
     *
     * @param stdClass $course Курс Moodle.
     * @param stdClass $cm Подготовленный элемент.
     * @param int $visible Видимость физического раздела.
     */
    private static function apply_visibility(stdClass $course, stdClass $cm, int $visible): void {
        global $DB;

        if ((int) $cm->visible === $visible && (int) $cm->visibleoncoursepage === 1) {
            return;
        }
        $cmid = (int) $cm->id;
        if (!formatactions::cm($course)->set_visibility($cmid, $visible, 1, false) && !$DB->record_exists('course_modules', [
            'id' => $cmid, 'course' => $course->id, 'section' => $cm->section, 'visible' => $visible, 'visibleoncoursepage' => 1,
        ])) {
            throw new moodle_exception('importio', 'mod_smoothlingua', '', [
                'operation' => 'switchlesson', 'reason' => 'visibility', 'subjectid' => $cmid,
            ]);
        }
    }
}
