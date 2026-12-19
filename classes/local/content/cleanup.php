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

namespace mod_smoothlingua\local\content;

use core\context\module;
use core\context\system;
use core\lock\lock;
use core\lock\lock_config;
use core\task\manager;
use core_course\modinfo;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\assignment\peer_rules;
use mod_smoothlingua\local\assignment\reconcile;
use mod_smoothlingua\local\meeting\erasure;
use mod_smoothlingua\local\review\review_erasure;
use mod_smoothlingua\task\process_review_source;
use moodle_exception;
use stdClass;
use Throwable;

/**
 * Удаляет наборы импорта, пустые резервации и данные удаляемой активности.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cleanup {
    /** @var string Область подготовленного вложения в системном контексте. */
    private const string STAGED = 'importasset';

    /** @var string Область постоянной копии в контексте модуля. */
    private const string PERMANENT = 'lessonasset';

    /** @var int Размер группы при штатном удалении элемента. */
    private const int MODULE_BATCH = 100;

    /** @var int Срок удержания при полной очистке до возврата в Moodle. */
    private const int NATIVE_LOCK_LIFETIME = 86400;

    /** @var int Срок удержания при окончательном снятии пустого экземпляра. */
    private const int FINISH_LOCK_LIFETIME = 300;

    /**
     * Удаляет порцию строк неактуального набора под удерживаемой B блокировкой урока.
     *
     * @param int $contentid Подтверждённый идентификатор набора.
     * @param int $rowlimit Максимальное число удаляемых строк набора.
     * @return bool Набор отсутствует или удалён полностью.
     */
    public static function discard_content(int $contentid, int $rowlimit): bool {
        global $DB;

        self::require_limit($rowlimit);
        $content = $DB->get_record('smoothlingua_content', ['id' => $contentid], 'id,lessonid,importlessonid');
        if ($content === false) {
            return true;
        }
        if ($DB->record_exists('smoothlingua_lesson', ['currentcontentid' => $contentid])) {
            throw new moodle_exception('activecontentcleanup', 'mod_smoothlingua');
        }
        self::require_tree_links($content);
        return self::discard_tree($content, $rowlimit, protectreferences: true);
    }

    /**
     * Освобождает резервацию неопубликованного урока под удерживаемой B блокировкой урока.
     *
     * @param int $importlessonid План добавления, за которым закреплена резервация.
     * @param int $rowlimit Максимальное число удаляемых строк связанных учебных данных.
     * @return bool Собственная резервация отсутствует или удалена полностью.
     */
    public static function discard_reservation(int $importlessonid, int $rowlimit): bool {
        global $DB;

        self::require_limit($rowlimit);
        $plan = $DB->get_record('smoothlingua_imp_lesson', ['id' => $importlessonid]);
        if ($plan === false || $plan->lessonid === null) {
            return true;
        }
        $lesson = $DB->get_record('smoothlingua_lesson', ['id' => $plan->lessonid]);
        self::require_empty_reservation($plan, $lesson);

        if ($lesson !== false) {
            $nodes = 'SELECT id FROM {smoothlingua_node} WHERE lessonid = :lessonid';
            $params = ['lessonid' => $lesson->id];
            $speaking = $DB->get_records_sql(
                "SELECT id FROM {smoothlingua_speaking} WHERE nodeid IN ($nodes) ORDER BY id",
                $params,
                0,
                $rowlimit,
            );
            if ($speaking !== []) {
                $DB->delete_records_list('smoothlingua_speaking', 'id', array_keys($speaking));
                return false;
            }
            $rows = $DB->get_records('smoothlingua_node', $params, 'id', 'id', 0, $rowlimit);
            if ($rows !== []) {
                $DB->delete_records_list('smoothlingua_node', 'id', array_keys($rows));
                return false;
            }
        }

        self::release_reservation($plan);
        return true;
    }

    /**
     * Удаляет системную файловую копию после подтверждённой публикации под блокировкой урока B.
     *
     * @param int $assetid Подтверждённый идентификатор вложения.
     */
    public static function discard_staged_asset(int $assetid): void {
        global $DB;

        $sql = "SELECT a.id, a.filename, a.filesize, a.contenthash, c.lessonid, c.importlessonid,
                       c.status, p.timepublished
                  FROM {smoothlingua_asset} a
                  JOIN {smoothlingua_data} d ON d.id = a.dataid
                  JOIN {smoothlingua_nodecontent} n ON n.id = d.nodecontentid
                  JOIN {smoothlingua_content} c ON c.id = n.contentid
             LEFT JOIN {smoothlingua_imp_lesson} p ON p.id = c.importlessonid AND p.lessonid = c.lessonid
                 WHERE a.id = :id";
        $asset = $DB->get_record_sql($sql, ['id' => $assetid]);
        if ($asset === false) {
            if ($DB->record_exists('smoothlingua_asset', ['id' => $assetid])) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            return;
        }
        if ($asset->status !== 'published' || $asset->timepublished === null) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }

        $contextid = self::revision_context($asset);
        $storage = get_file_storage();
        $systemid = (int) system::instance()->id;
        if ($storage->get_area_files($systemid, 'mod_smoothlingua', self::STAGED, $assetid, '', true, 0, 0, 1) === []) {
            return;
        }
        self::require_permanent_file($asset, $contextid);
        self::require_unreferenced_asset_area($systemid, self::STAGED, $assetid);
        $files = $storage->get_area_files($systemid, 'mod_smoothlingua', self::STAGED, $assetid, '', false, 0, 0, 2);
        if ($files !== [] && (count($files) !== 1 || !self::matches_asset(reset($files), $asset))) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
        $storage->delete_area_files($systemid, 'mod_smoothlingua', self::STAGED, $assetid);
        if ($storage->get_area_files($systemid, 'mod_smoothlingua', self::STAGED, $assetid, '', true, 0, 0, 1) !== []) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Убирает собственные данные и сохраняет запись экземпляра для штатного повтора Moodle.
     *
     * @param int $instanceid Идентификатор записи smoothlingua из callback Moodle.
     * @return bool Уборка подтверждена либо экземпляр уже отсутствует.
     */
    public static function delete_instance(int $instanceid): bool {
        $instance = self::load_instance($instanceid);
        if ($instance === false) {
            return true;
        }
        $courseid = (int) $instance->course;
        $cm = self::native_module($instance);
        $cmid = $cm === false ? null : (int) $cm->id;
        if ($cmid === null && $instance->deletioncmid !== null) {
            return self::finish_deleted_module($courseid, (int) $instance->deletioncmid, $instanceid);
        }
        $courselock = self::native_course_lock($courseid, $cmid);
        if ($courselock === false) {
            throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
        }
        try {
            return self::delete_under_course_lock($instance, $cmid);
        } finally {
            $courselock?->release();
        }
    }

    /**
     * Снимает точный пустой экземпляр после исчезновения нативного CM и его контекста.
     *
     * @param int $courseid Курс подтверждённого CM.
     * @param int $cmid Идентификатор исходного нативного CM.
     * @param int $instanceid Идентификатор удерживаемого экземпляра.
     * @return bool Связи сняты либо уже отсутствуют. При живом CM, контексте или занятости возвращает false.
     */
    public static function finish_deleted_module(int $courseid, int $cmid, int $instanceid): bool {
        if (min($courseid, $cmid, $instanceid) < 1) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        if (self::native_records_exist($cmid)) {
            return false;
        }

        $courselock = null;
        if (!deletion_fence::owns_managed_course($courseid) && !deletion_fence::owns_course($courseid, null)) {
            $courselock = deletion_fence::lock_course($courseid, 0, self::FINISH_LOCK_LIFETIME);
        }
        if ($courselock === false) {
            return false;
        }
        try {
            return self::finish_under_course_lock($courseid, $cmid, $instanceid);
        } finally {
            $courselock?->release();
        }
    }

    /**
     * Проверяет предельное число строк до выборки из DML.
     *
     * @param int $rowlimit Предел порции.
     */
    private static function require_limit(int $rowlimit): void {
        if ($rowlimit < 1) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет границы дерева перед удалением принадлежащих набору строк и файлов.
     *
     * @param stdClass $content Набор с его постоянным уроком.
     */
    private static function require_tree_links(stdClass $content): void {
        global $DB;

        $sql = "SELECT 1 FROM {smoothlingua_nodecontent} n
             LEFT JOIN {smoothlingua_node} ownnode ON ownnode.id = n.nodeid
             LEFT JOIN {smoothlingua_page} p ON p.id = n.pageid
             LEFT JOIN {smoothlingua_nodecontent} parent ON parent.id = n.parentid
                 WHERE n.contentid = :contentid
                   AND (ownnode.id IS NULL OR ownnode.lessonid <> :lessonid OR p.id IS NULL OR p.contentid <> n.contentid
                     OR (n.parentid IS NOT NULL AND (parent.id IS NULL OR parent.pageid <> n.pageid
                                                  OR parent.contentid <> n.contentid)))";
        $params = ['contentid' => $content->id, 'lessonid' => $content->lessonid];
        if ($DB->record_exists_sql($sql, $params)) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $sql = "SELECT 1 FROM {smoothlingua_data} d
                  JOIN {smoothlingua_nodecontent} n ON n.id = d.nodecontentid
             LEFT JOIN {smoothlingua_data} parent ON parent.id = d.parentid
                 WHERE n.contentid = :contentid AND d.parentid IS NOT NULL
                   AND (parent.id IS NULL OR parent.nodecontentid <> d.nodecontentid)";
        if ($DB->record_exists_sql($sql, ['contentid' => $content->id])) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $sql = "SELECT 1
                  FROM {smoothlingua_nodecontent} child
             LEFT JOIN {smoothlingua_page} p ON p.id = child.pageid
             LEFT JOIN {smoothlingua_nodecontent} parent ON parent.id = child.parentid
                 WHERE (p.contentid = :pageowner OR parent.contentid = :parentowner) AND child.contentid <> :childowner
                 UNION ALL
                SELECT 1
                  FROM {smoothlingua_data} child
                  JOIN {smoothlingua_data} parent ON parent.id = child.parentid
                  JOIN {smoothlingua_nodecontent} n ON n.id = parent.nodecontentid
                 WHERE n.contentid = :dataowner AND child.nodecontentid <> n.id";
        $params = array_fill_keys(['pageowner', 'parentowner', 'childowner', 'dataowner'], $content->id);
        if ($DB->record_exists_sql($sql, $params)) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * Убирает первую непустую группу зависимостей, затем снимает ссылки на пустой набор.
     *
     * @param stdClass $content Набор, право на удаление которого уже проверено.
     * @param int $rowlimit Максимум удаляемых строк.
     * @param bool $protectreferences Файловые ссылки защищены при уборке импорта.
     * @return bool Удалена сама запись набора.
     */
    private static function discard_tree(stdClass $content, int $rowlimit, bool $protectreferences): bool {
        global $DB;

        $params = ['contentid' => $content->id];
        $nodes = 'FROM {smoothlingua_nodecontent} n';
        $data = "FROM {smoothlingua_data} d JOIN {smoothlingua_nodecontent} n ON n.id = d.nodecontentid";
        $assets = $DB->get_records_sql("SELECT a.id FROM {smoothlingua_asset} a
                                       JOIN {smoothlingua_data} d ON d.id = a.dataid
                                       JOIN {smoothlingua_nodecontent} n ON n.id = d.nodecontentid
                                      WHERE n.contentid = :contentid ORDER BY a.id", $params, 0, $rowlimit);
        if ($assets !== []) {
            self::delete_tree_rows($content, 'smoothlingua_asset', array_keys($assets), 'assetid', $protectreferences);
            return false;
        }
        $groups = [
            'smoothlingua_answerkey' => ["SELECT a.id FROM {smoothlingua_answerkey} a
                                          JOIN {smoothlingua_data} d ON d.id = a.dataid
                                          JOIN {smoothlingua_nodecontent} n ON n.id = d.nodecontentid
                                         WHERE n.contentid = :contentid ORDER BY a.id", null],
            'smoothlingua_data' => ["SELECT d.id $data WHERE n.contentid = :contentid
                                      AND NOT EXISTS (SELECT 1 FROM {smoothlingua_data} child WHERE child.parentid = d.id)
                                 ORDER BY d.nodecontentid DESC, d.sortindex DESC", 'dataid'],
            'smoothlingua_nodecontent' => ["SELECT n.id $nodes WHERE n.contentid = :contentid
                                             AND NOT EXISTS (SELECT 1 FROM {smoothlingua_nodecontent} child
                                                              WHERE child.parentid = n.id)
                                        ORDER BY n.pageid DESC, n.sortindex DESC", 'nodecontentid'],
            'smoothlingua_page' => ['SELECT id FROM {smoothlingua_page} WHERE contentid = :contentid ORDER BY id', null],
        ];
        foreach ($groups as $table => [$sql, $checkpoint]) {
            $rows = $DB->get_records_sql($sql, $params, 0, $rowlimit);
            if ($rows !== []) {
                self::delete_tree_rows($content, $table, array_keys($rows), $checkpoint);
                return false;
            }
            // Цикл или ссылка из чужого дерева оставляет строки без доступного листа.
            if (($table === 'smoothlingua_data' && $DB->record_exists_sql("SELECT 1 $data WHERE n.contentid = :contentid", $params))
                    || ($table === 'smoothlingua_nodecontent'
                        && $DB->record_exists('smoothlingua_nodecontent', $params))) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
        }
        self::delete_tree_rows($content, 'smoothlingua_content', [(int) $content->id]);
        return true;
    }

    /**
     * Обнуляет ссылки перед удалением принадлежащих набору строк.
     *
     * @param stdClass $content Набор с его уроком и исходным планом, если он ещё связан.
     * @param string $table Таблица набора из фиксированной последовательности очистки.
     * @param list<int> $ids Идентификаторы строк ограниченной группы.
     * @param string|null $checkpoint Ссылка контрольной точки, если она существует у этого вида строк.
     * @param bool $protectreferences Файловые ссылки защищены при уборке импорта.
     */
    private static function delete_tree_rows(
        stdClass $content,
        string $table,
        array $ids,
        ?string $checkpoint = null,
        bool $protectreferences = false,
    ): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            if ($checkpoint !== null) {
                self::clear_tree_checkpoint($content, $checkpoint, $ids);
            }
            if ($table === 'smoothlingua_asset') {
                self::discard_asset_files($content, $ids, $protectreferences);
            } else if ($table === 'smoothlingua_page') {
                [$insql, $params] = $DB->get_in_or_equal($ids);
                if ($DB->record_exists_select('smoothlingua_nodecontent', "pageid $insql", $params)) {
                    throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
                }
            } else if ($table === 'smoothlingua_content') {
                self::clear_previous_revision($content);
            }
            $DB->delete_records_list($table, 'id', $ids);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Сохраняет чужую порцию, если она неожиданно указывает в удаляемый набор.
     *
     * @param stdClass $content Набор с его уроком и исходным планом, если он ещё связан.
     * @param string $checkpoint Проверенное имя ссылки из фиксированной последовательности очистки.
     * @param list<int> $ids Удаляемые строки набора.
     */
    private static function clear_tree_checkpoint(stdClass $content, string $checkpoint, array $ids): void {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $selector = "$checkpoint $insql";
        if ($content->importlessonid === null) {
            if ($DB->record_exists_select('smoothlingua_imp_piece', $selector, $params)) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            return;
        }
        $sql = "SELECT 1 FROM {smoothlingua_imp_piece} w
             LEFT JOIN {smoothlingua_imp_lesson} p ON p.id = w.importlessonid AND p.importid = w.importid
                 WHERE w.$selector AND (p.id IS NULL OR p.id <> :planid OR p.lessonid IS NULL OR p.lessonid <> :lessonid)";
        if ($DB->record_exists_sql($sql, $params + ['planid' => $content->importlessonid, 'lessonid' => $content->lessonid])) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $DB->set_field_select('smoothlingua_imp_piece', $checkpoint, null, $selector, $params);
    }

    /**
     * Снимает ссылки на непосредственно предыдущую ревизию только у планов этого урока.
     *
     * @param stdClass $content Удаляемый набор и его постоянный урок.
     */
    private static function clear_previous_revision(stdClass $content): void {
        global $DB;

        $params = ['previouscontentid' => $content->id, 'lessonid' => $content->lessonid];
        if ($DB->record_exists_select(
            'smoothlingua_imp_lesson',
            'previouscontentid = :previouscontentid AND (lessonid IS NULL OR lessonid <> :lessonid)',
            $params,
        )) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $DB->set_field('smoothlingua_imp_lesson', 'previouscontentid', null, $params);
    }

    /**
     * Удаляет только логические файловые ссылки проверенной ревизии.
     *
     * @param stdClass $content Набор с его уроком и исходным планом, если он ещё связан.
     * @param list<int> $ids Подтверждённые ID вложений набора.
     * @param bool $protectreferences Файловые ссылки защищены при уборке импорта.
     */
    private static function discard_asset_files(stdClass $content, array $ids, bool $protectreferences): void {
        $contextid = self::revision_context($content);
        $storage = get_file_storage();
        $systemid = (int) system::instance()->id;
        foreach ($ids as $assetid) {
            if ($protectreferences) {
                self::require_unreferenced_asset_area($systemid, self::STAGED, $assetid);
                if ($contextid !== null) {
                    self::require_unreferenced_asset_area($contextid, self::PERMANENT, $assetid);
                }
            }
            $storage->delete_area_files($systemid, 'mod_smoothlingua', self::STAGED, $assetid);
            if ($contextid !== null) {
                $storage->delete_area_files($contextid, 'mod_smoothlingua', self::PERMANENT, $assetid);
            }
        }
    }

    /**
     * Перед удалением проверяет единственный файл вложения и отсутствие внешних ссылок.
     *
     * @param int $contextid Контекст подтверждённого вложения.
     * @param string $area Проверенная рабочая или постоянная область.
     * @param int $assetid ID вложения.
     */
    private static function require_unreferenced_asset_area(int $contextid, string $area, int $assetid): void {
        $storage = get_file_storage();
        $files = $storage->get_area_files($contextid, 'mod_smoothlingua', $area, $assetid, '', true, 0, 0, 3);
        if (count($files) > 2) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
        foreach ($files as $file) {
            if (!$file->is_directory() && $storage->get_references_count_by_storedfile($file) !== 0) {
                throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
            }
        }
    }

    /**
     * Разрешает существующий контекст через уникальный экземпляр того же урока.
     *
     * @param stdClass $content Набор или вложение со связями lessonid и importlessonid.
     * @return int|null Идентификатор существующего и проверенного контекста.
     */
    private static function revision_context(stdClass $content): ?int {
        global $DB;

        $lesson = $DB->get_record('smoothlingua_lesson', ['id' => $content->lessonid], 'id,courseid,sourcekey');
        $plan = false;
        if ($content->importlessonid !== null) {
            $sql = "SELECT p.id, p.lessonid, p.sourcekey, p.cmid, j.courseid
                      FROM {smoothlingua_imp_lesson} p
                 LEFT JOIN {smoothlingua_import} j ON j.id = p.importid
                     WHERE p.id = :planid";
            $plan = $DB->get_record_sql($sql, ['planid' => $content->importlessonid]);
        }
        $instance = $DB->get_record('smoothlingua', ['lessonid' => $content->lessonid], 'id,course,lessonid');
        if (($content->importlessonid !== null && $plan === false)
                || ($plan !== false && ((int) $plan->lessonid !== (int) $content->lessonid
                    || ($lesson !== false && ($plan->sourcekey !== $lesson->sourcekey
                        || ($plan->courseid !== null && (int) $plan->courseid !== (int) $lesson->courseid)))))
                || ($instance !== false && ($lesson === false || (int) $lesson->courseid !== (int) $instance->course))) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }

        $cm = $instance === false ? false : self::native_module($instance);
        $plannedcmid = $plan === false ? null : $plan->cmid;
        if ($plannedcmid !== null && ($cm === false || (int) $cm->id !== (int) $plannedcmid)
                && self::native_records_exist((int) $plannedcmid)) {
            // Старая ссылка не подтверждает владельца живого CM или контекста.
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return $cm === false || $cm->contextid === null ? null : (int) $cm->contextid;
    }

    /**
     * Находит нативный модуль и существующий контекст, не создавая отсутствующий контекст.
     *
     * @param stdClass $instance Экземпляр smoothlingua с ID и курсом.
     * @return stdClass|false Одна подтверждённая нативная запись либо её отсутствие.
     */
    private static function native_module(stdClass $instance): stdClass|false {
        global $DB;

        $sql = "SELECT cm.id, cm.course, ctx.id AS contextid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
             LEFT JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                 WHERE cm.instance = :instanceid AND m.name = :modname";
        $DB->mark_tables_for_primary('course_modules', 'modules', 'context');
        $cms = $DB->get_records_sql($sql, [
            'contextlevel' => module::LEVEL,
            'instanceid' => $instance->id,
            'modname' => 'smoothlingua',
        ], 0, 2);
        $cm = reset($cms);
        if (count($cms) > 1 || ($cm !== false && (int) $cm->course !== (int) $instance->course)) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return $cm;
    }

    /**
     * Сверяет постоянную копию с опубликованными метаданными, прежде чем удалить системную.
     *
     * @param stdClass $asset Вложение опубликованного набора.
     * @param int|null $contextid Существующий модульный контекст урока.
     */
    private static function require_permanent_file(stdClass $asset, ?int $contextid): void {
        if ($contextid === null || $asset->filesize === null || $asset->contenthash === null) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
        $storage = get_file_storage();
        $files = $storage->get_area_files($contextid, 'mod_smoothlingua', self::PERMANENT, (int) $asset->id, '', false, 0, 0, 2);
        $file = reset($files);
        if (count($files) !== 1 || $file->is_external_file() || $file->get_referencefileid() !== null
                || !self::matches_asset($file, $asset)) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
        $filesystem = $storage->get_file_system();
        if (!$filesystem->is_file_readable_locally_by_storedfile($file)
                && !$filesystem->is_file_readable_remotely_by_storedfile($file)) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Сверяет имя, размер и хеш файла с метаданными вложения.
     *
     * @param \stored_file $file Файл из точной области вложения.
     * @param stdClass $asset Метаданные проверенного вложения.
     * @return bool Файл соответствует записи вложения.
     */
    private static function matches_asset(\stored_file $file, stdClass $asset): bool {
        return (int) $file->get_status() === 0 && $file->get_filepath() === '/' && $file->get_filename() === $asset->filename
            && (int) $file->get_filesize() === (int) $asset->filesize && $file->get_contenthash() === $asset->contenthash;
    }

    /**
     * Проверяет принадлежность и отсутствие экземпляра, деревьев и истории у резервации.
     *
     * @param stdClass $plan План со ссылкой на предполагаемую резервацию.
     * @param stdClass|false $lesson Зарезервированный урок либо отсутствие его записи.
     */
    private static function require_empty_reservation(stdClass $plan, stdClass|false $lesson): void {
        global $DB;

        $params = ['lessonid' => $plan->lessonid];
        if ($plan->expectedversion !== null || $plan->timepublished !== null
                || $DB->record_exists('smoothlingua', $params) || $DB->record_exists('smoothlingua_content', $params)
                || ($plan->cmid !== null && self::native_records_exist((int) $plan->cmid))) {
            throw new moodle_exception('reservationconflict', 'mod_smoothlingua');
        }
        if ($lesson === false) {
            if ($DB->record_exists('smoothlingua_node', $params)) {
                throw new moodle_exception('reservationconflict', 'mod_smoothlingua');
            }
            return;
        }
        $sourceid = text_storage::decode($plan->sourceid);
        $lessonsourceid = text_storage::decode($lesson->sourceid);
        $job = $DB->get_record('smoothlingua_import', ['id' => $plan->importid], 'id,courseid,mode');
        if ($lesson->currentcontentid !== null || $sourceid === null || $lessonsourceid === null
                || $plan->sourcekey !== $lesson->sourcekey || identity::lesson_key($sourceid) !== $lesson->sourcekey
                || identity::fold_lesson_id($sourceid) !== identity::fold_lesson_id($lessonsourceid)
                || $job === false || $job->mode !== 'add' || (int) $job->courseid !== (int) $lesson->courseid
                || $DB->record_exists_select('smoothlingua_imp_lesson', 'lessonid = :lessonid AND id <> :planid', [
                    'lessonid' => $lesson->id, 'planid' => $plan->id,
                ]) || self::has_teaching_records((int) $lesson->id)) {
            throw new moodle_exception('reservationconflict', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет историю и размещение постоянных нод перед освобождением резервации.
     *
     * @param int $lessonid Постоянный ID урока.
     * @return bool Существуют записи, исключающие удаление пустой резервации.
     */
    public static function has_teaching_records(int $lessonid): bool {
        global $DB;

        $nodes = 'SELECT id FROM {smoothlingua_node} WHERE lessonid = :lessonid';
        $params = ['lessonid' => $lessonid];
        $DB->mark_tables_for_primary(
            'smoothlingua_node', 'smoothlingua_attempt', 'smoothlingua_reviewwork', 'smoothlingua_attemptpart',
            'smoothlingua_response', 'smoothlingua_spchat', 'smoothlingua_nodecontent', 'smoothlingua_groupcfg',
            'smoothlingua_meetgoal', 'smoothlingua_player_pref', 'smoothlingua_reviewnotice',
        );
        return $DB->record_exists('smoothlingua_player_pref', $params)
            || $DB->record_exists('smoothlingua_reviewnotice', $params)
            || $DB->record_exists_select('smoothlingua_groupcfg', "nodeid IN ($nodes)", $params)
            || $DB->record_exists_select('smoothlingua_meetgoal', "nodeid IN ($nodes)", $params)
            || $DB->record_exists_select('smoothlingua_attempt', "nodeid IN ($nodes)", $params)
            || $DB->record_exists_select('smoothlingua_reviewwork', "nodeid IN ($nodes)", $params)
            || $DB->record_exists_sql("SELECT 1 FROM {smoothlingua_attemptpart} p
                JOIN {smoothlingua_attempt} a ON a.id = p.attemptid WHERE a.nodeid IN ($nodes)", $params)
            || $DB->record_exists_select('smoothlingua_response', "nodeid IN ($nodes)", $params)
            || $DB->record_exists_select('smoothlingua_spchat', "nodeid IN ($nodes)", $params)
            || $DB->record_exists_select('smoothlingua_nodecontent', "nodeid IN ($nodes)", $params);
    }

    /**
     * Связывает освобождение глобального ключа со снятием ссылки плана.
     *
     * @param stdClass $plan Владеющий план без оставшихся зависимостей.
     */
    private static function release_reservation(stdClass $plan): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $DB->update_record('smoothlingua_imp_lesson', ['id' => $plan->id, 'lessonid' => null, 'cmid' => null]);
            $DB->delete_records('smoothlingua_lesson', ['id' => $plan->lessonid]);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Загружает экземпляр и глобальный ключ для блокировки штатного удаления.
     *
     * @param int $instanceid Идентификатор записи экземпляра.
     * @return stdClass|false Экземпляр и урок либо отсутствие экземпляра.
     */
    private static function load_instance(int $instanceid): stdClass|false {
        global $DB;

        $sql = "SELECT s.id, s.course, s.lessonid, s.deletioncmid, l.sourceid, l.sourcekey, l.currentcontentid
                  FROM {smoothlingua} s
             LEFT JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = s.course
                 WHERE s.id = :id";
        $DB->mark_tables_for_primary('smoothlingua', 'smoothlingua_lesson');
        $instance = $DB->get_record_sql($sql, ['id' => $instanceid]);
        if ($instance === false) {
            return false;
        }
        $sourceid = text_storage::decode($instance->sourceid);
        if ($sourceid === null || identity::lesson_key($sourceid) !== $instance->sourcekey) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $instance->sourceid = $sourceid;
        return $instance;
    }

    /**
     * Получает собственную блокировку курса или использует уже удерживаемую.
     *
     * Для экземпляра без CM подходит действующая блокировка управляемой порции этого курса.
     *
     * @param int $courseid Идентификатор курса.
     * @param int|null $cmid Идентификатор фактического CM, если он ещё существует.
     * @return lock|false|null Собственная блокировка, занятость или уже удерживаемая блокировка.
     */
    private static function native_course_lock(int $courseid, ?int $cmid): lock|false|null {
        if (($cmid !== null && deletion_fence::owns_course($courseid, $cmid))
                || deletion_fence::owns_course($courseid, null)
                || ($cmid === null && deletion_fence::owns_managed_course($courseid))) {
            return null;
        }
        return deletion_fence::lock_course($courseid, 0, self::NATIVE_LOCK_LIFETIME);
    }

    /**
     * Перечитывает владельца под блокировкой урока перед первой мутацией.
     *
     * @param stdClass $instance Связь экземпляра, прочитанная перед получением блокировок.
     * @param int|null $cmid Фактический CM, на котором определили блокировку курса.
     * @return bool Уборка подтверждена либо запись уже отсутствует.
     */
    private static function delete_under_course_lock(stdClass $instance, ?int $cmid): bool {
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $key = identity::lesson_lock_key((int) $instance->course, $instance->sourcekey);
        $lessonlock = $factory->get_lock($key, 0, self::NATIVE_LOCK_LIFETIME);
        if ($lessonlock === false) {
            throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
        }
        try {
            $fresh = self::load_instance((int) $instance->id);
            if ($fresh === false) {
                return true;
            }
            self::require_same_instance($instance, $fresh);
            self::remove_with_assignment_locks($fresh, $cmid);
            return true;
        } finally {
            $lessonlock->release();
        }
    }

    /**
     * Удерживает действующие назначения до завершения удаления под блокировками курса и урока.
     *
     * @param stdClass $instance Повторно прочитанный экземпляр урока.
     * @param int|null $cmid Нативный элемент, на котором определили блокировку курса.
     */
    private static function remove_with_assignment_locks(stdClass $instance, ?int $cmid): void {
        global $DB;

        $cursor = 0;
        $locks = [];
        try {
            do {
                $DB->mark_tables_for_primary('smoothlingua_grpassign');
                $ids = reconcile::active_ids_for_lesson(
                    (int) $instance->course,
                    (int) $instance->lessonid,
                    $cursor,
                    self::MODULE_BATCH,
                );
                foreach ($ids as $id) {
                    $lock = cycle::lock_assignment($id, self::NATIVE_LOCK_LIFETIME);
                    if ($lock === false) {
                        throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
                    }
                    $locks[] = $lock;
                    $cursor = $id;
                }
            } while (count($ids) === self::MODULE_BATCH);
            self::remove_instance_data($instance, $cmid);
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * Отличает неизменный экземпляр от подмены его связи во время получения блокировки.
     *
     * @param stdClass $instance Первичное чтение владельца.
     * @param stdClass $fresh Чтение после получения блокировки.
     */
    private static function require_same_instance(stdClass $instance, stdClass $fresh): void {
        if ((int) $fresh->course !== (int) $instance->course || (int) $fresh->lessonid !== (int) $instance->lessonid
                || $fresh->sourcekey !== $instance->sourcekey || $fresh->sourceid !== $instance->sourceid) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * Подтверждает нативное отсутствие без создания отсутствующего контекста.
     *
     * @param int $cmid Исходный нативный CM.
     * @return bool Существует CM либо его модульный контекст.
     */
    private static function native_records_exist(int $cmid): bool {
        global $DB;

        $DB->mark_tables_for_primary('course_modules');
        if ($DB->record_exists('course_modules', ['id' => $cmid])) {
            return true;
        }
        $DB->mark_tables_for_primary('context');
        return $DB->record_exists('context', ['contextlevel' => module::LEVEL, 'instanceid' => $cmid]);
    }

    /**
     * Проверяет, что точный признак имеет одного держателя в данном курсе.
     *
     * @param int $courseid Курс исходного CM.
     * @param int $cmid Идентификатор исходного CM.
     * @param int $instanceid Ожидаемый держатель признака.
     */
    private static function require_unique_marker(int $courseid, int $cmid, int $instanceid): void {
        global $DB;

        $DB->mark_tables_for_primary('smoothlingua');
        if ($DB->record_exists_select('smoothlingua', 'course = :courseid AND deletioncmid = :cmid AND id <> :instanceid', [
            'courseid' => $courseid, 'cmid' => $cmid, 'instanceid' => $instanceid,
        ])) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет результат уже подтверждённой транзакции удаления.
     *
     * @param stdClass $instance Удерживаемый экземпляр с прочитанным указателем урока.
     */
    private static function require_empty_carrier(stdClass $instance): void {
        global $DB;

        $lesson = ['lessonid' => $instance->lessonid];
        $DB->mark_tables_for_primary('smoothlingua_player_pref', 'smoothlingua_reviewnotice');
        if ($instance->currentcontentid !== null || $DB->record_exists('smoothlingua_content', $lesson)
                || $DB->record_exists('smoothlingua_node', $lesson)
                || $DB->record_exists('smoothlingua_player_pref', $lesson)
                || $DB->record_exists('smoothlingua_reviewnotice', $lesson)
                || ($instance->deletioncmid !== null
                    && $DB->record_exists('smoothlingua_reviewwork', ['cmid' => $instance->deletioncmid]))) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * В одной транзакции убирает содержимое и подтверждает очистку живого CM.
     *
     * @param stdClass $instance Связь экземпляра и урока под блокировками.
     * @param int|null $cmid Нативный элемент, на котором определили блокировку курса.
     */
    private static function remove_instance_data(stdClass $instance, ?int $cmid): void {
        global $DB;

        $courseid = (int) $instance->course;
        $lessonid = (int) $instance->lessonid;
        $tasklocks = [];
        $transaction = $DB->start_delegated_transaction();
        try {
            $fresh = self::load_instance((int) $instance->id);
            if ($fresh === false) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            self::require_same_instance($instance, $fresh);
            $instance = $fresh;
            $cm = self::native_module($instance);
            self::require_deletion_target($instance, $cm, $cmid);
            $keepreservation = self::require_plan_links($instance, $cmid);
            if ($instance->deletioncmid === null) {
                self::require_speaking_scope($lessonid);
                self::cancel_review_source_tasks($lessonid, $cmid, $tasklocks);
                $context = $cmid === null ? false : module::instance($cmid, IGNORE_MISSING);
                $auditcontext = $context ?: \core\context\course::instance($courseid, IGNORE_MISSING);
                $course = $DB->get_record('course', ['id' => $courseid], 'id,deletioninprogress');
                $reason = $course === false || !empty($course->deletioninprogress) ? 'course_deleted' : 'lesson_deleted';
                review_erasure::module_fenced($courseid, $cmid, $lessonid, $auditcontext, null, $reason);
                erasure::module_fenced($courseid, $cmid, $lessonid, 'source_deleted');
                $DB->delete_records('smoothlingua_player_pref', ['lessonid' => $lessonid]);
                $DB->set_field('smoothlingua_lesson', 'currentcontentid', null, ['id' => $lessonid]);
                self::discard_lesson_trees($lessonid);
                self::discard_history($lessonid);
            } else {
                self::require_empty_carrier($instance);
            }
            if ($cm === false) {
                self::release_instance($instance, $keepreservation);
            } else {
                self::retain_instance($instance, $cm);
            }
            $transaction->allow_commit();
        } catch (Throwable $exception) {
            if (!$transaction->is_disposed()) {
                $transaction->rollback($exception);
            }
            throw $exception;
        } finally {
            foreach (array_reverse($tasklocks) as $tasklock) {
                $tasklock->release();
            }
        }
        if ($cmid !== null) {
            modinfo::purge_course_module_cache($courseid, $cmid);
            rebuild_course_cache($courseid, true);
        }
    }

    /**
     * Снимает ожидающие задачи удаляемых учебных источников до удаления их строк.
     *
     * @param int $lessonid Подтверждённый урок под блокировкой.
     * @param int|null $cmid Точный нативный CM, если он ещё существует.
     * @param list<lock> $tasklocks Блокировки Moodle, удерживаемые до исхода транзакции.
     */
    private static function cancel_review_source_tasks(int $lessonid, ?int $cmid, array &$tasklocks): void {
        global $DB;

        $DB->mark_tables_for_primary(
            'task_adhoc', 'smoothlingua_attempt', 'smoothlingua_node', 'smoothlingua_groupcfg', 'smoothlingua_grpassign',
        );
        $afterid = 0;
        do {
            $tasks = $DB->get_records_select(
                'task_adhoc',
                'classname = :classname AND component = :component AND id > :afterid',
                ['classname' => '\\' . process_review_source::class, 'component' => 'mod_smoothlingua', 'afterid' => $afterid],
                'id ASC',
                'id,customdata',
                0,
                self::MODULE_BATCH,
            );
            foreach ($tasks as $record) {
                $afterid = (int) $record->id;
                $data = json_decode((string) $record->customdata, true);
                if (is_array($data) && self::owns_review_source($data, $lessonid, $cmid)) {
                    self::cancel_review_source_task($afterid, $lessonid, $cmid, $tasklocks);
                }
            }
        } while (count($tasks) === self::MODULE_BATCH);
    }

    /**
     * Подтверждает предметный ключ задачи по её попытке или точному назначению CM.
     *
     * @param array $data Параметры кандидата из Task API.
     * @param int $lessonid Подтверждённый урок.
     * @param int|null $cmid Точный нативный CM.
     * @return bool Источник подлежит удалению в этой транзакции.
     */
    private static function owns_review_source(array $data, int $lessonid, ?int $cmid): bool {
        global $DB;

        if (count($data) === 1 && is_int($data['attemptid'] ?? null) && $data['attemptid'] > 0) {
            return $DB->record_exists_sql(
                'SELECT 1 FROM {smoothlingua_attempt} a
                   JOIN {smoothlingua_node} n ON n.id = a.nodeid
                  WHERE a.id = :source AND n.lessonid = :lessonid',
                ['source' => $data['attemptid'], 'lessonid' => $lessonid],
            );
        }
        if ($cmid === null || count($data) !== 2 || ($data['cmid'] ?? null) !== $cmid
                || !is_int($data['assignmentid'] ?? null) || $data['assignmentid'] < 1) {
            return false;
        }
        return $DB->record_exists_sql(
            'SELECT 1 FROM {smoothlingua_grpassign} a
               JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
               JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
              WHERE a.id = :source AND n.lessonid = :lessonid',
            ['source' => $data['assignmentid'], 'lessonid' => $lessonid],
        );
    }

    /**
     * Снимает только задачу, которую исполнитель Moodle ещё не удерживает.
     *
     * @param int $taskid ID проверенного кандидата.
     * @param int $lessonid Подтверждённый урок.
     * @param int|null $cmid Точный нативный CM.
     * @param list<lock> $tasklocks Блокировки до исхода транзакции.
     */
    private static function cancel_review_source_task(int $taskid, int $lessonid, ?int $cmid, array &$tasklocks): void {
        try {
            $task = manager::get_adhoc_task($taskid);
        } catch (moodle_exception $exception) {
            if ($exception->errorcode === 'invalidtaskid') {
                return;
            }
            throw $exception;
        }
        if ($task === null) {
            // Уже удерживаемый исполнитель сам проверяет существование источника и завершает устаревшую работу.
            return;
        }
        $tasklocks[] = $task->get_lock();
        if ($task instanceof process_review_source && $task->get_component() === 'mod_smoothlingua'
                && self::owns_review_source((array) $task->get_custom_data(), $lessonid, $cmid)) {
            manager::delete_adhoc_task($taskid);
        }
    }

    /**
     * Подтверждает нативного владельца и снимок в транзакции удаления.
     *
     * @param stdClass $instance Перечитанная связь экземпляра и урока.
     * @param stdClass|false $cm Перечитанный нативный элемент или его отсутствие.
     * @param int|null $cmid Элемент, на котором определили блокировку курса.
     */
    private static function require_deletion_target(stdClass $instance, stdClass|false $cm, ?int $cmid): void {
        global $DB;

        $freshcmid = $cm === false ? null : (int) $cm->id;
        if ($freshcmid !== $cmid || ($instance->deletioncmid !== null && (int) $instance->deletioncmid !== $cmid)) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        $contentid = $instance->currentcontentid === null ? null : (int) $instance->currentcontentid;
        if ($cmid !== null) {
            $courseid = (int) $instance->course;
            self::require_unique_marker($courseid, $cmid, (int) $instance->id);
            deletion_fence::require_current_revision($courseid, $cmid, (int) $instance->id, $instance->sourcekey, $contentid);
        } else if ($contentid !== null && !$DB->record_exists('smoothlingua_content', [
            'id' => $contentid, 'lessonid' => $instance->lessonid, 'status' => 'published',
        ])) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * Убирает собственные ссылки Moodle File API и оставляет ровно тот же нативный экземпляр.
     *
     * @param stdClass $instance Экземпляр очищаемого урока.
     * @param stdClass $cm Подтверждённая нативная запись с существующим контекстом, если он найден.
     */
    private static function retain_instance(stdClass $instance, stdClass $cm): void {
        global $DB;

        if ($cm->contextid !== null) {
            $contextid = (int) $cm->contextid;
            $storage = get_file_storage();
            $storage->delete_area_files($contextid, 'mod_smoothlingua', 'intro', 0);
            $storage->delete_area_files($contextid, 'mod_smoothlingua', self::PERMANENT);
            $storage->delete_area_files($contextid, 'mod_smoothlingua', 'attemptasset');
        }
        $DB->update_record('smoothlingua', [
            'id' => $instance->id,
            'name' => get_string('pluginname', 'mod_smoothlingua'),
            'intro' => null,
            'deletioncmid' => $cm->id,
        ]);
    }

    /**
     * Повторно разрешает владельца удаления после входа под блокировкой курса.
     *
     * @param int $courseid Курс подтверждённого CM.
     * @param int $cmid Идентификатор исходного CM.
     * @param int $instanceid Идентификатор удерживаемого экземпляра.
     * @return bool Экземпляр снят или отсутствует, либо нужно повторить попытку позже.
     */
    private static function finish_under_course_lock(int $courseid, int $cmid, int $instanceid): bool {
        if (self::native_records_exist($cmid)) {
            return false;
        }
        self::require_unique_marker($courseid, $cmid, $instanceid);
        $instance = self::load_instance($instanceid);
        if ($instance === false) {
            return true;
        }
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $key = identity::lesson_lock_key($courseid, $instance->sourcekey);
        $lessonlock = $factory->get_lock($key, 0, self::FINISH_LOCK_LIFETIME);
        if ($lessonlock === false) {
            return false;
        }
        try {
            return self::finish_under_lesson_lock($courseid, $cmid, $instance);
        } finally {
            $lessonlock->release();
        }
    }

    /**
     * Атомарно снимает экземпляр после последней проверки прежнего нативного владельца.
     *
     * @param int $courseid Курс подтверждённого CM.
     * @param int $cmid Идентификатор исходного CM.
     * @param stdClass $instance Экземпляр, для которого взяли блокировку урока.
     * @return bool Экземпляр снят либо отсутствует. При найденной нативной записи возвращает false.
     */
    private static function finish_under_lesson_lock(int $courseid, int $cmid, stdClass $instance): bool {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            if (self::native_records_exist($cmid)) {
                $transaction->allow_commit();
                return false;
            }
            $fresh = self::load_instance((int) $instance->id);
            if ($fresh === false) {
                $transaction->allow_commit();
                return true;
            }
            self::require_same_instance($instance, $fresh);
            if ((int) $fresh->course !== $courseid || (int) $fresh->deletioncmid !== $cmid
                    || self::native_module($fresh) !== false) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            self::require_unique_marker($courseid, $cmid, (int) $fresh->id);
            self::require_empty_carrier($fresh);
            $keepreservation = self::require_plan_links($fresh, $cmid);
            self::release_instance($fresh, $keepreservation);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
        return true;
    }

    /**
     * Проверяет все затрагиваемые ссылки и распознаёт точную резервацию скрытого добавления.
     *
     * @param stdClass $instance Подтверждённый экземпляр урока.
     * @param int|null $cmid Точный CM или null для экземпляра без обратной Core-связи.
     * @return bool Пустой урок нужно сохранить для последующей уборки его плана.
     */
    private static function require_plan_links(stdClass $instance, ?int $cmid): bool {
        global $DB;

        $params = ['lessonid' => $instance->lessonid];
        $selector = 'p.lessonid = :lessonid';
        if ($cmid !== null) {
            $selector .= ' OR p.cmid = :cmid';
            $params['cmid'] = $cmid;
        }
        $sql = "SELECT p.id, p.lessonid, p.cmid, p.sourceid, p.sourcekey, p.createdcm, p.expectedversion, p.timepublished,
                       i.id AS jobid, i.courseid, i.mode, c.lessonid AS previouslessonid
                  FROM {smoothlingua_imp_lesson} p
             LEFT JOIN {smoothlingua_import} i ON i.id = p.importid
             LEFT JOIN {smoothlingua_content} c ON c.id = p.previouscontentid
                 WHERE $selector";
        $plans = $DB->get_recordset_sql($sql, $params);
        $count = 0;
        $keepreservation = false;
        try {
            foreach ($plans as $plan) {
                self::require_plan_owner($plan, $instance, $cmid);
                $count++;
                if ($instance->currentcontentid === null && $plan->mode === 'add'
                        && (int) $plan->courseid === (int) $instance->course
                        && (int) $plan->createdcm === 1 && $plan->expectedversion === null && $plan->timepublished === null
                        && ($cmid === null || (int) $plan->cmid === $cmid)) {
                    $keepreservation = true;
                }
            }
        } finally {
            $plans->close();
        }
        if ($keepreservation && $count !== 1) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return $keepreservation;
    }

    /**
     * Проверяет родительский курс и прежнюю нативную ссылку каждого затрагиваемого плана.
     *
     * @param stdClass $plan План со связанным заданием.
     * @param stdClass $instance Проверенный владелец урока.
     * @param int|null $cmid Точный CM, если он известен.
     */
    private static function require_plan_owner(stdClass $plan, stdClass $instance, ?int $cmid): void {
        $sourceid = text_storage::decode($plan->sourceid);
        if ((int) $plan->lessonid !== (int) $instance->lessonid || $plan->jobid === null || $sourceid === null
                || $plan->sourcekey !== $instance->sourcekey
                || identity::fold_lesson_id($sourceid) !== identity::fold_lesson_id($instance->sourceid)
                || ($plan->previouslessonid !== null && (int) $plan->previouslessonid !== (int) $instance->lessonid)
                || (int) $plan->courseid !== (int) $instance->course) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        if ($plan->cmid === null) {
            return;
        }
        $plannedcmid = (int) $plan->cmid;
        if ($cmid === null ? self::native_records_exist($plannedcmid) : $plannedcmid !== $cmid) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * Снимает доказанные ссылки экземпляра и при необходимости сохраняет резервацию добавления.
     *
     * @param stdClass $instance Экземпляр без учебных данных и живого нативного CM.
     * @param bool $keepreservation План добавления ещё освобождает пустую резервацию сам.
     */
    private static function release_instance(stdClass $instance, bool $keepreservation): void {
        global $DB;

        $lesson = ['lessonid' => $instance->lessonid];
        $DB->set_field('smoothlingua_imp_lesson', 'cmid', null, $lesson);
        $DB->set_field('smoothlingua_imp_lesson', 'previouscontentid', null, $lesson);
        $DB->delete_records('smoothlingua', ['id' => $instance->id]);
        if (!$keepreservation) {
            $DB->set_field('smoothlingua_imp_lesson', 'lessonid', null, $lesson);
            $DB->delete_records('smoothlingua_lesson', ['id' => $instance->lessonid]);
        }
    }

    /**
     * Удаляет все ревизии удаляемого урока, включая ранее действовавшую.
     *
     * @param int $lessonid Постоянный ID урока с уже снятым текущим указателем.
     */
    private static function discard_lesson_trees(int $lessonid): void {
        global $DB;

        $selector = ['lessonid' => $lessonid];
        while ($rows = $DB->get_records('smoothlingua_content', $selector, 'id', 'id,lessonid,importlessonid', 0, 1)) {
            $content = reset($rows);
            if ($DB->record_exists('smoothlingua_lesson', ['currentcontentid' => $content->id])) {
                throw new moodle_exception('activecontentcleanup', 'mod_smoothlingua');
            }
            self::require_tree_links($content);
            self::discard_tree($content, self::MODULE_BATCH, protectreferences: false);
        }
    }

    /**
     * Удаляет историю попыток и режимы speaking до удаления постоянных нод.
     *
     * @param int $lessonid Постоянный ID урока, удаляемого вместе с экземпляром.
     */
    private static function discard_history(int $lessonid): void {
        global $DB;

        $nodes = 'SELECT id FROM {smoothlingua_node} WHERE lessonid = :lessonid';
        $attempts = "SELECT id FROM {smoothlingua_attempt} WHERE nodeid IN ($nodes)";
        $responsenodes = 'SELECT id FROM {smoothlingua_node} WHERE lessonid = :responselessonid';
        $responses = "SELECT id FROM {smoothlingua_response} WHERE attemptid IN ($attempts)
                       UNION
                      SELECT id FROM {smoothlingua_response} WHERE nodeid IN ($responsenodes)";
        $params = ['lessonid' => $lessonid];
        $responseparams = $params + ['responselessonid' => $lessonid];
        // Каждая ветвь ограничивает поиск своим ключом, сохраняя проверку обеих сторон ответа.
        $responsejoins = 'FROM {smoothlingua_response} r
                     LEFT JOIN {smoothlingua_attempt} a ON a.id = r.attemptid
                     LEFT JOIN {smoothlingua_node} an ON an.id = a.nodeid
                     LEFT JOIN {smoothlingua_node} rn ON rn.id = r.nodeid';
        $brokenlink = 'an.id IS NULL OR rn.id IS NULL OR an.lessonid <> rn.lessonid';
        $foreignresponses = "SELECT 1 $responsejoins WHERE an.lessonid = :lessonid AND ($brokenlink)
                             UNION ALL
                             SELECT 1 $responsejoins WHERE rn.lessonid = :responselessonid AND ($brokenlink)";
        if ($DB->record_exists_select('smoothlingua_nodecontent', "nodeid IN ($nodes)", $params)
                || $DB->record_exists_sql($foreignresponses, $responseparams)) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        self::discard_speaking_chats($lessonid);
        $courseid = (int) $DB->get_field('smoothlingua_lesson', 'courseid', ['id' => $lessonid], MUST_EXIST);
        peer_rules::delete_lesson($courseid, $lessonid);
        reconcile::discard_lesson($lessonid);
        $DB->delete_records_subquery('smoothlingua_responsevalue', 'responseid', 'id', $responses, $responseparams);
        $DB->delete_records_subquery('smoothlingua_response', 'id', 'id', $responses, $responseparams);
        $DB->delete_records_subquery('smoothlingua_attempt', 'nodeid', 'id', $nodes, $params);
        $DB->delete_records_subquery('smoothlingua_speaking', 'nodeid', 'id', $nodes, $params);
        $DB->delete_records('smoothlingua_node', $params);
    }

    /**
     * Отбрасывает операцию удаления при несогласованных ссылках из урока или на его данные.
     *
     * @param int $lessonid Постоянный урок под ограждением удаления и блокировкой урока.
     */
    public static function require_speaking_scope(int $lessonid): void {
        global $DB;

        $owners = "SELECT 1
                     FROM {smoothlingua_spchat} c
                LEFT JOIN {smoothlingua_node} n ON n.id = c.nodeid
                LEFT JOIN {smoothlingua_grpassign} a ON a.id = c.ownerid AND c.ownertype = 'joint'
                LEFT JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                LEFT JOIN {smoothlingua_node} an ON an.id = cfg.nodeid
                LEFT JOIN {smoothlingua_spmsg} m ON m.id = c.publishedthroughid
                LEFT JOIN {smoothlingua_spchat} mc ON mc.id = m.chatid
                LEFT JOIN {smoothlingua_node} mn ON mn.id = mc.nodeid
                    WHERE (n.lessonid = :lessonid OR an.lessonid = :ownerlessonid OR mn.lessonid = :messagelessonid)
                      AND (c.ownertype NOT IN ('individual', 'joint')
                           OR (c.ownertype = 'joint' AND (n.id IS NULL OR an.id IS NULL OR n.lessonid <> an.lessonid))
                           OR (c.ownertype = 'individual' AND EXISTS (
                               SELECT 1 FROM {smoothlingua_spmsg} im
                                WHERE im.chatid = c.id AND (im.userid IS NULL OR im.userid <> c.ownerid)
                           ))
                           OR (c.publishedthroughid IS NOT NULL
                               AND (c.ownertype <> 'joint' OR m.id IS NULL OR m.chatid <> c.id)))";
        if ($DB->record_exists_sql($owners, [
            'lessonid' => $lessonid,
            'ownerlessonid' => $lessonid,
            'messagelessonid' => $lessonid,
        ])) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        self::require_speaking_work_scope($lessonid);
        self::require_speaking_delivery_scope($lessonid);
    }

    /**
     * Сверяет попытки, принадлежность доказательства и обе стороны ссылок на границы.
     *
     * @param int $lessonid Постоянный урок.
     */
    private static function require_speaking_work_scope(int $lessonid): void {
        global $DB;

        $sql = "SELECT 1
                  FROM {smoothlingua_spwork} w
             LEFT JOIN {smoothlingua_attempt} a ON a.id = w.attemptid
             LEFT JOIN {smoothlingua_grpwork} gw ON gw.attemptid = a.id
             LEFT JOIN {smoothlingua_node} an ON an.id = a.nodeid
             LEFT JOIN {smoothlingua_spchat} c ON c.id = w.chatid
             LEFT JOIN {smoothlingua_node} cn ON cn.id = c.nodeid
             LEFT JOIN {smoothlingua_spmsg} proof ON proof.id = w.proofmessageid
                 WHERE (an.lessonid = :attemptlesson OR cn.lessonid = :chatlesson)
                   AND (an.id IS NULL OR cn.id IS NULL OR a.nodeid <> c.nodeid
                        OR (c.ownertype = 'individual' AND (gw.id IS NOT NULL OR a.userid <> c.ownerid))
                        OR (c.ownertype = 'joint' AND (gw.id IS NULL OR gw.assignmentid <> c.ownerid))
                        OR (w.proofmessageid IS NOT NULL AND (proof.id IS NULL OR proof.userid IS NULL
                            OR proof.userid <> a.userid OR proof.kind NOT IN ('text', 'voice')
                            OR (gw.id IS NULL AND proof.passno IS NOT NULL)
                            OR (gw.id IS NOT NULL AND (proof.passno IS NULL OR proof.passno <> gw.passno)))))";
        if ($DB->record_exists_sql($sql, ['attemptlesson' => $lessonid, 'chatlesson' => $lessonid])) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        foreach (['aftermessageid', 'proofmessageid', 'throughmessageid'] as $field) {
            self::require_speaking_boundary_scope($lessonid, $field);
        }
    }

    /**
     * Сверяет принадлежность сообщения, на которое ссылаются запись или другой чат.
     *
     * @param int $lessonid Постоянный урок.
     * @param string $field Столбец границы из фиксированного списка вызывающего метода.
     */
    private static function require_speaking_boundary_scope(int $lessonid, string $field): void {
        global $DB;

        $sql = "SELECT 1
                  FROM {smoothlingua_spwork} w
             LEFT JOIN {smoothlingua_spchat} wc ON wc.id = w.chatid
             LEFT JOIN {smoothlingua_node} wn ON wn.id = wc.nodeid
             LEFT JOIN {smoothlingua_spmsg} m ON m.id = w.$field
             LEFT JOIN {smoothlingua_spchat} mc ON mc.id = m.chatid
             LEFT JOIN {smoothlingua_node} mn ON mn.id = mc.nodeid
                 WHERE (wn.lessonid = :worklesson OR mn.lessonid = :messagelesson)
                   AND w.$field IS NOT NULL AND (m.id IS NULL OR m.chatid <> w.chatid)";
        if ($DB->record_exists_sql($sql, ['worklesson' => $lessonid, 'messagelesson' => $lessonid])) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * Подтверждает связь квитанций с точным модулем и участником совместного чата.
     *
     * @param int $lessonid Постоянный урок.
     */
    private static function require_speaking_delivery_scope(int $lessonid): void {
        global $DB;

        $sql = "SELECT 1
                  FROM {smoothlingua_spnotify} d
             LEFT JOIN {smoothlingua_spmsg} m ON m.id = d.messageid
             LEFT JOIN {smoothlingua_spchat} c ON c.id = m.chatid
             LEFT JOIN {smoothlingua_node} n ON n.id = c.nodeid
             LEFT JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
             LEFT JOIN {course_modules} cm ON cm.id = d.cmid
             LEFT JOIN {modules} mo ON mo.id = cm.module AND mo.name = :modname
             LEFT JOIN {smoothlingua} s ON s.id = cm.instance AND s.course = cm.course AND mo.id IS NOT NULL
                 WHERE (n.lessonid = :chatlesson OR s.lessonid = :deliverylesson)
                   AND (n.id IS NULL OR l.id IS NULL OR s.id IS NULL OR s.lessonid <> n.lessonid OR s.course <> l.courseid
                        OR c.ownertype <> 'joint' OR m.userid IS NULL OR m.userid = d.recipientid
                        OR NOT EXISTS (SELECT 1 FROM {smoothlingua_grprole} r
                                        WHERE r.assignmentid = c.ownerid AND r.userid = d.recipientid))";
        if ($DB->record_exists_sql($sql, ['chatlesson' => $lessonid, 'deliverylesson' => $lessonid, 'modname' => 'smoothlingua'])) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
    }

    /**
     * Удаляет граф чатов всего урока или только личные чаты указанных владельцев.
     *
     * @param int $lessonid Урок с проверенными связями. Вызывающая сторона удерживает блокировки и транзакцию.
     * @param list<int>|null $userids Владельцы удаляемых личных чатов или NULL для всех чатов урока.
     */
    public static function discard_speaking_chats(int $lessonid, ?array $userids = null): void {
        global $DB;

        $selector = 'nodeid IN (SELECT id FROM {smoothlingua_node} WHERE lessonid = :lessonid)';
        $params = ['lessonid' => $lessonid];
        if ($userids !== null) {
            [$owners, $ids] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'chatuser');
            $selector .= " AND ownertype = :individual AND ownerid $owners";
            $params += $ids + ['individual' => 'individual'];
        }
        $chats = "SELECT id FROM {smoothlingua_spchat} WHERE $selector";
        $messages = "SELECT id FROM {smoothlingua_spmsg} WHERE chatid IN ($chats)";
        $DB->delete_records_subquery('smoothlingua_spnotify', 'messageid', 'id', $messages, $params);
        $DB->delete_records_subquery('smoothlingua_spvoice', 'messageid', 'id', $messages, $params);
        $DB->delete_records_subquery('smoothlingua_spwork', 'chatid', 'id', $chats, $params);
        $DB->set_field_select('smoothlingua_spchat', 'publishedthroughid', null, $selector, $params);
        $DB->delete_records_subquery('smoothlingua_spmsg', 'chatid', 'id', $chats, $params);
        $DB->delete_records_select('smoothlingua_spchat', $selector, $params);
    }
}
