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

namespace mod_smoothlingua\local\player;

use core\context\module;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\preference\profile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * Проверяет наследование и область локальных флажков плеера.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(preferences::class)]
final class preferences_test extends \advanced_testcase {
    /** @var array<string, bool> Исходное состояние четырёх флажков. */
    private const array DEFAULT_FLAGS = [
        'hidecompleted' => false,
        'autoexpand' => false,
        'expandmedia' => false,
        'subtitles' => false,
    ];

    /** Готовит штатные транзакции для операций, согласованных через Moodle Lock API. */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/course/lib.php');
    }

    /** @return array<string, array{string}> Имена независимых флажков. */
    public static function flags(): array {
        return [
            'скрытие пройденных' => ['hidecompleted'],
            'раскрытие карточек' => ['autoexpand'],
            'раскрытие медиа' => ['expandmedia'],
            'субтитры' => ['subtitles'],
        ];
    }

    /**
     * Проверяет отсутствие записей при чтении и приоритет явного локального нуля.
     *
     * @param string $flag Проверяемый флажок.
     */
    #[DataProvider('flags')]
    public function test_explicit_false_survives_profile_changes(string $flag): void {
        global $DB;

        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $lesson = $this->create_published_lesson($courseid, 'Source');
        $userid = (int) $this->create_student($courseid)->id;
        $this->setUser($userid);
        $cm = get_fast_modinfo($courseid)->get_cm($lesson['cmid']);
        $lessonid = $lesson['lessonid'];

        $this->assert_flags(self::DEFAULT_FLAGS, $lessonid, $userid);
        self::assertNull(get_user_preferences('smoothlingua_' . $flag));
        $profileflags = [$flag => true] + self::DEFAULT_FLAGS;
        profile::set_player($userid, $profileflags + ['navigation' => 'panel']);
        $this->assert_flags($profileflags, $lessonid, $userid);
        self::assertSame(0, $DB->count_records('smoothlingua_player_pref'));

        self::assertFalse(preferences::save($cm, $userid, $flag, false));
        self::assertFalse(preferences::save($cm, $userid, $flag, false));
        self::assertSame('1', get_user_preferences('smoothlingua_' . $flag));
        self::assertSame('panel', get_user_preferences('smoothlingua_navigationmode'));
        $this->assert_flags(self::DEFAULT_FLAGS, $lessonid, $userid);

        $changedprofile = array_fill_keys(array_keys(self::DEFAULT_FLAGS), true);
        profile::set_player($userid, $changedprofile + ['navigation' => 'contents']);
        $this->assert_flags([$flag => false] + $changedprofile, $lessonid, $userid);
        self::assertSame('0', $this->stored_value($lessonid, $userid, $flag));
        self::assertSame(1, $DB->count_records('smoothlingua_player_pref'));
    }

    /** Проверяет обновление исходно выключенного флажка при наличии второй локальной настройки. */
    public function test_save_updates_only_the_selected_flag_when_it_returns_to_inherited_false(): void {
        global $DB;

        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $lesson = $this->create_published_lesson($courseid, 'Source');
        $userid = (int) $this->create_student($courseid)->id;
        $this->setUser($userid);
        $cm = get_fast_modinfo($courseid)->get_cm($lesson['cmid']);
        $lessonid = $lesson['lessonid'];

        $this->assert_flags(self::DEFAULT_FLAGS, $lessonid, $userid);
        self::assertTrue(preferences::save($cm, $userid, 'subtitles', true));
        $this->assert_flags(['subtitles' => true] + self::DEFAULT_FLAGS, $lessonid, $userid);
        self::assertSame('1', $this->stored_value($lessonid, $userid, 'subtitles'));
        self::assertTrue(preferences::save($cm, $userid, 'expandmedia', true));
        self::assertFalse(preferences::save($cm, $userid, 'subtitles', false));
        self::assertSame('0', $this->stored_value($lessonid, $userid, 'subtitles'));
        self::assertNull(get_user_preferences('smoothlingua_subtitles'));

        profile::set_player($userid, ['subtitles' => true] + self::DEFAULT_FLAGS + ['navigation' => 'contents']);
        $this->assert_flags(['expandmedia' => true] + self::DEFAULT_FLAGS, $lessonid, $userid);
        self::assertSame('1', $this->stored_value($lessonid, $userid, 'expandmedia'));
        self::assertSame(2, $DB->count_records('smoothlingua_player_pref'));
    }

    /** Проверяет независимость пользователей, уроков одного курса и экземпляров с общим исходным ID. */
    public function test_local_values_are_isolated_by_lesson_and_owner(): void {
        global $DB;

        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $othercourseid = (int) $this->getDataGenerator()->create_course()->id;
        $lesson = $this->create_published_lesson($courseid, 'Shared source');
        $sibling = $this->create_published_lesson($courseid, 'Another source');
        $copy = $this->create_published_lesson($othercourseid, 'Shared source');
        $ownerid = (int) $this->create_student($courseid, $othercourseid)->id;
        $peerid = (int) $this->create_student($courseid, $othercourseid)->id;

        $this->setUser($ownerid);
        $ownercm = get_fast_modinfo($courseid)->get_cm($lesson['cmid']);
        self::assertTrue(preferences::save($ownercm, $ownerid, 'hidecompleted', true));
        $this->assert_flags(self::DEFAULT_FLAGS, $sibling['lessonid'], $ownerid);
        $this->assert_flags(self::DEFAULT_FLAGS, $copy['lessonid'], $ownerid);

        $this->setUser($peerid);
        $peercm = get_fast_modinfo($courseid)->get_cm($lesson['cmid']);
        $this->assert_flags(self::DEFAULT_FLAGS, $lesson['lessonid'], $peerid);
        self::assertTrue(preferences::save($peercm, $peerid, 'expandmedia', true));
        $this->assert_flags(['expandmedia' => true] + self::DEFAULT_FLAGS, $lesson['lessonid'], $peerid);
        $this->assert_flags(self::DEFAULT_FLAGS, $sibling['lessonid'], $peerid);
        $this->assert_flags(self::DEFAULT_FLAGS, $copy['lessonid'], $peerid);

        $this->setUser($ownerid);
        $this->assert_flags(['hidecompleted' => true] + self::DEFAULT_FLAGS, $lesson['lessonid'], $ownerid);
        self::assertSame(2, $DB->count_records('smoothlingua_player_pref'));
    }

    /**
     * Создаёт реальную связь курса, опубликованного урока, экземпляра и CM.
     *
     * @param int $courseid Курс назначения.
     * @param string $sourceid Исходный ID урока.
     * @return array{cmid: int, lessonid: int} Идентификаторы живого CM и устойчивого урока.
     */
    private function create_published_lesson(int $courseid, string $sourceid): array {
        global $DB;

        $lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $lessonid, 'version' => 1, 'formatversion' => '1.0', 'title' => $sourceid,
            'linecount' => 1, 'sourcecreatedat' => '2026-01-01T00:00:00Z', 'status' => 'published',
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $lessonid]);
        $instanceid = (int) $DB->insert_record('smoothlingua', [
            'course' => $courseid, 'lessonid' => $lessonid, 'name' => $sourceid,
            'timecreated' => 1, 'timemodified' => 1,
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $courseid, 'instance' => $instanceid, 'visible' => 1,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($courseid, $cmid, 0);
        module::instance($cmid);
        return ['cmid' => $cmid, 'lessonid' => $lessonid];
    }

    /**
     * Создаёт учащегося с действующей записью на каждый указанный курс.
     *
     * @param int ...$courseids ID курсов.
     * @return stdClass Запись пользователя Moodle.
     */
    private function create_student(int ...$courseids): stdClass {
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        foreach ($courseids as $courseid) {
            self::assertTrue($generator->enrol_user($student->id, $courseid, 'student'));
        }
        return $student;
    }

    /**
     * Сравнивает булевы флажки без зависимости от порядка ключей.
     *
     * @param array<string, bool> $expected Ожидаемая карта из четырёх ключей.
     * @param int $lessonid Устойчивый ID урока.
     * @param int $userid Владелец области.
     */
    private function assert_flags(array $expected, int $lessonid, int $userid): void {
        $actual = preferences::effective($lessonid, $userid);
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
    }

    /**
     * Получает обязательное локальное значение для проверки физического хранения.
     *
     * @param int $lessonid Устойчивый ID урока.
     * @param int $userid Владелец строки.
     * @param string $flag Ключ флажка.
     * @return string Значение целого поля в строковом представлении.
     */
    private function stored_value(int $lessonid, int $userid, string $flag): string {
        global $DB;

        return (string) $DB->get_field('smoothlingua_player_pref', 'value', compact('lessonid', 'userid', 'flag'), MUST_EXIST);
    }
}
