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

use core\task\adhoc_task;
use core\task\manager;
use mod_smoothlingua\local\assignment\reconcile;
use moodle_exception;

/**
 * Порциями сверяет назначения после системных событий.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reconcile_assignments extends adhoc_task {
    /** @var int Максимум связей в одной задаче курса. */
    private const int BINDINGS_PER_TASK = 32;

    /** Возвращает название для очереди Moodle. */
    public function get_name(): string {
        return get_string('reconcileassignments', 'mod_smoothlingua');
    }

    /**
     * Ставит системную задачу сверки, сохраняя продолжение порции.
     *
     * @param int $courseid Курс или ноль для обхода курсов.
     * @param int $groupid Группа или ноль.
     * @param int $userid Субъект или ноль.
     * @param int $categoryid Область категории или ноль.
     * @param int $actorid Инициатор подтверждённого события или ноль.
     * @param int $afterid Курсор связи либо курса.
     */
    public static function queue(int $courseid, int $groupid, int $userid, int $categoryid, int $actorid, int $afterid = 0): void {
        $task = new self();
        $task->set_custom_data(compact('courseid', 'groupid', 'userid', 'categoryid', 'actorid', 'afterid'));
        if (manager::queue_adhoc_task($task, false) === false) {
            throw new moodle_exception('assignmenttechnicalfailure', 'mod_smoothlingua');
        }
    }

    /** Обрабатывает курс или следующую порцию системной области. */
    public function execute(): void {
        global $DB;
        $data = (array) $this->get_custom_data();
        foreach (['courseid', 'groupid', 'userid', 'categoryid', 'actorid', 'afterid'] as $field) {
            if (!isset($data[$field]) || !is_int($data[$field]) || $data[$field] < 0) {
                return;
            }
        }
        if ($data['courseid'] === 0) {
            $this->queue_courses($data);
            return;
        }
        if (!$DB->record_exists('course', ['id' => $data['courseid'], 'deletioninprogress' => 0])) {
            return;
        }
        $result = reconcile::affected_course(
            $data['courseid'],
            $data['groupid'] ?: null,
            $data['userid'] ?: null,
            $data['afterid'],
            self::BINDINGS_PER_TASK,
            $data['actorid'] ?: null,
        );
        if ($result['nextafterid'] !== null) {
            self::queue($data['courseid'], $data['groupid'], $data['userid'], 0, $data['actorid'], $result['nextafterid']);
        }
    }

    /**
     * Выбирает ограниченную порцию действующих курсов в системной области или категории.
     *
     * @param array $data Курсоры и факты Moodle-события.
     */
    private function queue_courses(array $data): void {
        global $DB;
        $params = ['afterid' => $data['afterid'], 'level' => CONTEXT_COURSE];
        $filter = '';
        if ($data['categoryid'] > 0) {
            $category = \context_coursecat::instance($data['categoryid'], IGNORE_MISSING);
            if ($category === false) {
                return;
            }
            $filter = ' AND ' . $DB->sql_like('cx.path', ':category');
            $params['category'] = $DB->sql_like_escape($category->path) . '/%';
        }
        $sql = "SELECT c.id FROM {course} c
                  JOIN {context} cx ON cx.contextlevel = :level AND cx.instanceid = c.id
                 WHERE c.id > :afterid AND c.deletioninprogress = 0 $filter AND EXISTS (
                       SELECT 1 FROM {smoothlingua_lesson} l
                         JOIN {smoothlingua_node} n ON n.lessonid = l.id
                         JOIN {smoothlingua_groupcfg} cfg ON cfg.nodeid = n.id
                         JOIN {smoothlingua_groupbind} b ON b.cfgid = cfg.id AND b.assignmentid IS NOT NULL
                        WHERE l.courseid = c.id
                 )
              ORDER BY c.id";
        $courses = $DB->get_records_sql($sql, $params, 0, self::BINDINGS_PER_TASK);
        foreach (array_keys($courses) as $id) {
            self::queue((int) $id, $data['groupid'], $data['userid'], 0, $data['actorid']);
        }
        if (count($courses) === self::BINDINGS_PER_TASK) {
            self::queue(0, $data['groupid'], $data['userid'], $data['categoryid'], $data['actorid'], (int) array_key_last($courses));
        }
    }
}
