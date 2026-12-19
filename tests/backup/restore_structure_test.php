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

namespace mod_smoothlingua\backup;

use mod_smoothlingua\fixture_data;
use backup;
use backup_controller;
use core\context\module;
use core\context\user;
use core_courseformat\formatactions;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\import\choices;
use mod_smoothlingua\local\import\submissions;
use mod_smoothlingua\local\player\review_snapshot;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\task\process_import_piece;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use restore_controller;
use stdClass;
use stored_file;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/course/modlib.php');

require_once(__DIR__ . '/../fixture_data.php');

/**
 * Проверяет чтение нативного архива активности и курса на новых идентификаторах Moodle.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\restore_smoothlingua_activity_structure_step::class)]
#[CoversClass(\restore_smoothlingua_prepare_structure_step::class)]
final class restore_structure_test extends \advanced_testcase {
    /** Исходное написание отличается от своей Unicode-свёртки. */
    private const string SOURCE = 'Straße-Übung';
    /** Точный текст проходит JSON, XMLDB и XML, включая зарезервированный префикс хранения. */
    private const string TEXT = "~smoothlingua:b64~\r\nПример\0\x01\tEnd\r";

    /** Готовит независимый тестовый сеанс с нативными транзакциями активности. */
    protected function setUp(): void {
        global $USER;
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        if (empty($USER->email)) {
            \core\user::update_user((object) ['id' => $USER->id, 'email' => 'restore-test@example.invalid'], false);
            $this->setAdminUser();
        }
        \core\plugininfo\mod::enable_plugin('subsection', 1);
        // Записи корзины проверяет отдельный сценарий.
        set_config('coursebinenable', 0, 'tool_recyclebin');
    }

    /** Строит пару документов действующего формата. Вторая редакция удаляет историческое упражнение. */
    private function documents(string $course, int $version, bool $written, bool $history): array {
        $manifest = fixture_data::json('phpunit/backup/manifest.json', false);
        $lesson = fixture_data::json('phpunit/backup/lesson.json', false);
        $manifest->course->title = $course;
        $manifest->course->unit->sections[0]->lessons[0]->version = $version;
        $lesson->document->version = $version;
        $task = $lesson->document->pages[0]->nodes[0];
        $task->nodes[1]->data[0]->value->content = base64_encode(fixture_data::bytes('assets/restore.png'));
        if ($written || $history) {
            $task->flags->speaking = false;
        }
        if ($written) {
            $task->nodes[2]->flags->checkable = false;
            $task->nodes[2]->data[0]->value = "Первая строка.\nВторая строка.";
        }
        if ($version !== 1) {
            array_pop($task->nodes);
        }
        return [
            'manifest.json' => [json_encode($manifest, JSON_THROW_ON_ERROR)],
            'l001.json' => [json_encode($lesson, JSON_THROW_ON_ERROR)],
        ];
    }

    /** Публикует обычный ZIP через тот же приёмник и очередные порции, что и пользовательский импорт. */
    private function publish(stdClass $course, int $version = 1, bool $written = false, bool $history = false): stdClass {
        global $DB, $USER;
        $actor = (int) $USER->id;
        $draftid = file_get_unused_draft_itemid();
        $archive = get_file_packer('application/zip')->archive_to_storage(
            $this->documents($course->fullname, $version, $written, $history), user::instance($actor)->id, 'user', 'draft',
            $draftid, '/', "lesson-$version.zip", $actor, false,
        );
        self::assertInstanceOf(stored_file::class, $archive);
        $jobid = submissions::accept($actor, $draftid);
        $requeststart = $_SERVER['REQUEST_TIME_FLOAT'];
        try {
            for ($piece = 0; $piece < 300; $piece++) {
                $job = $DB->get_record('smoothlingua_import', ['id' => $jobid], '*', MUST_EXIST);
                if ($job->status === 'done') {
                    return $this->cm((int) $course->id);
                }
                if ($job->status === 'awaitingchoice' && $job->pendingaction === 'course') {
                    self::assertSame('accepted', choices::submit($jobid, $actor, (int) $job->choiceversion, [
                        'type' => 'course', 'courseid' => (int) $course->id, 'visible' => null,
                    ]));
                } else {
                    self::assertNotNull($job->activepieceid, $job->errorcode ?? $job->status);
                }
                // В Moodle каждая такая задача получает собственный бюджет CLI-запроса.
                $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true);
                $this->runAdhocTasks(process_import_piece::class);
                $this->setAdminUser();
            }
        } finally {
            $_SERVER['REQUEST_TIME_FLOAT'] = $requeststart;
        }
        self::fail('Не завершился импорт тестового урока.');
    }

    /** Единственный экземпляр темы в курсе должен иметь штатно зарегистрированный CM. */
    private function cm(int $courseid): stdClass {
        global $DB;
        $instance = $DB->get_record('smoothlingua', ['course' => $courseid], 'id', MUST_EXIST);
        return get_coursemodule_from_instance('smoothlingua', $instance->id, $courseid, false, MUST_EXIST);
    }

    /** Упаковывает настоящий .mbz с настраиваемым локальным userinfo. */
    private function backup_module(stdClass $cm, bool $wholecourse = false, bool $userinfo = true): stored_file {
        global $USER;
        $controller = new backup_controller(
            $wholecourse ? backup::TYPE_1COURSE : backup::TYPE_1ACTIVITY, $wholecourse ? $cm->course : $cm->id,
            backup::FORMAT_MOODLE, backup::INTERACTIVE_NO, backup::MODE_GENERAL, $USER->id,
        );
        try {
            $plan = $controller->get_plan();
            $plan->get_setting('files')->set_value(true);
            $plan->get_setting('users')->set_value(true);
            $plan->get_setting('smoothlingua_' . $cm->id . '_userinfo')->set_value($userinfo);
            $controller->execute_plan();
            $file = $controller->get_results()['backup_destination'];
            self::assertInstanceOf(stored_file::class, $file);
            // Архив активности содержит пользовательские данные и может храниться в удаляемом module context.
            return get_file_storage()->create_file_from_storedfile([
                'contextid' => user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
                'itemid' => file_get_unused_draft_itemid(), 'filepath' => '/', 'filename' => 'source.mbz',
            ], $file);
        } finally {
            $controller->destroy();
        }
    }

    /** Создаёт независимый рабочий каталог для каждого запуска Restore, включая повтор повреждённой копии. */
    private function extract(stored_file $archive): string {
        $name = restore_controller::get_tempdir_name();
        $path = make_backup_temp_directory($name);
        self::assertNotFalse($archive->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $path));
        self::assertFileExists($path . '/moodle_backup.xml');
        return $name;
    }

    /** Запускает нативный план с явным target и, при необходимости, локальным отключением истории. */
    private function restore(string $name, int $courseid, int $target, ?int $omituserinfo = null): void {
        global $DB, $USER;
        $controller = new restore_controller($name, $courseid, backup::INTERACTIVE_NO, backup::MODE_GENERAL, $USER->id, $target);
        try {
            if ($omituserinfo !== null) {
                $controller->get_plan()->get_setting('smoothlingua_' . $omituserinfo . '_userinfo')->set_value(false);
            }
            $controller->execute_precheck();
            $result = $controller->get_precheck_results();
            self::assertArrayNotHasKey('errors', $result, json_encode($result, JSON_UNESCAPED_UNICODE));
            $controller->execute_plan();
        } finally {
            // При отказе Moodle не доходит до своего последнего шага очистки временных таблиц.
            if ($DB->get_manager()->table_exists('backup_ids_temp')) {
                \restore_controller_dbops::drop_restore_temp_tables($controller->get_restoreid());
            }
            $controller->destroy();
        }
    }

    /** Получает единственный файл указанной логической области, включая его подлинный owner. */
    private function file(int $contextid, string $area, int $itemid, string $path, string $name): stored_file {
        $file = get_file_storage()->get_file($contextid, 'mod_smoothlingua', $area, $itemid, $path, $name);
        self::assertInstanceOf(stored_file::class, $file);
        return $file;
    }

    /** Добавляет вложение описания, пустой подкаталог и независимое имя активности. */
    private function edit_intro(stdClass $cm, stdClass $course): void {
        global $USER;
        [$editable, , , $data] = get_moduleinfo_data($cm, $course);
        $draft = $data->introeditor['itemid'];
        $contextid = user::instance($USER->id)->id;
        $storage = get_file_storage();
        $storage->create_file_from_string([
            'contextid' => $contextid, 'component' => 'user', 'filearea' => 'draft', 'itemid' => $draft,
            'filepath' => '/links/', 'filename' => 'picture.png',
        ], fixture_data::bytes('assets/restore.png'));
        $storage->create_directory($contextid, 'user', 'draft', $draft, '/empty/');
        $data->introeditor['text'] = '<p><a href="@@PLUGINFILE@@/links/picture.png">Image</a></p>';
        $data->introeditor['format'] = FORMAT_HTML;
        $data->name = '$@NULL@$';
        update_moduleinfo($editable, $data, $course);
    }

    /** Проверяет структуру страницы и публичное представление полей multifill после переноса. */
    private function assert_graph(int $cmid, int $version): int {
        global $PAGE;
        $previouspage = $PAGE;
        try {
            $PAGE = new \moodle_page();
            $lesson = reader::read_lesson($cmid);
            self::assertSame(self::SOURCE, $lesson['sourceid']);
            self::assertSame(self::TEXT, $lesson['subtitle']);
            self::assertSame($version, $lesson['version']);
            self::assertSame(['Page'], array_column($lesson['pages'], 'sourceid'));
            $page = reader::read_page($cmid, 'Page');
            self::assertSame('$@NULL@$', $page['title']);
            self::assertCount(1, $page['nodes']);
            $task = $page['nodes'][0];
            self::assertSame('task', $task['sourceid']);
            self::assertSame(self::TEXT, $task['data'][0]['value']);
            self::assertSame('$@NULL@$', $task['data'][0]['hint']);
            self::assertSame('collection', $task['data'][1]['datatype']);
            self::assertSame(['Nested'], array_column($task['data'][1]['value'], 'value'));
            $nodes = $task['nodes'];
            $expected = $version === 1 ? ['Fill', 'fill', 'removed'] : ['Fill', 'fill'];
            self::assertSame($expected, array_column($nodes, 'sourceid'));
            self::assertNotSame($nodes[0]['nodeid'], $nodes[1]['nodeid']);
            self::assertSame([1], array_column($nodes[0]['gaps'], 'inputindex'));
            $keys = reader::read_answer_keys($cmid, $nodes[0]['nodeid']);
            self::assertSame(['blue', 'azure'], array_merge(...array_column($keys, 'answers')));
            $media = $nodes[1]['data'][0]['value'];
            self::assertSame('pixel.png', $media['sourcefilename']);
            return $media['assetid'];
        } finally {
            $PAGE = $previouspage;
        }
    }

    /** Перенос курса пересчитывает физическую цепочку раздела и восстанавливает вложения с общими байтами. */
    public function test_new_course_restores_graph_files_and_delegated_section(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['format' => 'topics']);
        $old = $this->publish($course);
        $this->edit_intro($old, $course);
        $oldasset = $this->assert_graph((int) $old->id, 1);
        $oldcontext = (int) module::instance($old->id)->id;
        $bytes = fixture_data::bytes('assets/restore.png');
        self::assertSame($bytes, $this->file($oldcontext, 'lessonasset', $oldasset, '/', 'asset.png')->get_content());
        self::assertSame($bytes, $this->file($oldcontext, 'intro', 0, '/links/', 'picture.png')->get_content());
        self::assertTrue($this->file($oldcontext, 'intro', 0, '/empty/', '.')->is_directory());
        $DB->set_field('smoothlingua_coursecfg', 'peerreviewenabled', 1, ['courseid' => $course->id]);
        $DB->set_field('smoothlingua_coursecfg', 'commonresultsenabled', 1, ['courseid' => $course->id]);
        $archive = $this->backup_module($old, wholecourse: true);
        $name = $this->extract($archive);
        $targetid = (int) \restore_dbops::create_new_course('Restore target', 'rst-target', $course->category);
        $origin = $DB->get_record('smoothlingua_lesson', ['courseid' => $course->id], '*', MUST_EXIST);
        $jobs = $DB->count_records('smoothlingua_import');
        $this->restore($name, $targetid, backup::TARGET_NEW_COURSE);

        $cm = $this->cm($targetid);
        $assetid = $this->assert_graph((int) $cm->id, 1);
        $context = (int) module::instance($cm->id)->id;
        self::assertNotEquals($oldcontext, $context);
        self::assertNotEquals($oldasset, $assetid);
        self::assertSame($bytes, $this->file($context, 'lessonasset', $assetid, '/', 'asset.png')->get_content());
        self::assertSame('image/png', $this->file($context, 'lessonasset', $assetid, '/', 'asset.png')->get_mimetype());
        self::assertSame($bytes, $this->file($context, 'intro', 0, '/links/', 'picture.png')->get_content());
        self::assertTrue($this->file($context, 'intro', 0, '/empty/', '.')->is_directory());
        self::assertFalse(get_file_storage()->file_exists($context, 'mod_smoothlingua', 'lessonasset', $oldasset, '/', 'asset.png'));
        $instance = $DB->get_record('smoothlingua', ['id' => $cm->instance], '*', MUST_EXIST);
        self::assertSame('$@NULL@$', $instance->name);
        self::assertStringContainsString('@@PLUGINFILE@@/links/picture.png', $instance->intro);
        $lesson = $DB->get_record('smoothlingua_lesson', ['id' => $instance->lessonid, 'courseid' => $targetid], '*', MUST_EXIST);
        $content = $DB->get_record('smoothlingua_content', [
            'id' => $lesson->currentcontentid, 'lessonid' => $lesson->id,
        ], '*', MUST_EXIST);
        self::assertNull($content->importlessonid);
        self::assertSame(hash('sha256', 'strasse-übung'), $lesson->sourcekey);
        self::assertSame($origin->sourcekey, $lesson->sourcekey);
        self::assertNotEquals($origin->id, $lesson->id);
        self::assertEquals($origin, $DB->get_record('smoothlingua_lesson', ['id' => $origin->id], '*', MUST_EXIST));
        self::assertSame($bytes, $this->file($oldcontext, 'lessonasset', $oldasset, '/', 'asset.png')->get_content());
        self::assertSame('multifill', $content->renderformat);
        self::assertSame('published', $content->status);
        self::assertSame(text_storage::encode(self::TEXT), $content->subtitle);
        self::assertSame($jobs, $DB->count_records('smoothlingua_import'));
        self::assertEquals(1, $DB->get_field('smoothlingua_coursecfg', 'peerreviewenabled', ['courseid' => $targetid], MUST_EXIST));
        self::assertEquals(1, $DB->get_field(
            'smoothlingua_coursecfg', 'commonresultsenabled', ['courseid' => $targetid], MUST_EXIST,
        ));
        $this->assert_course_scopes($targetid, (int) $cm->section, (int) $lesson->scopeid);
    }

    /** Сверяет оба сопоставления с физическим владельцем mod_subsection и ключом его родителя. */
    private function assert_course_scopes(int $courseid, int $sectionid, int $scopeid): void {
        global $DB;
        $scope = $DB->get_record('smoothlingua_scope', ['courseid' => $courseid, 'id' => $scopeid], '*', MUST_EXIST);
        $parent = $DB->get_record('smoothlingua_scope', ['courseid' => $courseid, 'id' => $scope->parentid], '*', MUST_EXIST);
        self::assertSame('section', $scope->kind);
        self::assertSame('Practice', $scope->sourcetitle);
        self::assertEquals($sectionid, $scope->sectionid);
        self::assertSame('unit', $parent->kind);
        self::assertNull($parent->parentid);
        self::assertSame(hash('sha256', "unit\0Restore unit"), $parent->scopekey);
        self::assertSame(hash('sha256', "section\0" . $parent->sectionid . "\0Practice"), $scope->scopekey);
        $section = $DB->get_record('course_sections', ['course' => $courseid, 'id' => $sectionid], '*', MUST_EXIST);
        self::assertSame('mod_subsection', $section->component);
        $owner = get_coursemodule_from_instance('subsection', $section->itemid, $courseid, false, MUST_EXIST);
        self::assertEquals($owner->section, $parent->sectionid);
    }

    /** Сохраняет принятый ответ и точную форму текущей ревизии в одной транзакции. */
    private function record_response(stdClass $cm, int $userid, string $text, ?int $format): void {
        global $PAGE, $USER;
        $previouspage = $PAGE;
        $previoususer = $USER;
        try {
            $PAGE = new \moodle_page();
            $this->setUser($userid);
            $activity = get_fast_modinfo((int) $cm->course)->get_cm((int) $cm->id);
            $view = snapshot::read($activity, $activity->context, $userid, true);
            $task = reader::resolve_node_id((int) $cm->id, 'task');
            $removed = reader::resolve_node_id((int) $cm->id, 'removed');
            self::assertNotNull($task);
            self::assertNotNull($removed);
            $this->record_response_with_snapshot($view, $task, $removed, $userid, $text, $format);
        } finally {
            $this->setUser($previoususer);
            $PAGE = $previouspage;
        }
    }

    /** Фиксирует точный исторический ответ, включая счётчики проверяемого поля. */
    private function record_response_with_snapshot(
        snapshot $view,
        int $task,
        int $nodeid,
        int $userid,
        string $text,
        ?int $format,
    ): void {
        global $DB;
        $checked = $format === null;
        $proof = ['route' => [], 'steps' => []];
        $transaction = $DB->start_delegated_transaction();
        try {
            $attemptid = (int) $DB->insert_record('smoothlingua_attempt', [
                'nodeid' => $task, 'userid' => $userid, 'attemptno' => $checked ? 2 : 1, 'iscomplete' => 1,
                'timecreated' => 1700000000, 'timemodified' => 1700000010, 'timesubmitted' => 1700000005,
                'contentversion' => 1, 'steps' => json_encode($proof, JSON_THROW_ON_ERROR),
            ]);
            $descriptor = review_snapshot::store($attemptid, $view->review_records($task, $proof, $attemptid, $userid));
            $DB->set_field('smoothlingua_attempt', 'reviewsnapshot', $descriptor, ['id' => $attemptid]);
            $responseid = $DB->insert_record('smoothlingua_response', [
                'attemptid' => $attemptid, 'nodeid' => $nodeid, 'inputkind' => 'multifill',
                'correctunits' => $checked ? 0 : null, 'totalunits' => $checked ? 1 : null,
                'timechecked' => $checked ? 1700000010 : null, 'timecreated' => 1700000000, 'timemodified' => 1700000010,
            ]);
            $DB->insert_record('smoothlingua_responsevalue', [
                'responseid' => $responseid, 'sortindex' => 1, 'inputindex' => 1,
                'textvalue' => text_storage::encode($text), 'textformat' => $format, 'iscorrect' => $checked ? 0 : null,
            ]);
            $transaction->allow_commit();
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
    }

    /** Сохраняет назначенный режим после выхода обычной формы из публикации. */
    private function set_manual_speaking(int $cmid, int $userid): void {
        global $DB;
        $task = reader::resolve_node_id($cmid, 'task');
        $speaking = $DB->get_record('smoothlingua_speaking', ['nodeid' => $task], 'id', MUST_EXIST);
        $DB->update_record('smoothlingua_speaking', [
            'id' => $speaking->id, 'mode' => 'pair', 'assignedby' => $userid, 'timeassigned' => 1700000020,
        ]);
    }

    /** @return array<string,array{bool,bool}> Локальные настройки activity на обеих сторонах переноса. */
    public static function history_settings(): array {
        return [
            'attributes and history' => [true, true],
            'source excludes history' => [false, true],
            'target excludes history' => [true, false],
        ];
    }

    /** Отдельная активность сохраняет параметры цели и переносит исторические ссылки только при разрешённом userinfo. */
    #[DataProvider('history_settings')]
    public function test_single_activity_respects_userinfo_and_target_settings(bool $backupusers, bool $restoreusers): void {
        global $COURSE, $DB, $OUTPUT, $PAGE;
        $generator = $this->getDataGenerator();
        $source = $generator->create_course(['format' => 'topics']);
        $target = $generator->create_course(['format' => 'topics', 'numsections' => 1]);
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $source->id, 'student');
        $old = $this->publish($source, history: true);
        $this->record_response($old, (int) $user->id, self::TEXT, null);
        $this->publish($source, 2);
        $this->set_manual_speaking((int) $old->id, (int) $user->id);
        $sourceposition = $generator->create_course_section(['course' => $source->id, 'section' => 1]);
        $targetposition = $generator->create_course_section(['course' => $target->id, 'section' => 1]);
        self::assertTrue(formatactions::cm($source)->move_end_section((int) $old->id, (int) $sourceposition->id));
        $DB->set_field('smoothlingua_coursecfg', 'peerreviewenabled', 1, ['courseid' => $source->id]);
        $cfgid = $DB->insert_record('smoothlingua_coursecfg', [
            'courseid' => $target->id, 'teacherreviewenabled' => 1, 'commonresultsenabled' => 1,
        ]);
        $settings = $DB->get_record('smoothlingua_coursecfg', ['id' => $cfgid], '*', MUST_EXIST);
        $directory = $this->extract($this->backup_module($old, userinfo: $backupusers));
        formatactions::cm($source->id)->delete((int) $old->id);
        $this->restore($directory, (int) $target->id, backup::TARGET_CURRENT_ADDING, $restoreusers ? null : (int) $old->id);
        $new = $this->cm((int) $target->id);
        $this->assert_graph((int) $new->id, 2);
        self::assertEquals($settings, $DB->get_record('smoothlingua_coursecfg', ['courseid' => $target->id], '*', MUST_EXIST));
        self::assertFalse($DB->record_exists('smoothlingua_scope', ['courseid' => $target->id]));
        $lesson = $DB->get_record('smoothlingua_lesson', ['courseid' => $target->id], 'id,scopeid', MUST_EXIST);
        self::assertNull($lesson->scopeid);
        self::assertEquals($targetposition->id, $new->section);
        [$previouscourse, $previousoutput, $previouspage] = [$COURSE, $OUTPUT, $PAGE];
        try {
            $PAGE = new \moodle_page();
            $task = reader::resolve_node_id((int) $new->id, 'task');
        } finally {
            [$COURSE, $OUTPUT, $PAGE] = [$previouscourse, $previousoutput, $previouspage];
        }
        self::assertNotNull($task);
        $speaking = $DB->get_record('smoothlingua_speaking', ['nodeid' => $task], '*', MUST_EXIST);
        self::assertSame('pair', $speaking->mode);
        $historical = $DB->get_record('smoothlingua_node', [
            'lessonid' => $lesson->id, 'sourcekey' => hash('sha256', 'removed'),
        ]);
        if (!$backupusers || !$restoreusers) {
            self::assertFalse($historical);
            self::assertNull($speaking->assignedby);
            self::assertNull($speaking->timeassigned);
            foreach ([
                'smoothlingua_attempt', 'smoothlingua_attemptpart', 'smoothlingua_response', 'smoothlingua_responsevalue',
            ] as $table) {
                self::assertSame(0, $DB->count_records($table));
            }
            return;
        }
        self::assertEquals($user->id, $speaking->assignedby);
        self::assertEquals(1700000020, $speaking->timeassigned);
        self::assertInstanceOf(stdClass::class, $historical);
        self::assertFalse($DB->record_exists('smoothlingua_nodecontent', ['nodeid' => $historical->id]));
        $attempt = $DB->get_record('smoothlingua_attempt', ['nodeid' => $task, 'userid' => $user->id], '*', MUST_EXIST);
        self::assertEquals(2, $attempt->attemptno);
        self::assertEquals(1700000005, $attempt->timesubmitted);
        $this->assert_attempt_snapshot((int) $attempt->id);
        $response = $DB->get_record('smoothlingua_response', [
            'attemptid' => $attempt->id, 'nodeid' => $historical->id,
        ], '*', MUST_EXIST);
        self::assertEquals(0, $response->correctunits);
        self::assertEquals(1700000010, $response->timechecked);
        $value = $DB->get_record('smoothlingua_responsevalue', ['responseid' => $response->id], '*', MUST_EXIST);
        self::assertSame(text_storage::encode(self::TEXT), $value->textvalue);
        self::assertNull($value->itemlabel);
        self::assertNull($value->choicelabel);
        self::assertNull($value->textformat);
    }

    /** Меняет или удаляет ровно одно найденное поле в рабочей копии архива. */
    private function change_xml(string $filename, string $xpath, ?string $value): void {
        $document = new \DOMDocument();
        self::assertTrue($document->load($filename, LIBXML_NONET));
        $nodes = (new \DOMXPath($document))->query($xpath);
        self::assertCount(1, $nodes);
        $node = $nodes->item(0);
        if ($value === null) {
            $node->parentNode->removeChild($node);
        } else {
            self::assertNotSame($value, $node->nodeValue);
            $node->nodeValue = $value;
        }
        self::assertNotFalse($document->save($filename));
    }

    /** Проверяет штатную причину отказа и отсутствие чужой или частичной публикации в курсе назначения. */
    private function assert_rejected(string $directory, int $targetid, string $errorcode): void {
        global $DB;
        try {
            $this->restore($directory, $targetid, backup::TARGET_CURRENT_ADDING);
            self::fail('Restore принял несовместимый архив.');
        } catch (\moodle_exception $exception) {
            self::assertSame($errorcode, $exception->errorcode, $exception->getMessage());
        }
        self::assertFalse($DB->record_exists('smoothlingua', ['course' => $targetid]));
        self::assertFalse($DB->record_exists('smoothlingua_lesson', ['courseid' => $targetid]));
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST);
        self::assertFalse($DB->record_exists('course_modules', ['course' => $targetid, 'module' => $moduleid]));
    }

    /** @return array<string,array{string,?string}> Нарушения обязательной маркировки личной попытки. */
    public static function archive_attempt_errors(): array {
        return [
            'нет типа работы' => ['workkind', null],
            'неизвестный тип работы' => ['workkind', 'unknown'],
            'личной работе приписано назначение' => ['assignmentid', '99'],
            'ручная отметка не подтверждена решением' => ['isteacherreviewed', '1'],
            'поколение попытки превышает поколение курса' => ['reviewepoch', '2'],
        ];
    }

    /** Попытка с противоречивой маркировкой не создаёт урок, ответ или личную историю. */
    #[DataProvider('archive_attempt_errors')]
    public function test_rejects_inconsistent_personal_attempt(string $field, ?string $value): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $source = $generator->create_course(['format' => 'topics']);
        $target = $generator->create_course();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $source->id, 'student');
        $old = $this->publish($source, history: true);
        $this->record_response($old, (int) $student->id, self::TEXT, null);
        $directory = $this->extract($this->backup_module($old));
        $xml = make_backup_temp_directory($directory) . "/activities/smoothlingua_{$old->id}/smoothlingua.xml";
        $this->change_xml($xml, '/activity/smoothlingua/lesson/attempts/attempt/' . $field, $value);
        formatactions::cm($source->id)->delete((int) $old->id);

        $this->assert_rejected($directory, (int) $target->id, 'restoreinvalidarchive');
        foreach (['smoothlingua_attempt', 'smoothlingua_attemptpart', 'smoothlingua_response', 'smoothlingua_grpwork'] as $table) {
            self::assertFalse($DB->record_exists($table, []), $table);
        }
    }

    /** Свёрнутая идентичность архива конфликтует только в занятом курсе назначения. */
    public function test_casefold_conflict_with_live_lesson_in_destination(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $source = $generator->create_course(['format' => 'topics']);
        $target = $generator->create_course(['format' => 'topics']);
        $old = $this->publish($source);
        $existing = $this->publish($target);
        $directory = $this->extract($this->backup_module($old));
        $xml = make_backup_temp_directory($directory) . "/activities/smoothlingua_{$old->id}/smoothlingua.xml";
        $this->change_xml($xml, '/activity/smoothlingua/lesson/sourceid', 'b64:' . base64_encode('STRASSE-ÜBUNG'));
        try {
            $this->restore($directory, (int) $target->id, backup::TARGET_CURRENT_ADDING);
            self::fail('Восстановлена вторая копия урока в том же курсе.');
        } catch (\moodle_exception $exception) {
            self::assertSame('restoreidentityconflict', $exception->errorcode, $exception->getMessage());
        }
        self::assertSame(1, $DB->count_records('smoothlingua_lesson', ['courseid' => $target->id]));
        self::assertEquals($existing->id, $this->cm((int) $target->id)->id);
        $this->assert_graph((int) $existing->id, 1);
        $this->assert_graph((int) $old->id, 1);
    }

    /** @return array<string,array{int,string}> Допустимые форматы с различимым принятым текстом. */
    public static function written_formats(): array {
        return [
            'HTML' => [(int) FORMAT_HTML, '<p>Абзац</p><ul><li>Пункт</li></ul>'],
            'plain' => [(int) FORMAT_PLAIN, "\nПервая <строка>\n\nПоследняя\n"],
            'Moodle empty' => [(int) FORMAT_MOODLE, ''],
        ];
    }

    /** Архив с принятым ответом переносит формат и текст независимо от живого курса-источника. */
    #[DataProvider('written_formats')]
    public function test_restore_preserves_written_response_format(int $format, string $text): void {
        $generator = $this->getDataGenerator();
        $source = $generator->create_course(['format' => 'topics']);
        $target = $generator->create_course(['format' => 'topics']);
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $source->id, 'student');
        $old = $this->publish($source, written: true);
        $this->record_response($old, (int) $student->id, $text, $format);
        $directory = $this->extract($this->backup_module($old));
        $this->restore($directory, (int) $target->id, backup::TARGET_CURRENT_ADDING);
        $new = $this->cm((int) $target->id);
        $original = $this->written_value($old, (int) $student->id);
        $restored = $this->written_value($new, (int) $student->id);
        self::assertNotEquals($original->id, $restored->id);
        self::assertNotEquals($original->responseid, $restored->responseid);
        foreach ([$original, $restored] as $value) {
            self::assertNotNull($value->textformat);
            self::assertSame($format, (int) $value->textformat);
            self::assertSame(text_storage::encode($text), $value->textvalue);
            self::assertNull($value->iscorrect);
        }
    }

    /** Проверяет, что доказательство формы осталось вместе с собственным принятым ответом. */
    private function assert_attempt_snapshot(int $attemptid): void {
        global $DB;
        $descriptor = $DB->get_field('smoothlingua_attempt', 'reviewsnapshot', ['id' => $attemptid], MUST_EXIST);
        self::assertNotEmpty($descriptor);
        self::assertTrue($DB->record_exists('smoothlingua_attemptpart', ['attemptid' => $attemptid]));
    }

    /** Возвращает непроверяемый ответ ровно в указанной активности и у указанного автора. */
    private function written_value(stdClass $cm, int $userid): stdClass {
        global $DB;
        $lessonid = $DB->get_field('smoothlingua', 'lessonid', ['id' => $cm->instance, 'course' => $cm->course], MUST_EXIST);
        $nodeid = $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $lessonid, 'sourcekey' => hash('sha256', 'removed'),
        ], MUST_EXIST);
        $response = $DB->get_record('smoothlingua_response', ['nodeid' => $nodeid], '*', MUST_EXIST);
        self::assertNull($response->timechecked);
        self::assertNull($response->correctunits);
        self::assertNull($response->totalunits);
        $attempt = $DB->get_record('smoothlingua_attempt', ['id' => $response->attemptid, 'userid' => $userid], 'id', MUST_EXIST);
        $this->assert_attempt_snapshot((int) $attempt->id);
        return $DB->get_record('smoothlingua_responsevalue', ['responseid' => $response->id], '*', MUST_EXIST);
    }

    /** @return array<string,array{string,string}> Каждый дефект внесён отдельно в подлинную копию. */
    public static function archive_errors(): array {
        return [
            'foreign original module context' => ['contextid', 'restorefilemismatch'],
            'asset attributed to a different item' => ['itemid', 'restorefilemismatch'],
            'missing mandatory embedded PNG' => ['blob', 'restorefilemismatch'],
            'unknown parent placement' => ['parent', 'restoreinvalidarchive'],
            'noncanonical encoded subtitle' => ['text', 'restoreinvalidarchive'],
        ];
    }

    /** Ни сохранившиеся в File API байты, ни пригодная часть графа не маскируют ошибку в копии. */
    #[DataProvider('archive_errors')]
    public function test_rejects_inconsistent_graph_or_file(string $field, string $errorcode): void {
        $generator = $this->getDataGenerator();
        $source = $generator->create_course(['format' => 'topics']);
        $target = $generator->create_course();
        $old = $this->publish($source);
        $archive = $this->backup_module($old);
        $directory = $this->extract($archive);
        $root = make_backup_temp_directory($directory);
        $xml = $root . "/activities/smoothlingua_{$old->id}/smoothlingua.xml";
        $bytes = fixture_data::bytes('assets/restore.png');
        $control = get_file_storage()->create_file_from_string([
            'contextid' => user::instance(get_admin()->id)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => file_get_unused_draft_itemid(), 'filepath' => '/', 'filename' => 'control.png',
        ], $bytes);
        switch ($field) {
            case 'contextid':
            case 'itemid':
                $node = '/files/file[component="mod_smoothlingua" and filearea="lessonasset" and filename="asset.png"]';
                $this->change_xml($root . '/files.xml', $node . '/' . $field, '2147483000');
                break;
            case 'blob':
                $path = $root . '/files/' . \backup_file_manager::get_backup_content_file_location(sha1($bytes));
                self::assertFileExists($path);
                self::assertTrue(unlink($path));
                break;
            case 'parent':
                $this->change_xml($xml, '/activity/smoothlingua/lesson/content/placements/placement[2]/parentid', '2147483000');
                break;
            case 'text':
                $this->change_xml($xml, '/activity/smoothlingua/lesson/content/subtitle', 'b64:**');
                break;
        }
        formatactions::cm($source->id)->delete((int) $old->id);
        $this->assert_rejected($directory, (int) $target->id, $errorcode);
        self::assertSame($bytes, $control->get_content());
        // Повтор читает другую распаковку прежнего .mbz с тем же свободным исходным ID.
        $this->restore($this->extract($archive), (int) $target->id, backup::TARGET_CURRENT_ADDING);
        $this->assert_graph((int) $this->cm((int) $target->id)->id, 1);
    }
}
