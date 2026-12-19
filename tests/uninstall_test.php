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

namespace mod_smoothlingua;

use advanced_testcase;
use core\exception\moodle_exception;
use mod_smoothlingua\local\import\workspace_path;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../db/uninstall.php');

/**
 * Проверяет очистку настроек отдельным обработчиком деинсталляции.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('xmldb_smoothlingua_uninstall')]
final class uninstall_test extends advanced_testcase {
    /** @var string[] Точные ключи, удаляемые обработчиком. */
    private const array PREFERENCES = [
        'smoothlingua_hidecompleted', 'smoothlingua_autoexpand', 'smoothlingua_expandmedia', 'smoothlingua_subtitles',
        'smoothlingua_meeting_startminute', 'smoothlingua_meeting_duration', 'smoothlingua_navigationmode',
    ];

    /** @var list<string> Независимый список переключателей Message API по контракту выпуска. */
    private const array DISABLE_KEYS = [
        'mod_smoothlingua_speakingmessage_disable', 'mod_smoothlingua_meetingnotification_disable',
        'mod_smoothlingua_importnotification_disable', 'mod_smoothlingua_peerreviewcompleted_disable',
        'mod_smoothlingua_teacherreviewcompleted_disable',
    ];

    /** Открывает сеанс администратора в тестовой установке. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /** Удаляет семь ключей профиля с обновлением текущей сессии и пять переключателей уведомлений. */
    #[DataProvider('spool_states')]
    public function test_cleans_preferences(bool $emptyspool): void {
        global $USER, $DB;

        $other = $this->getDataGenerator()->create_user();
        $control = 'smoothlingua_autoexpand_extra';
        set_user_preferences(array_combine(self::PREFERENCES, ['0', '1', '1', '0', '0', '30', 'panel']) + [$control => 'current'], $USER);
        set_user_preferences(array_combine(self::PREFERENCES, ['1', '0', '0', '1', '480', '45', 'contents']) + [$control => 'other'], $other);
        self::assertSame('0', get_user_preferences(self::PREFERENCES[0]));
        self::assertSame('0', get_user_preferences(self::PREFERENCES[1], null, $other));

        $foreignkey = 'moodle_instantmessage_disable';
        $similarkey = 'mod_smoothlingua_importnotification_disable_extra';
        foreach ([...self::DISABLE_KEYS, $foreignkey, $similarkey] as $key) {
            set_config($key, 1, 'message');
            self::assertSame('1', get_config('message', $key));
        }
        $spool = workspace_path::spool();
        if ($emptyspool) {
            self::assertTrue(mkdir($spool, 0700, true));
        }
        self::assertTrue(xmldb_smoothlingua_uninstall());
        self::assertDirectoryDoesNotExist($spool);
        foreach (self::PREFERENCES as $name) {
            self::assertFalse($DB->record_exists('user_preferences', ['name' => $name]));
            self::assertNull(get_user_preferences($name));
            self::assertNull(get_user_preferences($name, null, (int) $other->id));
        }
        self::assertSame('current', get_user_preferences($control));
        self::assertSame('other', get_user_preferences($control, null, (int) $other->id));
        foreach (self::DISABLE_KEYS as $key) {
            self::assertFalse(get_config('message', $key), $key);
        }
        self::assertSame('1', get_config('message', $foreignkey));
        self::assertSame('1', get_config('message', $similarkey));
        self::assertTrue(xmldb_smoothlingua_uninstall());
    }

    /** @return array<string, array{bool}> Начальные состояния рабочей области. */
    public static function spool_states(): array {
        return ['отсутствует' => [false], 'пустой' => [true]];
    }

    /** Опасный корень оставляет контрольный файл и настройки до успешного повтора. */
    public function test_failed_cleanup_can_be_retried(): void {
        $spool = workspace_path::spool();
        $otherdir = make_request_directory();
        file_put_contents($otherdir . '/keep', 'fixture');
        if (!is_dir(dirname($spool))) {
            self::assertTrue(mkdir(dirname($spool), 0700, true));
        }
        if (!@symlink($otherdir, $spool)) {
            self::markTestSkipped('Символьные ссылки недоступны.');
        }
        set_user_preference(self::PREFERENCES[1], '0');
        try {
            xmldb_smoothlingua_uninstall();
            self::fail('Ожидался отказ при символьной ссылке вместо корня рабочей области.');
        } catch (moodle_exception $failure) {
            self::assertSame('cannotdeletefile', $failure->errorcode);
            self::assertSame('0', get_user_preferences(self::PREFERENCES[1]));
            self::assertSame('fixture', file_get_contents($otherdir . '/keep'));
        } finally {
            unlink($spool);
        }
        self::assertTrue(xmldb_smoothlingua_uninstall());
        self::assertNull(get_user_preferences(self::PREFERENCES[1]));
    }
}
