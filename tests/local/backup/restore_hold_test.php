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

namespace mod_smoothlingua\local\backup;

use core\lock\lock;
use core\lock\lock_config;
use core\lock\lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет владение временными ссылками Restore через штатные File API и Lock API.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(restore_hold::class)]
final class restore_hold_test extends \advanced_testcase {
    /** @var int Контекст закрытой области. */
    private int $contextid;

    /** @var string Подкаталог одной распакованной копии в backup temp. */
    private string $restoreid;

    /** Изолирует тест от транзакции PHPUnit, чтобы наблюдать границы Restore. */
    protected function setUp(): void {
        parent::setUp();
        global $CFG;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/backup/util/helper/backup_file_manager.class.php');
        require_once($CFG->dirroot . '/mod/smoothlingua/lib.php');
        $this->contextid = (int) \context_system::instance()->id;
        $this->restoreid = bin2hex(random_bytes(16));
    }

    /** Убирает распакованные файлы этой проверки из общего backup temp. */
    protected function tearDown(): void {
        global $CFG;
        try {
            $directory = $CFG->backuptempdir . '/' . $this->restoreid;
            if (is_dir($directory)) {
                fulldelete($directory);
            }
        } finally {
            parent::tearDown();
        }
    }

    /** Записывает payload в стандартную структуру распакованного архива Moodle. */
    private function payload(string $bytes): string {
        $hash = sha1($bytes);
        $base = \backup_file_manager::get_backup_storage_base_dir($this->restoreid);
        $path = $base . '/' . \backup_file_manager::get_backup_content_file_location($hash);
        make_writable_directory(dirname($path));
        self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        return $path;
    }

    /**
     * Возвращает учтённые File API записи закрытой области.
     *
     * @return list<\stored_file>
     */
    private function members(bool $includedirs = true): array {
        return array_values(get_file_storage()->get_area_files(
            $this->contextid,
            'mod_smoothlingua',
            'restorehold',
            false,
            'f.id ASC',
            $includedirs,
        ));
    }

    /**
     * Создаёт ссылку с известным источником и временем; позволяет изменить одно поле владельца.
     *
     * @param array<string, int|string|null> $fields Поля контрольного владельца.
     */
    private function file(int $itemid, string $bytes, int $created, array $fields = []): \stored_file {
        return get_file_storage()->create_file_from_string($fields + [
            'contextid' => $this->contextid,
            'component' => 'mod_smoothlingua',
            'filearea' => 'restorehold',
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => str_repeat('a', 32) . '-' . sha1($bytes),
            'userid' => null,
            'timecreated' => $created,
        ], $bytes);
    }

    /** Проверяет сохранение именно исходной логической записи и её байтов. */
    private function assert_file_survives(\stored_file $expected, string $bytes): void {
        $actual = get_file_storage()->get_file_by_id($expected->get_id());
        self::assertInstanceOf(\stored_file::class, $actual);
        self::assertSame($expected->get_pathnamehash(), $actual->get_pathnamehash());
        self::assertSame($bytes, $actual->get_content());
    }

    /** Наблюдает ссылку с точным источником, приватную выдачу и удаление корня. */
    public function test_pin_uses_private_system_area_and_removes_only_its_links(): void {
        $fs = get_file_storage();
        $bytes = "payload\0for restore";
        $hold = restore_hold::open();
        try {
            $hold->pin($this->payload($bytes), sha1($bytes), strlen($bytes));
            $hold->check_lease();
            self::assertCount(2, $this->members());
            [$pin] = $this->members(false);
            $itemid = (int) $pin->get_itemid();
            self::assertGreaterThan(0, $itemid);
            self::assertLessThanOrEqual(2_147_483_647, $itemid);
            self::assertSame('/', $pin->get_filepath());
            self::assertMatchesRegularExpression('/^[a-f0-9]{32}-' . sha1($bytes) . '$/D', $pin->get_filename());
            self::assertSame(sha1($bytes), $pin->get_contenthash());
            self::assertSame(strlen($bytes), (int) $pin->get_filesize());
            self::assertSame($bytes, $pin->get_content());
            self::assertNull($pin->get_userid());
            self::assertEmpty($pin->get_source());
            self::assertEmpty($pin->get_author());
            self::assertFalse($pin->is_external_file());
            self::assertNull($pin->get_referencefileid());

            $user = $this->getDataGenerator()->create_user();
            $this->setUser($user);
            $draft = $this->file($itemid, $bytes, time(), [
                'contextid' => \context_user::instance($user->id)->id,
                'component' => 'user',
                'filearea' => 'draft',
                'filename' => $pin->get_filename(),
                'userid' => $user->id,
            ]);
            $ctx = \context_system::instance();
            $name = $pin->get_filename();
            self::assertNull(get_file_browser()->get_file_info($ctx, 'mod_smoothlingua', 'restorehold', $itemid, '/', $name));
            self::assertFalse(smoothlingua_pluginfile(get_site(), null, $ctx, 'restorehold', [$itemid, $name], false));
            $root = $fs->get_file($ctx->id, 'mod_smoothlingua', 'restorehold', $itemid, '/', '.');
            self::assertInstanceOf(\stored_file::class, $root);
            self::assertNull($root->get_userid());
        } finally {
            $hold->release();
        }
        self::assertSame([], $this->members());
        $this->assert_file_survives($draft, $bytes);
    }

    /** Откат target и освобождение одной операции сохраняют ссылку второй операции на те же байты. */
    public function test_rollback_and_release_preserve_another_hold_with_the_same_hash(): void {
        global $DB;
        $path = $this->payload('shared');
        $course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($course->id);
        $first = restore_hold::open();
        try {
            $first->pin($path, sha1('shared'), 6);
            [$origin] = $this->members(false);
            $second = restore_hold::open();
            try {
                $second->pin($path, sha1('shared'), 6);
                [$original, $other] = $this->members(false);
                self::assertSame($origin->get_id(), $original->get_id());
                self::assertNotEquals($origin->get_itemid(), $other->get_itemid());
                $transaction = $DB->start_delegated_transaction();
                $abort = new \RuntimeException('rollback');
                try {
                    $target = get_file_storage()->create_file_from_storedfile([
                        'contextid' => $context->id,
                        'component' => 'course',
                        'filearea' => 'summary',
                        'itemid' => 0,
                        'filename' => 'restored.txt',
                    ], $other);
                    $second->check_lease();
                } finally {
                    try {
                        $transaction->rollback($abort);
                    } catch (\RuntimeException $e) {
                        self::assertSame($abort, $e);
                    }
                }
                self::assertFalse(get_file_storage()->get_file_by_id($target->get_id()));
                $this->assert_file_survives($other, 'shared');
            } finally {
                $second->release();
            }
            $this->assert_file_survives($origin, 'shared');
            self::assertCount(2, $this->members());
        } finally {
            $first->release();
        }
        self::assertSame([], $this->members());
    }

    /** Подмена записи тем же именем и байтами не передаёт операции права на новый ID. */
    public function test_release_preserves_replacement_and_nonempty_root(): void {
        $hold = restore_hold::open();
        try {
            $hold->pin($this->payload('first'), sha1('first'), 5);
            [$first] = $this->members(false);
            $hold->pin($this->payload('second'), sha1('second'), 6);
            $itemid = (int) $first->get_itemid();
            $first->delete();
            $peer = $this->file($itemid, 'first', time(), ['filename' => $first->get_filename()]);
            self::assertNotEquals($first->get_id(), $peer->get_id());
        } finally {
            $hold->release();
        }
        $this->assert_file_survives($peer, 'first');
        self::assertCount(2, $this->members());
        self::assertInstanceOf(\stored_file::class, get_file_storage()->get_file(
            $this->contextid,
            'mod_smoothlingua',
            'restorehold',
            $itemid,
            '/',
            '.',
        ));
    }

    /**
     * Подтверждённое ранее содержимое может исчезнуть или измениться до повторного открытия.
     *
     * @return array<string, array{string}>
     */
    public static function invalid_sources(): array {
        return [
            'байты изменены при той же длине' => ['bytes'],
            'неверный заявленный размер' => ['size'],
            'файл исчез' => ['missing'],
            'символическая ссылка' => ['symlink'],
            'файл со второй жёсткой ссылкой' => ['hardlink'],
        ];
    }

    /** Ошибка второго pin сохраняет первый до release и не подбирает байты у соседа. */
    #[DataProvider('invalid_sources')]
    public function test_pin_rechecks_the_source(string $fault): void {
        $bytes = 'archive';
        $path = $this->payload($bytes);
        $size = strlen($bytes);
        $peer = $this->file(77, $bytes, time(), ['filearea' => 'intro']);
        switch ($fault) {
            case 'bytes':
                self::assertSame($size, file_put_contents($path, str_repeat('x', $size)));
                break;
            case 'size':
                $size++;
                break;
            case 'missing':
                self::assertTrue(unlink($path));
                break;
            case 'symlink':
                self::assertTrue(rename($path, $path . '.original'));
                self::assertTrue(symlink($path . '.original', $path));
                break;
            case 'hardlink':
                self::assertTrue(link($path, $path . '.second'));
                break;
        }
        clearstatcache(true, $path);
        $hold = restore_hold::open();
        try {
            $hold->pin($this->payload('good'), sha1('good'), 4);
            [$good] = $this->members(false);
            $error = null;
            try {
                $hold->pin($path, sha1($bytes), $size);
            } catch (\Exception $e) {
                $error = $e;
            }
            self::assertNotNull($error);
            $this->assert_file_survives($good, 'good');
        } finally {
            $hold->release();
        }
        self::assertSame([], $this->members());
        $this->assert_file_survives($peer, $bytes);
    }

    /** Корень получает тестовую дату штатным копированием записи каталога. */
    private function aged_root(int $itemid, int $created): \stored_file {
        $fs = get_file_storage();
        $root = $fs->create_directory($this->contextid, 'mod_smoothlingua', 'restorehold', $itemid, '/');
        return $fs->create_file_from_storedfile(['timecreated' => $created], $root);
    }

    /** Проверяет выбор просроченного файла и отдельную судьбу пустого и непустого корней. */
    public function test_reclaim_proves_ownership_and_root_emptiness(): void {
        $old = time() - 3 * DAYSECS;
        $user = $this->getDataGenerator()->create_user();
        $empty = $this->aged_root(101, $old);
        $guarded = $this->aged_root(102, $old);
        $eligible = $this->file(102, 'eligible', $old);
        $fresh = $this->file(102, 'fresh', time());
        $peers = [
            $this->file(102, 'eligible', $old, ['filename' => 'outside-protocol']),
            $this->file(103, 'eligible', $old, ['userid' => $user->id]),
            $this->file(104, 'eligible', $old, ['filepath' => '/nested/']),
            $this->file(102, 'eligible', $old, ['contextid' => \context_user::instance($user->id)->id]),
            $this->file(102, 'eligible', $old, ['filearea' => 'intro']),
        ];

        restore_hold::reclaim(hrtime(true) - 1);
        $this->assert_file_survives($eligible, 'eligible');
        for ($i = 0; $i < 2; $i++) {
            restore_hold::reclaim(hrtime(true) + 2_000_000_000);
            self::assertFalse(get_file_storage()->get_file_by_id($empty->get_id()));
            self::assertFalse(get_file_storage()->get_file_by_id($eligible->get_id()));
            self::assertInstanceOf(\stored_file::class, get_file_storage()->get_file_by_id($guarded->get_id()));
            $this->assert_file_survives($fresh, 'fresh');
            foreach ($peers as $peer) {
                $this->assert_file_survives($peer, 'eligible');
            }
        }
    }

    /** Сравнивает все три стороны порога в одной секунде системных часов. */
    public function test_expiry_is_strictly_older_than_two_days(): void {
        for ($i = 1; $i <= 3; $i++) {
            $now = time();
            $this->mock_clock_with_frozen($now);
            $cutoff = $now - 2 * DAYSECS;
            $expired = $this->file($i, 'old', $cutoff - 1);
            $boundary = $this->file($i, 'equal', $cutoff);
            $recent = $this->file($i, 'young', $cutoff + 1);
            restore_hold::reclaim(hrtime(true) + 2_000_000_000);
            if (time() !== $now) {
                continue;
            }
            self::assertFalse(get_file_storage()->get_file_by_id($expired->get_id()));
            $this->assert_file_survives($boundary, 'equal');
            $this->assert_file_survives($recent, 'young');
            return;
        }
        self::fail('Не удалось наблюдать границу в пределах одной секунды.');
    }

    /** Курсор продвигается через целую порцию свежих строк к следующей просроченной. */
    public function test_reclaim_resumes_after_128_scanned_rows(): void {
        $now = time();
        for ($i = 1; $i <= 127; $i++) {
            $this->file(201, (string) $i, $now);
        }
        self::assertCount(128, $this->members());
        $tail = $this->file(202, 'tail', $now - 3 * DAYSECS);
        restore_hold::reclaim(hrtime(true) + 2_000_000_000);
        $this->assert_file_survives($tail, 'tail');
        self::assertSame(128, (int) get_config('mod_smoothlingua', 'restoreholdreclaimoffset'));
        restore_hold::reclaim(hrtime(true) + 2_000_000_000);
        self::assertFalse(get_file_storage()->get_file_by_id($tail->get_id()));
        self::assertSame(0, (int) get_config('mod_smoothlingua', 'restoreholdreclaimoffset'));
        self::assertCount(127, $this->members(false));
    }

    /** Берёт фабрику на независимой сессии СУБД, чтобы избежать рекурсивных MySQL locks. */
    private function peer_factory(\moodle_database $connection): lock_factory {
        global $DB;
        $original = $DB;
        try {
            $DB = $connection;
            return lock_config::get_lock_factory('mod_smoothlingua_restorehold');
        } finally {
            $DB = $original;
        }
    }

    /** Открывает независимое соединение с текущей тестовой базой PHPUnit. */
    private function peer_connection(): \moodle_database {
        global $DB;
        $config = $DB->export_dbconfig();
        $connection = \moodle_database::get_driver_instance($config->dbtype, $config->dblibrary);
        $connection->connect(
            $config->dbhost,
            $config->dbuser,
            $config->dbpass,
            $config->dbname,
            $config->prefix,
            $config->dboptions ?? [],
        );
        return $connection;
    }

    /** Проверяет тот же ресурс Lock API до release и после него из отдельной сессии. */
    public function test_open_holds_native_shard_until_release(): void {
        $connection = $this->peer_connection();
        try {
            $factory = $this->peer_factory($connection);
            $hold = restore_hold::open();
            try {
                $hold->pin($this->payload('locked'), sha1('locked'), 6);
                [$pin] = $this->members(false);
                $resource = 'smoothlingua_restorehold:' . ((int) $pin->get_itemid() % 64);
                $probe = $factory->get_lock($resource, 0, DAYSECS);
                if ($probe instanceof lock) {
                    $probe->release();
                }
                self::assertFalse($probe);
            } finally {
                $hold->release();
            }
            $probe = $factory->get_lock($resource, 0, DAYSECS);
            self::assertInstanceOf(lock::class, $probe);
            $probe->release();
        } finally {
            $connection->dispose();
        }
    }

    /** Занятая другим клиентом группа сохраняется при уборке свободного соседа. */
    public function test_reclaim_retries_busy_shard_after_peer_unlocks(): void {
        $connection = $this->peer_connection();
        try {
            $old = time() - 3 * DAYSECS;
            $held = $this->file(65, 'held', $old);
            $free = $this->file(66, 'free', $old);
            $factory = $this->peer_factory($connection);
            $lock = $factory->get_lock('smoothlingua_restorehold:1', 0, DAYSECS);
            self::assertInstanceOf(lock::class, $lock);
            try {
                restore_hold::reclaim(hrtime(true) + 2_000_000_000);
                $this->assert_file_survives($held, 'held');
                self::assertFalse(get_file_storage()->get_file_by_id($free->get_id()));
            } finally {
                $lock->release();
            }
            restore_hold::reclaim(hrtime(true) + 2_000_000_000);
            self::assertFalse(get_file_storage()->get_file_by_id($held->get_id()));
        } finally {
            $connection->dispose();
        }
    }
}
