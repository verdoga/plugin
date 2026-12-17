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

namespace mod_smoothlingua\local\speaking;

use cm_info;
use mod_smoothlingua\local\player\review_source;
use mod_smoothlingua\local\review\access as review_access;
use core\exception\moodle_exception;
use mod_smoothlingua\local\assignment\context;
use mod_smoothlingua\local\assignment\groups;
use mod_smoothlingua\local\assignment\targets;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\player\page_view;
use mod_smoothlingua\local\player\snapshot;
use moodle_url;
use stdClass;

/**
 * Разрешает актуальную работу и историю по постоянному ключу чата.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class access {
    /**
     * Разрешает чтение чата и определяет доступные действия.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $nodeid Постоянный ID речевой ноды.
     * @param int $userid Субъект Moodle.
     * @param int|null $assignmentid Владелец совместного чата.
     * @param int|null $chatid Устойчивый ID, если предъявлен.
     * @return array Допуск AccessScope по договору речевой практики.
     */
    public static function resolve(cm_info $cm, int $nodeid, int $userid, ?int $assignmentid, ?int $chatid): array {
        [$scope, $readable] = self::inspect($cm, $nodeid, $userid, $assignmentid, $chatid);
        if (!$readable) {
            self::deny();
        }
        return $scope;
    }

    /**
     * Возвращает ссылку на допущенный совместный чат встречи или на его пустой контекст.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $nodeid Постоянный ID речевой ноды.
     * @param int $userid Субъект Moodle.
     * @param int $assignmentid Владелец совместного чата.
     * @return moodle_url|null Адрес текущей совместной переписки.
     */
    public static function meeting_chat_url(cm_info $cm, int $nodeid, int $userid, int $assignmentid): ?moodle_url {
        try {
            [$scope, $readable] = self::inspect($cm, $nodeid, $userid, $assignmentid, null, withsubmission: false);
        } catch (moodle_exception $exception) {
            if ($exception->module === 'mod_smoothlingua' && $exception->errorcode === 'assignmentaccessdenied') {
                return null;
            }
            throw $exception;
        }
        return $readable && $scope['readtier'] === 'assignment' && $scope['canwrite'] ? self::chat_url($scope) : null;
    }

    /** Разрешает только неизменяемую границу конкретной речевой сдачи текущему проверяющему. */
    public static function review_scope(cm_info $cm, int $userid, int $attemptid, int $reviewid, string $stage): ?array {
        return self::read_primary(static function () use ($cm, $userid, $attemptid, $reviewid, $stage): ?array {
            global $DB;
            $member = review_access::for_source($cm, $userid, $reviewid, $stage, $attemptid);
            if ($member === null || !$member['speaking'] || $member['chatid'] < 1 || $member['throughmessageid'] < 1) {
                return null;
            }
            $attempt = review_source::attempt_row($attemptid);
            if ($attempt === null || (int) $attempt->cmid !== (int) $cm->id || (int) $attempt->courseid !== (int) $cm->course
                    || (int) $attempt->nodeid !== $member['nodeid'] || (int) $attempt->userid !== $member['userid']
                    || (int) $attempt->speakingchatid !== $member['chatid']
                    || ($attempt->assignmentid === null ? null : (int) $attempt->assignmentid) !== $member['assignmentid']
                    || ($attempt->passno === null ? null : (int) $attempt->passno) !== $member['passno']) {
                return null;
            }
            $through = submission::accepted_boundary(
                $cm, (int) $attempt->lessonid, $member['nodeid'], $member['userid'], $attemptid, $member['chatid'],
                $member['assignmentid'], $member['passno'],
            );
            if ($through !== $member['throughmessageid']) {
                return null;
            }
            $identity = [
                'nodeid' => $member['nodeid'], 'ownertype' => $member['assignmentid'] === null ? 'individual' : 'joint',
                'ownerid' => $member['assignmentid'] ?? $member['userid'],
            ];
            $chat = $DB->get_record('smoothlingua_spchat', $identity + ['id' => $member['chatid']]);
            return $chat === false ? null : [
                'cm' => $cm, 'lessonid' => (int) $attempt->lessonid, 'userid' => $userid, 'identity' => $identity,
                'chat' => $chat, 'readtier' => 'review', 'through' => $through, 'canwrite' => false,
                'cansubmit' => false, 'assignment' => null, 'role' => null, 'reviewid' => $reviewid, 'stage' => $stage,
            ];
        });
    }

    /**
     * Проверяет собственный контекст команды, допуская устаревшую форму до создания чата.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $nodeid Постоянный ID речевой ноды.
     * @param int $userid Автор команды.
     * @param int|null $assignmentid Владелец совместного чата.
     * @param int|null $chatid Устойчивый ID, если предъявлен.
     * @return array{0:array,1:bool} Подтверждённый контекст и право выдачи его как AccessScope.
     */
    public static function for_action(cm_info $cm, int $nodeid, int $userid, ?int $assignmentid, ?int $chatid): array {
        [$scope, $readable] = self::inspect($cm, $nodeid, $userid, $assignmentid, $chatid);
        if ($scope['readtier'] === 'common'
                || (!$readable && ($scope['area'] === null || ($assignmentid !== null
                    && $scope['assignment']['targetnodeid'] !== $scope['area']['targetnodeid'])))) {
            self::deny();
        }
        return [$scope, $readable];
    }

    /**
     * Формирует адрес прочитанного чата или допущенного пустого контекста.
     *
     * @param array $scope AccessScope.
     * @return moodle_url Канонический адрес речевой практики.
     */
    public static function chat_url(array $scope): moodle_url {
        $identity = $scope['identity'];
        $params = ['cmid' => (int) $scope['cm']->id, 'nodeid' => $identity['nodeid']];
        if ($identity['ownertype'] === 'joint') {
            $params['assignmentid'] = $identity['ownerid'];
        }
        if ($scope['chat'] !== null) {
            $params['chatid'] = (int) $scope['chat']->id;
        }
        return new moodle_url('/mod/smoothlingua/speaking.php', $params);
    }

    /**
     * Формирует адрес текущей учебной работы по допуску плеера.
     *
     * @param array $scope Проверенный контекст для ссылки на урок.
     * @return moodle_url Доступная нода текущей публикации или урок.
     */
    public static function work_url(array $scope): moodle_url {
        $cm = $scope['cm'];
        $params = ['id' => (int) $cm->id];
        if ($scope['area'] === null || ($scope['publication']['format'] ?? null) === null) {
            return new moodle_url('/mod/smoothlingua/view.php', $params);
        }

        [$placement, $role] = $scope['cansubmit']
            ? [$scope['placement'], $scope['role']]
            : self::read_primary(static fn(): array => self::work_destination($scope));
        if ($placement !== null) {
            foreach ($scope['publication']['pages'] as $page) {
                if ($page['pageid'] === $placement['pageid']) {
                    $params['page'] = $page['locator'];
                    break;
                }
            }
        }
        if ($role !== null) {
            $params['assignment'] = page_view::encode_choices([$role['targetnodeid'] => $role['assignmentid']]);
        }
        return new moodle_url('/mod/smoothlingua/view.php', $params);
    }

    /** Проверяет ключ, сохранённое владение, текущую роль и предел чтения. */
    private static function inspect(
        cm_info $cm,
        int $nodeid,
        int $userid,
        ?int $assignmentid,
        ?int $chatid,
        bool $withsubmission = true,
    ): array {
        if ($nodeid < 1 || ($assignmentid !== null && $assignmentid < 1) || ($chatid !== null && $chatid < 1)) {
            self::deny();
        }
        return self::read_primary(
            static fn(): array => self::inspect_current($cm, $nodeid, $userid, $assignmentid, $chatid, $withsubmission),
        );
    }

    /** Читает связанные данные допуска с одного актуального подключения. */
    private static function inspect_current(
        cm_info $cm,
        int $nodeid,
        int $userid,
        ?int $assignmentid,
        ?int $chatid,
        bool $withsubmission,
    ): array {
        global $DB;
        $cm = context::visible_cm((int) $cm->id, (int) $cm->course, $userid);
        if ($cm === null || !is_enrolled($cm->context, $userid, 'mod/smoothlingua:submit', true)) {
            self::deny();
        }
        // Вход Moodle может уже сохранить положительное зачисление, прочитанное с реплики.
        if ($DB->want_read_replica() && (int) $cm->course !== SITEID
                && enrol_get_enrolment_end((int) $cm->course, $userid) === false) {
            self::deny();
        }

        $lessonid = self::lesson_id($cm, $nodeid);
        $identity = [
            'nodeid' => $nodeid, 'ownertype' => $assignmentid === null ? 'individual' : 'joint',
            'ownerid' => $assignmentid ?? $userid,
        ];
        $chat = $DB->get_record('smoothlingua_spchat', $identity + ($chatid === null ? [] : ['id' => $chatid]));
        if ($chatid !== null && $chat === false) {
            self::deny();
        }

        $assignment = $assignmentid === null ? null : self::assignment($assignmentid, $lessonid);
        [$readtier, $through] = self::read_permission($cm, $lessonid, $userid, $assignment, $chat);
        $publication = reader::read_display_publication($cm, true);
        $placement = array_column($publication['placements'] ?? [], null, 'nodeid')[$nodeid] ?? null;
        $area = ($placement['speaking'] ?? false) === true ? (targets::areas($publication)[$nodeid] ?? null) : null;
        [$role, $canwrite, $cansubmit] = self::actions(
            $cm,
            $publication,
            $area,
            $nodeid,
            $userid,
            $assignment,
            $readtier,
            $withsubmission,
        );

        return [[
            'cm' => $cm, 'lessonid' => $lessonid, 'userid' => $userid,
            'publication' => $publication, 'placement' => $placement, 'area' => $area,
            'identity' => $identity, 'chat' => $chat === false ? null : $chat, 'assignment' => $assignment,
            'role' => $role, 'readtier' => $readtier, 'through' => $through,
            'canwrite' => $canwrite, 'cansubmit' => $cansubmit,
        ], $chat !== false || $canwrite];
    }

    /** Привязывает постоянную ноду к уроку именно этого элемента курса. */
    private static function lesson_id(cm_info $cm, int $nodeid): int {
        global $DB;
        $sql = "SELECT l.id
                  FROM {smoothlingua_node} n
                  JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                  JOIN {smoothlingua} s ON s.lessonid = l.id AND s.course = l.courseid
                 WHERE n.id = :nodeid AND s.id = :instanceid AND l.courseid = :courseid";
        $lessonid = $DB->get_field_sql($sql, ['nodeid' => $nodeid, 'instanceid' => $cm->instance, 'courseid' => $cm->course]);
        if ($lessonid === false) {
            self::deny();
        }
        return (int) $lessonid;
    }

    /** Читает исходные сведения для подписи, также у прежнего состава. */
    private static function assignment(int $assignmentid, int $lessonid): array {
        global $DB;
        $sql = "SELECT a.id, cfg.nodeid AS targetnodeid, a.groupid, a.groupname, a.mode, a.swaproles, a.timeclosed
                  FROM {smoothlingua_grpassign} a
                  JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                  JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
                 WHERE a.id = :assignmentid AND n.lessonid = :lessonid";
        $row = $DB->get_record_sql($sql, compact('assignmentid', 'lessonid'));
        if ($row === false || !in_array($row->mode, ['pair', 'group'], true)) {
            self::deny();
        }
        return [
            'assignmentid' => (int) $row->id, 'targetnodeid' => (int) $row->targetnodeid,
            'groupid' => (int) $row->groupid, 'groupname' => $row->groupname, 'mode' => $row->mode,
            'swaproles' => (bool) $row->swaproles, 'timeclosed' => $row->timeclosed === null ? null : (int) $row->timeclosed,
        ];
    }

    /** Сверяет неизменяемую роль либо действующую настройку общих результатов. */
    private static function read_permission(
        cm_info $cm,
        int $lessonid,
        int $userid,
        ?array $assignment,
        stdClass|false $chat,
    ): array {
        global $DB;
        if ($assignment === null) {
            return ['individual', null];
        }
        if ($DB->record_exists('smoothlingua_grprole', ['assignmentid' => $assignment['assignmentid'], 'userid' => $userid])) {
            return ['assignment', null];
        }
        if ($chat === false || $chat->publishedthroughid === null
                || !$DB->get_field('smoothlingua_coursecfg', 'commonresultsenabled', ['courseid' => $cm->course])
                || !groups::permits_explicit_group($cm, $userid, $assignment['groupid'], true)) {
            self::deny();
        }
        $through = publication::read_through($cm, $lessonid, $chat);
        if ($through === null) {
            self::deny();
        }
        return ['common', $through];
    }

    /** Различает переписку состава и сдачу собственного учебного пути. */
    private static function actions(
        cm_info $cm,
        ?array $publication,
        ?array $area,
        int $nodeid,
        int $userid,
        ?array $assignment,
        string $readtier,
        bool $withsubmission,
    ): array {
        if ($area === null || ($publication['format'] ?? null) === null || $readtier === 'common') {
            return [null, false, false];
        }
        if ($assignment === null) {
            $decision = context::resolve($cm, $publication, $userid, [$nodeid])[$nodeid];
            $enrolled = $decision['state'] === 'individual'
                && snapshot::can_access_speaking($cm, $publication, $userid, $nodeid, null);
            return [null, $enrolled, $enrolled];
        }

        $target = $area['targetnodeid'];
        if ($target !== $assignment['targetnodeid'] || $assignment['timeclosed'] !== null) {
            return [null, false, false];
        }
        $decision = context::resolve($cm, $publication, $userid, [$target])[$target];
        foreach ($decision['assignments'] as $role) {
            if ($role['assignmentid'] === $assignment['assignmentid']) {
                $submit = $withsubmission && $role['branchnodeid'] === $area['branchnodeid']
                    && snapshot::can_access_speaking($cm, $publication, $userid, $nodeid, $role['assignmentid']);
                return [$role, true, $submit];
            }
        }
        return [null, false, false];
    }

    /** Выбирает допущенный лист и состав, сохраняя текущую роль при переходе из соседней ветви. */
    private static function work_destination(array $scope): array {
        $role = $scope['role'];
        $cm = $scope['cm'];
        $publication = $scope['publication'];
        $nodeid = $scope['identity']['nodeid'];
        $userid = $scope['userid'];
        $area = $scope['area'];
        if ($role === null) {
            $target = $area['targetnodeid'] ?? $nodeid;
            $decision = context::resolve($cm, $publication, $userid, [$target])[$target];
            if ($decision['state'] === 'individual' && snapshot::can_access_speaking($cm, $publication, $userid, $nodeid, null)) {
                return [$scope['placement'], null];
            }
            $role = self::work_role($decision['assignments'], $area['branchnodeid']);
        }
        if ($role === null) {
            return [null, null];
        }
        if ($role['branchnodeid'] === $area['branchnodeid']
                && snapshot::can_access_speaking($cm, $publication, $userid, $nodeid, $role['assignmentid'])) {
            return [$scope['placement'], $role];
        }
        $destination = $role['branchnodeid'] ?? $role['targetnodeid'];
        return [array_column($publication['placements'], null, 'nodeid')[$destination] ?? null, $role];
    }

    /** Выбирает единственный состав в нужной ветви или единственный состав всей цели. */
    private static function work_role(array $roles, ?int $branchid): ?array {
        if (count($roles) === 1) {
            return $roles[0];
        }
        $matching = array_values(array_filter($roles, static fn(array $role): bool => $role['branchnodeid'] === $branchid));
        return count($matching) === 1 ? $matching[0] : null;
    }

    /**
     * Удерживает основное подключение на время проверки допуска или маршрута.
     *
     * @param callable():array $read Чтение допуска или маршрута без мутаций.
     * @return array Проверенный допуск или маршрут.
     */
    private static function read_primary(callable $read): ?array {
        global $DB;
        if (!$DB->want_read_replica() || $DB->is_transaction_started()) {
            return $read();
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = $read();
        } catch (\Throwable $failure) {
            $transaction->rollback($failure);
        }
        $transaction->allow_commit();
        return $result;
    }

    /** Возвращает одинаковый отказ для отсутствующей и недоступной записи. */
    private static function deny(): never {
        throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
    }
}
