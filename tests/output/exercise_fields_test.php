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
            'textvalue' => null, 'itemlabel' => null, 'choicelabel' => null, 'iscorrect' => null,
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
    private function fields(array $node, string $domid = 'widget'): array {
        $fields = exercise_fields::export($node, $domid, $this->context);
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
        $initial = "\n  Черновик &amp; <em>строка</em>\n\nКонец.";
        $node = $this->multifill([self::part(0, 'body', $initial)], false);
        $initialfield = $this->one($this->render($this->fields($node)), 'textarea:not([readonly])');
        $this->assertSame($initial, $initialfield->textContent);

        $empty = self::saved(0, 1, ['textvalue' => '']);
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
        $this->assertSame('widget-input-1', $reset->id);

        $node['work'] = self::submitted('multifill', [], ['multifillmode' => 'textarea']);
        $omitted = $this->one($this->render($this->fields($node)), 'textarea[readonly]');
        $this->assertSame('', $omitted->textContent);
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
        $this->assertSame('widget-input-1', $textarea->id);
        $this->assertNotSame('', trim($this->one($dom, 'label[for="widget-input-1"]')->textContent));
        $this->assertFalse($textarea->hasAttribute('readonly'));
        $node['work'] = self::submitted('multifill', [self::saved(0, 1, ['textvalue' => ''])], ['multifillmode' => 'textarea']);
        $fields = $this->fields($node);
        $this->assertSame([], $fields['historyrows']);
        $this->assertSame('', $this->one($this->render($fields), 'textarea[readonly]')->textContent);
        $this->assertStringNotContainsString('Missing', $this->render($fields)->textContent);
    }

    /** Отступы вложенных шаблонов страницы не входят в начальное значение редактируемого поля. */
    public function test_lesson_renders_exact_initial_textarea_value(): void {
        global $PAGE;
        $source = fixture_data::cases('phpunit/output/exercise-texts.json', ['nested-textarea-first', 'nested-textarea-last']);
        $node = $this->multifill([
            self::part(0, 'body', $source['nested-textarea-first']),
            self::part(4, 'body', ''),
            self::part(7, 'body', $source['nested-textarea-last']),
        ], false);
        $page = [
            'sourceid' => 'practice', 'locator' => hash('sha256', 'practice'), 'title' => 'Practice',
            'sortindex' => 0, 'required' => true, 'completed' => false,
        ];
        $prepared = [
            'metadata' => [
                'lessonid' => $this->lessonid, 'contentid' => 1, 'sourceid' => 'Twelve',
                'title' => 'Fields', 'subtitle' => null, 'instancename' => 'Fields',
            ],
            'pages' => [$page], 'page' => $page + ['nodes' => [$node], 'selectedchoices' => [], 'viewkeys' => []],
            'managed' => null, 'failures' => [], 'navkey' => hash('sha256', 'practice navigation'),
        ];
        $renderer = $PAGE->get_renderer('core');
        $context = lesson::export($renderer, (int) $this->context->instanceid, course_get_url($PAGE->course), $prepared, [
            'hidecompleted' => false, 'autoexpand' => true, 'editable' => true,
        ]);
        $html = $renderer->render_from_template('mod_smoothlingua/lesson', $context);
        $document = HTMLDocument::createFromString('<!doctype html><meta charset="utf-8">' . $html);
        $textarea = $this->one($document->body, 'textarea');
        $this->assertSame("\nFirst _____\n\nLast line", $textarea->textContent);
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
     * Одинаковые видимые подписи и подсказки принадлежат разным экземплярам.
     *
     * @param string $type Тип ноды.
     * @param string $control Тип нативного поля.
     */
    #[DataProvider('choice_types')]
    public function test_choice_options_are_numbered_and_labelled_within_each_widget(string $type, string $control): void {
        $instruction = 'Pick &amp; compare.';
        $options = self::collection(8, 'options', ['One', 'Same', 'Same'], [null, 'Repeat hint', 'Repeat hint']);
        $node = $this->node($type, [self::part(2, 'instruction', $instruction), $options]);
        foreach (['north', 'south'] as $id) {
            $dom = $this->render($this->fields($node, $id));
            $fieldset = $this->one($dom, 'fieldset');
            $this->assertSame($instruction, trim($this->one($fieldset, 'legend')->textContent));
            $this->assertCount(3, $fieldset->querySelectorAll('input[type="' . $control . '"]'));
            foreach (['One', 'Same', 'Same'] as $offset => $label) {
                $choiceid = $id . '-input-1-choice-' . ($offset + 1);
                $input = $this->one($fieldset, '#' . $choiceid);
                $this->assertFalse($input->hasAttribute('checked') || $input->hasAttribute('disabled'));
                $this->assertStringContainsString($label, $this->one($fieldset, 'label[for="' . $choiceid . '"]')->textContent);
                if ($control === 'radio') {
                    $this->assertSame($id . '-input-1', $input->getAttribute('name'));
                }
            }
            $this->assertSame(2, substr_count($fieldset->textContent, 'Repeat hint'));
        }
    }

    /** Для каждой левой стороны ищутся оба правых варианта и ровно одна своя сохранённая пара. */
    public function test_matching_allows_the_same_option_in_two_distinct_native_groups(): void {
        $node = $this->node('matching', [
            self::collection(3, 'items', ['Left A', 'Left B'], ['Hint A', 'Hint B']),
            self::collection(8, 'options', ['Right A', 'Right B'], [null, 'Right hint']),
        ]);
        $node['work'] = self::submitted('matching', [
            self::saved(0, 1, ['itemlabel' => 'Left A', 'choicelabel' => 'Right B', 'choiceindex' => 2]),
            self::saved(5, 2, ['itemlabel' => 'Left B', 'choicelabel' => 'Right B', 'choiceindex' => 2]),
        ]);
        $fields = $this->fields($node);
        $this->assertSame([], $fields['historyrows']);
        $groups = $this->render($fields)->querySelectorAll('fieldset');
        $this->assertCount(2, $groups);
        foreach (['A', 'B'] as $offset => $suffix) {
            $index = $offset + 1;
            $group = $groups->item($offset);
            $this->assertStringContainsString('Left ' . $suffix, $this->one($group, 'legend')->textContent);
            $this->assertStringContainsString('Hint ' . $suffix, $group->textContent);
            $this->assertStringContainsString('Right hint', $group->textContent);
            $this->assertCount(2, $group->querySelectorAll('input[type=radio][disabled][name="widget-input-' . $index . '"]'));
            $checked = $this->one($group, 'input[checked]');
            $this->assertSame('widget-input-' . $index . '-choice-2', $checked->id);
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

    /** Отметка варианта, отметка всей группы и итог — три раздельных факта. */
    public function test_sparse_selected_choice_uses_row_mark_and_only_explicit_group_missing(): void {
        $node = $this->node('multipleChoice', [
            self::collection(8, 'options', ['Now', 'Then', 'Then']),
        ], true);
        $node['work'] = self::submitted('multipleChoice', [
            self::saved(4, 1, ['choiceindex' => 3, 'choicelabel' => 'Then', 'iscorrect' => false]),
        ], ['result' => ['correctunits' => 0, 'totalunits' => 1]]);
        $absent = $this->fields($node);
        $node['work']['marks'] = [];
        $this->assertSame($absent, $this->fields($node));
        $this->assertStringNotContainsString('Missing', $this->render($absent)->textContent);

        $groupmark = ['scope' => 'group', 'inputindex' => 1, 'mark' => 'missing'];
        $node['work']['marks'] = [
            $groupmark, $groupmark,
            ['scope' => 'choice', 'inputindex' => 1, 'choiceindex' => 3, 'mark' => 'correct'],
            ['scope' => 'choice', 'inputindex' => 1, 'choiceindex' => 3, 'mark' => 'incorrect'],
        ];
        $fields = $this->fields($node);
        $this->assertSame([], $fields['historyrows']);
        $dom = $this->render($fields);
        $this->assertSame('widget-input-1-choice-3', $this->one($dom, 'input[checked]')->id);
        $this->assertCount(3, $dom->querySelectorAll('input[type=checkbox][disabled]'));
        $this->assertSame(1, substr_count($dom->textContent, 'Missing'));
        $this->assertSame(1, substr_count($dom->textContent, 'Incorrect'));
        $this->assertStringNotContainsString('Correct', $dom->textContent);
        $this->assertStringContainsString('0 of 1 correct (0.00%)', $dom->textContent);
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
        $this->assertNull($dom->querySelector('input[checked], b'));
        $this->assertCount(2, $dom->querySelectorAll('input[type=radio][disabled]'));
        $this->assertStringContainsString('Saved response', $dom->textContent);
        $this->assertSame(1, substr_count($dom->textContent, 'Old <b>blue</b> &amp;'));
        $this->assertStringNotContainsString('unused-text-73', serialize($fields) . $dom->ownerDocument->saveHtml($dom));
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
            $inputs = $dom->querySelectorAll('input[readonly], textarea[readonly]');
            $this->assertCount($inline ? 2 : 1, $inputs);
            foreach ($inputs as $input) {
                $this->assertStringNotContainsString('hello', ($input->getAttribute('value') ?? '') . $input->textContent);
            }

            $node['work']['multifillmode'] = $inline ? 'inline' : 'textarea';
            $fields = $this->fields($node);
            $this->assertSame([], $fields['historyrows']);
            $first = $this->one($this->render($fields), '#widget-input-1[readonly]');
            $this->assertSame('hello', $inline ? $first->getAttribute('value') : $first->textContent);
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
        $fields = exercise_fields::export($invalid, 'broken', $this->context);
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
        $fields = exercise_fields::export($node, 'broken', $this->context);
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
        $fields = exercise_fields::export($node, 'widget', $this->context);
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
