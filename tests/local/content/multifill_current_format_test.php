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
use core\context\user;
use Dom\Element;
use Dom\HTMLDocument;
use mod_smoothlingua\local\autocheck\checker;
use mod_smoothlingua\local\import\choices;
use mod_smoothlingua\local\import\deadline;
use mod_smoothlingua\local\import\submissions;
use mod_smoothlingua\local\import\worker;
use mod_smoothlingua\output\exercise_fields;
use mod_smoothlingua\output\lesson;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use ZipArchive;

/**
 * Проверки двух форм multifill через штатный импорт и отображение опубликованной ноды.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(reader::class)]
#[CoversClass(multifill_preparation::class)]
final class multifill_current_format_test extends advanced_testcase {
    /** @var string Заголовок курса, который разрешает манифест контрольного пакета. */
    private const string COURSE = 'Multifill shapes';

    /** @var string Исходный Node.id из критерия приёмки § 6 ТЗ автопроверки. */
    private const string PRODUCTION_NODE = 'u7in-n053';

    /** Готовит реальное выполнение worker с независимыми транзакциями. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /** Проверяет предзаполнение textarea, байтовую нумерацию и серверные альтернативы каждого пропуска. */
    public function test_current_shapes_follow_all_direct_bodies(): void {
        $course = $this->getDataGenerator()->create_course(['fullname' => self::COURSE, 'format' => 'topics']);
        $this->import($this->shape_archive(), (int) $course->id);
        set_user_preference('htmleditor', 'textarea');
        $pin = $this->publication((int) $course->id, 'shapes');
        $placements = array_column($pin['placements'], null, 'sourceid');

        $expectations = [
            'empty' => '', 'text' => "\n0\n", 'literal' => "@answer <b>example</b>\n",
            'plain' => '_____ {0}', 'mixed' => "_____\n_____",
        ];
        $scope = [];
        foreach ($expectations as $sourceid => $initial) {
            $scope[] = $this->assert_textarea($pin, $placements[$sourceid], $initial);
        }
        $free = checker::check($scope, []);
        self::assertSame('nocheck', $free['state']);
        self::assertSame(0, $free['totalunits']);
        self::assertArrayNotHasKey('percent', $free);

        $annotated = $placements['annotated'];
        [$display, $dom] = $this->assert_inline($pin, $annotated, 2);
        self::assertSame([10, 15], array_column($display['gaps'], 'byteoffset'));
        self::assertSame("Я _____ \n__________\r \t@answer example", $display['data'][0]['value']);
        self::assertStringContainsString('@answer example', $dom->textContent);
        $checked = $this->check_scope($pin, $annotated);
        $gaps = array_values(array_filter($checked['keys'], static fn(array $key): bool => $key['datarole'] === 'gap'));
        self::assertSame([['A', 'B'], ['C']], array_column($gaps, 'answers'));
        $result = $this->evaluate($checked, [1 => ' b! ', 2 => 'C'], $scope);
        self::assertSame('checked', $result['state']);
        self::assertSame([2, 2], [$result['correctunits'], $result['totalunits']]);
        $bodykey = $this->evaluate($checked, [1 => 'private-body', 2 => 'C']);
        self::assertSame([1, 2], [$bodykey['correctunits'], $bodykey['totalunits']]);
    }

    /**
     * Проверяет семь полей и независимые альтернативы на оригинальном пользовательском архиве.
     *
     * Архив указывает SMOOTHLINGUA_TEST_PRODUCTION_ROOT на изолированном стенде.
     */
    #[Group('smoothlingua_production')]
    public function test_cambridge_unit_two_original_node(): void {
        $archive = $this->production_archive();
        [$coursetitle, $lessonid, $expected] = $this->production_reference($archive);
        $course = $this->getDataGenerator()->create_course(['fullname' => $coursetitle, 'format' => 'topics']);
        $this->import($archive, (int) $course->id);
        $pin = $this->publication((int) $course->id, $lessonid);
        $placement = array_column($pin['placements'], null, 'sourceid')[self::PRODUCTION_NODE];
        $this->assert_inline($pin, $placement, 7);
        $scope = $this->check_scope($pin, $placement);
        $keys = array_values(array_filter($scope['keys'], static fn(array $key): bool => $key['datarole'] === 'gap'));
        self::assertSame(range(1, 7), array_column($keys, 'inputindex'));
        self::assertTrue($expected === array_column($keys, 'answers'), 'Порядок или состав вариантов пропуска изменился.');

        $complete = array_combine(range(1, 7), array_column($expected, 0));
        foreach (['F', 'Z'] as $fourth) {
            foreach (['F', 'Z'] as $fifth) {
                $graded = $this->evaluate($scope, [4 => $fourth, 5 => $fifth] + $complete);
                self::assertSame('checked', $graded['state']);
                self::assertSame([7, 7, 100.0], [$graded['correctunits'], $graded['totalunits'], $graded['percent']]);
                self::assertSame(array_fill(0, 7, 'correct'), array_column($graded['nodes'][0]['marks'], 'mark'));
            }
        }
        $partial = $this->evaluate($scope, [4 => 'F', 5 => '0']);
        self::assertSame('checked', $partial['state']);
        self::assertSame([1, 7], [$partial['correctunits'], $partial['totalunits']]);
        $marks = array_column($partial['nodes'][0]['marks'], 'mark', 'inputindex');
        self::assertSame(array_replace(array_fill(1, 7, 'missing'), [4 => 'correct', 5 => 'incorrect']), $marks);
    }

    /** Генерирует один урок из коротких граничных значений и противоположных входных флагов. */
    private function shape_archive(): string {
        $metadata = [
            'id' => 'shapes', 'title' => 'Shapes', 'subtitle' => null,
            'createdAt' => '2026-01-01T00:00:00Z', 'lineCount' => 8, 'version' => 1,
        ];
        $chain = '_____{A}{B}';
        $nodes = [
            self::multifill('empty', true),
            self::multifill('text', true, "\n0\n"),
            self::multifill('literal', true, "@answer <b>example</b>\n"),
            self::multifill('plain', true, '_____ {0}'),
            self::multifill('mixed', true, $chain, '_____'),
            self::multifill('annotated', false, "Я \\_____ \n" . $chain . "_____{C}\r \t@answer example"),
        ];
        $nodes[array_key_last($nodes)]['data'][0]['answers'] = ['private-body'];
        $page = ['id' => 'Page', 'title' => null, 'nodes' => $nodes];
        $lesson = ['formatVersion' => '1.0', 'document' => $metadata + ['pages' => [$page]]];
        $manifest = [
            'formatVersion' => '1.0', 'createdAt' => $metadata['createdAt'],
            'course' => [
                'title' => self::COURSE,
                'unit' => [
                    'title' => 'Unit',
                    'lessons' => [$metadata + ['order' => '1', 'fileName' => 'l001.json']],
                    'sections' => [],
                ],
            ],
        ];

        $path = make_request_directory() . '/shapes.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE));
        self::assertTrue($zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        self::assertTrue($zip->addFromString('l001.json', json_encode($lesson, JSON_THROW_ON_ERROR)));
        self::assertTrue($zip->close());
        return $path;
    }

    /** Формирует ноду и переданные по порядку прямые текстовые тела. */
    private static function multifill(string $sourceid, bool $checkable, string ...$bodies): array {
        return [
            'id' => $sourceid, 'type' => 'multifill', 'flags' => ['checkable' => $checkable], 'nodes' => [],
            'data' => array_map(static fn(string $body): array => [
                'type' => 'text', 'role' => 'body', 'value' => $body, 'answers' => [], 'hint' => '',
            ], $bodies),
        ];
    }

    /** Загружает ZIP, подтверждает целевой курс и исполняет все порции штатного задания. */
    private function import(string $path, int $courseid): void {
        global $DB, $USER;
        $userid = (int) $USER->id;
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_pathname([
            'contextid' => user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draftid, 'filepath' => '/', 'filename' => basename($path), 'userid' => $USER->id,
        ], $path);
        $jobid = submissions::accept($userid, $draftid);
        $budget = deadline::profile()['maxfreshworkns'];
        for ($count = 0; $count < 5000; $count++) {
            $job = $DB->get_record('smoothlingua_import', ['id' => $jobid], '*', MUST_EXIST);
            if ($job->status === 'awaitingchoice' && $job->pendingaction === 'course') {
                self::assertSame($userid, (int) $job->userid);
                self::assertNull($job->courseid);
                self::assertNull($job->activepieceid);
                $this->setUser($userid);
                self::assertSame('accepted', choices::submit($jobid, $userid, (int) $job->choiceversion, [
                    'type' => 'course', 'courseid' => $courseid, 'visible' => null,
                ]));
                continue;
            }
            if ($job->activepieceid === null) {
                self::assertSame('done', $job->status, "$job->phase $job->errorcode $job->errorparams");
                self::assertSame($courseid, (int) $job->courseid);
                $this->setUser($userid);
                return;
            }
            $piece = $DB->get_record('smoothlingua_imp_piece', [
                'id' => $job->activepieceid, 'importid' => $jobid,
            ], '*', MUST_EXIST);
            worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + $budget);
        }
        self::fail('Штатный импорт не завершился за 5000 порций.');
    }

    /** Находит опубликованный урок по точному исходному идентификатору и выбирает его контекст. */
    private function publication(int $courseid, string $sourceid): array {
        global $DB, $PAGE;
        $lessonid = $DB->get_field('smoothlingua_lesson', 'id', [
            'courseid' => $courseid, 'sourcekey' => identity::lesson_key($sourceid),
        ], MUST_EXIST);
        $instance = (int) $DB->get_field('smoothlingua', 'id', ['lessonid' => $lessonid, 'course' => $courseid], MUST_EXIST);
        [$course, $cm] = get_course_and_cm_from_instance($instance, 'smoothlingua', $courseid);
        $PAGE->set_url('/mod/smoothlingua/view.php', ['id' => $cm->id]);
        $PAGE->set_cm($cm, $course);
        $pin = reader::read_display_publication($cm);
        self::assertNotNull($pin);
        self::assertSame(revision_format::MULTIFILL, $pin['format']);
        self::assertSame($sourceid, $pin['sourceid']);
        return $pin;
    }

    /** Проверяет одно редактируемое textarea и пустую область эталонов. */
    private function assert_textarea(array $pin, array $placement, string $initial): array {
        self::assertFalse($placement['checkable']);
        [$display, $dom] = $this->render($pin, $placement);
        self::assertSame([], $display['gaps']);
        self::assertCount(1, $dom->querySelectorAll('textarea'));
        self::assertCount(0, $dom->querySelectorAll('input[type="text"]'));
        $field = $dom->querySelector('textarea');
        self::assertSame('field-input-1', $field->id);
        self::assertSame('textarea', $field->getAttribute('data-sl-answer-editor'));
        self::assertSame((string) FORMAT_PLAIN, $field->getAttribute('data-sl-text-format'));
        self::assertSame($initial, $field->textContent);
        self::assertFalse($field->hasAttribute('readonly'));
        self::assertStringNotContainsString('{A}', $dom->textContent);
        self::assertStringNotContainsString('{B}', $dom->textContent);
        self::assertSame([], reader::read_check_keys($pin, [$placement['placementid']]));
        return $this->check_scope($pin, $placement);
    }

    /**
     * Проверяет исходные номера и отсутствие служебных цепочек в HTML.
     *
     * @return array{array,Element} Данные ноды для интерфейса и отрендеренный корень.
     */
    private function assert_inline(array $pin, array $placement, int $count): array {
        self::assertTrue($placement['checkable']);
        [$display, $dom] = $this->render($pin, $placement);
        self::assertCount(0, $dom->querySelectorAll('textarea'));
        $indexes = range(1, $count);
        self::assertSame($indexes, array_column($display['gaps'], 'inputindex'));
        $fields = $dom->querySelectorAll('input[type="text"]');
        self::assertCount($count, $fields);
        foreach ($indexes as $index) {
            self::assertSame('field-input-' . $index, $fields->item($index - 1)->id);
            self::assertSame('', $fields->item($index - 1)->getAttribute('value'));
        }
        $published = json_encode($display, JSON_THROW_ON_ERROR);
        self::assertSame(0, preg_match('/\{[A-Z]\}/', $published), 'Служебная пара попала в данные интерфейса.');
        self::assertSame(0, preg_match('/\{[A-Z]\}/', $dom->ownerDocument->saveHtml($dom)), 'Служебная пара попала в HTML.');
        self::assertFalse(str_contains($published, 'private-body'), 'Эталон исходного body попал в данные интерфейса.');
        return [$display, $dom];
    }

    /**
     * Использует опубликованную проекцию и HTML5-разбор результата штатного шаблона.
     *
     * @return array{array,Element} Данные ноды для интерфейса и отрендеренный корень.
     */
    private function render(array $pin, array $placement): array {
        global $PAGE;
        $context = \context_module::instance($pin['cmid']);
        $display = reader::read_display_data($pin, [$placement['placementid']], (int) $context->id)[$placement['placementid']];
        self::assertFalse($display['widgeterror']);
        $node = $display + ['nodetype' => $placement['nodetype'], 'checkable' => $placement['checkable'], 'work' => null];
        $types = array_column($pin['placements'], 'nodetype', 'placementid');
        $parentid = $placement['parentplacementid'];
        $heading = [
            'nested' => $parentid !== null && $types[$parentid] === 'task',
            'authortitle' => lesson::node_title($node),
            'cardtype' => false,
        ];
        $fields = exercise_fields::export($node, 'field', $context, $heading, false);
        self::assertNull($fields['error']);
        $html = $PAGE->get_renderer('core')->render_from_template('mod_smoothlingua/exercise_fields', $fields);
        $doc = HTMLDocument::createFromString('<!doctype html><meta charset="utf-8"><main>' . $html . '</main>');
        return [$display, $doc->querySelector('main')];
    }

    /** Связывает исходный идентификатор и эталоны одной опубликованной ноды. */
    private function check_scope(array $pin, array $placement): array {
        $id = $placement['placementid'];
        $keys = $placement['checkable'] ? reader::read_check_keys($pin, [$id])[$id] : [];
        return [
            'nodeid' => $placement['sourceid'], 'nodetype' => $placement['nodetype'],
            'checkable' => $placement['checkable'], 'keys' => $keys,
        ];
    }

    /**
     * Собирает список канонического ввода с исходными номерами полей.
     *
     * @param array $node Проверяемая нода.
     * @param array<int,string> $answers Частичный ввод по исходным номерам.
     * @param list<array> $free Свободные ноды той же области.
     * @return array Результат автопроверки.
     */
    private function evaluate(array $node, array $answers, array $free = []): array {
        $values = [];
        foreach ($answers as $index => $answer) {
            $values[] = ['inputindex' => $index, 'textvalue' => $answer];
        }
        return checker::check([...$free, $node], [['nodeid' => $node['nodeid'], 'values' => $values]]);
    }

    /** Разрешает только исходный ZIP с подтверждённой контрольной суммой. */
    private function production_archive(): string {
        $root = getenv('SMOOTHLINGUA_TEST_PRODUCTION_ROOT');
        self::assertIsString($root, 'Задайте SMOOTHLINGUA_TEST_PRODUCTION_ROOT.');
        self::assertStringStartsWith(DIRECTORY_SEPARATOR, $root, 'Укажите абсолютный каталог внешнего архива.');
        $root = realpath($root);
        self::assertNotFalse($root, 'Недоступен каталог SMOOTHLINGUA_TEST_PRODUCTION_ROOT.');
        $archive = realpath($root . '/Cambridge Empower A1 - Unit 2.zip');
        self::assertNotFalse($archive, 'Оригинальный ZIP отсутствует в SMOOTHLINGUA_TEST_PRODUCTION_ROOT.');
        self::assertStringStartsWith($root . DIRECTORY_SEPARATOR, $archive);
        self::assertTrue(is_file($archive) && is_readable($archive));
        self::assertSame('14fd926cd818a2af25b5a1ce45cd3d01deef2982115e21635cfabb48afe41724', hash_file('sha256', $archive));
        return $archive;
    }

    /**
     * Извлекает контрольные значения непосредственно из исходника известной ноды.
     *
     * @return array{string,string,list<list<string>>} Курс, исходный урок и варианты по семи пропускам.
     */
    private function production_reference(string $archive): array {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive, ZipArchive::RDONLY));
        $manifest = $zip->getFromName('manifest.json');
        $lesson = $zip->getFromName('l004.json');
        $zip->close();
        self::assertIsString($manifest);
        self::assertIsString($lesson);

        $manifest = json_decode($manifest, true, flags: JSON_THROW_ON_ERROR);
        $document = json_decode($lesson, true, flags: JSON_THROW_ON_ERROR)['document'];
        $page = array_column($document['pages'], null, 'id')['u7in-p002'];
        $parent = array_column($page['nodes'], null, 'id')['u7in-n049'];
        $node = array_column($parent['nodes'], null, 'id')[self::PRODUCTION_NODE];
        // В этой ноде каждая авторская пара содержит ровно одну букву ASCII.
        self::assertSame(7, preg_match_all('/_____((?:\{[A-Z]\})+)/', $node['data'][0]['value'], $matches));
        $alternatives = array_map(static function (string $chain): array {
            preg_match_all('/[A-Z]/', $chain, $letters);
            return $letters[0];
        }, $matches[1]);
        self::assertEqualsCanonicalizing(['F', 'Z'], $alternatives[3]);
        self::assertEqualsCanonicalizing(['F', 'Z'], $alternatives[4]);
        return [$manifest['course']['title'], $document['id'], $alternatives];
    }
}
