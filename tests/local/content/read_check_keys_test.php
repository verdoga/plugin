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

namespace mod_smoothlingua\local\content;

use advanced_testcase;
use cm_info;
use moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Проверяет опубликованную границу между учебным содержимым и серверными эталонами.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(reader::class)]
final class read_check_keys_test extends advanced_testcase {
    /** @var int Курс с опубликованными уроками. */
    private int $courseid;

    /** @var int Постоянный ID основного урока. */
    private int $lessonid;

    /** @var cm_info Элемент курса, доступный текущему учащемуся. */
    private cm_info $cm;

    /** Создаёт реальный контекст для публичных точек чтения. */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->courseid = (int) $course->id;
        $this->lessonid = $this->lesson('primary');
        $instance = $DB->insert_record('smoothlingua', [
            'course' => $this->courseid, 'lessonid' => $this->lessonid, 'name' => 'Reader',
            'intro' => '', 'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $this->courseid, 'instance' => $instance,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($this->courseid, $cmid, 0);
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $this->courseid, 'student');
        $this->setUser($student);
        $this->cm = get_fast_modinfo($course)->get_cm($cmid);
    }

    /** Записывает постоянную идентичность урока. */
    private function lesson(string $sourceid): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
    }

    /**
     * Записывает подготовленное дерево с одной страницей и переключает указатель урока.
     *
     * @return array{int,int} Идентификаторы ревизии и страницы.
     */
    private function revision(int $lessonid, int $version, string $format = 'multifill'): array {
        global $DB;
        $contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $lessonid, 'version' => $version, 'formatversion' => '1.0',
            'renderformat' => $format, 'title' => 'Reader', 'linecount' => 1,
            'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ]);
        $pageid = (int) $DB->insert_record('smoothlingua_page', [
            'contentid' => $contentid, 'sourceid' => 'Page', 'sourcekey' => hash('sha256', 'Page'), 'sortindex' => 0,
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $lessonid]);
        return [$contentid, $pageid];
    }

    /** Возвращает постоянную запись точного исходного Node.id. */
    private function node(int $lessonid, string $sourceid): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_node', [
            'lessonid' => $lessonid, 'sourceid' => $sourceid, 'sourcekey' => hash('sha256', $sourceid),
        ]);
    }

    /** Размещает стабильную ноду в заданной ревизии. */
    private function placement(
        int $contentid,
        int $pageid,
        int $nodeid,
        int $sortindex,
        string $type = 'multifill',
        bool $checkable = true,
    ): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_nodecontent', [
            'nodeid' => $nodeid, 'contentid' => $contentid, 'pageid' => $pageid,
            'nodetype' => $type, 'sortindex' => $sortindex, 'checkable' => $checkable,
        ]);
    }

    /**
     * Записывает строку данных и помещает альтернативы в БД в порядке, обратном их sortindex.
     *
     * @param int $placementid Размещение строки.
     * @param int $sortindex Авторская позиция.
     * @param string $role Сохранённая роль.
     * @param string|null $value Сохранённое значение.
     * @param list<string> $answers Альтернативы в авторском порядке.
     * @param int|null $parentid Родительская коллекция.
     * @param string $type Тип данных.
     * @return int Идентификатор строки данных.
     */
    private function datum(
        int $placementid,
        int $sortindex,
        string $role,
        ?string $value,
        array $answers = [],
        ?int $parentid = null,
        string $type = 'text',
    ): int {
        global $DB;
        $id = (int) $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $placementid, 'sortindex' => $sortindex, 'parentid' => $parentid,
            'datatype' => $type, 'datarole' => $role, 'textvalue' => text_storage::encode($value), 'hint' => '',
        ]);
        foreach (array_reverse($answers, true) as $index => $answer) {
            $DB->insert_record('smoothlingua_answerkey', [
                'dataid' => $id, 'sortindex' => $index, 'answertext' => text_storage::encode($answer),
            ]);
        }
        return $id;
    }

    /** Связи коллекции и варианты относятся к конкретным строкам, включая одинаковые подписи. */
    public function test_collection_keys_keep_data_identity_and_author_order(): void {
        [$content, $page] = $this->revision($this->lessonid, 1);
        $placement = $this->placement($content, $page, $this->node($this->lessonid, 'Choice'), 0, 'singleChoice');
        $collection = $this->datum($placement, 3, 'options', null, type: 'collection');
        $last = $this->datum($placement, 11, 'option', '0', parentid: $collection);
        $first = $this->datum($placement, 7, 'option', '0', ["B\0", 'A', "B\0"], $collection);

        $pin = reader::read_display_publication($this->cm);
        $data = reader::read_check_keys($pin, [$placement])[$placement];

        self::assertSame([$collection, $first, $last], array_column($data, 'id'));
        self::assertSame([null, $collection, $collection], array_column($data, 'parentid'));
        self::assertSame([3, 7, 11], array_column($data, 'sortindex'));
        self::assertSame(['collection', 'text', 'text'], array_column($data, 'datatype'));
        self::assertSame(['options', 'option', 'option'], array_column($data, 'datarole'));
        self::assertSame([null, '0', '0'], array_column($data, 'textvalue'));
        self::assertSame([[], ["B\0", 'A', "B\0"], []], array_column($data, 'answers'));
        self::assertSame([], array_column($data, 'inputindex'));
    }

    /** Только gap получает inputindex; открытая проекция сохраняет позиции и скрывает эталоны. */
    public function test_multifill_preserves_public_and_server_projections(): void {
        [$content, $page] = $this->revision($this->lessonid, 1);
        $node = $this->node($this->lessonid, 'Поле');
        $placement = $this->placement($content, $page, $node, 0);
        $base = multifill_markup::GAP_SORT_BASE;
        $body = $this->datum($placement, 0, 'body', 'Я _____ _____', ['private-body']);
        $second = $this->datum($placement, $base + 9, 'gap', '_____', ['private-second']);
        $first = $this->datum($placement, $base + 3, 'gap', '_____', ['private-Z', 'private-A']);

        $pin = reader::read_display_publication($this->cm);
        $keys = reader::read_check_keys($pin, [$placement])[$placement];
        self::assertSame([$body, $first, $second], array_column($keys, 'id'));
        self::assertSame([1, 2], array_column($keys, 'inputindex'));
        self::assertSame([['private-body'], ['private-Z', 'private-A'], ['private-second']], array_column($keys, 'answers'));

        $compatible = reader::read_answer_keys((int) $this->cm->id, $node);
        self::assertSame([], array_column($compatible, 'id'));
        self::assertSame([$first, $second], array_column($compatible, 'dataid'));
        self::assertSame([1, 2], array_column($compatible, 'inputindex'));
        self::assertSame(array_column($keys, 'answers'), array_column($compatible, 'answers'));

        $page = reader::read_page((int) $this->cm->id)['nodes'][0];
        $display = reader::read_display_data($pin, [$placement], $pin['contextid'])[$placement];
        self::assertSame([$first, $second], array_column($page['gaps'], 'dataid'));
        self::assertSame([1, 2], array_column($display['gaps'], 'inputindex'));
        self::assertSame([3, 9], array_column($display['gaps'], 'byteoffset'));
        self::assertSame([], array_column($display['gaps'], 'dataid'));
        self::assertStringNotContainsString('private-', json_encode([$pin, $page, $display], JSON_THROW_ON_ERROR));
    }

    /** Закреплённая ревизия переживает смену указателя и не читает чужие размещения. */
    public function test_pinned_keys_use_exact_lesson_placement_and_source(): void {
        [$oldcontent, $oldpage] = $this->revision($this->lessonid, 1);
        $node = $this->node($this->lessonid, 'Ё');
        $old = $this->placement($oldcontent, $oldpage, $node, 0, 'question');
        $this->datum($old, 0, 'body', '0', ['old']);
        $empty = $this->placement($oldcontent, $oldpage, $this->node($this->lessonid, 'empty'), 1, 'question');
        $free = $this->placement($oldcontent, $oldpage, $this->node($this->lessonid, 'free'), 2, 'question', false);
        $this->datum($free, 0, 'body', '0', ['private-free']);
        $pin = reader::read_display_publication($this->cm);

        [$newcontent, $newpage] = $this->revision($this->lessonid, 2);
        $new = $this->placement($newcontent, $newpage, $node, 0, 'question');
        $this->datum($new, 0, 'body', '0', ['new']);
        $newpin = reader::read_display_publication($this->cm);
        $otherlesson = $this->lesson('foreign');
        [$othercontent, $otherpage] = $this->revision($otherlesson, 1);
        $foreign = $this->placement($othercontent, $otherpage, $this->node($otherlesson, 'Ё'), 0, 'question');
        $this->datum($foreign, 0, 'body', '0', ['foreign']);

        self::assertFalse(reader::is_display_publication_current($this->cm, $oldcontent));
        self::assertSame($node, reader::resolve_node_id((int) $this->cm->id, 'Ё'));
        self::assertNull(reader::resolve_node_id((int) $this->cm->id, 'ё'));
        $oldkeys = reader::read_check_keys($pin, [$empty, $new, $foreign, $old, $free, PHP_INT_MAX]);
        self::assertEqualsCanonicalizing([$old, $empty], array_keys($oldkeys));
        self::assertSame([], $oldkeys[$empty]);
        self::assertSame([['old']], array_column($oldkeys[$old], 'answers'));
        $newkeys = reader::read_check_keys($newpin, [$old, $foreign, $new]);
        self::assertSame([$new], array_keys($newkeys));
        self::assertSame([['new']], array_column($newkeys[$new], 'answers'));
        self::assertSame([['new']], array_column(reader::read_answer_keys((int) $this->cm->id, $node), 'answers'));
    }

    /** Изменение родительской связи закрывает только повреждённое размещение. */
    public function test_changed_parent_binding_isolated_from_sibling_keys(): void {
        global $DB;
        [$content, $page] = $this->revision($this->lessonid, 1);
        $parent = $this->placement($content, $page, $this->node($this->lessonid, 'task'), 0, 'task', false);
        $child = $this->placement($content, $page, $this->node($this->lessonid, 'child'), 1, 'question');
        $sibling = $this->placement($content, $page, $this->node($this->lessonid, 'sibling'), 2, 'question');
        $DB->set_field('smoothlingua_nodecontent', 'parentid', $parent, ['id' => $child]);
        $DB->set_field('smoothlingua_nodecontent', 'parentid', $parent, ['id' => $sibling]);
        $this->datum($child, 0, 'body', '0', ['private-child']);
        $this->datum($sibling, 0, 'body', '0', ['sibling']);
        $pin = reader::read_display_publication($this->cm);
        $DB->set_field('smoothlingua_nodecontent', 'parentid', null, ['id' => $child]);

        $keys = reader::read_check_keys($pin, [$child, $sibling]);
        self::assertTrue(reader::is_display_publication_current($this->cm, $content));
        self::assertSame([], $keys[$child]);
        self::assertSame([['sibling']], array_column($keys[$sibling], 'answers'));
    }

    /** Повреждённая метка формата закрывает выдачу дерева, страницы и эталонов. */
    public function test_unsupported_publication_is_rejected_before_projection(): void {
        [$content, $page] = $this->revision($this->lessonid, 1, 'invalid-format');
        $node = $this->node($this->lessonid, 'Invalid format');
        $placement = $this->placement($content, $page, $node, 0);
        $this->datum($placement, 0, 'body', 'private-body _____');
        $this->datum($placement, multifill_markup::GAP_SORT_BASE + 13, 'gap', '_____', ['private-answer']);
        $cmid = (int) $this->cm->id;
        $reads = [
            fn() => reader::read_display_publication($this->cm),
            fn() => reader::read_page($cmid),
            fn() => reader::read_answer_keys($cmid, $node),
        ];
        foreach ($reads as $read) {
            $this->assert_publication_rejection($read, 'invalidcontentlink');
        }
    }

    /** Подмена ключа страницы закрывает выдачу при действующей метке формата. */
    public function test_mismatched_page_sourcekey_is_rejected(): void {
        global $DB;
        [$content, $page] = $this->revision($this->lessonid, 1);
        $node = $this->node($this->lessonid, 'Page key');
        $placement = $this->placement($content, $page, $node, 0, 'question');
        $this->datum($placement, 0, 'body', 'private-body', ['private-answer']);
        $DB->set_field('smoothlingua_page', 'sourcekey', hash('sha256', 'different'), ['id' => $page]);

        $this->assert_publication_rejection(fn() => reader::read_display_publication($this->cm), 'identitycollision');
        $this->assert_publication_rejection(fn() => reader::read_page((int) $this->cm->id), 'identitycollision');
    }

    /** Сверяет безопасную причину отказа независимо от точки входа. */
    private function assert_publication_rejection(callable $read, string $reason): void {
        try {
            $read();
            self::fail('Читатель принял повреждённую публикацию.');
        } catch (moodle_exception $exception) {
            self::assertSame('mod_smoothlingua', $exception->module);
            self::assertSame($reason, $exception->errorcode);
            self::assertStringNotContainsString('private-', $exception->getMessage());
        }
    }
}
