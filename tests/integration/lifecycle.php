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

/**
 * Проверка полного цикла штатной установки, удаления и переустановки.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\context\course;
use core\context\module;
use core\task\manager;
use core_courseformat\formatactions;
use mod_smoothlingua\event\course_module_viewed;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\content\asset_file;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\import\choices;
use mod_smoothlingua\local\import\status_page;
use mod_smoothlingua\local\import\workflow;
use mod_smoothlingua\local\import\submissions;
use mod_smoothlingua\local\player\page_view;
use mod_smoothlingua\local\player\submission;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\local\review\confirmation;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\intake;
use mod_smoothlingua\local\review\result as review_result;
use mod_smoothlingua\local\review\review_archive;
use mod_smoothlingua\local\speaking\voice;
use mod_smoothlingua\local\import\workspace_path;
use mod_smoothlingua\task\process_review_source;
use mod_smoothlingua\task\reconcile_assignments;
use mod_smoothlingua\task\reconcile_meetings;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    $starttime = hrtime(true);
    register_shutdown_function(static function () use ($starttime): void {
        global $DB;

        $metrics = [
            'seconds' => round((hrtime(true) - $starttime) / 1e9, 3),
            'reads' => $DB?->perf_get_reads(),
            'writes' => $DB?->perf_get_writes(),
            'queries' => $DB?->perf_get_queries(),
            'sqlseconds' => round($DB?->perf_get_queries_time() ?? 0, 3),
            'peakmib' => memory_get_peak_usage(true) / 1048576,
        ];
        file_put_contents(
            __DIR__ . '/metrics.log',
            basename($_SERVER['SCRIPT_FILENAME']) . ' ' . json_encode($metrics) . PHP_EOL,
            FILE_APPEND,
        );
    });
    return;
}

define('CLI_SCRIPT', true);
require(__DIR__ . '/core/config.php');

if ($CFG->dbname !== 'lifecycle' || $CFG->dataroot !== __DIR__ . '/data'
        || $CFG->dboptions['dbsocket'] !== __DIR__ . '/socket' || $DB->get_prefix() !== 'lc_') {
    throw new RuntimeException('Required: isolated lifecycle installation');
}

require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/calendar/lib.php');
require_once($CFG->dirroot . '/group/lib.php');
require_once($CFG->libdir . '/resourcelib.php');
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->dirroot . '/completion/criteria/completion_criteria_activity.php');
require_once($CFG->libdir . '/messagelib.php');

const COMPONENT = 'mod_smoothlingua';
const PREFERENCES = [
    'smoothlingua_hidecompleted', 'smoothlingua_autoexpand', 'smoothlingua_expandmedia', 'smoothlingua_subtitles',
    'smoothlingua_meeting_startminute', 'smoothlingua_meeting_duration', 'smoothlingua_navigationmode',
];
const PROFILE_VALUES = [['0', '1', '1', '0', '0', '30', 'panel'], ['1', '0', '0', '1', '480', '45', 'contents']];
const PROVIDERS = ['importnotification', 'meetingnotification', 'peerreviewcompleted', 'speakingmessage', 'teacherreviewcompleted'];
const WEBFUNCTION = 'mod_smoothlingua_set_lesson_preference';
const FOREIGN_PROVIDER = 'moodle_instantmessage_disable';
const CACHE_KEY = 'lifecycle_before_uninstall';
const CONTROLPREF = 'smoothlingua_hidecompleted_extra';
const SCHEDULED = [
    'dispatch_import_notices', 'dispatch_meeting_notices', 'dispatch_review_notices', 'purge_import_logs', 'recover_imports', 'sweep_assignments', 'sweep_meetings', 'sweep_reviews',
];
const FILEAREAS = ['attemptasset', 'importasset', 'importsummary', 'importzip', 'intro', 'lessonasset', 'restorehold'];

/** Останавливает тест при отклонении от проверяемого состояния. */
function expect(bool $condition, string $description): void {
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

/** Создаёт размещение Moodle и опубликованную ревизию с материалом. */
function lesson(stdClass $course, string $name): stdClass {
    global $DB;

    $activity = new stdClass();
    $activity->sourcekey = identity::lesson_key($name);
    $activity->lessonid = $DB->insert_record('smoothlingua_lesson', [
        'courseid' => $course->id, 'sourceid' => $name, 'sourcekey' => $activity->sourcekey,
    ]);
    $activity->instanceid = $DB->insert_record('smoothlingua', [
        'course' => $course->id, 'lessonid' => $activity->lessonid, 'name' => $name, 'intro' => 'Lifecycle intro',
        'introformat' => FORMAT_HTML, 'timecreated' => time(), 'timemodified' => time(),
    ]);
    $activity->cmid = add_course_module((object) [
        'course' => $course->id, 'instance' => $activity->instanceid, 'visible' => 1, 'visibleold' => 1,
        'groupmode' => VISIBLEGROUPS,
        'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
    ]);
    course_add_cm_to_section($course, $activity->cmid, 0);
    $activity->contextid = module::instance($activity->cmid)->id;
    $contentid = $DB->insert_record('smoothlingua_content', [
        'lessonid' => $activity->lessonid, 'renderformat' => 'multifill', 'version' => 1, 'formatversion' => '1.0',
        'title' => $name, 'linecount' => 1, 'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
    ]);
    $pageid = $DB->insert_record('smoothlingua_page', [
        'contentid' => $contentid, 'sourceid' => 'page', 'sourcekey' => hash('sha256', 'page'), 'sortindex' => 0,
    ]);
    $activity->contentid = $contentid;
    [$activity->nodeid, $task] = fixture_node($activity, $pageid, 'exercise', 'task', 0);
    [, $written] = fixture_node($activity, $pageid, 'written', 'multifill', 1, ['parentid' => $task, 'checkable' => 0]);
    [, $image] = fixture_node($activity, $pageid, 'image', 'media', 2, ['parentid' => $task]);
    [$activity->speakingid] = fixture_node($activity, $pageid, 'dialogue', 'task', 3, ['speaking' => 1]);
    $DB->insert_record('smoothlingua_data', [
        'nodecontentid' => $written, 'sortindex' => 0, 'datatype' => 'text', 'datarole' => 'body',
        'textvalue' => text_storage::encode('Write a short answer.'), 'hint' => '',
    ]);
    $dataid = $DB->insert_record('smoothlingua_data', [
        'nodecontentid' => $image, 'sortindex' => 0, 'datatype' => 'media', 'hint' => '', 'datarole' => 'body',
    ]);
    $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $activity->lessonid]);
    $bytes = file_get_contents(__DIR__ . '/material.png');
    // File API хранит каноническое имя публикации отдельно от исходного имени материала.
    $asset = [
        'dataid' => $dataid, 'sourcefilename' => 'shared.png', 'filename' => 'asset.png',
        'mimetype' => 'image/png', 'filesize' => strlen($bytes), 'contenthash' => sha1($bytes),
    ];
    $assetid = (int) $DB->insert_record('smoothlingua_asset', $asset);
    $activity->file = get_file_storage()->create_file_from_string([
        'contextid' => $activity->contextid, 'component' => COMPONENT, 'filearea' => 'lessonasset',
        'itemid' => $assetid, 'filepath' => '/', 'filename' => $asset['filename'], 'mimetype' => $asset['mimetype'],
    ], $bytes);
    $resolved = asset_file::resolve((int) $activity->contextid, $asset + ['assetid' => $assetid, 'datarole' => 'body']);
    expect($resolved instanceof stored_file, sprintf(
        'Cannot resolve fixture media in context %d, lessonasset/%d/%s, %d bytes, SHA-1 %s, created file status %d',
        $activity->contextid,
        $assetid,
        $asset['filename'],
        $asset['filesize'],
        $asset['contenthash'],
        $activity->file->get_status(),
    ));
    // PostgreSQL возвращает ID прочитанной строки строкой, а ID новой записи целым числом.
    $createdid = (int) $activity->file->get_id();
    $resolvedid = (int) $resolved->get_id();
    expect($createdid > 0 && $resolvedid === $createdid, "Fixture media resolved to file $resolvedid, expected $createdid");
    expect($resolved->get_mimetype() === $asset['mimetype'],
        "Fixture media MIME {$resolved->get_mimetype()} differs from {$asset['mimetype']}");
    rebuild_course_cache((int) $course->id, true);
    return $activity;
}

/**
 * Сохраняет постоянную ноду и её размещение в авторской ревизии тестового урока.
 *
 * @return array{int,int} ID ноды и размещения.
 */
function fixture_node(
    stdClass $activity,
    int $pageid,
    string $sourceid,
    string $type,
    int $position,
    array $flags = [],
): array {
    global $DB;

    $nodeid = (int) $DB->insert_record('smoothlingua_node', [
        'lessonid' => $activity->lessonid, 'sourceid' => $sourceid, 'sourcekey' => hash('sha256', $sourceid),
    ]);
    $placement = (int) $DB->insert_record('smoothlingua_nodecontent', [
        'contentid' => $activity->contentid, 'pageid' => $pageid, 'nodeid' => $nodeid,
        'sortindex' => $position, 'nodetype' => $type,
    ] + $flags);
    return [$nodeid, $placement];
}

/** Наполняет проверенный граф истории, который экспортирует штатная корзина Moodle. */
function history(stdClass $course, stdClass $activity, int $userid, int $teacherid, int $partnerid): void {
    global $DB;

    enrol_participant($course, $teacherid, 'editingteacher');
    expect(course_settings::save((int) $course->id, false, true, (int) get_admin()->id, [
        'peerreviewenabled' => false, 'teacherreviewenabled' => false,
    ]), 'Could not enable teacher review for the fixture course');
    $attemptid = accept_written_history($activity, $userid);
    $reviewid = confirm_written_history($activity, $attemptid, $teacherid);
    expect($DB->record_exists('smoothlingua_reviewnotice', [
        'workid' => $reviewid, 'attemptid' => $attemptid, 'recipientid' => $userid, 'kind' => 'teacher', 'status' => 'pending',
    ]), 'The confirmed fixture has no pending review notice');

    $graph = review_archive::live((int) $course->id, (int) $activity->cmid, (int) $activity->lessonid, (int) $activity->contextid);
    expect(isset($graph['snapshots'][$attemptid]) && !empty($graph['snapshots'][$attemptid]['files']),
        'The accepted work has no sealed snapshot and archived material');
    $DB->insert_record('smoothlingua_player_pref', [
        'lessonid' => $activity->lessonid, 'userid' => $userid, 'flag' => 'hidecompleted', 'value' => 0,
    ]);
    enrol_participant($course, $partnerid);
    seed_speaking_history($course, (int) $activity->speakingid, $userid, $teacherid, $partnerid);
    seed_completion_history($activity, $userid);
}

/** Сдаёт свободный ответ и запечатывает исходные материалы через штатный плеер. */
function accept_written_history(stdClass $activity, int $userid): int {
    global $DB, $PAGE;

    $previouspage = $PAGE;
    \core\session\manager::set_user(\core_user::get_user($userid, '*', MUST_EXIST));
    try {
        $PAGE = new moodle_page();
        [, $cm] = get_course_and_cm_from_cmid($activity->cmid, 'smoothlingua', 0, $userid);
        $route = page_view::parse_request(['pageid' => 'page']);
        $view = page_view::prepare($cm, $cm->context, $userid, $route, openview: true);
        expect(is_string($view['viewnonce']), 'Could not open the written history fixture');
        $text = '<p>Lifecycle written answer</p>';
        $result = submission::execute(snapshot::read($cm, $cm->context, $userid, true), [
            'operation' => 'submit', 'page' => $view['page']['locator'], 'contentid' => $activity->contentid,
            'ownerid' => $activity->nodeid, 'managedchoices' => [], 'freechoices' => [], 'viewnonce' => $view['viewnonce'],
            'workversion' => 0, 'requestid' => bin2hex(random_bytes(16)), 'input' => [[
                'nodeid' => 'written', 'values' => [['inputindex' => 1, 'textvalue' => $text, 'textformat' => (int) FORMAT_HTML]],
            ]],
        ]);
        $attemptid = (int) ($result['attemptid'] ?? 0);
        expect($result['state'] === 'accepted' && $attemptid > 0, 'Written fixture rejected: ' . json_encode($result));
        $responseid = $DB->get_field('smoothlingua_response', 'id', ['attemptid' => $attemptid], MUST_EXIST);
        $pair = $DB->get_record('smoothlingua_responsevalue', ['responseid' => $responseid], 'id,textvalue,textformat', MUST_EXIST);
        expect((int) $pair->textformat === (int) FORMAT_HTML && text_storage::decode($pair->textvalue) === $text,
            'The accepted fixture lost its exact HTML and format');
        return $attemptid;
    } finally {
        \core\session\manager::set_user(get_admin());
        $PAGE = $previouspage;
    }
}

/** Принимает и подтверждает штатную позицию проверки под зачисленным преподавателем. */
function confirm_written_history(stdClass $activity, int $attemptid, int $teacherid): int {
    $intake = intake::accept_attempt($attemptid);
    $reviewid = $intake['reviewid'];
    expect(in_array($intake['status'], ['accepted', 'replayed'], true) && is_int($reviewid),
        'Written fixture has no review work: ' . json_encode($intake));
    \core\session\manager::set_user(\core_user::get_user($teacherid, '*', MUST_EXIST));
    try {
        [, $cm] = get_course_and_cm_from_cmid($activity->cmid, 'smoothlingua', 0, $teacherid);
        $detail = review_result::for_review($cm, $teacherid, $reviewid, 'teacher');
        expect(is_array($detail) && is_string($detail['operationkey']), 'Teacher cannot open the queued fixture');
        $outcome = confirmation::confirm($cm, $teacherid, $reviewid, 'teacher', 'Lifecycle receipt', $detail['operationkey']);
        expect($outcome['status'] === 'accepted', 'Teacher could not confirm the queued fixture: ' . $outcome['status']);
        return $reviewid;
    } finally {
        \core\session\manager::set_user(get_admin());
    }
}

/** Создаёт полный состав двух участников и личное голосовое сообщение на отдельной устной ноде. */
function seed_speaking_history(stdClass $course, int $nodeid, int $userid, int $teacherid, int $partnerid): void {
    global $DB;

    $now = time();
    $groupid = groups_create_group((object) ['courseid' => $course->id, 'name' => 'Lifecycle practice']);
    $cfgid = $DB->insert_record('smoothlingua_groupcfg', [
        'nodeid' => $nodeid, 'targetkind' => 'speaking', 'usermodified' => $teacherid, 'timemodified' => $now,
    ]);
    foreach ([$userid, $partnerid] as $memberid) {
        expect(groups_add_member($groupid, $memberid), 'Could not create the fixture group roster');
    }
    $assignmentid = cycle::open((int) $cfgid, (int) $groupid, 'Lifecycle practice', 'pair', false, [$userid, $partnerid], [], $now);
    $DB->insert_record('smoothlingua_groupbind', compact('cfgid', 'groupid', 'assignmentid'));

    $chatid = $DB->insert_record('smoothlingua_spchat', [
        'nodeid' => $nodeid, 'ownertype' => 'individual', 'ownerid' => $userid, 'timecreated' => $now,
    ]);
    $messageid = $DB->insert_record('smoothlingua_spmsg', [
        'chatid' => $chatid, 'userid' => $userid, 'authornick' => 'Lifecycle', 'kind' => 'voice',
        'operationkey' => 'user:' . $userid . ':' . bin2hex(random_bytes(16)), 'timecreated' => $now,
    ]);
    $encoded = file_get_contents(__DIR__ . '/tone.webm.b64');
    expect(is_string($encoded), 'Missing WebM audio fixture');
    $audio = base64_decode($encoded, true);
    expect(is_string($audio) && $audio !== '', 'Invalid base64 WebM audio fixture');
    $DB->insert_record('smoothlingua_spvoice', ['messageid' => $messageid] + voice::validate_bytes($audio));
}

/** Сохраняет штатный контроль прохождения и вводный файл активности. */
function seed_completion_history(stdClass $activity, int $userid): void {
    global $DB;

    $now = time();
    $DB->set_field('course_modules', 'completion', 1, ['id' => $activity->cmid]);
    $DB->insert_record('course_modules_completion', [
        'coursemoduleid' => $activity->cmid, 'userid' => $userid, 'completionstate' => 1, 'timemodified' => $now,
    ]);
    $DB->insert_record('course_modules_viewed', [
        'coursemoduleid' => $activity->cmid, 'userid' => $userid, 'timecreated' => $now,
    ]);
    get_file_storage()->create_file_from_storedfile([
        'contextid' => $activity->contextid, 'component' => COMPONENT, 'filearea' => 'intro', 'itemid' => 0,
    ], $activity->file);
}

/** Сохраняет личное событие встречи, ожидающее уведомление и контрольное событие Core. */
function meeting(int $courseid, int $userid): int {
    global $DB;

    $now = time();
    $event = (object) [
        'name' => 'Lifecycle', 'description' => 'Scheduled', 'format' => FORMAT_HTML, 'eventtype' => 'user',
        'userid' => $userid, 'courseid' => 0, 'modulename' => '', 'instance' => 0, 'timestart' => $now + DAYSECS,
        'timeduration' => 1800, 'visible' => 1,
    ];
    $control = calendar_event::create(clone $event, false)->id;
    $event->component = COMPONENT;
    $event->type = CALENDAR_EVENT_TYPE_ACTION;
    $eventid = calendar_event::create($event, false)->id;
    $groupid = groups_create_group((object) ['courseid' => $courseid, 'name' => 'Lifecycle']);
    $meetingid = $DB->insert_record('smoothlingua_meet', [
        'courseid' => $courseid, 'groupid' => $groupid, 'state' => 'confirmed', 'timecreated' => $now, 'timemodified' => $now,
    ]);
    $proposalid = $DB->insert_record('smoothlingua_meetproposal', [
        'meetingid' => $meetingid, 'authorid' => $userid, 'reason' => 'initial', 'timestart' => $now + DAYSECS,
        'durationmins' => 30, 'status' => 'confirmed', 'timecreated' => $now,
    ]);
    $DB->set_field('smoothlingua_meet', 'proposalid', $proposalid, ['id' => $meetingid]);
    $DB->insert_record('smoothlingua_meetcal', compact('meetingid', 'proposalid', 'userid', 'eventid'));
    $DB->insert_record('smoothlingua_meetnotice', [
        'meetingid' => $meetingid, 'proposalid' => $proposalid, 'userid' => $userid, 'kind' => 'confirmed',
        'eventkey' => hash('sha256', 'lifecycle-meeting-' . $meetingid), 'status' => 'pending', 'timecreated' => $now, 'timemodified' => $now,
    ]);
    return $control;
}

/** Принимает ZIP штатным сервисом и оставляет порцию в очереди. */
function import_package(string $path): array {
    global $USER;

    $contextid = \core\context\user::instance($USER->id)->id;
    $draftid = file_get_unused_draft_itemid();
    $file = get_file_storage()->create_file_from_pathname([
        'contextid' => $contextid, 'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid,
        'filepath' => '/', 'filename' => 'lifecycle.zip', 'userid' => $USER->id,
    ], $path);
    expect($file instanceof stored_file, 'Could not create draft');
    $jobid = submissions::accept((int) $USER->id, $draftid);
    expect($jobid > 0, 'Could not accept import');
    return [$jobid, $file->get_id()];
}

/**
 * Проходит настоящие порции Moodle и подтверждает привязку курса и разделов.
 *
 * @param string $path Путь к входному ZIP.
 * @param stdClass $course Независимая заранее созданная цель.
 * @return int Идентификатор завершённого импорта.
 */
function publish_package(string $path, stdClass $course): int {
    global $DB;

    [$jobid] = import_package($path);
    $userid = (int) get_admin()->id;
    $section = course_create_section($course, 1);
    $deadline = time() + 1800;
    do {
        $job = $DB->get_record('smoothlingua_import', ['id' => $jobid], '*', MUST_EXIST);
        if ($job->status === 'done') {
            expect((int) $job->courseid === (int) $course->id, "Import $jobid published into the wrong course");
            return $jobid;
        }
        if ($job->status === 'awaitingchoice') {
            $choice = match ($job->pendingaction) {
                'course' => ['type' => 'course', 'courseid' => (int) $course->id, 'visible' => null],
                'root' => ['type' => 'root', 'sectionid' => (int) $section->id],
                'scope' => scope_choice($jobid, $userid),
                default => throw new RuntimeException("Unexpected import choice $job->pendingaction"),
            };
            $accepted = choices::submit($jobid, $userid, (int) $job->choiceversion, $choice);
            expect($accepted === 'accepted', "Import $jobid rejected $job->pendingaction: $accepted");
            continue;
        }

        expect(
            in_array($job->status, ['queued', 'running', 'retrying'], true),
            "Import $jobid failed in $job->phase/$job->status: $job->errorcode",
        );
        $taskid = $DB->get_field('smoothlingua_imp_piece', 'taskid', [
            'id' => $job->activepieceid, 'importid' => $jobid,
        ], MUST_EXIST);
        if (run_ready_task((int) $taskid)) {
            \core\session\manager::set_user(get_admin());
        }
    } while (time() < $deadline);
    throw new RuntimeException("Import $jobid timed out");
}

/**
 * Берёт штатный допустимый вариант для неоднозначного раздела или подраздела.
 *
 * @param int $jobid Точное задание в состоянии ожидания.
 * @param int $userid Инициатор импорта.
 * @return array{type:string,planscopeid:int,sectionid:int} Подтверждаемая цель.
 */
function scope_choice(int $jobid, int $userid): array {
    $pending = status_page::get($jobid, $userid)['pending'];
    expect(is_array($pending) && $pending['type'] === 'scope' && !empty($pending['options']), 'No permissible import scope');
    return ['type' => 'scope', 'planscopeid' => $pending['planscopeid'], 'sectionid' => $pending['options'][0]['id']];
}

/** Выполняет только готовую порцию через блокировки и учёт штатного runner. */
function run_ready_task(int $taskid): bool {
    global $DB;

    $task = $DB->get_record('task_adhoc', ['id' => $taskid], 'nextruntime', MUST_EXIST);
    if ($task->nextruntime > time()) {
        usleep(100_000);
        return false;
    }
    \core\cron::run_adhoc_task($taskid);
    return true;
}

/** Заселяет рабочую связь completion в штатном отчёте. */
function track_activity(stdClass $course, int $cmid, string $modulename): int {
    global $DB;

    $criterion = new completion_criteria_activity();
    $criterion->course = $course->id;
    $criterion->criteriatype = COMPLETION_CRITERIA_TYPE_ACTIVITY;
    $criterion->module = $modulename;
    $criterion->moduleinstance = $cmid;
    $criterion->insert();
    rebuild_course_cache((int) $course->id, true);
    $details = $criterion->get_details((object) ['course' => $course->id]);
    expect($details['criteria'] !== '', "Missing completion report criterion for $modulename");
    return (int) $criterion->id;
}

/** Фиксирует состояние штатных уведомлений и оставляет точечные пользовательские канальные настройки. */
function seed_message_state(int $userid): int {
    $message = new \core\message\message();
    $message->component = COMPONENT;
    $message->name = 'speakingmessage';
    $message->userfrom = \core_user::get_noreply_user();
    $message->userto = $userid;
    $message->subject = 'Lifecycle history';
    $message->fullmessage = 'Lifecycle history';
    $message->fullmessageformat = FORMAT_PLAIN;
    $message->fullmessagehtml = '';
    $message->smallmessage = 'Lifecycle history';
    $message->notification = 1;
    $notificationid = message_send($message);
    expect(is_int($notificationid) && $notificationid > 0, 'Message API did not record the control notification');
    foreach (PROVIDERS as $name) {
        set_user_preference('message_provider_' . COMPONENT . '_' . $name . '_enabled', 'popup', $userid);
        set_config('popup_provider_' . COMPONENT . '_' . $name . '_locked', 1, 'message');
        set_config(COMPONENT . '_' . $name . '_disable', '1', 'message');
    }
    set_config(FOREIGN_PROVIDER, '1', 'message');
    return $notificationid;
}

/** Проверяет уведомление наблюдателей при изменении полномочия установленного модуля. */
function exercise_observers(int $courseid): void {
    global $DB;

    $roleid = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
    $contextid = course::instance($courseid)->id;
    assign_capability('mod/smoothlingua:view', CAP_ALLOW, $roleid, $contextid, true);
    $counts = [];
    foreach ([reconcile_assignments::class, reconcile_meetings::class] as $class) {
        $counts[$class] = $DB->count_records('task_adhoc', ['classname' => '\\' . $class, 'component' => COMPONENT]);
    }
    unassign_capability('mod/smoothlingua:view', $roleid, $contextid);
    foreach ($counts as $class => $before) {
        $after = $DB->count_records('task_adhoc', ['classname' => '\\' . $class, 'component' => COMPONENT]);
        expect($after > $before, "Capability removal did not queue $class");
    }
}

/** Создаёт подтверждённого участника текущего изолированного экземпляра Moodle. */
function fixture_user(string $username, string $lastname): int {
    global $CFG;

    return \core\user::create_user((object) [
        'username' => $username, 'firstname' => 'Lifecycle', 'lastname' => $lastname,
        'email' => $username . '@example.invalid', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id,
    ], false);
}

/** Готовит данные двух курсов и сохраняет идентификаторы независимых контрольных объектов. */
function seed(string $path): void {
    global $DB, $USER;

    $userid = fixture_user('lifecycle', 'Learner');
    $teacherid = fixture_user('lifecycleteacher', 'Teacher');
    $partnerid = fixture_user('lifecyclepartner', 'Partner');
    set_user_preference('htmleditor', 'tiny', $userid);
    $userids = [(int) $USER->id, $userid];
    foreach ($userids as $index => $id) {
        set_user_preferences(array_combine(PREFERENCES, PROFILE_VALUES[$index]) + [CONTROLPREF => 'keep'], $id);
    }
    set_config('enablecompletion', 1);
    set_config('enabled_stores', 'logstore_standard', 'tool_log');
    set_config('coursebinenable', 1, 'tool_recyclebin');
    set_config('categorybinenable', 1, 'tool_recyclebin');
    $sourceids = $jobids = $affected = [];
    $courseids = $cmids = $contextids = [];
    foreach ([1, 2] as $number) {
        $name = 'Lifecycle ' . $number;
        $course = create_course((object) [
            'category' => 1, 'fullname' => $name, 'shortname' => $name, 'format' => 'topics', 'enablecompletion' => 1,
            'startdate' => time() - DAYSECS, 'enddate' => time() + 40 * DAYSECS, 'visible' => 1,
        ]);
        enrol_participant($course, $userid);
        $jobids[] = publish_package($path, $course);
        $sourceids[] = $DB->get_fieldset_select('smoothlingua_lesson', 'sourceid', 'courseid = ? ORDER BY id', [$course->id]);
        $activity = lesson($course, 'Lifecycle independent history');
        $affected[(int) $course->id] = [
            'lessonid' => (int) $activity->lessonid, 'fileid' => $activity->file->get_id(),
        ];
        $courseids[] = (int) $course->id;
        history($course, $activity, $userid, $teacherid, $partnerid);
    }
    expect(count($sourceids[0]) === 6 && $sourceids[0] === $sourceids[1], 'The package did not publish both sets of source IDs');
    foreach ($DB->get_records('smoothlingua', [], 'id') as $instance) {
        $cm = get_coursemodule_from_instance('smoothlingua', $instance->id, $instance->course, false, MUST_EXIST);
        $cmids[] = (int) $cm->id;
        $contextids[] = (int) module::instance($cm->id)->id;
    }
    $criterionid = track_activity($course, (int) $activity->cmid, 'smoothlingua');
    $controlcourse = create_course((object) [
        'category' => 1, 'fullname' => 'Independent course', 'shortname' => 'Independent', 'enablecompletion' => 1,
        'startdate' => time() - 2 * DAYSECS, 'enddate' => time() + 30 * DAYSECS, 'visible' => 0,
        'summary' => 'Independent summary', 'summaryformat' => FORMAT_HTML,
    ]);
    $enrolmentid = enrol_participant($controlcourse, $userid);
    $page = add_moduleinfo((object) [
        'course' => $controlcourse->id, 'module' => $DB->get_field('modules', 'id', ['name' => 'page'], MUST_EXIST),
        'modulename' => 'page', 'name' => 'Control', 'intro' => '', 'introformat' => FORMAT_HTML,
        'content' => 'Control', 'contentformat' => FORMAT_HTML, 'section' => 0, 'visible' => 1,
        'display' => RESOURCELIB_DISPLAY_OPEN, 'printintro' => 0, 'printlastmodified' => 0, 'completion' => 1,
    ], $controlcourse);
    $controlcriterionid = track_activity($controlcourse, (int) $page->coursemodule, 'page');
    $completionid = $DB->insert_record('course_completions', [
        'course' => $controlcourse->id, 'userid' => $userid, 'timeenrolled' => time() - DAYSECS, 'timecompleted' => time(),
    ]);
    $reportpage = add_moduleinfo((object) [
        'course' => $course->id, 'module' => $DB->get_field('modules', 'id', ['name' => 'page'], MUST_EXIST),
        'modulename' => 'page', 'name' => 'Report control', 'intro' => '', 'introformat' => FORMAT_HTML,
        'content' => 'Control', 'contentformat' => FORMAT_HTML, 'section' => 0, 'visible' => 1,
        'display' => RESOURCELIB_DISPLAY_OPEN, 'printintro' => 0, 'printlastmodified' => 0, 'completion' => 1,
    ], $course);
    $reportcontrolid = track_activity($course, (int) $reportpage->coursemodule, 'page');
    $fs = get_file_storage();
    $pagefile = $fs->create_file_from_storedfile([
        'contextid' => module::instance($page->coursemodule)->id, 'component' => 'mod_page', 'filearea' => 'content', 'itemid' => 0,
    ], $activity->file);
    expect($pagefile->get_contenthash() === $activity->file->get_contenthash(), 'Files do not share the physical content');
    $summaryfile = $fs->create_file_from_storedfile([
        'contextid' => course::instance($controlcourse->id)->id, 'component' => 'course', 'filearea' => 'summary',
        'itemid' => 0, 'filename' => 'independent.png',
    ], $activity->file);
    $deleted = lesson($course, 'In recycle bin');
    formatactions::cm($course)->delete($deleted->cmid);
    expect(!$DB->record_exists('course_modules', ['id' => $deleted->cmid]), 'Ordinary activity deletion failed');
    expect($DB->record_exists('smoothlingua', ['id' => $activity->instanceid])
        && $fs->get_file_by_id($activity->file->get_id())->get_content() === $pagefile->get_content(), 'Sibling lesson failed');
    $recyclerecord = $DB->get_record('tool_recyclebin_course', [
        'courseid' => $course->id, 'name' => 'In recycle bin',
    ], '*', MUST_EXIST);
    $recyclefiles = $fs->get_area_files(
        course::instance($course->id)->id, 'tool_recyclebin', 'recyclebin_course', $recyclerecord->id, '', false,
    );
    expect(count($recyclefiles) === 1, 'Missing recycle bin backup');
    $recyclefile = reset($recyclefiles);
    set_config('enabled_stores', 'logstore_standard', 'tool_log');
    get_log_manager(true);
    course_module_viewed::create(['objectid' => $activity->instanceid, 'context' => module::instance($activity->cmid)])->trigger();
    get_log_manager(true);
    $logid = $DB->get_field('logstore_standard_log', 'id', [
        'component' => COMPONENT, 'action' => 'viewed', 'contextid' => $activity->contextid,
    ], MUST_EXIST);
    [$jobid, $draftid] = import_package($path);
    $sysid = \core\context\system::instance()->id;
    $fs->create_file_from_storedfile([
        'contextid' => $sysid, 'component' => COMPONENT, 'filearea' => 'importasset', 'itemid' => $activity->file->get_itemid(),
    ], $activity->file);
    $fs->create_file_from_storedfile([
        'contextid' => $sysid, 'component' => COMPONENT, 'filearea' => 'restorehold', 'itemid' => 13000,
        'filename' => str_repeat('a', 32) . '-' . $activity->file->get_contenthash(),
    ], $activity->file);
    set_config('restoreholdreclaimoffset', '64', COMPONENT);
    $fs->create_file_from_storedfile([
        'contextid' => $sysid, 'component' => COMPONENT, 'filearea' => 'importsummary', 'itemid' => $jobid,
        'filename' => 'shared.png',
    ], $activity->file);
    $DB->update_record('smoothlingua_import', [
        'id' => $jobid, 'newfullname' => 'Paused', 'newsummary' => '@@PLUGINFILE@@/shared.png',
        'newsummaryformat' => FORMAT_HTML, 'coursevisible' => 0,
    ]);
    expect(workflow::pause($jobid, (int) $USER->id) === 'accepted', 'Could not pause the unfinished import');
    [$queuedid] = import_package($path);
    [$cleaningid] = import_package($path);
    expect(workflow::pause($cleaningid, (int) $USER->id) === 'accepted', 'Could not pause the import to be removed');
    expect(workflow::request_cleanup($cleaningid, (int) $USER->id) === 'accepted', 'Could not request cleanup');
    $workspace = workspace_path::create_job($jobid);
    foreach (['package.zip.part', 'checkpoint/package-copy.json.part', 'assets/2.bin', 'lessons/0/lesson.json'] as $name) {
        $file = $workspace . '/' . $name;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        expect(file_put_contents($file, 'fixture') === 7, 'Cannot write workspace fixture');
    }
    $orphan = dirname($workspace) . '/999981';
    mkdir($orphan, 0700);
    file_put_contents($orphan . '/.tmp', 'fixture');
    $sibling = dirname($workspace, 2) . '/imports-other';
    file_put_contents($sibling, 'keep');
    expect(symlink($sibling, $orphan . '/link'), 'Cannot create workspace link');
    $eventid = meeting((int) $course->id, $userid);
    exercise_observers((int) $course->id);
    $notificationid = seed_message_state($userid);
    $serviceid = $DB->insert_record('external_services', [
        'name' => 'Lifecycle ACL control', 'shortname' => 'lifecycle_acl_control', 'enabled' => 0,
        'restrictedusers' => 1, 'timecreated' => time(),
    ]);
    $DB->insert_record('external_services_functions', ['externalserviceid' => $serviceid, 'functionname' => WEBFUNCTION]);
    $task = new \core\task\fix_file_timestamps_task();
    $task->set_next_run_time(time() + DAYSECS);
    $taskid = manager::queue_adhoc_task($task);
    $records = [
        'external_services' => $serviceid, 'course_completions' => $completionid,
        'course' => $controlcourse->id, 'course_modules' => $page->coursemodule,
        'user' => $userid, 'user_enrolments' => $enrolmentid, 'task_adhoc' => $taskid, 'event' => $eventid,
        'tool_recyclebin_course' => $recyclerecord->id, 'logstore_standard_log' => $logid,
        'notifications' => $notificationid, 'course_completion_criteria' => $controlcriterionid,
    ];
    $files = [];
    foreach ([$pagefile, $summaryfile, $recyclefile, $fs->get_file_by_id($draftid)] as $file) {
        $files[$file->get_id()] = file_hash($file);
    }
    $ids = compact(
        'courseids', 'cmids', 'contextids', 'userids', 'records', 'files', 'criterionid', 'reportcontrolid',
        'jobids', 'jobid', 'queuedid', 'cleaningid', 'sourceids', 'affected', 'teacherid', 'partnerid',
    );
    file_put_contents('ids.json', json_encode($ids, JSON_THROW_ON_ERROR));
    file_put_contents('course.txt', (string) $courseids[0]);
    // Пользовательский CLI-архив проверяет байты материалов, корзина дополнительно сохраняет историю.
    set_config('backup_general_users', '0', 'backup');
}

/** Зачисляет участника с заданной ролью через штатный механизм ручной записи. */
function enrol_participant(stdClass $course, int $userid, string $rolename = 'student'): int {
    global $DB;

    $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
    $roleid = $DB->get_field('role', 'id', ['shortname' => $rolename], MUST_EXIST);
    enrol_get_plugin('manual')->enrol_user($instance, $userid, $roleid);
    return (int) $DB->get_field('user_enrolments', 'id', ['enrolid' => $instance->id, 'userid' => $userid], MUST_EXIST);
}

/** Проводит локальное удаление на отдельной копии и проверяет сохранность исходных книг, файлов и профиля. */
function delete_owned_data(array $ids): array {
    global $DB;

    $userid = $ids['userids'][1];
    $scopes = [];
    foreach (['Activity deletion', 'Course deletion'] as $name) {
        $target = create_course((object) ['category' => 1, 'fullname' => $name, 'shortname' => $name]);
        enrol_participant($target, $userid);
        $activity = lesson($target, 'Lifecycle independent history');
        history($target, $activity, $userid, $ids['teacherid'], $ids['partnerid']);
        $scopes[] = [$target, $activity];
    }
    [$course, $activity] = $scopes[0];
    $attemptid = $DB->get_field('smoothlingua_attempt', 'id', ['nodeid' => $activity->nodeid, 'userid' => $userid], MUST_EXIST);
    $worker = new process_review_source();
    $worker->set_custom_data(['attemptid' => (int) $attemptid]);
    $queuedworker = manager::get_queued_adhoc_task_record($worker);
    expect($queuedworker !== false, 'The new submission did not enqueue a review-source worker');
    $worktaskid = (int) $queuedworker->id;
    formatactions::cm($course)->delete((int) $activity->cmid, true);
    $task = $DB->get_record('task_adhoc', ['classname' => '\core_course\task\course_delete_modules'], '*', MUST_EXIST);
    expect(run_ready_task((int) $task->id), 'Core did not dispatch the queued module removal');
    \core\session\manager::set_user(get_admin());
    expect(!$DB->record_exists('task_adhoc', ['id' => $task->id]), 'Native module deletion is still queued or scheduled for retry');
    expect(!$DB->record_exists('course_modules', ['id' => $activity->cmid]), 'Native asynchronous deletion left the module');
    expect(!$DB->record_exists('task_adhoc', ['id' => $worktaskid]), 'Module removal left its queued review-source worker');
    expect($DB->record_exists('course', ['id' => $course->id]), 'Activity removal deleted its course');
    $modulebin = $DB->get_record('tool_recyclebin_course', [
        'courseid' => $course->id, 'name' => 'Lifecycle independent history',
    ], '*', MUST_EXIST);
    $ids = retain_recycle_backup($ids, (int) course::instance($course->id)->id, 'recyclebin_course', (int) $modulebin->id);

    [$course] = $scopes[1];
    expect(delete_course($course, false, false), 'Core course removal failed');
    expect(!$DB->record_exists('course', ['id' => $course->id]), 'Deleted course still exists');
    $coursebin = $DB->get_record('tool_recyclebin_category', [
        'categoryid' => $course->category, 'shortname' => $course->shortname,
    ], '*', MUST_EXIST);
    $ids['records']['tool_recyclebin_category'] = (int) $coursebin->id;
    $categorycontext = \core\context\coursecat::instance($course->category);
    $ids = retain_recycle_backup($ids, (int) $categorycontext->id, 'recyclebin_coursecat', (int) $coursebin->id);
    foreach ($scopes as [, $activity]) {
        foreach ([
            'smoothlingua_lesson' => ['id' => $activity->lessonid],
            'smoothlingua_player_pref' => ['lessonid' => $activity->lessonid],
            'smoothlingua_reviewnotice' => ['lessonid' => $activity->lessonid],
            'smoothlingua_attempt' => ['nodeid' => $activity->nodeid],
            'course_modules_completion' => ['coursemoduleid' => $activity->cmid],
            'course_modules_viewed' => ['coursemoduleid' => $activity->cmid],
            'course_modules' => ['id' => $activity->cmid],
            'context' => ['id' => $activity->contextid],
            'files' => ['contextid' => $activity->contextid, 'component' => COMPONENT],
        ] as $table => $where) {
            expect(!$DB->record_exists($table, $where), "Ordinary removal left $table for CM $activity->cmid");
        }
    }
    $notices = $DB->count_records('notifications', ['component' => COMPONENT]);
    $works = $DB->count_records('smoothlingua_reviewwork');
    $replayid = manager::queue_adhoc_task($worker);
    expect(run_ready_task((int) $replayid), 'Could not run the stale worker through Task API');
    \core\session\manager::set_user(get_admin());
    expect(!$DB->record_exists('task_adhoc', ['id' => $replayid]), 'Stale worker did not terminate');
    expect($DB->count_records('smoothlingua_reviewwork') === $works
        && $DB->count_records('notifications', ['component' => COMPONENT]) === $notices, 'Stale worker recreated removed data');
    foreach ($ids['affected'] as $copy) {
        expect($DB->record_exists('smoothlingua_player_pref', ['lessonid' => $copy['lessonid'], 'userid' => $userid, 'value' => 0]),
            'Independent lesson override was lost');
        expect($DB->record_exists('smoothlingua_reviewnotice', ['lessonid' => $copy['lessonid'], 'status' => 'pending']),
            'Independent lesson receipt was lost');
        expect(get_file_storage()->get_file_by_id($copy['fileid']) instanceof stored_file, 'Independent lesson file was lost');
    }
    expect(get_user_preferences(PREFERENCES[4], null, $ids['userids'][0]) === '0', 'Profile changed during ordinary removal');
    return $ids;
}

/** Запоминает новый архив штатной корзины для проверки сохранности после uninstall. */
function retain_recycle_backup(array $ids, int $contextid, string $filearea, int $itemid): array {
    $files = get_file_storage()->get_area_files($contextid, 'tool_recyclebin', $filearea, $itemid, 'id', false);
    expect(count($files) === 1, "Native recycle bin did not create the archive for $filearea/$itemid");
    $archive = reset($files);
    expect($archive->get_filesize() > 0, "Recycle-bin archive $filearea/$itemid is empty");
    $ids['files'][$archive->get_id()] = file_hash($archive);
    return $ids;
}

/** Снимает состояние Core и плагина новым процессом на каждой границе цикла. */
function snapshot(array $ids): array {
    global $CFG, $DB;

    $tables = array_values(array_filter($DB->get_tables(false), static fn(string $name): bool =>
        $name === 'smoothlingua' || str_starts_with($name, 'smoothlingua_')));
    sort($tables);
    $names = [];
    $path = $CFG->dirroot . '/mod/smoothlingua/db/install.xml';
    if (is_file($path)) {
        $xml = simplexml_load_file($path);
        expect($xml instanceof SimpleXMLElement, 'Cannot read XMLDB declarations');
        $names = array_map('strval', $xml->xpath('//TABLE/@NAME'));
        sort($names);
    }
    $counts = [];
    foreach ($tables as $table) {
        $counts[$table] = $DB->count_records($table);
    }
    $state = [
        'tables' => $tables, 'exacttables' => $tables === $names, 'counts' => $counts,
        'module' => $DB->count_records('modules', ['name' => 'smoothlingua']),
        'version' => get_config(COMPONENT, 'version'), 'offset' => get_config(COMPONENT, 'restoreholdreclaimoffset'),
        'config' => $DB->count_records('config_plugins', ['plugin' => COMPONENT]),
        'external' => $DB->get_field('external_functions', 'id', ['name' => WEBFUNCTION]),
        'servicelinks' => $DB->count_records('external_services_functions', ['functionname' => WEBFUNCTION]),
        'eventmodulename' => $DB->count_records('event', ['modulename' => 'smoothlingua']),
        'spool' => file_exists($CFG->dataroot . '/mod_smoothlingua/imports')
            || is_link($CFG->dataroot . '/mod_smoothlingua/imports'),
        'running' => count(manager::get_running_tasks()),
    ];
    foreach (['task_scheduled', 'task_adhoc', 'event', 'capabilities', 'message_providers', 'files', 'notifications'] as $table) {
        $state[$table] = $DB->count_records($table, ['component' => COMPONENT]);
    }
    $state['taskclasses'] = component_values('task_scheduled', 'classname');
    $state['taskids'] = component_values('task_adhoc', 'id');
    $state['fileareas'] = component_values('files', 'filearea');
    $state['providers'] = component_values('message_providers', 'name');
    $definitions = \core_cache\config::instance()->get_definitions();
    $state['cacheregistration'] = array_key_exists(COMPONENT . '/speakingpresence', $definitions);
    $state['othercachedefinitions'] = array_values(array_filter(
        array_keys($definitions),
        static fn(string $id): bool => !str_starts_with($id, COMPONENT . '/'),
    ));
    sort($state['othercachedefinitions']);
    if ($state['cacheregistration']) {
        $state['cachevalue'] = cache::make(COMPONENT, 'speakingpresence')->get(CACHE_KEY);
    }
    $state['rolecaps'] = $DB->count_records_select(
        'role_capabilities',
        $DB->sql_like('capability', '?'),
        ['mod/smoothlingua:%'],
    );
    $state += message_registrations();
    if ($ids !== []) {
        $state += tracked_state($ids);
    }
    return $state;
}

/** Возвращает уникальные значения штатного реестра компонента в порядке для сравнения. */
function component_values(string $table, string $column): array {
    global $DB;

    $values = array_values(array_unique($DB->get_fieldset_select($table, $column, 'component = ?', [COMPONENT])));
    sort($values);
    return $values;
}

/** Собирает профиль и настройки провайдеров, включая выключатель сайта вне шаблона очистки Core. */
function message_registrations(): array {
    global $DB;

    $row = (array) get_config('message');
    $channel = array_filter($row, static fn(string $key): bool => str_contains($key, '_provider_' . COMPONENT . '_'), ARRAY_FILTER_USE_KEY);
    ksort($channel);
    $disable = [];
    foreach (PROVIDERS as $provider) {
        $disable[$provider] = get_config('message', COMPONENT . '_' . $provider . '_disable');
    }
    [$select, $params] = $DB->get_in_or_equal(PREFERENCES);
    return [
        'channeldefaults' => $channel, 'disabledproviders' => $disable, 'foreignprovider' => get_config('message', FOREIGN_PROVIDER),
        'providerprefs' => $DB->count_records_select(
            'user_preferences',
            $DB->sql_like('name', '?'),
            [$DB->sql_like_escape('message_provider_' . COMPONENT . '_') . '%'],
        ),
        'preferencerows' => $DB->count_records_select('user_preferences', "name $select", $params),
    ];
}

/** Проверяет ссылки Moodle по их ID и перечитывает содержимое сохранённых контрольных объектов. */
function tracked_state(array $ids): array {
    global $CFG, $DB;

    $out = [];
    $idsets = [
        'course' => ['courseids', 'id'], 'course_modules' => ['cmids', 'id'], 'context' => ['contextids', 'id'],
        'course_modules_completion' => ['cmids', 'coursemoduleid'], 'course_modules_viewed' => ['cmids', 'coursemoduleid'],
    ];
    foreach ($idsets as $table => [$key, $field]) {
        [$filter, $params] = $DB->get_in_or_equal($ids[$key]);
        $out[$table] = $DB->count_records_select($table, "$field $filter", $params);
    }
    $out['sequence'] = 0;
    foreach ($DB->get_fieldset_select('course_sections', 'sequence', '') as $sequence) {
        $out['sequence'] += count(array_intersect($ids['cmids'], explode(',', (string) $sequence)));
    }
    foreach ($ids['userids'] as $userid) {
        foreach ([...PREFERENCES, CONTROLPREF] as $name) {
            $out['preferences'][$userid][$name] = get_user_preferences($name, null, $userid);
        }
    }
    $out['sibling'] = file_get_contents($CFG->dataroot . '/mod_smoothlingua/imports-other');
    foreach ($ids['records'] as $table => $id) {
        $out['controls'][$table] = $DB->record_exists($table, ['id' => $id]);
    }
    foreach ($ids['files'] as $id => $hash) {
        $file = get_file_storage()->get_file_by_id($id);
        $out['controls']['file-' . $id] = $file !== false && file_hash($file) === $hash;
    }
    foreach (glob(__DIR__ . '/backups/*.mbz') as $file) {
        $out['backups'][basename($file)] = hash_file('sha256', $file);
    }
    $out['controlcourse'] = $DB->get_record(
        'course', ['id' => $ids['records']['course']], 'id,fullname,shortname,summary,summaryformat,visible,startdate,enddate', MUST_EXIST,
    );
    $out['completiontotal'] = $DB->get_record(
        'course_completions', ['id' => $ids['records']['course_completions']], '*', MUST_EXIST,
    );
    $out['plugincriterion'] = $DB->record_exists('course_completion_criteria', ['id' => $ids['criterionid']]);
    foreach ([$ids['reportcontrolid'], $ids['records']['course_completion_criteria']] as $id) {
        $criterion = completion_criteria_activity::fetch(['id' => $id]);
        expect($criterion instanceof completion_criteria_activity, "Missing control completion criterion $id");
        $out['report'][$id] = $criterion->get_details((object) ['course' => $criterion->course]);
    }
    if ($DB->get_manager()->table_exists('smoothlingua_import')) {
        $out['pendingimports'] = pending_imports($ids);
        $out['pendingreviews'] = $DB->count_records('smoothlingua_reviewnotice', ['status' => 'pending', 'notificationid' => null]);
    }
    return $out;
}

/** Снимает фактические дочерние строки, очередь и File API записи трёх отличающихся импортов. */
function pending_imports(array $ids): array {
    global $DB;

    $out = [];
    foreach (['jobid', 'queuedid', 'cleaningid'] as $key) {
        $job = $DB->get_record('smoothlingua_import', ['id' => $ids[$key]]);
        if ($job === false) {
            continue;
        }
        $out[$key] = [
            'id' => (int) $job->id, 'status' => $job->status, 'terminaltarget' => $job->terminaltarget,
            'pieces' => $DB->count_records('smoothlingua_imp_piece', ['importid' => $job->id]),
            'snapshot' => $DB->record_exists('files', [
                'component' => COMPONENT, 'filearea' => 'importsummary', 'itemid' => $job->id, 'filename' => 'shared.png',
            ]),
            'storedzip' => $DB->record_exists('files', [
                'component' => COMPONENT, 'filearea' => 'importzip', 'itemid' => $job->id, 'filename' => 'lifecycle.zip',
            ]),
            'spool' => is_dir(workspace_path::spool() . '/' . $job->id),
        ];
    }
    $out['receipts'] = $DB->count_records('smoothlingua_imp_notice', ['status' => 'pending', 'notificationid' => null]);
    return $out;
}

/** Перечитывает байты через File API, включая большие ZIP-файлы. */
function file_hash(stored_file $file): string {
    $handle = $file->get_content_file_handle();
    try {
        $hash = hash_init('sha256');
        hash_update_stream($hash, $handle);
        return hash_final($hash);
    } finally {
        fclose($handle);
    }
}

/** Сверяет штатные регистрации, пустые исходные таблицы и отсутствие прежнего состояния. */
function verify_fresh(array $state): void {
    $classnames = array_map(static fn(string $name): string => '\\mod_smoothlingua\\task\\' . $name, SCHEDULED);
    expect($state['module'] === 1 && $state['version'] === '2026121800', 'Unexpected installed module or Moodle build');
    expect(count($state['tables']) === 48 && $state['exacttables'], 'Unexpected installed table inventory');
    expect(array_sum($state['counts']) === 0, 'Clean install contains plugin data');
    expect($state['task_scheduled'] === count($classnames) && $state['taskclasses'] === $classnames,
        'Wrong clean scheduled task registration: ' . implode(', ', $state['taskclasses']));
    expect($state['task_adhoc'] === 0 && $state['taskids'] === [],
        'Clean installation has ad hoc tasks: ' . implode(', ', $state['taskids']));
    expect($state['providers'] === PROVIDERS && count($state['channeldefaults']) > 0, 'Wrong clean provider registration');
    expect(!in_array('1', $state['disabledproviders'], true) && $state['providerprefs'] === 0, 'Provider settings survived');
    expect($state['capabilities'] === 11 && $state['external'] !== false && $state['servicelinks'] === 0, 'Missing registrations');
    expect($state['preferencerows'] === 0 && !$state['spool'] && $state['files'] === 0, 'Preference or file residue');
    expect($state['event'] === 0 && $state['eventmodulename'] === 0 && $state['offset'] === false, 'Calendar or configuration residue');
    expect($state['cacheregistration'] && $state['cachevalue'] === false, 'Speaking cache did not start empty');
}

/** Проверяет наличие рабочих данных, отложенных задач и контролей до деинсталляции. */
function verify_seed(array $state): void {
    foreach ([
        'smoothlingua_attempt', 'smoothlingua_attemptpart', 'smoothlingua_reviewwork', 'smoothlingua_reviewattempt',
        'smoothlingua_asset', 'smoothlingua_spvoice', 'smoothlingua_meetcal', 'smoothlingua_meetnotice',
        'smoothlingua_import', 'smoothlingua_imp_piece', 'smoothlingua_imp_notice', 'smoothlingua_player_pref',
        'smoothlingua_reviewnotice', 'smoothlingua_grpassign', 'smoothlingua_grprole', 'smoothlingua_responsevalue',
    ] as $table) {
        expect(($state['counts'][$table] ?? 0) > 0, "Missing seed data in $table");
    }
    expect($state['fileareas'] === FILEAREAS && $state['files'] > count(FILEAREAS) && $state['event'] >= 1, 'Incomplete seed files');
    expect($state['spool'] && $state['task_adhoc'] > 0 && $state['running'] === 0, 'Pending tasks or workspace missing');
    expect($state['preferencerows'] === 2 * count(PREFERENCES) && $state['providerprefs'] === count(PROVIDERS), 'Expected preference rows');
    expect($state['providers'] === PROVIDERS && array_values(array_unique($state['disabledproviders'])) === ['1'],
        'Site provider settings were not seeded');
    expect($state['cachevalue'] === 'present' && $state['rolecaps'] > 0 && $state['offset'] === '64' && $state['servicelinks'] === 1,
        'Missing seeded registries');
    expect($state['notifications'] > 0 && $state['pendingreviews'] >= 2 && $state['pendingimports']['receipts'] >= 2,
        'Missing accepted notification history or pending outboxes');
    $paused = $state['pendingimports']['jobid'];
    expect($paused['status'] === 'paused' && $paused['spool'] && $paused['snapshot'] && $paused['storedzip'], 'Missing paused snapshot');
    expect($state['pendingimports']['queuedid']['pieces'] > 0 && $state['pendingimports']['cleaningid']['pieces'] > 0
        && $state['pendingimports']['cleaningid']['terminaltarget'] === 'purged', 'Expected useful queued and cleanup work');
    expect($state['course_modules'] >= 14 && $state['context'] === $state['course_modules']
        && $state['sequence'] === $state['course_modules'] && $state['course_modules_completion'] >= 2 && $state['plugincriterion'],
        'Missing initial Moodle links');
    expect(isset($state['backups']) && count($state['backups']) === 1 && !in_array(false, $state['controls'], true),
        'Independent Moodle controls were not created');
    foreach (array_values($state['preferences']) as $index => $profile) {
        expect($profile === array_combine([...PREFERENCES, CONTROLPREF], [...PROFILE_VALUES[$index], 'keep']), 'Missing profile');
    }
}

/** Описывает отсутствие рабочих ресурсов после штатной деинсталляции и cron. */
function verify_removed(array $state): void {
    expect($state['tables'] === [] && $state['counts'] === [], 'Plugin tables survived');
    foreach (['module', 'config', 'task_adhoc', 'task_scheduled', 'event', 'eventmodulename', 'files',
            'message_providers', 'capabilities', 'rolecaps', 'providerprefs', 'preferencerows', 'servicelinks'] as $key) {
        expect($state[$key] === 0, "Component state survived: $key");
    }
    expect(!$state['spool'], 'Import workspace survived component removal');
    expect(!$state['cacheregistration'], 'Speaking presence cache definition survived the Core rescan');
    expect($state['external'] === false, 'SmoothLingua external function survived component removal');
    expect($state['version'] === false && $state['channeldefaults'] === []
        && !in_array('1', $state['disabledproviders'], true), 'Plugin configuration survived');
    foreach ($state['disabledproviders'] as $name => $value) {
        expect($value === false, "Site switch still exists for $name");
    }
}

/** Сверяет разрешённую Core историю и независимые объекты по снимкам и хэшам. */
function verify_controls(array $baseline, array $state): void {
    expect($state['course_modules'] === 0 && $state['context'] === 0 && $state['sequence'] === 0 && !$state['plugincriterion'],
        'Active links to removed activities survived');
    $keys = [
        'course', 'sibling', 'backups', 'controls', 'foreignprovider', 'controlcourse', 'report', 'completiontotal',
        'course_modules_completion', 'course_modules_viewed', 'notifications', 'othercachedefinitions',
    ];
    foreach ($keys as $key) {
        expect($state[$key] === $baseline[$key], "Moodle control changed: $key");
    }
    foreach ($state['preferences'] as $preferences) {
        expect($preferences === array_fill_keys(PREFERENCES, null) + [CONTROLPREF => 'keep'], 'Unexpected Profile API state');
    }
}

/** Сопоставляет состояния на границах полного цикла. */
function verify(): void {
    [$installed, $before, $purged, $removed, $cron, $after, $smoke] = array_map(
        static fn(string $phase): array => json_decode(file_get_contents($phase . '.json'), true, flags: JSON_THROW_ON_ERROR),
        ['installed', 'before', 'uninstalled-purged', 'uninstalled', 'after-cron', 'reinstalled', 'smoke'],
    );
    verify_fresh($installed);
    verify_seed($before);
    verify_removed($removed);
    verify_removed($cron);
    expect(array_intersect($before['taskids'], $after['taskids']) === [], 'An ad hoc task ID survived reinstallation');
    verify_fresh($after);
    expect(array_keys($installed['channeldefaults']) === array_keys($after['channeldefaults'])
        && $installed['disabledproviders'] === $after['disabledproviders'], 'Provider defaults changed across installation');
    foreach ($installed['channeldefaults'] as $name => $value) {
        $reinstalled = $after['channeldefaults'][$name];
        if (str_starts_with($name, 'message_provider_' . COMPONENT . '_') && str_ends_with($name, '_enabled')) {
            // Moodle проверяет наличие канала в списке и не учитывает порядок каналов.
            $value = explode(',', $value);
            $reinstalled = explode(',', $reinstalled);
            sort($value, SORT_STRING);
            sort($reinstalled, SORT_STRING);
        }
        expect($value === $reinstalled, "Provider default changed for $name");
    }
    expect($installed['external'] !== $after['external'], 'Web service registry row was reused');
    foreach ([$purged, $removed, $cron, $after] as $state) {
        verify_controls($before, $state);
    }
    expect($smoke['jobid'] > 0 && $smoke['notificationid'] > 0 && $smoke['attemptid'] > 0,
        'Reinstall smoke has no import, notification or submission');
    foreach ([
        'uninstall', 'purge-caches', 'uninstalled-purged', 'cache-definitions-rescan', 'uninstalled',
        'maintenance-after-uninstall', 'cron', 'reinstall', 'reinstalled', 'smoke', 'smoke-notices',
    ] as $phase) {
        $log = file_get_contents($phase . '.log');
        expect(!preg_match('/Exception encountered in event observer|Error reading from database|PHP (Fatal error|Warning):|(?:Adhoc|Scheduled) task failed:/i', $log),
            "Unexpected runtime failure logged in $phase.log");
    }
}

/** Проверяет импорт и читаемую публикацию после повторной установки. */
function smoke(array $ids, string $path): array {
    global $DB;

    $course = $DB->get_record('course', ['id' => $ids['courseids'][0]], '*', MUST_EXIST);
    $jobid = publish_package($path, $course);
    $userid = $ids['userids'][1];
    $attemptid = submit_imported_work($course, $userid);
    return compact('jobid', 'attemptid');
}

/** Проверяет доставку конкретного уведомления после отдельного штатного запуска задачи. */
function smoke_notification(array $state): array {
    global $DB;

    $delivery = $DB->get_record('smoothlingua_imp_notice', [
        'importid' => $state['jobid'], 'eventkind' => 'complete', 'status' => 'handedoff',
    ], '*', MUST_EXIST);
    $notificationid = (int) $delivery->notificationid;
    expect($DB->record_exists('notifications', [
        'id' => $notificationid, 'component' => COMPONENT, 'eventtype' => 'importnotification', 'useridto' => get_admin()->id,
    ]), 'Completed import did not produce a Core notification');
    return $state + compact('notificationid');
}

/** Открывает опубликованный урок обычным учащимся и выполняет одну настоящую сдачу. */
function submit_imported_work(stdClass $course, int $userid): int {
    global $DB;

    $task = $DB->get_record_sql(
        "SELECT nc.id, nc.nodeid, nc.contentid, p.sourceid AS pageid, a.id AS instanceid
           FROM {smoothlingua_nodecontent} nc
           JOIN {smoothlingua_node} n ON n.id = nc.nodeid
           JOIN {smoothlingua_lesson} l ON l.id = n.lessonid AND l.currentcontentid = nc.contentid
           JOIN {smoothlingua} a ON a.lessonid = l.id
           JOIN {smoothlingua_page} p ON p.id = nc.pageid
          WHERE l.courseid = ? AND l.sourcekey = ? AND n.sourcekey = ? AND nc.nodetype = ?",
        [$course->id, identity::lesson_key('8BVH'), hash('sha256', '8bvh-n026'), 'task'],
        MUST_EXIST,
    );
    $questions = $DB->get_fieldset_sql(
        "SELECT n.sourceid
           FROM {smoothlingua_node} n
           JOIN {smoothlingua_nodecontent} nc ON nc.nodeid = n.id
          WHERE nc.parentid = ? AND nc.nodetype = ?
       ORDER BY nc.sortindex",
        [$task->id, 'question'],
    );
    expect(count($questions) === 4, 'Unexpected question geometry in Test unit.zip');
    $cmid = get_coursemodule_from_instance('smoothlingua', $task->instanceid, $course->id, false, MUST_EXIST)->id;
    \core\session\manager::set_user(\core_user::get_user($userid, '*', MUST_EXIST));
    [, $cm] = get_course_and_cm_from_cmid($cmid, 'smoothlingua');
    $sourceid = text_storage::decode($task->pageid);
    $read = reader::read_page((int) $cmid, $sourceid);
    expect(!empty($read['nodes']), 'Published page could not be read');
    $view = page_view::prepare($cm, $cm->context, $userid, page_view::parse_request(['pageid' => $sourceid]), openview: true);
    expect(is_string($view['viewnonce']), 'Learner cannot open the published page');
    $files = get_file_storage()->get_area_files($cm->context->id, COMPONENT, 'lessonasset', false, 'id', false);
    expect(count($files) > 0 && strlen(file_hash(reset($files))) === 64, 'Published activity has no readable media');
    $input = array_map(static fn(string $question): array => [
        'nodeid' => text_storage::decode($question),
        'values' => [['inputindex' => 1, 'textvalue' => 'Lifecycle answer']],
    ], $questions);
    $result = submission::execute(snapshot::read($cm, $cm->context, $userid, true), [
        'operation' => 'submit', 'page' => $view['page']['locator'], 'contentid' => (int) $task->contentid,
        'ownerid' => (int) $task->nodeid, 'managedchoices' => [], 'freechoices' => [], 'viewnonce' => $view['viewnonce'],
        'workversion' => 0, 'requestid' => bin2hex(random_bytes(16)), 'input' => $input,
    ]);
    expect($result['state'] === 'accepted', 'Published question did not accept a submission: ' . json_encode($result));
    $attemptid = (int) $result['attemptid'];
    expect($DB->record_exists('smoothlingua_attempt', ['id' => $attemptid, 'userid' => $userid, 'nodeid' => $task->nodeid]),
        'Submission did not persist against the new lesson');
    expect($DB->count_records('smoothlingua_response', ['attemptid' => $attemptid]) === 4,
        'The accepted result lost one or more answers');
    \core\session\manager::set_user(get_admin());
    return $attemptid;
}

/** Сохраняет реальный пользовательский MBZ через File API как независимый контроль. */
function retain_user_backup(array $ids): array {
    $archives = glob(__DIR__ . '/backups/*.mbz');
    expect(count($archives) === 1, 'Core backup command did not create a user archive');
    $file = get_file_storage()->create_file_from_pathname([
        'contextid' => \core\context\user::instance($ids['userids'][1])->id,
        'component' => 'user', 'filearea' => 'backup', 'itemid' => 0,
        'filepath' => '/', 'filename' => basename($archives[0]), 'userid' => $ids['userids'][1],
    ], $archives[0]);
    $ids['files'][$file->get_id()] = file_hash($file);
    write_snapshot('ids', $ids);
    return $ids;
}

/** Сохраняет машинно проверяемые снимки вне установки. */
function write_snapshot(string $phase, array $state): void {
    file_put_contents($phase . '.json', json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
}

\core\session\manager::set_user(get_admin());
$phase = $argv[1] ?? '';
if ($phase === 'installed') {
    $state = snapshot([]);
    write_snapshot($phase, $state);
    verify_fresh($state);
} else if ($phase === 'seed') {
    seed($argv[2]);
} else if ($phase === 'cache-definitions-rescan') {
    $pluginpath = $CFG->dirroot . '/mod/smoothlingua';
    expect(!file_exists($pluginpath) && !is_link($pluginpath) && get_config(COMPONENT, 'version') === false,
        'Remove SmoothLingua code and complete Core uninstall before rescanning cache definitions');
    \core_cache\helper::update_definitions();
    echo "Rescanned Moodle cache definitions after component removal\n";
} else if ($phase === 'verify') {
    verify();
    echo "Lifecycle passed\n";
} else {
    $ids = json_decode(file_get_contents('ids.json'), true, flags: JSON_THROW_ON_ERROR);
    if ($phase === 'delete') {
        $ids = retain_user_backup($ids);
        write_snapshot('before-delete', snapshot($ids));
        $ids = delete_owned_data($ids);
        write_snapshot('ids', $ids);
        write_snapshot('after-delete', snapshot($ids));
        // Создаём отметку перед следующим снимком, чтобы 90-секундный TTL не истёк во время backup.
        expect(cache::make(COMPONENT, 'speakingpresence')->set(CACHE_KEY, 'present'), 'Cannot seed speaking cache');
    } else if ($phase === 'uninstalled-purged') {
        $state = snapshot($ids);
        write_snapshot($phase, $state);
        expect(!$state['cacheregistration'] || $state['cachevalue'] === false,
            'The pre-uninstall speaking presence value survived the Core cache purge');
    } else if ($phase === 'smoke') {
        write_snapshot('smoke-published', smoke($ids, $argv[2]));
    } else if ($phase === 'smoke-delivery') {
        $published = json_decode(file_get_contents('smoke-published.json'), true, flags: JSON_THROW_ON_ERROR);
        write_snapshot('smoke', smoke_notification($published));
    } else {
        expect(in_array($phase, ['before', 'uninstalled', 'after-cron', 'reinstalled'], true), 'Unknown phase');
        $state = snapshot($ids);
        write_snapshot($phase, $state);
        match ($phase) {
            'before' => verify_seed($state),
            'uninstalled', 'after-cron' => verify_removed($state),
            'reinstalled' => verify_fresh($state),
        };
    }
}
