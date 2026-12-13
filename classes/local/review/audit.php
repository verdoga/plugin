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
use mod_smoothlingua\event\review_action_failed;
use mod_smoothlingua\event\review_assigned;
use mod_smoothlingua\event\review_confirmed;
use mod_smoothlingua\event\review_route_changed;
use mod_smoothlingua\event\review_superseded;
use stdClass;

/**
 * Пишет служебные факты маршрута без содержимого формы и данных обучающегося.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class audit {
    /**
     * @param cm_info $cm Подтверждённый элемент.
     * @param int $actorid Инициатор или 0 для задачи.
     * @param stdClass $decision Выданная позиция.
     */
    public static function assigned(cm_info $cm, int $actorid, stdClass $decision): void {
        $data = [
            'context' => $cm->context,
            'userid' => $actorid,
            'objectid' => (int) $decision->id,
            'other' => ['workid' => (int) $decision->workid, 'kind' => $decision->kind],
        ];
        if ($decision->kind === 'peer') {
            $data['relateduserid'] = (int) $decision->recipientid;
        }
        review_assigned::create($data)->trigger();
    }

    /**
     * @param cm_info $cm Подтверждённый элемент.
     * @param int $actorid Инициатор.
     * @param stdClass $decision Принятая позиция.
     */
    public static function confirmed(cm_info $cm, int $actorid, stdClass $decision): void {
        review_confirmed::create([
            'context' => $cm->context,
            'userid' => $actorid,
            'objectid' => (int) $decision->id,
            'other' => ['workid' => (int) $decision->workid, 'kind' => $decision->kind],
        ])->trigger();
    }

    /**
     * @param cm_info $cm Подтверждённый элемент.
     * @param int $actorid Инициатор или 0 для задачи.
     * @param int $workid Изменённая работа.
     * @param string $kind Область перехода.
     * @param string $state Сохранённое новое состояние.
     * @param string|null $reason Причина из доменного словаря.
     */
    public static function transitioned(
        cm_info $cm,
        int $actorid,
        int $workid,
        string $kind,
        string $state,
        ?string $reason,
    ): void {
        review_route_changed::create([
            'context' => $cm->context,
            'userid' => $actorid,
            'objectid' => $workid,
            'other' => compact('kind', 'state', 'reason'),
        ])->trigger();
    }

    /**
     * @param cm_info $cm Подтверждённый элемент.
     * @param int $actorid Инициатор или 0 для задачи.
     * @param int $workid Заменённая работа.
     * @param int|null $replacementworkid Зарегистрированная новая версия, если она требует проверки.
     */
    public static function superseded(cm_info $cm, int $actorid, int $workid, ?int $replacementworkid): void {
        review_superseded::create([
            'context' => $cm->context,
            'userid' => $actorid,
            'objectid' => $workid,
            'other' => ['replacementworkid' => $replacementworkid, 'reason' => 'superseded'],
        ])->trigger();
    }

    /**
     * Вызывает событие сбоя после отката или при отказе в уже доказанном контексте.
     *
     * @param cm_info $cm Подтверждённый элемент.
     * @param int $actorid Инициатор или 0 для задачи.
     * @param string $operation Операция.
     * @param string $kind Область отказа.
     * @param string $reason Допустимая причина отказа.
     */
    public static function failed(cm_info $cm, int $actorid, string $operation, string $kind, string $reason): void {
        review_action_failed::create([
            'context' => $cm->context,
            'userid' => $actorid,
            'other' => compact('operation', 'kind', 'reason'),
        ])->trigger();
    }
}
