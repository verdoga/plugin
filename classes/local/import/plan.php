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

use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\text_storage;
use moodle_exception;
use stdClass;

/**
 * Сохраняет план манифеста и определяет режим импорта под блокировками worker.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class plan {
    /** @var int Максимальное число строк на проход классификации. */
    private const int CLASSIFY_LIMIT = 32;

    /**
     * Записывает порцию плана внутри транзакции контрольной точки worker.
     *
     * @param int $importid Идентификатор задания.
     * @param list<array<string, int|string|null>> $records Записи запечатанного плана в порядке зависимостей.
     */
    public static function ingest(int $importid, array $records): void {
        global $DB;

        foreach ($records as $record) {
            switch ($record['kind']) {
                case 'course':
                    $DB->set_field('smoothlingua_import', 'coursetitle', text_storage::encode($record['coursetitle']), [
                        'id' => $importid,
                    ]);
                    break;
                case 'scope':
                    self::ingest_scope($importid, $record);
                    break;
                case 'lesson':
                    self::ingest_lesson($importid, $record);
                    break;
                default:
                    self::reject('importworkspacemissing', 'manifest', 'planrecord');
            }
        }
    }

    /**
     * Записывает исходную позицию места с родителем в том же задании.
     *
     * @param int $importid Идентификатор задания.
     * @param array $record Запись места из плана.
     */
    private static function ingest_scope(int $importid, array $record): void {
        global $DB;

        $parentindex = $record['parentsortindex'];
        $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $importid,
            'parentid' => $parentindex === null ? null : self::scope_id($importid, $parentindex),
            'kind' => $record['scopekind'],
            'title' => text_storage::encode($record['title']),
            'sortindex' => $record['sortindex'],
            'status' => 'pending',
        ]);
    }

    /**
     * Записывает исходные метаданные урока и сравнивает ID после совпадения ключа.
     *
     * @param int $importid Идентификатор задания.
     * @param array $record Запись урока из плана.
     */
    private static function ingest_lesson(int $importid, array $record): void {
        global $DB;

        $key = identity::lesson_key($record['sourceid']);
        if ($key !== $record['sourcekey']) {
            self::reject('importworkspacemissing', 'manifest', 'sourcekey', ['entryname' => $record['entryname']]);
        }
        $duplicate = $DB->get_record('smoothlingua_imp_lesson', [
            'importid' => $importid,
            'sourcekey' => $key,
        ], 'id,sourceid');
        if ($duplicate !== false) {
            $code = self::same_identity($record['sourceid'], $duplicate->sourceid) ? 'duplicateid' : 'identitycollision';
            self::reject($code, 'manifest', $code, ['entryname' => $record['entryname']]);
        }
        $DB->insert_record('smoothlingua_imp_lesson', [
            'importid' => $importid,
            'planscopeid' => self::scope_id($importid, $record['scopesortindex']),
            'sourceid' => text_storage::encode($record['sourceid']),
            'sourcekey' => $key,
            'entryname' => $record['entryname'],
            'version' => $record['version'],
            'ordertext' => $record['ordertext'],
            'title' => text_storage::encode($record['title']),
            'subtitle' => text_storage::encode($record['subtitle']),
            'linecount' => $record['linecount'],
            'sourcecreatedat' => $record['sourcecreatedat'],
            'sortindex' => $record['sortindex'],
            'status' => 'pending',
        ]);
    }

    /**
     * Разрешает исходный индекс места только в пределах задания.
     *
     * @param int $importid Идентификатор задания.
     * @param int $sortindex Исходный индекс места в плане.
     * @return int Идентификатор сохранённой строки.
     */
    private static function scope_id(int $importid, int $sortindex): int {
        global $DB;

        $id = $DB->get_field('smoothlingua_imp_scope', 'id', ['importid' => $importid, 'sortindex' => $sortindex]);
        if ($id === false) {
            self::reject('importworkspacemissing', 'manifest', 'planscope');
        }
        return (int) $id;
    }

    /**
     * Определяет общий кандидат режима по очередной группе уроков в транзакции worker.
     *
     * @param int $importid Идентификатор задания с выбранной целью.
     * @param int $afterid Последний подтверждённый ID плана, либо 0 в начале.
     * @param string|null $detectedmode Кандидат из подтверждённого курсора.
     * @param int $deadlinens Рабочий дедлайн в шкале hrtime(true).
     * @return array{status:'advanced'|'deferred'|'done'|'reservation',afterid:int,processed:int,detectedmode:'add'|'replace'|null}
     */
    public static function classify(int $importid, int $afterid, ?string $detectedmode, int $deadlinens): array {
        global $DB;

        if (!in_array($detectedmode, [null, 'add', 'replace'], true) || $afterid < 0 || ($afterid > 0 && $detectedmode === null)) {
            self::reject('importworkspacemissing', 'classify', 'classifycursor');
        }
        $result = ['status' => 'deferred', 'afterid' => $afterid, 'processed' => 0, 'detectedmode' => $detectedmode];
        $minimum = deadline::profile()['minadmittedns']['classify'];
        if ($deadlinens - hrtime(true) < $minimum) {
            return $result;
        }
        $DB->mark_tables_for_primary(
            'smoothlingua_import', 'smoothlingua_imp_lesson', 'smoothlingua_lesson',
            'smoothlingua_content', 'smoothlingua', 'course_modules',
        );
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid], 'id,courseid', MUST_EXIST);
        $courseid = $job->courseid === null ? null : (int) $job->courseid;
        $lessons = $DB->get_records_select('smoothlingua_imp_lesson', 'importid = :importid AND id > :afterid', [
            'importid' => $importid,
            'afterid' => $afterid,
        ], 'id ASC', 'id,importid,sourceid,sourcekey,entryname,version', 0, self::CLASSIFY_LIMIT);
        foreach ($lessons as $lesson) {
            if ($deadlinens - hrtime(true) < $minimum) {
                $result['status'] = $result['processed'] === 0 ? 'deferred' : 'advanced';
                return $result;
            }
            $mode = self::classify_lesson($lesson, $courseid, $result['detectedmode']);
            if ($mode === null) {
                $result['status'] = $result['processed'] === 0 ? 'reservation' : 'advanced';
                return $result;
            }
            $result['detectedmode'] = $mode;
            $result['afterid'] = (int) $lesson->id;
            $result['processed']++;
        }
        $result['status'] = count($lessons) < self::CLASSIFY_LIMIT ? 'done' : 'advanced';
        return $result;
    }

    /**
     * Подтверждает принадлежность, режим и ревизию одного урока.
     *
     * @param stdClass $planned Строка плана урока.
     * @param int|null $courseid Выбранный курс или NULL для будущего курса.
     * @param string|null $detectedmode Кандидат режима всего пакета.
     * @return 'add'|'replace'|null Подтверждённый режим или ожидание чужой резервации.
     */
    private static function classify_lesson(stdClass $planned, ?int $courseid, ?string $detectedmode): ?string {
        global $DB;

        $lesson = $courseid === null ? false : $DB->get_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourcekey' => $planned->sourcekey,
        ], 'id,courseid,sourceid,currentcontentid');
        $mode = $lesson === false ? 'add' : 'replace';
        if ($lesson !== false) {
            $sourceid = text_storage::decode($planned->sourceid);
            if ($sourceid === null || !self::same_identity($sourceid, $lesson->sourceid)) {
                self::reject_lesson('identitycollision', $planned);
            }
            if ($lesson->currentcontentid === null) {
                self::check_reservation($planned, $lesson);
                return null;
            }
        }
        if ($detectedmode !== null && $mode !== $detectedmode) {
            self::reject_lesson('mixedimportmode', $planned);
        }
        $target = $lesson === false ? self::addition($planned) : self::replacement($planned, $lesson);
        $DB->update_record('smoothlingua_imp_lesson', $target + ['id' => $planned->id, 'status' => 'planned']);
        return $mode;
    }

    /**
     * Разрешает ожидание только для неопубликованной резервации другого действующего задания.
     *
     * @param stdClass $planned Текущий план урока.
     * @param stdClass $lesson Постоянная запись с пустым указателем публикации.
     */
    private static function check_reservation(stdClass $planned, stdClass $lesson): void {
        global $DB;

        $sql = "SELECT i.id, i.status, i.timecleaned
                  FROM {smoothlingua_imp_lesson} p
                  JOIN {smoothlingua_import} i ON i.id = p.importid
                 WHERE p.lessonid = :lessonid AND p.sourcekey = :sourcekey AND p.expectedversion IS NULL
                   AND i.courseid = :courseid";
        $owner = $DB->get_record_sql($sql, [
            'lessonid' => $lesson->id,
            'sourcekey' => $planned->sourcekey,
            'courseid' => $lesson->courseid,
        ]);
        if ($owner === false || (int) $owner->id === (int) $planned->importid || $owner->timecleaned !== null
                || in_array($owner->status, ['done', 'failed'], true)) {
            self::reject_lesson('reservationconflict', $planned);
        }
    }

    /**
     * Подтверждает положительную начальную ревизию нового урока.
     *
     * @param stdClass $planned Строка плана урока.
     * @return array{lessonid:null,expectedversion:null,cmid:null} Начальные связи добавления.
     */
    private static function addition(stdClass $planned): array {
        if ((int) $planned->version < 1) {
            self::reject_lesson('revisionmismatch', $planned);
        }
        return ['lessonid' => null, 'expectedversion' => null, 'cmid' => null];
    }

    /**
     * Подтверждает следующую ревизию и штатный модуль в фактическом разделе курса.
     *
     * @param stdClass $planned Строка плана урока.
     * @param stdClass $lesson Постоянный урок из выбранного курса.
     * @return array{lessonid:int,expectedversion:int,cmid:int} Подтверждённые цели замены.
     */
    private static function replacement(stdClass $planned, stdClass $lesson): array {
        global $DB;

        $current = $DB->get_record('smoothlingua_content', [
            'id' => $lesson->currentcontentid,
            'lessonid' => $lesson->id,
            'status' => 'published',
        ], 'id,version');
        if ($current === false) {
            self::reject_lesson('lessontargetchanged', $planned);
        }
        $expected = (int) $current->version;
        if ($expected < 1 || $expected === PHP_INT_MAX || (int) $planned->version !== $expected + 1) {
            self::reject_lesson('revisionmismatch', $planned);
        }
        return [
            'lessonid' => (int) $lesson->id,
            'expectedversion' => $expected,
            'cmid' => self::replacement_cm($planned, (int) $lesson->id, (int) $lesson->courseid),
        ];
    }

    /**
     * Находит единственный действующий Moodle CM по постоянному уроку и физическому разделу.
     *
     * @param stdClass $planned Строка плана для диагностики.
     * @param int $lessonid Постоянный урок.
     * @param int $courseid Фактический курс урока.
     * @return int Текущий ID модуля курса.
     */
    private static function replacement_cm(stdClass $planned, int $lessonid, int $courseid): int {
        global $DB;

        $sql = "SELECT cm.id
                  FROM {smoothlingua} sl
                  JOIN {course_modules} cm ON cm.instance = sl.id AND cm.course = sl.course
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {course_sections} s ON s.id = cm.section AND s.course = cm.course
                 WHERE sl.lessonid = :lessonid AND sl.course = :courseid AND cm.deletioninprogress = 0";
        $modules = $DB->get_records_sql($sql, [
            'modname' => 'smoothlingua',
            'lessonid' => $lessonid,
            'courseid' => $courseid,
        ], 0, 2);
        if (count($modules) !== 1) {
            self::reject_lesson('lessontargetchanged', $planned);
        }
        return (int) array_key_first($modules);
    }

    /**
     * Проверяет точные названия секций добавления в пределах профиля плана.
     *
     * @param int $importid Идентификатор классифицированного задания.
     * @param int $deadlinens Рабочий дедлайн в шкале hrtime(true).
     * @return 'done'|'deferred' Завершение либо ожидание свежего процесса без изменений.
     */
    public static function check_scope_titles(int $importid, int $deadlinens): string {
        global $DB;

        $profile = deadline::profile();
        $minimum = $profile['minadmittedns']['scopetitles'];
        if ($deadlinens - hrtime(true) < $minimum) {
            return 'deferred';
        }
        // В каждой секции есть хотя бы один отдельный JSON урока.
        $maxsections = $profile['maxentries'] - 1;
        $sql = "SELECT s.id, s.title, s.sortindex, p.id AS parentid, p.kind AS parentkind
                  FROM {smoothlingua_imp_scope} s
             LEFT JOIN {smoothlingua_imp_scope} p ON p.id = s.parentid AND p.importid = s.importid
                 WHERE s.importid = :importid AND s.kind = :kind
              ORDER BY s.sortindex ASC";
        $sections = $DB->get_recordset_sql($sql, ['importid' => $importid, 'kind' => 'section'], 0, $maxsections + 1);
        try {
            self::verify_scope_titles($sections, $maxsections, $profile['maxplanbytes']);
        } finally {
            $sections->close();
        }
        return 'done';
    }

    /**
     * Сравнивает пары родительского ID и точного исходного заголовка.
     *
     * @param iterable<stdClass> $sections Ограниченный курсор строк секций.
     * @param int $maxsections Верхняя граница числа секций.
     * @param int $maxbytes Верхняя граница байтов плана.
     */
    private static function verify_scope_titles(iterable $sections, int $maxsections, int $maxbytes): void {
        $titles = [];
        $count = 0;
        $bytes = 0;
        foreach ($sections as $section) {
            $title = text_storage::decode($section->title);
            if ($title === null || $section->parentid === null || !in_array($section->parentkind, ['unit', 'root'], true)) {
                self::reject('importworkspacemissing', 'scopetitles', 'planscope');
            }
            $parentid = (int) $section->parentid;
            $index = (int) $section->sortindex - 1;
            $pointer = $section->parentkind === 'unit' ? '/course/unit/sections' : '/course/sections';
            $bytes += strlen($title);
            if (++$count > $maxsections || $bytes > $maxbytes) {
                self::reject('importprofilelimit', 'scopetitles', $count > $maxsections ? 'maxentries' : 'maxplanbytes', [
                    'pointer' => $pointer,
                    'limit' => $count > $maxsections ? $maxsections : $maxbytes,
                    'actual' => $count > $maxsections ? $count : $bytes,
                ]);
            }
            if (isset($titles[$parentid][$title])) {
                self::reject('manifestsectionduplicate', 'scopetitles', 'sectiontitle', [
                    'pointer' => $pointer,
                    'firstindex' => $titles[$parentid][$title],
                    'secondindex' => $index,
                ]);
            }
            $titles[$parentid][$title] = $index;
        }
    }

    /**
     * Сравнивает исходный ID с сохранённым после полного свёртывания Unicode.
     *
     * @param string $sourceid Исходный ID урока.
     * @param string $storedid ID из поля XMLDB.
     * @return bool Совпадают ли свёрнутые значения.
     */
    private static function same_identity(string $sourceid, string $storedid): bool {
        $decoded = text_storage::decode($storedid);
        return $decoded !== null && identity::fold_lesson_id($sourceid) === identity::fold_lesson_id($decoded);
    }

    /**
     * Формирует диагностику классификации по проверенному имени урока.
     *
     * @param string $code Ключ локализованной ошибки.
     * @param stdClass $planned Строка плана урока.
     */
    private static function reject_lesson(string $code, stdClass $planned): never {
        self::reject($code, 'classify', $code, ['entryname' => $planned->entryname, 'subjectid' => (int) $planned->id]);
    }

    /**
     * Передаёт worker безопасные диагностические параметры для отката и журналирования.
     *
     * @param string $code Ключ локализации.
     * @param string $operation Фаза текущей порции.
     * @param string $reason Машинный код причины.
     * @param array<string, int|string> $details Индексы, указатель или имя проверенного файла.
     */
    private static function reject(string $code, string $operation, string $reason, array $details = []): never {
        throw new moodle_exception($code, 'mod_smoothlingua', '', (object) ($details + [
            'entryname' => 'manifest.json',
            'operation' => $operation,
            'reason' => $reason,
        ]));
    }
}
