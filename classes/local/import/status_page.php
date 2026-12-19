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
use core\context_helper;
use core_course\constants;
use core_course_category;
use core_courseformat\base as course_format;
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
 *     timecreated:int,timemodified:int,timefinished:?int,actions:list<string>}
 * @phpstan-type Option array{id:int,title:string,categorypath:?string,shortname:?string,parenttitle:?string,categoryvisible?:bool}
 * @phpstan-type CourseOption array{courseid:int,fullname:string,shortname:string,categorypath:string,
 *     visible:bool,canchangevisibility:bool,exact:bool}
 * @phpstan-type Pending array{type:'root'|'scope',choiceversion:int,planscopeid:?int,options:list<Option>,
 *     afterchoiceid:int,nextafterchoiceid:?int}|array{type:'course',choiceversion:int}
 *     |array{type:'course',choiceversion:int,defaultfullname:string,defaultshortname:string,defaultcategoryid:?int,
 *            defaultvisible:bool,options:list<CourseOption>,afterchoiceid:int,nextafterchoiceid:?int,coursesearch:string,
 *            categories:array<int,string>,manifestfullname:?string,summary:?string,summaryformat:?int}
 * @phpstan-type Diagnostic array{code:string,params:array{operation:?string,entryname:?string,pointer:?string,
 *     field:?string,subjectid:?int,limit:?int,actual:?int,reason:?string,firstindex:?int,secondindex:?int,
 *     nodesourceid:?string,bodyindex:?int,byteoffset:?int,line:?int,column:?int}}
 */
final class status_page {
    /** @var int Обычный размер страницы. */
    private const int DEFAULT_PAGE_SIZE = 25;

    /** @var int Максимальное число строк на странице. */
    private const int MAX_PAGE_SIZE = 100;

    /** @var string Контексты, необходимые для прав на курс и его категорию. */
    private const string COURSE_CONTEXT_JOINS = 'LEFT JOIN {context} cx ON cx.contextlevel = :courselevel AND cx.instanceid = c.id
        LEFT JOIN {context} tx ON tx.contextlevel = :categorylevel AND tx.instanceid = ct.id';

    /** @var string Поля задания в обзорном списке. */
    private const string SUMMARY_FIELDS = 'id,userid,zipname,zipbytes,courseid,createdcourse,coursetitle,mode,phase,status,terminaltarget,'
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
        'coursematchunavailable', 'coursealreadyvisible', 'coursetargetchanged', 'coursevisibilitychanged', 'duplicateid', 'identitycollision',
        'importactorunavailable', 'importcoursechoicerequired', 'importdefer_budget', 'importdefer_lock', 'importdefer_nativedelete',
        'importdefer_reservation', 'importio', 'importnativedeletetimeout', 'importpermissiondenied', 'importprofilelimit',
        'importpurgeconflict', 'importpurgefailed', 'importretryexhausted', 'importworkspacemissing',
        'importcourseformatunsupported', 'importsummaryunsafe', 'importsummaryfilesinvalid', 'importtargetunavailable',
        'invalidcontentlink',
        'invalidmoodlename', 'jsoninvalid', 'jsonschemainvalid', 'lessontargetchanged', 'manifestorder',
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
     * @param string|null $coursesearch Поиск по названию курса, пустая строка запрашивает совпадения.
     * @return array{summary:Summary,lessons:array{planned:int,prepared:int,published:int},pieces:array{planned:int,done:int},
     *     pending:?Pending,diagnostic:?Diagnostic,cleanupdiagnostic:?Diagnostic,timecleaned:?int,
     *     actions:list<'pause'|'resume'|'cleanup'>}
     */
    public static function get(
        int $importid,
        int $userid,
        int $afterchoiceid = 0,
        int $choicepagesize = 25,
        ?string $coursesearch = null,
    ): array {
        global $DB;

        $conditions = self::access_conditions($importid, $userid, $coursesearch !== null);
        $DB->mark_tables_for_primary('smoothlingua_import', 'context', 'course', 'course_categories');
        $fields = self::SUMMARY_FIELDS
            . ',activepieceid,pendingaction,choicescopeid,choiceversion,errorcode,errorparams,timecleaned';
        if ($coursesearch !== null) {
            $fields .= ',newfullname,newshortname,newcategoryid,coursevisible,newsummary,newsummaryformat';
        }
        $job = $DB->get_record('smoothlingua_import', $conditions, $fields);
        if ($job === false) {
            self::deny_access();
        }

        $course = $job->courseid === null ? false : (self::live_courses([$job->courseid])[$job->courseid] ?? false);
        $summary = self::summary($job, $course, $userid);
        $diagnostic = self::diagnostic($job->errorcode, $job->errorparams);
        if ($job->status === 'cleanupblocked' && $job->terminaltarget === 'purged' && $job->activepieceid === null
                && in_array($job->errorcode, ['importpurgeconflict', 'importpurgefailed'], true)) {
            $cleanup = $diagnostic;
            $diagnostic = null;
        } else {
            $cleanup = self::cleanup_diagnostic($job);
        }
        return [
            'summary' => $summary,
            'lessons' => self::lesson_progress($importid),
            'pieces' => self::piece_progress($importid),
            'pending' => self::pending(
                $job,
                $course,
                $userid,
                max(0, $afterchoiceid),
                self::page_size($choicepagesize),
                $coursesearch,
            ),
            'diagnostic' => $diagnostic,
            'cleanupdiagnostic' => $cleanup === $diagnostic ? null : $cleanup,
            'timecleaned' => $job->timecleaned === null ? null : (int) $job->timecleaned,
            'actions' => $summary['actions'],
        ];
    }

    /**
     * Проверяет автора перед обработкой формы цели без чтения сведений о задании.
     *
     * @param int $importid Идентификатор задания.
     * @param int $userid Текущий импортёр.
     */
    public static function require_owner(int $importid, int $userid): void {
        global $DB;
        $conditions = self::access_conditions($importid, $userid, true);
        $DB->mark_tables_for_primary('smoothlingua_import');
        if (!$DB->record_exists('smoothlingua_import', $conditions)) {
            self::deny_access();
        }
    }

    /**
     * Составляет область запроса для отчёта или формы инициатора.
     *
     * @param int $importid Идентификатор задания.
     * @param int $userid Текущий импортёр.
     * @param bool $owneronly Данные нужны только инициатору.
     * @return array<string,int> Условия чтения журнала.
     */
    private static function access_conditions(int $importid, int $userid, bool $owneronly): array {
        if ($importid <= 0) {
            throw new invalid_parameter_exception();
        }
        $conditions = workflow::access_conditions($userid);
        return ['id' => $importid] + ($owneronly ? ['userid' => $userid] : $conditions);
    }

    /** Возвращает общий отказ для отсутствующего и чужого задания. */
    private static function deny_access(): never {
        throw new moodle_exception('nopermissions', 'error', '', get_string('smoothlingua:import', 'mod_smoothlingua'));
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
        $DB->mark_tables_for_primary('smoothlingua_import', 'context', 'course', 'course_categories');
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
        $contextjoins = self::COURSE_CONTEXT_JOINS;
        $courses = $DB->get_records_sql(
            "SELECT c.id, c.fullname, c.category, c.format, c.visible, c.deletioninprogress,
                    ct.visible AS categoryvisible, cx.id AS coursecontextid, tx.id AS categorycontextid
               FROM {course} c
               JOIN {course_categories} ct ON ct.id = c.category
               $contextjoins
              WHERE c.id $coursein",
            $params + ['courselevel' => course::LEVEL, 'categorylevel' => coursecat::LEVEL],
        );
        self::preload_contexts($courses);
        return $courses;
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
        $livecourse = $course !== false
            && self::can_project_course($course, $userid, self::may_view_staged_course($job, $userid));
        $coursetitle = $livecourse ? $course->fullname : ($job->courseid === null ? text_storage::decode($job->coursetitle) : null);
        return [
            'id' => (int) $job->id,
            'zipname' => $job->zipname,
            'zipbytes' => (int) $job->zipbytes,
            'courseid' => $livecourse ? (int) $course->id : null,
            'coursetitle' => $coursetitle,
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
            'actions' => workflow::available_actions($job->status, $job->terminaltarget),
        ];
    }

    /**
     * Передаёт общему предикату фактическую категорию из выборки страницы.
     *
     * @param stdClass $course Курс и поля его категории.
     * @param int $userid Идентификатор зрителя.
     * @param bool $staged Допустим ли показ скрытого курса на время незавершённого импорта.
     * @return bool Доступна ли зрителю живая цель.
     */
    private static function can_project_course(stdClass $course, int $userid, bool $staged = false): bool {
        if (empty($course->coursecontextid) || empty($course->categorycontextid)) {
            return false;
        }
        $category = (object) ['id' => $course->category, 'visible' => $course->categoryvisible];
        return choices::can_use_course_in_category($course, $category, $userid, $staged);
    }

    /**
     * Разрешает временный показ скрытого курса автору его незавершённого импорта.
     *
     * @param stdClass $job Запись задания.
     * @param int $userid Идентификатор зрителя.
     * @return bool Допустимо ли исключение из обычной проверки видимости.
     */
    private static function may_view_staged_course(stdClass $job, int $userid): bool {
        return (int) $job->userid === $userid && (bool) $job->createdcourse && $job->timefinished === null
            && in_array($job->status, ['queued', 'running', 'retrying', 'awaitingchoice', 'paused'], true)
            && !in_array($job->terminaltarget, ['failed', 'purged'], true);
    }

    /**
     * Готовит контексты текущей страницы для штатных проверок Moodle.
     *
     * @param array<int,stdClass> $courses Строки выбранных курсов и категорий.
     * @param array<int,stdClass> $ancestors Категории из путей текущей страницы поиска.
     */
    private static function preload_contexts(array $courses, array $ancestors = []): void {
        $ids = array_unique(array_filter([
            ...array_column($courses, 'coursecontextid'),
            ...array_column($courses, 'categorycontextid'),
            ...array_column($ancestors, 'contextid'),
        ]));
        foreach (array_chunk($ids, 500) as $chunk) {
            context_helper::preload_contexts_by_id($chunk);
        }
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
     * @param string|null $search Поиск на шаге цели, null для карточки.
     * @return Pending|null Метаданные выбора и его текущая страница.
     */
    private static function pending(
        stdClass $job,
        stdClass|false $course,
        int $userid,
        int $afterid,
        int $size,
        ?string $search,
    ): ?array {
        $type = $job->pendingaction;
        if ($userid !== (int) $job->userid || $job->status !== 'awaitingchoice' || $job->phase !== 'planning'
                || (int) $job->choiceversion <= 0 || $job->activepieceid !== null || $job->terminaltarget !== null
                || !in_array($type, ['course', 'root', 'scope'], true)) {
            return null;
        }
        $pending = ['type' => $type, 'choiceversion' => (int) $job->choiceversion];
        if ($type === 'course') {
            return $search === null ? $pending : $pending + self::course_pending($job, $userid, $afterid, $size, $search);
        }
        if ($search !== null) {
            return null;
        }
        [$options, $nextid] = self::section_options($job, $course, $userid, $afterid, $size);
        return $pending + [
            'planscopeid' => $type === 'scope' && (int) $job->choicescopeid > 0 ? (int) $job->choicescopeid : null,
            'options' => $options,
            'afterchoiceid' => $afterid,
            'nextafterchoiceid' => $nextid,
        ];
    }

    /**
     * Собирает только для инициатора данные обеих ветвей формы цели.
     *
     * @param stdClass $job Задание в ожидании цели.
     * @param int $userid Инициатор.
     * @param int $afterid Нижняя граница выборки.
     * @param int $size Размер выборки.
     * @param string $search Введённая строка поиска, пустая для совпадений по манифесту.
     * @return array Поля формы выбора цели.
     */
    private static function course_pending(stdClass $job, int $userid, int $afterid, int $size, string $search): array {
        $title = text_storage::decode($job->coursetitle);
        [$options, $nextid] = self::course_options($title, $search, $userid, $afterid, $size);
        $suggestion = $title ?? '';
        if ($suggestion !== clean_param($suggestion, PARAM_TEXT) || str_contains($suggestion, "\0")) {
            $suggestion = '';
        }
        return [
            'defaultfullname' => $job->newfullname ?? (
                mb_strlen($suggestion, 'UTF-8') <= constants::FULLNAME_MAXIMUM_LENGTH ? $suggestion : ''
            ),
            'defaultshortname' => $job->newshortname ?? (
                mb_strlen($suggestion, 'UTF-8') <= constants::SHORTNAME_MAXIMUM_LENGTH ? $suggestion : ''
            ),
            'defaultcategoryid' => $job->newcategoryid === null ? null : (int) $job->newcategoryid,
            'defaultvisible' => (bool) $job->coursevisible,
            'options' => $options,
            'afterchoiceid' => $afterid,
            'nextafterchoiceid' => $nextid,
            'coursesearch' => $search,
            'categories' => core_course_category::make_categories_list('moodle/course:create'),
            'manifestfullname' => $title,
            'summary' => $job->newsummary,
            'summaryformat' => $job->newsummaryformat === null ? null : (int) $job->newsummaryformat,
        ];
    }

    /**
     * Читает страницу точных совпадений или результатов поиска по полному и краткому имени.
     *
     * @param string|null $title Исходное имя из манифеста.
     * @param string $search Строка поиска, пустая для совпадений по манифесту.
     * @param int $userid Идентификатор инициатора.
     * @param int $afterid Нижняя исключительная граница ID.
     * @param int $size Число проверяемых строк.
     * @return array{list<CourseOption>,?int} Доступные варианты и следующая граница.
     */
    private static function course_options(?string $title, string $search, int $userid, int $afterid, int $size): array {
        global $DB;

        $param = $search === '' ? $title : $search;
        if ($param === null || str_contains($param, "\0")) {
            return [[], null];
        }
        [$condition, $params] = $search === '' ? [
            $DB->sql_equal('c.fullname', ':fullname', true, true),
            ['fullname' => $param],
        ] : [
            '(' . $DB->sql_like('c.fullname', ':fullname', false) . ' OR ' . $DB->sql_like('c.shortname', ':shortname', false) . ')',
            array_fill_keys(['fullname', 'shortname'], '%' . $DB->sql_like_escape($param) . '%'),
        ];
        $contextjoins = self::COURSE_CONTEXT_JOINS;
        $rows = $DB->get_records_sql(
            "SELECT c.id, c.fullname, c.shortname, c.category, c.visible, c.deletioninprogress,
                    ct.name AS categoryname, ct.path AS categorypath, ct.visible AS categoryvisible,
                    cx.id AS coursecontextid, tx.id AS categorycontextid
               FROM {course} c
               JOIN {course_categories} ct ON ct.id = c.category
               $contextjoins
              WHERE c.id > :afterid AND c.id <> :siteid AND $condition
           ORDER BY c.id ASC",
            $params + ['afterid' => $afterid, 'siteid' => SITEID, 'courselevel' => course::LEVEL, 'categorylevel' => coursecat::LEVEL],
            0,
            $size + 1,
        );
        $page = array_slice($rows, 0, $size, true);
        $ancestors = self::category_ancestors($page);
        self::preload_contexts($page, $ancestors);
        return self::option_page($rows, $size, static function (stdClass $row) use ($title, $search, $userid, $ancestors): ?array {
            $exact = $row->fullname === $title;
            if ((!$exact && $search === '') || !self::can_project_course($row, $userid)) {
                return null;
            }
            $path = self::category_path($row, $ancestors, $userid);
            return [
                'courseid' => (int) $row->id,
                'fullname' => $row->fullname,
                'shortname' => $row->shortname,
                'categorypath' => $path ?? '',
                'visible' => (bool) $row->visible,
                'canchangevisibility' => has_capability('moodle/course:visibility', course::instance((int) $row->id), $userid),
                'exact' => $exact,
            ];
        });
    }

    /**
     * Читает предков категорий только для проверяемых строк страницы.
     *
     * @param array<int,stdClass> $courses Курсы с путями категорий.
     * @return array<int,stdClass> Предки с именами, видимостью и ID контекстов.
     */
    private static function category_ancestors(array $courses): array {
        global $DB;

        $ids = [];
        foreach ($courses as $course) {
            $path = explode('/', trim($course->categorypath, '/'));
            array_pop($path);
            foreach ($path as $id) {
                $ids[(int) $id] = true;
            }
        }
        $ancestors = [];
        foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'ancestor');
            $ancestors += $DB->get_records_sql(
                "SELECT ct.id, ct.name, ct.visible, ctx.id AS contextid
                   FROM {course_categories} ct
              LEFT JOIN {context} ctx ON ctx.contextlevel = :level AND ctx.instanceid = ct.id
                  WHERE ct.id $in",
                $params + ['level' => coursecat::LEVEL],
            );
        }
        return $ancestors;
    }

    /**
     * Формирует путь для уже разрешённой категории, если виден каждый предок.
     *
     * @param stdClass $course Курс с именем и путём разрешённой категории.
     * @param array<int,stdClass> $ancestors Категории из путей страницы.
     * @param int $userid Идентификатор зрителя.
     * @return string|null Полный доступный путь.
     */
    private static function category_path(stdClass $course, array $ancestors, int $userid): ?string {
        $ids = explode('/', trim($course->categorypath, '/'));
        if ((int) array_pop($ids) !== (int) $course->category) {
            return null;
        }
        $names = [];
        foreach ($ids as $id) {
            $ancestor = $ancestors[$id] ?? null;
            if ($ancestor === null || empty($ancestor->contextid) || !core_course_category::can_view_category($ancestor, $userid)) {
                return null;
            }
            $names[] = $ancestor->name;
        }
        $names[] = $course->categoryname;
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
        global $CFG, $DB;

        if ($record === false || !self::can_project_course($record, $userid, self::may_view_staged_course($job, $userid))) {
            return [[], null];
        }
        require_once($CFG->dirroot . '/course/format/lib.php');
        $context = course::instance((int) $record->id);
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
        $format = course_get_format((int) $context->instanceid);
        return self::option_page($rows, $size, static function (stdClass $row) use ($title, $context, $userid, $format): ?array {
            if (($title !== null && $row->name !== $title)
                    || !placement::can_view_section((bool) $row->visible, $context, $userid)) {
                return null;
            }
            return self::option((int) $row->id, self::section_title($row, $format));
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
        if ($parent === false || !placement::can_view_section((bool) $parent->visible, $context, $userid)) {
            return [[], null];
        }
        $rows = self::subsection_rows((int) $context->instanceid, (int) $parent->id, $title, $afterid, $size);
        $sequence = array_fill_keys(explode(',', (string) $parent->sequence), true);
        $parenttitle = self::section_title($parent, course_get_format((int) $context->instanceid));
        $tooption = static function (stdClass $row) use ($title, $context, $sequence, $parenttitle, $userid): ?array {
            if ($row->name !== $title || !isset($sequence[$row->cmid])
                    || !placement::can_view_section((bool) $row->visible, $context, $userid)
                    || !placement::can_view_subsection_module((bool) $row->cmvisible, (int) $row->cmid, $userid)) {
                return null;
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
     * @param stdClass $section Обычный раздел курса.
     * @param course_format $format Действующий формат курса.
     * @return string Имя для экранированного вывода.
     */
    private static function section_title(stdClass $section, course_format $format): string {
        if ($section->name !== null && $section->name !== '') {
            return $section->name;
        }
        return $format->get_default_section_name($section);
    }

    /**
     * Продвигает курсор по проверенным ID, даже если операция скрыла всю текущую группу.
     *
     * @param array<int,stdClass> $rows Строки по возрастанию ID с возможной строкой продолжения.
     * @param int $size Число проверяемых кандидатов.
     * @template T of Option|CourseOption
     * @param callable(stdClass):(?T) $tooption Проверка и преобразование одной строки.
     * @return array{list<T>,?int} Доступные варианты и следующая граница.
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
