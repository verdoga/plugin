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

use mod_smoothlingua\fixture_data;
use advanced_testcase;
use core\context\module;
use core\context\system;
use core\context\user;
use core\task\manager;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\task\process_import_piece;
use mod_smoothlingua\task\reconcile_reviews;
use moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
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
     * @return int Задание, принятое из настоящей черновой области Moodle.
     */
    private function submit(array $lessons, int $version = 1, int $padding = 0, bool $nested = false): int {
        global $USER;

        $path = make_request_directory() . '/package.zip';
        $archive = new ZipArchive();
        self::assertTrue($archive->open($path, ZipArchive::CREATE));
        $listed = [];
        foreach ($lessons as $index => $nodes) {
            $number = $index + 1;
            $name = sprintf('l%03d.json', $number);
            $metadata = [
                'id' => "lesson-$number", 'title' => "Lesson $number", 'subtitle' => null,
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
        $itemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_pathname([
            'contextid' => user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $itemid, 'filepath' => '/', 'filename' => 'package.zip', 'userid' => $USER->id,
        ], $path);
        return submissions::accept((int) $USER->id, $itemid);
    }

    /** Перечитывает именно разрешённую на этот момент порцию из БД. */
    private function active(int $importid): stdClass {
        global $DB;
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid], '*', MUST_EXIST);
        self::assertNotNull($job->activepieceid, "$job->status $job->errorcode $job->errorparams");
        return $DB->get_record('smoothlingua_imp_piece', ['id' => $job->activepieceid, 'importid' => $importid], '*', MUST_EXIST);
    }

    /** Выполняет одну порцию с текущим разрешённым ID задачи и рабочим бюджетом. */
    private function run_piece(stdClass $piece): void {
        worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + deadline::profile()['maxfreshworkns']);
    }

    /** Исполняет только предшествующие указанной операции порции. */
    private function reach(int $importid, string $phase): stdClass {
        for ($count = 0; $count < 1000; $count++) {
            $piece = $this->active($importid);
            if ($piece->phase === $phase) {
                return $piece;
            }
            $this->run_piece($piece);
        }
        self::fail("Не достигнут этап $phase.");
    }

    /** Проверяет итог завершённой уборки. */
    private function finish(int $importid, string $expected): stdClass {
        global $DB;
        $this->run_piece($this->reach($importid, 'finish'));
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid], '*', MUST_EXIST);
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

    /** Появление одного совпадения после подтверждения создания требует нового выбора. */
    public function test_new_course_decision_does_not_bind_late_single_match(): void {
        global $DB;

        $DB->set_field('course', 'fullname', 'Other course', ['fullname' => self::COURSE]);
        $category = $this->getDataGenerator()->create_category();
        $userid = (int) get_admin()->id;
        $id = $this->submit([[self::node('target', '_____{answer}')]]);
        $this->run_piece($this->reach($id, 'coursechoice'));
        $pending = status_page::get($id, $userid)['pending'];
        self::assertSame('createcourse', $pending['type']);
        $choice = ['type' => 'createcourse', 'categoryid' => (int) $category->id, 'shortname' => 'new', 'visible' => false];
        self::assertSame('accepted', choices::submit($id, $userid, $pending['choiceversion'], $choice));
        $target = $this->getDataGenerator()->create_course(['fullname' => self::COURSE, 'format' => 'topics', 'visible' => 1]);
        self::assertNotEquals($category->id, $target->category);

        $this->run_piece($this->reach($id, 'createcourse'));
        $job = $DB->get_record('smoothlingua_import', ['id' => $id], '*', MUST_EXIST);
        self::assertSame('awaitingchoice', $job->status);
        self::assertNull($job->courseid);
        self::assertNull($job->activepieceid);
        self::assertSame($category->id, $job->newcategoryid);
        self::assertSame('new', $job->newshortname);
        self::assertEquals(0, $job->coursevisible);
        self::assertFalse($DB->record_exists('smoothlingua', ['course' => $target->id]));
        $new = status_page::get($id, $userid)['pending'];
        self::assertSame('course', $new['type']);
        self::assertGreaterThan($pending['choiceversion'], $new['choiceversion']);
        self::assertSame([(int) $target->id], array_column($new['options'], 'id'));
        self::assertSame('stale', choices::submit($id, $userid, $pending['choiceversion'], $choice));

        $useexisting = ['type' => 'course', 'courseid' => (int) $target->id];
        $tasks = count(manager::get_adhoc_tasks(process_import_piece::class));
        self::assertSame('accepted', choices::submit($id, $userid, $new['choiceversion'], $useexisting));
        $continuation = $this->active($id);
        self::assertSame('classify', $continuation->phase);
        self::assertSame('duplicate', choices::submit($id, $userid, $new['choiceversion'], $useexisting));
        self::assertEquals($continuation, $this->active($id));
        self::assertCount($tasks + 1, manager::get_adhoc_tasks(process_import_piece::class));
        self::assertSame($target->id, $this->finish($id, 'done')->courseid);
    }

    /** Два совпадения при первичном поиске отображаются для явного выбора курса. */
    public function test_initial_course_choice_preserves_both_matches(): void {
        global $DB;

        $firstid = (int) $DB->get_field('course', 'id', ['fullname' => self::COURSE], MUST_EXIST);
        $second = $this->getDataGenerator()->create_course(['fullname' => self::COURSE, 'format' => 'topics']);
        $id = $this->submit([[self::node('target', '_____{answer}')]]);
        $this->run_piece($this->reach($id, 'coursechoice'));
        $pending = status_page::get($id, (int) get_admin()->id)['pending'];
        self::assertSame('course', $pending['type']);
        self::assertSame([$firstid, (int) $second->id], array_column($pending['options'], 'id'));
        self::assertNull($DB->get_field('smoothlingua_import', 'courseid', ['id' => $id], MUST_EXIST));
    }

    /** Скрытие категории после подтверждения видимости снова открывает форму создания. */
    public function test_new_course_choice_reopens_if_category_is_hidden(): void {
        global $DB;

        $DB->set_field('course', 'fullname', 'Other course', ['fullname' => self::COURSE]);
        $category = $this->getDataGenerator()->create_category();
        $userid = (int) get_admin()->id;
        $id = $this->submit([[self::node('target', '_____{answer}')]]);
        $this->run_piece($this->reach($id, 'coursechoice'));
        $pending = status_page::get($id, $userid)['pending'];
        $choice = ['type' => 'createcourse', 'categoryid' => (int) $category->id, 'shortname' => 'new', 'visible' => true];
        self::assertSame('accepted', choices::submit($id, $userid, $pending['choiceversion'], $choice));
        \core_course_category::get($category->id)->hide();

        $this->run_piece($this->reach($id, 'createcourse'));
        $new = status_page::get($id, $userid)['pending'];
        self::assertSame('createcourse', $new['type']);
        self::assertGreaterThan($pending['choiceversion'], $new['choiceversion']);
        self::assertFalse($DB->record_exists('course', ['shortname' => 'new']));
        self::assertSame('stale', choices::submit($id, $userid, $new['choiceversion'], $choice));
        $choice['visible'] = false;
        self::assertSame('accepted', choices::submit($id, $userid, $new['choiceversion'], $choice));
        $job = $this->finish($id, 'done');
        self::assertEquals(0, $DB->get_field('course', 'visible', ['id' => $job->courseid], MUST_EXIST));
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
