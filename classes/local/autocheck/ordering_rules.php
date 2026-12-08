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
 * Оценка размещений исходных экземпляров при упорядочивании.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\autocheck;

/**
 * Проверяет вместимость мест и максимальное сопоставление взаимозаменяемых элементов.
 *
 * @internal Получает разрешённые ссылки и проверенные адреса одного ordering от rules.
 */
final class ordering_rules {
    /**
     * Разрешает десятичное значение в адрес номерного места до преобразования в int.
     *
     * @param string $answer Авторская ссылка на номерное место.
     * @param int $count Число исходных мест.
     * @return int|null Номер места в диапазоне или отсутствие допустимой позиции.
     */
    public static function numbered_position(string $answer, int $count): ?int {
        if (preg_match('/\A[0-9]+\z/', $answer) !== 1) {
            return null;
        }
        $digits = ltrim($answer, '0');
        $maximum = (string) $count;
        $length = strlen($digits);
        if ($digits === '' || $length > strlen($maximum) || ($length === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
            return null;
        }
        return (int) $digits;
    }

    /**
     * Проверяет полные и частичные размещения, добавляя отметки незанятых номерных мест.
     *
     * @param array<int,array{textvalue:string}> $items Элементы по возрастающим исходным номерам.
     * @param array<int,array<int,true>> $allowed Разрешённые места по элементам и возрастающим номерам мест.
     * @param array<int,int> $placements Фактически занятые места по исходным номерам элементов.
     * @param bool $numbered Используются номерные места с вместимостью в один элемент.
     * @return array Счётчики и отметки размещений либо конфликт вместимости.
     */
    public static function evaluate(array $items, array $allowed, array $placements, bool $numbered): array {
        $occupied = [];
        if ($numbered) {
            foreach ($placements as $source => $position) {
                if (isset($occupied[$position])) {
                    return [
                        'state' => 'requesterror', 'reason' => 'occupiedposition', 'inputindex' => $source,
                        'choiceindex' => $position,
                    ];
                }
                $occupied[$position] = true;
            }
        }
        $credited = self::credit_placements($items, $allowed, $placements);
        $marks = [];
        foreach ($items as $source => $unused) {
            $position = $placements[$source] ?? null;
            $mark = $position === null ? 'missing' : (isset($credited[$source]) ? 'correct' : 'incorrect');
            $marks[] = self::mark($source, $position, $mark);
        }
        if ($numbered) {
            foreach (array_diff_key($items, $occupied) as $position => $unused) {
                $marks[] = self::mark(null, $position, 'missing');
            }
        }
        return ['state' => 'checked', 'correctunits' => count($credited), 'totalunits' => count($items), 'marks' => $marks];
    }

    /**
     * Делит элементы по точному тексту и распределяет зачёты по фактическим размещениям.
     *
     * @param array<int,array{textvalue:string}> $items Исходные элементы.
     * @param array<int,array<int,true>> $allowed Разрешённые места исходных элементов.
     * @param array<int,int> $placements Фактические места размещённых элементов.
     * @return array<int,true> Зачтённые исходные номера из ввода.
     */
    private static function credit_placements(array $items, array $allowed, array $placements): array {
        if ($placements === []) {
            return [];
        }
        $groups = [];
        foreach ($items as $source => $item) {
            $groups[':' . $item['textvalue']][$source] = $allowed[$source];
        }
        $credited = [];
        foreach ($groups as $group) {
            $placed = [];
            foreach (array_keys($group) as $source) {
                if (isset($placements[$source])) {
                    $placed[$source] = $placements[$source];
                }
            }
            if ($placed === []) {
                continue;
            }
            $used = self::match_group($group, array_count_values($placed));
            // В пределах места зачтённые экземпляры выбираются в исходном порядке.
            foreach ($placed as $source => $position) {
                if (($used[$position] ?? 0) > 0) {
                    $credited[$source] = true;
                    $used[$position]--;
                }
            }
        }
        return $credited;
    }

    /**
     * Максимизирует число соответствий группы, храня по одному узлу на занятое место.
     *
     * @param array<int,array<int,true>> $group Допустимые места взаимозаменяемых экземпляров.
     * @param array<int,int> $capacity Число фактически размещённых экземпляров группы на каждом месте.
     * @return array<int,int> Число зачтённых экземпляров по местам.
     */
    private static function match_group(array $group, array $capacity): array {
        $matched = [];
        foreach ($group as $source => $unused) {
            $visited = [];
            self::augment($source, $group, $capacity, $matched, $visited);
        }
        return array_map('count', $matched);
    }

    /**
     * Ищет путь к свободной ёмкости и применяет найденные перестановки с конца пути.
     *
     * @param int $source Исходный номер добавляемого или перераспределяемого экземпляра.
     * @param array<int,array<int,true>> $group Допустимые позиции группы в исходном порядке.
     * @param array<int,int> $capacity Фактическая ёмкость мест группы.
     * @param array<int,array<int,true>> $matched Сопоставленные экземпляры по месту в устойчивом порядке.
     * @param array<int,true> $visited Места, уже рассмотренные на этом поиске.
     * @return bool Найдена свободная ёмкость с учётом допустимых перестановок.
     */
    private static function augment(int $source, array $group, array $capacity, array &$matched, array &$visited): bool {
        foreach ($group[$source] as $position => $unused) {
            if (!isset($capacity[$position]) || isset($visited[$position])) {
                continue;
            }
            $visited[$position] = true;
            if (count($matched[$position] ?? []) < $capacity[$position]) {
                $matched[$position][$source] = true;
                return true;
            }
            foreach ($matched[$position] as $previous => $unusedmatch) {
                if (self::augment($previous, $group, $capacity, $matched, $visited)) {
                    unset($matched[$position][$previous]);
                    $matched[$position][$source] = true;
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Отмечает элемент, его место или свободное номерное место.
     *
     * @param int|null $source Исходный элемент, если занят или оставлен в банке.
     * @param int|null $position Исходное место, если элемент размещён или место свободно.
     * @param string $mark Машинная отметка.
     * @return array{scope:string,inputindex:?int,choiceindex:?int,mark:string} Адресованная отметка.
     */
    private static function mark(?int $source, ?int $position, string $mark): array {
        return ['scope' => 'placement', 'inputindex' => $source, 'choiceindex' => $position, 'mark' => $mark];
    }
}
