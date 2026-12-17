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

use core\exception\coding_exception;
use core\output\renderer_base;
use core_user\fields;
use mod_smoothlingua\local\assignment\targets;
use mod_smoothlingua\local\meeting\access as meeting_access;
use mod_smoothlingua\local\speaking\access;
use mod_smoothlingua\local\speaking\conversation;
use mod_smoothlingua\local\speaking\roles;
use mod_smoothlingua\local\speaking\submission;
use moodle_url;
use mod_smoothlingua\local\review\result as review_projection;
use stdClass;
use Throwable;

/**
 * Подготавливает разрешённое содержимое чата для шаблона и обновлений.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class speaking_chat {
    /**
     * Возвращает отображаемое название упражнения.
     *
     * @param array $scope Разрешённый контекст.
     * @return string Название упражнения.
     */
    public static function title(array $scope): string {
        $placementid = $scope['placement']['placementid'] ?? null;
        $titles = $placementid === null ? [] : targets::work_titles($scope['publication'], [$placementid]);
        $title = $titles[$placementid] ?? '';
        return trim($title) === '' ? get_string('speakingchat', 'mod_smoothlingua') : $title;
    }

    /**
     * Формирует актуальное представление и запрошенную порцию истории.
     *
     * @param renderer_base $output Рендерер Moodle.
     * @param array $scope Разрешённый контекст.
     * @param int|null $after Курсор для новых записей.
     * @param int|null $before Курсор для старых записей.
     * @return array Разрешённые поля HTML и JSON.
     */
    public static function browser(renderer_base $output, array $scope, ?int $after, ?int $before): array {
        $chaturl = access::chat_url($scope);
        $history = self::history_page($output, $scope, $chaturl->params(), $after, $before);
        $state = self::state($scope);
        $review = self::review($scope, $state['acceptedid'] ?: null);
        return [
            'chaturl' => $chaturl->out(false),
            'workurl' => access::work_url($scope)->out(false),
            'state' => $state,
            'history' => $history,
            'reviewhtml' => $review === null ? '' : $output->render_from_template(
                'mod_smoothlingua/review_result', review_result::export($review),
            ),
        ];
    }

    /**
     * Разрешает переход к планированию из действующего совместного чата.
     *
     * @param array $scope Проверенный контекст чата.
     * @return string|null Канонический адрес планировщика.
     */
    public static function meeting_url(array $scope): ?string {
        $identity = $scope['identity'];
        $role = $scope['role'];
        if ($identity['ownertype'] !== 'joint' || $scope['readtier'] !== 'assignment' || !$scope['canwrite']
                || $role === null || $role['assignmentid'] !== $identity['ownerid']) {
            return null;
        }
        $courseid = (int) $scope['cm']->course;
        $cmid = (int) $scope['cm']->id;
        $nodeid = $identity['nodeid'];
        try {
            $plan = meeting_access::plan($courseid, $cmid, $nodeid, $scope['userid']);
        } catch (Throwable) {
            // Ошибка чтения планировщика не меняет доступ к чату.
            return null;
        }
        if ($plan['status'] !== 'allowed' || $plan['publication']['contentid'] !== $scope['publication']['contentid']
                || $plan['targetnodeid'] !== $role['targetnodeid']) {
            return null;
        }
        foreach ($plan['assignments'] as $assignment) {
            if ($assignment['assignmentid'] === $role['assignmentid'] && $assignment['groupid'] === $role['groupid']) {
                $params = compact('courseid', 'cmid', 'nodeid') + ['assignmentid' => $role['assignmentid']];
                return (new moodle_url('/mod/smoothlingua/meeting.php', $params))->out(false);
            }
        }
        return null;
    }

    /** Читает состояния ручной проверки только для принятой работы самого зрителя в показанном проходе. */
    public static function review(array $scope, ?int $attemptid): ?array {
        if ($scope['readtier'] === 'common') {
            return null;
        }
        if ($attemptid === null && !$scope['cansubmit']) {
            $attemptid = submission::history_attemptid($scope);
        }
        return $attemptid === null ? null : review_projection::for_attempt($scope['cm'], $scope['userid'], $attemptid);
    }

    /**
     * Формирует переписку в границах уже проверенной принятой попытки.
     *
     * @param renderer_base $output Рендерер Moodle.
     * @param array $scope Разрешённый контекст с включительной границей принятой работы.
     * @param int|null $before Исключающий курсор предыдущей страницы.
     * @param int $attemptid ID проверенной попытки для выдачи аудио.
     * @return array{messages:list<array>,hasmore:bool,oldest:?int,newest:?int} Оформленная порция.
     */
    public static function history(renderer_base $output, array $scope, ?int $before, int $attemptid): array {
        if (!is_int($scope['through'] ?? null) || $scope['through'] < 0 || $attemptid < 1) {
            throw new coding_exception('Accepted speaking history requires a verified attempt and boundary.');
        }
        $voiceparams = access::chat_url($scope)->params() + ['attemptid' => $attemptid]
            + array_intersect_key($scope, ['reviewid' => true, 'stage' => true]);
        return self::history_page($output, $scope, $voiceparams, null, $before);
    }

    /**
     * Оформляет записи чата одинаково для страницы, обновлений и принятой работы.
     *
     * @param renderer_base $output Рендерер Moodle.
     * @param array $scope Разрешённый контекст чтения.
     * @param array<string,int|string> $voiceparams Проверенные параметры выдачи аудио.
     * @param int|null $after Исключающий курсор новых записей.
     * @param int|null $before Исключающий курсор старых записей.
     * @return array{messages:list<array>,hasmore:bool,oldest:?int,newest:?int} Оформленная порция.
     */
    private static function history_page(
        renderer_base $output,
        array $scope,
        array $voiceparams,
        ?int $after,
        ?int $before,
    ): array {
        $history = conversation::history($scope, $after, $before);
        $history['messages'] = array_map(
            static fn(stdClass $message): array => self::message($output, $scope['userid'], $voiceparams, $message),
            $history['messages'],
        );
        return $history;
    }

    /**
     * Группирует первую порцию по локальным дням для полного представления.
     *
     * @param array $messages Порция оформленных сообщений.
     * @return list<array> Дни с заголовками и сообщениями.
     */
    public static function days(array $messages): array {
        $days = [];
        foreach ($messages as $message) {
            $day = $message['day'];
            $days[$day] ??= ['day' => $day, 'label' => $message['daylabel'], 'messages' => []];
            $days[$day]['messages'][] = $message;
        }
        return array_values($days);
    }

    /**
     * Формирует видимые надписи и применимые действия без передачи AccessScope в браузер.
     *
     * @param array $scope Разрешённый контекст.
     * @return array Состояние страницы.
     */
    private static function state(array $scope): array {
        $role = $scope['role'];
        $assignment = $scope['assignment'];
        $pass = $role['passno'] ?? null;
        $work = $scope['cansubmit'] && $scope['chat'] !== null
            ? submission::state($scope['chat'], $scope['userid'], $pass) : null;
        $draft = (int) ($work['draft']->attemptid ?? 0);
        $accepted = (int) ($work['accepted']->attemptid ?? 0);
        $write = $scope['canwrite'];
        $canedit = $write && ($accepted === 0 || $draft > 0);
        $swap = $role['swapstate'] ?? 'disabled';
        $component = 'mod_smoothlingua';
        return [
            'send' => $canedit,
            'done' => $canedit && $scope['cansubmit'] && ($work['proof'] ?? 0) > 0,
            'redo' => $write && $accepted > 0 && $draft === 0,
            'swap' => $write && $swap === 'available',
            'present' => $write && $role !== null,
            'passno' => $pass ?? 0,
            'confirmversion' => $role['confirmversion'] ?? 0,
            'workid' => $draft,
            'acceptedid' => $accepted,
            'through' => $scope['through'],
            'context' => $assignment === null ? get_string('speakingindividual', $component)
                : get_string('speakingjoint', $component),
            'group' => $role['groupname'] ?? $assignment['groupname'] ?? '',
            'members' => self::participants($scope),
            'role' => $role === null ? '' : self::role_label($scope, $role),
            'pass' => $role === null ? '' : get_string('speakingpassprogress', $component,
                (object) ['current' => $pass, 'total' => $role['passcount']]),
            'swapstatus' => $role === null ? '' : get_string('speakingswapstate_' . $swap, $component),
            'submission' => self::submission_label($scope, $accepted, $draft),
        ];
    }

    /**
     * Подписывает текущий или сохранённый состав при допуске его участника.
     *
     * @param array $scope Разрешённый контекст.
     * @return string Подпись именами Moodle.
     */
    public static function participants(array $scope): string {
        global $DB;
        if ($scope['readtier'] !== 'assignment') {
            return '';
        }
        if ($scope['role'] !== null) {
            $names = array_column($scope['role']['members'], 'nickname');
        } else {
            $fields = 'u.' . implode(', u.', fields::get_name_fields());
            $sql = "SELECT u.id, $fields
                      FROM {smoothlingua_grprole} r
                      JOIN {user} u ON u.id = r.userid
                     WHERE r.assignmentid = :assignmentid AND u.deleted = 0
                  ORDER BY r.roleindex ASC";
            $users = $DB->get_records_sql($sql, ['assignmentid' => $scope['assignment']['assignmentid']]);
            $names = array_map(fullname(...), $users);
        }
        return $names === [] ? '' : get_string('speakingmembers', 'mod_smoothlingua', implode(', ', $names));
    }

    /**
     * Подписывает текущую свою роль названием ветви или позицией.
     *
     * @param array $scope Разрешённый контекст.
     * @param array $role Текущая роль.
     * @return string Локализованная подпись.
     */
    private static function role_label(array $scope, array $role): string {
        $branch = $role['branchnodeid'];
        $placement = $branch === null ? null : array_column($scope['publication']['placements'], null, 'nodeid')[$branch] ?? null;
        $placementid = $placement['placementid'] ?? null;
        $titles = $placementid === null ? [] : targets::work_titles($scope['publication'], [$placementid]);
        $name = $titles[$placementid] ?? get_string('speakingposition', 'mod_smoothlingua', $role['roleindex']);
        return get_string('speakingrole', 'mod_smoothlingua', $name);
    }

    /**
     * Подписывает состояние собственной учебной работы.
     *
     * @param array $scope Разрешённый контекст.
     * @param int $accepted ID принятой попытки либо 0.
     * @param int $draft ID открытой повторной попытки либо 0.
     * @return string Локализованное состояние.
     */
    private static function submission_label(array $scope, int $accepted, int $draft): string {
        if (!$scope['canwrite']) {
            return get_string('speakingworkhistory', 'mod_smoothlingua');
        }
        if (!$scope['cansubmit']) {
            return '';
        }
        $key = $draft > 0 ? 'speakingworkdraft' : ($accepted > 0 ? 'speakingworkcomplete' : 'speakingnonewsubmission');
        return get_string($key, 'mod_smoothlingua');
    }

    /**
     * Формирует экранированную запись для полной страницы и обновлений.
     *
     * @param renderer_base $output Рендерер Moodle.
     * @param int $userid Пользователь, для которого оформляется запись.
     * @param array<string,int|string> $voiceparams Проверенные параметры выдачи аудио.
     * @param stdClass $message Метаданные сообщения.
     * @return array Поля записи и HTML из общего шаблона.
     */
    private static function message(renderer_base $output, int $userid, array $voiceparams, stdClass $message): array {
        $id = (int) $message->id;
        $created = (int) $message->timecreated;
        $date = usergetdate($created);
        $heading = [
            'author' => $message->kind === 'system' ? get_string('pluginname', 'mod_smoothlingua') : $message->authornick,
            'time' => userdate($created, get_string('strftimetime', 'langconfig')),
            'datetime' => gmdate(DATE_ATOM, $created),
        ];
        $content = match ($message->kind) {
            'system' => self::system_message($message),
            'voice' => ['audio' => (new moodle_url('/mod/smoothlingua/speakingvoice.php',
                $voiceparams + ['messageid' => $id]))->out(false)],
            'text' => ['istext' => true, 'text' => $message->body],
        };
        return [
            'id' => $id,
            'day' => sprintf('%04d-%02d-%02d', $date['year'], $date['mon'], $date['mday']),
            'daylabel' => userdate($created, get_string('strftimedate', 'langconfig')),
            'kind' => $message->kind,
            'own' => $message->userid !== null && (int) $message->userid === $userid,
            'html' => $output->render_from_template('mod_smoothlingua/speaking_message', ['id' => $id] + $heading + $content),
        ];
    }

    /**
     * Читает сохранённый снимок сообщения о ролях для вывода без пользовательских ID.
     *
     * @param stdClass $message Служебное сообщение.
     * @return array Подпись и роли для экранируемого шаблона.
     */
    private static function system_message(stdClass $message): array {
        $snapshot = roles::decode($message->body);
        $component = 'mod_smoothlingua';
        if ($message->systemkind === 'initial' && $snapshot['mode'] === 'agreement') {
            return ['system' => get_string('speakingagreeroles', $component)];
        }
        $roles = array_map(static fn(array $role): array => [
            'name' => $role['nickname'],
            'position' => $role['branchname'] ?? get_string('speakingposition', $component, $role['roleindex']),
        ], $snapshot['roles']);
        return [
            'system' => get_string('speakingpass', $component, (int) $message->passno),
            'private' => $roles === [] ? get_string('speakingrolesprivate', $component) : '',
            'roles' => $roles,
        ];
    }
}
