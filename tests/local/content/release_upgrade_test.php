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

namespace mod_smoothlingua\local\content;

use advanced_testcase;
use core\plugin_manager;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Проверяет версию и совместимость установленной схемы SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class release_upgrade_test extends advanced_testcase {
    /** Moodle регистрирует новую версию установленной схемы. */
    public function test_installed_schema_version_advances_past_release_020(): void {
        $plugin = plugin_manager::instance()->get_plugin_info('mod_smoothlingua');

        self::assertNotNull($plugin);
        self::assertGreaterThan(2026120702, (int) $plugin->versiondb);
        self::assertSame((int) $plugin->versiondisk, (int) $plugin->versiondb);
    }

    /** Прямые вставки используют нативные значения по умолчанию для формата и выполнения. */
    public function test_native_defaults_apply_to_new_content_and_activity(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $lessonid = $this->create_lesson((int) $course->id);
        $content = [
            'lessonid' => $lessonid, 'formatversion' => '1.0', 'title' => $course->fullname,
            'linecount' => 1, 'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ];
        $oldid = $DB->insert_record('smoothlingua_content', ['version' => 1, 'renderformat' => 'legacy'] + $content);
        $contentid = $DB->insert_record('smoothlingua_content', ['version' => 2] + $content);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $lessonid, 'name' => $course->fullname,
            'timecreated' => $course->timecreated, 'timemodified' => $course->timecreated,
        ]);
        self::assertSame('multifill', $DB->get_field('smoothlingua_content', 'renderformat', ['id' => $contentid], MUST_EXIST));
        self::assertContains($DB->get_field('smoothlingua', 'completionalltasks', ['id' => $instanceid], MUST_EXIST), [0, '0']);
        self::assertSame('legacy', $DB->get_field('smoothlingua_content', 'renderformat', ['id' => $oldid], MUST_EXIST));
    }

    /** Старые строки без метаданных сосуществуют с текущими результатами и ключами повтора. */
    public function test_native_history_columns_preserve_old_and_current_attempts(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_user();
        $lessonid = $this->create_lesson((int) $course->id);
        $sourceid = 'exercise-' . $lessonid;
        $nodeid = $DB->insert_record('smoothlingua_node', [
            'lessonid' => $lessonid, 'sourceid' => $sourceid, 'sourcekey' => hash('sha256', $sourceid),
        ]);
        $time = (int) $course->timecreated;
        $attempt = ['nodeid' => $nodeid, 'userid' => $student->id, 'timecreated' => $time, 'timemodified' => $time];
        $oldattemptid = $DB->insert_record('smoothlingua_attempt', $attempt + ['attemptno' => 1, 'timesubmitted' => $time]);
        $steps = ['route' => [], 'steps' => []];
        $submissionkey = substr(hash('sha256', $sourceid), 0, 32);
        $submissionhash = hash('sha256', $student->id . ':' . $sourceid);
        $currentattemptid = $DB->insert_record('smoothlingua_attempt', $attempt + [
            'attemptno' => 2, 'timesubmitted' => $time + 1, 'contentversion' => 2,
            'steps' => json_encode($steps, JSON_THROW_ON_ERROR), 'submissionkey' => $submissionkey,
            'submissionhash' => $submissionhash,
        ]);
        $response = ['nodeid' => $nodeid, 'inputkind' => 'multifill', 'timecreated' => $time, 'timemodified' => $time];
        $oldresponseid = $DB->insert_record('smoothlingua_response', $response + ['attemptid' => $oldattemptid]);
        $feedback = ['marks' => [['scope' => 'field', 'inputindex' => 1, 'choiceindex' => null, 'mark' => 'missing']]];
        $currentresponseid = $DB->insert_record('smoothlingua_response', $response + [
            'attemptid' => $currentattemptid, 'correctunits' => 0, 'totalunits' => 1, 'timechecked' => $time + 1,
            'feedback' => json_encode($feedback, JSON_THROW_ON_ERROR),
        ]);

        $oldattempt = $DB->get_record('smoothlingua_attempt', ['id' => $oldattemptid], '*', MUST_EXIST);
        $oldresponse = $DB->get_record('smoothlingua_response', ['id' => $oldresponseid], '*', MUST_EXIST);
        foreach (['contentversion', 'steps', 'submissionkey', 'submissionhash'] as $field) {
            self::assertNull($oldattempt->{$field}, $field);
        }
        foreach (['correctunits', 'totalunits', 'timechecked', 'feedback'] as $field) {
            self::assertNull($oldresponse->{$field}, $field);
        }

        $currentattempt = $DB->get_record('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $student->id, 'submissionkey' => $submissionkey,
        ], '*', MUST_EXIST);
        $currentresponse = $DB->get_record('smoothlingua_response', ['id' => $currentresponseid], '*', MUST_EXIST);
        self::assertSame((int) $currentattemptid, (int) $currentattempt->id);
        self::assertSame($submissionhash, $currentattempt->submissionhash);
        self::assertSame(2, (int) $currentattempt->contentversion);
        self::assertSame($steps, json_decode($currentattempt->steps, true, flags: JSON_THROW_ON_ERROR));
        self::assertContains($currentresponse->correctunits, [0, '0']);
        self::assertSame(1, (int) $currentresponse->totalunits);
        self::assertSame($time + 1, (int) $currentresponse->timechecked);
        self::assertSame($feedback, json_decode($currentresponse->feedback, true, flags: JSON_THROW_ON_ERROR));
    }

    /** Создаёт постоянную идентичность урока в курсе Moodle. */
    private function create_lesson(int $courseid): int {
        global $DB;

        $sourceid = 'lesson-' . $courseid;
        return (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourceid' => $sourceid, 'sourcekey' => hash('sha256', $sourceid),
        ]);
    }
}
