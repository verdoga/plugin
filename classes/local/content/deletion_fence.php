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

use core\exception\moodle_exception;
use core\lock\lock;
use core\lock\lock_config;
use core\lock\lock_factory;
use core\shutdown_manager;
use core_courseformat\formatactions;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\review_archive;
use stdClass;
use stored_file;
use tool_recyclebin\category_bin;
use tool_recyclebin\course_bin;
use UnexpectedValueException;
use WeakMap;

/**
 * Удерживает блокировку курса между штатным началом удаления и подтверждением его исхода.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @phpstan-type ModuleIdentity array{cmid:int, instanceid:int, moduleid:int, sectionid:int, lessonid:int,
 *     sourcekey:string, contentid:?int, state:'published'|'pending_add'|'delete_retry', planid:?int}
 * @phpstan-type NativeScope array{lock:lock, expires:int, external:bool, categoryid:int, module:?ModuleIdentity,
 *     archive:bool, omitted:array<int,true>, backupid:?string,
 *     stamps:array<int,array{target:ModuleIdentity, digest:?string, historyincluded:bool}>}
 * @phpstan-type FileTuple array{fileid:int, cmid:int, instanceid:int, contextid:int, component:string, filearea:string,
 *     itemid:int, filepath:string, filename:string, kind:string, userid:?int, contenthash:string, filesize:int,
 *     mimetype:?string, source:?string, author:?string, license:?string, sortorder:int, status:int, timecreated:int,
 *     timemodified:int, repositorytype:?string, repositoryid:?int, reference:?string}
 * @phpstan-type ArchiveSource array{courseid:int, cmid:int, instanceid:int, contextid:int, name:string, intro:?string,
 *     introformat:int, files:list<FileTuple>, historyincluded:bool, reviewepoch:int, reviewdigest:?string}
 */
final class deletion_fence {
    /** @var int Срок удержания для нативного удаления и его резервного копирования. */
    private const int NATIVE_LIFETIME = 86400;

    /** @var int Максимальный срок короткой проверки урока или управляемой порции. */
    private const int SHORT_LIFETIME = 15;

    /** @var lock_factory|null Общая фабрика обычных и нативных операций курса. */
    private static ?lock_factory $factory = null;

    /** @var WeakMap<lock, int>|null Обычные блокировки, которыми владеют вызывающие стороны. */
    private static ?WeakMap $ordinary = null;

    /** @var array<int, NativeScope> Нативные попытки, привязанные к блокировке и плану резервного копирования. */
    private static array $native = [];

    /** @var array<int, array{lock:lock, expires:int}> Активные управляемые порции. */
    private static array $managed = [];

    /** @var int|null Курс ровно одного выполняемого вызова штатной постановки. */
    private static ?int $recommendedcourse = null;

    /** @var bool Регистрация аварийного освобождения для этого процесса. */
    private static bool $shutdownregistered = false;

    /**
     * Берёт собственную блокировку для Backup, Restore, импорта или уборки.
     *
     * @param int $courseid Идентификатор ресурса курса, в том числе уже удалённого.
     * @param int $timeout Ожидание Moodle Lock API в секундах.
     * @param int $maxlifetime Максимальный срок удержания в секундах.
     * @return lock|false Блокировка вызывающей стороны или признак занятости.
     */
    public static function lock_course(int $courseid, int $timeout, int $maxlifetime): lock|false {
        $handle = self::take_course($courseid, $timeout, $maxlifetime);
        if ($handle !== false) {
            self::$ordinary ??= new WeakMap();
            self::$ordinary[$handle] = $courseid;
        }
        return $handle;
    }

    /**
     * Открывает охват штатного удаления курса до вызова корзины категории.
     *
     * @param stdClass $course Запись курса, прочитанная Moodle до получения блокировки.
     */
    public static function begin_course(stdClass $course): void {
        self::begin_native((int) $course->id, $course, null);
    }

    /**
     * Открывает охват штатного удаления точного экземпляра SmoothLingua.
     *
     * @param stdClass $cm Запись элемента, которую передал штатный обработчик Moodle.
     */
    public static function begin_module(stdClass $cm): void {
        global $DB;

        $moduleid = $DB->get_field('modules', 'id', ['name' => 'smoothlingua']);
        if ($moduleid === false || (int) $cm->module !== (int) $moduleid) {
            return;
        }
        self::begin_native((int) $cm->course, null, $cm);
    }

    /**
     * Берёт короткую блокировку курса для подтверждённой рабочей порции импорта.
     *
     * @param int $courseid Курс управляемой порции.
     */
    public static function begin_managed_course(int $courseid): void {
        $started = hrtime(true);
        $handle = self::take_course($courseid, 0, self::SHORT_LIFETIME);
        if ($handle === false) {
            self::defer();
        }
        self::$managed[$courseid] = ['lock' => $handle, 'expires' => self::expires($started, self::SHORT_LIFETIME)];
    }

    /**
     * Проверяет известное владение управляемой порции для завершения её собственного элемента.
     *
     * @param int $courseid Курс вызывающей порции.
     * @return bool Блокировка управляемой порции ещё действует.
     */
    public static function owns_managed_course(int $courseid): bool {
        return isset(self::$managed[$courseid]) && hrtime(true) < self::$managed[$courseid]['expires'];
    }

    /**
     * Освобождает управляемую блокировку после исхода транзакции порции.
     *
     * @param int $courseid Курс вызывающей порции.
     */
    public static function end_managed_course(int $courseid): void {
        global $DB;

        if (!isset(self::$managed[$courseid]) || $DB->is_transaction_started() || self::$recommendedcourse === $courseid) {
            return;
        }
        self::$managed[$courseid]['lock']->release();
        unset(self::$managed[$courseid]);
    }

    /**
     * Запрашивает штатное фоновое удаление скрытого элемента неуспешного добавления.
     *
     * @param int $courseid Курс управляемой порции, под её блокировкой.
     * @param int $cmid Элемент, для которого порция подтвердила владение и право убрать резерв.
     */
    public static function request_stage_module_deletion(int $courseid, int $cmid): void {
        global $DB;

        if (!self::owns_managed_course($courseid) || self::$recommendedcourse !== null || !$DB->is_transaction_started()) {
            self::defer();
        }
        $course = $DB->get_record('course', ['id' => $courseid]);
        $target = self::read_target($courseid, $cmid);
        if ($course === false || $target === false || self::managed_stage_owner($target) === false) {
            self::defer();
        }
        self::$recommendedcourse = $courseid;
        try {
            formatactions::cm($course)->delete($cmid, true);
        } finally {
            self::$recommendedcourse = null;
        }
        if (!self::owns_managed_course($courseid)) {
            self::defer();
        }
    }

    /**
     * Возвращает рекомендацию для текущего штатного вызова постановки.
     *
     * @return bool Идёт управляемый запрос на фоновое удаление.
     */
    public static function recommends_stage_module_deletion(): bool {
        return self::$recommendedcourse !== null && self::owns_managed_course(self::$recommendedcourse);
    }

    /**
     * Читает положение и состояние точного источника для нативной задачи Backup.
     *
     * В фазе исполнения Backup перечитывает идентичность под блокировками курса и урока.
     *
     * @internal
     * @param int $courseid Исходный курс задачи.
     * @param int $cmid Целевой элемент задачи.
     * @return ModuleIdentity|null Идентичность допустимой цели или отсутствие доказуемого состояния.
     */
    public static function get_archive_identity(int $courseid, int $cmid): ?array {
        $target = self::read_target($courseid, $cmid);
        return $target === false ? null : self::module_identity($target);
    }

    /**
     * Подтверждает нативный охват той же цели в текущем поколении.
     *
     * @param int $courseid Исходный курс.
     * @param int|null $cmid Точный корневой CM или null для удаления курса целиком.
     * @return bool Вызывающий может использовать нативное удержание для этой цели.
     */
    public static function owns_course(int $courseid, ?int $cmid): bool {
        global $DB;

        $scope = self::$native[$courseid] ?? null;
        if ($scope === null || ($scope['module']['cmid'] ?? null) !== $cmid || !self::active_native($scope)) {
            return false;
        }
        $DB->mark_tables_for_primary('course');
        if (!$DB->record_exists('course', ['id' => $courseid, 'category' => $scope['categoryid']])) {
            return false;
        }
        if ($cmid === null) {
            return true;
        }
        return self::get_archive_identity($courseid, $cmid) === $scope['module'];
    }

    /**
     * Привязывает автоматический план к нативной попытке до чтения снимка.
     *
     * @param int $courseid Исходный курс.
     * @param int|null $scopecmid Точный корневой CM или null для архива курса целиком.
     * @param string $backupid Идентификатор плана, полученный из штатной задачи Backup.
     * @return bool План принадлежит текущему поколению подходящего охвата.
     */
    public static function claim_archive(int $courseid, ?int $scopecmid, string $backupid): bool {
        if ($backupid === '' || !self::owns_course($courseid, $scopecmid)) {
            return false;
        }
        self::$native[$courseid]['backupid'] ??= $backupid;
        return self::$native[$courseid]['backupid'] === $backupid;
    }

    /**
     * Подтверждает исходный снимок после успешного выполнения нативной задачи активности.
     *
     * @param int $courseid Исходный курс.
     * @param int|null $scopecmid Корневой CM одиночного плана или null для плана курса.
     * @param int $cmid Элемент курса, фактически обработанный задачей.
     * @param int|null $contentid ID публикации или null для доказанного служебного снимка.
     * @param ArchiveSource|null $source Точные исходные поля и аннотированные файловые записи задачи Backup.
     */
    public static function record_archived_revision(
        int $courseid,
        ?int $scopecmid,
        int $cmid,
        ?int $contentid,
        ?array $source = null,
    ): void {
        if (($scopecmid !== null && $scopecmid !== $cmid) || !self::owns_course($courseid, $scopecmid)
                || self::$native[$courseid]['backupid'] === null || isset(self::$native[$courseid]['stamps'][$cmid])) {
            self::defer();
        }
        $target = self::read_target($courseid, $cmid);
        $identity = $target === false ? null : self::module_identity($target);
        if ($identity === null || $identity['contentid'] !== $contentid || ($contentid === null && $scopecmid === null)) {
            self::defer();
        }
        $digest = self::verified_source_digest($target, $contentid, $source);
        if (!self::active_native(self::$native[$courseid])) {
            self::defer();
        }
        self::$native[$courseid]['stamps'][$cmid] = [
            'target' => $identity, 'digest' => $digest, 'historyincluded' => $source['historyincluded'] ?? false,
        ];
    }

    /**
     * Подтверждает живого владельца и снимок непосредственно перед destructive DML удаления.
     *
     * @param int $courseid Исходный курс.
     * @param int $cmid Точный нативный CM.
     * @param int $instanceid Точный экземпляр плагина.
     * @param string $sourcekey Ключ урока, под блокировкой которого работает cleanup.
     * @param int|null $contentid Текущий указатель, уже перечитанный вызывающим.
     */
    public static function require_current_revision(
        int $courseid,
        int $cmid,
        int $instanceid,
        string $sourcekey,
        ?int $contentid,
    ): void {
        $target = self::read_target($courseid, $cmid);
        $identity = $target === false ? null : self::module_identity($target);
        if ($identity === null || $identity['instanceid'] !== $instanceid || $identity['sourcekey'] !== $sourcekey
                || $identity['contentid'] !== $contentid) {
            self::defer();
        }
        $scope = self::$native[$courseid] ?? null;
        if ($scope === null) {
            // remove_course_contents() помечает CM и вызывает delete_instance напрямую, без pre-callback и корзины.
            if ((int) $target->deletioninprogress !== 1 || !self::has_ordinary_lock($courseid)) {
                self::defer();
            }
            return;
        }
        if (!self::owns_course($courseid, $scope['module']['cmid'] ?? null)
                || ($scope['module'] !== null && $scope['module'] !== $identity)) {
            self::defer();
        }
        self::require_archive($scope, $target, $identity);
        if (!self::active_native($scope)) {
            self::defer();
        }
    }

    /**
     * Освобождает ровно охват удалённого элемента после подтверждённого события Moodle.
     *
     * @param int $courseid Курс из проверенного снимка события.
     * @param int $cmid Элемент из проверенного снимка события.
     */
    public static function end_module(int $courseid, int $cmid): void {
        global $DB;

        if ((self::$native[$courseid]['module']['cmid'] ?? null) !== $cmid || $DB->is_transaction_started()
                || $DB->record_exists('course_modules', ['id' => $cmid])
                || $DB->record_exists('context', ['contextlevel' => CONTEXT_MODULE, 'instanceid' => $cmid])) {
            return;
        }
        self::release_native($courseid);
    }

    /**
     * Освобождает охват курса после подтверждённого удаления самого курса.
     *
     * @param int $courseid Курс из проверенного снимка события.
     */
    public static function end_course(int $courseid): void {
        global $DB;

        if (!isset(self::$native[$courseid]) || self::$native[$courseid]['module'] !== null || $DB->is_transaction_started()
                || $DB->record_exists('course', ['id' => $courseid])
                || $DB->record_exists('context', ['contextlevel' => CONTEXT_COURSE, 'instanceid' => $courseid])) {
            return;
        }
        self::release_native($courseid);
    }

    /**
     * Составляет одинаковую каноническую строку File API для Backup и удаления.
     *
     * @param stored_file $file Точная исходная запись, включая директорию или ссылку.
     * @param int $cmid Элемент, в контексте которого прочитан файл.
     * @param int $instanceid Экземпляр SmoothLingua, владеющий элементом.
     * @return FileTuple Каноническая строка. Исходная ссылка представлена только её отпечатком SHA-256.
     */
    public static function archive_file_tuple(stored_file $file, int $cmid, int $instanceid): array {
        $alias = $file->get_referencefileid() !== null;
        $metadata = $alias ? self::alias_metadata($file) : null;
        return [
            'fileid' => (int) $file->get_id(),
            'cmid' => $cmid,
            'instanceid' => $instanceid,
            'contextid' => (int) $file->get_contextid(),
            'component' => (string) $file->get_component(),
            'filearea' => (string) $file->get_filearea(),
            'itemid' => (int) $file->get_itemid(),
            'filepath' => (string) $file->get_filepath(),
            'filename' => (string) $file->get_filename(),
            'kind' => $alias ? 'alias' : ($file->is_directory() ? 'directory' : 'internal'),
            'userid' => self::nullable_int($file->get_userid()),
            'contenthash' => $alias ? (string) $metadata->contenthash : (string) $file->get_contenthash(),
            'filesize' => $alias ? (int) $metadata->filesize : (int) $file->get_filesize(),
            'mimetype' => $file->get_mimetype(),
            'source' => $file->get_source(),
            'author' => $file->get_author(),
            'license' => $file->get_license(),
            'sortorder' => (int) $file->get_sortorder(),
            'status' => (int) $file->get_status(),
            'timecreated' => (int) $file->get_timecreated(),
            'timemodified' => $alias ? (int) $metadata->timemodified : (int) $file->get_timemodified(),
            'repositorytype' => $file->get_repository_type(),
            'repositoryid' => $alias ? (int) $metadata->repositoryid : null,
            'reference' => $alias ? hash('sha256', (string) $metadata->reference) : null,
        ];
    }

    /**
     * Захватывает курс и перечитывает штатную цель до открытия поколения удаления.
     *
     * @param int $courseid Идентификатор курса нативного запроса.
     * @param stdClass|null $course Исходная запись Core при удалении курса.
     * @param stdClass|null $cm Исходная запись Core при удалении элемента.
     */
    private static function begin_native(int $courseid, ?stdClass $course, ?stdClass $cm): void {
        global $DB;

        $external = $DB->is_transaction_started();
        $started = hrtime(true);
        $handle = self::take_course($courseid, 30, self::NATIVE_LIFETIME);
        if ($handle === false) {
            self::defer();
        }
        try {
            $scope = self::read_native_scope($courseid, $course, $cm);
            $expires = self::expires($started, self::NATIVE_LIFETIME);
            if (hrtime(true) >= $expires) {
                self::defer();
            }
            self::$native[$courseid] = $scope + [
                'lock' => $handle,
                'expires' => $expires,
                'external' => $external,
                'backupid' => null,
                'stamps' => [],
            ];
        } finally {
            if ((self::$native[$courseid]['lock'] ?? null) !== $handle) {
                $handle->release();
            }
        }
    }

    /**
     * Подтверждает нативную цель и настройки, доступные до вызова корзины.
     *
     * @param int $courseid Идентификатор курса под блокировкой.
     * @param stdClass|null $course Исходная запись Core при удалении курса.
     * @param stdClass|null $cm Исходная запись Core при удалении элемента.
     * @return array Начальные факты поколения удаления.
     */
    private static function read_native_scope(int $courseid, ?stdClass $course, ?stdClass $cm): array {
        global $DB;

        $DB->mark_tables_for_primary('course');
        $fresh = $DB->get_record('course', ['id' => $courseid]);
        if ($fresh === false || ($course !== null && ((int) $course->category !== (int) $fresh->category
                || (int) $fresh->deletioninprogress !== 0))) {
            self::defer();
        }
        $scope = ['categoryid' => (int) $fresh->category, 'module' => null, 'archive' => false, 'omitted' => []];
        if ($cm !== null) {
            $scope['module'] = self::snapshot_module($cm);
            $scope['archive'] = self::module_bin_archives($fresh, (int) $cm->id);
            if ($scope['archive']) {
                $DB->transactions_forbidden();
            }
        } else if (category_bin::is_enabled() && ($course->deletesource ?? null) !== 'restore') {
            $DB->transactions_forbidden();
            $scope['archive'] = self::automated_activities() && plugin_supports('mod', 'smoothlingua', FEATURE_BACKUP_MOODLE2);
            if ($scope['archive']) {
                // Массовое удаление позднее помечает все CM. Core исключает только уже помеченные при построении плана.
                $DB->mark_tables_for_primary('course_modules');
                $omitted = $DB->get_fieldset_select('course_modules', 'id', 'course = ? AND deletioninprogress = 1', [$courseid]);
                $scope['omitted'] = array_fill_keys($omitted, true);
            }
        }
        return $scope;
    }

    /**
     * Сверяет старую запись Core с живой целью, удерживая курс и краткую блокировку урока.
     *
     * @param stdClass $cm Один неизменённый снимок Core перед callback удаления.
     * @return ModuleIdentity Начальная принадлежность элемента и учебной ревизии.
     */
    private static function snapshot_module(stdClass $cm): array {
        global $DB;

        $target = self::read_target((int) $cm->course, (int) $cm->id);
        if ($target === false || (int) $target->moduleid !== (int) $cm->module
                || (int) $target->instanceid !== (int) $cm->instance || (int) $target->sectionid !== (int) $cm->section) {
            self::defer();
        }
        $lessonlock = self::factory()->get_lock(identity::lesson_lock_key((int) $target->courseid, $target->sourcekey), 0, self::SHORT_LIFETIME);
        if ($lessonlock === false) {
            self::defer();
        }
        try {
            $fresh = self::read_target((int) $cm->course, (int) $cm->id);
            $DB->mark_tables_for_primary('course_sections');
            if ($fresh === false || (int) $fresh->moduleid !== (int) $cm->module || (int) $fresh->instanceid !== (int) $cm->instance
                    || (int) $fresh->sectionid !== (int) $cm->section || (int) $fresh->lessonid !== (int) $target->lessonid
                    || $fresh->sourcekey !== $target->sourcekey
                    || !$DB->record_exists('course_sections', ['id' => $cm->section, 'course' => $cm->course])) {
                self::defer();
            }
            $identity = self::module_identity($fresh);
            if ($identity === null) {
                self::defer();
            }
            return $identity;
        } finally {
            $lessonlock->release();
        }
    }

    /**
     * Проверяет, требуется ли успешная отметка Backup, и сверяет её с живыми данными.
     *
     * @param NativeScope $scope Нативный охват удерживаемого курса.
     * @param stdClass $target Подтверждённая живая цель.
     * @param ModuleIdentity $identity Состояние живой цели перед удалением.
     */
    private static function require_archive(array $scope, stdClass $target, array $identity): void {
        $stamp = $scope['stamps'][$identity['cmid']] ?? null;
        if ($stamp === null) {
            if ($scope['archive'] && ($scope['module'] !== null || self::category_archives_target($scope, $target, $identity))) {
                self::defer();
            }
            return;
        }
        if ($stamp['target'] !== $identity || ($identity['contentid'] !== null
                && $stamp['digest'] !== self::source_digest(
                    self::published_source($target, $identity['contentid'], $stamp['historyincluded']),
                ))) {
            self::defer();
        }
    }

    /**
     * Проверяет опубликованный элемент относительно штатного отбора категорийной копии.
     *
     * @param NativeScope $scope Состояние перед построением плана курса.
     * @param stdClass $target Текущая цель внутри курса.
     * @param ModuleIdentity $identity Состояние и точный идентификатор цели.
     * @return bool Требуется отметка ранее включённой задачи активности.
     */
    private static function category_archives_target(array $scope, stdClass $target, array $identity): bool {
        global $DB;

        if ($identity['contentid'] === null || isset($scope['omitted'][$identity['cmid']])) {
            return false;
        }
        $seen = [];
        $sectionid = $identity['sectionid'];
        while (!isset($seen[$sectionid])) {
            $seen[$sectionid] = true;
            $section = $DB->get_record('course_sections', ['id' => $sectionid, 'course' => $target->courseid], 'component,itemid');
            if ($section === false || empty($section->component)) {
                break;
            }
            $modulename = substr($section->component, 4);
            if (!str_starts_with($section->component, 'mod_') || !\core_component::is_valid_plugin_name('mod', $modulename)) {
                break;
            }
            $parent = get_coursemodule_from_instance($modulename, (int) $section->itemid, (int) $target->courseid);
            if ($parent === false) {
                break;
            }
            if (isset($scope['omitted'][(int) $parent->id]) || !plugin_supports('mod', $modulename, FEATURE_BACKUP_MOODLE2)) {
                return false;
            }
            $sectionid = (int) $parent->section;
        }
        return true;
    }

    /**
     * Определяет штатную применимость Course Bin до её вызова.
     *
     * @param stdClass $course Перечитанная запись курса.
     * @param int $cmid Целевой элемент удаления.
     * @return bool Moodle должен архивировать элемент при текущих настройках и состоянии.
     */
    private static function module_bin_archives(stdClass $course, int $cmid): bool {
        if (!course_bin::is_enabled() || !self::automated_activities()
                || !plugin_supports('mod', 'smoothlingua', FEATURE_BACKUP_MOODLE2)) {
            return false;
        }
        $info = get_fast_modinfo($course)->get_cms()[$cmid] ?? null;
        return $info !== null && !$info->get_delegated_section_info();
    }

    /**
     * Читает штатное значение корневой настройки automated backup.
     *
     * @return bool Настройка включает активности по умолчанию или явно.
     */
    private static function automated_activities(): bool {
        $configured = get_config('backup', 'backup_auto_activities');
        return $configured === false || (bool) $configured;
    }

    /**
     * Читает только точную цепочку нативного элемента, экземпляра и урока.
     *
     * @param int $courseid Курс назначения.
     * @param int $cmid Первичный ключ нативного элемента.
     * @return stdClass|false Связанный владелец или отсутствие доказуемой цепочки.
     */
    private static function read_target(int $courseid, int $cmid): stdClass|false {
        global $DB;

        $sql = "SELECT cm.id AS cmid, cm.course AS courseid, cm.section AS sectionid, cm.module AS moduleid,
                       cm.visible, cm.deletioninprogress, s.id AS instanceid, s.deletioncmid, s.name, s.intro, s.introformat,
                       l.id AS lessonid, l.sourceid, l.sourcekey, l.currentcontentid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modulename
                  JOIN {smoothlingua} s ON s.id = cm.instance AND s.course = cm.course
                  JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = cm.course
                 WHERE cm.id = :cmid AND cm.course = :courseid
                   AND NOT EXISTS (SELECT 1 FROM {course_modules} othercm
                                    WHERE othercm.module = cm.module AND othercm.instance = cm.instance AND othercm.id <> cm.id)";
        $DB->mark_tables_for_primary('course_modules');
        $target = $DB->get_record_sql($sql, ['modulename' => 'smoothlingua', 'cmid' => $cmid, 'courseid' => $courseid]);
        if ($target === false) {
            return false;
        }
        try {
            $sourceid = text_storage::decode($target->sourceid);
        } catch (UnexpectedValueException) {
            return false;
        }
        if ($sourceid === null || $target->sourcekey !== identity::lesson_key($sourceid)) {
            return false;
        }
        return $target;
    }

    /**
     * Фиксирует одно из опубликованного, непубличного или уже очищенного состояний.
     *
     * @param stdClass $target Точная цепочка нативного элемента и урока.
     * @return ModuleIdentity|null Идентичность допустимой цели или отсутствие доказательства.
     */
    private static function module_identity(stdClass $target): ?array {
        $state = null;
        $planid = null;
        if ($target->currentcontentid !== null) {
            if (self::is_published($target)) {
                $state = 'published';
            }
        } else if ($target->deletioncmid !== null) {
            if (self::is_delete_retry($target)) {
                $state = 'delete_retry';
            }
        } else {
            $plan = self::stage_owner($target);
            if ($plan !== false) {
                $state = 'pending_add';
                $planid = (int) $plan->id;
            }
        }
        if ($state === null) {
            return null;
        }
        return [
            'cmid' => (int) $target->cmid,
            'instanceid' => (int) $target->instanceid,
            'moduleid' => (int) $target->moduleid,
            'sectionid' => (int) $target->sectionid,
            'lessonid' => (int) $target->lessonid,
            'sourcekey' => $target->sourcekey,
            'contentid' => self::nullable_int($target->currentcontentid),
            'state' => $state,
            'planid' => $planid,
        ];
    }

    /**
     * Проверяет собственную опубликованную текущую ревизию.
     *
     * @param stdClass $target Живая цель с текущим указателем.
     * @return bool Указатель ведёт в опубликованную ревизию этого урока.
     */
    private static function is_published(stdClass $target): bool {
        global $DB;

        if ($target->deletioncmid !== null) {
            return false;
        }
        $DB->mark_tables_for_primary('smoothlingua_content');
        return $DB->record_exists('smoothlingua_content', [
            'id' => $target->currentcontentid, 'lessonid' => $target->lessonid, 'status' => 'published',
        ]);
    }

    /**
     * Проверяет ранее подтверждённый переход удаления этого же CM и отсутствие его учебных данных.
     *
     * @param stdClass $target Точная цель с durable признаком очистки.
     * @return bool Разрешено повторить оставшееся штатное удаление.
     */
    private static function is_delete_retry(stdClass $target): bool {
        global $DB;

        $lesson = ['lessonid' => $target->lessonid];
        $DB->mark_tables_for_primary('smoothlingua_content', 'smoothlingua_node');
        return (int) $target->deletioncmid === (int) $target->cmid && $target->currentcontentid === null
            && !$DB->record_exists('smoothlingua_content', $lesson) && !$DB->record_exists('smoothlingua_node', $lesson);
    }

    /**
     * Ищет одного исходного владельца скрытого непубликовавшегося CM.
     *
     * @param stdClass $target Точная цель без текущей публикации, в том числе повтор удаления.
     * @return stdClass|false Единственный доказанный план и его задание.
     */
    private static function stage_owner(stdClass $target): stdClass|false {
        global $DB;

        if ((int) $target->visible !== 0 || $target->currentcontentid !== null) {
            return false;
        }
        $sql = "SELECT p.id, p.lessonid, p.sourceid, p.sourcekey, p.createdcm, p.expectedversion, p.timepublished,
                       j.courseid, j.mode, j.phase, j.status, j.terminaltarget
                  FROM {smoothlingua_imp_lesson} p
             LEFT JOIN {smoothlingua_import} j ON j.id = p.importid
                 WHERE p.cmid = :cmid";
        $DB->mark_tables_for_primary('smoothlingua_imp_lesson');
        $plans = $DB->get_records_sql($sql, ['cmid' => $target->cmid], 0, 2);
        if (count($plans) !== 1) {
            return false;
        }
        $plan = reset($plans);
        try {
            $sourceid = text_storage::decode($plan->sourceid);
        } catch (UnexpectedValueException) {
            return false;
        }
        $DB->mark_tables_for_primary('smoothlingua_content');
        if ($sourceid === null || (int) $plan->lessonid !== (int) $target->lessonid
                || (int) $plan->courseid !== (int) $target->courseid
                || $plan->sourcekey !== $target->sourcekey || identity::lesson_key($sourceid) !== $target->sourcekey
                || $plan->mode !== 'add' || (int) $plan->createdcm !== 1 || $plan->expectedversion !== null
                || $plan->timepublished !== null || $DB->record_exists('smoothlingua_content', [
                    'lessonid' => $target->lessonid, 'status' => 'published',
                ])) {
            return false;
        }
        return $plan;
    }

    /**
     * Перепроверяет штатный запрос только для скрытого элемента фазы уборки незавершённого добавления.
     *
     * @param stdClass $target Точная живая цель под управляемой блокировкой.
     * @return stdClass|false Владелец запроса или отказ в постановке.
     */
    private static function managed_stage_owner(stdClass $target): stdClass|false {
        global $DB;

        $plan = self::stage_owner($target);
        if ($plan === false || $plan->phase !== 'cleaning' || $plan->status !== 'running'
                || !in_array($plan->terminaltarget, ['failed', 'purged'], true)
                || ($target->deletioncmid !== null && !self::is_delete_retry($target))
                || $DB->record_exists('smoothlingua_content', ['lessonid' => $target->lessonid])
                || cleanup::has_teaching_records((int) $target->lessonid)) {
            return false;
        }
        return $plan;
    }

    /**
     * Сопоставляет результат Backup с живой описью или служебным состоянием.
     *
     * @param stdClass $target Точная цепочка нативного элемента и урока.
     * @param int|null $contentid ID публикации или null для подтверждённого маркера.
     * @param array|null $source Исходная опись Backup.
     * @return string|null Отпечаток точного снимка публикации, null для служебного снимка.
     */
    private static function verified_source_digest(stdClass $target, ?int $contentid, ?array $source): ?string {
        if ($contentid === null && $source === null) {
            return null;
        }
        if ($contentid === null || $source === null || !isset($source['files']) || !is_array($source['files'])
                || !array_is_list($source['files']) || !is_bool($source['historyincluded'] ?? null)) {
            self::defer();
        }
        $live = self::published_source($target, $contentid, $source['historyincluded']);
        if (self::order_source_fields($live) !== self::order_source_fields($source)) {
            self::defer();
        }
        return self::source_digest($live);
    }

    /**
     * Читает исходные поля активности и ровно те области, которые аннотирует Backup.
     *
     * @param stdClass $target Владелец опубликованной ревизии.
     * @param int $contentid ID этой ревизии.
     * @param bool $historyincluded Доказанный режим персональной истории резервной копии.
     * @return ArchiveSource Исходные поля активности с упорядоченной описью логических файлов.
     */
    private static function published_source(stdClass $target, int $contentid, bool $historyincluded): array {
        global $DB;

        $DB->mark_tables_for_primary('context');
        $contextid = $DB->get_field('context', 'id', ['contextlevel' => CONTEXT_MODULE, 'instanceid' => $target->cmid]);
        if ($contextid === false) {
            self::defer();
        }
        $reviews = $historyincluded ? review_archive::live(
            (int) $target->courseid, (int) $target->cmid, (int) $target->lessonid, (int) $contextid,
        ) : null;
        $files = self::published_files((int) $contextid, $contentid) + ($reviews['files'] ?? []);
        $manifest = [];
        foreach ($files as $file) {
            $manifest[] = self::archive_file_tuple($file, (int) $target->cmid, (int) $target->instanceid);
        }
        usort($manifest, static fn(array $left, array $right): int => self::file_order($left) <=> self::file_order($right));
        return [
            'courseid' => (int) $target->courseid,
            'cmid' => (int) $target->cmid,
            'instanceid' => (int) $target->instanceid,
            'contextid' => (int) $contextid,
            'name' => $target->name,
            'intro' => $target->intro,
            'introformat' => (int) $target->introformat,
            'files' => $manifest,
            'historyincluded' => $historyincluded,
            'reviewepoch' => course_settings::stored_epoch((int) $target->courseid),
            'reviewdigest' => $reviews['digest'] ?? null,
        ];
    }

    /**
     * Получает логические записи File API для intro и медиа текущей версии.
     *
     * @param int $contextid Модульный контекст живой активности.
     * @param int $contentid Только текущая подтверждённая ревизия.
     * @return array<string, stored_file> Исходные файлы и директории по pathnamehash Moodle.
     */
    private static function published_files(int $contextid, int $contentid): array {
        global $DB;

        $storage = get_file_storage();
        $DB->mark_tables_for_primary('files');
        $files = $storage->get_area_files($contextid, 'mod_smoothlingua', 'intro', false, 'itemid, filepath, filename', true);
        foreach ($files as $file) {
            if ((int) $file->get_itemid() !== 0) {
                self::defer();
            }
        }
        $sql = "SELECT a.id
                  FROM {smoothlingua_nodecontent} n
                  JOIN {smoothlingua_data} d ON d.nodecontentid = n.id AND d.datatype = :datatype
                  JOIN {smoothlingua_asset} a ON a.dataid = d.id
                 WHERE n.contentid = :contentid";
        $DB->mark_tables_for_primary('smoothlingua_nodecontent');
        $assetids = $DB->get_fieldset_sql($sql, ['datatype' => 'media', 'contentid' => $contentid]);
        foreach (array_chunk($assetids, 200) as $ids) {
            $DB->mark_tables_for_primary('files');
            $files += $storage->get_area_files($contextid, 'mod_smoothlingua', 'lessonasset', $ids);
        }
        return $files;
    }

    /**
     * Читает нативную опись alias без синхронизации с внешним репозиторием.
     *
     * @param stored_file $file Запись, уже полученная через File API.
     * @return stdClass Сырые метаданные Moodle, как при построении files.xml.
     */
    private static function alias_metadata(stored_file $file): stdClass {
        global $DB;

        // Геттеры hash, size и timemodified у alias запускают синхронизацию с репозиторием.
        $sql = "SELECT f.contenthash, f.filesize, f.timemodified, r.repositoryid, r.reference
                  FROM {files} f
                  JOIN {files_reference} r ON r.id = f.referencefileid
                 WHERE f.id = :fileid AND f.referencefileid = :referenceid";
        $DB->mark_tables_for_primary('files');
        $metadata = $DB->get_record_sql($sql, ['fileid' => $file->get_id(), 'referenceid' => $file->get_referencefileid()]);
        if ($metadata === false || $file->is_directory() || $file->get_repository_type() === null
                || (int) $file->get_repository_id() !== (int) $metadata->repositoryid) {
            self::defer();
        }
        return $metadata;
    }

    /**
     * Возвращает порядок канонического логического ключа файла.
     *
     * @param array $file Строка из общей описи Backup и удаления.
     * @return array Ключ стабильного упорядочения.
     */
    private static function file_order(array $file): array {
        return [$file['contextid'], $file['component'], $file['filearea'], $file['itemid'], $file['filepath'],
            $file['filename'], $file['kind'], $file['fileid']];
    }

    /**
     * Устраняет влияние порядка именованных полей на точное сравнение описи.
     *
     * @param array $source Исходные поля активности и упорядоченные строки описи.
     * @return array Те же значения в каноническом порядке полей.
     */
    private static function order_source_fields(array $source): array {
        ksort($source, SORT_STRING);
        foreach ($source['files'] as &$file) {
            if (!is_array($file)) {
                self::defer();
            }
            ksort($file, SORT_STRING);
        }
        unset($file);
        return $source;
    }

    /**
     * Сохраняет доказательство источника без удержания пользовательских метаданных в памяти охвата.
     *
     * @param array $source Проверенные исходные данные опубликованной активности.
     * @return string Отпечаток typed описи с полями и всеми её строками.
     */
    private static function source_digest(array $source): string {
        return hash('sha256', serialize(self::order_source_fields($source)));
    }

    /**
     * Берёт нерекурсивный ресурс курса, учитывая владельцев других операций этого PHP-процесса.
     *
     * @param int $courseid Идентификатор ресурса.
     * @param int $timeout Ожидание в секундах.
     * @param int $maxlifetime Максимальный срок удержания в секундах.
     * @return lock|false Блокировка Moodle или занятость.
     */
    private static function take_course(int $courseid, int $timeout, int $maxlifetime): lock|false {
        global $DB;

        if ($courseid < 1 || $timeout < 0 || $maxlifetime < 1) {
            return false;
        }
        if ((self::$native[$courseid]['external'] ?? false) && !$DB->is_transaction_started()) {
            self::release_native($courseid);
        }
        if (isset(self::$native[$courseid]) || isset(self::$managed[$courseid]) || self::has_ordinary_lock($courseid)) {
            return false;
        }
        return self::factory()->get_lock('course:' . $courseid, $timeout, $maxlifetime);
    }

    /**
     * Проверяет обычный handle, которым всё ещё владеет вызывающая сторона.
     *
     * @param int $courseid Идентификатор проверяемого курса.
     * @return bool В процессе есть незакрытая обычная блокировка курса.
     */
    private static function has_ordinary_lock(int $courseid): bool {
        if (self::$ordinary === null) {
            return false;
        }
        foreach (self::$ordinary as $handle => $heldcourseid) {
            if ($heldcourseid === $courseid && $handle->get_key() !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Получает общую фабрику импорта и регистрирует завершение нативных попыток.
     *
     * @return lock_factory Одна фабрика для course-ресурсов в PHP-процессе.
     */
    private static function factory(): lock_factory {
        if (!self::$shutdownregistered) {
            shutdown_manager::register_function(self::release_at_shutdown(...));
            self::$shutdownregistered = true;
        }
        return self::$factory ??= lock_config::get_lock_factory('mod_smoothlingua_import');
    }

    /**
     * Проверяет срок охвата и исход ранее открытой внешней транзакции.
     *
     * @param NativeScope $scope Нативный охват той же попытки.
     * @return bool Охват ещё пригоден для действий в текущем процессе.
     */
    private static function active_native(array $scope): bool {
        global $DB;

        return hrtime(true) < $scope['expires'] && (!$scope['external'] || $DB->is_transaction_started());
    }

    /**
     * Считает безопасную границу lease с запасом на секундную точность Lock API.
     *
     * @param int $started Монотонное время перед получением блокировки.
     * @param int $seconds Срок Moodle Lock API в секундах.
     * @return int Время истечения по монотонным часам.
     */
    private static function expires(int $started, int $seconds): int {
        return $started + ($seconds - 1) * 1_000_000_000;
    }

    /**
     * Освобождает нативное поколение вместе с привязкой к плану и его снимками.
     *
     * @param int $courseid Идентификатор текущего владельца блокировки.
     */
    private static function release_native(int $courseid): void {
        self::$native[$courseid]['lock']->release();
        unset(self::$native[$courseid]);
    }

    /** Освобождает оставшиеся собственные блокировки, если нет незавершённой транзакции. */
    private static function release_at_shutdown(): void {
        global $DB;

        if (!$DB || $DB->is_transaction_started()) {
            return;
        }
        self::$recommendedcourse = null;
        foreach (array_keys(self::$native) as $courseid) {
            self::release_native($courseid);
        }
        foreach (array_keys(self::$managed) as $courseid) {
            self::end_managed_course($courseid);
        }
    }

    /**
     * Нормализует nullable идентификатор Moodle DML.
     *
     * @param int|string|null $value Числовое поле записи или null.
     * @return int|null Типизированное значение идентификатора.
     */
    private static function nullable_int(int|string|null $value): ?int {
        return $value === null ? null : (int) $value;
    }

    /** Прерывает текущую операцию с возможностью штатного повтора. */
    private static function defer(): never {
        throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
    }
}
