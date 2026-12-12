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

namespace mod_smoothlingua\local\player;

use mod_smoothlingua\integration\assignment_provider;
use mod_smoothlingua\integration\meeting_provider;
use mod_smoothlingua\integration\speaking_provider;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\assignment\context as assignment_context;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\reader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Проверки границы допуска по текущим назначениям и персональной сдаче.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(assignments::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class assignments_test extends \advanced_testcase {
    use assignment_fixture;

    /** @var array<string,int> Постоянные ноды по исходному ID. */
    private array $nodes;
    /** @var array<string,int> Размещения текущей публикации по исходному ID. */
    private array $placements;
    /** @var int Группировка элемента курса. */
    private int $groupingid;
    /** @var int Совместная группа в группировке. */
    private int $groupid;
    /** @var int Текущий ученик. */
    private int $actor;
    /** @var int Участник пары в этой же группе. */
    private int $partner;
    /** @var int Третий зачисленный ученик. */
    private int $third;

    /** Сохранённая сигнатура прежнего интерфейса позволяет загрузить существующий компонент. */
    public function test_f10_assignment_port_contract(): void {
        $this->assert_port(assignment_provider::class, 'assignments', ['context' => 'array', 'scopes' => 'array']);
    }

    /** Проверяет сигнатуру существующего порта чтения речевого статуса. */
    public function test_f11_speaking_port_contract(): void {
        $this->assert_port(speaking_provider::class, 'status', ['context' => 'array', 'tasks' => 'array', 'purpose' => 'string']);
    }

    /** Проверяет сигнатуру существующего порта чтения встреч. */
    public function test_f12_meeting_port_contract(): void {
        $this->assert_port(meeting_provider::class, 'targets', ['context' => 'array', 'tasks' => 'array']);
    }

    /** У клиента внешнего компонента один обязательный экземплярный метод. */
    private function assert_port(string $interface, string $method, array $parameters): void {
        $this->assertTrue(interface_exists($interface), $interface);
        $port = new \ReflectionClass($interface);
        $this->assertCount(1, $port->getMethods());
        $operation = $port->getMethod($method);
        $this->assertTrue($operation->isPublic());
        $this->assertFalse($operation->isStatic());
        $this->assertSame('array', (string) $operation->getReturnType());
        $signature = [];
        foreach ($operation->getParameters() as $parameter) {
            $this->assertFalse($parameter->isOptional());
            $this->assertFalse($parameter->isPassedByReference());
            $signature[$parameter->getName()] = (string) $parameter->getType();
        }
        $this->assertSame($parameters, $signature);
    }

    /** Создаёт опубликованный урок, принудительный режим и состав в группировке Moodle. */
    private function create_activity(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/group/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $this->courseid = (int) $course->id;
        $this->teacherid = (int) $generator->create_user()->id;
        $this->assertTrue($generator->enrol_user($this->teacherid, $this->courseid, 'editingteacher'));
        [$this->actor, $this->partner, $this->third] = $this->assignment_users(3);
        $this->groupingid = (int) $generator->create_grouping(['courseid' => $this->courseid])->id;
        $this->groupid = $this->grouped([$this->actor, $this->partner]);
        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->courseid, 'sourceid' => 'Lesson-A', 'sourcekey' => identity::lesson_key('Lesson-A'),
        ]);
        $instance = (int) $DB->insert_record('smoothlingua', [
            'course' => $this->courseid, 'lessonid' => $this->lessonid, 'name' => 'Lesson',
            'intro' => '', 'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $this->cmid = (int) add_course_module((object) [
            'course' => $this->courseid, 'instance' => $instance, 'groupmode' => VISIBLEGROUPS, 'groupingid' => $this->groupingid,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($course, $this->cmid, 0);
        // Непубликуемая нода разводит последовательности постоянных ID и ID размещений.
        $DB->insert_record('smoothlingua_node', [
            'lessonid' => $this->lessonid, 'sourceid' => 'unplaced', 'sourcekey' => hash('sha256', 'unplaced'),
        ]);
        $this->publish_topology();
        $this->setUser($this->actor);
    }

    /** Включает существующих участников в группу из группировки учебного элемента. */
    private function grouped(array $userids): int {
        $groupid = $this->assignment_group($userids);
        $this->assertTrue(groups_assign_grouping($this->groupingid, $groupid));
        return $groupid;
    }

    /** Публикует отдельные области, пошаговую речь, вложенные варианты и частные ответы. */
    private function publish_topology(): void {
        $this->nodes = $this->publish_assignment_revision([
            ['common', 'text', null],
            ['choice', 'variants', null],
            ['left', 'variant', 'choice'],
            ['left-task', 'task', 'left'],
            ['left-step', 'step', 'left-task'],
            ['left-speaking', 'task', 'left-step', true],
            ['right', 'variant', 'choice'],
            ['right-speaking', 'task', 'right', true],
            ['group-speaking', 'task', null, true],
            ['personal-speaking', 'task', null, true],
            ['outer', 'variants', null],
            ['outer-left', 'variant', 'outer'],
            ['outer-right', 'variant', 'outer'],
            ['nested', 'variants', 'outer-right'],
            ['nested-left', 'variant', 'nested'],
            ['nested-material', 'text', 'nested-left'],
            ['nested-right', 'variant', 'nested'],
            ['answers', 'answerKey', 'group-speaking'],
            ['private-choice', 'variants', 'answers'],
            ['private-branch', 'variant', 'private-choice'],
            ['private-speaking', 'task', 'private-branch', true],
            ['private-standalone', 'task', 'answers', true],
        ]);
        $this->placements = array_column($this->publication()['placements'], 'placementid', 'sourceid');
    }

    /** Читает действующую публикацию с текущими настройками самостоятельной речи. */
    private function publication(): array {
        $publication = reader::read_display_publication($this->assignment_cm());
        $this->assertNotNull($publication);
        return $publication;
    }

    /** Параметры, которые внешний владелец вправе получить о текущей выдаче. */
    private function context(int $userid): array {
        $cm = get_fast_modinfo($this->courseid)->get_cm($this->cmid);
        return [
            'courseid' => $this->courseid, 'cmid' => $this->cmid, 'lessonid' => $this->lessonid,
            'lessonsourceid' => 'Lesson-A', 'userid' => $userid, 'groupingid' => $this->groupingid,
            'groupmode' => (int) groups_get_activity_groupmode($cm),
        ];
    }

    /** Нормализация выполняется заново с modinfo для текущего пользователя. */
    private function resolve(): array {
        global $USER;
        $cm = get_fast_modinfo($this->courseid)->get_cm($this->cmid);
        return assignments::resolve($cm, \context_module::instance($this->cmid), $this->publication(), (int) $USER->id);
    }

    /** Возвращает поддерживаемый стык Player для проверки ответа по совместному речевому ключу. */
    private function pair(int $assignmentid = 101, int $passno = 1, int $roleindex = 1, ?array $partner = null): array {
        return [
            'assignmentid' => $assignmentid, 'passno' => $passno, 'targetnodeid' => $this->nodes['choice'],
            'branchnodeid' => $this->nodes['left'], 'mode' => 'pair', 'roleindex' => $roleindex,
            'members' => [
                ['userid' => $this->actor, 'nickname' => 'A'],
                $partner ?? ['userid' => $this->partner, 'nickname' => 'B'],
            ],
        ];
    }

    /** Настраивает независимых владельцев чата и встречи. */
    private function bind_speaking(): void {
        $speaking = new class implements speaking_provider {
            public function status(array $context, array $tasks, string $purpose): array {
                return assignments_test_feed::read('speaking', $context, $tasks, $purpose);
            }
        };
        $meeting = new class implements meeting_provider {
            public function targets(array $context, array $tasks): array {
                return assignments_test_feed::read('meeting', $context, $tasks);
            }
        };
        $this->bind('mod_page', 'speaking_provider', 'speakingprovider', $speaking);
        $this->bind('mod_book', 'meeting_provider', 'meetingprovider', $meeting);
    }

    /** Разрешение поставщика проходит через штатный менеджер установленных компонентов. */
    private function bind(string $component, string $port, string $setting, object $stub): void {
        $class = $component . '\\smoothlingua\\' . $port;
        if (!class_exists($class)) {
            class_alias($stub::class, $class);
        }
        $this->assertInstanceOf($stub::class, new $class());
        set_config($setting, $component, 'mod_smoothlingua');
    }

    /** Независимая проверка тестового контекста на базовой Moodle без F08–F12. */
    public function test_native_activity_and_current_membership_fixture(): void {
        $this->create_activity();
        $context = \context_module::instance($this->cmid);
        $cm = get_fast_modinfo($this->courseid)->get_cm($this->cmid);
        $this->assertSame('smoothlingua', $cm->modname);
        $this->assertTrue(has_capability('mod/smoothlingua:view', $context));
        $this->assertSame($this->groupingid, (int) $cm->groupingid);
        $this->assertNotSame((int) $cm->groupmode, (int) groups_get_activity_groupmode($cm));
        $this->assertArrayHasKey($this->groupid, groups_get_activity_allowed_groups($cm, $this->actor));
        $this->assertTrue(groups_is_member($this->groupid, $this->partner));
        $this->assertFalse(groups_is_member($this->groupid, $this->third));
    }

    /** Свободная топология, ожидание и восстановление читаются из актуальной настройки Moodle. */
    public function test_free_waiting_and_recovery_use_native_assignment(): void {
        $this->create_activity();
        $target = $this->nodes['choice'];
        $free = $this->resolve();
        $this->assertSame('free', $free['scopes'][$target]['state']);
        $this->assertSame([$this->nodes['left'], $this->nodes['right']], $free['scopes'][$target]['branches']);
        $this->assertSame([], $free['scopes'][$target]['assignments']);
        $this->assertTrue($free['visible'][$this->placements['nested-material']]);

        set_config('assignmentsprovider', 'local_missingdisplayqa', 'mod_smoothlingua');
        $this->assertSame($free, $this->resolve());
        $this->configure('choice', 'pair');
        $this->assert_closed($this->resolve(), 'waiting');

        $bindings = $this->configure('choice', 'pair', [$this->groupid]);
        $result = $this->resolve();
        $scope = $result['scopes'][$target];
        $this->assertSame('assigned', $scope['state']);
        $this->assertSame([$bindings[$this->groupid]], array_column($scope['assignments'], 'assignmentid'));
        $branch = $scope['assignments'][0]['branchnodeid'];
        $this->assertSame([$branch], $scope['branches']);
        $visible = $branch === $this->nodes['left'] ? 'left-speaking' : 'right-speaking';
        $hidden = $visible === 'left-speaking' ? 'right-speaking' : 'left-speaking';
        $this->assertTrue($result['visible'][$this->placements[$visible]]);
        $this->assertArrayNotHasKey($this->placements[$hidden], $result['visible']);
        $this->assertTrue($result['visible'][$this->placements['nested-material']]);
    }

    /** Общий материал сохраняется, а недоступные ветви закрываются вместе с речью. */
    private function assert_closed(array $result, string $state): void {
        $scope = $result['scopes'][$this->nodes['choice']];
        $this->assertSame($state, $scope['state']);
        $this->assertSame([], $scope['assignments']);
        $this->assertSame([], $scope['branches']);
        $this->assertTrue($result['visible'][$this->placements['common']]);
        $this->assertTrue($result['visible'][$this->placements['nested-material']]);
        foreach (['left', 'right', 'left-speaking', 'right-speaking'] as $private) {
            $this->assertArrayNotHasKey($this->placements[$private], $result['visible']);
        }
    }

    /** Применяет штатное изменение цели и возвращает назначения по идентификаторам групп. */
    private function configure(string $source, string $mode, array $groupids = [], string $operation = 'replace'): array {
        global $USER;
        $userid = (int) $USER->id;
        $this->setUser($this->teacherid);
        try {
            $command = $this->assignment_command($this->nodes[$source], $mode, $groupids, operation: $operation, waitconfirmed: true);
            $result = $this->apply_assignment($command);
            $this->assertSame('saved', $result['status']);
            return array_column($result['bindings'], 'assignmentid', 'groupid');
        } finally {
            $this->setUser($userid);
        }
    }

    /** Вложенная речь получает область ветви, а потомки Answers не создают области назначений. */
    public function test_native_scopes_exclude_private_answer_descendants(): void {
        $this->create_activity();
        $this->configure('group-speaking', 'pair');
        $scopes = $this->resolve()['scopes'];
        $this->assertSame('free', $scopes[$this->nodes['choice']]['state']);
        $this->assertSame('waiting', $scopes[$this->nodes['group-speaking']]['state']);
        $this->assertSame('free', $scopes[$this->nodes['personal-speaking']]['state']);
        $this->assertSame([$this->nodes['nested-left'], $this->nodes['nested-right']], $scopes[$this->nodes['nested']]['branches']);

        $private = array_intersect_key($this->nodes, array_flip(['private-choice', 'private-speaking', 'private-standalone']));
        foreach ([$this->nodes['left-speaking'], ...array_values($private)] as $nodeid) {
            $this->assertArrayNotHasKey($nodeid, $scopes);
        }
        $resolved = assignment_context::resolve($this->assignment_cm(), $this->publication(), $this->actor, array_values($private));
        $this->assertSame(array_fill_keys(array_values($private), 'denied'), array_map(
            static fn(array $scope): string => $scope['state'],
            $resolved,
        ));
    }

    /** Неподходящая численность закрывает только настроенную цель. */
    #[TestWith([1])]
    #[TestWith([3])]
    public function test_wrong_pair_size_closes_only_its_scope(int $count): void {
        $this->create_activity();
        $groupid = $this->grouped(array_slice([$this->actor, $this->partner, $this->third], 0, $count));
        $this->assertSame([], $this->configure('choice', 'pair', [$groupid]));
        $this->assert_closed($this->resolve(), 'waiting');
    }

    /** Участие в подходящей паре другого курса не открывает ветвь этого урока. */
    public function test_foreign_course_group_does_not_open_a_native_scope(): void {
        $this->create_activity();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $foreign = (int) $generator->create_course()->id;
        $groupid = (int) $generator->create_group(['courseid' => $foreign])->id;
        foreach ([$this->actor, $this->partner] as $userid) {
            $this->assertTrue($generator->enrol_user($userid, $foreign, 'student'));
            $this->assertTrue(groups_add_member($groupid, $userid));
        }
        $this->assertSame([], $this->configure('choice', 'pair', [$groupid]));
        $this->setUser($this->actor);
        $this->assert_closed($this->resolve(), 'waiting');
    }

    /** Сравнивает типы и состав полей независимо от порядка ключей объекта. */
    private function assert_dto(array $expected, array $actual): void {
        ksort($expected);
        ksort($actual);
        $this->assertSame(array_keys($expected), array_keys($actual));
        foreach ($expected as $key => $value) {
            if (is_array($value)) {
                $this->assertIsArray($actual[$key]);
                $this->assert_dto($value, $actual[$key]);
            } else {
                $this->assertSame($value, $actual[$key], (string) $key);
            }
        }
    }

    /** Выборка сохраняет текущие роли, стабильные ID и независимые ветви двух Moodle-составов. */
    public function test_refresh_role_membership_and_independent_branches(): void {
        $this->create_activity();
        $secondgroup = $this->grouped([$this->actor, $this->third]);
        $ids = $this->configure('choice', 'pair', [$this->groupid, $secondgroup]);
        $this->use_distinct_branches($ids[$this->groupid], $ids[$secondgroup]);
        $target = $this->nodes['choice'];
        $scope = $this->resolve()['scopes'][$target];
        $this->assertSame([$this->nodes['left'], $this->nodes['right']], $scope['branches']);
        $this->assertSame(array_values($ids), array_column($scope['assignments'], 'assignmentid'));
        [$first, $second] = $scope['assignments'];
        $this->assertNotSame($first['roleindex'], $second['roleindex']);
        $this->assertNotSame($first['branchnodeid'], $second['branchnodeid']);

        $this->configure('choice', 'pair', [$secondgroup], operation: 'remove');
        $updated = $this->resolve();
        $this->assertSame([$first['branchnodeid']], $updated['scopes'][$target]['branches']);
        $this->assert_dto([$first], $updated['scopes'][$target]['assignments']);
        $hidden = array_search($second['branchnodeid'], $this->nodes, true);
        $this->assertArrayNotHasKey($this->placements[$hidden], $updated['visible']);

        $this->assertTrue(groups_remove_member($this->groupid, $this->partner));
        $this->assert_closed($this->resolve(), 'waiting');
    }

    /** Фиксирует допустимый результат случайного распределения с разными ролями участника. */
    private function use_distinct_branches(int $first, int $second): void {
        global $DB;
        $role = $DB->get_field('smoothlingua_grprole', 'roleindex', ['assignmentid' => $first, 'userid' => $this->actor], MUST_EXIST);
        $roles = $DB->get_records('smoothlingua_grprole', ['assignmentid' => $second], 'roleindex ASC');
        $users = array_column($roles, 'userid', 'roleindex');
        if ((int) $users[$role] !== $this->actor) {
            return;
        }
        $DB->delete_records('smoothlingua_grprole', ['assignmentid' => $second]);
        foreach ($roles as $row) {
            unset($row->id);
            $row->userid = $users[3 - (int) $row->roleindex];
            $DB->insert_record('smoothlingua_grprole', $row);
        }
    }

    /** Разрешение Moodle видеть все группы не удостоверяет личное членство. */
    public function test_accessallgroups_does_not_replace_current_users_group_membership(): void {
        global $DB;
        $this->create_activity();
        $context = \context_module::instance($this->cmid);
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_ALLOW, $studentrole, $context->id, true);
        $outsiders = $this->grouped([$this->partner, $this->third]);
        $this->configure('choice', 'pair', [$outsiders]);
        $cm = $this->assignment_cm();
        $this->assertTrue(has_capability('moodle/site:accessallgroups', $context));
        $this->assertArrayHasKey($outsiders, groups_get_activity_allowed_groups($cm, $this->actor));
        $this->assertFalse(groups_is_member($outsiders, $this->actor));
        $this->assert_closed($this->resolve(), 'waiting');
    }

    /** Распад групповой речи закрывает её, сохраняя отдельный личный режим. */
    public function test_group_and_personal_assignments_have_different_membership_rules(): void {
        $this->create_activity();
        $this->assertTrue(groups_add_member($this->groupid, $this->third));
        $bound = $this->configure('group-speaking', 'group', [$this->groupid]);
        $shared = $this->nodes['group-speaking'];
        $personal = $this->nodes['personal-speaking'];
        $scopes = $this->resolve()['scopes'];
        $this->assertSame('assigned', $scopes[$shared]['state']);
        [$group] = $scopes[$shared]['assignments'];
        $this->assertSame($bound[$this->groupid], $group['assignmentid']);
        $this->assertSame('group', $group['mode']);
        $this->assertEqualsCanonicalizing([$this->actor, $this->partner, $this->third], array_column($group['members'], 'userid'));
        $this->assertSame('free', $scopes[$personal]['state']);
        $this->assertSame([], $scopes[$personal]['assignments']);

        $this->assertTrue(groups_remove_member($this->groupid, $this->partner));
        $this->assertTrue(groups_remove_member($this->groupid, $this->third));
        $scopes = $this->resolve()['scopes'];
        $this->assertSame('waiting', $scopes[$shared]['state']);
        $this->assertSame([], $scopes[$shared]['assignments']);
        $this->assertSame('free', $scopes[$personal]['state']);
        $this->assertSame([], $scopes[$personal]['assignments']);
    }

    /** Смена эффективной роли преподавателя закрывает служебный просмотр. */
    public function test_staff_preview_and_switched_role_use_effective_capability(): void {
        global $DB;
        $this->create_activity();
        $this->configure('choice', 'pair', [$this->groupid]);
        $this->setUser($this->teacherid);
        $context = \context_module::instance($this->cmid);
        $this->assertTrue(has_capability('mod/smoothlingua:viewallvariants', $context));
        $preview = $this->resolve();
        $this->assertSame('preview', $preview['scopes'][$this->nodes['choice']]['state']);
        $this->assertSame([], $preview['scopes'][$this->nodes['choice']]['assignments']);
        $this->assertTrue($preview['visible'][$this->placements['left-speaking']]);
        $this->assertTrue($preview['visible'][$this->placements['right-speaking']]);
        $coursecontext = \context_course::instance($this->courseid);
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        role_switch($studentrole, $coursecontext);
        try {
            $this->assertTrue(has_capability('mod/smoothlingua:view', $context));
            $this->assertFalse(has_capability('mod/smoothlingua:viewallvariants', $context));
            $this->assert_closed($this->resolve(), 'waiting');
        } finally {
            role_switch(0, $coursecontext);
        }
        $this->assertSame($preview, $this->resolve());
    }

    /** Маршрут принятого внутреннего стыка содержит авторскую ветвь и полный путь вложенной речи. */
    private function route(array $assignments): array {
        $right = $assignments[0]['branchnodeid'] === $this->nodes['right'];
        $source = $right ? 'right-speaking' : 'left-speaking';
        $scope = $this->nodes['choice'];
        $branch = $this->nodes[$right ? 'right' : 'left'];
        return [
            'nodeid' => $this->nodes[$source], 'sourceid' => $source, 'scopeid' => $scope, 'branchid' => $branch,
            'ownerpath' => $right ? [$scope, $branch] : [$scope, $branch, $this->nodes['left-step']],
            'mode' => 'pair', 'assignments' => $assignments,
        ];
    }

    /** Эталон полного ключа соответствует исходной ветви и номеру прохода. */
    private function key(int $assignmentid = 101, int $passno = 1, string $branch = 'left'): array {
        $scope = $this->nodes['choice'];
        $branchid = $this->nodes[$branch];
        return [
            'courseid' => $this->courseid, 'cmid' => $this->cmid, 'lessonid' => $this->lessonid,
            'nodeid' => $this->nodes[$branch . '-speaking'], 'userid' => $this->actor,
            'targetnodeid' => $scope, 'branchnodeid' => $branchid,
            'ownerpath' => $branch === 'left' ? [$scope, $branchid, $this->nodes['left-step']] : [$scope, $branchid],
            'assignmentid' => $assignmentid, 'passno' => $passno,
        ];
    }

    /** Одна выдача страницы или закрытого материала для действующего ученика. */
    private function speaking(array $tasks, string $purpose): array {
        $cm = get_fast_modinfo($this->courseid)->get_cm($this->cmid);
        return assignments::speaking($cm, $this->publication(), $this->actor, $tasks, $purpose);
    }

    /** Точный набор собственных сдач является единственным основанием для Answers. */
    public function test_answers_requires_every_current_personal_key_without_links_or_meeting_reads(): void {
        $this->create_activity();
        $this->bind_speaking();
        $second = $this->pair(102, partner: ['userid' => $this->third, 'nickname' => 'C']);
        $tasks = [$this->route([$this->pair(), $second])];
        $keya = $this->key();
        $keyb = $this->key(102);
        $present = $keya + ['submitted' => true, 'url' => null];
        $pending = $keyb + ['submitted' => false, 'url' => null];
        $foreign = array_replace($keyb, ['userid' => $this->third]) + ['submitted' => true, 'url' => null];
        assignments_test_feed::$replies['speaking'] = [$present, $pending, $foreign];
        $partial = $this->speaking($tasks, 'answers')[$tasks[0]['nodeid']];
        $this->assertFalse($partial['completed']);
        $this->assertSame([], $partial['rows']);
        $this->assert_dto([$keya], $partial['accepted']);
        assignments_test_feed::$replies['speaking'][1]['submitted'] = true;
        $complete = $this->speaking($tasks, 'answers')[$tasks[0]['nodeid']];
        $this->assertTrue($complete['completed']);
        $this->assert_dto([$keya, $keyb], $complete['accepted']);
        $this->assertSame([], $complete['rows']);
        $this->assertArrayNotHasKey('meeting', assignments_test_feed::$calls);
        foreach (assignments_test_feed::$calls['speaking'] as [$context, $received, $purpose]) {
            $this->assertSame('answers', $purpose);
            $this->assert_dto($this->context($this->actor), $context);
            $this->assert_dto($tasks, $received);
        }
    }

    /** Изменение ровно одной координаты исключает факт и обе цели из текущей строки. */
    public static function foreign_speaking_keys(): array {
        $cases = [];
        foreach (['courseid', 'cmid', 'lessonid', 'nodeid', 'userid', 'targetnodeid',
                'branchnodeid', 'ownerpath', 'assignmentid', 'passno'] as $field) {
            $cases[$field] = [$field];
        }
        return $cases;
    }

    /** Ни одна часть ключа, включая полный упорядоченный путь, не является факультативной. */
    #[DataProvider('foreign_speaking_keys')]
    public function test_foreign_speaking_key_grants_no_proof_or_target(string $field): void {
        $this->create_activity();
        $this->bind_speaking();
        $foreign = $this->key();
        $foreign[$field] = match ($field) {
            'ownerpath' => array_reverse($foreign['ownerpath']),
            'userid' => $this->partner,
            default => $foreign[$field] + 1,
        };
        assignments_test_feed::$replies['speaking'] = [$foreign + [
            'submitted' => true, 'url' => new \moodle_url('/mod/page/view.php', ['id' => 9]),
        ]];
        assignments_test_feed::$replies['meeting'] = [$foreign + ['url' => new \moodle_url('/mod/book/view.php', ['id' => 8])]];
        $tasks = [$this->route([$this->pair()])];
        $result = $this->speaking($tasks, 'page')[$tasks[0]['nodeid']];
        $this->assertFalse($result['completed']);
        $this->assertSame([], $result['accepted']);
        $this->assertCount(1, $result['rows']);
        $this->assertNull($result['rows'][0]['submitted']);
        $this->assertSame([], $result['rows'][0]['links']);
    }

    /** Отсутствие результата, снятая выдача и неподтверждённое значение не открывают ключ. */
    public function test_reassignment_and_non_boolean_facts_do_not_inherit_submission(): void {
        $this->create_activity();
        $this->bind_speaking();
        $tasks = [$this->route([$this->pair(103, passno: 2)])];
        $oldassignment = $this->key() + ['submitted' => true, 'url' => null];
        $oldpass = $this->key(103) + ['submitted' => true, 'url' => null];
        $current = $this->key(103, passno: 2);
        foreach ([null, false, 1, '1'] as $value) {
            assignments_test_feed::$replies['speaking'] = [
                $oldassignment, $oldpass, $current + ['submitted' => $value, 'url' => null],
            ];
            $answers = $this->speaking($tasks, 'answers')[$tasks[0]['nodeid']];
            $this->assertFalse($answers['completed']);
            $this->assertSame([], $answers['accepted']);
            $this->assertSame([], $answers['rows']);
        }
        unset_config('speakingprovider', 'mod_smoothlingua');
        $unknown = $this->speaking($tasks, 'answers')[$tasks[0]['nodeid']];
        $this->assertFalse($unknown['completed']);
        $this->assertSame([], $unknown['accepted']);
        $this->assertSame([], $unknown['rows']);
        $this->assertArrayNotHasKey('meeting', assignments_test_feed::$calls);
    }

    /** Допускаются только предоставленные одним текущим владельцем типизированные цели. */
    public function test_page_keeps_chat_meeting_and_personal_proof_independent(): void {
        $this->create_activity();
        $this->bind_speaking();
        $tasks = [$this->route([$this->pair()])];
        $chat = new \moodle_url('/mod/page/view.php', ['id' => 9]);
        $meeting = new \moodle_url('/mod/book/view.php', ['id' => 8]);
        $spoken = $this->key() + ['submitted' => true, 'url' => $chat];
        $scheduled = $this->key() + ['url' => $meeting];
        assignments_test_feed::$replies = ['speaking' => [$spoken], 'meeting' => [$scheduled]];
        $page = $this->speaking($tasks, 'page')[$tasks[0]['nodeid']];
        $this->assertTrue($page['completed']);
        $this->assert_dto([$this->key()], $page['accepted']);
        $this->assertCount(1, $page['rows']);
        $row = $page['rows'][0];
        $fields = array_keys($row);
        sort($fields);
        $this->assertSame(['label', 'links', 'role', 'submitted'], $fields);
        $this->assertSame('ready', $page['state']);
        $this->assertSame('1', $row['role']);
        $this->assertStringContainsString('B', $row['label']);
        $this->assertTrue($row['submitted']);
        $this->assert_links(['chat' => $chat, 'meeting' => $meeting], $row);
        foreach (['speaking', 'meeting'] as $kind) {
            $this->assertCount(1, assignments_test_feed::$calls[$kind]);
            [$context, $received, $purpose] = assignments_test_feed::$calls[$kind][0];
            $this->assert_dto($this->context($this->actor), $context);
            $this->assert_dto($tasks, $received);
            $this->assertSame($kind === 'speaking' ? 'page' : null, $purpose);
        }

        assignments_test_feed::$replies['meeting'] = new \RuntimeException();
        $withoutmeeting = $this->speaking($tasks, 'page')[$tasks[0]['nodeid']];
        $this->assertTrue($withoutmeeting['completed']);
        $this->assertTrue($withoutmeeting['rows'][0]['submitted']);
        $this->assert_links(['chat' => $chat], $withoutmeeting['rows'][0]);
        assignments_test_feed::$replies = ['speaking' => new \RuntimeException(), 'meeting' => [$scheduled]];
        $withoutspeaking = $this->speaking($tasks, 'page')[$tasks[0]['nodeid']];
        $this->assertFalse($withoutspeaking['completed']);
        $this->assertSame([], $withoutspeaking['accepted']);
        $this->assertNull($withoutspeaking['rows'][0]['submitted']);
        $this->assert_links(['meeting' => $meeting], $withoutspeaking['rows'][0]);
    }

    /** Сравнивает действительно предоставленные URL и исключает повтор одного вида ссылки. */
    private function assert_links(array $expected, array $row): void {
        $this->assertCount(count($expected), $row['links']);
        foreach ($row['links'] as $link) {
            $this->assertArrayHasKey($link['kind'], $expected);
            $this->assertInstanceOf(\moodle_url::class, $link['url']);
            $this->assertSame($expected[$link['kind']]->out(false), $link['url']->out(false));
            unset($expected[$link['kind']]);
        }
        $this->assertSame([], $expected);
    }

    /** Независимые строки сохраняют свои роли, цели и различие между ожиданием и неизвестностью. */
    public function test_two_pairs_match_rows_by_key_when_responses_arrive_out_of_order(): void {
        $this->create_activity();
        $this->bind_speaking();
        $second = $this->pair(102, roleindex: 2, partner: ['userid' => $this->third, 'nickname' => 'C']);
        $tasks = [$this->route([$this->pair(), $second])];
        $chat = new \moodle_url('/mod/page/view.php', ['id' => 12]);
        $meeting = new \moodle_url('/mod/book/view.php', ['id' => 18]);
        assignments_test_feed::$replies['speaking'] = [
            $this->key(102) + ['submitted' => null, 'url' => $chat],
            $this->key() + ['submitted' => false, 'url' => null],
        ];
        assignments_test_feed::$replies['meeting'] = [$this->key() + ['url' => $meeting]];
        $page = $this->speaking($tasks, 'page')[$tasks[0]['nodeid']];
        $this->assertFalse($page['completed']);
        $this->assertSame([], $page['accepted']);
        $this->assertCount(2, $page['rows']);
        [$firstrow, $secondrow] = $page['rows'];
        $this->assertSame('1', $firstrow['role']);
        $this->assertStringContainsString('B', $firstrow['label']);
        $this->assertFalse($firstrow['submitted']);
        $this->assert_links(['meeting' => $meeting], $firstrow);
        $this->assertSame('2', $secondrow['role']);
        $this->assertStringContainsString('C', $secondrow['label']);
        $this->assertNull($secondrow['submitted']);
        $this->assert_links(['chat' => $chat], $secondrow);
    }

    /** Параметр с личным ответом исключает только передавшую его ссылку. */
    #[TestWith(['chat'])]
    #[TestWith(['meeting'])]
    public function test_private_query_omits_only_its_provider_link(string $privatekind): void {
        $this->create_activity();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $page = $generator->create_module('page', ['course' => $this->courseid]);
        $book = $generator->create_module('book', ['course' => $this->courseid]);
        $this->setUser($this->actor);
        $bindings = $this->configure('choice', 'pair', [$this->groupid]);
        $this->bind_speaking();
        $scope = $this->resolve()['scopes'][$this->nodes['choice']];
        $this->assertSame('assigned', $scope['state']);
        $tasks = [$this->route($scope['assignments'])];
        $links = [
            'chat' => new \moodle_url('/mod/page/view.php', ['id' => $page->cmid]),
            'meeting' => new \moodle_url('/mod/book/view.php', ['id' => $book->cmid]),
        ];
        $links[$privatekind]->param('answer', 'sampleWord');
        $branch = $tasks[0]['branchid'] === $this->nodes['left'] ? 'left' : 'right';
        $key = $this->key($bindings[$this->groupid], branch: $branch);
        assignments_test_feed::$replies['speaking'] = [$key + ['submitted' => true, 'url' => $links['chat']]];
        assignments_test_feed::$replies['meeting'] = [$key + ['url' => $links['meeting']]];

        $result = $this->speaking($tasks, 'page')[$tasks[0]['nodeid']];
        $this->assertTrue($result['completed']);
        $this->assert_dto([$key], $result['accepted']);
        $this->assertCount(1, $result['rows']);
        $this->assertTrue($result['rows'][0]['submitted']);
        unset($links[$privatekind]);
        $this->assert_links($links, $result['rows'][0]);
    }

    /** Неверная цель не отменяет достоверную сдачу и не заменяется придуманной ссылкой. */
    public function test_invalid_and_ambiguous_targets_are_omitted(): void {
        $this->create_activity();
        $this->bind_speaking();
        $tasks = [$this->route([$this->pair()])];
        $chat = new \moodle_url('/mod/page/view.php', ['id' => 9]);
        $meeting = new \moodle_url('/mod/book/view.php', ['id' => 8]);
        $proof = $this->key() + ['submitted' => true, 'url' => $chat];
        $target = $this->key() + ['url' => $meeting];
        $other = new \moodle_url('/course/view.php', ['id' => $this->courseid]);
        foreach ([$meeting, $other, new \moodle_url('https://outside.invalid/view.php'), $chat->out(false), null] as $bad) {
            assignments_test_feed::$replies = ['speaking' => [array_replace($proof, ['url' => $bad])], 'meeting' => [$target]];
            $page = $this->speaking($tasks, 'page')[$tasks[0]['nodeid']];
            $this->assertTrue($page['completed']);
            $this->assertTrue($page['rows'][0]['submitted']);
            $this->assert_links(['meeting' => $meeting], $page['rows'][0]);
        }
        foreach ([[], [array_replace($target, ['url' => $chat])], [$target, $target]] as $badtargets) {
            assignments_test_feed::$replies = ['speaking' => [$proof], 'meeting' => $badtargets];
            $page = $this->speaking($tasks, 'page')[$tasks[0]['nodeid']];
            $this->assertTrue($page['completed']);
            $this->assert_links(['chat' => $chat], $page['rows'][0]);
        }
        assignments_test_feed::$replies = ['speaking' => [$proof, $proof], 'meeting' => [$target]];
        $ambiguous = $this->speaking($tasks, 'page')[$tasks[0]['nodeid']];
        $this->assertFalse($ambiguous['completed']);
        $this->assertSame([], $ambiguous['accepted']);
        $this->assertNull($ambiguous['rows'][0]['submitted']);
        $this->assert_links(['meeting' => $meeting], $ambiguous['rows'][0]);
    }

    /** У отдельной индивидуальной задачи нет группы и направления на встречу. */
    public function test_free_individual_has_own_key_without_a_meeting(): void {
        $this->create_activity();
        $this->bind_speaking();
        $nodeid = $this->nodes['personal-speaking'];
        $route = [
            'nodeid' => $nodeid, 'sourceid' => 'personal-speaking', 'scopeid' => $nodeid, 'branchid' => null,
            'ownerpath' => [], 'mode' => 'individual', 'assignments' => [null],
        ];
        $legacy = [
            'courseid' => $this->courseid, 'cmid' => $this->cmid, 'lessonid' => $this->lessonid,
            'nodeid' => $nodeid, 'userid' => $this->actor, 'assignmentid' => null,
            'sourceid' => 'personal-speaking', 'scopeid' => $nodeid, 'branchid' => null, 'ownerpath' => [],
        ];
        $chat = new \moodle_url('/mod/page/view.php', ['id' => 9]);
        $reply = $legacy + ['submitted' => true, 'url' => $chat];
        assignments_test_feed::$replies['speaking'] = [array_replace($reply, ['sourceid' => 'foreign-speaking'])];
        $foreign = $this->speaking([$route], 'page')[$nodeid];
        $this->assertFalse($foreign['completed']);
        $this->assertSame([], $foreign['accepted']);
        $this->assertNull($foreign['rows'][0]['submitted']);
        $this->assertSame([], $foreign['rows'][0]['links']);

        $key = array_diff_key($legacy, array_flip(['sourceid', 'scopeid', 'branchid'])) + [
            'targetnodeid' => $nodeid, 'branchnodeid' => null, 'passno' => null,
        ];
        assignments_test_feed::$replies['speaking'] = [$reply];
        $page = $this->speaking([$route], 'page')[$nodeid];
        $this->assertTrue($page['completed']);
        $this->assert_dto([$key], $page['accepted']);
        $this->assertCount(1, $page['rows']);
        $this->assertNull($page['rows'][0]['role']);
        $this->assert_links(['chat' => $chat], $page['rows'][0]);
        $answers = $this->speaking([$route], 'answers')[$nodeid];
        $this->assertTrue($answers['completed']);
        $this->assert_dto([$key], $answers['accepted']);
        $this->assertSame([], $answers['rows']);
        $this->assertArrayNotHasKey('meeting', assignments_test_feed::$calls);
    }
}

/**
 * Управляемые ответы поставщиков речевого статуса и встреч на синхронные запросы.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class assignments_test_feed {
    /** @var array<string,array|\RuntimeException> Ответы сценария по порту. */
    public static array $replies = [];
    /** @var array<string,list<array>> Фактически полученные параметры по порту. */
    public static array $calls = [];

    /** Регистрирует действительный вызов до возврата данных или отказа поставщика. */
    public static function read(string $kind, array $context, array $batch, ?string $purpose = null): array {
        self::$calls[$kind][] = [$context, $batch, $purpose];
        $reply = self::$replies[$kind] ?? [];
        if ($reply instanceof \RuntimeException) {
            throw $reply;
        }
        return $reply;
    }
}
