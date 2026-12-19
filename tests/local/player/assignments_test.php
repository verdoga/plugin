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

use mod_smoothlingua\integration\speaking_provider;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\assignment\context as assignment_context;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\meeting\access as meeting_access;
use mod_smoothlingua\local\speaking\conversation;
use mod_smoothlingua\local\speaking\submission as speaking_submission;
use mod_smoothlingua\output\lesson;
use moodle_url;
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

    /** Проверяет сигнатуру существующего порта чтения речевого статуса. */
    public function test_f11_speaking_port_contract(): void {
        $this->assert_port(speaking_provider::class, 'status', ['context' => 'array', 'tasks' => 'array', 'purpose' => 'string']);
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

    /** Нормализация выполняется заново с modinfo для текущего пользователя. */
    private function resolve(): array {
        global $USER;
        $cm = get_fast_modinfo($this->courseid)->get_cm($this->cmid);
        return assignments::resolve($cm, \context_module::instance($this->cmid), $this->publication(), (int) $USER->id);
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

    /** Строит маршрут самостоятельной ноды по действующим назначениям Moodle. */
    private function standalone_route(string $source): array {
        $nodeid = $this->nodes[$source];
        $scope = $this->resolve()['scopes'][$nodeid];
        $roles = $scope['state'] === 'free' ? [null] : $scope['assignments'];
        return [
            'nodeid' => $nodeid, 'sourceid' => $source, 'scopeid' => $nodeid, 'branchid' => null,
            'ownerpath' => [], 'mode' => $roles[0]['mode'] ?? 'individual', 'assignments' => $roles,
        ];
    }

    /** Вычисляет независимый ожидаемый ключ из координат известной ноды и её роли. */
    private function key(array $route, ?array $role): array {
        return [
            'courseid' => $this->courseid, 'cmid' => $this->cmid, 'lessonid' => $this->lessonid,
            'nodeid' => $route['nodeid'], 'userid' => $this->actor, 'targetnodeid' => $route['scopeid'],
            'branchnodeid' => $route['branchid'], 'ownerpath' => $route['ownerpath'],
            'assignmentid' => $role['assignmentid'] ?? null, 'passno' => $role['passno'] ?? null,
        ];
    }

    /** Читает обычную проекцию речевого задания по его публичному контракту. */
    private function speaking(array $route, string $purpose): array {
        return assignments::speaking($this->assignment_cm(), $this->publication(), $this->actor, [$route], $purpose)[$route['nodeid']];
    }

    /** Сохраняет собственную реплику и сдаёт её через обычные операции чата. */
    private function submit_text(array $key): int {
        $sent = conversation::act($this->assignment_cm(), $key['nodeid'], $key['userid'], $key['assignmentid'], null, [
            'action' => 'send', 'operation' => str_repeat('1', 32), 'passno' => $key['passno'],
            'text' => 'A personal text proof.', 'voice' => null,
        ]);
        $this->assertSame('applied', $sent['status']);
        $chatid = (int) $sent['scope']['chat']->id;
        $done = conversation::act($this->assignment_cm(), $key['nodeid'], $key['userid'], $key['assignmentid'], $chatid, [
            'action' => 'done', 'operation' => str_repeat('2', 32), 'passno' => $key['passno'], 'workid' => 0,
        ]);
        $this->assertSame('applied', $done['status']);
        return $chatid;
    }

    /** Собирает точный ожидаемый адрес текущей строки, включая устойчивый ID после отправки. */
    private function chat_url(array $key, ?int $chatid = null): moodle_url {
        $params = ['cmid' => $key['cmid'], 'nodeid' => $key['nodeid']];
        if ($key['assignmentid'] !== null) {
            $params['assignmentid'] = $key['assignmentid'];
        }
        if ($chatid !== null) {
            $params['chatid'] = $chatid;
        }
        return new moodle_url('/mod/smoothlingua/speaking.php', $params);
    }

    /** Ответы открываются после всех текущих личных сдач без ссылок действий. */
    public function test_answers_requires_every_current_personal_key_without_action_links(): void {
        $this->create_activity();
        $second = $this->grouped([$this->actor, $this->third]);
        $this->configure('group-speaking', 'pair', [$this->groupid, $second]);
        $route = $this->standalone_route('group-speaking');
        [$keya, $keyb] = array_map(fn(array $role): array => $this->key($route, $role), $route['assignments']);
        $this->submit_text($keya);

        $partial = $this->speaking($route, 'answers');
        $this->assertFalse($partial['completed']);
        $this->assertSame([], $partial['rows']);
        $this->assert_dto([$keya], $partial['accepted']);

        $this->submit_text($keyb);
        $complete = $this->speaking($route, 'answers');
        $this->assertTrue($complete['completed']);
        $this->assert_dto([$keya, $keyb], $complete['accepted']);
        $this->assertSame([], $complete['rows']);
    }

    /** @return array<string,array{string}> Координаты действующей строки назначения. */
    public static function foreign_speaking_keys(): array {
        $cases = [];
        foreach (['courseid', 'cmid', 'lessonid', 'nodeid', 'userid', 'targetnodeid',
                'branchnodeid', 'ownerpath', 'assignmentid', 'passno'] as $field) {
            $cases[$field] = [$field];
        }
        return $cases;
    }

    /** Чужой ключ не переносит личное подтверждение сдачи и не меняет доступный чат. */
    #[DataProvider('foreign_speaking_keys')]
    public function test_foreign_speaking_key_grants_no_proof(string $field): void {
        global $DB;
        $this->create_activity();
        $this->configure('group-speaking', 'pair', [$this->groupid]);
        $route = $this->standalone_route('group-speaking');
        $key = $this->key($route, $route['assignments'][0]);
        $chat = $this->chat_url($key, $this->submit_text($key));
        $foreign = array_replace($key, [$field => match ($field) {
            'ownerpath' => [$this->nodes['choice'], $this->nodes['left']],
            'branchnodeid' => $this->nodes['left'],
            'userid' => $this->partner,
            default => $key[$field] + 1,
        }]);
        $attemptid = (int) $DB->get_field('smoothlingua_attempt', 'id', [
            'nodeid' => $key['nodeid'], 'userid' => $key['userid'],
        ], MUST_EXIST);
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 120, ['id' => $attemptid]);
        $accepted = array_values(speaking_submission::read_accepted([$key]));
        $this->assert_dto([$key + [
            'submitted' => true, 'attemptid' => $attemptid, 'firstsubmitted' => 120, 'lastsubmitted' => 120,
        ]], $accepted);
        // Связь с деревом сверяет плеер, а хранилище проверяет форму доверенного пути.
        $invalidproof = $field === 'ownerpath' ? array_replace($key, ['ownerpath' => ['nodeid' => $this->nodes['choice']]]) : $foreign;
        $this->assertNotContains(true, array_column(speaking_submission::read_accepted([$invalidproof]), 'submitted'));

        $page = $this->speaking($route, 'page');
        $this->assertTrue($page['completed']);
        $this->assert_dto([$key], $page['accepted']);
        $this->assert_links(['chat' => $chat], $page['rows'][0]);
    }

    /** Закрытие и новое назначение той же группе не наследует время сдачи предыдущего поколения. */
    public function test_new_assignment_generation_does_not_inherit_speaking_dates(): void {
        global $DB;
        $this->create_activity();
        $source = 'group-speaking';
        $this->configure($source, 'pair', [$this->groupid]);
        $route = $this->standalone_route($source);
        $old = $this->key($route, $route['assignments'][0]);
        $this->submit_text($old);
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 10, [
            'nodeid' => $old['nodeid'], 'userid' => $old['userid'],
        ]);

        $this->configure($source, 'pair', [$this->groupid], 'remove');
        $this->configure($source, 'pair', [$this->groupid]);
        $route = $this->standalone_route($source);
        $fresh = $this->key($route, $route['assignments'][0]);
        self::assertNotSame($old['assignmentid'], $fresh['assignmentid']);
        $empty = array_values(speaking_submission::read_accepted([$fresh]));
        self::assertCount(1, $empty);
        self::assertSame([false, null, null, null], [
            $empty[0]['submitted'], $empty[0]['attemptid'], $empty[0]['firstsubmitted'], $empty[0]['lastsubmitted'],
        ]);

        $this->submit_text($fresh);
        $id = (int) $DB->get_field('smoothlingua_grpwork', 'attemptid', ['assignmentid' => $fresh['assignmentid']], MUST_EXIST);
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', 200, ['id' => $id]);
        $proof = array_values(speaking_submission::read_accepted([$fresh]));
        self::assertCount(1, $proof);
        self::assertSame([true, $id, 200, 200], [
            $proof[0]['submitted'], $proof[0]['attemptid'], $proof[0]['firstsubmitted'], $proof[0]['lastsubmitted'],
        ]);
    }

    /** Чат, подтверждение сдачи и планирование встречи остаются независимыми. */
    public function test_page_keeps_chat_meeting_and_personal_proof_independent(): void {
        $this->create_activity();
        $this->configure('group-speaking', 'pair', [$this->groupid]);
        $route = $this->standalone_route('group-speaking');
        $role = $route['assignments'][0];
        $key = $this->key($route, $role);

        $empty = $this->speaking($route, 'page');
        $this->assertFalse($empty['completed']);
        $this->assertFalse($empty['rows'][0]['submitted']);
        $this->assert_links(['chat' => $this->chat_url($key)], $empty['rows'][0]);
        $this->assert_planner_link($key['nodeid'], $key['assignmentid']);

        $chat = $this->chat_url($key, $this->submit_text($key));
        $page = $this->speaking($route, 'page');
        $this->assertTrue($page['completed']);
        $this->assert_dto([$key], $page['accepted']);
        $this->assertCount(1, $page['rows']);
        $row = $page['rows'][0];
        $this->assertSame((string) $role['roleindex'], $row['role']);
        $this->assertTrue($row['submitted']);
        $this->assert_links(['chat' => $chat], $row);
        $this->assert_planner_link($key['nodeid'], $key['assignmentid']);
    }

    /** Сравнивает URL и исключает повтор одного вида ссылки. */
    private function assert_links(array $expected, array $row): void {
        $this->assertCount(count($expected), $row['links']);
        foreach ($row['links'] as $link) {
            $this->assertArrayHasKey($link['kind'], $expected);
            $this->assertInstanceOf(moodle_url::class, $link['url']);
            $this->assertTrue($expected[$link['kind']]->compare($link['url'], URL_MATCH_EXACT), $link['url']->out(false));
            unset($expected[$link['kind']]);
        }
        $this->assertSame([], $expected);
    }

    /** Нативная страница показывает обе самостоятельные пары и сохраняет связь с выбранной перепиской. */
    public function test_two_pairs_match_rows_by_real_assignment(): void {
        $this->create_activity();
        $second = $this->grouped([$this->actor, $this->third]);
        $bindings = $this->configure('group-speaking', 'pair', [$this->groupid, $second]);
        $route = $this->standalone_route('group-speaking');
        [$keya, $keyb] = array_map(fn(array $role): array => $this->key($route, $role), $route['assignments']);
        $this->assertEqualsCanonicalizing(array_values($bindings), [$keya['assignmentid'], $keyb['assignmentid']]);
        $chatb = $this->chat_url($keyb, $this->submit_text($keyb));

        $cm = $this->assignment_cm();
        $snapshot = snapshot::read($cm, $cm->context, $this->actor);
        $page = $snapshot->page('Page');
        $speaking = array_column($page['nodes'], null, 'nodeid')[$route['nodeid']];
        $this->assertCount(2, $speaking['speakingrows']);
        [$first, $second] = $speaking['speakingrows'];
        $this->assertFalse($first['submitted']);
        $this->assertTrue($second['submitted']);
        $this->assert_links(['chat' => $this->chat_url($keya)], $first);
        $this->assert_links(['chat' => $chatb], $second);
        $this->assert_planner_link($route['nodeid'], null);
    }

    /** Одна карточка блока планирует совместную встречу по самому блоку и точному назначению. */
    public function test_joint_variants_card_has_a_native_planner_link(): void {
        $this->create_activity();
        $bindings = $this->configure('choice', 'pair', [$this->groupid]);
        $this->assert_planner_link($this->nodes['choice'], $bindings[$this->groupid]);
    }

    /** Ошибка чтения планировщика не скрывает штатную ссылку уже открытого чата. */
    public function test_native_planner_read_failure_preserves_the_chat(): void {
        global $DB;

        $this->create_activity();
        $this->configure('group-speaking', 'pair', [$this->groupid]);
        $route = $this->standalone_route('group-speaking');
        $key = $this->key($route, $route['assignments'][0]);
        $chat = $this->chat_url($key, $this->submit_text($key));
        $realdb = $DB;
        $probe = new class ($realdb) {
            /** Число искусственно отклонённых чтений. */
            public int $failures = 0;

            /** Сохраняет действующий драйвер Moodle. */
            public function __construct(private \moodle_database $database) {
            }

            /** Имитирует технический отказ только во время запроса планировщика. */
            public function __call(string $method, array $arguments): mixed {
                foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $caller) {
                    if (($caller['class'] ?? null) === meeting_access::class && $caller['function'] === 'plan') {
                        $this->failures++;
                        throw new \dml_read_exception('Ошибка чтения в тесте планировщика');
                    }
                }
                return $this->database->$method(...$arguments);
            }
        };
        $DB = $probe;
        try {
            $this->assertTrue($this->speaking($route, 'answers')['completed']);
            $this->assertSame(0, $probe->failures);
            $links = $this->rendered_links();
        } finally {
            $DB = $realdb;
        }
        $this->assertGreaterThan(0, $probe->failures);
        $this->assertSame([], $this->planner_links($key['nodeid'], $links));
        $chatlinks = array_filter($links, static fn(moodle_url $url): bool => $chat->compare($url, URL_MATCH_EXACT));
        $this->assertCount(1, $chatlinks);
    }

    /** Индивидуальный ключ требует явных пустых назначения и прохода, а сам чат не запрашивает встречу. */
    public function test_free_individual_has_own_key_without_a_meeting(): void {
        $this->create_activity();
        $route = $this->standalone_route('personal-speaking');
        $key = $this->key($route, null);
        $chat = $this->chat_url($key, $this->submit_text($key));
        $invalid = array_diff_key($key, ['passno' => true]);
        $this->assertNotContains(true, array_column(speaking_submission::read_accepted([$invalid]), 'submitted'));
        $page = $this->speaking($route, 'page');
        $this->assertTrue($page['completed']);
        $this->assert_dto([$key], $page['accepted']);
        $this->assertNull($page['rows'][0]['role']);
        $this->assert_links(['chat' => $chat], $page['rows'][0]);
        $this->assertSame([], $this->planner_links($route['nodeid']));

        $answers = $this->speaking($route, 'answers');
        $this->assertTrue($answers['completed']);
        $this->assert_dto([$key], $answers['accepted']);
        $this->assertSame([], $answers['rows']);
    }

    /** Сверяет единственный адрес меню с нативным маршрутом для одного или нескольких составов. */
    private function assert_planner_link(int $nodeid, ?int $assignmentid): void {
        $params = ['courseid' => $this->courseid, 'cmid' => $this->cmid, 'nodeid' => $nodeid];
        if ($assignmentid !== null) {
            $params['assignmentid'] = $assignmentid;
        }
        $expected = new moodle_url('/mod/smoothlingua/meeting.php', $params);
        $links = $this->planner_links($nodeid);
        $this->assertCount(1, $links);
        $this->assertTrue($expected->compare($links[0], URL_MATCH_EXACT), $links[0]->out(false));
    }

    /** @return list<moodle_url> Адреса планировщика нужного задания из настоящего шаблона урока. */
    private function planner_links(int $nodeid, ?array $links = null): array {
        $path = (new moodle_url('/mod/smoothlingua/meeting.php'))->get_path();
        return array_values(array_filter(
            $links ?? $this->rendered_links(),
            static fn(moodle_url $url): bool => $url->get_path() === $path && (int) $url->get_param('nodeid') === $nodeid,
        ));
    }

    /** @return list<moodle_url> Обычные адреса из серверного HTML урока. */
    private function rendered_links(): array {
        $cm = $this->assignment_cm();
        $viewpage = new \moodle_page();
        $viewpage->set_cm($cm);
        $viewpage->set_url(new moodle_url('/mod/smoothlingua/view.php', ['id' => $this->cmid]));
        $viewpage->set_pagelayout('incourse');
        $output = $viewpage->get_renderer('core');
        $route = page_view::parse_request(['pageid' => 'Page']);
        $prepared = page_view::prepare($cm, $cm->context, $this->actor, $route, openview: true);
        $preferences = ['hidecompleted' => false, 'autoexpand' => true, 'editable' => true];
        $courseurl = new moodle_url('/course/view.php', ['id' => $this->courseid]);
        $data = lesson::export($output, $this->cmid, $courseurl, $prepared, $preferences);
        $html = $output->render_from_template('mod_smoothlingua/lesson', $data);
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $links = [];
        foreach ($document->querySelectorAll('a[href]') as $link) {
            $links[] = new moodle_url($link->getAttribute('href'));
        }
        return $links;
    }
}
