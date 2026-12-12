<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_smoothlingua\completion;

use advanced_testcase;
use cm_info;
use completion_info;
use core_completion\activity_custom_completion;
use mod_smoothlingua\integration\speaking_provider;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\speaking\submission as speaking_submission;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use stdClass;

/**
 * Проверяет прямое правило выполнения Moodle на текущем маршруте опубликованного урока.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(custom_completion::class)]
final class custom_completion_test extends advanced_testcase {
    /** Имя настройки, сохранённой в экземпляре SmoothLingua. */
    private const string RULE = 'completionalltasks';

    /** Курс тестового элемента. */
    private stdClass $course;

    /** Лицо, чьи итоговые сдачи учитываются в отчёте. */
    private stdClass $student;

    /** Идентификатор настоящего элемента курса Moodle. */
    private int $cmid;

    /** Стабильный идентификатор тестового урока. */
    private int $lessonid;

    /** Идентификатор опубликованной ревизии. */
    private int $contentid;

    /** Задаёт исходные штатные полномочия для создания элементов. */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/completionlib.php');
        $this->setAdminUser();
        set_config('enablecompletion', COMPLETION_ENABLED);
    }

    /** Зарегистрированное правило доступно Moodle только после включения для экземпляра. */
    public function test_custom_rule_is_registered_and_configurable(): void {
        $this->activity();
        $this->page(0);
        self::assertTrue(plugin_supports('mod', 'smoothlingua', FEATURE_COMPLETION_HAS_RULES));
        self::assertTrue(plugin_supports('mod', 'smoothlingua', FEATURE_COMPLETION_TRACKS_VIEWS));
        self::assertSame(custom_completion::class, activity_custom_completion::get_cm_completion_class('smoothlingua'));
        self::assertContains(self::RULE, custom_completion::get_defined_custom_rules());

        $configured = new custom_completion($this->cm($this->student), (int) $this->student->id);
        self::assertTrue($configured->is_available(self::RULE));
        self::assertArrayHasKey(self::RULE, $configured->get_custom_rule_descriptions());
        self::assertContains(self::RULE, $configured->get_sort_order());

        $this->activity(alltasks: false, viewrequired: true);
        $this->page(0);
        $viewonly = new custom_completion($this->cm($this->student), (int) $this->student->id);
        self::assertFalse($viewonly->is_available(self::RULE));
    }

    /** Для всего урока нужна общая часть и хотя бы одна целиком выполненная учебная ветвь. */
    public function test_all_pages_and_one_entire_free_branch_are_required(): void {
        $this->activity();
        $general = $this->node($this->page(0), 'task', 0);
        $pageid = $this->page(1);
        $scope = $this->node($pageid, 'variants', 0);
        $this->node($pageid, 'variant', 1, $scope);
        $left = $this->node($pageid, 'variant', 2, $scope);
        $right = $this->node($pageid, 'variant', 3, $scope);
        $leftfirst = $this->node($pageid, 'task', 4, $left);
        $leftsecond = $this->node($pageid, 'task', 5, $left);
        $rightfirst = $this->node($pageid, 'task', 6, $right);
        $this->node($pageid, 'task', 7, $right);
        $this->setUser($this->student);

        $this->attempt($general, 1, 100, true);
        self::assertSame(COMPLETION_INCOMPLETE, $this->state());
        $this->attempt($leftfirst, 1, 101, true);
        $this->attempt($rightfirst, 1, 102, true);
        self::assertSame(COMPLETION_INCOMPLETE, $this->state());
        $this->attempt($leftsecond, 1, 103, true);
        self::assertSame(COMPLETION_COMPLETE, $this->state());
    }

    /** Последний принятый результат около порога определяет выполнение при любом ручном статусе. */
    public function test_latest_submitted_result_controls_moodle_completion(): void {
        global $DB;
        $this->activity();
        $pageid = $this->page(0);
        $owner = $this->node($pageid, 'task', 0);
        $field = $this->node($pageid, 'multifill', 1, $owner, ['checkable' => 1]);
        $this->setUser($this->student);
        $completion = new completion_info($this->course);
        $cm = $this->cm($this->student);

        // Два сохранённых результата выглядят как 50,00% после округления до сотых.
        $passed = $this->attempt($owner, 1, 100, true);
        $this->checked_response($passed, $field, 10001, 20001);
        $this->attempt($owner, 2, null, false);
        $completion->update_state($cm, COMPLETION_UNKNOWN, (int) $this->student->id);
        self::assertSame(COMPLETION_COMPLETE, $this->recorded_state($completion, $cm));

        $failed = $this->attempt($owner, 3, 101, false);
        $this->checked_response($failed, $field, 10000, 20001);
        $DB->update_record('smoothlingua_attempt', ['id' => $failed, 'ispeerreviewed' => 1, 'isteacherreviewed' => 1]);
        $completion->update_state($cm, COMPLETION_UNKNOWN, (int) $this->student->id);
        self::assertSame(COMPLETION_INCOMPLETE, $this->recorded_state($completion, $cm));
    }

    /** Moodle может читать состояние учащегося при просмотре отчёта другим пользователем. */
    public function test_report_user_remains_separate_from_completion_subject(): void {
        global $USER;
        $this->activity();
        $owner = $this->node($this->page(0), 'task', 0);
        $this->attempt($owner, 1, 100, true);
        $teacher = $this->enrolled_user('editingteacher');
        $this->setUser($teacher);

        self::assertSame(COMPLETION_COMPLETE, $this->state());
        self::assertSame((int) $teacher->id, (int) $USER->id);
        self::assertSame(COMPLETION_INCOMPLETE, $this->state($teacher));
    }

    /** Учитывает только сохранённый личный речевой факт с полным ключом субъекта. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_speaking_requires_a_confirmed_personal_status(): void {
        $this->activity();
        $teacher = $this->enrolled_user('editingteacher');
        $pageid = $this->page(0);
        $ordinary = $this->node($pageid, 'task', 0);
        $speaking = $this->node($pageid, 'task', 1, flags: ['speaking' => 1]);
        $this->attempt($ordinary, 1, 100, true);
        $this->setUser($this->student);
        self::assertSame(COMPLETION_INCOMPLETE, $this->state());

        $key = [
            'courseid' => (int) $this->course->id, 'cmid' => $this->cmid, 'lessonid' => $this->lessonid,
            'nodeid' => $speaking->id, 'userid' => (int) $this->student->id, 'targetnodeid' => $speaking->id,
            'branchnodeid' => null, 'ownerpath' => [], 'assignmentid' => null, 'passno' => null,
        ];
        $provider = $this->use_speaking_provider(array_diff_key($key, array_flip(['targetnodeid', 'branchnodeid', 'passno'])) + [
            'sourceid' => 'node-' . $pageid . '-1', 'scopeid' => $speaking->id, 'branchid' => null,
            'submitted' => true, 'url' => null,
        ]);
        self::assertSame(COMPLETION_INCOMPLETE, $this->state());

        $local = $this->use_local_speaking_submission();
        $this->setUser($teacher);
        $local::$replies = [$key + ['submitted' => false]];
        self::assertSame(COMPLETION_INCOMPLETE, $this->state());
        self::assertCount(1, $local::$requested);
        [$requested] = $local::$requested;
        ksort($requested);
        ksort($key);
        self::assertSame($key, $requested);

        $local::$replies = [array_replace($key, ['userid' => (int) $teacher->id]) + ['submitted' => true]];
        self::assertSame(COMPLETION_INCOMPLETE, $this->state());
        $local::$replies = [$key + ['submitted' => true]];
        self::assertSame(COMPLETION_COMPLETE, $this->state());
        $local::$replies[] = $key + ['submitted' => true];
        self::assertSame(COMPLETION_INCOMPLETE, $this->state());
        self::assertSame(0, $provider::$calls);
    }

    /** Выключенное отслеживание курса имеет приоритет над сохранённым правилом элемента. */
    public function test_course_can_disable_activity_completion(): void {
        global $DB;
        $this->activity(coursecompletion: false);
        $owner = $this->node($this->page(0), 'task', 0);
        $this->attempt($owner, 1, 100, true);
        $this->setUser($this->student);
        $cm = $this->cm($this->student);
        $completion = new completion_info($this->course);
        self::assertSame(COMPLETION_DISABLED, $completion->is_enabled($cm));
        $completion->update_state($cm, COMPLETION_UNKNOWN, (int) $this->student->id);
        self::assertFalse($DB->record_exists('course_modules_completion', [
            'coursemoduleid' => $cm->id, 'userid' => $this->student->id,
        ]));
    }

    /** Штатное условие просмотра засчитывает теоретическую публикацию только после регистрации просмотра. */
    public function test_theory_can_use_native_view_completion(): void {
        $this->activity(alltasks: false, viewrequired: true);
        $this->page(0);
        $this->setUser($this->student);
        $cm = $this->cm($this->student);
        $completion = new completion_info($this->course);

        self::assertSame(COMPLETION_INCOMPLETE, $this->recorded_state($completion, $cm));
        $completion->set_module_viewed($cm);
        self::assertSame(COMPLETION_COMPLETE, $this->recorded_state($completion, $cm));
    }

    /** Создаёт действующий CM с выбранными настройками курса и видимой публикацией. */
    private function activity(bool $alltasks = true, bool $viewrequired = false, bool $coursecompletion = true): void {
        global $DB;
        $this->course = $this->getDataGenerator()->create_course(['enablecompletion' => (int) $coursecompletion]);
        $this->student = $this->enrolled_user('student');
        $sourceid = 'completion-' . $this->course->id;
        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->course->id, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $this->contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $this->lessonid, 'version' => 1, 'formatversion' => '1.0', 'renderformat' => 'multifill',
            'title' => 'Completion', 'linecount' => 1, 'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $this->contentid, ['id' => $this->lessonid]);
        $instance = $DB->insert_record('smoothlingua', [
            'course' => $this->course->id, 'lessonid' => $this->lessonid, 'name' => 'Completion',
            'completionalltasks' => (int) $alltasks, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $this->cmid = (int) add_course_module((object) [
            'course' => $this->course->id, 'instance' => $instance, 'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionview' => (int) $viewrequired,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($this->course, $this->cmid, 0, null, 'smoothlingua');
    }

    /** Зачисляет отдельного участника с реальной ролью Moodle. */
    private function enrolled_user(string $role): stdClass {
        $generator = $this->getDataGenerator();
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $this->course->id, $role);
        return $user;
    }

    /** Создаёт страницу в авторском порядке. */
    private function page(int $order): int {
        global $DB;
        $sourceid = 'page-' . $order;
        return (int) $DB->insert_record('smoothlingua_page', [
            'contentid' => $this->contentid, 'sourceid' => $sourceid, 'sourcekey' => hash('sha256', $sourceid),
            'title' => $sourceid, 'sortindex' => $order,
        ]);
    }

    /** Создаёт стабильную ноду и одно размещение на текущей странице. */
    private function node(int $pageid, string $type, int $order, ?stdClass $parent = null, array $flags = []): stdClass {
        global $DB;
        $sourceid = 'node-' . $pageid . '-' . $order;
        $nodeid = (int) $DB->insert_record('smoothlingua_node', [
            'lessonid' => $this->lessonid, 'sourceid' => $sourceid, 'sourcekey' => hash('sha256', $sourceid),
        ]);
        $placementid = (int) $DB->insert_record('smoothlingua_nodecontent', [
            'nodeid' => $nodeid, 'contentid' => $this->contentid, 'pageid' => $pageid, 'parentid' => $parent?->placementid,
            'nodetype' => $type, 'sortindex' => $order,
        ] + $flags);
        return (object) ['id' => $nodeid, 'placementid' => $placementid];
    }

    /** Сохраняет входной факт сдачи для прямого расчёта или более новый черновик. */
    private function attempt(stdClass $owner, int $number, ?int $submitted, bool $complete): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $owner->id, 'userid' => $this->student->id, 'attemptno' => $number, 'timesubmitted' => $submitted,
            'iscomplete' => (int) $complete, 'timecreated' => $number, 'timemodified' => $submitted ?? 200,
        ]);
    }

    /** Сохраняет точные счётчики проверенного поля без округлённого процента. */
    private function checked_response(int $attemptid, stdClass $field, int $correct, int $total): void {
        global $DB;
        $DB->insert_record('smoothlingua_response', [
            'attemptid' => $attemptid, 'nodeid' => $field->id, 'inputkind' => 'multifill', 'correctunits' => $correct,
            'totalunits' => $total, 'timechecked' => 1, 'timecreated' => 1, 'timemodified' => 1,
        ]);
    }

    /** Читает зарегистрированный CM с видимостью данного субъекта. */
    private function cm(stdClass $subject): cm_info {
        return get_fast_modinfo($this->course, (int) $subject->id)->get_cm($this->cmid);
    }

    /** Читает текущее правило для субъекта, которым Moodle интересуется в отчёте. */
    private function state(?stdClass $subject = null): int {
        $subject ??= $this->student;
        return (new custom_completion($this->cm($subject), (int) $subject->id))->get_state(self::RULE);
    }

    /** Возвращает именно записанное стандартное состояние Moodle. */
    private function recorded_state(completion_info $completion, cm_info $cm): int {
        return (int) $completion->get_data($cm, false, (int) $this->student->id)->completionstate;
    }

    /** Подключает локальный двойник чтения статусов через контракт существующего компонента Moodle. */
    private function use_speaking_provider(array $reply): speaking_provider {
        $provider = new class implements speaking_provider {
            /** Число запросов браузерного контракта. */
            public static int $calls = 0;

            /** @var array Подтверждение личной сдачи в прежнем формате. */
            public static array $reply = [];

            /** Возвращает подготовленное подтверждение личной сдачи. */
            public function status(array $context, array $tasks, string $purpose): array {
                self::$calls++;
                return [self::$reply];
            }
        };
        $provider::$reply = $reply;
        $classname = 'mod_book\\smoothlingua\\speaking_provider';
        if (!class_exists($classname, false)) {
            class_alias($provider::class, $classname);
        }
        self::assertInstanceOf($classname, $provider);
        set_config('speakingprovider', 'mod_book', 'mod_smoothlingua');
        return $provider;
    }

    /** Устанавливает локальный двойник владельца принятых речевых сдач в изолированном процессе. */
    private function use_local_speaking_submission(): object {
        $local = new class {
            /** @var list<array> Сохранённые речевые факты. */
            public static array $replies = [];

            /** @var list<array> Ключи последнего запроса Moodle completion. */
            public static array $requested = [];

            /** Читает подготовленные локальные факты для проверки их сопоставления. */
            public static function read_accepted(array $keys): array {
                self::$requested = $keys;
                return self::$replies;
            }
        };
        self::assertTrue(class_alias($local::class, speaking_submission::class));
        return $local;
    }
}
