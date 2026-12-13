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

namespace mod_smoothlingua\local\review;

use mod_smoothlingua\local\player\review_snapshot;

/**
 * Подаёт части одной архивной попытки потоковому декодеру без сборки снимка в памяти.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class archive_parts {
    /** @var resource|null Временный поток частей текущей попытки. */
    private $stream = null;
    private int $count = 0;

    /**
     * Проверяет строку и записывает её в ограниченный по размеру блок потока.
     *
     * @param int $attemptid Подтверждённый исходный ID родителя.
     * @param array $row Поля архивной части в точном представлении XML.
     * @return array{partno:int,payload:string} Нормализованные исходные байты.
     */
    public function append(int $attemptid, array $row): array {
        $partno = review_archive::number($row['partno'] ?? null, 1);
        $payload = self::decode($row['payload'] ?? null);
        if (review_archive::number($row['attemptid'] ?? null, 1) !== $attemptid || $partno !== ++$this->count
                || $payload === null || strlen($payload) === 0 || strlen($payload) > 1_048_576) {
            self::invalid();
        }
        $this->stream ??= tmpfile();
        $block = pack('N', strlen($payload)) . $payload;
        if ($this->stream === false || fwrite($this->stream, $block) !== strlen($block)) {
            self::invalid();
        }
        return compact('partno', 'payload');
    }

    /**
     * Проверяет весь накопленный поток и освобождает временный файл.
     *
     * @param string|null $descriptor Декодированный дескриптор текущей попытки.
     * @param callable(array):void|null $visit Получатель проверяемых записей, доверяющий им только после EOF.
     * @return array|null Опись проверенного снимка при его наличии.
     */
    public function finish(?string $descriptor, ?callable $visit = null): ?array {
        try {
            if ($descriptor === null) {
                if ($this->count !== 0) {
                    self::invalid();
                }
                return null;
            }
            if ($this->stream === null || !rewind($this->stream)) {
                self::invalid();
            }
            if ($visit === null) {
                return review_snapshot::validate($descriptor, $this->records());
            }
            $records = review_snapshot::records($descriptor, $this->records());
            foreach ($records as $record) {
                $visit($record);
            }
            return $records->getReturn();
        } catch (\UnexpectedValueException $failure) {
            self::invalid();
        } finally {
            if (is_resource($this->stream)) {
                fclose($this->stream);
            }
            $this->stream = null;
            $this->count = 0;
        }
    }

    /**
     * Декодирует точное представление XML, сохраняя NULL отдельно.
     *
     * @param mixed $value Архивное поле.
     * @return string|null Исходные байты.
     */
    public static function decode(mixed $value): ?string {
        if ($value === null) {
            return null;
        }
        if (is_string($value) && str_starts_with($value, 'b64:')) {
            $bytes = base64_decode(substr($value, 4), true);
            if ($bytes !== false && 'b64:' . base64_encode($bytes) === $value) {
                return $bytes;
            }
        }
        self::invalid();
    }

    /**
     * Читает исходные части в порядке записи.
     *
     * @return \Generator<array{partno:int,payload:string}> Поток байтов для декодера.
     */
    private function records(): \Generator {
        for ($partno = 1; $partno <= $this->count; $partno++) {
            $header = fread($this->stream, 4);
            if ($header === false || strlen($header) !== 4) {
                self::invalid();
            }
            $size = unpack('Nsize', $header)['size'];
            $payload = stream_get_contents($this->stream, $size);
            if ($payload === false || strlen($payload) !== $size) {
                self::invalid();
            }
            yield compact('partno', 'payload');
        }
    }

    /** Останавливает восстановление неполного или перенесённого потока. */
    private static function invalid(): never {
        throw new \moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
    }
}
