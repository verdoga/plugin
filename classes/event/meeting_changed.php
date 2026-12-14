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
 * Сохраняет конкретный предметный переход существующей встречи.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_changed extends base {
    /** @var array<string,array{0:list<string>,1:list<string>}> Причины и обязательные ссылки каждого перехода. */
    private const array TRANSITIONS = [
        'goal_attached' => [['attach'], ['goalid', 'cmid', 'nodeid', 'assignmentid', 'proposalid']],
        'goal_detached' => [audit::REMOVAL_REASONS, ['goalid', 'cmid', 'nodeid']],
        'time_accepted' => [['accept_time'], ['proposalid']],
        'proposal_replaced' => [['counterproposed', 'rescheduled', 'reproposed'], ['proposalid', 'replacesid']],
        'membership_reopened' => [['membership_changed'], ['proposalid', 'replacesid']],
        'time_confirmed' => [['last_acceptance'], ['proposalid']],
        'cancellation_requested' => [['request_cancellation'], ['proposalid', 'cancelid']],
        'cancellation_accepted' => [['accept_cancellation'], ['proposalid', 'cancelid']],
        'cancellation_closed' => [['superseded'], ['proposalid', 'cancelid']],
        'cancelled' => [['last_acceptance'], ['proposalid', 'cancelid']],
        'proposal_expired' => [['expired'], ['proposalid']],
        'cancellation_expired' => [['expired'], ['proposalid', 'cancelid']],
    ];

    /** Задаёт классификацию Moodle для изменения встречи. */
    #[\Override]
    protected function init(): void {
        $this->data['crud'] = 'u';
        $this->data['objecttable'] = 'smoothlingua_meet';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    }

    /** Возвращает общее название для фильтра Moodle. */
    #[\Override]
    public static function get_name(): string {
        return get_string('meetingeventchanged', 'mod_smoothlingua');
    }

    /** Возвращает точный переход на языке читателя журнала. */
    #[\Override]
    public function get_description(): string {
        $transition = get_string('meetingeventkind_' . $this->other['kind'], 'mod_smoothlingua');
        return audit::description($transition, $this->other, (int) $this->userid, (int) $this->objectid);
    }

    /** Проверяет допустимые причины и точный набор ссылок для перехода. */
    #[\Override]
    protected function validate_data(): void {
        parent::validate_data();
        $other = $this->other;
        $kind = $other['kind'] ?? null;
        if ((int) $this->contextlevel !== course::LEVEL || (int) $this->objectid < 1 || !is_array($other)
                || !is_string($kind) || !isset(self::TRANSITIONS[$kind])) {
            throw new coding_exception('Invalid meeting change event.');
        }
        [$reasons, $ids] = self::TRANSITIONS[$kind];
        $optional = $kind === 'goal_detached' ? ['assignmentid'] : [];
        audit::validate($other, ['kind' => [$kind], 'reason' => $reasons], ['groupid', ...$ids], $optional, $optional);
    }

    /** Указывает Moodle предметную таблицу встречи. */
    #[\Override]
    public static function get_objectid_mapping(): array {
        return ['db' => 'smoothlingua_meet', 'restore' => self::NOT_MAPPED];
    }

    /** Указывает Moodle возможные ссылки проверенных переходов. */
    #[\Override]
    public static function get_other_mapping(): array {
        return audit::mapping(['groupid', 'goalid', 'cmid', 'nodeid', 'assignmentid', 'proposalid', 'replacesid', 'cancelid']);
    }
}
