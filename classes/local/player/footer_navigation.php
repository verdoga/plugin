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

namespace mod_smoothlingua\local\player;

use core\exception\coding_exception;
use core\exception\moodle_exception;
use core_course\cm_info;
use core_course\modinfo;
use core_course\section_info;
use Generator;
use mod_smoothlingua\output\lesson;

/**
 * Выбирает нижние ссылки из допущенных страниц и порядка уроков в курсе.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class footer_navigation {
    /**
     * Проецирует две стороны нижней навигации для допущенного просмотра.
     *
     * @param cm_info $cm Текущий элемент курса из modinfo пользователя сеанса.
     * @param int $userid Пользователь сеанса Moodle.
     * @param list<array{locator:string,title:?string,sortindex:int}> $pages Допущенные листы в авторском порядке.
     * @param string|null $locator Точный локатор открытого листа, если он есть.
     * @return array{previous:?array{kind:'page'|'lesson',url:string,label:string},
     *     next:?array{kind:'page'|'lesson',url:string,label:string},haslinks:bool}
     */
    public static function project(cm_info $cm, int $userid, array $pages, ?string $locator): array {
        $index = $locator === null ? null : array_find_key(
            $pages,
            static fn(array $page): bool => $page['locator'] === $locator,
        );
        if ($index === null) {
            return ['previous' => null, 'next' => null, 'haslinks' => false];
        }

        $cmid = (int) $cm->id;
        $previous = isset($pages[$index - 1]) ? self::page_link($cmid, $pages[$index - 1], 'lessonpreviouspage') : null;
        $next = isset($pages[$index + 1]) ? self::page_link($cmid, $pages[$index + 1], 'lessonnextpage') : null;
        if ($previous === null || $next === null) {
            $modinfo = $cm->get_modinfo();
            if ($userid !== (int) $modinfo->get_user_id()) {
                throw new coding_exception('Footer navigation requires modinfo for the lesson viewer.');
            }
            $lessons = self::course_lessons($modinfo);
            $position = array_find_key($lessons, static fn(cm_info $item): bool => (int) $item->id === $cmid);
            if ($position !== null) {
                $previous ??= self::find_lesson_link($lessons, $position, -1, $userid);
                $next ??= self::find_lesson_link($lessons, $position, 1, $userid);
            }
        }
        return ['previous' => $previous, 'next' => $next, 'haslinks' => $previous !== null || $next !== null];
    }

    /**
     * Собирает линейный порядок уроков, сохраняя позицию открытого урока даже вне выдачи курса.
     *
     * @param modinfo $modinfo Информация о курсе для текущего пользователя.
     * @return list<cm_info> Уроки в порядке разделов и вложенных подразделов.
     */
    private static function course_lessons(modinfo $modinfo): array {
        $sections = $modinfo->get_section_info_all();
        ksort($sections, SORT_NUMERIC);
        $lessons = [];
        foreach ($sections as $section) {
            if (!$section->is_delegated()) {
                foreach (self::section_lessons($section) as $lesson) {
                    $lessons[] = $lesson;
                }
            }
        }
        return $lessons;
    }

    /**
     * Вставляет содержимое делегированного раздела на месте его контейнера.
     *
     * @param section_info $section Раздел курса.
     * @return Generator<int,cm_info> Порядок уроков внутри раздела.
     */
    private static function section_lessons(section_info $section): Generator {
        foreach ($section->get_sequence_cm_infos() as $cm) {
            $delegated = $cm->get_delegated_section_info();
            if ($delegated !== null) {
                yield from self::section_lessons($delegated);
            } else if ($cm->modname === 'smoothlingua') {
                yield $cm;
            }
        }
    }

    /**
     * Ищет ближайший допущенный урок с доступной граничной страницей.
     *
     * @param list<cm_info> $lessons Уроки в линейном порядке курса.
     * @param int $position Позиция открытого урока.
     * @param -1|1 $step Направление обхода.
     * @param int $userid Пользователь сеанса Moodle.
     * @return array{kind:'lesson',url:string,label:string}|null
     */
    private static function find_lesson_link(array $lessons, int $position, int $step, int $userid): ?array {
        $courseid = (int) $lessons[$position]->course;
        for ($index = $position + $step; isset($lessons[$index]); $index += $step) {
            $cm = $lessons[$index];
            if ((int) $cm->course !== $courseid || $cm->deletioninprogress || $cm->uservisible !== true
                    || $cm->get_section_info()?->uservisible !== true || $cm->get_url() === null) {
                continue;
            }
            if (!has_capability('mod/smoothlingua:view', $cm->context, $userid)
                    || ($cm->is_stealth() && !has_capability('moodle/course:viewhiddenactivities', $cm->context, $userid))) {
                continue;
            }
            $link = self::lesson_link($cm, $userid, $step);
            if ($link !== null) {
                return $link;
            }
        }
        return null;
    }

    /**
     * Подтверждает публикацию цели, с одним повтором при смене её указателя.
     *
     * @param cm_info $cm Уже допущенный соседний урок.
     * @param int $userid Пользователь сеанса Moodle.
     * @param -1|1 $step Направление перехода.
     * @return array{kind:'lesson',url:string,label:string}|null
     */
    private static function lesson_link(cm_info $cm, int $userid, int $step): ?array {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $snapshot = snapshot::read($cm, $cm->context, $userid);
                $pages = $snapshot->visible_pages();
                $snapshot->assert_current();
            } catch (moodle_exception $exception) {
                if ($exception->module !== 'mod_smoothlingua'
                        || !in_array($exception->errorcode, ['lessonchanged', 'lessonunpublished', 'invalidcontentlink'], true)) {
                    throw $exception;
                }
                if ($exception->errorcode !== 'lessonchanged') {
                    return null;
                }
                continue;
            }
            if ($pages === []) {
                return null;
            }
            $boundary = $step < 0 ? $pages[array_key_last($pages)] : $pages[0];
            $key = $step < 0 ? 'lessonpreviouslesson' : 'lessonnextlesson';
            return [
                'kind' => 'lesson',
                'url' => page_view::view_url((int) $cm->id, $boundary['locator'])->out(false),
                'label' => get_string($key, 'mod_smoothlingua', lesson::lesson_title($snapshot->lesson())),
            ];
        }
        return null;
    }

    /**
     * Формирует ссылку на другой допущенный лист того же урока.
     *
     * @param int $cmid Элемент курса.
     * @param array{locator:string,title:?string,sortindex:int} $page Метаданные целевого листа.
     * @param string $key Ключ локализованной подписи направления.
     * @return array{kind:'page',url:string,label:string}
     */
    private static function page_link(int $cmid, array $page, string $key): array {
        return [
            'kind' => 'page',
            'url' => page_view::view_url($cmid, $page['locator'])->out(false),
            'label' => get_string($key, 'mod_smoothlingua', lesson::page_title($page)),
        ];
    }
}
