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
 * Точная версия работы для проверяющего или общий результат для автора.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use core\output\html_writer;
use core\output\notification;
use core\url as moodle_url;
use core_table\output\html_table;
use mod_smoothlingua\form\review_confirmation;
use mod_smoothlingua\local\review\audit;
use mod_smoothlingua\local\review\confirmation;
use mod_smoothlingua\local\review\result;
use mod_smoothlingua\output\review_result;

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$component = 'mod_smoothlingua';
$cmid = smoothlingua_review_route_number($_GET['cmid'] ?? null);
$reviewid = smoothlingua_review_route_number($_GET['reviewid'] ?? null);
$stage = $_GET['stage'] ?? null;
$reviewermode = array_key_exists('stage', $_GET);
$needfilter = array_key_exists('returncmid', $_GET);
$returncmid = smoothlingua_review_route_number($_GET['returncmid'] ?? null);
$returnpage = smoothlingua_review_route_number($_GET['returnpage'] ?? '0', 0, intdiv(PHP_INT_MAX, 25));
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($cmid === null || $reviewid === null || $returnpage === null || ($needfilter && $returncmid !== $cmid)
        || ($reviewermode && !in_array($stage, ['peer', 'teacher'], true))
        || (!$reviewermode && ($needfilter || array_key_exists('returnpage', $_GET)))
        || !in_array($method, $reviewermode ? ['GET', 'POST'] : ['GET'], true)) {
    throw new moodle_exception('reviewworkunavailable', $component);
}

$coursemodule = get_coursemodule_from_id('smoothlingua', $cmid);
if ($coursemodule === false || $coursemodule->deletioninprogress) {
    throw new moodle_exception('reviewworkunavailable', $component);
}
$course = get_course($coursemodule->course);
require_login($course, false, $coursemodule);
$userid = (int) $USER->id;
$cm = get_fast_modinfo($course, $userid)->get_cms()[$cmid] ?? null;
if ($cm === null || $cm->deletioninprogress || $course->deletioninprogress || (int) $course->id === (int) SITEID
        || $userid <= 0 || isguestuser($userid)) {
    throw new moodle_exception('reviewworkunavailable', $component);
}
smoothlingua_review_private_page();

$params = ['cmid' => $cmid, 'reviewid' => $reviewid];
if ($reviewermode) {
    $params += array_filter(['stage' => $stage, 'returncmid' => $returncmid, 'returnpage' => $returnpage]);
}
$url = new moodle_url('/mod/smoothlingua/review.php', $params);
$PAGE->set_url($url);
$PAGE->set_pagelayout('incourse');
$PAGE->set_heading(format_string($course->fullname, true, ['context' => context_course::instance($course->id)]));

if (!$reviewermode) {
    $authorresult = result::for_author_review($cm, $userid, $reviewid);
    if ($authorresult === null) {
        audit::failed($cm, $userid, 'read', 'work', 'denied');
        throw new moodle_exception('reviewworkunavailable', $component);
    }
    $heading = get_string('reviewresult', $component);
    $PAGE->set_title($heading);
    $PAGE->navbar->add($heading);
    if ($authorresult['detailsurl']?->compare($url, URL_MATCH_EXACT)) {
        $authorresult['detailsurl'] = null;
    }
    echo $OUTPUT->header();
    echo $OUTPUT->render_from_template('mod_smoothlingua/review_result', review_result::export($authorresult));
    echo $OUTPUT->footer();
    return;
}

$scope = smoothlingua_review_queue_scope($course, $userid, $stage);
if ($returncmid !== null && !isset($scope['modules'][$returncmid])) {
    $returncmid = null;
    $returnpage = 0;
}
$listurl = new moodle_url('/mod/smoothlingua/reviewqueue.php', ['id' => $course->id, 'stage' => $stage] + array_filter([
    'cmid' => $returncmid,
    'page' => $returnpage,
]));
if ($method === 'POST') {
    smoothlingua_review_submit($cm, $userid, $reviewid, $stage, $url, $listurl, $scope['allowed']);
}

$detail = result::for_review($cm, $userid, $reviewid, $stage);
if ($detail === null) {
    audit::failed($cm, $userid, 'read', $stage, 'denied');
    throw new moodle_exception('reviewworkunavailable', $component);
}
$heading = get_string('reviewdetail', $component);
$PAGE->set_title($heading);
$PAGE->navbar->add(get_string('review' . $stage . 'queue', $component), $listurl);
$PAGE->navbar->add($heading);
$form = new review_confirmation($url->out(false), ['operationkey' => $detail['operationkey']]);

echo $OUTPUT->header();
echo html_writer::tag('p', html_writer::link($listurl, get_string('review' . $stage . 'queue', $component)));
echo $OUTPUT->heading(s($detail['title']));
echo html_writer::tag('p', get_string('reviewsource' . $detail['sourcekind'], $component));
echo $OUTPUT->heading(get_string('reviewmembers', $component), 3);
echo smoothlingua_review_members($detail['members'], $cmid, $reviewid, $stage);
echo $OUTPUT->render_from_template('mod_smoothlingua/review_result', review_result::export($detail['result']));
$form->display();
echo $OUTPUT->footer();

/**
 * Передаёт подтверждение владельцу и сохраняет только служебный исход для возврата.
 *
 * @param cm_info $cm Проверенный элемент курса.
 * @param int $userid Участник текущей сессии.
 * @param int $reviewid Запрошенная точная версия.
 * @param string $stage Запрошенная стадия.
 * @param moodle_url $url Каноническое действие формы.
 * @param moodle_url $listurl Проверенный адрес очереди.
 * @param bool $canlist Пользователь ещё может открыть очередь стадии.
 */
function smoothlingua_review_submit(
    cm_info $cm,
    int $userid,
    int $reviewid,
    string $stage,
    moodle_url $url,
    moodle_url $listurl,
    bool $canlist,
): never {
    $sesskey = $_POST['sesskey'] ?? null;
    if (!is_string($sesskey) || $sesskey === '' || !confirm_sesskey($sesskey)) {
        audit::failed($cm, $userid, 'confirm', $stage, 'denied');
        throw new moodle_exception('invalidsesskey');
    }
    $comment = $_POST['comment'] ?? '';
    if (!is_string($comment) || preg_match('//u', $comment) !== 1 || str_contains($comment, "\0")) {
        audit::failed($cm, $userid, 'confirm', $stage, 'invalid_input');
        throw new moodle_exception('reviewcommentinvalid', 'mod_smoothlingua');
    }
    $queuekey = $_POST['operationkey'] ?? null;
    if (!is_string($queuekey) || preg_match('/\A[a-f0-9]{64}\z/', $queuekey) !== 1) {
        audit::failed($cm, $userid, 'confirm', $stage, 'invalid_input');
        throw new moodle_exception('reviewworkunavailable', 'mod_smoothlingua');
    }
    $form = new review_confirmation($url->out(false));
    if ($form->is_cancelled()) {
        $destination = $canlist ? $listurl : new moodle_url('/course/view.php', ['id' => $cm->course]);
        redirect($destination);
    }
    $data = $form->get_data();
    if (($data->operationkey ?? null) !== $queuekey) {
        audit::failed($cm, $userid, 'confirm', $stage, 'invalid_input');
        throw new moodle_exception('reviewworkunavailable', 'mod_smoothlingua');
    }
    if (($data->comment ?? '') !== $comment) {
        audit::failed($cm, $userid, 'confirm', $stage, 'invalid_input');
        throw new moodle_exception('reviewcommentinvalid', 'mod_smoothlingua');
    }
    try {
        confirmation::normalize_comment($comment);
    } catch (invalid_parameter_exception) {
        audit::failed($cm, $userid, 'confirm', $stage, 'invalid_input');
        throw new moodle_exception('reviewcommentinvalid', 'mod_smoothlingua');
    }

    $outcome = confirmation::confirm($cm, $userid, $reviewid, $stage, $comment, $queuekey);
    smoothlingua_review_return($cm, $userid, $stage, $listurl, $canlist, $outcome);
}

/**
 * Возвращает к разрешённой версии или очереди с одноразовым сообщением.
 *
 * @param cm_info $cm Элемент курса.
 * @param int $userid Участник текущей сессии.
 * @param string $stage Стадия подтверждения.
 * @param moodle_url $listurl Адрес очереди с проверенными фильтром и страницей.
 * @param bool $canlist Пользователь может открыть очередь стадии.
 * @param array $outcome Результат ConfirmationResult владельца.
 */
function smoothlingua_review_return(
    cm_info $cm,
    int $userid,
    string $stage,
    moodle_url $listurl,
    bool $canlist,
    array $outcome,
): never {
    global $SESSION;

    $component = 'mod_smoothlingua';
    if ($outcome['successor'] !== null) {
        redirect($outcome['successor'], get_string('reviewconfirmstale', $component), null, notification::NOTIFY_WARNING);
    }
    if (!$canlist) {
        $courseurl = new moodle_url('/course/view.php', ['id' => $cm->course]);
        redirect($courseurl, get_string('reviewworkunavailable', $component), null, notification::NOTIFY_WARNING);
    }
    $filter = $listurl->get_param('cmid');
    $SESSION->smoothlingua_review_notice = [
        'scope' => [$userid, (int) $cm->course, $stage, $filter === null ? null : (int) $filter, (int) $listurl->get_param('page')],
        'outcome' => $outcome['status'],
        'after' => $outcome['after'],
    ];
    redirect($listurl);
}

/**
 * Перечисляет точные сохранённые попытки, доступные на этой стадии.
 *
 * @param list<array> $members Разрешённые ReviewMember из проекции.
 * @param int $cmid Элемент курса.
 * @param int $reviewid Версия ручной проверки.
 * @param string $stage Стадия peer или teacher.
 * @return string HTML таблицы Moodle с ссылками на сохранённую историю.
 */
function smoothlingua_review_members(array $members, int $cmid, int $reviewid, string $stage): string {
    global $DB;

    $component = 'mod_smoothlingua';
    $table = new html_table();
    $table->head = [get_string('acceptedwork', $component), get_string('group'), get_string('reviewpass', $component)];
    $namefields = implode(',', \core_user\fields::get_name_fields());
    $names = [];
    $groups = [];
    foreach ($members as $member) {
        $userid = $member['userid'];
        if (!isset($names[$userid])) {
            $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0], $namefields);
            $names[$userid] = $user === false ? get_string('reviewunknownauthor', $component) : fullname($user);
        }
        $assignmentid = $member['assignmentid'];
        if ($assignmentid !== null && !isset($groups[$assignmentid])) {
            $groups[$assignmentid] = (string) $DB->get_field('smoothlingua_grpassign', 'groupname', ['id' => $assignmentid]);
        }
        $url = new moodle_url('/mod/smoothlingua/workhistory.php', [
            'id' => $cmid,
            'attemptid' => $member['attemptid'],
            'reviewid' => $reviewid,
            'stage' => $stage,
        ]);
        $pass = $member['passno'];
        $label = $names[$userid];
        if ($pass !== null) {
            $label .= ' (' . get_string('assignmenthistorypass', $component, $pass) . ')';
        }
        $table->data[] = [
            html_writer::link($url, s(get_string('reviewhistorymember', $component, $label))),
            s($groups[$assignmentid] ?? ''),
            $pass === null ? '' : (string) $pass,
        ];
    }
    return html_writer::table($table);
}
