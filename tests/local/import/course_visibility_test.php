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
 * Интеграционные проверки видимости целевого курса при импорте.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\import;

use advanced_testcase;
use core\context\course;
use core\context\system;
use core\context\user;
use core\event\course_updated;
use core\exception\invalid_parameter_exception;
use core\task\show_started_courses_task;
use core_course\hook\after_course_updated;
use moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use ZipArchive;

/** Проверяет сохранение решения о видимости и его применение в рабочей порции. */
#[CoversClass(choices::class)]
#[CoversClass(finalization::class)]
#[CoversClass(worker::class)]
final class course_visibility_test extends advanced_testcase {
    /** @var string Заявленное полное имя курса в архиве. */
    private const string COURSE = 'Import visibility';

    /** Даёт рабочим порциям реально фиксировать и откатывать свои транзакции. */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
    }

    /** @return array<string, array{bool}> Итоговые варианты для нового курса. */
    public static function new_visibility_provider(): array {
        return ['показать' => [true], 'скрыть' => [false]];
    }

    /** Новый курс скрыт до финальной порции при любом принятом решении. */
    #[DataProvider('new_visibility_provider')]
    public function test_new_course_applies_visibility_at_finish(bool $show): void {
        [$jobid, $courseid] = $this->create_hidden_course($show);
        $student = $this->enrol_student($courseid);
        $this->assert_visibility($courseid, 0, 0);
        self::assertFalse(can_access_course(get_course($courseid), $student));

        $finish = $this->reach($jobid, 'finish');
        $this->assert_visibility($courseid, 0, 0);
        self::assertFalse(can_access_course(get_course($courseid), $student));
        $events = $this->redirectEvents();
        $this->run_piece($finish);
        $this->assert_done($jobid);
        $this->assert_visibility($courseid, (int) $show, (int) $show);
        self::assertSame($show, can_access_course(get_course($courseid), $student));

        $this->run_piece($finish);
        $this->assert_done($jobid);
        self::assertCount((int) $show, $this->course_updates($events->get_events(), $courseid));
    }

    /** Пауза и задача Moodle для начавшихся курсов сохраняют скрытым незавершённый импорт. */
    public function test_paused_new_course_stays_hidden(): void {
        global $DB;

        [$jobid, $courseid] = $this->create_hidden_course(true);
        $piece = $this->active_piece($this->job($jobid));
        $userid = (int) get_admin()->id;
        self::assertSame('accepted', workflow::pause($jobid, $userid));
        $this->run_piece($piece);
        ob_start();
        try {
            (new show_started_courses_task())->execute();
        } finally {
            ob_end_clean();
        }

        $job = $this->job($jobid);
        self::assertSame('paused', $job->status);
        self::assertEquals(1, $job->coursevisible);
        self::assertEquals(0, $DB->get_field('course', 'startdate', ['id' => $courseid], MUST_EXIST));
        $this->assert_visibility($courseid, 0, 0);

        self::assertSame('accepted', workflow::resume($jobid, $userid));
        $this->run_piece($this->reach($jobid, 'finish'));
        $this->assert_done($jobid);
        $this->assert_visibility($courseid, 1, 1);
    }

    /** Сохранённый keep учитывает ручное изменение, внесённое после подтверждения. */
    #[DataProvider('existing_visibility_provider')]
    public function test_keep_preserves_live_visibility_without_course_update(int $initial): void {
        $courseid = $this->existing_course($initial);
        $userid = (int) get_admin()->id;
        $jobid = $this->await_course_choice($userid);
        $version = (int) $this->job($jobid)->choiceversion;
        $targetchoice = ['type' => 'course', 'courseid' => $courseid];
        $waiting = $this->job($jobid);
        foreach ([$targetchoice, $targetchoice + ['visible' => 'show']] as $invalid) {
            try {
                choices::submit($jobid, $userid, $version, $invalid);
                self::fail('Ответ без канонического значения видимости должен быть отклонён.');
            } catch (invalid_parameter_exception) {
                self::assertEquals($waiting, $this->job($jobid));
            }
        }

        $choice = $targetchoice + ['visible' => null];
        self::assertSame('accepted', choices::submit($jobid, $userid, $version, $choice));
        $accepted = $this->job($jobid);
        self::assertEquals($courseid, $accepted->courseid);
        self::assertNull($accepted->coursevisible);
        self::assertSame('duplicate', choices::submit($jobid, $userid, $version, $choice));
        self::assertSame('stale', choices::submit($jobid, $userid, $version, array_replace($choice, ['visible' => true])));
        self::assertEquals($accepted, $this->job($jobid));

        $finish = $this->reach($jobid, 'finish');
        $manual = 1 - $initial;
        course_change_visibility($courseid, (bool) $manual);
        $events = $this->redirectEvents();
        $this->run_piece($finish);
        $this->assert_done($jobid);
        $this->assert_visibility($courseid, $manual, $manual);
        self::assertSame([], $this->course_updates($events->get_events(), $courseid));
    }

    /** @return array<string, array{int}> Начальные состояния для явного переключения. */
    public static function existing_visibility_provider(): array {
        return ['показ скрытого курса' => [0], 'скрытие видимого курса' => [1]];
    }

    /** Явное решение меняет живую видимость существующего курса лишь при завершении. */
    #[DataProvider('existing_visibility_provider')]
    public function test_existing_course_changes_visibility_at_finish(int $initial): void {
        $courseid = $this->existing_course($initial);
        $student = $this->enrol_student($courseid);
        $desired = 1 - $initial;
        $jobid = $this->choose_existing($courseid, (int) get_admin()->id, (bool) $desired);

        $finish = $this->reach($jobid, 'finish');
        $this->assert_visibility($courseid, $initial, $initial);
        self::assertSame((bool) $initial, can_access_course(get_course($courseid), $student));
        $this->run_piece($finish);
        $this->assert_done($jobid);
        $this->assert_visibility($courseid, $desired, $desired);
        self::assertSame((bool) $desired, can_access_course(get_course($courseid), $student));
    }

    /** Без права переключать видимость сервер принимает keep при сохранённом доступе к курсу. */
    public function test_choice_rejects_disallowed_visibility_but_accepts_keep(): void {
        $courseid = $this->existing_course(1);
        [$userid] = $this->delegated_importer();
        $jobid = $this->await_course_choice($userid);
        $waiting = $this->job($jobid);
        $version = (int) $waiting->choiceversion;
        $choice = ['type' => 'course', 'courseid' => $courseid];
        foreach ([false, true] as $visible) {
            $result = choices::submit($jobid, $userid, $version, $choice + ['visible' => $visible]);
            self::assertContains($result, ['rejected', 'stale']);
            self::assertEquals($waiting, $this->job($jobid));
        }

        self::assertSame('accepted', choices::submit($jobid, $userid, $version, $choice + ['visible' => null]));
        self::assertNull($this->job($jobid)->coursevisible);
        $this->run_piece($this->reach($jobid, 'finish'));
        $this->assert_done($jobid);
        $this->assert_visibility($courseid, 1, 1);
    }

    /** Финальный worker проверяет право инициатора, даже если порция запущена администратором. */
    public function test_finish_uses_current_visibility_capability_of_initiator(): void {
        global $DB;

        $courseid = $this->existing_course(1);
        [$userid, $roleid] = $this->delegated_importer();
        $context = course::instance($courseid);
        assign_capability('moodle/course:visibility', CAP_ALLOW, $roleid, $context->id);
        self::assertTrue(has_capability('moodle/course:visibility', $context, $userid));
        $jobid = $this->choose_existing($courseid, $userid, false);
        $finish = $this->reach($jobid, 'finish');
        $published = $DB->get_records('smoothlingua_lesson', ['courseid' => $courseid], 'id', 'id,currentcontentid');
        self::assertCount(1, $published);
        self::assertGreaterThan(0, (int) reset($published)->currentcontentid);

        $this->setAdminUser();
        unassign_capability('moodle/course:visibility', $roleid, $context->id);
        self::assertFalse(has_capability('moodle/course:visibility', $context, $userid));
        $this->run_piece($finish);
        $failed = $this->job($jobid);
        self::assertSame('failed', $failed->status);
        self::assertSame('importpermissiondenied', $failed->errorcode);
        self::assertGreaterThan(0, (int) $failed->timecleaned);
        $this->assert_visibility($courseid, 1, 1);
        self::assertEquals(
            $published,
            $DB->get_records('smoothlingua_lesson', ['courseid' => $courseid], 'id', 'id,currentcontentid'),
        );
    }

    /** Явное скрытие сбрасывает видимость, которую Moodle восстановит при показе категории. */
    public function test_explicit_hide_clears_visibleold_in_hidden_category(): void {
        $category = $this->getDataGenerator()->create_category();
        $courseid = $this->existing_course(1, (int) $category->id);
        $jobid = $this->choose_existing($courseid, (int) get_admin()->id, false);
        $finish = $this->reach($jobid, 'finish');

        \core_course_category::get($category->id)->hide();
        $this->assert_visibility($courseid, 0, 1);
        $this->run_piece($finish);
        $this->assert_done($jobid);
        $this->assert_visibility($courseid, 0, 0);
        \core_course_category::get($category->id)->show();
        $this->assert_visibility($courseid, 0, 0);
    }

    /** След внешнего показа нового курса обнаруживается даже после скрытия категории. */
    public function test_new_course_rejects_external_visibility_recorded_in_visibleold(): void {
        [$jobid, $courseid] = $this->create_hidden_course(false);
        $finish = $this->reach($jobid, 'finish');
        course_change_visibility($courseid, true);
        \core_course_category::get((int) get_course($courseid)->category)->hide();
        $this->assert_visibility($courseid, 0, 1);

        $this->run_piece($finish);
        $job = $this->job($jobid);
        self::assertSame('failed', $job->status);
        self::assertSame('coursevisibilitychanged', $job->errorcode);
        $this->assert_visibility($courseid, 0, 1);
    }

    /** Сбой после нативной записи откатывает оба поля и сохраняет право повтора той же порции. */
    public function test_visibility_and_done_commit_together_after_retry(): void {
        global $DB;

        [$jobid, $courseid] = $this->create_hidden_course(true);
        $finish = $this->reach($jobid, 'finish');
        $observations = [];
        $this->redirectHook(after_course_updated::class, function () use ($DB, $courseid, &$observations): void {
            $observations[] = [$DB->is_transaction_started(), $this->visibility($courseid)];
            if (count($observations) === 1) {
                throw new moodle_exception('importio', 'mod_smoothlingua');
            }
        });

        try {
            $this->run_piece($finish);
        } catch (moodle_exception $exception) {
            self::assertSame('importio', $exception->errorcode);
        }
        self::assertSame([[true, [1, 1]]], $observations);
        $this->assert_visibility($courseid, 0, 0);
        $retry = $this->job($jobid);
        self::assertNotSame('done', $retry->status);
        self::assertEquals($finish->id, $retry->activepieceid);
        $this->run_piece($this->active_piece($retry));
        self::assertSame([[true, [1, 1]], [true, [1, 1]]], $observations);
        $this->assert_done($jobid);
        $this->assert_visibility($courseid, 1, 1);
    }

    /** @return array{int,int} Задание и его новый курс, созданный штатной порцией. */
    private function create_hidden_course(bool $show): array {
        $userid = (int) get_admin()->id;
        $category = $this->getDataGenerator()->create_category();
        $jobid = $this->await_course_choice($userid);
        $choice = [
            'type' => 'createcourse',
            'categoryid' => (int) $category->id,
            'fullname' => self::COURSE,
            'shortname' => 'visibility-package',
            'visible' => $show,
            'summaryeditor' => ['text' => '', 'format' => (int) FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()],
        ];
        $version = (int) $this->job($jobid)->choiceversion;
        self::assertSame('accepted', choices::submit($jobid, $userid, $version, $choice));
        $accepted = $this->job($jobid);
        self::assertNull($accepted->courseid);
        self::assertSame((string) (int) $show, (string) $accepted->coursevisible);

        $this->run_piece($this->reach($jobid, 'createcourse'));
        $created = $this->job($jobid);
        self::assertEquals(1, $created->createdcourse);
        self::assertGreaterThan(0, (int) $created->courseid);
        self::assertSame((string) (int) $show, (string) $created->coursevisible);
        return [$jobid, (int) $created->courseid];
    }

    /** Создаёт существующий курс с однозначным местом для единственного юнита. */
    private function existing_course(int $visible, ?int $categoryid = null): int {
        global $DB;

        $generator = $this->getDataGenerator();
        $fields = ['format' => 'topics', 'visible' => $visible];
        if ($categoryid !== null) {
            $fields['category'] = $categoryid;
        }
        $courseid = (int) $generator->create_course($fields)->id;
        $section = $generator->create_course_section(['course' => $courseid, 'section' => 1]);
        $DB->set_field('course_sections', 'name', 'Unit', ['id' => $section->id]);
        return $courseid;
    }

    /** Подтверждает конкретную существующую цель с явным решением о видимости. */
    private function choose_existing(int $courseid, int $userid, bool $show): int {
        $jobid = $this->await_course_choice($userid);
        $choice = ['type' => 'course', 'courseid' => $courseid, 'visible' => $show];
        $version = (int) $this->job($jobid)->choiceversion;
        self::assertSame('accepted', choices::submit($jobid, $userid, $version, $choice));
        $accepted = $this->job($jobid);
        self::assertEquals($courseid, $accepted->courseid);
        self::assertSame((string) (int) $show, (string) $accepted->coursevisible);
        return $jobid;
    }

    /** Ставит в очередь настоящий ZIP из пользовательской черновой области и доходит до выбора. */
    private function await_course_choice(int $userid): int {
        $this->setUser($userid);
        $filename = 'visibility.zip';
        $archivepath = make_request_directory() . '/' . $filename;
        $this->write_archive($archivepath);
        $itemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_pathname([
            'contextid' => user::instance($userid)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $filename,
            'userid' => $userid,
        ], $archivepath);
        $jobid = submissions::accept($userid, $itemid);
        $this->run_piece($this->reach($jobid, 'coursechoice'));
        $job = $this->job($jobid);
        self::assertSame('awaitingchoice', $job->status);
        self::assertSame('course', $job->pendingaction);

        // Подтверждение выбора выполняется в сеансе инициатора после выхода из фоновой порции.
        $this->setUser($userid);
        return $jobid;
    }

    /** Записывает минимальный пакет с одним опубликованным упражнением. */
    private function write_archive(string $path): void {
        $metadata = [
            'id' => 'visibility-lesson', 'title' => 'Visibility lesson', 'subtitle' => null,
            'createdAt' => '2026-01-11T12:15:00Z', 'lineCount' => 10, 'version' => 1,
        ];
        $lessonname = 'l001.json';
        $listed = $metadata + ['order' => '1', 'fileName' => $lessonname];
        $unit = ['title' => 'Unit', 'lessons' => [$listed], 'sections' => []];
        $manifest = [
            'formatVersion' => '1.0', 'createdAt' => $metadata['createdAt'],
            'course' => ['title' => self::COURSE, 'unit' => $unit],
        ];
        $node = [
            'id' => 'task', 'type' => 'multifill', 'flags' => (object) [],
            'data' => [['type' => 'text', 'role' => 'body', 'value' => '_____{answer}', 'answers' => [], 'hint' => '']],
            'nodes' => [],
        ];
        $page = ['id' => 'one', 'title' => null, 'nodes' => [$node]];
        $lesson = ['formatVersion' => '1.0', 'document' => $metadata + ['pages' => [$page]]];
        $archive = new ZipArchive();
        self::assertTrue($archive->open($path, ZipArchive::CREATE));
        self::assertTrue($archive->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        self::assertTrue($archive->addFromString($lessonname, json_encode($lesson, JSON_THROW_ON_ERROR)));
        self::assertTrue($archive->close());
    }

    /** Запускает рабочие порции с текущими идентификаторами разрешённых задач. */
    private function reach(int $jobid, string $phase): stdClass {
        for ($count = 0; $count < 150; $count++) {
            $piece = $this->active_piece($this->job($jobid));
            if ($piece->phase === $phase) {
                return $piece;
            }
            $this->run_piece($piece);
        }
        self::fail("Не достигнут этап $phase.");
    }

    /** Перечитывает активную порцию текущего состояния задания. */
    private function active_piece(stdClass $job): stdClass {
        global $DB;

        self::assertNotNull($job->activepieceid, "$job->status $job->errorcode $job->errorparams");
        return $DB->get_record('smoothlingua_imp_piece', ['id' => $job->activepieceid, 'importid' => $job->id], '*', MUST_EXIST);
    }

    /** Запускает рабочую порцию с тем же бюджетом, что и штатный обработчик. */
    private function run_piece(stdClass $piece): void {
        worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + deadline::profile()['maxfreshworkns']);
    }

    /** Возвращает сохранённое состояние задания. */
    private function job(int $jobid): stdClass {
        global $DB;

        return $DB->get_record('smoothlingua_import', ['id' => $jobid], '*', MUST_EXIST);
    }

    /** Проверяет терминальную запись об успешном завершении. */
    private function assert_done(int $jobid): void {
        $job = $this->job($jobid);
        self::assertSame('done', $job->status, "$job->errorcode $job->errorparams");
        self::assertNull($job->activepieceid);
    }

    /** Проверяет оба нативных поля видимости напрямую по живой записи Moodle. */
    private function assert_visibility(int $courseid, int $visible, int $visibleold): void {
        self::assertSame([$visible, $visibleold], $this->visibility($courseid));
    }

    /** @return array{int,int} Текущая и сохранённая до скрытия категории видимость. */
    private function visibility(int $courseid): array {
        global $DB;

        $record = $DB->get_record('course', ['id' => $courseid], 'id,visible,visibleold', MUST_EXIST);
        return [(int) $record->visible, (int) $record->visibleold];
    }

    /** Зачисляет обычного участника с ролью учащегося для проверки доступа к курсу. */
    private function enrol_student(int $courseid): stdClass {
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $courseid, 'student');
        return $student;
    }

    /**
     * @param list<\core\event\base> $events Полученные штатные события.
     * @param int $courseid Проверяемый целевой курс.
     * @return list<course_updated> Его события обновления.
     */
    private function course_updates(array $events, int $courseid): array {
        return array_values(array_filter(
            $events,
            static fn(\core\event\base $event): bool => $event instanceof course_updated && (int) $event->objectid === $courseid,
        ));
    }

    /** @return array{int,int} Делегированный импортёр и роль для точечного отзыва права. */
    private function delegated_importer(): array {
        $generator = $this->getDataGenerator();
        $userid = (int) $generator->create_user()->id;
        $roleid = (int) $generator->create_role([
            'moodle/site:config' => 'allow',
            'mod/smoothlingua:import' => 'allow',
            'moodle/course:manageactivities' => 'allow',
            'moodle/course:activityvisibility' => 'allow',
            'moodle/course:update' => 'allow',
            'mod/smoothlingua:addinstance' => 'allow',
        ]);
        role_assign($roleid, $userid, system::instance()->id);
        return [$userid, $roleid];
    }
}
