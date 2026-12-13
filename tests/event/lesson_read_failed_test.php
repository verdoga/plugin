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

namespace mod_smoothlingua\event;

use core\context\module;
use core\context\system;
use core\event\base;
use mod_smoothlingua\local\content\identity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет безопасную диагностику чтения в штатном журнале Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(lesson_read_failed::class)]
final class lesson_read_failed_test extends \advanced_testcase {
    /** @var string Общая метка закрытых учебных данных, исходных идентификаторов и параметров запроса. */
    private const string MARKER = 'private-t06-fixture';

    /** @var array<string, string> Допустимый отказ без привязки к ноде. */
    private const array DENIAL = ['action' => 'page', 'category' => 'denied', 'reason' => 'notavailable', 'mode' => 'learner'];

    /** @var module Контекст реального экземпляра SmoothLingua. */
    private module $context;

    /** @var int Постоянный ID ноды в этом уроке. */
    private int $nodeid;

    /** Создаёт курс, экземпляр и ноду с заведомо различимыми закрытыми значениями. */
    protected function setUp(): void {
        parent::setUp();
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $lesson = self::MARKER . '-lesson';
        $node = self::MARKER . '-node';
        $lessonid = $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $course->id, 'sourceid' => $lesson, 'sourcekey' => identity::lesson_key($lesson),
        ]);
        $this->nodeid = (int) $DB->insert_record('smoothlingua_node', [
            'lessonid' => $lessonid, 'sourceid' => $node, 'sourcekey' => hash('sha256', $node),
        ]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $lessonid, 'name' => self::MARKER . '-title',
            'intro' => self::MARKER . '-answer', 'introformat' => FORMAT_PLAIN, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $cmid = add_course_module((object) [
            'course' => $course->id, 'instance' => $instanceid,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($course, $cmid, 0, null, 'smoothlingua');
        $this->context = module::instance($cmid);
    }

    /** Проверяет время, инициатора, область и полный набор полей после записи и восстановления стандартным журналом. */
    public function test_native_log_preserves_only_the_safe_outcome(): void {
        $this->preventResetByRollback();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        $store = get_log_manager(true)->get_readers()['logstore_standard'];
        $courseid = (int) $this->context->get_course_context()->instanceid;
        $actors = [];
        foreach (['learner' => 'student', 'staff' => 'editingteacher'] as $mode => $role) {
            $actors[$mode] = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($actors[$mode]->id, $courseid, $role);
        }

        $cases = [
            ['page', 'denied', 'notavailable', 'learner', false],
            ['page', 'denied', 'unpublished', 'staff', false],
            ['page', 'operationfailure', 'changed', 'learner', false],
            ['card', 'contentreadfailure', 'invalidcontent', 'staff', true],
            ['assignment', 'operationfailure', 'providerunavailable', 'learner', true],
            ['speaking', 'operationfailure', 'providererror', 'staff', true],
            ['card', 'contentreadfailure', 'invalidwidget', 'learner', true],
            ['file', 'contentreadfailure', 'fileunavailable', 'staff', true],
        ];
        $get = $_GET;
        $request = $_REQUEST;
        $parameters = ['show' => self::MARKER . '-show', 'sesskey' => self::MARKER . '-secret'];
        try {
            $_GET = $parameters + $_GET;
            $_REQUEST = $parameters + $_REQUEST;
            $earliest = time();
            $expected = [];
            foreach ($cases as [$action, $category, $reason, $mode, $withnode]) {
                $this->setUser($actors[$mode]);
                $other = compact('action', 'category', 'reason', 'mode');
                if ($withnode) {
                    $other['nodeid'] = $this->nodeid;
                }
                lesson_read_failed::create(['context' => $this->context, 'other' => $other])->trigger();
                $expected[] = $other;
            }
            $latest = time();
            $events = array_values($store->get_events_select('eventname = ?', ['\\' . lesson_read_failed::class], 'id ASC', 0, 0));
            self::assertCount(count($expected), $events);
            foreach ($events as $index => $event) {
                $other = $expected[$index];
                $this->assert_log_record($event, $other, (int) $actors[$other['mode']]->id, $courseid);
                self::assertGreaterThanOrEqual($earliest, (int) $event->timecreated);
                self::assertLessThanOrEqual($latest, (int) $event->timecreated);
            }
        } finally {
            $_GET = $get;
            $_REQUEST = $request;
        }
    }

    /**
     * Сравнивает прочитанное из журнала событие с действовавшими в момент записи условиями.
     *
     * @param base $event Событие из штатного хранилища Moodle.
     * @param array<string, string|int> $expected Безопасные поля конкретного исхода.
     * @param int $actorid Пользователь сессии, в которой создано событие.
     * @param int $courseid Курс экземпляра модуля.
     */
    private function assert_log_record(base $event, array $expected, int $actorid, int $courseid): void {
        self::assertInstanceOf(lesson_read_failed::class, $event);
        self::assertSame('r', $event->crud);
        self::assertSame(base::LEVEL_OTHER, (int) $event->edulevel);
        self::assertSame($actorid, (int) $event->userid);
        self::assertSame($courseid, (int) $event->courseid);
        self::assertSame((int) $this->context->id, (int) $event->contextid);
        self::assertSame(CONTEXT_MODULE, (int) $event->contextlevel);
        self::assertSame((int) $this->context->instanceid, (int) $event->contextinstanceid);
        $other = $event->other;
        ksort($expected);
        ksort($other);
        self::assertSame($expected, $other);
        $description = $event->get_description();
        self::assertIsString($description);
        self::assertNotSame('', trim($description));
        self::assertStringNotContainsString(self::MARKER, $description);
        self::assertStringNotContainsString(self::MARKER, json_encode($event->get_data(), JSON_THROW_ON_ERROR));
    }

    /** Проверяет, что журнал показывает имя из английского языкового пакета компонента. */
    public function test_name_is_localised(): void {
        $name = lesson_read_failed::get_name();
        self::assertNotSame('', trim($name));
        self::assertContains($name, get_string_manager()->load_component_strings('mod_smoothlingua', 'en'));
    }

    /** @return iterable<string, array{mixed}> Недопустимые или избыточные данные исхода. */
    public static function invalid_outcomes(): iterable {
        yield 'missing outcome' => [null];
        yield 'scalar outcome' => ['denied'];
        foreach (self::DENIAL as $key => $value) {
            $missing = self::DENIAL;
            unset($missing[$key]);
            yield 'missing ' . $key => [$missing];
            yield 'unknown ' . $key => [array_replace(self::DENIAL, [$key => self::MARKER])];
            yield 'non-scalar ' . $key => [array_replace(self::DENIAL, [$key => [$value]])];
        }
        foreach ([0, -1, '12', 1.5, true, null, ['id' => 12]] as $index => $nodeid) {
            yield 'invalid nodeid ' . $index => [self::DENIAL + ['nodeid' => $nodeid]];
        }
        foreach (['sourceid', 'content', 'answer', 'path', 'url', 'show', 'result', 'sesskey', 'userid'] as $key) {
            yield 'extra ' . $key => [self::DENIAL + [$key => self::MARKER]];
        }
    }

    /** Отбрасывает недопустимые поля до передачи в штатный журнал. */
    #[DataProvider('invalid_outcomes')]
    public function test_invalid_outcome_is_rejected(mixed $other): void {
        $this->expectException(\moodle_exception::class);
        lesson_read_failed::create(['context' => $this->context, 'other' => $other])->trigger();
    }

    /** @return array<string, array{string}> Области, в которых запрос нельзя связать с конкретным экземпляром. */
    public static function broad_contexts(): array {
        return ['course' => ['course'], 'system' => ['system']];
    }

    /** Событие плеера требует контекст отдельного элемента. */
    #[DataProvider('broad_contexts')]
    public function test_module_context_is_required(string $level): void {
        $context = $level === 'course' ? $this->context->get_course_context() : system::instance();
        $this->expectException(\moodle_exception::class);
        lesson_read_failed::create(['context' => $context, 'other' => self::DENIAL])->trigger();
    }
}
