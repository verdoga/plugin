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

use core\tests\router\route_testcase;
use core\user;
use core_user\route\api\preferences;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

/**
 * Регистрация предпочтений плеера и запись через штатный маршрут Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('mod_smoothlingua_user_preferences')]
final class player_preferences_test extends route_testcase {
    /** Возвращает имена двух независимых настроек плеера. */
    public static function preference_names(): array {
        return [
            'фильтр' => ['smoothlingua_hidecompleted'],
            'раскрытие' => ['smoothlingua_autoexpand'],
        ];
    }

    /** Проверяет полный набор имён, объявляемых компонентом для штатного реестра. */
    public function test_plugin_declares_only_display_preferences(): void {
        $this->resetAfterTest();
        self::assertSame(
            'mod_smoothlingua_user_preferences',
            component_callback_exists('mod_smoothlingua', 'user_preferences'),
        );
        $definitions = component_callback('mod_smoothlingua', 'user_preferences');
        self::assertIsArray($definitions);
        self::assertEqualsCanonicalizing(
            ['smoothlingua_hidecompleted', 'smoothlingua_autoexpand'],
            array_keys($definitions),
        );
    }

    /**
     * Проверяет опубликованное объявление, исходное состояние без записи и право владельца.
     *
     * @param string $name Имя зарегистрированного предпочтения.
     */
    #[DataProvider('preference_names')]
    public function test_registered_definition_and_permissions(string $name): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $peer = $this->getDataGenerator()->create_user();
        $this->setUser($owner);

        $definition = user::get_preference_definition($name);
        self::assertSame(PARAM_BOOL, $definition['type']);
        self::assertSame(NULL_NOT_ALLOWED, $definition['null']);
        self::assertFalse($definition['default']);
        self::assertSame('is_current_user', $definition['permissioncallback'][1]);
        self::assertTrue(is_a($definition['permissioncallback'][0], user::class, true));
        self::assertTrue(user::can_edit_preference($name, $owner));
        self::assertFalse(user::can_edit_preference($name, $peer));
        self::assertNull(get_user_preferences($name));
        self::assertFalse(get_user_preferences($name, $definition['default']));

        $this->setAdminUser();
        self::assertFalse(user::can_edit_preference($name, $owner));
        $this->setGuestUser();
        self::assertFalse(user::can_edit_preference($name, guest_user()));
    }

    /**
     * Записывает оба значения тем же способом, что и core_user/repository.
     *
     * @param string $name Имя зарегистрированного предпочтения.
     */
    #[DataProvider('preference_names')]
    public function test_current_user_route_persists_both_wire_values(string $name): void {
        global $DB;

        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $this->setUser($owner);
        $this->add_class_routes_to_route_loader(preferences::class);

        foreach (['1', '0'] as $value) {
            $response = $this->post_value("/current/preferences/$name", $value, ['X-Moodle-Sesskey' => sesskey()]);
            $this->assert_valid_response($response);
            self::assertSame([$name => $value], $this->decode_response($response, true));
            self::assertSame($value, get_user_preferences($name));
            self::assertSame($value, $DB->get_field('user_preferences', 'value', [
                'userid' => $owner->id, 'name' => $name,
            ], MUST_EXIST));
        }
    }

    /**
     * Отклонённые запросы сохраняют прежние значения обоих пользователей.
     *
     * @param string $name Имя зарегистрированного предпочтения.
     */
    #[DataProvider('preference_names')]
    public function test_route_rejects_foreign_user_bad_session_and_value(string $name): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $peer = $this->getDataGenerator()->create_user();
        $this->setUser($owner);
        set_user_preference($name, '0', $peer->id);
        set_user_preference($name, '0');
        $this->add_class_routes_to_route_loader(preferences::class);
        $headers = ['X-Moodle-Sesskey' => sesskey()];

        $response = $this->post_value("/{$peer->id}/preferences/$name", '1', $headers);
        $this->assert_access_denied_response($response);
        self::assertSame('0', get_user_preferences($name, null, $peer->id));

        $response = $this->post_value("/current/preferences/$name", '1', []);
        $this->assert_access_denied_response($response);
        self::assertSame('0', get_user_preferences($name));

        $response = $this->post_value("/current/preferences/$name", 'invalid', $headers);
        $this->assert_invalid_parameter_response($response);
        self::assertSame('0', get_user_preferences($name));
    }

    /**
     * Передаёт строковое значение в JSON-запросе штатного маршрута пользователя.
     *
     * @param string $path Путь к предпочтению.
     * @param string $value Значение поля value.
     * @param array<string,string> $headers Заголовки для проверки сессии.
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
