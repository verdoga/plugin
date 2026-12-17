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

namespace mod_smoothlingua\local\import;

/**
 * Проверяет локальные пути рабочей области и идентичность её файлов.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class workspace_path {
    /** @var int Маска типа объекта из lstat. */
    public const int TYPE = 0170000;
    /** @var int Обычный каталог. */
    public const int DIRECTORY = 0040000;
    /** @var int Обычный файл. */
    public const int FILE = 0100000;
    /** @var int Символическая ссылка. */
    public const int LINK = 0120000;

    /**
     * Приводит проверенный абсолютный путь к одному виду для локального ввода-вывода.
     *
     * @param string $path Ожидаемый путь, без компонентов навигации.
     * @param string $operation Фаза импорта.
     * @return string Путь с разделителями '/' и исходным регистром компонентов.
     */
    public static function normalize(string $path, string $operation = 'workspace'): string {
        if (str_contains($path, "\0")) {
            self::fail('importworkspacemissing', $operation, 'workspacepath');
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $path = str_replace('\\', '/', $path);
        }
        $root = self::root($path, $operation);
        $relative = substr($path, strlen($root));
        if (PHP_OS_FAMILY === 'Windows') {
            // Moodle может добавить свой разделитель после корня диска или UNC-ресурса.
            $relative = ltrim($relative, '/');
            $path = rtrim($root, '/') . '/' . $relative;
        }
        if ($relative !== '') {
            foreach (explode('/', $relative) as $component) {
                self::check_component($component, $operation);
            }
        }
        return $relative === '' ? $root : $path;
    }

    /**
     * Определяет корень тома или UNC-ресурса, сохраняя написание компонентов.
     *
     * @param string $path Путь с разделителями '/'.
     * @param string $operation Фаза импорта.
     * @return string Неделимый корневой путь.
     */
    private static function root(string $path, string $operation): string {
        if (PHP_OS_FAMILY !== 'Windows') {
            if (str_starts_with($path, '/')) {
                return '/';
            }
        } else if (preg_match('~\A[A-Za-z]:/~', $path) === 1) {
            return substr($path, 0, 3);
        } else if (preg_match('~\A//([^/]+)/([^/]+)(?:/|\z)~', $path, $parts) === 1) {
            self::check_component($parts[1], $operation);
            self::check_component($parts[2], $operation);
            return '//' . $parts[1] . '/' . $parts[2];
        }
        self::fail('importworkspacemissing', $operation, 'workspacepath');
    }

    /**
     * Исключает навигацию, а на Windows также псевдонимы устройств и потоки.
     *
     * @param string $component Один компонент пути.
     * @param string $operation Фаза импорта.
     */
    private static function check_component(string $component, string $operation): void {
        if ($component === '' || $component === '.' || $component === '..') {
            self::fail('importworkspacemissing', $operation, 'workspacepath');
        }
        if (PHP_OS_FAMILY === 'Windows' && (
                preg_match('/[<>:"|?*\x00-\x1f]|[. ]\z/', $component) === 1 ||
                preg_match('/\A(?:CON|PRN|AUX|NUL|CONIN\$|CONOUT\$|(?:COM|LPT)(?:[0-9]|¹|²|³)) *(?:\.|\z)/i', $component)
                    === 1)) {
            self::fail('importworkspacemissing', $operation, 'workspacepath');
        }
    }

    /**
     * Строит ожидаемый локатор задания без обращения к самому spool.
     *
     * @param int $importid Положительный ID задания.
     * @return string Абсолютный путь, который может ещё отсутствовать.
     */
    public static function job(int $importid): string {
        if ($importid <= 0) {
            self::fail('importworkspacemissing', 'workspace', 'workspaceid');
        }
        return self::spool() . '/' . $importid;
    }

    /**
     * Строит принадлежащую модулю часть канонического по контракту Moodle dataroot.
     *
     * @return string Абсолютный путь spool, который может отсутствовать.
     */
    public static function spool(): string {
        global $CFG;

        return rtrim(self::normalize($CFG->dataroot), '/') . '/mod_smoothlingua/imports';
    }

    /**
     * Возвращает локатор декодированного файла из фиксированного имени и ID.
     *
     * @param string $workdir Рабочий каталог владельца.
     * @param int $assetid Положительный ID вложения.
     * @return string Путь к запечатанному файлу.
     */
    public static function asset(string $workdir, int $assetid): string {
        if ($assetid <= 0) {
            self::fail('importworkspacemissing', 'decodeasset', 'assetid');
        }
        return rtrim($workdir, '/') . '/assets/' . $assetid . '.bin';
    }

    /**
     * Определяет корень урока по проверяемому пути, не заменяя его целью ссылки.
     *
     * @param string $path Нормализованный путь к источнику.
     * @param string $operation Фаза импорта.
     * @return array{workdir:string,managed:bool,lesson:string} Контракт локальных артефактов урока.
     */
    public static function lesson(string $path, string $operation): array {
        $lessondir = self::parent($path, $operation);
        $lessons = self::parent($lessondir, $operation);
        $managed = basename($lessons) === 'lessons' && preg_match('/\A(?:0|[1-9][0-9]*)\z/', basename($lessondir)) === 1;
        $workdir = $managed ? self::parent($lessons, $operation) : $lessondir;
        $spool = self::spool() . '/';
        if (str_starts_with($path, $spool) &&
                (!$managed || basename($path) !== 'lesson.json' || self::parent($workdir, $operation) . '/' !== $spool ||
                    preg_match('/\A[1-9][0-9]*\z/', basename($workdir)) !== 1)) {
            self::fail('importworkspacemissing', $operation, 'lessonpath');
        }
        return ['workdir' => $workdir, 'managed' => $managed, 'lesson' => basename($managed ? $lessondir : $path)];
    }

    /**
     * Сохраняет корень диска или UNC-ресурса при выделении родителя.
     *
     * @param string $path Нормализованный абсолютный путь.
     * @param string $operation Фаза импорта.
     * @return string Родитель или сам корень.
     */
    public static function parent(string $path, string $operation = 'workspace'): string {
        $root = self::root($path, $operation);
        return substr($path, 0, max(strlen($root), strrpos($path, '/')));
    }

    /**
     * Проверяет рабочий путь от dataroot либо от корня тома для самостоятельного читателя.
     *
     * @param string $path Абсолютный путь к каталогу.
     * @param string $operation Фаза импорта.
     * @param int|null $deadline Монотонная граница проверки отсутствия.
     * @return array|null Метаданные конечного каталога или подтверждённое отсутствие компонента.
     */
    public static function directory(string $path, string $operation, ?int $deadline = null): ?array {
        global $CFG;

        $path = self::normalize($path, $operation);
        $dataroot = self::normalize($CFG->dataroot, $operation);
        $root = $path === $dataroot || str_starts_with($path, rtrim($dataroot, '/') . '/')
            ? $dataroot : self::root($path, $operation);
        $stat = self::lstat($root);
        if ($stat === false) {
            self::fail('importio', $operation, 'workspaceaccess');
        }
        self::check_directory($root, $stat, $operation);
        $relative = ltrim(substr($path, strlen($root)), '/');
        if ($relative === '') {
            return $stat;
        }
        foreach (explode('/', $relative) as $component) {
            $child = rtrim($root, '/') . '/' . $component;
            $stat = self::entry($child, $operation, $deadline);
            if ($stat === null) {
                return null;
            }
            self::check_directory($child, $stat, $operation);
            $root = $child;
        }
        return $stat;
    }

    /**
     * Проверяет тип и каноническое написание каталога после lstat без следования ссылке.
     *
     * @param string $path Ожидаемый путь.
     * @param array $stat Результат свежего lstat.
     * @param string $operation Фаза импорта.
     */
    public static function check_directory(string $path, array $stat, string $operation): void {
        if (($stat['mode'] & self::TYPE) !== self::DIRECTORY) {
            self::fail('importworkspacemissing', $operation, 'workspacepath');
        }
        self::check_canonical($path, $operation);
    }

    /**
     * Создаёт только недостающие владельцу каталоги, от проверенного родителя до его задания.
     *
     * @param int $importid Положительный ID задания.
     * @return string Проверенный путь рабочего каталога.
     */
    public static function create_job(int $importid): string {
        $path = self::job($importid);
        $relative = '';
        $root = self::parent(self::parent(self::spool()));
        $operation = 'copyzip';
        if (self::directory($root, $operation) === null) {
            self::fail('importworkspacemissing', $operation, 'workspacepath');
        }
        foreach (['mod_smoothlingua', 'imports', (string) $importid] as $component) {
            $relative = $relative === '' ? $component : $relative . '/' . $component;
            $child = rtrim($root, '/') . '/' . $relative;
            $stat = self::entry($child, $operation);
            if ($stat === null) {
                if (make_upload_directory($relative, false) === false) {
                    self::fail('importio', $operation, 'workspacecreate');
                }
                $stat = self::entry($child, $operation);
                if ($stat === null) {
                    self::fail('importio', $operation, 'workspacecreate');
                }
            }
            self::check_directory($child, $stat, $operation);
        }
        return $path;
    }

    /**
     * Проверяет или создаёт дочерний каталог после проверки его родителей.
     *
     * @param string $path Ожидаемый абсолютный путь.
     * @param string $operation Фаза импорта.
     */
    public static function create_directory(string $path, string $operation): void {
        if (self::directory($path, $operation) !== null) {
            return;
        }
        if (self::directory(self::parent($path, $operation), $operation) === null) {
            self::fail('importworkspacemissing', $operation, 'workspacepath');
        }
        // При одновременном создании решение принимает повторная проверка типа каталога.
        @mkdir($path, 0700);
        if (self::directory($path, $operation) === null) {
            self::fail('importio', $operation, 'mkdir');
        }
    }

    /**
     * Проверяет предков и получает свежие метаданные объекта без разыменования.
     *
     * @param string $path Нормализованный абсолютный путь.
     * @param string $operation Фаза импорта.
     * @param int|null $deadline Монотонная граница проверки отсутствия.
     * @return array|null Метаданные или подтверждённое отсутствие.
     */
    public static function node(string $path, string $operation, ?int $deadline = null): ?array {
        $path = self::normalize($path, $operation);
        if (self::directory(self::parent($path, $operation), $operation, $deadline) === null) {
            return null;
        }
        return self::entry($path, $operation, $deadline);
    }

    /**
     * Проверяет конечный объект под уже проверенным родителем.
     *
     * @param string $path Абсолютный путь с конечным именем.
     * @param string $operation Фаза импорта.
     * @param int|null $deadline Монотонная граница проверки отсутствия.
     * @return array|null Метаданные или отсутствие имени в доступном родителе.
     */
    public static function entry(string $path, string $operation, ?int $deadline = null): ?array {
        $path = self::normalize($path, $operation);
        $stat = self::lstat($path);
        if ($stat !== false) {
            return $stat;
        }
        $parent = self::parent($path, $operation);
        // На POSIX чтение имён возможно и без права поиска внутри каталога.
        if (PHP_OS_FAMILY !== 'Windows' && !is_executable($parent)) {
            self::fail('importio', $operation, 'workspaceaccess');
        }
        $directory = @opendir($parent);
        if ($directory === false) {
            self::fail('importio', $operation, 'workspaceaccess');
        }
        try {
            $name = basename($path);
            while (($entry = readdir($directory)) !== false) {
                if ($deadline !== null && hrtime(true) >= $deadline) {
                    self::fail('importprofilelimit', $operation, 'budget');
                }
                // Сравнение без учёта регистра здесь только запрещает считать объект отсутствующим.
                if ($entry === $name || (PHP_OS_FAMILY === 'Windows' && strcasecmp($entry, $name) === 0)) {
                    self::fail('importio', $operation, 'workspacestat');
                }
            }
        } finally {
            closedir($directory);
        }
        return null;
    }

    /**
     * Сверяет канонический путь с ожидаемым после независимой проверки типа.
     *
     * @param string $path Ожидаемый нормализованный путь.
     * @param string $operation Фаза импорта.
     */
    private static function check_canonical(string $path, string $operation): void {
        $canonical = @realpath($path);
        if ($canonical === false) {
            self::fail('importio', $operation, 'workspaceaccess');
        }
        if (self::normalize($canonical, $operation) !== self::normalize($path, $operation)) {
            self::fail('importworkspacemissing', $operation, 'workspacepath');
        }
    }

    /**
     * Читает lstat без использования результатов предыдущего разрешения пути.
     *
     * @param string $path Локальный путь.
     * @return array|false Метаданные без следования конечной ссылке.
     */
    private static function lstat(string $path): array|false {
        clearstatcache(true);
        return @lstat($path);
    }

    /**
     * Проверяет обычный файл с одной ссылкой и проверяемой идентичностью.
     *
     * @param string $path Ожидаемый локатор рабочего файла.
     * @param string $operation Фаза импорта.
     * @return array|false Метаданные или подтверждённое отсутствие файла.
     */
    public static function file(string $path, string $operation): array|false {
        $path = self::normalize($path, $operation);
        $stat = self::node($path, $operation);
        if ($stat === null) {
            return false;
        }
        if (!self::single_file($stat)) {
            self::fail('importworkspacemissing', $operation, 'filetype');
        }
        self::check_canonical($path, $operation);
        return $stat;
    }

    /**
     * Открывает рабочий файл и сверяет дескриптор с текущим именем и исходным lstat.
     *
     * @param string $path Нормализованный путь.
     * @param string $mode Неусекающий двоичный режим или исключительное создание.
     * @param string $operation Фаза импорта.
     * @return resource Проверенный дескриптор.
     */
    public static function open(string $path, string $mode, string $operation) {
        if (!in_array($mode, ['rb', 'r+b', 'x+b'], true)) {
            throw new \coding_exception('Unsupported import workspace file mode');
        }
        $path = self::normalize($path, $operation);
        $expected = self::file($path, $operation);
        if ($expected === false && $mode !== 'x+b') {
            self::fail('importworkspacemissing', $operation, 'missingfile');
        }
        $stream = @fopen($path, $mode);
        if ($stream === false) {
            self::fail('importio', $operation, 'open');
        }
        try {
            $opened = fstat($stream);
            if ($opened === false) {
                self::fail('importio', $operation, 'stat');
            }
            $current = self::file($path, $operation);
            if (!self::single_file($opened) || $current === false || !self::same_file($current, $opened) ||
                    ($expected !== false && !self::same_file($expected, $opened))) {
                self::fail('importworkspacemissing', $operation, 'fileidentity');
            }
            return $stream;
        } catch (\Throwable $failure) {
            fclose($stream);
            throw $failure;
        }
    }

    /**
     * Проверяет признаки файла по stat, включая наличие реального ID на Windows.
     *
     * @param array $stat Метаданные файла или потока.
     * @return bool Истина для обычного файла с проверяемой идентичностью и одной ссылкой.
     */
    private static function single_file(array $stat): bool {
        return ($stat['mode'] & self::TYPE) === self::FILE && $stat['nlink'] === 1 &&
            ($stat['dev'] !== 0 || $stat['ino'] !== 0);
    }

    /**
     * Сравнивает идентификаторы файлов, полученные из дескриптора или lstat.
     *
     * @param array $expected Метаданные ранее проверенного файла.
     * @param array $actual Текущие метаданные.
     * @return bool Подтверждение идентичности.
     */
    public static function same_file(array $expected, array $actual): bool {
        return $expected['dev'] === $actual['dev'] && $expected['ino'] === $actual['ino'] &&
            ($actual['dev'] !== 0 || $actual['ino'] !== 0);
    }

    /**
     * Удаляет один объект как лист, включая ссылку Windows на каталог.
     *
     * @param string $path Путь объекта под проверенным родителем.
     * @param array $stat Результат lstat без разыменования.
     * @param string $operation Фаза импорта.
     */
    public static function remove(string $path, array $stat, string $operation): void {
        $type = $stat['mode'] & self::TYPE;
        if ($type === self::DIRECTORY) {
            self::check_directory($path, $stat, $operation);
            $removed = @rmdir($path);
        } else if ($type === self::LINK) {
            // Оба вызова удаляют саму ссылку. rmdir нужен для ссылок Windows на каталоги.
            $removed = @unlink($path) || (PHP_OS_FAMILY === 'Windows' && @rmdir($path));
        } else if ($type === self::FILE) {
            $removed = @unlink($path);
        } else {
            self::fail('importworkspacemissing', $operation, 'workspacetype');
        }
        if (!$removed) {
            self::fail('importio', $operation, 'workspaceremove');
        }
    }

    /**
     * Выдаёт безопасную диагностику без локального пути.
     *
     * @param string $code Код сообщения импорта.
     * @param string $operation Фаза импорта.
     * @param string $reason Краткая причина.
     */
    private static function fail(string $code, string $operation, string $reason): never {
        throw new \moodle_exception($code, 'mod_smoothlingua', '', (object) [
            'operation' => $operation, 'reason' => $reason, 'entryname' => null,
        ]);
    }
}
