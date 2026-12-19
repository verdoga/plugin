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
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Форма личных предпочтений начала и длительности встречи.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_preferences extends moodleform {
    /** @var string Компонент локализации формы. */
    private const string COMPONENT = 'mod_smoothlingua';

    /** Объявляет редактируемые поля с независимой очисткой времени и длительности. */
    protected function definition(): void {
        $form = $this->_form;
        $form->addElement('static', 'intro', '', s(get_string('meetingpreferencesintro', self::COMPONENT)));
        $labels = [
            'hour' => 'meetingpreferenceshour',
            'minute' => 'meetingpreferencesminute',
            'durationmins' => 'meetingpreferencesduration',
        ];
        foreach ($labels as $field => $label) {
            $form->addElement('text', $field, get_string($label, self::COMPONENT), ['inputmode' => 'numeric']);
            $form->setType($field, PARAM_RAW_TRIMMED);
        }
        $this->add_action_buttons();
    }

    /** Заполняет форму при открытии, сохраняя возможность отличить пропущенное поле POST от пустого. */
    public function definition_after_data(): void {
        if ($this->is_submitted()) {
            return;
        }
        /** @var array{startminute:?int,durationmins:?int} $preferences */
        $preferences = $this->_customdata;
        $startminute = $preferences['startminute'];
        $this->_form->setDefaults([
            'hour' => $startminute === null ? '' : sprintf('%02d', intdiv($startminute, 60)),
            'minute' => $startminute === null ? '' : sprintf('%02d', $startminute % 60),
            'durationmins' => $preferences['durationmins'] ?? '',
        ]);
    }

    /**
     * Проверяет полный ввод местного времени и независимую длительность.
     *
     * @param array $data Поля Forms API.
     * @param array $files Файлы Forms API.
     * @return array<string,string> Локализованные ошибки по полям.
     */
    public function validation($data, $files): array {
        $hour = self::decimal($data['hour'] ?? null);
        $minute = self::decimal($data['minute'] ?? null);
        $duration = self::decimal($data['durationmins'] ?? null);
        $hourempty = ($data['hour'] ?? null) === '';
        $minuteempty = ($data['minute'] ?? null) === '';

        $errors = [];
        if ($hourempty !== $minuteempty) {
            $errors[$hourempty ? 'hour' : 'minute'] = get_string('meetingpreferencestimepair', self::COMPONENT);
        }
        if (!$hourempty && ($hour === null || $hour < 0 || $hour > 23)) {
            $errors['hour'] = get_string('meetingpreferencesinvalidhour', self::COMPONENT);
        }
        if (!$minuteempty && ($minute === null || $minute < 0 || $minute > 59)) {
            $errors['minute'] = get_string('meetingpreferencesinvalidminute', self::COMPONENT);
        }
        if (($data['durationmins'] ?? null) !== '' && ($duration === null || !local_time::valid_duration($duration))) {
            $errors['durationmins'] = get_string('meetingpreferencesinvalidduration', self::COMPONENT);
        }
        foreach (array_intersect_key($data, $errors) as $field => $value) {
            if (is_array($value)) {
                // Текстовый контрол при повторном показе принимает только скалярное значение.
                $this->_form->getElement($field)->setValue('');
            }
        }
        return $errors;
    }

    /**
     * Преобразует прошедшие валидацию поля в значения профиля.
     *
     * @param stdClass $data Результат успешного get_data().
     * @return array{startminute:?int,durationmins:?int} Личные значения, включая независимую очистку.
     */
    public static function values(stdClass $data): array {
        $hour = self::decimal($data->hour);
        $minute = self::decimal($data->minute);
        return [
            'startminute' => $hour === null || $minute === null ? null : $hour * 60 + $minute,
            'durationmins' => self::decimal($data->durationmins),
        ];
    }

    /**
     * Читает десятичное целое с ведущими нулями и проверяет представимость в PHP.
     *
     * @param mixed $value Значение формы после штатной очистки.
     * @return int|null Целое, либо отсутствие числа для пустого или неверного значения.
     */
    private static function decimal(mixed $value): ?int {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || !preg_match('/\A[0-9]+\z/', $value)) {
            return null;
        }
        $digits = ltrim($value, '0');
        $canonical = $digits === '' ? '0' : $digits;
        $number = (int) $canonical;
        return (string) $number === $canonical ? $number : null;
    }
}
