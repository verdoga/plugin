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
    private function publish(int $version): int {
        global $DB;
        $this->setAdminUser();
        $plan = $this->plan($version);
        $document = [
            'formatVersion' => '1.0', 'document' => [
                'id' => 'Lesson', 'version' => $version, 'title' => $plan['title'], 'subtitle' => null,
                'lineCount' => 1, 'createdAt' => self::CREATED, 'pages' => fixture_data::json("phpunit/player/pages-v$version.json", false),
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

    /** Сохраняет выбранные составы через форму штатной настройки Moodle. */
    private function assign_branches(array $branches = ['alpha', 'beta'], bool $swaproles = false): void {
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
        foreach ($groups as $branch => $group) {
            $this->choose_pair_role($bindings[$group], $this->ids[$branch]);
        }
        $this->setUser($this->student);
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
        self::assertTrue($after['managed']['navchanged']);
        self::assertNotSame($afterrole['navkey'], $after['managed']['navkey']);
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

    /** Собирает аргументы в тех же строковых типах, которые передаёт Moodle Fragment API. */
    private function fragment_args(array $pick): array {
        return $this->route('beta') + [
            'block' => (string) $pick['block'], 'branch' => (string) $pick['branch'],
            'keepkey' => $pick['keepkey'], 'navkey' => $pick['navkey'],
        ];
    }

    /** @return array<string,array{string}> Достижимые ответы нативного чтения. */
    public static function fragment_outcomes(): array {
        return [['selected'], ['navigation'], ['denied'], ['refresh']];
    }

    /** Чтение через настоящий core_get_fragment не экспортирует устаревшие панели и серверные назначения. */
    #[DataProvider('fragment_outcomes')]
    public function test_native_fragment_exports_only_fresh_authorised_range(string $outcome): void {
        global $CFG;
        require_once($CFG->dirroot . '/lib/external/externallib.php');
        $this->create_course_fixture();
        $this->publish(1);
        $this->assign_branches();
        $previous = $this->prepare($this->route('beta'))['page'];
        $args = $this->fragment_args($this->pick($previous, 'beta'));
        $args += ['userid' => (string) get_admin()->id, 'role' => 'manager', 'cmid' => '1'];
        if ($outcome === 'denied') {
            $this->assign_branches(['alpha']);
        } else if ($outcome === 'refresh') {
            $args['keepkey'] = str_repeat('0', 64);
        } else if ($outcome === 'navigation') {
            $args['navkey'] = str_repeat('0', 64);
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
        if ($outcome === 'selected' || $outcome === 'navigation') {
            self::assertStringContainsString('Body beta v1', $html);
            self::assertStringContainsString('Label beta', $html);
        } else {
            self::assertStringNotContainsString('Body beta v1', $response);
            self::assertStringNotContainsString('Label beta', $response);
        }
        if ($outcome === 'navigation') {
            self::assertStringContainsString('<select', $html);
            self::assertStringContainsString('aria-current="page"', $html);
            self::assertStringContainsString('Navigation v1', $html);
        } else {
            self::assertStringNotContainsString('Navigation v1', $html);
        }
        self::assertEquals($rows, $this->learning_rows());
        foreach ($events->get_events() as $event) {
            self::assertNotInstanceOf(\mod_smoothlingua\event\course_module_viewed::class, $event);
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
