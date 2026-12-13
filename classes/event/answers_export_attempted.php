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
 * Запуск или итог операции экспорта ответов.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class answers_export_attempted extends base {
    /** @var list<string> Допустимые стадии и исходы экспорта. */
    private const array RESULTS = ['started', 'delivered', 'empty', 'invalid', 'denied', 'stale', 'failed'];

    /** Задаёт классификацию чтения и таблицу экземпляров урока. */
    protected function init(): void {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'smoothlingua';
    }

    /**
     * Принимает только служебные коды, число блоков и проверенные постоянные ID.
     *
     * @throws \coding_exception При неверном контексте, инициаторе или параметрах события.
     */
    protected function validate_data(): void {
        global $USER;

        parent::validate_data();
        if (!$this->context instanceof module || $this->contextinstanceid <= 0) {
            throw new \coding_exception('Answers export events require a module context.');
        }
        $coursecontext = $this->context->get_course_context(false);
        if (!$coursecontext instanceof course || $this->courseid !== $coursecontext->instanceid || $this->userid !== $USER->id
                || !is_int($this->objectid) || $this->objectid <= 0 || $this->relateduserid !== null) {
            throw new \coding_exception('Answers export events require the current user, course and activity instance.');
        }

        $other = $this->other;
        $fields = ['scope' => true, 'blocks' => true, 'result' => true, 'lessonid' => true, 'nodeid' => true];
        if (!is_array($other) || array_diff_key($other, $fields) !== []) {
            throw new \coding_exception('Invalid answers export event details.');
        }
        $scope = $other['scope'] ?? null;
        $blocks = $other['blocks'] ?? null;
        $result = $other['result'] ?? null;
        if (!in_array($scope, ['task', 'lesson', 'unknown'], true) || !in_array($result, self::RESULTS, true)
                || !is_int($blocks) || $blocks < 0 || (($result === 'delivered') !== ($blocks > 0))
                || ($scope === 'unknown' && $result !== 'invalid')
                || ($scope !== 'task' && array_key_exists('nodeid', $other))) {
            throw new \coding_exception('Invalid answers export event details.');
        }
        foreach (['lessonid', 'nodeid'] as $id) {
            if (array_key_exists($id, $other) && (!is_int($other[$id]) || $other[$id] <= 0)) {
                throw new \coding_exception('Invalid answers export event ID.');
            }
        }
    }

    /** Возвращает название события для отчётов Moodle. */
    public static function get_name(): string {
        return get_string('answersexportattempted', 'mod_smoothlingua');
    }

    /** Возвращает описание события без пользовательских данных экспорта. */
    public function get_description(): string {
        return get_string('answersexportattempteddescription', 'mod_smoothlingua');
    }

    /** Возвращает ссылку на элемент курса по контексту события. */
    public function get_url(): ?\moodle_url {
        $cmid = (int) $this->contextinstanceid;
        if ((int) $this->contextlevel !== module::LEVEL || $cmid <= 0) {
            return null;
        }
        return new \moodle_url('/mod/smoothlingua/view.php', ['id' => $cmid]);
    }

    /** Возвращает сопоставление экземпляра при восстановлении журнала. */
    public static function get_objectid_mapping(): array {
        return ['db' => 'smoothlingua', 'restore' => 'smoothlingua'];
    }

    /** Возвращает сопоставления постоянных ID при восстановлении журнала. */
    public static function get_other_mapping(): array {
        return [
            'lessonid' => ['db' => 'smoothlingua_lesson', 'restore' => 'smoothlingua_lesson'],
            'nodeid' => ['db' => 'smoothlingua_node', 'restore' => 'smoothlingua_node'],
        ];
    }
}
