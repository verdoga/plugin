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
use core\event\base;

/**
 * Сохраняет идентификаторы и результат действия в речевом чате.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class speaking_action extends base {
    /** Задаёт объект и категорию события Moodle. */
    #[\Override]
    protected function init(): void {
        $this->data['crud'] = 'u';
        $this->data['objecttable'] = 'smoothlingua_spchat';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    }

    /** Возвращает название для журнала Moodle. */
    #[\Override]
    public static function get_name(): string {
        return get_string('speakingsavedaction', 'mod_smoothlingua');
    }

    /** Возвращает результат и идентификаторы для журнала Moodle. */
    #[\Override]
    public function get_description(): string {
        $other = $this->other;
        $id = $other['messageid'] ?? $other['attemptid'];
        return get_string('speaking_action_description', 'mod_smoothlingua', (object) [
            'result' => get_string('speaking_action_result_' . $other['result'], 'mod_smoothlingua'),
            'conversationid' => $this->objectid,
            'nodeid' => $other['nodeid'],
            'recordid' => $id,
        ]);
    }

    /** Проверяет точный набор полей для записанного результата. */
    #[\Override]
    protected function validate_data(): void {
        parent::validate_data();

        $other = $this->other;
        $result = $other['result'] ?? null;
        $reference = match ($result) {
            'sent', 'roles_applied' => 'messageid',
            'submitted', 'reopened' => 'attemptid',
            default => null,
        };
        if ($this->contextlevel !== CONTEXT_MODULE || !self::is_positive_id($this->objectid)
                || $reference === null || !is_array($other) || count($other) !== 4
                || !self::is_positive_id($other['nodeid'] ?? null)
                || !self::is_positive_id($other[$reference] ?? null)
                || !array_key_exists('passno', $other)
                || ($other['passno'] !== null && !self::is_positive_id($other['passno']))) {
            throw new coding_exception('Invalid speaking action event data.');
        }
        if ($result === 'roles_applied') {
            if ($other['passno'] === null || $this->relateduserid !== null) {
                throw new coding_exception('Invalid speaking role event data.');
            }
        } else if (!self::is_positive_id($this->relateduserid)) {
            throw new coding_exception('Missing speaking action subject.');
        }
    }

    /** Возвращает сопоставление чата при восстановлении журнала. */
    #[\Override]
    public static function get_objectid_mapping(): array {
        return ['db' => 'smoothlingua_spchat', 'restore' => 'smoothlingua_spchat'];
    }

    /** Возвращает сопоставления ссылок, которые могут присутствовать в результате. */
    #[\Override]
    public static function get_other_mapping(): array {
        return [
            'nodeid' => ['db' => 'smoothlingua_node', 'restore' => 'smoothlingua_node'],
            'messageid' => ['db' => 'smoothlingua_spmsg', 'restore' => 'smoothlingua_spmsg'],
            'attemptid' => ['db' => 'smoothlingua_attempt', 'restore' => 'smoothlingua_attempt'],
        ];
    }

    /**
     * Проверяет целочисленный идентификатор или номер прохода.
     *
     * @param mixed $value Значение в данных события.
     * @return bool Передано положительное целое число.
     */
    private static function is_positive_id(mixed $value): bool {
        return is_int($value) && $value > 0;
    }
}
