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
 * Рабочий список речевой практики и настройка общих результатов.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\moodle_exception;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\speaking\browser_request;
use mod_smoothlingua\output\speaking_index;

require_once(__DIR__ . '/../../config.php');

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$view = browser_request::field($_GET, 'view', 'current');
if (!in_array($method, ['GET', 'POST'], true) || !in_array($view, ['current', 'history', 'common'], true)) {
    throw new moodle_exception('invalidrequest');
}
$courseid = browser_request::number($method === 'POST' ? $_POST : $_GET, 'id', 1, true);
$course = get_course($courseid);
require_login($course, false);
$coursecontext = context_course::instance($courseid);
$userid = (int) $USER->id;
$managercapability = 'mod/smoothlingua:manageassignments';
$manage = has_capability($managercapability, $coursecontext, $userid);
if (!$manage && !is_enrolled($coursecontext, $userid, '', true)) {
    throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
}

$before = browser_request::number($_GET, 'before', 1);
$url = new moodle_url('/mod/smoothlingua/speakinglist.php', ['id' => $courseid]);
$component = 'mod_smoothlingua';
if ($method === 'POST') {
    require_capability($managercapability, $coursecontext);
    browser_request::require_form_session();
    $enabled = browser_request::number($_POST, 'commonresultsenabled', 0, true);
    if (!in_array($enabled, [0, 1], true)) {
        throw new moodle_exception('invalidrequest');
    }
    $lock = deletion_fence::lock_course($courseid, 3, 30);
    if ($lock === false) {
        throw new moodle_exception('temporarilyunavailable', $component);
    }
    try {
        get_course($courseid);
        require_capability($managercapability, $coursecontext);
        $config = $DB->get_record('smoothlingua_coursecfg', ['courseid' => $courseid], 'id');
        if ($config === false) {
            $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $courseid, 'commonresultsenabled' => $enabled]);
        } else {
            $DB->set_field('smoothlingua_coursecfg', 'commonresultsenabled', $enabled, ['id' => $config->id]);
        }
    } finally {
        $lock->release();
    }
    $destination = $view === 'common' && $enabled === 0 ? 'current' : $view;
    redirect(new moodle_url($url, ['view' => $destination]), get_string($enabled ? 'speakingcommonenabled' : 'speakingcommondisabled',
        $component));
}

$common = (bool) $DB->get_field('smoothlingua_coursecfg', 'commonresultsenabled', ['courseid' => $courseid]);
if ($view === 'common' && !$common) {
    throw new moodle_exception('assignmentaccessdenied', $component);
}
$links = [];
foreach (['current' => 'speakingcurrent', 'history' => 'speakinghistory', 'common' => 'speakingcommon'] as $mode => $label) {
    if ($mode !== 'common' || $common) {
        $links[] = [
            'url' => (new moodle_url($url, ['view' => $mode]))->out(false),
            'label' => get_string($label, $component),
            'current' => $mode === $view,
        ];
    }
}
$listurl = new moodle_url($url, ['view' => $view]);
$pageurl = $before === null ? $listurl : new moodle_url($listurl, ['before' => $before]);
$PAGE->set_url($pageurl);
$PAGE->set_context($coursecontext);
$PAGE->set_pagelayout('incourse');
$PAGE->set_cacheable(false);
$PAGE->set_title(get_string('speakingchats', $component));
$PAGE->set_heading(get_string('speakingchats', $component));
$page = speaking_index::page($courseid, $userid, $view, $before);
$output = $PAGE->get_renderer('core');

echo $output->header();
echo $output->render_from_template('mod_smoothlingua/speaking_list', [
    'settings' => $manage ? [
        'url' => (new moodle_url('/mod/smoothlingua/speakinglist.php', ['view' => $view]))->out(false),
        'courseid' => $courseid,
        'sesskey' => sesskey(),
        'nextvalue' => (int) !$common,
        'label' => get_string($common ? 'speakingdisablecommon' : 'speakingenablecommon', $component),
    ] : null,
    'links' => $links,
    'empty' => $page['rows'] === [],
    'rows' => $page['rows'],
    'nexturl' => $page['before'] === null ? null : (new moodle_url($listurl, ['before' => $page['before']]))->out(false),
]);
echo $output->footer();
