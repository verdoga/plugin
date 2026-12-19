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
 * Форма настроек элемента курса SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/moodleform_mod.php');

/**
 * Открывает настройки импортированного урока через штатную форму элемента курса.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mod_smoothlingua_mod_form extends moodleform_mod {
    /** Объявляет настройки существующего элемента или приглашение к импорту при ручном добавлении. */
    protected function definition(): void {
        global $CFG;

        $mform = $this->_form;
        if ($this->get_coursemodule() === null) {
            $mform->addElement('static', 'importrequired', '', s(get_string('manualcreationdisabled', 'mod_smoothlingua')));
            if (has_all_capabilities(['moodle/site:config', 'mod/smoothlingua:import'], context_system::instance())) {
                $url = new moodle_url('/mod/smoothlingua/import.php');
                $link = html_writer::link($url, s(get_string('importnewcourse', 'mod_smoothlingua')));
                $mform->addElement('static', 'importlink', '', $link);
            }
            $this->standard_hidden_coursemodule_elements();
            $mform->addElement('cancel');
            return;
        }

        $mform->addElement('header', 'general', get_string('general', 'form'));
        $mform->addElement('text', 'name', get_string('name'), ['size' => 48]);
        $mform->setType('name', !empty($CFG->formatstringstriptags) ? PARAM_TEXT : PARAM_CLEANHTML);
        $mform->addRule('name', get_string('required'), 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255);
        $this->standard_intro_elements();
        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    /**
     * Добавляет условие выполнения обязательных заданий к штатным настройкам Moodle.
     *
     * @return list<string> Имена добавленных элементов формы.
     */
    #[\Override]
    public function add_completion_rules(): array {
        $name = 'completionalltasks' . $this->get_suffix();
        $this->_form->addElement('advcheckbox', $name, '', get_string('completionalltasks', 'mod_smoothlingua'));
        return [$name];
    }

    /**
     * Определяет, выбрано ли собственное правило в текущей форме Moodle.
     *
     * @param array $data Отправленные поля Moodle.
     * @return bool Собственное условие выбрано.
     */
    #[\Override]
    public function completion_rule_enabled($data): bool {
        return !empty($data['completionalltasks' . $this->get_suffix()]);
    }

    /**
     * Сбрасывает собственное правило при смене способа отслеживания в разблокированной форме.
     *
     * @param stdClass $data Отправленные поля Moodle.
     */
    #[\Override]
    public function data_postprocessing($data): void {
        parent::data_postprocessing($data);

        $suffix = $this->get_suffix();
        $tracking = (int) ($data->{'completion' . $suffix} ?? COMPLETION_TRACKING_NONE);
        if (!empty($data->completionunlocked) && $tracking !== COMPLETION_TRACKING_AUTOMATIC) {
            $data->{'completionalltasks' . $suffix} = 0;
        }
    }

    /**
     * Запрещает ручное добавление даже при отправке данных в обход интерфейса.
     *
     * @param array $data Отправленные поля Moodle.
     * @param array $files Отправленные файлы Moodle.
     * @return array Ошибки по именам полей формы.
     */
    public function validation($data, $files): array {
        if ($this->get_coursemodule() === null) {
            return ['importrequired' => get_string('manualcreationdisabled', 'mod_smoothlingua')];
        }

        return parent::validation($data, $files);
    }
}
