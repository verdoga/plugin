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

use cm_info;
use core\exception\moodle_exception;
use mod_smoothlingua\local\assignment\context;
use mod_smoothlingua\local\content\reader;
use stdClass;
use Throwable;

/**
 * Проверяет учебный допуск к планированию, встречам и их привязкам.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class access {
    /**
     * Проверяет вход на личную страницу встреч курса.
     *
     * @param stdClass $course Курс из Moodle.
     * @param int $userid Субъект доступа.
     * @return bool Есть доступный элемент в ученическом режиме.
     */
    public static function can_list(stdClass $course, int $userid): bool {
        return self::read_primary(static function () use ($course, $userid): bool {
            $course = self::browser_course((int) $course->id, $userid);
            if ($course === null) {
                return false;
            }
            foreach (get_fast_modinfo($course, $userid)->get_instances_of('smoothlingua') as $cm) {
                if (self::visible_learner_cm($cm, $userid)) {
                    return true;
                }
            }
            return false;
        });
    }

    /**
     * Проверяет эффективный учебный режим Moodle уже допущенного элемента.
     *
     * @param cm_info $cm Допущенный элемент для субъекта.
     * @param int $userid Субъект текущей браузерной операции.
     * @return bool Доступен ученический режим плеера.
     */
    public static function in_learner_mode(cm_info $cm, int $userid): bool {
        return is_enrolled($cm->context, $userid, 'mod/smoothlingua:submit', true)
            && !has_capability('mod/smoothlingua:viewallvariants', $cm->context, $userid);
    }

    /**
     * Возвращает пригодные назначения собственной учебной цели для планировщика.
     *
     * @param int $courseid Курс.
     * @param int $cmid Элемент.
     * @param int $nodeid Постоянный ID цели.
     * @param int $userid Субъект доступа.
     * @return array Состояние allowed, no_assignment или denied, с допущенными назначениями.
     */
    public static function plan(int $courseid, int $cmid, int $nodeid, int $userid): array {
        return self::read_primary(static function () use ($courseid, $cmid, $nodeid, $userid): array {
            $target = self::target($courseid, $cmid, $nodeid, $userid, null, true);
            if ($target === null) {
                return ['status' => 'denied', 'assignments' => []];
            }
            return $target + ['status' => $target['assignments'] === [] ? 'no_assignment' : 'allowed'];
        });
    }

    /**
     * Допускает явного субъекта к точному актуальному назначению группы по цели встречи.
     *
     * @param int $courseid Курс.
     * @param int $cmid Элемент.
     * @param int $nodeid Постоянный ID цели встречи.
     * @param int $groupid Точная группа.
     * @param int $userid Субъект доступа.
     * @return array|null Допущенная цель с проверенными назначением и составом.
     */
    public static function goal(int $courseid, int $cmid, int $nodeid, int $groupid, int $userid): ?array {
        return self::read_primary(static fn(): ?array => self::current_goal($courseid, $cmid, $nodeid, $groupid, $userid));
    }

    /**
     * Проверяет свежий снимок встречи и выдаёт только допустимые сейчас учебные привязки.
     *
     * @param array $state Состояние встречи из reader::state().
     * @param int $userid Субъект доступа.
     * @return array|null Курс, допустимые цели и признак предметной возможности изменений.
     */
    public static function meeting(array $state, int $userid): ?array {
        return self::read_primary(static fn(): ?array => self::admitted_meeting($state, $userid));
    }

    /**
     * Допускает состояние к браузеру с проверкой учебного режима каждой цели.
     *
     * @param array|null $state Эффективное состояние встречи.
     * @param int $userid Субъект браузерной операции.
     * @return array|null Допущенные цели и возможность изменения.
     */
    public static function browser_meeting(?array $state, int $userid): ?array {
        if ($state === null || ($scope = self::meeting($state, $userid)) === null) {
            return null;
        }
        $scope['goals'] = array_values(array_filter(
            $scope['goals'],
            static fn(array $goal): bool => self::in_learner_mode($goal['cm'], $userid),
        ));
        return $scope['goals'] === [] ? null : $scope;
    }

    /**
     * Заново проверяет пользовательский допуск к учебным целям одной порции.
     *
     * @param int $courseid Курс.
     * @param array<int,array> $states Эффективные состояния в порядке ID.
     * @param array<int,array> $publications Ревизии объективных источников по ID элемента.
     * @param int $userid Субъект доступа.
     * @return array<int,array{state:array,goals:list<array>}> Допущенные строки в исходном порядке.
     */
    public static function browser_meetings(int $courseid, array $states, array $publications, int $userid): array {
        if ($states === []) {
            return [];
        }
        return self::read_primary(static function () use ($courseid, $states, $publications, $userid): array {
            $course = self::browser_course($courseid, $userid);
            if ($course === null) {
                return [];
            }
            $bycm = [];
            foreach ($states as $state) {
                if ($state['courseid'] !== $courseid || !in_array($userid, $state['members'], true)) {
                    continue;
                }
                foreach ($state['goals'] as $goal) {
                    if ($state['historical'] || $goal['state'] === 'active') {
                        $bycm[$goal['cmid']][$goal['id']] = ['nodeid' => $goal['nodeid'], 'groupid' => $state['groupid']];
                    }
                }
            }
            $admissions = [];
            $modinfo = get_fast_modinfo($course, $userid);
            foreach ($bycm as $cmid => $goals) {
                $cm = $modinfo->get_cms()[$cmid] ?? null;
                if ($cm !== null && isset($publications[$cmid]) && self::visible_learner_cm($cm, $userid)) {
                    $admissions += context::meeting_assignments_batch($cm, $publications[$cmid], $goals, $userid);
                }
            }
            return self::admitted_batch($states, $admissions);
        });
    }

    /**
     * Применяет ограничения текущей или исторической встречи к проверенным привязкам.
     *
     * @param array<int,array> $states Эффективные состояния.
     * @param array<int,array> $admissions Актуальные назначения пользователя по ID привязки.
     * @return array<int,array{state:array,goals:list<array>}> Браузерная выдача.
     */
    private static function admitted_batch(array $states, array $admissions): array {
        $result = [];
        foreach ($states as $id => $state) {
            $goals = [];
            foreach ($state['goals'] as $goal) {
                $admitted = $admissions[$goal['id']] ?? null;
                if ($admitted !== null && self::matches_goal($state, $goal, $admitted)) {
                    $goals[] = $admitted + ['goalid' => $goal['id']];
                }
            }
            if ($goals !== []) {
                $result[$id] = compact('state', 'goals');
            }
        }
        return $result;
    }

    /**
     * Проверяет общий доступ к курсу и активность явной учётной записи один раз.
     *
     * @param int $courseid Курс.
     * @param int $userid Пользователь.
     * @return stdClass|null Доступный курс.
     */
    private static function browser_course(int $courseid, int $userid): ?stdClass {
        global $DB;
        $course = self::enrolled_course($courseid, $userid);
        return $course !== null && $DB->record_exists('user', ['id' => $userid, 'deleted' => 0, 'suspended' => 0])
            ? $course : null;
    }

    /**
     * Проверяет Moodle-допуск к элементу из modinfo явного субъекта допущенного курса.
     *
     * @param cm_info $cm Элемент из Moodle.
     * @param int $userid Активный зачисленный субъект.
     * @return bool Пользователь может видеть элемент в учебном режиме.
     */
    private static function visible_learner_cm(cm_info $cm, int $userid): bool {
        return $cm->modname === 'smoothlingua' && $cm->uservisible && !$cm->deletioninprogress
            && has_capability('mod/smoothlingua:view', $cm->context, $userid) && self::in_learner_mode($cm, $userid);
    }

    /**
     * Требует прежнее действующее назначение и полный состав только для текущей встречи.
     *
     * @param array $state Состояние.
     * @param array $goal Привязка.
     * @param array $admitted Проверенное сегодняшнее назначение.
     * @return bool Допуск действует для данного состояния.
     */
    private static function matches_goal(array $state, array $goal, array $admitted): bool {
        return $state['historical'] || ($admitted['assignmentid'] === $goal['assignmentid']
            && $admitted['members'] === $state['members']);
    }

    /**
     * Серверная проверка допуска участника к текущей или исторической версии.
     *
     * @param array $state Состояние встречи из reader::state().
     * @param int $userid Субъект доступа.
     * @return array|null Допущенная встреча.
     */
    private static function admitted_meeting(array $state, int $userid): ?array {
        if (!in_array($userid, $state['members'], true)) {
            return null;
        }
        $courseid = $state['courseid'];
        $goals = [];
        foreach ($state['goals'] as $goal) {
            if (!$state['historical'] && $goal['state'] !== 'active') {
                continue;
            }
            $admitted = self::current_goal($courseid, $goal['cmid'], $goal['nodeid'], $state['groupid'], $userid);
            if ($admitted === null || !self::matches_goal($state, $goal, $admitted)) {
                continue;
            }
            $goals[] = $admitted + ['goalid' => $goal['id']];
        }
        return $goals === [] ? null : ['courseid' => $courseid, 'goals' => $goals, 'canmutate' => !$state['historical']];
    }

    /**
     * Выбирает единственное проверенное текущее назначение указанной группы.
     *
     * @param int $courseid Курс.
     * @param int $cmid Элемент.
     * @param int $nodeid Постоянный ID цели встречи.
     * @param int $groupid Точная группа.
     * @param int $userid Субъект доступа.
     * @return array|null Точное текущее назначение.
     */
    private static function current_goal(int $courseid, int $cmid, int $nodeid, int $groupid, int $userid): ?array {
        if ($groupid < 1) {
            return null;
        }
        return self::target($courseid, $cmid, $nodeid, $userid, $groupid, false)['assignments'][0] ?? null;
    }

    /**
     * Связывает пользовательский Moodle-допуск, зафиксированную публикацию и назначенную область.
     *
     * @param int $courseid Курс.
     * @param int $cmid Элемент.
     * @param int $nodeid Постоянный ID цели встречи.
     * @param int $userid Субъект доступа.
     * @param int|null $groupid Точная группа либо все назначения.
     * @param bool $learneronly Требуется ученический режим текущей браузерной сессии.
     * @return array|null Допущенная область и её точные назначения.
     */
    private static function target(
        int $courseid,
        int $cmid,
        int $nodeid,
        int $userid,
        ?int $groupid,
        bool $learneronly,
    ): ?array {
        if (self::enrolled_course($courseid, $userid) === null) {
            return null;
        }
        $cm = context::visible_cm($cmid, $courseid, $userid);
        if ($cm === null || !has_capability('mod/smoothlingua:submit', $cm->context, $userid)
                || ($learneronly && !self::in_learner_mode($cm, $userid))) {
            return null;
        }
        try {
            $publication = reader::read_display_publication($cm, true);
        } catch (moodle_exception $exception) {
            if ($exception->module === 'mod_smoothlingua' && $exception->errorcode === 'lessonchanged') {
                return null;
            }
            throw $exception;
        }
        $scope = $publication === null ? null : context::meeting_assignments($cm, $publication, $nodeid, $userid, $groupid);
        if ($scope === null) {
            return null;
        }
        $target = compact('cm', 'courseid', 'cmid', 'nodeid', 'publication') + [
            'targetnodeid' => $scope['targetnodeid'],
            'placement' => array_column($publication['placements'], null, 'nodeid')[$nodeid],
        ];
        return $target + ['assignments' => array_map(static fn(array $assignment): array => $target + $assignment, $scope['assignments'])];
    }

    /**
     * Повторно проверяет активное зачисление по источнику и отбрасывает удаляемый курс.
     *
     * @param int $courseid Курс.
     * @param int $userid Субъект доступа.
     * @return stdClass|null Доступный курс с действующим зачислением.
     */
    private static function enrolled_course(int $courseid, int $userid): ?stdClass {
        global $DB;
        if ($courseid < 1 || $courseid === SITEID || $userid < 1 || isguestuser($userid)) {
            return null;
        }
        $course = $DB->get_record('course', ['id' => $courseid]);
        if ($course === false || (int) $course->deletioninprogress !== 0
                || enrol_get_enrolment_end($courseid, $userid) === false
                || !can_access_course($course, $userid, '', true)) {
            return null;
        }
        return $course;
    }

    /**
     * Читает связанные факты допуска с основного подключения, когда настроена реплика.
     *
     * @template T of array|bool|null
     * @param callable(): T $read Чтение без побочных эффектов.
     * @return T Результат проверки.
     */
    private static function read_primary(callable $read): array|bool|null {
        global $DB;
        if (!$DB->want_read_replica() || $DB->is_transaction_started()) {
            return $read();
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = $read();
        } catch (Throwable $failure) {
            $transaction->rollback($failure);
        }
        $transaction->allow_commit();
        return $result;
    }
}
