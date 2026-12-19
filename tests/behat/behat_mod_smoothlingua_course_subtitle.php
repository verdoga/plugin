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

use Behat\Mink\Element\NodeElement;
use core\context\user;
use core\session\manager;
use core_availability\tree;
use core_courseformat\formatactions;

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Проверяет карточку Moodle, доступ к подзаголовку и локализованное название типа урока.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_course_subtitle extends behat_base {
    /** @var array<string, array{href: string, cacherev: int}> Снимки ссылки и версии общего кэша курса. */
    private array $observations = [];

    /**
     * Проверяет доступность установленного перевода ядра для браузерных сценариев.
     *
     * @param string $language Ожидаемый язык Moodle.
     * @Given /^the Behat site has the enabled Moodle language pack "(en|ru)"$/
     */
    public function require_moodle_language_pack(string $language): void {
        $strings = get_string_manager();
        $expectedcancel = $language === 'ru' ? 'Отмена' : 'Cancel';
        if (!$strings->translation_exists($language, false)
                || $strings->get_string('cancel', 'moodle', null, $language) !== $expectedcancel) {
            throw new RuntimeException(
                "The Behat site requires an installed and enabled Moodle language pack ($language) with translated core strings."
            );
        }
    }

    /**
     * Включает редактирование стандартным шагом Moodle на языке текущего документа.
     *
     * @When /^I turn Moodle editing mode on in the current interface language$/
     */
    public function turn_on_localised_editing(): void {
        $page = $this->getSession()->getPage();
        $language = $page->find('css', 'html[lang]')?->getAttribute('lang');
        if (!in_array($language, ['en', 'ru'], true)) {
            throw new RuntimeException('The current Moodle document must declare its English or Russian language.');
        }
        $previouslanguage = force_current_language($language);
        try {
            $this->execute('behat_navigation::i_turn_editing_mode_on');
        } finally {
            force_current_language($previouslanguage);
        }
    }

    /**
     * Загружает ZIP через общий пользовательский маршрут, выбирает цель и ждёт её публикации.
     *
     * @param string $filename Архив из набора подзаголовков.
     * @param string $alias Уникальное имя отчёта.
     * @param string $course Краткое имя существующего курса Moodle.
     * @When /^I upload the course subtitle archive "([a-z0-9-]+\.zip)" as "([^"]+)" into "([^"]+)"$/
     */
    public function upload_archive(string $filename, string $alias, string $course): void {
        $this->execute('behat_general::i_visit', ['/mod/smoothlingua/import.php?lang=en']);
        $path = __DIR__ . "/../fixtures/behat/course_subtitle/$filename";
        $this->execute('behat_repository_upload::i_upload_file_to_filemanager', [$path, 'Lesson package (ZIP)']);
        $this->execute('behat_forms::press_button', ['Queue import']);
        $this->execute('behat_mod_smoothlingua_import_admin::remember_report', [$alias]);
        $this->execute('behat_mod_smoothlingua_import_admin::choose_course', [$course, 'keep', $alias]);
        $this->execute('behat_mod_smoothlingua_import_admin::finish_layout', [$alias]);
    }

    /**
     * Готовит форматированное интро с настоящим файлом, оставляя управление показом штатной форме.
     *
     * @param string $lesson Опубликованное имя урока.
     * @param string $shortname Краткое имя курса Moodle.
     * @Given /^the SmoothLingua lesson "([^"]+)" in "([^"]+)" has a native introduction with a file$/
     */
    public function prepare_intro(string $lesson, string $shortname): void {
        global $CFG, $USER;

        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/filelib.php');

        [$course, $cm] = $this->activity($shortname, $lesson);
        $original = $USER;
        manager::set_user(get_admin());
        try {
            [$cm, , , $data] = get_moduleinfo_data($cm, $course);
            $draftid = $data->introeditor['itemid'];
            $drafturl = moodle_url::make_draftfile_url($draftid, '/', 'note.txt');
            get_file_storage()->create_file_from_string([
                'contextid' => user::instance((int) $USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
                'itemid' => $draftid, 'filepath' => '/', 'filename' => 'note.txt',
            ], 'Introduction attachment');
            $data->introeditor['text'] = '<p><strong>Formatted introduction</strong> '
                . html_writer::link($drafturl, 'Introduction file') . '</p>';
            $data->introeditor['format'] = FORMAT_HTML;
            $data->showdescription = 0;
            update_moduleinfo($cm, $data, $course);
        } finally {
            manager::set_user($original);
        }
    }

    /**
     * Задаёт штатное групповое ограничение и собственное правило завершения для начального состояния.
     *
     * @param string $lesson Опубликованное имя урока.
     * @param string $group Имя группы с допуском.
     * @param string $shortname Краткое имя курса Moodle.
     * @Given /^the SmoothLingua lesson "([^"]+)" is restricted to group "([^"]+)" with completion in "([^"]+)"$/
     */
    public function prepare_restriction(string $lesson, string $group, string $shortname): void {
        global $CFG, $DB, $USER;

        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/filelib.php');

        [$course, $cm] = $this->activity($shortname, $lesson);
        $groupid = (int) $DB->get_field('groups', 'id', ['courseid' => $course->id, 'name' => $group], MUST_EXIST);
        $original = $USER;
        manager::set_user(get_admin());
        try {
            [$cm, , , $data] = get_moduleinfo_data($cm, $course);
            $data->availabilityconditionsjson = json_encode(
                tree::get_root_json([\availability_group\condition::get_json($groupid)]),
                JSON_THROW_ON_ERROR,
            );
            $data->completionunlocked = 1;
            $data->completion = COMPLETION_TRACKING_AUTOMATIC;
            $data->completionalltasks = 1;
            update_moduleinfo($cm, $data, $course);
        } finally {
            manager::set_user($original);
        }
    }

    /**
     * Размещает уже опубликованный урок в скрытом разделе для проверки видимости у ученика.
     *
     * @param string $lesson Опубликованное имя урока.
     * @param string $shortname Краткое имя курса Moodle.
     * @Given /^the published SmoothLingua lesson "([^"]+)" is placed in hidden section 1 of "([^"]+)"$/
     */
    public function prepare_hidden_section(string $lesson, string $shortname): void {
        [$course, $cm] = $this->activity($shortname, $lesson);
        $section = get_fast_modinfo($course)->get_section_info(1, MUST_EXIST);
        formatactions::cm($course)->move_end_section((int) $cm->id, (int) $section->id);
        $section = get_fast_modinfo($course)->get_section_info(1, MUST_EXIST);
        formatactions::section($course)->set_visibility($section, false);
    }

    /**
     * Скрывает уже опубликованный урок штатным действием Moodle.
     *
     * @param string $lesson Опубликованное имя урока.
     * @param string $shortname Краткое имя курса Moodle.
     * @Given /^the published SmoothLingua lesson "([^"]+)" is hidden in "([^"]+)"$/
     */
    public function prepare_hidden_activity(string $lesson, string $shortname): void {
        [$course, $cm] = $this->activity($shortname, $lesson);
        formatactions::cm($course)->set_visibility((int) $cm->id, 0);
    }

    /**
     * Возвращает исходные записи Moodle для подготовки CM.
     *
     * @param string $shortname Краткое имя курса.
     * @param string $lesson Опубликованное имя урока.
     * @return array{stdClass, stdClass} Курс и его элемент.
     */
    private function activity(string $shortname, string $lesson): array {
        global $DB;

        $course = $DB->get_record('course', ['shortname' => $shortname], '*', MUST_EXIST);
        $instance = $DB->get_field('smoothlingua', 'id', ['course' => $course->id, 'name' => $lesson], MUST_EXIST);
        return [$course, get_coursemodule_from_instance('smoothlingua', $instance, $course->id, false, MUST_EXIST)];
    }

    /**
     * Проверяет видимую строку, число абзацев и положение относительно нативной ссылки.
     *
     * @param string $name Имя карточки.
     * @param string $expected Буквальный подзаголовок, пустая строка при отсутствии.
     * @Then /^the Moodle card for "([^"]+)" should have the literal SmoothLingua subtitle "([^"]*)"$/
     */
    public function assert_subtitle(string $name, string $expected): void {
        $card = $this->card($name);
        $paragraphs = $card->findAll('css', '.smoothlingua-course-subtitle');
        if ($expected === '') {
            if ($paragraphs !== []) {
                throw new RuntimeException("Unexpected subtitle paragraph for $name.");
            }
            return;
        }
        if (count($paragraphs) !== 1 || !$paragraphs[0]->isVisible()) {
            throw new RuntimeException("Expected one visible subtitle paragraph for $name.");
        }
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $actual = $driver->executeScript(<<<'JS'
            const paragraph = arguments[0];
            const card = paragraph.closest('[data-region="activity-card"]');
            const title = card.querySelector('.activity-name-area .instancename');
            const description = paragraph.closest('.activity-altcontent');
            if (!title || !description || !card.contains(description)) {
                return null;
            }
            let first = paragraph;
            while (first !== description && first === first.parentElement.firstElementChild) {
                first = first.parentElement;
            }
            const followsTitle = title.compareDocumentPosition(paragraph) & Node.DOCUMENT_POSITION_FOLLOWING;
            return paragraph.matches('p') && first === description && followsTitle
                && !paragraph.closest('a') && !paragraph.querySelector('a, em') ? paragraph.textContent : null;
            JS, [$this->get_webdriver_element_from_node_element($paragraphs[0])]);
        if ($actual !== $expected) {
            throw new RuntimeException("Unexpected text, contents or placement of the subtitle for $name.");
        }
    }

    /**
     * Находит ровно одну нативную карточку по имени экземпляра.
     *
     * @param string $name Имя экземпляра из курса.
     * @return NodeElement Видимая карточка.
     */
    private function card(string $name): NodeElement {
        $attribute = json_encode($name, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $cards = $this->getSession()->getPage()->findAll('css', "[data-region=activity-card][data-activityname=$attribute]");
        if (count($cards) !== 1 || !$cards[0]->isVisible()) {
            throw new RuntimeException("Expected one visible Moodle card for $name.");
        }
        return $cards[0];
    }

    /**
     * Проверяет исходное имя и единственную ссылку, затем находит то же имя в индексе курса.
     *
     * @param string $name Исходное название урока.
     * @Then /^the Moodle card and course index should keep the authored lesson name "([^"]+)"$/
     */
    public function assert_names(string $name): void {
        $link = $this->title_link($name);
        parse_str((string) parse_url((string) $link->getAttribute('href'), PHP_URL_QUERY), $params);
        $id = (int) ($params['id'] ?? 0);
        $indexlinks = $this->getSession()->getPage()->findAll('css', "#course-index-cm-$id a[data-for=cm_name]");
        if (count($indexlinks) !== 1 || $indexlinks[0]->getText() !== $name) {
            throw new RuntimeException("The course index did not preserve $name for CM $id.");
        }
    }

    /**
     * Возвращает единственную ссылку на урок из карточки после проверки её видимого имени.
     *
     * @param string $name Имя урока.
     * @return NodeElement Нативная ссылка.
     */
    private function title_link(string $name): NodeElement {
        $selector = 'a[href*="/mod/smoothlingua/view.php?"]';
        $card = $this->card($name);
        $links = $card->findAll('css', $selector);
        $title = $card->find('css', ".activity-name-area $selector .instancename");
        if (count($links) !== 1 || !$links[0]->isVisible() || $title === null) {
            throw new RuntimeException("Expected one native activity title link with the text $name.");
        }
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $text = $driver->executeScript(<<<'JS'
            return Array.from(arguments[0].childNodes)
                .filter(node => node.nodeType !== Node.ELEMENT_NODE || !node.matches('.accesshide, .visually-hidden'))
                .map(node => node.textContent).join('').trim();
            JS, [$this->get_webdriver_element_from_node_element($title)]);
        if ($text !== $name) {
            throw new RuntimeException("The visible activity title did not preserve $name.");
        }
        return $links[0];
    }

    /**
     * Открывает урок по единственной ссылке нативной карточки курса.
     *
     * @param string $name Имя урока.
     * @When /^I open the SmoothLingua lesson "([^"]+)" from its Moodle card$/
     */
    public function open_lesson(string $name): void {
        $this->title_link($name)->click();
    }

    /**
     * Открывает штатную форму из меню этого CM и проверяет адрес после редиректа Moodle.
     *
     * @param string $name Имя урока в списке курса.
     * @When /^I open the Moodle settings from the menu of SmoothLingua lesson "([^"]+)"$/
     */
    public function open_lesson_settings(string $name): void {
        $card = $this->card($name);
        $titlelink = $card->find('css', '.activity-name-area a[href*="/mod/smoothlingua/view.php?"]');
        $settingslinks = $card->findAll('css', '[role="menu"].show a.editing_update[href]');
        if ($titlelink === null || count($settingslinks) !== 1 || !$settingslinks[0]->isVisible()) {
            throw new RuntimeException("Expected the visible Moodle settings link in the open menu of $name.");
        }
        $lessonurl = new moodle_url($titlelink->getAttribute('href'));
        $selection = new moodle_url($settingslinks[0]->getAttribute('href'));
        $cmid = (int) $lessonurl->get_param('id');
        if ($cmid <= 0 || !str_ends_with($selection->get_path(), '/course/mod.php')
                || (int) $selection->get_param('update') !== $cmid) {
            throw new RuntimeException("The Moodle settings link does not identify the CM of $name.");
        }

        $settingslinks[0]->click();
        $form = new moodle_url($this->getSession()->getCurrentUrl());
        if (!str_ends_with($form->get_path(), '/course/modedit.php') || (int) $form->get_param('update') !== $cmid) {
            throw new RuntimeException("Moodle did not open the edit form for CM $cmid.");
        }
    }

    /**
     * Проверяет штатное интро и читает файл по ссылке его пользователя.
     *
     * @param string $name Имя урока.
     * @Then /^the Moodle card for "([^"]+)" should show its formatted introduction and downloadable file$/
     */
    public function assert_intro(string $name): void {
        $card = $this->card($name);
        $strong = $card->find('css', '.activity-altcontent strong');
        $link = $card->find('css', '.activity-altcontent a[href*="/mod_smoothlingua/intro/note.txt"]');
        if (!$strong?->isVisible() || $strong->getText() !== 'Formatted introduction'
                || !$link?->isVisible() || $link->getText() !== 'Introduction file') {
            throw new RuntimeException("The formatted Moodle introduction or its file is missing for $name.");
        }
        $this->assert_response_text((string) $link->getAttribute('href'), 'Introduction attachment', true);
    }

    /**
     * Проверяет отсутствие авторских строк в DOM и в свежем серверном HTML под текущей сессией.
     *
     * @param string $subtitle Запрещённая авторская строка.
     * @Then /^the Moodle course response should omit SmoothLingua author text "([^"]+)"$/
     */
    public function assert_no_author_text(string $subtitle): void {
        $page = $this->getSession()->getPage();
        if (str_contains(html_entity_decode($page->getContent(), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $subtitle)) {
            throw new RuntimeException('The course DOM reveals restricted author text.');
        }
        $this->assert_response_text($this->getSession()->getCurrentUrl(), $subtitle, false);
    }

    /**
     * Читает обычный HTTP GET в текущей сессии для проверки сырого ответа Moodle.
     *
     * @param string $url Проверяемый адрес.
     * @param string $text Контрольное содержимое.
     * @param bool $present Проверить присутствие или отсутствие текста.
     */
    private function assert_response_text(string $url, string $text, bool $present): void {
        $driver = $this->getSession()->getDriver()->getWebDriver();
        $response = $driver->executeAsyncScript(<<<'JS'
            const complete = arguments[arguments.length - 1];
            fetch(arguments[0], {credentials: 'same-origin'})
                .then(async response => complete([response.status, await response.text()]))
                .catch(() => complete([0, '']));
            JS, [$url]);
        $body = html_entity_decode($response[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($response[0] !== 200 || str_contains($body, $text) !== $present) {
            throw new RuntimeException('The authenticated HTTP response did not match the expected content.');
        }
    }

    /**
     * Запоминает нативную ссылку и текущую версию кэша после загрузки страницы учащимся.
     *
     * @param string $name Имя урока.
     * @param string $shortname Краткое имя курса.
     * @Then /^I remember the Moodle course cache and link for "([^"]+)" in "([^"]+)"$/
     */
    public function remember_course(string $name, string $shortname): void {
        $this->observations[$shortname] = $this->observation($name, $shortname);
    }

    /**
     * Сравнивает версию кэша и ссылку после нового запроса, затем сохраняет версию для следующей замены.
     *
     * @param string $name Имя урока.
     * @param string $shortname Краткое имя курса.
     * @param string $expected Ожидаемое изменение версии.
     * @Then /^the Moodle link for "([^"]+)" in "([^"]+)" should be unchanged and the course cache should be "(newer|unchanged)"$/
     */
    public function assert_course_cache(string $name, string $shortname, string $expected): void {
        $before = $this->observations[$shortname];
        $after = $this->observation($name, $shortname);
        $ok = $expected === 'newer' ? $after['cacherev'] > $before['cacherev'] : $after['cacherev'] === $before['cacherev'];
        if ($after['href'] !== $before['href'] || !$ok) {
            throw new RuntimeException("Unexpected Moodle URL or cache revision for $shortname.");
        }
        $this->observations[$shortname] = $after;
    }

    /**
     * Читает версию курса и наблюдает ссылку на странице без обновления кэша.
     *
     * @param string $name Имя урока.
     * @param string $shortname Краткое имя курса.
     * @return array{href: string, cacherev: int} Наблюдение после GET.
     */
    private function observation(string $name, string $shortname): array {
        global $DB;

        $course = $DB->get_record('course', ['shortname' => $shortname], 'id,cacherev', MUST_EXIST);
        $url = new moodle_url($this->getSession()->getCurrentUrl());
        if ($url->get_param('id') !== (string) $course->id) {
            throw new RuntimeException("The student has not opened the requested Moodle course $shortname.");
        }
        return ['href' => (string) $this->title_link($name)->getAttribute('href'), 'cacherev' => (int) $course->cacherev];
    }

    /**
     * Меняет язык интерфейса той же сессии штатным параметром запроса Moodle.
     *
     * @param string $shortname Краткое имя курса.
     * @param string $lang Язык интерфейса.
     * @When /^I open Moodle course "([^"]+)" in interface language "(en|ru)"$/
     */
    public function open_localised_course(string $shortname, string $lang): void {
        global $DB;

        $id = (int) $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        $this->execute('behat_general::i_visit', [new moodle_url('/course/view.php', ['id' => $id, 'lang' => $lang])]);
    }

    /**
     * Открывает список уроков через штатный индекс типа активности.
     *
     * @param string $shortname Краткое имя курса.
     * @When /^I open the SmoothLingua activity index for course "([^"]+)"$/
     */
    public function open_index(string $shortname): void {
        global $DB;

        $id = (int) $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        $this->execute('behat_general::i_visit', [new moodle_url('/mod/smoothlingua/index.php', ['id' => $id])]);
    }

    /**
     * Проверяет точное имя, ссылку и множественное название на странице списка уроков.
     *
     * @param string $type Множественное имя типа.
     * @param string $name Имя экземпляра.
     * @Then /^the SmoothLingua activity index should have the heading "([^"]+)" and author link "([^"]+)"$/
     */
    public function assert_index(string $type, string $name): void {
        $page = $this->getSession()->getPage();
        $heading = $page->find('css', '#region-main h2');
        $links = $page->findAll('css', '#region-main table.mod_index a[href*="/mod/smoothlingua/view.php?"]');
        if (!$heading?->isVisible() || $heading->getText() !== $type
                || count($links) !== 1 || !$links[0]->isVisible() || $links[0]->getText() !== $name) {
            throw new RuntimeException('The visible activity index does not preserve the type and exact author name.');
        }
    }

    /**
     * Проверяет единственный заголовок Moodle с авторским именем.
     *
     * @param string $name Точное авторское имя урока.
     * @Then /^the open SmoothLingua lesson should have only one H1 named "([^"]+)"$/
     */
    public function assert_lesson_heading(string $name): void {
        $headings = $this->getSession()->getPage()->findAll('css', 'h1');
        if (count($headings) !== 1 || !$headings[0]->isVisible() || $headings[0]->getText() !== $name) {
            throw new RuntimeException("Expected a single visible lesson H1 with the exact name $name.");
        }
    }
}
