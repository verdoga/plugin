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
use core\task\manager;
use core_admin\setting\setting\configexecutable;
use core_admin\setting\settingpage\settingpage;
use core_admin\setting\tree\category;
use core_admin\setting\tree\externalpage;
use mod_smoothlingua\task\process_import_piece;
use moodle_url;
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

    /** Увеличение страницы списка или поиска не вызывает чтение категории для каждой строки. */
    #[DataProvider('course_pages')]
    public function test_course_page_reads_do_not_grow_per_row(bool $listing): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->importer(['moodle/course:manageactivities' => 'allow']);
        $search = 'Audit target';
        $paths = $this->course_page_fixture($owner, $search);
        $pendingid = $this->job($owner, [
            'status' => 'awaitingchoice', 'pendingaction' => 'course', 'choiceversion' => 1,
            'draftitemid' => count($paths) + 1, 'coursetitle' => $search,
        ]);
        $this->setUser($owner);
        // Подготовка кэша Moodle изолирует повторные чтения категорий от загрузки контекстов.
        foreach (array_keys($paths) as $courseid) {
            $context = course::instance($courseid);
            $context->get_parent_contexts();
            self::assertTrue(has_capability('moodle/course:manageactivities', $context, $owner));
        }
        $read_page = $listing
            ? static fn(int $size): array => status_page::list($owner, 0, $size)['items']
            : static fn(int $size): array => status_page::get($pendingid, $owner, 0, $size, $search)['pending']['options'];

        $before = $DB->perf_get_reads();
        $first = $read_page(1);
        $firstreads = $DB->perf_get_reads() - $before;
        $before = $DB->perf_get_reads();
        $all = $read_page(count($paths));
        $allreads = $DB->perf_get_reads() - $before;

        self::assertCount(1, $first);
        $courseids = array_keys($paths);
        self::assertSame($listing ? array_reverse($courseids) : $courseids, array_column($all, 'courseid'));
        self::assertSame($all[0], $first[0]);
        if (!$listing) {
            self::assertSame($paths, array_column($all, 'categorypath', 'courseid'));
        }
        self::assertLessThanOrEqual($firstreads + 2, $allreads, 'Число чтений растёт с числом строк страницы.');
    }

    /** @return array<string, array{bool}> Каналы проекции списка курсов. */
    public static function course_pages(): array {
        return ['журнал' => [true], 'поиск цели' => [false]];
    }

    /**
     * Готовит страницы с общими предками и несколькими курсами на каждую категорию.
     *
     * @param int $owner Инициатор импорта.
     * @param string $search Общий фрагмент названия курса.
     * @return array<int, string> Идентификаторы курсов и ожидаемые пути категорий.
     */
    private function course_page_fixture(int $owner, string $search): array {
        $generator = self::getDataGenerator();
        $paths = [];
        $number = 0;
        for ($branch = 1; $branch <= 2; $branch++) {
            $parent = $generator->create_category(['name' => 'Parent ' . $branch]);
            for ($categorynumber = 1; $categorynumber <= 2; $categorynumber++) {
                $leaf = $generator->create_category(['parent' => $parent->id, 'name' => 'Leaf ' . $categorynumber]);
                for ($offset = 0; $offset < 4; $offset++) {
                    $number++;
                    $target = $generator->create_course([
                        'category' => $leaf->id, 'fullname' => "$search $number", 'visible' => 1,
                    ]);
                    $this->job($owner, ['courseid' => $target->id, 'draftitemid' => $number, 'timecreated' => 2]);
                    $paths[(int) $target->id] = $parent->name . ' / ' . $leaf->name;
                }
            }
        }
        return $paths;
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

    /** Завершение импорта снимает особый допуск автора к впоследствии скрытому курсу. */
    public function test_completed_import_does_not_disclose_renamed_hidden_course(): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');

        $owner = $this->importer(['moodle/course:manageactivities' => 'allow']);
        $target = self::getDataGenerator()->create_course(['fullname' => 'Imported title', 'visible' => 0]);
        $courseid = (int) $target->id;
        $id = $this->job($owner, [
            'courseid' => $courseid, 'createdcourse' => 1, 'coursetitle' => 'Package title',
        ]);
        $this->setUser($owner);
        self::assertFalse(has_capability('moodle/course:viewhiddencourses', course::instance($courseid)));
        $this->assert_course_summary($id, $owner, $courseid, $target->fullname);

        $this->setAdminUser();
        course_change_visibility($courseid, true);
        $DB->update_record('smoothlingua_import', [
            'id' => $id, 'phase' => 'cleaning', 'status' => 'done', 'terminaltarget' => 'done',
            'timefinished' => 41, 'timecleaned' => 41,
        ]);
        $this->setUser($owner);
        $this->assert_course_summary($id, $owner, $courseid, $target->fullname);

        $this->setAdminUser();
        update_course((object) ['id' => $courseid, 'fullname' => 'Restricted new title', 'visible' => 0]);
        $this->setUser($owner);
        $summary = $this->assert_course_summary($id, $owner, null, null);
        self::assertSame('done', $summary['status']);
        self::assertSame(['cleanup'], $summary['actions']);

        $role = self::getDataGenerator()->create_role(['moodle/course:viewhiddencourses' => 'allow']);
        role_assign($role, $owner, course::instance($courseid)->id);
        $this->assert_course_summary($id, $owner, $courseid, 'Restricted new title');
    }

    /**
     * Проверяет одинаковую видимость названия и ссылки в карточке и единственной строке списка.
     *
     * @param int $id Запись импорта.
     * @param int $owner Инициатор импорта.
     * @param int|null $courseid Видимый идентификатор курса.
     * @param string|null $title Видимое название курса.
     * @return array Сводка состояния задания.
     */
    private function assert_course_summary(int $id, int $owner, ?int $courseid, ?string $title): array {
        $summary = status_page::get($id, $owner)['summary'];
        self::assertSame($id, $summary['id']);
        self::assertSame($courseid, $summary['courseid']);
        self::assertSame($title, $summary['coursetitle']);
        self::assertSame([$summary], status_page::list($owner, 0, 25)['items']);
        return $summary;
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
        self::assertSame($status, $row['status']);
        self::assertSame($cleanupstate, $row['cleanupstate']);
        self::assertArrayNotHasKey('terminaltarget', $row);
        self::assertSame($actions, $row['actions']);
        self::assertSame($actions, $detail['actions']);
        unset($row['actions'], $detail['summary']['actions']);
        self::assertSame($row, $detail['summary']);
    }

    /** @return array<string, array{string, ?string, ?string, list<string>}> Ожидания для состояний журнала. */
    public static function job_states(): array {
        return [
            'queued' => ['queued', null, null, ['pause']],
            'running' => ['running', null, null, ['pause']],
            'ordinary retry' => ['retrying', 'failed', null, ['pause']],
            'waiting for a choice' => ['awaitingchoice', null, null, ['pause']],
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

    /** Открытие карточки и устаревшее подтверждение активной задачи не запускают очистку. */
    public function test_cleanup_requires_an_eligible_job_at_confirmation(): void {
        global $DB;

        $this->resetAfterTest();
        $owner = $this->importer();
        $id = $this->job($owner, ['status' => 'paused']);

        $this->setAdminUser();
        $admin = (int) get_admin()->id;
        self::assertContains('cleanup', status_page::get($id, $admin)['actions']);
        self::assertSame('paused', $DB->get_field('smoothlingua_import', 'status', ['id' => $id], MUST_EXIST));
        self::assertEmpty(manager::get_adhoc_tasks(process_import_piece::class));

        // Пока открыто подтверждение, владелец возобновил работу.
        $DB->set_field('smoothlingua_import', 'status', 'running', ['id' => $id]);
        $before = $DB->get_record('smoothlingua_import', ['id' => $id], '*', MUST_EXIST);
        self::assertSame('stale', workflow::request_cleanup($id, $admin));
        self::assertEquals($before, $DB->get_record('smoothlingua_import', ['id' => $id], '*', MUST_EXIST));
        self::assertEmpty(manager::get_adhoc_tasks(process_import_piece::class));
    }

    /** Принятое удаление завершённой записи ставит уборку журнала и сохраняет опубликованный курс. */
    public function test_confirmed_cleanup_keeps_the_report_until_history_is_purged(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->importer();
        $course = self::getDataGenerator()->create_course();
        $before = $DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST);
        $id = $this->job($owner, [
            'courseid' => $course->id, 'phase' => 'cleaning', 'status' => 'done',
            'terminaltarget' => 'done', 'timecleaned' => 8, 'timefinished' => 9,
        ]);
        $admin = (int) get_admin()->id;
        self::assertSame(['cleanup'], status_page::get($id, $admin)['actions']);
        self::assertSame('accepted', workflow::request_cleanup($id, $admin));
        $report = status_page::get($id, $admin);
        self::assertSame('purging', $report['summary']['status']);
        self::assertSame('requested', $report['summary']['cleanupstate']);
        self::assertSame([], $report['actions']);
        self::assertSame('stale', workflow::request_cleanup($id, $admin));
        self::assertEquals($before, $DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST));
        self::assertEmpty(manager::get_adhoc_tasks(process_import_piece::class));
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

        $admin = (int) get_admin()->id;
        $report = status_page::get($id, $admin);
        self::assertNull($report['pending']);
        self::assertSame(['pause'], $report['actions']);
        $this->setUser($owner);
        $brief = status_page::get($id, $owner)['pending'];
        self::assertSame('course', $brief['type']);
        self::assertSame(3, $brief['choiceversion']);
        self::assertEmpty($brief['options'] ?? []);
        $first = status_page::get($id, $owner, 0, 1, '')['pending'];
        self::assertSame('course', $first['type']);
        self::assertSame(3, $first['choiceversion']);
        self::assertSame([], $first['options']);
        self::assertSame((int) $hidden->id, $first['nextafterchoiceid']);
        $second = status_page::get($id, $owner, $first['nextafterchoiceid'], 1, '')['pending'];
        self::assertSame([(int) $visible->id], array_column($second['options'], 'courseid'));
        self::assertNull($second['nextafterchoiceid']);

        $DB->set_field('smoothlingua_import', 'status', 'paused', ['id' => $id]);
        self::assertNull(status_page::get($id, $owner)['pending']);
        $DB->update_record('smoothlingua_import', [
            'id' => $id, 'phase' => 'cleaning', 'status' => 'queued', 'terminaltarget' => 'purged',
        ]);
        self::assertNull(status_page::get($id, $owner)['pending']);
    }

    /** Подсказка использует точное имя, поиск допускает иные цели и не привязывает курс. */
    public function test_search_returns_current_course_properties_and_unmatched_targets(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = self::getDataGenerator();
        $owner = $this->importer(['moodle/course:manageactivities' => 'allow']);
        $category = $generator->create_category(['name' => 'Dialogue courses']);
        $target = $generator->create_course([
            'category' => $category->id, 'fullname' => 'Manifest title', 'shortname' => 'EXACT', 'visible' => 1,
        ]);
        $alternative = $generator->create_course([
            'category' => $category->id, 'fullname' => 'Different title', 'shortname' => 'ALT%_42',
            'format' => 'weeks', 'visible' => 1,
        ]);
        $id = $this->job($owner, [
            'status' => 'awaitingchoice', 'pendingaction' => 'course', 'choiceversion' => 3,
            'coursetitle' => $target->fullname,
        ]);
        $this->setUser($owner);
        $hint = status_page::get($id, $owner, 0, 25, '')['pending'];
        self::assertSame($target->fullname, $hint['defaultfullname']);
        self::assertSame('', $hint['coursesearch']);
        self::assertSame([(int) $target->id], array_column($hint['options'], 'courseid'));
        self::assertTrue($hint['options'][0]['exact']);

        $search = status_page::get($id, $owner, 0, 25, 'ALT%_')['pending'];
        self::assertSame('ALT%_', $search['coursesearch']);
        self::assertCount(1, $search['options']);
        $option = $search['options'][0];
        self::assertEqualsCanonicalizing(
            ['courseid', 'fullname', 'shortname', 'categorypath', 'visible', 'canchangevisibility', 'exact'],
            array_keys($option),
        );
        self::assertSame((int) $alternative->id, $option['courseid']);
        self::assertSame($alternative->fullname, $option['fullname']);
        self::assertSame($alternative->shortname, $option['shortname']);
        self::assertStringContainsString($category->name, $option['categorypath']);
        self::assertTrue($option['visible']);
        self::assertFalse($option['canchangevisibility']);
        self::assertFalse($option['exact']);
        self::assertNull($DB->get_field('smoothlingua_import', 'courseid', ['id' => $id], MUST_EXIST));
        self::assertEmpty(manager::get_adhoc_tasks(process_import_piece::class));
    }

    /** Видимость цели и право её изменения перепроверяются после показа варианта. */
    public function test_course_choice_rechecks_access_and_preserves_keep_on_duplicate(): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
        $owner = $this->importer(['moodle/course:manageactivities' => 'allow']);
        $target = self::getDataGenerator()->create_course(['fullname' => 'Target', 'visible' => 1]);
        $id = $this->job($owner, [
            'status' => 'awaitingchoice', 'pendingaction' => 'course', 'choiceversion' => 3,
            'coursetitle' => $target->fullname,
        ]);
        $choice = ['type' => 'course', 'courseid' => (int) $target->id, 'visible' => null];
        $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $id, 'sortindex' => 1, 'phase' => 'copyzip', 'status' => 'done',
            'cursorstate' => 'multifill-v1', 'timemodified' => 2,
        ]);
        $this->setUser($owner);
        $pending = status_page::get($id, $owner, 0, 25, '')['pending'];
        self::assertSame([(int) $target->id], array_column($pending['options'], 'courseid'));

        $this->setAdminUser();
        course_change_visibility((int) $target->id, false);
        $this->setUser($owner);
        self::assertEmpty(status_page::get($id, $owner, 0, 25, '')['pending']['options']);
        self::assertSame('stale', choices::submit($id, $owner, $pending['choiceversion'], $choice));
        self::assertNull($DB->get_field('smoothlingua_import', 'courseid', ['id' => $id], MUST_EXIST));
        self::assertEmpty(manager::get_adhoc_tasks(process_import_piece::class));

        $role = self::getDataGenerator()->create_role(['moodle/course:viewhiddencourses' => 'allow']);
        role_assign($role, $owner, course::instance((int) $target->id)->id);
        $option = status_page::get($id, $owner, 0, 25, '')['pending']['options'][0];
        self::assertFalse($option['visible']);
        self::assertFalse($option['canchangevisibility']);
        $spoofed = array_replace($choice, ['visible' => true]);
        self::assertSame('stale', choices::submit($id, $owner, $pending['choiceversion'], $spoofed));
        self::assertSame('accepted', choices::submit($id, $owner, $pending['choiceversion'], $choice));
        self::assertSame('duplicate', choices::submit($id, $owner, $pending['choiceversion'], $choice));
        $job = $DB->get_record('smoothlingua_import', ['id' => $id], '*', MUST_EXIST);
        self::assertSame((int) $target->id, (int) $job->courseid);
        self::assertNull($job->coursevisible);
        self::assertCount(1, manager::get_adhoc_tasks(process_import_piece::class));
    }

    /** Администратору доступны отчёт и управление чужой задачей. Решение принимает инициатор. */
    public function test_admin_cannot_confirm_another_users_target(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->importer();
        $target = self::getDataGenerator()->create_course();
        $id = $this->job($owner, ['status' => 'awaitingchoice', 'pendingaction' => 'course', 'choiceversion' => 3]);
        $admin = (int) get_admin()->id;
        $report = status_page::get($id, $admin);
        self::assertSame(['pause'], $report['actions']);
        self::assertNull($report['pending']);
        $before = $DB->get_record('smoothlingua_import', ['id' => $id], '*', MUST_EXIST);

        try {
            choices::submit($id, $admin, 3, ['type' => 'course', 'courseid' => (int) $target->id, 'visible' => null]);
            self::fail('Ожидался отказ для администратора, не запускавшего импорт.');
        } catch (moodle_exception $error) {
            self::assertSame('nopermissions', $error->errorcode);
        }
        self::assertEquals($before, $DB->get_record('smoothlingua_import', ['id' => $id], '*', MUST_EXIST));
        self::assertEmpty(manager::get_adhoc_tasks(process_import_piece::class));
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
        $pending = status_page::get($id, $owner)['pending'];
        self::assertSame($type, $pending['type']);
        self::assertSame(3, $pending['choiceversion']);
        self::assertContains($choice['sectionid'], array_column($pending['options'], 'id'));

        $DB->set_field($table, 'visible', 0, ['id' => $hiddenid]);
        rebuild_course_cache((int) $course->id, true);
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
        self::assertEqualsCanonicalizing(
            ['modsmoothlinguaimports', 'modsmoothlinguaimportnew', 'modsmoothlinguareviewoverview', 'modsettingsmoothlingua'],
            array_column($plugin->get_children(), 'name'),
        );
        $this->assert_import_pages($plugin);

        $settings = $plugin->locate('modsettingsmoothlingua');
        self::assertInstanceOf(settingpage::class, $settings);
        self::assertSame(get_string('settings'), $settings->visiblename);
        self::assertSame('modsettingsmoothlingua', $settings->get_settings_page_url()->get_param('section'));
        self::assertInstanceOf(configexecutable::class, $settings->settings->mod_smoothlinguaffprobepath);
    }

    /** Проверяет зарегистрированные адреса и пересечение двух системных полномочий. */
    private function assert_import_pages(category $plugin): void {
        $actors = [
            [null, true],
            [$this->importer(), true],
            [(int) self::getDataGenerator()->create_user()->id, false],
        ];
        foreach (self::single_capabilities() as [$capability]) {
            $userid = (int) self::getDataGenerator()->create_user()->id;
            $role = self::getDataGenerator()->create_role([$capability => 'allow']);
            role_assign($role, $userid, system::instance()->id);
            $actors[] = [$userid, false];
        }
        foreach ([
            'modsmoothlinguaimports' => ['/mod/smoothlingua/imports.php', 'importtasks'],
            'modsmoothlinguaimportnew' => ['/mod/smoothlingua/import.php', 'importnewcourse'],
        ] as $section => [$path, $label]) {
            $page = $plugin->locate($section);
            self::assertInstanceOf(externalpage::class, $page);
            self::assertSame(get_string($label, 'mod_smoothlingua'), $page->visiblename);
            self::assertSame((new moodle_url($path))->out(false), $page->get_settings_page_url()->out(false));
            foreach ($actors as [$userid, $allowed]) {
                $this->setUser($userid ?? get_admin());
                self::assertSame($allowed, $page->check_access(), $section . ', userid=' . ($userid ?? 'admin'));
            }
        }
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
