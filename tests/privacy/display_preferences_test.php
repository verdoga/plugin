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

use core\context\system;
use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\user_preference;
use core_privacy\local\request\user_preference_provider;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Метаданные и экспорт личных предпочтений плеера через Privacy API.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
final class display_preferences_test extends provider_testcase {
    /** @var string Компонент, которому принадлежат экспортируемые предпочтения. */
    private const string COMPONENT = 'mod_smoothlingua';

    /** @var array<string,string> Пояснения в английском экспорте Moodle. */
    private const array DESCRIPTIONS = [
        'smoothlingua_hidecompleted' => 'Whether completed lesson content is hidden by default.',
        'smoothlingua_autoexpand' => 'Whether lesson cards open automatically on entry.',
    ];

    /** Проверяет обнаружение провайдера и точные языковые ключи каждого объявления. */
    public function test_preference_metadata(): void {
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
        ksort($declared);
        self::assertSame([
            'smoothlingua_autoexpand' => 'privacy:metadata:preference:autoexpand',
            'smoothlingua_hidecompleted' => 'privacy:metadata:preference:hidecompleted',
        ], $declared);
        foreach ($declared as $name => $stringid) {
            $description = get_string_manager()->get_string($stringid, self::COMPONENT, null, 'en');
            self::assertSame(self::DESCRIPTIONS[$name], $description);
        }
    }

    /** Возвращает сохранённые значения, в том числе устаревшие данные до нормализации. */
    public static function stored_values(): array {
        return [
            'обе отсутствуют' => [[]],
            'записан только выключенный фильтр' => [['smoothlingua_hidecompleted' => '0']],
            'записано только включённое раскрытие' => [['smoothlingua_autoexpand' => '1']],
            'фильтр включён, раскрытие выключено' => [[
                'smoothlingua_hidecompleted' => '1', 'smoothlingua_autoexpand' => '0',
            ]],
            'необычные сохранённые строки' => [[
                'smoothlingua_hidecompleted' => '', 'smoothlingua_autoexpand' => 'legacy',
            ]],
        ];
    }

    /**
     * Экспортирует фактические строки только для запрошенного владельца и двух известных имён.
     *
     * @param array<string,string> $stored Значения в профиле запрошенного пользователя.
     */
    #[DataProvider('stored_values')]
    public function test_export_persisted_preferences(array $stored): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $requester = $this->getDataGenerator()->create_user();
        $this->setUser($requester);
        force_current_language('en');
        foreach (array_keys(self::DESCRIPTIONS) as $name) {
            set_user_preference($name, 'different-user');
        }
        set_user_preference('smoothlingua_hidecompleted_extra', 'unrelated', $owner->id);
        set_user_preferences($stored, $owner->id);

        provider::export_user_preferences((int) $owner->id);
        $export = (array) writer::with_context(system::instance())->get_user_preferences(self::COMPONENT);
        self::assertEqualsCanonicalizing(array_keys($stored), array_keys($export));
        foreach ($stored as $name => $value) {
            self::assertSame($value, $export[$name]->value);
            self::assertSame(self::DESCRIPTIONS[$name], $export[$name]->description);
        }
        foreach (array_keys(self::DESCRIPTIONS) as $name) {
            self::assertSame($stored[$name] ?? null, get_user_preferences($name, null, $owner->id));
            self::assertSame('different-user', get_user_preferences($name));
        }
        self::assertSame('unrelated', get_user_preferences('smoothlingua_hidecompleted_extra', null, $owner->id));
    }
}
