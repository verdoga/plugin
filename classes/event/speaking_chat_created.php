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

namespace mod_smoothlingua\event;

use coding_exception;
use core\event\base;

/**
 * Сохраняет факт создания речевого чата.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class speaking_chat_created extends base {
    /** Задаёт объект и категорию события Moodle. */
    #[\Override]
    protected function init(): void {
        $this->data['crud'] = 'c';
        $this->data['objecttable'] = 'smoothlingua_spchat';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    }

    /** Возвращает название для журнала Moodle. */
    #[\Override]
    public static function get_name(): string {
        return get_string('speakingchatcreated', 'mod_smoothlingua');
    }

    /** Возвращает результат и идентификаторы для журнала Moodle. */
    #[\Override]
    public function get_description(): string {
        return get_string('speaking_chat_created_description', 'mod_smoothlingua', (object) [
            'objectid' => $this->objectid,
            'nodeid' => $this->other['nodeid'],
        ]);
    }

    /** Проверяет область и точный набор полей нового чата. */
    #[\Override]
    protected function validate_data(): void {
        parent::validate_data();

        $other = $this->other;
        if ($this->contextlevel !== CONTEXT_MODULE || !is_int($this->objectid) || $this->objectid <= 0
                || !is_int($this->relateduserid) || $this->relateduserid <= 0
                || !is_array($other) || count($other) !== 3 || ($other['result'] ?? null) !== 'created'
                || !is_int($other['nodeid'] ?? null) || $other['nodeid'] <= 0 || !array_key_exists('passno', $other)
                || ($other['passno'] !== null && (!is_int($other['passno']) || $other['passno'] <= 0))) {
            throw new coding_exception('Invalid speaking chat creation event data.');
        }
    }

    /** Возвращает сопоставление чата при восстановлении журнала. */
    #[\Override]
    public static function get_objectid_mapping(): array {
        return ['db' => 'smoothlingua_spchat', 'restore' => 'smoothlingua_spchat'];
    }

    /** Возвращает сопоставление постоянной ноды при восстановлении журнала. */
    #[\Override]
    public static function get_other_mapping(): array {
        return ['nodeid' => ['db' => 'smoothlingua_node', 'restore' => 'smoothlingua_node']];
    }
}
