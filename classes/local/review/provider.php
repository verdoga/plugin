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

namespace mod_smoothlingua\local\review;

use mod_smoothlingua\integration\review_provider;

/**
 * Выдаёт плееру краткие факты из тех же разрешённых результатов автора.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class provider implements review_provider {
    /**
     * @param array{courseid:int,cmid:int,lessonid:int,userid:int} $context Запрошенный контекст автора.
     * @param list<array{ownerid:int,attemptid:int,kind:string}> $works Точные кортежи запроса.
     * @return list<array> По одному допущенному факту ожидания или покрытия для каждого кортежа.
     */
    public function outcomes(array $context, array $works): array {
        global $DB, $USER;

        foreach (['courseid', 'cmid', 'lessonid', 'userid'] as $key) {
            if (!is_int($context[$key] ?? null) || $context[$key] < 1) {
                return [];
            }
        }
        $context = array_intersect_key($context, array_fill_keys(['courseid', 'cmid', 'lessonid', 'userid'], true));
        ['courseid' => $courseid, 'cmid' => $cmid, 'lessonid' => $lessonid, 'userid' => $userid] = $context;
        if ($works === [] || $userid !== (int) $USER->id) {
            return [];
        }
        access::primary_reads();
        $cm = work::module($courseid, $cmid);
        if ($cm === null || !$DB->record_exists('smoothlingua', ['id' => $cm->instance, 'course' => $courseid, 'lessonid' => $lessonid])) {
            return [];
        }

        $outcomes = [];
        $attempts = [];
        foreach ($works as $request) {
            if (!is_array($request) || !self::valid_request($request)) {
                continue;
            }
            ['attemptid' => $attemptid, 'ownerid' => $ownerid, 'kind' => $kind] = $request;
            $key = "$attemptid:$kind";
            if (isset($outcomes[$key])) {
                continue;
            }
            $owned = $DB->record_exists('smoothlingua_attempt', ['id' => $attemptid, 'nodeid' => $ownerid, 'userid' => $userid]);
            if (!$owned) {
                continue;
            }
            if (!array_key_exists($attemptid, $attempts)) {
                $attempts[$attemptid] = result::for_attempt($cm, $userid, $attemptid);
            }
            $detail = $attempts[$attemptid];
            if ($detail === null || $detail['workid'] === null) {
                continue;
            }
            $outcome = self::outcome($cm, $attemptid, $kind, $detail);
            if ($outcome !== null) {
                $outcomes[$key] = $context + compact('ownerid', 'attemptid', 'kind') + $outcome;
            }
        }
        return array_values($outcomes);
    }

    /**
     * @param array $request Кортеж запроса плеера.
     * @return bool Кортеж пригоден для точной проверки.
     */
    private static function valid_request(array $request): bool {
        return is_int($request['attemptid'] ?? null) && $request['attemptid'] > 0
            && is_int($request['ownerid'] ?? null) && $request['ownerid'] > 0
            && in_array($request['kind'] ?? null, work::KINDS, true);
    }

    /**
     * @param \cm_info $cm Допущенный элемент.
     * @param int $attemptid Собственная попытка автора.
     * @param string $kind Проверяемая стадия.
     * @param array $detail Допущенный результат автора.
     * @return array|null Краткая отметка и точная локальная ссылка.
     */
    private static function outcome(\cm_info $cm, int $attemptid, string $kind, array $detail): ?array {
        $stage = $detail['stages'][$kind];
        if ($stage['coveredby'] !== null) {
            return ['state' => 'reviewed', 'url' => $stage['coveredby']['url']];
        }
        $row = work::record($detail['workid']);
        if ($row === null || !work::matches_module($cm, $row)) {
            return null;
        }
        if (coverage::has_mark($row, $attemptid, $kind)) {
            return ['state' => 'reviewed', 'url' => $detail['detailsurl']];
        }
        if ($stage['state'] !== 'pending') {
            return null;
        }
        $links = work::links($row);
        $link = $links[$attemptid] ?? null;
        $flag = work::FLAGS[$kind];
        if ($link === null || !(bool) $link->requiresreview || (bool) $link->$flag) {
            return null;
        }
        $decisions = route::decisions($row);
        $route = route::inspect($cm, $row, $links, work::proof($row, $links), work::modes((int) $cm->course), $decisions);
        foreach ($decisions[$kind] as $position) {
            if (access::has_allocation($route, $kind, $position)) {
                return ['state' => 'pending', 'url' => $detail['detailsurl']];
            }
        }
        return null;
    }
}
