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

use core\exception\moodle_exception;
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
        $result = [];
        foreach ($goals as $goal) {
            $task = self::activity($goal, $userid);
            $chat = self::chat($goal, $userid);
            if ($task !== null) {
                $result[] = $task;
            }
            if ($chat !== null) {
                $label = $task === null ? get_string('meetingopenchat', 'mod_smoothlingua')
                    : get_string('meetingopenchatnamed', 'mod_smoothlingua', $task['label']);
                $result[] = ['label' => $label, 'url' => $chat];
            }
        }
        return $result;
    }

    /**
     * Проверяет доступ к размещению и строит штатный адрес текущей страницы.
     *
     * @param array $goal Проверенная привязка.
     * @param int $userid Участник встречи.
     * @return array{label:string,url:url}|null
     */
    private static function activity(array $goal, int $userid): ?array {
        $placement = $goal['placement'];
        $cm = $goal['cm'];
        $publication = $goal['publication'];
        if ($placement['speaking'] ?? false) {
            if (!snapshot::can_access_speaking($cm, $publication, $userid, $goal['nodeid'], $goal['assignmentid'])) {
                return null;
            }
        } else if (!isset(assignments::resolve_progress($cm, $publication, $userid)['visible'][$placement['placementid']])) {
            return null;
        }
        $page = array_column($publication['pages'], null, 'pageid')[$placement['pageid']] ?? null;
        if ($page === null) {
            return null;
        }
        $params = ['id' => $goal['cmid'], 'page' => $page['locator']];
        $params['assignment'] = page_view::encode_choices([$goal['targetnodeid'] => $goal['assignmentid']]);
        $branch = targets::areas($publication)[$goal['nodeid']]['branchnodeid'] ?? null;
        if ($branch !== null) {
            $params['variant'] = page_view::encode_choices([$goal['targetnodeid'] => $branch]);
        }
        $url = new url('/mod/smoothlingua/view.php', $params, "smoothlingua-node-{$goal['cmid']}-{$goal['nodeid']}");
        $title = targets::work_titles($publication, [$placement['placementid']])[$placement['placementid']] ?? '';
        return ['label' => $title !== '' ? $title : get_string('meetingopenactivity', 'mod_smoothlingua'), 'url' => $url];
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
        try {
            $scope = speaking_access::resolve($goal['cm'], $goal['nodeid'], $userid, $goal['assignmentid'], null);
        } catch (moodle_exception $exception) {
            if ($exception->module === 'mod_smoothlingua' && $exception->errorcode === 'assignmentaccessdenied') {
                return null;
            }
            throw $exception;
        }
        return $scope['readtier'] === 'assignment' && $scope['canwrite'] ? speaking_access::chat_url($scope) : null;
    }
}
