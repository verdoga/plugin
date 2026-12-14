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

use mod_smoothlingua\local\meeting\local_time;
use moodleform;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Форма явного подтверждения одной команды встречи.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_command extends moodleform {
    /** @var list<string> Поля местного времени и длительности. */
    public const array INTERVAL = ['year', 'month', 'day', 'hour', 'minute', 'durationmins', 'offsetseconds', 'timezoneid'];

    /** @var array<string,list<string>> Точные HTTP-поля действий. */
    public const array FIELDS = [
        'create' => ['courseid', 'cmid', 'nodeid', 'assignmentid'],
        'attach' => ['courseid', 'cmid', 'nodeid', 'assignmentid', 'meetingid', 'proposalid'],
        'accept_time' => ['meetingid', 'proposalid'],
        'counterpropose' => ['meetingid', 'proposalid'],
        'reschedule' => ['meetingid', 'proposalid'],
        'request_cancellation' => ['meetingid', 'proposalid'],
        'accept_cancellation' => ['meetingid', 'proposalid', 'cancelid'],
    ];

    /** Объявляет только поля выбранного сервером действия. */
    protected function definition(): void {
        $data = $this->_customdata;
        $action = $data['action'];
        $this->hidden('action', $action);
        $this->hidden('operationkey', $data['operationkey']);
        foreach (self::FIELDS[$action] as $field) {
            $this->hidden($field, $data['ids'][$field]);
        }
        if (self::has_interval($action)) {
            $this->define_interval($data);
        }
        $this->add_action_buttons(true, get_string('meetingaction_' . $action, 'mod_smoothlingua'));
    }

    /**
     * Проверяет, относится ли действие к вводу интервала.
     *
     * @param string $action Код команды.
     * @return bool Команда получает компоненты локального времени.
     */
    public static function has_interval(string $action): bool {
        return in_array($action, ['create', 'counterpropose', 'reschedule'], true);
    }

    /**
     * Даёт форму для повторного показа ошибок, сохраняя сырые компоненты локального времени.
     *
     * @param array $data Исходные значения, пояс и доступные смещения.
     */
    private function define_interval(array $data): void {
        $form = $this->_form;
        $values = $data['interval'];
        $form->addElement('static', 'zonelabel', get_string('meetingtimezone', 'mod_smoothlingua'), s($data['timezone']));
        $this->hidden('timezoneid', $values['timezoneid']);
        foreach (array_slice(self::INTERVAL, 0, 6) as $field) {
            $form->addElement('text', $field, get_string('meetingfield_' . $field, 'mod_smoothlingua'), ['inputmode' => 'numeric']);
            $form->setType($field, PARAM_RAW);
            $form->setDefault($field, $values[$field] ?? '');
        }
        if (count($data['offsets']) < 2) {
            $this->hidden('offsetseconds', $values['offsetseconds'] ?? '');
            return;
        }
        $options = ['' => get_string('choosedots')];
        foreach ($data['offsets'] as $offset) {
            $options[$offset] = self::offset_text($offset);
        }
        $form->addElement('select', 'offsetseconds', get_string('meetingfield_offsetseconds', 'mod_smoothlingua'), $options);
        $offset = local_time::normalize($values)['fields']['offsetseconds'];
        $form->setDefault('offsetseconds', $offset !== null && isset($options[$offset]) ? $offset : '');
    }

    /**
     * Показывает сообщения рядом с полями, которые должен исправить пользователь.
     *
     * @param array<string,string> $errors Локализованные сообщения формы.
     */
    public function display_errors(array $errors): void {
        foreach ($errors as $field => $message) {
            $this->_form->setElementError($field === 'timezoneid' ? 'zonelabel' : $field, $message);
        }
    }

    /**
     * Сохраняет точное исходное представление для проверки формы перед командой.
     *
     * @param string $name Имя поля.
     * @param int|string $value Значение формы.
     */
    private function hidden(string $name, int|string $value): void {
        $this->_form->addElement('hidden', $name);
        $this->_form->setType($name, PARAM_RAW);
        $this->_form->setDefault($name, $value);
    }

    /**
     * Форматирует смещение с его знаком и точностью.
     *
     * @param int $offset Смещение в секундах.
     * @return string Метка выбора.
     */
    private static function offset_text(int $offset): string {
        $absolute = abs($offset);
        $text = sprintf('UTC%s%02d:%02d', $offset < 0 ? '−' : '+', intdiv($absolute, 3600), intdiv($absolute % 3600, 60));
        return $absolute % 60 === 0 ? $text : $text . sprintf(':%02d', $absolute % 60);
    }
}
