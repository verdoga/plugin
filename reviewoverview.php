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
 * Административный обзор состояний ручной проверки и причин маршрутизации.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\context\course as course_context;
use core\context\system as system_context;
use core\exception\invalid_parameter_exception;
use core\output\html_writer;
use core\output\url_select;
use core\url as moodle_url;
use core_table\output\html_table;
use mod_smoothlingua\local\review\queue;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

const SMOOTHLINGUA_REVIEW_OVERVIEW_PERPAGE = 25;

$component = 'mod_smoothlingua';
$capability = 'mod/smoothlingua:viewreviewoverview';
$states = ['open', 'blocked', 'reviewed', 'closed', 'superseded'];
$courseid = smoothlingua_review_route_number($_GET['courseid'] ?? null);
$state = $_GET['state'] ?? null;
$page = smoothlingua_review_route_number($_GET['page'] ?? '0', 0, intdiv(PHP_INT_MAX, SMOOTHLINGUA_REVIEW_OVERVIEW_PERPAGE));
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || $page === null
        || ($courseid === null && array_key_exists('courseid', $_GET))
        || ($state !== null && !in_array($state, $states, true))) {
    throw new invalid_parameter_exception();
}
$filters = array_filter(['courseid' => $courseid, 'state' => $state]);
admin_externalpage_setup('modsmoothlinguareviewoverview', '', $filters + array_filter(['page' => $page]));
$context = system_context::instance();
require_capability('moodle/site:config', $context);
require_capability($capability, $context);
smoothlingua_review_private_page();

$userid = (int) $USER->id;
$courses = smoothlingua_review_overview_courses($userid, $capability);
if ($courseid !== null && !isset($courses[$courseid])) {
    throw new invalid_parameter_exception();
}

$listing = queue::overview(
    $userid,
    $courseid,
    $state,
    $page * SMOOTHLINGUA_REVIEW_OVERVIEW_PERPAGE,
    SMOOTHLINGUA_REVIEW_OVERVIEW_PERPAGE,
);
$home = new moodle_url('/mod/smoothlingua/reviewoverview.php');
$url = new moodle_url($home, $filters);
$PAGE->set_url(new moodle_url($url, array_filter(['page' => $listing['page']])));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('reviewoverview', $component));
smoothlingua_review_overview_filters($home, $url, $courses, $states);
if ($listing['rows'] === []) {
    echo html_writer::tag('p', get_string('reviewoverviewempty', $component));
} else {
    echo smoothlingua_review_overview_table($listing['rows'], $courses);
    echo $OUTPUT->paging_bar($listing['total'], $listing['page'], SMOOTHLINGUA_REVIEW_OVERVIEW_PERPAGE, $url);
}
echo $OUTPUT->footer();

/**
 * Читает названия только доступных административному пользователю курсов.
 *
 * @param int $userid Пользователь текущей сессии.
 * @param string $capability Право административного обзора.
 * @return array<int,string> Названия доступных курсов для выбора и таблицы.
 */
function smoothlingua_review_overview_courses(int $userid, string $capability): array {
    global $DB;

    $courses = [];
    $records = $DB->get_recordset_select(
        'course',
        'id <> :siteid AND (deletioninprogress IS NULL OR deletioninprogress = 0)',
        ['siteid' => SITEID],
        'fullname ASC, id ASC',
    );
    try {
        foreach ($records as $course) {
            if (can_access_course($course, $userid, $capability, true)) {
                $context = course_context::instance($course->id);
                $courses[(int) $course->id] = format_string($course->fullname, true, ['context' => $context]);
            }
        }
    } finally {
        $records->close();
    }
    return $courses;
}

/**
 * Выводит независимые фильтры курса и общего состояния.
 *
 * @param moodle_url $home Адрес обзора без фильтров.
 * @param moodle_url $url Адрес выбранного сочетания фильтров.
 * @param array<int,string> $courses Разрешённые курсы.
 * @param list<string> $states Допустимые состояния.
 */
function smoothlingua_review_overview_filters(
    moodle_url $home,
    moodle_url $url,
    array $courses,
    array $states,
): void {
    global $OUTPUT;

    $component = 'mod_smoothlingua';
    $courseurl = new moodle_url($url);
    $courseurl->remove_params('courseid');
    $courseoptions = [$courseurl->out(false) => get_string('allcourses', 'search')];
    foreach ($courses as $id => $label) {
        $option = new moodle_url($home, ['courseid' => $id] + $courseurl->params());
        $courseoptions[$option->out(false)] = $label;
    }
    $coursefilter = new url_select($courseoptions, $url->out(false), [], null, get_string('go'));
    $coursefilter->set_label(get_string('course'));
    echo $OUTPUT->render($coursefilter);

    $stateurl = new moodle_url($url);
    $stateurl->remove_params('state');
    $stateoptions = [$stateurl->out(false) => get_string('reviewallstates', $component)];
    foreach ($states as $value) {
        $option = new moodle_url($stateurl, ['state' => $value]);
        $stateoptions[$option->out(false)] = get_string('reviewstate_' . $value, $component);
    }
    $statefilter = new url_select($stateoptions, $url->out(false), [], null, get_string('go'));
    $statefilter->set_label(get_string('reviewqueuestate', $component));
    echo $OUTPUT->render($statefilter);
}

/**
 * Выводит разрешённые сведения о маршруте без данных ответов или проверяющих.
 *
 * @param list<array> $rows Строки OverviewRow.
 * @param array<int,string> $courses Разрешённые названия курсов.
 * @return string HTML таблицы Moodle.
 */
function smoothlingua_review_overview_table(array $rows, array $courses): string {
    $component = 'mod_smoothlingua';
    $table = new html_table();
    $table->head = [
        get_string('course'),
        get_string('activity'),
        get_string('reviewdetail', $component),
        get_string('reviewsource', $component),
        get_string('reviewqueuestate', $component),
        get_string('reviewqueuereason', $component),
        get_string('reviewstage_peer', $component),
        get_string('reviewstage_teacher', $component),
    ];
    foreach ($rows as $row) {
        $status = get_string('reviewstate_' . $row['state'], $component);
        $table->data[] = [
            $courses[$row['courseid']] ?? '',
            s($row['lesson']),
            s($row['title']),
            get_string('reviewsource' . $row['sourcekind'], $component),
            $row['state'] === 'blocked' ? html_writer::tag('strong', $status) : $status,
            $row['reason'] === null ? '' : get_string('reviewreason_' . $row['reason'], $component),
            smoothlingua_review_overview_stage($row['peerstate'], $row['peerreason']),
            smoothlingua_review_overview_stage($row['teacherstate'], $row['teacherreason']),
        ];
    }
    return html_writer::table($table);
}

/**
 * Сопоставляет состояние стадии с её отдельной причиной, когда она есть.
 *
 * @param string $state Состояние стадии.
 * @param string|null $reason Причина состояния стадии.
 * @return string HTML содержимого ячейки.
 */
function smoothlingua_review_overview_stage(string $state, ?string $reason): string {
    $component = 'mod_smoothlingua';
    $label = get_string('reviewstate_' . $state, $component);
    return $reason === null ? $label : $label . html_writer::div(get_string('reviewreason_' . $reason, $component), 'small');
}
