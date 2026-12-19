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
use mod_smoothlingua\fixture_data;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\import\choices;
use mod_smoothlingua\local\import\deadline;
use mod_smoothlingua\local\import\submissions;
use mod_smoothlingua\local\import\worker;

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');
require_once(__DIR__ . '/../fixture_data.php');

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

    /** Создаёт страницу с явным исходным идентификатором. */
    private function page(string $id, ?string $title, array $nodes): array {
        return compact('id', 'title', 'nodes');
    }

    /**
     * Прогоняет активные порции своего задания через штатный исполнитель импортёра.
     *
     * @param int $jobid Идентификатор принятого импорта.
     * @param int $courseid Идентификатор ожидаемого курса.
     * @param int $userid Пользователь, принявший пакет.
     * @param array<int,int> $scopesections Идентификаторы разделов по sortindex ожидаемых выборов scope.
     */
    public function finish_import(int $jobid, int $courseid, int $userid, array $scopesections = []): void {
        global $DB, $USER;
        $this->fixture_site();
        $this->check($userid > 0 && (int) $USER->id === $userid, 'The active actor must own the fixture import.');
        $this->check($courseid > 0 && $DB->record_exists('course', ['id' => $courseid]),
            "An existing target course is required to finish fixture import $jobid.");
        for ($count = 0; $count < 5000; $count++) {
            $job = $DB->get_record('smoothlingua_import', ['id' => $jobid, 'userid' => $userid], '*', MUST_EXIST);
            $this->check($job->courseid === null || (int) $job->courseid === $courseid,
                "Fixture import $jobid is bound to a different course than $courseid.");
            if ($job->status === 'done') {
                $this->check((int) $job->courseid === $courseid, "Fixture import $jobid completed without the requested course.");
                $this->check((bool) $job->timecleaned, 'Import cleanup did not finish.');
                return;
            }
            if ($job->status === 'awaitingchoice' && $job->pendingaction === 'course') {
                $accepted = choices::submit($jobid, $userid, (int) $job->choiceversion, [
                    'type' => 'course',
                    'courseid' => $courseid,
                    'visible' => null,
                ]);
                $this->check($accepted === 'accepted', "Fixture import $jobid did not accept target course $courseid ($accepted).");
                continue;
            }
            if ($job->status === 'awaitingchoice' && in_array($job->pendingaction, ['root', 'scope'], true)) {
                $this->check((int) $job->courseid === $courseid, "Fixture import $jobid needs a confirmed course before section choices.");
                $this->choose_import_section($job, $courseid, $userid, $scopesections);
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

    /** Подтверждает обычный корневой раздел или явную привязку для данного плана импорта. */
    private function choose_import_section(stdClass $job, int $courseid, int $userid, array $scopesections): void {
        global $DB;
        if ($job->pendingaction === 'root') {
            $sectionid = $DB->get_field('course_sections', 'id', ['course' => $courseid, 'section' => 0], MUST_EXIST);
            $choice = ['type' => 'root', 'sectionid' => (int) $sectionid];
        } else {
            $scopeid = (int) $job->choicescopeid;
            $sortindex = $DB->get_field('smoothlingua_imp_scope', 'sortindex', ['id' => $scopeid, 'importid' => $job->id], MUST_EXIST);
            $sectionid = $scopesections[(int) $sortindex] ?? null;
            $this->check(is_int($sectionid) && $sectionid > 0, "No Behat section for import scope $sortindex.");
            $choice = ['type' => 'scope', 'planscopeid' => $scopeid, 'sectionid' => $sectionid];
        }
        $accepted = choices::submit((int) $job->id, $userid, (int) $job->choiceversion, $choice);
        $this->check($accepted === 'accepted', 'The importer rejected the course section.');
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

    /**
     * Публикует текстовое дерево сценария штатным импортом. Повтор сохраняет исходный ID урока.
     *
     * @param string $name Имя элемента курса.
     * @param string $course Краткое имя курса Moodle.
     * @param TableNode $table Ноды в авторском порядке с родителями перед дочерними нодами.
     * @Given /^the following SmoothLingua lesson "([^"]+)" is published in "([^"]+)":$/
     */
    public function publish_assignment_lesson(string $name, string $course, TableNode $table): void {
        $this->fixture_site();
        $pages = [];
        $positions = [];
        foreach ($table->getHash() as $row) {
            if (($row['include'] ?? '') === 'no') {
                continue;
            }
            $pageid = ($row['page'] ?? '') ?: 'field';
            $count = $row['count'] ?? '';
            if ($count === '') {
                $this->add_assignment_node($pages, $positions, $pageid, $row);
                continue;
            }
            $this->check(
                ctype_digit($count) && (int) $count > 0 && (int) $count <= 100 && $row['type'] === 'speaking',
                'Expected a series of one to one hundred speaking tasks.',
            );
            for ($index = 1; $index <= (int) $count; $index++) {
                $item = $row;
                $item['id'] .= '-' . $index;
                $item['title'] .= ' ' . str_pad((string) $index, 2, '0', STR_PAD_LEFT);
                $this->add_assignment_node($pages, $positions, $pageid, $item);
            }
        }
        $document = [];
        foreach ($pages as $pageid => $children) {
            $document[] = $this->page($pageid, ucfirst($pageid), $this->assignment_nodes($children));
        }
        $source = 'assignment-' . substr(hash('sha256', $course . ':' . $name), 0, 20);
        $this->publish($name, $course, $source, $name, $document, version: $this->next_assignment_revision($course, $source));
    }

    /**
     * Читает фактическую редакцию урока при публикации из другого Behat-контекста.
     *
     * @param string $course Краткое имя курса Moodle.
     * @param string $source Исходный ID урока.
     * @return int Версия входного документа для штатного импортёра.
     */
    private function next_assignment_revision(string $course, string $source): int {
        global $DB;
        $sql = "SELECT content.version
                  FROM {smoothlingua_lesson} lesson
                  JOIN {course} course ON course.id = lesson.courseid
                  JOIN {smoothlingua_content} content ON content.id = lesson.currentcontentid
                 WHERE course.shortname = :course AND lesson.sourcekey = :sourcekey";
        $published = $DB->get_field_sql($sql, ['course' => $course, 'sourcekey' => identity::lesson_key($source)]);
        return (int) $published + 1;
    }

    /**
     * Индексирует строку дерева и проверяет единственность ID и принадлежность родителя странице.
     *
     * @param array $pages Ноды по странице и родителю.
     * @param array $positions Страницы уже описанных ID.
     * @param string $pageid Исходный ID страницы.
     * @param array $row Входные данные ноды.
     */
    private function add_assignment_node(array &$pages, array &$positions, string $pageid, array $row): void {
        $id = $row['id'];
        $parent = $row['parent'];
        $this->check($id !== '' && !isset($positions[$id]), "Repeated or empty node ID: $id.");
        $this->check($parent === '' || ($positions[$parent] ?? null) === $pageid, "Unknown parent $parent on $pageid.");
        $positions[$id] = $pageid;
        $pages[$pageid][$parent][] = $row;
    }

    /**
     * Собирает дочерние ноды в авторском порядке.
     *
     * @param array $children Ноды, сгруппированные по исходному ID родителя.
     * @param string $parent Исходный ID родителя или пустая строка для корней страницы.
     * @return list<array> Ноды схемы Lesson.
     */
    private function assignment_nodes(array $children, string $parent = ''): array {
        $nodes = [];
        foreach ($children[$parent] ?? [] as $row) {
            $id = $row['id'];
            $title = $row['title'];
            $nested = $this->assignment_nodes($children, $id);
            $nodes[] = match ($row['type']) {
                'variants', 'variant', 'step' => $this->titled($id, $row['type'], $title, $nested),
                'task', 'speaking' => $this->assignment_task($id, $title, $nested, $row['type'] === 'speaking'),
                'text', 'answerKey' => $this->node($id, $row['type'], [$this->datum('body', $title)], $nested),
                'question' => $this->assignment_question($id, $title, $row['answer'] ?? ''),
                'file' => $this->node($id, 'media', [[
                    'type' => 'media',
                    'role' => 'body',
                    'value' => ['fileName' => "$id.txt", 'mimeType' => 'text/plain', 'content' => base64_encode($title)],
                    'answers' => [],
                    'hint' => '',
                ]]),
                default => throw new RuntimeException('Unknown authored test node type: ' . $row['type']),
            };
        }
        return $nodes;
    }

    /**
     * Выводит свойство пошаговой работы из явно описанных дочерних шагов.
     *
     * @param string $id Исходный ID упражнения.
     * @param string $title Заголовок упражнения.
     * @param list<array> Дочерние ноды.
     * @param bool $speaking Принадлежность упражнения к речевой практике.
     * @return array Нода схемы Lesson.
     */
    private function assignment_task(string $id, string $title, array $nested, bool $speaking): array {
        $flags = $speaking ? ['speaking' => true] : [];
        if (in_array('step', array_column($nested, 'type'), true)) {
            $flags['stepped'] = true;
        }
        return $this->titled($id, 'task', $title, $nested, $flags);
    }

    /**
     * Формирует текстовый вопрос, которому можно задать автоматически проверяемый ответ.
     *
     * @param string $id Исходный ID вопроса.
     * @param string $title Текст вопроса.
     * @param string $answer Проверяемый ответ или пустая строка.
     * @return array Нода схемы Lesson.
     */
    private function assignment_question(string $id, string $title, string $answer): array {
        $data = $this->datum('body', $title);
        $data['answers'] = $answer === '' ? [] : [$answer];
        return $this->node($id, 'question', [$data], [], ['checkable' => $answer !== '']);
    }

    /**
     * @Given /^the SmoothLingua submission fixture "([a-z0-9-]+)" is published as "([^"]+)" in course "([^"]+)"$/
     */
    public function submission_fixture(string $key, string $name, string $course): void {
        $this->publish_fixture('submission/' . $key, $name, $course, $name);
    }

    /** Публикует исходное дерево корпуса, сохраняя обычную сборку и импорт ZIP. */
    private function publish_fixture(string $scenario, string $name, string $course, string $title): void {
        $key = "behat/$scenario.json";
        $document = fixture_data::json($key);
        if (!is_string($document['id'] ?? null) || !array_key_exists('subtitle', $document)
                || !is_array($document['pages'] ?? null) || $document['pages'] === []) {
            throw fixture_data::missing($key, 'ожидаются идентификатор, подзаголовок и страницы');
        }
        $pages = $document['pages'];
        foreach ($pages as &$page) {
            $page['nodes'] = $this->fixture_nodes($page['nodes']);
        }
        $this->publish($name, $course, $document['id'], $title, $pages, $document['subtitle']);
    }

    /** Вкладывает байты файлов и восстанавливает объект flags по входной схеме Lesson. */
    private function fixture_nodes(array $nodes): array {
        foreach ($nodes as &$node) {
            $node['flags'] = (object) $node['flags'];
            $node['nodes'] = $this->fixture_nodes($node['nodes']);
            foreach ($node['data'] as &$data) {
                if ($data['type'] !== 'media') {
                    continue;
                }
                $source = $data['value']['source'];
                $bytes = match ($source) {
                    'pcm' => $this->wav(),
                    'truncated-pcm' => substr($this->wav(), 0, 40),
                    default => fixture_data::bytes('assets/behat/' . $source),
                };
                $data['value']['content'] = base64_encode($bytes);
                unset($data['value']['source']);
            }
        }
        return $nodes;
    }

    /** Публикует новую версию. Формат singleactivity включается после импорта, который принимает только topics. */
    private function publish(
        string $name,
        string $shortcourse,
        string $id,
        string $title,
        array $pages,
        ?string $subtitle = null,
        ?int $version = null,
    ): void {
        global $CFG, $DB, $USER;
        $this->fixture_site();
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/filelib.php');
        $course = $DB->get_record('course', ['shortname' => $shortcourse], '*', MUST_EXIST);
        $version ??= ($this->lessons[$name]->version ?? 0) + 1;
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
        $this->publish_fixture('navigation', $name, $course, $title === '' ? $name : $title);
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

    /**
     * @When /^I save my SmoothLingua profile navigation as "(contents|panel)" through Moodle preferences$/
     */
    public function save_navigation_mode(string $mode): void {
        $preferences = new moodle_url('/user/preferences.php');
        $playerlink = 'a[href*="/mod/smoothlingua/preferences.php"][href*="section=player"]';
        $selector = 'select[name="navigationmode"]';
        $this->getSession()->visit($preferences->out(false));
        $this->find('css', $playerlink)->click();
        if ($this->running_javascript()) {
            $this->find('css', $selector)->selectOption($mode);
            $this->find('css', 'input[name="submitbutton"], button[name="submitbutton"]')->click();
        } else {
            behat_mod_smoothlingua_preferences::submit_browserkit_player_form($this->getSession(), $mode);
        }
        $this->spin(
            fn(): bool => $preferences->compare(new moodle_url($this->getSession()->getCurrentUrl()), URL_MATCH_BASE),
            exception: new RuntimeException('Moodle did not return to the current user preferences after saving navigation.'),
        );
        $this->find('css', $playerlink)->click();
        $this->check($this->find('css', $selector)->getValue() === $mode, 'The profile did not retain the selected navigation mode.');
        $this->getSession()->visit($preferences->out(false));
    }

    /**
     * @When /^I choose the Moodle plain text editor in my user preferences$/
     */
    public function use_plain_editor(): void {
        $preferences = new moodle_url('/user/preferences.php');
        $editorlink = 'a[href*="/user/editor.php"]';
        $selector = 'select[name="preference_htmleditor"]';
        $this->getSession()->visit($preferences->out(false));
        $this->find('css', $editorlink)->click();
        $this->find('css', $selector)->selectOption('textarea');
        $this->find('css', 'input[name="submitbutton"], button[name="submitbutton"]')->click();
        $this->spin(
            fn(): bool => $preferences->compare(new moodle_url($this->getSession()->getCurrentUrl()), URL_MATCH_BASE),
            exception: new RuntimeException('Moodle did not return to the current user preferences after saving the editor.'),
        );
        $this->find('css', $editorlink)->click();
        $this->check($this->find('css', $selector)->getValue() === 'textarea', 'The profile did not retain the plain text editor.');
        $this->getSession()->visit($preferences->out(false));
    }

    /**
     * @When /^I open the SmoothLingua settings drawer$/
     */
    public function open_settings_drawer(): void {
        $drawer = $this->find('css', '[data-sl-settings]');
        if (!$drawer->isVisible()) {
            $toggle = $this->find('css', 'button[data-action="toggle"][data-target="theme_boost-drawers-blocks"]');
            $this->ensure_node_is_visible($toggle);
            $toggle->click();
        }
        $this->spin(fn(): bool => $drawer->isVisible(), exception: new RuntimeException('The setting block is not visible.'));
    }

    /**
     * @When /^I re-open the SmoothLingua drawer using the Moodle controls$/
     */
    public function reopen_drawer(): void {
        $this->open_settings_drawer();
        $this->find('css', '#theme_boost-drawers-blocks button[data-action="closedrawer"]')->click();
        $this->spin(fn(): bool => !$this->find('css', '[data-sl-settings]')->isVisible());
        $this->open_settings_drawer();
    }

    /**
     * @Then /^the SmoothLingua navigation mode should be "(contents|panel)"$/
     */
    public function navigation_mode(string $mode): void {
        $page = $this->getSession()->getPage();
        $root = $this->find('css', '[data-sl-lesson]');
        $hascontents = $mode === 'contents';
        $this->check($root->getAttribute('data-sl-navigation-mode') === $mode, 'Incorrect lesson navigation mode.');
        $this->check(count($page->findAll('css', '[data-sl-nav]')) === (int) $hascontents, 'Incorrect contents count.');
        $this->check(count($root->findAll('css', '[data-sl-page-select] select[name="jump"]')) === (int) !$hascontents,
            'Incorrect page selector count.');
        $this->check($root->findAll('css', '[data-sl-preference], [data-sl-settings], [data-sl-statistics]') === [],
            'A drawer control was duplicated in the lesson body.');
    }

    /**
     * @Then /^the SmoothLingua drawer should list "(contents|panel)" blocks in "(en|ru)"$/
     */
    public function drawer_blocks(string $mode, string $language): void {
        $this->navigation_mode($mode);
        $this->document_language($language);
        $expected = $language === 'en' ? ['Contents', 'Statistics', 'Settings'] : ['Содержание', 'Статистика', 'Настройки'];
        if ($mode === 'panel') {
            array_shift($expected);
        }
        $selectors = '.block_smoothlingua_toc, .block_smoothlingua_statistics, .block_smoothlingua_settings';
        $blocks = $this->getSession()->getPage()->findAll('css', $selectors);
        $titles = [];
        foreach ($blocks as $block) {
            $title = $block->find('css', 'h2, h3, h4, h5, h6');
            $this->check($block->isVisible() && $title !== null && $title->isVisible(), 'Missing visible drawer heading.');
            $titles[] = $title->getText();
        }
        $this->check($expected === $titles, 'Incorrect drawer block order or title.');
    }

    /**
     * @Then /^the SmoothLingua "(contents|panel)" navigation should show only "([^"]+)" as the current page$/
     */
    public function selected_navigation_title(string $mode, string $expected): void {
        $this->navigation_mode($mode);
        $page = $this->getSession()->getPage();
        $selector = $mode === 'contents' ? '[data-sl-nav] a[aria-current="page"]' : '[data-sl-page-select] option[selected]';
        $current = $page->findAll('css', $selector);
        $this->check(count($current) === 1 && $current[0]->getText() === $expected, 'Incorrect active navigation title.');
        $navigation = $this->find('css', $mode === 'contents' ? '[data-sl-nav]' : '[data-sl-page-select]');
        $this->check(preg_match('/(?:\(Completed\)|\(завершено\)|%|practice pages completed)/u', $navigation->getText()) === 0,
            'A completion label or progress counter leaked into page navigation.');
    }

    /**
     * @Then /^the SmoothLingua document language should be "(en|ru)"$/
     */
    public function document_language(string $language): void {
        $actual = $this->find('css', 'html')->getAttribute('lang');
        $this->check($actual === $language, 'Incorrect language of the Moodle document: ' . $actual);
    }

    /**
     * @When /^I select SmoothLingua page "([^"]+)" in the "(contents|panel)" navigation$/
     */
    public function select_lesson_page(string $label, string $mode): void {
        if ($mode === 'contents') {
            if ($this->running_javascript()) {
                $this->open_settings_drawer();
            }
            $this->find('named_exact', ['link', $label], false, $this->find('css', '[data-sl-nav]'))->click();
            return;
        }
        $form = $this->find('css', '[data-sl-page-select] form');
        $this->check($form->getAttribute('method') === 'post' && str_ends_with($form->getAttribute('action') ?? '', '/course/jumpto.php')
            && $form->find('css', 'input[name="sesskey"]')?->getValue() !== null, 'The page selector must use the Moodle form.');
        $select = $this->find('css', 'select[name="jump"]', false, $form);
        $id = $select->getAttribute('id');
        $this->check($id !== null && $id !== '' && count($form->findAll('css', 'label[for="' . $id . '"]')) === 1,
            'The page selector needs one linked label.');
        $before = $this->getSession()->getCurrentUrl();
        $select->selectOption($label);
        $this->check($before === $this->getSession()->getCurrentUrl(), 'Selecting a page unexpectedly navigated.');
        $submit = $this->find('css', 'input[type="submit"]', false, $form);
        $locale = $this->find('css', 'html')->getAttribute('lang');
        $this->check($submit->getValue() === ($locale === 'ru' ? 'Показать' : 'Show'), 'Incorrect page selector button name.');
        $submit->click();
    }

    /**
     * @Then /^the SmoothLingua page heading should be "([^"]+)"$/
     */
    public function page_heading(string $expected): void {
        $heading = $this->find('css', '[data-sl-protected] > h3[id][tabindex="-1"]');
        $this->check($heading->getText() === $expected, 'Incorrect current page heading.');
        $id = $heading->getAttribute('id');
        $this->check(count($this->getSession()->getPage()->findAll('css', 'a[href="#' . $id . '"]')) === 1,
            'The page heading needs one skip link.');
    }

    /**
     * @When /^I follow the SmoothLingua footer "(previous|next)"$/
     */
    public function follow_lesson_footer(string $direction): void {
        $rel = $direction === 'previous' ? 'prev' : 'next';
        $link = $this->find('css', '[data-sl-footer-navigation] nav a[rel="' . $rel . '"]');
        if ($this->running_javascript()) {
            $link->focus();
            $this->execute('behat_general::i_press_named_key', ['', 'enter']);
        } else {
            $link->click();
        }
    }

    /**
     * @Then /^the SmoothLingua footer should list these targets:$/
     */
    public function footer_targets(TableNode $table): void {
        $expected = $table->getHash();
        $footer = $this->find('css', '[data-sl-footer-navigation]');
        $this->check(count($footer->findAll('css', 'nav')) === (int) ($expected !== []), 'Incorrect footer landmark count.');
        $links = $footer->findAll('css', 'nav a');
        $this->check(count($links) === count($expected), 'Incorrect footer link count.');
        foreach ($links as $index => $link) {
            $row = $expected[$index];
            $url = new moodle_url($link->getAttribute('href'));
            $this->check($link->getAttribute('rel') === $row['rel'] && $link->getText() === $row['label'],
                'Incorrect footer direction or label.');
            $this->check($url->get_path() === '/mod/smoothlingua/view.php'
                && array_diff(array_keys($url->params()), ['id', 'page']) === []
                && (string) $url->get_param('id') === (string) $this->lessons[$row['activity']]->cmid
                && $url->get_param('page') === hash('sha256', $row['page']), 'Incorrect footer URL.');
        }
    }

    /**
     * @Given /^the SmoothLingua lesson "([^"]+)" with one page is published in "([^"]+)"$/
     */
    public function publish_single_page(string $name, string $course): void {
        $id = strtolower(str_replace(' ', '-', $name));
        $page = $this->page($id, $name, [$this->body($id . '-note', 'text', $name . ' material')]);
        $this->publish($name, $course, $id, $name, [$page]);
    }

    /**
     * @Given /^the test user "([^"]+)" has Moodle profile language "(en|ru)"$/
     */
    public function fixture_language(string $username, string $language): void {
        $this->fixture_site();
        $user = \core\user::get_user_by_username($username, 'id', null, MUST_EXIST);
        $user->lang = $language;
        \core\user::update_user($user, false);
    }

    /**
     * @When /^I enter the SmoothLingua lesson "([^"]+)" from course format "(topics|singleactivity)"$/
     */
    public function enter_from_course(string $name, string $format): void {
        if ($format === 'topics') {
            $this->find('named_exact', ['link', $name])->click();
        }
        $cmid = $this->find('css', '[data-sl-lesson]')->getAttribute('data-sl-cmid');
        $this->check($cmid === (string) $this->lessons[$name]->cmid, 'The course opened the wrong lesson.');
    }

    /**
     * @Then /^the SmoothLingua primary heading should be "([^"]*)"$/
     */
    public function primary_heading(string $expected): void {
        $headings = $this->getSession()->getPage()->findAll('css', 'h1');
        $this->check(count($headings) === 1 && $headings[0]->getText() === $expected,
            'Expected one literal H1 for the published lesson title.');
    }

    /**
     * @When /^I follow the "([^"]+)" course breadcrumb$/
     */
    public function follow_course_breadcrumb(string $course): void {
        global $DB;
        $courseid = $DB->get_field('course', 'id', ['shortname' => $course], MUST_EXIST);
        $link = $this->find('css', '.breadcrumb a[href*="/course/view.php?id=' . $courseid . '"]');
        $this->ensure_node_is_visible($link);
        $link->click();
    }

    /**
     * @Given /^the SmoothLingua lesson "([^"]+)" uses the Moodle course format "(topics|social)"$/
     */
    public function fixture_course_format(string $name, string $format): void {
        global $CFG;
        $this->fixture_site();
        require_once($CFG->dirroot . '/course/lib.php');
        update_course((object) ['id' => $this->lessons[$name]->courseid, 'format' => $format]);
    }

    /**
     * @Given /^Moodle places SmoothLingua lesson "([^"]+)" before "([^"]+)"$/
     */
    public function place_lesson_before(string $name, string $before): void {
        $this->fixture_site();
        $lesson = $this->lessons[$name];
        $destination = $this->lessons[$before];
        $this->check($lesson->courseid === $destination->courseid, 'Both lessons must belong to the same fixture course.');
        $actions = \core_courseformat\formatactions::cm($lesson->courseid);
        $this->check($actions->move_before($lesson->cmid, $destination->cmid), 'Moodle could not move the fixture lesson.');
    }

    /**
     * @Given /^Moodle places SmoothLingua lesson "([^"]+)" inside subsection "([^"]+)" after lesson "([^"]+)"$/
     */
    public function place_lesson_in_subsection(string $name, string $subsection, string $after): void {
        $this->fixture_site();
        $lesson = $this->lessons[$name];
        $before = $this->lessons[$after];
        $this->check($lesson->courseid === $before->courseid, 'Both lessons must belong to the same fixture course.');
        $section = behat_util::get_data_generator()->create_module('subsection', ['course' => $lesson->courseid, 'name' => $subsection]);
        $subsectioncmid = (int) $section->cmid;
        $actions = \core_courseformat\formatactions::cm($lesson->courseid);
        $this->check($actions->move_before($before->cmid, $subsectioncmid), 'Moodle could not place the first lesson.');
        $target = get_fast_modinfo($lesson->courseid)->get_cm($subsectioncmid)->get_delegated_section_info();
        $this->check($target !== null && $actions->move_end_section($lesson->cmid, (int) $target->id),
            'Moodle could not place the next lesson in its subsection.');
    }

    /**
     * @When /^the mounted Cedar lesson becomes stale because of "(revoked access|a revised owner)"$/
     */
    public function stale_cedar_view(string $reason): void {
        if ($reason === 'revoked access') {
            $this->execute('behat_mod_smoothlingua_assignment_player::prohibit_capability', ['view', 'student', 'Cedar fieldwork']);
            return;
        }
        $this->execute('behat_mod_smoothlingua_assignment_player::watch_revision_refresh');
        $lesson = $this->lessons['Cedar fieldwork'];
        $doc = $lesson->doc;
        $task = &$doc['pages'][0]['nodes'][0]['nodes'][1];
        $this->check($task['id'] === 'sharedjob', 'Unexpected common work fixture.');
        $task['id'] = 'newshared';
        $task['data'][0]['value'] = 'Updated common work';
        $this->publish('Cedar fieldwork', $lesson->shortcourse, $doc['id'], $doc['title'], $doc['pages']);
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
     * @Given /^the following SmoothLingua exercise attempts exist in "([^"]+)" using "([a-z-]+)"$/
     */
    public function attempts(string $name, string $input): void {
        foreach ($this->input_rows($input, ['username', 'exercise', 'completed', 'peerreviewed', 'teacherreviewed']) as $row) {
            $attempt = $this->attempt($name, $row['exercise'], $row['username'], 1, true, [
                'iscomplete' => (int) $row['completed'], 'ispeerreviewed' => (int) $row['peerreviewed'],
                'isteacherreviewed' => (int) $row['teacherreviewed'],
            ]);
            if (in_array($row['exercise'], ['oak', 'elm'], true)) {
                $response = $this->response($name, $row['exercise'] . '-question', $attempt, 'question', null, null);
                $this->value($response, 1, ['textvalue' => fixture_data::cases('behat/revisions.json', ['recorded-observation'])['recorded-observation']]);
            }
        }
    }

    /** Читает полные строки входной таблицы до выполнения первого действия сценария. */
    private function input_rows(string $input, array $columns): array {
        $key = "behat/$input.json";
        $rows = fixture_data::json($key);
        if (!is_array($rows) || !array_is_list($rows) || $rows === []) {
            throw fixture_data::missing($key, 'ожидается непустая таблица');
        }
        foreach ($rows as $row) {
            if (!is_array($row) || array_keys($row) !== $columns || count(array_filter($row, 'is_string')) !== count($columns)) {
                throw fixture_data::missing($key, 'неверный набор столбцов');
            }
        }
        return $rows;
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
        $this->publish_fixture('widgets', $name, $course, $name);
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
     * @Given /^the SmoothLingua widget lesson "([^"]+)" has these recorded responses using "([a-z-]+)"$/
     */
    public function recorded_responses(string $name, string $input): void {
        $responses = [];
        foreach ($this->input_rows($input, ['learner', 'exercise', 'attempt', 'input', 'text', 'mark', 'correct', 'total', 'completed']) as $row) {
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
     * @Given /^the SmoothLingua widget lesson "([^"]+)" has these accepted choices and placements for "([^"]+)" using "([a-z-]+)"$/
     */
    public function recorded_choices(string $name, string $username, string $input): void {
        foreach ($this->input_rows($input, ['exercise', 'type', 'input', 'choice', 'place', 'itemlabel', 'choicelabel', 'mark', 'correct', 'total']) as $row) {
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
            $node = $this->body('changing-input', 'multifill', fixture_data::cases('behat/revisions.json', [$mode])[$mode]);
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
        $input = fixture_data::cases('behat/revisions.json', ['moved-question', 'moved-answer', 'new-owner-key']);
        $question = $this->body('moved-input', 'question', $input['moved-question']);
        $this->republish($name, [$this->titled('old-home', 'task', $before, [$question]), $this->titled('new-home', 'task', $after)]);
        $attempt = $this->attempt($name, 'old-home', $username, 1, true, ['iscomplete' => 1]);
        $this->value($this->response($name, 'moved-input', $attempt, 'question', null, null), 1, ['textvalue' => $input['moved-answer']]);
        $this->republish($name, [$this->titled('old-home', 'task', $before), $this->titled('new-home', 'task', $after,
            [$question, $this->body('new-key', 'answerKey', $input['new-owner-key'])])]);
    }

    /** Выполняет наблюдение в пределах элемента, выбранного семантическим заголовком упражнения. */
    private function exercise_js(string $title, string $body, array $args = []): mixed {
        $name = json_encode($title, JSON_THROW_ON_ERROR);
        $values = json_encode($args, JSON_THROW_ON_ERROR);
        return $this->evaluate_script("(function(args) {
            const toggle = [...document.querySelectorAll('[data-sl-entry=exercise] button')].find(button =>
                button.textContent.trim() === $name || button.getAttribute('aria-label') === $name
                || (button.hasAttribute('data-sl-disclosure')
                    && button.querySelector('[data-sl-card-title-text]')?.textContent.trim() === $name));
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

    /**
     * @Given /^the SmoothLingua materials lesson is published as "([^"]+)" in course "([^"]+)"$/
     */
    public function materials_lesson(string $name, string $course): void {
        $this->publish_fixture('materials', $name, $course, $name);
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
     * @Given /^I start observing SmoothLingua widget actions$/
     */
    public function observe_actions(): void {
        $this->execute_script(<<<'JS'
            const qa = window.slBehat = {requests: [], events: [], notices: [], errors: [], fields: new Set(),
                edits: new Map(), local: new Map(Object.entries(localStorage)), session: new Map(Object.entries(sessionStorage))};
            const lesson = document.querySelector('[data-sl-lesson][data-sl-contextid]');
            const autosave = 'tiny_autosave_update_session';

            function matchesMoodleEditor(method, url, body, credentials) {
                const config = window.M?.cfg;
                const route = config?.wwwroot && new URL(config.wwwroot + '/lib/ajax/service.php');
                const session = url.searchParams.getAll('sesskey');
                if (!route || url.pathname !== route.pathname || method !== 'POST' || credentials !== 'same-origin'
                        || !config.sesskey || session.length !== 1 || session[0] !== config.sesskey
                        || url.searchParams.get('info') !== autosave) {
                    return false;
                }
                let calls;
                try { calls = JSON.parse(body); } catch { return false; }
                const call = Array.isArray(calls) && calls.length === 1 ? calls[0] : null;
                const args = call?.args;
                if (call?.index !== 0 || call.methodname !== autosave || !args
                        || Object.keys(args).sort().join(',') !== 'contextid,drafttext,elementid,pagehash,pageinstance'
                        || typeof args.drafttext !== 'string' || typeof args.elementid !== 'string' || !lesson
                        || !Number.isSafeInteger(args.contextid) || args.contextid <= 0
                        || String(args.contextid) !== lesson.dataset.slContextid) {
                    return false;
                }
                const field = document.getElementById(args.elementid);
                const editor = window.tinyMCE?.get(args.elementid);
                return Boolean(field?.matches('textarea[data-sl-answer-editor="tiny"][data-sl-logical-field-id]')
                    && field.closest('[data-sl-lesson]') === lesson && editor?.targetElm === field
                    && editor.options.get('moodle:contextid') === args.contextid
                    && editor.options.get('tiny_autosave/plugin:pagehash') === args.pagehash
                    && editor.options.get('tiny_autosave/plugin:pageinstance') === args.pageinstance);
            }

            function inspect(method, url, body, credentials = '') {
                const u = new URL(url, location.href);
                if (u.origin !== location.origin) return;
                const text = typeof body === 'string' ? body : body instanceof URLSearchParams ? body.toString() : '';
                const verb = method.toUpperCase();
                const query = u.searchParams.get('info');
                if (query?.split(',').includes(autosave) || /"methodname"\s*:\s*"tiny_autosave_update_session"/.test(text)) {
                    qa.requests.push({method: verb, path: u.pathname, query: autosave, body: '',
                        editorAutosave: matchesMoodleEditor(verb, u, text, credentials)});
                    return;
                }
                qa.requests.push({method: verb, path: u.pathname, query, body: text});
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
                            window.slBehat.inspect(...this.slBehatRequest,body);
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
                        window.slBehat.inspect(init?.method || input.method || 'GET', input.url || input, init?.body,
                            init?.credentials ?? input.credentials);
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
     * Запрещает учебные записи и перенос черновика. По явному шагу учитывает отдельно штатный TinyMCE.
     *
     * @param string $editorautosave Суффикс шага для наблюдения за собственным TinyMCE.
     * @Then /^the SmoothLingua widget actions should have made no learning writes or persistent drafts( except for bound Moodle TinyMCE autosave)?$/
     */
    public function no_widget_writes(string $editorautosave = ''): void {
        $allow = json_encode($editorautosave !== '', JSON_THROW_ON_ERROR);
        $script = <<<'JS'
            ((allowEditorAutosave) => {
                const q = window.slBehat;
                if (!q) return 'Missing observation';
                if(q.errors.length) return q.errors.join(', ');
                const safeCore = new Set(['core_get_fragment','core_get_string','core_get_strings','core_get_component_strings',
                    'core_output_load_template_with_dependencies','core_user_update_user_preferences','core_session_touch']);
                const drafts = [...new Set([...q.fields, ...q.edits.values()])].filter(Boolean);
                for (const r of q.requests) {
                    if (Object.hasOwn(r, 'editorAutosave')) {
                        if (allowEditorAutosave && r.editorAutosave === true) continue;
                        return 'Unexpected or unbound Moodle TinyMCE autosave';
                    }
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
            })
JS;
        $reason = $this->evaluate_script("$script($allow)");
        $this->check($reason === '', 'Unexpected learning action, posted field, or persistent draft: ' . $reason);
    }

    /**
     * @Then /^the SmoothLingua protected content, lesson heading and both lesson navigations should be unavailable$/
     */
    public function content_unavailable(): void {
        $this->spin(fn(): bool => (bool) $this->evaluate_script(<<<'JS'
            (() => {
                const exit = document.querySelector('[data-sl-lesson] [data-sl-exit]:not([hidden])');
                const inaccessible = selector => [...document.querySelectorAll(selector)]
                    .every(node => node.hidden && node.inert);
                return !!exit?.getClientRects().length
                    && ![...document.querySelectorAll('h1')].some(node => node.textContent.includes('Cedar fieldwork'))
                    && !document.querySelector('[data-sl-entry], [data-sl-page-select], [data-sl-footer-navigation]')
                    && inaccessible('[data-sl-nav], [data-sl-statistics], [data-sl-settings]')
                    && !document.querySelector('[role="main"]')?.textContent.includes('Common field notice');
            })()
JS), exception: new RuntimeException('The protected view did not conceal the lesson and show its exit.'));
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
     * Сверяет раскрытие по исходным ID материала или принятого ключа, включая скрытые оболочки.
     *
     * @param TableNode $cards Исходные ID нод и ожидаемые значения aria-expanded.
     * @Then /^the SmoothLingua authored disclosures should be:$/
     */
    public function authored_disclosures(TableNode $cards): void {
        foreach ($cards->getRows() as [$source, $expanded]) {
            $identity = json_encode([$source, hash('sha256', $source), $expanded], JSON_THROW_ON_ERROR);
            $this->spin(fn(): bool => (bool) $this->evaluate_script(<<<JS
                (([source, locator, expanded]) => {
                    const lesson = document.querySelector('[data-sl-lesson]');
                    if (!lesson) return false;
                    const nodes = [...lesson.querySelectorAll('[data-sl-node-source="' + CSS.escape(source) + '"]')];
                    const links = [...lesson.querySelectorAll('a[href]')].filter(link => {
                        const url = new URL(link.href, location.href);
                        return url.pathname.endsWith('/mod/smoothlingua/card.php') && url.searchParams.get('node') === locator;
                    });
                    const owner = nodes[0] ?? links[0]?.closest('[data-sl-entry]');
                    const buttons = [...(owner?.querySelectorAll('button[data-sl-disclosure]') ?? [])]
                        .filter(button => button.closest('[data-sl-entry]') === owner);
                    const id = buttons[0]?.getAttribute('aria-controls');
                    const panel = id ? document.getElementById(id) : null;
                    return nodes.length <= 1 && buttons.length === 1
                        && owner.contains(panel) && buttons[0].getAttribute('aria-expanded') === expanded
                        && panel.hidden === (expanded === 'false')
                        && document.querySelectorAll('[id="' + CSS.escape(id) + '"]').length === 1;
                })($identity)
                JS), exception: new RuntimeException("Disclosure $source did not reach aria-expanded=$expanded."));
        }
    }

    /**
     * Проверяет штатный запрос ветви по наблюдению браузера вокруг действий ученика.
     *
     * @Then /^the browser should have requested a native SmoothLingua work variant$/
     */
    public function requested_work_variant(): void {
        $this->check((bool) $this->evaluate_script(<<<'JS'
            window.slBehat?.requests.some(request => request.method === 'POST'
                && request.path.endsWith('/lib/ajax/service.php')
                && request.body.startsWith('[') && JSON.parse(request.body).some(call =>
                    call.methodname === 'core_get_fragment' && call.args?.component === 'mod_smoothlingua'
                    && call.args?.callback === 'work_variant'))
            JS), 'The branch button did not request a native SmoothLingua work_variant fragment.');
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
     * Проверяет единственное объявление об изменении ответа после ухода из поля.
     *
     * @Then /^I should receive one SmoothLingua answer changed announcement$/
     */
    public function answer_changed_announcement(): void {
        $expected = get_string('playeranswerchanged', 'mod_smoothlingua');
        $literal = json_encode($expected, JSON_THROW_ON_ERROR);
        $this->check(
            $this->getSession()->wait(3000, "document.querySelector('[data-sl-status]')?.textContent.trim() === $literal"),
            'The lesson did not announce the changed answer.',
        );
        $notes = $this->evaluate_script('window.slBehatAV.notes');
        $this->check($notes === [$expected], 'Expected one answer changed announcement: ' . json_encode($notes));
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
     * @Given /^the SmoothLingua widget lesson "([^"]+)" has prepared blanks with one damaged sibling$/
     */
    public function prepared_widgets(string $name): void {
        global $DB;
        $lesson = $this->lessons[$name];
        $this->publish_fixture('prepared-widgets', $name, $lesson->shortcourse, $lesson->doc['title']);
        $contentid = $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $lesson->lessonid], MUST_EXIST);
        $placement = $DB->get_field('smoothlingua_nodecontent', 'id', [
            'contentid' => $contentid, 'nodeid' => $this->nodeid($name, 'broken-blanks-input'),
        ], MUST_EXIST);
        $DB->delete_records('smoothlingua_data', ['nodecontentid' => $placement, 'datarole' => 'gap']);
    }

    /**
     * Повреждает маркер единственной текущей публикации тестового урока.
     *
     * @param string $name Имя урока в сценарии.
     * @Given /^the current SmoothLingua publication of "([^"]+)" has a damaged format marker$/
     */
    public function damage_current_format(string $name): void {
        global $DB;
        $this->fixture_site();
        $lessonid = $this->lessons[$name]->lessonid;
        $contentid = $DB->get_field('smoothlingua_lesson', 'currentcontentid', ['id' => $lessonid], MUST_EXIST);
        $DB->set_field('smoothlingua_content', 'renderformat', 'damaged', ['id' => $contentid, 'lessonid' => $lessonid]);
    }

    /**
     * Проверяет ожидаемую страницу ошибки Moodle, сохраняя исходный документ для hooks Behat.
     *
     * @param string $name Имя урока в сценарии.
     * @param string $prompt Авторский текст, который сервер не должен раскрыть.
     * @Then /^reading SmoothLingua lesson "([^"]+)" should reject the damaged publication and omit "([^"]+)"$/
     */
    public function reject_damaged_publication(string $name, string $prompt): void {
        $url = new moodle_url('/mod/smoothlingua/view.php', ['id' => $this->lessons[$name]->cmid]);
        $address = $url->out(false);
        $response = $this->http_read($address);
        $doc = \Dom\HTMLDocument::createFromString($response['text'], LIBXML_NOERROR, 'UTF-8');
        $error = $doc->querySelector('div[data-rel="fatalerror"]');
        $text = $error?->querySelector('.errormessage')?->textContent;
        $link = $error?->querySelector('.errorcode a')?->getAttribute('href');
        $message = get_string('invalidcontentlink', 'mod_smoothlingua');
        $this->check($response['status'] === 404 && $response['url'] === $address && $text === $message
            && str_ends_with($link ?? '', '/error/mod_smoothlingua/invalidcontentlink'), 'Expected the Moodle content link error.');
        $this->check($doc->querySelector('[data-sl-lesson],[data-sl-entry],[data-sl-page-select],.block_smoothlingua_toc nav') === null
            && !str_contains($response['text'], $prompt),
            'The refused publication exposed lesson content.');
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
     * @When /^I operate the SmoothLingua ordering in "([^"]+)" by keyboard using "([a-z-]+)"$/
     */
    public function order_keys(string $title, string $input): void {
        foreach ($this->input_rows($input, ['control', 'key']) as $row) {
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
}
