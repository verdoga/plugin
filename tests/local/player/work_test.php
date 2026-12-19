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

namespace mod_smoothlingua\local\player;

use mod_smoothlingua\fixture_data;
use cm_info;
use context_module;
use mod_smoothlingua\local\review\confirmation;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\intake;
use mod_smoothlingua\local\review\provider;
use mod_smoothlingua\local\review\result;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\text_storage;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/../../fixture_data.php');

/**
 * Проверки чтения целой сдачи и адресного подтверждения для авторского ключа.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(work::class)]
final class work_test extends \advanced_testcase {
    /** @var cm_info Элемент курса, доступный учащемуся. */
    private cm_info $cm;
    /** @var int Прикреплённый урок. */
    private int $lessonid;
    /** @var int Фактический учащийся в Moodle. */
    private int $userid;

    /** Создаёт модуль с опубликованным уроком и записанным учащимся. */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        require_once($CFG->dirroot . '/course/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $courseid = (int) $generator->create_course()->id;
        $student = $generator->create_user();
        $this->userid = (int) $student->id;
        $generator->enrol_user($student->id, $courseid, 'student');
        $this->lessonid = $this->lesson($courseid, 'work');
        $contentid = $DB->insert_record('smoothlingua_content', [
            'lessonid' => $this->lessonid, 'version' => 1, 'formatversion' => '1.0', 'title' => 'Fixture',
            'linecount' => 1, 'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $this->lessonid]);
        $instance = $DB->insert_record('smoothlingua', [
            'course' => $courseid, 'lessonid' => $this->lessonid, 'name' => 'Work fixture',
            'timecreated' => 1, 'timemodified' => 1,
        ]);
        $cmid = add_course_module((object) [
            'course' => $courseid, 'instance' => $instance,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($courseid, $cmid, 0);
        $this->setUser($student);
        $this->cm = get_fast_modinfo($courseid)->get_cm($cmid);
    }

    /** Записывает постоянный идентификатор урока в заданном курсе. */
    private function lesson(int $courseid, string $sourceid): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
    }

    /** Записывает идентичность узла независимо от текущего владельца. */
    private function node(string $sourceid, ?int $lessonid = null): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_node', [
            'lessonid' => $lessonid ?? $this->lessonid, 'sourceid' => $sourceid, 'sourcekey' => hash('sha256', $sourceid),
        ]);
    }

    /** Записывает попытку с независимыми датой сдачи, номером и флагами. */
    private function attempt(int $owner, ?int $submitted, int $number = 1, array $fields = []): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_attempt', $fields + [
            'nodeid' => $owner, 'userid' => $this->userid, 'timesubmitted' => $submitted,
            'attemptno' => $number, 'timecreated' => 0, 'timemodified' => $number + 100,
        ]);
    }

    /** Сохраняет ответ даже при отсутствии значений и счётчиков. */
    private function response(
        int $attempt,
        int $node,
        string $kind,
        ?int $correct = null,
        ?int $total = null,
        ?int $checked = null,
    ): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_response', [
            'attemptid' => $attempt, 'nodeid' => $node, 'inputkind' => $kind, 'correctunits' => $correct,
            'totalunits' => $total, 'timechecked' => $checked, 'timecreated' => 1, 'timemodified' => 1,
        ]);
    }

    /** Пишет строки ввода с обычным кодированием XMLDB и возвращает ожидаемые декодированные поля. */
    private function value(int $response, int $sort, int $input, array $fields = []): array {
        global $DB;
        $value = [
            'sortindex' => $sort, 'inputindex' => $input, 'choiceindex' => null, 'placeindex' => null,
            'textvalue' => null, 'itemlabel' => null, 'choicelabel' => null, 'iscorrect' => null,
        ];
        $value = array_replace($value, $fields);
        $stored = $value;
        foreach (['textvalue', 'itemlabel', 'choicelabel'] as $name) {
            $stored[$name] = text_storage::encode($value[$name]);
        }
        $DB->insert_record('smoothlingua_responsevalue', ['responseid' => $response] + $stored);
        return $value;
    }

    /** Возвращает данные текущего допущенного размещения, как их передаёт снимок. */
    private function widget(int $owner, string $kind = 'question', ?bool $checkable = true, ?int $step = null): array {
        return ['ownerid' => $owner, 'stepid' => $step, 'nodetype' => $kind, 'checkable' => $checkable];
    }

    /** Сохраняет строки до/после выдачи, включая даты, флаги и введённые значения. */
    private function learning_rows(): array {
        global $DB;
        $snapshot = [];
        foreach (['attempt', 'response', 'responsevalue', 'coursecfg', 'speaking'] as $table) {
            $snapshot[$table] = array_map('get_object_vars', $DB->get_records('smoothlingua_' . $table, [], 'id'));
        }
        return $snapshot;
    }

    /** Изолирует штатную трассу DML одного вызова; фиктивные данные остаются внутри теста. */
    private function trace_proof(array $owners, array $pairs): array {
        global $DB;
        $debug = $DB->get_debug();
        ob_start();
        try {
            $DB->set_debug(true);
            $proof = work::answer_proofs($this->cm, $this->lessonid, $this->userid, $owners, $pairs);
            $trace = strtolower((string) ob_get_contents());
        } finally {
            $DB->set_debug($debug);
            ob_end_clean();
        }
        return [$proof, $trace];
    }

    /** Сверяет именованные поля без требования к порядку полей DTO. */
    private function assert_fields(array $expected, array $row): void {
        foreach ($expected as $name => $value) {
            self::assertArrayHasKey($name, $row);
            self::assertSame($value, $row[$name], $name);
        }
    }

    /** Последняя попытка сохраняет пустоту; факт строки ответа не зависит от её типа и значений. */
    public function test_latest_whole_attempt_and_exact_response_pairs(): void {
        $left = $this->node('left');
        $right = $this->node('right');
        $stale = $this->node('formerly-filled');
        $first = $this->node('older-input-kind');
        $second = $this->node('row-without-values');
        $crossed = $this->node('wrong-owner');
        $draftonly = $this->node('draft-only');
        $unrequested = $this->node('unrequested');
        $this->attempt($unrequested, 499);
        $old = $this->attempt($left, 80, 90, ['iscomplete' => 1]);
        $this->value($this->response($old, $stale, 'question', 1, 1), 0, 1, ['textvalue' => 'superseded']);
        $empty = $this->attempt($left, 80, 1);
        $this->response($this->attempt($left, 40, 99), $stale, 'question');
        $this->response($this->attempt($left, null, 100), $stale, 'question');
        $this->response($this->attempt($draftonly, null), $stale, 'question');
        $foreign = (int) $this->getDataGenerator()->create_user()->id;
        $this->response($this->attempt($left, 500, 101, ['userid' => $foreign]), $stale, 'question');
        $epoch = $this->attempt($right, 0, 7, ['iscomplete' => 1]);
        $this->response($epoch, $first, 'ordering', 0);
        $this->response($epoch, $second, 'question');
        $this->response($epoch, $crossed, 'question');
        $this->response($epoch, $unrequested, 'question');

        $owners = [$right, $draftonly, $left, $right];
        $pairs = [$second => $right, $crossed => $left, $first => $right, $stale => $left];
        $before = $this->learning_rows();
        [$proof, $trace] = $this->trace_proof($owners, $pairs);
        $expected = [$first => $epoch, $second => $epoch];
        self::assertSame([$left => $empty, $right => $epoch], $proof['accepted']);
        self::assertSame($expected, $proof['responseattempts']);
        self::assertStringContainsString('smoothlingua_attempt', $trace);
        self::assertStringContainsString('smoothlingua_response', $trace);
        self::assertDoesNotMatchRegularExpression(
            '/responsevalue|coursecfg|answerkey|nodecontent|inputkind|correctunits|totalunits|timechecked|'
                . 'iscomplete|ispeerreviewed|isteacherreviewed|currentcontentid|select\s+(?:\w+\.)?\*/',
            $trace,
        );
        self::assertSame($before, $this->learning_rows());

        $nodes = array_map(fn(int $owner): array => $this->widget($owner), $pairs);
        $page = work::read($this->cm, $this->lessonid, $this->userid, $owners, $nodes, []);
        self::assertSame($expected, $page['responseattempts']);
        self::assertCount(2, $page['accepted']);
        foreach ([[$left, $empty, 80, false], [$right, $epoch, 0, true]] as [$owner, $id, $time, $complete]) {
            $this->assert_fields(['attemptid' => $id, 'ownerid' => $owner, 'timesubmitted' => $time], $page['accepted'][$owner]);
            self::assertSame($complete, $page['completed'][$owner]);
        }
        $this->assert_fields(['values' => [], 'inputkind' => null, 'historical' => false], $page['work'][$stale]);
        $this->assert_fields(['values' => [], 'inputkind' => 'ordering', 'result' => null], $page['work'][$first]);
        self::assertArrayNotHasKey($unrequested, $page['work']);
        self::assertSame($before, $this->learning_rows());
    }

    /** Проверяет пустой путь, необъявленную пару и несовпадение курса, экземпляра или урока. */
    public function test_proof_scope_is_bound_to_instance_lesson_and_requested_pairs(): void {
        $owner = $this->node('admitted');
        $widget = $this->node('requested');
        $id = $this->attempt($owner, 5);
        $this->response($id, $widget, 'question');
        $outside = $this->node('outside');
        [$none, $trace] = $this->trace_proof([], [$widget => $owner]);
        self::assertSame(['accepted' => [], 'responseattempts' => []], $none);
        self::assertSame('', $trace);
        [$top, $trace] = $this->trace_proof([$owner], [$widget => $outside]);
        self::assertSame([$owner => $id], $top['accepted']);
        self::assertSame([], $top['responseattempts']);
        self::assertStringNotContainsString('smoothlingua_response', $trace);

        $othercourse = (int) $this->getDataGenerator()->create_course()->id;
        foreach ([(int) $this->cm->course, $othercourse] as $courseid) {
            $otherlesson = $this->lesson($courseid, 'other-' . $courseid);
            $otherowner = $this->node('admitted', $otherlesson);
            $otherwidget = $this->node('requested', $otherlesson);
            $this->response($this->attempt($otherowner, 6), $otherwidget, 'question');
            $this->response($id, $otherwidget, 'question');
            $pairs = [$widget => $owner, $otherwidget => $owner];
            [$proof] = $this->trace_proof([$owner, $otherowner], $pairs);
            self::assertSame([$owner => $id], $proof['accepted']);
            self::assertSame([$widget => $id], $proof['responseattempts']);
            $wronglesson = work::answer_proofs(
                $this->cm, $otherlesson, $this->userid, [$otherowner], [$otherwidget => $otherowner],
            );
            self::assertSame(['accepted' => [], 'responseattempts' => []], $wronglesson);
            $page = work::read($this->cm, $this->lessonid, $this->userid, [$owner, $otherowner], [
                $widget => $this->widget($owner), $otherwidget => $this->widget($owner),
            ], []);
            self::assertSame([$widget => $id], $page['responseattempts']);
            self::assertArrayNotHasKey($otherowner, $page['accepted']);
        }
    }

    /** Перемещённое поле сохраняет личную историю, а сведения о прежнем владельце зависят от доступа. */
    public function test_moved_widget_keeps_own_history_and_guards_former_owner(): void {
        $former = $this->node('former');
        $current = $this->node('current');
        $child = $this->node('stable-widget');
        $attempt = $this->attempt($former, 20, 1, ['iscomplete' => 1, 'contentversion' => 1]);
        $response = $this->response($attempt, $child, 'multifill', 1, 2, checked: 20);
        $this->value($response, 1, 1, ['textvalue' => 'previous owner', 'iscorrect' => true]);
        $nodes = [$child => $this->widget($current, 'question')];
        $owners = [$former, $current];
        $read = fn(array $admitted): array => work::read($this->cm, $this->lessonid, $this->userid, $admitted, $nodes, []);
        $visible = $read($owners);
        $history = $visible['work'][$child];
        $this->assert_fields(['historical' => true, 'inputkind' => 'multifill', 'multifillmode' => 'inline'], $history);
        $this->assert_fields(['timesubmitted' => 20], $history['historicalwork']);
        self::assertIsString($history['historicalwork']['ownerlabel']);
        self::assertNotSame('', trim($history['historicalwork']['ownerlabel']));
        self::assertSame('previous owner', $history['values'][0]['textvalue']);
        self::assertArrayNotHasKey($current, $visible['accepted']);
        self::assertFalse($visible['completed'][$current] ?? false);
        self::assertSame([], $visible['responseattempts']);
        [$proof] = $this->trace_proof($owners, [$child => $current]);
        self::assertSame([$former => $attempt], $proof['accepted']);
        self::assertSame([], $proof['responseattempts']);

        $hidden = $read([$current]);
        $privatehistory = $hidden['work'][$child];
        $this->assert_fields([
            'historical' => true, 'historicalwork' => null, 'inputkind' => 'multifill',
            'result' => ['correctunits' => 1, 'totalunits' => 2],
        ], $privatehistory);
        self::assertSame('previous owner', $privatehistory['values'][0]['textvalue']);
        self::assertSame([], $hidden['responseattempts']);
        self::assertSame([], $hidden['accepted']);
        $new = $this->attempt($current, 30);
        $withoutresponse = $read($owners);
        $retained = $withoutresponse['work'][$child];
        $this->assert_fields([
            'historical' => true, 'historicalwork' => $history['historicalwork'], 'inputkind' => 'multifill',
            'result' => ['correctunits' => 1, 'totalunits' => 2],
        ], $retained);
        self::assertSame('previous owner', $retained['values'][0]['textvalue']);
        self::assertSame([], $withoutresponse['responseattempts']);
        $this->response($new, $child, 'question');
        $currentwork = $read($owners);
        $this->assert_fields([
            'historical' => false, 'historicalwork' => null, 'inputkind' => 'question', 'values' => [],
        ], $currentwork['work'][$child]);
        self::assertSame([$child => $new], $currentwork['responseattempts']);
        [$proof] = $this->trace_proof($owners, [$child => $current]);
        self::assertSame([$child => $new], $proof['responseattempts']);
    }

    /** Проверяет исходную адресацию, разреженность, исторический тип, однозначные и неполные числа. */
    public function test_saved_values_preserve_sparse_order_types_and_recorded_results(): void {
        $owner = $this->node('mixed');
        $step = $this->node('current-step');
        $ordering = $this->node('was-ordering');
        $plain = $this->node('was-multifill');
        $invalid = $this->node('invalid-total');
        $unknown = $this->node('unknown-total');
        $missing = $this->node('missing-response');
        $id = $this->attempt($owner, 12, 1, ['iscomplete' => 1, 'contentversion' => 1]);
        $response = $this->response($id, $ordering, 'ordering', 0, 3);
        $source = fixture_data::cases('phpunit/player/sparse-work.json', ['last', 'first', 'middle']);
        $last = $this->value($response, ...$source['last']);
        $first = $this->value($response, ...$source['first']);
        $middle = $this->value($response, ...$source['middle']);
        $written = $this->response($id, $plain, 'multifill');
        $pair = fixture_data::cases('phpunit/written_response/roundtrip.json', ['plain'])['plain']['pair'];
        $text = $this->value($written, 1, 1, $pair);
        $this->response($id, $invalid, 'question', 2, 1);
        $this->response($id, $unknown, 'question', null, 2);

        $nodes = [
            $ordering => $this->widget($owner, 'matching', true, $step),
            $plain => $this->widget($owner, 'multifill', true, $step),
            $invalid => $this->widget($owner), $unknown => $this->widget($owner), $missing => $this->widget($owner),
        ];
        $read = fn(array $current): array => work::read($this->cm, $this->lessonid, $this->userid, [$owner], $current, []);
        $page = $read($nodes);
        $saved = $page['work'][$ordering];
        self::assertSame('ordering', $saved['inputkind']);
        self::assertCount(3, $saved['values']);
        foreach ([$first, $middle, $last] as $i => $expected) {
            $this->assert_fields($expected, $saved['values'][$i]);
        }
        $this->assert_fields(['correctunits' => 0, 'totalunits' => 3], $saved['result']);
        self::assertSame([], $saved['marks'] ?? []);
        self::assertTrue($page['completed'][$owner]);
        foreach ([$invalid, $unknown, $missing, $owner, $step] as $incomplete) {
            self::assertNull($page['work'][$incomplete]['result'] ?? null);
            self::assertSame([], $page['work'][$incomplete]['marks'] ?? []);
        }
        $nodes[$plain]['checkable'] = false;
        foreach ([$page, $read($nodes)] as $mode) {
            $multifill = $mode['work'][$plain];
            self::assertSame('multifill', $multifill['inputkind']);
            self::assertSame('textarea', $multifill['multifillmode']);
            self::assertNull($multifill['result']);
            self::assertCount(1, $multifill['values']);
            $this->assert_fields($text, $multifill['values'][0]);
        }
    }

    /** Одинаковый сохранённый результат оставляет противоположные флаги выполнения двух работ. */
    public function test_completion_is_independent_of_equal_recorded_scores(): void {
        $done = $this->node('done');
        $open = $this->node('open');
        $nodes = [];
        foreach ([[$done, 1], [$open, 0]] as [$owner, $flag]) {
            $id = $this->attempt($owner, 80, 1, ['iscomplete' => $flag]);
            $this->response($id, $owner, 'question', 1, 2);
            $nodes[$owner] = $this->widget($owner);
        }
        $page = work::read($this->cm, $this->lessonid, $this->userid, [$open, $done], $nodes, []);
        foreach ([$done, $open] as $owner) {
            $this->assert_fields(['correctunits' => 1, 'totalunits' => 2], $page['work'][$owner]['result']);
            self::assertSame($owner === $done, $page['completed'][$owner]);
        }
    }

    /** Нативный поставщик читает ровно один подтверждённый кортеж и даёт личную ссылку. */
    public function test_native_review_projection_checks_exact_attempt_tuple(): void {
        $this->preventResetByRollback();
        $teacher = $this->enable_teacher_review();
        [$owner, $child, $attempt] = $this->submit_review_answer();
        $context = [
            'courseid' => (int) $this->cm->course, 'cmid' => (int) $this->cm->id,
            'lessonid' => $this->lessonid, 'userid' => $this->userid,
        ];
        $target = ['ownerid' => $owner, 'attemptid' => $attempt, 'kind' => 'teacher'];
        $native = new provider();
        $facts = $native->outcomes($context, [
            $target, $target, ['ownerid' => $child] + $target, ['kind' => 'peer'] + $target,
            ['attemptid' => $attempt + 1] + $target,
        ]);
        self::assertCount(1, $facts);
        $this->assert_fields($context + $target + ['state' => 'pending'], $facts[0]);
        self::assertSame([], $native->outcomes(['lessonid' => $this->lessonid + 1] + $context, [$target]));
        self::assertSame([], $native->outcomes(['userid' => $teacher] + $context, [$target]));
        self::assertSame(
            "/mod/smoothlingua/workhistory.php?id={$this->cm->id}&attemptid={$attempt}#review-result",
            $facts[0]['url']->out_as_local_url(false),
        );
        $this->assert_native_page_status($owner, $child, 'pending', $facts[0]['url']);
        $this->confirm_native_teacher_review($teacher, $attempt);
        $this->assert_native_page_status($owner, $child, 'reviewed', $facts[0]['url']);
    }

    /** Чтение учебного доказательства и краткой истории исключает подробную ручную проверку. */
    public function test_answer_proof_and_summary_do_not_read_the_native_review(): void {
        $this->preventResetByRollback();
        $this->enable_teacher_review();
        [$owner, $child, $attempt] = $this->submit_review_answer();
        $before = $this->learning_rows();
        [$proof, $trace] = $this->trace_proof([$owner], [$child => $owner]);
        self::assertSame([$owner => $attempt], $proof['accepted']);
        self::assertSame([$child => $attempt], $proof['responseattempts']);
        foreach (['smoothlingua_coursecfg', 'smoothlingua_reviewwork', 'smoothlingua_reviewdecision'] as $table) {
            self::assertStringNotContainsString($table, $trace);
        }
        $summary = work::read_history_attempt($this->cm, $this->userid, $attempt, details: false);
        self::assertSame($attempt, $summary['attemptid']);
        self::assertArrayNotHasKey('reviews', $summary);
        self::assertSame('pending', result::for_attempt($this->cm, $this->userid, $attempt)['stages']['teacher']['state']);
        self::assertSame($before, $this->learning_rows());
    }

    /** Создаёт действующего учителя и включает его режим до приёма сдачи. */
    private function enable_teacher_review(): int {
        $generator = $this->getDataGenerator();
        $teacher = (int) $generator->create_user()->id;
        self::assertTrue($generator->enrol_user($teacher, $this->cm->course, 'editingteacher'));
        $this->setUser($teacher);
        self::assertTrue(course_settings::save((int) $this->cm->course, false, true, $teacher, [
            'peerreviewenabled' => false, 'teacherreviewenabled' => false,
        ]));
        $this->setUser($this->userid);
        return $teacher;
    }

    /** Формирует одно обычное упражнение и сохраняет ответ через учебное действие. */
    private function submit_review_answer(): array {
        global $DB;
        $owner = $this->node('native-review-task');
        $child = $this->node('native-review-field');
        $contentid = (int) $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $this->lessonid]);
        $pageid = $DB->insert_record('smoothlingua_page', [
            'contentid' => $contentid, 'sourceid' => 'manual-review', 'sourcekey' => hash('sha256', 'manual-review'),
            'title' => 'Manual review', 'sortindex' => 0,
        ]);
        $placement = ['contentid' => $contentid, 'pageid' => $pageid, 'sortindex' => 0];
        $parent = $DB->insert_record('smoothlingua_nodecontent', ['nodeid' => $owner, 'nodetype' => 'task'] + $placement);
        $field = $DB->insert_record('smoothlingua_nodecontent', [
            'nodeid' => $child, 'parentid' => $parent, 'nodetype' => 'question', 'checkable' => 0, 'sortindex' => 1,
        ] + $placement);
        $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $field, 'sortindex' => 0, 'datatype' => 'text', 'datarole' => 'body',
            'textvalue' => text_storage::encode('Write an example.'), 'hint' => '',
        ]);

        $view = snapshot::read($this->cm, context_module::instance($this->cm->id), $this->userid, true);
        $page = $view->page('manual-review')['locator'];
        $nonce = $view->open_view($page);
        self::assertNotNull($nonce);
        $final = submission::execute($view, [
            'operation' => 'submit', 'page' => $page, 'contentid' => $contentid, 'ownerid' => $owner,
            'managedchoices' => [], 'freechoices' => [], 'viewnonce' => $nonce, 'workversion' => 0,
            'requestid' => bin2hex(random_bytes(16)), 'input' => [
                ['nodeid' => 'native-review-field', 'values' => [['inputindex' => 1, 'textvalue' => 'An example.']]],
            ],
        ]);
        self::assertSame('accepted', $final['state']);
        $attemptid = (int) $final['attemptid'];
        self::assertGreaterThan(0, $attemptid);
        self::assertContains(intake::accept_attempt($attemptid)['status'], ['accepted', 'replayed']);
        return [$owner, $child, $attemptid];
    }

    /** Читает краткую оценку в штатной проекции плеера. */
    private function assert_native_page_status(int $owner, int $child, string $state, \moodle_url $url): void {
        $page = work::read($this->cm, $this->lessonid, $this->userid, [$owner], [
            $child => $this->widget($owner, 'question', false),
        ], []);
        $status = $page['work'][$owner]['status'];
        $this->assert_fields(['completed' => true, 'peerreview' => null, 'teacherreview' => $state], $status);
        self::assertSame($url->out_as_local_url(false), $status['teacherreviewurl']->out_as_local_url(false));
    }

    /** Записывает реальное подтверждение вместо подставного статуса провайдера. */
    private function confirm_native_teacher_review(int $teacher, int $attemptid): void {
        $reviewid = result::for_attempt($this->cm, $this->userid, $attemptid)['workid'];
        $this->setUser($teacher);
        $cm = get_fast_modinfo($this->cm->course, $teacher)->get_cm($this->cm->id);
        $detail = result::for_review($cm, $teacher, $reviewid, 'teacher');
        self::assertNotNull($detail);
        self::assertSame('accepted', confirmation::confirm(
            $cm, $teacher, $reviewid, 'teacher', 'Reviewed example.', $detail['operationkey'],
        )['status']);
        $this->setUser($this->userid);
    }

    /** Локальный флаг не заменяет сверенный персональный результат речевой практики. */
    public function test_speaking_uses_authorized_personal_completion(): void {
        $speaking = $this->node('individual-speaking');
        $ordinary = $this->node('ordinary');
        $this->attempt($ordinary, 40, 1, ['iscomplete' => 1]);
        $key = [
            'courseid' => (int) $this->cm->course, 'cmid' => (int) $this->cm->id, 'lessonid' => $this->lessonid,
            'nodeid' => $speaking, 'userid' => $this->userid, 'targetnodeid' => $speaking,
            'branchnodeid' => null, 'ownerpath' => [], 'assignmentid' => null, 'passno' => null,
        ];
        foreach ([true, false] as $personal) {
            if (!$personal) {
                $this->attempt($speaking, 40, 1, ['iscomplete' => 1]);
            }
            $facts = [$speaking => [
                'state' => $personal ? 'ready' : 'unavailable', 'rows' => [],
                'accepted' => $personal ? [$key] : [], 'completed' => $personal,
            ]];
            $page = work::read($this->cm, $this->lessonid, $this->userid, [$speaking, $ordinary], [], $facts);
            self::assertSame($personal, $page['completed'][$speaking]);
            self::assertTrue($page['completed'][$ordinary]);
        }
    }
}
