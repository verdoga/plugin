<?php
// This file is part of Moodle - http://moodle.org/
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

namespace mod_smoothlingua\local\import;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Проверяет локатор задания относительно канонического каталога Moodle.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(workspace_path::class)]
#[UsesClass(package_reader::class)]
final class workspace_path_test extends \basic_testcase {
    /** Локатор пригоден до создания каталога, после создания Moodle и после удаления файла вручную. */
    #[DataProvider('rootnames')]
    public function test_job_path_under_canonical_moodle_root(string $name): void {
        global $CFG;

        $fixture = make_request_directory() . '/' . $name;
        self::assertTrue(mkdir($fixture));
        $canonical = realpath($fixture);
        self::assertIsString($canonical);
        $normalized = DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $canonical) : $canonical;
        $relative = 'mod_smoothlingua/imports/42';
        $original = $CFG->dataroot;
        try {
            $CFG->dataroot = $canonical;
            $path = workspace_path::job(42);
            self::assertSame($normalized . '/' . $relative, $path);
            self::assertDirectoryDoesNotExist($path);

            $created = make_upload_directory($relative);
            self::assertIsString($created);
            self::assertSame(realpath($created), realpath($path));
            $partial = $created . '/package.zip.part';
            self::assertSame(4, file_put_contents($partial, "\x00\r\n\xff"));
            self::assertTrue(unlink($partial));
            $reader = new package_reader($created, [
                'minadmittedns' => ['cleanspool' => 1000],
                'maxfreshworkns' => 4000000000,
                'maxslicefileops' => 4,
            ]);
            self::assertSame('done', $reader->cleanup(hrtime(true) + 4000000000));
            self::assertDirectoryDoesNotExist($path);
            self::assertSame('done', $reader->cleanup(hrtime(true) + 4000000000));
        } finally {
            $CFG->dataroot = $original;
        }
    }

    /** @return array<string,array{string}> Имена каталогов, допустимые в нативной файловой системе. */
    public static function rootnames(): array {
        $names = ['имя с пробелами' => ['Moodle data space']];
        if (DIRECTORY_SEPARATOR === '/') {
            $names['литеральная обратная косая черта'] = ['Moodle data\\space'];
        }
        return $names;
    }

    /** Идентификаторы задания должны быть положительными. */
    #[DataProvider('invalidids')]
    public function test_job_rejects_nonpositive_id(int $importid): void {
        $this->expectException(\Exception::class);
        workspace_path::job($importid);
    }

    /** @return array<string,array{int}> Недопустимые идентификаторы задания. */
    public static function invalidids(): array {
        return ['нулевой' => [0], 'отрицательный' => [-1]];
    }
}
