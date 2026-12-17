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
 * Переход маршрута ручной проверки.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class review_route_changed extends base {
    /** @var list<string> Состояния работы в очереди. */
    private const array WORK_STATES = ['open', 'blocked', 'reviewed', 'closed', 'superseded'];

    /** @var list<string> Состояния отдельного этапа проверки. */
    private const array STAGE_STATES = ['off', 'waiting', 'pending', 'reviewed', 'unavailable', 'cancelled'];

    /** @var list<string|null> Причины перехода, сохраняемые в журнале. */
    private const array REASONS = [
        null, 'peer_no_pairs', 'peer_no_eligible', 'peer_access_denied', 'teacher_unavailable', 'waiting_peer', 'already_reviewed',
        'review_disabled', 'reviewer_erased', 'reviewer_unmapped', 'superseded', 'cycle_not_ready', 'target_unavailable',
        'source_unavailable', 'assignment_reassigned',
    ];

    /** Задаёт классификацию события Moodle. */
    protected function init(): void {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'smoothlingua_reviewwork';
    }

    /** Возвращает название события для журнала. */
    public static function get_name(): string {
        return get_string('review_route_changed', 'mod_smoothlingua');
    }

    /** Возвращает локализованное описание без персонального ввода. */
    public function get_description(): string {
        $component = 'mod_smoothlingua';
        $kind = $this->other['kind'] ?? null;
        $kindkey = match ($kind) {
            'peer', 'teacher' => 'reviewstage_' . $kind,
            'work' => 'reviewdetail',
            default => null,
        };
        $state = $this->other['state'] ?? null;
        $states = $kind === 'work' ? self::WORK_STATES : self::STAGE_STATES;
        $description = get_string('review_route_changed_description', $component, (object) [
            'objectid' => $this->objectid,
            'kind' => $kindkey === null ? get_string('statusunknown') : get_string($kindkey, $component),
            'state' => in_array($state, $states, true)
                ? get_string('reviewstate_' . $state, $component) : get_string('statusunknown'),
        ]);
        $reason = $this->other['reason'] ?? null;
        if ($reason !== null && in_array($reason, self::REASONS, true)) {
            $description .= ' ' . get_string('reviewreason_' . $reason, $component);
        }
        return $description;
    }

    /** Проверяет точную форму безопасных данных журнала. */
    protected function validate_data(): void {
        parent::validate_data();
        $other = $this->other;
        if (!in_array((int) $this->contextlevel, [CONTEXT_MODULE], true)
                || !is_array($other) || count($other) !== 3
                || array_diff(['kind', 'state', 'reason'], array_keys($other)) !== []
                || !in_array($other['kind'], ['peer', 'teacher', 'work'], true)
                || !in_array($other['state'], $other['kind'] === 'work' ? self::WORK_STATES : self::STAGE_STATES, true)
                || !in_array($other['reason'], self::REASONS, true)
                || (int) $this->objectid < 1) {
            throw new \coding_exception('Invalid manual review event data.');
        }
    }

    /** Сопоставляет объект события при восстановлении. */
    public static function get_objectid_mapping(): array {
        return ['db' => 'smoothlingua_reviewwork', 'restore' => 'smoothlingua_reviewwork'];
    }

    /** Возвращает адрес работы с повторной проверкой доступа. */
    public function get_url(): \moodle_url {
        return new \moodle_url('/mod/smoothlingua/review.php', ['cmid' => $this->contextinstanceid, 'reviewid' => $this->objectid]);
    }
}
