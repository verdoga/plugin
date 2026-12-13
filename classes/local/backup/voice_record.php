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

use mod_smoothlingua\local\speaking\voice;
use moodle_exception;

/**
 * Проверяет метаданные и байты голосовой строки на границе архива.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class voice_record {
    /** @var list<string> Колонки для потоковой выборки без BLOB. */
    public const array METADATA = ['messageid', 'mimetype', 'codec', 'sizebytes', 'durationms', 'contenthash'];

    /** Возвращает размер одного архивного поля до Base64-декодирования. */
    public static function encoded_limit(): int {
        return 4 + 4 * intdiv(voice::storage_max_bytes() + 2, 3);
    }

    /**
     * Проверяет транспортный размер, длительность, профиль и хеш.
     *
     * @param array $row Строка метаданных из XML или DML.
     * @param string $error Языковой ключ ошибки для вызывающей стороны.
     * @return array{messageid:int,mimetype:string,codec:string,sizebytes:int,durationms:?int,contenthash:string}
     */
    public static function metadata(array $row, string $error): array {
        $messageid = self::number($row['messageid'] ?? null);
        $size = self::number($row['sizebytes'] ?? null);
        $rawduration = $row['durationms'] ?? null;
        $duration = $rawduration === null ? null : self::number($rawduration);
        $mime = $row['mimetype'] ?? null;
        $codec = $row['codec'] ?? null;
        $hash = $row['contenthash'] ?? null;
        if ($messageid === null || $messageid < 1 || $size === null || $size < 1 || $size > voice::storage_max_bytes()
                || ($rawduration !== null && $duration === null)
                || !(($mime === 'audio/webm' && $codec === 'opus') || ($mime === 'audio/mp4' && $codec === 'aac-lc'))
                || !is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
            throw new moodle_exception($error, 'mod_smoothlingua');
        }
        return [
            'messageid' => $messageid, 'mimetype' => $mime, 'codec' => $codec, 'sizebytes' => $size,
            'durationms' => $duration, 'contenthash' => $hash,
        ];
    }

    /**
     * Декодирует одну строку с ограничением до выделения памяти под двоичные данные.
     *
     * @param mixed $encoded Поле XML.
     * @param array $metadata Подтверждённые метаданные.
     * @return string Проверенные исходные байты.
     */
    public static function decode(mixed $encoded, array $metadata): string {
        $length = 4 * intdiv($metadata['sizebytes'] + 2, 3);
        if (!is_string($encoded) || strlen($encoded) !== 4 + $length || !str_starts_with($encoded, 'b64:')) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $padding = (3 - $metadata['sizebytes'] % 3) % 3;
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';
        if (strspn($encoded, $alphabet, 4) !== $length - $padding
                || ($padding !== 0 && substr($encoded, -$padding) !== str_repeat('=', $padding))) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $payload = base64_decode(substr($encoded, 4), true);
        if ($payload === false || 'b64:' . base64_encode($payload) !== $encoded) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        self::require_bytes($payload, $metadata, 'restoreinvalidarchive');
        return $payload;
    }

    /**
     * Сверяет точные байты со здравыми метаданными без анализа контейнера.
     *
     * @param mixed $bytes Двоичное поле.
     * @param array $metadata Подтверждённые метаданные.
     * @param string $error Языковой ключ ошибки для вызывающей стороны.
     */
    public static function require_bytes(mixed $bytes, array $metadata, string $error): void {
        if (!is_string($bytes) || strlen($bytes) !== $metadata['sizebytes']
                || !hash_equals($metadata['contenthash'], hash('sha256', $bytes))) {
            throw new moodle_exception($error, 'mod_smoothlingua');
        }
    }

    /** Преобразует каноническое целое в пределах PHP. */
    private static function number(mixed $value): ?int {
        if (is_string($value) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) === 1) {
            $value = filter_var($value, FILTER_VALIDATE_INT);
        }
        return is_int($value) && $value >= 0 ? $value : null;
    }
}
