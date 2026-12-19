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
use invalid_parameter_exception;
use mod_smoothlingua\local\player\review_source;
use moodle_exception;
use stdClass;
use Throwable;
use UnexpectedValueException;

/**
 * Принимает только подтверждённые владельцем версии и изменяет их маршрут под общей блокировкой.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class intake {
    /** @var list<string> Причины утраты доказательства в Privacy или Restore. */
    private const array LOSS_REASONS = ['reviewer_erased', 'reviewer_unmapped'];

    /**
     * @param int $attemptid Точный ID принятой владельцем попытки.
     * @return array{status:string,reviewid:?int} Исход идемпотентного приёма.
     */
    public static function accept_attempt(int $attemptid): array {
        return self::accept(static fn(): array => review_source::attempt($attemptid));
    }

    /**
     * @param int $cmid Точный урок назначения.
     * @param int $assignmentid Назначение с сохранёнными авторами и проходами.
     * @return array{status:string,reviewid:?int} Исход идемпотентного приёма.
     */
    public static function accept_cycle(int $cmid, int $assignmentid): array {
        return self::accept(static fn(): array => review_source::cycle($cmid, $assignmentid));
    }

    /**
     * @param callable():array $prove Проверка того же источника до и после захвата блокировок.
     * @return array{status:string,reviewid:?int} Исход приёма.
     */
    private static function accept(callable $prove): array {
        global $DB;

        $DB->mark_tables_for_primary('smoothlingua_attempt', 'smoothlingua_grpassign', 'smoothlingua_grpwork');
        $initial = $prove();
        $scope = $initial['scope'];
        if ($scope === null || in_array($initial['status'], ['stale', 'deleted'], true)) {
            return self::outcome($initial['status'] === 'deleted' ? 'deleted' : 'stale');
        }
        $cm = work::module($scope['courseid'], $scope['cmid']);
        if ($cm === null) {
            return self::outcome('deleted');
        }
        $key = identity::owner_scope($scope);
        try {
            return fences::write(
                $scope['courseid'],
                $scope['lessonsourcekey'],
                $scope['assignmentid'],
                $key,
                static function () use ($prove, $cm, $scope, $key): array {
                    $proof = $prove();
                    $fresh = $proof['scope'];
                    if ($fresh === null || $proof['status'] === 'deleted') {
                        return self::outcome($proof['status'] === 'deleted' ? 'deleted' : 'stale');
                    }
                    if ($fresh['lessonsourcekey'] !== $scope['lessonsourcekey'] || identity::owner_scope($fresh) !== $key) {
                        return self::outcome('stale');
                    }
                    return self::accept_current($cm, $key, $proof);
                },
            );
        } catch (Throwable $exception) {
            audit::failed($cm, 0, 'accept', 'work', fences::is_busy($exception) ? 'busy' : 'technical_failure');
            throw $exception;
        }
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param string $scopekey Ключ удерживаемой области.
     * @param array $proof Повторное доказательство владельца под блокировками.
     * @return array{status:string,reviewid:?int} Исход приёма.
     */
    private static function accept_current(cm_info $cm, string $scopekey, array $proof): array {
        global $DB;

        $status = $proof['status'];
        if ($status === 'stale') {
            return self::outcome('stale');
        }
        $modes = work::modes((int) $cm->course);
        if (!in_array($status, ['ready', 'inapplicable'], true) || !work::has_cycle_pin($proof)) {
            $awaiting = $status === 'awaiting' || (in_array($status, ['ready', 'inapplicable'], true)
                && !work::has_cycle_pin($proof));
            self::withhold($cm, $scopekey, $proof, $modes);
            return self::outcome($awaiting ? 'awaiting' : 'stale');
        }

        $sourcekey = $proof['attempts'] === [] ? null : identity::sourcekey($scopekey, array_keys($proof['attempts']));
        $existing = $sourcekey === null ? false : $DB->get_record('smoothlingua_reviewwork', ['sourcekey' => $sourcekey], 'id');
        if ($existing !== false) {
            $row = work::record((int) $existing->id);
            if ($row === null || !work::matches_scope($row, $proof['scope'])) {
                return self::outcome('stale');
            }
            self::apply_current($cm, $row, $proof, $modes, 0);
            return self::outcome('replayed', (int) $row->id);
        }

        $replacement = null;
        if ($sourcekey !== null && $status === 'ready' && $modes['epoch'] > 0 && $proof['scope']['reviewepoch'] === $modes['epoch']
                && array_any($proof['attempts'], static fn(array $member): bool => $member['requiresreview'])) {
            $replacement = self::register($cm, $proof, $scopekey, $sourcekey, $modes);
        }
        self::replace($cm, $scopekey, $replacement);
        return $replacement === null ? self::outcome('inapplicable') : self::outcome('accepted', $replacement);
    }

    /**
     * @param cm_info $cm Целевой урок.
     * @param array $proof Точная актуальная версия.
     * @param string $scopekey Ключ области.
     * @param string $sourcekey Ключ версии.
     * @param array $modes Режимы курса.
     * @return int Сохранённый ID принятой работы.
     */
    private static function register(cm_info $cm, array $proof, string $scopekey, string $sourcekey, array $modes): int {
        global $DB;

        $scope = $proof['scope'];
        $now = time();
        $reviewid = (int) $DB->insert_record('smoothlingua_reviewwork', [
            'courseid' => $scope['courseid'], 'cmid' => $scope['cmid'], 'nodeid' => $scope['nodeid'],
            'assignmentid' => $scope['sourcekind'] === 'cycle' ? $scope['assignmentid'] : null,
            'sourcekind' => $scope['sourcekind'], 'sourcekey' => $sourcekey, 'scopekey' => $scopekey,
            'reviewepoch' => $scope['reviewepoch'], 'state' => 'blocked', 'peerstate' => 'off', 'teacherstate' => 'off',
            'timecreated' => $now, 'timemodified' => $now,
        ]);
        foreach ($proof['attempts'] as $attemptid => $member) {
            $DB->insert_record('smoothlingua_reviewattempt', [
                'workid' => $reviewid, 'attemptid' => $attemptid, 'requiresreview' => (int) $member['requiresreview'],
            ]);
        }
        $row = work::record($reviewid);
        if ($row === null) {
            throw new \coding_exception('Registered review has no owned module.');
        }
        self::apply_current($cm, $row, $proof, $modes, 0);
        return $reviewid;
    }

    /**
     * @param cm_info $cm Точный урок.
     * @param string $key Область, в которой владелец доказал новую версию.
     * @param int|null $replacement ID зарегистрированной новой версии.
     */
    private static function replace(cm_info $cm, string $key, ?int $replacement): void {
        foreach (self::scope_works($cm, $key, "state <> :superseded", ['superseded' => 'superseded']) as $row) {
            if ((int) $row->id === $replacement) {
                continue;
            }
            $route = route::ended($row, 'superseded', 'superseded');
            route::apply($cm, $row, [], route::decisions($row), $route, 0);
            audit::superseded($cm, 0, (int) $row->id, $replacement);
        }
    }

    /**
     * @param cm_info $cm Точный урок.
     * @param string $key Область владельца.
     * @param array $proof Доказательство неполного или недоступного источника.
     * @param array $modes Действующие режимы.
     */
    private static function withhold(cm_info $cm, string $key, array $proof, array $modes): void {
        foreach (self::scope_works($cm, $key, '(state = :openstate OR state = :blockedstate)', [
            'openstate' => 'open', 'blockedstate' => 'blocked',
        ]) as $row) {
            self::apply_current($cm, $row, $proof, $modes, 0);
        }
    }

    /**
     * @param cm_info $cm Урок области.
     * @param string $key Ключ удерживаемой области.
     * @param string $statecondition Локальное SQL-условие по состоянию работы.
     * @param array $stateparameters Значения для условия состояний.
     * @return \Generator<stdClass> Точные версии области, читаемые ограниченными порциями.
     */
    private static function scope_works(cm_info $cm, string $key, string $statecondition, array $stateparameters): \Generator {
        global $DB;

        $cursor = 0;
        do {
            $ids = $DB->get_records_select(
                'smoothlingua_reviewwork',
                "courseid = :courseid AND cmid = :cmid AND scopekey = :scopekey AND id > :cursor
                    AND $statecondition",
                $stateparameters + ['courseid' => $cm->course, 'cmid' => $cm->id, 'scopekey' => $key, 'cursor' => $cursor],
                'id',
                'id',
                0,
                64,
            );
            foreach (array_keys($ids) as $id) {
                $cursor = (int) $id;
                $row = work::record($cursor);
                if ($row !== null) {
                    yield $row;
                }
            }
        } while (count($ids) === 64);
    }

    /**
     * @param int $reviewid Точный ID сохраняемой версии.
     * @param int|null $actorid Доказанный инициатор или null для задачи.
     */
    public static function reconcile(int $reviewid, ?int $actorid): void {
        $row = work::record($reviewid);
        if ($row === null || !in_array($row->state, ['open', 'blocked'], true)) {
            return;
        }
        $cm = work::module((int) $row->courseid, (int) $row->cmid, (int) $row->instanceid);
        if ($cm === null) {
            return;
        }
        $scope = work::stored_scope($row, work::links($row));
        try {
            fences::write(
                (int) $row->courseid,
                $row->lessonsourcekey,
                $scope['assignmentid'] ?? null,
                $row->scopekey,
                static function () use ($reviewid, $cm, $row, $scope, $actorid): void {
                    $fresh = work::record($reviewid);
                    if ($fresh === null || $fresh->scopekey !== $row->scopekey
                            || !in_array($fresh->state, ['open', 'blocked'], true)
                            || $fresh->lessonsourcekey !== $row->lessonsourcekey) {
                        return;
                    }
                    $links = work::links($fresh);
                    if (work::stored_scope($fresh, $links) !== $scope) {
                        return;
                    }
                    $proof = self::reconcile_proof($fresh, $links);
                    self::apply_current($cm, $fresh, $proof, work::modes((int) $cm->course), $actorid ?? 0);
                },
            );
        } catch (Throwable $exception) {
            audit::failed($cm, $actorid ?? 0, 'reconcile', 'work', fences::is_busy($exception) ? 'busy' : 'technical_failure');
            if (!$exception instanceof moodle_exception || $exception->module !== 'mod_smoothlingua'
                    || $exception->errorcode !== 'reviewsourceunavailable') {
                throw $exception;
            }
        }
    }

    /**
     * @param stdClass $row Действующая версия под блокировкой.
     * @param array<int,stdClass> $links Точные связи этой версии.
     * @return array Повторное доказательство источника.
     * @throws moodle_exception При нарушении целостности сохранённого источника.
     */
    private static function reconcile_proof(stdClass $row, array $links): array {
        try {
            return work::proof($row, $links);
        } catch (UnexpectedValueException $exception) {
            throw new moodle_exception('reviewsourceunavailable', 'mod_smoothlingua', previous: $exception);
        }
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param stdClass $row Версия.
     * @param array $proof Повторное доказательство источника.
     * @param array $modes Действующие настройки.
     * @param int $actorid Инициатор или системный 0.
     */
    private static function apply_current(cm_info $cm, stdClass $row, array $proof, array $modes, int $actorid): void {
        if (!in_array($row->state, ['open', 'blocked'], true)) {
            return;
        }
        $links = work::links($row);
        if (work::stored_scope($row, $links) === null) {
            $proof = ['status' => 'source_unavailable', 'scope' => null, 'attempts' => []];
        }
        $decisions = route::decisions($row);
        $route = route::inspect($cm, $row, $links, $proof, $modes, $decisions);
        route::apply($cm, $row, $links, $decisions, $route, $actorid);
        if ($route['state'] === 'superseded') {
            audit::superseded($cm, $actorid, (int) $row->id, null);
        }
    }

    /**
     * Снимает утраченное доказательство под блокировками и в транзакции вызывающего.
     *
     * @param int $reviewid Точная версия.
     * @param list<string> $lostkinds Стадии, потерявшие засчитанное решение.
     * @param string $reason Код удаления или отсутствующего отображения пользователя.
     */
    public static function invalidate_fenced(int $reviewid, array $lostkinds, string $reason): void {
        if (!in_array($reason, self::LOSS_REASONS, true)
                || count(array_unique($lostkinds)) !== count($lostkinds) || array_diff($lostkinds, work::KINDS) !== []) {
            throw new invalid_parameter_exception();
        }
        $row = work::record($reviewid);
        if ($row === null) {
            return;
        }
        $links = work::links($row);
        $cm = work::module((int) $row->courseid, (int) $row->cmid, (int) $row->instanceid);
        if ($cm === null || work::stored_scope($row, $links) === null) {
            return;
        }
        self::retract_stages($cm, $row, $links, $lostkinds, $reason);
        self::reconsider($cm, $row, $lostkinds !== []);
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param stdClass $row Точная работа.
     * @param array<int,stdClass> $links Её принятые попытки.
     * @param list<string> $lostkinds Стадии, потерявшие засчитанную запись.
     * @param string $reason Причина снятия факта.
     */
    private static function retract_stages(cm_info $cm, stdClass $row, array $links, array $lostkinds, string $reason): void {
        $affected = [];
        foreach ($lostkinds as $kind) {
            notice::retract((int) $row->id, $kind, time());
            foreach (coverage::clear($row, $kind, $links) as $id) {
                $affected[$id] = $id;
            }
        }
        self::mark_unavailable($cm, $row, $lostkinds, $reason);
        sort($affected, SORT_NUMERIC);
        foreach (array_chunk($affected, 64) as $batch) {
            self::reproject_fenced((int) $cm->id, $batch, $reason);
        }
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param stdClass $row Версия до утраты завершения.
     * @param list<string> $kinds Стадии без сохранившегося доказательства.
     * @param string $reason Точная причина утраты.
     */
    private static function mark_unavailable(cm_info $cm, stdClass $row, array $kinds, string $reason): void {
        global $DB;

        $changes = [];
        foreach ($kinds as $kind) {
            if ($row->{$kind . 'state'} === 'unavailable' && $row->{$kind . 'reason'} === $reason) {
                continue;
            }
            $changes[$kind . 'state'] = 'unavailable';
            $changes[$kind . 'reason'] = $reason;
        }
        if ($changes === []) {
            return;
        }
        $DB->update_record('smoothlingua_reviewwork', $changes + ['id' => $row->id, 'timemodified' => time()]);
        foreach ($kinds as $kind) {
            if (isset($changes[$kind . 'state'])) {
                audit::transitioned($cm, 0, (int) $row->id, $kind, 'unavailable', $reason);
            }
        }
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param stdClass $before Работа до инвалидирования.
     * @param bool $lostproof Была потеряна засчитанная запись стадии.
     */
    private static function reconsider(cm_info $cm, stdClass $before, bool $lostproof): void {
        $row = work::record((int) $before->id);
        if ($row === null || in_array($row->state, ['closed', 'superseded'], true) || ($row->state === 'reviewed' && !$lostproof)) {
            return;
        }
        $links = work::links($row);
        $proof = work::proof($row, $links);
        $modes = work::modes((int) $cm->course);
        $decisions = route::decisions($row);
        $reason = $row->state === 'reviewed' ? route::precondition($row, $proof, $links, $modes) : null;
        if ($reason !== null) {
            if (self::has_supported_completion($row, $links, $decisions)) {
                return;
            }
            $updated = route::ended($row, $reason === 'superseded' ? 'superseded' : 'closed', $reason);
        } else {
            $updated = route::inspect($cm, $row, $links, $proof, $modes, $decisions, $lostproof);
        }
        route::apply($cm, $row, $links, $decisions, $updated, 0, recordnotices: false);
        if ($updated['state'] === 'superseded') {
            audit::superseded($cm, 0, (int) $row->id, null);
        }
    }

    /**
     * @param stdClass $row Версия после удаления утраченной стадии.
     * @param array<int,stdClass> $links Точные применимые связи версии.
     * @param array<string,array<int,stdClass>> $decisions Сохранившиеся записи по стадиям.
     * @return bool Осталась фактически завершённая или независимо подтверждённая унаследованная стадия.
     */
    private static function has_supported_completion(stdClass $row, array $links, array $decisions): bool {
        foreach (work::KINDS as $kind) {
            if (self::inherits($row, $kind) && coverage::supports_inherited($row, $links, $kind)) {
                return true;
            }
            if ($row->{$kind . 'state'} === 'reviewed' && coverage::has_counted_proof($decisions[$kind])
                    && array_any($links, static fn(stdClass $link): bool => (bool) $link->requiresreview
                        && (bool) $link->{$kind . 'covered'})) {
                return true;
            }
        }
        return false;
    }

    /**
     * Пересчитывает отметки и зависимое унаследованное завершение под внешними блокировками.
     *
     * @param int $cmid Подтверждённый элемент курса.
     * @param list<int> $attemptids До 64 уникальных попыток этого элемента.
     * @param string $reason Утрата подтверждения либо целой версии при Privacy или Restore.
     */
    public static function reproject_fenced(int $cmid, array $attemptids, string $reason): void {
        if (!in_array($reason, self::LOSS_REASONS, true)) {
            throw new invalid_parameter_exception();
        }
        coverage::reproject($cmid, $attemptids);
        foreach (coverage::dependent_versions($cmid, $attemptids) as $reviewid) {
            self::repair_inherited($reviewid, $reason);
        }
    }

    /**
     * @param int $reviewid Версия, унаследованная стадия которой зависит от затронутой попытки.
     * @param string $reason Причина утраты более раннего доказательства.
     */
    private static function repair_inherited(int $reviewid, string $reason): void {
        $row = work::record($reviewid);
        if ($row === null) {
            return;
        }
        $links = work::links($row);
        if (work::stored_scope($row, $links) === null) {
            return;
        }
        $lost = [];
        foreach (work::KINDS as $kind) {
            if (self::inherits($row, $kind) && !coverage::supports_inherited($row, $links, $kind)) {
                $lost[] = $kind;
            }
        }
        if ($lost === []) {
            return;
        }
        $cm = work::module((int) $row->courseid, (int) $row->cmid, (int) $row->instanceid);
        if ($cm !== null) {
            self::mark_unavailable($cm, $row, $lost, $reason);
            self::reconsider($cm, $row, true);
        }
    }

    /**
     * @param stdClass $row Версия.
     * @param string $kind Стадия.
     * @return bool Стадию засчитали по более раннему покрытию.
     */
    private static function inherits(stdClass $row, string $kind): bool {
        return $row->{$kind . 'state'} === 'off' && $row->{$kind . 'reason'} === 'already_reviewed';
    }

    /**
     * @param string $status Исход приёма.
     * @param int|null $reviewid Зарегистрированная версия.
     * @return array{status:string,reviewid:?int} Результат для владельца.
     */
    private static function outcome(string $status, ?int $reviewid = null): array {
        return compact('status', 'reviewid');
    }
}
