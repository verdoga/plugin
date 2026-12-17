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
use core_user\fields;
use mod_smoothlingua\local\assignment\context as assignment_context;
use mod_smoothlingua\local\player\review_source;
use mod_smoothlingua\local\player\work as player_work;
use moodle_url;
use stdClass;

/**
 * Читает разрешённые авторские результаты, происхождение отметок и данные формы проверяющего.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class result {
    /**
     * @param cm_info $cm Урок попытки.
     * @param int $userid Автор.
     * @param int $attemptid Точная принятая попытка.
     * @param int|null $reviewid Необязательная точная версия общего результата.
     * @return array|null Допущенный результат автора.
     */
    public static function for_attempt(cm_info $cm, int $userid, int $attemptid, ?int $reviewid = null): ?array {
        access::primary_reads();
        $visible = self::author_module($cm, $userid);
        $history = $visible === null ? null : player_work::read_history_attempt($visible, $userid, $attemptid, details: false);
        if ($history === null) {
            return null;
        }
        if ($reviewid !== null) {
            $selected = self::author_version($visible, $userid, $reviewid, $attemptid);
            return $selected === null ? null : self::author_projection($visible, $userid, $selected, $attemptid);
        }
        $selected = self::latest_version($visible, $userid, $attemptid);
        return $selected === null
            ? self::no_version($visible, $userid, $attemptid, $history['context'])
            : self::author_projection($visible, $userid, $selected, $attemptid);
    }

    /**
     * @param cm_info $cm Урок работы.
     * @param int $userid Автор.
     * @param int $reviewid Точная версия, включая коллективный результат для участника без попытки.
     * @return array|null Авторский результат без полномочий проверяющего.
     */
    public static function for_author_review(cm_info $cm, int $userid, int $reviewid): ?array {
        access::primary_reads();
        $visible = self::author_module($cm, $userid);
        if ($visible === null) {
            return null;
        }
        $selected = self::author_version($visible, $userid, $reviewid, null);
        if ($selected === null) {
            return null;
        }
        $attemptid = $selected['row']->sourcekind === 'cycle' ? null : (int) array_key_first($selected['links']);
        return self::author_projection($visible, $userid, $selected, $attemptid);
    }

    /**
     * @param cm_info $cm Урок отображаемого совместного назначения.
     * @param int $userid Автор из текущей сессии.
     * @param int $assignmentid ID собственной строки назначения из учебного плеера.
     * @return array|null Точный сохранённый результат полного цикла с авторской ссылкой.
     */
    public static function for_assignment(cm_info $cm, int $userid, int $assignmentid): ?array {
        global $DB;

        if ($assignmentid < 1) {
            return null;
        }
        access::primary_reads();
        if (self::author_module($cm, $userid) === null) {
            return null;
        }
        $sql = "SELECT w.id
                  FROM {smoothlingua_reviewwork} w
                  JOIN {course_modules} cm ON cm.id = w.cmid AND cm.course = w.courseid
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {smoothlingua} s ON s.id = cm.instance AND s.course = cm.course
                  JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = w.courseid
                  JOIN {smoothlingua_node} n ON n.id = w.nodeid AND n.lessonid = l.id
                  JOIN {smoothlingua_grpassign} a ON a.id = w.assignmentid AND a.swaproles = 1 AND a.passcount > 1
                  JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid AND cfg.nodeid = n.id
                 WHERE w.courseid = :courseid AND w.cmid = :cmid AND s.id = :instanceid AND cm.deletioninprogress = 0
                   AND w.assignmentid = :assignmentid AND w.sourcekind = :sourcekind
              ORDER BY w.id DESC";
        $rows = $DB->get_records_sql($sql, [
            'courseid' => $cm->course, 'cmid' => $cm->id, 'instanceid' => $cm->instance,
            'assignmentid' => $assignmentid, 'sourcekind' => 'cycle', 'modname' => 'smoothlingua',
        ], 0, 1);
        $reviewid = array_key_first($rows);
        $details = $reviewid === null ? null : self::for_author_review($cm, $userid, (int) $reviewid);
        return isset($details['detailsurl']) ? $details : null;
    }

    /**
     * @param cm_info $cm Запрошенный урок.
     * @param int $userid Проверяющий.
     * @param int $reviewid Точная версия.
     * @param string $kind Стадия формы.
     * @return array|null Данные допущенной текущей позиции и её формы.
     */
    public static function for_review(cm_info $cm, int $userid, int $reviewid, string $kind): ?array {
        $grant = access::pending($cm, $userid, $reviewid, $kind);
        if ($grant === null) {
            return null;
        }
        $members = [];
        foreach ($grant['proof']['attempts'] as $id => $member) {
            $members[] = access::member($grant['proof']['scope'], $id, $member);
        }
        $visible = $kind === 'teacher' ? $grant['decisions']['peer'] : [];
        $projected = self::projection($grant['row'], $grant['route'], ['peer' => $visible, 'teacher' => []]);
        return queue::reviewer_row($cm, $grant['row'], $grant['position']) + [
            'members' => $members, 'result' => $projected, 'operationkey' => $grant['position']->queuekey,
        ];
    }

    /**
     * @param cm_info $cm Запрошенный урок.
     * @param int $userid Субъект.
     * @return cm_info|null Элемент с актуальным авторским Moodle-допуском.
     */
    private static function author_module(cm_info $cm, int $userid): ?cm_info {
        global $USER;

        if ($userid < 1 || $userid !== (int) $USER->id || $cm->modname !== 'smoothlingua') {
            return null;
        }
        $visible = assignment_context::visible_cm((int) $cm->id, (int) $cm->course, $userid);
        return $visible !== null && (int) $visible->instance === (int) $cm->instance ? $visible : null;
    }

    /**
     * @param cm_info $cm Допущенный элемент.
     * @param int $userid Автор.
     * @param int $reviewid Точная версия.
     * @param int|null $attemptid Выбранная попытка с уже подтверждённым авторским доступом.
     * @return array|null Авторизованная версия и её сохранённые связи.
     */
    private static function author_version(cm_info $cm, int $userid, int $reviewid, ?int $attemptid): ?array {
        $row = work::record($reviewid);
        if ($row === null || !work::matches_module($cm, $row)) {
            return null;
        }
        $links = work::links($row);
        $scope = work::stored_scope($row, $links);
        if ($scope === null || !in_array($userid, $scope['authorids'], true)
                || ($attemptid !== null && (int) ($links[$attemptid]->userid ?? 0) !== $userid)) {
            return null;
        }
        if ($row->sourcekind === 'cycle') {
            return work::can_read_cycle($cm, $userid, $row, $scope) ? compact('row', 'links') : null;
        }
        if ($attemptid !== null) {
            return compact('row', 'links');
        }
        $ownattemptid = (int) array_key_first($links);
        return player_work::read_history_attempt($cm, $userid, $ownattemptid, details: false) === null
            ? null : compact('row', 'links');
    }

    /**
     * @param cm_info $cm Элемент попытки.
     * @param int $userid Автор.
     * @param int $attemptid Связанная попытка.
     * @return array|null Новейшая доступная версия.
     */
    private static function latest_version(cm_info $cm, int $userid, int $attemptid): ?array {
        $before = null;
        do {
            $rows = coverage::versions((int) $cm->id, $attemptid, $before, 64);
            foreach ($rows as $id => $unused) {
                $before = (int) $id;
                $selected = self::author_version($cm, $userid, $before, $attemptid);
                if ($selected !== null) {
                    return $selected;
                }
            }
        } while (count($rows) === 64);
        return null;
    }

    /**
     * @param cm_info $cm Допущенный урок.
     * @param int $userid Автор попытки.
     * @param int $attemptid Принятая попытка без допущенной зарегистрированной работы.
     * @param array $context Допущенная автором сохранённая роль либо пустая личная область.
     * @return array Применимые факты отсутствия результата или ожидания полного цикла.
     */
    private static function no_version(cm_info $cm, int $userid, int $attemptid, array $context): array {
        $modes = work::modes((int) $cm->course);
        $awaiting = $modes['epoch'] > 0 && !empty($context['swaproles']) && self::is_awaiting($cm, $userid, $attemptid, $context);
        $reason = $awaiting ? 'cycle_not_ready' : null;
        $stages = [];
        foreach (work::KINDS as $kind) {
            $wait = $awaiting && $modes[$kind];
            $stages[$kind] = [
                'state' => $wait ? 'waiting' : 'off',
                'reason' => $wait ? $reason : null,
                'confirmations' => [],
                'coveredby' => null,
            ];
        }
        return [
            'workid' => null, 'state' => $awaiting ? 'awaiting' : 'none', 'reason' => $reason, 'stages' => $stages,
            'detailsurl' => $awaiting ? self::attempt_url((int) $cm->id, $attemptid, null) : null, 'history' => [],
        ];
    }

    /**
     * @param cm_info $cm Допущенный элемент.
     * @param int $userid Автор.
     * @param int $attemptid Его принятая попытка.
     * @param array $context Историческая роль автора в полном цикле.
     * @return bool Текущая версия автора ещё ожидает завершения полного цикла.
     */
    private static function is_awaiting(cm_info $cm, int $userid, int $attemptid, array $context): bool {
        if (player_work::latest_id($cm, $context['lessonid'], $userid, $context['nodeid'], $context) !== $attemptid) {
            return false;
        }
        $proof = review_source::attempt($attemptid);
        $scope = $proof['scope'];
        return $proof['status'] === 'awaiting' && $scope !== null && $scope['sourcekind'] === 'cycle'
            && $scope['cmid'] === (int) $cm->id && $scope['courseid'] === (int) $cm->course
            && $scope['assignmentid'] === $context['assignmentid'] && in_array($userid, $scope['authorids'], true);
    }

    /**
     * @param cm_info $cm Допущенный урок.
     * @param int $userid Автор.
     * @param array $selected Доказанная версия с её связями.
     * @param int|null $attemptid Выбранная собственная попытка.
     * @return array Авторский результат с точными историческими ссылками.
     */
    private static function author_projection(cm_info $cm, int $userid, array $selected, ?int $attemptid): array {
        $row = $selected['row'];
        $links = $selected['links'];
        $decisions = route::decisions($row);
        $proof = in_array($row->state, ['open', 'blocked'], true) ? work::read_proof($row, $links) : [];
        $route = route::inspect($cm, $row, $links, $proof, work::modes((int) $cm->course), $decisions);
        $projected = self::projection($row, $route, $decisions);
        $projected['detailsurl'] = self::author_url($row, $attemptid);
        foreach (self::earlier($cm, $userid, $row, $attemptid) as $earlier) {
            $id = (int) $earlier->id;
            $url = self::author_url($earlier, $attemptid);
            $projected['history'][] = ['reviewid' => $id, 'detailsurl' => $url];
            if ($attemptid === null) {
                continue;
            }
            foreach (work::KINDS as $kind) {
                if ($projected['stages'][$kind]['coveredby'] !== null || (bool) $links[$attemptid]->{$kind . 'covered'}
                        || !coverage::has_mark($earlier, $attemptid, $kind)) {
                    continue;
                }
                $receipts = array_filter(route::decisions($earlier)[$kind], static fn(stdClass $decision): bool => (bool) $decision->counted);
                $projected['stages'][$kind]['coveredby'] = [
                    'reviewid' => $id, 'url' => $url, 'confirmations' => self::receipts($receipts),
                ];
            }
        }
        return $projected;
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param int $userid Автор.
     * @param stdClass $row Выбранная версия.
     * @param int|null $attemptid Собственная попытка или полный цикл.
     * @return \Generator<stdClass> Допущенные предыдущие версии, независимо от покрытия.
     */
    private static function earlier(cm_info $cm, int $userid, stdClass $row, ?int $attemptid): \Generator {
        global $DB;

        $beforeid = (int) $row->id;
        do {
            if ($attemptid === null) {
                $rows = $DB->get_records_select(
                    'smoothlingua_reviewwork',
                    'cmid = :cmid AND scopekey = :scopekey AND id < :beforeid',
                    ['cmid' => $cm->id, 'scopekey' => $row->scopekey, 'beforeid' => $beforeid],
                    'id DESC',
                    'id',
                    0,
                    64,
                );
            } else {
                $rows = coverage::versions((int) $cm->id, $attemptid, $beforeid, 64);
            }
            foreach ($rows as $id => $unused) {
                $beforeid = (int) $id;
                $selected = self::author_version($cm, $userid, $beforeid, $attemptid);
                if ($selected !== null) {
                    yield $selected['row'];
                }
            }
        } while (count($rows) === 64);
    }

    /**
     * @param stdClass $row Версия.
     * @param array $route Действующий маршрут.
     * @param array<string,array<int,stdClass>> $decisions Только разрешённые записи.
     * @return array Общий результат без ключей формы и чужого доступа.
     */
    private static function projection(stdClass $row, array $route, array $decisions): array {
        $stages = [];
        foreach ($route['stages'] as $kind => $stage) {
            $stages[$kind] = [
                'state' => $stage['state'], 'reason' => $stage['reason'],
                'confirmations' => self::receipts($decisions[$kind]),
                'coveredby' => null,
            ];
        }
        return [
            'workid' => (int) $row->id, 'state' => $route['state'], 'reason' => $route['reason'],
            'stages' => $stages, 'detailsurl' => null, 'history' => [],
        ];
    }

    /**
     * @param array<int,stdClass> $decisions Разрешённые записи одной стадии.
     * @return list<array{displayname:string,kind:string,timeconfirmed:int,comment:?string}> Принятые комментарии и подписи.
     */
    private static function receipts(array $decisions): array {
        global $DB;

        $accepted = array_values(array_filter($decisions, coverage::is_receipt(...)));
        usort($accepted, static fn(stdClass $left, stdClass $right): int => [$left->timeconfirmed, $left->id]
            <=> [$right->timeconfirmed, $right->id]);
        $results = [];
        foreach (array_chunk($accepted, 64) as $batch) {
            $userids = array_unique(array_column($batch, 'reviewerid'));
            $users = $DB->get_records_list('user', 'id', $userids, '', 'id, ' . implode(', ', fields::get_name_fields()));
            foreach ($batch as $decision) {
                $user = $users[(int) $decision->reviewerid] ?? null;
                if ($user !== null) {
                    $results[] = [
                        'displayname' => fullname($user), 'kind' => $decision->kind,
                        'timeconfirmed' => (int) $decision->timeconfirmed, 'comment' => $decision->comment,
                    ];
                }
            }
        }
        return $results;
    }

    /**
     * @param stdClass $row Допущенная версия.
     * @param int|null $attemptid Выбранная собственная попытка.
     * @return moodle_url Ссылка открывает точный авторский результат.
     */
    private static function author_url(stdClass $row, ?int $attemptid): moodle_url {
        $cmid = (int) $row->cmid;
        $reviewid = (int) $row->id;
        if ($attemptid === null) {
            return new moodle_url('/mod/smoothlingua/review.php', compact('cmid', 'reviewid'));
        }
        return self::attempt_url($cmid, $attemptid, $row->sourcekind === 'cycle' ? $reviewid : null);
    }

    /**
     * @param int $cmid Элемент.
     * @param int $attemptid Точная попытка.
     * @param int|null $reviewid Точная версия, если попытка входит в несколько циклов.
     * @return moodle_url Авторская история с якорем результата.
     */
    private static function attempt_url(int $cmid, int $attemptid, ?int $reviewid): moodle_url {
        $params = ['id' => $cmid, 'attemptid' => $attemptid];
        if ($reviewid !== null) {
            $params['reviewid'] = $reviewid;
        }
        return new moodle_url('/mod/smoothlingua/workhistory.php', $params, 'review-result');
    }
}
