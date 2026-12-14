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

namespace mod_smoothlingua\local\assignment;

use cm_info;
use context_course;
use course_modinfo;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\work_tree;
use moodle_exception;
use section_info;

/**
 * Определяет действительные области учебного пути Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class course_hierarchy {
    /**
     * Возвращает путь до опубликованного урока в фактическом разделе Moodle.
     *
     * @param cm_info $cm Элемент курса в контексте операции вызывающей стороны.
     * @return list<array{scopekind:string,scopeid:int,level:string,label:string}> Путь от курса к уроку.
     */
    public static function lesson_path(cm_info $cm): array {
        [$path] = self::lesson_snapshot($cm);
        return $path;
    }

    /**
     * Возвращает опубликованный путь и данные урока для каталога и команд назначения.
     *
     * @param cm_info $cm Элемент курса после проверки доступа к нему.
     * @return array{list<array>,array}|null Допущенный путь и публикация либо недоступный урок.
     */
    public static function assignment_lesson(cm_info $cm): ?array {
        try {
            return self::lesson_snapshot($cm, foraction: true);
        } catch (moodle_exception $exception) {
            self::rethrow_unexpected($exception);
            return null;
        }
    }

    /**
     * Подтверждает выбранную преподавателем область настройки.
     *
     * @param context_course $context Контекст курса.
     * @param string $scopekind Вид ключа области.
     * @param int $scopeid ID области.
     * @return array{scopekind:string,scopeid:int,level:string,label:string,path:list<array>,
     *     cmid?:int,lessonid?:int,nodeid?:int,contentid?:int} Выбранная область с актуальным путём.
     */
    public static function for_scope(context_course $context, string $scopekind, int $scopeid): array {
        require_capability('mod/smoothlingua:managepeerassignments', $context);
        $modinfo = get_fast_modinfo((int) $context->instanceid);
        [$path, $publication] = self::resolve_scope($modinfo, $scopekind, $scopeid);
        $scope = end($path) + ['path' => $path];

        if ($publication !== null) {
            $scope['cmid'] = $publication['cmid'];
            $scope['lessonid'] = $publication['lessonid'];
        }
        if ($scopekind === 'node') {
            $scope['nodeid'] = $scopeid;
            $scope['contentid'] = $publication['contentid'];
        }
        return $scope;
    }

    /**
     * Перечисляет ближайшие доступные области текущего шага выбора.
     *
     * @param context_course $context Контекст курса.
     * @param string $scopekind Вид родительской области.
     * @param int $scopeid ID родительской области.
     * @param int $page Номер страницы, начиная с нуля.
     * @param int $perpage Размер страницы.
     * @return array{rows:list<array{scopekind:string,scopeid:int,level:string,label:string}>,total:int} Страница и число областей.
     */
    public static function children(context_course $context, string $scopekind, int $scopeid, int $page, int $perpage): array {
        require_capability('mod/smoothlingua:managepeerassignments', $context);
        $modinfo = get_fast_modinfo((int) $context->instanceid);
        [$path, $publication] = self::resolve_scope($modinfo, $scopekind, $scopeid);
        $rows = match ($scopekind) {
            'course', 'section' => self::course_children($modinfo, $path),
            'lesson', 'node' => self::publication_children($publication, end($path)),
        };
        return [
            'rows' => array_slice($rows, max(0, $page) * max(1, $perpage), max(1, $perpage)),
            'total' => count($rows),
        ];
    }

    /**
     * Перечисляет доступные потомки-уроки для предпросмотра широкой области.
     *
     * @param context_course $context Контекст курса.
     * @param string $scopekind Вид области курса или раздела.
     * @param int $scopeid ID выбранной области.
     * @param int $page Номер страницы, начиная с нуля.
     * @param int $perpage Размер страницы.
     * @return array{rows:list<array{cmid:int,lessonid:int,label:string}>,total:int} Доступные уроки.
     */
    public static function descendant_lessons(
        context_course $context,
        string $scopekind,
        int $scopeid,
        int $page,
        int $perpage,
    ): array {
        $scope = self::for_scope($context, $scopekind, $scopeid);
        if (isset($scope['cmid'])) {
            return ['rows' => [], 'total' => 0];
        }
        $modinfo = get_fast_modinfo((int) $context->instanceid);
        $rows = [];
        foreach ($modinfo->get_instances_of('smoothlingua') as $cm) {
            try {
                $path = self::lesson_path($cm);
                $prefix = array_slice($path, 0, count($scope['path']));
                if ($prefix === $scope['path']) {
                    $lesson = end($path);
                    $rows[] = ['cmid' => (int) $cm->id, 'lessonid' => $lesson['scopeid'], 'label' => $lesson['label']];
                }
            } catch (moodle_exception $exception) {
                self::rethrow_unexpected($exception);
            }
        }
        return [
            'rows' => array_slice($rows, max(0, $page) * max(1, $perpage), max(1, $perpage)),
            'total' => count($rows),
        ];
    }

    /**
     * Возвращает путь до области принятой работы после сверки публикации.
     *
     * @param cm_info $cm Действующий элемент курса.
     * @param array $publication Зафиксированная публикация из reader.
     * @param int $nodeid Постоянный ID конечной области.
     * @return list<array{scopekind:string,scopeid:int,level:string,label:string}> Путь от курса к работе.
     */
    public static function work_path(cm_info $cm, array $publication, int $nodeid): array {
        [$path, $current] = self::lesson_snapshot($cm);
        foreach (['cmid', 'courseid', 'instanceid', 'contextid', 'lessonid', 'contentid'] as $key) {
            if ($current[$key] !== ($publication[$key] ?? null)) {
                throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
            }
        }
        return array_merge($path, self::node_path($current, $nodeid));
    }

    /**
     * Проверяет личный текущий допуск участника пары к учебной работе.
     *
     * @param cm_info $cm Подтверждённый урок.
     * @param int $userid Участник пары.
     * @return bool Участник может открыть курс и сдать работу в уроке.
     */
    public static function learner_can_access(cm_info $cm, int $userid): bool {
        return can_access_course($cm->get_course(), $userid, '', true)
            && context::visible_cm((int) $cm->id, (int) $cm->course, $userid) !== null
            && is_enrolled($cm->context, $userid, 'mod/smoothlingua:submit', true);
    }

    /**
     * Разрешает область в modinfo, построенном для текущего пользователя.
     *
     * @param course_modinfo $modinfo Modinfo курса.
     * @param string $scopekind Вид области.
     * @param int $scopeid ID области.
     * @return array{list<array>,?array} Путь и публикация для выбранного урока или ноды.
     */
    private static function resolve_scope(course_modinfo $modinfo, string $scopekind, int $scopeid): array {
        $courseid = (int) $modinfo->get_course_id();
        if ($scopekind === 'course' && $scopeid === $courseid) {
            return [[self::course_row($modinfo)], null];
        }
        if ($scopekind === 'section' && $scopeid > 0) {
            return [self::section_path($modinfo, $modinfo->get_section_info_by_id($scopeid)), null];
        }
        if (!in_array($scopekind, ['lesson', 'node'], true) || $scopeid <= 0) {
            throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
        }

        $cm = self::scope_cm($modinfo, $scopekind, $scopeid);
        [$path, $publication] = self::lesson_snapshot($cm);
        if ($scopekind === 'lesson' && $scopeid !== $publication['lessonid']) {
            throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
        }
        if ($scopekind === 'node') {
            $path = array_merge($path, self::node_path($publication, $scopeid));
        }
        return [$path, $publication];
    }

    /**
     * Находит CM только внутри курса запрошенной области.
     *
     * @param course_modinfo $modinfo Modinfo курса.
     * @param string $scopekind Вид области урока или ноды.
     * @param int $scopeid Постоянный ID области.
     * @return cm_info Элемент курса, который будет дополнительно проверен reader.
     */
    private static function scope_cm(course_modinfo $modinfo, string $scopekind, int $scopeid): cm_info {
        global $DB;

        $courseid = (int) $modinfo->get_course_id();
        if ($scopekind === 'node') {
            $scopeid = (int) $DB->get_field('smoothlingua_node', 'lessonid', ['id' => $scopeid]);
        }
        $instanceid = (int) $DB->get_field('smoothlingua', 'id', ['lessonid' => $scopeid, 'course' => $courseid]);
        $cm = $modinfo->get_instances_of('smoothlingua')[$instanceid] ?? null;
        if ($cm === null) {
            throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
        }
        return $cm;
    }

    /**
     * Читает текущий путь и публикацию живого и доступного для операции элемента.
     *
     * @param cm_info $cm Элемент курса.
     * @param bool $foraction Пропускать неподдерживаемый формат при отборе целей назначения.
     * @return array{list<array>,array} Путь до урока и его публикация.
     */
    private static function lesson_snapshot(cm_info $cm, bool $foraction = false): array {
        $userid = (int) $cm->get_modinfo()->get_user_id();
        $modinfo = get_fast_modinfo((int) $cm->course, $userid);
        $current = $modinfo->get_cms()[$cm->id] ?? null;
        if ($current === null || $current->modname !== 'smoothlingua' || $current->deletioninprogress
                || (int) $current->instance !== (int) $cm->instance) {
            throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
        }
        $path = self::section_path($modinfo, $current->get_section_info());
        if ($userid !== -1 && (!$current->uservisible || !has_capability('mod/smoothlingua:view', $current->context, $userid))) {
            throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
        }
        $publication = reader::read_display_publication($current, $foraction);
        if ($publication === null || $publication['format'] === null) {
            throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
        }
        $path[] = self::row('lesson', $publication['lessonid'], 'lesson', $publication['title']);
        return [$path, $publication];
    }

    /**
     * Проверяет фактическую цепочку разделов, включая обратную связь делегирующего CM.
     *
     * @param course_modinfo $modinfo Modinfo того же курса.
     * @param ?section_info $section Конечный раздел.
     * @return list<array> Путь от курса до выбранного раздела.
     */
    private static function section_path(course_modinfo $modinfo, ?section_info $section): array {
        $sections = [];
        while ($section !== null) {
            $id = (int) $section->id;
            if (isset($sections[$id]) || $modinfo->get_section_info_by_id($id) !== $section) {
                break;
            }
            $sections[$id] = $section;
            if (!$section->is_delegated()) {
                return self::section_rows($modinfo, array_reverse($sections));
            }
            $section = self::parent_section($modinfo, $section);
        }
        throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
    }

    /**
     * Применяет нативные проверки видимости после проверки структуры делегирования.
     *
     * @param course_modinfo $modinfo Modinfo курса.
     * @param list<section_info> $sections Разделы от верхнего к нижнему.
     * @return list<array> Разрешённый путь курса и разделов.
     */
    private static function section_rows(course_modinfo $modinfo, array $sections): array {
        $checkvisibility = (int) $modinfo->get_user_id() !== -1;
        $course = $modinfo->get_course();
        $rows = [self::course_row($modinfo)];
        foreach ($sections as $section) {
            if ($checkvisibility && !$section->uservisible) {
                throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
            }
            $level = $section->is_delegated() ? 'subsection' : 'section';
            $label = (string) $section->name !== '' ? $section->name : get_section_name($course, $section);
            $rows[] = self::row('section', (int) $section->id, $level, $label);
        }
        return $rows;
    }

    /**
     * Возвращает подтверждённый родительский раздел Moodle Subsection.
     *
     * @param course_modinfo $modinfo Modinfo курса.
     * @param section_info $section Делегированный раздел.
     * @return ?section_info Родитель либо неподтверждённая связь.
     */
    private static function parent_section(course_modinfo $modinfo, section_info $section): ?section_info {
        if ($section->component !== 'mod_subsection') {
            return null;
        }
        $cm = $modinfo->get_instances_of('subsection')[(int) $section->itemid] ?? null;
        if ($cm === null || $cm->deletioninprogress || $cm->get_delegated_section_info() !== $section) {
            return null;
        }
        return $section->get_component_instance()?->get_parent_section();
    }

    /**
     * Добавляет блоки вариантов и выбранного владельца работы в порядке дерева.
     *
     * @param array $publication Текущая публикация.
     * @param int $nodeid Постоянный ID конечной области.
     * @return list<array> Участок пути после урока.
     */
    private static function node_path(array $publication, int $nodeid): array {
        $tree = work_tree::classify($publication);
        $node = $tree[$nodeid] ?? null;
        if (($node['kind'] ?? null) === null) {
            throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
        }

        $placements = array_column($publication['placements'], null, 'nodeid');
        $selected = [];
        foreach ([...$node['variantancestors'], $nodeid] as $id) {
            $selected[] = $placements[$id];
        }
        return self::node_rows($publication, $selected, $tree);
    }

    /**
     * Перечисляет разделы и уроки непосредственно под выбранной областью Moodle.
     *
     * @param course_modinfo $modinfo Modinfo курса.
     * @param list<array> Подтверждённый путь до области.
     * @return list<array> Области в порядке курса.
     */
    private static function course_children(course_modinfo $modinfo, array $path): array {
        $scope = end($path);
        $rows = [];
        foreach ($modinfo->get_section_info_all() as $section) {
            $parent = $section->is_delegated() ? self::parent_section($modinfo, $section) : null;
            if ($scope['scopekind'] === 'course' ? $section->is_delegated() : (int) ($parent->id ?? 0) !== $scope['scopeid']) {
                continue;
            }
            try {
                $sectionpath = self::section_path($modinfo, $section);
                $rows[] = end($sectionpath);
            } catch (moodle_exception $exception) {
                self::rethrow_unexpected($exception);
            }
        }
        if ($scope['scopekind'] === 'course') {
            return $rows;
        }
        return array_merge($rows, self::section_lessons($modinfo, $scope['scopeid']));
    }

    /**
     * Перечисляет опубликованные доступные уроки физического раздела.
     *
     * @param course_modinfo $modinfo Modinfo курса.
     * @param int $sectionid ID фактического раздела Moodle.
     * @return list<array> Опубликованные уроки.
     */
    private static function section_lessons(course_modinfo $modinfo, int $sectionid): array {
        $rows = [];
        foreach ($modinfo->get_instances_of('smoothlingua') as $cm) {
            if ((int) ($cm->get_section_info()->id ?? 0) !== $sectionid) {
                continue;
            }
            try {
                $path = self::lesson_path($cm);
                $rows[] = end($path);
            } catch (moodle_exception $exception) {
                self::rethrow_unexpected($exception);
            }
        }
        return $rows;
    }

    /**
     * Перечисляет ближайшие блоки и работы в авторском порядке текущей публикации.
     *
     * @param array $publication Публикация выбранного урока.
     * @param array $scope Область урока или ноды.
     * @return list<array> Дочерние области.
     */
    private static function publication_children(array $publication, array $scope): array {
        if ($scope['level'] === 'task') {
            return [];
        }
        $parentid = $scope['scopekind'] === 'node' ? $scope['scopeid'] : null;
        $tree = work_tree::classify($publication);
        $selected = [];
        foreach ($publication['placements'] as $placement) {
            $nodeid = $placement['nodeid'];
            $node = $tree[$nodeid] ?? null;
            if (($node['kind'] ?? null) === null || ($node['variantancestors'] === [] ? null
                    : $node['variantancestors'][count($node['variantancestors']) - 1]) !== $parentid) {
                continue;
            }
            $selected[] = $placement;
        }
        return self::node_rows($publication, $selected, $tree);
    }

    /**
     * Возвращает области с авторскими заголовками текущей публикации.
     *
     * @param array $publication Допущенная публикация.
     * @param list<array> $placements Размещения выбранных нод в порядке области.
     * @param array $tree Проверенная классификация нод.
     * @return list<array{scopekind:string,scopeid:int,level:string,label:string}> Области правил.
     */
    private static function node_rows(array $publication, array $placements, array $tree): array {
        $titles = targets::work_titles($publication, array_column($placements, 'placementid'));
        $rows = [];
        foreach ($placements as $placement) {
            $nodeid = $placement['nodeid'];
            $label = $titles[$placement['placementid']] ?? $placement['sourceid'];
            $rows[] = self::row('node', $nodeid, $tree[$nodeid]['kind'], $label);
        }
        return $rows;
    }

    /**
     * Пропускает недоступную область в списке, сохраняя технические исключения.
     *
     * @param moodle_exception $exception Ошибка чтения области.
     */
    private static function rethrow_unexpected(moodle_exception $exception): void {
        if ($exception->module !== 'mod_smoothlingua' || $exception->errorcode !== 'peer_scope_unavailable') {
            throw $exception;
        }
    }

    /**
     * Представляет корень подтверждённого курса.
     *
     * @param course_modinfo $modinfo Modinfo этого курса.
     * @return array Ключ и название курса.
     */
    private static function course_row(course_modinfo $modinfo): array {
        $course = $modinfo->get_course();
        return self::row('course', (int) $course->id, 'course', $course->fullname);
    }

    /**
     * Представляет ключ правила с уровнем и названием для страницы.
     *
     * @param string $kind Вид ключа.
     * @param int $id ID объекта.
     * @param string $level Уровень иерархии.
     * @param string $label Отображаемое название.
     * @return array{scopekind:string,scopeid:int,level:string,label:string} Элемент пути.
     */
    private static function row(string $kind, int $id, string $level, string $label): array {
        return ['scopekind' => $kind, 'scopeid' => $id, 'level' => $level, 'label' => $label];
    }
}
