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

namespace mod_smoothlingua\local\preference;

use advanced_testcase;
use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use core\url;
use mod_smoothlingua\form\meeting_preferences;
use mod_smoothlingua\form\player_preferences;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет хранение личных значений и привязку POST к форме нужного раздела.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(profile::class)]
#[CoversClass(meeting_preferences::class)]
#[CoversClass(player_preferences::class)]
final class profile_test extends advanced_testcase {
    /** @var array{startminute: null, durationmins: null} Значения нового профиля для встреч. */
    private const array MEETING_DEFAULTS = ['startminute' => null, 'durationmins' => null];

    /** @var array{hidecompleted: bool, autoexpand: bool, expandmedia: bool, subtitles: bool, navigation: string} Настройки. */
    private const array PLAYER_DEFAULTS = [
        'hidecompleted' => false,
        'autoexpand' => false,
        'expandmedia' => false,
        'subtitles' => false,
        'navigation' => 'contents',
    ];

    /** GET обеих форм и чистое чтение нового профиля оставляют хранилище пустым. */
    public function test_unconfigured_profile_reads_defaults_without_creating_rows(): void {
        global $DB;

        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $this->setUser($owner);
        $ownerid = (int) $owner->id;

        $meeting = profile::get_meeting($ownerid);
        $player = profile::get_player($ownerid);
        self::assertSame(null, $meeting['startminute']);
        self::assertSame(null, $meeting['durationmins']);
        foreach (self::PLAYER_DEFAULTS as $key => $value) {
            self::assertSame($value, $player[$key]);
        }
        $meetingform = new meeting_preferences(new url('/mod/smoothlingua/preferences.php', ['section' => 'meeting']), $meeting);
        $playerform = new player_preferences(new url('/mod/smoothlingua/preferences.php', ['section' => 'player']), $player);
        self::assertNull($meetingform->get_data());
        self::assertNull($playerform->get_data());
        foreach (array_keys(profile::definitions()) as $name) {
            self::assertFalse($DB->record_exists('user_preferences', ['userid' => $ownerid, 'name' => $name]));
        }
    }

    /** Два владельца сохраняют разные значения, а сброс встречи не затрагивает плеер или другого владельца. */
    public function test_preferences_persist_across_users_and_sections(): void {
        $this->resetAfterTest();
        $first = $this->getDataGenerator()->create_user();
        $second = $this->getDataGenerator()->create_user();
        $firstid = (int) $first->id;
        $secondid = (int) $second->id;
        $firstplayer = [
            'hidecompleted' => true, 'autoexpand' => false, 'expandmedia' => true, 'subtitles' => false, 'navigation' => 'panel',
        ];
        $secondplayer = [
            'hidecompleted' => false, 'autoexpand' => true, 'expandmedia' => false, 'subtitles' => true, 'navigation' => 'contents',
        ];

        $this->setUser($first);
        profile::set_meeting($firstid, 0, 45);
        profile::set_player($firstid, $firstplayer);
        self::assertSame('0', get_user_preferences('smoothlingua_meeting_startminute', null, $firstid));
        self::assertSame('0', get_user_preferences('smoothlingua_autoexpand', null, $firstid));

        $this->setUser($second);
        self::assertEquals(self::MEETING_DEFAULTS, profile::get_meeting($secondid));
        self::assertEquals(self::PLAYER_DEFAULTS, profile::get_player($secondid));
        profile::set_player($secondid, $secondplayer);
        profile::set_meeting($secondid, 1439, 1);

        $this->setUser($first);
        $firstmeeting = profile::get_meeting($firstid);
        self::assertSame(0, $firstmeeting['startminute']);
        self::assertSame(45, $firstmeeting['durationmins']);
        self::assertEquals($firstplayer, profile::get_player($firstid));
        profile::set_meeting($firstid, null, 45);
        self::assertNull(get_user_preferences('smoothlingua_meeting_startminute', null, $firstid));
        self::assertSame('45', get_user_preferences('smoothlingua_meeting_duration', null, $firstid));
        profile::set_meeting($firstid, 0, null);
        self::assertSame('0', get_user_preferences('smoothlingua_meeting_startminute', null, $firstid));
        self::assertNull(get_user_preferences('smoothlingua_meeting_duration', null, $firstid));
        profile::set_meeting($firstid, null, null);
        self::assertEquals(self::MEETING_DEFAULTS, profile::get_meeting($firstid));
        self::assertEquals($firstplayer, profile::get_player($firstid));

        $this->setUser($second);
        $secondmeeting = profile::get_meeting($secondid);
        self::assertSame(1439, $secondmeeting['startminute']);
        self::assertSame(1, $secondmeeting['durationmins']);
        self::assertEquals($secondplayer, profile::get_player($secondid));
    }

    /** Чтение игнорирует сохранённые строки за пределами домена каждого предпочтения. */
    public function test_reads_only_valid_values_from_moodle_storage(): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $this->setUser($owner);
        set_user_preferences([
            'smoothlingua_meeting_startminute' => '1e0',
            'smoothlingua_meeting_duration' => '-1',
            'smoothlingua_hidecompleted' => 'true',
            'smoothlingua_autoexpand' => '01',
            'smoothlingua_expandmedia' => '2',
            'smoothlingua_subtitles' => 'on',
            'smoothlingua_navigationmode' => 'panel!',
        ]);
        $meeting = profile::get_meeting((int) $owner->id);
        $player = profile::get_player((int) $owner->id);
        foreach (self::MEETING_DEFAULTS as $key => $value) {
            self::assertSame($value, $meeting[$key]);
        }
        foreach (self::PLAYER_DEFAULTS as $key => $value) {
            self::assertSame($value, $player[$key]);
        }
        self::assertSame('panel!', get_user_preferences('smoothlingua_navigationmode'));
    }

    /** @return array<string, array{array<string, mixed>, ?string}> Исходное поле и ожидаемый режим. */
    public static function navigation_form_submissions(): array {
        return [
            'содержание' => [['navigationmode' => 'contents'], 'contents'],
            'панель' => [['navigationmode' => 'panel'], 'panel'],
            'маркер без поля' => [[], null],
            'пустая строка' => [['navigationmode' => ''], null],
            'чужой регистр' => [['navigationmode' => 'Panel'], null],
            'добавленный перевод строки' => [['navigationmode' => "panel\n"], null],
            'лишний символ' => [['navigationmode' => 'panel!'], null],
            'неизвестный режим' => [['navigationmode' => 'other'], null],
            'одно значение в массиве' => [['navigationmode' => ['panel']], null],
            'два допустимых значения' => [['navigationmode' => ['contents', 'panel']], null],
            'повтор допустимого значения' => [['navigationmode' => ['panel', 'panel']], null],
        ];
    }

    /**
     * QuickForm принимает оба точных режима и отклоняет недопустимое исходное поле.
     *
     * @param array<string, mixed> $navigation Поле отправленной формы или его отсутствие.
     * @param string|null $expected Допустимый режим либо ожидание отказа формы.
     */
    #[DataProvider('navigation_form_submissions')]
    public function test_player_form_checks_raw_navigation(array $navigation, ?string $expected): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $this->setUser($owner);
        $userid = (int) $owner->id;
        $before = profile::get_player($userid);
        player_preferences::mock_submit($navigation + [
            'section' => 'player', 'hidecompleted' => '1', 'autoexpand' => '0', 'expandmedia' => '1', 'subtitles' => '0',
        ]);
        $form = new player_preferences(new url('/mod/smoothlingua/preferences.php', ['section' => 'player']), $before);
        self::assertTrue($form->is_submitted());
        $data = $form->get_data();
        if ($expected === null) {
            self::assertNull($data);
        } else {
            self::assertInstanceOf(\stdClass::class, $data);
            $values = $form->values($data);
            ksort($values);
            self::assertSame([
                'autoexpand' => false,
                'expandmedia' => true,
                'hidecompleted' => true,
                'navigation' => $expected,
                'subtitles' => false,
            ], $values);
        }
        self::assertSame($before, profile::get_player($userid));
    }

    /** @return array<string, array{?string, string}> Переданный ключ и ожидаемый код ошибки Moodle. */
    public static function invalid_session_keys(): array {
        return [
            'ключ отсутствует' => [null, 'missingparam'],
            'ключ неверен' => ['invalid-test-key', 'invalidsesskey'],
        ];
    }

    /**
     * Forms API различает пропуск и неверный ключ и не меняет предпочтения владельца.
     *
     * @param string|null $submitted Переданный sesskey либо его отсутствие.
     * @param string $errorcode Код исключения Moodle.
     */
    #[DataProvider('invalid_session_keys')]
    public function test_player_form_rejects_post_with_invalid_session_key(?string $submitted, string $errorcode): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $this->setUser($owner);
        $userid = (int) $owner->id;
        profile::set_player($userid, self::PLAYER_DEFAULTS);
        $saved = get_user_preferences();
        player_preferences::mock_submit([
            'section' => 'player',
            'hidecompleted' => '1',
            'autoexpand' => '1',
            'expandmedia' => '1',
            'subtitles' => '1',
            'navigationmode' => 'panel',
        ]);
        if ($submitted === null) {
            unset($_POST['sesskey'], $_GET['sesskey']);
        } else {
            $_POST['sesskey'] = $submitted;
        }

        try {
            new player_preferences(new url('/mod/smoothlingua/preferences.php', ['section' => 'player']), self::PLAYER_DEFAULTS);
            self::fail('Форма должна отклонить запрос без действующего sesskey.');
        } catch (moodle_exception $exception) {
            self::assertSame($errorcode, $exception->errorcode);
            if ($errorcode === 'missingparam') {
                self::assertSame('sesskey', $exception->a);
            }
        }

        self::assertSame(self::PLAYER_DEFAULTS, profile::get_player($userid));
        self::assertSame($saved, get_user_preferences());
    }

    /** Ошибка режима оставляет все четыре флажка и прежний режим в хранилище. */
    public function test_invalid_navigation_write_preserves_player_preferences(): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $this->setUser($owner);
        $userid = (int) $owner->id;
        $before = [
            'hidecompleted' => true, 'autoexpand' => false, 'expandmedia' => true, 'subtitles' => false, 'navigation' => 'panel',
        ];
        profile::set_player($userid, $before);
        $saved = get_user_preferences();
        $changed = ['hidecompleted' => false, 'autoexpand' => true, 'expandmedia' => false, 'subtitles' => true];
        foreach ([[], ['navigation' => ''], ['navigation' => 'Panel'], ['navigation' => ['contents', 'panel']]] as $invalid) {
            try {
                profile::set_player($userid, $changed + $invalid);
                self::fail('Профиль принял некорректный режим навигации.');
            } catch (invalid_parameter_exception) {
                self::assertSame($before, profile::get_player($userid));
                self::assertSame($saved, get_user_preferences());
            }
        }
    }

    /** @return array<string, array{array<string, mixed>}> Пограничные значения полей встречи. */
    public static function invalid_meetings(): array {
        return [
            'только часы' => [['minute' => '']],
            'часы вне диапазона' => [['hour' => '24']],
            'минуты вне диапазона' => [['minute' => '60']],
            'длительность с экспонентой' => [['durationmins' => '1e0']],
            'длительность равна нулю' => [['durationmins' => '0']],
            'длительность задана массивом' => [['durationmins' => ['45']]],
        ];
    }

    /**
     * Серверная форма отклоняет недопустимый ввод, включая значения с допустимым числовым приведением.
     *
     * @param array<string, mixed> $changes Проверяемые поля.
     */
    #[DataProvider('invalid_meetings')]
    public function test_meeting_form_rejects_invalid_values(array $changes): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        meeting_preferences::mock_submit($changes + [
            'section' => 'meeting', 'hour' => '00', 'minute' => '00', 'durationmins' => '45',
        ]);
        $form = new meeting_preferences(
            new url('/mod/smoothlingua/preferences.php', ['section' => 'meeting']),
            self::MEETING_DEFAULTS,
        );
        self::assertTrue($form->is_submitted());
        self::assertNull($form->get_data());
    }

    /** Корректная форма принимает полночь, а посторонний параметр не попадает в значения раздела. */
    public function test_meeting_form_returns_only_its_validated_values(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        meeting_preferences::mock_submit([
            'section' => 'meeting', 'hour' => '00', 'minute' => '00', 'durationmins' => '45', 'navigationmode' => 'panel',
        ]);
        $form = new meeting_preferences(
            new url('/mod/smoothlingua/preferences.php', ['section' => 'meeting']),
            self::MEETING_DEFAULTS,
        );
        $data = $form->get_data();
        self::assertNotNull($data);
        $values = $form->values($data);
        self::assertEqualsCanonicalizing(['startminute', 'durationmins'], array_keys($values));
        self::assertSame(0, $values['startminute']);
        self::assertSame(45, $values['durationmins']);
    }

    /** Маркер формы одного раздела не подтверждает запись формы другого раздела. */
    public function test_forms_reject_the_other_sections_submission_marker(): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $this->setUser($owner);
        $fields = [
            'hour' => '0', 'minute' => '0', 'durationmins' => '45', 'navigationmode' => 'panel',
            'hidecompleted' => '1', 'autoexpand' => '1', 'expandmedia' => '1', 'subtitles' => '1',
        ];
        player_preferences::mock_submit(['section' => 'meeting'] + $fields);
        $meeting = new meeting_preferences(
            new url('/mod/smoothlingua/preferences.php', ['section' => 'meeting']),
            self::MEETING_DEFAULTS,
        );
        self::assertFalse($meeting->is_submitted());
        self::assertNull($meeting->get_data());

        meeting_preferences::mock_submit(['section' => 'player'] + $fields);
        $player = new player_preferences(
            new url('/mod/smoothlingua/preferences.php', ['section' => 'player']),
            self::PLAYER_DEFAULTS,
        );
        self::assertFalse($player->is_submitted());
        self::assertNull($player->get_data());
    }
}
