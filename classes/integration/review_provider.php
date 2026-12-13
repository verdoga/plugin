<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_smoothlingua\integration;

/**
 * Читает состояния существующих проверок для показа урока.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface review_provider {
    /**
     * Возвращает подтверждённое состояние проверки для точного контекста, попытки и вида.
     *
     * SmoothLingua запрашивает применимые виды последней принятой работы текущего пользователя.
     * Поставщик сверяет весь ключ со своей записью и возвращает каждое подтверждённое состояние один раз.
     * Ссылка указывает на собственный маршрут чтения поставщика для этой работы и вида или равна null.
     * Поставщик проверяет доступ текущего пользователя при выдаче ссылки и повторно при переходе.
     *
     * @param array{courseid:int,cmid:int,lessonid:int,userid:int} $context Курс, элемент курса, урок и пользователь.
     * @param list<array{ownerid:int,attemptid:int,kind:'peer'|'teacher'}> $works Владельцы, попытки и виды проверки.
     * @return list<array{
     *     courseid:int,cmid:int,lessonid:int,userid:int,ownerid:int,attemptid:int,
     *     kind:'peer'|'teacher',state:'pending'|'reviewed',url:?\moodle_url
     * }> Подтверждённые состояния и доступные ссылки.
     */
    public function outcomes(array $context, array $works): array;
}
