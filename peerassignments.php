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
 * Настройка пар взаимопроверки в курсе.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\context\course as course_context;
use core\exception\moodle_exception;
use core\output\html_writer;
use core\output\tabobject;
use core\url as moodle_url;
use mod_smoothlingua\form\peer_rule_change;
use mod_smoothlingua\local\assignment\course_hierarchy;
use mod_smoothlingua\local\assignment\peer_rules;
use mod_smoothlingua\output\peer_assignment_table;

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

const SMOOTHLINGUA_PEER_PERPAGE = 15;

$courseid = smoothlingua_peer_id($_POST['id'] ?? $_GET['id'] ?? null);
$course = get_course($courseid);
require_login($course, false);
$context = course_context::instance($courseid);
require_capability('mod/smoothlingua:managepeerassignments', $context);
if ($courseid === (int) SITEID || isguestuser()) {
    throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
}

$request = $_POST + $_GET;
$scopekind = $request['scopekind'] ?? 'course';
if (!in_array($scopekind, ['course', 'section', 'lesson', 'node'], true)) {
    throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
}
$scopeid = isset($request['scopeid']) ? smoothlingua_peer_id($request['scopeid']) : $courseid;
if (!isset($request['scopeid']) && $scopekind !== 'course') {
    throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
}
$previewcmid = null;
if (isset($request['previewcmid']) && $request['previewcmid'] !== '') {
    $previewcmid = smoothlingua_peer_id($request['previewcmid']);
}
$pages = [];
foreach (['rulepage', 'candidatepage', 'scopepage', 'previewpage', 'inactivepage'] as $key) {
    $pages[$key] = smoothlingua_peer_id($request[$key] ?? '0', true);
}

$home = new moodle_url('/mod/smoothlingua/peerassignments.php', ['id' => $courseid]);
$scopeurl = smoothlingua_peer_scope_url($home, ['scopekind' => $scopekind, 'scopeid' => $scopeid]);
$url = new moodle_url($scopeurl, array_filter(['previewcmid' => $previewcmid] + $pages));

$PAGE->set_url($url);
$PAGE->set_pagelayout('incourse');
$PAGE->set_secondary_active_tab('smoothlingua_assignments');
$PAGE->set_title(get_string('peerassignments', 'mod_smoothlingua'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add(get_string('courseassignments', 'mod_smoothlingua'), $home);
$PAGE->navbar->add(get_string('peerassignments', 'mod_smoothlingua'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['sesskey'] ?? null)) {
        throw new moodle_exception('invalidsesskey');
    }
    require_sesskey();
    smoothlingua_peer_post($context, $url, $scopekind, $scopeid);
}

$projection = peer_rules::read($context, $scopekind, $scopeid, $pages['rulepage'], SMOOTHLINGUA_PEER_PERPAGE, $previewcmid);
$scope = $projection['scope'];
$result = smoothlingua_peer_result($context, $scopekind, $scopeid);
$children = course_hierarchy::children($context, $scopekind, $scopeid, $pages['scopepage'], SMOOTHLINGUA_PEER_PERPAGE);
$candidates = peer_rules::candidate_groups($context, $scopekind, $scopeid, $pages['candidatepage'], SMOOTHLINGUA_PEER_PERPAGE);

echo $OUTPUT->header();
$tabs = [];
if (has_capability('mod/smoothlingua:manageassignments', $context)) {
    $speakingurl = new moodle_url('/mod/smoothlingua/assignments.php', ['id' => $courseid]);
    $tabs[] = new tabobject('speaking', $speakingurl, get_string('speakingassignments', 'mod_smoothlingua'));
}
$tabs[] = new tabobject('peer', $home, get_string('peerassignments', 'mod_smoothlingua'));
echo $OUTPUT->tabtree($tabs, 'peer');
echo $OUTPUT->heading(get_string('peerassignments', 'mod_smoothlingua'));
if (has_capability('moodle/course:managegroups', $context)) {
    $groupurl = new moodle_url('/group/index.php', ['id' => $courseid]);
    echo html_writer::div(html_writer::link($groupurl, get_string('groups', 'group')), 'mb-3');
}

$flag = $projection['enabled'] ? 'peer_enabled' : 'peer_disabled';
echo $OUTPUT->notification(get_string($flag, 'mod_smoothlingua'), 'info', false);
echo $OUTPUT->heading(get_string('peer_scope', 'mod_smoothlingua'), 3);
echo smoothlingua_peer_scope_links($home, $scope, $children['rows']);
echo $OUTPUT->paging_bar($children['total'], $pages['scopepage'], SMOOTHLINGUA_PEER_PERPAGE, $url, 'scopepage');
if ($scopekind === 'course' || $scopekind === 'section') {
    $lessons = course_hierarchy::descendant_lessons(
        $context,
        $scopekind,
        $scopeid,
        $pages['previewpage'],
        SMOOTHLINGUA_PEER_PERPAGE,
    );
    echo smoothlingua_peer_preview_links($url, $lessons['rows'], $previewcmid);
    echo $OUTPUT->paging_bar($lessons['total'], $pages['previewpage'], SMOOTHLINGUA_PEER_PERPAGE, $url, 'previewpage');
}

if ($result !== null) {
    echo $OUTPUT->notification(peer_assignment_table::outcome($result), $result['status'] === 'saved' ? 'success' : 'info', false);
}
echo $OUTPUT->heading(get_string('peer_rules', 'mod_smoothlingua'), 3);
if ($projection['rows']) {
    echo peer_assignment_table::rules($projection['rows'], $url, $result);
} else {
    echo html_writer::tag('p', get_string('peer_no_rules', 'mod_smoothlingua'));
}
echo $OUTPUT->paging_bar($projection['total'], $pages['rulepage'], SMOOTHLINGUA_PEER_PERPAGE, $url, 'rulepage');

echo $OUTPUT->heading(get_string('peer_candidates', 'mod_smoothlingua'), 3);
if ($candidates['rows']) {
    echo peer_assignment_table::candidates($candidates['rows'], $url, $result);
} else {
    echo html_writer::tag('p', get_string('peer_no_candidates', 'mod_smoothlingua'));
}
echo $OUTPUT->paging_bar($candidates['total'], $pages['candidatepage'], SMOOTHLINGUA_PEER_PERPAGE, $url, 'candidatepage');

if ($scopekind === 'lesson') {
    $inactive = peer_rules::inactive_nodes($context, $scopeid, $pages['inactivepage'], SMOOTHLINGUA_PEER_PERPAGE);
    if ($inactive['rows']) {
        echo $OUTPUT->heading(get_string('peer_inactive', 'mod_smoothlingua'), 3);
        echo peer_assignment_table::inactive($inactive['rows']);
    }
    echo $OUTPUT->paging_bar($inactive['total'], $pages['inactivepage'], SMOOTHLINGUA_PEER_PERPAGE, $url, 'inactivepage');
}
$reviewlinks = [];
foreach (smoothlingua_review_course_links($course, (int) $USER->id) as $link) {
    $reviewlinks[] = html_writer::link($link['url'], $link['label']);
}
if ($reviewlinks !== []) {
    echo html_writer::alist($reviewlinks);
}
echo $OUTPUT->footer();

/**
 * Проверяет положительный ID Moodle или неотрицательный номер страницы.
 *
 * @param mixed $raw Параметр запроса.
 * @param bool $allowzero Разрешает ноль при постраничном чтении.
 * @return int Каноническое число.
 */
function smoothlingua_peer_id(mixed $raw, bool $allowzero = false): int {
    $id = is_string($raw) ? clean_param($raw, PARAM_INT) : -1;
    if ((string) $id !== $raw || $id < ($allowzero ? 0 : 1)
            || ($allowzero && $id > intdiv(PHP_INT_MAX, SMOOTHLINGUA_PEER_PERPAGE))) {
        throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
    }
    return $id;
}

/**
 * Отправляет локальную команду и сообщает о результате после перехода на GET.
 *
 * @param course_context $context Контекст курса.
 * @param moodle_url $url Канонический адрес области.
 * @param string $scopekind Тип области.
 * @param int $scopeid ID области.
 */
function smoothlingua_peer_post(course_context $context, moodle_url $url, string $scopekind, int $scopeid): never {
    global $SESSION, $USER;

    $groupid = smoothlingua_peer_id($_POST['groupid'] ?? null);
    $placement = $_POST['placement'] ?? null;
    $expected = $_POST['expected'] ?? null;
    if (!in_array($placement, ['rule', 'candidate'], true) || !is_string($expected)
            || preg_match('/\A[A-Za-z0-9_-]{1,200}\z/', $expected) !== 1) {
        throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
    }
    $actions = $placement === 'candidate' ? ['add'] : ['add', 'exclude', 'remove'];
    $form = new peer_rule_change($url, compact('groupid', 'placement', 'expected', 'actions') + ['groupname' => '']);
    $data = $form->get_data();
    $submitted = array_intersect($actions, array_keys((array) $data));
    if (count($submitted) !== 1) {
        throw new moodle_exception('peer_scope_unavailable', 'mod_smoothlingua');
    }
    $result = peer_rules::change($context, $scopekind, $scopeid, $groupid, reset($submitted), $expected);
    $SESSION->smoothlingua_peer_result = [
        'userid' => (int) $USER->id,
        'courseid' => (int) $context->instanceid,
        'scopekind' => $scopekind,
        'scopeid' => $scopeid,
        'result' => ['groupid' => $groupid, 'status' => $result['status'], 'reason' => $result['reason'] ?? null],
    ];
    redirect($url);
}

/**
 * Извлекает итог предыдущего POST для той же области, курса и пользователя.
 *
 * @param course_context $context Контекст курса.
 * @param string $scopekind Тип области.
 * @param int $scopeid ID области.
 * @return array|null Безопасный статус операции.
 */
function smoothlingua_peer_result(course_context $context, string $scopekind, int $scopeid): ?array {
    global $SESSION, $USER;

    $entry = $SESSION->smoothlingua_peer_result ?? null;
    if ($entry === null || $entry['courseid'] !== (int) $context->instanceid || $entry['userid'] !== (int) $USER->id
            || $entry['scopekind'] !== $scopekind || $entry['scopeid'] !== $scopeid) {
        return null;
    }
    unset($SESSION->smoothlingua_peer_result);
    return $entry['result'];
}

/**
 * Получает канонический адрес допущенной области.
 *
 * @param moodle_url $home Адрес курсовой страницы.
 * @param array $scope Ключ области.
 * @return moodle_url Адрес области.
 */
function smoothlingua_peer_scope_url(moodle_url $home, array $scope): moodle_url {
    return new moodle_url($home, ['scopekind' => $scope['scopekind'], 'scopeid' => $scope['scopeid']]);
}

/**
 * Выводит текущий путь с переходами к предкам и ближайшим дочерним областям.
 *
 * @param moodle_url $home Адрес курсовой страницы.
 * @param array $scope Текущая область и путь.
 * @param list<array> $children Допущенные дочерние области.
 * @return string Навигация по областям.
 */
function smoothlingua_peer_scope_links(moodle_url $home, array $scope, array $children): string {
    $path = [];
    foreach ($scope['path'] as $part) {
        $label = s(peer_assignment_table::scope_label($part));
        $path[] = $part['scopekind'] === $scope['scopekind'] && $part['scopeid'] === $scope['scopeid']
            ? html_writer::span($label, '', ['aria-current' => 'page'])
            : html_writer::link(smoothlingua_peer_scope_url($home, $part), $label);
    }
    $html = html_writer::div(implode(' / ', $path), 'mb-3', ['id' => 'smoothlingua-peer-path']);
    if (!$children) {
        return $html;
    }
    $links = [];
    foreach ($children as $child) {
        $links[] = html_writer::link(smoothlingua_peer_scope_url($home, $child), s(peer_assignment_table::scope_label($child)));
    }
    return $html . html_writer::alist($links, ['id' => 'smoothlingua-peer-scopes']);
}

/**
 * Предлагает оценить область в допущенном дочернем уроке.
 *
 * @param moodle_url $url Адрес текущей области.
 * @param list<array> $lessons Допущенные уроки текущей страницы.
 * @param int|null $previewcmid Текущий урок предварительного просмотра.
 * @return string Список переходов.
 */
function smoothlingua_peer_preview_links(moodle_url $url, array $lessons, ?int $previewcmid): string {
    if (!$lessons && $previewcmid === null) {
        return '';
    }
    $reset = new moodle_url($url);
    $reset->remove_params('previewcmid', 'rulepage');
    $links = $previewcmid === null ? [] : [html_writer::link($reset, get_string('peer_clear_preview', 'mod_smoothlingua'))];
    foreach ($lessons as $lesson) {
        $previewurl = new moodle_url($reset, ['previewcmid' => $lesson['cmid']]);
        $attributes = $previewcmid === $lesson['cmid'] ? ['aria-current' => 'page'] : [];
        $links[] = html_writer::link($previewurl, s($lesson['label']), $attributes);
    }
    return html_writer::tag('h4', get_string('peer_preview_lesson', 'mod_smoothlingua'))
        . html_writer::alist($links, ['id' => 'smoothlingua-peer-preview-lessons']);
}
