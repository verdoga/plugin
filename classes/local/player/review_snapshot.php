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

/**
 * Чтение принятых работ для отображения урока.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\player;

use JsonException;
use mod_smoothlingua\local\content\asset_file;
use mod_smoothlingua\local\content\work_tree;
use mod_smoothlingua\local\import\deadline;
use UnexpectedValueException;

/**
 * Записывает и проверяет переносимый поток проекции принятой работы.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class review_snapshot {
    private const int CHUNK = 1_048_576;
    private const int JSONFLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /** @var list<string> Проецируемые ноды без полей ответа или ключей. */
    public const array MATERIAL = [
        'task', 'step', 'variants', 'variant', 'heading', 'text', 'instruction', 'note', 'alt', 'script',
        'hint', 'example', 'wordList', 'table', 'media',
    ];

    /** @var array<string,list<string>> Порядок полей канонических записей. */
    private const array FIELDS = [
        'owner' => ['sourceid', 'nodetype', 'title'],
        'section' => ['stepid', 'title'],
        'route' => ['blocksourceid', 'branchsourceid'],
        'material' => ['kind', 'sourceid', 'nodetype'],
        'widget' => ['kind', 'sourceid', 'nodetype', 'checkable', 'initial'],
        'part' => ['depth', 'datatype', 'role', 'hint', 'text', 'filename'],
        'input' => ['inputindex', 'label'],
        'choice' => ['choiceindex', 'label'],
        'file' => ['token', 'filename', 'role', 'mimetype', 'sizebytes', 'contenthash', 'sourcefilename'],
    ];

    /** Записывает новую неизменяемую проекцию в транзакции приёма работы. */
    public static function store(int $attemptid, iterable $records): string {
        global $DB;
        $attempt = $DB->get_record('smoothlingua_attempt', ['id' => $attemptid], 'id,timesubmitted,reviewsnapshot', MUST_EXIST);
        if (!$DB->is_transaction_started() || $attempt->timesubmitted === null || $attempt->reviewsnapshot !== null
                || $DB->record_exists('smoothlingua_attemptpart', ['attemptid' => $attemptid])) {
            self::invalid();
        }

        $checked = self::grammar($records);
        $chunks = self::encode_parts($checked);
        $digest = hash_init('sha256');
        $bytes = $count = 0;
        foreach ($chunks as $chunk) {
            $DB->insert_record('smoothlingua_attemptpart', ['attemptid' => $attemptid, 'partno' => ++$count, 'payload' => $chunk]);
            $bytes += strlen($chunk);
            hash_update($digest, $chunk);
        }
        return self::json(['version' => 1, 'partcount' => $count, 'bytecount' => $bytes, 'sha256' => hash_final($digest)]);
    }

    /**
     * Декодирует записи заведомо одной попытки. Доказательство проверено после исчерпания потока.
     *
     * @param string $descriptor Дескриптор версии 1.
     * @param iterable<array{partno:int,payload:string}> $parts Части точной попытки в порядке partno.
     * @return \Generator<int, array, mixed, array{owner:array,files:array}> Записи и подтверждённые при EOF метаданные.
     */
    public static function records(string $descriptor, iterable $parts): \Generator {
        return yield from self::grammar(self::decode_parts(self::descriptor($descriptor), $parts));
    }

    /** Проверяет один упорядоченный поток DML или архива и возвращает его владельца и файлы. */
    public static function validate(string $descriptor, iterable $parts): array {
        $records = self::records($descriptor, $parts);
        foreach ($records as $unused) {
            // Чтение до конца подтверждает хеш, число частей и структуру.
        }
        return $records->getReturn();
    }

    /** Проверяет и читает сохранённые данные после индивидуального допуска к попытке. */
    public static function display(int $attemptid): iterable {
        global $DB;
        $descriptor = self::stored_descriptor($attemptid);
        $DB->mark_tables_for_primary('smoothlingua_attemptpart');
        self::validate($descriptor, self::parts($attemptid));
        yield from self::records($descriptor, self::parts($attemptid));
    }

    /** Проверяет канонический список файлов принятого источника. */
    public static function manifest(int $attemptid): array {
        global $DB;
        $DB->mark_tables_for_primary('smoothlingua_attemptpart');
        return self::validate(self::stored_descriptor($attemptid), self::parts($attemptid));
    }

    /** Проверяет наличие дескриптора сохранённой попытки на основном подключении. */
    private static function stored_descriptor(int $attemptid): string {
        global $DB;
        $DB->mark_tables_for_primary('smoothlingua_attempt');
        $descriptor = $DB->get_field('smoothlingua_attempt', 'reviewsnapshot', ['id' => $attemptid]);
        if (!is_string($descriptor)) {
            self::invalid();
        }
        return $descriptor;
    }

    /** Подаёт записи одному декодеру без материализации остальных частей. */
    private static function parts(int $attemptid): \Generator {
        global $DB;
        $parts = $DB->get_recordset('smoothlingua_attemptpart', ['attemptid' => $attemptid], 'partno', 'partno,payload');
        try {
            foreach ($parts as $part) {
                yield ['partno' => (int) $part->partno, 'payload' => $part->payload];
            }
        } finally {
            $parts->close();
        }
    }

    /** Разбирает только точное каноническое представление версии 1. */
    private static function descriptor(string $descriptor): array {
        if (strlen($descriptor) > 160) {
            self::invalid();
        }
        $data = self::object($descriptor);
        if (array_keys($data) !== ['version', 'partcount', 'bytecount', 'sha256'] || $data['version'] !== 1
                || !is_int($data['partcount']) || $data['partcount'] < 1 || !is_int($data['bytecount']) || $data['bytecount'] < 1
                || !is_string($data['sha256']) || !preg_match('/\A[0-9a-f]{64}\z/D', $data['sha256'])) {
            self::invalid();
        }
        return $data;
    }

    /** Разрезает строки JSON на максимально заполненные блоки целых кодовых точек. */
    private static function encode_parts(iterable $records): \Generator {
        $buffer = '';
        foreach ($records as $record) {
            $buffer .= self::json($record) . "\n";
            while (strlen($buffer) > self::CHUNK) {
                $limit = self::CHUNK;
                while ((ord($buffer[$limit]) & 0xc0) === 0x80) {
                    --$limit;
                }
                yield substr($buffer, 0, $limit);
                $buffer = substr($buffer, $limit);
            }
        }
        if ($buffer !== '') {
            yield $buffer;
        }
    }

    /** Декодирует строки по мере чтения, проверяя границы и неизменность байтов всего потока. */
    private static function decode_parts(array $descriptor, iterable $parts): \Generator {
        $digest = hash_init('sha256');
        $count = $bytes = 0;
        $previous = self::CHUNK;
        $line = '';
        $recordlimit = deadline::profile()['maxslicerecordbytes'];
        foreach ($parts as $part) {
            if (is_object($part)) {
                $part = (array) $part;
            }
            $chunk = $part['payload'] ?? null;
            if (($part['partno'] ?? null) !== ++$count || $count > $descriptor['partcount']
                    || !is_string($chunk) || $chunk === '' || !mb_check_encoding($chunk, 'UTF-8')) {
                self::invalid();
            }
            $size = strlen($chunk);
            $width = strlen(mb_substr($chunk, 0, 1, 'UTF-8'));
            $bytes += $size;
            if ($size > self::CHUNK || $previous + $width <= self::CHUNK || $bytes > $descriptor['bytecount']) {
                self::invalid();
            }
            $previous = $size;
            hash_update($digest, $chunk);
            foreach (explode("\n", $chunk) as $index => $piece) {
                if ($index !== 0) {
                    yield self::object($line);
                    $line = '';
                }
                $line .= $piece;
                if (strlen($line) > $recordlimit) {
                    self::invalid();
                }
            }
        }
        if ($line !== '' || $count !== $descriptor['partcount'] || $bytes !== $descriptor['bytecount']
                || !hash_equals($descriptor['sha256'], hash_final($digest))) {
            self::invalid();
        }
    }

    /** Проверяет типы, порядок, адреса и точные связи всех записей проекции. */
    private static function grammar(iterable $records): \Generator {
        $state = [
            'owner' => null, 'sections' => [], 'section' => false, 'routes' => [], 'items' => [], 'item' => null,
            'depth' => [], 'inputs' => 0, 'choices' => 0, 'references' => [], 'files' => [], 'tokens' => [],
            'priorfile' => '', 'size' => 0, 'maxfiletoken' => 0,
        ];
        $profile = deadline::profile();
        foreach ($records as $record) {
            $type = $record['record'] ?? null;
            $shape = $type === 'item' ? ($record['kind'] ?? '') : $type;
            if (!is_string($shape) || !isset(self::FIELDS[$shape])
                    || ($type === 'item') !== in_array($shape, ['material', 'widget'], true)
                    || array_keys($record) !== ['record', ...self::FIELDS[$shape]]) {
                self::invalid();
            }
            foreach ($record as $value) {
                if (is_string($value) && (strlen($value) > $profile['maxscalarbytes'] || !mb_check_encoding($value, 'UTF-8'))) {
                    self::invalid();
                }
            }
            if (strlen(self::json($record)) > $profile['maxslicerecordbytes']
                    || ($state['owner'] === null) !== ($type === 'owner')
                    || ($type !== 'file' && $state['files'] !== [])) {
                self::invalid();
            }
            self::consume($state, $type, $record, $profile);
            yield $record;
        }
        self::finish_item($state);
        if (!$state['section'] || $state['maxfiletoken'] !== count($state['files'])
                || array_diff_key($state['references'], $state['files']) !== []) {
            self::invalid();
        }
        return ['owner' => $state['owner'], 'files' => $state['files']];
    }

    /** Применяет очередную запись к состоянию открытого раздела и виджета. */
    private static function consume(array &$state, string $type, array $record, array $profile): void {
        if (in_array($type, ['section', 'item', 'file'], true)) {
            self::finish_item($state);
        }
        if ($type !== 'owner' && $type !== 'section' && !$state['section']) {
            self::invalid();
        }
        switch ($type) {
            case 'owner':
                self::identity($record['sourceid']);
                self::nullable_text($record['title']);
                if (!in_array($record['nodetype'], ['task', ...work_tree::WIDGETS], true)) {
                    self::invalid();
                }
                unset($record['record']);
                $state['owner'] = $record;
                break;
            case 'section':
                self::section($state, $record);
                break;
            case 'route':
                self::route($state, $record);
                break;
            case 'item':
                self::item($state, $record);
                break;
            case 'part':
                self::material_part($state, $record, $profile);
                break;
            case 'input':
            case 'choice':
                self::coordinate($state, $type, $record);
                break;
            case 'file':
                self::file($state, $record, $profile);
                break;
        }
    }

    /** Открывает следующий авторский шаг или единственный безшаговый раздел. */
    private static function section(array &$state, array $record): void {
        $step = $record['stepid'];
        self::nullable_text($record['title']);
        if ($step !== null) {
            self::identity($step);
        }
        if (($step === null && $state['section']) || isset($state['sections'][':']) || isset($state['sections'][hash('sha256', $step ?? '')])) {
            self::invalid();
        }
        $state['section'] = true;
        $state['sections'][$step === null ? ':' : hash('sha256', $step)] = true;
        $state['routes'] = [];
        $state['items'] = [];
    }

    /** Проверяет уникальную пару ветвления до наших элементов. */
    private static function route(array &$state, array $record): void {
        $block = $record['blocksourceid'];
        $branch = $record['branchsourceid'];
        self::identity($block);
        self::identity($branch);
        if ($state['items'] !== [] || $block === $branch || isset($state['routes'][hash('sha256', $block)])) {
            self::invalid();
        }
        $state['routes'][hash('sha256', $block)] = true;
    }

    /** Открывает авторский материал или виджет с проверяемой геометрией ввода. */
    private static function item(array &$state, array $record): void {
        $id = $record['sourceid'];
        self::identity($id);
        $widget = $record['kind'] === 'widget';
        if (isset($state['items'][hash('sha256', $id)])
                || !in_array($record['nodetype'], $widget ? work_tree::WIDGETS : self::MATERIAL, true)) {
            self::invalid();
        }
        if ($widget) {
            $initial = $record['initial'];
            self::nullable_text($initial);
            if (!is_bool($record['checkable'])
                    || ($initial !== null && ($record['nodetype'] !== 'multifill' || $record['checkable']))) {
                self::invalid();
            }
        }
        $state['items'][hash('sha256', $id)] = true;
        $state['item'] = $record;
        $state['inputs'] = $state['choices'] = 0;
        $state['depth'] = [];
    }

    /** Проверяет дерево материала и связывает каждый локальный файл с одной допустимой ролью. */
    private static function material_part(array &$state, array $record, array $profile): void {
        ['depth' => $depth, 'datatype' => $type, 'role' => $role, 'hint' => $hint, 'text' => $text, 'filename' => $name] = $record;
        self::nullable_text($hint);
        if ($state['item'] === null || $state['inputs'] > 0 || $state['choices'] > 0
                || !is_int($depth) || $depth < 0 || $depth >= $profile['maxdepth'] || $depth > count($state['depth'])
                || ($depth > 0 && $state['depth'][$depth - 1]['type'] !== 'collection')) {
            self::invalid();
        }
        $roles = match ($type) {
            'text' => [null, 'title', 'body', 'instruction', 'before', 'after', 'item', 'option', 'position', 'hint', 'script', 'subtitles'],
            'collection' => [null, 'title', 'body', 'items', 'options', 'positions', 'before', 'after', 'hint', 'script', 'subtitles'],
            'media' => ['title', 'body', 'before', 'after', 'hint', 'script', 'subtitles'],
            default => [],
        };
        $parentrole = $state['depth'][$depth - 1]['role'] ?? null;
        $members = ['items' => 'item', 'options' => 'option', 'positions' => 'position'];
        $member = $members[$parentrole] ?? null;
        if (!in_array($role, $roles, true) || ($depth === 0 && $role === null)
                || ($member !== null && $role !== $member)
                || ($member === null && in_array($role, $members, true))
                || ($depth > 0 && in_array($role, ['instruction', 'options', 'positions'], true))
                || ($type === 'text' ? ($text !== null && !is_string($text)) : $text !== null)
                || ($type === 'media' ? !is_string($name) : $name !== null)) {
            self::invalid();
        }
        if ($name !== null) {
            if (!asset_file::valid_attempt_filename($name) || ($state['references'][$name] ?? $role) !== $role) {
                self::invalid();
            }
            $state['references'][$name] = $role;
        }
        $state['depth'] = [...array_slice($state['depth'], 0, $depth), compact('type', 'role')];
    }

    /** Проверяет канонический положительный адрес ввода или выбора. */
    private static function coordinate(array &$state, string $type, array $record): void {
        self::nullable_text($record['label']);
        $field = $type === 'input' ? 'inputs' : 'choices';
        if (($state['item']['kind'] ?? null) !== 'widget' || ($type === 'input' && $state['choices'] > 0)
                || $record[$type . 'index'] !== ++$state[$field]) {
            self::invalid();
        }
    }

    /** Закрывает неразрывную форму виджета. */
    private static function finish_item(array &$state): void {
        $item = $state['item'];
        if (($item['kind'] ?? null) === 'widget') {
            $inputs = $state['inputs'];
            $choices = $state['choices'];
            $valid = match ($item['nodetype']) {
                'question' => $inputs === 1 && $choices === 0,
                'multifill' => ($item['checkable'] ? $inputs > 0 : $inputs === 1) && $choices === 0,
                'singleChoice', 'multipleChoice' => $inputs === 1 && $choices >= 2,
                'matching' => $inputs >= 1 && $choices >= 2,
                'ordering' => $inputs >= 2 && $choices >= 2,
            };
            if (!$valid) {
                self::invalid();
            }
        }
        $state['item'] = null;
    }

    /** Проверяет точный файловый манифест и ограничения исходного импорта. */
    private static function file(array &$state, array $record, array $profile): void {
        $name = $record['filename'];
        $token = $record['token'];
        $size = $record['sizebytes'];
        if (!is_string($name) || !is_int($token) || $token < 1 || !asset_file::valid_attempt_filename($name, $token)
                || strcmp($name, $state['priorfile']) <= 0 || isset($state['tokens'][$token])
                || ($state['references'][$name] ?? null) !== $record['role'] || !is_string($record['role'])
                || !is_string($record['mimetype']) || !asset_file::valid_attempt_mimetype($name, $record['role'], $record['mimetype'])
                || !is_int($size) || $size < 0 || $size > $profile['maxassetbytes']
                || !is_string($record['contenthash']) || !preg_match('/\A[0-9a-f]{40}\z/D', $record['contenthash'])
                || !is_string($record['sourcefilename']) || !asset_file::valid_source_filename($record['sourcefilename'])
                || count($state['files']) >= $profile['maxassets'] || ($state['size'] += $size) > $profile['maxtotalassetbytes']) {
            self::invalid();
        }
        $state['priorfile'] = $name;
        $state['tokens'][$token] = true;
        $state['maxfiletoken'] = max($state['maxfiletoken'], $token);
        unset($record['record']);
        $state['files'][$name] = $record;
    }

    /** Сверяет непустой необработанный авторский ID. */
    private static function identity(mixed $id): void {
        if (!is_string($id) || $id === '') {
            self::invalid();
        }
    }

    /** Допускает текстовые значения или отсутствие поля. */
    private static function nullable_text(mixed $value): void {
        if ($value !== null && !is_string($value)) {
            self::invalid();
        }
    }

    /** Декодирует ровно один объект JSON с его каноническими байтами и порядком полей. */
    private static function object(string $bytes): array {
        try {
            $record = json_decode($bytes, true, 3, JSON_THROW_ON_ERROR);
            if (!is_array($record) || array_is_list($record) || self::json($record) !== $bytes) {
                self::invalid();
            }
            return $record;
        } catch (JsonException) {
            self::invalid();
        }
    }

    /** Кодирует одну запись без преобразования переносимого авторского текста. */
    private static function json(array $record): string {
        return json_encode($record, self::JSONFLAGS);
    }

    /** Останавливает чтение источника при нарушении формата. */
    private static function invalid(): never {
        throw new UnexpectedValueException('Invalid SmoothLingua review snapshot.');
    }
}
