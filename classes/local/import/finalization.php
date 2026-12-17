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
use core\context\course as course_context;
use core\context\coursecat;
use core\context\module;
use core\context\system;
use core_course_category;
use mod_smoothlingua\local\content\cleanup;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\text_storage;
use moodle_exception;
use stdClass;

/**
 * Очищает артефакты импорта и применяет подтверждённую видимость нового курса.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @phpstan-type Result array{status:'advanced'|'deferred'|'done',nextphase:?string,planscopeid:?int,importlessonid:?int,
 *     nodecontentid:?int,dataid:?int,assetid:?int,assetstart:?int,assetend:?int,inputoffset:int,outputoffset:int,
 *     cursorstate:?string,snapshotpieceid:?int}
 */
final class finalization {
    /** @var array Начальная контрольная точка новой операции или урока. */
    private const array INITIAL = [
        'planscopeid' => null,
        'importlessonid' => null,
        'nodecontentid' => null,
        'dataid' => null,
        'assetid' => null,
        'assetstart' => null,
        'assetend' => null,
        'inputoffset' => 0,
        'outputoffset' => 0,
        'cursorstate' => null,
        'snapshotpieceid' => null,
    ];

    /** @var array Порядок завершения. */
    private const array NEXT = [
        'cleantree' => 'cleanstagecm',
        'cleanstagecm' => 'cleanreserve',
        'cleanreserve' => 'cleanasset',
        'cleanasset' => 'cleanspool',
        'cleanspool' => 'cleanzip',
        'cleanzip' => 'finish',
        'finish' => null,
    ];

    /** @var string Подтверждённая постановка штатного удаления точного элемента. */
    private const string NATIVE_DELETE = 'native-delete';

    /**
     * Сохраняет входные записи на время одной порции.
     *
     * @param stdClass $job Задание под его блокировкой.
     * @param stdClass $piece Входная контрольная точка.
     * @param int $deadlinens Рабочий абсолютный дедлайн по hrtime.
     * @param array $profile Пределы текущего профиля исполнения.
     */
    private function __construct(
        private readonly stdClass $job,
        private readonly stdClass $piece,
        private readonly int $deadlinens,
        private readonly array $profile,
    ) {
    }

    /**
     * Выполняет одну порцию очистки под блокировками и транзакцией worker.
     *
     * Файловые порции исполняются без внешней транзакции. Штатный запрос удаления
     * подтверждается вместе с его контрольной точкой. При finish успешного задания
     * worker предварительно проверяет автора и входит от его имени.
     *
     * @param int $pieceid Разрешённая worker порция задания.
     * @param int $deadlinens Абсолютный монотонный дедлайн в наносекундах.
     * @return Result Ход выполнения и поля контрольной точки из B §5.
     */
    public static function step(int $pieceid, int $deadlinens): array {
        global $DB;

        $piece = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);
        $job = $DB->get_record('smoothlingua_import', ['id' => $piece->importid], '*', MUST_EXIST);
        return (new self($job, $piece, $deadlinens, deadline::profile()))->execute();
    }

    /**
     * Привязывает порцию к активному заданию и выполняет соответствующую операцию.
     *
     * @return Result Следующая контрольная точка.
     */
    private function execute(): array {
        if ($this->job->phase !== 'cleaning' || !in_array($this->job->terminaltarget, ['done', 'failed', 'purged'], true)
                || (int) $this->job->activepieceid !== (int) $this->piece->id
                || !array_key_exists($this->piece->phase, self::NEXT)) {
            throw new coding_exception('Invalid import cleanup step');
        }
        if (hrtime(true) >= $this->deadlinens) {
            return $this->deferred();
        }

        return match ($this->piece->phase) {
            'cleantree', 'cleanreserve', 'cleanasset' => $this->clean_lesson(),
            'cleanstagecm' => $this->clean_stage_module(),
            'cleanspool' => $this->clean_spool(),
            'cleanzip' => $this->clean_zip(),
            'finish' => $this->finish(),
        };
    }

    /**
     * Обнаруживает урок для следующей блокировки или очищает уже выбранный урок.
     *
     * @return Result Контрольная точка обнаружения, очистки урока или следующей фазы.
     */
    private function clean_lesson(): array {
        global $DB;

        if ($this->piece->importlessonid === null) {
            return $this->next_lesson((int) $this->piece->inputoffset);
        }
        $plan = $DB->get_record('smoothlingua_imp_lesson', [
            'id' => $this->piece->importlessonid,
            'importid' => $this->job->id,
        ], '*', MUST_EXIST);

        $rowlimit = min($this->profile['maxslicerecords'], intdiv($this->profile['maxslicefileops'], 2));
        return match ($this->piece->phase) {
            'cleantree' => $this->clean_tree($plan, $rowlimit)
                ? $this->next_lesson((int) $plan->id)
                : $this->continue_lesson($plan),
            'cleanreserve' => cleanup::discard_reservation((int) $plan->id, $rowlimit)
                ? $this->next_lesson((int) $plan->id)
                : $this->continue_lesson($plan),
            'cleanasset' => $this->clean_asset($plan),
        };
    }

    /**
     * Выбирает один принадлежащий заданию урок, подходящий для текущей операции.
     *
     * @param int $afterid Последний полностью обработанный ID урока плана.
     * @return stdClass|null План урока или конец обхода.
     */
    private function find_plan(int $afterid): ?stdClass {
        global $DB;

        $filter = match ($this->piece->phase) {
            'cleantree' => 'AND (timepublished IS NULL OR previouscontentid IS NOT NULL)',
            'cleanstagecm' => 'AND createdcm = 1 AND timepublished IS NULL',
            'cleanreserve' => 'AND lessonid IS NOT NULL AND expectedversion IS NULL AND timepublished IS NULL',
            'cleanasset' => 'AND timepublished IS NOT NULL',
        };
        $plans = $DB->get_records_select('smoothlingua_imp_lesson', "importid = :importid AND id > :afterid $filter", [
            'importid' => $this->job->id, 'afterid' => $afterid,
        ], 'id ASC', '*', 0, 1);
        return $plans === [] ? null : reset($plans);
    }

    /**
     * Выдаёт следующий урок как вход новой порции, не изменяя его содержимое.
     *
     * @param int $afterid Последний полностью обработанный ID урока плана.
     * @return Result Выбранный урок или завершённая операция.
     */
    private function next_lesson(int $afterid): array {
        if ($this->piece->phase === 'cleanreserve' && $this->job->mode === 'replace') {
            return $this->done();
        }
        $next = $this->find_plan($afterid);
        return $next === null ? $this->done() : $this->advanced([
            'importlessonid' => (int) $next->id,
            'inputoffset' => $afterid,
        ]);
    }

    /**
     * Подтверждает частичное удаление строк текущего урока.
     *
     * @param stdClass $plan План урока под его блокировкой.
     * @return Result Контрольная точка продолжения той же операции.
     */
    private function continue_lesson(stdClass $plan): array {
        return $this->advanced([
            'importlessonid' => (int) $plan->id,
            'inputoffset' => (int) $this->piece->inputoffset,
            'outputoffset' => (int) $this->piece->outputoffset + 1,
        ]);
    }

    /**
     * Удаляет собственное неопубликованное дерево или подтверждённо вытесненную ревизию.
     *
     * @param stdClass $plan План урока под его блокировкой.
     * @param int $rowlimit Верхняя граница числа удаляемых строк.
     * @return bool Дерево отсутствует или удалено целиком.
     */
    private function clean_tree(stdClass $plan, int $rowlimit): bool {
        global $DB;

        $published = $plan->timepublished !== null;
        if ($published && $plan->previouscontentid === null) {
            return true;
        }
        $selector = $published ? ['id' => $plan->previouscontentid] : ['importlessonid' => $plan->id];
        $content = $DB->get_record('smoothlingua_content', $selector, 'id,lessonid,version,status');
        if ($content === false) {
            return true;
        }

        $lesson = $this->owned_lesson($plan);
        if ($plan->lessonid === null || (int) $content->lessonid !== (int) $plan->lessonid
                || ($lesson !== false && (int) $lesson->currentcontentid === (int) $content->id)
                || ($published && ((int) $content->version !== (int) $plan->expectedversion || $content->status !== 'published'))
                || (!$published && !in_array($content->status, ['building', 'ready'], true))) {
            $this->reject('invalidcontentlink', 'treeowner', (int) $content->id);
        }
        return cleanup::discard_content((int) $content->id, $rowlimit);
    }

    /**
     * Разрешает постоянный урок по связи, точному ключу и курсу плана.
     *
     * @param stdClass $plan План текущего задания.
     * @return stdClass|false Урок или отсутствующая запись.
     */
    private function owned_lesson(stdClass $plan): stdClass|false {
        global $DB;

        if ($plan->lessonid === null) {
            return false;
        }
        $lesson = $DB->get_record('smoothlingua_lesson', ['id' => $plan->lessonid],
            'id,courseid,sourceid,sourcekey,currentcontentid');
        if ($lesson !== false && ($lesson->sourcekey !== $plan->sourcekey
                || ($this->job->courseid !== null && (int) $lesson->courseid !== (int) $this->job->courseid))) {
            $this->reject('lessontargetchanged', 'lessonowner', (int) $plan->id);
        }
        return $lesson;
    }

    /**
     * Запрашивает или подтверждает штатное удаление одного своего скрытого элемента.
     *
     * Worker удерживает job и managed course, а Core выполняет удаление отдельной задачей.
     *
     * @return Result Подтверждение постановки, следующая позиция обхода или конец фазы.
     */
    private function clean_stage_module(): array {
        global $DB;

        $plan = $this->find_plan((int) $this->piece->inputoffset);
        $waiting = $this->piece->cursorstate === self::NATIVE_DELETE;
        if (($waiting && ($plan === null || (int) $this->piece->importlessonid !== (int) $plan->id))
                || (!$waiting && ($this->piece->cursorstate !== null || $this->piece->importlessonid !== null
                    || (int) $this->piece->outputoffset !== 0))) {
            $this->reject('lessontargetchanged', 'stagecmreceipt', (int) $this->piece->importlessonid);
        }
        if ($plan === null) {
            return $this->done();
        }

        $courseid = (int) $this->job->courseid;
        if ($this->job->mode !== 'add' || !in_array($this->job->terminaltarget, ['failed', 'purged'], true) || $this->job->status !== 'running'
                || $plan->expectedversion !== null || $courseid <= 0 || $courseid === SITEID) {
            $this->reject('lessontargetchanged', 'stagecmowner', (int) $plan->id);
        }
        if (!deletion_fence::owns_managed_course($courseid)) {
            $this->reject('importdefer_lock', 'stagecmcourse', $courseid);
        }

        $instance = $this->stage_module_instance($plan, $courseid);
        $cmid = $this->stage_module_id($plan, $instance, $waiting);
        $cm = $cmid === null ? false : $DB->get_record('course_modules', ['id' => $cmid], 'id,course,module,instance,visible,deletioninprogress');
        if ($cm === false) {
            $this->finish_stage_module($courseid, $cmid, $instance);
            return $this->advanced(['inputoffset' => (int) $plan->id]);
        }
        $this->require_live_stage_module($plan, $cm, $instance, $courseid);
        if ($waiting) {
            $this->reject('importdefer_nativedelete', 'stagecmdelete', $cmid);
        }
        if ($plan->cmid === null) {
            $this->reject('lessontargetchanged', 'stagecmowner', (int) $plan->id);
        }
        return $this->request_stage_module($plan, $cm);
    }

    /**
     * Подтверждает пустую резервацию плана и принадлежащий ей экземпляр.
     *
     * @param stdClass $plan Неопубликованный план, создавший нативный элемент.
     * @param int $courseid Управляемый курс.
     * @return stdClass|false Собственный экземпляр или его отсутствие.
     */
    private function stage_module_instance(stdClass $plan, int $courseid): stdClass|false {
        global $DB;

        $sourceid = text_storage::decode($plan->sourceid);
        if ($sourceid === null || identity::lesson_key($sourceid) !== $plan->sourcekey) {
            $this->reject('lessontargetchanged', 'stagecmowner', (int) $plan->id);
        }
        $lesson = $this->owned_lesson($plan);
        if ($plan->lessonid === null) {
            return false;
        }
        $instance = $DB->get_record('smoothlingua', ['lessonid' => $plan->lessonid], 'id,course,deletioncmid');
        $lessonsourceid = $lesson === false ? null : text_storage::decode($lesson->sourceid);
        if (($lesson === false && $instance !== false)
                || ($lesson !== false && ($lesson->currentcontentid !== null || $lessonsourceid === null
                    || identity::fold_lesson_id($lessonsourceid) !== identity::fold_lesson_id($sourceid)))
                || ($instance !== false && (int) $instance->course !== $courseid) || $this->has_other_lesson_data($plan)) {
            $this->reject('lessontargetchanged', 'stagecmowner', (int) $plan->id);
        }
        return $instance;
    }

    /**
     * Сверяет исходный CM из плана, сохранённой постановки и держателя признака.
     *
     * @param stdClass $plan План управляемого задания.
     * @param stdClass|false $instance Собственный экземпляр, если он ещё существует.
     * @param bool $waiting Есть сохранённая постановка по этому плану.
     * @return int|null Идентификатор исходного CM или уже снятая связь.
     */
    private function stage_module_id(stdClass $plan, stdClass|false $instance, bool $waiting): ?int {
        global $DB;

        $planned = $plan->cmid === null ? null : (int) $plan->cmid;
        $marked = $instance === false || $instance->deletioncmid === null ? null : (int) $instance->deletioncmid;
        if ($instance !== false && $planned === null && $marked === null) {
            $this->reject('lessontargetchanged', 'stagecmowner', (int) $plan->id);
        }
        $cmid = $waiting ? (int) $this->piece->outputoffset : ($planned ?? $marked);
        if ($cmid === null) {
            return null;
        }
        if ($cmid <= 0 || ($planned !== null && $planned !== $cmid) || ($marked !== null && $marked !== $cmid)
                || $DB->record_exists_select('smoothlingua_imp_lesson', 'cmid = :cmid AND id <> :planid', [
                    'cmid' => $cmid, 'planid' => $plan->id,
                ]) || $DB->record_exists_select('smoothlingua', 'deletioncmid = :cmid AND id <> :instanceid', [
                    'cmid' => $cmid, 'instanceid' => $instance === false ? 0 : $instance->id,
                ])) {
            $this->reject('lessontargetchanged', 'stagecmowner', (int) $plan->id);
        }
        return $cmid;
    }

    /**
     * Проверяет, что живой CM принадлежит пустой резервации и остаётся скрытым.
     *
     * @param stdClass $plan Владеющий план.
     * @param stdClass $cm Текущая строка нативного CM.
     * @param stdClass|false $instance Собственный экземпляр, если он существует.
     * @param int $courseid Управляемый курс.
     */
    private function require_live_stage_module(stdClass $plan, stdClass $cm, stdClass|false $instance, int $courseid): void {
        global $DB;

        $moduleid = $DB->get_field('modules', 'id', ['name' => 'smoothlingua']);
        if ($instance === false || $moduleid === false || (int) $cm->course !== $courseid
                || (int) $cm->module !== (int) $moduleid || (int) $cm->instance !== (int) $instance->id
                || (int) $cm->visible !== 0) {
            $this->reject('lessontargetchanged', 'stagecmowner', (int) $plan->id);
        }
    }

    /**
     * Сохраняет квитанцию только после собственной штатной постановки.
     *
     * @param stdClass $plan Владеющий план.
     * @param stdClass $cm Подтверждённый живой элемент.
     * @return Result Ожидание удаления того же элемента.
     */
    private function request_stage_module(stdClass $plan, stdClass $cm): array {
        global $DB;

        $cmid = (int) $cm->id;
        // После аварийного завершения Core мог уже принять удаление до записи курсора.
        if ((int) $cm->deletioninprogress === 0) {
            deletion_fence::request_stage_module_deletion((int) $cm->course, $cmid);
        }
        if (!$DB->record_exists('course_modules', [
            'id' => $cmid, 'course' => $cm->course, 'module' => $cm->module, 'instance' => $cm->instance,
            'visible' => 0, 'deletioninprogress' => 1,
        ])) {
            $this->reject('importdefer_nativedelete', 'stagecmdelete', $cmid);
        }
        return $this->advanced([
            'importlessonid' => (int) $plan->id,
            'inputoffset' => (int) $this->piece->inputoffset,
            'outputoffset' => $cmid,
            'cursorstate' => self::NATIVE_DELETE,
        ]);
    }

    /**
     * Подтверждает исчезновение нативного контекста и снимает оставшийся экземпляр.
     *
     * @param int $courseid Управляемый курс.
     * @param int|null $cmid Идентификатор отсутствующего нативного CM.
     * @param stdClass|false $instance Собственный экземпляр, если он ещё существует.
     */
    private function finish_stage_module(int $courseid, ?int $cmid, stdClass|false $instance): void {
        global $DB;

        if ($cmid !== null && $DB->record_exists('context', ['contextlevel' => module::LEVEL, 'instanceid' => $cmid])) {
            $this->reject('importdefer_nativedelete', 'stagecmdelete', $cmid);
        }
        if ($instance === false) {
            return;
        }
        $instanceid = (int) $instance->id;
        if ($cmid === null) {
            throw new coding_exception('Missing original course module ID for staged instance');
        }
        if (!cleanup::finish_deleted_module($courseid, $cmid, $instanceid)) {
            $this->reject('importdefer_nativedelete', 'stagecmdelete', $cmid);
        }
    }

    /**
     * Проверяет данные, при которых элемент уже нельзя считать пустым.
     *
     * @param stdClass $plan План проверенного элемента.
     * @return bool Есть дерево, другой план или сохранённая учебная история.
     */
    private function has_other_lesson_data(stdClass $plan): bool {
        global $DB;

        $params = ['lessonid' => $plan->lessonid];
        return $DB->record_exists('smoothlingua_content', $params)
            || $DB->record_exists_select('smoothlingua_imp_lesson', 'lessonid = :lessonid AND id <> :planid', $params + [
                'planid' => $plan->id,
            ])
            || cleanup::has_teaching_records((int) $plan->lessonid);
    }

    /**
     * Подтверждает или удаляет очередную системную копию опубликованного вложения.
     *
     * @param stdClass $plan Опубликованный план текущего задания под блокировкой урока.
     * @return Result Продолжение по вложениям или следующему уроку.
     */
    private function clean_asset(stdClass $plan): array {
        global $DB;

        // Устаревшая запись постоянной области не подтверждает наличие независимой копии.
        $DB->mark_tables_for_primary(
            'smoothlingua_asset',
            'smoothlingua_data',
            'smoothlingua_nodecontent',
            'smoothlingua_content',
            'smoothlingua_imp_lesson',
            'smoothlingua_import',
            'smoothlingua_lesson',
            'smoothlingua',
            'course_modules',
            'modules',
            'context',
            'files',
            'files_reference',
        );
        $afterid = (int) $this->piece->outputoffset;
        $assetid = $this->next_asset_id($plan, $afterid);
        if ($assetid !== null && (int) $this->piece->assetid === $assetid) {
            cleanup::discard_staged_asset($assetid);
            $afterid = $assetid;
            $assetid = $this->next_asset_id($plan, $afterid);
        }
        if ($assetid === null) {
            return $this->next_lesson((int) $plan->id);
        }

        return $this->advanced([
            'importlessonid' => (int) $plan->id,
            'assetid' => $assetid,
            'inputoffset' => (int) $this->piece->inputoffset,
            'outputoffset' => $afterid,
        ]);
    }

    /**
     * Находит одну запись вложения по цепочке данных собственного опубликованного дерева.
     *
     * @param stdClass $plan План текущего задания.
     * @param int $afterid Последний ID с подтверждённым удалением системной копии.
     * @return int|null ID следующего вложения или конец обхода.
     */
    private function next_asset_id(stdClass $plan, int $afterid): ?int {
        global $DB;

        $sql = "SELECT a.id
                  FROM {smoothlingua_content} c
                  JOIN {smoothlingua_nodecontent} n ON n.contentid = c.id
                  JOIN {smoothlingua_data} d ON d.nodecontentid = n.id
                  JOIN {smoothlingua_asset} a ON a.dataid = d.id
                 WHERE c.importlessonid = :planid AND c.lessonid = :lessonid AND c.status = :published AND a.id > :afterid
              ORDER BY a.id ASC";
        $assets = $DB->get_records_sql($sql, [
            'planid' => $plan->id,
            'lessonid' => $plan->lessonid,
            'published' => 'published',
            'afterid' => $afterid,
        ], 0, 1);
        return $assets === [] ? null : (int) reset($assets)->id;
    }

    /**
     * Удаляет рабочие файлы только под локатором текущего задания.
     *
     * @return Result Подтверждение удаления, перенос или переход к ZIP.
     */
    private function clean_spool(): array {
        $path = workspace_path::job((int) $this->job->id);
        $reader = new package_reader($path, $this->profile);
        return match ($reader->cleanup($this->deadlinens)) {
            'done' => $this->done(),
            'advanced' => $this->advanced(['outputoffset' => (int) $this->piece->outputoffset + 1]),
            'deferred' => $this->deferred(),
        };
    }

    /**
     * Удаляет системный ZIP по области и ID задания.
     *
     * @return Result Переход к отдельному подтверждению итога.
     */
    private function clean_zip(): array {
        global $DB;

        $storage = get_file_storage();
        $contextid = system::instance()->id;
        $importid = (int) $this->job->id;
        $DB->mark_tables_for_primary('files', 'files_reference');
        $storage->delete_area_files($contextid, 'mod_smoothlingua', 'importzip', $importid);
        if ($storage->get_area_files($contextid, 'mod_smoothlingua', 'importzip', $importid, '', true, 0, 0, 1) !== []) {
            $this->reject('importio', 'zipdelete', $importid);
        }
        return $this->done();
    }

    /**
     * Проверяет рубеж уборки, факты публикации и порядок перед подтверждением итога.
     *
     * @return Result Завершение задания для workflow.
     */
    private function finish(): array {
        global $DB;

        if ((int) $this->job->timecleaned <= 0) {
            $this->reject('importio', 'cleanupunconfirmed', (int) $this->job->id);
        }
        if ($this->job->terminaltarget !== 'done') {
            return $this->done();
        }

        $params = ['importid' => $this->job->id];
        if (!in_array($this->job->mode, ['add', 'replace'], true)
                || !$DB->record_exists('smoothlingua_imp_lesson', $params)
                || $DB->record_exists_select('smoothlingua_imp_lesson',
                    'importid = :importid AND (timeprepared IS NULL OR timepublished IS NULL)', $params)) {
            $this->reject('importworkspacemissing', 'publicationunconfirmed', (int) $this->job->id);
        }
        if ($this->job->mode === 'add' && $DB->record_exists_select('smoothlingua_imp_scope',
                'importid = :importid AND (status <> :ordered OR sectionid IS NULL)', $params + ['ordered' => 'ordered'])) {
            $this->reject('placementchanged', 'orderunconfirmed', (int) $this->job->id);
        }
        if ((int) $this->job->createdcourse === 1) {
            $this->finish_course();
        }
        return $this->done();
    }

    /**
     * Проверяет нынешние свойства курса, выбранной категории и право автора на показ.
     */
    private function finish_course(): void {
        global $DB, $CFG;

        $courseid = (int) $this->job->courseid;
        $course = $DB->get_record('course', ['id' => $courseid]);
        $categoryid = (int) $this->job->newcategoryid;
        $category = $DB->get_record('course_categories', ['id' => $categoryid], 'id,visible');
        if ($courseid <= 0 || $courseid === SITEID || $course === false || $course->format !== 'topics'
                || !empty($course->deletioninprogress) || $category === false || (int) $course->category !== $categoryid
                || coursecat::instance($categoryid, IGNORE_MISSING) === false
                || !in_array($this->job->coursevisible, [0, 1, '0', '1'], true)) {
            $this->reject('coursetargetchanged', 'coursevisibilitytarget', $courseid);
        }
        $userid = (int) $this->job->userid;
        if (!core_course_category::can_view_category($category, $userid)) {
            $this->reject('importpermissiondenied', 'coursecategoryaccess', $categoryid);
        }

        // Изменение из нашей порции и терминальный итог фиксируются общим коммитом.
        if ((int) $course->visible !== 0) {
            $this->reject('coursevisibilitychanged', 'coursealreadyvisible', $courseid);
        }
        if ((int) $this->job->coursevisible === 0) {
            return;
        }
        if ((int) $category->visible !== 1) {
            $this->reject('coursevisibilitychanged', 'coursecategoryhidden', $categoryid);
        }
        require_capability('moodle/course:visibility', course_context::instance($courseid), $userid);
        require_once($CFG->dirroot . '/course/lib.php');
        if (!course_change_visibility($courseid, true) || (int) $DB->get_field('course', 'visible', ['id' => $courseid]) !== 1) {
            $this->reject('coursevisibilitychanged', 'coursevisibilityrejected', $courseid);
        }
    }

    /**
     * Возвращает продолжение этой же операции с подтверждённым прогрессом.
     *
     * @param array $position Обновлённые поля контрольной точки.
     * @return Result Полная контрольная точка для worker.
     */
    private function advanced(array $position): array {
        return ['status' => 'advanced', 'nextphase' => $this->piece->phase] + $position + self::INITIAL;
    }

    /**
     * Переносит порцию с исходной контрольной точкой.
     *
     * @return Result Полная контрольная точка для worker.
     */
    private function deferred(): array {
        $position = self::INITIAL;
        foreach (array_keys($position) as $field) {
            $value = $this->piece->$field;
            $position[$field] = $value === null || $field === 'cursorstate' ? $value : (int) $value;
        }
        return ['status' => 'deferred', 'nextphase' => $this->piece->phase] + $position;
    }

    /**
     * Начинает очередную операцию с чистой контрольной точкой.
     *
     * @return Result Следующая операция или подтверждение последней.
     */
    private function done(): array {
        return ['status' => 'done', 'nextphase' => self::NEXT[$this->piece->phase]] + self::INITIAL;
    }

    /**
     * Передаёт worker безопасную диагностику отказавшей операции.
     *
     * @param string $code Локализуемый код ошибки.
     * @param string $reason Машинная причина отказа.
     * @param int $subjectid ID проверяемого объекта.
     */
    private function reject(string $code, string $reason, int $subjectid): never {
        throw new moodle_exception($code, 'mod_smoothlingua', '', [
            'operation' => $this->piece->phase, 'reason' => $reason, 'subjectid' => $subjectid,
        ]);
    }
}
