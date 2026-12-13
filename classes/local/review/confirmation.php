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
use moodle_url;
use stdClass;
use Throwable;

/**
 * Принимает подтверждение только по действующему ключу исходной позиции.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class confirmation {
    /**
     * Проверяет исходный текст до очистки Moodle и сохраняет значимые пробелы.
     *
     * @param string $comment Исходный текст формы или архива.
     * @return string|null Нормализованный комментарий без CR.
     * @throws invalid_parameter_exception При невалидном тексте или превышении ограничения.
     */
    public static function normalize_comment(string $comment): ?string {
        if (!mb_check_encoding($comment, 'UTF-8') || str_contains($comment, "\0")) {
            throw new invalid_parameter_exception();
        }
        $comment = str_replace(["\r\n", "\r"], "\n", $comment);
        if (mb_strlen($comment, 'UTF-8') > 10000) {
            throw new invalid_parameter_exception();
        }
        return preg_match('/\A[\p{Z}\x{9}-\x{D}\x{85}]*\z/u', $comment) === 1 ? null : $comment;
    }

    /**
     * Вызывается после штатной авторизации POST и Moodle-сессии.
     *
     * @param cm_info $cm Запрошенный урок.
     * @param int $userid Аутентифицированный проверяющий.
     * @param int $reviewid Точная версия.
     * @param string $kind Стадия подтверждения.
     * @param string $comment Исходный текст.
     * @param string $queuekey Ключ выданной позиции.
     * @return array{status:string,after:?array,successor:?moodle_url} Исход подтверждения.
     */
    public static function confirm(
        cm_info $cm,
        int $userid,
        int $reviewid,
        string $kind,
        string $comment,
        string $queuekey,
    ): array {
        global $USER;

        if ($userid < 1 || $userid !== (int) $USER->id || !in_array($kind, work::KINDS, true)) {
            return self::outcome('denied');
        }
        access::primary_reads();
        $row = work::record($reviewid);
        if ($row === null || !work::matches_module($cm, $row)) {
            return self::outcome('denied');
        }
        $scope = work::stored_scope($row, work::links($row));
        if ($scope === null || !reviewer::eligible($cm, $userid, $kind, $scope)) {
            audit::failed($cm, $userid, 'confirm', $kind, 'denied');
            return self::outcome('denied');
        }

        try {
            if (!identity::is_digest($queuekey)) {
                throw new invalid_parameter_exception();
            }
            $normalized = self::normalize_comment($comment);
        } catch (invalid_parameter_exception) {
            audit::failed($cm, $userid, 'confirm', $kind, 'invalid_input');
            return self::outcome('denied');
        }
        return self::with_fences($cm, $userid, $row, $scope, $kind, $normalized, $queuekey);
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param int $userid Действующий проверяющий.
     * @param stdClass $row Работа до захвата блокировок.
     * @param array $scope Область до захвата блокировок.
     * @param string $kind Стадия.
     * @param string|null $comment Нормализованный текст.
     * @param string $queuekey Исходный вызов формы.
     * @return array Исход операции после проверки актуальности.
     */
    private static function with_fences(
        cm_info $cm,
        int $userid,
        stdClass $row,
        array $scope,
        string $kind,
        ?string $comment,
        string $queuekey,
    ): array {
        try {
            $result = fences::write(
                (int) $row->courseid,
                $row->lessonsourcekey,
                $scope['assignmentid'],
                $row->scopekey,
                static function () use ($cm, $userid, $row, $scope, $kind, $comment, $queuekey): array {
                    $fresh = work::record((int) $row->id);
                    if ($fresh === null || !work::matches_module($cm, $fresh) || $fresh->scopekey !== $row->scopekey
                            || $fresh->lessonsourcekey !== $row->lessonsourcekey) {
                        return self::outcome('denied');
                    }
                    $links = work::links($fresh);
                    if (work::stored_scope($fresh, $links) !== $scope || !reviewer::eligible($cm, $userid, $kind, $scope)) {
                        return self::outcome('denied');
                    }
                    return self::record_action($cm, $userid, $fresh, $links, $kind, $comment, $queuekey);
                },
            );
        } catch (Throwable $exception) {
            audit::failed($cm, $userid, 'confirm', $kind, fences::is_busy($exception) ? 'busy' : 'technical_failure');
            return self::outcome('retry');
        }

        $status = $result['status'];
        if (in_array($status, ['denied', 'conflict', 'stale', 'closed'], true)) {
            audit::failed($cm, $userid, 'confirm', $kind, $status === 'closed' ? 'stale' : $status);
        }
        if ($status === 'stale') {
            $result['successor'] = access::successor($cm, $userid, (int) $row->id, $kind);
        }
        return $result;
    }

    /**
     * @param cm_info $cm Доказанный урок.
     * @param int $userid Действующий проверяющий.
     * @param stdClass $row Точная версия под блокировкой.
     * @param array<int,stdClass> $links Связанные попытки.
     * @param string $kind Стадия.
     * @param string|null $comment Нормализованный комментарий.
     * @param string $queuekey Ключ выданной позиции.
     * @return array Исход защищённой записи.
     */
    private static function record_action(
        cm_info $cm,
        int $userid,
        stdClass $row,
        array $links,
        string $kind,
        ?string $comment,
        string $queuekey,
    ): array {
        $decisions = route::decisions($row);
        $recipientid = $kind === 'peer' ? $userid : 0;
        $decision = $decisions[$kind][$recipientid] ?? null;
        if ($decision === null || ($decision->state === 'reviewed' && (int) $decision->reviewerid !== $userid)) {
            return self::outcome('denied');
        }

        $proof = work::proof($row, $links);
        $modes = work::modes((int) $row->courseid);
        $precondition = route::precondition($row, $proof, $links, $modes);
        $route = route::inspect($cm, $row, $links, $proof, $modes, $decisions);
        if ($kind === 'peer' && $modes['peer'] && !self::still_paired($cm, $row, $proof, $links, $userid)) {
            self::apply_if_unfinished($cm, $row, $links, $decisions, $route, $userid);
            return self::outcome('denied');
        }
        if ($row->state === 'superseded' || $precondition === 'superseded') {
            self::apply_if_unfinished($cm, $row, $links, $decisions, $route, $userid);
            return self::outcome('stale');
        }
        if ($row->state === 'closed' || $precondition !== null) {
            self::apply_if_unfinished($cm, $row, $links, $decisions, $route, $userid);
            return self::outcome('closed');
        }
        if ($decision->state === 'reviewed') {
            return self::replay($decision, $comment, $queuekey);
        }
        if (!access::has_allocation($route, $kind, $decision)) {
            self::apply_if_unfinished($cm, $row, $links, $decisions, $route, $userid);
            return self::outcome('stale');
        }
        if (!hash_equals($decision->queuekey, $queuekey)) {
            return self::outcome('stale');
        }
        self::persist($cm, $userid, $decision, $comment);
        $updated = route::inspect($cm, $row, $links, $proof, $modes, $decisions);
        route::apply($cm, $row, $links, $decisions, $updated, $userid);
        return self::outcome('accepted', $decision);
    }

    /**
     * @param cm_info $cm Доказанный урок.
     * @param stdClass $row Точная версия.
     * @param array $proof Действующий ответ владельца.
     * @param array<int,stdClass> $links Связанные попытки.
     * @param int $userid Субъект взаимопроверки.
     * @return bool Субъект остаётся в допущенном составе пар.
     */
    private static function still_paired(cm_info $cm, stdClass $row, array $proof, array $links, int $userid): bool {
        $scope = $proof['scope'];
        if ($scope === null || !work::matches_scope($row, $scope)) {
            $scope = work::stored_scope($row, $links);
        }
        return $scope !== null && in_array($userid, reviewer::peers($cm, $row, $scope)['recipients'], true);
    }

    /**
     * @param cm_info $cm Подтверждённый урок.
     * @param stdClass $row Прежнее состояние.
     * @param array<int,stdClass> $links Состав версии.
     * @param array $decisions Сохранённые позиции.
     * @param array $route Действующий расчёт.
     * @param int $userid Проверенный инициатор запроса.
     */
    private static function apply_if_unfinished(
        cm_info $cm,
        stdClass $row,
        array $links,
        array $decisions,
        array $route,
        int $userid,
    ): void {
        if (in_array($row->state, ['open', 'blocked'], true)) {
            route::apply($cm, $row, $links, $decisions, $route, $userid);
            if ($route['state'] === 'superseded') {
                audit::superseded($cm, $userid, (int) $row->id, null);
            }
        }
    }

    /**
     * @param cm_info $cm Подтверждённый элемент.
     * @param int $userid Автор подтверждения.
     * @param stdClass $decision Исходная позиция.
     * @param string|null $comment Нормализованный текст.
     */
    private static function persist(cm_info $cm, int $userid, stdClass $decision, ?string $comment): void {
        global $DB;

        $decision->reviewerid = $userid;
        $decision->comment = $comment;
        $decision->timeconfirmed = time();
        $decision->operationkey = $decision->queuekey;
        $decision->queuekey = null;
        $decision->state = 'reviewed';
        $DB->update_record('smoothlingua_reviewdecision', $decision);
        audit::confirmed($cm, $userid, $decision);
    }

    /**
     * @param stdClass $decision Принятая запись того же проверяющего.
     * @param string|null $comment Нормализованный текст повторного запроса.
     * @param string $key Ключ повторного действия.
     * @return array Исход идемпотентного действия.
     */
    private static function replay(stdClass $decision, ?string $comment, string $key): array {
        if (!coverage::is_receipt($decision) || !identity::is_digest($decision->operationkey)
                || !hash_equals($decision->operationkey, $key)) {
            return self::outcome('denied');
        }
        return self::outcome($decision->comment === $comment ? 'replayed' : 'conflict', $decision);
    }

    /**
     * @param string $status Исход.
     * @param stdClass|null $position Точная позиция, если её курсор разрешён для этого ответа.
     * @return array Результат без содержания задачи и отзыва.
     */
    private static function outcome(string $status, ?stdClass $position = null): array {
        $after = $position === null ? null : ['timequeued' => (int) $position->timequeued, 'positionid' => (int) $position->id];
        return ['status' => $status, 'after' => $after, 'successor' => null];
    }
}
