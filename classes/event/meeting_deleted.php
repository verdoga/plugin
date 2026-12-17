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

use coding_exception;
use core\context\course;
use core\context\system;
use core\event\base;
use mod_smoothlingua\local\meeting\audit;

/**
 * Сохраняет удаление встречи после окончательной утраты всех связей.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_deleted extends base {
    /** Задаёт классификацию Moodle для удаления встречи. */
    #[\Override]
    protected function init(): void {
        $this->data['crud'] = 'd';
        $this->data['objecttable'] = 'smoothlingua_meet';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /** Возвращает название для журнала Moodle. */
    #[\Override]
    public static function get_name(): string {
        return get_string('meetingeventdeleted', 'mod_smoothlingua');
    }

    /** Возвращает причину и проверенные ID удаления. */
    #[\Override]
    public function get_description(): string {
        return audit::description(self::get_name(), $this->other, (int) $this->userid, (int) $this->objectid);
    }

    /** Проверяет предметный ID и системный контекст удалённого курса. */
    #[\Override]
    protected function validate_data(): void {
        parent::validate_data();
        $level = (int) $this->contextlevel;
        if (!in_array($level, [course::LEVEL, system::LEVEL], true) || (int) $this->objectid < 1
                || $this->relateduserid !== null || !is_array($this->other)) {
            throw new coding_exception('Invalid meeting deletion event.');
        }
        $ids = $level === system::LEVEL ? ['courseid', 'groupid'] : ['groupid'];
        audit::validate($this->other, ['reason' => audit::REMOVAL_REASONS], $ids);
    }

    /** Указывает Moodle предметную таблицу встречи. */
    #[\Override]
    public static function get_objectid_mapping(): array {
        return ['db' => 'smoothlingua_meet', 'restore' => self::NOT_MAPPED];
    }

    /** Указывает Moodle ссылки удаления. */
    #[\Override]
    public static function get_other_mapping(): array {
        return audit::mapping(['courseid', 'groupid']);
    }
}
