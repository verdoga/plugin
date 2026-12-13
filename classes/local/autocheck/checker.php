<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Автопроверка разрешённой области одной публикации.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\autocheck;

/**
 * Суммирует результаты проверяемых нод в исходном порядке.
 *
 * @internal Допуск к нодам и чтение публикации выполняет вызывающая сторона.
 */
final class checker {
    /** @var list<string> Интерактивные типы с исходными адресами полей. */
    private const array TYPES = ['question', 'multifill', 'singleChoice', 'multipleChoice', 'matching', 'ordering'];

    /**
     * Проверяет конверты области и ввода, затем оценивает ноды в авторском порядке.
     *
     * @param list<array{nodeid:string,nodetype:string,checkable:?bool,keys:list<array>}> $scope Разрешённые ноды.
     * @param list<array{nodeid:string,values:list<array>}> $input Ответы по исходным идентификаторам.
     * @return array{state:string,correctunits?:int,totalunits?:int,percent?:float,nodes?:list<array>,
     *     reason?:string,nodeid?:?string,inputindex?:int,choiceindex?:int} Итог области или ошибка с адресом.
     */
    public static function check(array $scope, array $input): array {
        $nodes = self::index_scope($scope);
        if (isset($nodes['state'])) {
            return $nodes;
        }
        $answers = self::index_input($input, $nodes);
        if (isset($answers['state'])) {
            return $answers;
        }

        $results = [];
        $correct = 0;
        $total = 0;
        foreach ($nodes as $address => $node) {
            $result = $node['checkable'] === true
                ? rules::evaluate($node['nodetype'], $node['keys'], $answers[$address] ?? [])
                : ['state' => 'checked', 'correctunits' => 0, 'totalunits' => 0, 'marks' => []];
            if ($result['state'] !== 'checked') {
                return $result + ['nodeid' => $node['nodeid']];
            }
            $correct += $result['correctunits'];
            $total += $result['totalunits'];
            unset($result['state']);
            $results[] = ['nodeid' => $node['nodeid']] + $result;
        }
        if ($total === 0) {
            return ['state' => 'nocheck', 'correctunits' => 0, 'totalunits' => 0, 'nodes' => $results];
        }
        return [
            'state' => 'checked',
            'correctunits' => $correct,
            'totalunits' => $total,
            'percent' => 100.0 * $correct / $total,
            'nodes' => $results,
        ];
    }

    /**
     * Сохраняет порядок области и подтверждает уникальность строковых адресов.
     *
     * @param array $scope Конверт разрешённой области.
     * @return array Массив нод по адресам с префиксом или ошибка области.
     */
    private static function index_scope(array $scope): array {
        if (!array_is_list($scope)) {
            return self::error('lessonerror', 'invalidscope', null);
        }
        $nodes = [];
        foreach ($scope as $node) {
            $nodeid = self::node_id($node);
            if ($nodeid === null || !self::valid_scope_node($node)) {
                return self::error('lessonerror', 'invalidscope', $nodeid);
            }
            $address = ':' . $nodeid;
            if (isset($nodes[$address])) {
                return self::error('lessonerror', 'duplicatenode', $nodeid);
            }
            $nodes[$address] = $node;
        }
        return $nodes;
    }

    /**
     * Проверяет форму ноды и применимость списка ключей к её флагу.
     *
     * @param array $node Описатель ноды со строковым ID.
     * @return bool Форма ноды соответствует контракту области.
     */
    private static function valid_scope_node(array $node): bool {
        return count($node) === 4
            && in_array($node['nodetype'] ?? null, self::TYPES, true)
            && array_key_exists('checkable', $node)
            && ($node['checkable'] === null || is_bool($node['checkable']))
            && is_array($node['keys'] ?? null)
            && array_is_list($node['keys'])
            && ($node['checkable'] === true || $node['keys'] === []);
    }

    /**
     * Связывает входные записи с проверяемыми нодами, сохраняя различие строковых ID.
     *
     * @param array $input Конверт ввода.
     * @param array<string,array> $nodes Опорные ноды по адресам с префиксом.
     * @return array Списки значений по адресам с префиксом или ошибка ввода.
     */
    private static function index_input(array $input, array $nodes): array {
        if (!array_is_list($input)) {
            return self::error('requesterror', 'invalidinput', null);
        }
        $answers = [];
        foreach ($input as $entry) {
            $nodeid = self::node_id($entry);
            if ($nodeid === null || count($entry) !== 2 || !is_array($entry['values'] ?? null)
                    || !array_is_list($entry['values'])) {
                return self::error('requesterror', 'invalidinput', $nodeid);
            }
            $address = ':' . $nodeid;
            if (isset($answers[$address])) {
                return self::error('requesterror', 'duplicatenode', $nodeid);
            }
            if (!isset($nodes[$address])) {
                return self::error('requesterror', 'outsidescope', $nodeid);
            }
            if ($nodes[$address]['checkable'] !== true) {
                return self::error('requesterror', 'uncheckableinput', $nodeid);
            }
            $answers[$address] = $entry['values'];
        }
        return $answers;
    }

    /**
     * Извлекает допустимый исходный ID для сопоставления и диагностики.
     *
     * @param mixed $entry Запись одного из конвертов.
     * @return string|null Точный исходный ID при корректной кодировке и непустой строке.
     */
    private static function node_id(mixed $entry): ?string {
        $nodeid = is_array($entry) ? ($entry['nodeid'] ?? null) : null;
        return is_string($nodeid) && $nodeid !== '' && mb_check_encoding($nodeid, 'UTF-8') ? $nodeid : null;
    }

    /**
     * Формирует диагностику конверта.
     *
     * @param string $state Категория ошибки.
     * @param string $reason Машинная причина.
     * @param string|null $nodeid Исходный ID, если он определён.
     * @return array{state:string,reason:string,nodeid:?string} Ошибка конверта.
     */
    private static function error(string $state, string $reason, ?string $nodeid): array {
        return ['state' => $state, 'reason' => $reason, 'nodeid' => $nodeid];
    }
}
