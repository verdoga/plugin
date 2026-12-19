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

namespace mod_smoothlingua\local\player;

/**
 * Вычисляет состояние допущенного графа обязательств и временные границы его готовности.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lesson_progress {
    /**
     * Сворачивает граф страницы или прохода. Время пары сравнивается перед ID попытки.
     *
     * @param array $node Выражение графа, построенное из допущенной топологии.
     * @param array<string,array> $facts Нормализованные доказательства по рабочим ключам.
     * @return array Сводка готовности, владельцев, сдач и полуоткрытых интервалов.
     */
    public static function summarize(array $node, array $facts): array {
        $state = [
            'required' => false, 'ready' => true, 'known' => true, 'work' => [],
            'first' => null, 'latest' => null, 'intervals' => [['from' => [0, 0], 'until' => null]],
        ];
        if ($node['kind'] === 'work') {
            $key = $node['key'];
            $fact = $facts[$key] ?? [];
            $ready = $fact['ready'] ?? null;
            $state['required'] = true;
            $state['ready'] = $ready;
            $state['work'][$key] = $ready === true;
            $state['first'] = $fact['firstsubmitted'] ?? null;
            $state['latest'] = isset($fact['lastsubmitted']) ? [$fact['lastsubmitted'], $fact['lastid']] : null;
            $state['intervals'] = $fact['intervals'] ?? [];
            return $state;
        }
        $children = self::children($node['children'], $facts);
        return match ($node['kind']) {
            'any' => self::alternatives($state, $children),
            'gate' => self::gate(self::all($state, $children), $node['ready'], $node['known'], $node['passed']),
            default => self::all($state, $children),
        };
    }

    /** Возвращает сводки детей в авторском порядке. */
    private static function children(array $nodes, array $facts): array {
        $result = [];
        foreach ($nodes as $node) {
            $result[] = self::summarize($node, $facts);
        }
        return $result;
    }

    /** Совмещает обязанности и пересекает готовые интервалы по точной паре времени и ID. */
    private static function all(array $result, array $children): array {
        foreach ($children as $child) {
            $result['required'] = $result['required'] || $child['required'];
            $result['known'] = $result['known'] && $child['known'];
            $result['ready'] = self::both($result['ready'], $child['ready']);
            foreach ($child['work'] as $key => $ready) {
                $result['work'][$key] = $ready && ($result['work'][$key] ?? true);
            }
            $result = self::include_dates($result, $child);
            $result['intervals'] = self::intersect($result['intervals'], $child['intervals']);
        }
        return $result;
    }

    /** Неготовность сильнее неизвестности при совместной необходимости. */
    private static function both(?bool $left, ?bool $right): ?bool {
        if ($left === false || $right === false) {
            return false;
        }
        return $left === null || $right === null ? null : true;
    }

    /** Берёт числа одной ветви, а календарные факты и готовность всего OR. */
    private static function alternatives(array $result, array $children): array {
        $required = array_values(array_filter($children, static fn(array $child): bool => $child['required']));
        if ($required === []) {
            return $result;
        }
        $positive = array_values(array_filter($required, static fn(array $child): bool => $child['work'] !== []));
        $candidates = $positive !== [] ? $positive : $required;
        $ready = false;
        foreach ($required as $child) {
            if ($child['ready'] === true || ($child['ready'] === null && $ready === false)) {
                $ready = $child['ready'];
            }
        }

        $selected = $candidates[0];
        $ranges = [];
        foreach ($candidates as $candidate) {
            $selectedready = self::work_ready($selected);
            if (!$selectedready && (self::work_ready($candidate) || $candidate['latest'] > $selected['latest'])) {
                $selected = $candidate;
            }
            $ranges[] = $candidate['intervals'];
            $result['known'] = $result['known'] && $candidate['known'];
        }
        foreach ($children as $child) {
            $result = self::include_dates($result, $child);
        }
        $result['required'] = true;
        $result['ready'] = $ready;
        $result['work'] = $selected['work'];
        $result['intervals'] = self::union(array_merge(...$ranges));
        return $result;
    }

    /** Допущенный путь завершён, когда готова его область и все итоговые работы. */
    private static function work_ready(array $path): bool {
        return $path['ready'] === true && !in_array(false, $path['work'], true);
    }

    /** Применяет подтверждение материала, завершённый прошлый проход или ограничение цикла. */
    private static function gate(array $result, ?bool $ready, bool $known, bool $passed): array {
        $result['required'] = true;
        $result['known'] = $result['known'] && $known;
        if ($passed) {
            $result['ready'] = true;
            $result['work'] = array_fill_keys(array_keys($result['work']), true);
            if ($result['intervals'] === [] || end($result['intervals'])['until'] !== null) {
                $result['intervals'] = [['from' => $result['latest'] ?? [0, 0], 'until' => null]];
            }
            return $result;
        }
        $result['ready'] = self::both($result['ready'], $ready);
        if ($result['work'] !== []) {
            $allwork = !in_array(false, $result['work'], true);
            if ($ready !== true || ($allwork && $result['ready'] !== true)) {
                $result['intervals'] = [];
                if ($allwork) {
                    $result['work'][array_key_last($result['work'])] = false;
                }
            }
        }
        return $result;
    }

    /** Учитывает все подтверждённые личные сдачи допущенных ветвей. */
    private static function include_dates(array $result, array $child): array {
        if ($child['first'] !== null && ($result['first'] === null || $child['first'] < $result['first'])) {
            $result['first'] = $child['first'];
        }
        if ($child['latest'] !== null && ($result['latest'] === null || $child['latest'] > $result['latest'])) {
            $result['latest'] = $child['latest'];
        }
        return $result;
    }

    /** Общие части двух наборов упорядоченных полуоткрытых интервалов. */
    private static function intersect(array $left, array $right): array {
        $result = [];
        for ($i = 0, $j = 0; isset($left[$i], $right[$j]);) {
            $a = $left[$i];
            $b = $right[$j];
            $from = max($a['from'], $b['from']);
            $leftends = $b['until'] === null || ($a['until'] !== null && $a['until'] <= $b['until']);
            $until = $leftends ? $a['until'] : $b['until'];
            if ($until === null || $from < $until) {
                $result[] = compact('from', 'until');
            }
            if ($leftends) {
                $i++;
            } else {
                $j++;
            }
        }
        return $result;
    }

    /** Объединяет готовность альтернатив, включая перекрытия и смежные участки. */
    private static function union(array $ranges): array {
        usort($ranges, static fn(array $a, array $b): int => $a['from'] <=> $b['from']);
        $result = [];
        foreach ($ranges as $range) {
            $index = array_key_last($result);
            if ($index === null || ($result[$index]['until'] !== null && $result[$index]['until'] < $range['from'])) {
                $result[] = $range;
                continue;
            }
            $until = $result[$index]['until'];
            $result[$index]['until'] = $until === null || $range['until'] === null ? null : max($until, $range['until']);
        }
        return $result;
    }
}
