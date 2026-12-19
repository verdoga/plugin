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

/**
 * Интеграционные проверки подготовки multifill из черновой области до публикации.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\import;

use advanced_testcase;
use core\context\course;
use core\context\coursecat;
use core\context\module;
use core\context\system;
use core\context\user;
use core\task\manager;
use core_courseformat\base as course_format;
use mod_smoothlingua\fixture_data;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\task\process_import_piece;
use mod_smoothlingua\task\reconcile_reviews;
use moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use stored_file;
use ZipArchive;

require_once(__DIR__ . '/../../fixture_data.php');

/** Проверяет сохраняемые позиции между штатными запусками обработчика. */
#[CoversClass(prepare::class)]
final class prepare_multifill_test extends advanced_testcase {
    /** @var string Заголовок единственного доступного курса в манифесте. */
    private const string COURSE = 'Multifill preparation';

    /** @var string Время формирования всех документов одного синтетического пакета. */
    private const string CREATED = '2026-01-11T12:15:00Z';

    /** @var array Полный состав контрольной точки worker, включая пустые поля. */
    private const array FIELDS = [
        'planscopeid', 'importlessonid', 'nodecontentid', 'dataid', 'assetid', 'assetstart', 'assetend',
        'inputoffset', 'outputoffset', 'cursorstate', 'snapshotpieceid',
    ];

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $this->getDataGenerator()->create_course(['fullname' => self::COURSE, 'format' => 'topics']);
    }

    /**
     * @param list<string> $answers Исходные ответы элемента body.
     * @return array Исходная нода формата Lesson.
     */
    private static function node(string $id, string $body, array $answers = []): array {
        return [
            'id' => $id,
            'type' => 'multifill',
            'flags' => (object) [],
            'data' => [['type' => 'text', 'role' => 'body', 'value' => $body, 'answers' => $answers, 'hint' => '']],
            'nodes' => [],
        ];
    }

    /**
     * @param list<list<array>> $lessons Ноды страниц в порядке уроков одного юнита.
     * @param int $version Ожидаемая входная ревизия всех уроков.
     * @param int $padding Число пробелов JSON для пересечения границы копирования ZIP.
     * @param bool $nested Поместить уроки в подраздел юнита.
     * @param string|null $subtitle Подзаголовок каждого урока в обеих исходных записях.
     * @return string Путь к готовому тестовому ZIP.
     */
    private function package(array $lessons, int $version, int $padding, bool $nested, ?string $subtitle = null): string {
        $path = make_request_directory() . '/package.zip';
        $archive = new ZipArchive();
        self::assertTrue($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $listed = [];
        foreach ($lessons as $index => $nodes) {
            $number = $index + 1;
            $name = sprintf('l%03d.json', $number);
            $metadata = [
                'id' => "lesson-$number", 'title' => "Lesson $number", 'subtitle' => $subtitle,
                'createdAt' => self::CREATED, 'lineCount' => 10, 'version' => $version,
            ];
            $listed[] = $metadata + ['order' => (string) $number, 'fileName' => $name];
            $page = ['id' => 'one', 'title' => null, 'nodes' => $nodes];
            $document = ['formatVersion' => '1.0', 'document' => $metadata + ['pages' => [$page]]];
            $json = json_encode($document, JSON_THROW_ON_ERROR);
            self::assertTrue($archive->addFromString($name, $json . str_repeat(' ', $padding)));
            self::assertTrue($archive->setCompressionName($name, ZipArchive::CM_STORE));
        }
        $unit = [
            'title' => 'Unit',
            'lessons' => $nested ? [] : $listed,
            'sections' => $nested ? [['title' => 'Dialogue', 'lessons' => $listed]] : [],
        ];
        $manifest = [
            'formatVersion' => '1.0', 'createdAt' => self::CREATED, 'course' => ['title' => self::COURSE, 'unit' => $unit],
        ];
        self::assertTrue($archive->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        self::assertTrue($archive->close());
        return $path;
    }

    /** Подаёт готовый ZIP из пользовательского черновика. */
    private function submit_archive(string $path): int {
        global $USER;

        $itemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_pathname([
            'contextid' => user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $itemid, 'filepath' => '/', 'filename' => 'package.zip', 'userid' => $USER->id,
        ], $path);
        return submissions::accept((int) $USER->id, $itemid);
    }

    /** Подаёт отдельно собранный пакет с указанными уроками. */
    private function submit(array $lessons, int $version = 1, int $padding = 0, bool $nested = false): int {
        return $this->submit_archive($this->package($lessons, $version, $padding, $nested));
    }

    /** Читает состояние отдельной задачи импорта. */
    private function job(int $importid): stdClass {
        global $DB;
        return $DB->get_record('smoothlingua_import', ['id' => $importid], '*', MUST_EXIST);
    }

    /** Перечитывает именно разрешённую на этот момент порцию из БД. */
    private function active(int $importid): stdClass {
        global $DB;
        $job = $this->job($importid);
        self::assertNotNull($job->activepieceid, "$job->status $job->errorcode $job->errorparams");
        return $DB->get_record('smoothlingua_imp_piece', ['id' => $job->activepieceid, 'importid' => $importid], '*', MUST_EXIST);
    }

    /** Выполняет порцию как отдельный cron-запрос и возвращает сеанс инициатора формы. */
    private function run_piece(stdClass $piece): void {
        global $PAGE, $USER;
        $browseruser = $USER;
        $browserpage = $PAGE;
        try {
            worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + deadline::profile()['maxfreshworkns']);
        } finally {
            $this->setUser($browseruser);
            $PAGE = $browserpage;
        }
    }

    /** Исполняет только предшествующие указанной операции порции. */
    private function reach(int $importid, string $phase): stdClass {
        for ($count = 0; $count < 1000; $count++) {
            $piece = $this->active($importid);
            if ($piece->phase === $phase) {
                return $piece;
            }
            $this->run_piece($piece);
            $job = $this->job($importid);
            if ($piece->phase === 'coursechoice' && $job->pendingaction === 'course') {
                $this->choose_existing($job, $this->matching_course());
            }
        }
        self::fail("Не достигнут этап $phase.");
    }

    /** Проверяет итог завершённой уборки. */
    private function finish(int $importid, string $expected): stdClass {
        $this->run_piece($this->reach($importid, 'finish'));
        $job = $this->job($importid);
        self::assertSame($expected, $job->status, "$job->errorcode $job->errorparams");
        self::assertNull($job->activepieceid);
        return $job;
    }

    /** @return array<string,int|string|null> Типизированная позиция очереди по контракту prepare. */
    private static function position(stdClass $piece): array {
        $fields = [];
        foreach (self::FIELDS as $name) {
            $value = $piece->$name;
            $fields[$name] = $name === 'cursorstate' || $value === null ? $value : (int) $value;
        }
        return $fields;
    }

    /** Проверяет исход B, штатный перенос исполнителя, восстановление и ограждение старого taskid. */
    private function defer_and_recover(stdClass $piece): stdClass {
        global $DB;
        $id = (int) $piece->id;
        $importid = (int) $piece->importid;
        $position = self::position($piece);
        $result = prepare::step($id, hrtime(true));
        self::assertSame('deferred', $result['status']);
        self::assertSame($piece->phase, $result['nextphase']);
        unset($result['status'], $result['nextphase']);
        self::assertEqualsCanonicalizing(array_keys($position), array_keys($result));
        foreach ($position as $field => $value) {
            self::assertSame($value, $result[$field], $field);
        }
        worker::run($id, (int) $piece->taskid, hrtime(true));
        $deferred = $this->active($importid);
        self::assertSame($id, (int) $deferred->id);
        self::assertSame('importdefer_budget', $deferred->errorcode);
        self::assertNotSame((int) $piece->taskid, (int) $deferred->taskid);
        self::assertSame($position, self::position($deferred));

        // Удаление ожидающего исполнителя воспроизводит исход, который обнаруживает recovery.
        manager::delete_adhoc_task((int) $deferred->taskid);
        $DB->set_field('smoothlingua_import', 'nextcheck', time() - 1, ['id' => $importid]);
        recovery::run(hrtime(true) + deadline::profile()['maxfreshworkns']);
        $next = $this->active($importid);
        self::assertSame($id, (int) $next->id);
        self::assertNotSame((int) $deferred->taskid, (int) $next->taskid);
        $this->run_piece($deferred);
        self::assertEquals($next, $this->active($importid));
        self::assertSame($position, self::position($next));
        return $next;
    }

    /** Позиция новой эпохи сохраняется до последнего байта ZIP и остаётся в первом receipt. */
    public function test_copy_marker_survives_slices_and_recovery(): void {
        global $DB;
        $bytes = deadline::profile()['maxsliceinputbytes'];
        $id = $this->submit([[self::node('small', 'text')]], padding: $bytes);
        $first = $this->active($id);
        self::assertSame('multifill-v1', $first->cursorstate);
        $this->run_piece($first);
        $next = $this->active($id);
        self::assertSame('copyzip', $next->phase);
        self::assertSame('multifill-v1', $next->cursorstate);
        self::assertGreaterThan(0, (int) $next->inputoffset);
        self::assertSame((int) $next->inputoffset, (int) $next->outputoffset);
        $this->defer_and_recover($next);
        $index = $this->reach($id, 'zipindex');
        self::assertNull($index->cursorstate);
        self::assertSame(0, (int) $index->inputoffset);
        $receipts = $DB->get_records('smoothlingua_imp_piece', ['importid' => $id, 'phase' => 'copyzip'], 'sortindex');
        self::assertGreaterThanOrEqual(2, count($receipts));
        foreach ($receipts as $receipt) {
            self::assertSame('done', $receipt->status);
            self::assertSame('multifill-v1', $receipt->cursorstate);
        }
    }

    /** Две последовательные порции новой эпохи обязаны сохранить полную точку и оба плановых ID. */
    public function test_ready_continuations_keep_plan_and_publish_complete_keys(): void {
        global $DB;
        $many = str_repeat('_____{one}{two} ', 300);
        $id = $this->submit([[self::node('many', $many, ['source-key'])]]);
        $begin = $this->reach($id, 'lessonbegin');
        $this->run_piece($begin);
        $content = $DB->get_record('smoothlingua_content', [
            'importlessonid' => $begin->importlessonid, 'status' => 'building',
        ], 'id,renderformat', MUST_EXIST);
        self::assertSame('multifill', $content->renderformat);
        $first = $this->reach($id, 'lessonready');
        self::assertSame('records', $first->cursorstate);
        self::assertGreaterThan(0, (int) $first->snapshotpieceid);
        $piece = $this->defer_and_recover($first);
        for ($i = 0; $i < 2; $i++) {
            $this->run_piece($piece);
            $next = $this->assert_ready_continuation($piece);
            $piece = $i === 0 ? $this->defer_and_recover($next) : $next;
        }
        $this->finish($id, 'done');
        self::assertSame('multifill', $DB->get_field('smoothlingua_content', 'renderformat', [
            'id' => $content->id, 'importlessonid' => $first->importlessonid, 'status' => 'published',
        ], MUST_EXIST));
        $this->assert_published_keys((int) $first->importlessonid);
    }

    /** Сверяет исход закрытой порции и вход нового исполнителя с идентичностью урока. */
    private function assert_ready_continuation(stdClass $piece): stdClass {
        global $DB;
        $next = $this->active((int) $piece->importid);
        self::assertSame('lessonready', $next->phase);
        self::assertGreaterThan((int) $piece->id, (int) $next->id);
        self::assertNotSame((int) $piece->taskid, (int) $next->taskid);
        self::assertStringStartsWith('mf-', $next->cursorstate);
        $closed = $DB->get_record('smoothlingua_imp_piece', ['id' => $piece->id], '*', MUST_EXIST);
        self::assertSame('done', $closed->status);
        self::assertSame(self::position($closed), self::position($next));
        self::assertNotSame(self::position($piece), self::position($next));
        foreach (['planscopeid', 'importlessonid'] as $field) {
            self::assertGreaterThan(0, (int) $piece->$field);
            self::assertSame((int) $piece->$field, (int) $next->$field);
        }
        foreach (['assetid', 'assetstart', 'assetend', 'snapshotpieceid'] as $field) {
            self::assertNull($next->$field);
        }
        $lesson = $DB->get_record('smoothlingua_imp_lesson', ['id' => $next->importlessonid], '*', MUST_EXIST);
        self::assertNull($lesson->timeprepared);
        self::assertNull($lesson->timepublished);
        return $next;
    }

    /** Сверяет источник, отдельные ключи и однозначность gap по опубликованному API. */
    private function assert_published_keys(int $importlessonid): void {
        global $DB;
        $this->setAdminUser();
        $cmid = (int) $DB->get_field('smoothlingua_imp_lesson', 'cmid', ['id' => $importlessonid], MUST_EXIST);
        $nodeid = reader::resolve_node_id($cmid, 'many');
        self::assertNotNull($nodeid);
        $keys = reader::read_answer_keys($cmid, $nodeid);
        $bodies = array_values(array_filter($keys, static fn(array $key): bool => $key['datarole'] === 'body'));
        self::assertSame([['source-key']], array_column($bodies, 'answers'));
        $gaps = array_values(array_filter($keys, static fn(array $key): bool => $key['datarole'] === 'gap'));
        self::assertSame(range(1, 300), array_column($gaps, 'inputindex'));
        self::assertCount(300, array_unique(array_column($gaps, 'dataid')));
        self::assertSame(array_fill(0, 300, ['one', 'two']), array_column($gaps, 'answers'));
        $node = reader::read_page($cmid)['nodes'][0];
        self::assertTrue($node['checkable']);
        self::assertSame(array_column($gaps, 'dataid'), array_column($node['gaps'], 'dataid'));
    }

    /** Готовность требует верной области квитанции и сверки сохранённого числа событий с файловой точкой. */
    public function test_ready_requires_matching_emit_receipt_and_physical_eof(): void {
        global $DB;
        $id = $this->submit([[self::node('check', '_____{K}')]]);
        $piece = $this->reach($id, 'lessonready');
        $receipt = $DB->get_record('smoothlingua_imp_piece', ['id' => $piece->snapshotpieceid], '*', MUST_EXIST);
        self::assertSame('lessonemit', $receipt->phase);
        self::assertSame((int) $receipt->id, (int) $receipt->snapshotpieceid);
        $DB->set_field('smoothlingua_imp_piece', 'planscopeid', null, ['id' => $receipt->id]);
        $this->assert_rejected_receipt($piece);
        $DB->set_field('smoothlingua_imp_piece', 'planscopeid', $receipt->planscopeid, ['id' => $receipt->id]);
        foreach ([$piece, $receipt] as $row) {
            $DB->set_field('smoothlingua_imp_piece', 'outputoffset', (int) $row->outputoffset + 1, ['id' => $row->id]);
        }
        $this->assert_rejected_receipt($piece);
    }

    /** Поддельная ссылка или точка на диске не переводит урок в готовое состояние. */
    private function assert_rejected_receipt(stdClass $piece): void {
        global $DB;
        try {
            prepare::step((int) $piece->id, hrtime(true) + deadline::profile()['maxfreshworkns']);
            self::fail('Подменённая контрольная точка принята.');
        } catch (moodle_exception $exception) {
            self::assertSame('importworkspacemissing', $exception->errorcode);
        }
        $lesson = $DB->get_record('smoothlingua_imp_lesson', ['id' => $piece->importlessonid], '*', MUST_EXIST);
        self::assertSame('building', $lesson->status);
        self::assertNull($lesson->timeprepared);
    }

    /** Отзыв роли у действительного автора между выдачей записей и готовностью запрещает обработку урока. */
    public function test_ready_rechecks_import_permission_of_original_author(): void {
        global $DB;
        $context = system::instance();
        $manager = $DB->get_record('role', ['shortname' => 'manager'], '*', MUST_EXIST);
        $actor = $this->getDataGenerator()->create_user();
        assign_capability('moodle/site:config', CAP_ALLOW, $manager->id, $context->id, true);
        role_assign($manager->id, $actor->id, $context->id);
        $this->setUser($actor);
        $id = $this->submit([[self::node('private', '_____{K}')]]);
        $ready = $this->reach($id, 'lessonready');
        $this->setAdminUser();
        role_unassign($manager->id, $actor->id, $context->id);
        self::assertFalse(has_capability('mod/smoothlingua:import', $context, $actor->id));
        $this->run_piece($ready);
        $job = $this->finish($id, 'failed');
        self::assertSame('importpermissiondenied', $job->errorcode);
        $lesson = $DB->get_record('smoothlingua_imp_lesson', ['id' => $ready->importlessonid], '*', MUST_EXIST);
        self::assertNull($lesson->timeprepared);
        self::assertNull($lesson->timepublished);
    }

    /** Повреждённый курсор первой порции приводит к отказу и штатной уборке. */
    public function test_invalid_cursor_rejects_initial_copy(): void {
        global $DB;
        $id = $this->submit([[self::node('initial', '_____{answer}')]]);
        $first = $this->active($id);
        self::assertSame('copyzip', $first->phase);
        $DB->set_field('smoothlingua_imp_piece', 'cursorstate', 'invalid-cursor', ['id' => $first->id]);
        $this->assert_copy_receipt_rejection($id, $first);
    }

    /** Действительное отсутствие системного ZIP отклоняет первую порцию и запускает уборку. */
    public function test_missing_archive_rejects_initial_copy(): void {
        $id = $this->submit([[self::node('initial', '_____{answer}')]]);
        get_file_storage()->delete_area_files(system::instance()->id, 'mod_smoothlingua', 'importzip', $id);

        $this->run_piece($this->active($id));
        self::assertSame('cleantree', $this->active($id)->phase);
        $job = $this->finish($id, 'failed');
        self::assertSame('importworkspacemissing', $job->errorcode);
        self::assertSame('archive', json_decode($job->errorparams, true, flags: JSON_THROW_ON_ERROR)['reason']);
        self::assertDirectoryDoesNotExist(workspace_path::job($id));
    }

    /** Проверяет уборку отклонённой ревизии и сохранность действующих публикаций. */
    private function assert_copy_receipt_rejection(int $id, stdClass $piece): void {
        global $DB;
        $published = $DB->get_records('smoothlingua_content', ['status' => 'published'], 'id');
        $pointers = $DB->get_records_select_menu(
            'smoothlingua_lesson',
            'currentcontentid IS NOT NULL',
            [],
            'id',
            'id,currentcontentid',
        );
        $this->run_piece($piece);
        self::assertSame('cleantree', $this->active($id)->phase);
        $job = $this->finish($id, 'failed');
        self::assertSame('importworkspacemissing', $job->errorcode);
        self::assertGreaterThan(0, (int) $job->timecleaned);
        self::assertEquals($published, $DB->get_records('smoothlingua_content', [], 'id'));
        self::assertSame($pointers, $DB->get_records_select_menu(
            'smoothlingua_lesson',
            'currentcontentid IS NOT NULL',
            [],
            'id',
            'id,currentcontentid',
        ));
    }

    /** @return array<string,array{string,string|int}> Отличия от собственной подтверждённой первой порции. */
    public static function mismatched_copy_receipts(): array {
        return [
            'регистр метки' => ['cursorstate', 'MULTIFILL-V1'],
            'неподтверждённая порция' => ['status', 'queued'],
            'другая операция' => ['phase', 'zipindex'],
            'более поздняя порция' => ['sortindex', 1000],
        ];
    }

    /** Даже точная квитанция соседнего задания не включает multifill для этого урока. */
    #[DataProvider('mismatched_copy_receipts')]
    public function test_reservation_and_ready_require_matching_copy_receipt(string $field, string|int $value): void {
        global $DB;
        $otherid = $this->submit([[self::node('neighbour', '_____{valid}')]]);
        $id = $this->submit([[self::node('target', '_____{answer}{}')]]);
        $this->run_piece($this->active($otherid));
        self::assertSame('multifill-v1', $DB->get_field('smoothlingua_imp_piece', 'cursorstate', [
            'importid' => $otherid, 'sortindex' => 1, 'phase' => 'copyzip', 'status' => 'done',
        ], MUST_EXIST));
        $first = $this->active($id);
        $begin = $this->reach($id, 'lessonbegin');
        $DB->set_field('smoothlingua_imp_piece', $field, $value, ['id' => $first->id]);
        $this->assert_copy_receipt_rejection($id, $begin);
    }

    /** Повреждённая квитанция перед готовностью закрывает публикацию замены и удаляет подготовленную ревизию. */
    public function test_invalid_copy_receipt_rejects_replacement_before_ready(): void {
        global $DB;
        $this->finish($this->submit([[self::node('target', '_____{original}')]]), 'done');
        self::assertEquals(1, $DB->count_records('smoothlingua_content', ['status' => 'published']));
        $this->setAdminUser();
        $id = $this->submit([[self::node('target', '_____{replacement}')]], version: 2);
        $first = $this->active($id);
        $ready = $this->reach($id, 'lessonready');
        self::assertTrue($DB->record_exists('smoothlingua_content', [
            'importlessonid' => $ready->importlessonid,
            'status' => 'building',
        ]));
        $DB->set_field('smoothlingua_imp_piece', 'cursorstate', 'invalid-cursor', ['id' => $first->id]);
        $this->assert_copy_receipt_rejection($id, $ready);
    }

    /** Ошибка последней ноды второго урока оставляет обе текущие публикации на прежних ревизиях. */
    public function test_last_malformed_node_blocks_whole_replacement(): void {
        global $DB;
        $source = fixture_data::cases('phpunit/import/prepare-package.json', ['original', 'replacement']);
        $lessons = [[self::node(...$source['original'][0])], [self::node(...$source['original'][1])]];
        $this->finish($this->submit($lessons), 'done');
        $published = $DB->get_records_menu('smoothlingua_lesson', [], 'id', 'id,currentcontentid');
        self::assertCount(2, $published);
        foreach ($published as $contentid) {
            self::assertGreaterThan(0, (int) $contentid);
        }
        $lessons[0][0] = self::node(...$source['replacement'][0]);
        $lessons[1][] = self::node(...$source['replacement'][1]);
        $this->setAdminUser();
        $id = $this->submit($lessons, version: 2);
        $job = $this->finish($id, 'failed');
        self::assertSame('multifillmarkup', $job->errorcode);
        $details = json_decode($job->errorparams, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('l002.json', $details['entryname']);
        self::assertSame('последняя', $details['nodesourceid']);
        self::assertSame(2, $details['line']);
        self::assertSame(3, $details['column']);
        self::assertSame(6, $details['byteoffset']);
        self::assertSame($published, $DB->get_records_menu('smoothlingua_lesson', [], 'id', 'id,currentcontentid'));
        self::assertFalse($DB->record_exists('smoothlingua_imp_piece', ['importid' => $id, 'phase' => 'coursepreflight']));
        $prepared = $DB->get_records_menu('smoothlingua_imp_lesson', ['importid' => $id], 'entryname', 'entryname,timeprepared');
        self::assertNotNull($prepared['l001.json']);
        self::assertNull($prepared['l002.json']);
    }

    /** Возвращает заранее созданную цель для проверок, не связанных с выбором курса. */
    private function matching_course(): int {
        global $DB;
        return (int) $DB->get_field('course', 'id', ['fullname' => self::COURSE], MUST_EXIST);
    }

    /** Доводит обработку ZIP до ожидания явного решения. */
    private function await_target(int $importid): stdClass {
        $this->run_piece($this->reach($importid, 'coursechoice'));
        $job = $this->job($importid);
        self::assertSame('awaitingchoice', $job->status);
        self::assertSame('course', $job->pendingaction);
        self::assertNull($job->courseid);
        self::assertNull($job->activepieceid);
        return $job;
    }

    /** @return array{type:string,courseid:int,visible:null} Ответ с сохранением видимости цели. */
    private function existing_choice(int $courseid): array {
        return ['type' => 'course', 'courseid' => $courseid, 'visible' => null];
    }

    /** Привязывает явно выбранную существующую цель. */
    private function choose_existing(stdClass $job, int $courseid): void {
        self::assertSame('accepted', choices::submit(
            (int) $job->id,
            (int) $job->userid,
            (int) $job->choiceversion,
            $this->existing_choice($courseid),
        ));
    }

    /** @return array Действительный ответ на создание курса с пустым штатным редактором. */
    private function creation_choice(int $categoryid, string $fullname, string $shortname, bool $visible): array {
        return [
            'type' => 'createcourse', 'categoryid' => $categoryid, 'fullname' => $fullname,
            'shortname' => $shortname, 'visible' => $visible,
            'summaryeditor' => ['text' => '', 'format' => (int) FORMAT_MOODLE, 'itemid' => file_get_unused_draft_itemid()],
        ];
    }

    /** Позднее совпадение не перехватывает подтверждённое создание курса. */
    public function test_new_course_decision_does_not_bind_late_single_match(): void {
        global $DB;

        $DB->set_field('course', 'fullname', 'Other course', ['id' => $this->matching_course()]);
        $category = $this->getDataGenerator()->create_category();
        $id = $this->submit([[self::node('target', '_____{answer}')]]);
        $job = $this->await_target($id);
        $userid = (int) $job->userid;
        $version = (int) $job->choiceversion;
        $choice = $this->creation_choice((int) $category->id, self::COURSE, 'new', false);
        $tasks = count(manager::get_adhoc_tasks(process_import_piece::class));
        self::assertSame('accepted', choices::submit($id, $userid, $version, $choice));
        $classify = $this->active($id);
        self::assertSame('classify', $classify->phase);
        self::assertSame('duplicate', choices::submit($id, $userid, $version, $choice));
        self::assertEquals($classify, $this->active($id));
        self::assertCount($tasks + 1, manager::get_adhoc_tasks(process_import_piece::class));

        $target = $this->getDataGenerator()->create_course(['fullname' => self::COURSE, 'format' => 'topics']);
        $create = $this->reach($id, 'createcourse');
        $this->run_piece($create);
        $created = $this->job($id);
        self::assertEquals(1, $created->createdcourse);
        self::assertNotEquals($target->id, $created->courseid);
        $this->run_piece($create);
        self::assertSame(1, $DB->count_records('course', ['shortname' => 'new', 'category' => $category->id]));
        self::assertEquals($created->courseid, $this->finish($id, 'done')->courseid);
        self::assertFalse($DB->record_exists('smoothlingua', ['course' => $target->id]));
    }

    /** Оба точных совпадения остаются подсказками до явного решения. */
    public function test_initial_course_choice_preserves_both_matches(): void {
        global $DB;

        $firstid = $this->matching_course();
        $second = $this->getDataGenerator()->create_course(['fullname' => self::COURSE, 'format' => 'topics']);
        $id = $this->submit([[self::node('target', '_____{answer}')]]);
        $job = $this->await_target($id);
        $pending = status_page::get($id, (int) $job->userid, coursesearch: '')['pending'];
        self::assertSame('course', $pending['type']);
        self::assertEqualsCanonicalizing([$firstid, (int) $second->id], array_column($pending['options'], 'courseid'));
        self::assertSame([true, true], array_column($pending['options'], 'exact'));
        self::assertFalse($DB->record_exists('smoothlingua', ['course' => $firstid]));
        self::assertFalse($DB->record_exists('smoothlingua', ['course' => $second->id]));
    }

    /** Скрытие категории после подтверждения видимости снова открывает форму выбора цели. */
    public function test_new_course_choice_reopens_if_category_is_hidden(): void {
        global $DB;

        $category = $this->getDataGenerator()->create_category();
        $id = $this->submit([[self::node('target', '_____{answer}')]]);
        $job = $this->await_target($id);
        $userid = (int) $job->userid;
        $version = (int) $job->choiceversion;
        $choice = $this->creation_choice((int) $category->id, 'Selected name', 'new', true);
        self::assertSame('accepted', choices::submit($id, $userid, $version, $choice));
        \core_course_category::get($category->id)->hide();

        $this->run_piece($this->reach($id, 'createcourse'));
        $new = $this->job($id);
        self::assertSame('course', $new->pendingaction);
        self::assertGreaterThan($version, (int) $new->choiceversion);
        self::assertNull($new->courseid);
        self::assertSame('Selected name', $new->newfullname);
        self::assertFalse($DB->record_exists('course', ['shortname' => 'new']));
        self::assertSame('stale', choices::submit($id, $userid, $version, $choice));
        self::assertSame('stale', choices::submit($id, $userid, (int) $new->choiceversion, $choice));
        self::assertEquals($new, $this->job($id));
        $choice['visible'] = false;
        self::assertSame('accepted', choices::submit($id, $userid, (int) $new->choiceversion, $choice));
        $job = $this->finish($id, 'done');
        self::assertEquals(0, $DB->get_field('course', 'visible', ['id' => $job->courseid], MUST_EXIST));
    }

    /** Один ZIP создаёт независимые уроки во всех трёх подтверждённых целях. */
    public function test_same_archive_can_be_published_in_three_courses_and_revised_in_one(): void {
        global $DB;
        $this->configure_course_defaults();
        $generator = $this->getDataGenerator();
        $matching = $this->matching_course();
        $alternate = $generator->create_course([
            'fullname' => 'Weekly destination', 'shortname' => 'week-destination', 'format' => 'weeks',
            'startdate' => 1800000000, 'enddate' => 1802592000, 'automaticenddate' => 0, 'newsitems' => 5,
        ]);
        $alternateid = (int) $alternate->id;
        $coursefields = 'id,format,startdate,enddate,newsitems';
        $originalweeks = $DB->get_record('course', ['id' => $alternateid], $coursefields, MUST_EXIST);
        self::assertSame('weeks', $originalweeks->format);
        self::assertSame(1800000000, (int) $originalweeks->startdate);
        self::assertSame(1802592000, (int) $originalweeks->enddate);
        self::assertSame(5, (int) $originalweeks->newsitems);
        course_format::reset_course_cache($alternateid);
        self::assertSame(0, course_get_format($alternateid)->get_format_options()['automaticenddate']);
        $category = $generator->create_category();
        $bytes = fixture_data::bytes('assets/restore.png');
        $lessons = [[self::node('answer', '_____{original}'), $this->media_node($bytes)]];
        $archive = $this->package($lessons, 1, 0, true, 'Initial subtitle');

        $a = $this->publish_to_existing($archive, $matching, 'done');
        $b = $this->publish_to_existing($archive, $alternateid, 'done');
        course_format::reset_course_cache($alternateid);
        self::assertSame(0, course_get_format($alternateid)->get_format_options()['automaticenddate']);
        $c = $this->publish_to_new_course($archive, (int) $category->id);
        $copies = array_map(fn(stdClass $job): array => $this->publication((int) $job->courseid, 1, $bytes), [$a, $b, $c]);
        foreach (['lessonid', 'instanceid', 'cmid', 'contentid', 'nodeid', 'assetid', 'fileid'] as $field) {
            self::assertCount(3, array_unique(array_column($copies, $field)), $field);
        }
        $this->assert_asset_access_is_course_scoped($a, $b, $copies[0], $copies[1]);
        $this->assert_course_subtitles([$a, $b, $c], $copies, ['Initial subtitle', 'Initial subtitle', 'Initial subtitle']);
        $failed = $this->publish_to_existing($archive, $matching, 'failed');
        self::assertSame('revisionmismatch', $failed->errorcode);
        self::assertSame($copies[0], $this->publication($matching, 1, $bytes));

        $lessons[0][0] = self::node('answer', '_____{replacement}');
        $replacement = $this->package($lessons, 2, 0, true, 'Replacement subtitle');
        $this->publish_to_existing($replacement, $matching, 'done');
        $new = $this->publication($matching, 2, $bytes);
        foreach (['lessonid', 'instanceid', 'cmid', 'nodeid'] as $field) {
            self::assertSame($copies[0][$field], $new[$field], $field);
        }
        self::assertNotSame($copies[0]['contentid'], $new['contentid']);
        $this->assert_course_subtitles([$a, $b, $c], $copies, ['Replacement subtitle', 'Initial subtitle', 'Initial subtitle']);
        $this->assert_native_course_defaults((int) $c->courseid, (int) $category->id, true);
        $this->assert_import_removal_is_local($a, $b, $c, $new, $copies[1], $copies[2], $bytes);
        $retainedweeks = $DB->get_record('course', ['id' => $alternateid], $coursefields, MUST_EXIST);
        self::assertSame((array) $originalweeks, (array) $retainedweeks);
        course_format::reset_course_cache($alternateid);
        self::assertSame(0, course_get_format($alternateid)->get_format_options()['automaticenddate']);
    }

    /** Включает отличимые нативные значения по умолчанию и поддержку подразделов этого пакета. */
    private function configure_course_defaults(): void {
        \core\plugininfo\mod::enable_plugin('subsection', 1);
        set_config('courseenddateenabled', 1, 'moodlecourse');
        set_config('courseduration', 2592000, 'moodlecourse');
        set_config('newsitems', 5, 'moodlecourse');
        set_config('coursebinenable', 0, 'tool_recyclebin');
        set_config('categorybinenable', 0, 'tool_recyclebin');
    }

    /** Формирует исходную медианоду того же пакета. */
    private function media_node(string $bytes): array {
        return [
            'id' => 'picture', 'type' => 'media', 'flags' => (object) [], 'nodes' => [],
            'data' => [[
                'type' => 'media', 'role' => 'body', 'hint' => '', 'answers' => [],
                'value' => ['fileName' => 'pixel.png', 'mimeType' => 'image/png', 'content' => base64_encode($bytes)],
            ]],
        ];
    }

    /** Запускает новый импорт того же файла с явным решением по существующему курсу. */
    private function publish_to_existing(string $archive, int $courseid, string $expected): stdClass {
        $this->setAdminUser();
        $id = $this->submit_archive($archive);
        $this->choose_existing($this->await_target($id), $courseid);
        $job = $this->finish($id, $expected);
        self::assertEquals($courseid, $job->courseid);
        self::assertNull($job->coursevisible);
        return $job;
    }

    /** Создаёт третью цель с именами оператора и конечным показом. */
    private function publish_to_new_course(string $archive, int $categoryid): stdClass {
        $this->setAdminUser();
        $id = $this->submit_archive($archive);
        $job = $this->await_target($id);
        $choice = $this->creation_choice($categoryid, 'Selected course name', 'selected-course', true);
        self::assertSame('accepted', choices::submit($id, (int) $job->userid, (int) $job->choiceversion, $choice));
        $this->run_piece($this->reach($id, 'createcourse'));
        $this->assert_native_course_defaults((int) $this->job($id)->courseid, $categoryid, false);
        $this->reach($id, 'finish');
        $this->assert_native_course_defaults((int) $this->job($id)->courseid, $categoryid, false);
        return $this->finish($id, 'done');
    }

    /** Сверяет явные настройки и отсутствие форума в реальных данных Moodle. */
    private function assert_native_course_defaults(int $courseid, int $categoryid, bool $visible): void {
        global $DB;
        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        self::assertEquals($categoryid, $course->category);
        self::assertSame('Selected course name', $course->fullname);
        self::assertSame('selected-course', $course->shortname);
        self::assertSame('topics', $course->format);
        foreach (['startdate', 'enddate', 'newsitems'] as $field) {
            self::assertSame(0, (int) $course->$field, $field);
        }
        self::assertSame((int) $visible, (int) $course->visible);
        self::assertSame((int) $visible, (int) $course->visibleold);
        self::assertFalse($DB->record_exists('forum', ['course' => $courseid, 'type' => 'news']));
        $forumid = $DB->get_field('modules', 'id', ['name' => 'forum'], MUST_EXIST);
        self::assertFalse($DB->record_exists('course_modules', ['course' => $courseid, 'module' => $forumid]));
    }

    /** @return array<string,int> Независимые идентификаторы опубликованного графа и вложения. */
    private function publication(int $courseid, int $version, string $bytes): array {
        global $DB;
        $this->setAdminUser();
        $lesson = $DB->get_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourcekey' => identity::lesson_key('lesson-1'),
        ], '*', MUST_EXIST);
        self::assertSame('lesson-1', $lesson->sourceid);
        $instanceid = (int) $DB->get_field('smoothlingua', 'id', ['course' => $courseid, 'lessonid' => $lesson->id], MUST_EXIST);
        $cm = get_coursemodule_from_instance('smoothlingua', $instanceid, $courseid, false, MUST_EXIST);
        $cmid = (int) $cm->id;
        $contentid = (int) $lesson->currentcontentid;
        self::assertTrue($DB->record_exists('smoothlingua_content', [
            'id' => $contentid, 'lessonid' => $lesson->id, 'version' => $version, 'status' => 'published',
        ]));
        $sourceid = $DB->get_field('smoothlingua_page', 'sourceid', ['contentid' => $contentid], MUST_EXIST);
        self::assertSame('one', $sourceid);
        $nodes = $this->with_fresh_page(static fn(): array => reader::read_page($cmid)['nodes']);
        self::assertSame(['answer', 'picture'], array_column($nodes, 'sourceid'));
        $assetid = (int) $nodes[1]['data'][0]['value']['assetid'];
        $file = get_file_storage()->get_file(
            module::instance($cmid)->id,
            'mod_smoothlingua',
            'lessonasset',
            $assetid,
            '/',
            'asset.png',
        );
        self::assertInstanceOf(stored_file::class, $file);
        self::assertSame($bytes, $file->get_content());
        return [
            'lessonid' => (int) $lesson->id, 'instanceid' => $instanceid, 'cmid' => $cmid,
            'contentid' => $contentid, 'nodeid' => (int) $nodes[0]['nodeid'],
            'assetid' => $assetid, 'fileid' => (int) $file->get_id(),
        ];
    }

    /** Обычное чтение курса получает актуальный подзаголовок из Moodle modinfo. */
    private function assert_course_subtitles(array $jobs, array $copies, array $expected): void {
        foreach ($jobs as $index => $job) {
            $courseid = (int) $job->courseid;
            $cmid = $copies[$index]['cmid'];
            $subtitle = $expected[$index];
            $this->with_fresh_page(static function () use ($courseid, $cmid, $subtitle): void {
                global $PAGE;

                $cm = get_fast_modinfo($courseid)->get_cm($cmid);
                $PAGE->set_course($cm->get_course());
                self::assertStringContainsString($subtitle, $cm->get_formatted_content());
                self::assertSame('Lesson 1', $cm->name);
            });
        }
    }

    /** Равные байты не дают права читать соседнюю публикацию через File API. */
    private function assert_asset_access_is_course_scoped(stdClass $a, stdClass $b, array $copya, array $copyb): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/smoothlingua/lib.php');
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        self::assertTrue($generator->enrol_user($student->id, (int) $b->courseid, 'student'));
        $this->setUser($student);

        $allowed = get_fast_modinfo((int) $b->courseid)->get_cm($copyb['cmid']);
        $denied = get_fast_modinfo((int) $a->courseid)->get_cm($copya['cmid']);
        $allowedcontext = module::instance($allowed->id);
        $deniedcontext = module::instance($denied->id);
        $snapshot = snapshot::read($allowed, $allowedcontext, (int) $student->id);
        self::assertNotNull($snapshot->asset($copyb['assetid']));
        self::assertNull($snapshot->asset($copya['assetid']));
        $args = [(string) $copya['assetid'], 'asset.png'];
        $this->expectOutputString('');
        self::assertFalse($this->with_fresh_page(static fn(): bool => smoothlingua_pluginfile(
            $denied->get_course(), $denied, $deniedcontext, 'lessonasset', $args, false,
        )));
        self::assertFalse($this->with_fresh_page(static fn(): bool => smoothlingua_pluginfile(
            $allowed->get_course(), $allowed, $allowedcontext, 'lessonasset', $args, false,
        )));
        $this->setAdminUser();
    }

    /**
     * Исполняет чтение как отдельный запрос Moodle с собственным контекстом и выводом.
     *
     * @template T
     * @param callable(): T $read Чтение в новой странице.
     * @return T Результат чтения.
     */
    private function with_fresh_page(callable $read): mixed {
        global $COURSE, $OUTPUT, $PAGE;

        [$course, $output, $page] = [$COURSE, $OUTPUT, $PAGE];
        try {
            $PAGE = new \moodle_page();
            return $read();
        } finally {
            [$COURSE, $OUTPUT, $PAGE] = [$course, $output, $page];
        }
    }

    /** Уборка журнала и штатное удаление курса сохраняют публикации и задачи других целей. */
    private function assert_import_removal_is_local(
        stdClass $a,
        stdClass $b,
        stdClass $c,
        array $new,
        array $copyb,
        array $copyc,
        string $bytes,
    ): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        self::assertSame('accepted', workflow::request_cleanup((int) $a->id, (int) $a->userid));
        for ($count = 0; $count < 10 && $DB->record_exists('smoothlingua_import', ['id' => $a->id]); $count++) {
            recovery::run(hrtime(true) + deadline::profile()['maxfreshworkns']);
        }
        self::assertFalse($DB->record_exists('smoothlingua_import', ['id' => $a->id]));
        self::assertSame($new, $this->publication((int) $a->courseid, 2, $bytes));
        self::assertTrue(delete_course((int) $a->courseid, false, false));
        self::assertFalse($DB->record_exists('smoothlingua_lesson', ['id' => $new['lessonid']]));
        self::assertSame($copyb, $this->publication((int) $b->courseid, 1, $bytes));
        self::assertSame($copyc, $this->publication((int) $c->courseid, 1, $bytes));
        foreach ([$b, $c] as $other) {
            $job = $this->job((int) $other->id);
            self::assertEquals($other->courseid, $job->courseid);
            self::assertSame('done', $job->status);
        }
    }

    /** Сохранённый ID переживает паузу, восстановление и смену имени. */
    public function test_confirmed_nonmatching_course_survives_resume_and_recovery(): void {
        global $DB;
        $matching = $this->matching_course();
        $alternate = $this->getDataGenerator()->create_course(['fullname' => 'Explicit destination', 'format' => 'topics']);
        $id = $this->submit([[self::node('target', '_____{answer}')]]);
        $job = $this->await_target($id);
        $actor = (int) $job->userid;
        $this->choose_existing($job, (int) $alternate->id);
        $original = $this->active($id);
        self::assertSame('accepted', workflow::pause($id, $actor));
        $DB->set_field('course', 'fullname', 'Renamed destination', ['id' => $alternate->id]);
        self::assertSame('accepted', workflow::resume($id, $actor));
        $resumed = $this->active($id);
        manager::delete_adhoc_task((int) $resumed->taskid);
        $DB->set_field('smoothlingua_import', 'nextcheck', time() - 1, ['id' => $id]);
        recovery::run(hrtime(true) + deadline::profile()['maxfreshworkns']);
        $recovered = $this->active($id);
        self::assertSame((int) $original->id, (int) $recovered->id);
        self::assertNotEquals($resumed->taskid, $recovered->taskid);
        $this->run_piece($original);
        self::assertEquals($recovered, $this->active($id));
        self::assertEquals($alternate->id, $this->finish($id, 'done')->courseid);
        self::assertFalse($DB->record_exists('smoothlingua', ['course' => $matching]));
    }

    /** Право администрировать импорт не позволяет отвечать за его инициатора. */
    public function test_site_admin_cannot_confirm_another_importers_course_target(): void {
        $target = $this->matching_course();
        [$actor] = $this->delegated_importer();
        $this->setUser($actor);
        $id = $this->submit([[self::node('target', '_____{answer}')]]);
        $pending = $this->await_target($id);
        $this->setAdminUser();
        $admin = (int) get_admin()->id;
        self::assertNotSame($actor, $admin);
        $choice = $this->existing_choice($target);
        $version = (int) $pending->choiceversion;
        $tasks = manager::get_adhoc_tasks(process_import_piece::class);
        $foreign = $this->choice_denial($id, $admin, $version, $choice);
        self::assertSame('nopermissions', $foreign);
        self::assertSame($foreign, $this->choice_denial(PHP_INT_MAX, $admin, $version, $choice));
        self::assertEquals($pending, $this->job($id));
        self::assertEquals($tasks, manager::get_adhoc_tasks(process_import_piece::class));
        $this->setUser($actor);
        $this->choose_existing($pending, $target);
    }

    /** Возвращает публичную диагностику отказа без данных курса или задания. */
    private function choice_denial(int $id, int $userid, int $version, array $choice): string {
        try {
            choices::submit($id, $userid, $version, $choice);
        } catch (moodle_exception $exception) {
            return $exception->errorcode;
        }
        self::fail('Запрос чужого задания не получил отказ в доступе.');
    }

    /** Повреждённое подтверждённое описание останавливает создание нативного курса. */
    public function test_incomplete_summary_snapshot_does_not_create_course(): void {
        global $DB;
        $category = $this->getDataGenerator()->create_category();
        $id = $this->submit([[self::node('target', '_____{answer}')]]);
        $pending = $this->await_target($id);
        $choice = $this->creation_choice((int) $category->id, 'Broken snapshot', 'broken-snapshot', false);
        $choice['summaryeditor']['text'] = 'Confirmed original text';
        self::assertSame('accepted', choices::submit($id, (int) $pending->userid, (int) $pending->choiceversion, $choice));
        $piece = $this->reach($id, 'createcourse');
        self::assertNotNull($this->job($id)->newsummaryformat);
        $DB->set_field('smoothlingua_import', 'newsummaryformat', null, ['id' => $id]);

        $this->run_piece($piece);
        $result = $this->job($id);
        self::assertNull($result->courseid);
        self::assertEquals(0, $result->createdcourse);
        self::assertSame('importworkspacemissing', $result->errorcode);
        self::assertFalse($DB->record_exists('course', ['shortname' => 'broken-snapshot']));
    }

    /** @return array<string,array{bool}> Причины отзыва допуска после исходного просмотра цели. */
    public static function target_access_losses(): array {
        return [
            'запрет в контексте курса' => [false],
            'скрытие родительской категории' => [true],
        ];
    }

    /** Подтверждение ждёт актуальной проверки категории и прав именно своего инициатора. */
    #[DataProvider('target_access_losses')]
    public function test_course_choice_rechecks_access_for_each_owner(bool $hideancestor): void {
        global $DB;
        [$parentid, $categoryid, $courseid] = $this->course_in_nested_category();
        [$restricted, $restrictedrole] = $this->delegated_importer();
        [$allowed, $allowedrole] = $this->delegated_importer();
        $coursecontext = course::instance($courseid);
        $parentcontext = coursecat::instance($parentid);
        foreach ([$restrictedrole, $allowedrole] as $role) {
            assign_capability('moodle/course:viewhiddencourses', CAP_ALLOW, $role, $coursecontext->id, true);
        }
        assign_capability('moodle/category:viewhiddencategories', CAP_ALLOW, $allowedrole, $parentcontext->id, true);
        $before = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        self::assertTrue(choices::can_use_course($before, $restricted));
        $first = $this->prepare_course_choice($restricted);
        $second = $this->prepare_course_choice($allowed);

        $this->restrict_course_target($parentid, $courseid, $restrictedrole, $hideancestor);
        $current = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $category = $DB->get_record('course_categories', ['id' => $categoryid], 'id,visible', MUST_EXIST);
        $parent = $DB->get_record('course_categories', ['id' => $parentid], 'id,visible', MUST_EXIST);
        self::assertSame(!$hideancestor, (bool) $category->visible);
        self::assertSame($hideancestor, has_capability('moodle/course:manageactivities', $coursecontext, $restricted));
        self::assertTrue(has_capability('moodle/course:viewhiddencourses', $coursecontext, $restricted));
        self::assertFalse(choices::can_use_course($current, $restricted));
        self::assertTrue(choices::can_use_course($current, $allowed));
        self::assertFalse(choices::can_use_course_in_category($current, $category, $restricted));
        self::assertTrue(choices::can_use_course_in_category($current, $category, $allowed));
        self::assertFalse(choices::can_use_course_in_category($current, $parent, $allowed));

        $this->setUser($restricted);
        $this->assert_stale_course_choice($first, $courseid);
        $this->setUser($allowed);
        $this->choose_existing($second, $courseid);
        self::assertSame($courseid, (int) $this->job((int) $second->id)->courseid);
        self::assertEquals($first, $this->job((int) $first->id));
    }

    /** Фоновый исполнитель заново проверяет курс и категорию после подтверждения. */
    #[DataProvider('target_access_losses')]
    public function test_revoked_target_permission_cannot_redirect_to_matching_course(bool $hideancestor): void {
        global $DB;
        $matching = $this->matching_course();
        [$parentid, , $courseid] = $this->course_in_nested_category();
        [$actor, $role] = $this->delegated_importer();
        assign_capability('moodle/course:viewhiddencourses', CAP_ALLOW, $role, course::instance($courseid)->id, true);
        $pending = $this->prepare_course_choice($actor);
        $this->choose_existing($pending, $courseid);
        $this->restrict_course_target($parentid, $courseid, $role, $hideancestor);
        $target = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        self::assertFalse(choices::can_use_course($target, $actor));

        $job = $this->finish((int) $pending->id, 'failed');
        self::assertSame($courseid, (int) $job->courseid);
        self::assertSame('importtargetunavailable', $job->errorcode);
        foreach ([$matching, $courseid] as $targetid) {
            self::assertFalse($DB->record_exists('smoothlingua', ['course' => $targetid]));
        }
    }

    /** Собственный подготовительный курс доступен его задаче при обычном запрете выбора скрытого курса. */
    public function test_only_own_creation_continues_in_hidden_course(): void {
        global $DB;
        set_config('creatornewroleid', 0);
        $category = $this->getDataGenerator()->create_category();
        [$owner, $role] = $this->delegated_importer();
        [$other] = $this->delegated_importer();
        $contextid = coursecat::instance((int) $category->id)->id;
        assign_capability('moodle/course:create', CAP_ALLOW, $role, $contextid, true);
        assign_capability('moodle/course:update', CAP_ALLOW, $role, $contextid, true);
        $pending = $this->prepare_course_choice($owner);
        $id = (int) $pending->id;
        $choice = $this->creation_choice((int) $category->id, 'Hidden import owner', 'hidden-import-owner', false);
        self::assertSame('accepted', choices::submit($id, $owner, (int) $pending->choiceversion, $choice));
        $this->run_piece($this->reach($id, 'createcourse'));
        $created = $this->job($id);
        $courseid = (int) $created->courseid;
        self::assertSame(1, (int) $created->createdcourse);
        self::assertNotNull($created->activepieceid);

        $target = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        self::assertSame(0, (int) $target->visible);
        $coursecontext = course::instance($courseid);
        self::assertFalse(has_capability('moodle/course:viewhiddencourses', $coursecontext, $owner));
        self::assertFalse(has_capability('moodle/course:viewhiddencourses', $coursecontext, $other));
        self::assertTrue(has_capability('moodle/course:manageactivities', $coursecontext, $other));
        self::assertFalse(choices::can_use_course($target, $owner));
        self::assertTrue(choices::can_use_course($target, $owner, true));
        $this->assert_stale_course_choice($this->prepare_course_choice($other), $courseid);
        self::assertEquals($created, $this->job($id));

        $this->setUser($owner);
        $finished = $this->finish($id, 'done');
        self::assertSame($courseid, (int) $finished->courseid);
        self::assertTrue($DB->record_exists('smoothlingua', ['course' => $courseid]));
        self::assertSame(0, (int) $DB->get_field('course', 'visible', ['id' => $courseid], MUST_EXIST));
    }

    /** @return array{int,int,int} Родительская категория, дочерняя категория и курс. */
    private function course_in_nested_category(): array {
        $generator = $this->getDataGenerator();
        $parent = $generator->create_category();
        $category = $generator->create_category(['parent' => $parent->id]);
        $target = $generator->create_course(['fullname' => 'Explicit restricted destination', 'category' => $category->id]);
        return [(int) $parent->id, (int) $category->id, (int) $target->id];
    }

    /** Скрывает родительскую ветвь штатным способом или запрещает работу с выбранным курсом. */
    private function restrict_course_target(int $parentid, int $courseid, int $role, bool $hideancestor): void {
        $this->setAdminUser();
        if ($hideancestor) {
            \core_course_category::get($parentid)->hide();
            return;
        }
        $context = course::instance($courseid);
        assign_capability('moodle/course:manageactivities', CAP_PROHIBIT, $role, $context->id, true);
    }

    /** Доводит реальный ZIP указанного инициатора до ожидания выбора цели. */
    private function prepare_course_choice(int $userid): stdClass {
        $this->setUser($userid);
        return $this->await_target($this->submit([[self::node('target', '_____{answer}')]]));
    }

    /** Запрещённый курс не потребляет решение и не добавляет рабочую порцию. */
    private function assert_stale_course_choice(stdClass $pending, int $courseid): void {
        $id = (int) $pending->id;
        $tasks = manager::get_adhoc_tasks(process_import_piece::class);
        self::assertSame('stale', choices::submit(
            $id,
            (int) $pending->userid,
            (int) $pending->choiceversion,
            $this->existing_choice($courseid),
        ));
        self::assertEquals($pending, $this->job($id));
        self::assertEquals($tasks, manager::get_adhoc_tasks(process_import_piece::class));
    }

    /** Запрет на второй CM обнаруживается до подготовки любого из двух элементов. */
    public function test_replace_preflight_rejects_prohibited_second_module(): void {
        global $DB;

        $original = [[self::node('one', '_____{old}')], [self::node('two', '_____{old}')]];
        $replacement = [[self::node('one', '_____{new}')], [self::node('two', '_____{new}')]];
        $this->finish($this->submit($original), 'done');
        $published = $DB->get_records_menu('smoothlingua_lesson', [], 'id', 'id,currentcontentid');
        $modules = array_values($DB->get_records('smoothlingua_imp_lesson', [], 'entryname', 'id,cmid'));
        $secondcontext = module::instance((int) $modules[1]->cmid);
        [$actor, $role] = $this->delegated_importer();
        assign_capability('moodle/course:manageactivities', CAP_PROHIBIT, $role, $secondcontext->id, true);
        $reconciliations = count(manager::get_adhoc_tasks(reconcile_reviews::class));
        $this->setUser($actor);
        $id = $this->submit($replacement, version: 2);

        $job = $this->finish($id, 'failed');
        self::assertSame('importpermissiondenied', $job->errorcode);
        self::assertFalse($DB->record_exists('smoothlingua_imp_piece', ['importid' => $id, 'phase' => 'stagecm']));
        self::assertSame($published, $DB->get_records_menu('smoothlingua_lesson', [], 'id', 'id,currentcontentid'));
        self::assertCount($reconciliations, manager::get_adhoc_tasks(reconcile_reviews::class));

        $this->setAdminUser();
        unassign_capability('moodle/course:manageactivities', $role, $secondcontext->id);
        $this->setUser($actor);
        $this->finish($this->submit($replacement, version: 2), 'done');
        self::assertCount(2, array_diff($DB->get_records_menu('smoothlingua_lesson', [], 'id', 'id,currentcontentid'), $published));
    }

    /** Поздний отзыв права на вторую замену сохраняет фактически опубликованную первую ревизию. */
    public function test_replace_publication_rechecks_late_module_prohibition(): void {
        global $DB;

        $original = [[self::node('one', '_____{old}')], [self::node('two', '_____{old}')]];
        $replacement = [[self::node('one', '_____{new}')], [self::node('two', '_____{new}')]];
        $this->finish($this->submit($original), 'done');
        $published = $DB->get_records_menu('smoothlingua_lesson', [], 'id', 'id,currentcontentid');
        [$actor, $role] = $this->delegated_importer();
        $this->setUser($actor);
        $id = $this->submit($replacement, version: 2);
        $first = $this->reach($id, 'switchlesson');
        $this->run_piece($first);
        $second = $this->reach($id, 'switchlesson');
        $secondplan = $DB->get_record('smoothlingua_imp_lesson', ['id' => $second->importlessonid], '*', MUST_EXIST);
        $context = module::instance((int) $secondplan->cmid);
        assign_capability('moodle/course:manageactivities', CAP_PROHIBIT, $role, $context->id, true);

        $this->run_piece($second);
        $job = $this->finish($id, 'failed');
        self::assertSame('importpermissiondenied', $job->errorcode);
        self::assertSame(1, status_page::get($id, $actor)['lessons']['published']);
        $current = $DB->get_records_menu('smoothlingua_lesson', [], 'id', 'id,currentcontentid');
        self::assertCount(1, array_diff_assoc($current, $published));
        self::assertSame($published[$secondplan->lessonid], $current[$secondplan->lessonid]);
    }

    /** Инициатор без права видеть скрытые CM может опубликовать собственный подготовленный урок. */
    public function test_hidden_staging_module_is_not_a_hidden_destination(): void {
        global $DB;

        $courseid = (int) $DB->get_field('course', 'id', ['fullname' => self::COURSE], MUST_EXIST);
        $unit = $this->getDataGenerator()->create_course_section(['course' => $courseid, 'section' => 1]);
        $DB->set_field('course_sections', 'name', 'Unit', ['id' => $unit->id]);
        [$actor] = $this->delegated_importer();
        $this->setUser($actor);
        $id = $this->submit([[self::node('target', '_____{answer}')]]);
        $piece = $this->reach($id, 'switchlesson');
        $cmid = $DB->get_field('smoothlingua_imp_lesson', 'cmid', ['id' => $piece->importlessonid], MUST_EXIST);
        self::assertFalse(has_capability('moodle/course:viewhiddenactivities', module::instance((int) $cmid), $actor));
        self::assertEquals(0, $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST));

        $this->finish($id, 'done');
        self::assertEquals(1, $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST));
    }

    /** @return array<string,array{string,string,bool}> Этапы, на которых меняется видимость назначения. */
    public static function hidden_publication_targets(): array {
        return [
            'обычный раздел перед подготовкой' => ['stagecm', 'parent', false],
            'делегированный раздел перед подготовкой' => ['stagecm', 'delegated', true],
            'родитель перед переключением' => ['switchlesson', 'parent', true],
            'CM подраздела перед переключением' => ['switchlesson', 'cm', true],
        ];
    }

    /** Изменение назначения проверяется заново перед созданием CM и переключением ревизии. */
    #[DataProvider('hidden_publication_targets')]
    public function test_publication_rechecks_destination_visibility(string $phase, string $target, bool $nested): void {
        global $DB;

        $courseid = (int) $DB->get_field('course', 'id', ['fullname' => self::COURSE], MUST_EXIST);
        $parent = $this->getDataGenerator()->create_course_section(['course' => $courseid, 'section' => 1]);
        $DB->set_field('course_sections', 'name', 'Unit', ['id' => $parent->id]);
        $targetid = (int) $parent->id;
        if ($nested) {
            $subsection = $this->getDataGenerator()->create_module('subsection', [
                'course' => $courseid, 'section' => 1, 'name' => 'Dialogue',
            ]);
            $targetid = match ($target) {
                'cm' => (int) $subsection->cmid,
                'delegated' => (int) $DB->get_field('course_sections', 'id', [
                    'course' => $courseid, 'component' => 'mod_subsection', 'itemid' => $subsection->id,
                ], MUST_EXIST),
                default => $targetid,
            };
        }
        [$actor] = $this->delegated_importer();
        $this->setUser($actor);
        $id = $this->submit([[self::node('target', '_____{answer}')]], nested: $nested);
        $piece = $this->reach($id, $phase);
        $lesson = $DB->get_record('smoothlingua_imp_lesson', ['id' => $piece->importlessonid], '*', MUST_EXIST);
        if ($phase === 'switchlesson') {
            self::assertEquals(0, $DB->get_field('course_modules', 'visible', ['id' => $lesson->cmid], MUST_EXIST));
        }
        $DB->set_field($target === 'cm' ? 'course_modules' : 'course_sections', 'visible', 0, ['id' => $targetid]);
        $this->run_piece($piece);
        $plan = $DB->get_record('smoothlingua_imp_lesson', ['id' => $lesson->id], '*', MUST_EXIST);
        self::assertSame($lesson->cmid, $plan->cmid);
        self::assertNull($plan->timepublished);
        self::assertSame('importpermissiondenied', $DB->get_field('smoothlingua_import', 'errorcode', ['id' => $id], MUST_EXIST));
        self::assertFalse($DB->record_exists('smoothlingua_content', ['status' => 'published']));
    }

    /** @return array{int,int} Идентификаторы пользователя с делегированными правами и его роли. */
    private function delegated_importer(): array {
        $generator = $this->getDataGenerator();
        $actor = (int) $generator->create_user()->id;
        $role = (int) $generator->create_role([
            'moodle/site:config' => 'allow',
            'mod/smoothlingua:import' => 'allow',
            'moodle/course:manageactivities' => 'allow',
            'moodle/course:activityvisibility' => 'allow',
            'mod/smoothlingua:addinstance' => 'allow',
        ]);
        role_assign($role, $actor, system::instance()->id);
        return [$actor, $role];
    }
}
