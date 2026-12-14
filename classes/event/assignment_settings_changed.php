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
 * Изменение настройки группового задания.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class assignment_settings_changed extends base {
    /** Задаёт объект и категорию события Moodle. */
    protected function init(): void {
        $this->data['crud'] = 'u';
        $this->data['objecttable'] = 'smoothlingua_groupcfg';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /** Возвращает название для журнала Moodle. */
    public static function get_name(): string {
        return get_string('assignment_settings_changed', 'mod_smoothlingua');
    }

    /** Возвращает описание действия для журнала Moodle. */
    public function get_description(): string {
        return get_string('assignment_settings_changed_description', 'mod_smoothlingua', (object) [
            'objectid' => $this->objectid,
            'userid' => $this->userid,
        ]);
    }

    /** Сопоставляет объект события при восстановлении журнала. */
    #[\Override]
    public static function get_objectid_mapping(): array {
        return ['db' => 'smoothlingua_groupcfg', 'restore' => 'smoothlingua_groupcfg'];
    }

    /** Сопоставляет постоянную ноду задания при восстановлении журнала. */
    #[\Override]
    public static function get_other_mapping(): array {
        return ['nodeid' => ['db' => 'smoothlingua_node', 'restore' => 'smoothlingua_node']];
    }
}
