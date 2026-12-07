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
 * Читает действующие назначения для отображения опубликованного урока.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface assignment_provider {
    /**
     * Возвращает независимые решения по запрошенным областям текущего пользователя.
     *
     * SmoothLingua вызывает настроенный компонент после проверки пользователя, курса, элемента курса и урока.
     * Контекст содержит группировку элемента и эффективный режим групп Moodle. Области и их непосредственные
     * ветви передаются в порядке публикации. Вложенное speaking использует ближайший блок variants, а вне него
     * областью служит сама задача с её текущим режимом individual, pair или group. У variants режим равен null.
     *
     * Поставщик читает свои действующие назначения, проверяет право пользователя и сопоставляет точные курс,
     * элемент курса, урок, пользователя, область и ветвь. Ключ каждой строки ответа совпадает со scopeid.
     * Состояние free разрешает перечисленные ветви с пустым списком назначений. Состояние assigned содержит
     * действующие составы и ровно их подтверждённые ветви. Состояние waiting содержит пустые списки.
     * Отсутствующий или некорректный ответ закрывает соответствующую управляемую область.
     *
     * Вне ветви branchid равен null. Непрозрачный id уникален в области, может сохраняться при смене личной роли
     * в том же составе и после отзыва не используется повторно. В individual указан только текущий пользователь
     * с groupid=null. В pair ровно два разных участника, в group не менее двух. Совместный состав включает
     * текущего пользователя и указывает группу текущего курса. SmoothLingua сверяет доступ к группе, группировку
     * и членство через Moodle Groups, а ветви проверяет по всей цепочке предков. Роль и ники передаются простым текстом.
     * Вызов только читает данные поставщика.
     *
     * @param array{
     *     courseid:int,cmid:int,lessonid:int,lessonsourceid:string,userid:int,groupingid:int,groupmode:int
     * } $context Проверенный контекст чтения Moodle.
     * @param list<array{
     *     nodeid:int,sourceid:string,type:'variants'|'task',branches:list<array{nodeid:int,sourceid:string}>,mode:?string
     * }> $scopes Области и их непосредственные ветви в авторском порядке.
     * @return array<int,array{
     *     scopeid:int,scopesourceid:string,courseid:int,cmid:int,lessonid:int,userid:int,
     *     state:'free'|'assigned'|'waiting',branches:list<int>,assignments:list<array{
     *         id:string,scopeid:int,branchid:?int,courseid:int,cmid:int,lessonid:int,userid:int,
     *         mode:'individual'|'pair'|'group',groupid:?int,role:?string,members:list<array{userid:int,nickname:string}>
     *     }>
     * }> Решения по стабильным ID областей.
     */
    public function assignments(array $context, array $scopes): array;
}
