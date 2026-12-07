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
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\revision_format;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;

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
    /** @var int Курс с принудительным режимом групп. */
    private int $courseid;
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
    /** @var int Постоянный ID урока. */
    private int $lessonid;
    /** @var int Настоящий элемент SmoothLingua в курсе. */
    private int $cmid;
    /** @var array Метаданные опубликованного дерева по контракту F04. */
    private array $publication;

    /** Проверяет контракт F10 отдельно от F08, F11 и F12. */
    public function test_f10_assignment_port_contract(): void {
        $this->assert_port(assignment_provider::class, 'assignments', ['context' => 'array', 'scopes' => 'array']);
    }

    /** Проверяет контракт F11 отдельно от F08, F10 и F12. */
    public function test_f11_speaking_port_contract(): void {
        $this->assert_port(speaking_provider::class, 'status', ['context' => 'array', 'tasks' => 'array', 'purpose' => 'string']);
    }

    /** Проверяет контракт F12 отдельно от F08, F10 и F11. */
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

    /** Контекст Moodle сохраняется настоящим при замене только внешнего ответа. */
    private function create_activity(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/group/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $this->courseid = (int) $course->id;
        $this->actor = $this->enrol_student();
        $this->partner = $this->enrol_student();
        $this->third = $this->enrol_student();
        $this->groupingid = (int) $generator->create_grouping(['courseid' => $this->courseid])->id;
        $this->groupid = $this->group($this->courseid, [$this->actor, $this->partner], $this->groupingid);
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
        $this->publication = $this->topology($instance);
        $this->setUser($this->actor);
    }

    /** Регистрирует действительного ученика курса. */
    private function enrol_student(): int {
        $generator = $this->getDataGenerator();
        $userid = (int) $generator->create_user()->id;
        $generator->enrol_user($userid, $this->courseid, 'student');
        return $userid;
    }

    /** Группа Moodle и членство устанавливаются независимо от DTO поставщика. */
    private function group(int $courseid, array $userids, ?int $groupingid = null): int {
        $groupid = (int) $this->getDataGenerator()->create_group(['courseid' => $courseid])->id;
        foreach ($userids as $userid) {
            groups_add_member($groupid, $userid);
        }
        if ($groupingid !== null) {
            groups_assign_grouping($groupingid, $groupid);
        }
        return $groupid;
    }

    /** Идентификаторы размещений намеренно отличаются от постоянных ID нод. */
    private function topology(int $instance): array {
        $nodes = [
            [30, null, 'text'], [10, null, 'variants'], [11, 10, 'variant'], [13, 11, 'task'],
            [14, 13, 'step'], [15, 14, 'task', 'pair'], [12, 10, 'variant'], [20, 12, 'variants'],
            [21, 20, 'variant'], [22, 20, 'variant'], [23, 21, 'text'], [31, null, 'task', 'pair'],
            [32, null, 'task', 'individual'], [40, null, 'variants'], [41, 40, 'variant'], [42, 40, 'variant'],
            [50, 31, 'answerKey'], [51, 50, 'variants'], [52, 51, 'variant'], [53, 52, 'task', 'pair'],
            [54, 50, 'task', 'pair'],
        ];
        $placements = [];
        $sort = [];
        foreach ($nodes as $node) {
            [$id, $parent, $type] = $node;
            $sort[$parent ?? 0] = ($sort[$parent ?? 0] ?? 0) + 1;
            $placements[] = [
                'placementid' => 1000 + $id, 'parentplacementid' => $parent === null ? null : 1000 + $parent,
                'pageid' => 91, 'nodeid' => $id, 'sourceid' => "N-$id", 'locator' => hash('sha256', "N-$id"),
                'nodetype' => $type, 'sortindex' => $sort[$parent ?? 0], 'speaking' => isset($node[3]) ? true : null,
                'speakingmode' => $node[3] ?? null, 'stepped' => $id === 13 ? true : null, 'checkable' => null,
                'altcandidate' => null,
            ];
        }
        return [
            'cmid' => $this->cmid, 'courseid' => $this->courseid, 'instanceid' => $instance,
            'contextid' => (int) \context_module::instance($this->cmid)->id, 'lessonid' => $this->lessonid,
            'contentid' => 77, 'sourceid' => 'Lesson-A', 'title' => 'Lesson', 'subtitle' => null, 'instancename' => 'Lesson',
            'format' => revision_format::MULTIFILL, 'pages' => [[
                'pageid' => 91, 'sourceid' => 'Page', 'locator' => hash('sha256', 'Page'), 'title' => null, 'sortindex' => 1,
            ]], 'placements' => $placements,
        ];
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
        return assignments::resolve($cm, \context_module::instance($this->cmid), $this->publication, (int) $USER->id);
    }

    /** Ответ одной области содержит своё полное удостоверение. */
    private function decision(int $scope, string $state, array $branches = [], array $assignments = []): array {
        return [
            'scopeid' => $scope, 'scopesourceid' => "N-$scope", 'courseid' => $this->courseid, 'cmid' => $this->cmid,
            'lessonid' => $this->lessonid, 'userid' => $this->actor, 'state' => $state,
            'branches' => $branches, 'assignments' => $assignments,
        ];
    }

    /** Настоящие участники, входящие в подтверждённое назначение. */
    private function pair(int $scope = 10, ?int $branch = 11, string $id = 'pair-a'): array {
        return [
            'id' => $id, 'scopeid' => $scope, 'branchid' => $branch, 'courseid' => $this->courseid, 'cmid' => $this->cmid,
            'lessonid' => $this->lessonid, 'userid' => $this->actor, 'mode' => 'pair', 'groupid' => $this->groupid,
            'role' => 'Reader', 'members' => [
                ['userid' => $this->actor, 'nickname' => 'A'], ['userid' => $this->partner, 'nickname' => 'B'],
            ],
        ];
    }

    /** Одна установка алиаса на процесс. Код установленных компонентов не меняется. */
    private function bind_assignments(): void {
        $stub = new class implements assignment_provider {
            public function assignments(array $context, array $scopes): array {
                $reply = assignments_test_feed::read('assignment', $context, $scopes);
                return array_intersect_key($reply, array_flip(array_column($scopes, 'nodeid')));
            }
        };
        $this->bind('mod_folder', 'assignment_provider', 'assignmentsprovider', $stub);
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

    /** Отсутствие привязки и сбой привязанного источника имеют разные результаты. */
    public function test_unbound_unavailable_error_waiting_and_recovery(): void {
        $this->create_activity();
        unset_config('assignmentsprovider', 'mod_smoothlingua');
        $free = $this->resolve();
        $this->assertSame('free', $free['scopes'][10]['state']);
        $this->assertSame([11, 12], $free['scopes'][10]['branches']);
        $this->assertSame([], $free['scopes'][10]['assignments']);
        $this->assertTrue($free['visible'][1023]);

        foreach (['local_missingdisplayqa', 'mod_url'] as $component) {
            set_config('assignmentsprovider', $component, 'mod_smoothlingua');
            $this->assert_closed($this->resolve(), 'unavailable');
        }
        $this->bind('mod_assign', 'assignment_provider', 'assignmentsprovider', new class {
        });
        $this->assert_closed($this->resolve(), 'unavailable');
        $this->bind_assignments();
        assignments_test_feed::$replies['assignment'] = new \RuntimeException();
        $this->assert_closed($this->resolve(), 'error');
        assignments_test_feed::$replies['assignment'] = [10 => $this->decision(10, 'waiting')];
        $this->assert_closed($this->resolve(), 'waiting');

        $pair = $this->pair();
        assignments_test_feed::$replies['assignment'] = [
            10 => $this->decision(10, 'assigned', [11], [$pair]),
            20 => $this->decision(20, 'free', [21, 22]),
        ];
        $result = $this->resolve();
        $this->assertSame('assigned', $result['scopes'][10]['state']);
        $this->assertSame([11], $result['scopes'][10]['branches']);
        $this->assert_dto([$pair], $result['scopes'][10]['assignments']);
        $this->assertTrue($result['visible'][1015]);
        $this->assertArrayNotHasKey(1023, $result['visible']);
    }

    /** Общая информация сохраняется, а защищённые ветви закрываются вместе с потомками. */
    private function assert_closed(array $result, string $state): void {
        $this->assertSame($state, $result['scopes'][10]['state']);
        $this->assertSame([], $result['scopes'][10]['assignments']);
        $this->assertSame([], $result['scopes'][10]['branches']);
        $this->assertTrue($result['visible'][1030]);
        foreach ([1011, 1012, 1015, 1023] as $placement) {
            $this->assertArrayNotHasKey($placement, $result['visible']);
        }
    }

    /** Отдельное задание запрашивает своё назначение, вложенное принадлежит области variants. */
    public function test_requested_scopes_exclude_private_answer_descendants(): void {
        $this->create_activity();
        $this->bind_assignments();
        assignments_test_feed::$replies['assignment'] = [
            10 => $this->decision(10, 'free', [11, 12]), 20 => $this->decision(20, 'free', [21, 22]),
            31 => $this->decision(31, 'waiting'), 32 => $this->decision(32, 'free'),
            40 => $this->decision(40, 'free', [42]),
        ];
        $result = $this->resolve();
        $scopes = [];
        foreach (assignments_test_feed::$calls['assignment'] as [$context, $batch]) {
            $this->assert_dto($this->context($this->actor), $context);
            foreach ($batch as $scope) {
                $scopes[$scope['nodeid']] = $scope;
            }
        }
        $this->assert_dto([
            'nodeid' => 10, 'sourceid' => 'N-10', 'type' => 'variants', 'mode' => null,
            'branches' => [['nodeid' => 11, 'sourceid' => 'N-11'], ['nodeid' => 12, 'sourceid' => 'N-12']],
        ], $scopes[10]);
        $this->assert_dto([
            'nodeid' => 31, 'sourceid' => 'N-31', 'type' => 'task', 'mode' => 'pair', 'branches' => [],
        ], $scopes[31]);
        foreach ([15, 51, 53, 54] as $private) {
            $this->assertArrayNotHasKey($private, $scopes);
        }
        $this->assertSame([42], $result['scopes'][40]['branches']);
        $this->assertArrayNotHasKey(1041, $result['visible']);
        $this->assertTrue($result['visible'][1042]);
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

    /** Каждое нарушенное поле меняется отдельно при корректной соседней области. */
    public static function invalid_assignment_cases(): array {
        $cases = [];
        foreach (['scopeid', 'courseid', 'cmid', 'lessonid', 'userid'] as $field) {
            $cases["scope/$field"] = ['scope', $field];
            $cases["assignment/$field"] = ['assignment', $field];
            $cases["wrong-scope/$field"] = ['wrong-scope', $field];
            $cases["wrong-assignment/$field"] = ['wrong-assignment', $field];
        }
        foreach (['scopesourceid', 'state'] as $field) {
            $cases["scope/$field"] = ['scope', $field];
        }
        foreach (['id', 'branchid', 'mode', 'groupid', 'role', 'members'] as $field) {
            $cases["assignment/$field"] = ['assignment', $field];
        }
        foreach (['missing-role', 'foreign-branch', 'outside-grouping', 'foreign-course', 'missing-partner',
                'missing-actor', 'duplicate-member', 'one-member', 'three-members', 'duplicate-id'] as $field) {
            $cases[$field] = ['composition', $field];
        }
        return $cases;
    }

    /** Совпадения остальных полей, видимость других групп и соседние назначения не расширяют область. */
    #[DataProvider('invalid_assignment_cases')]
    public function test_invalid_tuple_closes_only_its_scope(string $part, string $field): void {
        $this->create_activity();
        $this->bind_assignments();
        $scope = $this->decision(10, 'assigned', [11], [$this->pair()]);
        if ($part === 'wrong-scope') {
            $scope[$field] += 1;
        } else if ($part === 'wrong-assignment') {
            $scope['assignments'][0][$field] += 1;
        } else if ($part === 'scope') {
            $scope[$field] = is_int($scope[$field]) ? (string) $scope[$field] : 'unrelated';
        } else if ($part === 'assignment') {
            $row = &$scope['assignments'][0];
            $row[$field] = is_int($row[$field]) ? (string) $row[$field] : 42;
            unset($row);
        } else {
            $scope = $this->invalid_composition($scope, $field);
        }
        assignments_test_feed::$replies['assignment'] = [
            10 => $scope, 40 => $this->decision(40, 'free', [41]),
        ];
        $result = $this->resolve();
        $this->assertSame([], $result['scopes'][10]['assignments']);
        $this->assertSame([], $result['scopes'][10]['branches']);
        $this->assertArrayNotHasKey(1011, $result['visible']);
        $this->assertArrayNotHasKey(1015, $result['visible']);
        $this->assertTrue($result['visible'][1030]);
        $this->assertTrue($result['visible'][1041]);
    }

    /** Воспроизводит независимо неверные состав, принадлежность к курсу, группировку или область. */
    private function invalid_composition(array $scope, string $field): array {
        $row = &$scope['assignments'][0];
        switch ($field) {
            case 'missing-role':
                unset($row['role']);
                break;
            case 'foreign-branch':
                $row['branchid'] = 41;
                break;
            case 'outside-grouping':
                $row['groupid'] = $this->group($this->courseid, [$this->actor, $this->partner]);
                break;
            case 'foreign-course':
                $foreign = (int) $this->getDataGenerator()->create_course()->id;
                foreach ([$this->actor, $this->partner] as $userid) {
                    $this->getDataGenerator()->enrol_user($userid, $foreign, 'student');
                }
                $row['groupid'] = $this->group($foreign, [$this->actor, $this->partner]);
                break;
            case 'missing-partner':
                $row['members'][1]['userid'] = $this->third;
                break;
            case 'missing-actor':
                groups_add_member($this->groupid, $this->third);
                $row['members'][0]['userid'] = $this->third;
                break;
            case 'duplicate-member':
                $row['members'][1] = $row['members'][0];
                break;
            case 'one-member':
                array_pop($row['members']);
                break;
            case 'three-members':
                groups_add_member($this->groupid, $this->third);
                $row['members'][] = ['userid' => $this->third, 'nickname' => 'C'];
                break;
            case 'duplicate-id':
                $scope['assignments'][] = array_replace($row, ['branchid' => 12]);
                $scope['branches'][] = 12;
                break;
            default:
                self::fail($field);
        }
        return $scope;
    }

    /** Выборка сохраняет актуальную роль, стабильный ID и порядок каждого состава. */
    public function test_refresh_role_membership_and_independent_branches(): void {
        $this->create_activity();
        $this->bind_assignments();
        $first = $this->pair();
        $second = $this->pair(10, 12, 'pair-b');
        $second['groupid'] = $this->group($this->courseid, [$this->actor, $this->third], $this->groupingid);
        $second['members'][1] = ['userid' => $this->third, 'nickname' => 'C'];
        $second['role'] = null;
        assignments_test_feed::$replies['assignment'] = [10 => $this->decision(10, 'assigned', [12, 11], [$second, $first])];
        $decision = $this->resolve()['scopes'][10];
        $this->assertSame([11, 12], $decision['branches']);
        $this->assert_dto([$second, $first], $decision['assignments']);
        $first['role'] = 'Listener';
        assignments_test_feed::$replies['assignment'][10] = $this->decision(10, 'assigned', [11], [$first]);
        $updated = $this->resolve();
        $this->assert_dto([$first], $updated['scopes'][10]['assignments']);
        $this->assertArrayNotHasKey(1012, $updated['visible']);
        groups_remove_member($this->groupid, $this->partner);
        $revoked = $this->resolve();
        $this->assertSame([], $revoked['scopes'][10]['assignments']);
        $this->assertArrayNotHasKey(1015, $revoked['visible']);
    }

    /** Разрешение Moodle видеть все группы не удостоверяет личное членство. */
    public function test_accessallgroups_does_not_replace_current_users_group_membership(): void {
        global $DB;
        $this->create_activity();
        $this->bind_assignments();
        $context = \context_module::instance($this->cmid);
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_ALLOW, $studentrole, $context->id, true);
        $outsiders = $this->group($this->courseid, [$this->partner, $this->third], $this->groupingid);
        $this->setUser($this->actor);
        $cm = get_fast_modinfo($this->courseid)->get_cm($this->cmid);
        $this->assertTrue(has_capability('moodle/site:accessallgroups', $context));
        $this->assertArrayHasKey($outsiders, groups_get_activity_allowed_groups($cm, $this->actor));
        $this->assertFalse(groups_is_member($outsiders, $this->actor));
        $pair = array_replace($this->pair(), ['groupid' => $outsiders]);
        assignments_test_feed::$replies['assignment'] = [10 => $this->decision(10, 'assigned', [11], [$pair])];
        $result = $this->resolve();
        $this->assertSame([], $result['scopes'][10]['assignments']);
        $this->assertArrayNotHasKey(1015, $result['visible']);
    }

    /** Групповая и индивидуальная выдачи допускают только свои режимы и численность. */
    public function test_group_and_personal_assignments_have_different_membership_rules(): void {
        $this->create_activity();
        $this->bind_assignments();
        groups_add_member($this->groupid, $this->third);
        $group = $this->pair();
        $group['mode'] = 'group';
        $group['members'][] = ['userid' => $this->third, 'nickname' => 'C'];
        $individual = $this->pair(32, null, 'personal');
        $individual['mode'] = 'individual';
        $individual['groupid'] = null;
        $individual['role'] = null;
        $individual['members'] = [$individual['members'][0]];
        assignments_test_feed::$replies['assignment'] = [
            10 => $this->decision(10, 'assigned', [11], [$group]),
            32 => $this->decision(32, 'assigned', [], [$individual]),
        ];
        $scopes = $this->resolve()['scopes'];
        $this->assert_dto([$group], $scopes[10]['assignments']);
        $this->assert_dto([$individual], $scopes[32]['assignments']);
        $group['members'] = [$group['members'][0]];
        $individual['groupid'] = $this->groupid;
        assignments_test_feed::$replies['assignment'] = [
            10 => $this->decision(10, 'assigned', [11], [$group]),
            32 => $this->decision(32, 'assigned', [], [$individual]),
        ];
        $scopes = $this->resolve()['scopes'];
        $this->assertSame([], $scopes[10]['assignments']);
        $this->assertSame([], $scopes[32]['assignments']);
    }

    /** Просмотр преподавателя не создаёт учебный состав, после смены роли действует отказ. */
    public function test_staff_preview_and_switched_role_use_effective_capability(): void {
        global $DB;
        $this->create_activity();
        $generator = $this->getDataGenerator();
        $teacher = $generator->create_user();
        $generator->enrol_user($teacher->id, $this->courseid, 'editingteacher');
        $this->setUser($teacher);
        $context = \context_module::instance($this->cmid);
        set_config('assignmentsprovider', 'local_missingdisplayqa', 'mod_smoothlingua');
        $this->assertTrue(has_capability('mod/smoothlingua:viewallvariants', $context));
        $preview = $this->resolve();
        $this->assertSame('preview', $preview['scopes'][10]['state']);
        $this->assertSame([], $preview['scopes'][10]['assignments']);
        $this->assertTrue($preview['visible'][1023]);
        $coursecontext = \context_course::instance($this->courseid);
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        role_switch($studentrole, $coursecontext);
        try {
            $this->assertTrue(has_capability('mod/smoothlingua:view', $context));
            $this->assertFalse(has_capability('mod/smoothlingua:viewallvariants', $context));
            $this->assert_closed($this->resolve(), 'unavailable');
        } finally {
            role_switch(0, $coursecontext);
        }
    }

    /** Маршрут передаётся F08 уже после допуска и нормализации, как в snapshot. */
    private function route(array $assignments): array {
        return [
            'nodeid' => 15, 'sourceid' => 'N-15', 'scopeid' => 10, 'branchid' => 11,
            'ownerpath' => [10, 11, 14], 'mode' => 'pair', 'assignments' => $assignments,
        ];
    }

    /** Эталон подтверждения не извлекается из того запроса, который получил поставщик. */
    private function key(?string $assignmentid = 'pair-a'): array {
        return [
            'courseid' => $this->courseid, 'cmid' => $this->cmid, 'lessonid' => $this->lessonid,
            'nodeid' => 15, 'sourceid' => 'N-15', 'userid' => $this->actor,
            'scopeid' => 10, 'branchid' => 11, 'ownerpath' => [10, 11, 14], 'assignmentid' => $assignmentid,
        ];
    }

    /** Одна выдача страницы или закрытого материала для действующего ученика. */
    private function speaking(array $tasks, string $purpose): array {
        $cm = get_fast_modinfo($this->courseid)->get_cm($this->cmid);
        return assignments::speaking($cm, $this->publication, $this->actor, $tasks, $purpose);
    }

    /** Точный набор собственных сдач является единственным основанием для Answers. */
    public function test_answers_requires_every_current_personal_key_without_links_or_meeting_reads(): void {
        $this->create_activity();
        $this->bind_speaking();
        $second = $this->pair(10, 11, 'pair-b');
        $second['groupid'] = $this->group($this->courseid, [$this->actor, $this->third], $this->groupingid);
        $second['members'][1] = ['userid' => $this->third, 'nickname' => 'C'];
        $tasks = [$this->route([$this->pair(), $second])];
        $keya = $this->key();
        $keyb = $this->key('pair-b');
        $present = $keya + ['submitted' => true, 'url' => null];
        $pending = $keyb + ['submitted' => false, 'url' => null];
        $foreign = array_replace($keyb, ['userid' => $this->third]) + ['submitted' => true, 'url' => null];
        assignments_test_feed::$replies['speaking'] = [$present, $pending, $foreign];
        $partial = $this->speaking($tasks, 'answers')[15];
        $this->assertFalse($partial['completed']);
        $this->assertSame([], $partial['rows']);
        $this->assert_dto([$keya], $partial['accepted']);
        assignments_test_feed::$replies['speaking'][1]['submitted'] = true;
        $complete = $this->speaking($tasks, 'answers')[15];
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
        foreach (['courseid', 'cmid', 'lessonid', 'nodeid', 'sourceid', 'userid',
                'scopeid', 'branchid', 'ownerpath', 'assignmentid'] as $field) {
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
            'ownerpath' => [11, 10, 14],
            'assignmentid' => 'revoked-pair',
            'sourceid' => 'n-15',
            'userid' => $this->partner,
            default => $foreign[$field] + 1,
        };
        assignments_test_feed::$replies['speaking'] = [$foreign + [
            'submitted' => true, 'url' => new \moodle_url('/mod/page/view.php', ['id' => 9]),
        ]];
        assignments_test_feed::$replies['meeting'] = [$foreign + ['url' => new \moodle_url('/mod/book/view.php', ['id' => 8])]];
        $result = $this->speaking([$this->route([$this->pair()])], 'page')[15];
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
        $new = $this->pair(10, 11, 'replacement');
        $tasks = [$this->route([$new])];
        $old = $this->key() + ['submitted' => true, 'url' => null];
        $current = $this->key('replacement');
        foreach ([null, false, 1, '1'] as $value) {
            assignments_test_feed::$replies['speaking'] = [$old, $current + ['submitted' => $value, 'url' => null]];
            $answers = $this->speaking($tasks, 'answers')[15];
            $this->assertFalse($answers['completed']);
            $this->assertSame([], $answers['accepted']);
            $this->assertSame([], $answers['rows']);
        }
        unset_config('speakingprovider', 'mod_smoothlingua');
        $unknown = $this->speaking($tasks, 'answers')[15];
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
        $page = $this->speaking($tasks, 'page')[15];
        $this->assertTrue($page['completed']);
        $this->assert_dto([$this->key()], $page['accepted']);
        $this->assertCount(1, $page['rows']);
        $row = $page['rows'][0];
        $fields = array_keys($row);
        sort($fields);
        $this->assertSame(['label', 'links', 'role', 'submitted'], $fields);
        $this->assertSame('ready', $page['state']);
        $this->assertSame('Reader', $row['role']);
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
        $withoutmeeting = $this->speaking($tasks, 'page')[15];
        $this->assertTrue($withoutmeeting['completed']);
        $this->assertTrue($withoutmeeting['rows'][0]['submitted']);
        $this->assert_links(['chat' => $chat], $withoutmeeting['rows'][0]);
        assignments_test_feed::$replies = ['speaking' => new \RuntimeException(), 'meeting' => [$scheduled]];
        $withoutspeaking = $this->speaking($tasks, 'page')[15];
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
        $second = $this->pair(10, 11, 'pair-b');
        $second['groupid'] = $this->group($this->courseid, [$this->actor, $this->third], $this->groupingid);
        $second['members'][1] = ['userid' => $this->third, 'nickname' => 'C'];
        $second['role'] = 'Listener';
        $tasks = [$this->route([$this->pair(), $second])];
        $chat = new \moodle_url('/mod/page/view.php', ['id' => 12]);
        $meeting = new \moodle_url('/mod/book/view.php', ['id' => 18]);
        assignments_test_feed::$replies['speaking'] = [
            $this->key('pair-b') + ['submitted' => null, 'url' => $chat],
            $this->key() + ['submitted' => false, 'url' => null],
        ];
        assignments_test_feed::$replies['meeting'] = [$this->key() + ['url' => $meeting]];
        $page = $this->speaking($tasks, 'page')[15];
        $this->assertFalse($page['completed']);
        $this->assertSame([], $page['accepted']);
        $this->assertCount(2, $page['rows']);
        [$firstrow, $secondrow] = $page['rows'];
        $this->assertSame('Reader', $firstrow['role']);
        $this->assertStringContainsString('B', $firstrow['label']);
        $this->assertFalse($firstrow['submitted']);
        $this->assert_links(['meeting' => $meeting], $firstrow);
        $this->assertSame('Listener', $secondrow['role']);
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
        $this->bind_assignments();
        $this->bind_speaking();
        assignments_test_feed::$replies['assignment'] = [10 => $this->decision(10, 'assigned', [11], [$this->pair()])];
        $scope = $this->resolve()['scopes'][10];
        $this->assertSame('assigned', $scope['state']);
        $tasks = [$this->route($scope['assignments'])];
        $links = [
            'chat' => new \moodle_url('/mod/page/view.php', ['id' => $page->cmid]),
            'meeting' => new \moodle_url('/mod/book/view.php', ['id' => $book->cmid]),
        ];
        $links[$privatekind]->param('answer', 'sampleWord');
        $key = $this->key();
        assignments_test_feed::$replies['speaking'] = [$key + ['submitted' => true, 'url' => $links['chat']]];
        assignments_test_feed::$replies['meeting'] = [$key + ['url' => $links['meeting']]];

        $result = $this->speaking($tasks, 'page')[15];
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
            $page = $this->speaking($tasks, 'page')[15];
            $this->assertTrue($page['completed']);
            $this->assertTrue($page['rows'][0]['submitted']);
            $this->assert_links(['meeting' => $meeting], $page['rows'][0]);
        }
        foreach ([[], [array_replace($target, ['url' => $chat])], [$target, $target]] as $badtargets) {
            assignments_test_feed::$replies = ['speaking' => [$proof], 'meeting' => $badtargets];
            $page = $this->speaking($tasks, 'page')[15];
            $this->assertTrue($page['completed']);
            $this->assert_links(['chat' => $chat], $page['rows'][0]);
        }
        assignments_test_feed::$replies = ['speaking' => [$proof, $proof], 'meeting' => [$target]];
        $ambiguous = $this->speaking($tasks, 'page')[15];
        $this->assertFalse($ambiguous['completed']);
        $this->assertSame([], $ambiguous['accepted']);
        $this->assertNull($ambiguous['rows'][0]['submitted']);
        $this->assert_links(['meeting' => $meeting], $ambiguous['rows'][0]);
    }

    /** У отдельной индивидуальной задачи нет группы и направления на встречу. */
    public function test_free_individual_has_own_key_without_a_meeting(): void {
        $this->create_activity();
        $this->bind_speaking();
        $route = [
            'nodeid' => 32, 'sourceid' => 'N-32', 'scopeid' => 32, 'branchid' => null,
            'ownerpath' => [], 'mode' => 'individual', 'assignments' => [null],
        ];
        $key = array_replace($this->key(null), [
            'nodeid' => 32, 'sourceid' => 'N-32', 'scopeid' => 32, 'branchid' => null, 'ownerpath' => [],
        ]);
        $chat = new \moodle_url('/mod/page/view.php', ['id' => 9]);
        assignments_test_feed::$replies['speaking'] = [$key + ['submitted' => true, 'url' => $chat]];
        $page = $this->speaking([$route], 'page')[32];
        $this->assertTrue($page['completed']);
        $this->assert_dto([$key], $page['accepted']);
        $this->assertCount(1, $page['rows']);
        $this->assertNull($page['rows'][0]['role']);
        $this->assert_links(['chat' => $chat], $page['rows'][0]);
        $this->assertArrayNotHasKey('meeting', assignments_test_feed::$calls);
    }
}

/**
 * Управляемые ответы трёх раздельных тестовых поставщиков на синхронные запросы.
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
