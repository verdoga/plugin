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

namespace mod_smoothlingua\privacy;

use core\context;
use core\context\module;
use core\context\system;
use core\lock\lock_config;
use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\provider as metadata_provider;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\core_userlist_provider;
use core_privacy\local\request\plugin\provider as request_provider;
use core_privacy\local\request\transform;
use core_privacy\local\request\user_preference_provider;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\import\workflow;
use mod_smoothlingua\local\player\work;
use moodle_exception;
use stdClass;
use Throwable;

/**
 * Обрабатывает запросы Privacy для личного ввода, назначений, импортов и настроек показа.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider implements metadata_provider, request_provider, core_userlist_provider, user_preference_provider {
    /** @var string Имя компонента в запросах Privacy и файловой области. */
    private const string COMPONENT = 'mod_smoothlingua';

    /** @var int Размер порции выборки заданий и списка идентификаторов пользователей. */
    private const int BATCH_SIZE = 200;

    /** @var int Общий предел ожидания блокировок курса и урока в секундах. */
    private const int MODULE_LOCK_TIMEOUT = 30;

    /** @var int Число наносекунд в секунде для пересчёта монотонного времени. */
    private const int NANOSECONDS_PER_SECOND = 1_000_000_000;

    /** @var array<string, string> Языковые ключи описаний собственных настроек показа. */
    private const array DISPLAY_PREFERENCES = [
        'smoothlingua_hidecompleted' => 'privacy:metadata:preference:hidecompleted',
        'smoothlingua_autoexpand' => 'privacy:metadata:preference:autoexpand',
    ];

    /** @var array<string, list<string>> Персональные поля и связи для их описания Moodle. */
    private const array PERSONAL_FIELDS = [
        'smoothlingua_attempt' => [
            'nodeid', 'userid', 'attemptno', 'iscomplete', 'ispeerreviewed', 'isteacherreviewed',
            'timecreated', 'timemodified', 'timesubmitted', 'contentversion', 'steps',
        ],
        'smoothlingua_response' => [
            'attemptid', 'nodeid', 'inputkind', 'correctunits', 'totalunits', 'timechecked', 'timecreated', 'timemodified',
            'feedback',
        ],
        'smoothlingua_responsevalue' => [
            'responseid', 'sortindex', 'inputindex', 'choiceindex', 'placeindex',
            'textvalue', 'itemlabel', 'choicelabel', 'iscorrect',
        ],
        'smoothlingua_speaking' => ['nodeid', 'mode', 'assignedby', 'timeassigned'],
        'smoothlingua_import' => [
            'userid', 'courseid', 'coursetitle', 'newcategoryid', 'newshortname', 'coursevisible', 'zipname', 'zipbytes',
            'status', 'errorcode', 'errormessage', 'timecreated', 'timemodified', 'timefinished', 'timecleaned',
            'draftitemid', 'lastchoice', 'errorparams',
        ],
        'smoothlingua_imp_piece' => ['importid', 'errorcode', 'errorparams'],
    ];

    /** @var string Связь реального контекста с постоянным уроком, независимая от ревизии содержимого. */
    private const string MODULE_LESSON = '
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid
                  JOIN {modules} m ON m.id = cm.module
                  JOIN {smoothlingua} s ON s.id = cm.instance AND s.course = cm.course
                  JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = cm.course
                 WHERE ctx.contextlevel = :contextlevel AND m.name = :modname';

    /**
     * Объявляет личные поля, связи, настройки показа и хранение файлов средствами Moodle.
     *
     * @param collection $collection Набор метаданных компонента.
     * @return collection Дополненный набор.
     */
    public static function get_metadata(collection $collection): collection {
        foreach (self::PERSONAL_FIELDS as $table => $fields) {
            $summary = 'privacy:metadata:' . $table;
            $descriptions = [];
            foreach ($fields as $field) {
                $descriptions[$field] = $summary . ':' . $field;
            }
            $collection->add_database_table($table, $descriptions, $summary);
        }
        $collection->link_subsystem('core_files', 'privacy:metadata:core_files');
        foreach (self::DISPLAY_PREFERENCES as $name => $summary) {
            $collection->add_user_preference($name, $summary);
        }
        return $collection;
    }

    /**
     * Экспортирует сохранённые значения настроек показа, включая пустые и устаревшие строки.
     *
     * @param int $userid Идентификатор пользователя, данные которого экспортируются.
     */
    public static function export_user_preferences(int $userid): void {
        if ($userid <= 0 || $userid === self::guest_id()) {
            return;
        }

        foreach (self::DISPLAY_PREFERENCES as $name => $summary) {
            $value = get_user_preferences($name, null, $userid);
            if ($value !== null) {
                writer::export_user_preference(
                    self::COMPONENT,
                    $name,
                    (string) $value,
                    get_string($summary, self::COMPONENT),
                );
            }
        }
    }

    /**
     * Находит модули с вводом и назначениями и системный контекст с заданиями пользователя.
     *
     * @param int $userid Идентификатор пользователя.
     * @return contextlist Контексты с личными данными.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;

        $contexts = new contextlist();
        if ($userid <= 0 || $userid === self::guest_id()) {
            return $contexts;
        }
        $sql = 'SELECT ctx.id' . self::MODULE_LESSON . '
                   AND (EXISTS (SELECT 1
                                  FROM {smoothlingua_node} n
                                  JOIN {smoothlingua_attempt} a ON a.nodeid = n.id
                                 WHERE n.lessonid = l.id AND a.userid = :attemptuser)
                        OR EXISTS (SELECT 1
                                     FROM {smoothlingua_node} n
                                     JOIN {smoothlingua_speaking} sp ON sp.nodeid = n.id
                                    WHERE n.lessonid = l.id AND sp.assignedby = :speakinguser))';
        $contexts->add_from_sql($sql, [
            'contextlevel' => CONTEXT_MODULE,
            'modname' => 'smoothlingua',
            'attemptuser' => $userid,
            'speakinguser' => $userid,
        ]);
        if ($DB->record_exists('smoothlingua_import', ['userid' => $userid])) {
            $contexts->add_system_context();
        }
        return $contexts;
    }

    /**
     * Находит пользователей с личными данными в заданном контексте компонента.
     *
     * @param userlist $userlist Список для заполнения.
     */
    public static function get_users_in_context(userlist $userlist) {
        if ($userlist->get_component() !== self::COMPONENT) {
            return;
        }
        $context = $userlist->get_context();
        $guest = self::guest_id();
        if ($context instanceof system) {
            $userlist->add_from_sql('userid', 'SELECT DISTINCT userid FROM {smoothlingua_import} WHERE userid <> :guest', [
                'guest' => $guest,
            ]);
            return;
        }
        $lesson = self::get_lesson($context);
        if ($lesson === false) {
            return;
        }
        $sql = 'SELECT a.userid
                  FROM {smoothlingua_attempt} a
                  JOIN {smoothlingua_node} n ON n.id = a.nodeid
                 WHERE n.lessonid = :attemptlesson AND a.userid <> :attemptguest
                 UNION
                SELECT sp.assignedby AS userid
                  FROM {smoothlingua_speaking} sp
                  JOIN {smoothlingua_node} n ON n.id = sp.nodeid
                 WHERE n.lessonid = :speakinglesson AND sp.assignedby <> :speakingguest';
        $userlist->add_from_sql('userid', $sql, [
            'attemptlesson' => $lesson->id,
            'attemptguest' => $guest,
            'speakinglesson' => $lesson->id,
            'speakingguest' => $guest,
        ]);
    }

    /**
     * Экспортирует данные пользователя только из одобренных контекстов.
     *
     * @param approved_contextlist $contextlist Одобренные пользователь и контексты.
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        $userid = (int) $contextlist->get_user()->id;
        if ($userid <= 0 || $userid === self::guest_id() || $contextlist->get_component() !== self::COMPONENT) {
            return;
        }
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof system) {
                self::export_imports($context, $userid);
                continue;
            }
            $lesson = self::get_lesson($context);
            if ($lesson !== false) {
                self::export_attempts($context, $lesson, $userid);
                self::export_speaking($context, $lesson, $userid);
            }
        }
    }

    /**
     * Стирает данные всех пользователей заданного контекста.
     *
     * @param context $context Контекст системы или элемента курса.
     */
    public static function delete_data_for_all_users_in_context(context $context) {
        self::delete_in_context($context, null);
    }

    /**
     * Стирает данные пользователя в одобренных контекстах.
     *
     * @param approved_contextlist $contextlist Одобренные пользователь и контексты.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        $userid = (int) $contextlist->get_user()->id;
        if ($userid <= 0 || $userid === self::guest_id() || $contextlist->get_component() !== self::COMPONENT) {
            return;
        }
        foreach ($contextlist->get_contexts() as $context) {
            self::delete_in_context($context, [$userid]);
        }
    }

    /**
     * Стирает данные только одобренных пользователей заданного контекста.
     *
     * @param approved_userlist $userlist Одобренные контекст и пользователи.
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        if ($userlist->get_component() !== self::COMPONENT) {
            return;
        }
        $guest = self::guest_id();
        $userids = [];
        foreach ($userlist->get_userids() as $userid) {
            $userid = (int) $userid;
            if ($userid > 0 && $userid !== $guest) {
                $userids[] = $userid;
            }
        }
        self::delete_in_context($userlist->get_context(), $userids);
    }

    /**
     * Сверяет тип элемента, экземпляр и общий курс контекста и постоянного урока.
     *
     * @param context $context Проверяемый контекст.
     * @param bool $fordeletion Для стирания требуется действующий однозначный владелец урока.
     * @return stdClass|false Постоянный урок или отсутствие принадлежащего плагину урока.
     */
    private static function get_lesson(context $context, bool $fordeletion = false): stdClass|false {
        global $DB;

        if (!$context instanceof module) {
            return false;
        }
        $fields = 'l.id, l.sourceid';
        $scope = ' AND ctx.id = :contextid AND cm.id = :cmid';
        if ($fordeletion) {
            $DB->mark_tables_for_primary('context', 'course_modules', 'modules', 'course', 'smoothlingua', 'smoothlingua_lesson');
            $fields = 'l.id, l.sourcekey, cm.course AS courseid, cm.module AS moduleid, cm.instance AS instanceid';
            $scope .= ' AND s.deletioncmid IS NULL
                        AND EXISTS (SELECT 1 FROM {course} c WHERE c.id = cm.course)
                        AND NOT EXISTS (SELECT 1 FROM {course_modules} othercm
                                         WHERE othercm.module = cm.module AND othercm.instance = cm.instance
                                           AND othercm.id <> cm.id)';
        }
        $sql = 'SELECT ' . $fields . self::MODULE_LESSON . $scope;
        return $DB->get_record_sql($sql, [
            'contextlevel' => CONTEXT_MODULE,
            'modname' => 'smoothlingua',
            'contextid' => $context->id,
            'cmid' => $context->instanceid,
        ]);
    }

    /**
     * Экспортирует попытки со снятыми на момент ответа значениями и отметками.
     *
     * @param context $context Одобренный контекст модуля.
     * @param stdClass $lesson Постоянный урок этого модуля.
     * @param int $userid Владелец экспортируемых попыток.
     */
    private static function export_attempts(context $context, stdClass $lesson, int $userid): void {
        global $DB;

        $sql = 'SELECT a.*, n.sourceid AS nodesourceid
                  FROM {smoothlingua_attempt} a
                  JOIN {smoothlingua_node} n ON n.id = a.nodeid
                 WHERE n.lessonid = :lessonid AND a.userid = :userid
              ORDER BY a.nodeid, a.attemptno';
        $attempts = $DB->get_recordset_sql($sql, ['lessonid' => $lesson->id, 'userid' => $userid]);
        try {
            $heading = get_string('privacy:export:attempts', self::COMPONENT);
            foreach ($attempts as $attempt) {
                $data = self::format_attempt($attempt, $lesson);
                $data->responses = self::export_responses((int) $attempt->id, (int) $lesson->id);
                $path = self::node_export_path($heading, $data);
                $path[] = (string) $attempt->id;
                writer::with_context($context)->export_data($path, $data);
            }
        } finally {
            $attempts->close();
        }
    }

    /**
     * Приводит связи, календарные даты и независимые отметки попытки к виду Privacy API.
     *
     * @param stdClass $attempt Строка попытки с исходным ID ноды.
     * @param stdClass $lesson Постоянный урок попытки.
     * @return stdClass Данные попытки для выгрузки.
     */
    private static function format_attempt(stdClass $attempt, stdClass $lesson): stdClass {
        return (object) [
            'id' => (int) $attempt->id,
            'lessonid' => (int) $lesson->id,
            'lessonsourceid' => text_storage::decode($lesson->sourceid),
            'nodeid' => (int) $attempt->nodeid,
            'nodesourceid' => text_storage::decode($attempt->nodesourceid),
            'userid' => transform::user((int) $attempt->userid),
            'attemptno' => (int) $attempt->attemptno,
            'iscomplete' => transform::yesno($attempt->iscomplete),
            'ispeerreviewed' => transform::yesno($attempt->ispeerreviewed),
            'isteacherreviewed' => transform::yesno($attempt->isteacherreviewed),
            'timecreated' => transform::datetime($attempt->timecreated),
            'timemodified' => transform::datetime($attempt->timemodified),
            'timesubmitted' => self::optional_datetime($attempt->timesubmitted),
            'contentversion' => $attempt->contentversion === null ? null : (int) $attempt->contentversion,
            'steps' => work::decode_steps($attempt->steps),
        ];
    }

    /**
     * Читает ответы одобренной попытки только для нод того же урока.
     *
     * @param int $attemptid Проверенная попытка.
     * @param int $lessonid Постоянный урок попытки.
     * @return list<stdClass> Сохранённые ответы и их значения.
     */
    private static function export_responses(int $attemptid, int $lessonid): array {
        global $DB;

        $sql = 'SELECT r.*, n.sourceid AS nodesourceid
                  FROM {smoothlingua_response} r
                  JOIN {smoothlingua_node} n ON n.id = r.nodeid
                 WHERE r.attemptid = :attemptid AND n.lessonid = :lessonid
              ORDER BY r.id';
        $responses = [];
        foreach ($DB->get_records_sql($sql, ['attemptid' => $attemptid, 'lessonid' => $lessonid]) as $response) {
            $response->id = (int) $response->id;
            $response->attemptid = $attemptid;
            $response->nodeid = (int) $response->nodeid;
            $response->nodesourceid = text_storage::decode($response->nodesourceid);
            $response->timecreated = transform::datetime($response->timecreated);
            $response->timemodified = transform::datetime($response->timemodified);
            $response->timechecked = self::optional_datetime($response->timechecked);
            $response->feedback = work::decode_feedback($response->feedback);
            $response->values = self::export_response_values($response->id);
            $responses[] = $response;
        }
        return $responses;
    }

    /**
     * Восстанавливает введённый текст, исторические подписи и результаты в сохранённом порядке.
     *
     * @param int $responseid Проверенный ответ.
     * @return list<stdClass> Значения ответа, включая пустой текст и неизвестные результаты.
     */
    private static function export_response_values(int $responseid): array {
        global $DB;

        $values = $DB->get_records('smoothlingua_responsevalue', ['responseid' => $responseid], 'sortindex');
        foreach ($values as $value) {
            $value->textvalue = text_storage::decode($value->textvalue);
            $value->itemlabel = text_storage::decode($value->itemlabel);
            $value->choicelabel = text_storage::decode($value->choicelabel);
            $value->iscorrect = $value->iscorrect === null ? null : transform::yesno($value->iscorrect);
        }
        return array_values($values);
    }

    /**
     * Экспортирует назначения разговорного режима, выполненные данным пользователем.
     *
     * @param context $context Одобренный контекст модуля.
     * @param stdClass $lesson Постоянный урок этого модуля.
     * @param int $userid Автор экспортируемых назначений.
     */
    private static function export_speaking(context $context, stdClass $lesson, int $userid): void {
        global $DB;

        $sql = 'SELECT sp.nodeid, sp.mode, sp.assignedby, sp.timeassigned, n.sourceid AS nodesourceid
                  FROM {smoothlingua_speaking} sp
                  JOIN {smoothlingua_node} n ON n.id = sp.nodeid
                 WHERE n.lessonid = :lessonid AND sp.assignedby = :userid
              ORDER BY sp.nodeid';
        $assignments = $DB->get_recordset_sql($sql, ['lessonid' => $lesson->id, 'userid' => $userid]);
        try {
            $heading = get_string('privacy:export:speaking', self::COMPONENT);
            foreach ($assignments as $assignment) {
                $assignment->lessonid = (int) $lesson->id;
                $assignment->lessonsourceid = text_storage::decode($lesson->sourceid);
                $assignment->nodesourceid = text_storage::decode($assignment->nodesourceid);
                $assignment->assignedby = transform::user((int) $assignment->assignedby);
                $assignment->timeassigned = self::optional_datetime($assignment->timeassigned);
                $path = self::node_export_path($heading, $assignment);
                writer::with_context($context)->export_data($path, $assignment);
            }
        } finally {
            $assignments->close();
        }
    }

    /**
     * Группирует личные записи по исходным ID урока и ноды.
     *
     * @param string $heading Название раздела экспорта.
     * @param stdClass $data Экспортируемая попытка или назначение с постоянными и исходными ID.
     * @return list<string> Безопасные части пути в архиве Privacy.
     */
    private static function node_export_path(string $heading, stdClass $data): array {
        // Постоянные ID различают имена, совпавшие после очистки или сокращения исходного ID.
        return [
            $heading,
            $data->lessonid . '-' . clean_filename($data->lessonsourceid),
            $data->nodeid . '-' . clean_filename($data->nodesourceid),
        ];
    }

    /**
     * Экспортирует историю заданий и доступные исходные ZIP одобренного инициатора.
     *
     * @param system $context Одобренный системный контекст.
     * @param int $userid Инициатор импортов.
     */
    private static function export_imports(system $context, int $userid): void {
        global $DB;

        $fields = 'id, ' . implode(', ', self::PERSONAL_FIELDS['smoothlingua_import']);
        $jobs = $DB->get_recordset('smoothlingua_import', ['userid' => $userid], 'id', $fields);
        try {
            $heading = get_string('privacy:export:imports', self::COMPONENT);
            foreach ($jobs as $job) {
                $job->userid = transform::user((int) $job->userid);
                $job->coursetitle = text_storage::decode($job->coursetitle);
                $job->timecreated = transform::datetime($job->timecreated);
                $job->timemodified = transform::datetime($job->timemodified);
                $job->timefinished = self::optional_datetime($job->timefinished);
                $job->timecleaned = self::optional_datetime($job->timecleaned);
                $job->steps = self::import_diagnostics((int) $job->id);
                $path = [$heading, (string) $job->id];
                writer::with_context($context)->export_data($path, $job)
                    ->export_area_files($path, self::COMPONENT, 'importzip', (int) $job->id);
            }
        } finally {
            $jobs->close();
        }
    }

    /**
     * Читает сохранённые диагностические сообщения порций одобренного задания.
     *
     * @param int $importid Задание подтверждённого инициатора.
     * @return list<stdClass> Диагностика в порядке выполнения.
     */
    private static function import_diagnostics(int $importid): array {
        global $DB;

        return array_values($DB->get_records_select(
            'smoothlingua_imp_piece',
            'importid = :importid AND (errorcode IS NOT NULL OR errorparams IS NOT NULL)',
            ['importid' => $importid],
            'sortindex',
            'id, importid, errorcode, errorparams',
        ));
    }

    /**
     * Переводит сохранённое время, оставляя отсутствие события явным.
     *
     * @param int|string|null $value Время из DML.
     * @return string|null Представление времени или NULL.
     */
    private static function optional_datetime(int|string|null $value): ?string {
        return $value === null ? null : transform::datetime($value);
    }

    /**
     * Находит область личных данных для утверждённого запроса на стирание.
     *
     * @param context $context Одобренный контекст.
     * @param list<int>|null $userids Одобренные пользователи или NULL для всех.
     */
    private static function delete_in_context(context $context, ?array $userids): void {
        if ($userids === []) {
            return;
        }
        $batches = $userids === null ? [null] : array_chunk($userids, self::BATCH_SIZE);
        if ($context instanceof system) {
            foreach ($batches as $batch) {
                self::delete_imports($context, $batch);
            }
            return;
        }
        if ($context instanceof module) {
            self::delete_module_data($context, $batches);
        }
    }

    /**
     * Сериализует стирание одобренной истории урока с архивированием и удалением элемента.
     *
     * @param module $context Исходный одобренный контекст модуля.
     * @param list<list<int>|null> $batches Порции одобренных пользователей или одна порция для всех.
     * @throws moodle_exception Если до начала стирания не удалось получить обе блокировки.
     */
    private static function delete_module_data(module $context, array $batches): void {
        $lesson = self::get_lesson($context, fordeletion: true);
        if ($lesson === false) {
            return;
        }

        $deadline = hrtime(true) + self::MODULE_LOCK_TIMEOUT * self::NANOSECONDS_PER_SECOND;
        $courselock = deletion_fence::lock_course((int) $lesson->courseid, self::MODULE_LOCK_TIMEOUT, DAYSECS);
        if ($courselock === false) {
            throw new moodle_exception('importdefer_lock', self::COMPONENT);
        }
        try {
            $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0) {
                throw new moodle_exception('importdefer_lock', self::COMPONENT);
            }
            $lessonlock = $factory->get_lock(
                'lesson:' . $lesson->sourcekey,
                intdiv($remaining, self::NANOSECONDS_PER_SECOND),
                DAYSECS,
            );
            if ($lessonlock === false) {
                throw new moodle_exception('importdefer_lock', self::COMPONENT);
            }
            try {
                if (hrtime(true) >= $deadline) {
                    throw new moodle_exception('importdefer_lock', self::COMPONENT);
                }
                $current = self::get_lesson($context, fordeletion: true);
                if ($current === false || get_object_vars($current) !== get_object_vars($lesson)) {
                    return;
                }
                foreach ($batches as $batch) {
                    self::delete_lesson_data((int) $current->id, $batch);
                }
            } finally {
                $lessonlock->release();
            }
        } finally {
            $courselock->release();
        }
    }

    /**
     * Удаляет личный ввод от потомков к попыткам и сбрасывает авторов назначений одной транзакцией.
     *
     * @param int $lessonid Постоянный урок одобренного модуля.
     * @param list<int>|null $userids Одобренные пользователи или NULL для всех.
     */
    private static function delete_lesson_data(int $lessonid, ?array $userids): void {
        global $DB;

        $nodes = 'SELECT id FROM {smoothlingua_node} WHERE lessonid = :lessonid';
        $attempts = $speaking = "nodeid IN ($nodes)";
        $params = ['lessonid' => $lessonid];
        if ($userids !== null) {
            [$owners, $ownerparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'owner');
            $attempts .= " AND userid $owners";
            $speaking .= " AND assignedby $owners";
            $params += $ownerparams;
        }
        $attemptids = "SELECT id FROM {smoothlingua_attempt} WHERE $attempts";
        $responseids = "SELECT id FROM {smoothlingua_response} WHERE attemptid IN ($attemptids)";
        $transaction = $DB->start_delegated_transaction();
        try {
            $DB->delete_records_select('smoothlingua_responsevalue', "responseid IN ($responseids)", $params);
            $DB->delete_records_select('smoothlingua_response', "attemptid IN ($attemptids)", $params);
            $DB->delete_records_select('smoothlingua_attempt', $attempts, $params);
            $DB->set_field_select('smoothlingua_speaking', 'assignedby', null, $speaking, $params);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Находит задания для обезличивания ограниченными порциями в порядке ID.
     *
     * @param system $context Системный контекст исходных ZIP.
     * @param list<int>|null $userids Одобренные инициаторы или NULL для всех.
     */
    private static function delete_imports(system $context, ?array $userids): void {
        global $DB;

        $guest = self::guest_id();
        $select = 'id > :afterid AND userid <> :guest';
        $params = ['afterid' => 0, 'guest' => $guest];
        if ($userids !== null) {
            [$owners, $ownerparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'owner');
            $select .= " AND userid $owners";
            $params += $ownerparams;
        }
        do {
            $jobs = $DB->get_records_select('smoothlingua_import', $select, $params, 'id', 'id, userid', 0, self::BATCH_SIZE);
            foreach ($jobs as $job) {
                $params['afterid'] = (int) $job->id;
                self::anonymise_import($context, (int) $job->id, (int) $job->userid, $guest);
            }
        } while (count($jobs) === self::BATCH_SIZE);
    }

    /**
     * Останавливает публикацию и стирает данные инициатора под блокировкой задания.
     *
     * @param system $context Системный контекст исходного ZIP.
     * @param int $importid Задание на обезличивание.
     * @param int $userid Подтверждённый инициатор задания.
     * @param int $guest Обезличенный владелец, сохраняемый в журнале импорта.
     */
    private static function anonymise_import(system $context, int $importid, int $userid, int $guest): void {
        global $DB;

        $owner = ['id' => $importid, 'userid' => $userid];
        $DB->mark_tables_for_primary('smoothlingua_import');
        if (!$DB->record_exists('smoothlingua_import', $owner)) {
            return;
        }
        workflow::cancel_for_privacy($importid);
        // workflow уже подтвердил запрет публикации и освободил блокировку.
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lock = $factory->get_lock('job:' . $importid, 5, 15);
        if ($lock === false) {
            throw new moodle_exception('importdefer_lock', self::COMPONENT);
        }
        try {
            $DB->mark_tables_for_primary('smoothlingua_import');
            if (!$DB->record_exists('smoothlingua_import', $owner)) {
                return;
            }
            $storage = get_file_storage();
            $storage->delete_area_files($context->id, self::COMPONENT, 'importzip', $importid);
            if (!$storage->is_area_empty($context->id, self::COMPONENT, 'importzip', $importid, false)) {
                throw new moodle_exception('importio', self::COMPONENT);
            }
            self::clear_import_personal_data($importid, $guest);
        } finally {
            $lock->release();
        }
    }

    /**
     * Стирает персональные поля задания и порций, сохраняя техническую историю.
     *
     * @param int $importid Задание под блокировкой.
     * @param int $guest Обезличенный владелец для обязательного поля userid.
     */
    private static function clear_import_personal_data(int $importid, int $guest): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $DB->set_field('smoothlingua_imp_piece', 'errorparams', null, ['importid' => $importid]);
            $DB->update_record('smoothlingua_import', [
                'id' => $importid,
                'userid' => $guest,
                'draftitemid' => -$importid,
                'zipname' => '',
                'lastchoice' => null,
                'newshortname' => null,
                'errormessage' => null,
                'errorparams' => null,
            ]);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Возвращает учётную запись гостя Moodle, используемую технической историей.
     *
     * @return int Идентификатор зарезервированной учётной записи.
     */
    private static function guest_id(): int {
        global $CFG;

        return (int) $CFG->siteguest;
    }
}
