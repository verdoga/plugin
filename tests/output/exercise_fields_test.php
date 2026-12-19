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

namespace mod_smoothlingua\output;

use mod_smoothlingua\fixture_data;
use Dom\Element;
use Dom\HTMLDocument;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\multifill_markup;
use mod_smoothlingua\local\content\revision_format;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\player\page_view;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\local\player\submission;
use mod_smoothlingua\local\player\work;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../fixture_data.php');

/**
 * Проверки серверного контекста и первого HTML упражнения до привязки JavaScript.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(exercise_fields::class)]
final class exercise_fields_test extends \advanced_testcase {
    /** @var \context_module Контекст реального экземпляра модуля. */
    private \context_module $context;

    /** @var int Урок, которому принадлежат подтверждённые работы в БД. */
    private int $lessonid;

    /** @var int Постоянный ID интерактивной ноды. */
    private int $nodeid;

    /** Подготавливает CM как в тестах чтения прежней версии с управляемым импортом. */
    protected function setUp(): void {
        global $CFG, $DB, $PAGE;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_user_preference('htmleditor', 'textarea');
        require_once($CFG->dirroot . '/course/lib.php');
        $course = $this->getDataGenerator()->create_course();
        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $course->id, 'sourceid' => 'Twelve', 'sourcekey' => identity::lesson_key('Twelve'),
        ]);
        $sourceid = 'field';
        $this->nodeid = (int) $DB->insert_record('smoothlingua_node', [
            'lessonid' => $this->lessonid, 'sourceid' => $sourceid, 'sourcekey' => hash('sha256', $sourceid),
        ]);
        $instance = $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $this->lessonid, 'name' => 'Fields', 'intro' => '',
            'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $course->id, 'instance' => $instance,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($course->id, $cmid, 0);
        $cm = get_fast_modinfo($course)->get_cm($cmid);
        $this->context = \context_module::instance($cmid);
        $PAGE->set_url('/mod/smoothlingua/view.php', ['id' => $cmid]);
        $PAGE->set_cm($cm, $course);
    }

    /** Возвращает опубликованный текст прямой части или элемента коллекции. */
    private static function part(int $index, string $role, string $text, ?string $hint = null): array {
        return ['sortindex' => $index, 'datatype' => 'text', 'datarole' => $role, 'hint' => $hint, 'value' => $text];
    }

    /**
     * Строит коллекцию с разрывами sortindex, чтобы номера экземпляров нельзя было взять из хранения.
     *
     * @param int $index Исходная позиция коллекции.
     * @param string $role Роль коллекции по схеме.
     * @param list<string> $labels Подписи экземпляров в авторском порядке.
     * @param list<string|null> $hints Подсказки тех же экземпляров.
     * @return array Данные одной коллекции.
     */
    private static function collection(int $index, string $role, array $labels, array $hints = []): array {
        $children = [];
        foreach ($labels as $offset => $label) {
            $children[] = self::part(10 + 3 * $offset, substr($role, 0, -1), $label, $hints[$offset] ?? null);
        }
        return ['sortindex' => $index, 'datatype' => 'collection', 'datarole' => $role, 'hint' => null, 'value' => $children];
    }

    /** Строит разрешённую ноду согласно контракту снимка. */
    private function node(string $type, array $data, ?bool $checkable = null): array {
        return [
            'sourceid' => 'field', 'locator' => hash('sha256', 'field'), 'nodeid' => $this->nodeid, 'nodetype' => $type,
            'sortindex' => 4, 'speaking' => null, 'stepped' => null, 'checkable' => $checkable, 'speakingmode' => null,
            'data' => $data, 'nodes' => [], 'gaps' => [], 'widgeterror' => false, 'work' => null,
            'completed' => false, 'altcandidate' => null,
        ];
    }

    /** Проецирует подготовленные части с явно заданными байтовыми координатами импорта. */
    private function multifill(array $parts, bool $inline, array $offsets = []): array {
        foreach ($offsets as $offset) {
            $parts[] = self::part(multifill_markup::GAP_SORT_BASE + $offset, 'gap', '_____');
        }
        $projected = multifill_markup::project_display(revision_format::MULTIFILL, $inline, $parts);
        return array_replace($this->node('multifill', [], $inline), $projected);
    }

    /** Факт строки принятой работы, у которого все необязательные значения по умолчанию неизвестны. */
    private static function saved(int $sortindex, int $inputindex, array $values): array {
        return $values + [
            'sortindex' => $sortindex, 'inputindex' => $inputindex, 'choiceindex' => null, 'placeindex' => null,
            'textvalue' => null, 'textformat' => null, 'itemlabel' => null, 'choicelabel' => null, 'iscorrect' => null,
        ];
    }

    /** Данные одной работы, уже допущенной к показу. */
    private static function submitted(?string $kind, array $values = [], array $extras = []): array {
        return $extras + [
            'status' => null, 'result' => null, 'inputkind' => $kind, 'values' => $values,
            'historical' => false, 'historicalwork' => null,
        ];
    }

    /** Разбирает результат штатного Moodle Mustache браузерным алгоритмом HTML5, включая ведущий LF textarea. */
    private function render(array $fields): Element {
        global $PAGE;
        $output = $PAGE->get_renderer('core');
        $html = $output->render_from_template('mod_smoothlingua/exercise_fields', $fields);
        $doc = HTMLDocument::createFromString('<!doctype html><meta charset="utf-8"><main>' . $html . '</main>');
        return $doc->querySelector('main');
    }

    /** Проверяет единственность нужного контрола или его связанной подписи. */
    private function one(Element $root, string $selector): Element {
        $elements = $root->querySelectorAll($selector);
        $this->assertCount(1, $elements, $selector);
        return $elements->item(0);
    }

    /** В полностью поддерживаемом узле локальная ошибка должна считаться провалом проверки. */
    private function fields(array $node, string $domid = 'widget', array $heading = []): array {
        $heading += ['nested' => false, 'authortitle' => '', 'cardtype' => false];
        $fields = exercise_fields::export($node, $domid, $this->context, $heading, false);
        $this->assertNull($fields['error']);
        return $fields;
    }

    /** Точный литерал вопроса и разделение собственной подписи, пассивного текста и внутреннего ключа. */
    public function test_question_renders_a_named_editable_field_without_revealing_keys(): void {
        $prompt = 'Why __ &amp; <strong>this</strong> "way"?';
        $body = self::part(9, 'body', $prompt);
        $body['answers'] = ['unpublished-answer-41'];
        $node = $this->node('question', [self::part(3, 'before', 'First.'), $body, self::part(14, 'after', 'Last.')]);
        $fields = $this->fields($node);
        $this->assertNull($fields['resulttext']);
        $this->assertSame([], $fields['historyrows']);
        $dom = $this->render($fields);
        $input = $this->one($dom, 'input');
        $this->assertSame('text', $input->getAttribute('type'));
        $this->assertSame('widget-input-1', $input->id);
        $this->assertSame('', $input->getAttribute('value') ?? '');
        $this->assertFalse($input->hasAttribute('readonly') || $input->hasAttribute('disabled'));
        $label = $this->one($dom, 'label[for="widget-input-1"]');
        $this->assertSame($prompt, trim($label->textContent));
        $this->assertNull($label->querySelector('strong'));
        $this->assertMatchesRegularExpression('/First\..*Why __.*Last\./s', $dom->textContent);
        $this->assertStringNotContainsString('unpublished-answer-41', serialize($fields) . $dom->ownerDocument->saveHtml($dom));
        $empty = $this->render($this->fields($this->node('question', [])));
        $this->assertSame('Response', trim($this->one($empty, 'label[for="widget-input-1"]')->textContent));
    }

    /** @return array<string, array{string, string, string}> Тело вопроса, название и видимая подпись. */
    public static function question_headings(): array {
        $literal = 'Are &#65; &amp; <em>these</em> the same?';
        return [
            'без названия' => [$literal, '', $literal],
            'разные название и тело' => [$literal, 'Title &#65; &amp; <b>Q</b>', $literal],
            'совпадающее название' => [$literal, $literal, $literal],
            'нулевое тело и название' => ['0', '0', '0'],
            'без непустого тела' => ['', 'A visible title', 'Response'],
        ];
    }

    /**
     * Проверяет нативный H6, адрес поля и однократную литеральную проекцию авторского текста.
     *
     * @param string $body Исходное тело вопроса после пустой части.
     * @param string $title Исходное название.
     * @param string $expected Имя поля в доступной связи label.
     */
    #[DataProvider('question_headings')]
    public function test_nested_question_heading_owns_exactly_one_native_label(string $body, string $title, string $expected): void {
        $data = [self::part(1, 'body', ''), self::part(2, 'body', $body, 'Body hint.')];
        if ($title !== '') {
            array_unshift($data, self::part(0, 'title', $title, 'Title hint.'));
        }
        $node = $this->node('question', $data);
        $heading = [
            'nested' => true, 'authortitle' => $title, 'cardtype' => ['pixkey' => 'i/questions', 'typelabel' => 'Question'],
        ];
        $dom = $this->render($this->fields($node, 'widget', $heading));
        $h6 = $this->one($dom, 'h6');
        $label = $this->one($h6, 'label[for="widget-input-1"]');
        $input = $this->one($dom, 'input#widget-input-1[type=text][data-sl-input-index="1"]');
        $this->assertCount(1, $dom->querySelectorAll('label'));
        $this->assertSame($expected, trim($label->textContent));
        $this->assertSame(1, substr_count($dom->textContent, $expected));
        $this->assertFalse($h6->hasAttribute('tabindex'));
        $this->assertCount(0, $h6->querySelectorAll('input, [data-sl-work-mark]'));
        $this->assertCount(0, $label->querySelectorAll('[data-sl-card-icon], .visually-hidden, .sr-only'));
        $this->one($h6, '[data-sl-card-icon][aria-hidden="true"]');
        $this->assertSame(1, substr_count($h6->textContent, 'Question'));
        $this->assertFalse($input->hasAttribute('data-sl-answer-editor'));
        $this->assertNull($input->getAttribute('aria-label'));
        $this->assertNull($input->getAttribute('aria-labelledby'));
        $this->assertStringNotContainsString('widget-input-1-mark', $input->getAttribute('aria-describedby') ?? '');
        if ($body !== '') {
            $this->assertSame(1, substr_count($dom->textContent, 'Body hint.'));
        }
        if ($title !== '') {
            $this->assertSame(1, substr_count($dom->textContent, 'Title hint.'));
        }
        if ($title !== '' && $title !== $expected) {
            $titles = array_filter(
                iterator_to_array($h6->querySelectorAll('span')),
                static fn(Element $span): bool => trim($span->textContent) === $title,
            );
            $this->assertCount(1, $titles);
            $this->assertSame(1, substr_count($dom->textContent, $title));
        }
        $this->assertNull($dom->querySelector('em, b'));
    }

    /** Принятая отметка находится рядом с подписью, а её ID описывает только своё поле. */
    public function test_nested_question_mark_is_descriptive_without_repeating_score_or_label(): void {
        $node = $this->node('question', [self::part(0, 'body', 'Are they the same?')], true);
        $node['work'] = self::submitted('question', [self::saved(0, 1, ['textvalue' => 'Yes', 'iscorrect' => true])], [
            'result' => ['correctunits' => 1, 'totalunits' => 1],
        ]);
        $dom = $this->render($this->fields($node, 'widget', ['nested' => true]));
        $input = $this->one($dom, 'input#widget-input-1[readonly]');
        $mark = $this->one($dom, 'h6 > [data-sl-work-mark]');
        $this->assertSame('widget-input-1-mark', $mark->id);
        $this->assertSame($mark->id, $input->getAttribute('aria-describedby'));
        $this->assertSame('Yes', $input->getAttribute('value'));
        $this->assertSame('Correct', trim($mark->textContent));
        $this->assertSame('Are they the same?', trim($this->one($dom, 'h6 > label[for="widget-input-1"]')->textContent));
        $this->assertSame(1, substr_count($dom->textContent, 'Correct'));
        $this->assertCount(0, $dom->querySelectorAll('[data-sl-work-result], [data-sl-work-perfect]'));
    }

    /** Проверяет точный порядок сегментов, исходную пунктуацию, невидимые подписи и отдельную часть M между полями. */
    public function test_inline_parts_preserve_literal_boundaries_and_interleaved_material(): void {
        $source = fixture_data::cases('phpunit/output/exercise-texts.json', ['interleaved-prefix', 'interleaved-middle']);
        $prefix = $source['interleaved-prefix'];
        $node = $this->node('multifill', [
            self::part(2, 'body', $prefix . '_____!'),
            ['sortindex' => 9, 'datatype' => 'collection', 'datarole' => 'body', 'hint' => 'Group hint.',
                'value' => [self::part(4, 'body', $source['interleaved-middle'])]],
            self::part(30, 'body', '(_____),_____.'),
        ], true);
        $node['gaps'] = [
            ['sortindex' => 2, 'inputindex' => 1, 'byteoffset' => strlen($prefix)],
            ['sortindex' => 30, 'inputindex' => 2, 'byteoffset' => 1],
            ['sortindex' => 30, 'inputindex' => 3, 'byteoffset' => 8],
        ];
        $fields = $this->fields($node);
        $this->assertSame(['inline', 'material', 'inline'], array_map(array_key_first(...), $fields['parts']));
        $this->assertNotEmpty($fields['parts'][1]['material']['collection']['parts']);
        $dom = $this->render($fields);
        $this->assertCount(3, $dom->querySelectorAll('input[type="text"]'));
        $this->assertNull($dom->querySelector('label, input[type="hidden"], .visually-hidden, .sr-only'));
        foreach ([1, 2, 3] as $index) {
            $input = $this->one($dom, '#widget-input-' . $index);
            foreach (['aria-label', 'aria-labelledby', 'aria-describedby', 'title', 'placeholder', 'readonly', 'disabled'] as $name) {
                $this->assertFalse($input->hasAttribute($name), $name);
            }
            $input->replaceWith('§' . $index . '§');
        }
        $this->assertStringContainsString($prefix . '§1§!', $dom->textContent);
        $this->assertStringContainsString('(§2§),§3§.', $dom->textContent);
        $this->assertMatchesRegularExpression('/§1§!.*Middle &amp; <b>literal<\/b>\..*Group hint\..*§2§/s', $dom->textContent);
        $this->assertStringNotContainsString('private-key-', serialize($fields) . $dom->ownerDocument->saveHtml($dom));
        $this->assertNull($dom->querySelector('b, x'));
    }

    /** Прямой файл body с собственной подсказкой занимает исходное место между двумя inline-фразами. */
    public function test_interleaved_media_keeps_file_download_and_hint_with_its_own_part(): void {
        $assetid = 725;
        $name = 'exercise.bin';
        $file = get_file_storage()->create_file_from_string([
            'contextid' => $this->context->id, 'component' => 'mod_smoothlingua', 'filearea' => 'lessonasset',
            'itemid' => $assetid, 'filepath' => '/', 'filename' => $name, 'mimetype' => 'application/octet-stream',
        ], fixture_data::bytes('assets/output-exercise.bin'));
        $download = \moodle_url::make_pluginfile_url(
            $this->context->id, 'mod_smoothlingua', 'lessonasset', $assetid, '/', $name, true,
        );
        $asset = [
            'assetid' => $assetid, 'sourcefilename' => $name, 'mimetype' => 'application/octet-stream',
            'filesize' => $file->get_filesize(), 'file' => $file, 'url' => null, 'downloadurl' => $download,
        ];
        $node = $this->node('multifill', [
            self::part(0, 'body', 'First: _____'),
            ['sortindex' => 7, 'datatype' => 'media', 'datarole' => 'body', 'hint' => 'Read the attachment.', 'value' => $asset],
            self::part(13, 'body', 'Last: _____'),
        ], true);
        $node['gaps'] = [
            ['sortindex' => 0, 'inputindex' => 1, 'byteoffset' => 7],
            ['sortindex' => 13, 'inputindex' => 2, 'byteoffset' => 6],
        ];
        $fields = $this->fields($node);
        $this->assertSame(['inline', 'material', 'inline'], array_map(array_key_first(...), $fields['parts']));
        $dom = $this->render($fields);
        $urls = array_map(static fn(Element $a): ?string => $a->getAttribute('href'), iterator_to_array(
            $dom->querySelectorAll('a[href]'),
        ));
        $this->assertContains($download->out(false), $urls);
        $this->assertCount(2, $dom->querySelectorAll('input[type=text]'));
        $this->assertMatchesRegularExpression('/First:.*Read the attachment\..*Last:/s', $dom->textContent);
        $this->assertStringNotContainsString('private-key', $dom->ownerDocument->saveHtml($dom));
    }

    /** Сброс самостоятельного textarea возвращает исходные литералы с сохранением статуса принятой работы. */
    public function test_redo_standalone_textarea_restores_exact_prefill(): void {
        $initial = "\n  Черновик &#65; &amp; <em>строка</em>\n\nКонец.";
        $node = $this->multifill([self::part(0, 'body', $initial)], false);
        $initialfield = $this->one($this->render($this->fields($node)), 'textarea:not([readonly])');
        $this->assertSame($initial, $initialfield->textContent);

        $this->assertSame((string) FORMAT_PLAIN, $initialfield->getAttribute('data-sl-text-format'));
        $empty = self::saved(0, 1, ['textvalue' => '', 'textformat' => (int) FORMAT_PLAIN]);
        $node['work'] = self::submitted('multifill', [$empty], [
            'multifillmode' => 'textarea', 'editable' => true,
        ]);
        $editable = $this->one($this->render($this->fields($node)), 'textarea:not([readonly])');
        $this->assertSame('', $editable->textContent);

        $node['work'] = [
            'status' => ['completed' => true, 'peerreview' => null, 'teacherreview' => null],
            'editable' => true, 'values' => [], 'result' => null,
        ];
        $work = $this->render($this->fields($node));
        $reset = $this->one($work, 'textarea:not([readonly])');
        $this->assertSame($initial, $reset->textContent);
        $this->assertSame($initialfield->getAttribute('data-sl-logical-field-id'), $reset->getAttribute('data-sl-logical-field-id'));

        $node['work'] = self::submitted('multifill', [], ['multifillmode' => 'textarea']);
        $omitted = $this->render($this->fields($node));
        $this->assertNull($omitted->querySelector('textarea, label[for]'));
        $this->assertStringNotContainsString('Черновик', $omitted->textContent);
    }

    /** Сравнивает HTML-значение многострочного поля до работы и после действительно сохранённой пустой строки. */
    public function test_textarea_preserves_leading_lf_empty_parts_and_stored_empty_response(): void {
        $source = fixture_data::cases('phpunit/output/exercise-texts.json', ['textarea-first', 'textarea-last']);
        $node = $this->multifill([
            self::part(0, 'body', $source['textarea-first']),
            self::part(4, 'body', ''),
            self::part(7, 'body', $source['textarea-last']),
        ], false);
        $dom = $this->render($this->fields($node));
        $textarea = $this->one($dom, 'textarea');
        $this->assertSame("\n  One __ &amp;\n\n<em>three</em>.", $textarea->textContent);
        $this->assertNotSame('', $textarea->id);
        $this->assertNotSame('', trim($this->one($dom, 'label[for="' . $textarea->id . '"]')->textContent));
        $this->assertFalse($textarea->hasAttribute('readonly'));
        $node['work'] = self::submitted('multifill', [
            self::saved(0, 1, ['textvalue' => '', 'textformat' => (int) FORMAT_PLAIN]),
        ], ['multifillmode' => 'textarea']);
        $fields = $this->fields($node);
        $this->assertSame([], $fields['historyrows']);
        $accepted = $this->render($fields);
        $this->assertNull($accepted->querySelector('textarea, label[for], [data-sl-answer-editor]'));
        $this->assertStringNotContainsString('Missing', $accepted->textContent);
    }

    /** Нативный редактор хранит целый формат пары, в том числе FORMAT_MOODLE с нулевым значением. */
    public function test_editable_written_response_preserves_supported_format_and_exact_source(): void {
        $node = $this->multifill([self::part(0, 'body', 'Original exercise text.')], false);
        foreach ([
            [(int) FORMAT_MOODLE, "\nПервая строка &amp; &#65;\n\nКонец."],
            [(int) FORMAT_HTML, '<p>Réponse <em>déjà</em> rendue.</p>'],
        ] as [$format, $text]) {
            $node['work'] = self::submitted('multifill', [
                self::saved(0, 1, ['textvalue' => $text, 'textformat' => $format]),
            ], ['multifillmode' => 'textarea', 'editable' => true]);
            $dom = $this->render($this->fields($node));
            $editor = $this->one($dom, 'textarea[data-sl-answer-editor][data-sl-logical-field-id]:not([readonly])');
            $this->assertSame((string) $format, $editor->getAttribute('data-sl-text-format'));
            $this->assertSame($text, $editor->textContent);
            $this->one($dom, 'label[for="' . $editor->id . '"]');
            $this->assertNull($dom->querySelector('em'));
        }
    }

    /** Отступы вложенных шаблонов страницы не входят в начальное значение редактируемого поля. */
    public function test_lesson_renders_exact_initial_textarea_value(): void {
        $source = fixture_data::cases('phpunit/output/exercise-texts.json', ['nested-textarea-first', 'nested-textarea-last']);
        $node = $this->multifill([
            self::part(0, 'body', $source['nested-textarea-first']),
            self::part(4, 'body', ''),
            self::part(7, 'body', $source['nested-textarea-last']),
        ], false);
        $node['sortindex'] = 0;
        $dom = $this->render_lesson([$node]);
        $textarea = $this->one($dom, 'textarea[data-sl-answer-editor]');
        $this->assertSame("\nFirst _____\n\nLast line", $textarea->textContent);
        $this->assertStringContainsString('Exercise 1', $this->one($dom, 'h4 button[data-sl-disclosure]')->textContent);
        $this->assertNull($dom->querySelector('h6'));
    }

    /** Выводит те же узлы через полный шаблон страницы вместе с оболочками задания. */
    private function render_lesson(array $nodes): Element {
        global $PAGE;
        $page = [
            'sourceid' => 'practice', 'locator' => hash('sha256', 'practice'), 'title' => 'Practice',
            'sortindex' => 0, 'required' => true, 'completed' => false,
        ];
        $prepared = [
            'metadata' => [
                'lessonid' => $this->lessonid, 'contentid' => 1, 'sourceid' => 'Twelve',
                'title' => 'Fields', 'subtitle' => null, 'instancename' => 'Fields',
            ],
            'pages' => [$page],
            'page' => $page + [
                'nodes' => $nodes, 'selectedchoices' => [], 'viewkeys' => [], 'keepkeys' => [], 'branchkeys' => [],
                'navkey' => hash('sha256', 'practice navigation'),
            ],
            'managed' => null, 'failures' => [], 'navkey' => hash('sha256', 'practice navigation'),
            'footernavigation' => ['previous' => null, 'next' => null],
            'statistics' => [
                'known' => false, 'requiredwork' => 0, 'completedwork' => 0, 'requiredpages' => 0, 'completedpages' => 0,
                'firstsubmitted' => null, 'lastsubmitted' => null, 'finishedsubmitted' => null,
            ],
        ];
        $renderer = $PAGE->get_renderer('core');
        $context = lesson::export($renderer, (int) $this->context->instanceid, course_get_url($PAGE->course), $prepared, [
            'hidecompleted' => false, 'autoexpand' => true, 'expandmedia' => false, 'subtitles' => false,
            'editable' => true, 'navigation' => 'contents',
        ]);
        $html = $renderer->render_from_template('mod_smoothlingua/lesson', $context);
        $document = HTMLDocument::createFromString('<!doctype html><meta charset="utf-8">' . $html);
        return $document->body;
    }

    /** Два режима multifill делят ряд номеров, сохраняя свой заголовок и собственные контролы. */
    public function test_multifill_shells_use_one_heading_per_nested_block_and_keep_standalone_h4(): void {
        $manual = "\nWrite &#65; &amp; <b>literally</b>.";
        $cmid = $this->context->instanceid;
        $task = $this->node('task', [self::part(0, 'title', 'Practice')]);
        $firstid = $this->nodeid + 1;
        $cases = [
            [true, '', 'Task 1'],
            [false, 'Named &#65; &amp; <b>block</b>', 'Named &#65; &amp; <b>block</b>'],
            [false, '', 'Task 3'],
            [true, '0', '0'],
        ];
        foreach ($cases as $offset => [$inline, $title]) {
            $node = $this->multifill([self::part(1, 'body', $inline ? 'Fill _____ then _____.' : $manual)], $inline, $inline
                ? [5, 16] : []);
            if ($title !== '') {
                array_unshift($node['data'], self::part(0, 'title', $title, 'Retained heading hint.'));
            }
            $node['headingordinal'] = $offset + 1;
            $node['nodeid'] = $firstid + $offset;
            $node['sortindex'] = $offset;
            $node['sourceid'] = 'fill-' . $offset;
            $node['locator'] = hash('sha256', $node['sourceid']);
            $task['nodes'][] = $node;
        }
        $standalone = $this->node('question', [
            self::part(0, 'title', 'Independent &#65;', 'Independent hint.'),
            self::part(1, 'body', 'A separate question?'),
        ]);
        $standalone['nodeid'] = $firstid + count($cases);
        $standalone['sourceid'] = 'independent';
        $standalone['locator'] = hash('sha256', $standalone['sourceid']);
        $dom = $this->render_lesson([$task, $standalone]);
        $this->assertCount(4, $dom->querySelectorAll('h6'));
        foreach ($cases as $offset => [$inline, $title, $expected]) {
            $block = $this->one($dom, "#smoothlingua-node-$cmid-" . ($firstid + $offset));
            $heading = $this->one($block, 'h6');
            $this->assertSame($expected, trim($this->one($heading, '[data-sl-card-title-text]')->textContent));
            $this->one($heading, '[data-sl-card-icon][aria-hidden="true"]');
            $this->assertNull($heading->querySelector('input, textarea, label, b'));
            $this->assertNull($block->querySelector('[data-sl-work-result], [data-sl-work-perfect]'));
            if ($title !== '') {
                $this->assertSame(1, substr_count($block->textContent, $title));
                $this->assertSame(1, substr_count($block->textContent, 'Retained heading hint.'));
            }
            if ($inline) {
                $this->assertCount(2, $block->querySelectorAll('input[type=text]'));
                $this->assertNull($block->querySelector('[data-sl-answer-editor]'));
            } else {
                $textarea = $this->one($block, 'textarea[data-sl-answer-editor]');
                $this->assertSame($manual, $textarea->textContent);
                $this->one($block, 'label[for="' . $textarea->id . '"]');
                $this->assertSame((string) FORMAT_PLAIN, $textarea->getAttribute('data-sl-text-format'));
            }
        }
        $independent = $this->one($dom, "#smoothlingua-node-$cmid-" . $standalone['nodeid']);
        $this->one($independent, 'h4 button[data-sl-disclosure]');
        $this->assertSame(1, substr_count($independent->textContent, 'Independent &#65;'));
        $this->assertSame(1, substr_count($independent->textContent, 'Independent hint.'));
        $this->assertNull($independent->querySelector('h6'));
        $this->assertSame('A separate question?', trim($this->one($independent, 'label[for]')->textContent));
    }

    /** Допущенный форматированный ручной ответ находится в статической области, именованной H6. */
    public function test_submitted_manual_multifill_uses_static_answer_with_heading_reference(): void {
        $node = $this->multifill([self::part(0, 'body', 'Author seed.')], false);
        $node['headingordinal'] = 2;
        $node['work'] = self::submitted('multifill', [self::saved(0, 1, [
            'textvalue' => '<p>Read <em>this</em></p><ul><li>One item</li></ul>', 'textformat' => (int) FORMAT_HTML,
        ])], ['multifillmode' => 'textarea', 'result' => ['correctunits' => 0, 'totalunits' => 0]]);
        $task = $this->node('task', [self::part(0, 'title', 'Practice')]);
        $task['nodeid'] = $this->nodeid + 1;
        $task['nodes'] = [$node];
        $dom = $this->render_lesson([$task]);
        $block = $this->one($dom, '#smoothlingua-node-' . $this->context->instanceid . '-' . $this->nodeid);
        $heading = $this->one($block, 'h6[id]');
        $this->assertStringContainsString('Task 2', $heading->textContent);
        $this->assertStringNotContainsString('%', $heading->textContent);
        $this->assertNull($block->querySelector('textarea, label[for], [data-sl-answer-editor], [data-sl-work-perfect]'));
        $answer = $this->one($block, '[aria-labelledby~="' . $heading->id . '"] p > em');
        $this->assertSame('this', $answer->textContent);
        $this->assertSame('One item', $this->one($block, 'ul > li')->textContent);
        $this->assertStringNotContainsString('Author seed.', $block->textContent);
    }

    /** Округлённый итог конкретного автоматического блока не дублируется и сохраняет адрес отметки. */
    public function test_nested_inline_multifill_moves_only_its_local_score_into_heading(): void {
        $node = $this->multifill([self::part(0, 'body', 'Try _____ then _____.')], true, [4, 15]);
        $node['headingordinal'] = 3;
        $result = ['correctunits' => 24999, 'totalunits' => 25000];
        $node['work'] = self::submitted('multifill', [
            self::saved(0, 1, ['textvalue' => 'Saved', 'iscorrect' => true]),
        ], [
            'multifillmode' => 'inline', 'result' => $result,
            'marks' => [['scope' => 'field', 'inputindex' => 2, 'mark' => 'missing']],
        ]);
        $task = $this->node('task', [self::part(0, 'title', 'Practice')]);
        $task['nodeid'] = $this->nodeid + 1;
        $task['nodes'] = [$node];
        $blockid = 'smoothlingua-node-' . $this->context->instanceid . '-' . $this->nodeid;
        $block = $this->one($this->render_lesson([$task]), '#' . $blockid);
        $heading = $this->one($block, 'h6');
        $this->assertStringContainsString('Task 3', $heading->textContent);
        $score = '24999 of 25000 correct (100.00%)';
        $this->assertStringContainsString($score, $heading->textContent);
        $this->assertSame(1, substr_count($block->textContent, $score));
        $this->assertNull($block->querySelector('[data-sl-work-perfect], [data-sl-answer-editor]'));
        $this->assertCount(2, $block->querySelectorAll('input[type=text][readonly]'));
        $this->assertSame('Saved', $this->one($block, "#$blockid-input-1")->getAttribute('value'));
        $missing = $this->one($block, "#$blockid-input-2");
        $this->assertSame("$blockid-input-2-mark", $missing->getAttribute('aria-describedby'));
        $this->assertSame('Missing', trim($this->one($block, "#$blockid-input-2-mark")->textContent));
    }

    /** Пример контекста из документации шаблона не попадает в текст упражнения. */
    public function test_question_shows_no_template_documentation(): void {
        $node = $this->node('question', [self::part(0, 'body', 'Independent question?')]);
        $dom = $this->render($this->fields($node));
        $this->assertStringContainsString('Independent question?', $dom->textContent);
        $this->assertStringNotContainsString('"historyrows":', $dom->textContent);
        $this->assertStringNotContainsString('"resulttext":', $dom->textContent);
    }

    /** @return array<string,array{string,string}> Тип выбора и его нативный контрол. */
    public static function choice_types(): array {
        return ['один' => ['singleChoice', 'radio'], 'несколько' => ['multipleChoice', 'checkbox']];
    }

    /**
     * Проверяет одно нативное имя группы и адрес единственной локальной отметки.
     *
     * @param Element $group Нативный fieldset.
     * @param string $title Готовое имя группы в текущей локали.
     * @param string|null $mark Явная отметка именно этой группы.
     */
    private function assert_choice_heading(Element $group, string $title, ?string $mark = null): void {
        $legend = $this->one($group, 'legend');
        $this->assertTrue($legend->isSameNode($group->firstElementChild));
        $this->assertFalse($group->hasAttribute('aria-label'));
        $this->assertFalse($group->hasAttribute('aria-labelledby'));
        $this->assertCount(1, $group->querySelectorAll('h6'));
        $heading = $this->one($group, 'legend > h6');
        $this->assertFalse($heading->hasAttribute('tabindex'));
        $this->assertFalse($heading->matches('[hidden], [aria-hidden="true"], .visually-hidden'));
        $this->assertSame($title, $this->one($heading, '[data-sl-card-title-text]')->textContent);
        $this->assertSame(1, substr_count($group->textContent, $title));
        $this->assertCount(0, $heading->querySelectorAll('input, label, [data-sl-work-result]'));
        if ($mark !== null) {
            $this->assertSame($mark, trim($this->one($group, 'legend > h6 > [data-sl-work-mark]')->textContent));
        } else {
            $this->assertCount(0, $heading->querySelectorAll('[data-sl-work-mark]'));
        }
        $name = $mark === null ? $title : "$title $mark";
        $this->assertSame($name, preg_replace('/\s+/u', ' ', trim($legend->textContent)));
    }

    /**
     * Одинаковые видимые подписи и подсказки принадлежат разным экземплярам.
     *
     * @param string $type Тип ноды.
     * @param string $control Тип нативного поля.
     */
    #[DataProvider('choice_types')]
    public function test_choice_options_are_numbered_and_labelled_within_each_widget(string $type, string $control): void {
        $instruction = 'Pick <em>one</em> &amp; &#65;.';
        $options = self::collection(8, 'options', ['One', 'Same', 'Same', ''], [null, 'Repeat hint', 'Repeat hint']);
        $node = $this->node($type, [self::part(2, 'instruction', $instruction), $options]);
        foreach (['north', 'south'] as $id) {
            $dom = $this->render($this->fields($node, $id));
            $fieldset = $this->one($dom, 'fieldset');
            $this->assert_choice_heading($fieldset, $instruction);
            $this->assertCount(0, $dom->querySelectorAll('em, [data-sl-work-mark], [data-sl-work-result]'));
            $this->assertCount(4, $fieldset->querySelectorAll('label'));
            $inputs = $fieldset->querySelectorAll('input[type="' . $control . '"][data-sl-field]:not([checked]):not([disabled])');
            $this->assertCount(4, $inputs);
            $name = $id . '-input-1';
            foreach (['One', 'Same', 'Same', 'Option 4'] as $offset => $label) {
                $number = (string) ($offset + 1);
                $choiceid = "$name-choice-$number";
                $input = $this->one($dom, "#$choiceid");
                $this->assertTrue($input->isSameNode($inputs->item($offset)));
                $this->assertSame($name, $input->getAttribute('name'));
                $this->assertSame($number, $input->getAttribute('value'));
                $this->assertSame($number, $input->getAttribute('data-sl-choice-index'));
                $this->assertSame($label, trim($this->one($fieldset, 'label[for="' . $choiceid . '"]')->textContent));
                $this->assertSame($label === 'Same' ? "Same (option $number)" : null, $input->getAttribute('aria-label'));
                if ($label === 'Same') {
                    $this->assertSame("$choiceid-hint", $input->getAttribute('aria-describedby'));
                    $this->assertSame('Repeat hint', trim($this->one($fieldset, "#$choiceid-hint")->textContent));
                }
            }
            $this->assertSame(2, substr_count($fieldset->textContent, 'Repeat hint'));
        }
        $fallback = $type === 'singleChoice' ? 'Single choice' : 'Multiple choice';
        $node = $this->node($type, [$options]);
        $this->assert_choice_heading($this->one($this->render($this->fields($node)), 'fieldset'), $fallback);
    }

    /** Для каждой левой стороны ищутся оба правых варианта и ровно одна своя сохранённая пара. */
    public function test_matching_allows_the_same_option_in_two_distinct_native_groups(): void {
        $node = $this->node('matching', [
            self::collection(3, 'items', ['Left A', 'Left B', ''], ['Hint A', 'Hint B', 'Hint C']),
            self::collection(8, 'options', ['Right A', 'Right B'], [null, 'Right hint']),
        ]);
        $node['work'] = self::submitted('matching', [
            self::saved(0, 1, ['itemlabel' => 'Left A', 'choicelabel' => 'Right B', 'choiceindex' => 2, 'iscorrect' => true]),
            self::saved(5, 2, ['itemlabel' => 'Left B', 'choicelabel' => 'Right B', 'choiceindex' => 2, 'iscorrect' => false]),
        ], [
            'marks' => [
                ['scope' => 'group', 'inputindex' => 1, 'mark' => 'correct'],
                ['scope' => 'group', 'inputindex' => 2, 'mark' => 'incorrect'],
                ['scope' => 'group', 'inputindex' => 3, 'mark' => 'missing'],
            ],
        ]);
        $fields = $this->fields($node);
        $this->assertSame([], $fields['historyrows']);
        $dom = $this->render($fields);
        $groups = $dom->querySelectorAll('fieldset');
        $this->assertCount(3, $groups);
        $this->assertCount(3, $dom->querySelectorAll('h6'));
        $this->assertCount(5, $dom->querySelectorAll('[data-sl-work-mark]'));
        $expected = [['Left A', 'Hint A', 'Correct'], ['Left B', 'Hint B', 'Incorrect'], ['Item 3', 'Hint C', 'Missing']];
        foreach ($expected as $offset => [$title, $hint, $mark]) {
            $index = (string) ($offset + 1);
            $name = "widget-input-$index";
            $group = $groups->item($offset);
            $this->assertSame($index, $group->getAttribute('data-sl-input-index'));
            $this->assert_choice_heading($group, $title, $mark);
            $this->assertSame("$name-hint", $group->getAttribute('aria-describedby'));
            $this->assertSame($hint, trim($this->one($group, "#$name-hint")->textContent));
            $this->assertCount(2, $group->querySelectorAll('input[type=radio][disabled][name="' . $name . '"]'));
            $this->assertCount(2, $group->querySelectorAll('label'));
            $this->one($dom, "#$name-choice-1");
            $this->assertSame('Right A', trim($this->one($group, 'label[for="' . $name . '-choice-1"]')->textContent));
            $choiceid = "$name-choice-2";
            $input = $this->one($dom, "#$choiceid");
            $this->assertSame('Right B', trim($this->one($group, 'label[for="' . $choiceid . '"]')->textContent));
            $this->assertSame('Right hint', trim($this->one($group, "#$choiceid-hint")->textContent));
            if ($index === '3') {
                $this->assertCount(0, $group->querySelectorAll('input[checked]'));
                $this->assertSame("$choiceid-hint", $input->getAttribute('aria-describedby'));
            } else {
                $this->assertTrue($input->isSameNode($this->one($group, 'input[checked]')));
                $this->assertSame("$choiceid-hint $choiceid-mark", $input->getAttribute('aria-describedby'));
                $this->assertSame($mark, trim($this->one($group, "#$choiceid-mark[data-sl-work-mark]")->textContent));
            }
        }
    }

    /** Авторское название заменяет оболочку только при совпадении с готовым нативным именем группы. */
    public function test_choice_consumes_author_title_and_preserves_its_hint_without_renaming_group(): void {
        $instruction = 'Choose <em>A</em> &amp; &#65;.';
        foreach ([[$instruction, true], ['Option label B', false]] as [$title, $usesauthortitle]) {
            $node = $this->node('singleChoice', [
                self::part(1, 'title', $title, 'Original title hint'),
                self::part(2, 'instruction', $instruction),
                self::collection(3, 'options', ['Option label A', 'Option label B']),
            ]);
            $heading = ['nested' => true, 'authortitle' => $title, 'cardtype' => false];
            $fields = exercise_fields::export($node, 'widget', $this->context, $heading, false);
            $this->assertNull($fields['error']);
            $this->assertSame($usesauthortitle, $fields['usesauthortitle']);
            $dom = $this->render($fields);
            $this->assert_choice_heading($this->one($dom, 'fieldset'), $instruction);
            $this->assertSame(1, substr_count($dom->textContent, $title));
            $this->assertSame(1, substr_count($dom->textContent, 'Original title hint'));
            $this->assertLessThan(strpos($dom->textContent, $instruction), strpos($dom->textContent, 'Original title hint'));
        }
    }

    /** Два режима сортировки имеют стабильный исходный банк, разные места и нативные действия. */
    public function test_ordering_bank_is_repeatable_and_destinations_are_native_buttons(): void {
        $items = self::collection(12, 'items', ['Amber', 'Blue', 'Amber'], [null, 'Cool tone', null]);
        foreach ([false, true] as $named) {
            $data = [$items];
            if ($named) {
                $data[] = self::collection(17, 'positions', ['2', '1']);
            }
            $node = $this->node('ordering', $data);
            $fields = $this->fields($node);
            $ordering = $fields['parts'][0]['ordering'];
            $this->assertTrue($ordering['editable']);
            $this->assertSame($named, $ordering['groupsmode']);
            $bank = array_column($ordering['bank'], 'inputindex');
            $this->assertNotSame([1, 2, 3], $bank);
            $sorted = $bank;
            sort($sorted);
            $this->assertSame([1, 2, 3], $sorted);
            $this->assertSame($bank, array_column($this->fields($node)['parts'][0]['ordering']['bank'], 'inputindex'));
            $destinations = $ordering['destinations'];
            $this->assertSame($named ? [1, 2] : [1, 2, 3], array_column($destinations, 'choiceindex'));
            if ($named) {
                $this->assertSame(['2', '1'], array_column($destinations, 'label'));
            }
            $dom = $this->render($fields);
            $headings = array_map(
                static fn(Element $heading): string => trim($heading->textContent),
                iterator_to_array($dom->querySelectorAll('h6')),
            );
            $this->assertContains('Unassigned', $headings);
            $this->assertContains($named ? 'Groups' : 'Positions', $headings);
            $buttons = $dom->querySelectorAll('button[type=button][aria-pressed=false]');
            $this->assertCount(3, $buttons);
            foreach ($bank as $offset => $index) {
                $this->assertStringContainsString(['Amber', 'Blue', 'Amber'][$index - 1], $buttons->item($offset)->textContent);
            }
            $this->assertSame(3, count(array_unique(array_column($ordering['bank'], 'accessiblelabel'))));
            foreach ($destinations as $destination) {
                $this->assertSame([], $destination['items']);
                $label = html_entity_decode($destination['actionlabel'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $this->assertNotSame('', trim($label));
                $matches = array_filter(
                    iterator_to_array($dom->querySelectorAll('button[type=button]')),
                    static fn(Element $button): bool => ($button->getAttribute('aria-label') ?? trim($button->textContent)) === $label,
                );
                $this->assertCount(1, $matches, $label);
            }
            $this->assertStringContainsString('Reset positions', $dom->textContent);
        }
    }

    /** Исходное место и порядок внутри группы читаются по независимым координатам. */
    public function test_ordering_restores_partial_group_values_and_two_placement_mark_addresses(): void {
        $node = $this->node('ordering', [
            self::collection(2, 'items', ['Alpha', 'Bravo', 'Charlie']),
            self::collection(6, 'positions', ['Older', 'Newer']),
        ]);
        $node['work'] = self::submitted('ordering', [
            self::saved(0, 1, ['itemlabel' => 'Alpha', 'choicelabel' => 'Newer', 'choiceindex' => 2, 'placeindex' => 2]),
            self::saved(3, 3, ['itemlabel' => 'Charlie', 'choicelabel' => 'Newer', 'choiceindex' => 2, 'placeindex' => 1]),
        ], ['marks' => [
            ['scope' => 'placement', 'inputindex' => null, 'choiceindex' => 1, 'mark' => 'missing'],
            ['scope' => 'placement', 'inputindex' => 3, 'choiceindex' => 2, 'mark' => 'correct'],
        ]]);
        $fields = $this->fields($node);
        $ordering = $fields['parts'][0]['ordering'];
        $this->assertFalse($ordering['editable']);
        $this->assertSame([2], array_column($ordering['bank'], 'inputindex'));
        [$older, $newer] = $ordering['destinations'];
        $this->assertSame([], $older['items']);
        $this->assertSame('Missing', $older['mark']);
        $this->assertSame([3, 1], array_column($newer['items'], 'inputindex'));
        $this->assertSame('Correct', $newer['items'][0]['mark']);
        $dom = $this->render($fields);
        $this->assertNull($dom->querySelector('button:not([disabled])'));
        $this->assertSame([], $fields['historyrows']);
        $this->assertMatchesRegularExpression('/Newer.*Charlie.*Alpha/s', $dom->textContent);
        $this->assertSame(1, substr_count($dom->textContent, 'Missing'));
        $this->assertSame(1, substr_count($dom->textContent, 'Correct'));
    }

    /** Сохраняет разметку и исходные адреса четырёх блоков после сдачи, чтения и повтора. */
    public function test_ordering_headings_follow_the_published_task_and_current_work(): void {
        $contentid = $this->publish_ordering_fixture();
        [$prepared, $before] = $this->ordering_page(true);
        $ids = $this->assert_ordering_headings($before);
        $this->assertSame($ids, $this->ordering_heading_ids_in_russian());
        $owner = $this->one($before, '[data-sl-node-source="ordering-owner"]');
        $this->assertNull($owner->querySelector('[data-sl-work-result], [data-sl-work-mark]'));
        foreach ($owner->querySelectorAll('[data-sl-ordering]') as $widget) {
            $this->assert_ordering_editable($widget);
        }

        $request = $this->ordering_request($prepared, $contentid, 'ordering-owner');
        $request['input'] = [
            self::ordering_values('numbered-first', [[1, 1], [2, 2], [3, 3], [4, 4], [5, 5]]),
            self::ordering_values('grouped-second', [[1, 1, 2], [2, 1, 1], [4, 1, 3], [5, 2, 1]]),
            self::ordering_values('numbered-third', [[1, 1], [2, 2], [3, 4]]),
            self::ordering_values('grouped-fourth', [[4, 1, 1], [1, 2, 1]]),
        ];
        [$after, $version] = $this->ordering_action($request);
        $scores = ['5 of 5 correct (100.00%)', '3 of 5 correct (60.00%)', '2 of 5 correct (40.00%)', '0 of 5 correct (0.00%)'];
        foreach ([$after, $this->ordering_page()[1]] as $current) {
            $this->assertSame($ids, $this->assert_ordering_headings($current, $scores));
            $this->assert_ordering_partial_feedback($current);
            $currentowner = $this->one($current, '[data-sl-node-source="ordering-owner"]');
            $this->assertNull($currentowner->querySelector('[data-sl-work-perfect]'));
        }

        $request['operation'] = 'redo';
        $request['input'] = [];
        $request['workversion'] = $version;
        $request['requestid'] = bin2hex(random_bytes(16));
        [$retry, $version] = $this->ordering_action($request);
        $this->assertSame($ids, $this->assert_ordering_headings($retry));
        $this->assertNull($retry->querySelector('[data-sl-work-perfect]'));
        foreach ($retry->querySelectorAll('[data-sl-ordering]') as $widget) {
            $this->assert_ordering_editable($widget);
        }
        $this->assert_ordering_full_retry($request, $version, $ids);
    }

    /** Полная повторная сдача сохраняет номера, точный итог и исходные адреса в обоих режимах. */
    private function assert_ordering_full_retry(array $request, int $version, array $ids): void {
        $request['operation'] = 'submit';
        $request['workversion'] = $version;
        $request['requestid'] = bin2hex(random_bytes(16));
        $numbered = [[1, 1], [2, 2], [3, 3], [4, 4], [5, 5]];
        $grouped = [[1, 1, 3], [2, 1, 1], [3, 1, 2], [4, 2, 2], [5, 2, 1]];
        $request['input'] = [
            self::ordering_values('numbered-first', $numbered),
            self::ordering_values('grouped-second', $grouped),
            self::ordering_values('numbered-third', $numbered),
            self::ordering_values('grouped-fourth', $grouped),
        ];
        [$dom] = $this->ordering_action($request);
        $this->assertSame($ids, $this->assert_ordering_headings($dom, array_fill(0, 4, '5 of 5 correct (100.00%)')));
        $owner = $this->one($dom, '[data-sl-node-source="ordering-owner"]');
        $this->assertSame('20 of 20 correct (100.00%)', trim($this->one($owner, 'p[data-sl-work-result]')->textContent));
        $redo = $this->one($owner, 'button[data-sl-work-action="redo"]');
        $praise = $this->one($owner, 'span[data-sl-work-perfect]');
        $this->assertSame(get_string('playerwelldone', 'mod_smoothlingua'), trim($praise->textContent));
        $this->assertNull($redo->querySelector('[data-sl-work-perfect]'));
        $this->assertCount(4, $owner->querySelectorAll('[data-sl-ordering][data-sl-ordering-editable="false"]'));
        $this->assertCount(20, $owner->querySelectorAll('[data-sl-ordering-destination] [data-sl-ordering-item]'));
        $this->assertNull($owner->querySelector('[data-sl-ordering-bank] [data-sl-ordering-item]'));
    }

    /** Отличает сохранённый свободный результат 0/0 от проверенного нуля и результата самостоятельной карточки. */
    public function test_ordering_free_status_and_standalone_score_have_distinct_scopes(): void {
        $contentid = $this->publish_ordering_fixture();
        [$prepared] = $this->ordering_page(true);
        $free = $this->ordering_request($prepared, $contentid, 'ordering-neighbor');
        $free['input'] = [self::ordering_values('neighbor-ordering', [[1, 2]])];
        [$dom] = $this->ordering_action($free);
        $node = $this->one($dom, '[data-sl-node-source="neighbor-ordering"]');
        $widget = $this->one($node, '[data-sl-ordering][data-sl-ordering-editable="false"]');
        $heading = $this->one($widget, 'h6[data-sl-ordering-heading]');
        $this->assertSame('Task 1', trim($this->one($heading, '[data-sl-ordering-heading-text]')->textContent));
        $this->assertNull($node->querySelector('[data-sl-work-result], [data-sl-work-mark], button'));
        $this->one($widget, '[data-sl-ordering-destination="2"] [data-sl-ordering-item="1"]');
        $status = $widget->lastElementChild;
        $this->assertSame('p', $status->localName);
        $this->assertSame('No automatic check result', trim($status->textContent));
        $this->assertSame(1, substr_count($node->textContent, 'No automatic check result'));

        $standalone = $this->ordering_request($prepared, $contentid, 'ordering-standalone');
        $standalone['input'] = [self::ordering_values('ordering-standalone', [[1, 1], [2, 2]])];
        [$fragment] = $this->ordering_action($standalone);
        foreach ([$fragment, $this->ordering_page()[1]] as $current) {
            $card = $this->one($current, '[data-sl-node-source="ordering-standalone"]');
            $heading = $this->one($card, 'h4');
            $this->assertStringContainsString('Standalone sequence', $heading->textContent);
            $this->assertNull($card->querySelector('[data-sl-ordering-heading]'));
            $score = '2 of 2 correct (100.00%)';
            $this->assertSame($score, trim($this->one($card, 'p[data-sl-work-result]')->textContent));
            $this->assertSame(1, substr_count($card->textContent, $score));
        }
    }

    /** Проверяет заголовок конкретного исходного виджета, его иконку, списки и единственную числовую подпись. */
    private function assert_ordering_headings(Element $dom, array $scores = [], bool $russian = false): array {
        $owner = $this->one($dom, '[data-sl-node-source="ordering-owner"]');
        $sources = ['numbered-first', 'grouped-second', 'numbered-third', 'grouped-fourth'];
        $headings = $owner->querySelectorAll('[data-sl-ordering-heading]');
        $this->assertCount(4, $headings);
        $ids = [];
        foreach ($sources as $offset => $source) {
            $node = $this->one($owner, '[data-sl-node-source="' . $source . '"]');
            $named = $offset % 2 === 1;
            $mode = $named ? 'groups' : 'positions';
            $widget = $this->one($node, '[data-sl-ordering][data-sl-ordering-mode="' . $mode . '"]');
            $heading = $this->one($widget, 'h6[data-sl-ordering-heading]');
            $this->assertSame($headings->item($offset), $heading);
            $this->assertSame($widget->firstElementChild, $heading);
            $this->assertNotSame('', $heading->id);
            $this->one($dom, '[id="' . $heading->id . '"]');
            $ids[] = $heading->id;
            $this->assertCount(3, $node->querySelectorAll('h6'));
            $this->assert_ordering_title($node, $heading, $offset, $scores[$offset] ?? null, $russian);
            $this->assert_ordering_service_headings($widget, $named, $russian);
        }
        $this->assertCount(4, array_unique($ids));
        return $ids;
    }

    /** Проверяет различие системного типа, собственного заголовка и литеральных авторских данных. */
    private function assert_ordering_title(Element $node, Element $heading, int $offset, ?string $score, bool $russian): void {
        $text = $this->one($heading, 'span[data-sl-ordering-heading-text]');
        $expected = ($russian ? 'Задание ' : 'Task ') . ($offset + 1);
        $title = [1 => 'Sort <em>&#65;</em> &amp; {$a->result}', 2 => 'Weather sequence'][$offset] ?? null;
        if ($title !== null) {
            $expected .= ' — ' . $title;
            $this->assertSame(1, substr_count($node->textContent, $title));
        }
        if ($offset === 1) {
            $hint = 'Keep the title hint here.';
            $this->assertSame(1, substr_count($node->textContent, $hint));
            $this->assertLessThan(strpos($node->textContent, $title), strpos($node->textContent, $hint));
            $this->assertNull($node->querySelector('em'));
        }
        if ($score !== null) {
            $expected .= ' — ' . $score;
            $this->assertSame(1, substr_count($node->textContent, $score));
        } else {
            $this->assertStringNotContainsString('%', $node->textContent);
        }
        $this->assertNull($node->querySelector('[data-sl-work-result], [data-sl-work-history]'));
        $icon = $this->one($heading, '[data-sl-card-icon][aria-hidden="true"]');
        $label = $this->one($heading, 'span.visually-hidden');
        $this->assertSame($russian ? 'Упорядочивание' : 'Ordering', trim($label->textContent));
        $this->assertSame($icon, $label->previousElementSibling);
        $this->assertSame($label, $text->previousElementSibling);
        $this->assertSame($expected, trim($text->textContent));
    }

    /** Списки банка и мест по-прежнему получают имена от собственных служебных H6. */
    private function assert_ordering_service_headings(Element $widget, bool $named, bool $russian): void {
        $bank = $this->one($widget, 'ul[data-sl-ordering-bank][aria-labelledby]');
        $destinations = $this->one($widget, 'ul[aria-labelledby]:has(> [data-sl-ordering-destination])');
        $banktitle = $russian ? 'Неразмещённые' : 'Unassigned';
        $destinationtitle = $named ? get_string('groups') : ($russian ? 'Позиции' : 'Positions');
        foreach ([[$bank, $banktitle], [$destinations, $destinationtitle]] as [$list, $label]) {
            $id = $list->getAttribute('aria-labelledby');
            $heading = $this->one($widget, 'h6[id="' . $id . '"]:not([data-sl-ordering-heading])');
            $this->assertSame($label, trim($heading->textContent));
        }
    }

    /** У редактируемого блока остаются входы по исходным номерам и возможность вернуть или сбросить размещение. */
    private function assert_ordering_editable(Element $widget): void {
        $this->assertSame('true', $widget->getAttribute('data-sl-ordering-editable'));
        for ($index = 1; $index <= 5; $index++) {
            $this->one($widget, '[data-sl-ordering-bank] [data-sl-ordering-item="' . $index . '"]'
                . ' button[data-sl-ordering-select][aria-pressed="false"]:not([disabled])');
        }
        $this->one($widget, 'button[data-sl-ordering-reset]:not([disabled])');
        $this->one($widget, 'button[data-sl-ordering-return]:not([disabled])');
        $this->assertNull($widget->querySelector('[data-sl-work-mark]'));
    }

    /** Проверяет общий итог, сохранённый порядок, пустое место и отметки отдельных адресов. */
    private function assert_ordering_partial_feedback(Element $dom): void {
        $owner = $this->one($dom, '[data-sl-node-source="ordering-owner"]');
        $total = $this->one($owner, 'p[data-sl-work-result]');
        $this->assertSame('10 of 20 correct (50.00%)', trim($total->textContent));
        $this->assertCount(4, $owner->querySelectorAll('[data-sl-ordering][data-sl-ordering-editable="false"]'));
        $this->assertNull($owner->querySelector('[data-sl-ordering] button:not([disabled])'));
        $group = $this->one($owner, '[data-sl-node-source="grouped-second"] [data-sl-ordering-destination="1"]');
        $items = $group->querySelectorAll('[data-sl-ordering-item]');
        $this->assertCount(3, $items);
        foreach ([[2, 'Correct'], [1, 'Correct'], [4, 'Incorrect']] as $offset => [$index, $mark]) {
            $item = $items->item($offset);
            $this->assertSame((string) $index, $item->getAttribute('data-sl-ordering-item'));
            $this->assertSame($mark, trim($this->one($item, '[data-sl-work-mark]')->textContent));
        }
        $numbered = $this->one($owner, '[data-sl-node-source="numbered-third"]');
        $empty = $this->one($numbered, '[data-sl-ordering-destination="3"]');
        $this->assertNull($empty->querySelector('[data-sl-ordering-item]'));
        $this->assertSame('Missing', trim($this->one($empty, '[data-sl-work-mark]')->textContent));
        $missing = $this->one($numbered, '[data-sl-ordering-bank] [data-sl-ordering-item="4"] [data-sl-work-mark]');
        $this->assertSame('Missing', trim($missing->textContent));
        $wrong = $this->one($numbered, '[data-sl-ordering-destination="4"] [data-sl-ordering-item="3"] [data-sl-work-mark]');
        $this->assertSame('Incorrect', trim($wrong->textContent));
    }

    /** Публикует строки урока в CM теста и входит учащимся, которому разрешена сдача. */
    private function publish_ordering_fixture(): int {
        global $DB, $PAGE;
        $this->preventResetByRollback();
        $document = fixture_data::json('phpunit/ordering/four-blocks.json')['document'];
        $contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $this->lessonid, 'version' => $document['version'], 'formatversion' => '1.0',
            'renderformat' => 'multifill', 'title' => $document['title'], 'linecount' => $document['lineCount'],
            'sourcecreatedat' => $document['createdAt'], 'status' => 'published',
        ]);
        $source = $document['pages'][0];
        $pageid = (int) $DB->insert_record('smoothlingua_page', [
            'contentid' => $contentid, 'sourceid' => $source['id'], 'sourcekey' => hash('sha256', $source['id']),
            'title' => $source['title'], 'sortindex' => 0,
        ]);
        $position = 0;
        $this->place_ordering_fixture($source['nodes'], $contentid, $pageid, $position);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $this->lessonid]);
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $PAGE->course->id, 'student');
        $this->setUser($student);
        return $contentid;
    }

    /** Сохраняет дерево в авторском preorder с постоянными исходными ID. */
    private function place_ordering_fixture(array $nodes, int $contentid, int $pageid, int &$position, ?int $parent = null): void {
        global $DB;
        foreach ($nodes as $node) {
            $id = $DB->insert_record('smoothlingua_node', [
                'lessonid' => $this->lessonid, 'sourceid' => $node['id'], 'sourcekey' => hash('sha256', $node['id']),
            ]);
            $placement = (int) $DB->insert_record('smoothlingua_nodecontent', [
                'nodeid' => $id, 'contentid' => $contentid, 'pageid' => $pageid, 'parentid' => $parent,
                'sortindex' => $position++, 'nodetype' => $node['type'],
                'checkable' => $node['flags']['checkable'] ?? null, 'stepped' => $node['flags']['stepped'] ?? null,
            ]);
            $dataorder = 0;
            $this->write_ordering_parts($node['data'], $placement, $dataorder);
            $this->place_ordering_fixture($node['nodes'], $contentid, $pageid, $position, $placement);
        }
    }

    /** Сохраняет прямые данные виджетов, включая подсказки, коллекции и эталонные адреса. */
    private function write_ordering_parts(array $data, int $placement, int &$order, ?int $parent = null): void {
        global $DB;
        foreach ($data as $part) {
            $value = $part['value'];
            $dataid = (int) $DB->insert_record('smoothlingua_data', [
                'nodecontentid' => $placement, 'parentid' => $parent, 'sortindex' => $order++,
                'datatype' => $part['type'], 'datarole' => $part['role'],
                'textvalue' => text_storage::encode(is_string($value) ? $value : null),
                'hint' => text_storage::encode($part['hint']),
            ]);
            if (is_array($value)) {
                $this->write_ordering_parts($value, $placement, $order, $dataid);
            }
            foreach ($part['answers'] as $index => $answer) {
                $DB->insert_record('smoothlingua_answerkey', [
                    'dataid' => $dataid, 'sortindex' => $index, 'answertext' => text_storage::encode($answer),
                ]);
            }
        }
    }

    /** Возвращает разрешённую страницу и её полный HTML из штатного шаблона. */
    private function ordering_page(bool $openview = false): array {
        global $PAGE, $USER;
        $cm = get_fast_modinfo($PAGE->course)->get_cm($this->context->instanceid);
        $prepared = page_view::prepare(
            $cm, $this->context, (int) $USER->id, page_view::parse_request(['pageid' => 'ordering-page']), openview: $openview,
        );
        $output = $PAGE->get_renderer('core');
        $courseurl = new \moodle_url('/course/view.php', ['id' => $PAGE->course->id]);
        $fields = lesson::export($output, (int) $cm->id, $courseurl, $prepared, [
            'hidecompleted' => false, 'autoexpand' => true, 'expandmedia' => false, 'subtitles' => false,
            'editable' => true, 'navigation' => 'contents',
        ]);
        return [$prepared, $this->ordering_dom($output->render_from_template('mod_smoothlingua/lesson', $fields))];
    }

    /** Проверяет русскую выдачу из словаря плагина с языком сеанса Moodle. */
    private function ordering_heading_ids_in_russian(): array {
        global $CFG;

        $originallangroot = $CFG->langotherroot;
        $previouslanguage = force_current_language('');
        try {
            if (!get_string_manager()->translation_exists('ru', false)) {
                // Moodle определяет состав языков по langconfig даже для словаря самого плагина.
                $directory = make_request_directory();
                $this->assertTrue(mkdir($directory . '/ru'));
                $config = "<?php\n\$string['thislanguage'] = 'Русский';\n\$string['parentlanguage'] = 'en';\n";
                $this->assertSame(strlen($config), file_put_contents($directory . '/ru/langconfig.php', $config));
                $CFG->langotherroot = $directory;
                get_string_manager(true)->reset_caches(true);
            }
            force_current_language('ru');
            $this->assertSame('ru', current_language());
            return $this->assert_ordering_headings($this->ordering_page()[1], russian: true);
        } finally {
            if ($CFG->langotherroot !== $originallangroot) {
                $CFG->langotherroot = $originallangroot;
                get_string_manager(true)->reset_caches(true);
            }
            force_current_language($previouslanguage);
        }
    }

    /** Формирует штатную команду с текущим nonce и стабильным идентификатором владельца. */
    private function ordering_request(array $prepared, int $contentid, string $source): array {
        global $DB;
        $ownerid = (int) $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $this->lessonid, 'sourcekey' => hash('sha256', $source),
        ], MUST_EXIST);
        return [
            'operation' => 'submit', 'page' => $prepared['page']['locator'], 'contentid' => $contentid,
            'ownerid' => $ownerid, 'managedchoices' => [], 'freechoices' => [], 'viewnonce' => $prepared['page']['viewnonce'],
            'workversion' => 0, 'requestid' => bin2hex(random_bytes(16)),
        ];
    }

    /** Возвращает фрагмент карточки принятого сервером действия и версию для следующей команды. */
    private function ordering_action(array $request): array {
        global $PAGE, $USER;
        $cm = get_fast_modinfo($PAGE->course)->get_cm($this->context->instanceid);
        $snapshot = snapshot::read($cm, $this->context, (int) $USER->id, true);
        $result = submission::execute($snapshot, $request);
        $this->assertSame('accepted', $result['state']);
        $response = page_view::action_response($snapshot->reload(), $request, $result, 'contents');
        $this->assertIsString($response['cardhtml']);
        return [$this->ordering_dom($response['cardhtml']), $response['workversion']];
    }

    /** Преобразует решения из исходных координат экземпляра, места и позиции внутри места. */
    private static function ordering_values(string $source, array $placements): array {
        $values = [];
        foreach ($placements as $placement) {
            $value = ['inputindex' => $placement[0], 'choiceindex' => $placement[1]];
            if (isset($placement[2])) {
                $value['placeindex'] = $placement[2];
            }
            $values[] = $value;
        }
        return ['nodeid' => $source, 'values' => $values];
    }

    /** Даёт одинаковый HTML5 DOM полной страницы и серверной замены карточки. */
    private function ordering_dom(string $html): Element {
        return HTMLDocument::createFromString('<!doctype html><meta charset="utf-8"><main>' . $html . '</main>')
            ->querySelector('main');
    }

    /** Отметка варианта, отметка всей группы и итог — три раздельных факта. */
    public function test_sparse_selected_choice_uses_row_mark_and_only_explicit_group_missing(): void {
        $node = $this->node('multipleChoice', [
            self::collection(8, 'options', ['Now', 'Then', 'Then'], [null, null, 'Chosen hint']),
        ], true);
        $node['work'] = self::submitted('multipleChoice', [
            self::saved(4, 1, ['choiceindex' => 3, 'choicelabel' => 'Then', 'iscorrect' => false]),
        ], ['result' => ['correctunits' => 0, 'totalunits' => 1], 'incomplete' => true]);
        $absent = $this->fields($node);
        $node['work']['marks'] = [];
        $this->assertSame($absent, $this->fields($node));
        $absentdom = $this->render($absent);
        $this->assert_choice_heading($this->one($absentdom, 'fieldset'), 'Multiple choice');
        $this->assertStringNotContainsString('Missing', $absentdom->textContent);

        $groupmark = ['scope' => 'group', 'inputindex' => 1, 'mark' => 'missing'];
        $node['work']['marks'] = [
            $groupmark, $groupmark,
            ['scope' => 'choice', 'inputindex' => 1, 'choiceindex' => 3, 'mark' => 'correct'],
            ['scope' => 'choice', 'inputindex' => 1, 'choiceindex' => 3, 'mark' => 'incorrect'],
        ];
        $fields = $this->fields($node);
        $this->assertSame([], $fields['historyrows']);
        $dom = $this->render($fields);
        $group = $this->one($dom, 'fieldset');
        $this->assert_choice_heading($group, 'Multiple choice', 'Missing');
        $this->assertSame('widget-input-1-incomplete', $group->getAttribute('aria-describedby'));
        $incomplete = $this->one($group, '#widget-input-1-incomplete[data-sl-work-mark]');
        $this->assertSame('The selection is incomplete.', trim($incomplete->textContent));
        $this->assertCount(0, $group->querySelectorAll('legend #widget-input-1-incomplete, #widget-input-1-mark'));
        $chosen = $this->one($group, 'input[checked]');
        $this->assertSame('widget-input-1-choice-3', $chosen->id);
        $this->assertSame('widget-input-1-choice-3-hint widget-input-1-choice-3-mark', $chosen->getAttribute('aria-describedby'));
        $this->assertSame('Chosen hint', trim($this->one($group, '#widget-input-1-choice-3-hint')->textContent));
        $mark = $this->one($group, '#widget-input-1-choice-3-mark[data-sl-work-mark]');
        $this->assertSame('Incorrect', trim($mark->textContent));
        $this->assertCount(3, $dom->querySelectorAll('input[type=checkbox][disabled]'));
        $this->assertCount(3, $dom->querySelectorAll('[data-sl-work-mark]'));
        $this->assertSame(1, substr_count($dom->textContent, 'Missing'));
        $this->assertCount(0, $group->querySelectorAll('[data-sl-work-result]'));
        $this->assertSame('0 of 1 correct (0.00%)', trim($this->one($dom, '[data-sl-work-result]')->textContent));
    }

    /** Старая подпись не становится текущим выбором, а чуждые этому типу поля не выдаются. */
    public function test_renamed_choice_keeps_its_original_number_and_labels_in_history(): void {
        $node = $this->node('singleChoice', [self::collection(7, 'options', ['Left', 'Changed'])]);
        $node['work'] = self::submitted('singleChoice', [
            self::saved(0, 1, [
                'choiceindex' => 2, 'choicelabel' => 'Old <b>blue</b> &amp;', 'iscorrect' => false,
                'textvalue' => 'unused-text-73',
            ]),
        ]);
        $fields = $this->fields($node);
        $this->assertCount(1, $fields['historyrows']);
        $row = $fields['historyrows'][0];
        $this->assertSame(1, $row['inputindex']);
        $this->assertSame(2, $row['choiceindex']);
        $this->assertSame('Incorrect', $row['mark']);
        $dom = $this->render($fields);
        $this->assert_choice_heading($this->one($dom, 'fieldset'), 'Single choice');
        $this->assertCount(0, $dom->querySelectorAll('fieldset [data-sl-work-mark]'));
        $this->assertNull($dom->querySelector('input[checked], b'));
        $this->assertCount(2, $dom->querySelectorAll('input[type=radio][disabled]'));
        $this->assertStringContainsString('Saved response', $dom->textContent);
        $this->assertSame(1, substr_count($dom->textContent, 'Old <b>blue</b> &amp;'));
        $this->assertStringNotContainsString('unused-text-73', serialize($fields) . $dom->ownerDocument->saveHtml($dom));
    }

    /** Отметка прежней пары остаётся в истории, а новый черновик не получает отметок из принятой работы. */
    public function test_matching_heading_excludes_marks_for_renamed_group_and_editable_work(): void {
        $node = $this->node('matching', [
            self::collection(3, 'items', ['Present left']),
            self::collection(8, 'options', ['Right A', 'Right B']),
        ]);
        $node['work'] = self::submitted('matching', [
            self::saved(0, 1, ['itemlabel' => 'Former left', 'choicelabel' => 'Right B', 'choiceindex' => 2, 'iscorrect' => true]),
        ], ['marks' => [['scope' => 'group', 'inputindex' => 1, 'mark' => 'correct']]]);
        $dom = $this->render($this->fields($node));
        $this->assert_choice_heading($this->one($dom, 'fieldset'), 'Present left');
        $this->assertCount(0, $dom->querySelectorAll('fieldset input[checked], fieldset [data-sl-work-mark]'));
        foreach (['choice', 'group'] as $scope) {
            $mark = $this->one($dom, '[data-sl-work-history="' . $scope . '"] [data-sl-work-mark]');
            $this->assertSame('Correct', trim($mark->textContent));
        }
        $this->assertStringContainsString('Former left', $dom->textContent);

        $node['work'] = self::submitted('matching', [], ['editable' => true]);
        $dom = $this->render($this->fields($node));
        $this->assert_choice_heading($this->one($dom, 'fieldset'), 'Present left');
        $this->assertCount(2, $dom->querySelectorAll('input[type=radio][data-sl-field]:not([disabled])'));
        $this->assertCount(0, $dom->querySelectorAll('[data-sl-work-mark], [data-sl-work-history]'));
    }

    /** При неизвестном старом формате одна строка №1 не доказывает текущую форму ни в одном направлении. */
    public function test_ambiguous_prior_multifill_is_visible_only_in_history_in_both_current_modes(): void {
        foreach ([false, true] as $inline) {
            $body = $inline ? '_____ / _____' : 'Current body';
            $node = $this->multifill([self::part(0, 'body', $body)], $inline, $inline ? [0, 8] : []);
            $node['work'] = self::submitted('multifill', [self::saved(0, 1, ['textvalue' => 'hello', 'iscorrect' => true])]);
            $fields = $this->fields($node);
            $this->assertCount(1, $fields['historyrows']);
            $this->assertSame(1, $fields['historyrows'][0]['inputindex']);
            $this->assertSame('Correct', $fields['historyrows'][0]['mark']);
            $dom = $this->render($fields);
            $this->assertStringContainsString('Saved response', $dom->textContent);
            $this->assertSame(1, substr_count($dom->textContent, 'hello'));
            $this->assertSame(1, substr_count($dom->textContent, 'Correct'));
            if ($inline) {
                $inputs = $dom->querySelectorAll('input[readonly]');
                $this->assertCount(2, $inputs);
                foreach ($inputs as $input) {
                    $this->assertStringNotContainsString('hello', $input->getAttribute('value') ?? '');
                }
            } else {
                $this->assertNull($dom->querySelector('textarea, label[for]'));
                $node['work']['values'][0]['textformat'] = (int) FORMAT_PLAIN;
            }

            $node['work']['multifillmode'] = $inline ? 'inline' : 'textarea';
            $fields = $this->fields($node);
            $this->assertSame([], $fields['historyrows']);
            $dom = $this->render($fields);
            if ($inline) {
                $this->assertSame('hello', $this->one($dom, '#widget-input-1[readonly]')->getAttribute('value'));
            } else {
                $this->assertNull($dom->querySelector('textarea, label[for]'));
                $this->assertSame(1, substr_count($dom->textContent, 'hello'));
            }
        }
    }

    /** Старый тип поля или исчезнувший номер не позволяют применять значение и отметку к текущей форме. */
    public function test_incompatible_saved_type_and_removed_field_stay_in_history_with_their_indices(): void {
        $question = $this->node('question', [self::part(0, 'body', 'New question')]);
        $inline = $this->multifill([self::part(0, 'body', '_____')], true, [0]);
        foreach ([[$question, 1], [$inline, 4]] as [$node, $index]) {
            $node['work'] = self::submitted('multifill', [
                self::saved(0, $index, ['textvalue' => 'An older response', 'iscorrect' => false]),
            ], ['multifillmode' => 'inline']);
            $fields = $this->fields($node);
            $this->assertCount(1, $fields['historyrows']);
            $this->assertSame($index, $fields['historyrows'][0]['inputindex']);
            $this->assertSame('Incorrect', $fields['historyrows'][0]['mark']);
            $dom = $this->render($fields);
            $this->assertSame('', $this->one($dom, 'input[readonly]')->getAttribute('value') ?? '');
            $this->assertSame(1, substr_count($dom->textContent, 'An older response'));
            $this->assertSame(1, substr_count($dom->textContent, 'Incorrect'));
        }
    }

    /** Проверяет явный пропуск в разреженном вводе независимо от строки, результата и новой карты ключей. */
    public function test_sparse_multifill_keeps_original_indices_and_only_explicit_missing(): void {
        $node = $this->multifill([self::part(0, 'body', '_____,_____,_____')], true, [0, 6, 12]);
        $node['work'] = self::submitted('multifill', [
            self::saved(1, 1, ['textvalue' => '0', 'iscorrect' => null]),
            self::saved(9, 3, ['textvalue' => '  Last &amp; <one>  ', 'iscorrect' => false]),
        ], ['result' => ['correctunits' => 2, 'totalunits' => 3]]);
        $fields = $this->fields($node);
        $dom = $this->render($fields);
        $this->assertSame([], $fields['historyrows']);
        $this->assertStringNotContainsString('Missing', $dom->textContent);
        $this->assertStringContainsString('2 of 3 correct (66.67%)', $dom->textContent);
        $mark = ['scope' => 'field', 'inputindex' => 2, 'mark' => 'missing'];
        $node['work']['marks'] = [$mark, $mark];
        $fields = $this->fields($node);
        $segments = $fields['parts'][0]['inline']['segments'];
        $gaps = array_column($segments, 'gap');
        $this->assertSame([1, 2, 3], array_column($gaps, 'inputindex'));
        $this->assertSame('Missing', $gaps[1]['mark']);
        $this->assertSame('Incorrect', $gaps[2]['mark']);
        $dom = $this->render($fields);
        $this->assertSame(1, substr_count($dom->textContent, 'Missing'));
        $this->assertSame(1, substr_count($dom->textContent, 'Incorrect'));
        foreach (['0', '', '  Last &amp; <one>  '] as $offset => $expected) {
            $input = $this->one($dom, '#widget-input-' . ($offset + 1) . '[readonly]');
            $this->assertSame($expected, $input->getAttribute('value') ?? '');
        }
        $node['data'][0]['answers'] = ['replacement-key-not-for-display'];
        $this->assertSame($fields, $this->fields($node));
    }

    /** Отдельно проверяет неизвестность, явные 0/0 и проценты при ненулевом знаменателе. */
    public function test_counts_are_formatted_only_from_a_known_result(): void {
        $node = $this->node('question', [self::part(1, 'body', 'What?')]);
        foreach ([
            [null, null], [['correctunits' => 0, 'totalunits' => 0], 'No automatic check result'],
            [['correctunits' => 1, 'totalunits' => 2], '1 of 2 correct (50.00%)'],
        ] as [$result, $text]) {
            $node['work'] = self::submitted(null, [], ['result' => $result]);
            $fields = $this->fields($node);
            $this->assertSame($text, $fields['resulttext']);
            $dom = $this->render($fields);
            $this->one($dom, 'input[readonly]');
            if ($text !== null) {
                $this->assertStringContainsString($text, $dom->textContent);
            }
            if ($result === null || $result['totalunits'] === 0) {
                $this->assertStringNotContainsString('%', $dom->textContent);
            }
            $this->assertDoesNotMatchRegularExpression('/\b(?:Missing|Correct|Incorrect)\b/', $dom->textContent);
        }
    }

    /** Свободные списки сохраняют ввод в read-only режиме, без процента или отметок. */
    public function test_free_list_widgets_render_saved_inputs_without_marks(): void {
        $options = self::collection(2, 'options', ['Первый', 'Второй']);
        $items = self::collection(7, 'items', ['Слева', 'Справа']);
        $positions = self::collection(12, 'positions', ['Утро', 'Вечер']);
        $choice = self::saved(0, 1, ['choiceindex' => 2, 'choicelabel' => 'Второй']);
        $cases = [
            ['singleChoice', [$options], $choice, 'input#widget-input-1-choice-2[checked][disabled]'],
            ['multipleChoice', [$options], $choice, 'input#widget-input-1-choice-2[checked][disabled]'],
            [
                'matching', [$options, $items], ['itemlabel' => 'Слева'] + $choice,
                'input#widget-input-1-choice-2[checked][disabled]',
            ],
            [
                'ordering', [$items], self::saved(0, 1, ['choiceindex' => 2, 'itemlabel' => 'Слева']),
                '[data-sl-ordering-editable="false"] [data-sl-ordering-destination="2"] [data-sl-ordering-item="1"]',
            ],
            [
                'ordering', [$items, $positions],
                self::saved(0, 1, ['choiceindex' => 2, 'itemlabel' => 'Слева', 'choicelabel' => 'Вечер', 'placeindex' => 1]),
                '[data-sl-ordering-editable="false"] [data-sl-ordering-destination="2"] [data-sl-ordering-item="1"]',
            ],
        ];
        foreach ($cases as [$kind, $data, $value, $selector]) {
            foreach ([false, null] as $flag) {
                $node = $this->node($kind, $data, $flag);
                $node['work'] = self::submitted($kind, [$value], [
                    'result' => ['correctunits' => 0, 'totalunits' => 0],
                ]);
                $fields = $this->fields($node);
                $dom = $this->render($fields);
                $this->one($dom, $selector);
                $this->assertSame('No automatic check result', trim($this->one($dom, '[data-sl-work-result]')->textContent));
                $this->assertCount(0, $dom->querySelectorAll('[data-sl-work-mark]'));
                $titles = match ($kind) {
                    'singleChoice' => ['Single choice'],
                    'multipleChoice' => ['Multiple choice'],
                    'matching' => ['Слева', 'Справа'],
                    default => [],
                };
                $groups = $dom->querySelectorAll('fieldset');
                foreach ($titles as $offset => $title) {
                    $this->assert_choice_heading($groups->item($offset), $title);
                }
            }
        }
    }

    /** Прежний владелец, дата и итог образуют одну историческую выдачу, не предзаполняя нынешнее поле. */
    public function test_historical_only_work_displays_former_owner_time_result_and_readonly_current_control(): void {
        $node = $this->node('question', [self::part(0, 'body', 'Present?')]);
        $time = 1741283400;
        $node['work'] = self::submitted('question', [self::saved(0, 1, ['textvalue' => 'Former answer', 'iscorrect' => true])], [
            'historical' => true, 'historicalwork' => ['ownerlabel' => 'Former &amp; <task>', 'timesubmitted' => $time],
            'result' => ['correctunits' => 1, 'totalunits' => 1],
        ]);
        $fields = $this->fields($node);
        $this->assertNull($fields['resulttext']);
        $this->assertNotEmpty($fields['historyrows']);
        $dom = $this->render($fields);
        $input = $this->one($dom, 'input[readonly]');
        $this->assertSame('', $input->getAttribute('value') ?? '');
        foreach (['Former &amp; <task>', userdate($time), 'Former answer', '1 of 1 correct (100.00%)', 'Correct'] as $literal) {
            $this->assertSame(1, substr_count($dom->textContent, $literal), $literal);
        }
        $this->assertStringContainsString('Saved response', $dom->textContent);
        $this->assertNull($dom->querySelector('task'));
    }

    /** Независимая старая строка переживает локальную ошибку текущего материала. */
    public function test_damaged_projection_exposes_only_error_and_independently_authorized_history(): void {
        $invalid = $this->node('multifill', [], true);
        $invalid['widgeterror'] = true;
        $invalid['work'] = self::submitted('multifill', [
            self::saved(0, 2, ['textvalue' => 'Saved &amp; two', 'iscorrect' => false]),
        ]);
        $heading = ['nested' => false, 'authortitle' => '', 'cardtype' => false];
        $fields = exercise_fields::export($invalid, 'broken', $this->context, $heading, false);
        $this->assertSame(get_string('invalidwidgetdata', 'mod_smoothlingua'), $fields['error']);
        $this->assertCount(1, $fields['historyrows']);
        $this->assertSame(2, $fields['historyrows'][0]['inputindex']);
        $dom = $this->render($fields);
        $this->assertStringContainsString($fields['error'], $dom->textContent);
        $this->assertStringContainsString('Saved &amp; two', $dom->textContent);
        $this->assertStringContainsString('Incorrect', $dom->textContent);
        $this->assertNull($dom->querySelector('input, textarea, select, button'));

        $node = $this->node('multifill', [self::part(0, 'body', 'Do not expose a broken phrase.')], true);
        $node['gaps'] = [['inputindex' => 1, 'sortindex' => 0, 'byteoffset' => 100]];
        $fields = exercise_fields::export($node, 'broken', $this->context, $heading, false);
        $this->assertSame(get_string('invalidwidgetdata', 'mod_smoothlingua'), $fields['error']);
        $dom = $this->render($fields);
        $this->assertNull($dom->querySelector('input'));
        $this->assertStringNotContainsString('broken phrase', serialize($fields) . $dom->textContent);
        $sibling = $this->fields($this->node('question', [self::part(0, 'body', 'Still available?')]), 'sibling');
        $this->one($this->render($sibling), '#sibling-input-1');
    }

    /** Повреждённые отметки не способны назвать результат или присвоить его текущему полю. */
    public function test_invalid_marks_cannot_turn_into_check_results(): void {
        $node = $this->node('question', [self::part(0, 'body', 'Say something.')]);
        $node['work'] = self::submitted('question', [self::saved(0, 1, ['textvalue' => 'Student answer'])], [
            'marks' => [
                ['scope' => 'field', 'inputindex' => '1', 'mark' => 'incorrect'],
                ['scope' => 'field', 'inputindex' => -1, 'mark' => 'correct'],
                ['scope' => 'field', 'inputindex' => 1, 'mark' => 'internal-status-17'],
                ['scope' => 'private-scope-18', 'inputindex' => 1, 'mark' => 'correct'],
                ['scope' => 'choice', 'inputindex' => 1, 'choiceindex' => 1, 'mark' => 'missing'],
            ],
        ]);
        $fields = $this->fields($node);
        $dom = $this->render($fields);
        $all = serialize($fields) . $dom->ownerDocument->saveHtml($dom);
        $this->assertStringNotContainsString('internal-status-17', $all);
        $this->assertStringNotContainsString('private-scope-18', $all);
        $this->assertDoesNotMatchRegularExpression('/\b(?:Missing|Correct|Incorrect)\b/', $dom->textContent);
    }

    /**
     * Записывает факт существующей работы с отдельным номером и временем сдачи.
     *
     * @param int $userid Учащийся этой работы.
     * @param int $attemptno Номер работы учащегося.
     * @param int|null $submitted Время подтверждённой сдачи либо ещё открытая работа.
     * @param array<int,string> $values Сохранённый текст по исходному номеру поля.
     */
    private function seed_attempt(int $userid, int $attemptno, ?int $submitted, array $values): void {
        global $DB;
        $attempt = $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $this->nodeid, 'userid' => $userid, 'attemptno' => $attemptno,
            'timecreated' => 10, 'timemodified' => 24, 'timesubmitted' => $submitted, 'iscomplete' => (int) ($submitted !== null),
        ]);
        $response = $DB->insert_record('smoothlingua_response', [
            'attemptid' => $attempt, 'nodeid' => $this->nodeid, 'inputkind' => 'multifill',
            'timecreated' => 10, 'timemodified' => 24, 'correctunits' => 1, 'totalunits' => 2,
            'timechecked' => $submitted ?? 24,
        ]);
        foreach ($values as $index => $value) {
            $DB->insert_record('smoothlingua_responsevalue', [
                'responseid' => $response, 'sortindex' => $index - 1, 'inputindex' => $index, 'textvalue' => $value,
            ]);
        }
    }

    /** Возвращает полные учебные строки, включая оценки, флаги, время изменения и выполнение элемента курса. */
    private function learning_rows(): array {
        global $DB;
        $tables = ['smoothlingua_attempt', 'smoothlingua_response', 'smoothlingua_responsevalue', 'course_modules_completion'];
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = array_map(static fn(\stdClass $row): array => (array) $row, $DB->get_records($table, [], 'id'));
        }
        return $rows;
    }

    /** Реальное чтение R и шаблон W сохраняют единую попытку и не пишут результаты обратно. */
    public function test_saved_work_read_and_render_is_scoped_to_latest_submission_and_leaves_learning_rows_intact(): void {
        global $PAGE;
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $other = $generator->create_user();
        $courseid = (int) $PAGE->course->id;
        $generator->enrol_user($student->id, $courseid, 'student');
        $generator->enrol_user($other->id, $courseid, 'student');
        $responses = fixture_data::cases('phpunit/output/exercise-texts.json', [
            'obsolete-first', 'obsolete-second', 'current-second', 'unsubmitted', 'different-user',
        ]);
        $this->seed_attempt((int) $student->id, 1, 21, [1 => $responses['obsolete-first'], 2 => $responses['obsolete-second']]);
        $this->seed_attempt((int) $student->id, 2, 22, [2 => $responses['current-second']]);
        $this->seed_attempt((int) $student->id, 3, null, [1 => $responses['unsubmitted']]);
        $this->seed_attempt((int) $other->id, 1, 23, [1 => $responses['different-user']]);
        $this->setUser($student);
        $cm = get_fast_modinfo($courseid)->get_cm($this->context->instanceid);
        $before = $this->learning_rows();
        $node = $this->multifill([self::part(0, 'body', '_____ / _____')], true, [0, 8]);
        $scope = ['ownerid' => $this->nodeid, 'stepid' => null, 'nodetype' => 'multifill', 'checkable' => true];
        $display = work::read($cm, $this->lessonid, (int) $student->id, [$this->nodeid], [$this->nodeid => $scope], []);
        $node['work'] = $display['work'][$this->nodeid];
        $fields = $this->fields($node);
        $dom = $this->render($fields);
        $this->assertSame('', $this->one($dom, '#widget-input-1[readonly]')->getAttribute('value') ?? '');
        $this->assertSame('current second', $this->one($dom, '#widget-input-2[readonly]')->getAttribute('value'));
        $this->assertStringContainsString('1 of 2 correct (50.00%)', $dom->textContent);
        $all = serialize($fields) . $dom->ownerDocument->saveHtml($dom);
        foreach (['obsolete', 'unsubmitted attempt', 'other student', 'private-a', 'private-b'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
        $this->assertSame($before, $this->learning_rows());
    }
}
