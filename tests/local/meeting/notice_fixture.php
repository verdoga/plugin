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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_smoothlingua\local\meeting;

use core\cron;
use core\task\manager;
use core_admin\setting\setting\configselect;
use frozen_clock;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\task\deliver_meeting_notice;
use mod_smoothlingua\task\dispatch_meeting_notices;
use stdClass;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Создаёт состав Moodle и проводит его предложения через штатные задачи доставки.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait notice_fixture {
    use assignment_fixture;

    /** @var string Компонент провайдера Moodle. */
    private const string COMPONENT = 'mod_smoothlingua';
    /** @var string Имя провайдера встреч Moodle. */
    private const string PROVIDER = 'meetingnotification';

    /** @var frozen_clock Часы предметной команды и доставки. */
    private frozen_clock $clock;

    /** Сохраняет внешние фиксации транзакций и допускает локальный перехват email. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('lang', 'en');
        set_config('timezone', 'UTC');
        set_config('forcetimezone', '99');
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
        $this->clock = $this->mock_clock_with_frozen();
    }

    /** @return array{int,int,int,list<int>} Цель, группа, назначение и учащиеся. */
    private function create_cohort(int $membercount = 2, int $sparecount = 0): array {
        $this->create_assignment_activity();
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $users = $this->assignment_users($membercount + $sparecount);
        $groupid = $this->assignment_group(array_slice($users, 0, $membercount));
        return [$nodeid, $groupid, $this->assign_cohort($nodeid, $groupid, $membercount), $users];
    }

    /** Подтверждает состав штатной командой преподавателя. */
    private function assign_cohort(int $nodeid, int $groupid, int $membercount = 2): int {
        $this->setUser($this->teacherid);
        $mode = $membercount === 2 ? 'pair' : 'group';
        $saved = $this->apply_assignment($this->assignment_command($nodeid, $mode, [$groupid]));
        self::assertSame('saved', $saved['status']);
        self::assertCount(1, $saved['bindings']);
        return (int) $saved['bindings'][0]['assignmentid'];
    }

    /** @return array<string,int|string> Интервал формы пользователя с поясом UTC. */
    private function interval(?int $start = null): array {
        $start ??= (intdiv($this->clock->time(), MINSECS) + 60) * MINSECS;
        return [
            'year' => (int) gmdate('Y', $start),
            'month' => (int) gmdate('n', $start),
            'day' => (int) gmdate('j', $start),
            'hour' => (int) gmdate('G', $start),
            'minute' => (int) gmdate('i', $start),
            'durationmins' => 60,
            'timezoneid' => 'UTC',
        ];
    }

    /** @return array<string,mixed> Данные первой формы планирования. */
    private function create_fields(int $nodeid, int $assignmentid, ?int $start = null): array {
        return [
            'cmid' => $this->cmid,
            'nodeid' => $nodeid,
            'assignmentid' => $assignmentid,
            'interval' => $this->interval($start),
        ];
    }

    /**
     * Проводит команду через тот же предметный вход, что и форма Moodle.
     *
     * @param int $userid Актор.
     * @param string $action Команда.
     * @param array<string,mixed> $fields Поля команды.
     * @param string|null $operationkey Точный ключ при повторе.
     * @param bool $replayed Ожидаемый сохранённый исход при повторе.
     * @return array{meetingid:int,proposalid:int,cancelid?:int} Сохранённые версии для формы.
     */
    private function applied(
        int $userid,
        string $action,
        array $fields,
        ?string $operationkey = null,
        bool $replayed = false,
    ): array {
        $this->setUser($userid);
        $result = command_service::execute($userid, [
            'action' => $action,
            'courseid' => $this->courseid,
            'operationkey' => $operationkey ?? bin2hex(random_bytes(16)),
        ] + $fields);
        self::assertSame('applied', $result['outcome']);
        self::assertSame($replayed, $result['replayed']);

        $versions = ['meetingid' => $result['meetingid'], 'proposalid' => $result['proposalid']];
        if (isset($result['cancelid'])) {
            $versions['cancelid'] = $result['cancelid'];
        }
        return $versions;
    }

    /** @return array<int,stdClass> Квитанции перехода по ID получателя. */
    private function receipts(string $kind, array $versions): array {
        global $DB;
        $eventid = in_array($kind, ['cancellation_requested', 'cancelled'], true)
            ? $versions['cancelid'] : $versions['proposalid'];
        $eventkey = "{$kind}:{$eventid}";
        $records = $DB->get_records('smoothlingua_meetnotice', ['eventkey' => $eventkey], 'userid ASC');
        return array_column($records, null, 'userid');
    }

    /** Запускает именно зарегистрированную задачу Moodle. */
    private function dispatch(): void {
        cron::setup_user();
        $dispatcher = manager::get_scheduled_task(dispatch_meeting_notices::class);
        self::assertInstanceOf(dispatch_meeting_notices::class, $dispatcher);
        $dispatcher->execute();
    }

    /** Диспетчеризует квитанции и выполняет поставленные в очередь задачи. */
    private function dispatch_and_run(): void {
        $this->dispatch();
        $this->runAdhocTasks(deliver_meeting_notice::class);
    }

    /** @return array<int,deliver_meeting_notice> Поставленные Moodle задачи по ID квитанции. */
    private function queued_deliveries(): array {
        $queued = [];
        foreach (manager::get_adhoc_tasks(deliver_meeting_notice::class) as $task) {
            $data = (array) $task->get_custom_data();
            self::assertSame(['noticeid'], array_keys($data));
            self::assertIsInt($data['noticeid']);
            self::assertArrayNotHasKey($data['noticeid'], $queued);
            $queued[$data['noticeid']] = $task;
        }
        return $queued;
    }

    /** Подключает чистый корень пакетов к штатному менеджеру строк Moodle. */
    private function in_temporary_language_root(callable $callback): void {
        global $CFG;
        $root = make_request_directory();
        self::assertIsString($root);
        $originalroots = [$CFG->langotherroot, $CFG->langlocalroot];
        $CFG->langotherroot = $CFG->langlocalroot = $root;
        get_string_manager(true)->reset_caches(true);
        try {
            $callback($root);
        } finally {
            [$CFG->langotherroot, $CFG->langlocalroot] = $originalroots;
            get_string_manager(true)->reset_caches(true);
            remove_dir($root);
        }
    }

    /**
     * Регистрирует доступность и наследование языка без подстановки строк плагина.
     *
     * @param string $root Изолированный каталог пакетов Moodle.
     */
    private function install_language_configs(string $root): void {
        foreach (['ru' => 'en', 'ru_qa' => 'ru', 'de' => 'en'] as $language => $parent) {
            $directory = "{$root}/{$language}";
            self::assertTrue(mkdir($directory));
            $content = "<?php\n\$string['thislanguage'] = '{$language}';\n\$string['parentlanguage'] = '{$parent}';\n";
            self::assertSame(strlen($content), file_put_contents("{$directory}/langconfig.php", $content));
        }
        get_string_manager()->reset_caches(true);
        self::assertTrue(get_string_manager()->translation_exists('ru', true));
        self::assertSame('ru', get_parent_language('ru_qa'));
    }

    /** Получает действующую настройку из дерева администрирования Moodle. */
    private function language_setting(): configselect {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->setAdminUser();
        $settingspage = admin_get_root(true)->locate('modsettingsmoothlingua');
        self::assertInstanceOf(\core_admin\setting\settingpage\settingpage::class, $settingspage);
        $setting = $settingspage->settings->mod_smoothlinguameetingemaillanguage ?? null;
        self::assertInstanceOf(configselect::class, $setting);
        return $setting;
    }

    /** @return array<string,string> Условия штатного провайдера Moodle. */
    private function provider_conditions(): array {
        return ['component' => self::COMPONENT, 'eventtype' => self::PROVIDER];
    }
}
