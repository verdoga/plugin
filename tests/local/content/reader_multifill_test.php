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
use core\exception\require_login_exception;
use core\exception\required_capability_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * Проверки выдачи уже записанных деревьев через публичные точки входа reader.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(reader::class)]
final class reader_multifill_test extends \advanced_testcase {
    /** @var int Начало диапазона координат в хранимой строке по контракту формата. */
    private const int GAP_BASE = 268435456;

    /** @var int Курс тестового элемента. */
    private int $courseid;

    /** @var int Постоянный ID урока. */
    private int $lessonid;

    /** @var int Элемент курса, через который проходит авторизованный запрос. */
    private int $cmid;

    /** @var stdClass Записанный на курс учащийся. */
    private stdClass $student;

    /** Создаёт реальный контекст Moodle и связывает экземпляр с постоянным уроком. */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        require_once($CFG->dirroot . '/course/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $this->courseid = (int) $generator->create_course()->id;
        $this->student = $generator->create_user();
        $generator->enrol_user($this->student->id, $this->courseid, 'student');
        $this->lessonid = $this->lesson('lesson');
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $this->courseid, 'lessonid' => $this->lessonid, 'name' => 'Reader exercise',
            'intro' => '', 'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $this->cmid = (int) add_course_module((object) [
            'course' => $this->courseid, 'instance' => $instanceid,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($this->courseid, $this->cmid, 0);
        $this->setUser($this->student);
    }

    /** Создаёт независимую область идентичности в курсе. */
    private function lesson(string $sourceid): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
    }

    /** Создаёт отдельный импорт, план данного урока и квитанцию копирования. */
    private function plan(int $lessonid, int $version): stdClass {
        global $DB;
        $lesson = $DB->get_record('smoothlingua_lesson', ['id' => $lessonid], '*', MUST_EXIST);
        $importid = (int) $DB->insert_record('smoothlingua_import', [
            'courseid' => $this->courseid, 'userid' => get_admin()->id, 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'reader.zip', 'zipbytes' => 512, 'phase' => 'cleanup', 'status' => 'done',
            'timecreated' => 1, 'timemodified' => 2,
        ]);
        $scopeid = $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $importid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
        ]);
        $planid = (int) $DB->insert_record('smoothlingua_imp_lesson', [
            'importid' => $importid, 'planscopeid' => $scopeid, 'lessonid' => $lessonid,
            'sourceid' => $lesson->sourceid, 'sourcekey' => $lesson->sourcekey, 'entryname' => 'lesson.json',
            'version' => $version, 'title' => 'Fixture', 'linecount' => 3, 'sourcecreatedat' => '2026-01-01T00:00:00Z',
            'sortindex' => 0, 'status' => 'published',
        ]);
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $importid, 'sortindex' => 1, 'phase' => 'copyzip', 'status' => 'done',
            'cursorstate' => 'multifill-v1', 'timemodified' => 2,
        ]);
        return (object) ['planid' => $planid, 'pieceid' => $pieceid, 'importid' => $importid];
    }

    /** Готовит независимое дерево и страницу, не переключая текущую публикацию. */
    private function revision(int $version = 1, string $renderformat = 'multifill', ?int $lessonid = null): stdClass {
        global $DB;
        $lessonid ??= $this->lessonid;
        $revision = $this->plan($lessonid, $version);
        $revision->contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $lessonid, 'importlessonid' => $revision->planid, 'version' => $version, 'formatversion' => '1.0',
            'renderformat' => $renderformat, 'title' => 'Fixture', 'linecount' => 3,
            'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ]);
        $sourceid = 'page-' . $version;
        $revision->pageid = (int) $DB->insert_record('smoothlingua_page', [
            'contentid' => $revision->contentid, 'sourceid' => $sourceid, 'sourcekey' => hash('sha256', $sourceid),
            'sortindex' => 0,
        ]);
        return $revision;
    }

    /** Переключает указатель независимо от номеров записей в плане и дереве. */
    private function publish(stdClass $revision): void {
        global $DB;
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $revision->contentid, ['id' => $this->lessonid]);
    }

    /** Создаёт постоянную идентичность, в том числе для ещё не опубликованного размещения. */
    private function node(string $sourceid, ?int $lessonid = null): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_node', [
            'lessonid' => $lessonid ?? $this->lessonid, 'sourceid' => $sourceid, 'sourcekey' => hash('sha256', $sourceid),
        ]);
    }

    /** Размещает постоянную ноду в заданной ревизии. */
    private function place(
        stdClass $revision,
        int $nodeid,
        int $index = 0,
        string $type = 'multifill',
        ?bool $checked = true,
        ?int $parent = null,
    ): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_nodecontent', [
            'nodeid' => $nodeid, 'contentid' => $revision->contentid, 'pageid' => $revision->pageid,
            'nodetype' => $type, 'sortindex' => $index, 'checkable' => $checked, 'parentid' => $parent,
        ]);
    }

    /**
     * Записывает подготовленные данные; физический порядок ключей обратен авторскому.
     *
     * @param list<string> $answers Альтернативы данного элемента в авторском порядке.
     */
    private function data(
        int $placement,
        int $index,
        string $role,
        ?string $value,
        array $answers = [],
        string $hint = '',
        string $type = 'text',
        ?int $parent = null,
    ): int {
        global $DB;
        $id = (int) $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $placement, 'parentid' => $parent, 'sortindex' => $index,
            'datatype' => $type, 'datarole' => $role, 'textvalue' => text_storage::encode($value), 'hint' => $hint,
        ]);
        foreach (array_reverse($answers, true) as $order => $answer) {
            $DB->insert_record('smoothlingua_answerkey', [
                'dataid' => $id, 'sortindex' => $order, 'answertext' => text_storage::encode($answer),
            ]);
        }
        return $id;
    }

    /** Проверяет имена и типы полей записи; порядок полей ассоциативного массива произволен. */
    private function assert_record(array $expected, array $actual): void {
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    /** Учебный ответ содержит только материал и координаты в байтах отображаемого UTF-8. */
    public function test_projected_multiline_page_and_ordered_server_keys(): void {
        $revision = $this->revision();
        $this->publish($revision);
        $task = $this->place($revision, $this->node('parent'), type: 'task', checked: null);
        $nodeid = $this->node('Узел-A');
        $placement = $this->place($revision, $nodeid, 1, parent: $task);
        $stored = "Я🙂 \\_____\\{L\\} + _____\r\n\\@Answer т _____ \\{End\\}\n";
        $visible = "Я🙂 _____{L} + _____\r\n@Answer т _____ {End}\n";
        $this->data($placement, 0, 'body', $stored, ['KEY-old-first'], 'first hint');
        $this->data($placement, 1, 'multifillpart', '', ['KEY-slot', ''], 'second hint');
        $this->data($placement, 2, 'multifillpart', '');
        $collection = $this->data($placement, 3, 'body', null, ['KEY-collection'], 'collection hint', 'collection');
        $this->data($placement, 4, 'body', '\\_____{Inner}', ['KEY-nested'], 'inner hint', parent: $collection);
        $second = $this->data($placement, self::GAP_BASE + 40, 'gap', '_____', ['KEY-second']);
        $first = $this->data($placement, self::GAP_BASE + 21, 'gap', '_____', ['KEY-z', ' KEY-a ', 'KEY-z']);
        $this->assertSame($nodeid, reader::resolve_node_id($this->cmid, 'Узел-A'));
        $this->assertNull(reader::resolve_node_id($this->cmid, 'узел-a'));

        $page = reader::read_page($this->cmid, 'page-1');
        $this->assertSame($revision->contentid, $page['contentid']);
        $node = $page['nodes'][0]['nodes'][0];
        $this->assertTrue($node['checkable']);
        $this->assertSame($nodeid, $node['nodeid']);
        $this->assertSame(['body', 'hint', 'body'], array_column($node['data'], 'datarole'));
        $this->assertSame([0, 1, 3], array_column($node['data'], 'sortindex'));
        $this->assertSame($visible, $node['data'][0]['value']);
        $this->assertSame('first hint', $node['data'][0]['hint']);
        $this->assertSame('second hint', $node['data'][1]['value']);
        $this->assertSame('', $node['data'][1]['hint']);
        $this->assertSame('collection hint', $node['data'][2]['hint']);
        $this->assert_record([
            'sortindex' => 4, 'datatype' => 'text', 'datarole' => 'body', 'hint' => 'inner hint', 'value' => '\\_____{Inner}',
        ], $node['data'][2]['value'][0]);
        $this->assertCount(2, $node['gaps']);
        foreach ([[$first, 1, 18], [$second, 2, 36]] as $i => [$dataid, $inputindex, $byteoffset]) {
            $this->assert_record(compact('dataid', 'inputindex', 'byteoffset'), $node['gaps'][$i]);
            $this->assertSame('_____', substr($visible, $byteoffset, 5));
        }
        $json = json_encode($page, JSON_THROW_ON_ERROR);
        foreach (['KEY-', 'multifillpart', 'multifill-v1', '"answers"'] as $private) {
            $this->assertStringNotContainsString($private, $json);
        }

        $keys = reader::read_answer_keys($this->cmid, $nodeid);
        $this->assertCount(7, $keys);
        foreach ([
            [0, null, 'text', 'body', $stored, ['KEY-old-first']],
            [1, null, 'text', 'body', '', ['KEY-slot', '']],
            [2, null, 'text', 'body', '', []],
            [3, null, 'collection', 'body', null, ['KEY-collection']],
            [4, $collection, 'text', 'body', '\\_____{Inner}', ['KEY-nested']],
            [self::GAP_BASE + 21, null, 'text', 'gap', '_____', ['KEY-z', ' KEY-a ', 'KEY-z']],
            [self::GAP_BASE + 40, null, 'text', 'gap', '_____', ['KEY-second']],
        ] as $i => [$sortindex, $parentid, $datatype, $datarole, $textvalue, $answers]) {
            $expected = compact('sortindex', 'parentid', 'datatype', 'datarole', 'textvalue', 'answers');
            if ($i >= 5) {
                $expected += ['dataid' => [$first, $second][$i - 5], 'inputindex' => $i - 4];
            }
            $this->assert_record($expected, $keys[$i]);
        }
    }

    /** Видимая серия из десяти подчёркиваний содержит проверяемое поле и соседний литерал. */
    public function test_gap_adjacent_to_escaped_literal_keeps_its_identity(): void {
        $revision = $this->revision();
        $this->publish($revision);
        $nodeid = $this->node('adjacent-literal');
        $placement = $this->place($revision, $nodeid);
        $this->data($placement, 0, 'body', '_____\\_____ _____');
        $first = $this->data($placement, self::GAP_BASE, 'gap', '_____', ['left']);
        $second = $this->data($placement, self::GAP_BASE + 12, 'gap', '_____', ['right']);
        $node = reader::read_page($this->cmid)['nodes'][0];
        $this->assertSame('__________ _____', $node['data'][0]['value']);
        $this->assertSame([$first, $second], array_column($node['gaps'], 'dataid'));
        $this->assertSame([0, 11], array_column($node['gaps'], 'byteoffset'));
    }

    /** Смешанный режим и обычные отдельные body сохраняют исходные подсказки, роли и ключи. */
    public function test_unchecked_projection_and_other_node_types(): void {
        $revision = $this->revision();
        $this->publish($revision);
        $plainid = $this->node('plain');
        $plain = $this->place($revision, $plainid, checked: false);
        $this->data($plain, 0, 'body', '\\{Plain\\}', ['plain-key'], 'plain hint');
        $this->data($plain, 1, 'body', '\\_____');
        $mixedid = $this->node('mixed');
        $mixed = $this->place($revision, $mixedid, 1, checked: false);
        $this->data($mixed, 0, 'body', "\\_____ _____\n+ _____", ['mixed-key']);
        $this->data($mixed, 1, 'multifillpart', '', ['slot-key'], 'mixed hint');
        $otherid = $this->node('question');
        $other = $this->place($revision, $otherid, 2, 'question');
        $this->data($other, 0, 'body', '\\_____ {Text}', ['question-key']);

        [$plainnode, $mixednode, $questionnode] = reader::read_page($this->cmid)['nodes'];
        foreach ([$plainnode, $mixednode, $questionnode] as $node) {
            $this->assertArrayNotHasKey('gaps', $node);
        }
        $this->assertFalse($plainnode['checkable']);
        $this->assertFalse($mixednode['checkable']);
        $this->assertSame(['{Plain}', '_____'], array_column($plainnode['data'], 'value'));
        $this->assertSame('plain hint', $plainnode['data'][0]['hint']);
        $this->assertSame(["_____ _____\n+ _____", 'mixed hint'], array_column($mixednode['data'], 'value'));
        $this->assertSame(['body', 'hint'], array_column($mixednode['data'], 'datarole'));
        $this->assertTrue($questionnode['checkable']);
        $this->assertSame('\\_____ {Text}', $questionnode['data'][0]['value']);
        $keys = reader::read_answer_keys($this->cmid, $mixedid);
        $this->assertSame(['body', 'body'], array_column($keys, 'datarole'));
        $this->assertSame([['mixed-key'], ['slot-key']], array_column($keys, 'answers'));
        $this->assertSame([['plain-key'], []], array_column(reader::read_answer_keys($this->cmid, $plainid), 'answers'));
        $this->assert_record([
            'sortindex' => 0, 'parentid' => null, 'datatype' => 'text', 'datarole' => 'body',
            'textvalue' => '\\_____ {Text}', 'answers' => ['question-key'],
        ], reader::read_answer_keys($this->cmid, $otherid)[0]);
    }

    /** Состояния квитанции, включая действующую метку multifill. */
    public static function legacy_receipts(): array {
        return [
            'matching multifill receipt' => [['cursorstate' => 'multifill-v1']],
            '0.1.0' => [['cursorstate' => null]],
            'old copy cursor' => [['cursorstate' => 'copy']],
            'case-sensitive marker' => [['cursorstate' => 'MULTIFILL-v1']],
            'later piece' => [['sortindex' => 2]],
            'different phase' => [['phase' => 'lessonemit']],
            'unfinished copy' => [['status' => 'running']],
            'missing piece' => [['missing' => true]],
            'foreign plan lesson' => [['foreignlesson' => true]],
        ];
    }

    /** Сохранённый формат legacy определяет выдачу при любом состоянии квитанции. */
    #[DataProvider('legacy_receipts')]
    public function test_legacy_format_is_independent_of_receipt(array $change): void {
        global $DB;
        $legacy = $this->revision(renderformat: 'legacy');
        $this->revision(2);
        if (isset($change['missing'])) {
            $DB->delete_records('smoothlingua_imp_piece', ['id' => $legacy->pieceid]);
        } else if (isset($change['foreignlesson'])) {
            $DB->set_field('smoothlingua_imp_lesson', 'lessonid', $this->lesson('foreign'), ['id' => $legacy->planid]);
        } else {
            $DB->update_record('smoothlingua_imp_piece', ['id' => $legacy->pieceid] + $change);
        }
        $this->publish($legacy);
        $nodeid = $this->node('old');
        $placement = $this->place($legacy, $nodeid, checked: null);
        $literal = '\\_____ \\{L\\} _____{LEGACY}';
        $this->data($placement, 0, 'body', $literal, ['retained-key'], 'legacy hint');
        $page = reader::read_page($this->cmid);
        $this->assertSame($legacy->contentid, $page['contentid']);
        $node = $page['nodes'][0];
        $this->assertNull($node['checkable']);
        $this->assertArrayNotHasKey('gaps', $node);
        $this->assertSame($literal, $node['data'][0]['value']);
        $this->assertSame('legacy hint', $node['data'][0]['hint']);
        $this->assert_record([
            'sortindex' => 0, 'parentid' => null, 'datatype' => 'text', 'datarole' => 'body',
            'textvalue' => $literal, 'answers' => ['retained-key'],
        ], reader::read_answer_keys($this->cmid, $nodeid)[0]);
    }

    /** После удаления журнала публичные координаты и серверные эталоны сохраняются. */
    public function test_multifill_survives_removal_of_import_log(): void {
        global $DB;
        $revision = $this->revision();
        $this->publish($revision);
        $nodeid = $this->node('retained');
        $placement = $this->place($revision, $nodeid);
        $this->data($placement, 0, 'body', 'Я _____');
        $gapid = $this->data($placement, self::GAP_BASE + 3, 'gap', '_____', ['first', 'second', 'first']);
        $page = reader::read_page($this->cmid);
        $keys = reader::read_answer_keys($this->cmid, $nodeid);
        $this->assertSame([$gapid], array_column($page['nodes'][0]['gaps'], 'dataid'));
        $this->assertSame([3], array_column($page['nodes'][0]['gaps'], 'byteoffset'));
        $this->assertSame(1, $keys[1]['inputindex']);
        $this->assertSame(['first', 'second', 'first'], $keys[1]['answers']);

        $DB->set_field('smoothlingua_content', 'importlessonid', null, ['id' => $revision->contentid]);
        $DB->delete_records('smoothlingua_imp_piece', ['importid' => $revision->importid]);
        $DB->delete_records('smoothlingua_imp_lesson', ['id' => $revision->planid]);
        $DB->delete_records('smoothlingua_imp_scope', ['importid' => $revision->importid]);
        $DB->delete_records('smoothlingua_import', ['id' => $revision->importid]);

        $this->assertSame('1.0', reader::read_lesson($this->cmid)['formatversion']);
        $this->assertSame($page, reader::read_page($this->cmid));
        $this->assertSame($keys, reader::read_answer_keys($this->cmid, $nodeid));
    }

    /** Неизвестный формат опубликованной ревизии закрывает выдачу страницы и эталонов. */
    public function test_unknown_renderformat_is_rejected(): void {
        $revision = $this->revision(renderformat: 'MULTIFILL');
        $this->publish($revision);
        $nodeid = $this->node('unknown-format');
        $placement = $this->place($revision, $nodeid);
        $this->data($placement, 0, 'body', '_____');
        $this->data($placement, self::GAP_BASE, 'gap', '_____', ['private-key']);
        foreach ([
            fn() => reader::read_page($this->cmid),
            fn() => reader::read_answer_keys($this->cmid, $nodeid),
        ] as $read) {
            try {
                $read();
                $this->fail('Unknown render format was accepted.');
            } catch (moodle_exception $exception) {
                $this->assertSame('invalidcontentlink', $exception->errorcode);
                $this->assertStringNotContainsString('private-key', $exception->getMessage());
            }
        }
    }

    /** Соседние данные, даже между sortindex полей, не меняют номера, данные или связи пропусков. */
    public function test_interleaved_media_keeps_its_own_role_and_keys(): void {
        global $DB;
        $revision = $this->revision();
        $this->publish($revision);
        $nodeid = $this->node('with-media');
        $placement = $this->place($revision, $nodeid);
        $this->data($placement, 0, 'body', '_____ / _____');
        $first = $this->data($placement, self::GAP_BASE, 'gap', '_____', ['west']);
        $media = $this->data($placement, self::GAP_BASE + 6, 'body', null, ['media-key'], 'media hint', 'media');
        $asset = (int) $DB->insert_record('smoothlingua_asset', [
            'dataid' => $media, 'sourcefilename' => 'sample.txt', 'filename' => 'asset.txt',
            'mimetype' => 'text/plain', 'filesize' => 6, 'contenthash' => sha1('sample'),
        ]);
        $second = $this->data($placement, self::GAP_BASE + 8, 'gap', '_____', ['east']);
        $node = reader::read_page($this->cmid)['nodes'][0];
        $this->assertSame([$first, $second], array_column($node['gaps'], 'dataid'));
        $this->assertSame([1, 2], array_column($node['gaps'], 'inputindex'));
        $this->assertSame([0, 8], array_column($node['gaps'], 'byteoffset'));
        $this->assertSame(['text', 'media'], array_column($node['data'], 'datatype'));
        $record = $node['data'][1];
        $this->assertSame('body', $record['datarole']);
        $this->assertSame('media hint', $record['hint']);
        $this->assertSame($asset, $record['value']['assetid']);
        $this->assertSame('sample.txt', $record['value']['sourcefilename']);
        $this->assertSame('text/plain', $record['value']['mimetype']);
        $this->assertSame(6, $record['value']['filesize']);
        $this->assertInstanceOf(\moodle_url::class, $record['value']['url']);
        $keys = reader::read_answer_keys($this->cmid, $nodeid);
        $this->assertSame(['body', 'gap', 'body', 'gap'], array_column($keys, 'datarole'));
        $this->assertSame([1, 2], array_column($keys, 'inputindex'));
        $this->assertSame([$first, $second], array_column($keys, 'dataid'));
        $this->assertSame([[], ['west'], ['media-key'], ['east']], array_column($keys, 'answers'));
    }

    /** Записывает сданный ввод с собственными результатами и независимыми отметками попытки. */
    private function submitted(int $nodeid, int $userid, string $input): int {
        global $DB;
        $attempt = $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $userid, 'attemptno' => 1, 'iscomplete' => 1, 'ispeerreviewed' => 0,
            'isteacherreviewed' => 1, 'timesubmitted' => 100, 'timecreated' => 90, 'timemodified' => 100,
        ]);
        $response = (int) $DB->insert_record('smoothlingua_response', [
            'attemptid' => $attempt, 'nodeid' => $nodeid, 'inputkind' => 'multifill', 'correctunits' => 1,
            'totalunits' => 2, 'timechecked' => 100, 'timecreated' => 90, 'timemodified' => 100,
        ]);
        $DB->insert_record('smoothlingua_responsevalue', [
            'responseid' => $response, 'sortindex' => 0, 'inputindex' => 1, 'textvalue' => 'miss', 'iscorrect' => 0,
        ]);
        $DB->insert_record('smoothlingua_responsevalue', [
            'responseid' => $response, 'sortindex' => 1, 'inputindex' => 2, 'textvalue' => $input, 'iscorrect' => 1,
        ]);
        return $response;
    }

    /** Перенос/удаление нод меняет текущие ключи, история сохраняет прежнюю нумерацию и оценку. */
    public function test_current_revision_and_historical_user_input(): void {
        $old = $this->revision();
        $nodeid = $this->node('field');
        $removed = $this->node('removed');
        $oldplacement = $this->place($old, $nodeid);
        $this->data($oldplacement, 0, 'body', '_____ + _____');
        $this->data($oldplacement, self::GAP_BASE, 'gap', '_____', ['old-first']);
        $oldgap = $this->data($oldplacement, self::GAP_BASE + 8, 'gap', '_____', ['old-second']);
        $oldremoved = $this->place($old, $removed, 1);
        $this->data($oldremoved, 0, 'body', '_____ + _____');
        $this->data($oldremoved, self::GAP_BASE, 'gap', '_____', ['gone-first']);
        $this->data($oldremoved, self::GAP_BASE + 8, 'gap', '_____', ['gone-second']);
        $this->publish($old);
        $response = $this->submitted($nodeid, (int) $this->student->id, 'old-second');
        $gone = $this->submitted($removed, (int) $this->student->id, 'gone-second');
        $other = $this->getDataGenerator()->create_user();
        $this->submitted($nodeid, (int) $other->id, 'other student');
        $prior = reader::read_latest_response($this->cmid, $nodeid);
        $this->assertSame($response, $prior['responseid']);
        $this->assertSame([1, 2], array_column($prior['values'], 'inputindex'));
        $this->assertSame(['miss', 'old-second'], array_column($prior['values'], 'textvalue'));
        $this->assertSame([false, true], array_column($prior['values'], 'iscorrect'));
        $this->assertSame([1, 2, 100], [$prior['correctunits'], $prior['totalunits'], $prior['timechecked']]);
        $this->assertSame([true, false, true], [$prior['iscomplete'], $prior['ispeerreviewed'], $prior['isteacherreviewed']]);

        $next = $this->revision(2);
        $newid = $this->node('new');
        $this->place($next, $newid, type: 'heading', checked: null);
        $newplacement = $this->place($next, $nodeid, 1);
        $this->data($newplacement, 0, 'body', '_____');
        $newgap = $this->data($newplacement, self::GAP_BASE, 'gap', '_____', ['new-second', 'new-first']);
        $this->assertNull(reader::resolve_node_id($this->cmid, 'new'));
        $this->assertSame([], reader::read_answer_keys($this->cmid, $newid));
        $this->assertSame($oldgap, reader::read_answer_keys($this->cmid, $nodeid)[2]['dataid']);
        $this->publish($next);
        $page = reader::read_page($this->cmid);
        $this->assertSame('page-2', $page['sourceid']);
        $this->assertSame([$newid, $nodeid], array_column($page['nodes'], 'nodeid'));
        $this->assertSame($nodeid, reader::resolve_node_id($this->cmid, 'field'));
        $keys = reader::read_answer_keys($this->cmid, $nodeid);
        $this->assertSame([$newgap], array_column($keys, 'dataid'));
        $this->assertSame([1], array_column($keys, 'inputindex'));
        $this->assertSame([[], ['new-second', 'new-first']], array_column($keys, 'answers'));
        $this->assertSame($prior, reader::read_latest_response($this->cmid, $nodeid));
        $this->assertSame($removed, reader::resolve_node_id($this->cmid, 'removed'));
        $this->assertSame([], reader::read_answer_keys($this->cmid, $removed));
        $this->assertSame($gone, reader::read_latest_response($this->cmid, $removed)['responseid']);
        $this->assertSame($newid, reader::resolve_node_id($this->cmid, 'new'));
        $this->assertNull(reader::read_latest_response($this->cmid, $newid));
    }

    /** Точный ID из другого урока не открывает его размещение, текущие ответы или историю. */
    public function test_foreign_lesson_node_is_isolated(): void {
        global $DB;
        $current = $this->revision();
        $this->publish($current);
        $nodeid = $this->node('same');
        $this->place($current, $nodeid);
        $otherlesson = $this->lesson('other');
        $other = $this->revision(1, lessonid: $otherlesson);
        $otherid = $this->node('same', $otherlesson);
        $placement = $this->place($other, $otherid);
        $this->data($placement, 0, 'body', '_____');
        $this->data($placement, self::GAP_BASE, 'gap', '_____', ['private']);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $other->contentid, ['id' => $otherlesson]);
        $this->submitted($otherid, (int) $this->student->id, 'private response');
        $this->assertSame($nodeid, reader::resolve_node_id($this->cmid, 'same'));
        $this->assertSame([], reader::read_answer_keys($this->cmid, $otherid));
        $this->assertNull(reader::read_latest_response($this->cmid, $otherid));
    }

    /** Сформированное дерево скрыто вплоть до установки указателя публикации. */
    public function test_no_current_pointer(): void {
        $revision = $this->revision();
        $nodeid = $this->node('reserved');
        $this->place($revision, $nodeid);
        try {
            reader::read_answer_keys($this->cmid, $nodeid);
            $this->fail('Keys returned before publication.');
        } catch (moodle_exception $exception) {
            $this->assertSame('lessonunpublished', $exception->errorcode);
        }
    }

    /** Координата из испорченной публикации не превращается в отображаемое поле или раскрытие эталона. */
    public function test_invalid_stored_coordinate_is_rejected(): void {
        $revision = $this->revision();
        $this->publish($revision);
        $placement = $this->place($revision, $this->node('bad-coordinate'));
        $this->data($placement, 0, 'body', 'x _____');
        $this->data($placement, self::GAP_BASE + 1, 'gap', '_____', ['secret-answer']);
        try {
            reader::read_page($this->cmid);
            $this->fail('Invalid gap coordinate was accepted.');
        } catch (moodle_exception $exception) {
            $this->assertSame('invalidcontentlink', $exception->errorcode);
            $this->assertStringNotContainsString('secret-answer', $exception->getMessage());
        }
    }

    /** Варианты отказа Moodle до чтения учебного дерева и серверных ключей. */
    public static function denied_access(): array {
        return [['anonymous'], ['unenrolled'], ['capability']];
    }

    /** На каждом публичном входе действуют логин, доступ к курсу и право просмотра в контексте CM. */
    #[DataProvider('denied_access')]
    public function test_denied_reader_access(string $restriction): void {
        global $DB;
        $revision = $this->revision();
        $this->publish($revision);
        $nodeid = $this->node('secret');
        $placement = $this->place($revision, $nodeid);
        $this->data($placement, 0, 'body', '_____');
        $this->data($placement, self::GAP_BASE, 'gap', '_____', ['protected-key']);
        if ($restriction === 'capability') {
            $role = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
            assign_capability('mod/smoothlingua:view', CAP_PROHIBIT, $role, \context_module::instance($this->cmid)->id);
            $this->setUser($this->student);
        } else if ($restriction === 'unenrolled') {
            $this->setUser($this->getDataGenerator()->create_user());
        } else {
            $this->setUser(null);
        }
        foreach ([
            fn() => reader::read_page($this->cmid),
            fn() => reader::resolve_node_id($this->cmid, 'secret'),
            fn() => reader::read_answer_keys($this->cmid, $nodeid),
            fn() => reader::read_latest_response($this->cmid, $nodeid),
        ] as $read) {
            try {
                $read();
                $this->fail('Protected reader returned data.');
            } catch (require_login_exception | required_capability_exception $exception) {
                $this->assertStringNotContainsString('protected-key', $exception->getMessage());
            }
        }
    }
}
