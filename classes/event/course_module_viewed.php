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

/**
 * Событие просмотра опубликованного урока SmoothLingua.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_module_viewed extends \core\event\course_module_viewed {
    /**
     * Указывает таблицу экземпляров элемента курса.
     */
    protected function init(): void {
        parent::init();
        $this->data['objecttable'] = 'smoothlingua';
    }

    /**
     * Указывает Moodle, как сопоставлять ID экземпляра при восстановлении журнала просмотров.
     *
     * @return array{db:string,restore:string} Таблица экземпляров и имя сопоставления Restore API.
     */
    public static function get_objectid_mapping() {
        return ['db' => 'smoothlingua', 'restore' => 'smoothlingua'];
    }
}
