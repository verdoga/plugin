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
 * Показывает один сохранённый результат автора в его исходном контексте.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\player\review_source;
use mod_smoothlingua\local\player\work;
use mod_smoothlingua\local\review\access as review_access;
use mod_smoothlingua\local\review\audit;
use mod_smoothlingua\local\review\result as review_result;
use mod_smoothlingua\local\review\work as review_work;
use mod_smoothlingua\local\speaking\access as speaking_access;
use mod_smoothlingua\output\review_result as review_output;
use mod_smoothlingua\output\work_history;
use mod_smoothlingua\output\speaking_chat;

require_once(__DIR__ . '/../../config.php');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    throw new moodle_exception('invalidrequest');
}
$cmid = validate_param($_GET['id'] ?? null, PARAM_INT);
if ($cmid < 1) {
    throw new moodle_exception('invalidrequest');
}
[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'smoothlingua');
require_login($course, false, $cm);
require_capability('mod/smoothlingua:view', $cm->context);
$userid = (int) $USER->id;
$stage = $_GET['stage'] ?? null;
$auditkind = in_array($stage, ['peer', 'teacher'], true) ? $stage : 'work';
$auditreview = $stage !== null && $userid > 0 && !isguestuser($userid);
try {
    $attemptid = validate_param($_GET['attemptid'] ?? null, PARAM_INT);
    $reviewid = validate_param($_GET['reviewid'] ?? null, PARAM_INT, NULL_ALLOWED);
    $before = validate_param($_GET['before'] ?? null, PARAM_INT, NULL_ALLOWED);
    if (min($attemptid, $reviewid ?? 1, $before ?? 1) < 1
            || ($stage !== null && ($reviewid === null || $auditkind === 'work'))) {
        throw new invalid_parameter_exception();
    }
} catch (invalid_parameter_exception) {
    if ($auditreview) {
        audit::failed($cm, $userid, 'read', $auditkind, 'invalid_input');
    }
    throw new moodle_exception('invalidrequest');
}
$reviewparams = array_filter(['reviewid' => $reviewid, 'stage' => $stage], static fn(mixed $value): bool => $value !== null);
$historyurl = new moodle_url('/mod/smoothlingua/workhistory.php', ['id' => $cmid, 'attemptid' => $attemptid] + $reviewparams);
$destination = new moodle_url('/mod/smoothlingua/view.php', ['id' => $cmid]);
$destinationlabel = get_string('modulename', 'mod_smoothlingua');
$review = null;
$owner = $userid;

if ($stage === null) {
    $history = work::read_history_attempt($cm, $userid, $attemptid, details: false);
    if ($history !== null) {
        $review = review_result::for_attempt($cm, $userid, $attemptid, $reviewid);
        if ($reviewid !== null && $review === null) {
            $history = null;
        }
    }
} else {
    $queue = new moodle_url('/mod/smoothlingua/reviewqueue.php', ['id' => (int) $cm->course, 'stage' => $stage]);
    $history = null;
    try {
        $member = review_access::for_source($cm, $userid, $reviewid, $stage, $attemptid);
        if ($member === null) {
            $prior = review_work::record($reviewid);
            if ($prior !== null && $prior->state === 'superseded' && review_work::matches_module($cm, $prior)
                    && isset(review_work::links($prior)[$attemptid])) {
                $successor = review_access::successor($cm, $userid, $reviewid, $stage);
                if ($successor !== null) {
                    redirect($successor);
                }
            }
        }
        $row = $member === null ? null : review_source::attempt_row($attemptid);
        if ($row !== null && $row->timesubmitted !== null && (int) $row->cmid === $cmid
                && (int) $row->nodeid === $member['nodeid'] && (int) $row->userid === $member['userid']
                && ($row->speakingchatid !== null) === $member['speaking']) {
            $owner = $member['userid'];
            $history = [
                'label' => text_storage::decode($row->sourceid), 'timesubmitted' => (int) $row->timesubmitted,
                'complete' => (bool) $row->iscomplete, 'context' => [],
            ];
            if ($member['speaking']) {
                $scope = speaking_access::review_scope($cm, $userid, $attemptid, $reviewid, $stage);
                $history = $scope === null ? null : $history + ['speaking' => $scope];
            }
        }
    } catch (UnexpectedValueException | moodle_exception) {
        if ($auditreview) {
            audit::failed($cm, $userid, 'read', $auditkind, 'technical_failure');
        }
        throw new moodle_exception('reviewsourceunavailable', 'mod_smoothlingua', $queue->out(false));
    }
    if ($history === null) {
        if ($auditreview) {
            audit::failed($cm, $userid, 'read', $auditkind, 'denied');
        }
        throw new moodle_exception('reviewsourceunavailable', 'mod_smoothlingua', $queue->out(false));
    }
    $destination = new moodle_url('/mod/smoothlingua/review.php', ['cmid' => $cmid] + $reviewparams);
    $destinationlabel = get_string('reviewresultdetails', 'mod_smoothlingua');
}

if ($history === null) {
    throw new moodle_exception('reviewsourceunavailable', 'mod_smoothlingua', $destination->out(false));
}
if ($before !== null && !isset($history['speaking'])) {
    if ($auditreview) {
        audit::failed($cm, $userid, 'read', $auditkind, 'invalid_input');
    }
    throw new moodle_exception('invalidrequest');
}
try {
    if (isset($history['speaking'])) {
        $ordinary = null;
    } else {
        $source = $row ?? review_source::attempt_row($attemptid);
        if ($source === null) {
            throw new UnexpectedValueException('Missing SmoothLingua review source.');
        }
        $ordinary = work::accepted_ordinary($attemptid, (int) $source->lessonid, text_storage::decode($source->sourceid));
    }
} catch (UnexpectedValueException | dml_exception $failure) {
    if ($auditreview) {
        audit::failed($cm, $userid, 'read', $auditkind, 'technical_failure');
    } else if ($failure instanceof dml_exception) {
        throw $failure;
    }
    throw new moodle_exception('reviewsourceunavailable', 'mod_smoothlingua', $destination->out(false));
}

$title = get_string('acceptedwork', 'mod_smoothlingua');
$PAGE->set_url($before === null ? $historyurl : new moodle_url($historyurl, ['before' => $before]));
$PAGE->set_pagelayout('incourse');
$PAGE->set_title($title);
$PAGE->set_heading($course->fullname);
$PAGE->set_cacheable(false);

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo html_writer::link($destination, s($destinationlabel));
$label = $ordinary['owner']['title'] ?? $history['label'];
echo html_writer::tag('p', s($label ?? '') . ' · ' . s(userdate($history['timesubmitted'])));
echo html_writer::tag('p', get_string($history['complete'] ? 'playercompleted' : 'assignmentworkpending', 'mod_smoothlingua'));
if ($history['context'] !== []) {
    $saved = $history['context'];
    echo html_writer::tag('p', s($saved['groupname']) . ' · '
        . s(get_string('assignmentrole', 'mod_smoothlingua', $saved['roleindex'])) . ' · '
        . s(get_string('assignmenthistorypass', 'mod_smoothlingua', $saved['passno'])));
    if ($saved['branchname'] !== null) {
        echo html_writer::tag('p', s($saved['branchname']));
    }
}
if ($ordinary !== null) {
    echo html_writer::tag('p', s(\mod_smoothlingua\output\lesson::result_text($ordinary['result'])));
    foreach (work_history::ordinary($OUTPUT, $cm, $attemptid, $owner, $ordinary, $reviewparams) as $html) {
        echo $html;
    }
} else {
    $page = speaking_chat::history($OUTPUT, $history['speaking'], $before, $attemptid);
    echo $OUTPUT->render_from_template('mod_smoothlingua/speaking_history', [
        'days' => speaking_chat::days($page['messages']), 'empty' => $page['messages'] === [],
    ]);
    if ($page['hasmore']) {
        echo html_writer::link(new moodle_url($historyurl, ['before' => $page['oldest']]), get_string('speakingearlier', 'mod_smoothlingua'));
    }
}
if ($review !== null) {
    $review['detailsurl'] = null;
    echo html_writer::div($OUTPUT->render_from_template('mod_smoothlingua/review_result', review_output::export($review)), '', [
        'id' => 'review-result',
    ]);
}
echo $OUTPUT->footer();
