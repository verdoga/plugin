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
use mod_smoothlingua\form\upload_form;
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
#[CoversClass(upload_form::class)]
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

    /** Использует форму загрузки со страницы нового импорта. */
    private function upload_form(): upload_form {
        return new upload_form(new \moodle_url('/mod/smoothlingua/import.php', ['action' => 'upload']));
    }

    /** Строковый предел Moodle допускает точное совпадение и отклоняет файл на байт больше. */
    #[DataProvider('uploadlimits')]
    public function test_form_and_submission_share_string_upload_limit(bool $fits): void {
        global $USER;

        $userid = (int) $USER->id;
        $draft = $this->draft($userid);
        $draftid = (int) $draft->get_itemid();
        $size = (int) $draft->get_filesize();
        $limit = $fits ? $size : $size - 1;
        if (get_max_upload_file_size() < $limit) {
            self::markTestSkipped('Тестовый лимит PHP меньше размера синтетического пакета.');
        }
        set_config('maxbytes', (string) $limit);
        self::assertSame($limit, submissions::upload_limit());
        self::assertFalse($this->upload_form()->is_submitted());

        upload_form::mock_submit(['zipfile' => (string) $draftid]);
        $data = $this->upload_form()->get_data();
        if ($fits) {
            self::assertNotNull($data);
            self::assertSame($draftid, (int) $data->zipfile);
            self::assertGreaterThan(0, submissions::accept($userid, (int) $data->zipfile));
            return;
        }

        self::assertNull($data);
        try {
            submissions::accept($userid, $draftid);
            self::fail('Ожидался отказ для файла больше настроенного размера.');
        } catch (moodle_exception $exception) {
            self::assertSame('importprofilelimit', $exception->errorcode);
        }
        $this->assert_no_submission();
    }

    /** Строковый ноль оставляет действующими пределы PHP и профиля. */
    public function test_zero_string_upload_limit_uses_php_and_profile(): void {
        global $USER;

        set_config('maxbytes', '0');
        self::assertSame(min(deadline::MAX_ZIP_BYTES, get_max_upload_file_size()), submissions::upload_limit());
        $draft = $this->draft((int) $USER->id);
        upload_form::mock_submit(['zipfile' => (string) $draft->get_itemid()]);
        self::assertNotNull($this->upload_form()->get_data());
    }

    /** GET с данными загрузки и действительным sesskey не считается отправкой формы. */
    public function test_upload_form_does_not_submit_on_get(): void {
        global $USER;

        $draft = $this->draft((int) $USER->id);
        upload_form::mock_submit(['zipfile' => (string) $draft->get_itemid()], [], 'get');
        $form = $this->upload_form();
        self::assertFalse($form->is_submitted());
        self::assertNull($form->get_data());
        $this->assert_no_submission();
    }

    /** Форма отклоняет неподходящие черновики до экспорта файлового поля. */
    #[DataProvider('invalid_uploads')]
    public function test_form_rejects_invalid_drafts(string $filepath, string $filename, string $bytes, bool $multiple): void {
        global $USER;

        $storage = get_file_storage();
        $contextid = user::instance($USER->id)->id;
        $itemid = file_get_unused_draft_itemid();
        $record = [
            'contextid' => $contextid, 'component' => 'user', 'filearea' => 'draft', 'itemid' => $itemid,
            'filepath' => $filepath, 'filename' => $filename, 'userid' => $USER->id,
        ];
        $storage->create_file_from_string($record, $bytes);
        if ($multiple) {
            $record['filename'] = 'another.zip';
            $storage->create_file_from_string($record, $bytes);
        }

        upload_form::mock_submit(['zipfile' => (string) $itemid]);
        self::assertNull($this->upload_form()->get_data());
        self::assertCount($multiple ? 2 : 1, $storage->get_area_files($contextid, 'user', 'draft', $itemid, '', false));
        $this->assert_no_submission();
    }

    /** @return array<string,array{string,string,string,bool}> Черновики с неподходящими метаданными. */
    public static function invalid_uploads(): array {
        return [
            'два файла' => ['/', 'package.zip', '{}', true],
            'вложенная папка' => ['/nested/', 'package.zip', '{}', false],
            'пустой файл' => ['/', 'package.zip', '', false],
            'другое расширение' => ['/', 'package.txt', '{}', false],
        ];
    }

    /** Черновая ссылка проверяется по метаданным и не становится исходным ZIP. */
    public function test_form_rejects_repository_reference(): void {
        global $CFG, $USER;

        require_once($CFG->dirroot . '/repository/lib.php');

        $storage = get_file_storage();
        $contextid = user::instance($USER->id)->id;
        $itemid = file_get_unused_draft_itemid();
        $repositories = \repository::get_instances(['type' => 'user']);
        $repository = reset($repositories);
        self::assertInstanceOf(\repository::class, $repository);
        $original = [
            'contextid' => $contextid, 'component' => 'user', 'filearea' => 'private', 'itemid' => 0,
            'filepath' => '/', 'filename' => 'package.zip', 'userid' => $USER->id,
        ];
        $storage->create_file_from_string($original, '{}');
        $draft = array_replace($original, ['filearea' => 'draft', 'itemid' => $itemid]);
        $stored = $storage->create_file_from_reference($draft, $repository->id, $storage->pack_reference($original));
        self::assertTrue($stored->is_external_file());

        upload_form::mock_submit(['zipfile' => (string) $itemid]);
        self::assertNull($this->upload_form()->get_data());
        $this->assert_no_submission();
    }

    /** @return array<string,array{bool}> Точное совпадение с пределом или превышение на один байт. */
    public static function uploadlimits(): array {
        return ['ровно предел' => [true], 'на байт больше' => [false]];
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
        $courses = $DB->count_records('course');
        $draft = $this->draft($userid);
        $draftid = (int) $draft->get_itemid();
        upload_form::mock_submit(['zipfile' => (string) $draftid]);
        $data = $this->upload_form()->get_data();
        self::assertNotNull($data);
        $importid = submissions::accept($userid, (int) $data->zipfile);
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid], '*', MUST_EXIST);
        $this->assertSame($userid, (int) $job->userid);
        $this->assertSame($draftid, (int) $job->draftitemid);
        $this->assertSame($draft->get_filename(), $job->zipname);
        $this->assertSame((int) $draft->get_filesize(), (int) $job->zipbytes);
        $this->assertSame('checking', $job->phase);
        $this->assertSame('queued', $job->status);
        $this->assertNull($job->courseid);
        self::assertSame($courses, $DB->count_records('course'));
        self::assertSame(0, $DB->count_records('smoothlingua_lesson'));
        self::assertSame(0, $DB->count_records('smoothlingua_attempt'));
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

    /** Повторное чтение отчёта и повтор отправки сохраняют задание и единственную порцию. */
    public function test_upload_retry_and_report_reads_do_not_advance_the_job(): void {
        global $DB, $USER;

        $userid = (int) $USER->id;
        $draft = $this->draft($userid);
        $draftid = (int) $draft->get_itemid();
        upload_form::mock_submit(['zipfile' => (string) $draftid]);
        $data = $this->upload_form()->get_data();
        self::assertNotNull($data);
        $id = submissions::accept($userid, (int) $data->zipfile);
        $report = status_page::get($id, $userid);
        self::assertSame($id, $report['summary']['id']);
        self::assertSame('queued', $report['summary']['status']);
        self::assertSame(['planned' => 0, 'prepared' => 0, 'published' => 0], $report['lessons']);

        upload_form::mock_submit(['zipfile' => (string) $draftid]);
        $repeated = $this->upload_form()->get_data();
        self::assertNotNull($repeated);
        self::assertSame($id, submissions::accept($userid, (int) $repeated->zipfile));
        self::assertSame($report, status_page::get($id, $userid));
        self::assertSame(1, $DB->count_records('smoothlingua_import'));
        $piece = $DB->get_record('smoothlingua_imp_piece', ['importid' => $id], '*', MUST_EXIST);
        $this->assert_queued_piece((int) $piece->id, (int) $piece->taskid);
    }

    /** Повтор на уровне сервиса после удаления черновика сохраняет задание, копию и исходную задачу. */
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

    /** Повтор на уровне сервиса сохраняет позицию копирования ZIP и задачу активной порции. */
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
