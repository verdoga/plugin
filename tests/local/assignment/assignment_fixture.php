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
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\text_storage;

/**
 * Создаёт урок, публикации и реальные Moodle-составы для проверок назначений.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait assignment_fixture {
    /** @var int Курс Moodle. */
    private int $courseid;

    /** @var int Элемент курса Moodle. */
    private int $cmid;

    /** @var int Постоянный урок. */
    private int $lessonid;

    /** @var int Текущая публикация. */
    private int $contentid;

    /** @var int Редактирующий преподаватель. */
    private int $teacherid;

    /** Создаёт штатный CM и зачисляет преподавателя средствами Moodle. */
    private function create_assignment_activity(int $groupmode = VISIBLEGROUPS, bool $completion = false): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/group/lib.php');
        require_once($CFG->libdir . '/completionlib.php');

        $this->setAdminUser();
        if ($completion) {
            set_config('enablecompletion', 1);
        }
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['format' => 'topics', 'enablecompletion' => (int) $completion]);
        $this->courseid = (int) $course->id;
        $this->teacherid = (int) $generator->create_user()->id;
        self::assertTrue($generator->enrol_user($this->teacherid, $this->courseid, 'editingteacher'));
        $sourceid = 'Lesson-' . $this->courseid;
        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $this->courseid, 'lessonid' => $this->lessonid, 'name' => 'Assignment lesson',
            'completionalltasks' => (int) $completion, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $this->cmid = (int) add_course_module((object) [
            'course' => $this->courseid, 'instance' => $instanceid,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
            'visible' => 1, 'groupmode' => $groupmode,
            'completion' => $completion ? COMPLETION_TRACKING_AUTOMATIC : COMPLETION_TRACKING_NONE,
        ]);
        course_add_cm_to_section($this->courseid, $this->cmid, 0);
        $this->setUser($this->teacherid);
    }

    /** @return list<int> ID активных участников, зачисленных с ролью учащегося. */
    private function assignment_users(int $count): array {
        $users = [];
        $generator = $this->getDataGenerator();
        for ($index = 0; $index < $count; $index++) {
            $userid = (int) $generator->create_user()->id;
            self::assertTrue($generator->enrol_user($userid, $this->courseid, 'student'));
            $users[] = $userid;
        }
        return $users;
    }

    /**
     * Создаёт группу через Moodle Groups API.
     *
     * @param list<int> $userids Состав группы.
     * @param array<string, mixed> $properties Дополнительные свойства группы.
     * @return int ID группы Moodle.
     */
    private function assignment_group(array $userids, array $properties = []): int {
        $groupid = (int) $this->getDataGenerator()->create_group(['courseid' => $this->courseid] + $properties)->id;
        foreach ($userids as $userid) {
            self::assertTrue(groups_add_member($groupid, $userid));
        }
        return $groupid;
    }

    /** Получает фактический CM текущего актора или указанного пользователя Moodle. */
    private function assignment_cm(?int $userid = null): cm_info {
        return get_fast_modinfo($this->courseid, $userid)->get_cm($this->cmid);
    }

    /**
     * Устанавливает тестовую публикацию без журнала импорта.
     *
     * @param list<array{0:string,1:string,2:string|null,3?:bool|null,4?:string}> $nodes Ноды в порядке обхода.
     * @param int $version Номер редакции.
     * @return array<string,int> Постоянные ID по исходному ID.
     */
    private function publish_assignment_revision(array $nodes, int $version = 1): array {
        global $DB;

        [$this->contentid, $nodeids] = $this->stage_assignment_revision($nodes, $version);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $this->contentid, ['id' => $this->lessonid]);
        return $nodeids;
    }

    /**
     * Записывает дерево от корня к листьям, переиспользуя постоянные ID.
     *
     * @param list<array{0:string,1:string,2:string|null,3?:bool|null,4?:string}> $nodes Ноды в порядке обхода.
     * @param int $version Номер редакции.
     * @param int|null $planid ID плана для подготовленной публикации.
     * @return array{int,array<string,int>} ID редакции и постоянные ID нод.
     */
    private function stage_assignment_revision(array $nodes, int $version, ?int $planid = null): array {
        global $DB;

        $contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $this->lessonid, 'version' => $version, 'importlessonid' => $planid,
            'formatversion' => '1.0', 'title' => 'Assignment lesson', 'linecount' => 1,
            'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => $planid === null ? 'published' : 'ready',
        ]);
        $pageid = (int) $DB->insert_record('smoothlingua_page', [
            'contentid' => $contentid, 'sourceid' => 'Page', 'sourcekey' => hash('sha256', 'Page'), 'sortindex' => 0,
        ]);
        $nodeids = [];
        $placements = [];
        foreach ($nodes as $index => $node) {
            [$sourceid, , $parentid] = $node;
            $nodeid = $this->assignment_node($sourceid, $node[3] ?? false);
            $placements[$sourceid] = $this->place_assignment_node(
                $contentid,
                $pageid,
                $nodeid,
                $parentid === null ? null : $placements[$parentid],
                $index,
                $node,
            );
            $nodeids[$sourceid] = $nodeid;
        }
        return [$contentid, $nodeids];
    }

    /** Сохраняет исходный ID и режим speaking так же, как подготовка импорта. */
    private function assignment_node(string $sourceid, bool $speaking): int {
        global $DB;

        $key = ['lessonid' => $this->lessonid, 'sourcekey' => hash('sha256', $sourceid)];
        $nodeid = $DB->get_field('smoothlingua_node', 'id', $key);
        if ($nodeid === false) {
            $nodeid = $DB->insert_record('smoothlingua_node', $key + ['sourceid' => text_storage::encode($sourceid)]);
        }
        if ($speaking && !$DB->record_exists('smoothlingua_speaking', ['nodeid' => $nodeid])) {
            $DB->insert_record('smoothlingua_speaking', ['nodeid' => $nodeid]);
        }
        return (int) $nodeid;
    }

    /** Записывает размещение и только требуемую для этого тестового дерева авторскую строку. */
    private function place_assignment_node(
        int $contentid,
        int $pageid,
        int $nodeid,
        ?int $parentid,
        int $sortindex,
        array $node,
    ): int {
        global $DB;

        $placementid = (int) $DB->insert_record('smoothlingua_nodecontent', [
            'contentid' => $contentid, 'pageid' => $pageid, 'nodeid' => $nodeid, 'parentid' => $parentid,
            'nodetype' => $node[1], 'sortindex' => $sortindex, 'speaking' => $node[3] ?? null,
        ]);
        if (isset($node[4]) || $node[1] === 'text') {
            $DB->insert_record('smoothlingua_data', [
                'nodecontentid' => $placementid, 'sortindex' => 0, 'datatype' => 'text',
                'datarole' => $node[1] === 'text' ? 'body' : 'title',
                'textvalue' => text_storage::encode($node[4] ?? 'Read these materials.'), 'hint' => '',
            ]);
        }
        return $placementid;
    }

    /** Возвращает опубликованную или ожидающую переназначения строку преподавателя. */
    private function assignment_row(int $nodeid): array {
        $targets = config::list_targets($this->courseid, $this->teacherid, [], 0, 100);
        $rows = array_column($targets['rows'], null, 'nodeid');
        self::assertArrayHasKey($nodeid, $rows);
        return $rows[$nodeid];
    }

    /** Собирает запрос преподавателя с актуальным отпечатком строки. */
    private function assignment_command(
        int $nodeid,
        string $mode,
        array $groupids = [],
        bool $swaproles = false,
        string $operation = 'replace',
        bool $waitconfirmed = false,
    ): array {
        return compact('nodeid', 'mode', 'groupids', 'swaproles', 'operation', 'waitconfirmed')
            + ['expected' => $this->assignment_row($nodeid)['expected']];
    }

    /** Выполняет форму по публичному API назначения. */
    private function apply_assignment(array $command): array {
        [$preview] = array_values(config::preview($this->courseid, $this->teacherid, [$command]));
        [$result] = array_values(config::apply($this->courseid, $this->teacherid, [[
            'nodeid' => $command['nodeid'], 'confirmtoken' => $preview['confirmtoken'],
        ]]));
        return $result;
    }
}
