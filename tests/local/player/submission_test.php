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
use completion_info;
use context_course;
use context_module;
use core\exception\moodle_exception;
use DOMDocument;
use DOMXPath;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\multifill_markup;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\review\access;
use mod_smoothlingua\local\review\confirmation;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\intake;
use mod_smoothlingua\local\review\result;
use mod_smoothlingua\output\lesson;
use mod_smoothlingua\task\process_review_source;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

/**
 * Проверяет итоговую сдачу и личную историю через допущенную публикацию Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(submission::class)]
#[CoversClass(widget_input::class)]
final class submission_test extends advanced_testcase {
    /** Исходный идентификатор тестовой страницы. */
    private const string PAGE = 'submission-page';

    /** Курс с зачислением и правилом завершения. */
    private stdClass $course;
    /** Пользователь учебного режима. */
    private stdClass $learner;
    /** Элемент курса, связанный с тестовым уроком. */
    private int $cmid;
    /** Стабильный урок. */
    private int $lessonid;
    /** Опубликованная ревизия. */
    private int $contentid;
    /** Страница текущей ревизии для размещения нод. */
    private int $pageid;
    /** Следующий порядок размещения на странице. */
    private int $sortindex;

    /** Создаёт штатный CM и даёт записи выйти из собственной транзакции. */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/completionlib.php');
        $this->setAdminUser();
        set_config('enablecompletion', 1);
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $this->learner = $this->enrolled_student();
        $sourceid = 'submission-' . $this->course->id;
        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->course->id, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $this->course->id, 'lessonid' => $this->lessonid, 'name' => 'Submission fixture',
            'completionalltasks' => 1, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $this->cmid = (int) add_course_module((object) [
            'course' => $this->course->id, 'instance' => $instanceid, 'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($this->course->id, $this->cmid, 0);
        $this->publish(1);
        $this->setUser($this->learner);
    }

    /** Каждая часть генератора привязана к тому же модулю и курсу. */
    private function enrolled_student(): stdClass {
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $this->course->id, 'student');
        return $student;
    }

    /** Публикует новую страницу в том же уроке, сохраняя прежние строки. */
    private function publish(int $version): void {
        global $DB;
        $this->contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $this->lessonid, 'version' => $version, 'formatversion' => '1.0',
            'renderformat' => 'multifill', 'title' => 'Revision ' . $version,
            'linecount' => 1, 'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $this->contentid, ['id' => $this->lessonid]);
        $this->pageid = (int) $DB->insert_record('smoothlingua_page', [
            'contentid' => $this->contentid, 'sourceid' => self::PAGE, 'sourcekey' => hash('sha256', self::PAGE),
            'title' => 'Submission', 'sortindex' => 0,
        ]);
        $this->sortindex = 0;
    }

    /**
     * Размещает стабильную ноду в текущей ревизии.
     *
     * @param string $sourceid Точный авторский ID.
     * @param string $type Тип ноды.
     * @param array|null $parent Родительское размещение.
     * @param array $flags Флаги типа.
     * @return array{sourceid:string,nodeid:int,placementid:int} Данные созданного размещения.
     */
    private function node(string $sourceid, string $type, ?array $parent = null, array $flags = []): array {
        global $DB;
        $identity = ['lessonid' => $this->lessonid, 'sourcekey' => hash('sha256', $sourceid)];
        $nodeid = $DB->get_field('smoothlingua_node', 'id', $identity);
        if ($nodeid === false) {
            $nodeid = $DB->insert_record('smoothlingua_node', $identity + ['sourceid' => text_storage::encode($sourceid)]);
        }
        $placementid = $DB->insert_record('smoothlingua_nodecontent', [
            'nodeid' => $nodeid, 'contentid' => $this->contentid, 'pageid' => $this->pageid,
            'nodetype' => $type, 'sortindex' => $this->sortindex++, 'parentid' => $parent['placementid'] ?? null,
        ] + $flags);
        return ['sourceid' => $sourceid, 'nodeid' => (int) $nodeid, 'placementid' => (int) $placementid];
    }

    /** Записывает видимую текстовую часть ноды. */
    private function text(array $node, string $text, string $role = 'body'): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $node['placementid'], 'sortindex' => 0, 'datatype' => 'text',
            'datarole' => $role, 'textvalue' => text_storage::encode($text), 'hint' => '',
        ]);
    }

    /** Создаёт одно текстовое поле с заданным эталоном или без проверки. */
    private function question(string $sourceid, ?string $answer, ?array $parent = null): array {
        global $DB;
        $node = $this->node($sourceid, 'question', $parent, ['checkable' => (int) ($answer !== null)]);
        $dataid = $this->text($node, 'Question ' . $sourceid);
        if ($answer !== null) {
            $DB->insert_record('smoothlingua_answerkey', [
                'dataid' => $dataid, 'sortindex' => 0, 'answertext' => text_storage::encode($answer),
            ]);
        }
        return $node;
    }

    /** Добавляет ключ, для которого можно проверить прямой доступ к дочерней карточке. */
    private function author_key(array $owner): array {
        $key = $this->node($owner['sourceid'] . '-key', 'answerKey', $owner);
        $leaf = $this->node($key['sourceid'] . '-text', 'text', $key);
        $this->text($leaf, 'Key ' . $owner['sourceid']);
        return $leaf;
    }

    /** Получает снимок действующего пользователя и актуального CM. */
    private function read(bool $foraction = false): snapshot {
        global $USER;
        [, $cm] = get_course_and_cm_from_cmid($this->cmid, 'smoothlingua');
        return snapshot::read($cm, context_module::instance($this->cmid), (int) $USER->id, $foraction);
    }

    /**
     * Открывает допущенный просмотр и возвращает исходную форму команды.
     *
     * @return array Канонический запрос учебного режима с нулевой версией.
     */
    private function request(array $owner, array $input): array {
        $view = $this->read(true);
        $page = $view->page(self::PAGE)['locator'];
        $nonce = $view->open_view($page);
        self::assertNotNull($nonce);
        return [
            'operation' => 'submit', 'page' => $page, 'contentid' => $this->contentid, 'ownerid' => $owner['nodeid'],
            'managedchoices' => [], 'freechoices' => [], 'viewnonce' => $nonce, 'workversion' => 0,
            'requestid' => bin2hex(random_bytes(16)), 'input' => $input,
        ];
    }

    /** Изменяет подтверждённый запрос для одного нового пользовательского действия. */
    private function next_request(array $previous, array $result, string $operation, array $input = []): array {
        $previous['operation'] = $operation;
        $previous['input'] = $input;
        $previous['workversion'] = $result['workversion'];
        $previous['requestid'] = bin2hex(random_bytes(16));
        return $previous;
    }

    /** Каноническое значение единственного поля question, включая явную очистку. */
    private function answer(array $question, string $value): array {
        return ['nodeid' => $question['sourceid'], 'values' => [['inputindex' => 1, 'textvalue' => $value]]];
    }

    /** Вызывает серверный вход после разбора штатной формы. */
    private function execute(array $request): array {
        return submission::execute($this->read(true), $request);
    }

    /** Проверяет результат вычисления по сохранённым точным числам. */
    private function assert_checked(array $result, int $correct, int $total): void {
        self::assertSame('accepted', $result['state']);
        self::assertSame('checked', $result['outcome']['state']);
        self::assertSame($correct, $result['outcome']['correctunits']);
        self::assertSame($total, $result['outcome']['totalunits']);
    }

    /** Читает навигационную и прямую проекции в том же допущенном просмотре. */
    private function viewed(array $request): snapshot {
        $view = $this->read();
        $view->use_view($request['viewnonce'], $request['page']);
        return $view;
    }

    /** Возвращает текущее состояние завершения Moodle для учащегося. */
    private function activity_completion(): int {
        [, $cm] = get_course_and_cm_from_cmid($this->cmid, 'smoothlingua');
        return (int) (new completion_info($this->course))->get_data($cm, false, $this->learner->id)->completionstate;
    }

    /** Читает одну сохранённую попытку по идентификатору серверного ответа. */
    private function attempt(array $result): stdClass {
        global $DB;
        self::assertNotNull($result['attemptid']);
        return $DB->get_record('smoothlingua_attempt', ['id' => $result['attemptid']], '*', MUST_EXIST);
    }

    /** Читает единственную строку сохранённого ответа конкретной ноды. */
    private function response(stdClass $attempt, array $question): stdClass {
        global $DB;
        return $DB->get_record('smoothlingua_response', [
            'attemptid' => $attempt->id, 'nodeid' => $question['nodeid'],
        ], '*', MUST_EXIST);
    }

    /** Повторная обычная сдача ровно половины хранит результат и снимает прежний Completed. */
    public function test_exact_half_is_submitted_and_clears_completion(): void {
        global $DB;
        $task = $this->node('ordinary', 'task');
        $key = $this->author_key($task);
        $questions = [];
        for ($number = 1; $number <= 4; $number++) {
            $questions[] = $this->question('graded-' . $number, 'correct-' . $number, $task);
        }
        $free = $this->question('free', null, $task);
        $written = "Å\nB";
        $partial = [
            $this->answer($questions[0], 'correct-1'), $this->answer($questions[1], 'correct-2'),
            $this->answer($free, $written),
        ];
        $request = $this->request($task, [...$partial, $this->answer($questions[2], 'correct-3')]);
        $this->assert_initial_completion($key);
        $passed = $this->execute($request);
        $this->assert_checked($passed, 3, 4);
        self::assertSame(1, (int) $this->attempt($passed)->iscomplete);
        self::assertSame(COMPLETION_COMPLETE, $this->activity_completion());
        self::assertTrue($this->read()->page(self::PAGE)['completed']);

        $redo = $this->next_request($request, $passed, 'redo');
        $reset = $this->execute($redo);
        self::assertSame('accepted', $reset['state']);
        self::assertContains('submit', $reset['actions']);
        self::assertNull($this->viewed($redo)->card($key['sourceid']));
        self::assertSame(COMPLETION_COMPLETE, $this->activity_completion());

        $second = $this->next_request($redo, $reset, 'submit', [...$partial, $this->answer($questions[2], '')]);
        $failed = $this->execute($second);
        $this->assert_checked($failed, 2, 4);
        self::assertSame(50.0, $failed['outcome']['percent']);
        self::assertContains('redo', $failed['actions']);
        self::assertFalse($this->read()->page(self::PAGE)['completed']);
        self::assertSame(COMPLETION_INCOMPLETE, $this->activity_completion());
        self::assertNotNull($this->read()->card($key['sourceid']));
        self::assertSame(2, $DB->count_records('smoothlingua_attempt', ['nodeid' => $task['nodeid']]));
        $this->assert_failed_attempt_rows($second, $failed, $questions[2], $questions[3], $free, $written);
    }

    /** Проверяет сохранение пустоты, пропуска и свободного значения вместе с отметками. */
    private function assert_failed_attempt_rows(
        array $request,
        array $failed,
        array $cleared,
        array $omitted,
        array $free,
        string $written,
    ): void {
        global $DB;
        $attempt = $this->attempt($failed);
        self::assertSame($request['ownerid'], (int) $attempt->nodeid);
        self::assertSame((int) $this->learner->id, (int) $attempt->userid);
        self::assertSame(2, (int) $attempt->attemptno);
        self::assertNotNull($attempt->timesubmitted);
        self::assertSame(
            [0, 0, 0],
            [(int) $attempt->iscomplete, (int) $attempt->ispeerreviewed, (int) $attempt->isteacherreviewed],
        );
        self::assertSame($request['requestid'], $attempt->submissionkey);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $attempt->submissionhash);
        self::assertSame(1, (int) $attempt->contentversion);
        self::assertSame(['route' => [], 'steps' => []], json_decode($attempt->steps, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(5, $DB->count_records('smoothlingua_response', ['attemptid' => $attempt->id]));

        $clearedresponse = $this->response($attempt, $cleared);
        $value = $DB->get_record('smoothlingua_responsevalue', ['responseid' => $clearedresponse->id], '*', MUST_EXIST);
        self::assertSame('', text_storage::decode($value->textvalue));
        self::assertSame([1, 1, 0], [(int) $value->sortindex, (int) $value->inputindex, (int) $value->iscorrect]);
        self::assertSame((int) $attempt->timesubmitted, (int) $clearedresponse->timechecked);

        $omittedresponse = $this->response($attempt, $omitted);
        self::assertSame([0, 1], [(int) $omittedresponse->correctunits, (int) $omittedresponse->totalunits]);
        self::assertFalse($DB->record_exists('smoothlingua_responsevalue', ['responseid' => $omittedresponse->id]));
        $feedback = json_decode($omittedresponse->feedback, true, flags: JSON_THROW_ON_ERROR);
        self::assertEquals(
            [['scope' => 'field', 'inputindex' => 1, 'choiceindex' => null, 'mark' => 'missing']],
            $feedback['marks'],
        );

        $freeresponse = $this->response($attempt, $free);
        self::assertNotNull($freeresponse->correctunits);
        self::assertNotNull($freeresponse->totalunits);
        self::assertSame(
            [0, 0, null],
            [(int) $freeresponse->correctunits, (int) $freeresponse->totalunits, $freeresponse->timechecked],
        );
        $stored = $DB->get_field('smoothlingua_responsevalue', 'textvalue', ['responseid' => $freeresponse->id], MUST_EXIST);
        self::assertSame($written, text_storage::decode($stored));
    }

    /** Свежая работа закрывает ключ и учитывается как незавершённая. */
    private function assert_initial_completion(array $key): void {
        self::assertNull($this->read()->card($key['sourceid']));
        self::assertSame(COMPLETION_INCOMPLETE, $this->activity_completion());
    }

    /** Сохраняет точные значения и оценки при смене порции и одиночной записи длинного текста. */
    public function test_multifill_preserves_order_and_text_across_value_batches(): void {
        global $DB;

        $owner = $this->node('multifill-batches', 'multifill', flags: ['checkable' => 1]);
        $this->prepared_gaps($owner, 70);
        $expected = array_fill(1, 70, 'yes');
        $expected[4] = '';
        $expected[33] = "\0Å\r\n";
        $expected[34] = '~smoothlingua:b64~' . str_repeat('Ж', 17000);
        $expected[35] = str_repeat('Ж', 17000);
        $expected[36] = str_repeat('Ω', 34000);
        unset($expected[9]);
        $input = [];
        foreach (array_reverse($expected, true) as $index => $text) {
            $input[] = ['inputindex' => $index, 'textvalue' => $text];
        }
        $request = $this->request($owner, [['nodeid' => $owner['sourceid'], 'values' => $input]]);
        $invalid = $request;
        $invalid['input'][0]['values'][0]['inputindex'] = 71;
        self::assertSame([
            'state' => 'error', 'kind' => 'requesterror', 'reason' => 'invalidinput', 'retryable' => false,
            'refreshurl' => null, 'inputindex' => 71, 'nodeid' => $owner['sourceid'],
        ], $this->execute($invalid));
        $result = $this->execute($request);
        $this->assert_checked($result, 64, 70);
        $response = $this->response($this->attempt($result), $owner);
        $rows = array_values($DB->get_records('smoothlingua_responsevalue', ['responseid' => $response->id], 'id ASC'));
        self::assertSame(range(1, 69), array_map('intval', array_column($rows, 'sortindex')));
        self::assertSame(array_keys($expected), array_map('intval', array_column($rows, 'inputindex')));
        self::assertSame(array_values($expected), array_map(text_storage::decode(...), array_column($rows, 'textvalue')));
        foreach ($rows as $row) {
            self::assertNull($row->choiceindex);
            self::assertNull($row->placeindex);
            self::assertNull($row->itemlabel);
            self::assertNull($row->choicelabel);
            self::assertSame((int) ($row->textvalue === 'yes'), (int) $row->iscorrect);
        }
        $replay = $this->execute($request);
        self::assertSame('replayed', $replay['state']);
        self::assertSame($result['attemptid'], $replay['attemptid']);
        self::assertSame(69, $DB->count_records('smoothlingua_responsevalue', ['responseid' => $response->id]));
    }

    /**
     * Создаёт встроенные поля с байтовыми позициями и одинаковым эталоном.
     *
     * @param array{sourceid:string,nodeid:int,placementid:int} $node Тестовая нода multifill.
     * @param int $count Число встроенных полей.
     */
    private function prepared_gaps(array $node, int $count): void {
        global $DB;

        $this->text($node, trim(str_repeat(multifill_markup::PLACEHOLDER . ' ', $count)));
        for ($index = 0; $index < $count; $index++) {
            $dataid = $DB->insert_record('smoothlingua_data', [
                'nodecontentid' => $node['placementid'], 'sortindex' => multifill_markup::GAP_SORT_BASE + 6 * $index,
                'datatype' => 'text', 'datarole' => 'gap', 'textvalue' => multifill_markup::PLACEHOLDER, 'hint' => '',
            ]);
            $DB->insert_record('smoothlingua_answerkey', ['dataid' => $dataid, 'sortindex' => 0, 'answertext' => 'yes']);
        }
    }

    /** Половина на шаге открывает его ключ, а успешный последний шаг сохраняет всю работу. */
    public function test_failed_step_key_and_checked_final_step(): void {
        global $DB;
        $task = $this->node('stepped', 'task', flags: ['stepped' => 1]);
        $taskkey = $this->author_key($task);
        $first = $this->node('first-step', 'step', $task);
        $left = $this->question('left', 'a', $first);
        $right = $this->question('right', 'b', $first);
        $firstkey = $this->author_key($first);
        $last = $this->node('last-step', 'step', $task);
        $lastquestion = $this->question('final-question', 'c', $last);
        $lastkey = $this->author_key($last);
        $request = $this->request($task, [$this->answer($left, 'a')]);
        $request['operation'] = 'check';
        $request['stepid'] = $first['nodeid'];
        $this->assert_initial_completion($firstkey);

        $failed = $this->execute($request);
        $this->assert_checked($failed, 1, 2);
        self::assertNull($failed['attemptid']);
        self::assertSame($first['nodeid'], (int) $failed['stepid']);
        self::assertContains('redostep', $failed['actions']);
        self::assertNotContains('nextstep', $failed['actions']);
        self::assertNotContains('submit', $failed['actions']);
        self::assertCount(0, $this->action_card($request, $failed)->query('//*[@data-sl-work-perfect]'));
        $this->assert_step_keys($request, $firstkey, $taskkey, $lastkey);
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['nodeid' => $task['nodeid']]));
        self::assertSame(COMPLETION_INCOMPLETE, $this->activity_completion());

        $redo = $this->next_request($request, $failed, 'redostep');
        $reset = $this->execute($redo);
        self::assertSame('accepted', $reset['state']);
        self::assertContains('check', $reset['actions']);
        self::assertNull($this->viewed($redo)->card($firstkey['sourceid']));
        $check = $this->next_request($redo, $reset, 'check', [$this->answer($left, 'a'), $this->answer($right, 'b')]);
        $passed = $this->execute($check);
        $this->assert_checked($passed, 2, 2);
        self::assertContains('nextstep', $passed['actions']);
        self::assertCount(0, $this->action_card($check, $passed)->query('//*[@data-sl-work-perfect]'));
        $this->assert_step_keys($request, $firstkey, $taskkey, $lastkey);
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['nodeid' => $task['nodeid']]));

        $nextrequest = $this->next_request($check, $passed, 'nextstep');
        $next = $this->execute($nextrequest);
        self::assertSame('accepted', $next['state']);
        self::assertSame($last['nodeid'], (int) $next['stepid']);
        $final = $this->next_request($nextrequest, $next, 'check', [$this->answer($lastquestion, 'c')]);
        $final['stepid'] = $last['nodeid'];
        $result = $this->execute($final);
        $this->assert_checked($result, 1, 1);
        $this->assert_saved_perfect_result($this->action_card($final, $result), $task['nodeid'], true);
        $this->assert_step_attempt($final, $result, [$first, $last], [$left, $right, $lastquestion]);
        self::assertSame(COMPLETION_COMPLETE, $this->activity_completion());
        foreach ([$taskkey, $firstkey, $lastkey] as $key) {
            self::assertNotNull($this->read()->card($key['sourceid']));
        }
    }

    /** Принятый промежуточный шаг без ключа сразу открывает следующий шаг. */
    public function test_checked_step_without_key_opens_next_step(): void {
        global $DB;
        $task = $this->node('automatic', 'task', flags: ['stepped' => 1]);
        $first = $this->node('first', 'step', $task);
        $left = $this->question('left', 'a', $first);
        $right = $this->question('right', 'b', $first);
        $last = $this->node('last', 'step', $task);
        $lastquestion = $this->question('final', 'c', $last);
        $request = $this->request($task, [$this->answer($left, 'a'), $this->answer($right, 'b')]);
        $request['operation'] = 'check';
        $request['stepid'] = $first['nodeid'];

        $advanced = $this->execute($request);
        $this->assert_checked($advanced, 2, 2);
        self::assertSame($last['nodeid'], (int) $advanced['stepid']);
        self::assertIsInt($advanced['workversion']);
        self::assertGreaterThan($request['workversion'], $advanced['workversion']);
        self::assertContains('check', $advanced['actions']);
        self::assertNotContains('nextstep', $advanced['actions']);
        self::assertNull($advanced['attemptid']);
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['nodeid' => $task['nodeid']]));

        $final = $this->next_request($request, $advanced, 'check', [$this->answer($lastquestion, 'c')]);
        $final['stepid'] = (int) $advanced['stepid'];
        $result = $this->execute($final);
        $this->assert_checked($result, 1, 1);
        $this->assert_step_attempt($final, $result, [$first, $last], [$left, $right, $lastquestion]);
    }

    /** Идеальный последний шаг не заменяет частичный итог всего владельца. */
    public function test_perfect_last_step_does_not_replace_partial_owner_result(): void {
        $task = $this->node('stepped-partial', 'task', flags: ['stepped' => 1]);
        $first = $this->node('partial-step', 'step', $task);
        $one = $this->question('one', 'a', $first);
        $two = $this->question('two', 'b', $first);
        $three = $this->question('three', 'c', $first);
        $last = $this->node('perfect-last-step', 'step', $task);
        $four = $this->question('four', 'd', $last);
        $request = $this->request($task, [$this->answer($one, 'a'), $this->answer($two, 'b'), $this->answer($three, 'x')]);
        $request['operation'] = 'check';
        $request['stepid'] = $first['nodeid'];
        $advanced = $this->execute($request);
        $this->assert_checked($advanced, 2, 3);
        self::assertSame($last['nodeid'], (int) $advanced['stepid']);

        $final = $this->next_request($request, $advanced, 'check', [$this->answer($four, 'd')]);
        $final['stepid'] = $last['nodeid'];
        $result = $this->execute($final);
        $this->assert_checked($result, 1, 1);
        $dom = $this->action_card($final, $result);
        $this->assert_saved_perfect_result($dom, $task['nodeid'], false);
        self::assertCount(1, $dom->query("//*[@data-sl-work-result][contains(., '3 of 4 correct (75.00%)')]"));
    }

    /** Итоговое подтверждение свободного шага принимает только уже сохранённый в просмотре ввод. */
    public function test_final_unchecked_step_rejects_input_before_empty_submit(): void {
        global $DB;
        set_user_preference('htmleditor', 'textarea');
        $task = $this->node('stepped-free', 'task', flags: ['stepped' => 1]);
        $step = $this->node('free-step', 'step', $task);
        $widget = $this->node('free-multifill', 'multifill', $step, ['checkable' => 0]);
        $text = "\nИсходный ответ &#8212; _ 一\n\nПродолжение\n";
        $answer = $this->answer($widget, $text);
        $answer['values'][0]['textformat'] = (int) FORMAT_PLAIN;
        $key = $this->author_key($step);
        $check = $this->request($task, [$answer]);
        $check['operation'] = 'check';
        $check['stepid'] = $step['nodeid'];
        $accepted = $this->execute($check);
        self::assertSame('accepted', $accepted['state']);
        self::assertSame('nocheck', $accepted['outcome']['state']);
        self::assertContains('submit', $accepted['actions']);
        self::assertNull($accepted['attemptid']);

        $submit = $this->next_request($check, $accepted, 'submit');
        unset($submit['stepid']);
        $invalid = array_replace($submit, [
            'requestid' => bin2hex(random_bytes(16)), 'input' => [$answer],
        ]);
        $error = $this->execute($invalid);
        self::assertSame('error', $error['state']);
        self::assertSame('requesterror', $error['kind']);
        self::assertSame('invalidrequest', $error['reason']);
        $this->assert_step_keys($check, $key);
        $conditions = ['nodeid' => $task['nodeid'], 'userid' => $this->learner->id];
        self::assertFalse($DB->record_exists('smoothlingua_attempt', $conditions));

        $result = $this->execute($submit);
        self::assertSame('accepted', $result['state']);
        $attempt = $this->attempt($result);
        self::assertSame(1, (int) $attempt->iscomplete);
        $response = $this->response($attempt, $widget);
        $stored = $DB->get_record('smoothlingua_responsevalue', ['responseid' => $response->id], '*', MUST_EXIST);
        self::assertSame($text, text_storage::decode($stored->textvalue));
        self::assertNotNull($stored->textformat);
        self::assertSame((int) FORMAT_PLAIN, (int) $stored->textformat);
        self::assertNull($response->timechecked);
        $replay = $this->execute($submit);
        self::assertSame('replayed', $replay['state']);
        self::assertSame($result['attemptid'], $replay['attemptid']);
        self::assertSame(1, $DB->count_records('smoothlingua_attempt', $conditions));
    }

    /** Временное доказательство открывает один ключ ровно в исходном просмотре. */
    private function assert_step_keys(array $request, array $open, array ...$closed): void {
        $view = $this->viewed($request);
        self::assertNotNull($view->card($open['sourceid']));
        self::assertNull($this->read()->card($open['sourceid']));
        foreach ($closed as $key) {
            self::assertNull($view->card($key['sourceid']));
        }
    }

    /** Итог последнего шага содержит результаты всех принятых шагов и точный исходный ключ повтора. */
    private function assert_step_attempt(array $request, array $result, array $steps, array $questions): void {
        global $DB;
        $attempt = $this->attempt($result);
        self::assertSame(1, (int) $attempt->iscomplete);
        self::assertSame($request['requestid'], $attempt->submissionkey);
        self::assertSame(1, $DB->count_records('smoothlingua_attempt', ['nodeid' => $attempt->nodeid]));
        $proof = json_decode($attempt->steps, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $proof['route']);
        self::assertSame(array_column($steps, 'sourceid'), array_column($proof['steps'], 'stepid'));
        self::assertSame([[], []], array_column($proof['steps'], 'route'));
        self::assertSame(count($questions), $DB->count_records('smoothlingua_response', ['attemptid' => $attempt->id]));
        foreach ($questions as $question) {
            $response = $this->response($attempt, $question);
            self::assertSame([1, 1], [(int) $response->correctunits, (int) $response->totalunits]);
        }
    }

    /** Одинаковая версия двух Moodle-сессий не разрешает два несовместимых финала. */
    public function test_cross_session_baseline_conflict_and_durable_retry(): void {
        global $DB, $SESSION;
        $question = $this->question('shared', 'correct');
        $firstrequest = $this->request($question, [$this->answer($question, 'correct')]);
        $firstsession = $SESSION;
        $this->setUser($this->learner);
        $secondrequest = $this->request($question, [$this->answer($question, 'other')]);
        $secondsession = $SESSION;
        self::assertNotSame($firstsession, $secondsession);
        self::assertNotSame($firstrequest['viewnonce'], $secondrequest['viewnonce']);
        self::assertSame(0, $firstrequest['workversion']);
        self::assertSame(0, $secondrequest['workversion']);

        $SESSION = $firstsession;
        $first = $this->execute($firstrequest);
        $this->assert_checked($first, 1, 1);
        $sameview = $this->execute($firstrequest);
        self::assertSame('replayed', $sameview['state']);
        self::assertSame($first['attemptid'], $sameview['attemptid']);

        $SESSION = $secondsession;
        $this->assert_conflict('workchanged', $secondrequest);
        $this->assert_safe_replay($first, $this->execute($firstrequest));
        $changed = $firstrequest;
        $changed['input'] = $secondrequest['input'];
        $this->assert_conflict('requestconflict', $changed);
        self::assertSame(1, $DB->count_records('smoothlingua_attempt', ['nodeid' => $question['nodeid']]));
        self::assertSame(COMPLETION_COMPLETE, $this->activity_completion());
    }

    /** Повтор тождественной пары возвращает одну попытку, смена только формата конфликтует. */
    public function test_replay_binds_the_written_format_including_zero(): void {
        global $DB;

        set_user_preference('htmleditor', 'textarea');
        $field = $this->node('formatted-replay', 'multifill', flags: ['checkable' => 0]);
        $answer = $this->answer($field, 'Текст готового ответа');
        $answer['values'][0]['textformat'] = (int) FORMAT_MOODLE;
        $request = $this->request($field, [$answer]);

        $first = $this->execute($request);
        self::assertSame('accepted', $first['state']);
        self::assertSame('nocheck', $first['outcome']['state']);
        $replay = $this->execute($request);
        self::assertSame(['replayed', $first['attemptid']], [$replay['state'], $replay['attemptid']]);

        $different = $request;
        $different['input'][0]['values'][0]['textformat'] = (int) FORMAT_PLAIN;
        $this->assert_conflict('requestconflict', $different);
        self::assertSame(1, $DB->count_records('smoothlingua_attempt', ['nodeid' => $field['nodeid']]));
        $response = $this->response($this->attempt($first), $field);
        $stored = $DB->get_field('smoothlingua_responsevalue', 'textformat', ['responseid' => $response->id], MUST_EXIST);
        self::assertNotNull($stored);
        self::assertSame(0, (int) $stored);
    }

    /** Свободная ветвь общего владельца наследует только свой подтверждённый baseline просмотра. */
    public function test_work_variant_uses_latest_submission_from_same_view(): void {
        global $DB;
        $task = $this->node('shared-owner', 'task');
        $block = $this->node('free-block', 'variants', $task);
        $left = $this->node('left-branch', 'variant', $block);
        $right = $this->node('right-branch', 'variant', $block);
        $this->text($left, 'Left', 'title');
        $this->text($right, 'Right', 'title');
        $leftfield = $this->question('left-field', 'a', $left);
        $rightfield = $this->question('right-field', 'b', $right);
        $firstrequest = $this->request($task, [$this->answer($leftfield, 'a')]);
        $firstrequest['freechoices'] = [['blockid' => $block['nodeid'], 'branchid' => $left['nodeid']]];
        $stale = $this->request($task, [$this->answer($rightfield, 'b')]);
        $stale['freechoices'] = [['blockid' => $block['nodeid'], 'branchid' => $right['nodeid']]];
        $secondrequest = array_replace($stale, [
            'viewnonce' => $firstrequest['viewnonce'], 'requestid' => bin2hex(random_bytes(16)),
        ]);
        self::assertNotSame($stale['viewnonce'], $secondrequest['viewnonce']);

        $first = $this->execute($firstrequest);
        $this->assert_checked($first, 1, 1);
        $conditions = ['nodeid' => $task['nodeid'], 'userid' => $this->learner->id];
        $before = $DB->get_records('smoothlingua_attempt', $conditions, 'id');
        self::assertCount(1, $before);
        $secondrequest['workversion'] = $this->variant_form_version($secondrequest, $rightfield);
        self::assertEquals($before, $DB->get_records('smoothlingua_attempt', $conditions, 'id'));
        $this->assert_conflict('workchanged', $stale);

        $second = $this->execute($secondrequest);
        $this->assert_checked($second, 1, 1);
        self::assertNotSame($first['attemptid'], $second['attemptid']);
        self::assertSame(2, $DB->count_records('smoothlingua_attempt', $conditions));
        $this->assert_checked_response($first, $leftfield, 1);
        $this->assert_checked_response($second, $rightfield, 1);
    }

    /**
     * Запрашивает карточку через Fragment API и читает версию доступной формы выбранной ветви.
     *
     * @param array $request Координаты действующего просмотра и свободной ветви.
     * @param array $question Виджет, который должен оставаться доступен для ввода.
     * @return int Версия работы из ответа Fragment.
     */
    private function variant_form_version(array $request, array $question): int {
        global $CFG;
        require_once($CFG->dirroot . '/lib/external/externallib.php');
        $pair = $request['freechoices'][0];
        $choices = [['blockid' => (string) $pair['blockid'], 'branchid' => (string) $pair['branchid']]];
        $args = [
            'page' => $request['page'], 'contentid' => (string) $request['contentid'], 'ownerid' => (string) $request['ownerid'],
            'viewnonce' => $request['viewnonce'], 'managedchoices' => '[]',
            'freechoices' => json_encode($choices, JSON_THROW_ON_ERROR),
        ];
        $params = [];
        foreach ($args as $name => $value) {
            $params[] = ['name' => $name, 'value' => $value];
        }
        $context = context_module::instance($this->cmid);
        $html = \core_external::get_fragment('mod_smoothlingua', 'work_variant', $context->id, $params)['html'];
        self::assertStringContainsString('data-sl-work-response', $html);
        self::assertStringContainsString('data-sl-node-source="' . $question['sourceid'] . '"', $html);
        self::assertStringContainsString('data-sl-field', $html);
        self::assertStringContainsString('data-sl-work-action="submit"', $html);
        $versionmarker = '/data-sl-work-owner="' . $request['ownerid'] . '"\s+data-sl-work-version="([0-9]+)"/';
        self::assertSame(1, preg_match($versionmarker, $html, $marker));
        return (int) $marker[1];
    }

    /** Старая операция подтверждается после смены публикации и исчезновения её сеанса. */
    public function test_durable_retry_does_not_read_republished_answer_key(): void {
        global $DB;
        $question = $this->question('republished', 'old');
        $request = $this->request($question, [$this->answer($question, 'old')]);
        $accepted = $this->execute($request);
        $this->assert_checked($accepted, 1, 1);
        $this->publish(2);
        $broken = $this->question('republished', null);
        $DB->set_field('smoothlingua_nodecontent', 'checkable', 1, ['id' => $broken['placementid']]);
        $this->setUser($this->learner);

        $this->assert_safe_replay($accepted, $this->execute($request));
        self::assertSame(1, $DB->count_records('smoothlingua_attempt', ['nodeid' => $question['nodeid']]));
        self::assertSame(1, (int) $this->attempt($accepted)->contentversion);
    }

    /** Сверяет стабильную причину конфликта до её отображения в HTTP. */
    private function assert_conflict(string $reason, array $request): void {
        try {
            $error = $this->execute($request);
        } catch (moodle_exception $exception) {
            self::assertSame($reason, $exception->errorcode);
            return;
        }
        self::assertSame('error', $error['state']);
        self::assertSame('conflict', $error['kind']);
        self::assertSame($reason, $error['reason']);
        self::assertFalse($error['retryable']);
    }

    /** Подтверждение устаревшего просмотра выдаёт только ID своей сдачи и актуальный вход. */
    private function assert_safe_replay(array $accepted, array $replay): void {
        self::assertSame('replayed', $replay['state']);
        self::assertSame($accepted['attemptid'], $replay['attemptid']);
        self::assertNull($replay['workversion']);
        self::assertSame([], $replay['actions']);
        self::assertNull($replay['outcome']);
        self::assertNull($replay['cardhtml']);
        self::assertNull($replay['navigation']);
        self::assertNotEmpty($replay['refreshurl']);
    }

    /** После переезда ноды восстановленный ответ принадлежит самому учащемуся и прежнему эталону. */
    public function test_history_follows_stable_source_id_and_own_answer(): void {
        $sourceid = '17';
        $former = $this->node('retired-owner', 'task');
        $formertitle = 'Private previous owner';
        $this->text($former, $formertitle, 'title');
        $original = $this->question($sourceid, 'previous', $former);
        $old = $this->execute($this->request($former, [$this->answer($original, 'previous')]));
        $this->assert_checked($old, 1, 1);

        $this->publish(2);
        $current = $this->node('new-owner', 'task');
        $currentkey = $this->author_key($current);
        $decoy = $this->question('18', 'current', $current);
        $moved = $this->question($sourceid, 'current', $current);
        self::assertSame($original['nodeid'], $moved['nodeid']);
        self::assertNotSame($original['placementid'], $moved['placementid']);
        self::assertNotSame($original['nodeid'], $decoy['nodeid']);

        $this->setUser($this->enrolled_student());
        $other = $this->execute($this->request($current, [$this->answer($moved, 'current')]));
        $this->assert_checked($other, 1, 2);
        $this->setUser($this->learner);
        $this->assert_moved_history($sourceid, $currentkey, $formertitle);

        $new = $this->execute($this->request($current, [$this->answer($moved, 'previous')]));
        $this->assert_checked($new, 0, 2);
        $this->assert_checked_response($old, $original, 1);
        $this->assert_checked_response($new, $moved, 0);
        self::assertSame(2, (int) $this->attempt($new)->contentversion);
    }

    /** Закрытый прежний владелец не выдаёт контекст и не подтверждает сдачу текущей работы. */
    private function assert_moved_history(string $sourceid, array $currentkey, string $formertitle): void {
        $view = $this->read();
        $owner = $view->page(self::PAGE)['nodes'][0];
        $children = array_column($owner['nodes'], null, 'sourceid');
        self::assertFalse($owner['completed']);
        self::assertNull($view->card($currentkey['sourceid']));
        self::assertSame([], $children['18']['work']['values'] ?? []);
        self::assertSame($sourceid, $children[$sourceid]['sourceid']);
        $work = $children[$sourceid]['work'];
        self::assertSame('previous', $work['values'][0]['textvalue']);
        self::assertSame(1, $work['result']['correctunits']);
        self::assertSame(1, $work['result']['totalunits']);
        self::assertNull($work['historicalwork']['ownerlabel'] ?? null);
        self::assertNull($work['historicalwork']['attemptid'] ?? null);
        self::assertStringNotContainsString($formertitle, json_encode($work, JSON_THROW_ON_ERROR));
    }

    /** Читает точный счёт одной проверенной ноды из конкретной итоговой попытки. */
    private function assert_checked_response(array $result, array $question, int $correct): void {
        $response = $this->response($this->attempt($result), $question);
        self::assertSame([$correct, 1], [(int) $response->correctunits, (int) $response->totalunits]);
    }

    /** Сброс убирает похвалу из открытой карточки, а новый GET восстанавливает последнюю сдачу. */
    public function test_perfect_result_follows_redo_and_fresh_work(): void {
        global $DB;

        $owner = $this->node('repeat-scored', 'task');
        $widget = $this->question('scored-answer', 'yes', $owner);
        self::assertCount(0, $this->fresh_lesson_dom()->query('//*[@data-sl-work-perfect]'));
        $request = $this->request($owner, [$this->answer($widget, 'yes')]);
        $accepted = $this->execute($request);
        $this->assert_checked($accepted, 1, 1);
        $this->assert_saved_perfect_result($this->action_card($request, $accepted), $owner['nodeid'], true);

        $rejected = $this->next_request($request, $accepted, 'redo');
        $rejected['workversion'] = $request['workversion'];
        $this->assert_conflict('workchanged', $rejected);
        $this->assert_saved_perfect_result($this->action_card($request, $accepted), $owner['nodeid'], true);
        $redo = $this->next_request($request, $accepted, 'redo');
        $reset = $this->execute($redo);
        self::assertSame('accepted', $reset['state']);
        $editing = $this->action_card($redo, $reset);
        self::assertCount(0, $editing->query('//*[@data-sl-work-perfect or @data-sl-work-result]'));
        self::assertCount(1, $editing->query('//button[@data-sl-work-action="submit"]'));
        $this->assert_saved_perfect_result($this->fresh_lesson_dom(), $owner['nodeid'], true);

        $new = $this->next_request($redo, $reset, 'submit', [$this->answer($widget, 'no')]);
        $incorrect = $this->execute($new);
        $this->assert_checked($incorrect, 0, 1);
        self::assertNotSame($accepted['attemptid'], $incorrect['attemptid']);
        $this->assert_saved_perfect_result($this->action_card($new, $incorrect), $owner['nodeid'], false);
        $row = $this->response($this->attempt($incorrect), $widget);
        $DB->update_record('smoothlingua_response', ['id' => $row->id, 'correctunits' => 24999, 'totalunits' => 25000]);
        $reopened = $this->fresh_lesson_dom();
        $this->assert_saved_perfect_result($reopened, $owner['nodeid'], false);
        $score = $reopened->query("//*[@data-sl-work-result][contains(., '24999 of 25000 correct (100.00%)')]");
        self::assertGreaterThan(0, $score->length);
    }

    /** Закреплённая вкладка с другой попыткой не заимствует итог нового подтверждённого ответа. */
    public function test_perfect_result_requires_the_attempt_of_the_open_view(): void {
        global $PAGE;

        $owner = $this->node('anchored-score', 'task');
        $widget = $this->question('anchored-answer', 'yes', $owner);
        $incorrect = $this->execute($this->request($owner, [$this->answer($widget, 'no')]));
        $this->assert_checked($incorrect, 0, 1);
        $stale = $this->request($owner, []);
        $redo = $this->request($owner, []);
        $redo['operation'] = 'redo';
        $reset = $this->execute($redo);
        self::assertSame('accepted', $reset['state']);
        $latest = $this->execute($this->next_request($redo, $reset, 'submit', [$this->answer($widget, 'yes')]));
        $this->assert_checked($latest, 1, 1);
        $incorrectid = (int) $incorrect['attemptid'];
        $latestid = (int) $latest['attemptid'];
        self::assertGreaterThan(0, $incorrectid);
        self::assertGreaterThan(0, $latestid);
        self::assertNotSame($incorrectid, $latestid);
        $this->assert_saved_perfect_result($this->fresh_lesson_dom(), $owner['nodeid'], true);

        $view = $this->read()->work_variant_page($stale)['nodes'][0];
        self::assertSame($owner['nodeid'], $view['nodeid']);
        self::assertSame($incorrectid, $view['workstate']['attemptid']);
        self::assertNull($view['workstate']['outcome']);
        $cm = $PAGE->cm;
        $html = page_view::prepare_work_variant($cm, $cm->context, (int) $this->learner->id, $stale);
        $this->assert_saved_perfect_result($this->card_dom($html), $owner['nodeid'], false);
    }

    /** Открывает новый интерактивный снимок тем же путём, что GET страницы. */
    private function fresh_lesson_dom(): DOMXPath {
        global $PAGE;

        $userid = (int) $this->learner->id;
        $cm = $this->review_cm($userid);
        $PAGE->set_cm($cm, $this->course);
        $PAGE->set_url('/mod/smoothlingua/view.php', ['id' => $this->cmid]);
        $route = page_view::parse_request(['pageid' => self::PAGE]);
        $prepared = page_view::prepare($cm, $cm->context, $userid, $route, openview: true);
        $output = $PAGE->get_renderer('core');
        $context = lesson::export($output, $this->cmid, course_get_url($this->course), $prepared, [
            'hidecompleted' => false, 'autoexpand' => false, 'expandmedia' => false, 'subtitles' => false,
            'editable' => true, 'navigation' => 'contents',
        ]);
        return $this->card_dom($output->render_from_template('mod_smoothlingua/lesson', $context));
    }

    /** Сопоставляет индикатор с выданной кнопкой того же владельца. */
    private function assert_saved_perfect_result(DOMXPath $dom, int $owner, bool $expected): void {
        $button = "//*[@data-sl-work-owner='$owner']//*[@data-sl-work-slot]//button[@data-sl-work-action='redo']";
        self::assertCount(1, $dom->query($button));
        self::assertCount((int) $expected, $dom->query('//*[@data-sl-work-perfect]'));
        if ($expected) {
            $praise = $dom->query("$button/following-sibling::*[1][@data-sl-work-perfect]");
            self::assertCount(1, $praise);
            self::assertSame('Well done!', trim($praise->item(0)->textContent));
        }
    }

    /** Сдача без оценки читается с пустыми метаданными, новая сдача сохраняет явные нулевые счётчики. */
    public function test_unscored_attempt_with_null_metadata_and_new_unchecked_submission(): void {
        global $DB;
        $widget = $this->question('free-history', null);
        [$historical, $response] = $this->create_unscored_attempt($widget);
        foreach (['submissionkey', 'submissionhash', 'contentversion', 'steps'] as $name) {
            self::assertNull($historical->{$name}, $name);
        }
        foreach (['correctunits', 'totalunits', 'timechecked', 'feedback'] as $name) {
            self::assertNull($response->{$name}, $name);
        }
        $unscored = $this->read()->page(self::PAGE)['nodes'][0]['work'];
        self::assertNull($unscored['result']);
        self::assertSame('prior', $unscored['values'][0]['textvalue']);

        $redo = $this->request($widget, []);
        $redo['operation'] = 'redo';
        $reset = $this->execute($redo);
        self::assertSame('accepted', $reset['state']);
        $new = $this->execute($this->next_request($redo, $reset, 'submit', [$this->answer($widget, 'next')]));
        self::assertSame('accepted', $new['state']);
        self::assertSame('nocheck', $new['outcome']['state']);
        self::assertSame(0, $new['outcome']['correctunits']);
        self::assertSame(0, $new['outcome']['totalunits']);
        self::assertArrayNotHasKey('percent', $new['outcome']);
        $attempt = $this->attempt($new);
        self::assertSame(1, (int) $attempt->iscomplete);
        self::assertSame(6, (int) $attempt->attemptno);
        $fresh = $this->response($attempt, $widget);
        self::assertNotNull($fresh->correctunits);
        self::assertNotNull($fresh->totalunits);
        self::assertSame([0, 0, null], [(int) $fresh->correctunits, (int) $fresh->totalunits, $fresh->timechecked]);
        self::assertEquals($response, $DB->get_record('smoothlingua_response', ['id' => $response->id], '*', MUST_EXIST));
    }

    /**
     * Создаёт сдачу без оценки и черновик с более высоким номером попытки.
     *
     * @return array{stdClass,stdClass} Строки сдачи и ответа со значениями по умолчанию XMLDB.
     */
    private function create_unscored_attempt(array $widget): array {
        global $DB;
        $owner = ['nodeid' => $widget['nodeid'], 'userid' => $this->learner->id, 'timecreated' => 1, 'timemodified' => 1];
        $id = $DB->insert_record('smoothlingua_attempt', $owner + [
            'attemptno' => 2, 'timesubmitted' => 1, 'iscomplete' => 1, 'ispeerreviewed' => 1,
        ]);
        $DB->insert_record('smoothlingua_attempt', $owner + ['attemptno' => 5]);
        $attempt = $this->attempt(['attemptid' => $id]);
        $responseid = $DB->insert_record('smoothlingua_response', [
            'attemptid' => $id, 'nodeid' => $widget['nodeid'], 'inputkind' => 'question',
            'timecreated' => 1, 'timemodified' => 1,
        ]);
        $DB->insert_record('smoothlingua_responsevalue', [
            'responseid' => $responseid, 'sortindex' => 1, 'inputindex' => 1, 'textvalue' => text_storage::encode('prior'),
        ]);
        return [$attempt, $this->response($attempt, $widget)];
    }

    /** Ручная отметка не изменяет исходные счётчики и не даёт Completed при ровно половине. */
    public function test_teacher_confirmation_preserves_scores_and_exact_history_across_publication(): void {
        $teacher = $this->review_teacher();
        $this->set_review_mode($teacher, true, false);
        $task = $this->node('mixed-review', 'task');
        $this->text($task, 'Original exercise title', 'title');
        $first = $this->question('mixed-one', 'one', $task);
        $second = $this->question('mixed-two', 'two', $task);
        $third = $this->question('mixed-three', 'three', $task);
        $fourth = $this->question('mixed-four', 'four', $task);
        $manual = $this->question('mixed-free', null, $task);
        $blank = $this->question('mixed-blank', null, $task);
        $manualinput = 'My original written answer.';
        $inputs = [$this->answer($first, 'one'), $this->answer($second, 'two'), $this->answer($manual, $manualinput)];
        $request = $this->request($task, $inputs);
        $half = $this->execute($request);
        $this->assert_checked($half, 2, 4);
        $old = (int) $half['attemptid'];
        self::assertSame(50.0, $half['outcome']['percent']);
        $this->assert_review_mark($old, 0, 0);
        $workid = $this->admit_review($old);
        $this->confirm_teacher($teacher, $workid, 'Original feedback.');
        $this->assert_review_mark($old, 0, 1);
        self::assertSame(COMPLETION_INCOMPLETE, $this->activity_completion());

        $redo = $this->request($task, []);
        $redo['operation'] = 'redo';
        $draft = $this->execute($redo);
        self::assertSame('accepted', $draft['state']);
        $above = $this->execute($this->next_request($redo, $draft, 'submit', [
            ...$inputs, $this->answer($third, 'three'), $this->answer($blank, ''),
        ]));
        $this->assert_checked($above, 3, 4);
        $new = (int) $above['attemptid'];
        $this->assert_review_mark($new, 1, 0);
        self::assertSame(COMPLETION_COMPLETE, $this->activity_completion());
        self::assertNotSame($workid, $this->admit_review($new));
        self::assertSame('stale', intake::accept_attempt($old)['status']);

        $this->publish(2);
        $current = $this->node('mixed-review', 'task');
        $this->text($current, 'New publication title', 'title');
        $this->question('different-question', null, $current);
        $this->assert_original_history($old, $workid, $manualinput);
        self::assertSame([0, 1], [(int) $this->response($this->attempt($half), $fourth)->correctunits,
            (int) $this->response($this->attempt($half), $fourth)->totalunits]);
    }

    /** Автоматические ответы, подтверждение действия и пропуски не создают очередь. */
    public function test_automatic_blank_and_action_only_finals_create_no_review(): void {
        global $DB;
        $teacher = $this->review_teacher();
        $this->set_review_mode($teacher, true, false);
        $automatic = $this->question('only-automatic', 'expected');
        $blank = $this->question('only-blank', null);
        $noinput = $this->execute($this->request($blank, []));
        self::assertSame(['error', 'emptyinput'], [$noinput['state'], $noinput['reason']]);
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['nodeid' => $blank['nodeid']]));

        $mixed = $this->node('automatic-with-unused-manual-field', 'task');
        $graded = $this->question('graded', 'correct', $mixed);
        $this->question('unused-manual', null, $mixed);
        $action = $this->node('action-only', 'task');
        $this->text($this->node('action-instruction', 'text', $action), 'Read and select Done.');
        $cases = [
            [$automatic, [$this->answer($automatic, 'incorrect')]],
            [$mixed, [$this->answer($graded, 'correct')]],
            [$action, []],
        ];
        foreach ($cases as [$owner, $input]) {
            $final = $this->execute($this->request($owner, $input));
            self::assertSame('accepted', $final['state'], $owner['sourceid']);
            $attemptid = (int) $final['attemptid'];
            self::assertGreaterThan(0, $attemptid);
            self::assertSame(['status' => 'inapplicable', 'reviewid' => null], intake::accept_attempt($attemptid));
            self::assertNotNull($this->attempt($final)->reviewsnapshot);
            $cm = $this->review_cm((int) $this->learner->id);
            $result = result::for_attempt($cm, (int) $this->learner->id, $attemptid);
            self::assertSame('none', $result['state']);
            self::assertNull($result['workid']);
        }
        self::assertSame(0, $DB->count_records('smoothlingua_reviewwork', ['cmid' => $this->cmid]));
    }

    /** Отключение отделяет старые и новые принятые попытки даже при задержке задач. */
    public function test_delayed_intake_cannot_reopen_an_old_or_disabled_epoch(): void {
        $teacher = $this->review_teacher();
        $this->set_review_mode($teacher, true, false);
        $epoch = course_settings::epoch((int) $this->course->id);
        self::assertGreaterThan(0, $epoch);
        $live = $this->question('already-in-queue', null);
        $delayed = $this->question('waiting-for-worker', null);
        $off = $this->question('sent-without-review', null);
        $fresh = $this->question('fresh-epoch', null);
        $old = $this->accept_unchecked($live);
        $workid = $this->admit_review($old);
        $queued = $this->accept_before_review_worker($delayed);
        self::assertSame($epoch, (int) $this->attempt(['attemptid' => $queued])->reviewepoch);
        $this->assert_attempt_task($queued);

        $this->set_review_mode($teacher, false, true);
        $noepoch = $this->accept_unchecked($off);
        self::assertSame(0, (int) $this->attempt(['attemptid' => $noepoch])->reviewepoch);
        $this->set_review_mode($teacher, true, false);
        $currentepoch = course_settings::epoch((int) $this->course->id);
        self::assertGreaterThan($epoch, $currentepoch);
        $this->setUser($teacher);
        self::assertNull(access::for_source($this->review_cm($teacher), $teacher, $workid, 'teacher', $old));
        $this->setUser($this->learner);
        $this->assert_author_closed($old, $workid);
        $this->assert_late_task_cannot_admit($queued);
        $this->assert_late_task_cannot_admit($noepoch);

        $attemptid = $this->accept_unchecked($fresh);
        self::assertSame($currentepoch, (int) $this->attempt(['attemptid' => $attemptid])->reviewepoch);
        $this->assert_attempt_task($attemptid);
        $this->execute_review_task($attemptid);
        self::assertNotSame($workid, $this->admit_review($attemptid));
    }

    /** Пробный финал и Redo одного преподавателя не наследуют его учебную сдачу или проверку. */
    public function test_finalized_staff_preview_is_isolated_from_own_learner_result_and_redo(): void {
        global $DB;

        $reviewer = $this->review_teacher();
        $author = $this->review_teacher();
        $this->set_review_mode($reviewer, true, false);
        $task = $this->node('preview-owner', 'task');
        $key = $this->author_key($task);
        $first = $this->question('preview-first', 'learner one', $task);
        $second = $this->question('preview-second', 'learner two', $task);
        $written = $this->question('preview-written', null, $task);
        $inputs = [$this->answer($first, 'learner one'), $this->answer($second, 'learner two'),
            $this->answer($written, 'Original text for review')];
        [$attemptid, $reviewid] = $this->accept_switched_learner_work($author, $reviewer, $task, $inputs);
        $learnerattempt = $this->attempt(['attemptid' => $attemptid]);

        $this->setUser($author);
        self::assertSame('preview', $this->read()->action_mode());
        $request = $this->staff_preview_request($task, [
            $this->answer($first, 'preview wrong one'), $this->answer($second, 'preview wrong two'),
        ]);
        $preview = $this->execute($request);
        $this->assert_checked($preview, 0, 2);
        self::assertNull($preview['attemptid']);
        $this->assert_preview_redo($request, $preview, $key);
        self::assertCount(1, $DB->get_records('smoothlingua_attempt', ['nodeid' => $task['nodeid'], 'userid' => $author]));
        self::assertEquals($learnerattempt, $this->attempt(['attemptid' => $attemptid]));
        $this->assert_switched_learner_history($author, $attemptid, $reviewid);
    }

    /** Сдаёт работу после настоящего переключения роли Moodle и подтверждает её независимым преподавателем. */
    private function accept_switched_learner_work(int $author, int $reviewer, array $task, array $inputs): array {
        global $DB;

        $this->setUser($author);
        $coursecontext = context_course::instance($this->course->id);
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        role_switch($studentrole, $coursecontext);
        try {
            self::assertSame('learner', $this->read()->action_mode());
            $accepted = $this->execute($this->request($task, $inputs));
            $this->assert_checked($accepted, 2, 2);
            $attemptid = (int) $accepted['attemptid'];
        } finally {
            role_switch(0, $coursecontext);
        }
        $reviewid = $this->admit_review($attemptid);
        $this->confirm_teacher($reviewer, $reviewid, 'Teacher feedback for the learner submission.');
        $this->assert_review_mark($attemptid, 1, 1);
        return [$attemptid, $reviewid];
    }

    /** Строит запрос от выданного просмотра, включая принятую навигацию. */
    private function staff_preview_request(array $task, array $inputs): array {
        global $USER;

        $cm = $this->review_cm((int) $USER->id);
        $route = page_view::parse_request(['pageid' => self::PAGE]);
        $view = page_view::prepare($cm, $cm->context, (int) $USER->id, $route, openview: true);
        self::assertIsString($view['viewnonce']);
        return [
            'operation' => 'submit', 'page' => $view['page']['locator'], 'contentid' => $this->contentid,
            'ownerid' => $task['nodeid'], 'managedchoices' => [], 'freechoices' => [], 'viewnonce' => $view['viewnonce'],
            'workversion' => 0, 'requestid' => bin2hex(random_bytes(16)), 'input' => $inputs,
        ];
    }

    /** Сравнивает HTML пробного финала и сброса, права на ключи и новый просмотр. */
    private function assert_preview_redo(array $request, array $preview, array $key): void {
        $final = $this->action_card($request, $preview);
        $card = "//*[@data-sl-work-owner='{$request['ownerid']}']";
        $result = $final->query("$card//*[@data-sl-work-result][1]")->item(0);
        self::assertNotNull($result);
        self::assertSame(lesson::result_text(['correctunits' => 0, 'totalunits' => 2]), $result->textContent);
        self::assertCount(2, $final->query("$card//*[@data-sl-work-mark]"));
        self::assertCount(2, $final->query("$card//*[@data-sl-work-mark][normalize-space()='Incorrect']"));
        self::assertCount(2, $final->query("$card//input[@readonly and starts-with(@value, 'preview wrong ')]"));
        self::assertCount(0, $final->query("$card//*[@data-sl-work-history]"));
        self::assertCount(0, $final->query("$card//a[contains(@href, '/mod/smoothlingua/export.php')]"));
        $body = $final->query($card)->item(0)->textContent;
        self::assertStringNotContainsString(get_string('playerteacherreviewed', 'mod_smoothlingua'), $body);
        self::assertStringNotContainsString('Teacher feedback for the learner submission.', $body);
        self::assertNotNull($this->viewed($request)->card($key['sourceid']));

        $redo = $this->next_request($request, $preview, 'redo');
        $reset = $this->execute($redo);
        self::assertSame('accepted', $reset['state']);
        $editing = $this->action_card($redo, $reset);
        self::assertCount(0, $editing->query("$card//*[@data-sl-work-result or @data-sl-work-mark]"));
        self::assertCount(0, $editing->query("$card//input[starts-with(@value, 'preview wrong ')]"));
        self::assertNull($this->viewed($redo)->card($key['sourceid']));
        $fresh = $this->staff_preview_request(['nodeid' => $request['ownerid']], []);
        self::assertNotSame($redo['viewnonce'], $fresh['viewnonce']);
        self::assertNull($this->viewed($fresh)->card($key['sourceid']));
        $this->assert_preview_cannot_export($fresh);
    }

    /** Без учебного режима прямой запрос экспорта отклоняется даже с выданным ключом. */
    private function assert_preview_cannot_export(array $request): void {
        global $USER;

        $cm = $this->review_cm((int) $USER->id);
        try {
            page_view::prepare_export(
                $cm, $cm->context, (int) $USER->id, $request['page'], $request['viewnonce'], $request['ownerid'], [],
            );
            self::fail('Staff preview unexpectedly exported answers');
        } catch (moodle_exception $exception) {
            self::assertSame('accessdenied', $exception->errorcode);
        }
    }

    /** Получает ту же отрисованную карточку, которую возвращает проверка задания. */
    private function action_card(array $request, array $result): DOMXPath {
        global $PAGE, $USER;

        $PAGE->set_cm($this->review_cm((int) $USER->id), $this->course);
        $PAGE->set_url('/mod/smoothlingua/check.php', ['id' => $this->cmid]);
        $response = page_view::action_response($this->read(), $request, $result, 'contents');
        self::assertIsString($response['cardhtml']);
        return $this->card_dom($response['cardhtml']);
    }

    /** Считывает HTML страницы или карточки как штатный DOM. */
    private function card_dom(string $html): DOMXPath {
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING));
        return new DOMXPath($document);
    }

    /** Повторное переключение к роли учащегося возвращает прежние ответы и решение о ручной проверке. */
    private function assert_switched_learner_history(int $author, int $attemptid, int $reviewid): void {
        global $DB;

        $coursecontext = context_course::instance($this->course->id);
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        role_switch($studentrole, $coursecontext);
        try {
            $cm = $this->review_cm($author);
            $history = work::read_history_attempt($cm, $author, $attemptid);
            self::assertNotNull($history);
            $values = array_merge(...array_column($history['answers'], 'values'));
            self::assertSame(['learner one', 'learner two', 'Original text for review'], array_column($values, 'textvalue'));
            $detail = result::for_attempt($cm, $author, $attemptid, $reviewid);
            self::assertSame('reviewed', $detail['stages']['teacher']['state']);
        } finally {
            role_switch(0, $coursecontext);
        }
    }

    /** Создаёт штатное преподавательское зачисление для ручной очереди. */
    private function review_teacher(): int {
        $generator = $this->getDataGenerator();
        $teacher = (int) $generator->create_user()->id;
        self::assertTrue($generator->enrol_user($teacher, $this->course->id, 'editingteacher'));
        return $teacher;
    }

    /** Меняет только учительский режим через сравнение настроек курса. */
    private function set_review_mode(int $teacher, bool $enable, bool $expected): void {
        $this->setUser($teacher);
        self::assertTrue(course_settings::save((int) $this->course->id, false, $enable, $teacher, [
            'peerreviewenabled' => false, 'teacherreviewenabled' => $expected,
        ]));
        $this->setUser($this->learner);
    }

    /** Читает элемент от лица реального участника курса. */
    private function review_cm(int $userid): \cm_info {
        return get_fast_modinfo($this->course->id, $userid)->get_cm($this->cmid);
    }

    /** Возвращает версию, доказанную для маршрутизации штатным приёмом. */
    private function admit_review(int $attemptid): int {
        $accepted = intake::accept_attempt($attemptid);
        self::assertContains($accepted['status'], ['accepted', 'replayed']);
        self::assertIsInt($accepted['reviewid']);
        return $accepted['reviewid'];
    }

    /** Сверяет независимые проекции учебного и ручного завершения. */
    private function assert_review_mark(int $attemptid, int $completed, int $teacher): void {
        $actual = $this->attempt(['attemptid' => $attemptid]);
        self::assertSame([$completed, 0, $teacher], [
            (int) $actual->iscomplete, (int) $actual->ispeerreviewed, (int) $actual->isteacherreviewed,
        ]);
    }

    /** Подтверждает общую учительскую позицию с её настоящим ключом. */
    private function confirm_teacher(int $teacher, int $reviewid, string $comment): void {
        $this->setUser($teacher);
        $cm = $this->review_cm($teacher);
        $detail = result::for_review($cm, $teacher, $reviewid, 'teacher');
        self::assertNotNull($detail);
        self::assertSame('accepted', confirmation::confirm(
            $cm, $teacher, $reviewid, 'teacher', $comment, $detail['operationkey'],
        )['status']);
        $this->setUser($this->learner);
    }

    /** Читает старую версию работы по её точному идентификатору после смены публикации. */
    private function assert_original_history(int $attemptid, int $workid, string $answer): void {
        $author = (int) $this->learner->id;
        $cm = $this->review_cm($author);
        $result = result::for_attempt($cm, $author, $attemptid, $workid);
        self::assertSame('superseded', $result['state']);
        self::assertSame('reviewed', $result['stages']['teacher']['state']);
        self::assertSame(['Original feedback.'], array_column($result['stages']['teacher']['confirmations'], 'comment'));
        $history = work::read_history_attempt($cm, $author, $attemptid);
        self::assertNotNull($history);
        $answers = array_merge(...array_column($history['answers'], 'values'));
        self::assertContains($answer, array_column($answers, 'textvalue'));

        $saved = iterator_to_array(review_snapshot::display($attemptid), preserve_keys: false);
        $encoded = json_encode($saved, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Original exercise title', $encoded);
        self::assertStringContainsString('Question mixed-blank', $encoded);
        self::assertStringNotContainsString('New publication title', $encoded);
    }

    /** Сохраняет непустой ответ без автопроверки. */
    private function accept_unchecked(array $question): int {
        $request = $this->request($question, [$this->answer($question, 'Saved answer.')]);
        $accepted = $this->execute($request);
        self::assertSame('accepted', $accepted['state']);
        $replayed = $this->execute($request);
        self::assertSame(['replayed', $accepted['attemptid']], [$replayed['state'], $replayed['attemptid']]);
        $attemptid = (int) $accepted['attemptid'];
        self::assertGreaterThan(0, $attemptid);
        return $attemptid;
    }

    /** Завершает внешний коммит после принятого источника, оставляя обработку нативной задаче. */
    private function accept_before_review_worker(array $question): int {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            $attemptid = $this->accept_unchecked($question);
            $transaction->allow_commit();
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
        self::assertFalse($DB->record_exists('smoothlingua_reviewattempt', ['attemptid' => $attemptid]));
        return $attemptid;
    }

    /** Убеждается, что приём сохранил единственное задание с каноническими аргументами. */
    private function assert_attempt_task(int $attemptid): void {
        global $DB;
        $rows = $DB->get_records('task_adhoc', ['classname' => '\\' . process_review_source::class]);
        $signals = [];
        foreach ($rows as $row) {
            $data = json_decode($row->customdata, true, flags: JSON_THROW_ON_ERROR);
            if (($data['attemptid'] ?? null) === $attemptid) {
                $signals[] = $data;
            }
        }
        self::assertSame([['attemptid' => $attemptid]], $signals);
    }

    /** Выполняет повторяемый источник задачи без учебной Moodle-сессии. */
    private function execute_review_task(int $attemptid): void {
        $this->setUser(0);
        $task = new process_review_source();
        $task->set_custom_data(['attemptid' => $attemptid]);
        $task->execute();
        $this->setUser($this->learner);
    }

    /** Предъявляет старый источник после повторного включения и проверяет отсутствие связи. */
    private function assert_late_task_cannot_admit(int $attemptid): void {
        global $DB;
        $this->execute_review_task($attemptid);
        self::assertFalse($DB->record_exists('smoothlingua_reviewattempt', ['attemptid' => $attemptid]));
        self::assertNotNull($this->attempt(['attemptid' => $attemptid])->timesubmitted);
    }

    /** Проверяет немедленное закрытие в проекции автора до фоновой сверки. */
    private function assert_author_closed(int $attemptid, int $workid): void {
        $author = (int) $this->learner->id;
        $result = result::for_attempt($this->review_cm($author), $author, $attemptid);
        self::assertSame($workid, $result['workid']);
        self::assertSame('closed', $result['state']);
        self::assertSame('review_disabled', $result['reason']);
    }
}
