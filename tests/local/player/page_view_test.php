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

use core\context\module;
use core\exception\moodle_exception;
use mod_smoothlingua\integration\assignment_provider;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\staging;
use mod_smoothlingua\local\import\deadline;
use mod_smoothlingua\local\import\json_document;
use mod_smoothlingua\local\import\lesson_reader;
use mod_smoothlingua\local\import\placement;
use mod_smoothlingua\local\import\publisher;
use mod_smoothlingua\local\import\schema_validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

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
    /** @var string ID сохраняется как точная последовательность декодированных байтов. */
    private const string PAGEID = " +/%2F &\0Лист\u{fffe}\u{ffff} ";

    /** @var string Дата сборки проверяемого источника. */
    private const string CREATED = '2026-01-03T00:00:00Z';

    /** @var \stdClass Курс с опубликованным уроком. */
    private \stdClass $course;

    /** @var \stdClass Зачисленный учащийся. */
    private \stdClass $student;

    /** @var int ID текущего элемента курса. */
    private int $cmid;

    /** @var int Стабильный ID урока во всех ревизиях. */
    private int $lessonid;

    /** @var list<string> Действующие назначения тестового пользователя по исходным ID ветвей. */
    private array $allowed = ['alpha', 'beta'];

    /** @var string Текущая персональная роль в том же назначении. */
    private string $role = 'reader';

    /** @var list<int> Следующие указатели для контролируемой смены во время чтения. */
    private array $replacements = [];

    /** @var list<int> Указатели при фактических вызовах тестового поставщика. */
    private array $observed = [];

    /** @var array<string,int> Стабильные ID нод опубликованного урока. */
    private array $ids;

    /** @return \Generator<string,array{array,?string,?string,array}> Уже разобранные значения GET. */
    public static function valid_routes(): \Generator {
        $hash = hash('sha256', 'other page');
        yield 'нет параметров' => [[], null, null, []];
        yield 'пустой исходный ID' => [['pageid' => ''], '', null, []];
        yield 'точный локатор' => [['page' => $hash], null, $hash, []];
        foreach (['0', 'Case/ё', $hash, self::PAGEID, "e\u{301}", 'é', '%2F', '+', ' '] as $id) {
            yield 'исходные байты ' . bin2hex($id) => [['pageid' => $id], $id, null, []];
        }
        parse_str('pageid=a+b%2Bc%252Fd', $query);
        yield 'без повторного URL-декодирования' => [$query, 'a b+c%2Fd', null, []];
        yield 'две пары в обратном порядке' => [
            ['variant' => '10.7,2.1', 'page' => $hash], null, $hash, [2 => 1, 10 => 7],
        ];
        yield 'максимальные числа' => [
            ['variant' => PHP_INT_MAX . '.' . PHP_INT_MAX], null, null, [PHP_INT_MAX => PHP_INT_MAX],
        ];
        yield 'лишние поля не устанавливают контекст' => [[
            'id' => '1', 'cmid' => '2', 'userid' => '3', 'role' => 'manager', 'assignment' => '4',
            'choices' => [3 => 4], 'block' => '3', 'branch' => '4', 'sourceid' => 'forged', 'locator' => $hash,
        ], null, null, []];
    }

    /** Проверяет имена и типы значений маршрута независимо от порядка ключей PHP-массива. */
    #[DataProvider('valid_routes')]
    public function test_parse_valid_route(array $query, ?string $id, ?string $locator, array $choices): void {
        $actual = page_view::parse_request($query);
        self::assertCount(3, $actual);
        self::assertSame($id, $actual['sourceid']);
        self::assertSame($locator, $actual['locator']);
        ksort($actual['choices'], SORT_NUMERIC);
        self::assertSame($choices, $actual['choices']);
    }

    /** @return \Generator<string,array{array}> Форма, длина, границы целого и недопустимые разделители. */
    public static function invalid_routes(): \Generator {
        $hash = str_repeat('a', 64);
        yield 'конкурирующие адреса' => [['pageid' => '', 'page' => $hash]];
        yield 'даже null означает наличие' => [['pageid' => null, 'page' => $hash]];
        foreach (['pageid', 'page', 'variant'] as $name) {
            foreach ([null, false, 1, ['secret'], (object) []] as $i => $value) {
                yield "$name не строка $i" => [[$name => $value]];
            }
        }
        foreach (['', str_repeat('0', 63), $hash . 'b', strtoupper($hash), substr($hash, 1) . 'g', $hash . "\n"] as $i => $bad) {
            yield "локатор $i" => [['page' => $bad]];
        }
        yield 'испорченный UTF-8' => [['pageid' => "secret\xc3("]];
        $max = (string) PHP_INT_MAX;
        $overflow = substr($max, 0, -1) . ((int) substr($max, -1) + 1);
        foreach (['', '1', '1.', '.1', '0.1', '1.0', '01.2', '2.01', '1:2', '1/2', '1-2', '1.2.3', '1..2',
                '+1.2', '1.-2', '１.2', '1.٢', '1.2 ', "1.2\n", '1.2,', ',1.2', '1.2,,3.4', '1.2;3.4',
                '1.2,1.3', '1.2,1.2', "$overflow.1", "1.$overflow", str_repeat('9', 90) . '.1'] as $i => $bad) {
            yield "выбор $i" => [['variant' => $bad]];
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
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['format' => 'topics']);
        $this->student = $generator->create_user();
        $generator->enrol_user($this->student->id, $this->course->id, 'student');
    }

    /** @return array Исходная нода с непосредственным текстом в формате Lesson 1.0. */
    private function node(string $id, string $type, string $text, string $role = 'body', array $children = []): array {
        $data = ['type' => 'text', 'role' => $role, 'value' => $text, 'answers' => [], 'hint' => ''];
        return [
            'id' => $id, 'type' => $type, 'flags' => (object) [], 'data' => $text === '' ? [] : [$data], 'nodes' => $children,
        ];
    }

    /** @return list<array> Различимые страницы, ветви, подписи и открытое общее содержимое. */
    private function pages(int $version): array {
        $scopechildren = [];
        foreach (['alpha', 'beta'] as $name) {
            $body = $this->node("body-$name", 'text', "Body $name v$version");
            $scopechildren[] = $this->node($name, 'variant', "Label $name", 'title', [$body]);
        }
        $scopechildren[] = $this->node('scope-common', 'text', "Common directions v$version");
        $pages = [
            ['id' => self::PAGEID, 'title' => "Current v$version", 'nodes' => [
                $this->node('shared', 'text', "Shared v$version"),
                $this->node('scope', 'variants', '', children: $scopechildren),
                $this->node('common-question', 'question', 'Shared question'),
            ]],
            ['id' => '', 'title' => "Navigation v$version", 'nodes' => [$this->node('practice', 'question', 'Question')]],
        ];
        $pages[] = ['id' => hash('sha256', self::PAGEID), 'title' => 'Literal locator', 'nodes' => []];
        return $pages;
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
                'lineCount' => 1, 'createdAt' => self::CREATED, 'pages' => $this->pages($version),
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
        publisher::switch_lesson($plan['id']);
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

    /** Привязывает двойник внешнего контракта только в процессе PHPUnit и только для этого теста. */
    private function use_provider(): void {
        $provider = new class implements assignment_provider {
            /** @var ?\Closure Поставщик данных текущего теста. */
            public static ?\Closure $answer = null;

            /** Передаёт фактические аргументы запроса границе теста. */
            public function assignments(array $context, array $scopes): array {
                return (self::$answer)($context, $scopes);
            }
        };
        $classname = 'mod_page\\smoothlingua\\assignment_provider';
        if (!class_exists($classname, false)) {
            class_alias($provider::class, $classname);
        }
        self::assertInstanceOf($classname, $provider);
        $provider::$answer = $this->assignment_answer(...);
        set_config('assignmentsprovider', 'mod_page', 'mod_smoothlingua');
    }

    /** Освобождает данные теста, пока Moodle сбрасывает конфигурацию между сценариями. */
    protected function tearDown(): void {
        if (class_exists('mod_page\\smoothlingua\\assignment_provider', false)) {
            \mod_page\smoothlingua\assignment_provider::$answer = null;
        }
        parent::tearDown();
    }

    /** Возвращает текущие назначения зачисленного пользователя в его опубликованной области. */
    private function assignment_answer(array $context, array $scopes): array {
        global $DB;
        $condition = ['id' => $this->lessonid];
        $this->observed[] = (int) $DB->get_field('smoothlingua_lesson', 'currentcontentid', $condition, MUST_EXIST);
        if ($this->replacements !== []) {
            $DB->set_field('smoothlingua_lesson', 'currentcontentid', array_shift($this->replacements), $condition);
        }
        self::assertSame((int) $this->student->id, $context['userid']);
        self::assertSame((int) $this->course->id, $context['courseid']);
        self::assertSame($this->cmid, $context['cmid']);
        self::assertSame($this->lessonid, $context['lessonid']);
        $tuples = array_intersect_key($context, array_flip(['courseid', 'cmid', 'lessonid', 'userid']));
        $decisions = [];
        foreach ($scopes as $scope) {
            $assignments = [];
            foreach ($scope['branches'] as $branch) {
                if (in_array($branch['sourceid'], $this->allowed, true)) {
                    $assignments[] = $tuples + [
                        'id' => 'grant-' . $branch['sourceid'], 'scopeid' => $scope['nodeid'], 'branchid' => $branch['nodeid'],
                        'groupid' => null, 'mode' => 'individual', 'role' => $this->role,
                        'members' => [['userid' => $context['userid'], 'nickname' => 'Private provider nickname']],
                    ];
                }
            }
            $decisions[$scope['nodeid']] = $tuples + [
                'scopeid' => $scope['nodeid'], 'scopesourceid' => $scope['sourceid'],
                'state' => $assignments === [] ? 'waiting' : 'assigned',
                'branches' => array_column($assignments, 'branchid'), 'assignments' => $assignments,
            ];
        }
        return $decisions;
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
        $this->use_provider();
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

        $this->role = 'speaker';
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
        $this->use_provider();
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
        $this->use_provider();
        $b = $this->prepare($this->route('beta'))['page'];
        $pick = $this->pick($b, 'beta');
        $this->allowed = ['alpha'];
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

        $this->allowed = ['alpha', 'beta'];
        $pick['keepkey'] = str_repeat('0', 64);
        $refresh = $this->prepare($this->route('beta'), $pick)['managed'];
        self::assertSame('refresh', $refresh['outcome']);
        self::assertNull($refresh['branch']);
        self::assertNull($refresh['branchkey']);
        try {
            $this->allowed = ['alpha'];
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
        $this->use_provider();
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
                    $this->prepare($query);
                    self::fail('Вторая смена указателя не завершила запрос.');
                } catch (moodle_exception $exception) {
                    self::assertSame('lessonchanged', $exception->errorcode);
                    self::assertStringNotContainsString('Body beta', $exception->getMessage());
                }
            } else {
                $accepted = $this->prepare($query);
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
        $this->use_provider();
        $previous = $this->prepare($this->route('beta'))['page'];
        $args = $this->fragment_args($this->pick($previous, 'beta'));
        $args += ['userid' => (string) get_admin()->id, 'role' => 'manager', 'assignment' => 'forged-grant', 'cmid' => '1'];
        if ($outcome === 'denied') {
            $this->allowed = ['alpha'];
        } else if ($outcome === 'refresh') {
            $args['keepkey'] = str_repeat('0', 64);
        } else if ($outcome === 'navigation') {
            $args['navkey'] = str_repeat('0', 64);
        }
        $arguments = [];
        foreach ($args as $name => $value) {
            $arguments[] = ['name' => $name, 'value' => $value];
        }
        $before = count($this->observed);
        $rows = $this->learning_rows();
        $events = $this->redirectEvents();
        $result = \core_external::get_fragment('mod_smoothlingua', 'managed_variant', module::instance($this->cmid)->id, $arguments);
        self::assertGreaterThan($before, count($this->observed));
        self::assertIsString($result['javascript']);
        $html = $result['html'];
        self::assertIsString($html);
        self::assertNotSame('', trim($html));
        $response = $html . $result['javascript'];
        foreach (['Shared v1', 'Body alpha v1', 'grant-beta', 'forged-grant', 'Private provider nickname'] as $hidden) {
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
        $this->use_provider();
        $b = $this->prepare($this->route('beta'))['page'];
        $ctx = module::instance($this->cmid);
        $args = ['context' => $ctx, 'userid' => (string) get_admin()->id, 'role' => 'manager']
            + $this->fragment_args($this->pick($b, 'beta'));
        $role = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/smoothlingua:view', CAP_PROHIBIT, $role, $ctx->id);
        $this->setUser($this->student);
        $before = count($this->observed);
        try {
            \mod_smoothlingua_output_fragment_managed_variant($args);
            self::fail('После запрета права фрагмент вернул содержимое.');
        } catch (\core\exception\required_capability_exception $exception) {
            self::assertStringNotContainsString('Body beta', $exception->getMessage());
        }
        self::assertSame($before, count($this->observed));
    }

    /** Ошибка аргумента, подменённый модуль или другая область останавливают чтение до обращения к поставщику. */
    public function test_fragment_validates_context_route_and_target_before_read(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/smoothlingua/lib.php');
        $this->create_course_fixture();
        $this->publish(1);
        $this->use_provider();
        $page = $this->prepare($this->route('beta'))['page'];
        $args = ['context' => module::instance($this->cmid)] + $this->fragment_args($this->pick($page, 'beta'));
        $this->setAdminUser();
        $other = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->setUser($this->student);
        $before = count($this->observed);
        $missing = $args;
        unset($missing['page']);
        $invalid = [$missing + ['pageid' => self::PAGEID]];
        foreach ([
            ['branch' => (string) $this->ids['alpha']], ['block' => '01'], ['branch' => (int) $args['branch']],
            ['keepkey' => strtoupper($args['keepkey'])], ['navkey' => ''], ['variant' => [$args['variant']]],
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
        self::assertSame($before, count($this->observed));
    }
}
