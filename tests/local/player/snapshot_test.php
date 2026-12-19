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
use context_course;
use context_module;
use core\exception\moodle_exception;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\speaking\conversation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

require_once(__DIR__ . '/../../fixture_data.php');
require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Проверяет общую область чтения страницы, авторской карточки и размещения файла.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(snapshot::class)]
final class snapshot_test extends \advanced_testcase {
    use assignment_fixture;

    /** @var stdClass Автор личной работы. */
    private stdClass $student;

    /** Создаёт связь CM → экземпляр → урок, как у восстановленного опубликованного урока без плана импорта. */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
        $this->courseid = (int) $this->getDataGenerator()->create_course()->id;
        $this->student = $this->enrolled('student');
        $this->lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $this->courseid, 'sourceid' => 'Lesson', 'sourcekey' => identity::lesson_key('Lesson'),
        ]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $this->courseid, 'lessonid' => $this->lessonid, 'name' => 'Activity',
            'intro' => '', 'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $this->cmid = (int) add_course_module((object) [
            'course' => $this->courseid, 'instance' => $instanceid, 'groupmode' => VISIBLEGROUPS,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($this->courseid, $this->cmid, 0);
        $this->contentid = $this->revision(1);
        $this->publish($this->contentid);
        $this->setUser($this->student);
    }

    /** Зачисляет отдельного участника с указанной штатной ролью. */
    private function enrolled(string $role): stdClass {
        $generator = $this->getDataGenerator();
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $this->courseid, $role);
        return $user;
    }

    /** Создаёт дерево без переключения указателя публикации. */
    private function revision(int $version): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $this->lessonid, 'version' => $version, 'formatversion' => '1.0',
            'renderformat' => 'multifill', 'title' => 'Revision ' . $version, 'subtitle' => 'Subtitle',
            'linecount' => 10, 'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ]);
    }

    /** Меняет действующую публикацию, оставляя прежние строки доступными в БД. */
    private function publish(int $contentid): void {
        global $DB;
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $this->lessonid]);
    }

    /** Сохраняет точный исходный идентификатор страницы независимо от физического порядка строк. */
    private function page(string $sourceid, int $index): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_page', [
            'contentid' => $this->contentid, 'sourceid' => text_storage::encode($sourceid),
            'sourcekey' => hash('sha256', $sourceid), 'sortindex' => $index, 'title' => 'Page ' . $index,
        ]);
    }

    /** Размещает постоянную ноду на странице в том же порядке и с тем же родителем, что и при импорте. */
    private function node(
        int $pageid,
        string $sourceid,
        string $type,
        int $index,
        ?stdClass $parent = null,
        array $flags = [],
    ): stdClass {
        global $DB;
        $key = ['lessonid' => $this->lessonid, 'sourcekey' => hash('sha256', $sourceid)];
        $nodeid = $DB->get_field('smoothlingua_node', 'id', $key);
        if ($nodeid === false) {
            $nodeid = $DB->insert_record('smoothlingua_node', $key + ['sourceid' => text_storage::encode($sourceid)]);
        }
        $placementid = $DB->insert_record('smoothlingua_nodecontent', [
            'nodeid' => $nodeid, 'contentid' => $this->contentid, 'pageid' => $pageid, 'parentid' => $parent?->placementid,
            'nodetype' => $type, 'sortindex' => $index,
        ] + $flags);
        return (object) ['id' => (int) $nodeid, 'placementid' => (int) $placementid, 'sourceid' => $sourceid];
    }

    /** Записывает видимую текстовую часть либо заголовок варианта. */
    private function node_text(stdClass $node, string $value, string $role = 'body'): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $node->placementid, 'sortindex' => 0, 'datatype' => 'text',
            'datarole' => $role, 'textvalue' => text_storage::encode($value), 'hint' => '',
        ]);
    }

    /** Сохраняет одинаковые байты за отдельными assetid внутри собственных вложенных коллекций. */
    private function attachment(stdClass $node): int {
        global $DB;
        $fields = ['nodecontentid' => $node->placementid, 'hint' => ''];
        $collectionid = $DB->insert_record('smoothlingua_data', $fields + [
            'sortindex' => 1, 'datatype' => 'collection', 'datarole' => 'body',
        ]);
        $dataid = $DB->insert_record('smoothlingua_data', $fields + [
            'parentid' => $collectionid, 'sortindex' => 2, 'datatype' => 'media',
        ]);
        return $this->store_asset($dataid, 'A lesson file.txt', 'asset.txt', 'text/plain', fixture_data::bytes('assets/snapshot-attachment.txt'));
    }

    /** Публикует однозначный основной PNG непосредственно в media/body. */
    private function image(stdClass $node): void {
        global $DB;
        $dataid = (int) $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $node->placementid, 'sortindex' => 0, 'datatype' => 'media', 'datarole' => 'body', 'hint' => '',
        ]);
        $this->store_asset($dataid, 'Picture.png', 'asset.png', 'image/png', fixture_data::bytes('assets/snapshot.png'));
    }

    /** Связывает метаданные конкретного размещения с настоящим файлом Moodle. */
    private function store_asset(int $dataid, string $original, string $filename, string $mime, string $bytes): int {
        global $DB;
        $assetid = (int) $DB->insert_record('smoothlingua_asset', [
            'dataid' => $dataid, 'sourcefilename' => $original, 'filename' => $filename,
            'mimetype' => $mime, 'filesize' => strlen($bytes), 'contenthash' => sha1($bytes),
        ]);
        get_file_storage()->create_file_from_string([
            'contextid' => context_module::instance($this->cmid)->id, 'component' => 'mod_smoothlingua',
            'filearea' => 'lessonasset', 'itemid' => $assetid, 'filepath' => '/', 'filename' => $filename,
            'mimetype' => $mime,
        ], $bytes);
        return $assetid;
    }

    /** Открывает снимок с действующими пользователем Moodle и модульным контекстом. */
    private function read(): snapshot {
        global $USER;
        [, $cm] = get_course_and_cm_from_cmid($this->cmid, 'smoothlingua');
        return snapshot::read($cm, context_module::instance($this->cmid), (int) $USER->id);
    }

    /** Возвращает стабильные идентификаторы только выданного дерева. */
    private function sources(array $nodes): array {
        $sources = [];
        foreach ($nodes as $node) {
            $sources[] = $node['sourceid'];
            array_push($sources, ...$this->sources($node['nodes']));
        }
        return $sources;
    }

    /** Проверяет конкретный публичный исход запроса. */
    private function assert_read_error(string $code, callable $read): void {
        try {
            $read();
            $this->fail('A protected read unexpectedly succeeded.');
        } catch (moodle_exception $exception) {
            $this->assertSame($code, $exception->errorcode);
        }
    }

    /** Нативная установка определяет тип, контекст и действующие исходные полномочия каждой роли. */
    public function test_installed_preview_capability(): void {
        $capability = 'mod/smoothlingua:viewallvariants';
        $info = get_capability_info($capability);
        $this->assertNotNull($info);
        $this->assertSame('read', $info->captype);
        $this->assertSame(CONTEXT_MODULE, (int) $info->contextlevel);
        $context = context_module::instance($this->cmid);
        foreach (['student' => false, 'teacher' => true, 'editingteacher' => true, 'manager' => true] as $role => $allowed) {
            $user = $role === 'student' ? $this->student : $this->enrolled($role);
            $this->setUser($user);
            $this->assertSame($allowed, has_capability($capability, $context), $role);
            $this->assertTrue(has_capability('mod/smoothlingua:view', $context), $role);
        }
        $this->setGuestUser();
        $this->assertFalse(has_capability($capability, $context));
    }

    /** Пустая страница и разные байтовые идентичности разрешаются независимо от селектора и порядка вставки. */
    public function test_exact_selectors_and_navigation(): void {
        $exact = " É+%2B\0\u{FFFE}\u{FFFF} ";
        $literalhash = hash('sha256', $exact);
        $this->page('', 2);
        $this->page($literalhash, 1);
        $pageid = $this->page($exact, 0);
        $cardid = " e\u{0301}+%2B\0 ";
        $other = $this->node($pageid, hash('sha256', $cardid), 'note', 1);
        $card = $this->node($pageid, $cardid, 'text', 0);
        $this->node_text($card, 'First');
        $this->node_text($other, 'Second');
        $read = $this->read();
        $this->assertSame($this->lessonid, $read->lesson()['lessonid']);
        $this->assertSame($this->contentid, $read->lesson()['contentid']);
        $this->assertSame('Activity', $read->lesson()['instancename']);
        $pages = $read->pages();
        $this->assertSame([$exact, $literalhash, ''], array_column($pages, 'sourceid'));
        $this->assertSame([false, false, false], array_column($pages, 'required'));
        $this->assertSame([false, false, false], array_column($pages, 'completed'));
        $this->assertSame($exact, $read->page()['sourceid']);
        foreach ($pages as $page) {
            $this->assertSame(hash('sha256', $page['sourceid']), $page['locator']);
            $this->assertSame($page['sourceid'], $read->page($page['sourceid'])['sourceid']);
            $this->assertSame($page['sourceid'], $read->page(locator: $page['locator'])['sourceid']);
        }
        $this->assertSame([], $read->page('')['nodes']);
        $this->assertSame($card->id, $read->card($cardid)['node']['nodeid']);
        $this->assertSame($other->id, $read->card(hash('sha256', $cardid))['node']['nodeid']);
        $this->assertSame($card->id, $read->card(locator: hash('sha256', $cardid))['node']['nodeid']);
        $this->assertNull($read->card(trim($cardid)));
        $this->assert_read_error('lessonpagenotfound', fn() => $read->page(trim($exact)));
        $read->assert_current();
    }

    /** Чтение опубликованного пустого урока имеет отдельный результат для неявного входа. */
    public function test_published_lesson_without_pages(): void {
        $read = $this->read();
        $this->assertSame([], $read->pages());
        $this->assertNull($read->page());
        $this->assert_read_error('lessonpagenotfound', fn() => $read->page(''));
        $read->assert_current();
    }

    /** Страницы с одним и тремя владельцами дают вес 1/4, а теоретическая страница остаётся в меню. */
    public function test_statistics_weight_work_and_ignore_theory_steps_and_unsubmitted_rows(): void {
        $first = $this->page('one', 0);
        $task = $this->node($first, 'stepped', 'task', 0, flags: ['stepped' => 1]);
        $step = $this->node($first, 'step-one', 'step', 1, $task);
        $this->node($first, 'field-one', 'question', 2, $step);
        $this->node($first, 'field-two', 'multifill', 3, $step);
        $step = $this->node($first, 'step-two', 'step', 4, $task);
        $this->node($first, 'field-three', 'question', 5, $step);
        $key = $this->node($first, 'private', 'answerKey', 6, $task);
        $this->node($first, 'private-task', 'task', 7, $key);

        $second = $this->page('three', 1);
        $widget = $this->node($second, 'ordering', 'ordering', 0);
        $this->node($second, 'ordinary', 'task', 1);
        $this->node($second, 'standalone', 'question', 2);
        $theory = $this->page('theory', 2);
        $this->node($theory, 'explanation', 'note', 0);
        $other = $this->enrolled('student');
        $this->attempt($widget, $other, 1, 50, true);
        $this->attempt($task, $this->student, 1, null, true);
        $this->attempt($task, $this->student, 2, 0, true);
        $this->assert_statistics([4, 0, 2, 0], [null, null, null]);

        $this->attempt($task, $this->student, 3, 100, true);
        $this->assert_statistics([4, 1, 2, 1], [100, 100, null]);

        $this->attempt($widget, $this->student, 1, 200, false);
        $this->assert_statistics([4, 1, 2, 1], [100, 200, null]);
        $pages = $this->read()->pages();
        self::assertCount(3, $pages);
        $required = array_filter($pages, static fn(array $page): bool => $page['required']);
        self::assertSame([true, false], array_column($required, 'completed'));
    }

    /** Обычные сдачи для многих ключей выбираются пакетно в пределах одной публикации. */
    public function test_statistics_batch_ordinary_work_across_pages(): void {
        global $DB;
        $firstpage = $this->page('first', 0);
        $this->node($firstpage, 'first-owner', 'task', 0);
        $this->read()->statistics();
        $before = $DB->perf_get_reads();
        $one = $this->read()->statistics();
        $singlecost = $DB->perf_get_reads() - $before;
        self::assertSame(1, $one['requiredwork']);

        for ($index = 1; $index <= 24; $index++) {
            $page = $this->page('more-' . $index, $index);
            $owner = $this->node($page, 'owner-' . $index, 'task', 0);
            $this->attempt($owner, $this->student, 1, 100 + $index, true);
        }
        $before = $DB->perf_get_reads();
        $many = $this->read()->statistics();
        $batchcost = $DB->perf_get_reads() - $before;
        self::assertSame([25, 24, 25, 24], [
            $many['requiredwork'], $many['completedwork'], $many['requiredpages'], $many['completedpages'],
        ]);
        self::assertSame([101, 124, null], [$many['firstsubmitted'], $many['lastsubmitted'], $many['finishedsubmitted']]);
        self::assertLessThanOrEqual($singlecost + 4, $batchcost);
    }

    /** Перепубликация сохраняет факт стабильного владельца и исключает снятое упражнение. */
    public function test_statistics_follow_published_paths_without_copying_old_obligations(): void {
        $page = $this->page('one', 0);
        $removed = $this->node($page, 'removed', 'task', 0);
        $retained = $this->node($page, 'retained', 'task', 1);
        $this->attempt($removed, $this->student, 1, 100, true);
        $this->attempt($retained, $this->student, 1, 200, true);
        $this->attempt($removed, $this->student, 2, 300, false);
        $this->assert_statistics([2, 1, 1, 0], [100, 300, null]);

        $this->contentid = $this->revision(2);
        $page = $this->page('one', 0);
        $retainedagain = $this->node($page, 'retained', 'task', 0);
        self::assertSame($retained->id, $retainedagain->id);
        $this->publish($this->contentid);
        $this->assert_statistics([1, 1, 1, 1], [200, 200, 200]);
    }

    /** Новый успешный повтор сохраняет начало 100%, а действительная потеря готовности сбрасывает его. */
    public function test_statistics_finish_tracks_continuous_completion_in_submission_order(): void {
        $owner = $this->node($this->page('one', 0), 'owner', 'task', 0);
        $this->attempt($owner, $this->student, 1, 100, false);
        $this->assert_statistics([1, 0, 1, 0], [100, 100, null]);
        $this->attempt($owner, $this->student, 2, 110, true);
        $this->assert_statistics([1, 1, 1, 1], [100, 110, 110]);
        $this->attempt($owner, $this->student, 3, 120, true);
        $this->assert_statistics([1, 1, 1, 1], [100, 120, 110]);

        $this->attempt($owner, $this->student, 4, 120, false);
        $this->assert_statistics([1, 0, 1, 0], [100, 120, null]);
        $this->attempt($owner, $this->student, 5, null, true);
        $this->assert_statistics([1, 0, 1, 0], [100, 120, null]);
        $this->attempt($owner, $this->student, 6, 130, true);
        $this->assert_statistics([1, 1, 1, 1], [100, 130, 130]);
    }

    /** Общая работа учитывается один раз, а готовность двух ветвей образует непрерывный интервал OR. */
    public function test_statistics_choose_whole_free_path_and_preserve_overlapping_readiness(): void {
        $page = $this->page('exercise', 0);
        $common = $this->node($page, 'common-task', 'task', 0);
        $variants = $this->node($page, 'options', 'variants', 1);
        $this->node($page, 'empty', 'variant', 2, $variants);
        $left = $this->node($page, 'left', 'variant', 3, $variants);
        $leftfirst = $this->node($page, 'a1', 'task', 4, $left);
        $leftsecond = $this->node($page, 'a2', 'task', 5, $left);
        $right = $this->node($page, 'right', 'variant', 6, $variants);
        $rightfirst = $this->node($page, 'b1', 'task', 7, $right);
        $rightsecond = $this->node($page, 'b2', 'task', 8, $right);
        $rightthird = $this->node($page, 'b3', 'task', 9, $right);

        $this->attempt($common, $this->student, 1, 100, true);
        $this->assert_statistics([3, 1, 1, 0], [100, 100, null]);
        $this->attempt($leftfirst, $this->student, 1, 110, true);
        $this->attempt($rightfirst, $this->student, 1, 110, true);
        $this->assert_statistics([4, 2, 1, 0], [100, 110, null]);
        $this->attempt($leftsecond, $this->student, 1, 120, true);
        $this->assert_statistics([3, 3, 1, 1], [100, 120, 120]);

        $this->attempt($rightsecond, $this->student, 1, 130, true);
        $this->attempt($rightthird, $this->student, 1, 140, true);
        $this->assert_statistics([3, 3, 1, 1], [100, 140, 120]);
        $this->attempt($leftfirst, $this->student, 2, 150, false);
        $this->assert_statistics([4, 4, 1, 1], [100, 150, 120]);
        $this->attempt($rightfirst, $this->student, 2, 160, false);
        $this->assert_statistics([4, 3, 1, 0], [100, 160, null]);
    }

    /** Сопоставляет числители, знаменатели и календарные факты одного свежего снимка. */
    private function assert_statistics(array $counts, array $dates): void {
        global $DB;
        $snapshot = $this->read();
        $stats = $snapshot->statistics();
        self::assertTrue($stats['known']);
        self::assertSame($counts, [
            $stats['requiredwork'], $stats['completedwork'], $stats['requiredpages'], $stats['completedpages'],
        ]);
        self::assertSame($dates, [$stats['firstsubmitted'], $stats['lastsubmitted'], $stats['finishedsubmitted']]);

        $reads = $DB->perf_get_reads();
        self::assertSame($stats, $snapshot->statistics());
        self::assertSame($reads, $DB->perf_get_reads());
    }

    /** Штатное ожидание закрывает материал совместной цели и сохраняет соседние свободные ветви. */
    public function test_free_branches_and_fresh_direct_reads_after_mode_change(): void {
        $source = fixture_data::cases('phpunit/player/snapshot-texts.json', [
            'common', 'second-title', 'first-title', 'variant-contents', 'nested-contents',
        ]);
        $mixed = $this->page('mixed', 1);
        $public = $this->node($mixed, 'public', 'text', 0);
        $this->node_text($public, $source['common']);
        $publicfile = $this->attachment($public);
        $only = $this->page('branches', 0);
        $block = $this->node($only, 'block', 'variants', 0);
        $second = $this->node($only, 'second', 'variant', 4, $block);
        $this->node_text($second, $source['second-title'], 'title');
        $this->node($only, 'second-task', 'task', 5, $second);
        $first = $this->node($only, 'first', 'variant', 1, $block);
        $this->node_text($first, $source['first-title'], 'title');
        $exercise = $this->node($only, 'first-task', 'task', 2, $first);
        $deep = $this->node($only, 'deep', 'example', 3, $exercise);
        $this->node_text($deep, $source['variant-contents']);
        $privatefile = $this->attachment($deep);
        $outer = $this->node($mixed, 'outer', 'variants', 1);
        $branch = $this->node($mixed, 'outer-option', 'variant', 2, $outer);
        $nested = $this->node($mixed, 'inner', 'variants', 3, $branch);
        $innerbranch = $this->node($mixed, 'inner-option', 'variant', 4, $nested);
        $innercard = $this->node($mixed, 'inner-text', 'text', 5, $innerbranch);
        $this->node_text($innercard, $source['nested-contents']);
        $secondblock = $this->node($mixed, 'managed', 'variants', 6);
        $privatebranch = $this->node($mixed, 'private-branch', 'variant', 7, $secondblock);
        $privatecard = $this->node($mixed, 'private-card', 'text', 8, $privatebranch);
        $this->node_text($privatecard, $source['variant-contents']);
        $this->node($mixed, 'unused-branch', 'variant', 9, $secondblock);
        $this->page('empty', 2);
        $this->attempt($exercise, $this->student, 1, 100, true);

        $read = $this->read();
        $page = $read->page();
        $this->assertSame('branches', $page['sourceid']);
        $this->assertTrue($page['required']);
        $this->assertTrue($page['completed']);
        $this->assertSame([true, false, false], array_column($read->pages(), 'completed'));
        $this->assertSame([], $page['selectedchoices']);
        $this->assertSame([], $page['viewkeys']);
        $choices = $page['nodes'][0];
        $this->assertSame('free', $choices['variantmode']);
        $this->assertSame('free', $choices['assignmentstate']);
        $this->assertNull($choices['selectedbranch']);
        $this->assertSame([$first->id, $second->id], array_column($choices['choices'], 'nodeid'));
        $this->assertSame(['First choice', 'Second choice'], array_column($choices['choices'], 'title'));
        $this->assertSame(['first', 'second'], array_column($choices['nodes'], 'sourceid'));
        $deepcard = $this->read()->card('deep')['node'];
        $this->assertSame($deep->id, $deepcard['nodeid']);
        $media = $deepcard['data'][1]['value'][0]['value'];
        $this->assertSame($privatefile, $media['assetid']);
        $this->assertInstanceOf(\stored_file::class, $media['file']);
        $this->assertInstanceOf(\moodle_url::class, $media['url']);
        $this->assertInstanceOf(\moodle_url::class, $media['downloadurl']);
        $this->assertSame($deep->placementid, $this->read()->asset($privatefile)['placementid']);
        $this->assertSame($innercard->id, $this->read()->card('inner-text')['node']['nodeid']);
        $this->assertSame($privatecard->id, $this->read()->card('private-card')['node']['nodeid']);
        $this->assertNull($this->read()->card('first-task'));
        $this->assert_read_error('lessonvariantunavailable', fn() => $read->page('branches', choices: [$block->id => $first->id]));
        $read->assert_current();

        $this->set_variant_mode($block->id, 'pair');
        $this->set_variant_mode($secondblock->id, 'pair');
        $closed = $this->read();
        $this->assertSame(['mixed', 'empty'], array_column($closed->pages(), 'sourceid'));
        $this->assertSame('mixed', $closed->page()['sourceid']);
        $mixedsources = $this->sources($closed->page()['nodes']);
        $this->assertContains('public', $mixedsources);
        $this->assertContains('outer-option', $mixedsources);
        $this->assertContains('inner-text', $mixedsources);
        $this->assertNotContains('private-branch', $mixedsources);
        $this->assertNotContains('private-card', $mixedsources);
        $this->assertSame([], $closed->page()['viewkeys']);
        $this->assert_read_error('lessonpagenotfound', fn() => $closed->page('branches'));
        $this->assert_read_error('lessonpagenotfound', fn() => $closed->page(locator: hash('sha256', 'branches')));
        $this->assertNull($this->read()->card(locator: hash('sha256', 'deep')));
        $this->assertNull($this->read()->card('private-card'));
        $this->assertNull($this->read()->asset($privatefile));
        $this->assertSame($publicfile, $this->read()->asset($publicfile)['assetid']);
        $closed->assert_current();

        $this->set_variant_mode($block->id, 'individual');
        $this->assertSame($deep->id, $this->read()->card('deep')['node']['nodeid']);
        $this->assertSame($privatefile, $this->read()->asset($privatefile)['assetid']);
    }

    /** Preview открывает материал преподавателю, а role switch немедленно убирает это право. */
    public function test_preview_and_role_switch_keep_personal_work_separate(): void {
        global $DB;
        $teacher = $this->enrolled('editingteacher');
        $pageid = $this->page('p', 0);
        $this->node($pageid, 'public', 'text', 0);
        $block = $this->node($pageid, 'block', 'variants', 1);
        $branch = $this->node($pageid, 'branch', 'variant', 2, $block);
        $owner = $this->node($pageid, 'owner', 'task', 3, $branch);
        $card = $this->node($pageid, 'card', 'note', 4, $owner);
        $file = $this->attachment($card);
        $this->node($pageid, 'answers', 'answerKey', 5, $owner);
        $this->node($pageid, 'other-branch', 'variant', 6, $block);
        $this->attempt($owner, $this->student, 1, 100, true);
        $this->set_variant_mode($block->id, 'pair');

        $this->setUser($teacher);
        $this->assertSame($card->id, $this->read()->card('card')['node']['nodeid']);
        $this->assertSame($file, $this->read()->asset($file)['assetid']);
        $this->assertNull($this->read()->card('answers'));
        $this->assert_empty_statistics();
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $coursecontext = context_course::instance($this->courseid);
        role_switch($studentrole, $coursecontext);
        try {
            $this->assertTrue(is_role_switched($this->courseid));
            $this->assertFalse(has_capability('mod/smoothlingua:viewallvariants', context_module::instance($this->cmid)));
            $this->assertNull($this->read()->card('card'));
            $this->assertNull($this->read()->asset($file));
            $this->assert_empty_statistics();
            $this->assertNotContains('card', $this->sources($this->read()->page('p')['nodes']));
        } finally {
            role_switch(0, $coursecontext);
        }
        $this->assertSame($file, $this->read()->asset($file)['assetid']);
        $this->assertNull($this->read()->card('answers'));
    }

    /** Сохраняет ожидающий состав или свободный режим и возвращает учащегося. */
    private function set_variant_mode(int $nodeid, string $mode): void {
        $this->teacherid ??= (int) $this->enrolled('editingteacher')->id;
        $this->setUser($this->teacherid);
        $command = $this->assignment_command(
            $nodeid, $mode, operation: $mode === 'individual' ? 'individual' : 'replace', waitconfirmed: $mode === 'pair',
        );
        $result = $this->apply_assignment($command);
        self::assertSame('saved', $result['status']);
        $this->setUser($this->student);
    }

    /** Контекст другого CM и идентификатор другого действительного участника не расширяют область снимка. */
    #[DataProvider('invalid_bindings')]
    public function test_actor_and_module_binding(string $binding): void {
        global $DB;
        $other = $this->enrolled('student');
        $pageid = $this->page('owned', 0);
        $this->node($pageid, 'owned-card', 'text', 0);
        $this->setAdminUser();
        $resource = $this->getDataGenerator()->create_module('page', ['course' => $this->courseid]);
        $this->setUser($this->student);
        [, $cm] = get_course_and_cm_from_cmid($this->cmid, 'smoothlingua');
        $context = context_module::instance($binding === 'context' ? $resource->cmid : $this->cmid);
        $userid = (int) ($binding === 'actor' ? $other->id : $this->student->id);
        if ($binding === 'view') {
            $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
            assign_capability('mod/smoothlingua:view', CAP_PROHIBIT, $studentrole, $context->id);
            $this->setUser($this->student);
        }
        $this->expectException(moodle_exception::class);
        snapshot::read($cm, $context, $userid)->statistics();
    }

    /** Проверяет отсутствие личной сдачи в просмотре и ожидающей роли. */
    private function assert_empty_statistics(): void {
        $stats = $this->read()->statistics();
        self::assertSame(0, $stats['completedwork']);
        self::assertNull($stats['firstsubmitted']);
        self::assertNull($stats['lastsubmitted']);
        self::assertNull($stats['finishedsubmitted']);
    }

    /** @return array<string,array{string}> Несогласованные нативные контексты чтения. */
    public static function invalid_bindings(): array {
        return ['actor' => ['actor'], 'context' => ['context'], 'module capability' => ['view']];
    }

    /** Создаёт индивидуальную попытку с необязательным подтверждённым маршрутом. */
    private function attempt(
        stdClass $owner,
        stdClass $actor,
        int $number,
        ?int $submitted,
        bool $complete,
        ?array $steps = null,
    ): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $owner->id, 'userid' => $actor->id, 'attemptno' => $number, 'timesubmitted' => $submitted,
            'iscomplete' => (int) $complete, 'timecreated' => 1, 'timemodified' => $submitted ?? 1,
            'steps' => $steps === null ? null : json_encode($steps, JSON_THROW_ON_ERROR),
        ]);
    }

    /** Подтверждённая строка дочерней ноды относится ровно к одной попытке владельца. */
    private function response(int $attemptid, stdClass $question): void {
        global $DB;
        $DB->insert_record('smoothlingua_response', [
            'attemptid' => $attemptid, 'nodeid' => $question->id, 'inputkind' => 'question',
            'correctunits' => 0, 'totalunits' => 1, 'timecreated' => 1, 'timemodified' => 1,
        ]);
    }

    /** Создаёт авторский Answers с отдельной дочерней карточкой и файлом глубже её первой части. */
    private function answers(int $pageid, stdClass $owner, int $index): array {
        $key = $this->node($pageid, $owner->sourceid . '-key', 'answerKey', $index, $owner);
        $card = $this->node($pageid, $owner->sourceid . '-note', 'note', $index + 1, $key);
        $body = $this->node($pageid, $owner->sourceid . '-text', 'text', $index + 2, $card);
        $this->node_text($body, 'Author material ' . $owner->sourceid);
        return [$key, $body, $this->attachment($body)];
    }

    /** Сверяет один и тот же доступ через страницу, отдельную карточку и новое чтение размещения. */
    private function assert_answers(bool $visible, array $answers): void {
        [$key, $body, $file] = $answers;
        $read = $this->read();
        $nodes = $this->sources($read->page('work')['nodes']);
        $this->assertSame($visible, in_array($key->sourceid, $nodes, true), $key->sourceid);
        $this->assertSame($visible, in_array($body->sourceid, $nodes, true), $body->sourceid);
        $read->assert_current();
        foreach ([$key, $body] as $node) {
            $direct = $this->read();
            $found = $direct->card(locator: hash('sha256', $node->sourceid));
            if ($visible) {
                $this->assertSame($node->id, $found['node']['nodeid'], $node->sourceid);
            } else {
                $this->assertNull($found, $node->sourceid);
            }
            $direct->assert_current();
        }
        $direct = $this->read();
        $asset = $direct->asset($file);
        if ($visible) {
            $this->assertSame($file, $asset['assetid']);
            $this->assertSame($body->placementid, $asset['placementid']);
        } else {
            $this->assertNull($asset, $body->sourceid);
        }
        $direct->assert_current();
    }

    /** Итоговая сдача, строка дочернего ответа и подтверждение шага имеют разные области доказательства. */
    public function test_answers_use_the_current_owners_latest_accepted_attempt(): void {
        global $DB;
        $pageid = $this->page('work', 0);
        $task = $this->node($pageid, 'task', 'task', 0, flags: ['stepped' => 1]);
        $taskkey = $this->answers($pageid, $task, 1);
        $child = $this->node($pageid, 'question', 'question', 4, $task, ['checkable' => 1]);
        $dataid = $this->node_text($child, 'A visible question');
        $DB->insert_record('smoothlingua_answerkey', [
            'dataid' => $dataid, 'sortindex' => 0, 'answertext' => 'PRIVATE EXPECTED VALUE',
        ]);
        $childkey = $this->answers($pageid, $child, 5);
        $step = $this->node($pageid, 'step', 'step', 8, $task);
        $stepkey = $this->answers($pageid, $step, 9);
        $previoussteps = ['route' => [], 'steps' => [['stepid' => 'former-step', 'route' => []]]];
        $peer = $this->enrolled('student');
        $this->response($this->attempt($task, $peer, 1, 200, true, $previoussteps), $child);
        $this->response($this->attempt($task, $this->student, 1, null, true), $child);
        $this->assert_answers(false, $taskkey);
        $this->assert_answers(false, $childkey);

        $this->response($this->attempt($task, $this->student, 2, 100, false, $previoussteps), $child);
        $this->assert_answers(true, $taskkey);
        $this->assert_answers(true, $childkey);
        $this->assert_answers(false, $stepkey);
        $read = $this->read();
        $page = $read->page('work');
        $this->assertNotContains('step', $this->sources($page['nodes']));
        $this->assertFalse($page['completed']);
        $this->assertSame([false], array_column($read->pages(), 'completed'));
        $this->assertStringNotContainsString('PRIVATE EXPECTED VALUE', json_encode($page, JSON_THROW_ON_ERROR));

        $this->attempt($task, $this->student, 3, 100, true, $previoussteps);
        $this->assert_answers(true, $taskkey);
        $this->assert_answers(false, $childkey);
        $this->assert_answers(false, $stepkey);
        $this->assertTrue($this->read()->page('work')['completed']);
        $this->setUser($peer);
        $this->assert_answers(true, $childkey);
    }

    /** Локальная принятая попытка говорения не удостоверяет текущую персональную сдачу поставщика. */
    public function test_speaking_attempt_cannot_unlock_answers_without_confirmation(): void {
        global $DB;
        $pageid = $this->page('work', 0);
        $task = $this->node($pageid, 'speech', 'task', 0, flags: ['speaking' => 1, 'stepped' => 1]);
        $DB->insert_record('smoothlingua_speaking', ['nodeid' => $task->id, 'mode' => 'individual']);
        $key = $this->answers($pageid, $task, 1);
        $step = $this->node($pageid, 'step', 'step', 4, $task);
        $stepkey = $this->answers($pageid, $step, 5);
        $question = $this->node($pageid, 'question', 'question', 8, $step, ['checkable' => 1]);
        $this->node_text($question, 'Prompt');
        $questionkey = $this->answers($pageid, $question, 9);
        $this->response($this->attempt($task, $this->student, 1, 100, true), $question);

        foreach ([$key, $stepkey, $questionkey] as $answers) {
            $this->assert_answers(false, $answers);
        }
        $read = $this->read();
        $page = $read->page('work');
        $this->assertContains('step', $this->sources($page['nodes']));
        $this->assertFalse($page['completed']);
        $this->assertFalse($page['nodes'][0]['completed']);
        $this->assertSame([false], array_column($read->pages(), 'completed'));
    }

    /** Текстовая сдача открывает карточку и файл Answers только своему автору. */
    public function test_personal_speaking_proof_opens_answers_and_file_for_its_author(): void {
        global $DB;
        $peer = $this->enrolled('student');
        $pageid = $this->page('work', 0);
        $task = $this->node($pageid, 'speech', 'task', 0, flags: ['speaking' => 1]);
        $DB->insert_record('smoothlingua_speaking', ['nodeid' => $task->id, 'mode' => 'individual']);
        $answers = $this->answers($pageid, $task, 1);
        $this->assert_answers(false, $answers);

        $userid = (int) $this->student->id;
        $cm = $this->assignment_cm($userid);
        $sent = conversation::act($cm, $task->id, $userid, null, null, [
            'action' => 'send', 'operation' => str_repeat('a', 32), 'passno' => null,
            'text' => 'A personal response.', 'voice' => null,
        ]);
        $this->assertSame('applied', $sent['status']);
        $this->assert_answers(false, $answers);

        $done = conversation::act($cm, $task->id, $userid, null, (int) $sent['scope']['chat']->id, [
            'action' => 'done', 'operation' => str_repeat('b', 32), 'passno' => null, 'workid' => 0,
        ]);
        $this->assertSame('applied', $done['status']);
        $this->assert_answers(true, $answers);
        $t1 = 1700000100;
        $t2 = 1700000200;
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', $t1, ['id' => $done['recordid']]);
        $this->assert_statistics([1, 1, 1, 1], [$t1, $t1, $t1]);
        $this->repeat_personal_speaking($cm, $task->id, $userid, (int) $sent['scope']['chat']->id, $done['recordid'], $t1, $t2);
        $this->setUser($peer);
        $this->assert_answers(false, $answers);
        $this->assert_statistics([1, 0, 1, 0], [null, null, null]);
    }

    /** Черновик речи сохраняет первую сдачу, а принятый повтор увеличивает только последнюю дату. */
    private function repeat_personal_speaking(
        \cm_info $cm,
        int $nodeid,
        int $userid,
        int $chatid,
        int $accepted,
        int $t1,
        int $t2,
    ): void {
        global $DB;
        $redo = conversation::act($cm, $nodeid, $userid, null, $chatid, [
            'action' => 'redo', 'operation' => str_repeat('c', 32), 'passno' => null, 'acceptedid' => $accepted,
        ]);
        self::assertSame('applied', $redo['status']);
        $this->assert_statistics([1, 1, 1, 1], [$t1, $t1, $t1]);
        $sent = conversation::act($cm, $nodeid, $userid, null, $chatid, [
            'action' => 'send', 'operation' => str_repeat('d', 32), 'passno' => null, 'text' => 'New proof.', 'voice' => null,
        ]);
        self::assertSame('applied', $sent['status']);
        $done = conversation::act($cm, $nodeid, $userid, null, $chatid, [
            'action' => 'done', 'operation' => str_repeat('e', 32), 'passno' => null, 'workid' => $redo['recordid'],
        ]);
        self::assertSame('applied', $done['status']);
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', $t2, ['id' => $done['recordid']]);
        $this->assert_statistics([1, 1, 1, 1], [$t1, $t2, $t1]);
    }

    /** Описание принадлежит единственному соседнему изображению в исходном полном порядке. */
    #[DataProvider('image_neighbours')]
    public function test_card_and_page_use_canonical_image_neighbours(string $layout): void {
        $pageid = $this->page('images', 0);
        $task = $this->node($pageid, 'task', 'task', 0);
        $image = $this->node($pageid, 'picture', 'media', 1, $task);
        $this->image($image);
        if ($layout === 'hidden-between') {
            $hidden = $this->node($pageid, 'closed-key', 'answerKey', 2, $task);
            $this->node_text($hidden, 'Closed');
        }
        $description = $this->node($pageid, 'description', 'alt', 3, $task);
        $this->node_text($description, 'Picture description');
        if ($layout === 'two-images') {
            $this->image($this->node($pageid, 'competing-picture', 'media', 4, $task));
        }
        $read = $this->read();
        $nodes = $read->page('images')['nodes'][0]['nodes'];
        $this->assertNotContains('closed-key', array_column($nodes, 'sourceid'));
        $this->assertSame('picture', $nodes[0]['sourceid']);
        $expected = $layout === 'adjacent' ? $description->id : null;
        $this->assertSame($expected, $nodes[0]['altcandidate']);
        $card = $read->card('picture');
        $this->assertSame($expected, $card['node']['altcandidate']);
        if ($layout === 'hidden-between') {
            $this->assertSame([], $card['siblings']);
        } else if ($layout === 'adjacent') {
            $this->assertSame(['description'], array_column($card['siblings'], 'sourceid'));
        }
        $this->assertSame($description->id, $read->card('description')['node']['nodeid']);
        $read->assert_current();
    }

    /** @return array<string,array{string}> Канонические исходные окрестности описания. */
    public static function image_neighbours(): array {
        return ['adjacent' => ['adjacent'], 'hidden separator' => ['hidden-between'], 'ambiguous' => ['two-images']];
    }

    /** Старый снимок сначала действителен, затем отклоняет выдачу; повтор читает только данные нового дерева. */
    public function test_stale_publication_after_page_card_and_asset_read(): void {
        $pageid = $this->page('same', 0);
        $source = fixture_data::cases('phpunit/player/snapshot-texts.json', ['initial-body', 'replacement-body']);
        $old = $this->node($pageid, 'same-node', 'text', 0);
        $this->node_text($old, $source['initial-body']);
        $oldfile = $this->attachment($old);
        $this->node($pageid, 'retired', 'text', 1);
        $read = $this->read();
        $this->assertSame('Old body', $read->page('same')['nodes'][0]['data'][0]['value']);
        $this->assertSame($old->id, $read->card('same-node')['node']['nodeid']);
        $this->assertSame($old->placementid, $read->asset($oldfile)['placementid']);
        $read->assert_current();

        $this->contentid = $this->revision(2);
        $newpage = $this->page('same', 1);
        $this->page('now-first', 0);
        $new = $this->node($newpage, 'same-node', 'text', 0);
        $this->node_text($new, $source['replacement-body']);
        $newfile = $this->attachment($new);
        $this->assertSame($old->id, $new->id);
        $this->assertNotSame($old->placementid, $new->placementid);
        $this->assertNull($this->read()->asset($newfile));
        $read->assert_current();

        $this->publish($this->contentid);
        $this->assert_read_error('lessonchanged', fn() => $read->assert_current());
        $fresh = $this->read();
        $this->assertSame($this->contentid, $fresh->lesson()['contentid']);
        $this->assertSame('Revision 2', $fresh->lesson()['title']);
        $this->assertSame(['now-first', 'same'], array_column($fresh->pages(), 'sourceid'));
        $this->assertSame('New body', $fresh->page(locator: hash('sha256', 'same'))['nodes'][0]['data'][0]['value']);
        $this->assertSame('New body', $fresh->card('same-node')['node']['data'][0]['value']);
        $this->assertNull($fresh->card('retired'));
        $this->assertSame($new->placementid, $fresh->asset($newfile)['placementid']);
        $this->assertNull($fresh->asset($oldfile));
        $fresh->assert_current();
    }

    /** Безопасная диагностика относится к конкретному повреждённому материалу и не регистрирует событие при чтении. */
    public function test_read_failure_is_local_and_is_not_an_event(): void {
        $pageid = $this->page('readable', 0);
        $source = fixture_data::cases('phpunit/player/snapshot-texts.json', ['good-body', 'bad-body', 'literal-body']);
        $good = $this->node($pageid, 'good', 'text', 0);
        $this->node_text($good, $source['good-body']);
        $bad = $this->node($pageid, 'bad', 'multifill', 1, flags: ['checkable' => 0]);
        $this->node_text($bad, $source['bad-body']);
        $literal = $this->node($pageid, 'literal', 'multifill', 2, flags: ['checkable' => 0]);
        $this->node_text($literal, $source['literal-body']);
        $sink = $this->redirectEvents();
        try {
            $read = $this->read();
            $page = $read->page('readable');
            $read->pages();
            $read->assert_current();
            $this->assertSame('Unaffected', $page['nodes'][0]['data'][0]['value']);
            $this->assertTrue($page['nodes'][1]['widgeterror']);
            $this->assertSame([], $page['nodes'][1]['data']);
            $this->assertSame([], $page['nodes'][1]['gaps']);
            $this->assertFalse($page['nodes'][2]['widgeterror']);
            $this->assertSame($source['literal-body'], $page['nodes'][2]['data'][0]['value']);
            $failures = $read->failures();
            $this->assertCount(1, $failures);
            $failure = $failures[0];
            $this->assertSame('page', $failure['action']);
            $this->assertSame('contentreadfailure', $failure['category']);
            $this->assertSame('invalidwidget', $failure['reason']);
            $this->assertSame('learner', $failure['mode']);
            if (array_key_exists('nodeid', $failure)) {
                $this->assertSame($bad->id, $failure['nodeid']);
            }
            $this->assertSame([], array_diff(array_keys($failure), ['action', 'category', 'reason', 'mode', 'nodeid']));
            $this->assertStringNotContainsString('PRIVATE_EXPECTED_VALUE', json_encode([$page, $failures], JSON_THROW_ON_ERROR));
            $this->assertSame($failures, $read->failures());
            foreach ($sink->get_events() as $event) {
                $this->assertNotSame('mod_smoothlingua', $event->component);
            }
        } finally {
            $sink->close();
        }
    }
}
