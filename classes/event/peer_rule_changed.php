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
use core\event\base;
use coding_exception;
use moodle_url;

/**
 * Событие принятого изменения правила взаимопроверки в курсе.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class peer_rule_changed extends base {
    /** Указывает учебную классификацию события. */
    protected function init(): void {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /** Проверяет курсовую привязку и закрытый список полей события. */
    protected function validate_data(): void {
        parent::validate_data();
        $other = $this->other;
        if (!$this->context instanceof course || $this->userid <= 0 || $this->objectid !== null || $this->relateduserid !== null
                || !is_array($other) || count($other) !== 4
                || !in_array($other['scopekind'] ?? null, ['course', 'section', 'lesson', 'node'], true)
                || !is_int($other['scopeid'] ?? null) || $other['scopeid'] <= 0
                || !is_int($other['groupid'] ?? null) || $other['groupid'] <= 0
                || !in_array($other['action'] ?? null, ['add', 'exclude', 'remove'], true)) {
            throw new coding_exception('Invalid peer rule change event.');
        }
        if ($other['scopekind'] === 'course' && $other['scopeid'] !== (int) $this->courseid) {
            throw new coding_exception('Invalid peer rule course scope.');
        }
    }

    /** Возвращает название события для отчётов Moodle. */
    public static function get_name(): string {
        return get_string('peer_rule_changed', 'mod_smoothlingua');
    }

    /** Возвращает описание изменения без имени группы и её участников. */
    public function get_description(): string {
        $details = (object) ($this->other + ['userid' => $this->userid]);
        return get_string('peer_rule_changed_description', 'mod_smoothlingua', $details);
    }

    /** Возвращает ссылку на страницу настройки курса с обычными проверками Moodle. */
    public function get_url(): moodle_url {
        return new moodle_url('/mod/smoothlingua/peerassignments.php', [
            'id' => $this->courseid,
            'scopekind' => $this->other['scopekind'],
            'scopeid' => $this->other['scopeid'],
        ]);
    }
}
