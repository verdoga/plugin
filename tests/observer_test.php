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

namespace mod_smoothlingua;

use core\event\course_module_deleted;
use core\event\manager;
use core_courseformat\formatactions;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\identity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * Проверки событий Moodle на границах удаления элемента, размещения и курса.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(observer::class)]
final class observer_test extends \advanced_testcase {
    /** Отключает архивирование в тестах внешней транзакции, чтобы не выполнять DDL создания архива. */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
        set_config('coursebinenable', 0, 'tool_recyclebin');
        set_config('categorybinenable', 0, 'tool_recyclebin');
    }

    /** Проверяет фактические регистрации компонента после загрузки менеджером событий. */
    public function test_deletion_observers_are_external_and_callable(): void {
        $registrations = manager::get_all_observers();
        foreach (['course_deleted', 'course_section_deleted', 'course_module_deleted', 'course_content_deleted'] as $name) {
            $entries = array_values(array_filter(
                $registrations['\\core\\event\\' . $name] ?? [],
                static fn(stdClass $entry): bool => $entry->plugintype === 'mod' && $entry->plugin === 'smoothlingua',
            ));
            $this->assertCount(1, $entries, $name);
            $this->assertFalse($entries[0]->internal, $name);
            $this->assertSame(observer::class . '::' . $name, ltrim($entries[0]->callable, '\\'));
            $this->assertIsCallable($entries[0]->callable);
        }
    }

    /** Создаёт опубликованную ревизию без журнала и размещает экземпляр штатными API Moodle. */
    private function published(stdClass $course, stdClass $section, string $sourceid, ?int $scopeid = null): stdClass {
        global $DB;

        $lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $course->id, 'scopeid' => $scopeid, 'sourceid' => $sourceid,
            'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $lessonid, 'version' => 1, 'formatversion' => '1.0', 'renderformat' => 'multifill',
            'title' => $sourceid, 'linecount' => 1, 'sourcecreatedat' => '2025-03-02T03:04:05Z', 'status' => 'published',
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $lessonid]);
        $DB->insert_record('smoothlingua_page', [
            'contentid' => $contentid, 'sourceid' => 'page', 'sourcekey' => hash('sha256', 'page'), 'sortindex' => 0,
        ]);
        $instanceid = (int) $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $lessonid, 'name' => $sourceid, 'intro' => $sourceid,
            'introformat' => FORMAT_HTML, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $course->id, 'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
            'instance' => $instanceid, 'section' => $section->id,
        ]);
        course_add_cm_to_section($course, $cmid, $section->section, null, 'smoothlingua');
        $context = \context_module::instance($cmid);
        $file = get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_smoothlingua', 'filearea' => 'intro',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'shared.txt',
        ], 'Shared lesson bytes');
        $fileid = (int) $file->get_id();
        return (object) compact('cmid', 'instanceid', 'lessonid', 'contentid', 'context', 'fileid');
    }

    /** Проверяет оба доказательства исчезновения Core и оставшуюся запись для postcommit. */
    private function assert_pending_release(stdClass $lesson): void {
        global $DB;

        $this->assertFalse($DB->record_exists('course_modules', ['id' => $lesson->cmid]));
        $this->assertFalse($DB->record_exists('context', ['contextlevel' => CONTEXT_MODULE, 'instanceid' => $lesson->cmid]));
        $marker = $DB->get_field('smoothlingua', 'deletioncmid', ['id' => $lesson->instanceid], MUST_EXIST);
        $this->assertEquals($lesson->cmid, $marker);
        $this->assertTrue($DB->record_exists('smoothlingua_lesson', ['id' => $lesson->lessonid]));
    }

    /** Проверяет освобождение ровно того экземпляра и глобального ключа, которые удалил Core. */
    private function assert_released(stdClass $lesson): void {
        global $DB;

        $this->assertFalse($DB->record_exists('smoothlingua', ['id' => $lesson->instanceid]));
        $this->assertFalse($DB->record_exists('smoothlingua_lesson', ['id' => $lesson->lessonid]));
    }

    /** Core удаляет активность с повреждённой меткой формата при выключенной корзине. */
    public function test_unsupported_publication_can_be_deleted_without_recycle_bin(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $lesson = $this->published($course, course_create_section($course), 'Damaged activity');
        $DB->set_field('smoothlingua_content', 'renderformat', 'invalid-format', [
            'id' => $lesson->contentid, 'lessonid' => $lesson->lessonid,
        ]);
        formatactions::cm($course)->delete($lesson->cmid);
        $this->assert_released($lesson);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $lesson->cmid]));
    }

    /** Оба исхода настоящей внешней транзакции удаления. */
    public static function transaction_outcomes(): array {
        return ['commit' => [true], 'rollback' => [false]];
    }

    /** Внешний commit доставляет событие, а rollback возвращает исходную публикацию и допускает новый native delete. */
    #[DataProvider('transaction_outcomes')]
    public function test_module_observer_follows_outer_transaction(bool $commit): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $lesson = $this->published($course, course_create_section($course), 'Outer transaction');
        $transaction = $DB->start_delegated_transaction();
        formatactions::cm($course)->delete($lesson->cmid);
        $this->assert_pending_release($lesson);
        if ($commit) {
            $transaction->allow_commit();
        } else {
            $rollback = new \RuntimeException('rollback');
            try {
                $transaction->rollback($rollback);
            } catch (\RuntimeException $exception) {
                $this->assertSame($rollback, $exception);
            }
            $instanceid = $DB->get_field('course_modules', 'instance', ['id' => $lesson->cmid], MUST_EXIST);
            $this->assertEquals($lesson->instanceid, $instanceid);
            $this->assertNull($DB->get_field('smoothlingua', 'deletioncmid', ['id' => $lesson->instanceid], MUST_EXIST));
            $file = get_file_storage()->get_file($lesson->context->id, 'mod_smoothlingua', 'intro', 0, '/', 'shared.txt');
            $this->assertNotFalse($file);
            $this->assertSame($lesson->fileid, (int) $file->get_id());
            $this->assertEquals(1, $DB->count_records('files', ['contenthash' => $file->get_contenthash()]));
            // После удаления последней ссылки штатное копирование File API восстанавливает байты для обычного чтения.
            $temppath = $file->copy_content_to_temp();
            $this->assertNotFalse($temppath);
            try {
                $this->assertSame('Shared lesson bytes', file_get_contents($temppath));
            } finally {
                unlink($temppath);
            }
            $this->assert_publication_survives($lesson);
            formatactions::cm($course)->delete($lesson->cmid);
        }
        $this->assert_released($lesson);
        $lock = deletion_fence::lock_course((int) $course->id, 0, 60);
        $this->assertNotFalse($lock);
        $lock->release();
    }

    /** Неполные и чужие снимки не завершают удаление даже при доказанном отсутствии CM и контекста. */
    public function test_only_matching_native_module_snapshot_releases_the_deleted_instance(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $section = course_create_section($course);
        $target = $this->published($course, $section, 'Target');
        $other = $this->published($course, $section, 'Neighbour');
        $cm = $DB->get_record('course_modules', ['id' => $target->cmid], '*', MUST_EXIST);
        $data = [
            'context' => $target->context, 'objectid' => $cm->id,
            'other' => ['modulename' => 'smoothlingua', 'instanceid' => $target->instanceid],
        ];
        $wrongmodule = $DB->get_field('modules', 'id', ['name' => 'page'], MUST_EXIST);
        $invalid = [
            'missing snapshot' => [$data, null],
            'snapshot instance' => [$data, ['instance' => $other->instanceid]],
            'snapshot module type' => [$data, ['module' => $wrongmodule]],
            'snapshot course' => [$data, ['course' => SITEID]],
            'event context' => [array_replace($data, ['context' => $other->context]), []],
            'event instance' => [array_replace_recursive($data, ['other' => ['instanceid' => $other->instanceid]]), []],
            'event module' => [array_replace_recursive($data, ['other' => ['modulename' => 'page']]), []],
        ];
        $candidates = [];
        foreach ($invalid as $name => [$fields, $changes]) {
            $candidate = course_module_deleted::create($fields);
            if ($changes !== null) {
                $candidate->add_record_snapshot('course_modules', (object) array_replace((array) $cm, $changes));
            }
            $candidates[$name] = $candidate;
        }

        // Перехватываем только эту доставку, чтобы проверить настоящую запись между callback и наблюдателем.
        $sink = $this->redirectEvents();
        try {
            formatactions::cm($course)->delete($target->cmid);
        } finally {
            $sink->close();
        }
        $events = array_values(array_filter(
            $sink->get_events(),
            static fn(\core\event\base $event): bool => $event instanceof course_module_deleted,
        ));
        $this->assertCount(1, $events);
        try {
            foreach ($candidates as $name => $candidate) {
                observer::course_module_deleted($candidate);
                $this->assert_pending_release($target);
                $lock = deletion_fence::lock_course((int) $course->id, 0, 60);
                if ($lock !== false) {
                    $lock->release();
                    $this->fail($name);
                }
            }
        } finally {
            observer::course_module_deleted($events[0]);
        }
        $this->assert_released($target);
        observer::course_module_deleted($events[0]);
        $this->assert_publication_survives($other);
    }

    /** Проверяет сохранение публикуемой ревизии и чтение файла по исходному контексту после commit/rollback. */
    private function assert_publication_survives(stdClass $lesson): void {
        global $DB;

        $current = $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $lesson->lessonid], MUST_EXIST);
        $this->assertEquals($lesson->contentid, $current);
        $sourceid = $DB->get_field('smoothlingua_page', 'sourceid', ['contentid' => $lesson->contentid], MUST_EXIST);
        $this->assertSame('page', $sourceid);
        $file = get_file_storage()->get_file($lesson->context->id, 'mod_smoothlingua', 'intro', 0, '/', 'shared.txt');
        $this->assertNotFalse($file);
        $this->assertSame('Shared lesson bytes', $file->get_content());
    }

    /** Удаление содержимого живого курса освобождает все его экземпляры. Настройки ждут удаления самого курса. */
    public function test_bulk_content_event_and_course_event_have_distinct_ownership(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $other = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $section = course_create_section($course);
        $first = $this->published($course, $section, 'Bulk one');
        $second = $this->published($course, $section, 'Bulk two');
        $survivor = $this->published($other, course_create_section($other), 'Other course');
        foreach ([$course, $other] as $owner) {
            $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $owner->id, 'peerreviewenabled' => 1]);
        }
        $this->assertTrue(remove_course_contents($course->id, false, null, false));
        $this->assert_released($first);
        $this->assert_released($second);
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
        $this->assertTrue($DB->record_exists('smoothlingua_coursecfg', ['courseid' => $course->id, 'peerreviewenabled' => 1]));

        $this->assertTrue(delete_course($course, false, false));
        $this->assertFalse($DB->record_exists('smoothlingua_coursecfg', ['courseid' => $course->id]));
        $this->assertTrue($DB->record_exists('smoothlingua_coursecfg', ['courseid' => $other->id, 'peerreviewenabled' => 1]));
        $this->assert_publication_survives($survivor);
    }

    /** Создаёт постоянную привязку для обычного раздела. */
    private function unit_mapping(int $courseid, int $sectionid, string $title): int {
        global $DB;

        return (int) $DB->insert_record('smoothlingua_scope', [
            'courseid' => $courseid, 'sectionid' => $sectionid, 'kind' => 'unit',
            'sourcetitle' => $title, 'scopekey' => hash('sha256', "unit\0" . $title),
        ]);
    }

    /**
     * Записывает обе ссылки на размещение независимо от текущего состояния их владельцев.
     *
     * @param int $courseid Владелец журнала.
     * @param list<array{0: int|null, 1: int|string|null}> $references Пары привязки и физического раздела.
     * @return list<int> ID созданных строк в порядке исходных пар.
     */
    private function plan(int $courseid, array $references): array {
        global $DB, $USER;

        $jobid = (int) $DB->insert_record('smoothlingua_import', [
            'courseid' => $courseid, 'userid' => $USER->id, 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'observed.zip', 'zipbytes' => 100, 'mode' => 'add', 'phase' => 'cleaning',
            'status' => 'done', 'terminaltarget' => 'done',
            'timefinished' => time(), 'timecleaned' => time(), 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $ids = [];
        foreach ($references as $sortindex => [$scopeid, $sectionid]) {
            $ids[] = (int) $DB->insert_record('smoothlingua_imp_scope', [
                'importid' => $jobid, 'kind' => 'unit', 'sortindex' => $sortindex, 'status' => 'resolved',
                'scopeid' => $scopeid, 'sectionid' => $sectionid,
            ]);
        }
        return $ids;
    }

    /** Сравнивает обе независимые ссылки, включая SQL NULL и само наличие строки журнала. */
    private function assert_plan_links(int $id, ?int $scopeid, ?int $sectionid): void {
        global $DB;

        $row = $DB->get_record('smoothlingua_imp_scope', ['id' => $id], 'scopeid,sectionid', MUST_EXIST);
        $this->assertSame($scopeid, $row->scopeid === null ? null : (int) $row->scopeid);
        $this->assertSame($sectionid, $row->sectionid === null ? null : (int) $row->sectionid);
    }

    /** Перенос урока сохраняет попытку и файл, а событие исходного раздела отвязывает только старые ссылки. */
    public function test_section_deletion_after_native_move_repairs_each_plan_field(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $former = course_create_section($course);
        $kept = course_create_section($course);
        $oldmap = $this->unit_mapping((int) $course->id, (int) $former->id, 'Former');
        $livemap = $this->unit_mapping((int) $course->id, (int) $kept->id, 'Kept');
        $moved = $this->published($course, $former, 'Moved lesson', $oldmap);
        $deleted = $this->published($course, $former, 'Deleted lesson', $oldmap);
        $attemptid = $this->historical_attempt($moved->lessonid);
        [$both, $scopeonly, $sectiononly, $unchanged] = $this->plan((int) $course->id, [
            [$oldmap, $former->id], [$oldmap, $kept->id], [$livemap, $former->id], [$livemap, $kept->id],
        ]);

        $this->assertTrue(formatactions::cm($course)->move_end_section($moved->cmid, (int) $kept->id));
        $this->assertTrue(course_delete_section($course, $former));
        $this->assert_released($deleted);
        $this->assertFalse($DB->record_exists('smoothlingua_scope', ['id' => $oldmap]));
        $this->assertTrue($DB->record_exists('smoothlingua_scope', ['id' => $livemap, 'sectionid' => $kept->id]));
        $this->assertNull($DB->get_field('smoothlingua_lesson', 'scopeid', ['id' => $moved->lessonid], MUST_EXIST));
        $this->assertEquals($kept->id, $DB->get_field('course_modules', 'section', ['id' => $moved->cmid], MUST_EXIST));
        $this->assertTrue($DB->record_exists('smoothlingua_attempt', ['id' => $attemptid, 'iscomplete' => 1]));
        $this->assert_publication_survives($moved);
        $this->assert_plan_links($both, null, null);
        $this->assert_plan_links($scopeonly, null, (int) $kept->id);
        $this->assert_plan_links($sectiononly, $livemap, null);
        $this->assert_plan_links($unchanged, $livemap, (int) $kept->id);
    }

    /** Сохраняет историю узла, которого уже нет в текущей ревизии. */
    private function historical_attempt(int $lessonid): int {
        global $DB;

        $student = $this->getDataGenerator()->create_user();
        $nodeid = $DB->insert_record('smoothlingua_node', [
            'lessonid' => $lessonid, 'sourceid' => 'history', 'sourcekey' => hash('sha256', 'history'),
        ]);
        return (int) $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $student->id, 'attemptno' => 1, 'iscomplete' => 1,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /** Живой подраздел с новым физическим родителем сохраняет CM и плановый sectionid после удаления прежнего родителя. */
    public function test_moved_subsection_survives_deletion_of_its_mapped_parent(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $former = course_create_section($course);
        $kept = course_create_section($course);
        $parent = $this->unit_mapping((int) $course->id, (int) $former->id, 'Parent');
        $sub = $this->getDataGenerator()->create_module('subsection', ['course' => $course->id, 'section' => $former->section]);
        $delegated = $DB->get_record('course_sections', ['component' => 'mod_subsection', 'itemid' => $sub->id], '*', MUST_EXIST);
        $child = (int) $DB->insert_record('smoothlingua_scope', [
            'courseid' => $course->id, 'sectionid' => $delegated->id, 'parentid' => $parent,
            'kind' => 'section', 'sourcetitle' => $sub->name,
            'scopekey' => hash('sha256', "section\0" . $former->id . "\0" . $sub->name),
        ]);
        $lesson = $this->published($course, $delegated, 'Nested lesson', $child);
        [$planid] = $this->plan((int) $course->id, [[$child, $delegated->id]]);
        $this->assertEquals($former->id, $DB->get_field('course_modules', 'section', ['id' => $sub->cmid], MUST_EXIST));
        $this->assertTrue(formatactions::cm($course)->move_end_section((int) $sub->cmid, (int) $kept->id));
        $this->assertTrue(course_delete_section($course, $former));
        $this->assertTrue($DB->record_exists('course_sections', ['id' => $delegated->id, 'itemid' => $sub->id]));
        $this->assertEquals($kept->id, $DB->get_field('course_modules', 'section', ['id' => $sub->cmid], MUST_EXIST));
        $this->assertEquals($delegated->id, $DB->get_field('course_modules', 'section', ['id' => $lesson->cmid], MUST_EXIST));
        $this->assertFalse($DB->record_exists('smoothlingua_scope', ['id' => $child]));
        $this->assertFalse($DB->record_exists('smoothlingua_scope', ['id' => $parent]));
        $this->assert_plan_links($planid, null, (int) $delegated->id);
        $this->assertNull($DB->get_field('smoothlingua_lesson', 'scopeid', ['id' => $lesson->lessonid], MUST_EXIST));
        $this->assert_publication_survives($lesson);
    }

    /** Чужой физический ID в привязке курса не разрешает трогать настоящий раздел и его действующие записи владельца. */
    public function test_repair_rejects_foreign_section_but_preserves_its_owner(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $other = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $section = course_create_section($other);
        $owner = $this->unit_mapping((int) $other->id, (int) $section->id, 'Owner');
        $wrong = $this->unit_mapping((int) $course->id, (int) $section->id, 'Wrong owner');
        $lesson = $this->published($other, $section, 'Owned lesson', $owner);
        [$affected] = $this->plan((int) $course->id, [[$wrong, $section->id]]);
        [$untouched] = $this->plan((int) $other->id, [[$owner, $section->id]]);

        observer::repair_course_links((int) $course->id, 8);
        $this->assertFalse($DB->record_exists('smoothlingua_scope', ['id' => $wrong]));
        $this->assert_plan_links($affected, null, null);
        $this->assert_plan_links($untouched, $owner, (int) $section->id);
        $this->assertTrue($DB->record_exists('smoothlingua_scope', ['id' => $owner, 'courseid' => $other->id]));
        $this->assertTrue($DB->record_exists('course_sections', ['id' => $section->id, 'course' => $other->id]));
        $this->assertEquals($owner, $DB->get_field('smoothlingua_lesson', 'scopeid', ['id' => $lesson->lessonid], MUST_EXIST));
        $this->assert_publication_survives($lesson);
    }
}
