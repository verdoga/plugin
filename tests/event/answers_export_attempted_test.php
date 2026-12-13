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
use core\event\base;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет состав, контекст и восстановление штатного события экспорта.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(answers_export_attempted::class)]
final class answers_export_attempted_test extends \advanced_testcase {
    /** @var array Безопасное исходное событие известного элемента курса. */
    private const array STARTED = ['scope' => 'task', 'blocks' => 0, 'result' => 'started'];

    /** @var module Контекст экземпляра Moodle. */
    private module $context;

    /** @var int ID экземпляра модуля. */
    private int $instanceid;

    /** @var int ID стабильного урока. */
    private int $lessonid;

    /** @var int ID допущенной ноды. */
    private int $nodeid;

    /** @var int ID текущего учащегося. */
    private int $studentid;

    /** Создаёт учебный элемент и активного учащегося для проверки контекста записи. */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_user();
        $this->studentid = (int) $student->id;
        $generator->enrol_user($this->studentid, $course->id, 'student');
        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $course->id, 'sourceid' => 'export-lesson', 'sourcekey' => hash('sha256', 'export-lesson'),
        ]);
        $this->nodeid = (int) $DB->insert_record('smoothlingua_node', [
            'lessonid' => $this->lessonid, 'sourceid' => 'export-field', 'sourcekey' => hash('sha256', 'export-field'),
        ]);
        $this->instanceid = (int) $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $this->lessonid, 'name' => 'Export event',
            'intro' => '', 'introformat' => FORMAT_PLAIN, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $cmid = add_course_module((object) [
            'course' => $course->id, 'instance' => $this->instanceid, 'visible' => 1,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($course, $cmid, 0, null, 'smoothlingua');
        $this->context = module::instance($cmid);
        $this->setUser($student);
    }

    /** События Core оставляют только проверенные поля результата, актор и курс берутся из контекста. */
    public function test_only_allowed_export_outcomes_are_emitted(): void {
        $expected = [
            self::STARTED,
            ['scope' => 'task', 'blocks' => 1, 'result' => 'delivered', 'lessonid' => $this->lessonid, 'nodeid' => $this->nodeid],
            ['scope' => 'lesson', 'blocks' => 2, 'result' => 'delivered', 'lessonid' => $this->lessonid],
            ['scope' => 'lesson', 'blocks' => 0, 'result' => 'empty', 'lessonid' => $this->lessonid],
            ['scope' => 'unknown', 'blocks' => 0, 'result' => 'invalid'],
            ['scope' => 'task', 'blocks' => 0, 'result' => 'denied'],
            ['scope' => 'lesson', 'blocks' => 0, 'result' => 'stale'],
            ['scope' => 'task', 'blocks' => 0, 'result' => 'failed'],
        ];
        $sink = $this->redirectEvents();
        foreach ($expected as $other) {
            $this->event($other)->trigger();
        }
        $events = $sink->get_events();
        $sink->close();
        self::assertCount(count($expected), $events);
        foreach ($events as $index => $event) {
            self::assertInstanceOf(answers_export_attempted::class, $event);
            $this->assert_event($event, $expected[$index]);
        }
    }

    /** Сопоставляет публичные свойства журнала с подтверждёнными идентификаторами. */
    private function assert_event(answers_export_attempted $event, array $expected): void {
        self::assertSame('r', $event->crud);
        self::assertSame(base::LEVEL_OTHER, $event->edulevel);
        self::assertSame('smoothlingua', $event->objecttable);
        self::assertSame($this->instanceid, $event->objectid);
        self::assertSame($this->studentid, (int) $event->userid);
        self::assertSame((int) $this->context->id, (int) $event->contextid);
        self::assertSame((int) $this->context->get_course_context()->instanceid, (int) $event->courseid);
        self::assertNull($event->relateduserid);
        $other = $event->other;
        ksort($expected);
        ksort($other);
        self::assertSame($expected, $other);
        self::assertSame(
            (new \moodle_url('/mod/smoothlingua/view.php', ['id' => $this->context->instanceid]))->out(false),
            $event->get_url()->out(false),
        );
    }

    /** Moodle восстанавливает ID через ожидаемые таблицы. */
    public function test_export_event_declares_restore_mappings(): void {
        self::assertSame(['db' => 'smoothlingua', 'restore' => 'smoothlingua'], answers_export_attempted::get_objectid_mapping());
        $other = answers_export_attempted::get_other_mapping();
        self::assertCount(2, $other);
        self::assertSame(['db' => 'smoothlingua_lesson', 'restore' => 'smoothlingua_lesson'], $other['lessonid']);
        self::assertSame(['db' => 'smoothlingua_node', 'restore' => 'smoothlingua_node'], $other['nodeid']);
    }

    /** @return iterable<string, array{mixed}> Пропуски, неизвестные поля и недопустимые сочетания исхода. */
    public static function invalid_outcomes(): iterable {
        foreach (self::STARTED as $field => $value) {
            $missing = self::STARTED;
            unset($missing[$field]);
            yield 'missing ' . $field => [$missing];
            yield 'non-scalar ' . $field => [array_replace(self::STARTED, [$field => [$value]])];
        }
        foreach (['answer', 'text', 'url', 'viewnonce', 'userid', 'attemptid', 'trace', 'assignment'] as $field) {
            yield 'extra ' . $field => [self::STARTED + [$field => 'PRIVATE-EXPORT-VALUE']];
        }
        yield 'invalid scope' => [['scope' => 'other'] + self::STARTED];
        yield 'unknown successful scope' => [['scope' => 'unknown', 'result' => 'delivered', 'blocks' => 1]];
        yield 'invalid result' => [['result' => 'saved'] + self::STARTED];
        yield 'negative count' => [['blocks' => -1] + self::STARTED];
        yield 'string count' => [['blocks' => '0'] + self::STARTED];
        yield 'count without delivery' => [['blocks' => 1] + self::STARTED];
        yield 'node on lesson scope' => [['scope' => 'lesson', 'nodeid' => 1] + self::STARTED];
        yield 'negative lessonid' => [self::STARTED + ['lessonid' => -1]];
        yield 'string nodeid' => [self::STARTED + ['nodeid' => '14']];
    }

    /** Выгружаемый текст и другие недопустимые поля не проходят проверку события. */
    #[DataProvider('invalid_outcomes')]
    public function test_invalid_event_payload_is_rejected(mixed $other): void {
        $this->expectException(\moodle_exception::class);
        $this->event($other)->trigger();
    }

    /** Курс без контекста конкретного модуля не становится областью события. */
    public function test_export_event_requires_module_context(): void {
        $this->expectException(\moodle_exception::class);
        answers_export_attempted::create([
            'objectid' => $this->instanceid, 'context' => $this->context->get_course_context(), 'other' => self::STARTED,
        ])->trigger();
    }

    /** Возвращает событие отдельного экземпляра модуля. */
    private function event(mixed $other): answers_export_attempted {
        return answers_export_attempted::create([
            'objectid' => $this->instanceid, 'context' => $this->context, 'other' => $other,
        ]);
    }
}
