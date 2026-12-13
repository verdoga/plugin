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
 * Форма подтверждения одной загруженной позиции ручной проверки.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class review_confirmation extends moodleform {
    /** Объявляет исходный ключ позиции и необязательный комментарий. */
    protected function definition(): void {
        $component = 'mod_smoothlingua';
        $form = $this->_form;
        $form->addElement('hidden', 'operationkey', $this->_customdata['operationkey'] ?? null);
        $form->setType('operationkey', PARAM_RAW);
        $form->addElement('textarea', 'comment', get_string('reviewcomment', $component), ['rows' => 5, 'cols' => 55]);
        $form->setType('comment', PARAM_RAW);
        $this->add_action_buttons(true, get_string('reviewconfirm', $component));
    }
}
