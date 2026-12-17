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
use core\event\base;
use mod_smoothlingua\local\meeting\audit;

/**
 * Создана встреча с первой целью и предложением времени.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_created extends base {
    /** @var list<string> Ссылки первой версии и учебной цели. */
    private const array REFERENCES = ['groupid', 'goalid', 'cmid', 'nodeid', 'assignmentid', 'proposalid'];

    /** Задаёт классификацию Moodle для создания встречи. */
    #[\Override]
    protected function init(): void {
        $this->data['crud'] = 'c';
        $this->data['objecttable'] = 'smoothlingua_meet';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    }

    /** Возвращает название для журнала Moodle. */
    #[\Override]
    public static function get_name(): string {
        return get_string('meetingeventcreated', 'mod_smoothlingua');
    }

    /** Возвращает данные создания на языке читателя журнала. */
    #[\Override]
    public function get_description(): string {
        return audit::description(self::get_name(), $this->other, (int) $this->userid, (int) $this->objectid);
    }

    /** Проверяет предметный контекст, автора, ссылку на цель и первую версию. */
    #[\Override]
    protected function validate_data(): void {
        parent::validate_data();
        if ((int) $this->contextlevel !== course::LEVEL || (int) $this->objectid < 1 || (int) $this->userid < 1
                || $this->relateduserid !== null || !is_array($this->other)) {
            throw new coding_exception('Invalid meeting creation event.');
        }
        audit::validate($this->other, ['reason' => ['initial']], self::REFERENCES);
    }

    /** Указывает Moodle предметную таблицу встречи. */
    #[\Override]
    public static function get_objectid_mapping(): array {
        return ['db' => 'smoothlingua_meet', 'restore' => self::NOT_MAPPED];
    }

    /** Указывает Moodle связи первой версии. */
    #[\Override]
    public static function get_other_mapping(): array {
        return audit::mapping(self::REFERENCES);
    }
}
