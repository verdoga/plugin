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

namespace mod_smoothlingua\local\import;

use advanced_testcase;
use core\context\course;
use core\context\user;
use core_courseformat\base as course_format;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use ZipArchive;

/**
 * Проверяет срок курса при создании, публикации и повторном импорте ZIP.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(choices::class)]
#[CoversClass(finalization::class)]
final class course_enddate_test extends advanced_testcase {
    /** @var string Название курса в манифесте. */
    private const string COURSE_TITLE = 'Course duration package';

    /** @var int Настройка длительности курса в 30 дней. */
    private const int COURSE_DURATION = 2592000;

    /** Настраивает системный срок и запускает тест от имени администратора. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        set_config('courseenddateenabled', 1, 'moodlecourse');
        set_config('courseduration', self::COURSE_DURATION, 'moodlecourse');
    }

    /** @return array<string, array{int, bool}> Настройка даты окончания и итоговая видимость. */
    public static function course_defaults_provider(): array {
        return [
            'Дата по умолчанию включена, курс видимый' => [1, true],
            'Дата по умолчанию выключена, курс скрытый' => [0, false],
        ];
    }

    /**
     * Новый курс получает нулевую дату с момента создания и до конца публикации.
     *
     * @param int $defaultenabled Системное включение даты окончания.
     * @param bool $visible Итоговое состояние видимости курса.
     */
    #[DataProvider('course_defaults_provider')]
    public function test_new_course_has_no_end_date(int $defaultenabled, bool $visible): void {
        set_config('courseenddateenabled', $defaultenabled, 'moodlecourse');
        $importid = $this->submit_zip();
        $courseid = $this->create_import_course($importid, $visible);

        $created = $this->get_course_fields($courseid);
        self::assertSame(0, (int) $created->enddate);
        self::assertSame(0, (int) $created->visible);

        $this->finish_import($importid, $courseid);
        $published = $this->get_course_fields($courseid);
        self::assertSame(0, (int) $published->enddate);
        self::assertSame((int) $visible, (int) $published->visible);
    }

    /** Явная смена видимости существующего курса сохраняет его собственную дату. */
    public function test_existing_course_keeps_end_date_when_shown(): void {
        $startdate = time() + DAYSECS;
        $enddate = $startdate + 7 * DAYSECS;
        $target = $this->getDataGenerator()->create_course([
            'fullname' => 'Independent target', 'format' => 'topics', 'visible' => 0,
            'startdate' => $startdate, 'enddate' => $enddate,
        ]);
        $courseid = (int) $target->id;
        self::assertSame($enddate, (int) $this->get_course_fields($courseid)->enddate);

        $importid = $this->submit_zip();
        $this->choose_course($importid, ['type' => 'course', 'courseid' => $courseid, 'visible' => true]);
        self::assertSame($enddate, (int) $this->get_course_fields($courseid)->enddate);
        $this->finish_import($importid, $courseid);

        $published = $this->get_course_fields($courseid);
        self::assertSame($enddate, (int) $published->enddate);
        self::assertSame(1, (int) $published->visible);
    }

    /** Повторный импорт сохраняет дату, заданную администратором через Course API. */
    public function test_reimport_keeps_end_date_edited_by_admin(): void {
        global $CFG;

        require_once($CFG->dirroot . '/course/lib.php');
        $importid = $this->submit_zip();
        $courseid = $this->create_import_course($importid, true);
        $this->finish_import($importid, $courseid);
        self::assertSame(0, (int) $this->get_course_fields($courseid)->enddate);

        $startdate = time() + DAYSECS;
        $enddate = $startdate + 14 * DAYSECS;
        $this->setAdminUser();
        require_capability('moodle/course:update', course::instance($courseid));
        \update_course((object) ['id' => $courseid, 'startdate' => $startdate, 'enddate' => $enddate]);
        self::assertSame($enddate, (int) $this->get_course_fields($courseid)->enddate);

        $reimportid = $this->submit_zip(version: 2);
        $this->choose_course($reimportid, ['type' => 'course', 'courseid' => $courseid, 'visible' => null]);
        $this->finish_import($reimportid, $courseid);
        self::assertSame('replace', $this->get_job($reimportid)->mode);
        self::assertSame($enddate, (int) $this->get_course_fields($courseid)->enddate);
    }

    /** Weeks пересчитывает срок после добавления недели и сохраняет его при замене урока. */
    public function test_weeks_calculates_end_date_when_import_adds_section(): void {
        global $DB;

        set_config('forcetimezone', 'Europe/Paris');
        $startdate = (new \DateTimeImmutable('2027-10-25', \core_date::get_user_timezone_object()))->getTimestamp();
        $target = $this->getDataGenerator()->create_course([
            'fullname' => 'Weekly destination', 'format' => 'weeks', 'numsections' => 1,
            'startdate' => $startdate, 'automaticenddate' => 1,
        ]);
        $courseid = (int) $target->id;
        $conditions = ['course' => $courseid];
        $originalsections = $DB->get_records_menu('course_sections', $conditions, 'section ASC', 'section,id');
        self::assertSame([0, 1], array_keys($originalsections));
        $initialenddate = $this->assert_weeks_end_date($courseid, $startdate, 1);

        $choice = ['type' => 'course', 'courseid' => $courseid, 'visible' => null];
        $importid = $this->submit_zip();
        $this->choose_course($importid, $choice);
        $this->finish_import($importid, $courseid);
        self::assertSame('add', $this->get_job($importid)->mode);
        $sections = $DB->get_records_menu('course_sections', $conditions, 'section ASC', 'section,id');
        self::assertSame([0, 1, 2], array_keys($sections));
        self::assertSame($originalsections, array_slice($sections, 0, 2, true));
        self::assertSame('Unit', $DB->get_field('course_sections', 'name', ['id' => $sections[2]], MUST_EXIST));
        $enddate = $this->assert_weeks_end_date($courseid, $startdate, 2);
        self::assertGreaterThan($initialenddate, $enddate);

        $reimportid = $this->submit_zip(version: 2);
        $this->choose_course($reimportid, $choice);
        $this->finish_import($reimportid, $courseid);
        self::assertSame('replace', $this->get_job($reimportid)->mode);
        self::assertSame($sections, $DB->get_records_menu('course_sections', $conditions, 'section ASC', 'section,id'));
        self::assertSame($enddate, $this->assert_weeks_end_date($courseid, $startdate, 2));
    }

    /**
     * Сверяет режим, дату начала и вычисленный форматом конец последней недели.
     *
     * @param int $courseid ID целевого курса.
     * @param int $startdate Исходная дата начала.
     * @param int $lastsection Номер последней недели.
     * @return int Сохранённая дата окончания курса.
     */
    private function assert_weeks_end_date(int $courseid, int $startdate, int $lastsection): int {
        $stored = $this->get_course_fields($courseid);
        self::assertSame('weeks', $stored->format);
        self::assertSame($startdate, (int) $stored->startdate);
        course_format::reset_course_cache($courseid);
        $format = course_get_format($courseid);
        self::assertInstanceOf(\format_weeks::class, $format);
        $options = $format->get_format_options();
        self::assertSame(1, (int) $options['automaticenddate']);
        $enddate = (int) $stored->enddate;
        self::assertSame($format->get_section_dates($lastsection)->end, $enddate);
        return $enddate;
    }

    /**
     * Собирает ZIP и передаёт его из черновой области Moodle.
     *
     * @param int $version Ревизия урока с неизменным исходным ID.
     * @return int ID принятого задания.
     */
    private function submit_zip(int $version = 1): int {
        $userid = (int) get_admin()->id;
        $metadata = [
            'id' => 'course-duration-lesson', 'title' => 'Lesson', 'subtitle' => null,
            'createdAt' => '2026-01-11T12:15:00Z', 'lineCount' => 10, 'version' => $version,
        ];
        $filename = 'l001.json';
        $listed = $metadata + ['order' => '1', 'fileName' => $filename];
        $unit = ['title' => 'Unit', 'lessons' => [$listed], 'sections' => []];
        $manifest = [
            'formatVersion' => '1.0', 'createdAt' => $metadata['createdAt'],
            'course' => ['title' => self::COURSE_TITLE, 'unit' => $unit],
        ];
        $node = [
            'id' => 'body', 'type' => 'multifill', 'flags' => (object) [], 'nodes' => [],
            'data' => [['type' => 'text', 'role' => 'body', 'value' => '_____{answer}', 'answers' => [], 'hint' => '']],
        ];
        $page = ['id' => 'one', 'title' => null, 'nodes' => [$node]];
        $lesson = ['formatVersion' => '1.0', 'document' => $metadata + ['pages' => [$page]]];
        $path = make_request_directory() . '/package.zip';
        $archive = new ZipArchive();
        self::assertTrue($archive->open($path, ZipArchive::CREATE));
        self::assertTrue($archive->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        self::assertTrue($archive->addFromString($filename, json_encode($lesson, JSON_THROW_ON_ERROR)));
        self::assertTrue($archive->close());

        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_pathname([
            'contextid' => user::instance($userid)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draftid, 'filepath' => '/', 'filename' => 'package.zip', 'userid' => $userid,
        ], $path);
        return submissions::accept($userid, $draftid);
    }

    /**
     * Подтверждает создание и исполняет порцию, которая сохраняет ID скрытого курса.
     *
     * @param int $importid Задание импорта.
     * @param bool $visible Итоговая видимость.
     * @return int ID созданного курса.
     */
    private function create_import_course(int $importid, bool $visible): int {
        $category = $this->getDataGenerator()->create_category();
        $this->choose_course($importid, [
            'type' => 'createcourse', 'categoryid' => (int) $category->id,
            'fullname' => self::COURSE_TITLE, 'shortname' => 'import-duration', 'visible' => $visible,
            'summaryeditor' => ['text' => '', 'format' => (int) FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()],
        ]);
        $this->run_piece($this->reach($importid, 'createcourse'));
        $job = $this->get_job($importid);
        self::assertSame(1, (int) $job->createdcourse);
        self::assertGreaterThan(0, (int) $job->courseid);
        return (int) $job->courseid;
    }

    /**
     * Подтверждает цель в ответ на реальное ожидание после разбора манифеста.
     *
     * @param int $importid Задание импорта.
     * @param array $choice Выбор цели по контракту импорта.
     */
    private function choose_course(int $importid, array $choice): void {
        $this->run_piece($this->reach($importid, 'coursechoice'));
        $job = $this->get_job($importid);
        self::assertSame('awaitingchoice', $job->status, "$job->errorcode $job->errorparams");
        self::assertSame('course', $job->pendingaction);
        self::assertNull($job->courseid);
        $this->setAdminUser();
        $result = choices::submit($importid, (int) get_admin()->id, (int) $job->choiceversion, $choice);
        self::assertSame('accepted', $result);
    }

    /** Исполняет порции до заданной фазы и возвращает готовую порцию. */
    private function reach(int $importid, string $phase): stdClass {
        global $DB;

        for ($count = 0; $count < 1000; $count++) {
            $job = $this->get_job($importid);
            self::assertNotNull($job->activepieceid, "$phase: $job->status $job->errorcode $job->errorparams");
            $piece = $DB->get_record('smoothlingua_imp_piece', [
                'id' => $job->activepieceid, 'importid' => $importid,
            ], '*', MUST_EXIST);
            if ($piece->phase === $phase) {
                return $piece;
            }
            $this->run_piece($piece);
        }
        self::fail("Не достигнут этап $phase.");
    }

    /** Исполняет порцию с выданным очередью ID задачи и свежим бюджетом. */
    private function run_piece(stdClass $piece): void {
        worker::run((int) $piece->id, (int) $piece->taskid, hrtime(true) + deadline::profile()['maxfreshworkns']);
    }

    /** Проверяет завершённую публикацию в подтверждённом курсе. */
    private function finish_import(int $importid, int $courseid): void {
        $this->run_piece($this->reach($importid, 'finish'));
        $job = $this->get_job($importid);
        self::assertSame('done', $job->status, "$job->errorcode $job->errorparams");
        self::assertSame($courseid, (int) $job->courseid);
        self::assertNull($job->activepieceid);
    }

    /** Читает актуальную строку задания. */
    private function get_job(int $importid): stdClass {
        global $DB;

        return $DB->get_record('smoothlingua_import', ['id' => $importid], '*', MUST_EXIST);
    }

    /** Читает формат, даты и видимость из актуальной записи курса. */
    private function get_course_fields(int $courseid): stdClass {
        global $DB;

        return $DB->get_record('course', ['id' => $courseid], 'id,format,startdate,enddate,visible', MUST_EXIST);
    }
}
