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

declare(strict_types=1);

namespace mod_smoothlingua\form;

use moodleform;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Подтверждает защищённый результат предпросмотра речевых настроек.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class assignment_confirm extends moodleform {
    /** Определяет действия по строкам текущего предпросмотра. */
    protected function definition(): void {
        $form = $this->_form;
        $form->addElement('hidden', 'stage', 'confirm');
        $form->setType('stage', PARAM_ALPHA);
        $form->addElement('hidden', 'formtoken', $this->_customdata['token']);
        $form->setType('formtoken', PARAM_ALPHANUM);
        $form->addElement('header', 'waitingchoices', get_string('assignmentconfirmation', 'mod_smoothlingua'));

        $needswait = false;
        $canapply = false;
        foreach ($this->_customdata['preview'] as $row) {
            $canapply = $canapply || ($row['status'] === 'ready' && !empty($row['confirmtoken']));
            if ($row['requireswait'] && $row['status'] === 'skipped') {
                $needswait = true;
                $nodeid = $row['nodeid'];
                $title = $this->_customdata['titles'][$nodeid] ?? get_string('assignmenttargetunavailable', 'mod_smoothlingua');
                $form->addElement(
                    'advcheckbox',
                    "wait[{$nodeid}]",
                    s(get_string('assignmentwaitoptin', 'mod_smoothlingua', $title)),
                );
            }
        }
        if ($needswait) {
            $form->addElement('submit', 'reviewwaiting', get_string('assignmentreviewwaiting', 'mod_smoothlingua'));
        }
        if ($canapply) {
            $form->addElement('submit', 'applychanges', get_string('assignmentapply', 'mod_smoothlingua'));
        }
    }
}
