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

use advanced_testcase;
use core\task\manager;
use mod_smoothlingua\task\dispatch_import_notices;
use mod_smoothlingua\task\dispatch_meeting_notices;
use mod_smoothlingua\task\dispatch_review_notices;
use mod_smoothlingua\task\purge_import_logs;
use mod_smoothlingua\task\recover_imports;
use mod_smoothlingua\task\sweep_assignments;
use mod_smoothlingua\task\sweep_meetings;
use mod_smoothlingua\task\sweep_reviews;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет установленную схему SmoothLingua и её контракт XMLDB.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class install_schema_test extends advanced_testcase {
    /** @var int Номер сборки чистой установки 0.7.2 Beta. */
    private const int RELEASE_VERSION = 2026121800;

    /** @var array Ведущие поля индексов поиска, включая индексы ключей XMLDB. */
    private const array MEETING_SEARCH = [
        'smoothlingua_meet' => ['courseid,groupid,state'],
        'smoothlingua_meetgoal' => ['cmid,nodeid', 'assignmentid'],
        'smoothlingua_meetopen' => [],
        'smoothlingua_meetproposal' => ['meetingid,id', 'status,timestart,id', 'authorid'],
        'smoothlingua_meetaccept' => ['userid,proposalid'],
        'smoothlingua_meetcancel' => ['meetingid,status', 'proposalid', 'authorid'],
        'smoothlingua_meetcaccept' => ['userid,cancelid'],
        'smoothlingua_meetcal' => ['userid'],
        'smoothlingua_meetnotice' => ['status,timemodified,id', 'meetingid', 'userid'],
        'smoothlingua_meetop' => ['meetingid', 'userid'],
    ];

    /**
     * @var array Поля из раздела 6 ТЗ и дополнений импорта. Для каждого поля указаны тип DML,
     *     длина XMLDB, обязательность и объявленное значение по умолчанию.
     */
    private const array FIELDS = [
        'smoothlingua' => [
            'course' => ['I', 10, true, null],
            'lessonid' => ['I', 10, true, null],
            'deletioncmid' => ['I', 10, false, null],
            'name' => ['C', 255, true, null],
            'intro' => ['X', null, false, null],
            'introformat' => ['I', 10, true, '0'],
            'completionalltasks' => ['I', 1, true, '0'],
            'timecreated' => ['I', 10, true, null],
            'timemodified' => ['I', 10, true, null],
        ],
        'smoothlingua_coursecfg' => [
            'courseid' => ['I', 10, true, null],
            'peerreviewenabled' => ['I', 1, true, '0'],
            'teacherreviewenabled' => ['I', 1, true, '0'],
            'commonresultsenabled' => ['I', 1, true, '0'],
            'reviewepoch' => ['I', 10, true, '1'],
            'teacherreviewgeneration' => ['I', 10, true, '1'],
        ],
        'smoothlingua_scope' => [
            'courseid' => ['I', 10, true, null],
            'parentid' => ['I', 10, false, null],
            'kind' => ['C', 12, true, null],
            'sourcetitle' => ['X', null, true, null],
            'scopekey' => ['C', 64, true, null],
            'sectionid' => ['I', 10, true, null],
        ],
        'smoothlingua_lesson' => [
            'courseid' => ['I', 10, true, null],
            'scopeid' => ['I', 10, false, null],
            'sourceid' => ['X', null, true, null],
            'sourcekey' => ['C', 64, true, null],
            'ordertext' => ['X', null, false, null],
            'currentcontentid' => ['I', 10, false, null],
        ],
        'smoothlingua_node' => [
            'lessonid' => ['I', 10, true, null],
            'sourceid' => ['X', null, true, null],
            'sourcekey' => ['C', 64, true, null],
        ],
        'smoothlingua_content' => [
            'lessonid' => ['I', 10, true, null],
            'importlessonid' => ['I', 10, false, null],
            'version' => ['I', 10, true, null],
            'formatversion' => ['C', 16, true, null],
            'renderformat' => ['C', 16, true, 'multifill'],
            'title' => ['X', null, true, null],
            'subtitle' => ['X', null, false, null],
            'linecount' => ['I', 10, true, null],
            'sourcecreatedat' => ['C', 20, true, null],
            'status' => ['C', 16, true, null],
        ],
        'smoothlingua_page' => [
            'contentid' => ['I', 10, true, null],
            'sourceid' => ['X', null, true, null],
            'sourcekey' => ['C', 64, true, null],
            'title' => ['X', null, false, null],
            'sortindex' => ['I', 10, true, null],
        ],
        'smoothlingua_nodecontent' => [
            'nodeid' => ['I', 10, true, null],
            'contentid' => ['I', 10, true, null],
            'pageid' => ['I', 10, true, null],
            'parentid' => ['I', 10, false, null],
            'nodetype' => ['C', 24, true, null],
            'sortindex' => ['I', 10, true, null],
            'speaking' => ['I', 1, false, null],
            'stepped' => ['I', 1, false, null],
            'checkable' => ['I', 1, false, null],
        ],
        'smoothlingua_data' => [
            'nodecontentid' => ['I', 10, true, null],
            'parentid' => ['I', 10, false, null],
            'sortindex' => ['I', 10, true, null],
            'datatype' => ['C', 12, true, null],
            'datarole' => ['C', 24, false, null],
            'textvalue' => ['X', null, false, null],
            'hint' => ['X', null, true, null],
        ],
        'smoothlingua_answerkey' => [
            'dataid' => ['I', 10, true, null],
            'sortindex' => ['I', 10, true, null],
            'answertext' => ['X', null, true, null],
        ],
        'smoothlingua_asset' => [
            'dataid' => ['I', 10, true, null],
            'sourcefilename' => ['X', null, true, null],
            'filename' => ['C', 255, true, null],
            'mimetype' => ['X', null, true, null],
            'filesize' => ['I', 10, false, null],
            'contenthash' => ['C', 40, false, null],
        ],
        'smoothlingua_speaking' => [
            'nodeid' => ['I', 10, true, null],
            'mode' => ['C', 12, true, 'individual'],
            'assignedby' => ['I', 10, false, null],
            'timeassigned' => ['I', 10, false, null],
        ],
        'smoothlingua_attempt' => [
            'nodeid' => ['I', 10, true, null],
            'userid' => ['I', 10, true, null],
            'attemptno' => ['I', 10, true, null],
            'iscomplete' => ['I', 1, true, '0'],
            'ispeerreviewed' => ['I', 1, true, '0'],
            'isteacherreviewed' => ['I', 1, true, '0'],
            'timecreated' => ['I', 10, true, null],
            'timemodified' => ['I', 10, true, null],
            'timesubmitted' => ['I', 10, false, null],
            'submissionkey' => ['C', 32, false, null],
            'submissionhash' => ['C', 64, false, null],
            'contentversion' => ['I', 10, false, null],
            'steps' => ['X', null, false, null],
            'reviewsnapshot' => ['X', null, false, null],
            'reviewepoch' => ['I', 10, true, '0'],
        ],
        'smoothlingua_response' => [
            'attemptid' => ['I', 10, true, null],
            'nodeid' => ['I', 10, true, null],
            'inputkind' => ['C', 24, true, null],
            'correctunits' => ['I', 10, false, null],
            'totalunits' => ['I', 10, false, null],
            'timechecked' => ['I', 10, false, null],
            'timecreated' => ['I', 10, true, null],
            'timemodified' => ['I', 10, true, null],
            'feedback' => ['X', null, false, null],
        ],
        'smoothlingua_responsevalue' => [
            'responseid' => ['I', 10, true, null],
            'sortindex' => ['I', 10, true, null],
            'inputindex' => ['I', 10, true, null],
            'choiceindex' => ['I', 10, false, null],
            'placeindex' => ['I', 10, false, null],
            'textvalue' => ['X', null, false, null],
            'textformat' => ['I', 2, false, null],
            'itemlabel' => ['X', null, false, null],
            'choicelabel' => ['X', null, false, null],
            'iscorrect' => ['I', 1, false, null],
        ],
        'smoothlingua_import' => [
            'userid' => ['I', 10, true, null],
            'courseid' => ['I', 10, false, null],
            'coursetitle' => ['X', null, false, null],
            'newcategoryid' => ['I', 10, false, null],
            'newshortname' => ['C', 255, false, null],
            'newfullname' => ['C', 1333, false, null],
            'newsummary' => ['X', null, false, null],
            'newsummaryformat' => ['I', 2, false, null],
            'createdcourse' => ['I', 1, true, '0'],
            'coursevisible' => ['I', 1, false, null],
            'zipname' => ['X', null, true, null],
            'zipbytes' => ['I', 10, true, null],
            'mode' => ['C', 12, false, null],
            'phase' => ['C', 24, true, null],
            'status' => ['C', 24, true, null],
            'errorcode' => ['C', 48, false, null],
            'errormessage' => ['X', null, false, null],
            'timecreated' => ['I', 10, true, null],
            'timemodified' => ['I', 10, true, null],
            'timefinished' => ['I', 10, false, null],
            'timecleaned' => ['I', 10, false, null],
            'draftitemid' => ['I', 10, true, null],
            'activepieceid' => ['I', 10, false, null],
            'pendingaction' => ['C', 16, false, null],
            'choicescopeid' => ['I', 10, false, null],
            'terminaltarget' => ['C', 8, false, null],
            'nextcheck' => ['I', 10, false, null],
            'choiceversion' => ['I', 10, true, '0'],
            'lastchoice' => ['X', null, false, null],
            'errorparams' => ['X', null, false, null],
        ],
        'smoothlingua_imp_scope' => [
            'importid' => ['I', 10, true, null],
            'parentid' => ['I', 10, false, null],
            'kind' => ['C', 12, true, null],
            'title' => ['X', null, false, null],
            'sortindex' => ['I', 10, true, null],
            'sectionid' => ['I', 10, false, null],
            'scopeid' => ['I', 10, false, null],
            'status' => ['C', 16, true, null],
            'created' => ['I', 1, true, '0'],
            'orderplan' => ['X', null, false, null],
        ],
        'smoothlingua_imp_lesson' => [
            'importid' => ['I', 10, true, null],
            'planscopeid' => ['I', 10, true, null],
            'lessonid' => ['I', 10, false, null],
            'sourceid' => ['X', null, true, null],
            'sourcekey' => ['C', 64, true, null],
            'entryname' => ['C', 255, true, null],
            'version' => ['I', 10, true, null],
            'expectedversion' => ['I', 10, false, null],
            'ordertext' => ['X', null, false, null],
            'title' => ['X', null, true, null],
            'subtitle' => ['X', null, false, null],
            'linecount' => ['I', 10, true, null],
            'sourcecreatedat' => ['C', 20, true, null],
            'sortindex' => ['I', 10, true, null],
            'status' => ['C', 16, true, null],
            'cmid' => ['I', 10, false, null],
            'createdcm' => ['I', 1, true, '0'],
            'timeprepared' => ['I', 10, false, null],
            'timepublished' => ['I', 10, false, null],
            'previouscontentid' => ['I', 10, false, null],
        ],
        'smoothlingua_imp_piece' => [
            'importid' => ['I', 10, true, null],
            'planscopeid' => ['I', 10, false, null],
            'importlessonid' => ['I', 10, false, null],
            'nodecontentid' => ['I', 10, false, null],
            'dataid' => ['I', 10, false, null],
            'sortindex' => ['I', 10, true, null],
            'phase' => ['C', 24, true, null],
            'status' => ['C', 16, true, null],
            'inputoffset' => ['I', 10, true, '0'],
            'outputoffset' => ['I', 10, true, '0'],
            'cursorstate' => ['C', 24, false, null],
            'attempts' => ['I', 10, true, '0'],
            'timemodified' => ['I', 10, true, null],
            'errorcode' => ['C', 48, false, null],
            'taskid' => ['I', 10, false, null],
            'assetid' => ['I', 10, false, null],
            'snapshotpieceid' => ['I', 10, false, null],
            'assetstart' => ['I', 10, false, null],
            'assetend' => ['I', 10, false, null],
            'operationstarted' => ['I', 1, true, '0'],
            'interruptions' => ['I', 10, true, '0'],
            'budgetdeferrals' => ['I', 1, true, '0'],
            'reservationwaitsince' => ['I', 10, false, null],
            'failures' => ['I', 10, true, '0'],
            'errorparams' => ['X', null, false, null],
        ],
        'smoothlingua_groupcfg' => [
            'nodeid' => ['I', 10, true, null],
            'targetkind' => ['C', 12, true, null],
            'variantmode' => ['C', 12, false, null],
            'swaproles' => ['I', 1, true, '0'],
            'reason' => ['C', 32, false, null],
            'usermodified' => ['I', 10, true, null],
            'timemodified' => ['I', 10, true, null],
        ],
        'smoothlingua_grpassign' => [
            'cfgid' => ['I', 10, true, null],
            'groupid' => ['I', 10, true, null],
            'groupname' => ['C', 254, true, null],
            'mode' => ['C', 12, true, null],
            'swaproles' => ['I', 1, true, '0'],
            'passcount' => ['I', 10, true, null],
            'currentpass' => ['I', 10, true, '1'],
            'confirmversion' => ['I', 10, true, '1'],
            'timecreated' => ['I', 10, true, null],
            'timeclosed' => ['I', 10, false, null],
            'closereason' => ['C', 32, false, null],
            'reviewepoch' => ['I', 10, true, '0'],
            'reviewproofkey' => ['C', 64, false, null],
        ],
        'smoothlingua_groupbind' => [
            'cfgid' => ['I', 10, true, null],
            'groupid' => ['I', 10, true, null],
            'assignmentid' => ['I', 10, false, null],
            'reason' => ['C', 32, false, null],
        ],
        'smoothlingua_grprole' => [
            'assignmentid' => ['I', 10, true, null],
            'roleindex' => ['I', 10, true, null],
            'userid' => ['I', 10, true, null],
            'branchnodeid' => ['I', 10, false, null],
            'branchname' => ['X', null, false, null],
        ],
        'smoothlingua_grppass' => [
            'assignmentid' => ['I', 10, true, null],
            'passno' => ['I', 10, true, null],
            'userid' => ['I', 10, true, null],
            'timecomplete' => ['I', 10, false, null],
            'timeswap' => ['I', 10, false, null],
        ],
        'smoothlingua_grpwork' => [
            'attemptid' => ['I', 10, true, null],
            'assignmentid' => ['I', 10, true, null],
            'passno' => ['I', 10, true, null],
        ],
        'smoothlingua_spchat' => [
            'nodeid' => ['I', 10, true, null],
            'ownertype' => ['C', 12, true, null],
            'ownerid' => ['I', 10, true, null],
            'timecreated' => ['I', 10, true, null],
            'publishedthroughid' => ['I', 10, false, null],
        ],
        'smoothlingua_spmsg' => [
            'chatid' => ['I', 10, true, null],
            'userid' => ['I', 10, false, null],
            'authornick' => ['C', 255, true, null],
            'kind' => ['C', 12, true, null],
            'body' => ['X', null, false, null],
            'passno' => ['I', 10, false, null],
            'systemkind' => ['C', 16, false, null],
            'operationkey' => ['C', 96, true, null],
            'timecreated' => ['I', 10, true, null],
        ],
        'smoothlingua_spvoice' => [
            'messageid' => ['I', 10, true, null],
            'payload' => ['B', null, true, null],
            'mimetype' => ['C', 32, true, null],
            'codec' => ['C', 12, true, null],
            'sizebytes' => ['I', 10, true, null],
            'durationms' => ['I', 10, false, null],
            'contenthash' => ['C', 64, true, null],
        ],
        'smoothlingua_spwork' => [
            'attemptid' => ['I', 10, true, null],
            'chatid' => ['I', 10, true, null],
            'aftermessageid' => ['I', 10, false, null],
            'proofmessageid' => ['I', 10, false, null],
            'throughmessageid' => ['I', 10, false, null],
        ],
        'smoothlingua_spnotify' => [
            'messageid' => ['I', 10, true, null],
            'recipientid' => ['I', 10, true, null],
            'cmid' => ['I', 10, true, null],
            'status' => ['C', 12, true, null],
            'notificationid' => ['I', 10, false, null],
            'timecreated' => ['I', 10, true, null],
            'timemodified' => ['I', 10, true, null],
        ],
        'smoothlingua_peerrule' => [
            'courseid' => ['I', 10, true, null],
            'scopekind' => ['C', 12, true, null],
            'scopeid' => ['I', 10, true, null],
            'groupid' => ['I', 10, true, null],
            'enabled' => ['I', 1, true, '1'],
            'usermodified' => ['I', 10, true, null],
            'timemodified' => ['I', 10, true, null],
        ],
        'smoothlingua_reviewwork' => [
            'courseid' => ['I', 10, true, null],
            'cmid' => ['I', 10, true, null],
            'nodeid' => ['I', 10, true, null],
            'assignmentid' => ['I', 10, false, null],
            'sourcekind' => ['C', 12, true, null],
            'sourcekey' => ['C', 64, true, null],
            'scopekey' => ['C', 64, true, null],
            'reviewepoch' => ['I', 10, true, null],
            'state' => ['C', 16, true, null],
            'peerstate' => ['C', 16, true, null],
            'teacherstate' => ['C', 16, true, null],
            'reason' => ['C', 32, false, null],
            'peerreason' => ['C', 32, false, null],
            'teacherreason' => ['C', 32, false, null],
            'timecreated' => ['I', 10, true, null],
            'timemodified' => ['I', 10, true, null],
        ],
        'smoothlingua_reviewattempt' => [
            'workid' => ['I', 10, true, null],
            'attemptid' => ['I', 10, true, null],
            'requiresreview' => ['I', 1, true, null],
            'peercovered' => ['I', 1, true, '0'],
            'teachercovered' => ['I', 1, true, '0'],
        ],
        'smoothlingua_reviewdecision' => [
            'workid' => ['I', 10, true, null],
            'kind' => ['C', 12, true, null],
            'recipientid' => ['I', 10, true, null],
            'reviewerid' => ['I', 10, false, null],
            'state' => ['C', 12, true, null],
            'comment' => ['X', null, false, null],
            'timeconfirmed' => ['I', 10, false, null],
            'queuekey' => ['C', 64, false, null],
            'operationkey' => ['C', 96, false, null],
            'timequeued' => ['I', 10, true, null],
            'counted' => ['I', 1, true, '0'],
        ],
        'smoothlingua_attemptpart' => [
            'attemptid' => ['I', 10, true, null],
            'partno' => ['I', 10, true, null],
            'payload' => ['X', null, true, null],
        ],
        'smoothlingua_player_pref' => [
            'lessonid' => ['I', 10, true, null],
            'userid' => ['I', 10, true, null],
            'flag' => ['C', 16, true, null],
            'value' => ['I', 1, true, null],
        ],
        'smoothlingua_imp_notice' => [
            'importid' => ['I', 10, true, null],
            'recipientid' => ['I', 10, true, null],
            'eventkind' => ['C', null, true, null],
            'occurrenceid' => ['I', 10, true, null],
            'actioncode' => ['C', null, false, null],
            'status' => ['C', null, true, null],
            'notificationid' => ['I', 10, false, null],
            'attempts' => ['I', null, true, null],
            'nextattempt' => ['I', 10, true, null],
            'timecreated' => ['I', 10, true, null],
            'timemodified' => ['I', 10, true, null],
            'diagnostic' => ['C', null, false, null],
        ],
        'smoothlingua_reviewnotice' => [
            'courseid' => ['I', 10, true, null],
            'lessonid' => ['I', 10, true, null],
            'workid' => ['I', 10, false, null],
            'attemptid' => ['I', 10, true, null],
            'recipientid' => ['I', 10, true, null],
            'kind' => ['C', null, true, null],
            'status' => ['C', null, true, null],
            'notificationid' => ['I', 10, false, null],
            'attempts' => ['I', null, true, null],
            'nextattempt' => ['I', 10, true, null],
            'timecreated' => ['I', 10, true, null],
            'timemodified' => ['I', 10, true, null],
            'diagnostic' => ['C', null, false, null],
        ],
        'smoothlingua_meet' => [
            'courseid' => ['I', 10, true, null],
            'groupid' => ['I', 10, true, null],
            'proposalid' => ['I', 10, false, null],
            'cancelid' => ['I', 10, false, null],
            'state' => ['C', 32, true, null],
            'timecreated' => ['I', 10, true, null],
            'timemodified' => ['I', 10, true, null],
        ],
        'smoothlingua_meetgoal' => [
            'meetingid' => ['I', 10, true, null],
            'cmid' => ['I', 10, true, null],
            'nodeid' => ['I', 10, true, null],
            'assignmentid' => ['I', 10, true, null],
            'state' => ['C', 32, true, null],
            'timecreated' => ['I', 10, true, null],
            'timemodified' => ['I', 10, true, null],
        ],
        'smoothlingua_meetopen' => [
            'courseid' => ['I', 10, true, null],
            'cmid' => ['I', 10, true, null],
            'nodeid' => ['I', 10, true, null],
            'groupid' => ['I', 10, true, null],
            'goalid' => ['I', 10, true, null],
        ],
        'smoothlingua_meetproposal' => [
            'meetingid' => ['I', 10, true, null],
            'authorid' => ['I', 10, false, null],
            'replacesid' => ['I', 10, false, null],
            'reason' => ['C', 32, true, null],
            'timestart' => ['I', 10, true, null],
            'durationmins' => ['I', 10, true, null],
            'status' => ['C', 32, true, null],
            'timecreated' => ['I', 10, true, null],
            'timeconfirmed' => ['I', 10, false, null],
            'timeclosed' => ['I', 10, false, null],
        ],
        'smoothlingua_meetaccept' => [
            'proposalid' => ['I', 10, true, null],
            'userid' => ['I', 10, true, null],
            'timeaccepted' => ['I', 10, false, null],
        ],
        'smoothlingua_meetcancel' => [
            'meetingid' => ['I', 10, true, null],
            'proposalid' => ['I', 10, true, null],
            'authorid' => ['I', 10, false, null],
            'status' => ['C', 32, true, null],
            'timecreated' => ['I', 10, true, null],
            'timeclosed' => ['I', 10, false, null],
        ],
        'smoothlingua_meetcaccept' => [
            'cancelid' => ['I', 10, true, null],
            'userid' => ['I', 10, true, null],
            'timeaccepted' => ['I', 10, false, null],
        ],
        'smoothlingua_meetcal' => [
            'meetingid' => ['I', 10, true, null],
            'proposalid' => ['I', 10, true, null],
            'userid' => ['I', 10, true, null],
            'eventid' => ['I', 10, true, null],
        ],
        'smoothlingua_meetnotice' => [
            'meetingid' => ['I', 10, true, null],
            'proposalid' => ['I', 10, true, null],
            'cancelid' => ['I', 10, false, null],
            'userid' => ['I', 10, true, null],
            'kind' => ['C', 32, true, null],
            'eventkey' => ['C', 64, true, null],
            'status' => ['C', 32, true, null],
            'notificationid' => ['I', 10, false, null],
            'timecreated' => ['I', 10, true, null],
            'timemodified' => ['I', 10, true, null],
        ],
        'smoothlingua_meetop' => [
            'meetingid' => ['I', 10, true, null],
            'userid' => ['I', 10, true, null],
            'operationkey' => ['C', 32, true, null],
            'action' => ['C', 32, true, null],
            'payloadhash' => ['C', 64, true, null],
            'outcome' => ['C', 32, true, null],
            'goalid' => ['I', 10, false, null],
            'proposalid' => ['I', 10, false, null],
            'cancelid' => ['I', 10, false, null],
            'timecreated' => ['I', 10, true, null],
        ],
    ];

    /** @var array Списки полей уникальных индексов в порядке ключа. */
    private const array UNIQUE_INDEXES = [
        'smoothlingua' => ['lessonid'],
        'smoothlingua_coursecfg' => ['courseid'],
        'smoothlingua_scope' => ['courseid,scopekey'],
        'smoothlingua_lesson' => ['courseid,sourcekey'],
        'smoothlingua_node' => ['lessonid,sourcekey'],
        'smoothlingua_content' => ['lessonid,version', 'importlessonid'],
        'smoothlingua_page' => ['contentid,sourcekey', 'contentid,sortindex'],
        'smoothlingua_nodecontent' => ['contentid,nodeid', 'pageid,sortindex'],
        'smoothlingua_data' => ['nodecontentid,sortindex'],
        'smoothlingua_answerkey' => ['dataid,sortindex'],
        'smoothlingua_asset' => ['dataid'],
        'smoothlingua_speaking' => ['nodeid'],
        'smoothlingua_attempt' => ['nodeid,userid,attemptno'],
        'smoothlingua_response' => ['attemptid,nodeid'],
        'smoothlingua_responsevalue' => ['responseid,sortindex'],
        'smoothlingua_import' => ['userid,draftitemid'],
        'smoothlingua_imp_scope' => ['importid,sortindex'],
        'smoothlingua_imp_lesson' => ['importid,sourcekey', 'importid,entryname', 'planscopeid,sortindex'],
        'smoothlingua_imp_piece' => ['importid,sortindex'],
        'smoothlingua_groupcfg' => ['nodeid'],
        'smoothlingua_grpassign' => [],
        'smoothlingua_groupbind' => ['cfgid,groupid'],
        'smoothlingua_grprole' => ['assignmentid,roleindex', 'assignmentid,userid'],
        'smoothlingua_grppass' => ['assignmentid,passno,userid'],
        'smoothlingua_grpwork' => ['attemptid'],
        'smoothlingua_spchat' => ['nodeid,ownertype,ownerid'],
        'smoothlingua_spmsg' => ['chatid,operationkey'],
        'smoothlingua_spvoice' => ['messageid'],
        'smoothlingua_spwork' => ['attemptid'],
        'smoothlingua_spnotify' => ['messageid,recipientid'],
        'smoothlingua_peerrule' => ['courseid,scopekind,scopeid,groupid'],
        'smoothlingua_reviewwork' => ['sourcekey'],
        'smoothlingua_reviewattempt' => ['workid,attemptid'],
        'smoothlingua_reviewdecision' => ['workid,kind,recipientid'],
        'smoothlingua_attemptpart' => ['attemptid,partno'],
        'smoothlingua_player_pref' => ['lessonid,userid,flag'],
        'smoothlingua_imp_notice' => ['importid,eventkind,occurrenceid'],
        'smoothlingua_reviewnotice' => ['attemptid,recipientid,kind'],
        'smoothlingua_meet' => [],
        'smoothlingua_meetgoal' => ['meetingid,cmid,nodeid'],
        'smoothlingua_meetopen' => ['courseid,cmid,nodeid,groupid', 'goalid'],
        'smoothlingua_meetproposal' => [],
        'smoothlingua_meetaccept' => ['proposalid,userid'],
        'smoothlingua_meetcancel' => [],
        'smoothlingua_meetcaccept' => ['cancelid,userid'],
        'smoothlingua_meetcal' => ['meetingid,userid', 'eventid'],
        'smoothlingua_meetnotice' => ['eventkey,userid'],
        'smoothlingua_meetop' => ['userid,operationkey'],
    ];

    /** @var array Объявленные неуникальные индексы по имени XMLDB и порядку полей. */
    private const array SEARCH_INDEXES = [
        'smoothlingua' => [
            'course-deletioncmid' => 'course,deletioncmid',
        ],
        'smoothlingua_nodecontent' => [
            'page-parent-sort' => 'pageid,parentid,sortindex',
        ],
        'smoothlingua_data' => [
            'nodecontent-parent-sort' => 'nodecontentid,parentid,sortindex',
        ],
        'smoothlingua_attempt' => [
            'node-user-submission' => 'nodeid,userid,submissionkey',
        ],
        'smoothlingua_response' => [
            'node-attempt' => 'nodeid,attemptid',
        ],
        'smoothlingua_import' => [
            'course-created' => 'courseid,timecreated',
            'status-modified' => 'status,timemodified',
            'nextcheck-id' => 'nextcheck,id',
            'user-created' => 'userid,timecreated',
            'status-finished-id-cleaned' => 'status,timefinished,id,timecleaned',
            'activepieceid' => 'activepieceid',
            'choicescopeid' => 'choicescopeid',
        ],
        'smoothlingua_imp_piece' => [
            'import-status-sort' => 'importid,status,sortindex',
            'importlesson-phase-asset' => 'importlessonid,phase,assetid',
            'snapshotpieceid' => 'snapshotpieceid',
        ],
        'smoothlingua_groupbind' => ['groupid' => 'groupid'],
        'smoothlingua_grpwork' => ['assignment-pass' => 'assignmentid,passno'],
        'smoothlingua_spchat' => ['ownertype,ownerid'],
        'smoothlingua_spmsg' => ['chatid,id', 'chatid,userid,passno,id'],
        'smoothlingua_spwork' => ['chatid,attemptid'],
        'smoothlingua_peerrule' => ['groupid' => 'groupid'],
        'smoothlingua_imp_notice' => ['status,nextattempt,id', 'recipientid,importid'],
        'smoothlingua_reviewnotice' => ['status,nextattempt,id', 'workid,recipientid,kind,id', 'courseid,lessonid,recipientid'],
        'smoothlingua_reviewwork' => ['courseid,state', 'courseid,id', 'scopekey'],
        'smoothlingua_reviewdecision' => ['kind,state,recipientid,timequeued'],
    ];

    /** @var array Внешние ключи XMLDB по исходному полю и целевой таблице, везде ссылка на id. */
    private const array FOREIGN_KEYS = [
        'smoothlingua' => [
            'course' => 'course',
            'lessonid' => 'smoothlingua_lesson',
        ],
        'smoothlingua_coursecfg' => [
            'courseid' => 'course',
        ],
        'smoothlingua_scope' => [
            'courseid' => 'course',
            'parentid' => 'smoothlingua_scope',
            'sectionid' => 'course_sections',
        ],
        'smoothlingua_lesson' => [
            'courseid' => 'course',
            'scopeid' => 'smoothlingua_scope',
            'currentcontentid' => 'smoothlingua_content',
        ],
        'smoothlingua_node' => [
            'lessonid' => 'smoothlingua_lesson',
        ],
        'smoothlingua_content' => [
            'lessonid' => 'smoothlingua_lesson',
            'importlessonid' => 'smoothlingua_imp_lesson',
        ],
        'smoothlingua_page' => [
            'contentid' => 'smoothlingua_content',
        ],
        'smoothlingua_nodecontent' => [
            'nodeid' => 'smoothlingua_node',
            'contentid' => 'smoothlingua_content',
            'pageid' => 'smoothlingua_page',
            'parentid' => 'smoothlingua_nodecontent',
        ],
        'smoothlingua_data' => [
            'nodecontentid' => 'smoothlingua_nodecontent',
            'parentid' => 'smoothlingua_data',
        ],
        'smoothlingua_answerkey' => [
            'dataid' => 'smoothlingua_data',
        ],
        'smoothlingua_asset' => [
            'dataid' => 'smoothlingua_data',
        ],
        'smoothlingua_speaking' => [
            'nodeid' => 'smoothlingua_node',
            'assignedby' => 'user',
        ],
        'smoothlingua_attempt' => [
            'nodeid' => 'smoothlingua_node',
            'userid' => 'user',
        ],
        'smoothlingua_response' => [
            'attemptid' => 'smoothlingua_attempt',
            'nodeid' => 'smoothlingua_node',
        ],
        'smoothlingua_responsevalue' => [
            'responseid' => 'smoothlingua_response',
        ],
        'smoothlingua_import' => [
            'userid' => 'user',
            'courseid' => 'course',
            'newcategoryid' => 'course_categories',
        ],
        'smoothlingua_imp_scope' => [
            'importid' => 'smoothlingua_import',
            'parentid' => 'smoothlingua_imp_scope',
            'sectionid' => 'course_sections',
            'scopeid' => 'smoothlingua_scope',
        ],
        'smoothlingua_imp_lesson' => [
            'importid' => 'smoothlingua_import',
            'planscopeid' => 'smoothlingua_imp_scope',
            'lessonid' => 'smoothlingua_lesson',
        ],
        'smoothlingua_imp_piece' => [
            'importid' => 'smoothlingua_import',
            'planscopeid' => 'smoothlingua_imp_scope',
            'importlessonid' => 'smoothlingua_imp_lesson',
            'nodecontentid' => 'smoothlingua_nodecontent',
            'dataid' => 'smoothlingua_data',
        ],
        'smoothlingua_groupcfg' => [
            'nodeid' => 'smoothlingua_node',
            'usermodified' => 'user',
        ],
        'smoothlingua_grpassign' => [
            'cfgid' => 'smoothlingua_groupcfg',
        ],
        'smoothlingua_groupbind' => [
            'cfgid' => 'smoothlingua_groupcfg',
            'assignmentid' => 'smoothlingua_grpassign',
        ],
        'smoothlingua_grprole' => [
            'assignmentid' => 'smoothlingua_grpassign',
            'userid' => 'user',
            'branchnodeid' => 'smoothlingua_node',
        ],
        'smoothlingua_grppass' => [
            'assignmentid' => 'smoothlingua_grpassign',
            'userid' => 'user',
        ],
        'smoothlingua_grpwork' => [
            'attemptid' => 'smoothlingua_attempt',
            'assignmentid' => 'smoothlingua_grpassign',
        ],
        'smoothlingua_spchat' => ['nodeid' => 'smoothlingua_node'],
        'smoothlingua_spmsg' => ['chatid' => 'smoothlingua_spchat', 'userid' => 'user'],
        'smoothlingua_spvoice' => ['messageid' => 'smoothlingua_spmsg'],
        'smoothlingua_spwork' => [
            'attemptid' => 'smoothlingua_attempt',
            'chatid' => 'smoothlingua_spchat',
            'aftermessageid' => 'smoothlingua_spmsg',
            'proofmessageid' => 'smoothlingua_spmsg',
            'throughmessageid' => 'smoothlingua_spmsg',
        ],
        'smoothlingua_spnotify' => [
            'messageid' => 'smoothlingua_spmsg',
            'recipientid' => 'user',
            'cmid' => 'course_modules',
        ],
        'smoothlingua_peerrule' => [
            'courseid' => 'course',
            'usermodified' => 'user',
        ],
        'smoothlingua_player_pref' => ['lessonid' => 'smoothlingua_lesson', 'userid' => 'user'],
        'smoothlingua_imp_notice' => ['importid' => 'smoothlingua_import', 'recipientid' => 'user'],
        'smoothlingua_reviewnotice' => [
            'courseid' => 'course', 'lessonid' => 'smoothlingua_lesson', 'workid' => 'smoothlingua_reviewwork',
            'attemptid' => 'smoothlingua_attempt', 'recipientid' => 'user',
        ],
        'smoothlingua_reviewwork' => [
            'courseid' => 'course',
            'cmid' => 'course_modules',
            'nodeid' => 'smoothlingua_node',
            'assignmentid' => 'smoothlingua_grpassign',
        ],
        'smoothlingua_reviewattempt' => ['workid' => 'smoothlingua_reviewwork', 'attemptid' => 'smoothlingua_attempt'],
        'smoothlingua_reviewdecision' => ['workid' => 'smoothlingua_reviewwork', 'reviewerid' => 'user'],
        'smoothlingua_attemptpart' => ['attemptid' => 'smoothlingua_attempt'],
    ];

    /** Набор установленного компонента включает ровно таблицы договора. */
    public function test_registered_tables(): void {
        global $DB;

        self::assertTrue($DB->record_exists('modules', ['name' => 'smoothlingua']));
        $tables = array_filter(
            $DB->get_tables(false),
            static fn(string $name): bool => $name === 'smoothlingua' || str_starts_with($name, 'smoothlingua_'),
        );
        self::assertEqualsCanonicalizing(array_keys(self::FIELDS), array_values($tables));
    }

    /** Moodle обнаруживает метаданные релиза, а сохранённая версия совпадает с версией на диске. */
    public function test_installed_release(): void {
        $plugin = \core\plugin_manager::instance()->get_present_plugins('mod')['smoothlingua'];
        self::assertSame('mod_smoothlingua', $plugin->component);
        self::assertSame('0.7.2', $plugin->release);
        self::assertSame(2026100500, $plugin->requires);
        self::assertSame(self::RELEASE_VERSION, $plugin->version);
        self::assertSame(MATURITY_BETA, $plugin->maturity);
        self::assertSame((string) $plugin->version, get_config('mod_smoothlingua', 'version'));
    }

    /** Задачи доступны через Task API после установки целевой схемы. */
    public function test_installed_tasks(): void {
        foreach ([dispatch_import_notices::class, dispatch_review_notices::class] as $classname) {
            $task = manager::get_scheduled_task($classname);
            self::assertInstanceOf($classname, $task);
            self::assertSame('*', $task->get_minute());
        }
        self::assertInstanceOf(recover_imports::class, manager::get_scheduled_task(recover_imports::class));
        self::assertInstanceOf(sweep_assignments::class, manager::get_scheduled_task(sweep_assignments::class));
        self::assertInstanceOf(sweep_reviews::class, manager::get_scheduled_task(sweep_reviews::class));
        self::assertInstanceOf(purge_import_logs::class, manager::get_scheduled_task(purge_import_logs::class));
        $sweeper = manager::get_scheduled_task(sweep_meetings::class);
        self::assertInstanceOf(sweep_meetings::class, $sweeper);
        self::assertSame('*', $sweeper->get_minute());
        self::assertInstanceOf(
            dispatch_meeting_notices::class,
            manager::get_scheduled_task(dispatch_meeting_notices::class),
        );
    }

    /** Две ревизии без истории импорта сосуществуют, а у действующего плана может быть только одна ревизия. */
    public function test_nullable_provenance_preserves_unique_live_plan(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $revision = [
            'importlessonid' => null, 'formatversion' => '1.0', 'version' => 1,
            'title' => 'Lesson', 'linecount' => 1, 'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ];
        foreach (['lesson-a', 'lesson-b'] as $sourceid) {
            $lesson = ['courseid' => $courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid)];
            $revision['lessonid'] = $DB->insert_record('smoothlingua_lesson', $lesson);
            $contentid = $DB->insert_record('smoothlingua_content', $revision);
            $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $revision['lessonid']]);
        }
        $detached = ['importlessonid' => null, 'renderformat' => 'multifill'];
        self::assertSame(2, $DB->count_records('smoothlingua_content', $detached));

        $revision['version'] = 2;
        $revision['status'] = 'building';
        $revision['importlessonid'] = $this->create_import_plan($courseid, (int) $revision['lessonid'], 'lesson-b');
        $DB->insert_record('smoothlingua_content', $revision);
        $revision['version'] = 3;
        $this->expectException(\dml_write_exception::class);
        $DB->insert_record('smoothlingua_content', $revision);
    }

    /** Создаёт действующий план замены, на который ссылается подготавливаемая ревизия. */
    private function create_import_plan(int $courseid, int $lessonid, string $sourceid): int {
        global $DB;
        $jobid = $DB->insert_record('smoothlingua_import', [
            'courseid' => $courseid, 'userid' => get_admin()->id, 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'update.zip', 'zipbytes' => 100, 'mode' => 'replace', 'phase' => 'preparing',
            'status' => 'running', 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $scopeid = $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $jobid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
        ]);
        return (int) $DB->insert_record('smoothlingua_imp_lesson', [
            'importid' => $jobid, 'planscopeid' => $scopeid, 'lessonid' => $lessonid, 'sourceid' => $sourceid,
            'sourcekey' => identity::lesson_key($sourceid), 'entryname' => 'l001.json', 'title' => 'Lesson',
            'version' => 2, 'expectedversion' => 1, 'linecount' => 1, 'sourcecreatedat' => '2026-01-01T00:00:00Z',
            'sortindex' => 0, 'status' => 'planned',
        ]);
    }

    /** Прямые вставки используют нативные значения по умолчанию для формата и выполнения. */
    public function test_native_defaults_apply_to_new_content_and_activity(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $lessonid = $this->create_lesson((int) $course->id);
        $content = [
            'lessonid' => $lessonid, 'formatversion' => '1.0', 'title' => $course->fullname,
            'linecount' => 1, 'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ];
        $contentid = $DB->insert_record('smoothlingua_content', ['version' => 1] + $content);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $lessonid, 'name' => $course->fullname,
            'timecreated' => $course->timecreated, 'timemodified' => $course->timecreated,
        ]);
        self::assertSame('multifill', $DB->get_field('smoothlingua_content', 'renderformat', ['id' => $contentid], MUST_EXIST));
        self::assertSame(0, (int) $DB->get_field('smoothlingua', 'completionalltasks', ['id' => $instanceid], MUST_EXIST));
        $coursecfgid = $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $course->id]);
        $coursecfg = $DB->get_record('smoothlingua_coursecfg', ['id' => $coursecfgid], '*', MUST_EXIST);
        self::assertEquals(0, $coursecfg->commonresultsenabled);
    }

    /** Свежая схема хранит необязательные метаданные незавершённой и сданной попыток. */
    public function test_native_history_columns_allow_optional_submission_data(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_user();
        $lessonid = $this->create_lesson((int) $course->id);
        $sourceid = 'exercise-' . $lessonid;
        $nodeid = $DB->insert_record('smoothlingua_node', [
            'lessonid' => $lessonid, 'sourceid' => $sourceid, 'sourcekey' => hash('sha256', $sourceid),
        ]);
        $time = (int) $course->timecreated;
        $attempt = ['nodeid' => $nodeid, 'userid' => $student->id, 'timecreated' => $time, 'timemodified' => $time];
        $pendingattemptid = $DB->insert_record('smoothlingua_attempt', $attempt + ['attemptno' => 1]);
        $steps = ['route' => [], 'steps' => []];
        $submissionkey = substr(hash('sha256', $sourceid), 0, 32);
        $submissionhash = hash('sha256', $student->id . ':' . $sourceid);
        $submittedattemptid = $DB->insert_record('smoothlingua_attempt', $attempt + [
            'attemptno' => 2, 'timesubmitted' => $time + 1, 'contentversion' => 2,
            'steps' => json_encode($steps, JSON_THROW_ON_ERROR), 'submissionkey' => $submissionkey,
            'submissionhash' => $submissionhash,
        ]);
        $response = ['nodeid' => $nodeid, 'inputkind' => 'multifill', 'timecreated' => $time, 'timemodified' => $time];
        $pendingresponseid = $DB->insert_record('smoothlingua_response', $response + ['attemptid' => $pendingattemptid]);
        $feedback = ['marks' => [['scope' => 'field', 'inputindex' => 1, 'choiceindex' => null, 'mark' => 'missing']]];
        $submittedresponseid = $DB->insert_record('smoothlingua_response', $response + [
            'attemptid' => $submittedattemptid, 'correctunits' => 0, 'totalunits' => 1, 'timechecked' => $time + 1,
            'feedback' => json_encode($feedback, JSON_THROW_ON_ERROR),
        ]);

        $pendingattempt = $DB->get_record('smoothlingua_attempt', ['id' => $pendingattemptid], '*', MUST_EXIST);
        $pendingresponse = $DB->get_record('smoothlingua_response', ['id' => $pendingresponseid], '*', MUST_EXIST);
        foreach (['timesubmitted', 'contentversion', 'steps', 'submissionkey', 'submissionhash'] as $field) {
            self::assertNull($pendingattempt->{$field}, $field);
        }
        foreach (['correctunits', 'totalunits', 'timechecked', 'feedback'] as $field) {
            self::assertNull($pendingresponse->{$field}, $field);
        }

        $submittedattempt = $DB->get_record('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $student->id, 'submissionkey' => $submissionkey,
        ], '*', MUST_EXIST);
        $submittedresponse = $DB->get_record('smoothlingua_response', ['id' => $submittedresponseid], '*', MUST_EXIST);
        self::assertSame((int) $submittedattemptid, (int) $submittedattempt->id);
        self::assertSame($submissionhash, $submittedattempt->submissionhash);
        self::assertSame(2, (int) $submittedattempt->contentversion);
        self::assertSame($steps, json_decode($submittedattempt->steps, true, flags: JSON_THROW_ON_ERROR));
        self::assertContains($submittedresponse->correctunits, [0, '0']);
        self::assertSame(1, (int) $submittedresponse->totalunits);
        self::assertSame($time + 1, (int) $submittedresponse->timechecked);
        self::assertSame($feedback, json_decode($submittedresponse->feedback, true, flags: JSON_THROW_ON_ERROR));
    }

    /** Создаёт постоянную идентичность урока в курсе Moodle. */
    private function create_lesson(int $courseid): int {
        global $DB;

        $sourceid = 'lesson-' . $courseid;
        return (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
    }

    /**
     * Имена наборов позволяют запускать проверки отдельной таблицы.
     *
     * @return \Generator<string, array{string}>
     */
    public static function table_names(): \Generator {
        foreach (array_keys(self::FIELDS) as $table) {
            yield $table => [$table];
        }
    }

    /**
     * Проверяет имена и физические свойства полей после установки.
     *
     * @param string $table Имя таблицы без префикса БД.
     */
    #[DataProvider('table_names')]
    public function test_installed_columns(string $table): void {
        global $DB;

        $expected = ['id' => ['R', 10, true, null]] + self::FIELDS[$table];
        $columns = $DB->get_columns($table, false);
        $this->assert_column_names($table, array_keys($expected), array_keys($columns));
        self::assertTrue($columns['id']->primary_key, "$table.id — первичный ключ");
        self::assertTrue($columns['id']->auto_increment, "$table.id — автоинкремент");
        foreach ($expected as $name => [$type, $length, $required, $default]) {
            $column = $columns[$name];
            $path = "$table.$name";
            self::assertSame($type, $column->meta_type, "$path — тип");
            self::assertSame($required, $column->not_null, "$path — NOT NULL");
            if ($type === 'C') {
                if ($length !== null) {
                    self::assertSame($length, (int) $column->max_length, "$path — длина строки");
                }
                // Moodle задаёт пустую строку обязательному char без явного DEFAULT.
                if ($required && $default === null) {
                    $default = '';
                }
            } else if ($length !== null) {
                self::assertGreaterThanOrEqual($length, (int) $column->max_length, "$path — разрядность");
            }
            if ($required && in_array($table, ['smoothlingua_imp_notice', 'smoothlingua_reviewnotice', 'smoothlingua_player_pref'], true)) {
                continue;
            }
            if ($required && array_key_exists($table, self::MEETING_SEARCH)) {
                continue;
            }
            self::assertSame($default !== null, $column->has_default, "$path — наличие DEFAULT");
            $actualdefault = $column->default_value;
            self::assertSame($default, $actualdefault === null ? null : (string) $actualdefault, "$path — DEFAULT");
        }
    }

    /**
     * Уникальность, порядок полей и индексы внешних связей проверяются через метаданные СУБД.
     *
     * @param string $table Имя таблицы без префикса БД.
     */
    #[DataProvider('table_names')]
    public function test_installed_indexes(string $table): void {
        global $DB;

        $unique = [];
        $search = [];
        foreach ($DB->get_indexes($table) as $index) {
            $columns = $index['columns'];
            ksort($columns, SORT_NUMERIC);
            $fields = implode(',', $columns);
            if ($index['unique']) {
                $unique[] = $fields;
            } else {
                $search[] = $fields;
            }
        }
        self::assertEqualsCanonicalizing(self::UNIQUE_INDEXES[$table], $unique, "$table — уникальные индексы");
        if (array_key_exists($table, self::MEETING_SEARCH)) {
            $this->assert_meeting_search_indexes($table, array_merge($unique, $search));
            return;
        }

        $foreign = array_diff(array_keys(self::FOREIGN_KEYS[$table]), self::UNIQUE_INDEXES[$table]);
        $expectedsearch = array_merge(array_values($foreign), array_values(self::SEARCH_INDEXES[$table] ?? []));
        self::assertEqualsCanonicalizing($expectedsearch, $search, "$table — индексы поиска");
    }

    /** Проверяет длины XMLDB и конечные точки связей, которые DML не раскрывает в физической схеме. */
    public function test_declared_columns_and_references(): void {
        global $CFG;
        require_once($CFG->libdir . '/ddllib.php');

        $path = \core\component::get_component_directory('mod_smoothlingua') . '/db/install.xml';
        $file = new \xmldb_file($path);
        self::assertTrue($file->fileExists(), $path);
        self::assertTrue($file->loadXMLStructure(), $path);
        $schema = $file->getStructure();
        self::assertSame(20261218, (int) $schema->getVersion());
        $this->assert_dependent_table_order($schema->getTables());
        $closereason = $schema->getTable('smoothlingua_grpassign')->getField('closereason');
        self::assertInstanceOf(\xmldb_field::class, $closereason);
        self::assertSame('timeclosed', $closereason->getPrevious());
        $provenance = $schema->getTable('smoothlingua_content')->getKey('importlessonid');
        self::assertInstanceOf(\xmldb_key::class, $provenance);
        self::assertSame(XMLDB_KEY_FOREIGN_UNIQUE, $provenance->getType());
        $types = [
            'R' => XMLDB_TYPE_INTEGER, 'I' => XMLDB_TYPE_INTEGER, 'C' => XMLDB_TYPE_CHAR,
            'X' => XMLDB_TYPE_TEXT, 'B' => XMLDB_TYPE_BINARY,
        ];
        foreach (['smoothlingua_spvoice' => 'messageid', 'smoothlingua_spwork' => 'attemptid'] as $name => $field) {
            $keys = $schema->getTable($name)->getKeys();
            $key = array_values(array_filter($keys, static fn(\xmldb_key $key): bool => $key->getFields() === [$field]));
            self::assertCount(1, $key, "$name.$field");
            self::assertSame(XMLDB_KEY_FOREIGN_UNIQUE, $key[0]->getType(), "$name.$field");
        }
        foreach (self::FIELDS as $name => $fields) {
            $table = $schema->getTable($name);
            self::assertInstanceOf(\xmldb_table::class, $table, $name);
            $expected = ['id' => ['R', 10, true, null]] + $fields;
            $names = array_map(static fn(\xmldb_field $field): string => $field->getName(), $table->getFields());
            $this->assert_column_names($name, array_keys($expected), $names);
            foreach ($expected as $fieldname => [$type, $length, $required, $default]) {
                $field = $table->getField($fieldname);
                $path = "$name.$fieldname";
                self::assertInstanceOf(\xmldb_field::class, $field, $path);
                self::assertSame($types[$type], $field->getType(), "$path — тип XMLDB");
                self::assertSame($required, (bool) $field->getNotNull(), "$path — NOT NULL XMLDB");
                self::assertSame($fieldname === 'id', (bool) $field->getSequence(), "$path — SEQUENCE XMLDB");
                if ($length !== null) {
                    self::assertSame($length, (int) $field->getLength(), "$path — длина XMLDB");
                }
                $defaultsfree = array_key_exists($name, self::MEETING_SEARCH)
                    || in_array($name, ['smoothlingua_imp_notice', 'smoothlingua_reviewnotice', 'smoothlingua_player_pref'], true);
                if (!$required || !$defaultsfree) {
                    self::assertSame($default, $field->getDefault(), "$path — DEFAULT XMLDB");
                }
            }
            $references = [];
            foreach ($table->getKeys() as $key) {
                if (in_array($key->getType(), [XMLDB_KEY_FOREIGN, XMLDB_KEY_FOREIGN_UNIQUE], true)) {
                    self::assertSame(['id'], $key->getRefFields(), "$name — ссылка на id");
                    $references[implode(',', $key->getFields())] = $key->getRefTable();
                }
            }
            if (array_key_exists($name, self::MEETING_SEARCH)) {
                continue;
            }
            self::assertEquals(self::FOREIGN_KEYS[$name], $references, "$name — внешние ключи XMLDB");
            $indexes = [];
            foreach ($table->getIndexes() as $index) {
                if (!$index->getUnique()) {
                    $indexes[$index->getName()] = implode(',', $index->getFields());
                }
            }
            $expectedindexes = self::SEARCH_INDEXES[$name] ?? [];
            if (in_array(
                $name,
                ['smoothlingua_reviewwork', 'smoothlingua_reviewdecision', 'smoothlingua_imp_notice', 'smoothlingua_reviewnotice'],
                true,
            )
                    || (str_starts_with($name, 'smoothlingua_sp') && $name !== 'smoothlingua_speaking')) {
                self::assertEqualsCanonicalizing(array_values($expectedindexes), array_values($indexes), $name);
            } else {
                self::assertEquals($expectedindexes, $indexes, "$name — индексы поиска XMLDB");
            }
        }
    }

    /**
     * Сверяет порядок ведущих полей поиска независимо от имени ключа.
     *
     * @param string $table Таблица установленной схемы.
     * @param list<string> $indexes Поля индексов в физическом порядке.
     */
    private function assert_meeting_search_indexes(string $table, array $indexes): void {
        foreach (self::MEETING_SEARCH[$table] as $fields) {
            $matching = array_filter(
                $indexes,
                static fn(string $index): bool => $index === $fields || str_starts_with($index, "$fields,"),
            );
            self::assertNotEmpty($matching, "$table — ведущие поля $fields");
        }
    }

    /** Путь Core для старой беты останавливается до любой записи или изменения схемы. */
    public function test_unsupported_upgrade_has_no_side_effects(): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        require_once($CFG->libdir . '/upgradelib.php');
        $component = 'mod_smoothlingua';
        $plugindir = \core\component::get_component_directory($component);
        require_once($plugindir . '/db/upgrade.php');
        set_config('version', '2026121701', 'mod_smoothlingua');
        $writes = $DB->perf_get_writes();
        $tables = $DB->get_tables(false);

        try {
            xmldb_smoothlingua_upgrade(2026121701);
            self::fail('Обновление старой беты должно завершиться исключением.');
        } catch (\core\exception\moodle_exception $failure) {
            self::assertSame($component, $failure->module);
            self::assertSame('freshinstallrequired', $failure->errorcode);
            self::assertTrue(get_string_manager()->string_exists($failure->errorcode, $component));
            self::assertMatchesRegularExpression(
                '/clean installation.*uninstall the previous beta/iu',
                get_string_manager()->get_string($failure->errorcode, $component, $failure->a, 'en'),
            );

            // Ядро не загружает ru-переводы плагина без официального ru/langconfig.php в dataroot.
            $string = [];
            require($plugindir . '/lang/ru/smoothlingua.php');
            self::assertArrayHasKey($failure->errorcode, $string);
            self::assertMatchesRegularExpression('/чистая установка.*удалите предыдущую/iu', $string[$failure->errorcode]);
        }
        self::assertSame($writes, $DB->perf_get_writes());
        self::assertSame($tables, $DB->get_tables(false));
        self::assertSame('2026121701', get_config('mod_smoothlingua', 'version'));
    }

    /** Один исходный ключ доступен в двух курсах и уникален внутри каждого курса. */
    public function test_lesson_identity_is_unique_within_course(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $first = $generator->create_course();
        $second = $generator->create_course();
        $lesson = ['sourceid' => 'Shared', 'sourcekey' => identity::lesson_key('Shared')];
        $one = $DB->insert_record('smoothlingua_lesson', $lesson + ['courseid' => $first->id]);
        $two = $DB->insert_record('smoothlingua_lesson', $lesson + ['courseid' => $second->id]);
        self::assertNotSame($one, $two);
        $this->expectException(\dml_write_exception::class);
        $DB->insert_record('smoothlingua_lesson', $lesson + ['courseid' => $first->id]);
    }

    /** Сохраняет порядок прежних полей, а новые проверяет по составу схемы. */
    private function assert_column_names(string $table, array $expected, array $actual): void {
        self::assertEqualsCanonicalizing($expected, $actual, $table);
        if (array_key_exists($table, self::MEETING_SEARCH)
                || str_starts_with($table, 'smoothlingua_review') || $table === 'smoothlingua_attemptpart') {
            return;
        }
        $new = ['reviewsnapshot', 'reviewepoch', 'reviewproofkey', 'teacherreviewgeneration',
            'newfullname', 'newsummary', 'newsummaryformat', 'textformat',
        ];
        self::assertSame(array_values(array_diff($expected, $new)), array_values(array_diff($actual, $new)), $table);
    }

    /**
     * Проверяет, что владельцы и зависимые записи создаются раньше связанных таблиц.
     *
     * @param array<string,\xmldb_table> $tables Таблицы в порядке XMLDB.
     */
    private function assert_dependent_table_order(array $tables): void {
        $names = array_map(static fn(\xmldb_table $table): string => $table->getName(), array_values($tables));
        $dependents = [
            'spchat', 'spmsg', 'spvoice', 'spwork', 'spnotify', 'reviewwork', 'reviewattempt', 'reviewdecision', 'attemptpart',
            'imp_notice', 'reviewnotice', 'player_pref',
        ];
        foreach ($dependents as $suffix) {
            $name = 'smoothlingua_' . $suffix;
            $position = array_search($name, $names, true);
            self::assertNotFalse($position, $name);
            foreach (array_unique(self::FOREIGN_KEYS[$name]) as $referenced) {
                if (!isset(self::FIELDS[$referenced])) {
                    continue;
                }
                $ownerposition = array_search($referenced, $names, true);
                self::assertNotFalse($ownerposition, $referenced);
                self::assertLessThan($position, $ownerposition, "$referenced → $name");
            }
        }
    }
}
