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

/**
 * Просмотр опубликованных страниц урока SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\moodle_exception;
use core_block\output\block_contents;
use core_filters\filter_manager;
use mod_smoothlingua\event\course_module_viewed;
use mod_smoothlingua\event\lesson_read_failed;
use mod_smoothlingua\local\player\page_view;
use mod_smoothlingua\local\player\preferences;
use mod_smoothlingua\local\player\work;
use mod_smoothlingua\local\preference\profile;
use mod_smoothlingua\output\lesson;
use mod_smoothlingua\output\lesson_header;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    throw new moodle_exception('invalidrequest');
}

// Преобразование PARAM_INT не должно скрывать неверное значение или переполнение.
$rawcmid = $_GET['id'] ?? null;
if ($rawcmid !== null && (!is_string($rawcmid) || preg_match('/\A[1-9][0-9]*\z/', $rawcmid) !== 1)) {
    throw new moodle_exception('invalidcoursemodule');
}
$cmid = required_param('id', PARAM_INT);
if ($cmid <= 0 || (string) $cmid !== $rawcmid) {
    throw new moodle_exception('invalidcoursemodule');
}

[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'smoothlingua');
require_login($course, false, $cm);
$context = context_module::instance($cmid);
require_capability('mod/smoothlingua:view', $context);

$viewurl = new moodle_url('/mod/smoothlingua/view.php', ['id' => $cmid]);
$courseurl = course_get_url($course) ?? new moodle_url('/course/view.php', ['id' => $course->id]);
$instance = $DB->get_record('smoothlingua', ['id' => $cm->instance, 'course' => $course->id], '*', MUST_EXIST);

try {
    $route = page_view::parse_request($_GET);
    // Проверяем курсор до создания интерактивного просмотра в сеансе.
    $rawbefore = $_GET['historybefore'] ?? null;
    if ($rawbefore !== null && (!is_string($rawbefore) || (string) (int) $rawbefore !== $rawbefore || (int) $rawbefore <= 0)) {
        throw new moodle_exception('invalidrequest');
    }
    $before = $rawbefore === null ? null : (int) $rawbefore;
    $prepared = page_view::prepare($cm, $context, (int) $USER->id, $route, openview: true);
} catch (moodle_exception $exception) {
    $diagnosis = $exception->module === 'mod_smoothlingua' ? match ($exception->errorcode) {
        'lessonpageinvalid' => ['denied', 'invalidcontent'],
        'lessonpagenotfound', 'lessonvariantunavailable', 'assignmentstale' => ['denied', 'notavailable'],
        'lessonunpublished' => ['denied', 'unpublished'],
        'lessonchanged' => ['operationfailure', 'changed'],
        'invalidcontentlink' => ['contentreadfailure', 'invalidcontent'],
        default => null,
    } : null;
    if ($diagnosis === null) {
        throw $exception;
    }

    [$category, $reason] = $diagnosis;
    lesson_read_failed::create([
        'context' => $context,
        'other' => [
            'action' => 'page',
            'category' => $category,
            'reason' => $reason,
            'mode' => has_capability('mod/smoothlingua:viewallvariants', $context) ? 'staff' : 'learner',
        ],
    ])->trigger();
    if ($exception->link === '') {
        $fallbackurl = match ($exception->errorcode) {
            'lessonunpublished', 'invalidcontentlink' => $courseurl,
            default => $viewurl,
        };
        $exception->link = $fallbackurl->out(false);
    }
    throw $exception;
}

$userid = (int) $USER->id;
$editable = !isguestuser($userid);
$preferences = $editable ? preferences::effective((int) $prepared['metadata']['lessonid'], $userid) : [
    'hidecompleted' => false,
    'autoexpand' => false,
    'expandmedia' => false,
    'subtitles' => false,
];
$preferences['editable'] = $editable;
$preferences['navigation'] = $editable ? profile::get_player($userid)['navigation'] : 'contents';
$page = $prepared['page'];
$urlparams = [];
if ($page !== null) {
    $urlparams['page'] = $page['locator'];
    if ($page['selectedchoices'] !== []) {
        $urlparams['variant'] = page_view::encode_choices($page['selectedchoices']);
    }
    if (($page['assignmentchoices'] ?? []) !== []) {
        $urlparams['assignment'] = page_view::encode_choices($page['assignmentchoices']);
    }
}
if ($before !== null) {
    $urlparams['historybefore'] = $before;
}

$PAGE->set_url($viewurl, $urlparams);
$PAGE->set_pagelayout('standard');
$PAGE->set_show_navigation_footer(false);
$PAGE->set_cacheable(false);
$PAGE->set_activity_record($instance);
$PAGE->set_title($instance->name);
$PAGE->set_heading(lesson::literal(lesson::lesson_title($prepared['metadata'])), false, false);
$PAGE->activityheader->set_title('');

// Требования нужны и тогда, когда первый разрешённый лист не содержит медиа.
core_media_manager::instance($PAGE);
filter_manager::instance()->setup_page_for_filters($PAGE, $context);
$output = $PAGE->get_renderer('core');
$templatecontext = lesson::export($output, $cmid, $courseurl, $prepared, $preferences);

$history = isguestuser() ? [] : work::list_history($cm, (int) $USER->id, $before, 21);
$templatecontext['hasacceptedhistory'] = $history !== [];
$templatecontext['acceptedhistory'] = [];
$lastid = null;
foreach (array_slice($history, 0, 20) as $item) {
    $lastid = $item['attemptid'];
    $parts = [$item['label'] ?: get_string('acceptedwork', 'mod_smoothlingua')];
    if ($item['context'] !== []) {
        $parts[] = $item['context']['groupname'];
        $parts[] = get_string('assignmenthistorypass', 'mod_smoothlingua', $item['context']['passno']);
    }
    $templatecontext['acceptedhistory'][] = [
        'label' => implode(' · ', $parts),
        'date' => userdate($item['timesubmitted']),
        'url' => (new moodle_url('/mod/smoothlingua/workhistory.php', ['id' => $cmid, 'attemptid' => $lastid]))->out(false),
    ];
}
if (count($history) > 20) {
    $templatecontext['olderhistoryurl'] = (new moodle_url($viewurl, ['historybefore' => $lastid] + $urlparams))
        ->out(false);
}

$region = $PAGE->blocks->get_default_region();
if (is_string($region) && $region !== '' && $PAGE->blocks->is_known_region($region)) {
    $blocks = [
        ['lessonstatistics', 'statistics', 'lesson_statistics', $templatecontext['statistics']],
        ['lessonsettings', 'settings', 'lesson_settings', $templatecontext['settings']],
    ];
    if ($preferences['navigation'] === 'contents') {
        array_unshift($blocks, ['playernavigationcontents', 'toc', 'lesson_navigation', $templatecontext['navigation']]);
    }
    foreach ($blocks as [$title, $class, $template, $data]) {
        $block = new block_contents();
        $block->title = get_string($title, 'mod_smoothlingua');
        $block->add_class('block_smoothlingua_' . $class);
        $block->content = $output->render_from_template('mod_smoothlingua/' . $template, $data);
        $PAGE->blocks->add_fake_block($block, $region);
    }
}
$PAGE->requires->skip_link_to($templatecontext['headingid'], get_string('skiplessoncontent', 'mod_smoothlingua'));
$PAGE->requires->js_call_amd('mod_smoothlingua/lesson', 'init', [$templatecontext['rootid']]);

foreach ($prepared['failures'] as $failure) {
    lesson_read_failed::create(['context' => $context, 'other' => $failure])->trigger();
}
$event = course_module_viewed::create(['context' => $context, 'objectid' => (int) $instance->id]);
$event->add_record_snapshot('smoothlingua', $instance);
$event->trigger();

if ($page !== null && !isguestuser() && !has_capability('mod/smoothlingua:viewallvariants', $context)) {
    (new completion_info($course))->set_module_viewed($cm);
}

$headerhtml = $output->header();
$heading = lesson_header::apply(
    $headerhtml,
    $output->context_header(),
    $templatecontext['lessontitlehtml'],
    $templatecontext['lessonheadingid'],
);
$templatecontext['showlessonheading'] = $heading['showlessonheading'];
$templatecontext['corelessonheading'] = $heading['corelessonheading'];

echo $heading['headerhtml'];
echo $output->render_from_template('mod_smoothlingua/lesson', $templatecontext);
echo $output->footer();
