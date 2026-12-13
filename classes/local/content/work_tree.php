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
 * Классификация владельцев работ в опубликованной топологии.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\content;

/**
 * Определяет постоянные области работ независимо от доступа и текущей роли.
 *
 * @internal
 */
final class work_tree {
    /** @var list<string> Ноды с собственными полями ответа. */
    public const array WIDGETS = ['question', 'multifill', 'singleChoice', 'multipleChoice', 'matching', 'ordering'];

    /**
     * Классифицирует дерево reader в порядке обхода от родителей к потомкам.
     *
     * @param array $publication Опубликованная топология.
     * @return array<int,array{kind:?string,ownerid:?int,variantancestors:list<int>}> Классификация по ID ноды.
     */
    public static function classify(array $publication): array {
        $result = [];
        $excluded = [];
        $tasks = [];
        $variants = [];
        foreach ($publication['placements'] as $node) {
            $placement = $node['placementid'];
            $parent = $node['parentplacementid'];
            $type = $node['nodetype'];
            $id = $node['nodeid'];
            if ($type === 'answerKey' || isset($excluded[$parent])) {
                $excluded[$placement] = true;
                continue;
            }
            $task = $type === 'task' ? $id : ($tasks[$parent] ?? null);
            $tasks[$placement] = $task;
            $ancestors = $variants[$parent] ?? [];
            $variants[$placement] = $type === 'variants' ? [...$ancestors, $id] : $ancestors;
            $owner = $type === 'task' ? $id : null;
            if (in_array($type, self::WIDGETS, true)) {
                $owner = $task ?? $id;
            }
            $kind = $type === 'variants' ? 'variants' : ($owner === $id ? 'task' : null);
            $result[$id] = ['kind' => $kind, 'ownerid' => $owner, 'variantancestors' => $ancestors];
        }
        return $result;
    }
}
