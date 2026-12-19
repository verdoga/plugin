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

use core_course\constants;
use core_text;
use moodleform;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Принимает решение о цели или размещении и преобразует его в канонический ответ.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class choice_form extends moodleform {
    /** @var array<string,array<string,string>> Поля каждого вида решения. */
    private const array FIELDS = [
        'course' => ['courseid' => PARAM_INT, 'visible' => PARAM_ALPHANUM],
        'createcourse' => [
            'categoryid' => PARAM_INT, 'fullname' => PARAM_TEXT, 'shortname' => PARAM_TEXT,
            'visible' => PARAM_ALPHANUM, 'summary_editor' => PARAM_RAW,
        ],
        'root' => ['sectionid' => PARAM_INT],
        'scope' => ['planscopeid' => PARAM_INT, 'sectionid' => PARAM_INT],
    ];

    /** @var array<string,string> Ошибки последней проверки формы. */
    private array $errors = [];

    /**
     * Различает две формы выбора цели на одной странице.
     *
     * @return string Идентификатор Moodle Forms.
     */
    protected function get_form_identifier(): string {
        return parent::get_form_identifier() . ($this->_customdata['marker'] ?? '');
    }

    /** Объявляет поля отображаемой формы или принимает ранее показанный POST. */
    protected function definition(): void {
        $pending = $this->_customdata;
        $input = $this->_ajaxformdata ?? $_POST;
        $type = $pending['type'] ?? $input['type'] ?? '';
        $types = $pending['types'] ?? array_keys(self::FIELDS);
        $type = is_string($type) && in_array($type, $types, true) ? $type : '';
        $this->add_hidden('importid', PARAM_INT, $pending['importid']);
        $this->add_hidden('choiceversion', PARAM_INT, $pending['choiceversion'] ?? null);
        $this->add_hidden('type', PARAM_ALPHA, $type);

        if ($pending['submission'] ?? false) {
            // Допуск ID и версии проверяется службой. Списки Moodle не сохраняют ушедшие из выдачи ID.
            foreach (self::FIELDS[$type] ?? [] as $field => $param) {
                if ($field !== 'summary_editor') {
                    $this->add_hidden($field, $param);
                }
            }
            return;
        }
        match ($type) {
            'course' => $this->define_existing($pending),
            'createcourse' => $this->define_creation($pending),
            'root', 'scope' => $this->define_placement($pending),
        };
        $label = $type === 'createcourse' ? 'importconfirmcreatecourse' : 'importconfirmchoice';
        $this->add_action_buttons(false, get_string($label, 'mod_smoothlingua'));
    }

    /**
     * Объявляет скрытое поле формы.
     *
     * @param string $name Имя.
     * @param string $type Тип Moodle.
     * @param int|string|null $default Начальное значение.
     */
    private function add_hidden(string $name, string $type, int|string|null $default = null): void {
        $this->_form->addElement('hidden', $name);
        $this->_form->setType($name, $type);
        if ($default !== null) {
            $this->_form->setDefault($name, $default);
        }
    }

    /**
     * Выводит доступные курсы с их текущей видимостью.
     *
     * @param array $pending Поля текущей страницы результатов.
     */
    private function define_existing(array $pending): void {
        $mform = $this->_form;
        $labels = ['' => get_string('choosedots')];
        $keep = [''];
        $component = 'mod_smoothlingua';
        foreach ($pending['options'] as $option) {
            $path = $option['categorypath'] === '' ? '' : $option['categorypath'] . ' / ';
            $status = get_string($option['visible'] ? 'importcourseshown' : 'importcoursehidden', $component);
            $courseid = $option['courseid'];
            $label = $path . $option['fullname'] . ' (' . $option['shortname'] . ') — ' . $status;
            if ($option['exact'] && $pending['coursesearch'] !== '') {
                $label .= ' (' . get_string('importcoursematch', $component) . ')';
            }
            $labels[$courseid] = s($label);
            if (!$option['canchangevisibility']) {
                $keep[] = (string) $courseid;
            }
        }
        $this->add_select('courseid', get_string('importtargetcourse', $component), $labels);
        if (
            $pending['coursesearch'] === '' && $pending['afterchoiceid'] === 0 && $pending['nextafterchoiceid'] === null
            && count($pending['options']) === 1
        ) {
            $mform->setDefault('courseid', $pending['options'][0]['courseid']);
        }

        $states = ['keep' => get_string('importvisibilitykeep', $component)];
        if (count($keep) < count($labels)) {
            $states += [0 => get_string('hide'), 1 => get_string('show')];
        }
        $mform->addElement('select', 'visible', get_string('coursevisibility'), $states);
        $mform->setType('visible', PARAM_ALPHANUM);
        $mform->setDefault('visible', 'keep');
        if (count($states) > 1) {
            $mform->disabledIf('visible', 'courseid', 'in', $keep);
        }
    }

    /**
     * Выводит редактор для разрешённой категории и нативные параметры нового курса.
     *
     * @param array $pending Данные создания курса и опции редактора проверенной категории.
     */
    private function define_creation(array $pending): void {
        $mform = $this->_form;
        $this->add_hidden('categoryid', PARAM_INT, $pending['categoryid']);
        foreach (['fullname' => 'fullnamecourse', 'shortname' => 'shortnamecourse'] as $field => $label) {
            $mform->addElement('text', $field, get_string($label));
            $mform->setType($field, PARAM_TEXT);
            $mform->setDefault($field, $pending['default' . $field]);
            $mform->addRule($field, get_string('required'), 'required', null, 'client');
        }
        $states = [0 => get_string('hide')];
        if ($pending['canshow']) {
            $states[1] = get_string('show');
        } else {
            $mform->addElement('static', 'visibilityrestriction', '', get_string('importvisibilityhiddenonly', 'mod_smoothlingua'));
        }
        $mform->addElement('select', 'visible', get_string('coursevisibility'), $states);
        $mform->setType('visible', PARAM_ALPHANUM);
        $mform->setDefault('visible', (int) ($pending['canshow'] && $pending['defaultvisible']));
        $mform->addElement('editor', 'summary_editor', get_string('coursesummary'), null, $pending['editoroptions']);
        $mform->addHelpButton('summary_editor', 'coursesummary');
        $mform->setType('summary_editor', PARAM_RAW);
    }

    /**
     * Выводит варианты обычного или делегированного раздела.
     *
     * @param array $pending Варианты размещения.
     */
    private function define_placement(array $pending): void {
        if ($pending['type'] === 'scope') {
            $this->add_hidden('planscopeid', PARAM_INT, $pending['planscopeid']);
        }
        $labels = ['' => get_string('choosedots')];
        foreach ($pending['options'] as $option) {
            $parent = $option['parenttitle'] === null ? '' : $option['parenttitle'] . ' / ';
            $labels[$option['id']] = s($parent . $option['title'] . ' (#' . $option['id'] . ')');
        }
        $this->add_select('sectionid', get_string('importsection', 'mod_smoothlingua'), $labels);
    }

    /**
     * Добавляет обязательный выбор ID.
     *
     * @param string $field Имя поля.
     * @param string $label Подпись.
     * @param array $labels Варианты.
     */
    private function add_select(string $field, string $label, array $labels): void {
        $this->_form->addElement('select', $field, $label, $labels);
        $this->_form->setType($field, PARAM_INT);
        $this->_form->addRule($field, get_string('required'), 'required', null, 'client');
    }

    /**
     * Проверяет исходные значения до нормализации DTO.
     *
     * @param array $data Данные Moodle Forms.
     * @param array $files Файлы формы.
     * @return array<string,string> Ошибки полей.
     */
    public function validation($data, $files): array {
        $input = $this->_ajaxformdata ?? ($_POST ?: $data);
        $invalid = get_string('invaliddata', 'error');
        $type = $input['type'] ?? null;
        $types = $this->_customdata['types'] ?? array_keys(self::FIELDS);
        if (!is_string($type) || !in_array($type, $types, true) || ($data['type'] ?? null) !== $type) {
            return $this->errors = ['type' => $invalid];
        }
        $fields = ['importid' => PARAM_INT, 'choiceversion' => PARAM_INT] + self::FIELDS[$type];
        $errors = [];
        foreach ($fields as $field => $param) {
            $raw = $input[$field] ?? null;
            $error = match ($param) {
                PARAM_INT => self::positive_int($raw) ? null : $invalid,
                PARAM_TEXT => self::name_error($field, $raw, $data[$field] ?? null),
                PARAM_ALPHANUM => self::valid_visibility($input, $type) ? null : $invalid,
                PARAM_RAW => self::editor_input($raw) === null ? $invalid : null,
            };
            if ($error !== null) {
                $errors[$field] = $error;
            }
        }
        if ((int) ($data['importid'] ?? 0) !== $this->_customdata['importid']) {
            $errors['importid'] = $invalid;
        }
        foreach (['courseid', 'categoryid', 'fullname', 'shortname', 'visible', 'summary_editor', 'planscopeid', 'sectionid'] as $key) {
            if (array_key_exists($key, $input) && !array_key_exists($key, $fields)) {
                $errors['type'] = $invalid;
            }
        }
        $foreignfields = ['summary', 'summaryformat', 'summarytrust', 'contextid', 'filearea', 'component', 'itemid'];
        if (array_intersect($foreignfields, array_keys($input))) {
            $errors['type'] = $invalid;
        }
        return $this->errors = $errors;
    }

    /**
     * Возвращает проверенные версию и команду, включая явный null для сохранения видимости.
     *
     * @return array{choiceversion:int,choice:array}|null Нормализованный ответ.
     */
    public function get_choice(): ?array {
        $data = $this->get_data();
        if ($data === null) {
            return null;
        }
        $input = $this->_ajaxformdata ?? $_POST;
        $values = match ($data->type) {
            'course' => [
                'courseid' => (int) $input['courseid'],
                'visible' => match ((string) ($input['visible'] ?? 'keep')) {
                    'keep' => null,
                    '0' => false,
                    '1' => true,
                },
            ],
            'createcourse' => [
                'categoryid' => (int) $input['categoryid'],
                'fullname' => $data->fullname,
                'shortname' => $data->shortname,
                'visible' => (string) ($input['visible'] ?? '0') === '1',
                'summaryeditor' => self::editor_input($input['summary_editor']),
            ],
            'root' => ['sectionid' => (int) $input['sectionid']],
            'scope' => ['planscopeid' => (int) $input['planscopeid'], 'sectionid' => (int) $input['sectionid']],
        };
        return ['choiceversion' => (int) $data->choiceversion, 'choice' => ['type' => $data->type] + $values];
    }

    /**
     * Возвращает ошибки не принятого Forms API ответа.
     *
     * @return array<string,string> Ошибки полей.
     */
    public function errors(): array {
        return $this->errors;
    }

    /**
     * Устанавливает ошибки у полей отрисовываемой формы.
     *
     * @param array<string,string> $errors Ошибки полей.
     */
    public function show_errors(array $errors): void {
        foreach ($errors as $field => $message) {
            $this->_form->setElementError($field, $message);
        }
    }

    /**
     * Проверяет форму объекта редактора без просмотра файлов принятого черновика.
     *
     * @param mixed $input Неочищенные значения редактора.
     * @return array{text:string,format:int,itemid:int}|null Поля редактора.
     */
    public static function editor_input(mixed $input): ?array {
        if (!is_array($input) || count($input) !== 3 || !is_string($input['text'] ?? null)
                || str_contains($input['text'], "\0") || !mb_check_encoding($input['text'], 'UTF-8')
                || !self::positive_int($input['itemid'] ?? null)) {
            return null;
        }
        $format = $input['format'] ?? null;
        $formats = [FORMAT_MOODLE, FORMAT_HTML, FORMAT_PLAIN, FORMAT_MARKDOWN];
        if (!in_array($format, [...$formats, ...array_map('intval', $formats)], true)) {
            return null;
        }
        return ['text' => $input['text'], 'format' => (int) $format, 'itemid' => (int) $input['itemid']];
    }

    /**
     * Проверяет точное представление положительного ID.
     *
     * @param mixed $value Неочищенное значение.
     * @return bool Допустимое целое.
     */
    private static function positive_int(mixed $value): bool {
        return (is_int($value) || is_string($value)) && (int) $value > 0
            && (string) $value === (string) (int) $value;
    }

    /**
     * Проверяет токен видимости. Отсутствует у отключённого поля.
     *
     * @param array $input Данные POST.
     * @param string $type Вид выбора.
     * @return bool Допустимое значение.
     */
    private static function valid_visibility(array $input, string $type): bool {
        $allowed = [0, 1, '0', '1'];
        if ($type === 'course') {
            $allowed[] = 'keep';
        }
        return !array_key_exists('visible', $input) || in_array($input['visible'], $allowed, true);
    }

    /**
     * Применяет ограничения нативных полей имени курса.
     *
     * @param string $field Поле полного или краткого имени.
     * @param mixed $raw Неочищенное имя.
     * @param mixed $value Имя после Forms API.
     * @return string|null Ошибка либо допустимое имя.
     */
    private static function name_error(string $field, mixed $raw, mixed $value): ?string {
        if (!is_string($value) || $value !== $raw || str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')) {
            return get_string('invaliddata', 'error');
        }
        if (trim($value) === '') {
            return get_string($field === 'fullname' ? 'missingfullname' : 'missingshortname');
        }
        $limit = $field === 'fullname' ? constants::FULLNAME_MAXIMUM_LENGTH : constants::SHORTNAME_MAXIMUM_LENGTH;
        return core_text::strlen($value) > $limit ? get_string('maximumchars', 'moodle', $limit) : null;
    }
}
