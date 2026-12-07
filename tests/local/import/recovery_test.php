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

namespace mod_smoothlingua\local\import;

use core\context\module;
use core\event\course_module_deleted;
use core_courseformat\formatactions;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\identity;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Проверки повторной уборки после пропущенных событий Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recovery::class)]
final class recovery_test extends \advanced_testcase {
    /** Готовит изолированное окружение с настоящими API курса и событий. */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
    }

    /** До ухода CM сохраняется ключ. После пропущенного события ключ освобождает следующий запуск. */
    public function test_missed_module_event_releases_exact_clean_marker(): void {
        global $DB;
        $this->preventResetByRollback();
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $sourceid = 'Recovery-Урок';
        $lessonid = $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $courseid, 'lessonid' => $lessonid, 'name' => get_string('pluginname', 'mod_smoothlingua'),
            'timecreated' => 1, 'timemodified' => 1,
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $courseid, 'instance' => $instanceid,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($courseid, $cmid, 0);
        $contextid = module::instance($cmid)->id;
        $DB->set_field('smoothlingua', 'deletioncmid', $cmid, ['id' => $instanceid]);
        $this->run_recovery();
        $this->assertSame($cmid, (int) $DB->get_field('smoothlingua', 'deletioncmid', ['id' => $instanceid], MUST_EXIST));
        $this->assertTrue($DB->record_exists('smoothlingua_lesson', ['id' => $lessonid]));

        $sink = $this->redirectEvents();
        try {
            formatactions::cm($courseid)->delete($cmid);
            $events = array_filter($sink->get_events(), static fn ($event): bool =>
                $event instanceof course_module_deleted && (int) $event->objectid === $cmid);
            $this->assertCount(1, $events);
        } finally {
            $sink->close();
            // При новом запуске cron не остаётся процессной блокировки завершившегося запроса Moodle.
            deletion_fence::end_module($courseid, $cmid);
        }
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $cmid]));
        $this->assertFalse($DB->record_exists('context', ['id' => $contextid]));
        $this->assertFalse($DB->record_exists('context', ['contextlevel' => CONTEXT_MODULE, 'instanceid' => $cmid]));
        $this->assertTrue($DB->record_exists('smoothlingua', ['id' => $instanceid, 'deletioncmid' => $cmid]));
        $this->run_recovery();
        $this->assertFalse($DB->record_exists('smoothlingua', ['id' => $instanceid]));
        $this->assertFalse($DB->record_exists('smoothlingua_lesson', ['sourcekey' => identity::lesson_key($sourceid)]));
    }

    /** Независимые ссылки плана сверяются с их владельцами, сохранённый выбор пользователя остаётся действующим. */
    public function test_section_links_are_repaired_independently_on_live_course(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $lost = (int) formatactions::section($courseid)->create()->id;
        $kept = (int) formatactions::section($courseid)->create()->id;
        $oldmapping = $this->mapping($courseid, $lost);
        $livemapping = $this->mapping($courseid, $kept);
        $job = $this->job($courseid, ['phase' => 'planning', 'status' => 'awaitingchoice', 'pendingaction' => 'scope']);
        $lostsection = $this->plan_scope($job, 1, $lost, $livemapping);
        $lostmapping = $this->plan_scope($job, 2, $kept, $oldmapping);
        $DB->set_field('smoothlingua_import', 'choicescopeid', $lostmapping, ['id' => $job]);
        $before = $DB->get_record('smoothlingua_import', ['id' => $job], '*', MUST_EXIST);
        $sink = $this->redirectEvents();
        try {
            $section = get_fast_modinfo($courseid)->get_section_info_by_id($lost);
            $this->assertTrue(formatactions::section($courseid)->delete($section));
        } finally {
            $sink->close();
        }
        $this->assertTrue($DB->record_exists('smoothlingua_scope', ['id' => $oldmapping]));
        $this->run_recovery();
        $this->assertFalse($DB->record_exists('smoothlingua_scope', ['id' => $oldmapping]));
        $this->assertTrue($DB->record_exists('smoothlingua_scope', ['id' => $livemapping, 'sectionid' => $kept]));
        $this->assertTrue($DB->record_exists('course_sections', ['id' => $kept, 'course' => $courseid]));
        $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', [
            'id' => $lostsection, 'scopeid' => $livemapping, 'sectionid' => null,
        ]));
        $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', [
            'id' => $lostmapping, 'scopeid' => null, 'sectionid' => $kept,
        ]));
        $this->assertEquals($before, $DB->get_record('smoothlingua_import', ['id' => $job], '*', MUST_EXIST));
    }

    /** Один sectionid плана служит сигналом даже без постоянного mapping, настроек и удалённого курса. */
    public function test_standalone_plan_section_waits_for_available_budget(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $sectionid = (int) formatactions::section($courseid)->create()->id;
        $job = $this->job($courseid);
        $plan = $this->plan_scope($job, 1, $sectionid);
        $sink = $this->redirectEvents();
        try {
            $section = get_fast_modinfo($courseid)->get_section_info_by_id($sectionid);
            $this->assertTrue(formatactions::section($courseid)->delete($section));
        } finally {
            $sink->close();
        }
        recovery::run(hrtime(true) - 1);
        $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', ['id' => $plan, 'sectionid' => $sectionid]));
        $this->run_recovery();
        $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', ['id' => $plan, 'sectionid' => null]));
        $this->assertTrue($DB->record_exists('smoothlingua_import', ['id' => $job, 'courseid' => $courseid]));
    }

    /** Уже отвязанный журнал очищается порциями и сохраняет существующую физическую связь. */
    public function test_old_terminal_job_detaches_dangling_rows_in_bounded_slices(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $lost = (int) formatactions::section($courseid)->create()->id;
        $kept = (int) formatactions::section($courseid)->create()->id;
        $job = $this->job(null);
        for ($i = 1; $i <= 11; $i++) {
            $this->plan_scope($job, $i, $lost);
        }
        $liveplan = $this->plan_scope($job, 12, $kept);
        $section = get_fast_modinfo($courseid)->get_section_info_by_id($lost);
        $this->assertTrue(formatactions::section($courseid)->delete($section));
        $stale = ['importid' => $job, 'sectionid' => $lost];
        $this->run_recovery();
        $remaining = $DB->count_records('smoothlingua_imp_scope', $stale);
        $this->assertGreaterThanOrEqual(3, $remaining);
        $this->assertLessThan(11, $remaining);
        for ($i = 0; $i < 11 && $DB->record_exists('smoothlingua_imp_scope', $stale); $i++) {
            $this->run_recovery();
        }
        $this->assertSame(11, $DB->count_records('smoothlingua_imp_scope', ['importid' => $job, 'sectionid' => null]));
        $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', ['id' => $liveplan, 'sectionid' => $kept]));
        $this->assertTrue($DB->record_exists('smoothlingua_import', ['id' => $job, 'status' => 'done']));
    }

    /** Занятый первый курс сохраняет свои ссылки, а независимая уборка и очередь порций успевают продолжиться. */
    public function test_busy_first_course_allows_other_repairs_and_due_piece(): void {
        global $DB;
        $this->preventResetByRollback();
        set_config('categorybinenable', 0, 'tool_recyclebin');
        $generator = $this->getDataGenerator();
        $busy = (int) $generator->create_course()->id;
        $second = (int) $generator->create_course()->id;
        $live = (int) $generator->create_course()->id;
        $section = (int) formatactions::section($busy)->create()->id;
        foreach ([$busy, $second, $live] as $courseid) {
            $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $courseid, 'teacherreviewenabled' => 1]);
        }
        $terminal = $this->job($busy);
        $plan = $this->plan_scope($terminal, 1, $section);
        $sink = $this->redirectEvents();
        try {
            foreach ([$busy, $second] as $courseid) {
                try {
                    $this->assertTrue(delete_course($courseid, false, false));
                } finally {
                    deletion_fence::end_course($courseid);
                }
            }
        } finally {
            $sink->close();
        }
        $this->assertTrue($DB->record_exists('smoothlingua_coursecfg', ['courseid' => $second]));
        $active = $this->job($live, [
            'phase' => 'cleaning', 'status' => 'running', 'terminaltarget' => 'failed', 'nextcheck' => 1,
        ]);
        $piece = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $active, 'phase' => 'cleanasset', 'status' => 'running', 'inputoffset' => 17,
            'sortindex' => 1, 'timemodified' => 1,
        ]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $piece, ['id' => $active]);
        $lock = deletion_fence::lock_course($busy, 0, 60);
        $this->assertNotFalse($lock);
        try {
            $this->run_recovery();
            $this->assertTrue($DB->record_exists('smoothlingua_coursecfg', ['courseid' => $busy]));
            $this->assertFalse($DB->record_exists('smoothlingua_coursecfg', ['courseid' => $second]));
            $this->assertTrue($DB->record_exists('smoothlingua_import', ['id' => $terminal, 'courseid' => $busy]));
            $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', ['id' => $plan, 'sectionid' => $section]));
            $this->assertTrue($DB->record_exists('smoothlingua_import', [
                'id' => $active, 'phase' => 'cleaning', 'activepieceid' => $piece, 'terminaltarget' => 'failed',
            ]));
            $retry = $DB->get_record('smoothlingua_imp_piece', ['id' => $piece], '*', MUST_EXIST);
            $this->assertSame('cleanasset', $retry->phase);
            $this->assertSame(17, (int) $retry->inputoffset);
            $this->assertNotNull(queue::find($piece, (int) $retry->taskid));
        } finally {
            $lock->release();
        }
        for ($i = 0; $i < 3; $i++) {
            $this->run_recovery();
        }
        $this->assertFalse($DB->record_exists('smoothlingua_coursecfg', ['courseid' => $busy]));
        $this->assertTrue($DB->record_exists('smoothlingua_imp_scope', ['id' => $plan, 'sectionid' => null]));
        $this->assertTrue($DB->record_exists('smoothlingua_import', ['id' => $terminal, 'courseid' => null, 'status' => 'done']));
        $this->assertTrue($DB->record_exists('smoothlingua_coursecfg', ['courseid' => $live, 'teacherreviewenabled' => 1]));
    }

    /** Запускает рабочую проверку с новым абсолютным дедлайном. */
    private function run_recovery(): void {
        recovery::run(hrtime(true) + 4_000_000_000);
    }

    /** Создаёт строку журнала с подтверждённым завершением либо переданным состоянием исполнения. */
    private function job(?int $courseid, array $fields = []): int {
        global $DB;
        if (!isset($fields['status'])) {
            $fields += ['status' => 'done', 'terminaltarget' => 'done', 'timefinished' => 2, 'timecleaned' => 2];
        }
        return (int) $DB->insert_record('smoothlingua_import', $fields + [
            'courseid' => $courseid, 'userid' => get_admin()->id, 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'recovery.zip', 'zipbytes' => 128, 'phase' => 'cleaning',
            'timecreated' => 1, 'timemodified' => 2,
        ]);
    }

    /** Создаёт одну историческую привязку плана, независимо задавая физический раздел и собственное сопоставление. */
    private function plan_scope(int $job, int $position, int $sectionid, ?int $mapping = null): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $job, 'sortindex' => $position, 'kind' => 'root', 'status' => 'resolved',
            'sectionid' => $sectionid, 'scopeid' => $mapping,
        ]);
    }

    /** Сохраняет постоянное сопоставление для указанного физического раздела. */
    private function mapping(int $courseid, int $sectionid): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_scope', [
            'courseid' => $courseid, 'kind' => 'root', 'sectionid' => $sectionid,
            'sourcetitle' => 'Recovery', 'scopekey' => hash('sha256', "flat\0" . $sectionid),
        ]);
    }
}
