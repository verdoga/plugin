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


declare(strict_types=1);

use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use mod_smoothlingua\local\player\work;
use mod_smoothlingua\local\review\audit;
use mod_smoothlingua\local\speaking\access;
use mod_smoothlingua\local\speaking\voice;

require_once(__DIR__ . '/../../config.php');

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

try {
    $cmid = validate_param($_GET['cmid'] ?? null, PARAM_INT);
    if ($cmid < 1) {
        throw new invalid_parameter_exception();
    }
    [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'smoothlingua');
} catch (dml_missing_record_exception | invalid_parameter_exception) {
    throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
} catch (moodle_exception $failure) {
    if ($failure->errorcode === 'invalidcoursemoduleid') {
        throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
    }
    throw $failure;
}

require_login($course, false, $cm);
$userid = (int) $USER->id;
$stage = $_GET['stage'] ?? null;
$reviewmode = $stage !== null || array_key_exists('reviewid', $_GET);
$auditkind = in_array($stage, ['peer', 'teacher'], true) ? $stage : 'work';
$auditreview = $reviewmode && $userid > 0 && !isguestuser($userid);
try {
    $nodeid = validate_param($_GET['nodeid'] ?? null, PARAM_INT);
    $chatid = validate_param($_GET['chatid'] ?? null, PARAM_INT);
    $messageid = validate_param($_GET['messageid'] ?? null, PARAM_INT);
    $assignmentid = validate_param($_GET['assignmentid'] ?? null, PARAM_INT, NULL_ALLOWED);
    $attemptid = validate_param($_GET['attemptid'] ?? null, PARAM_INT, NULL_ALLOWED);
    $reviewid = validate_param($_GET['reviewid'] ?? null, PARAM_INT, NULL_ALLOWED);
    if (($reviewid === null) !== ($stage === null)
            || ($reviewid !== null && ($reviewid < 1 || $attemptid === null || $auditkind === 'work'))
            || min($nodeid, $chatid, $messageid, $assignmentid ?? 1, $attemptid ?? 1) < 1) {
        throw new invalid_parameter_exception();
    }
} catch (invalid_parameter_exception) {
    if ($auditreview) {
        audit::failed($cm, $userid, 'read', $auditkind, 'invalid_input');
    }
    throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
}

try {
    if ($attemptid === null) {
        $scope = access::resolve($cm, $nodeid, $userid, $assignmentid, $chatid);
    } else {
        $scope = $reviewid === null ? work::speaking_history_scope($cm, $userid, $attemptid)
            : access::review_scope($cm, $userid, $attemptid, $reviewid, $stage);
        if ($scope === null || $scope['chat'] === null || $scope['through'] === null || $scope['through'] < 1) {
            throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
        }
        $identity = $scope['identity'];
        $archivedassignmentid = $identity['ownertype'] === 'joint' ? $identity['ownerid'] : null;
        if ((int) $scope['cm']->id !== $cmid || $identity['nodeid'] !== $nodeid || (int) $scope['chat']->id !== $chatid
                || $archivedassignmentid !== $assignmentid) {
            throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
        }
    }
    // Маршрут не публикует валидатор, поэтому If-Range всегда означает полный ответ.
    $range = isset($_SERVER['HTTP_IF_RANGE']) ? '' : ($_SERVER['HTTP_RANGE'] ?? '');
    voice::serve($scope, $messageid, $method, $range);
} catch (moodle_exception | UnexpectedValueException $failure) {
    if ($auditreview) {
        $reason = $failure instanceof moodle_exception && $failure->errorcode === 'assignmentaccessdenied'
            ? 'denied' : 'technical_failure';
        audit::failed($cm, $userid, 'read', $auditkind, $reason);
    }
    throw $failure;
}
