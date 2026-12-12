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

namespace mod_smoothlingua\backup;

use backup;
use backup_controller;
use core\context\user;
use core\exception\moodle_exception;
use core_courseformat\formatactions;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\content\text_storage;
use PHPUnit\Framework\Attributes\CoversClass;
use restore_controller;
use restore_controller_dbops;
use restore_dbops;
use stored_file;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once(__DIR__ . '/../local/assignment/assignment_fixture.php');

/**
 * Проверяет восстановление совместной истории и обязательное переназначение группы в архиве v2.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\backup_smoothlingua_activity_structure_step::class)]
#[CoversClass(\restore_smoothlingua_activity_structure_step::class)]
final class group_assignment_restore_test extends \advanced_testcase {
    use assignment_fixture;

    /** @var string Авторская подпись начинается со служебного префикса хранилища. */
    private const string BRANCH_TITLE_PREFIX = '~smoothlingua:b64~';

    /** Переносит архив с userinfo при наличии и при отсутствии сопоставления автора Moodle. */
    public function test_joint_attempt_restores_only_with_mapped_author_and_requires_reassignment(): void {
        global $USER;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $this->create_assignment_activity();
        [$author, $originalassignment, $originalworknode] = $this->source_assignment();
        $this->setAdminUser();
        if (empty($USER->email)) {
            \core\user::update_user((object) ['id' => $USER->id, 'email' => 'restore-test@example.invalid'], false);
            $this->setAdminUser();
        }
        $archive = $this->backup_course_with_history();
        formatactions::cm($this->courseid)->delete($this->cmid);

        $withmapping = $this->restore_course($archive, $author, true);
        $full = $this->restored_assignment($withmapping);
        self::assertNotSame($originalassignment, $full['assignmentid']);
        $this->assert_joint_attempt($full, $author, $originalworknode);
        $this->assert_restored_branch_titles($full['assignmentid']);
        $this->delete_restored_lesson($withmapping);

        $withoutmapping = $this->restore_course($archive, $author, false);
        $partial = $this->restored_assignment($withoutmapping);
        $this->assert_unmapped_author_has_no_work($partial, $author);
        $this->delete_restored_lesson($withoutmapping);

        try {
            $this->restore_course($archive, $author, true, invalidpass: true);
            self::fail('Восстановление приняло попытку без доказанного прохода.');
        } catch (moodle_exception $exception) {
            self::assertSame('mod_smoothlingua', $exception->module);
            self::assertSame('restoreinvalidarchive', $exception->errorcode);
        }
    }

    /** @return array{int,int,int} Автор принятой попытки, назначение и владелец учебной работы. */
    private function source_assignment(): array {
        global $DB;

        $nodes = $this->publish_assignment_revision([
            ['block', 'variants', null],
            ['north', 'variant', 'block', null, self::BRANCH_TITLE_PREFIX . 'North'],
            ['north-work', 'question', 'north', null, 'Northern question'],
            ['south', 'variant', 'block', null, self::BRANCH_TITLE_PREFIX . 'South'],
            ['south-work', 'question', 'south', null, 'Southern question'],
        ]);
        [$author, $partner] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$author, $partner], ['name' => 'Source speakers']);
        $saved = $this->apply_assignment($this->assignment_command($nodes['block'], 'pair', [$groupid]));
        self::assertSame('saved', $saved['status']);
        $assignmentid = $saved['bindings'][0]['assignmentid'];
        $branchid = (int) $DB->get_field('smoothlingua_grprole', 'branchnodeid', [
            'assignmentid' => $assignmentid, 'userid' => $author,
        ], MUST_EXIST);
        $sourceid = $branchid === $nodes['north'] ? 'north-work' : 'south-work';
        $this->record_joint_attempt($author, $assignmentid, $nodes[$sourceid]);
        return [$author, $assignmentid, $nodes[$sourceid]];
    }

    /** Сохраняет принятый ответ с точной связью назначения и номера прохода. */
    private function record_joint_attempt(int $author, int $assignmentid, int $nodeid): void {
        global $DB;

        $accepted = time();
        $attemptid = $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $author, 'attemptno' => 1, 'iscomplete' => 1,
            'timecreated' => $accepted, 'timemodified' => $accepted, 'timesubmitted' => $accepted,
        ]);
        $DB->insert_record('smoothlingua_response', [
            'attemptid' => $attemptid, 'nodeid' => $nodeid, 'inputkind' => 'question',
            'timecreated' => $accepted, 'timemodified' => $accepted,
        ]);
        $DB->insert_record('smoothlingua_grpwork', ['attemptid' => $attemptid, 'assignmentid' => $assignmentid, 'passno' => 1]);
        $DB->set_field('smoothlingua_grppass', 'timecomplete', $accepted, [
            'assignmentid' => $assignmentid, 'passno' => 1, 'userid' => $author,
        ]);
    }

    /** Упаковывает настоящий MBZ курса вместе с данными пользователей и группами Moodle. */
    private function backup_course_with_history(): stored_file {
        global $USER;

        $controller = new backup_controller(
            backup::TYPE_1COURSE,
            $this->courseid,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
        );
        try {
            $plan = $controller->get_plan();
            $plan->get_setting('users')->set_value(true);
            $plan->get_setting('groups')->set_value(true);
            $plan->get_setting('smoothlingua_' . $this->cmid . '_userinfo')->set_value(true);
            $controller->execute_plan();
            $archive = $controller->get_results()['backup_destination'];
            self::assertInstanceOf(stored_file::class, $archive);
            return get_file_storage()->create_file_from_storedfile([
                'contextid' => user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
                'itemid' => file_get_unused_draft_itemid(), 'filepath' => '/', 'filename' => 'joint-assignment.mbz',
            ], $archive);
        } finally {
            $controller->destroy();
        }
    }

    /** Восстанавливает тот же полный архив независимым планом Moodle. */
    private function restore_course(stored_file $archive, int $author, bool $withmapping, bool $invalidpass = false): int {
        global $DB, $USER;

        $targetid = (int) $this->getDataGenerator()->create_course(['format' => 'topics'])->id;
        $tempdir = restore_controller::get_tempdir_name($targetid, $USER->id);
        $path = make_backup_temp_directory($tempdir);
        self::assertNotFalse($archive->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $path));
        if ($invalidpass) {
            $this->damage_joint_pass($path);
        }
        $controller = new restore_controller(
            $tempdir,
            $targetid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_EXISTING_ADDING,
        );
        try {
            $controller->execute_precheck();
            self::assertArrayNotHasKey('errors', $controller->get_precheck_results());
            $restoreid = $controller->get_restoreid();
            $mapping = restore_dbops::get_backup_ids_record($restoreid, 'user', $author);
            self::assertSame($author, (int) ($mapping->newitemid ?? 0));
            if (!$withmapping) {
                $this->omit_author_mapping($restoreid, $author);
            }
            $controller->execute_plan();
        } finally {
            if ($DB->get_manager()->table_exists('backup_ids_temp')) {
                restore_controller_dbops::drop_restore_temp_tables($controller->get_restoreid());
            }
            $controller->destroy();
        }
        return $targetid;
    }

    /** Закрытый проход не может ссылаться на номер, которого нет в архивном составе. */
    private function damage_joint_pass(string $path): void {
        $filename = $path . "/activities/smoothlingua_{$this->cmid}/smoothlingua.xml";
        $xml = new \DOMDocument();
        self::assertTrue($xml->load($filename, LIBXML_NONET));
        $passes = (new \DOMXPath($xml))->query('/activity/smoothlingua/lesson/attempts/attempt[workkind="joint"]/passno');
        self::assertCount(1, $passes);
        $pass = $passes->item(0);
        self::assertSame('1', $pass->textContent);
        $pass->textContent = '2';
        self::assertNotFalse($xml->save($filename));
    }

    /** Освобождает глобальный исходный ID перед повторным восстановлением того же архива. */
    private function delete_restored_lesson(int $courseid): void {
        global $DB;

        $instanceid = $DB->get_field('smoothlingua', 'id', ['course' => $courseid], MUST_EXIST);
        $cm = get_coursemodule_from_instance('smoothlingua', $instanceid, $courseid, false, MUST_EXIST);
        formatactions::cm($courseid)->delete((int) $cm->id);
    }

    /** Убирает только Moodle mapping автора после precheck, сохраняя исходный XML v2 целым. */
    private function omit_author_mapping(string $restoreid, int $author): void {
        global $DB;

        $DB->delete_records('backup_ids_temp', ['backupid' => $restoreid, 'itemname' => 'user', 'itemid' => $author]);
        restore_dbops::reset_backup_ids_cached();
        self::assertFalse(restore_dbops::get_backup_ids_record($restoreid, 'user', $author));
    }

    /** @return array{assignmentid:int,lessonid:int} Закрытый экземпляр и восстановленный урок. */
    private function restored_assignment(int $courseid): array {
        global $DB;

        $lessonid = (int) $DB->get_field('smoothlingua_lesson', 'id', ['courseid' => $courseid], MUST_EXIST);
        $nodeid = (int) $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $lessonid, 'sourcekey' => hash('sha256', 'block'),
        ], MUST_EXIST);
        $config = $DB->get_record('smoothlingua_groupcfg', ['nodeid' => $nodeid], '*', MUST_EXIST);
        self::assertSame('restore_reassignment', $config->reason);
        self::assertSame('pair', $config->variantmode);
        $binding = $DB->get_record('smoothlingua_groupbind', ['cfgid' => $config->id], '*', MUST_EXIST);
        self::assertNull($binding->assignmentid);
        self::assertSame('restore_reassignment', $binding->reason);
        self::assertTrue($DB->record_exists('groups', ['id' => $binding->groupid, 'courseid' => $courseid]));
        $historical = $DB->get_record('smoothlingua_grpassign', ['cfgid' => $config->id], '*', MUST_EXIST);
        self::assertNotNull($historical->timeclosed);
        self::assertSame((int) $binding->groupid, (int) $historical->groupid);

        return ['assignmentid' => (int) $historical->id, 'lessonid' => $lessonid];
    }

    /** Проверяет, что перенесённая попытка осталась у автора и принадлежит закрытому проходу. */
    private function assert_joint_attempt(array $restored, int $author, int $originalworknode): void {
        global $DB;

        $attempt = $DB->get_record_sql(
            'SELECT a.*
              FROM {smoothlingua_attempt} a
              JOIN {smoothlingua_node} n ON n.id = a.nodeid
             WHERE n.lessonid = :lessonid',
            ['lessonid' => $restored['lessonid']],
            MUST_EXIST,
        );
        self::assertNotSame($originalworknode, (int) $attempt->nodeid);
        self::assertSame($author, (int) $attempt->userid);
        self::assertSame(1, (int) $attempt->iscomplete);
        self::assertNotNull($attempt->timesubmitted);
        $joint = $DB->get_record('smoothlingua_grpwork', ['attemptid' => $attempt->id], '*', MUST_EXIST);
        self::assertSame($restored['assignmentid'], (int) $joint->assignmentid);
        self::assertSame(1, (int) $joint->passno);
        self::assertTrue($DB->record_exists('smoothlingua_response', ['attemptid' => $attempt->id, 'nodeid' => $attempt->nodeid]));
    }

    /** Снимок закрытой роли сохраняет исходную подпись точно, включая зарезервированное начало строки. */
    private function assert_restored_branch_titles(int $assignmentid): void {
        global $DB;

        $roles = $DB->get_records_sql(
            'SELECT r.id, n.sourceid, r.branchname
               FROM {smoothlingua_grprole} r
               JOIN {smoothlingua_node} n ON n.id = r.branchnodeid
              WHERE r.assignmentid = :assignmentid
           ORDER BY r.roleindex',
            ['assignmentid' => $assignmentid],
        );
        $labels = [];
        foreach ($roles as $role) {
            $labels[$role->sourceid] = text_storage::decode($role->branchname);
        }
        self::assertSame([
            'north' => self::BRANCH_TITLE_PREFIX . 'North',
            'south' => self::BRANCH_TITLE_PREFIX . 'South',
        ], $labels);
    }

    /** Проверяет отсутствие ложной личной попытки и зависимых записей при отсутствии автора. */
    private function assert_unmapped_author_has_no_work(array $restored, int $author): void {
        global $DB;

        $lesson = ['lessonid' => $restored['lessonid']];
        foreach (['smoothlingua_attempt', 'smoothlingua_response'] as $table) {
            self::assertFalse($DB->record_exists_sql(
                "SELECT 1 FROM {{$table}} w JOIN {smoothlingua_node} n ON n.id = w.nodeid WHERE n.lessonid = :lessonid",
                $lesson,
            ), $table);
        }
        self::assertFalse($DB->record_exists('smoothlingua_grpwork', ['assignmentid' => $restored['assignmentid']]));
        self::assertFalse($DB->record_exists('smoothlingua_grprole', [
            'assignmentid' => $restored['assignmentid'], 'userid' => $author,
        ]));
        self::assertSame(1, $DB->count_records('smoothlingua_grprole', ['assignmentid' => $restored['assignmentid']]));
    }
}
