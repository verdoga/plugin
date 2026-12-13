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

namespace mod_smoothlingua\local\import;

use core\context\course;
use core\context\coursecat;
use core\context\module;
use core_course_category;
use invalid_parameter_exception;
use mod_smoothlingua\local\content\text_storage;
use moodle_exception;
use stdClass;

/**
 * Читает журнал импорта и страницы актуальных вариантов для административного интерфейса.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @phpstan-type Summary array{id:int,zipname:string,zipbytes:int,courseid:?int,coursetitle:?string,
 *     mode:'add'|'replace'|null,phase:string,status:string,cleanupstate:'requested'|'blocked'|null,
 *     timecreated:int,timemodified:int,timefinished:?int}
 * @phpstan-type Option array{id:int,title:string,categorypath:?string,shortname:?string,parenttitle:?string}
 * @phpstan-type Pending array{type:'course'|'createcourse'|'root'|'scope',choiceversion:int,planscopeid:?int,
 *     defaultshortname:?string,defaultvisible:?bool,options:list<Option>,afterchoiceid:int,nextafterchoiceid:?int}
 * @phpstan-type Diagnostic array{code:string,params:array{operation:?string,entryname:?string,pointer:?string,
 *     field:?string,subjectid:?int,limit:?int,actual:?int,reason:?string,firstindex:?int,secondindex:?int,
 *     nodesourceid:?string,bodyindex:?int,byteoffset:?int,line:?int,column:?int}}
 */
final class status_page {
    /** @var int Обычный размер страницы. */
    private const int DEFAULT_PAGE_SIZE = 25;

    /** @var int Максимальное число строк на странице. */
    private const int MAX_PAGE_SIZE = 100;

    /** @var string Поля задания в обзорном списке. */
    private const string SUMMARY_FIELDS = 'id,zipname,zipbytes,courseid,coursetitle,mode,phase,status,terminaltarget,'
        . 'timecreated,timemodified,timefinished';

    /** @var array Поля и этапы диагностик, которые принимает интерфейс. */
    private const array DIAGNOSTIC_FIELDS = [
        'operation' => 'token',
        'entryname' => 'entry',
        'pointer' => 'pointer',
        'field' => 'token',
        'subjectid' => 'int',
        'limit' => 'int',
        'actual' => 'int',
        'reason' => 'token',
        'firstindex' => 'int',
        'secondindex' => 'int',
    ];

    /** @var int Обычный предел размера JSON-параметров журнала. */
    private const int DIAGNOSTIC_JSON_LIMIT = 65536;

    /** @var array Поля позиции в исходном теле multifill. */
    private const array MULTIFILL_POSITION_FIELDS = ['bodyindex', 'byteoffset', 'line', 'column'];

    /** @var array Допустимые причины ошибки разметки multifill. */
    private const array MULTIFILL_REASONS = ['underscorelength', 'nestedbrace', 'multilineanswer', 'unclosedanswer', 'emptyanswer'];

    /** @var array Коды из журнала подготовки, публикации, уборки и ожидания. */
    private const array DIAGNOSTIC_CODES = [
        'activecontentcleanup', 'assetmismatch', 'assetnameinvalid', 'badzip', 'base64invalid',
        'coursematchunavailable', 'coursetargetchanged', 'coursevisibilitychanged', 'duplicateid', 'identitycollision',
        'importactorunavailable', 'importcoursechoicerequired', 'importdefer_budget', 'importdefer_lock', 'importdefer_nativedelete',
        'importdefer_reservation', 'importio', 'importnativedeletetimeout', 'importpermissiondenied', 'importprofilelimit',
        'importpurgeconflict', 'importpurgefailed', 'importretryexhausted', 'importworkspacemissing',
        'invalidcontentlink',
        'invalidmoodlename', 'jsoninvalid', 'jsonschemainvalid', 'lessondifferentcourse', 'lessontargetchanged', 'manifestorder',
        'manifestsectionduplicate', 'metadatamismatch', 'mixedimportmode', 'moodlenameoverflow', 'multifillmarkup',
        'operationinterrupted',
        'placementchanged', 'reservationconflict', 'revisionconflict', 'revisionmismatch', 'zipentrycorrupt',
        'zipentryduplicate', 'zipentrymissing', 'zipentryname', 'zipentrysize', 'zipentryunexpected',
    ];

    /** @var array Этапы, диагностика которых принадлежит уборке. */
    private const array CLEANUP_PHASES = [
        'cleantree', 'cleanstagecm', 'cleanreserve', 'cleanasset', 'cleanspool', 'cleanzip', 'finish',
    ];

    /**
     * Читает карточку разрешённого задания и одну страницу ожидаемого выбора инициатора.
     *
     * @param int $importid Идентификатор задания.
     * @param int $userid Идентификатор зрителя из аутентифицированного вызова.
     * @param int $afterchoiceid Нижняя исключительная граница ID кандидатов.
     * @param int $choicepagesize Число проверяемых кандидатов, до 100.
     * @return array{summary:Summary,lessons:array{planned:int,prepared:int,published:int},pieces:array{planned:int,done:int},
     *     pending:?Pending,diagnostic:?Diagnostic,cleanupdiagnostic:?Diagnostic,timecleaned:?int,
     *     actions:list<'pause'|'resume'|'cleanup'>}
     */
    public static function get(int $importid, int $userid, int $afterchoiceid = 0, int $choicepagesize = 25): array {
        global $DB;

        $conditions = workflow::access_conditions($userid);
        if ($importid <= 0) {
            throw new invalid_parameter_exception();
        }
        $job = $DB->get_record('smoothlingua_import', $conditions + ['id' => $importid], self::SUMMARY_FIELDS
            . ',userid,createdcourse,activepieceid,pendingaction,choicescopeid,choiceversion,'
            . 'newshortname,coursevisible,errorcode,errorparams,timecleaned');
        if ($job === false) {
            throw new moodle_exception('nopermissions', 'error', '', get_string('smoothlingua:import', 'mod_smoothlingua'));
        }

        $course = $job->courseid === null ? false : (self::live_courses([$job->courseid])[$job->courseid] ?? false);
        $diagnostic = self::diagnostic($job->errorcode, $job->errorparams);
        if ($job->status === 'cleanupblocked' && $job->terminaltarget === 'purged' && $job->activepieceid === null
                && in_array($job->errorcode, ['importpurgeconflict', 'importpurgefailed'], true)) {
            $cleanup = $diagnostic;
            $diagnostic = null;
        } else {
            $cleanup = self::cleanup_diagnostic($job);
        }
        return [
            'summary' => self::summary($job, $course, $userid),
            'lessons' => self::lesson_progress($importid),
            'pieces' => self::piece_progress($importid),
            'pending' => self::pending($job, $course, $userid, max(0, $afterchoiceid), self::page_size($choicepagesize)),
            'diagnostic' => $diagnostic,
            'cleanupdiagnostic' => $cleanup === $diagnostic ? null : $cleanup,
            'timecleaned' => $job->timecleaned === null ? null : (int) $job->timecleaned,
            'actions' => workflow::available_actions($job->status, $job->terminaltarget),
        ];
    }

    /**
     * Читает страницу журнала с одинаковой границей доступа для строк и общего количества.
     *
     * @param int $userid Идентификатор зрителя из аутентифицированного вызова.
     * @param int $page Номер страницы, начиная с нуля.
     * @param int $perpage Размер страницы, до 100.
     * @return array{items:list<Summary>,total:int,page:int,perpage:int}
     */
    public static function list(int $userid, int $page, int $perpage): array {
        global $DB;

        $conditions = workflow::access_conditions($userid);
        $page = max(0, $page);
        $perpage = self::page_size($perpage);
        $total = $DB->count_records('smoothlingua_import', $conditions);
        $items = [];
        if ($total > 0 && $page <= intdiv($total - 1, $perpage)) {
            $jobs = $DB->get_records(
                'smoothlingua_import', $conditions, 'timecreated DESC,id DESC', self::SUMMARY_FIELDS, $page * $perpage, $perpage,
            );
            $courseids = array_unique(array_filter(array_column($jobs, 'courseid')));
            $courses = self::live_courses($courseids);
            foreach ($jobs as $job) {
                $items[] = self::summary($job, $courses[$job->courseid] ?? false, $userid);
            }
        }
        return ['items' => $items, 'total' => $total, 'page' => $page, 'perpage' => $perpage];
    }

    /**
     * Нормализует размер страницы.
     *
     * @param int $size Запрошенный размер.
     * @return int Размер ограниченной выборки.
     */
    private static function page_size(int $size): int {
        return $size <= 0 ? self::DEFAULT_PAGE_SIZE : min(self::MAX_PAGE_SIZE, $size);
    }

    /**
     * Загружает курсы текущей страницы вместе с проверкой существования категории.
     *
     * @param array<int,int|string> $ids Связанные с заданиями идентификаторы курсов.
     * @return array<int,stdClass> Текущие записи штатных курсов.
     */
    private static function live_courses(array $ids): array {
        global $DB;

        if ($ids === []) {
            return [];
        }
        [$coursein, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'courseid');
        return $DB->get_records_sql(
            "SELECT c.id, c.fullname, c.category, c.format, c.visible, c.deletioninprogress
               FROM {course} c
               JOIN {course_categories} ct ON ct.id = c.category
              WHERE c.id $coursein",
            $params,
        );
    }

    /**
     * Собирает поля журнала и проверяет раскрытие живого курса.
     *
     * @param stdClass $job Запись задания.
     * @param stdClass|false $course Текущая запись курса, если существует.
     * @param int $userid Идентификатор зрителя.
     * @return Summary Данные для экранированного вывода.
     */
    private static function summary(stdClass $job, stdClass|false $course, int $userid): array {
        $livecourse = $course !== false && self::course_context($course, $userid) !== null;
        return [
            'id' => (int) $job->id,
            'zipname' => $job->zipname,
            'zipbytes' => (int) $job->zipbytes,
            'courseid' => $livecourse ? (int) $course->id : null,
            'coursetitle' => $livecourse ? $course->fullname : text_storage::decode($job->coursetitle),
            'mode' => $job->mode,
            'phase' => $job->phase,
            'status' => $job->status,
            'cleanupstate' => match (true) {
                $job->status === 'cleanupblocked' => 'blocked',
                $job->status === 'purging' || $job->terminaltarget === 'purged' => 'requested',
                default => null,
            },
            'timecreated' => (int) $job->timecreated,
            'timemodified' => (int) $job->timemodified,
            'timefinished' => $job->timefinished === null ? null : (int) $job->timefinished,
        ];
    }

    /**
     * Считает подтверждённые вехи уроков по журналу текущего импорта.
     *
     * @param int $importid Идентификатор разрешённого задания.
     * @return array{planned:int,prepared:int,published:int} Счётчики уроков.
     */
    private static function lesson_progress(int $importid): array {
        global $DB;

        $counts = $DB->get_record_sql(
            'SELECT COUNT(*) AS planned, COUNT(timeprepared) AS prepared, COUNT(timepublished) AS published
               FROM {smoothlingua_imp_lesson}
              WHERE importid = :importid',
            ['importid' => $importid],
            MUST_EXIST,
        );
        return [
            'planned' => (int) $counts->planned,
            'prepared' => (int) $counts->prepared,
            'published' => (int) $counts->published,
        ];
    }

    /**
     * Считает порции по строкам журнала, где повторные запуски обновляют ту же строку.
     *
     * @param int $importid Идентификатор разрешённого задания.
     * @return array{planned:int,done:int} Счётчики порций.
     */
    private static function piece_progress(int $importid): array {
        global $DB;

        $counts = $DB->get_record_sql(
            'SELECT COUNT(*) AS planned, COUNT(CASE WHEN status = :done THEN 1 END) AS done
               FROM {smoothlingua_imp_piece}
              WHERE importid = :importid',
            ['importid' => $importid, 'done' => 'done'],
            MUST_EXIST,
        );
        return ['planned' => (int) $counts->planned, 'done' => (int) $counts->done];
    }

    /**
     * Собирает форму только для инициатора действующего ожидания.
     *
     * @param stdClass $job Разрешённое задание.
     * @param stdClass|false $course Текущий связанный курс.
     * @param int $userid Идентификатор зрителя.
     * @param int $afterid Нижняя исключительная граница ID кандидатов.
     * @param int $size Число проверяемых кандидатов.
     * @return Pending|null Метаданные выбора и его текущая страница.
     */
    private static function pending(stdClass $job, stdClass|false $course, int $userid, int $afterid, int $size): ?array {
        $type = $job->pendingaction;
        if ($userid !== (int) $job->userid || $job->status !== 'awaitingchoice' || $job->phase !== 'planning'
                || (int) $job->choiceversion <= 0 || $job->activepieceid !== null || $job->terminaltarget !== null
                || !in_array($type, ['course', 'createcourse', 'root', 'scope'], true)) {
            return null;
        }

        $scopeid = $type === 'scope' && (int) $job->choicescopeid > 0 ? (int) $job->choicescopeid : null;
        [$options, $nextid] = match ($type) {
            'course' => self::course_options(text_storage::decode($job->coursetitle), $userid, $afterid, $size),
            'createcourse' => self::category_options($userid, $afterid, $size),
            'root', 'scope' => self::section_options($job, $course, $userid, $afterid, $size),
        };
        return [
            'type' => $type,
            'choiceversion' => (int) $job->choiceversion,
            'planscopeid' => $scopeid,
            'defaultshortname' => $type === 'createcourse' ? $job->newshortname : null,
            'defaultvisible' => $type === 'createcourse' ? (bool) $job->coursevisible : null,
            'options' => $options,
            'afterchoiceid' => $afterid,
            'nextafterchoiceid' => $nextid,
        ];
    }

    /**
     * Проверяет доступ к действительному курсу, учитывая скрытый курс, созданный инициатором импорта.
     *
     * @param stdClass $record Нативный курс.
     * @param int $userid Идентификатор зрителя.
     * @param bool $created Курс создан этим импортом и нужен инициатору для выбора места.
     * @return course|null Разрешённый контекст.
     */
    private static function course_context(stdClass $record, int $userid, bool $created = false): ?course {
        if ((int) $record->id === SITEID || (int) $record->category <= 0 || !empty($record->deletioninprogress)) {
            return null;
        }
        $context = course::instance((int) $record->id, IGNORE_MISSING);
        if ($context === false || !has_capability('moodle/course:manageactivities', $context, $userid)) {
            return null;
        }
        $canview = $created || !empty($record->visible) || has_capability('moodle/course:viewhiddencourses', $context, $userid);
        return $canview ? $context : null;
    }

    /**
     * Читает страницу точных совпадений по полному имени курса.
     *
     * @param string|null $title Исходное имя из манифеста.
     * @param int $userid Идентификатор инициатора.
     * @param int $afterid Нижняя исключительная граница ID.
     * @param int $size Число проверяемых строк.
     * @return array{list<Option>,?int} Доступные варианты и следующая граница.
     */
    private static function course_options(?string $title, int $userid, int $afterid, int $size): array {
        global $DB;

        if ($title === null || (str_contains($title, "\0") && $DB->get_dbfamily() === 'postgres')) {
            return [[], null];
        }
        $fullname = $DB->sql_equal('c.fullname', ':fullname', true, true);
        $rows = $DB->get_records_sql(
            "SELECT c.id, c.fullname, c.shortname, c.category, c.format, c.visible, c.deletioninprogress,
                    ct.name AS categoryname, ct.path AS categorypath, ct.visible AS categoryvisible
               FROM {course} c
               JOIN {course_categories} ct ON ct.id = c.category
              WHERE c.id > :afterid AND c.id <> :siteid AND $fullname
           ORDER BY c.id ASC",
            ['afterid' => $afterid, 'siteid' => SITEID, 'fullname' => $title],
            0,
            $size + 1,
        );
        return self::option_page($rows, $size, static function (stdClass $row) use ($title, $userid): ?array {
            if ($row->fullname !== $title || $row->format !== 'topics' || self::course_context($row, $userid) === null) {
                return null;
            }
            $category = (object) [
                'id' => $row->category,
                'name' => $row->categoryname,
                'path' => $row->categorypath,
                'visible' => $row->categoryvisible,
            ];
            return self::option((int) $row->id, $row->fullname, self::category_path($category, $userid), $row->shortname);
        });
    }

    /**
     * Читает страницу категорий, где инициатор может создать курс.
     *
     * @param int $userid Идентификатор инициатора.
     * @param int $afterid Нижняя исключительная граница ID.
     * @param int $size Число проверяемых строк.
     * @return array{list<Option>,?int} Доступные варианты и следующая граница.
     */
    private static function category_options(int $userid, int $afterid, int $size): array {
        global $DB;

        $rows = $DB->get_records_select(
            'course_categories', 'id > :afterid', ['afterid' => $afterid], 'id ASC', 'id,name,path,visible', 0, $size + 1,
        );
        return self::option_page($rows, $size, static function (stdClass $row) use ($userid): ?array {
            $context = coursecat::instance((int) $row->id, IGNORE_MISSING);
            if ($context === false || !has_capability('moodle/course:create', $context, $userid)) {
                return null;
            }
            $path = self::category_path($row, $userid);
            return $path === null ? null : self::option((int) $row->id, $row->name, $path);
        });
    }

    /**
     * Возвращает полный путь категории, когда разрешено видеть каждое его звено.
     *
     * @param stdClass $category Нативная категория с ID, именем, путём и видимостью.
     * @param int $userid Идентификатор зрителя.
     * @return string|null Полный доступный путь.
     */
    private static function category_path(stdClass $category, int $userid): ?string {
        global $DB;

        if (!core_course_category::can_view_category($category, $userid)) {
            return null;
        }
        $ids = explode('/', trim($category->path, '/'));
        if ((int) array_pop($ids) !== (int) $category->id) {
            return null;
        }
        $ancestors = $ids === [] ? [] : $DB->get_records_list('course_categories', 'id', $ids, '', 'id,name,visible');
        $names = [];
        foreach ($ids as $id) {
            $ancestor = $ancestors[$id] ?? null;
            if ($ancestor === null || !core_course_category::can_view_category($ancestor, $userid)) {
                return null;
            }
            $names[] = $ancestor->name;
        }
        $names[] = $category->name;
        return implode(' / ', $names);
    }

    /**
     * Выбирает страницу обычных либо делегированных разделов из реального целевого курса.
     *
     * @param stdClass $job Задание с текущим ожиданием.
     * @param stdClass|false $record Курс, связанный с заданием.
     * @param int $userid Идентификатор инициатора.
     * @param int $afterid Нижняя исключительная граница ID.
     * @param int $size Число проверяемых строк.
     * @return array{list<Option>,?int} Доступные варианты и следующая граница.
     */
    private static function section_options(stdClass $job, stdClass|false $record, int $userid, int $afterid, int $size): array {
        global $DB;

        if ($record === false || $record->format !== 'topics') {
            return [[], null];
        }
        $context = self::course_context($record, $userid, !empty($job->createdcourse));
        if ($context === null) {
            return [[], null];
        }
        if ($job->pendingaction === 'root') {
            $root = ['importid' => $job->id, 'status' => 'pending', 'kind' => 'root', 'parentid' => null];
            if ($job->choicescopeid !== null) {
                $root['id'] = $job->choicescopeid;
            }
            return $DB->record_exists('smoothlingua_imp_scope', $root)
                ? self::ordinary_sections($context, $userid, $afterid, $size)
                : [[], null];
        }
        $scope = $DB->get_record('smoothlingua_imp_scope', [
            'id' => $job->choicescopeid, 'importid' => $job->id, 'status' => 'pending',
        ], 'id,importid,parentid,kind,title');
        if ($scope === false || !in_array($scope->kind, ['unit', 'section'], true)) {
            return [[], null];
        }
        $title = text_storage::decode($scope->title);
        if ($title === null || (str_contains($title, "\0") && $DB->get_dbfamily() === 'postgres')) {
            return [[], null];
        }
        if ($scope->kind === 'unit') {
            return $scope->parentid === null ? self::ordinary_sections($context, $userid, $afterid, $size, $title) : [[], null];
        }
        return self::subsection_options($scope, $title, $context, $userid, $afterid, $size);
    }

    /**
     * Читает страницу обычных разделов, либо одноимённых юнитов при указанном названии.
     *
     * @param course $context Контекст подтверждённого курса.
     * @param int $userid Идентификатор инициатора.
     * @param int $afterid Нижняя исключительная граница ID.
     * @param int $size Число проверяемых строк.
     * @param string|null $title Точное имя юнита либо NULL для корня.
     * @return array{list<Option>,?int} Доступные варианты и следующая граница.
     */
    private static function ordinary_sections(course $context, int $userid, int $afterid, int $size, ?string $title = null): array {
        global $DB;

        $select = 'course = :courseid AND id > :afterid AND (component IS NULL OR component = :emptycomponent)
            AND section >= :minsection';
        $params = [
            'courseid' => $context->instanceid, 'afterid' => $afterid, 'emptycomponent' => '', 'minsection' => (int) ($title !== null),
        ];
        if ($title !== null) {
            $select .= ' AND ' . $DB->sql_equal('name', ':title', true, true);
            $params['title'] = $title;
        }
        $rows = $DB->get_records_select('course_sections', $select, $params, 'id ASC', 'id,name,section,visible', 0, $size + 1);
        $hidden = has_capability('moodle/course:viewhiddensections', $context, $userid);
        return self::option_page($rows, $size, static function (stdClass $row) use ($title, $hidden): ?array {
            if (($title !== null && $row->name !== $title) || (empty($row->visible) && !$hidden)) {
                return null;
            }
            return self::option((int) $row->id, self::section_title($row));
        });
    }

    /**
     * Читает страницу одноимённых подразделов под подтверждённым физическим родителем.
     *
     * @param stdClass $scope План ожидаемого подраздела.
     * @param string $title Точное имя из манифеста.
     * @param course $context Контекст подтверждённого курса.
     * @param int $userid Идентификатор инициатора.
     * @param int $afterid Нижняя исключительная граница ID.
     * @param int $size Число проверяемых строк.
     * @return array{list<Option>,?int} Доступные варианты и следующая граница.
     */
    private static function subsection_options(
        stdClass $scope,
        string $title,
        course $context,
        int $userid,
        int $afterid,
        int $size,
    ): array {
        $parent = self::subsection_parent($scope, (int) $context->instanceid);
        $hidden = has_capability('moodle/course:viewhiddensections', $context, $userid);
        if ($parent === false || (empty($parent->visible) && !$hidden)) {
            return [[], null];
        }
        $rows = self::subsection_rows((int) $context->instanceid, (int) $parent->id, $title, $afterid, $size);
        $sequence = array_fill_keys(explode(',', (string) $parent->sequence), true);
        $parenttitle = self::section_title($parent);
        $tooption = static function (stdClass $row) use ($title, $hidden, $sequence, $parenttitle, $userid): ?array {
            if ($row->name !== $title || !isset($sequence[$row->cmid]) || (empty($row->visible) && !$hidden)) {
                return null;
            }
            if (empty($row->cmvisible)) {
                $context = module::instance((int) $row->cmid, IGNORE_MISSING);
                if ($context === false || !has_capability('moodle/course:viewhiddenactivities', $context, $userid)) {
                    return null;
                }
            }
            return self::option((int) $row->id, $row->name, parenttitle: $parenttitle);
        };
        return self::option_page($rows, $size, $tooption);
    }

    /**
     * Подтверждает принадлежность физического родителя текущему плану и курсу.
     *
     * @param stdClass $scope План ожидаемого подраздела.
     * @param int $courseid Идентификатор выбранного курса.
     * @return stdClass|false Родитель с ограниченной нативной последовательностью.
     */
    private static function subsection_parent(stdClass $scope, int $courseid): stdClass|false {
        global $DB;

        $length = $DB->sql_length('cs.sequence');
        return $DB->get_record_sql(
            "SELECT cs.id, cs.name, cs.section, cs.visible, cs.sequence
               FROM {smoothlingua_imp_scope} p
               JOIN {course_sections} cs ON cs.id = p.sectionid AND cs.course = :courseid
              WHERE p.id = :parentid AND p.importid = :importid
                AND p.kind IN ('root', 'unit') AND p.status IN ('resolved', 'materialized')
                AND (cs.component IS NULL OR cs.component = :emptycomponent) AND cs.section >= 0
                AND (cs.sequence IS NULL OR $length <= :sequencelimit)",
            [
                'courseid' => $courseid, 'parentid' => $scope->parentid, 'importid' => $scope->importid,
                'emptycomponent' => '', 'sequencelimit' => deadline::profile()['maxsequencebytes'],
            ],
        );
    }

    /**
     * Читает страницу делегированных разделов, связанных с одним действующим владельцем Subsection.
     *
     * @param int $courseid Идентификатор выбранного курса.
     * @param int $parentid Идентификатор физического родителя.
     * @param string $title Точное имя делегированного раздела.
     * @param int $afterid Нижняя исключительная граница ID.
     * @param int $size Число проверяемых строк.
     * @return array<int,stdClass> Нативные строки страницы с одной строкой продолжения.
     */
    private static function subsection_rows(int $courseid, int $parentid, string $title, int $afterid, int $size): array {
        global $DB;

        $name = $DB->sql_equal('ds.name', ':title', true, true);
        return $DB->get_records_sql(
            "SELECT ds.id, ds.name, ds.visible, cm.id AS cmid, cm.visible AS cmvisible
               FROM {course_sections} ds
               JOIN {subsection} sub ON sub.id = ds.itemid AND sub.course = ds.course
               JOIN {course_modules} cm ON cm.instance = sub.id AND cm.course = ds.course AND cm.section = :parentid
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
              WHERE ds.course = :courseid AND ds.component = :component AND ds.id > :afterid
                AND cm.deletioninprogress = 0 AND $name
                AND NOT EXISTS (SELECT 1 FROM {course_sections} otherds
                                 WHERE otherds.component = ds.component AND otherds.itemid = ds.itemid AND otherds.id <> ds.id)
                AND NOT EXISTS (SELECT 1 FROM {course_modules} othercm
                                 WHERE othercm.module = cm.module AND othercm.instance = cm.instance
                                   AND othercm.deletioninprogress = 0 AND othercm.id <> cm.id)
           ORDER BY ds.id ASC",
            [
                'parentid' => $parentid, 'modname' => 'subsection', 'courseid' => $courseid,
                'component' => 'mod_subsection', 'afterid' => $afterid, 'title' => $title,
            ],
            0,
            $size + 1,
        );
    }

    /**
     * Даёт нативное имя обычной секции без загрузки modinfo всего курса.
     *
     * @param stdClass $section Обычный раздел курса Topics.
     * @return string Имя для экранированного вывода.
     */
    private static function section_title(stdClass $section): string {
        if ($section->name !== null && $section->name !== '') {
            return $section->name;
        }
        return get_string((int) $section->section === 0 ? 'section0name' : 'newsection', 'format_topics');
    }

    /**
     * Продвигает курсор по проверенным ID, даже если операция скрыла всю текущую группу.
     *
     * @param array<int,stdClass> $rows Строки по возрастанию ID с возможной строкой продолжения.
     * @param int $size Число проверяемых кандидатов.
     * @param callable(stdClass):(?Option) $tooption Проверка и преобразование одной строки.
     * @return array{list<Option>,?int} Доступные варианты и следующая граница.
     */
    private static function option_page(array $rows, int $size, callable $tooption): array {
        $hasnext = count($rows) > $size;
        if ($hasnext) {
            array_pop($rows);
        }
        $options = [];
        foreach ($rows as $row) {
            $option = $tooption($row);
            if ($option !== null) {
                $options[] = $option;
            }
        }
        return [$options, $hasnext ? (int) array_key_last($rows) : null];
    }

    /**
     * Формирует единый вариант для серверной формы.
     *
     * @param int $id Идентификатор реального объекта.
     * @param string $title Отображаемое имя.
     * @param string|null $categorypath Доступный путь категории.
     * @param string|null $shortname Короткое имя курса.
     * @param string|null $parenttitle Имя родительского раздела.
     * @return Option Данные для экранированного вывода.
     */
    private static function option(
        int $id, string $title, ?string $categorypath = null, ?string $shortname = null, ?string $parenttitle = null,
    ): array {
        return [
            'id' => $id, 'title' => $title, 'categorypath' => $categorypath, 'shortname' => $shortname, 'parenttitle' => $parenttitle,
        ];
    }

    /**
     * Читает диагностику уборки из её активной либо окончательно отказавшей порции.
     *
     * @param stdClass $job Задание с текущей фазой и указателем порции.
     * @return Diagnostic|null Дополнительная диагностика уборки.
     */
    private static function cleanup_diagnostic(stdClass $job): ?array {
        global $DB;

        if ($job->phase !== 'cleaning'
                || ($job->activepieceid === null && !in_array($job->status, ['failed', 'cleanupblocked'], true))) {
            return null;
        }
        [$phasein, $params] = $DB->get_in_or_equal(self::CLEANUP_PHASES, SQL_PARAMS_NAMED, 'cleanphase');
        $select = "importid = :importid AND phase $phasein AND errorcode IS NOT NULL";
        $params['importid'] = $job->id;
        if ($job->activepieceid === null) {
            $select .= ' AND status = :failed';
            $params['failed'] = 'failed';
        } else {
            $select .= ' AND id = :activepieceid';
            $params['activepieceid'] = $job->activepieceid;
        }
        $rows = $DB->get_records_select(
            'smoothlingua_imp_piece', $select, $params, 'sortindex DESC', 'id,errorcode,errorparams', 0, 1,
        );
        $piece = reset($rows);
        return $piece === false ? null : self::diagnostic($piece->errorcode, $piece->errorparams);
    }

    /**
     * Возвращает локализуемый код и ограниченные параметры журнала.
     *
     * @param string|null $code Записанный код ошибки.
     * @param string|null $json Записанные параметры.
     * @return Diagnostic|null Данные для перевода и экранирования.
     */
    private static function diagnostic(?string $code, ?string $json): ?array {
        if ($code === null || $code === '') {
            return null;
        }
        $known = in_array($code, self::DIAGNOSTIC_CODES, true);
        $acceptsnode = $code === 'multifillmarkup' || $code === 'importprofilelimit';
        $maxscalarbytes = $acceptsnode ? deadline::profile()['maxscalarbytes'] : 0;
        // В JSON один декодированный байт ID может занимать шесть байтов, остальные поля имеют запас.
        $jsonlimit = $acceptsnode ? 6 * $maxscalarbytes + 8192 : self::DIAGNOSTIC_JSON_LIMIT;
        $jsonbytes = $json === null ? 0 : strlen($json);
        $values = $known && $json !== null && $jsonbytes <= $jsonlimit ? json_decode($json, true, 4) : null;
        // Строгий json_decode уже проверил UTF-8. Управляющие символы ID экранируются при выводе.
        $nodesourceid = $values['nodesourceid'] ?? null;
        if (!$acceptsnode || !is_string($nodesourceid) || strlen($nodesourceid) > $maxscalarbytes) {
            $nodesourceid = null;
        }
        if ($jsonbytes > self::DIAGNOSTIC_JSON_LIMIT && $nodesourceid === null) {
            $values = null;
        }
        $params = [];
        foreach (self::DIAGNOSTIC_FIELDS as $field => $type) {
            $value = $values[$field] ?? null;
            $params[$field] = $type === 'int' ? (is_int($value) ? $value : null) : self::diagnostic_text($value, $type);
        }
        if ($code === 'multifillmarkup' && !in_array($params['reason'], self::MULTIFILL_REASONS, true)) {
            $params['reason'] = null;
        }
        $params['nodesourceid'] = $nodesourceid;
        foreach (self::MULTIFILL_POSITION_FIELDS as $field) {
            $value = $values[$field] ?? null;
            $params[$field] = $code === 'multifillmarkup' && is_int($value) ? $value : null;
        }
        return ['code' => $known ? $code : 'importio', 'params' => $params];
    }

    /**
     * Проверяет текстовое поле по его формату перед передачей интерфейсу.
     *
     * @param mixed $value Значение из JSON диагностики.
     * @param string $type Набор символов для поля.
     * @return string|null Безопасное значение для экранированного вывода.
     */
    private static function diagnostic_text(mixed $value, string $type): ?string {
        if (!is_string($value) || mb_strlen($value, 'UTF-8') > 1024 || preg_match('/[[:cntrl:]]/u', $value) !== 0) {
            return null;
        }
        $valid = match ($type) {
            'token' => preg_match('/\A[a-zA-Z0-9_][a-zA-Z0-9_.:-]*\z/', $value) === 1,
            'entry' => $value !== '' && !str_starts_with($value, '/') && !str_contains($value, '\\')
                && preg_match('/\A[a-zA-Z][a-zA-Z0-9+.-]*:/', $value) !== 1 && !in_array('..', explode('/', $value), true),
            'pointer' => $value === '' || (str_starts_with($value, '/') && preg_match('/~(?![01])/', $value) === 0),
        };
        return $valid ? $value : null;
    }
}
