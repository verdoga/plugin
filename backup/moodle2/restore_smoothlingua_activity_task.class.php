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

use core\lock\lock;
use core\lock\lock_config;
use mod_smoothlingua\local\backup\restore_hold;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\identity;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/restore_smoothlingua_stepslib.php');

/**
 * Восстанавливает один урок через штатный план Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_smoothlingua_activity_task extends restore_activity_task {
    /** @var int Позиция штатного шага графа в плане Moodle. */
    private int $structureindex;

    /** @var array Подтверждённая опись для основного шага текущей активности. */
    private array $manifest = [];
    /** @var \core\progress\none|null Прогресс отдельного предварительного шага. */
    private ?\core\progress\none $prepareprogress = null;

    /**
     * Использует общие настройки Moodle для включения активности и истории.
     */
    protected function define_my_settings() {
    }

    /**
     * Добавляет восстановление графа после штатного шага module_info.
     */
    protected function define_my_steps() {
        $this->structureindex = count($this->steps);
        $this->add_step(new restore_smoothlingua_activity_structure_step('smoothlingua_structure', 'smoothlingua.xml'));
    }

    /**
     * Проверяет архив и держит блокировки курса и глобального ключа до завершения активности.
     */
    public function execute() {
        global $DB;

        if (!$this->get_setting_value('included')) {
            parent::execute();
            return;
        }
        if (!$this->get_setting_value('activities')) {
            return;
        }
        if (!$this->built || $this->executed) {
            parent::execute();
            return;
        }

        $DB->transactions_forbidden();
        $courseid = (int) $this->get_courseid();
        $courselock = null;
        $lessonlock = null;
        $copy = null;
        $structure = $this->steps[$this->structureindex];
        try {
            $copy = $this->copy_archive();
            $userinfo = (bool) ($this->get_setting_value('users') && $this->get_setting_value('userinfo'));
            $voices = (new restore_smoothlingua_archive_guard($userinfo))->inspect($copy);
            $filename = basename($copy);
            $checkedstructure = new restore_smoothlingua_activity_structure_step($structure->get_name(), $filename);
            $checkedstructure->set_task($this);
            $this->steps[$this->structureindex] = $checkedstructure;
            $courselock = deletion_fence::lock_course($courseid, 30, DAYSECS);
            if ($courselock === false) {
                throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
            }
            $DB->mark_tables_for_primary('course', 'smoothlingua_lesson');
            $course = $DB->get_record('course', ['id' => $courseid], 'id, deletioninprogress');
            if ($course === false || !empty($course->deletioninprogress)) {
                throw new restore_controller_exception('restore_not_executable_course_to_be_deleted');
            }
            $manifest = $this->prepare_archive($filename, $voices);
            $lessonlock = $this->lock_lesson($courseid, $manifest['sourcekey']);
            if ($DB->record_exists('smoothlingua_lesson', ['courseid' => $courseid, 'sourcekey' => $manifest['sourcekey']])) {
                throw new moodle_exception('restoreidentityconflict', 'mod_smoothlingua');
            }
            $this->restore_prepared_activity($manifest);
        } catch (Throwable $failure) {
            $this->finish_failed_restore();
            throw $failure;
        } finally {
            if ($lessonlock !== null) {
                $this->release_lock($lessonlock);
            }
            if ($courselock instanceof lock) {
                $this->release_lock($courselock);
            }
            $this->steps[$this->structureindex] = $structure;
            if ($copy !== null && !@unlink($copy)) {
                error_log('mod_smoothlingua: unable to remove the checked restore XML.');
            }
        }
    }

    /**
     * Возвращает основному шагу опись, проверенную до создания CM.
     *
     * @return array Исходные идентификаторы, данные урока и опись файлов с режимом Restore.
     */
    public function get_manifest(): array {
        if ($this->manifest === []) {
            throw new coding_exception('SmoothLingua restore manifest is unavailable.');
        }
        return $this->manifest;
    }

    /**
     * Изолирует прогресс предварительной проверки, вес которой не входит в план Moodle.
     *
     * @return \core\progress\base Отчётчик прогресса текущего шага.
     */
    public function get_progress() {
        return $this->prepareprogress ?? parent::get_progress();
    }

    /**
     * Передаёт intro штатному декодеру.
     *
     * @return restore_decode_content[] Поля с закодированными ссылками Moodle.
     */
    public static function define_decode_contents() {
        return [new restore_decode_content('smoothlingua', ['intro'], 'smoothlingua')];
    }

    /**
     * Декодирует ссылки на элемент и на список элементов курса.
     *
     * @return restore_decode_rule[] Штатные правила сопоставления ссылок.
     */
    public static function define_decode_rules() {
        return [
            new restore_decode_rule('SMOOTHLINGUAVIEWBYID', '/mod/smoothlingua/view.php?id=$1', 'course_module'),
            new restore_decode_rule('SMOOTHLINGUAINDEX', '/mod/smoothlingua/index.php?id=$1', 'course'),
        ];
    }

    /**
     * Оставляет восстановление события просмотра нативному LogStore.
     *
     * @return restore_log_rule[] Правила устаревшего журнала.
     */
    public static function define_restore_log_rules() {
        return [];
    }

    /**
     * Фиксирует отказ текущего синхронного Restore после закрытия транзакции активности.
     */
    private function finish_failed_restore(): void {
        global $DB;

        if ($DB->is_transaction_started() || !restore_controller::is_executing()) {
            return;
        }
        try {
            $restoreid = $this->get_restoreid();
            $controller = restore_controller::load_controller($restoreid);
            if (!$controller instanceof restore_controller) {
                return;
            }
            try {
                // За отложенное восстановление отвечает штатная задача Moodle.
                if ($controller->get_operation() === backup::OPERATION_RESTORE
                        && $controller->get_status() === backup::STATUS_EXECUTING
                        && $controller->get_execution() === backup::EXECUTION_INMEDIATE
                        && $controller->get_restoreid() === $restoreid
                        && $controller->get_courseid() === $this->get_courseid()
                        && $controller->get_mode() === $this->plan->get_mode()
                        && $controller->get_target() === $this->get_target()
                        && $controller->get_userid() === $this->get_userid()
                        && $controller->get_tempdir() === $this->get_tempdir()) {
                    $controller->set_status(backup::STATUS_FINISHED_ERR);
                }
            } finally {
                $controller->destroy();
            }
        } catch (Throwable) {
            error_log('mod_smoothlingua: unable to record the failed restore status.');
        }
    }

    /**
     * Создаёт эксклюзивную рабочую копию внутри проверенного каталога активности.
     *
     * @return string Путь неизменяемого входа для обоих штатных шагов.
     */
    private function copy_archive(): string {
        $directory = restore_smoothlingua_prepare_structure_step::archive_directory($this);
        $source = restore_smoothlingua_prepare_structure_step::xml_file($directory, 'smoothlingua.xml');
        $path = $directory . '/.smoothlingua-checked-' . bin2hex(random_bytes(16)) . '.xml';
        $input = @fopen($source, 'rb');
        if ($input === false) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        try {
            $copy = @fopen($path, 'x+b');
            if ($copy === false) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            try {
                try {
                    if (!@chmod($path, 0600) || stream_copy_to_stream($input, $copy) === false || !fflush($copy)) {
                        throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
                    }
                } finally {
                    fclose($copy);
                }
            } catch (Throwable $failure) {
                @unlink($path);
                throw $failure;
            }
        } finally {
            fclose($input);
        }
        return $path;
    }

    /**
     * Явно выполняет отдельный шаг без добавления его в список штатных шагов.
     *
     * @param string $filename Имя приватной копии XML.
     * @param array<int,array> $voices Проверенная голосовая опись.
     * @return array Проверенная структура исходной активности.
     */
    private function prepare_archive(string $filename, array $voices): array {
        $step = new restore_smoothlingua_prepare_structure_step('smoothlingua_prepare', $filename);
        $step->set_task($this);
        $step->set_voices($voices);
        $this->prepareprogress = new \core\progress\none();
        try {
            $step->execute();
        } finally {
            $this->prepareprogress = null;
        }
        $manifest = $step->get_manifest();
        if (identity::lesson_key($manifest['sourceid']) !== $manifest['sourcekey']) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $manifest;
    }

    /**
     * Берёт ресурс урока в целевом курсе, который используют импорт и удаление.
     *
     * @param int $courseid Целевой курс Restore.
     * @param string $sourcekey Подтверждённый ключ исходного ID.
     * @return lock Собственная блокировка Restore.
     */
    private function lock_lesson(int $courseid, string $sourcekey): lock {
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lessonlock = $factory->get_lock(identity::lesson_lock_key($courseid, $sourcekey), 30, DAYSECS);
        if ($lessonlock === false) {
            throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
        }
        return $lessonlock;
    }

    /**
     * Выбирает штатную ветвь файлов и удерживает временные ссылки за пределами activity DML.
     *
     * @param array $manifest Подтверждённая структура исходной активности.
     */
    private function restore_prepared_activity(array $manifest): void {
        global $DB;

        $include = $this->get_info()->include_files ?? null;
        if (!in_array($include, [0, 1, '0', '1'], true)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $manifest['include_files'] = (bool) $include;
        $manifest['restore_aliases'] = $manifest['include_files'] || $this->can_restore_aliases_without_payload();
        $blobs = $manifest['blobs'];
        if (!$manifest['include_files'] && $blobs !== []) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }

        $hold = null;
        $this->manifest = $manifest;
        try {
            if ($blobs !== []) {
                $snapshots = $this->validate_payload($blobs);
                $DB->transactions_forbidden();
                $hold = restore_hold::open();
                $this->pin_payload($hold, $blobs, $snapshots);
            }
            $this->restore_activity($hold);
        } finally {
            $this->manifest = [];
            if ($hold !== null) {
                $this->release_hold($hold);
            }
        }
    }

    /**
     * Допускает нативную очередь ссылок по режиму, выбранному серверным входом Restore.
     *
     * @return bool Можно передать aliases штатной очереди.
     */
    private function can_restore_aliases_without_payload(): bool {
        // Для другого сайта Core сопоставляет только источники из текущего восстановления.
        if (!$this->is_samesite()) {
            return true;
        }
        $mode = $this->plan->get_mode();
        if ($mode === backup::MODE_IMPORT || $mode === backup::MODE_COPY) {
            return true;
        }
        if ($mode !== backup::MODE_AUTOMATED && $mode !== backup::MODE_SAMESITE) {
            return false;
        }
        $admin = get_admin();
        if (empty($admin->id) || (int) $this->get_userid() !== (int) $admin->id) {
            return false;
        }
        if ($mode === backup::MODE_SAMESITE) {
            return defined('CLI_SCRIPT') && CLI_SCRIPT;
        }
        $type = $this->get_info()->type;
        $target = $this->get_target();
        return ($type === backup::TYPE_1ACTIVITY && $target === backup::TARGET_EXISTING_ADDING)
            || ($type === backup::TYPE_1COURSE && $target === backup::TARGET_NEW_COURSE);
    }

    /**
     * Проверяет каждый обязательный blob до создания первой временной ссылки.
     *
     * @param array<string,array{hash:string,size:int,path:string}> $blobs Обязательные файлы архива.
     * @return array<string,array> Идентичность каждого проверенного файла.
     */
    private function validate_payload(array $blobs): array {
        global $CFG;

        $temp = realpath($CFG->backuptempdir);
        $dirname = $this->get_tempdir();
        $base = rtrim($this->get_basepath(), '/');
        $root = realpath($base);
        if ($temp === false || $root === false || $root !== $temp . '/' . $dirname || is_link($base)) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
        $snapshots = [];
        $totalsize = 0;
        foreach ($blobs as $hash => $blob) {
            if ($hash !== $blob['hash'] || preg_match('/\A[a-f0-9]{40}\z/', $hash) !== 1
                    || $blob['size'] < 0 || $blob['size'] > PHP_INT_MAX - $totalsize
                    || $blob['path'] !== $root . '/files/' . backup_file_manager::get_backup_content_file_location($hash)) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
            $stat = $this->payload_stat($blob['path'], $blob['size']);
            if (@file_storage::hash_from_path($blob['path']) !== $hash
                    || $stat !== $this->payload_stat($blob['path'], $blob['size'])) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
            $snapshots[$hash] = $stat;
            $totalsize += $blob['size'];
        }
        return $snapshots;
    }

    /**
     * Подтверждает обычный файл и его каталоги в собственном дереве Restore.
     *
     * @param string $path Канонический путь из layout Moodle.
     * @param int $size Ожидаемый размер файла.
     * @return array Поля lstat, сохраняющие идентичность при чтении.
     */
    private function payload_stat(string $path, int $size): array {
        clearstatcache(true);
        foreach ([dirname($path, 3), dirname($path, 2), dirname($path)] as $directory) {
            $stat = @lstat($directory);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0040000) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
        }
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1
                || $stat['size'] !== $size || realpath($path) !== $path || !is_readable($path)) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
        return array_intersect_key($stat, array_flip(['dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime']));
    }

    /**
     * Повторно сверяет источник при регистрации каждой ссылки в File API.
     *
     * @param restore_hold $hold Владелец ссылок текущей операции.
     * @param array<string,array{hash:string,size:int,path:string}> $blobs Проверенные файлы архива.
     * @param array<string,array> $snapshots Идентичность перед первым pin.
     */
    private function pin_payload(restore_hold $hold, array $blobs, array $snapshots): void {
        foreach ($blobs as $hash => $blob) {
            if ($this->payload_stat($blob['path'], $blob['size']) !== $snapshots[$hash]) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
            $hold->pin($blob['path'], $hash, $blob['size']);
            if ($this->payload_stat($blob['path'], $blob['size']) !== $snapshots[$hash]) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
        }
    }

    /**
     * Применяет целиком штатную задачу активности под одной транзакцией Moodle.
     *
     * @param restore_hold|null $hold Временные ссылки на обязательные payload.
     */
    private function restore_activity(?restore_hold $hold): void {
        global $DB;

        $DB->transactions_forbidden();
        $transaction = $DB->start_delegated_transaction();
        try {
            parent::execute();
            $this->require_publication();
            $hold?->check_lease();
            $transaction->allow_commit();
        } catch (Throwable $failure) {
            if ($this->rollback_activity($transaction, $failure) && $failure instanceof dml_write_exception
                    && $this->has_identity_conflict()) {
                throw new moodle_exception('restoreidentityconflict', 'mod_smoothlingua');
            }
            throw $failure;
        }
    }

    /**
     * Повторно проверяет владельца в целевом курсе после сбоя записи и отката.
     *
     * @return bool Есть отдельная подтверждённая запись с тем же ключом урока.
     */
    private function has_identity_conflict(): bool {
        global $DB;

        try {
            $DB->mark_tables_for_primary('smoothlingua_lesson');
            return $DB->record_exists('smoothlingua_lesson', [
                'courseid' => (int) $this->get_courseid(),
                'sourcekey' => $this->manifest['sourcekey'],
            ]);
        } catch (dml_exception) {
            // Перепроверка конфликта не заменяет исходный сбой записи.
            return false;
        }
    }

    /**
     * Сбрасывает кэши только после закрытия реально откатившейся транзакции.
     *
     * @param moodle_transaction $transaction Собственная транзакция активности.
     * @param Throwable $failure Первоначальный сбой штатной задачи.
     * @return bool Транзакция активности действительно закрыта откатом.
     */
    private function rollback_activity(moodle_transaction $transaction, Throwable $failure): bool {
        global $DB;

        if ($transaction->is_disposed()) {
            return false;
        }
        try {
            $transaction->rollback($failure);
        } catch (Throwable $rollbackfailure) {
            if ($rollbackfailure !== $failure) {
                error_log('mod_smoothlingua: unable to roll back the restore transaction.');
            }
        }
        if ($DB->is_transaction_started()) {
            return false;
        }
        restore_dbops::reset_backup_ids_cached();
        context_helper::reset_caches();
        if ((int) $this->get_moduleid() > 0) {
            try {
                rebuild_course_cache((int) $this->get_courseid(), true);
            } catch (Throwable) {
                error_log('mod_smoothlingua: unable to invalidate course cache after restore rollback.');
            }
        }
        return true;
    }

    /**
     * Закрывает временные ссылки после завершения собственной транзакции.
     *
     * @param restore_hold $hold Владелец ссылок текущей операции.
     */
    private function release_hold(restore_hold $hold): void {
        global $DB;

        $warning = 'mod_smoothlingua: unable to release temporary restore files.';
        if ($DB->is_transaction_started()) {
            // Ссылки остаются для восстановления после завершения внешней обработки исключения Moodle.
            error_log($warning);
            return;
        }
        try {
            $hold->release();
        } catch (Throwable) {
            try {
                $this->log($warning, backup::LOG_WARNING);
            } catch (Throwable) {
                error_log($warning);
            }
        }
    }

    /**
     * Освобождает свою блокировку, сохраняя исход ошибки или commit.
     *
     * @param lock $handle Собственная блокировка Restore.
     */
    private function release_lock(lock $handle): void {
        try {
            if ($handle->release()) {
                return;
            }
        } catch (Throwable) {
            // Сбой backend освобождения не меняет подтверждённый результат.
        }
        error_log('mod_smoothlingua: unable to release a restore lock.');
    }

    /**
     * Подтверждает опубликованный граф по новым ID из штатных сопоставлений.
     */
    private function require_publication(): void {
        global $DB;

        $ids = $this->publication_ids();
        $published = $DB->get_record_sql(
            "SELECT l.id, l.sourceid, l.sourcekey
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
               JOIN {course_sections} cs ON cs.id = cm.section AND cs.course = cm.course
               JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
               JOIN {smoothlingua} s ON s.id = cm.instance AND s.course = cm.course
               JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = cm.course
               JOIN {smoothlingua_content} c ON c.id = l.currentcontentid AND c.lessonid = l.id
              WHERE cm.id = :cmid AND cm.course = :courseid AND ctx.id = :contextid
                AND s.id = :instanceid AND l.id = :lessonid AND c.id = :contentid
                AND cm.deletioninprogress = 0 AND s.deletioncmid IS NULL AND c.importlessonid IS NULL
                AND m.name = :modulename AND c.status = :status",
            $ids + [
                'courseid' => (int) $this->get_courseid(),
                'contextlevel' => CONTEXT_MODULE,
                'modulename' => 'smoothlingua',
                'status' => 'published',
            ],
        );
        if ($published === false || $published->sourceid !== $this->manifest['sourceid']
                || $published->sourcekey !== $this->manifest['sourcekey']) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
    }

    /**
     * Сверяет маппинги с нативными указателями текущей задачи.
     *
     * @return array{cmid:int,contextid:int,instanceid:int,lessonid:int,contentid:int} Целевые ID.
     */
    private function publication_ids(): array {
        $restoreid = $this->get_restoreid();
        $manifest = $this->manifest;
        $mappings = [
            'cmid' => ['course_module', $manifest['oldcmid'], (int) $this->get_moduleid()],
            'contextid' => ['context', $manifest['oldcontextid'], (int) $this->get_contextid()],
            'instanceid' => ['smoothlingua', $manifest['oldinstanceid'], (int) $this->get_activityid()],
            'lessonid' => ['smoothlingua_lesson', $manifest['lessonid'], null],
            'contentid' => ['smoothlingua_content', $manifest['contentid'], null],
        ];
        $ids = [];
        foreach ($mappings as $key => [$name, $oldid, $taskid]) {
            $mapping = restore_dbops::get_backup_ids_record($restoreid, $name, $oldid);
            $targetid = (int) ($mapping->newitemid ?? 0);
            if ($targetid <= 0 || ($taskid !== null && $targetid !== $taskid)) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $ids[$key] = $targetid;
        }
        return $ids;
    }
}
