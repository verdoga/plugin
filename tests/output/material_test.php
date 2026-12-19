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
use core\context\module;
use core\output\core_renderer;
use core\plugininfo\media;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\XPath;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../fixture_data.php');

/**
 * Проверяет показ принятого материала и только принадлежащих ему вложений.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(material::class)]
final class material_test extends \advanced_testcase {
    /** @var module Контекст открытого учащимся элемента. */
    private module $context;
    /** @var core_renderer Рендерер темы Moodle. */
    private core_renderer $output;
    /** @var \stdClass Участник обоих элементов этого курса. */
    private \stdClass $student;
    /** @var int Идентификатор элемента курса. */
    private int $cmid;

    /** Готовит настоящий контекст mod_smoothlingua и штатную страницу учащегося. */
    protected function setUp(): void {
        parent::setUp();
        global $CFG, $PAGE;

        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->cmid = $this->create_module($course, 'U7IN');
        $this->student = $generator->create_user();
        $generator->enrol_user($this->student->id, $course->id, 'student');
        $this->setUser($this->student);
        $cm = get_fast_modinfo($course)->get_cm($this->cmid);
        $this->context = module::instance($this->cmid);
        $PAGE->set_cm($cm, $course);
        $PAGE->set_url('/mod/smoothlingua/view.php', ['id' => $this->cmid]);
        $this->output = $PAGE->get_renderer('core', null, RENDERER_TARGET_GENERAL);
    }

    /** Создаёт отдельный элемент курса для проверки области действия фильтра. */
    private function create_module(\stdClass $course, string $source): int {
        global $DB;
        $lessonid = $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $course->id, 'sourceid' => $source, 'sourcekey' => hash('sha256', $source),
        ]);
        $instance = $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $lessonid, 'name' => 'Listening',
            'intro' => '', 'introformat' => FORMAT_HTML, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $course->id, 'instance' => $instance, 'visible' => 1,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($course, $cmid, 0, null, 'smoothlingua');
        return $cmid;
    }

    /** @return array Разрешённый DisplayNode со стабильной идентичностью. */
    private function node(string $type, array $data, int $id = 12): array {
        $source = sprintf('u7in-n%03d', $id);
        return [
            'sourceid' => $source, 'locator' => hash('sha256', $source), 'nodeid' => $id,
            'nodetype' => $type, 'sortindex' => $id, 'data' => $data, 'nodes' => [],
            'speaking' => null, 'stepped' => null, 'checkable' => null, 'speakingmode' => null,
            'gaps' => [], 'widgeterror' => false, 'work' => null, 'completed' => false, 'altcandidate' => null,
        ];
    }

    /** @return array Элемент DisplayData со своей исходной позицией и подсказкой. */
    private function datum(int $index, string $type, ?string $role, string|array $value, ?string $hint = null): array {
        return ['sortindex' => $index, 'datatype' => $type, 'datarole' => $role, 'hint' => $hint, 'value' => $value];
    }

    /** Возвращает каноническую ссылку на отдельную карточку с этого листа. */
    private function card_url(array $node): moodle_url {
        return new moodle_url('/mod/smoothlingua/card.php', ['id' => $this->cmid, 'node' => $node['locator']]);
    }

    /** Разбирает HTML5, в котором соседние элементы track не имеют закрывающего тега. */
    private function dom(string $html): XPath {
        $document = HTMLDocument::createFromString(
            '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>',
            LIBXML_NOERROR | \Dom\HTML_NO_DEFAULT_NS,
        );
        return new XPath($document);
    }

    /** Проверяет единственность элемента, в том числе у повторяющихся имён. */
    private function one(XPath $dom, string $query): Element {
        $nodes = $dom->query($query);
        self::assertCount(1, $nodes, $query);
        $element = $nodes->item(0);
        self::assertInstanceOf(Element::class, $element);
        return $element;
    }

    /** @return list<string> Текст каждого выбранного элемента в порядке документа. */
    private function texts(XPath $dom, string $query): array {
        $values = [];
        foreach ($dom->query($query) as $element) {
            $values[] = trim($element->textContent);
        }
        return $values;
    }

    /** Проверяет результат DSL и фактическую работу включённого в контексте модуля фильтра Moodle. */
    public function test_project_text_uses_module_filter_preserves_literals_and_line_boundaries(): void {
        global $CFG, $PAGE;
        require_once($CFG->libdir . '/filterlib.php');
        $this->setAdminUser();
        $context = module::instance($this->create_module($PAGE->course, 'FILTER-CONTROL'));
        $this->setUser($this->student);
        self::assertNotSame((int) $PAGE->context->id, (int) $context->id);
        filter_set_global_state('urltolink', TEXTFILTER_OFF);
        filter_set_local_state('urltolink', $context->id, TEXTFILTER_ON);
        set_config('formats', (string) FORMAT_HTML, 'filter_urltolink');
        \core_filters\filter_manager::reset_caches();

        $title = 'Unit &#65; / &#x42; / <em>Name</em>';
        $node = $this->node('text', [
            $this->datum(0, 'text', 'title', $title),
            $this->datum(1, 'text', 'body', fixture_data::bytes('phpunit/output/literal-material.dsl')),
        ]);
        $card = material::project($node, [], 'text-unit', $context, null, false);
        self::assertSame($title, $card['title']);
        self::assertTrue($card['authortitle']);
        $html = implode('', array_column($card['parts'], 'formattedhtml'));
        $dom = $this->dom($html);
        self::assertSame(['Дом и сад & дом', '', '', '<em>буквально</em>', '0', 'https://example.org/lesson'],
            $this->texts($dom, '//p'));
        self::assertSame('сад', $this->one($dom, '//p/strong/em/u')->textContent);
        self::assertCount(2, $dom->query('//p/br'));
        self::assertCount(1, $dom->query('//em'));
        self::assertSame('https://example.org/lesson', $this->one($dom, '//p/a')->getAttribute('href'));
    }

    /** Недопустимые маркеры остаются текстом, следующий корректный абзац форматируется. */
    public function test_project_bad_text_is_literal_per_line(): void {
        $invalid = [
            '<em><u>cross</em></u>', '<strong>open', 'close</strong>', '<em lang="fr">attrs</em>',
            '<aside>literal</aside>', 'mid<br>end', '<br/>', '<br />', '</br>', 'Unit &#65; / &#x42;',
        ];
        $body = implode("\n", [...$invalid, '<u>still valid</u>']);
        $node = $this->node('text', [
            $this->datum(0, 'text', 'title', 'Invalid lines'), $this->datum(1, 'text', 'body', $body),
        ]);
        $card = material::project($node, [], 'text-invalid', $this->context, null, false);
        $dom = $this->dom(implode('', array_column($card['parts'], 'formattedhtml')));
        self::assertSame([...$invalid, 'still valid'], $this->texts($dom, '//p'));
        self::assertCount(0, $dom->query('//em|//strong|//aside|//br'));
        self::assertSame('still valid', $this->one($dom, '//u')->textContent);
    }

    /** @return array Исходное состояние для каждой роли материала. */
    public static function disclosure_cases(): array {
        return [
            'note' => ['note', 'open'], 'hint' => ['hint', 'closed'], 'accepted answer key' => ['answerKey', 'closed'],
        ];
    }

    /** Подтверждённая роль определяет состояние до пользовательской настройки. */
    #[DataProvider('disclosure_cases')]
    public function test_project_initial_disclosure_and_zero_title(string $type, string $disclosure): void {
        $node = $this->node($type, [$this->datum(0, 'text', 'title', '0')]);
        $card = material::project($node, [], 'disclosure-zero', $this->context, null, false);
        self::assertSame('0', $card['title']);
        self::assertTrue($card['authortitle']);
        self::assertSame($disclosure, $card['disclosure']);
        self::assertSame('', $card['menuhtml']);
    }

    /** @return list<array> Две глубины групп с повторной подсказкой и непоследовательными исходными позициями. */
    private function nested_data(): array {
        return fixture_data::json('phpunit/output/nested-material.json');
    }

    /** Даже после фильтрации полей виджета остаются исходные позиции и собственные подсказки. */
    public function test_project_data_keeps_positions_group_ownership_and_literal_slots(): void {
        $projected = material::project_data($this->nested_data(), 'exercise-parts', $this->context, false);
        self::assertSame([2, 4, 9], array_column($projected, 'sortindex'));
        foreach ($projected as $entry) {
            self::assertEqualsCanonicalizing(['sortindex', 'part'], array_keys($entry));
        }
        [$first, $group, $last] = array_column($projected, 'part');
        [$inner, $second] = $group['collection']['parts'];
        [$leaf] = $inner['collection']['parts'];
        foreach ([
            [$first, 'A & &#65;', 'Hint A'], [$leaf, 'B <em>literal</em>', 'Same hint'],
            [$second, 'D', '0'], [$last, '0', 'Same hint'],
        ] as [$part, $text, $hint]) {
            self::assertSame([htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')],
                array_column($part['textparagraphs'], 'texthtml'));
            self::assertSame([$hint], array_column($part['hintparagraphs'], 'texthtml'));
            self::assertFalse($part['collection']);
        }
        self::assertSame(['Outer hint'], array_column($group['hintparagraphs'], 'texthtml'));
        self::assertSame(['Inner hint'], array_column($inner['hintparagraphs'], 'texthtml'));
    }

    /** Перед и после упражнения остаются разными частями; их готовая проза не получает разметку @text. */
    public function test_project_example_preserves_role_labels_and_literal_paragraphs(): void {
        $node = $this->node('example', [
            $this->datum(0, 'text', 'title', 'Practice'),
            $this->datum(1, 'text', 'before', "<strong>before</strong>\n\n0"),
            $this->datum(2, 'text', 'after', "self-study\n&#x41;"),
        ]);
        $card = material::project($node, [], 'example-before-after', $this->context, null, false);
        $prose = array_values(array_filter($card['parts'], static fn(array $part): bool => $part['textparagraphs'] !== []));
        self::assertSame([get_string('datarole_before', 'mod_smoothlingua'), get_string('datarole_after', 'mod_smoothlingua')],
            array_column($prose, 'label'));
        self::assertSame(['&lt;strong&gt;before&lt;/strong&gt;', '0'], array_column($prose[0]['textparagraphs'], 'texthtml'));
        self::assertSame(['self-study', '&amp;#x41;'], array_column($prose[1]['textparagraphs'], 'texthtml'));
    }

    /** @return array Наличие собственного источника у карточки с авторским пояснением без расшифровки. */
    public static function media_source_cases(): array {
        return ['missing source' => [false], 'own audio source' => [true]];
    }

    /** Пояснение сохраняется в обоих случаях, а локальное сообщение появляется при отсутствии основного файла. */
    #[DataProvider('media_source_cases')]
    public function test_project_media_prose_retains_title_action_and_reports_missing_source(bool $hassource): void {
        $data = [
            $this->datum(0, 'text', 'title', 'Recording'),
            $this->datum(1, 'text', 'body', 'Associated prose'),
        ];
        if ($hassource) {
            $audio = $this->asset(120, 'Recording.mp3', 'asset.mp3', 'audio/mpeg', fixture_data::bytes('assets/output-id3.mp3'), true);
            $data[] = $this->datum(2, 'media', 'body', $audio);
        }
        $node = $this->node('media', $data);
        $url = $this->card_url($node);
        $card = material::project($node, [], 'recording', $this->context, $url, false);
        self::assertSame($hassource ? 'Media' : 'Recording', $card['title']);
        self::assertTrue($card['authortitle']);
        $paragraphs = array_merge(...array_column($card['parts'], 'textparagraphs'));
        self::assertSame(['Associated prose'], array_column($paragraphs, 'texthtml'));
        $menu = $this->dom($card['menuhtml']);
        $link = $this->one($menu, '//a[@target="_blank"]');
        self::assertSame($url->out(false), $link->getAttribute('href'));
        $errors = array_values(array_filter(array_column($card['parts'], 'error')));
        if ($hassource) {
            self::assertSame([], $errors);
        } else {
            self::assertCount(1, $errors);
            self::assertNotSame('', trim($this->dom($errors[0]['messagehtml'])->evaluate('string(//body)')));
        }
    }

    /** Материал самостоятельной вкладки проходит через тот же публичный API и рабочий Mustache. */
    private function standalone(array $node, array $siblings = []): string {
        $rootid = 'smoothlingua-card-' . $this->cmid . '-' . $node['nodeid'];
        $card = material::project($node, $siblings, $rootid, $this->context, null, false);
        return $this->output->render_from_template('mod_smoothlingua/material_standalone', [
            'rootid' => $rootid, 'headingid' => $rootid . '-title',
            'titlehtml' => htmlspecialchars($card['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true),
            'cardtype' => card_type::export($node['nodetype'], $card['title'], !$card['authortitle']),
            'menuhtml' => $card['menuhtml'], 'body' => ['parts' => $card['parts']],
        ]);
    }

    /** Авторская группа, даже вложенная, заканчивается своей подсказкой, без наследования в Mustache. */
    public function test_standalone_renders_one_selected_card_and_each_nested_hint_once(): void {
        $title = 'Unit &#65; / &#x42; / <em>Name</em>';
        $node = $this->node('instruction', [$this->datum(0, 'text', 'title', $title, 'Title hint'), ...$this->nested_data()]);
        $node['nodes'][] = $this->node('text', [$this->datum(0, 'text', 'body', 'CHILD-CARD-ONLY')], 16);
        $sibling = $this->node('script', [$this->datum(0, 'text', 'body', 'NEIGHBOUR-SCRIPT-ONLY')], 17);
        $html = $this->standalone($node, [$sibling]);
        $dom = $this->dom($html);
        $this->one($dom, '//*[@data-sl-material-standalone]');
        self::assertSame($title, trim($this->one($dom, '//h3//*[@data-sl-card-title-text]')->textContent));
        self::assertCount(0, $dom->query('//h3/*[self::em]|//input|//select|//audio|//video|//a[@target="_blank"]'));
        $this->one($dom, '//*[@data-sl-status and @role="status" and @aria-live="polite" and @aria-atomic="true"]');
        $expected = ['Title hint', 'A & &#65;', 'Hint A', 'B <em>literal</em>', 'Same hint', 'Inner hint',
            'D', '0', 'Outer hint', '0', 'Same hint'];
        $paragraphs = $this->texts($dom, '//p//text()[normalize-space()]');
        self::assertSame($expected, array_values(array_intersect($paragraphs, $expected)));
        self::assertStringNotContainsString('CHILD-CARD-ONLY', $html);
        self::assertStringNotContainsString('NEIGHBOUR-SCRIPT-ONLY', $html);
    }

    /** Проверяет нативные строки шапки и связь таблицы с литеральным заголовком этого документа. */
    public function test_standalone_table_has_its_own_accessible_name_and_keeps_empty_cells(): void {
        $title = 'Unit &#65; / &#x42; / <em>Name</em>';
        $node = $this->node('table', [
            $this->datum(0, 'text', 'title', $title),
            $this->datum(1, 'text', 'body', "| H1 || H2 |\n| A || B |\n---\n| x\\|y || <first|second> |"),
        ]);
        $dom = $this->dom($this->standalone($node));
        $heading = $this->one($dom, '//h3');
        self::assertSame($title, trim($this->one($dom, '//h3//*[@data-sl-card-title-text]')->textContent));
        self::assertNotSame('', $heading->getAttribute('id'));
        $this->one($dom, '//h3//*[self::i or self::img or self::svg][@aria-hidden="true"]');
        $table = $this->one($dom, '//*[contains(concat(" ", normalize-space(@class), " "), " table-responsive ")'
            . ' and @tabindex="0"]//table[contains(concat(" ", normalize-space(@class), " "), " table ")]');
        self::assertSame($heading->getAttribute('id'), $table->getAttribute('aria-labelledby'));
        self::assertCount(2, $dom->query('//thead/tr'));
        self::assertSame(['', 'H1', '', 'H2', '', '', 'A', '', 'B', ''], $this->texts($dom, '//thead/tr/th[@scope="col"]'));
        self::assertCount(5, $dom->query('//tbody/tr/td'));
        self::assertSame(['', 'x|y', '', ''], $this->texts($dom, '//tbody/tr/td[position()!=4]'));
        self::assertSame(['first', 'second'], $this->texts($dom, '//tbody/tr/td[4]//text()[normalize-space()]'));
    }

    /** Проверяет локальную ошибку ячейки, рабочий соседний материал и сохранённое действие открытия. */
    public function test_invalid_table_keeps_neighbour_and_native_action_available(): void {
        $bad = $this->node('table', [
            $this->datum(0, 'text', 'title', 'Uneven table'), $this->datum(1, 'text', 'body', "A|B\nINTERNAL-ROW"),
        ]);
        $card = material::project($bad, [], 'invalid-table', $this->context, $this->card_url($bad), false);
        $html = $this->output->render_from_template('mod_smoothlingua/material', ['parts' => $card['parts']]);
        self::assertSame('Uneven table', $card['title']);
        $message = get_string('materialinvalid', 'mod_smoothlingua');
        self::assertStringContainsString($message, $this->dom($html)->evaluate('string(//body)'));
        self::assertStringNotContainsString('INTERNAL-ROW', $html);
        self::assertCount(0, $this->dom($html)->query('//table'));
        $menu = $this->dom($card['menuhtml']);
        self::assertSame($this->card_url($bad)->out(false), $this->one($menu, '//a[@target="_blank"]')->getAttribute('href'));
        $good = $this->node('table', [$this->datum(0, 'text', 'body', "0|B\n1|C")], 17);
        $dom = $this->dom($this->standalone($good));
        self::assertCount(0, $dom->query('//thead'));
        self::assertSame(['0', 'B', '1', 'C'], $this->texts($dom, '//tbody/tr/td'));
    }

    /** @return array Доказанные URL и объект File API одного размещения, с отдельным опубликованным именем. */
    private function asset(int $id, string $source, string $canonical, string $mime, string $bytes, bool $inline): array {
        $record = [
            'contextid' => $this->context->id, 'component' => 'mod_smoothlingua', 'filearea' => 'lessonasset',
            'itemid' => $id, 'filepath' => '/', 'filename' => $canonical, 'mimetype' => $mime,
        ];
        $storage = get_file_storage();
        $storage->create_file_from_string($record, $bytes);
        $file = $storage->get_file($this->context->id, 'mod_smoothlingua', 'lessonasset', $id, '/', $canonical);
        self::assertInstanceOf(\stored_file::class, $file);
        self::assertSame(sha1($bytes), $file->get_contenthash());
        self::assertSame(strlen($bytes), (int) $file->get_filesize());
        self::assertSame($mime, $file->get_mimetype());
        $path = [$file->get_contextid(), $file->get_component(), $file->get_filearea(), $file->get_itemid(),
            $file->get_filepath(), $file->get_filename()];
        $download = moodle_url::make_pluginfile_url(...$path, forcedownload: true);
        return [
            'assetid' => $id, 'sourcefilename' => $source, 'mimetype' => $mime, 'filesize' => strlen($bytes), 'file' => $file,
            'url' => $inline ? moodle_url::make_pluginfile_url(...$path) : null, 'downloadurl' => $download,
        ];
    }

    /** @return array Аудиокарточка с собственными файлами. Повтор имени из L004 не объединяет размещения. */
    private function audio_card(int $id, string $line): array {
        $base = 'Empower Starter Class Audio Track 02.21';
        $assetid = $id * 10;
        $audio = $this->asset($assetid, $base . '.mp3', 'asset.mp3', 'audio/mpeg', fixture_data::bytes('assets/output-id3.mp3'), true);
        $txt = $this->asset($assetid + 1, $base . '.txt', 'asset.txt', 'text/plain', "\xEF\xBB\xBF" . $line . "\r\n0", true);
        $vtt = $this->asset($assetid + 2, $base . '.vtt', 'asset.vtt', 'text/vtt',
            fixture_data::bytes('assets/output-caption.vtt'), true);
        return $this->node('media', [
            $this->datum(0, 'media', 'body', $audio),
            $this->datum(1, 'media', 'script', $txt),
            $this->datum(2, 'media', 'subtitles', $vtt),
        ], $id);
    }

    /** Проверяет нативное меню Core с единым идентификатором в обёртке, триггере и выпадающей части. */
    private function menu(XPath $dom, string $id): Element {
        $base = 'action-menu-' . $id . '-actions';
        $triggerid = 'action-menu-toggle-' . $id . '-actions';
        $container = '//*[@data-sl-material-menu]//*[@id="' . $base . '"]';
        $this->one($dom, $container . '[contains(concat(" ", normalize-space(@class), " "), " action-menu ")]');
        $this->one($dom, '//*[@id="' . $base . '"]//*[@id="' . $base . '-menubar"]');
        $trigger = $this->one($dom, '//*[@id="' . $base . '-menubar"]//*[@id="' . $triggerid . '"]');
        self::assertSame($base . '-menu', $trigger->getAttribute('aria-controls'));
        self::assertSame($id . '-title', $trigger->getAttribute('aria-describedby'));
        $menu = $this->one($dom, '//*[@id="' . $base . '"]//*[@id="' . $base . '-menu"]');
        self::assertSame($triggerid, $menu->getAttribute('aria-labelledby'));
        return $menu;
    }

    /** Сопоставляет именно подписанное действие в конкретном меню с разрешённым URL его файла. */
    private function assert_downloads(XPath $dom, Element $menu, array $node): void {
        foreach (['Download media', 'Download script', 'Download subtitles'] as $index => $label) {
            $links = $dom->query('.//a[contains(normalize-space(.), "' . $label . '")]', $menu);
            self::assertCount(1, $links, $label);
            $url = $node['data'][$index]['value']['downloadurl']->out(false);
            self::assertSame($url, $links->item(0)->getAttribute('href'));
        }
    }

    /** Повторный экспорт имеет ту же привязку Core, а текстовая карточка предлагает ровно одно действие. */
    public function test_text_card_has_stable_native_menu_and_only_its_canonical_action(): void {
        $title = 'Unit "&#65;" & <em>Name</em>';
        $node = $this->node('text', [
            $this->datum(0, 'text', 'title', $title), $this->datum(1, 'text', 'body', '0'),
        ]);
        $url = $this->card_url($node);
        foreach (['lesson-text', 'other-text', 'lesson-text'] as $domid) {
            $card = material::project($node, [], $domid, $this->context, $url, false);
            $dom = $this->dom($card['menuhtml']);
            $menu = $this->menu($dom, $domid);
            $outer = $this->one($dom, '//*[@data-sl-material-menu]');
            self::assertSame($title, $outer->getAttribute('data-sl-menu-name'));
            $actions = $dom->query('.//a', $menu);
            self::assertCount(1, $actions);
            $link = $actions->item(0);
            self::assertStringContainsString('Show in new tab', $link->textContent);
            self::assertSame('_blank', $link->getAttribute('target'));
            self::assertContains('noopener', explode(' ', $link->getAttribute('rel')));
            self::assertSame($url->out(false), $link->getAttribute('href'));
        }
    }

    /** @return array<string,array{string}> Литералы, существенные для выбора и экранирования заголовка. */
    public static function authored_media_titles(): array {
        return [
            'literal' => [' Audio Class ID Width  Height "&#65;" & <em>Title</em> '],
            'zero' => ['0'],
        ];
    }

    /**
     * Авторское название видно у свёрнутой карточки и остаётся заголовком отдельной вкладки.
     *
     * @param string $title Точный авторский заголовок.
     */
    #[DataProvider('authored_media_titles')]
    public function test_authored_media_title_is_visible_and_literal_when_card_is_closed(string $title): void {
        media::set_enabled_plugins([]);
        $bytes = fixture_data::bytes('assets/output-video.mp4');
        $source = $this->asset(70, 'Technical film.mp4', 'asset.mp4', 'video/mp4', $bytes, true);
        $node = $this->node('media', [
            $this->datum(0, 'text', 'title', $title),
            $this->datum(1, 'media', 'body', $source),
        ]);
        $card = material::project($node, [], 'authored-media', $this->context, $this->card_url($node), false);
        self::assertSame('Media', $card['title']);
        self::assertTrue($card['authortitle']);
        self::assertSame($title, $card['authortitletext']);

        $dom = $this->lesson_card($node, false);
        $toggle = $this->one($dom, '//button[@data-sl-disclosure and @aria-expanded="false"]');
        $this->one($dom, '//*[@id="' . $toggle->getAttribute('aria-controls') . '" and @hidden]');
        self::assertSame('Media', trim($toggle->textContent));
        $visible = $this->texts($dom, '//text()[not(ancestor::*[@hidden])]');
        self::assertCount(1, array_keys($visible, trim($title), true));
        $all = $this->texts($dom, '//text()');
        self::assertCount(1, array_keys($all, trim($title), true));
        self::assertCount(0, $dom->query('//em'));

        $popup = $this->dom($this->standalone($node));
        $heading = $this->one($popup, '//h3//*[@data-sl-card-title-text]');
        self::assertSame(trim($title), trim($heading->textContent));
        self::assertCount(0, $popup->query('//em|//audio|//video|//track'));
    }

    /** @return array<string,array{bool,bool,bool,bool}> Эффективные флажки и ожидаемое раскрытие медиакарточки. */
    public static function media_disclosure_cases(): array {
        return [
            'all off' => [false, false, false, false],
            'subtitles only' => [false, false, true, false],
            'expand media only' => [false, true, false, true],
            'expand all only' => [true, false, false, true],
            'both expansion flags' => [true, true, false, true],
        ];
    }

    /**
     * Каждый вид медиакарточки открывается при любом флажке раскрытия. Начальные субтитры действуют независимо.
     *
     * @param bool $autoexpand Раскрывать все карточки.
     * @param bool $expandmedia Раскрывать медиакарточки.
     * @param bool $subtitles Включать начальную дорожку.
     * @param bool $expanded Ожидаемое раскрытие.
     */
    #[DataProvider('media_disclosure_cases')]
    public function test_media_disclosure_depends_on_expansion_flags(
        bool $autoexpand,
        bool $expandmedia,
        bool $subtitles,
        bool $expanded,
    ): void {
        media::set_enabled_plugins([]);
        foreach ($this->media_disclosure_nodes() as $source => $node) {
            $dom = $this->lesson_card($node, $subtitles, $autoexpand, $expandmedia);
            $toggle = $this->one($dom, '//button[@data-sl-disclosure]');
            self::assertSame($expanded ? 'true' : 'false', $toggle->getAttribute('aria-expanded'), $source);
            $panel = $this->one($dom, '//*[@id="' . $toggle->getAttribute('aria-controls') . '"]');
            self::assertSame(!$expanded, $panel->hasAttribute('hidden'), $source);
            self::assertCount(0, $dom->query('//audio[@autoplay] | //video[@autoplay]'), $source);
        }
    }

    /** @return array<string,array> Допущенные карточки с AV, изображением, скачиванием и отсутствующим файлом. */
    private function media_disclosure_nodes(): array {
        $audio = $this->audio_card(12, 'Own transcript');
        $audio['data'][] = $this->datum(3, 'text', 'title', 'Bell recording');
        $video = $this->asset(
            21, 'Film.mp4', 'asset.mp4', 'video/mp4', fixture_data::bytes('assets/output-video.mp4'), true,
        );
        $image = $this->asset(
            22, 'Plan.png', 'asset.png', 'image/png', fixture_data::bytes('assets/material.png'), true,
        );
        $download = $this->asset(
            23, 'Download.bin', 'asset', 'application/octet-stream', fixture_data::bytes('assets/output-opaque.bin'), false,
        );
        $missing = [
            'assetid' => 24, 'sourcefilename' => 'Missing.pdf', 'mimetype' => null, 'filesize' => null,
            'file' => null, 'url' => null, 'downloadurl' => null,
        ];
        return [
            'native audio' => $audio,
            'native video' => $this->node('media', [$this->datum(0, 'media', 'body', $video)], 13),
            'image' => $this->node('media', [$this->datum(0, 'media', 'body', $image)], 14),
            'download only' => $this->node('media', [$this->datum(0, 'media', 'body', $download)], 15),
            'missing file' => $this->node('media', [$this->datum(0, 'media', 'body', $missing)], 16),
        ];
    }

    /**
     * Рендерит карточку из допущенного снимка через общий экспорт урока и его рабочий шаблон.
     *
     * @param array $node Одна опубликованная нода.
     * @param bool $subtitles Действует начальная настройка субтитров.
     * @param bool $autoexpand Раскрывать все карточки.
     * @param bool $expandmedia Раскрывать медиакарточки.
     * @return XPath Карточка из результата экспорта.
     */
    private function lesson_card(
        array $node,
        bool $subtitles,
        bool $autoexpand = false,
        bool $expandmedia = false,
    ): XPath {
        global $DB, $PAGE;

        $page = [
            'sourceid' => 'materials', 'locator' => hash('sha256', 'materials'), 'title' => 'Lesson materials',
            'required' => false, 'completed' => false, 'sortindex' => 0,
        ];
        $prepared = [
            'metadata' => [
                'lessonid' => (int) $DB->get_field('smoothlingua', 'lessonid', ['id' => $PAGE->cm->instance], MUST_EXIST),
                'contentid' => 1, 'sourceid' => 'U7IN', 'title' => 'Listening', 'subtitle' => '', 'instancename' => 'Listening',
            ],
            'page' => $page + ['nodes' => [$node], 'selectedchoices' => [], 'viewkeys' => [], 'keepkeys' => [], 'branchkeys' => []],
            'pages' => [$page], 'managed' => null, 'failures' => [],
            'footernavigation' => ['previous' => null, 'next' => null],
            'statistics' => [
                'known' => false, 'requiredwork' => 0, 'completedwork' => 0, 'requiredpages' => 0, 'completedpages' => 0,
                'firstsubmitted' => null, 'lastsubmitted' => null, 'finishedsubmitted' => null,
            ],
        ];
        $preferences = [
            'hidecompleted' => false, 'autoexpand' => $autoexpand, 'expandmedia' => $expandmedia, 'subtitles' => $subtitles,
            'editable' => true, 'navigation' => 'contents',
        ];
        $context = lesson::export($this->output, $this->cmid, course_get_url($PAGE->course), $prepared, $preferences);
        return $this->dom($this->output->render_from_template('mod_smoothlingua/lesson_node', $context['nodes'][0]));
    }

    /** @return array<string,array{string,string,bool,bool}> Локали, движки и оба начальных значения для AV. */
    public static function subtitle_player_cases(): array {
        return [
            'en native audio off' => ['en', 'audio', false, false],
            'en native video on' => ['en', 'video', false, true],
            'en videojs audio on' => ['en', 'audio', true, true],
            'en videojs video off' => ['en', 'video', true, false],
            'ru native audio on' => ['ru', 'audio', false, true],
            'ru native video off' => ['ru', 'video', false, false],
            'ru videojs audio off' => ['ru', 'audio', true, false],
            'ru videojs video on' => ['ru', 'video', true, true],
        ];
    }

    /**
     * Проверяет подписи, исходный порядок и начальную конфигурацию обеих ветвей рендера.
     *
     * @param string $language Локаль текущего запроса.
     * @param string $kind Тег штатного элемента воспроизведения.
     * @param bool $videojs Включён штатный Moodle Video.js.
     * @param bool $subtitles Действует начальная настройка субтитров.
     */
    #[DataProvider('subtitle_player_cases')]
    public function test_media_player_labels_order_and_initial_subtitles(
        string $language,
        string $kind,
        bool $videojs,
        bool $subtitles,
    ): void {
        global $CFG;

        $originallangroot = $CFG->langotherroot;
        $previous = force_current_language('');
        try {
            if ($language === 'ru' && !get_string_manager()->translation_exists('ru', false)) {
                $this->register_russian_language();
            }
            force_current_language($language);
            self::assertSame($language, current_language());
            media::set_enabled_plugins($videojs ? ['videojs'] : []);
            $labels = $language === 'ru'
                ? [[], ['Субтитры'], ['Вариант 1', 'Вариант 2'], ['Вариант 1', 'Вариант 2', 'Вариант 3']]
                : [[], ['Subtitles'], ['Version 1', 'Version 2'], ['Version 1', 'Version 2', 'Version 3']];
            $title = $language === 'ru' ? 'Медиа' : 'Media';
            foreach ($labels as $index => $expected) {
                [$node, $tracks] = $this->media_with_tracks($kind, 40 + $index, count($expected));
                $dom = $this->lesson_card($node, $subtitles);
                $heading = $this->one($dom, '//*[@data-sl-card-title-text]');
                self::assertSame($title, trim($heading->textContent));
                $player = $this->one($dom, "//$kind" . '[@controls and @preload="metadata"]');
                self::assertSame($title, $player->getAttribute('title'));
                self::assertSame($title, $player->getAttribute('aria-label'));
                self::assertFalse($player->hasAttribute('autoplay'));
                self::assertSame($node['data'][0]['value']['url']->out(false),
                    $this->one($dom, "//$kind/source")->getAttribute('src'));
                $this->assert_setup($player, $videojs, $language, count($expected));
                $this->assert_tracks($dom, $player, $tracks, $expected, $subtitles);
            }
        } finally {
            if ($CFG->langotherroot !== $originallangroot) {
                $CFG->langotherroot = $originallangroot;
                get_string_manager(true)->reset_caches(true);
            }
            force_current_language($previous);
        }
    }

    /** Регистрирует ru для Moodle PHPUnit. Строки компонента остаются в его языковом пакете. */
    private function register_russian_language(): void {
        global $CFG;

        $directory = make_request_directory();
        self::assertIsString($directory);
        self::assertTrue(mkdir($directory . '/ru'));
        $config = "<?php\n\$string['thislanguage'] = 'Русский';\n\$string['parentlanguage'] = 'en';\n";
        self::assertSame(strlen($config), file_put_contents($directory . '/ru/langconfig.php', $config));
        $CFG->langotherroot = $directory;
        get_string_manager(true)->reset_caches(true);
    }

    /**
     * Создаёт файлы с техническими именами в порядке, отличном от сортировки по имени и ID.
     *
     * @param string $kind Формат основного ресурса.
     * @param int $id Идентификатор карточки в снимке.
     * @param int $count Число допустимых дорожек рядом с недоступными.
     * @return array{array,list<array>} Допущенная нода и ожидания для фактически доступных VTT.
     */
    private function media_with_tracks(string $kind, int $id, int $count): array {
        $assetid = $id * 10;
        [$extension, $mime, $filename] = $kind === 'audio'
            ? ['mp3', 'audio/mpeg', 'output-id3.mp3'] : ['mp4', 'video/mp4', 'output-video.mp4'];
        $source = $this->asset($assetid, "Resource ID 16.$extension", "asset.$extension",
            $mime, fixture_data::bytes('assets/' . $filename), true);
        $wrongmime = $this->asset($assetid + 1, 'Deceptive.vtt', 'wrong.bin', 'application/octet-stream',
            fixture_data::bytes('assets/output-opaque.bin'), true);
        $missing = [
            'assetid' => $assetid + 2, 'sourcefilename' => 'Missing.vtt', 'mimetype' => 'text/vtt', 'filesize' => null,
            'file' => null, 'url' => null, 'downloadurl' => null,
        ];
        $vtt = fixture_data::bytes('assets/output-caption.vtt');
        $noinline = $this->asset($assetid + 3, 'Download only.vtt', 'asset.vtt', 'text/vtt', $vtt, false);
        $data = [
            $this->datum(0, 'media', 'body', $source),
            $this->datum(2, 'media', 'subtitles', $wrongmime),
            $this->datum(5, 'media', 'subtitles', $missing),
            $this->datum(7, 'media', 'subtitles', $noinline),
            $this->datum(9, 'text', 'script', 'Own transcript'),
        ];
        $tracks = [];
        $names = array_slice(['Zulu-en.vtt', 'Alpha-ru.vtt', 'Zulu-en.vtt'], 0, $count);
        foreach ($names as $index => $name) {
            $track = $this->asset($assetid + 7 - $index, $name, 'asset.vtt', 'text/vtt',
                str_replace('Caption', 'Caption ' . ($index + 1), $vtt), true);
            $tracks[] = $track;
            $data[] = $this->datum(12 + $index * 7, 'media', 'subtitles', $track);
        }
        return [$this->node('media', $data, $id), $tracks];
    }

    /**
     * Сверяет настройки Video.js, доступные до монтирования штатного плеера.
     *
     * @param Element $player Исходный AV.
     * @param bool $videojs Включён штатный движок.
     * @param string $language Локаль интерфейса.
     * @param int $count Число допустимых дорожек в плеере.
     */
    private function assert_setup(Element $player, bool $videojs, string $language, int $count): void {
        self::assertSame($videojs, $player->hasAttribute('data-setup-lazy'));
        if (!$videojs) {
            return;
        }
        $setup = json_decode($player->getAttribute('data-setup-lazy'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($language, $setup['language']);
        self::assertSame(false, $setup['autoplay'] ?? false);
        self::assertSame([0.5, 0.75, 1, 1.25, 1.5, 1.75, 2], $setup['playbackRates']);
        self::assertTrue($setup['userActions']['hotkeys']);
        if ($count > 1) {
            self::assertSame(false, $setup['html5']['nativeTextTracks'] ?? null);
        } else {
            self::assertNotSame(false, $setup['html5']['nativeTextTracks'] ?? null);
        }
    }

    /**
     * Сверяет допущенные файлы, их подписи и единственный возможный default.
     *
     * @param XPath $dom Разобранный результат рендера.
     * @param Element $player Конкретный AV, которому принадлежат дорожки.
     * @param list<array> $expected Исходные доступные дорожки.
     * @param list<string> $labels Ожидаемые локализованные подписи.
     * @param bool $subtitles Действует начальная настройка субтитров.
     */
    private function assert_tracks(XPath $dom, Element $player, array $expected, array $labels, bool $subtitles): void {
        $tracks = $dom->query('./track', $player);
        self::assertCount(count($expected), $tracks);
        $downloads = [];
        foreach ($dom->query('//*[@data-sl-material-menu]//a[@href]') as $link) {
            $downloads[] = $link->getAttribute('href');
        }
        foreach ($tracks as $index => $track) {
            self::assertSame($expected[$index]['url']->out(false), $track->getAttribute('src'));
            self::assertSame('subtitles', $track->getAttribute('kind'));
            self::assertSame('und', $track->getAttribute('srclang'));
            self::assertSame($labels[$index], $track->getAttribute('label'));
            self::assertSame($subtitles && $index === 0, $track->hasAttribute('default'));
            self::assertContains($expected[$index]['downloadurl']->out(false), $downloads);
        }
    }

    /** Проверяет SSR аудио, собственный VTT, закрытую расшифровку и команды двух одноимённых карточек. */
    public function test_native_audio_uses_own_urls_transcript_and_independent_menus(): void {
        media::set_enabled_plugins([]);
        $first = $this->audio_card(12, 'First &#65; <em>speaker</em>');
        $second = $this->audio_card(17, 'Second speaker');
        $html = '';
        foreach ([$first, $second] as $node) {
            $domid = 'lesson-audio-' . $node['nodeid'];
            $card = material::project($node, [], $domid, $this->context, $this->card_url($node), false);
            self::assertFalse($card['authortitle']);
            self::assertSame('Media', $card['title']);
            self::assertSame('closed', $card['disclosure']);
            $body = $this->output->render_from_template('mod_smoothlingua/material', ['parts' => $card['parts']]);
            $html .= '<section id="test-' . $domid . '">' . $card['menuhtml'] . $body . '</section>';
        }
        $dom = $this->dom($html);
        self::assertCount(2, $dom->query('//audio[@controls]'));
        foreach ([$first, $second] as $index => $node) {
            $domid = 'lesson-audio-' . $node['nodeid'];
            $menu = $this->menu($dom, $domid);
            $this->assert_downloads($dom, $menu, $node);
            $tab = $dom->query('.//a[@target="_blank"]', $menu);
            self::assertCount(1, $tab);
            self::assertContains('noopener', explode(' ', $tab->item(0)->getAttribute('rel')));
            self::assertSame($this->card_url($node)->out(false), $tab->item(0)->getAttribute('href'));
            $start = $dom->query('.//a[@data-sl-media-start and @hidden]', $menu);
            self::assertCount(1, $start);
            $wrapperid = $start->item(0)->getAttribute('data-sl-media-start');
            self::assertSame('#' . $wrapperid, $start->item(0)->getAttribute('href'));
            $scope = '//*[@id="' . $wrapperid . '" and @data-sl-media]';
            $audio = $this->one($dom, $scope . '//audio[@controls and @preload="metadata"]');
            $source = $this->one($dom, $scope . '//audio/source');
            self::assertSame($node['data'][0]['value']['url']->out(false), $source->getAttribute('src'));
            $tracks = $audio->getElementsByTagName('track');
            self::assertCount(1, $tracks);
            self::assertSame('subtitles', $tracks->item(0)->getAttribute('kind'));
            self::assertSame('und', $tracks->item(0)->getAttribute('srclang'));
            self::assertSame($node['data'][2]['value']['url']->out(false), $tracks->item(0)->getAttribute('src'));
            $cardcontents = '//*[@id="test-' . $domid . '"]';
            $toggle = $this->one($dom, $cardcontents . '//*[@data-sl-script-toggle and @aria-expanded="false"]');
            $panelid = $toggle->getAttribute('aria-controls');
            $panel = '//*[@id="' . $panelid . '" and @data-sl-script-panel and @hidden]';
            $text = $index === 0 ? 'First &#65; <em>speaker</em>' : 'Second speaker';
            self::assertSame([$text, '0'], $this->texts($dom, $panel . '//p'));
        }
        self::assertCount(0, $dom->query('//*[@id = preceding::*/@id]'));
    }

    /** В самостоятельной вкладке остаются текст и три скачивания именно выбранной карточки. */
    public function test_standalone_media_reads_pinned_txt_and_excludes_neighbouring_script(): void {
        $node = $this->audio_card(12, 'Selected &#65; <em>literal</em>');
        $neighbour = $this->audio_card(17, 'FOREIGN-TRANSCRIPT');
        $script = $this->node('script', [$this->datum(0, 'text', 'body', 'FLAT-SCRIPT-ONLY'),
            $this->datum(1, 'media', 'body', $neighbour['data'][1]['value'])], 18);
        $html = $this->standalone($node, [$script]);
        $dom = $this->dom($html);
        $heading = $this->one($dom, '//h3');
        self::assertSame('Media', trim($heading->textContent));
        $menu = $this->menu($dom, 'smoothlingua-card-' . $this->cmid . '-12');
        $this->assert_downloads($dom, $menu, $node);
        self::assertCount(3, $dom->query('.//a', $menu));
        self::assertCount(0, $dom->query('//video|//audio|//img[not(ancestor::h3 or ancestor::*[@data-sl-material-menu])]|//track'
            . '|//*[@data-sl-media-start]|//a[@target="_blank"]'));
        self::assertSame(['Selected &#65; <em>literal</em>', '0'],
            $this->texts($dom, '//*[@data-sl-script-panel and not(ancestor-or-self::*[@hidden])]//p'));
        self::assertStringNotContainsString('FOREIGN-TRANSCRIPT', $html);
        self::assertStringNotContainsString('FLAT-SCRIPT-ONLY', $html);
        self::assertStringNotContainsString($neighbour['data'][1]['value']['downloadurl']->out(false), html_entity_decode($html));
        self::assertCount(0, $dom->query('//*[@data-sl-script-panel]//em'));
    }

    /** У видео с авторской расшифровкой нет скачивания вымышленного TXT или VTT. */
    public function test_inline_video_script_does_not_invent_transcript_or_track_downloads(): void {
        media::set_enabled_plugins([]);
        $file = $this->asset(51, 'Film &#65;.mp4', 'asset.mp4', 'video/mp4', fixture_data::bytes('assets/output-video.mp4'), true);
        $node = $this->node('media', [
            $this->datum(0, 'media', 'body', $file), $this->datum(1, 'text', 'script', 'Inline &#65;'),
        ]);
        $card = material::project($node, [], 'video-source', $this->context, $this->card_url($node), true);
        self::assertSame('closed', $card['disclosure']);
        $body = $this->output->render_from_template('mod_smoothlingua/material', ['parts' => $card['parts']]);
        $dom = $this->dom($card['menuhtml'] . $body);
        $this->one($dom, '//video[@controls and @playsinline and @preload="metadata"]');
        self::assertSame($file['url']->out(false), $this->one($dom, '//video/source')->getAttribute('src'));
        self::assertCount(0, $dom->query('//track'));
        $popup = $this->dom($this->standalone($node));
        self::assertSame('Media', trim($this->one($popup, '//h3')->textContent));
        $menu = $this->menu($popup, 'smoothlingua-card-' . $this->cmid . '-12');
        $downloads = $popup->query('.//a', $menu);
        self::assertCount(1, $downloads);
        self::assertSame($file['downloadurl']->out(false), $downloads->item(0)->getAttribute('href'));
        self::assertCount(0, $popup->query('//video|//track|//*[@data-sl-media-start]'));
        self::assertSame(['Inline &#65;'], $this->texts($popup, '//*[@data-sl-script-panel and not(@hidden)]//p'));
    }

    /** Только подтверждённая каноническая связь переносит длинное описание к изображению. */
    public function test_image_description_requires_matching_altcandidate(): void {
        $png = fixture_data::bytes('assets/material.png');
        $image = $this->asset(81, 'Plan &#65;.png', 'asset.png', 'image/png', $png, true);
        $node = $this->node('media', [$this->datum(0, 'media', 'body', $image)]);
        $alt = $this->node('alt', [$this->datum(0, 'text', 'body', 'Across &#65; & <em>left</em>')], 13);
        $node['altcandidate'] = 13;
        $card = material::project($node, [$alt], 'image-plan', $this->context, $this->card_url($node), false);
        self::assertSame('closed', $card['disclosure']);
        self::assertFalse($card['authortitle']);
        self::assertSame('Media', $card['title']);
        $html = $this->output->render_from_template('mod_smoothlingua/material', ['parts' => $card['parts']]);
        $dom = $this->dom($html);
        $picture = $this->one($dom, '//img[@src="' . $image['url']->out(false) . '"]');
        self::assertSame('Plan &#65;.png', $picture->getAttribute('alt'));
        self::assertContains('img-fluid', explode(' ', $picture->getAttribute('class')));
        $description = $this->one($dom, '//*[@id="' . $picture->getAttribute('aria-describedby') . '"]');
        self::assertStringContainsString('Across &#65; & <em>left</em>', $description->textContent);
        $popup = $this->dom($this->standalone($node, [$alt]));
        self::assertSame('Media', trim($this->one($popup, '//h3')->textContent));
        self::assertStringContainsString('Across &#65; & <em>left</em>', $popup->evaluate('string(//body)'));
        foreach ([null, 14] as $unconfirmed) {
            $node['altcandidate'] = $unconfirmed;
            self::assertStringNotContainsString('Across', $this->standalone($node, [$alt]));
        }
        $independent = $this->dom($this->standalone($alt));
        self::assertSame('Description', trim($this->one($independent, '//h3')->textContent));
        self::assertStringContainsString('Across &#65; & <em>left</em>', $independent->evaluate('string(//body)'));
    }

    /** Проверяет границы списка прямых данных виджета через DOM реально отображённых плееров. */
    public function test_widget_direct_media_never_borrows_a_track_across_a_gap_or_collection(): void {
        media::set_enabled_plugins([]);
        $node = $this->audio_card(12, 'First transcript');
        $other = $this->audio_card(17, 'Second transcript');
        [$first, , $track] = array_column($node['data'], 'value');
        [$second, , $othertrack] = array_column($other['data'], 'value');
        $data = [
            $this->datum(1, 'media', 'body', $first, 'First file hint'),
            $this->datum(3, 'media', 'subtitles', $othertrack),
            $this->datum(5, 'collection', 'body', [
                $this->datum(1, 'media', 'body', $second),
                $this->datum(2, 'media', 'subtitles', $track),
            ], 'Inner files'),
        ];
        $parts = material::project_data($data, 'exercise-direct', $this->context, true);
        self::assertSame([1, 3, 5], array_column($parts, 'sortindex'));
        $html = $this->output->render_from_template('mod_smoothlingua/material', ['parts' => array_column($parts, 'part')]);
        $dom = $this->dom($html);
        self::assertCount(2, $dom->query('//audio[@controls]'));
        self::assertCount(0, $dom->query('//*[@data-sl-disclosure]'));
        self::assertCount(0, $dom->query('//audio[source/@src="' . $first['url']->out(false) . '"]/track'));
        $nested = '//audio[source/@src="' . $second['url']->out(false) . '"]/track';
        $owntrack = $this->one($dom, $nested);
        self::assertSame($track['url']->out(false), $owntrack->getAttribute('src'));
        self::assertSame('Subtitles', $owntrack->getAttribute('label'));
        self::assertTrue($owntrack->hasAttribute('default'));
        self::assertCount(0, $dom->query('//audio[@autoplay]'));
        self::assertCount(0, $dom->query('//a[@target="_blank"]'));
        self::assertCount(0, $dom->query('//*[@id = preceding::*/@id]'));
        self::assertStringContainsString('First file hint', $dom->evaluate('string(//body)'));
        self::assertStringContainsString('Inner files', $dom->evaluate('string(//body)'));
    }

    /** У разрешённого отсутствующего файла остаётся локальное сообщение, у соседа — настоящее скачивание. */
    public function test_direct_file_failure_is_local_and_non_inline_original_remains_downloadable(): void {
        $missing = [
            'assetid' => 91, 'sourcefilename' => 'Lost &#65;.pdf', 'mimetype' => null, 'filesize' => null,
            'file' => null, 'url' => null, 'downloadurl' => null,
        ];
        $safe = $this->asset(92, '0', 'asset', 'application/octet-stream', fixture_data::bytes('assets/output-opaque.bin'), false);
        $parts = material::project_data([
            $this->datum(3, 'media', 'body', $missing, 'First file hint'),
            $this->datum(9, 'media', 'body', $safe, 'Keep hint'),
        ], 'files', $this->context, false);
        self::assertSame([3, 9], array_column($parts, 'sortindex'));
        $firsthtml = $this->output->render_from_template('mod_smoothlingua/material_data', $parts[0]['part']);
        $failed = $this->dom($firsthtml);
        self::assertStringContainsString('Lost &#65;.pdf', $failed->evaluate('string(//body)'));
        self::assertStringContainsString('First file hint', $failed->evaluate('string(//body)'));
        self::assertCount(0, $failed->query('//a[@href]|//audio|//video|//track'));
        $html = $this->output->render_from_template('mod_smoothlingua/material_data', $parts[1]['part']);
        $good = $this->dom($html);
        $download = $this->one($good, '//*[@data-sl-material-menu]//a[contains(normalize-space(.), "Download media")]');
        self::assertSame($safe['downloadurl']->out(false), $download->getAttribute('href'));
        self::assertStringContainsString('Keep hint', $good->evaluate('string(//body)'));
        self::assertCount(0, $good->query('//audio|//video|//track|//a[@target="_blank"]|//*[@data-sl-media-start]'));
        $card = $this->node('media', [$this->datum(1, 'media', 'body', $safe)]);
        self::assertSame('Media', trim($this->one($this->dom($this->standalone($card)), '//h3')->textContent));
    }

    /** Файл расшифровки с неверным UTF-8 сохраняет ссылку и не подменяется текстом другой карточки. */
    public function test_invalid_transcript_encoding_retains_own_download_and_valid_track(): void {
        media::set_enabled_plugins([]);
        $node = $this->audio_card(12, 'Unused old transcript');
        $bad = $this->asset(205, 'Broken transcript.txt', 'asset.txt', 'text/plain', fixture_data::bytes('assets/output-broken-transcript.txt'), true);
        $node['data'][1]['value'] = $bad;
        $card = material::project($node, [], 'audio-encoding', $this->context, $this->card_url($node), false);
        $html = $card['menuhtml'] . $this->output->render_from_template('mod_smoothlingua/material', ['parts' => $card['parts']]);
        $dom = $this->dom($html);
        $this->assert_downloads($dom, $this->menu($dom, 'audio-encoding'), $node);
        self::assertStringContainsString('Broken transcript.txt', $dom->evaluate('string(//body)'));
        self::assertStringNotContainsString('Unused old transcript', $html);
        self::assertStringNotContainsString('Broken�( bytes', $html);
        self::assertSame($node['data'][2]['value']['url']->out(false), $this->one($dom, '//audio/track')->getAttribute('src'));
    }
}
