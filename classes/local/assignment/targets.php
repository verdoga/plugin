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

namespace mod_smoothlingua\local\assignment;

use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\work_tree;

/**
 * Проецирует речевые цели и области доступа из опубликованной авторской топологии.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class targets {
    /**
     * Возвращает опубликованные цели в авторском порядке, по постоянным ID.
     *
     * @param array $publication Публикация из reader.
     * @param bool $withtitles Читать заголовки для преподавательского каталога и снимков ролей.
     * @return array<int,array> Цели, их режимы и непосредственные ветви.
     */
    public static function from_publication(array $publication, bool $withtitles = true): array {
        $tree = work_tree::classify($publication);
        $placements = array_column($publication['placements'], null, 'placementid');
        $goals = $withtitles ? array_filter($placements, static fn(array $node): bool => isset($tree[$node['nodeid']])
            && (in_array($node['nodetype'], ['variants', 'variant'], true) || ($node['nodetype'] === 'task' && $node['speaking']))) : [];
        $titles = self::work_titles($publication, array_keys($goals));
        $result = [];

        foreach ($placements as $node) {
            $id = $node['nodeid'];
            if (!isset($tree[$id])) {
                continue;
            }
            $type = $node['nodetype'];
            $ancestors = $tree[$id]['variantancestors'];
            if ($type === 'variants') {
                $result[$id] = self::target($node, 'variants', $ancestors === [], $titles[$node['placementid']] ?? null);
                foreach ($ancestors as $ancestor) {
                    $result[$ancestor]['compatible'] = false;
                }
            } else if ($type === 'task' && $node['speaking'] === true && $ancestors === []) {
                $result[$id] = self::target($node, 'speaking', true, $titles[$node['placementid']] ?? null);
            }

            $parent = $placements[$node['parentplacementid']] ?? null;
            if ($type === 'variant' && $parent !== null && isset($result[$parent['nodeid']])) {
                $result[$parent['nodeid']]['branches'][$id] = [
                    'nodeid' => $id,
                    'title' => $titles[$node['placementid']] ?? $node['sourceid'],
                    'speaking' => [],
                ];
            } else if ($type === 'task' && $node['speaking'] === true && $ancestors !== []) {
                self::attach_speaking($result, $node, $placements, $titles[$node['placementid']] ?? null);
            }
        }
        foreach ($result as &$target) {
            $target['branches'] = array_values($target['branches']);
        }
        return $result;
    }

    /**
     * Привязывает запрошенные ноды к цели и непосредственной ветви её области.
     *
     * @param array $publication Публикация из reader.
     * @return array<int,array{targetnodeid:?int,branchnodeid:?int}> Авторские области по постоянным ID.
     */
    public static function areas(array $publication): array {
        $tree = work_tree::classify($publication);
        $areas = [];
        $byplacement = [];
        foreach ($publication['placements'] as $node) {
            $id = $node['nodeid'];
            if (!isset($tree[$id])) {
                continue;
            }
            $parent = $byplacement[$node['parentplacementid']] ?? ['targetnodeid' => null, 'branchnodeid' => null];
            $area = $parent;
            if ($node['nodetype'] === 'variants' && $parent['targetnodeid'] === null) {
                $area['targetnodeid'] = $id;
            } else if ($node['nodetype'] === 'variant' && $parent['targetnodeid'] !== null && $parent['branchnodeid'] === null) {
                $area['branchnodeid'] = $id;
            } else if ($node['nodetype'] === 'task' && $node['speaking'] === true && $parent['targetnodeid'] === null) {
                $area['targetnodeid'] = $id;
            }
            $byplacement[$node['placementid']] = $areas[$id] = $area;
        }
        return $areas;
    }

    /**
     * Читает первые собственные заголовки допущенных работ и ветвей.
     *
     * @internal Вызывающая сторона проверяет доступ и принадлежность нод учебной области.
     * @param array $publication Публикация.
     * @param list<int> $placementids Допущенные ID размещений.
     * @return array<int,string> Найденные заголовки по ID размещения.
     */
    public static function work_titles(array $publication, array $placementids): array {
        if ($placementids === []) {
            return [];
        }
        $requested = array_fill_keys($placementids, true);
        $branches = [];
        $goals = [];
        foreach ($publication['placements'] as $node) {
            $id = $node['placementid'];
            if (!isset($requested[$id])) {
                continue;
            }
            if ($node['nodetype'] === 'variant') {
                $branches[] = $id;
            } else {
                $goals[] = $id;
            }
        }
        $titles = array_filter(reader::read_display_node_titles($publication, $branches), 'is_string');
        foreach (reader::read_display_data($publication, $goals, $publication['contextid']) as $id => $entry) {
            foreach ($entry['data'] as $line) {
                if ($line['datarole'] === 'title' && $line['datatype'] === 'text' && is_string($line['value'])) {
                    $titles[$id] = $line['value'];
                    break;
                }
            }
        }
        return $titles;
    }

    /**
     * Формирует строку цели с исходными значениями.
     *
     * @param array $node Размещение цели.
     * @param string $kind Тип цели.
     * @param bool $compatible Совместимость топологии.
     * @param string|null $title Авторский заголовок.
     * @return array Строка цели.
     */
    private static function target(array $node, string $kind, bool $compatible, ?string $title): array {
        return [
            'nodeid' => $node['nodeid'],
            'title' => $title ?? $node['sourceid'],
            'kind' => $kind,
            'mode' => $kind === 'speaking' ? ($node['speakingmode'] ?? 'individual') : 'individual',
            'branches' => [],
            'compatible' => $compatible,
        ];
    }

    /**
     * Добавляет речевое задание в строку ближайшей авторской ветви.
     *
     * @param array $targets Построенные цели.
     * @param array $node Размещение задания.
     * @param array $placements Размещения по ID.
     * @param string|null $title Авторский заголовок вложенного задания.
     */
    private static function attach_speaking(array &$targets, array $node, array $placements, ?string $title): void {
        $parent = $placements[$node['parentplacementid']] ?? null;
        while ($parent !== null && $parent['nodetype'] !== 'variant') {
            $parent = $placements[$parent['parentplacementid']] ?? null;
        }
        if ($parent === null) {
            return;
        }
        $owner = $placements[$parent['parentplacementid']]['nodeid'] ?? null;
        $branchid = $parent['nodeid'];
        if (isset($targets[$owner]['branches'][$branchid])) {
            $targets[$owner]['branches'][$branchid]['speaking'][] = ['nodeid' => $node['nodeid'], 'title' => $title ?? $node['sourceid']];
        }
    }
}
