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
use core\context\system;
use core\context\user;
use core\session\manager;
use mod_smoothlingua\local\import\submissions;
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
    private array $imports = [];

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
            $this->imports[$row['package']] = (int) $DB->insert_record('smoothlingua_import', [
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
     * Принимает ZIP штатной службой и оставляет первую порцию в очереди.
     *
     * @param string $package Уникальное имя файла в сценарии.
     * @param string $course Полное название курса в манифесте.
     * @param string $username Имя пользователя Moodle, принявшего пакет.
     * @Given /^the SmoothLingua package "([^"]+)" for course "([^"]+)" is accepted for "([^"]+)"$/
     */
    public function accept_package(string $package, string $course, string $username): void {
        global $DB, $USER;

        $owner = $DB->get_record('user', ['username' => $username], '*', MUST_EXIST);
        $version = '1.0';
        $lesson = [
            'id' => pathinfo($package, PATHINFO_FILENAME), 'version' => 1, 'title' => 'Import example',
            'subtitle' => null, 'lineCount' => 1, 'createdAt' => '2026-01-01T00:00:00Z',
        ];
        $manifest = ['formatVersion' => $version, 'createdAt' => $lesson['createdAt'], 'course' => [
            'title' => $course, 'sections' => [], 'lessons' => [$lesson + ['fileName' => 'l001.json', 'order' => null]],
        ]];
        $node = [
            'id' => 'intro', 'type' => 'text', 'flags' => (object) [], 'nodes' => [],
            'data' => [['type' => 'text', 'role' => 'body', 'value' => 'Read this.', 'answers' => [], 'hint' => '']],
        ];
        $page = ['id' => 'example', 'title' => 'Example', 'nodes' => [$node]];
        $document = ['formatVersion' => $version, 'document' => $lesson + ['pages' => [$page]]];
        $original = $USER;
        manager::set_user($owner);
        try {
            $draft = file_get_unused_draft_itemid();
            $file = get_file_packer('application/zip')->archive_to_storage([
                'manifest.json' => [json_encode($manifest, JSON_THROW_ON_ERROR)],
                'l001.json' => [json_encode($document, JSON_THROW_ON_ERROR)],
            ], user::instance((int) $owner->id)->id, 'user', 'draft', $draft, '/', $package, (int) $owner->id);
            if (!$file instanceof stored_file) {
                throw new RuntimeException("Failed to create the fixture package $package.");
            }
            $this->imports[$package] = submissions::accept((int) $owner->id, $draft);
        } finally {
            manager::set_user($original);
        }
    }

    /**
     * Запускает готовые задачи Moodle до ожидаемого этапа нужного импорта.
     *
     * @param string $package Уникальное имя файла в сценарии.
     * @param string $milestone Ожидаемое состояние импорта после задач.
     * @When /^I run Moodle ad hoc tasks until SmoothLingua package "([^"]+)" (awaits a selection|is ready for history purge)$/
     */
    public function run_import_tasks(string $package, string $milestone): void {
        global $DB;

        $id = $this->imports[$package];
        $expected = $milestone === 'awaits a selection' ? 'awaitingchoice' : 'purging';
        $deadline = hrtime(true) + 20_000_000_000;
        do {
            $this->execute('behat_general::i_run_all_adhoc_tasks');
            $job = $DB->get_record('smoothlingua_import', ['id' => $id], 'id, status, phase, errorcode', MUST_EXIST);
            if ($job->status === $expected) {
                return;
            }
            if (!in_array($job->status, ['queued', 'running', 'retrying'], true)) {
                break;
            }
            // Новая порция может стать доступна только на следующем проходе ядра Moodle.
            usleep(100_000);
        } while (hrtime(true) < $deadline);

        $diagnostic = $job->errorcode ?? 'none';
        throw new RuntimeException("Import $package did not reach $expected. Last state: $job->status/$job->phase ($diagnostic).");
    }

    /**
     * Открывает карточку по ID известного пакета.
     *
     * @param string $package Уникальное имя файла в сценарии.
     * @When /^I open the SmoothLingua report for package "([^"]+)"$/
     */
    public function open_import_report(string $package): void {
        $url = new moodle_url('/mod/smoothlingua/imports.php', ['id' => $this->imports[$package]]);
        $this->execute('behat_general::i_visit', [$url]);
    }

    /**
     * Проверяет отказ по адресу карточки или подтверждения известного пакета.
     *
     * @param string $page Вид защищённой страницы.
     * @param string $package Уникальное имя файла в сценарии.
     * @Then /^the SmoothLingua (report|cleanup confirmation) for package "([^"]+)" should deny access without exposing the package$/
     */
    public function deny_import_page(string $page, string $package): void {
        $params = ['id' => $this->imports[$package]];
        if ($page === 'cleanup confirmation') {
            $params['action'] = 'confirmcleanup';
        }
        $this->assert_import_denied($params, $package);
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
     */
    private function assert_import_denied(array $params, ?string $package = null): void {
        $url = new moodle_url('/mod/smoothlingua/imports.php', $params);
        $session = $this->getSession();
        $return = $session->getCurrentUrl();
        $expected = get_string('nopermissions', 'error', get_string('smoothlingua:import', 'mod_smoothlingua'));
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
        $heading = 'Import ' . $this->imports[$package];
        $this->execute('behat_general::should_exist', ["//h2[normalize-space(.)='$heading']", 'xpath_element']);
        $this->execute('behat_general::assert_page_contains_text', [$package]);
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
        $id = $this->imports[$package];
        foreach (['smoothlingua_imp_scope', 'smoothlingua_imp_lesson', 'smoothlingua_imp_piece'] as $table) {
            if (!$DB->record_exists($table, ['importid' => $id])) {
                throw new RuntimeException("Expected stored history for $package in $table.");
            }
        }
        if (!get_file_storage()->file_exists(system::instance()->id, 'mod_smoothlingua', 'importzip', $id, '/', $package)) {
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

        $id = $this->imports[$package];
        if ($DB->record_exists('smoothlingua_import', ['id' => $id])) {
            throw new RuntimeException("The import for $package still exists.");
        }
        foreach (['smoothlingua_imp_scope', 'smoothlingua_imp_lesson', 'smoothlingua_imp_piece'] as $table) {
            if ($DB->record_exists($table, ['importid' => $id])) {
                throw new RuntimeException("The import for $package still has records in $table.");
            }
        }
        if (get_file_storage()->get_area_files(system::instance()->id, 'mod_smoothlingua', 'importzip', $id) !== []) {
            throw new RuntimeException("The import for $package still has ZIP records.");
        }
    }
}
