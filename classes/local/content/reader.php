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
use moodle_database;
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
    /** @var string Связи данных с зафиксированной публикацией. */
    private const string DISPLAY_DATA_SOURCE = "FROM {smoothlingua_data} d
        JOIN {smoothlingua_nodecontent} nc ON nc.id = d.nodecontentid
        JOIN {smoothlingua_content} c ON c.id = nc.contentid
        JOIN {smoothlingua_lesson} l ON l.id = c.lessonid
        JOIN {smoothlingua_page} p ON p.id = nc.pageid AND p.contentid = c.id
        JOIN {smoothlingua_node} n ON n.id = nc.nodeid AND n.lessonid = l.id";

    /** @var string Условия чтения зафиксированной публикации, в том числе после переключения указателя. */
    private const string DISPLAY_DATA_BINDING = "WHERE c.id = :contentid AND l.id = :lessonid AND l.courseid = :courseid
        AND c.status = :status AND c.renderformat = :renderformat AND c.version > 0";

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
            $pages = [];
            foreach (self::page_records((int) $snapshot->contentid) as $page) {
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
     * Читает эталоны допущенных виджетов без повторного разрешения текущей публикации.
     *
     * @internal Для сценария проверки после допуска области плеером.
     * @param array $publication Зафиксированная публикация из read_display_publication().
     * @param list<int> $placementids Допущенные ID проверяемых размещений.
     * @return array<int,list<array{id:int,parentid:?int,sortindex:int,datatype:string,datarole:?string,
     *     textvalue:?string,answers:list<string>,inputindex?:int}>> Данные по ID размещений.
     *     Пустой список для известного размещения без данных или с повреждённой связью.
     */
    public static function read_check_keys(array $publication, array $placementids): array {
        if ($placementids === [] || $publication['format'] !== revision_format::MULTIFILL) {
            return [];
        }

        $requested = array_fill_keys($placementids, true);
        $placements = [];
        foreach ($publication['placements'] as $placement) {
            $id = $placement['placementid'];
            if (isset($requested[$id]) && $placement['checkable'] === true) {
                $placements[$id] = $placement;
            }
        }

        [$rows, $answers] = self::read_key_rows($publication, $placements);
        $result = [];
        foreach ($placements as $id => $placement) {
            try {
                $keys = self::key_values($placement, $rows[$id] ?? [], $answers[$id] ?? []);
                if ($placement['nodetype'] === 'multifill' && $keys !== []) {
                    self::validate_key_gaps($keys);
                }
                $result[$id] = $keys;
            } catch (moodle_exception | UnexpectedValueException $exception) {
                if ($exception instanceof moodle_exception
                        && ($exception->module !== 'mod_smoothlingua' || $exception->errorcode !== 'invalidcontentlink')) {
                    throw $exception;
                }
                $result[$id] = [];
            }
        }
        return $result;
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
     * Фиксирует публикацию разрешённого элемента курса и проверяет её авторскую топологию.
     *
     * @internal Для снимка плеера после проверки доступа к элементу курса.
     * @param cm_info $cm Авторизованный элемент курса.
     * @param bool $foraction Разрешить топологию неподдерживаемой публикации для допуска сохранённого повтора.
     * @return array{cmid:int,courseid:int,instanceid:int,contextid:int,lessonid:int,contentid:int,sourceid:string,
     *     sourcekey:string,contentversion:int,title:string,subtitle:?string,instancename:string,renderformat:string,
     *     format:?revision_format,
     *     pages:list<array{pageid:int,sourceid:string,locator:string,title:?string,sortindex:int}>,
     *     placements:list<array{placementid:int,parentplacementid:?int,pageid:int,nodeid:int,sourceid:string,
     *     locator:string,nodetype:string,sortindex:int,speaking:?bool,stepped:?bool,checkable:?bool,speakingmode:?string,
     *     altcandidate:?int}>}|null Зафиксированный набор в авторском порядке.
     */
    public static function read_display_publication(cm_info $cm, bool $foraction = false): ?array {
        $snapshot = self::published_snapshot($cm, primary: true);
        if ($snapshot === false || (int) $snapshot->version <= 0) {
            return null;
        }

        $format = $foraction
            ? revision_format::tryFrom($snapshot->renderformat)
            : revision_format::require_supported($snapshot->renderformat);
        $sourceid = self::decode($snapshot->sourceid);
        $title = self::decode($snapshot->title);
        if ($sourceid === null || $sourceid === '' || !mb_check_encoding($sourceid, 'UTF-8')
                || identity::lesson_key($sourceid) !== $snapshot->sourcekey || $title === null) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }

        $contentid = (int) $snapshot->contentid;
        $lessonid = (int) $snapshot->lessonid;
        try {
            $pages = self::read_display_pages($contentid);
            $placements = self::read_display_placements($contentid, $lessonid, $pages, $format !== null);
        } catch (moodle_exception $exception) {
            if ($exception->module === 'mod_smoothlingua' && !self::is_display_publication_current($cm, $contentid)) {
                throw new moodle_exception('lessonchanged', 'mod_smoothlingua');
            }
            throw $exception;
        }
        return [
            'cmid' => (int) $cm->id,
            'courseid' => (int) $cm->course,
            'instanceid' => (int) $cm->instance,
            'contextid' => (int) $cm->context->id,
            'lessonid' => $lessonid,
            'contentid' => $contentid,
            'sourceid' => $sourceid,
            'sourcekey' => $snapshot->sourcekey,
            'contentversion' => (int) $snapshot->version,
            'title' => $title,
            'subtitle' => self::decode($snapshot->subtitle),
            'instancename' => $snapshot->instancename,
            'renderformat' => $snapshot->renderformat,
            'format' => $format,
            'pages' => array_values($pages),
            'placements' => $placements,
        ];
    }

    /**
     * Читает учебные данные только допущенных размещений зафиксированного урока.
     *
     * @internal Для снимка плеера, уже проверившего допуск каждого размещения.
     * @param array $publication Зафиксированная публикация из read_display_publication().
     * @param list<int> $placementids Допущенные ID размещений.
     * @param int $contextid ID контекста того же элемента курса.
     * @return array<int,array{data:list<array{sortindex:int,datatype:'text'|'media'|'collection',datarole:?string,
     *     hint:?string,value:string|array|null}>,gaps:list<array{sortindex:int,inputindex:int,byteoffset:int}>,widgeterror:bool}>
     *     Учебные данные и координаты полей по ID размещений.
     */
    public static function read_display_data(array $publication, array $placementids, int $contextid): array {
        if ($placementids === [] || $contextid !== $publication['contextid'] || $publication['format'] !== revision_format::MULTIFILL) {
            return [];
        }

        $requested = array_fill_keys($placementids, true);
        $placements = [];
        foreach ($publication['placements'] as $placement) {
            $id = $placement['placementid'];
            if (isset($requested[$id])) {
                $placements[$id] = $placement;
            }
        }

        $rows = self::read_display_rows($publication, $placements);
        $result = [];
        foreach ($placements as $id => $placement) {
            $result[$id] = self::project_display_rows($rows[$id] ?? [], $placement, $contextid);
        }
        return $result;
    }

    /**
     * Читает первые собственные прямые заголовки допущенных вариантов в авторском порядке.
     *
     * @internal Для снимка плеера после проверки допуска к ветвям селектора.
     * @param array $publication Зафиксированная публикация из read_display_publication().
     * @param list<int> $placementids Допущенные ID размещений вариантов.
     * @return array<int,?string> Заголовки по ID размещений.
     * @throws moodle_exception При повреждённой кодировке заголовка.
     */
    public static function read_display_node_titles(array $publication, array $placementids): array {
        global $DB;

        if ($publication['format'] !== revision_format::MULTIFILL) {
            return [];
        }
        $requested = array_fill_keys(array_filter($placementids, static fn(mixed $id): bool => is_int($id) && $id > 0), true);
        if ($requested === []) {
            return [];
        }

        $placements = [];
        foreach ($publication['placements'] as $placement) {
            $id = $placement['placementid'];
            if ($placement['nodetype'] === 'variant' && isset($requested[$id])) {
                $placements[$id] = $placement;
            }
        }
        if ($placements === []) {
            return [];
        }

        $titles = array_fill_keys(array_keys($placements), null);
        // Суффикс делает завершающие пробелы значимыми при сравнении строк в SQL.
        $binding = self::display_data_params($publication) + ['datatype' => 'text|', 'datarole' => 'title|'];
        $typewithsuffix = $DB->sql_concat('d.datatype', "'|'");
        $rolewithsuffix = $DB->sql_concat('d.datarole', "'|'");
        $datatype = self::sql_equal_title_token($DB, $typewithsuffix, ':datatype');
        $datarole = self::sql_equal_title_token($DB, $rolewithsuffix, ':datarole');
        $earliertype = self::sql_equal_title_token($DB, $DB->sql_concat('earlier.datatype', "'|'"), $typewithsuffix);
        $earlierrole = self::sql_equal_title_token($DB, $DB->sql_concat('earlier.datarole', "'|'"), $rolewithsuffix);
        foreach (array_chunk(array_keys($placements), 500) as $ids) {
            [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'placement');
            $sql = "SELECT d.id, d.nodecontentid, d.textvalue, nc.nodeid, nc.pageid, nc.nodetype,
                           nc.parentid AS parentplacementid
                      " . self::DISPLAY_DATA_SOURCE . "
                      " . self::DISPLAY_DATA_BINDING . " AND nc.id $insql
                       AND d.parentid IS NULL AND $datatype AND $datarole
                       AND NOT EXISTS (
                           SELECT 1
                             FROM {smoothlingua_data} earlier
                            WHERE earlier.nodecontentid = d.nodecontentid AND earlier.parentid IS NULL
                              AND $earliertype AND $earlierrole
                              AND (earlier.sortindex < d.sortindex OR (earlier.sortindex = d.sortindex AND earlier.id < d.id))
                       )";
            $DB->mark_tables_for_primary('smoothlingua_data');
            foreach ($DB->get_records_sql($sql, $binding + $params) as $row) {
                $id = (int) $row->nodecontentid;
                if (self::matches_display_placement($row, $placements[$id])) {
                    $titles[$id] = self::decode($row->textvalue);
                }
            }
        }
        return $titles;
    }

    /**
     * Читает метаданные вложения и подтверждает его принадлежность цепочке зафиксированных данных.
     *
     * @internal Перед выдачей снимок плеера проверяет допуск к найденному размещению.
     * @param array $publication Зафиксированная публикация из read_display_publication().
     * @param int $assetid ID вложения.
     * @return array{assetid:int,placementid:int,filename:string,sourcefilename:string,datarole:?string,mimetype:string,
     *     filesize:?int,contenthash:?string}|null Метаданные для сервера или отсутствие вложения.
     */
    public static function read_display_asset(array $publication, int $assetid): ?array {
        global $DB;

        if ($assetid <= 0 || $publication['format'] !== revision_format::MULTIFILL) {
            return null;
        }

        $sql = "SELECT d.id, d.nodecontentid, d.parentid, d.sortindex, d.datarole, nc.nodeid, nc.pageid, nc.nodetype,
                       nc.parentid AS parentplacementid, a.id AS assetid, a.filename, a.sourcefilename,
                       a.mimetype, a.filesize, a.contenthash
                  " . self::DISPLAY_DATA_SOURCE . "
             LEFT JOIN {smoothlingua_asset} a ON a.dataid = d.id
                  " . self::DISPLAY_DATA_BINDING . " AND d.datatype = :datatype AND a.id = :assetid";
        $DB->mark_tables_for_primary('smoothlingua_data');
        $row = $DB->get_record_sql($sql, self::display_data_params($publication) + ['datatype' => 'media', 'assetid' => $assetid]);
        if ($row === false || self::is_preparation_role($row->datarole)) {
            return null;
        }

        foreach ($publication['placements'] as $placement) {
            if ((int) $row->nodecontentid === $placement['placementid'] && self::matches_display_placement($row, $placement)) {
                return self::has_display_data_ancestry($row) ? self::display_asset_metadata($row) : null;
            }
        }
        return null;
    }

    /**
     * Сверяет активную публикацию с зафиксированной непосредственно перед выдачей.
     *
     * @internal Для снимка плеера после последнего чтения данных.
     * @param cm_info $cm Авторизованный элемент курса.
     * @param int $contentid ID зафиксированной публикации.
     * @return bool Активная связь указывает на тот же опубликованный набор.
     */
    public static function is_display_publication_current(cm_info $cm, int $contentid): bool {
        $snapshot = self::published_snapshot($cm, primary: true);
        return $snapshot !== false && (int) $snapshot->version > 0 && (int) $snapshot->contentid === $contentid;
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
                revision_format::require_supported($snapshot->renderformat);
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
     * @param bool $primary Прочитать указатель с основного подключения для плеера.
     * @return stdClass|false Публикация этого элемента курса или её отсутствие.
     */
    private static function published_snapshot(cm_info $cm, bool $primary = false): stdClass|false {
        global $DB;

        $sql = "SELECT l.id AS lessonid, l.courseid, l.sourceid, l.sourcekey, s.name AS instancename, c.id AS contentid, c.version,
                       c.formatversion, c.renderformat, c.title, c.subtitle, c.linecount, c.sourcecreatedat
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
                  JOIN {smoothlingua} s ON s.id = cm.instance AND s.course = cm.course
                  JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = cm.course
                  JOIN {smoothlingua_content} c ON c.id = l.currentcontentid AND c.lessonid = l.id
                 WHERE cm.id = :cmid AND cm.course = :courseid AND cm.instance = :instanceid
                   AND cm.deletioninprogress = 0 AND m.name = :modname AND c.status = :status";
        if ($primary) {
            // Указатель мог измениться на основном подключении после предыдущего чтения.
            $DB->mark_tables_for_primary('smoothlingua_lesson');
        }
        return $DB->get_record_sql($sql, [
            'cmid' => $cm->id,
            'courseid' => $cm->course,
            'instanceid' => $cm->instance,
            'modname' => 'smoothlingua',
            'status' => 'published',
        ]);
    }

    /**
     * Читает записи страниц в авторском порядке одного набора.
     *
     * @param int $contentid ID опубликованного набора.
     * @param bool $primary Продолжить чтение публикации с основного подключения.
     * @return array<int,stdClass> Записи страниц по ID.
     */
    private static function page_records(int $contentid, bool $primary = false): array {
        global $DB;

        if ($primary) {
            $DB->mark_tables_for_primary('smoothlingua_page');
        }
        return $DB->get_records(
            'smoothlingua_page',
            ['contentid' => $contentid],
            'sortindex',
            'id, sourceid, sourcekey, title, sortindex',
        );
    }

    /**
     * Подтверждает точные селекторы и оглавление зафиксированного набора.
     *
     * @param int $contentid ID зафиксированной публикации.
     * @return array<int,array{pageid:int,sourceid:string,locator:string,title:?string,sortindex:int}> Страницы по ID.
     */
    private static function read_display_pages(int $contentid): array {
        $pages = [];
        foreach (self::page_records($contentid, primary: true) as $row) {
            $sourceid = self::page_source_id($row);
            if (!mb_check_encoding($sourceid, 'UTF-8')) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            $id = (int) $row->id;
            $pages[$id] = [
                'pageid' => $id,
                'sourceid' => $sourceid,
                'locator' => $row->sourcekey,
                'title' => self::decode($row->title),
                'sortindex' => (int) $row->sortindex,
            ];
        }
        return $pages;
    }

    /**
     * Читает топологию и маркер изображения без загрузки тел или файлов недопущенных нод.
     *
     * @param int $contentid ID зафиксированной публикации.
     * @param int $lessonid ID её урока.
     * @param array<int,array> $pages Уже проверенные страницы по ID.
     * @param bool $withimages Разрешено читать метаданные изображений для проекции alt.
     * @return list<array> Размещения в порядке страниц и авторских позиций.
     */
    private static function read_display_placements(int $contentid, int $lessonid, array $pages, bool $withimages): array {
        global $DB;

        $sql = "SELECT nc.id, nc.parentid, nc.pageid, nc.nodeid, nc.nodetype, nc.sortindex, p.id AS publicationpageid,
                       nc.speaking, nc.stepped, nc.checkable, n.sourceid, n.sourcekey, s.mode
                  FROM {smoothlingua_nodecontent} nc
             LEFT JOIN {smoothlingua_page} p ON p.id = nc.pageid AND p.contentid = nc.contentid
             LEFT JOIN {smoothlingua_node} n ON n.id = nc.nodeid AND n.lessonid = :lessonid
             LEFT JOIN {smoothlingua_speaking} s ON s.nodeid = n.id
                 WHERE nc.contentid = :contentid
              ORDER BY p.sortindex, nc.sortindex";
        $DB->mark_tables_for_primary('smoothlingua_nodecontent');
        $records = $DB->get_records_sql($sql, [
            'lessonid' => $lessonid, 'contentid' => $contentid,
        ]);
        $images = $withimages ? self::read_display_image_candidates($contentid) : [];
        return self::display_topology($records, $pages, $images);
    }

    /**
     * Определяет возможных владельцев alt по объявленному MIME до фильтрации размещений.
     *
     * @param int $contentid ID зафиксированной публикации.
     * @return array<int,true> Потенциальные изображения по ID размещений.
     */
    private static function read_display_image_candidates(int $contentid): array {
        global $DB;

        $sql = "SELECT nc.id AS placementid, a.mimetype
                  FROM {smoothlingua_nodecontent} nc
                  JOIN {smoothlingua_data} d ON d.nodecontentid = nc.id
                  JOIN {smoothlingua_asset} a ON a.dataid = d.id
                 WHERE nc.contentid = :contentid AND nc.nodetype = :medianode
                   AND d.parentid IS NULL AND d.datatype = :mediadata AND d.datarole = :bodyrole";
        $DB->mark_tables_for_primary('smoothlingua_nodecontent');
        $records = $DB->get_recordset_sql($sql, [
            'contentid' => $contentid, 'medianode' => 'media', 'mediadata' => 'media', 'bodyrole' => 'body',
        ]);
        $images = [];
        try {
            foreach ($records as $row) {
                try {
                    $mimetype = text_storage::decode($row->mimetype);
                } catch (UnexpectedValueException) {
                    continue;
                }
                // Используем ту же нормализацию объявления, что и при подготовке растровых изображений.
                if ($mimetype !== null && str_starts_with(strtolower(trim($mimetype)), 'image/')) {
                    $images[(int) $row->placementid] = true;
                }
            }
        } finally {
            $records->close();
        }
        return $images;
    }

    /**
     * Подтверждает иерархию по предшествующим размещениям той же страницы.
     *
     * @param array<int,stdClass> $records Записи в исходном порядке страниц и размещений.
     * @param array<int,array> $pages Уже проверенные страницы по ID.
     * @param array<int,true> $images Потенциальные изображения по ID размещений.
     * @return list<array> Зафиксированная топология с кандидатами alt.
     */
    private static function display_topology(array $records, array $pages, array $images): array {
        $placements = [];
        $siblings = [];
        foreach ($records as $row) {
            $id = (int) $row->id;
            $pageid = (int) $row->pageid;
            $parentid = self::nullable_int($row->parentid);
            if (!isset($pages[$pageid]) || (int) $row->publicationpageid !== $pageid
                    || ($parentid !== null && ($placements[$parentid]['pageid'] ?? null) !== $pageid)) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            $placements[$id] = self::display_placement($row, $parentid);
            $siblings[$pageid][$parentid ?? 0][] = $id;
        }

        foreach ($siblings as $parents) {
            foreach ($parents as $ids) {
                self::link_display_alts($placements, $ids, $images);
            }
        }
        return array_values($placements);
    }

    /**
     * Сверяет точные байты постоянной ноды и возвращает её проекцию размещения.
     *
     * @param stdClass $row Запись размещения и его постоянной ноды.
     * @param int|null $parentid Уже проверенный ID родительского размещения.
     * @return array Проекция размещения без тел данных.
     */
    private static function display_placement(stdClass $row, ?int $parentid): array {
        $sourceid = self::decode($row->sourceid);
        if ($sourceid === null || $sourceid === '' || !mb_check_encoding($sourceid, 'UTF-8')
                || hash('sha256', $sourceid) !== $row->sourcekey) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }

        $speaking = self::flag($row->speaking);
        return [
            'placementid' => (int) $row->id,
            'parentplacementid' => $parentid,
            'pageid' => (int) $row->pageid,
            'nodeid' => (int) $row->nodeid,
            'sourceid' => $sourceid,
            'locator' => $row->sourcekey,
            'nodetype' => $row->nodetype,
            'sortindex' => (int) $row->sortindex,
            'speaking' => $speaking,
            'stepped' => self::flag($row->stepped),
            'checkable' => self::flag($row->checkable),
            'speakingmode' => $speaking === true ? ($row->mode ?? 'individual') : null,
            'altcandidate' => null,
        ];
    }

    /**
     * Связывает только однозначную пару соседей до применения допусков к нодам.
     *
     * @param array<int,array> $placements Топология с полем для стабильного ID описания.
     * @param list<int> $ids Исходный порядок соседей одной страницы и родителя.
     * @param array<int,true> $images Потенциальные изображения по ID размещений.
     */
    private static function link_display_alts(array &$placements, array $ids, array $images): void {
        $candidates = [];
        foreach ($ids as $index => $id) {
            if ($placements[$id]['nodetype'] !== 'alt') {
                continue;
            }
            $before = $ids[$index - 1] ?? 0;
            $after = $ids[$index + 1] ?? 0;
            if (isset($images[$before]) !== isset($images[$after])) {
                $image = isset($images[$before]) ? $before : $after;
                $candidates[$image][] = $placements[$id]['nodeid'];
            }
        }

        foreach ($candidates as $image => $alts) {
            if (count($alts) === 1) {
                $placements[$image]['altcandidate'] = $alts[0];
            }
        }
    }

    /**
     * Читает разрешённые данные ограниченными пакетами параметров Moodle DML.
     *
     * @param array $publication Зафиксированная публикация.
     * @param array<int,array> $placements Допущенные размещения по ID.
     * @return array<int,list<stdClass>> Данные по размещениям в обратном порядке позиций.
     */
    private static function read_display_rows(array $publication, array $placements): array {
        global $DB;

        $data = [];
        $binding = self::display_data_params($publication);
        foreach (array_chunk(array_keys($placements), 500) as $ids) {
            [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'placement');
            $sql = "SELECT d.id, d.nodecontentid, d.parentid, d.sortindex, d.datatype, d.datarole, d.textvalue, d.hint,
                           nc.nodeid, nc.pageid, nc.nodetype, nc.parentid AS parentplacementid, a.id AS assetid,
                           a.sourcefilename, a.filename, a.mimetype, a.filesize, a.contenthash
                      " . self::DISPLAY_DATA_SOURCE . "
                 LEFT JOIN {smoothlingua_asset} a ON a.dataid = d.id
                      " . self::DISPLAY_DATA_BINDING . " AND nc.id $insql
                  ORDER BY nc.id, d.sortindex DESC";
            $DB->mark_tables_for_primary('smoothlingua_data');
            foreach ($DB->get_records_sql($sql, $binding + $params) as $row) {
                $id = (int) $row->nodecontentid;
                if (self::matches_display_placement($row, $placements[$id])) {
                    $data[$id][] = $row;
                }
            }
        }
        return $data;
    }

    /**
     * Сравнивает тип или роль заголовка с учётом ширины символов в SQL Server.
     *
     * @param moodle_database $db Драйвер Moodle DML.
     * @param string $left SQL-выражение для токена с завершающим суффиксом.
     * @param string $right SQL-выражение или параметр для второго токена с тем же суффиксом.
     * @return string Условие точного равенства токенов.
     */
    private static function sql_equal_title_token(moodle_database $db, string $left, string $right): string {
        if ($db->get_dbfamily() === 'mssql') {
            return "($left) COLLATE Latin1_General_100_BIN2 = $right";
        }
        return $db->sql_equal($left, $right);
    }

    /**
     * Привязывает выборку данных к уроку и ревизии без повторной подстановки активного указателя.
     *
     * @param array $publication Зафиксированная публикация.
     * @return array{contentid:int,lessonid:int,courseid:int,status:string,renderformat:string} Параметры Moodle DML.
     */
    private static function display_data_params(array $publication): array {
        return [
            'contentid' => $publication['contentid'],
            'lessonid' => $publication['lessonid'],
            'courseid' => $publication['courseid'],
            'status' => 'published',
            'renderformat' => revision_format::MULTIFILL->value,
        ];
    }

    /**
     * Сверяет связи данных с уже проверенным размещением.
     *
     * @param stdClass $row Связи из запроса данных.
     * @param array $placement Зафиксированное размещение.
     * @return bool Запись по-прежнему принадлежит тому же размещению.
     */
    private static function matches_display_placement(stdClass $row, array $placement): bool {
        return (int) $row->nodeid === $placement['nodeid'] && (int) $row->pageid === $placement['pageid']
            && self::nullable_int($row->parentplacementid) === $placement['parentplacementid']
            && $row->nodetype === $placement['nodetype'];
    }

    /**
     * Подтверждает путь файла через родительские коллекции того же размещения.
     *
     * @param stdClass $row Принадлежность медиа-поля из зафиксированной ревизии.
     * @return bool Связи ведут к корню собственных данных и сохраняют порядок.
     */
    private static function has_display_data_ancestry(stdClass $row): bool {
        global $DB;

        $ownership = ['nodecontentid' => $row->nodecontentid];
        $DB->mark_tables_for_primary('smoothlingua_data');
        if ($DB->record_exists('smoothlingua_data', $ownership + ['parentid' => $row->id])) {
            return false;
        }
        if ($row->parentid === null) {
            return true;
        }

        $DB->mark_tables_for_primary('smoothlingua_data');
        $parents = $DB->get_records('smoothlingua_data', $ownership, '', 'id, parentid, sortindex, datatype, datarole');
        while ($row->parentid !== null) {
            $parent = $parents[(int) $row->parentid] ?? null;
            if ($parent === null || $parent->datatype !== 'collection' || self::is_preparation_role($parent->datarole)
                    || (int) $parent->sortindex >= (int) $row->sortindex) {
                return false;
            }
            $row = $parent;
        }
        return true;
    }

    /**
     * Проецирует собственные данные и локализует повреждение узла до выдачи его текста.
     *
     * @param list<stdClass> $rows Данные размещения в обратном порядке позиций.
     * @param array $placement Допущенное размещение.
     * @param int $contextid ID модульного контекста.
     * @return array{data:list<array>,gaps:list<array{sortindex:int,inputindex:int,byteoffset:int}>,widgeterror:bool}
     *     Безопасные данные и координаты отображаемых полей.
     */
    private static function project_display_rows(array $rows, array $placement, int $contextid): array {
        $multifill = $placement['nodetype'] === 'multifill';
        try {
            self::validate_preparation_roles($rows, $multifill);
            $data = self::data_tree($rows, static fn(stdClass $row): array => self::display_asset_value($row, $contextid));
            $projected = $multifill ? multifill_markup::project_display(revision_format::MULTIFILL, $placement['checkable'], $data)
                : ['data' => $data, 'gaps' => []];
            return $projected + ['widgeterror' => false];
        } catch (moodle_exception | UnexpectedValueException $exception) {
            if ($exception instanceof moodle_exception
                    && ($exception->module !== 'mod_smoothlingua' || $exception->errorcode !== 'invalidcontentlink')) {
                throw $exception;
            }
            return ['data' => [], 'gaps' => [], 'widgeterror' => true];
        }
    }

    /**
     * Опознаёт внутренние роли подготовки multifill.
     *
     * @param string|null $role Роль опубликованного элемента данных.
     * @return bool Роль предназначена только для подготовки проекции.
     */
    private static function is_preparation_role(?string $role): bool {
        return $role === 'gap' || $role === 'multifillpart';
    }

    /**
     * Ограничивает служебные строки собственными прямыми данными multifill.
     *
     * @param list<stdClass> $rows Данные одного размещения.
     * @param bool $multifill Размещение имеет тип multifill.
     */
    private static function validate_preparation_roles(array $rows, bool $multifill): void {
        foreach ($rows as $row) {
            if (self::is_preparation_role($row->datarole) && (!$multifill || $row->parentid !== null || $row->datatype !== 'text')) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
        }
    }

    /**
     * Возвращает подтверждённый File API источник или локальную запись недоступного файла.
     *
     * @param stdClass $row Разрешённое медиа-поле и метаданные вложения.
     * @param int $contextid ID модульного контекста.
     * @return array{assetid:?int,sourcefilename:?string,mimetype:?string,filesize:?int,file:?\stored_file,
     *     url:?\moodle_url,downloadurl:?\moodle_url} Метаданные медиа-поля для плеера.
     */
    private static function display_asset_value(stdClass $row, int $contextid): array {
        $asset = self::display_asset_metadata($row);
        $file = $asset === null ? null : asset_file::resolve($contextid, $asset);
        $mimetype = $file?->get_mimetype();
        return [
            'assetid' => self::nullable_int($row->assetid),
            'sourcefilename' => $asset['sourcefilename'] ?? self::display_sourcefilename($row->sourcefilename),
            'mimetype' => $mimetype,
            'filesize' => $asset['filesize'] ?? null,
            'file' => $file,
            'url' => $file === null || $mimetype === 'application/octet-stream' ? null
                : asset_file::url($contextid, $asset['assetid'], $asset['filename']),
            'downloadurl' => $file === null ? null : asset_file::download_url($contextid, $asset['assetid'], $asset['filename']),
        ];
    }

    /**
     * Декодирует именованные поля вложения для File API, сохраняя различие между NULL и нулём.
     *
     * @param stdClass $row Разрешённое медиа-поле и прикреплённая метастрока.
     * @return array{assetid:int,placementid:int,filename:string,sourcefilename:string,datarole:?string,mimetype:string,
     *     filesize:?int,contenthash:?string}|null Метаданные или отсутствие пригодной записи.
     */
    private static function display_asset_metadata(stdClass $row): ?array {
        if ($row->assetid === null) {
            return null;
        }

        $sourcefilename = self::display_sourcefilename($row->sourcefilename);
        try {
            $mimetype = text_storage::decode($row->mimetype);
        } catch (UnexpectedValueException) {
            return null;
        }
        if ($sourcefilename === null || $mimetype === null) {
            return null;
        }
        return [
            'assetid' => (int) $row->assetid,
            'placementid' => (int) $row->nodecontentid,
            'filename' => $row->filename,
            'sourcefilename' => $sourcefilename,
            'datarole' => $row->datarole,
            'mimetype' => $mimetype,
            'filesize' => self::nullable_int($row->filesize),
            'contenthash' => $row->contenthash,
        ];
    }

    /**
     * Сохраняет пригодное исходное имя для сообщения о недоступном вложении.
     *
     * @param string|null $storedname Имя из XMLDB text.
     * @return string|null Точное имя файла или отсутствие пригодной подписи.
     */
    private static function display_sourcefilename(?string $storedname): ?string {
        try {
            $filename = text_storage::decode($storedname);
        } catch (UnexpectedValueException) {
            return null;
        }
        if ($filename === null || in_array($filename, ['', '.', '..'], true) || strpbrk($filename, '/\\') !== false
                || preg_match('/\p{Cc}/u', $filename) !== 0) {
            return null;
        }
        return $filename;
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
     * @return array{sourceid:string,nodeid:int,nodetype:string,sortindex:int,speaking:?bool,stepped:?bool,
     *     checkable:?bool,speakingmode:?string,data:list<array>,nodes:list<array>,
     *     gaps?:list<array{dataid:int,inputindex:int,byteoffset:int}>} Узел материала.
     */
    private static function node_value(stdClass $row, array $data, array $nodes, int $contextid): array {
        $sourceid = self::decode($row->sourceid);
        if ($sourceid === null) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $speaking = self::flag($row->speaking);
        $checkable = self::flag($row->checkable);
        $multifill = $row->nodetype === 'multifill';
        self::validate_preparation_roles($data, $multifill);
        $visible = self::data_tree($data, static fn(stdClass $row): array => self::asset_value($row, $contextid));
        $projected = $multifill ? self::page_multifill_data($visible, $data, $checkable) : ['data' => $visible, 'gaps' => []];
        $node = [
            'sourceid' => $sourceid,
            'nodeid' => (int) $row->nodeid,
            'nodetype' => $row->nodetype,
            'sortindex' => (int) $row->sortindex,
            'speaking' => $speaking,
            'stepped' => self::flag($row->stepped),
            'checkable' => $checkable,
            'speakingmode' => $speaking === true ? ($row->mode ?? 'individual') : null,
            'data' => $projected['data'],
            'nodes' => $nodes,
        ];
        if ($projected['gaps'] !== []) {
            $node['gaps'] = $projected['gaps'];
        }
        return $node;
    }

    /**
     * Сохраняет ID пропусков в публичном чтении страницы.
     *
     * @param list<array> $data Данные в авторском порядке, включая служебные строки.
     * @param list<stdClass> $rows Данные размещения в обратном порядке позиций.
     * @param bool|null $checkable Опубликованный признак проверки по пропускам.
     * @return array{data:list<array>,gaps:list<array{dataid:int,inputindex:int,byteoffset:int}>} Учебные данные и координаты.
     */
    private static function page_multifill_data(array $data, array $rows, ?bool $checkable): array {
        try {
            $projected = multifill_markup::project_display(revision_format::MULTIFILL, $checkable, $data);
        } catch (UnexpectedValueException $exception) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua', '', null, null, $exception);
        }

        $gaprows = array_values(array_filter(array_reverse($rows), static fn(stdClass $row): bool => $row->datarole === 'gap'));
        $gaps = [];
        foreach ($projected['gaps'] as $index => $gap) {
            $gaps[] = [
                'dataid' => (int) $gaprows[$index]->id,
                'inputindex' => $gap['inputindex'],
                'byteoffset' => $gap['byteoffset'],
            ];
        }
        return ['data' => $projected['data'], 'gaps' => $gaps];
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
        if (!$checkable || $row->parentid !== null || $row->datatype !== 'text'
                || (int) $row->sortindex < multifill_markup::GAP_SORT_BASE) {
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
     * @param callable(stdClass): array $readasset Проекция доступного медиа-элемента для вызывающей стороны.
     * @return list<array{sortindex:int,datatype:string,datarole:?string,hint:string,value:string|array}> Данные ноды.
     */
    private static function data_tree(array $rows, callable $readasset): array {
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
                    'media' => $readasset($row),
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

        $sql = "SELECT nc.id, nc.nodetype, nc.checkable, nc.nodeid, nc.pageid, nc.parentid AS parentplacementid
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

        $id = (int) $placement->id;
        $binding = [
            'nodeid' => (int) $placement->nodeid,
            'pageid' => (int) $placement->pageid,
            'parentplacementid' => self::nullable_int($placement->parentplacementid),
            'nodetype' => $placement->nodetype,
            'checkable' => self::flag($placement->checkable),
        ];
        [$rows, $answers] = self::read_key_rows((array) $snapshot, [$id => $binding]);
        $keys = self::key_values($binding, $rows[$id] ?? [], $answers[$id] ?? []);
        foreach ($keys as &$key) {
            if ($key['datarole'] === 'multifillpart') {
                $key['datarole'] = 'body';
                $key['textvalue'] = '';
            }
            if (isset($key['inputindex'])) {
                $inputindex = $key['inputindex'];
                unset($key['inputindex']);
                $key['dataid'] = $key['id'];
                $key['inputindex'] = $inputindex;
            }
            unset($key['id']);
        }
        unset($key);
        return $keys;
    }

    /**
     * Загружает строки и альтернативы раздельно, сохраняя оба исходных порядка.
     *
     * @param array $publication Зафиксированная публикация с ID урока и курса.
     * @param array<int,array> $placements Допущенные размещения по ID.
     * @return array{array<int,array<int,stdClass>>,array<int,list<stdClass>>} Данные и альтернативы по размещению.
     */
    private static function read_key_rows(array $publication, array $placements): array {
        global $DB;

        $data = [];
        $answers = [];
        $binding = self::display_data_params($publication);
        $placementfields = 'd.nodecontentid, nc.nodeid, nc.pageid, nc.nodetype, nc.checkable, '
            . 'nc.parentid AS parentplacementid, c.renderformat';
        foreach (array_chunk(array_keys($placements), 500) as $ids) {
            [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'placement');
            $where = self::DISPLAY_DATA_BINDING . " AND nc.id $insql";
            $datasql = "SELECT d.id, d.parentid, d.sortindex, d.datatype, d.datarole, d.textvalue, $placementfields
                          " . self::DISPLAY_DATA_SOURCE . "
                          $where
                      ORDER BY nc.id, d.sortindex, d.id";
            $DB->mark_tables_for_primary('smoothlingua_data');
            foreach ($DB->get_records_sql($datasql, $binding + $params) as $row) {
                $data[(int) $row->nodecontentid][(int) $row->id] = $row;
            }
            $answersql = "SELECT a.id, a.dataid, a.answertext, $placementfields
                            " . self::DISPLAY_DATA_SOURCE . "
                            JOIN {smoothlingua_answerkey} a ON a.dataid = d.id
                            $where
                        ORDER BY nc.id, d.sortindex, d.id, a.sortindex, a.id";
            $DB->mark_tables_for_primary('smoothlingua_data');
            foreach ($DB->get_records_sql($answersql, $binding + $params) as $row) {
                $answers[(int) $row->nodecontentid][] = $row;
            }
        }
        return [$data, $answers];
    }

    /**
     * Соединяет данные размещения с эталонами и назначает последовательные адреса gap.
     *
     * @param array $placement Зафиксированные связи и тип размещения.
     * @param array<int,stdClass> $rows Строки в порядке хранения по ID данных.
     * @param list<stdClass> $answers Альтернативы в порядке хранения.
     * @return list<array> Строки данных с эталонами и адресами.
     */
    private static function key_values(array $placement, array $rows, array $answers): array {
        $multifill = $placement['nodetype'] === 'multifill';
        self::validate_preparation_roles($rows, $multifill);
        $values = [];
        foreach ($answers as $row) {
            $dataid = (int) $row->dataid;
            self::require_key_placement($placement, $row);
            $answer = self::decode_key_text($row->answertext);
            if ($answer === null || !isset($rows[$dataid])) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            $values[$dataid][] = $answer;
        }

        $keys = [];
        $inputindex = 0;
        foreach ($rows as $id => $row) {
            self::require_key_placement($placement, $row);
            $parentid = self::nullable_int($row->parentid);
            $parent = $rows[$parentid] ?? null;
            if ($parentid !== null && ($parent === null || $parent->datatype !== 'collection'
                    || (int) $parent->sortindex >= (int) $row->sortindex)) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            $key = [
                'id' => $id,
                'sortindex' => (int) $row->sortindex,
                'parentid' => $parentid,
                'datatype' => $row->datatype,
                'datarole' => $row->datarole,
                'textvalue' => self::decode_key_text($row->textvalue),
                'answers' => $values[$id] ?? [],
            ];
            if ($multifill && self::is_multifill_gap($row, $placement['checkable'] === true)) {
                $key['inputindex'] = ++$inputindex;
            }
            $keys[] = $key;
        }
        return $keys;
    }

    /**
     * Отклоняет строки, больше не принадлежащие тому же размещению и формату.
     *
     * @param array $placement Зафиксированные связи размещения.
     * @param stdClass $row Запись данных или эталона с подтверждаемыми связями.
     */
    private static function require_key_placement(array $placement, stdClass $row): void {
        if ($row->renderformat !== revision_format::MULTIFILL->value || self::flag($row->checkable) !== $placement['checkable']
                || !self::matches_display_placement($row, $placement)) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет, что адреса эталонов multifill относятся к тем же полям, что и экранная проекция.
     *
     * @param list<array> $keys Данные одного проверяемого multifill.
     */
    private static function validate_key_gaps(array $keys): void {
        $parts = [];
        foreach ($keys as $key) {
            if ($key['parentid'] === null && $key['datatype'] === 'text' && in_array($key['datarole'], ['body', 'gap'], true)) {
                $parts[] = [
                    'sortindex' => $key['sortindex'],
                    'datatype' => $key['datatype'],
                    'datarole' => $key['datarole'],
                    'hint' => null,
                    'value' => $key['textvalue'],
                ];
            }
        }
        multifill_markup::project_display(revision_format::MULTIFILL, true, $parts);
    }

    /**
     * Восстанавливает хранимую строку эталона с проверкой исходного UTF-8.
     *
     * @param string|null $stored Строка из DML.
     * @return string|null Исходное значение JSON после снятия служебного кодирования.
     */
    private static function decode_key_text(?string $stored): ?string {
        $text = self::decode($stored);
        if ($text !== null && !mb_check_encoding($text, 'UTF-8')) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return $text;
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
