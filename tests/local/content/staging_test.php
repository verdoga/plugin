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

namespace mod_smoothlingua\local\content;

use core\exception\moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверки подготовки нормализованного урока и восстановления файла после остановки.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(staging::class)]
#[CoversClass(revision_format::class)]
final class staging_test extends \advanced_testcase {
    /** Создаёт отдельный импорт, корневое место и классифицированный план урока. */
    private function plan(int $courseid, string $sourceid, ?int $lessonid = null): \stdClass {
        global $DB, $USER;
        $importid = (int)$DB->insert_record('smoothlingua_import', [
            'userid' => $USER->id,
            'draftitemid' => file_get_unused_draft_itemid(),
            'courseid' => $courseid,
            'zipname' => 'example.zip',
            'zipbytes' => 100,
            'phase' => 'preparing',
            'status' => 'running',
            'mode' => $lessonid === null ? 'add' : 'replace',
            'timecreated' => 1,
            'timemodified' => 1,
        ]);
        $scopeid = $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $importid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
            'sectionid' => $DB->get_field('course_sections', 'id', ['course' => $courseid, 'section' => 0], MUST_EXIST),
        ]);
        $plan = (object)[
            'importid' => $importid, 'planscopeid' => $scopeid, 'lessonid' => $lessonid,
            'sourceid' => text_storage::encode($sourceid), 'sourcekey' => identity::lesson_key($sourceid),
            'entryname' => 'l001.json', 'version' => $lessonid === null ? 7 : 8,
            'expectedversion' => $lessonid === null ? null : 7, 'title' => text_storage::encode("Title\nII"),
            'subtitle' => null, 'linecount' => 23, 'sourcecreatedat' => '2025-03-02T03:04:05Z',
            'sortindex' => 0, 'status' => 'planned',
        ];
        $plan->id = (int)$DB->insert_record('smoothlingua_imp_lesson', $plan);
        return $plan;
    }

    /** Страница с точным исходным идентификатором. */
    private function page(string $id = 'P'): array {
        return ['kind' => 'page', 'sortindex' => 0, 'sourceid' => $id, 'title' => null];
    }

    /** Размещение в пределах одной страницы с нулевой нумерацией в глубину. */
    private function node(string $id, string $type, int $index, ?int $parent = null): array {
        return [
            'kind' => 'node', 'sourceid' => $id, 'nodetype' => $type, 'pagesortindex' => 0,
            'parentsortindex' => $parent, 'sortindex' => $index, 'speaking' => $type === 'task' ? true : null,
            'stepped' => $type === 'task' ? false : null, 'checkable' => $type === 'question' ? true : null,
        ];
    }

    /** Текущая координата уже созданного родителя или элемента данных. */
    private function position(int $nodeindex, ?int $dataindex): array {
        return ['pagesortindex' => 0, 'nodesortindex' => $nodeindex, 'datasortindex' => $dataindex];
    }

    /** Позиция данных отсчитывается отдельно в пределах каждого размещения. */
    private function data(int $node, int $index, string $type, ?string $role, ?string $value, ?int $parent = null): array {
        return [
            'kind' => 'data', 'pagesortindex' => 0, 'nodesortindex' => $node, 'sortindex' => $index,
            'parentsortindex' => $parent, 'datatype' => $type, 'datarole' => $role, 'textvalue' => $value,
            'hint' => '',
        ];
    }

    /** Повтор подготовки сохраняет исходные данные плана, связи и три состояния флагов. */
    public function test_nested_records_and_checkpoint_replay(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $plan = $this->plan((int)$course->id, 'Lesson');
        $contentid = staging::begin($plan->id, '1.0');
        $this->assertSame($contentid, staging::begin($plan->id, '1.0'));
        $this->assertSame($contentid, staging::begin($plan->id, '1.0', revision_format::MULTIFILL));
        $content = $DB->get_record('smoothlingua_content', ['id' => $contentid], '*', MUST_EXIST);
        $this->assertSame('multifill', $content->renderformat);
        $this->assertSame('1.0', $content->formatversion);
        $this->assertNull($DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $content->lessonid], MUST_EXIST));
        $this->assertEquals($content->lessonid, $DB->get_field('smoothlingua_imp_lesson', 'lessonid', ['id' => $plan->id]));
        $this->assertSame('building', $content->status);
        $this->assertSame("Title\nII", text_storage::decode($content->title));
        $this->assertEquals(7, $content->version);
        $this->assertEquals(23, $content->linecount);
        $this->assertSame($plan->sourcecreatedat, $content->sourcecreatedat);
        $this->assertNull($content->subtitle);
        $settings = $DB->get_record('smoothlingua_coursecfg', ['courseid' => $course->id], '*', MUST_EXIST);
        $this->assertEquals(0, $settings->peerreviewenabled);
        $this->assertEquals(0, $settings->teacherreviewenabled);

        $coordinate = $this->position(1, 0);
        $answer = ['kind' => 'answer'] + $coordinate;
        $records = [
            $this->page(), $this->node('Q', 'task', 0), $this->node('q', 'question', 1, 0),
            $this->data(1, 0, 'text', 'body', "one\n\ntwo"),
            $answer + ['sortindex' => 0, 'answertext' => 'second'],
            $answer + ['sortindex' => 1, 'answertext' => 'first'],
            $this->data(1, 1, 'collection', 'body', null),
            $this->data(1, 2, 'text', null, '', 1),
        ];
        $checkpoint = staging::append($plan->id, $contentid, $records, $coordinate);
        $this->assertSame($checkpoint, staging::append($plan->id, $contentid, $records, $coordinate));
        $this->assertNull($checkpoint['assetid']);
        $question = $DB->get_record('smoothlingua_nodecontent', ['id' => $checkpoint['nodecontentid']], '*', MUST_EXIST);
        $task = $DB->get_record('smoothlingua_nodecontent', ['id' => $question->parentid], '*', MUST_EXIST);
        $this->assertSame($contentid, (int)$question->contentid);
        $this->assertEquals($question->pageid, $task->pageid);
        $this->assertNull($task->parentid);
        $this->assertEquals(1, $task->speaking);
        $this->assertNotNull($task->stepped);
        $this->assertEquals(0, $task->stepped);
        $this->assertNull($task->checkable);
        $this->assertNull($question->speaking);
        $this->assertEquals(1, $question->checkable);
        $this->assertNotEquals($task->nodeid, $question->nodeid);
        foreach (['Q' => $task, 'q' => $question] as $sourceid => $placement) {
            $node = $DB->get_record('smoothlingua_node', ['id' => $placement->nodeid], '*', MUST_EXIST);
            $this->assertSame(hash('sha256', $sourceid), $node->sourcekey);
            $this->assertSame($sourceid, text_storage::decode($node->sourceid));
        }
        $data = array_values($DB->get_records('smoothlingua_data', ['nodecontentid' => $question->id], 'sortindex'));
        $this->assertCount(3, $data);
        $this->assertEquals($data[0]->id, $checkpoint['dataid']);
        $this->assertSame("one\n\ntwo", text_storage::decode($data[0]->textvalue));
        $this->assertSame('collection', $data[1]->datatype);
        $this->assertNull($data[1]->textvalue);
        $this->assertEquals($data[1]->id, $data[2]->parentid);
        $this->assertSame('', text_storage::decode($data[2]->textvalue));
        $answers = $DB->get_records('smoothlingua_answerkey', ['dataid' => $data[0]->id], 'sortindex');
        $texts = array_map(static fn ($row) => text_storage::decode($row->answertext), array_values($answers));
        $this->assertSame(['second', 'first'], $texts);
        $atparent = staging::append($plan->id, $contentid, [], $this->position(1, 1));
        $this->assertEquals($data[1]->id, $atparent['dataid']);
        $atnode = staging::append($plan->id, $contentid, [], $this->position(0, null));
        $this->assertEquals($task->id, $atnode['nodecontentid']);
        $this->assertNull($atnode['dataid']);
        $atend = staging::append($plan->id, $contentid, [], null);
        $this->assertNull($atend['nodecontentid']);
        $this->assertNull($atend['dataid']);
        staging::mark_ready($contentid);
        staging::mark_ready($contentid);
        $this->assertSame('ready', $DB->get_field('smoothlingua_content', 'status', ['id' => $contentid], MUST_EXIST));
    }

    /** Одна и та же нода в следующей ревизии сохраняет ручное назначение, даже если переместилась. */
    #[DataProvider('speaking_modes')]
    public function test_manual_speaking_survives_replacement(string $mode): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $plan = $this->plan((int)$course->id, 'Lesson');
        $firstid = staging::begin($plan->id, '1.0');
        $first = staging::append($plan->id, $firstid, [$this->page(), $this->node('Speak', 'task', 0)], $this->position(0, null));
        $nodeid = $DB->get_field('smoothlingua_nodecontent', 'nodeid', ['id' => $first['nodecontentid']], MUST_EXIST);
        $speaking = $DB->get_record('smoothlingua_speaking', ['nodeid' => $nodeid], '*', MUST_EXIST);
        $this->assertSame('individual', $speaking->mode);
        $this->assertNull($speaking->assignedby);
        $this->assertNull($speaking->timeassigned);
        $DB->update_record('smoothlingua_speaking', [
            'id' => $speaking->id, 'mode' => $mode, 'assignedby' => $teacher->id, 'timeassigned' => 123,
        ]);
        $lessonid = (int)$DB->get_field('smoothlingua_content', 'lessonid', ['id' => $firstid], MUST_EXIST);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $firstid, ['id' => $lessonid]);
        $DB->set_field('smoothlingua_content', 'status', 'published', ['id' => $firstid]);
        $next = $this->plan((int)$course->id, 'Lesson', $lessonid);
        // Подготавливаем принадлежащее плану дерево независимо от публикации и штатного создания cm.
        $revision = $DB->get_record('smoothlingua_content', ['id' => $firstid], '*', MUST_EXIST);
        unset($revision->id);
        $revision->importlessonid = $next->id;
        $revision->version = $next->version;
        $revision->status = 'building';
        $nextid = (int)$DB->insert_record('smoothlingua_content', $revision);
        $records = [$this->page('Other'), $this->node('Heading', 'heading', 0), $this->node('Speak', 'task', 1)];
        $second = staging::append($next->id, $nextid, $records, $this->position(1, null));
        $this->assertNotEquals($first['nodecontentid'], $second['nodecontentid']);
        $this->assertEquals($nodeid, $DB->get_field('smoothlingua_nodecontent', 'nodeid', ['id' => $second['nodecontentid']]));
        $saved = $DB->get_record('smoothlingua_speaking', ['nodeid' => $nodeid], '*', MUST_EXIST);
        $this->assertEquals($speaking->id, $saved->id);
        $this->assertSame($mode, $saved->mode);
        $this->assertEquals($teacher->id, $saved->assignedby);
        $this->assertEquals(123, $saved->timeassigned);
    }

    /** Включает ручное назначение исходного режима. */
    public static function speaking_modes(): array {
        return [['individual'], ['pair'], ['group']];
    }

    /** Повтор резервации сохраняет ID и отклоняет несовместимую сохранённую ревизию. */
    public function test_multifill_reservation_keeps_its_format_and_owner(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $owner = $this->plan((int)$course->id, 'Multifill');
        $contentid = staging::begin($owner->id, '1.0', revision_format::MULTIFILL);
        $this->assertSame($contentid, staging::begin($owner->id, '1.0'));

        $content = $DB->get_record('smoothlingua_content', ['importlessonid' => $owner->id], '*', MUST_EXIST);
        $this->assertSame($contentid, (int)$content->id);
        $this->assertSame('multifill', $content->renderformat);
        $this->assertSame('1.0', $content->formatversion);
        $this->assertSame('building', $content->status);
        $this->assertSame($contentid, staging::begin($owner->id, '1.0', revision_format::MULTIFILL));

        $DB->set_field('smoothlingua_content', 'renderformat', 'invalid-format', ['id' => $contentid]);
        try {
            staging::begin($owner->id, '1.0');
            $this->fail('Повторная резервация приняла несовместимую сохранённую ревизию.');
        } catch (moodle_exception $exception) {
            $this->assertSame('invalidcontentlink', $exception->errorcode);
        }
        $content->renderformat = 'invalid-format';
        $this->assertEquals($content, $DB->get_record('smoothlingua_content', ['importlessonid' => $owner->id], '*', MUST_EXIST));
    }

    /** Два живых задания не могут одновременно зарезервировать один урок. */
    public function test_foreign_reservation_is_busy(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $owner = $this->plan((int)$course->id, 'Lesson');
        $other = $this->plan((int)$course->id, 'LESSON');
        $contentid = staging::begin($owner->id, '1.0');
        try {
            staging::begin($other->id, '1.0');
            $this->fail('Two plans reserved the same lesson.');
        } catch (moodle_exception $exception) {
            $this->assertSame('reservationbusy', $exception->errorcode);
        }
        $this->assertSame($contentid, staging::begin($owner->id, '1.0'));
        $this->assertFalse($DB->record_exists('smoothlingua_content', ['importlessonid' => $other->id]));
        $this->assertNull($DB->get_field('smoothlingua_imp_lesson', 'lessonid', ['id' => $other->id], MUST_EXIST));
    }

    /** Чужой план не вправе добавить страницу в ещё не опубликованное дерево. */
    public function test_foreign_plan_cannot_append(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $owner = $this->plan((int)$course->id, 'First');
        $foreign = $this->plan((int)$course->id, 'Other');
        $contentid = staging::begin($owner->id, '1.0');
        try {
            staging::append($foreign->id, $contentid, [$this->page()], null);
            $this->fail('A foreign plan changed the content.');
        } catch (moodle_exception $exception) {
            $this->assertSame('invalidcontentlink', $exception->errorcode);
        }
        $this->assertFalse($DB->record_exists('smoothlingua_page', ['contentid' => $contentid]));
    }

    /** Состояние после записи файла, но до фиксации размера и хеша в строке вложения. */
    #[DataProvider('replay_bytes')]
    public function test_replay_checks_decoded_bytes(string $decoded): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $plan = $this->plan((int)$course->id, 'Media lesson');
        $contentid = staging::begin($plan->id, '1.0');
        $coordinate = $this->position(0, 0);
        $records = [
            $this->page(), $this->node('Media', 'media', 0), $this->data(0, 0, 'media', 'body', null),
            ['kind' => 'asset', 'sourcefilename' => 'original.wav', 'mimetype' => 'audio/wav'] + $coordinate,
        ];
        $checkpoint = staging::append($plan->id, $contentid, $records, $coordinate);
        $assetid = $checkpoint['assetid'];
        $asset = $DB->get_record('smoothlingua_asset', ['id' => $assetid], '*', MUST_EXIST);
        $this->assertEquals($asset->dataid, $checkpoint['dataid']);
        $this->assertSame('asset.wav', $asset->filename);
        $this->assertSame('original.wav', text_storage::decode($asset->sourcefilename));
        $this->assertNull($asset->filesize);
        $this->assertNull($asset->contenthash);
        $contextid = \context_system::instance()->id;
        $storage = get_file_storage();
        $before = $storage->create_file_from_string([
            'contextid' => $contextid, 'component' => 'mod_smoothlingua', 'filearea' => 'importasset',
            'itemid' => $assetid, 'filepath' => '/', 'filename' => 'asset.wav', 'userid' => null,
        ], 'abc');
        $directory = make_upload_directory("mod_smoothlingua/imports/{$plan->importid}/assets");
        $path = $directory . "/{$assetid}.bin";
        try {
            $this->assertSame(strlen($decoded), file_put_contents($path, $decoded));
            if ($decoded === 'abc') {
                staging::store_asset($assetid, $path, 3);
                $reopen = DIRECTORY_SEPARATOR === '\\' ? str_replace('/', '\\', $path) : $path;
                staging::store_asset($assetid, $reopen, 3);
                $saved = $DB->get_record('smoothlingua_asset', ['id' => $assetid], '*', MUST_EXIST);
                $this->assertEquals(3, $saved->filesize);
                $this->assertSame('a9993e364706816aba3e25717850c26c9cd0d89d', $saved->contenthash);
                staging::mark_ready($contentid);
            } else {
                try {
                    staging::store_asset($assetid, $path, strlen($decoded));
                    $this->fail('Replay accepted a different decoded file.');
                } catch (moodle_exception $exception) {
                    $this->assertSame('assetmismatch', $exception->errorcode);
                }
                $saved = $DB->get_record('smoothlingua_asset', ['id' => $assetid], '*', MUST_EXIST);
                $this->assertNull($saved->filesize);
                $this->assertNull($saved->contenthash);
                $this->assertSame('building', $DB->get_field('smoothlingua_content', 'status', ['id' => $contentid]));
            }
            $after = $storage->get_file($contextid, 'mod_smoothlingua', 'importasset', $assetid, '/', 'asset.wav');
            $this->assertInstanceOf(\stored_file::class, $after);
            $this->assertSame((int)$before->get_id(), (int)$after->get_id());
            $this->assertSame('abc', $after->get_content());
        } finally {
            fulldelete(dirname($directory));
        }
    }

    /** Совпадение, другой размер и другой хеш при том же размере. */
    public static function replay_bytes(): array {
        return ['identical' => ['abc'], 'other size' => ['abcd'], 'other digest' => ['abd']];
    }

    /** Чужой локатор и связанный файл отбрасываются до записи в файловую область Moodle. */
    #[DataProvider('foreign_asset_paths')]
    public function test_store_asset_rejects_foreign_files(bool $hardlink): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $plan = $this->plan((int)$course->id, 'Media');
        $neighbour = $this->plan((int)$course->id, 'Other media');
        $contentid = staging::begin($plan->id, '1.0');
        $position = $this->position(0, 0);
        $records = [
            $this->page(), $this->node('Media', 'media', 0), $this->data(0, 0, 'media', 'body', null),
            ['kind' => 'asset', 'sourcefilename' => 'original.wav', 'mimetype' => 'audio/wav'] + $position,
        ];
        $assetid = staging::append($plan->id, $contentid, $records, $position)['assetid'];
        $owned = make_upload_directory("mod_smoothlingua/imports/{$plan->importid}/assets");
        $foreign = make_upload_directory("mod_smoothlingua/imports/{$neighbour->importid}/assets");
        $path = $owned . "/{$assetid}.bin";
        $otherpath = $foreign . "/{$assetid}.bin";
        $bytes = "\x00\r\n\xff";
        try {
            $this->assertSame(strlen($bytes), file_put_contents($path, $bytes));
            if ($hardlink) {
                if (!function_exists('link') || !@link($path, $otherpath)) {
                    $this->markTestSkipped('Для проверки требуется поддержка жёстких ссылок.');
                }
            } else {
                $this->assertSame(strlen($bytes), file_put_contents($otherpath, $bytes));
            }
            try {
                staging::store_asset($assetid, $hardlink ? $path : $otherpath, strlen($bytes));
                $this->fail('Принят файл из другого рабочего каталога задания.');
            } catch (moodle_exception $exception) {
                $this->assertSame('importworkspacemissing', $exception->errorcode);
            }
            $this->assertFalse(get_file_storage()->get_file(
                \context_system::instance()->id, 'mod_smoothlingua', 'importasset', $assetid, '/', 'asset.wav',
            ));
            $asset = $DB->get_record('smoothlingua_asset', ['id' => $assetid], '*', MUST_EXIST);
            $this->assertNull($asset->filesize);
            $this->assertNull($asset->contenthash);
            $this->assertSame($bytes, file_get_contents($otherpath));
        } finally {
            fulldelete(dirname($owned));
            fulldelete(dirname($foreign));
        }
    }

    /** @return array<string,array{bool}> Способы обращения к файлу соседнего задания. */
    public static function foreign_asset_paths(): array {
        return ['чужой путь' => [false], 'жёсткая ссылка' => [true]];
    }

    /** Импорт и повторная проверка файла для восстановления дают один безопасный MIME. */
    #[DataProvider('media_types')]
    public function test_safe_mimetype_matches_stored_asset(
        string $filename,
        string $declared,
        string $role,
        string $bytes,
        string $expected,
    ): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $plan = $this->plan((int)$course->id, 'Media');
        $contentid = staging::begin($plan->id, '1.0');
        $position = $this->position(0, 0);
        $records = [
            $this->page(), $this->node('Media', 'media', 0), $this->data(0, 0, 'media', $role, null),
            ['kind' => 'asset', 'sourcefilename' => $filename, 'mimetype' => $declared] + $position,
        ];
        $assetid = staging::append($plan->id, $contentid, $records, $position)['assetid'];
        $asset = $DB->get_record('smoothlingua_asset', ['id' => $assetid], '*', MUST_EXIST);
        $asset->datarole = $role;
        $directory = make_upload_directory("mod_smoothlingua/imports/{$plan->importid}/assets");
        $path = $directory . "/{$assetid}.bin";
        try {
            $this->assertSame(strlen($bytes), file_put_contents($path, $bytes));
            staging::store_asset($assetid, $path, strlen($bytes));
            $file = get_file_storage()->get_file(
                \context_system::instance()->id, 'mod_smoothlingua', 'importasset', $assetid, '/', $asset->filename,
            );
            $this->assertInstanceOf(\stored_file::class, $file);
            $this->assertSame($expected, $file->get_mimetype());
            $restoredpath = make_request_directory() . '/blob';
            $this->assertTrue($file->copy_content_to($restoredpath));
            $this->assertSame($bytes, file_get_contents($restoredpath));
            $this->assertSame($expected, staging::safe_mimetype($asset, $restoredpath));
        } finally {
            fulldelete(dirname($directory));
        }
    }

    /** Проверяет сигнатуру файла и учитывает роль настоящих субтитров. */
    public static function media_types(): array {
        $vtt = "WEBVTT\r\n\r\n00:00:00.000 --> 00:00:01.000\r\nТекст\r\n";
        // GIF89a размером 1×1 с двухцветной палитрой и одним пикселем.
        $gif = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff"
            . "\x2c\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00\x3b";
        return [
            'изображение' => ['picture.gif', 'image/gif', 'body', $gif, 'image/gif'],
            'субтитры' => ['captions.vtt', 'text/vtt', 'subtitles', $vtt, 'text/vtt'],
            'другая роль' => ['content.vtt', 'text/vtt', 'body', $vtt, 'application/octet-stream'],
            'подмена изображения' => ['image.jpg', 'image/jpeg', 'body', '<html>text</html>', 'application/octet-stream'],
        ];
    }
}
