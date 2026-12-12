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
 * Обработчики удаления курса, его содержимого, раздела и модуля.
 *
 * @package    mod_smoothlingua
 * @category   event
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// При открытой транзакции Moodle вызывает обработчики после подтверждения удаления.
$observers = [
    [
        'eventname' => '\core\event\course_deleted',
        'callback' => '\mod_smoothlingua\observer::course_deleted',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\course_section_deleted',
        'callback' => '\mod_smoothlingua\observer::course_section_deleted',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\course_module_deleted',
        'callback' => '\mod_smoothlingua\observer::course_module_deleted',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\course_content_deleted',
        'callback' => '\mod_smoothlingua\observer::course_content_deleted',
        'internal' => false,
    ],
];

foreach ([
    'group_member_added', 'group_member_removed', 'group_deleted', 'group_updated',
    'grouping_group_assigned', 'grouping_group_unassigned', 'grouping_deleted',
    'user_enrolment_created', 'user_enrolment_updated', 'user_enrolment_deleted',
    'enrol_instance_updated', 'enrol_instance_deleted', 'role_assigned', 'role_unassigned',
    'capability_assigned', 'capability_unassigned', 'role_capabilities_updated',
    'course_module_updated', 'course_updated', 'user_updated', 'user_deleted',
] as $eventname) {
    $observers[] = [
        'eventname' => '\core\event\\' . $eventname,
        'callback' => '\mod_smoothlingua\observer::assignment_sources_changed',
        'internal' => false,
    ];
}
