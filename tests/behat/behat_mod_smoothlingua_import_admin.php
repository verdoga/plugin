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

use Behat\Gherkin\Node\TableNode;
use Behat\Mink\Selector\Xpath\Escaper;
use core\context\system;
use core\cron;
use core\task\manager;
use mod_smoothlingua\task\process_import_piece;
use mod_smoothlingua\local\import\workspace_path;

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Готовит пакеты и проверяет адреса и артефакты импорта.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_import_admin extends behat_base {
    /** @var array<string, int> ID пакетов сценария, в том числе удалённых. */
    private static array $imports = [];

    /** @var array<string,array{course:int,lesson:int,cm:int,content:int,source:string}> Публикации сценария. */
    private static array $publications = [];

    /** @var array<string,array{url:string,fields:array<string,string>}> Снимки форм реального интерфейса. */
    private static array $forms = [];

    /**
     * Сбрасывает состояние, общее для прямых и вызванных из других контекстов шагов.
     *
     * @BeforeScenario
     */
    public function reset_import_scenario(): void {
        self::$imports = [];
        self::$publications = [];
        self::$forms = [];
    }

    /**
     * Создаёт строки журнала без запуска фоновой работы.
     *
     * @param TableNode $table Пакеты, их владельцы, курсы и состояния журнала.
     * @Given /^the following SmoothLingua import summaries exist:$/
     */
    public function import_summaries(TableNode $table): void {
        global $DB;

        $now = time();
        foreach ($table->getHash() as $index => $row) {
            self::$imports[$row['package']] = (int) $DB->insert_record('smoothlingua_import', [
                'userid' => $DB->get_field('user', 'id', ['username' => $row['owner']], MUST_EXIST),
                'courseid' => $DB->get_field('course', 'id', ['shortname' => $row['course']], MUST_EXIST),
                'draftitemid' => $index + 1,
                'zipname' => $row['package'], 'zipbytes' => 128, 'mode' => 'add',
                'phase' => $row['phase'], 'status' => $row['status'],
                'terminaltarget' => $row['target'] ?: null, 'errorcode' => $row['diagnostic'] ?: null,
                'timecreated' => $now, 'timemodified' => $now,
            ]);
        }
    }

    /**
     * Загружает небольшой неизменяемый пакет через штатный Moodle filepicker.
     *
     * @param string $filename Имя фикстуры.
     * @When /^I attach SmoothLingua import fixture "([^"]+)"$/
     */
    public function attach_fixture(string $filename): void {
        $this->attach_archive(__DIR__ . '/../fixtures/behat/import/' . basename($filename), $filename);
    }

    /**
     * Загружает оригинальный пакет после проверки хэша из реестра QA.
     *
     * @param string $filename Имя входного ZIP.
     * @param string $checksum SHA-256 архивной копии.
     * @When /^I attach original SmoothLingua package "([^"]+)" with SHA-256 "([a-f0-9]{64})"$/
     */
    public function attach_original(string $filename, string $checksum): void {
        $root = getenv('SMOOTHLINGUA_TEST_PRODUCTION_ROOT');
        $directory = is_string($root) && str_starts_with($root, '/') ? realpath($root) : false;
        $path = $directory === false ? false : realpath($directory . '/' . basename($filename));
        if ($path === false || !str_starts_with($path, $directory . '/') || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException("Missing original package in SMOOTHLINGUA_TEST_PRODUCTION_ROOT: $filename.");
        }
        if (hash_file('sha256', $path) !== $checksum) {
            throw new RuntimeException("Unexpected SHA-256 for original package $filename.");
        }
        $this->attach_archive($path, $filename);
    }

    /** Передаёт исходные байты через стандартный Behat-шаг репозитория Upload a file. */
    private function attach_archive(string $path, string $filename): void {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException("Unreadable import fixture: $filename.");
        }
        $oldlanguage = force_current_language($this->page_language());
        try {
            $label = get_string('importzip', 'mod_smoothlingua');
            $this->execute('behat_repository_upload::i_upload_file_to_filemanager', [$path, $label]);
        } finally {
            force_current_language($oldlanguage);
        }
    }

    /** Определяет язык текущего окна браузера для действий по локализованным именам. */
    private function page_language(): string {
        $html = $this->getSession()->getPage()->find('css', 'html[lang]');
        if ($html === null) {
            throw new RuntimeException('The current Moodle page has no language.');
        }
        return (string) $html->getAttribute('lang');
    }

    /**
     * Запоминает ID из штатного перенаправления после POST.
     *
     * @param string $alias Имя отчёта в сценарии.
     * @Then /^I remember the accepted SmoothLingua import as "([^"]+)"$/
     */
    public function remember_report(string $alias): void {
        $id = $this->report_id();
        if (isset(self::$imports[$alias]) || in_array($id, self::$imports, true)) {
            throw new RuntimeException('The upload did not create a distinct import report.');
        }
        self::$imports[$alias] = $id;
    }

    /** Читает ID из канонического URL карточки. */
    private function report_id(): int {
        $url = $this->getSession()->getCurrentUrl();
        if (!preg_match('~/mod/smoothlingua/imports\.php\?id=([1-9][0-9]*)$~D', $url, $match)) {
            throw new RuntimeException('Expected the canonical import report URL.');
        }
        return (int) $match[1];
    }

    /**
     * Загружает одну из фикстур через маршрут формы и запоминает принятый отчёт.
     *
     * @param string $filename Имя ZIP.
     * @param string $alias Ссылка на принятый отчёт для последующих шагов.
     * @When /^I queue SmoothLingua fixture "([^"]+)" as "([^"]+)" through the upload form$/
     */
    public function queue_fixture(string $filename, string $alias): void {
        $this->execute('behat_general::i_visit', ['/mod/smoothlingua/import.php']);
        $this->attach_fixture($filename);
        $this->press_import_button('submitimport');
        $this->remember_report($alias);
    }

    /** Нажимает видимую кнопку штатной формы на языке текущего документа. */
    private function press_import_button(string $key): void {
        $this->execute('behat_forms::press_button', [get_string_manager()->get_string($key, 'mod_smoothlingua', null, $this->page_language())]);
    }

    /**
     * Запускает реальные готовые порции Moodle до указанной наблюдаемой границы.
     *
     * @param string $alias Ссылка на отчёт.
     * @param string $milestone Граница, различающая цель, размещение, публикацию и уборку.
     * @When /^I run Moodle import tasks for "([^"]+)" until (target choice|layout choice|course creation|completion|failure|history purge|removal blocked)$/
     */
    public function run_import_tasks(string $alias, string $milestone): void {
        $this->run_until($alias, static function (stdClass $job) use ($milestone): bool {
            return match ($milestone) {
                'target choice' => $job->status === 'awaitingchoice' && $job->pendingaction === 'course',
                'layout choice' => $job->status === 'awaitingchoice' && in_array($job->pendingaction, ['root', 'scope'], true),
                'course creation' => (int) $job->courseid > 0,
                'completion' => $job->status === 'done',
                'failure' => $job->status === 'failed',
                'history purge' => $job->status === 'purging',
                'removal blocked' => $job->status === 'cleanupblocked',
            };
        }, $milestone);
    }

    /** Останавливается точно между штатными порциями задачи. */
    private function run_until(string $alias, callable $reached, string $milestone): stdClass {
        global $DB, $USER;

        $id = self::$imports[$alias];
        $original = $USER;
        $deadline = hrtime(true) + 180_000_000_000;
        try {
            do {
                $job = $DB->get_record('smoothlingua_import', ['id' => $id], '*', MUST_EXIST);
                if ($reached($job)) {
                    return $job;
                }
                if (!in_array($job->status, ['queued', 'running', 'retrying'], true)) {
                    break;
                }
                $this->run_next_import_piece();
            } while (hrtime(true) < $deadline);
        } finally {
            \core\session\manager::set_user($original);
        }
        $diagnostic = $job->errorcode ?? 'none';
        throw new RuntimeException("Import $alias did not reach $milestone. Last state: $job->status/$job->phase ($diagnostic).");
    }

    /** Выполняет очередную доступную задачу через Moodle Task API. */
    private function run_next_import_piece(): void {
        global $DB;

        cron::setup_user();
        // Задачи других классов остаются в кэше и могут скрыть следующую порцию этого импорта.
        manager::reset_state();
        $task = manager::get_next_adhoc_task(time(), true, process_import_piece::class);
        if ($task === null) {
            // Порция, поставленная в очередь в эту секунду, может стать доступна при следующем чтении.
            usleep(100_000);
            return;
        }
        ob_start();
        try {
            cron::run_inner_adhoc_task($task);
            if ($DB->record_exists('task_adhoc', ['id' => $task->get_id()])) {
                throw new RuntimeException('A Moodle import task failed: ' . ob_get_contents());
            }
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Выбирает разрешённую существующую цель по shortname в видимом списке.
     *
     * @param string $shortname Краткое имя отображаемого курса.
     * @When /^I select SmoothLingua target course "([^"]+)"$/
     */
    public function select_target(string $shortname): void {
        global $DB;

        $id = (string) $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        $page = $this->getSession()->getPage();
        if ($page->find('css', 'select[name="courseid"] option[value="' . $id . '"]') === null) {
            $this->search_targets($shortname);
        }
        $field = $this->course_form_field('course', 'courseid');
        $field->selectOption($id);
        if ($field->getValue() !== $id) {
            throw new RuntimeException("The course choice did not select Moodle course $id.");
        }
    }

    /**
     * Проходит root/scope через реальные POST формы карточки и открывает окончательный отчёт.
     *
     * @param string $alias Ссылка на отчёт.
     * @When /^I complete SmoothLingua import "([^"]+)" through its layout forms$/
     */
    public function finish_layout(string $alias): void {
        $finished = static fn(stdClass $job): bool => in_array($job->status, ['done', 'awaitingchoice'], true);
        for ($index = 0; $index < 100; $index++) {
            $job = $this->run_until($alias, $finished, 'layout choice or completion');
            $this->open_import_report($alias);
            if ($job->status === 'done') {
                return;
            }
            if (!in_array($job->pendingaction, ['root', 'scope'], true)) {
                throw new RuntimeException('Expected an already accepted target course.');
            }
            $this->choose_visible_section();
            if ($this->report_id() !== self::$imports[$alias]) {
                throw new RuntimeException('The placement form returned another report.');
            }
        }
        throw new RuntimeException('Too many placement decisions for one archive.');
    }

    /** Выбирает первый разрешённый раздел настоящего списка и отправляет форму. */
    private function choose_visible_section(): void {
        $select = $this->visible_field('select[name="sectionid"]');
        $option = $select->find('css', 'option[value]:not([value=""]):not([disabled])');
        if ($option === null) {
            throw new RuntimeException('No enabled section in the Moodle placement form.');
        }
        $select->selectOption((string) $option->getAttribute('value'));
        $this->press_import_button('importconfirmchoice');
    }

    /** Возвращает единственное видимое поле рабочей формы. */
    private function visible_field(string $selector, string $type = 'css'): \Behat\Mink\Element\NodeElement {
        $fields = array_values(array_filter($this->getSession()->getPage()->findAll($type, $selector),
            static fn(\Behat\Mink\Element\NodeElement $node): bool => $node->isVisible()));
        if (count($fields) !== 1) {
            throw new RuntimeException("Expected one visible field matching $selector.");
        }
        return $fields[0];
    }

    /**
     * Открывает карточку по ID известного пакета.
     *
     * @param string $package Уникальное имя файла в сценарии.
     * @When /^I open the SmoothLingua report for package "([^"]+)"$/
     */
    public function open_import_report(string $package): void {
        $url = new moodle_url('/mod/smoothlingua/imports.php', ['id' => self::$imports[$package]]);
        $this->execute('behat_general::i_visit', [$url]);
    }

    /**
     * Проверяет отказ по адресу карточки или подтверждения известного пакета.
     *
     * @param string $page Вид защищённой страницы.
     * @param string $package Уникальное имя файла в сценарии.
     * @Then /^the SmoothLingua (report|target choice|cleanup confirmation) for package "([^"]+)" should deny access without exposing the package$/
     */
    public function deny_import_page(string $page, string $package): void {
        $params = ['id' => self::$imports[$package]];
        if ($page === 'cleanup confirmation') {
            $params['action'] = 'confirmcleanup';
        }
        global $DB;
        $filename = $DB->get_field('smoothlingua_import', 'zipname', ['id' => $params['id']]);
        $route = $page === 'target choice' ? '/mod/smoothlingua/import.php' : '/mod/smoothlingua/imports.php';
        $this->assert_import_denied($params, $filename === false ? null : $filename, $route);
    }

    /**
     * Проверяет отказ по адресу заведомо отсутствующей карточки.
     *
     * @Then /^a missing SmoothLingua import report should deny access$/
     */
    public function deny_missing_report(): void {
        global $DB;

        $id = 1 + (int) $DB->get_field_sql('SELECT MAX(id) FROM {smoothlingua_import}');
        $this->assert_import_denied(['id' => $id]);
    }

    /**
     * Проверяет ответ Moodle и возвращает браузер со страницы ожидаемого исключения.
     *
     * @param array{id: int, action?: string} $params Параметры запроса импорта.
     * @param string|null $package Имя, которое не должно появиться в ответе.
     * @param string $route Реальный защищённый маршрут.
     */
    private function assert_import_denied(
        array $params,
        ?string $package = null,
        string $route = '/mod/smoothlingua/imports.php',
    ): void {
        $url = new moodle_url($route, $params);
        $session = $this->getSession();
        $return = $session->getCurrentUrl();
        $expected = get_string_manager()->get_string('nopermissions', 'error',
            get_string_manager()->get_string('smoothlingua:import', 'mod_smoothlingua', null, $this->page_language()),
            $this->page_language());
        try {
            $session->visit($url->out(false));
            $page = $session->getPage();
            $error = $page->find('css', '[data-rel="fatalerror"] .errormessage');
            if ($error === null || $error->getText() !== $expected) {
                throw new RuntimeException('The import route did not show the expected Moodle permission error.');
            }
            if ($package !== null && str_contains($page->getContent(), $package)) {
                throw new RuntimeException('The denied import response exposed the package name.');
            }
        } finally {
            $session->visit($return);
        }
    }

    /**
     * Сверяет видимый заголовок карточки с ID исходного пакета.
     *
     * @param string $package Уникальное имя файла в сценарии.
     * @Then /^the SmoothLingua report identifies package "([^"]+)"$/
     */
    public function report_identity(string $package): void {
        global $DB;

        $id = self::$imports[$package];
        if ($this->report_id() !== $id) {
            throw new RuntimeException('Unexpected import report ID.');
        }
        $heading = get_string_manager()->get_string('importjob', 'mod_smoothlingua', $id, $this->page_language());
        $this->execute('behat_general::should_exist', ["//h2[normalize-space(.)='$heading']", 'xpath_element']);
        $zipname = $DB->get_field('smoothlingua_import', 'zipname', ['id' => $id], MUST_EXIST);
        $this->execute('behat_general::assert_page_contains_text', [$zipname]);
    }

    /**
     * Удаляет существующий рабочий каталог задания в стенде Behat.
     *
     * @param string $package Уникальное имя файла в сценарии.
     * @Given /^the working directory for SmoothLingua package "([^"]+)" is manually removed$/
     */
    public function remove_workspace(string $package): void {
        global $CFG, $DB;

        if (!defined('BEHAT_TEST') || empty($CFG->behat_dataroot) || $CFG->dataroot !== $CFG->behat_dataroot) {
            throw new RuntimeException('An isolated Behat data directory is required.');
        }
        $id = self::$imports[$package];
        foreach (['smoothlingua_imp_scope', 'smoothlingua_imp_lesson', 'smoothlingua_imp_piece'] as $table) {
            if (!$DB->record_exists($table, ['importid' => $id])) {
                throw new RuntimeException("Expected stored history for $package in $table.");
            }
        }
        $zipname = $DB->get_field('smoothlingua_import', 'zipname', ['id' => $id], MUST_EXIST);
        if (!get_file_storage()->file_exists(system::instance()->id, 'mod_smoothlingua', 'importzip', $id, '/', $zipname)) {
            throw new RuntimeException("Expected the accepted ZIP for $package.");
        }
        $directory = workspace_path::job($id);
        if (!is_dir($directory) || !remove_dir($directory) || is_dir($directory)) {
            throw new RuntimeException("Could not remove the existing workspace for $package.");
        }
    }

    /**
     * Проверяет удаление истории и записей File API выбранного задания.
     *
     * @param string $package Уникальное имя файла в сценарии.
     * @Then /^SmoothLingua package "([^"]+)" has no stored import history or ZIP records$/
     */
    public function check_purged_import(string $package): void {
        global $DB;

        $id = self::$imports[$package];
        if ($DB->record_exists('smoothlingua_import', ['id' => $id])) {
            throw new RuntimeException("The import for $package still exists.");
        }
        foreach (['smoothlingua_imp_scope', 'smoothlingua_imp_lesson', 'smoothlingua_imp_piece'] as $table) {
            if ($DB->record_exists($table, ['importid' => $id])) {
                throw new RuntimeException("The import for $package still has records in $table.");
            }
        }
        foreach (['importzip', 'importsummary'] as $area) {
            if (get_file_storage()->get_area_files(system::instance()->id, 'mod_smoothlingua', $area, $id) !== []) {
                throw new RuntimeException("The import for $package still has files in $area.");
            }
        }
        if (file_exists(workspace_path::job($id))) {
            throw new RuntimeException("The import for $package still has a working directory.");
        }
    }

    /**
     * Открывает страницу курса штатного Moodle по краткому имени.
     *
     * @param string $course Краткое имя курса.
     * @param string $page Страница для чтения или штатного изменения курса.
     * @When /^I open Moodle course "([^"]+)" (page|settings|summary) for the import check$/
     */
    public function open_course(string $course, string $page): void {
        global $DB;

        $id = $DB->get_field('course', 'id', ['shortname' => $course], MUST_EXIST);
        $route = ['settings' => 'edit.php', 'page' => 'view.php', 'summary' => 'info.php'][$page];
        $url = new moodle_url('/course/' . $route, ['id' => $id]);
        $this->execute('behat_general::i_visit', [$url]);
    }

    /**
     * Сравнивает поля существующего курса и наличие нативного форума объявлений.
     *
     * @param string $course Краткое имя курса.
     * @param TableNode $table Ожидаемые поля или число форумов.
     * @Then /^the imported Moodle course "([^"]+)" has these saved values:$/
     */
    public function assert_course(string $course, TableNode $table): void {
        global $DB;

        $row = $DB->get_record('course', ['shortname' => $course], '*', MUST_EXIST);
        $row->announcements = $DB->count_records('forum', ['course' => $row->id, 'type' => 'news']);
        foreach ($table->getRowsHash() as $field => $value) {
            if (!property_exists($row, $field) || (string) $row->$field !== $value) {
                throw new RuntimeException("Unexpected $field for Moodle course $course.");
            }
        }
    }

    /**
     * Проверяет принадлежность цели отчёта курсу с заданным кратким именем.
     *
     * @param string $alias Ссылка на отчёт.
     * @param string $course Краткое имя существующего курса или none до выбора.
     * @Then /^SmoothLingua import "([^"]+)" should target "([^"]+)"$/
     */
    public function assert_target(string $alias, string $course): void {
        global $DB;

        $id = (int) $DB->get_field('smoothlingua_import', 'courseid', ['id' => self::$imports[$alias]], MUST_EXIST);
        $expected = $course === 'none' ? 0 : (int) $DB->get_field('course', 'id', ['shortname' => $course], MUST_EXIST);
        if ($id !== $expected) {
            throw new RuntimeException("Unexpected selected course for import $alias.");
        }
    }

    /**
     * Сохраняет реальные идентификаторы опубликованного урока отчёта.
     *
     * @param string $entry Имя урока из архива.
     * @param string $alias Ссылка на отчёт.
     * @param string $key Ссылка на публикацию.
     * @Then /^publication of entry "([^"]+)" in SmoothLingua import "([^"]+)" is remembered as "([^"]+)"$/
     */
    public function remember_publication(string $entry, string $alias, string $key): void {
        global $DB;

        $row = $DB->get_record_sql(
            'SELECT cm.course, lesson.id AS lesson, cm.id AS cm, lesson.currentcontentid AS content, plan.sourceid AS source
               FROM {smoothlingua_imp_lesson} plan
               JOIN {smoothlingua_lesson} lesson ON lesson.id = plan.lessonid
               JOIN {course_modules} cm ON cm.id = plan.cmid
               JOIN {smoothlingua} activity ON activity.id = cm.instance AND activity.lessonid = lesson.id
              WHERE plan.importid = :job AND plan.entryname = :entry',
            ['job' => self::$imports[$alias], 'entry' => $entry],
            MUST_EXIST,
        );
        self::$publications[$key] = [
            'course' => (int) $row->course, 'lesson' => (int) $row->lesson, 'cm' => (int) $row->cm,
            'content' => (int) $row->content, 'source' => $row->source,
        ];
    }

    /**
     * Проверяет, что одинаковые исходные уроки имеют разные постоянные идентификаторы в своих курсах.
     *
     * @param string $first Первая публикация.
     * @param string $second Вторая публикация.
     * @Then /^SmoothLingua publications "([^"]+)" and "([^"]+)" have independent identities$/
     */
    public function independent(string $first, string $second): void {
        $left = self::$publications[$first];
        $right = self::$publications[$second];
        foreach (['course', 'lesson', 'cm', 'content'] as $field) {
            if ($left[$field] <= 0 || $right[$field] <= 0 || $left[$field] === $right[$field]) {
                throw new RuntimeException("Expected independent $field for publications $first and $second.");
            }
        }
        if ($left['source'] !== $right['source']) {
            throw new RuntimeException('The two publications must originate from the same source lesson.');
        }
    }

    /**
     * Подтверждает, что новая редакция сохранила идентификаторы курса, урока и CM.
     *
     * @param string $old Исходная публикация.
     * @param string $new Последующая публикация.
     * @Then /^SmoothLingua publication "([^"]+)" replaces the revision of "([^"]+)" in place$/
     */
    public function replacement(string $new, string $old): void {
        $previous = self::$publications[$old];
        $next = self::$publications[$new];
        if ($previous['content'] === $next['content'] || array_diff_assoc($previous, $next) !== ['content' => $previous['content']]) {
            throw new RuntimeException('The replacement must update only the current content ID.');
        }
    }

    /**
     * Открывает сохранённый урок с тем же ID CM даже после очистки журнала.
     *
     * @param string $key Ссылка на публикацию.
     * @When /^I open remembered SmoothLingua publication "([^"]+)"$/
     */
    public function open_publication(string $key): void {
        $url = new moodle_url('/mod/smoothlingua/view.php', ['id' => self::$publications[$key]['cm']]);
        $this->execute('behat_general::i_visit', [$url]);
    }

    /**
     * Снимает параметры видимой формы для повторного HTTP-запроса без изменения DOM.
     *
     * @param string $kind Вид штатной POST формы.
     * @param string $alias Имя сохранённой формы.
     * @When /^I remember the SmoothLingua (target|cleanup) POST form as "([^"]+)"$/
     */
    public function remember_form(string $kind, string $alias): void {
        $selector = $kind === 'target'
            ? 'form:has(select[name="courseid"])'
            : 'form:has(input[name="confirm"][value="1"])';
        $literal = json_encode($selector, JSON_THROW_ON_ERROR);
        $snapshot = $this->evaluate_script(<<<JS
            (() => {
                const form = document.querySelector($literal);
                // Скрытое поле action перекрывает свойство form.action.
                const action = form?.getAttribute('action');
                if (!action || form.method !== 'post') return null;
                return {url: new URL(action, document.baseURI).href, fields: Object.fromEntries(new FormData(form))};
            })()
            JS);
        if (!is_array($snapshot) || !is_string($snapshot['url'] ?? null) || empty($snapshot['fields']['sesskey'])) {
            throw new RuntimeException('Expected a native POST form with a Moodle session key.');
        }
        self::$forms[$alias] = $snapshot;
    }

    /**
     * Меняет ровно одно свойство реального запроса и проверяет сохранность состояния работы.
     *
     * @param string $form Сохранённая POST форма.
     * @param string $variant Контролируемая подмена транспорта или одного значения.
     * @param string $alias Ссылка на защищённый отчёт.
     * @When /^I send remembered SmoothLingua form "([^"]+)" with (GET|query-only fields|missing sesskey|wrong sesskey|wrong route|wrong import ID|no confirmation|stale confirmation|same choice|different choice|forged visibility) for "([^"]+)" without changing the job$/
     */
    public function submit_form_variant(string $form, string $variant, string $alias): void {
        $before = $this->job_snapshot($alias);
        $snapshot = self::$forms[$form];
        $expected = $this->request_form_variant($snapshot, $variant);
        if ($this->job_snapshot($alias) !== $before) {
            throw new RuntimeException("The $variant request did not preserve the import job and its task queue.");
        }
        if (!$expected) {
            throw new RuntimeException("The $variant request did not receive the expected Moodle response.");
        }
    }

    /** Возвращает техническое состояние задачи и её привязанных порций для сравнения до и после запроса. */
    private function job_snapshot(string $alias): string {
        global $DB;

        $id = self::$imports[$alias];
        $job = $DB->get_record('smoothlingua_import', ['id' => $id], '*', MUST_EXIST);
        $pieces = $DB->get_records('smoothlingua_imp_piece', ['importid' => $id], 'id');
        $tasks = array_filter(array_column($pieces, 'taskid'));
        return serialize([$job, $pieces, $DB->get_records_list('task_adhoc', 'id', $tasks, 'id')]);
    }

    /** Отправляет запрос текущей браузерной сессией без выдачи ключа сессии в журнал. */
    private function request_form_variant(array $snapshot, string $variant): bool {
        $payload = json_encode([$snapshot, $variant], JSON_THROW_ON_ERROR);
        $this->getSession()->executeScript(<<<JS
            window.smoothLinguaImportResponse = null;
            (async () => {
                const [snapshot, variant] = $payload;
                const url = new URL(snapshot.url, document.baseURI);
                const fields = new URLSearchParams(snapshot.fields);
                let method = 'POST';
                switch (variant) {
                    case 'GET':
                        method = 'GET';
                        for (const [key, value] of fields) url.searchParams.set(key, value);
                        break;
                    case 'query-only fields':
                        for (const [key, value] of fields) if (key !== 'sesskey') url.searchParams.set(key, value);
                        for (const key of Array.from(fields.keys())) if (key !== 'sesskey') fields.delete(key);
                        break;
                    case 'missing sesskey': fields.delete('sesskey'); break;
                    case 'wrong sesskey': fields.set('sesskey', 'invalid'); break;
                    case 'wrong route': url.pathname = '/mod/smoothlingua/imports.php'; break;
                    case 'wrong import ID': fields.set('importid', String(Number(fields.get('importid')) + 10000)); break;
                    case 'no confirmation': fields.delete('confirm'); break;
                    case 'different choice': fields.set('visible', fields.get('visible') === '1' ? '0' : '1'); break;
                    case 'forged visibility': fields.set('visible', '0'); break;
                }
                const response = await fetch(url, {method, body: method === 'POST' ? fields : undefined});
                const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
                window.smoothLinguaImportResponse = ['stale confirmation', 'same choice', 'different choice', 'forged visibility'].includes(variant)
                    ? response.redirected && new URL(response.url).pathname.endsWith('/imports.php')
                    : !response.ok || Boolean(doc.querySelector('[data-rel="fatalerror"]'));
            })().catch(() => window.smoothLinguaImportResponse = false);
            JS);
        if (!$this->getSession()->wait(self::get_timeout() * 1000, 'window.smoothLinguaImportResponse !== null')) {
            throw new RuntimeException('Moodle did not respond to the import form request.');
        }
        return $this->evaluate_script('window.smoothLinguaImportResponse') === true;
    }

    /**
     * Открывает реальную страницу выбора цели, начиная с отчёта ожидающего задания.
     *
     * @param string $alias Ссылка на отчёт.
     * @When /^I open the course choice for SmoothLingua import "([^"]+)"$/
     */
    public function open_course_choice(string $alias): void {
        $this->run_import_tasks($alias, 'target choice');
        $this->open_import_report($alias);
        $link = get_string_manager()->get_string('importchoosetarget', 'mod_smoothlingua', null, $this->page_language());
        $this->execute('behat_general::click_link', [$link]);
        $url = $this->getSession()->getCurrentUrl();
        if (!str_ends_with($url, '/mod/smoothlingua/import.php?id=' . self::$imports[$alias])) {
            throw new RuntimeException('The course choice link does not identify its import job.');
        }
    }

    /**
     * Выбирает существующий курс и проверяет возврат в ту же карточку.
     *
     * @param string $course Краткое имя курса.
     * @param string $visibility Значение настоящего select.
     * @param string $alias Ссылка на отчёт.
     * @When /^I choose existing course "([^"]+)" with visibility "(keep|0|1)" for SmoothLingua import "([^"]+)"$/
     */
    public function choose_course(string $course, string $visibility, string $alias): void {
        $this->open_course_choice($alias);
        $this->select_target($course);
        $this->set_visibility('existing', $visibility);
        $this->press_import_button('importconfirmchoice');
        $this->report_identity($alias);
        $this->assert_target($alias, $course);
    }

    /**
     * Заполняет предложенные поля имени в режиме создания курса.
     *
     * @param string $fullname Полное название Moodle.
     * @param string $shortname Краткое название Moodle.
     * @When /^I fill the SmoothLingua new course names "([^"]+)" and "([^"]+)"$/
     */
    public function fill_names(string $fullname, string $shortname): void {
        $this->course_form_field('createcourse', 'fullname')->setValue($fullname);
        $this->course_form_field('createcourse', 'shortname')->setValue($shortname);
    }

    /**
     * Проверяет предложенное значение видимого поля в форме создания.
     *
     * @param string $field Имя поля.
     * @param string $expected Ожидаемое значение.
     * @Then /^the SmoothLingua new course field "(fullname|shortname|visible)" should be "([^"]+)"$/
     */
    public function assert_new_field(string $field, string $expected): void {
        if ((string) $this->course_form_field('createcourse', $field)->getValue() !== $expected) {
            throw new RuntimeException("Unexpected default or redisplayed value in $field.");
        }
    }

    /**
     * Выбирает значение в соответствующей форме изменения видимости.
     *
     * @param string $kind Разновидность формы.
     * @param string $visibility Нативное значение select.
     * @When /^I set SmoothLingua (existing|new) course visibility to "(keep|0|1)"$/
     */
    public function set_visibility(string $kind, string $visibility): void {
        $field = $this->course_form_field($kind === 'existing' ? 'course' : 'createcourse', 'visible');
        if ((string) $field->getValue() !== $visibility) {
            $field->selectOption($visibility);
        }
    }

    /**
     * Проверяет исходное значение видимости независимо от формы создания.
     *
     * @param string $visibility Значение текущего выбора.
     * @Then /^the SmoothLingua existing course visibility is "(keep|0|1)"$/
     */
    public function assert_visibility(string $visibility): void {
        if ((string) $this->course_form_field('course', 'visible')->getValue() !== $visibility) {
            throw new RuntimeException('Unexpected visible value for the current course target.');
        }
    }

    /** Различает одноимённые поля двух форм выбора. */
    private function course_form_field(string $type, string $name): \Behat\Mink\Element\NodeElement {
        $escaper = new Escaper();
        $formtype = $escaper->escapeLiteral($type);
        $fieldname = $escaper->escapeLiteral($name);
        return $this->visible_field("//form[@method='post' and .//input[@name='type' and @value=$formtype]]"
            . "//*[@name=$fieldname]", 'xpath');
    }

    /**
     * Проверяет чтение каждой административной роли через штатные маршруты.
     *
     * @param string $access Допуск текущего пользователя.
     * @param string $first Отчёт основного импортёра.
     * @param string $second Отчёт другого импортёра.
     * @Then /^the SmoothLingua routes enforce "(owner|another owner|administrator|site only|import only)" access to imports "([^"]+)" and "([^"]+)"$/
     */
    public function assert_role_routes(string $access, string $first, string $second): void {
        if (in_array($access, ['site only', 'import only'], true)) {
            $this->assert_import_pages_closed($access === 'site only' ? 'config' : 'upload', $first, $second);
            return;
        }
        $this->execute('behat_general::i_visit', ['/mod/smoothlingua/imports.php']);
        $rows = $this->getSession()->getPage()->findAll('css', '#region-main table.generaltable tbody tr');
        if (count($rows) !== ($access === 'administrator' ? 2 : 1)) {
            throw new RuntimeException('Unexpected visibility of import jobs in the registry.');
        }
        $this->assert_import_owner_actions($access, $first, $second);
    }

    /** Проверяет штатный отказ для пользователя с одним из двух необходимых прав. */
    private function assert_import_pages_closed(string $username, string $first, string $second): void {
        global $DB;

        $userid = (int) $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $id = self::$imports[$first];
        $otherid = self::$imports[$second];
        $packages = $DB->get_records_list('smoothlingua_import', 'id', [$id, $otherid], '', 'id,zipname');
        $expected = get_string_manager()->get_string('accessdenied', 'admin', null, $this->page_language());
        $session = $this->getSession();
        $return = $session->getCurrentUrl();
        try {
            foreach (['imports.php', 'import.php', "imports.php?id=$id", "import.php?id=$id"] as $path) {
                $url = new moodle_url('/mod/smoothlingua/' . $path);
                // Штатный вызов шага i_visit перехватывает ожидаемую ошибку до проверки страницы.
                $session->visit($url->out(false));
                $page = $session->getPage();
                $actor = $page->find('css', "#nav-notification-popover-container[data-userid='$userid']");
                $error = $page->find('css', '[data-rel="fatalerror"] .errormessage');
                if (!$url->compare(new moodle_url($session->getCurrentUrl())) || $actor === null
                        || $error === null || $error->getText() !== $expected) {
                    throw new RuntimeException("Import route $path did not show the Moodle access denial for $username.");
                }
                if ($page->find('css', '#region-main table.generaltable, form[action*="/mod/smoothlingua/import"]') !== null) {
                    throw new RuntimeException("Import route $path exposed an import table or form to $username.");
                }
                $html = html_entity_decode($page->getContent(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                foreach ($packages as $package) {
                    if (str_contains($html, $package->zipname)) {
                        throw new RuntimeException("Import route $path exposed a package name to $username.");
                    }
                }
            }
        } finally {
            $session->visit($return);
        }
    }

    /** Проверяет чтение отчёта, право решения и одинаковый отказ для чужого и неизвестного ID. */
    private function assert_import_owner_actions(string $access, string $first, string $second): void {
        if ($access === 'another owner') {
            $this->deny_import_page('report', $first);
            $this->deny_import_page('target choice', $first);
            $this->deny_import_page('cleanup confirmation', $first);
            $this->deny_missing_report();
            $this->open_import_report($second);
            $this->report_identity($second);
            return;
        }
        $this->open_import_report($first);
        $this->report_identity($first);
        if ($access === 'administrator') {
            $this->execute('behat_general::should_exist', ['Pause import', 'button']);
            $this->execute('behat_general::should_not_exist', ['Choose the target course', 'link']);
            return;
        }
        $this->choose_course('MATCHA', 'keep', $first);
    }

    /**
     * Проверяет запрет неподтверждённого изменения видимости и отзыв разрешения перед фоном.
     *
     * @param string $case Проверяемый случай.
     * @param string $alias Ссылка на отчёт.
     * @When /^I exercise SmoothLingua visibility "(unavailable|revoked after choice)" for import "([^"]+)"$/
     */
    public function exercise_visibility(string $case, string $alias): void {
        global $DB;

        if ($case === 'unavailable') {
            $field = $this->course_form_field('course', 'visible');
            if ($field->find('css', 'option[value="1"], option[value="0"]') !== null) {
                throw new RuntimeException('The course visibility controls grant an unauthorized change.');
            }
            $this->remember_form('target', 'visibility');
            $this->submit_form_variant('visibility', 'forged visibility', $alias);
            $this->press_import_button('importconfirmchoice');
            $this->finish_layout($alias);
            return;
        }
        $this->set_visibility('existing', '0');
        $this->press_import_button('importconfirmchoice');
        $this->run_import_tasks($alias, 'layout choice');
        $this->open_import_report($alias);
        $this->choose_visible_section();
        $job = $this->run_until($alias, static function (stdClass $job) use ($DB): bool {
            return $job->activepieceid !== null && $DB->record_exists('smoothlingua_imp_piece', [
                'id' => $job->activepieceid, 'importid' => $job->id, 'phase' => 'finish',
            ]);
        }, 'course visibility finalisation');
        $capability = 'moodle/course:visibility';
        $context = \core\context\course::instance((int) $job->courseid);
        if ($job->coursevisible === null || (int) $job->coursevisible !== 0
                || !has_capability($capability, $context, (int) $job->userid)) {
            throw new RuntimeException('The accepted hide choice did not have the required course permission.');
        }
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'importer'], MUST_EXIST);
        role_change_permission($role, system::instance(), $capability, CAP_PREVENT);
        if (has_capability($capability, $context, (int) $job->userid)) {
            throw new RuntimeException('The import author still has the course visibility permission.');
        }
        $this->run_import_tasks($alias, 'failure');
        $this->open_import_report($alias);
        $this->report_identity($alias);
        $this->execute('behat_general::assert_page_contains_text', ['Failed']);
        $this->execute('behat_general::assert_page_contains_text', ['importpermissiondenied']);
    }

    /**
     * Проверяет фактические входящие уведомления Moodle и их точную привязку к карточке.
     *
     * @param string $alias Ссылка на отчёт.
     * @param string $count Количество событий с данной темой у данного адресата.
     * @param string $subject Локализованная тема из плана QA.
     * @param string $recipient Логин получателя.
     * @Then /^import "([^"]+)" sent (\d+) Moodle notifications titled "([^"]+)" to "([^"]+)"$/
     */
    public function assert_notifications(string $alias, string $count, string $subject, string $recipient): void {
        global $DB;

        $id = self::$imports[$alias];
        $url = (new moodle_url('/mod/smoothlingua/imports.php', ['id' => $id]))->out(false);
        $userid = (int) $DB->get_field('user', 'id', ['username' => $recipient], MUST_EXIST);
        $forjob = $this->find_import_notifications($userid, $subject, $url);
        if (count($forjob) !== (int) $count) {
            throw new RuntimeException("Unexpected number of Moodle notices for import $alias and recipient $recipient.");
        }
        foreach ($forjob as $message) {
            if (trim($message->fullmessage) === '' || str_contains($message->fullmessage, '.php:')) {
                throw new RuntimeException('The sent Moodle notice is empty or has unsafe diagnostics.');
            }
        }
    }

    /** Находит точное уведомление провайдера по адресату, теме и ссылке. */
    private function find_import_notifications(int $userid, string $subject, string $url): array {
        global $DB;

        $messages = $DB->get_records('notifications', [
            'component' => 'mod_smoothlingua', 'eventtype' => 'importnotification', 'useridto' => $userid,
        ], '', 'id,subject,contexturl,fullmessage');
        return array_filter(
            $messages,
            static fn(stdClass $message): bool => $message->subject === $subject && $message->contexturl === $url,
        );
    }

    /**
     * Готовит реальный выбираемый отчёт и контрольную публикацию через браузер и Task API.
     *
     * @param string $state Состояние удаляемого импорта.
     * @param string $alias Ссылка на удаляемый отчёт.
     * @When /^I prepare SmoothLingua cleanup example "(done|failed|paused)" as "([^"]+)"$/
     */
    public function prepare_cleanup(string $state, string $alias): void {
        if ($state !== 'done') {
            $this->queue_fixture('trail.zip', 'unrelated');
            $this->choose_course('MATCHB', 'keep', 'unrelated');
            $this->finish_layout('unrelated');
            $this->remember_publication('l001.json', 'unrelated', 'retained');
        }
        $this->queue_fixture($state === 'failed' ? 'invalid-manifest.zip' : 'trail & notes.zip', $alias);
        if ($state === 'failed') {
            $this->run_import_tasks($alias, 'failure');
        } else if ($state === 'done') {
            $this->choose_course('MATCHA', 'keep', $alias);
            $this->finish_layout($alias);
            $this->remember_publication('l001.json', $alias, 'retained');
        } else {
            $this->run_import_tasks($alias, 'target choice');
            $this->open_import_report($alias);
            $this->press_import_button('importpause');
            $this->remove_workspace($alias);
        }
    }

    /**
     * Проверяет прежний Moodle CM и фактическую загрузку файла под учеником после очистки.
     *
     * @param string $state Состояние удалённого импорта.
     * @Then /^the published Moodle lesson and its file survive SmoothLingua cleanup example "(done|failed|paused)"$/
     */
    public function assert_retained_lesson(string $state): void {
        if ($state !== 'done') {
            $this->execute('behat_general::assert_page_contains_text', ['trail.zip']);
        }
        $this->execute('behat_auth::i_log_out');
        $this->execute('behat_auth::i_log_in_as', ['learner']);
        $this->open_publication('retained');
        $this->execute('behat_general::assert_page_contains_text', ['Read the trail directions.']);
        $this->execute('behat_mod_smoothlingua::focus_menu', ['handout']);
        $this->execute('behat_general::i_press_named_key', ['', 'enter']);
        $this->execute('behat_download::following_element_in_container_should_download_a_file_that',
            ['Download media', 'link', '.dropdown-menu.show', 'css_element',
                new TableNode([['Contains text', 'Original guide text.']])]);
    }

    /**
     * Делает рабочий каталог недоступным, а затем возвращает подлинные данные из того же dataroot.
     *
     * @param string $alias Ссылка на отчёт.
     * @param string $action Создание или снятие управляемого препятствия.
     * @When /^the working directory for SmoothLingua package "([^"]+)" is (temporarily obstructed|restored)$/
     */
    public function obstruct_workspace(string $alias, string $action): void {
        global $CFG;

        if (!defined('BEHAT_TEST') || empty($CFG->behat_dataroot) || $CFG->dataroot !== $CFG->behat_dataroot) {
            throw new RuntimeException('An isolated Behat data directory is required.');
        }
        $path = workspace_path::job(self::$imports[$alias]);
        $backup = $path . '.behat-recovery';
        if ($action === 'temporarily obstructed') {
            if (!is_dir($path) || file_exists($backup) || !rename($path, $backup)) {
                throw new RuntimeException('Unable to preserve the original import workspace.');
            }
            if (file_put_contents($path, 'Behat obstruction') === false) {
                rename($backup, $path);
                throw new RuntimeException('Unable to create the isolated import workspace obstruction.');
            }
        } else if (!is_file($path) || !is_dir($backup) || !unlink($path) || !rename($backup, $path)) {
            throw new RuntimeException('Unable to restore the original import workspace.');
        }
    }

    /**
     * Открывает указанную исходную страницу урока по действующему пользовательскому маршруту.
     *
     * @param string $page Исходный ID страницы.
     * @param string $key Ссылка на публикацию.
     * @When /^I open page "([a-z0-9-]+)" in remembered SmoothLingua publication "([^"]+)"$/
     */
    public function open_publication_page(string $page, string $key): void {
        $url = new moodle_url('/mod/smoothlingua/view.php', ['id' => self::$publications[$key]['cm'], 'pageid' => $page]);
        $this->execute('behat_general::i_visit', [$url]);
    }

    /**
     * Проверяет реальный штатный плеер, файл и количество дорожек под текущим учащимся.
     *
     * @param string $kind Медиаэлемент, который должен воспроизводиться.
     * @param string $node Исходный ID карточки в ZIP.
     * @param string $track Имя единственной дорожки или none.
     * @Then /^I verify SmoothLingua original "(audio|video)" material "([a-z0-9-]+)" with track "([^"]+)"$/
     */
    public function verify_original_media(string $kind, string $node, string $track): void {
        $this->execute('behat_mod_smoothlingua::open_material', [$node]);
        if ($track !== 'none') {
            $this->execute('behat_mod_smoothlingua::enable_captions', [$node]);
        }
        $this->execute('behat_mod_smoothlingua::play_stock', [$node]);
        $this->assert_original_media_files($kind, $node, $track);
    }

    /** Читает авторизованный источник и VTT тем же браузером, который запустил Moodle Video.js. */
    private function assert_original_media_files(string $kind, string $node, string $track): void {
        $args = json_encode([$kind, hash('sha256', $node), $track], JSON_THROW_ON_ERROR);
        $this->getSession()->executeScript(<<<JS
            window.smoothLinguaOriginalMedia = null;
            (async () => {
                const [kind, key, expected] = $args;
                const card = [...document.querySelectorAll('[data-sl-lesson] a[href]')].find(link => {
                    const url = new URL(link.href);
                    return url.origin === location.origin && url.pathname.endsWith('/mod/smoothlingua/card.php')
                        && url.searchParams.get('node') === key;
                });
                const root = card?.closest('[data-sl-entry]');
                const element = root?.querySelector('.video-js');
                const media = element?.querySelector(kind);
                if (!media?.currentSrc || new URL(media.currentSrc).origin !== location.origin) return false;
                const stock = element.player;
                const tracks = Array.from(stock?.remoteTextTrackEls() || []).filter(item => item.track.kind === 'subtitles');
                if (tracks.length !== (expected === 'none' ? 0 : 1)) return false;
                const source = await fetch(media.currentSrc, {method:'HEAD'});
                if (!source.ok || !source.headers.get('content-type')?.startsWith(kind + '/')) return false;
                if (!tracks.length) return true;
                const track = tracks[0];
                const trackUrl = new URL(track.src);
                if (track.track.label !== 'Subtitles' || trackUrl.origin !== location.origin) return false;
                // Video.js заменяет исходный DOM track, а Moodle сохраняет имя в заголовке штатной загрузки.
                const download = [...root.querySelectorAll('[data-sl-material-menu] a[href]')].find(link => {
                    const url = new URL(link.href);
                    if (url.searchParams.get('forcedownload') !== '1') return false;
                    url.searchParams.delete('forcedownload');
                    return url.href === trackUrl.href;
                });
                if (!download) return false;
                const attachment = await fetch(download.href, {method:'HEAD'});
                const disposition = attachment.headers.get('content-disposition') || '';
                if (!attachment.ok || /^attachment; filename="([^"]+)"$/i.exec(disposition)?.[1] !== expected) return false;
                const vtt = await fetch(track.src);
                const body = await vtt.text();
                return vtt.ok && body.replace(/^\uFEFF/, '').startsWith('WEBVTT') && body.includes('-->')
                    && track.track.mode === 'showing';
            })().then(ok => window.smoothLinguaOriginalMedia = ok, () => window.smoothLinguaOriginalMedia = false);
            JS);
        if (!$this->getSession()->wait(self::get_timeout() * 1000, 'window.smoothLinguaOriginalMedia !== null')
                || $this->evaluate_script('window.smoothLinguaOriginalMedia') !== true) {
            throw new RuntimeException('The original media or expected VTT was not playable through Moodle.');
        }
    }

    /**
     * Наблюдает свободную, номерную и именованную сортировку, а также аудио второй главы в большом пакете.
     *
     * @param string $package Ключ исходного пакета из реестра.
     * @param string $alias Ссылка на отчёт о публикации.
     * @Then /^I verify extra SmoothLingua original checks for "(test|unit2|unit10)" in import "([^"]+)"$/
     */
    public function extra_original_checks(string $package, string $alias): void {
        if ($package === 'test') {
            $this->remember_publication('l002.json', $alias, 'free ordering');
            $this->open_publication_page('pd96-p002', 'free ordering');
            $this->execute('behat_mod_smoothlingua_submission::open_work', ['pd96-n002']);
            $this->execute('behat_general::should_exist',
                ['[data-sl-node-source="pd96-n005"] [data-sl-ordering]', 'css_element']);
        } else if ($package === 'unit10') {
            $this->check_unit_ten($alias);
        }
    }

    /** Проверяет дополнительные реальные страницы и интерактивные карточки большого пакета. */
    private function check_unit_ten(string $alias): void {
        $this->remember_publication('l002.json', $alias, 'second lesson');
        $this->open_publication_page('fxn7-p001', 'second lesson');
        $this->execute('behat_mod_smoothlingua_submission::open_work', ['fxn7-n001']);
        $this->verify_original_media('audio', 'fxn7-n002', 'Empower Starter Class Audio Track 10.01.vtt');
        $this->execute('behat_mod_smoothlingua_submission::open_work', ['fxn7-n022']);
        $this->visible_field('[data-sl-node-source="fxn7-n022"] [data-sl-node-source="fxn7-n023"]');
        $this->execute('behat_general::should_not_exist',
            ['[data-sl-node-source="fxn7-n022"] [data-sl-work-action], [data-sl-node-source="fxn7-n030"]', 'css_element']);
        $this->remember_publication('l003.json', $alias, 'third lesson');
        $this->open_publication_page('0u4w-p002', 'third lesson');
        $this->execute('behat_mod_smoothlingua_submission::open_work', ['0u4w-n026']);
        $this->assert_original_ordering_destinations('0u4w-n029', ['in', 'on', 'at']);
        $this->open_publication_page('0u4w-p003', 'third lesson');
        $this->execute('behat_mod_smoothlingua_submission::open_work', ['0u4w-n097']);
        $language = $this->page_language();
        $positions = array_map(static fn(int $number): string => get_string_manager()->get_string(
            'responseposition', 'mod_smoothlingua', $number, $language,
        ), range(1, 6));
        $this->assert_original_ordering_destinations('0u4w-n099', $positions);
    }

    /** Сверяет число, порядок и имена видимых мест в точной исходной карточке. */
    private function assert_original_ordering_destinations(string $node, array $expected): void {
        $selector = '[data-sl-node-source="' . $node . '"] [data-sl-ordering-destination]';
        $destinations = $this->getSession()->getPage()->findAll('css', $selector);
        $names = [];
        foreach ($destinations as $destination) {
            if (!$destination->isVisible()) {
                throw new RuntimeException("An ordering destination is hidden in $node.");
            }
            $names[] = $destination->getAttribute('data-sl-ordering-name');
        }
        if ($names !== $expected) {
            throw new RuntimeException("The published ordering destinations differ from the original in $node.");
        }
    }

    /**
     * Открывает опубликованный отчёт из строки реестра, подтверждает удаление и запускает штатное восстановление.
     *
     * @param string $alias Сохранённый ID выбранной задачи.
     * @When /^I remove completed SmoothLingua import "([^"]+)" from the registry$/
     */
    public function remove_from_registry(string $alias): void {
        $this->execute('behat_general::i_visit', ['/mod/smoothlingua/imports.php']);
        $this->open_registry_cleanup($alias);
        $this->remember_form('cleanup', 'registry delete');
        $this->press_import_button('importcleanupconfirm');
        $this->run_import_tasks($alias, 'history purge');
        $this->execute('behat_general::i_run_the_scheduled_task', ['\\mod_smoothlingua\\task\\recover_imports']);
        $this->check_purged_import($alias);
    }

    /**
     * Открывает подтверждение из строки с точным именем файла и ID задания.
     *
     * @param string $alias Ссылка на отчёт.
     * @When /^I open SmoothLingua registry cleanup confirmation for "([^"]+)"$/
     */
    public function open_registry_cleanup(string $alias): void {
        global $DB;

        $id = self::$imports[$alias];
        $name = $DB->get_field('smoothlingua_import', 'zipname', ['id' => $id], MUST_EXIST);
        $label = get_string_manager()->get_string('importcleanup', 'mod_smoothlingua', null, $this->page_language());
        $escaper = new Escaper();
        $filename = $escaper->escapeLiteral($name);
        $text = $escaper->escapeLiteral($label);
        $accessible = $escaper->escapeLiteral($label . ' #' . $id);
        $locator = "//*[@id='region-main']//table/tbody/tr[td[1][.=$filename]]"
            . "//a[normalize-space(.)=$text and @aria-label=$accessible]";
        $link = $this->find('xpath', $locator);
        $confirmation = new moodle_url('/mod/smoothlingua/imports.php', ['id' => $id, 'action' => 'confirmcleanup', 'page' => 0]);
        if (!$confirmation->compare(new moodle_url($link->getAttribute('href')), URL_MATCH_EXACT)) {
            throw new RuntimeException('The import row did not link to its exact cleanup confirmation.');
        }
        $this->execute('behat_general::i_click_on', [$link, 'NodeElement']);
        if (!$confirmation->compare(new moodle_url($this->getSession()->getCurrentUrl()), URL_MATCH_EXACT)) {
            throw new RuntimeException('The cleanup link did not open the exact import confirmation.');
        }
    }

    /**
     * Загружает текстовое вложение в редактор описания через штатный диалог TinyMCE.
     *
     * @param string $label Сохраняемый текст ссылки редактора.
     * @When /^I insert the SmoothLingua course summary attachment as "([^"]+)"$/
     */
    public function insert_summary_attachment(string $label): void {
        $oldlanguage = force_current_language($this->page_language());
        try {
            $editor = get_string('coursesummary');
            $title = get_string('createlink', 'tiny_link');
            $this->execute('behat_editor_tiny::i_click_on_button', [get_string('link', 'tiny_link'), $editor]);
            $this->execute('behat_forms::i_set_the_field_to', [get_string('texttodisplay', 'tiny_link'), $label]);
            $this->execute('behat_general::i_click_on_in_the',
                [get_string('browserepositories', 'tiny_link'), 'button', $title, 'dialogue']);
            $this->execute('behat_editor_tiny::i_upload_a_file_in_the_filepicker',
                ['/mod/smoothlingua/tests/fixtures/behat/import/summary.txt']);
        } finally {
            force_current_language($oldlanguage);
        }
    }

    /**
     * Читает фактически сохранённые HTML, формат и байты нативной области курса после публикации.
     *
     * @param string $course Краткое имя курса.
     * @param string $filename Имя вложения Moodle в course/summary.
     * @Then /^the native course summary for "([^"]+)" keeps HTML and its file "([^"]+)"$/
     */
    public function check_summary_file(string $course, string $filename): void {
        global $DB;

        $row = $DB->get_record('course', ['shortname' => $course], 'id,summary,summaryformat', MUST_EXIST);
        $context = \core\context\course::instance((int) $row->id);
        $file = get_file_storage()->get_file($context->id, 'course', 'summary', 0, '/', $filename);
        if ((int) $row->summaryformat !== (int) FORMAT_HTML || !str_contains($row->summary, '<strong>')
                || !str_contains($row->summary, '@@PLUGINFILE@@/' . $filename)
                || !$file instanceof stored_file || $file->get_content() !== "Original course description attachment.\n") {
            throw new RuntimeException("HTML format or native file was not preserved for the course $course.");
        }
    }

    /**
     * Открывает форму настроек существующего CM через штатный маршрут Core.
     *
     * @param string $key Ссылка на сохранённый CM.
     * @When /^I open settings of remembered SmoothLingua publication "([^"]+)"$/
     */
    public function open_publication_settings(string $key): void {
        $url = new moodle_url('/course/modedit.php', ['update' => self::$publications[$key]['cm']]);
        $this->execute('behat_general::i_visit', [$url]);
    }

    /**
     * Создаёт доступные учебные курсы для следующей страницы выдачи поиска.
     *
     * @param string $count Число дополнительных курсов в конце каталога.
     * @Given /^(\d+) additional available Moodle courses exist for the import search$/
     */
    public function create_search_courses(string $count): void {
        $generator = testing_util::get_data_generator();
        for ($index = 1; $index <= (int) $count; $index++) {
            $generator->create_course(['shortname' => "SEARCH$index", 'fullname' => "Search laboratory $index"]);
        }
    }

    /**
     * Ищет разрешённую цель через видимое поле штатной GET формы.
     *
     * @param string $value Поисковый запрос.
     * @When /^I search SmoothLingua course options for "([^"]+)"$/
     */
    public function search_targets(string $value): void {
        $session = $this->getSession();
        $url = new moodle_url($session->getCurrentUrl());
        $form = '//form[@method="get" and contains(@action, "/mod/smoothlingua/import.php")'
            . ' and .//input[@id="id_coursesearch" and @name="coursesearch"]]';
        $this->execute('behat_forms::i_set_the_field_in_container_to', ['id_coursesearch', $form, 'xpath_element', $value]);
        $this->visible_field($form . '//button[@type="submit"]', 'xpath')->click();

        $this->spin(function () use ($session, $url, $value): bool {
            $result = new moodle_url($session->getCurrentUrl());
            return $result->get_path() === $url->get_path()
                && $result->get_param('id') === $url->get_param('id')
                && $result->get_param('coursesearch') === $value
                && $result->get_param('afterchoiceid') === null;
        }, exception: new RuntimeException('Course search did not return to the same import with the requested search.'));
    }

    /**
     * Проверяет количество активных точных совпадений в нативном select цели.
     *
     * @param string $count Ожидаемое число реальных курсов без варианта «Выбрать».
     * @Then /^the SmoothLingua course choice lists (\d+) eligible exact matches$/
     */
    public function check_exact_matches(string $count): void {
        $page = $this->getSession()->getPage();
        if (count($page->findAll('css', 'select[name="courseid"] option[value]:not([value=""])')) !== (int) $count) {
            throw new RuntimeException('Unexpected number of eligible exact course-name matches.');
        }
    }

    /**
     * Выбирает категорию штатным Moodle select, который открывает форму создания курса.
     *
     * @param string $name Название категории Moodle.
     * @When /^I choose SmoothLingua creation category "([^"]+)"$/
     */
    public function choose_category(string $name): void {
        global $DB;

        $id = (string) $DB->get_field('course_categories', 'id', ['name' => $name], MUST_EXIST);
        $this->visible_field('select[name="categoryid"]')->selectOption($id);
        if (!$this->getSession()->wait(self::get_timeout(),
                'Boolean(document.querySelector(\'form:has(input[name="type"][value="createcourse"]) input[name="fullname"]\'))')) {
            throw new RuntimeException('Selecting the Moodle category did not open the creation form.');
        }
    }

    /**
     * Добавляет вторую учётную запись через штатную форму администраторов Moodle.
     *
     * @param string $recipient Имя пользователя в текущем изолированном сценарии.
     * @When /^I add "([^"]+)" to the Moodle site administrators for the import check$/
     */
    public function add_import_site_administrator(string $recipient): void {
        global $CFG, $DB;

        $userid = (int) $DB->get_field('user', 'id', ['username' => $recipient], MUST_EXIST);
        $this->execute('behat_general::i_visit', ['/admin/roles/admins.php']);
        $this->find('css', '#addselect')->selectOption((string) $userid);
        $this->find('css', '#addadmisform #add')->click();
        $this->execute('behat_forms::press_button', ['Continue']);
        $this->find('css', '#removeselect option[value="' . $userid . '"]');

        // Веб-запрос изменил список администраторов, который CLI Behat загрузил до сценария.
        $CFG->siteadmins = $DB->get_field('config', 'value', ['name' => 'siteadmins'], MUST_EXIST);
        if (!is_siteadmin($userid)) {
            throw new RuntimeException('Moodle did not persist the administrator selected in the browser.');
        }
    }

    /**
     * Находит принятое Mailpit письмо конкретного события и сверяет получателя, тело и точную ссылку.
     *
     * @param string $language Язык профиля адресата.
     * @param string $recipient Учётная запись адресата письма.
     * @param string $subject Точная тема из сценария.
     * @param string $alias Сохранённый ID задачи импорта.
     * @param string $fragment Локализованная строка, различающая сообщения с общей темой.
     * @param string $course Краткое имя разрешённой цели или none до выбора.
     * @Then /^the "(en|ru)" import email to "([^"]+)" titled "([^"]+)" for "([^"]+)" includes "([^"]+)" and course "([^"]+)"$/
     */
    public function assert_import_email(
        string $language,
        string $recipient,
        string $subject,
        string $alias,
        string $fragment,
        string $course,
    ): void {
        global $DB;

        $email = $DB->get_field('user', 'email', ['username' => $recipient], MUST_EXIST);
        $catcher = new \core\test\mailpit_email_catcher(TEST_EMAILCATCHER_API_SERVER);
        $bodies = [];
        foreach ($catcher->get_messages(showdetails: true) as $mail) {
            if ($mail->get_subject() !== $subject || !$mail->has_recipient($email)) {
                continue;
            }
            // Почтовый процессор Moodle переносит строки внутри фразы и перед ссылкой.
            $body = ' ' . trim(preg_replace('/[ \t\r\n]+/', ' ', $mail->get_body_text() ?? '')) . ' ';
            if (!str_contains($body, " $fragment ")) {
                continue;
            }
            if (iterator_count($mail->get_recipients()) !== 1 || iterator_count($mail->get_cc()) !== 0
                    || iterator_count($mail->get_bcc()) !== 0) {
                throw new RuntimeException('An import email included an unintended recipient.');
            }
            $bodies[] = $body;
        }
        if (count($bodies) !== 1) {
            throw new RuntimeException("Expected one matching Mailpit message for import $alias and recipient $recipient.");
        }
        $this->assert_import_email_body($bodies[0], $language, $alias, $course);
    }

    /** Проверяет машинные координаты ссылки, допустимую цель и отсутствие закрытых данных. */
    private function assert_import_email_body(string $body, string $language, string $alias, string $course): void {
        global $DB;

        $id = self::$imports[$alias];
        $url = new moodle_url('/mod/smoothlingua/imports.php', ['id' => $id]);
        [$task, $link, $courseprefix, $number] = $language === 'ru'
            ? ['Задача импорта №', 'Открыть задачу импорта', 'Курс: ', '№']
            : ['Import task #', 'View import task', 'Course: ', '#'];
        if (!str_contains($body, " $task$id ") || !str_contains($body, " $link: " . $url->out(false) . ' ')) {
            throw new RuntimeException("The import email did not identify or link the exact import $alias.");
        }
        if (preg_match('~\.zip\b|sesskey=|stack trace|/dataroot/|/spool/~i', $body)) {
            throw new RuntimeException('The import email disclosed a package name, session details, or internal diagnostics.');
        }
        $coursecount = substr_count($body, ' ' . $courseprefix);
        if ($course === 'none') {
            if ($coursecount !== 0) {
                throw new RuntimeException('The pre-choice import email disclosed a course.');
            }
            return;
        }
        $target = $DB->get_record('course', ['shortname' => $course], 'id,fullname', MUST_EXIST);
        if ($coursecount !== 1 || !str_contains($body, " $courseprefix$target->fullname ($number$target->id) ")) {
            throw new RuntimeException('The import email did not identify its permitted Moodle course.');
        }
    }

    /**
     * Открывает конкретное уведомление текущего пользователя в штатном меню Moodle.
     *
     * @param string $subject Точная тема адресованного уведомления.
     * @param string $alias Сохранённый ID задачи импорта.
     * @When /^I follow the SmoothLingua import popup "([^"]+)" for "([^"]+)"$/
     */
    public function follow_import_popup(string $subject, string $alias): void {
        global $DB;

        $jobid = self::$imports[$alias];
        $expected = (new moodle_url('/mod/smoothlingua/imports.php', ['id' => $jobid]))->out(false);
        $recipientid = (int) $DB->get_field('smoothlingua_import', 'userid', ['id' => $jobid], MUST_EXIST);
        $notices = $this->find_import_notifications($recipientid, $subject, $expected);
        if (count($notices) !== 1) {
            throw new RuntimeException('Expected one matching import notification for the initiating administrator.');
        }
        $noticeid = (int) reset($notices)->id;
        $markread = (new moodle_url('/message/output/popup/mark_notification_read.php', [
            'notificationid' => $noticeid,
        ]))->out(false);
        $popover = $this->find('css', '#nav-notification-popover-container');
        $xpath = './/*[@data-region="notification-content-item-container" and @data-id="' . $noticeid
            . '"]//a[@data-action="content-item-link" and contains(@aria-label, ' . (new Escaper())->escapeLiteral($subject) . ')]';
        $notification = $this->spin(function () use ($popover, $xpath, $expected, $markread): \Behat\Mink\Element\NodeElement|false {
            foreach ($popover->findAll('xpath', $xpath) as $link) {
                if (in_array($link->getAttribute('href'), [$expected, $markread], true)) {
                    return $link;
                }
            }
            return false;
        }, exception: new RuntimeException('The import popover did not direct the recipient to the exact task.'));
        $notification->click();
        $this->report_identity($alias);
    }
}
