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
 * Настройка двух независимых режимов ручной проверки курса.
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
use core\url as moodle_url;
use mod_smoothlingua\form\review_settings;
use mod_smoothlingua\local\review\course_settings;

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$component = 'mod_smoothlingua';
$courseid = smoothlingua_review_route_number($_GET['id'] ?? null);
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($courseid === null || !in_array($method, ['GET', 'POST'], true)) {
    throw new invalid_parameter_exception();
}

$course = get_course($courseid);
require_login($course, false);
$context = course_context::instance($courseid);
require_capability('mod/smoothlingua:managereviewsettings', $context);
if ($courseid === (int) SITEID || $course->deletioninprogress || isguestuser()) {
    throw new moodle_exception('invalidcourseid');
}

$url = new moodle_url('/mod/smoothlingua/reviewsettings.php', ['id' => $courseid]);
$PAGE->set_url($url);
$PAGE->set_pagelayout('incourse');
$PAGE->set_secondary_active_tab('smoothlingua_review_settings');
$PAGE->set_title(get_string('reviewsettings', $component));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
$PAGE->navbar->add(get_string('reviewsettings', $component));
smoothlingua_review_private_page();
if ($method === 'POST') {
    smoothlingua_review_save_settings($url, $courseid, (int) $USER->id);
}

$config = $DB->get_record('smoothlingua_coursecfg', ['courseid' => $courseid], 'peerreviewenabled,teacherreviewenabled');
$current = [
    'peerreviewenabled' => !empty($config->peerreviewenabled),
    'teacherreviewenabled' => !empty($config->teacherreviewenabled),
];
$form = new review_settings($url->out(false), $current);
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('reviewsettings', $component));
if (has_capability('mod/smoothlingua:managepeerassignments', $context)) {
    $pairs = new moodle_url('/mod/smoothlingua/peerassignments.php', ['id' => $courseid]);
    echo html_writer::tag('p', html_writer::link($pairs, get_string('peerassignments', $component)));
}
$form->display();
echo $OUTPUT->footer();

/**
 * Сверяет отправленные значения формы и передаёт изменение владельцу настроек.
 *
 * @param moodle_url $url Канонический адрес формы и возврата.
 * @param int $courseid Курс Moodle.
 * @param int $userid Пользователь текущей сессии.
 */
function smoothlingua_review_save_settings(moodle_url $url, int $courseid, int $userid): never {
    $sesskey = $_POST['sesskey'] ?? null;
    if (!is_string($sesskey) || $sesskey === '' || !confirm_sesskey($sesskey)) {
        throw new moodle_exception('invalidsesskey');
    }
    $submitted = [];
    $expected = [];
    foreach (['peerreviewenabled', 'teacherreviewenabled'] as $field) {
        $checked = $_POST[$field] ?? null;
        $observed = $_POST['expected' . $field] ?? null;
        if (($checked !== null && $checked !== '1') || ($observed !== '0' && $observed !== '1')) {
            throw new invalid_parameter_exception();
        }
        $submitted[$field] = $checked;
        $submitted['expected' . $field] = $observed;
        $expected[$field] = $observed === '1';
    }
    $form = new review_settings($url->out(false));
    $data = $form->get_data();
    foreach ($submitted as $field => $value) {
        if (($data->$field ?? null) !== $value) {
            throw new invalid_parameter_exception();
        }
    }
    $saved = course_settings::save(
        $courseid,
        $submitted['peerreviewenabled'] === '1',
        $submitted['teacherreviewenabled'] === '1',
        $userid,
        $expected,
    );
    $notice = $saved ? 'reviewsettingssaved' : 'reviewsettingsstale';
    redirect(
        $url,
        get_string($notice, 'mod_smoothlingua'),
        null,
        $saved ? notification::NOTIFY_SUCCESS : notification::NOTIFY_WARNING,
    );
}
