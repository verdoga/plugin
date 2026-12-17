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

use cm_info;
use context_system;
use mod_smoothlingua\local\assignment\context as assignment_context;
use stdClass;

/**
 * Выдаёт только допущенные текущие позиции и независимый административный обзор.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class queue {
    /** @var int Размер порции SQL до проверки доступа. */
    private const int CHUNK = 64;

    /**
     * @param int $courseid Курс.
     * @param int $userid Проверяющий.
     * @param string $kind Стадия.
     * @param int|null $cmid Фильтр по уроку.
     * @param int $offset Начало страницы в авторизованном списке.
     * @param int $limit Размер страницы.
     * @param array{timequeued:int,positionid:int}|null $after Последняя подтверждённая или снятая позиция.
     * @return array{rows:list<array>,total:int,page:int,focusid:?int} Допущенная страница с местом установки фокуса.
     */
    public static function for_reviewer(
        int $courseid,
        int $userid,
        string $kind,
        ?int $cmid,
        int $offset,
        int $limit,
        ?array $after = null,
    ): array {
        $limit = max(1, min(self::CHUNK, $limit));
        $offset = max(0, $offset);
        if ($courseid < 1 || $userid < 1 || !in_array($kind, work::KINDS, true)) {
            return self::listing([], 0, intdiv($offset, $limit));
        }
        if ($after !== null && (!is_int($after['timequeued'] ?? null) || !is_int($after['positionid'] ?? null)
                || min($after['timequeued'], $after['positionid']) < 1)) {
            $after = null;
        }
        access::primary_reads();
        $positions = self::positions($courseid, $userid, $kind, $cmid);
        return self::reviewer_page($positions, $offset, $limit, $after);
    }

    /**
     * @param iterable<array> $positions Позиции после проверки текущего допуска.
     * @param int $offset Начало запрошенной страницы.
     * @param int $limit Размер страницы.
     * @param array|null $after Курсор фокуса после изменения позиции.
     * @return array Одна страница и количество допущенных позиций.
     */
    private static function reviewer_page(iterable $positions, int $offset, int $limit, ?array $after): array {
        $rows = [];
        $first = [];
        $pagebuffer = [];
        $total = 0;
        $focusid = null;
        $page = intdiv($offset, $limit);
        foreach ($positions as $position) {
            $currentpage = intdiv($total, $limit);
            if ($after === null && $total >= $offset && $total - $offset < $limit) {
                $rows[] = self::reviewer_row(...$position);
            } else if ($after !== null && ($focusid === null || $currentpage === $page)) {
                if ($total % $limit === 0) {
                    $pagebuffer = [];
                }
                $pagebuffer[] = $position;
                if ($currentpage === 0) {
                    $first[] = $position;
                }
                $timequeued = (int) $position[2]->timequeued;
                $positionid = (int) $position[2]->id;
                if ($focusid === null && [$timequeued, $positionid] > [$after['timequeued'], $after['positionid']]) {
                    $focusid = $positionid;
                    $page = $currentpage;
                }
            }
            $total++;
        }
        if ($after !== null) {
            if ($focusid === null) {
                $pagebuffer = $first;
                $page = 0;
                $focusid = isset($first[0]) ? (int) $first[0][2]->id : null;
            }
            $rows = array_map(static fn(array $position): array => self::reviewer_row(...$position), $pagebuffer);
        }
        return self::listing($rows, $total, $page, $focusid);
    }

    /**
     * @param int $courseid Курс.
     * @param int $userid Субъект.
     * @param string $kind Допустимая стадия.
     * @param int|null $cmid Точный фильтр урока.
     * @return \Generator<array{cm_info,stdClass,stdClass}> Допущенные позиции в FIFO-порядке.
     */
    private static function positions(int $courseid, int $userid, string $kind, ?int $cmid): \Generator {
        global $DB;

        $sql = "SELECT d.id, d.workid, d.timequeued, w.cmid
                  FROM {smoothlingua_reviewdecision} d
                  JOIN {smoothlingua_reviewwork} w ON w.id = d.workid
                 WHERE w.courseid = :courseid AND d.kind = :kind AND d.state = :pending AND d.recipientid = :recipient
                   AND (d.timequeued > :aftertime OR (d.timequeued = :sametime AND d.id > :afterid))";
        $params = compact('courseid', 'kind') + ['pending' => 'pending', 'recipient' => $kind === 'peer' ? $userid : 0];
        if ($cmid !== null) {
            $sql .= ' AND w.cmid = :cmid';
            $params['cmid'] = $cmid;
        }
        $sql .= ' ORDER BY d.timequeued, d.id';
        $aftertime = 0;
        $afterid = 0;
        do {
            $entries = $DB->get_records_sql($sql, $params + compact('aftertime', 'afterid') + ['sametime' => $aftertime], 0, self::CHUNK);
            foreach ($entries as $id => $entry) {
                $afterid = (int) $id;
                $aftertime = (int) $entry->timequeued;
                $cm = work::module($courseid, (int) $entry->cmid);
                if ($cm === null) {
                    continue;
                }
                $grant = access::pending($cm, $userid, (int) $entry->workid, $kind);
                if ($grant !== null && (int) $grant['position']->id === $afterid && (int) $grant['position']->timequeued === $aftertime) {
                    yield [$cm, $grant['row'], $grant['position']];
                }
            }
        } while (count($entries) === self::CHUNK);
    }

    /**
     * @param cm_info $cm Допущенный элемент.
     * @param stdClass $row Допущенная работа.
     * @param stdClass $position Допущенная ожидающая позиция.
     * @return array Метаданные строки без данных формы.
     */
    public static function reviewer_row(cm_info $cm, stdClass $row, stdClass $position): array {
        return [
            'reviewid' => (int) $row->id, 'cmid' => (int) $row->cmid, 'positionid' => (int) $position->id,
            'timequeued' => (int) $position->timequeued,
        ] + work::labels($cm, $row) + ['sourcekind' => $row->sourcekind];
    }

    /**
     * @param int $userid Субъект административного просмотра.
     * @param int|null $courseid Фильтр по курсу.
     * @param string|null $state Фильтр по действующему состоянию.
     * @param int $offset Начало страницы после проверки допуска.
     * @param int $limit Размер страницы.
     * @return array{rows:list<array>,total:int,page:int,focusid:null} Разрешённые метаданные.
     */
    public static function overview(int $userid, ?int $courseid, ?string $state, int $offset, int $limit): array {
        $limit = max(1, min(self::CHUNK, $limit));
        $offset = max(0, $offset);
        $page = intdiv($offset, $limit);
        $system = context_system::instance();
        if ($userid < 1 || ($state !== null && !in_array($state, work::STATES, true))
                || !has_capability('moodle/site:config', $system, $userid)
                || !has_capability('mod/smoothlingua:viewreviewoverview', $system, $userid)) {
            return self::listing([], 0, $page);
        }

        $rows = [];
        $total = 0;
        foreach (self::overview_entries($userid, $courseid, $state) as [$cm, $row, $route]) {
            if ($total >= $offset && $total - $offset < $limit) {
                // Права Moodle могли измениться во время расчёта порции.
                access::primary_reads();
                $cm = self::overview_cm((int) $row->cmid, (int) $row->courseid, $userid);
                if ($cm === null || !work::matches_module($cm, $row)) {
                    continue;
                }
                $rows[] = self::overview_row($cm, $row, $route);
            }
            $total++;
        }
        return self::listing($rows, $total, $page);
    }

    /**
     * @param int $userid Субъект.
     * @param int|null $courseid Фильтр по курсу.
     * @param string|null $state Фильтр по вычисленному маршруту.
     * @return \Generator<array{cm_info,stdClass,array}> Подтверждённые строки с актуальным состоянием.
     */
    private static function overview_entries(int $userid, ?int $courseid, ?string $state): \Generator {
        global $DB;

        $condition = 'id < :cursor';
        $params = [];
        if ($courseid !== null) {
            $condition .= ' AND courseid = :courseid';
            $params['courseid'] = $courseid;
        }
        $cursor = PHP_INT_MAX;
        do {
            access::primary_reads();
            $entries = $DB->get_records_select(
                'smoothlingua_reviewwork',
                $condition,
                $params + ['cursor' => $cursor],
                'id DESC',
                'id, cmid, courseid',
                0,
                self::CHUNK,
            );
            if ($entries === []) {
                return;
            }
            $cursor = (int) array_key_last($entries);
            $confirmed = self::overview_records($entries, $userid);
            $routes = self::overview_routes($confirmed);
            foreach ($confirmed as $id => [$cm, $row]) {
                $route = $routes[$id] ?? route::inspect($cm, $row, [], [], [], []);
                if ($state === null || $state === $route['state']) {
                    yield [$cm, $row, $route];
                }
            }
        } while (count($entries) === self::CHUNK);
    }

    /**
     * @param array<int,stdClass> $entries Координаты необработанной порции в порядке выдачи.
     * @param int $userid Субъект проверки.
     * @return array<int,array{cm_info,stdClass}> Допущенные работы с совпадающими координатами.
     */
    private static function overview_records(array $entries, int $userid): array {
        $modules = [];
        $allowed = [];
        foreach ($entries as $id => $entry) {
            $courseid = (int) $entry->courseid;
            $cmid = (int) $entry->cmid;
            $modules[$courseid] ??= [];
            if (!array_key_exists($cmid, $modules[$courseid])) {
                $modules[$courseid][$cmid] = self::overview_cm($cmid, $courseid, $userid);
            }
            if ($modules[$courseid][$cmid] !== null) {
                $allowed[$id] = $modules[$courseid][$cmid];
            }
        }
        $records = work::overview_records(array_keys($allowed));
        $confirmed = [];
        foreach ($allowed as $id => $cm) {
            $row = $records[$id] ?? null;
            if ($row !== null && work::matches_module($cm, $row)) {
                $confirmed[$id] = [$cm, $row];
            }
        }
        return $confirmed;
    }

    /**
     * @param int $cmid ID элемента Moodle.
     * @param int $courseid ID курса.
     * @param int $userid Субъект проверки.
     * @return cm_info|null Элемент, доступный в обзоре.
     */
    private static function overview_cm(int $cmid, int $courseid, int $userid): ?cm_info {
        $cm = assignment_context::visible_cm($cmid, $courseid, $userid);
        return $cm !== null && can_access_course($cm->get_course(), $userid, 'mod/smoothlingua:viewreviewoverview', true)
            ? $cm : null;
    }

    /**
     * @param array<int,array{cm_info,stdClass}> $confirmed Допущенные версии порции.
     * @return array<int,array> Вычисленные маршруты действующих версий.
     */
    private static function overview_routes(array $confirmed): array {
        $active = [];
        $courses = [];
        foreach ($confirmed as $id => [$cm, $row]) {
            if (in_array($row->state, ['open', 'blocked'], true)) {
                $active[$id] = $row;
                $courses[(int) $cm->course] = true;
            }
        }
        if ($active === []) {
            return [];
        }

        $modes = work::overview_modes(array_keys($courses));
        $sources = work::overview_sources($active);
        $decisions = route::overview_decisions(array_keys($active));
        $routes = [];
        foreach ($active as $id => $row) {
            [$cm] = $confirmed[$id];
            ['links' => $links, 'validscope' => $validscope] = $sources[$id];
            $routes[$id] = route::inspect(
                $cm,
                $row,
                $links,
                self::overview_proof($row, $links, $validscope),
                $modes[(int) $cm->course],
                $decisions[$id] ?? ['peer' => [], 'teacher' => []],
            );
        }
        $current = work::overview_modes(array_keys($courses));
        foreach ($active as $id => $row) {
            [$cm] = $confirmed[$id];
            if ($modes[(int) $cm->course] !== $current[(int) $cm->course]) {
                $routes[$id] = self::overview_route($cm, $row);
            }
        }
        return $routes;
    }

    /**
     * @param cm_info $cm Допущенный модуль.
     * @param stdClass $row Точная работа.
     * @return array Маршрут после изменения режимов во время чтения порции.
     */
    private static function overview_route(cm_info $cm, stdClass $row): array {
        $links = work::links($row);
        $proof = self::overview_proof($row, $links, work::stored_scope($row, $links) !== null);
        return route::inspect($cm, $row, $links, $proof, work::modes((int) $cm->course), route::decisions($row));
    }

    /**
     * @param stdClass $row Версия с доказанным уроком.
     * @param array<int,stdClass> $links Принадлежащие версии попытки.
     * @param bool $validscope Историческая область доказана по полному списку связей.
     * @return array Доказательство действующего источника.
     */
    private static function overview_proof(stdClass $row, array $links, bool $validscope): array {
        return $validscope
            ? work::read_proof($row, $links)
            : ['status' => 'source_unavailable', 'scope' => null, 'attempts' => []];
    }

    /**
     * @param cm_info $cm Допущенный урок.
     * @param stdClass $row Версия обзора.
     * @param array $route Действующий маршрут.
     * @return array Метаданные маршрута без составов, подтверждений или ключей.
     */
    private static function overview_row(cm_info $cm, stdClass $row, array $route): array {
        return [
            'reviewid' => (int) $row->id, 'courseid' => (int) $row->courseid, 'cmid' => (int) $row->cmid,
        ] + work::labels($cm, $row) + [
            'sourcekind' => $row->sourcekind, 'state' => $route['state'], 'reason' => $route['reason'],
            'peerstate' => $route['stages']['peer']['state'], 'peerreason' => $route['stages']['peer']['reason'],
            'teacherstate' => $route['stages']['teacher']['state'], 'teacherreason' => $route['stages']['teacher']['reason'],
        ];
    }

    /**
     * @param list<array> $rows Строки страницы.
     * @param int $total Размер допущенного списка.
     * @param int $page Номер страницы Moodle с нуля.
     * @param int|null $focusid ID позиции для фокуса.
     * @return array Результат пагинации.
     */
    private static function listing(array $rows, int $total, int $page, ?int $focusid = null): array {
        return compact('rows', 'total', 'page', 'focusid');
    }
}
