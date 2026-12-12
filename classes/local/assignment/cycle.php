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

namespace mod_smoothlingua\local\assignment;

use cm_info;
use core\lock\lock;
use core\lock\lock_config;
use core\lock\lock_factory;
use core\task\manager;
use mod_smoothlingua\event\role_cycle_completed;
use mod_smoothlingua\event\role_pass_advanced;
use mod_smoothlingua\event\role_swap_confirmed;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\player\work;
use mod_smoothlingua\task\refresh_assignment_completion;
use moodle_exception;
use stdClass;
use Throwable;

/**
 * Ведёт ротацию, завершение и согласованный переход открытого прохода.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cycle {
    /** @var lock_factory|null Та же фабрика распознаёт повторный захват ресурса в одном процессе. */
    private static ?lock_factory $factory = null;

    /**
     * Без ожидания захватывает ресурс назначения до завершения транзакции вызывающего.
     *
     * @param int $assignmentid Назначение.
     * @param int $maxlifetime Срок владения, в секундах.
     * @return lock|false Ресурс Moodle.
     */
    public static function lock_assignment(int $assignmentid, int $maxlifetime = 30): lock|false {
        self::$factory ??= lock_config::get_lock_factory('mod_smoothlingua_assignment');
        return self::$factory->get_lock('assignment:' . $assignmentid, 0, $maxlifetime);
    }

    /**
     * Определяет позицию участника после общих сдвигов.
     *
     * @param int $initial Исходная позиция.
     * @param int $passno Проход.
     * @param int $size Модуль сдвига.
     * @return int Позиция с единицы.
     */
    public static function role_index(int $initial, int $passno, int $size): int {
        return 1 + (($initial + $passno - 2) % $size);
    }

    /**
     * Фиксирует исходный снимок и один раз распределяет участников.
     *
     * @param int $cfgid Настройка цели.
     * @param int $groupid Группа Moodle.
     * @param string $groupname Текущее имя группы.
     * @param string $mode Совместный режим.
     * @param bool $swaproles Разрешена ротация.
     * @param list<int> $users Допущенный состав.
     * @param list<array> $branches Ветви в авторском порядке.
     * @param int $now Время назначения.
     * @return int ID контекста.
     */
    public static function open(
        int $cfgid,
        int $groupid,
        string $groupname,
        string $mode,
        bool $swaproles,
        array $users,
        array $branches,
        int $now,
    ): int {
        global $DB;
        $id = (int) $DB->insert_record('smoothlingua_grpassign', (object) [
            'cfgid' => $cfgid, 'groupid' => $groupid, 'groupname' => $groupname, 'mode' => $mode,
            'swaproles' => (int) $swaproles, 'passcount' => $swaproles ? count($users) : 1,
            'currentpass' => 1, 'confirmversion' => 1, 'timecreated' => $now, 'timeclosed' => null,
        ]);
        for ($left = count($users) - 1; $left > 0; $left--) {
            $right = random_int(0, $left);
            [$users[$left], $users[$right]] = [$users[$right], $users[$left]];
        }
        foreach ($users as $index => $userid) {
            $DB->insert_record('smoothlingua_grprole', (object) [
                'assignmentid' => $id, 'roleindex' => $index + 1, 'userid' => $userid,
                'branchnodeid' => $branches[$index]['nodeid'] ?? null,
                'branchname' => text_storage::encode($branches[$index]['title'] ?? null),
            ], false);
        }
        self::insert_pass($id, 1, $users);
        return $id;
    }

    /**
     * Читает роли участников и просмотры открытого прохода для владельца доказательств.
     *
     * @param stdClass $assignment Действующее назначение.
     * @param int $targetid Постоянная цель.
     * @return array Представление состава.
     */
    public static function evidence_context(stdClass $assignment, int $targetid): array {
        global $DB;
        $id = (int) $assignment->id;
        $passno = (int) $assignment->currentpass;
        $positions = $DB->get_records('smoothlingua_grprole', ['assignmentid' => $id], 'roleindex');
        $pass = $DB->get_records('smoothlingua_grppass', ['assignmentid' => $id, 'passno' => $passno], '', 'userid,timecomplete');
        $byindex = array_column($positions, null, 'roleindex');
        $roles = [];
        foreach ($positions as $initial) {
            $userid = (int) $initial->userid;
            $index = self::role_index((int) $initial->roleindex, $passno, count($positions));
            $branch = $byindex[$index]->branchnodeid;
            $roles[$userid] = [
                'roleindex' => $index, 'branchnodeid' => $branch === null ? null : (int) $branch,
                'materialviewed' => ($pass[$userid]->timecomplete ?? null) !== null,
            ];
        }
        return ['assignmentid' => $id, 'targetnodeid' => $targetid, 'passno' => $passno, 'roles' => $roles];
    }

    /**
     * Возвращает текущую роль, состав и состояние с точки зрения участника.
     *
     * @param stdClass $assignment Действующее назначение.
     * @param int $targetid Постоянная цель.
     * @param int $userid Участник.
     * @param string|null $groupname Актуальное видимое имя группы.
     * @return array Контекст участника.
     */
    public static function present(stdClass $assignment, int $targetid, int $userid, ?string $groupname = null): array {
        global $DB;
        $evidence = self::evidence_context($assignment, $targetid);
        $pass = $DB->get_records('smoothlingua_grppass', [
            'assignmentid' => $assignment->id, 'passno' => $assignment->currentpass,
        ], '', 'userid,timecomplete,timeswap');
        $role = $evidence['roles'][$userid];
        $complete = ($pass[$userid]->timecomplete ?? null) !== null;
        $allcomplete = self::all_complete($pass, count($evidence['roles']));
        $lastpass = (int) $assignment->currentpass === (int) $assignment->passcount;
        $namefields = \core_user\fields::get_name_fields();
        $users = $DB->get_records_list('user', 'id', array_keys($evidence['roles']), '', 'id,' . implode(',', $namefields));
        $members = [];
        foreach ($users as $user) {
            $members[] = ['userid' => (int) $user->id, 'nickname' => fullname($user)];
        }

        return [
            'targetnodeid' => $targetid, 'assignmentid' => (int) $assignment->id, 'groupid' => (int) $assignment->groupid,
            'groupname' => $groupname ?? $assignment->groupname, 'mode' => $assignment->mode, 'members' => $members,
            'roleindex' => $role['roleindex'], 'branchnodeid' => $role['branchnodeid'],
            'passno' => (int) $assignment->currentpass, 'passcount' => (int) $assignment->passcount,
            'confirmversion' => (int) $assignment->confirmversion, 'complete' => $complete,
            'swapstate' => self::swap_state($assignment, $pass[$userid] ?? null, $allcomplete, $lastpass),
            'cyclecomplete' => $lastpass && $allcomplete,
        ];
    }

    /**
     * Записывает предоставленное владельцем доказательство в транзакции принятия работы.
     *
     * @param array $context Результат require_current.
     * @param bool $complete Подтверждённый итог участника.
     * @param int $now Время принятия.
     * @return array Изменение и текущий контекст.
     */
    public static function record_completion(array $context, bool $complete, int $now): array {
        global $DB;
        $id = $context['assignmentid'];
        $assignment = $DB->get_record('smoothlingua_grpassign', ['id' => $id], '*', MUST_EXIST);
        if ($assignment->timeclosed !== null || (int) $assignment->currentpass !== $context['passno']) {
            throw new moodle_exception('assignmentstale', 'mod_smoothlingua');
        }

        $result = self::reconcile_open_pass($id, [$context['userid'] => $complete], $now);
        if ($complete && (int) $assignment->currentpass === (int) $assignment->passcount) {
            $cm = get_fast_modinfo($context['courseid'], $context['userid'])->get_cm($context['cmid']);
            $publication = reader::read_display_publication($cm, true);
            if ($publication === null || $publication['contentid'] !== $context['contentid']) {
                throw new moodle_exception('assignmentstale', 'mod_smoothlingua');
            }
            $proof = work::assignment_completion($cm, $publication, self::evidence_context($assignment, $context['targetnodeid']));
            $proved = self::reconcile_open_pass($id, $proof, $now);
            $result['changed'] = $result['changed'] || $proved['changed'];
            $result['cyclecompleted'] = ($result['cyclecompleted'] || $proved['cyclecompleted'])
                && $proved['cyclecomplete'] && !in_array(null, $proof, true);
        }
        if ($result['cyclecompleted']) {
            role_cycle_completed::create(self::event_data($context, 'completed'))->trigger();
        }

        $assignment = $DB->get_record('smoothlingua_grpassign', ['id' => $id], '*', MUST_EXIST);
        return [
            'changed' => $result['changed'], 'cyclecompleted' => $result['cyclecompleted'],
            'context' => self::present($assignment, $context['targetnodeid'], $context['userid'], $context['groupname']),
        ];
    }

    /**
     * Применяет доказанные результаты открытого прохода одной версией подтверждений.
     *
     * @param int $assignmentid Назначение под блокировкой.
     * @param array<int,bool|null> $completionbyuser Доказательства участников.
     * @param int $now Время переоценки.
     * @return array Изменение прохода и версии.
     */
    public static function reconcile_open_pass(int $assignmentid, array $completionbyuser, int $now): array {
        global $DB;
        $assignment = $DB->get_record('smoothlingua_grpassign', ['id' => $assignmentid, 'timeclosed' => null], '*', MUST_EXIST);
        $pass = $DB->get_records('smoothlingua_grppass', [
            'assignmentid' => $assignmentid, 'passno' => $assignment->currentpass,
        ], '', 'userid,id,timecomplete,timeswap');
        $last = (int) $assignment->currentpass === (int) $assignment->passcount;
        $size = $DB->count_records('smoothlingua_grprole', ['assignmentid' => $assignmentid]);
        $wascomplete = $last && self::all_complete($pass, $size);
        $changed = false;
        $invalidated = false;
        foreach ($pass as $userid => $row) {
            $complete = $completionbyuser[$userid] ?? null;
            $previous = $row->timecomplete !== null;
            if ($complete === null || $previous === $complete) {
                continue;
            }
            $row->timecomplete = $complete ? $now : null;
            $DB->set_field('smoothlingua_grppass', 'timecomplete', $row->timecomplete, ['id' => $row->id]);
            $changed = true;
            $invalidated = $invalidated || $previous;
        }
        $version = (int) $assignment->confirmversion;
        if ($invalidated) {
            $DB->set_field('smoothlingua_grppass', 'timeswap', null, [
                'assignmentid' => $assignmentid, 'passno' => $assignment->currentpass,
            ]);
            $DB->set_field('smoothlingua_grpassign', 'confirmversion', ++$version, ['id' => $assignmentid]);
        }
        $cyclecomplete = $last && self::all_complete($pass, $size);
        return [
            'changed' => $changed, 'cyclecompleted' => !$wascomplete && $cyclecomplete, 'invalidated' => $invalidated,
            'confirmversion' => $version, 'cyclecomplete' => $cyclecomplete,
        ];
    }

    /**
     * Принимает подтверждение и, если оно последнее, открывает следующий проход.
     *
     * @param int $cmid Элемент курса.
     * @param int $nodeid Постоянный ID запроса.
     * @param int $userid Участник запроса.
     * @param int $assignmentid Назначение.
     * @param int $passno Наблюдавшийся проход.
     * @param int $confirmversion Версия готовности.
     * @return array Результат подтверждения.
     */
    public static function confirm(int $cmid, int $nodeid, int $userid, int $assignmentid, int $passno, int $confirmversion): array {
        global $DB, $USER;
        $courseid = $DB->get_field('course_modules', 'course', ['id' => $cmid, 'deletioninprogress' => 0]);
        if ($courseid === false || $userid !== (int) $USER->id) {
            return self::confirmation('denied', 'assignmentaccessdenied');
        }
        $cm = context::visible_cm($cmid, (int) $courseid, $userid);
        if ($cm === null) {
            return self::confirmation('denied', 'assignmentaccessdenied');
        }

        $courselock = deletion_fence::lock_course((int) $courseid, 0, 30);
        if ($courselock === false) {
            return self::confirmation('technical_failure', 'technical_failure');
        }
        $lessonlock = false;
        $assignmentlock = false;
        try {
            $publication = reader::read_display_publication($cm, true);
            if ($publication === null) {
                return self::confirmation('stale', 'stale_settings');
            }
            $lessonlock = lock_config::get_lock_factory('mod_smoothlingua_import')
                ->get_lock('lesson:' . $publication['sourcekey'], 0, 30);
            if ($lessonlock === false || ($assignmentlock = self::lock_assignment($assignmentid)) === false) {
                return self::confirmation('technical_failure', 'technical_failure');
            }
            return self::confirm_transaction($cm, $publication, $nodeid, $userid, $assignmentid, $passno, $confirmversion);
        } catch (moodle_exception $exception) {
            return match ($exception->errorcode) {
                'assignmentaccessdenied' => self::confirmation('denied', 'assignmentaccessdenied'),
                'assignmentstale' => self::confirmation('stale', is_string($exception->a) ? $exception->a : 'stale_settings'),
                default => self::confirmation('technical_failure', 'technical_failure'),
            };
        } finally {
            if ($assignmentlock !== false) {
                $assignmentlock->release();
            }
            if ($lessonlock !== false) {
                $lessonlock->release();
            }
            $courselock->release();
        }
    }

    /**
     * Сохраняет подтверждение, роли прохода, события и очередь в одной транзакции.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $publication Публикация.
     * @param int $nodeid Запрошенная нода.
     * @param int $userid Участник.
     * @param int $assignmentid Назначение.
     * @param int $passno Запрошенный проход.
     * @param int $version Запрошенная версия.
     * @return array Исход операции.
     */
    private static function confirm_transaction(
        cm_info $cm,
        array $publication,
        int $nodeid,
        int $userid,
        int $assignmentid,
        int $passno,
        int $version,
    ): array {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = self::confirm_locked($cm, $publication, $nodeid, $userid, $assignmentid, $passno, $version);
            $transaction->allow_commit();
            return $result;
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
            throw $exception;
        }
    }

    /**
     * Переоценивает доступ и текущие доказательства перед подтверждением.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $publication Публикация.
     * @param int $nodeid Запрошенная нода.
     * @param int $userid Участник.
     * @param int $assignmentid Назначение.
     * @param int $passno Запрошенный проход.
     * @param int $version Запрошенная версия.
     * @return array Исход операции.
     */
    private static function confirm_locked(
        cm_info $cm,
        array $publication,
        int $nodeid,
        int $userid,
        int $assignmentid,
        int $passno,
        int $version,
    ): array {
        global $DB;
        $assignment = $DB->get_record('smoothlingua_grpassign', ['id' => $assignmentid, 'timeclosed' => null]);
        $currentpass = $assignment === false ? $passno : (int) $assignment->currentpass;
        $context = context::require_current($cm, $publication, $nodeid, $userid, $assignmentid, $currentpass);
        $evidence = self::evidence_context($assignment, $context['targetnodeid']);
        $proof = work::assignment_completion($cm, $publication, $evidence);
        if ($passno < $currentpass && $DB->record_exists_select(
            'smoothlingua_grppass',
            'assignmentid = :id AND passno = :passno AND userid = :userid AND timeswap IS NOT NULL',
            ['id' => $assignmentid, 'passno' => $passno, 'userid' => $userid],
        )) {
            return self::confirmation('already_confirmed', null, $context, self::participants($evidence, $proof));
        }
        if ($passno !== $currentpass || $version !== (int) $assignment->confirmversion) {
            return self::confirmation('stale', 'stale_settings', $context, self::participants($evidence, $proof));
        }

        $now = time();
        $updated = self::reconcile_open_pass($assignmentid, $proof, $now);
        if ($updated['changed']) {
            foreach (array_keys($evidence['roles']) as $memberid) {
                self::queue_refresh((int) $cm->id, $memberid);
            }
        }
        if ($updated['cyclecompleted'] && !in_array(null, $proof, true)) {
            role_cycle_completed::create(self::event_data($context, 'completed'))->trigger();
        }
        if (count($proof) !== count($evidence['roles']) || in_array(null, $proof, true) || in_array(false, $proof, true)
                || $currentpass >= (int) $assignment->passcount || $updated['invalidated']) {
            $fresh = $DB->get_record('smoothlingua_grpassign', ['id' => $assignmentid], '*', MUST_EXIST);
            $row = self::present($fresh, $context['targetnodeid'], $userid, $context['groupname']);
            return self::confirmation('not_ready', null, $row, self::participants($evidence, $proof));
        }
        return self::accept_confirmation($assignment, $context, $evidence, $proof, $now);
    }

    /**
     * Принимает собственное подтверждение и применяет общий сдвиг при полном согласии.
     *
     * @param stdClass $assignment Текущее назначение.
     * @param array $context Проверенный контекст подтверждения.
     * @param array $evidence Роли прохода.
     * @param array<int,bool|null> $proof Проверенные доказательства.
     * @param int $now Время записи.
     * @return array Результат команды.
     */
    private static function accept_confirmation(
        stdClass $assignment,
        array $context,
        array $evidence,
        array $proof,
        int $now,
    ): array {
        global $DB;
        $conditions = ['assignmentid' => $assignment->id, 'passno' => $assignment->currentpass, 'userid' => $context['userid']];
        if ($DB->get_field('smoothlingua_grppass', 'timeswap', $conditions, MUST_EXIST) !== null) {
            return self::confirmation('already_confirmed', null, $context, self::participants($evidence, $proof));
        }
        $DB->set_field('smoothlingua_grppass', 'timeswap', $now, $conditions);
        role_swap_confirmed::create(self::event_data($context, 'confirmed'))->trigger();

        $participants = self::participants($evidence, $proof);
        if (in_array(false, array_column($participants, 'confirmed'), true)) {
            $row = self::present($assignment, $context['targetnodeid'], $context['userid'], $context['groupname']);
            return self::confirmation('confirmed', null, $row, $participants);
        }

        ++$assignment->currentpass;
        ++$assignment->confirmversion;
        $DB->update_record('smoothlingua_grpassign', (object) [
            'id' => $assignment->id, 'currentpass' => $assignment->currentpass, 'confirmversion' => $assignment->confirmversion,
        ]);
        self::insert_pass((int) $assignment->id, (int) $assignment->currentpass, array_keys($evidence['roles']));
        $advanced = self::present($assignment, $context['targetnodeid'], $context['userid'], $context['groupname']);
        role_pass_advanced::create(self::event_data($advanced + $context, 'advanced'))->trigger();
        foreach (array_keys($evidence['roles']) as $userid) {
            self::queue_refresh($context['cmid'], $userid);
        }
        $newproof = array_fill_keys(array_keys($evidence['roles']), false);
        $newroles = self::evidence_context($assignment, $context['targetnodeid']);
        return self::confirmation('advanced', null, $advanced, self::participants($newroles, $newproof), true);
    }

    /**
     * Ставит один пересчёт после подтверждённого изменения обязательств.
     *
     * @param int $cmid Элемент курса.
     * @param int|null $userid Участник либо null для пакетного пересчёта урока.
     */
    public static function queue_refresh(int $cmid, ?int $userid): void {
        $task = new refresh_assignment_completion();
        $task->set_custom_data(['cmid' => $cmid] + ($userid === null ? ['afteruserid' => 0] : ['userid' => $userid]));
        if (manager::queue_adhoc_task($task, false) === false) {
            throw new moodle_exception('assignmenttechnicalfailure', 'mod_smoothlingua');
        }
    }

    /**
     * Создаёт открытый проход для всех исходных ролей.
     *
     * @param int $id Назначение.
     * @param int $passno Номер прохода.
     * @param list<int> $users Участники.
     */
    private static function insert_pass(int $id, int $passno, array $users): void {
        global $DB;
        foreach ($users as $userid) {
            $DB->insert_record('smoothlingua_grppass', (object) [
                'assignmentid' => $id, 'passno' => $passno, 'userid' => $userid, 'timecomplete' => null, 'timeswap' => null,
            ], false);
        }
    }

    /**
     * Представляет участников с точным видом имеющегося доказательства.
     *
     * @param array $evidence Текущие роли.
     * @param array<int,bool|null> $proof Доказательства.
     * @return list<array> Состояния участников.
     */
    private static function participants(array $evidence, array $proof): array {
        global $DB;
        $conditions = ['assignmentid' => $evidence['assignmentid'], 'passno' => $evidence['passno']];
        $pass = $DB->get_records('smoothlingua_grppass', $conditions, '', 'userid,timeswap');
        $participants = [];
        foreach ($evidence['roles'] as $userid => $role) {
            $participants[] = [
                'userid' => $userid, 'roleindex' => $role['roleindex'], 'branchnodeid' => $role['branchnodeid'],
                'complete' => $proof[$userid] ?? null, 'confirmed' => ($pass[$userid]->timeswap ?? null) !== null,
            ];
        }
        return $participants;
    }

    /**
     * Проверяет, что отметки покрывают полный состав.
     *
     * @param array<int,stdClass> $pass Строки прохода.
     * @param int $size Число ролей.
     * @return bool Воспроизводимое полное завершение.
     */
    private static function all_complete(array $pass, int $size): bool {
        return $size > 0 && count($pass) === $size && !in_array(null, array_column($pass, 'timecomplete'), true);
    }

    /**
     * Вычисляет состояние кнопки обмена.
     *
     * @param stdClass $assignment Назначение.
     * @param stdClass|null $ownpass Запись участника.
     * @param bool $allcomplete Весь проход завершён.
     * @param bool $lastpass Цикл на последнем проходе.
     * @return string Состояние обмена.
     */
    private static function swap_state(stdClass $assignment, ?stdClass $ownpass, bool $allcomplete, bool $lastpass): string {
        return match (true) {
            !(bool) $assignment->swaproles => 'disabled',
            $lastpass => 'finished',
            !$allcomplete => 'waiting_completion',
            ($ownpass->timeswap ?? null) !== null => 'confirmed',
            default => 'available',
        };
    }

    /**
     * Формирует Moodle-событие с минимальным контекстом прохода.
     *
     * @param array $context Контекст участника.
     * @param string $result Итог действия.
     * @return array Данные события.
     */
    private static function event_data(array $context, string $result): array {
        return [
            'context' => \context_module::instance($context['cmid']), 'objectid' => $context['assignmentid'],
            'relateduserid' => $context['userid'],
            'other' => ['nodeid' => $context['targetnodeid'], 'passno' => $context['passno'], 'result' => $result],
        ];
    }

    /**
     * Формирует единый исход подтверждения.
     *
     * @param string $status Исход.
     * @param string|null $reason Причина.
     * @param array|null $context Контекст при действующем доступе.
     * @param list<array> $participants Участники.
     * @param bool $advanced Произошёл переход.
     * @return array Результат.
     */
    private static function confirmation(
        string $status,
        ?string $reason,
        ?array $context = null,
        array $participants = [],
        bool $advanced = false,
    ): array {
        return [
            'status' => $status, 'reason' => $reason, 'context' => $context, 'participants' => $participants,
            'advanced' => $advanced, 'cyclecomplete' => $context['cyclecomplete'] ?? false,
        ];
    }
}
