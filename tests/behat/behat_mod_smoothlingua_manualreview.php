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


/**
 * Поддерживает браузерные сценарии ручной проверки SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use Behat\Gherkin\Node\PyStringNode;
use Behat\Gherkin\Node\TableNode;
use Behat\Mink\Driver\BrowserKitDriver;
use Behat\Mink\Element\DocumentElement;
use Behat\Mink\Element\NodeElement;
use Behat\Mink\Selector\Xpath\Escaper;
use Behat\Mink\Session;
use core\log\sql_reader;
use mod_smoothlingua\event\review_action_failed;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\local\player\submission;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Хранит ссылки и исходные формы одного сценария проверки.
 */
final class behat_mod_smoothlingua_manualreview extends behat_base {
    /** @var array<string, moodle_url> Адреса, полученные при действительном доступе. */
    private array $addresses = [];

    /** @var array<string, int> Идентификаторы видимых позиций очереди. */
    private array $positions = [];

    /** @var array<string, array{cmid: int, attemptid: int}> Итоги принятой работы автора. */
    private array $accepted = [];

    /** @var array<string, array{cmid: int, userid: int, request: array}> Команды отложенной пересдачи. */
    private array $drafts = [];

    /** @var Form|null Исходная нативная форма подтверждения одной позиции. */
    private ?Form $retained = null;

    /** @var string|null Разрешённый адрес для выхода с экрана ожидаемого отказа. */
    private ?string $retainedurl = null;

    /** @var array{reviewer: string, comment: string, othercomment: string}|null Итог двух учительских запросов. */
    private ?array $teacherrace = null;

    /**
     * @When /^I open SmoothLingua review settings for "([^"]+)"$/
     * @param string $course Краткое имя курса Moodle.
     */
    public function open_review_settings(string $course): void {
        $this->visit($this->url('reviewsettings.php', ['id' => $this->course_id($course)]));
    }

    /**
     * @When /^I save SmoothLingua review settings with peer "([01])" and teacher "([01])"$/
     * @param string $peer Значение независимого переключателя студентов.
     * @param string $teacher Значение независимого переключателя преподавателей.
     */
    public function save_review_settings(string $peer, string $teacher): void {
        $this->execute('behat_forms::i_set_the_field_to', ['Enable peer review', $peer]);
        $this->execute('behat_forms::i_set_the_field_to', ['Enable teacher review', $teacher]);
        $this->find_button('Save changes')->press();
        $this->execute('behat_general::assert_page_contains_text', ['Review settings saved.']);
        $this->getSession()->reload();
        $this->execute('behat_forms::the_field_matches_value', ['Enable peer review', $peer]);
        $this->execute('behat_forms::the_field_matches_value', ['Enable teacher review', $teacher]);
    }

    /**
     * @When /^I save and reopen each SmoothLingua review setting:$/
     * @param TableNode $settings Последовательность независимых значений.
     */
    public function check_settings_combinations(TableNode $settings): void {
        foreach ($settings->getHash() as $row) {
            $this->save_review_settings($row['peer'], $row['teacher']);
        }
    }

    /**
     * @When /^I open the SmoothLingua (peer|teacher) queue for "([^"]+)"$/
     * @param string $stage Стадия запрашиваемой очереди.
     * @param string $course Краткое имя курса Moodle.
     */
    public function open_review_queue(string $stage, string $course): void {
        $this->visit($this->url('reviewqueue.php', ['id' => $this->course_id($course), 'stage' => $stage]));
    }

    /**
     * @When /^I open the SmoothLingua review overview filtered to "([^"]+)" and "([^"]+)"$/
     * @param string $course Краткое имя курса Moodle.
     * @param string $state Состояние фильтра обзора.
     */
    public function open_review_overview(string $course, string $state): void {
        $this->visit($this->url('reviewoverview.php', ['courseid' => $this->course_id($course), 'state' => $state]));
    }

    /**
     * @Then /^the SmoothLingua course navigation should (include|omit) "([^"]+)"$/
     * @param string $visibility Ожидаемое наличие ссылок.
     * @param string $routes Имена маршрутов через запятую, стадия указана для очереди.
     */
    public function course_navigation(string $visibility, string $routes): void {
        $menu = $this->find('css', '.secondary-navigation');
        foreach (explode(',', $routes) as $route) {
            [$path, $query] = array_pad(explode('?', $route, 2), 2, '');
            parse_str($query, $filters);
            $links = $menu->findAll('css', 'a[href*="/mod/smoothlingua/' . $path . '"]');
            $matching = array_filter($links, static function (NodeElement $link) use ($filters): bool {
                $url = new moodle_url($link->getAttribute('href'));
                foreach ($filters as $name => $value) {
                    if ((string) $url->get_param($name) !== $value) {
                        return false;
                    }
                }
                return true;
            });
            $this->check(($matching !== []) === ($visibility === 'include'), "Course navigation should $visibility $route.");
        }
    }

    /**
     * @Then /^the SmoothLingua review overview should deny access$/
     */
    public function deny_review_overview(): void {
        $this->assert_route_denied($this->url('reviewoverview.php'));
    }

    /**
     * @Then /^the SmoothLingua (review settings|teacher queue) for "([^"]+)" should deny access$/
     * @param string $route Вид защищённой страницы.
     * @param string $course Краткое имя курса Moodle.
     */
    public function deny_review_course_page(string $route, string $course): void {
        $params = ['id' => $this->course_id($course)];
        $url = $route === 'review settings'
            ? $this->url('reviewsettings.php', $params)
            : $this->url('reviewqueue.php', $params + ['stage' => 'teacher']);
        $this->assert_route_denied($url);
    }

    /**
     * @Given /^SmoothLingua reviewers with role "([^"]+)" cannot access all groups in "([^"]+)"$/
     * @param string $role Краткое имя роли Moodle.
     * @param string $course Краткое имя курса Moodle.
     */
    public function prevent_access_all_groups(string $role, string $course): void {
        global $DB;
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => $role], MUST_EXIST);
        $context = context_course::instance($this->course_id($course));
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $context->id, true);
    }

    /**
     * @Given /^"([^"]+)" submits SmoothLingua task "([^"]+)" in "([^"]+)" as "([^"]+)":$/
     * @param string $actor Учащийся, выполнивший итоговое действие.
     * @param string $task Идентификатор корневого упражнения.
     * @param string $lesson Имя урока Moodle.
     * @param string $name Имя принятой сдачи в сценарии.
     * @param TableNode $fields Ответы по исходным идентификаторам.
     */
    public function submit_work(string $actor, string $task, string $lesson, string $name, TableNode $fields): void {
        $this->prepare_work($actor, $task, $lesson, $name, $this->input($fields), false);
    }

    /**
     * @Given /^"([^"]+)" submits SmoothLingua task "([^"]+)" in "([^"]+)" without input as "([^"]+)"$/
     * @param string $actor Учащийся, выполнивший итоговое действие.
     * @param string $task Идентификатор корневого упражнения.
     * @param string $lesson Имя урока Moodle.
     * @param string $name Имя принятой сдачи в сценарии.
     */
    public function submit_action(string $actor, string $task, string $lesson, string $name): void {
        $this->prepare_work($actor, $task, $lesson, $name, [], false);
    }

    /**
     * @When /^"([^"]+)" starts a SmoothLingua redo of task "([^"]+)" in "([^"]+)" as "([^"]+)":$/
     * @param string $actor Учащийся, начавший пересдачу.
     * @param string $task Идентификатор корневого упражнения.
     * @param string $lesson Имя урока Moodle.
     * @param string $name Имя черновика в сценарии.
     * @param TableNode $fields Значения полей черновика до итоговой отправки.
     */
    public function start_redo(string $actor, string $task, string $lesson, string $name, TableNode $fields): void {
        $this->prepare_work($actor, $task, $lesson, $name, $this->input($fields), true);
    }

    /**
     * @When /^"([^"]+)" submits the retained SmoothLingua draft "([^"]+)"$/
     * @param string $actor Учащийся, завершивший пересдачу.
     * @param string $name Имя ранее начатой работы.
     */
    public function submit_draft(string $actor, string $name): void {
        $work = $this->drafts[$name];
        $this->check($work['userid'] === (int) $this->user($actor)->id, 'The retained draft belongs to another learner.');
        $this->run_as($actor, function (int $userid) use ($name, $work): void {
            [, $cm] = get_course_and_cm_from_cmid($work['cmid'], 'smoothlingua');
            $view = snapshot::read($cm, $cm->context, $userid, true);
            $this->save_acceptance($name, (int) $cm->id, submission::execute($view, $work['request']));
        });
        unset($this->drafts[$name]);
    }

    /**
     * @When /^I open the accepted SmoothLingua history for "([^"]+)"$/
     * @param string $name Имя принятой попытки в сценарии.
     */
    public function open_accepted_history(string $name): void {
        $source = $this->accepted[$name];
        $this->visit($this->url('workhistory.php', ['id' => $source['cmid'], 'attemptid' => $source['attemptid']]));
    }

    /**
     * @Then /^the SmoothLingua queued reviews are "([^"]*)"$/
     * @param string $expected Заголовки видимых работ по порядку через запятую.
     */
    public function queued_reviews(string $expected): void {
        $links = $this->find('css', '#region-main')->findAll('css', 'a[id^="smoothlingua-review-position-"]');
        $labels = array_map(static fn(NodeElement $link): string => $link->getAttribute('aria-label') ?? $link->getText(), $links);
        $wanted = $expected === '' ? [] : array_map(static fn(string $label): string => "Open review for $label", explode(',', $expected));
        $this->check($labels === $wanted, 'Expected review queue: ' . implode(', ', $wanted) . '. Found: ' . implode(', ', $labels));
        if ($wanted === []) {
            $this->execute('behat_general::assert_page_contains_text', ['No work is available for review.']);
        }
    }

    /**
     * @When /^I remember the SmoothLingua queue link for "([^"]+)" as "([^"]+)"$/
     * @param string $work Видимый заголовок работы.
     * @param string $name Имя ссылки для сравнения.
     */
    public function remember_queue_link(string $work, string $name): void {
        $link = $this->find_link("Open review for $work");
        $this->addresses[$name] = new moodle_url($link->getAttribute('href'));
        [, , $stage] = $this->review_identity($this->addresses[$name]);
        $queue = new moodle_url($this->getSession()->getCurrentUrl());
        $this->check($queue->get_param('stage') === $stage, 'Review link does not match the stage of its queue.');
        $id = $link->getAttribute('id') ?? '';
        $this->check(preg_match('/^smoothlingua-review-position-([1-9]\d*)$/D', $id, $match) === 1, 'Queue link lacks a position ID.');
        $this->positions[$name] = (int) $match[1];
    }

    /**
     * @Then /^SmoothLingua links "([^"]+)" and "([^"]+)" identify (the same|different) work and (same position|different positions)$/
     * @param string $left Имя первой ссылки.
     * @param string $right Имя второй ссылки.
     * @param string $work Ожидаемое совпадение работы.
     * @param string $position Ожидаемое совпадение позиции.
     */
    public function compare_queue_links(string $left, string $right, string $work, string $position): void {
        [$leftcmid, $leftid] = $this->review_identity($this->addresses[$left]);
        [$rightcmid, $rightid] = $this->review_identity($this->addresses[$right]);
        $samework = $leftcmid === $rightcmid && $leftid === $rightid;
        $sameposition = $this->positions[$left] === $this->positions[$right];
        $this->check($samework === ($work === 'the same'), 'Unexpected review identity across queue links.');
        $this->check($sameposition === ($position === 'same position'), 'Unexpected reviewer position identity.');
    }

    /**
     * @When /^I remember the SmoothLingua link "([^"]+)" as "([^"]+)"$/
     * @param string $label Подпись ссылки.
     * @param string $name Имя ссылки в сценарии.
     */
    public function remember_link(string $label, string $name): void {
        $this->addresses[$name] = new moodle_url($this->find_link($label)->getAttribute('href'));
    }

    /**
     * @When /^I remember the current SmoothLingua review address as "([^"]+)"$/
     * @param string $name Имя ссылки в сценарии.
     */
    public function remember_current_address(string $name): void {
        $this->addresses[$name] = new moodle_url($this->getSession()->getCurrentUrl());
    }

    /**
     * @When /^I visit the remembered SmoothLingua review address "([^"]+)"$/
     * @param string $name Имя ссылки в сценарии.
     */
    public function visit_remembered(string $name): void {
        $this->visit($this->addresses[$name]);
    }

    /**
     * @Then /^the current SmoothLingua review address matches "([^"]+)"$/
     * @param string $name Имя сохранённой ссылки.
     */
    public function compare_current_address(string $name): void {
        $actual = new moodle_url($this->getSession()->getCurrentUrl());
        $expected = $this->addresses[$name];
        $this->check(
            $expected->get_path() === '/mod/smoothlingua/workhistory.php'
                && (int) $expected->get_param('id') > 0
                && (int) $expected->get_param('attemptid') > 0
                && $expected->get_encoded_anchor() === '#review-result'
                && $actual->compare($expected, URL_MATCH_EXACT),
            'Review details did not open the linked exact attempt.',
        );
    }

    /**
     * @When /^I open the SmoothLingua saved submission if linked$/
     */
    public function open_saved_submission(): void {
        $links = $this->member_links();
        $this->check(count($links) <= 1, 'A single submission should have at most one saved work link.');
        if ($links !== []) {
            $links[0]->click();
        }
    }

    /**
     * @When /^I remember the SmoothLingua reviewer history for "([^"]+)" as "([^"]+)"$/
     * @param string $work Имя принятой попытки.
     * @param string $name Имя ссылки в сценарии.
     */
    public function remember_reviewer_history(string $work, string $name): void {
        $current = new moodle_url($this->getSession()->getCurrentUrl());
        [$cmid, $reviewid, $stage] = $this->review_identity($current);
        $attempt = $this->accepted[$work];
        $this->check($attempt['cmid'] === $cmid, 'Saved attempt belongs to another module.');
        $links = $this->member_links();
        $this->check(count($links) <= 1, 'Expected at most one member history for an individual submission.');
        $url = $this->url('workhistory.php', [
            'id' => $cmid,
            'attemptid' => $attempt['attemptid'],
            'reviewid' => $reviewid,
            'stage' => $stage,
        ]);
        if ($links !== []) {
            $link = new moodle_url($links[0]->getAttribute('href'));
            $this->check($link->compare($url, URL_MATCH_EXACT), 'Saved work link lost its exact reviewer context.');
        }
        $this->addresses[$name] = $url;
    }

    /**
     * @Then /^the SmoothLingua review address "([^"]+)" should deny access without exposing "([^"]+)"$/
     * @param string $name Имя проверяемой ссылки.
     * @param string $private Запрещённые фрагменты ответа.
     */
    public function deny_review_address(string $name, string $private): void {
        $this->assert_route_denied($this->addresses[$name], $private);
    }

    /**
     * @Then /^the Moodle log records "(\d+)" safe SmoothLingua peer read denials for "([^"]+)" in "([^"]+)"$/
     * @param string $count Точное число записей после выполненных браузерных запросов.
     * @param string $actor Пользователь Moodle, получивший отказ.
     * @param string $lesson Имя урока с подтверждённым контекстом.
     */
    public function assert_denied_reads_audited(string $count, string $actor, string $lesson): void {
        $store = get_log_manager(true)->get_readers(sql_reader::class)['logstore_standard'] ?? null;
        $this->check($store instanceof sql_reader, 'Moodle must enable the standard log for denied review requests.');
        $params = ['eventname' => '\\' . review_action_failed::class];
        $where = 'eventname = :eventname';
        $this->check($store->get_events_select_count($where, $params) === (int) $count,
            "Expected exactly $count failed review log entries after the browser requests.");

        [, $cm] = get_course_and_cm_from_cmid($this->module_id($lesson), 'smoothlingua');
        $userid = (int) $this->user($actor)->id;
        $events = $store->get_events_select($where, $params, 'id ASC', 0, 0);
        $this->check(count($events) === (int) $count, 'Moodle could not restore the recorded failed review events.');
        foreach ($events as $event) {
            $data = $event->get_data();
            $this->check((int) $data['userid'] === $userid && (int) $data['courseid'] === (int) $cm->course
                && (int) $data['contextid'] === (int) $cm->context->id && (int) $data['contextlevel'] === CONTEXT_MODULE
                && (int) $data['contextinstanceid'] === (int) $cm->id && ($event->get_logextra()['origin'] ?? null) === 'web',
                'The failed read was not attributed to the verified browser actor and module.');
            $other = $data['other'];
            $this->check(is_array($other), 'The denied read audit entry has no structured event data.');
            ksort($other);
            $this->check($other === ['kind' => 'peer', 'operation' => 'read', 'reason' => 'denied']
                && $data['objectid'] === null && $data['objecttable'] === null && $data['relateduserid'] === null,
                'The denied read audit entry contains unexpected or protected information.');
        }
    }

    /**
     * @Then /^the SmoothLingua teacher variant of review address "([^"]+)" should deny access without exposing "([^"]+)"$/
     * @param string $name Имя ссылки того же сохранённого результата.
     * @param string $private Запрещённые фрагменты ответа.
     */
    public function deny_teacher_address(string $name, string $private): void {
        $url = new moodle_url($this->addresses[$name], ['stage' => 'teacher']);
        $this->assert_route_denied($url, $private);
    }

    /**
     * @When /^I retain the current SmoothLingua confirmation form$/
     */
    public function retain_review_form(): void {
        $this->retained = $this->browser_form('Confirm review');
        $this->retainedurl = $this->getSession()->getCurrentUrl();
    }

    /**
     * @When /^I submit the retained SmoothLingua confirmation with "([^"]+)"$/
     * @param string $text Новый текст в выданной ранее форме.
     */
    public function post_retained_review_form(string $text): void {
        $this->check($this->retained !== null, 'A review form must be retained before resubmitting it.');
        $this->fill_confirmation($this->retained, $text);
        $this->html_driver()->getClient()->submit($this->retained);
    }

    /**
     * @When /^the teachers concurrently confirm SmoothLingua work "([^"]+)" in "([^"]+)":$/
     * @param string $work Заголовок одной работы с общей позицией.
     * @param string $course Краткое имя курса Moodle.
     * @param TableNode $teachers Два разных пользователя и их комментарии.
     */
    public function race_teacher_confirmations(string $work, string $course, TableNode $teachers): void {
        $teachers = $teachers->getHash();
        $this->check(count($teachers) === 2 && $teachers[0]['username'] !== $teachers[1]['username']
            && $teachers[0]['comment'] !== $teachers[1]['comment'], 'A reviewer race needs two distinct teachers and comments.');
        $original = $this->getMink()->getDefaultSessionName();
        $other = $this->start_http_review_session();
        try {
            $contenders = [$this->open_teacher_contender($work, $course, $teachers[0])];
            $this->getMink()->setDefaultSessionName('smoothlingua-review-race');
            $this->execute('behat_auth::i_log_in_as', [$teachers[1]['username']]);
            $contenders[] = $this->open_teacher_contender($work, $course, $teachers[1]);
            $this->assert_contend_for_one_position($contenders);
            $winner = $this->verify_racing_outcomes($contenders, $this->send_competing_posts($contenders));
            $this->teacherrace = $this->verify_one_saved_teacher($contenders, $winner);
        } finally {
            $this->getMink()->setDefaultSessionName($original);
            $other->stop();
        }
    }

    /**
     * @Then /^the author sees only the winning SmoothLingua confirmation$/
     */
    public function assert_teacher_race_receipt(): void {
        $this->check($this->teacherrace !== null, 'The concurrent teacher confirmation did not produce a winner.');
        $receipts = $this->receipt_rows();
        $this->check(count($receipts) === 1, 'The author must see exactly one teacher confirmation.');
        $this->find_receipt($receipts, $this->teacherrace['reviewer'], 'Teacher reviewer', $this->teacherrace['comment']);
        $this->check(!str_contains($this->getSession()->getPage()->getContent(), $this->teacherrace['othercomment']),
            'The competing teacher changed the saved author result.');
    }

    /**
     * @When /^I submit the retained SmoothLingua confirmation with "([^"]+)" and access is denied without exposing "([^"]+)"$/
     * @param string $comment Исходный текст из формы отозванной позиции.
     * @param string $private Запрещённые фрагменты ответа.
     */
    public function submit_denied_form(string $comment, string $private): void {
        $this->check($this->retainedurl !== null, 'No original review address has been retained.');
        try {
            $this->post_retained_review_form($comment);
            $this->check_denial($private);
        } finally {
            $review = new moodle_url($this->retainedurl);
            [, $cm] = get_course_and_cm_from_cmid((int) $review->get_param('cmid'), 'smoothlingua');
            $this->visit($this->url('reviewqueue.php', ['id' => $cm->course, 'stage' => $review->get_param('stage')]));
        }
    }

    /**
     * @When /^I open SmoothLingua information for "([^"]+)"$/
     * @param string $source Исходный идентификатор работы.
     */
    public function open_player_information(string $source): void {
        $owner = $this->find('css', '[data-sl-node-source="' . $source . '"]');
        $this->find('xpath', './/*[@aria-label="Show information" or @title="Show information" or normalize-space(.)="Show information"]'
            . '[self::button or self::a or self::summary]', false, $owner)->click();
    }

    /**
     * @Then /^the SmoothLingua page shows a score of "(\d+)" percent$/
     * @param string $percent Целая часть ожидаемого процента.
     */
    public function page_score(string $percent): void {
        $this->check(
            preg_match('/(?<!\d)' . $percent . '(?:[.,]0+)?\s*%/', $this->find('css', '#region-main')->getText()) === 1,
            "The accepted score $percent% was absent.",
        );
    }

    /**
     * @Then /^SmoothLingua review stage "([^"]+)" shows "([^"]+)"$/
     * @param string $label Подпись одной стадии.
     * @param string $status Видимый результат той же стадии.
     */
    public function assert_stage(string $label, string $status): void {
        $quoted = (new Escaper())->escapeLiteral($label);
        $quotedstatus = (new Escaper())->escapeLiteral($status);
        $main = $this->find('css', '#region-main');
        $xpath = ".//section[contains(concat(' ',normalize-space(@class),' '),' smoothlingua-review-result ')]"
            . "/h4[normalize-space(.)=$quoted]/following-sibling::*[1][self::p and normalize-space(.)=$quotedstatus]";
        $this->spin(function () use ($main, $xpath): bool {
            foreach ($main->findAll('xpath', $xpath) as $stage) {
                if (!$this->running_javascript() || $stage->isVisible()) {
                    return true;
                }
            }
            return false;
        }, exception: new RuntimeException("Review stage $label did not show $status."));
    }

    /**
     * @When /^I enter the exact SmoothLingua review comment:$/
     * @param PyStringNode $text Исходный многострочный текст.
     */
    public function enter_comment(PyStringNode $text): void {
        $this->execute('behat_forms::i_set_the_field_to_multiline', ['Comment (optional)', $text]);
    }

    /**
     * @Then /^the SmoothLingua review receipts are:$/
     * @param TableNode $rows Имена, роли и тексты показанных подтверждений.
     */
    public function assert_receipts(TableNode $rows): void {
        $receipts = $this->receipt_rows();
        $this->check(count($receipts) === count($rows->getHash()), 'The page contained a different number of review receipts.');
        foreach ($rows->getHash() as $expected) {
            $this->find_receipt($receipts, $expected['reviewer'], $expected['role'], $expected['comment']);
        }
    }

    /**
     * @Then /^the SmoothLingua review receipt from "([^"]+)" as "([^"]+)" has exact plain text:$/
     * @param string $name Видимое имя проверяющего.
     * @param string $role Видимая историческая роль.
     * @param PyStringNode $comment Сохранённый текст с исходными переводами строк.
     */
    public function receipt_plain_text(string $name, string $role, PyStringNode $comment): void {
        $text = $comment->getRaw();
        $receipt = $this->find_receipt($this->receipt_rows(), $name, $role, $text);
        $html = $receipt->getOuterHtml();
        $this->check(preg_match('/<(?:b|strong)\b[^>]*>\s*line\s*<\/(?:b|strong)>/i', $html) === 0,
            'The reviewer comment interpreted user text as bold markup.');
    }

    /**
     * @When /^I filter the SmoothLingua review queue by "([^"]+)"$/
     * @param string $lesson Имя фильтруемого урока.
     */
    public function filter_review_queue(string $lesson): void {
        $this->update_queue_filter($this->module_id($lesson));
    }

    /**
     * @When /^I clear the SmoothLingua review queue filter$/
     */
    public function clear_review_filter(): void {
        $this->update_queue_filter(null);
    }

    /**
     * @When /^I tab to SmoothLingua control "([^"]+)"$/
     * @param string $label Доступное имя ссылки, поля или кнопки.
     */
    public function tab_to_review_control(string $label): void {
        $element = $this->locate_control($label);
        $xpath = json_encode($element->getXpath(), JSON_THROW_ON_ERROR);
        $script = "return document.activeElement === document.evaluate($xpath, document, null, XPathResult.FIRST_ORDERED_NODE_TYPE, null)"
            . ".singleNodeValue;";
        for ($index = 0; $index < 60; $index++) {
            if ($this->getSession()->evaluateScript($script)) {
                return;
            }
            $this->execute('behat_general::i_manually_press_tab', ['']);
        }
        throw new RuntimeException("Keyboard focus could not reach $label.");
    }

    /**
     * @Then /^the SmoothLingua review queue announces "([^"]+)"$/
     * @param string $notice Результат последней команды.
     */
    public function review_notice(string $notice): void {
        $quoted = (new Escaper())->escapeLiteral($notice);
        $this->find('xpath', "//*[@role='status' or @role='alert' or @aria-live='polite' or @aria-live='assertive']"
            . "[contains(normalize-space(.),$quoted)]");
    }

    /**
     * @Then /^the SmoothLingua reviewer histories have these saved boundaries:$/
     * @param TableNode $boundaries Ожидаемые проходы и границы сохранённых сообщений.
     */
    public function check_member_boundaries(TableNode $boundaries): void {
        $original = new moodle_url($this->getSession()->getCurrentUrl());
        $links = $this->member_links();
        $expected = $boundaries->getHash();
        $this->check(count($links) === count($expected), 'The cycle must link each saved personal attempt on both passes.');
        $attempts = array_map(static fn(NodeElement $link): array => [
            'url' => new moodle_url($link->getAttribute('href')), 'label' => $link->getText(),
        ], $links);
        $this->assert_attempt_links($original, array_column($attempts, 'url'));
        try {
            $this->check_cycle_transcripts($attempts, $expected);
        } finally {
            $this->visit($original);
        }
    }

    /**
     * @Then /^accepted SmoothLingua work "([^"]+)" has review flags "([01]),([01])"$/
     * @param string $work Имя фактически принятой попытки.
     * @param string $peer Отметка взаимопроверки.
     * @param string $teacher Отметка проверки преподавателем.
     */
    public function assert_accepted_review_flags(string $work, string $peer, string $teacher): void {
        global $DB;
        $attempt = $DB->get_record('smoothlingua_attempt', ['id' => $this->accepted[$work]['attemptid']],
            'id,ispeerreviewed,isteacherreviewed', MUST_EXIST);
        $this->check((int) $attempt->ispeerreviewed === (int) $peer && (int) $attempt->isteacherreviewed === (int) $teacher,
            "Expected review flags $peer,$teacher for $work.");
    }

    /**
     * @Then /^Moodle has SmoothLingua review notifications only for:$/
     * @param TableNode $recipients Полный перечень пар получателя и стадии с ожидаемым количеством.
     */
    public function assert_review_notification_recipients(TableNode $recipients): void {
        global $DB;
        [$matches, $params] = $DB->get_in_or_equal(['peerreviewcompleted', 'teacherreviewcompleted']);
        $rows = $DB->get_records_select('notifications', "component = ? AND eventtype $matches",
            ['mod_smoothlingua', ...$params], 'id', 'id,useridto,eventtype');
        $actual = [];
        foreach ($rows as $row) {
            $key = $row->useridto . ':' . $row->eventtype;
            $actual[$key] = ($actual[$key] ?? 0) + 1;
        }
        $expected = [];
        foreach ($recipients->getHash() as $row) {
            $key = $this->user($row['user'])->id . ':' . $row['provider'];
            if ((int) $row['count'] > 0) {
                $expected[$key] = (int) $row['count'];
            }
        }
        ksort($actual);
        ksort($expected);
        $this->check($actual === $expected,
            'Unexpected Moodle notification recipients or counts: ' . json_encode($actual, JSON_THROW_ON_ERROR));
    }

    /**
     * @When /^I confirm the remaining SmoothLingua peer position for "([^"]+)" in "([^"]+)" as "(q|none)"$/
     * @param string $work Заголовок работы в очереди.
     * @param string $course Краткое имя курса.
     * @param string $actor Последний проверяющий или сценарий с единственной позицией.
     */
    public function confirm_second_peer_position(string $work, string $course, string $actor): void {
        if ($actor === 'none') {
            return;
        }
        $this->execute('behat_auth::i_log_out');
        $this->execute('behat_auth::i_log_in_as', [$actor]);
        $this->open_review_queue('peer', $course);
        $this->queued_reviews($work);
        $this->find_link("Open review for $work")->click();
        $this->find_button('Confirm review')->press();
        $this->execute('behat_general::assert_page_contains_text', ['Review confirmed.']);
    }

    /**
     * @When /^I save the author result for SmoothLingua review "([^"]+)" as "([^"]+)"$/
     * @param string $review Исходная ссылка отдельной позиции из очереди.
     * @param string $name Имя ожидаемой авторской ссылки.
     */
    public function save_review_author_result(string $review, string $name): void {
        [$cmid, $workid] = $this->review_identity($this->addresses[$review]);
        $this->addresses[$name] = $this->url('review.php', ['cmid' => $cmid, 'reviewid' => $workid]);
    }

    /**
     * @When /^I follow the SmoothLingua popup notification "([^"]+)" for result "([^"]+)"$/
     * @param string $subject Полная локализованная тема уведомления.
     * @param string $name Имя ожидаемой авторской ссылки.
     */
    public function follow_review_popup_notice(string $subject, string $name): void {
        $popover = $this->find('css', '#nav-notification-popover-container');
        $recipient = (int) $popover->getAttribute('data-userid');
        $this->check($recipient > 0, 'The notification popover did not identify its recipient.');
        $xpath = './/*[@data-region="notification-content-item-container"]/a[@data-action="content-item-link"'
            . ' and contains(@aria-label, ' . (new Escaper())->escapeLiteral($subject) . ')]';
        $expected = $this->addresses[$name]->out(false);
        $notification = $this->spin(function () use ($popover, $xpath, $recipient, $subject, $expected): NodeElement|false {
            foreach ($popover->findAll('xpath', $xpath) as $link) {
                if ($this->matches_review_popup_notice($link, $recipient, $subject, $expected)) {
                    return $link;
                }
            }
            return false;
        }, exception: new RuntimeException("The notification popover did not link $subject to the exact work."));
        $notification->click();
        $this->spin(
            fn(): bool => $this->getSession()->getCurrentUrl() === $expected,
            exception: new RuntimeException('The notification did not open the exact author result.'),
        );
    }

    /**
     * Сопоставляет ссылку штатного popup с записью получателя и точной работой.
     *
     * @param NodeElement $link Ссылка из строки уведомления Moodle.
     * @param int $recipient Идентификатор пользователя текущего popup.
     * @param string $subject Полная локализованная тема уведомления.
     * @param string $expected Канонический URL авторского результата.
     */
    private function matches_review_popup_notice(NodeElement $link, int $recipient, string $subject, string $expected): bool {
        global $DB;
        $itemid = $link->getParent()->getAttribute('data-id');
        $id = (int) $itemid;
        if ($id <= 0 || (string) $id !== $itemid) {
            return false;
        }
        $notice = $DB->get_record('notifications', ['id' => $id, 'useridto' => $recipient, 'component' => 'mod_smoothlingua'],
            'id,eventtype,subject,contexturl');
        if ($notice === false || !in_array($notice->eventtype, ['peerreviewcompleted', 'teacherreviewcompleted'], true)
                || $notice->subject !== $subject || $notice->contexturl !== $expected) {
            return false;
        }

        // Штатный popup сначала отмечает запись прочитанной и затем открывает её contexturl.
        $markread = new moodle_url('/message/output/popup/mark_notification_read.php', ['notificationid' => $id]);
        $href = $link->getAttribute('href');
        return $href === $markread->out(false) || $href === $expected;
    }

    /**
     * @Then /^the SmoothLingua email to "([^"]+)" with subject "([^"]+)" links result "([^"]+)" labelled "([^"]+)":$/
     * @param string $username Получатель принятого письма.
     * @param string $subject Полная тема письма.
     * @param string $result Имя ожидаемой авторской ссылки.
     * @param string $label Локализованная подпись ссылки.
     * @param TableNode $fragments Обязательные и запрещённые фрагменты тела письма.
     */
    public function assert_review_mail(
        string $username,
        string $subject,
        string $result,
        string $label,
        TableNode $fragments,
    ): void {
        $catcher = new \core\test\mailpit_email_catcher(TEST_EMAILCATCHER_API_SERVER);
        $email = $this->user($username)->email;
        $matches = new CallbackFilterIterator($catcher->get_messages(showdetails: true),
            static fn(\core\test\message $mail): bool => $mail->get_subject() === $subject && $mail->has_recipient($email));
        $bodies = [];
        foreach ($matches as $mail) {
            $this->check(iterator_count($mail->get_recipients()) === 1
                && iterator_count($mail->get_cc()) === 0 && iterator_count($mail->get_bcc()) === 0,
                'A review email included an unintended recipient.');
            $bodies[] = $mail->get_body_text();
        }
        $this->check(count($bodies) === 1 && is_string($bodies[0]), 'Expected one matching plain-text email.');
        $url = $this->addresses[$result]->out(false);
        $plain = str_replace("\r\n", "\n", $bodies[0]);
        $this->check(str_contains($plain, "$label\n$url") && !str_contains($plain, '&amp;reviewid'),
            'The plain-text email did not contain the exact unescaped author URL and link label.');
        foreach ($fragments->getHash() as $row) {
            $this->check(str_contains($plain, $row['fragment']) === ($row['visible'] === 'yes'),
                'The review email has unexpected content: ' . $row['fragment']);
        }
    }

    /**
     * @When /^I (allow|prohibit) learners to view SmoothLingua lesson "([^"]+)"$/
     * @param string $access Решение о полномочии просмотра.
     * @param string $lesson Элемент курса, для которого меняется право.
     */
    public function change_review_author_access(string $access, string $lesson): void {
        $context = context_module::instance($this->module_id($lesson));
        $student = get_archetype_roles('student');
        $role = reset($student);
        $this->check($role !== false, 'The standard student role is required.');
        if ($access === 'prohibit') {
            assign_capability('mod/smoothlingua:view', CAP_PROHIBIT, $role->id, $context->id, true);
        } else {
            unassign_capability('mod/smoothlingua:view', $role->id, $context->id);
        }
    }

    /**
     * @Then /^SmoothLingua result "([^"]+)" with (module "([^"]+)"|review "([^"]+)") denies access without exposing "([^"]+)"$/
     * @param string $name Разрешённый исходный адрес получателя.
     * @param string $variant Вид изменяемого параметра.
     * @param string $lesson Подставляемый действительный модуль.
     * @param string $review Имя наблюдавшейся чужой позиции.
     * @param string $private Фрагменты закрытых данных.
     */
    public function deny_changed_review_result(
        string $name,
        string $variant,
        string $lesson,
        string $review,
        string $private,
    ): void {
        $url = clone $this->addresses[$name];
        if (str_starts_with($variant, 'module')) {
            $url->param('cmid', $this->module_id($lesson));
        } else {
            [, $workid] = $this->review_identity($this->addresses[$review]);
            $url->param('reviewid', $workid);
        }
        $this->assert_route_denied($url, $private);
    }

    /**
     * @When /^I open the author history from SmoothLingua result "([^"]+)"$/
     * @param string $name Имя точного авторского результата.
     */
    public function open_author_review_attempt(string $name): void {
        global $DB;
        $result = $this->addresses[$name];
        $links = $DB->get_records('smoothlingua_reviewattempt', ['workid' => (int) $result->get_param('reviewid')],
            'id', 'id,attemptid');
        $this->check(count($links) === 1, 'Expected exactly one accepted attempt in the reviewed work.');
        $link = reset($links);
        $this->visit($this->url('workhistory.php', ['id' => (int) $result->get_param('cmid'), 'attemptid' => $link->attemptid]));
    }

    /**
     * @When /^I open the SmoothLingua saved submission$/
     */
    public function open_required_saved_submission(): void {
        $links = $this->member_links();
        $this->check(count($links) === 1, 'The reviewer was not given the exact saved submission link.');
        $links[0]->click();
        $this->check((new moodle_url($this->getSession()->getCurrentUrl()))->get_path() === '/mod/smoothlingua/workhistory.php',
            'The saved submission did not open the protected work history.');
    }

    /**
     * @Given /^SmoothLingua recipient "([^"]+)" uses language "(en|ru)"$/
     * @param string $username Получатель уведомления.
     * @param string $language Код установленного языкового пакета.
     */
    public function set_recipient_language(string $username, string $language): void {
        global $CFG;
        require_once($CFG->dirroot . '/user/lib.php');
        $this->check(isset(get_string_manager()->get_list_of_translations()[$language]),
            "Install the $language language pack in the Behat dataroot.");
        user_update_user((object) ['id' => $this->user($username)->id, 'lang' => $language], false);
    }

    /**
     * @When /^I set the SmoothLingua "(importnotification|peerreviewcompleted|teacherreviewcompleted)" notification switches to popup "([01])" and email "([01])"$/
     * @param string $provider Имя провайдера Moodle.
     * @param string $popup Желаемое состояние веб-уведомлений.
     * @param string $email Желаемое состояние электронной почты.
     */
    public function set_review_notification_switches(string $provider, string $popup, string $email): void {
        $switches = ['popup' => $popup, 'email' => $email];
        foreach ($switches as $channel => $value) {
            $name = "message_provider_mod_smoothlingua_{$provider}_{$channel}";
            $toggle = $this->find('css', '#' . $name);
            if ($toggle->isChecked() !== ($value === '1')) {
                $toggle->click();
                $this->execute('behat_general::wait_until_the_page_is_ready');
            }
            $this->execute('behat_forms::the_field_matches_value', [$name, $value]);
        }
        $this->getSession()->reload();
        foreach ($switches as $channel => $value) {
            $this->execute('behat_forms::the_field_matches_value', ["message_provider_mod_smoothlingua_{$provider}_{$channel}", $value]);
        }
    }

    /**
     * @When /^SmoothLingua authors "([^"]+)" submit pass "(\d+)" of "(\d+)" in speaking chat "([^"]+)"$/
     * @param string $authors Авторы прохода через запятую.
     * @param string $pass Текущий проход.
     * @param string $total Число проходов.
     * @param string $chat Имя сохранённого адреса чата.
     */
    public function submit_review_speaking_pass(string $authors, string $pass, string $total, string $chat): void {
        foreach (explode(',', $authors) as $author) {
            $this->execute('behat_auth::i_log_in_as', [$author]);
            $this->execute('behat_mod_smoothlingua_speaking::visit_url', [$chat]);
            $this->execute('behat_mod_smoothlingua_speaking::cycle_label', ["Pass $pass of $total", 'pass']);
            $this->execute('behat_mod_smoothlingua_speaking::send_text', ["$author proof in pass $pass"]);
            $this->execute('behat_mod_smoothlingua_speaking::press_action', ['Done']);
            $this->execute('behat_mod_smoothlingua_speaking::see_status', ['Speaking work submitted.']);
            $this->execute('behat_auth::i_log_out');
        }
    }

    /**
     * @When /^I complete speaking pass "([23])" of "([^"]+)" as "([^"]+)"$/
     * @param string $total Число проходов.
     * @param string $chat Имя сохранённого чата.
     * @param string $authors Имена авторов через запятую.
     */
    public function complete_final_review_pass(string $total, string $chat, string $authors): void {
        if ($total === '3') {
            $this->execute('behat_mod_smoothlingua_speaking::learners_confirm', [$authors, $chat]);
            $this->submit_review_speaking_pass($authors, '3', '3', $chat);
        }
    }

    /**
     * @Then /^Moodle sent SmoothLingua notifications for "([^"]+)" with "([01]),([01])" per author for result "([^"]+)"(?: plus two to "([^"]+)" for result "([^"]+)")?$/
     * @param string $authors Имена всех адресатов через запятую.
     * @param string $peer Число сообщений о взаимопроверке для каждого адресата.
     * @param string $teacher Число сообщений о проверке преподавателем для каждого адресата.
     * @param string $result Ожидаемый точный адрес авторского результата.
     * @param string|null $repeatuser Единственный автор новой попытки после пересдачи.
     * @param string|null $repeatresult Имя ссылки на версию после пересдачи.
     */
    public function assert_rotation_notifications(
        string $authors,
        string $peer,
        string $teacher,
        string $result,
        ?string $repeatuser = null,
        ?string $repeatresult = null,
    ): void {
        global $DB;
        $expected = [];
        $url = $this->addresses[$result]->out(false);
        foreach (explode(',', $authors) as $author) {
            $id = $this->user($author)->id;
            if ($peer === '1') {
                $expected[] = "$id:peerreviewcompleted:$url";
            }
            if ($teacher === '1') {
                $expected[] = "$id:teacherreviewcompleted:$url";
            }
        }
        if ($repeatuser !== null && $repeatresult !== null) {
            $id = $this->user($repeatuser)->id;
            $repeaturl = $this->addresses[$repeatresult]->out(false);
            $expected[] = "$id:peerreviewcompleted:$repeaturl";
            $expected[] = "$id:teacherreviewcompleted:$repeaturl";
        }
        [$scope, $params] = $DB->get_in_or_equal(['peerreviewcompleted', 'teacherreviewcompleted']);
        $rows = $DB->get_records_select('notifications', "component = ? AND eventtype $scope",
            ['mod_smoothlingua', ...$params], 'id', 'id,useridto,eventtype,contexturl');
        $actual = [];
        foreach ($rows as $row) {
            $actual[] = "$row->useridto:$row->eventtype:$row->contexturl";
        }
        sort($expected);
        sort($actual);
        $this->check($actual === $expected, 'Unexpected authors, review stages or notification counts for the speaking work.');
    }

    /**
     * @Then /^the SmoothLingua history distinguishes an empty written answer from "([^"]+)"$/
     * @param string $omitted Локализованная подпись отсутствующего ответа.
     */
    public function distinguish_empty_review_answer(string $omitted): void {
        $main = $this->find('css', '#region-main');
        $empty = array_filter($main->findAll('css', '.sl-written-answer'), static function (NodeElement $answer): bool {
            return trim($answer->getText()) === '' && $answer->find('css', 'script,iframe,img,textarea') === null;
        });
        $this->check(count($empty) === 1, 'Expected one explicit empty written answer in the protected history.');
        $this->check(str_contains($main->getText(), $omitted), 'Expected the omitted-answer marker on a separate field.');
    }

    /** Проверяет, что предусловие теста выполнено. */
    private function check(bool $condition, string $message): void {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    /** Возвращает ID сгенерированного Moodle курса. */
    private function course_id(string $shortname): int {
        global $DB;
        return (int) $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
    }

    /** Возвращает ID опубликованного элемента курса. */
    private function module_id(string $lesson): int {
        global $DB;
        $instance = $DB->get_record('smoothlingua', ['name' => $lesson], 'id,course', MUST_EXIST);
        $cm = get_coursemodule_from_instance('smoothlingua', $instance->id, $instance->course, false, MUST_EXIST);
        return (int) $cm->id;
    }

    /** Возвращает запись сгенерированного учащегося. */
    private function user(string $name): stdClass {
        global $DB;
        return $DB->get_record('user', ['username' => $name], '*', MUST_EXIST);
    }

    /** Создаёт адрес штатного маршрута Moodle. */
    private function url(string $path, array $params = []): moodle_url {
        return new moodle_url('/mod/smoothlingua/' . $path, $params);
    }

    /** Выполняет GET в текущем браузерном сеансе. */
    private function visit(moodle_url $url): void {
        $this->getSession()->visit($url->out(false));
    }

    /** Выполняет учебную команду в CLI от имени владельца без смены браузерного сеанса. */
    private function run_as(string $actor, callable $action): void {
        global $USER;
        $original = $USER;
        $user = $this->user($actor);
        \core\session\manager::set_user($user);
        try {
            $action((int) $user->id);
        } finally {
            \core\session\manager::set_user($original);
        }
    }

    /** Формирует штатные текстовые ответы плеера по данным таблицы. */
    private function input(TableNode $table): array {
        return array_map(
            static fn(array $row): array => ['nodeid' => $row['field'], 'values' => [['inputindex' => 1, 'textvalue' => $row['value']]]],
            $table->getHash(),
        );
    }

    /** Начинает или принимает работу через тот же серверный вход, что плеер. */
    private function prepare_work(string $actor, string $task, string $lesson, string $name, array $input, bool $redo): void {
        $this->run_as($actor, function (int $userid) use ($task, $lesson, $name, $input, $redo): void {
            [, $cm] = get_course_and_cm_from_cmid($this->module_id($lesson), 'smoothlingua');
            $view = snapshot::read($cm, $cm->context, $userid, true);
            $request = $this->work_request($view, $task);
            if ($redo) {
                $restart = submission::execute($view, ['operation' => 'redo'] + $request);
                $this->check(($restart['state'] ?? null) === 'accepted' && $restart['attemptid'] === null,
                    'The player did not start a draft redo.');
                $request['workversion'] = $restart['workversion'];
                $request['requestid'] = bin2hex(random_bytes(16));
            }
            $request = ['operation' => 'submit', 'input' => $input] + $request;
            if ($redo) {
                $this->drafts[$name] = ['cmid' => (int) $cm->id, 'userid' => $userid, 'request' => $request];
                return;
            }
            $this->save_acceptance($name, (int) $cm->id, submission::execute($view, $request));
        });
    }

    /** Получает текущую версию урока и разрешённый локатор учебного просмотра. */
    private function work_request(snapshot $view, string $task): array {
        $page = $view->page('field');
        $node = array_column($page['nodes'], null, 'sourceid')[$task] ?? null;
        $this->check(!empty($node['nodeid']), "Task $task was not visible to the author.");
        $nonce = $view->open_view($page['locator']);
        $this->check($nonce !== null, 'The author could not open a writable lesson view.');
        return [
            'page' => $page['locator'],
            'contentid' => $view->lesson()['contentid'],
            'ownerid' => $node['nodeid'],
            'managedchoices' => [],
            'freechoices' => [],
            'viewnonce' => $nonce,
            'workversion' => 0,
            'requestid' => bin2hex(random_bytes(16)),
            'input' => [],
        ];
    }

    /** Сохраняет только ID фактически принятой итоговой попытки. */
    private function save_acceptance(string $name, int $cmid, array $reply): void {
        $attemptid = (int) ($reply['attemptid'] ?? 0);
        $this->check(($reply['state'] ?? null) === 'accepted' && $attemptid > 0,
            'The player did not accept the final work: ' . ($reply['state'] ?? 'use case error') . '.');
        $this->accepted[$name] = ['cmid' => $cmid, 'attemptid' => $attemptid];
    }

    /** Читает точные идентификаторы защищённой ссылки из видимого контекста. */
    private function review_identity(moodle_url $url): array {
        $cmid = (int) $url->get_param('cmid');
        $reviewid = (int) $url->get_param('reviewid');
        $stage = $url->get_param('stage');
        $this->check($url->get_path() === '/mod/smoothlingua/review.php'
            && $cmid > 0 && $reviewid > 0 && in_array($stage, ['peer', 'teacher'], true),
            'The review link did not retain the module, work and stage.');
        return [$cmid, $reviewid, $stage];
    }

    /** Возвращает ссылки сохранённых материалов, выданные точному проверяющему. */
    private function member_links(): array {
        $main = $this->find('css', '#region-main');
        $links = $main->findAll('css', 'a[href*="/workhistory.php?"][href*="stage="][href*="reviewid="]');
        return array_values(array_filter($links, static fn(NodeElement $link): bool =>
            str_starts_with($link->getText(), 'View saved submission for ')));
    }

    /** Проверяет отказ при отдельном GET и возвращается на исходную страницу. */
    private function assert_route_denied(moodle_url $url, string $private = ''): void {
        $return = $this->getSession()->getCurrentUrl();
        try {
            $this->visit($url);
            $this->check_denial($private, $url);
        } finally {
            $this->getSession()->visit($return);
        }
    }

    /** Проверяет локализованный отказ и отсутствие формы или раскрытых данных. */
    private function check_denial(string $private, ?moodle_url $requested = null): void {
        $document = $this->getSession()->getPage();
        $text = $document->getText();
        $controls = 'form input[name="operationkey"], form textarea[name="comment"], '
            . '.smoothlingua-review-result, .sl-written-answer';
        $this->check($document->find('css', $controls) === null, 'Denied response exposed the review form or result.');
        $html = $document->getContent();
        foreach (array_filter(explode(',', $private)) as $fragment) {
            $this->check(!str_contains($html, $fragment) && !str_contains($text, $fragment),
                'Denied response exposed private work information.');
        }

        $landing = new moodle_url($this->getSession()->getCurrentUrl());
        $corepaths = [
            (new moodle_url('/enrol/index.php'))->get_path(),
            (new moodle_url('/course/view.php'))->get_path(),
        ];
        if (in_array($landing->get_path(), $corepaths, true)) {
            $this->check($requested !== null && $this->is_core_review_denial($requested, $landing, $document),
                'Expected a Moodle access refusal for the course of the requested review.');
            return;
        }

        $expected = [
            'This review work is unavailable.',
            get_string('acceptedworkmissing', 'mod_smoothlingua'),
            get_string('reviewsourceunavailable', 'mod_smoothlingua'),
            'you do not currently have permissions to do that',
            'Course or activity not accessible.',
            'Access denied',
        ];
        $this->check(array_any($expected, static fn(string $notice): bool => stripos($text, $notice) !== false),
            'An explicit unavailable or Moodle permission response was expected.');
    }

    /**
     * Распознаёт штатный отказ Moodle в доступе к курсу или элементу запрошенной работы.
     *
     * @param moodle_url $requested Исходный GET-адрес проверки или личной истории.
     * @param moodle_url $landing Конечный адрес браузера до восстановления страницы.
     * @param DocumentElement $document Ответ, показанный пользователю.
     */
    private function is_core_review_denial(moodle_url $requested, moodle_url $landing, DocumentElement $document): bool {
        global $CFG;
        $moduleparam = match ($requested->get_path()) {
            $this->url('review.php')->get_path() => 'cmid',
            $this->url('workhistory.php')->get_path() => 'id',
            default => null,
        };
        if ($moduleparam === null) {
            return false;
        }
        $module = get_coursemodule_from_id('smoothlingua', (int) $requested->get_param($moduleparam));
        if ($module === false) {
            return false;
        }
        $lang = $document->find('css', 'html')?->getAttribute('lang');
        $strings = get_string_manager();
        $enrolment = new moodle_url('/enrol/index.php', ['id' => (int) $module->course]);
        if ($landing->out(false) === $enrolment->out(false)) {
            $notice = $document->find('css', '#region-main #notice');
            $message = $strings->get_string('notenrollable', 'enrol', null, $lang);
            return $notice !== null && trim($notice->getText()) === $message;
        }

        require_once($CFG->dirroot . '/course/lib.php');
        $course = course_get_url((int) $module->course);
        if ($course === null || $landing->out(false) !== $course->out(false)) {
            return false;
        }
        $message = $strings->get_string('activityiscurrentlyhidden', 'core', null, $lang);
        $literal = (new Escaper())->escapeLiteral($message);
        $notices = $document->findAll('css', '#user-notifications .alert-info[role="alert"]');
        return array_any($notices, static fn(NodeElement $notice): bool =>
            $notice->find('xpath', './self::*[text()[normalize-space(.) = ' . $literal . ']]') !== null);
    }

    /** Возвращает нативный драйвер, сохраняющий исходные значения HTML-формы. */
    private function html_driver(): BrowserKitDriver {
        $driver = $this->getSession()->getDriver();
        if (!$driver instanceof BrowserKitDriver) {
            throw new RuntimeException('Retaining a native confirmation requires the HTTP browser.');
        }
        return $driver;
    }

    /** Возвращает выданную Moodle форму вместе с выбранной кнопкой и скрытыми полями. */
    private function browser_form(string $label): Form {
        $button = $this->find_button($label);
        return $this->html_driver()->getClient()->getCrawler()->filterXPath($button->getXpath())->form();
    }

    /** Заполняет только поле комментария ранее полученной формы. */
    private function fill_confirmation(Form $form, string $comment): void {
        $textarea = $form->getFormNode()->getElementsByTagName('textarea')->item(0);
        $this->check($textarea instanceof DOMElement, 'The review form is missing its comment field.');
        $form->setValues([$textarea->getAttribute('name') => $comment]);
    }

    /** Создаёт отдельный HTTP-сеанс Moodle со своим набором cookies. */
    private function start_http_review_session(): Session {
        $client = new HttpBrowser(HttpClient::create());
        $session = new Session(new BrowserKitDriver($client, $this->getMinkParameter('base_url')));
        $this->getMink()->registerSession('smoothlingua-review-race', $session);
        $session->start();
        return $session;
    }

    /** Читает один ожидающий результат и настоящую форму в активном сеансе преподавателя. */
    private function open_teacher_contender(string $work, string $course, array $teacher): array {
        global $CFG;
        $this->open_review_queue('teacher', $course);
        $this->queued_reviews($work);
        $session = $this->getSession();
        $link = $this->find_link("Open review for $work");
        $id = $link->getAttribute('id');
        $address = new moodle_url($link->getAttribute('href'));
        $link->click();
        $form = $this->browser_form('Confirm review');
        $this->fill_confirmation($form, $teacher['comment']);
        $cookie = 'MoodleSession' . $CFG->sessioncookie;
        return [
            'session' => $session,
            'driver' => $this->html_driver(),
            'form' => $form,
            'address' => $address,
            'position' => $id,
            'cookie' => $session->getCookie($cookie),
            'cookiename' => $cookie,
            'teacher' => $teacher,
        ];
    }

    /** Проверяет общую позицию, исходные параметры формы и независимость двух авторизаций. */
    private function assert_contend_for_one_position(array $contenders): void {
        [$first, $second] = $contenders;
        $identity = $this->review_identity($first['address']);
        $this->check($identity[2] === 'teacher' && $identity === $this->review_identity($second['address'])
            && $first['position'] === $second['position'], 'Both teacher forms must belong to the same shared pending position.');
        $values = array_map(static fn(array $contender): array => $contender['form']->getPhpValues(), $contenders);
        $this->check(!empty($first['cookie']) && !empty($second['cookie']) && $first['cookie'] !== $second['cookie']
            && !empty($values[0]['sesskey']) && !empty($values[1]['sesskey']) && $values[0]['sesskey'] !== $values[1]['sesskey'],
            'The competing teachers must use different Moodle sessions and form keys.');
        $this->check(!empty($values[0]['operationkey']) && $values[0]['operationkey'] === ($values[1]['operationkey'] ?? null),
            'Moodle did not issue the same pending allocation to both eligible teachers.');
    }

    /** Отправляет обе исходные формы и требует пересечения запросов до ответа любого обработчика. */
    private function send_competing_posts(array $contenders): array {
        $multi = curl_multi_init();
        $handles = $observed = [];
        try {
            foreach ($contenders as $index => $contender) {
                $observed[$index] = ['sent' => null, 'received' => null, 'location' => '', 'cookies' => []];
                $handles[$index] = $this->competing_post($contender, $observed[$index]);
                $this->check(curl_multi_add_handle($multi, $handles[$index]) === CURLM_OK,
                    'Could not schedule a teacher confirmation request.');
            }
            $this->drive_posts($multi);
            foreach ($handles as $index => $handle) {
                $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                $this->check(curl_errno($handle) === CURLE_OK && in_array($status, [302, 303], true)
                    && $observed[$index]['location'] !== '', 'A teacher confirmation did not redirect through the native form route.');
            }
            $sent = array_column($observed, 'sent');
            $received = array_column($observed, 'received');
            $this->check(!in_array(null, [...$sent, ...$received], true) && max($sent) < min($received),
                'Both distinct teacher POST bodies must be sent before the first response starts.');
            return $observed;
        } finally {
            foreach ($handles as $handle) {
                curl_multi_remove_handle($multi, $handle);
            }
            curl_multi_close($multi);
        }
    }

    /** Создаёт независимый HTTP POST из выданной формы и отмечает отправку её тела. */
    private function competing_post(array $contender, array &$observed): CurlHandle {
        $form = $contender['form'];
        $uri = $form->getUri();
        $action = new moodle_url($uri);
        $this->check($form->getMethod() === 'POST' && $action->compare($contender['address'], URL_MATCH_BASE)
            && $action->compare($this->url('review.php'), URL_MATCH_BASE),
            'The issued teacher form must POST to its native review route.');
        $body = http_build_query($form->getPhpValues(), '', '&');
        $length = strlen($body);
        $handle = curl_init($uri);
        $this->check($handle instanceof CurlHandle, 'Could not create a teacher confirmation request.');
        $this->check(curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_COOKIE => $contender['cookiename'] . '=' . $contender['cookie'],
            CURLOPT_REFERER => $contender['address']->out(false),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Expect:'],
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_NOPROXY => $action->get_host(),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static function (CurlHandle $handle, int $dl, int $now, int $ul, int $uploaded) use (
                &$observed, $length,
            ): int {
                if ($uploaded === $length) {
                    $observed['sent'] ??= hrtime(true);
                }
                return 0;
            },
            CURLOPT_HEADERFUNCTION => function (CurlHandle $handle, string $line) use (&$observed): int {
                return $this->observe_post_header($observed, $line);
            },
        ]), 'Could not configure the HTTP transport for the teacher forms.');
        return $handle;
    }

    /** Отмечает начало ответа и сохраняет только данные для возврата в тот же браузер. */
    private function observe_post_header(array &$observed, string $line): int {
        if (str_starts_with($line, 'HTTP/')) {
            $observed['received'] ??= hrtime(true);
        } else if (stripos($line, 'Location:') === 0) {
            $observed['location'] = trim(substr($line, strlen('Location:')));
        } else if (stripos($line, 'Set-Cookie:') === 0) {
            $observed['cookies'][] = trim(substr($line, strlen('Set-Cookie:')));
        }
        return strlen($line);
    }

    /** Обслуживает оба независимых сокета одним неблокирующим циклом. */
    private function drive_posts(CurlMultiHandle $multi): void {
        do {
            $status = curl_multi_exec($multi, $running);
            $this->check(in_array($status, [CURLM_OK, CURLM_CALL_MULTI_PERFORM], true),
                'The concurrent HTTP transport failed.');
            if ($running > 0 && $status === CURLM_OK) {
                curl_multi_select($multi, 0.2);
            }
        } while ($running > 0 || $status === CURLM_CALL_MULTI_PERFORM);
    }

    /** Проверяет два фактических исхода и повторяет только сохранённую форму временного отказа. */
    private function verify_racing_outcomes(array $contenders, array $responses): int {
        $outcomes = [];
        foreach ($responses as $index => $response) {
            $contender = $contenders[$index];
            $client = $contender['driver']->getClient();
            $client->getCookieJar()->updateFromSetCookie($response['cookies'], $contender['form']->getUri());
            $destination = new moodle_url($response['location']);
            $this->check($destination->compare($this->url('reviewqueue.php'), URL_MATCH_BASE)
                && $destination->get_param('stage') === 'teacher', 'A competing teacher did not return to the teacher queue.');
            $contender['session']->visit($destination->out(false));
            $outcomes[$index] = $this->post_outcome($contender['session']);
        }
        $winners = array_keys($outcomes, 'accepted', true);
        $this->check(count($winners) === 1, 'The concurrent teacher forms must produce exactly one successful confirmation.');
        $winner = $winners[0];
        $loser = 1 - $winner;
        if ($outcomes[$loser] === 'retry') {
            $contenders[$loser]['driver']->getClient()->submit($contenders[$loser]['form']);
            $outcomes[$loser] = $this->post_outcome($contenders[$loser]['session']);
        }
        $this->check($outcomes[$loser] === 'denied', 'The competing teacher received ' . $outcomes[$loser] . ' instead of a safe denial.');
        $page = $contenders[$loser]['session']->getPage();
        $winnername = fullname($this->user($contenders[$winner]['teacher']['username']));
        $this->check(!str_contains($page->getContent(), $contenders[$winner]['teacher']['comment'])
            && !str_contains($page->find('css', '#region-main')->getText(), $winnername)
            && $page->find('css', 'input[name="operationkey"]') === null,
            'The response to the competing teacher exposed protected confirmation data.');
        foreach ($contenders as $contender) {
            $queue = $contender['session']->getPage();
            $this->check($queue->find('css', '#' . $contender['position']) === null
                && str_contains($queue->getText(), get_string('reviewqueueempty', 'mod_smoothlingua')),
                'The confirmed shared position remained in a teacher queue.');
        }
        return $winner;
    }

    /** Читает локализованный результат из ответа в соответствующем учительском сеансе. */
    private function post_outcome(Session $session): string {
        $outcomes = [
            'accepted' => 'reviewconfirmaccepted',
            'retry' => 'reviewconfirmretry',
            'conflict' => 'reviewconfirmconflict',
            'denied' => 'reviewworkunavailable',
        ];
        $page = $session->getPage()->getText();
        foreach ($outcomes as $outcome => $key) {
            if (str_contains($page, get_string($key, 'mod_smoothlingua'))) {
                return $outcome;
            }
        }
        return 'unexpected';
    }

    /** Подтверждает единственную запись именно общей позиции, не запрашивая секреты формы. */
    private function verify_one_saved_teacher(array $contenders, int $winner): array {
        global $DB;
        $accepted = $contenders[$winner];
        $other = $contenders[1 - $winner];
        [, $workid] = $this->review_identity($accepted['address']);
        $decisions = $DB->get_records('smoothlingua_reviewdecision', ['workid' => $workid, 'kind' => 'teacher'], '',
            'id,reviewerid,state,comment,timeconfirmed,counted');
        $reviewer = $this->user($accepted['teacher']['username']);
        $this->check(count($decisions) === 1, 'The contested work must have exactly one shared teacher decision row.');
        $decision = reset($decisions);
        $this->check($accepted['position'] === 'smoothlingua-review-position-' . $decision->id
            && (int) $decision->reviewerid === (int) $reviewer->id && $decision->state === 'reviewed'
            && $decision->comment === $accepted['teacher']['comment'] && (int) $decision->timeconfirmed > 0
            && (int) $decision->counted === 1, 'The shared position did not retain exactly the winning teacher decision.');
        return ['reviewer' => fullname($reviewer), 'comment' => $decision->comment, 'othercomment' => $other['teacher']['comment']];
    }

    /** Выбирает видимые подтверждения по историческим ролям. */
    private function receipt_rows(): array {
        $role = "contains(normalize-space(.),'Peer reviewer') or contains(normalize-space(.),'Teacher reviewer')";
        $main = $this->find('css', '#region-main');
        $receipts = $main->findAll('xpath', ".//*[$role][not(*[$role])]");
        return array_values(array_filter($receipts, fn(NodeElement $row): bool => !$this->running_javascript() || $row->isVisible()));
    }

    /** Находит подтверждение с именем, ролью, датой и точным необязательным комментарием. */
    private function find_receipt(array $receipts, string $name, string $role, string $comment): NodeElement {
        foreach ($receipts as $receipt) {
            if (!str_contains($receipt->getText(), $role)) {
                continue;
            }
            $row = $this->receipt_record($receipt, $name, $comment);
            if ($row !== null) {
                return $row;
            }
        }
        throw new RuntimeException("Expected a dated $role receipt from $name with the stated comment.");
    }

    /** Возвращает ближайший контейнер одной записи с форматированным временем. */
    private function receipt_record(NodeElement $role, string $name, string $comment): ?NodeElement {
        $record = $role;
        for ($depth = 0; $depth < 5 && $record !== null; $depth++) {
            $text = $record->getText();
            $count = substr_count($text, 'Peer reviewer') + substr_count($text, 'Teacher reviewer');
            if ($count !== 1 || $record->getAttribute('id') === 'region-main') {
                return null;
            }
            $hastime = $record->find('css', 'time') !== null || preg_match('/\b\d{1,2}:\d{2}\b/', $text) === 1;
            if (str_contains($text, $name) && $hastime && $this->receipt_comment_matches($record, $comment)) {
                return $record;
            }
            $record = $record->getParent();
        }
        return null;
    }

    /** Проверяет содержимое отдельной записи без смешивания комментариев соседних строк. */
    private function receipt_comment_matches(NodeElement $record, string $comment): bool {
        $field = $record->find('css', '[class*="comment"]');
        if ($comment === '') {
            return $field === null || trim($field->getText()) === '';
        }
        $elements = $field === null ? $record->findAll('css', 'p, div, span, dd, blockquote') : [$field];
        foreach ($elements as $element) {
            $html = preg_replace('/<br\s*\/?>/i', "\n", $element->getHtml());
            $plain = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (trim($plain) === $comment) {
                return true;
            }
        }
        return false;
    }

    /** Использует штатный выпадающий список доступных уроков очереди. */
    private function update_queue_filter(?int $cmid): void {
        $filter = $this->find('css', '#region-main select[name="jump"]');
        $queue = new moodle_url($this->getSession()->getCurrentUrl());
        $choices = array_filter(
            $filter->findAll('css', 'option[value]'),
            static fn(NodeElement $option): bool => self::is_queue_filter(new moodle_url($option->getAttribute('value')), $queue, $cmid),
        );
        $this->check(count($choices) === 1, 'The queue must offer the exact requested lesson filter.');
        $button = $filter->find('xpath', 'ancestor::form[1]')?->findButton('Go');
        $this->check($button !== null, 'The Moodle activity filter has no Go button.');
        $filter->selectOption(reset($choices)->getAttribute('value'));
        $button->press();
        $this->spin(
            fn(): bool => self::is_queue_filter(new moodle_url($this->getSession()->getCurrentUrl()), $queue, $cmid),
            exception: new RuntimeException('The queue lost the selected lesson filter.'),
        );
    }

    /** Сверяет фактический URL списка со стадией, курсом и выбранным уроком. */
    private static function is_queue_filter(moodle_url $url, moodle_url $queue, ?int $cmid): bool {
        return $url->compare($queue, URL_MATCH_BASE) && $url->get_param('id') === $queue->get_param('id')
            && $url->get_param('stage') === $queue->get_param('stage') && (int) $url->get_param('cmid') === ($cmid ?? 0);
    }

    /** Находит нативный элемент по подписи без передачи ему фокуса. */
    private function locate_control(string $label): NodeElement {
        if (str_starts_with($label, 'Open review for ')) {
            return $this->find_link($label);
        }
        if ($label === 'Comment (optional)') {
            return $this->find_field($label);
        }
        return $this->find_button($label);
    }

    /** Проверяет общий источник, стадию и четыре отдельных идентификатора попыток цикла. */
    private function assert_attempt_links(moodle_url $review, array $links): void {
        [$cmid, $reviewid, $stage] = $this->review_identity($review);
        $attempts = [];
        foreach ($links as $link) {
            $attempt = (int) $link->get_param('attemptid');
            $this->check((int) $link->get_param('id') === $cmid && (int) $link->get_param('reviewid') === $reviewid
                && $link->get_param('stage') === $stage && $attempt > 0 && !isset($attempts[$attempt]),
                'A cycle link lost its unique member attempt, review work or stage.');
            $attempts[$attempt] = true;
        }
    }

    /** Проверяет текстовый срез каждого участника в собственном проходе. */
    private function check_cycle_transcripts(array $links, array $expected): void {
        foreach ($links as $link) {
            $this->visit($link['url']);
            $body = $this->find('css', '#region-main')->getText();
            $candidates = array_filter($expected, static fn(array $row): bool => str_contains($body, $row['present']));
            $key = array_key_last($candidates);
            $this->check($key !== null, 'A saved cycle history did not contain a remaining distinct authorship marker.');
            $row = $candidates[$key];
            $private = array_filter(explode(',', $row['absent']));
            $this->check(str_contains($body . $link['label'], $row['author'])
                && str_contains($body . $link['label'], 'Pass ' . $row['pass'])
                && !array_any($private, static fn(string $marker): bool => str_contains($body, $marker)),
                'A cycle history exposed text beyond the accepted pass boundary.');
            unset($expected[$key]);
        }
        $this->check($expected === [], 'The cycle histories did not show all distinct authorship markers.');
    }
}
