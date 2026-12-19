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
use context_course;
use core\context\module;
use core\context_helper;
use core_courseformat\formatactions;
use core_text;
use mod_smoothlingua\local\content\text_storage;
use mod_subsection\permission;
use moodle_exception;
use stdClass;
use Throwable;

/**
 * Разрешает и материализует физические места импорта в курсе Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class placement {
    /** @var int Предельная длина имён course_sections и subsection. */
    private const int NAME_LIMIT = 1333;

    /** @var stdClass Целевой действующий курс. */
    private readonly stdClass $course;

    /** @var array<int, array<int, stdClass>> Снимок для поиска по именам, не для подтверждения места. */
    private array $subsectioncandidates = [];

    /**
     * Проверяет область импорта и права инициатора для текущей операции.
     *
     * @param stdClass $job Задание импорта под блокировками.
     * @param string $operation Операция для диагностики.
     * @param array $profile Пределы дедлайна и объёмов.
     */
    private function __construct(
        private readonly stdClass $job,
        private readonly string $operation,
        private readonly array $profile,
    ) {
        global $DB;

        $DB->mark_tables_for_primary(
            'course', 'course_categories', 'context', 'course_sections', 'course_modules', 'modules', 'subsection',
            'smoothlingua_import', 'smoothlingua_imp_scope', 'smoothlingua_imp_lesson', 'smoothlingua_scope',
        );
        $courseid = (int) $job->courseid;
        $course = $DB->get_record('course', ['id' => $courseid]);
        if ($course === false || !choices::can_use_course($course, (int) $job->userid, !empty($job->createdcourse))) {
            throw new moodle_exception('importtargetunavailable', 'mod_smoothlingua');
        }
        $this->course = $course;
    }

    /**
     * Сохраняет ожидаемое место или выставляет запрос выбора для workflow.
     *
     * @param int $planscopeid Строка плана добавления под блокировками задания и курса.
     */
    public static function resolve(int $planscopeid): void {
        global $DB;

        $scope = self::plan_scope($planscopeid);
        $placement = new self(self::job((int) $scope->importid), 'scopechoice', deadline::profile());
        $placement->require_add();
        self::require_course_bounds((int) $placement->course->id, 'scopechoice');
        $placement->resolve_scope($scope);
    }

    /**
     * Проверяет пакет в пределах профиля до первого изменения объектов курса.
     *
     * @param int $importid Подготовленное задание под блокировками задания и курса.
     * @param int $deadlinens Рабочий дедлайн в шкале hrtime(true).
     * @return 'done'|'deferred' Прогноз готов либо работу следует перенести в свежий процесс.
     */
    public static function preflight(int $importid, int $deadlinens): string {
        $profile = deadline::profile();
        $operation = 'coursepreflight';
        $minimum = $profile['minadmittedns'][$operation];
        $fresh = $profile['maxfreshworkns'];
        self::require_limit($operation, 'budget', $fresh, $minimum, $importid);
        if ($deadlinens - hrtime(true) < $minimum) {
            return 'deferred';
        }

        $placement = new self(self::job($importid), $operation, $profile);
        $placement->require_prepared();
        $bounds = self::course_bounds((int) $placement->course->id, $operation, $profile);
        match ($placement->job->mode) {
            'add' => $placement->preflight_add($bounds),
            'replace' => $placement->preflight_replace(),
            default => $placement->changed($importid),
        };
        if (hrtime(true) >= $deadlinens) {
            throw new moodle_exception('importprofilelimit', 'mod_smoothlingua', '', [
                'operation' => $operation, 'reason' => 'budget', 'subjectid' => $importid,
            ]);
        }
        return 'done';
    }

    /**
     * Привязывает разрешённое место к штатной секции под внешней транзакцией рабочего процесса.
     *
     * @param int $planscopeid Строка плана добавления под блокировками задания и курса.
     * @return int Постоянный ID строки course_sections.
     */
    public static function materialize(int $planscopeid): int {
        global $DB;

        $scope = self::plan_scope($planscopeid);
        $placement = new self(self::job((int) $scope->importid), 'placescope', deadline::profile());
        $placement->require_add();
        $placement->require_prepared();
        $bounds = self::course_bounds((int) $placement->course->id, 'placescope', $placement->profile);
        $transaction = $DB->start_delegated_transaction();
        try {
            $sectionid = $placement->materialize_scope($scope, $bounds);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
            throw $exception;
        }
        $transaction->allow_commit();
        return $sectionid;
    }

    /**
     * Ограничивает чтение полной modinfo курса перед родными операциями placement, publisher и ordering.
     *
     * @param int $courseid Проверенный вызывающим кодом курс операции.
     * @param string $operation Операция для диагностики при позднем изменении курса.
     * @throws moodle_exception При превышении профильного объёма Moodle данных.
     */
    public static function require_course_bounds(int $courseid, string $operation): void {
        self::course_bounds($courseid, $operation, deadline::profile());
    }

    /**
     * Проверяет видимость физического раздела при показе, подтверждении и публикации места.
     *
     * @param bool $visible Нативный флаг видимости раздела.
     * @param context_course $context Контекст подтверждённого курса.
     * @param int $userid Инициатор импорта.
     * @return bool Может ли инициатор использовать раздел.
     */
    public static function can_view_section(bool $visible, context_course $context, int $userid): bool {
        return $visible || has_capability('moodle/course:viewhiddensections', $context, $userid);
    }

    /**
     * Проверяет видимость CM, которому Moodle делегирует раздел назначения.
     *
     * @param bool $visible Нативный флаг видимости CM подраздела.
     * @param int $cmid Проверенный ID владельца подраздела.
     * @param int $userid Инициатор импорта.
     * @return bool Может ли инициатор использовать подраздел.
     */
    public static function can_view_subsection_module(bool $visible, int $cmid, int $userid): bool {
        if ($visible) {
            return true;
        }
        $context = module::instance($cmid, IGNORE_MISSING);
        return $context !== false && has_capability('moodle/course:viewhiddenactivities', $context, $userid);
    }

    /**
     * Считает объекты ограниченными выборками, затем проверяет длины нативных sequence на стороне БД.
     *
     * @param int $courseid Физический ID курса.
     * @param string $operation Операция для диагностики.
     * @param array $profile Действующие пределы.
     * @return array{cms:int,sections:int} Текущие числа штатных объектов.
     */
    private static function course_bounds(int $courseid, string $operation, array $profile): array {
        global $DB;

        $bounds = [];
        foreach (['cms' => 'course_modules', 'sections' => 'course_sections'] as $name => $table) {
            $key = 'maxcourse' . $name;
            $limit = $profile[$key];
            $rows = $DB->get_records($table, ['course' => $courseid], 'id ASC', 'id', 0, $limit + 1);
            $bounds[$name] = count($rows);
            self::require_limit($operation, $key, $limit, $bounds[$name], $courseid);
        }
        $length = $DB->sql_length('sequence');
        $limit = $profile['maxsequencebytes'];
        $rows = $DB->get_records_select(
            'course_sections',
            "course = :courseid AND $length > :limit",
            ['courseid' => $courseid, 'limit' => $limit],
            'id ASC',
            "id, $length AS sequencebytes",
            0,
            1,
        );
        if ($rows !== []) {
            $section = reset($rows);
            self::require_limit($operation, 'maxsequencebytes', $limit, (int) $section->sequencebytes, (int) $section->id);
        }
        return $bounds;
    }

    /**
     * Обрабатывает новую строку либо подтверждённый оператором выбор места.
     *
     * @param stdClass $scope Строка места плана.
     */
    private function resolve_scope(stdClass $scope): void {
        global $DB;

        $parentplan = $this->parent_plan($scope);
        $parent = $this->physical_parent($parentplan);
        if ($scope->status === 'resolved') {
            if ($scope->sectionid !== null) {
                $this->selected_section($scope, $parent);
            } else if ($scope->kind === 'root') {
                $this->changed((int) $scope->id);
            }
            return;
        }
        if ($scope->status !== 'pending' || $scope->sectionid !== null) {
            $this->changed((int) $scope->id);
        }
        if ($scope->kind === 'root') {
            $this->request_choice($scope, 'root');
            return;
        }

        $candidates = $this->candidates($scope, $parent);
        if (count($candidates) > 1) {
            $this->request_choice($scope, 'scope');
            return;
        }
        $sectionid = array_key_first($candidates);
        if ($sectionid === null) {
            $this->require_native_name($scope, $parentplan);
        } else if ($this->section_by_id($scope->kind, (int) $sectionid, $parent) === null) {
            $this->changed((int) $scope->id);
        }
        $DB->update_record('smoothlingua_imp_scope', ['id' => $scope->id, 'status' => 'resolved', 'sectionid' => $sectionid]);
    }

    /**
     * Записывает вид и строку ожидаемого выбора для workflow::advance().
     *
     * @param stdClass $scope Строка места, для которого нужен выбор.
     * @param string $action Корень или неоднозначное именованное место.
     */
    private function request_choice(stdClass $scope, string $action): void {
        global $DB;

        $DB->update_record('smoothlingua_import', [
            'id' => $this->job->id, 'pendingaction' => $action, 'choicescopeid' => $scope->id,
        ]);
    }

    /**
     * Сверяет структуру плана и читает родителя только в том же задании.
     *
     * @param stdClass $scope Строка места.
     * @return stdClass|null Разрешённый родитель либо отсутствие родителя у верхнего уровня.
     */
    private function parent_plan(stdClass $scope): ?stdClass {
        global $DB;

        if ($scope->kind === 'root' || $scope->kind === 'unit') {
            if ($scope->parentid !== null) {
                $this->changed((int) $scope->id);
            }
            return null;
        }
        if ($scope->kind !== 'section' || $scope->parentid === null) {
            $this->changed((int) $scope->id);
        }
        $parent = $DB->get_record('smoothlingua_imp_scope', ['id' => $scope->parentid, 'importid' => $this->job->id]);
        if ($parent === false || !in_array($parent->kind, ['root', 'unit'], true) || $parent->parentid !== null
                || !in_array($parent->status, ['resolved', 'materialized', 'ordered'], true)) {
            $this->changed((int) $scope->id);
        }
        return $parent;
    }

    /**
     * Проверяет стабильный ID выбранного родителя или будущий родительский юнит.
     *
     * @param stdClass|null $parent Строка плана родительского раздела.
     * @return stdClass|null Физическая секция, если она уже выбрана.
     */
    private function physical_parent(?stdClass $parent): ?stdClass {
        if ($parent === null || ($parent->sectionid === null && $parent->kind === 'unit' && $parent->status === 'resolved')) {
            return null;
        }
        return $this->selected_section($parent, null);
    }

    /**
     * Перепроверяет выбранный раздел по ID, курсу и родителю после возможных изменений в Moodle.
     *
     * @param stdClass $scope Строка места с выбранным ID.
     * @param stdClass|null $parent Действующий родительский раздел для Subsection.
     * @return stdClass Действующий нативный раздел.
     */
    private function selected_section(stdClass $scope, ?stdClass $parent): stdClass {
        $section = $this->section_by_id($scope->kind, (int) $scope->sectionid, $parent);
        if ($section === null) {
            $this->changed((int) $scope->id);
        }
        return $section;
    }

    /**
     * Проверяет физическую секцию с учётом правил её вида.
     *
     * @param string $kind Вид строки плана.
     * @param int $sectionid Проверяемый ID Moodle.
     * @param stdClass|null $parent Проверенный физический родитель подраздела.
     * @return stdClass|null Допустимый раздел и его нативные поля.
     * @throws moodle_exception Если существующее место скрыто от инициатора.
     */
    private function section_by_id(string $kind, int $sectionid, ?stdClass $parent): ?stdClass {
        global $DB;

        if ($sectionid <= 0) {
            return null;
        }
        if ($kind === 'section') {
            return $parent === null ? null : $this->subsection_by_id($sectionid, (int) $parent->id);
        }
        $section = $DB->get_record(
            'course_sections',
            ['id' => $sectionid, 'course' => $this->course->id],
            'id,course,section,name,component,visible',
        );
        $minsection = $kind === 'unit' ? 1 : 0;
        if ($section === false || !empty($section->component) || (int) $section->section < $minsection) {
            return null;
        }
        $context = context_course::instance((int) $this->course->id);
        if (!self::can_view_section((bool) $section->visible, $context, (int) $this->job->userid)) {
            $this->permission_denied();
        }
        $section->sequence = $this->bounded_sequence($sectionid);
        return $section;
    }

    /**
     * Перечитывает выбранный подраздел и последовательность родителя по физическим ID.
     *
     * @param int $sectionid Проверяемый раздел.
     * @param int $parentid Ожидаемый физический родитель.
     * @return stdClass|null Делегированная секция действующего владельца в этом месте.
     * @throws moodle_exception Если раздел или его владелец скрыт от инициатора.
     */
    private function subsection_by_id(int $sectionid, int $parentid): ?stdClass {
        $section = $this->native_subsections(null, $sectionid)[$sectionid] ?? null;
        if ($section === null || (int) $section->parentsectionid !== $parentid) {
            return null;
        }
        $parent = $this->section_by_id('root', $parentid, null);
        if ($parent === null || !in_array((string) $section->cmid, explode(',', $parent->sequence), true)) {
            return null;
        }
        $context = context_course::instance((int) $this->course->id);
        $userid = (int) $this->job->userid;
        if (!self::can_view_section((bool) $section->visible, $context, $userid)
                || !self::can_view_subsection_module((bool) $section->cmvisible, (int) $section->cmid, $userid)) {
            $this->permission_denied();
        }
        return $section;
    }

    /**
     * Читает действующих нативных владельцев по родителю для поиска или по ID для проверки.
     *
     * @param int|null $parentid Физический родитель для поиска нескольких подразделов.
     * @param int|null $sectionid Физический ID одного подраздела при точной проверке.
     * @return array<int, stdClass> Делегированные секции с подтверждённым единственным владельцем.
     */
    private function native_subsections(?int $parentid, ?int $sectionid): array {
        global $DB;

        $criteria = $sectionid === null ? 'cm.section = :physicalid' : 'ds.id = :physicalid';
        $sql = "SELECT ds.id, ds.course, ds.section, ds.name, ds.component, ds.itemid, ds.visible, cm.id AS cmid,
                       cm.section AS parentsectionid, cm.visible AS cmvisible
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {subsection} sub ON sub.id = cm.instance AND sub.course = cm.course
                  JOIN {course_sections} ds ON ds.course = cm.course AND ds.itemid = cm.instance
                                           AND ds.component = :component
                 WHERE cm.course = :courseid AND $criteria AND cm.deletioninprogress = 0
                   AND NOT EXISTS (SELECT 1 FROM {course_sections} otherds
                                    WHERE otherds.component = ds.component AND otherds.itemid = ds.itemid
                                      AND otherds.id <> ds.id)
                   AND NOT EXISTS (SELECT 1 FROM {course_modules} othercm
                                    WHERE othercm.module = cm.module AND othercm.instance = cm.instance
                                      AND othercm.deletioninprogress = 0 AND othercm.id <> cm.id)";
        return $DB->get_records_sql($sql, [
            'modname' => 'subsection', 'component' => 'mod_subsection', 'courseid' => $this->course->id,
            'physicalid' => $sectionid ?? $parentid,
        ], 0, $this->profile['maxcoursesections'] + 1);
    }

    /**
     * Находит действующую сохранённую связь, затем ищет точные совпадения имени.
     *
     * @param stdClass $scope Строка именованного места.
     * @param stdClass|null $parent Физический родитель для Subsection.
     * @return array<int, stdClass> Возможные цели по ID Moodle.
     */
    private function candidates(stdClass $scope, ?stdClass $parent): array {
        global $DB;

        $title = $this->source_title($scope);
        if ($scope->kind === 'section' && $parent === null) {
            return [];
        }
        $mapping = $this->mapping($scope->kind, $title, $parent, null);
        if ($mapping !== false && $this->mapping_parent_matches($mapping, $parent)) {
            $section = $this->section_by_id($scope->kind, (int) $mapping->sectionid, $parent);
            if ($section !== null) {
                return [(int) $section->id => $section];
            }
        }
        if ($scope->kind === 'section') {
            $parentid = (int) $parent->id;
            $sections = $this->subsectioncandidates[$parentid] ??= $this->native_subsections($parentid, null);
            $sequence = array_fill_keys(explode(',', $parent->sequence), true);
            return array_filter($sections, static fn(stdClass $section): bool =>
                $section->name === $title && isset($sequence[$section->cmid]));
        }
        $sections = $DB->get_records_select(
            'course_sections',
            'course = :courseid AND section > 0 AND (component IS NULL OR component = :emptycomponent)',
            ['courseid' => $this->course->id, 'emptycomponent' => ''],
            'id ASC',
            'id,name',
            0,
            $this->profile['maxcoursesections'] + 1,
        );
        return array_filter($sections, static fn(stdClass $section): bool => $section->name === $title);
    }

    /**
     * Получает выбранную цель либо повторно проверяет ранее пустое место.
     *
     * @param stdClass $scope Разрешённая строка плана.
     * @param stdClass|null $parent Физический родитель для Subsection.
     * @return stdClass|null Действующий раздел либо необходимость его создания.
     */
    private function planned_target(stdClass $scope, ?stdClass $parent): ?stdClass {
        if (!in_array($scope->status, ['resolved', 'materialized', 'ordered'], true)) {
            $this->changed((int) $scope->id);
        }
        if ($scope->sectionid !== null) {
            $section = $this->selected_section($scope, $parent);
            if ($scope->status !== 'resolved') {
                $this->require_materialized_mapping($scope, $section, $parent);
            }
            return $section;
        }
        if ($scope->kind === 'root' || $scope->status !== 'resolved') {
            $this->changed((int) $scope->id);
        }
        $candidates = $this->candidates($scope, $parent);
        if (count($candidates) > 1) {
            $this->changed((int) $scope->id);
        }
        if ($candidates === []) {
            return null;
        }
        $section = $this->section_by_id($scope->kind, (int) array_key_first($candidates), $parent);
        if ($section === null) {
            $this->changed((int) $scope->id);
        }
        return $section;
    }

    /**
     * Материализует одну строку и сохраняет постоянную привязку в той же транзакции.
     *
     * @param stdClass $scope Разрешённое место.
     * @param array{cms:int,sections:int} Текущие числа штатных объектов.
     * @return int Физический ID секции.
     */
    private function materialize_scope(stdClass $scope, array $bounds): int {
        global $DB;

        $parentplan = $this->parent_plan($scope);
        $parent = $this->physical_parent($parentplan);
        if ($parentplan !== null) {
            $this->require_materialized_parent($parentplan, $parent);
        }
        $section = $this->planned_target($scope, $parent);
        $created = $section === null;
        if ($created) {
            $section = $this->create_section($scope, $parentplan, $parent, $bounds);
        }
        $sectionid = (int) $section->id;
        if ($scope->status !== 'resolved') {
            return $sectionid;
        }
        $scopeid = $this->bind_scope($scope, $parentplan, $sectionid);
        $DB->update_record('smoothlingua_imp_scope', [
            'id' => $scope->id, 'sectionid' => $sectionid, 'scopeid' => $scopeid,
            'status' => 'materialized', 'created' => (int) $created,
        ]);
        return $sectionid;
    }

    /**
     * Сверяет постоянную связь родителя перед использованием её ID в дочерней привязке.
     *
     * @param stdClass $plan Строка плана родительского раздела.
     * @param stdClass|null $parent Физический родитель из той же строки плана.
     */
    private function require_materialized_parent(stdClass $plan, ?stdClass $parent): void {
        if ($parent === null || !in_array($plan->status, ['materialized', 'ordered'], true)) {
            $this->changed((int) $plan->id);
        }
        $this->require_materialized_mapping($plan, $parent, null);
    }

    /**
     * Подтверждает, что уже сохранённая строка плана использует ту же постоянную привязку.
     *
     * @param stdClass $scope Материализованное или упорядоченное место.
     * @param stdClass $section Проверенный физический раздел места.
     * @param stdClass|null $parent Проверенный физический родитель подраздела.
     */
    private function require_materialized_mapping(stdClass $scope, stdClass $section, ?stdClass $parent): void {
        $sectionid = (int) $section->id;
        $title = $scope->kind === 'root' ? '' : $this->source_title($scope);
        $mapping = $this->mapping($scope->kind, $title, $parent, $sectionid);
        if ($mapping === false || (int) $mapping->id !== (int) $scope->scopeid || (int) $mapping->sectionid !== $sectionid
                || !$this->mapping_parent_matches($mapping, $parent)) {
            $this->changed((int) $scope->id);
        }
    }

    /**
     * Находит существующую стабильную привязку и сверяет исходные данные после сравнения ключей.
     *
     * @param string $kind Вид места в плане.
     * @param string $title Точное исходное имя либо снимок выбранного корня.
     * @param stdClass|null $parent Физический родитель подраздела.
     * @param int|null $sectionid Физический ID для ключа корня.
     * @return stdClass|false Привязка либо её отсутствие.
     */
    private function mapping(string $kind, string $title, ?stdClass $parent, ?int $sectionid): stdClass|false {
        global $DB;

        $key = self::scope_key($kind, $title, $parent === null ? null : (int) $parent->id, $sectionid);
        $mapping = $DB->get_record('smoothlingua_scope', ['courseid' => $this->course->id, 'scopekey' => $key]);
        if ($mapping !== false && ($mapping->kind !== ($kind === 'root' ? 'flat' : $kind)
                || ($kind !== 'root' && text_storage::decode($mapping->sourcetitle) !== $title))) {
            $this->changed((int) $mapping->id);
        }
        return $mapping;
    }

    /**
     * Сверяет физический родительский раздел, общий для привязок flat и unit.
     *
     * @param stdClass $mapping Проверяемая постоянная привязка.
     * @param stdClass|null $parent Действующий родительский раздел.
     * @return bool Указывает ли привязка на нужного физического родителя.
     */
    private function mapping_parent_matches(stdClass $mapping, ?stdClass $parent): bool {
        global $DB;

        if ($parent === null) {
            return $mapping->parentid === null;
        }
        $mappingparent = $DB->get_record('smoothlingua_scope', [
            'id' => $mapping->parentid, 'courseid' => $this->course->id, 'sectionid' => $parent->id, 'parentid' => null,
        ], 'id,kind');
        return $mappingparent !== false && ($mappingparent->kind === 'flat'
            || ($mappingparent->kind === 'unit' && (int) $parent->section > 0));
    }

    /**
     * Сохраняет новую или обновляет утратившую действующую цель привязку.
     *
     * @param stdClass $scope Разрешённое место.
     * @param stdClass|null $parentplan Материализованный родитель в плане.
     * @param int $sectionid Физический ID целевого места.
     * @return int ID постоянной привязки.
     */
    private function bind_scope(stdClass $scope, ?stdClass $parentplan, int $sectionid): int {
        global $DB;

        $parent = $this->physical_parent($parentplan);
        $section = $this->section_by_id($scope->kind, $sectionid, $parent);
        if ($section === null) {
            $this->changed((int) $scope->id);
        }
        $title = $scope->kind === 'root' ? (text_storage::decode($scope->title) ?? $section->name ?? '')
            : $this->source_title($scope);
        $mapping = $this->mapping($scope->kind, $title, $parent, $sectionid);
        if ($mapping !== false && (int) $mapping->sectionid === $sectionid && $this->mapping_parent_matches($mapping, $parent)) {
            return (int) $mapping->id;
        }
        $parentid = $parentplan === null ? null : (int) $parentplan->scopeid;
        if ($mapping !== false) {
            $this->rebind_scope($scope, $parent, $sectionid, $parentid, $mapping);
            return (int) $mapping->id;
        }
        return (int) $DB->insert_record('smoothlingua_scope', [
            'courseid' => $this->course->id,
            'parentid' => $parentid,
            'kind' => $scope->kind === 'root' ? 'flat' : $scope->kind,
            'sourcetitle' => text_storage::encode($title),
            'scopekey' => self::scope_key($scope->kind, $title, $parent === null ? null : (int) $parent->id, $sectionid),
            'sectionid' => $sectionid,
        ]);
    }

    /**
     * Перепривязывает собственный ключ, разобрав прежние ссылки до изменения его смысла.
     *
     * @param stdClass $scope Подтверждённое место плана.
     * @param stdClass|null $parent Физический родитель нового места.
     * @param int $sectionid Новый физический раздел.
     * @param int|null $parentid Подтверждённая привязка родителя в плагине.
     * @param stdClass $mapping Ранее прочитанная привязка по точному ключу курса.
     */
    private function rebind_scope(stdClass $scope, ?stdClass $parent, int $sectionid, ?int $parentid, stdClass $mapping): void {
        global $DB;

        $oldsectionid = (int) $mapping->sectionid;
        $mappingid = (int) $mapping->id;
        $this->require_stale_mapping($scope, $parent, $sectionid, $mapping);
        if ($oldsectionid !== $sectionid) {
            $this->detach_scope_references([$mappingid], $sectionid);
        }
        if ($mapping->kind === 'unit') {
            $this->remove_stale_children($mappingid, $oldsectionid);
        }
        if ($this->section_by_id($scope->kind, $sectionid, $parent) === null || !$DB->record_exists('smoothlingua_scope', [
            'id' => $mappingid, 'courseid' => $this->course->id, 'kind' => $mapping->kind,
            'scopekey' => $mapping->scopekey, 'sectionid' => $oldsectionid, 'parentid' => $mapping->parentid,
        ])) {
            $this->changed((int) $scope->id);
        }
        $this->require_stale_mapping($scope, $parent, $sectionid, $mapping);
        $DB->update_record('smoothlingua_scope', ['id' => $mappingid, 'parentid' => $parentid, 'sectionid' => $sectionid]);
    }

    /**
     * Проверяет, что прежняя привязка утратила место, сохраняя занятые и чужие связи.
     *
     * @param stdClass $scope Подтверждённое место плана.
     * @param stdClass|null $parent Физический родитель нового места.
     * @param int $sectionid Новый физический раздел.
     * @param stdClass $mapping Проверяемый ключ этого курса.
     */
    private function require_stale_mapping(stdClass $scope, ?stdClass $parent, int $sectionid, stdClass $mapping): void {
        global $DB;

        $oldsectionid = (int) $mapping->sectionid;
        if ($parent === null) {
            if ($mapping->kind !== 'unit' || $mapping->parentid !== null
                    || $this->section_by_id('unit', $oldsectionid, null) !== null) {
                $this->changed((int) $scope->id);
            }
            return;
        }
        if ($mapping->parentid !== null && !$this->mapping_parent_matches($mapping, $parent)
                && $DB->record_exists('smoothlingua_scope', ['id' => $mapping->parentid])) {
            $this->changed((int) $scope->id);
        }
        if ($oldsectionid === $sectionid
                || !$DB->record_exists('course_sections', ['id' => $oldsectionid, 'course' => $this->course->id])) {
            return;
        }
        $oldsection = $this->native_subsections(null, $oldsectionid)[$oldsectionid] ?? null;
        if ($oldsection === null || (int) $oldsection->parentsectionid === (int) $parent->id) {
            $this->changed((int) $scope->id);
        }
    }

    /**
     * Снимает ссылки дочерних ключей, рассчитанных для прежнего физического юнита.
     *
     * @param int $mappingid Родительская привязка, которую предстоит перепривязать.
     * @param int $oldsectionid Прежний физический родитель.
     */
    private function remove_stale_children(int $mappingid, int $oldsectionid): void {
        global $DB;

        $limit = $this->profile['maxcoursesections'];
        $children = $DB->get_records(
            'smoothlingua_scope',
            ['parentid' => $mappingid],
            'id ASC',
            'id, courseid, kind, sourcetitle, scopekey',
            0,
            $limit + 1,
        );
        if ($children === []) {
            return;
        }
        $this->check_limit('maxcoursesections', count($children), $mappingid);
        foreach ($children as $child) {
            $title = text_storage::decode($child->sourcetitle);
            if ((int) $child->courseid !== (int) $this->course->id || $child->kind !== 'section' || $title === null
                    || $oldsectionid <= 0 || $child->scopekey !== self::scope_key('section', $title, $oldsectionid, null)) {
                $this->changed((int) $child->id);
            }
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($children), SQL_PARAMS_NAMED);
        if ($DB->record_exists_select('smoothlingua_scope', "parentid $insql", $params)) {
            $this->changed($mappingid);
        }
        $this->detach_scope_references(array_keys($children));
        $DB->delete_records_select('smoothlingua_scope', "id $insql AND parentid = :parentid AND courseid = :courseid", $params + [
            'parentid' => $mappingid, 'courseid' => $this->course->id,
        ]);
    }

    /**
     * Снимает собственные ссылки, которые перестанут соответствовать физическому размещению.
     *
     * @param int[] $mappingids Проверенные изменяемые или удаляемые привязки курса.
     * @param int|null $sectionid Раздел, которому продолжит соответствовать перепривязанный ключ.
     */
    private function detach_scope_references(array $mappingids, ?int $sectionid = null): void {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal($mappingids, SQL_PARAMS_NAMED);
        $params['courseid'] = $this->course->id;
        $lessons = "scopeid $insql AND courseid = :courseid";
        $plans = "scopeid $insql AND importid IN (SELECT id FROM {smoothlingua_import} WHERE courseid = :courseid)";
        $lessonparams = $params;
        $planparams = $params;
        if ($sectionid !== null) {
            $lessons .= ' AND NOT EXISTS (SELECT 1 FROM {smoothlingua} sl
                                            JOIN {course_modules} cm ON cm.instance = sl.id AND cm.course = sl.course
                                            JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                                           WHERE sl.lessonid = {smoothlingua_lesson}.id AND sl.course = :cmcourseid
                                             AND cm.section = :sectionid AND cm.deletioninprogress = 0)';
            $plans .= ' AND (sectionid IS NULL OR sectionid <> :sectionid)';
            $lessonparams += ['sectionid' => $sectionid, 'modname' => 'smoothlingua', 'cmcourseid' => $this->course->id];
            $planparams['sectionid'] = $sectionid;
        }
        $DB->set_field_select('smoothlingua_lesson', 'scopeid', null, $lessons, $lessonparams);
        $DB->set_field_select('smoothlingua_imp_scope', 'scopeid', null, $plans, $planparams);
    }

    /**
     * Вычисляет ключ по виду и физическим ID Moodle, сохраняя исходные байты имени.
     *
     * @param string $kind Вид места в плане: root для постоянного вида flat, unit или section.
     * @param string $title Точное исходное имя.
     * @param int|null $parentsectionid Физический ID родителя подраздела.
     * @param int|null $sectionid Физический ID корня.
     * @return string Строчный SHA-256 постоянной привязки.
     * @throws coding_exception При неизвестном виде или отсутствии обязательного физического ID.
     */
    public static function scope_key(string $kind, string $title, ?int $parentsectionid, ?int $sectionid): string {
        if (($kind === 'root' && ($sectionid === null || $sectionid <= 0))
                || ($kind === 'section' && ($parentsectionid === null || $parentsectionid <= 0))) {
            throw new coding_exception('Missing physical section ID for SmoothLingua scope key');
        }
        return hash('sha256', match ($kind) {
            'root' => "flat\0" . $sectionid,
            'unit' => "unit\0" . $title,
            'section' => "section\0" . $parentsectionid . "\0" . $title,
            default => throw new coding_exception('Unknown SmoothLingua scope kind'),
        });
    }

    /**
     * Создаёт допущенный обычный раздел либо штатный Subsection, возвращая проверенную секцию.
     *
     * @param stdClass $scope Строка места с проверяемым новым именем.
     * @param stdClass|null $parentplan Материализованный родитель в плане.
     * @param stdClass|null $parent Физический родитель подраздела.
     * @param array{cms:int,sections:int} Текущее число штатных объектов.
     * @return stdClass Физическая секция после штатной операции.
     */
    private function create_section(stdClass $scope, ?stdClass $parentplan, ?stdClass $parent, array $bounds): stdClass {
        $title = $this->require_native_name($scope, $parentplan);
        $this->check_limit('maxcoursesections', $bounds['sections'] + 1, (int) $this->course->id);
        if ($scope->kind === 'unit') {
            $this->require_unit_permission();
            return $this->create_unit($title);
        }
        $this->check_limit('maxcoursecms', $bounds['cms'] + 1, (int) $this->course->id);
        $this->check_section_capacity((int) $parent->id, 1);
        return $this->create_subsection($parent, $title);
    }

    /**
     * Добавляет юнит последним обычным разделом и присваивает ему точное имя.
     *
     * @param string $title Допущенное Moodle имя раздела.
     * @return stdClass Штатная секция с постоянным ID.
     */
    private function create_unit(string $title): stdClass {
        $actions = formatactions::section($this->course);
        $created = $actions->create();
        self::require_course_bounds((int) $this->course->id, $this->operation);
        $section = get_fast_modinfo($this->course)->get_section_info_by_id((int) $created->id, MUST_EXIST);
        if (!$actions->update($section, ['name' => $title])) {
            $this->changed((int) $created->id);
        }
        $created->name = $title;
        return $created;
    }

    /**
     * Добавляет Subsection штатным вызовом с актуальным относительным номером родителя.
     *
     * @param stdClass $parent Действующая обычная секция курса.
     * @param string $title Допущенное Moodle имя подраздела.
     * @return stdClass Проверенная делегированная секция.
     */
    private function create_subsection(stdClass $parent, string $title): stdClass {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/modlib.php');
        $parentid = (int) $parent->id;
        $parentinfo = get_fast_modinfo($this->course)->get_section_info_by_id($parentid);
        $parent = $this->section_by_id('root', $parentid, null);
        if ($parent === null || $parentinfo === null || $parentinfo->is_delegated()
                || (int) $parentinfo->sectionnum !== (int) $parent->section) {
            $this->changed($parentid);
        }
        $this->require_subsection_permission($parentinfo);
        $moduleinfo = add_moduleinfo((object) [
            'module' => (int) $DB->get_field('modules', 'id', ['name' => 'subsection'], MUST_EXIST),
            'modulename' => 'subsection', 'course' => (int) $this->course->id, 'section' => (int) $parentinfo->sectionnum,
            'name' => $title, 'groupmode' => 0, 'groupingid' => 0, 'visible' => 1, 'visibleoncoursepage' => 1,
        ], $this->course);
        return $this->created_subsection($parentid, (int) $moduleinfo->coursemodule, $title);
    }

    /**
     * Подтверждает принадлежность и имя созданной core делегированной секции.
     *
     * @param int $parentid Физический ID обычного родителя.
     * @param int $cmid Moodle ID нового Subsection.
     * @param string $title Ожидаемое исходное имя.
     * @return stdClass Подтверждённая свежая секция.
     */
    private function created_subsection(int $parentid, int $cmid, string $title): stdClass {
        self::require_course_bounds((int) $this->course->id, $this->operation);
        $cm = get_fast_modinfo($this->course)->get_cm($cmid);
        $delegated = $cm->get_delegated_section_info();
        if ($cm->modname !== 'subsection' || (int) $cm->section !== $parentid || $delegated === null) {
            $this->changed($parentid);
        }
        $parent = $this->section_by_id('root', $parentid, null);
        $section = $this->section_by_id('section', (int) $delegated->id, $parent);
        if ($section === null || (int) $section->cmid !== $cmid || $section->name !== $title) {
            $this->changed($parentid);
        }
        return $section;
    }

    /**
     * Проверяет объёмы добавления с учётом будущих разделов, уроков и CM подразделов.
     *
     * @param array{cms:int,sections:int} Текущие числа штатных объектов.
     */
    private function preflight_add(array $bounds): void {
        $this->require_module_permission('smoothlingua');
        [$keys, $newsections, $newcms] = $this->planned_sections();
        $courseid = (int) $this->course->id;
        $this->check_limit('maxcoursesections', $bounds['sections'] + $newsections, $courseid);
        $weights = $this->planned_weights($keys, $newcms);
        $this->check_limit('maxcoursecms', $bounds['cms'] + array_sum($newcms), $courseid);
        foreach ($newcms as $key => $additional) {
            $sectionid = $key > 0 ? $key : null;
            $subjectid = abs($key);
            $count = $this->check_section_capacity($sectionid, $additional, $subjectid);
            $weightbytes = ($weights[$key] ?? 0) + $this->live_weight_bytes($sectionid);
            $this->check_limit('maxsectionweightbytes', $weightbytes, $subjectid);
            $this->check_limit('maxorderplanbytes', self::orderplan_bytes($count), $subjectid);
        }
    }

    /**
     * Строит прогноз мест, используя отрицательный ID плана для ещё не созданной секции.
     *
     * @return array{array<int,int>,int,array<int,int>} Ключ секции на строку, будущие секции и новые CM по ключу.
     */
    private function planned_sections(): array {
        global $DB;

        $limit = $this->profile['maxcoursesections'];
        $scopes = $DB->get_records(
            'smoothlingua_imp_scope',
            ['importid' => $this->job->id],
            'sortindex ASC',
            'id,importid,parentid,kind,title,sortindex,sectionid,scopeid,status',
            0,
            $limit + 1,
        );
        $this->check_limit('maxcoursesections', count($scopes), (int) $this->course->id);
        $keys = [];
        $targets = [];
        $newsections = 0;
        $newcms = [];
        foreach ($scopes as $scope) {
            $scopeid = (int) $scope->id;
            $parentplan = $this->parent_plan($scope);
            $parentid = $parentplan === null ? null : (int) $parentplan->id;
            if ($parentid !== null && !array_key_exists($parentid, $targets)) {
                $this->changed($scopeid);
            }
            $parent = $targets[$parentid] ?? null;
            $section = $this->planned_target($scope, $parent);
            $key = $section === null ? -$scopeid : (int) $section->id;
            if (isset($newcms[$key])) {
                $this->changed($scopeid);
            }
            $targets[$scopeid] = $section;
            $keys[$scopeid] = $key;
            $newcms[$key] = 0;
            if ($section === null) {
                $this->require_native_name($scope, $parentplan);
                $this->forecast_creation($parentid, $parent, $keys, $newcms);
                $newsections++;
            }
        }
        return [$keys, $newsections, $newcms];
    }

    /**
     * Добавляет в прогноз CM штатного Subsection или проверяет право создать юнит.
     *
     * @param int|null $parentid Строка родителя в плане.
     * @param stdClass|null $parent Родитель при наличии живой секции.
     * @param array<int,int> $keys Ключи физических и будущих секций.
     * @param array<int,int> $newcms Счётчики создаваемых CM в секциях.
     */
    private function forecast_creation(?int $parentid, ?stdClass $parent, array $keys, array &$newcms): void {
        if ($parentid === null) {
            $this->require_unit_permission();
            return;
        }
        $parentinfo = $parent === null ? null : get_fast_modinfo($this->course)->get_section_info_by_id((int) $parent->id);
        if ($parent !== null && ($parentinfo === null || (int) $parentinfo->sectionnum !== (int) $parent->section)) {
            $this->changed((int) $parent->id);
        }
        $this->require_subsection_permission($parentinfo);
        $newcms[$keys[$parentid]]++;
    }

    /**
     * Прибавляет новые уроки к прогнозу, читая только длину исходного веса, без полных текстов.
     *
     * @param array<int,int> $keys Ключ секции из прогноза по ID строки плана.
     * @param array<int,int> $newcms Число будущих CM каждого места.
     * @return array<int,int> Суммарная длина новых весов по ключу места.
     */
    private function planned_weights(array $keys, array &$newcms): array {
        global $DB;

        $length = $DB->sql_length('ordertext');
        $limit = $this->profile['maxcoursecms'];
        $lessons = $DB->get_records(
            'smoothlingua_imp_lesson',
            ['importid' => $this->job->id],
            'id ASC',
            "id,planscopeid,createdcm,cmid,$length AS weightbytes",
            0,
            $limit + 1,
        );
        $this->check_limit('maxcoursecms', count($lessons), (int) $this->course->id);
        $weights = [];
        foreach ($lessons as $lesson) {
            $key = $keys[(int) $lesson->planscopeid] ?? null;
            if ($key === null) {
                $this->changed((int) $lesson->id);
            }
            if ((int) $lesson->createdcm === 1 && $lesson->cmid !== null) {
                continue;
            }
            $length = (int) $lesson->weightbytes;
            $this->check_limit('maxweightbytes', $length, (int) $lesson->id);
            $weights[$key] = ($weights[$key] ?? 0) + $length;
            $newcms[$key]++;
        }
        return $weights;
    }

    /**
     * Проверяет объём замены по фактическим CM уроков и их текущим секциям.
     */
    private function preflight_replace(): void {
        global $DB;

        $sql = "SELECT p.id, cs.id AS sectionid, cm.id AS cmid
                  FROM {smoothlingua_imp_lesson} p
             LEFT JOIN {modules} m ON m.name = :modname
             LEFT JOIN {course_modules} cm ON cm.id = p.cmid AND cm.course = :courseid AND cm.module = m.id
                                          AND cm.deletioninprogress = 0
             LEFT JOIN {smoothlingua} sl ON sl.id = cm.instance AND sl.course = cm.course AND sl.lessonid = p.lessonid
             LEFT JOIN {smoothlingua_lesson} l ON l.id = sl.lessonid AND l.courseid = sl.course
             LEFT JOIN {course_sections} cs ON cs.id = cm.section AND cs.course = l.courseid
                 WHERE p.importid = :importid";
        $limit = $this->profile['maxcoursecms'];
        $rows = $DB->get_records_sql($sql, [
            'courseid' => $this->course->id, 'importid' => $this->job->id, 'modname' => 'smoothlingua',
        ], 0, $limit + 1);
        $this->check_limit('maxcoursecms', count($rows), (int) $this->course->id);
        context_helper::preload_course((int) $this->course->id);
        $userid = (int) $this->job->userid;
        $sections = [];
        foreach ($rows as $row) {
            $sectionid = (int) $row->sectionid;
            $cmid = (int) $row->cmid;
            $context = $sectionid > 0 && $cmid > 0 ? module::instance($cmid, IGNORE_MISSING) : false;
            if ($context === false) {
                throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua', '', [
                    'operation' => $this->operation, 'subjectid' => (int) $row->id,
                ]);
            }
            if (!has_capability('moodle/course:manageactivities', $context, $userid)) {
                throw new moodle_exception('importpermissiondenied', 'mod_smoothlingua', '', [
                    'operation' => $this->operation, 'subjectid' => $cmid,
                ]);
            }
            $sections[$sectionid] = true;
        }
        foreach (array_keys($sections) as $sectionid) {
            $this->check_section_capacity($sectionid, 0);
        }
    }

    /**
     * Проверяет ожидаемую вместимость секции по записи Moodle и размеру её sequence.
     *
     * @param int|null $sectionid Физический ID либо NULL для будущей пустой секции.
     * @param int $additional Новые CM, которые будут добавлены в секцию.
     * @param int|null $subjectid Нативный ID или ID планируемого места для диагностики.
     * @return int Верхняя граница ожидаемого количества CM секции.
     */
    private function check_section_capacity(?int $sectionid, int $additional, ?int $subjectid = null): int {
        global $DB;

        $sequence = $sectionid === null ? '' : $this->bounded_sequence($sectionid);
        $sequencecount = $sequence === '' ? 0 : substr_count($sequence, ',') + 1;
        $count = $sectionid === null ? 0 : $DB->count_records('course_modules', [
            'course' => $this->course->id, 'section' => $sectionid,
        ]);
        $count = max($count, $sequencecount) + $additional;
        $subjectid ??= $sectionid ?? (int) $this->course->id;
        $this->check_limit('maxsectioncms', $count, $subjectid);
        // Будущий целочисленный ID может занять все разряды PHP int; на запятую резервируется один байт.
        $extra = $additional * (strlen((string) PHP_INT_MAX) + 1) - (int) ($additional > 0 && $sequence === '');
        $this->check_limit('maxsequencebytes', strlen($sequence) + $extra, $subjectid);
        return $count;
    }

    /**
     * Читает sequence только после ограничения длины на стороне БД.
     *
     * @param int $sectionid ID секции целевого курса.
     * @return string Актуальная штатная последовательность.
     */
    private function bounded_sequence(int $sectionid): string {
        global $DB;

        $conditions = ['id' => $sectionid, 'course' => $this->course->id];
        $length = $DB->sql_length('sequence');
        $limit = $this->profile['maxsequencebytes'];
        $section = $DB->get_record_select(
            'course_sections',
            "id = :id AND course = :course AND (sequence IS NULL OR $length <= :limit)",
            $conditions + ['limit' => $limit],
            'id,sequence',
        );
        if ($section === false) {
            $actual = $DB->get_field_select('course_sections', $length, 'id = :id AND course = :course', $conditions);
            if ($actual !== false) {
                $this->check_limit('maxsequencebytes', (int) $actual, $sectionid);
            }
            $this->changed($sectionid);
        }
        return (string) $section->sequence;
    }

    /**
     * Считает суммарный ASCII-вес опубликованных прямых уроков, не загружая их полные веса.
     *
     * @param int|null $sectionid Физическая секция либо NULL для ещё пустого места.
     * @return int Сумма длин исходных строк.
     */
    private function live_weight_bytes(?int $sectionid): int {
        global $DB;

        if ($sectionid === null) {
            return 0;
        }
        $length = $DB->sql_length('l.ordertext');
        $sql = "SELECT cm.id, $length AS weightbytes
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {smoothlingua} sl ON sl.id = cm.instance AND sl.course = cm.course
                  JOIN {smoothlingua_lesson} l ON l.id = sl.lessonid AND l.courseid = cm.course
                 WHERE cm.course = :courseid AND cm.section = :sectionid AND cm.deletioninprogress = 0
                   AND l.currentcontentid IS NOT NULL";
        $rows = $DB->get_records_sql($sql, [
            'modname' => 'smoothlingua', 'courseid' => $this->course->id, 'sectionid' => $sectionid,
        ], 0, $this->profile['maxsectioncms'] + 1);
        $this->check_limit('maxsectioncms', count($rows), $sectionid);
        $sum = 0;
        foreach ($rows as $row) {
            $length = (int) $row->weightbytes;
            $this->check_limit('maxweightbytes', $length, (int) $row->id);
            $sum += $length;
        }
        return $sum;
    }

    /**
     * Оценивает JSON порядка, включая оба списка ID и служебные поля.
     *
     * @param int $count Верхняя граница числа CM в секции.
     * @return int Максимальный размер служебного JSON в байтах.
     */
    private static function orderplan_bytes(int $count): int {
        $envelope = json_encode([
            'desired' => [], 'movable' => [], 'fingerprint' => str_repeat('0', 64), 'nextindex' => max(10, $count), 'replans' => 3,
        ], JSON_THROW_ON_ERROR);
        $arraybytes = $count === 0 ? 0 : $count * (strlen((string) PHP_INT_MAX) + 1) - 1;
        return strlen($envelope) + 2 * $arraybytes;
    }

    /**
     * Проверяет длину и очистку нового нативного имени по правилам формы Moodle 5.3.
     *
     * @param stdClass $scope Строка нового места.
     * @param stdClass|null $parentplan Родительская строка для указателя JSON.
     * @return string Допустимое точное имя Moodle.
     */
    private function require_native_name(stdClass $scope, ?stdClass $parentplan): string {
        global $CFG;

        $title = $this->source_title($scope);
        $isunit = $scope->kind === 'unit';
        $pointer = $isunit ? '/course/unit/title' : '/course' . ($parentplan->kind === 'unit' ? '/unit' : '')
            . '/sections/' . ((int) $scope->sortindex - 1) . '/title';
        $params = [
            'operation' => $this->operation, 'pointer' => $pointer, 'field' => $isunit ? 'course_sections.name' : 'subsection.name',
            'subjectid' => (int) $scope->id, 'actual' => core_text::strlen($title), 'limit' => self::NAME_LIMIT,
        ];
        if ($params['actual'] > self::NAME_LIMIT) {
            throw new moodle_exception('moodlenameoverflow', 'mod_smoothlingua', '', $params);
        }
        $paramtype = $isunit ? PARAM_RAW : (empty($CFG->formatstringstriptags) ? PARAM_CLEANHTML : PARAM_TEXT);
        if (trim($title) === '' || clean_param($title, $paramtype) !== $title) {
            throw new moodle_exception('invalidmoodlename', 'mod_smoothlingua', '', $params);
        }
        return $title;
    }

    /**
     * Читает точное исходное имя именованного места.
     *
     * @param stdClass $scope Строка плана места.
     * @return string Исходное имя из манифеста.
     */
    private function source_title(stdClass $scope): string {
        $title = text_storage::decode($scope->title);
        if ($title === null) {
            $this->changed((int) $scope->id);
        }
        return $title;
    }

    /** Проверяет режим, при котором план управляет размещением. */
    private function require_add(): void {
        if ($this->job->mode !== 'add') {
            $this->changed((int) $this->job->id);
        }
    }

    /** Проверяет барьер подготовки всех уроков перед операцией с курсовым местом. */
    private function require_prepared(): void {
        global $DB;

        if ($DB->record_exists_select('smoothlingua_imp_lesson', 'importid = :importid AND timeprepared IS NULL', [
            'importid' => $this->job->id,
        ])) {
            throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua', '', [
                'operation' => $this->operation, 'reason' => 'timeprepared', 'subjectid' => (int) $this->job->id,
            ]);
        }
    }

    /** Проверяет право создать обычный раздел Moodle. */
    private function require_unit_permission(): void {
        if (!course_get_format($this->course)->uses_sections()) {
            $this->unsupported_format();
        }
        $context = context_course::instance((int) $this->course->id);
        self::require_capabilities(['moodle/course:update'], $context, (int) $this->job->userid);
    }

    /**
     * Проверяет поддержку Subsection форматом и допуск его добавления.
     *
     * @param \section_info|null $parent Живой родитель либо будущая нативная секция.
     */
    private function require_subsection_permission(?\section_info $parent): void {
        if (!course_get_format($this->course)->supports_components()) {
            $this->unsupported_format();
        }
        $this->require_module_permission('subsection');
        if ($parent !== null && !permission::can_add_subsection($parent, (int) $this->job->userid)) {
            $this->permission_denied();
        }
    }

    /**
     * Проверяет доступность типа активности и право действующего инициатора её добавить.
     *
     * @param string $modname Имя Moodle-модуля.
     */
    private function require_module_permission(string $modname): void {
        global $CFG;

        require_once($CFG->dirroot . '/course/lib.php');
        if (!\core\plugininfo\mod::get_enabled_plugin($modname)) {
            $this->unsupported_format();
        }
        if (!course_allowed_module($this->course, $modname, (object) ['id' => (int) $this->job->userid])) {
            $this->permission_denied();
        }
    }

    /**
     * Требует все полномочия инициатора в действительном контексте курса.
     *
     * @param list<string> $capabilities Имена обязательных полномочий.
     * @param context_course $context Фактический курс.
     * @param int $userid Сохранённый инициатор импорта.
     */
    private static function require_capabilities(array $capabilities, context_course $context, int $userid): void {
        if (!has_all_capabilities($capabilities, $context, $userid)) {
            throw new moodle_exception('importpermissiondenied', 'mod_smoothlingua');
        }
    }

    /**
     * Требует профильный предел текущей операции.
     *
     * @param string $key Имя предела профиля.
     * @param int $actual Текущий или ожидаемый объём.
     * @param int $subjectid ID объекта для диагностики.
     */
    private function check_limit(string $key, int $actual, int $subjectid): void {
        self::require_limit($this->operation, $key, $this->profile[$key], $actual, $subjectid);
    }

    /**
     * Сообщает диагностируемое превышение допустимого объёма.
     *
     * @param string $operation Операция импорта.
     * @param string $reason Профильный предел или граница дедлайна.
     * @param int $limit Допустимый объём.
     * @param int $actual Текущий или ожидаемый объём.
     * @param int $subjectid ID объекта для диагностики.
     */
    private static function require_limit(string $operation, string $reason, int $limit, int $actual, int $subjectid): void {
        if ($actual > $limit) {
            throw new moodle_exception('importprofilelimit', 'mod_smoothlingua', '', [
                'operation' => $operation, 'reason' => $reason, 'limit' => $limit, 'actual' => $actual, 'subjectid' => $subjectid,
            ]);
        }
    }

    /** Останавливает импорт до записи структуры, которую курс не поддерживает. */
    private function unsupported_format(): never {
        throw new moodle_exception('importcourseformatunsupported', 'mod_smoothlingua', '', [
            'operation' => $this->operation, 'subjectid' => (int) $this->course->id,
        ]);
    }

    /** Сообщает отказ применения конкретного нативного полномочия. */
    private function permission_denied(): never {
        throw new moodle_exception('importpermissiondenied', 'mod_smoothlingua', '', [
            'operation' => $this->operation, 'subjectid' => (int) $this->course->id,
        ]);
    }

    /**
     * Сообщает потерю подтверждённой или однозначной цели.
     *
     * @param int $subjectid ID места или задания для диагностики.
     */
    private function changed(int $subjectid): never {
        throw new moodle_exception('placementchanged', 'mod_smoothlingua', '', [
            'operation' => $this->operation, 'subjectid' => $subjectid,
        ]);
    }

    /**
     * Читает строку плана из доверенного идентификатора порции.
     *
     * @param int $planscopeid ID строки плана.
     * @return stdClass Строка места импорта.
     */
    private static function plan_scope(int $planscopeid): stdClass {
        global $DB;

        return $DB->get_record('smoothlingua_imp_scope', ['id' => $planscopeid], '*', MUST_EXIST);
    }

    /**
     * Читает состояние импорта по авторитетной связи порции или строки плана.
     *
     * @param int $importid ID задания.
     * @return stdClass Поля, используемые при размещении.
     */
    private static function job(int $importid): stdClass {
        global $DB;

        return $DB->get_record('smoothlingua_import', ['id' => $importid], 'id,courseid,userid,mode,createdcourse', MUST_EXIST);
    }
}
