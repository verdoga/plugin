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
use core\context\course;
use core\context\module;
use core\context\system;
use core\context\user;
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
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\assignment\reconcile;
use mod_smoothlingua\local\content\cleanup;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\import\course_summary;
use mod_smoothlingua\local\import\notice;
use mod_smoothlingua\local\import\workflow;
use mod_smoothlingua\local\player\preferences;
use mod_smoothlingua\local\player\work;
use mod_smoothlingua\local\preference\profile;
use mod_smoothlingua\local\review\review_erasure;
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

    /** @var array<string, list<string>> Персональные поля и связи для их описания Moodle. */
    private const array PERSONAL_FIELDS = [
        'smoothlingua_attempt' => [
            'nodeid', 'userid', 'attemptno', 'iscomplete', 'ispeerreviewed', 'isteacherreviewed',
            'timecreated', 'timemodified', 'timesubmitted', 'contentversion', 'steps', 'reviewepoch', 'reviewsnapshot',
        ],
        'smoothlingua_response' => [
            'attemptid', 'nodeid', 'inputkind', 'correctunits', 'totalunits', 'timechecked', 'timecreated', 'timemodified',
            'feedback',
        ],
        'smoothlingua_responsevalue' => [
            'responseid', 'sortindex', 'inputindex', 'choiceindex', 'placeindex',
            'textvalue', 'textformat', 'itemlabel', 'choicelabel', 'iscorrect',
        ],
        'smoothlingua_spwork' => [
            'attemptid', 'chatid', 'aftermessageid', 'proofmessageid', 'throughmessageid',
        ],
        'smoothlingua_spvoice' => [
            'messageid', 'payload', 'mimetype', 'codec', 'sizebytes', 'durationms', 'contenthash',
        ],
        'smoothlingua_spmsg' => [
            'chatid', 'userid', 'authornick', 'kind', 'body', 'passno', 'systemkind', 'operationkey', 'timecreated',
        ],
        'smoothlingua_spchat' => [
            'nodeid', 'ownertype', 'ownerid', 'timecreated', 'publishedthroughid',
        ],
        'smoothlingua_spnotify' => [
            'messageid', 'recipientid', 'cmid', 'status', 'notificationid', 'timecreated', 'timemodified',
        ],
        'smoothlingua_speaking' => ['nodeid', 'mode', 'assignedby', 'timeassigned'],
        'smoothlingua_import' => [
            'userid', 'courseid', 'coursetitle', 'newcategoryid', 'newfullname', 'newshortname',
            'newsummary', 'newsummaryformat', 'coursevisible', 'zipname', 'zipbytes', 'status', 'errorcode', 'errormessage',
            'timecreated', 'timemodified', 'timefinished', 'timecleaned', 'draftitemid', 'lastchoice', 'errorparams',
        ],
        'smoothlingua_imp_piece' => ['importid', 'errorcode', 'errorparams'],
        'smoothlingua_imp_notice' => [
            'id', 'importid', 'recipientid', 'eventkind', 'occurrenceid', 'actioncode', 'status', 'notificationid',
            'attempts', 'nextattempt', 'timecreated', 'timemodified', 'diagnostic',
        ],
        'smoothlingua_player_pref' => ['id', 'lessonid', 'userid', 'flag', 'value'],
        'smoothlingua_groupcfg' => ['nodeid', 'targetkind', 'variantmode', 'swaproles', 'reason', 'usermodified', 'timemodified'],
        'smoothlingua_groupbind' => ['cfgid', 'groupid', 'assignmentid', 'reason'],
        'smoothlingua_grpassign' => [
            'cfgid', 'groupid', 'groupname', 'mode', 'swaproles', 'passcount', 'currentpass',
            'confirmversion', 'timecreated', 'timeclosed', 'closereason', 'reviewepoch', 'reviewproofkey',
        ],
        'smoothlingua_grprole' => ['assignmentid', 'roleindex', 'userid', 'branchnodeid', 'branchname'],
        'smoothlingua_grppass' => ['assignmentid', 'passno', 'userid', 'timecomplete', 'timeswap'],
        'smoothlingua_grpwork' => ['attemptid', 'assignmentid', 'passno'],
        'smoothlingua_attemptpart' => ['attemptid', 'partno', 'payload'],
        'smoothlingua_reviewwork' => [
            'courseid', 'cmid', 'nodeid', 'assignmentid', 'sourcekind', 'sourcekey', 'scopekey', 'reviewepoch',
            'state', 'peerstate', 'teacherstate', 'reason', 'peerreason', 'teacherreason', 'timecreated', 'timemodified',
        ],
        'smoothlingua_reviewattempt' => ['workid', 'attemptid', 'requiresreview', 'peercovered', 'teachercovered'],
        'smoothlingua_reviewdecision' => [
            'workid', 'kind', 'recipientid', 'reviewerid', 'state', 'comment', 'timeconfirmed', 'queuekey',
            'operationkey', 'timequeued', 'counted',
        ],
        'smoothlingua_reviewnotice' => [
            'id', 'courseid', 'lessonid', 'workid', 'attemptid', 'recipientid', 'kind', 'status', 'notificationid',
            'attempts', 'nextattempt', 'timecreated', 'timemodified', 'diagnostic',
        ],
        'smoothlingua_peerrule' => ['courseid', 'scopekind', 'scopeid', 'groupid', 'enabled', 'usermodified', 'timemodified'],
        'smoothlingua_meet' => ['courseid', 'groupid', 'proposalid', 'cancelid', 'state', 'timecreated', 'timemodified'],
        'smoothlingua_meetgoal' => ['meetingid', 'cmid', 'nodeid', 'assignmentid', 'state', 'timecreated', 'timemodified'],
        'smoothlingua_meetopen' => ['courseid', 'cmid', 'nodeid', 'groupid', 'goalid'],
        'smoothlingua_meetproposal' => [
            'meetingid', 'authorid', 'replacesid', 'reason', 'timestart', 'durationmins', 'status', 'timecreated',
            'timeconfirmed', 'timeclosed',
        ],
        'smoothlingua_meetaccept' => ['proposalid', 'userid', 'timeaccepted'],
        'smoothlingua_meetcancel' => ['meetingid', 'proposalid', 'authorid', 'status', 'timecreated', 'timeclosed'],
        'smoothlingua_meetcaccept' => ['cancelid', 'userid', 'timeaccepted'],
        'smoothlingua_meetcal' => ['meetingid', 'proposalid', 'userid', 'eventid'],
        'smoothlingua_meetnotice' => [
            'meetingid', 'proposalid', 'cancelid', 'userid', 'kind', 'eventkey', 'status', 'notificationid',
            'timecreated', 'timemodified',
        ],
        'smoothlingua_meetop' => [
            'meetingid', 'userid', 'operationkey', 'action', 'payloadhash', 'outcome', 'goalid', 'proposalid',
            'cancelid', 'timecreated',
        ],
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
        $collection->add_subsystem_link('core_files', [
            'attemptasset' => 'privacy:metadata:attemptasset',
            'importzip' => 'privacy:metadata:importzip',
            'importsummary' => 'privacy:metadata:importsummary',
        ], 'privacy:metadata:core_files');
        $collection->add_subsystem_link('core_calendar', [], 'privacy:metadata:core_calendar');
        $collection->add_subsystem_link('core_message', [], 'privacy:metadata:core_message');
        foreach (profile::privacy_metadata() as $name => $summary) {
            $collection->add_user_preference($name, $summary);
        }
        return $collection;
    }

    /**
     * Экспортирует точные сохранённые значения настроек профиля.
     *
     * @param int $userid Идентификатор пользователя, данные которого экспортируются.
     */
    public static function export_user_preferences(int $userid): void {
        if ($userid <= 0 || $userid === self::guest_id()) {
            return;
        }

        $stored = self::profile_preferences($userid);
        foreach (profile::privacy_metadata() as $name => $summary) {
            $value = $stored[$name] ?? null;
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
                        OR EXISTS (SELECT 1 FROM {smoothlingua_spmsg} sm
                                     JOIN {smoothlingua_spchat} c ON c.id = sm.chatid
                                     JOIN {smoothlingua_node} n ON n.id = c.nodeid
                                    WHERE n.lessonid = l.id AND sm.userid = :messageuser)
                        OR EXISTS (SELECT 1 FROM {smoothlingua_spchat} c
                                     JOIN {smoothlingua_node} n ON n.id = c.nodeid
                                    WHERE n.lessonid = l.id AND c.ownertype = :individual AND c.ownerid = :chatowner)
                        OR EXISTS (SELECT 1 FROM {smoothlingua_spnotify} d
                                     JOIN {smoothlingua_spmsg} sm ON sm.id = d.messageid
                                     JOIN {smoothlingua_spchat} c ON c.id = sm.chatid
                                     JOIN {smoothlingua_node} n ON n.id = c.nodeid
                                    WHERE n.lessonid = l.id AND d.cmid = cm.id AND d.recipientid = :recipient)
                        OR EXISTS (SELECT 1
                                     FROM {smoothlingua_node} n
                                     JOIN {smoothlingua_speaking} sp ON sp.nodeid = n.id
                                    WHERE n.lessonid = l.id AND sp.assignedby = :speakinguser)
                        OR EXISTS (SELECT 1 FROM {smoothlingua_groupcfg} cfg
                                     JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
                                    WHERE n.lessonid = l.id AND cfg.usermodified = :assignmentauthor)
                        OR EXISTS (SELECT 1 FROM {smoothlingua_grprole} r
                                     JOIN {smoothlingua_grpassign} a ON a.id = r.assignmentid
                                     JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                                     JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
                                    WHERE n.lessonid = l.id AND r.userid = :rosteruser)
                        OR EXISTS (SELECT 1 FROM {smoothlingua_player_pref} pref
                                    WHERE pref.lessonid = l.id AND pref.userid = :prefuser))';
        $contexts->add_from_sql($sql, [
            'contextlevel' => CONTEXT_MODULE,
            'modname' => 'smoothlingua',
            'attemptuser' => $userid,
            'messageuser' => $userid,
            'individual' => 'individual',
            'chatowner' => $userid,
            'recipient' => $userid,
            'speakinguser' => $userid,
            'assignmentauthor' => $userid,
            'rosteruser' => $userid,
            'prefuser' => $userid,
        ]);
        $contexts->add_from_sql(
            'SELECT ctx.id' . self::MODULE_LESSON . ' AND EXISTS (
                SELECT 1 FROM (' . review::PARTICIPANTS . ') p
                 WHERE p.cmid = cm.id AND p.courseid = cm.course AND p.lessonid = l.id AND p.userid = :reviewuser
            )',
            ['contextlevel' => CONTEXT_MODULE, 'modname' => 'smoothlingua', 'reviewuser' => $userid],
        );
        $contexts->add_from_sql(
            "SELECT ctx.id FROM {context} ctx
               JOIN {smoothlingua_peerrule} p ON p.courseid = ctx.instanceid
              WHERE ctx.contextlevel = :level AND p.usermodified = :userid",
            ['level' => CONTEXT_COURSE, 'userid' => $userid],
        );
        if ($DB->record_exists('smoothlingua_import', ['userid' => $userid])) {
            $contexts->add_system_context();
        }
        if (self::profile_preferences($userid) !== []) {
            $contexts->add_user_context($userid);
        }
        meeting::add_contexts($contexts, $userid);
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
        if ($context instanceof user) {
            $userid = (int) $context->instanceid;
            if ($userid > 0 && $userid !== $guest && self::profile_preferences($userid) !== []) {
                $userlist->add_user($userid);
            }
            return;
        }
        if ($context instanceof system) {
            $userlist->add_from_sql('userid', 'SELECT DISTINCT userid FROM {smoothlingua_import} WHERE userid <> :guest', [
                'guest' => $guest,
            ]);
            return;
        }
        if ($context instanceof course) {
            $userlist->add_from_sql(
                'userid',
                'SELECT DISTINCT usermodified AS userid FROM {smoothlingua_peerrule} WHERE courseid = :courseid AND usermodified <> :guest',
                ['courseid' => $context->instanceid, 'guest' => $guest],
            );
            meeting::add_users($userlist, $context, $guest);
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
                SELECT sm.userid FROM {smoothlingua_spmsg} sm
                  JOIN {smoothlingua_spchat} c ON c.id = sm.chatid
                  JOIN {smoothlingua_node} n ON n.id = c.nodeid
                 WHERE n.lessonid = :chatlesson AND sm.userid <> :chatguest
                 UNION
                SELECT c.ownerid AS userid FROM {smoothlingua_spchat} c
                  JOIN {smoothlingua_node} n ON n.id = c.nodeid
                 WHERE n.lessonid = :ownerlesson AND c.ownertype = :individual AND c.ownerid <> :ownerguest
                 UNION
                SELECT d.recipientid AS userid FROM {smoothlingua_spnotify} d
                  JOIN {smoothlingua_spmsg} sm ON sm.id = d.messageid
                  JOIN {smoothlingua_spchat} c ON c.id = sm.chatid
                  JOIN {smoothlingua_node} n ON n.id = c.nodeid
                 WHERE n.lessonid = :receiptlesson AND d.cmid = :receiptcm AND d.recipientid <> :receiptguest
                 UNION
                SELECT sp.assignedby AS userid
                  FROM {smoothlingua_speaking} sp
                  JOIN {smoothlingua_node} n ON n.id = sp.nodeid
                 WHERE n.lessonid = :speakinglesson AND sp.assignedby <> :speakingguest
                 UNION
                SELECT cfg.usermodified AS userid
                  FROM {smoothlingua_groupcfg} cfg
                  JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
                 WHERE n.lessonid = :settingslesson AND cfg.usermodified <> :settingsguest
                 UNION
                SELECT r.userid FROM {smoothlingua_grprole} r
                  JOIN {smoothlingua_grpassign} g ON g.id = r.assignmentid
                  JOIN {smoothlingua_groupcfg} cfg ON cfg.id = g.cfgid
                  JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
                 WHERE n.lessonid = :rosterlesson AND r.userid <> :rosterguest
                 UNION
                SELECT pref.userid FROM {smoothlingua_player_pref} pref
                 WHERE pref.lessonid = :preflesson AND pref.userid <> :prefguest';
        $userlist->add_from_sql('userid', $sql, [
            'attemptlesson' => $lesson->id,
            'attemptguest' => $guest,
            'chatlesson' => $lesson->id,
            'chatguest' => $guest,
            'ownerlesson' => $lesson->id,
            'individual' => 'individual',
            'ownerguest' => $guest,
            'receiptlesson' => $lesson->id,
            'receiptcm' => $context->instanceid,
            'receiptguest' => $guest,
            'speakinglesson' => $lesson->id,
            'speakingguest' => $guest,
            'settingslesson' => $lesson->id, 'settingsguest' => $guest,
            'rosterlesson' => $lesson->id, 'rosterguest' => $guest,
            'preflesson' => $lesson->id, 'prefguest' => $guest,
        ]);
        $userlist->add_from_sql(
            'userid',
            'SELECT DISTINCT p.userid FROM (' . review::PARTICIPANTS . ') p
              WHERE p.courseid = :courseid AND p.cmid = :cmid AND p.lessonid = :lessonid
                AND p.userid > 0 AND p.userid <> :guest',
            ['courseid' => $lesson->courseid, 'cmid' => $context->instanceid, 'lessonid' => $lesson->id, 'guest' => $guest],
        );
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
            if ($context instanceof course) {
                self::export_peer_rules($context, $userid);
                meeting::export($context, $userid);
                continue;
            }
            $lesson = self::get_lesson($context);
            if ($lesson !== false) {
                self::export_attempts($context, $lesson, $userid);
                review::export($context, $lesson, $userid);
                self::export_speaking($context, $lesson, $userid);
                speaking::export($context, (int) $lesson->id, $userid);
                self::export_assignments($context, (int) $lesson->id, $userid);
                $stored = preferences::stored((int) $lesson->id, $userid);
                if ($stored !== []) {
                    $heading = get_string('privacy:playerpreferences', self::COMPONENT);
                    writer::with_context($context)->export_data([$heading], (object) $stored);
                }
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
        $fields = 'l.id, l.sourceid, l.courseid';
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

        $sql = 'SELECT a.*, n.sourceid AS nodesourceid, w.assignmentid, w.passno,
                       sw.chatid, sw.aftermessageid, sw.proofmessageid, sw.throughmessageid
                  FROM {smoothlingua_attempt} a
                  JOIN {smoothlingua_node} n ON n.id = a.nodeid
             LEFT JOIN {smoothlingua_grpwork} w ON w.attemptid = a.id
             LEFT JOIN {smoothlingua_spwork} sw ON sw.attemptid = a.id AND EXISTS (
                           SELECT 1 FROM {smoothlingua_spchat} c WHERE c.id = sw.chatid AND c.nodeid = n.id
                       )
                 WHERE n.lessonid = :lessonid AND a.userid = :userid
              ORDER BY a.nodeid, a.attemptno';
        $attempts = $DB->get_recordset_sql($sql, ['lessonid' => $lesson->id, 'userid' => $userid]);
        try {
            $heading = get_string('privacy:export:attempts', self::COMPONENT);
            foreach ($attempts as $attempt) {
                $data = self::format_attempt($attempt, $lesson);
                $data->responses = self::export_responses((int) $attempt->id, (int) $lesson->id);
                if ($attempt->chatid !== null) {
                    foreach (['chatid', 'aftermessageid', 'proofmessageid', 'throughmessageid'] as $field) {
                        $data->$field = $attempt->$field === null ? null : (int) $attempt->$field;
                    }
                }
                $path = self::node_export_path($heading, $data);
                $path[] = (string) $attempt->id;
                writer::with_context($context)->export_data($path, $data);
                review::export_snapshot($context, $attempt, $path);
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
            'assignmentid' => $attempt->assignmentid === null ? null : (int) $attempt->assignmentid,
            'passno' => $attempt->passno === null ? null : (int) $attempt->passno,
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
            $value->textformat = $value->textformat === null ? null : (int) $value->textformat;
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
                $job->newsummaryformat = $job->newsummaryformat === null ? null : (int) $job->newsummaryformat;
                $job->coursevisible = $job->coursevisible === null ? null : (int) $job->coursevisible;
                $job->timecreated = transform::datetime($job->timecreated);
                $job->timemodified = transform::datetime($job->timemodified);
                $job->timefinished = self::optional_datetime($job->timefinished);
                $job->timecleaned = self::optional_datetime($job->timecleaned);
                $job->steps = self::import_diagnostics((int) $job->id);
                $path = [$heading, (string) $job->id];
                writer::with_context($context)->export_data($path, $job)
                    ->export_area_files($path, self::COMPONENT, 'importzip', (int) $job->id)
                    ->export_area_files($path, self::COMPONENT, 'importsummary', (int) $job->id);
                self::export_import_notices($context, $path, (int) $job->id, $userid);
            }
        } finally {
            $jobs->close();
        }
    }

    /**
     * Экспортирует квитанции задания, адресованные его подтверждённому инициатору.
     *
     * @param system $context Одобренный системный контекст.
     * @param list<string> $path Путь экспорта задания.
     * @param int $importid Подтверждённое задание.
     * @param int $userid Подтверждённый получатель.
     */
    private static function export_import_notices(system $context, array $path, int $importid, int $userid): void {
        global $DB;

        $records = $DB->get_recordset(
            'smoothlingua_imp_notice',
            ['importid' => $importid, 'recipientid' => $userid],
            'id',
            'id, eventkind, occurrenceid, actioncode, status, notificationid, timecreated, timemodified',
        );
        $path[] = get_string('privacy:importnotices', self::COMPONENT);
        try {
            foreach ($records as $record) {
                $record->timecreated = transform::datetime($record->timecreated);
                $record->timemodified = transform::datetime($record->timemodified);
                writer::with_context($context)->export_data([...$path, (string) $record->id], $record);
            }
        } finally {
            $records->close();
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
        if ($context instanceof user) {
            $userid = (int) $context->instanceid;
            if ($userid > 0 && $userid !== self::guest_id() && ($userids === null || in_array($userid, $userids, true))) {
                foreach (array_keys(self::profile_preferences($userid)) as $name) {
                    unset_user_preference($name, $userid);
                }
            }
            return;
        }
        $batches = $userids === null ? [null] : array_chunk($userids, self::BATCH_SIZE);
        if ($context instanceof system) {
            foreach ($batches as $batch) {
                self::delete_imports($context, $batch);
            }
            return;
        }
        if ($context instanceof course) {
            self::anonymise_peer_rules($context, $batches);
            foreach ($batches as $batch) {
                meeting::delete($context, $batch);
            }
        } else if ($context instanceof module) {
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
                identity::lesson_lock_key((int) $lesson->courseid, $lesson->sourcekey),
                intdiv($remaining, self::NANOSECONDS_PER_SECOND),
                DAYSECS,
            );
            if ($lessonlock === false) {
                throw new moodle_exception('importdefer_lock', self::COMPONENT);
            }
            $assignments = [];
            try {
                if (hrtime(true) >= $deadline) {
                    throw new moodle_exception('importdefer_lock', self::COMPONENT);
                }
                $current = self::get_lesson($context, fordeletion: true);
                if ($current === false || get_object_vars($current) !== get_object_vars($lesson)) {
                    return;
                }
                self::lock_lesson_assignments($current, $deadline, $assignments);
                foreach ($batches as $batch) {
                    self::delete_lesson_data($context, $current, $batch);
                }
            } finally {
                foreach (array_reverse($assignments) as $assignment) {
                    $assignment->release();
                }
                $lessonlock->release();
            }
        } finally {
            $courselock->release();
        }
    }

    /**
     * Удаляет личный ввод от потомков к попыткам и сбрасывает авторов назначений одной транзакцией.
     *
     * @param module $context Одобренный контекст.
     * @param stdClass $lesson Постоянный урок одобренного модуля.
     * @param list<int>|null $userids Одобренные пользователи или NULL для всех.
     */
    private static function delete_lesson_data(module $context, stdClass $lesson, ?array $userids): void {
        global $DB;
        $lessonid = (int) $lesson->id;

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
            cleanup::require_speaking_scope($lessonid);
            preferences::delete_for_lesson($lessonid, $userids);
            review_erasure::module_fenced(
                (int) $lesson->courseid, (int) $context->instanceid, $lessonid, $context, $userids, 'privacy_erased',
            );
            cleanup::discard_speaking_chats($lessonid, $userids);
            $DB->delete_records_subquery('smoothlingua_spwork', 'attemptid', 'id', $attemptids, $params);
            if ($userids !== null) {
                speaking::erase_joint($lessonid, $userids);
            }
            self::erase_assignment_users($context, $lesson, $userids);
            $DB->delete_records_subquery('smoothlingua_grpwork', 'attemptid', 'id', $attemptids, $params);
            $DB->delete_records_subquery('smoothlingua_responsevalue', 'responseid', 'id', $responseids, $params);
            $DB->delete_records_subquery('smoothlingua_response', 'attemptid', 'id', $attemptids, $params);
            $DB->delete_records_select('smoothlingua_attempt', $attempts, $params);
            $DB->set_field_select('smoothlingua_speaking', 'assignedby', null, $speaking, $params);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Экспортирует настройки, авторство и собственные роли и проходы учащегося.
     *
     * @param context $context Контекст урока.
     * @param int $lessonid Постоянный урок.
     * @param int $userid Субъект запроса Privacy.
     */
    private static function export_assignments(context $context, int $lessonid, int $userid): void {
        global $DB;
        $heading = get_string('privacy:assignments', self::COMPONENT);
        $settings = $DB->get_records_sql(
            "SELECT cfg.* FROM {smoothlingua_groupcfg} cfg
               JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
              WHERE n.lessonid = :lessonid AND cfg.usermodified = :userid",
            compact('lessonid', 'userid'),
        );
        foreach ($settings as $setting) {
            $setting->bindings = array_values($DB->get_records('smoothlingua_groupbind', ['cfgid' => $setting->id]));
            writer::with_context($context)->export_data([$heading, 'settings', (string) $setting->id], $setting);
        }
        $roles = $DB->get_records_sql(
            "SELECT r.*, a.groupid, a.groupname, a.mode, a.swaproles, a.passcount, a.currentpass, a.timecreated, a.timeclosed, cfg.nodeid
               FROM {smoothlingua_grprole} r
               JOIN {smoothlingua_grpassign} a ON a.id = r.assignmentid
               JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
               JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
              WHERE n.lessonid = :lessonid AND r.userid = :userid",
            compact('lessonid', 'userid'),
        );
        foreach ($roles as $role) {
            $role->branchname = text_storage::decode($role->branchname);
            $role->passes = array_values($DB->get_records('smoothlingua_grppass', [
                'assignmentid' => $role->assignmentid, 'userid' => $userid,
            ], 'passno', 'id,passno,timecomplete,timeswap'));
            writer::with_context($context)->export_data([$heading, (string) $role->assignmentid], $role);
        }
    }

    /**
     * Экспортирует авторство локальных правил в курсовом контексте.
     *
     * @param course $context Контекст курса.
     * @param int $userid Субъект экспорта.
     */
    private static function export_peer_rules(course $context, int $userid): void {
        global $DB;
        $rules = $DB->get_records('smoothlingua_peerrule', ['courseid' => $context->instanceid, 'usermodified' => $userid]);
        foreach ($rules as $rule) {
            writer::with_context($context)->export_data([get_string('privacy:peerrules', self::COMPONENT), (string) $rule->id], $rule);
        }
    }

    /**
     * Заменяет автора правила существующим гостем, сохраняя применимое правило.
     *
     * @param course $context Контекст курса.
     * @param list<list<int>|null> $batches Одобренные пользователи.
     */
    private static function anonymise_peer_rules(course $context, array $batches): void {
        global $DB;
        $courseid = (int) $context->instanceid;
        $lock = deletion_fence::lock_course($courseid, self::MODULE_LOCK_TIMEOUT, DAYSECS);
        if ($lock === false) {
            throw new moodle_exception('assignmenttechnicalfailure', self::COMPONENT);
        }
        try {
            foreach ($batches as $batch) {
                $select = 'courseid = :courseid AND usermodified <> :guest';
                $params = ['courseid' => $courseid, 'guest' => self::guest_id()];
                if ($batch !== null) {
                    [$in, $ids] = $DB->get_in_or_equal($batch, SQL_PARAMS_NAMED, 'author');
                    $select .= " AND usermodified $in";
                    $params += $ids;
                }
                $DB->set_field_select('smoothlingua_peerrule', 'usermodified', self::guest_id(), $select, $params);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Удерживает активные назначения в порядке ID до исхода последней транзакции стирания.
     *
     * @param stdClass $lesson Одобренный урок.
     * @param int $deadline Срок получения ресурсов.
     * @param array $locks Взятые блокировки.
     */
    private static function lock_lesson_assignments(stdClass $lesson, int $deadline, array &$locks): void {
        global $DB;

        $cursor = 0;
        do {
            $DB->mark_tables_for_primary('smoothlingua_grpassign');
            $ids = reconcile::active_ids_for_lesson((int) $lesson->courseid, (int) $lesson->id, $cursor, self::BATCH_SIZE);
            foreach ($ids as $id) {
                if (hrtime(true) >= $deadline || ($lock = cycle::lock_assignment($id, DAYSECS)) === false) {
                    throw new moodle_exception('assignmenttechnicalfailure', self::COMPONENT);
                }
                $locks[] = $lock;
                $cursor = $id;
            }
        } while (count($ids) === self::BATCH_SIZE);
    }

    /**
     * Закрывает затронутые составы и стирает только одобренные записи пользователей.
     *
     * @param module $context Контекст урока.
     * @param stdClass $lesson Постоянный урок.
     * @param list<int>|null $userids Субъекты стирания либо все пользователи.
     */
    private static function erase_assignment_users(module $context, stdClass $lesson, ?array $userids): void {
        global $DB;
        $select = "SELECT a.id
                     FROM {smoothlingua_grpassign} a
                     JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                     JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
                    WHERE n.lessonid = :lessonid";
        $params = ['lessonid' => $lesson->id];
        $filter = '';
        if ($userids !== null) {
            [$in, $users] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'privatesubject');
            $filter = " AND userid $in";
            $params += $users;
        }
        $cm = get_fast_modinfo((int) $lesson->courseid, -1)->get_cm((int) $context->instanceid);
        $bindings = $DB->get_records_sql(
            "SELECT b.id, b.assignmentid, b.cfgid, b.groupid, cfg.nodeid
               FROM {smoothlingua_groupbind} b
               JOIN {smoothlingua_grpassign} a ON a.id = b.assignmentid AND a.cfgid = b.cfgid AND a.groupid = b.groupid
               JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
               JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
              WHERE n.lessonid = :lessonid AND EXISTS (
                  SELECT 1 FROM {smoothlingua_grprole} r WHERE r.assignmentid = a.id $filter
              ) ORDER BY b.assignmentid",
            $params,
        );
        foreach ($bindings as $binding) {
            foreach (reconcile::close($cm, $binding, (int) $binding->nodeid, 'membership_changed') as $userid) {
                if ($userids !== null && !in_array($userid, $userids, true)) {
                    cycle::queue_refresh((int) $cm->id, $userid);
                }
            }
        }
        $DB->delete_records_select('smoothlingua_grppass', "assignmentid IN ($select) $filter", $params);
        $DB->delete_records_select('smoothlingua_grprole', "assignmentid IN ($select) $filter", $params);
        $authorship = 'nodeid IN (SELECT n.id FROM {smoothlingua_node} n WHERE n.lessonid = :lessonid)';
        $DB->set_field_select(
            'smoothlingua_groupcfg', 'usermodified', self::guest_id(), $authorship . str_replace('userid', 'usermodified', $filter), $params,
        );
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

        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lock = $factory->get_lock('job:' . $importid, 5, 15);
        if ($lock === false) {
            throw new moodle_exception('importdefer_lock', self::COMPONENT);
        }
        try {
            $DB->mark_tables_for_primary('smoothlingua_import');
            if ($DB->record_exists('smoothlingua_import', ['id' => $importid, 'userid' => $userid])) {
                self::clear_import_personal_data($context, $importid, $userid, $guest);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Стирает персональные поля задания и порций, сохраняя техническую историю.
     *
     * @param system $context Системный контекст рабочих файлов.
     * @param int $importid Задание под блокировкой.
     * @param int $userid Подтверждённый прежний владелец.
     * @param int $guest Обезличенный владелец для обязательного поля userid.
     */
    private static function clear_import_personal_data(system $context, int $importid, int $userid, int $guest): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            workflow::cancel_for_privacy_fenced($importid, $userid);
            course_summary::clear($importid);
            $DB->mark_tables_for_primary('files', 'files_reference');
            $storage = get_file_storage();
            $storage->delete_area_files($context->id, self::COMPONENT, 'importzip', $importid);
            if ($storage->get_area_files($context->id, self::COMPONENT, 'importzip', $importid, '', true, 0, 0, 1) !== []) {
                throw new moodle_exception('importio', self::COMPONENT);
            }
            notice::delete_for_job($importid);
            $DB->set_field('smoothlingua_imp_piece', 'errorparams', null, ['importid' => $importid]);
            $DB->update_record('smoothlingua_import', [
                'id' => $importid,
                'userid' => $guest,
                'draftitemid' => -$importid,
                'zipname' => '',
                'lastchoice' => null,
                'coursetitle' => null,
                'newcategoryid' => null,
                'newfullname' => null,
                'newshortname' => null,
                'newsummary' => null,
                'newsummaryformat' => null,
                'coursevisible' => null,
                'errormessage' => null,
                'errorparams' => null,
            ]);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }

    /**
     * Читает точный набор сохранённых настроек профиля SmoothLingua.
     *
     * @param int $userid Владелец действительной учётной записи.
     * @return array<string, string> Значения собственных ключей.
     */
    private static function profile_preferences(int $userid): array {
        return array_intersect_key(get_user_preferences(null, null, $userid), profile::privacy_metadata());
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
