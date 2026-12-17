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

use core\event\base;

/**
 * Постановка позиции ручной проверки.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class review_assigned extends base {
    /** Задаёт классификацию события Moodle. */
    protected function init(): void {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'smoothlingua_reviewdecision';
    }

    /** Возвращает название события для журнала. */
    public static function get_name(): string {
        return get_string('review_assigned', 'mod_smoothlingua');
    }

    /** Возвращает локализованное описание без персонального ввода. */
    public function get_description(): string {
        $component = 'mod_smoothlingua';
        $kind = $this->other['kind'] ?? null;
        return get_string('review_assigned_description', $component, (object) [
            'kind' => in_array($kind, ['peer', 'teacher'], true)
                ? get_string('reviewstage_' . $kind, $component) : get_string('statusunknown'),
            'workid' => (int) ($this->other['workid'] ?? 0),
        ]);
    }

    /** Проверяет точную форму безопасных данных журнала. */
    protected function validate_data(): void {
        parent::validate_data();
        $other = $this->other;
        if (!in_array((int) $this->contextlevel, [CONTEXT_MODULE], true)
                || !is_array($other) || count($other) !== 2
                || array_diff(['workid', 'kind'], array_keys($other)) !== []
                || !is_int($other['workid']) || $other['workid'] < 1 || !in_array($other['kind'], ['peer', 'teacher'], true)
                || ($other['kind'] === 'peer' ? (int) $this->relateduserid < 1 : $this->relateduserid !== null)
                || (int) $this->objectid < 1) {
            throw new \coding_exception('Invalid manual review event data.');
        }
    }

    /** Сопоставляет объект события при восстановлении. */
    public static function get_objectid_mapping(): array {
        return ['db' => 'smoothlingua_reviewdecision', 'restore' => 'smoothlingua_reviewdecision'];
    }

    /** Сопоставляет ссылку на работу при восстановлении. */
    public static function get_other_mapping(): array {
        return ['workid' => ['db' => 'smoothlingua_reviewwork', 'restore' => 'smoothlingua_reviewwork']];
    }

    /** Возвращает адрес работы с повторной проверкой доступа. */
    public function get_url(): \moodle_url {
        return new \moodle_url('/mod/smoothlingua/review.php', ['cmid' => $this->contextinstanceid, 'reviewid' => $this->other['workid'], 'stage' => $this->other['kind']]);
    }
}
