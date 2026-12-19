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

namespace mod_smoothlingua\privacy;

use core\context\module;
use core\context\system;
use core\context\user;
use core_course\hook\before_course_deleted;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\staging;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\player\preferences;
use mod_smoothlingua\local\import\retention;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

/**
 * Проверки одобренных запросов на личные данные в модуле и в системе.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
final class provider_test extends provider_testcase {
    /** @var string Компонент, указанный в одобрении. */
    private const string COMPONENT = 'mod_smoothlingua';

    /** Метаданные описывают новые рабочие данные в обеих локалях. */
    public function test_metadata_describes_lifecycle_data(): void {
        $entries = [];
        $metadata = provider::get_metadata(new collection(self::COMPONENT));
        foreach ($metadata->get_collection() as $item) {
            $entries[$item->get_name()] = $item;
        }
        $fields = [
            'smoothlingua_responsevalue' => ['textformat'],
            'smoothlingua_import' => ['newfullname', 'newsummary', 'newsummaryformat', 'coursevisible'],
            'smoothlingua_imp_notice' => ['importid', 'recipientid', 'eventkind', 'status'],
            'smoothlingua_player_pref' => ['lessonid', 'userid', 'flag', 'value'],
            'smoothlingua_reviewnotice' => ['lessonid', 'recipientid', 'attemptid', 'kind', 'status'],
        ];
        foreach ($fields as $table => $expected) {
            self::assertArrayHasKey($table, $entries);
            $registered = $entries[$table]->get_privacy_fields();
            foreach ($expected as $field) {
                self::assertArrayHasKey($field, $registered, "$table.$field");
                foreach (['en', 'ru'] as $lang) {
                    self::assertNotSame(
                        '[[' . $registered[$field] . ']]',
                        get_string_manager()->get_string($registered[$field], self::COMPONENT, null, $lang),
                    );
                }
            }
        }
    }

    /** Создаёт опубликованную ревизию без журнала и постоянную ноду из прежней ревизии. */
    private function lesson(stdClass $course, string $sourceid): stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $course->id, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $lessonid, 'importlessonid' => null, 'version' => 2, 'formatversion' => '1.0',
            'title' => $sourceid, 'status' => 'published', 'linecount' => 1, 'sourcecreatedat' => '2026-01-01T00:00:00Z',
        ]);
        $DB->insert_record('smoothlingua_page', [
            'contentid' => $contentid, 'sourceid' => 'page', 'sourcekey' => hash('sha256', 'page'), 'sortindex' => 0,
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $lessonid]);
        $instance = $DB->insert_record('smoothlingua', [
            'course' => $course->id, 'lessonid' => $lessonid, 'name' => $sourceid,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $course->id, 'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
            'instance' => $instance, 'section' => 0,
        ]);
        course_add_cm_to_section($course, $cmid, 0);
        $nodeid = (int) $DB->insert_record('smoothlingua_node', [
            'lessonid' => $lessonid, 'sourceid' => 'past', 'sourcekey' => hash('sha256', 'past'),
        ]);
        return (object) [
            'id' => $lessonid, 'sourceid' => $sourceid, 'nodeid' => $nodeid, 'context' => module::instance($cmid),
        ];
    }

    /** Записывает ввод и сохранённый результат на ноде, отсутствующей в текущей ревизии. */
    private function attempt(stdClass $lesson, stdClass $user, int $number = 1): array {
        global $DB;

        $dates = ['timecreated' => 100, 'timemodified' => 120];
        $attempt = (int) $DB->insert_record('smoothlingua_attempt', $dates + [
            'nodeid' => $lesson->nodeid, 'userid' => $user->id, 'attemptno' => $number, 'iscomplete' => 1,
        ]);
        $response = (int) $DB->insert_record('smoothlingua_response', $dates + [
            'attemptid' => $attempt, 'nodeid' => $lesson->nodeid, 'inputkind' => 'multifill',
            'correctunits' => 0, 'totalunits' => 1, 'timechecked' => 120,
        ]);
        $value = (int) $DB->insert_record('smoothlingua_responsevalue', [
            'responseid' => $response, 'sortindex' => 0, 'inputindex' => 1, 'textvalue' => 'answer-' . $attempt,
            'iscorrect' => 0,
        ]);
        return [
            'smoothlingua_attempt' => $attempt,
            'smoothlingua_response' => $response,
            'smoothlingua_responsevalue' => $value,
        ];
    }

    /**
     * Проверяет каждое звено истории по его исходному ID.
     *
     * @param array<string,int> $history Таблица и ключ каждой строки одной попытки.
     * @param bool $present Ожидаемое присутствие строк.
     */
    private function assert_history(array $history, bool $present): void {
        global $DB;

        foreach ($history as $table => $id) {
            self::assertSame($present, $DB->record_exists($table, ['id' => $id]), "$table/$id");
        }
    }

    /** Обнаружение, экспорт и одиночное стирание используют исходный одобренный контекст. */
    public function test_single_user_history_after_import_log_removal(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $peer = $generator->create_user();
        $course = $generator->create_course();
        $main = $this->lesson($course, 'Main');
        $other = $this->lesson($course, 'Other');
        $first = $this->attempt($main, $student);
        $second = $this->attempt($main, $student, 2);
        $peerhistory = $this->attempt($main, $peer);
        $otherhistory = $this->attempt($other, $student);
        $speaking = $DB->insert_record('smoothlingua_speaking', [
            'nodeid' => $main->nodeid, 'mode' => 'pair', 'assignedby' => $student->id, 'timeassigned' => 115,
        ]);

        self::assertEqualsCanonicalizing(
            [$main->context->id, $other->context->id],
            provider::get_contexts_for_userid((int) $student->id)->get_contextids(),
        );
        $users = new userlist($main->context, self::COMPONENT);
        provider::get_users_in_context($users);
        self::assertEqualsCanonicalizing([$student->id, $peer->id], $users->get_userids());
        $approved = new approved_contextlist($student, self::COMPONENT, [$main->context->id]);
        provider::export_user_data($approved);
        $path = [get_string('privacy:export:attempts', self::COMPONENT), $main->id . '-Main', $main->nodeid . '-past'];
        $export = writer::with_context($main->context);
        foreach ([$first, $second] as $history) {
            $id = $history['smoothlingua_attempt'];
            $data = $export->get_data([...$path, (string) $id]);
            self::assertSame($id, $data->id);
            self::assertCount(1, $data->responses);
            self::assertEquals(0, $data->responses[0]->correctunits);
            self::assertSame('answer-' . $id, $data->responses[0]->values[0]->textvalue);
        }
        self::assertFalse($export->has_any_data([...$path, (string) $peerhistory['smoothlingua_attempt']]));
        self::assertFalse(writer::with_context($other->context)->has_any_data());

        $assignmentpath = [get_string('privacy:export:speaking', self::COMPONENT), $path[1], $path[2]];
        $assignmentdata = writer::with_context($main->context)->get_data($assignmentpath);
        self::assertSame('pair', $assignmentdata->mode);

        provider::delete_data_for_user($approved);
        provider::delete_data_for_user($approved);
        $this->assert_history($first, false);
        $this->assert_history($second, false);
        $this->assert_history($peerhistory, true);
        $this->assert_history($otherhistory, true);
        $assignment = $DB->get_record('smoothlingua_speaking', ['id' => $speaking], '*', MUST_EXIST);
        self::assertNull($assignment->assignedby);
        self::assertSame('pair', $assignment->mode);
        self::assertEquals(115, $assignment->timeassigned);
        self::assertEquals([$other->context->id], provider::get_contexts_for_userid((int) $student->id)->get_contextids());
    }

    /** Контекст урока принадлежит даже учащемуся, сохранившему только выключенный локальный флаг. */
    public function test_local_preferences_and_profile_have_independent_privacy_contexts(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $author = $generator->create_user();
        $peer = $generator->create_user();
        $main = $this->lesson($generator->create_course(), 'Same source');
        $other = $this->lesson($generator->create_course(), 'Same source');
        $authorid = (int) $author->id;
        $peerid = (int) $peer->id;
        $flag = 'hidecompleted';
        $profilekey = 'smoothlingua_' . $flag;
        set_user_preference($profilekey, '1', $authorid);
        set_user_preference('smoothlingua_meeting_startminute', '0', $authorid);
        set_user_preference($profilekey, '0', $peerid);
        set_user_preference('smoothlingua_hidecompleted_extra', 'keep', $authorid);
        $scope = ['lessonid' => $main->id, 'userid' => $authorid, 'flag' => $flag];
        $DB->insert_record('smoothlingua_player_pref', $scope + ['value' => 0]);
        $DB->insert_record('smoothlingua_player_pref', ['lessonid' => $other->id] + $scope + ['value' => 1]);
        $DB->insert_record('smoothlingua_player_pref', ['userid' => $peerid] + $scope + ['value' => 1]);

        $profilecontext = user::instance($authorid);
        self::assertEqualsCanonicalizing(
            [$main->context->id, $other->context->id, $profilecontext->id],
            provider::get_contexts_for_userid($authorid)->get_contextids(),
        );
        $users = new userlist($main->context, self::COMPONENT);
        provider::get_users_in_context($users);
        self::assertEqualsCanonicalizing([$authorid, $peerid], $users->get_userids());
        $moduleapproval = new approved_contextlist($author, self::COMPONENT, [$main->context->id]);
        provider::export_user_data($moduleapproval);
        self::assertTrue(writer::with_context($main->context)->has_any_data());
        self::assertFalse(writer::with_context($other->context)->has_any_data());
        provider::export_user_preferences($authorid);
        $export = writer::with_context(system::instance())->get_user_preferences(self::COMPONENT);
        self::assertSame('0', $export->smoothlingua_meeting_startminute->value);
        self::assertSame('1', $export->$profilekey->value);
        self::assertObjectNotHasProperty('smoothlingua_subtitles', $export);

        self::assertFalse(preferences::effective($main->id, $authorid)[$flag]);
        provider::delete_data_for_user($moduleapproval);
        self::assertFalse($DB->record_exists('smoothlingua_player_pref', $scope));
        self::assertTrue(preferences::effective($main->id, $authorid)[$flag]);
        provider::delete_data_for_user(new approved_contextlist($author, self::COMPONENT, [$profilecontext->id]));
        self::assertNull(get_user_preferences($profilekey, null, $authorid));
        self::assertNull(get_user_preferences('smoothlingua_meeting_startminute', null, $authorid));
        self::assertSame('keep', get_user_preferences('smoothlingua_hidecompleted_extra', null, $authorid));
        self::assertSame('0', get_user_preferences($profilekey, null, $peerid));
        self::assertTrue($DB->record_exists('smoothlingua_player_pref', ['lessonid' => $other->id] + $scope));
        self::assertTrue($DB->record_exists('smoothlingua_player_pref', ['userid' => $peerid] + $scope));
    }

    /** Пара для рукописного ответа хранит и экспортирует точное значение нулевого формата. */
    public function test_export_preserves_the_written_response_pair(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $owner = $generator->create_user();
        $lesson = $this->lesson($generator->create_course(), 'Written');
        $written = $this->attempt($lesson, $owner);
        $checked = $this->attempt($lesson, $owner, 2);
        $text = "<p>Первая строка</p>\n<p>_Answer_</p>";
        $DB->update_record('smoothlingua_response', [
            'id' => $written['smoothlingua_response'], 'timechecked' => null, 'correctunits' => null, 'totalunits' => null,
        ]);
        $DB->update_record('smoothlingua_responsevalue', [
            'id' => $written['smoothlingua_responsevalue'], 'iscorrect' => null,
            'textvalue' => text_storage::encode($text), 'textformat' => FORMAT_MOODLE,
        ]);
        $approval = new approved_contextlist($owner, self::COMPONENT, [$lesson->context->id]);
        provider::export_user_data($approval);
        $export = writer::with_context($lesson->context);
        $path = [get_string('privacy:export:attempts', self::COMPONENT), $lesson->id . '-Written', $lesson->nodeid . '-past'];
        $answer = $export->get_data([...$path, (string) $written['smoothlingua_attempt']])->responses[0]->values[0];
        self::assertSame($text, $answer->textvalue);
        self::assertSame((int) FORMAT_MOODLE, $answer->textformat);
        $auto = $export->get_data([...$path, (string) $checked['smoothlingua_attempt']])->responses[0]->values[0];
        self::assertNull($auto->textformat ?? null);
        provider::delete_data_for_user($approval);
        $this->assert_history($written, false);
    }

    /** Пустой и чужой списки, групповое и полное стирание имеют различный охват. */
    public function test_bulk_and_all_users_in_approved_module(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $main = $this->lesson($course, 'Bulk');
        $other = $this->lesson($course, 'Control');
        $users = [$generator->create_user(), $generator->create_user(), $generator->create_user()];
        $ids = array_map(static fn(stdClass $user): int => (int) $user->id, $users);
        $histories = array_map(fn(stdClass $user): array => $this->attempt($main, $user), $users);
        $control = $this->attempt($other, $users[0]);
        $storage = get_file_storage();
        $snapshots = [];
        foreach ([[$main, $histories[0]], [$main, $histories[2]], [$other, $control]] as [$owner, $history]) {
            $attemptid = $history['smoothlingua_attempt'];
            $partid = $DB->insert_record('smoothlingua_attemptpart', [
                'attemptid' => $attemptid, 'partno' => 1, 'payload' => '{}',
            ]);
            $file = $storage->create_file_from_string([
                'contextid' => $owner->context->id, 'component' => self::COMPONENT, 'filearea' => 'attemptasset',
                'itemid' => $attemptid, 'filepath' => '/', 'filename' => 'a1.png',
            ], 'Shared bytes');
            $snapshots[] = [$partid, $file];
        }

        provider::delete_data_for_users(new approved_userlist($main->context, self::COMPONENT, []));
        provider::delete_data_for_users(new approved_userlist($main->context, 'mod_page', $ids));
        foreach ($histories as $history) {
            $this->assert_history($history, true);
        }

        $approved = new approved_userlist($main->context, self::COMPONENT, [$ids[0], $ids[1]]);
        provider::delete_data_for_users($approved);
        $this->assert_history($histories[0], false);
        $this->assert_history($histories[1], false);
        $this->assert_history($histories[2], true);
        $this->assert_history($control, true);
        foreach ($snapshots as $index => [$partid, $file]) {
            self::assertSame($index !== 0, $DB->record_exists('smoothlingua_attemptpart', ['id' => $partid]));
            $stored = $storage->get_file_by_id($file->get_id());
            if ($index === 0) {
                self::assertFalse($stored);
                self::assertFalse($storage->file_exists(
                    $main->context->id, self::COMPONENT, 'attemptasset', $file->get_itemid(), '/', '.',
                ));
            } else {
                self::assertInstanceOf(\stored_file::class, $stored);
                self::assertSame('Shared bytes', $stored->get_content());
            }
        }

        $stale = new approved_userlist($main->context, self::COMPONENT, [$ids[2]]);
        $cmid = (int) $main->context->instanceid;
        \core\context_helper::delete_instance(CONTEXT_MODULE, $cmid);
        $replacement = module::instance($cmid);
        self::assertNotEquals($main->context->id, $replacement->id);
        provider::delete_data_for_users($stale);
        provider::delete_data_for_all_users_in_context($main->context);
        $this->assert_history($histories[2], true);

        $leftover = $storage->create_file_from_string([
            'contextid' => $replacement->id, 'component' => self::COMPONENT, 'filearea' => 'attemptasset',
            'itemid' => $histories[0]['smoothlingua_attempt'], 'filepath' => '/', 'filename' => 'leftover.png',
        ], 'Residual file bytes');
        provider::delete_data_for_all_users_in_context($replacement);
        self::assertFalse($storage->get_file_by_id($leftover->get_id()));
        $this->assert_history($histories[2], false);
        $this->assert_history($control, true);
    }

    /** До штатной пометки курса Privacy не может заимствовать его блокировку удаления. */
    public function test_course_delete_dispatch_owns_course_while_history_is_live(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        set_config('categorybinenable', 0, 'tool_recyclebin');
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_user();
        $main = $this->lesson($course, 'Deleting');
        $history = $this->attempt($main, $student);
        $approved = new approved_contextlist($student, self::COMPONENT, [$main->context->id]);
        $errorcode = null;
        $surviving = [];
        $this->redirectHook(before_course_deleted::class, function (before_course_deleted $hook) use (
            $approved, $history, $course, &$errorcode, &$surviving
        ): void {
            global $DB;
            self::assertEquals($course->id, $hook->course->id);
            try {
                provider::delete_data_for_user($approved);
            } catch (\moodle_exception $exception) {
                $errorcode = $exception->errorcode;
            }
            foreach ($history as $table => $id) {
                $surviving[$table] = $DB->record_exists($table, ['id' => $id]);
            }
        });
        try {
            self::assertTrue(delete_course($course, false, false));
        } finally {
            $this->stopHookRedirections();
        }
        self::assertSame('importdefer_lock', $errorcode);
        self::assertSame(array_fill_keys(array_keys($history), true), $surviving);
        $this->assert_history($history, false);
    }

    /** Создаёт журнал с персональным именем ZIP и уникальной связью черновика. */
    private function job(stdClass $course, stdClass $user, bool $finished): int {
        global $DB;

        return (int) $DB->insert_record('smoothlingua_import', [
            'userid' => $user->id, 'courseid' => $course->id, 'draftitemid' => file_get_unused_draft_itemid(),
            'zipname' => 'source.zip', 'zipbytes' => 3, 'mode' => 'add',
            'phase' => $finished ? 'cleaning' : 'preparing', 'status' => $finished ? 'done' : 'queued',
            'timefinished' => $finished ? 110 : null, 'timecleaned' => $finished ? 120 : null,
            'timecreated' => 100, 'timemodified' => 120,
        ]);
    }

    /** Оставляет строящуюся ревизию под управлением настоящего плана импорта. */
    private function stage(int $jobid): int {
        global $DB;

        $scope = $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $jobid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
        ]);
        $plan = $DB->insert_record('smoothlingua_imp_lesson', [
            'importid' => $jobid, 'planscopeid' => $scope, 'sourceid' => 'New', 'sourcekey' => identity::lesson_key('New'),
            'entryname' => 'lesson.json', 'version' => 1, 'title' => 'New', 'linecount' => 1,
            'sourcecreatedat' => '2026-01-01T00:00:00Z', 'sortindex' => 0, 'status' => 'planned',
        ]);
        return staging::begin((int) $plan, '1.0');
    }

    /** Уже одобренный системный запрос переживает очистку журнала и отменяет только собственный живой импорт. */
    public function test_system_approval_survives_retention_and_preserves_staged_cleanup(): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $actor = $generator->create_user();
        $other = $generator->create_user();
        $old = $this->job($course, $actor, true);
        $active = $this->job($course, $actor, false);
        $foreign = $this->job($course, $other, false);
        $content = $this->stage($active);
        $system = system::instance();
        $zip = [
            'contextid' => $system->id, 'component' => self::COMPONENT, 'filearea' => 'importzip',
            'filepath' => '/', 'filename' => 'source.zip',
        ];
        $fs = get_file_storage();
        $fs->create_file_from_string($zip + ['itemid' => $active], 'ZIP');
        $fs->create_file_from_string($zip + ['itemid' => $foreign], 'ZIP');
        foreach ([$active => $actor, $foreign => $other] as $jobid => $author) {
            $DB->update_record('smoothlingua_import', [
                'id' => $jobid, 'newfullname' => 'Planned course', 'newsummary' => '@@PLUGINFILE@@/summary.txt',
                'newsummaryformat' => FORMAT_PLAIN, 'coursevisible' => 0,
            ]);
            $fs->create_file_from_string(
                ['filearea' => 'importsummary', 'filename' => 'summary.txt', 'itemid' => $jobid] + $zip,
                'summary-by-' . $author->id,
            );
            $DB->insert_record('smoothlingua_imp_notice', [
                'importid' => $jobid, 'recipientid' => $author->id, 'eventkind' => 'needschoice', 'occurrenceid' => 1,
                'status' => 'pending', 'nextattempt' => 121, 'timecreated' => 120, 'timemodified' => 120, 'attempts' => 0,
            ]);
        }
        $approved = new approved_contextlist($actor, self::COMPONENT, [$system->id]);

        $lock = deletion_fence::lock_course((int) $course->id, 0, 300);
        self::assertNotFalse($lock);
        try {
            retention::purge(200);
            self::assertTrue($DB->record_exists('smoothlingua_import', ['id' => $old]));
        } finally {
            $lock->release();
        }
        retention::purge(200);
        self::assertFalse($DB->record_exists('smoothlingua_import', ['id' => $old]));
        provider::delete_data_for_user($approved);
        provider::delete_data_for_user($approved);

        $job = $DB->get_record('smoothlingua_import', ['id' => $active], '*', MUST_EXIST);
        self::assertEquals($CFG->siteguest, $job->userid);
        self::assertSame('cleaning', $job->phase);
        self::assertSame('failed', $job->terminaltarget);
        self::assertSame('', $job->zipname);
        self::assertTrue($DB->record_exists('smoothlingua_imp_piece', ['id' => $job->activepieceid, 'importid' => $active]));
        self::assertTrue($DB->record_exists('smoothlingua_content', ['id' => $content, 'status' => 'building']));
        self::assertFalse($fs->file_exists($system->id, self::COMPONENT, 'importzip', $active, '/', 'source.zip'));
        self::assertNull($job->newsummary);
        self::assertNull($job->newsummaryformat);
        self::assertFalse($fs->file_exists($system->id, self::COMPONENT, 'importsummary', $active, '/', 'summary.txt'));
        self::assertTrue($fs->file_exists($system->id, self::COMPONENT, 'importsummary', $foreign, '/', 'summary.txt'));
        self::assertFalse($DB->record_exists('smoothlingua_imp_notice', ['importid' => $active]));
        self::assertTrue($DB->record_exists('smoothlingua_imp_notice', ['importid' => $foreign, 'status' => 'pending']));
        $control = $DB->get_record('smoothlingua_import', ['id' => $foreign], '*', MUST_EXIST);
        self::assertEquals($other->id, $control->userid);
        self::assertSame('queued', $control->status);
        $file = $fs->get_file($system->id, self::COMPONENT, 'importzip', $foreign, '/', 'source.zip');
        self::assertNotFalse($file);
        self::assertSame('ZIP', $file->get_content());
        self::assertSame([], provider::get_contexts_for_userid((int) $actor->id)->get_contextids());
    }
}
