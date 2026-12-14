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

use advanced_testcase;
use core\context\course;
use core\exception\coding_exception;
use core\exception\moodle_exception;
use core_courseformat\formatactions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * Проверки физических целей импорта и совместимости ключей с опубликованными курсами.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(placement::class)]
final class placement_test extends advanced_testcase {
    /** Эталонные ключи 0.1.1 учитывают байты имени, включая пробелы, комбинируемый знак ударения и NUL. */
    public function test_scope_keys_match_existing_course_mappings(): void {
        $title = " E\u{0301}\0 ";
        $this->assertSame(
            '5d369460846e35858ef24eef7cae0230ed68107123151b2bb998e7cdac672e99',
            placement::scope_key('root', 'Renamed section', null, 42),
        );
        $this->assertSame(
            'b282a96f04925fe4f2032d5c2972372be3fcae799513cf4396f1a9f3147101fc',
            placement::scope_key('unit', $title, null, null),
        );
        $this->assertSame(
            'b302385c57f0c32bc6d0b4660ce22181358d86ce3ef10f89cd07dab4711917aa',
            placement::scope_key('section', $title, 17, null),
        );
    }

    /** @return array<string, array{string}> Виды ключей с обязательным физическим идентификатором. */
    public static function missing_section_ids(): array {
        return ['корень' => ['root'], 'родитель подраздела' => ['section']];
    }

    /** Вызов без физического ID не должен образовать ключ пустого раздела. */
    #[DataProvider('missing_section_ids')]
    public function test_scope_key_requires_physical_id(string $kind): void {
        $this->expectException(coding_exception::class);
        placement::scope_key($kind, 'Scope', null, null);
    }

    /** @return array<string,array{bool}> Поиск совпадения по имени и по постоянной привязке. */
    public static function hidden_unit_bindings(): array {
        return ['единственное совпадение' => [false], 'постоянная привязка' => [true]];
    }

    /** Скрытая цель сохраняет своё имя и привязку до выдачи полномочия просмотра. */
    #[DataProvider('hidden_unit_bindings')]
    public function test_resolve_keeps_hidden_unit_unavailable(bool $mapped): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = self::getDataGenerator();
        $course = $generator->create_course(['format' => 'topics']);
        $unit = $generator->create_course_section(['course' => $course->id, 'section' => 1]);
        $sectionid = (int) $unit->id;
        $DB->set_field('course_sections', 'name', 'Unit', ['id' => $sectionid]);
        if ($mapped) {
            $previous = $this->plan_scope($this->job((int) $course->id), 0, 'unit', 'Unit', $sectionid);
            self::assertSame($sectionid, placement::materialize($previous));
            $DB->set_field('course_sections', 'name', 'Renamed unit', ['id' => $sectionid]);
        }
        $DB->set_field('course_sections', 'visible', 0, ['id' => $sectionid]);
        $actor = (int) $generator->create_user()->id;
        $role = $generator->create_role(['moodle/course:manageactivities' => 'allow']);
        $context = course::instance((int) $course->id);
        role_assign($role, $actor, $context->id);
        $this->setUser($actor);
        $scope = $this->plan_scope($this->job((int) $course->id), 0, 'unit', 'Unit');
        $sections = $DB->count_records('course_sections', ['course' => $course->id]);

        try {
            placement::resolve($scope);
            self::fail('Скрытый раздел должен остаться недоступным.');
        } catch (moodle_exception $exception) {
            self::assertSame('importpermissiondenied', $exception->errorcode);
        }
        $plan = $DB->get_record('smoothlingua_imp_scope', ['id' => $scope], '*', MUST_EXIST);
        self::assertSame('pending', $plan->status);
        self::assertNull($plan->sectionid);
        self::assertSame($sections, $DB->count_records('course_sections', ['course' => $course->id]));

        assign_capability('moodle/course:viewhiddensections', CAP_ALLOW, $role, $context->id, true);
        placement::resolve($scope);
        self::assertEquals($sectionid, $DB->get_field('smoothlingua_imp_scope', 'sectionid', ['id' => $scope], MUST_EXIST));
        self::assertSame($sectionid, placement::materialize($scope));
    }

    /** Новый план находит одноимённый подраздел у прежнего родителя после переноса первого подраздела. */
    public function test_new_import_rebinds_only_the_moved_subsection(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['format' => 'topics', 'numsections' => 2]);
        $parent = get_fast_modinfo($course)->get_section_info(1, MUST_EXIST);
        $destination = get_fast_modinfo($course)->get_section_info(2, MUST_EXIST);
        $original = $this->subsection($course, 1);
        $firstjob = $this->job((int) $course->id);
        $firstroot = $this->plan_scope($firstjob, 0, 'root', null, (int) $parent->id);
        placement::materialize($firstroot);
        $firstchild = $this->plan_scope($firstjob, 1, 'section', 'Dialogue', null, $firstroot);
        placement::resolve($firstchild);
        $this->assertSame($original->sectionid, placement::materialize($firstchild));
        $rootmapping = $DB->get_record('smoothlingua_scope', [
            'courseid' => $course->id, 'sectionid' => $parent->id, 'kind' => 'flat',
        ], '*', MUST_EXIST);

        $this->assertTrue(formatactions::cm($course)->move_end_section((int) $original->cmid, (int) $destination->id));
        $replacement = $this->subsection($course, 1);
        $nextjob = $this->job((int) $course->id);
        $nextroot = $this->plan_scope($nextjob, 0, 'root', null, (int) $parent->id);
        placement::materialize($nextroot);
        $nextchild = $this->plan_scope($nextjob, 1, 'section', 'Dialogue', null, $nextroot);
        placement::resolve($nextchild);
        $this->assertSame($replacement->sectionid, placement::materialize($nextchild));

        $plan = $DB->get_record('smoothlingua_imp_scope', ['id' => $nextchild], '*', MUST_EXIST);
        $this->assertSame('materialized', $plan->status);
        $this->assertEquals($replacement->sectionid, $plan->sectionid);
        $this->assertTrue($DB->record_exists('smoothlingua_scope', [
            'id' => $plan->scopeid, 'courseid' => $course->id, 'kind' => 'section', 'parentid' => $rootmapping->id,
            'sectionid' => $replacement->sectionid, 'scopekey' => hash('sha256', "section\0" . $parent->id . "\0Dialogue"),
        ]));
        $this->assertNull($DB->get_field('smoothlingua_imp_scope', 'scopeid', ['id' => $firstchild], MUST_EXIST));
        $this->assertEquals($rootmapping, $DB->get_record('smoothlingua_scope', ['id' => $rootmapping->id], '*', MUST_EXIST));
        $this->assertEquals($destination->id, get_fast_modinfo($course)->get_cm((int) $original->cmid)->section);
        $this->assertTrue($DB->record_exists('course_sections', [
            'id' => $original->sectionid, 'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $original->id,
        ]));
    }

    /** Несовместимое точное имя при том же хеше блокирует запись, даже если в соседнем курсе есть подходящий юнит. */
    public function test_incompatible_mapping_preserves_both_courses_and_the_plan(): void {
        global $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $neighbour = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $course = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $neighbourplan = $this->plan_scope($this->job((int) $neighbour->id), 0, 'unit', 'Dialogue');
        placement::resolve($neighbourplan);
        $neighboursection = placement::materialize($neighbourplan);
        $foreign = $DB->get_record('smoothlingua_scope', [
            'courseid' => $neighbour->id, 'sectionid' => $neighboursection,
        ], '*', MUST_EXIST);

        $ownplan = $this->plan_scope($this->job((int) $course->id), 0, 'unit', 'Dialogue');
        placement::resolve($ownplan);
        $ownsection = placement::materialize($ownplan);
        $own = $DB->get_record('smoothlingua_scope', ['courseid' => $course->id, 'sectionid' => $ownsection], '*', MUST_EXIST);
        $this->assertSame($foreign->scopekey, $own->scopekey);
        $this->assertNotEquals($neighboursection, $ownsection);
        // Имитируем сохранённое несовпадение исходных байтов после отбора по хешу.
        $own->sourcetitle = 'dialogue';
        $DB->set_field('smoothlingua_scope', 'sourcetitle', $own->sourcetitle, ['id' => $own->id]);
        $chosen = $this->plan_scope($this->job((int) $course->id), 0, 'unit', 'Dialogue', $ownsection);
        $before = $DB->get_record('smoothlingua_imp_scope', ['id' => $chosen], '*', MUST_EXIST);
        try {
            placement::materialize($chosen);
            $this->fail('Размещение приняло привязку с другим исходным именем.');
        } catch (moodle_exception $exception) {
            $this->assertSame('placementchanged', $exception->errorcode);
        }
        $this->assertEquals($before, $DB->get_record('smoothlingua_imp_scope', ['id' => $chosen], '*', MUST_EXIST));
        $this->assertEquals($own, $DB->get_record('smoothlingua_scope', ['id' => $own->id], '*', MUST_EXIST));
        $this->assertEquals($foreign, $DB->get_record('smoothlingua_scope', ['id' => $foreign->id], '*', MUST_EXIST));
        $this->assertEquals($neighboursection, placement::materialize($neighbourplan));
    }

    /** Создаёт задание добавления от текущего администратора. */
    private function job(int $courseid): int {
        global $DB, $USER;

        return (int) $DB->insert_record('smoothlingua_import', [
            'userid' => $USER->id, 'courseid' => $courseid, 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'placement.zip', 'zipbytes' => 100, 'phase' => 'publishing', 'status' => 'queued',
            'mode' => 'add', 'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /** Создаёт строку плана перед поиском или с уже подтверждённым физическим разделом. */
    private function plan_scope(
        int $jobid,
        int $index,
        string $kind,
        ?string $title,
        ?int $sectionid = null,
        ?int $parentid = null,
    ): int {
        global $DB;

        return (int) $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $jobid, 'sortindex' => $index, 'kind' => $kind, 'title' => $title,
            'sectionid' => $sectionid, 'parentid' => $parentid, 'status' => $sectionid === null ? 'pending' : 'resolved',
        ]);
    }

    /** Создаёт штатный подраздел и находит ID его делегированной секции. */
    private function subsection(stdClass $course, int $sectionnum): stdClass {
        global $DB;

        $instance = $this->getDataGenerator()->create_module('subsection', [
            'course' => $course->id, 'section' => $sectionnum, 'name' => 'Dialogue',
        ]);
        $instance->sectionid = (int) $DB->get_field('course_sections', 'id', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $instance->id,
        ], MUST_EXIST);
        return $instance;
    }
}
