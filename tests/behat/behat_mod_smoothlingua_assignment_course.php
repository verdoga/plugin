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
use Behat\Mink\Driver\BrowserKitDriver;
use Behat\Mink\Element\NodeElement;
use core_courseformat\formatactions;
use Symfony\Component\DomCrawler\Form;

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Настраивает предпосылки Moodle и проверяет курсовые формы и страницы SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_assignment_course extends behat_base {
    /** @var Form|null Форма, выданная в текущем BrowserKit-сеансе. */
    private ?Form $savedform = null;

    /** @var array{assignment:string, role:string, pass:string}|null Факты, показанные в строке учащегося. */
    private ?array $savedrole = null;

    /** @var string|null ID цели, показанной в таблице до удаления строки фильтром. */
    private ?string $savedtarget = null;

    /**
     * Открывает фактический URL курсовой страницы, в том числе при проверке доступа.
     *
     * @param string $page Вид назначений.
     * @param string $shortname Краткое имя курса Moodle.
     * @param string|null $management Необязательный переключатель параметров управления.
     * @When /^I open the SmoothLingua "(speech|peer)" assignments page for "([^"]+)"( with management parameters)?$/
     */
    public function visit_assignments(string $page, string $shortname, ?string $management = null): void {
        global $DB;
        $courseid = (int) $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        $params = ['id' => $courseid];
        if ($management !== null && $management !== '') {
            $params += ['scopekind' => 'course', 'scopeid' => $courseid];
        }
        $route = $page === 'speech' ? 'assignments.php' : 'peerassignments.php';
        $this->getSession()->visit((new moodle_url('/mod/smoothlingua/' . $route, $params))->out(false));
    }

    /**
     * Проверяет контекст Moodle по текущему адресу и ссылке курса во вторичном меню.
     *
     * @param string $shortname Краткое имя курса Moodle.
     * @Then /^the SmoothLingua assignments page should retain Moodle course "([^"]+)"$/
     */
    public function retains_course(string $shortname): void {
        global $DB;
        $courseid = (int) $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        $current = new moodle_url($this->getSession()->getCurrentUrl());
        if ((string) $current->get_param('id') !== (string) $courseid) {
            throw new RuntimeException("The assignments page lost course $shortname.");
        }
        $href = (new moodle_url('/course/view.php', ['id' => $courseid]))->out(false);
        $literal = (new \Behat\Mink\Selector\Xpath\Escaper())->escapeLiteral($href);
        $this->find(
            'xpath',
            "//*[contains(concat(' ', normalize-space(@class), ' '), ' secondary-navigation ')]//a[@href=$literal]",
        );
    }

    /**
     * Проверяет штатный отказ Moodle для закрытого прямого адреса в текущем сеансе.
     *
     * @param string $page Вид назначений.
     * @param string $shortname Краткое имя курса Moodle.
     * @param string $management Необязательные параметры формы управления.
     * @param string $private Сведения, которые нельзя возвращать в ответе.
     * @Then /^the SmoothLingua "(speech|peer)" assignments request for "([^"]+)"( with management parameters)? should deny access without revealing "([^"]+)"$/
     */
    public function assignments_denied(string $page, string $shortname, string $management, string $private): void {
        $session = $this->getSession();
        $returnurl = $session->getCurrentUrl();
        try {
            $this->visit_assignments($page, $shortname, $management);
            $document = $session->getPage();
            $path = parse_url($session->getCurrentUrl(), PHP_URL_PATH);
            $login = str_ends_with((string) $path, '/login/index.php') || str_ends_with((string) $path, '/enrol/index.php');
            $text = $document->getText();
            if (!$login && !str_contains($text, 'you do not currently have permissions to do that')
                    && !str_contains($text, 'Course or activity not accessible.')) {
                throw new RuntimeException('Expected a Moodle permission denial or a login page.');
            }
            foreach (explode(',', $private) as $value) {
                if (str_contains($document->getContent(), trim($value))) {
                    throw new RuntimeException("The restricted assignments response disclosed $value.");
                }
            }
        } finally {
            // Behat считает непроверенный экран исключения ошибкой после завершения шага.
            $session->visit($returnurl);
        }
    }

    /**
     * Сохраняет изменение через единственную разрешённую пользователю курсовую страницу.
     *
     * @param string $page Разрешённая страница.
     * @When /^I save the permitted SmoothLingua "(speech|peer)" change$/
     */
    public function save_permitted_change(string $page): void {
        if ($page === 'peer') {
            $this->press_peer_action('Add', 'Navigation pair');
            return;
        }
        $this->execute('behat_forms::i_set_the_field_to', ['Select Welcome talk', '1']);
        $this->preview_assignments('Set individual mode', 'Individual', '');
        $this->find_button('Apply changes')->press();
    }

    /**
     * Меняет штатный режим группы без выхода из текущего браузерного сеанса.
     *
     * @param string $name Имя урока.
     * @param string $mode Отображаемое название режима Moodle.
     * @Given /^the SmoothLingua lesson "([^"]+)" has group mode "(No groups|Separate groups|Visible groups)"$/
     */
    public function lesson_group_mode(string $name, string $mode): void {
        $cm = $this->course_module($name);
        $groupmode = match ($mode) {
            'No groups' => NOGROUPS,
            'Separate groups' => SEPARATEGROUPS,
            'Visible groups' => VISIBLEGROUPS,
        };
        formatactions::cm((int) $cm->course)->set_groupmode((int) $cm->id, $groupmode);
    }

    /**
     * Скрывает урок через API Moodle в предпосылке проверки доступа.
     *
     * @param string $name Имя урока.
     * @Given /^the SmoothLingua lesson "([^"]+)" is hidden in Moodle$/
     */
    public function hide_lesson(string $name): void {
        $cm = $this->course_module($name);
        formatactions::cm((int) $cm->course)->set_visibility((int) $cm->id, 0);
    }

    /**
     * Размещает урок в разделе или настоящем делегированном подразделе Moodle.
     *
     * @param string $name Имя урока.
     * @param string $destination Номер штатного раздела или ID number элемента «Подраздел».
     * @Given /^the SmoothLingua lesson "([^"]+)" is moved to Moodle section "([^"]+)"$/
     */
    public function move_lesson(string $name, string $destination): void {
        global $DB;
        $cm = $this->course_module($name);
        $modinfo = get_fast_modinfo($cm->course);
        if (ctype_digit($destination)) {
            $section = $modinfo->get_section_info((int) $destination, MUST_EXIST);
        } else {
            $subsectionid = $DB->get_field('course_modules', 'id', [
                'course' => $cm->course, 'idnumber' => $destination,
            ], MUST_EXIST);
            $section = $modinfo->get_cm($subsectionid)->get_delegated_section_info();
        }
        if (!$section || !formatactions::cm((int) $cm->course)->move_end_section((int) $cm->id, (int) $section->id)) {
            throw new RuntimeException("Could not move $name into Moodle section $destination.");
        }
    }

    /**
     * Даёт штатному разделу устойчивое имя для навигации в сценарии.
     *
     * @param string $number Номер раздела.
     * @param string $shortname Краткое имя курса.
     * @param string $name Название раздела.
     * @Given /^Moodle section "(\d+)" in course "([^"]+)" is named "([^"]+)"$/
     */
    public function name_section(string $number, string $shortname, string $name): void {
        global $DB;
        $courseid = (int) $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        $section = get_fast_modinfo($courseid)->get_section_info((int) $number, MUST_EXIST);
        formatactions::section($courseid)->update($section, ['name' => $name]);
    }

    /**
     * Устанавливает штатную группировку элемента курса.
     *
     * @param string $name Имя урока.
     * @param string $grouping Название группировки в курсе.
     * @Given /^the SmoothLingua lesson "([^"]+)" uses Moodle grouping "([^"]+)"$/
     */
    public function lesson_grouping(string $name, string $grouping): void {
        global $DB;
        $cm = $this->course_module($name);
        $groupingid = (int) $DB->get_field('groupings', 'id', ['courseid' => $cm->course, 'name' => $grouping], MUST_EXIST);
        $this->update_lesson($cm, ['groupingid' => $groupingid]);
    }

    /**
     * Включает автоматическое условие завершения SmoothLingua у элемента курса.
     *
     * @param string $name Имя урока.
     * @Given /^the SmoothLingua lesson "([^"]+)" tracks completion of all work$/
     */
    public function lesson_completion(string $name): void {
        $this->update_lesson($this->course_module($name), [
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionunlocked' => 1,
            'completionalltasks' => 1,
        ]);
    }

    /**
     * Устанавливает заданные владельцем значения флагов курса для проверки их отображения.
     *
     * @param string $shortname Краткое имя курса Moodle.
     * @param string $teacher Признак проверки преподавателем.
     * @param string $peer Признак взаимопроверки.
     * @Given /^SmoothLingua course "([^"]+)" has teacher review "([01])" and peer review "([01])"$/
     */
    public function review_flags(string $shortname, string $teacher, string $peer): void {
        global $DB;
        $courseid = (int) $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        $fields = ['courseid' => $courseid, 'teacherreviewenabled' => (int) $teacher, 'peerreviewenabled' => (int) $peer];
        $current = $DB->get_field('smoothlingua_coursecfg', 'id', ['courseid' => $courseid]);
        if ($current === false) {
            $DB->insert_record('smoothlingua_coursecfg', $fields);
        } else {
            $DB->update_record('smoothlingua_coursecfg', ['id' => $current] + $fields);
        }
    }

    /**
     * Удаляет тестовый состав штатным Moodle API в том же браузерном сеансе.
     *
     * @param string $group ID number группы.
     * @param string $shortname Краткое имя курса.
     * @Given /^Moodle group "([^"]+)" is deleted from course "([^"]+)"$/
     */
    public function delete_group(string $group, string $shortname): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/group/lib.php');
        $courseid = (int) $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        $row = $DB->get_record('groups', ['courseid' => $courseid, 'idnumber' => $group], '*', MUST_EXIST);
        if (!groups_delete_group($row)) {
            throw new RuntimeException("Could not delete the Moodle group $group.");
        }
    }

    /**
     * Нажимает нативную кнопку текущей области для конкретной пары.
     *
     * @param string $button Подпись действия.
     * @param string $group Название Moodle-группы.
     * @When /^I use "(Add|Exclude|Remove local rule)" for SmoothLingua peer group "([^"]+)"$/
     */
    public function press_peer_action(string $button, string $group): void {
        $this->find('button', $button, false, $this->peer_group_row($group, $button))->press();
    }

    /**
     * Посылает обычную форму предпросмотра явно выбранных речевых целей.
     *
     * @param string $operation Отображаемое название операции.
     * @param string $mode Отображаемое название режима.
     * @param string $groups Список названий групп через запятую.
     * @When /^I preview SmoothLingua "([^"]+)" in "([^"]+)" mode for "([^"]*)"$/
     */
    public function preview_assignments(string $operation, string $mode, string $groups): void {
        $this->find('css', '#assignment-operation')->selectOption($operation);
        if ($mode !== 'Individual') {
            $this->find('css', '#assignment-mode')->selectOption($mode);
        }
        foreach ($groups === '' ? [] : explode(',', $groups) as $group) {
            $this->execute('behat_forms::i_set_the_field_to', [trim($group), '1']);
        }
        $this->find_button('Preview changes')->press();
    }

    /**
     * Меняет одну предпосылку после выдачи формы и сохраняет браузерную сессию.
     *
     * @param string $name Тестовый урок.
     * @param string $change Независимое изменение, проверяемое в примере.
     * @param string $course Краткое имя курса.
     * @param TableNode $table Дерево при повторной публикации.
     * @Given /^the previewed SmoothLingua lesson "([^"]+)" has "(No groups|new branches)" in "([^"]+)":$/
     */
    public function change_previewed_lesson(string $name, string $change, string $course, TableNode $table): void {
        if ($change === 'No groups') {
            $this->lesson_group_mode($name, $change);
            return;
        }
        behat_context_helper::get('behat_mod_smoothlingua')->publish_assignment_lesson($name, $course, $table);
    }

    /**
     * Запоминает реально выданную форму вместе с выбранной кнопкой и защищёнными данными.
     *
     * @param string $button Подпись кнопки.
     * @param string|null $row Строка, когда одноимённые формы показаны вместе.
     * @Given /^I remember the SmoothLingua form for button "([^"]+)"(?: in the row for "([^"]+)")?$/
     */
    public function remember_form(string $button, ?string $row = null): void {
        $driver = $this->getSession()->getDriver();
        if (!$driver instanceof BrowserKitDriver) {
            throw new RuntimeException('This scenario reuses a native form in the non-JavaScript browser.');
        }
        $container = $row === null || $row === '' ? null : $this->peer_group_row($row, $button);
        $control = $this->find('button', $button, false, $container ?: false);
        $this->savedform = $driver->getClient()->getCrawler()->filterXPath($control->getXpath())->form();
    }

    /**
     * Повторяет сохранённую форму в исходном сеансе Moodle, с исходным sesskey.
     *
     * @When /^I resend the remembered SmoothLingua form$/
     */
    public function resend_form(): void {
        $driver = $this->getSession()->getDriver();
        if (!$driver instanceof BrowserKitDriver || $this->savedform === null) {
            throw new RuntimeException('A native SmoothLingua form has not been remembered.');
        }
        $driver->getClient()->submit($this->savedform);
    }

    /**
     * Запоминает ID по видимой ссылке цели до фильтрации результата.
     *
     * @param string $title Название выбранной цели.
     * @Given /^I remember the SmoothLingua bulk target "([^"]+)"$/
     */
    public function remember_target(string $title): void {
        $literal = (new \Behat\Mink\Selector\Xpath\Escaper())->escapeLiteral($title);
        $row = $this->find(
            'xpath',
            "//table[@id='smoothlingua-assignment-targets']//tr[@data-nodeid][.//a[normalize-space(.)=$literal]]",
        );
        $this->savedtarget = $row->getAttribute('data-nodeid');
    }

    /**
     * Проверяет исход той же цели, даже если она исчезла из списка после сохранения.
     *
     * @param string $result Отображаемый итог применения команды.
     * @Then /^the remembered SmoothLingua bulk target should show result "([^"]+)"$/
     */
    public function remembered_target_result(string $result): void {
        if ($this->savedtarget === null || !ctype_digit($this->savedtarget)) {
            throw new RuntimeException('Expected a visible SmoothLingua target ID from the assignment list.');
        }
        $resultcell = $this->find(
            'css',
            "#smoothlingua-assignment-results tr[data-nodeid='$this->savedtarget'] td:last-child",
        );
        if ($resultcell->getText() !== $result) {
            throw new RuntimeException("Unexpected result for target $this->savedtarget: " . $resultcell->getText());
        }
    }

    /**
     * Повторяет подтверждение преподавателя и сверяет тот же проход и роль в отдельном сеансе учащегося.
     *
     * @param string $source Исходный ID речевой цели.
     * @param string $lesson Имя элемента курса.
     * @param string $learner Логин учащегося.
     * @When /^I resend the remembered SmoothLingua form and keep the role and pass of "([a-z0-9-]+)" in "([^"]+)" for "([^"]+)"$/
     */
    public function resend_with_same_role(string $source, string $lesson, string $learner): void {
        $before = $this->role_as_learner($source, $lesson, $learner);
        $this->resend_form();
        if ($before !== $this->role_as_learner($source, $lesson, $learner)) {
            throw new RuntimeException("Resubmission changed the assignment, role or pass in $source.");
        }
    }

    /**
     * Открывает точный состав в блоке, сохраняя привязку к авторскому заголовку.
     *
     * @param string $group Название состава Moodle.
     * @param string $title Авторский заголовок блока вариантов.
     * @When /^I choose the SmoothLingua composition "([^"]+)" in the block "([^"]+)"$/
     */
    public function choose_block_composition(string $group, string $title): void {
        $block = $this->assignment_block($title);
        $name = (new \Behat\Mink\Selector\Xpath\Escaper())->escapeLiteral($group);
        $link = $this->find('xpath', "./*[@data-sl-assignment-row]//a[@data-sl-assignment-link][normalize-space(.)=$name]",
            false, $block);
        $this->ensure_node_is_visible($link);
        $link->click();
    }

    /**
     * Запоминает назначение, номер роли и прохода в видимой строке учащегося.
     *
     * @param string $title Текущий заголовок блока.
     * @Given /^I remember the learner role and pass in SmoothLingua block "([^"]+)"$/
     */
    public function remember_role(string $title): void {
        $this->savedrole = $this->block_role($title);
    }

    /**
     * Сопоставляет повторно показанные факты с сохранённой строкой учащегося.
     *
     * @param string $title Текущий заголовок блока.
     * @Then /^SmoothLingua block "([^"]+)" should show the remembered learner role and pass$/
     */
    public function same_role(string $title): void {
        if ($this->savedrole === null || $this->savedrole !== $this->block_role($title)) {
            throw new RuntimeException("The assignment, role or pass changed in $title.");
        }
    }

    /**
     * Находит строку назначения по текущему авторскому заголовку блока.
     *
     * @param string $title Текущий заголовок блока.
     * @return array{assignment:string, role:string, pass:string} Наблюдаемые факты строки.
     */
    private function block_role(string $title): array {
        $rows = $this->assignment_block($title)->findAll('xpath', './*[@data-sl-assignment-row]');
        if (count($rows) !== 1) {
            throw new RuntimeException("Expected one assignment row in $title.");
        }
        return $this->row_role($rows[0]);
    }

    /**
     * Находит блок по отдельному литеральному тексту заголовка, сохраняя связь с его собственным ID.
     *
     * @param string $title Авторский заголовок блока вариантов.
     * @return NodeElement Область нативных ссылок и ветви этого блока.
     */
    private function assignment_block(string $title): NodeElement {
        $literal = (new \Behat\Mink\Selector\Xpath\Escaper())->escapeLiteral($title);
        return $this->find(
            'xpath',
            "//*[@data-sl-title][.//*[@data-sl-card-title-text][normalize-space(.)=$literal]]"
                . "[@id=concat(ancestor::*[@data-sl-variant][1]/@id,'-title')]/ancestor::*[@data-sl-variant-content][1]",
        );
    }

    /**
     * Читает строку текущего назначения без вычисления роли по предметному сервису.
     *
     * @param NodeElement $row Строка назначения.
     * @return array{assignment:string, role:string, pass:string} Наблюдаемые факты строки.
     */
    private function row_role(NodeElement $row): array {
        $assignment = $row->getAttribute('data-assignment-id') ?? '';
        $role = $row->find('xpath', './div[1]/span[last() - 1]')?->getText() ?? '';
        $pass = $row->find('xpath', './div[1]/span[last()]')?->getText() ?? '';
        if (preg_match('/^[1-9][0-9]*$/D', $assignment) !== 1 || preg_match('/^Role [1-9][0-9]*$/D', $role) !== 1
                || preg_match('/^Pass [1-9][0-9]* of [1-9][0-9]*$/D', $pass) !== 1) {
            throw new RuntimeException('The assignment row did not show its own role and pass.');
        }
        return ['assignment' => $assignment, 'role' => $role, 'pass' => $pass];
    }

    /**
     * Читает строку ученика, не прекращая Moodle-сеанс, который выдал сохранённую форму.
     *
     * @param string $source Исходный ID цели.
     * @param string $lesson Имя элемента курса.
     * @param string $learner Логин учащегося.
     * @return array{assignment:string, role:string, pass:string} Наблюдаемые факты строки.
     */
    private function role_as_learner(string $source, string $lesson, string $learner): array {
        global $CFG;
        $session = $this->getSession();
        $cookie = 'MoodleSession' . $CFG->sessioncookie;
        $teacher = $session->getCookie($cookie);
        if ($teacher === null || $teacher === '') {
            throw new RuntimeException('An active Moodle session is required to resend the form.');
        }
        $returnurl = $session->getCurrentUrl();
        $lessonurl = new moodle_url('/mod/smoothlingua/view.php', ['id' => $this->course_module($lesson)->id]);
        $session->setCookie($cookie, null);
        try {
            $this->execute('behat_auth::i_log_in_as', [$learner, $lessonurl]);
            $row = $this->find('css', "[data-sl-node-source='$source'] [data-sl-assignment-row]");
            return $this->row_role($row);
        } finally {
            $session->setCookie($cookie, null);
            $session->setCookie($cookie, $teacher);
            $session->visit($returnurl);
        }
    }

    /**
     * Возвращает строку группы с точным названием и формой действий.
     *
     * @param string $group Название группы Moodle.
     * @param string $button Подпись кнопки.
     * @return NodeElement Строка таблицы пары с доступной командой.
     */
    private function peer_group_row(string $group, string $button): NodeElement {
        $label = (new \Behat\Mink\Selector\Xpath\Escaper())->escapeLiteral("$button for $group");
        return $this->find('xpath', "//tr[@data-groupid][.//form//*[@aria-label=$label]]");
    }

    /**
     * Находит штатный элемент курса по уникальному в сценарии имени.
     *
     * @param string $name Имя опубликованного тестового урока.
     * @return stdClass Запись Moodle course_modules.
     */
    private function course_module(string $name): stdClass {
        global $DB;
        $instance = $DB->get_record('smoothlingua', ['name' => $name], 'id,course', MUST_EXIST);
        return get_coursemodule_from_instance('smoothlingua', $instance->id, $instance->course, false, MUST_EXIST);
    }

    /**
     * Настраивает поля CM тем же Moodle API, что и форма редактирования.
     *
     * @param stdClass $cm Штатный элемент курса.
     * @param array $changes Поля формы, заданные предпосылкой.
     */
    private function update_lesson(stdClass $cm, array $changes): void {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/course/modlib.php');
        $course = get_course($cm->course);
        $original = $USER;
        \core\session\manager::set_user(get_admin());
        try {
            [$cm, , , $module] = get_moduleinfo_data($cm, $course);
            foreach ($changes as $name => $value) {
                $module->$name = $value;
            }
            update_moduleinfo($cm, $module, $course);
        } finally {
            \core\session\manager::set_user($original);
        }
    }
}
