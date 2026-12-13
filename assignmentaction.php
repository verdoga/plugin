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
 * Команды текущего прохода для учащегося SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\moodle_exception;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\local\player\submission;

require_once(__DIR__ . '/../../config.php');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST', true, 405);
    throw new moodle_exception('invalidrequest');
}

$cmid = smoothlingua_assignment_post_id('id');
[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'smoothlingua');
require_login($course, false, $cm);
$context = context_module::instance($cmid);
require_capability('mod/smoothlingua:view', $context);
require_capability('mod/smoothlingua:submit', $context);
if (isguestuser() || has_capability('mod/smoothlingua:viewallvariants', $context)) {
    throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
}

$sesskey = $_POST['sesskey'] ?? null;
if (!is_string($sesskey) || $sesskey === '' || $sesskey === '0' || !confirm_sesskey($sesskey)) {
    throw new moodle_exception('invalidsesskey');
}
$PAGE->set_url(new moodle_url('/mod/smoothlingua/assignmentaction.php', ['id' => $cmid]));
$PAGE->set_context($context);
$userid = (int) $USER->id;
$action = $_POST['action'] ?? null;
if (!in_array($action, ['material_view', 'swap_roles'], true)) {
    throw new moodle_exception('invalidrequest');
}
$request = [
    'page' => smoothlingua_assignment_post_key('page', 64),
    'nodeid' => smoothlingua_assignment_post_id('nodeid'),
    'assignmentid' => smoothlingua_assignment_post_id('assignmentid'),
    'passno' => smoothlingua_assignment_post_id('passno'),
];
if ($action === 'material_view') {
    $request['viewnonce'] = smoothlingua_assignment_post_key('viewnonce', 32);
    $request['marker'] = smoothlingua_assignment_post_key('marker', 32);
} else {
    $request['confirmversion'] = smoothlingua_assignment_post_id('confirmversion');
}

$url = new moodle_url('/mod/smoothlingua/view.php', ['id' => $cmid, 'page' => $request['page']]);
$json = ($_POST['response'] ?? null) === 'json';
try {
    $snapshot = snapshot::read($cm, $context, $userid, true);
    $snapshot->assignment_binding($request['page'], $request['nodeid']);
    $result = $action === 'material_view'
        ? submission::record_material_view($snapshot, $request)
        : cycle::confirm(
            $cmid, $request['nodeid'], $userid, $request['assignmentid'], $request['passno'], $request['confirmversion'],
        );
} catch (moodle_exception $exception) {
    $status = match ($exception->errorcode) {
        'assignmentstale', 'lessonchanged', 'viewexpired' => 'stale',
        'assignmentaccessdenied', 'accessdenied' => 'denied',
        'temporarilyunavailable' => 'technical_failure',
        default => null,
    };
    if ($status === null) {
        throw $exception;
    }
    $result = ['status' => $status, 'context' => null];
}

if (($result['context'] ?? null) !== null) {
    $id = $result['context']['assignmentid'];
    $url->param('assignment', $request['nodeid'] . '.' . $id);
    $url->set_anchor("smoothlingua-node-$cmid-" . $request['nodeid'] . "-assignment-$id");
} else if (in_array($result['status'], ['stale', 'denied'], true)) {
    // При смене публикации исходный лист тоже мог исчезнуть.
    $url->remove_params('page');
}
if ($json) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['status' => $result['status'], 'url' => $url->out(false)], JSON_THROW_ON_ERROR);
    exit;
}

$reason = match ($result['status']) {
    'recorded', 'already_recorded' => 'assignmentmaterialviewed',
    'stale' => 'assignmentstale',
    'denied' => 'assignmentaccessdenied',
    'technical_failure' => 'temporarilyunavailable',
    'not_ready' => 'assignmentwaitingcompletion',
    'confirmed', 'already_confirmed' => 'assignmentconfirmed',
    'advanced' => 'assignmentroleadvanced',
    default => null,
};
redirect($url, $reason === null ? '' : get_string($reason, 'mod_smoothlingua'));

/**
 * Читает канонический положительный ID строго из тела запроса.
 *
 * @param string $name Имя поля.
 * @return int Идентификатор или номер.
 */
function smoothlingua_assignment_post_id(string $name): int {
    $value = $_POST[$name] ?? null;
    if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,18}\z/', $value) !== 1 || (string) (int) $value !== $value) {
        throw new moodle_exception('invalidrequest');
    }
    return (int) $value;
}

/**
 * Читает точный непрозрачный локатор с типом и длиной по протоколу.
 *
 * @param string $name Имя поля.
 * @param int $length Длина ключа.
 * @return string Локатор или маркер.
 */
function smoothlingua_assignment_post_key(string $name, int $length): string {
    $value = $_POST[$name] ?? null;
    if (!is_string($value) || strlen($value) !== $length || preg_match('/\A[0-9a-f]+\z/', $value) !== 1) {
        throw new moodle_exception('invalidrequest');
    }
    return $value;
}
