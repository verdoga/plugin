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
use core\context\coursecat;
use core\context\system;
use core\context\user;
use core\plugin_manager;
use core\url;
use moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use stored_file;

/**
 * Проверяет перенос описания из решения импорта в нативную запись и файловую область курса.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(course_summary::class)]
#[CoversClass(choices::class)]
#[CoversClass(worker::class)]
final class course_summary_test extends advanced_testcase {
    /** Имя вложения с символами, для которых Moodle кодирует URL. */
    private const string ATTACHMENT = 'Курс 1.txt';

    /** Бинарно сравниваемые байты контрольного вложения. */
    private const string CONTENT = "Описание курса\r\nСтрока 2\n";

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /** Сохраняет HTML с вложением, переживает утрату черновика и откат фоновой порции. */
    #[DataProvider('draft_url_modes')]
    public function test_course_summary_survives_draft_expiry_and_retry(int $slasharguments): void {
        global $DB;

        set_config('slasharguments', $slasharguments);
        $job = $this->await_course_choice();
        $choice = $this->creation($this->attachment_editor());
        $this->accept($job, $choice);
        $snapshot = $this->job((int) $job->id);
        $this->assert_html_snapshot($snapshot);

        $itemid = $choice['summaryeditor']['itemid'];
        $browserfile = $this->file($this->user_context(), 'user', 'draft', $itemid);
        $browserfile->delete();
        $this->put_file($this->user_context(), 'user', 'draft', $itemid, 'Позднее изменение');
        self::assertSame('duplicate', $this->choose($job, $choice));
        $changed = $choice;
        $changed['summaryeditor']['text'] .= '<p>Изменённое решение</p>';
        self::assertSame('stale', $this->choose($job, $changed));
        $this->assert_html_snapshot($this->job((int) $job->id));

        // Удаляем область тем же вызовом File API, который использует штатная уборка старых черновиков.
        get_file_storage()->delete_area_files($this->user_context(), 'user', 'draft', $itemid);
        $piece = $this->reach_creation((int) $job->id);
        $drafts = $this->draft_metadata();
        $summaryarea = ['component' => 'course', 'filearea' => 'summary'];
        $nativefiles = $DB->count_records('files', $summaryarea);
        $this->fail_successor_enqueue($piece);
        self::assertSame($nativefiles, $DB->count_records('files', $summaryarea));
        self::assertFalse($DB->record_exists('course', ['shortname' => $choice['shortname']]));
        $retry = $this->job((int) $job->id);
        self::assertNull($retry->courseid);
        $this->assert_html_snapshot($retry);
        self::assertSame($drafts, $this->draft_metadata());

        $this->run_piece($this->active($retry));
        $created = $this->job((int) $job->id);
        self::assertGreaterThan(0, (int) $created->courseid);
        $this->assert_snapshot_cleared($created);
        self::assertSame($drafts, $this->draft_metadata());
        $this->run_piece($piece);
        self::assertSame(1, $DB->count_records('course', ['shortname' => $choice['shortname']]));
        $this->assert_native_html((int) $created->courseid, $snapshot->newsummary);
        $this->assert_published((int) $job->id);
        $this->assert_native_html((int) $created->courseid, $snapshot->newsummary);
    }

    /** @return array<string, array{int}> Штатные варианты Moodle URL для файла черновика. */
    public static function draft_url_modes(): array {
        return ['slasharguments' => [1], 'query' => [0]];
    }

    /** Хранит пару текст–формат в Moodle, включая пустое значение, нулевой формат и исходный Markdown. */
    #[DataProvider('summary_formats')]
    public function test_native_course_preserves_summary_format(string $input, int $format, ?string $expected): void {
        global $DB;

        $job = $this->await_course_choice();
        $choice = $this->creation(['text' => $input, 'format' => $format, 'itemid' => file_get_unused_draft_itemid()]);
        $this->accept($job, $choice);
        $snapshot = $this->job((int) $job->id);
        if ($expected === null) {
            $expected = clean_text($input, FORMAT_HTML);
            self::assertNotSame($input, $expected);
        }
        self::assertSame($expected, $snapshot->newsummary);
        self::assertNotNull($snapshot->newsummaryformat);
        self::assertSame($format, (int) $snapshot->newsummaryformat);

        $done = $this->assert_published((int) $job->id);
        $native = $DB->get_record('course', ['id' => $done->courseid], 'summary,summaryformat', MUST_EXIST);
        self::assertSame($expected, $native->summary);
        self::assertNotNull($native->summaryformat);
        self::assertSame($format, (int) $native->summaryformat);
        if ($format === (int) FORMAT_PLAIN) {
            self::assertStringContainsString(s($expected), format_text($native->summary, $format, ['noclean' => true]));
        }
        $this->assert_snapshot_cleared($done);
    }

    /** @return array<string, array{string, int, ?string}> Допустимые форматы и ожидаемый текст после переноса. */
    public static function summary_formats(): array {
        return [
            'empty moodle' => ['', (int) FORMAT_MOODLE, ''],
            'moodle line breaks' => [
                "Описание\n<strong>главное</strong>", (int) FORMAT_MOODLE, "Описание\n<strong>главное</strong>",
            ],
            'plain literals' => ['Курс <A> & B', (int) FORMAT_PLAIN, 'Курс <A> & B'],
            'safe markdown' => ['**Описание курса**', (int) FORMAT_MARKDOWN, '**Описание курса**'],
            'html cleaning' => ['<p>Курс <input type="text" /></p>', (int) FORMAT_HTML, null],
        ];
    }

    /** Повторный выбор переносит принятое описание в свежий черновик, затем смена цели стирает снимок. */
    public function test_shortname_conflict_preserves_snapshot_until_target_changes(): void {
        $job = $this->await_course_choice();
        $choice = $this->creation($this->attachment_editor());
        $this->accept($job, $choice);
        get_file_storage()->delete_area_files($this->user_context(), 'user', 'draft', $choice['summaryeditor']['itemid']);
        $occupied = $this->getDataGenerator()->create_course(['shortname' => $choice['shortname']]);
        $this->run_piece($this->reach_creation((int) $job->id));
        $reopened = $this->job((int) $job->id);
        self::assertSame('awaitingchoice', $reopened->status);
        self::assertNull($reopened->courseid);
        self::assertGreaterThan((int) $job->choiceversion, (int) $reopened->choiceversion);
        $this->assert_html_snapshot($reopened);
        self::assertSame('stale', $this->choose($job, $choice));

        $options = course_summary::options(coursecat::instance($choice['categoryid']));
        $restored = course_summary::prepare((int) $job->id, $reopened->newsummary, (int) $reopened->newsummaryformat, $options);
        self::assertSame((int) FORMAT_HTML, $restored['format']);
        self::assertGreaterThan(0, $restored['itemid']);
        self::assertStringContainsString($this->reopened_draft_url($restored['itemid']), $restored['text']);
        self::assertSame(self::CONTENT, $this->file($this->user_context(), 'user', 'draft', $restored['itemid'])->get_content());

        $this->accept($reopened, ['type' => 'course', 'courseid' => (int) $occupied->id, 'visible' => null]);
        $this->assert_snapshot_cleared($this->job((int) $job->id));
        self::assertSame((int) $occupied->id, (int) $this->assert_published((int) $job->id)->courseid);
    }

    /** Отмена активной работы очищает один снимок до отметки очистки, сохраняя снимок другого задания. */
    public function test_cancelled_import_cleans_only_its_own_snapshot(): void {
        $first = $this->await_course_choice();
        $second = $this->await_course_choice();
        $this->accept($first, $this->creation($this->attachment_editor()));
        $this->accept($second, $this->creation($this->attachment_editor()));
        $this->assert_html_snapshot($this->job((int) $first->id));
        $this->assert_html_snapshot($this->job((int) $second->id));

        self::assertSame('accepted', workflow::pause((int) $first->id, $this->userid()));
        self::assertSame('accepted', workflow::request_cleanup((int) $first->id, $this->userid()));
        $purging = $this->run_until_idle((int) $first->id);
        self::assertSame('purged', $purging->terminaltarget);
        self::assertGreaterThan(0, (int) $purging->timecleaned);
        $this->assert_snapshot_cleared($purging);
        $this->purge((int) $first->id);
        $this->assert_html_snapshot($this->job((int) $second->id));
    }

    /** Выбор, публикация, замена урока и удаление истории сохраняют описание существующего курса. */
    public function test_existing_course_summary_and_file_survive_import_and_purge(): void {
        global $DB;

        $summary = 'Существующий курс: [файл](@@PLUGINFILE@@/' . rawurlencode(self::ATTACHMENT) . ')';
        $target = $this->getDataGenerator()->create_course(['summary' => $summary, 'summaryformat' => (int) FORMAT_MARKDOWN]);
        $courseid = (int) $target->id;
        $contextid = course::instance($courseid)->id;
        $attachment = $this->put_file($contextid, 'course', 'summary', 0, self::CONTENT);
        $fileid = (int) $attachment->get_id();
        $contenthash = $attachment->get_contenthash();
        $choice = ['type' => 'course', 'courseid' => $courseid, 'visible' => null];
        $original = $DB->get_record('course', ['id' => $courseid], 'summary,summaryformat', MUST_EXIST);
        self::assertSame($summary, $original->summary);
        self::assertSame((int) FORMAT_MARKDOWN, (int) $original->summaryformat);

        foreach ([1, 2] as $version) {
            $id = (int) $this->await_course_choice($version)->id;
            $this->accept($this->job($id), $choice);
            self::assertSame($courseid, (int) $this->assert_published($id)->courseid);
            self::assertSame(1, $DB->count_records('smoothlingua_lesson', ['courseid' => $courseid]));
            self::assertSame('accepted', workflow::request_cleanup($id, $this->userid()));
            $this->purge($id);
            self::assertEquals($original, $DB->get_record('course', ['id' => $courseid], 'summary,summaryformat', MUST_EXIST));
            $retained = $this->file($contextid, 'course', 'summary', 0);
            self::assertSame($fileid, (int) $retained->get_id());
            self::assertSame($contenthash, $retained->get_contenthash());
            self::assertSame(self::CONTENT, $retained->get_content());
        }
    }

    /** Контракт редактора отвергает локаторы без файла, незакрытую форму массива и изменяемый очисткой Markdown. */
    #[DataProvider('invalid_editors')]
    public function test_invalid_editor_is_rejected(array $override, string $errorcode): void {
        $job = $this->await_course_choice();
        $input = $override + ['text' => '', 'format' => (int) FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()];
        $this->assert_rejected_choice($job, $this->creation($input), $errorcode);
    }

    /** @return array<string, array{array<string, mixed>, string}> Изменённый ввод и ожидаемый код отказа. */
    public static function invalid_editors(): array {
        return [
            'unknown format' => [['format' => 99], 'invalidparameter'],
            'inexact format' => [['format' => '01'], 'invalidparameter'],
            'array text' => [['text' => ['строка']], 'invalidparameter'],
            'invalid utf8' => [['text' => "\xC3\x28"], 'invalidparameter'],
            'nul text' => [['text' => "Курс\0"], 'invalidparameter'],
            'file merge sentinel' => [['itemid' => -1], 'invalidparameter'],
            'extra key' => [['contextid' => 1], 'invalidparameter'],
            'forged marker' => [
                ['text' => '<p><a href="@@PLUGINFILE@@/file.txt">Файл</a></p>'], 'importsummaryfilesinvalid',
            ],
            'unsafe markdown' => [
                ['text' => '<form><input type="text" /></form>', 'format' => (int) FORMAT_MARKDOWN], 'importsummaryunsafe',
            ],
        ];
    }

    /** Черновик ZIP и ссылки на неприсутствующие вложения не могут подтвердить описание. */
    public function test_missing_attachment_and_zip_draft_cannot_change_decision(): void {
        $job = $this->await_course_choice();
        foreach ([1, 0] as $slasharguments) {
            set_config('slasharguments', $slasharguments);
            $itemid = file_get_unused_draft_itemid();
            $missing = ['text' => $this->html($this->draft_url($itemid)), 'format' => (int) FORMAT_HTML, 'itemid' => $itemid];
            $this->assert_rejected_choice($job, $this->creation($missing), 'importsummaryfilesinvalid');
            $zipid = (int) $job->draftitemid;
            $zipurl = url::make_draftfile_url($zipid, '/', 'summary-import.zip')->out(false);
            $choice = $this->creation(['text' => $this->html($zipurl), 'format' => (int) FORMAT_HTML, 'itemid' => $zipid]);
            $this->assert_rejected_choice($job, $choice, 'importsummaryfilesinvalid');
            $choice['summaryeditor']['itemid'] = $this->attachment_editor()['itemid'];
            $this->assert_rejected_choice($job, $choice, 'importsummaryfilesinvalid');
        }
    }

    /** Вложение другого инициатора не разрешается даже с известным ID его черновика. */
    public function test_foreign_draft_is_not_resolved(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $editor = $this->attachment_editor();
        $ownercontext = $this->user_context();
        $this->setAdminUser();
        $job = $this->await_course_choice();
        $this->assert_rejected_choice($job, $this->creation($editor), 'importsummaryfilesinvalid');
        self::assertSame(self::CONTENT, $this->file($ownercontext, 'user', 'draft', $editor['itemid'])->get_content());
    }

    /** Вложение сверх лимита сайта остаётся доступным для исправления в пользовательском черновике. */
    public function test_attachment_over_site_limit_is_rejected(): void {
        $job = $this->await_course_choice();
        $editor = $this->attachment_editor();
        set_config('maxbytes', strlen(self::CONTENT) - 1);
        $this->assert_rejected_choice($job, $this->creation($editor), 'importsummaryfilesinvalid');
        self::assertSame(self::CONTENT, $this->file($this->user_context(), 'user', 'draft', $editor['itemid'])->get_content());
    }

    /** Рабочий процесс повторно проверяет право создания именно у инициатора. */
    public function test_creation_right_is_rechecked_under_import_owner(): void {
        global $DB;

        $actor = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role([
            'moodle/site:config' => 'allow',
            'mod/smoothlingua:import' => 'allow',
        ]);
        role_assign($role, (int) $actor->id, system::instance()->id);
        $this->setUser($actor);
        $job = $this->await_course_choice();
        $choice = $this->creation($this->attachment_editor());
        $context = coursecat::instance($choice['categoryid']);
        assign_capability('moodle/course:create', CAP_ALLOW, $role, $context->id, true);
        $this->accept($job, $choice);
        $this->assert_html_snapshot($this->job((int) $job->id));

        $piece = $this->reach_creation((int) $job->id);
        $this->setAdminUser();
        unassign_capability('moodle/course:create', $role, $context->id);
        $this->run_piece($piece);
        self::assertFalse($DB->record_exists('course', ['shortname' => $choice['shortname']]));
        self::assertNull($this->job((int) $job->id)->courseid);
    }

    /** Сервис повторно отвергает редактор для существующей цели. */
    public function test_existing_target_rejects_supplied_editor(): void {
        $job = $this->await_course_choice();
        $target = $this->getDataGenerator()->create_course();
        $this->assert_rejected_choice($job, [
            'type' => 'course', 'courseid' => (int) $target->id, 'visible' => null,
            'summaryeditor' => $this->attachment_editor(),
        ], 'invalidparameter');
    }

    /** Передаёт ответ через тот же сервис, который вызывается после обработки Moodle Forms. */
    private function choose(stdClass $job, array $choice): string {
        return choices::submit((int) $job->id, $this->userid(), (int) $job->choiceversion, $choice);
    }

    /** Проверяет успешное подтверждение текущего ответа. */
    private function accept(stdClass $job, array $choice): void {
        self::assertSame('accepted', $this->choose($job, $choice));
    }

    /** Проверяет точный отказ подтверждения и отсутствие записи решения и файлового снимка. */
    private function assert_rejected_choice(stdClass $job, array $choice, string $errorcode): void {
        try {
            $this->choose($job, $choice);
            self::fail('Ожидался отказ подтверждения выбора: ' . $errorcode);
        } catch (moodle_exception $exception) {
            self::assertSame($errorcode, $exception->errorcode);
        }
        $current = $this->job((int) $job->id);
        self::assertEquals($job, $current);
        $this->assert_snapshot_cleared($current);
    }

    /**
     * Собирает принятое службой решение создания курса.
     *
     * @param array<string,mixed> $editor Значения редактора, включая проверяемый недопустимый ввод.
     * @return array{type:string,categoryid:int,fullname:string,shortname:string,visible:bool,summaryeditor:array}
     */
    private function creation(array $editor): array {
        $categoryid = (int) $this->getDataGenerator()->create_category()->id;
        return [
            'type' => 'createcourse', 'categoryid' => $categoryid, 'fullname' => 'Курс с описанием',
            'shortname' => 'summary-course', 'visible' => false, 'summaryeditor' => $editor,
        ];
    }

    /** @return array{text:string, format:int, itemid:int} Текст с настоящей ссылкой на пользовательский черновик. */
    private function attachment_editor(): array {
        $itemid = file_get_unused_draft_itemid();
        $this->put_file($this->user_context(), 'user', 'draft', $itemid, self::CONTENT);
        return ['text' => $this->html($this->draft_url($itemid)), 'format' => (int) FORMAT_HTML, 'itemid' => $itemid];
    }

    /** Формирует описание с активной ссылкой на вложение, обычной ссылкой и выделением. */
    private function html(string $url): string {
        return '<p>Описание <strong>курса</strong></p><ul><li><a href="' . $url . '">Файл</a></li>'
            . '<li><a href="https://example.invalid/course">Ссылка</a></li></ul>';
    }

    /** Проверяет снимок вместе с нормализацией локатора и байтами вложения. */
    private function assert_html_snapshot(stdClass $job): void {
        self::assertSame((int) FORMAT_HTML, (int) $job->newsummaryformat);
        self::assertSame($this->html('@@PLUGINFILE@@/' . rawurlencode(self::ATTACHMENT)), $job->newsummary);
        self::assertSame(self::CONTENT, $this->file(system::instance()->id, 'mod_smoothlingua', 'importsummary', (int) $job->id)
            ->get_content());
    }

    /** Проверяет нативную пару и повторное открытие файловой области штатной подготовкой редактора Moodle. */
    private function assert_native_html(int $courseid, string $expected): void {
        global $DB, $CFG;

        $native = $DB->get_record('course', ['id' => $courseid], 'id,summary,summaryformat', MUST_EXIST);
        self::assertSame($expected, $native->summary);
        self::assertSame((int) FORMAT_HTML, (int) $native->summaryformat);
        self::assertStringNotContainsString('draftfile.php', $native->summary);

        $context = course::instance($courseid);
        self::assertSame(self::CONTENT, $this->file($context->id, 'course', 'summary', 0)->get_content());
        $options = [
            'context' => $context, 'maxfiles' => EDITOR_UNLIMITED_FILES, 'subdirs' => 0,
            'maxbytes' => $CFG->maxbytes, 'noclean' => true, 'trusttext' => false,
        ];
        $editor = file_prepare_standard_editor($native, 'summary', $options, $context, 'course', 'summary', 0)->summary_editor;
        self::assertSame((int) FORMAT_HTML, (int) $editor['format']);
        self::assertStringContainsString($this->reopened_draft_url((int) $editor['itemid']), $editor['text']);
        $file = $this->file($this->user_context(), 'user', 'draft', (int) $editor['itemid']);
        self::assertSame(self::CONTENT, $file->get_content());
    }

    /** Проверяет сброс пары и всех файловых записей, включая каталог области. */
    private function assert_snapshot_cleared(stdClass $job): void {
        self::assertNull($job->newsummary);
        self::assertNull($job->newsummaryformat);
        $files = get_file_storage()->get_area_files(system::instance()->id, 'mod_smoothlingua', 'importsummary', $job->id);
        self::assertSame([], $files);
    }

    /** @return array Снимок пользовательской области, позволяющий заметить оставленный рабочий черновик. */
    private function draft_metadata(): array {
        global $DB;
        return $DB->get_records_menu('files', [
            'contextid' => $this->user_context(), 'component' => 'user', 'filearea' => 'draft',
        ], 'id', 'id,pathnamehash');
    }

    /** Отключает постановку продолжения после нативного создания курса, чтобы проверить атомарность шага. */
    private function fail_successor_enqueue(stdClass $piece): void {
        $info = plugin_manager::instance()->get_plugin_info('mod_smoothlingua');
        $deprecated = $info->deprecatedtype;
        $info->deprecatedtype = true;
        try {
            $this->run_piece($piece);
            self::fail('Ожидалась ошибка постановки следующей фоновой порции.');
        } catch (moodle_exception $exception) {
            self::assertSame('importio', $exception->errorcode);
        } finally {
            $info->deprecatedtype = $deprecated;
        }
    }

    /** Принимает настоящий ZIP и выполняет подготовительные порции до запроса выбора. */
    private function await_course_choice(int $version = 1): stdClass {
        $itemid = file_get_unused_draft_itemid();
        $archive = get_file_packer('application/zip')->archive_to_storage(
            $this->package($version),
            $this->user_context(),
            'user',
            'draft',
            $itemid,
            '/',
            'summary-import.zip',
            $this->userid(),
            false,
        );
        self::assertInstanceOf(stored_file::class, $archive);
        $job = $this->run_until_idle(submissions::accept($this->userid(), $itemid));
        self::assertSame('awaitingchoice', $job->status, "$job->errorcode $job->errorparams");
        self::assertSame('course', status_page::get((int) $job->id, $this->userid())['pending']['type']);
        return $job;
    }

    /** @return array<string, array{string}> Пакет с одним уроком, одинаковым ID и явно заданной версией. */
    private function package(int $version): array {
        $created = '2026-01-11T12:15:00Z';
        $lesson = [
            'id' => 'summary-test', 'title' => 'Summary test', 'subtitle' => null, 'createdAt' => $created,
            'lineCount' => 10, 'version' => $version,
        ];
        $manifest = ['formatVersion' => '1.0', 'createdAt' => $created, 'course' => [
            'title' => 'Summary manifest title', 'unit' => ['title' => 'Unit', 'sections' => [], 'lessons' => [
                $lesson + ['order' => '1', 'fileName' => 'l001.json'],
            ]],
        ]];
        $node = ['id' => 'node', 'type' => 'multifill', 'flags' => (object) [], 'nodes' => [], 'data' => [
            ['type' => 'text', 'role' => 'body', 'value' => "_____{revision $version}", 'answers' => [], 'hint' => ''],
        ]];
        $document = ['formatVersion' => '1.0', 'document' => $lesson + [
            'pages' => [['id' => 'Page', 'title' => null, 'nodes' => [$node]]],
        ]];
        return [
            'manifest.json' => [json_encode($manifest, JSON_THROW_ON_ERROR)],
            'l001.json' => [json_encode($document, JSON_THROW_ON_ERROR)],
        ];
    }

    /** Исполняет порции плана до проверяемого шага создания курса. */
    private function reach_creation(int $id): stdClass {
        for ($index = 0; $index < 30; $index++) {
            $piece = $this->active($this->job($id));
            if ($piece->phase === 'createcourse') {
                return $piece;
            }
            $this->run_piece($piece);
        }
        self::fail('Импорт не достиг шага создания курса.');
    }

    /** Исполняет активные порции до остановки, с конечным пределом при ошибке продолжения. */
    private function run_until_idle(int $id): stdClass {
        for ($index = 0; $index < 150; $index++) {
            $job = $this->job($id);
            if ($job->activepieceid === null) {
                return $job;
            }
            $this->run_piece($this->active($job));
        }
        self::fail('Импорт не остановился после 150 порций.');
    }

    /** Проверяет успешный терминальный результат без незамеченного ожидания решения. */
    private function assert_published(int $id): stdClass {
        $job = $this->run_until_idle($id);
        self::assertSame('done', $job->status, "$job->pendingaction $job->errorcode $job->errorparams");
        self::assertGreaterThan(0, (int) $job->timecleaned);
        return $job;
    }

    /** Завершает подтверждённое удаление журнала штатным фоновым восстановлением. */
    private function purge(int $id): void {
        global $DB;

        for ($index = 0; $index < 8; $index++) {
            if (!$DB->record_exists('smoothlingua_import', ['id' => $id])) {
                return;
            }
            $DB->set_field('smoothlingua_import', 'nextcheck', time() - 1, ['id' => $id]);
            recovery::run(hrtime(true) + deadline::profile()['maxfreshworkns']);
        }
        self::assertFalse($DB->record_exists('smoothlingua_import', ['id' => $id]));
    }

    /** Читает текущее состояние принятого задания. */
    private function job(int $id): stdClass {
        global $DB;
        return $DB->get_record('smoothlingua_import', ['id' => $id], '*', MUST_EXIST);
    }

    /** Читает активную порцию того же задания и требует реального исполнителя. */
    private function active(stdClass $job): stdClass {
        global $DB;
        self::assertNotNull($job->activepieceid);
        $piece = $DB->get_record('smoothlingua_imp_piece', ['id' => $job->activepieceid, 'importid' => $job->id], '*', MUST_EXIST);
        self::assertGreaterThan(0, (int) $piece->taskid);
        return $piece;
    }

    /** Запускает реальный рабочий процесс с подтверждённым идентификатором задачи. */
    private function run_piece(stdClass $piece): void {
        global $USER;

        $actor = $USER;
        try {
            worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + deadline::profile()['maxfreshworkns']);
        } finally {
            $this->setUser($actor);
        }
    }

    /** Кладёт тестовые байты в указанную реальную файловую область Moodle. */
    private function put_file(int $contextid, string $component, string $area, int $id, string $contents): stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => $contextid, 'component' => $component, 'filearea' => $area,
            'itemid' => $id, 'filepath' => '/', 'filename' => self::ATTACHMENT, 'userid' => $this->userid(),
        ], $contents);
    }

    /** Читает обязательное вложение по полному ключу File API. */
    private function file(int $contextid, string $component, string $area, int $id): stored_file {
        $file = get_file_storage()->get_file($contextid, $component, $area, $id, '/', self::ATTACHMENT);
        self::assertInstanceOf(stored_file::class, $file);
        return $file;
    }

    /** Возвращает URL вложения в текущем штатном режиме slasharguments. */
    private function draft_url(int $itemid): string {
        return url::make_draftfile_url($itemid, '/', self::ATTACHMENT)->out(false);
    }

    /** Возвращает ссылку, которую file_prepare_draft_area() восстанавливает из @@PLUGINFILE@@. */
    private function reopened_draft_url(int $itemid): string {
        $url = new url('/draftfile.php');
        $path = '/' . $this->user_context() . '/user/draft/' . $itemid . '/' . self::ATTACHMENT;
        $url->set_slashargument($path, supported: true);
        return $url->out(false);
    }

    /** Возвращает ID инициатора импорта с активным сеансом теста. */
    private function userid(): int {
        global $USER;
        return (int) $USER->id;
    }

    /** Возвращает ID пользовательского контекста инициатора. */
    private function user_context(): int {
        return user::instance($this->userid())->id;
    }
}
