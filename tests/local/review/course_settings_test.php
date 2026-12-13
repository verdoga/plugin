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

namespace mod_smoothlingua\local\review;

use advanced_testcase;
use core\task\manager;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\task\reconcile_reviews;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет независимые настройки и штатное снятие преподавателей Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(course_settings::class)]
final class course_settings_test extends advanced_testcase {
    /** @var array Исходные значения новой формы. */
    private const array OFF = ['peerreviewenabled' => false, 'teacherreviewenabled' => false];
    /** @var array Включена только взаимопроверка. */
    private const array PEER = ['peerreviewenabled' => true, 'teacherreviewenabled' => false];
    /** @var array Включена только проверка преподавателем. */
    private const array TEACHER = ['peerreviewenabled' => false, 'teacherreviewenabled' => true];
    /** @var array Включены обе стадии. */
    private const array BOTH = ['peerreviewenabled' => true, 'teacherreviewenabled' => true];

    /** Сохранение сравнивает два исходных флага и защищает настройку общих результатов. */
    public function test_save_checks_both_flags_and_keeps_common_results(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $actorid = (int) $USER->id;
        self::assertSame(0, course_settings::epoch($courseid));
        self::assertTrue(course_settings::save($courseid, true, false, $actorid, self::OFF));
        $DB->set_field('smoothlingua_coursecfg', 'commonresultsenabled', 1, ['courseid' => $courseid]);
        self::assertTrue(course_settings::save($courseid, true, true, $actorid, self::PEER));
        self::assertFalse(course_settings::save($courseid, false, true, $actorid, self::PEER));
        $tasks = manager::get_adhoc_tasks(reconcile_reviews::class);
        self::assertTrue(course_settings::save($courseid, true, true, $actorid, self::BOTH));
        self::assertSame(array_keys($tasks), array_keys(manager::get_adhoc_tasks(reconcile_reviews::class)));
        $this->assert_settings($courseid, [1, 1, 1, 1]);
        self::assertTrue(course_settings::save($courseid, false, true, $actorid, self::BOTH));
        $this->assert_settings($courseid, [0, 1, 1, 1]);
        self::assertTrue(course_settings::save($courseid, false, false, $actorid, self::TEACHER));
        self::assertSame(0, course_settings::epoch($courseid));
        $this->assert_settings($courseid, [0, 0, 1, 2]);
        self::assertTrue(course_settings::save($courseid, true, false, $actorid, self::OFF));
        self::assertSame(2, course_settings::epoch($courseid));
        $this->assert_settings($courseid, [1, 0, 1, 2]);
    }

    /** @return array<string,array{bool}> Подтверждённые способы снять последнее назначение. */
    public static function native_teacher_removals(): array {
        return ['снятие роли' => [false], 'удаление зачисления' => [true]];
    }

    /** Приостановленный преподаватель считается назначенным до штатного снятия роли или зачисления. */
    #[DataProvider('native_teacher_removals')]
    public function test_only_actual_last_teacher_removal_turns_off_teacher_mode(bool $unenrol): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $courseid = (int) $generator->create_course()->id;
        $first = (int) $generator->create_user()->id;
        $last = (int) $generator->create_user()->id;
        $learner = (int) $generator->create_user()->id;
        $generator->enrol_user($first, $courseid, 'editingteacher');
        $generator->enrol_user($last, $courseid, 'editingteacher');
        $generator->enrol_user($learner, $courseid, 'student');
        $manual = $DB->get_record('enrol', ['courseid' => $courseid, 'enrol' => 'manual'], '*', MUST_EXIST);
        $plugin = enrol_get_plugin('manual');
        $context = \context_course::instance($courseid);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        self::assertTrue(course_settings::save($courseid, false, true, (int) $USER->id, self::OFF));
        $plugin->update_user_enrol($manual, $last, ENROL_USER_SUSPENDED);
        $plugin->unenrol_user($manual, $learner);
        $plugin->unenrol_user($manual, $first);
        self::assertFalse(is_enrolled($context, $last, '', true));
        $this->assert_settings($courseid, [0, 1, 0, 1]);

        if ($unenrol) {
            $plugin->unenrol_user($manual, $last);
        } else {
            role_unassign($roleid, $last, $context->id);
        }

        $this->assert_settings($courseid, [0, 0, 0, 2]);
        self::assertSame(0, course_settings::epoch($courseid));
    }

    /** @return array<string,array{string,int,int}> Состояние курса между доказанным снятием и повтором задачи. */
    public static function teacher_removal_retry_cases(): array {
        return [
            'состав остаётся пустым' => ['vacant', 0, 2],
            'оператор снова включил учителя' => ['newgeneration', 1, 3],
            'назначен другой преподаватель' => ['replacement', 1, 1],
        ];
    }

    /** Занятый барьер сохраняет доказательство, а повтор не отменяет новый режим или назначение. */
    #[DataProvider('teacher_removal_retry_cases')]
    public function test_busy_teacher_removal_retries_only_the_proved_generation(
        string $intervening,
        int $teacherenabled,
        int $generation,
    ): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $courseid = (int) $generator->create_course()->id;
        $teacherid = (int) $generator->create_user()->id;
        $actorid = (int) $USER->id;
        self::assertTrue($generator->enrol_user($teacherid, $courseid, 'editingteacher'));
        self::assertTrue(course_settings::save($courseid, true, true, $actorid, self::OFF));
        $context = \context_course::instance($courseid);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $lock = deletion_fence::lock_course($courseid, 0, 60);
        self::assertNotFalse($lock);
        try {
            $this->remove_teacher_under_course_lock($context->id, $roleid, $teacherid);
            $retry = $this->teacher_removal_task($courseid, $actorid);
            self::assertSame(12, $retry->get_attempts_available());
            $retry->execute();
            self::assertTrue($retry->is_adhoc_task_delayed());
            $this->assert_settings($courseid, [1, 1, 0, 1]);
        } finally {
            $lock->release();
        }

        $this->apply_intervening_teacher_change($courseid, $actorid, $intervening);
        $reloaded = $this->teacher_removal_task($courseid, $actorid);
        self::assertSame($retry->get_id(), $reloaded->get_id());
        $reloaded->execute();
        self::assertFalse($reloaded->is_adhoc_task_delayed());
        $this->assert_settings($courseid, [1, $teacherenabled, 0, 1]);
        self::assertSame($generation, (int) $DB->get_field(
            'smoothlingua_coursecfg', 'teacherreviewgeneration', ['courseid' => $courseid], MUST_EXIST,
        ));
    }

    /** До commit доказательство роли остаётся в памяти, после commit роль действительно снята. */
    private function remove_teacher_under_course_lock(int $contextid, int $roleid, int $teacherid): void {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            role_unassign($roleid, $teacherid, $contextid);
            self::assertSame([], $this->teacher_removal_tasks());
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
        self::assertFalse($DB->record_exists('role_assignments', ['contextid' => $contextid, 'roleid' => $roleid]));
    }

    /** Изменяет только условия, от которых зависит прежнее доказательство. */
    private function apply_intervening_teacher_change(int $courseid, int $actorid, string $intervening): void {
        if ($intervening === 'newgeneration') {
            self::assertTrue(course_settings::save($courseid, true, false, $actorid, self::BOTH));
            self::assertTrue(course_settings::save($courseid, true, true, $actorid, self::PEER));
        } else if ($intervening === 'replacement') {
            $generator = $this->getDataGenerator();
            $replacement = (int) $generator->create_user()->id;
            self::assertTrue($generator->enrol_user($replacement, $courseid, 'editingteacher'));
        }
    }

    /** Проверяет сохранённое доказательство, отличимое от обычной сверки очереди. */
    private function teacher_removal_task(int $courseid, int $actorid): reconcile_reviews {
        $tasks = $this->teacher_removal_tasks();
        self::assertCount(1, $tasks);
        $task = reset($tasks);
        self::assertInstanceOf(reconcile_reviews::class, $task);
        $payload = (array) $task->get_custom_data();
        ksort($payload);
        self::assertSame(['actorid' => $actorid, 'courseid' => $courseid, 'teachergeneration' => 1], $payload);
        return $task;
    }

    /** @return array<int,reconcile_reviews> Только долговременные задачи с доказательством снятия. */
    private function teacher_removal_tasks(): array {
        return array_filter(
            manager::get_adhoc_tasks(reconcile_reviews::class),
            static fn(reconcile_reviews $task): bool => isset($task->get_custom_data()->teachergeneration),
        );
    }

    /** @param list<int> $expected Флаги взаимной, преподавательской, общей публикации и поколение. */
    private function assert_settings(int $courseid, array $expected): void {
        global $DB;
        $config = $DB->get_record('smoothlingua_coursecfg', ['courseid' => $courseid], '*', MUST_EXIST);
        self::assertSame($expected, [
            (int) $config->peerreviewenabled, (int) $config->teacherreviewenabled,
            (int) $config->commonresultsenabled, (int) $config->reviewepoch,
        ]);
    }
}
