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

use core\context\course;
use core\context\module;
use core\context\system;
use core\context\user;
use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\user_preference;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\user_preference_provider;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use mod_smoothlingua\local\preference\profile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет метаданные, экспорт и стирание личных предпочтений через Privacy API Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
final class display_preferences_test extends provider_testcase {
    /** @var string Компонент, которому принадлежат экспортируемые предпочтения. */
    private const string COMPONENT = 'mod_smoothlingua';

    /** @var array<string, string> Все профильные ключи с примерами фактически записанных строк. */
    private const array STORED = [
        'smoothlingua_meeting_startminute' => '0',
        'smoothlingua_meeting_duration' => '45',
        'smoothlingua_hidecompleted' => '0',
        'smoothlingua_autoexpand' => '1',
        'smoothlingua_expandmedia' => '0',
        'smoothlingua_subtitles' => '1',
        'smoothlingua_navigationmode' => 'panel',
    ];

    /** @var array<string, string> Независимые значения ядра и похожее имя вне каталога. */
    private const array UNRELATED = ['htmleditor' => 'tiny', 'smoothlingua_hidecompleted_extra' => 'unrelated'];

    /** Проверяет полные метаданные Preference API и наличие английских и русских описаний. */
    public function test_preference_metadata(): void {
        global $CFG;

        $this->resetAfterTest();
        self::assertTrue(is_subclass_of(provider::class, user_preference_provider::class));
        $collection = provider::get_metadata(new collection(self::COMPONENT));
        $declared = [];
        foreach ($collection->get_collection() as $item) {
            if ($item instanceof user_preference) {
                $name = $item->get_name();
                self::assertArrayNotHasKey($name, $declared);
                $declared[$name] = $item->get_summary();
            }
        }
        $expected = [];
        foreach (array_keys(self::STORED) as $name) {
            $expected[$name] = 'privacy:metadata:preference:' . substr($name, strlen('smoothlingua_'));
        }
        self::assertEquals($expected, $declared);
        self::assertEquals($expected, profile::privacy_metadata());

        // Регистрируем язык ядра, чтобы Moodle нашёл штатные русские строки плагина.
        $root = make_request_directory();
        $original = [$CFG->langotherroot, $CFG->langlocalroot, $CFG->langlist ?? null];
        $CFG->langotherroot = $CFG->langlocalroot = $root;
        $CFG->langlist = '';
        try {
            self::assertTrue(mkdir("$root/ru"));
            $config = "<?php\n\$string['thislanguage'] = 'Русский';\n";
            self::assertSame(strlen($config), file_put_contents("$root/ru/langconfig.php", $config));
            $strings = get_string_manager(true);
            $strings->reset_caches(true);
            self::assertTrue($strings->translation_exists('ru', false));
            foreach ($declared as $key) {
                $english = $strings->get_string($key, self::COMPONENT, null, 'en');
                $russian = $strings->get_string($key, self::COMPONENT, null, 'ru');
                self::assertNotSame('[[' . $key . ']]', $english);
                self::assertNotSame('[[' . $key . ']]', $russian);
                self::assertNotSame('', trim($english));
                self::assertNotSame('', trim($russian));
                self::assertNotSame($english, $russian, $key);
            }
        } finally {
            [$CFG->langotherroot, $CFG->langlocalroot] = $original;
            if ($original[2] === null) {
                unset($CFG->langlist);
            } else {
                $CFG->langlist = $original[2];
            }
            get_string_manager(true)->reset_caches(true);
            remove_dir($root);
        }
    }

    /** @return array<string, array{array<string, string>}> Реальные сочетания отсутствующих и записанных значений. */
    public static function stored_values(): array {
        return [
            'отсутствуют все значения' => [[]],
            'сохранены все значения' => [self::STORED],
            'сохранены только нули' => [array_filter(self::STORED, static fn(string $value): bool => $value === '0')],
            'сохранена неожиданная строка' => [['smoothlingua_navigationmode' => 'unexpected']],
        ];
    }

    /**
     * Экспортирует фактические строки только для запрошенного владельца.
     *
     * @param array<string, string> $stored Записанные предпочтения.
     */
    #[DataProvider('stored_values')]
    public function test_export_persisted_preferences(array $stored): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $requester = $this->getDataGenerator()->create_user();
        $this->setUser($requester);
        force_current_language('en');
        $other = array_fill_keys(array_keys(self::STORED), 'different-user');
        set_user_preferences($other);
        set_user_preferences($stored + self::UNRELATED, $owner->id);

        provider::export_user_preferences((int) $owner->id);
        $export = (array) writer::with_context(system::instance())->get_user_preferences(self::COMPONENT);
        self::assertEqualsCanonicalizing(array_keys($stored), array_keys($export));
        foreach ($stored as $name => $value) {
            self::assertSame($value, $export[$name]->value);
            self::assertSame(get_string(profile::privacy_metadata()[$name], self::COMPONENT), $export[$name]->description);
        }
        $this->assert_preferences((int) $owner->id, $stored + self::UNRELATED);
        $this->assert_preferences((int) $requester->id, $other);
    }

    /** Только точные ключи плагина сообщают Privacy API о личном контексте. */
    public function test_discovery_requires_at_least_one_exact_key_in_own_context(): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $peer = $this->getDataGenerator()->create_user();
        $ownercontext = user::instance($owner->id);
        $peercontext = user::instance($peer->id);
        set_user_preference('smoothlingua_meeting_startminute', '0', $owner->id);
        set_user_preferences(self::UNRELATED, $peer->id);

        self::assertEquals([$ownercontext->id], provider::get_contexts_for_userid((int) $owner->id)->get_contextids());
        self::assertSame([], provider::get_contexts_for_userid((int) $peer->id)->get_contextids());
        $owners = new userlist($ownercontext, self::COMPONENT);
        $peers = new userlist($peercontext, self::COMPONENT);
        provider::get_users_in_context($owners);
        provider::get_users_in_context($peers);
        self::assertEquals([$owner->id], $owners->get_userids());
        self::assertSame([], $peers->get_userids());
    }

    /** @return array<string, array{string}> Операции стирания согласованной области. */
    public static function erasure_operations(): array {
        return [
            'запрос владельца' => ['individual'],
            'запрос списка пользователей' => ['bulk'],
            'все пользователи в контексте' => ['all'],
        ];
    }

    /**
     * Очистка личного контекста убирает профиль владельца и сохраняет предпочтения за его пределами.
     *
     * @param string $operation Тип запроса Privacy API.
     */
    #[DataProvider('erasure_operations')]
    public function test_erase_only_requested_profile_preferences(string $operation): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $peer = $this->getDataGenerator()->create_user();
        $this->setUser($owner);
        $ownercontext = user::instance($owner->id);
        $stored = self::STORED + self::UNRELATED;
        set_user_preferences($stored, $owner->id);
        set_user_preferences($stored, $peer->id);
        $samecourse = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('page', ['course' => $samecourse->id]);

        foreach ([course::instance($samecourse->id), module::instance($activity->cmid)] as $context) {
            provider::delete_data_for_user(new approved_contextlist($owner, self::COMPONENT, [$context->id]));
            provider::delete_data_for_users(new approved_userlist($context, self::COMPONENT, [$owner->id]));
            provider::delete_data_for_all_users_in_context($context);
            $this->assert_preferences((int) $owner->id, $stored);
        }
        provider::delete_data_for_user(new approved_contextlist($peer, self::COMPONENT, [$ownercontext->id]));
        provider::delete_data_for_users(new approved_userlist($ownercontext, self::COMPONENT, [$peer->id]));
        $this->assert_preferences((int) $owner->id, $stored);
        $this->assert_preferences((int) $peer->id, $stored);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            match ($operation) {
                'individual' => provider::delete_data_for_user(
                    new approved_contextlist($owner, self::COMPONENT, [$ownercontext->id]),
                ),
                'bulk' => provider::delete_data_for_users(
                    new approved_userlist($ownercontext, self::COMPONENT, [$owner->id]),
                ),
                'all' => provider::delete_data_for_all_users_in_context($ownercontext),
            };
            $this->assert_preferences((int) $owner->id, self::UNRELATED);
            $this->assert_preferences((int) $peer->id, $stored);
            self::assertSame([], provider::get_contexts_for_userid((int) $owner->id)->get_contextids());
        }
    }

    /**
     * Сверяет только профильные и контрольные данные теста.
     *
     * @param int $userid Пользователь Moodle.
     * @param array<string, string> $expected Ожидаемые сохранённые строки.
     */
    private function assert_preferences(int $userid, array $expected): void {
        $keys = self::STORED + self::UNRELATED;
        $saved = array_intersect_key(get_user_preferences(null, null, $userid), $keys);
        self::assertEquals($expected, $saved);
    }
}
