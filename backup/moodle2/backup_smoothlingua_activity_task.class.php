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

use mod_smoothlingua\local\content\identity;
use core\exception\moodle_exception;
use core\lock\lock;
use core\lock\lock_config;
use core\shutdown_manager;
use mod_smoothlingua\local\content\deletion_fence;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/backup_smoothlingua_stepslib.php');

/**
 * Удерживает согласованный снимок SmoothLingua в штатном плане резервного копирования.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @phpstan-type ModuleIdentity array{cmid:int, instanceid:int, moduleid:int, sectionid:int, lessonid:int,
 *     sourcekey:string, contentid:?int, state:'published'|'pending_add'|'delete_retry', planid:?int}
 * @phpstan-type CourseHold array{plan:backup_plan, owner:self, backupid:string, handle:?lock, scopecmid:?int, expires:?int}
 */
class backup_smoothlingua_activity_task extends backup_activity_task {
    /** @var int Ожидание курса или урока через Moodle Lock API. */
    private const int LOCK_TIMEOUT = 30;

    /** @var array<int, CourseHold> Охват на один живой объект плана по идентификатору курса. */
    private static array $courseholds = [];

    /** @var bool Регистрация аварийной уборки для процесса. */
    private static bool $shutdownregistered = false;

    /** @var WeakMap<self, stdClass>|null Доказанные снимки вне сериализуемого плана. */
    private static ?WeakMap $snapshots = null;

    /** @var ModuleIdentity|null Доказательство исключения при построении плана курса или раздела. */
    private ?array $excludedidentity = null;

    /** @var backup_smoothlingua_activity_structure_step|null Собственный шаг нативной задачи. */
    private ?backup_smoothlingua_activity_structure_step $structurestep = null;

    /** Определяет настройки SmoothLingua через штатные настройки Moodle. */
    protected function define_my_settings(): void {
    }

    /** Добавляет структуру SmoothLingua после нативного описания элемента. */
    protected function define_my_steps(): void {
        $this->structurestep = new backup_smoothlingua_activity_structure_step('smoothlingua_structure', 'smoothlingua.xml');
        $this->add_step($this->structurestep);
    }

    /**
     * Кодирует ссылки на страницы модуля для нативного декодера Restore.
     *
     * @param string $content Текст с возможными абсолютными ссылками Moodle.
     * @return string Текст с переносимыми ссылками.
     */
    public static function encode_content_links($content): string {
        global $CFG;

        $base = preg_quote($CFG->wwwroot, '~') . '/mod/smoothlingua/';
        return preg_replace(
            ["~{$base}index\\.php\\?id=([0-9]+)\\b~", "~{$base}view\\.php\\?id=([0-9]+)\\b~"],
            ['$@SMOOTHLINGUAINDEX*$1@$', '$@SMOOTHLINGUAVIEWBYID*$1@$'],
            $content,
        );
    }

    /**
     * Регистрирует штатный выбор и отмечает доказанный служебный CM вложенного плана.
     *
     * @param string $settingprefix Нативный префикс настройки элемента.
     * @return activity_backup_setting Настройка выбора с зависимостями Moodle.
     */
    protected function add_activity_included_setting(string $settingprefix): activity_backup_setting {
        $setting = parent::add_activity_included_setting($settingprefix);
        if (in_array($this->plan->get_type(), [backup::TYPE_1COURSE, backup::TYPE_1SECTION], true)) {
            $identity = $this->read_task_identity((int) $this->get_courseid());
            if ($identity !== null && $identity['state'] !== 'published') {
                $this->excludedidentity = $identity;
                $setting->set_value(false);
                $setting->set_status(base_setting::LOCKED_BY_CONFIG);
            }
        }
        return $setting;
    }

    /** Выполняет нативную задачу под точным охватом курса и текущего урока. */
    public function execute(): void {
        if (!$this->get_setting_value('activities')
                || ($this->excludedidentity === null && !$this->get_setting_value('included'))) {
            parent::execute();
            return;
        }

        $courseid = (int) $this->get_courseid();
        try {
            $this->hold_course($courseid);
            $this->execute_under_lesson_lock($courseid);
        } catch (Throwable $error) {
            $hold = self::$courseholds[$courseid] ?? null;
            if ($hold !== null && $hold['plan'] === $this->plan) {
                $hold['owner']->release_course($courseid, $error);
            }
            throw $error;
        }
    }

    /**
     * Возвращает шагу структуру текущего подтверждённого снимка.
     *
     * @return stdClass Идентификаторы курса, CM, контекста, экземпляра, урока, ревизии, раздела и вид снимка.
     */
    public function get_snapshot(): stdClass {
        $snapshot = self::$snapshots[$this] ?? null;
        if ($snapshot === null) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }
        $this->require_course_hold($snapshot->courseid);
        return $snapshot;
    }

    /** Освобождает охват, принадлежащий этой задаче исходного плана. */
    public function destroy(): void {
        try {
            foreach (self::$courseholds as $courseid => $hold) {
                if ($hold['owner'] === $this) {
                    $this->release_course($courseid);
                    break;
                }
            }
        } finally {
            $this->structurestep = null;
            parent::destroy();
        }
    }

    /**
     * Сопоставляет живую цель L с идентификаторами, сохранёнными штатной задачей Moodle.
     *
     * @param int $courseid Исходный курс плана.
     * @return ModuleIdentity|null Точное состояние цели или отсутствие доказательства.
     */
    private function read_task_identity(int $courseid): ?array {
        global $DB;

        $DB->mark_tables_for_primary('course', 'course_sections', 'context');
        $cmid = (int) $this->get_moduleid();
        $identity = deletion_fence::get_archive_identity($courseid, $cmid);
        if ($identity === null || $identity['instanceid'] !== (int) $this->get_activityid()
                || $identity['sectionid'] !== (int) $this->get_sectionid()
                || !$DB->record_exists('course', ['id' => $courseid])
                || !$DB->record_exists('course_sections', ['id' => $identity['sectionid'], 'course' => $courseid])
                || !$DB->record_exists('context', [
                    'id' => (int) $this->get_contextid(), 'contextlevel' => CONTEXT_MODULE, 'instanceid' => $cmid,
                ])) {
            return null;
        }
        return $identity;
    }

    /**
     * Открывает собственное удержание или связывает подходящий нативный охват с этим планом.
     *
     * @param int $courseid Исходный курс плана.
     */
    private function hold_course(int $courseid): void {
        if (isset(self::$courseholds[$courseid])) {
            $this->require_course_hold($courseid);
            return;
        }

        $backupid = $this->get_backupid();
        $scopecmid = $this->plan->get_type() === backup::TYPE_1COURSE ? null : (int) $this->get_moduleid();
        $handle = null;
        $expires = null;
        if ($this->is_native_archive_candidate() && deletion_fence::owns_course($courseid, $scopecmid)) {
            if (!deletion_fence::claim_archive($courseid, $scopecmid, $backupid)) {
                throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
            }
        } else {
            // Срок record backend округлён до секунд. Считать его до ожидания блокировки.
            $expires = hrtime(true) + (DAYSECS - 1) * 1_000_000_000;
            $handle = deletion_fence::lock_course($courseid, self::LOCK_TIMEOUT, DAYSECS);
            if ($handle === false) {
                throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
            }
        }
        self::$courseholds[$courseid] = [
            'plan' => $this->plan, 'owner' => $this, 'backupid' => $backupid,
            'handle' => $handle, 'scopecmid' => $scopecmid, 'expires' => $expires,
        ];
        self::register_shutdown_cleanup();
    }

    /**
     * Определяет корневую цель автоматического плана по его штатным задачам.
     *
     * @return bool План потенциально соответствует вызову одной из корзин Moodle.
     */
    private function is_native_archive_candidate(): bool {
        if ($this->plan->get_mode() !== backup::MODE_AUTOMATED) {
            return false;
        }
        if ($this->plan->get_type() === backup::TYPE_1COURSE) {
            return true;
        }
        if ($this->plan->get_type() === backup::TYPE_1ACTIVITY) {
            // Core помещает корневую активность перед активностями делегированных разделов.
            foreach ($this->plan->get_tasks() as $task) {
                if ($task instanceof backup_activity_task) {
                    return $task === $this;
                }
            }
        }
        return false;
    }

    /**
     * Проверяет владельца, срок и действующий claim перед чтением или записью снимка.
     *
     * @param int $courseid Исходный курс плана.
     * @return CourseHold Текущее удержание этого экземпляра плана.
     */
    private function require_course_hold(int $courseid): array {
        $hold = self::$courseholds[$courseid] ?? null;
        if ($hold === null || $hold['plan'] !== $this->plan || $hold['backupid'] !== $this->get_backupid()
                || ($hold['expires'] !== null && hrtime(true) >= $hold['expires'])) {
            throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
        }
        if ($hold['handle'] === null) {
            $scopecmid = $hold['scopecmid'];
            if (($scopecmid !== null && $scopecmid !== (int) $this->get_moduleid())
                    || !deletion_fence::claim_archive($courseid, $scopecmid, $hold['backupid'])) {
                throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
            }
        }
        return $hold;
    }

    /**
     * Перечитывает цель под блокировкой ключа и ведёт срок её снимка.
     *
     * @param int $courseid Исходный курс плана.
     */
    private function execute_under_lesson_lock(int $courseid): void {
        $this->require_course_hold($courseid);
        $before = $this->read_task_identity($courseid);
        if ($before === null) {
            $errorcode = $this->excludedidentity === null ? 'backupinvalidsnapshot' : 'importdefer_lock';
            throw new moodle_exception($errorcode, 'mod_smoothlingua');
        }
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lessonlock = $factory->get_lock(identity::lesson_lock_key($courseid, $before['sourcekey']), self::LOCK_TIMEOUT, DAYSECS);
        if ($lessonlock === false) {
            throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
        }

        $failure = null;
        try {
            $hold = $this->require_course_hold($courseid);
            $identity = $this->read_task_identity($courseid);
            if ($identity !== $before) {
                throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
            }
            $this->execute_snapshot($courseid, $identity, $hold);
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            if (isset(self::$snapshots[$this])) {
                unset(self::$snapshots[$this]);
            }
            self::release_lock($lessonlock, $failure);
        }
    }

    /**
     * Выполняет допустимый снимок и передаёт L подтверждение успешно выполненной нативной задачи.
     *
     * @param int $courseid Исходный курс плана.
     * @param ModuleIdentity $identity Перечитанная цель под обеими блокировками.
     * @param CourseHold $hold Подтверждённое удержание исходного объекта плана.
     */
    private function execute_snapshot(int $courseid, array $identity, array $hold): void {
        if ($this->excludedidentity !== null) {
            if ($this->excludedidentity !== $identity || $this->get_setting_value('included')) {
                throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
            }
            parent::execute();
            return;
        }

        $cmid = $identity['cmid'];
        $iscourse = $this->plan->get_type() === backup::TYPE_1COURSE;
        $borrowed = $hold['handle'] === null;
        if ($identity['state'] !== 'published' && (!$borrowed || $hold['scopecmid'] !== $cmid)) {
            $nested = $iscourse || $this->plan->get_type() === backup::TYPE_1SECTION;
            throw new moodle_exception($nested ? 'importdefer_lock' : 'backupinvalidsnapshot', 'mod_smoothlingua');
        }
        self::$snapshots ??= new WeakMap();
        self::$snapshots[$this] = (object) [
            'courseid' => $courseid, 'cmid' => $cmid, 'contextid' => (int) $this->get_contextid(),
            'instanceid' => $identity['instanceid'], 'lessonid' => $identity['lessonid'], 'contentid' => $identity['contentid'],
            'sectionid' => $identity['sectionid'], 'state' => $identity['state'], 'iscourse' => $iscourse,
        ];
        parent::execute();
        $this->require_course_hold($courseid);
        $source = $this->structurestep?->get_archived_source();
        if ($this->structurestep === null || ($source !== null) !== ($identity['state'] === 'published')) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }
        if ($borrowed) {
            deletion_fence::record_archived_revision($courseid, $hold['scopecmid'], $cmid, $identity['contentid'], $source);
        }
    }

    /**
     * Снимает собственное удержание после завершения плана или ошибки.
     *
     * @param int $courseid Исходный курс плана.
     * @param Throwable|null $failure Первичная причина прерывания.
     */
    private function release_course(int $courseid, ?Throwable $failure = null): void {
        $hold = self::$courseholds[$courseid];
        unset(self::$courseholds[$courseid]);
        if ($hold['handle'] !== null) {
            self::release_lock($hold['handle'], $failure);
            if ($failure === null && hrtime(true) >= $hold['expires']) {
                debugging('SmoothLingua backup course lock reached its lease deadline.', DEBUG_DEVELOPER);
            }
        }
    }

    /**
     * Освобождает собственную блокировку, сохраняя исходную причину сбоя задачи.
     *
     * @param lock $handle Собственная блокировка Moodle.
     * @param Throwable|null $failure Первичная причина прерывания.
     */
    private static function release_lock(lock $handle, ?Throwable $failure): void {
        try {
            $handle->release();
        } catch (Throwable $releaseerror) {
            if ($failure === null) {
                throw $releaseerror;
            }
        }
    }

    /** Регистрирует уборку, если Core завершит запрос без destroy исходного плана. */
    private static function register_shutdown_cleanup(): void {
        if (self::$shutdownregistered) {
            return;
        }
        shutdown_manager::register_function(static function (): void {
            $failure = null;
            foreach (self::$courseholds as $courseid => $hold) {
                try {
                    $hold['owner']->release_course($courseid);
                } catch (Throwable $error) {
                    $failure ??= $error;
                }
            }
            if ($failure !== null) {
                throw $failure;
            }
        });
        self::$shutdownregistered = true;
    }
}
