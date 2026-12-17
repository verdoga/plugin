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
 * Страница речевого чата и его браузерные формы.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\moodle_exception;
use core\output\notification;
use core\session\manager as session_manager;
use mod_smoothlingua\local\speaking\access;
use mod_smoothlingua\local\speaking\browser_request;
use mod_smoothlingua\local\speaking\voice;
use mod_smoothlingua\output\speaking_chat;

$json = ($_GET['format'] ?? '') === 'json';
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$passive = $json && (
    ($method === 'GET' && isset($_GET['after']) && !isset($_GET['before']))
    || ($method === 'POST' && ($_POST['speakingaction'] ?? '') === 'present')
);
if ($json) {
    define('AJAX_SCRIPT', true);
}
if ($passive) {
    define('NO_SESSION_UPDATE', true);
}
require_once(__DIR__ . '/../../config.php');

$PAGE->set_cacheable(false);
header('Cache-Control: private, no-store');
// Moodle сохраняет истёкшую сессию при NO_SESSION_UPDATE, поэтому проверяем её явно.
if ($passive && !session_manager::session_exists(session_id())) {
    browser_request::json(['error' => get_string('assignmentaccessdenied', 'mod_smoothlingua')], 401);
}
try {
    if (!in_array($method, ['GET', 'POST'], true) || !in_array(browser_request::field($_GET, 'format', ''), ['', 'json'], true)) {
        throw new moodle_exception('invalidrequest');
    }
    $cmid = browser_request::number($_GET, 'cmid', 1, true);
    $nodeid = browser_request::number($_GET, 'nodeid', 1, true);
    $assignmentid = browser_request::number($_GET, 'assignmentid', 1);
    $chatid = browser_request::number($_GET, 'chatid', 1);
    $after = browser_request::number($_GET, 'after', 0);
    $before = browser_request::number($_GET, 'before', 1);
    if (($after !== null && $before !== null) || ($method === 'POST' && $before !== null)) {
        throw new moodle_exception('invalidrequest');
    }
    try {
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'smoothlingua');
    } catch (moodle_exception $exception) {
        if (in_array($exception->errorcode, ['invalidrecord', 'invalidcoursemodule', 'invalidcoursemoduleid'], true)) {
            throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
        }
        throw $exception;
    }
    require_login($course, false, $cm);
    $userid = (int) $USER->id;
    if ($method === 'POST') {
        $postsize = get_real_size(ini_get('post_max_size'));
        if ($postsize > 0 && (float) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $postsize && $_POST === [] && $_FILES === []) {
            access::resolve($cm, $nodeid, $userid, $assignmentid, $chatid);
            throw new moodle_exception('speakingvoiceoversize', 'mod_smoothlingua');
        }
        browser_request::require_form_session();
        $result = browser_request::act($cm, $course, $nodeid, $userid, $assignmentid, $chatid, $_POST, $_FILES);
        if ($result === null) {
            http_response_code(204);
            exit;
        }

        $notice = $result['status'] === 'stale' ? 'speakingstale' . $result['reason'] : match ($_POST['speakingaction']) {
            'send' => 'speakingsent',
            'done' => 'speakingsubmitted',
            'redo' => 'speakingreopened',
            'swap' => 'speakingswapconfirmed',
        };
        if (!$json) {
            $severity = $result['status'] === 'stale' ? notification::NOTIFY_WARNING : notification::NOTIFY_SUCCESS;
            redirect($result['chaturl'] ?? $result['workurl'], get_string($notice, 'mod_smoothlingua'), null, $severity);
        }
        if ($result['scope'] === null) {
            $payload = ['chaturl' => null, 'workurl' => $result['workurl']->out(false), 'state' => null, 'history' => null];
        } else {
            $PAGE->set_url($result['chaturl']);
            $output = $PAGE->get_renderer('core', null, RENDERER_TARGET_GENERAL);
            $payload = speaking_chat::browser($output, $result['scope'], $after, null);
        }
        browser_request::json($payload + [
            'status' => $result['status'],
            'reason' => $result['reason'],
            'recordid' => $result['recordid'],
            'delivery' => $result['delivery'],
            'notice' => get_string($notice, 'mod_smoothlingua'),
        ], $result['status'] === 'stale' ? 409 : 200);
    }

    $scope = access::resolve($cm, $nodeid, $userid, $assignmentid, $chatid);
    $url = access::chat_url($scope);
    if ($json) {
        $PAGE->set_url($url);
        $output = $PAGE->get_renderer('core', null, RENDERER_TARGET_GENERAL);
        browser_request::json(speaking_chat::browser($output, $scope, $after, $before));
    }
    $pageurl = new moodle_url($url, array_filter(['before' => $before, 'after' => $after], static fn(?int $id): bool => $id !== null));
    if ($scope['chat'] !== null && $chatid === null) {
        redirect($pageurl);
    }
} catch (moodle_exception $exception) {
    if ($json) {
        browser_request::fail_json($exception);
    }
    throw $exception;
}

$PAGE->set_url($pageurl);
$PAGE->set_cm($scope['cm']);
$PAGE->set_pagelayout('incourse');
$PAGE->add_body_class('smoothlingua-speaking-chat-page');
$title = speaking_chat::title($scope);
$PAGE->set_title($title);
$PAGE->set_heading(s($title), false, false);
$output = $PAGE->get_renderer('core');
$view = speaking_chat::browser($output, $scope, $after, $before);
$history = $view['history'];
$view += [
    'title' => $title,
    'meetingurl' => speaking_chat::meeting_url($scope),
    'lesson' => get_string('speakinglesson', 'mod_smoothlingua', format_string($scope['cm']->name, true, [
        'context' => $scope['cm']->context,
        'escape' => false,
    ])),
    'days' => speaking_chat::days($history['messages']),
    'empty' => $history['messages'] === [],
    'earlierurl' => $history['hasmore'] && $after === null
        ? (new moodle_url($url, ['before' => $history['oldest']]))->out(false) : null,
    'latesturl' => $before === null ? null : $url->out(false),
    'sesskey' => sesskey(),
    'sendoperation' => bin2hex(random_bytes(16)),
    'doneoperation' => bin2hex(random_bytes(16)),
    'redooperation' => bin2hex(random_bytes(16)),
];
$PAGE->requires->js_call_amd('mod_smoothlingua/speaking', 'init', [$view['state'], [
    'after' => $history['newest'] ?? $after ?? 0,
    'before' => $history['oldest'],
    'maxbytes' => voice::upload_max_bytes($course),
]]);
$header = $output->header();
header('Cache-Control: private, no-store');
echo $header;
echo $output->render_from_template('mod_smoothlingua/speaking_chat', $view);
echo $output->footer();
