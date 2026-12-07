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
 * Читает доступные представления существующих встреч для действующих составов пользователя.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface meeting_provider {
    /**
     * Возвращает доступные цели встреч по полным ключам запрошенных составов.
     *
     * Страница передаёт нормализованные маршруты после проверки текущего пользователя, топологии и членства.
     * В ownerpath перечислены стабильные ID охватывающих variants, variant и step в порядке от предка к задаче.
     * Вне ветви branchid равен null. Для каждой цели assignmentid совпадает с ID действующего назначения.
     *
     * Поставщик сопоставляет весь ключ с существующей встречей и проверяет доступ пользователя. По одному ключу
     * допускается только одна однозначная цель. Если подходящей доступной встречи нет, ключ опускается.
     * URL ведёт на собственный локальный HTTP(S) маршрут чтения поставщика с безопасными идентификаторами.
     * При переходе владелец маршрута заново проверяет Moodle-сессию, полномочия и доступ к задаче и назначению.
     * Чтение встречи выполняется независимо от чата и факта личной сдачи, без изменения записей.
     *
     * @param array{
     *     courseid:int,cmid:int,lessonid:int,lessonsourceid:string,userid:int,groupingid:int,groupmode:int
     * } $context Проверенный контекст урока, пользователя и действующего режима групп Moodle.
     * @param list<array{
     *     nodeid:int,sourceid:string,scopeid:int,branchid:?int,ownerpath:list<int>,mode:'pair'|'group',
     *     assignments:list<array{
     *         id:string,scopeid:int,branchid:?int,courseid:int,cmid:int,lessonid:int,userid:int,
     *         mode:'pair'|'group',groupid:int,role:?string,members:list<array{userid:int,nickname:string}>
     *     }>
     * }> $tasks Допущенные задачи с собственными действующими назначениями пары или группы в порядке запроса.
     * @return list<array{
     *     courseid:int,cmid:int,lessonid:int,nodeid:int,sourceid:string,userid:int,scopeid:int,branchid:?int,
     *     ownerpath:list<int>,assignmentid:?string,url:\moodle_url
     * }> Полные ключи и защищённые ссылки существующих встреч.
     */
    public function targets(array $context, array $tasks): array;
}
