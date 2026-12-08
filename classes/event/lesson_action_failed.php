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
 * Окончательный отказ или сбой при выполнении команды плеера.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lesson_action_failed extends base {
    /** @var list<string> Безопасные коды исхода для журнала. */
    public const array REASONS = [
        'invalidrequest', 'invalidsesskey', 'accessdenied', 'viewexpired', 'lessonchanged', 'workchanged',
        'requestconflict', 'lessonreimportrequired', 'invalidcontentlink', 'temporarilyunavailable', 'inputrejected',
    ];

    /** @var array<string,list<string>> Допустимые значения диагностики. */
    private const array OTHER_VALUES = [
        'action' => ['check', 'submit', 'nextstep', 'redostep', 'redo', 'unknown'],
        'stage' => ['moodle', 'session', 'request', 'scope', 'action', 'render'],
        'kind' => ['requesterror', 'denied', 'conflict', 'lessonerror', 'busy'],
        'reason' => self::REASONS,
        'mode' => ['learner', 'preview', 'readonly'],
    ];

    /** Задаёт классификацию отказа в действии без записи учебной истории. */
    protected function init(): void {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Проверяет привязку события и закрытый набор кодов без контекста просмотра и ввода.
     *
     * @throws \coding_exception При недопустимой диагностике или привязке.
     */
    protected function validate_data(): void {
        global $USER;

        parent::validate_data();
        if (!$this->context instanceof module || $this->contextinstanceid <= 0) {
            throw new \coding_exception('Lesson action failures require a module context.');
        }
        $coursecontext = $this->context->get_course_context(false);
        if (!$coursecontext instanceof course || (int) $this->courseid !== (int) $coursecontext->instanceid
                || (int) $this->userid !== (int) $USER->id || $this->objectid !== null || $this->relateduserid !== null) {
            throw new \coding_exception('Lesson action failures require the current user and course context.');
        }
        $other = $this->other;
        if (!is_array($other) || array_diff_key($other, self::OTHER_VALUES) !== []) {
            throw new \coding_exception('Invalid lesson action failure diagnostics.');
        }
        foreach (self::OTHER_VALUES as $field => $values) {
            if (!in_array($other[$field] ?? null, $values, true)) {
                throw new \coding_exception('Invalid lesson action failure diagnostics.');
            }
        }
    }

    /** Возвращает название события для отчётов Moodle. */
    public static function get_name(): string {
        return get_string('lessonactionfailed', 'mod_smoothlingua');
    }

    /** Возвращает описание события для журнала. */
    public function get_description(): string {
        return get_string('lessonactionfaileddescription', 'mod_smoothlingua');
    }

    /** Возвращает URL элемента курса в контексте отказа. */
    public function get_url(): ?\moodle_url {
        $cmid = (int) $this->contextinstanceid;
        if ((int) $this->contextlevel !== module::LEVEL || $cmid <= 0) {
            return null;
        }
        return new \moodle_url('/mod/smoothlingua/view.php', ['id' => $cmid]);
    }
}
