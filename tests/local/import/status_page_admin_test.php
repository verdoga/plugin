<?php
// This file is part of Moodle - http://moodle.org/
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

namespace mod_smoothlingua\local\import;

use advanced_testcase;
use core\context\course;
use core\context\module;
use core\context\system;
use core\exception\moodle_exception;
use core\exception\required_capability_exception;
use core_admin\setting\setting\configexecutable;
use core_admin\setting\settingpage\settingpage;
use core_admin\setting\tree\category;
use mod_smoothlingua\form\choice_form;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Проверяет административный журнал, варианты отчёта и регистрацию страницы настроек.
 *
 * @package mod_smoothlingua
 * @category test
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(status_page::class)]
#[UsesClass(workflow::class)]
final class status_page_admin_test extends advanced_testcase {
    /** Список и счётчик используют права владельца, а равные даты упорядочиваются по идентификатору. */
    public function test_list_filters_and_paginates_in_stable_order(): void {
        $this->resetAfterTest();
        $owner = $this->importer();
        $other = $this->importer();
        $tied = $this->job($owner, ['timecreated' => 20]);
        $older = $this->job($owner, ['draftitemid' => 2, 'timecreated' => 10]);
        $newest = $this->job($owner, ['draftitemid' => 3, 'timecreated' => 20]);
        $foreign = $this->job($other, ['timecreated' => 30]);

        $this->setUser($owner);
        $first = status_page::list($owner, -1, 2);
        self::assertSame(0, $first['page']);
        self::assertSame(3, $first['total']);
        self::assertSame([$newest, $tied], array_column($first['items'], 'id'));
        $second = status_page::list($owner, 1, 2);
        self::assertSame(3, $second['total']);
        self::assertSame([$older], array_column($second['items'], 'id'));
        self::assertSame(25, status_page::list($owner, 0, 0)['perpage']);
        self::assertSame(
            ['items' => [], 'total' => 3, 'page' => PHP_INT_MAX, 'perpage' => 100],
            status_page::list($owner, PHP_INT_MAX, PHP_INT_MAX),
        );

        $this->setAdminUser();
        $all = status_page::list((int) get_admin()->id, 0, 25);
        self::assertSame(4, $all['total']);
        self::assertSame([$foreign, $newest, $tied, $older], array_column($all['items'], 'id'));
    }

    /**
     * Владение заданием не даёт доступа к списку с одним системным правом.
     *
     * @param string $capability Единственное назначенное право.
     */
    #[DataProvider('single_capabilities')]
    public function test_list_requires_both_system_capabilities(string $capability): void {
        $this->resetAfterTest();
        $user = self::getDataGenerator()->create_user();
        $userid = (int) $user->id;
        $role = self::getDataGenerator()->create_role([$capability => 'allow']);
        role_assign($role, $userid, system::instance()->id);
        $this->job($userid);
        $this->setUser($userid);

        $this->expectException(required_capability_exception::class);
        status_page::list($userid, 0, 25);
    }

    /** @return array<string, array{string}> Права, которые проверяются независимо. */
    public static function single_capabilities(): array {
        return [
            'site configuration only' => ['moodle/site:config'],
            'package import only' => ['mod/smoothlingua:import'],
        ];
    }

    /** Карточка одинаково отвечает на запрос чужой и отсутствующей записи. */
    public function test_foreign_and_missing_reports_return_the_same_permission_error(): void {
        $this->resetAfterTest();
        $owner = $this->importer();
        $other = $this->importer();
        $jobid = $this->job($owner);

        $this->setUser($owner);
        self::assertSame($jobid, status_page::get($jobid, $owner)['summary']['id']);
        $this->setAdminUser();
        self::assertSame($jobid, status_page::get($jobid, (int) get_admin()->id)['summary']['id']);

        $this->setUser($other);
        $messages = [];
        foreach ([$jobid, $jobid + 1] as $id) {
            try {
                status_page::get($id, $other);
                self::fail('Импортёр получил недоступный отчёт.');
            } catch (moodle_exception $error) {
                self::assertSame('nopermissions', $error->errorcode);
                $messages[] = $error->getMessage();
            }
        }
        self::assertSame($messages[0], $messages[1]);
    }

    /**
     * Сводка и карточка одинаково показывают состояние уборки и разрешённые действия.
     *
     * @param string $status Состояние строки журнала.
     * @param string|null $target Внутренняя конечная цель.
     * @param string|null $cleanupstate Видимое состояние необратимой уборки.
     * @param list<string> $actions Действия в установленном порядке.
     */
    #[DataProvider('job_states')]
    public function test_projects_cleanup_status_and_report_actions(
        string $status,
        ?string $target,
        ?string $cleanupstate,
        array $actions,
    ): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $userid = (int) get_admin()->id;
        $id = $this->job($userid, ['status' => $status, 'terminaltarget' => $target]);

        $detail = status_page::get($id, $userid);
        $row = status_page::list($userid, 0, 25)['items'][0];
        self::assertSame($row, $detail['summary']);
        self::assertSame($status, $row['status']);
        self::assertSame($cleanupstate, $row['cleanupstate']);
        self::assertArrayNotHasKey('terminaltarget', $row);
        self::assertArrayNotHasKey('actions', $row);
        self::assertSame($actions, $detail['actions']);
    }

    /** @return array<string, array{string, ?string, ?string, list<string>}> Ожидания для состояний журнала. */
    public static function job_states(): array {
        return [
            'queued' => ['queued', null, null, ['pause', 'cleanup']],
            'running' => ['running', null, null, ['pause', 'cleanup']],
            'ordinary retry' => ['retrying', 'failed', null, ['pause', 'cleanup']],
            'waiting for a choice' => ['awaitingchoice', null, null, ['pause', 'cleanup']],
            'paused' => ['paused', null, null, ['resume', 'cleanup']],
            'completed' => ['done', 'done', null, ['cleanup']],
            'failed' => ['failed', 'failed', null, ['cleanup']],
            'ordinary cleanup blocked' => ['cleanupblocked', 'failed', 'blocked', ['cleanup']],
            'permanent cleanup queued' => ['queued', 'purged', 'requested', []],
            'permanent cleanup running' => ['running', 'purged', 'requested', []],
            'permanent cleanup retrying' => ['retrying', 'purged', 'requested', []],
            'permanent history purge' => ['purging', 'purged', 'requested', []],
            'permanent cleanup blocked' => ['cleanupblocked', 'purged', 'blocked', ['cleanup']],
        ];
    }

    /** Инициатор может продолжить поиск после скрытого курса, пока выбор доступен. */
    public function test_pending_options_advance_past_a_hidden_course_for_owner_only(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->importer(['moodle/course:manageactivities' => 'allow']);
        $title = 'Matching courses';
        $course = ['fullname' => $title, 'format' => 'topics'];
        $hidden = self::getDataGenerator()->create_course($course + ['visible' => 0]);
        $visible = self::getDataGenerator()->create_course($course + ['visible' => 1]);
        $id = $this->job($owner, [
            'phase' => 'planning',
            'status' => 'awaitingchoice',
            'pendingaction' => 'course',
            'choiceversion' => 3,
            'coursetitle' => $title,
        ]);

        self::assertNull(status_page::get($id, (int) get_admin()->id)['pending']);
        $this->setUser($owner);
        $first = status_page::get($id, $owner, 0, 1)['pending'];
        self::assertSame('course', $first['type']);
        self::assertSame(3, $first['choiceversion']);
        self::assertSame([], $first['options']);
        self::assertSame((int) $hidden->id, $first['nextafterchoiceid']);
        $second = status_page::get($id, $owner, $first['nextafterchoiceid'], 1)['pending'];
        self::assertSame([(int) $visible->id], array_column($second['options'], 'id'));
        self::assertNull($second['nextafterchoiceid']);

        $DB->set_field('smoothlingua_import', 'status', 'paused', ['id' => $id]);
        self::assertNull(status_page::get($id, $owner)['pending']);
        $DB->update_record('smoothlingua_import', [
            'id' => $id, 'phase' => 'cleaning', 'status' => 'queued', 'terminaltarget' => 'purged',
        ]);
        self::assertNull(status_page::get($id, $owner)['pending']);
    }

    /** @return array<string,array{string}> Нативные объекты, от которых зависит видимость цели. */
    public static function hidden_section_choices(): array {
        return [
            'обычный раздел' => ['root'],
            'делегированный раздел' => ['delegated'],
            'родитель подраздела' => ['parent'],
            'CM подраздела' => ['cm'],
        ];
    }

    /** Скрытие после показа формы не создаёт привязку и не ставит продолжение. */
    #[DataProvider('hidden_section_choices')]
    public function test_section_choice_rechecks_visibility(string $target): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = self::getDataGenerator();
        $owner = $this->importer(['moodle/course:manageactivities' => 'allow']);
        $course = $generator->create_course(['format' => 'topics', 'numsections' => 1]);
        $parent = get_fast_modinfo($course)->get_section_info(1, MUST_EXIST);
        $type = $target === 'root' ? 'root' : 'scope';
        $id = $this->job($owner, [
            'status' => 'awaitingchoice', 'courseid' => $course->id, 'pendingaction' => $type, 'choiceversion' => 3,
        ]);
        $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $id, 'sortindex' => 1, 'phase' => 'copyzip', 'status' => 'done',
            'cursorstate' => 'multifill-v1', 'timemodified' => 2,
        ]);
        $root = ['importid' => $id, 'kind' => 'root', 'sortindex' => 0, 'status' => 'pending'];
        $choice = ['type' => $type, 'sectionid' => (int) $parent->id];
        $context = course::instance((int) $course->id);
        $capability = 'moodle/course:viewhiddensections';
        $table = 'course_sections';
        $hiddenid = (int) $parent->id;
        if ($type === 'root') {
            $scopeid = (int) $DB->insert_record('smoothlingua_imp_scope', $root);
        } else {
            $parentid = $DB->insert_record('smoothlingua_imp_scope', [
                'sectionid' => $parent->id, 'status' => 'resolved',
            ] + $root);
            $subsection = $generator->create_module('subsection', ['course' => $course->id, 'section' => 1, 'name' => 'Dialogue']);
            $choice['sectionid'] = (int) $DB->get_field('course_sections', 'id', [
                'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $subsection->id,
            ], MUST_EXIST);
            $scopeid = (int) $DB->insert_record('smoothlingua_imp_scope', [
                'importid' => $id, 'kind' => 'section', 'parentid' => $parentid, 'sortindex' => 1,
                'title' => 'Dialogue', 'status' => 'pending',
            ]);
            $choice['planscopeid'] = $scopeid;
            if ($target === 'delegated') {
                $hiddenid = $choice['sectionid'];
            } else if ($target === 'cm') {
                $hiddenid = (int) $subsection->cmid;
                $context = module::instance($hiddenid);
                $capability = 'moodle/course:viewhiddenactivities';
                $table = 'course_modules';
            }
        }
        $DB->set_field('smoothlingua_import', 'choicescopeid', $scopeid, ['id' => $id]);
        $this->setUser($owner);
        self::assertContains($choice['sectionid'], array_column(status_page::get($id, $owner)['pending']['options'], 'id'));

        $DB->set_field($table, 'visible', 0, ['id' => $hiddenid]);
        self::assertNotContains($choice['sectionid'], array_column(status_page::get($id, $owner)['pending']['options'], 'id'));
        self::assertSame('stale', choices::submit($id, $owner, 3, $choice));
        self::assertNull($DB->get_field('smoothlingua_imp_scope', 'sectionid', ['id' => $scopeid], MUST_EXIST));
        self::assertNull($DB->get_field('smoothlingua_import', 'activepieceid', ['id' => $id], MUST_EXIST));
        self::assertCount(1, $DB->get_records('smoothlingua_imp_piece', ['importid' => $id]));

        $role = $generator->create_role([$capability => 'allow']);
        role_assign($role, $owner, $context->id);
        self::assertContains($choice['sectionid'], array_column(status_page::get($id, $owner)['pending']['options'], 'id'));
        self::assertSame('accepted', choices::submit($id, $owner, 3, $choice));
        $selected = $DB->get_field('smoothlingua_imp_scope', 'sectionid', ['id' => $scopeid], MUST_EXIST);
        self::assertEquals($choice['sectionid'], $selected);
    }

    /** В скрытой категории форма оставляет возможность создать только скрытый курс. */
    public function test_category_visibility_controls_creation_form(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = (int) get_admin()->id;
        $generator = self::getDataGenerator();
        $hidden = $generator->create_category(['visible' => 0]);
        $visible = $generator->create_category(['visible' => 1]);
        $id = $this->job($owner, ['status' => 'awaitingchoice', 'pendingaction' => 'createcourse', 'choiceversion' => 1]);
        $url = new \moodle_url('/mod/smoothlingua/imports.php');
        $hiddenpage = status_page::get($id, $owner, (int) $hidden->id - 1, 1)['pending'];
        $visiblepage = status_page::get($id, $owner, (int) $hidden->id, 1)['pending'];
        self::assertSame([(int) $hidden->id => false], array_column($hiddenpage['options'], 'categoryvisible', 'id'));
        self::assertSame([(int) $visible->id => true], array_column($visiblepage['options'], 'categoryvisible', 'id'));
        $hiddenform = new choice_form($url, $hiddenpage + ['importid' => $id]);
        $visibleform = new choice_form($url, $visiblepage + ['importid' => $id]);
        self::assertMatchesRegularExpression('/<input[^>]*name="visible"[^>]*type="hidden"/', $hiddenform->render());
        self::assertMatchesRegularExpression('/<select[^>]*name="visible"/', $visibleform->render());
    }

    /** Последняя ошибка уборки видна в заблокированной карточке и без указателя на порцию. */
    public function test_blocked_cleanup_reports_failed_piece_without_an_active_pointer(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $userid = (int) get_admin()->id;
        $id = $this->job($userid, [
            'phase' => 'cleaning',
            'status' => 'cleanupblocked',
            'terminaltarget' => 'purged',
            'errorcode' => 'badzip',
        ]);
        $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $id,
            'sortindex' => 1,
            'phase' => 'cleanspool',
            'status' => 'failed',
            'errorcode' => 'importretryexhausted',
            'errorparams' => '{"operation":"cleanspool","entryname":"/private/spool","reason":"budget"}',
            'timemodified' => 2,
        ]);

        $detail = status_page::get($id, $userid);
        self::assertSame('badzip', $detail['diagnostic']['code']);
        self::assertSame('importretryexhausted', $detail['cleanupdiagnostic']['code']);
        self::assertSame('cleanspool', $detail['cleanupdiagnostic']['params']['operation']);
        self::assertNull($detail['cleanupdiagnostic']['params']['entryname']);
    }

    /** Moodle регистрирует страницы импорта, обзора и настроек в существующей категории. */
    public function test_admin_tree_uses_the_core_settings_title_for_the_existing_section(): void {
        global $CFG;

        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->libdir . '/adminlib.php');

        $root = admin_get_root(true, true);
        $plugin = $root->locate('modsmoothlingua');
        self::assertInstanceOf(category::class, $plugin);
        self::assertSame(get_string('pluginname', 'mod_smoothlingua'), $plugin->visiblename);
        self::assertSame(
            ['modsmoothlinguaimports', 'modsmoothlinguareviewoverview', 'modsettingsmoothlingua'],
            array_column($plugin->get_children(), 'name'),
        );

        $settings = $plugin->locate('modsettingsmoothlingua');
        self::assertInstanceOf(settingpage::class, $settings);
        self::assertSame(get_string('settings'), $settings->visiblename);
        self::assertSame('modsettingsmoothlingua', $settings->get_settings_page_url()->get_param('section'));
        self::assertInstanceOf(configexecutable::class, $settings->settings->mod_smoothlinguaffprobepath);
    }

    /**
     * Создаёт делегированного импортёра с системной ролью.
     *
     * @param array<string, string> $capabilities Дополнительные права для варианта выбора.
     * @return int Идентификатор пользователя.
     */
    private function importer(array $capabilities = []): int {
        $generator = self::getDataGenerator();
        $user = $generator->create_user();
        $role = $generator->create_role($capabilities + [
            'moodle/site:config' => 'allow',
            'mod/smoothlingua:import' => 'allow',
        ]);
        role_assign($role, (int) $user->id, system::instance()->id);
        return (int) $user->id;
    }

    /**
     * Сохраняет строку журнала для проверки административного чтения.
     *
     * @param int $userid Инициатор импорта.
     * @param array<string, int|string|null> $fields Значения состояния или даты для сценария.
     * @return int Идентификатор строки.
     */
    private function job(int $userid, array $fields = []): int {
        global $DB;

        return (int) $DB->insert_record('smoothlingua_import', $fields + [
            'userid' => $userid,
            'zipname' => 'package.zip',
            'zipbytes' => 1,
            'phase' => 'planning',
            'status' => 'queued',
            'timecreated' => 1,
            'timemodified' => 40,
            'draftitemid' => 1,
        ]);
    }
}
