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
 * Открывает личные настройки встреч и плеера из предпочтений Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\context\user as user_context;
use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use core\output\notification;
use core\url;
use mod_smoothlingua\form\meeting_preferences;
use mod_smoothlingua\form\player_preferences;
use mod_smoothlingua\local\preference\profile;

require_once(__DIR__ . '/../../config.php');

require_login(null, false);

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$rawsection = $_POST['section'] ?? $_GET['section'] ?? null;
if (!in_array($method, ['GET', 'POST'], true)
        || ($rawsection !== null && !in_array($rawsection, ['meeting', 'player'], true))) {
    throw new invalid_parameter_exception();
}
$section = required_param('section', PARAM_ALPHA);

$userid = (int) $USER->id;
$backurl = new url('/user/preferences.php');
if (!profile::can_edit($USER)) {
    throw new moodle_exception('cannotedituserpreferences', 'error', $backurl->out(false));
}
foreach ([$_GET, $_POST] as $params) {
    if (array_key_exists('section', $params) && $params['section'] !== $section) {
        throw new invalid_parameter_exception();
    }
    if (array_key_exists('userid', $params) && $params['userid'] !== (string) $userid) {
        throw new invalid_parameter_exception();
    }
}
if ($method === 'POST') {
    $sesskey = $_POST['sesskey'] ?? null;
    if (!is_string($sesskey) || $sesskey === '' || !confirm_sesskey($sesskey)) {
        throw new moodle_exception('invalidsesskey');
    }
}

$url = new url('/mod/smoothlingua/preferences.php', ['section' => $section]);
$title = get_string($section === 'meeting' ? 'meetingpreferences' : 'playerpreferences', 'mod_smoothlingua');
$PAGE->set_context(user_context::instance($userid));
$PAGE->set_url($url);
$PAGE->set_pagelayout('admin');
$PAGE->add_body_class('limitedwidth');
$PAGE->set_cacheable(false);
$PAGE->set_title($title);
$PAGE->set_heading($title);
$PAGE->navbar->ignore_active();
$PAGE->navbar->add(get_string('preferences'), $backurl);
$PAGE->navbar->add($title);

$form = match ($section) {
    'meeting' => new meeting_preferences($url, profile::get_meeting($userid)),
    'player' => new player_preferences($url, profile::get_player($userid)),
};
if ($method === 'POST' && $form->is_submitted()) {
    if ($form->is_cancelled()) {
        redirect($backurl);
    }
    if ($data = $form->get_data()) {
        $values = $form->values($data);
        if ($form instanceof meeting_preferences) {
            profile::set_meeting($userid, $values['startminute'], $values['durationmins']);
        } else {
            profile::set_player($userid, $values);
        }
        redirect($backurl, get_string('changessaved'), null, notification::NOTIFY_SUCCESS);
    }
}

echo $OUTPUT->header();
$form->display();
echo $OUTPUT->footer();
