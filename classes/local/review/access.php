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
use moodle_url;
use stdClass;

/**
 * Проверяет один и тот же текущий допуск к позиции, форме и сохранённым материалам.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class access {
    /**
     * @param cm_info $cm Запрошенный элемент Moodle.
     * @param int $userid Проверяющий.
     * @param int $reviewid Точная работа.
     * @param string $kind Запрошенная стадия.
     * @return bool Субъект может открыть текущую позицию.
     */
    public static function can_review(cm_info $cm, int $userid, int $reviewid, string $kind): bool {
        return self::pending($cm, $userid, $reviewid, $kind) !== null;
    }

    /**
     * @param cm_info $cm Запрошенный элемент.
     * @param int $userid Проверяющий.
     * @param int $reviewid Точная работа.
     * @param string $kind Запрошенная стадия.
     * @param int $attemptid Запрошенная составляющая версия.
     * @return array|null Точная связанная попытка с границей, доказанной владельцем.
     */
    public static function for_source(cm_info $cm, int $userid, int $reviewid, string $kind, int $attemptid): ?array {
        $grant = self::pending($cm, $userid, $reviewid, $kind);
        $member = $grant['proof']['attempts'][$attemptid] ?? null;
        return $member === null ? null : self::member($grant['proof']['scope'], $attemptid, $member);
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param int $userid Субъект.
     * @param int $reviewid Заменённая версия.
     * @param string $kind Стадия прежней позиции.
     * @return moodle_url|null Ссылка на замену при точном действующем допуске.
     */
    public static function successor(cm_info $cm, int $userid, int $reviewid, string $kind): ?moodle_url {
        global $DB;

        if (!in_array($kind, work::KINDS, true)) {
            return null;
        }
        self::primary_reads();
        $row = work::record($reviewid);
        if ($row === null || !work::matches_module($cm, $row)) {
            return null;
        }
        $scope = work::stored_scope($row, work::links($row));
        if ($scope === null || !reviewer::eligible($cm, $userid, $kind, $scope)) {
            return null;
        }
        $recipientid = $kind === 'peer' ? $userid : 0;
        if (!$DB->record_exists('smoothlingua_reviewdecision', ['workid' => $reviewid, 'kind' => $kind, 'recipientid' => $recipientid])) {
            return null;
        }
        $newer = $DB->get_records_select(
            'smoothlingua_reviewwork',
            'scopekey = :scopekey AND cmid = :cmid AND id > :oldid',
            ['scopekey' => $row->scopekey, 'cmid' => $row->cmid, 'oldid' => $reviewid],
            'id DESC',
            'id',
            0,
            1,
        );
        $id = (int) array_key_first($newer);
        if ($id === 0 || !self::can_review($cm, $userid, $id, $kind)) {
            return null;
        }
        return new moodle_url('/mod/smoothlingua/review.php', ['cmid' => $row->cmid, 'reviewid' => $id, 'stage' => $kind]);
    }

    /**
     * Внутренний расчёт допуска. Прочитанная позиция выдаётся только тому, кому доступна сама работа.
     *
     * @param cm_info $cm Запрошенный элемент.
     * @param int $userid Проверяющий.
     * @param int $reviewid Точная работа.
     * @param string $kind Запрошенная стадия.
     * @return array|null Проверенная работа, позиция и текущий расчёт маршрута.
     */
    public static function pending(cm_info $cm, int $userid, int $reviewid, string $kind): ?array {
        if (!in_array($kind, work::KINDS, true) || $userid < 1 || $reviewid < 1) {
            return null;
        }
        self::primary_reads();
        $row = work::record($reviewid);
        if ($row === null || !work::matches_module($cm, $row) || !in_array($row->state, ['open', 'blocked'], true)) {
            return null;
        }
        $decisions = route::decisions($row);
        $recipient = $kind === 'peer' ? $userid : 0;
        $position = $decisions[$kind][$recipient] ?? null;
        if ($position === null || $position->state !== 'pending' || !identity::is_digest($position->queuekey)) {
            return null;
        }
        $links = work::links($row);
        $stored = work::stored_scope($row, $links);
        if ($stored === null || !reviewer::eligible($cm, $userid, $kind, $stored)) {
            return null;
        }
        $proof = work::read_proof($row, $links);
        $modes = work::modes((int) $cm->course);
        $route = route::inspect($cm, $row, $links, $proof, $modes, $decisions);
        if (!self::has_allocation($route, $kind, $position)) {
            return null;
        }
        return compact('row', 'position', 'proof', 'route', 'decisions');
    }

    /**
     * @param array $route Действующий расчёт.
     * @param string $kind Стадия.
     * @param stdClass $decision Сохранённая позиция.
     * @return bool Позиция остаётся непрерывно допущенной в текущем маршруте.
     */
    public static function has_allocation(array $route, string $kind, stdClass $decision): bool {
        return $route['state'] === 'open' && $route['stages'][$kind]['state'] === 'pending'
            && $decision->state === 'pending' && identity::is_digest($decision->queuekey)
            && in_array((int) $decision->recipientid, $route['stages'][$kind]['recipients'], true);
    }

    /**
     * @param array $scope Подтверждённая область владельца.
     * @param int $attemptid Точный ID принятой попытки.
     * @param array $member Доказательство владельца по этой попытке.
     * @return array Составляющая версия без данных формы и учебного ответа.
     */
    public static function member(array $scope, int $attemptid, array $member): array {
        return [
            'attemptid' => $attemptid,
            'userid' => $member['userid'],
            'nodeid' => $member['nodeid'],
            'assignmentid' => $scope['assignmentid'],
            'passno' => $member['passno'],
            'requiresreview' => $member['requiresreview'],
            'speaking' => $member['speaking'],
            'chatid' => $member['chatid'],
            'throughmessageid' => $member['throughmessageid'],
        ];
    }

    /** Защищённое чтение проверяет актуальные права и владельца на основном соединении. */
    public static function primary_reads(): void {
        global $DB;
        $DB->mark_tables_for_primary(
            'course', 'course_modules', 'course_sections', 'context', 'user', 'enrol', 'user_enrolments', 'groups', 'groups_members',
            'groupings_groups', 'role_assignments', 'role_capabilities', 'smoothlingua', 'smoothlingua_lesson',
            'smoothlingua_coursecfg', 'smoothlingua_node', 'smoothlingua_content', 'smoothlingua_attempt',
            'smoothlingua_attemptpart', 'smoothlingua_response', 'smoothlingua_responsevalue', 'smoothlingua_spwork',
            'smoothlingua_spchat', 'smoothlingua_spmsg', 'smoothlingua_spvoice', 'smoothlingua_groupcfg', 'smoothlingua_grpwork',
            'smoothlingua_grpassign', 'smoothlingua_groupbind',
            'smoothlingua_grprole', 'smoothlingua_grppass', 'smoothlingua_peerrule', 'smoothlingua_reviewwork',
            'smoothlingua_reviewattempt', 'smoothlingua_reviewdecision',
        );
    }
}
