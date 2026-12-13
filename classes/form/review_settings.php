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

namespace mod_smoothlingua\form;

use moodleform;

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Независимые режимы ручной проверки курса и их ранее прочитанные значения.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class review_settings extends moodleform {
    /** Объявляет переключатели и исходные значения для сверки при сохранении. */
    protected function definition(): void {
        $component = 'mod_smoothlingua';
        $form = $this->_form;
        foreach (['peer', 'teacher'] as $stage) {
            $field = $stage . 'reviewenabled';
            $enabled = $this->_customdata[$field] ?? false;
            $form->addElement('checkbox', $field, get_string('reviewenable' . $stage, $component));
            $form->setDefault($field, $enabled);
            $form->addElement('hidden', 'expected' . $field, $enabled ? '1' : '0');
            $form->setType('expected' . $field, PARAM_RAW);
        }
        $this->add_action_buttons(false, get_string('savechanges'));
    }
}
