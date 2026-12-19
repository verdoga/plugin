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

use core\context\module;
use core\context\system;
use core\output\core_renderer;
use core\output\icon_system;
use DOMDocument;
use DOMElement;
use DOMXPath;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * Проверяет значки, подписи типов и независимость авторских и доступных имён карточек.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(card_type::class)]
#[CoversClass(lesson::class)]
#[CoversClass(material::class)]
final class card_type_test extends \advanced_testcase {
    /** @var string XPath для штатного класса графики Moodle. */
    private const string ICON_CLASS = 'contains(concat(" ", normalize-space(@class), " "), " icon ")';

    /** @var string XPath для локализованной скрытой подписи. */
    private const string HIDDEN_LABEL = 'contains(concat(" ", normalize-space(@class), " "), " visually-hidden ")';

    /** @return array<string, array{string, string, string, string}> Тип, ключ Moodle и подписи на двух языках. */
    public static function types(): array {
        return [
            'task' => ['task', 'i/competencies', 'Exercise', 'Упражнение'],
            'step' => ['step', 'e/numbered_list', 'Step', 'Шаг'],
            'variants' => ['variants', 'e/layers', 'Variants', 'Варианты'],
            'variant' => ['variant', 'i/section', 'Variant', 'Вариант'],
            'heading' => ['heading', 'e/styleparagraph', 'Heading', 'Заголовок'],
            'text' => ['text', 'e/align_left', 'Text', 'Текст'],
            'instruction' => ['instruction', 'i/flagged', 'Instructions', 'Инструкции'],
            'note' => ['note', 'e/file-text', 'Note', 'Примечание'],
            'alt' => ['alt', 'i/circleinfo', 'Description', 'Описание'],
            'script' => ['script', 'e/toggle_blockquote', 'Script', 'Текст к записи'],
            'hint' => ['hint', 'e/help', 'Hint', 'Подсказка'],
            'answerKey' => ['answerKey', 'i/grades', 'Answers', 'Ответы'],
            'example' => ['example', 'i/star', 'Example', 'Пример'],
            'wordList' => ['wordList', 'e/bullet_list', 'Word list', 'Список слов'],
            'table' => ['table', 'e/table', 'Table', 'Таблица'],
            'media' => ['media', 'i/messagecontentmultimediageneral', 'Media', 'Медиа'],
            'question' => ['question', 'i/questions', 'Question', 'Вопрос'],
            'multifill' => ['multifill', 'i/edit', 'Fill in the blanks', 'Заполнение пропусков'],
            'singleChoice' => ['singleChoice', 'i/uncheckedcircle', 'Single choice', 'Одиночный выбор'],
            'multipleChoice' => ['multipleChoice', 'e/select_all', 'Multiple choice', 'Множественный выбор'],
            'matching' => ['matching', 'i/link', 'Matching', 'Сопоставление'],
            'ordering' => ['ordering', 't/sort_by', 'Ordering', 'Упорядочивание'],
            'fallback' => ['internal_unmapped_type', 'i/files', 'Card', 'Карточка'],
        ];
    }

    /** Проверяет тип в обеих локалях и результат штатных систем значков. */
    #[DataProvider('types')]
    public function test_type_uses_native_graphic_and_one_localized_label(
        string $type,
        string $pix,
        string $english,
        string $russian,
    ): void {
        global $PAGE;

        $this->resetAfterTest();
        $PAGE->set_context(system::instance());
        $PAGE->set_url('/');
        $PAGE->force_theme('boost');
        $output = $PAGE->get_renderer('core');
        icon_system::reset_caches();
        self::assertInstanceOf(icon_system::FONTAWESOME, icon_system::instance());
        $labels = ['en' => $english, 'ru' => $russian];
        $this->in_card_languages(function (string $language) use ($output, $type, $pix, $labels): void {
            $label = $labels[$language];
            $named = card_type::export($type, 'Карта &#65; & <em>0</em>');
            self::assertSame($pix, $named['pixkey']);
            self::assertSame($label, $named['typelabel']);
            $this->assert_native_icon($output, $named, $pix, $label, 'i');

            $same = card_type::export($type, '  ' . \core_text::strtoupper($label) . '  ');
            self::assertSame($pix, $same['pixkey']);
            self::assertSame('', $same['typelabel']);
            $this->assert_native_icon($output, $same, $pix, '', 'i');
            $this->assert_standard_icon($output, $named, $pix, $label);
        });
    }

    /** Проверяет согласованные исключения для сгенерированной подписи. */
    public function test_generated_title_omits_only_a_type_it_already_expresses(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user(['lang' => 'en']));
        foreach (['task' => 'Exercise 1', 'step' => 'Step 2', 'variant' => 'Variant 3'] as $type => $generated) {
            self::assertSame('', card_type::export($type, $generated, true)['typelabel']);
            self::assertNotSame('', card_type::export($type, $generated)['typelabel']);
        }
        self::assertSame('Ordering', card_type::export('ordering', 'Task 1')['typelabel']);
        self::assertSame('Fill in the blanks', card_type::export('multifill', 'Task 2')['typelabel']);
    }

    /** Проверяет штатный графический fallback темы, сохраняя настройку Boost после проверки. */
    private function assert_standard_icon(core_renderer $output, array $context, string $pix, string $label): void {
        global $PAGE;

        $original = $PAGE->theme->iconsystem;
        try {
            $PAGE->theme->iconsystem = icon_system::STANDARD;
            icon_system::reset_caches();
            $this->assert_native_icon($output, $context, $pix, $label, 'img');
        } finally {
            $PAGE->theme->iconsystem = $original;
            icon_system::reset_caches();
        }
    }

    /**
     * Сравнивает графику со штатной отрисовкой Moodle, а подпись с ожидаемым локализованным текстом.
     *
     * @param core_renderer $output Рендерер текущей темы.
     * @param array{pixkey:string,typelabel:string} $context Проекция допущенного типа.
     * @param string $pix Ключ ожидаемой графики ядра.
     * @param string $label Единственная дополнительная подпись.
     * @param string $tag Нативное представление графики для этой системы значков.
     */
    private function assert_native_icon(
        core_renderer $output,
        array $context,
        string $pix,
        string $label,
        string $tag,
    ): void {
        $fragment = $output->render_from_template('mod_smoothlingua/card_type_icon', $context);
        $dom = $this->dom($fragment);
        $graphic = $this->one($dom, '//*[@data-sl-card-icon and @aria-hidden="true"]');
        $icon = $this->one($dom, './/*[' . self::ICON_CLASS . ']', $graphic);
        self::assertCount(1, $dom->query('//*[' . self::ICON_CLASS . ']'));
        self::assertSame($tag, $icon->tagName);
        $native = $this->dom($output->pix_icon($pix, '', 'core'));
        $expected = $this->one($native, '//*[' . self::ICON_CLASS . ']');
        self::assertSame($expected->getAttribute('class'), $icon->getAttribute('class'));
        self::assertSame($expected->getAttribute('src'), $icon->getAttribute('src'));
        self::assertSame('true', $icon->getAttribute('aria-hidden'));
        self::assertSame('', $icon->getAttribute('alt'));
        self::assertSame('', trim($graphic->textContent));
        self::assertCount(0, $dom->query('//*[@tabindex or @aria-label or @title or self::a or self::button]'));
        $hidden = $dom->query('//*[' . self::HIDDEN_LABEL . ' and not(ancestor-or-self::*[@aria-hidden="true"])]');
        self::assertCount($label === '' ? 0 : 1, $hidden);
        self::assertCount($label === '' ? 0 : 1, $dom->query('following-sibling::*[' . self::HIDDEN_LABEL . ']', $graphic));
        self::assertSame($label, trim($dom->evaluate('string(//body)')));
    }

    /** Проверяет авторские заголовки, уровни, область таблицы и alt в общей выдаче плеера. */
    public function test_mixed_cards_keep_their_title_and_semantic_scope(): void {
        $this->resetAfterTest();
        [$course, $lessonid, $cmid] = $this->open_lesson();
        $literal = 'Раздел &#65; & <em>0</em>';
        $alt = $this->node(7, 'alt', null, "Кратко &#65; & <em>0</em>\nТочное описание");
        $media = $this->node(6, 'media', null, null);
        $media['data'] = [$this->datum(0, 'body', $this->image_asset($cmid))];
        $media['altcandidate'] = 7;
        $unconfirmed = $this->node(10, 'media', null, null);
        $unconfirmed['data'] = $media['data'];
        $unconfirmed['altcandidate'] = 999;
        $nodes = [
            $this->node(1, 'heading', '0', null),
            $this->node(2, 'task', 'Practice', null, [$this->node(3, 'step', 'Warm up', null)]),
            $this->node(4, 'note', $literal, 'A note', [$this->node(8, 'text', 'Nested', 'Nested prose')]),
            $this->node(5, 'table', $literal, "| A | B |\n---\n| C | D |"),
            $media,
            $alt,
            $this->node(9, 'alt', 'Own description', 'An independent description'),
            $unconfirmed,
        ];
        $dom = $this->lesson_dom($course, $lessonid, $cmid, $nodes);
        $this->assert_card($dom, $cmid, 1, 'h4', '0', 'Heading');
        $this->assert_card($dom, $cmid, 2, 'h4', 'Practice', 'Exercise');
        $this->assert_card($dom, $cmid, 3, 'h5', 'Warm up', 'Step');
        $this->assert_card($dom, $cmid, 4, 'h5', $literal, 'Note');
        $tabletitle = $this->assert_card($dom, $cmid, 5, 'h5', $literal, 'Table');
        $this->assert_card($dom, $cmid, 7, 'h5', 'Description', '');
        $this->assert_card($dom, $cmid, 8, 'h6', 'Nested', 'Text');
        $this->assert_card($dom, $cmid, 9, 'h5', 'Own description', 'Description');

        self::assertCount(10, $dom->query('//*[@data-sl-card-icon]'));
        $table = $this->one($dom, '//table');
        self::assertSame($tabletitle->getAttribute('id'), $table->getAttribute('aria-labelledby'));
        $picture = $this->one($dom, '//*[@id="smoothlingua-node-' . $cmid . '-6"]//img[@aria-describedby]');
        self::assertSame('Кратко &#65; & <em>0</em>', $picture->getAttribute('alt'));
        $description = $this->one($dom, '//*[@id="' . $picture->getAttribute('aria-describedby') . '"]');
        self::assertSame('Точное описание', trim($description->textContent));
        $unrelated = $this->one($dom, '//*[@id="smoothlingua-node-' . $cmid . '-10"]//img[@alt="Diagram.png"]');
        self::assertFalse($unrelated->hasAttribute('aria-describedby'));
    }

    /** Файловое тело описания сохраняет свой адрес, а заголовок получает точную подпись типа. */
    public function test_alt_file_title_is_description_in_both_languages(): void {
        $this->resetAfterTest();
        [, , $cmid] = $this->open_lesson();
        $alt = $this->node(11, 'alt', null, null);
        $asset = $this->image_asset($cmid);
        $alt['data'] = [$this->datum(0, 'body', $asset)];
        $labels = ['en' => 'Description', 'ru' => 'Описание'];
        $this->in_card_languages(function (string $language) use ($alt, $asset, $cmid, $labels): void {
            $card = material::project($alt, [], 'file-description', module::instance($cmid), null, false);
            self::assertSame($labels[$language], $card['title']);
            self::assertFalse($card['authortitle']);
            $dom = $this->dom($card['menuhtml']);
            $this->one($dom, '//a[@href="' . $asset['downloadurl']->out(false) . '"]');
        });
    }

    /**
     * Регистрирует тестовый язык в менеджере строк Moodle и загружает переводы плагина из его пакетов.
     *
     * @param callable(string): void $check Проверка результата при активном языке.
     */
    private function in_card_languages(callable $check): void {
        global $CFG;

        $root = make_request_directory();
        $original = [$CFG->langotherroot, $CFG->langlocalroot, $CFG->langlist ?? null];
        $CFG->langotherroot = $CFG->langlocalroot = $root;
        $CFG->langlist = '';
        try {
            self::assertTrue(mkdir("$root/ru"));
            $config = "<?php\n\$string['thislanguage'] = 'Русский';\n";
            self::assertSame(strlen($config), file_put_contents("$root/ru/langconfig.php", $config));
            get_string_manager(true)->reset_caches(true);
            foreach (['en', 'ru'] as $language) {
                $previous = force_current_language($language);
                try {
                    self::assertSame($language, current_language());
                    $check($language);
                } finally {
                    force_current_language($previous);
                }
            }
        } finally {
            [$CFG->langotherroot, $CFG->langlocalroot] = $original;
            if ($original[2] === null) {
                unset($CFG->langlist);
            } else {
                $CFG->langlist = $original[2];
            }
            get_string_manager(true)->reset_caches(true);
            remove_dir($root);
        }
    }

    /**
     * Сверяет видимое имя, единственное место семантики и настоящий уровень заголовка.
     *
     * @param DOMXPath $dom Результат отрисовки плеера.
     * @param int $cmid Текущий элемент курса.
     * @param int $nodeid Допущенная нода.
     * @param string $level Ожидаемый нативный тег заголовка.
     * @param string $title Исходное видимое название.
     * @param string $label Ожидаемая скрытая подпись, если она нужна.
     * @return DOMElement Заголовок, на который могут ссылаться другие элементы.
     */
    private function assert_card(DOMXPath $dom, int $cmid, int $nodeid, string $level, string $title, string $label): DOMElement {
        $heading = $this->one($dom, '//' . $level . '[@id="smoothlingua-node-' . $cmid . '-' . $nodeid . '-title"]');
        $visible = $this->one($dom, './/*[@data-sl-card-title-text]', $heading);
        self::assertSame($title, $visible->textContent);
        self::assertCount(0, $dom->query('./*', $visible));
        $this->one($dom, 'preceding-sibling::*[@data-sl-card-icon and @aria-hidden="true"]', $visible);
        self::assertCount($label === '' ? 0 : 1, $dom->query('.//*[' . self::HIDDEN_LABEL . ']', $heading));
        $accessible = $label === '' ? $title : "$label $title";
        self::assertSame($accessible, $dom->evaluate('normalize-space(.)', $heading));
        return $heading;
    }

    /** @return array{stdClass, int, int} Допущенный курс и идентификаторы урока и элемента. */
    private function open_lesson(): array {
        global $CFG, $DB, $PAGE;

        require_once($CFG->dirroot . '/course/lib.php');
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $course->id, 'sourceid' => 'types', 'sourcekey' => hash('sha256', 'types'),
        ]);
        $instance = $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $lessonid, 'name' => 'Card types',
            'intro' => '', 'introformat' => FORMAT_HTML, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $course->id, 'instance' => $instance, 'visible' => 1,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($course, $cmid, 0, null, 'smoothlingua');
        $student = $generator->create_user(['lang' => 'en']);
        $generator->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        $PAGE->set_cm(get_fast_modinfo($course)->get_cm($cmid), $course);
        $PAGE->set_url('/mod/smoothlingua/view.php', ['id' => $cmid]);
        return [$course, $lessonid, $cmid];
    }

    /** @param list<array> $nodes Уже допущенные ноды текущего листа. */
    private function lesson_dom(stdClass $course, int $lessonid, int $cmid, array $nodes): DOMXPath {
        global $PAGE;

        $output = $PAGE->get_renderer('core');
        $page = [
            'sourceid' => 'mixed-types', 'locator' => hash('sha256', 'mixed-types'),
            'title' => 'Mixed card types', 'sortindex' => 0, 'required' => false, 'completed' => false,
        ];
        $prepared = [
            'metadata' => [
                'lessonid' => $lessonid, 'contentid' => 1, 'sourceid' => 'types',
                'title' => 'Card types', 'subtitle' => null, 'instancename' => 'Card types',
            ],
            'pages' => [$page], 'managed' => null, 'failures' => [],
            'statistics' => [
                'known' => false, 'requiredwork' => 0, 'completedwork' => 0, 'requiredpages' => 0, 'completedpages' => 0,
                'firstsubmitted' => null, 'lastsubmitted' => null, 'finishedsubmitted' => null,
            ],
            'footernavigation' => ['previous' => null, 'next' => null, 'haslinks' => false],
            'page' => $page + [
                'nodes' => $nodes, 'selectedchoices' => [], 'viewkeys' => [], 'keepkeys' => [],
                'branchkeys' => [], 'navkey' => hash('sha256', 'types-navigation'),
            ],
        ];
        $context = lesson::export($output, $cmid, course_get_url($course), $prepared, [
            'hidecompleted' => false, 'autoexpand' => false, 'expandmedia' => false, 'subtitles' => false,
            'editable' => true, 'navigation' => 'contents',
        ]);
        return $this->dom($output->render_from_template('mod_smoothlingua/lesson', $context));
    }

    /**
     * @param int $id Идентификатор допущенной ноды.
     * @param string $type Опубликованный тип.
     * @param string|null $title Собственное название.
     * @param string|null $body Собственное тело.
     * @param list<array> $children Допущенные потомки.
     * @return array DisplayNode смешанного листа.
     */
    private function node(int $id, string $type, ?string $title, ?string $body, array $children = []): array {
        $data = [];
        if ($title !== null) {
            $data[] = $this->datum(0, 'title', $title);
        }
        if ($body !== null) {
            $data[] = $this->datum(1, 'body', $body);
        }
        return [
            'nodeid' => $id, 'sourceid' => "card-$id", 'locator' => hash('sha256', "card-$id"),
            'nodetype' => $type, 'sortindex' => $id, 'data' => $data, 'nodes' => $children,
            'speaking' => null, 'stepped' => null, 'checkable' => null, 'speakingmode' => null,
            'gaps' => [], 'widgeterror' => false, 'work' => null, 'completed' => false, 'altcandidate' => null,
        ];
    }

    /** @return array Прямое текстовое или файловое значение допущенной ноды. */
    private function datum(int $index, string $role, string|array $value): array {
        return [
            'sortindex' => $index, 'datarole' => $role, 'datatype' => is_string($value) ? 'text' : 'media',
            'hint' => null, 'value' => $value,
        ];
    }

    /** @return array Закреплённый растровый материал с реальными URL Moodle File API. */
    private function image_asset(int $cmid): array {
        $file = get_file_storage()->create_file_from_pathname([
            'contextid' => module::instance($cmid)->id, 'component' => 'mod_smoothlingua',
            'filearea' => 'lessonasset', 'itemid' => 1, 'filepath' => '/', 'filename' => 'diagram.png', 'mimetype' => 'image/png',
        ], __DIR__ . '/../fixtures/assets/material.png');
        $path = [$file->get_contextid(), $file->get_component(), $file->get_filearea(), $file->get_itemid(),
            $file->get_filepath(), $file->get_filename()];
        return [
            'assetid' => 1, 'sourcefilename' => 'Diagram.png', 'mimetype' => $file->get_mimetype(),
            'filesize' => $file->get_filesize(), 'file' => $file,
            'url' => moodle_url::make_pluginfile_url(...$path),
            'downloadurl' => moodle_url::make_pluginfile_url(...$path, forcedownload: true),
        ];
    }

    /** Разбирает HTML с выбранной кодировкой, сохраняя литеральные сущности в текстовых узлах. */
    private function dom(string $html): DOMXPath {
        $doc = new DOMDocument();
        self::assertTrue($doc->loadHTML('<meta charset="utf-8"><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING));
        return new DOMXPath($doc);
    }

    /** Требует единственности элемента внутри ожидаемой области. */
    private function one(DOMXPath $dom, string $query, ?DOMElement $scope = null): DOMElement {
        $matches = $dom->query($query, $scope);
        self::assertCount(1, $matches, $query);
        $element = $matches->item(0);
        self::assertInstanceOf(DOMElement::class, $element);
        return $element;
    }
}
