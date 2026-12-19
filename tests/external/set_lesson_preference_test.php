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

namespace mod_smoothlingua\external;

use core\context\module;
use core\exception\invalid_parameter_exception;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use mod_smoothlingua\local\assignment\assignment_fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once(__DIR__ . '/../local/assignment/assignment_fixture.php');

/**
 * Проверяет регистрацию команды, границу External API и отказ вне штатного AJAX.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(set_lesson_preference::class)]
final class set_lesson_preference_test extends \advanced_testcase {
    use assignment_fixture;

    /** @var string Имя команды в реестре внешних функций Moodle. */
    private const string FUNCTION_NAME = 'mod_smoothlingua_set_lesson_preference';

    /** Проверяет фактическую регистрацию сессионной команды и отсутствие доступа через токены. */
    public function test_registered_ajax_only_write_service(): void {
        global $DB;

        $info = external_api::external_function_info(self::FUNCTION_NAME);
        self::assertSame('mod_smoothlingua', $info->component);
        self::assertSame(set_lesson_preference::class, $info->classname);
        self::assertSame('execute', $info->methodname);
        self::assertSame('write', $info->type);
        self::assertTrue($info->allowed_from_ajax);
        self::assertTrue($info->loginrequired);
        self::assertFalse($info->readonlysession);
        self::assertFalse($DB->record_exists('external_services_functions', ['functionname' => self::FUNCTION_NAME]));
    }

    /** Проверяет обязательность, точные имена и типы полей объявления. */
    public function test_registered_request_and_response_shapes(): void {
        $info = external_api::external_function_info(self::FUNCTION_NAME);
        self::assertInstanceOf(external_function_parameters::class, $info->parameters_desc);
        self::assertInstanceOf(external_single_structure::class, $info->returns_desc);
        $types = ['cmid' => PARAM_RAW, 'flag' => PARAM_ALPHANUMEXT, 'value' => PARAM_RAW];
        self::assertEqualsCanonicalizing(array_keys($types), array_keys($info->parameters_desc->keys));
        self::assertEqualsCanonicalizing(array_keys($types), array_keys($info->returns_desc->keys));

        foreach ($types as $key => $type) {
            $argument = $info->parameters_desc->keys[$key];
            self::assertInstanceOf(external_value::class, $argument);
            self::assertSame($type, $argument->type);
            self::assertSame(VALUE_REQUIRED, $argument->required);
            self::assertFalse($argument->allownull);
            $result = $info->returns_desc->keys[$key];
            self::assertInstanceOf(external_value::class, $result);
            self::assertSame(VALUE_REQUIRED, $result->required);
        }
    }

    /** @return \Generator<string, array{string, string}> Четыре допустимых ключа и оба строковых значения. */
    public static function wire_flags(): \Generator {
        foreach (['hidecompleted', 'autoexpand', 'expandmedia', 'subtitles'] as $flag) {
            yield "$flag включён" => [$flag, '1'];
            yield "$flag явно выключен" => [$flag, '0'];
        }
    }

    /**
     * Сохраняет строковые идентификатор и значение в обоих направлениях External API.
     *
     * @param string $flag Разрешённый ключ.
     * @param string $value Строковое значение команды.
     */
    #[DataProvider('wire_flags')]
    public function test_registered_wire_round_trip(string $flag, string $value): void {
        $info = external_api::external_function_info(self::FUNCTION_NAME);
        $arguments = ['cmid' => '123', 'flag' => $flag, 'value' => $value];
        self::assertSame($arguments, external_api::validate_parameters($info->parameters_desc, $arguments));
        $response = external_api::clean_returnvalue($info->returns_desc, $arguments);
        self::assertEqualsCanonicalizing(array_keys($arguments), array_keys($response));
        foreach ($arguments as $key => $argument) {
            self::assertSame($argument, $response[$key]);
        }
    }

    /** @return \Generator<string, array{array<string, mixed>}> Некорректная структура массива команды. */
    public static function invalid_request_shapes(): \Generator {
        $valid = ['cmid' => '123', 'flag' => 'autoexpand', 'value' => '0'];
        foreach (array_keys($valid) as $key) {
            $missing = $valid;
            unset($missing[$key]);
            yield "отсутствует $key" => [$missing];
            yield "$key равен null" => [array_replace($valid, [$key => null])];
            yield "$key является массивом" => [array_replace($valid, [$key => ['1']])];
            yield "$key является объектом" => [array_replace($valid, [$key => (object) ['id' => '1']])];
        }
        foreach (['userid', 'lessonid', 'courseid', 'contextid'] as $key) {
            yield "чужая область $key" => [$valid + [$key => '7']];
        }
        yield 'недопустимый синтаксис флага' => [array_replace($valid, ['flag' => 'autoexpand[0]'])];
    }

    /**
     * Отклоняет недопустимую структуру до передачи параметров команде.
     *
     * @param array<string, mixed> $arguments Параметры в том виде, в каком их получает External API.
     */
    #[DataProvider('invalid_request_shapes')]
    public function test_registered_schema_rejects_invalid_shape(array $arguments): void {
        $info = external_api::external_function_info(self::FUNCTION_NAME);
        $this->expectException(invalid_parameter_exception::class);
        external_api::validate_parameters($info->parameters_desc, $arguments);
    }

    /** Проверяет, что Moodle передаёт число и boolean для последующего строгого отказа команды. */
    public function test_raw_schema_preserves_invalid_scalar_types(): void {
        $info = external_api::external_function_info(self::FUNCTION_NAME);
        $valid = ['cmid' => '123', 'flag' => 'autoexpand', 'value' => '0'];
        foreach ([123, 123.0, true, false] as $cmid) {
            $arguments = array_replace($valid, ['cmid' => $cmid]);
            self::assertSame($arguments, external_api::validate_parameters($info->parameters_desc, $arguments));
        }
        foreach ([0, 1, 1.0, true, false, 'false', '2'] as $value) {
            $arguments = array_replace($valid, ['value' => $value]);
            self::assertSame($arguments, external_api::validate_parameters($info->parameters_desc, $arguments));
        }
    }

    /** Допущенный к CM пользователь вне AJAX не создаёт локальных или профильных записей. */
    public function test_authenticated_non_ajax_call_cannot_write(): void {
        global $DB;

        $this->resetAfterTest();
        $this->create_assignment_activity();
        $this->publish_assignment_revision([['Exercise', 'exercise', null]]);
        $context = module::instance($this->cmid);
        self::assertTrue(has_capability('mod/smoothlingua:view', $context, $this->teacherid));
        self::assertFalse(has_capability('mod/smoothlingua:submit', $context, $this->teacherid));
        set_user_preference('smoothlingua_autoexpand', '1', $this->teacherid);
        $before = $DB->get_records('smoothlingua_content', ['lessonid' => $this->lessonid], 'id');
        $post = $_POST;
        $_POST['sesskey'] = sesskey();
        try {
            self::assertTrue(confirm_sesskey());
            $response = external_api::call_external_function(self::FUNCTION_NAME, [
                'cmid' => (string) $this->cmid,
                'flag' => 'autoexpand',
                'value' => '0',
            ]);
        } finally {
            $_POST = $post;
        }

        self::assertTrue($response['error']);
        self::assertArrayNotHasKey('data', $response);
        self::assertSame('1', get_user_preferences('smoothlingua_autoexpand', null, $this->teacherid));
        self::assertFalse($DB->record_exists('smoothlingua_player_pref', ['lessonid' => $this->lessonid]));
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['userid' => $this->teacherid]));
        self::assertFalse($DB->record_exists('course_modules_completion', ['coursemoduleid' => $this->cmid]));
        self::assertEquals($before, $DB->get_records('smoothlingua_content', ['lessonid' => $this->lessonid], 'id'));
    }
}
