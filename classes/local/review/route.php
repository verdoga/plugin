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
use stdClass;

/**
 * Рассчитывает действующий маршрут и материализует тот же расчёт при записи.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class route {
    /**
     * @param stdClass $row Точная работа.
     * @return array<string,array<int,stdClass>> Позиции каждой стадии по получателю.
     */
    public static function decisions(stdClass $row): array {
        global $DB;

        $rows = $DB->get_records('smoothlingua_reviewdecision', ['workid' => $row->id], 'id');
        return self::index_decisions($rows)[(int) $row->id] ?? ['peer' => [], 'teacher' => []];
    }

    /**
     * @param list<int> $workids Допущенные действующие версии обзора.
     * @return array<int,array{peer:array<int,stdClass>,teacher:array<int,stdClass>}> Доказательства подтверждений по версиям.
     */
    public static function overview_decisions(array $workids): array {
        global $DB;

        $rows = $DB->get_records_list(
            'smoothlingua_reviewdecision',
            'workid',
            $workids,
            'id',
            'id, workid, kind, recipientid, reviewerid, state, timeconfirmed, queuekey, operationkey',
        );
        return self::index_decisions($rows);
    }

    /**
     * @param array<int,stdClass> $rows Сохранённые решения в порядке ID.
     * @return array<int,array{peer:array<int,stdClass>,teacher:array<int,stdClass>}> Позиции по версии, стадии и получателю.
     */
    private static function index_decisions(array $rows): array {
        $positions = [];
        foreach ($rows as $decision) {
            if (in_array($decision->kind, work::KINDS, true)) {
                $workid = (int) $decision->workid;
                $positions[$workid] ??= ['peer' => [], 'teacher' => []];
                $positions[$workid][$decision->kind][(int) $decision->recipientid] = $decision;
            }
        }
        return $positions;
    }

    /**
     * @param stdClass $row Точная версия.
     * @param array $proof Текущий ответ владельца.
     * @param array<int,stdClass> $links Сохранённые связи.
     * @param array $modes Режимы курса и его поколение.
     * @return string|null Причина, по которой точную версию нельзя обслужить сейчас.
     */
    public static function precondition(stdClass $row, array $proof, array $links, array $modes): ?string {
        if ($modes['epoch'] <= 0 || $modes['epoch'] !== (int) $row->reviewepoch) {
            return 'review_disabled';
        }
        $scope = $proof['scope'];
        if ($scope !== null && !work::matches_scope($row, $scope)) {
            return 'source_unavailable';
        }
        if ($proof['status'] === 'awaiting') {
            return 'cycle_not_ready';
        }
        if ($proof['status'] === 'target_unavailable') {
            return 'target_unavailable';
        }
        if ($scope !== null && $scope['assignmentid'] !== null && self::assignment_reassigned($scope)) {
            return 'assignment_reassigned';
        }
        if ($proof['status'] === 'stale') {
            return 'superseded';
        }
        if (!in_array($proof['status'], ['ready', 'inapplicable'], true) || $scope === null) {
            return 'source_unavailable';
        }
        if (!work::has_cycle_pin($proof)) {
            return 'cycle_not_ready';
        }
        if ($proof['attempts'] === [] || identity::sourcekey($row->scopekey, array_keys($proof['attempts'])) !== $row->sourcekey) {
            return 'superseded';
        }
        if ($scope['reviewepoch'] !== $modes['epoch']) {
            return 'review_disabled';
        }
        return work::matches_version($row, $proof, $links) ? null : 'source_unavailable';
    }

    /**
     * @param array $scope Исторические координаты назначения владельца.
     * @return bool Живая привязка заменена или закрыта.
     */
    private static function assignment_reassigned(array $scope): bool {
        global $DB;

        $sql = "SELECT 1
                  FROM {smoothlingua_grpassign} a
                  JOIN {smoothlingua_groupbind} b ON b.cfgid = a.cfgid AND b.groupid = a.groupid AND b.assignmentid = a.id
                 WHERE a.id = :assignmentid AND a.timeclosed IS NULL";
        return !$DB->record_exists_sql($sql, ['assignmentid' => $scope['assignmentid']]);
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param stdClass $row Точная работа.
     * @param array<int,stdClass> $links Попытки версии с их действующими отметками.
     * @param array $proof Текущий ответ владельца.
     * @param array $modes Действующие режимы.
     * @param array<string,array<int,stdClass>> $decisions Точные позиции.
     * @param bool $reconsider Подтверждение завершённой работы было утрачено и требуется перерасчёт.
     * @return array Состояния стадий, общий маршрут и желаемые позиции, без записи.
     */
    public static function inspect(
        cm_info $cm,
        stdClass $row,
        array $links,
        array $proof,
        array $modes,
        array $decisions,
        bool $reconsider = false,
    ): array {
        $route = self::stored($row);
        if (in_array($row->state, ['closed', 'superseded'], true) || ($row->state === 'reviewed' && !$reconsider)) {
            return $route;
        }
        $reason = self::precondition($row, $proof, $links, $modes);
        if ($reason === 'cycle_not_ready') {
            return self::awaiting($route, $modes);
        }
        if ($reason !== null) {
            return self::ended($row, $reason === 'superseded' ? 'superseded' : 'closed', $reason);
        }
        return self::eligible_route($cm, $row, $links, $proof['scope'], $modes, $decisions);
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param stdClass $row Точная работа.
     * @param array<int,stdClass> $links Сохранённые попытки.
     * @param array $scope Действующий источник.
     * @param array $modes Режимы курса.
     * @param array<string,array<int,stdClass>> $decisions Сохранённые позиции.
     * @return array Действующий маршрут.
     */
    private static function eligible_route(
        cm_info $cm,
        stdClass $row,
        array $links,
        array $scope,
        array $modes,
        array $decisions,
    ): array {
        $peer = self::stage_requirement($row, 'peer', $modes['peer'], $links);
        if ($peer === null) {
            $peer = self::peer_stage($cm, $row, $scope, $decisions['peer']);
        }
        if ($peer['reason'] === 'target_unavailable') {
            return self::ended($row, 'closed', 'target_unavailable');
        }
        $teacher = self::stage_requirement($row, 'teacher', $modes['teacher'], $links);
        if ($teacher === null) {
            $teacher = self::teacher_stage($cm, $scope, $peer['state'], $decisions['teacher'][0] ?? null);
        }
        $stages = compact('peer', 'teacher');
        if ($peer['state'] === 'pending' || $teacher['state'] === 'pending') {
            return ['state' => 'open', 'reason' => null, 'stages' => $stages];
        }
        if ($teacher['state'] === 'reviewed' || ($teacher['state'] !== 'unavailable' && $peer['state'] !== 'unavailable')) {
            return ['state' => 'reviewed', 'reason' => null, 'stages' => $stages];
        }
        $reason = $teacher['state'] === 'unavailable' ? $teacher['reason'] : $peer['reason'];
        return ['state' => 'blocked', 'reason' => $reason, 'stages' => $stages];
    }

    /**
     * @param stdClass $row Версия с текущим состоянием стадии.
     * @param string $kind Стадия.
     * @param bool $enabled Режим включён.
     * @param array<int,stdClass> $links Попытки версии.
     * @return array|null Готовый исход стадии или необходимость подбирать проверяющего.
     */
    private static function stage_requirement(stdClass $row, string $kind, bool $enabled, array $links): ?array {
        $current = $row->{$kind . 'state'};
        if ($current === 'reviewed') {
            return self::stage('reviewed');
        }
        if (!$enabled) {
            return $current === 'off'
                ? self::stage('off', $row->{$kind . 'reason'})
                : self::stage('cancelled', 'review_disabled');
        }
        $flag = work::FLAGS[$kind];
        foreach ($links as $link) {
            if ((bool) $link->requiresreview && !(bool) $link->$flag) {
                return null;
            }
        }
        return self::stage('off', 'already_reviewed');
    }

    /**
     * @param cm_info $cm Урок.
     * @param stdClass $row Работа.
     * @param array $scope Область источника.
     * @param array<int,stdClass> $decisions Приёмки и позиции по получателю.
     * @return array Действующая стадия взаимопроверки.
     */
    private static function peer_stage(cm_info $cm, stdClass $row, array $scope, array $decisions): array {
        $peers = reviewer::peers($cm, $row, $scope);
        if ($peers['recipients'] === []) {
            return self::stage('unavailable', $peers['reason']);
        }
        $pending = [];
        $counted = [];
        foreach ($peers['recipients'] as $userid) {
            $decision = $decisions[$userid] ?? null;
            if ($decision !== null && coverage::is_receipt($decision)) {
                $counted[] = (int) $decision->id;
            } else {
                $pending[] = $userid;
            }
        }
        return $pending === [] ? self::stage('reviewed', null, [], $counted) : self::stage('pending', null, $pending);
    }

    /**
     * @param cm_info $cm Урок.
     * @param array $scope Область источника.
     * @param string $peerstate Действующее состояние взаимопроверки.
     * @param stdClass|null $decision Общая позиция преподавателей.
     * @return array Действующая стадия преподавателя.
     */
    private static function teacher_stage(cm_info $cm, array $scope, string $peerstate, ?stdClass $decision): array {
        if ($decision !== null && coverage::is_receipt($decision)) {
            return self::stage('reviewed', null, [], [(int) $decision->id]);
        }
        if ($peerstate === 'pending') {
            return self::stage('waiting', 'waiting_peer');
        }
        return reviewer::has_teacher($cm, $scope)
            ? self::stage('pending', null, [0])
            : self::stage('unavailable', 'teacher_unavailable');
    }

    /**
     * @param stdClass $row Версия с сохранёнными состояниями.
     * @return array Исторический маршрут без новых позиций.
     */
    private static function stored(stdClass $row): array {
        $stages = [];
        foreach (work::KINDS as $kind) {
            $stages[$kind] = self::stage($row->{$kind . 'state'}, $row->{$kind . 'reason'});
        }
        return ['state' => $row->state, 'reason' => $row->reason, 'stages' => $stages];
    }

    /**
     * @param array $route Предыдущее состояние.
     * @param array $modes Действующие режимы.
     * @return array Временно заблокированная версия неполного цикла.
     */
    private static function awaiting(array $route, array $modes): array {
        $route['state'] = 'blocked';
        $route['reason'] = 'cycle_not_ready';
        foreach (work::KINDS as $kind) {
            $stage = $route['stages'][$kind];
            if ($stage['state'] === 'reviewed') {
                continue;
            }
            $route['stages'][$kind] = $modes[$kind] ? self::stage('unavailable', 'cycle_not_ready')
                : ($stage['state'] === 'off' ? $stage : self::stage('cancelled', 'review_disabled'));
        }
        return $route;
    }

    /**
     * @param stdClass $row Предыдущее состояние.
     * @param string $state Состояние закрытой или заменённой работы.
     * @param string $reason Причина прекращения маршрута.
     * @return array Закрытый маршрут с сохранёнными фактами.
     */
    public static function ended(stdClass $row, string $state, string $reason): array {
        $route = self::stored($row);
        $route['state'] = $state;
        $route['reason'] = $reason;
        foreach (work::KINDS as $kind) {
            $stage = $route['stages'][$kind];
            if (!in_array($stage['state'], ['reviewed', 'off'], true)
                    && !in_array($stage['reason'], ['reviewer_erased', 'reviewer_unmapped'], true)) {
                $route['stages'][$kind] = self::stage('cancelled', $reason);
            }
        }
        return $route;
    }

    /**
     * @param string $state Состояние стадии.
     * @param string|null $reason Причина.
     * @param list<int> $recipients Получатели, для которых нужна ожидающая позиция.
     * @param list<int> $counted Подтверждения, которые впервые завершают стадию.
     * @return array{state:string,reason:?string,recipients:list<int>,counted:list<int>} Расчёт стадии.
     */
    private static function stage(string $state, ?string $reason = null, array $recipients = [], array $counted = []): array {
        return compact('state', 'reason', 'recipients', 'counted');
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param stdClass $row Состояние до записи.
     * @param array<int,stdClass> $links Принятые попытки.
     * @param array<string,array<int,stdClass>> $decisions Текущие позиции.
     * @param array $route Вычисленный маршрут.
     * @param int $actorid Проверенный инициатор или системный 0.
     * @param bool $recordnotices Принимаются новые события, а не восстанавливается прежнее состояние.
     */
    public static function apply(
        cm_info $cm,
        stdClass $row,
        array $links,
        array $decisions,
        array $route,
        int $actorid,
        bool $recordnotices = true,
    ): void {
        global $DB;

        $changes = [];
        $now = time();
        foreach ($route['stages'] as $kind => $stage) {
            self::allocate($cm, $row, $kind, $stage['recipients'], $decisions[$kind], $actorid, $now);
            if ($stage['counted'] !== []) {
                $authors = coverage::stamp($kind, $links, $stage['counted']);
                if ($recordnotices && $stage['state'] === 'reviewed' && $authors !== []) {
                    notice::record((int) $row->courseid, (int) $row->lessonid, (int) $row->id, $kind, $authors, $now);
                }
            }
            if ($stage['state'] !== $row->{$kind . 'state'} || $stage['reason'] !== $row->{$kind . 'reason'}) {
                $changes[$kind . 'state'] = $stage['state'];
                $changes[$kind . 'reason'] = $stage['reason'];
            }
        }
        if ($route['state'] !== $row->state || $route['reason'] !== $row->reason) {
            $changes['state'] = $route['state'];
            $changes['reason'] = $route['reason'];
        }
        if ($changes === []) {
            return;
        }
        $DB->update_record('smoothlingua_reviewwork', $changes + ['id' => $row->id, 'timemodified' => $now]);
        foreach ($route['stages'] as $kind => $stage) {
            if (isset($changes[$kind . 'state'])) {
                audit::transitioned($cm, $actorid, (int) $row->id, $kind, $stage['state'], $stage['reason']);
            }
        }
        if (isset($changes['state'])) {
            audit::transitioned($cm, $actorid, (int) $row->id, 'work', $route['state'], $route['reason']);
        }
    }

    /**
     * @param cm_info $cm Урок выданной позиции.
     * @param stdClass $row Работа.
     * @param string $kind Стадия.
     * @param list<int> $recipients Действующие получатели.
     * @param array<int,stdClass> $decisions Сохранённые позиции.
     * @param int $actorid Инициатор или системный 0.
     * @param int $now Время новой выдачи.
     */
    private static function allocate(
        cm_info $cm,
        stdClass $row,
        string $kind,
        array $recipients,
        array $decisions,
        int $actorid,
        int $now,
    ): void {
        global $DB;

        $pending = array_fill_keys($recipients, true);
        foreach ($decisions as $recipientid => $decision) {
            if ($decision->state === 'pending' && !isset($pending[$recipientid])) {
                $DB->update_record('smoothlingua_reviewdecision', ['id' => $decision->id, 'state' => 'removed', 'queuekey' => null]);
            } else if ($decision->state !== 'removed') {
                unset($pending[$recipientid]);
            }
        }
        foreach ($pending as $recipientid => $unused) {
            $position = (object) [
                'workid' => $row->id, 'kind' => $kind, 'recipientid' => $recipientid,
                'state' => 'pending', 'timequeued' => $now, 'queuekey' => bin2hex(random_bytes(32)),
            ];
            if (isset($decisions[$recipientid])) {
                $position->id = $decisions[$recipientid]->id;
                $DB->update_record('smoothlingua_reviewdecision', $position);
            } else {
                $position->id = $DB->insert_record('smoothlingua_reviewdecision', $position);
            }
            audit::assigned($cm, $actorid, $position);
        }
    }
}
