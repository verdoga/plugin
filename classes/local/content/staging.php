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

use core\context\system;
use mod_smoothlingua\local\import\workspace_path;
use moodle_exception;
use stdClass;
use stored_file;

/**
 * Резервирует урок и сохраняет подготовленный набор содержимого.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class staging {
    /** @var string Область подготовленных файлов в системном контексте. */
    private const string FILEAREA = 'importasset';

    /**
     * Резервирует новый набор под блокировками курса и урока в транзакции вызывающей стороны.
     *
     * @param int $importlessonid Идентификатор записи плана.
     * @param string $formatversion Версия формата проверенного урока.
     * @param revision_format $renderformat Неизменяемый формат отображения ревизии.
     * @return int Идентификатор набора содержимого.
     */
    public static function begin(
        int $importlessonid,
        string $formatversion,
        revision_format $renderformat = revision_format::MULTIFILL,
    ): int {
        global $DB;

        $DB->mark_tables_for_primary(
            'course', 'smoothlingua_import', 'smoothlingua_imp_lesson', 'smoothlingua_imp_scope',
            'smoothlingua_lesson', 'smoothlingua_content', 'smoothlingua_coursecfg',
        );
        $plan = self::load_plan($importlessonid);
        if ($formatversion === '' || strlen($formatversion) > 16 || str_contains($formatversion, "\0")) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $sourceid = text_storage::decode($plan->sourceid);
        if ($sourceid === null || identity::lesson_key($sourceid) !== $plan->sourcekey) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        self::validate_revision($plan);
        $lesson = $DB->get_record('smoothlingua_lesson', ['courseid' => $plan->courseid, 'sourcekey' => $plan->sourcekey]);
        if ($lesson !== false) {
            self::check_lesson_identity($lesson, $plan, $sourceid);
        }

        $content = $DB->get_record('smoothlingua_content', ['importlessonid' => $importlessonid]);
        if ($content !== false) {
            if ($lesson === false || $plan->lessonid === null || (int) $plan->lessonid !== (int) $lesson->id) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            self::assert_matches($content, self::content_fields($plan, (int) $lesson->id, $formatversion, $renderformat));
            return (int) $content->id;
        }

        $lessonid = $plan->importmode === 'add'
            ? self::reserve_addition($plan, $lesson)
            : self::reserve_replacement($plan, $lesson);
        if (!$DB->record_exists('smoothlingua_coursecfg', ['courseid' => $plan->courseid])) {
            $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $plan->courseid]);
        }
        $DB->set_field('smoothlingua_imp_lesson', 'lessonid', $lessonid, ['id' => $importlessonid]);
        $fields = self::content_fields($plan, $lessonid, $formatversion, $renderformat);
        return (int) $DB->insert_record('smoothlingua_content', $fields + ['status' => 'building']);
    }

    /**
     * Записывает порцию событий и разрешает курсор в транзакции, подтверждающей checkpoint B.
     *
     * @param int $importlessonid Идентификатор записи плана.
     * @param int $contentid Идентификатор подготавливаемого набора.
     * @param list<array<string, int|string|bool|null>> $records Нормализованные события A в порядке зависимостей.
     * @param array{pagesortindex:int,nodesortindex:int,datasortindex:?int}|null $position Следующая позиция разбора.
     * @return array{assetid:?int,nodecontentid:?int,dataid:?int} Новые ссылки контрольной точки.
     */
    public static function append(int $importlessonid, int $contentid, array $records, ?array $position): array {
        $content = self::owned_content($contentid);
        if ((int) $content->importlessonid !== $importlessonid || $content->status !== 'building') {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }

        $assetid = null;
        $assetdataid = null;
        foreach ($records as $record) {
            if ($assetid !== null) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            switch ($record['kind']) {
                case 'page':
                    self::append_page($contentid, $record);
                    break;
                case 'node':
                    self::append_node($content, $record);
                    break;
                case 'data':
                    self::append_data($content, $record);
                    break;
                case 'answer':
                    self::append_answer($content, $record);
                    break;
                case 'asset':
                    [$assetid, $assetdataid] = self::append_asset($content, $record);
                    break;
                default:
                    throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
        }

        $cursor = self::resolve_position($content, $position);
        if ($assetid !== null && $assetdataid !== $cursor['dataid']) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return ['assetid' => $assetid] + $cursor;
    }

    /**
     * Сохраняет файл вне транзакции и подтверждает его метаданные короткой собственной транзакцией.
     *
     * @param int $assetid Идентификатор файлового элемента.
     * @param string $decodedpath Запечатанный файл декодирования в рабочем каталоге задания.
     * @param int $expectedsize Подтверждённое число байтов результата декодирования.
     */
    public static function store_asset(int $assetid, string $decodedpath, int $expectedsize): void {
        global $DB;

        $DB->transactions_forbidden();
        $asset = self::building_asset($assetid);
        $path = workspace_path::asset(workspace_path::job((int) $asset->importid), $assetid);
        if (workspace_path::normalize($decodedpath, 'storeasset') !== $path) {
            throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua');
        }
        $stat = self::asset_stat($path, $expectedsize);
        $contextid = (int) system::instance()->id;
        $storage = get_file_storage();
        $file = $storage->get_file($contextid, 'mod_smoothlingua', self::FILEAREA, $assetid, '/', $asset->filename);
        $replaying = $file !== false;
        if ($file === false) {
            if ($asset->filesize !== null || $asset->contenthash !== null) {
                throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
            }
            $mimetype = self::safe_mimetype($asset, $path);
            self::require_same_asset($path, $stat);
            $file = $storage->create_file_from_pathname([
                'contextid' => $contextid,
                'component' => 'mod_smoothlingua',
                'filearea' => self::FILEAREA,
                'itemid' => $assetid,
                'filepath' => '/',
                'filename' => $asset->filename,
                'mimetype' => $mimetype,
            ], $path);
            self::require_same_asset($path, $stat);
        }
        $hash = self::verify_stored_file($file, $contextid, $asset, $expectedsize);
        if ($replaying) {
            if (self::hash_asset($path, $stat) !== $hash) {
                throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
            }
        }
        self::confirm_asset_metadata($asset, $expectedsize, $hash);
    }

    /**
     * Подтверждает набор после проверки всех событий и файлов в транзакции вызывающей стороны.
     *
     * @param int $contentid Идентификатор подготавливаемого набора.
     */
    public static function mark_ready(int $contentid): void {
        global $DB;

        $content = self::owned_content($contentid);
        if ($content->status === 'ready') {
            return;
        }
        if ($content->status !== 'building') {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }

        // Поиск первой неподтверждённой media по индексам дерева и системной области File API.
        $sql = "SELECT d.id
                  FROM {smoothlingua_nodecontent} nc
                  JOIN {smoothlingua_data} d ON d.nodecontentid = nc.id
             LEFT JOIN {smoothlingua_asset} a ON a.dataid = d.id
                 WHERE nc.contentid = :contentid AND d.datatype = :datatype
                   AND (a.id IS NULL OR a.filesize IS NULL OR a.filesize < 0 OR a.contenthash IS NULL OR NOT EXISTS (
                       SELECT 1
                         FROM {files} f
                        WHERE f.component = :component AND f.filearea = :filearea AND f.contextid = :contextid
                          AND f.itemid = a.id AND f.filepath = :filepath AND f.filename = a.filename
                          AND f.referencefileid IS NULL AND f.filesize = a.filesize AND f.contenthash = a.contenthash
                   ))";
        $params = [
            'contentid' => $contentid,
            'datatype' => 'media',
            'component' => 'mod_smoothlingua',
            'filearea' => self::FILEAREA,
            'contextid' => (int) system::instance()->id,
            'filepath' => '/',
        ];
        if ($DB->record_exists_sql($sql, $params)) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
        $DB->set_field('smoothlingua_content', 'status', 'ready', ['id' => $contentid]);
    }

    /**
     * Читает запись плана только при принадлежности места этому заданию и наличии курса.
     *
     * @param int $importlessonid Идентификатор урока в плане.
     * @return stdClass Метаданные плана, курс и режим импорта.
     */
    private static function load_plan(int $importlessonid): stdClass {
        global $DB;

        $sql = "SELECT p.*, i.courseid, i.mode AS importmode
                  FROM {smoothlingua_imp_lesson} p
                  JOIN {smoothlingua_import} i ON i.id = p.importid
                  JOIN {smoothlingua_imp_scope} s ON s.id = p.planscopeid AND s.importid = i.id
                  JOIN {course} c ON c.id = i.courseid
                 WHERE p.id = :id";
        $plan = $DB->get_record_sql($sql, ['id' => $importlessonid]);
        if ($plan === false || !in_array($plan->importmode, ['add', 'replace'], true)) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return $plan;
    }

    /**
     * Проверяет допустимую последовательность ревизий согласованного режима импорта.
     *
     * @param stdClass $plan План урока.
     */
    private static function validate_revision(stdClass $plan): void {
        $version = (int) $plan->version;
        if ($plan->importmode === 'add') {
            if ($version < 1 || $plan->expectedversion !== null) {
                throw new moodle_exception('revisionmismatch', 'mod_smoothlingua');
            }
            return;
        }
        $expected = (int) $plan->expectedversion;
        if ($expected < 1 || $expected === PHP_INT_MAX || $version !== $expected + 1) {
            throw new moodle_exception('revisionmismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет курс и полное свёрнутое значение ID после поиска по SHA-256.
     *
     * @param stdClass $lesson Постоянный урок.
     * @param stdClass $plan План урока.
     * @param string $sourceid Исходный ID из плана.
     */
    private static function check_lesson_identity(stdClass $lesson, stdClass $plan, string $sourceid): void {
        $storedid = text_storage::decode($lesson->sourceid);
        if ($storedid === null || identity::fold_lesson_id($storedid) !== identity::fold_lesson_id($sourceid)) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        if ((int) $lesson->courseid !== (int) $plan->courseid) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        if ($plan->lessonid !== null && (int) $plan->lessonid !== (int) $lesson->id) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * Формирует неизменяемые поля набора из уже закодированных метаданных плана.
     *
     * @param stdClass $plan План урока.
     * @param int $lessonid Постоянный ID урока.
     * @param string $formatversion Версия формата.
     * @param revision_format $renderformat Формат отображения ревизии.
     * @return array<string, int|string|null> Поля набора в представлении DML.
     */
    private static function content_fields(
        stdClass $plan,
        int $lessonid,
        string $formatversion,
        revision_format $renderformat,
    ): array {
        return [
            'lessonid' => $lessonid,
            'importlessonid' => (int) $plan->id,
            'version' => (int) $plan->version,
            'formatversion' => $formatversion,
            'renderformat' => $renderformat->value,
            'title' => $plan->title,
            'subtitle' => $plan->subtitle,
            'linecount' => (int) $plan->linecount,
            'sourcecreatedat' => $plan->sourcecreatedat,
        ];
    }

    /**
     * Резервирует имя ещё отсутствующего урока или диагностирует занятую резервацию.
     *
     * @param stdClass $plan План урока.
     * @param stdClass|false $lesson Урок, найденный по ключу в курсе.
     * @return int Постоянный ID урока.
     */
    private static function reserve_addition(stdClass $plan, stdClass|false $lesson): int {
        global $DB;

        if ($lesson !== false) {
            if ($lesson->currentcontentid !== null) {
                throw new moodle_exception('revisionconflict', 'mod_smoothlingua');
            }
            // План остаётся владельцем после удаления building-набора до снятия резервации.
            $owner = $DB->get_record('smoothlingua_imp_lesson', ['lessonid' => $lesson->id, 'expectedversion' => null]);
            self::reject_reservation($plan, $owner);
        }
        if ($plan->lessonid !== null) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $plan->courseid,
            'sourceid' => $plan->sourceid,
            'sourcekey' => $plan->sourcekey,
            // Размещение и вес действуют после публикации набора.
            'scopeid' => null,
            'ordertext' => null,
            'currentcontentid' => null,
        ]);
    }

    /**
     * Проверяет текущую ревизию и наличие чужой резервации той же следующей ревизии.
     *
     * @param stdClass $plan План урока.
     * @param stdClass|false $lesson Урок, найденный по ключу в курсе.
     * @return int Постоянный ID урока.
     */
    private static function reserve_replacement(stdClass $plan, stdClass|false $lesson): int {
        global $DB;

        if ($lesson === false || $lesson->currentcontentid === null) {
            throw new moodle_exception('revisionconflict', 'mod_smoothlingua');
        }
        $current = $DB->get_record('smoothlingua_content', ['id' => $lesson->currentcontentid, 'lessonid' => $lesson->id]);
        if ($current === false || $current->status !== 'published' || (int) $current->version !== (int) $plan->expectedversion) {
            throw new moodle_exception('revisionconflict', 'mod_smoothlingua');
        }
        $reserved = $DB->get_record('smoothlingua_content', ['lessonid' => $lesson->id, 'version' => $plan->version]);
        if ($reserved !== false) {
            $owner = $reserved->importlessonid === null ? false : $DB->get_record('smoothlingua_imp_lesson', [
                'id' => $reserved->importlessonid,
                'lessonid' => $lesson->id,
            ]);
            self::reject_reservation($plan, $owner);
        }
        return (int) $lesson->id;
    }

    /**
     * Отличает ожидаемую очистку чужого задания от резервации без живого владельца.
     *
     * @param stdClass $plan Текущий план.
     * @param stdClass|false $owner План владельца резервации.
     */
    private static function reject_reservation(stdClass $plan, stdClass|false $owner): never {
        global $DB;

        if ($owner !== false && (int) $owner->importid !== (int) $plan->importid && $owner->sourcekey === $plan->sourcekey) {
            $job = $DB->get_record('smoothlingua_import', [
                'id' => $owner->importid,
                'courseid' => $plan->courseid,
                'mode' => $plan->importmode,
            ]);
            if ($job !== false && $job->timecleaned === null && !in_array($job->status, ['done', 'failed'], true)) {
                throw new moodle_exception('reservationbusy', 'mod_smoothlingua');
            }
        }
        throw new moodle_exception('reservationconflict', 'mod_smoothlingua');
    }

    /**
     * Читает дерево через согласованные связи задания, места, плана и урока.
     *
     * @param int $contentid Идентификатор набора.
     * @return stdClass Набор и ID владеющего задания.
     */
    private static function owned_content(int $contentid): stdClass {
        global $DB;

        $sql = "SELECT c.id, c.lessonid, c.importlessonid, c.status, c.renderformat, i.id AS importid
                  FROM {smoothlingua_content} c
                  JOIN {smoothlingua_imp_lesson} p ON p.id = c.importlessonid AND p.lessonid = c.lessonid
                  JOIN {smoothlingua_lesson} l ON l.id = c.lessonid AND l.sourcekey = p.sourcekey
                  JOIN {smoothlingua_import} i ON i.id = p.importid AND i.courseid = l.courseid
                  JOIN {smoothlingua_imp_scope} s ON s.id = p.planscopeid AND s.importid = i.id
                  JOIN {course} co ON co.id = i.courseid
                 WHERE c.id = :id";
        $content = $DB->get_record_sql($sql, ['id' => $contentid]);
        if ($content === false || $content->renderformat !== revision_format::MULTIFILL->value) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return $content;
    }

    /**
     * Сохраняет страницу с уникальными исходным ID и позицией в наборе.
     *
     * @param int $contentid Идентификатор набора.
     * @param array{kind:string,sourceid:string,title:?string,sortindex:int} $record Событие страницы.
     */
    private static function append_page(int $contentid, array $record): void {
        global $DB;

        $sortindex = self::sort_index($record['sortindex']);
        $sourceid = $record['sourceid'];
        $key = ['contentid' => $contentid, 'sourcekey' => hash('sha256', $sourceid)];
        $page = $DB->get_record('smoothlingua_page', $key);
        $fields = ['sourceid' => text_storage::encode($sourceid), 'title' => text_storage::encode($record['title'])];
        if ($page !== false) {
            if (text_storage::decode($page->sourceid) !== $sourceid) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            if ((int) $page->sortindex !== $sortindex) {
                throw new moodle_exception('duplicateid', 'mod_smoothlingua');
            }
            self::assert_matches($page, $fields);
            return;
        }
        self::insert_once('smoothlingua_page', ['contentid' => $contentid, 'sortindex' => $sortindex], $key + $fields);
    }

    /**
     * Сохраняет одно размещение ноды, разрешая родителя на той же странице.
     *
     * @param stdClass $content Текущий подготовленный набор.
     * @param array{kind:string,sourceid:string,nodetype:string,speaking:?bool,stepped:?bool,checkable:?bool,
     *     pagesortindex:int,parentsortindex:?int,sortindex:int} $record Событие размещения ноды.
     */
    private static function append_node(stdClass $content, array $record): void {
        global $DB;

        $pageid = self::page_id((int) $content->id, $record['pagesortindex']);
        $sortindex = self::sort_index($record['sortindex']);
        $parentsortindex = $record['parentsortindex'];
        $parentid = null;
        if ($parentsortindex !== null) {
            self::check_parent_order($parentsortindex, $sortindex);
            $parentid = self::placed_node_id($content, $record['pagesortindex'], $parentsortindex);
        }
        $nodeid = self::permanent_node_id((int) $content->lessonid, $record['sourceid']);
        $placement = $DB->get_record('smoothlingua_nodecontent', ['contentid' => $content->id, 'nodeid' => $nodeid]);
        if ($placement !== false && ((int) $placement->pageid !== $pageid || (int) $placement->sortindex !== $sortindex)) {
            throw new moodle_exception('duplicateid', 'mod_smoothlingua');
        }
        $fields = [
            'nodeid' => $nodeid,
            'contentid' => (int) $content->id,
            'parentid' => $parentid,
            'nodetype' => $record['nodetype'],
            'speaking' => self::db_flag($record['speaking']),
            'stepped' => self::db_flag($record['stepped']),
            'checkable' => self::db_flag($record['checkable']),
        ];
        if ($placement === false) {
            self::insert_once('smoothlingua_nodecontent', ['pageid' => $pageid, 'sortindex' => $sortindex], $fields);
        } else {
            self::assert_matches($placement, $fields);
        }
        if ($record['nodetype'] === 'task' && $record['speaking'] === true) {
            self::ensure_speaking_default($nodeid);
        }
    }

    /**
     * Получает постоянный ID точной ноды или создаёт его для этого урока.
     *
     * @param int $lessonid Постоянный ID урока.
     * @param string $sourceid Исходный ID ноды.
     * @return int Постоянный ID ноды.
     */
    private static function permanent_node_id(int $lessonid, string $sourceid): int {
        global $DB;

        if ($sourceid === '') {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $key = ['lessonid' => $lessonid, 'sourcekey' => hash('sha256', $sourceid)];
        $node = $DB->get_record('smoothlingua_node', $key);
        if ($node === false) {
            return (int) $DB->insert_record('smoothlingua_node', $key + ['sourceid' => text_storage::encode($sourceid)]);
        }
        if (text_storage::decode($node->sourceid) !== $sourceid) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return (int) $node->id;
    }

    /**
     * Создаёт начальное назначение при первом появлении говорящего задания.
     *
     * @param int $nodeid Постоянный ID ноды.
     */
    private static function ensure_speaking_default(int $nodeid): void {
        global $DB;

        if (!$DB->record_exists('smoothlingua_speaking', ['nodeid' => $nodeid])) {
            $DB->insert_record('smoothlingua_speaking', ['nodeid' => $nodeid]);
        }
    }

    /**
     * Сохраняет данные и проверяет, что их родитель является коллекцией этой ноды.
     *
     * @param stdClass $content Текущий подготовленный набор.
     * @param array{kind:string,pagesortindex:int,nodesortindex:int,parentsortindex:?int,sortindex:int,
     *     datatype:string,datarole:?string,textvalue:?string,hint:string} $record Событие данных.
     */
    private static function append_data(stdClass $content, array $record): void {
        $nodecontentid = self::placed_node_id($content, $record['pagesortindex'], $record['nodesortindex']);
        $sortindex = self::sort_index($record['sortindex']);
        $parentsortindex = $record['parentsortindex'];
        $parentid = null;
        if ($parentsortindex !== null) {
            self::check_parent_order($parentsortindex, $sortindex);
            $parent = self::placed_data($nodecontentid, $parentsortindex);
            if ($parent->datatype !== 'collection') {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            $parentid = (int) $parent->id;
        }
        $datatype = $record['datatype'];
        if (!in_array($datatype, ['text', 'collection', 'media'], true) ||
                ($datatype === 'text') !== ($record['textvalue'] !== null)) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        self::insert_once('smoothlingua_data', ['nodecontentid' => $nodecontentid, 'sortindex' => $sortindex], [
            'parentid' => $parentid,
            'datatype' => $datatype,
            'datarole' => $record['datarole'],
            'textvalue' => text_storage::encode($record['textvalue']),
            'hint' => text_storage::encode($record['hint']),
        ]);
    }

    /**
     * Сохраняет одно значение массива ответов в исходном порядке.
     *
     * @param stdClass $content Текущий подготовленный набор.
     * @param array{kind:string,pagesortindex:int,nodesortindex:int,datasortindex:int,sortindex:int,answertext:string} $record
     *     Событие ключа ответа.
     */
    private static function append_answer(stdClass $content, array $record): void {
        $nodecontentid = self::placed_node_id($content, $record['pagesortindex'], $record['nodesortindex']);
        $dataid = (int) self::placed_data($nodecontentid, $record['datasortindex'])->id;
        self::insert_once('smoothlingua_answerkey', ['dataid' => $dataid, 'sortindex' => self::sort_index($record['sortindex'])], [
            'answertext' => text_storage::encode($record['answertext']),
        ]);
    }

    /**
     * Сохраняет неизменяемые метаданные media, оставляя размер и хеш файловой операции.
     *
     * @param stdClass $content Текущий подготовленный набор.
     * @param array{kind:string,pagesortindex:int,nodesortindex:int,datasortindex:int,sourcefilename:string,mimetype:string} $record
     *     Событие вложения.
     * @return array{int,int} Идентификаторы вложения и его media-данных.
     */
    private static function append_asset(stdClass $content, array $record): array {
        $nodecontentid = self::placed_node_id($content, $record['pagesortindex'], $record['nodesortindex']);
        $data = self::placed_data($nodecontentid, $record['datasortindex']);
        if ($data->datatype !== 'media') {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $dataid = (int) $data->id;
        $sourcefilename = $record['sourcefilename'];
        $filename = 'asset';
        if (preg_match('/\.([A-Za-z0-9]{1,16})\z/', $sourcefilename, $matches) === 1) {
            $filename .= '.' . strtolower($matches[1]);
        }
        $assetid = self::insert_once('smoothlingua_asset', ['dataid' => $dataid], [
            'sourcefilename' => text_storage::encode($sourcefilename),
            'filename' => $filename,
            'mimetype' => text_storage::encode($record['mimetype']),
        ]);
        return [$assetid, $dataid];
    }

    /**
     * Разрешает курсор продолжения, включая позицию существующего предка.
     *
     * @param stdClass $content Текущий подготовленный набор.
     * @param array{pagesortindex:int,nodesortindex:int,datasortindex:?int}|null $position Следующая позиция разбора.
     * @return array{nodecontentid:?int,dataid:?int} Разрешённые ссылки.
     */
    private static function resolve_position(stdClass $content, ?array $position): array {
        if ($position === null) {
            return ['nodecontentid' => null, 'dataid' => null];
        }
        $nodecontentid = self::placed_node_id($content, $position['pagesortindex'], $position['nodesortindex']);
        $datasortindex = $position['datasortindex'];
        $dataid = $datasortindex === null ? null : (int) self::placed_data($nodecontentid, $datasortindex)->id;
        return ['nodecontentid' => $nodecontentid, 'dataid' => $dataid];
    }

    /**
     * Разрешает индекс страницы внутри текущего набора.
     *
     * @param int $contentid Набор содержимого.
     * @param int $pagesortindex Индекс страницы.
     * @return int Идентификатор страницы.
     */
    private static function page_id(int $contentid, int $pagesortindex): int {
        global $DB;

        $pageid = $DB->get_field('smoothlingua_page', 'id', [
            'contentid' => $contentid,
            'sortindex' => self::sort_index($pagesortindex),
        ]);
        if ($pageid === false) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return (int) $pageid;
    }

    /**
     * Разрешает размещение внутри страницы, проверяя принадлежность постоянной ноды уроку.
     *
     * @param stdClass $content Текущий подготовленный набор.
     * @param int $pagesortindex Индекс страницы.
     * @param int $nodesortindex Индекс размещения.
     * @return int Идентификатор записи размещения.
     */
    private static function placed_node_id(stdClass $content, int $pagesortindex, int $nodesortindex): int {
        global $DB;

        $sql = "SELECT nc.id
                  FROM {smoothlingua_page} p
                  JOIN {smoothlingua_nodecontent} nc ON nc.pageid = p.id AND nc.contentid = p.contentid
                  JOIN {smoothlingua_node} n ON n.id = nc.nodeid AND n.lessonid = :lessonid
                 WHERE p.contentid = :contentid AND p.sortindex = :pagesortindex AND nc.sortindex = :nodesortindex";
        $id = $DB->get_field_sql($sql, [
            'lessonid' => (int) $content->lessonid,
            'contentid' => (int) $content->id,
            'pagesortindex' => self::sort_index($pagesortindex),
            'nodesortindex' => self::sort_index($nodesortindex),
        ]);
        if ($id === false) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return (int) $id;
    }

    /**
     * Разрешает индекс данных в заданном размещении ноды.
     *
     * @param int $nodecontentid ID размещения.
     * @param int $datasortindex Индекс элемента данных.
     * @return stdClass Элемент данных.
     */
    private static function placed_data(int $nodecontentid, int $datasortindex): stdClass {
        global $DB;

        $data = $DB->get_record('smoothlingua_data', [
            'nodecontentid' => $nodecontentid,
            'sortindex' => self::sort_index($datasortindex),
        ]);
        if ($data === false) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return $data;
    }

    /**
     * Вставляет запись либо сверяет все неизменяемые поля существующей записи.
     *
     * @param string $table Таблица XMLDB.
     * @param array<string, int|string> $coordinate Поля уникальной позиции.
     * @param array<string, int|string|null> $fields Остальные неизменяемые поля.
     * @return int ID записи.
     */
    private static function insert_once(string $table, array $coordinate, array $fields): int {
        global $DB;

        $existing = $DB->get_record($table, $coordinate);
        if ($existing === false) {
            return (int) $DB->insert_record($table, $coordinate + $fields);
        }
        self::assert_matches($existing, $fields);
        return (int) $existing->id;
    }

    /**
     * Сверяет значения повтора, приводя числовое представление DML к целому.
     *
     * @param stdClass $row Записанная строка.
     * @param array<string, int|string|null> $fields Неизменяемые поля.
     */
    private static function assert_matches(stdClass $row, array $fields): void {
        foreach ($fields as $field => $expected) {
            $actual = $row->$field;
            if (is_int($expected) && $actual !== null) {
                $actual = (int) $actual;
            }
            if ($actual !== $expected) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
        }
    }

    /**
     * Проверяет нулевую систему индексов событий.
     *
     * @param int $index Индекс события.
     * @return int Проверенный индекс.
     */
    private static function sort_index(int $index): int {
        if ($index < 0) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return $index;
    }

    /**
     * Проверяет, что в прямом обходе родитель расположен перед потомком.
     *
     * @param int $parentindex Индекс родителя.
     * @param int $childindex Индекс потомка.
     */
    private static function check_parent_order(int $parentindex, int $childindex): void {
        if ($parentindex >= $childindex) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * Сохраняет различие отсутствующего и выключенного флага.
     *
     * @param bool|null $value Исходный флаг.
     * @return int|null Представление в XMLDB.
     */
    private static function db_flag(?bool $value): ?int {
        return $value === null ? null : (int) $value;
    }

    /**
     * Разрешает файловый элемент по дереву подготавливаемого набора.
     *
     * @param int $assetid Идентификатор вложения.
     * @return stdClass Файловые метаданные, роль и ID задания.
     */
    private static function building_asset(int $assetid): stdClass {
        global $DB;

        $sql = "SELECT a.*, d.datarole, nc.contentid
                  FROM {smoothlingua_asset} a
                  JOIN {smoothlingua_data} d ON d.id = a.dataid AND d.datatype = :datatype
                  JOIN {smoothlingua_nodecontent} nc ON nc.id = d.nodecontentid
                  JOIN {smoothlingua_page} p ON p.id = nc.pageid AND p.contentid = nc.contentid
                  JOIN {smoothlingua_content} c ON c.id = nc.contentid
                  JOIN {smoothlingua_node} n ON n.id = nc.nodeid AND n.lessonid = c.lessonid
                 WHERE a.id = :id";
        $asset = $DB->get_record_sql($sql, ['id' => $assetid, 'datatype' => 'media']);
        if ($asset === false || preg_match('/\Aasset(?:\.[a-z0-9]{1,16})?\z/', $asset->filename) !== 1) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $content = self::owned_content((int) $asset->contentid);
        if ($content->status !== 'building') {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $asset->importid = (int) $content->importid;
        return $asset;
    }

    /**
     * Проверяет тип, принадлежность и подтверждённую длину файла перед локальным чтением.
     *
     * @param string $path Ожидаемый путь в spool задания.
     * @param int $expectedsize Подтверждённое число байтов.
     * @return array Проверенные метаданные файла.
     */
    private static function asset_stat(string $path, int $expectedsize): array {
        $stat = workspace_path::file($path, 'storeasset');
        if ($stat === false) {
            throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua');
        }
        if ($expectedsize < 0 || $stat['size'] !== $expectedsize) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
        return $stat;
    }

    /**
     * Повторно проверяет имя локального файла при вызове API, принимающего путь.
     *
     * @param string $path Канонический путь файла.
     * @param array $expected Метаданные до чтения.
     */
    private static function require_same_asset(string $path, array $expected): void {
        $current = self::asset_stat($path, $expected['size']);
        if (!workspace_path::same_file($expected, $current) || $expected['mtime'] !== $current['mtime']) {
            throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua');
        }
    }

    /**
     * При повторе сверяет байты подтверждённого локального файла с хешем File API.
     *
     * @param string $path Канонический путь файла.
     * @param array $expected Метаданные до чтения.
     * @return string SHA-1 результата декодирования.
     */
    private static function hash_asset(string $path, array $expected): string {
        $stream = workspace_path::open($path, 'rb', 'storeasset');
        try {
            $opened = fstat($stream);
            if ($opened === false) {
                throw new moodle_exception('importio', 'mod_smoothlingua');
            }
            if (!workspace_path::same_file($expected, $opened) || $opened['size'] !== $expected['size']) {
                throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua');
            }
            $context = hash_init('sha1');
            if (@hash_update_stream($context, $stream, $expected['size']) !== $expected['size']) {
                throw new moodle_exception('importio', 'mod_smoothlingua');
            }
            self::require_same_asset($path, $expected);
            return hash_final($context);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Выбирает пассивный MIME только при согласии объявления, расширения и содержимого.
     *
     * @param stdClass $asset Метаданные с каноническим filename, закодированным mimetype и datarole.
     * @param string $path Локальный путь к файлу, проверенный вызывающей стороной.
     * @return string MIME для записи File API.
     */
    public static function safe_mimetype(stdClass $asset, string $path): string {
        $extension = pathinfo($asset->filename, PATHINFO_EXTENSION);
        $expected = match ($extension) {
            'gif' => 'image/gif',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'm4a' => 'audio/mp4',
            'oga', 'ogg' => 'audio/ogg',
            'mp4' => 'video/mp4',
            'ogv' => 'video/ogg',
            'webm' => 'video/webm',
            'txt' => 'text/plain',
            'vtt' => 'text/vtt',
            default => null,
        };
        $declared = self::normalise_mimetype(text_storage::decode($asset->mimetype) ?? '');
        if ($expected === null || $declared !== $expected) {
            return 'application/octet-stream';
        }
        if ($expected === 'text/vtt') {
            $header = $asset->datarole === 'subtitles' ? file_get_contents($path, false, null, 0, 4096) : false;
            return $header !== false &&
                preg_match('/\A(?:\xEF\xBB\xBF)?WEBVTT(?:[\t ][^\r\n]*)?(?:\r\n|\n|\r|\z)/', $header) === 1
                ? 'text/vtt' : 'application/octet-stream';
        }
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        return $detected !== false && self::normalise_mimetype($detected) === $expected ? $expected : 'application/octet-stream';
    }

    /**
     * Сводит эквивалентные обозначения детектора и источника к стандартному типу.
     *
     * @param string $type MIME из документа или детектора.
     * @return string Нормализованный MIME.
     */
    private static function normalise_mimetype(string $type): string {
        $type = strtolower(trim($type));
        return match ($type) {
            'audio/mp3' => 'audio/mpeg',
            'audio/x-wav', 'audio/vnd.wave', 'audio/wave' => 'audio/wav',
            'audio/x-m4a' => 'audio/mp4',
            default => $type,
        };
    }

    /**
     * Проверяет полный файловый ключ Moodle и факт сохранения нужного размера.
     *
     * @param stored_file $file Запись Moodle File API.
     * @param int $contextid Системный контекст области.
     * @param stdClass $asset Строка файловых метаданных.
     * @param int $size Подтверждённый размер.
     * @return string Хеш внутренней записи File API.
     */
    private static function verify_stored_file(stored_file $file, int $contextid, stdClass $asset, int $size): string {
        if ($file->is_directory() || $file->is_external_file() || (int) $file->get_contextid() !== $contextid
                || $file->get_component() !== 'mod_smoothlingua' || $file->get_filearea() !== self::FILEAREA
                || (int) $file->get_itemid() !== (int) $asset->id || $file->get_filepath() !== '/'
                || $file->get_filename() !== $asset->filename || (int) $file->get_filesize() !== $size) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
        $hash = $file->get_contenthash();
        if (preg_match('/\A[0-9a-f]{40}\z/', $hash) !== 1) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
        return $hash;
    }

    /**
     * Подтверждает размер и хеш вместе. Вызов выполняется под блокировкой задания.
     *
     * @param stdClass $asset Строка файловых метаданных.
     * @param int $size Проверенный размер.
     * @param string $hash Проверенный хеш File API.
     */
    private static function confirm_asset_metadata(stdClass $asset, int $size, string $hash): void {
        global $DB;

        if ($asset->filesize !== null || $asset->contenthash !== null) {
            if ($asset->filesize === null || (int) $asset->filesize !== $size || $asset->contenthash !== $hash) {
                throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
            }
            return;
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            $DB->update_record('smoothlingua_asset', ['id' => $asset->id, 'filesize' => $size, 'contenthash' => $hash]);
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }
}
