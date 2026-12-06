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

use cm_info;
use core\context\module;
use core_courseformat\formatactions;
use JsonException;
use moodle_exception;
use section_info;
use stdClass;

/**
 * Планирует и подтверждает порядок материалов в одном физическом разделе.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @phpstan-type DirectLesson array{cmid:int,ordertext:?string,new:bool,manifestindex:?int}
 * @phpstan-type PacketSubsection array{cmid:int,existed:bool}
 * @phpstan-type OrderPlan array{importid:int,planscopeid:int,sectionid:int,desired:list<int>,movable:list<int>,
 *     fingerprint:string,nextindex:int,replans:int}
 */
final class ordering {
    /** @var string Имя операции в профиле и диагностике. */
    private const string OPERATION = 'orderscope';

    /** @var int Допустимое число перепланирований места после внешнего изменения. */
    private const int MAX_REPLANS = 3;

    /**
     * Рассчитывает полную последовательность при добавлении материалов.
     *
     * @param list<int> $sequence Исходная последовательность штатных элементов.
     * @param list<DirectLesson> $directlessons Опубликованные прямые уроки этой секции.
     * @param list<PacketSubsection> $packetsubsections Подразделы пакета в порядке манифеста.
     * @return list<int> Желаемая последовательность всех элементов.
     */
    public static function desired(array $sequence, array $directlessons, array $packetsubsections): array {
        $positions = array_flip($sequence);
        $lessons = array_column($directlessons, null, 'cmid');
        $subsections = array_column($packetsubsections, null, 'cmid');
        $insertion = self::insertion($positions, $lessons, $subsections);
        usort($directlessons, static function (array $left, array $right) use ($positions): int {
            $weight = manifest_reader::compare_orders($left['ordertext'], $right['ordertext']);
            if ($weight !== 0 || $left['new'] !== $right['new']) {
                return $weight !== 0 ? $weight : $left['new'] <=> $right['new'];
            }
            return $left['new']
                ? $left['manifestindex'] <=> $right['manifestindex']
                : ($positions[$left['cmid']] ?? PHP_INT_MAX) <=> ($positions[$right['cmid']] ?? PHP_INT_MAX);
        });

        $sorted = array_column($directlessons, 'cmid');
        $used = 0;
        $result = [];
        foreach ($sequence as $index => $cmid) {
            if ($index === $insertion) {
                array_push($result, ...array_slice($sorted, $used), ...array_keys($subsections));
            }
            if (isset($lessons[$cmid])) {
                if (!$lessons[$cmid]['new'] && $index < $insertion) {
                    $result[] = $sorted[$used++];
                }
            } else if (!isset($subsections[$cmid])) {
                $result[] = $cmid;
            }
        }
        if ($insertion === count($sequence)) {
            array_push($result, ...array_slice($sorted, $used), ...array_keys($subsections));
        }
        return $result;
    }

    /**
     * Выбирает позицию блока или место после последнего старого слота.
     *
     * @param array<int, int> $positions Исходные индексы по ID элемента.
     * @param array<int, DirectLesson> $lessons Прямые уроки по ID элемента.
     * @param array<int, PacketSubsection> $subsections Подразделы пакета по ID элемента.
     * @return int Индекс перед элементом, у которого вставляются остаток уроков и подразделы.
     */
    private static function insertion(array $positions, array $lessons, array $subsections): int {
        if ($subsections !== []) {
            $anchor = count($positions);
            foreach ($subsections as $cmid => $section) {
                if ($section['existed'] && isset($positions[$cmid])) {
                    $anchor = min($anchor, $positions[$cmid]);
                }
            }
            return $anchor;
        }
        $lastslot = -1;
        foreach ($lessons as $cmid => $lesson) {
            if (!$lesson['new'] && isset($positions[$cmid])) {
                $lastslot = max($lastslot, $positions[$cmid]);
            }
        }
        return $lastslot < 0 ? count($positions) : $lastslot + 1;
    }

    /**
     * Готовит план, перемещает один элемент либо подтверждает готовый порядок.
     *
     * Вызывается после публикации уроков под блокировками задания и курса, внутри транзакции worker.
     *
     * @param int $planscopeid Материализованное место текущего задания.
     * @param int $deadlinens Абсолютный монотонный рабочий дедлайн.
     * @return 'advanced'|'deferred'|'done' Результат одной порции.
     */
    public static function step(int $planscopeid, int $deadlinens): string {
        $profile = deadline::profile();
        $minimum = $profile['minadmittedns'][self::OPERATION];
        if ($minimum > $profile['maxfreshworkns']) {
            self::limit('budget', $profile['maxfreshworkns'], $minimum, $planscopeid);
        }
        if ($deadlinens - hrtime(true) < $minimum) {
            return 'deferred';
        }

        $scope = self::scope($planscopeid);
        if ($scope->mode === 'replace') {
            return 'done';
        }
        $cms = self::live_modules($scope, $profile['maxsectioncms']);
        $sequence = array_keys($cms);
        $lessons = self::direct_lessons($scope, $cms, $profile);
        $subsections = self::packet_subsections($scope, $cms, $profile['maxcoursesections']);
        $movable = array_merge(array_column($lessons, 'cmid'), array_column($subsections, 'cmid'));
        $plan = self::read_plan($scope, $profile);
        if ($plan !== null && array_diff($plan['movable'], $movable) !== []) {
            self::changed($planscopeid);
        }
        if ($plan === null || $plan['fingerprint'] !== self::fingerprint($sequence)
                || count($plan['movable']) !== count($movable)) {
            return self::plan_step($scope, $sequence, $lessons, $subsections, $movable, $plan, $profile, $deadlinens);
        }
        return self::apply_plan($scope, $sequence, $plan, $profile, $deadlinens);
    }

    /**
     * Загружает привязку к курсу, месту и автору вместе с длиной сохранённого плана.
     *
     * @param int $planscopeid Идентификатор места в плане.
     * @return stdClass Служебные поля для проверки и записи следующего результата.
     */
    private static function scope(int $planscopeid): stdClass {
        global $DB;

        $length = $DB->sql_length('s.orderplan');
        $scope = $DB->get_record_sql(
            "SELECT s.id, s.importid, s.sectionid, s.kind, s.status, i.userid, i.courseid, i.mode,
                    p.sectionid AS parentsectionid, $length AS orderplanbytes
               FROM {smoothlingua_imp_scope} s
               JOIN {smoothlingua_import} i ON i.id = s.importid
          LEFT JOIN {smoothlingua_imp_scope} p ON p.id = s.parentid AND p.importid = s.importid
              WHERE s.id = :planscopeid",
            ['planscopeid' => $planscopeid],
        );
        if ($scope === false) {
            self::missing($planscopeid);
        }
        if ($scope->mode !== 'replace' && ($scope->mode !== 'add' || (int) $scope->courseid <= 0 || (int) $scope->sectionid <= 0
                || !in_array($scope->status, ['materialized', 'ordered'], true))) {
            self::changed($planscopeid);
        }
        return $scope;
    }

    /**
     * Читает ограниченную живую последовательность после проверки физической цели.
     *
     * @param stdClass $scope Подтверждённое место импорта.
     * @param int $limit Максимальное число элементов секции.
     * @return array<int, cm_info> Штатные элементы по ID в последовательности Moodle.
     */
    private static function live_modules(stdClass $scope, int $limit): array {
        global $DB;

        $courseid = (int) $scope->courseid;
        $sectionid = (int) $scope->sectionid;
        placement::require_course_bounds($courseid, self::OPERATION);
        $rows = $DB->get_records('course_modules', ['course' => $courseid, 'section' => $sectionid], 'id', 'id', 0, $limit + 1);
        self::limit('maxsectioncms', $limit, count($rows), $sectionid);
        $modinfo = get_fast_modinfo($courseid);
        $section = $modinfo->get_section_info_by_id($sectionid);
        if ($section === null || !self::matches_section($scope, $section)) {
            self::changed((int) $scope->id);
        }
        if ($scope->kind === 'section') {
            $parent = $modinfo->get_section_info_by_id((int) $scope->parentsectionid);
            if ($parent === null || $parent->is_delegated()) {
                self::changed((int) $scope->id);
            }
            $delegate = self::delegates($parent->get_sequence_cm_infos())[$sectionid] ?? null;
            if ($delegate === null || (int) $delegate->section !== (int) $parent->id) {
                self::changed((int) $scope->id);
            }
        }
        $sequence = $section->get_sequence_cm_infos();
        self::limit('maxsectioncms', $limit, count($sequence), $sectionid);
        $modules = [];
        foreach ($sequence as $cm) {
            if ((int) $cm->section !== $sectionid || isset($modules[$cm->id]) || !isset($rows[$cm->id])) {
                self::changed((int) $scope->id);
            }
            $modules[$cm->id] = $cm;
        }
        return $modules;
    }

    /**
     * Проверяет допустимый вид фактической секции для места плана.
     *
     * @param stdClass $scope Подтверждённое место импорта.
     * @param section_info $section Физическая секция Moodle.
     * @return bool Соответствует ли вид секции ожидаемому.
     */
    private static function matches_section(stdClass $scope, section_info $section): bool {
        return match ($scope->kind) {
            'section' => $section->component === 'mod_subsection',
            'unit' => !$section->is_delegated() && $section->sectionnum > 0,
            'root' => !$section->is_delegated(),
            default => false,
        };
    }

    /**
     * Индексирует делегирующие элементы по физическому ID подраздела.
     *
     * @param cm_info[] $cms Элементы родительской секции.
     * @return array<int, cm_info> Проверенные элементы Subsection по ID их делегированной секции.
     */
    private static function delegates(array $cms): array {
        $delegates = [];
        foreach ($cms as $cm) {
            if ($cm->modname !== 'subsection' || $cm->deletioninprogress) {
                continue;
            }
            $section = $cm->get_delegated_section_info();
            if ($section !== null && $section->component === 'mod_subsection' && (int) $section->itemid === (int) $cm->instance
                    && (int) $section->course === (int) $cm->course) {
                $delegates[$section->id] = $cm;
            }
        }
        return $delegates;
    }

    /**
     * Находит элементы подразделов данного пакета в порядке строк его манифеста.
     *
     * @param stdClass $scope Проверенное место плана.
     * @param array<int, cm_info> $cms Живые элементы места.
     * @param int $limit Максимальное число секций курса.
     * @return list<PacketSubsection> Подразделы пакета в этой секции.
     */
    private static function packet_subsections(stdClass $scope, array $cms, int $limit): array {
        global $DB;

        $children = $DB->get_records('smoothlingua_imp_scope', ['importid' => $scope->importid, 'parentid' => $scope->id],
            'sortindex', 'id,kind,sectionid,created,status', 0, $limit + 1);
        self::limit('maxcoursesections', $limit, count($children), (int) $scope->id);
        if ($children === []) {
            return [];
        }
        $delegates = self::delegates($cms);
        $packet = [];
        foreach ($children as $child) {
            $cm = $delegates[$child->sectionid] ?? null;
            if ($child->kind !== 'section' || !in_array($child->status, ['materialized', 'ordered'], true) || $cm === null
                    || isset($packet[$cm->id])) {
                self::changed((int) $child->id);
            }
            $packet[$cm->id] = ['cmid' => (int) $cm->id, 'existed' => (int) $child->created === 0];
        }
        return array_values($packet);
    }

    /**
     * Сопоставляет текущие опубликованные уроки с опубликованными строками этого пакета.
     *
     * @param stdClass $scope Проверенное место плана.
     * @param array<int, cm_info> $cms Живые элементы места.
     * @param array $profile Пределы курса, секции и весов.
     * @return list<DirectLesson> Опубликованные прямые уроки в данном месте.
     */
    private static function direct_lessons(stdClass $scope, array $cms, array $profile): array {
        global $DB;

        $limit = $profile['maxsectioncms'];
        $selected = $DB->get_records('smoothlingua_imp_lesson', ['importid' => $scope->importid, 'planscopeid' => $scope->id],
            'sortindex', 'id,lessonid,cmid,createdcm,sortindex,status,timepublished', 0, $limit + 1);
        self::limit('maxsectioncms', $limit, count($selected), (int) $scope->sectionid);
        $published = self::published_lessons($scope, $cms, $profile);
        $new = [];
        foreach ($selected as $lesson) {
            $cmid = (int) $lesson->cmid;
            if ($lesson->status !== 'published' || $lesson->timepublished === null || !isset($published[$cmid])
                    || (int) $published[$cmid]->lessonid !== (int) $lesson->lessonid) {
                self::changed((int) $scope->id);
            }
            if ((int) $lesson->createdcm === 1) {
                $new[$cmid] = (int) $lesson->sortindex;
            }
        }
        $result = [];
        foreach ($published as $cmid => $lesson) {
            $result[] = ['cmid' => $cmid, 'ordertext' => $lesson->ordertext, 'new' => isset($new[$cmid]),
                'manifestindex' => $new[$cmid] ?? null];
        }
        return $result;
    }

    /**
     * Проверяет длины в DML до загрузки полного набора весов.
     *
     * @param stdClass $scope Проверенное место плана.
     * @param array<int, cm_info> $cms Живые элементы места.
     * @param array $profile Пределы числа и размера записей.
     * @return array<int, stdClass> Текущие опубликованные уроки по ID элемента.
     */
    private static function published_lessons(stdClass $scope, array $cms, array $profile): array {
        global $DB;

        $ids = array_keys(array_filter($cms, static fn(cm_info $cm): bool => $cm->modname === 'smoothlingua'
            && !$cm->deletioninprogress));
        if ($ids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'cm');
        $params += ['courseid' => $scope->courseid, 'sectionid' => $scope->sectionid, 'published' => 'published',
            'modname' => 'smoothlingua'];
        $from = "FROM {course_modules} cm
                 JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                 JOIN {smoothlingua} a ON a.id = cm.instance AND a.course = cm.course
                 JOIN {smoothlingua_lesson} l ON l.id = a.lessonid AND l.courseid = cm.course
                 JOIN {smoothlingua_content} c ON c.id = l.currentcontentid AND c.lessonid = l.id AND c.status = :published
                WHERE cm.course = :courseid AND cm.section = :sectionid AND cm.deletioninprogress = 0 AND cm.id $insql";
        $length = $DB->sql_length('l.ordertext');
        $bytes = 0;
        foreach ($DB->get_records_sql("SELECT cm.id, $length AS orderbytes $from", $params) as $row) {
            $weightbytes = (int) $row->orderbytes;
            self::limit('maxweightbytes', $profile['maxweightbytes'], $weightbytes, (int) $row->id);
            $bytes += $weightbytes;
        }
        self::limit('maxsectionweightbytes', $profile['maxsectionweightbytes'], $bytes, (int) $scope->sectionid);
        return $DB->get_records_sql("SELECT cm.id, l.id AS lessonid, l.ordertext $from", $params);
    }

    /**
     * Читает сохранённый план, привязанный к строке и физической секции.
     *
     * @param stdClass $scope Проверенное место плана и длина JSON из DML.
     * @param array $profile Границы размера плана и числа элементов.
     * @return OrderPlan|null План после предыдущей порции либо отсутствие плана.
     */
    private static function read_plan(stdClass $scope, array $profile): ?array {
        global $DB;

        if ($scope->orderplanbytes === null) {
            return null;
        }
        self::limit('maxorderplanbytes', $profile['maxorderplanbytes'], (int) $scope->orderplanbytes, (int) $scope->id);
        $json = $DB->get_field('smoothlingua_imp_scope', 'orderplan', ['id' => $scope->id, 'importid' => $scope->importid]);
        if (!is_string($json)) {
            self::missing((int) $scope->id);
        }
        try {
            $plan = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            self::missing((int) $scope->id);
        }
        if (!is_array($plan) || ($plan['importid'] ?? null) !== (int) $scope->importid
                || ($plan['planscopeid'] ?? null) !== (int) $scope->id || ($plan['sectionid'] ?? null) !== (int) $scope->sectionid
                || !self::valid_ids($plan['desired'] ?? null, $profile['maxsectioncms'])
                || !self::valid_ids($plan['movable'] ?? null, $profile['maxsectioncms'])
                || array_diff($plan['movable'], $plan['desired']) !== []
                || !is_string($plan['fingerprint'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $plan['fingerprint']) !== 1
                || !is_int($plan['nextindex'] ?? null) || $plan['nextindex'] < -1 || $plan['nextindex'] >= count($plan['desired'])
                || !is_int($plan['replans'] ?? null) || $plan['replans'] < 0 || $plan['replans'] > self::MAX_REPLANS) {
            self::missing((int) $scope->id);
        }
        return $plan;
    }

    /**
     * Проверяет ограниченный список уникальных целочисленных ID из плана.
     *
     * @param mixed $ids Значение после декодирования JSON.
     * @param int $limit Максимально допустимое число элементов.
     * @return bool Допустим ли список ID.
     */
    private static function valid_ids(mixed $ids, int $limit): bool {
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > $limit) {
            return false;
        }
        $seen = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0 || isset($seen[$id])) {
                return false;
            }
            $seen[$id] = true;
        }
        return true;
    }

    /**
     * Сохраняет отдельный checkpoint построения плана без нативного перемещения.
     *
     * @param stdClass $scope Проверенное место плана.
     * @param list<int> $sequence Живая последовательность.
     * @param list<DirectLesson> $lessons Прямые уроки места.
     * @param list<PacketSubsection> $subsections Подразделы текущего пакета.
     * @param list<int> $movable Элементы, которые разрешено перемещать.
     * @param OrderPlan|null $oldplan Предыдущее подтверждённое состояние.
     * @param array $profile Границы размера плана.
     * @param int $deadlinens Абсолютный рабочий дедлайн.
     * @return 'advanced'|'deferred' Результат построения плана.
     */
    private static function plan_step(
        stdClass $scope,
        array $sequence,
        array $lessons,
        array $subsections,
        array $movable,
        ?array $oldplan,
        array $profile,
        int $deadlinens,
    ): string {
        $replans = $oldplan === null ? 0 : $oldplan['replans'] + 1;
        if ($replans > self::MAX_REPLANS) {
            self::changed((int) $scope->id);
        }
        $desired = self::desired($sequence, $lessons, $subsections);
        $plan = ['importid' => (int) $scope->importid, 'planscopeid' => (int) $scope->id, 'sectionid' => (int) $scope->sectionid,
            'desired' => $desired, 'movable' => $movable, 'fingerprint' => self::fingerprint($sequence),
            'nextindex' => count($desired) - 1, 'replans' => $replans];
        if (hrtime(true) >= $deadlinens) {
            return 'deferred';
        }
        self::save_plan($scope, $plan, $profile['maxorderplanbytes'], 'materialized');
        return 'advanced';
    }

    /**
     * Выбирает справа налево следующий элемент, чьё соседство нужно восстановить.
     *
     * @param stdClass $scope Проверенное место плана.
     * @param list<int> $sequence Живая последовательность.
     * @param OrderPlan $plan Сохранённый порядок с подтверждённым fingerprint.
     * @param array $profile Границы размера и допуск нативной операции.
     * @param int $deadlinens Абсолютный рабочий дедлайн.
     * @return 'advanced'|'deferred'|'done' Результат применения порядка.
     */
    private static function apply_plan(stdClass $scope, array $sequence, array $plan, array $profile, int $deadlinens): string {
        $desired = $plan['desired'];
        if ($sequence === $desired) {
            if (hrtime(true) >= $deadlinens) {
                return 'deferred';
            }
            if ($scope->status !== 'ordered' || $plan['nextindex'] !== -1) {
                $plan['nextindex'] = -1;
                self::save_plan($scope, $plan, $profile['maxorderplanbytes'], 'ordered');
            }
            return 'done';
        }
        $positions = array_flip($sequence);
        $moving = array_fill_keys($plan['movable'], true);
        // Сравнивается порядок якорей без индексов, которые занимали подвижные элементы.
        if (count($sequence) !== count($desired) || array_diff_key(array_flip($desired), $positions) !== []
                || array_values(array_diff($sequence, $plan['movable'])) !== array_values(array_diff($desired, $plan['movable']))) {
            self::missing((int) $scope->id);
        }
        for ($index = $plan['nextindex']; $index >= 0; $index--) {
            if (hrtime(true) >= $deadlinens) {
                return 'deferred';
            }
            $cmid = $desired[$index];
            $anchor = $desired[$index + 1] ?? null;
            if (isset($moving[$cmid]) && ($sequence[$positions[$cmid] + 1] ?? null) !== $anchor) {
                if ($deadlinens - hrtime(true) < $profile['minadmittedns'][self::OPERATION]) {
                    return 'deferred';
                }
                $plan['nextindex'] = $index - 1;
                self::move_and_confirm($scope, $sequence, $cmid, $anchor, $plan, $profile, $deadlinens);
                return 'advanced';
            }
        }
        self::missing((int) $scope->id);
    }

    /**
     * Выполняет одно нативное перемещение и сверяет весь результат до записи курсора.
     *
     * @param stdClass $scope Проверенное место плана и автор импорта.
     * @param list<int> $sequence Живая последовательность до вызова Moodle.
     * @param int $cmid Перемещаемый элемент.
     * @param int|null $anchor Элемент непосредственно справа либо конец секции.
     * @param OrderPlan $plan План с новым индексом.
     * @param array $profile Действующие границы.
     * @param int $deadlinens Абсолютный рабочий дедлайн.
     */
    private static function move_and_confirm(
        stdClass $scope,
        array $sequence,
        int $cmid,
        ?int $anchor,
        array $plan,
        array $profile,
        int $deadlinens,
    ): void {
        global $CFG, $DB;

        $courseid = (int) $scope->courseid;
        $sectionid = (int) $scope->sectionid;
        $targets = $anchor === null ? [$cmid] : [$cmid, $anchor];
        $records = $DB->get_records_list('course_modules', 'id', $targets, '', 'id,course,section,deletioninprogress');
        foreach ($targets as $id) {
            $target = $records[$id] ?? null;
            $selected = in_array($id, $plan['movable'], true);
            if ($target !== null && (int) $target->section === $sectionid && (int) $target->course === $courseid
                    && (!$selected || (int) $target->deletioninprogress === 0)) {
                continue;
            }
            if ($selected) {
                self::changed((int) $scope->id);
            }
            throw new moodle_exception('importio', 'mod_smoothlingua', '', ['subjectid' => $id, 'reason' => 'sequence']);
        }
        $context = module::instance($cmid, IGNORE_MISSING);
        if ($context === false) {
            self::changed((int) $scope->id);
        }
        if (!has_capability('moodle/course:manageactivities', $context, (int) $scope->userid)) {
            throw new moodle_exception('importpermissiondenied', 'mod_smoothlingua', '', ['subjectid' => $cmid]);
        }
        require_once($CFG->dirroot . '/course/lib.php');
        $actions = formatactions::cm($courseid);
        $moved = $anchor === null ? $actions->move_end_section($cmid, $sectionid) : $actions->move_before($cmid, $anchor);
        $expected = array_values(array_diff($sequence, [$cmid]));
        $offset = $anchor === null ? count($expected) : array_search($anchor, $expected, true);
        array_splice($expected, $offset, 0, [$cmid]);
        get_fast_modinfo($courseid, 0, true);
        $actual = array_keys(self::live_modules($scope, $profile['maxsectioncms']));
        if (!$moved || $actual !== $expected) {
            // Внешняя транзакция откатит неподтверждённый вызов. Повтор заново сверит живой fingerprint.
            throw new moodle_exception('importio', 'mod_smoothlingua', '', ['subjectid' => $cmid, 'reason' => 'sequence']);
        }
        if (hrtime(true) >= $deadlinens) {
            throw new moodle_exception('importprofilelimit', 'mod_smoothlingua', '', [
                'operation' => self::OPERATION, 'subjectid' => $sectionid, 'reason' => 'budget',
            ]);
        }
        $plan['fingerprint'] = self::fingerprint($actual);
        self::save_plan($scope, $plan, $profile['maxorderplanbytes'], 'materialized');
    }

    /**
     * Сохраняет ограниченную контрольную точку внутри транзакции worker.
     *
     * @param stdClass $scope Место импорта.
     * @param OrderPlan $plan Контрольная точка с проверенным порядком.
     * @param int $limit Максимальный размер JSON в байтах.
     * @param string $status Состояние места после записи.
     */
    private static function save_plan(stdClass $scope, array $plan, int $limit, string $status): void {
        global $DB;

        $json = json_encode($plan, JSON_THROW_ON_ERROR);
        self::limit('maxorderplanbytes', $limit, strlen($json), (int) $scope->id);
        $DB->update_record('smoothlingua_imp_scope', ['id' => $scope->id, 'orderplan' => $json, 'status' => $status]);
    }

    /**
     * Вычисляет отпечаток подтверждённой живой последовательности ID.
     *
     * @param list<int> $sequence ID в порядке секции.
     * @return string SHA-256 последовательности с запятыми между ID.
     */
    private static function fingerprint(array $sequence): string {
        return hash('sha256', implode(',', $sequence));
    }

    /**
     * Выдаёт предметную диагностику при превышении профиля.
     *
     * @param string $field Имя ограничения.
     * @param int $limit Верхняя граница.
     * @param int $actual Подтверждённое значение.
     * @param int $subjectid ID места, секции или элемента.
     */
    private static function limit(string $field, int $limit, int $actual, int $subjectid): void {
        if ($actual > $limit) {
            throw new moodle_exception('importprofilelimit', 'mod_smoothlingua', '', [
                'operation' => self::OPERATION, 'field' => $field, 'limit' => $limit, 'actual' => $actual,
                'subjectid' => $subjectid,
            ]);
        }
    }

    /**
     * Завершает шаг при изменении выбранного объекта или исчерпании перепланирований.
     *
     * @param int $planscopeid ID места импорта.
     */
    private static function changed(int $planscopeid): never {
        throw new moodle_exception('placementchanged', 'mod_smoothlingua', '', ['subjectid' => $planscopeid]);
    }

    /**
     * Завершает шаг при отсутствующем или несогласованном checkpoint.
     *
     * @param int $planscopeid ID места импорта.
     */
    private static function missing(int $planscopeid): never {
        throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua', '', [
            'subjectid' => $planscopeid, 'field' => 'orderplan',
        ]);
    }
}
