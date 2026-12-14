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
use invalid_parameter_exception;
use mod_smoothlingua\local\meeting\reconcile;
use mod_smoothlingua\observer;
use mod_smoothlingua\privacy\meeting;
use moodle_exception;
use stdClass;

/**
 * Перечитывает проверенную область встречи и продолжает сверку порциями.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reconcile_meetings extends adhoc_task {
    /** @var int Предельное число курсов в порции широкого сигнала. */
    private const int COURSE_BATCH = 32;

    /** @var list<string> Допустимые источники сверки. */
    private const array REASONS = [
        'assignment_confirmed', 'assignment_closed', 'source_publication', 'visibility_changed', 'deadline',
        'projection_repair', 'source_deleted', 'account_deleted',
    ];

    /** Возвращает локализованное название задачи. */
    public function get_name(): string {
        return get_string('taskmeetingreconcile', 'mod_smoothlingua');
    }

    /**
     * Ставит адресную задачу, в том числе внутри транзакции публикации.
     *
     * @param int $courseid Курс области.
     * @param array $scope Проверенные координаты и курсор.
     * @param string $reason Код исходного изменения.
     * @param string|null $operationkey Устойчивый ключ, если исходная операция известна.
     */
    public static function queue(int $courseid, array $scope, string $reason, ?string $operationkey = null): void {
        $operationkey ??= bin2hex(random_bytes(16));
        self::enqueue(compact('courseid', 'scope', 'reason', 'operationkey'));
    }

    /**
     * Ставит ограниченный обход курсов категории, субъекта или общего системного контекста.
     *
     * @param int|null $categoryid Корневая категория.
     * @param int|null $userid Пользователь с текущими или историческими данными.
     * @param string $reason Код исходного изменения.
     */
    public static function queue_related(?int $categoryid, ?int $userid, string $reason): void {
        $operationkey = bin2hex(random_bytes(16));
        $cursor = 0;
        self::enqueue(compact('categoryid', 'userid', 'reason', 'operationkey', 'cursor'));
    }

    /**
     * Выполняет порцию адресной сверки и сохраняет курсор продолжения.
     *
     * @param int $courseid Курс области.
     * @param array $scope Проверенные координаты и курсор.
     * @param string $reason Код исходного изменения.
     * @param string $operationkey Устойчивый ключ источника.
     */
    public static function run(int $courseid, array $scope, string $reason, string $operationkey): void {
        global $DB;

        $DB->mark_tables_for_primary('course', 'context');
        if (!$DB->record_exists('course', ['id' => $courseid])) {
            if (!$DB->record_exists('context', ['instanceid' => $courseid, 'contextlevel' => CONTEXT_COURSE])
                    && !observer::repair_course_links($courseid, self::COURSE_BATCH)) {
                throw new moodle_exception('importdefer_lock', 'mod_smoothlingua');
            }
            return;
        }
        $result = reconcile::apply($courseid, $scope, $reason, $operationkey);
        if (in_array($reason, ['account_deleted', 'deadline', 'projection_repair'], true)) {
            $userid = $reason === 'account_deleted' && $scope['kind'] === 'user' ? $scope['id'] : null;
            foreach ($result['affected'] as $meetingid) {
                meeting::erase_deleted_users($courseid, $meetingid, $userid);
            }
        }
        if ($result['nextafterid'] !== null) {
            $scope['afterid'] = $result['nextafterid'];
            self::queue($courseid, $scope, $reason, $operationkey);
        }
    }

    /** Запускает одну сохранённую порцию работ. */
    public function execute(): void {
        $data = $this->get_custom_data();
        if (!$data instanceof stdClass || !in_array($data->reason ?? null, self::REASONS, true)
                || !is_string($data->operationkey ?? null) || !preg_match('/\A[a-f0-9]{32}\z/D', $data->operationkey)) {
            throw new invalid_parameter_exception();
        }
        if (!isset($data->courseid)) {
            self::expand_courses($data);
            return;
        }
        if (!is_int($data->courseid) || $data->courseid < 1 || !(($data->scope ?? null) instanceof stdClass)) {
            throw new invalid_parameter_exception();
        }
        $scope = (array) $data->scope;
        self::validate_scope($scope);
        self::run($data->courseid, $scope, $data->reason, $data->operationkey);
    }

    /**
     * Сохраняет только проверяемые идентификаторы и причину в штатной очереди.
     *
     * @param array $data Данные одной порции.
     */
    private static function enqueue(array $data): void {
        $task = new self();
        $task->set_component('mod_smoothlingua');
        $task->set_custom_data($data);
        if (manager::queue_adhoc_task($task, true) === false) {
            throw new moodle_exception('taskmeetingqueuefailed', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет формат координат из штатной очереди до передачи в домен.
     *
     * @param array $scope Сохранённые координаты.
     */
    private static function validate_scope(array $scope): void {
        if (!in_array($scope['kind'] ?? null, ['course', 'group', 'module', 'goal', 'assignment', 'user', 'meeting'], true)
                || !is_int($scope['id'] ?? null) || $scope['id'] < 1
                || !is_int($scope['afterid'] ?? 0) || ($scope['afterid'] ?? 0) < 0) {
            throw new invalid_parameter_exception();
        }
        $nodeid = $scope['nodeid'] ?? null;
        if ($scope['kind'] === 'goal' ? (!is_int($nodeid) || $nodeid < 1) : $nodeid !== null) {
            throw new invalid_parameter_exception();
        }
    }

    /**
     * Ставит адресные порции только для курсов с данными встреч.
     *
     * @param stdClass $data Данные широкого сигнала из очереди.
     */
    private static function expand_courses(stdClass $data): void {
        $categoryid = $data->categoryid ?? null;
        $userid = $data->userid ?? null;
        $cursor = $data->cursor ?? null;
        if (($categoryid !== null && (!is_int($categoryid) || $categoryid < 1))
                || ($userid !== null && (!is_int($userid) || $userid < 1))
                || !is_int($cursor) || $cursor < 0 || ($categoryid !== null && $userid !== null)) {
            throw new invalid_parameter_exception();
        }
        $ids = $userid === null ? self::course_ids($categoryid, $cursor)
            : meeting::course_ids_for_user($userid, $cursor, self::COURSE_BATCH);
        foreach ($ids as $courseid) {
            $scope = $userid === null ? ['kind' => 'course', 'id' => $courseid] : ['kind' => 'user', 'id' => $userid];
            self::queue($courseid, $scope, $data->reason, $data->operationkey);
            $cursor = $courseid;
        }
        if (count($ids) === self::COURSE_BATCH) {
            $data->cursor = $cursor;
            self::enqueue((array) $data);
        }
    }

    /**
     * Выбирает порцию живых курсов с записями встреч и действующей иерархией контекстов.
     *
     * @param int|null $categoryid Корневая категория широкого сигнала.
     * @param int $cursor Последний ID обработанного курса.
     * @return list<int> Кандидаты в порядке ID.
     */
    private static function course_ids(?int $categoryid, int $cursor): array {
        global $DB;

        $sql = 'SELECT c.id FROM {course} c JOIN {context} ctx ON ctx.instanceid = c.id AND ctx.contextlevel = :level
                 WHERE c.id > :cursor AND EXISTS (SELECT 1 FROM {smoothlingua_meet} m WHERE m.courseid = c.id)';
        $params = ['level' => CONTEXT_COURSE, 'cursor' => $cursor];
        if ($categoryid !== null) {
            $category = coursecat::instance($categoryid, IGNORE_MISSING);
            if ($category === false || $category->path === null) {
                return [];
            }
            $sql .= ' AND ' . $DB->sql_like('ctx.path', ':path');
            $params['path'] = $DB->sql_like_escape($category->path . '/') . '%';
        }
        $courses = $DB->get_records_sql($sql . ' ORDER BY c.id', $params, 0, self::COURSE_BATCH);
        return array_map('intval', array_keys($courses));
    }
}
