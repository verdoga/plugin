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

namespace mod_smoothlingua\local\player;

use advanced_testcase;
use core\context\module;
use Exception;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\content\asset_file;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\review\access;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\intake;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use stored_file;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Проверяет точную принадлежность вложений сохранённому упражнению.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(review_snapshot::class)]
#[CoversClass(asset_file::class)]
final class review_attachment_test extends advanced_testcase {
    use assignment_fixture;

    /** Байты разрешённого изображения PNG размером 1×1. */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGMQSdkCAAG8AS1AmrzqAAAAAElFTkSuQmCC';

    /** Точные байты опубликованного текстового документа. */
    private const string NOTES = "Материал/一\nStudent handout.\n";

    /** Копирует разрешённые медиа упражнения в точную файловую область принятой попытки. */
    public function test_acceptance_copies_only_scoped_image_and_document(): void {
        $this->resetAfterTest();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->create_assignment_activity(NOGROUPS);
        [$student] = $this->assignment_users(1);
        $ownerid = $this->publish_with_assets();
        $request = $this->submission_request($student, $ownerid);
        $attemptid = $this->accept($student, $request);
        $manifest = $this->manifest($attemptid);
        $byoriginal = array_column($manifest, null, 'sourcefilename');

        self::assertCount(2, $manifest);
        $names = array_keys($byoriginal);
        sort($names, SORT_STRING);
        self::assertSame(['notes.txt', 'Схема.png'], $names);
        $this->assert_copied_file($student, $attemptid, $byoriginal['Схема.png'], 'png', 'image/png', self::image());
        $this->assert_copied_file($student, $attemptid, $byoriginal['notes.txt'], 'txt', 'text/plain', self::NOTES);

        $replay = $this->execute($student, $request);
        self::assertSame('replayed', $replay['state']);
        self::assertSame($attemptid, (int) $replay['attemptid']);
        self::assertSame($manifest, $this->manifest($attemptid));
        $files = get_file_storage()->get_area_files(module::instance($this->cmid)->id, 'mod_smoothlingua', 'attemptasset',
            $attemptid, 'filename', false);
        self::assertCount(2, $files);
    }

    /** Чужой itemid не открывается даже при совпадающем имени, байтах и допустимой стадии. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_file_callback_denies_cross_attempt_and_wrong_storage_tuple(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->create_assignment_activity(NOGROUPS);
        [$first, $second, $unassigned] = $this->assignment_users(3);
        $this->setAdminUser();
        self::assertTrue(course_settings::save($this->courseid, false, true, (int) get_admin()->id, [
            'peerreviewenabled' => false, 'teacherreviewenabled' => false,
        ]));
        $ownerid = $this->publish_with_assets();
        $ownattempt = $this->accept($first, $this->submission_request($first, $ownerid));
        $otherattempt = $this->accept($second, $this->submission_request($second, $ownerid));
        $reviewid = $this->review_id($ownattempt);
        $firstmanifest = array_column($this->manifest($ownattempt), null, 'sourcefilename');
        $othermanifest = array_column($this->manifest($otherattempt), null, 'sourcefilename');
        $filename = $firstmanifest['Схема.png']['filename'];
        self::assertSame($filename, $othermanifest['Схема.png']['filename']);
        self::assertSame($firstmanifest['Схема.png']['contenthash'], $othermanifest['Схема.png']['contenthash']);

        $this->expectOutputString('');
        $query = ['reviewid' => (string) $reviewid, 'stage' => 'teacher'];
        $this->setUser($this->teacherid);
        self::assertNotNull(access::for_source($this->assignment_cm(), $this->teacherid, $reviewid, 'teacher', $ownattempt));
        $this->assert_file_denied([(string) $otherattempt, $filename], $query);
        $this->assert_file_denied(['0' . $ownattempt, $filename], $query);

        $this->setUser($unassigned);
        $this->assert_file_denied([(string) $ownattempt, $filename], $query);
        $this->assert_file_denied([(string) $otherattempt, $filename], []);

        $this->setUser($this->teacherid);
        $this->assert_file_only_under_other_item($ownattempt, $otherattempt, $filename, $query);
    }

    /** @return array<string, array{string}> Нарушения точной файловой описи. */
    public static function invalid_manifests(): array {
        return [
            'file leaf without manifest' => ['missing'],
            'duplicate destination' => ['duplicate'],
            'unreferenced destination' => ['unreferenced'],
            'filename and token disagree' => ['token'],
            'malformed destination' => ['destination'],
            'unapproved MIME for extension' => ['mimetype'],
            'media role mismatch' => ['role'],
            'malformed SHA-1' => ['contenthash'],
            'unsafe original filename' => ['sourcefilename'],
        ];
    }

    /** Пересчитывает дескриптор, чтобы проверить смысл описи независимо от хеша. */
    #[DataProvider('invalid_manifests')]
    public function test_codec_rejects_invalid_attachment_manifest(string $fault): void {
        $valid = self::asset_records();
        [$descriptor, $parts] = self::encoded_records($valid);
        self::assertSame('Схема.png', review_snapshot::validate($descriptor, $parts)['files']['a1.png']['sourcefilename']);
        $broken = self::damaged_manifest($valid, $fault);
        [$descriptor, $parts] = self::encoded_records($broken);

        $this->expectException(Exception::class);
        review_snapshot::validate($descriptor, $parts);
    }

    /** Публикует разрешённые медиа, чужой материал страницы и закрытый ключ. */
    private function publish_with_assets(): int {
        global $DB;
        $nodes = $this->publish_assignment_revision([
            ['exercise', 'task', null, null, 'Exercise with attachments'],
            ['image', 'media', 'exercise'],
            ['document', 'media', 'exercise'],
            ['question', 'question', 'exercise'],
            ['key', 'answerKey', 'exercise'],
            ['key-media', 'media', 'key'],
            ['page-media', 'media', null],
        ]);
        $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $this->placement($nodes['question']), 'sortindex' => 0, 'datatype' => 'text',
            'datarole' => 'body', 'textvalue' => text_storage::encode('Read and describe the materials.'), 'hint' => '',
        ]);
        $this->publish_asset($nodes['image'], 'Схема.png', 'asset.png', 'image/png', self::image());
        $this->publish_asset($nodes['document'], 'notes.txt', 'asset.txt', 'text/plain', self::NOTES);
        $this->publish_asset($nodes['key-media'], 'solution.txt', 'asset.txt', 'text/plain', 'Unreleased answer key');
        $this->publish_asset($nodes['page-media'], 'outside.txt', 'asset.txt', 'text/plain', 'Other page material');
        return $nodes['exercise'];
    }

    /** Сохраняет источник публикации со штатными метаданными и байтами Moodle File API. */
    private function publish_asset(int $nodeid, string $original, string $filename, string $mime, string $bytes): void {
        global $DB;
        $dataid = $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $this->placement($nodeid), 'sortindex' => 0, 'datatype' => 'media', 'datarole' => 'body',
            'hint' => '',
        ]);
        $assetid = $DB->insert_record('smoothlingua_asset', [
            'dataid' => $dataid, 'filename' => $filename, 'sourcefilename' => text_storage::encode($original),
            'mimetype' => $mime, 'filesize' => strlen($bytes), 'contenthash' => sha1($bytes),
        ]);
        get_file_storage()->create_file_from_string([
            'contextid' => module::instance($this->cmid)->id, 'component' => 'mod_smoothlingua',
            'filearea' => 'lessonasset', 'itemid' => $assetid, 'filepath' => '/', 'filename' => $filename,
            'mimetype' => $mime, 'userid' => $this->teacherid,
        ], $bytes);
    }

    /** Идентификатор размещения постоянной ноды в текущей публикации. */
    private function placement(int $nodeid): int {
        global $DB;
        return (int) $DB->get_field('smoothlingua_nodecontent', 'id', [
            'contentid' => $this->contentid, 'nodeid' => $nodeid,
        ], MUST_EXIST);
    }

    /** Открывает штатный учебный просмотр и создаёт запрос итоговой сдачи. */
    private function submission_request(int $student, int $ownerid): array {
        $this->setUser($student);
        $view = snapshot::read($this->assignment_cm(), module::instance($this->cmid), $student, true);
        $page = $view->page('Page')['locator'];
        $nonce = $view->open_view($page);
        self::assertNotNull($nonce);
        return [
            'operation' => 'submit', 'page' => $page, 'contentid' => $this->contentid, 'ownerid' => $ownerid,
            'managedchoices' => [], 'freechoices' => [], 'viewnonce' => $nonce, 'workversion' => 0,
            'requestid' => bin2hex(random_bytes(16)), 'input' => [
                ['nodeid' => 'question', 'values' => [['inputindex' => 1, 'textvalue' => 'This is my description.']]],
            ],
        ];
    }

    /** Проверяет, что штатная команда действительно создала принятую попытку. */
    private function accept(int $student, array $request): int {
        $result = $this->execute($student, $request);
        self::assertSame('accepted', $result['state']);
        self::assertGreaterThan(0, (int) $result['attemptid']);
        return (int) $result['attemptid'];
    }

    /** Вызывает нормальный серверный вход плеера от автора. */
    private function execute(int $student, array $request): array {
        $view = snapshot::read($this->assignment_cm(), module::instance($this->cmid), $student, true);
        return submission::execute($view, $request);
    }

    /** Читает опись после проверки дескриптора и сохранённых частей. */
    private function manifest(int $attemptid): array {
        global $DB;
        $descriptor = $DB->get_field('smoothlingua_attempt', 'reviewsnapshot', ['id' => $attemptid], MUST_EXIST);
        self::assertIsString($descriptor);
        $rows = $DB->get_records('smoothlingua_attemptpart', ['attemptid' => $attemptid], 'partno ASC', 'id, partno, payload');
        $parts = [];
        foreach ($rows as $row) {
            $parts[] = ['partno' => (int) $row->partno, 'payload' => $row->payload];
        }
        $files = review_snapshot::validate($descriptor, $parts)['files'];
        self::assertSame(array_keys($files), array_column($files, 'filename'));
        return $files;
    }

    /** Сверяет полный кортеж файловой записи с метаданными и исходными байтами. */
    private function assert_copied_file(
        int $student,
        int $attemptid,
        array $file,
        string $extension,
        string $mimetype,
        string $bytes,
    ): void {
        self::assertIsInt($file['token']);
        self::assertGreaterThan(0, $file['token']);
        self::assertSame('a' . $file['token'] . '.' . $extension, $file['filename']);
        self::assertSame('body', $file['role']);
        self::assertSame($mimetype, $file['mimetype']);
        self::assertSame(strlen($bytes), $file['sizebytes']);
        self::assertSame(sha1($bytes), $file['contenthash']);
        $stored = $this->stored_asset($attemptid, $file['filename']);
        self::assertInstanceOf(stored_file::class, $stored);
        self::assertSame($student, (int) $stored->get_userid());
        self::assertSame($mimetype, $stored->get_mimetype());
        self::assertSame($file['contenthash'], $stored->get_contenthash());
        self::assertSame($bytes, $stored->get_content());
    }

    /** Читает файл только по корню точной области попытки. */
    private function stored_asset(int $attemptid, string $filename): stored_file|false {
        return get_file_storage()->get_file(
            module::instance($this->cmid)->id, 'mod_smoothlingua', 'attemptasset', $attemptid, '/', $filename,
        );
    }

    /** Повторяет штатный приём источника для детерминированной постановки позиции. */
    private function review_id(int $attemptid): int {
        $review = intake::accept_attempt($attemptid);
        self::assertContains($review['status'], ['accepted', 'replayed']);
        self::assertIsInt($review['reviewid']);
        self::assertGreaterThan(0, $review['reviewid']);
        return $review['reviewid'];
    }

    /** Оставляет идентичные байты на другой попытке и проверяет отказ текущей. */
    private function assert_file_only_under_other_item(int $attemptid, int $otherattempt, string $filename, array $query): void {
        $ownfile = $this->stored_asset($attemptid, $filename);
        self::assertInstanceOf(stored_file::class, $ownfile);
        $otherfile = $this->stored_asset($otherattempt, $filename);
        self::assertInstanceOf(stored_file::class, $otherfile);
        self::assertSame($ownfile->get_contenthash(), $otherfile->get_contenthash());
        $ownfile->delete();

        $this->assert_file_denied([(string) $attemptid, $filename], $query);
        $this->assert_file_denied([(string) $attemptid, 'subdirectory', $filename], $query);
        self::assertFalse($this->stored_asset($attemptid, $filename));
        self::assertInstanceOf(stored_file::class, $this->stored_asset($otherattempt, $filename));
    }

    /** Проверяет отказ нативного callback с текущей Moodle-сессией. */
    private function assert_file_denied(array $args, array $query): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/smoothlingua/lib.php');
        $saved = $_GET;
        $method = $_SERVER['REQUEST_METHOD'] ?? null;
        $_GET = $query;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        try {
            [$course, $cm] = get_course_and_cm_from_cmid($this->cmid, 'smoothlingua');
            self::assertFalse(smoothlingua_pluginfile($course, $cm, module::instance($this->cmid), 'attemptasset', $args, false));
        } finally {
            $_GET = $saved;
            if ($method === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $method;
            }
        }
    }

    /** Возвращает встроенные байты PNG. */
    private static function image(): string {
        $bytes = base64_decode(self::PNG, true);
        self::assertIsString($bytes);
        return $bytes;
    }

    /** Возвращает минимальный допустимый снимок с одной файловой ссылкой. */
    private static function asset_records(): array {
        return [
            ['record' => 'owner', 'sourceid' => 'exercise', 'nodetype' => 'task', 'title' => null],
            ['record' => 'section', 'stepid' => null, 'title' => null],
            ['record' => 'item', 'kind' => 'material', 'sourceid' => 'image', 'nodetype' => 'media'],
            [
                'record' => 'part', 'depth' => 0, 'datatype' => 'media', 'role' => 'body', 'hint' => null,
                'text' => null, 'filename' => 'a1.png',
            ],
            [
                'record' => 'file', 'token' => 1, 'filename' => 'a1.png', 'role' => 'body', 'mimetype' => 'image/png',
                'sizebytes' => strlen(self::image()), 'contenthash' => sha1(self::image()), 'sourcefilename' => 'Схема.png',
            ],
        ];
    }

    /** Сохраняет допустимую грамматику вне одного повреждённого поля или элемента описи. */
    private static function damaged_manifest(array $records, string $fault): array {
        switch ($fault) {
            case 'missing':
                return array_slice($records, 0, -1);
            case 'duplicate':
                return [...$records, $records[4]];
            case 'unreferenced':
                return [...$records, array_replace($records[4], ['token' => 2, 'filename' => 'a2.png'])];
            case 'destination':
                $records[3]['filename'] = $records[4]['filename'] = 'a01.png';
                return $records;
            default:
                $records[4][$fault] = match ($fault) {
                    'token' => 2,
                    'mimetype' => 'text/plain',
                    'role' => 'subtitles',
                    'contenthash' => strtoupper($records[4]['contenthash']),
                    'sourcefilename' => '../Схема.png',
                };
                return $records;
        }
    }

    /** Вычисляет новый корректный дескриптор даже для семантически повреждённого потока. */
    private static function encoded_records(array $records): array {
        $payload = '';
        foreach ($records as $record) {
            $payload .= json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        }
        $descriptor = json_encode([
            'version' => 1, 'partcount' => 1, 'bytecount' => strlen($payload), 'sha256' => hash('sha256', $payload),
        ], JSON_THROW_ON_ERROR);
        return [$descriptor, [['partno' => 1, 'payload' => $payload]]];
    }
}
