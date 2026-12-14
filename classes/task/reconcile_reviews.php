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

namespace mod_smoothlingua\task;

use core\context\coursecat;
use core\task\adhoc_task;
use core\task\manager;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\intake;

/**
 * Сверяет активные маршруты порциями по возрастающему ID.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reconcile_reviews extends adhoc_task {
    private const int BATCH_SIZE = 64;

    /** Возвращает название задачи. */
    public function get_name(): string {
        return get_string('reconcilereviews', 'mod_smoothlingua');
    }

    /**
     * Сохраняет намерение сверки курса либо модуля в текущей транзакции.
     *
     * @param int $courseid Курс, либо ноль для общесайтовой сверки.
     * @param int|null $cmid Точный модуль.
     * @param int|null $actorid Инициатор.
     */
    public static function queue(int $courseid, ?int $cmid, ?int $actorid): void {
        self::enqueue($courseid, $cmid, $actorid, null, 0);
    }

    /**
     * Сохраняет намерение сверки категории и её потомков.
     *
     * @param int $categoryid Категория.
     * @param int|null $actorid Инициатор.
     */
    public static function queue_category(int $categoryid, ?int $actorid): void {
        self::enqueue(0, null, $actorid, $categoryid, 0);
    }

    /**
     * Сохраняет откладываемое доказанное снятие назначения после commit события Moodle.
     *
     * @param int $courseid Курс.
     * @param int $teachergeneration Исходное учительское поколение.
     * @param int|null $actorid Инициатор.
     */
    public static function queue_teacher_removal(int $courseid, int $teachergeneration, ?int $actorid): void {
        $task = new self();
        $task->set_component('mod_smoothlingua');
        $task->set_attempts_available(12);
        $task->set_custom_data(compact('courseid', 'teachergeneration', 'actorid'));
        if (manager::queue_adhoc_task($task, true) === false) {
            throw new \moodle_exception('reviewtaskqueuefailed', 'mod_smoothlingua');
        }
    }

    /**
     * Ставит задачу с неизменным контекстом и текущим курсором.
     *
     * @param int $courseid Курс.
     * @param int|null $cmid Модуль.
     * @param int|null $actorid Инициатор.
     * @param int|null $categoryid Категория.
     * @param int $cursor Последний обработанный ID.
     */
    private static function enqueue(int $courseid, ?int $cmid, ?int $actorid, ?int $categoryid, int $cursor): void {
        $task = new self();
        $task->set_component('mod_smoothlingua');
        $task->set_custom_data(compact('courseid', 'cmid', 'actorid', 'categoryid', 'cursor'));
        if (manager::queue_adhoc_task($task) === false) {
            throw new \moodle_exception('reviewtaskqueuefailed', 'mod_smoothlingua');
        }
    }

    /** Запускает одну порцию сверки. */
    public function execute(): void {
        $scope = $this->get_custom_data();
        if (is_object($scope) && property_exists($scope, 'teachergeneration')) {
            $this->execute_teacher_removal($scope);
            return;
        }
        $courseid = (int) $scope->courseid;
        $actorid = isset($scope->actorid) ? (int) $scope->actorid : null;
        $cmid = isset($scope->cmid) ? (int) $scope->cmid : null;
        $categoryid = isset($scope->categoryid) ? (int) $scope->categoryid : null;
        $cursor = (int) $scope->cursor;
        $ids = $courseid > 0 ? self::work_ids($courseid, $cmid, $cursor) : self::course_ids($categoryid, $cursor);
        foreach ($ids as $id) {
            if ($courseid > 0) {
                intake::reconcile((int) $id, $actorid);
            } else {
                self::queue((int) $id, null, $actorid);
            }
        }
        if (count($ids) === self::BATCH_SIZE) {
            self::enqueue($courseid, $cmid, $actorid, $categoryid, (int) end($ids));
        }
    }

    /**
     * Повторяет единственное доказанное снятие при неизменном поколении и занятом курсе.
     *
     * @param \stdClass $scope Сохранённые координаты задачи.
     */
    private function execute_teacher_removal(\stdClass $scope): void {
        if (count(get_object_vars($scope)) !== 3 || !is_int($scope->courseid ?? null) || $scope->courseid < 1
                || !is_int($scope->teachergeneration) || $scope->teachergeneration < 1 || !property_exists($scope, 'actorid')
                || ($scope->actorid !== null && (!is_int($scope->actorid) || $scope->actorid < 1))) {
            throw new \invalid_parameter_exception();
        }
        if (!course_settings::disable_teacher_after_removal($scope->courseid, $scope->teachergeneration, $scope->actorid)) {
            $this->set_soft_retry_delay();
        }
    }

    /**
     * Возвращает порцию работ курса или элемента.
     *
     * @param int $courseid Курс.
     * @param int|null $cmid Модуль.
     * @param int $cursor Предыдущий ID.
     * @return array<int, int|string> ID работ.
     */
    private static function work_ids(int $courseid, ?int $cmid, int $cursor): array {
        global $DB;
        $sql = "SELECT id FROM {smoothlingua_reviewwork}
                 WHERE courseid = :courseid AND state IN ('open', 'blocked') AND id > :cursor";
        $params = ['courseid' => $courseid, 'cursor' => $cursor];
        if ($cmid !== null) {
            $sql .= ' AND cmid = :cmid';
            $params['cmid'] = $cmid;
        }
        return array_keys($DB->get_records_sql($sql . ' ORDER BY id', $params, 0, self::BATCH_SIZE));
    }

    /**
     * Возвращает порцию курсов с активными маршрутами.
     *
     * @param int|null $categoryid Категория или весь сайт.
     * @param int $cursor Предыдущий ID.
     * @return array<int, int|string> ID курсов.
     */
    private static function course_ids(?int $categoryid, int $cursor): array {
        global $DB;
        $sql = "SELECT c.id FROM {course} c
                 WHERE c.id > :cursor AND EXISTS (
                     SELECT 1 FROM {smoothlingua_reviewwork} w WHERE w.courseid = c.id AND w.state IN ('open', 'blocked')
                 )";
        $params = ['cursor' => $cursor];
        if ($categoryid !== null) {
            $context = coursecat::instance($categoryid, IGNORE_MISSING);
            if ($context === false || $context->path === null) {
                return [];
            }
            $sql .= ' AND EXISTS (SELECT 1 FROM {context} cx WHERE cx.instanceid = c.id AND cx.contextlevel = :level AND '
                . $DB->sql_like('cx.path', ':path') . ')';
            $params += ['level' => CONTEXT_COURSE, 'path' => $DB->sql_like_escape($context->path . '/') . '%'];
        }
        return array_keys($DB->get_records_sql($sql . ' ORDER BY c.id', $params, 0, self::BATCH_SIZE));
    }
}
