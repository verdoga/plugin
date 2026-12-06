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
 * Список доступных опубликованных уроков SmoothLingua в курсе.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$course = get_course($courseid);
$PAGE->set_url('/mod/smoothlingua/index.php', ['id' => $courseid]);
require_login($course);
$PAGE->set_pagelayout('incourse');

$modinfo = get_fast_modinfo($course);
$instances = array_filter(
    $modinfo->get_instances_of('smoothlingua'),
    static fn(cm_info $cm): bool => $cm->uservisible && has_capability('mod/smoothlingua:view', $cm->context),
);

$table = new html_table();
$table->attributes['class'] = 'table generaltable mod_index table-hover';
$table->head = [get_string('lessonname', 'mod_smoothlingua')];

if ($instances !== []) {
    // Учитываем только текущую публикацию, принадлежащую уроку этого элемента курса.
    $sql = "SELECT cm.id, s.id AS instanceid
              FROM {course_modules} cm
              JOIN {modules} m ON m.id = cm.module
              JOIN {smoothlingua} s ON s.id = cm.instance AND s.course = cm.course
              JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = cm.course
              JOIN {smoothlingua_content} c ON c.id = l.currentcontentid AND c.lessonid = l.id
             WHERE cm.course = :courseid AND cm.deletioninprogress = 0 AND m.name = :modname AND c.status = :status";
    $published = $DB->get_records_sql_menu($sql, ['courseid' => $courseid, 'modname' => 'smoothlingua', 'status' => 'published']);

    $modinfo->sort_cm_array($instances);
    foreach ($instances as $cm) {
        if (!isset($published[$cm->id]) || (int) $published[$cm->id] !== (int) $cm->instance) {
            continue;
        }
        $url = new moodle_url('/mod/smoothlingua/view.php', ['id' => $cm->id]);
        $attributes = $cm->visible ? [] : ['class' => 'dimmed'];
        $table->data[] = [html_writer::link($url, $cm->get_formatted_name(), $attributes)];
    }
}

$title = get_string('modulenameplural', 'mod_smoothlingua');
$PAGE->set_title($title);
$PAGE->set_heading($course->fullname);
$PAGE->navbar->add($title);

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
if ($table->data === []) {
    echo html_writer::tag('p', get_string('nolessons', 'mod_smoothlingua'));
} else {
    echo html_writer::table($table);
}
echo $OUTPUT->footer();
