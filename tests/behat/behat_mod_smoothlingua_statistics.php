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
use mod_smoothlingua\fixture_data;
use mod_smoothlingua\local\import\submissions;
use mod_smoothlingua\local\speaking\conversation;
use mod_smoothlingua\local\speaking\voice;

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');
require_once(__DIR__ . '/../fixture_data.php');

/**
 * Наблюдает учебную статистику и готовит действительные исторические сдачи.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_statistics extends behat_base {
    /** @var array<string, array> Прочитанные пары терминов и значений. */
    private array $statistics = [];

    /** @var array<string, string> UTC-метки реально принятых действий. */
    private array $dates = [];

    /** @var array<string,array<string,array<string,int>>> Последние записанные ID сдач по уроку, владельцу и автору. */
    private array $acceptedids = [];

    /** @var array|null Идентичность живого документа и ключа его навигации. */
    private ?array $frame = null;

    /** @var moodle_url|null Штатная ссылка на показанный состав первого прохода. */
    private ?moodle_url $compositionurl = null;

    /** @var array<string,string> Имена участников в двух независимых сеансах. */
    private array $stationparticipants = [];

    /**
     * Сравнивает полный набор строк, включая отсутствие ещё неизвестных дат.
     *
     * @Given /^the current SmoothLingua statistics should contain exactly:$/
     * @param TableNode $table Термины, текст или имя сохранённого времени с префиксом @.
     */
    public function rows(TableNode $table): void {
        $expected = [];
        foreach ($table->getHash() as $row) {
            $value = $row['value'];
            $expected[$row['term']] = str_starts_with($value, '@')
                ? [$this->dates[substr($value, 1)] ?? throw new RuntimeException("Unknown accepted time $value.")]
                : [null, $value];
        }
        $this->spin(function () use ($expected): bool {
            $actual = $this->read_statistics();
            if (array_keys($actual) !== array_keys($expected)) {
                return false;
            }
            foreach ($expected as $term => $fields) {
                if (array_slice($actual[$term], 0, count($fields)) !== $fields) {
                    return false;
                }
            }
            return true;
        }, exception: new RuntimeException('Unexpected SmoothLingua statistics. Expected ' . json_encode($expected)));
    }

    /**
     * Запоминает AJAX-выдачу для сравнения с новым GET.
     *
     * @When /^I remember the current SmoothLingua statistics as "([^"]+)"$/
     * @param string $name Имя снимка в сценарии.
     */
    public function remember_statistics(string $name): void {
        $rows = $this->read_statistics();
        $this->require_test(
            in_array(true, array_map(static fn(array $row): bool => $row[0] !== null, $rows), true),
            'The statistics snapshot requires at least one accepted submission.',
        );
        $this->statistics[$name] = $rows;
    }

    /**
     * Сравнивает текст и машинные даты с запомненной выдачей.
     *
     * @Then /^the current SmoothLingua statistics should match "([^"]+)"$/
     * @param string $name Имя снимка в сценарии.
     */
    public function compare_statistics(string $name): void {
        $expected = $this->statistics[$name] ?? throw new RuntimeException("Unknown statistics snapshot $name.");
        $observed = null;
        try {
            $this->spin(function () use ($expected, &$observed): bool {
                $observed = $this->read_statistics();
                return $observed === $expected;
            }, exception: new RuntimeException("The statistics differ from $name."));
        } catch (RuntimeException $failure) {
            $detail = json_encode(
                ['expected' => $expected, 'observed' => $observed],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
            );
            throw new RuntimeException($failure->getMessage() . " Browser statistics: $detail", previous: $failure);
        }
    }

    /**
     * Проверяет локальные часы через границу летнего времени.
     *
     * @Then /^the SmoothLingua statistics time for "([^"]+)" should display "([^"]+)"$/
     * @param string $term Подпись проверяемой даты.
     * @param string $clock Локально ожидаемые часы и минуты.
     */
    public function local_time(string $term, string $clock): void {
        [$utc, $text] = $this->read_statistics()[$term];
        $this->require_test($utc !== null && str_contains($text, $clock), "Wrong local time for $term: $text.");
    }

    /**
     * Сверяет точный текст указанной строки.
     *
     * @Then /^the SmoothLingua statistics value for "([^"]+)" should equal "([^"]+)"$/
     * @param string $term Подпись строки.
     * @param string $value Ожидаемое текстовое значение.
     */
    public function value_equals(string $term, string $value): void {
        $this->spin(fn(): bool => ($this->read_statistics()[$term] ?? null) === [null, $value],
            exception: new RuntimeException("Expected statistics $term to equal $value."));
    }

    /**
     * Сверяет строку времени с конкретной итоговой командой.
     *
     * @Then /^the SmoothLingua statistics date "([^"]+)" should equal "([^"]+)"$/
     * @param string $term Подпись строки даты.
     * @param string $label Имя принятого времени.
     */
    public function date_equals(string $term, string $label): void {
        $expected = $this->dates[$label] ?? throw new RuntimeException("Unknown accepted time $label.");
        $this->spin(fn(): bool => ($this->read_statistics()[$term][0] ?? null) === $expected,
            exception: new RuntimeException("Statistics date $term does not match $label."));
    }

    /**
     * Проверяет отсутствие строки неизвестной даты.
     *
     * @Then /^the SmoothLingua statistics should have no date "([^"]+)"$/
     * @param string $term Подпись отсутствующей строки даты.
     */
    public function no_date(string $term): void {
        $this->require_test(!array_key_exists($term, $this->read_statistics()), "Unexpected statistics date $term.");
    }

    /**
     * Дожидается следующей секунды при упражнении на изменение времени пересдачи.
     *
     * @When /^I wait for a later SmoothLingua submission second than "([^"]+)"$/
     * @param string $label Имя предыдущего принятого времени.
     */
    public function later_second(string $label): void {
        $previous = new DateTimeImmutable($this->dates[$label] ?? throw new RuntimeException("Unknown accepted time $label."));
        $this->spin(fn(): bool => time() > $previous->getTimestamp(),
            exception: new RuntimeException("The clock did not pass accepted time $label."));
    }

    /**
     * Запоминает кадр перед действием, которое не меняет навигацию.
     *
     * @When /^I remember the current SmoothLingua statistics frame$/
     */
    public function remember_frame(): void {
        $this->frame = $this->read_frame();
    }

    /**
     * Подтверждает обновление в том же документе и при том же ключе навигации.
     *
     * @Then /^the SmoothLingua statistics frame should keep the same document and navigation key$/
     */
    public function same_frame(): void {
        $this->require_test($this->frame !== null && $this->read_frame() === $this->frame,
            'The document or the SmoothLingua navigation key has changed.');
    }

    /**
     * Запускает штатный повтор и ожидает готовность новой версии формы данного владельца.
     *
     * @When /^I activate Redo and wait for the SmoothLingua draft in work "([a-z0-9-]+)"$/
     * @param string $source Исходный ID владельца.
     */
    public function wait_for_redo_draft(string $source): void {
        $selector = json_encode("[data-sl-lesson] [data-sl-node-source='$source'][data-sl-work-owner]", JSON_THROW_ON_ERROR);
        $version = $this->evaluate_script("document.querySelector($selector)?.dataset.slWorkVersion ?? null");
        $this->require_test(is_string($version) && ctype_digit($version), "Missing SmoothLingua work version for $source.");
        $this->execute('behat_mod_smoothlingua_submission::activate', ['Redo', $source]);

        $nextversion = (int) $version + 1;
        $ready = <<<JS
            (() => {
                const owner = document.querySelector($selector);
                if (!owner || owner.dataset.slWorkVersion !== '$nextversion' || owner.getAttribute('aria-busy') === 'true') {
                    return false;
                }
                return [...owner.querySelectorAll('button[data-sl-work-action="submit"]')].some(button =>
                    button.closest('[data-sl-work-owner]') === owner && !button.disabled && button.getClientRects().length > 0
                    && getComputedStyle(button).visibility === 'visible');
            })()
            JS;
        $this->spin(
            fn(): bool => $this->evaluate_script($ready) === true,
            timeout: self::get_extended_timeout(),
            exception: new RuntimeException("SmoothLingua Redo for $source did not install ready draft version $nextversion."),
        );
    }

    /**
     * Сверяет документ после перехода, меняющего готовность страницы.
     *
     * @Then /^the SmoothLingua statistics should remain in the remembered document$/
     */
    public function same_document(): void {
        $this->require_test($this->frame !== null && $this->read_frame()[0] === $this->frame[0],
            'Expected statistics to update in the original browser document.');
    }

    /**
     * Запоминает прямую ссылку с координатами фактически показанной роли.
     *
     * @When /^I remember the selected SmoothLingua composition link for the statistics check$/
     */
    public function remember_composition_link(): void {
        $link = $this->find('css', '[data-sl-assignment-link][aria-current="true"]');
        $href = $link->getAttribute('href');
        $this->require_test($href !== null, 'No selected assignment link.');
        $url = new moodle_url($href);
        $this->require_test($url->get_param('assignment') !== null && $url->get_param('variant') !== null,
            'Expected an assignment link that identifies the selected branch.');
        $this->compositionurl = $url;
    }

    /**
     * Открывает прежнюю ссылку после обмена ролями, не подставляя новую ветвь.
     *
     * @When /^I open the remembered SmoothLingua composition link for the statistics check$/
     */
    public function open_composition_link(): void {
        $url = $this->compositionurl ?? throw new RuntimeException('No assignment link was remembered.');
        $this->getSession()->visit($url->out(false));
    }

    /**
     * Открывает урок только у ученика, которому назначена ветвь первого прохода.
     *
     * @When /^I open SmoothLingua statistics as the learner assigned branch "([^"]+)" in "([^"]+)" for group "([^"]+)"$/
     * @param string $branch Исходный ID назначенной ветви.
     * @param string $activity Имя элемента курса.
     * @param string $groupidnumber Идентификатор группы Moodle в курсе.
     */
    public function open_assigned_branch(string $branch, string $activity, string $groupidnumber): void {
        global $DB;
        $this->fixture_site();
        $instance = $this->instance($activity);
        $sql = "SELECT u.username
                  FROM {smoothlingua_grprole} r
                  JOIN {smoothlingua_grpassign} a ON a.id = r.assignmentid
                  JOIN {groups} g ON g.id = a.groupid
                  JOIN {user} u ON u.id = r.userid
                 WHERE r.branchnodeid = :branchid AND a.timeclosed IS NULL AND a.currentpass = 1
                   AND g.courseid = :courseid AND g.idnumber = :groupidnumber";
        $username = $DB->get_field_sql($sql, [
            'branchid' => $this->nodeid($instance, $branch),
            'courseid' => $instance->course,
            'groupidnumber' => $groupidnumber,
        ], MUST_EXIST);
        $this->execute('behat_navigation::i_am_on_page_instance_logged_in_as', [$activity, 'smoothlingua activity', $username]);
    }

    /**
     * Открывает независимый сеанс участника, которому назначен материал.
     *
     * @When /^I start the independent SmoothLingua statistics session for the partner of "([^"]+)" in "([^"]+)" from "([a-z,]+)"$/
     * @param string $source Исходный ID уже сданной речевой работы.
     * @param string $activity Имя элемента курса.
     * @param string $users Логины двух участников.
     */
    public function open_partner_session(string $source, string $activity, string $users): void {
        global $DB;
        $authorid = (int) $this->attempt($source, $activity, null)->userid;
        $fields = 'id,username,' . implode(',', \core_user\fields::get_name_fields());
        $members = $DB->get_records_list('user', 'username', explode(',', $users), '', $fields);
        $this->require_test(count($members) === 2 && isset($members[$authorid]), 'Expected the speaking author and one partner.');
        $speaker = $members[$authorid];
        unset($members[$authorid]);
        $partner = reset($members);
        $this->stationparticipants = ['speaker' => fullname($speaker), 'partner' => fullname($partner)];
        $this->execute('behat_mod_smoothlingua_speaking::new_session', [
            'statistics-partner', $partner->username, $this->stationparticipants['partner'],
        ]);
    }

    /**
     * Переключает браузерный сеанс и проверяет показанного в Moodle пользователя.
     *
     * @When /^I switch to the "(speaker|partner)" SmoothLingua statistics session$/
     * @param string $participant Участник первого прохода.
     */
    public function switch_statistics_session(string $participant): void {
        $name = $this->stationparticipants[$participant] ?? throw new RuntimeException('No statistics pair was remembered.');
        $session = $participant === 'speaker' ? 'original' : 'statistics-partner';
        $this->execute('behat_mod_smoothlingua_speaking::switch_session', [$session, $name]);
    }

    /**
     * Проверяет, что даты и доля принадлежат ровно одной карточке вне основного интерфейса.
     *
     * @Then /^the SmoothLingua statistics should appear only in the Moodle side panel$/
     */
    public function only_side_panel(): void {
        $rows = $this->read_statistics();
        $page = $this->getSession()->getPage();
        $drawer = '[data-region="fixed-drawer"][data-state="show-drawer-right"]';
        $block = $this->find('css', "$drawer [data-blockregion] .block_smoothlingua_statistics [data-sl-statistics]");
        $this->require_test($block->getTagName() === 'dl', 'Statistics must use the Moodle blocks column.');
        $areas = '[data-sl-nav], [data-sl-page-select], [data-sl-material-standalone], [data-sl-entry="material"]';
        foreach ($page->findAll('css', $areas) as $area) {
            $markup = $area->getHtml();
            foreach (array_keys($rows) as $term) {
                $this->require_test(!str_contains($markup, $term), "Statistics term $term leaked to navigation or material.");
            }
            $this->require_test(!preg_match('/[0-9]+ (?:of|из) [0-9]+/u', $markup),
                'A duplicate completed-page count is present in navigation or material.');
        }
    }

    /**
     * Запоминает время последней итоговой команды данного автора и постоянного владельца.
     *
     * @Then /^I remember the last accepted SmoothLingua time for "([^"]+)" in "([^"]+)" by "([^"]+)" as "([^"]+)"$/
     * @param string $source Исходный ID владельца.
     * @param string $activity Имя элемента курса.
     * @param string $actor Логин автора.
     * @param string $label Имя даты в сценарии.
     */
    public function remember_date(string $source, string $activity, string $actor, string $label): void {
        $previous = $this->acceptedids[$activity][$source][$actor] ?? 0;
        $attempt = $this->attempt($source, $activity, $actor, $previous);
        $this->acceptedids[$activity][$source][$actor] = (int) $attempt->id;
        $this->dates[$label] = gmdate('Y-m-d\TH:i:s\Z', (int) $attempt->timesubmitted);
    }

    /**
     * Запоминает время единственной принятой работы в наблюдаемой ветви.
     *
     * @Then /^I remember the only accepted SmoothLingua time for "([^"]+)" in "([^"]+)" as "([^"]+)"$/
     * @param string $source Исходный ID владельца.
     * @param string $activity Имя элемента курса.
     * @param string $label Имя даты в сценарии.
     */
    public function remember_only_date(string $source, string $activity, string $label): void {
        $attempt = $this->attempt($source, $activity, null);
        $this->dates[$label] = gmdate('Y-m-d\TH:i:s\Z', (int) $attempt->timesubmitted);
    }

    /**
     * Размещает во времени запись, которую уже создала реальная итоговая команда.
     *
     * @Given /^the last accepted SmoothLingua work "([^"]+)" in "([^"]+)" by "([^"]+)" was submitted on "([^"]+)" as "([^"]+)"$/
     * @param string $source Исходный ID владельца.
     * @param string $activity Имя элемента курса.
     * @param string $actor Логин автора.
     * @param string $date Положительная прошедшая дата в UTC.
     * @param string $label Имя даты в сценарии.
     */
    public function retime(string $source, string $activity, string $actor, string $date, string $label): void {
        global $DB;
        $this->fixture_site();
        $time = new DateTimeImmutable($date);
        $this->require_test($time->format('Y-m-d\TH:i:s\Z') === $date && $time->getOffset() === 0
            && $time->getTimestamp() > 0 && $time->getTimestamp() < time(), "Invalid historical fixture time $date.");
        $attempt = $this->attempt($source, $activity, $actor);
        $DB->set_field('smoothlingua_attempt', 'timesubmitted', $time->getTimestamp(), ['id' => $attempt->id]);
        $this->dates[$label] = $date;
    }

    /**
     * Импортирует тот же исходный ZIP в каждый целевой курс.
     *
     * @Given /^the SmoothLingua threshold statistics fixture is imported as "([^"]+)" in "([^"]+)"$/
     * @param string $activity Уникальное имя элемента для открытия в сценарии.
     * @param string $course Краткое имя курса.
     */
    public function threshold_archive(string $activity, string $course): void {
        global $CFG, $DB, $USER;
        $this->fixture_site();
        require_once($CFG->libdir . '/filelib.php');
        require_once($CFG->dirroot . '/course/lib.php');
        $bytes = base64_decode(fixture_data::bytes('behat/statistics/threshold.zip.b64'), true);
        $this->require_test($bytes !== false, 'Invalid base64 for the threshold archive.');
        $courseid = (int) $DB->get_field('course', 'id', ['shortname' => $course], MUST_EXIST);
        $original = $USER;
        $admin = get_admin();
        \core\session\manager::set_user($admin);
        try {
            $job = $this->accept_archive((int) $admin->id, $bytes);
            $this->execute('behat_mod_smoothlingua::finish_import', [$job, $courseid, (int) $admin->id]);
            $plan = $DB->get_record('smoothlingua_imp_lesson', ['importid' => $job], 'id,cmid', MUST_EXIST);
            $cm = get_coursemodule_from_id('smoothlingua', $plan->cmid, $courseid, false, MUST_EXIST);
            $DB->set_field('smoothlingua', 'name', $activity, ['id' => $cm->instance, 'course' => $courseid]);
            rebuild_course_cache($courseid, true);
        } finally {
            \core\session\manager::set_user($original);
        }
    }

    /**
     * Проводит серийные личные устные сдачи через штатные команды Send и Done.
     *
     * @Given /^"([^"]+)" submits the first ([1-9][0-9]*) numbered SmoothLingua speaking works in "([^"]+)"$/
     * @param string $actor Автор сдач.
     * @param string $count Количество владельцев из импортированного дерева.
     * @param string $activity Имя элемента курса.
     */
    public function speaking_range(string $actor, string $count, string $activity): void {
        $this->fixture_site();
        $instance = $this->instance($activity);
        $this->as_learner($actor, $instance, function (cm_info $cm, int $userid) use ($count, $instance): void {
            for ($index = 1; $index <= (int) $count; $index++) {
                $node = $this->nodeid($instance, "batch-$index");
                $this->speaking_submit($cm, $node, $userid, 'An accepted personal response.');
            }
        });
    }

    /**
     * Проводит штатную личную сдачу с проверенным голосовым доказательством.
     *
     * @Given /^"([^"]+)" submits SmoothLingua voice work "([^"]+)" in "([^"]+)"$/
     * @param string $actor Автор голосовой записи.
     * @param string $source Исходный ID владельца.
     * @param string $activity Имя элемента курса.
     */
    public function speaking_voice(string $actor, string $source, string $activity): void {
        $this->fixture_site();
        $encoded = fixture_data::bytes('behat/statistics/tone.webm.b64');
        $payload = base64_decode($encoded, true);
        $this->require_test($payload !== false, 'Invalid base64 for the voice fixture.');
        $voice = voice::validate_bytes($payload);
        $instance = $this->instance($activity);
        $node = $this->nodeid($instance, $source);
        $this->as_learner($actor, $instance, function (cm_info $cm, int $userid) use ($node, $voice): void {
            $this->speaking_submit($cm, $node, $userid, null, $voice);
        });
    }

    /** Проверяет контур Behat перед изменением предусловий. */
    private function fixture_site(): void {
        global $CFG;
        $this->require_test(defined('BEHAT_TEST') && !empty($CFG->behat_prefix) && $CFG->prefix === $CFG->behat_prefix
            && $CFG->wwwroot === $CFG->behat_wwwroot, 'An initialised Moodle Behat site is required.');
    }

    /** Читает единственный семантический список с собственными машинными датами. */
    private function read_statistics(): array {
        $rows = $this->evaluate_script(<<<'JS'
            (() => {
                const blocks = [...document.querySelectorAll('[data-sl-statistics]')];
                const lesson = document.querySelector('[data-sl-lesson]');
                if (blocks.length !== 1 || blocks[0].tagName !== 'DL'
                        || !lesson || blocks[0].dataset.slCmid !== lesson.dataset.slCmid) {
                    return null;
                }
                const entries = [...blocks[0].children];
                const rows = [];
                const terms = new Set();
                if (entries.length < 2 || entries.length % 2) {
                    return null;
                }
                for (let i = 0; i < entries.length; i += 2) {
                    const [dt, dd] = [entries[i], entries[i + 1]];
                    const term = dt.textContent.trim();
                    const value = dd.textContent.trim().replace(/\s+/g, ' ');
                    const times = dd.querySelectorAll('time');
                    const utc = times[0]?.getAttribute('datetime') ?? null;
                    if (dt.tagName !== 'DT' || dd.tagName !== 'DD' || !term || !value || terms.has(term)
                            || times.length > 1
                            || (times.length === 1 && !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(utc))) {
                        return null;
                    }
                    terms.add(term);
                    rows.push([term, [utc, value]]);
                }
                return rows;
            })()
            JS);
        $this->require_test(is_array($rows), 'Expected one scoped statistics dl with paired dt/dd and UTC time elements.');
        // WebDriver может переупорядочить ключи объекта. Список пар сохраняет порядок строк DOM.
        return array_column($rows, 1, 0);
    }

    /** Читает идентичность загрузки и ключ переходов из живого DOM. */
    private function read_frame(): array {
        $frame = $this->evaluate_script(
            "([performance.timeOrigin, document.querySelector('[data-sl-lesson]')?.dataset.slNavKey ?? null])",
        );
        $this->require_test(is_array($frame) && is_string($frame[1]) && $frame[1] !== '', 'Missing player navigation key.');
        return $frame;
    }

    /**
     * Находит принятую сдачу владельца. После браузерного POST ждёт запись с новым ID.
     *
     * @param string $source Исходный ID владельца работы.
     * @param string $activity Имя элемента курса.
     * @param string|null $actor Автор, либо null для единственной сдачи данного владельца.
     * @param int|null $afterid Нижняя граница нового ID после браузерной команды.
     * @return stdClass Принятая запись.
     */
    private function attempt(string $source, string $activity, ?string $actor, ?int $afterid = null): stdClass {
        global $DB;
        $nodeid = $this->nodeid($this->instance($activity), $source);
        $params = ['nodeid' => $nodeid];
        $criteria = 'nodeid = :nodeid AND timesubmitted > 0 AND submissionkey IS NOT NULL';
        if ($actor !== null) {
            $criteria .= ' AND userid = :userid';
            $params['userid'] = $DB->get_field('user', 'id', ['username' => $actor], MUST_EXIST);
        }
        if ($afterid !== null) {
            $criteria .= ' AND id > :afterid';
            $params['afterid'] = $afterid;
            $DB->mark_tables_for_primary('smoothlingua_attempt');
        }
        $read = static fn(): array => $DB->get_records_select(
            'smoothlingua_attempt',
            $criteria,
            $params,
            'id DESC',
            'id,userid,timesubmitted',
            0,
            $actor === null ? 2 : 1,
        );
        $attempts = $afterid === null ? $read() : $this->spin(
            $read,
            timeout: self::get_extended_timeout(),
            exception: new RuntimeException("No newer accepted work at $source in $activity after attempt $afterid."),
        );
        $this->require_test(count($attempts) === 1, "Expected exactly one matching accepted work at $source in $activity.");
        return reset($attempts);
    }

    /** Возвращает единственный тестовый экземпляр по его уникальному имени. */
    private function instance(string $activity): stdClass {
        global $DB;
        return $DB->get_record('smoothlingua', ['name' => $activity], 'id,lessonid,course', MUST_EXIST);
    }

    /** Передаёт байты архива штатному владельцу черновой загрузки. */
    private function accept_archive(int $userid, string $bytes): int {
        $draft = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \core\context\user::instance($userid)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draft,
            'filepath' => '/',
            'filename' => 'statistics-threshold.zip',
            'userid' => $userid,
        ], $bytes);
        return submissions::accept($userid, $draft);
    }

    /** Находит постоянную ноду в пределах выбранного урока. */
    private function nodeid(stdClass $instance, string $source): int {
        global $DB;
        return (int) $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $instance->lessonid, 'sourcekey' => hash('sha256', $source),
        ], MUST_EXIST);
    }

    /** Выполняет допустимые серверные команды от имени реального учащегося. */
    private function as_learner(string $username, stdClass $instance, callable $action): void {
        global $DB, $USER;
        $learner = $DB->get_record('user', ['username' => $username], '*', MUST_EXIST);
        $record = get_coursemodule_from_instance('smoothlingua', $instance->id, $instance->course, false, MUST_EXIST);
        $original = $USER;
        \core\session\manager::set_user($learner);
        try {
            $cm = get_fast_modinfo($instance->course, $learner->id)->get_cm($record->id);
            $action($cm, (int) $learner->id);
        } finally {
            \core\session\manager::set_user($original);
        }
    }

    /** Принимает доказательство и итог, проверяя результат каждой команды. */
    private function speaking_submit(cm_info $cm, int $node, int $userid, ?string $text, ?array $voice = null): void {
        $sent = conversation::act($cm, $node, $userid, null, null, [
            'action' => 'send', 'operation' => bin2hex(random_bytes(16)), 'passno' => null, 'text' => $text, 'voice' => $voice,
        ]);
        $this->require_test($sent['status'] === 'applied' && !empty($sent['scope']['chat']->id), "Speaking Send failed for $node.");
        $done = conversation::act($cm, $node, $userid, null, (int) $sent['scope']['chat']->id, [
            'action' => 'done', 'operation' => bin2hex(random_bytes(16)), 'passno' => null, 'workid' => 0,
        ]);
        $this->require_test($done['status'] === 'applied' && !empty($done['recordid']), "Speaking Done failed for $node.");
    }

    /** Останавливает сценарий при несовпадении факта. */
    private function require_test(bool $condition, string $message): void {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
}
