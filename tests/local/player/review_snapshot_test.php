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
use core\lock\lock;
use core\lock\lock_config;
use Exception;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\content\cleanup;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\review\access;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\intake;
use mod_smoothlingua\local\review\queue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Проверяет неизменяемый источник принятого упражнения и точный формат частей.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(review_snapshot::class)]
final class review_snapshot_test extends advanced_testcase {
    use assignment_fixture;

    /** Верхняя граница одной части в байтах. */
    private const int PART_BYTES = 1_048_576;

    /** Канонические параметры JSON снимка. */
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** Смешанная сдача сохраняет исходное упражнение после смены и удаления публикации. */
    public function test_exact_saved_exercise_survives_removed_publication(): void {
        $this->resetAfterTest();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->create_assignment_activity(NOGROUPS);
        [$student] = $this->assignment_users(1);
        $original = $this->publish_mixed_exercise('Исходная');
        $oldcontentid = $this->contentid;
        $this->setUser($student);
        $request = $this->request($student, $original['exercise'], [
            self::answer('checked', 'correct'),
            self::answer('manual', "Ответ/一\n☀"),
        ]);
        $accepted = $this->execute($student, $request);
        self::assertSame('accepted', $accepted['state']);
        self::assertSame([1, 2, 50.0], [
            $accepted['outcome']['correctunits'], $accepted['outcome']['totalunits'], $accepted['outcome']['percent'],
        ]);
        $attemptid = (int) $accepted['attemptid'];
        self::assertGreaterThan(0, $attemptid);
        [$descriptor, $parts] = $this->assert_stored_snapshot($attemptid);
        $this->assert_original_records($parts);
        $this->assert_saved_responses($attemptid, $original);

        $this->publish_mixed_exercise('Обновлённая', 2);
        $this->remove_revision($oldcontentid);
        $this->setUser($student);

        $history = work::read_history_attempt($this->assignment_cm(), $student, $attemptid);
        self::assertNotNull($history);
        self::assertSame($attemptid, $history['attemptid']);
        self::assertFalse($history['complete']);
        $this->assert_original_display($attemptid);
        $replay = $this->execute($student, $request);
        self::assertSame('replayed', $replay['state']);
        self::assertSame($attemptid, (int) $replay['attemptid']);
        self::assertSame([$descriptor, $parts], $this->assert_stored_snapshot($attemptid));
    }

    /** Принимает упражнение с обычными строками, чей снимок превышает четыре MiB. */
    public function test_final_submission_remains_accepted_above_four_mib(): void {
        $this->resetAfterTest();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->create_assignment_activity(NOGROUPS);
        [$student] = $this->assignment_users(1);
        $nodes = [['large-exercise', 'task', null], ['large-answer', 'question', 'large-exercise']];
        for ($index = 0; $index < 35; $index++) {
            $nodes[] = ['material-' . $index, 'text', 'large-exercise', null, str_repeat('🦊', 31_250) . $index];
        }
        $published = $this->publish_assignment_revision($nodes);
        $this->insert_body($published['large-answer'], 'Large exercise question');
        $this->setUser($student);
        $request = $this->request($student, $published['large-exercise'], [self::answer('large-answer', 'Saved value')]);
        $accepted = $this->execute($student, $request);

        self::assertSame('accepted', $accepted['state']);
        self::assertGreaterThan(0, (int) $accepted['attemptid']);
        [$descriptor, $parts] = $this->assert_stored_snapshot((int) $accepted['attemptid']);
        self::assertCount(5, $parts);
        self::assertGreaterThan(4 * self::PART_BYTES, json_decode($descriptor, true, flags: JSON_THROW_ON_ERROR)['bytecount']);
        $validated = review_snapshot::validate($descriptor, $parts);
        self::assertSame('large-exercise', $validated['owner']['sourceid']);
        self::assertSame([], $validated['files']);
    }

    /** Пакетное чтение сохраняет заголовки шагов и порядок материалов между ними. */
    public function test_stepped_snapshot_keeps_author_order_across_batches(): void {
        global $DB;

        $this->resetAfterTest();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->create_assignment_activity(NOGROUPS);
        [$student] = $this->assignment_users(1);
        $materials = array_map(static fn(int $index): string => 'material-' . $index, range(1, 9));
        $nodes = $this->publish_assignment_revision([
            ['exercise', 'task', null, null, 'Exercise'], ['intro', 'text', 'exercise'],
            ['first', 'step', 'exercise', null, 'First section'], ['first-field', 'question', 'first'],
            ...array_map(static fn(string $id): array => [$id, 'text', 'first'], $materials),
            ['bridge', 'text', 'exercise'], ['second', 'step', 'exercise', null, 'Second section'],
            ['second-field', 'question', 'second'], ['tail', 'text', 'exercise'],
        ]);
        $DB->set_field('smoothlingua_nodecontent', 'stepped', 1, ['contentid' => $this->contentid, 'nodeid' => $nodes['exercise']]);
        $this->insert_body($nodes['first-field'], 'First question', 'one');
        $this->insert_body($nodes['second-field'], 'Second question', 'two');
        $this->setUser($student);
        $request = $this->request($student, $nodes['exercise'], [self::answer('first-field', 'one')]);
        $request = array_replace($request, ['operation' => 'check', 'stepid' => $nodes['first']]);
        $first = $this->execute($student, $request);
        self::assertSame((string) $nodes['second'], $first['stepid']);
        $second = $this->execute($student, array_replace($request, [
            'stepid' => $nodes['second'], 'workversion' => $first['workversion'], 'requestid' => bin2hex(random_bytes(16)),
            'input' => [self::answer('second-field', 'two')],
        ]));
        self::assertNotNull($second['attemptid']);
        [$descriptor, $parts] = $this->assert_stored_snapshot((int) $second['attemptid']);
        self::assertSame('exercise', review_snapshot::validate($descriptor, $parts)['owner']['sourceid']);

        $outline = [];
        $payload = implode('', array_column($parts, 'payload'));
        foreach (explode("\n", rtrim($payload, "\n")) as $line) {
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($record['record'] === 'section') {
                $outline[] = [$record['stepid'], $record['title']];
            } else if ($record['record'] === 'item') {
                $outline[] = $record['sourceid'];
            }
        }
        self::assertSame([
            ['first', 'First section'], 'exercise', 'intro', 'first', 'first-field', ...$materials, 'bridge',
            ['second', 'Second section'], 'second', 'second-field', 'tail',
        ], $outline);
    }

    /** Повреждение в поздней порции отменяет уже записанные части снимка. */
    public function test_invalid_material_in_later_batch_rolls_back_snapshot(): void {
        global $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->create_assignment_activity(NOGROUPS);
        [$student] = $this->assignment_users(1);
        $nodes = [['exercise', 'task', null], ['field', 'question', 'exercise']];
        for ($index = 1; $index <= 10; $index++) {
            $nodes[] = ['paragraph-' . $index, 'text', 'exercise', null, str_repeat('а', 62_000) . $index];
        }
        $nodes[] = ['broken', 'text', 'exercise'];
        $published = $this->publish_assignment_revision($nodes);
        $this->insert_body($published['field'], 'Question', 'correct');
        $broken = $DB->get_field('smoothlingua_nodecontent', 'id', [
            'contentid' => $this->contentid, 'nodeid' => $published['broken'],
        ], MUST_EXIST);
        $DB->set_field('smoothlingua_data', 'datarole', 'multifillpart', ['nodecontentid' => $broken]);
        $this->setUser($student);
        $request = $this->request($student, $published['exercise'], [self::answer('field', 'correct')]);
        $before = $DB->count_records('smoothlingua_attemptpart');

        $rejected = $this->execute($student, $request);
        self::assertSame('invalidcontentlink', $rejected['reason']);
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['nodeid' => $published['exercise']]));
        self::assertSame($before, $DB->count_records('smoothlingua_attemptpart'));

        $DB->set_field('smoothlingua_data', 'datarole', 'body', ['nodecontentid' => $broken]);
        $accepted = $this->execute($student, $request);
        self::assertSame('accepted', $accepted['state']);
        self::assertTrue($DB->record_exists('smoothlingua_attemptpart', ['attemptid' => $accepted['attemptid'], 'partno' => 2]));
    }

    /** @return array<string,array{?string,string,?int,bool}> Исходный текст, пара ответа и наличие работы для проверки. */
    public static function mixed_manual_input_cases(): array {
        $initial = "Начало\nВторая строка\n終";
        $differentendings = "Начало\r\nВторая строка\r終";
        $plain = (int) FORMAT_PLAIN;
        return [
            'нет изменений' => [$initial, $initial, $plain, false],
            'переносы отличаются в ответе' => [$initial, $differentendings, $plain, false],
            'переносы отличаются в материале' => [$differentendings, $initial, $plain, false],
            'очистка исходного текста' => [$initial, '', $plain, false],
            'разделители Unicode в question' => [null, "\u{00A0}\u{2003}", null, false],
            'plain с новым текстом' => [$initial, $differentendings . "\nМой ответ.", $plain, true],
            'форматированная работа' => [$initial, '<p>Новый абзац</p><ul><li>Пункт</li></ul>', (int) FORMAT_HTML, true],
        ];
    }

    /** Формат и содержательность проверяются отдельно от точной сохранённой пары. */
    #[DataProvider('mixed_manual_input_cases')]
    public function test_mixed_final_requires_substantive_manual_input(
        ?string $initial,
        string $text,
        ?int $format,
        bool $required,
    ): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->create_assignment_activity(NOGROUPS);
        [$student] = $this->assignment_users(1);
        $this->setAdminUser();
        self::assertTrue(course_settings::save($this->courseid, false, true, (int) get_admin()->id, [
            'peerreviewenabled' => false, 'teacherreviewenabled' => false,
        ]));
        $ownerid = $this->publish_mixed_manual_input($initial);
        $this->setUser($student);
        set_user_preference('htmleditor', 'textarea');
        $manual = self::answer('manual-input', $text);
        if ($format !== null) {
            $manual['values'][0]['textformat'] = $format;
        }
        $request = $this->request($student, $ownerid, [self::answer('checked-input', 'correct'), $manual]);
        $accepted = $this->execute($student, $request);

        self::assertSame('accepted', $accepted['state']);
        self::assertSame([1, 1], [$accepted['outcome']['correctunits'], $accepted['outcome']['totalunits']]);
        $attemptid = (int) $accepted['attemptid'];
        self::assertGreaterThan(0, $attemptid);
        $stored = $format === null ? $text : str_replace(["\r\n", "\r"], "\n", $text);
        $this->assert_mixed_manual_history($student, $attemptid, $initial, $stored, $format);
        $this->assert_mixed_teacher_route($attemptid, $required);
    }

    /** Одна запись JSONL пересекает границу, сохраняя целый многобайтовый символ. */
    public function test_codec_accepts_greedy_utf8_boundary_in_the_middle_of_a_record(): void {
        [$first, $second] = self::boundary_payloads();
        self::assertSame(self::PART_BYTES - 1, strlen($first));
        self::assertFalse(str_ends_with($first, "\n"));
        self::assertStringStartsWith('🦊/終', $second);
        self::assertTrue(mb_check_encoding([$first, $second], 'UTF-8'));
        $descriptor = self::descriptor([$first, $second]);
        $parts = (static function () use ($first, $second): iterable {
            yield ['partno' => 1, 'payload' => $first];
            yield ['partno' => 2, 'payload' => $second];
        })();

        self::assertSame([
            'owner' => ['sourceid' => 'owner/一', 'nodetype' => 'task', 'title' => 'Заголовок'],
            'files' => [],
        ], review_snapshot::validate($descriptor, $parts));
    }

    /** @return array<string, array{string}> Независимые нарушения потока или дескриптора. */
    public static function invalid_streams(): array {
        return [
            'wrong SHA-256' => ['hash'],
            'wrong byte length' => ['bytes'],
            'wrong part count' => ['count'],
            'descriptor key order' => ['descriptororder'],
            'descriptor extra key' => ['descriptorextra'],
            'malformed JSON' => ['json'],
            'duplicated record key' => ['duplicatekey'],
            'record key order' => ['keyorder'],
            'invalid UTF-8' => ['utf8'],
            'no terminating LF' => ['eof'],
            'unknown record' => ['unknown'],
            'overlong chunk' => ['overlong'],
            'empty chunk' => ['empty'],
            'missing chunk' => ['missing'],
            'duplicate chunk' => ['duplicate'],
            'out-of-order chunks' => ['swapped'],
            'extra chunk' => ['extra'],
            'non-greedy boundary' => ['nongreedy'],
            'split UTF-8 code point' => ['splitcodepoint'],
        ];
    }

    /** Проверяет отказ даже при верном хеше повреждённой структуры. */
    #[DataProvider('invalid_streams')]
    public function test_codec_rejects_invalid_stream(string $fault): void {
        [$descriptor, $parts] = self::damaged_stream($fault);
        $this->expectException(Exception::class);
        review_snapshot::validate($descriptor, $parts);
    }

    /** Публикует проверяемый вопрос и отдельное поле без автопроверки. */
    private function publish_mixed_manual_input(?string $initial): int {
        $nodes = $this->publish_assignment_revision([
            ['mixed-input', 'task', null],
            ['checked-input', 'question', 'mixed-input'],
            ['manual-input', $initial === null ? 'question' : 'multifill', 'mixed-input'],
        ]);
        $this->insert_body($nodes['checked-input'], 'Проверяемый вопрос', 'correct');
        $this->insert_body($nodes['manual-input'], $initial ?? 'Свободный вопрос');
        return $nodes['mixed-input'];
    }

    /** Сверяет исходное поле и точный ответ в отдельном чтении принятой попытки. */
    private function assert_mixed_manual_history(
        int $student,
        int $attemptid,
        ?string $initial,
        string $text,
        ?int $format,
    ): void {
        $history = work::read_history_attempt($this->assignment_cm(), $student, $attemptid);
        self::assertNotNull($history);
        self::assertTrue($history['complete']);
        $answers = array_column($history['answers'], null, 'label');
        self::assertSame('correct', $answers['checked-input']['values'][0]['textvalue']);
        $answer = $answers['manual-input']['values'][0];
        self::assertSame($text, $answer['textvalue']);
        if ($format !== null) {
            self::assertSame($format, $answer['textformat']);
        }

        $widgets = [];
        foreach (review_snapshot::display($attemptid) as $record) {
            if (($record['kind'] ?? null) === 'widget') {
                $widgets[$record['sourceid']] = $record;
            }
        }
        self::assertFalse($widgets['manual-input']['checkable']);
        self::assertSame($initial, $widgets['manual-input']['initial']);
    }

    /** Проверяет постановку и фактический допуск преподавателя к точной сдаче. */
    private function assert_mixed_teacher_route(int $attemptid, bool $required): void {
        $intake = intake::accept_attempt($attemptid);
        $this->setUser($this->teacherid);
        $listing = queue::for_reviewer($this->courseid, $this->teacherid, 'teacher', $this->cmid, 0, 10);
        self::assertSame((int) $required, $listing['total']);
        if (!$required) {
            self::assertSame(['status' => 'inapplicable', 'reviewid' => null], $intake);
            return;
        }

        self::assertContains($intake['status'], ['accepted', 'replayed']);
        $reviewid = $intake['reviewid'];
        self::assertIsInt($reviewid);
        self::assertSame([$reviewid], array_column($listing['rows'], 'reviewid'));
        $member = access::for_source($this->assignment_cm(), $this->teacherid, $reviewid, 'teacher', $attemptid);
        self::assertNotNull($member);
        self::assertTrue($member['requiresreview']);
    }

    /** Создаёт точное дерево принятых и скрытых частей упражнения. */
    private function publish_mixed_exercise(string $revision, int $version = 1): array {
        $nodes = $this->publish_assignment_revision([
            ['exercise', 'task', null, null, $revision . ' работа'],
            ['instructions', 'text', 'exercise', null, $revision . ' инструкция'],
            ['checked', 'question', 'exercise'],
            ['checked-omitted', 'question', 'exercise'],
            ['manual', 'question', 'exercise'],
            ['manual-omitted', 'question', 'exercise'],
            ['key', 'answerKey', 'exercise'],
            ['key-body', 'text', 'key', null, 'Hidden authored solution'],
            ['unrelated', 'text', null, null, 'Unrelated page material'],
        ], $version);
        $this->insert_body($nodes['checked'], $revision . ' проверяемый вопрос', 'correct');
        $this->insert_body($nodes['checked-omitted'], $revision . ' пропущенный проверяемый вопрос', 'Private expected value');
        $this->insert_body($nodes['manual'], $revision . ' свободный вопрос');
        $this->insert_body($nodes['manual-omitted'], $revision . ' пропущенный свободный вопрос');
        return $nodes;
    }

    /** Добавляет авторский текст вопроса и, при наличии, отдельный эталон. */
    private function insert_body(int $nodeid, string $body, ?string $key = null): void {
        global $DB;
        $placementid = $DB->get_field('smoothlingua_nodecontent', 'id', [
            'contentid' => $this->contentid, 'nodeid' => $nodeid,
        ], MUST_EXIST);
        $dataid = $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $placementid, 'sortindex' => 0, 'datatype' => 'text',
            'datarole' => 'body', 'textvalue' => text_storage::encode($body), 'hint' => '',
        ]);
        if ($key !== null) {
            $DB->set_field('smoothlingua_nodecontent', 'checkable', 1, ['id' => $placementid]);
            $DB->insert_record('smoothlingua_answerkey', [
                'dataid' => $dataid, 'sortindex' => 0, 'answertext' => text_storage::encode($key),
            ]);
        }
    }

    /** Формирует запрос итоговой сдачи из действующего учебного просмотра. */
    private function request(int $student, int $ownerid, array $input): array {
        $view = snapshot::read($this->assignment_cm(), module::instance($this->cmid), $student, true);
        $page = $view->page('Page')['locator'];
        $nonce = $view->open_view($page);
        self::assertNotNull($nonce);
        return [
            'operation' => 'submit', 'page' => $page, 'contentid' => $this->contentid, 'ownerid' => $ownerid,
            'managedchoices' => [], 'freechoices' => [], 'viewnonce' => $nonce, 'workversion' => 0,
            'requestid' => bin2hex(random_bytes(16)), 'input' => $input,
        ];
    }

    /** Вызывает штатную операцию итоговой сдачи. */
    private function execute(int $student, array $request): array {
        $view = snapshot::read($this->assignment_cm(), module::instance($this->cmid), $student, true);
        return submission::execute($view, $request);
    }

    /** Возвращает значение первого поля вопроса. */
    private static function answer(string $sourceid, string $text): array {
        return ['nodeid' => $sourceid, 'values' => [['inputindex' => 1, 'textvalue' => $text]]];
    }

    /** Удаляет вытесненное дерево тем же способом, что финализация импорта. */
    private function remove_revision(int $contentid): void {
        global $DB;
        $key = $DB->get_field('smoothlingua_lesson', 'sourcekey', ['id' => $this->lessonid], MUST_EXIST);
        $fence = lock_config::get_lock_factory('mod_smoothlingua_import')->get_lock('lesson:' . $key, 0, 30);
        self::assertInstanceOf(lock::class, $fence);
        try {
            for ($pass = 0; $pass < 20 && $DB->record_exists('smoothlingua_content', ['id' => $contentid]); $pass++) {
                cleanup::discard_content($contentid, 64);
            }
            self::assertFalse($DB->record_exists('smoothlingua_content', ['id' => $contentid]));
        } finally {
            $fence->release();
        }
    }

    /** Сверяет порядковые номера, размер, кодировку и дескриптор по фактическим байтам Moodle DML. */
    private function assert_stored_snapshot(int $attemptid): array {
        global $DB;
        $descriptor = $DB->get_field('smoothlingua_attempt', 'reviewsnapshot', ['id' => $attemptid], MUST_EXIST);
        self::assertIsString($descriptor);
        self::assertLessThanOrEqual(160, strlen($descriptor));
        $rows = $DB->get_records('smoothlingua_attemptpart', ['attemptid' => $attemptid], 'partno ASC', 'id, partno, payload');
        $parts = [];
        $previouslength = null;
        foreach ($rows as $row) {
            self::assertSame(count($parts) + 1, (int) $row->partno);
            self::assertNotSame('', $row->payload);
            self::assertLessThanOrEqual(self::PART_BYTES, strlen($row->payload));
            self::assertTrue(mb_check_encoding($row->payload, 'UTF-8'));
            if ($previouslength !== null) {
                $firstcodepoint = mb_substr($row->payload, 0, 1, 'UTF-8');
                self::assertGreaterThan(self::PART_BYTES - $previouslength, strlen($firstcodepoint));
            }
            $parts[] = ['partno' => (int) $row->partno, 'payload' => $row->payload];
            $previouslength = strlen($row->payload);
        }
        self::assertNotEmpty($parts);
        self::assertSame(self::descriptor(array_column($parts, 'payload')), $descriptor);
        return [$descriptor, $parts];
    }

    /** Проверяет порядок материалов, виджетов и ожидаемых полей в полном исходном снимке. */
    private function assert_original_records(array $parts): void {
        $payload = implode('', array_column($parts, 'payload'));
        self::assertStringEndsWith("\n", $payload);
        $records = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            explode("\n", substr($payload, 0, -1)));
        $bytype = [];
        foreach ($records as $record) {
            $bytype[$record['record']][] = $record;
        }
        self::assertSame('exercise', $bytype['owner'][0]['sourceid']);
        self::assertSame('Исходная работа', $bytype['owner'][0]['title']);
        self::assertSame([null], array_column($bytype['section'], 'stepid'));
        $items = $bytype['item'];
        if ($items[0]['sourceid'] === 'exercise') {
            self::assertSame(
                ['record' => 'item', 'kind' => 'material', 'sourceid' => 'exercise', 'nodetype' => 'task'],
                array_shift($items),
            );
        }
        self::assertSame(
            ['instructions', 'checked', 'checked-omitted', 'manual', 'manual-omitted'],
            array_column($items, 'sourceid'),
        );
        self::assertSame([1, 1, 1, 1], array_column($bytype['input'], 'inputindex'));
        foreach (['Hidden authored solution', 'Private expected value', 'Unrelated page material', 'Ответ/一'] as $hidden) {
            self::assertStringNotContainsString($hidden, $payload);
        }
    }

    /** Проверяет сохранённые ответы и баллы независимо от проекции снимка. */
    private function assert_saved_responses(int $attemptid, array $nodes): void {
        global $DB;
        $attempt = $DB->get_record('smoothlingua_attempt', ['id' => $attemptid], '*', MUST_EXIST);
        self::assertNotNull($attempt->timesubmitted);
        self::assertSame(
            [0, 0, 0],
            [(int) $attempt->iscomplete, (int) $attempt->ispeerreviewed, (int) $attempt->isteacherreviewed],
        );
        $checked = $this->saved_response($attemptid, $nodes['checked']);
        $omitted = $this->saved_response($attemptid, $nodes['checked-omitted']);
        self::assertSame([1, 1, 0, 1], [
            (int) $checked->correctunits, (int) $checked->totalunits, (int) $omitted->correctunits, (int) $omitted->totalunits,
        ]);
        $manual = $this->saved_response($attemptid, $nodes['manual']);
        $value = $DB->get_field('smoothlingua_responsevalue', 'textvalue', ['responseid' => $manual->id], MUST_EXIST);
        self::assertSame("Ответ/一\n☀", text_storage::decode($value));
        self::assertFalse($DB->record_exists('smoothlingua_responsevalue', ['responseid' => $omitted->id]));
    }

    /** Читает сохранённую строку виджета той же попытки. */
    private function saved_response(int $attemptid, int $nodeid): stdClass {
        global $DB;
        return $DB->get_record('smoothlingua_response', ['attemptid' => $attemptid, 'nodeid' => $nodeid], '*', MUST_EXIST);
    }

    /** Проверяет исходные материалы после физического удаления прежних нод публикации. */
    private function assert_original_display(int $attemptid): void {
        $records = iterator_to_array(review_snapshot::display($attemptid), false);
        $projection = json_encode($records, self::JSON_FLAGS);
        foreach (['Исходная инструкция', 'Исходная проверяемый вопрос', 'Исходная пропущенный свободный вопрос'] as $marker) {
            self::assertStringContainsString($marker, $projection);
        }
        self::assertStringNotContainsString('Обновлённая', $projection);
        self::assertStringNotContainsString('Hidden authored solution', $projection);
    }

    /** Формирует эталонный дескриптор ровно из переданных байтов. */
    private static function descriptor(array $payloads): string {
        $bytes = implode('', $payloads);
        return json_encode([
            'version' => 1, 'partcount' => count($payloads), 'bytecount' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
        ], self::JSON_FLAGS);
    }

    /** Первая часть заканчивается за один байт до лимита, сразу перед четырёхбайтовым символом. */
    private static function boundary_payloads(): array {
        $prefix = self::material_prefix() . str_repeat(self::text_record(str_repeat('x', 131_072)), 7);
        $record = self::text_record('🦊/終');
        $offset = strpos($record, '🦊');
        self::assertIsInt($offset);
        $padding = self::PART_BYTES - 1 - strlen($prefix) - $offset;
        self::assertGreaterThan(0, $padding);
        self::assertLessThanOrEqual(131_072, $padding + strlen('🦊/終'));
        return [$prefix . substr($record, 0, $offset) . str_repeat('x', $padding), substr($record, $offset)];
    }

    /** Возвращает начало канонического потока с текстовым материалом. */
    private static function material_prefix(): string {
        return '{"record":"owner","sourceid":"owner/一","nodetype":"task","title":"Заголовок"}' . "\n"
            . '{"record":"section","stepid":null,"title":null}' . "\n"
            . '{"record":"item","kind":"material","sourceid":"body","nodetype":"text"}' . "\n";
    }

    /** Кодирует ровно одну разрешённую текстовую часть материала. */
    private static function text_record(string $text): string {
        return json_encode([
            'record' => 'part', 'depth' => 0, 'datatype' => 'text', 'role' => 'body',
            'hint' => null, 'text' => $text, 'filename' => null,
        ], self::JSON_FLAGS) . "\n";
    }

    /** Возвращает изолированное повреждение дескриптора, грамматики или размещения частей. */
    private static function damaged_stream(string $fault): array {
        $payload = self::material_prefix() . self::text_record('Текст');
        $payload = match ($fault) {
            'json' => str_replace('"depth":0', '"depth":', $payload),
            'duplicatekey' => str_replace('"depth":0', '"depth":1,"depth":0', $payload),
            'keyorder' => str_replace('"depth":0,"datatype":"text"', '"datatype":"text","depth":0', $payload),
            'utf8' => str_replace('Текст', "\xFF", $payload),
            'eof' => substr($payload, 0, -1),
            'unknown' => str_replace('"record":"part"', '"record":"foreign"', $payload),
            default => $payload,
        };
        $descriptor = self::descriptor([$payload]);
        if (in_array($fault, ['hash', 'bytes', 'count', 'descriptororder', 'descriptorextra'], true)) {
            $descriptor = self::damaged_descriptor($descriptor, $fault);
        }
        $chunkfaults = ['overlong', 'empty', 'missing', 'duplicate', 'swapped', 'extra', 'nongreedy', 'splitcodepoint'];
        if (in_array($fault, $chunkfaults, true)) {
            return self::damaged_chunks($fault);
        }
        return [$descriptor, [['partno' => 1, 'payload' => $payload]]];
    }

    /** Меняет только указанный признак канонического дескриптора. */
    private static function damaged_descriptor(string $descriptor, string $fault): string {
        $fields = json_decode($descriptor, true, flags: JSON_THROW_ON_ERROR);
        $fields = match ($fault) {
            'hash' => array_replace($fields, ['sha256' => str_repeat('0', 64)]),
            'bytes' => array_replace($fields, ['bytecount' => $fields['bytecount'] + 1]),
            'count' => array_replace($fields, ['partcount' => $fields['partcount'] + 1]),
            'descriptororder' => ['partcount' => $fields['partcount']] + $fields,
            'descriptorextra' => $fields + ['extra' => true],
        };
        return json_encode($fields, self::JSON_FLAGS);
    }

    /** Сохраняет правдоподобный эталон хеша и меняет одну границу или строку потока. */
    private static function damaged_chunks(string $fault): array {
        [$first, $second] = self::boundary_payloads();
        $payloads = match ($fault) {
            'overlong' => [$first . $second],
            'empty' => [$first, '', $second],
            'nongreedy' => [substr($first, 0, -1), substr($first, -1) . $second],
            'splitcodepoint' => [$first . $second[0], substr($second, 1)],
            default => [$first, $second],
        };
        $descriptor = self::descriptor($payloads);
        $parts = [];
        foreach ($payloads as $index => $payload) {
            $parts[] = ['partno' => $index + 1, 'payload' => $payload];
        }
        $parts = match ($fault) {
            'missing' => [$parts[0]],
            'duplicate' => [$parts[0], $parts[0], $parts[1]],
            'swapped' => [$parts[1], $parts[0]],
            'extra' => [...$parts, ['partno' => 3, 'payload' => "\n"]],
            default => $parts,
        };
        return [$descriptor, $parts];
    }
}
