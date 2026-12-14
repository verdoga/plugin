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

use core\context\coursecat;
use core_course\constants;
use core_text;
use moodleform;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Показывает серверные варианты выбора для задания импорта и проверяет форму подтверждения.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @phpstan-type Option array{id:int,title:string,categorypath:?string,shortname:?string,parenttitle:?string,categoryvisible?:bool}
 * @phpstan-type Pending array{importid:int,type:'course'|'createcourse'|'root'|'scope',choiceversion:int,
 *     planscopeid:?int,defaultshortname:?string,defaultvisible:?bool,options:list<Option>,afterchoiceid:int,
 *     nextafterchoiceid:?int}
 */
final class choice_form extends moodleform {
    /** @var array Поля и типы Moodle для каждого вида решения. */
    private const array CHOICE_FIELDS = [
        'course' => ['courseid' => PARAM_INT],
        'createcourse' => ['categoryid' => PARAM_INT, 'shortname' => PARAM_TEXT, 'visible' => PARAM_BOOL],
        'root' => ['sectionid' => PARAM_INT],
        'scope' => ['planscopeid' => PARAM_INT, 'sectionid' => PARAM_INT],
    ];

    /**
     * Строит отображаемую форму либо принимает POST для проверки под блокировкой задания.
     */
    protected function definition(): void {
        /** @var Pending|array{importid:int,submission:true} $pending */
        $pending = $this->_customdata;
        $this->add_hidden('importid', PARAM_INT, $pending['importid']);
        $this->add_hidden('choiceversion', PARAM_INT, $pending['choiceversion'] ?? null);
        $this->add_hidden('type', PARAM_ALPHA, $pending['type'] ?? null);
        if ($pending['submission'] ?? false) {
            $this->define_submission();
            return;
        }

        $type = $pending['type'];
        if ($type === 'scope') {
            $this->add_hidden('planscopeid', PARAM_INT, $pending['planscopeid']);
        }
        $this->define_options($type, $pending['options']);
        if ($type === 'createcourse') {
            $this->define_creation($pending);
        }
        $label = $type === 'createcourse' ? 'importconfirmcreatecourse' : 'importconfirmchoice';
        $this->add_action_buttons(false, get_string($label, 'mod_smoothlingua'));
    }

    /**
     * Принимает данные предыдущей формы, даже если изменились ожидание или страница кандидатов.
     */
    private function define_submission(): void {
        $input = $this->_ajaxformdata ?? $_POST;
        $type = $input['type'] ?? null;
        if (!is_string($type)) {
            return;
        }
        // Select Moodle теряет ID, отсутствующие в новом списке. Актуальность проверяет choices::submit.
        foreach (self::CHOICE_FIELDS[$type] ?? [] as $field => $paramtype) {
            $this->add_hidden($field, $paramtype, $field === 'visible' ? 0 : null);
        }
    }

    /**
     * Объявляет скрытое поле и его значение для отображаемой формы.
     *
     * @param string $name Имя поля.
     * @param string $paramtype Тип параметра Moodle.
     * @param int|string|null $default Начальное значение.
     */
    private function add_hidden(string $name, string $paramtype, int|string|null $default): void {
        $this->_form->addElement('hidden', $name);
        $this->_form->setType($name, $paramtype);
        if ($default !== null) {
            $this->_form->setDefault($name, $default);
        }
    }

    /**
     * Добавляет поле выбора из текущей страницы разрешённых ресурсов.
     *
     * @param string $type Вид ожидаемого решения.
     * @param list<Option> $options Серверные варианты в порядке идентификаторов.
     */
    private function define_options(string $type, array $options): void {
        [$field, $label] = match ($type) {
            'course' => ['courseid', 'importcourse'],
            'createcourse' => ['categoryid', 'importcoursecategory'],
            'root', 'scope' => ['sectionid', 'importsection'],
        };
        $labels = ['' => get_string('choosedots')];
        foreach ($options as $option) {
            $title = $option['title'];
            $path = $option['categorypath'];
            $parent = $option['parenttitle'];
            $labels[$option['id']] = s(match ($type) {
                'course' => ($path === null ? '' : $path . ' / ') . $title . ' (' . $option['shortname'] . ')',
                'createcourse' => $path ?? $title,
                'root', 'scope' => ($parent === null ? '' : $parent . ' / ') . $title . ' (#' . $option['id'] . ')',
            });
        }
        $this->_form->addElement('select', $field, get_string($label, 'mod_smoothlingua'), $labels);
        $this->_form->setType($field, PARAM_INT);
        $this->_form->addRule($field, get_string('required'), 'required', null, 'client');
    }

    /**
     * Добавляет имя курса и ограничивает запрос видимости правами выбранной категории.
     *
     * @param Pending $pending Текущее серверное ожидание создания курса.
     */
    private function define_creation(array $pending): void {
        $this->_form->addElement('text', 'shortname', get_string('importcourseshortname', 'mod_smoothlingua'));
        $this->_form->setType('shortname', PARAM_TEXT);
        $this->_form->setDefault('shortname', $pending['defaultshortname'] ?? '');
        $this->_form->addRule('shortname', get_string('required'), 'required', null, 'client');

        $hiddenonly = [];
        foreach ($pending['options'] as $option) {
            $context = ($option['categoryvisible'] ?? false) ? coursecat::instance($option['id'], IGNORE_MISSING) : false;
            if ($context === false || !guess_if_creator_will_have_course_capability('moodle/course:visibility', $context)) {
                $hiddenonly[] = $option['id'];
            }
        }
        if (count($hiddenonly) === count($pending['options'])) {
            $this->add_hidden('visible', PARAM_BOOL, 0);
            return;
        }
        $this->_form->addElement('selectyesno', 'visible', get_string('importcoursevisible', 'mod_smoothlingua'));
        $this->_form->setType('visible', PARAM_BOOL);
        $this->_form->setDefault('visible', (int) $pending['defaultvisible']);
        $this->_form->disabledIf('visible', 'categoryid', 'in', ['', ...$hiddenonly]);
    }

    /**
     * Проверяет поля запроса до обращения к операции подтверждения.
     *
     * @param array $data Значения, очищенные Moodle Forms API.
     * @param array $files Файлы формы.
     * @return array<string,string> Локализованные ошибки полей.
     */
    public function validation($data, $files): array {
        $input = $this->_ajaxformdata ?? ($_POST ?: $data);
        $invalid = get_string('invaliddata', 'error');
        $type = $input['type'] ?? null;
        if (!is_string($type) || !isset(self::CHOICE_FIELDS[$type]) || ($data['type'] ?? null) !== $type) {
            return ['type' => $invalid];
        }
        $errors = [];
        $fields = ['importid' => PARAM_INT, 'choiceversion' => PARAM_INT] + self::CHOICE_FIELDS[$type];
        foreach ($fields as $field => $paramtype) {
            $value = $data[$field] ?? null;
            // Отключённое поле видимости не отправляется и означает скрытый курс.
            $raw = $input[$field] ?? ($field === 'visible' ? 0 : null);
            $error = match ($paramtype) {
                PARAM_TEXT => $this->shortname_error($raw, $value),
                PARAM_BOOL => in_array($raw, [0, 1, '0', '1', false, true], true) ? null : $invalid,
                PARAM_INT => $this->valid_id($raw, $value) ? null : $invalid,
            };
            if ($error !== null) {
                $errors[$field] = $error;
            }
        }
        if (($data['importid'] ?? null) !== $this->_customdata['importid']) {
            $errors['importid'] = $invalid;
        }
        return $errors;
    }

    /**
     * Отсекает значения, которые стали положительным ID только после очистки Moodle.
     *
     * @param mixed $raw Входное значение.
     * @param mixed $value Значение после обработки формы.
     * @return bool Корректность идентификатора.
     */
    private function valid_id(mixed $raw, mixed $value): bool {
        return (is_int($raw) || is_string($raw)) && (int) $raw > 0 && (string) (int) $raw === (string) $raw
            && (is_int($value) || is_string($value)) && (string) $value === (string) $raw;
    }

    /**
     * Проверяет короткое имя по Unicode-ограничению Moodle.
     *
     * @param mixed $raw Входное значение.
     * @param mixed $value Значение после обработки формы.
     * @return string|null Причина отказа либо отсутствие ошибки.
     */
    private function shortname_error(mixed $raw, mixed $value): ?string {
        if (!is_string($value) || $value !== $raw || str_contains($value, "\0")) {
            return get_string('invaliddata', 'error');
        }
        if (trim($value) === '') {
            return get_string('required');
        }
        $limit = constants::SHORTNAME_MAXIMUM_LENGTH;
        if (core_text::strlen($value) > $limit) {
            return get_string('maximumchars', 'moodle', $limit);
        }
        return null;
    }
}
