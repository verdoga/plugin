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
 * Отказ или сбой операции ручной проверки.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class review_action_failed extends base {
    /** @var list<string> Операции, фиксируемые в журнале проверки. */
    private const array OPERATIONS = ['accept', 'read', 'reconcile', 'confirm', 'settings'];

    /** @var list<string> Причины отказа без пользовательских данных. */
    private const array REASONS = ['denied', 'stale', 'conflict', 'invalid_input', 'busy', 'technical_failure'];

    /** Задаёт классификацию события Moodle. */
    protected function init(): void {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /** Возвращает название события для журнала. */
    public static function get_name(): string {
        return get_string('review_action_failed', 'mod_smoothlingua');
    }

    /** Возвращает локализованное описание без персонального ввода. */
    public function get_description(): string {
        $component = 'mod_smoothlingua';
        $operation = $this->other['operation'] ?? null;
        $reason = $this->other['reason'] ?? null;
        return get_string('review_action_failed_description', $component, (object) [
            'operation' => in_array($operation, self::OPERATIONS, true)
                ? get_string('revieweventoperation_' . $operation, $component) : get_string('statusunknown'),
            'reason' => in_array($reason, self::REASONS, true)
                ? get_string('revieweventfailure_' . $reason, $component) : get_string('statusunknown'),
        ]);
    }

    /** Проверяет точную форму безопасных данных журнала. */
    protected function validate_data(): void {
        parent::validate_data();
        $other = $this->other;
        if (!in_array((int) $this->contextlevel, [CONTEXT_COURSE, CONTEXT_MODULE], true)
                || !is_array($other) || count($other) !== 3
                || array_diff(['operation', 'kind', 'reason'], array_keys($other)) !== []
                || $this->objectid !== null || $this->relateduserid !== null
                || !in_array($other['operation'], self::OPERATIONS, true)
                || !in_array($other['kind'], ['peer', 'teacher', 'work'], true)
                || !in_array($other['reason'], self::REASONS, true)) {
            throw new \coding_exception('Invalid manual review event data.');
        }
    }
}
