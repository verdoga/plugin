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

use JsonException;
use RuntimeException;

/**
 * Читает обязательные входы PHPUnit и Behat вне дерева плагина.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class fixture_data {
    /** Единственная переменная окружения тестового корпуса. */
    private const string ROOT = 'SMOOTHLINGUA_TEST_DATA_ROOT';

    /**
     * Читает исходные байты, включая допустимый пустой файл.
     *
     * @param string $key Относительный путь обязательного входа.
     * @return string Байты файла без преобразования.
     */
    public static function bytes(string $key): string {
        if (preg_match('#\A(?:[a-zA-Z0-9][a-zA-Z0-9._-]*/)*[a-zA-Z0-9][a-zA-Z0-9._-]*\z#D', $key) !== 1) {
            throw self::missing($key, 'ожидается относительный ключ файла');
        }
        $root = getenv(self::ROOT);
        if (!is_string($root) || !str_starts_with($root, '/') || !is_dir($root)) {
            throw self::missing($key, 'ожидается абсолютный путь к каталогу');
        }
        $directory = realpath($root);
        if ($directory === false || $directory === '/') {
            throw self::missing($key, 'ожидается выделенный каталог корпуса');
        }
        $file = realpath($directory . '/' . $key);
        if ($file === false || !str_starts_with($file, $directory . '/') || !is_file($file) || !is_readable($file)) {
            throw self::missing($key, 'ожидается читаемый файл в каталоге корпуса');
        }
        $contents = file_get_contents($file);
        if ($contents === false) {
            throw self::missing($key, 'не удалось прочитать файл');
        }
        return $contents;
    }

    /**
     * Читает структурированный вход.
     *
     * @param string $key Относительный путь обязательного входа.
     * @param bool $associative Нужны ассоциативные массивы вместо JSON-объектов.
     * @return mixed Значение согласно JSON.
     */
    public static function json(string $key, bool $associative = true): mixed {
        try {
            return json_decode(self::bytes($key), $associative, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::missing($key, 'некорректный JSON');
        }
    }

    /**
     * Читает значения обязательных именованных входов в указанном порядке.
     *
     * @param string $key Относительный путь набора.
     * @param list<string> $names Имена обязательных входов.
     * @return array<string,mixed> Именованные входы.
     */
    public static function cases(string $key, array $names): array {
        $data = self::json($key);
        $cases = [];
        foreach ($names as $name) {
            if (!is_array($data) || !array_key_exists($name, $data)) {
                throw self::missing($key . '#' . $name, 'отсутствует обязательный сценарий');
            }
            $cases[$name] = $data[$name];
        }
        return $cases;
    }

    /**
     * Формирует диагностику без содержимого тестового входа.
     *
     * @param string $key Имя входа.
     * @param string $reason Ошибка подготовки корпуса.
     * @return RuntimeException Ошибка чтения входа.
     */
    public static function missing(string $key, string $reason): RuntimeException {
        return new RuntimeException(self::ROOT . " [$key]: $reason");
    }
}
