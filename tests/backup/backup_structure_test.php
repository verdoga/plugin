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
use core\exception\moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SimpleXMLElement;
use stored_file;

/**
 * Проверяет состав готовой нативной копии по исходным записям и логическим адресам файлов.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\backup_smoothlingua_activity_structure_step::class)]
final class backup_structure_test extends \advanced_testcase {
    /** @var string Литерал, совпадающий с представлением NULL в штатном XML Moodle. */
    private const string MARKER = '$@NULL@$';

    /** @var string Внутренние файлы совпадают побайтно при разных именах и областях. */
    private const string BYTES = "First line\r\nSecond line\n";

    /** @var int Курс исходного урока. */
    private int $courseid;

    /** @var int Постоянная запись исходного урока. */
    private int $lessonid;

    /** @var int Экземпляр активности. */
    private int $instanceid;

    /** @var int Штатный элемент курса. */
    private int $cmid;

    /** @var int Контекст файла исходного элемента. */
    private int $contextid;

    /** @var int Раздел, которому соответствует сохранённая привязка. */
    private int $sectionid;

    /** @var int Исходная действующая привязка. */
    private int $scopeid;

    /** @var int Старый идентификатор опубликованной ревизии. */
    private int $contentid;

    /** @var int Старый идентификатор текущего вложения. */
    private int $assetid;

    /** @var array<string, array<int, array>> Ожидаемые значения по XML-пути и старому первичному ключу. */
    private array $rows = [];

    /** @var array<int, stored_file> Независимая опись файлов, созданных для текущего урока. */
    private array $files = [];

    /** @var list<int> Учётные записи, указанные в попытках или назначениях. */
    private array $historyusers = [];

    /** Готовит реальный CM с опубликованной версией без ссылки на задание импорта. */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/repository/lib.php');
        $this->courseid = (int) $this->getDataGenerator()->create_course(['numsections' => 2])->id;
        $this->lessonid = $this->row('lesson', ['courseid' => $this->courseid], [
            'sourceid' => 'MiXeD', 'sourcekey' => hash('sha256', 'mixed'), 'ordertext' => '001.0',
        ], 'lesson');
        $this->instanceid = $this->row('', ['course' => $this->courseid, 'lessonid' => $this->lessonid], [
            'name' => self::MARKER . "\nLesson", 'intro' => '<p>@@PLUGINFILE@@/intro.txt</p>',
            'introformat' => FORMAT_HTML, 'timecreated' => 70, 'timemodified' => 82,
        ], '.');
        $this->cmid = (int) add_course_module((object) [
            'course' => $this->courseid, 'instance' => $this->instanceid, 'visible' => 1,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        $this->sectionid = (int) course_add_cm_to_section($this->courseid, $this->cmid, 1);
        $this->contextid = (int) \context_module::instance($this->cmid)->id;
        $this->scopeid = (int) $DB->insert_record('smoothlingua_scope', [
            'courseid' => $this->courseid, 'kind' => 'flat', 'sectionid' => $this->sectionid,
            'sourcetitle' => self::MARKER, 'scopekey' => hash('sha256', "flat\0" . $this->sectionid),
        ]);
        $DB->set_field('smoothlingua_lesson', 'scopeid', $this->scopeid, ['id' => $this->lessonid]);
        $DB->insert_record('smoothlingua_coursecfg', [
            'courseid' => $this->courseid, 'peerreviewenabled' => 1, 'teacherreviewenabled' => 0, 'commonresultsenabled' => 1,
        ]);
        $this->contentid = $this->revision(2, 'published', true);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $this->contentid, ['id' => $this->lessonid]);
    }

    /**
     * Записывает фикстуру и сохраняет именно поля, предусмотренные контрактом для этого пути.
     *
     * @param array<string, mixed> $owner Служебные связи, задаваемые вложенностью XML.
     * @param array<string, mixed> $fields Переносимые поля исходной строки.
     */
    private function row(string $table, array $owner, array $fields, string $path = ''): int {
        global $DB;
        $tablename = $table === '' ? 'smoothlingua' : 'smoothlingua_' . $table;
        $id = (int) $DB->insert_record($tablename, $owner + $fields);
        if ($path !== '') {
            $this->rows[$path][$id] = $fields;
        }
        return $id;
    }

    /** Различает номер DSL, версию урока и собственный формат отображения. */
    private function revision(int $version, string $status, bool $include = false): int {
        return $this->row('content', ['lessonid' => $this->lessonid, 'status' => $status, 'importlessonid' => null], [
            'version' => $version, 'formatversion' => '1.0', 'renderformat' => 'multifill',
            'title' => 'Revision ' . $version, 'subtitle' => null, 'linecount' => 4, 'sourcecreatedat' => '2026-01-03T02:01:00Z',
        ], $include ? 'lesson/content' : '');
    }

    /** Создаёт идентичность независимо от физического размещения. */
    private function node(string $source, bool $include): int {
        return $this->row('node', ['lessonid' => $this->lessonid], [
            'sourceid' => $source, 'sourcekey' => hash('sha256', $source),
        ], $include ? 'lesson/nodes/node' : '');
    }

    /** Добавляет страницу с независимо заданным авторским порядком. */
    private function page(int $contentid, string $source, int $index): int {
        return $this->row('page', ['contentid' => $contentid], [
            'sourceid' => $source, 'sourcekey' => hash('sha256', $source), 'title' => self::MARKER, 'sortindex' => $index,
        ], $contentid === $this->contentid ? 'lesson/content/pages/page' : '');
    }

    /** Размещение и его родитель ссылаются на старые ID области текущей страницы. */
    private function place(int $contentid, int $pageid, int $nodeid, string $type, int $index, ?int $parent = null): int {
        return $this->row('nodecontent', ['contentid' => $contentid], [
            'pageid' => $pageid, 'nodeid' => $nodeid, 'parentid' => $parent, 'nodetype' => $type, 'sortindex' => $index,
            'speaking' => $type === 'task' ? 1 : null, 'stepped' => $type === 'task' ? 0 : null,
            'checkable' => $type === 'ordering' ? 1 : null,
        ], $contentid === $this->contentid ? 'lesson/content/placements/placement' : '');
    }

    /** Формирует вложенность данных и два разных эталона с нетривиальным порядком ID. */
    private function published_graph(): int {
        $second = $this->page($this->contentid, 'PageB', 1);
        $first = $this->page($this->contentid, 'PageA', 0);
        $task = $this->node('SpeakingTask', true);
        $parent = $this->place($this->contentid, $first, $task, 'task', 0);
        $placement = $this->place($this->contentid, $first, $this->node('Order', true), 'ordering', 1, $parent);
        $owner = ['nodecontentid' => $placement];
        $datapath = 'lesson/content/dataitems/data';
        $collection = $this->row('data', [], $owner + [
            'parentid' => null, 'sortindex' => 0, 'datatype' => 'collection', 'datarole' => 'items', 'textvalue' => null,
            'hint' => '',
        ], $datapath);
        $item = $this->row('data', [], $owner + [
            'parentid' => $collection, 'sortindex' => 1, 'datatype' => 'text', 'datarole' => 'item',
            'textvalue' => '~smoothlingua:b64~' . base64_encode("a\0b"), 'hint' => "Hint\r\n☃\r\t\x01\x1f",
        ], $datapath);
        $answers = [1 => '~smoothlingua:b64~' . base64_encode('~smoothlingua:b64~literal'), 0 => self::MARKER];
        foreach ($answers as $sortindex => $answer) {
            $this->row('answerkey', [], ['dataid' => $item, 'sortindex' => $sortindex, 'answertext' => $answer],
                'lesson/content/answerkeys/answerkey');
        }
        $media = $this->place($this->contentid, $second, $this->node('Media', true), 'media', 0);
        $this->asset($media, self::BYTES, true);
        return $task;
    }

    /** Помечает разными байтами актуальное медиа, прежнее медиа и ещё не опубликованную замену. */
    private function asset(int $placement, string $bytes, bool $include): void {
        $dataid = $this->row('data', [], [
            'nodecontentid' => $placement, 'parentid' => null, 'sortindex' => 0, 'datatype' => 'media',
            'datarole' => 'body', 'hint' => '', 'textvalue' => null,
        ], $include ? 'lesson/content/dataitems/data' : '');
        $assetid = $this->row('asset', [], [
            'dataid' => $dataid, 'sourcefilename' => 'Original.TXT', 'filename' => 'asset.txt', 'mimetype' => 'text/plain',
            'filesize' => strlen($bytes), 'contenthash' => sha1($bytes),
        ], $include ? 'lesson/content/assets/asset' : '');
        $file = get_file_storage()->create_file_from_string([
            'contextid' => $this->contextid, 'component' => 'mod_smoothlingua', 'filearea' => 'lessonasset',
            'itemid' => $assetid, 'filepath' => '/', 'filename' => 'asset.txt', 'mimetype' => 'text/plain',
        ], $bytes);
        if ($include) {
            $this->files[$file->get_id()] = $file;
            $this->assetid = $assetid;
            $this->assertNotSame($dataid, $assetid);
        }
    }

    /** Добавляет живые источники, которые ошибочно попали бы в общий SELECT по уроку или контексту. */
    private function other_revisions(bool $history): array {
        $removed = [];
        foreach ([1 => 'published', 3 => 'ready'] as $version => $status) {
            $contentid = $this->revision($version, $status);
            $pageid = $this->page($contentid, 'ArchivedPage-' . $version, 0);
            $nodeid = $this->node('ArchivedNode-' . $version, false);
            $placement = $this->place($contentid, $pageid, $nodeid, 'media', 0);
            $this->asset($placement, 'excluded revision ' . $version, false);
            if ($version === 1) {
                $attempt = $this->node('AttemptOnly', $history);
                $parent = $this->place($contentid, $pageid, $attempt, 'task', 1);
                $removed[] = $attempt;
                $response = $this->node('ResponseOnly', $history);
                $this->place($contentid, $pageid, $response, 'question', 2, $parent);
                $removed[] = $response;
            }
        }
        return $removed;
    }

    /** Фиксирует автора назначения и ответ на исчезнувшую ноду, отличную от владельца попытки. */
    private function history(int $task, int $attemptnode, int $responsenode, bool $include): void {
        $generator = $this->getDataGenerator();
        $teacher = (int) $generator->create_user()->id;
        $this->historyusers[] = $teacher;
        $speaking = $this->row('speaking', [], [
            'nodeid' => $task, 'mode' => 'individual', 'assignedby' => $teacher, 'timeassigned' => 91,
        ], 'lesson/speakings/speaking');
        if (!$include) {
            unset($this->rows['lesson/speakings/speaking'][$speaking]['assignedby']);
            unset($this->rows['lesson/speakings/speaking'][$speaking]['timeassigned']);
        }
        $this->row('speaking', [], [
            'nodeid' => $attemptnode, 'mode' => 'individual', 'assignedby' => null, 'timeassigned' => 80,
        ], $include ? 'lesson/speakings/speaking' : '');
        foreach (['Student A', 'Student B'] as $index => $answer) {
            $student = (int) $generator->create_user()->id;
            $generator->enrol_user($student, $this->courseid, 'student');
            $this->historyusers[] = $student;
            $attempt = $this->row('attempt', [], [
                'nodeid' => $attemptnode, 'userid' => $student, 'attemptno' => 2, 'iscomplete' => 1,
                'timecreated' => 99, 'timemodified' => 108, 'timesubmitted' => 105,
            ], $include ? 'lesson/attempts/attempt' : '');
            $response = $this->row('response', [], [
                'attemptid' => $attempt, 'nodeid' => $responsenode, 'inputkind' => 'question', 'correctunits' => $index,
                'totalunits' => 1, 'timechecked' => 108, 'timecreated' => 102, 'timemodified' => 108,
            ], $include ? 'lesson/responses/response' : '');
            $this->row('responsevalue', [], [
                'responseid' => $response, 'sortindex' => 0, 'inputindex' => 1, 'choiceindex' => null, 'placeindex' => null,
                'textvalue' => $answer, 'textformat' => null, 'itemlabel' => self::MARKER,
                'choicelabel' => '', 'iscorrect' => $index,
            ], $include ? 'lesson/responsevalues/responsevalue' : '');
        }
    }

    /** Создаёт внутренние ссылки, пустую директорию, локальный alias и список относящихся к ним каталогов. */
    private function intro_files(): void {
        $fs = get_file_storage();
        $base = [
            'component' => 'mod_smoothlingua', 'contextid' => $this->contextid, 'filearea' => 'intro', 'itemid' => 0,
            'author' => 'File Author', 'license' => 'allrightsreserved', 'userid' => get_admin()->id,
        ];
        foreach (['/' => 'intro.txt', '/nested/' => 'same-bytes.txt'] as $path => $name) {
            $file = $fs->create_file_from_string($base + ['filepath' => $path, 'filename' => $name], self::BYTES);
            $this->files[$file->get_id()] = $file;
        }
        $repositories = \repository::get_instances(['type' => 'local']);
        $repository = reset($repositories);
        $this->assertInstanceOf(\repository::class, $repository);
        $reference = $fs->pack_reference([
            'contextid' => $this->contextid, 'component' => 'mod_smoothlingua', 'filearea' => 'lessonasset',
            'itemid' => $this->assetid, 'filepath' => '/', 'filename' => 'asset.txt',
        ]);
        $alias = $fs->create_file_from_reference($base + [
            'filepath' => '/', 'filename' => 'alias.txt', 'contenthash' => sha1(self::BYTES), 'filesize' => strlen(self::BYTES),
        ], $repository->id, $reference);
        $this->assertSame(sha1(self::BYTES), $alias->get_contenthash());
        $this->files[$alias->get_id()] = $alias;
        $fs->create_directory($this->contextid, 'mod_smoothlingua', 'intro', 0, '/empty/');
        $directories = [['intro', 0, '/'], ['intro', 0, '/nested/'], ['intro', 0, '/empty/'], ['lessonasset', $this->assetid, '/']];
        foreach ($directories as [$area, $itemid, $path]) {
            $directory = $fs->get_file($this->contextid, 'mod_smoothlingua', $area, $itemid, $path, '.');
            $this->assertInstanceOf(stored_file::class, $directory);
            $this->files[$directory->get_id()] = $directory;
        }
    }

    /** Проверяет исключения на заполненных служебных таблицах и отдельных физических байтах. */
    private function import_journal(): void {
        global $DB;
        $job = $this->row('import', [], [
            'userid' => get_admin()->id, 'courseid' => $this->courseid, 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'private-import.zip', 'zipbytes' => 12, 'mode' => 'replace', 'phase' => 'stagefiles',
            'status' => 'running', 'timecreated' => 150, 'timemodified' => 160,
        ]);
        $scope = $this->row('imp_scope', [], ['importid' => $job, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved']);
        $plan = $this->row('imp_lesson', [], [
            'importid' => $job, 'planscopeid' => $scope, 'lessonid' => $this->lessonid, 'cmid' => $this->cmid,
            'sourceid' => 'MiXeD', 'sourcekey' => hash('sha256', 'mixed'), 'entryname' => 'private-entry.json',
            'version' => 3, 'expectedversion' => 2, 'title' => 'Private plan', 'linecount' => 4,
            'sourcecreatedat' => '2026-01-03T02:01:00Z', 'sortindex' => 0, 'status' => 'prepared',
        ]);
        $DB->set_field('smoothlingua_content', 'importlessonid', $plan, ['lessonid' => $this->lessonid, 'version' => 3]);
        $this->row('imp_piece', [], [
            'importid' => $job, 'importlessonid' => $plan, 'sortindex' => 1, 'phase' => 'copyzip', 'status' => 'done',
            'cursorstate' => 'private-work-cursor', 'timemodified' => 160,
        ]);
        foreach (['importzip' => 'private-import.zip', 'importasset' => 'work.txt'] as $area => $name) {
            get_file_storage()->create_file_from_string([
                'contextid' => \context_system::instance()->id, 'component' => 'mod_smoothlingua', 'filearea' => $area,
                'itemid' => $job, 'filepath' => '/', 'filename' => $name,
            ], $name);
        }
    }

    /** Извлекает именно результат штатной упаковки в отдельный каталог запроса. */
    private function archive(bool $course, bool $users, bool $userinfo): string {
        $controller = new backup_controller(
            $course ? backup::TYPE_1COURSE : backup::TYPE_1ACTIVITY, $course ? $this->courseid : $this->cmid,
            backup::FORMAT_MOODLE, backup::INTERACTIVE_NO, backup::MODE_GENERAL, get_admin()->id,
        );
        try {
            $plan = $controller->get_plan();
            $plan->get_setting('users')->set_value($users);
            $local = $plan->get_setting('smoothlingua_' . $this->cmid . '_userinfo');
            if ($users) {
                $local->set_value($userinfo);
            }
            $this->assertSame($users && $userinfo, (bool) $local->get_value());
            $this->assertTrue((bool) $plan->get_setting('files')->get_value());
            $controller->execute_plan();
            $archive = $controller->get_results()['backup_destination'];
            $this->assertInstanceOf(stored_file::class, $archive);
            $this->assertStringEndsWith('.mbz', $archive->get_filename());
            $directory = make_request_directory();
            $this->assertNotFalse($archive->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $directory));
            return $directory;
        } finally {
            $controller->destroy();
        }
    }

    /** Читает член окончательной описи с явной диагностикой отсутствующего файла. */
    private function xml(string $path): SimpleXMLElement {
        $this->assertFileExists($path);
        $xml = simplexml_load_file($path, SimpleXMLElement::class, LIBXML_NONET);
        $this->assertInstanceOf(SimpleXMLElement::class, $xml);
        return $xml;
    }

    /** Поля точного транспорта сравниваются с хранимой формой, включая внутреннее экранирование NUL. */
    private function assert_fields(SimpleXMLElement $row, array $fields): void {
        $exact = [
            'name', 'sourceid', 'ordertext', 'sourcetitle', 'title', 'subtitle', 'textvalue', 'hint', 'answertext',
            'sourcefilename', 'itemlabel', 'choicelabel',
        ];
        foreach ($fields as $field => $value) {
            $this->assertCount(1, $row->xpath('./' . $field), $row->getName() . '/' . $field);
            $expected = $value === null ? self::MARKER : (string) $value;
            if ($value !== null && in_array($field, $exact, true)) {
                $expected = 'b64:' . base64_encode((string) $value);
            }
            $this->assertSame($expected, (string) $row->{$field}, $row->getName() . '/' . $field);
        }
    }

    /** Сверяет полный набор исходных ID, старые FK и авторский порядок независимо от порядка SQL-вставки. */
    private function assert_graph(SimpleXMLElement $activity, bool $history): void {
        $this->assertSame((string) $this->cmid, (string) $activity['moduleid']);
        $this->assertSame((string) $this->instanceid, (string) $activity['id']);
        $this->assertSame((string) $this->contextid, (string) $activity['contextid']);
        $this->assertSame('smoothlingua', (string) $activity['modulename']);
        $module = $activity->smoothlingua;
        $this->assertCount(1, $module);
        $this->assert_fields($module, [
            'archiveversion' => 5, 'state' => 'published', 'historyincluded' => (int) $history, 'reviewepoch' => 1,
        ]);
        foreach ($this->rows as $path => $expectedrows) {
            $rows = $module->xpath($path);
            $this->assertCount(count($expectedrows), $rows, $path);
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $this->assertArrayHasKey($id, $expectedrows, $path);
                $this->assert_fields($row, $expectedrows[$id]);
                unset($expectedrows[$id]);
            }
        }
        foreach ($module->xpath('lesson/attempts/attempt') as $attempt) {
            $this->assert_fields($attempt, ['workkind' => 'personal', 'ispeerreviewed' => 0, 'isteacherreviewed' => 0]);
        }
        foreach (['pages/page', 'answerkeys/answerkey'] as $path) {
            $order = $module->xpath('lesson/content/' . $path . '/sortindex');
            $this->assertSame(['0', '1'], array_map('strval', $order), $path);
        }
        $this->assertSame([], $module->xpath('.//importlessonid | .//importid | .//zipname | .//cursorstate | .//deletioncmid'));
        if (!$history) {
            $personal = './/attempt | .//response | .//responsevalue | .//assignedby | .//timeassigned';
            $this->assertSame([], $module->xpath($personal));
        }
    }

    /** Проверяет старые section ID модуля и область передачи настроек всего курса. */
    private function assert_placement(SimpleXMLElement $module, SimpleXMLElement $nativemodule, bool $course, bool $moved): void {
        $sectionid = get_coursemodule_from_id('smoothlingua', $this->cmid, $this->courseid, false, MUST_EXIST)->section;
        $this->assertSame((string) $sectionid, (string) $nativemodule->sectionid);
        if (!$course) {
            $this->assertSame([], $module->xpath('courseconfig | scopes/scope | lesson/scopeid[. != "$@NULL@$"]'));
            return;
        }
        $this->assertCount(1, $module->xpath('courseconfig'));
        $this->assert_fields($module->courseconfig, [
            'courseid' => $this->courseid, 'configured' => 1, 'peerreviewenabled' => 1, 'teacherreviewenabled' => 0,
            'commonresultsenabled' => 1,
        ]);
        if ($moved) {
            $this->assertNotSame($this->sectionid, (int) $sectionid);
            $this->assertSame([], $module->xpath('scopes/scope | lesson/scopeid[. != "$@NULL@$"]'));
            return;
        }
        $this->assertCount(1, $module->xpath('scopes/scope'));
        $this->assertSame((string) $this->scopeid, (string) $module->scopes->scope['id']);
        $this->assert_fields($module->scopes->scope, [
            'sectionid' => $this->sectionid, 'kind' => 'flat', 'parentid' => null, 'sourcetitle' => self::MARKER,
        ]);
        $this->assert_fields($module->lesson, ['scopeid' => $this->scopeid]);
    }

    /** Выявляет подмену одного из равных по hash файлов и попадание лишних аннотаций. */
    private function assert_files(string $directory, SimpleXMLElement $module, SimpleXMLElement $references): void {
        $expectedids = array_keys($this->files);
        $fileids = array_map('intval', array_map('strval', $references->xpath('fileref/file/id')));
        $this->assertEqualsCanonicalizing($expectedids, $fileids, 'inforef.xml');
        $native = $this->xml($directory . '/files.xml')->xpath('file[component="mod_smoothlingua"]');
        $manifest = $module->xpath('files/file');
        foreach ([$native, $manifest] as $rows) {
            $this->assertEqualsCanonicalizing($expectedids, array_map(static fn($row) => (int) $row['id'], $rows));
            foreach ($rows as $row) {
                $file = $this->files[(int) $row['id']];
                $this->assert_fields($row, [
                    'component' => $file->get_component(), 'filearea' => $file->get_filearea(),
                    'filepath' => $file->get_filepath(), 'filename' => $file->get_filename(),
                    'contenthash' => $file->get_contenthash(), 'filesize' => $file->get_filesize(),
                ]);
            }
        }
        foreach ($native as $row) {
            $file = $this->files[(int) $row['id']];
            $this->assert_fields($row, [
                'contextid' => $this->contextid, 'itemid' => $file->get_itemid(), 'userid' => $file->get_userid(),
                'mimetype' => $file->get_mimetype(), 'sortorder' => $file->get_sortorder(), 'status' => $file->get_status(),
                'timecreated' => $file->get_timecreated(), 'timemodified' => $file->get_timemodified(),
                'author' => $file->get_author(), 'license' => $file->get_license(), 'source' => $file->get_source(),
                'repositorytype' => $file->get_repository_type(), 'repositoryid' => $file->get_repository_id(),
                'reference' => $file->get_reference(),
            ]);
        }
        foreach ($manifest as $row) {
            $file = $this->files[(int) $row['id']];
            $kind = match (true) {
                $file->is_directory() => 'directory',
                $file->is_external_file() => 'alias',
                default => 'internal',
            };
            $this->assertSame($kind, (string) $row->kind);
            foreach (['cmid' => $this->cmid, 'instanceid' => $this->instanceid, 'contextid' => $this->contextid,
                    'itemid' => $file->get_itemid()] as $field => $value) {
                $coordinate = $row->xpath($field . ' | old' . $field);
                $this->assertCount(1, $coordinate, $field);
                $this->assertSame((string) $value, (string) $coordinate[0], $field);
            }
        }
        $blob = static fn(string $bytes): string => $directory . '/files/'
            . \backup_file_manager::get_backup_content_file_location(sha1($bytes));
        $this->assertSame(self::BYTES, file_get_contents($blob(self::BYTES)));
        foreach (['excluded revision 1', 'excluded revision 3', 'private-import.zip', 'work.txt'] as $excluded) {
            $this->assertFileDoesNotExist($blob($excluded));
        }
    }

    /** @return array<string, array{bool, bool, bool, bool}> Варианты уровня копии, root/local users и переноса CM. */
    public static function archive_settings(): array {
        return [
            'activity with history' => [false, true, true, false],
            'activity without local history' => [false, true, false, false],
            'course without users' => [true, false, false, false],
            'course after move' => [true, true, true, true],
        ];
    }

    /** Проверяет результат упаковки, включая различие root users и локальной истории активности. */
    #[DataProvider('archive_settings')]
    public function test_native_archive(bool $course, bool $users, bool $userinfo, bool $moved): void {
        global $DB;
        $history = $users && $userinfo;
        if (!$users) {
            $DB->set_field('smoothlingua', 'name', self::MARKER, ['id' => $this->instanceid]);
            $this->rows['.'][$this->instanceid]['name'] = self::MARKER;
        }
        $task = $this->published_graph();
        [$attemptnode, $responsenode] = $this->other_revisions($history);
        $this->history($task, $attemptnode, $responsenode, $history);
        $this->import_journal();
        $this->intro_files();
        if ($moved) {
            $section = get_fast_modinfo($this->courseid)->get_section_info(2, MUST_EXIST);
            \core_courseformat\formatactions::cm($this->courseid)->move_end_section($this->cmid, (int) $section->id);
        }
        $directory = $this->archive($course, $users, $userinfo);
        $activitydir = $directory . '/activities/smoothlingua_' . $this->cmid;
        $activity = $this->xml($activitydir . '/smoothlingua.xml');
        $references = $this->xml($activitydir . '/inforef.xml');
        $this->assert_graph($activity, $history);
        $this->assert_placement($activity->smoothlingua, $this->xml($activitydir . '/module.xml'), $course, $moved);
        $this->assert_files($directory, $activity->smoothlingua, $references);
        $userrefs = array_map('intval', array_map('strval', $references->xpath('userref/user/id')));
        $actualhistoryusers = array_values(array_intersect($this->historyusers, $userrefs));
        $this->assertEqualsCanonicalizing($history ? $this->historyusers : [], $actualhistoryusers);
    }

    /** Непредусмотренный файл в itemid опубликованного вложения прерывает копирование и сохраняет исходник. */
    public function test_unexpected_asset_file_aborts_backup(): void {
        global $DB;
        $this->published_graph();
        $fs = get_file_storage();
        $extra = $fs->create_file_from_string([
            'component' => 'mod_smoothlingua', 'contextid' => $this->contextid, 'filearea' => 'lessonasset',
            'itemid' => $this->assetid, 'filepath' => '/', 'filename' => 'extra.txt',
        ], 'different bytes');
        try {
            $this->archive(false, false, false);
            $this->fail('Backup accepted an extra file in a current asset.');
        } catch (moodle_exception $exception) {
            $this->assertSame('backupinvalidsnapshot', $exception->errorcode);
        }
        $this->assertSame($this->contentid, (int) $DB->get_field('smoothlingua_lesson', 'currentcontentid',
            ['id' => $this->lessonid], MUST_EXIST));
        $this->assertSame('different bytes', $fs->get_file_by_id($extra->get_id())->get_content());
        $original = $fs->get_file($this->contextid, 'mod_smoothlingua', 'lessonasset', $this->assetid, '/', 'asset.txt');
        $this->assertInstanceOf(stored_file::class, $original);
        $this->assertSame(self::BYTES, $original->get_content());
    }
}
