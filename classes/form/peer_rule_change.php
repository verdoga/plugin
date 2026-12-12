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
 * Отправляет изменение одного локального правила из таблицы пар.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class peer_rule_change extends moodleform {
    /**
     * Различает формы группы в списке правил и в подборе пар.
     *
     * @return string Маркер формы Moodle.
     */
    protected function get_form_identifier(): string {
        return parent::get_form_identifier() . '_' . $this->_customdata['placement'] . '_' . $this->_customdata['groupid'];
    }

    /** Определяет защищённые поля формы и допустимые кнопки действия. */
    protected function definition(): void {
        $form = $this->_form;
        $form->addElement('hidden', 'groupid', $this->_customdata['groupid']);
        $form->setType('groupid', PARAM_INT);
        $form->addElement('hidden', 'placement', $this->_customdata['placement']);
        $form->setType('placement', PARAM_ALPHA);
        $form->addElement('hidden', 'expected', $this->_customdata['expected']);
        $form->setType('expected', PARAM_ALPHANUMEXT);

        $actions = [];
        foreach ($this->_customdata['actions'] as $action) {
            $label = get_string('peer_action_' . $action, 'mod_smoothlingua');
            $actions[] = $form->createElement('submit', $action, $label, [
                'aria-label' => get_string('peer_group_action', 'mod_smoothlingua', (object) [
                    'action' => $label,
                    'group' => $this->_customdata['groupname'],
                ]),
            ]);
        }
        $form->addGroup($actions, 'actions', '', [' '], false);
    }
}
