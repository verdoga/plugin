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

use coding_exception;
use core\context\module;
use core\context\system;
use file_storage;
use moodle_exception;
use stdClass;
use stored_file;

/**
 * Готовит постоянные файлы и переключает действующий набор урока.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class publication {
    /** @var string Область системных вложений импорта. */
    private const string STAGED = 'importasset';

    /** @var string Область постоянных вложений в контексте модуля. */
    private const string PERMANENT = 'lessonasset';

    /**
     * Копирует одно вложение в проверенный модуль вне транзакции контрольной точки.
     *
     * @param int $assetid Идентификатор вложения из готового дерева.
     * @param int $cmid Подтверждённый элемент курса этого урока.
     */
    public static function copy_asset(int $assetid, int $cmid): void {
        global $DB;

        $DB->transactions_forbidden();
        $asset = self::load_asset($assetid);
        $plan = self::load_plan((int) $asset->importlessonid);
        [$cm, $contextid] = self::resolve_module($plan, $cmid);
        $switched = self::already_current($plan);
        if (!$switched) {
            self::previous_revision($plan, false);
            if ($plan->importmode === 'add') {
                self::addition_scope($plan, $cm);
            }
        }

        $storage = get_file_storage();
        $source = self::area_file($storage, (int) system::instance()->id, self::STAGED, $asset);
        $target = self::area_file($storage, $contextid, self::PERMANENT, $asset);
        if ($source === null) {
            if ($switched && $plan->status === 'published' && $target !== null) {
                self::require_readable($storage, $target);
                return;
            }
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
        self::require_readable($storage, $source);
        if ($target === null && !$switched) {
            $target = $storage->create_file_from_storedfile([
                'contextid' => $contextid,
                'filearea' => self::PERMANENT,
            ], $source);
            self::verify_file($target, $contextid, self::PERMANENT, $asset);
        }
        if ($target === null || $target->get_mimetype() !== $source->get_mimetype()) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Переключает указатель под блокировками задания, курса и урока в транзакции B.
     *
     * @param int $importlessonid Идентификатор готового урока в плане.
     * @param int $cmid Подтверждённый элемент курса этого урока.
     * @return int|null Вытесненный набор, если он ещё связан с публикацией.
     */
    public static function switch_current(int $importlessonid, int $cmid): ?int {
        global $DB;

        if (!$DB->is_transaction_started()) {
            throw new coding_exception('Publication requires the caller transaction');
        }
        $plan = self::load_plan($importlessonid);
        [$cm, $contextid] = self::resolve_module($plan, $cmid);
        $switched = self::already_current($plan);
        $previousid = self::previous_revision($plan, $switched);
        if ($switched) {
            return $previousid;
        }

        $scopeid = $plan->importmode === 'add' ? self::addition_scope($plan, $cm) : null;
        self::require_prepared_package((int) $plan->importid);
        self::require_copied_assets($plan, $contextid);
        self::update_pointer($plan, $previousid, $scopeid);
        $DB->set_field('smoothlingua_content', 'status', 'published', ['id' => $plan->contentid]);
        return $previousid;
    }

    /**
     * Разрешает вложение по связям файла, данных, ноды, страницы и набора.
     *
     * @param int $assetid Идентификатор вложения.
     * @return stdClass Подтверждённые файловые метаданные.
     */
    private static function load_asset(int $assetid): stdClass {
        global $DB;

        $sql = "SELECT a.id, a.filename, a.filesize, a.contenthash, c.importlessonid
                  FROM {smoothlingua_asset} a
                  JOIN {smoothlingua_data} d ON d.id = a.dataid AND d.datatype = :datatype
                  JOIN {smoothlingua_nodecontent} nc ON nc.id = d.nodecontentid
                  JOIN {smoothlingua_page} p ON p.id = nc.pageid AND p.contentid = nc.contentid
                  JOIN {smoothlingua_content} c ON c.id = nc.contentid
                  JOIN {smoothlingua_node} n ON n.id = nc.nodeid AND n.lessonid = c.lessonid
                 WHERE a.id = :assetid";
        $asset = $DB->get_record_sql($sql, ['assetid' => $assetid, 'datatype' => 'media']);
        if ($asset === false) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        if ($asset->filesize === null || (int) $asset->filesize < 0
                || preg_match('/\A[a-f0-9]{40}\z/', (string) $asset->contenthash) !== 1
                || preg_match('/\Aasset(?:\.[a-z0-9]{1,16})?\z/', $asset->filename) !== 1) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
        return $asset;
    }

    /**
     * Разрешает подготовленный план в области его курса, урока и исходной идентичности.
     *
     * @param int $importlessonid Идентификатор записи плана.
     * @return stdClass План, набор содержимого и действующий указатель урока.
     */
    private static function load_plan(int $importlessonid): stdClass {
        global $DB;

        $DB->mark_tables_for_primary(
            'smoothlingua_imp_lesson', 'smoothlingua_import', 'smoothlingua_imp_scope',
            'course', 'smoothlingua_lesson', 'smoothlingua_content',
        );

        $sql = "SELECT p.id, p.importid, p.planscopeid, p.lessonid, p.sourceid, p.sourcekey, p.cmid, p.createdcm,
                       p.expectedversion, p.version, p.ordertext, p.status, p.timeprepared, p.previouscontentid,
                       i.mode AS importmode, i.phase AS importphase, i.courseid, c.id AS contentid, c.status AS contentstatus,
                       l.currentcontentid, l.sourceid AS lessonsourceid, l.sourcekey AS lessonsourcekey
                  FROM {smoothlingua_imp_lesson} p
                  JOIN {smoothlingua_import} i ON i.id = p.importid
                  JOIN {smoothlingua_imp_scope} ps ON ps.id = p.planscopeid AND ps.importid = i.id
                  JOIN {course} co ON co.id = i.courseid
                  JOIN {smoothlingua_lesson} l ON l.id = p.lessonid AND l.courseid = co.id
                  JOIN {smoothlingua_content} c ON c.importlessonid = p.id AND c.lessonid = l.id AND c.version = p.version
                 WHERE p.id = :planid";
        $plan = $DB->get_record_sql($sql, ['planid' => $importlessonid]);
        if ($plan === false || $plan->timeprepared === null || !in_array($plan->importmode, ['add', 'replace'], true)) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $sourceid = text_storage::decode($plan->sourceid);
        $lessonsourceid = text_storage::decode($plan->lessonsourceid);
        if ($sourceid === null || $lessonsourceid === null || $plan->sourcekey !== $plan->lessonsourcekey
                || identity::lesson_key($sourceid) !== $plan->sourcekey
                || identity::fold_lesson_id($sourceid) !== identity::fold_lesson_id($lessonsourceid)) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return $plan;
    }

    /**
     * Сверяет нативный CM, экземпляр, физический раздел и модульный контекст.
     *
     * @param stdClass $plan План с подтверждённым CM.
     * @param int $cmid Идентификатор переданного CM.
     * @return array{stdClass,int} Нативная запись и ID контекста модуля.
     */
    private static function resolve_module(stdClass $plan, int $cmid): array {
        global $DB;

        $DB->mark_tables_for_primary('course_modules', 'modules', 'context', 'smoothlingua', 'course_sections');

        $courseid = (int) $plan->courseid;
        $createdcm = (int) ($plan->importmode === 'add');
        if ($cmid <= 0 || (int) $plan->cmid !== $cmid || (int) $plan->createdcm !== $createdcm) {
            throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
        }
        $cm = get_coursemodule_from_id('smoothlingua', $cmid, $courseid);
        if ($cm === false || (int) $cm->deletioninprogress !== 0) {
            throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
        }
        $instance = ['id' => $cm->instance, 'course' => $courseid, 'lessonid' => $plan->lessonid];
        if (!$DB->record_exists('smoothlingua', $instance)
                || !$DB->record_exists('course_sections', ['id' => $cm->section, 'course' => $courseid])) {
            throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
        }
        $context = module::instance($cmid, IGNORE_MISSING);
        if ($context === false) {
            throw new moodle_exception('lessontargetchanged', 'mod_smoothlingua');
        }
        return [$cm, (int) $context->id];
    }

    /**
     * Проверяет допустимую стадию публикации и распознаёт повтор по текущему указателю.
     *
     * @param stdClass $plan План и его подготовленный набор.
     * @return bool Набор уже действует для данного урока.
     */
    private static function already_current(stdClass $plan): bool {
        if ((int) $plan->currentcontentid === (int) $plan->contentid) {
            if ($plan->contentstatus === 'published' && in_array($plan->status, ['publishing', 'published'], true)) {
                return true;
            }
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        if ($plan->contentstatus === 'published') {
            throw new moodle_exception('revisionconflict', 'mod_smoothlingua');
        }
        if ($plan->contentstatus !== 'ready' || $plan->status !== 'publishing' || $plan->importphase !== 'publishing') {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return false;
    }

    /**
     * Сверяет ожидаемую ревизию и восстанавливает прежний набор на повторе.
     *
     * @param stdClass $plan Текущий план публикации.
     * @param bool $switched Целевой набор уже действует.
     * @return int|null Идентификатор предыдущего набора.
     */
    private static function previous_revision(stdClass $plan, bool $switched): ?int {
        global $DB;

        $version = (int) $plan->version;
        if ($plan->importmode === 'add') {
            if ($version < 1 || $plan->expectedversion !== null || $plan->previouscontentid !== null
                    || (!$switched && $plan->currentcontentid !== null)) {
                throw new moodle_exception('revisionconflict', 'mod_smoothlingua');
            }
            return null;
        }

        $expected = (int) $plan->expectedversion;
        if ($expected < 1 || $expected === PHP_INT_MAX || $version !== $expected + 1) {
            throw new moodle_exception('revisionconflict', 'mod_smoothlingua');
        }
        $params = ['lessonid' => $plan->lessonid, 'version' => $expected, 'status' => 'published'];
        $previousid = $DB->get_field('smoothlingua_content', 'id', $params);
        if ($switched && $previousid === false && $plan->status === 'published' && $plan->previouscontentid === null) {
            // Очистка после подтверждённой публикации может уже удалить вытесненный набор.
            return null;
        }
        $knownid = $switched ? $plan->previouscontentid : $plan->currentcontentid;
        if ($previousid === false || (!$switched && $knownid === null)
                || ($knownid !== null && (int) $knownid !== (int) $previousid)) {
            throw new moodle_exception('revisionconflict', 'mod_smoothlingua');
        }
        return (int) $previousid;
    }

    /**
     * Проверяет подтверждённое физическое место нового скрытого элемента.
     *
     * @param stdClass $plan Подготовленное добавление урока.
     * @param stdClass $cm Нативная запись элемента.
     * @return int ID постоянной области размещения.
     */
    private static function addition_scope(stdClass $plan, stdClass $cm): int {
        global $DB;

        $sql = "SELECT s.id
                  FROM {smoothlingua_imp_scope} p
                  JOIN {smoothlingua_scope} s ON s.id = p.scopeid AND s.sectionid = p.sectionid
                 WHERE p.id = :planscopeid AND p.importid = :importid AND p.status = :status
                   AND s.courseid = :courseid AND s.sectionid = :sectionid";
        $scopeid = $DB->get_field_sql($sql, [
            'planscopeid' => $plan->planscopeid,
            'importid' => $plan->importid,
            'status' => 'materialized',
            'courseid' => $plan->courseid,
            'sectionid' => $cm->section,
        ]);
        if ($scopeid === false || (int) $cm->visible !== 0) {
            throw new moodle_exception('placementchanged', 'mod_smoothlingua');
        }
        return (int) $scopeid;
    }

    /**
     * Ищет единственный файл вложения в адресуемой области File API.
     *
     * @param file_storage $storage Хранилище Moodle.
     * @param int $contextid Идентификатор владельца области.
     * @param string $area Имя области.
     * @param stdClass $asset Подтверждённое вложение.
     * @return stored_file|null Запись или пустая область.
     */
    private static function area_file(file_storage $storage, int $contextid, string $area, stdClass $asset): ?stored_file {
        $files = $storage->get_area_files($contextid, 'mod_smoothlingua', $area, (int) $asset->id, '', false, 0, 0, 2);
        $file = reset($files);
        if ($file === false) {
            return null;
        }
        if (count($files) !== 1) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
        self::verify_file($file, $contextid, $area, $asset);
        return $file;
    }

    /**
     * Сверяет неизменяемые поля копии с проверенными метаданными вложения.
     *
     * @param stored_file $file Запись Moodle File API.
     * @param int $contextid Ожидаемый контекст.
     * @param string $area Ожидаемая область.
     * @param stdClass $asset Подтверждённое вложение.
     */
    private static function verify_file(stored_file $file, int $contextid, string $area, stdClass $asset): void {
        if ($file->is_directory() || $file->is_external_file() || $file->get_referencefileid() !== null
                || (int) $file->get_status() !== 0 || (int) $file->get_contextid() !== $contextid
                || $file->get_component() !== 'mod_smoothlingua' || $file->get_filearea() !== $area
                || (int) $file->get_itemid() !== (int) $asset->id || $file->get_filepath() !== '/'
                || $file->get_filename() !== $asset->filename || (int) $file->get_filesize() !== (int) $asset->filesize
                || $file->get_contenthash() !== $asset->contenthash) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет доступность общих байтов File API до подтверждения копии.
     *
     * @param file_storage $storage Хранилище Moodle.
     * @param stored_file $file Проверенная локальная запись File API.
     */
    private static function require_readable(file_storage $storage, stored_file $file): void {
        $filesystem = $storage->get_file_system();
        if (!$filesystem->is_file_readable_locally_by_storedfile($file)
                && !$filesystem->is_file_readable_remotely_by_storedfile($file)) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет барьер подготовки всех уроков задания до первого переключения.
     *
     * @param int $importid Идентификатор задания.
     */
    private static function require_prepared_package(int $importid): void {
        global $DB;

        $sql = "SELECT p.id
                  FROM {smoothlingua_imp_lesson} p
             LEFT JOIN {smoothlingua_content} c ON c.importlessonid = p.id AND c.lessonid = p.lessonid AND c.version = p.version
                 WHERE p.importid = :importid
                   AND (p.timeprepared IS NULL OR (p.timepublished IS NULL AND (c.id IS NULL OR c.status <> :ready)))";
        if ($DB->record_exists_sql($sql, [
            'importid' => $importid,
            'ready' => 'ready',
        ])) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * Ищет неподтверждённое вложение по индексам дерева, порций и File API.
     *
     * @param stdClass $plan Готовый набор и владелец порций.
     * @param int $contextid Модульный контекст целевых файлов.
     */
    private static function require_copied_assets(stdClass $plan, int $contextid): void {
        global $DB;

        $filename = $DB->sql_equal('f.filename', 'a.filename');
        $sourcefilename = $DB->sql_equal('s.filename', 'a.filename');
        $contenthash = $DB->sql_equal('f.contenthash', 'a.contenthash');
        $sourcehash = $DB->sql_equal('s.contenthash', 'a.contenthash');
        $mimetype = $DB->sql_equal('f.mimetype', 's.mimetype');
        $namelength = $DB->sql_length('a.filename');
        $sql = "SELECT d.id
                  FROM {smoothlingua_nodecontent} nc
                  JOIN {smoothlingua_data} d ON d.nodecontentid = nc.id
             LEFT JOIN {smoothlingua_page} p ON p.id = nc.pageid AND p.contentid = nc.contentid
             LEFT JOIN {smoothlingua_node} n ON n.id = nc.nodeid AND n.lessonid = :lessonid
             LEFT JOIN {smoothlingua_asset} a ON a.dataid = d.id
                 WHERE nc.contentid = :contentid AND (d.datatype = :media OR a.id IS NOT NULL)
                   AND (p.id IS NULL OR n.id IS NULL OR d.datatype <> :mediatype
                        OR a.id IS NULL OR a.filesize IS NULL OR a.filesize < 0 OR a.contenthash IS NULL
                        OR NOT EXISTS (
                            SELECT 1
                              FROM {smoothlingua_imp_piece} ip
                             WHERE ip.importid = :importid AND ip.importlessonid = :planid
                               AND ip.assetid = a.id AND ip.phase = :phase AND ip.status = :done
                        ) OR NOT EXISTS (
                            SELECT 1
                              FROM {files} f
                              JOIN {files} s ON s.itemid = f.itemid AND s.component = f.component
                             WHERE f.component = :component AND f.filearea = :permanent AND f.contextid = :modulecontext
                               AND f.itemid = a.id AND f.filepath = :targetroot AND {$filename}
                               AND f.filesize = a.filesize AND {$contenthash} AND f.referencefileid IS NULL AND f.status = 0
                               AND s.filearea = :staged AND s.contextid = :systemcontext AND s.filepath = :sourceroot
                               AND {$sourcefilename} AND s.filesize = a.filesize AND {$sourcehash}
                               AND s.referencefileid IS NULL AND s.status = 0 AND {$mimetype}
                               AND {$DB->sql_length('f.filename')} = {$namelength}
                               AND {$DB->sql_length('s.filename')} = {$namelength}
                        ))";
        if ($DB->record_exists_sql($sql, [
            'lessonid' => $plan->lessonid,
            'contentid' => $plan->contentid,
            'media' => 'media',
            'mediatype' => 'media',
            'importid' => $plan->importid,
            'planid' => $plan->id,
            'phase' => 'copyasset',
            'done' => 'done',
            'component' => 'mod_smoothlingua',
            'permanent' => self::PERMANENT,
            'modulecontext' => $contextid,
            'targetroot' => '/',
            'staged' => self::STAGED,
            'systemcontext' => (int) system::instance()->id,
            'sourceroot' => '/',
        ])) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Меняет указатель, только пока он совпадает с проверенным предшественником.
     *
     * @param stdClass $plan План публикации.
     * @param int|null $previousid Проверенный текущий набор.
     * @param int|null $scopeid Подтверждённое место для добавления.
     */
    private static function update_pointer(stdClass $plan, ?int $previousid, ?int $scopeid): void {
        global $DB;

        $params = ['id' => $plan->lessonid, 'courseid' => $plan->courseid, 'contentid' => $plan->contentid];
        if ($previousid === null) {
            $sql = "UPDATE {smoothlingua_lesson}
                       SET currentcontentid = :contentid, scopeid = :scopeid, ordertext = :ordertext
                     WHERE id = :id AND courseid = :courseid AND currentcontentid IS NULL";
            $DB->execute($sql, $params + ['scopeid' => $scopeid, 'ordertext' => $plan->ordertext]);
        } else {
            $sql = "UPDATE {smoothlingua_lesson}
                       SET currentcontentid = :contentid
                     WHERE id = :id AND courseid = :courseid AND currentcontentid = :previousid";
            $DB->execute($sql, $params + ['previousid' => $previousid]);
        }
        if (!$DB->record_exists('smoothlingua_lesson', [
            'id' => $plan->lessonid,
            'courseid' => $plan->courseid,
            'currentcontentid' => $plan->contentid,
        ])) {
            throw new moodle_exception('revisionconflict', 'mod_smoothlingua');
        }
    }
}
