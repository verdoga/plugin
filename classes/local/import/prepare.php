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
use core\context\system;
use mod_smoothlingua\local\content\multifill_preparation;
use mod_smoothlingua\local\content\publication;
use mod_smoothlingua\local\content\revision_format;
use mod_smoothlingua\local\content\staging;
use mod_smoothlingua\local\content\text_storage;
use moodle_exception;
use stdClass;
use stored_file;

/**
 * Выполняет одну порцию проверки, подготовки или публикации пакета.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @phpstan-type Position array{planscopeid:?int,importlessonid:?int,nodecontentid:?int,dataid:?int,assetid:?int,
 *     assetstart:?int,assetend:?int,inputoffset:int,outputoffset:int,cursorstate:?string,snapshotpieceid:?int}
 * @phpstan-type Result array{status:'advanced'|'deferred'|'done',nextphase:?string,planscopeid:?int,importlessonid:?int,
 *     nodecontentid:?int,dataid:?int,assetid:?int,assetstart:?int,assetend:?int,inputoffset:int,outputoffset:int,
 *     cursorstate:?string,snapshotpieceid:?int}
 * @phpstan-type Cursor array{inputoffset:int,outputoffset:int,cursorstate:?string,snapshotpieceid:?int,done:bool}
 * @phpstan-type MultifillPoint array{cursorstate:?string,nodecontentid:?int,dataid:?int,inputoffset:int,outputoffset:int}
 */
final class prepare {
    /** @var Position Начало новой операции без выбранного ресурса. */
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

    /** @var MultifillPoint Начало обработки multifill после подтверждения конца урока. */
    private const array MULTIFILL_INITIAL = [
        'cursorstate' => null,
        'nodecontentid' => null,
        'dataid' => null,
        'inputoffset' => 0,
        'outputoffset' => 0,
    ];

    /** @var int Поддерживаемый тип обычного файла в режиме lstat. */
    private const int REGULAR_FILE = 0100000;

    /** @var int Маска типа файла в режиме lstat. */
    private const int FILE_TYPE = 0170000;

    /**
     * Сохраняет вход операции на время одного вызова.
     *
     * @param stdClass $job Активное задание под job lock.
     * @param stdClass $piece Допущенная порция.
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
     * Выполняет допущенную worker порцию и возвращает точку для подтверждения.
     *
     * Worker удерживает требуемые блокировки и транзакцию для связанных записей.
     * Файловые порции вызываются без внешней транзакции.
     *
     * @param int $pieceid Идентификатор допущенной порции.
     * @param int $deadlinens Абсолютный рабочий дедлайн в наносекундах.
     * @return Result Ход выполнения и поля контрольной точки из B §5.
     */
    public static function step(int $pieceid, int $deadlinens): array {
        global $DB;

        $piece = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);
        $job = $DB->get_record('smoothlingua_import', ['id' => $piece->importid], '*', MUST_EXIST);
        return (new self($job, $piece, $deadlinens, deadline::profile()))->execute();
    }

    /**
     * Маршрутизирует только операции проверки, планирования, подготовки и публикации.
     *
     * @return Result Контрольная точка для worker.
     */
    private function execute(): array {
        return match ($this->piece->phase) {
            'copyzip', 'zipindex' => $this->scan_archive(),
            'extractmanifest', 'extractlesson' => $this->extract_json(),
            'buildplan' => $this->build_plan(),
            'manifest' => $this->ingest_plan(),
            'coursechoice' => $this->choose_course(),
            'classify' => $this->classify(),
            'scopetitles' => $this->check_scope_titles(),
            'createcourse' => $this->create_course(),
            'scopechoice' => $this->choose_scope(),
            'lessonindex', 'lessonvalidate' => $this->validate_lesson(),
            'lessonbegin' => $this->reserve_lesson(),
            'lessonemit' => $this->emit_lesson(),
            'decodeasset', 'storeasset' => $this->process_asset(),
            'lessonready' => $this->ready_lesson(),
            'coursepreflight' => $this->preflight_course(),
            'placescope' => $this->place_scope(),
            'stagecm' => $this->stage_module(),
            'copyasset' => $this->copy_asset(),
            'switchlesson' => $this->switch_lesson(),
            'orderscope' => $this->order_scope(),
            default => throw new coding_exception('Unknown import preparation operation'),
        };
    }

    /**
     * Копирует ZIP порциями и проверяет его каталог до извлечения JSON.
     *
     * @return Result Позиция чтения или переход к следующей операции.
     */
    private function scan_archive(): array {
        $copy = $this->piece->phase === 'copyzip';
        $reader = new package_reader($this->workdir($copy), $this->profile);
        $cursor = $this->cursor();
        if (!$copy) {
            return $this->continue_stream($reader->index_zip($cursor, $this->deadlinens), 'extractmanifest');
        }

        // Метка формата остаётся в порции B, файловая копия использует прежний курсор A.
        $multifill = $cursor['cursorstate'] === multifill_preparation::IMPORT_CURSOR;
        if ($multifill) {
            $cursor['cursorstate'] = $cursor['inputoffset'] === 0 ? null : 'copy';
        }
        $checkpoint = $reader->copy_zip($this->archive(), $cursor, $this->deadlinens);
        if ($multifill && $checkpoint['status'] !== 'deferred') {
            $checkpoint['cursorstate'] = multifill_preparation::IMPORT_CURSOR;
        }
        return $this->continue_stream($checkpoint, 'zipindex');
    }

    /**
     * Разрешает неизменяемый внутренний ZIP текущего задания через File API.
     *
     * @return stored_file Запись из системной файловой области.
     */
    private function archive(): stored_file {
        $archive = get_file_storage()->get_file(
            system::instance()->id,
            'mod_smoothlingua',
            'importzip',
            (int) $this->job->id,
            '/',
            $this->job->zipname,
        );
        if ($archive === false || $archive->is_directory() || $archive->is_external_file()
                || $archive->get_referencefileid() !== null || $archive->get_filename() !== $this->job->zipname
                || (int) $archive->get_filesize() !== (int) $this->job->zipbytes) {
            $this->missing('archive');
        }
        return $archive;
    }

    /**
     * Извлекает проверенную запись и закрепляет локатор запечатанного урока.
     *
     * @return Result Отсрочка или переход к проверке содержимого.
     */
    private function extract_json(): array {
        $manifest = $this->piece->phase === 'extractmanifest';
        $lesson = $manifest ? null : $this->selected_lesson();
        $workdir = $this->workdir();
        $reader = new package_reader($workdir, $this->profile);
        $path = $reader->extract_json($lesson->entryname ?? 'manifest.json', $this->deadlinens);
        if ($path === null) {
            return $this->deferred();
        }
        if ($lesson === null) {
            return $this->result('done', 'buildplan');
        }

        $relative = substr($path, strlen($workdir) + 1);
        $pattern = '~\Alessons/(0|[1-9][0-9]*)/lesson\.json\z~';
        if (!str_starts_with($path, $workdir . '/') || preg_match($pattern, $relative, $match) !== 1
                || (int) $match[1] >= $this->profile['maxentries']) {
            $this->missing('lessonpath');
        }
        return $this->result('done', 'lessonindex', $this->lesson_position($lesson) + [
            'inputoffset' => (int) $match[1],
            'outputoffset' => $this->sealed_size($path),
        ]);
    }

    /**
     * Формирует запечатанный план и закрепляет его полную длину.
     *
     * @return Result Запечатанный план либо отсрочка.
     */
    private function build_plan(): array {
        $workdir = $this->workdir();
        $reader = new manifest_reader(new schema_validator($this->profile), $this->profile);
        if (!$reader->build_plan($workdir . '/manifest.json', $workdir . '/zip-index.ndjson', $this->deadlinens)) {
            return $this->deferred();
        }
        return $this->result('done', 'manifest', [
            'outputoffset' => $this->sealed_size($workdir . '/manifest-plan.ndjson'),
            'cursorstate' => 'plan',
        ]);
    }

    /**
     * Сверяет длину всего плана и переносит ограниченную группу строк в DML.
     *
     * @return Result Строчный офсет и количество записей или начало выбора.
     */
    private function ingest_plan(): array {
        $sealed = $this->completed_piece('buildplan');
        $path = $this->workdir() . '/manifest-plan.ndjson';
        $offset = (int) $this->piece->inputoffset;
        $bytes = (int) $sealed->outputoffset;
        if ($bytes <= 0 || $sealed->cursorstate !== 'plan' || $this->sealed_size($path) !== $bytes || $offset > $bytes) {
            $this->missing('planbytes');
        }
        $reader = new manifest_reader(new schema_validator($this->profile), $this->profile);
        $batch = $reader->read_plan($path, $offset, $this->deadlinens);
        if ($batch['status'] === 'deferred') {
            return $this->deferred();
        }
        if ($batch['records'] !== []) {
            plan::ingest((int) $this->job->id, $batch['records']);
        }
        return $this->result($batch['status'], $batch['done'] ? 'coursechoice' : 'manifest', [
            'inputoffset' => $batch['offset'],
            'outputoffset' => (int) $this->piece->outputoffset + count($batch['records']),
            'cursorstate' => 'plan',
        ]);
    }

    /**
     * Разрешает курс или оставляет задание у подтверждаемой формы выбора.
     *
     * @return Result Ожидание формы или начало классификации пакета.
     */
    private function choose_course(): array {
        global $DB;

        $importid = (int) $this->job->id;
        choices::resolve_course($importid);
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid], 'id,courseid,pendingaction', MUST_EXIST);
        if (in_array($job->pendingaction, ['course', 'createcourse'], true)) {
            return $this->result('done', null);
        }
        if ($job->pendingaction !== null || (int) $job->courseid <= 0) {
            throw new coding_exception('Course resolution returned no choice or target');
        }
        return $this->result('done', 'classify');
    }

    /**
     * Определяет общий режим, сохраняя только завершённую часть прохода.
     *
     * @return Result Курсор классификации или начало следующего этапа плана.
     */
    private function classify(): array {
        global $DB;

        $importid = (int) $this->job->id;
        $batch = plan::classify($importid, (int) $this->piece->inputoffset, $this->piece->cursorstate, $this->deadlinens);
        if ($batch['status'] === 'deferred') {
            return $this->deferred();
        }
        if ($batch['status'] === 'reservation' && $batch['processed'] === 0) {
            throw new moodle_exception('reservationbusy', 'mod_smoothlingua');
        }
        $progress = [
            'inputoffset' => $batch['afterid'],
            'outputoffset' => (int) $this->piece->outputoffset + $batch['processed'],
            'cursorstate' => $batch['detectedmode'],
        ];
        if ($batch['status'] !== 'done') {
            return $this->result('advanced', 'classify', $progress);
        }
        $mode = $batch['detectedmode'];
        if (!in_array($mode, ['add', 'replace'], true)) {
            throw new coding_exception('Import classification returned no mode');
        }
        $DB->set_field('smoothlingua_import', 'mode', $mode, ['id' => $importid]);
        return $mode === 'add'
            ? $this->result('done', 'scopetitles', $progress)
            : array_replace($this->first_lesson('extractlesson'), $progress);
    }

    /**
     * Проверяет имена входных мест добавления до создания курса и выбора размещения.
     *
     * @return Result Начало подходящей операции или отсрочка.
     */
    private function check_scope_titles(): array {
        return match (plan::check_scope_titles((int) $this->job->id, $this->deadlinens)) {
            'deferred' => $this->deferred(),
            'done' => $this->job->courseid === null
                ? $this->result('done', 'createcourse')
                : $this->first_scope('scopechoice'),
            default => throw new coding_exception('Invalid scope title check result'),
        };
    }

    /**
     * Создаёт подтверждённый скрытый курс или получает свежую допустимую цель.
     *
     * @return Result Начало выбора размещения.
     */
    private function create_course(): array {
        if (choices::create_course((int) $this->job->id) <= 0) {
            throw new coding_exception('Course creation returned no target');
        }
        return $this->first_scope('scopechoice');
    }

    /**
     * Разрешает одно место плана в порядке родительских связей и манифеста.
     *
     * @return Result Ожидание выбранного места или продолжение планирования.
     */
    private function choose_scope(): array {
        global $DB;

        $scope = $this->piece->planscopeid === null ? $this->next_scope() : $this->selected_scope();
        if ($scope === null) {
            $this->missing('scope');
        }
        placement::resolve((int) $scope->id);
        $pending = $DB->get_field('smoothlingua_import', 'pendingaction', ['id' => $this->job->id], MUST_EXIST);
        if ($pending === 'root' || $pending === 'scope') {
            return $this->result('done', null, ['planscopeid' => (int) $scope->id]);
        }
        if ($pending !== null || !$DB->record_exists('smoothlingua_imp_scope', ['id' => $scope->id, 'status' => 'resolved'])) {
            throw new coding_exception('Scope resolution returned no choice or resolved target');
        }
        $next = $this->next_scope((int) $scope->sortindex);
        return $next === null ? $this->first_lesson('extractlesson') : $this->scope_result('scopechoice', $next);
    }

    /**
     * Строит индекс и сверяет документ с точными значениями из манифеста.
     *
     * @return Result Точка индекса или проверки, следующий урок или начало резерваций.
     */
    private function validate_lesson(): array {
        $lesson = $this->selected_lesson();
        $path = $this->lesson_path($lesson);
        $cursor = $this->cursor();
        $pieceid = (int) $this->piece->id;
        $this->require_snapshot($lesson, $cursor['snapshotpieceid']);
        if ($this->piece->phase === 'lessonindex') {
            $checkpoint = json_document::index($path, $this->profile, $cursor, $pieceid, $this->deadlinens);
            return $this->continue_stream($checkpoint, 'lessonvalidate', $this->lesson_position($lesson));
        }
        $checkpoint = $this->lesson_reader()->validate(
            $path,
            $this->lesson_metadata($lesson),
            $cursor,
            $pieceid,
            $this->deadlinens,
        );
        if ($checkpoint['status'] !== 'done') {
            return $this->continue_stream($checkpoint, 'lessonvalidate', $this->lesson_position($lesson));
        }
        if (($checkpoint['formatversion'] ?? null) !== '1.0') {
            throw new coding_exception('Validated lesson returned an unsupported format');
        }
        $next = $this->next_lesson($lesson);
        if ($next !== null) {
            return $this->result('done', 'extractlesson', $this->lesson_position($next));
        }
        $first = $this->next_reservation();
        if ($first === null) {
            $this->missing('reservationorder');
        }
        return $this->result('done', 'lessonbegin', $this->lesson_position($first));
    }

    /**
     * Восстанавливает точное представление плановых метаданных для проверки A.
     *
     * @param stdClass $lesson Урок плана данного задания.
     * @return array{sourceid:string,entryname:string,version:int,title:string,subtitle:?string,linecount:int,
     *     sourcecreatedat:string} Проверяемые поля манифеста.
     */
    private function lesson_metadata(stdClass $lesson): array {
        return [
            'sourceid' => text_storage::decode($lesson->sourceid),
            'entryname' => $lesson->entryname,
            'version' => (int) $lesson->version,
            'title' => text_storage::decode($lesson->title),
            'subtitle' => text_storage::decode($lesson->subtitle),
            'linecount' => (int) $lesson->linecount,
            'sourcecreatedat' => $lesson->sourcecreatedat,
        ];
    }

    /**
     * Резервирует одну проверенную ревизию до начала записи деревьев.
     *
     * @return Result Следующая резервация или первый урок для записи.
     */
    private function reserve_lesson(): array {
        global $DB;

        $lesson = $this->selected_lesson();
        staging::begin((int) $lesson->id, '1.0', $this->render_format());
        $DB->set_field('smoothlingua_imp_lesson', 'status', 'building', ['id' => $lesson->id]);
        $next = $this->next_reservation($lesson->sourcekey);
        if ($next !== null) {
            return $this->result('done', 'lessonbegin', $this->lesson_position($next));
        }
        if ($DB->record_exists_select('smoothlingua_imp_lesson', "importid = :importid AND status <> 'building'", [
            'importid' => $this->job->id,
        ])) {
            $this->missing('reservationorder');
        }
        return $this->first_lesson('lessonemit');
    }

    /**
     * Записывает ограниченную группу событий и согласует позицию A с идентификаторами C.
     *
     * @return Result Обновлённая позиция дерева, файловая развилка или подтверждённый EOF.
     */
    private function emit_lesson(): array {
        $lesson = $this->selected_lesson();
        $contentid = $this->content_id($lesson);
        $cursor = $this->cursor();
        $this->require_snapshot($lesson, $cursor['snapshotpieceid']);
        $this->check_tree_position($contentid, $this->position($this->piece));
        $event = $this->lesson_reader()->read_records(
            $this->lesson_path($lesson),
            $cursor,
            (int) $this->piece->id,
            $this->deadlinens,
        );
        if ($event['status'] === 'deferred') {
            return $this->deferred();
        }
        $position = staging::append((int) $lesson->id, $contentid, $event['records'], $event['position']);
        $asset = $event['asset'];
        $this->check_emitted_position($event, $position, $contentid);
        $phase = $asset !== null ? 'decodeasset' : ($event['status'] === 'done' ? 'lessonready' : 'lessonemit');
        return $this->result($event['status'], $phase, $this->lesson_position($lesson) + $position + [
            'assetstart' => $asset['start'] ?? null,
            'assetend' => $asset['end'] ?? null,
        ] + $this->stream_position($event));
    }

    /**
     * Проверяет совпадение текущих координат разбора и материализованного дерева.
     *
     * @param array $event Результат ограниченной выдачи A.
     * @param array{assetid:?int,nodecontentid:?int,dataid:?int} $position Разрешённые C связи.
     * @param int $contentid Подготавливаемое дерево урока.
     */
    private function check_emitted_position(array $event, array $position, int $contentid): void {
        $asset = $event['asset'];
        $coordinates = $event['position'];
        if (($coordinates === null) !== ($position['nodecontentid'] === null)
                || (($coordinates['datasortindex'] ?? null) === null) !== ($position['dataid'] === null)
                || ($asset === null) !== ($position['assetid'] === null)) {
            $this->missing('emitposition');
        }
        if ($asset !== null) {
            $last = $event['records'][array_key_last($event['records'])] ?? null;
            if ($event['status'] !== 'advanced' || ($last['kind'] ?? null) !== 'asset' || $event['snapshotpieceid'] === null
                    || $coordinates === null || $asset['start'] < 0 || $asset['end'] - $asset['start'] < 2) {
                $this->missing('assetposition');
            }
            foreach (['pagesortindex', 'nodesortindex', 'datasortindex'] as $coordinate) {
                if ($last[$coordinate] !== $coordinates[$coordinate]) {
                    $this->missing('assetposition');
                }
            }
        }
        $this->check_tree_position($contentid, $position);
    }

    /**
     * Декодирует медиа порциями или подтверждает запечатанный файл в Moodle.
     *
     * @return Result Позиция декодирования или исходная точка выдачи после записи файла.
     */
    private function process_asset(): array {
        $lesson = $this->selected_lesson();
        $position = $this->position($this->piece);
        $emit = $this->asset_origin($lesson, $position);
        $this->check_tree_position($this->content_id($lesson), $position);
        $store = $this->piece->phase === 'storeasset';
        $cursor = $this->cursor();
        $cursor['snapshotpieceid'] = (int) $emit->snapshotpieceid;
        $cursor['done'] = $store;
        $checkpoint = $this->lesson_reader()->decode_asset(
            $this->lesson_path($lesson), $position['assetid'], $position['assetstart'], $position['assetend'],
            $cursor, $this->deadlinens,
        );
        if ($checkpoint['status'] === 'deferred') {
            return $this->deferred();
        }
        if (!$store) {
            $phase = $checkpoint['status'] === 'done' ? 'storeasset' : 'decodeasset';
            $stream = $this->stream_position($checkpoint);
            $stream['snapshotpieceid'] = (int) $emit->snapshotpieceid;
            return $this->result($checkpoint['status'], $phase, $stream + $position);
        }
        if ($checkpoint['status'] !== 'done' || $checkpoint['decodedbytes'] !== $cursor['outputoffset']) {
            $this->missing('decodedasset');
        }
        staging::store_asset($position['assetid'], $checkpoint['decodedpath'], $checkpoint['decodedbytes']);
        return $this->result('done', 'lessonemit', $this->position($emit));
    }

    /**
     * Находит подтверждённую файловую развилку и сверяет принадлежность её полей.
     *
     * @param stdClass $lesson Урок данного задания.
     * @param Position $position Позиция декодирования или записи файла.
     * @return stdClass Подтверждённая порция выдачи для этого медиа.
     */
    private function asset_origin(stdClass $lesson, array $position): stdClass {
        if ($position['assetid'] === null || $position['assetstart'] === null || $position['assetend'] === null
                || $position['nodecontentid'] === null || $position['dataid'] === null
                || $position['assetstart'] < 0 || $position['assetend'] - $position['assetstart'] < 2
                || $position['inputoffset'] <= $position['assetstart'] || $position['inputoffset'] > $position['assetend']) {
            $this->missing('assetorigin');
        }
        $emit = $this->completed_piece('lessonemit', (int) $lesson->id, $position['assetid']);
        $origin = $this->position($emit);
        foreach (['planscopeid', 'nodecontentid', 'dataid', 'assetstart', 'assetend'] as $key) {
            if ($origin[$key] !== $position[$key]) {
                $this->missing('assetorigin');
            }
        }
        if ($origin['snapshotpieceid'] !== (int) $emit->id
                || ($position['snapshotpieceid'] !== null && $position['snapshotpieceid'] !== $origin['snapshotpieceid'])) {
            $this->missing('assetsnapshot');
        }
        return $emit;
    }

    /**
     * Подтверждает готовый урок и проверяет барьер всего пакета перед курсовыми действиями.
     *
     * @return Result Следующий урок или предварительная проверка публикации.
     */
    private function ready_lesson(): array {
        global $DB;

        $lesson = $this->selected_lesson();
        $multifill = $this->render_format() === revision_format::MULTIFILL;
        $contentid = $this->content_id($lesson, building: $multifill);
        if ($multifill) {
            $result = $this->prepare_multifill($lesson, $contentid);
            if ($result !== null) {
                return $result;
            }
        }
        staging::mark_ready($contentid);
        $DB->update_record('smoothlingua_imp_lesson', [
            'id' => $lesson->id,
            'status' => 'ready',
            'timeprepared' => $lesson->timeprepared ?? time(),
        ]);
        $next = $this->next_lesson($lesson);
        if ($next !== null) {
            return $this->result('done', 'lessonemit', $this->lesson_position($next));
        }
        $this->require_all_lessons('timeprepared');
        return $this->result('done', 'coursepreflight');
    }

    /**
     * Определяет формат ревизии по первой подтверждённой порции копирования архива.
     *
     * @return revision_format Формат для резервации и подготовки уроков задания.
     */
    private function render_format(): revision_format {
        global $DB;

        $cursorstate = $DB->get_field('smoothlingua_imp_piece', 'cursorstate', [
            'importid' => $this->job->id, 'sortindex' => 1, 'phase' => 'copyzip', 'status' => 'done',
        ]);
        return $cursorstate === multifill_preparation::IMPORT_CURSOR ? revision_format::MULTIFILL : revision_format::LEGACY;
    }

    /**
     * Продвигает нормализацию multifill в принадлежащем уроку дереве.
     *
     * @param stdClass $lesson Выбранный урок плана.
     * @param int $contentid Дерево этого урока в состоянии building.
     * @return Result|null Продолжение, отсрочка или NULL при завершении нормализации.
     */
    private function prepare_multifill(stdClass $lesson, int $contentid): ?array {
        $position = $this->position($this->piece);
        if ($position['assetid'] !== null || $position['assetstart'] !== null || $position['assetend'] !== null) {
            $this->missing('assetposition');
        }
        if ($position['cursorstate'] === 'records') {
            if (!$this->confirm_lesson_eof($lesson, $position)) {
                return $this->deferred();
            }
            $checkpoint = self::MULTIFILL_INITIAL;
        } else {
            if ($position['snapshotpieceid'] !== null || !str_starts_with($position['cursorstate'] ?? '', 'mf-')) {
                $this->missing('snapshot');
            }
            $checkpoint = array_replace(self::MULTIFILL_INITIAL, array_intersect_key($position, self::MULTIFILL_INITIAL));
        }

        $result = multifill_preparation::advance((int) $lesson->id, $contentid, $checkpoint, $this->profile, $this->deadlinens);
        return match ($result['status']) {
            'deferred' => $this->deferred(),
            'advanced' => $this->result(
                'advanced',
                'lessonready',
                $this->lesson_position($lesson) + array_intersect_key($result, self::MULTIFILL_INITIAL),
            ),
            'done' => null,
            default => throw new coding_exception('Invalid multifill preparation result'),
        };
    }

    /**
     * Перепроверяет подтверждённый конец обхода урока в БД и файловом снимке A.
     *
     * @param stdClass $lesson Выбранный урок плана.
     * @param Position $position Вход из последней порции lessonemit.
     * @return bool Подтверждён ли конец обхода в пределах текущего бюджета.
     */
    private function confirm_lesson_eof(stdClass $lesson, array $position): bool {
        if ($position['snapshotpieceid'] === null || $position['nodecontentid'] !== null || $position['dataid'] !== null) {
            $this->missing('snapshot');
        }
        $this->require_snapshot($lesson, $position['snapshotpieceid'], eof: true);
        $proof = $this->lesson_reader()->read_records(
            $this->lesson_path($lesson),
            $this->stream_position($position) + ['done' => true],
            (int) $this->piece->id,
            $this->deadlinens,
        );
        if ($proof['status'] === 'deferred') {
            return false;
        }
        if ($proof['status'] !== 'done' || !$proof['done'] || $proof['records'] !== []
                || $proof['asset'] !== null || $proof['position'] !== null) {
            $this->missing('snapshot');
        }
        return true;
    }

    /**
     * Проверяет готовность пакета и допустимость объёма штатных действий курса.
     *
     * @return Result Отсрочка либо первый ресурс публикации.
     */
    private function preflight_course(): array {
        $this->require_all_lessons('timeprepared');
        return match (placement::preflight((int) $this->job->id, $this->deadlinens)) {
            'deferred' => $this->deferred(),
            'done' => $this->job->mode === 'add' ? $this->first_scope('placescope') : $this->first_lesson('stagecm'),
            default => throw new coding_exception('Invalid course preflight result'),
        };
    }

    /**
     * Материализует одно уже разрешённое место добавления под блокировкой курса.
     *
     * @return Result Следующее место или первый модуль.
     */
    private function place_scope(): array {
        $this->require_all_lessons('timeprepared');
        $scope = $this->selected_scope();
        placement::materialize((int) $scope->id);
        $next = $this->next_scope((int) $scope->sortindex);
        return $next === null ? $this->first_lesson('stagecm') : $this->scope_result('placescope', $next);
    }

    /**
     * Подготавливает штатный элемент одного урока и выбирает файловую ветку.
     *
     * @return Result Копирование медиа или переключение указателя.
     */
    private function stage_module(): array {
        $this->require_all_lessons('timeprepared');
        $lesson = $this->selected_lesson();
        publisher::stage_module((int) $lesson->id);
        $phase = $this->next_asset_id($this->content_id($lesson)) === null ? 'switchlesson' : 'copyasset';
        return $this->result('done', $phase, $this->lesson_position($lesson));
    }

    /**
     * Копирует одно принадлежащее готовому дереву медиа отдельной операцией File API.
     *
     * @return Result Последний подтверждённый файл или готовность к переключению.
     */
    private function copy_asset(): array {
        $lesson = $this->selected_lesson();
        $contentid = $this->content_id($lesson);
        $assetid = $this->next_asset_id($contentid, (int) $this->piece->inputoffset);
        if ($assetid === null || (int) $lesson->cmid <= 0) {
            $this->missing('publishasset');
        }
        publication::copy_asset($assetid, (int) $lesson->cmid);
        $last = $this->next_asset_id($contentid, $assetid) === null;
        return $this->result($last ? 'done' : 'advanced', $last ? 'switchlesson' : 'copyasset', $this->lesson_position($lesson) + [
            'assetid' => $assetid,
            'inputoffset' => $assetid,
            'outputoffset' => (int) $this->piece->outputoffset + 1,
        ]);
    }

    /**
     * Переключает один готовый урок и начинает порядок только после всех публикаций.
     *
     * @return Result Следующий урок, порядок добавления или очистка.
     */
    private function switch_lesson(): array {
        $this->require_all_lessons('timeprepared');
        $lesson = $this->selected_lesson();
        publisher::switch_lesson((int) $lesson->id);
        $next = $this->next_lesson($lesson);
        if ($next !== null) {
            return $this->result('done', 'stagecm', $this->lesson_position($next));
        }
        $this->require_all_lessons('timepublished');
        return $this->job->mode === 'add' ? $this->first_scope('orderscope') : $this->result('done', 'cleantree');
    }

    /**
     * Подтверждает одну порцию порядка в физическом месте добавления.
     *
     * @return Result Продолжение порядка, перенос по бюджету или начало очистки.
     */
    private function order_scope(): array {
        $this->require_all_lessons('timepublished');
        $scope = $this->selected_scope();
        switch (ordering::step((int) $scope->id, $this->deadlinens)) {
            case 'deferred':
                return $this->deferred();
            case 'advanced':
                return $this->result('advanced', 'orderscope', [
                    'planscopeid' => (int) $scope->id,
                    'outputoffset' => (int) $this->piece->outputoffset + 1,
                ]);
            case 'done':
                $next = $this->next_scope((int) $scope->sortindex);
                break;
            default:
                throw new coding_exception('Invalid order result');
        }
        return $next === null ? $this->result('done', 'cleantree') : $this->scope_result('orderscope', $next);
    }

    /**
     * Требует, чтобы у всего плана был подтверждён заданный факт.
     *
     * @param 'timeprepared'|'timepublished' $field Проверяемая отметка урока.
     */
    private function require_all_lessons(string $field): void {
        global $DB;

        $missing = match ($field) {
            'timeprepared' => 'importid = :importid AND timeprepared IS NULL',
            'timepublished' => 'importid = :importid AND timepublished IS NULL',
        };
        if ($DB->record_exists_select('smoothlingua_imp_lesson', $missing, ['importid' => $this->job->id])) {
            $this->missing($field);
        }
    }

    /**
     * Находит следующее вложение точно в выбранном дереве, по возрастанию ID.
     *
     * @param int $contentid Дерево проверенного урока задания.
     * @param int $afterid Последний подтверждённый ID файла.
     * @return int|null ID файла или конец списка.
     */
    private function next_asset_id(int $contentid, int $afterid = 0): ?int {
        $sql = 'SELECT a.id
                  FROM {smoothlingua_asset} a
                  JOIN {smoothlingua_data} d ON d.id = a.dataid
                  JOIN {smoothlingua_nodecontent} n ON n.id = d.nodecontentid
                 WHERE n.contentid = :contentid AND a.id > :afterid
              ORDER BY a.id ASC';
        $asset = $this->first_row($sql, ['contentid' => $contentid, 'afterid' => $afterid]);
        return $asset === null ? null : (int) $asset->id;
    }

    /**
     * Сверяет ссылки на открытый предок и вложение с текущим деревом.
     *
     * @param int $contentid Дерево текущего урока.
     * @param array{assetid:?int,nodecontentid:?int,dataid:?int} $position Связанные DB ID текущей позиции.
     */
    private function check_tree_position(int $contentid, array $position): void {
        global $DB;

        $nodeid = $position['nodecontentid'];
        $dataid = $position['dataid'];
        $assetid = $position['assetid'];
        if ($nodeid !== null && !$DB->record_exists('smoothlingua_nodecontent', ['id' => $nodeid, 'contentid' => $contentid])) {
            $this->missing('nodelink');
        }
        if ($dataid !== null && ($nodeid === null || !$DB->record_exists('smoothlingua_data', [
            'id' => $dataid, 'nodecontentid' => $nodeid,
        ]))) {
            $this->missing('datalink');
        }
        if ($assetid !== null && ($dataid === null || !$DB->record_exists('smoothlingua_asset', [
            'id' => $assetid, 'dataid' => $dataid,
        ]))) {
            $this->missing('treelink');
        }
    }

    /**
     * Разрешает принадлежащее плану дерево для операций C.
     *
     * @param stdClass $lesson Урок плана данного задания.
     * @param bool $building Требовать состояние building для изменения содержимого.
     * @return int ID принадлежащего этому плану дерева.
     */
    private function content_id(stdClass $lesson, bool $building = false): int {
        global $DB;

        $conditions = [
            'importlessonid' => $lesson->id, 'lessonid' => $lesson->lessonid, 'version' => $lesson->version,
        ];
        if ($building) {
            $conditions['status'] = 'building';
        }
        $id = (int) $DB->get_field('smoothlingua_content', 'id', $conditions);
        if ($id <= 0) {
            $this->missing('content');
        }
        return $id;
    }

    /**
     * Сверяет подтверждённую порцию перед передачей курсора A.
     *
     * @param stdClass $lesson Урок плана данного задания.
     * @param int|null $snapshotid Последний подтверждённый снимок этой операции.
     * @param bool $eof Требовать запись конца обхода без открытых связей.
     */
    private function require_snapshot(stdClass $lesson, ?int $snapshotid, bool $eof = false): void {
        global $DB;

        if ($snapshotid === null) {
            return;
        }
        $conditions = [
            'id' => $snapshotid,
            'importid' => $this->job->id,
            'planscopeid' => $lesson->planscopeid,
            'importlessonid' => $lesson->id,
            'phase' => $eof ? 'lessonemit' : $this->piece->phase,
            'status' => 'done',
        ];
        if ($eof) {
            $conditions += ['nodecontentid' => null, 'dataid' => null, 'assetid' => null, 'assetstart' => null, 'assetend' => null];
        }
        $snapshot = $DB->get_record(
            'smoothlingua_imp_piece',
            $conditions,
            'id,sortindex,inputoffset,outputoffset,cursorstate,snapshotpieceid',
        );
        if ($snapshot === false || (int) $snapshot->sortindex >= (int) $this->piece->sortindex
                || (int) $snapshot->inputoffset !== (int) $this->piece->inputoffset
                || (int) $snapshot->outputoffset !== (int) $this->piece->outputoffset
                || $snapshot->cursorstate !== $this->piece->cursorstate || (int) $snapshot->snapshotpieceid !== $snapshotid) {
            $this->missing('snapshot');
        }
    }

    /**
     * Читает подтверждённую запись в пределах текущего задания и ресурса.
     *
     * @param string $phase Требуемая законченная операция.
     * @param int|null $lessonid ID строки плана урока либо NULL для общего шага.
     * @param int|null $assetid ID медиа для различения файловых развилок.
     * @return stdClass Подтверждённая порция с её итоговыми полями.
     */
    private function completed_piece(string $phase, ?int $lessonid = null, ?int $assetid = null): stdClass {
        global $DB;

        $records = $DB->get_records('smoothlingua_imp_piece', [
            'importid' => $this->job->id,
            'importlessonid' => $lessonid,
            'phase' => $phase,
            'assetid' => $assetid,
            'status' => 'done',
        ], '', '*', 0, 2);
        $receipt = reset($records);
        if (count($records) !== 1 || (int) $receipt->sortindex >= (int) $this->piece->sortindex) {
            $this->missing('receipt');
        }
        return $receipt;
    }

    /**
     * Возвращает проверенный локатор JSON по подтверждённой порции распаковки.
     *
     * @param stdClass $lesson Урок плана данного задания.
     * @return string Путь к тому же запечатанному рабочему файлу.
     */
    private function lesson_path(stdClass $lesson): string {
        $receipt = $this->completed_piece('extractlesson', (int) $lesson->id);
        $index = (int) $receipt->inputoffset;
        $bytes = (int) $receipt->outputoffset;
        if ((int) $receipt->planscopeid !== (int) $lesson->planscopeid || $index < 0 || $index >= $this->profile['maxentries']
                || $bytes < 0) {
            $this->missing('lessonreceipt');
        }
        $path = $this->workdir() . '/lessons/' . $index . '/lesson.json';
        if ($this->sealed_size($path) !== $bytes) {
            $this->missing('lessonbytes');
        }
        return $path;
    }

    /**
     * Проверяет тип и размер рабочего файла без следования ссылкам.
     *
     * @param string $path Рабочий путь из фиксированного имени и доверенных внутренних ID.
     * @return int Текущий размер обычного файла в байтах.
     */
    private function sealed_size(string $path): int {
        clearstatcache(true);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & self::FILE_TYPE) !== self::REGULAR_FILE
                || $stat['nlink'] !== 1 || realpath($path) !== $path) {
            $this->missing('sealedfile');
        }
        return $stat['size'];
    }

    /**
     * Открывает только долговечный рабочий каталог данного задания.
     *
     * @param bool $create Первая операция может создать рабочий каталог под job lock.
     * @return string Проверенный абсолютный путь внутри dataroot.
     */
    private function workdir(bool $create = false): string {
        global $CFG;

        $importid = (int) $this->job->id;
        if ($importid <= 0) {
            $this->missing('workspaceid');
        }
        $relative = 'mod_smoothlingua/imports/' . $importid;
        $root = rtrim($CFG->dataroot, '/');
        $path = $root . '/' . $relative;
        clearstatcache(true);
        if ($create) {
            foreach ([$root, $root . '/mod_smoothlingua', $root . '/mod_smoothlingua/imports', $path] as $directory) {
                if (@lstat($directory) !== false && (realpath($directory) !== $directory || !is_dir($directory))) {
                    $this->missing('workspacepath');
                }
            }
            if (make_upload_directory($relative, false) === false) {
                throw new moodle_exception('importio', 'mod_smoothlingua', '', ['reason' => 'workspacecreate']);
            }
        }
        if (realpath($path) !== $path || !is_dir($path)) {
            $this->missing('workspacepath');
        }
        return $path;
    }

    /**
     * Загружает выбранный урок, сверяя задание и план места.
     *
     * @return stdClass Выбранный урок плана.
     */
    private function selected_lesson(): stdClass {
        global $DB;

        $lesson = $DB->get_record('smoothlingua_imp_lesson', [
            'id' => $this->piece->importlessonid,
            'importid' => $this->job->id,
            'planscopeid' => $this->piece->planscopeid,
        ]);
        if ($lesson === false) {
            $this->missing('lesson');
        }
        return $lesson;
    }

    /**
     * Загружает ID следующего урока в точном порядке мест и уроков манифеста.
     *
     * @param stdClass|null $after Последний урок или начало манифеста.
     * @return stdClass|null ID урока и соответствующего планового места.
     */
    private function next_lesson(?stdClass $after = null): ?stdClass {
        $sql = 'SELECT l.id, l.planscopeid
                  FROM {smoothlingua_imp_scope} s
                  JOIN {smoothlingua_imp_lesson} l ON l.planscopeid = s.id AND l.importid = s.importid
                 WHERE s.importid = :importid';
        $params = ['importid' => $this->job->id];
        if ($after !== null) {
            $scope = $this->selected_scope();
            $sql .= ' AND (s.sortindex > :nextscope OR (s.sortindex = :scope AND l.sortindex > :lesson))';
            $params += ['nextscope' => $scope->sortindex, 'scope' => $scope->sortindex, 'lesson' => $after->sortindex];
        }
        return $this->first_row($sql . ' ORDER BY s.sortindex ASC, l.sortindex ASC', $params);
    }

    /**
     * Выбирает следующую резервацию в общем порядке ключей SHA-256.
     *
     * @param string|null $after Последний подтверждённый ключ или начало прохода.
     * @return stdClass|null ID урока и его планового места.
     */
    private function next_reservation(?string $after = null): ?stdClass {
        $sql = 'SELECT id, planscopeid, sourcekey
                  FROM {smoothlingua_imp_lesson}
                 WHERE importid = :importid';
        $params = ['importid' => $this->job->id];
        if ($after !== null) {
            $sql .= ' AND sourcekey > :sourcekey';
            $params['sourcekey'] = $after;
        }
        // Порядок строчных шестнадцатеричных цифр совпадает с побайтовым порядком профиля БД.
        $record = $this->first_row($sql . ' ORDER BY sourcekey ASC', $params);
        if ($record !== null && (preg_match('/\A[a-f0-9]{64}\z/', $record->sourcekey) !== 1
                || ($after !== null && strcmp($record->sourcekey, $after) <= 0))) {
            $this->missing('reservationorder');
        }
        return $record;
    }

    /**
     * Загружает место из подтверждённого курсора порции.
     *
     * @return stdClass Место из текущего задания.
     */
    private function selected_scope(): stdClass {
        global $DB;

        $scope = $DB->get_record('smoothlingua_imp_scope', ['id' => $this->piece->planscopeid, 'importid' => $this->job->id]);
        if ($scope === false) {
            $this->missing('scope');
        }
        return $scope;
    }

    /**
     * Загружает следующее место по порядку манифеста.
     *
     * @param int $after Нулевой индекс последнего места или -1 для начала.
     * @return stdClass|null ID и индекс следующего места.
     */
    private function next_scope(int $after = -1): ?stdClass {
        return $this->first_row(
            'SELECT id, sortindex
               FROM {smoothlingua_imp_scope}
              WHERE importid = :importid AND sortindex > :afterindex
           ORDER BY sortindex ASC',
            ['importid' => $this->job->id, 'afterindex' => $after],
        );
    }

    /**
     * Читает последовательный курсор одним ограниченным запросом DML.
     *
     * @param string $sql Запрос с установленным порядком и первым полем для ID.
     * @param array $params Именованные параметры SQL.
     * @return stdClass|null Первая строка либо конец курсора.
     */
    private function first_row(string $sql, array $params): ?stdClass {
        global $DB;

        $records = $DB->get_records_sql($sql, $params, 0, 1);
        return $records === [] ? null : reset($records);
    }

    /**
     * Выбирает первый урок для начала нового прохода по манифесту.
     *
     * @param string $phase Операция нового прохода.
     * @return Result Контрольная точка с выбранным уроком.
     */
    private function first_lesson(string $phase): array {
        $lesson = $this->next_lesson();
        if ($lesson === null) {
            $this->missing('lessonplan');
        }
        return $this->result('done', $phase, $this->lesson_position($lesson));
    }

    /**
     * Выбирает первое место в начале нового прохода по манифесту.
     *
     * @param string $phase Операция нового прохода.
     * @return Result Контрольная точка с первым местом.
     */
    private function first_scope(string $phase): array {
        $scope = $this->next_scope();
        if ($scope === null) {
            $this->missing('scopeplan');
        }
        return $this->scope_result($phase, $scope);
    }

    /**
     * Формирует переход на другое место с начальной позицией операции.
     *
     * @param string $phase Следующая операция.
     * @param stdClass $scope Следующее место плана.
     * @return Result Контрольная точка нового места.
     */
    private function scope_result(string $phase, stdClass $scope): array {
        return $this->result('done', $phase, ['planscopeid' => (int) $scope->id]);
    }

    /**
     * Возвращает связанные ID планового места и урока для нового шага.
     *
     * @param stdClass $lesson Урок данного задания.
     * @return array{planscopeid:int,importlessonid:int} Принадлежность следующей порции.
     */
    private function lesson_position(stdClass $lesson): array {
        return ['planscopeid' => (int) $lesson->planscopeid, 'importlessonid' => (int) $lesson->id];
    }

    /**
     * Создаёт читатель урока с общим профилем A.
     *
     * @return lesson_reader Читатель и схемный валидатор.
     */
    private function lesson_reader(): lesson_reader {
        return new lesson_reader(new schema_validator($this->profile), $this->profile);
    }

    /**
     * Возвращает минимальный курсор A для текущего ресурса.
     *
     * @return Cursor Неизменённый подтверждённый вход.
     */
    private function cursor(): array {
        return $this->stream_position($this->position($this->piece)) + ['done' => false];
    }

    /**
     * Выбирает поля потока, доступные обеим зонам.
     *
     * @param array $cursor Входная или возвращённая позиция потока.
     * @return array{inputoffset:int,outputoffset:int,cursorstate:?string,snapshotpieceid:?int} Поля потока.
     */
    private function stream_position(array $cursor): array {
        return [
            'inputoffset' => $cursor['inputoffset'],
            'outputoffset' => $cursor['outputoffset'],
            'cursorstate' => $cursor['cursorstate'],
            'snapshotpieceid' => $cursor['snapshotpieceid'],
        ];
    }

    /**
     * Приводит DML-поля к типам контрольной точки, сохраняя NULL.
     *
     * @param stdClass $piece Входная или подтверждённая порция.
     * @return Position Полная типизированная позиция.
     */
    private function position(stdClass $piece): array {
        $position = self::INITIAL;
        foreach ($position as $field => $default) {
            $value = $piece->$field;
            $position[$field] = $value === null ? $default : ($field === 'cursorstate' ? (string) $value : (int) $value);
        }
        return $position;
    }

    /**
     * Сохраняет подтверждённый шаг перед возможной сменой операции в workflow.
     *
     * @param array $checkpoint Ответ порционного обработчика A.
     * @param string $nextphase Следующая операция после завершения потока.
     * @param array $position ID, общие для двух операций.
     * @return Result Позиция потока или начало следующей операции.
     */
    private function continue_stream(array $checkpoint, string $nextphase, array $position = []): array {
        return match ($checkpoint['status']) {
            'deferred' => $this->deferred(),
            'advanced' => $this->result('advanced', $this->piece->phase, $position + $this->stream_position($checkpoint)),
            'done' => $this->result('done', $nextphase, $position + $this->stream_position($checkpoint)),
            default => throw new coding_exception('Invalid stream result'),
        };
    }

    /**
     * Возвращает неизменный вход порции при нехватке времени.
     *
     * @return Result Исходный checkpoint для мягкого переноса.
     */
    private function deferred(): array {
        return $this->result('deferred', $this->piece->phase, $this->position($this->piece));
    }

    /**
     * Дополняет изменённые поля исходными значениями нового checkpoint.
     *
     * @param 'advanced'|'deferred'|'done' $status Исход операции.
     * @param string|null $nextphase Следующая операция или ожидание выбранной формы.
     * @param array $position Поля выбранного нового или возобновляемого ресурса.
     * @return Result Полная форма для worker и workflow.
     */
    private function result(string $status, ?string $nextphase, array $position = []): array {
        return ['status' => $status, 'nextphase' => $nextphase] + $position + self::INITIAL;
    }

    /**
     * Останавливает задание при потере подтверждённой связи или рабочего файла.
     *
     * @param string $reason Безопасный код причины без пути и исходного содержимого.
     */
    private function missing(string $reason): never {
        throw new moodle_exception('importworkspacemissing', 'mod_smoothlingua', '', [
            'operation' => $this->piece->phase,
            'reason' => $reason,
        ]);
    }
}
