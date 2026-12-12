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

use core\context\system;
use core\context\user;
use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use core\exception\required_capability_exception;
use core\task\manager;
use mod_smoothlingua\task\process_import_piece;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stored_file;

/**
 * Проверки поколения задания при приёме и повторной отправке черновика.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(submissions::class)]
final class submissions_multifill_test extends \advanced_testcase {
    /** Готовит системный сеанс для приёма собственного архива. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /** Помещает синтетический ZIP в черновую область владельца через штатный упаковщик. */
    private function draft(int $userid): stored_file {
        $archive = get_file_packer('application/zip')->archive_to_storage(
            ['manifest.json' => ['{}']],
            user::instance($userid)->id,
            'user',
            'draft',
            file_get_unused_draft_itemid(),
            '/',
            'example.zip',
            $userid,
            false,
        );
        $this->assertInstanceOf(stored_file::class, $archive);
        return $archive;
    }

    /** Проверяет ID и содержимое единственной поставленной задачи, не запуская обработку. */
    private function assert_queued_piece(int $pieceid, int $taskid): void {
        $tasks = manager::get_adhoc_tasks(process_import_piece::class);
        $this->assertCount(1, $tasks);
        $task = reset($tasks);
        $this->assertSame($taskid, (int) $task->get_id());
        $this->assertSame('mod_smoothlingua', $task->get_component());
        $this->assertSame(['pieceid' => $pieceid], (array) $task->get_custom_data());
    }

    /** Приём фиксирует формат до планирования и сохраняет отдельную копию в системном контексте. */
    public function test_new_draft_stamps_first_copy_and_authorises_one_task(): void {
        global $DB, $USER;
        $userid = (int) $USER->id;
        $draft = $this->draft($userid);
        $draftid = (int) $draft->get_itemid();
        $importid = submissions::accept($userid, $draftid);
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid], '*', MUST_EXIST);
        $this->assertSame($userid, (int) $job->userid);
        $this->assertSame($draftid, (int) $job->draftitemid);
        $this->assertSame($draft->get_filename(), $job->zipname);
        $this->assertSame((int) $draft->get_filesize(), (int) $job->zipbytes);
        $this->assertSame('checking', $job->phase);
        $this->assertSame('queued', $job->status);
        $this->assertNull($job->courseid);
        $this->assertFalse($DB->record_exists('smoothlingua_imp_scope', ['importid' => $importid]));
        $this->assertFalse($DB->record_exists('smoothlingua_imp_lesson', ['importid' => $importid]));

        $piece = $DB->get_record('smoothlingua_imp_piece', ['importid' => $importid], '*', MUST_EXIST);
        $this->assertSame((int) $job->activepieceid, (int) $piece->id);
        $this->assertSame(1, (int) $piece->sortindex);
        $this->assertSame('copyzip', $piece->phase);
        $this->assertSame('queued', $piece->status);
        $this->assertSame('multifill-v1', $piece->cursorstate);
        $this->assertSame(0, (int) $piece->inputoffset);
        $this->assertSame(0, (int) $piece->outputoffset);
        $this->assert_queued_piece((int) $piece->id, (int) $piece->taskid);

        $copy = get_file_storage()->get_file(
            system::instance()->id, 'mod_smoothlingua', 'importzip', $importid, '/', $job->zipname,
        );
        $this->assertInstanceOf(stored_file::class, $copy);
        $this->assertSame($userid, (int) $copy->get_userid());
        $this->assertSame($draft->get_contenthash(), $copy->get_contenthash());
    }

    /** Повтор формы даже после удаления чернового файла сохраняет задание, копию и исходную задачу. */
    public function test_duplicate_accept_returns_same_receipt_after_draft_expires(): void {
        global $DB, $USER;
        $userid = (int) $USER->id;
        $draft = $this->draft($userid);
        $draftid = (int) $draft->get_itemid();
        $importid = submissions::accept($userid, $draftid);
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid], '*', MUST_EXIST);
        $piece = $DB->get_record('smoothlingua_imp_piece', ['importid' => $importid], '*', MUST_EXIST);
        $this->assertSame('multifill-v1', $piece->cursorstate);
        $fs = get_file_storage();
        $systemid = system::instance()->id;
        $copy = $fs->get_file($systemid, 'mod_smoothlingua', 'importzip', $importid, '/', $draft->get_filename());
        $this->assertInstanceOf(stored_file::class, $copy);
        $draft->delete();

        $this->assertSame($importid, submissions::accept($userid, $draftid));
        $this->assertEquals($job, $DB->get_record('smoothlingua_import', ['id' => $importid], '*', MUST_EXIST));
        $this->assertEquals($piece, $DB->get_record('smoothlingua_imp_piece', ['importid' => $importid], '*', MUST_EXIST));
        $this->assertSame(1, $DB->count_records('smoothlingua_import'));
        $copies = $fs->get_area_files($systemid, 'mod_smoothlingua', 'importzip', $importid, '', false);
        $this->assertCount(1, $copies);
        $this->assertSame((int) $copy->get_id(), (int) reset($copies)->get_id());
        $this->assert_queued_piece((int) $piece->id, (int) $piece->taskid);
    }

    /** @return array<string,array{int}> Байтовая позиция до начала копирования или после сохранения порции. */
    public static function copy_checkpoint_offsets(): array {
        return [
            'initial copy' => [0],
            'partial copy' => [32],
        ];
    }

    /** Повтор формы сохраняет позицию копирования ZIP и задачу активной порции. */
    #[DataProvider('copy_checkpoint_offsets')]
    public function test_duplicate_accept_preserves_copy_checkpoint(int $offset): void {
        global $DB, $USER;
        $userid = (int) $USER->id;
        $draft = $this->draft($userid);
        $draftid = (int) $draft->get_itemid();
        $importid = (int) $DB->insert_record('smoothlingua_import', [
            'userid' => $userid, 'draftitemid' => $draftid, 'zipname' => $draft->get_filename(),
            'zipbytes' => $draft->get_filesize(), 'phase' => 'checking', 'status' => 'queued',
            'timecreated' => 1, 'timemodified' => 1,
        ]);
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $importid, 'sortindex' => 1, 'phase' => 'copyzip', 'status' => 'queued',
            'inputoffset' => $offset, 'outputoffset' => $offset, 'cursorstate' => 'multifill-v1', 'timemodified' => 1,
        ]);
        $taskid = queue::enqueue($pieceid);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', $taskid, ['id' => $pieceid]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $pieceid, ['id' => $importid]);
        $before = $DB->get_record('smoothlingua_imp_piece', ['id' => $pieceid], '*', MUST_EXIST);

        $this->assertSame($importid, submissions::accept($userid, $draftid));
        $this->assertSame(1, $DB->count_records('smoothlingua_import'));
        $this->assertEquals($before, $DB->get_record('smoothlingua_imp_piece', ['importid' => $importid], '*', MUST_EXIST));
        $this->assertSame($pieceid, (int) $DB->get_field('smoothlingua_import', 'activepieceid', ['id' => $importid]));
        $this->assert_queued_piece($pieceid, $taskid);
    }

    /** @return array<string,array{string}> Каждое полномочие само по себе недостаточно. */
    public static function single_capabilities(): array {
        return [
            'site configuration only' => ['moodle/site:config'],
            'plugin import only' => ['mod/smoothlingua:import'],
        ];
    }

    /** Системные полномочия проверяются до копирования файла и постановки задачи. */
    #[DataProvider('single_capabilities')]
    public function test_single_capability_cannot_submit(string $capability): void {
        $actor = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role([$capability => 'allow']);
        $systemid = system::instance()->id;
        role_assign($roleid, $actor->id, $systemid);
        $this->setUser($actor);
        $draft = $this->draft((int) $actor->id);
        $this->expectException(required_capability_exception::class);
        try {
            submissions::accept((int) $actor->id, (int) $draft->get_itemid());
        } finally {
            $this->assert_no_submission();
        }
    }

    /** Черновая область другого пользователя недоступна даже при системном праве импорта. */
    public function test_admin_cannot_submit_another_users_draft(): void {
        $other = $this->getDataGenerator()->create_user();
        $this->setUser($other);
        $draft = $this->draft((int) $other->id);
        $this->setAdminUser();
        try {
            submissions::accept((int) get_admin()->id, (int) $draft->get_itemid());
            $this->fail('Ожидался отказ для чужой черновой области.');
        } catch (moodle_exception $exception) {
            $this->assertSame('badzip', $exception->errorcode);
        }
        $this->assert_no_submission();
    }

    /** Подмена инициатора не раскрывает ID уже принятого задания из чужого сеанса. */
    public function test_duplicate_requires_the_same_authenticated_actor(): void {
        global $DB;
        $adminid = (int) get_admin()->id;
        $draft = $this->draft($adminid);
        $draftid = (int) $draft->get_itemid();
        $importid = submissions::accept($adminid, $draftid);
        $piece = $DB->get_record('smoothlingua_imp_piece', ['importid' => $importid], '*', MUST_EXIST);
        $this->setUser($this->getDataGenerator()->create_user());

        try {
            submissions::accept($adminid, $draftid);
            $this->fail('Ожидался отказ при подмене инициатора.');
        } catch (moodle_exception $exception) {
            $this->assertSame('importactorunavailable', $exception->errorcode);
        }
        $this->assertSame(1, $DB->count_records('smoothlingua_import'));
        $this->assertEquals($piece, $DB->get_record('smoothlingua_imp_piece', ['importid' => $importid], '*', MUST_EXIST));
        $this->assert_queued_piece((int) $piece->id, (int) $piece->taskid);
    }

    /** Недействительный ID отклоняется до постановки задач. */
    public function test_zero_draft_item_is_rejected(): void {
        $this->expectException(invalid_parameter_exception::class);
        try {
            submissions::accept((int) get_admin()->id, 0);
        } finally {
            $this->assert_no_submission();
        }
    }

    /** При отказе нет ни задания, ни порции, ни постоянной копии. */
    private function assert_no_submission(): void {
        global $DB;
        $this->assertSame(0, $DB->count_records('smoothlingua_import'));
        $this->assertSame(0, $DB->count_records('smoothlingua_imp_piece'));
        $this->assertCount(0, manager::get_adhoc_tasks(process_import_piece::class));
        $this->assertFalse($DB->record_exists('files', ['component' => 'mod_smoothlingua', 'filearea' => 'importzip']));
    }
}
