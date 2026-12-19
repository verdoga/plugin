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
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Форма личных настроек плеера уроков.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class player_preferences extends moodleform {
    /** @var string Компонент языковых строк формы. */
    private const string COMPONENT = 'mod_smoothlingua';

    /** @var list<string> Независимые флажки профиля в порядке отображения. */
    private const array FLAGS = ['hidecompleted', 'autoexpand', 'expandmedia', 'subtitles'];

    /** @var array<string,string> Режимы навигации и подписи вариантов. */
    private const array MODES = [
        'contents' => 'playernavigationcontents',
        'panel' => 'playernavigationpanel',
    ];

    /** Добавляет четыре флажка и отдельный одиночный выбор режима. */
    protected function definition(): void {
        $form = $this->_form;
        foreach (self::FLAGS as $flag) {
            $form->addElement('advcheckbox', $flag, get_string('player' . $flag, self::COMPONENT), '', null, [0, 1]);
            $form->setType($flag, PARAM_RAW);
            $form->setDefault($flag, (int) (($this->_customdata[$flag] ?? false) === true));
        }

        $modes = [];
        foreach (self::MODES as $value => $label) {
            $modes[$value] = get_string($label, self::COMPONENT);
        }
        $form->addElement('select', 'navigationmode', get_string('playernavigationmode', self::COMPONENT), $modes);
        $form->setType('navigationmode', PARAM_RAW);
        $mode = $this->_customdata['navigation'] ?? null;
        $form->setDefault('navigationmode', is_string($mode) && isset(self::MODES[$mode]) ? $mode : 'contents');

        $this->add_action_buttons();
    }

    /** Оставляет вложенный массив невалидным, но в форме, которую может обработать select. */
    public function definition_after_data(): void {
        $mode = $this->_form->getSubmitValue('navigationmode');
        if (is_array($mode) && array_filter($mode, 'is_array') !== []) {
            // Moodle приводит каждый элемент списка к строке ещё до вызова validation().
            $submission = $this->_form->getSubmitValues();
            $submission['navigationmode'] = [];
            $this->_form->updateSubmission($submission, []);
        }
    }

    /**
     * Проверяет значения, реально отправленные всеми элементами управления.
     *
     * @param array $data Поля Forms API.
     * @param array $files Файлы Forms API.
     * @return array<string,string> Локализованные ошибки по полям.
     */
    public function validation($data, $files): array {
        $errors = [];
        foreach (self::FLAGS as $flag) {
            $value = $_POST[$flag] ?? null;
            if (!in_array($value, ['0', '1', 0, 1], true) || ($data[$flag] ?? null) !== $value) {
                $errors[$flag] = get_string('invaliddata', 'error');
            }
        }

        // Одиночный select может отбросить лишние значения или подставить исходный режим.
        $mode = $this->_form->getSubmitValue('navigationmode');
        $element = $this->_form->getElement('navigationmode');
        if (
            !is_string($mode)
            || !isset(self::MODES[$mode])
            || $mode !== ($_POST['navigationmode'] ?? null)
            || $mode !== ($data['navigationmode'] ?? null)
            || $element->isFrozen()
            || $element->getAttribute('disabled') !== null
        ) {
            $errors['navigationmode'] = get_string('invalidnavigationmode', self::COMPONENT);
        }
        return $errors;
    }

    /**
     * Возвращает значения профиля после успешной валидации формы.
     *
     * @param stdClass $data Результат успешного get_data().
     * @return array{hidecompleted:bool,autoexpand:bool,expandmedia:bool,subtitles:bool,navigation:string}
     */
    public static function values(stdClass $data): array {
        $values = [];
        foreach (self::FLAGS as $flag) {
            $values[$flag] = $data->$flag === '1' || $data->$flag === 1;
        }
        $values['navigation'] = $data->navigationmode;
        return $values;
    }
}
