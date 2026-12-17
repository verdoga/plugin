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
use core\context\module;
use core\context\system;
use core\event\base;
use mod_smoothlingua\local\meeting\audit;

/**
 * Сохраняет отказ в доступе, отклонение команды или технический сбой.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_action_failed extends base {
    /** @var list<string> Закрытые результаты операции. */
    private const array OUTCOMES = ['denied', 'rejected', 'technical_failure'];

    /** @var list<string> Допустимые ссылки из уже проверенного контекста. */
    private const array REFERENCES = ['meetingid', 'proposalid', 'cancelid', 'noticeid'];

    /** Задаёт классификацию Moodle для несостоявшегося действия. */
    #[\Override]
    protected function init(): void {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /** Возвращает название для журнала Moodle. */
    #[\Override]
    public static function get_name(): string {
        return get_string('meetingeventactionfailed', 'mod_smoothlingua');
    }

    /** Возвращает исход операции без исходных параметров запроса. */
    #[\Override]
    public function get_description(): string {
        $other = $this->other;
        $action = $other['action'];
        $prefix = in_array($action, audit::COMMANDS, true) ? 'meetingaction_' : 'meetingeventaction_';
        return get_string('meetingeventfailuredescription', 'mod_smoothlingua', (object) [
            'action' => get_string($prefix . $action, 'mod_smoothlingua'),
            'outcome' => get_string('meetingeventoutcome_' . $other['outcome'], 'mod_smoothlingua'),
            'reason' => get_string('meetingeventreason_' . $other['reason'], 'mod_smoothlingua'),
            'references' => audit::references($other, (int) $this->userid),
        ]);
    }

    /** Проверяет коды отказа и исключает предметные ссылки при отказе в допуске. */
    #[\Override]
    protected function validate_data(): void {
        parent::validate_data();
        $other = $this->other;
        if (!in_array((int) $this->contextlevel, [system::LEVEL, course::LEVEL, module::LEVEL], true)
                || $this->objectid !== null || $this->relateduserid !== null || !is_array($other)) {
            throw new coding_exception('Invalid meeting failure event.');
        }
        $codes = [
            'action' => [...audit::COMMANDS, ...audit::ACTIONS],
            'outcome' => self::OUTCOMES,
            'reason' => audit::FAILURE_REASONS,
        ];
        $denied = ($other['outcome'] ?? null) === 'denied' || ($other['reason'] ?? null) === 'denied';
        $ids = $denied ? [] : self::REFERENCES;
        audit::validate($other, $codes, [], $ids);
    }

    /** Указывает Moodle возможные ссылки локализованного отчёта. */
    #[\Override]
    public static function get_other_mapping(): array {
        return audit::mapping(self::REFERENCES);
    }
}
