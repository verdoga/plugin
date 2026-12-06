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
use core\lock\lock_config;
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
        return self::discard_tree($content, $rowlimit);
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
        $storage->delete_area_files($systemid, 'mod_smoothlingua', self::STAGED, $assetid);
    }

    /**
     * Обслуживает callback Moodle, пока нативный CM и его контекст ещё существуют.
     *
     * @param int $instanceid Идентификатор записи smoothlingua из callback Moodle.
     * @return bool Экземпляр отсутствует или удалён.
     */
    public static function delete_instance(int $instanceid): bool {
        $instance = self::load_instance($instanceid);
        if ($instance === false) {
            return true;
        }
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lock = $factory->get_lock('lesson:' . $instance->sourcekey, 0, 15);
        if ($lock === false) {
            throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
        }
        try {
            $fresh = self::load_instance($instanceid);
            if ($fresh === false) {
                return true;
            }
            if ((int) $fresh->lessonid !== (int) $instance->lessonid || $fresh->sourcekey !== $instance->sourcekey) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
            self::remove_instance($fresh, self::native_module($fresh));
            return true;
        } finally {
            $lock->release();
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
     * Убирает первую непустую группу зависимостей, затем снимает ссылки на пустой набор.
     *
     * @param stdClass $content Набор, право на удаление которого уже проверено.
     * @param int $rowlimit Максимум удаляемых строк.
     * @return bool Удалена сама запись набора.
     */
    private static function discard_tree(stdClass $content, int $rowlimit): bool {
        global $DB;

        $params = ['contentid' => $content->id];
        $nodes = 'FROM {smoothlingua_nodecontent} n';
        $data = "FROM {smoothlingua_data} d JOIN {smoothlingua_nodecontent} n ON n.id = d.nodecontentid";
        $assets = $DB->get_records_sql("SELECT a.id FROM {smoothlingua_asset} a
                                       JOIN {smoothlingua_data} d ON d.id = a.dataid
                                       JOIN {smoothlingua_nodecontent} n ON n.id = d.nodecontentid
                                      WHERE n.contentid = :contentid ORDER BY a.id", $params, 0, $rowlimit);
        if ($assets !== []) {
            $contextid = self::revision_context($content);
            $storage = get_file_storage();
            $systemid = (int) system::instance()->id;
            foreach (array_keys($assets) as $assetid) {
                $storage->delete_area_files($systemid, 'mod_smoothlingua', self::STAGED, $assetid);
                if ($contextid !== null) {
                    $storage->delete_area_files($contextid, 'mod_smoothlingua', self::PERMANENT, $assetid);
                }
            }
            self::delete_tree_rows('smoothlingua_asset', array_keys($assets), 'assetid');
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
                self::delete_tree_rows($table, array_keys($rows), $checkpoint);
                return false;
            }
            // Цикл или ссылка из чужого дерева оставляет строки без доступного листа.
            if (($table === 'smoothlingua_data' && $DB->record_exists_sql("SELECT 1 $data WHERE n.contentid = :contentid", $params))
                    || ($table === 'smoothlingua_nodecontent'
                        && $DB->record_exists('smoothlingua_nodecontent', $params))) {
                throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
            }
        }
        self::delete_tree_rows('smoothlingua_content', [(int) $content->id]);
        return true;
    }

    /**
     * Обнуляет ссылки перед удалением принадлежащих набору строк.
     *
     * @param string $table Таблица набора из фиксированной последовательности очистки.
     * @param list<int> $ids Идентификаторы строк ограниченной группы.
     * @param string|null $checkpoint Ссылка контрольной точки, если она существует у этого вида строк.
     */
    private static function delete_tree_rows(string $table, array $ids, ?string $checkpoint = null): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            if ($checkpoint !== null) {
                [$insql, $params] = $DB->get_in_or_equal($ids);
                $DB->set_field_select('smoothlingua_imp_piece', $checkpoint, null, "$checkpoint $insql", $params);
            }
            if ($table === 'smoothlingua_content') {
                $DB->set_field('smoothlingua_imp_lesson', 'previouscontentid', null, ['previouscontentid' => reset($ids)]);
            }
            $DB->delete_records_list($table, 'id', $ids);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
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
        $plan = $DB->get_record('smoothlingua_imp_lesson', ['id' => $content->importlessonid], 'id,lessonid,sourcekey,cmid');
        $instance = $DB->get_record('smoothlingua', ['lessonid' => $content->lessonid], 'id,course,lessonid');
        if (($plan !== false && ((int) $plan->lessonid !== (int) $content->lessonid
                || ($lesson !== false && $plan->sourcekey !== $lesson->sourcekey)))
                || ($instance !== false && ($lesson === false || (int) $lesson->courseid !== (int) $instance->course))) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }

        $cm = $instance === false ? false : self::native_module($instance);
        $plannedcmid = $plan === false ? null : $plan->cmid;
        if ($plannedcmid !== null && ($cm === false || (int) $cm->id !== (int) $plannedcmid)
                && $DB->record_exists('context', ['contextlevel' => module::LEVEL, 'instanceid' => $plannedcmid])) {
            // При живом контексте старой ссылки недостаточно для подтверждения файлового владельца.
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

        $sql = "SELECT cm.id, cm.course, cm.visible, ctx.id AS contextid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
             LEFT JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                 WHERE cm.instance = :instanceid AND m.name = :modname";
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
                || (int) $file->get_status() !== 0 || $file->get_filepath() !== '/' || $file->get_filename() !== $asset->filename
                || (int) $file->get_filesize() !== (int) $asset->filesize || $file->get_contenthash() !== $asset->contenthash) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
        $filesystem = $storage->get_file_system();
        if (!$filesystem->is_file_readable_locally_by_storedfile($file)
                && !$filesystem->is_file_readable_remotely_by_storedfile($file)) {
            throw new moodle_exception('assetmismatch', 'mod_smoothlingua');
        }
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
                || ($plan->cmid !== null && ($DB->record_exists('course_modules', ['id' => $plan->cmid])
                    || $DB->record_exists('context', ['contextlevel' => module::LEVEL, 'instanceid' => $plan->cmid])))) {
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
                || ($job !== false && (($job->courseid !== null && (int) $job->courseid !== (int) $lesson->courseid)
                    || ($job->mode !== null && $job->mode !== 'add')))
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
    private static function has_teaching_records(int $lessonid): bool {
        global $DB;

        $nodes = 'SELECT id FROM {smoothlingua_node} WHERE lessonid = :lessonid';
        $params = ['lessonid' => $lessonid];
        return $DB->record_exists_select('smoothlingua_attempt', "nodeid IN ($nodes)", $params)
            || $DB->record_exists_select('smoothlingua_response', "nodeid IN ($nodes)", $params)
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

        $sql = "SELECT s.id, s.course, s.lessonid, l.sourcekey, l.currentcontentid
                  FROM {smoothlingua} s
             LEFT JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = s.course
                 WHERE s.id = :id";
        $instance = $DB->get_record_sql($sql, ['id' => $instanceid]);
        if ($instance !== false && $instance->sourcekey === null) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
        }
        return $instance;
    }

    /**
     * Сохраняет пустую резервацию для B или удаляет учебные данные по штатному lifecycle.
     *
     * @param stdClass $instance Экземпляр под блокировкой урока.
     * @param stdClass|false $cm Подтверждённый нативный модуль либо его отсутствие.
     */
    private static function remove_instance(stdClass $instance, stdClass|false $cm): void {
        global $DB;

        $lessonid = (int) $instance->lessonid;
        $keepreservation = self::is_cleanup_placeholder($instance, $cm);
        $transaction = $DB->start_delegated_transaction();
        try {
            if (!$keepreservation) {
                $lesson = ['id' => $lessonid];
                $DB->set_field('smoothlingua_lesson', 'currentcontentid', null, $lesson);
                self::discard_lesson_trees($lessonid);
                self::discard_history($lessonid);
            }
            $DB->set_field('smoothlingua_imp_lesson', 'cmid', null, ['lessonid' => $lessonid]);
            if ($cm !== false) {
                $DB->set_field('smoothlingua_imp_lesson', 'cmid', null, ['cmid' => $cm->id]);
            }
            if (!$keepreservation) {
                $DB->set_field('smoothlingua_imp_lesson', 'lessonid', null, ['lessonid' => $lessonid]);
            }
            $DB->delete_records('smoothlingua', ['id' => $instance->id]);
            if (!$keepreservation) {
                $DB->delete_records('smoothlingua_lesson', ['id' => $lessonid]);
            }
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Распознаёт пустой скрытый CM на стадии очистки прекращённого добавления.
     *
     * @param stdClass $instance Экземпляр под блокировкой урока.
     * @param stdClass|false $cm Подтверждённая нативная запись.
     * @return bool Резервацию должен освобождать следующий шаг B.
     */
    private static function is_cleanup_placeholder(stdClass $instance, stdClass|false $cm): bool {
        global $DB;

        if ($cm === false || (int) $cm->visible !== 0 || $instance->currentcontentid !== null) {
            return false;
        }
        $lessonid = (int) $instance->lessonid;
        $sql = "SELECT p.id
                  FROM {smoothlingua_imp_lesson} p
                  JOIN {smoothlingua_import} i ON i.id = p.importid
                 WHERE p.lessonid = :lessonid AND p.sourcekey = :sourcekey AND (p.cmid = :cmid OR p.cmid IS NULL)
                   AND p.createdcm = 1 AND p.expectedversion IS NULL AND p.timepublished IS NULL
                   AND i.courseid = :courseid AND i.mode = 'add' AND i.phase = 'cleaning' AND i.terminaltarget = 'failed'
                   AND NOT EXISTS (SELECT 1 FROM {smoothlingua_imp_lesson} other
                                    WHERE other.lessonid = p.lessonid AND other.id <> p.id)";
        return $DB->record_exists_sql($sql, [
            'lessonid' => $lessonid, 'sourcekey' => $instance->sourcekey, 'cmid' => $cm->id, 'courseid' => $instance->course,
        ]) && !$DB->record_exists('smoothlingua_content', ['lessonid' => $lessonid]) && !self::has_teaching_records($lessonid);
    }

    /**
     * Удаляет все ревизии удаляемого урока, включая ранее действовавшую.
     *
     * @param int $lessonid Постоянный ID урока с уже снятым текущим указателем.
     */
    private static function discard_lesson_trees(int $lessonid): void {
        global $DB;

        $selector = ['lessonid' => $lessonid];
        while ($rows = $DB->get_records('smoothlingua_content', $selector, 'id', 'id', 0, 1)) {
            $contentid = (int) array_key_first($rows);
            do {
                $done = self::discard_content($contentid, self::MODULE_BATCH);
            } while (!$done);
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
        $responses = "SELECT id FROM {smoothlingua_response} WHERE attemptid IN ($attempts) OR nodeid IN ($responsenodes)";
        $params = ['lessonid' => $lessonid];
        $responseparams = $params + ['responselessonid' => $lessonid];
        $DB->delete_records_subquery('smoothlingua_responsevalue', 'responseid', 'id', $responses, $responseparams);
        $DB->delete_records_subquery('smoothlingua_response', 'id', 'id', $responses, $responseparams);
        $DB->delete_records_subquery('smoothlingua_attempt', 'nodeid', 'id', $nodes, $params);
        $DB->delete_records_subquery('smoothlingua_speaking', 'nodeid', 'id', $nodes, $params);
        $DB->delete_records('smoothlingua_node', $params);
    }
}
