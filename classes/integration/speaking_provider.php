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
 * Читает личные сдачи речевой практики и доступные чаты текущего пользователя.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface speaking_provider {
    /**
     * Возвращает сведения по полному ключу личной сдачи SpeakingKey.
     *
     * Задачи передаются по порядку после нормализации текущей разрешённой топологии и назначений.
     * ownerpath содержит стабильные ID охватывающих variants, variant и step в порядке от предка к задаче.
     * [null] представляет личный режим, в том числе внутри свободной ветви.
     * Совместный браузерный ответ всегда включает положительный номер прохода.
     * Старые ответы совместимой личной практики используют scopeid и branchid без passno.
     * Долговременное доказательство для пересчёта цикла принадлежит локальному владельцу речевой сдачи.
     * ID назначения относится к одной действующей выдаче, сохраняется при смене личной роли в том же составе
     * и не используется повторно после отзыва или выдачи другого состава.
     *
     * submitted=true подтверждает принятую личную сдачу из долговременных данных по всему ключу.
     * submitted=false означает достоверно ожидаемую сдачу. При отсутствии или неоднозначности совпадения
     * по полному ключу факт сдачи остаётся неизвестным (null).
     *
     * Для page читаются личный статус и доступный существующий чат каждой действующей строки.
     * Ссылка указывает на собственный маршрут чтения поставщика и проверяется независимо от факта сдачи.
     * Поставщик проверяет доступ при выдаче ссылки и повторно при переходе. При отсутствии доступного чата url=null.
     * Для answers передаются только задачи нужных владельцев ключей. Читаются только личные факты сдачи,
     * без чтения целей чата, встречи или истории соседних областей. Во всех строках ответа url=null.
     *
     * @param array{
     *     courseid:int,cmid:int,lessonid:int,lessonsourceid:string,userid:int,groupingid:int,groupmode:int
     * } $context Проверенный контекст урока, пользователя и действующего режима групп Moodle.
     * @param list<array{
     *     nodeid:int,sourceid:string,scopeid:int,branchid:?int,ownerpath:list<int>,mode:string,
     *     assignments:list<array{
     *         assignmentid:int,targetnodeid:int,branchnodeid:?int,passno:int,passcount:int,roleindex:int,
     *         mode:'pair'|'group',groupid:int,members:list<array{userid:int,nickname:string}>
     *     }|null>
     * }> $tasks Допущенные задачи и действующие личные назначения в порядке запроса.
     * @param 'page'|'answers' $purpose Чтение страницы или подтверждение доступа к авторскому ключу ответов.
     * @return list<array{
     *     courseid:int,cmid:int,lessonid:int,nodeid:int,userid:int,targetnodeid:int,branchnodeid:?int,
     *     ownerpath:list<int>,assignmentid:?int,passno:?int,submitted:?bool,url:?\moodle_url
     * }> Ключи личных сдач, статусы и доступные ссылки чата.
     */
    public function status(array $context, array $tasks, string $purpose): array;
}
