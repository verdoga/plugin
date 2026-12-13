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

namespace mod_smoothlingua\output;

use core\exception\moodle_exception;
use mod_smoothlingua\local\assignment\context;
use mod_smoothlingua\local\speaking\access;
use mod_smoothlingua\local\speaking\submission;
use stdClass;

/**
 * Собирает постраничный список допущенных речевых чатов курса.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class speaking_index {
    /** @var int Количество видимых строк. */
    private const int PAGE_SIZE = 30;

    /** @var int Максимум исходных строк в одном запросе DML. */
    private const int BATCH_SIZE = 60;

    /**
     * Отбирает строки по допуску и представлению до заполнения видимой порции.
     *
     * @param int $courseid Курс.
     * @param int $userid Пользователь.
     * @param string $view Представление current, history или common.
     * @param int|null $before Исключающая верхняя граница идентификатора чата.
     * @return array{rows:list<array>,before:?int} Видимая порция и курсор следующей.
     */
    public static function page(int $courseid, int $userid, string $view, ?int $before): array {
        $rows = [];
        $last = null;
        do {
            $candidates = self::candidates($courseid, $userid, $view, $before);
            foreach ($candidates as $candidate) {
                $before = (int) $candidate->id;
                $row = self::row($courseid, $userid, $view, $candidate);
                if ($row === null) {
                    continue;
                }
                if (count($rows) === self::PAGE_SIZE) {
                    return ['rows' => $rows, 'before' => $last];
                }
                $rows[] = $row;
                $last = $before;
            }
        } while (count($candidates) === self::BATCH_SIZE);

        return ['rows' => $rows, 'before' => null];
    }

    /**
     * Читает очередную ограниченную порцию кандидатов без истории и аудио.
     *
     * @param int $courseid Курс.
     * @param int $userid Пользователь.
     * @param string $view Представление.
     * @param int|null $before Исключающая верхняя граница.
     * @return array<int,stdClass> Кандидаты по убывающему ID чата.
     */
    private static function candidates(int $courseid, int $userid, string $view, ?int $before): array {
        global $DB;
        $membership = "EXISTS (SELECT 1
                                 FROM {smoothlingua_grprole} r
                                WHERE r.assignmentid = c.ownerid AND r.userid = :member)";
        $criteria = $view === 'common'
            ? "c.ownertype = 'joint' AND c.publishedthroughid IS NOT NULL AND NOT $membership"
            : "(c.ownertype = 'individual' AND c.ownerid = :viewer) OR (c.ownertype = 'joint' AND $membership)";
        $cursor = $before === null ? '' : ' AND c.id < :before';
        $sql = "SELECT c.id, c.nodeid, c.ownertype, c.ownerid, cm.id AS cmid
                  FROM {smoothlingua_spchat} c
                  JOIN {smoothlingua_node} n ON n.id = c.nodeid
                  JOIN {smoothlingua} sl ON sl.lessonid = n.lessonid AND sl.course = :courseid
                  JOIN {course_modules} cm ON cm.instance = sl.id AND cm.course = sl.course
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'smoothlingua'
                 WHERE ($criteria)$cursor
              ORDER BY c.id DESC";
        $params = ['courseid' => $courseid, 'member' => $userid];
        if ($view !== 'common') {
            $params['viewer'] = $userid;
        }
        if ($before !== null) {
            $params['before'] = $before;
        }
        return $DB->get_records_sql($sql, $params, 0, self::BATCH_SIZE);
    }

    /**
     * Проверяет точный допуск и определяет принадлежность одной строки представлению.
     *
     * @param int $courseid Курс.
     * @param int $userid Пользователь.
     * @param string $view Представление.
     * @param stdClass $candidate Запись с идентификаторами чата и активности.
     * @return array|null Строка либо отсутствие допуска или совпадения с представлением.
     */
    private static function row(int $courseid, int $userid, string $view, stdClass $candidate): ?array {
        $cm = context::visible_cm((int) $candidate->cmid, $courseid, $userid);
        if ($cm === null) {
            return null;
        }
        $assignmentid = $candidate->ownertype === 'joint' ? (int) $candidate->ownerid : null;
        try {
            $scope = access::resolve($cm, (int) $candidate->nodeid, $userid, $assignmentid, (int) $candidate->id);
        } catch (moodle_exception $failure) {
            if ($failure->errorcode === 'assignmentaccessdenied') {
                return null;
            }
            throw $failure;
        }
        $role = $scope['role'];
        $work = $scope['cansubmit'] ? submission::state($scope['chat'], $userid, $role['passno'] ?? null) : null;
        if (self::view($scope, $work) !== $view) {
            return null;
        }
        $component = 'mod_smoothlingua';
        $review = speaking_chat::review($scope, isset($work['accepted']) ? (int) $work['accepted']->attemptid : null);
        $reviews = [];
        if ($review !== null && $review['state'] !== 'none') {
            foreach ($review['stages'] as $kind => $stage) {
                if ($stage['state'] !== 'off') {
                    $reviews[] = [
                        'label' => get_string('reviewstage_' . $kind, $component),
                        'status' => get_string('reviewstate_' . $stage['state'], $component),
                    ];
                }
            }
        }
        return [
            'reviews' => $reviews, 'reviewurl' => ($review['detailsurl'] ?? null)?->out(false),
            'url' => access::chat_url($scope)->out(false),
            'title' => speaking_chat::title($scope),
            'lesson' => format_string($cm->name, true, ['context' => $cm->context, 'escape' => false]),
            'context' => $scope['assignment'] === null ? get_string('speakingindividual', $component)
                : ($role['groupname'] ?? $scope['assignment']['groupname']),
            'members' => speaking_chat::participants($scope),
            'submission' => self::submission($scope, $work),
            'progress' => $role === null ? '' : get_string('speakingpassprogress', $component, (object) [
                'current' => $role['passno'], 'total' => $role['passcount'],
            ]),
            'swapstatus' => $role === null ? '' : get_string('speakingswapstate_' . $role['swapstate'], $component),
        ];
    }

    /**
     * Определяет представление из применимой личной работы и цикла назначения.
     *
     * @param array $scope Разрешённый контекст.
     * @param array|null $work Состояние собственной сдачи, если применима.
     * @return string Представление.
     */
    private static function view(array $scope, ?array $work): string {
        if ($scope['readtier'] === 'common') {
            return 'common';
        }
        if (!$scope['canwrite']) {
            return 'history';
        }
        $complete = $work === null ? ($scope['role']['complete'] ?? false)
            : ($work['accepted'] !== null && $work['draft'] === null);
        if ($scope['assignment']['swaproles'] ?? false) {
            $complete = $complete && $scope['role']['cyclecomplete'];
        }
        return $complete ? 'history' : 'current';
    }

    /**
     * Подписывает личную сдачу или готовность своей ветви, когда применимо.
     *
     * @param array $scope Разрешённый контекст.
     * @param array|null $work Состояние собственной сдачи.
     * @return string Подпись.
     */
    private static function submission(array $scope, ?array $work): string {
        if (!$scope['canwrite']) {
            return get_string('speakingworkhistory', 'mod_smoothlingua');
        }
        if (($work['draft'] ?? null) !== null) {
            return get_string('speakingworkdraft', 'mod_smoothlingua');
        }
        $submitted = $work === null ? ($scope['role']['complete'] ?? false) : ($work['accepted'] !== null);
        return get_string($submitted ? 'speakingworkcomplete' : 'speakingnonewsubmission', 'mod_smoothlingua');
    }
}
