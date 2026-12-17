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

namespace mod_smoothlingua\local\meeting;

use coding_exception;
use core\context\system;
use core\event\base;
use mod_smoothlingua\event\meeting_action_failed;

/**
 * Проверяет и форматирует разрешённые данные журнала встреч.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class audit {
    /** @var list<string> Причины окончательного исключения учебной связи. */
    public const array REMOVAL_REASONS = ['assignment_removed', 'source_deleted', 'privacy_erased'];

    /** @var list<string> Действия с отдельными подписями журнала. */
    public const array ACTIONS = ['read', 'list', 'reconcile', 'cleanup', 'enqueue_notice', 'deliver_notice', 'unknown'];

    /** @var list<string> Действия с общими подписями форм планировщика. */
    public const array COMMANDS = [
        'create', 'attach', 'accept_time', 'counterpropose', 'reschedule', 'request_cancellation', 'accept_cancellation',
    ];

    /** @var list<string> Допустимые коды отказа для журнала Moodle. */
    public const array FAILURE_REASONS = [
        'denied', 'no_assignment', 'invalid_input', 'invalid_sesskey', 'stale_proposal', 'stale_cancellation',
        'expired', 'goal_conflict', 'state_conflict', 'operation_conflict', 'busy', 'technical_failure',
        'queue_failure', 'language_unavailable', 'processor_failure',
    ];

    /** @var array<string,string> Таблицы ссылок журнала для механизма восстановления Moodle. */
    private const array TABLES = [
        'groupid' => 'groups', 'courseid' => 'course', 'cmid' => 'course_modules', 'assignmentid' => 'smoothlingua_grpassign',
        'nodeid' => 'smoothlingua_node', 'goalid' => 'smoothlingua_meetgoal', 'proposalid' => 'smoothlingua_meetproposal',
        'replacesid' => 'smoothlingua_meetproposal', 'cancelid' => 'smoothlingua_meetcancel', 'meetingid' => 'smoothlingua_meet',
        'noticeid' => 'smoothlingua_meetnotice',
    ];

    /**
     * Классифицирует фактическое удаление связи независимо от повода запуска сверки.
     *
     * @param string $reason Проверенный внутренний повод удаления или сверки.
     * @return string Причина удаления из журнала.
     */
    public static function removal_reason(string $reason): string {
        return match ($reason) {
            'source_deleted', 'course_deleted', 'lesson_deleted' => 'source_deleted',
            'privacy_erased' => 'privacy_erased',
            default => 'assignment_removed',
        };
    }

    /**
     * Проверяет закрытый набор полей и положительные числовые ссылки в записи журнала.
     *
     * @param array $data Данные события Moodle.
     * @param array $codes Разрешённые строковые значения по имени поля.
     * @param list<string> $required Обязательные поля ID.
     * @param list<string> $optional Необязательные поля ID.
     * @param list<string> $nullable Поля ID, для которых допустим NULL.
     */
    public static function validate(array $data, array $codes, array $required, array $optional = [], array $nullable = []): void {
        $allowed = array_merge(array_keys($codes), $required, $optional);
        if (array_diff(array_keys($data), $allowed) !== [] || array_diff($required, array_keys($data)) !== []) {
            throw new coding_exception('Invalid meeting event fields.');
        }
        foreach ($codes as $field => $values) {
            if (!in_array($data[$field] ?? null, $values, true)) {
                throw new coding_exception('Invalid meeting event code.');
            }
        }
        foreach (array_merge($required, $optional) as $field) {
            if (!array_key_exists($field, $data) || ($data[$field] === null && in_array($field, $nullable, true))) {
                continue;
            }
            if (!is_int($data[$field]) || $data[$field] < 1) {
                throw new coding_exception('Invalid meeting event identifier.');
            }
        }
    }

    /**
     * Возвращает ссылки события, которые Moodle должен учитывать при восстановлении журнала.
     *
     * @param list<string> $fields Поля ID, допустимые для класса события.
     * @return array<string,array{db:string,restore:int|string}>
     */
    public static function mapping(array $fields): array {
        $result = [];
        foreach ($fields as $field) {
            $restore = match ($field) {
                'courseid' => 'course',
                'groupid' => 'group',
                'cmid' => 'course_module',
                'assignmentid', 'nodeid' => self::TABLES[$field],
                default => base::NOT_MAPPED,
            };
            $result[$field] = ['db' => self::TABLES[$field], 'restore' => $restore];
        }
        return $result;
    }

    /**
     * Форматирует проверенные идентификаторы в локали читателя журнала.
     *
     * @param array $data Поля события Moodle.
     * @param int $userid Инициатор события.
     * @param int|null $meetingid ID предметного объекта.
     * @return string Локализованные ссылки.
     */
    public static function references(array $data, int $userid, ?int $meetingid = null): string {
        $ids = ['actor' => $userid, 'meetingid' => $meetingid] + array_intersect_key($data, self::TABLES);
        $references = [];
        foreach ($ids as $field => $id) {
            if ($id === null && $field !== 'actor') {
                continue;
            }
            $references[] = get_string('meetingeventreference', 'mod_smoothlingua', (object) [
                'label' => get_string('meetingeventid_' . $field, 'mod_smoothlingua'), 'id' => $id,
            ]);
        }
        return implode(', ', $references);
    }

    /**
     * Форматирует успешный переход на языке читателя журнала.
     *
     * @param string $transition Локализованное название перехода.
     * @param array $data Проверенные поля события.
     * @param int $userid Инициатор.
     * @param int $meetingid Встреча.
     * @return string Локализованное описание.
     */
    public static function description(string $transition, array $data, int $userid, int $meetingid): string {
        return get_string('meetingeventdescription', 'mod_smoothlingua', (object) [
            'transition' => $transition,
            'reason' => get_string('meetingeventreason_' . $data['reason'], 'mod_smoothlingua'),
            'references' => self::references($data, $userid, $meetingid),
        ]);
    }

    /**
     * Записывает технический исход фоновой операции с квитанцией в штатный журнал Moodle.
     *
     * @param int $noticeid ID квитанции.
     * @param string $action Действие фоновой задачи.
     * @param string $reason Безопасный код причины.
     */
    public static function notice_failure(int $noticeid, string $action, string $reason): void {
        meeting_action_failed::create([
            'context' => system::instance(), 'userid' => 0,
            'other' => ['action' => $action, 'outcome' => 'technical_failure', 'reason' => $reason, 'noticeid' => $noticeid],
        ])->trigger();
    }
}
