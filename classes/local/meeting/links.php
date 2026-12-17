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

namespace mod_smoothlingua\local\meeting;

use core\url;
use mod_smoothlingua\local\assignment\targets;
use mod_smoothlingua\local\player\assignments;
use mod_smoothlingua\local\player\page_view;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\local\speaking\access as speaking_access;

/**
 * Учебные ссылки после проверки допуска к связям встречи.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class links {
    /**
     * Выдаёт один прямой адрес на каждый доступный опубликованный урок.
     *
     * @param list<array> $admittedgoals Допущенные учебные привязки.
     * @return array<int,array{cmid:int,label:string,url:url}>
     */
    public static function lessons(array $admittedgoals): array {
        $lessons = [];
        foreach ($admittedgoals as $goal) {
            $cmid = $goal['cmid'];
            if (!isset($lessons[$cmid])) {
                $title = $goal['publication']['title'];
                $lessons[$cmid] = [
                    'cmid' => $cmid,
                    'label' => $title !== '' ? $title : (string) $goal['cm']->name,
                    'url' => new url('/mod/smoothlingua/view.php', ['id' => $cmid]),
                ];
            }
        }
        ksort($lessons, SORT_NUMERIC);
        return $lessons;
    }

    /**
     * Проецирует только отдельно доступные задания и чаты из уже проверенных привязок.
     *
     * @param list<array> $goals Допущенные учебные привязки.
     * @param int $userid Участник встречи.
     * @return list<array{label:string,url:url}>
     */
    public static function activities(array $goals, int $userid): array {
        $bypublication = [];
        $chats = [];
        foreach ($goals as $index => $goal) {
            $publication = $goal['publication'];
            $key = $goal['cmid'] . ':' . $publication['contentid'];
            $bypublication[$key][$index] = $goal;
            $chats[$index] = self::chat($goal, $userid);
        }
        $tasks = [];
        foreach ($bypublication as $batch) {
            $tasks += self::activities_in_publication($batch, $userid);
        }

        $result = [];
        foreach (array_keys($goals) as $index) {
            $task = $tasks[$index] ?? null;
            if ($task !== null) {
                $result[] = $task;
            }
            if ($chats[$index] !== null) {
                $label = $task === null ? get_string('meetingopenchat', 'mod_smoothlingua')
                    : get_string('meetingopenchatnamed', 'mod_smoothlingua', $task['label']);
                $result[] = ['label' => $label, 'url' => $chats[$index]];
            }
        }
        return $result;
    }

    /**
     * Проверяет пути работ, затем читает заголовки только для допущенных размещений.
     *
     * @param array<int,array> $goals Привязки одной публикации в элементе курса.
     * @param int $userid Субъект.
     * @return array<int,array{label:string,url:url}> Допущенные ссылки с исходными ключами целей.
     */
    private static function activities_in_publication(array $goals, int $userid): array {
        $first = reset($goals);
        $cm = $first['cm'];
        $publication = $first['publication'];
        $overlay = assignments::resolve_progress($cm, $publication, $userid);
        $speaking = array_filter($goals, static fn(array $goal): bool => (bool) ($goal['placement']['speaking'] ?? false));
        $visible = snapshot::visible_speaking_paths($cm, $publication, $userid, $speaking, $overlay);
        $pages = array_column($publication['pages'], null, 'pageid');
        $areas = targets::areas($publication);
        $admitted = [];
        foreach ($goals as $index => $goal) {
            $placement = $goal['placement'];
            $page = $pages[$placement['pageid']] ?? null;
            $eligible = isset($speaking[$index]) ? isset($visible[$index]) : isset($overlay['visible'][$placement['placementid']]);
            if ($page === null || !$eligible) {
                continue;
            }
            $admitted[$index] = self::activity_route($goal, $page['locator'], $areas[$goal['nodeid']]['branchnodeid'] ?? null);
        }
        $titles = targets::work_titles($publication, array_column($admitted, 'placementid'));
        $result = [];
        foreach ($admitted as $index => $route) {
            $title = $titles[$route['placementid']] ?? '';
            $result[$index] = [
                'label' => $title !== '' ? $title : get_string('meetingopenactivity', 'mod_smoothlingua'),
                'url' => $route['url'],
            ];
        }
        return $result;
    }

    /**
     * Собирает адрес проверенного размещения.
     *
     * @param array $goal Допущенная привязка.
     * @param string $locator Локатор опубликованной страницы.
     * @param int|null $branch Назначенная авторская ветвь.
     * @return array{placementid:int,url:url} Редакция размещения и адрес.
     */
    private static function activity_route(array $goal, string $locator, ?int $branch): array {
        $params = ['id' => $goal['cmid'], 'page' => $locator];
        $params['assignment'] = page_view::encode_choices([$goal['targetnodeid'] => $goal['assignmentid']]);
        if ($branch !== null) {
            $params['variant'] = page_view::encode_choices([$goal['targetnodeid'] => $branch]);
        }
        return [
            'placementid' => $goal['placement']['placementid'],
            'url' => new url('/mod/smoothlingua/view.php', $params, "smoothlingua-node-{$goal['cmid']}-{$goal['nodeid']}"),
        ];
    }

    /**
     * Разрешает совместный чат для собственного текущего назначения.
     *
     * @param array $goal Проверенная привязка.
     * @param int $userid Участник встречи.
     * @return url|null Канонический адрес чата.
     */
    private static function chat(array $goal, int $userid): ?url {
        if (!($goal['placement']['speaking'] ?? false)) {
            return null;
        }
        return speaking_access::meeting_chat_url($goal['cm'], $goal['nodeid'], $userid, $goal['assignmentid']);
    }
}
