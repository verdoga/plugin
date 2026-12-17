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

namespace mod_smoothlingua;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Проверяет исходные языковые файлы до подстановки английских строк Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class lang_parity_test extends \basic_testcase {
    /** Все идентификаторы и параметры имеют две непустые версии. */
    public function test_english_and_russian_source_packs_have_the_same_keys_and_parameters(): void {
        $english = $this->pack('en');
        $russian = $this->pack('ru');

        self::assertSame(array_keys($english), array_keys($russian));
        foreach ($english as $key => $value) {
            self::assertSame($this->parameters($value), $this->parameters($russian[$key]), $key);
        }
    }

    /** Оба исходных пакета содержат название кэша, которое Moodle показывает в настройках. */
    public function test_speaking_presence_cache_has_a_localised_name(): void {
        $key = 'cachedef_speakingpresence';
        self::assertSame('Speaking chat presence', $this->pack('en')[$key] ?? null);
        self::assertSame('Присутствие в голосовом чате', $this->pack('ru')[$key] ?? null);

        $definition = \core_cache\config::instance()->get_definition_by_id('mod_smoothlingua/speakingpresence');
        self::assertIsArray($definition);
        self::assertSame(get_string($key, 'mod_smoothlingua'), (string) \core_cache\helper::get_definition_name($definition));
    }

    /**
     * Загружает исходный массив и сверяет его с объявлениями, включая перезаписанные ключи.
     *
     * @param string $language Код пакета плагина.
     * @return array<string,string> Строки в порядке идентификаторов.
     */
    private function pack(string $language): array {
        $file = dirname(__DIR__) . "/lang/{$language}/smoothlingua.php";
        self::assertFileIsReadable($file);
        $source = file_get_contents($file);
        self::assertIsString($source);
        self::assertTrue(mb_check_encoding($source, 'UTF-8'), $file);

        $keys = $this->declared_keys($source);
        $duplicates = array_filter(array_count_values($keys), static fn(int $count): bool => $count > 1);
        self::assertSame([], $duplicates, "Повторные объявления в {$language}");
        sort($keys);

        $string = [];
        require($file);

        self::assertNotEmpty($string);
        ksort($string);
        self::assertSame($keys, array_keys($string), "Объявления языковых строк в {$language}");
        foreach ($string as $key => $value) {
            self::assertIsString($value, "{$language}/{$key}");
            self::assertTrue(mb_check_encoding($value, 'UTF-8'), "{$language}/{$key}");
            self::assertMatchesRegularExpression('/[^\s\p{Z}]/u', $value, "{$language}/{$key}");
        }
        return $string;
    }

    /**
     * Читает статические объявления независимо от пробелов, кавычек и комментариев.
     *
     * @param string $source Исходный PHP языкового файла.
     * @return list<string> Идентификаторы в порядке объявлений.
     */
    private function declared_keys(string $source): array {
        $tokens = array_values(array_filter(token_get_all($source), static fn(array|string $token): bool =>
            !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $keys = [];
        foreach ($tokens as $index => $token) {
            if (!is_array($token) || $token[0] !== T_VARIABLE || $token[1] !== '$string') {
                continue;
            }
            if (($tokens[$index + 1] ?? null) !== '[' || ($tokens[$index + 3] ?? null) !== ']'
                    || ($tokens[$index + 4] ?? null) !== '=') {
                continue;
            }
            $quotedkey = $tokens[$index + 2];
            self::assertIsArray($quotedkey);
            self::assertSame(T_CONSTANT_ENCAPSED_STRING, $quotedkey[0]);
            $keys[] = substr($quotedkey[1], 1, -1);
        }
        return $keys;
    }

    /**
     * Состав параметров допускает другой порядок и повторение в переводе.
     *
     * @param string $value Текст языковой строки.
     * @return list<string> Отсортированные плейсхолдеры Moodle.
     */
    private function parameters(string $value): array {
        preg_match_all('/\{\$a(?:->[a-zA-Z_][a-zA-Z0-9_]*)?\}/', $value, $matches);
        $parameters = array_unique($matches[0]);
        sort($parameters);
        return $parameters;
    }
}
