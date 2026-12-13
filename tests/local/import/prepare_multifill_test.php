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
use core\context\system;
use core\context\user;
use core\task\manager;
use mod_smoothlingua\local\content\reader;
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
     * @return int Задание, принятое из настоящей черновой области Moodle.
     */
    private function submit(array $lessons, int $version = 1, int $padding = 0): int {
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
        $unit = ['title' => 'Unit', 'lessons' => $listed, 'sections' => []];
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
}
