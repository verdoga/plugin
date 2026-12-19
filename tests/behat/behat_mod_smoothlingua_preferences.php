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

use Behat\Mink\Driver\BrowserKitDriver;
use Behat\Mink\Session;
use core\url;
use core\user;

// Behat может загрузить контекст до подключения config.php.
require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Проверяет границы форм профиля и повторное открытие выбранной ветви урока.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class behat_mod_smoothlingua_preferences extends behat_base {
    /** @var list<string> Профильные ключи, чтение которых различает сброс и запись исходного значения. */
    private const array KEYS = [
        'smoothlingua_meeting_startminute',
        'smoothlingua_meeting_duration',
        'smoothlingua_hidecompleted',
        'smoothlingua_autoexpand',
        'smoothlingua_expandmedia',
        'smoothlingua_subtitles',
        'smoothlingua_navigationmode',
    ];

    /** @var array<string,array<string,string>> Ранее считанные профильные настройки по пользователям. */
    private array $profiles = [];

    /** @var url|null Адрес выбранной в браузере ветви второй страницы урока. */
    private ?url $branchurl = null;

    /**
     * Проверяет ожидаемый отказ при прямом открытии раздела профиля.
     *
     * @When /^I open the SmoothLingua "(meeting|player|unknown)" preference section and receive "([^"]+)"$/
     * @param string $section Раздел в исходном запросе.
     * @param string $message Ожидаемый текст ошибки Moodle.
     */
    public function open_rejected_preference_section(string $section, string $message): void {
        $url = new url('/mod/smoothlingua/preferences.php', ['section' => $section]);
        $this->getSession()->visit($url->out(false));
        $this->assert_profile_fatal_error($message);
    }

    /**
     * Отправляет исходные значения загруженной формы или меняет одно условие запроса.
     *
     * @When /^I send the SmoothLingua "(meeting|player)" preference form with "(rendered defaults|fields in GET|foreign owner|different section|other form marker|no session key|no navigation mode|unknown navigation mode|array navigation mode)"(?: and receive "([^"]+)")?$/
     * @param string $section Раздел формы профиля.
     * @param string $condition Исходные значения либо проверяемое изменение запроса.
     * @param string|null $message Ожидаемая ошибка Moodle при отказе обработчика.
     */
    public function send_preference_form(string $section, string $condition, ?string $message = null): void {
        $driver = $this->getSession()->getDriver();
        if (!$driver instanceof BrowserKitDriver) {
            throw new RuntimeException('The request validation scenario requires the Moodle non-JavaScript driver.');
        }
        $client = $driver->getClient();
        $url = new url('/mod/smoothlingua/preferences.php', ['section' => $section]);
        $this->getSession()->visit($url->out(false));
        if ($condition === 'rendered defaults') {
            self::submit_browserkit_player_form($this->getSession());
            return;
        }
        $form = $client->getCrawler()->selectButton('Save changes')->form();
        $fields = $form->getPhpValues();
        if ($form->getMethod() !== 'POST' || ($fields['section'] ?? null) !== $section || empty($fields['sesskey'])) {
            throw new RuntimeException('The Moodle form did not provide its section and session key for POST.');
        }
        $fields = array_replace($fields, $section === 'meeting'
            ? ['hour' => '19', 'minute' => '45', 'durationmins' => '75']
            : ['hidecompleted' => '1', 'autoexpand' => '1', 'expandmedia' => '1', 'subtitles' => '1', 'navigationmode' => 'panel']);
        if ($condition === 'fields in GET') {
            unset($fields['sesskey']);
            $url->params($fields);
            $client->request('GET', $url->out(false));
            return;
        }

        $target = new url($form->getUri());
        if ($condition === 'different section') {
            $target->param('section', $section === 'player' ? 'meeting' : 'player');
        }
        $client->request('POST', $target->out(false), $this->alter_post($fields, $condition));
        if ($message !== null) {
            $this->assert_profile_fatal_error($message);
        }
    }

    /**
     * Проверяет ответ до того, как штатный обработчик Behat проверит страницу на неожиданные ошибки.
     *
     * @param string $expected Ожидаемый видимый текст отказа Moodle.
     */
    private function assert_profile_fatal_error(string $expected): void {
        $session = $this->getSession();
        $page = $session->getPage();
        $status = $session->getStatusCode();
        $error = $page->find('css', '[data-rel="fatalerror"] .errormessage');
        if ($status !== 404 || $error?->getText() !== $expected) {
            throw new RuntimeException("Expected Moodle error '{$expected}' with HTTP 404, received HTTP {$status}.");
        }
        if ($page->has('css', 'form.mform input[name="durationmins"], form.mform select[name="navigationmode"]')) {
            throw new RuntimeException('The rejected request rendered a SmoothLingua profile form.');
        }
        $session->visit((new url('/'))->out(false));
    }

    /**
     * Отправляет открытую форму настроек плеера в текущем сеансе BrowserKit.
     *
     * @param Session $session Сеанс с открытой формой настроек плеера.
     * @param string|null $mode Значение штатного списка либо null для сохранения исходного выбора.
     */
    public static function submit_browserkit_player_form(Session $session, ?string $mode = null): void {
        $driver = $session->getDriver();
        if (!$driver instanceof BrowserKitDriver) {
            throw new RuntimeException('The player form helper requires the Moodle non-JavaScript driver.');
        }
        $client = $driver->getClient();
        $button = $client->getCrawler()->selectButton('submitbutton');
        $form = $button->form();
        $target = new url($form->getUri());
        $fields = $form->getPhpValues();
        if (
            $form->getMethod() !== 'POST'
            || !$target->compare(new url('/mod/smoothlingua/preferences.php'), URL_MATCH_BASE)
            || ($fields['section'] ?? null) !== 'player'
            || empty($fields['sesskey'])
        ) {
            throw new RuntimeException('Expected the signed Moodle player preferences form.');
        }
        if ($mode !== null) {
            $form->setValues(['navigationmode' => $mode]);
            $fields = $form->getPhpValues();
        }
        // DomCrawler теряет скрытые нули при совпадении имени с выключенным флажком.
        foreach ($button->closest('form')->filter('input[type="hidden"][name][value="0"]:not([disabled])') as $input) {
            $fields[$input->getAttribute('name')] ??= $input->getAttribute('value');
        }
        $client->request($form->getMethod(), $form->getUri(), $fields);
    }

    /**
     * Подменяет одно значение запроса, сохраняя остальные поля реальной формы.
     *
     * @param array<string,mixed> $fields Поля формы с действующим ключом сеанса.
     * @param string $condition Изменяемое условие отправки.
     * @return array<string,mixed> Поля для реального POST.
     */
    private function alter_post(array $fields, string $condition): array {
        switch ($condition) {
            case 'foreign owner':
                $fields['userid'] = (string) user::get_user_by_username('wren', 'id', null, MUST_EXIST)->id;
                break;
            case 'other form marker':
                unset($fields['_qf__mod_smoothlingua_form_player_preferences']);
                $fields['_qf__mod_smoothlingua_form_meeting_preferences'] = '1';
                break;
            case 'no session key':
                unset($fields['sesskey']);
                break;
            case 'no navigation mode':
                unset($fields['navigationmode']);
                break;
            case 'unknown navigation mode':
                $fields['navigationmode'] = 'unknown';
                break;
            case 'array navigation mode':
                $fields['navigationmode'] = ['panel'];
                break;
        }
        return $fields;
    }

    /**
     * Запоминает набор профильных ключей средствами Moodle после штатного сохранения.
     *
     * @Given /^I record "(0|7)" SmoothLingua profile preferences for "([^"]+)"$/
     * @param string $count Число фактически сохранённых ключей перед проверками.
     * @param string $username Владелец проверяемых настроек.
     */
    public function record_profile(string $count, string $username): void {
        $values = $this->profile_values($username);
        if (count($values) !== (int) $count) {
            throw new RuntimeException("Expected {$count} stored SmoothLingua profile preferences for {$username}.");
        }
        $this->profiles[$username] = $values;
    }

    /**
     * Сверяет фактически сохранённые значения, включая наличие каждой записи.
     *
     * @Then /^the recorded SmoothLingua profile preferences for "([^"]+)" should be unchanged$/
     * @param string $username Владелец проверяемых настроек.
     */
    public function assert_profile_unchanged(string $username): void {
        if (($this->profiles[$username] ?? null) !== $this->profile_values($username)) {
            throw new RuntimeException("Stored SmoothLingua preferences changed for {$username}.");
        }
    }

    /**
     * Читает только семь ключей, относящихся к формам профиля.
     *
     * @param string $username Владелец проверяемых настроек.
     * @return array<string,string> Существующие значения по именам ключей.
     */
    private function profile_values(string $username): array {
        $user = user::get_user_by_username($username, 'id', null, MUST_EXIST);
        $values = array_intersect_key(get_user_preferences(null, null, $user), array_flip(self::KEYS));
        ksort($values);
        return $values;
    }

    /**
     * Запоминает точный адрес реально выбранной ветви.
     *
     * @Given /^I remember the selected SmoothLingua branch address$/
     */
    public function remember_branch_url(): void {
        $url = new url($this->getSession()->getCurrentUrl());
        if ($url->get_path() !== (new url('/mod/smoothlingua/view.php'))->get_path()
                || empty($url->get_param('page')) || empty($url->get_param('variant'))) {
            throw new RuntimeException('The selected branch did not publish a page and variant in the current lesson URL.');
        }
        $this->branchurl = $url;
    }

    /**
     * Повторяет тот же GET и при необходимости добавляет параметр проверки режима.
     *
     * @When /^I open the remembered SmoothLingua branch address(?: with navigationmode "(contents|panel)")?$/
     * @param string|null $mode Значение необязательного параметра запроса.
     */
    public function revisit_branch_url(?string $mode = null): void {
        if ($this->branchurl === null) {
            throw new RuntimeException('No selected SmoothLingua branch address was remembered.');
        }
        $url = new url($this->branchurl);
        if ($mode !== null && $mode !== '') {
            $url->param('navigationmode', $mode);
        }
        $this->getSession()->visit($url->out(false));
    }
}
