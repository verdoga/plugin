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

use core\context\system;
use core\exception\moodle_exception;
use core\lock\lock;
use core\lock\lock_config;
use core\lock\lock_factory;
use file_exception;
use file_storage;
use stored_file;

/**
 * Удерживает ссылки File API на проверенные байты до завершения Restore.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class restore_hold {
    /** @var string Владелец системной области и настройки курсора. */
    private const string COMPONENT = 'mod_smoothlingua';

    /** @var string Закрытая область временных файлов. */
    private const string AREA = 'restorehold';

    /** @var string Курсор просмотра записей при уборке. */
    private const string CURSOR = 'restoreholdreclaimoffset';

    /** @var int Число ресурсов Lock API для всех временных ссылок. */
    private const int SHARDS = 64;

    /** @var int Верхняя граница положительного itemid. */
    private const int MAX_ITEMID = 2_147_483_647;

    /** @var int Максимум попыток резервирования. */
    private const int OPEN_ATTEMPTS = 8;

    /** @var int Максимум файловых записей в порции уборки. */
    private const int RECLAIM_LIMIT = 128;

    /** @var lock_factory|null Общая фабрика сохраняет учёт занятых ресурсов в одном процессе. */
    private static ?lock_factory $factory = null;

    /** @var array<string, int|null> Точные имена попыток и ID полученных файловых записей. */
    private array $attempts = [];

    /**
     * Сохраняет владение проверенным пустым itemid.
     *
     * @param file_storage $storage Хранилище Moodle.
     * @param int $contextid Идентификатор системного контекста.
     * @param int $itemid Резервируемая группа ссылок.
     * @param string $nonce Префикс собственных имён файлов.
     * @param int $expires Безопасная монотонная граница владения в наносекундах.
     * @param lock|null $handle Блокировка группы до закрытия hold.
     */
    private function __construct(
        private readonly file_storage $storage,
        private readonly int $contextid,
        private readonly int $itemid,
        private readonly string $nonce,
        private readonly int $expires,
        private ?lock $handle,
    ) {
    }

    /**
     * Резервирует пустую группу под штатной блокировкой до начала DML активности.
     *
     * @return self Владение временными ссылками одной операции.
     */
    public static function open(): self {
        global $DB;

        $DB->transactions_forbidden();
        $storage = get_file_storage();
        $contextid = (int) system::instance()->id;
        $nonce = bin2hex(random_bytes(16));
        $tried = [];
        for ($attempt = 0; $attempt < self::OPEN_ATTEMPTS; $attempt++) {
            $itemid = random_int(1, self::MAX_ITEMID);
            if (isset($tried[$itemid])) {
                continue;
            }
            $tried[$itemid] = true;
            $hold = self::reserve_item($storage, $contextid, $itemid, $nonce);
            if ($hold !== null) {
                return $hold;
            }
        }
        throw new moodle_exception('importdefer_lock', self::COMPONENT);
    }

    /**
     * Сохраняет одну временную ссылку на файл проверенного архива.
     *
     * @param string $path Канонический путь из подготовленного дерева Restore.
     * @param string $hash Проверенный SHA-1.
     * @param int $size Проверенный размер в байтах.
     */
    public function pin(string $path, string $hash, int $size): void {
        global $DB;

        $DB->transactions_forbidden();
        $this->check_lease();
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (preg_match('/\A[a-f0-9]{40}\z/', $hash) !== 1 || $size < 0
                || $stat === false || ($stat['mode'] & 0170000) !== 0100000
                || $stat['nlink'] !== 1 || $stat['size'] !== $size || realpath($path) !== $path) {
            throw new moodle_exception('restorefilemismatch', self::COMPONENT);
        }
        $filename = $this->nonce . '-' . $hash;
        if (array_key_exists($filename, $this->attempts)) {
            throw new moodle_exception('restorefilemismatch', self::COMPONENT);
        }

        // File API может записать строку до исключения и не вернуть объект.
        $this->attempts[$filename] = null;
        $this->check_lease();
        $file = $this->storage->create_file_from_pathname([
            'contextid' => $this->contextid,
            'component' => self::COMPONENT,
            'filearea' => self::AREA,
            'itemid' => $this->itemid,
            'filepath' => '/',
            'filename' => $filename,
            'userid' => null,
        ], $path);
        $this->check_lease();
        $this->check_pin($file, $filename, $hash, $size);
    }

    /**
     * Проверяет безопасную границу до истечения lease в record backend Moodle.
     */
    public function check_lease(): void {
        if ($this->handle === null || hrtime(true) >= $this->expires) {
            throw new moodle_exception('importdefer_lock', self::COMPONENT);
        }
    }

    /**
     * Удаляет собственные ссылки и освобождает ресурс после завершения DML.
     */
    public function release(): void {
        global $DB;

        $handle = $this->handle;
        if ($handle === null) {
            return;
        }
        $DB->transactions_forbidden();
        try {
            if ($this->attempts === []) {
                return;
            }
            foreach ($this->attempts as $filename => $fileid) {
                $this->delete_pin($filename, $fileid);
            }
            $this->check_lease();
            $root = self::only_root($this->storage, $this->contextid, $this->itemid);
            if ($root !== false) {
                $this->check_lease();
                $root->delete();
            }
        } finally {
            $this->handle = null;
            self::unlock($handle);
        }
    }

    /**
     * Обрабатывает одну ограниченную порцию старых ссылок.
     *
     * @param int $deadlinens Монотонная граница вызова в наносекундах.
     */
    public static function reclaim(int $deadlinens): void {
        global $DB;

        if (hrtime(true) >= $deadlinens) {
            return;
        }
        $DB->transactions_forbidden();
        $value = get_config(self::COMPONENT, self::CURSOR);
        $offset = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => PHP_INT_MAX - self::RECLAIM_LIMIT],
        ]);
        if ($offset === false) {
            $offset = 0;
        }
        $storage = get_file_storage();
        $contextid = (int) system::instance()->id;
        if (hrtime(true) >= $deadlinens) {
            return;
        }

        $files = $storage->get_area_files(
            $contextid, self::COMPONENT, self::AREA, false, 'f.id ASC', true, 0, $offset, self::RECLAIM_LIMIT,
        );
        $cutoff = time() - 2 * DAYSECS;
        $viewed = 0;
        $remaining = 0;
        foreach ($files as $file) {
            if (hrtime(true) >= $deadlinens) {
                break;
            }
            $viewed++;
            if (!self::reclaim_file($storage, $file, $contextid, $cutoff, $deadlinens)) {
                $remaining++;
            }
        }
        // Удалённые строки больше не занимают позиции в следующей выборке.
        $next = $viewed === count($files) && $viewed < self::RECLAIM_LIMIT ? 0 : $offset + $remaining;
        if ((string) $next !== $value) {
            set_config(self::CURSOR, (string) $next, self::COMPONENT);
        }
    }

    /**
     * Резервирует точный itemid только при отсутствии файлов и каталога.
     *
     * @param file_storage $storage Хранилище Moodle.
     * @param int $contextid Идентификатор системного контекста.
     * @param int $itemid Кандидат на резервирование.
     * @param string $nonce Префикс имён текущей операции.
     * @return self|null Новый владелец или признак занятого itemid или ресурса.
     */
    private static function reserve_item(file_storage $storage, int $contextid, int $itemid, string $nonce): ?self {
        $started = hrtime(true);
        $handle = self::lock_item($itemid);
        if ($handle === false) {
            return null;
        }
        $reserved = false;
        try {
            $files = $storage->get_area_files($contextid, self::COMPONENT, self::AREA, $itemid, '', true, 0, 0, 1);
            if ($files !== []) {
                return null;
            }
            $expires = $started + (DAYSECS - 1) * 1_000_000_000;
            $hold = new self($storage, $contextid, $itemid, $nonce, $expires, $handle);
            $hold->check_lease();
            $reserved = true;
            return $hold;
        } finally {
            if (!$reserved) {
                self::unlock($handle);
            }
        }
    }

    /**
     * Проверяет полученное владение и соответствие файла проверенному payload.
     *
     * @param stored_file $file Объект, возвращённый File API.
     * @param string $filename Точное имя попытки.
     * @param string $hash Ожидаемый SHA-1.
     * @param int $size Ожидаемый размер.
     */
    private function check_pin(stored_file $file, string $filename, string $hash, int $size): void {
        $fileid = (int) $file->get_id();
        if ($fileid <= 0 || !self::has_scope($file, $this->contextid, $this->itemid) || $file->get_filename() !== $filename) {
            throw new moodle_exception('restorefilemismatch', self::COMPONENT);
        }
        $this->attempts[$filename] = $fileid;
        if ($file->get_contenthash() !== $hash || (int) $file->get_filesize() !== $size) {
            throw new moodle_exception('restorefilemismatch', self::COMPONENT);
        }
    }

    /**
     * Перечитывает и удаляет точную ссылку попытки при действующем владении.
     *
     * @param string $filename Точное имя попытки.
     * @param int|null $fileid ID при полученном объекте File API.
     */
    private function delete_pin(string $filename, ?int $fileid): void {
        $this->check_lease();
        $file = $this->storage->get_file($this->contextid, self::COMPONENT, self::AREA, $this->itemid, '/', $filename);
        if ($file === false || !self::has_scope($file, $this->contextid, $this->itemid) || $file->get_filename() !== $filename
                || ($fileid !== null && (int) $file->get_id() !== $fileid)) {
            return;
        }
        $this->check_lease();
        $file->delete();
    }

    /**
     * Убирает запись после повторной проверки File API под блокировкой её ресурса.
     *
     * @param file_storage $storage Хранилище Moodle.
     * @param stored_file $candidate Запись из текущей порции.
     * @param int $contextid Системный контекст.
     * @param int $cutoff Исключающая граница возраста.
     * @param int $deadlinens Монотонная граница вызова.
     * @return bool Запись больше не занимает позицию в выборке.
     */
    private static function reclaim_file(
        file_storage $storage,
        stored_file $candidate,
        int $contextid,
        int $cutoff,
        int $deadlinens,
    ): bool {
        $itemid = (int) $candidate->get_itemid();
        if ($itemid < 1 || $itemid > self::MAX_ITEMID || (int) $candidate->get_timecreated() >= $cutoff) {
            return false;
        }
        $handle = self::lock_item($itemid);
        if ($handle === false) {
            return false;
        }
        try {
            if (hrtime(true) >= $deadlinens) {
                return false;
            }
            $file = $storage->get_file_by_id((int) $candidate->get_id());
            if ($file === false) {
                return true;
            }
            if (!self::has_scope($file, $contextid, $itemid) || (int) $file->get_timecreated() >= $cutoff
                    || hrtime(true) >= $deadlinens || !self::can_reclaim($storage, $file, $contextid, $itemid)
                    || hrtime(true) >= $deadlinens) {
                return false;
            }
            return $file->delete();
        } finally {
            self::unlock($handle);
        }
    }

    /**
     * Проверяет каноническое имя или доказывает, что в группе остался только корень.
     *
     * @param file_storage $storage Хранилище Moodle.
     * @param stored_file $file Перечитанная запись.
     * @param int $contextid Системный контекст.
     * @param int $itemid Группа временных ссылок.
     * @return bool Запись подходит для уборки по виду и имени.
     */
    private static function can_reclaim(file_storage $storage, stored_file $file, int $contextid, int $itemid): bool {
        if (!$file->is_directory()) {
            return preg_match('/\A[a-f0-9]{32}-[a-f0-9]{40}\z/', $file->get_filename()) === 1;
        }
        $root = self::only_root($storage, $contextid, $itemid);
        return $root !== false && (int) $root->get_id() === (int) $file->get_id();
    }

    /**
     * Находит корень, только если в группе нет других записей.
     *
     * @param file_storage $storage Хранилище Moodle.
     * @param int $contextid Системный контекст.
     * @param int $itemid Проверяемая группа.
     * @return stored_file|false Единственный пустой корень или признак отсутствия.
     */
    private static function only_root(file_storage $storage, int $contextid, int $itemid): stored_file|false {
        $files = $storage->get_area_files($contextid, self::COMPONENT, self::AREA, $itemid, '', true, 0, 0, 2);
        if (count($files) !== 1) {
            return false;
        }
        $file = reset($files);
        if (!self::has_scope($file, $contextid, $itemid) || !$file->is_directory()
                || (int) $file->get_filesize() !== 0 || $file->get_contenthash() !== sha1('')) {
            return false;
        }
        return $file;
    }

    /**
     * Проверяет закреплённые поля служебной области до чтения байтов или удаления.
     *
     * @param stored_file $file Проверяемая запись.
     * @param int $contextid Ожидаемый системный контекст.
     * @param int $itemid Ожидаемая группа.
     * @return bool Внутренняя запись непосредственно в корне нужной группы.
     */
    private static function has_scope(stored_file $file, int $contextid, int $itemid): bool {
        return (int) $file->get_contextid() === $contextid && $file->get_component() === self::COMPONENT
            && $file->get_filearea() === self::AREA && (int) $file->get_itemid() === $itemid && $file->get_filepath() === '/'
            && $file->get_userid() === null && $file->get_referencefileid() === null && !$file->is_external_file();
    }

    /**
     * Запрашивает общий ресурс группы без ожидания.
     *
     * @param int $itemid Группа временных ссылок.
     * @return lock|false Собственная блокировка или признак занятости.
     */
    private static function lock_item(int $itemid): lock|false {
        self::$factory ??= lock_config::get_lock_factory('mod_smoothlingua_restorehold');
        return self::$factory->get_lock('smoothlingua_restorehold:' . ($itemid % self::SHARDS), 0, DAYSECS);
    }

    /**
     * Освобождает штатную блокировку записи или порции.
     *
     * @param lock $handle Собственная блокировка.
     */
    private static function unlock(lock $handle): void {
        if (!$handle->release()) {
            throw new file_exception('storedfileproblem');
        }
    }
}
