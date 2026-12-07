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

namespace mod_smoothlingua\local\content;

use cm_info;
use context_module;
use moodle_exception;
use stdClass;
use UnexpectedValueException;

/**
 * Читает опубликованный урок и сохранённый ввод текущего пользователя.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reader {
    /**
     * Возвращает метаданные опубликованного урока с оглавлением в порядке страниц.
     *
     * @param int $cmid ID элемента курса.
     * @return array{lessonid:int,contentid:int,sourceid:string,version:int,formatversion:string,title:string,
     *     subtitle:?string,linecount:int,sourcecreatedat:string,pages:list<array{sourceid:string,locator:string,
     *     title:?string,sortindex:int}>} Метаданные и оглавление одного набора.
     */
    public static function read_lesson(int $cmid): array {
        return self::read_current($cmid, static function (stdClass $snapshot): array {
            global $DB;

            $pages = [];
            $records = $DB->get_records(
                'smoothlingua_page',
                ['contentid' => $snapshot->contentid],
                'sortindex',
                'id, sourceid, sourcekey, title, sortindex',
            );
            foreach ($records as $page) {
                $pages[] = [
                    'sourceid' => self::page_source_id($page),
                    'locator' => $page->sourcekey,
                    'title' => self::decode($page->title),
                    'sortindex' => (int) $page->sortindex,
                ];
            }

            return [
                'lessonid' => (int) $snapshot->lessonid,
                'contentid' => (int) $snapshot->contentid,
                'sourceid' => self::decode($snapshot->sourceid),
                'version' => (int) $snapshot->version,
                'formatversion' => $snapshot->formatversion,
                'title' => self::decode($snapshot->title),
                'subtitle' => self::decode($snapshot->subtitle),
                'linecount' => (int) $snapshot->linecount,
                'sourcecreatedat' => $snapshot->sourcecreatedat,
                'pages' => $pages,
            ];
        });
    }

    /**
     * Читает точную страницу или первую страницу, если исходный ID не передан.
     *
     * @param int $cmid ID элемента курса.
     * @param string|null $pageid Исходный ID страницы, включая пустую строку, или NULL.
     * @return array{contentid:int,pageid:?int,sourceid:?string,title:?string,sortindex:?int,nodes:list<array>}
     *     Страница с деревом материала и координатами опубликованных пропусков без эталонов.
     */
    public static function read_page(int $cmid, ?string $pageid = null): array {
        return self::read_current($cmid, static function (stdClass $snapshot, int $contextid) use ($pageid): array {
            $page = self::select_page((int) $snapshot->contentid, $pageid);

            return [
                'contentid' => (int) $snapshot->contentid,
                'pageid' => $page === false ? null : (int) $page->id,
                'sourceid' => $page === false ? null : self::decode($page->sourceid),
                'title' => $page === false ? null : self::decode($page->title),
                'sortindex' => $page === false ? null : (int) $page->sortindex,
                'nodes' => $page === false ? [] : self::read_nodes($snapshot, (int) $page->id, $contextid),
            ];
        });
    }

    /**
     * Возвращает серверные эталоны в порядке данных текущего размещения ноды.
     *
     * @param int $cmid ID элемента курса.
     * @param int $nodeid Постоянный ID ноды.
     * @return list<array{sortindex:int,parentid:?int,datatype:string,datarole:?string,textvalue:?string,answers:list<string>,
     *     dataid?:int,inputindex?:int}>
     *     Данные ноды с исходными массивами ответов. Только для серверного использования.
     */
    public static function read_answer_keys(int $cmid, int $nodeid): array {
        return self::read_current($cmid, static fn(stdClass $snapshot): array => self::read_keys($snapshot, $nodeid));
    }

    /**
     * Разрешает исходный идентификатор ноды, размещённой сейчас или имеющей историю в этом уроке.
     *
     * @param int $cmid ID элемента курса.
     * @param string $sourceid Точный исходный ID ноды.
     * @return int|null Постоянный ID ноды.
     */
    public static function resolve_node_id(int $cmid, string $sourceid): ?int {
        return self::read_current($cmid, static function (stdClass $snapshot) use ($sourceid): ?int {
            global $DB;

            $sourcekey = hash('sha256', $sourceid);
            $node = $DB->get_record('smoothlingua_node', [
                'lessonid' => $snapshot->lessonid,
                'sourcekey' => $sourcekey,
            ], 'id, sourceid, sourcekey');
            if ($node === false) {
                return null;
            }
            if ($node->sourcekey !== $sourcekey || self::decode($node->sourceid) !== $sourceid) {
                throw new moodle_exception('identitycollision', 'mod_smoothlingua');
            }

            $nodeid = (int) $node->id;
            return self::is_known_node($nodeid, $snapshot) ? $nodeid : null;
        });
    }

    /**
     * Возвращает последнюю сданную попытку с ответом пользователя на постоянную ноду.
     *
     * @param int $cmid ID элемента курса.
     * @param int $nodeid Постоянный ID ноды ответа.
     * @return array{responseid:int,nodeid:int,attemptid:int,attemptnodeid:int,attemptno:int,inputkind:string,
     *     correctunits:?int,totalunits:?int,timechecked:?int,timecreated:int,timemodified:int,attempttimecreated:int,
     *     attempttimemodified:int,timesubmitted:int,iscomplete:bool,ispeerreviewed:bool,isteacherreviewed:bool,
     *     values:list<array{sortindex:int,inputindex:int,choiceindex:?int,placeindex:?int,textvalue:?string,
     *     itemlabel:?string,choicelabel:?string,iscorrect:?bool}>}|null Сохранённый ответ и отметки его попытки.
     */
    public static function read_latest_response(int $cmid, int $nodeid): ?array {
        return self::read_current($cmid, static fn(stdClass $snapshot): ?array => self::read_response($snapshot, $nodeid));
    }

    /**
     * Проверяет доступ и возвращает чтение, подтверждённое тем же указателем публикации.
     *
     * @template T
     * @param int $cmid ID элемента курса.
     * @param callable(stdClass,int): T $read Читает зафиксированную ревизию в контексте модуля.
     * @return T Результат устойчивого чтения.
     */
    private static function read_current(int $cmid, callable $read): array|int|null {
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'smoothlingua');
        require_login($course, false, $cm, false, true);
        $context = context_module::instance($cmid);
        require_capability('mod/smoothlingua:view', $context);

        $snapshot = self::published_snapshot($cm);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            if ($snapshot === false) {
                throw new moodle_exception('lessonunpublished', 'mod_smoothlingua');
            }

            $failure = null;
            $result = null;
            try {
                $result = $read($snapshot, (int) $context->id);
            } catch (moodle_exception $exception) {
                if ($exception->module !== 'mod_smoothlingua') {
                    throw $exception;
                }
                // Пока старое дерево удаляется, поиск страницы и проверка связей могут завершиться ошибкой.
                $failure = $exception;
            }

            $current = self::published_snapshot($cm);
            if ($current !== false && (int) $current->contentid === (int) $snapshot->contentid) {
                if ($failure !== null) {
                    throw $failure;
                }
                return $result;
            }
            $snapshot = $current;
        }

        throw new moodle_exception('lessonchanged', 'mod_smoothlingua');
    }

    /**
     * Читает опубликованный набор по действующей связи CM, экземпляра, курса и урока.
     *
     * @param cm_info $cm Авторизованный элемент курса.
     * @return stdClass|false Публикация этого элемента курса или её отсутствие.
     */
    private static function published_snapshot(cm_info $cm): stdClass|false {
        global $DB;

        $sql = "SELECT l.id AS lessonid, l.sourceid, c.id AS contentid, c.version, c.formatversion,
                       c.title, c.subtitle, c.linecount, c.sourcecreatedat, ip.cursorstate AS importcursor
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
                  JOIN {smoothlingua} s ON s.id = cm.instance AND s.course = cm.course
                  JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = cm.course
                  JOIN {smoothlingua_content} c ON c.id = l.currentcontentid AND c.lessonid = l.id
             LEFT JOIN {smoothlingua_imp_lesson} il ON il.id = c.importlessonid AND il.lessonid = l.id
             LEFT JOIN {smoothlingua_imp_piece} ip ON ip.importid = il.importid AND ip.sortindex = 1
                                                  AND ip.phase = :copyphase AND ip.status = :copystatus
                 WHERE cm.id = :cmid AND cm.course = :courseid AND cm.instance = :instanceid
                   AND cm.deletioninprogress = 0 AND m.name = :modname AND c.status = :status";
        return $DB->get_record_sql($sql, [
            'cmid' => $cm->id,
            'courseid' => $cm->course,
            'instanceid' => $cm->instance,
            'modname' => 'smoothlingua',
            'status' => 'published',
            'copyphase' => 'copyzip',
            'copystatus' => 'done',
        ]);
    }

    /**
     * Находит страницу только в пределах зафиксированной публикации.
     *
     * @param int $contentid ID публикации.
     * @param string|null $sourceid Точный исходный ID или NULL для первой страницы.
     * @return stdClass|false Запись страницы или отсутствие страниц при выборе первой.
     */
    private static function select_page(int $contentid, ?string $sourceid): stdClass|false {
        global $DB;

        $conditions = ['contentid' => $contentid];
        if ($sourceid !== null) {
            $conditions['sourcekey'] = hash('sha256', $sourceid);
        }
        $pages = $DB->get_records('smoothlingua_page', $conditions, 'sortindex', 'id, sourceid, sourcekey, title, sortindex', 0, 1);
        $page = reset($pages);
        if ($page === false && $sourceid !== null) {
            throw new moodle_exception('lessonpagenotfound', 'mod_smoothlingua');
        }
        if ($page !== false) {
            $found = self::page_source_id($page);
            if ($sourceid !== null && $sourceid !== $found) {
                throw new moodle_exception('identitycollision', 'mod_smoothlingua');
            }
        }
        return $page;
    }

    /**
     * Сверяет локатор с точными байтами исходного ID страницы.
     *
     * @param stdClass $page Запись страницы.
     * @return string Исходный ID страницы.
     */
    private static function page_source_id(stdClass $page): string {
        $sourceid = self::decode($page->sourceid);
        if ($sourceid === null || hash('sha256', $sourceid) !== $page->sourcekey) {
            throw new moodle_exception('identitycollision', 'mod_smoothlingua');
        }
        return $sourceid;
    }

    /**
     * Собирает ноды страницы, включая их собственные данные и дочерние ноды.
     *
     * @param stdClass $snapshot Метаданные текущей публикации.
     * @param int $pageid Числовой ID выбранной страницы.
     * @param int $contextid ID модульного контекста для URL файлов.
     * @return list<array{sourceid:string,nodeid:int,nodetype:string,sortindex:int,speaking:?bool,stepped:?bool,
     *     checkable:?bool,speakingmode:?string,data:list<array>,nodes:list<array>,
     *     gaps?:list<array{dataid:int,inputindex:int,byteoffset:int}>}> Корневые ноды.
     */
    private static function read_nodes(stdClass $snapshot, int $pageid, int $contextid): array {
        global $DB;

        $sql = "SELECT p.id, p.nodeid, p.parentid, p.nodetype, p.sortindex, p.speaking, p.stepped, p.checkable,
                       n.sourceid, s.mode
                  FROM {smoothlingua_nodecontent} p
             LEFT JOIN {smoothlingua_node} n ON n.id = p.nodeid AND n.lessonid = :lessonid
             LEFT JOIN {smoothlingua_speaking} s ON s.nodeid = n.id
                 WHERE p.contentid = :contentid AND p.pageid = :pageid
              ORDER BY p.sortindex DESC";
        $params = ['contentid' => $snapshot->contentid, 'pageid' => $pageid];
        $placements = $DB->get_records_sql($sql, $params + ['lessonid' => $snapshot->lessonid]);
        $data = self::read_page_data($params);
        $projectmultifill = $snapshot->importcursor === multifill_preparation::IMPORT_CURSOR;
        $children = [];
        foreach ($placements as $row) {
            $id = (int) $row->id;
            $parentid = $row->parentid === null ? 'root' : (int) $row->parentid;
            if ($parentid === $id) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            $children[$parentid][] = self::node_value(
                $row,
                $data[$id] ?? [],
                array_reverse($children[$id] ?? []),
                $contextid,
                $projectmultifill,
            );
            unset($children[$id], $data[$id]);
        }

        if ($data !== [] || array_diff_key($children, ['root' => true]) !== []) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return array_reverse($children['root'] ?? []);
    }

    /**
     * Приводит запись размещения к дереву материала.
     *
     * @param stdClass $row Запись размещения.
     * @param list<stdClass> $data Данные размещения в обратном порядке.
     * @param list<array> $nodes Дочерние ноды в исходном порядке.
     * @param int $contextid ID модульного контекста.
     * @param bool $projectmultifill Действующая публикация подготовлена в формате multifill.
     * @return array{sourceid:string,nodeid:int,nodetype:string,sortindex:int,speaking:?bool,stepped:?bool,
     *     checkable:?bool,speakingmode:?string,data:list<array>,nodes:list<array>,
     *     gaps?:list<array{dataid:int,inputindex:int,byteoffset:int}>} Узел материала.
     */
    private static function node_value(stdClass $row, array $data, array $nodes, int $contextid, bool $projectmultifill): array {
        $sourceid = self::decode($row->sourceid);
        if ($sourceid === null) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $speaking = self::flag($row->speaking);
        $checkable = self::flag($row->checkable);
        $projected = $projectmultifill && $row->nodetype === 'multifill'
            ? self::multifill_data($data, $contextid, $checkable === true)
            : null;
        $node = [
            'sourceid' => $sourceid,
            'nodeid' => (int) $row->nodeid,
            'nodetype' => $row->nodetype,
            'sortindex' => (int) $row->sortindex,
            'speaking' => $speaking,
            'stepped' => self::flag($row->stepped),
            'checkable' => $checkable,
            'speakingmode' => $speaking === true ? ($row->mode ?? 'individual') : null,
            'data' => $projected['data'] ?? self::data_tree($data, $contextid),
            'nodes' => $nodes,
        ];
        if ($projected !== null && $projected['gaps'] !== []) {
            $node['gaps'] = $projected['gaps'];
        }
        return $node;
    }

    /**
     * Отделяет координаты полей от учебных данных и сохраняет подсказки поздних частей.
     *
     * @param list<stdClass> $rows Данные размещения в обратном порядке позиций.
     * @param int $contextid ID модульного контекста.
     * @param bool $checkable Размещение проверяется по опубликованным пропускам.
     * @return array{data:list<array>,gaps:list<array{dataid:int,inputindex:int,byteoffset:int}>} Учебные данные и координаты.
     */
    private static function multifill_data(array $rows, int $contextid, bool $checkable): array {
        $gaps = [];
        $visible = [];
        foreach ($rows as $row) {
            if (self::is_multifill_gap($row, $checkable)) {
                $gaps[] = $row;
                continue;
            }
            if ($row->datarole === 'multifillpart') {
                if ($row->hint === '') {
                    continue;
                }
                $row = clone $row;
                $row->datarole = 'hint';
                $row->textvalue = $row->hint;
                $row->hint = '';
            }
            $visible[] = $row;
        }
        return self::project_multifill_bodies(self::data_tree($visible, $contextid), array_reverse($gaps));
    }

    /**
     * Проецирует прямые текстовые тела и переводит координаты в байты отображаемого текста.
     *
     * @param list<array> $data Видимые данные размещения в исходном порядке.
     * @param list<stdClass> $gaprows Поля в порядке позиций хранения.
     * @return array{data:list<array>,gaps:list<array{dataid:int,inputindex:int,byteoffset:int}>} Проекция размещения.
     */
    private static function project_multifill_bodies(array $data, array $gaprows): array {
        $offsets = [];
        foreach ($gaprows as $row) {
            $offsets[] = (int) $row->sortindex - multifill_markup::GAP_SORT_BASE;
        }

        $gaps = [];
        foreach ($data as $index => $entry) {
            if ($entry['datatype'] !== 'text' || $entry['datarole'] !== 'body') {
                continue;
            }
            if (!is_string($entry['value']) || $gaps !== []) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            try {
                $projection = multifill_markup::project_body($entry['value'], $offsets);
            } catch (UnexpectedValueException $exception) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua', '', null, null, $exception);
            }
            $data[$index]['value'] = $projection['text'];
            foreach ($projection['gapoffsets'] as $gapindex => $byteoffset) {
                $gaps[] = [
                    'dataid' => (int) $gaprows[$gapindex]->id,
                    'inputindex' => $gapindex + 1,
                    'byteoffset' => $byteoffset,
                ];
            }
        }

        if ($gaprows !== [] && $gaps === []) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return ['data' => $data, 'gaps' => $gaps];
    }

    /**
     * Проверяет роль пропуска в данных новой ноды multifill.
     *
     * @param stdClass $row Строка данных размещения.
     * @param bool $checkable Размещение проверяется по опубликованным пропускам.
     * @return bool Строка представляет проверяемый пропуск.
     * @throws moodle_exception При недопустимом типе или размещении пропуска.
     */
    private static function is_multifill_gap(stdClass $row, bool $checkable): bool {
        if ($row->datarole !== 'gap') {
            return false;
        }
        if (!$checkable || $row->parentid !== null || $row->datatype !== 'text') {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return true;
    }

    /**
     * Выбирает данные и файловые метаданные только по текущей странице.
     *
     * @param array{contentid:int|string,pageid:int} $params Область выборки.
     * @return array<int,list<stdClass>> Данные по размещениям в обратном порядке позиций.
     */
    private static function read_page_data(array $params): array {
        global $DB;

        $sql = "SELECT d.id, d.nodecontentid, d.parentid, d.sortindex, d.datatype, d.datarole, d.textvalue, d.hint,
                       a.id AS assetid, a.sourcefilename, a.filename, a.mimetype, a.filesize
                  FROM {smoothlingua_data} d
                  JOIN {smoothlingua_nodecontent} n ON n.id = d.nodecontentid
             LEFT JOIN {smoothlingua_asset} a ON a.dataid = d.id
                 WHERE n.contentid = :contentid AND n.pageid = :pageid
              ORDER BY n.sortindex DESC, d.sortindex DESC";
        $data = [];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
            $data[(int) $row->nodecontentid][] = $row;
        }
        return $data;
    }

    /**
     * Собирает вложенные коллекции с сохранением позиций и связи с родителем.
     *
     * @param list<stdClass> $rows Данные одного размещения, потомки раньше родителей.
     * @param int $contextid ID модульного контекста.
     * @return list<array{sortindex:int,datatype:string,datarole:?string,hint:string,value:string|array}> Данные ноды.
     */
    private static function data_tree(array $rows, int $contextid): array {
        $children = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $parentid = $row->parentid === null ? 'root' : (int) $row->parentid;
            $nested = $children[$id] ?? [];
            if ($parentid === $id || ($nested !== [] && $row->datatype !== 'collection')) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            $children[$parentid][] = [
                'sortindex' => (int) $row->sortindex,
                'datatype' => $row->datatype,
                'datarole' => $row->datarole,
                'hint' => self::decode($row->hint),
                'value' => match ($row->datatype) {
                    'text' => self::decode($row->textvalue),
                    'media' => self::asset_value($row, $contextid),
                    'collection' => array_reverse($nested),
                    default => throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua'),
                },
            ];
            unset($children[$id]);
        }

        if (array_diff_key($children, ['root' => true]) !== []) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return array_reverse($children['root'] ?? []);
    }

    /**
     * Возвращает метаданные подтверждённого вложения для File API.
     *
     * @param stdClass $row Данные и прикреплённая запись файла.
     * @param int $contextid ID модульного контекста.
     * @return array{assetid:int,sourcefilename:string,mimetype:string,filesize:int,url:\moodle_url} Метаданные файла.
     */
    private static function asset_value(stdClass $row, int $contextid): array {
        if ($row->assetid === null || $row->filesize === null) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $assetid = (int) $row->assetid;
        return [
            'assetid' => $assetid,
            'sourcefilename' => self::decode($row->sourcefilename),
            'mimetype' => self::decode($row->mimetype),
            'filesize' => (int) $row->filesize,
            'url' => asset_file::url($contextid, $assetid, $row->filename),
        ];
    }

    /**
     * Читает данные текущего размещения и присоединяет упорядоченные массивы эталонов.
     *
     * @param stdClass $snapshot Метаданные текущей публикации.
     * @param int $nodeid Постоянный ID ноды.
     * @return list<array{sortindex:int,parentid:?int,datatype:string,datarole:?string,textvalue:?string,answers:list<string>,
     *     dataid?:int,inputindex?:int}>
     *     Данные текущего размещения.
     */
    private static function read_keys(stdClass $snapshot, int $nodeid): array {
        global $DB;

        $sql = "SELECT nc.id, nc.nodetype, nc.checkable
                  FROM {smoothlingua_nodecontent} nc
                  JOIN {smoothlingua_page} p ON p.id = nc.pageid AND p.contentid = nc.contentid
                  JOIN {smoothlingua_node} n ON n.id = nc.nodeid AND n.lessonid = :lessonid
                 WHERE nc.contentid = :contentid AND nc.nodeid = :nodeid";
        $placement = $DB->get_record_sql($sql, [
            'lessonid' => $snapshot->lessonid,
            'contentid' => $snapshot->contentid,
            'nodeid' => $nodeid,
        ]);
        if ($placement === false) {
            return [];
        }

        $records = $DB->get_records(
            'smoothlingua_data',
            ['nodecontentid' => $placement->id],
            'sortindex',
            'id, parentid, sortindex, datatype, datarole, textvalue',
        );
        $answers = self::answers_by_data((int) $placement->id);
        $projectmultifill = $snapshot->importcursor === multifill_preparation::IMPORT_CURSOR
            && $placement->nodetype === 'multifill';
        $checkable = self::flag($placement->checkable) === true;
        $inputindex = 0;
        $data = [];
        foreach ($records as $row) {
            $part = $projectmultifill && $row->datarole === 'multifillpart';
            $entry = [
                'sortindex' => (int) $row->sortindex,
                'parentid' => self::nullable_int($row->parentid),
                'datatype' => $row->datatype,
                'datarole' => $part ? 'body' : $row->datarole,
                'textvalue' => $part ? '' : self::decode($row->textvalue),
                'answers' => $answers[(int) $row->id] ?? [],
            ];
            if ($projectmultifill && self::is_multifill_gap($row, $checkable)) {
                $entry['dataid'] = (int) $row->id;
                $entry['inputindex'] = ++$inputindex;
            }
            $data[] = $entry;
        }
        return $data;
    }

    /**
     * Группирует эталоны по данным одной размещённой ноды.
     *
     * @param int $placementid ID размещения.
     * @return array<int,list<string>> Исходные массивы ответов.
     */
    private static function answers_by_data(int $placementid): array {
        global $DB;

        $sql = "SELECT a.id, a.dataid, a.answertext
                  FROM {smoothlingua_answerkey} a
                  JOIN {smoothlingua_data} d ON d.id = a.dataid
                 WHERE d.nodecontentid = :placementid
              ORDER BY d.sortindex, a.sortindex";
        $answers = [];
        foreach ($DB->get_records_sql($sql, ['placementid' => $placementid]) as $row) {
            $answers[(int) $row->dataid][] = self::decode($row->answertext);
        }
        return $answers;
    }

    /**
     * Отличает известную ноду от ID, зарезервированного при неудачной подготовке.
     *
     * @param int $nodeid Постоянный ID ноды.
     * @param stdClass $snapshot Метаданные текущей публикации.
     * @return bool Найдено текущее размещение или история в этом уроке.
     */
    private static function is_known_node(int $nodeid, stdClass $snapshot): bool {
        global $DB;

        $sql = "SELECT n.id
                  FROM {smoothlingua_node} n
                 WHERE n.id = :nodeid AND n.lessonid = :lessonid
                   AND (EXISTS (SELECT nc.id
                                  FROM {smoothlingua_nodecontent} nc
                                  JOIN {smoothlingua_page} p ON p.id = nc.pageid AND p.contentid = nc.contentid
                                 WHERE nc.nodeid = n.id AND nc.contentid = :contentid)
                        OR EXISTS (SELECT a.id FROM {smoothlingua_attempt} a WHERE a.nodeid = n.id)
                        OR EXISTS (SELECT r.id
                                     FROM {smoothlingua_response} r
                                     JOIN {smoothlingua_attempt} a ON a.id = r.attemptid
                                     JOIN {smoothlingua_node} an ON an.id = a.nodeid AND an.lessonid = n.lessonid
                                    WHERE r.nodeid = n.id))";
        return $DB->record_exists_sql($sql, [
            'nodeid' => $nodeid,
            'lessonid' => $snapshot->lessonid,
            'contentid' => $snapshot->contentid,
        ]);
    }

    /**
     * Выбирает последний собственный сданный ответ, включая вложенную или исчезнувшую ноду.
     *
     * @param stdClass $snapshot Метаданные текущей публикации.
     * @param int $nodeid Постоянный ID ноды ответа.
     * @return array|null Сохранённый ответ или отсутствие сданного ввода.
     */
    private static function read_response(stdClass $snapshot, int $nodeid): ?array {
        global $DB, $USER;

        $sql = "SELECT r.id, r.nodeid, r.attemptid, r.inputkind, r.correctunits, r.totalunits, r.timechecked,
                       r.timecreated, r.timemodified, a.nodeid AS attemptnodeid, a.attemptno, a.timesubmitted,
                       a.iscomplete, a.ispeerreviewed, a.isteacherreviewed,
                       a.timecreated AS attempttimecreated, a.timemodified AS attempttimemodified
                  FROM {smoothlingua_response} r
                  JOIN {smoothlingua_node} n ON n.id = r.nodeid AND n.lessonid = :lessonid
                  JOIN {smoothlingua_attempt} a ON a.id = r.attemptid
                  JOIN {smoothlingua_node} an ON an.id = a.nodeid AND an.lessonid = n.lessonid
                 WHERE r.nodeid = :nodeid AND a.userid = :userid AND a.timesubmitted IS NOT NULL
              ORDER BY a.timesubmitted DESC, a.id DESC";
        $responses = $DB->get_records_sql($sql, [
            'lessonid' => $snapshot->lessonid,
            'nodeid' => $nodeid,
            'userid' => $USER->id,
        ], 0, 1);
        $response = reset($responses);
        if ($response === false) {
            return null;
        }
        return self::response_value($response);
    }

    /**
     * Возвращает исторический снимок ответа и независимые отметки попытки.
     *
     * @param stdClass $row Сохранённые ответ и попытка.
     * @return array Исторический снимок ввода.
     */
    private static function response_value(stdClass $row): array {
        return [
            'responseid' => (int) $row->id,
            'nodeid' => (int) $row->nodeid,
            'attemptid' => (int) $row->attemptid,
            'attemptnodeid' => (int) $row->attemptnodeid,
            'attemptno' => (int) $row->attemptno,
            'inputkind' => $row->inputkind,
            'correctunits' => self::nullable_int($row->correctunits),
            'totalunits' => self::nullable_int($row->totalunits),
            'timechecked' => self::nullable_int($row->timechecked),
            'timecreated' => (int) $row->timecreated,
            'timemodified' => (int) $row->timemodified,
            'attempttimecreated' => (int) $row->attempttimecreated,
            'attempttimemodified' => (int) $row->attempttimemodified,
            'timesubmitted' => (int) $row->timesubmitted,
            'iscomplete' => (bool) $row->iscomplete,
            'ispeerreviewed' => (bool) $row->ispeerreviewed,
            'isteacherreviewed' => (bool) $row->isteacherreviewed,
            'values' => self::read_response_values((int) $row->id),
        ];
    }

    /**
     * Возвращает значения и исторические подписи в исходном порядке сохранения.
     *
     * @param int $responseid ID ответа.
     * @return list<array{sortindex:int,inputindex:int,choiceindex:?int,placeindex:?int,textvalue:?string,
     *     itemlabel:?string,choicelabel:?string,iscorrect:?bool}> Значения ответа.
     */
    private static function read_response_values(int $responseid): array {
        global $DB;

        $values = [];
        $records = $DB->get_records(
            'smoothlingua_responsevalue',
            ['responseid' => $responseid],
            'sortindex',
            'id, sortindex, inputindex, choiceindex, placeindex, textvalue, itemlabel, choicelabel, iscorrect',
        );
        foreach ($records as $row) {
            $values[] = [
                'sortindex' => (int) $row->sortindex,
                'inputindex' => (int) $row->inputindex,
                'choiceindex' => self::nullable_int($row->choiceindex),
                'placeindex' => self::nullable_int($row->placeindex),
                'textvalue' => self::decode($row->textvalue),
                'itemlabel' => self::decode($row->itemlabel),
                'choicelabel' => self::decode($row->choicelabel),
                'iscorrect' => self::flag($row->iscorrect),
            ];
        }
        return $values;
    }

    /**
     * Сохраняет различие между нулём и отсутствующим числом.
     *
     * @param int|string|null $value Число, прочитанное через DML.
     * @return int|null Число или NULL.
     */
    private static function nullable_int(int|string|null $value): ?int {
        return $value === null ? null : (int) $value;
    }

    /**
     * Восстанавливает три состояния флага источника.
     *
     * @param int|string|null $value Флаг, прочитанный через DML.
     * @return bool|null Значение флага или NULL.
     */
    private static function flag(int|string|null $value): ?bool {
        return $value === null ? null : (bool) $value;
    }

    /**
     * Восстанавливает точное значение XMLDB text и локализует повреждение записи.
     *
     * @param string|null $value Значение, прочитанное через DML.
     * @return string|null Исходные байты строки или NULL.
     */
    private static function decode(?string $value): ?string {
        try {
            return text_storage::decode($value);
        } catch (UnexpectedValueException $exception) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua', '', null, null, $exception);
        }
    }
}
