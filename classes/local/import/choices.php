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
 * @phpstan-type Choice array{type:'course',courseid:int}|array{type:'createcourse',categoryid:int,shortname:string,visible:bool}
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
        global $DB;

        self::require_actor($userid);
        $choice = self::canonical_choice($choice);
        if ($importid <= 0) {
            throw new invalid_parameter_exception();
        }
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lock = $factory->get_lock('job:' . $importid, 0, 15);
        if ($lock === false) {
            return 'stale';
        }
        try {
            $DB->mark_tables_for_primary(
                'smoothlingua_import', 'smoothlingua_imp_piece', 'smoothlingua_imp_scope',
                'course', 'course_categories', 'course_sections', 'course_modules', 'modules', 'subsection',
            );
            $job = $DB->get_record('smoothlingua_import', ['id' => $importid, 'userid' => $userid]);
            if ($job === false) {
                throw new moodle_exception('nopermissions', 'error', '', get_string('smoothlingua:import', 'mod_smoothlingua'));
            }
            return self::submit_locked($job, $choiceversion, $choice);
        } finally {
            $lock->release();
        }
    }

    /**
     * Назначает единственное доступное точное совпадение или сохраняет вид ожидаемой формы.
     *
     * @param int $importid Задание под блокировкой и транзакцией рабочего процесса.
     */
    public static function resolve_course(int $importid): void {
        global $DB;

        $job = $DB->get_record('smoothlingua_import', ['id' => $importid], '*', MUST_EXIST);
        $userid = (int) $job->userid;
        self::require_actor($userid);
        if ($job->courseid !== null) {
            return;
        }
        $title = self::course_title($job, 'coursechoice');
        $target = self::course_target($title, $userid, 'coursechoice');
        if (is_int($target)) {
            self::bind_existing_course($importid, $target);
            return;
        }
        if ($target === 'createcourse') {
            self::require_native_name($title);
        }
        $DB->update_record('smoothlingua_import', ['id' => $importid, 'pendingaction' => $target, 'choicescopeid' => null]);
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

        $job = $DB->get_record('smoothlingua_import', ['id' => $importid], '*', MUST_EXIST);
        $userid = (int) $job->userid;
        self::require_actor($userid);
        if ($job->courseid !== null) {
            $courseid = (int) $job->courseid;
            if ($courseid <= 0 || $courseid === SITEID) {
                throw new moodle_exception('coursetargetchanged', 'mod_smoothlingua');
            }
            return $courseid;
        }
        self::require_creation_decision($job);
        $title = self::course_title($job, 'createcourse');
        $target = self::course_target($title, $userid, 'createcourse');
        if (is_int($target) || $target === 'course') {
            self::request_course_choice('course', 'fullname');
        }
        self::require_native_name($title);
        self::require_creation_category((int) $job->newcategoryid, $userid, (bool) $job->coursevisible);
        if ($DB->record_exists('course', ['shortname' => $job->newshortname])) {
            self::request_course_choice('createcourse', 'shortname');
        }
        $courseid = self::create_hidden_topics($title, $job->newshortname, (int) $job->newcategoryid, $userid);
        $DB->update_record('smoothlingua_import', ['id' => $importid, 'courseid' => $courseid, 'createdcourse' => 1]);
        return $courseid;
    }

    /**
     * Проверяет действующую учётную запись и системный доступ инициатора.
     *
     * @param int $userid Проверяемая учётная запись.
     */
    private static function require_actor(int $userid): void {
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
            'course' => ['courseid'],
            'createcourse' => ['categoryid', 'shortname', 'visible'],
            'root' => ['sectionid'],
            'scope' => ['planscopeid', 'sectionid'],
            default => throw new invalid_parameter_exception(),
        };
        if (count($choice) !== count($fields) + 1) {
            throw new invalid_parameter_exception();
        }
        $canonical = ['type' => $type];
        foreach ($fields as $field) {
            $value = $choice[$field] ?? null;
            $valid = match ($field) {
                'shortname' => self::valid_shortname($value),
                'visible' => is_bool($value),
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
     * Проверяет короткое имя по ограничениям нативной формы и хранилища.
     *
     * @param mixed $value Значение на входной границе.
     * @return bool Допустимо ли короткое имя.
     */
    private static function valid_shortname(mixed $value): bool {
        return is_string($value) && strlen($value) <= 4 * constants::SHORTNAME_MAXIMUM_LENGTH
            && trim($value) !== '' && !str_contains($value, "\0")
            && clean_param($value, PARAM_TEXT) === $value && core_text::strlen($value) <= constants::SHORTNAME_MAXIMUM_LENGTH;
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
        $answer = json_encode($choice, JSON_THROW_ON_ERROR);
        if ($job->pendingaction === null) {
            return $job->lastchoice === $answer ? 'duplicate' : 'stale';
        }
        if ($job->status !== 'awaitingchoice' || $job->phase !== 'planning' || $job->pendingaction !== $choice['type']
                || $job->activepieceid !== null || $job->terminaltarget !== null) {
            return 'stale';
        }
        if (workflow::reject_waiting_choice_format($job)) {
            return 'rejected';
        }

        $sectionupdates = null;
        $updates = match ($choice['type']) {
            'course' => self::existing_course_choice($job, $choice['courseid']),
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
        self::commit_choice((int) $job->id, $answer, $updates, $sectionupdates);
        return 'accepted';
    }

    /**
     * Проверяет выбранный курс по его точному текущему имени, формату и доступу.
     *
     * @param stdClass $job Задание импорта.
     * @param int $courseid Выбранный курс.
     * @return array|null Поля привязки курса либо устаревший выбор.
     */
    private static function existing_course_choice(stdClass $job, int $courseid): ?array {
        global $DB;

        $course = $DB->get_record('course', ['id' => $courseid], 'id,fullname,category,format,visible,deletioninprogress');
        if ($course === false || $course->fullname !== text_storage::decode($job->coursetitle)
                || !self::available_course($course, (int) $job->userid)) {
            return null;
        }
        return self::existing_course_fields($courseid);
    }

    /**
     * Проверяет доступ к категории, выбранную видимость и свободное короткое имя.
     *
     * @param stdClass $job Задание импорта.
     * @param array{type:'createcourse',categoryid:int,shortname:string,visible:bool} $choice Подтверждаемые параметры.
     * @return array|null Поля намерения создать курс либо устаревший выбор.
     */
    private static function creation_choice(stdClass $job, array $choice): ?array {
        global $DB;

        $userid = (int) $job->userid;
        $category = $DB->get_record('course_categories', ['id' => $choice['categoryid']], 'id,visible');
        if ($category === false || !self::can_create_course($category, $userid, $choice['visible'])
                || $DB->record_exists('course', ['shortname' => $choice['shortname']])) {
            return null;
        }
        return [
            'courseid' => null,
            'createdcourse' => 0,
            'newcategoryid' => $choice['categoryid'],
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
        if ($course === false || !self::available_course($course, $userid, !empty($job->createdcourse))) {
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
     * @param string $answer Канонический ответ для распознавания повтора.
     * @param array $updates Поля выбранного либо планируемого курса.
     * @param array{id:int,sectionid:int,title?:string|null}|null $sectionupdates Поля выбранного места плана.
     */
    private static function commit_choice(int $importid, string $answer, array $updates, ?array $sectionupdates): void {
        global $DB;

        $now = time();
        $transaction = $DB->start_delegated_transaction();
        try {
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
     * Читает точное имя из плана и проверяет ёмкость нативного поля.
     *
     * @param stdClass $job Задание импорта.
     * @param string $operation Операция для диагностического сообщения.
     * @return string Исходное имя курса.
     */
    private static function course_title(stdClass $job, string $operation): string {
        $title = text_storage::decode($job->coursetitle);
        if ($title === null) {
            throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua');
        }
        $length = core_text::strlen($title);
        if ($length > constants::FULLNAME_MAXIMUM_LENGTH) {
            throw new moodle_exception('moodlenameoverflow', 'mod_smoothlingua', '', (object) [
                'operation' => $operation,
                'entryname' => 'manifest.json',
                'pointer' => '/course/title',
                'field' => 'fullname',
                'limit' => constants::FULLNAME_MAXIMUM_LENGTH,
                'actual' => $length,
            ]);
        }
        return $title;
    }

    /**
     * Проверяет точность имени перед записью нового нативного курса.
     *
     * @param string $title Точное имя из плана.
     */
    private static function require_native_name(string $title): void {
        if (trim($title) === '' || str_contains($title, "\0") || clean_param($title, PARAM_TEXT) !== $title) {
            throw new moodle_exception('invalidmoodlename', 'mod_smoothlingua', '', (object) [
                'entryname' => 'manifest.json', 'pointer' => '/course/title', 'field' => 'fullname',
            ]);
        }
    }

    /**
     * Выбирает единственный доступный курс либо нужную форму после точного сравнения.
     *
     * @param string $title Исходное название курса.
     * @param int $userid Инициатор импорта.
     * @param string $operation Операция для диагностического сообщения.
     * @return int|string Идентификатор курса либо ожидаемое действие.
     */
    private static function course_target(string $title, int $userid, string $operation): int|string {
        global $DB;

        // PostgreSQL не принимает NUL в нативном текстовом поле или параметре запроса.
        if (str_contains($title, "\0") && $DB->get_dbfamily() === 'postgres') {
            return 'createcourse';
        }
        $limit = deadline::profile()['maxcoursecandidates'];
        $fullname = $DB->sql_equal('fullname', ':fullname', true, true);
        $courses = $DB->get_records_select(
            'course',
            "id <> :siteid AND $fullname",
            ['siteid' => SITEID, 'fullname' => $title],
            'id ASC',
            'id,fullname,category,format,visible,deletioninprogress',
            0,
            $limit + 1,
        );
        if (count($courses) > $limit) {
            throw new moodle_exception('importprofilelimit', 'mod_smoothlingua', '', (object) [
                'operation' => $operation, 'field' => 'fullname', 'limit' => $limit,
            ]);
        }
        $exact = array_filter($courses, static fn(stdClass $course): bool => $course->fullname === $title);
        if ($exact === []) {
            return 'createcourse';
        }
        foreach ($exact as $course) {
            if (self::available_course($course, $userid)) {
                return count($exact) === 1 ? (int) $course->id : 'course';
            }
        }
        throw new moodle_exception('coursematchunavailable', 'mod_smoothlingua');
    }

    /**
     * Проверяет действующий обычный курс и полномочия в его контексте.
     *
     * @param stdClass $course Текущая строка курса.
     * @param int $userid Инициатор импорта.
     * @param bool $created Создал ли этот импорт скрытый курс.
     * @return bool Допустимо ли использовать курс.
     */
    private static function available_course(stdClass $course, int $userid, bool $created = false): bool {
        global $DB;

        $courseid = (int) $course->id;
        if ($courseid === SITEID || $course->format !== 'topics' || !empty($course->deletioninprogress)
                || !$DB->record_exists('course_categories', ['id' => $course->category])) {
            return false;
        }
        $context = course_context::instance($courseid, IGNORE_MISSING);
        return $context !== false && has_capability('moodle/course:manageactivities', $context, $userid)
            && ($created || !empty($course->visible) || has_capability('moodle/course:viewhiddencourses', $context, $userid));
    }

    /**
     * Формирует поля курса при отказе от намерения создавать новый.
     *
     * @param int $courseid Выбранный существующий курс.
     * @return array Поля задания.
     */
    private static function existing_course_fields(int $courseid): array {
        return [
            'courseid' => $courseid,
            'createdcourse' => 0,
            'newcategoryid' => null,
            'newshortname' => null,
            'coursevisible' => null,
        ];
    }

    /**
     * Связывает задание с однозначным существующим курсом.
     *
     * @param int $importid Задание под блокировкой.
     * @param int $courseid Подтверждённая цель.
     */
    private static function bind_existing_course(int $importid, int $courseid): void {
        global $DB;

        $DB->update_record('smoothlingua_import', self::existing_course_fields($courseid) + [
            'id' => $importid, 'pendingaction' => null, 'choicescopeid' => null,
        ]);
    }

    /**
     * Сверяет нативные параметры создания с последним принятым ответом.
     *
     * @param stdClass $job Задание с подтверждённым намерением создать курс.
     */
    private static function require_creation_decision(stdClass $job): void {
        if ($job->pendingaction !== null || (int) $job->newcategoryid <= 0 || !self::valid_shortname($job->newshortname)
                || !in_array($job->coursevisible, [0, 1, '0', '1'], true)) {
            throw new coding_exception('Missing confirmed import course creation');
        }
        $choice = [
            'type' => 'createcourse',
            'categoryid' => (int) $job->newcategoryid,
            'shortname' => $job->newshortname,
            'visible' => (bool) $job->coursevisible,
        ];
        if ($job->lastchoice !== json_encode($choice, JSON_THROW_ON_ERROR)) {
            throw new coding_exception('Import course parameters differ from the confirmed decision');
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
     * Проверяет категорию и действующие права заново перед нативным созданием курса.
     *
     * @param int $categoryid Подтверждённая категория.
     * @param int $userid Инициатор импорта.
     * @param bool $visible Запрошена ли итоговая видимость курса.
     */
    private static function require_creation_category(int $categoryid, int $userid, bool $visible): void {
        global $DB;

        $category = $DB->get_record('course_categories', ['id' => $categoryid], 'id,visible');
        if ($category === false || ($visible && (int) $category->visible !== 1)) {
            self::request_course_choice('createcourse', 'category');
        }
        if (!self::can_create_course($category, $userid, $visible)) {
            throw new moodle_exception('importpermissiondenied', 'mod_smoothlingua');
        }
    }

    /**
     * Сообщает рабочему процессу о повторном выборе без расхода аварийной попытки.
     *
     * @param string $action Ожидаемая форма.
     * @param string $field Поле с изменившимся состоянием.
     */
    private static function request_course_choice(string $action, string $field): never {
        throw new moodle_exception('importcoursechoicerequired', 'mod_smoothlingua', '', (object) [
            'pendingaction' => $action,
            'field' => $field,
        ]);
    }

    /**
     * Вызывает штатное создание скрытого курса Topics и штатное зачисление создателя.
     *
     * @param string $title Полное подтверждённое имя.
     * @param string $shortname Короткое подтверждённое имя.
     * @param int $categoryid Реальная разрешённая категория.
     * @param int $userid Инициатор, под которым работает Moodle.
     * @return int Идентификатор созданного курса.
     */
    private static function create_hidden_topics(string $title, string $shortname, int $categoryid, int $userid): int {
        global $CFG;

        require_once($CFG->dirroot . '/course/lib.php');
        if (!in_array('topics', get_sorted_course_formats(true), true)) {
            throw new moodle_exception('coursematchunavailable', 'mod_smoothlingua');
        }
        $defaults = array_intersect_key((array) get_config('moodlecourse'), array_flip([
            'showgrades', 'newsitems', 'showreports', 'maxbytes', 'groupmode', 'groupmodeforce', 'showactivitydates',
            'hiddensections', 'coursedisplay', 'downloadcontent',
        ]));
        try {
            $course = \create_course((object) ([
                'fullname' => $title, 'shortname' => $shortname, 'category' => $categoryid,
                'format' => 'topics', 'visible' => 0, 'numsections' => 0,
                // Дата начала 0 сохраняет курс скрытым при включённой задаче показа начавшихся курсов.
                'startdate' => 0,
            ] + $defaults));
        } catch (moodle_exception $exception) {
            if ($exception->errorcode === 'shortnametaken') {
                self::request_course_choice('createcourse', 'shortname');
            }
            throw $exception;
        }
        $context = course_context::instance((int) $course->id);
        $enroluser = is_siteadmin($userid) ? !empty($CFG->enroladminnewcourse) : !is_viewing($context, $userid, 'moodle/role:assign');
        if (!empty($CFG->creatornewroleid) && $enroluser && !is_enrolled($context, $userid, 'moodle/role:assign')) {
            enrol_try_internal_enrol($course->id, $userid, $CFG->creatornewroleid);
        }
        return (int) $course->id;
    }
}
