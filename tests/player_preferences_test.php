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

use core\context\course as course_context;
use core\context\system;
use core\context\user as user_context;
use core\navigation\navigation_node;
use core\tests\router\route_testcase;
use core\url;
use core\user;
use core_user\route\api\preferences;
use GuzzleHttp\Psr7\Utils;
use mod_smoothlingua\local\preference\profile;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

/**
 * Проверяет навигацию, регистрацию и штатный маршрут личных предпочтений Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('mod_smoothlingua_user_preferences')]
#[CoversFunction('mod_smoothlingua_extend_navigation_user_settings')]
final class player_preferences_test extends route_testcase {
    /** @return array<string, array{string, list<string>, list<string>}> Ключи и допустимые и недопустимые строки. */
    public static function preference_values(): array {
        return [
            'полночь и последняя минута' => [
                'smoothlingua_meeting_startminute', ['0', '1439'], ['-1', '1440', '1e0', '1.5', '9999999999999999999999'],
            ],
            'длительность' => [
                'smoothlingua_meeting_duration', ['1', '45'], ['0', '-1', '1e0', '1.5', '9999999999999999999999'],
            ],
            'скрытие карточек' => ['smoothlingua_hidecompleted', ['1', '0'], ['2', '1e0', 'invalid']],
            'раскрытие карточек' => ['smoothlingua_autoexpand', ['1', '0'], ['2', '1e0', 'invalid']],
            'раскрытие медиа' => ['smoothlingua_expandmedia', ['1', '0'], ['2', '1e0', 'invalid']],
            'субтитры' => ['smoothlingua_subtitles', ['1', '0'], ['2', '1e0', 'invalid']],
            'навигация' => ['smoothlingua_navigationmode', ['panel', 'contents'], ['aside', 'panel!', ' panel', 'PANEL', '']],
        ];
    }

    /** @return array<string, array{string, list<string>}> Ключи и допустимые значения для сценариев доступа. */
    public static function preference_permissions(): array {
        return array_map(static fn(array $case): array => [$case[0], $case[1]], self::preference_values());
    }

    /** Проверяет совпадение точного набора ключей ядра, каталога и Privacy API. */
    public function test_plugin_declares_exact_profile_preferences(): void {
        $this->resetAfterTest();
        self::assertSame(
            'mod_smoothlingua_user_preferences',
            component_callback_exists('mod_smoothlingua', 'user_preferences'),
        );
        $definitions = component_callback('mod_smoothlingua', 'user_preferences');
        $expected = array_column(self::preference_values(), 0);
        self::assertSame(profile::definitions(), $definitions);
        self::assertEqualsCanonicalizing($expected, array_keys($definitions));
        self::assertEqualsCanonicalizing($expected, array_keys(profile::privacy_metadata()));

        foreach ($expected as $name) {
            self::assertIsCallable(user::get_preference_definition($name)['permissioncallback']);
        }
        foreach (['smoothlingua_meeting_startminute', 'smoothlingua_meeting_duration'] as $name) {
            $definition = user::get_preference_definition($name);
            self::assertSame(NULL_ALLOWED, $definition['null']);
            self::assertArrayHasKey('default', $definition);
            self::assertNull($definition['default']);
        }
        $navigation = user::get_preference_definition('smoothlingua_navigationmode');
        self::assertSame(NULL_NOT_ALLOWED, $navigation['null']);
        self::assertSame('contents', $navigation['default']);
        self::assertSame(['contents', 'panel'], $navigation['choices']);
    }

    /** Штатную страницу расширяют две ссылки в группе владельца. */
    public function test_navigation_links_are_scoped_to_own_preferences_page(): void {
        global $USER;

        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $this->setUser($owner);

        $this->assert_navigation_links($owner, '/user/preferences.php', [
            'smoothlingua_meeting_preferences' => [
                get_string('meetingpreferences', 'mod_smoothlingua'),
                (new url('/mod/smoothlingua/preferences.php', ['section' => 'meeting']))->out(false),
            ],
            'smoothlingua_player_preferences' => [
                get_string('playerpreferences', 'mod_smoothlingua'),
                (new url('/mod/smoothlingua/preferences.php', ['section' => 'player']))->out(false),
            ],
        ]);
        $this->assert_navigation_links($owner, '/user/profile.php', []);

        $this->setAdminUser();
        $this->assert_navigation_links($owner, '/user/preferences.php', []);

        $this->setGuestUser();
        $this->assert_navigation_links($USER, '/user/preferences.php', []);
    }

    /** Право редактировать свой профиль требуется и для ссылок, и для записи через ядро. */
    public function test_owner_without_profile_capability_cannot_edit_preferences(): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $context = system::instance();
        $role = $this->getDataGenerator()->create_role();
        assign_capability('moodle/user:editownprofile', CAP_PROHIBIT, $role, $context->id);
        role_assign($role, $owner->id, $context->id);
        $this->setUser($owner);

        self::assertFalse(has_capability('moodle/user:editownprofile', $context));
        self::assertFalse(profile::can_edit($owner));
        foreach (array_column(self::preference_values(), 0) as $name) {
            self::assertFalse(user::can_edit_preference($name, $owner));
        }
        $this->assert_navigation_links($owner, '/user/preferences.php', []);
    }

    /**
     * Проверяет реальные права ядра и отказ записи чужих значений или записи без sesskey.
     *
     * @param string $name Зарегистрированный ключ.
     * @param list<string> $valid Допустимые значения.
     */
    #[DataProvider('preference_permissions')]
    public function test_route_enforces_owner_and_session(string $name, array $valid): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $peer = $this->getDataGenerator()->create_user();
        $this->setUser($owner);
        self::assertTrue(user::can_edit_preference($name, $owner));
        self::assertFalse(user::can_edit_preference($name, $peer));
        self::assertNull(get_user_preferences($name));
        $this->add_class_routes_to_route_loader(preferences::class);
        set_user_preference($name, $valid[0], $peer->id);

        $response = $this->post_value("/{$peer->id}/preferences/$name", $valid[1], ['X-Moodle-Sesskey' => sesskey()]);
        $this->assert_access_denied_response($response);
        self::assertSame($valid[0], get_user_preferences($name, null, $peer->id));

        $response = $this->post_value("/current/preferences/$name", $valid[1], []);
        $this->assert_access_denied_response($response);
        self::assertNull(get_user_preferences($name));

        $this->setAdminUser();
        self::assertFalse(user::can_edit_preference($name, $owner));
        $this->setGuestUser();
        self::assertFalse(user::can_edit_preference($name, guest_user()));
        $this->setUser(null);
        self::assertFalse(user::can_edit_preference($name, $owner));
    }

    /**
     * Проверяет сохранение канонических строк и отклонение значений, которые очистка могла бы преобразовать.
     *
     * @param string $name Зарегистрированный ключ.
     * @param list<string> $valid Допустимые значения.
     * @param list<string> $invalid Недопустимые значения.
     */
    #[DataProvider('preference_values')]
    public function test_route_persists_only_allowed_wire_values(string $name, array $valid, array $invalid): void {
        global $DB;

        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $this->setUser($owner);
        $this->add_class_routes_to_route_loader(preferences::class);
        $headers = ['X-Moodle-Sesskey' => sesskey()];
        $path = "/current/preferences/$name";
        $conditions = ['userid' => $owner->id, 'name' => $name];

        foreach ($valid as $value) {
            $response = $this->post_value($path, $value, $headers);
            $this->assert_valid_response($response);
            self::assertSame([$name => $value], $this->decode_response($response, true));
            self::assertSame($value, get_user_preferences($name));
            self::assertSame($value, $DB->get_field('user_preferences', 'value', $conditions, MUST_EXIST));
        }

        foreach ($invalid as $value) {
            $response = $this->post_value($path, $value, $headers);
            $this->assert_invalid_parameter_response($response);
            self::assertSame($valid[1], get_user_preferences($name), $value);
            self::assertSame($valid[1], $DB->get_field('user_preferences', 'value', $conditions, MUST_EXIST), $value);
        }
    }

    /**
     * Вызывает зарегистрированный callback на корневом узле штатной страницы.
     *
     * @param \stdClass $owner Владелец просматриваемых предпочтений.
     * @param string $path Путь текущей страницы Moodle.
     * @param array<string, array{string, string}> $expected Ожидаемые ключи, подписи и адреса.
     */
    private function assert_navigation_links(\stdClass $owner, string $path, array $expected): void {
        global $PAGE, $SITE;

        $ownercontext = user_context::instance($owner->id);
        $PAGE = new \moodle_page();
        $PAGE->set_context($ownercontext);
        $PAGE->set_url(new url($path, ['userid' => $owner->id]));
        $root = navigation_node::create('preferences');
        $account = $root->add('useraccount', null, navigation_node::TYPE_CONTAINER, null, 'useraccount');
        $editor = new url('/user/editor.php');
        $account->add('editor', $editor, navigation_node::TYPE_SETTING, null, 'editor');
        $callback = component_callback_exists('mod_smoothlingua', 'extend_navigation_user_settings');
        self::assertSame('mod_smoothlingua_extend_navigation_user_settings', $callback);
        $callback($root, $owner, $ownercontext, $SITE, course_context::instance($SITE->id));

        self::assertSame(['useraccount'], $root->get_children_key_list());
        self::assertEqualsCanonicalizing(['editor', ...array_keys($expected)], $account->get_children_key_list());
        self::assertSame($editor, $account->get('editor', navigation_node::TYPE_SETTING)->action);
        foreach ($expected as $key => [$label, $address]) {
            $link = $account->get($key, navigation_node::TYPE_SETTING);
            self::assertNotNull($link);
            self::assertSame($label, $link->text);
            self::assertInstanceOf(url::class, $link->action);
            self::assertSame($address, $link->action->out(false));
        }
    }

    /**
     * Передаёт строковое значение через JSON в штатный маршрут пользователя.
     *
     * @param string $path Путь к предпочтению.
     * @param string $value Значение поля value.
     * @param array<string, string> $headers Заголовки проверки сессии.
     * @return ResponseInterface Ответ маршрутизатора Moodle.
     */
    private function post_value(string $path, string $value, array $headers): ResponseInterface {
        return $this->process_api_request(
            'POST',
            $path,
            headers: $headers,
            body: Utils::streamFor(json_encode(['value' => $value], JSON_THROW_ON_ERROR)),
        );
    }
}
