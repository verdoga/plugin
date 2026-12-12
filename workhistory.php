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

use core\exception\moodle_exception;
use mod_smoothlingua\local\player\work;
use mod_smoothlingua\output\exercise_fields;
use mod_smoothlingua\output\speaking_chat;

require_once(__DIR__ . '/../../config.php');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    throw new moodle_exception('invalidrequest');
}
$cmid = required_param('id', PARAM_INT);
$attemptid = required_param('attemptid', PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'smoothlingua');
require_login($course, false, $cm);
require_capability('mod/smoothlingua:view', $cm->context);
$viewurl = new moodle_url('/mod/smoothlingua/view.php', ['id' => $cmid]);
$history = $attemptid > 0 ? work::read_history_attempt($cm, (int) $USER->id, $attemptid) : null;
if ($history === null) {
    throw new moodle_exception('acceptedworkmissing', 'mod_smoothlingua', $viewurl->out(false));
}

$title = get_string('acceptedwork', 'mod_smoothlingua');
$historyurl = new moodle_url('/mod/smoothlingua/workhistory.php', ['id' => $cmid, 'attemptid' => $attemptid]);
$before = null;
if (isset($history['speaking']) && array_key_exists('before', $_GET)) {
    $before = validate_param($_GET['before'], PARAM_INT);
    if ($before <= 0) {
        throw new moodle_exception('invalidrequest');
    }
}
$PAGE->set_url($before === null ? $historyurl : new moodle_url($historyurl, ['before' => $before]));
$PAGE->set_pagelayout('incourse');
$PAGE->set_title($title);
$PAGE->set_heading($course->fullname);
$PAGE->set_cacheable(false);

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo html_writer::link($viewurl, get_string('modulename', 'mod_smoothlingua'));
echo html_writer::tag('p', s($history['label'] ?? '') . ' · ' . s(userdate($history['timesubmitted'])));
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
if (isset($history['speaking'])) {
    $page = speaking_chat::history($OUTPUT, $history['speaking'], $before, $attemptid);
    echo $OUTPUT->render_from_template('mod_smoothlingua/speaking_history', [
        'days' => speaking_chat::days($page['messages']), 'empty' => $page['messages'] === [],
    ]);
    if ($page['hasmore']) {
        $earlier = new moodle_url($historyurl, ['before' => $page['oldest']]);
        echo html_writer::link($earlier, get_string('speakingearlier', 'mod_smoothlingua'));
    }
    echo $OUTPUT->footer();
    return;
}
foreach ($history['answers'] as $answer) {
    if ($answer['label'] !== null && $answer['label'] !== '') {
        echo $OUTPUT->heading(s($answer['label']), 3);
    }
    if ($answer['values'] !== []) {
        $items = [];
        foreach ($answer['values'] as $value) {
            $details = [];
            foreach (exercise_fields::saved_value_details($answer['inputkind'], $value) as $detail) {
                if ($detail !== null) {
                    $details[] = nl2br(s($detail));
                }
            }
            $items[] = implode(' · ', $details);
        }
        echo html_writer::alist($items);
    }
    if ($answer['result'] !== null) {
        echo html_writer::tag('p', s(get_string('acceptedworkunits', 'mod_smoothlingua', (object) $answer['result'])));
    }
    if (!empty($answer['feedback']['marks'])) {
        $marks = [];
        foreach ($answer['feedback']['marks'] as $mark) {
            $label = get_string('response' . $mark['mark'], 'mod_smoothlingua');
            $location = implode(':', array_filter([$mark['inputindex'], $mark['choiceindex']]));
            $marks[] = s($location . ' · ' . $label);
        }
        echo html_writer::tag('p', get_string('acceptedworkfeedback', 'mod_smoothlingua'));
        echo html_writer::alist($marks);
    }
}
echo $OUTPUT->footer();
