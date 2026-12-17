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

use Behat\Mink\Selector\Xpath\Escaper;
use core_courseformat\formatactions;

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Проверяет сохранение учебного контекста и потерю прав на встречу.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_meeting_lifecycle extends behat_base {
    /**
     * Заменяет участника в той же группе посредством Moodle Groups API.
     *
     * @param string $former Имя прежней учётной записи.
     * @param string $replacement Имя новой учётной записи.
     * @param string $groupnumber Постоянный номер группы.
     * @param string $shortname Краткое имя курса.
     * @When /^I replace "([^"]+)" with "([^"]+)" in meeting group "([^"]+)" in "([^"]+)"$/
     */
    public function replace_member(string $former, string $replacement, string $groupnumber, string $shortname): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/group/lib.php');
        $courseid = $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        $groupid = (int) $DB->get_field('groups', 'id', ['courseid' => $courseid, 'idnumber' => $groupnumber], MUST_EXIST);
        $formerid = (int) $DB->get_field('user', 'id', ['username' => $former], MUST_EXIST);
        $replacementid = (int) $DB->get_field('user', 'id', ['username' => $replacement], MUST_EXIST);
        if (!groups_remove_member($groupid, $formerid) || !groups_add_member($groupid, $replacementid)) {
            throw new RuntimeException('Moodle could not replace the member in the meeting group.');
        }
    }

    /**
     * Передаёт удаление реального элемента курса штатному владельцу Moodle.
     *
     * @param string $name Имя элемента курса.
     * @param string $module Тип элемента курса.
     * @param string $shortname Краткое имя курса.
     * @When /^I delete the Moodle meeting source "([^"]+)" of type "(subsection|smoothlingua)" in "([^"]+)"$/
     */
    public function delete_source(string $name, string $module, string $shortname): void {
        global $DB, $USER;

        $courseid = (int) $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        $instanceid = (int) $DB->get_field($module, 'id', ['course' => $courseid, 'name' => $name], MUST_EXIST);
        $cm = get_coursemodule_from_instance($module, $instanceid, $courseid, false, MUST_EXIST);
        $previoususer = $USER;
        \core\session\manager::set_user(get_admin());
        try {
            formatactions::cm($courseid)->delete((int) $cm->id, true);
        } finally {
            \core\session\manager::set_user($previoususer);
        }
    }

    /**
     * Создаёт отдельное личное событие через Calendar API.
     *
     * @param string $username Имя пользователя.
     * @param string $title Название события.
     * @param string $days Число дней от фиксированной полуночи UTC.
     * @Given /^"([^"]+)" has a personal calendar event "([^"]+)" in (\d+) days$/
     */
    public function create_personal_event(string $username, string $title, string $days): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/calendar/lib.php');
        $userid = (int) $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $date = (new DateTimeImmutable('today UTC'))->modify("+$days days")->setTime(9, 0);
        $event = calendar_event::create((object) [
            'name' => $title,
            'description' => '',
            'format' => FORMAT_HTML,
            'eventtype' => 'user',
            'userid' => $userid,
            'courseid' => 0,
            'groupid' => 0,
            'timestart' => $date->getTimestamp(),
            'timeduration' => 0,
            'visible' => 1,
        ], false);
        if ($event === false) {
            throw new RuntimeException('Moodle could not create the separate personal event.');
        }
    }

    /**
     * Выбирает группу в условии доступности после появления штатного списка.
     *
     * @param string $group Подпись группы в условии доступности.
     * @When /^I select "([^"]+)" in the Moodle meeting group restriction$/
     */
    public function set_group_restriction(string $group): void {
        $label = (new Escaper())->escapeLiteral($group);
        $field = $this->find(
            'xpath',
            "//*[contains(concat(' ', normalize-space(@class), ' '), ' availability_group ')]"
                . "//select[@name='id' and option[normalize-space(.) = $label]]",
        );
        $field->selectOption($group);
    }
}
