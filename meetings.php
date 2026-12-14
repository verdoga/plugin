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
 * Личный список согласований курса и их история.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\clock;
use core\di;
use core\exception\invalid_parameter_exception;
use core\url;
use mod_smoothlingua\local\meeting\access;
use mod_smoothlingua\local\meeting\locks;
use mod_smoothlingua\local\meeting\reader;
use mod_smoothlingua\output\meeting_page;
use mod_smoothlingua\output\meeting_view;

require_once(__DIR__ . '/../../config.php');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    meeting_page::rejected('list', 'rejected', 'invalid_input');
    throw new invalid_parameter_exception();
}
try {
    $courseid = meeting_page::number($_GET, 'id', true);
    $afterid = meeting_page::number($_GET, 'afterid') ?? 0;
    $tab = $_GET['tab'] ?? 'current';
    if (!in_array($tab, ['current', 'history'], true)) {
        throw new invalid_parameter_exception();
    }
} catch (invalid_parameter_exception $failure) {
    meeting_page::rejected('list', 'rejected', 'invalid_input');
    throw $failure;
}
locks::primary();
$course = $DB->get_record('course', ['id' => $courseid]);
if ($course === false) {
    require_login(null, false);
    meeting_page::unavailable('list');
}
require_login($course, false);
$userid = (int) $USER->id;
if (!access::can_list($course, $userid)) {
    meeting_page::unavailable('list');
}

$now = di::get(clock::class)->time();
$listurl = new url('/mod/smoothlingua/meetings.php', ['id' => $courseid]);
$tabs = [];
foreach (['current', 'history'] as $section) {
    $tabs[] = [
        'url' => (new url($listurl, ['tab' => $section]))->out(false),
        'label' => get_string('meetingtab_' . $section, meeting_page::COMPONENT),
        'active' => $tab === $section,
    ];
}
$activeurl = new url($listurl, ['tab' => $tab]);
$listing = meeting_view::listing(
    $afterid,
    static fn(int $after): array => reader::list_for_user($courseid, $userid, $after, meeting_view::PERPAGE, $now),
    static function (int $id) use ($userid, $now, $tab): ?array {
        $admitted = meeting_view::admitted($id, $userid, $now);
        if ($admitted === null || $admitted['state']['historical'] !== ($tab === 'history')) {
            return null;
        }
        return meeting_view::row($admitted['state'], $admitted['goals'], new url(meeting_page::PATH, ['meetingid' => $id]));
    },
);
$title = get_string('meetings', meeting_page::COMPONENT);
$pageurl = $afterid === 0 ? $activeurl : new url($activeurl, ['afterid' => $afterid]);
meeting_page::configure($course, $pageurl, $title, true);
meeting_page::render('meeting_list', $title, [
    'tabs' => $tabs,
    'rows' => $listing['rows'],
    'hasrows' => $listing['rows'] !== [],
    'next' => $listing['nextafterid'] === null ? null : (new url($activeurl, ['afterid' => $listing['nextafterid']]))->out(false),
]);
