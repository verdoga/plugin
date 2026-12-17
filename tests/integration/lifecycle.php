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
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\import\submissions;
use mod_smoothlingua\local\import\workspace_path;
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

const COMPONENT = 'mod_smoothlingua';
const PREFERENCES = ['smoothlingua_hidecompleted', 'smoothlingua_autoexpand'];
const CONTROLPREF = 'smoothlingua_hidecompleted_extra';
const SCHEDULED = [
    'dispatch_meeting_notices', 'purge_import_logs', 'recover_imports', 'sweep_assignments', 'sweep_meetings', 'sweep_reviews',
];
const FILEAREAS = ['attemptasset', 'importasset', 'importzip', 'intro', 'lessonasset', 'restorehold'];

/** Останавливает тест при отклонении от проверяемого состояния. */
function expect(bool $condition, string $description): void {
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

/** Создаёт размещение Moodle и опубликованную ревизию с материалом. */
function lesson(stdClass $course, string $name): stdClass {
    global $CFG, $DB;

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
    $activity->nodeid = $DB->insert_record('smoothlingua_node', [
        'lessonid' => $activity->lessonid, 'sourceid' => 'exercise', 'sourcekey' => hash('sha256', 'exercise'),
    ]);
    $placementid = $DB->insert_record('smoothlingua_nodecontent', [
        'contentid' => $contentid, 'pageid' => $pageid, 'nodeid' => $activity->nodeid, 'sortindex' => 0,
        'nodetype' => 'multifill', 'checkable' => 1,
    ]);
    $dataid = $DB->insert_record('smoothlingua_data', [
        'nodecontentid' => $placementid, 'sortindex' => 0, 'datatype' => 'media', 'hint' => '', 'datarole' => 'body',
    ]);
    $DB->insert_record('smoothlingua_answerkey', [
        'dataid' => $dataid, 'sortindex' => 0, 'answertext' => 'chosen',
    ]);
    $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $activity->lessonid]);
    $bytes = file_get_contents($CFG->dirroot . '/mod/smoothlingua/tests/fixtures/assets/material.png');
    $assetid = $DB->insert_record('smoothlingua_asset', [
        'dataid' => $dataid, 'sourcefilename' => 'shared.png', 'filename' => 'shared.png',
        'mimetype' => 'image/png', 'filesize' => strlen($bytes), 'contenthash' => sha1($bytes),
    ]);
    $activity->file = get_file_storage()->create_file_from_string([
        'contextid' => $activity->contextid, 'component' => COMPONENT, 'filearea' => 'lessonasset',
        'itemid' => $assetid, 'filepath' => '/', 'filename' => 'shared.png', 'mimetype' => 'image/png',
    ], $bytes);
    return $activity;
}

/** Наполняет отдельные таблицы попытки, снимка, ручной проверки и голосового сообщения. */
function history(stdClass $course, stdClass $activity, int $userid): void {
    global $DB;

    $now = time();
    $attemptid = $DB->insert_record('smoothlingua_attempt', [
        'nodeid' => $activity->nodeid, 'userid' => $userid, 'attemptno' => 1, 'iscomplete' => 1,
        'timecreated' => $now, 'timemodified' => $now, 'timesubmitted' => $now, 'reviewsnapshot' => 'synthetic',
    ]);
    $responseid = $DB->insert_record('smoothlingua_response', [
        'nodeid' => $activity->nodeid, 'attemptid' => $attemptid, 'inputkind' => 'multifill',
        'correctunits' => 1, 'totalunits' => 1, 'timecreated' => $now, 'timemodified' => $now, 'timechecked' => $now,
    ]);
    $DB->insert_record('smoothlingua_responsevalue', [
        'responseid' => $responseid, 'sortindex' => 0, 'inputindex' => 1, 'textvalue' => 'chosen', 'iscorrect' => 1,
    ]);
    $DB->insert_record('smoothlingua_attemptpart', ['attemptid' => $attemptid, 'partno' => 1, 'payload' => 'snapshot']);
    $workid = $DB->insert_record('smoothlingua_reviewwork', [
        'courseid' => $course->id, 'cmid' => $activity->cmid, 'nodeid' => $activity->nodeid, 'sourcekind' => 'attempt',
        'sourcekey' => hash('sha256', (string) $attemptid), 'scopekey' => hash('sha256', (string) $activity->cmid),
        'reviewepoch' => 1, 'state' => 'open', 'peerstate' => 'pending', 'teacherstate' => 'pending',
        'timecreated' => $now, 'timemodified' => $now,
    ]);
    $DB->insert_record('smoothlingua_reviewattempt', ['workid' => $workid, 'attemptid' => $attemptid, 'requiresreview' => 1]);
    $chatid = $DB->insert_record('smoothlingua_spchat', [
        'nodeid' => $activity->nodeid, 'ownertype' => 'individual', 'ownerid' => $userid, 'timecreated' => $now,
    ]);
    $messageid = $DB->insert_record('smoothlingua_spmsg', [
        'chatid' => $chatid, 'userid' => $userid, 'authornick' => 'Lifecycle', 'kind' => 'voice',
        'operationkey' => 'test', 'timecreated' => $now,
    ]);
    $voice = "binary\0fixture";
    $DB->insert_record('smoothlingua_spvoice', [
        'messageid' => $messageid, 'payload' => $voice, 'mimetype' => 'audio/webm', 'codec' => 'opus',
        'sizebytes' => strlen($voice), 'contenthash' => hash('sha256', $voice),
    ]);
    $DB->set_field('course_modules', 'completion', 1, ['id' => $activity->cmid]);
    $DB->insert_record('course_modules_completion', [
        'coursemoduleid' => $activity->cmid, 'userid' => $userid, 'completionstate' => 1, 'timemodified' => $now,
    ]);
    foreach (['intro' => 0, 'attemptasset' => $attemptid] as $area => $itemid) {
        get_file_storage()->create_file_from_storedfile([
            'contextid' => $activity->contextid, 'component' => COMPONENT, 'filearea' => $area, 'itemid' => $itemid,
        ], $activity->file);
    }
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
        'eventkey' => hash('sha256', 'lifecycle-meeting'), 'status' => 'pending', 'timecreated' => $now, 'timemodified' => $now,
    ]);
    return $control;
}

/** Принимает ZIP штатным сервисом и оставляет порцию в очереди. */
function import_package(string $path): array {
    global $USER;

    $contextid = \core\context\user::instance($USER->id)->id;
    $draftid = file_get_unused_draft_itemid();
    if ($path !== '') {
        $file = get_file_storage()->create_file_from_pathname([
            'contextid' => $contextid, 'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid,
            'filepath' => '/', 'filename' => 'lifecycle.zip', 'userid' => $USER->id,
        ], $path);
    } else {
        $file = get_file_packer('application/zip')->archive_to_storage(
            ['manifest.json' => ['{}']], $contextid, 'user', 'draft', $draftid, '/', 'lifecycle.zip', $USER->id, false,
        );
    }
    expect($file instanceof stored_file, 'Could not create draft');
    $jobid = submissions::accept((int) $USER->id, $draftid);
    expect($jobid > 0, 'Could not accept import');
    return [$jobid, $file->get_id()];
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

/** Готовит данные двух курсов и сохраняет идентификаторы независимых контрольных объектов. */
function seed(string $path): void {
    global $CFG, $DB, $USER;

    $userid = \core\user::create_user((object) [
        'username' => 'lifecycle', 'firstname' => 'Local', 'lastname' => 'Check',
        'email' => 'local@example.invalid', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id,
    ], false);
    $userids = [(int) $USER->id, $userid];
    foreach ($userids as $index => $id) {
        set_user_preferences(array_combine(PREFERENCES, [(string) $index, (string) (1 - $index)]) + [CONTROLPREF => 'keep'], $id);
    }
    $courseids = $cmids = $contextids = [];
    foreach ([1, 2] as $number) {
        $name = 'Lifecycle ' . $number;
        $course = create_course((object) ['category' => 1, 'fullname' => $name, 'shortname' => $name, 'enablecompletion' => 1]);
        $activity = lesson($course, $name);
        $courseids[] = (int) $course->id;
        $cmids[] = (int) $activity->cmid;
        $contextids[] = (int) $activity->contextid;
        history($course, $activity, $userid);
    }
    $page = add_moduleinfo((object) [
        'course' => $course->id, 'module' => $DB->get_field('modules', 'id', ['name' => 'page'], MUST_EXIST),
        'modulename' => 'page', 'name' => 'Control', 'intro' => '', 'introformat' => FORMAT_HTML,
        'content' => 'Control', 'contentformat' => FORMAT_HTML, 'section' => 0, 'visible' => 1,
        'display' => RESOURCELIB_DISPLAY_OPEN, 'printintro' => 0, 'printlastmodified' => 0,
    ], $course);
    $fs = get_file_storage();
    $pagefile = $fs->create_file_from_storedfile([
        'contextid' => module::instance($page->coursemodule)->id, 'component' => 'mod_page', 'filearea' => 'content', 'itemid' => 0,
    ], $activity->file);
    expect($pagefile->get_contenthash() === $activity->file->get_contenthash(), 'Files do not share the physical content');
    $deleted = lesson($course, 'In recycle bin');
    set_config('coursebinenable', 1, 'tool_recyclebin');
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
    $taskid = manager::queue_adhoc_task(new \core\task\fix_file_timestamps_task());
    $records = [
        'course_modules' => $page->coursemodule, 'task_adhoc' => $taskid, 'event' => $eventid,
        'tool_recyclebin_course' => $recyclerecord->id, 'logstore_standard_log' => $logid,
    ];
    $files = [];
    foreach ([$pagefile, $recyclefile, $fs->get_file_by_id($draftid)] as $file) {
        $files[$file->get_id()] = $file->get_contenthash();
    }
    file_put_contents('ids.json', json_encode(compact('courseids', 'cmids', 'contextids', 'userids', 'records', 'files')));
    file_put_contents('course.txt', (string) $courseids[0]);
    // Независимый архив проверяет байты материалов. История в фикстуре заполнена только для проверки удаления.
    set_config('backup_general_users', '0', 'backup');
}

/** Снимает состояние Core и плагина новым процессом на каждой границе цикла. */
function snapshot(array $ids): array {
    global $CFG, $DB;

    $xml = simplexml_load_file($CFG->dirroot . '/mod/smoothlingua/db/install.xml');
    $names = array_map('strval', $xml->xpath('//TABLE/@NAME'));
    $tables = array_values(array_filter($DB->get_tables(false), static fn(string $name): bool =>
        $name === 'smoothlingua' || str_starts_with($name, 'smoothlingua_')));
    sort($tables);
    sort($names);
    $filled = [];
    foreach ($tables as $table) {
        $count = $DB->count_records($table);
        if ($count > 0) {
            $filled[$table] = $count;
        }
    }
    $out = [
        'tables' => count($tables), 'xml' => count($names), 'exacttables' => $tables === $names,
        'filled' => $filled, 'module' => $DB->count_records('modules', ['name' => 'smoothlingua']),
        'version' => get_config(COMPONENT, 'version'), 'offset' => get_config(COMPONENT, 'restoreholdreclaimoffset'),
        'config' => $DB->count_records('config_plugins', ['plugin' => COMPONENT]),
    ];
    foreach (['task_scheduled', 'task_adhoc', 'event', 'capabilities', 'message_providers', 'files'] as $table) {
        $out[$table] = $DB->count_records($table, ['component' => COMPONENT]);
    }
    $out['eventmodulename'] = $DB->count_records('event', ['modulename' => 'smoothlingua']);
    $out['taskclasses'] = array_values($DB->get_fieldset_select('task_scheduled', 'classname', 'component = ?', [COMPONENT]));
    sort($out['taskclasses']);
    $out['taskids'] = array_values($DB->get_fieldset_select('task_adhoc', 'id', 'component = ?', [COMPONENT]));
    $out['fileareas'] = array_values($DB->get_fieldset_sql(
        'SELECT DISTINCT filearea FROM {files} WHERE component = ?', [COMPONENT],
    ));
    sort($out['fileareas']);
    $idsets = [
        'course' => 'courseids', 'course_modules' => 'cmids', 'context' => 'contextids', 'course_modules_completion' => 'cmids',
    ];
    foreach ($idsets as $table => $key) {
        [$filter, $params] = $DB->get_in_or_equal($ids[$key]);
        $field = $table === 'course_modules_completion' ? 'coursemoduleid' : 'id';
        $out[$table] = $DB->count_records_select($table, "$field $filter", $params);
    }
    $out['sequence'] = 0;
    foreach ($DB->get_fieldset_select('course_sections', 'sequence', '') as $sequence) {
        $out['sequence'] += count(array_intersect($ids['cmids'], explode(',', (string) $sequence)));
    }
    $out['preferencerows'] = $DB->count_records_select('user_preferences', 'name IN (?, ?)', PREFERENCES);
    foreach ($ids['userids'] as $userid) {
        foreach ([...PREFERENCES, CONTROLPREF] as $name) {
            $out['preferences'][$userid][$name] = get_user_preferences($name, null, $userid);
        }
    }
    $out['spool'] = is_dir($CFG->dataroot . '/mod_smoothlingua/imports');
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
    return $out;
}

/** Перечитывает байты через File API, включая большие ZIP-файлы. */
function file_hash(stored_file $file): string {
    $handle = $file->get_content_file_handle();
    try {
        $hash = hash_init('sha1');
        hash_update_stream($hash, $handle);
        return hash_final($hash);
    } finally {
        fclose($handle);
    }
}

/** Сверяет записи и файлы в трёх снимках, включая отсутствие ошибок наблюдателей. */
function verify(): void {
    [$before, $removed, $after] = array_map(
        static fn(string $phase): array => json_decode(file_get_contents($phase . '.json'), true, flags: JSON_THROW_ON_ERROR),
        ['before', 'uninstalled', 'reinstalled'],
    );
    $classnames = array_map(static fn(string $name): string => '\\mod_smoothlingua\\task\\' . $name, SCHEDULED);
    expect(
        $before['tables'] === 45 && $before['exacttables'] && $before['taskclasses'] === $classnames,
        'Incomplete initial install',
    );
    foreach ([
        'smoothlingua_attempt', 'smoothlingua_attemptpart', 'smoothlingua_reviewwork', 'smoothlingua_reviewattempt',
        'smoothlingua_asset', 'smoothlingua_spvoice', 'smoothlingua_meetcal', 'smoothlingua_meetnotice',
        'smoothlingua_import', 'smoothlingua_imp_piece',
    ] as $table) {
        expect(isset($before['filled'][$table]), "Missing seed data in $table");
    }
    expect($before['fileareas'] === FILEAREAS && $before['files'] > count(FILEAREAS) && $before['event'] === 1
        && $before['spool'] && $before['task_adhoc'] > 0 && $before['preferencerows'] === 4
        && $before['offset'] === '64', 'Incomplete lifecycle seed');
    expect($before['course_modules'] === 2 && $before['context'] === 2 && $before['sequence'] === 2
        && $before['course_modules_completion'] === 2, 'Missing initial Moodle records');
    expect(array_values($before['preferences']) === [
        array_combine([...PREFERENCES, CONTROLPREF], ['0', '1', 'keep']),
        array_combine([...PREFERENCES, CONTROLPREF], ['1', '0', 'keep']),
    ], 'Missing initial preferences');
    expect($before['module'] === 1 && $before['message_providers'] === 2 && $before['capabilities'] === 11
        && isset($before['backups']) && count($before['backups']) === 1, 'Missing initial registrations or backup');
    foreach (['tables', 'module', 'config', 'task_adhoc', 'task_scheduled', 'event', 'eventmodulename', 'files',
            'message_providers', 'capabilities'] as $field) {
        expect($removed[$field] === 0, "Component data survived uninstallation: $field");
    }
    expect($removed['version'] === false && $removed['offset'] === false && !$removed['spool'], 'Component settings survived');
    expect($after['tables'] === 45 && $after['exacttables'] && $after['filled'] === []
        && $after['module'] === 1 && $after['taskclasses'] === $classnames && $after['version'] === $before['version']
        && $after['message_providers'] === 2 && $after['capabilities'] === 11 && $after['offset'] === false
        && !$after['spool'] && $after['files'] === 0 && $after['event'] === 0 && $after['eventmodulename'] === 0,
        'Reinstall did not produce a fresh component');
    expect(array_intersect($before['taskids'], $after['taskids']) === [], 'Old task survived reinstall');
    foreach ([$removed, $after] as $state) {
        expect($state['course_modules'] === 0 && $state['context'] === 0 && $state['sequence'] === 0, 'Old activity survived');
        expect($state['course'] === 2 && $state['sibling'] === 'keep' && $state['backups'] === $before['backups']
            && !in_array(false, $state['controls'], true), 'Independent Moodle state was lost');
        expect($state['course_modules_completion'] === $before['course_modules_completion'], 'Core completion state changed');
    }
    $uninstall = file_get_contents('uninstall.log');
    $postgres = file_get_contents('postgres.log');
    $observererrors = preg_match('/Exception encountered in event observer|Error reading from database/i', $uninstall)
        || preg_match('/relation "lc_smoothlingua_(meet|reviewwork)" does not exist/', $postgres);
    if ($removed['preferencerows'] !== 0 || $after['preferencerows'] !== 0 || $observererrors) {
        throw new RuntimeException(sprintf(
            'Regression detected (preference rows after uninstall/reinstall: %d/%d, uninstall observer errors: %s)',
            $removed['preferencerows'], $after['preferencerows'], $observererrors ? 'yes' : 'no',
        ));
    }
    $defaults = [PREFERENCES[0] => null, PREFERENCES[1] => null, CONTROLPREF => 'keep'];
    foreach ([$removed, $after] as $state) {
        foreach ($state['preferences'] as $preferences) {
            expect($preferences === $defaults, 'Unexpected values in Preference API');
        }
    }
}

/** Проверяет байты урока и приём нового ZIP после чистой установки. */
function smoke(array $ids, string $path): void {
    global $DB;

    $course = $DB->get_record('course', ['id' => $ids['courseids'][0]], '*', MUST_EXIST);
    $activity = lesson($course, 'After reinstall');
    expect(file_hash($activity->file) === $activity->file->get_contenthash(), 'New activity file could not be validated');
    import_package($path);
}

\core\session\manager::set_user(get_admin());
$phase = $argv[1] ?? '';
if ($phase === 'seed') {
    seed($argv[2] ?? '');
} else if ($phase === 'verify') {
    verify();
    echo "Lifecycle passed\n";
} else {
    $ids = json_decode(file_get_contents('ids.json'), true, flags: JSON_THROW_ON_ERROR);
    if ($phase === 'smoke') {
        smoke($ids, $argv[2] ?? '');
    } else {
        expect(in_array($phase, ['before', 'uninstalled', 'reinstalled'], true), 'Unknown phase');
        $state = snapshot($ids);
        file_put_contents($phase . '.json', json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
    }
}
