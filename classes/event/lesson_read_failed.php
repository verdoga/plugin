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

namespace mod_smoothlingua\event;

use core\context\course;
use core\context\module;
use core\event\base;

/**
 * Отказ или сбой при чтении урока SmoothLingua.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lesson_read_failed extends base {
    /** @var array<string, list<string>> Допустимые значения обязательных полей диагностики. */
    private const array OTHER_VALUES = [
        'action' => ['page', 'card', 'file', 'assignment', 'speaking'],
        'category' => ['denied', 'operationfailure', 'contentreadfailure'],
        'reason' => [
            'notavailable', 'unpublished', 'changed', 'invalidcontent',
            'providerunavailable', 'providererror', 'invalidwidget', 'fileunavailable',
        ],
        'mode' => ['learner', 'staff'],
    ];

    /** Задаёт классификацию события чтения для журнала Moodle. */
    protected function init(): void {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Принимает только служебные коды и постоянный ID ноды, уже допущенной вызывающей стороной.
     *
     * @throws \coding_exception При неверном контексте, инициаторе или составе диагностики.
     */
    protected function validate_data(): void {
        global $USER;

        parent::validate_data();
        if (!$this->context instanceof module || $this->contextinstanceid <= 0) {
            throw new \coding_exception('Lesson read failures require a module context.');
        }
        $coursecontext = $this->context->get_course_context(false);
        if (!$coursecontext instanceof course || $this->courseid !== $coursecontext->instanceid || $this->userid !== $USER->id
                || $this->objectid !== null || $this->relateduserid !== null) {
            throw new \coding_exception('Lesson read failures require the current user and course context.');
        }

        $other = $this->other;
        if (!is_array($other) || array_diff_key($other, self::OTHER_VALUES + ['nodeid' => null]) !== []) {
            throw new \coding_exception('Invalid lesson read failure diagnostics.');
        }
        foreach (self::OTHER_VALUES as $field => $values) {
            if (!in_array($other[$field] ?? null, $values, true)) {
                throw new \coding_exception('Invalid lesson read failure diagnostics.');
            }
        }
        if (array_key_exists('nodeid', $other) && (!is_int($other['nodeid']) || $other['nodeid'] <= 0)) {
            throw new \coding_exception('Invalid lesson read failure node ID.');
        }
    }

    /** Возвращает название события для отчётов Moodle. */
    public static function get_name(): string {
        return get_string('lessonreadfailed', 'mod_smoothlingua');
    }

    /** Возвращает описание события для журнала. */
    public function get_description(): string {
        return get_string('lessonreadfaileddescription', 'mod_smoothlingua');
    }

    /** Возвращает ссылку на элемент курса по контексту события. */
    public function get_url(): ?\moodle_url {
        $cmid = (int) $this->contextinstanceid;
        if ((int) $this->contextlevel !== module::LEVEL || $cmid <= 0) {
            return null;
        }
        return new \moodle_url('/mod/smoothlingua/view.php', ['id' => $cmid]);
    }

    /**
     * Указывает Moodle сопоставление постоянного ID ноды при восстановлении журнала.
     *
     * @return array{nodeid: array{db: string, restore: string}} Таблица и ключ сопоставления.
     */
    public static function get_other_mapping(): array {
        return ['nodeid' => ['db' => 'smoothlingua_node', 'restore' => 'smoothlingua_node']];
    }
}
