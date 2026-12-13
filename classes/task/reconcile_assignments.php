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
use mod_smoothlingua\local\assignment\cycle;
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
     * @param int $afterid Курсор связи, курса или элемента.
     * @param int $cmid Один элемент при событии его контекста либо ноль для курса.
     * @param bool $refresh Обновление выполнения уроков после изменения настроек Moodle.
     */
    public static function queue(
        int $courseid,
        int $groupid,
        int $userid,
        int $categoryid,
        int $actorid,
        int $afterid = 0,
        int $cmid = 0,
        bool $refresh = false,
    ): void {
        $task = new self();
        $task->set_custom_data(compact('courseid', 'groupid', 'userid', 'categoryid', 'actorid', 'afterid', 'cmid', 'refresh'));
        if (manager::queue_adhoc_task($task, false) === false) {
            throw new moodle_exception('assignmenttechnicalfailure', 'mod_smoothlingua');
        }
    }

    /** Обрабатывает курс или следующую порцию системной области. */
    public function execute(): void {
        global $DB;
        $data = (array) $this->get_custom_data() + ['cmid' => 0, 'refresh' => false];
        foreach (['courseid', 'groupid', 'userid', 'categoryid', 'actorid', 'afterid', 'cmid'] as $field) {
            if (!isset($data[$field]) || !is_int($data[$field]) || $data[$field] < 0) {
                return;
            }
        }
        if (!is_bool($data['refresh'])) {
            return;
        }
        if ($data['courseid'] === 0) {
            if (!$data['refresh']) {
                $this->queue_courses($data);
            }
            return;
        }
        if (!$DB->record_exists_select(
            'course',
            'id = :courseid AND (deletioninprogress = 0 OR deletioninprogress IS NULL)',
            ['courseid' => $data['courseid']],
        )) {
            return;
        }
        if ($data['refresh']) {
            $this->queue_completion_refreshes($data);
            return;
        }
        $result = reconcile::affected_course(
            $data['courseid'],
            $data['groupid'] ?: null,
            $data['userid'] ?: null,
            $data['afterid'],
            self::BINDINGS_PER_TASK,
            $data['actorid'] ?: null,
            $data['cmid'] ?: null,
        );
        if ($result['nextafterid'] !== null) {
            self::queue($data['courseid'], $data['groupid'], $data['userid'], 0, $data['actorid'], $result['nextafterid'], $data['cmid']);
        }
    }

    /**
     * Ставит пересчёт выполнения для действующих элементов с сохранённым совместным режимом.
     *
     * Связи с группами могут ожидать состава или уже быть закрыты. Их отсутствие не определяет выполнение.
     *
     * @param array $data Подтверждённый курс, элемент при его наличии и курсор.
     */
    private function queue_completion_refreshes(array $data): void {
        global $DB;
        $params = [
            'courseid' => $data['courseid'], 'afterid' => $data['afterid'],
            'missing' => 'target_missing', 'changed' => 'target_kind_changed',
            'variantpair' => 'pair', 'variantgroup' => 'group', 'speechpair' => 'pair', 'speechgroup' => 'group',
        ];
        $filter = '';
        if ($data['cmid'] !== 0) {
            $filter = ' AND cm.id = :cmid';
            $params['cmid'] = $data['cmid'];
        }
        $sql = "SELECT cm.id
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'smoothlingua'
                  JOIN {smoothlingua} s ON s.id = cm.instance AND s.course = cm.course
                  JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = cm.course
                 WHERE cm.course = :courseid AND cm.id > :afterid AND cm.deletioninprogress = 0 $filter
                   AND EXISTS (
                        SELECT 1 FROM {smoothlingua_groupcfg} cfg
                          JOIN {smoothlingua_node} n ON n.id = cfg.nodeid AND n.lessonid = l.id
                          JOIN {smoothlingua_nodecontent} nc ON nc.nodeid = n.id AND nc.contentid = l.currentcontentid
                     LEFT JOIN {smoothlingua_speaking} sp ON sp.nodeid = n.id
                         WHERE (cfg.reason IS NULL OR cfg.reason NOT IN (:missing, :changed))
                           AND ((cfg.targetkind = 'variants' AND nc.nodetype = 'variants'
                                 AND cfg.variantmode IN (:variantpair, :variantgroup))
                               OR (cfg.targetkind = 'speaking' AND nc.nodetype = 'task' AND nc.speaking = 1
                                   AND sp.mode IN (:speechpair, :speechgroup)))
                   )
              ORDER BY cm.id";
        $modules = $DB->get_records_sql($sql, $params, 0, self::BINDINGS_PER_TASK);
        foreach (array_keys($modules) as $cmid) {
            cycle::queue_refresh((int) $cmid, null);
        }
        if (count($modules) === self::BINDINGS_PER_TASK) {
            self::queue($data['courseid'], 0, 0, 0, $data['actorid'], (int) array_key_last($modules), $data['cmid'], true);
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
                 WHERE c.id > :afterid AND (c.deletioninprogress = 0 OR c.deletioninprogress IS NULL) $filter AND EXISTS (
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
