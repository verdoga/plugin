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

use context_module;
use mod_smoothlingua\event\course_module_viewed;
use mod_smoothlingua\event\lesson_read_failed;
use mod_smoothlingua\local\assignment\config;
use mod_smoothlingua\local\assignment\context;
use mod_smoothlingua\local\player\snapshot;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use stdClass;
use stored_file;

/**
 * Проверяет привязку файла к метаданным и повторное решение о допуске к прямой ссылке.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(asset_file::class)]
final class asset_file_display_test extends \advanced_testcase {
    /** @var string Различимые байты закрытого материала. */
    private const string BYTES = "Private lesson bytes\r\n";

    /** @var string Исходное имя, которое не входит в путь Moodle. */
    private const string ORIGINAL = 'Урок "élève" 01.TXT';

    /** @var stdClass Курс проверяемого элемента. */
    private stdClass $course;

    /** @var stdClass Записанный учащийся. */
    private stdClass $student;

    /** @var context_module Настоящий контекст модуля для хранения и чтения. */
    private context_module $context;

    /** @var int Стабильный идентификатор урока. */
    private int $lessonid;

    /** @var int Идентификатор подготовленной ревизии для проверок callback. */
    private int $contentid;

    /** @var int Страница проверяемых размещений. */
    private int $pageid;

    /** Создаёт действующие Moodle CM, контекст, запись на курс и экземпляр плагина. */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/mod/smoothlingua/lib.php');
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->student = $generator->create_user();
        $generator->enrol_user($this->student->id, $this->course->id, 'student');
        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->course->id, 'sourceid' => 'files', 'sourcekey' => identity::lesson_key('files'),
        ]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $this->course->id, 'lessonid' => $this->lessonid, 'name' => 'Files',
            'intro' => '', 'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $cmid = add_course_module((object) [
            'course' => $this->course->id, 'instance' => $instanceid, 'visible' => 1,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($this->course->id, $cmid, 0);
        $this->context = context_module::instance($cmid);
        $this->setUser($this->student);
    }

    /**
     * Ключ и MIME записи File API заданы независимо от метаданных снимка.
     *
     * @return array<string, int|string>
     */
    private function file_record(int $itemid, string $filename, string $mimetype): array {
        return [
            'contextid' => $this->context->id, 'component' => 'mod_smoothlingua', 'filearea' => 'lessonasset',
            'itemid' => $itemid, 'filepath' => '/', 'filename' => $filename, 'mimetype' => $mimetype,
        ];
    }

    /**
     * Собирает точную форму asset() по публичному контракту снимка.
     *
     * @return array<string, mixed>
     */
    private function pinned(
        string $filename = 'asset.txt',
        string $declared = 'text/plain',
        ?string $role = 'body',
        string $original = self::ORIGINAL,
    ): array {
        return [
            'assetid' => 17, 'placementid' => 23, 'filename' => $filename, 'sourcefilename' => $original,
            'mimetype' => $declared, 'datarole' => $role, 'filesize' => strlen(self::BYTES), 'contenthash' => sha1(self::BYTES),
        ];
    }

    /** @return array<string, array> Сочетания проверенного MIME, метаданных импорта и роли. */
    public static function mime_cases(): array {
        return [
            'text with unicode and quotes' => ['asset.txt', self::ORIGINAL, 'text/plain', 'text/plain', 'script', true],
            'extensionless zero' => ['asset', '0', 'application/octet-stream', 'application/octet-stream', null, true],
            'SVG stored as attachment' => ['asset.svg', 'Drawing.SVG', 'image/svg+xml', 'application/octet-stream', 'body', true],
            'SVG stored as active MIME' => ['asset.svg', 'Drawing.SVG', 'image/svg+xml', 'image/svg+xml', 'body', false],
            'VTT subtitles' => ['asset.vtt', 'Captions.VTT', 'text/vtt', 'text/vtt', 'subtitles', true],
            'VTT script' => ['asset.vtt', 'Captions.VTT', 'text/vtt', 'text/vtt', 'script', false],
            'VTT without role' => ['asset.vtt', 'Captions.VTT', 'text/vtt', 'text/vtt', null, false],
            'octet stream despite declaration' => ['asset.mp3', 'Sound.mp3', 'audio/mpeg', 'application/octet-stream', 'body', true],
            'stored MIME conflicts with extension' => ['asset.txt', 'Text.txt', 'text/plain', 'image/png', 'body', false],
        ];
    }

    /** Объявление импорта и исходное имя не подменяют реальный MIME и канонический ключ. */
    #[DataProvider('mime_cases')]
    public function test_resolve_storage_mime_and_role(
        string $filename,
        string $original,
        string $declared,
        string $stored,
        ?string $role,
        bool $allowed,
    ): void {
        $pin = $this->pinned($filename, $declared, $role, $original);
        $record = $this->file_record($pin['assetid'], $filename, $stored);
        $file = get_file_storage()->create_file_from_string($record, self::BYTES);
        $resolved = asset_file::resolve($this->context->id, $pin);
        if (!$allowed) {
            $this->assertNull($resolved);
            return;
        }
        $this->assertInstanceOf(stored_file::class, $resolved);
        $this->assertEquals($file->get_id(), $resolved->get_id());
        $this->assertSame($stored, $resolved->get_mimetype());
        $this->assertSame(self::BYTES, $resolved->get_content());
    }

    /** @return array<string, array> Одиночные изменения файла при неизменном обещанном ключе. */
    public static function storage_cases(): array {
        return [
            'another item' => [['itemid' => 18]],
            'another component' => [['component' => 'mod_resource']],
            'another area' => [['filearea' => 'intro']],
            'subdirectory' => [['filepath' => '/material/']],
            'another canonical name' => [['filename' => 'asset.vtt']],
            'nonzero storage status' => [['status' => 1]],
        ];
    }

    /** Проверяет полный ключ хранения даже при совпадающем содержимом файла. */
    #[DataProvider('storage_cases')]
    public function test_resolve_requires_exact_file_record(array $changes): void {
        $file = $changes + $this->file_record(17, 'asset.txt', 'text/plain');
        get_file_storage()->create_file_from_string($file, self::BYTES);
        $this->assertNull(asset_file::resolve($this->context->id, $this->pinned()));
    }

    /** Совпадение имени не заменяет проверку размера, хеша и контекста. */
    public function test_resolve_pins_size_hash_and_context(): void {
        $file = $this->file_record(17, 'asset.txt', 'text/plain');
        get_file_storage()->create_file_from_string($file, self::BYTES);
        $pin = $this->pinned();
        $this->assertNull(asset_file::resolve(\context_course::instance($this->course->id)->id, $pin));
        foreach ([
            ['filesize' => null], ['filesize' => -1], ['filesize' => strlen(self::BYTES) + 1],
            ['contenthash' => null], ['contenthash' => ''], ['contenthash' => sha1('different')],
        ] as $changes) {
            $this->assertNull(asset_file::resolve($this->context->id, $changes + $pin));
        }
    }

    /** Запись каталога не представляет содержимое, даже если длина и хеш верны. */
    public function test_resolve_rejects_directory(): void {
        $directory = get_file_storage()->create_directory($this->context->id, 'mod_smoothlingua', 'lessonasset', 17, '/');
        $this->assertTrue($directory->is_directory());
        $this->assertNull(asset_file::resolve($this->context->id, [
            'filename' => '.', 'contenthash' => $directory->get_contenthash(), 'filesize' => 0,
        ] + $this->pinned()));
    }

    /** Штатная ссылка Moodle на личный файл не становится внутренним файлом публикации. */
    public function test_resolve_rejects_repository_reference(): void {
        global $CFG;
        require_once($CFG->dirroot . '/repository/lib.php');
        $fs = get_file_storage();
        $source = [
            'contextid' => \context_user::instance($this->student->id)->id, 'component' => 'user', 'filearea' => 'private',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'original.txt',
        ];
        $fs->create_file_from_string($source, self::BYTES);
        $repos = \repository::get_instances(['type' => 'user']);
        $repo = reset($repos);
        $this->assertInstanceOf(\repository::class, $repo);
        $ref = $fs->create_file_from_reference($this->file_record(17, 'asset.txt', 'text/plain'), $repo->id,
            $fs->pack_reference($source));
        $this->assertTrue($ref->is_external_file());
        $this->assertSame(sha1(self::BYTES), $ref->get_contenthash());
        $this->assertNull(asset_file::resolve($this->context->id, $this->pinned()));
    }

    /** Оборванная ссылка остаётся внешней по контракту хранения урока и сохранённой попытки. */
    public function test_file_readers_reject_orphaned_reference_ids(): void {
        global $DB;

        $storage = get_file_storage();
        $published = $storage->create_file_from_string($this->file_record(17, 'asset.txt', 'text/plain'), self::BYTES);
        $attempt = $storage->create_file_from_string([
            'filearea' => 'attemptasset', 'userid' => $this->student->id,
        ] + $this->file_record(18, 'a1.txt', 'text/plain'), self::BYTES);
        $manifest = ['filename' => 'a1.txt', 'mimetype' => 'text/plain', 'sizebytes' => strlen(self::BYTES),
            'contenthash' => sha1(self::BYTES)];
        $this->assertNotNull(asset_file::resolve($this->context->id, $this->pinned()));
        $this->assertNotNull(asset_file::read_attempt_file($this->context->id, 18, (int) $this->student->id, $manifest));

        $missingid = 2147483647;
        foreach ([$published, $attempt] as $file) {
            $DB->set_field('files', 'referencefileid', $missingid, ['id' => $file->get_id()]);
            $unresolved = $storage->get_file_by_id($file->get_id());
            $this->assertInstanceOf(stored_file::class, $unresolved);
            $this->assertFalse($unresolved->is_external_file());
            $this->assertSame($missingid, (int) $unresolved->get_referencefileid());
        }
        $this->assertNull(asset_file::resolve($this->context->id, $this->pinned()));
        $this->assertNull(asset_file::read_attempt_file($this->context->id, 18, (int) $this->student->id, $manifest));
    }

    /** Обе формы URL Moodle используют один канонический путь с единственным признаком скачивания. */
    public function test_url_and_download_url_use_native_pluginfile_routes(): void {
        global $CFG;
        foreach ([true, false] as $slasharguments) {
            $CFG->slasharguments = $slasharguments;
            foreach (['asset.txt', 'asset'] as $name) {
                $inline = asset_file::url($this->context->id, 17, $name);
                $download = asset_file::download_url($this->context->id, 17, $name);
                $expected = moodle_url::make_pluginfile_url($this->context->id, 'mod_smoothlingua', 'lessonasset', 17, '/', $name);
                $this->assertSame($expected->out(false), $inline->out(false));
                $expecteddownload = moodle_url::make_pluginfile_url($this->context->id, 'mod_smoothlingua', 'lessonasset', 17,
                    '/', $name, true);
                $this->assertSame($expecteddownload->out(false), $download->out(false));
            }
        }
    }

    /** Публикует самостоятельную ревизию, как в восстановленной активности без журнала импорта. */
    private function publish(int $version = 1): void {
        global $DB;
        $this->contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $this->lessonid, 'version' => $version, 'formatversion' => '1.0', 'renderformat' => 'multifill',
            'title' => 'Lesson', 'linecount' => 4, 'sourcecreatedat' => '2026-01-03T02:01:00Z', 'status' => 'published',
        ]);
        $this->pageid = (int) $DB->insert_record('smoothlingua_page', [
            'contentid' => $this->contentid, 'sourceid' => 'p1', 'sourcekey' => hash('sha256', 'p1'), 'sortindex' => 0,
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $this->contentid, ['id' => $this->lessonid]);
    }

    /** Создаёт идентичность и размещение внутри конкретной страницы. */
    private function place(string $type, int $order, ?int $parent = null): int {
        global $DB;
        $source = "v{$this->contentid}-n{$order}";
        $nodeid = $DB->insert_record('smoothlingua_node', [
            'lessonid' => $this->lessonid, 'sourceid' => $source, 'sourcekey' => hash('sha256', $source),
        ]);
        return (int) $DB->insert_record('smoothlingua_nodecontent', [
            'nodeid' => $nodeid, 'contentid' => $this->contentid, 'pageid' => $this->pageid, 'nodetype' => $type,
            'sortindex' => $order, 'parentid' => $parent,
        ]);
    }

    /** Связывает материал с настоящей записью File API, в том числе внутри авторской коллекции данных. */
    private function asset(int $placement, string $original = self::ORIGINAL, bool $nested = false): int {
        global $DB;
        $data = ['nodecontentid' => $placement, 'sortindex' => 0, 'hint' => ''];
        $parent = null;
        if ($nested) {
            $parent = $DB->insert_record('smoothlingua_data', $data + ['datatype' => 'collection', 'datarole' => 'body']);
        }
        $id = $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $placement, 'sortindex' => $nested ? 1 : 0, 'hint' => '',
            'parentid' => $parent, 'datatype' => 'media', 'datarole' => $nested ? null : 'body',
        ]);
        $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $name = $extension === '' ? 'asset' : 'asset.' . $extension;
        $declared = $extension === 'svg' ? 'image/svg+xml' : 'text/plain';
        $assetid = (int) $DB->insert_record('smoothlingua_asset', [
            'dataid' => $id, 'filename' => $name, 'sourcefilename' => text_storage::encode($original),
            'mimetype' => $declared, 'filesize' => strlen(self::BYTES), 'contenthash' => sha1(self::BYTES),
        ]);
        $storedmime = $extension === 'txt' ? 'text/plain' : 'application/octet-stream';
        get_file_storage()->create_file_from_string($this->file_record($assetid, $name, $storedmime), self::BYTES);
        return $assetid;
    }

    /** Подтверждает допуск ровно к одному размещению перед отдельным запросом с изменёнными правами. */
    private function admitted(int $assetid, string $original = self::ORIGINAL): void {
        $cm = get_fast_modinfo($this->course)->get_cm($this->context->instanceid);
        $snapshot = snapshot::read($cm, $this->context, (int) $this->student->id);
        $asset = $snapshot->asset($assetid);
        $snapshot->assert_current();
        $this->assertNotNull($asset);
        $this->assertSame($original, $asset['sourcefilename']);
        $this->assertSame($assetid, $asset['assetid']);
        $file = asset_file::resolve($this->context->id, $asset);
        $this->assertInstanceOf(stored_file::class, $file);
        $this->assertSame(self::BYTES, $file->get_content());
    }

    /** Проверяет повторный запрос именно через callback, включая тело и сведения событий. */
    private function denied(int $assetid, string $name = 'asset.txt', bool $fileevent = true): void {
        $cm = get_fast_modinfo($this->course)->get_cm($this->context->instanceid);
        $sink = $this->redirectEvents();
        $this->expectOutputString('');
        try {
            $this->assertFalse(smoothlingua_pluginfile($this->course, $cm, $this->context, 'lessonasset',
                [(string) $assetid, $name], true, ['embed' => true, 'offline' => true]));
            $events = $sink->get_events();
        } finally {
            $sink->close();
        }
        $fileevents = [];
        foreach ($events as $event) {
            $this->assertNotInstanceOf(course_module_viewed::class, $event);
            if ($event instanceof lesson_read_failed) {
                $log = json_encode($event->get_data(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . $event->get_description();
                foreach ([rtrim(self::BYTES), self::ORIGINAL, 'élève', sha1(self::BYTES), '/pluginfile.php'] as $marker) {
                    $this->assertStringNotContainsString($marker, $log);
                }
                if ($event->other['action'] === 'file') {
                    $fileevents[] = $event;
                }
            }
        }
        if ($fileevent) {
            $this->assertCount(1, $fileevents);
            $event = $fileevents[0];
            $this->assertEquals($this->context->id, $event->contextid);
            $this->assertEquals($this->student->id, $event->userid);
            $this->assertSame([], array_diff(array_keys($event->other), ['action', 'category', 'reason', 'mode', 'nodeid']));
            $this->assertSame('learner', $event->other['mode']);
            $this->assertContains($event->other['category'], ['denied', 'operationfailure', 'contentreadfailure']);
            $this->assertContains($event->other['reason'], ['notavailable', 'unpublished', 'invalidcontent', 'fileunavailable',
                'providerunavailable', 'providererror']);
        }
    }

    /** Штатный callback отклоняет несовместимые область, CM, курс и форму адреса. */
    public function test_callback_requires_canonical_address_and_matching_context(): void {
        $this->publish();
        $id = $this->asset($this->place('media', 0));
        $this->admitted($id);
        $cm = get_fast_modinfo($this->course)->get_cm($this->context->instanceid);
        $args = [(string) $id, 'asset.txt'];
        $coursecontext = \context_course::instance($this->course->id);
        $other = $this->getDataGenerator()->create_course();
        $this->expectOutputString('');
        $this->assertFalse(smoothlingua_pluginfile($other, $cm, $this->context, 'lessonasset', $args, false));
        $this->assertFalse(smoothlingua_pluginfile($this->course, $cm, $coursecontext, 'lessonasset', $args, false));
        $this->assertFalse(smoothlingua_pluginfile($this->course, null, $this->context, 'lessonasset', $args, false));
        $this->assertFalse(smoothlingua_pluginfile($this->course, $cm, $this->context, 'intro', $args, false));
        foreach ([
            [], [$id], ['0' . $id, 'asset.txt'], ['0', 'asset.txt'], [$id, 'sub', 'asset.txt'],
            ['itemid' => $id, 'name' => 'asset.txt'], [$id, self::ORIGINAL], [$id, 'asset.vtt'],
        ] as $invalid) {
            $this->assertFalse(smoothlingua_pluginfile($this->course, $cm, $this->context, 'lessonasset', $invalid, 0));
        }
    }

    /** @return array<string, array{string}> Независимые причины отзыва доступа Moodle. */
    public static function moodle_restrictions(): array {
        return [
            'view prohibited in CM' => ['capability'], 'anonymous' => ['anonymous'],
            'not enrolled' => ['unenrolled'], 'hidden activity' => ['hidden'],
        ];
    }

    /** Файл доступной публикации остаётся под действием логина, видимости CM и capability. */
    #[DataProvider('moodle_restrictions')]
    public function test_callback_rechecks_moodle_access(string $restriction): void {
        global $DB;
        $this->publish();
        $id = $this->asset($this->place('media', 0));
        $this->admitted($id);
        $this->setAdminUser();
        if ($restriction === 'capability') {
            $roleid = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
            assign_capability('mod/smoothlingua:view', CAP_PROHIBIT, $roleid, $this->context->id);
        } else if ($restriction === 'hidden') {
            set_coursemodule_visible($this->context->instanceid, 0);
        }
        $actor = match ($restriction) {
            'anonymous' => null,
            'unenrolled' => $this->getDataGenerator()->create_user(),
            default => $this->student,
        };
        $this->setUser($actor);
        $this->denied($id, fileevent: false);
    }

    /** Равные имя и байты в новой ревизии не продлевают право на старый itemid. */
    public function test_callback_rechecks_publication_even_for_identical_files(): void {
        $this->publish();
        $old = $this->asset($this->place('media', 0));
        $this->admitted($old);
        $this->publish(2);
        $current = $this->asset($this->place('media', 0));
        $this->admitted($current);
        $this->denied($old);
    }

    /** Ревизия с реальной записью File API перестаёт открываться при снятии с публикации. */
    public function test_callback_rechecks_unpublished_revision(): void {
        global $DB;
        $this->publish();
        $id = $this->asset($this->place('media', 0));
        $this->admitted($id);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', null, ['id' => $this->lessonid]);
        $this->denied($id);
    }

    /** После смены состава старый URL закрывается, а общий материал остаётся доступным. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_callback_rechecks_branch_for_old_url(): void {
        global $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $this->preventResetByRollback();
        $this->publish();
        $common = $this->asset($this->place('media', 0));
        $block = $this->place('variants', 1);
        $left = $this->place('variant', 2, $block);
        $leftasset = $this->asset($this->place('media', 3, $left), nested: true);
        $right = $this->place('variant', 4, $block);
        $rightasset = $this->asset($this->place('media', 5, $right), nested: true);
        [$group, $partner] = $this->assign_file_branches();
        $cm = get_fast_modinfo($this->course)->get_cm($this->context->instanceid);
        $publication = reader::read_display_publication($cm);
        $this->assertNotNull($publication);
        $nodes = array_column($publication['placements'], 'nodeid', 'placementid');
        $decision = context::resolve($cm, $publication, (int) $this->student->id, [$nodes[$block]])[$nodes[$block]];
        $this->assertSame('assigned', $decision['state']);
        $this->assertCount(1, $decision['assignments']);
        $this->assertCount(1, $decision['branches']);
        [$branch] = $decision['branches'];
        $files = [$nodes[$left] => $leftasset, $nodes[$right] => $rightasset];
        $this->assertArrayHasKey($branch, $files);
        $id = $files[$branch];
        $this->admitted($id);

        $this->assertTrue(groups_remove_member($group, $partner));
        $this->admitted($common);
        $this->denied($id);
        $file = get_file_storage()->get_file($this->context->id, 'mod_smoothlingua', 'lessonasset', $id, '/', 'asset.txt');
        $this->assertInstanceOf(stored_file::class, $file);
        $this->assertSame(self::BYTES, $file->get_content());
    }

    /** Назначает пару на опубликованный блок через штатный API формы. */
    private function assign_file_branches(): array {
        global $USER;
        $this->setAdminUser();
        $courseid = (int) $this->course->id;
        \core_courseformat\formatactions::cm($courseid)->set_groupmode((int) $this->context->instanceid, VISIBLEGROUPS);
        $generator = $this->getDataGenerator();
        $partner = (int) $generator->create_user()->id;
        $this->assertTrue($generator->enrol_user($partner, $courseid, 'student'));
        $group = (int) $generator->create_group(['courseid' => $courseid])->id;
        $this->assertTrue(groups_add_member($group, (int) $this->student->id));
        $this->assertTrue(groups_add_member($group, $partner));
        $userid = (int) $USER->id;
        [$row] = config::list_targets($courseid, $userid, [], 0, 1)['rows'];
        [$preview] = config::preview($courseid, $userid, [[
            'nodeid' => $row['nodeid'], 'mode' => 'pair', 'operation' => 'replace', 'groupids' => [$group],
            'expected' => $row['expected'],
        ]]);
        $this->assertSame('ready', $preview['status']);
        [$result] = config::apply($courseid, $userid, [[
            'nodeid' => $row['nodeid'], 'confirmtoken' => $preview['confirmtoken'],
        ]]);
        $this->assertSame('saved', $result['status']);
        $this->setUser($this->student);
        return [$group, $partner];
    }

    /** Неоткрытый Answers закрывает и дочерний материал с вложенными данными. */
    public function test_callback_uses_answer_owner_for_nested_file(): void {
        $this->publish();
        $task = $this->place('task', 0);
        $common = $this->asset($this->place('media', 1, $task));
        $answers = $this->place('answerKey', 2, $task);
        $id = $this->asset($this->place('media', 3, $answers), nested: true);
        $this->admitted($common);
        $this->denied($id);
    }

    /** Старый URL не открывает файл после утраты подтверждённых байтов. */
    public function test_callback_reports_one_failure_for_missing_file(): void {
        $this->publish();
        $id = $this->asset($this->place('media', 0));
        $this->admitted($id);
        $file = get_file_storage()->get_file($this->context->id, 'mod_smoothlingua', 'lessonasset', $id, '/', 'asset.txt');
        $this->assertInstanceOf(stored_file::class, $file);
        $file->delete();
        $this->denied($id);
    }

    /** SVG имеет в подтверждённой проекции только ссылку скачивания и MIME записи File API. */
    public function test_snapshot_projects_svg_as_attachment_only(): void {
        $this->publish();
        $id = $this->asset($this->place('media', 0), 'Image.SVG');
        $cm = get_fast_modinfo($this->course)->get_cm($this->context->instanceid);
        $snapshot = snapshot::read($cm, $this->context, (int) $this->student->id);
        $page = $snapshot->page('p1');
        $snapshot->assert_current();
        $this->assertNotNull($page);
        $asset = $page['nodes'][0]['data'][0]['value'];
        $this->assertSame($id, $asset['assetid']);
        $this->assertNull($asset['url']);
        $this->assertInstanceOf(moodle_url::class, $asset['downloadurl']);
        $this->assertSame('application/octet-stream', $asset['file']->get_mimetype());
        $expected = moodle_url::make_pluginfile_url($this->context->id, 'mod_smoothlingua', 'lessonasset', $id,
            '/', 'asset.svg', true);
        $this->assertSame($expected->out(false), $asset['downloadurl']->out(false));
    }

    /** Декодированное исходное имя остаётся точным и не замещает сегмент URL. */
    public function test_snapshot_preserves_byte_encoded_name_and_literal_zero(): void {
        $this->publish();
        foreach (['~smoothlingua:b64~Урок "élève".TXT', '0'] as $index => $original) {
            $id = $this->asset($this->place('media', $index), $original);
            $this->admitted($id, $original);
            $canonical = $original === '0' ? 'asset' : 'asset.txt';
            $url = asset_file::download_url($this->context->id, $id, $canonical);
            $expected = moodle_url::make_pluginfile_url($this->context->id, 'mod_smoothlingua', 'lessonasset', $id,
                '/', $canonical, true);
            $this->assertSame($expected->out(false), $url->out(false));
        }
    }
}
