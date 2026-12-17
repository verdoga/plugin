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

use coding_exception;
use context_course;
use context_system;
use core\cron;
use core\lock\lock_config;
use core\lock\lock_factory;
use core_course\modinfo;
use core_courseformat\base as course_format;
use core_user;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\assignment\reconcile;
use mod_smoothlingua\local\content\deletion_fence;
use moodle_exception;
use required_capability_exception;
use stdClass;
use Throwable;

/**
 * Выполняет одну разрешённую порцию импорта.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class worker {
    /** @var array Операции, которым нужен специальный маршрут или контекст. */
    private const array CLEANUP = [
        'cleantree', 'cleanstagecm', 'cleanreserve', 'cleanasset', 'cleanspool', 'cleanzip', 'finish',
    ];

    /** @var array Операции уборки под блокировками курса и выбранного урока. */
    private const array LESSON_CLEANUP = ['cleantree', 'cleanreserve', 'cleanasset'];

    /** @var array Операции, для которых привязка курса обязательна. */
    private const array COURSE_REQUIRED = [
        'scopechoice', 'extractlesson', 'lessonindex', 'lessonvalidate', 'lessonbegin', 'lessonemit', 'decodeasset',
        'storeasset', 'lessonready', 'coursepreflight', 'placescope', 'stagecm', 'copyasset', 'switchlesson', 'orderscope',
        'finish',
    ];

    /** @var array Операции, которые выполняются над заранее выбранным уроком. */
    private const array LESSON_REQUIRED = [
        'extractlesson', 'lessonindex', 'lessonvalidate', 'lessonbegin', 'lessonemit', 'decodeasset', 'storeasset',
        'lessonready', 'stagecm', 'copyasset', 'switchlesson',
    ];

    /** @var array Идемпотентные файловые операции, выполняемые до транзакции контрольной точки. */
    private const array FILE_STEPS = [
        'copyzip', 'zipindex', 'extractmanifest', 'buildplan', 'extractlesson', 'lessonindex', 'lessonvalidate',
        'decodeasset', 'storeasset', 'copyasset', 'cleanasset', 'cleanspool', 'cleanzip',
    ];

    /** @var array Шаги, которые могут изменить нативную модинформацию. */
    private const array COURSE_WRITES = ['placescope', 'stagecm', 'switchlesson', 'orderscope', 'cleanstagecm', 'finish'];

    /** @var array Типы полей подтверждаемой контрольной точки. */
    private const array CHECKPOINT = [
        'planscopeid' => '?id',
        'importlessonid' => '?id',
        'nodecontentid' => '?id',
        'dataid' => '?id',
        'assetid' => '?id',
        'assetstart' => '?offset',
        'assetend' => '?offset',
        'inputoffset' => 'offset',
        'outputoffset' => 'offset',
        'cursorstate' => '?string',
        'snapshotpieceid' => '?id',
    ];

    /** @var array Ожидаемые ошибки пакета, целевой области и прав. */
    private const array REJECTIONS = [
        'activecontentcleanup', 'assetmismatch', 'assetnameinvalid', 'badzip', 'base64invalid', 'coursematchunavailable', 'coursetargetchanged',
        'coursevisibilitychanged', 'duplicateid', 'identitycollision', 'importactorunavailable', 'importpermissiondenied',
        'importprofilelimit', 'importworkspacemissing', 'invalidcontentlink',
        'invalidmoodlename', 'jsoninvalid',
        'jsonschemainvalid', 'lessondifferentcourse', 'lessontargetchanged', 'manifestorder', 'manifestsectionduplicate',
        'metadatamismatch', 'mixedimportmode', 'moodlenameoverflow', 'multifillmarkup', 'placementchanged', 'reservationconflict',
        'revisionconflict', 'revisionmismatch', 'zipentrycorrupt', 'zipentryduplicate', 'zipentrymissing', 'zipentryname',
        'zipentrysize', 'zipentryunexpected',
    ];

    /**
     * Запускает порцию от последней подтверждённой точки под разрешённым Core task ID.
     *
     * @param int $pieceid Идентификатор порции.
     * @param int $taskid Идентификатор текущего экземпляра Core ad hoc.
     * @param int $deadlinens Рабочий абсолютный дедлайн по hrtime в наносекундах.
     */
    public static function run(int $pieceid, int $taskid, int $deadlinens): void {
        global $DB;

        if ($pieceid <= 0 || $taskid <= 0) {
            return;
        }
        $DB->mark_tables_for_primary('smoothlingua_imp_piece');
        $importid = (int) $DB->get_field('smoothlingua_imp_piece', 'importid', ['id' => $pieceid]);
        if ($importid <= 0) {
            return;
        }
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lock = $factory->get_lock('job:' . $importid, 0, 15);
        if ($lock === false) {
            return;
        }

        try {
            $DB->mark_tables_for_primary(
                'smoothlingua_import', 'smoothlingua_imp_piece', 'smoothlingua_imp_lesson', 'smoothlingua_imp_scope',
            );
            $piece = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid, 'importid' => $importid]);
            $job = $DB->get_record('smoothlingua_import', ['id' => $importid, 'activepieceid' => $pieceid]);
            $runnable = ['queued', 'running', 'retrying'];
            if ($piece === false || $job === false || (int) $piece->taskid !== $taskid
                    || !in_array($piece->status, $runnable, true) || !in_array($job->status, $runnable, true)) {
                return;
            }
            $task = queue::find($pieceid, $taskid);
            if ($task === null || workflow::reconcile_retry($job, $piece, $task) === 0) {
                return;
            }
            self::process($factory, $job, $piece, $deadlinens);
        } finally {
            $lock->release();
        }
    }

    /**
     * Выполняет порцию или сохраняет отдельный переход при обработанном выходе.
     *
     * @param lock_factory $factory Фабрика блокировок импорта.
     * @param stdClass $job Активное задание под job lock.
     * @param stdClass $piece Разрешённая порция.
     * @param int $deadlinens Рабочий дедлайн.
     */
    private static function process(lock_factory $factory, stdClass $job, stdClass $piece, int $deadlinens): void {
        try {
            try {
                self::execute($factory, $job, $piece, $deadlinens);
            } catch (moodle_exception $exception) {
                if (!self::handle_outcome($job, $piece, $exception)) {
                    throw $exception;
                }
            }
        } catch (Throwable $exception) {
            try {
                self::record_retry($job, $piece, $exception);
            } catch (Throwable) {
                // При недоступной БД исходный сбой всё равно доходит до Moodle.
            }
            throw $exception;
        }
    }

    /**
     * Берёт блокировки области и выполняет допущенную операцию под нужной учётной записью.
     *
     * @param lock_factory $factory Фабрика блокировок импорта.
     * @param stdClass $job Активное задание под job lock.
     * @param stdClass $piece Разрешённая порция.
     * @param int $deadlinens Рабочий дедлайн.
     */
    private static function execute(lock_factory $factory, stdClass $job, stdClass $piece, int $deadlinens): void {
        $phase = $piece->phase;
        $cleanup = in_array($phase, self::CLEANUP, true);
        $courseid = (int) $job->courseid;
        if ($phase === 'cleanstagecm' && $job->phase === 'cleaning' && $courseid > 0) {
            self::run_managed_stage_cleanup($courseid, $job, $piece, $deadlinens);
            return;
        }
        $authorised = !$cleanup || ($phase === 'finish' && $job->terminaltarget === 'done');
        $courselock = null;
        $lessonlock = null;
        $assignmentlocks = [];
        try {
            if ($courseid > 0 && ($authorised || in_array($phase, self::LESSON_CLEANUP, true))) {
                $handle = deletion_fence::lock_course($courseid, 0, 15);
                if ($handle === false) {
                    throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
                }
                $courselock = $handle;
            } else if ($phase === 'createcourse') {
                $courselock = self::take_lock($factory, 'createcourse');
            }
            if (!workflow::valid_checkpoint($job, $piece)) {
                workflow::recover_invalid_checkpoint($job, $piece);
                return;
            }
            $sourcekey = self::lesson_key($job, $piece, $cleanup);
            if ($sourcekey !== null) {
                $lessonlock = self::take_lock($factory, 'lesson:' . $sourcekey);
            }

            if ($phase === 'switchlesson') {
                self::lock_publication_assignments($job, $piece, $sourcekey, $deadlinens, $assignmentlocks);
            }

            $actor = $authorised ? self::author((int) $job->userid) : null;
            $course = $actor === null ? null : self::course($job, $phase, (int) $actor->id);
            self::run_step($job, $piece, $actor, $course, $deadlinens);
        } finally {
            try {
                foreach (array_reverse($assignmentlocks) as $assignmentlock) {
                    $assignmentlock->release();
                }
            } finally {
                try {
                    $lessonlock?->release();
                } finally {
                    $courselock?->release();
                }
            }
        }
    }

    /**
     * Захватывает назначения урока порциями и передаёт владение внешней транзакции.
     *
     * @param stdClass $job Активный импорт.
     * @param stdClass $piece Допущенная порция публикации.
     * @param string $sourcekey Проверенный ключ урока.
     * @param int $deadlinens Рабочий дедлайн.
     * @param list<\core\lock\lock> $locks Уже полученные блокировки.
     */
    private static function lock_publication_assignments(
        stdClass $job,
        stdClass $piece,
        string $sourcekey,
        int $deadlinens,
        array &$locks,
    ): void {
        global $DB;
        self::admit($piece->phase, $deadlinens);
        $sql = "SELECT l.id
                  FROM {smoothlingua_imp_lesson} p
                  JOIN {smoothlingua_lesson} l ON l.id = p.lessonid AND l.sourcekey = p.sourcekey
                 WHERE p.id = :planid AND p.importid = :importid AND p.sourcekey = :sourcekey AND l.courseid = :courseid";
        $params = [
            'planid' => $piece->importlessonid, 'importid' => $job->id, 'sourcekey' => $sourcekey, 'courseid' => $job->courseid,
        ];
        $DB->mark_tables_for_primary('smoothlingua_lesson');
        $lessonid = $DB->get_field_sql($sql, $params);
        if ($lessonid === false) {
            throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua');
        }

        $limit = (int) deadline::profile()['maxslicerecords'];
        $cursor = 0;
        do {
            self::admit($piece->phase, $deadlinens);
            $DB->mark_tables_for_primary('smoothlingua_grpassign');
            $ids = reconcile::active_ids_for_lesson((int) $job->courseid, (int) $lessonid, $cursor, $limit);
            foreach ($ids as $id) {
                self::admit($piece->phase, $deadlinens);
                $lock = cycle::lock_assignment($id, 15);
                if ($lock === false) {
                    throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
                }
                $locks[] = $lock;
                $cursor = $id;
            }
        } while (count($ids) === $limit);
    }

    /**
     * Удерживает курс до исхода общей транзакции штатной постановки и контрольной точки.
     *
     * @param int $courseid Курс, связанный с заданием.
     * @param stdClass $job Активное задание под job lock.
     * @param stdClass $piece Разрешённая порция уборки скрытых элементов.
     * @param int $deadlinens Рабочий дедлайн.
     */
    private static function run_managed_stage_cleanup(int $courseid, stdClass $job, stdClass $piece, int $deadlinens): void {
        deletion_fence::begin_managed_course($courseid);
        try {
            if (!workflow::valid_checkpoint($job, $piece)) {
                workflow::recover_invalid_checkpoint($job, $piece);
                return;
            }
            self::run_step($job, $piece, null, null, $deadlinens);
        } finally {
            deletion_fence::end_managed_course($courseid);
        }
    }

    /**
     * Получает неблокирующую блокировку ресурса внутри задания.
     *
     * @param lock_factory $factory Фабрика блокировок импорта.
     * @param string $key Ключ создания курса или урока.
     * @return \core\lock\lock Полученная блокировка.
     */
    private static function take_lock(lock_factory $factory, string $key): \core\lock\lock {
        $lock = $factory->get_lock($key, 0, 15);
        if ($lock === false) {
            throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
        }
        return $lock;
    }

    /**
     * Берёт ключ урока только из плана данного импорта.
     *
     * @param stdClass $job Активное задание.
     * @param stdClass $piece Разрешённая порция.
     * @param bool $cleanup Приватная операция уборки.
     * @return string|null Ключ блокировки либо отсутствие выбранного урока.
     */
    private static function lesson_key(stdClass $job, stdClass $piece, bool $cleanup): ?string {
        global $DB;

        if ($cleanup && !in_array($piece->phase, self::LESSON_CLEANUP, true)) {
            return null;
        }
        $required = in_array($piece->phase, self::LESSON_REQUIRED, true);
        if (!$required && (!$cleanup || $piece->importlessonid === null)) {
            return null;
        }
        $DB->mark_tables_for_primary('smoothlingua_imp_lesson');
        $key = $DB->get_field('smoothlingua_imp_lesson', 'sourcekey', [
            'id' => $piece->importlessonid,
            'importid' => $job->id,
        ]);
        if (!is_string($key) || preg_match('/\A[a-f0-9]{64}\z/', $key) !== 1) {
            throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua');
        }
        return $key;
    }

    /**
     * Перепроверяет автора и его системные права перед каждым новым запуском.
     *
     * @param int $userid Сохранённый инициатор импорта.
     * @return stdClass Действующий пользователь.
     */
    private static function author(int $userid): stdClass {
        global $DB;

        $DB->mark_tables_for_primary('user');
        $actor = $userid > 0 ? core_user::get_user($userid) : false;
        if ($actor === false) {
            throw new moodle_exception('importactorunavailable', 'mod_smoothlingua');
        }
        try {
            core_user::require_active_user($actor, true, true);
        } catch (moodle_exception $exception) {
            if (!in_array($exception->errorcode, [
                'invaliduser', 'userdeleted', 'usernotconfirmed', 'guestsarenotallowed', 'suspended',
            ], true)) {
                throw $exception;
            }
            throw new moodle_exception('importactorunavailable', 'mod_smoothlingua');
        }
        $context = context_system::instance();
        if (!has_capability('moodle/site:config', $context, $userid)
                || !has_capability('mod/smoothlingua:import', $context, $userid)) {
            throw new moodle_exception('importpermissiondenied', 'mod_smoothlingua');
        }
        return $actor;
    }

    /**
     * Сверяет текущее состояние целевого курса и базовые права автора в нём.
     *
     * @param stdClass $job Активное задание под блокировкой курса, если он привязан.
     * @param string $phase Операция порции.
     * @param int $userid Проверенный инициатор.
     * @return stdClass|null Запись Moodle для работы от имени автора.
     */
    private static function course(stdClass $job, string $phase, int $userid): ?stdClass {
        global $DB;

        if ($job->courseid === null && !in_array($phase, self::COURSE_REQUIRED, true)) {
            return null;
        }
        $courseid = (int) $job->courseid;
        $DB->mark_tables_for_primary('course', 'context');
        $course = $courseid > 0 && $courseid !== SITEID ? $DB->get_record('course', ['id' => $courseid]) : false;
        if ($course === false || $course->format !== 'topics' || !empty($course->deletioninprogress)) {
            throw new moodle_exception('coursetargetchanged', 'mod_smoothlingua');
        }
        $context = context_course::instance($courseid, IGNORE_MISSING);
        if ($context === false) {
            throw new moodle_exception('coursetargetchanged', 'mod_smoothlingua');
        }
        if (!has_capability('moodle/course:manageactivities', $context, $userid)
                || (empty($job->createdcourse) && empty($course->visible)
                    && !has_capability('moodle/course:viewhiddencourses', $context, $userid))) {
            throw new moodle_exception('importpermissiondenied', 'mod_smoothlingua');
        }
        return $course;
    }

    /**
     * Проверяет, помещается ли минимальная единица шага в рабочий профиль и остаток процесса.
     *
     * @param string $phase Операция порции.
     * @param int $deadlinens Рабочий дедлайн.
     */
    private static function admit(string $phase, int $deadlinens): void {
        $profile = deadline::profile();
        $minimum = $profile['minadmittedns'][$phase] ?? null;
        $maximum = $profile['maxfreshworkns'] ?? null;
        if (!is_int($minimum) || $minimum <= 0 || !is_int($maximum) || $maximum <= 0) {
            throw new coding_exception('Import operation has no valid admission profile');
        }
        if ($minimum > $maximum) {
            throw new moodle_exception('importprofilelimit', 'mod_smoothlingua', '', [
                'reason' => 'budget', 'limit' => $maximum, 'actual' => $minimum,
            ]);
        }
        if ($deadlinens - hrtime(true) < $minimum) {
            throw new moodle_exception('importdefer_budget', 'mod_smoothlingua');
        }
    }

    /**
     * Фиксирует защитный маркер до начала допущенной операции.
     *
     * @param stdClass $job Активное задание.
     * @param stdClass $piece Разрешённая порция.
     */
    private static function mark_started(stdClass $job, stdClass $piece): void {
        global $DB;

        $now = time();
        $transaction = $DB->start_delegated_transaction();
        try {
            $DB->update_record('smoothlingua_imp_piece', [
                'id' => $piece->id,
                'status' => 'running',
                'attempts' => (int) $piece->attempts + 1,
                'operationstarted' => 1,
                'timemodified' => $now,
            ]);
            $DB->update_record('smoothlingua_import', [
                'id' => $job->id,
                'status' => 'running',
                'nextcheck' => $now + 10,
                'timemodified' => $now,
            ]);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Подтверждает результат шага в транзакции его DML и восстанавливает контекст cron.
     *
     * @param stdClass $job Активное задание.
     * @param stdClass $piece Разрешённая порция.
     * @param stdClass|null $actor Автор для операций импорта либо NULL для служебной уборки.
     * @param stdClass|null $course Проверенный курс автора.
     * @param int $deadlinens Рабочий дедлайн.
     */
    private static function run_step(
        stdClass $job,
        stdClass $piece,
        ?stdClass $actor,
        ?stdClass $course,
        int $deadlinens,
    ): void {
        global $DB;

        try {
            if ($actor !== null) {
                cron::setup_user($actor, $course);
            }
            self::admit($piece->phase, $deadlinens);
            self::mark_started($job, $piece);
            $transaction = null;
            if (in_array($piece->phase, self::FILE_STEPS, true)) {
                $DB->mark_tables_for_primary(
                    'smoothlingua_import', 'smoothlingua_imp_piece', 'smoothlingua_imp_lesson', 'smoothlingua_imp_scope',
                    'smoothlingua_content', 'smoothlingua_nodecontent', 'smoothlingua_data', 'smoothlingua_asset',
                    'course_modules', 'course_sections', 'context', 'smoothlingua', 'smoothlingua_lesson',
                    'files', 'files_reference',
                );
            } else {
                $transaction = $DB->start_delegated_transaction();
            }
            try {
                $result = $job->phase === 'cleaning'
                    ? finalization::step((int) $piece->id, $deadlinens)
                    : prepare::step((int) $piece->id, $deadlinens);
                if (hrtime(true) >= $deadlinens) {
                    throw new moodle_exception('importprofilelimit', 'mod_smoothlingua', '', ['reason' => 'budget']);
                }
                $checkpoint = self::validated_checkpoint($piece, $result);
                workflow::advance((int) $piece->id, $result['nextphase'], $checkpoint);
            } catch (Throwable $exception) {
                if ($transaction !== null) {
                    $transaction->rollback($exception);
                }
                throw $exception;
            }
            $transaction?->allow_commit();
        } catch (Throwable $exception) {
            if ($job->courseid !== null && in_array($piece->phase, self::COURSE_WRITES, true)) {
                // Откат может вернуть и более раннюю ревизию локального кеша modinfo.
                modinfo::clear_instance_cache();
                course_format::reset_course_cache((int) $job->courseid);
            }
            throw $exception;
        } finally {
            if ($actor !== null) {
                cron::setup_user();
            }
        }
    }

    /**
     * Проверяет форму результата и отвергает продвижение без новой подтверждаемой точки.
     *
     * @param stdClass $piece Порция с входной контрольной точкой.
     * @param array $result Результат исполнителя операции.
     * @return array Поля подтверждаемой точки.
     */
    private static function validated_checkpoint(stdClass $piece, array $result): array {
        $status = $result['status'] ?? null;
        if ($status === 'deferred') {
            throw new moodle_exception('importdefer_budget', 'mod_smoothlingua');
        }
        $nextphase = $result['nextphase'] ?? null;
        if (!in_array($status, ['advanced', 'done'], true) || !array_key_exists('nextphase', $result)
                || ($nextphase !== null && !is_string($nextphase)) || ($status === 'advanced' && $nextphase === null)) {
            throw new coding_exception('Invalid import step outcome');
        }

        $checkpoint = [];
        $advanced = false;
        foreach (self::CHECKPOINT as $name => $type) {
            $value = $result[$name] ?? null;
            if (!array_key_exists($name, $result) || !self::valid_checkpoint_value($value, $type)) {
                throw new coding_exception('Invalid import checkpoint field', $name);
            }
            $checkpoint[$name] = $value;
            $oldvalue = $piece->$name;
            if ($oldvalue !== null && $type !== '?string') {
                $oldvalue = (int) $oldvalue;
            }
            $advanced = $advanced || $oldvalue !== $value;
        }
        if ($status === 'advanced' && !$advanced) {
            throw new coding_exception('Import step advanced without confirming progress');
        }
        return $checkpoint;
    }

    /**
     * Различает допустимое отсутствие, байтовое смещение и ссылку на строку.
     *
     * @param mixed $value Значение, предоставленное исполнителем.
     * @param string $type Тип поля контрольной точки.
     * @return bool Соответствует ли значение полю.
     */
    private static function valid_checkpoint_value(mixed $value, string $type): bool {
        return match ($type) {
            '?id' => $value === null || (is_int($value) && $value > 0),
            '?offset' => $value === null || (is_int($value) && $value >= 0),
            'offset' => is_int($value) && $value >= 0,
            '?string' => $value === null || (is_string($value) && strlen($value) <= 24),
        };
    }

    /**
     * Сохраняет штатную отсрочку, новое ожидание формы или окончательный диагноз.
     *
     * @param stdClass $job Активное задание.
     * @param stdClass $piece Разрешённая порция.
     * @param moodle_exception $exception Именованный исход операции.
     * @return bool Обработан ли исход вне аварийного пути.
     */
    private static function handle_outcome(stdClass $job, stdClass $piece, moodle_exception $exception): bool {
        $pieceid = (int) $piece->id;
        if ($exception instanceof required_capability_exception) {
            workflow::fail($pieceid, 'importpermissiondenied', self::diagnostic($job, $piece));
            return true;
        }
        if ($exception->module !== 'mod_smoothlingua') {
            return false;
        }
        $code = $exception->errorcode;
        $deferral = match ($code) {
            'importdefer_lock' => ['lock', 5],
            'importdefer_budget' => ['budget', 5],
            'importdefer_nativedelete' => ['nativedelete', 60],
            'reservationbusy' => ['reservation', 60],
            default => null,
        };
        if ($deferral !== null) {
            workflow::defer($pieceid, $deferral[0], time() + $deferral[1]);
            return true;
        }
        if ($code === 'importcoursechoicerequired' && $piece->phase === 'createcourse') {
            self::request_course_choice($job, $piece, (array) $exception->a);
            return true;
        }
        if (in_array($code, self::REJECTIONS, true)) {
            workflow::fail($pieceid, $code, self::diagnostic($job, $piece, (array) $exception->a));
            return true;
        }
        return false;
    }

    /**
     * Открывает новую версию формы после отката попытки создать курс.
     *
     * @param stdClass $job Активное задание.
     * @param stdClass $piece Порция создания курса.
     * @param array $details Тип актуального выбора и безопасная причина.
     */
    private static function request_course_choice(stdClass $job, stdClass $piece, array $details): void {
        global $DB;

        $action = $details['pendingaction'] ?? 'createcourse';
        if (!in_array($action, ['course', 'createcourse'], true)) {
            throw new coding_exception('Invalid replacement course choice');
        }
        $diagnostic = self::diagnostic($job, $piece, $details);
        $code = 'importcoursechoicerequired';
        $transaction = $DB->start_delegated_transaction();
        try {
            $DB->update_record('smoothlingua_import', [
                'id' => $job->id,
                'pendingaction' => $action,
                'choicescopeid' => null,
                'errorcode' => $code,
                'errorparams' => self::encode_diagnostic($diagnostic),
                'errormessage' => get_string($code, 'mod_smoothlingua'),
            ]);
            workflow::advance((int) $piece->id, null, []);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Записывает счётчик аварийных повторов после отката работы порции.
     *
     * @param stdClass $job Активное задание.
     * @param stdClass $piece Разрешённая порция.
     * @param Throwable $exception Исходное исключение для Core backoff.
     */
    private static function record_retry(stdClass $job, stdClass $piece, Throwable $exception): void {
        global $DB;

        if ($DB->is_transaction_started()) {
            // Moodle откатит оставшуюся транзакцию после ошибки самой СУБД.
            return;
        }
        // Ошибка после коммита результата не даёт старой задаче права менять продолжение.
        $DB->mark_tables_for_primary('smoothlingua_import', 'smoothlingua_imp_piece');
        $piece = $DB->get_record('smoothlingua_imp_piece', [
            'id' => $piece->id, 'importid' => $job->id, 'taskid' => $piece->taskid,
        ]);
        if ($piece === false || in_array($piece->status, ['done', 'failed'], true)
                || !$DB->record_exists('smoothlingua_import', ['id' => $job->id, 'activepieceid' => $piece->id])) {
            return;
        }
        $details = $exception instanceof moodle_exception && $exception->module === 'mod_smoothlingua'
            && $exception->errorcode === 'importio' ? (array) $exception->a : [];
        $fields = [
            'errorcode' => 'importio',
            'errorparams' => self::encode_diagnostic(self::diagnostic($job, $piece, $details)),
        ];
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        try {
            $DB->update_record('smoothlingua_imp_piece', $fields + [
                'id' => $piece->id,
                'status' => 'retrying',
                'failures' => (int) $piece->failures + 1,
                'operationstarted' => 0,
                'timemodified' => $now,
            ]);
            $DB->update_record('smoothlingua_import', ($job->phase === 'cleaning' ? [] : $fields + [
                'errormessage' => get_string('importio', 'mod_smoothlingua'),
            ]) + ['id' => $job->id, 'status' => 'retrying', 'nextcheck' => $now + 10, 'timemodified' => $now]);
        } catch (Throwable $error) {
            $transaction->rollback($error);
        }
        $transaction->allow_commit();
    }

    /**
     * Берёт только предусмотренные параметры, исключая текст и трассировку исключения.
     *
     * @param stdClass $job Активное задание.
     * @param stdClass $piece Разрешённая порция.
     * @param array $details Согласованные параметры ошибки операции.
     * @return array Безопасные параметры для карточки импорта.
     */
    private static function diagnostic(stdClass $job, stdClass $piece, array $details = []): array {
        global $DB;

        $entryname = null;
        if ($piece->importlessonid !== null && in_array($details['entryname'] ?? null, [null, 'lesson.json'], true)) {
            $entryname = $DB->get_field('smoothlingua_imp_lesson', 'entryname', [
                'id' => $piece->importlessonid,
                'importid' => $job->id,
            ]);
            if (is_string($entryname)) {
                $details['entryname'] = $entryname;
            }
        } else if (in_array($piece->phase, ['extractmanifest', 'buildplan', 'manifest'], true)) {
            $entryname = 'manifest.json';
        }
        $details += [
            'operation' => $piece->phase,
            'entryname' => $entryname,
            'subjectid' => (int) ($piece->planscopeid ?? $job->courseid ?? $job->id),
        ];
        $safe = [];
        foreach (['operation', 'entryname', 'pointer', 'field', 'reason'] as $name) {
            $value = $details[$name] ?? null;
            $safe[$name] = is_string($value) ? mb_substr($value, 0, 1024, 'UTF-8') : null;
        }
        $nodesourceid = $details['nodesourceid'] ?? null;
        $validnodesourceid = is_string($nodesourceid)
            && strlen($nodesourceid) <= deadline::profile()['maxscalarbytes']
            && mb_check_encoding($nodesourceid, 'UTF-8');
        $safe['nodesourceid'] = $validnodesourceid ? $nodesourceid : null;
        foreach ([
            'subjectid', 'limit', 'actual', 'firstindex', 'secondindex',
            'bodyindex', 'byteoffset', 'line', 'column',
        ] as $name) {
            $value = $details[$name] ?? null;
            $safe[$name] = is_int($value) ? $value : null;
        }
        return $safe;
    }

    /**
     * Сериализует диагностику, пригодную для чтения карточкой задания.
     *
     * @param array $diagnostic Ограниченные параметры.
     * @return string JSON параметров.
     */
    private static function encode_diagnostic(array $diagnostic): string {
        return json_encode($diagnostic, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
