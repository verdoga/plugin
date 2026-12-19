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
use core\context\course as course_context;
use core\context\coursecat;
use core\context\system;
use core\context\user as user_context;
use core\exception\invalid_parameter_exception;
use core\lock\lock_config;
use core_course\constants;
use core_course_category;
use core_text;
use core_user;
use mod_smoothlingua\local\content\text_storage;
use moodle_exception;
use stdClass;
use Throwable;

/**
 * Разрешает цель задания и подтверждает серверное ожидание выбора.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @phpstan-type SummaryEditor array{text:string,format:int,itemid:int}
 * @phpstan-type CreateCourse array{type:'createcourse',categoryid:int,fullname:string,shortname:string,visible:bool,
 *     summaryeditor:SummaryEditor}
 * @phpstan-type Choice array{type:'course',courseid:int,visible:?bool}|CreateCourse
 *     |array{type:'root',sectionid:int}|array{type:'scope',planscopeid:int,sectionid:int}
 */
final class choices {
    /**
     * Подтверждает ровно один актуальный выбор инициатора под блокировкой задания.
     *
     * @param int $importid Задание импорта.
     * @param int $userid Инициатор, установленный точкой входа.
     * @param int $choiceversion Версия показанной формы.
     * @param array $choice Значения формы.
     * @return string Принятый выбор, точный повтор, устаревшая форма или закрытое задание.
     */
    public static function submit(int $importid, int $userid, int $choiceversion, array $choice): string {
        global $DB, $USER;

        if ((int) $USER->id !== $userid) {
            throw new invalid_parameter_exception();
        }
        self::require_actor($userid);
        $choice = self::canonical_choice($choice);
        if ($importid <= 0) {
            throw new invalid_parameter_exception();
        }
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lock = $factory->get_lock('job:' . $importid, 0, 15);
        if ($lock === false) {
            $DB->mark_tables_for_primary('smoothlingua_import');
            if (!$DB->record_exists('smoothlingua_import', ['id' => $importid, 'userid' => $userid])) {
                self::deny_choice();
            }
            return 'stale';
        }
        try {
            $DB->mark_tables_for_primary(
                'smoothlingua_import', 'smoothlingua_imp_piece', 'smoothlingua_imp_scope',
                'course', 'course_categories', 'context', 'course_sections', 'course_modules', 'modules', 'subsection',
            );
            $job = $DB->get_record('smoothlingua_import', ['id' => $importid, 'userid' => $userid]);
            if ($job === false) {
                self::deny_choice();
            }
            return self::submit_locked($job, $choiceversion, $choice);
        } finally {
            $lock->release();
        }
    }

    /** Отклоняет чужое или отсутствующее задание одинаковым способом. */
    private static function deny_choice(): never {
        throw new moodle_exception('nopermissions', 'error', '', get_string('smoothlingua:import', 'mod_smoothlingua'));
    }

    /**
     * Создаёт ожидание явно подтверждённой цели после разбора манифеста.
     *
     * @param int $importid Задание под блокировкой и транзакцией рабочего процесса.
     */
    public static function resolve_course(int $importid): void {
        global $DB;

        $job = $DB->get_record('smoothlingua_import', ['id' => $importid], 'id,courseid,coursetitle', MUST_EXIST);
        if ($job->courseid !== null || text_storage::decode($job->coursetitle) === null) {
            throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua');
        }
        $DB->update_record('smoothlingua_import', [
            'id' => $importid, 'pendingaction' => 'course', 'choicescopeid' => null,
        ]);
    }

    /**
     * Создаёт скрытый курс согласно подтверждённым параметрам или запрашивает новый выбор.
     *
     * Рабочий процесс устанавливает сеанс инициатора и удерживает отдельную блокировку
     * создания курса до подтверждения результата и продолжения общей транзакцией.
     *
     * @param int $importid Задание под блокировкой рабочего процесса.
     * @return int Идентификатор реального курса.
     * @throws moodle_exception При смене цели или необходимости выдать новую форму.
     */
    public static function create_course(int $importid): int {
        global $DB;

        $DB->mark_tables_for_primary('smoothlingua_import', 'course', 'course_categories', 'context', 'files', 'files_reference');
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid], '*', MUST_EXIST);
        $userid = (int) $job->userid;
        self::require_actor($userid);
        if ($job->courseid !== null) {
            $courseid = (int) $job->courseid;
            $course = $DB->get_record('course', ['id' => $courseid], 'id,category,visible,deletioninprogress');
            if ($course === false || !self::can_use_course($course, $userid, !empty($job->createdcourse))) {
                throw new moodle_exception('importtargetunavailable', 'mod_smoothlingua');
            }
            return $courseid;
        }
        self::require_creation_decision($job);
        $categoryid = (int) $job->newcategoryid;
        $category = $DB->get_record('course_categories', ['id' => $categoryid], 'id,visible');
        if ($category === false || !self::can_create_course($category, $userid, (bool) $job->coursevisible)) {
            self::request_course_choice('category');
        }
        if ($DB->record_exists('course', ['shortname' => $job->newshortname])) {
            self::request_course_choice('shortname');
        }
        $courseid = self::create_hidden_topics($job, coursecat::instance($categoryid));
        course_summary::clear($importid);
        $DB->update_record('smoothlingua_import', [
            'id' => $importid, 'courseid' => $courseid, 'createdcourse' => 1,
            'newsummary' => null, 'newsummaryformat' => null,
        ]);
        return $courseid;
    }

    /**
     * Проверяет действующую учётную запись и системный доступ инициатора.
     *
     * @param int $userid Проверяемая учётная запись.
     */
    private static function require_actor(int $userid): void {
        global $DB;

        $DB->mark_tables_for_primary('user');
        $actor = $userid > 0 ? core_user::get_user($userid) : false;
        if ($actor === false) {
            throw new moodle_exception('importactorunavailable', 'mod_smoothlingua');
        }
        try {
            core_user::require_active_user($actor, true, true);
        } catch (moodle_exception) {
            throw new moodle_exception('importactorunavailable', 'mod_smoothlingua');
        }
        $context = system::instance();
        require_capability('moodle/site:config', $context, $userid);
        require_capability('mod/smoothlingua:import', $context, $userid);
    }

    /**
     * Проверяет типы ответа и фиксирует порядок полей для точного сравнения повторов.
     *
     * @param array $choice Ответ формы.
     * @return Choice Канонический ответ.
     */
    private static function canonical_choice(array $choice): array {
        $type = $choice['type'] ?? null;
        $fields = match ($type) {
            'course' => ['courseid', 'visible'],
            'createcourse' => ['categoryid', 'fullname', 'shortname', 'visible', 'summaryeditor'],
            'root' => ['sectionid'],
            'scope' => ['planscopeid', 'sectionid'],
            default => throw new invalid_parameter_exception(),
        };
        if (count($choice) !== count($fields) + 1) {
            throw new invalid_parameter_exception();
        }
        $canonical = ['type' => $type];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $choice)) {
                throw new invalid_parameter_exception();
            }
            $value = $choice[$field];
            if ($field === 'summaryeditor') {
                $canonical[$field] = self::canonical_editor($value);
                continue;
            }
            $valid = match ($field) {
                'fullname' => self::valid_course_name($value, constants::FULLNAME_MAXIMUM_LENGTH),
                'shortname' => self::valid_course_name($value, constants::SHORTNAME_MAXIMUM_LENGTH),
                'visible' => is_bool($value) || ($type === 'course' && $value === null),
                default => is_int($value) && $value > 0,
            };
            if (!$valid) {
                throw new invalid_parameter_exception();
            }
            $canonical[$field] = $value;
        }
        return $canonical;
    }

    /**
     * Проверяет форму редактора без чтения файлов для сравнения повторной подачи.
     *
     * @param mixed $editor Нормализованный вход Forms API.
     * @return SummaryEditor Отправленное решение в фиксированном порядке полей.
     */
    private static function canonical_editor(mixed $editor): array {
        if (!is_array($editor) || count($editor) !== 3 || !is_string($editor['text'] ?? null)
                || !mb_check_encoding($editor['text'], 'UTF-8') || !is_int($editor['format'] ?? null) || !is_int($editor['itemid'] ?? null) || $editor['itemid'] <= 0) {
            throw new invalid_parameter_exception();
        }
        return ['text' => $editor['text'], 'format' => $editor['format'], 'itemid' => $editor['itemid']];
    }

    /**
     * Проверяет имя по ограничениям нативной формы и хранилища.
     *
     * @param mixed $value Значение на входной границе.
     * @param int $limit Нативный предел символов.
     * @return bool Допустимо ли имя.
     */
    private static function valid_course_name(mixed $value, int $limit): bool {
        return is_string($value) && strlen($value) <= 4 * $limit
            && trim($value) !== '' && !str_contains($value, "\0")
            && clean_param($value, PARAM_TEXT) === $value && core_text::strlen($value) <= $limit;
    }

    /**
     * Строит проверяемый отпечаток решения без сохранения описания курса в журнале.
     *
     * @param Choice $choice Канонический ответ формы.
     * @return string Содержимое lastchoice.
     */
    private static function encode_choice(array $choice): string {
        if ($choice['type'] === 'createcourse') {
            $choice['summaryeditor'] = hash('sha256', json_encode($choice['summaryeditor'], JSON_THROW_ON_ERROR));
        }
        return json_encode($choice, JSON_THROW_ON_ERROR);
    }

    /**
     * Сверяет версию, неизменность ответа и актуальность выбранного кандидата.
     *
     * @param stdClass $job Задание под блокировкой.
     * @param int $choiceversion Версия показанной формы.
     * @param Choice $choice Канонический ответ.
     * @return string Результат подтверждения.
     */
    private static function submit_locked(stdClass $job, int $choiceversion, array $choice): string {
        if ($choiceversion <= 0 || (int) $job->choiceversion !== $choiceversion) {
            return 'stale';
        }
        $answer = self::encode_choice($choice);
        if ($job->pendingaction === null) {
            return $job->lastchoice === $answer ? 'duplicate' : 'stale';
        }
        $expected = $choice['type'] === 'createcourse' ? 'course' : $choice['type'];
        if ($job->status !== 'awaitingchoice' || $job->phase !== 'planning' || $job->pendingaction !== $expected
                || $job->activepieceid !== null || $job->terminaltarget !== null
                || ($expected === 'course' && $job->courseid !== null)) {
            return 'stale';
        }
        if (workflow::reject_waiting_choice_format($job)) {
            return 'rejected';
        }

        $sectionupdates = null;
        $updates = match ($choice['type']) {
            'course' => self::existing_course_choice($job, $choice['courseid'], $choice['visible']),
            'createcourse' => self::creation_choice($job, $choice),
            'root', 'scope' => [],
        };
        if ($choice['type'] === 'root' || $choice['type'] === 'scope') {
            $sectionupdates = self::section_choice($job, $choice);
            if ($sectionupdates === null) {
                return 'stale';
            }
        }
        if ($updates === null) {
            return 'stale';
        }
        self::commit_choice((int) $job->id, $choice, $answer, $updates, $sectionupdates);
        return 'accepted';
    }

    /**
     * Проверяет живой выбранный курс и разрешение запрошенной видимости.
     *
     * @param stdClass $job Задание импорта.
     * @param int $courseid Выбранный курс.
     * @param bool|null $visible Запрошенная видимость или сохранение текущей.
     * @return array|null Поля привязки курса либо устаревший выбор.
     */
    private static function existing_course_choice(stdClass $job, int $courseid, ?bool $visible): ?array {
        global $DB;

        $userid = (int) $job->userid;
        $course = $DB->get_record('course', ['id' => $courseid], 'id,category,visible,deletioninprogress');
        if ($course === false || !self::can_use_course($course, $userid)
                || ($visible !== null && !has_capability('moodle/course:visibility', course_context::instance($courseid), $userid))) {
            return null;
        }
        return [
            'courseid' => $courseid,
            'createdcourse' => 0,
            'mode' => null,
            'newcategoryid' => null,
            'newfullname' => null,
            'newshortname' => null,
            'newsummary' => null,
            'newsummaryformat' => null,
            'coursevisible' => $visible === null ? null : (int) $visible,
        ];
    }

    /**
     * Проверяет доступ к категории, выбранную видимость и свободное короткое имя.
     *
     * @param stdClass $job Задание импорта.
     * @param CreateCourse $choice Подтверждаемые параметры.
     * @return array|null Поля намерения создать курс либо устаревший выбор.
     */
    private static function creation_choice(stdClass $job, array $choice): ?array {
        global $DB;

        $userid = (int) $job->userid;
        $category = $DB->get_record('course_categories', ['id' => $choice['categoryid']], 'id,visible');
        if ($category === false || !self::can_create_course($category, $userid, $choice['visible'])) {
            return null;
        }
        if ($DB->record_exists('course', ['shortname' => $choice['shortname']])) {
            throw new moodle_exception('shortnametaken', '', '', $choice['shortname']);
        }
        return [
            'courseid' => null,
            'createdcourse' => 0,
            'mode' => null,
            'newcategoryid' => $choice['categoryid'],
            'newfullname' => $choice['fullname'],
            'newshortname' => $choice['shortname'],
            'coursevisible' => (int) $choice['visible'],
        ];
    }

    /**
     * Сверяет место из текущего серверного ожидания с действительным разделом курса.
     *
     * @param stdClass $job Задание импорта.
     * @param array{type:'root',sectionid:int}|array{type:'scope',planscopeid:int,sectionid:int} $choice Ответ формы.
     * @return array{id:int,sectionid:int,title?:string|null}|null Поля подтверждаемого места либо устаревший выбор.
     */
    private static function section_choice(stdClass $job, array $choice): ?array {
        global $DB;

        $courseid = (int) $job->courseid;
        $course = $DB->get_record('course', ['id' => $courseid], 'id,category,format,visible,deletioninprogress');
        $userid = (int) $job->userid;
        if ($course === false || !self::can_use_course($course, $userid, !empty($job->createdcourse))) {
            return null;
        }
        $conditions = ['importid' => $job->id, 'status' => 'pending'];
        if ($choice['type'] === 'root') {
            $conditions += ['kind' => 'root', 'parentid' => null];
            if ($job->choicescopeid !== null) {
                $conditions['id'] = $job->choicescopeid;
            }
        } else {
            if ($choice['planscopeid'] !== (int) $job->choicescopeid) {
                return null;
            }
            $conditions['id'] = $choice['planscopeid'];
        }
        $scope = $DB->get_record('smoothlingua_imp_scope', $conditions);
        $section = $DB->get_record('course_sections', ['id' => $choice['sectionid'], 'course' => $courseid]);
        if ($scope === false || $section === false || ($choice['type'] === 'scope' && $scope->kind === 'root')
                || !self::available_section($scope, $section, course_context::instance($courseid), $userid)) {
            return null;
        }
        $updates = ['id' => (int) $scope->id, 'sectionid' => (int) $section->id];
        if ($choice['type'] === 'root') {
            $updates['title'] = text_storage::encode($section->name ?? '');
        }
        return $updates;
    }

    /**
     * Проверяет обычный раздел либо фактическую принадлежность подраздела родителю.
     *
     * @param stdClass $scope Подтверждаемая строка плана.
     * @param stdClass $section Выбранный раздел в целевом курсе.
     * @param course_context $context Контекст подтверждённого курса.
     * @param int $userid Инициатор импорта.
     * @return bool Остаётся ли раздел допустимым кандидатом.
     */
    private static function available_section(
        stdClass $scope,
        stdClass $section,
        course_context $context,
        int $userid,
    ): bool {
        if (!placement::can_view_section((bool) $section->visible, $context, $userid)) {
            return false;
        }
        $title = text_storage::decode($scope->title);
        return match ($scope->kind) {
            'root' => empty($section->component) && (int) $section->section >= 0,
            'unit' => $scope->parentid === null && empty($section->component) && (int) $section->section > 0
                && $section->name === $title,
            'section' => $title !== null && self::available_subsection($scope, $section, $title, $context, $userid),
            default => false,
        };
    }

    /**
     * Проверяет связку раздела, экземпляра Subsection, его CM и последовательности родителя.
     *
     * @param stdClass $scope Подтверждаемая строка плана подраздела.
     * @param stdClass $section Делегированный раздел в целевом курсе.
     * @param string $title Точное имя подраздела из манифеста.
     * @param course_context $context Контекст подтверждённого курса.
     * @param int $userid Инициатор импорта.
     * @return bool Принадлежит ли действующий подраздел выбранному родителю.
     */
    private static function available_subsection(
        stdClass $scope,
        stdClass $section,
        string $title,
        course_context $context,
        int $userid,
    ): bool {
        global $DB;

        if ($section->component !== 'mod_subsection' || $section->name !== $title
                || (int) $section->itemid <= 0 || $scope->parentid === null) {
            return false;
        }
        $parent = $DB->get_record('smoothlingua_imp_scope', ['id' => $scope->parentid, 'importid' => $scope->importid]);
        if ($parent === false || !in_array($parent->kind, ['root', 'unit'], true) || $parent->sectionid === null
                || !in_array($parent->status, ['resolved', 'materialized'], true)) {
            return false;
        }
        $conditions = ['id' => $parent->sectionid, 'course' => $section->course];
        $parentsection = $DB->get_record('course_sections', $conditions, 'id,component,sequence,visible');
        if ($parentsection === false || !empty($parentsection->component)
                || !placement::can_view_section((bool) $parentsection->visible, $context, $userid)) {
            return false;
        }
        if ($DB->record_exists_select(
            'course_sections',
            'component = :component AND itemid = :itemid AND id <> :sectionid',
            ['component' => 'mod_subsection', 'itemid' => $section->itemid, 'sectionid' => $section->id],
        )) {
            return false;
        }
        $modules = $DB->get_records_sql(
            "SELECT cm.id, cm.visible
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
               JOIN {subsection} s ON s.id = cm.instance AND s.course = cm.course
              WHERE m.name = :modname AND cm.course = :courseid AND cm.section = :parentid
                AND cm.instance = :instanceid AND cm.deletioninprogress = 0
                AND NOT EXISTS (SELECT 1 FROM {course_modules} othercm
                                 WHERE othercm.module = cm.module AND othercm.instance = cm.instance
                                   AND othercm.deletioninprogress = 0 AND othercm.id <> cm.id)",
            [
                'modname' => 'subsection', 'courseid' => $section->course, 'parentid' => $parentsection->id,
                'instanceid' => $section->itemid,
            ],
            0,
            2,
        );
        $module = reset($modules);
        return count($modules) === 1 && str_contains(',' . $parentsection->sequence . ',', ',' . $module->id . ',')
            && placement::can_view_subsection_module((bool) $module->visible, (int) $module->id, $userid);
    }

    /**
     * Подтверждает ответ, его последствия и начальный курсор одной транзакцией.
     *
     * @param int $importid Задание под блокировкой.
     * @param Choice $choice Проверенное решение формы.
     * @param string $answer Канонический ответ для распознавания повтора.
     * @param array $updates Поля выбранного либо планируемого курса.
     * @param array{id:int,sectionid:int,title?:string|null}|null $sectionupdates Поля выбранного места плана.
     */
    private static function commit_choice(
        int $importid,
        array $choice,
        string $answer,
        array $updates,
        ?array $sectionupdates,
    ): void {
        global $DB;

        $now = time();
        $transaction = $DB->start_delegated_transaction();
        try {
            if ($choice['type'] === 'createcourse') {
                $categorycontext = coursecat::instance($choice['categoryid']);
                $updates += course_summary::store($importid, $choice['summaryeditor'], course_summary::options($categorycontext));
            } else if ($choice['type'] === 'course') {
                course_summary::clear($importid);
            }
            if ($sectionupdates !== null) {
                $DB->update_record('smoothlingua_imp_scope', $sectionupdates + ['status' => 'resolved']);
            }
            $planscopeid = $sectionupdates['id'] ?? null;
            $operation = $planscopeid === null ? 'classify' : 'scopechoice';
            $pieceid = self::queue_choice_continuation($importid, $operation, $planscopeid, $now);
            $DB->update_record('smoothlingua_import', $updates + [
                'id' => $importid,
                'lastchoice' => $answer,
                'pendingaction' => null,
                'choicescopeid' => null,
                'phase' => 'planning',
                'status' => 'queued',
                'activepieceid' => $pieceid,
                'nextcheck' => $now + 10,
                'timemodified' => $now,
                'errorcode' => null,
                'errorparams' => null,
                'errormessage' => null,
            ]);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Создаёт следующую порцию с исходным курсором после остановки на форме.
     *
     * @param int $importid Задание без активной порции под блокировкой.
     * @param string $operation Операция продолжения.
     * @param int|null $planscopeid Строка плана, с которой продолжается выбор мест.
     * @param int $now Время постановки.
     * @return int Идентификатор порции, привязанной к задаче Moodle.
     */
    private static function queue_choice_continuation(int $importid, string $operation, ?int $planscopeid, int $now): int {
        global $DB;

        $lastindex = $DB->get_field_sql(
            'SELECT MAX(sortindex) FROM {smoothlingua_imp_piece} WHERE importid = :importid',
            ['importid' => $importid],
        );
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $importid,
            'planscopeid' => $planscopeid,
            'sortindex' => (int) $lastindex + 1,
            'phase' => $operation,
            'status' => 'queued',
            'inputoffset' => 0,
            'outputoffset' => 0,
            'cursorstate' => null,
            'timemodified' => $now,
        ]);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', queue::enqueue($pieceid), ['id' => $pieceid]);
        return $pieceid;
    }

    /**
     * Проверяет курс и заново читает его категорию при подтверждении и исполнении импорта.
     *
     * @param stdClass $course Текущая строка курса.
     * @param int $userid Инициатор импорта.
     * @param bool $created Допустимо ли показать скрытый курс, созданный этим заданием.
     * @return bool Допустимо ли использовать курс.
     */
    public static function can_use_course(stdClass $course, int $userid, bool $created = false): bool {
        global $DB;

        $categoryid = (int) ($course->category ?? 0);
        if ($categoryid < 1) {
            return false;
        }
        $DB->mark_tables_for_primary('course_categories', 'context');
        $category = $DB->get_record('course_categories', ['id' => $categoryid], 'id,visible');
        return $category !== false && self::can_use_course_in_category($course, $category, $userid, $created);
    }

    /**
     * Проверяет доступ к курсу вместе с категорией, уже прочитанной в той же выдаче.
     *
     * @param stdClass $course Строка курса с id, category, visible и deletioninprogress.
     * @param stdClass $category Строка нативной категории с id и visible.
     * @param int $userid Пользователь, для которого проверяется доступ.
     * @param bool $created Допустимо ли показать скрытый курс, созданный этим заданием.
     * @return bool Допустимо ли использовать курс.
     */
    public static function can_use_course_in_category(
        stdClass $course,
        stdClass $category,
        int $userid,
        bool $created = false,
    ): bool {
        // У обычного курса Moodle хранит NULL в deletioninprogress до постановки удаления.
        if (!isset($course->id, $course->category, $course->visible, $category->id, $category->visible)
                || !property_exists($course, 'deletioninprogress')) {
            return false;
        }
        $courseid = (int) $course->id;
        $categoryid = (int) $category->id;
        if ($courseid < 1 || $courseid === SITEID || $categoryid < 1 || (int) $course->category !== $categoryid
                || !empty($course->deletioninprogress)) {
            return false;
        }
        if (coursecat::instance($categoryid, IGNORE_MISSING) === false
                || !core_course_category::can_view_category($category, $userid)) {
            return false;
        }
        $context = course_context::instance($courseid, IGNORE_MISSING);
        return $context !== false && has_capability('moodle/course:manageactivities', $context, $userid)
            && ($created || !empty($course->visible) || has_capability('moodle/course:viewhiddencourses', $context, $userid));
    }

    /**
     * Сверяет нативные параметры создания с последним принятым ответом и форматом снимка.
     *
     * @param stdClass $job Задание с подтверждённым намерением создать курс.
     */
    private static function require_creation_decision(stdClass $job): void {
        $formats = [FORMAT_MOODLE, FORMAT_HTML, FORMAT_PLAIN, FORMAT_MARKDOWN];
        if ($job->pendingaction !== null || (int) $job->newcategoryid <= 0
                || !in_array($job->coursevisible, [0, 1, '0', '1'], true)
                || !is_string($job->newsummary)
                || !in_array($job->newsummaryformat, [...$formats, ...array_map('intval', $formats)], true)) {
            throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua');
        }
        if (!self::valid_course_name($job->newfullname, constants::FULLNAME_MAXIMUM_LENGTH)) {
            self::request_course_choice('fullname');
        }
        if (!self::valid_course_name($job->newshortname, constants::SHORTNAME_MAXIMUM_LENGTH)) {
            self::request_course_choice('shortname');
        }
        $choice = json_decode($job->lastchoice ?? '', true);
        $expected = [
            'type' => 'createcourse',
            'categoryid' => (int) $job->newcategoryid,
            'fullname' => $job->newfullname,
            'shortname' => $job->newshortname,
            'visible' => (bool) $job->coursevisible,
        ];
        $editorhash = $choice['summaryeditor'] ?? null;
        if (!is_string($editorhash) || preg_match('/\A[a-f0-9]{64}\z/', $editorhash) !== 1
                || $choice !== $expected + ['summaryeditor' => $editorhash]) {
            throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua');
        }
    }

    /**
     * Определяет доступность категории и запрошенной видимости по правилам формы Moodle.
     *
     * @param stdClass $category Нативная категория.
     * @param int $userid Инициатор импорта.
     * @param bool $visible Запрошена ли итоговая видимость курса.
     * @return bool Допустимо ли создавать курс с запрошенной видимостью.
     */
    private static function can_create_course(stdClass $category, int $userid, bool $visible): bool {
        $context = coursecat::instance((int) $category->id, IGNORE_MISSING);
        return $context !== false && core_course_category::can_view_category($category, $userid)
            && has_capability('moodle/course:create', $context, $userid)
            && (!$visible || ((int) $category->visible === 1
                && guess_if_creator_will_have_course_capability('moodle/course:visibility', $context, $userid)));
    }

    /**
     * Сообщает рабочему процессу о повторном выборе без расхода аварийной попытки.
     *
     * @param string $field Поле с изменившимся состоянием.
     */
    private static function request_course_choice(string $field): never {
        throw new moodle_exception('importcoursechoicerequired', 'mod_smoothlingua', '', (object) ['field' => $field]);
    }

    /**
     * Вызывает штатное создание скрытого курса, перенос описания и зачисление создателя.
     *
     * @param stdClass $job Подтверждённые параметры и описание.
     * @param coursecat $categorycontext Контекст проверенной категории.
     * @return int Идентификатор созданного курса.
     */
    private static function create_hidden_topics(stdClass $job, coursecat $categorycontext): int {
        global $CFG;

        require_once($CFG->dirroot . '/course/lib.php');
        if (!in_array('topics', get_sorted_course_formats(true), true)) {
            throw new moodle_exception('importcourseformatunsupported', 'mod_smoothlingua');
        }
        $defaults = array_intersect_key((array) get_config('moodlecourse'), array_flip([
            'showgrades', 'showreports', 'maxbytes', 'groupmode', 'groupmodeforce', 'showactivitydates',
            'hiddensections', 'coursedisplay', 'downloadcontent',
        ]));
        $data = (object) ([
            'fullname' => $job->newfullname, 'shortname' => $job->newshortname, 'category' => (int) $job->newcategoryid,
            'format' => 'topics', 'visible' => 0, 'numsections' => 0,
            // Штатная задача показа начавшихся курсов не выбирает нулевую дату.
            'startdate' => 0, 'enddate' => 0, 'newsitems' => 0,
        ] + $defaults);
        $editoroptions = course_summary::options($categorycontext);
        $data->summary_editor = course_summary::prepare(
            (int) $job->id,
            $job->newsummary,
            (int) $job->newsummaryformat,
            $editoroptions,
        );
        try {
            $course = \create_course($data, $editoroptions);
        } catch (moodle_exception $exception) {
            if ($exception->errorcode === 'shortnametaken') {
                self::request_course_choice('shortname');
            }
            throw $exception;
        }
        $courseid = (int) $course->id;
        self::verify_native_summary($job, $courseid, $data->summary_editor['itemid']);
        $userid = (int) $job->userid;
        $context = course_context::instance($courseid);
        $enroluser = is_siteadmin($userid) ? !empty($CFG->enroladminnewcourse) : !is_viewing($context, $userid, 'moodle/role:assign');
        if (!empty($CFG->creatornewroleid) && $enroluser && !is_enrolled($context, $userid, 'moodle/role:assign')) {
            enrol_try_internal_enrol($courseid, $userid, $CFG->creatornewroleid);
        }
        return $courseid;
    }

    /**
     * Подтверждает нативное описание и освобождает промежуточный черновик рабочего процесса.
     *
     * @param stdClass $job Сохранённое решение об описании.
     * @param int $courseid Новый курс.
     * @param int $draftid Временный черновик инициатора.
     */
    private static function verify_native_summary(stdClass $job, int $courseid, int $draftid): void {
        global $DB;

        $course = $DB->get_record('course', ['id' => $courseid], 'id,summary,summaryformat', MUST_EXIST);
        $context = course_context::instance($courseid);
        $usercontext = user_context::instance((int) $job->userid);
        $storage = get_file_storage();
        $draftfiles = $storage->get_area_files($usercontext->id, 'user', 'draft', $draftid, 'filename', false);
        $nativefiles = $storage->get_area_files($context->id, 'course', 'summary', 0, 'filename', false);
        $hashes = static function (array $files): array {
            $byname = [];
            foreach ($files as $file) {
                $byname[$file->get_filepath() . $file->get_filename()] = $file->get_contenthash();
            }
            ksort($byname, SORT_STRING);
            return $byname;
        };
        // Проверяем также корневую запись черновика, которую is_area_empty пропускает.
        if ($course->summary !== $job->newsummary || (int) $course->summaryformat !== (int) $job->newsummaryformat
                || $hashes($draftfiles) !== $hashes($nativefiles)
                || !file_clear_draft_area($draftid)
                || $storage->get_area_files($usercontext->id, 'user', 'draft', $draftid, 'id', true, 0, 0, 1) !== []) {
            throw new moodle_exception('importsummaryfilesinvalid', 'mod_smoothlingua');
        }
    }
}
