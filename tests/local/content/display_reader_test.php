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

use cm_info;
use context_module;
use core\exception\moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use UnexpectedValueException;

/**
 * Проверки публичной проекции сохранённых ревизий и совместимости читателя 0.1.2.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(reader::class)]
#[CoversClass(multifill_markup::class)]
final class display_reader_test extends \advanced_testcase {
    /** @var int Начало диапазона координат в хранилище 0.1.2. */
    private const int GAP_BASE = 268435456;

    /** @var string Различимые байты исходного локатора, включая XMLDB-кодируемый NUL. */
    private const string PAGE = " Лист+%2B\0";

    /** Строка данных в форме стыка reader и multifill_markup. */
    private static function part(int $sortindex, string $value, string $datarole = 'body', string $hint = ''): array {
        return ['sortindex' => $sortindex, 'datatype' => 'text', 'datarole' => $datarole, 'hint' => $hint, 'value' => $value];
    }

    /** Авторская позиция поля в байтах выданной части. */
    private static function gap(int $sortindex, int $inputindex, int $byteoffset): array {
        return compact('sortindex', 'inputindex', 'byteoffset');
    }

    /** Сравнивает все поля и типы, сохраняя значимый порядок списков. */
    private function assert_projection(array $expected, array $actual): void {
        if (!array_is_list($expected)) {
            ksort($expected);
            ksort($actual);
        }
        $this->assertSame(array_keys($expected), array_keys($actual));
        foreach ($expected as $key => $value) {
            if (is_array($value)) {
                $this->assertIsArray($actual[$key]);
                $this->assert_projection($value, $actual[$key]);
            } else {
                $this->assertSame($value, $actual[$key]);
            }
        }
    }

    /** По нескольким старым частям нумерация сквозная, смещение локально каждой части. */
    public function test_project_display_legacy_checked(): void {
        $raw = [
            self::part(2, 'Я \_____ _____{PRIVATE}{SECOND}', hint: 'first hint'),
            self::part(4, "🙂\n_____{LAST}_", hint: 'second hint'),
        ];
        $this->assert_projection([
            'data' => [self::part(2, 'Я _____ _____', hint: 'first hint'), self::part(4, "🙂\n______", hint: 'second hint')],
            'gaps' => [self::gap(2, 1, 9), self::gap(4, 2, 5)],
        ], multifill_markup::project_display(revision_format::LEGACY, true, $raw));
    }

    /** Экранированная команда раскрывается один раз, цепочка исключается и при старом NULL-флаге. */
    public function test_project_display_legacy_editable(): void {
        $stored = "\t\\@AnSwEr visible\r\n@answering visible\nSee @answer today\n\\{L\\} \\___ _____{PRIVATE} _____";
        $visible = "\t@AnSwEr visible\r\n@answering visible\nSee @answer today\n{L} ___ _____ _____";
        foreach ([null, false] as $checked) {
            $this->assert_projection([
                'data' => [self::part(0, $visible), self::part(1, '')], 'gaps' => [],
            ], multifill_markup::project_display(revision_format::LEGACY, $checked, [self::part(0, $stored), self::part(1, '')]));
        }
    }

    /** Соседние подготовленные поля, одиночный суффикс и литеральная серия имеют разную форму в хранилище. */
    public function test_project_display_prepared_uses_stored_byte_intervals(): void {
        $raw = [
            self::part(3, '___________ Я \_____ _____'),
            self::part(8, '', 'multifillpart', 'later hint'),
            self::part(self::GAP_BASE, '_____', 'gap'),
            self::part(self::GAP_BASE + 5, '_____', 'gap'),
            self::part(self::GAP_BASE + 22, '_____', 'gap'),
        ];
        $this->assert_projection([
            'data' => [self::part(3, '___________ Я _____ _____'), self::part(8, 'later hint', 'hint')],
            'gaps' => [self::gap(3, 1, 0), self::gap(3, 2, 5), self::gap(3, 3, 21)],
        ], multifill_markup::project_display(revision_format::MULTIFILL, true, $raw));
    }

    /** Одно и то же подготовленное тело допустимо для textarea без строк gap. */
    public function test_project_display_prepared_editable_preserves_merged_markers(): void {
        $raw = [self::part(1, '__________ \___'), self::part(3, "\nend")];
        foreach ([false, null] as $checked) {
            $this->assert_projection([
                'data' => [self::part(1, '__________ ___'), self::part(3, "\nend")], 'gaps' => [],
            ], multifill_markup::project_display(revision_format::MULTIFILL, $checked, $raw));
        }
    }

    /**
     * Некорректная нода не даёт даже частичной формы.
     *
     * @return array<string,array{revision_format,?bool,list<array>}>
     */
    public static function corrupt_display_provider(): array {
        $legacy = revision_format::LEGACY;
        $prepared = revision_format::MULTIFILL;
        $first = self::part(self::GAP_BASE, '_____', 'gap');
        return [
            'legacy checked without chain' => [$legacy, true, [self::part(1, '_____')]],
            'legacy checked mixed' => [$legacy, true, [self::part(1, '_____{PRIVATE} _____')]],
            'legacy unterminated later body' => [$legacy, null, [self::part(1, 'ok'), self::part(2, '_____{PRIVATE')]],
            'legacy short raw marker' => [$legacy, false, [self::part(1, '___')]],
            'legacy raw command in later body' => [$legacy, false, [
                self::part(1, 'ok'), self::part(2, "visible\r\n \t@AnSwEr\u{00a0}PRIVATE"),
            ]],
            'prepared raw command' => [$prepared, true, [self::part(1, "_____\n@answer PRIVATE"), $first]],
            'prepared adjacent missing second' => [$prepared, true, [self::part(1, '__________'), $first]],
            'prepared separated missing second' => [$prepared, true, [self::part(1, '_____ _____'), $first]],
            'prepared uncovered short run' => [$prepared, true, [self::part(1, '_____ ___'), $first]],
            'prepared raw alternatives' => [$prepared, true, [self::part(1, '_____{PRIVATE}'), $first]],
            'prepared editable raw alternatives' => [$prepared, false, [self::part(1, '_____{PRIVATE}')]],
            'prepared escaped run has gap' => [$prepared, true, [
                self::part(1, '\_____'), self::part(self::GAP_BASE + 1, '_____', 'gap'),
            ]],
            'prepared overlap' => [$prepared, true, [
                self::part(1, '__________'), $first, self::part(self::GAP_BASE + 4, '_____', 'gap'),
            ]],
            'prepared offset splits utf8' => [$prepared, true, [
                self::part(1, 'Я_____'), self::part(self::GAP_BASE + 1, '_____', 'gap'),
            ]],
            'prepared missing all gaps' => [$prepared, true, [self::part(1, '_____')]],
            'prepared two checked bodies' => [$prepared, true, [self::part(1, '_____'), self::part(2, 'extra'), $first]],
            'prepared gap has wrong datatype' => [$prepared, true, [
                self::part(1, '_____'), array_replace($first, ['datatype' => 'collection', 'value' => []]),
            ]],
            'prepared editable with gap' => [$prepared, false, [self::part(1, '_____'), $first]],
        ];
    }

    /** Исключение безопасно также при повреждённой альтернативе или команде. */
    #[DataProvider('corrupt_display_provider')]
    public function test_project_display_rejects_corruption(revision_format $format, ?bool $checked, array $data): void {
        try {
            multifill_markup::project_display($format, $checked, $data);
            $this->fail('Повреждённая нода выдана.');
        } catch (UnexpectedValueException $error) {
            $this->assertStringNotContainsString('PRIVATE', $error->getMessage());
        }
    }

    /** Старые потребители отдельно получают сырые токены, разобранное тело и проекцию подтверждённых координат. */
    public function test_project_display_existing_markup_contracts(): void {
        $stored = 'Я\___ _____{A}';
        $tokens = iterator_to_array(multifill_markup::tokens($stored), false);
        $this->assertSame(['text', 'gap', 'answer'], array_column($tokens, 'kind'));
        $this->assertSame(7, $tokens[1]['start']);
        $this->assertSame('A', $tokens[2]['value']);
        $this->assert_projection([
            'ordinary' => false, 'marked' => true, 'text' => 'Я\___ _____', 'error' => null,
        ], multifill_markup::analyse($stored));
        $this->assert_projection([
            'text' => 'Я___ _____', 'gapoffsets' => [6],
        ], multifill_markup::project_body('Я\___ _____', [7]));
    }

    /**
     * Создаёт реальный CM с записанным учащимся, отдельно от чистых проверок разметки.
     *
     * @return array{int,cm_info} ID постоянного урока и доступный пользователю элемент курса.
     */
    private function activity(): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $course->id, 'sourceid' => 'Lesson', 'sourcekey' => identity::lesson_key('Lesson'),
        ]);
        $instance = $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $lessonid, 'name' => 'Display reader',
            'intro' => '', 'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $cmid = add_course_module((object) [
            'course' => $course->id, 'instance' => $instance,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($course->id, $cmid, 0);
        $this->setUser($student);
        return [$lessonid, get_fast_modinfo($course)->get_cm($cmid)];
    }

    /** Сохраняет публикацию, чей журнал импорта уже удалён. */
    private function revision(int $lessonid, int $version, revision_format $format): array {
        global $DB;
        $contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $lessonid, 'version' => $version, 'renderformat' => $format->value, 'formatversion' => '1.0',
            'title' => 'Fixture', 'linecount' => 4, 'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ]);
        $pageid = $this->page($contentid, self::PAGE, 0);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $lessonid]);
        return [$contentid, $pageid];
    }

    /** Точный локатор вычисляется по исходным байтам до кодирования для XMLDB. */
    private function page(int $contentid, string $sourceid, int $sortindex): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_page', [
            'contentid' => $contentid, 'sourceid' => text_storage::encode($sourceid),
            'sourcekey' => hash('sha256', $sourceid), 'sortindex' => $sortindex,
        ]);
    }

    /** Размещает постоянную ноду, создавая её только при первом выпуске. */
    private function place(
        int $lessonid,
        int $contentid,
        int $pageid,
        string $sourceid,
        string $nodetype,
        int $sortindex,
        ?bool $checkable = null,
        ?int $parent = null,
    ): int {
        global $DB;
        $key = ['lessonid' => $lessonid, 'sourcekey' => hash('sha256', $sourceid)];
        $nodeid = $DB->get_field('smoothlingua_node', 'id', $key);
        if ($nodeid === false) {
            $nodeid = $DB->insert_record('smoothlingua_node', $key + ['sourceid' => text_storage::encode($sourceid)]);
        }
        return (int) $DB->insert_record('smoothlingua_nodecontent', [
            'contentid' => $contentid, 'pageid' => $pageid, 'nodeid' => $nodeid, 'parentid' => $parent,
            'nodetype' => $nodetype, 'sortindex' => $sortindex, 'checkable' => $checkable,
        ]);
    }

    /** Сохраняет собственное поле ноды или элемент коллекции. */
    private function datum(
        int $placement,
        int $sortindex,
        ?string $role,
        ?string $value,
        string $type = 'text',
        ?int $parent = null,
        string $hint = '',
    ): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $placement, 'parentid' => $parent, 'sortindex' => $sortindex, 'datatype' => $type,
            'datarole' => $role, 'textvalue' => text_storage::encode($value), 'hint' => text_storage::encode($hint),
        ]);
    }

    /** Медиа-метастрока принадлежит только своему размещению и своей ревизии. */
    private function asset(int $placement, string $name): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_asset', [
            'dataid' => $this->datum($placement, 1, 'body', null, type: 'media'),
            'sourcefilename' => $name, 'filename' => 'asset.txt', 'mimetype' => 'text/plain',
            'filesize' => 4, 'contenthash' => sha1('text'),
        ]);
    }

    /** Сохраняет настоящий PNG с MIME, который для этих байтов выбрал импортёр. */
    private function png(int $contextid, int $placement, string $declared): \stored_file {
        global $CFG, $DB;
        $path = $CFG->libdir . '/tests/fixtures/gd-logo.png';
        $metadata = (object) [
            'filename' => 'asset.png', 'datarole' => 'body', 'mimetype' => text_storage::encode($declared),
        ];
        $mime = staging::safe_mimetype($metadata, $path);
        $this->assertSame('image/png', $mime);
        $assetid = (int) $DB->insert_record('smoothlingua_asset', [
            'dataid' => $this->datum($placement, 0, 'body', null, type: 'media'),
            'filename' => $metadata->filename, 'sourcefilename' => 'picture.png', 'mimetype' => $metadata->mimetype,
            'filesize' => filesize($path), 'contenthash' => sha1_file($path),
        ]);
        return get_file_storage()->create_file_from_pathname([
            'contextid' => $contextid, 'component' => 'mod_smoothlingua', 'filearea' => 'lessonasset',
            'itemid' => $assetid, 'filepath' => '/', 'filename' => $metadata->filename, 'mimetype' => $mime,
        ], $path);
    }

    /** @return array<string,array{string,?string}> Допустимые объявления у единственного или конкурирующих изображений. */
    public static function adjacent_png_provider(): array {
        return [
            'canonical alone' => ['image/png', null],
            'normalised alone' => ["\tIMAGE/PNG", null],
            'two canonical' => ['image/png', 'image/png'],
            'normalised competitor' => ['image/png', "\tIMAGE/PNG"],
        ];
    }

    /** Связь alt определяется до выбора выдаваемых нод и одинакова для эквивалентных объявлений PNG. */
    #[DataProvider('adjacent_png_provider')]
    public function test_reader_image_alt_uses_import_mime(string $declared, ?string $competitor): void {
        [$lessonid, $cm] = $this->activity();
        $contextid = (int) context_module::instance($cm->id)->id;
        [$oldid, $oldpage] = $this->revision($lessonid, 1, revision_format::LEGACY);
        $this->place($lessonid, $oldid, $oldpage, 'picture', 'media', 0);
        [$contentid, $pageid] = $this->revision($lessonid, 2, revision_format::MULTIFILL);
        $picture = $this->place($lessonid, $contentid, $pageid, 'picture', 'media', 0);
        $file = $this->png($contextid, $picture, $declared);
        $alt = $this->place($lessonid, $contentid, $pageid, 'description', 'alt', 1);
        $this->datum($alt, 0, 'body', 'Описание');
        if ($competitor !== null) {
            $other = $this->place($lessonid, $contentid, $pageid, 'other-picture', 'media', 2);
            $this->png($contextid, $other, $competitor);
        }

        $pin = reader::read_display_publication($cm);
        $rows = reader::read_display_data($pin, [$picture], $contextid);
        $this->assertSame([$picture], array_keys($rows));
        $asset = $rows[$picture]['data'][0]['value'];
        $this->assertInstanceOf(\stored_file::class, $asset['file']);
        $this->assertSame((int) $file->get_id(), (int) $asset['file']->get_id());
        $this->assertSame('image/png', $asset['mimetype']);
        $this->assertInstanceOf(\moodle_url::class, $asset['url']);
        $placements = array_column($pin['placements'], null, 'placementid');
        $this->assertSame($competitor === null ? $placements[$alt]['nodeid'] : null, $placements[$picture]['altcandidate']);
        if ($competitor !== null) {
            $this->assertNull($placements[$other]['altcandidate']);
        }
    }

    /** SQL-трасса ограничена одним чтением; Moodle и внешний буфер восстанавливаются также после исключения. */
    private function traced_node_titles(array $pin, array $placementids): array {
        global $DB;
        $debug = $DB->get_debug();
        ob_start();
        try {
            $DB->set_debug(true);
            $titles = reader::read_display_node_titles($pin, $placementids);
            return [$titles, strtolower((string) ob_get_contents())];
        } finally {
            $DB->set_debug($debug);
            ob_end_clean();
        }
    }

    /** Данные двух страниц: физический порядок ID, порядок запроса и порядок автора различны. */
    private function title_choices(int $lessonid, int $id, int $page): array {
        global $DB;
        $scope = $this->place($lessonid, $id, $page, 'choices', 'variants', 0);
        $missing = $this->place($lessonid, $id, $page, 'missing', 'variant', 4, parent: $scope);
        $empty = $this->place($lessonid, $id, $page, 'empty', 'variant', 2, parent: $scope);
        $zero = $this->place($lessonid, $id, $page, 'zero', 'variant', 1, parent: $scope);
        $selected = $this->place($lessonid, $id, $page, 'selected', 'variant', 5, parent: $scope);
        $descendant = $this->place($lessonid, $id, $page, 'child', 'text', 3, parent: $empty);
        $otherpage = $this->page($id, 'another-page', 1);
        $otherscope = $this->place($lessonid, $id, $otherpage, 'other-choices', 'variants', 0);
        $neighbor = $this->place($lessonid, $id, $otherpage, 'not-requested', 'variant', 1, parent: $otherscope);
        $neighbortitle = $this->datum($neighbor, 0, 'title', null);
        $DB->set_field('smoothlingua_data', 'textvalue', '~smoothlingua:b64~!', ['id' => $neighbortitle]);
        $this->datum($descendant, 0, 'title', 'descendant');
        $this->datum($empty, 0, 'title', '');
        $this->datum($zero, 6, 'title', 'later');
        $this->datum($zero, 3, 'title', '0');
        $this->datum($zero, 2, 'body', 'body', hint: 'own hint');
        $asset = $this->asset($zero, 'unused.txt');
        $DB->set_field('smoothlingua_asset', 'sourcefilename', '~smoothlingua:b64~!', ['id' => $asset]);
        $collection = $this->datum($missing, 0, 'title', null, type: 'collection');
        $this->datum($missing, 1, 'title', 'nested', parent: $collection);
        $this->datum($missing, 2, null, 'without a role');
        $this->datum($missing, 3, 'hint', 'hint');
        $this->datum($selected, 0, 'title', "selected\0title");
        $this->datum($selected, 1, 'body', 'selected body', hint: 'selected hint');
        return [$missing, $selected, $scope, $zero, $descendant, $empty];
    }

    /** Только первое прямое поле text/title разрешённых вариантов, в исходном порядке самого дерева. */
    public function test_reader_node_titles_select_direct_fields_in_author_order(): void {
        global $DB;
        [$lessonid, $cm] = $this->activity();
        [$id, $page] = $this->revision($lessonid, 1, revision_format::MULTIFILL);
        [$missing, $selected, $scope, $zero, $descendant, $empty] = $this->title_choices($lessonid, $id, $page);
        $pin = reader::read_display_publication($cm);
        $queries = $DB->perf_get_queries();
        $this->assertSame([], reader::read_display_node_titles($pin, []));
        $this->assertSame($queries, $DB->perf_get_queries());
        [$titles, $trace] = $this->traced_node_titles($pin, [$missing, $selected, $scope, $zero, $descendant, $zero, $empty]);
        $this->assertSame([$zero => '0', $empty => '', $missing => null, $selected => "selected\0title"], $titles);
        $this->assertStringContainsString('smoothlingua_data', $trace);
        $this->assertStringContainsString('textvalue', $trace);
        $this->assertStringContainsString('datarole', $trace);
        $this->assertStringContainsString('datatype', $trace);
        $this->assertMatchesRegularExpression('/\bparentid\s+is\s+null\b/', $trace);
        $this->assertSame(1, preg_match('/\bselect\s+(.*?)\s+from\s+/s', $trace, $columns));
        $this->assertStringNotContainsString('*', $columns[1]);
        $this->assertDoesNotMatchRegularExpression('/\bhint\b/', $trace);
        $this->assertStringNotContainsString('smoothlingua_asset', $trace);
        $this->assertStringNotContainsString('smoothlingua_answerkey', $trace);
        $this->assertStringNotContainsString($DB->get_prefix() . 'files', $trace);
        $rows = reader::read_display_data($pin, [$selected], (int) context_module::instance($cm->id)->id);
        $this->assertSame(["selected\0title", 'selected body'], array_column($rows[$selected]['data'], 'value'));
        $this->assertSame('selected hint', $rows[$selected]['data'][1]['hint']);
    }

    /** @return array<string,array{string,string}> Неканонические пары типа и роли в сохранённых данных. */
    public static function padded_title_tokens_provider(): array {
        return [
            'trailing space in datatype' => ['text ', 'title'],
            'trailing space in datarole' => ['text', 'title '],
            'fullwidth t in datatype' => ["\u{FF54}ext", 'title'],
            'fullwidth t in datarole' => ['text', "\u{FF54}itle"],
        ];
    }

    /** Пробел в типе или роли ранней строки не мешает выбрать первый точный заголовок. */
    #[DataProvider('padded_title_tokens_provider')]
    public function test_reader_node_titles_require_exact_tokens(string $type, string $role): void {
        [$lessonid, $cm] = $this->activity();
        [$id, $page] = $this->revision($lessonid, 1, revision_format::MULTIFILL);
        $scope = $this->place($lessonid, $id, $page, 'choices', 'variants', 0);
        $branch = $this->place($lessonid, $id, $page, 'branch', 'variant', 1, parent: $scope);
        $this->datum($branch, 0, $role, 'decoy', type: $type);
        $this->datum($branch, 1, 'title', 'first exact title');
        $this->datum($branch, 2, 'title', 'later exact title');

        $pin = reader::read_display_publication($cm);
        $this->assertSame([$branch => 'first exact title'], reader::read_display_node_titles($pin, [$branch]));
    }

    /** NULL в первом title не допускает подстановки; испорченная кодировка самого первого title диагностируется. */
    public function test_reader_node_titles_only_decode_first_matching_value(): void {
        global $DB;
        [$lessonid, $cm] = $this->activity();
        [$id, $page] = $this->revision($lessonid, 1, revision_format::LEGACY);
        $scope = $this->place($lessonid, $id, $page, 'choices', 'variants', 0);
        $branch = $this->place($lessonid, $id, $page, 'branch', 'variant', 1, parent: $scope);
        $first = $this->datum($branch, 0, 'title', null);
        $duplicate = $this->datum($branch, 1, 'title', null);
        $DB->set_field('smoothlingua_data', 'textvalue', '~smoothlingua:b64~!', ['id' => $duplicate]);
        $pin = reader::read_display_publication($cm);
        $this->assertSame([$branch => null], reader::read_display_node_titles($pin, [$branch]));
        $DB->set_field('smoothlingua_data', 'textvalue', '~smoothlingua:b64~!', ['id' => $first]);
        try {
            reader::read_display_node_titles($pin, [$branch]);
            $this->fail('Повреждённая кодировка собственного заголовка осталась незамеченной.');
        } catch (moodle_exception $exception) {
            $this->assertSame('invalidcontentlink', $exception->errorcode);
            $this->assertSame('mod_smoothlingua', $exception->module);
        }
    }

    /** У старой привязки нет доступа к новым размещениям, включая тот же стабильный Node.id. */
    public function test_reader_node_titles_keep_revision_and_placement_binding(): void {
        global $DB;
        [$lessonid, $cm] = $this->activity();
        [$oldid, $oldpage] = $this->revision($lessonid, 1, revision_format::LEGACY);
        $oldscope = $this->place($lessonid, $oldid, $oldpage, 'choices', 'variants', 0);
        $old = $this->place($lessonid, $oldid, $oldpage, 'branch', 'variant', 1, parent: $oldscope);
        $this->datum($old, 0, 'title', 'old');
        $oldpin = reader::read_display_publication($cm);
        [$id, $page] = $this->revision($lessonid, 2, revision_format::MULTIFILL);
        $scope = $this->place($lessonid, $id, $page, 'choices', 'variants', 0);
        $new = $this->place($lessonid, $id, $page, 'branch', 'variant', 1, parent: $scope);
        $this->datum($new, 0, 'title', 'new');
        $pin = reader::read_display_publication($cm);
        $otherlesson = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $cm->course, 'sourceid' => 'Other', 'sourcekey' => identity::lesson_key('Other'),
        ]);
        [$otherid, $otherpage] = $this->revision($otherlesson, 1, revision_format::MULTIFILL);
        $otherscope = $this->place($otherlesson, $otherid, $otherpage, 'choices', 'variants', 0);
        $foreign = $this->place($otherlesson, $otherid, $otherpage, 'branch', 'variant', 1, parent: $otherscope);
        $this->datum($foreign, 0, 'title', 'foreign');
        $this->assertSame([$old => 'old'], reader::read_display_node_titles($oldpin, [$new, $old]));
        $this->assertSame([$new => 'new'], reader::read_display_node_titles($pin, [$old, $foreign, $new]));
        $DB->set_field('smoothlingua_nodecontent', 'parentid', null, ['id' => $old]);
        $this->assertSame([$old => null], reader::read_display_node_titles($oldpin, [$old]));
        $DB->set_field('smoothlingua_content', 'version', 0, ['id' => $id]);
        $this->assertSame([$new => null], reader::read_display_node_titles($pin, [$new]));
    }

    /** Смена указателя не подменяет данные уже прочитанного дерева. */
    public function test_reader_topology_and_pinned_lookups(): void {
        [$lessonid, $cm] = $this->activity();
        [$oldid, $oldpage] = $this->revision($lessonid, 1, revision_format::LEGACY);
        $this->page($oldid, '', 1);
        $parent = $this->place($lessonid, $oldid, $oldpage, 'task', 'task', 0);
        $sourceid = "N\0+Й";
        $child = $this->place($lessonid, $oldid, $oldpage, $sourceid, 'multifill', 1, parent: $parent);
        $this->datum($child, 0, 'body', 'old _____{PRIVATE}');
        $media = $this->place($lessonid, $oldid, $oldpage, 'attachment', 'media', 2);
        $oldasset = $this->asset($media, 'old.txt');

        $pin = reader::read_display_publication($cm);
        $this->assertSame(revision_format::LEGACY, $pin['format']);
        $this->assertSame([self::PAGE, ''], array_column($pin['pages'], 'sourceid'));
        $this->assertSame(['task', $sourceid, 'attachment'], array_column($pin['placements'], 'sourceid'));
        $placements = array_column($pin['placements'], null, 'placementid');
        $this->assertSame($parent, $placements[$child]['parentplacementid']);
        $this->assertSame($oldpage, $placements[$child]['pageid']);
        $this->assertSame(reader::resolve_node_id((int) $cm->id, $sourceid), $placements[$child]['nodeid']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($pin, JSON_THROW_ON_ERROR));
        $this->assertTrue(reader::is_display_publication_current($cm, $oldid));

        [$newid, $newpage] = $this->revision($lessonid, 2, revision_format::MULTIFILL);
        $newchild = $this->place($lessonid, $newid, $newpage, $sourceid, 'multifill', 0, false);
        $this->datum($newchild, 0, 'body', 'new _____');
        $newmedia = $this->place($lessonid, $newid, $newpage, 'attachment', 'media', 1);
        $newasset = $this->asset($newmedia, 'new.txt');
        $next = reader::read_display_publication($cm);
        $this->assertSame(revision_format::MULTIFILL, $next['format']);
        $this->assertFalse(reader::is_display_publication_current($cm, $oldid));
        $this->assertTrue(reader::is_display_publication_current($cm, $newid));
        $contextid = (int) context_module::instance($cm->id)->id;
        $old = reader::read_display_data($pin, [$child], $contextid);
        $this->assertSame([$child], array_keys($old));
        $this->assertSame('old _____', $old[$child]['data'][0]['value']);
        $new = reader::read_display_data($next, [$newchild], $contextid);
        $this->assertSame([$newchild], array_keys($new));
        $this->assertSame('new _____', $new[$newchild]['data'][0]['value']);
        $this->assertSame('old.txt', reader::read_display_asset($pin, $oldasset)['sourcefilename']);
        $this->assertSame('new.txt', reader::read_display_asset($next, $newasset)['sourcefilename']);
        $this->assertNull(reader::read_display_asset($pin, $newasset));
        $this->assertNull(reader::read_display_asset($next, $oldasset));
    }

    /** Старая точка возвращает сохранённые байты, новая — безопасный материал того же Node.id. */
    public function test_reader_legacy_compatibility_and_local_corruption(): void {
        global $DB;
        [$lessonid, $cm] = $this->activity();
        [$contentid, $pageid] = $this->revision($lessonid, 1, revision_format::LEGACY);
        $good = $this->place($lessonid, $contentid, $pageid, 'good', 'multifill', 0, true);
        $bad = $this->place($lessonid, $contentid, $pageid, 'bad', 'multifill', 1, false);
        $stored = 'Я \___ _____{PRIVATE}';
        $datum = $this->datum($good, 0, 'body', $stored);
        $DB->insert_record('smoothlingua_answerkey', ['dataid' => $datum, 'sortindex' => 0, 'answertext' => 'OLD-KEY']);
        $this->datum($bad, 0, 'body', 'visible first');
        $this->datum($bad, 1, 'body', "visible\n\t@Answer PRIVATE");
        $passive = $this->place($lessonid, $contentid, $pageid, 'text', 'text', 2);
        $collection = $this->datum($passive, 0, 'body', null, 'collection', hint: 'context');
        $this->datum($passive, 2, null, 'last', parent: $collection);
        $this->datum($passive, 1, null, "one\0", parent: $collection, hint: 'first hint');

        $pin = reader::read_display_publication($cm);
        $rows = reader::read_display_data($pin, [$good, $bad, $passive], (int) context_module::instance($cm->id)->id);
        $this->assert_projection([
            'data' => [self::part(0, 'Я ___ _____')], 'gaps' => [self::gap(0, 1, 7)], 'widgeterror' => false,
        ], $rows[$good]);
        $this->assert_projection(['data' => [], 'gaps' => [], 'widgeterror' => true], $rows[$bad]);
        $this->assertSame('context', $rows[$passive]['data'][0]['hint']);
        $children = $rows[$passive]['data'][0]['value'];
        $this->assertSame([null, null], array_column($children, 'datarole'));
        $this->assertSame(["one\0", 'last'], array_column($children, 'value'));
        $this->assertSame('first hint', $children[0]['hint']);
        $lesson = reader::read_lesson((int) $cm->id);
        $this->assertSame(hash('sha256', self::PAGE), $lesson['pages'][0]['locator']);
        $original = reader::read_page((int) $cm->id, self::PAGE)['nodes'][0];
        $this->assertArrayNotHasKey('gaps', $original);
        $this->assertSame($stored, $original['data'][0]['value']);
        $this->assertSame($original['nodeid'], reader::resolve_node_id((int) $cm->id, 'good'));
        $this->assertNull(reader::read_latest_response((int) $cm->id, $original['nodeid']));
        $this->assertSame(['OLD-KEY'], reader::read_answer_keys((int) $cm->id, $original['nodeid'])[0]['answers']);
    }

    /** Утрата соседней записи поля закрывает только повреждённую ноду. */
    public function test_reader_prepared_gap_loss_and_old_coordinates(): void {
        [$lessonid, $cm] = $this->activity();
        [$contentid, $pageid] = $this->revision($lessonid, 1, revision_format::MULTIFILL);
        $good = $this->place($lessonid, $contentid, $pageid, 'both', 'multifill', 0, true);
        $bad = $this->place($lessonid, $contentid, $pageid, 'lost', 'multifill', 1, true);
        foreach ([$good, $bad] as $placement) {
            $this->datum($placement, 2, 'body', '__________');
        }
        $second = $this->datum($good, self::GAP_BASE + 5, 'gap', '_____');
        $first = $this->datum($good, self::GAP_BASE, 'gap', '_____');
        $this->datum($bad, self::GAP_BASE, 'gap', '_____');

        $pin = reader::read_display_publication($cm);
        $rows = reader::read_display_data($pin, [$bad, $good], (int) context_module::instance($cm->id)->id);
        $this->assert_projection([
            'data' => [self::part(2, '__________')], 'gaps' => [self::gap(2, 1, 0), self::gap(2, 2, 5)], 'widgeterror' => false,
        ], $rows[$good]);
        $this->assert_projection(['data' => [], 'gaps' => [], 'widgeterror' => true], $rows[$bad]);
        $legacy = reader::read_page((int) $cm->id, self::PAGE)['nodes'][0]['gaps'];
        $this->assert_projection([
            ['dataid' => $first, 'inputindex' => 1, 'byteoffset' => 0],
            ['dataid' => $second, 'inputindex' => 2, 'byteoffset' => 5],
        ], $legacy);
    }

    /** Ошибка связей или несовпадение точного хеша исключают выдачу повреждённого дерева. */
    #[DataProvider('invalid_topology_provider')]
    public function test_reader_rejects_invalid_topology(string $damage): void {
        global $DB;
        [$lessonid, $cm] = $this->activity();
        [$contentid, $pageid] = $this->revision($lessonid, 1, revision_format::LEGACY);
        $parent = $this->place($lessonid, $contentid, $pageid, 'parent', 'task', 0);
        $child = $this->place($lessonid, $contentid, $pageid, 'child', 'text', 1, parent: $parent);
        switch ($damage) {
            case 'cycle':
                $DB->set_field('smoothlingua_nodecontent', 'parentid', $child, ['id' => $parent]);
                break;
            case 'other page':
                $other = $this->page($contentid, 'other', 1);
                $DB->set_field('smoothlingua_nodecontent', 'pageid', $other, ['id' => $child]);
                break;
            case 'page hash':
                $DB->set_field('smoothlingua_page', 'sourcekey', hash('sha256', 'other'), ['id' => $pageid]);
                break;
            case 'node hash':
                $nodeid = $DB->get_field('smoothlingua_nodecontent', 'nodeid', ['id' => $child], MUST_EXIST);
                $DB->set_field('smoothlingua_node', 'sourcekey', hash('sha256', 'other'), ['id' => $nodeid]);
                break;
        }
        try {
            $publication = reader::read_display_publication($cm);
        } catch (moodle_exception $exception) {
            $this->assertSame('mod_smoothlingua', $exception->module);
            return;
        }
        $this->assertNull($publication);
    }

    /** @return array<string,list<string>> Нарушения опубликованной топологии. */
    public static function invalid_topology_provider(): array {
        return [
            'cycle' => ['cycle'], 'other page' => ['other page'], 'page hash' => ['page hash'], 'node hash' => ['node hash'],
        ];
    }

    /** Отсутствие действующего опубликованного выпуска исключает новое чтение даже по известному CM. */
    public function test_reader_current_publication_fence(): void {
        global $DB;
        [$lessonid, $cm] = $this->activity();
        $this->assertNull(reader::read_display_publication($cm));
        [$id] = $this->revision($lessonid, 1, revision_format::MULTIFILL);
        $this->assertTrue(reader::is_display_publication_current($cm, $id));
        $DB->set_field('smoothlingua_content', 'version', 0, ['id' => $id]);
        $this->assertFalse(reader::is_display_publication_current($cm, $id));
        $this->assertNull(reader::read_display_publication($cm));
        $DB->set_field('smoothlingua_content', 'version', 1, ['id' => $id]);
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $cm->id]);
        $this->assertFalse(reader::is_display_publication_current($cm, $id));
        $this->assertNull(reader::read_display_publication($cm));
    }
}
