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

use Behat\Gherkin\Node\PyStringNode;
use Behat\Gherkin\Node\TableNode;
use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use mod_smoothlingua\local\import\choices;
use mod_smoothlingua\local\import\deadline;
use mod_smoothlingua\local\import\submissions;
use mod_smoothlingua\local\import\worker;

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Публикует учебные примеры и наблюдает за работой учащегося в Moodle.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua extends behat_base {
    /** @var array<string, stdClass> Публикации текущего сценария по имени элемента курса. */
    private array $lessons = [];

    /** @var array<string, array> Содержимое учебных таблиц перед чтением. */
    private array $snapshots = [];

    /** @var array Контракт единственного стендового поставщика для текущего сценария. */
    private array $provider = [];

    /** @var array Исходные назначения до административного изменения. */
    private array $initialprovider = [];

    /** @var array<string, mixed> Ссылки, показанные обучающемуся штатной страницей. */
    private array $bookmarks = [];

    /** @var string|null Точный адрес дорожки, выбранной для проверки пропажи файла. */
    private ?string $subtitleurl = null;

    /** @var array{handle:string,url:string}|null Окно с исходным документом урока перед открытием карточки. */
    private ?array $lessonwindow = null;

    /** Проверяет наблюдение даже при отключённой директиве zend.assertions. */
    private function check(bool $valid, string $message): void {
        if (!$valid) {
            throw new RuntimeException($message);
        }
    }

    /** Проверяет, что запись выполняется только в выбранной базе Behat. */
    private function fixture_site(): void {
        global $CFG;
        $this->check(defined('BEHAT_TEST') && !empty($CFG->behat_prefix) && $CFG->prefix === $CFG->behat_prefix
            && $CFG->wwwroot === $CFG->behat_wwwroot, 'An initialised Moodle Behat site is required.');
    }

    /** Создаёт собственное текстовое данное по Lesson.schema.json. */
    private function datum(string $role, string $value, string $hint = ''): array {
        return ['type' => 'text', 'role' => $role, 'value' => $value, 'answers' => [], 'hint' => $hint];
    }

    /** Формирует ноду исходной схемы, сохраняя различие пустого объекта и массива. */
    private function node(string $id, string $type, array $data = [], array $nodes = [], array $flags = []): array {
        return ['id' => $id, 'type' => $type, 'flags' => (object) $flags, 'data' => $data, 'nodes' => $nodes];
    }

    /** Наименованная нода с авторским заголовком. */
    private function titled(string $id, string $type, string $title, array $nodes = [], array $flags = []): array {
        return $this->node($id, $type, [$this->datum('title', $title)], $nodes, $flags);
    }

    /** Самостоятельная нода с собственным телом. */
    private function body(string $id, string $type, string $text): array {
        return $this->node($id, $type, [$this->datum('body', $text)]);
    }

    /** Коллекция с самостоятельными подсказками элементов в исходном порядке. */
    private function collection(string $role, array $values, array $hints = []): array {
        $elementrole = ['options' => 'option', 'items' => 'item', 'positions' => 'position'][$role];
        $items = [];
        foreach ($values as $index => $value) {
            $items[] = $this->datum($elementrole, $value, $hints[$index] ?? '');
        }
        return ['type' => 'collection', 'role' => $role, 'value' => $items, 'answers' => [], 'hint' => ''];
    }

    /** Вложение без зависимости от внешнего сервера или пользовательских файлов. */
    private function media(string $role, string $name, string $mime, string $bytes, string $hint = ''): array {
        return ['type' => 'media', 'role' => $role, 'value' => [
            'fileName' => $name, 'mimeType' => $mime, 'content' => base64_encode($bytes),
        ], 'answers' => [], 'hint' => $hint];
    }

    /** Создаёт страницу с явным исходным идентификатором. */
    private function page(string $id, ?string $title, array $nodes): array {
        return compact('id', 'title', 'nodes');
    }

    /** Прогоняет только активные порции своего задания через штатный исполнитель импортёра. */
    private function finish_import(int $jobid, int $courseid, int $userid): void {
        global $DB;
        for ($count = 0; $count < 5000; $count++) {
            $job = $DB->get_record('smoothlingua_import', ['id' => $jobid], '*', MUST_EXIST);
            if ($job->status === 'done') {
                $this->check((bool) $job->timecleaned, 'Import cleanup did not finish.');
                return;
            }
            if ($job->status === 'awaitingchoice' && $job->pendingaction === 'root') {
                $section = $DB->get_field('course_sections', 'id', ['course' => $courseid, 'section' => 0], MUST_EXIST);
                $accepted = choices::submit($jobid, $userid, (int) $job->choiceversion, ['type' => 'root', 'sectionid' => (int) $section]);
                $this->check($accepted === 'accepted', 'The importer rejected the course section.');
                continue;
            }
            $this->check(in_array($job->status, ['queued', 'running'], true),
                'Unexpected import state: ' . $job->status . ' ' . $job->phase . ' ' . $job->errorcode);
            $piece = $DB->get_record('smoothlingua_imp_piece', ['id' => $job->activepieceid, 'importid' => $jobid], '*', MUST_EXIST);
            $taskid = (int) $piece->taskid;
            $this->check($DB->record_exists('task_adhoc', ['id' => $taskid, 'classname' => '\mod_smoothlingua\task\process_import_piece']),
                'The active import piece has no native queued task.');
            worker::run((int) $piece->id, $taskid, hrtime(true) + deadline::profile()['maxfreshworkns'] + 500000000);
            $active = $DB->get_field('smoothlingua_import', 'activepieceid', ['id' => $jobid], MUST_EXIST);
            if ((int) $active === (int) $piece->id) {
                $newtask = $DB->get_field('smoothlingua_imp_piece', 'taskid', ['id' => $piece->id], MUST_EXIST);
                $this->check((int) $newtask !== $taskid, 'Import piece did not reach a checkpoint: ' . $piece->phase);
            }
            \core\task\manager::delete_adhoc_task($taskid);
        }
        throw new RuntimeException('The synthetic import exceeded its checkpoint limit.');
    }

    /** Упаковывает один документ штатного manifest/lesson формата в черновую область. */
    private function submit_document(stdClass $course, array $doc, int $userid): int {
        $info = $doc;
        unset($info['pages']);
        $manifest = ['formatVersion' => '1.0', 'createdAt' => $doc['createdAt'], 'course' => [
            'title' => $course->fullname, 'sections' => [], 'lessons' => [$info + ['fileName' => 'l001.json', 'order' => null]],
        ]];
        $draft = file_get_unused_draft_itemid();
        $packer = get_file_packer('application/zip');
        $file = $packer->archive_to_storage([
            'manifest.json' => [json_encode($manifest, JSON_THROW_ON_ERROR)],
            'l001.json' => [json_encode(['formatVersion' => '1.0', 'document' => $doc], JSON_THROW_ON_ERROR)],
        ], \core\context\user::instance($userid)->id, 'user', 'draft', $draft, '/', 'fixture.zip', $userid);
        $this->check($file instanceof stored_file, 'The fixture package could not be created.');
        return submissions::accept($userid, $draft);
    }

    /** Публикует новую версию. Формат singleactivity включается после импорта, который принимает только topics. */
    private function publish(string $name, string $shortcourse, string $id, string $title, array $pages, ?string $subtitle = null): void {
        global $CFG, $DB, $USER;
        $this->fixture_site();
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/filelib.php');
        $course = $DB->get_record('course', ['shortname' => $shortcourse], '*', MUST_EXIST);
        $version = ($this->lessons[$name]->version ?? 0) + 1;
        $doc = ['id' => $id, 'version' => $version, 'title' => $title, 'subtitle' => $subtitle, 'lineCount' => 1,
            'createdAt' => '2026-01-01T00:00:00Z', 'pages' => $pages];
        $original = $USER;
        $admin = get_admin();
        \core\session\manager::set_user($admin);
        try {
            if ($course->format === 'singleactivity') {
                update_course((object) ['id' => $course->id, 'format' => 'topics']);
            }
            $job = $this->submit_document($course, $doc, (int) $admin->id);
            $this->finish_import($job, (int) $course->id, (int) $admin->id);
            $plan = $DB->get_record('smoothlingua_imp_lesson', ['importid' => $job], '*', MUST_EXIST);
            $cm = get_coursemodule_from_id('smoothlingua', $plan->cmid, $course->id, false, MUST_EXIST);
            $DB->set_field('smoothlingua', 'name', $name, ['id' => $cm->instance, 'course' => $course->id]);
            set_coursemodule_idnumber((int) $cm->id, $id);
            $this->lessons[$name] = (object) ['cmid' => (int) $cm->id, 'lessonid' => (int) $plan->lessonid,
                'courseid' => (int) $course->id, 'version' => $version, 'shortcourse' => $shortcourse, 'doc' => $doc];
        } finally {
            if ($course->format === 'singleactivity') {
                update_course((object) ['id' => $course->id, 'format' => 'singleactivity', 'activitytype' => 'smoothlingua']);
            }
            \core\session\manager::set_user($original);
        }
        rebuild_course_cache((int) $course->id, true);
    }

    /** Включает оба вида проверки независимо от статусов конкретной попытки. */
    private function enable_reviews(int $courseid): void {
        global $DB;
        $row = $DB->get_record('smoothlingua_coursecfg', ['courseid' => $courseid]);
        $fields = ['courseid' => $courseid, 'peerreviewenabled' => 1, 'teacherreviewenabled' => 1];
        if ($row === false) {
            $DB->insert_record('smoothlingua_coursecfg', $fields);
        } else {
            $DB->update_record('smoothlingua_coursecfg', ['id' => $row->id] + $fields);
        }
    }

    /**
     * @Given /^the SmoothLingua navigation lesson with title "([^"]*)" is published as "([^"]+)" in course "([^"]+)"$/
     */
    public function navigation_lesson(string $title, string $name, string $course): void {
        $step = $this->titled('step-one', 'step', 'Step one', [
            $this->node('positions', 'ordering', [$this->collection('items', ['Birch', 'Oak'])]),
            $this->body('leaf-margins', 'hint', 'Look at the leaf margins.'),
        ]);
        $first = [
            $this->body('note', 'note', 'A note before practice.'),
            $this->titled('oak', 'task', 'Exercise Oak', [
                $step, $this->titled('step-two', 'step', 'Step two', [$this->body('second-leaf', 'text', 'Look for a second leaf.')]),
                $this->body('oak-question', 'question', 'Which leaf?'),
            ], ['stepped' => true]),
            $this->body('between', 'text', 'Between the exercises.'),
            $this->titled('ash', 'task', 'Exercise Ash', [$this->node('ash-choice', 'singleChoice', [
                $this->collection('options', ['Ash', 'Oak']),
            ], [], ['checkable' => true])]),
            $this->body('after', 'text', 'After both exercises.'),
        ];
        $routes = [];
        foreach (['East', 'West', 'North'] as $label) {
            $side = strtolower($label);
            $routes[] = $this->titled($side, 'variant', $label, [$this->body($side . '-walk', 'text', "Walk $side.")]);
        }
        $pages = [
            $this->page('birch', 'Page Birch', $first),
            $this->page('Birch +/%2B', null, [$this->titled('elm', 'task', 'Exercise Elm', [$this->body('elm-question', 'question', 'Which tree?')])]),
            $this->page('zero', '0', [$this->body('theory', 'text', 'Only theory on this page.')]),
            $this->page('quiet', 'Quiet page', []),
            $this->page('routes', 'Routes', [$this->node('routes-variants', 'variants', [], $routes)]),
        ];
        $this->publish($name, $course, 'maple', $title === '' ? $name : $title, $pages, 'Under the canopy');
        if ($title === '') {
            // Манифест требует непустой title. Пустое поле поддерживает сама историческая таблица публикации.
            global $DB;
            $lessonid = $this->lessons[$name]->lessonid;
            $contentid = $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $lessonid], MUST_EXIST);
            $DB->set_field('smoothlingua_content', 'title', '', ['id' => $contentid, 'lessonid' => $lessonid]);
        }
        $this->enable_reviews($this->lessons[$name]->courseid);
    }

    /**
     * @When /^I open "([^"]+)" with the SmoothLingua page query "([^"]+)"$/
     */
    public function visit_page(string $name, string $query): void {
        $url = new moodle_url('/mod/smoothlingua/view.php', ['id' => $this->lessons[$name]->cmid]);
        $this->getSession()->visit($url->out(false) . '&' . $query);
    }

    /** Возвращает исходный идентификатор ноды только внутри данного урока. */
    private function nodeid(string $name, string $sourceid): int {
        global $DB;
        return (int) $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $this->lessons[$name]->lessonid, 'sourcekey' => hash('sha256', $sourceid),
        ], MUST_EXIST);
    }

    /** Принятая либо черновая попытка прежнего формата. */
    private function attempt(string $name, string $owner, string $username, int $number, bool $submitted, array $flags = []): int {
        global $DB;
        $this->fixture_site();
        $now = 1700000000 + $number;
        $userid = $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        return (int) $DB->insert_record('smoothlingua_attempt', $flags + [
            'nodeid' => $this->nodeid($name, $owner), 'userid' => $userid, 'attemptno' => $number,
            'timesubmitted' => $submitted ? $now : null, 'timecreated' => $now, 'timemodified' => $now,
        ]);
    }

    /**
     * @Given /^the following SmoothLingua exercise attempts exist in "([^"]+)":$/
     */
    public function attempts(string $name, TableNode $table): void {
        foreach ($table->getHash() as $row) {
            $attempt = $this->attempt($name, $row['exercise'], $row['username'], 1, true, [
                'iscomplete' => (int) $row['completed'], 'ispeerreviewed' => (int) $row['peerreviewed'],
                'isteacherreviewed' => (int) $row['teacherreviewed'],
            ]);
            if (in_array($row['exercise'], ['oak', 'elm'], true)) {
                $response = $this->response($name, $row['exercise'] . '-question', $attempt, 'question', null, null);
                $this->value($response, 1, ['textvalue' => 'A recorded leaf observation.']);
            }
        }
    }

    /** Детерминированный снимок изолированной базы включает исходные значения строк, оценки и completion. */
    private function learning_rows(): array {
        global $DB;
        $this->fixture_site();
        $result = [];
        foreach (['smoothlingua_attempt', 'smoothlingua_response', 'smoothlingua_responsevalue', 'smoothlingua_speaking',
                'smoothlingua_coursecfg', 'course_modules_completion', 'course_completions', 'course_completion_crit_compl',
                'grade_items', 'grade_grades'] as $table) {
            $result[$table] = $DB->get_records($table, null, 'id');
        }
        return $result;
    }

    /**
     * @Given /^I record the SmoothLingua learning state in "([^"]+)"$/
     */
    public function record_state(string $name): void {
        $this->snapshots[$name] = $this->learning_rows();
    }

    /**
     * @Then /^the SmoothLingua learning state in "([^"]+)" should match the recorded state$/
     */
    public function compare_state(string $name): void {
        $this->check(isset($this->snapshots[$name]) && $this->snapshots[$name] == $this->learning_rows(), 'Learning rows changed.');
    }

    /** Считывает действительные узлы дерева доступности Chromium через драйвер Behat. */
    private function accessible_nodes(): array {
        $driver = new ChromeDevToolsDriver($this->getSession()->getDriver()->getWebDriver());
        return $driver->execute('Accessibility.getFullAXTree')['nodes'];
    }

    /**
     * @Then /^the browser accessibility tree should expose the heading "([^"]+)" at level "(\d+)"$/
     */
    public function heading(string $name, string $level): void {
        foreach ($this->accessible_nodes() as $node) {
            if (!empty($node['ignored']) || ($node['role']['value'] ?? null) !== 'heading' || ($node['name']['value'] ?? null) !== $name) {
                continue;
            }
            foreach ($node['properties'] as $property) {
                if ($property['name'] === 'level' && (int) $property['value']['value'] === (int) $level) {
                    return;
                }
            }
        }
        throw new RuntimeException("Heading '$name' at level $level is absent from the accessibility tree.");
    }

    /**
     * @Then /^the browser accessibility tree should omit the heading "([^"]+)"$/
     */
    public function no_heading(string $name): void {
        $nodes = $this->accessible_nodes();
        $this->check($nodes !== [], 'Chromium returned an empty accessibility tree.');
        foreach ($nodes as $node) {
            $exposed = empty($node['ignored']) && ($node['role']['value'] ?? null) === 'heading';
            $this->check(!$exposed || ($node['name']['value'] ?? null) !== $name, "Unexpected accessible heading '$name'.");
        }
    }

    /**
     * @Given /^the SmoothLingua widget lesson is published as "([^"]+)" in course "([^"]+)"$/
     */
    public function widget_lesson(string $name, string $course): void {
        $sounds = "1. (day) J, _____{H}, A, K\n2. (hi) I, _____{Y}\n3. (we) T, _____{C}, B, D, E, G, P, V\n"
            . "4. (ten) N, L, _____{F}{Z}, M, S, X, _____{Z}{F}\n5. (car) _____{R}\n6. (no) _____{O}";
        $question = $this->body('field-question', 'question', 'What grows here?');
        $single = $this->node('single', 'singleChoice', [$this->datum('instruction', 'Pick one'),
            $this->collection('options', ['Oak', 'Ash', 'Ash'], ['Oak clue', 'First ash', 'Second ash'])]);
        $multiple = $this->node('multiple', 'multipleChoice', [$this->datum('instruction', 'More than one'),
            $this->collection('options', ['Leaf', 'Leaf', 'Fruit'], ['Leaf clue', 'Leaf clue', 'Fruit clue'])]);
        $matching = $this->node('match', 'matching', [$this->collection('items', ['Upper branch', 'Lower branch', 'Last branch']),
            $this->collection('options', ['Green', 'Gold'], ['Green clue', 'Gold clue'])]);
        $file = $this->media('body', 'sample.txt', 'text/plain', 'sample', 'media hint');
        $file['answers'] = ['media-key'];
        $tasks = [
            $this->titled('sound', 'task', 'Sound practice', [$this->body('u7in-n053', 'multifill', $sounds)]),
            $this->titled('journal', 'task', 'Journal', [$this->node('journal-input', 'multifill', [
                $this->datum('body', "\nFirst _____\n", 'Journal hint'), $this->datum('body', 'Last line'),
            ]), $this->body('journal-note', 'text', 'Notes after the journal')]),
            $this->titled('fieldwork', 'task', 'Fieldwork', [$question, $single, $multiple, $matching]),
            $this->titled('numbered', 'task', 'Numbered places', [$this->node('numbered-order', 'ordering', [
                $this->collection('items', ['Oak', 'Ash', 'Elm']),
            ])]),
            $this->titled('named', 'task', 'Named groups', [$this->node('named-order', 'ordering', [
                $this->collection('items', ['Leaf', 'Leaf'], ['First leaf clue', 'Second leaf clue']),
                $this->collection('positions', ['2', '1'], ['First group clue', 'Second group clue']),
            ])]),
            $this->titled('attached', 'task', 'Attached worksheet', [$this->node('sheet', 'multifill', [
                $this->datum('body', '_____{first} / _____{second}'), $file,
            ]), $this->node('guide', 'text', [$this->datum('title', 'Field guide'), $this->datum('body', 'Field guide contents.')]),
                $this->body('sheet-key', 'answerKey', 'Closed key marker')]),
            $this->titled('recorded-sounds', 'task', 'Recorded sounds', [
                $this->body('recorded-sounds-input', 'multifill', '_____{one} _____{two} _____{three}'),
            ]),
            $this->titled('recorded-check', 'task', 'Recorded check', [$this->node('recorded-check-input', 'multipleChoice', [
                $this->collection('options', ['Leaf', 'Leaf']),
            ])]),
            $this->titled('recorded-group', 'task', 'Recorded group', [$this->node('recorded-group-input', 'ordering', [
                $this->collection('items', ['Seed', 'Seed']), $this->collection('positions', ['2', '1']),
            ])]),
        ];
        foreach (['Manual report', 'Unknown report'] as $label) {
            $id = $this->slug($label);
            $tasks[] = $this->titled($id, 'task', $label, [$this->body($id . '-input', 'question', $label . ' response')]);
        }
        $variants = [];
        foreach (['Grove', 'Brook'] as $label) {
            $id = strtolower($label);
            $variants[] = $this->titled($id, 'variant', $label, [
                $this->titled($id . '-notes', 'task', $label . ' notes', [$this->body($id . '-input', 'question', $label . ' question')]),
            ]);
        }
        $tasks[] = $this->node('paths', 'variants', [], $variants);
        $this->publish($name, $course, 'widgetlab', $name, [$this->page('field', 'Field notebook', $tasks)]);
    }

    /** Переводит метки фиксированного английского корпуса в исходные ключи. */
    private function slug(string $label): string {
        return str_replace(' ', '-', strtolower($label));
    }

    /** Сохраняет подтверждённый или черновой ответ прежней схемы во время подготовки. */
    private function response(string $name, string $sourceid, int $attempt, string $kind, ?int $correct, ?int $total): int {
        global $DB;
        $now = 1700000100;
        return (int) $DB->insert_record('smoothlingua_response', ['attemptid' => $attempt, 'nodeid' => $this->nodeid($name, $sourceid),
            'inputkind' => $kind, 'correctunits' => $correct, 'totalunits' => $total,
            'timechecked' => $total === null ? null : $now, 'timecreated' => $now, 'timemodified' => $now]);
    }

    /** Вставляет отдельную исходную позицию прежнего ответа, включая разрывы в номерах. */
    private function value(int $response, int $index, array $fields): void {
        global $DB;
        $DB->insert_record('smoothlingua_responsevalue', $fields + ['responseid' => $response, 'sortindex' => $index - 1, 'inputindex' => $index]);
    }

    /**
     * @Given /^the SmoothLingua widget lesson "([^"]+)" has these recorded responses:$/
     */
    public function recorded_responses(string $name, TableNode $table): void {
        $responses = [];
        foreach ($table->getHash() as $row) {
            $owner = $this->slug($row['exercise']);
            $number = ['older accepted' => 1, 'last accepted' => 2, 'newer draft' => 3][$row['attempt']];
            $key = $owner . '/' . $row['learner'] . '/' . $number;
            if (!isset($responses[$key])) {
                $attempt = $this->attempt($name, $owner, $row['learner'], $number, $number !== 3, ['iscomplete' => (int) $row['completed']]);
                $responses[$key] = $this->response($name, $owner . '-input', $attempt, $owner === 'recorded-sounds' ? 'multifill' : 'question',
                    $row['correct'] === 'NULL' ? null : (int) $row['correct'], $row['total'] === 'NULL' ? null : (int) $row['total']);
            }
            $this->value($responses[$key], (int) $row['input'], ['textvalue' => $row['text'],
                'iscorrect' => ['true' => 1, 'false' => 0, 'NULL' => null][$row['mark']]]);
        }
    }

    /**
     * @Given /^the SmoothLingua widget lesson "([^"]+)" has these accepted choices and placements for "([^"]+)":$/
     */
    public function recorded_choices(string $name, string $username, TableNode $table): void {
        foreach ($table->getHash() as $row) {
            $owner = $this->slug($row['exercise']);
            $attempt = $this->attempt($name, $owner, $username, 1, true);
            $response = $this->response($name, $owner . '-input', $attempt, $row['type'],
                $row['correct'] === 'NULL' ? null : (int) $row['correct'], $row['total'] === 'NULL' ? null : (int) $row['total']);
            $this->value($response, (int) $row['input'], ['choiceindex' => (int) $row['choice'], 'placeindex' => $row['place'] === '' ? null : (int) $row['place'],
                'itemlabel' => $row['itemlabel'] === '' ? null : $row['itemlabel'], 'choicelabel' => $row['choicelabel'],
                'iscorrect' => $row['mark'] === 'NULL' ? null : (int) ($row['mark'] === 'true')]);
        }
    }

    /** Импортирует следующую версию с теми же устойчивыми идентификаторами. */
    private function republish(string $name, array $tasks): void {
        $lesson = $this->lessons[$name];
        $this->publish($name, $lesson->shortcourse, $lesson->doc['id'], $lesson->doc['title'], [$this->page('field', 'Field notebook', $tasks)]);
    }

    /**
     * @Given /^the SmoothLingua widget lesson "([^"]+)" is republished from "(textarea|inline)" to "(textarea|inline)" for "([^"]+)" with one accepted answer "([^"]+)" at input "(\d+)"$/
     */
    public function change_mode(string $name, string $before, string $after, string $title, string $answer, string $index): void {
        $this->check($before !== $after, 'Expected a change of input mode.');
        foreach ([$before, $after] as $i => $mode) {
            $node = $this->body('changing-input', 'multifill', $mode === 'inline' ? 'First _____{seed}' : 'Observation _____');
            $this->republish($name, [$this->titled('changing', 'task', $title, [$node])]);
            if ($i === 0) {
                $attempt = $this->attempt($name, 'changing', 'robin', 1, true);
                $this->value($this->response($name, 'changing-input', $attempt, 'multifill', null, null), (int) $index, ['textvalue' => $answer]);
            }
        }
    }

    /**
     * @Given /^the SmoothLingua widget lesson "([^"]+)" moves a previously recorded question from "([^"]+)" to "([^"]+)" for "([^"]+)"$/
     */
    public function move_question(string $name, string $before, string $after, string $username): void {
        $question = $this->body('moved-input', 'question', 'Notebook question');
        $this->republish($name, [$this->titled('old-home', 'task', $before, [$question]), $this->titled('new-home', 'task', $after)]);
        $attempt = $this->attempt($name, 'old-home', $username, 1, true, ['iscomplete' => 1]);
        $this->value($this->response($name, 'moved-input', $attempt, 'question', null, null), 1, ['textvalue' => 'Old notebook entry']);
        $this->republish($name, [$this->titled('old-home', 'task', $before), $this->titled('new-home', 'task', $after,
            [$question, $this->body('new-key', 'answerKey', "New owner's closed answer")])]);
    }

    /** Выполняет наблюдение в пределах элемента, выбранного семантическим заголовком упражнения. */
    private function exercise_js(string $title, string $body, array $args = []): mixed {
        $name = json_encode($title, JSON_THROW_ON_ERROR);
        $values = json_encode($args, JSON_THROW_ON_ERROR);
        return $this->evaluate_script("(function(args) {
            const toggle = [...document.querySelectorAll('[data-sl-entry=exercise] button')].find(b =>
                b.textContent.trim() === $name || b.getAttribute('aria-label') === $name);
            if (!toggle) throw Error('Exercise heading missing: ' + $name);
            const el = toggle.closest('[data-sl-entry=exercise]');
            const inputs = [...el.querySelectorAll('input[type=text],textarea')];
            $body
        })($values)");
    }

    /**
     * @Then /^the SmoothLingua native textarea in "([^"]+)" should contain exactly:$/
     */
    public function textarea(string $title, PyStringNode $expected): void {
        $result = $this->exercise_js($title, "return [...el.querySelectorAll('textarea')].map(e => e.value);");
        $this->check($result === [(string) $expected], "Unexpected textarea value in $title: " . json_encode(['expected' => (string) $expected, 'observed' => $result], JSON_THROW_ON_ERROR));
    }

    /**
     * @Then /^the SmoothLingua inline phrase in "([^"]+)" should read exactly:$/
     */
    public function inline_phrase(string $title, PyStringNode $expected): void {
        $result = $this->exercise_js($title, <<<'JS'
            if (!inputs.length) throw Error('No inline inputs');
            let phrase = inputs[0].parentElement;
            while (!inputs.every(f => phrase.contains(f))) phrase = phrase.parentElement;
            function read(node) {
                if (node.nodeType === Node.TEXT_NODE) return node.nodeValue;
                if (inputs.includes(node)) return '[' + (inputs.indexOf(node) + 1) + ']';
                if (node.nodeName === 'BR') return '\n';
                return [...node.childNodes].map(read).join('');
            }
            return read(phrase).trim();
JS);
        $this->check($result === (string) $expected, "Inline text or native field order differs in $title: " . $result);
    }

    /** Разрешает порядковый номер поля только в пределах названного упражнения. */
    private function gap(string $title, int $number): Behat\Mink\Element\NodeElement {
        $id = $this->exercise_js($title, 'return inputs[args[0] - 1]?.id;', [$number]);
        $this->check(is_string($id) && $id !== '', "No native field $number in $title.");
        return $this->getSession()->getPage()->findById($id);
    }

    /**
     * @When /^I type "([^"]*)" in SmoothLingua gap "(\d+)" of "([^"]+)"$/
     */
    public function type_gap(string $value, string $index, string $title): void {
        $gap = $this->gap($title, (int) $index);
        $gap->focus();
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $driver->switchTo()->activeElement()->sendKeys($value);
    }

    /**
     * @Then /^SmoothLingua gap "(\d+)" of "([^"]+)" should contain "([^"]*)"$/
     */
    public function gap_value(string $index, string $title, string $value): void {
        $this->check($this->gap($title, (int) $index)->getValue() === $value, "Value differs at $title gap $index.");
    }

    /**
     * @Then /^the learner should be able to tab through all "(\d+)" SmoothLingua inline fields in "([^"]+)" in both directions$/
     */
    public function tab_gaps(string $count, string $title): void {
        $total = (int) $count;
        $this->gap($title, 1)->focus();
        foreach ([range(2, $total), range($total - 1, 1)] as $direction => $indices) {
            foreach ($indices as $index) {
                $this->execute('behat_general::i_press_named_key', [$direction === 0 ? '' : 'shift', 'tab']);
                $this->check($this->exercise_js($title, 'return document.activeElement === inputs[args[0]-1];', [$index]),
                    "Keyboard navigation missed field $index.");
            }
        }
    }

    /**
     * @Then /^the SmoothLingua inline fields in "([^"]+)" should measure 12ch wherever space allows and stay within the container$/
     */
    public function gap_width(string $title): void {
        $valid = $this->exercise_js($title, <<<'JS'
            return inputs.length > 0 && inputs.every(field => {
                const rect = field.getBoundingClientRect(), parent = field.parentElement.getBoundingClientRect();
                const style = getComputedStyle(field), probe = document.createElement('span');
                probe.style.cssText = 'position:absolute;visibility:hidden;width:12ch;';
                probe.style.font = style.font;
                field.parentElement.append(probe);
                const expected = probe.getBoundingClientRect().width;
                probe.remove();
                return rect.width > 0 && rect.left >= parent.left - 1 && rect.right <= parent.right + 1 &&
                    Math.abs(rect.width - Math.min(parent.width, expected)) <= 2;
            });
JS);
        $this->check($valid, "Native fields overflow or have an unexpected width in $title.");
    }

    /**
     * @Then /^every current SmoothLingua field in "([^"]+)" should be read-only and omit "([^"]+)"$/
     */
    public function readonly_without(string $title, string $value): void {
        $valid = $this->exercise_js($title, 'return inputs.length > 0 && inputs.every(f => (f.readOnly || f.disabled) && !f.value.includes(args[0]));', [$value]);
        $this->check($valid, "Expected read-only fields without the former response in $title.");
    }

    /**
     * @Then /^the authenticated SmoothLingua document and player data should omit:$/
     */
    public function document_omits(TableNode $table): void {
        $html = $this->getSession()->getPage()->getContent();
        $this->check($html !== '', 'Missing authenticated document.');
        foreach ($table->getRows() as [$needle]) {
            $this->check(!str_contains(html_entity_decode($html, ENT_QUOTES | ENT_HTML5), $needle), "Unexpected fixture marker '$needle'.");
        }
    }

    /**
     * @Then /^the SmoothLingua selected original option numbers in "([^"]+)" should match:$/
     */
    public function selected_choices(string $title, TableNode $table): void {
        foreach ($table->getRows() as [$legend, $expected]) {
            $numbers = $this->exercise_js($title, <<<'JS'
                const group = [...el.querySelectorAll('fieldset')].find(g => g.querySelector(':scope > legend')?.textContent.trim().includes(args[0]));
                if (!group) throw Error('No such choice group: ' + args[0]);
                return [...group.querySelectorAll('input[type=radio],input[type=checkbox]')].flatMap((f,i) => f.checked ? [i+1] : []).join(', ');
JS, [$legend]);
            $this->check($expected === $numbers, "Selected original options differ for $legend.");
        }
    }

    /**
     * @Then /^the SmoothLingua native choice groups in "([^"]+)" should match:$/
     */
    public function choice_groups(string $title, TableNode $table): void {
        foreach ($table->getHash() as $row) {
            $valid = $this->exercise_js($title, <<<'JS'
                const [legend, type, labels, hints] = args;
                const group = [...el.querySelectorAll('fieldset')].find(g => g.querySelector(':scope > legend')?.textContent.includes(legend));
                if (!group) return false;
                const fields = [...group.querySelectorAll('input')].filter(f => f.type === type);
                return fields.length === labels.length && fields.every((f,i) => {
                    const label = [...f.labels].map(l => l.textContent).join(' ');
                    const description = (f.getAttribute('aria-describedby') || '').split(/\s+/).map(id => document.getElementById(id)?.textContent || '').join(' ');
                    return f.id && document.querySelectorAll('#' + CSS.escape(f.id)).length === 1 && label.includes(labels[i]) &&
                        (label.includes(hints[i]) || description.includes(hints[i]) || f.parentElement.parentElement.textContent.includes(hints[i])) &&
                        (type !== 'radio' || (f.name && fields.every(other => other.name === f.name)));
                });
JS, [$row['legend'], $row['type'], explode(', ', $row['labels']), explode(', ', $row['option hints'])]);
            $this->check($valid, 'Choice group differs: ' . $row['legend']);
        }
    }

    /**
     * @When /^I remember the live SmoothLingua field "([^"]+)"$/
     */
    public function remember_field(string $label): void {
        $field = $this->find_field($label);
        $this->execute_js_on_node($field, 'window.slBehatField = arguments[0];');
    }

    /**
     * @Then /^the visible SmoothLingua field "([^"]+)" should be the remembered DOM node$/
     */
    public function same_field(string $label): void {
        $id = $this->find_field($label)->getAttribute('id');
        $this->check($this->evaluate_script('window.slBehatField?.isConnected && window.slBehatField === document.getElementById('
            . json_encode($id, JSON_THROW_ON_ERROR) . ') && window.slBehatField.getClientRects().length > 0'), 'The original visible input was replaced.');
    }

    /** Возвращает опубликованный AX-узел элемента по CDP backendNodeId, без вывода DOM-атрибутов за AX-наблюдение. */
    private function ax_node(string $id): ?array {
        $driver = new ChromeDevToolsDriver($this->getSession()->getDriver()->getWebDriver());
        $document = $driver->execute('DOM.getDocument', ['depth' => 0]);
        $selector = '[id=' . json_encode($id, JSON_THROW_ON_ERROR) . ']';
        $node = $driver->execute('DOM.querySelector', ['nodeId' => $document['root']['nodeId'], 'selector' => $selector]);
        $this->check($node['nodeId'] > 0, 'DOM element missing before accessibility check.');
        $dom = $driver->execute('DOM.describeNode', ['nodeId' => $node['nodeId']]);
        $backend = $dom['node']['backendNodeId'];
        foreach ($this->accessible_nodes() as $ax) {
            if (($ax['backendDOMNodeId'] ?? null) === $backend && empty($ax['ignored'])) {
                return $ax;
            }
        }
        return null;
    }

    /**
     * @Then /^each SmoothLingua inline field in "([^"]+)" should be an empty native textbox with just its surrounding phrase$/
     */
    public function unnamed_gaps(string $title): void {
        $ids = $this->exercise_js($title, <<<'JS'
            return inputs.map(f => {
                if (f.tagName !== 'INPUT' || f.type !== 'text' || f.value !== '' || f.labels.length ||
                    ['aria-label','aria-labelledby','aria-describedby','title','placeholder'].some(k => f.hasAttribute(k)))
                    throw Error('Unexpected accessible label or input value.');
                return f.id;
            });
JS);
        $this->check(count($ids) === 7, 'Expected seven native inline inputs.');
        foreach ($ids as $id) {
            $ax = $this->ax_node($id);
            $this->check(($ax['role']['value'] ?? null) === 'textbox' && ($ax['name']['value'] ?? '') === ''
                && ($ax['description']['value'] ?? '') === '', 'Unexpected AX role, name or description for an inline input.');
        }
    }

    /**
     * @Then /^the remembered SmoothLingua field should be connected and excluded from tab order and the accessibility tree$/
     */
    public function hidden_field(): void {
        $id = $this->evaluate_script("(() => {
            const f = window.slBehatField;
            if (!f?.isConnected || !(f.closest('[inert],[hidden]') || !f.getClientRects().length)) throw Error('Field remains navigable.');
            return f.id;
        })()");
        $this->check($this->ax_node($id) === null, 'The hidden field remains exposed in the accessibility tree.');
    }

    /** Двенадцать секунд тихого PCM сигнала для наблюдения реальной позиции воспроизведения. */
    private function wav(): string {
        $rate = 8000;
        $block = '';
        for ($i = 0; $i < 80; $i++) {
            $block .= chr(128 + (int) round(12 * sin($i * M_PI / 40)));
        }
        $bytes = str_repeat($block, 1200);
        return 'RIFF' . pack('V', 36 + strlen($bytes)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, $rate, $rate, 1, 8)
            . 'data' . pack('V', strlen($bytes)) . $bytes;
    }

    /** Авторская аудио- или видеокарточка, все вложения принадлежат именно её ноде. */
    private function av(string $id, string $title, string $filename, string $mime, string $bytes, ?string $script, ?string $cue): array {
        $data = [$this->datum('title', $title), $this->media('body', $filename, $mime, $bytes)];
        if ($script !== null) {
            $data[] = $this->media('script', $id === 'broken-script' ? 'missing.txt' : 'lines.txt', 'text/plain', "\xEF\xBB\xBF" . $script . "\r\n");
        }
        if ($cue !== null) {
            $data[] = $this->media('subtitles', 'cues.vtt', 'text/vtt', "WEBVTT\n\n00:00:02.000 --> 00:00:05.000\n$cue\n");
        }
        return $this->node($id, 'media', $data);
    }

    /**
     * @Given /^the SmoothLingua materials lesson is published as "([^"]+)" in course "([^"]+)"$/
     */
    public function materials_lesson(string $name, string $course): void {
        global $CFG;
        $wav = $this->wav();
        $mp4 = file_get_contents($CFG->dirroot . '/lib/editor/tiny/tests/behat/fixtures/moodle-logo.mp4');
        $this->check(is_string($mp4) && $mp4 !== '', 'Missing Moodle Tiny media fixture.');
        $title = 'Unit &#65; / &#x42; / <em>Name</em>';
        $collection = ['role' => 'body', 'type' => 'collection', 'answers' => [], 'hint' => 'Outer hint', 'value' => [
            $this->datum('body', 'A', 'First hint'),
            ['type' => 'collection', 'answers' => [], 'hint' => 'Inner collection hint', 'value' => [
                ['type' => 'text', 'value' => 'B', 'answers' => [], 'hint' => 'Inner hint'],
            ]], $this->datum('body', 'C'),
        ]];
        $listen = $this->av('listen', 'Bell recording', 'Bell recording.wav', 'audio/wav', $wav,
            "Robin heard the bell.\r\nThe next sound was quiet.", 'Bell at three.');
        $video = $this->av('video', 'Leaf film', 'Эпизод "А" 01.mp4', 'video/mp4', $mp4, 'Jay watched the leaves.', 'Leaf at three.');
        $written = $this->av('written', 'Written recording', 'written.wav', 'audio/wav', $wav, null, null);
        $written['data'][] = $this->datum('script', 'Written directly on this card.');
        $tasks = [
            $this->node('table', 'table', [$this->datum('title', $title), $this->datum('body', "| H1 || H2 |\n| A || B |\n---\n| x\\|y || <first|second> |")]),
            $this->node('headerless', 'table', [$this->datum('title', 'Everyday words'), $this->datum('body', "\\---\n0")]),
            $this->node('prose', 'text', [$this->datum('title', $title),
                $this->datum('body', "<STRONG>Дом <em>и <u>сад</u></em></STRONG> & дом\n\n<BR>\n<br>\n\\<em\\>буквально\\</em\\>\nФинал.")]),
            $this->node('numeric', 'text', [$this->datum('title', '0'), $this->datum('body', '0', '0')]),
            $this->node('collection', 'text', [$this->datum('title', 'A small collection'), $collection]),
            $this->node('leaf-file', 'media', [$this->media('body', 'Leaf &#65;.bin', 'application/octet-stream', "Leaf\x00")]),
            $this->node('zero-file', 'media', [$this->media('body', '0', 'application/octet-stream', "Zero\x00")]),
            $this->node('unequal-table', 'table', [$this->datum('title', 'Unequal columns'), $this->datum('body', "A|B\nC")]),
            $this->av('broken-script', 'Transcript unavailable', 'quiet.wav', 'audio/wav', $wav, 'Missing text.', null),
            $this->av('damaged-audio', 'Damaged sound', 'Damaged sound.wav', 'audio/wav', substr($wav, 0, 40), null, null),
            $this->titled('listening-practice', 'task', 'Listening practice', [
                $listen, $this->body('listen-observation', 'question', 'Observation'),
            ]),
            $video, $written,
            $this->av('bare-audio', 'Bare audio', 'bare.wav', 'audio/wav', $wav, null, null),
            $this->av('script-audio', 'Audio with script', 'script.wav', 'audio/wav', $wav, 'Independent transcript.', null),
            $this->av('track-audio', 'Audio with subtitles', 'track.wav', 'audio/wav', $wav, null, 'Independent cue.'),
            $this->node('directions', 'variants', [], [
                $this->titled('north', 'variant', 'North', [$this->av('north-audio', 'Northern audio', 'north.wav', 'audio/wav', $wav, 'Northern transcript.', null)]),
                $this->titled('south', 'variant', 'South', [$this->body('southern-text', 'text', 'Southern view.')]),
            ]),
            $this->body('neighbour', 'text', 'Neighbour marker'),
            $this->titled('protected', 'task', 'Private practice', [$this->node('private-key', 'answerKey', [
                $this->datum('body', 'Unreleased answer text'), $this->media('body', 'Private key file.txt', 'text/plain', 'A private key.'),
            ])]),
        ];
        $this->publish($name, $course, 'materials', $name, [$this->page('materials-page', 'Materials', $tasks)]);
    }

    /** Возвращает текущее подготовленное содержимое ноды по привязке к публикации. */
    private function assets(string $name, string $id): array {
        global $DB;
        $sql = "SELECT a.id, a.filename, a.sourcefilename, a.contenthash, d.datarole
                  FROM {smoothlingua_lesson} l
                  JOIN {smoothlingua_nodecontent} nc ON nc.contentid = l.currentcontentid
                  JOIN {smoothlingua_data} d ON d.nodecontentid = nc.id
                  JOIN {smoothlingua_asset} a ON a.dataid = d.id
                 WHERE l.id = :lesson AND nc.nodeid = :node ORDER BY a.id";
        return $DB->get_records_sql($sql, ['lesson' => $this->lessons[$name]->lessonid, 'node' => $this->nodeid($name, $id)]);
    }

    /**
     * @Given /^the published SmoothLingua stored file for node "([^"]+)" role "([^"]+)" is removed from "([^"]+)"$/
     */
    public function remove_file(string $id, string $role, string $name): void {
        $this->fixture_site();
        $matching = array_values(array_filter($this->assets($name, $id), static fn(stdClass $a): bool => $a->datarole === $role));
        $this->check(count($matching) === 1, 'Expected one stored file in the requested role.');
        $asset = $matching[0];
        $context = \core\context\module::instance($this->lessons[$name]->cmid);
        $file = get_file_storage()->get_file($context->id, 'mod_smoothlingua', 'lessonasset', $asset->id, '/', $asset->filename);
        $this->check($file instanceof stored_file && !$file->is_directory(), 'Original Moodle file missing before removal.');
        $file->delete();
    }

    /**
     * @Given /^I block the initial subtitle download for SmoothLingua node "([^"]+)" in "([^"]+)"$/
     */
    public function block_subtitle(string $id, string $name): void {
        $this->fixture_site();
        $tracks = array_values(array_filter($this->assets($name, $id), static fn(stdClass $asset): bool =>
            $asset->datarole === 'subtitles' && $asset->filename === 'asset.vtt'));
        $this->check(count($tracks) === 1, 'Expected one published VTT for this node.');
        $asset = $tracks[0];
        $context = \core\context\module::instance($this->lessons[$name]->cmid);
        $url = moodle_url::make_pluginfile_url($context->id, 'mod_smoothlingua', 'lessonasset', $asset->id, '/', $asset->filename);
        $this->subtitleurl = $url->out(false);
        $literal = json_encode($this->subtitleurl, JSON_THROW_ON_ERROR);
        $this->check(!str_contains($this->subtitleurl, '*') && $this->evaluate_script("new URL($literal).origin === location.origin"),
            'Expected an exact subtitle URL on the current Behat site.');
        $driver = new ChromeDevToolsDriver($this->getSession()->getDriver()->getWebDriver());
        $driver->execute('Network.enable');
        $driver->execute('Network.setBlockedURLs', ['urls' => [$this->subtitleurl]]);
    }

    /**
     * @Then /^the published subtitle track for SmoothLingua node "([^"]+)" should start disabled without loaded cues$/
     */
    public function unloaded_subtitle(string $id): void {
        $this->await_material($id, <<<'JS'
            const tracks = Array.from(stock?.player?.remoteTextTrackEls() || []).filter(el => el.track.kind === 'subtitles');
            if (tracks.length !== 1) return false;
            const el = tracks[0];
            return new URL(el.src, document.baseURI).href === args[0] && el.track.mode === 'disabled' &&
                el.readyState !== 2 && !el.track.cues?.length && !root.innerText.includes(args[1]);
JS, [$this->subtitleurl, get_string('materialtrackerror', 'mod_smoothlingua', 'cues.vtt')]);
    }

    /**
     * @Given /^I release the initial SmoothLingua subtitle download block$/
     */
    public function release_subtitle(): void {
        $this->check($this->subtitleurl !== null, 'No fixture track was blocked.');
        // При досрочном завершении сценария штатный AfterScenario Moodle закрывает эту сессию Chromium.
        $driver = new ChromeDevToolsDriver($this->getSession()->getDriver()->getWebDriver());
        $driver->execute('Network.setBlockedURLs', ['urls' => []]);
        $this->execute_script("performance.mark('sl-behat-subtitles-released');");
    }

    /**
     * @Then /^the selected subtitle request for SmoothLingua node "([^"]+)" should receive a file-not-found response$/
     */
    public function selected_subtitle_missing(string $id): void {
        $this->await_material($id, <<<'JS'
            const track = Array.from(stock.player.remoteTextTrackEls()).find(el => new URL(el.src, document.baseURI).href === args[0]);
            const release = performance.getEntriesByName('sl-behat-subtitles-released', 'mark')[0];
            return track?.track.mode === 'showing' && release && performance.getEntriesByName(args[0], 'resource')
                .some(entry => entry.startTime >= release.startTime && entry.responseStatus === 404);
JS, [$this->subtitleurl]);
    }

    /**
     * @Given /^the SmoothLingua managed A\/B lesson is published as "([^"]+)" in course "([^"]+)" for "([^"]+)"$/
     */
    public function managed_lesson(string $name, string $course, string $username): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/group/lib.php');
        $this->fixture_site();
        $component = '\local_smoothlingua_displayqa\smoothlingua\assignment_provider';
        $this->check(class_exists($component) && $component::on_stand(), 'Install the controlled QA provider on its isolated Behat site.');
        $branches = [];
        foreach (['A', 'B'] as $label) {
            $id = strtolower($label);
            $branches[] = $this->titled($id, 'variant', $label, [
                $this->body("material-$id", 'text', "$label material"),
                $this->titled("practice-$id", 'task', "Practice $label", [
                    $this->body("question-$id", 'question', 'Branch question'),
                    $this->node("order-$id", 'ordering', [$this->collection('items', ['Oak', 'Ash']), $this->collection('positions', ['Canopy', 'Path'])]),
                ]),
                $this->titled("talk-$id", 'task', "Speaking $label", [$this->body("prompt-$id", 'text', "Read aloud in $label.")], ['speaking' => true]),
                $this->av("player-$id", "Branch $label recording", "branch-$id.wav", 'audio/wav', $this->wav(), "Branch $label transcript.", "$label caption."),
            ]);
        }
        $base = [
            $this->titled('common', 'task', 'Common input', [$this->body('common-question', 'question', 'Common question'),
                $this->node('common-hint', 'hint', [$this->datum('title', 'Common hint'), $this->datum('body', 'Common hint body')])]),
            $this->titled('recorded', 'task', 'Recorded work', [$this->body('recorded-question', 'question', 'Recorded question')]),
            $this->node('branches', 'variants', [], $branches),
        ];
        $this->publish($name, $course, 'managedab', $name, [$this->page('first', 'Common practice', $base),
            $this->page('later', 'Later practice', [$this->titled('later-practice', 'task', 'Later practice', [$this->body('later-q', 'question', 'Later question')])])]);
        $lesson = $this->lessons[$name];
        \core_courseformat\formatactions::cm($lesson->courseid)->set_groupmode($lesson->cmid, SEPARATEGROUPS);
        $this->enable_reviews($lesson->courseid);
        $attempt = $this->attempt($name, 'recorded', $username, 1, true);
        $this->value($this->response($name, 'recorded-question', $attempt, 'question', null, null), 1, ['textvalue' => 'Recorded']);
        $this->attempt($name, 'later-practice', $username, 1, true);
        $scope = $this->nodeid($name, 'branches');
        $userid = (int) $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $this->provider = ['courseid' => $lesson->courseid, 'lessonid' => $lesson->lessonid, 'cmid' => $lesson->cmid,
            'lessonsourceid' => 'managedab', 'contentid' => (int) $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $lesson->lessonid], MUST_EXIST),
            'userid' => $userid, 'scopes' => [['scopeid' => $scope, 'scopesourceid' => 'branches', 'state' => 'assigned',
                'branches' => [], 'assignments' => []]], 'speaking' => [], 'reviews' => [], 'failures' => []];
        foreach (['A' => 'wren', 'B' => 'jay'] as $label => $username2) {
            $id = strtolower($label);
            $partner = $DB->get_record('user', ['username' => $username2], '*', MUST_EXIST);
            $actor = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
            $groupid = groups_create_group((object) ['courseid' => $lesson->courseid, 'name' => 'G-' . $label]);
            groups_add_member($groupid, $userid);
            groups_add_member((int) $groupid, (int) $partner->id);
            $branch = $this->nodeid($name, $id);
            $talk = $this->nodeid($name, "talk-$id");
            $smode = $DB->get_record('smoothlingua_speaking', ['nodeid' => $talk]);
            if ($smode) {
                $DB->set_field('smoothlingua_speaking', 'mode', 'pair', ['id' => $smode->id]);
            } else {
                $DB->insert_record('smoothlingua_speaking', ['nodeid' => $talk, 'mode' => 'pair']);
            }
            $this->provider['scopes'][0]['branches'][] = $branch;
            $this->provider['scopes'][0]['assignments'][] = ['id' => 'qa-' . $label, 'scopeid' => $scope, 'branchid' => $branch,
                'mode' => 'pair', 'groupid' => (int) $groupid, 'role' => $label === 'A' ? 'Speaker' : 'Listener', 'members' => [
                    ['userid' => $userid, 'nickname' => fullname($actor)], ['userid' => (int) $partner->id, 'nickname' => fullname($partner)],
                ]];
            $offset = $label === 'A' ? 1 : 2;
            $this->provider['speaking'][] = ['nodeid' => $talk, 'sourceid' => "talk-$id", 'scopeid' => $scope, 'branchid' => $branch,
                'ownerpath' => [$scope, $branch], 'assignmentid' => 'qa-' . $label, 'submitted' => $label === 'A',
                'chatid' => 8100 + $offset, 'meetingid' => 8200 + $offset];
        }
        foreach (['peer' => 'reviewed', 'teacher' => 'pending'] as $kind => $state) {
            $this->provider['reviews'][] = ['ownerid' => $this->nodeid($name, 'recorded'), 'attemptid' => $attempt,
                'kind' => $kind, 'state' => $state, 'routeid' => $kind === 'peer' ? 8301 : 8402];
        }
        $this->initialprovider = $this->provider;
        $this->save_provider();
    }

    /** Атомарно меняет только серверный источник стендовых фактов. */
    private function save_provider(): void {
        $this->fixture_site();
        set_config('scenario', json_encode($this->provider, JSON_THROW_ON_ERROR), 'local_smoothlingua_displayqa');
    }

    /**
     * @Given /^the SmoothLingua display QA provider changes "([^"]+)" for "([^"]+)"$/
     */
    public function provider_change(string $fact, string $username): void {
        global $DB;
        $userid = (int) $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $this->check($userid === $this->provider['userid'], 'Mismatched fixture user.');
        $scope = &$this->provider['scopes'][0];
        switch ($fact) {
            case 'restore both assignments':
                $this->provider = $this->initialprovider;
                break;
            case 'revoke assignment B':
                $scope['assignments'] = [$scope['assignments'][0]];
                $scope['branches'] = [$scope['branches'][0]];
                break;
            case 'change only personal role on assignment B':
                $scope['assignments'][1]['role'] = 'Narrator';
                break;
            case 'replace partner on assignment B':
                $user = $DB->get_record('user', ['username' => 'wren'], '*', MUST_EXIST);
                groups_add_member($scope['assignments'][1]['groupid'], $user->id);
                $scope['assignments'][1]['members'][1] = ['userid' => (int) $user->id, 'nickname' => fullname($user)];
                $this->provider['speaking'][1]['chatid'] = 8112;
                $this->provider['speaking'][1]['meetingid'] = 8212;
                break;
            case 'remove Robin from the Moodle group used by B':
                groups_remove_member($scope['assignments'][1]['groupid'], $userid);
                break;
            case 'report confirmed waiting':
                $scope['state'] = 'waiting';
                $scope['assignments'] = [];
                $scope['branches'] = [];
                break;
            case 'fail the bound assignment service':
                $this->provider['failures'] = ['assignments'];
                break;
            case 'revoke meeting destination':
            case 'revoke chat destination':
                $this->provider['speaking'][1][$fact === 'revoke chat destination' ? 'chatid' : 'meetingid'] = null;
                break;
            case 'revoke peer review link':
            case 'revoke teacher review link':
                $this->provider['reviews'][$fact === 'revoke peer review link' ? 0 : 1]['routeid'] = null;
                break;
            default:
                throw new InvalidArgumentException("Unrecognised provider fixture fact: $fact");
        }
        $this->save_provider();
    }

    /**
     * @Given /^the existing SmoothLingua work on "([^"]+)" in "([^"]+)" is marked completed for "([^"]+)"$/
     */
    public function complete_fixture(string $owner, string $name, string $username): void {
        global $DB;
        $this->fixture_site();
        $match = ['nodeid' => $this->nodeid($name, $this->slug($owner)), 'userid' => $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST)];
        $attempt = $DB->get_record('smoothlingua_attempt', $match, '*', MUST_EXIST);
        $DB->set_field('smoothlingua_attempt', 'iscomplete', 1, ['id' => $attempt->id]);
    }

    /**
     * @Given /^the next SmoothLingua publication in "([^"]+)" moves the common question to a different exercise$/
     */
    public function move_common(string $name): void {
        global $DB;
        $lesson = $this->lessons[$name];
        $pages = $lesson->doc['pages'];
        $question = array_shift($pages[0]['nodes'][0]['nodes']);
        $this->check($question['id'] === 'common-question', 'Unexpected owner of the common field.');
        $pages[0]['nodes'][] = $this->titled('replacement-owner', 'task', 'New field owner', [$question]);
        $this->publish($name, $lesson->shortcourse, 'managedab', $name, $pages);
        $this->provider['contentid'] = (int) $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $lesson->lessonid], MUST_EXIST);
        $this->save_provider();
    }

    /**
     * @Given /^I start observing SmoothLingua (widget actions|managed reads)$/
     */
    public function observe_actions(string $kind): void {
        $this->execute_script(<<<'JS'
            const qa = window.slBehat = {requests: [], events: [], notices: [], errors: [], fields: new Set(),
                edits: new Map(), local: new Map(Object.entries(localStorage)), session: new Map(Object.entries(sessionStorage))};
            function inspect(method, url, body) {
                const u = new URL(url, location.href);
                if (u.origin !== location.origin) return;
                const text = typeof body === 'string' ? body : body instanceof URLSearchParams ? body.toString() : '';
                const req = {method: method.toUpperCase(), path: u.pathname, query: u.searchParams.get('info'), body: text};
                qa.requests.push(req);
                return req;
            }
            if (!window.slBehatInstalled) {
                window.slBehatInstalled = true;
                const open = XMLHttpRequest.prototype.open, send = XMLHttpRequest.prototype.send;
                XMLHttpRequest.prototype.open = function(method, url, ...rest) {
                    this.slBehatRequest = [method,url];
                    return open.call(this, method, url, ...rest);
                };
                XMLHttpRequest.prototype.send = function(body) {
                    try {
                        if (this.slBehatRequest) {
                            const req=window.slBehat.inspect(...this.slBehatRequest,body);
                            if(req?.body.includes('core_get_fragment')) this.addEventListener('loadend',()=>{
                                req.status=this.status;
                                if(!this.responseType || this.responseType==='text') req.response=this.responseText;
                            },{once:true});
                        }
                    } catch(error) {
                        window.slBehat.errors.push('XHR observation: '+error.name);
                    }
                    return send.call(this,body);
                };
                const fetchOriginal = window.fetch;
                window.fetch = function(input, init) {
                    const result = fetchOriginal.apply(this,arguments);
                    try {
                        const req=window.slBehat.inspect(init?.method || input.method || 'GET',input.url || input,init?.body);
                        if(req?.body.includes('core_get_fragment')) result.then(r=>{
                            req.status=r.status;
                            return r.clone().text().then(text=>{req.response=text;});
                        }).catch(error=>window.slBehat.errors.push('Fetch observation: '+error.name));
                    } catch(error) {
                        window.slBehat.errors.push('Fetch observation: '+error.name);
                    }
                    return result;
                };
                ['input','change'].forEach(kind => document.addEventListener(kind, e => {
                    if (!e.target.closest('[data-sl-lesson]')) return;
                    const q = window.slBehat;
                    q.events.push(kind);
                    if (e.target.matches('input[type=text],textarea')) {
                        q.edits.set(e.target, e.target.value);
                        if (kind === 'change') q.fields.add(e.target.value);
                    }
                },true));
                new MutationObserver(records => {
                    const regions = new Set();
                    for (const record of records) {
                        const el = record.target.nodeType === 1 ? record.target : record.target.parentElement;
                        const region = el.closest('[role=status][aria-live=polite]');
                        if (region) regions.add(region);
                    }
                    for (const region of regions) {
                        const message = region.textContent.trim();
                        if (!message) continue;
                        const q = window.slBehat;
                        q.events.push('notice');
                        q.notices.push({message, focus: document.activeElement?.textContent?.trim() || '', region});
                    }
                }).observe(document.body,{subtree:true,childList:true,characterData:true});
            }
            qa.inspect = inspect;
JS);
        if ($kind === 'managed reads') {
            $this->observe_fragment_delivery();
        }
    }

    /**
     * @Then /^the SmoothLingua native edit trace should have no typing notices and one polite notice after change$/
     */
    public function edit_trace(): void {
        $events = $this->evaluate_script('window.slBehat.events');
        $first = array_search('input', $events, true);
        $change = array_search('change', $events, true);
        $notice = array_keys($events, 'notice', true);
        $this->check($first !== false && $change !== false && count($notice) === 1 && $first < $change && $change < $notice[0],
            'The native edit and polite announcement sequence differs.');
    }

    /**
     * @Then /^the SmoothLingua widget actions should have made no learning writes or persistent drafts$/
     */
    public function no_widget_writes(): void {
        $reason = $this->evaluate_script(<<<'JS'
            (() => {
                const q = window.slBehat;
                if (!q) return 'Missing observation';
                if(q.errors.length) return q.errors.join(', ');
                const safeCore = new Set(['core_get_fragment','core_get_string','core_get_strings','core_get_component_strings',
                    'core_output_load_template_with_dependencies','core_user_update_user_preferences','core_session_touch']);
                const drafts = [...new Set([...q.fields, ...q.edits.values()])].filter(Boolean);
                for (const r of q.requests) {
                    if (drafts.some(value => r.body.includes(value))) return 'Draft in request to ' + r.path;
                    if (['GET','HEAD'].includes(r.method)) continue;
                    if (!r.path.includes('/lib/ajax/service.php')) return r.method + ' ' + r.path;
                    let calls;
                    try { calls=JSON.parse(r.body); } catch (_) { return 'Unreadable Moodle AJAX batch'; }
                    const bad=calls.find(call=>!safeCore.has(call.methodname));
                    if (bad) return 'Unexpected Moodle AJAX method ' + bad.methodname;
                }
                for (const [area,store,before] of [['localStorage',localStorage,q.local],['sessionStorage',sessionStorage,q.session]]) {
                    for (let i=0;i<store.length;i++) {
                        const key=store.key(i), value=store.getItem(key);
                        if(before.get(key) === value) continue;
                        if(drafts.some(d=>value.includes(d) || key.includes(d))) return 'Draft in ' + area + ' key ' + key;
                    }
                }
                if ([...document.querySelectorAll('[data-sl-lesson] button[type=submit]')].some(b =>
                    /submit|save answer|grade|check answers/i.test(b.textContent))) return 'Learning submit control in lesson';
                return '';
            })()
JS);
        $this->check($reason === '', 'Unexpected learning action, posted field, or persistent draft: ' . $reason);
    }

    /**
     * @Then /^the managed reads and persistent browser storage should omit these SmoothLingua drafts:$/
     */
    public function no_managed_drafts(TableNode $table): void {
        foreach ($table->getRows() as [$draft]) {
            $needle = json_encode($draft, JSON_THROW_ON_ERROR);
            $found = $this->evaluate_script("(() => {
                const draft = $needle;
                return window.slBehat.requests.some(r => r.body.includes(draft)) ||
                    [localStorage,sessionStorage].some(s => JSON.stringify(s).includes(draft));
            })()");
            $this->check(!$found, 'A draft left the current document.');
        }
    }

    /**
     * @Then /^there should be no SmoothLingua managed read requests$/
     */
    public function no_reads(): void {
        $this->check($this->evaluate_script("window.slBehat.requests.filter(r => r.body.includes('core_get_fragment')).length") === 0,
            'Local selection issued a managed read.');
    }

    /**
     * @When /^I remember the SmoothLingua common question and disclosure nodes$/
     */
    public function remember_common(): void {
        $this->execute_js_on_node($this->find_field('Common question'), 'window.slBehatCommon = arguments[0];');
        $this->execute_js_on_node($this->find_button('Common hint'), 'window.slBehatHint = arguments[0];');
    }

    /**
     * @Then /^the SmoothLingua common question and disclosure should be the remembered DOM nodes$/
     */
    public function same_common(): void {
        $field = $this->get_webdriver_element_from_node_element($this->find_field('Common question'));
        $hint = $this->get_webdriver_element_from_node_element($this->find_button('Common hint'));
        $result = $this->getSession()->getDriver()->getWebDriver()->executeScript(
            'return window.slBehatCommon === arguments[0] && window.slBehatHint === arguments[1];', [$field, $hint]);
        $this->check($result === true, 'A common field or disclosure was remounted.');
    }

    /** Ищет точную подпись ссылки внутри навигации вариантов урока. */
    private function managed_tab_link(string $tab): Behat\Mink\Element\NodeElement {
        $label = $this->getSession()->getSelectorsHandler()->xpathLiteral($tab);
        return $this->find('xpath', "//*[@data-sl-lesson]//*[@data-sl-variant]//a[@data-sl-tab][normalize-space(.)=$label]");
    }

    /**
     * @When /^I activate the SmoothLingua tab "([^"]+)" with "(pointer|Enter)"$/
     */
    public function activate_tab(string $tab, string $input): void {
        $link = $this->managed_tab_link($tab);
        $eventname = $input === 'pointer' ? 'click' : 'keydown';
        $this->execute_js_on_node($link, <<<JS
            if (window.slBehatLate && window.slBehatLate.revoked===null) window.slBehatLate.revoked=performance.now();
            const q = window.slBehat;
            if (!q) return;
            const link = arguments[0];
            const root = link.closest('[data-sl-lesson]');
            const eventName = '$eventname';
            const target = eventName === 'click' ? document : root;
            q.activationListener?.abort();
            q.visibleObserver?.disconnect();
            q.activationListener = new AbortController();
            q.activations = 0;
            q.visibility = [];
            const sample = () => q.visibility.push([...root.querySelectorAll('[role=tabpanel]')].some(panel =>
                panel.getClientRects().length && panel.innerText.includes('B material')));
            target.addEventListener(eventName, event => {
                if (!event.isTrusted || !link.contains(event.target) || (eventName === 'keydown' && event.key !== 'Enter')) return;
                q.activations++;
                sample();
                q.visibleObserver = new MutationObserver(sample);
                q.visibleObserver.observe(root, {childList:true, subtree:true, attributes:true, characterData:true});
            }, {signal:q.activationListener.signal});
JS);
        if ($input === 'pointer') {
            $link->click();
        } else {
            $link->focus();
            $this->execute('behat_general::i_press_named_key', ['', 'enter']);
        }
    }

    /**
     * @Then /^no SmoothLingua field should contain "([^"]+)"$/
     */
    public function fields_omit(string $text): void {
        $needle = json_encode($text, JSON_THROW_ON_ERROR);
        $valid = $this->evaluate_script("[...document.querySelectorAll('[data-sl-lesson] input,[data-sl-lesson] textarea')].every(f => !f.value.includes($needle))");
        $this->check($valid, 'Former draft remains in the current document.');
    }

    /**
     * @Then /^the SmoothLingua protected content, lesson heading and both lesson navigations should be unavailable$/
     */
    public function content_unavailable(): void {
        $valid = $this->evaluate_script("!document.querySelector('[data-sl-lesson] h2,[data-sl-entry],[data-sl-page-select],.block_smoothlingua_toc nav') &&
            !document.querySelector('main')?.textContent.includes('B material')");
        $this->check($valid, 'Protected content or navigation remains.');
    }

    /** Открывает только адрес текущего Moodle в существующем браузерном сеансе. */
    private function http_read(string $url, bool $binary = false): array {
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $result = $driver->executeAsyncScript(<<<'JS'
            const [href,binary,done] = arguments;
            const target = new URL(href, location.href);
            if (target.origin !== location.origin) return done({error:'Unexpected fixture origin'});
            fetch(target, {credentials:'same-origin',cache:'no-store'}).then(async response => {
                const data = await response.arrayBuffer();
                const digest = new Uint8Array(await crypto.subtle.digest('SHA-1',data));
                done({status:response.status, sha1:[...digest].map(n=>n.toString(16).padStart(2,'0')).join(''),
                    bytes:data.byteLength, disposition:response.headers.get('Content-Disposition') || '',
                    text:binary ? '' : new TextDecoder().decode(data), url:response.url});
            }).catch(error => done({error:error.name}));
JS, [$url, $binary]);
        $this->check(is_array($result) && isset($result['status']), 'Authenticated Moodle read failed.');
        return $result;
    }

    /**
     * @Then /^the only SmoothLingua new-tab card destination in "([^"]+)" should open "([^"]+)"$/
     */
    public function child_card(string $exercise, string $heading): void {
        $urls = $this->exercise_js($exercise, "return [...el.querySelectorAll('a[target=_blank][href]')].map(a=>a.href)
            .filter(u => new URL(u).pathname.endsWith('/mod/smoothlingua/card.php'));");
        $this->check(count($urls) === 1, 'Expected exactly one child card action.');
        $response = $this->http_read($urls[0]);
        $doc = \Dom\HTMLDocument::createFromString($response['text'], LIBXML_NOERROR, 'UTF-8');
        $titles = $doc->querySelectorAll('main h3, [role=main] h3');
        $this->check($response['status'] === 200 && $titles->length === 1 && trim($titles[0]->textContent) === $heading,
            "The authorized card did not open '$heading'; HTTP " . $response['status'] . ", main headings " . json_encode(array_map(static fn(\Dom\Node $h): string => trim($h->textContent), iterator_to_array($titles))));
    }

    /**
     * @Then /^the SmoothLingua file action for "([^"]+)" in "([^"]+)" should return these exact UTF-8 bytes:$/
     */
    public function worksheet_bytes(string $filename, string $title, PyStringNode $bytes): void {
        $links = $this->exercise_js($title, "return [...el.querySelectorAll('a[href]')].map(a => a.href)
            .filter(u=>new URL(u).pathname.includes('/pluginfile.php/') && new URL(u).searchParams.get('forcedownload') === '1');");
        $expected = (string) $bytes;
        foreach (array_unique($links) as $link) {
            $read = $this->http_read($link, true);
            if ($read['status'] === 200 && $read['sha1'] === sha1($expected) && $read['bytes'] === strlen($expected)
                    && str_contains($read['disposition'], $filename)) {
                return;
            }
        }
        throw new RuntimeException("No file action served the expected $filename.");
    }

    /**
     * @Then /^the direct SmoothLingua card URL for exercise "([^"]+)" in "([^"]+)" should deny its exercise content$/
     */
    public function exercise_is_not_card(string $id, string $name): void {
        $lesson = $this->lessons[$name];
        $url = new moodle_url('/mod/smoothlingua/card.php', ['id' => $lesson->cmid, 'node' => hash('sha256', $id)]);
        $result = $this->http_read($url->out(false));
        $this->check(!str_contains($result['text'], 'Bell recording') && !str_contains($result['text'], 'Robin heard the bell.')
            && !str_contains($result['text'], 'data-sl-entry="exercise"'), 'Exercise was served as a material.');
    }

    /** На странице выбирает оболочку по её собственному каноническому адресу, а в отдельной вкладке — по адресу документа. */
    private function material_js(string $id, string $body, array $args = []): mixed {
        $key = json_encode(hash('sha256', $id), JSON_THROW_ON_ERROR);
        $values = json_encode($args, JSON_THROW_ON_ERROR);
        return $this->evaluate_script("(function(args) {
            const key = $key;
            let root;
            if (location.pathname.endsWith('/card.php') && new URL(location.href).searchParams.get('node') === key) {
                root = document.querySelector('[data-sl-material-standalone]') || document.querySelector('[role=main],main');
            } else {
                const link = [...document.querySelectorAll('a[href]')].find(a => {
                    const u = new URL(a.href);
                    return u.pathname.endsWith('/mod/smoothlingua/card.php') && u.searchParams.get('node') === key;
                });
                if (!link) throw Error('Missing published card link: ' + key);
                root = link.closest('[data-sl-node],article');
                if (!root) {
                    root = link.closest('.dropdown-menu');
                    while (root && !root.querySelector('h3,h4,h5,h6')) root = root.parentElement;
                    const trigger = root?.querySelector('h3 button[aria-controls],h4 button[aria-controls],h5 button[aria-controls],h6 button[aria-controls]');
                    const panel = trigger && document.getElementById(trigger.getAttribute('aria-controls'));
                    if (panel) {
                        while (root && !root.contains(panel)) root = root.parentElement;
                    } else {
                        root = root?.parentElement;
                    }
                }
            }
            if (!root) throw Error('No owning card');
            const heading = root.querySelector('h3,h4,h5,h6');
            const menu = root.querySelector('[id^=action-menu-toggle-]');
            const media = root.querySelector('video,audio');
            const stock = root.querySelector('.video-js');
            $body
        })($values)");
    }

    /**
     * @Then /^the SmoothLingua heading for node "([^"]+)" should have the exact literal text "([^"]+)"$/
     */
    public function exact_material_heading(string $id, string $expected): void {
        $valid = $this->material_js($id, "return heading?.textContent.trim() === args[0] && !heading.querySelector('em');", [$expected]);
        $this->check($valid, "Unexpected literal title of $id.");
    }

    /**
     * @Given /^I remember the current SmoothLingua lesson window$/
     */
    public function remember_lesson_window(): void {
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $this->check($this->evaluate_script("location.pathname.endsWith('/mod/smoothlingua/view.php') &&
            !!document.querySelector('[data-sl-lesson]')"), 'Expected the original lesson window.');
        $this->execute_script("window.slBehatOriginalLesson = document.querySelector('[data-sl-lesson]');");
        $this->lessonwindow = ['handle' => $driver->getWindowHandle(), 'url' => $driver->getCurrentURL()];
    }

    /**
     * @When /^I return from the material card to the remembered SmoothLingua lesson window$/
     */
    public function return_to_lesson_window(): void {
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $this->check($this->lessonwindow !== null && $driver->getWindowHandle() !== $this->lessonwindow['handle'] &&
            $this->evaluate_script("location.pathname.endsWith('/mod/smoothlingua/card.php')"), 'Expected a separate material card.');
        $driver->switchTo()->window($this->lessonwindow['handle']);
        $this->check($driver->getCurrentURL() === $this->lessonwindow['url'] &&
            $this->evaluate_script("window.slBehatOriginalLesson?.isConnected &&
                window.slBehatOriginalLesson === document.querySelector('[data-sl-lesson]')"), 'The original lesson document changed.');
    }

    /**
     * @When /^I focus the Moodle action menu for SmoothLingua node "([^"]+)"$/
     */
    public function focus_menu(string $id): void {
        $menuid = $this->material_js($id, 'return menu?.id;');
        $this->check(is_string($menuid) && $menuid !== '', 'Missing Moodle action menu trigger.');
        $this->getSession()->getPage()->findById($menuid)->focus();
    }

    /**
     * @Then /^the Moodle action menu trigger for SmoothLingua node "([^"]+)" should have focus$/
     */
    public function menu_focus(string $id): void {
        $this->check($this->material_js($id, 'return menu && document.activeElement === menu;'), 'Focus did not return to the owning action menu.');
    }

    /**
     * @Then /^the open SmoothLingua menu should belong only to node "([^"]+)" with actions "([^"]+)"$/
     */
    public function menu_actions(string $id, string $actions): void {
        $result = $this->material_js($id, <<<'JS'
            const menus = document.querySelectorAll('.dropdown-menu.show');
            if (menus.length !== 1 || !root.contains(menus[0]) || menu.getAttribute('aria-controls') !== menus[0].id) return [];
            return [...menus[0].querySelectorAll('a[href]')].filter(a => a.getClientRects().length).map(a => a.textContent.trim());
JS);
        $this->check($result === explode(',', $actions), "Unexpected actions in $id: " . json_encode($result));
    }

    /**
     * @When /^I navigate to "([^"]+)" in the open SmoothLingua menu using the arrow keys$/
     */
    public function navigate_menu(string $label): void {
        for ($count = 0; $count < 12; $count++) {
            if ($this->evaluate_script("document.activeElement?.closest('.dropdown-menu.show') && document.activeElement.textContent.trim() === "
                    . json_encode($label, JSON_THROW_ON_ERROR))) {
                return;
            }
            $this->execute('behat_general::i_press_named_key', ['', 'down']);
        }
        throw new RuntimeException('Keyboard navigation did not reach the menu action.');
    }

    /**
     * @Then /^the open SmoothLingua downloads for node "([^"]+)" should match its stored originals by role, filename and bytes$/
     */
    public function download_roles(string $id): void {
        $roles = ['body' => 'Download media', 'script' => 'Download script', 'subtitles' => 'Download subtitles'];
        $links = $this->material_js($id, "return [...root.querySelectorAll('.dropdown-menu.show a[href]')]
            .filter(a => a.textContent.trim().startsWith('Download')).map(a => [a.textContent.trim(),a.href]);");
        $assets = $this->assets('Material library', $id);
        $this->check(count($links) === count($assets), 'Download count differs from the publication.');
        foreach ($assets as $asset) {
            $matches = array_values(array_filter($links, static fn(array $pair): bool => $pair[0] === $roles[$asset->datarole]));
            $this->check(count($matches) === 1, 'Missing the download for a published role.');
            $response = $this->http_read($matches[0][1], true);
            $header = $response['disposition'];
            $filename = null;
            if (preg_match("/filename\\*=UTF-8''([^;]+)/i", $header, $m)) {
                $filename = rawurldecode($m[1]);
            } else if (preg_match('/filename="?([^";]+)"?/i', $header, $m)) {
                $filename = $m[1];
            }
            $this->check($response['status'] === 200 && $response['sha1'] === $asset->contenthash && $filename === $asset->sourcefilename,
                "The $asset->datarole download does not match the stored original.");
        }
    }

    /**
     * @When /^I open the SmoothLingua material for node "([^"]+)"$/
     */
    public function open_material(string $id): void {
        $target = $this->material_js($id, "const b = heading?.querySelector('button[aria-expanded=false]'); return b ? b.getAttribute('aria-controls') : null;");
        if ($target !== null) {
            $this->getSession()->getPage()->find('css', 'button[aria-controls=' . json_encode($target) . ']')->click();
        }
    }

    /**
     * @When /^I activate the Script disclosure in SmoothLingua node "([^"]+)"$/
     */
    public function activate_script(string $id): void {
        $target = $this->material_js($id, "return [...root.querySelectorAll('button[aria-expanded]')].find(b => b.textContent.trim() === 'Script')?.getAttribute('aria-controls');");
        $this->check(is_string($target) && $target !== '', 'Missing native Script disclosure.');
        $this->getSession()->getPage()->find('css', 'button[aria-controls=' . json_encode($target) . ']')->click();
    }

    /**
     * @Then /^the SmoothLingua Script for node "([^"]+)" should be "(collapsed|expanded)"$/
     */
    public function script_state(string $id, string $state): void {
        $valid = $this->material_js($id, "const trigger = [...root.querySelectorAll('button')].find(b => b.textContent.trim() === 'Script');
            const panel = trigger && document.getElementById(trigger.getAttribute('aria-controls'));
            return trigger && panel && trigger.getAttribute('aria-expanded') === args[0] && (panel.getClientRects().length > 0) === (args[0] === 'true');",
            [$state === 'expanded' ? 'true' : 'false']);
        $this->check($valid === true, 'Script visibility and expanded state differ.');
    }

    /**
     * @Then /^I should read the published SmoothLingua "([^"]+)" structure of node "([^"]+)"$/
     */
    public function read_structure(string $type, string $id): void {
        $test = match ($type) {
            'five-column double header' => <<<'JS'
                const t = root.querySelector('table');
                return t && document.getElementById(t.getAttribute('aria-labelledby')) === heading &&
                    t.tHead?.rows.length === 2 && [...t.tHead.rows].every(r => r.cells.length === 5 && [...r.cells].every(c => c.matches('th[scope=col]'))) &&
                    t.tBodies[0]?.rows.length === 1 && t.tBodies[0].rows[0].cells.length === 5 &&
                    t.tBodies[0].rows[0].cells[1].textContent.trim() === 'x|y' && t.tBodies[0].rows[0].cells[3].querySelector('br') &&
                    [...t.tBodies[0].rows[0].cells].every(c => c.tagName === 'TD');
JS,
            'table without headers' => "const t = root.querySelector('table'); return t && !t.querySelector('th,thead') &&
                JSON.stringify([...t.querySelectorAll('tr')].map(r=>[...r.cells].map(c=>c.textContent.trim()))) === JSON.stringify([['---'],['0']]);",
            'paragraphs and emphasis' => "return root.querySelector('p strong em u')?.textContent === 'сад' &&
                root.querySelectorAll('p').length >= 2 && root.querySelector('p br') && root.textContent.includes('<em>буквально</em>') && root.textContent.includes('Финал');",
            'zero body and zero hint' => "return [...root.querySelectorAll('p')].filter(p=>p.textContent.trim() === '0').length >= 2;",
            'nested leaves and hints' => "const t=root.textContent; return ['A','First hint','B','Inner hint','C','Outer hint','Inner collection hint'].every(s=>t.includes(s)) &&
                t.indexOf('First hint') < t.indexOf('Inner hint') && t.indexOf('Inner hint') < t.lastIndexOf('C');",
            'named original download' => "return [...root.querySelectorAll('a[href]')].some(a=>a.textContent.includes('Download media') && a.href.includes('pluginfile.php'));",
            default => throw new InvalidArgumentException("Unrecognised structure '$type'."),
        };
        if (!$this->material_js($id, $test)) {
            $facts = $this->material_js($id, "const t=root.querySelector('table');
                return {heading:heading?.id,label:t?.getAttribute('aria-labelledby'),rows:t ? [...t.rows].map(r=>[...r.cells].map(c=>c.textContent.trim())) : [],
                    paragraphs:[...root.querySelectorAll('p')].slice(0,6).map(p=>p.textContent.trim().slice(0,150))};");
            throw new RuntimeException("Published structure differs for $id: " . json_encode($facts, JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * @Then /^I should see a local SmoothLingua material error in node "([^"]+)" for "([^"]+)"$/
     */
    public function local_error(string $id, string $name): void {
        $deadline = microtime(true) + self::get_extended_timeout();
        do {
            if ($this->material_js($id, "return /unavailable|could not|cannot|error|unsupported|invalid|unable/i.test(root.innerText) && root.innerText.includes(args[0]);", [$name])) {
                return;
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException("No local error for $name.");
    }

    /** Ожидает наблюдаемое состояние карточки без подмены таймеров или событий плеера. */
    private function await_material(string $id, string $test, array $args = []): void {
        $limit = microtime(true) + self::get_extended_timeout();
        do {
            if ($this->material_js($id, $test, $args)) {
                return;
            }
            usleep(100000);
        } while (microtime(true) < $limit);
        throw new RuntimeException("Timed out waiting for the published media in '$id'.");
    }

    /**
     * @Then /^node "([^"]+)" should have one ready Moodle Video\.js "(audio|video)" with its stock play, seek, volume and subtitle controls$/
     */
    public function stock_controls(string $id, string $kind): void {
        $this->await_material($id, <<<'JS'
            return root.querySelectorAll('.video-js').length === 1 && media?.tagName.toLowerCase() === args[0] && media.readyState >= 1 &&
                ['.vjs-play-control','.vjs-progress-control','.vjs-volume-panel','.vjs-subs-caps-button'].every(s => stock.querySelector(s)) &&
                !!media.currentSrc && new URL(media.currentSrc).origin === location.origin;
JS, [$kind]);
    }

    /**
     * @Then /^node "([^"]+)" should have one native "(audio|video)" with controls and its own authorised source and subtitle track$/
     */
    public function native_controls(string $id, string $kind): void {
        $assets = $this->assets('Material library', $id);
        $parts = [];
        foreach ($assets as $asset) {
            $parts[$asset->datarole] = '/' . $asset->id . '/';
        }
        $this->await_material($id, "return !stock && root.querySelectorAll('audio,video').length === 1 && media.controls &&
            media.tagName.toLowerCase() === args[0] && media.readyState >= 1 && media.currentSrc.includes(args[1]) &&
            [...media.querySelectorAll('track')].some(t => t.src.includes(args[2]));", [$kind, $parts['body'], $parts['subtitles']]);
    }

    /** Преобразует стандартную W3C-ссылку из executeScript в объект реального элемента того же браузера. */
    private function browser_element(mixed $raw): ?\Facebook\WebDriver\WebDriverElement {
        if ($raw instanceof \Facebook\WebDriver\WebDriverElement) {
            return $raw;
        }
        if (!is_array($raw) || !isset($raw[\Facebook\WebDriver\Remote\JsonWireCompat::WEB_DRIVER_ELEMENT_IDENTIFIER])) {
            return null;
        }
        $driver = $this->getSession()->getDriver()->getWebDriver();
        return new \Facebook\WebDriver\Remote\RemoteWebElement(
            new \Facebook\WebDriver\Remote\RemoteExecuteMethod($driver),
            \Facebook\WebDriver\Remote\JsonWireCompat::getElement($raw),
            $driver->isW3cCompliant(),
        );
    }

    /** Выполняет настоящее действие WebDriver над штатной кнопкой в собственной карточке. */
    private function media_control(string $id, string $selector, bool $focusonly = false): void {
        $node = $this->material_js($id, 'const control = root.querySelector(args[0]); return control || null;', [$selector]);
        $node = $this->browser_element($node);
        $this->check($node !== null, "Stock control '$selector' is absent from '$id'.");
        if ($focusonly) {
            $this->getSession()->getDriver()->getWebDriver()->executeScript('arguments[0].focus();', [$node]);
        } else {
            $node->click();
        }
    }

    /**
     * @When /^I pause SmoothLingua node "([^"]+)" at 5 seconds$/
     */
    public function pause_at_five(string $id): void {
        $this->await_material($id, 'return media && media.readyState >= 1 && media.duration >= 5;');
        $this->material_js($id, 'media.pause(); media.currentTime = 5; return true;');
        $this->await_material($id, 'return media.paused && !media.seeking && Math.abs(media.currentTime - 5) < 0.1;');
    }

    /**
     * @When /^I press Home on the stock Video\.js seek slider of SmoothLingua node "([^"]+)"$/
     */
    public function home_on_slider(string $id): void {
        $this->media_control($id, '.vjs-progress-control [role=slider]', true);
        $this->execute('behat_general::i_press_named_key', ['', 'home']);
    }

    /**
     * @Then /^SmoothLingua node "([^"]+)" should be paused at zero$/
     */
    public function paused_at_start(string $id): void {
        $this->await_material($id, 'return media && media.paused && !media.seeking && media.currentTime < 0.15;');
    }

    /**
     * @When /^I start playback using the stock player on SmoothLingua node "([^"]+)"$/
     */
    public function play_stock(string $id): void {
        $this->await_material($id, "return !!stock?.querySelector('.vjs-play-control') && !!media && media.paused;");
        $this->media_control($id, '.vjs-play-control');
        $this->await_material($id, 'return !media.paused && media.currentTime > 0.12;');
    }

    /**
     * @When /^I activate the stock Video\.js "(pause|mute)" control on SmoothLingua node "([^"]+)"$/
     */
    public function stock_action(string $action, string $id): void {
        $this->media_control($id, $action === 'pause' ? '.vjs-play-control' : '.vjs-mute-control');
        $this->await_material($id, $action === 'pause' ? 'return media.paused;' : 'return media.muted || media.volume === 0;');
    }

    /**
     * @Given /^I observe the next SmoothLingua material announcement$/
     */
    public function observe_material(): void {
        $this->execute_script(<<<'JS'
            window.slBehatNoticeObserver?.disconnect();
            const qa = window.slBehatAV = {notes:[],playing:[],clocks:[], prior:new Map()};
            const live = [...document.querySelectorAll('[role=status][aria-live=polite]')];
            if (!live.length) throw Error('Missing polite live region');
            window.slBehatNoticeObserver = new MutationObserver(records => {
                const seen = new Set();
                for (const r of records) {
                    const el = r.target.nodeType === 1 ? r.target : r.target.parentElement;
                    const region = el.closest('[role=status][aria-live=polite]');
                    if (region && region.textContent.trim()) seen.add(region);
                }
                for (const region of seen) qa.notes.push(region.textContent.trim());
            });
            for (const region of live) window.slBehatNoticeObserver.observe(region, {subtree:true,childList:true,characterData:true});
            for (const m of document.querySelectorAll('audio,video')) qa.prior.set(m,{time:m.currentTime,volume:m.volume,muted:m.muted});
            if (!window.slBehatMediaEvents) {
                window.slBehatMediaEvents = true;
                for (const [event,kind] of [['playing','playing'],['timeupdate','clocks']]) {
                    document.addEventListener(event,e=>{if(e.target instanceof HTMLMediaElement) window.slBehatAV[kind].push({el:e.target,time:e.target.currentTime});},true);
                }
            }
JS);
    }

    /**
     * @Then /^SmoothLingua node "([^"]+)" should have started playing from zero$/
     */
    public function playing_from_start(string $id): void {
        $this->await_material($id, "const q=window.slBehatAV; return !media.paused &&
            q.playing.some(e=>e.el===media && e.time < 0.5) && q.clocks.some(e=>e.el===media && e.time > 0.12);");
    }

    /**
     * @Then /^SmoothLingua node "([^"]+)" should stop advancing and keep its volume$/
     */
    public function stops_playback(string $id): void {
        $this->await_material($id, <<<'JS'
            const prior = window.slBehatAV.prior.get(media);
            if (!prior || !media.paused || media.volume !== prior.volume || media.muted !== prior.muted ||
                media.currentTime < prior.time - 0.1) return false;
            media.slBehatPaused = {time:media.currentTime,volume:media.volume,muted:media.muted};
            return true;
JS);
        usleep(350000);
        $this->preserved_media($id);
    }

    /**
     * @Then /^SmoothLingua node "([^"]+)" should remain paused at the preserved position and volume$/
     */
    public function preserved_media(string $id): void {
        $valid = $this->material_js($id, "const saved=media?.slBehatPaused; return !!saved && media.paused && media.volume === saved.volume &&
            media.muted === saved.muted && Math.abs(media.currentTime-saved.time) < 0.05;");
        $this->check($valid, 'Media position, volume or paused state changed.');
    }

    /**
     * @Then /^I should receive one SmoothLingua material announcement for "([^"]+)" on node "([^"]+)"$/
     */
    public function announcement(string $action, string $id): void {
        $messages = 'window.slBehatAV.notes';
        if ($action === 'variant selected with playback paused') {
            $pending = json_encode(get_string('playervariantloading', 'mod_smoothlingua'), JSON_THROW_ON_ERROR);
            $messages .= ".filter(message => message !== $pending)";
        }
        $this->check($this->getSession()->wait(3000, "$messages.length > 0"), 'No final material announcement.');
        usleep(250000);
        $notes = $this->evaluate_script($messages);
        $this->check(count($notes) === 1, "Expected one final announcement for $id: " . json_encode($notes));
        if ($action === 'menu opened' || $action === 'menu closed') {
            $name = $this->material_js($id, 'return heading?.textContent.trim();');
            $state = $action === 'menu opened' ? 'opened' : 'closed';
            $this->check(is_string($name) && $name !== '' && $notes[0] === "Actions for $name $state.",
                "Unexpected announcement for '$action': " . $notes[0]);
            return;
        }
        $needles = match ($action) {
            'playing' => ['play'],
            'paused' => ['paus'],
            'muted' => ['mut'],
            'started from beginning' => ['playing from the beginning'],
            'closed with playback paused' => ['clos', 'paus'],
            'variant selected with playback paused' => ['select', 'paus'],
            'filter enabled with playback paused' => ['paus'],
            default => throw new InvalidArgumentException("Unrecognised announcement '$action'."),
        };
        foreach ($needles as $word) {
            $this->check(str_contains(strtolower($notes[0]), $word), "Unexpected announcement for '$action': " . $notes[0]);
        }
    }

    /** Выбирает штатный пункт списка подписей в своей карточке. */
    private function caption_item(string $id, bool $enabled): void {
        if ($this->material_js($id, "return !!stock?.querySelector('.vjs-big-play-button')?.checkVisibility() &&
                !stock.querySelector('.vjs-subs-caps-button button')?.checkVisibility();")) {
            $this->media_control($id, '.vjs-big-play-button');
            $this->await_material($id, "return !media.paused && stock.querySelector('.vjs-play-control')?.checkVisibility();");
            $this->media_control($id, '.vjs-play-control');
            $this->await_material($id, 'return media.paused;');
        }
        $this->media_control($id, '.vjs-subs-caps-button button');
        $item = $this->material_js($id, <<<'JS'
            const items=[...stock.querySelectorAll('.vjs-subs-caps-button [role=menuitemradio]')];
            return items.find(i => i.getClientRects().length && (/off/i.test(i.textContent) === !args[0])) || null;
JS, [$enabled]);
        $item = $this->browser_element($item);
        $this->check($item !== null, 'A visible native captions menu item is required.');
        $item->click();
    }

    /**
     * @When /^I select the attached subtitles using the stock Video\.js menu on SmoothLingua node "([^"]+)"$/
     */
    public function enable_captions(string $id): void {
        $this->caption_item($id, true);
    }

    /**
     * @When /^I turn subtitles off using the stock Video\.js menu on SmoothLingua node "([^"]+)"$/
     */
    public function disable_captions(string $id): void {
        $this->caption_item($id, false);
    }

    /**
     * @Then /^the selected track of SmoothLingua node "([^"]+)" should load its published VTT and display "([^"]+)" at 3 seconds$/
     */
    public function active_cue(string $id, string $cue): void {
        $this->await_material($id, <<<'JS'
            const track = Array.from(stock.player.textTracks()).find(t => t.kind === 'subtitles' && t.mode === 'showing');
            return stock.contains(media) && Array.from(track?.cues || []).some(cue =>
                cue.text === args[0] && cue.startTime <= 3 && cue.endTime > 3);
JS, [$cue]);
        $this->material_js($id, 'stock.player.pause(); stock.player.currentTime(3);');
        $this->await_material($id, "const track=Array.from(stock.player.textTracks()).find(t=>t.kind==='subtitles' && t.mode==='showing');
            const display=stock.querySelector('.vjs-text-track-display');
            return media.paused && !media.seeking && Math.abs(media.currentTime - 3) < 0.15 && !!track &&
                Array.from(track.activeCues || []).some(c=>c.text===args[0]) && display?.checkVisibility() && display.innerText.includes(args[0]);", [$cue]);
    }

    /**
     * @Then /^the stock subtitle display of SmoothLingua node "([^"]+)" should omit "([^"]+)" at 3 seconds$/
     */
    public function absent_cue(string $id, string $cue): void {
        $this->await_material($id, "return Math.abs(media.currentTime - 3) < 0.15 && Array.from(stock.player.textTracks()).every(t=>t.mode!=='showing') &&
            !stock.querySelector('.vjs-text-track-display')?.textContent.includes(args[0]);", [$cue]);
    }

    /**
     * @Given /^the SmoothLingua widget lesson "([^"]+)" has a legacy page with plain, inline and malformed blanks$/
     */
    public function legacy_widgets(string $name): void {
        global $DB;
        $tasks = [];
        $bodies = ['Legacy journal' => '\\_____ \\{literal\\} _____{LEGACY-KEY-ONE}',
            'Legacy inline' => 'First _____{LEGACY-KEY-ONE} then _____{LEGACY-KEY-TWO}.', 'Broken blanks' => 'Missing _____'];
        foreach ($bodies as $label => $raw) {
            $id = $this->slug($label);
            $tasks[] = $this->titled($id, 'task', $label, [$this->body($id . '-input', 'multifill', 'Former input')]);
        }
        $this->republish($name, $tasks);
        $lesson = $this->lessons[$name];
        $content = $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $lesson->lessonid], MUST_EXIST);
        $transaction = $DB->start_delegated_transaction();
        $DB->set_field('smoothlingua_content', 'renderformat', 'legacy', ['id' => $content, 'lessonid' => $lesson->lessonid]);
        foreach ($bodies as $label => $raw) {
            $placement = $DB->get_record('smoothlingua_nodecontent', ['contentid' => $content, 'nodeid' => $this->nodeid($name, $this->slug($label) . '-input')], '*', MUST_EXIST);
            $DB->set_field('smoothlingua_nodecontent', 'checkable', (int) ($label !== 'Legacy journal'), ['id' => $placement->id]);
            $DB->set_field('smoothlingua_data', 'textvalue', $raw, ['nodecontentid' => $placement->id, 'datarole' => 'body', 'parentid' => null]);
        }
        $transaction->allow_commit();
    }

    /**
     * @Then /^the SmoothLingua read-only fields and adjacent recorded marks should match:$/
     */
    public function recorded_marks(TableNode $table): void {
        foreach ($table->getHash() as $row) {
            $valid = $this->exercise_js($row['exercise'], <<<'JS'
                const [index,val,mark] = args;
                const f = inputs[index-1];
                if (!f?.readOnly || f.value !== val) return false;
                const adjacent = f.nextElementSibling;
                const grade = adjacent?.textContent.trim() || '';
                return mark ? grade.includes(mark) : !/\b(Correct|Incorrect|Missing)\b/i.test(grade);
JS, [(int) $row['input'], $row['value'], $row['mark']]);
            $this->check($valid, "Recorded value or adjacent mark differs at {$row['exercise']} input {$row['input']}.");
        }
    }

    /**
     * @Then /^the SmoothLingua task "([^"]+)" should show one separate saved response for input "(\d+)" with text "([^"]+)" (with no mark|and no mark|from "[^"]+")$/
     */
    public function separate_response(string $title, string $index, string $text, string $qualifier): void {
        $owner = str_starts_with($qualifier, 'from ') ? substr($qualifier, 6, -1) : '';
        $valid = $this->exercise_js($title, <<<'JS'
            const [number,value,owner] = args;
            const walker = document.createTreeWalker(el,NodeFilter.SHOW_TEXT);
            const found = [];
            while(walker.nextNode()) {
                const n=walker.currentNode;
                if(n.textContent.includes(value) && n.parentElement.getClientRects().length && !n.parentElement.closest('input,textarea')) found.push(n);
            }
            if(found.length !== 1) return false;
            let row = found[0].parentElement;
            while(row !== el && !row.innerText.match(new RegExp('(?:input|response|field)\\s*#?\\s*' + number,'i'))) row = row.parentElement;
            return row !== el && (owner ? el.innerText.includes(owner) : !/\b(Correct|Incorrect|Missing)\b/i.test(row.innerText));
JS, [$index, $text, $owner]);
        if (!$valid) {
            $observed = $this->exercise_js($title, 'return el.innerText;');
            throw new RuntimeException('Unexpected historical response in synthetic exercise: ' . json_encode($observed));
        }
    }

    /**
     * @Then /^the disabled SmoothLingua choices in "([^"]+)" should match:$/
     */
    public function disabled_choices(string $title, TableNode $table): void {
        foreach ($table->getHash() as $row) {
            $valid = $this->exercise_js($title, <<<'JS'
                const [number,selected,mark] = args;
                const field = [...el.querySelectorAll('input[type=checkbox]')][number-1];
                if (!field?.disabled || field.checked !== selected) return false;
                const labels = [...field.labels].map(l => l.parentElement.textContent).join(' ');
                return mark ? labels.includes(mark) : !/\b(Correct|Incorrect|Missing)\b/i.test(labels);
JS, [(int) $row['original option'], $row['selected'] === 'yes', $row['mark']]);
            $this->check($valid, 'Disabled original choice or mark differs.');
        }
    }

    /** Снимает состояние списков и реальных кнопок после одного клавиатурного действия. */
    private function order_state(string $title): array {
        return $this->exercise_js($title, <<<'JS'
            const qa = el.slBehatOrder;
            if (!qa) throw Error('Ordering nodes were not remembered');
            const name = b => (b?.getAttribute('aria-label') || b?.innerText || '').trim().replace(/\s+/g,' ');
            const ordered = list => [...list.querySelectorAll('button[aria-pressed]')];
            const ref = b => {
                if (!qa.items.includes(b)) throw Error('An original item node was replaced');
                const match = name(b).match(/\(item (\d+)\)/i);
                return match ? match[1] : name(b);
            };
            const held = qa.items.filter(b=>b.getAttribute('aria-pressed')==='true');
            if (held.length > 1 || qa.items.some(b=>!b.isConnected)) throw Error('Invalid item selection or remount');
            const bank=ordered(qa.bank);
            const state = {focus:name(document.activeElement), selected:held.map(ref).join(', ') || '-',
                'bank count':String(bank.length), bank:bank.map(ref)};
            for (const [label,list] of Object.entries(qa.places)) state[label] = ordered(list).map(ref).join(', ') || '-';
            return state;
JS);
    }

    /**
     * @Given /^I remember the SmoothLingua ordering bank and item nodes in "([^"]+)"$/
     */
    public function remember_order(string $title): void {
        $this->exercise_js($title, <<<'JS'
            const items=[...el.querySelectorAll('button[aria-pressed]')];
            if (!items.length) throw Error('Missing native item buttons');
            const bank = items[0].closest('ul,ol,[role=list]');
            if (!bank || items.some(b=>!bank.contains(b))) throw Error('Items are not in the original bank');
            const places = {};
            for (const b of el.querySelectorAll('button')) {
                const name=b.getAttribute('aria-label') || b.textContent.trim();
                if (!name.startsWith('Move to ')) continue;
                let parent=b.parentElement;
                while (parent !== el && !parent.querySelector('ul,ol,[role=list]')) parent=parent.parentElement;
                const list=parent.querySelector('ul,ol,[role=list]');
                if (parent===el || list===bank) throw Error('No list belonging to the destination');
                const dest=name.slice('Move to '.length);
                places[/^Position /i.test(dest) ? dest.toLowerCase() : 'group ' + dest]=list;
            }
            if (!Object.keys(places).length) throw Error('No visible destinations');
            el.slBehatOrder={items,bank,places,trace:[]};
            return true;
JS);
    }

    /**
     * @Then /^trying a SmoothLingua destination without a selection in "([^"]+)" should leave the bank and positions unchanged$/
     */
    public function empty_destination(string $title): void {
        $before = $this->order_state($title);
        $target = $this->find_button('Move to Position 1');
        $this->get_webdriver_element_from_node_element($target)->click();
        $after = $this->order_state($title);
        unset($before['focus'], $after['focus']);
        $this->check($before === $after && $after['selected'] === '-', 'An empty selection moved an original item.');
    }

    /**
     * @When /^I operate the SmoothLingua ordering in "([^"]+)" by keyboard:$/
     */
    public function order_keys(string $title, TableNode $table): void {
        foreach ($table->getHash() as $row) {
            $name = $row['control'];
            $target = $this->exercise_js($title, "return [...el.querySelectorAll('button')].find(b =>
                (b.getAttribute('aria-label') || b.innerText || '').trim().replace(/\\s+/g,' ') === args[0]) || null;", [$name]);
            $target = $this->browser_element($target);
            if ($target === null) {
                $labels = $this->exercise_js($title, "return [...el.querySelectorAll('button')].map(b=>[b.getAttribute('aria-label'),b.innerText.trim()]);");
                throw new RuntimeException("Missing ordering control '$name' in " . json_encode($labels));
            }
            $driver = $this->getSession()->getDriver()->getWebDriver();
            for ($n = 0; !$driver->executeScript('return document.activeElement === arguments[0];', [$target]); $n++) {
                $this->check($n < 250, "Tab order cannot reach '$name'.");
                $this->execute('behat_general::i_press_named_key', ['', 'tab']);
            }
            $start = $this->evaluate_script('window.slBehat.notices.length');
            $this->execute('behat_general::i_press_named_key', ['', strtolower($row['key'])]);
            $this->check($this->getSession()->wait(3000, 'window.slBehat.notices.length > ' . (int) $start), 'Missing keyboard announcement.');
            $state = $this->order_state($title);
            $notes = $this->evaluate_script('window.slBehat.notices.slice(' . (int) $start . ').map(n=>n.message)');
            $this->check(count($notes) === 1, 'Expected exactly one polite announcement per operation.');
            $state['notice'] = $notes[0];
            $this->exercise_js($title, 'el.slBehatOrder.trace.push(args[0]); return true;', [$state]);
        }
    }

    /**
     * @Then /^the SmoothLingua ordering operation trace in "([^"]+)" should match:$/
     */
    public function order_trace(string $title, TableNode $table): void {
        $actual = $this->exercise_js($title, 'return el.slBehatOrder.trace;');
        $expected = $table->getHash();
        $this->check(count($actual) === count($expected), 'Incorrect number of keyboard operations.');
        foreach ($expected as $i => $row) {
            foreach ($row as $key => $value) {
                if ($key === 'notice concerns') {
                    foreach (explode(', ', $value) as $word) {
                        $this->check(stripos($actual[$i]['notice'], $word) !== false, "Notice differs after operation $i.");
                    }
                } else {
                    $this->check(($actual[$i][$key] ?? null) === $value, "Ordering $key differs after operation $i.");
                }
            }
        }
    }

    /**
     * @Then /^the SmoothLingua ordering bank in "([^"]+)" should contain its original nodes in the remembered order$/
     */
    public function original_bank(string $title): void {
        $valid = $this->exercise_js($title, "const q=el.slBehatOrder;
            const now=[...q.bank.querySelectorAll('button[aria-pressed]')]; return now.length === q.items.length &&
                now.every((b,i)=>b===q.items[i]) && Object.values(q.places).every(list=>!list.querySelector('button[aria-pressed]'));");
        $this->check($valid, 'The ordering bank lost its initial order or original item nodes.');
    }

    /**
     * @When /^I place the SmoothLingua ordering item "([^"]+)" in "([^"]+)"$/
     */
    public function place_item(string $item, string $where): void {
        $this->find_button($item)->click();
        $this->find_button('Move to ' . $where)->click();
    }

    /**
     * @Then /^the SmoothLingua ordering item "([^"]+)" should be in "([^"]+)"$/
     */
    public function item_place(string $item, string $where): void {
        $node = $this->find_button($item);
        $native = $this->get_webdriver_element_from_node_element($node);
        $valid = $this->getSession()->getDriver()->getWebDriver()->executeScript(<<<'JS'
            const [b,location]=arguments;
            const list=b.closest('ul,ol,[role=list]');
            if(!list) return false;
            let block=list.parentElement;
            while(block && !block.querySelector('button:not([aria-pressed]),h6')) block=block.parentElement;
            if (!block) return false;
            if(location==='Unassigned') return [...block.querySelectorAll('h6')].some(h=>h.textContent.trim()===location);
            return [...block.querySelectorAll('button:not([aria-pressed])')].some(d=>
                (d.getAttribute('aria-label') || d.textContent.trim()) === 'Move to ' + location);
JS, [$native, $where]);
        $this->check($valid === true, "Original item '$item' is not in '$where'.");
    }

    /**
     * @Then /^the SmoothLingua ordering hints in "([^"]+)" should belong to these original instances:$/
     */
    public function order_hints(string $title, TableNode $table): void {
        foreach ($table->getHash() as $row) {
            $valid = $this->exercise_js($title, <<<'JS'
                const [kind,number,hint] = args;
                const buttons=[...el.querySelectorAll('button')];
                const b=kind==='item' ? buttons.find(b=>(b.getAttribute('aria-label')||b.textContent).includes('(item '+number+')')) :
                    buttons.filter(b=>(b.getAttribute('aria-label')||b.textContent.trim()).startsWith('Move to '))[number-1];
                return b && ((b.getAttribute('aria-describedby')||'').split(/\s+/).some(id=>document.getElementById(id)?.textContent.includes(hint)) ||
                    (b.closest('li')||b.parentElement).textContent.includes(hint));
JS, [$row['kind'], (int) $row['number'], $row['hint']]);
            $this->check((bool) $valid, 'Hint is absent from its original ordering item or destination.');
        }
    }

    /**
     * @Then /^the saved SmoothLingua ordering in "([^"]+)" should match:$/
     */
    public function saved_order(string $title, TableNode $table): void {
        foreach ($table->getHash() as $row) {
            $valid = $this->exercise_js($title, <<<'JS'
                const [number,position,place,mark] = args;
                const matches = [...el.querySelectorAll('li')].filter(li => !li.querySelector('li') &&
                    (li.textContent.includes('Seed (item ' + number + ')') || li.querySelector('[data-input-index="'+number+'"]')));
                if(matches.length!==1 || matches[0].querySelector('button:not([disabled])')) return false;
                const item=matches[0], list=item.parentElement;
                if(mark ? !item.textContent.includes(mark) : /\b(Correct|Incorrect|Missing)\b/i.test(item.textContent)) return false;
                if(!position) return list.parentElement.textContent.includes('Unassigned');
                const label=['2','1'][Number(position)-1];
                const d=list.closest('li,section,div');
                return [...list.children].indexOf(item)+1 === Number(place) && (list.parentElement.textContent.trim().startsWith(label) ||
                    d?.previousElementSibling?.textContent.trim()===label);
JS, [(int) $row['original item'], $row['position index'], $row['place index'], $row['mark']]);
            $this->check($valid, 'Recorded original ordering placement or mark differs.');
        }
    }

    /**
     * Сохраняет наблюдение сетевого чтения до штатной активации ссылки.
     *
     * @BeforeStep
     */
    public function before_managed_action(\Behat\Behat\Hook\Scope\BeforeStepScope $scope): void {
        if (!isset($this->lessons['Managed lesson']) || !$this->running_javascript()) {
            return;
        }
        if (!preg_match('/^(I click on "[AB]"|I activate the SmoothLingua tab|I select SmoothLingua)/', $scope->getStep()->getText())) {
            return;
        }
        if (!$this->evaluate_script('!!window.slBehat')) {
            $this->observe_actions('managed reads');
        }
    }

    /**
     * @Given /^I remember the authorised SmoothLingua card, file and selection URLs for "([AB])"$/
     */
    public function remember_branch_links(string $label): void {
        $page = $this->getSession()->getPage();
        $id = strtolower($label);
        $node = hash('sha256', "player-$id");
        $original = null;
        foreach ($this->assets('Managed lesson', "player-$id") as $asset) {
            if ($asset->datarole === 'body') {
                $original = $asset;
            }
        }
        $this->check($original !== null, 'The fixture has no published branch audio.');
        $this->bookmarks['assignment'] = $this->provider['scopes'][0]['assignments'][$label === 'A' ? 0 : 1]['id'];
        $this->bookmarks['filehash'] = $original->contenthash;
        $card = $page->find('css', 'a[href*="card.php"][href*="' . $node . '"]');
        $file = $page->find('css', 'a[href*="pluginfile.php"][href*="/' . $original->id . '/"]');
        $selection = $this->managed_tab_link($label);
        $this->check($card !== null && $file !== null && $selection->getAttribute('href') !== null, 'Expected visible branch selection and its published actions.');
        foreach (['card' => $card, 'file' => $file, 'selection' => $selection] as $key => $link) {
            $this->bookmarks[$key] = $link->getAttribute('href');
        }
        $this->bookmarks['marker'] = "$label material";
        $this->bookmarks['title'] = "Branch $label recording";
    }

    /**
     * @Then /^the display QA provider record for assignment B should still have its bookmarked ID$/
     */
    public function unchanged_assignment(): void {
        $data = json_decode(get_config('local_smoothlingua_displayqa', 'scenario'), true, flags: JSON_THROW_ON_ERROR);
        $this->check($this->bookmarks['assignment'] === $data['scopes'][0]['assignments'][1]['id'], 'The stable assignment ID changed.');
    }

    /** Новая обычная навигация в том же сеансе для Goutte либо запрос того же адреса от браузера. */
    private function read_branch_url(string $url, bool $binary = false): array {
        if ($this->running_javascript()) {
            return $this->http_read($url, $binary);
        }
        $session = $this->getSession();
        $original = $session->getCurrentUrl();
        try {
            $session->visit($url);
            $text = $session->getDriver()->getContent();
            return ['text' => $text, 'sha1' => sha1($text), 'status' => $session->getStatusCode()];
        } finally {
            $session->visit($original);
        }
    }

    /**
     * @Then /^the remembered SmoothLingua card, file and selection should deny B to the current learner$/
     */
    public function denied_bookmarks(): void {
        foreach (['card', 'selection'] as $entry) {
            $result = $this->read_branch_url($this->bookmarks[$entry]);
            $this->check(!str_contains($result['text'], $this->bookmarks['title']) &&
                !str_contains($result['text'], $this->bookmarks['marker']), 'Revoked sample remains visible through its original ' . $entry . ' link.');
        }
        $this->denied_file();
    }

    /**
     * @Then /^a fresh request for the bookmarked file should return no original bytes, partial content or not-modified response$/
     */
    public function denied_file(): void {
        $result = $this->read_branch_url($this->bookmarks['file'], true);
        $this->check(!in_array($result['status'], [206, 304], true) && $result['sha1'] !== $this->bookmarks['filehash'],
            'The revoked synthetic file still returned original content or a cache validation.');
    }

    /**
     * @Given /^I remember the SmoothLingua destination "([^"]+)" from the current page$/
     */
    public function remember_destination(string $label): void {
        $this->bookmarks['external'] = $this->find_link($label)->getAttribute('href');
        $this->bookmarks['destinationtitle'] = $this->destination_title($label);
        $read = $this->http_read($this->bookmarks['external']);
        $this->check($read['status'] === 200 && str_contains($read['text'], $this->bookmarks['destinationtitle']), 'Original authorized destination did not open.');
    }

    /** Ожидаемые заголовки независимого испытательного компонента. */
    private function destination_title(string $label): string {
        return match (true) {
            str_contains($label, 'chat') => 'QA chat',
            str_contains($label, 'meeting') => 'QA meeting',
            str_contains($label, 'peer') => 'QA peer review',
            str_contains($label, 'teacher') => 'QA teacher review',
            default => throw new InvalidArgumentException('Unknown provider route.'),
        };
    }

    /**
     * @Then /^the bookmarked SmoothLingua destination should deny its old content in the learner session$/
     */
    public function denied_destination(): void {
        $read = $this->http_read($this->bookmarks['external']);
        $this->check(!str_contains($read['text'], $this->bookmarks['destinationtitle']), 'The unavailable provider destination still exposes its record.');
    }

    /**
     * @Then /^the SmoothLingua destination "([^"]+)" should open its existing authorised record$/
     */
    public function allowed_destination(string $label): void {
        $read = $this->http_read($this->find_link($label)->getAttribute('href'));
        $this->check($read['status'] === 200 && str_contains($read['text'], $this->destination_title($label)), 'The independent provider record did not open.');
    }

    /** Читает настоящий конверт одного запроса Moodle AJAX, без вывода cookie и ключей сеанса. */
    private function last_fragment(): string {
        $code = <<<'JS'
            (() => {
                const records = (window.slBehat?.requests || []).filter(r=>r.response && r.body.includes('core_get_fragment'));
                if (!records.length) return '';
                const entries=JSON.parse(records.at(-1).response);
                const result=entries.find(x=>!x.error && typeof x.data?.html==='string');
                return result?.data.html || '';
            })()
JS;
        $this->check($this->getSession()->wait(5000, $code . " !== ''"), 'No evaluated native Moodle Fragment response was observed.');
        return $this->evaluate_script($code);
    }

    /**
     * @Then /^the last SmoothLingua fragment should contain the outcome "(denied|refresh)"$/
     */
    public function fragment_outcome(string $expected): void {
        $fragment = $this->last_fragment();
        $this->check(preg_match('/\bdata-[a-z0-9-]*outcome=["\']' . $expected . '["\']/', $fragment) === 1,
            "The native Fragment did not return '$expected'.");
    }

    /** @Given /^I observe the next SmoothLingua refresh across navigation$/ */
    public function observe_refresh(): void {
        $this->observe_actions('managed reads');
        $this->execute_script(<<<'JS'
            sessionStorage.removeItem('sl-behat-native-refresh');
            window.slBehatRefreshSource = document;
JS);
    }

    /** @Then /^the native SmoothLingua refresh should have opened a fresh lesson document$/ */
    public function fresh_document(): void {
        try {
            $ready = $this->getSession()->wait(10000, "window.slBehatRefreshSource !== document &&
                sessionStorage.getItem('sl-behat-native-refresh') === 'refresh' && !!document.querySelector('[data-sl-lesson]')");
        } finally {
            $this->execute_script("sessionStorage.removeItem('sl-behat-native-refresh');");
        }
        $this->check($ready, 'Expected a native refresh response followed by a new lesson document.');
    }

    /**
     * @Then /^the denied SmoothLingua fragment and the entire player DOM should omit the bookmarked B material, work and links$/
     */
    public function denied_surface(): void {
        $html = $this->last_fragment() . $this->getSession()->getPage()->getContent();
        foreach (['marker', 'title', 'file', 'card'] as $key) {
            $this->check(!str_contains(html_entity_decode($html, ENT_QUOTES | ENT_HTML5), $this->bookmarks[$key]), 'The revoked branch remains in the ' . $key . ' surface.');
        }
    }

    /**
     * @Then /^the branch B material should be "(present|absent)" in the SmoothLingua fragment and player$/
     */
    public function branch_visibility(string $state): void {
        $expected = $state === 'present';
        $body = $this->evaluate_script("document.querySelector('[data-sl-lesson]')?.innerText || ''");
        $this->check(str_contains($this->last_fragment(), 'B material') === $expected && str_contains($body, 'B material') === $expected,
            'Native Fragment and rendered branch disagree with assigned visibility.');
    }

    /**
     * @Then /^the current SmoothLingua assignment state should read "(waiting|error)"$/
     */
    public function assignment_state(string $state): void {
        $text = $this->getSession()->getPage()->getText();
        $pattern = $state === 'waiting' ? '/wait|not yet assigned/i' : '/unavailable|could not|failed|error/i';
        $this->check(preg_match($pattern, $text) === 1, 'No user-visible assignment status.');
    }

    /**
     * @Then /^both SmoothLingua navigation controls should point to the current canonical selection$/
     */
    public function navigation_agrees(): void {
        $valid = $this->evaluate_script(<<<'JS'
            (() => {
                const select=document.querySelector('[data-sl-page-select] select[name=jump]');
                const link=document.querySelector('.block_smoothlingua_toc a[aria-current=page]');
                if(!select?.selectedOptions.length || !link) return false;
                const current=new URL(location.href), menu=new URL(select.value,location.href), toc=new URL(link.href);
                return ['id','page','variant'].every(k => menu.searchParams.get(k)===toc.searchParams.get(k) &&
                    (k==='page' && !current.searchParams.has('page') || menu.searchParams.get(k)===current.searchParams.get(k)));
            })()
JS);
        $this->check($valid, 'The current canonical selection is inconsistent across the page switcher and block.');
    }

    /**
     * @Then /^the SmoothLingua (selection, personal role and partners|personal speaking and review statuses|shared content and denial of B) should match a fresh authorised GET$/
     */
    public function matches_get(string $which): void {
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $denied = $which === 'shared content and denial of B';
        $urls = $denied ? [$this->bookmarks['file'], $this->bookmarks['card'], $this->bookmarks['selection']] : [];
        $result = $driver->executeAsyncScript(<<<'JS'
            const [denied,bookmarks,done]=arguments;
            function visibleFacts(doc) {
                const root=doc.querySelector('[data-sl-lesson]');
                if(!root) throw Error('Missing published lesson');
                const included = el => !denied || !el.closest('[data-sl-variant],[data-sl-status]');
                let text = root.textContent;
                let allowed = [];
                if (denied) {
                    const scope = root.querySelector('[data-sl-variant]');
                    if (!scope) throw Error('Missing assignment selector');
                    allowed = [...scope.querySelectorAll('a[data-sl-tab][href]')].map(a =>
                        [a.textContent.trim(), a.getAttribute('href')]);
                    if (allowed.length !== 1 || allowed[0][0] !== 'A') throw Error('Expected only assignment A');
                    const links = [...root.querySelectorAll('a[href]')].map(a => new URL(a.getAttribute('href'), location.href).href);
                    if (bookmarks.some(url => links.includes(new URL(url,location.href).href)) ||
                            ['B material','Branch B recording'].some(text => root.textContent.includes(text))) {
                        throw Error('Revoked B material or link in the lesson');
                    }
                    if (doc === document && (scope.textContent.includes('A material') ||
                            scope.querySelector('[data-sl-tab][aria-selected=true],[data-sl-tab][aria-current=true]'))) {
                        throw Error('Denied update mounted another selection');
                    }
                    const shared = [];
                    const walker = doc.createTreeWalker(root, NodeFilter.SHOW_TEXT);
                    while (walker.nextNode()) {
                        if (included(walker.currentNode.parentElement)) shared.push(walker.currentNode.textContent);
                    }
                    text = shared.join(' ');
                    for (const label of ['Common input','Common question','Common hint','Recorded work','Recorded question']) {
                        if (!text.includes(label)) throw Error('Missing shared exercise: ' + label);
                    }
                }
                const links=[...root.querySelectorAll('a[href]')].filter(a=>included(a) && a.href.includes('/local/smoothlingua_displayqa/'))
                    .map(a=>[a.textContent.trim(),a.getAttribute('href')]).sort();
                const names=['Robin Reed','Wren Wood','Jay Finch','Speaker','Listener','Narrator'];
                const selected=[...root.querySelectorAll('[role=tab],[aria-current=true]')].filter(a=>included(a) &&
                    (a.getAttribute('aria-selected')==='true' || a.getAttribute('aria-current')==='true')).map(a=>a.textContent.trim());
                const statuses=[...text.matchAll(/(?:peer|teacher) review (?:pending|completed)|submitted|not submitted/gi)].map(m=>m[0].toLowerCase()).sort();
                return {links,names:names.filter(s=>text.includes(s)),selected,statuses,allowed};
            }
            fetch(location.href,{credentials:'same-origin',cache:'no-store'}).then(r=>{
                if (!r.ok) throw Error('Fresh GET failed');
                return r.text();
            }).then(text=>{
                const fresh=new DOMParser().parseFromString(text,'text/html');
                const current = visibleFacts(document), canonical = visibleFacts(fresh);
                done(Object.keys(current).filter(key => JSON.stringify(current[key]) !== JSON.stringify(canonical[key])));
            }).catch(error=>done(error.message));
JS, [$denied, $urls]);
        $this->check($result === [], "Current $which differ from the separately rendered GET. " . json_encode($result));
        if ($denied) {
            $this->fragment_outcome('denied');
            $this->denied_surface();
        }
    }

    /**
     * @When /^I start playback using the stock player in SmoothLingua managed branch "([AB])"$/
     */
    public function play_branch(string $label): void {
        $id = 'player-' . strtolower($label);
        $this->play_stock($id);
        $this->material_js($id, <<<'JS'
            const v=window.require('media_videojs/video-lazy'), player=v.getPlayer(stock.id);
            if(!player || player.isDisposed()) throw Error('No registered native branch player');
            window.slBehatBranchPlayer={player, media, id:stock.id, disposed:0, played:0};
            const q=window.slBehatBranchPlayer;
            player.one('dispose',()=>q.disposed++);
            media.addEventListener('playing',()=>q.played++);
            return true;
JS);
    }

    /**
     * @Then /^the remembered SmoothLingua branch player should be disposed with no further playback$/
     */
    public function branch_disposed(): void {
        $this->check($this->getSession()->wait(5000, 'window.slBehatBranchPlayer?.player.isDisposed()'), 'Original player was not disposed.');
        $this->check($this->evaluate_script('window.slBehatBranchPlayer.disposed === 1 && window.slBehatBranchPlayer.played === 0 &&
            !window.slBehatBranchPlayer.media.isConnected'), 'Disposal count or original element lifetime differs.');
    }

    /**
     * @Then /^the replacement stock player in SmoothLingua managed branch "([AB])" should be ready and paused$/
     */
    public function replacement_player(string $label): void {
        $this->await_material('player-' . strtolower($label), <<<'JS'
            const player=stock && window.require('media_videojs/video-lazy').getPlayer(stock.id);
            return player && player !== window.slBehatBranchPlayer.player && !player.isDisposed() && player.paused() && media.readyState >= 1;
JS);
    }

    /**
     * Откладывает продолжение штатного загрузчика Video.js. Сам модуль, HTMLMediaElement и setup остаются штатными.
     *
     * @Given /^I defer native Video\.js setup for the next SmoothLingua branch player$/
     */
    public function defer_video_setup(): void {
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $ready = $driver->executeAsyncScript(<<<'JS'
            const done=arguments[arguments.length-1];
            require(['media_videojs/video-lazy'], function(videojs) {
                const q = window.slBehatLate = {videojs, originalAll:Promise.all, setups:0, disposals:0, events:[], errors:[],
                    resources:[], held:false, tag:null, id:'', sources:[], revoked:null};
                const hook = player => {
                    if(player.id() !== q.id) return;
                    q.setups++;
                    player.one('dispose',()=>q.disposals++);
                };
                videojs.hook('setup',hook);
                q.releaseHook=()=>videojs.removeHook('setup',hook);
                const observer=new PerformanceObserver(list=>q.resources.push(...list.getEntries().map(e=>[e.name,e.startTime])));
                observer.observe({entryTypes:['resource']});
                for(const event of ['playing','loadedmetadata','error']) document.addEventListener(event,e=>{
                    if (e.target===q.tag) q.events.push({event,time:performance.now()});
                },true);
                window.addEventListener('error', e=>q.errors.push(String(e.message)));
                window.addEventListener('unhandledrejection', e=>q.errors.push(String(e.reason)));
                // Загрузчик ядра объединяет языковой пакет и сам videojs; другие Promise.all отдаются неизменными по содержимому.
                Promise.all = function(iterable) {
                    const complete=q.originalAll.call(this,iterable);
                    return complete.then(values=>{
                        if (!q.held && values[1]===videojs && values[0] && typeof values[0]==='object') {
                            q.held=true;
                            Promise.all=q.originalAll;
                            return new Promise(resolve=>{q.release=()=>resolve(values);});
                        }
                        return values;
                    });
                };
                done(true);
            },()=>done(false));
JS);
        $this->check($ready === true, 'The authorized browser did not load the stock Video.js library.');
    }

    /** @When /^I select SmoothLingua "([AB])" and wait for its original media tag to load metadata before Video\.js setup$/ */
    public function branch_metadata(string $label): void {
        $this->managed_tab_link($label)->click();
        $this->check($this->getSession()->wait(6000, 'window.slBehatLate?.held === true'), 'The stock setup continuation did not reach the native gate.');
        $this->material_js('player-' . strtolower($label), <<<'JS'
            const q=window.slBehatLate;
            if (!(media instanceof HTMLMediaElement) || !media.id || q.videojs.getPlayer(media.id)) throw Error('Expected the original pre-setup tag.');
            q.id=media.id;
            q.tag=media;
            q.sources=[media.currentSrc,media.getAttribute('src'),media.getAttribute('poster'),
                ...[...media.querySelectorAll('source,track')].map(e=>e.src)].filter(Boolean).map(s=>new URL(s,location.href).href);
            if(!q.sources.length) throw Error('Missing published AV resources');
            if(media.readyState<1){media.preload='metadata';media.load();}
            return true;
JS);
        $this->check($this->getSession()->wait(10000, 'window.slBehatLate.tag.readyState >= 1 && window.slBehatLate.tag.currentSrc.length > 0'),
            'The original media tag did not load genuine metadata.');
    }

    /** @Then /^the original SmoothLingua media element should retain its Core ID in a hidden inert container$/ */
    public function quarantined_media(): void {
        $valid = $this->evaluate_script('(() => {
            const q=window.slBehatLate,m=q.tag;
            return m.isConnected && m.id===q.id && !!m.closest("[hidden]") && !!m.closest("[inert]") && !m.getClientRects().length;
        })()');
        $this->check($valid, 'The original tag did not retain its Core ID inside a hidden inert container.');
    }

    /** @Then /^the temporary SmoothLingua media container should have no text or actions and its tag should have preload none$/ */
    public function quiet_media_container(): void {
        $valid = $this->evaluate_script("(() => {
            const m=window.slBehatLate.tag, c=m.closest('[inert]');
            return c && !c.textContent.trim() && !c.querySelector('a[href],button,input,textarea,select') && m.preload==='none';
        })()");
        $this->check((bool) $valid, 'The temporary media container exposes text, controls or preload.');
    }

    /** @Then /^the original SmoothLingua media element should be paused with no src, srcObject, poster, sources, tracks or controls$/ */
    public function stripped_media(): void {
        $valid = $this->evaluate_script("(() => {
            const m=window.slBehatLate.tag;
            return m.paused && !m.hasAttribute('src') && m.srcObject===null && !m.hasAttribute('poster') &&
                !m.querySelector('source,track') && !m.controls;
        })()");
        $this->check($valid, 'The original tag still owns a revoked source, track or control.');
    }

    /** @Then /^the revoked SmoothLingua resource URLs should be absent from new markup, active links and browser history$/ */
    public function no_revoked_routes(): void {
        $urls = $this->evaluate_script('window.slBehatLate.sources');
        $this->check(count($urls) > 0, 'No original resource URLs were observed.');
        $driver = new ChromeDevToolsDriver($this->getSession()->getDriver()->getWebDriver());
        $history = $driver->execute('Page.getNavigationHistory')['entries'];
        $paths = $this->evaluate_script("[...document.querySelectorAll('[href],[src],[poster]')].flatMap(e =>
            ['href','src','poster'].filter(a=>e.hasAttribute(a)).map(a=>new URL(e.getAttribute(a),location.href).href))");
        foreach ($urls as $url) {
            $this->check(!in_array($url, $paths, true) && !in_array($url, array_column($history, 'url'), true), 'Original media URL persists in a link, media source or browser history.');
        }
    }

    /** @When /^I let the deferred SmoothLingua player reach "(stock setup before the deadline|30 seconds with setup still on hold)"$/ */
    public function settle_late_player(string $boundary): void {
        if ($boundary === 'stock setup before the deadline') {
            $this->execute_script('window.slBehatLate.release();');
        }
        $this->check($this->getSession()->wait($boundary === 'stock setup before the deadline' ? 10000 : 35000,
            '!window.slBehatLate.tag.isConnected'), 'The original tag was not retired within the real media disposal bound.');
        if ($boundary === '30 seconds with setup still on hold') {
            $elapsed = $this->evaluate_script('performance.now() - window.slBehatLate.revoked');
            $this->check($elapsed >= 29500, 'The fallback was exercised before the 30-second boundary.');
        }
    }

    /** @Then /^the original SmoothLingua media tag and registered Video\.js player should be gone at that boundary$/ */
    public function no_late_player(): void {
        $this->check($this->evaluate_script('(() => {const q=window.slBehatLate;return !q.tag.isConnected && !document.getElementById(q.id) && !q.videojs.getPlayer(q.id);})()'),
            'Original media tag or registered Video.js player remains.');
    }

    /** @Then /^the SmoothLingua media trace should show "(\d+)" native setups and "(\d+)" player disposals for the original ID$/ */
    public function late_counts(string $setups, string $disposals): void {
        $actual = $this->evaluate_script('[window.slBehatLate.setups,window.slBehatLate.disposals]');
        $this->check($actual === [(int) $setups, (int) $disposals], 'Native setup/disposal counts differ for the original ID.');
    }

    /** @Then /^the media trace since revocation should show no resumed playback, requests for revoked resources or invalid ID errors$/ */
    public function media_after_denial(): void {
        $valid = $this->evaluate_script("(() => {
            const q=window.slBehatLate;
            return Number.isFinite(q.revoked) && !q.events.some(e=>e.event==='playing' && e.time>=q.revoked) &&
                ![...q.resources,...performance.getEntriesByType('resource').map(e=>[e.name,e.startTime])]
                    .some(([url,start])=>start>=q.revoked && q.sources.includes(url)) &&
                !q.errors.some(e=>/invalid.*id|element.*(not found|does not exist)|valid element or id/i.test(e));
        })()");
        $this->check($valid, 'Observed playback, a new revoked media request, or an invalid ID error after removal.');
    }

    /** Подписывается на подлинное завершение Fragment, замену разрешённой панели и текст одной live-области. */
    private function observe_fragment_delivery(): void {
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $labels = [];
        foreach (['A', 'B'] as $label) {
            $labels[$this->nodeid('Managed lesson', strtolower($label))] = $label;
        }
        $ready = $driver->executeAsyncScript(<<<'JS'
            const [labels,pending,done]=arguments;
            require(['core/fragment','jquery'],(fragment,$)=>{
                const q=window.slBehat;
                q.deliveries=[];q.updates=[];q.labels=labels;
                q.finalNoticeCount = () => q.notices.filter(note => note.message !== pending).length;
                if(!window.slBehatFragmentWrapped){
                    window.slBehatFragmentWrapped=true;
                    const load=fragment.loadFragment;
                    fragment.loadFragment=function(component,callback,contextid,params) {
                        const native=load.apply(this,arguments);
                        if(component!=='mod_smoothlingua'||callback!=='managed_variant')return native;
                        const qa=window.slBehat;
                        const branch = Number(params?.branch);
                        const label = qa.labels?.[branch] || 'unrecognised branch ' + (Number.isSafeInteger(branch) ? branch : '(missing)');

                        const held=qa.holdNext===label;
                        if(held)qa.holdNext=null;
                        const delivered=held ? $.Deferred() : null;
                        native.done((html,js)=>{
                            if (window.slBehatRefreshSource === document && /\bdata-[a-z0-9-]*outcome=["']refresh["']/.test(html)) {
                                sessionStorage.setItem('sl-behat-native-refresh', 'refresh');
                            }
                            // Для теста порядка удерживается только естественное завершение текущего успешного чтения.
                            const record=()=>qa.deliveries.push({label,html,notices:qa.finalNoticeCount(),updates:qa.updates.length});
                            if(!held){record();return;}
                            if(!html.includes(label+' material')) {
                                qa.gateError='Native response did not contain the expected authorized branch';
                                delivered.resolve(html,js);
                                return;
                            }
                            qa.ready=true;
                            qa.release=()=>{record();delivered.resolve(html,js);};
                        });
                        if(held)native.fail((...error)=>delivered.reject(...error));
                        return held ? delivered.promise() : native;
                    };
                    document.addEventListener('core_filters/contentUpdated',e=>{
                        const q=window.slBehat;
                        const nodes=Array.from(e.detail?.nodes || []);
                        const structure = '[role=tabpanel],[role=tablist],[data-sl-panel],[data-sl-tablist]';
                        if (nodes.some(n => n instanceof Element && (n.matches(structure) || n.querySelector(structure) ||
                                n.closest(structure + ',[data-sl-variant-content]')))) {
                            q.updates.push(performance.now());
                        }
                    });
                }
                done(true);
            },()=>done(false));
JS, [$labels, get_string('playervariantloading', 'mod_smoothlingua')]);
        $this->check($ready === true, 'Native core/fragment observation could not be installed.');
    }

    /** Снимок видимой панели, активного элемента, меню, адреса и записи истории. */
    private function render_state(): array {
        return $this->evaluate_script(<<<'JS'
            (() => {
                const root=document.querySelector('[data-sl-lesson]');
                const live=document.querySelector('[data-sl-status][role=status]');
                return {html:root?.innerHTML||'', focus:document.activeElement?.outerHTML||'',
                    menu:[...document.querySelectorAll('.dropdown-menu.show')].map(e=>e.id),
                    live:live?.textContent,url:location.href,length:history.length,state:history.state};
            })()
JS);
    }

    /** @When /^I select SmoothLingua "([AB])" and select "([AB])" before releasing the first fragment response$/ */
    public function reorder_reads(string $first, string $next): void {
        $this->observe_actions('managed reads');
        $this->execute_script('window.slBehat.holdNext = ' . json_encode($first) . ';');
        $this->managed_tab_link($first)->click();
        $this->check($this->getSession()->wait(10000, 'window.slBehat.ready === true || !!window.slBehat.gateError')
            && $this->evaluate_script('window.slBehat.ready === true'), 'The original native authorized Fragment did not reach the timing gate.');
        $this->bookmarks['pending'] = $this->evaluate_script(<<<'JS'
            (() => {
                const tabs=[...document.querySelectorAll('a[role=tab]')].filter(a=>['A','B'].includes(a.textContent.trim()));
                const visible=[...document.querySelectorAll('[role=tabpanel]')].filter(p=>p.getClientRects().length && p.innerText.trim());
                return tabs.length===2 && tabs.every(a=>a.href && a.getAttribute('aria-disabled')!=='true' && a.getClientRects().length) && visible.length===0;
            })()
JS);
        $this->managed_tab_link($next)->click();
        $this->check($this->getSession()->wait(10000, "window.slBehat.deliveries.length === 1 && window.slBehat.finalNoticeCount() > 0 &&
            [...document.querySelectorAll('a[role=tab][aria-selected=true]')].some(a=>a.textContent.trim()===" . json_encode($next) . ')'),
            'The later authorized selection was not accepted.');
        $this->bookmarks['beforelate'] = $this->render_state();
        $this->execute_script('window.slBehat.release();');
        $this->check($this->getSession()->wait(3000, 'window.slBehat.deliveries.length === 2'), 'The original held completion did not resolve.');
    }

    /** @Then /^the pending SmoothLingua selection should have hidden its panel and kept both tabs operable$/ */
    public function pending_visible(): void {
        $this->check(($this->bookmarks['pending'] ?? false) === true, 'Pending panel remains visible or a tab cannot be operated.');
    }

    /** @Then /^releasing the stale SmoothLingua response should preserve the recorded DOM, focus, menu, route and history$/ */
    public function stale_unchanged(): void {
        $this->check(isset($this->bookmarks['beforelate']) && $this->bookmarks['beforelate'] === $this->render_state(),
            'Older completion changed the current document, selected route or history.');
    }

    /** @Then /^the denied SmoothLingua view should remain unchanged after its native requests settle$/ */
    public function denied_view_settles(): void {
        $this->fragment_outcome('denied');
        $before = $this->render_state();
        $this->wait_for_pending_js();
        $this->check($before === $this->render_state(), 'Settling native requests changed the denied lesson, focus, menu or history.');
    }

    /** @Then /^the SmoothLingua browser trace should contain these managed read results in delivery order:$/ */
    public function delivery_order(TableNode $table): void {
        $rows = $this->evaluate_script(<<<'JS'
            (() => {
                const q=window.slBehat;
                if(q.errors.length)throw Error(q.errors.join(', '));
                return q.deliveries.map((d,i)=>{
                    const next=q.deliveries[i+1];
                    const updates=(next?.updates??q.updates.length)-d.updates;
                    const notices=(next?.notices??q.finalNoticeCount())-d.notices;
                    const denied=/\bdata-[a-z0-9-]*outcome=["']denied["']/.test(d.html);
                    if (!denied && (!/\bdata-[a-z0-9-]*outcome=["']selected["']/.test(d.html) ||
                            !d.html.includes(d.label + ' material'))) throw Error('Missing authorised branch in actual response ' + d.label);
                    return [d.label, updates===0?'no':(denied?'denied':'yes'),String(updates),String(notices)];
                });
            })()
JS);
        $expected = array_map(static fn(array $r): array => array_values($r), $table->getHash());
        $this->check($expected === $rows, 'Delivered Fragment, actual content updates or final notices differ: ' . json_encode($rows));
    }

    /** @Then /^the revoked B body should never have been made visible during the repeat selection$/ */
    public function no_revoked_panel(): void {
        $valid = $this->evaluate_script('window.slBehat.activations === 1 && window.slBehat.visibility.length > 0 &&
            window.slBehat.visibility.every(value => !value)');
        $this->check($valid, 'The previously selected B body was visible during its repeat selection.');
    }
}
