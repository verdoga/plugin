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

namespace mod_smoothlingua\local\speaking;

use cm_info;
use core\exception\moodle_exception;
use mod_smoothlingua\integration\speaking_provider;
use mod_smoothlingua\local\assignment\context as assignment_context;
use moodle_url;

/**
 * Читает для плеера личные речевые сдачи и допущенные адреса чатов.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider implements speaking_provider {
    /**
     * Возвращает статус для точного ключа, при необходимости с разрешённым адресом.
     *
     * @param array $context Проверенный контекст урока и зрителя.
     * @param list<array> $tasks Допущенные задачи и их точные роли.
     * @param string $purpose Чтение рабочего листа либо проверка ключа Answers.
     * @param list<array>|null $facts Уже прочитанные факты той же области.
     * @return list<array> Личные статусы.
     */
    #[\Override]
    public function status(array $context, array $tasks, string $purpose, ?array $facts = null): array {
        if (!in_array($purpose, ['page', 'answers'], true)) {
            return [];
        }
        $keys = [];
        foreach ($tasks as $task) {
            foreach ($task['assignments'] as $assignment) {
                $keys[] = array_intersect_key($context, array_flip(['courseid', 'cmid', 'lessonid', 'userid'])) + [
                    'nodeid' => $task['nodeid'], 'targetnodeid' => $task['scopeid'],
                    'branchnodeid' => $task['branchid'], 'ownerpath' => $task['ownerpath'],
                    'assignmentid' => $assignment['assignmentid'] ?? null, 'passno' => $assignment['passno'] ?? null,
                ];
            }
        }
        $statuses = $facts === null ? submission::read_accepted($keys) : self::select_facts($keys, $facts);
        $cm = $purpose === 'page' ? assignment_context::visible_cm($context['cmid'], $context['courseid'], $context['userid']) : null;
        foreach ($statuses as &$status) {
            unset($status['firstattemptid']);
            $status['url'] = $cm === null ? null : self::chat_target($cm, $status);
        }
        unset($status);
        return $statuses;
    }

    /** Использует только полные ключи задач, допущенных к текущей выдаче. */
    private static function select_facts(array $keys, array $facts): array {
        $indexed = [];
        foreach ($facts as $fact) {
            $identity = array_intersect_key($fact, array_flip([
                'courseid', 'cmid', 'lessonid', 'userid', 'nodeid', 'targetnodeid',
                'branchnodeid', 'ownerpath', 'assignmentid', 'passno',
            ]));
            ksort($identity);
            $indexed[serialize($identity)] = $fact;
        }
        $result = [];
        foreach ($keys as $key) {
            ksort($key);
            $fact = $indexed[serialize($key)] ?? null;
            if ($fact !== null) {
                $result[] = $fact;
            }
        }
        return $result;
    }

    /**
     * Разрешает точный контекст чата отдельно от чтения доказательства.
     *
     * @param cm_info $cm Актуальный элемент курса для зрителя.
     * @param array $key Личный ключ speaking из плеера.
     * @return moodle_url|null Проверенный адрес, включая ещё не созданный чат.
     */
    private static function chat_target(cm_info $cm, array $key): ?moodle_url {
        try {
            $scope = access::resolve($cm, $key['nodeid'], $key['userid'], $key['assignmentid'], null);
        } catch (moodle_exception $exception) {
            if ($exception->module === 'mod_smoothlingua' && $exception->errorcode === 'assignmentaccessdenied') {
                return null;
            }
            throw $exception;
        }
        if (!$scope['cansubmit'] || $scope['lessonid'] !== $key['lessonid']
                || ($scope['role']['passno'] ?? null) !== $key['passno']) {
            return null;
        }
        return access::chat_url($scope);
    }
}
