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

use mod_smoothlingua\fixture_data;
use core\context\module;
use core\exception\moodle_exception;
use core\exception\require_login_exception;
use core\exception\required_capability_exception;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\multifill_preparation;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\staging;
use mod_smoothlingua\local\import\deadline;
use mod_smoothlingua\local\import\json_document;
use mod_smoothlingua\local\import\lesson_reader;
use mod_smoothlingua\local\import\placement;
use mod_smoothlingua\local\import\publisher;
use mod_smoothlingua\local\import\schema_validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../../fixture_data.php');
require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Проверяет точность маршрута, согласованность принятого листа и свежий допуск фрагмента.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(page_view::class)]
final class page_view_test extends \advanced_testcase {
    use assignment_fixture;

    /** @var string ID сохраняется как точная последовательность декодированных байтов. */
    private const string PAGEID = " +/%2F &\0Лист\u{fffe}\u{ffff} ";

    /** @var string Дата сборки проверяемого источника. */
    private const string CREATED = '2026-01-03T00:00:00Z';

    /** @var \stdClass Курс с опубликованным уроком. */
    private \stdClass $course;

    /** @var \stdClass Зачисленный учащийся. */
    private \stdClass $student;

    /** @var array<string,int> Группы Moodle по исходному ID ветви, которую получает учащийся. */
    private array $groups;

    /** @var list<int> Следующие указатели для контролируемой смены во время чтения. */
    private array $replacements = [];

    /** @var list<int> Указатели перед итоговой проверкой каждой попытки. */
    private array $observed = [];

    /** @var array<string,int> Стабильные ID нод опубликованного урока. */
    private array $ids;

    /** @return \Generator<string,array{array,?string,?string,array,4?:array}> Уже разобранные значения GET. */
    public static function valid_routes(): \Generator {
        $hash = hash('sha256', 'other page');
        yield 'нет параметров' => [[], null, null, []];
        yield 'пустой исходный ID' => [['pageid' => ''], '', null, []];
        yield 'точный локатор' => [['page' => $hash], null, $hash, []];
        $sourceids = fixture_data::json('phpunit/player/source-ids.json');
        array_splice($sourceids, 2, 0, [$hash, self::PAGEID]);
        foreach ($sourceids as $id) {
            yield 'исходные байты ' . bin2hex($id) => [['pageid' => $id], $id, null, []];
        }
        parse_str('pageid=a+b%2Bc%252Fd', $query);
        yield 'без повторного URL-декодирования' => [$query, 'a b+c%2Fd', null, []];
        yield 'две пары в обратном порядке' => [
            ['variant' => '10.7,2.1', 'page' => $hash], null, $hash, [2 => 1, 10 => 7],
        ];
        yield 'независимый выбор ветвей и составов' => [
            ['variant' => '10.7,2.1', 'assignment' => '10.17,2.21', 'page' => $hash],
            null, $hash, [2 => 1, 10 => 7], [2 => 21, 10 => 17],
        ];
        yield 'максимальные числа' => [
            ['variant' => PHP_INT_MAX . '.' . PHP_INT_MAX], null, null, [PHP_INT_MAX => PHP_INT_MAX],
        ];
        yield 'лишние поля не устанавливают контекст' => [[
            'id' => '1', 'cmid' => '2', 'userid' => '3', 'role' => 'manager',
            'choices' => [3 => 4], 'block' => '3', 'branch' => '4', 'sourceid' => 'forged', 'locator' => $hash,
        ], null, null, []];
    }

    /** Проверяет имена и типы значений маршрута независимо от порядка ключей PHP-массива. */
    #[DataProvider('valid_routes')]
    public function test_parse_valid_route(
        array $query,
        ?string $id,
        ?string $locator,
        array $choices,
        array $assignments = [],
    ): void {
        $actual = page_view::parse_request($query);
        self::assertCount($assignments === [] ? 3 : 4, $actual);
        self::assertSame($id, $actual['sourceid']);
        self::assertSame($locator, $actual['locator']);
        ksort($actual['choices'], SORT_NUMERIC);
        self::assertSame($choices, $actual['choices']);
        self::assertSame($assignments, $actual['assignments'] ?? []);
    }

    /** @return \Generator<string,array{array}> Форма, длина, границы целого и недопустимые разделители. */
    public static function invalid_routes(): \Generator {
        $hash = str_repeat('a', 64);
        yield 'конкурирующие адреса' => [['pageid' => '', 'page' => $hash]];
        yield 'даже null означает наличие' => [['pageid' => null, 'page' => $hash]];
        foreach (['pageid', 'page', 'variant', 'assignment'] as $name) {
            foreach ([null, false, 1, ['secret'], (object) []] as $i => $value) {
                yield "$name не строка $i" => [[$name => $value]];
            }
        }
        foreach (['', str_repeat('0', 63), $hash . 'b', strtoupper($hash), substr($hash, 1) . 'g', $hash . "\n"] as $i => $bad) {
            yield "локатор $i" => [['page' => $bad]];
        }
        yield 'испорченный UTF-8' => [['pageid' => fixture_data::bytes('phpunit/player/invalid-pageid.utf8')]];
        $max = (string) PHP_INT_MAX;
        $overflow = substr($max, 0, -1) . ((int) substr($max, -1) + 1);
        $invalid = fixture_data::json('phpunit/player/invalid-variants.json');
        array_push($invalid, "$overflow.1", "1.$overflow", str_repeat('9', 90) . '.1');
        foreach ($invalid as $i => $bad) {
            yield "выбор $i" => [['variant' => $bad]];
            yield "состав $i" => [['assignment' => $bad]];
        }
    }

    /** Неисправный вход даёт локализованную ошибку формы до получения данных урока. */
    #[DataProvider('invalid_routes')]
    public function test_parse_rejects_bad_route(array $query): void {
        try {
            page_view::parse_request($query);
            self::fail('Принят некорректный маршрут.');
        } catch (moodle_exception $exception) {
            self::assertSame('lessonpageinvalid', $exception->errorcode);
            self::assertStringNotContainsString('secret', $exception->getMessage());
        }
    }

    /** Готовит пользователя и курс только для интеграционных проверок. */
    private function create_course_fixture(): void {
        global $CFG;
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/group/lib.php');
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['format' => 'topics', 'groupmode' => VISIBLEGROUPS, 'groupmodeforce' => 1]);
        $this->courseid = (int) $this->course->id;
        $this->student = $generator->create_user();
        $generator->enrol_user($this->student->id, $this->course->id, 'student');
        $this->teacherid = (int) $generator->create_user()->id;
        $generator->enrol_user($this->teacherid, $this->courseid, 'editingteacher');
    }

    /** @return array Сверенный план одного источника и материальная привязка раздела Moodle. */
    private function plan(int $version): array {
        global $DB, $USER;
        $courseid = (int) $this->course->id;
        $sectionid = (int) $DB->get_field('course_sections', 'id', ['course' => $courseid, 'section' => 0], MUST_EXIST);
        $scopefields = ['courseid' => $courseid, 'sectionid' => $sectionid, 'kind' => 'flat'];
        $scopeid = $DB->get_field('smoothlingua_scope', 'id', $scopefields);
        if ($scopeid === false) {
            $scopeid = $DB->insert_record('smoothlingua_scope', $scopefields + [
                'sourcetitle' => '', 'scopekey' => placement::scope_key('root', '', null, $sectionid),
            ]);
        }
        $importid = $DB->insert_record('smoothlingua_import', [
            'userid' => $USER->id, 'courseid' => $courseid, 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'page.zip', 'zipbytes' => 1, 'phase' => 'publishing', 'status' => 'running',
            'mode' => $version === 1 ? 'add' : 'replace', 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $planscope = $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $importid, 'sectionid' => $sectionid, 'scopeid' => $scopeid, 'kind' => 'root',
            'sortindex' => 0, 'status' => 'materialized',
        ]);
        $plan = [
            'sourceid' => 'Lesson', 'sourcekey' => identity::lesson_key('Lesson'), 'version' => $version,
            'title' => "Lesson v$version", 'subtitle' => null, 'linecount' => 1, 'sourcecreatedat' => self::CREATED,
            'entryname' => 'l001.json', 'importid' => $importid, 'planscopeid' => $planscope, 'sortindex' => 0,
            'status' => 'planned', 'expectedversion' => $version === 1 ? null : $version - 1,
            'lessonid' => $this->lessonid ?? null, 'cmid' => $this->cmid ?? null,
        ];
        $plan['id'] = (int) $DB->insert_record('smoothlingua_imp_lesson', $plan);
        return $plan;
    }

    /** Проверяет JSON штатным валидатором, пропускает настоящие записи через staging и публикует нативный CM. */
    private function publish(int $version, string|array|null $fixture = null): int {
        global $DB;
        $this->setAdminUser();
        $plan = $this->plan($version);
        $document = [
            'formatVersion' => '1.0', 'document' => [
                'id' => 'Lesson', 'version' => $version, 'title' => $plan['title'], 'subtitle' => null,
                'lineCount' => 1, 'createdAt' => self::CREATED,
                'pages' => is_array($fixture)
                    ? $fixture : fixture_data::json('phpunit/player/' . ($fixture ?? "pages-v$version.json"), false),
            ],
        ];
        $root = make_request_directory() . '/1';
        make_writable_directory($root . '/lessons/0');
        make_writable_directory($root . '/checkpoint');
        make_writable_directory($root . '/assets');
        $path = $root . '/lessons/0/lesson.json';
        file_put_contents($path, json_encode($document, JSON_THROW_ON_ERROR));
        $profile = deadline::profile();
        $reader = new lesson_reader(new schema_validator($profile), $profile);
        $start = ['inputoffset' => 0, 'outputoffset' => 0, 'cursorstate' => null, 'snapshotpieceid' => null, 'done' => false];
        $cursor = $start;
        $piece = 0;
        do {
            $cursor = json_document::index($path, $profile, $cursor, ++$piece, PHP_INT_MAX);
        } while (!$cursor['done']);
        $cursor = $start;
        do {
            $cursor = $reader->validate($path, $plan, $cursor, ++$piece, PHP_INT_MAX);
        } while (!$cursor['done']);
        $contentid = staging::begin($plan['id'], '1.0');
        $cursor = $start;
        do {
            $cursor = $reader->read_records($path, $cursor, ++$piece, PHP_INT_MAX);
            staging::append($plan['id'], $contentid, $cursor['records'], $cursor['position']);
        } while (!$cursor['done']);
        $this->prepare_multifill_for_publication($plan['id'], $contentid, $profile);
        staging::mark_ready($contentid);
        $DB->update_record('smoothlingua_imp_lesson', ['id' => $plan['id'], 'timeprepared' => 1, 'status' => 'ready']);
        $transaction = $DB->start_delegated_transaction();
        $this->cmid = publisher::stage_module($plan['id']);
        publisher::switch_lesson($plan['id'], PHP_INT_MAX);
        $transaction->allow_commit();
        $this->lessonid = (int) $DB->get_field('smoothlingua_content', 'lessonid', ['id' => $contentid], MUST_EXIST);
        $records = $DB->get_records_menu('smoothlingua_node', ['lessonid' => $this->lessonid], '', 'sourceid,id');
        $this->ids = array_map('intval', $records);
        $this->setUser($this->student);
        return $contentid;
    }

    /** Выполняет штатную нормализацию multifill между обходом исходника и готовностью публикации. */
    private function prepare_multifill_for_publication(int $planid, int $contentid, array $profile): void {
        global $DB;
        $checkpoint = ['cursorstate' => null, 'nodecontentid' => null, 'dataid' => null, 'inputoffset' => 0, 'outputoffset' => 0];
        do {
            $transaction = $DB->start_delegated_transaction();
            $result = multifill_preparation::advance($planid, $contentid, $checkpoint, $profile, PHP_INT_MAX);
            $transaction->allow_commit();
            self::assertContains($result['status'], ['done', 'advanced']);
            $checkpoint = array_intersect_key($result, $checkpoint);
        } while ($result['status'] === 'advanced');
    }

    /** Доказательство валидной и независимо читаемой публикации для изолированных прогонов QA. */
    public function test_fixture_publishes_schema_valid_revisions_in_one_moodle_cm(): void {
        global $DB;
        $this->create_course_fixture();
        $first = $this->publish(1);
        $originalcm = $this->cmid;
        $second = $this->publish(2);
        self::assertNotSame($first, $second);
        self::assertSame($originalcm, $this->cmid);
        self::assertEquals($second, $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $this->lessonid]));
        self::assertCount(2, $DB->get_records('smoothlingua_content', ['lessonid' => $this->lessonid, 'status' => 'published']));
        self::assertTrue(has_capability('mod/smoothlingua:view', module::instance($this->cmid)));
    }

    /** @return array<string,int> Подтверждённые составы по исходным ID ветвей. */
    private function assign_branches(array $branches = ['alpha', 'beta'], bool $swaproles = false): array {
        $this->setUser($this->teacherid);
        if (!isset($this->groups)) {
            $this->groups = [];
            foreach (['alpha', 'beta'] as $branch) {
                $this->groups[$branch] = $this->assignment_group([(int) $this->student->id, ...$this->assignment_users(1)]);
            }
        }
        $groups = array_intersect_key($this->groups, array_fill_keys($branches, true));
        $command = $this->assignment_command($this->ids['scope'], 'pair', array_values($groups), $swaproles);
        $result = $this->apply_assignment($command);
        self::assertSame('saved', $result['status']);
        $bindings = array_column($result['bindings'], 'assignmentid', 'groupid');
        $assignments = [];
        foreach ($groups as $branch => $group) {
            $assignments[$branch] = $bindings[$group];
            $this->choose_pair_role($assignments[$branch], $this->ids[$branch]);
        }
        $this->setUser($this->student);
        return $assignments;
    }

    /** Привязывает ученика к нужной ветви, сохраняя двух участников и авторские позиции. */
    private function choose_pair_role(int $assignment, int $branch): void {
        global $DB;
        $roles = $DB->get_records('smoothlingua_grprole', ['assignmentid' => $assignment], 'roleindex');
        self::assertCount(2, $roles);
        $users = array_reverse(array_column($roles, 'userid'));
        foreach ($roles as $role) {
            if ((int) $role->userid === (int) $this->student->id && (int) $role->branchnodeid === $branch) {
                return;
            }
        }
        $DB->delete_records('smoothlingua_grprole', ['assignmentid' => $assignment]);
        foreach ($roles as $role) {
            unset($role->id);
            $role->userid = array_shift($users);
            $DB->insert_record('smoothlingua_grprole', $role);
        }
    }

    /** Меняет реальный указатель непосредственно перед итоговым чтением каждой попытки. */
    private function prepare_with_pointer_changes(array $query): array {
        global $DB;

        $database = $DB;
        $probe = self::createStub(\moodle_database::class);
        foreach ([
            'get_record', 'get_records', 'get_records_list', 'get_records_select', 'get_records_sql',
            'get_recordset_sql', 'get_field', 'get_field_sql', 'get_fieldset_sql', 'get_records_menu',
            'get_in_or_equal', 'record_exists', 'record_exists_select', 'record_exists_sql',
            'sql_concat', 'sql_equal', 'get_dbfamily', 'get_prefix', 'want_read_replica', 'is_transaction_started',
            'start_delegated_transaction', 'mark_tables_for_primary',
        ] as $method) {
            $probe->method($method)->willReturnCallback([$database, $method]);
        }
        $probe->method('get_record_sql')->willReturnCallback(function (...$args) use ($database): \stdClass|false {
            // PHPUnit добавляет кадры, поэтому ищем соседние вызовы итоговой сверки.
            $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
            foreach ($trace as $index => $frame) {
                if (($frame['class'] ?? null) === reader::class && $frame['function'] === 'is_display_publication_current'
                        && ($trace[$index + 1]['class'] ?? null) === snapshot::class
                        && $trace[$index + 1]['function'] === 'assert_current'
                        && ($trace[$index + 2]['class'] ?? null) === page_view::class
                        && $trace[$index + 2]['function'] === 'prepare_attempt') {
                    $this->switch_pointer_during_read($database);
                    break;
                }
            }
            return $database->get_record_sql(...$args);
        });
        $DB = $probe;
        try {
            return $this->prepare($query);
        } finally {
            $DB = $database;
        }
    }

    /** Запоминает исходную публикацию и эмулирует запись другой транзакции. */
    private function switch_pointer_during_read(\moodle_database $database): void {
        $condition = ['id' => $this->lessonid];
        $this->observed[] = (int) $database->get_field('smoothlingua_lesson', 'currentcontentid', $condition, MUST_EXIST);
        if ($this->replacements !== []) {
            $database->set_field('smoothlingua_lesson', 'currentcontentid', array_shift($this->replacements), $condition);
        }
    }

    /** Читает публичный контракт P с текущим реальным Moodle CM и пользователем. */
    private function prepare(array $query, ?array $pick = null): array {
        $cm = get_fast_modinfo($this->course)->get_cm($this->cmid);
        $route = page_view::parse_request($query);
        return page_view::prepare($cm, module::instance($this->cmid), (int) $this->student->id, $route, $pick);
    }

    /** Запрос с проверяемыми ключами предыдущего полного просмотра. */
    private function pick(array $page, string $branch): array {
        $scope = $this->ids['scope'];
        return [
            'block' => $scope, 'branch' => $this->ids[$branch], 'keepkey' => $page['keepkeys'][$scope], 'navkey' => $page['navkey'],
        ];
    }

    /** Адрес выбранной ветви через штатный формат страницы и десятичных ID. */
    private function route(string $name): array {
        return ['page' => hash('sha256', self::PAGEID), 'variant' => $this->ids['scope'] . '.' . $this->ids[$name]];
    }

    /** Сверяет ссылку сервера по пути и полному набору параметров, включая отсутствие отозванной пары. */
    private function assert_canonical(array $managed, ?string $branch): void {
        $url = $managed['canonicalurl'];
        self::assertInstanceOf(\moodle_url::class, $url);
        $expected = ['id' => $this->cmid, 'page' => hash('sha256', self::PAGEID)];
        if ($branch !== null) {
            $expected['variant'] = $this->route($branch)['variant'];
        }
        $canonical = new \moodle_url('/mod/smoothlingua/view.php', $expected);
        self::assertTrue($canonical->compare($url, URL_MATCH_EXACT), $url->out(false));
    }

    /** Снимок учебных таблиц различает вставку, изменение и удаление строки. */
    private function learning_rows(): array {
        global $DB;
        $tables = ['smoothlingua_attempt', 'smoothlingua_response', 'smoothlingua_responsevalue', 'course_modules_completion'];
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = $DB->get_records($table, null, 'id');
        }
        return $rows;
    }

    /** Точный локатор и байтовый исходный ID различаются даже при совпадающем написании. */
    public function test_prepare_distinguishes_locator_literal_empty_and_missing(): void {
        $this->create_course_fixture();
        $revision = $this->publish(1);
        $hash = hash('sha256', self::PAGEID);
        foreach ([
            [[], self::PAGEID], [['pageid' => self::PAGEID], self::PAGEID], [['page' => $hash], self::PAGEID],
            [['pageid' => $hash], $hash], [['pageid' => ''], ''],
        ] as [$query, $id]) {
            $prepared = $this->prepare($query);
            self::assertSame($revision, $prepared['metadata']['contentid']);
            self::assertSame($id, $prepared['page']['sourceid']);
            self::assertSame(hash('sha256', $id), $prepared['page']['locator']);
            self::assertSame([self::PAGEID, '', $hash], array_column($prepared['pages'], 'sourceid'));
            self::assertNull($prepared['managed']);
        }
        try {
            $this->prepare(['page' => hash('sha256', 'not in this lesson')]);
            self::fail('Неизвестный локатор открыл страницу.');
        } catch (moodle_exception $exception) {
            self::assertSame('lessonpagenotfound', $exception->errorcode);
        }
    }

    /** Выдача, навигация и ключ памяти меняются только в области их применимости. */
    public function test_prepare_keys_track_selection_role_and_navigation_independently(): void {
        $this->create_course_fixture();
        $this->publish(1);
        $this->assign_branches();
        $scope = $this->ids['scope'];
        $a = $this->prepare($this->route('alpha'))['page'];
        $pick = $this->pick($a, 'beta');
        $rows = $this->learning_rows();
        $b = $this->prepare($this->route('beta'), $pick);
        $m = $b['managed'];
        self::assertSame('selected', $m['outcome']);
        self::assertSame($scope, $m['block']);
        self::assertSame($this->ids['beta'], $m['branch']);
        self::assertSame([$scope => $this->ids['beta']], $m['selectedchoices']);
        self::assertSame($b['page']['locator'], $m['page']);
        self::assertSame($a['keepkeys'][$scope], $m['keepkeys'][$scope]);
        self::assertSame($a['navkey'], $m['navkey']);
        self::assertFalse($m['navchanged']);
        foreach ([$m['keepkeys'][$scope], $m['navkey'], $m['branchkey'], $a['branchkeys'][$scope]] as $key) {
            self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $key);
        }
        self::assertNotSame($a['branchkeys'][$scope], $m['branchkey']);
        self::assertSame($b['page']['branchkeys'][$scope], $m['branchkey']);
        self::assertSame($m['branchkey'], $this->prepare($this->route('beta'), $pick)['managed']['branchkey']);
        $this->assert_canonical($m, 'beta');
        self::assertEquals($rows, $this->learning_rows());

        $this->assign_branches(swaproles: true);
        $afterrole = $this->prepare($this->route('beta'), $pick)['managed'];
        self::assertSame('selected', $afterrole['outcome']);
        self::assertSame($m['keepkeys'][$scope], $afterrole['keepkeys'][$scope]);
        self::assertSame($m['navkey'], $afterrole['navkey']);
        self::assertNotSame($m['branchkey'], $afterrole['branchkey']);
        $this->submit_question('practice', 1, 'Recorded answer');
        $rows = $this->learning_rows();
        $after = $this->prepare($this->route('beta'), $pick);
        self::assertTrue($after['pages'][1]['completed']);
        self::assertFalse($after['managed']['navchanged']);
        self::assertSame($afterrole['navkey'], $after['managed']['navkey']);
        self::assertSame(1, $after['statistics']['completedwork']);
        self::assertSame(1, $after['statistics']['completedpages']);
        self::assertSame(21, $after['statistics']['lastsubmitted']);
        self::assertSame($afterrole['keepkeys'], $after['managed']['keepkeys']);
        self::assertSame($afterrole['branchkey'], $after['managed']['branchkey']);
        self::assertEquals($rows, $this->learning_rows());
    }

    /** Записывает уже состоявшуюся самостоятельную сдачу со значением, совпадающим с формой вопроса. */
    private function submit_question(string $sourceid, int $number, string $value): void {
        global $DB;
        $nodeid = $this->ids[$sourceid];
        $attempt = $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $this->student->id, 'attemptno' => $number, 'iscomplete' => 1,
            'timesubmitted' => 20 + $number, 'timecreated' => 10, 'timemodified' => 20 + $number,
        ]);
        $response = $DB->insert_record('smoothlingua_response', [
            'attemptid' => $attempt, 'nodeid' => $nodeid, 'inputkind' => 'question',
            'timecreated' => 10, 'timemodified' => 20 + $number,
        ]);
        $DB->insert_record('smoothlingua_responsevalue', [
            'responseid' => $response, 'sortindex' => 0, 'inputindex' => 1, 'textvalue' => $value,
        ]);
    }

    /** Новая сдача в общей области меняет только keep при прежних навигации и выбранной ветви. */
    public function test_prepare_changed_common_work_invalidates_only_keep(): void {
        $this->create_course_fixture();
        $this->publish(1);
        $this->assign_branches();
        $this->submit_question('common-question', 1, 'First recorded answer');
        $route = $this->route('beta');
        $before = $this->prepare($route)['page'];
        $this->submit_question('common-question', 2, 'Second recorded answer');
        $after = $this->prepare($route)['page'];
        $scope = $this->ids['scope'];
        self::assertSame('Second recorded answer', $after['nodes'][2]['work']['values'][0]['textvalue']);
        self::assertSame($before['navkey'], $after['navkey']);
        self::assertSame($before['branchkeys'][$scope], $after['branchkeys'][$scope]);
        self::assertNotSame($before['keepkeys'][$scope], $after['keepkeys'][$scope]);
        $outcome = $this->prepare($route, $this->pick($before, 'beta'))['managed'];
        self::assertSame('refresh', $outcome['outcome']);
        self::assertNull($outcome['branch']);
        self::assertNull($outcome['branchkey']);
    }

    /** После отзыва выбранной ветви остаток может сохранить общий DOM, но не выбирает автоматически соседнее тело. */
    public function test_prepare_denied_and_refresh_do_not_echo_requested_branch(): void {
        $this->create_course_fixture();
        $this->publish(1);
        $this->assign_branches();
        $b = $this->prepare($this->route('beta'))['page'];
        $pick = $this->pick($b, 'beta');
        $this->assign_branches(['alpha']);
        $denied = $this->prepare($this->route('beta'), $pick);
        $managed = $denied['managed'];
        self::assertSame('denied', $managed['outcome']);
        self::assertNull($managed['branch']);
        self::assertNull($managed['branchkey']);
        self::assertArrayNotHasKey($pick['block'], $managed['selectedchoices']);
        $this->assert_canonical($managed, null);
        $target = $denied['page']['nodes'][1];
        self::assertNull($target['selectedbranch']);
        self::assertSame(['scope-common'], array_column($target['nodes'], 'sourceid'));
        self::assertSame('Common directions v1', $target['nodes'][0]['data'][0]['value']);
        self::assertSame('Shared v1', $denied['page']['nodes'][0]['data'][0]['value']);
        $payload = json_encode($denied, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('Body beta v1', $payload);
        self::assertStringNotContainsString('Body alpha v1', $payload);
        self::assertSame([$this->ids['alpha']], array_column($target['choices'], 'nodeid'));
        self::assertSame(['Label alpha'], array_column($target['choices'], 'title'));

        $this->assign_branches();
        $pick['keepkey'] = str_repeat('0', 64);
        $refresh = $this->prepare($this->route('beta'), $pick)['managed'];
        self::assertSame('refresh', $refresh['outcome']);
        self::assertNull($refresh['branch']);
        self::assertNull($refresh['branchkey']);
        try {
            $this->assign_branches(['alpha']);
            $this->prepare($this->route('beta'));
            self::fail('Обычный GET выдал отозванную ветвь.');
        } catch (moodle_exception $exception) {
            self::assertSame('lessonvariantunavailable', $exception->errorcode);
            self::assertStringNotContainsString('Label beta', $exception->getMessage());
        }
    }

    /** @return array<string,array{bool}> Один и два конфликта на авторитетном чтении. */
    public static function conflicts(): array {
        return ['одна смена' => [false], 'две смены' => [true]];
    }

    /** Проверяет число попыток, содержимое принятой ревизии и отсутствие побочных эффектов подготовки. */
    #[DataProvider('conflicts')]
    public function test_prepare_retries_one_pointer_conflict_and_stops_at_two(bool $secondconflict): void {
        global $DB, $PAGE;
        $this->create_course_fixture();
        $first = $this->publish(1);
        $second = $this->publish(2);
        $third = $secondconflict ? $this->publish(3) : null;
        $this->assign_branches();
        $condition = ['id' => $this->lessonid];
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $second, $condition);
        $query = $this->route('beta');
        $reference = $this->prepare($query);
        $this->observed = [];
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $first, $condition);
        $this->replacements = $secondconflict ? [$second, $third] : [$second];
        $state = $PAGE->state;
        $events = $this->redirectEvents();
        ob_start();
        try {
            if ($secondconflict) {
                try {
                    $this->prepare_with_pointer_changes($query);
                    self::fail('Вторая смена указателя не завершила запрос.');
                } catch (moodle_exception $exception) {
                    self::assertSame('lessonchanged', $exception->errorcode);
                    self::assertStringNotContainsString('Body beta', $exception->getMessage());
                }
            } else {
                $accepted = $this->prepare_with_pointer_changes($query);
                self::assertSame($second, $accepted['metadata']['contentid']);
                self::assertSame('Lesson v2', $accepted['metadata']['title']);
                self::assertSame(['Current v2', 'Navigation v2', 'Literal locator'], array_column($accepted['pages'], 'title'));
                self::assertSame('Body beta v2', $accepted['page']['nodes'][1]['nodes'][0]['nodes'][0]['data'][0]['value']);
                self::assertEquals($reference, $accepted);
            }
        } finally {
            $html = ob_get_clean();
        }
        self::assertSame([$first, $second], $this->observed);
        self::assertSame([], $this->replacements);
        self::assertSame('', $html);
        self::assertSame($state, $PAGE->state);
        self::assertSame([], $events->get_events());
    }

    /** Проверяет, что точка входа создаёт просмотр только с корректным курсором истории. */
    public function test_history_cursor_is_validated_before_session_view(): void {
        global $CFG, $DB, $PAGE, $SESSION, $USER;
        $this->create_course_fixture();
        $this->publish(1);
        $this->assign_branches();
        $get = $_GET;
        $post = $_POST;
        $server = $_SERVER;
        ob_start();
        try {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_POST = [];
            $entryquery = ['id' => (string) $this->cmid] + $this->route('beta');
            $views = $SESSION->smoothlinguaviews ?? [];
            foreach ([['1'], '0', '01', (string) PHP_INT_MAX . '0'] as $cursor) {
                $_GET = $entryquery + ['historybefore' => $cursor];
                try {
                    require($CFG->dirroot . '/mod/smoothlingua/view.php');
                    self::fail('Принят некорректный курсор.');
                } catch (moodle_exception $exception) {
                    self::assertSame('invalidrequest', $exception->errorcode);
                }
                self::assertSame($views, $SESSION->smoothlinguaviews ?? []);
            }
            $_GET = $entryquery + ['historybefore' => '1'];
            require($CFG->dirroot . '/mod/smoothlingua/view.php');
            self::assertCount(count($views) + 1, $SESSION->smoothlinguaviews);
            self::assertSame('1', (string) $PAGE->url->get_param('historybefore'));
        } finally {
            ob_end_clean();
            $_GET = $get;
            $_POST = $post;
            $_SERVER = $server;
        }
    }

    /** @return \Generator<string,array{string,array,mixed,string}> Независимые координаты GET и испорченный режим адреса. */
    public static function profile_navigation_routes(): \Generator {
        foreach (['contents', 'panel'] as $mode) {
            $opposite = $mode === 'contents' ? 'panel' : 'contents';
            yield "$mode по умолчанию" => [$mode, [], $opposite, self::PAGEID];
            yield "$mode исходный ID" => [$mode, ['pageid' => ''], ['contents', 'panel'], ''];
            yield "$mode канонический адрес" => [$mode, ['page' => hash('sha256', '')], 'pan!el', ''];
        }
    }

    /** Настоящий GET выбирает лист по адресу и режим по профилю независимо друг от друга. */
    #[DataProvider('profile_navigation_routes')]
    public function test_lesson_get_ignores_navigation_query(string $mode, array $route, mixed $forged, string $pageid): void {
        global $CFG, $DB, $OUTPUT, $PAGE, $USER;

        $this->create_course_fixture();
        $this->publish(1);
        set_config('theme', 'boost');
        $profile = \mod_smoothlingua\local\preference\profile::class;
        $flags = ['hidecompleted' => true, 'autoexpand' => false, 'expandmedia' => true, 'subtitles' => false];
        $profile::set_player((int) $this->student->id, $flags + ['navigation' => $mode]);
        $initial = $mode === 'contents' && $route === [];
        if ($initial) {
            unset_user_preference('smoothlingua_navigationmode');
        }
        $blockcount = $DB->count_records('block_instances');
        $positioncount = $DB->count_records('block_positions');
        $old = [$_GET, $_POST, $_SERVER, $PAGE, $OUTPUT];
        $PAGE = new class extends \moodle_page {
            /** Для проверки HTML выбирает обычный рендерер темы вместо консольного. */
            public function get_renderer($component, $subtype = null, $target = null) {
                return parent::get_renderer($component, $subtype, $target ?? RENDERER_TARGET_GENERAL);
            }
        };
        $OUTPUT = new \core\output\bootstrap_renderer();
        $_GET = ['id' => (string) $this->cmid, 'navigationmode' => $forged] + $route;
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        try {
            require($CFG->dirroot . '/mod/smoothlingua/view.php');
            $dom = $this->profile_navigation_dom((string) ob_get_contents());
            $locator = hash('sha256', $pageid);
            self::assertSame($locator, $PAGE->url->get_param('page'));
            self::assertNull($PAGE->url->get_param('navigationmode'));
            $this->assert_profile_navigation_shell($dom, $mode, $locator, $flags);
            $this->assert_boost_sidebar($dom, $mode);
            self::assertFalse($PAGE->should_show_navigation_footer());
        } finally {
            ob_end_clean();
            [$_GET, $_POST, $_SERVER, $PAGE, $OUTPUT] = $old;
        }
        self::assertSame($initial ? null : $mode, get_user_preferences('smoothlingua_navigationmode'));
        self::assertSame($blockcount, $DB->count_records('block_instances'));
        self::assertSame($positioncount, $DB->count_records('block_positions'));
        self::assertFalse($DB->record_exists('smoothlingua_player_pref', ['userid' => $this->student->id]));
    }

    /** Проверяет один слот и ровно четыре нативных переключателя с их точными значениями. */
    private function assert_profile_navigation_shell(\DOMXPath $dom, string $mode, string $locator, array $flags): void {
        $root = '//*[@data-sl-lesson]';
        self::assertCount(1, $dom->query($root));
        self::assertSame($mode, $dom->evaluate("string($root/@data-sl-navigation-mode)"));
        self::assertSame($locator, $dom->evaluate("string($root/@data-sl-locator)"));
        $actual = json_decode($dom->evaluate("string($root/@data-sl-player-preferences)"), true, flags: JSON_THROW_ON_ERROR);
        ksort($actual);
        ksort($flags);
        self::assertSame($flags, $actual);
        $cm = "@data-sl-cmid='{$this->cmid}'";
        self::assertCount($mode === 'contents' ? 1 : 0, $dom->query("//*[@data-sl-nav and $cm]"));
        self::assertCount($mode === 'panel' ? 1 : 0, $dom->query("//*[@data-sl-page-select and $cm]//select[@name='jump']"));
        self::assertCount(0, $dom->query('//*[@name="navigationmode"]'));
        $settings = "//*[@data-sl-settings and $cm]";
        self::assertCount(1, $dom->query($settings));
        self::assertCount(4, $dom->query("$settings//input[@type='checkbox']"));
        self::assertCount(4, $dom->query('//*[@data-sl-preference]'));
        foreach ($flags as $flag => $checked) {
            $input = "$settings//input[@type='checkbox' and @data-sl-preference='$flag']";
            self::assertCount(1, $dom->query($input));
            self::assertSame($checked, $dom->evaluate("boolean($input/@checked)"));
            $id = $dom->evaluate("string($input/@id)");
            self::assertNotSame('', $id);
            self::assertCount(1, $dom->query("$settings//label[@for='$id']"));
        }
    }

    /** Проверяет порядок штатных блоков Boost и отсутствие дубликатов. */
    private function assert_boost_sidebar(\DOMXPath $dom, string $mode): void {
        $expected = [
            'toc' => 'playernavigationcontents', 'statistics' => 'lessonstatistics', 'settings' => 'lessonsettings',
        ];
        if ($mode === 'panel') {
            unset($expected['toc']);
        }
        $selector = '//*[contains(@class, "block_smoothlingua_")]';
        $blocks = $dom->query($selector);
        self::assertCount(count($expected), $blocks);
        self::assertCount(count($expected), $dom->query('//*[@id="theme_boost-drawers-blocks"]' . $selector));
        $index = 0;
        foreach ($expected as $block => $title) {
            $element = $blocks->item($index++);
            self::assertInstanceOf(\DOMElement::class, $element);
            self::assertContains('block_smoothlingua_' . $block, explode(' ', $element->getAttribute('class')));
            self::assertSame(get_string($title, 'mod_smoothlingua'), $dom->evaluate('normalize-space(.//h3)', $element));
        }
        $root = '//*[@data-sl-lesson]';
        self::assertCount(1, $dom->query('//*[@data-sl-statistics and @data-sl-cmid="' . $this->cmid . '"]'));
        self::assertCount(0, $dom->query("$root//*[@data-sl-statistics or @data-sl-settings or @data-sl-nav]"));
        self::assertCount(1, $dom->query("$root//*[@data-sl-footer-navigation and @data-sl-cmid='{$this->cmid}']"));
        self::assertCount(0, $dom->query('//a[normalize-space(.)="Go to contents" or normalize-space(.)="К содержанию"]'));
        self::assertCount(0, $dom->query('//*[@data-sl-nav or @data-sl-page-select]//*[contains(., "practice pages completed")]'));
    }

    /** POST со штатным sesskey и двумя значениями режима не является способом записи с урока. */
    public function test_lesson_does_not_accept_navigation_post(): void {
        global $CFG, $PAGE, $USER;

        $this->create_course_fixture();
        $this->publish(1);
        set_user_preference('smoothlingua_navigationmode', 'contents');
        $old = [$_GET, $_POST, $_SERVER];
        $_GET = ['id' => (string) $this->cmid];
        $_POST = ['id' => (string) $this->cmid, 'sesskey' => sesskey(), 'navigationmode' => ['contents', 'panel']];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        try {
            require($CFG->dirroot . '/mod/smoothlingua/view.php');
            self::fail('Страница урока приняла POST.');
        } catch (moodle_exception $exception) {
            self::assertSame('invalidrequest', $exception->errorcode);
            self::assertSame('contents', get_user_preferences('smoothlingua_navigationmode'));
        } finally {
            [$_GET, $_POST, $_SERVER] = $old;
        }
    }

    /** Старый документ сохраняет свой способ навигации после смены профиля в другой вкладке. */
    public function test_native_navigation_fragment_uses_document_mode_after_profile_change(): void {
        global $CFG;

        require_once($CFG->dirroot . '/lib/external/externallib.php');
        $this->create_course_fixture();
        $this->publish(1);
        $this->assign_branches();
        set_user_preference('smoothlingua_navigationmode', 'contents');
        $route = $this->route('beta');
        $page = $this->prepare($route)['page'];
        set_user_preference('smoothlingua_navigationmode', 'panel');
        $args = $this->fragment_args($this->pick($page, 'beta'), 'contents');
        $args['navkey'] = str_repeat('0', 64);
        $arguments = [];
        foreach ($args as $name => $value) {
            $arguments[] = ['name' => $name, 'value' => $value];
        }
        $result = \core_external::get_fragment('mod_smoothlingua', 'managed_variant', module::instance($this->cmid)->id, $arguments);
        $dom = $this->profile_navigation_dom($result['html']);
        $current = $dom->query('//*[@data-sl-fragment-nav]//a[@aria-current="page"]');
        self::assertCount(1, $current);
        $link = $current->item(0);
        self::assertInstanceOf(\DOMElement::class, $link);
        $url = new \moodle_url($link->getAttribute('href'));
        self::assertSame((string) $this->cmid, (string) $url->get_param('id'));
        self::assertSame($route['page'], $url->get_param('page'));
        self::assertSame($route['variant'], $url->get_param('variant'));
        self::assertCount(0, $dom->query('//*[@data-sl-fragment-select] | //select[@name="jump"]'));
        self::assertStringContainsString('Body beta v1', $result['html']);
        self::assertStringNotContainsString('Body alpha v1', $result['html']);
        self::assertSame('panel', get_user_preferences('smoothlingua_navigationmode'));
    }

    /** Ошибочные режимы фрагмента не раскрывают выдачу и не меняют пользовательские данные. */
    public function test_navigation_fragment_rejects_raw_mode_before_export(): void {
        global $CFG;

        require_once($CFG->dirroot . '/mod/smoothlingua/lib.php');
        $this->create_course_fixture();
        $this->publish(1);
        $this->assign_branches();
        set_user_preference('smoothlingua_navigationmode', 'panel');
        $page = $this->prepare($this->route('beta'))['page'];
        $args = ['context' => module::instance($this->cmid)] + $this->fragment_args($this->pick($page, 'beta'));
        unset($args['navigationmode']);
        $rows = $this->learning_rows();
        $this->expectOutputString('');
        foreach ([null, '', 'Panel', 'pan!el', "contents\n", ['panel'], ['contents', 'panel']] as $mode) {
            $input = $mode === null ? $args : $args + ['navigationmode' => $mode];
            try {
                \mod_smoothlingua_output_fragment_managed_variant($input);
                self::fail('Фрагмент принял некорректный способ навигации.');
            } catch (moodle_exception $exception) {
                self::assertStringNotContainsString('Body beta v1', $exception->getMessage());
                self::assertSame('panel', get_user_preferences('smoothlingua_navigationmode'));
            }
        }
        self::assertEquals($rows, $this->learning_rows());
    }

    /** Разбирает настоящую разметку полной страницы либо ответа Fragment API. */
    private function profile_navigation_dom(string $html): \DOMXPath {
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING));
        return new \DOMXPath($document);
    }

    /** Собирает аргументы в тех же строковых типах, которые передаёт Moodle Fragment API. */
    private function fragment_args(array $pick, string $mode = 'contents'): array {
        return $this->route('beta') + [
            'block' => (string) $pick['block'], 'branch' => (string) $pick['branch'],
            'keepkey' => $pick['keepkey'], 'navkey' => $pick['navkey'], 'navigationmode' => $mode,
        ];
    }

    /** @return \Generator<string,array{string,string}> Режим документа и достижимый ответ нативного чтения. */
    public static function fragment_outcomes(): \Generator {
        foreach (['contents', 'panel'] as $mode) {
            foreach (['selected', 'statistics', 'navigation', 'denied', 'refresh'] as $outcome) {
                yield "$mode $outcome" => [$mode, $outcome];
            }
        }
    }

    /** Чтение через настоящий core_get_fragment не экспортирует устаревшие панели и серверные назначения. */
    #[DataProvider('fragment_outcomes')]
    public function test_native_fragment_exports_only_fresh_authorised_range(string $mode, string $outcome): void {
        global $CFG;
        require_once($CFG->dirroot . '/lib/external/externallib.php');
        $this->create_course_fixture();
        $this->publish(1);
        $this->assign_branches();
        $previous = $this->prepare($this->route('beta'))['page'];
        $args = $this->fragment_args($this->pick($previous, 'beta'), $mode);
        $args += ['userid' => (string) get_admin()->id, 'role' => 'manager', 'cmid' => '1'];
        $allowedassignment = null;
        if ($outcome === 'denied') {
            $allowedassignment = $this->assign_branches(['alpha'])['alpha'];
        } else if ($outcome === 'refresh') {
            $args['keepkey'] = str_repeat('0', 64);
        } else if ($outcome === 'navigation') {
            $args['navkey'] = str_repeat('0', 64);
        } else if ($outcome === 'statistics') {
            $this->submit_question('practice', 1, 'Recorded on another page');
        }
        $arguments = [];
        foreach ($args as $name => $value) {
            $arguments[] = ['name' => $name, 'value' => $value];
        }
        $rows = $this->learning_rows();
        $events = $this->redirectEvents();
        $result = \core_external::get_fragment('mod_smoothlingua', 'managed_variant', module::instance($this->cmid)->id, $arguments);
        self::assertIsString($result['javascript']);
        $html = $result['html'];
        self::assertIsString($html);
        self::assertNotSame('', trim($html));
        $response = $html . $result['javascript'];
        foreach (['Shared v1', 'Body alpha v1'] as $hidden) {
            self::assertStringNotContainsString($hidden, $response);
        }
        if (in_array($outcome, ['selected', 'statistics', 'navigation'], true)) {
            self::assertStringContainsString('Body beta v1', $html);
            self::assertStringContainsString('Label beta', $html);
        } else {
            self::assertStringNotContainsString('Body beta v1', $response);
            self::assertStringNotContainsString('Label beta', $response);
        }
        $dom = $this->profile_navigation_dom($html);
        $this->assert_native_fragment_slots($dom, $mode, $outcome, $previous['navkey']);
        if ($outcome === 'denied') {
            self::assertIsInt($allowedassignment);
            $this->assert_denied_branch_shell($dom, $allowedassignment);
        }
        self::assertEquals($rows, $this->learning_rows());
        foreach ($events->get_events() as $event) {
            self::assertNotInstanceOf(\mod_smoothlingua\event\course_module_viewed::class, $event);
        }
    }

    /** После отзыва выдаются только разрешённый состав и пустая скрытая оболочка его ветви. */
    private function assert_denied_branch_shell(\DOMXPath $dom, int $assignment): void {
        $fragment = '//*[@data-sl-fragment and @data-sl-outcome="denied"'
            . ' and @data-sl-branch="" and @data-sl-branch-key="" and @data-sl-assignment-id=""]';
        $target = "$fragment//*[@data-sl-fragment-target]";
        self::assertCount(1, $dom->query($fragment));
        self::assertCount(1, $dom->query($target));
        $route = $this->route('alpha');
        $recovery = new \moodle_url('/mod/smoothlingua/view.php', ['id' => $this->cmid, 'page' => $route['page']]);
        $actual = new \moodle_url($dom->evaluate("string($fragment/@data-sl-canonical-url)"));
        self::assertTrue($recovery->compare($actual, URL_MATCH_EXACT), $actual->out(false));
        self::assertCount(0, $dom->query("$target//*[@data-sl-branch='{$this->ids['beta']}' or @data-sl-tab]"));
        $panelid = $this->assert_denied_assignment_link($dom, $target, $assignment);
        $panel = "$target//*[@data-sl-variant-panel]";
        $branch = $this->ids['alpha'];
        self::assertCount(1, $dom->query($panel));
        self::assertCount(1, $dom->query("{$panel}[@id='$panelid' and @data-sl-branch='$branch' and @hidden and not(*)]"));
        self::assertSame('', $dom->evaluate("normalize-space($panel)"));
    }

    /** Сверяет ссылку состава с результатом команды назначения и возвращает связанную ARIA-цель. */
    private function assert_denied_assignment_link(\DOMXPath $dom, string $target, int $assignment): string {
        $branch = $this->ids['alpha'];
        $row = "$target//*[@data-sl-assignment-row]";
        self::assertCount(1, $dom->query($row));
        $link = "$row//a[@data-sl-assignment-link and @data-sl-branch='$branch'"
            . " and @data-sl-assignment-id='$assignment' and @data-sl-pass-no='1' and not(@aria-current)]";
        self::assertCount(1, $dom->query("$target//*[@data-sl-assignment-link]"));
        self::assertCount(1, $dom->query($link));
        $expected = new \moodle_url('/mod/smoothlingua/view.php', [
            'id' => $this->cmid, 'assignment' => $this->ids['scope'] . '.' . $assignment,
        ] + $this->route('alpha'));
        $linkid = $dom->evaluate("string($link/@id)");
        self::assertNotSame('', $linkid);
        $expected->set_anchor($linkid);
        $actual = new \moodle_url($dom->evaluate("string($link/@href)"));
        self::assertNull($actual->get_param('sesskey'));
        self::assertTrue($expected->compare($actual, URL_MATCH_EXACT), $actual->out(false));
        $panelid = $dom->evaluate("string($link/@aria-controls)");
        self::assertNotSame('', $panelid);
        return $panelid;
    }

    /** Проверяет область фрагмента независимо от того, менялся ли список страниц. */
    private function assert_native_fragment_slots(\DOMXPath $dom, string $mode, string $outcome, string $navkey): void {
        $navigation = $outcome === 'navigation';
        $accepted = in_array($outcome, ['selected', 'statistics', 'navigation'], true);
        self::assertCount((int) ($navigation && $mode === 'contents'), $dom->query('//*[@data-sl-fragment-nav]'));
        self::assertCount((int) ($navigation && $mode === 'panel'), $dom->query('//*[@data-sl-fragment-select]'));
        $footer = '//*[@data-sl-fragment-footer]';
        self::assertCount((int) $navigation, $dom->query($footer));
        $stats = '//*[@data-sl-fragment-statistics]';
        self::assertCount((int) $accepted, $dom->query($stats));
        if ($navigation) {
            $next = $dom->evaluate("string($footer//a/@href)");
            $expected = new \moodle_url('/mod/smoothlingua/view.php', ['id' => $this->cmid, 'page' => hash('sha256', '')]);
            self::assertTrue($expected->compare(new \moodle_url($next), URL_MATCH_EXACT));
        }
        if ($outcome === 'statistics') {
            self::assertSame($navkey, $dom->evaluate('string(//*[@data-sl-fragment]/@data-sl-nav-key)'));
            self::assertMatchesRegularExpression('/(?:^|\s)50(?:[.,]00)?\s*%/', trim($dom->evaluate("string($stats)")));
            self::assertGreaterThan(0, $dom->query("$stats//time[@datetime]")->length);
        }
    }

    /** Принятая реальная сдача меняет допуск ключа, а сохранённые флажки управляют только раскрытием. */
    public function test_disclosure_policy_respects_answer_admission_and_persisted_flags(): void {
        global $CFG;
        require_once($CFG->dirroot . '/lib/external/externallib.php');
        $this->create_course_fixture();
        $revision = $this->publish(1, $this->disclosure_pages());
        $cm = get_fast_modinfo($this->course)->get_cm($this->cmid);
        $userid = (int) $this->student->id;
        self::assertTrue(preferences::save($cm, $userid, 'autoexpand', true));
        $dom = $this->disclosure_lesson_get();
        $root = '//*[@data-sl-lesson]';
        $args = [
            'page' => hash('sha256', 'disclosure'), 'contentid' => (string) $revision, 'ownerid' => (string) $this->ids['owner'],
            'viewnonce' => $dom->evaluate("string($root/@data-sl-view-nonce)"), 'managedchoices' => '[]', 'freechoices' => '[]',
        ];
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $args['viewnonce']);
        $this->assert_locked_key_disclosure($dom, $root);
        $before = $this->native_player_fragment('work_variant', $args);
        $this->assert_locked_key_disclosure($this->profile_navigation_dom($before['html']), '//*[@data-sl-work-response]');
        self::assertStringNotContainsString('Protected explanation', $before['javascript']);

        $accepted = $this->accept_disclosure_work($cm, $args, $revision, $userid);
        $this->assert_accepted_disclosures($accepted, '//*[@data-sl-work-response]', true);
        self::assertTrue(preferences::save($cm, $userid, 'expandmedia', true));
        foreach ([false, true] as $expanded) {
            self::assertSame($expanded, preferences::save($cm, $userid, 'autoexpand', $expanded));
            $updated = $this->native_player_fragment('work_variant', $args);
            $fragment = $this->profile_navigation_dom($updated['html']);
            $this->assert_accepted_disclosures($fragment, '//*[@data-sl-work-response]', $expanded);
            $this->assert_accepted_disclosures($this->disclosure_lesson_get(), $root, $expanded);
        }
    }

    /** @return array Авторский урок для реального прохождения через публикацию и сдачу. */
    private function disclosure_pages(): array {
        $nodes = [];
        foreach (['script' => 'Disclosure transcript', 'note' => 'Disclosure note', 'answerKey' => 'Protected explanation',
            'question' => 'Check the tree'] as $type => $text) {
            $question = $type === 'question';
            $nodes[] = [
                'id' => $type, 'type' => $type, 'flags' => $question ? ['checkable' => true] : (object) [],
                'data' => [['type' => 'text', 'role' => 'body', 'value' => $text, 'hint' => '', 'answers' => $question ? ['cedar'] : []]],
                'nodes' => [],
            ];
        }
        return [['id' => 'disclosure', 'title' => 'Disclosure', 'nodes' => [[
            'id' => 'owner', 'type' => 'task', 'flags' => ['stepped' => false], 'data' => [], 'nodes' => $nodes,
        ]]]];
    }

    /** Открывает настоящий GET каждый раз с независимым Moodle PAGE. */
    private function disclosure_lesson_get(): \DOMXPath {
        global $CFG, $DB, $OUTPUT, $PAGE, $USER;
        $old = [$_GET, $_POST, $_SERVER, $PAGE, $OUTPUT];
        $PAGE = new \moodle_page();
        $OUTPUT = new \core\output\bootstrap_renderer();
        $_GET = ['id' => (string) $this->cmid, 'page' => hash('sha256', 'disclosure')];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        try {
            require($CFG->dirroot . '/mod/smoothlingua/view.php');
            return $this->profile_navigation_dom((string) ob_get_contents());
        } finally {
            ob_end_clean();
            [$_GET, $_POST, $_SERVER, $PAGE, $OUTPUT] = $old;
        }
    }

    /** Сдаёт работу через серверную команду и рендерит её подтверждённую AJAX-карточку. */
    private function accept_disclosure_work(\cm_info $cm, array $args, int $revision, int $userid): \DOMXPath {
        global $PAGE, $OUTPUT;
        $old = [$PAGE, $OUTPUT];
        $PAGE = new \moodle_page();
        $PAGE->set_context($cm->context);
        $PAGE->set_url('/mod/smoothlingua/check.php', ['id' => $this->cmid]);
        $OUTPUT = new \core\output\bootstrap_renderer();
        try {
            $snapshot = snapshot::read($cm, $cm->context, $userid, true);
            $request = [
                'operation' => 'submit', 'page' => $args['page'], 'contentid' => $revision, 'ownerid' => $this->ids['owner'],
                'managedchoices' => [], 'freechoices' => [], 'viewnonce' => $args['viewnonce'], 'workversion' => 0,
                'requestid' => bin2hex(random_bytes(16)),
                'input' => [['nodeid' => 'question', 'values' => [['inputindex' => 1, 'textvalue' => 'cedar']]]],
            ];
            $response = submission::execute($snapshot, $request);
            self::assertSame('accepted', $response['state']);
            self::assertSame(1, $response['outcome']['correctunits']);
            $ajax = page_view::action_response($snapshot->reload(), $request, $response, 'contents');
            self::assertIsString($ajax['cardhtml']);
            return $this->profile_navigation_dom($ajax['cardhtml']);
        } finally {
            [$PAGE, $OUTPUT] = $old;
        }
    }

    /** Проверяет допущённую карточку и отсутствие закрытого ключа, включая его кнопку и панель. */
    private function assert_locked_key_disclosure(\DOMXPath $dom, string $root): void {
        self::assertCount(1, $dom->query($root));
        $key = "smoothlingua-node-{$this->cmid}-{$this->ids['answerKey']}";
        self::assertCount(0, $dom->query("//*[@id='$key' or @id='$key-panel' or @aria-controls='$key-panel']"));
        self::assertStringNotContainsString('Protected explanation', $dom->evaluate('string(//body)'));
        $this->assert_disclosure_buttons($dom, $root, ['script' => true, 'note' => true]);
    }

    /** Допущённый ключ раскрывается вместе со скриптом и возвращается в исходное состояние. */
    private function assert_accepted_disclosures(\DOMXPath $dom, string $root, bool $expanded): void {
        self::assertCount(1, $dom->query($root));
        $flags = json_decode($dom->evaluate("string($root/@data-sl-player-preferences)"), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($expanded, $flags['autoexpand']);
        self::assertStringContainsString('Protected explanation', $dom->evaluate('string(//body)'));
        $this->assert_disclosure_buttons($dom, $root, ['script' => $expanded, 'note' => true, 'answerKey' => $expanded]);
    }

    /** Сверяет нативное ARIA-состояние и соответствующий hidden для каждого допущённого типа. */
    private function assert_disclosure_buttons(\DOMXPath $dom, string $root, array $states): void {
        foreach ($states as $source => $expanded) {
            $id = "smoothlingua-node-{$this->cmid}-{$this->ids[$source]}";
            $button = "$root//*[@id='$id']//button[@data-sl-disclosure and @aria-controls='$id-panel']";
            self::assertCount(1, $dom->query($button));
            self::assertSame($expanded ? 'true' : 'false', $dom->evaluate("string($button/@aria-expanded)"));
            $panel = "$root//*[@id='$id-panel']";
            self::assertCount(1, $dom->query($panel));
            self::assertSame(!$expanded, $dom->evaluate("boolean($panel/@hidden)"));
        }
    }

    /** Callback редактора отклоняет запрос с прежней ревизией того же владельца и страницы. */
    public function test_answer_editor_fragment_does_not_mount_stale_publication(): void {
        global $CFG;
        require_once($CFG->dirroot . '/lib/external/externallib.php');
        $this->create_course_fixture();
        $first = $this->publish(1, 'editor-page.json');
        set_user_preference('htmleditor', 'tiny');
        $locator = hash('sha256', 'draft');
        $cm = get_fast_modinfo($this->course)->get_cm($this->cmid);
        $context = module::instance($this->cmid);
        $view = snapshot::read($cm, $context, (int) $this->student->id)->open_view($locator);
        self::assertIsString($view);
        $mount = str_repeat('a5', 16);
        $args = [
            'page' => $locator, 'contentid' => (string) $first, 'viewnonce' => $view,
            'fields' => json_encode([[
                'ownerid' => (string) $this->ids['journal'],
                'nodeid' => (string) $this->ids['journal-input'],
                'stepid' => null, 'workversion' => 0, 'mount' => $mount, 'managedchoices' => [], 'freechoices' => [],
            ]], JSON_THROW_ON_ERROR),
        ];
        $result = $this->native_player_fragment('answer_editors', $args);
        $accepted = $this->profile_navigation_dom($result['html']);
        self::assertCount(1, $accepted->query("//*[@data-sl-answer-editors and @data-sl-page='$locator']"
            . "//*[@data-sl-editor-mount='$mount']"));
        self::assertStringContainsString($mount, $result['javascript']);
        self::assertStringContainsString('editor_tiny/', $result['javascript']);
        self::assertNotSame($first, $this->publish(2, 'editor-page.json'));
        $rows = $this->learning_rows();
        try {
            $result = $this->native_player_fragment('answer_editors', $args);
            self::assertStringNotContainsString($mount, $result['html'] . $result['javascript']);
            self::assertStringNotContainsString('editor_tiny/', $result['javascript']);
        } catch (moodle_exception $exception) {
            self::assertContains($exception->errorcode, ['lessonchanged', 'viewexpired']);
        }
        self::assertEquals($rows, $this->learning_rows());
    }

    /** Читает HTML и требования фрагмента Moodle с новым состоянием страницы на каждый запрос. */
    private function native_player_fragment(string $callback, array $args): array {
        global $PAGE, $OUTPUT;
        $arguments = [];
        foreach ($args as $name => $value) {
            $arguments[] = ['name' => $name, 'value' => $value];
        }
        $old = [$PAGE, $OUTPUT];
        $PAGE = new \moodle_page();
        $OUTPUT = new \core\output\bootstrap_renderer();
        try {
            return \core_external::get_fragment('mod_smoothlingua', $callback, module::instance($this->cmid)->id, $arguments);
        } finally {
            [$PAGE, $OUTPUT] = $old;
        }
    }

    /** Даже доверенные старые ключи не продлевают допуск после запрета права Moodle в данном CM. */
    public function test_fragment_rechecks_module_capability_before_export(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/smoothlingua/lib.php');
        $this->create_course_fixture();
        $this->publish(1);
        $this->assign_branches();
        $b = $this->prepare($this->route('beta'))['page'];
        $ctx = module::instance($this->cmid);
        $args = ['context' => $ctx, 'userid' => (string) get_admin()->id, 'role' => 'manager']
            + $this->fragment_args($this->pick($b, 'beta'));
        $role = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/smoothlingua:view', CAP_PROHIBIT, $role, $ctx->id);
        $this->setUser($this->student);
        self::assertFalse(has_capability('mod/smoothlingua:view', $ctx));
        $this->expectOutputString('');
        try {
            \mod_smoothlingua_output_fragment_managed_variant($args);
            self::fail('После запрета права фрагмент вернул содержимое.');
        } catch (require_login_exception | required_capability_exception $exception) {
            if ($exception instanceof require_login_exception) {
                self::assertSame('Activity is hidden', $exception->debuginfo);
            }
            self::assertStringNotContainsString('Body beta', $exception->getMessage());
        }
    }

    /** Ошибка аргумента, подменённый модуль или другая область останавливают выдачу фрагмента. */
    public function test_fragment_validates_context_route_and_target_before_read(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/smoothlingua/lib.php');
        $this->create_course_fixture();
        $this->publish(1);
        $this->assign_branches();
        $page = $this->prepare($this->route('beta'))['page'];
        $args = ['context' => module::instance($this->cmid)] + $this->fragment_args($this->pick($page, 'beta'));
        $this->setAdminUser();
        $other = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->setUser($this->student);
        $missing = $args;
        unset($missing['page']);
        $invalid = [$missing + ['pageid' => self::PAGEID]];
        foreach ([
            ['branch' => (string) $this->ids['alpha']], ['block' => '01'], ['branch' => (int) $args['branch']],
            ['keepkey' => strtoupper($args['keepkey'])], ['navkey' => ''], ['variant' => [$args['variant']]],
            ['assignment' => 'forged-grant'],
            ['context' => \core\context\course::instance($this->course->id)], ['context' => module::instance($other->cmid)],
        ] as $changes) {
            $invalid[] = $changes + $args;
        }
        foreach ($invalid as $input) {
            try {
                \mod_smoothlingua_output_fragment_managed_variant($input);
                self::fail('Ошибочные аргументы прошли границу фрагмента.');
            } catch (moodle_exception $exception) {
                self::assertStringNotContainsString('Body beta', $exception->getMessage());
            }
        }
    }
}
