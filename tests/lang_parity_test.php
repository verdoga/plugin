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
 * Проверяет исходные языковые файлы и их загрузку в Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class lang_parity_test extends \advanced_testcase {
    /** Названия типа, справка, подписи прав и пунктов импорта по контрактам §§1 и 14. */
    private const array LESSON_LABELS = [
        'en' => [
            'pluginname' => 'Language lesson',
            'modulename' => 'Language lesson',
            'modulenameplural' => 'Language lessons',
            'modulename_help' => 'A language lesson displays pages, exercises and files from an imported lesson package. '
                . 'In Site administration, open the Language lesson category and choose Import a new course to import a package.',
            'modulename_summary' => 'Display the pages, exercises and files of an imported language lesson.',
            'pluginadministration' => 'Language lesson administration',
            'nolessons' => 'There are no language lessons available in this course.',
            'smoothlingua:addinstance' => 'Add a language lesson',
            'smoothlingua:view' => 'View a language lesson',
            'smoothlingua:viewallvariants' => 'View all variants of a language lesson',
            'smoothlingua:submit' => 'Submit work in a language lesson',
            'importtasks' => 'Import tasks',
            'importnewcourse' => 'Import a new course',
        ],
        'ru' => [
            'pluginname' => 'Языковой урок',
            'modulename' => 'Языковой урок',
            'modulenameplural' => 'Языковые уроки',
            'modulename_help' => 'Языковой урок показывает страницы, упражнения и файлы из импортированного пакета. '
                . 'Чтобы загрузить пакет, в администрировании сайта откройте категорию «Языковой урок» '
                . 'и выберите «Импорт нового курса».',
            'modulename_summary' => 'Показывает страницы, упражнения и файлы импортированного языкового урока.',
            'pluginadministration' => 'Администрирование языкового урока',
            'nolessons' => 'В этом курсе нет доступных языковых уроков.',
            'smoothlingua:addinstance' => 'Добавлять языковой урок',
            'smoothlingua:view' => 'Просматривать языковой урок',
            'smoothlingua:viewallvariants' => 'Просматривать все варианты языкового урока',
            'smoothlingua:submit' => 'Сдавать работы в языковом уроке',
            'importtasks' => 'Текущие задачи импорта',
            'importnewcourse' => 'Импорт нового курса',
        ],
    ];

    /** Все идентификаторы и параметры имеют две непустые версии. */
    public function test_english_and_russian_source_packs_have_the_same_keys_and_parameters(): void {
        $english = $this->pack('en');
        $russian = $this->pack('ru');

        self::assertSame(array_keys($english), array_keys($russian));
        foreach ($english as $key => $value) {
            self::assertSame(
                $this->parameters($value, "en/{$key}"),
                $this->parameters($russian[$key], "ru/{$key}"),
                $key,
            );
        }
    }

    /** Обе локализации объявляют точные подписи в исходных файлах. */
    public function test_lesson_labels_match_the_source_packs(): void {
        foreach (self::LESSON_LABELS as $language => $labels) {
            $pack = $this->pack($language);
            foreach ($labels as $key => $expected) {
                self::assertSame($expected, $pack[$key] ?? null, "{$language}/{$key}");
            }
        }
    }

    /** Moodle читает оба каталога и сохраняет авторское имя экземпляра при смене языка. */
    public function test_moodle_resolves_lesson_labels_in_both_languages(): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once(dirname(__DIR__) . '/lib.php');

        // Для выбора ru ядру нужен langconfig.php. Строки компонента читает штатный загрузчик из плагина.
        $root = make_request_directory();
        self::assertIsString($root);
        $originalroots = [$CFG->langotherroot, $CFG->langlocalroot];
        $originalforcelang = force_current_language('');
        try {
            self::assertTrue(mkdir("{$root}/ru"));
            $config = "<?php\n\$string['thislanguage'] = 'Русский';\n\$string['parentlanguage'] = 'en';\n";
            self::assertSame(strlen($config), file_put_contents("{$root}/ru/langconfig.php", $config));
            $CFG->langotherroot = $CFG->langlocalroot = $root;
            get_string_manager(true)->reset_caches(true);

            foreach (self::LESSON_LABELS as $language => $labels) {
                force_current_language($language);
                self::assertSame($language, current_language());
                $this->assert_runtime_labels($language, $labels);
            }
        } finally {
            [$CFG->langotherroot, $CFG->langlocalroot] = $originalroots;
            get_string_manager(true)->reset_caches(true);
            force_current_language($originalforcelang);
            remove_dir($root);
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
     * Сверяет разрешённые Moodle строки и имя экземпляра для текущей локали.
     *
     * @param string $language Код пакета плагина.
     * @param array<string,string> $labels Подписи из контракта.
     */
    private function assert_runtime_labels(string $language, array $labels): void {
        $manager = get_string_manager();
        $strings = $manager->load_component_strings('mod_smoothlingua', $language);
        ksort($strings);
        self::assertSame($this->pack($language), $strings, "Каталог Moodle для {$language}");
        foreach ($labels as $key => $expected) {
            self::assertSame($expected, $manager->get_string($key, 'mod_smoothlingua', null, $language), "{$language}/{$key}");
            if (str_starts_with($key, 'smoothlingua:')) {
                $capability = "mod/{$key}";
                self::assertSame($capability, get_capability_info($capability)->name ?? null);
                self::assertSame($expected, get_capability_string($capability), "{$language}/{$key}");
            }
        }

        $singular = get_module_types_names(resetcache: true)['smoothlingua'] ?? null;
        $plural = get_module_types_names(plural: true)['smoothlingua'] ?? null;
        self::assertInstanceOf(\lang_string::class, $singular);
        self::assertInstanceOf(\lang_string::class, $plural);
        // Преобразование в строку кэширует перевод в объекте, общем для последующих вызовов Moodle.
        self::assertSame($labels['modulename'], (string) clone $singular, $language);
        self::assertSame($labels['modulenameplural'], (string) clone $plural, $language);

        $title = 'Урок SmoothLingua: Côte d’Azur';
        self::assertSame($title, smoothlingua_instance_name($title), $language);
        self::assertSame($labels['modulename'], smoothlingua_instance_name(' '), $language);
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
     * @param string $context Язык и идентификатор для диагностики.
     * @return list<string> Отсортированные плейсхолдеры Moodle.
     */
    private function parameters(string $value, string $context): array {
        preg_match_all('/\{\s*\$a\b/', $value, $starts);
        preg_match_all('/\{\$a(?:->[a-zA-Z_][a-zA-Z0-9_]*)?\}/', $value, $matches);
        self::assertCount(count($starts[0]), $matches[0], "Синтаксис плейсхолдера {$context}");
        $parameters = array_unique($matches[0]);
        if (in_array('{$a}', $parameters, true)) {
            self::assertCount(1, $parameters, "Один тип параметра Moodle в {$context}");
        }
        sort($parameters);
        return $parameters;
    }
}
