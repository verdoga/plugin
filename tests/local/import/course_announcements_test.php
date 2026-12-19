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
 * Интеграционные проверки форумов Moodle при импорте ZIP.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\import;

use advanced_testcase;
use core\context\user;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use stored_file;

/** Проверяет штатные форумы Moodle при первом и повторном импорте ZIP. */
#[CoversClass(choices::class)]
final class course_announcements_test extends advanced_testcase {
    /** @var string Исходное название курса в обоих пакетах. */
    private const string COURSE = 'Announcement-free import';

    /** Подготавливает ненулевое системное значение и разрешает выполнение наблюдателей после фиксации. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        set_config('newsitems', 5, 'moodlecourse');
    }

    /** Новый курс не получает форум при создании и при штатном показе по завершении. */
    public function test_new_course_has_no_announcements_before_and_after_publication(): void {
        global $DB;

        $category = $this->getDataGenerator()->create_category();
        $importid = $this->submit_package(1);
        $this->confirm_course($importid, [
            'type' => 'createcourse',
            'fullname' => self::COURSE,
            'shortname' => 'announcement-free-import',
            'categoryid' => (int) $category->id,
            'visible' => true,
            'summaryeditor' => ['text' => '', 'format' => (int) FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()],
        ]);

        $created = $this->run_import($importid, 'createcourse');
        $courseid = (int) $created->courseid;
        self::assertGreaterThan(0, $courseid);
        self::assertNotNull($created->activepieceid);
        self::assertSame(0, (int) $DB->get_field('course', 'visible', ['id' => $courseid], MUST_EXIST));
        $this->assert_no_announcements($courseid);

        $finished = $this->run_import($importid);
        self::assertSame('done', $finished->status, "$finished->errorcode $finished->errorparams");
        self::assertSame($courseid, (int) $finished->courseid);
        self::assertSame(1, (int) $DB->get_field('course', 'visible', ['id' => $courseid], MUST_EXIST));
        $this->assert_no_announcements($courseid);
        $this->published_lesson($courseid, 1);
        self::assertSame(5, (int) get_config('moodlecourse', 'newsitems'));
    }

    /** Выбор существующего курса и замена урока сохраняют его форумы и сообщения. */
    public function test_existing_course_forums_survive_import_and_replacement(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['fullname' => 'Existing forum course', 'format' => 'topics', 'newsitems' => 5]);
        $courseid = (int) $course->id;
        $forum = $generator->create_module('forum', ['course' => $courseid, 'name' => 'Course discussion', 'type' => 'general']);
        $forumgenerator = $generator->get_plugin_generator('mod_forum');
        $discussion = $forumgenerator->create_discussion([
            'course' => $courseid,
            'forum' => $forum->id,
            'userid' => get_admin()->id,
            'name' => 'Existing topic',
            'subject' => 'Existing subject',
            'message' => '<p>Existing message</p>',
            'messageformat' => FORMAT_HTML,
        ]);
        $forumgenerator->create_post([
            'discussion' => $discussion->id,
            'parent' => $DB->get_field('forum_discussions', 'firstpost', ['id' => $discussion->id], MUST_EXIST),
            'userid' => get_admin()->id,
            'subject' => 'Existing reply',
            'message' => '<p>Existing reply message</p>',
            'messageformat' => FORMAT_HTML,
        ]);

        $before = $this->forum_snapshot($courseid);
        self::assertSame(5, $before['newsitems']);
        self::assertEqualsCanonicalizing(['general', 'news'], array_column($before['forums'], 'type'));
        self::assertEqualsCanonicalizing(array_keys($before['forums']), array_column($before['modules'], 'instance'));
        self::assertSame(['Existing topic'], array_column($before['discussions'], 'name'));
        self::assertSame(['<p>Existing message</p>', '<p>Existing reply message</p>'], array_column($before['posts'], 'message'));

        $lessonid = $this->import_into_existing_course($courseid, 1);
        self::assertEquals($before, $this->forum_snapshot($courseid));
        self::assertSame($lessonid, $this->import_into_existing_course($courseid, 2));
        self::assertEquals($before, $this->forum_snapshot($courseid));
    }

    /** Загружает ревизию одного и того же урока из ZIP в черновой области инициатора. */
    private function submit_package(int $version): int {
        $this->setAdminUser();
        $userid = (int) get_admin()->id;
        $lesson = [
            'id' => 'forum-import-lesson', 'title' => 'Imported lesson', 'subtitle' => null,
            'createdAt' => '2026-01-11T12:15:00Z', 'version' => $version, 'lineCount' => 3,
        ];
        $unit = [
            'title' => 'Imported unit',
            'lessons' => [$lesson + ['fileName' => 'l001.json', 'order' => '1']],
            'sections' => [],
        ];
        $manifest = [
            'formatVersion' => '1.0',
            'createdAt' => $lesson['createdAt'],
            'course' => ['title' => self::COURSE, 'unit' => $unit],
        ];
        $node = [
            'id' => 'intro', 'type' => 'text', 'flags' => (object) [], 'nodes' => [],
            'data' => [['type' => 'text', 'role' => 'body', 'value' => 'Read this.', 'answers' => [], 'hint' => '']],
        ];
        $page = ['id' => 'one', 'title' => 'Example', 'nodes' => [$node]];
        $document = ['formatVersion' => '1.0', 'document' => $lesson + ['pages' => [$page]]];
        $draft = file_get_unused_draft_itemid();
        $zip = get_file_packer('application/zip')->archive_to_storage([
            'manifest.json' => [json_encode($manifest, JSON_THROW_ON_ERROR)],
            'l001.json' => [json_encode($document, JSON_THROW_ON_ERROR)],
        ], user::instance($userid)->id, 'user', 'draft', $draft, '/', 'forum-import.zip', $userid);
        self::assertInstanceOf(stored_file::class, $zip);
        return submissions::accept($userid, $draft);
    }

    /**
     * Подтверждает действующую версию явного выбора цели.
     *
     * @param int $importid Задание импорта.
     * @param array<string, mixed> Значения формы выбора цели.
     */
    private function confirm_course(int $importid, array $choice): void {
        $waiting = $this->run_import($importid);
        self::assertSame('awaitingchoice', $waiting->status, "$waiting->errorcode $waiting->errorparams");
        self::assertSame('course', $waiting->pendingaction);
        self::assertNull($waiting->courseid);
        $this->setAdminUser();
        $userid = (int) get_admin()->id;
        self::assertSame('accepted', choices::submit($importid, $userid, (int) $waiting->choiceversion, $choice));
    }

    /**
     * Выполняет рабочие порции по сохранённым ID задач, включая фиксацию каждой транзакции.
     *
     * @param int $importid Задание импорта.
     * @param string|null $stopafterphase Операция, после которой надо сразу перечитать задание.
     * @return stdClass Задание после остановки, запроса выбора или завершения.
     */
    private function run_import(int $importid, ?string $stopafterphase = null): stdClass {
        global $DB;

        $criteria = ['id' => $importid];
        for ($count = 0; $count < 100; $count++) {
            $job = $DB->get_record('smoothlingua_import', $criteria, '*', MUST_EXIST);
            if ($job->activepieceid === null) {
                return $job;
            }
            $piece = $DB->get_record(
                'smoothlingua_imp_piece',
                ['id' => $job->activepieceid, 'importid' => $importid],
                'id, phase, taskid',
                MUST_EXIST,
            );
            worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + deadline::profile()['maxfreshworkns']);
            if ($piece->phase === $stopafterphase) {
                return $DB->get_record('smoothlingua_import', $criteria, '*', MUST_EXIST);
            }
        }
        self::fail("Импорт $importid не достиг ожидаемого состояния после 100 порций.");
    }

    /** Проверяет хранимый ноль и отсутствие форумов или их модулей у нового курса. */
    private function assert_no_announcements(int $courseid): void {
        global $DB;

        self::assertSame(0, (int) $DB->get_field('course', 'newsitems', ['id' => $courseid], MUST_EXIST));
        self::assertFalse($DB->record_exists('forum', ['course' => $courseid]));
        $forumid = $DB->get_field('modules', 'id', ['name' => 'forum'], MUST_EXIST);
        self::assertFalse($DB->record_exists('course_modules', ['course' => $courseid, 'module' => $forumid]));
    }

    /** Выбирает существующую цель и возвращает постоянный ID опубликованного урока. */
    private function import_into_existing_course(int $courseid, int $version): int {
        $importid = $this->submit_package($version);
        $this->confirm_course($importid, ['type' => 'course', 'courseid' => $courseid, 'visible' => null]);
        $finished = $this->run_import($importid);
        self::assertSame('done', $finished->status, "$finished->errorcode $finished->errorparams");
        self::assertSame($courseid, (int) $finished->courseid);
        return $this->published_lesson($courseid, $version);
    }

    /** Проверяет единственный урок курса, его текущую опубликованную ревизию и связь с активностью. */
    private function published_lesson(int $courseid, int $version): int {
        global $DB;

        $lessons = $DB->get_records('smoothlingua_lesson', ['courseid' => $courseid]);
        self::assertCount(1, $lessons);
        $lesson = reset($lessons);
        self::assertTrue($DB->record_exists('smoothlingua_content', [
            'id' => $lesson->currentcontentid, 'lessonid' => $lesson->id, 'status' => 'published', 'version' => $version,
        ]));
        self::assertTrue($DB->record_exists('smoothlingua', ['course' => $courseid, 'lessonid' => $lesson->id]));
        return (int) $lesson->id;
    }

    /** @return array Состояние настройки, записей форумов, их модулей, тем и сообщений в выбранном курсе. */
    private function forum_snapshot(int $courseid): array {
        global $DB;

        $moduleid = $DB->get_field('modules', 'id', ['name' => 'forum'], MUST_EXIST);
        $forums = $DB->get_records('forum', ['course' => $courseid], 'id');
        $discussions = $DB->get_records_list('forum_discussions', 'forum', array_keys($forums), 'id');
        return [
            'newsitems' => (int) $DB->get_field('course', 'newsitems', ['id' => $courseid], MUST_EXIST),
            'forums' => $forums,
            'modules' => $DB->get_records('course_modules', ['course' => $courseid, 'module' => $moduleid], 'id'),
            'discussions' => $discussions,
            'posts' => $DB->get_records_list('forum_posts', 'discussion', array_keys($discussions), 'id'),
        ];
    }
}
