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
 * Текущие позиции ручной проверки для выбранной стадии курса.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\context\course as course_context;
use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use core\output\html_writer;
use core\output\notification;
use core\output\tabobject;
use core\output\url_select;
use core\url as moodle_url;
use core_table\output\html_table;
use mod_smoothlingua\local\review\queue;

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

const SMOOTHLINGUA_REVIEW_PERPAGE = 25;

$component = 'mod_smoothlingua';
$courseid = smoothlingua_review_route_number($_GET['id'] ?? null);
$stage = $_GET['stage'] ?? null;
$cmid = smoothlingua_review_route_number($_GET['cmid'] ?? null);
$page = smoothlingua_review_route_number($_GET['page'] ?? '0', 0, intdiv(PHP_INT_MAX, SMOOTHLINGUA_REVIEW_PERPAGE));
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || $courseid === null || !in_array($stage, ['peer', 'teacher'], true)
        || $page === null || ($cmid === null && array_key_exists('cmid', $_GET))) {
    throw new invalid_parameter_exception();
}

$course = get_course($courseid);
require_login($course, false);
$userid = (int) $USER->id;
$scope = smoothlingua_review_queue_scope($course, $userid, $stage);
if (!$scope['allowed'] || ($cmid !== null && !isset($scope['modules'][$cmid]))) {
    throw new moodle_exception('reviewworkunavailable', $component);
}
smoothlingua_review_private_page();

$flash = $SESSION->smoothlingua_review_notice ?? null;
if (($flash['scope'] ?? null) === [$userid, $courseid, $stage, $cmid, $page]) {
    unset($SESSION->smoothlingua_review_notice);
} else {
    $flash = null;
}
$listing = queue::for_reviewer(
    $courseid,
    $userid,
    $stage,
    $cmid,
    $page * SMOOTHLINGUA_REVIEW_PERPAGE,
    SMOOTHLINGUA_REVIEW_PERPAGE,
    $flash['after'] ?? null,
);
$page = $listing['page'];

$home = new moodle_url('/mod/smoothlingua/reviewqueue.php', ['id' => $courseid, 'stage' => $stage]);
$listurl = $cmid === null ? $home : new moodle_url($home, ['cmid' => $cmid]);
$url = $page === 0 ? $listurl : new moodle_url($listurl, ['page' => $page]);
$heading = get_string('review' . $stage . 'queue', $component);
$context = course_context::instance($courseid);
$PAGE->set_url($url);
$PAGE->set_pagelayout('incourse');
$PAGE->set_secondary_active_tab('smoothlingua_' . $stage . '_review');
$PAGE->set_title($heading);
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
$PAGE->navbar->add($heading);
if ($flash !== null && $listing['rows'] === []) {
    $PAGE->set_focuscontrol('smoothlingua-review-empty');
} else if ($listing['focusid'] !== null) {
    $PAGE->set_focuscontrol('smoothlingua-review-position-' . $listing['focusid']);
}

echo $OUTPUT->header();
echo $OUTPUT->heading($heading);
$other = $stage === 'peer' ? 'teacher' : 'peer';
$links = smoothlingua_review_course_links($course, $userid);
if (isset($links['smoothlingua_' . $other . '_review'])) {
    $tabs = [];
    foreach (['peer', 'teacher'] as $kind) {
        $link = $links['smoothlingua_' . $kind . '_review'];
        $tabs[] = new tabobject($kind, $link['url'], $link['label']);
    }
    echo $OUTPUT->tabtree($tabs, $stage);
}
if (isset($links['smoothlingua_review_settings'])) {
    $settings = $links['smoothlingua_review_settings'];
    echo html_writer::tag('p', html_writer::link($settings['url'], $settings['label']));
}
if (has_capability('mod/smoothlingua:managepeerassignments', $context)) {
    $pairs = new moodle_url('/mod/smoothlingua/peerassignments.php', ['id' => $courseid]);
    echo html_writer::tag('p', html_writer::link($pairs, get_string('peerassignments', $component)));
}

if ($flash !== null) {
    $status = $flash['outcome'];
    $key = $status === 'denied' ? 'reviewworkunavailable' : 'reviewconfirm' . $status;
    $type = in_array($status, ['accepted', 'replayed'], true) ? notification::NOTIFY_SUCCESS : notification::NOTIFY_WARNING;
    echo $OUTPUT->notification(get_string($key, $component), $type, false);
}
if ($scope['modules'] !== []) {
    $options = [$home->out(false) => get_string('reviewalllessons', $component)];
    foreach ($scope['modules'] as $cm) {
        $option = new moodle_url($home, ['cmid' => $cm->id]);
        $options[$option->out(false)] = format_string($cm->name, true, ['context' => $cm->context]);
    }
    $filter = new url_select($options, $listurl->out(false), [], null, get_string('go'));
    $filter->set_label(get_string('activity'));
    echo $OUTPUT->render($filter);
}

if ($listing['rows'] === []) {
    echo html_writer::tag('p', get_string('reviewqueueempty', $component), ['id' => 'smoothlingua-review-empty', 'tabindex' => '-1']);
} else {
    echo smoothlingua_review_queue_table($listing['rows'], $stage, $cmid, $page);
    echo $OUTPUT->paging_bar($listing['total'], $page, SMOOTHLINGUA_REVIEW_PERPAGE, $listurl);
}
echo $OUTPUT->footer();

/**
 * Выводит только разрешённые строки страницы в порядке владельца очереди.
 *
 * @param list<array> $rows Строки ReviewerRow.
 * @param string $stage Стадия peer или teacher.
 * @param int|null $cmid Выбранный фильтр урока.
 * @param int $page Текущая страница очереди.
 * @return string HTML таблицы Moodle.
 */
function smoothlingua_review_queue_table(array $rows, string $stage, ?int $cmid, int $page): string {
    $component = 'mod_smoothlingua';
    $table = new html_table();
    $table->head = [
        get_string('reviewdetail', $component),
        get_string('activity'),
        get_string('reviewsource', $component),
        get_string('reviewqueuetime', $component),
    ];
    foreach ($rows as $row) {
        $params = ['cmid' => $row['cmid'], 'reviewid' => $row['reviewid'], 'stage' => $stage];
        if ($cmid !== null) {
            $params['returncmid'] = $cmid;
        }
        if ($page > 0) {
            $params['returnpage'] = $page;
        }
        $url = new moodle_url('/mod/smoothlingua/review.php', $params);
        $table->data[] = [
            html_writer::link($url, s(get_string('reviewopenwork', $component, $row['title'])), [
                'id' => 'smoothlingua-review-position-' . $row['positionid'],
            ]),
            s($row['lesson']),
            get_string('reviewsource' . $row['sourcekind'], $component),
            s(userdate($row['timequeued'])),
        ];
    }
    return html_writer::table($table);
}
