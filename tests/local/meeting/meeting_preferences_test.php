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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_smoothlingua\local\meeting;

use core\url;
use Dom\HTMLDocument;
use mod_smoothlingua\form\meeting_preferences;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет разметку и серверную валидацию личной формы встречи.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(meeting_preferences::class)]
final class meeting_preferences_test extends \advanced_testcase {
    /** @return array<string, array{array{startminute:?int,durationmins:?int}, array<string,?int>}> Начальные значения. */
    public static function defaults(): array {
        return [
            'пустой профиль' => [
                ['startminute' => null, 'durationmins' => null], ['hour' => null, 'minute' => null, 'durationmins' => null],
            ],
            'полночь' => [
                ['startminute' => 0, 'durationmins' => 1], ['hour' => 0, 'minute' => 0, 'durationmins' => 1],
            ],
            'время без длительности' => [
                ['startminute' => 1439, 'durationmins' => null], ['hour' => 23, 'minute' => 59, 'durationmins' => null],
            ],
            'длительность без времени' => [
                ['startminute' => null, 'durationmins' => 75], ['hour' => null, 'minute' => null, 'durationmins' => 75],
            ],
        ];
    }

    /**
     * Печатные поля различают пустое значение и нуль и имеют связанные подписи.
     *
     * @param array{startminute:?int,durationmins:?int} $values Профиль.
     * @param array<string,?int> $expected Начальные значения контролов.
     */
    #[DataProvider('defaults')]
    public function test_renders_profile_values_in_named_controls(array $values, array $expected): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user(['lang' => 'en']));

        $form = new meeting_preferences(new url('/mod/smoothlingua/preferences.php', ['section' => 'meeting']), $values);
        self::assertFalse($form->is_submitted());
        $document = HTMLDocument::createFromString($form->render(), LIBXML_NOERROR);
        $labels = ['hour' => 'Start hour', 'minute' => 'Start minute', 'durationmins' => 'Meeting duration (minutes)'];
        foreach ($expected as $field => $value) {
            $control = $document->querySelector('input[name="' . $field . '"]');
            self::assertNotNull($control, $field);
            self::assertTrue(
                $control->getAttribute('inputmode') === 'numeric' || $control->getAttribute('type') === 'number',
                $field,
            );
            $label = $document->querySelector('label[for="' . $control->id . '"]');
            self::assertNotNull($label, $field);
            self::assertStringContainsString($labels[$field], trim($label->textContent));
            $rendered = $control->getAttribute('value') ?? '';
            if ($value === null) {
                self::assertSame('', $rendered, $field);
            } else {
                self::assertTrue(ctype_digit($rendered), $field);
                self::assertSame($value, (int) $rendered, $field);
            }
        }
    }

    /** @return array<string, array{array<string,string>,?int,?int}> Строки штатной отправки и типизированный результат. */
    public static function valid_submissions(): array {
        return [
            'раздельная очистка времени' => [['hour' => '', 'minute' => '', 'durationmins' => '45'], null, 45],
            'раздельная очистка длительности' => [['hour' => '23', 'minute' => '59', 'durationmins' => ''], 1439, null],
            'полная очистка' => [['hour' => '', 'minute' => '', 'durationmins' => ''], null, null],
            'полночь и ведущие нули' => [['hour' => '00', 'minute' => '00', 'durationmins' => '0001'], 0, 1],
            'крайняя длительность iCalendar' => [
                ['hour' => '08', 'minute' => '09', 'durationmins' => '5258964959'], 489, 5258964959,
            ],
        ];
    }

    /**
     * При POST профиль получает ровно типизированные значения успешно проверенной формы.
     *
     * @param array<string,string> $submitted Поля POST.
     * @param int|null $startminute Ожидаемая местная минута.
     * @param int|null $durationmins Ожидаемая длительность.
     */
    #[DataProvider('valid_submissions')]
    public function test_returns_nullable_minutes_after_form_validation(
        array $submitted,
        ?int $startminute,
        ?int $durationmins,
    ): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        meeting_preferences::mock_submit($submitted);
        $form = new meeting_preferences(new url('/mod/smoothlingua/preferences.php', ['section' => 'meeting']), [
            'startminute' => 406,
            'durationmins' => 64,
        ]);

        self::assertTrue($form->is_submitted());
        $data = $form->get_data();
        self::assertInstanceOf(\stdClass::class, $data);
        $values = meeting_preferences::values($data);
        self::assertCount(2, $values);
        self::assertArrayHasKey('startminute', $values);
        self::assertArrayHasKey('durationmins', $values);
        self::assertSame($startminute, $values['startminute']);
        self::assertSame($durationmins, $values['durationmins']);
    }

    /** @return array<string, array{array<string,string|array<string>>}> Недопустимые представления отдельных полей. */
    public static function invalid_submissions(): array {
        return [
            'только часы' => [['minute' => '']],
            'только минуты' => [['hour' => '']],
            'час за пределом' => [['hour' => '24', 'minute' => '00']],
            'минута за пределом' => [['minute' => '60']],
            'отрицательный час' => [['hour' => '-1']],
            'дробная минута' => [['minute' => '1.5']],
            'экспоненциальный час' => [['hour' => '2e1']],
            'массив часов' => [['hour' => ['8']]],
            'массив минут' => [['minute' => ['15']]],
            'нулевая длительность' => [['durationmins' => '0']],
            'отрицательная длительность' => [['durationmins' => '-1']],
            'дробная длительность' => [['durationmins' => '45.5']],
            'экспоненциальная длительность' => [['durationmins' => '4e1']],
            'длительность за пределом iCalendar' => [['durationmins' => '5258964960']],
            'переполнение длительности' => [['durationmins' => '99999999999999999999999999999']],
            'массив длительности' => [['durationmins' => ['45']]],
        ];
    }

    /**
     * Ошибка любого поля блокирует получение целой пары, включая корректно введённое соседнее поле.
     *
     * @param array<string,string|array<string>> $invalid Недопустимые поля POST.
     */
    #[DataProvider('invalid_submissions')]
    public function test_rejects_malformed_or_partial_form_submission(array $invalid): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        meeting_preferences::mock_submit($invalid + ['hour' => '8', 'minute' => '15', 'durationmins' => '45']);
        $form = new meeting_preferences(new url('/mod/smoothlingua/preferences.php', ['section' => 'meeting']), [
            'startminute' => 406,
            'durationmins' => 64,
        ]);

        self::assertTrue($form->is_submitted());
        self::assertFalse($form->is_validated());
        self::assertNull($form->get_data());
    }
}
