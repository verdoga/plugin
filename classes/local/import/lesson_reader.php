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

/**
 * Сверяет урок с планом, выдаёт события дерева и декодирует вложения.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @phpstan-type Cursor array{inputoffset:int,outputoffset:int,cursorstate:?string,snapshotpieceid:?int,done:bool}
 * @phpstan-type Position array{pagesortindex:int,nodesortindex:int,datasortindex:?int}
 * @phpstan-type Span array{start:int,end:int}
 * @phpstan-type Frame array{kind:string,token:int,sortindex:int,stage:string,next:?int,children:?int,count:int}
 */
final class lesson_reader {
    /** @var int Версия контрольной точки обхода. */
    private const int SNAPSHOT_VERSION = 1;
    /** @var int Размер блока чтения Base64. */
    private const int BLOCK_BYTES = 65536;
    /** @var string Алфавит Base64 без символа padding. */
    private const string BASE64 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';
    /** @var string Символы, требующие экранирования в компактном JSON. */
    private const string JSON_ESCAPABLE = "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
        . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F";

    /**
     * Подключает валидатор и профиль текущего импорта.
     *
     * @param schema_validator $validator Проверка запечатанного индекса по схеме.
     * @param array $profile Неизменные пределы задания.
     */
    public function __construct(private readonly schema_validator $validator, private readonly array $profile) {
    }

    /**
     * Проверяет схему и точное соответствие записи плана.
     *
     * @param string $jsonpath Путь неизменяемого урока.
     * @param array $manifestlesson Запись подтверждённого плана урока.
     * @param Cursor $cursor Подтверждённая точка схемной проверки.
     * @param int $pieceid ID текущей порции.
     * @param int $deadline Абсолютная граница hrtime.
     * @return array Подтверждаемая точка, на done также formatversion.
     */
    public function validate(string $jsonpath, array $manifestlesson, array $cursor, int $pieceid, int $deadline): array {
        $operation = 'lessonvalidate';
        $name = $this->entry_name($manifestlesson['entryname'] ?? basename($jsonpath));
        $minimum = $this->admission($operation, $name);
        if (!$this->has_time($deadline, $minimum)) {
            return [...$cursor, 'done' => false, 'status' => 'deferred'];
        }
        $this->source_resource($jsonpath, $operation, $name);
        $document = new json_document($jsonpath, $this->profile);
        try {
            $result = $this->validator->validate($document, 'lesson', $cursor, $pieceid, $deadline);
        } catch (\moodle_exception $exception) {
            if ($exception->module === 'mod_smoothlingua' && is_object($exception->a)) {
                $exception->a->entryname = $name;
            }
            throw $exception;
        }
        if ($result['status'] !== 'done') {
            return $result;
        }
        $format = $this->match_metadata($document, $manifestlesson, $name);
        $this->check_deadline($deadline, $operation, $name);
        return [...$result, 'formatversion' => $format];
    }

    /**
     * Возвращает очередную порцию префиксного обхода проверенного урока.
     *
     *
     * @param string $jsonpath Путь неизменяемого урока.
     * @param Cursor $cursor Подтверждённая точка обхода.
     * @param int $pieceid ID текущей порции.
     * @param int $deadline Абсолютная граница hrtime.
     * @return array Подтверждаемая точка с records, asset и position.
     */
    public function read_records(string $jsonpath, array $cursor, int $pieceid, int $deadline): array {
        $operation = 'lessonemit';
        $name = $this->entry_name(basename($jsonpath));
        $minimum = $this->admission($operation, $name);
        $empty = ['records' => [], 'asset' => null, 'position' => null];
        if (!$this->has_time($deadline, $minimum)) {
            return [...$cursor, 'done' => false, 'status' => 'deferred', ...$empty];
        }
        $resource = $this->source_resource($jsonpath, $operation, $name);
        $document = new json_document($jsonpath, $this->profile);
        $identity = $this->document_identity($resource, $operation, $name);
        if (!$cursor['done'] && ($pieceid < 1 || ($cursor['snapshotpieceid'] !== null && $pieceid <= $cursor['snapshotpieceid']))) {
            $this->fail('importworkspacemissing', $operation, 'checkpoint', $name);
        }
        $inputbytes = $this->profile['maxsliceinputbytes'];
        $frames = $this->restore_frames($document, $resource, $identity, $cursor, $inputbytes, $name);
        $this->check_deadline($deadline, $operation, $name);
        if ($cursor['done']) {
            return [...$cursor, 'status' => 'done', ...$empty];
        }
        $slice = $this->read_slice($document, $frames, $inputbytes, $minimum, $deadline, $name);
        if ($slice['records'] === [] && $frames !== []) {
            return [...$cursor, 'status' => 'deferred', ...$empty];
        }
        $done = $frames === [] && $slice['asset'] === null;
        $point = [
            'inputoffset' => $this->next_offset($document, $frames, $resource['size']),
            'outputoffset' => $cursor['outputoffset'] + count($slice['records']),
            'cursorstate' => 'records', 'snapshotpieceid' => $pieceid, 'done' => $done,
        ];
        $this->save_frames($resource, $identity, $point, $frames, $slice['asset'], $deadline, $name);
        $this->check_deadline($deadline, $operation, $name);
        return [...$point, 'status' => $done ? 'done' : 'advanced', ...$slice];
    }

    /**
     * Записывает полные квартеты Base64 и запечатывает файл при достижении конца строки.
     *
     *
     * @param string $jsonpath Путь неизменяемого урока.
     * @param int $assetid Идентификатор принадлежащего заданию вложения.
     * @param int $start Смещение открывающей кавычки.
     * @param int $end Правая исключающая граница лексемы.
     * @param Cursor $cursor Подтверждённые смещения, по возможности со ссылкой на файловую точку обхода.
     * @param int $deadline Абсолютная граница hrtime.
     * @return array Подтверждаемая точка, на done также decodedpath и decodedbytes.
     */
    public function decode_asset(string $jsonpath, int $assetid, int $start, int $end, array $cursor, int $deadline): array {
        $operation = 'decodeasset';
        $name = $this->entry_name(basename($jsonpath));
        $minimum = $this->admission($operation, $name);
        if (!$this->has_time($deadline, $minimum)) {
            return [...$cursor, 'done' => false, 'status' => 'deferred'];
        }
        $resource = $this->source_resource($jsonpath, $operation, $name);
        $this->check_asset_cursor($resource, $assetid, $start, $end, $cursor, $name);
        $input = $this->open_file($jsonpath, 'rb', $operation, $name);
        try {
            $this->check_asset_bounds($input, $start, $end, $name);
            return $this->decode_file($input, $resource, $assetid, $end, $cursor, $minimum, $deadline, $name);
        } finally {
            fclose($input);
        }
    }

    /**
     * Сверяет только задействованные поля, сохраняя различие пустой строки и null.
     *
     * @param json_document $document Читатель документа после проверки схемы.
     * @param array $manifestlesson Запись плана.
     * @param string $name Проверенное имя записи ZIP.
     * @return string Версия формата из документа.
     */
    private function match_metadata(json_document $document, array $manifestlesson, string $name): string {
        $root = $this->fields($document, $document->root(), ['document', 'formatVersion']);
        $mapping = [
            'id' => 'sourceid', 'version' => 'version', 'title' => 'title', 'subtitle' => 'subtitle',
            'lineCount' => 'linecount', 'createdAt' => 'sourcecreatedat',
        ];
        $fields = $this->fields($document, $root['document'], array_keys($mapping));
        foreach ($mapping as $field => $planfield) {
            $index = $fields[$field] ?? null;
            $pointer = '/document/' . $field;
            $value = match ($field) {
                'version', 'lineCount' => $this->metadata_integer($document->number_lexeme($index), $name, $pointer),
                default => $this->nullable_string($document, $index),
            };
            if (!array_key_exists($planfield, $manifestlesson) || $manifestlesson[$planfield] !== $value) {
                $this->fail('metadatamismatch', 'lessonvalidate', 'metadata', $name, pointer: $pointer);
            }
        }
        return $document->string($root['formatVersion']);
    }

    /**
     * Приводит проверенное целое JSON Schema к точному int без float и больших степеней.
     *
     * @param string $lexeme Исходная числовая лексема.
     * @param string $name Проверенное имя записи ZIP.
     * @param string $pointer Указатель поля документа.
     * @return int Поддерживаемое целое значение.
     */
    private function metadata_integer(string $lexeme, string $name, string $pointer): int {
        preg_match('/\A(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?\z/', $lexeme, $parts);
        $fraction = $parts[3] ?? '';
        $digits = ltrim($parts[2] . $fraction, '0');
        if ($digits === '') {
            return 0;
        }
        $bound = $parts[1] === '-' ? substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;
        $rawexponent = $parts[4] ?? '0';
        $exponent = ltrim($rawexponent, '+-0');
        $coefficient = rtrim($digits, '0');
        $exponentbound = (string) (strlen($lexeme) + strlen($bound));
        if ($this->compare_digits($exponent, $exponentbound) <= 0) {
            $signed = $rawexponent[0] === '-' ? -(int) $exponent : (int) $exponent;
            $scale = $signed - strlen($fraction) + strlen($digits) - strlen($coefficient);
            if ($scale >= 0 && $scale <= strlen($bound) - strlen($coefficient)) {
                $value = $coefficient . str_repeat('0', $scale);
                if ($this->compare_digits($value, $bound) <= 0) {
                    return (int) ($parts[1] . $value);
                }
            }
        }
        $this->fail('importprofilelimit', 'lessonvalidate', 'integerrange', $name, PHP_INT_MAX, $pointer);
    }

    /**
     * Сравнивает значимые десятичные цифры без числового приведения.
     *
     * @param string $left Первое неотрицательное число.
     * @param string $right Второе неотрицательное число.
     * @return int Знак результата сравнения.
     */
    private function compare_digits(string $left, string $right): int {
        return (strlen($left) <=> strlen($right)) ?: strcmp($left, $right);
    }

    /**
     * Находит нужные свойства вне зависимости от исходного порядка ключей.
     *
     * @param json_document $document Читатель токенов.
     * @param int $index Токен объекта.
     * @param list<string> $names Нужные ключи.
     * @param ?int $remaining Остаток байтов исходного JSON при нормализации.
     * @return array<string,int> Индексы найденных свойств.
     */
    private function fields(json_document $document, int $index, array $names, ?int &$remaining = null): array {
        $fields = [];
        $child = $document->entry($index)['firstchild'];
        while ($child !== null && count($fields) < count($names)) {
            $entry = $document->entry($child);
            if ($remaining !== null) {
                $this->spend_input($remaining, $entry['keyend'] - $entry['keystart']);
            }
            $key = $document->key($child);
            if (in_array($key, $names, true)) {
                $fields[$key] = $child;
            }
            $child = $entry['nextsibling'];
        }
        return $fields;
    }

    /**
     * Преобразует необязательный строковый токен, сохраняя null.
     *
     * @param json_document $document Читатель токенов.
     * @param ?int $index Токен свойства при наличии.
     * @return ?string Значение.
     */
    private function nullable_string(json_document $document, ?int $index): ?string {
        return $index === null || $document->entry($index)['type'] === 'null' ? null : $document->string($index);
    }

    /**
     * Заполняет порцию целыми событиями, оставляя непринятое событие на следующей точке.
     *
     * @param json_document $document Читатель токенов.
     * @param list<Frame> $frames Стек обхода, изменяется для выданных событий.
     * @param int $inputbytes Остаток байтов исходного JSON после открытия стека.
     * @param int $minimum Измеренный допуск одной единицы.
     * @param int $deadline Рабочий дедлайн.
     * @param string $name Безопасное имя урока в диагностике.
     * @return array{records:list<array>,asset:?Span,position:?Position} Порция и координаты.
     */
    private function read_slice(
        json_document $document,
        array &$frames,
        int $inputbytes,
        int $minimum,
        int $deadline,
        string $name,
    ): array {
        $operation = 'lessonemit';
        $recordlimit = $this->profile['maxslicerecordbytes'];
        $inputlimit = $this->profile['maxsliceinputbytes'];
        $recordbytes = $recordlimit;
        $records = [];
        $asset = null;
        while ($frames !== [] && count($records) < $this->profile['maxslicerecords'] && $this->has_time($deadline, $minimum)) {
            $last = array_key_last($frames);
            try {
                [$record, $strings, $next, $span] = $this->event($document, $frames, $inputbytes, $name);
                $this->spend_input($inputbytes, $this->event_input_size($document, $strings));
            } catch (\LengthException) {
                if ($records === []) {
                    $this->fail('importprofilelimit', $operation, 'maxsliceinputbytes', $name, $inputlimit);
                }
                break;
            }
            [$record, $recordsize] = $this->event_strings($document, $record, $strings, $name, $recordlimit);
            $this->check_deadline($deadline, $operation, $name);
            if ($recordsize > $recordbytes) {
                break;
            }
            $records[] = $record;
            $recordbytes -= $recordsize;
            $frames[$last] = $next;
            $this->settle($document, $frames);
            $this->check_deadline($deadline, $operation, $name);
            if ($span !== null) {
                $asset = $span;
                $position = array_intersect_key($record, array_flip(['pagesortindex', 'nodesortindex', 'datasortindex']));
                return ['records' => $records, 'asset' => $asset, 'position' => $position];
            }
        }
        return ['records' => $records, 'asset' => $asset, 'position' => $this->position($frames)];
    }

    /**
     * Разрешает событие по фрейму и подготавливает его продолжение.
     *
     * @param json_document $document Читатель токенов.
     * @param list<Frame> $frames Стек прямого обхода.
     * @param int $remaining Остаток байтов исходного JSON.
     * @param string $name Безопасное имя урока.
     * @return array{array,array<string,?int>,Frame,?Span} Событие, строковые поля, продолжение и диапазон файла.
     */
    private function event(json_document $document, array $frames, int &$remaining, string $name): array {
        $last = array_key_last($frames);
        $frame = $frames[$last];
        $position = $this->position($frames);
        return match ($frame['stage']) {
            'answers' => $this->answer_event($document, $frame, $position),
            'asset' => $this->asset_event($document, $frame, $position, $remaining),
            'emit' => match ($frame['kind']) {
                'page' => $this->page_event($document, $frame, $remaining),
                'node' => $this->node_event($document, $frame, $frames[1]['sortindex'], $position, $remaining),
                'data' => $this->data_event($document, $frame, $position, $remaining),
                default => $this->fail('importworkspacemissing', 'lessonemit', 'checkpoint', $name),
            },
            default => $this->fail('importworkspacemissing', 'lessonemit', 'checkpoint', $name),
        };
    }

    /**
     * Формирует страницу перед её нодами.
     *
     * @param json_document $document Читатель токенов.
     * @param Frame $frame Фрейм страницы.
     * @param int $remaining Остаток байтов исходного JSON.
     * @return array Подготовленное событие и продолжение.
     */
    private function page_event(json_document $document, array $frame, int &$remaining): array {
        $fields = $this->fields($document, $frame['token'], ['id', 'title', 'nodes'], $remaining);
        $frame['stage'] = 'nodes';
        $frame['next'] = $document->entry($fields['nodes'])['firstchild'];
        return [
            ['kind' => 'page', 'sortindex' => $frame['sortindex']],
            ['sourceid' => $fields['id'], 'title' => $fields['title']],
            $frame,
            null,
        ];
    }

    /**
     * Формирует ноду и открывает список её данных.
     *
     * @param json_document $document Читатель токенов.
     * @param Frame $frame Фрейм новой ноды.
     * @param int $page Номер страницы.
     * @param ?Position $parent Координаты открытого родителя при наличии.
     * @param int $remaining Остаток байтов исходного JSON.
     * @return array Подготовленное событие и продолжение.
     */
    private function node_event(json_document $document, array $frame, int $page, ?array $parent, int &$remaining): array {
        $fields = $this->fields($document, $frame['token'], ['id', 'type', 'flags', 'data', 'nodes'], $remaining);
        $record = [
            'kind' => 'node', 'pagesortindex' => $page, 'parentsortindex' => $parent['nodesortindex'] ?? null,
            'sortindex' => $frame['sortindex'],
        ];
        $flags = $this->fields($document, $fields['flags'], ['speaking', 'stepped', 'checkable'], $remaining);
        foreach (['speaking', 'stepped', 'checkable'] as $name) {
            $record[$name] = isset($flags[$name]) ? $document->entry($flags[$name])['boolvalue'] : null;
        }
        $frame['stage'] = 'data';
        $frame['next'] = $document->entry($fields['data'])['firstchild'];
        $frame['children'] = $document->entry($fields['nodes'])['firstchild'];
        return [$record, ['sourceid' => $fields['id'], 'nodetype' => $fields['type']], $frame, null];
    }

    /**
     * Формирует данные перед их ответами и вложенной коллекцией или файлом.
     *
     * @param json_document $document Читатель токенов.
     * @param Frame $frame Фрейм новых данных.
     * @param Position $parent Координаты содержащей ноды и открытой коллекции при наличии.
     * @param int $remaining Остаток байтов исходного JSON.
     * @return array Подготовленное событие и продолжение.
     */
    private function data_event(json_document $document, array $frame, array $parent, int &$remaining): array {
        $fields = $this->fields($document, $frame['token'], ['type', 'role', 'value', 'answers', 'hint'], $remaining);
        $type = $document->entry($fields['type']);
        $this->spend_input($remaining, $type['end'] - $type['start']);
        $datatype = $document->string($fields['type']);
        $record = [
            'kind' => 'data', 'pagesortindex' => $parent['pagesortindex'], 'nodesortindex' => $parent['nodesortindex'],
            'parentsortindex' => $parent['datasortindex'], 'sortindex' => $frame['sortindex'], 'datatype' => $datatype,
        ];
        $frame['stage'] = 'answers';
        $frame['next'] = $document->entry($fields['answers'])['firstchild'];
        $frame['children'] = $datatype === 'text' ? null : $fields['value'];
        return [
            $record,
            [
                'datarole' => $fields['role'] ?? null,
                'textvalue' => $datatype === 'text' ? $fields['value'] : null,
                'hint' => $fields['hint'],
            ],
            $frame,
            null,
        ];
    }

    /**
     * Формирует следующее значение ответа, включая повторы и пустые строки.
     *
     * @param json_document $document Читатель токенов.
     * @param Frame $frame Фрейм данных с массивом ответов.
     * @param Position $position Координаты данных.
     * @return array Подготовленное событие и продолжение.
     */
    private function answer_event(json_document $document, array $frame, array $position): array {
        $token = $frame['next'];
        $record = ['kind' => 'answer', ...$position, 'sortindex' => $frame['count']];
        $frame['count']++;
        $frame['next'] = $document->entry($token)['nextsibling'];
        return [$record, ['answertext' => $token], $frame, null];
    }

    /**
     * Формирует метаданные файла и передаёт границы Base64 без считывания строки.
     *
     * @param json_document $document Читатель токенов.
     * @param Frame $frame Открытые медиа-данные.
     * @param Position $position Координаты медиа-данных.
     * @param int $remaining Остаток байтов исходного JSON.
     * @return array Подготовленное событие и продолжение.
     */
    private function asset_event(json_document $document, array $frame, array $position, int &$remaining): array {
        $fields = $this->fields($document, $frame['next'], ['fileName', 'mimeType', 'content'], $remaining);
        $token = $document->entry($fields['content']);
        $frame['stage'] = 'end';
        $frame['next'] = null;
        return [
            ['kind' => 'asset', ...$position],
            ['sourcefilename' => $fields['fileName'], 'mimetype' => $fields['mimeType']],
            $frame,
            ['start' => $token['start'], 'end' => $token['end']],
        ];
    }

    /**
     * Считает объём исходных строк события до считывания их содержимого.
     *
     * @param json_document $document Читатель токенов.
     * @param array<string,?int> $strings Строковые токены события.
     * @return int Суммарная длина лексем.
     */
    private function event_input_size(json_document $document, array $strings): int {
        $size = 0;
        foreach ($strings as $token) {
            if ($token !== null) {
                $entry = $document->entry($token);
                $size += $entry['end'] - $entry['start'];
            }
        }
        return $size;
    }

    /**
     * Резервирует исходные байты лексемы до её чтения.
     *
     * @param int $remaining Остаток байтов исходного JSON.
     * @param int $bytes Длина очередной лексемы.
     * @throws \LengthException если порция останавливается перед очередным событием.
     */
    private function spend_input(int &$remaining, int $bytes): void {
        if ($bytes > $remaining) {
            throw new \LengthException('Lesson event input bytes');
        }
        $remaining -= $bytes;
    }

    /**
     * Читает строки и измеряет полный компактный UTF-8 JSON события с переводом строки.
     *
     * @param json_document $document Читатель токенов.
     * @param array $record Неизменные поля события.
     * @param array<string,?int> $strings Строковые токены события.
     * @param string $name Безопасное имя урока.
     * @param int $limit Максимальный размер полного события.
     * @return array{array,int} Событие и его размер, без создания второй полной копии JSON.
     */
    private function event_strings(json_document $document, array $record, array $strings, string $name, int $limit): array {
        $size = count($record) + count($strings) + 2;
        foreach ($record as $key => $value) {
            $size += $this->json_field_size($key, $value);
        }
        foreach ($strings as $key => $token) {
            $value = $this->nullable_string($document, $token);
            $size += $this->json_field_size($key, $value);
            if ($size > $limit) {
                $this->fail('importprofilelimit', 'lessonemit', 'maxslicerecordbytes', $name, $limit);
            }
            $record[$key] = $value;
        }
        if ($record['kind'] === 'node' && $record['sourceid'] === '') {
            $this->fail('duplicateid', 'lessonemit', 'emptynodeid', $name);
        }
        if ($record['kind'] === 'asset' && $this->invalid_filename($record['sourcefilename'])) {
            $this->fail('assetnameinvalid', 'lessonemit', 'basename', $name);
        }
        return [$record, $size];
    }

    /**
     * Проверяет, что исходное имя подходит для сохранения как basename.
     *
     * @param string $filename Имя из EmbeddedFile.
     * @return bool Имя недопустимо.
     */
    private function invalid_filename(string $filename): bool {
        return $filename === '' || $filename === '.' || $filename === '..' || strpbrk($filename, '/\\') !== false
            || preg_match('/\p{Cc}/u', $filename) === 1;
    }

    /**
     * Измеряет одно поле компактного JSON с неэкранированными Unicode и слешами.
     *
     * @param string $key Фиксированный ASCII-ключ.
     * @param string|int|bool|null $value Декодированное значение поля.
     * @return int Число байтов поля без запятой.
     */
    private function json_field_size(string $key, string|int|bool|null $value): int {
        $size = strlen($key) + 3;
        if (!is_string($value)) {
            return $size + match ($value) {
                null, true => 4,
                false => 5,
                default => strlen((string) $value),
            };
        }
        $length = strlen($value);
        $size += $length + 2;
        for ($offset = 0; $offset < $length;) {
            $offset += strcspn($value, self::JSON_ESCAPABLE, $offset);
            if ($offset === $length) {
                break;
            }
            $size += match ($value[$offset++]) {
                '"', "\\", "\x08", "\t", "\n", "\x0C", "\r" => 1,
                default => 5,
            };
        }
        return $size;
    }

    /**
     * Схлопывает завершённые фреймы, останавливаясь непосредственно перед очередным событием.
     *
     * @param json_document $document Читатель токенов.
     * @param list<Frame> $frames Открытые фреймы и следующий ребёнок.
     */
    private function settle(json_document $document, array &$frames): void {
        while ($frames !== []) {
            $last = array_key_last($frames);
            $frame = $frames[$last];
            if ($frame['stage'] === 'emit' || ($frame['next'] !== null && in_array($frame['stage'], ['answers', 'asset'], true))) {
                return;
            }
            if ($frame['next'] !== null) {
                $this->open_child($document, $frames, $last, $frame);
                return;
            }
            if ($frame['stage'] === 'data') {
                $frames[$last]['stage'] = 'nodes';
                $frames[$last]['next'] = $frame['children'];
                $frames[$last]['children'] = null;
            } else if ($frame['stage'] === 'answers' && $frame['children'] !== null) {
                $value = $document->entry($frame['children']);
                $frames[$last]['stage'] = $value['type'] === 'array' ? 'collection' : 'asset';
                $frames[$last]['next'] = $value['type'] === 'array' ? $value['firstchild'] : $frame['children'];
                $frames[$last]['children'] = null;
            } else {
                array_pop($frames);
            }
        }
    }

    /**
     * Открывает очередную страницу, ноду или данные и назначает DFS-номер.
     *
     * @param json_document $document Читатель токенов.
     * @param list<Frame> $frames Открытые фреймы.
     * @param int $last Индекс фрейма непосредственного родителя.
     * @param Frame $parent Родитель с указателем на следующего ребёнка.
     */
    private function open_child(json_document $document, array &$frames, int $last, array $parent): void {
        $token = $parent['next'];
        $frames[$last]['next'] = $document->entry($token)['nextsibling'];
        [$kind, $owner] = match ($parent['stage']) {
            'pages' => ['page', 0],
            'nodes' => ['node', 1],
            'data' => ['data', $last],
            'collection' => ['data', $this->node_frame($frames, $last)],
        };
        $number = $frames[$owner]['count']++;
        $frames[] = $this->frame($kind, $token, $number, 'emit', null);
    }

    /**
     * Находит индекс ближайшей содержащей ноды.
     *
     * @param list<Frame> $frames Открытые фреймы.
     * @param int $last Индекс текущих данных.
     * @return int Индекс фрейма ноды.
     */
    private function node_frame(array $frames, int $last): int {
        while ($frames[$last]['kind'] !== 'node') {
            $last--;
        }
        return $last;
    }

    /**
     * Создаёт компактный фрейм, без сохранения значений пользовательских строк.
     *
     * @param string $kind Тип открываемого элемента.
     * @param int $token Индекс его токена.
     * @param int $number Порядковый номер в своей области.
     * @param string $stage Первый шаг во фрейме.
     * @param ?int $next Токен следующего дочернего элемента.
     * @return Frame Структура для выполнения и контрольной точки.
     */
    private function frame(string $kind, int $token, int $number, string $stage, ?int $next): array {
        return ['kind' => $kind, 'token' => $token, 'sortindex' => $number, 'stage' => $stage,
            'next' => $next, 'children' => null, 'count' => 0];
    }

    /**
     * Разрешает координаты ближайших уже выданных открытых предков.
     *
     * @param list<Frame> $frames Фреймы перед следующим шагом.
     * @return ?Position Координаты открытой ноды и её данных.
     */
    private function position(array $frames): ?array {
        $node = null;
        $data = null;
        foreach ($frames as $frame) {
            if ($frame['stage'] === 'emit') {
                break;
            }
            if ($frame['kind'] === 'node') {
                $node = $frame['sortindex'];
            } else if ($frame['kind'] === 'data') {
                $data = $frame['sortindex'];
            }
        }
        return $node === null ? null : [
            'pagesortindex' => $frames[1]['sortindex'], 'nodesortindex' => $node, 'datasortindex' => $data,
        ];
    }

    /**
     * Вычисляет исходный байтовый офсет следующего события либо EOF.
     *
     * @param json_document $document Читатель токенов.
     * @param list<Frame> $frames Фреймы перед следующим шагом.
     * @param int $size Полная длина исходного JSON.
     * @return int Смещение даже при возврате к родителю.
     */
    private function next_offset(json_document $document, array $frames, int $size): int {
        if ($frames === []) {
            return $size;
        }
        $frame = $frames[array_key_last($frames)];
        $index = $frame['stage'] === 'emit' ? $frame['token'] : $frame['next'];
        return $document->entry($index)['start'];
    }

    /**
     * Открывает только подтверждённый фрейм того же урока либо начинает обход корня.
     *
     * @param json_document $document Читатель токенов.
     * @param array $resource Рабочая область и исходный файл.
     * @param array $identity Идентичность JSON и индекса.
     * @param Cursor $cursor Подтверждённая точка входа.
     * @param int $inputbytes Остаток байтов исходного JSON, уменьшается при открытии корня.
     * @param string $name Безопасное имя урока.
     * @return list<Frame> Восстановленный стек.
     */
    private function restore_frames(
        json_document $document,
        array $resource,
        array $identity,
        array $cursor,
        int &$inputbytes,
        string $name,
    ): array {
        $operation = 'lessonemit';
        if ($cursor['snapshotpieceid'] === null) {
            if ($cursor['inputoffset'] !== 0 || $cursor['outputoffset'] !== 0
                    || $cursor['cursorstate'] !== null || $cursor['done']) {
                $this->fail('importworkspacemissing', $operation, 'checkpoint', $name);
            }
            $root = $document->root();
            try {
                $doc = $this->fields($document, $root, ['document'], $inputbytes)['document'];
                $pages = $this->fields($document, $doc, ['pages'], $inputbytes)['pages'];
            } catch (\LengthException) {
                $this->fail('importprofilelimit', $operation, 'maxsliceinputbytes', $name, $this->profile['maxsliceinputbytes']);
            }
            $frames = [$this->frame('root', $root, 0, 'pages', $document->entry($pages)['firstchild'])];
            $this->settle($document, $frames);
            return $frames;
        }
        $saved = $this->read_snapshot($resource, $identity, $cursor['snapshotpieceid'], $operation, $name);
        $frames = $saved['frames'];
        if ($saved['point'] !== $this->cursor_point($cursor) || $cursor['cursorstate'] !== 'records'
                || $cursor['outputoffset'] < 0 || ($cursor['done'] && ($frames !== [] || $saved['asset'] !== null))
                || (!$cursor['done'] && $frames === [] && $saved['asset'] === null)
                || $this->next_offset($document, $frames, $resource['size']) !== $cursor['inputoffset']) {
            $this->fail('importworkspacemissing', $operation, 'checkpoint', $name);
        }
        return $frames;
    }

    /**
     * Выбирает контрактные поля курсора в стабильном порядке.
     *
     * @param Cursor $cursor Входной курсор операции.
     * @return Cursor Поля контрольной точки.
     */
    private function cursor_point(array $cursor): array {
        return [
            'inputoffset' => $cursor['inputoffset'], 'outputoffset' => $cursor['outputoffset'],
            'cursorstate' => $cursor['cursorstate'], 'snapshotpieceid' => $cursor['snapshotpieceid'], 'done' => $cursor['done'],
        ];
    }

    /**
     * Читает ограниченную контрольную точку с привязкой к уроку, заданию и фазе обхода.
     *
     * @param array $resource Рабочая область и исходный файл.
     * @param array $identity Идентичность JSON и индекса.
     * @param int $pieceid Подтверждённый ID порции.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     * @return array Запись контрольной точки обхода.
     */
    private function read_snapshot(array $resource, array $identity, int $pieceid, string $operation, string $name): array {
        if ($pieceid < 1) {
            $this->fail('importworkspacemissing', $operation, 'checkpoint', $name);
        }
        $dir = $this->work_directory($resource['workdir'], 'checkpoint', false, $operation, $name);
        $file = $this->open_file($dir . '/' . $pieceid . '.json', 'rb', $operation, $name);
        try {
            $size = fstat($file)['size'];
            if ($size < 2 || $size > 2048 + $this->profile['maxdepth'] * 256) {
                $this->fail('importworkspacemissing', $operation, 'checkpoint', $name);
            }
            $bytes = $this->read_bytes($file, $size, $operation, $name);
        } finally {
            fclose($file);
        }
        $saved = json_decode($bytes, true, 16);
        if (!$this->valid_snapshot($saved, $identity, $pieceid)) {
            $this->fail('importworkspacemissing', $operation, 'checkpoint', $name);
        }
        return $saved;
    }

    /**
     * Сверяет версию, фазы, владельца и сохранённую структуру перед обращением к токенам.
     *
     * @param mixed $saved Прочитанный sidecar.
     * @param array $identity Ожидаемые признаки входа.
     * @param int $pieceid Подтверждённый ID порции.
     * @return bool Снимок соответствует принятому формату.
     */
    private function valid_snapshot(mixed $saved, array $identity, int $pieceid): bool {
        if (!is_array($saved) || ($saved['version'] ?? null) !== self::SNAPSHOT_VERSION
                || ($saved['phase'] ?? null) !== 'lessonemit' || ($saved['identity'] ?? null) !== $identity
                || ($saved['point']['snapshotpieceid'] ?? null) !== $pieceid
                || !is_string($saved['checksum'] ?? null) || !array_key_exists('asset', $saved)
                || !is_array($saved['frames'] ?? null) || !array_is_list($saved['frames'])
                || count($saved['frames']) > $this->profile['maxdepth']) {
            return false;
        }
        $checksum = $saved['checksum'];
        unset($saved['checksum']);
        if (!hash_equals($checksum, hash('sha256', json_encode($saved, JSON_THROW_ON_ERROR)))) {
            return false;
        }
        foreach ($saved['frames'] as $index => $frame) {
            if (!$this->valid_frame($frame, $index, count($saved['frames']) - 1)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Проверяет допустимые поля и фазу одного сохранённого фрейма.
     *
     * @param mixed $frame Прочитанный фрейм.
     * @param int $index Его положение в стеке.
     * @param int $last Положение фрейма следующего события.
     * @return bool Структура допустима.
     */
    private function valid_frame(mixed $frame, int $index, int $last): bool {
        if (!is_array($frame) || array_keys($frame) !== ['kind', 'token', 'sortindex', 'stage', 'next', 'children', 'count']) {
            return false;
        }
        $kinds = match ($index) {
            0 => ['root' => ['pages']],
            1 => ['page' => ['emit', 'nodes']],
            default => ['node' => ['emit', 'data', 'nodes'], 'data' => ['emit', 'answers', 'collection', 'asset']],
        };
        if (!is_string($frame['kind']) || !in_array($frame['stage'], $kinds[$frame['kind']] ?? [], true)) {
            return false;
        }
        foreach (['token', 'sortindex', 'count', 'next', 'children'] as $field) {
            $value = $frame[$field];
            if ($value === null && in_array($field, ['next', 'children'], true)) {
                continue;
            }
            if (!is_int($value) || $value < 0) {
                return false;
            }
        }
        $pending = in_array($frame['stage'], ['emit', 'answers', 'asset'], true);
        return $pending === ($index === $last) && (!$pending || $frame['stage'] === 'emit' || $frame['next'] !== null);
    }

    /**
     * Синхронизирует sidecar текущей порции и атомарно заменяет её неподтверждённый результат.
     *
     * @param array $resource Рабочая область и исходный файл.
     * @param array $identity Идентичность JSON и индекса.
     * @param Cursor $point Подтверждаемая точка.
     * @param list<Frame> $frames Следующий фрейм и открытые предки.
     * @param ?Span $asset Диапазон последнего вложения порции.
     * @param int $deadline Рабочий дедлайн.
     * @param string $name Безопасное имя урока.
     */
    private function save_frames(
        array $resource,
        array $identity,
        array $point,
        array $frames,
        ?array $asset,
        int $deadline,
        string $name,
    ): void {
        $operation = 'lessonemit';
        $dir = $this->work_directory($resource['workdir'], 'checkpoint', true, $operation, $name);
        $path = $dir . '/' . $point['snapshotpieceid'] . '.json';
        $partial = $path . '.part';
        $saved = ['version' => self::SNAPSHOT_VERSION, 'phase' => $operation, 'identity' => $identity,
            'point' => $point, 'frames' => $frames, 'asset' => $asset];
        $saved['checksum'] = hash('sha256', json_encode($saved, JSON_THROW_ON_ERROR));
        $bytes = json_encode($saved, JSON_THROW_ON_ERROR);
        $this->file_stat($path, $operation, $name);
        $capacity = $this->work_capacity($resource, $partial, $deadline, $operation, $name);
        if (strlen($bytes) > $capacity) {
            $this->fail('importprofilelimit', $operation, 'maxworkbytes', $name, $this->profile['maxworkbytes']);
        }
        if ($this->file_stat($partial, $operation, $name) !== false && !@unlink($partial)) {
            $this->fail('importio', $operation, 'checkpoint', $name);
        }
        $file = $this->open_file($partial, 'x+b', $operation, $name);
        try {
            $this->write_bytes($file, $bytes, $operation, $name);
            $this->sync_file($file, $operation, $name);
        } finally {
            fclose($file);
        }
        $this->seal($partial, $path, $deadline, $operation, $name);
    }

    /**
     * Разрешает неизменяемый файл урока и корень его задания.
     *
     * @param string $jsonpath Путь к извлечённому JSON.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     * @return array Признаки источника и канонические имена каталогов.
     */
    private function source_resource(string $jsonpath, string $operation, string $name): array {
        $source = $this->file_stat($jsonpath, $operation, $name);
        if ($source === false || realpath($jsonpath) !== $jsonpath) {
            $this->fail('importworkspacemissing', $operation, 'source', $name);
        }
        $lessondir = dirname($jsonpath);
        $managed = basename(dirname($lessondir)) === 'lessons' && ctype_digit(basename($lessondir));
        $workdir = $managed ? dirname($lessondir, 2) : $lessondir;
        $limit = $this->profile['maxentrybytes'] ?? PHP_INT_MAX;
        if ($source['size'] > $limit) {
            $this->fail('importprofilelimit', $operation, 'maxentrybytes', $name, $limit);
        }
        return [
            'source' => $jsonpath, 'index' => $lessondir . '/lesson-index.bin', 'size' => $source['size'], 'sourceinfo' => $source,
            'workdir' => $workdir, 'managed' => $managed, 'lesson' => $managed ? basename($lessondir) : basename($jsonpath),
        ];
    }

    /**
     * Привязывает фреймы к конкретному исходнику, индексу и заданию.
     *
     * @param array $resource Проверенные локаторы JSON и spool.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     * @return array Признаки идентичности неизменяемого входа.
     */
    private function document_identity(array $resource, string $operation, string $name): array {
        $index = $this->file_stat($resource['index'], $operation, $name);
        if ($index === false) {
            $this->fail('importworkspacemissing', $operation, 'index', $name);
        }
        $fields = array_flip(['dev', 'ino', 'size', 'mtime', 'ctime']);
        return [
            'job' => basename($resource['workdir']), 'lesson' => $resource['lesson'], 'path' => hash('sha256', $resource['source']),
            'source' => array_intersect_key($resource['sourceinfo'], $fields), 'index' => array_intersect_key($index, $fields),
        ];
    }

    /**
     * Открывает известный подкаталог текущего spool без символических ссылок.
     *
     * @param string $workdir Корень задания.
     * @param string $subdir Имя каталога по формату spool.
     * @param bool $create Допустимо создать отсутствующий каталог.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     * @return string Локальный путь.
     */
    private function work_directory(string $workdir, string $subdir, bool $create, string $operation, string $name): string {
        $path = $workdir . '/' . $subdir;
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false && $create) {
            if (!@mkdir($path, 0700)) {
                $this->fail('importio', $operation, 'directory', $name);
            }
            return $path;
        }
        if ($stat === false || ($stat['mode'] & 0170000) !== 0040000 || realpath($path) !== $path) {
            $this->fail('importworkspacemissing', $operation, 'directory', $name);
        }
        return $path;
    }

    /**
     * Сверяет диапазон, подтверждённые смещения и принадлежность файловой точке урока.
     *
     * @param array $resource Рабочая область и исходный файл.
     * @param int $assetid Идентификатор вложения.
     * @param int $start Смещение открывающей кавычки.
     * @param int $end Правая исключающая граница лексемы.
     * @param Cursor $cursor Подтверждённая точка входа.
     * @param string $name Безопасное имя урока.
     */
    private function check_asset_cursor(array $resource, int $assetid, int $start, int $end, array $cursor, string $name): void {
        $operation = 'decodeasset';
        if ($assetid < 1 || $start < 0 || $end > $resource['size'] || $end - $start < 2) {
            $this->fail('importworkspacemissing', $operation, 'assetbounds', $name);
        }
        $offset = $cursor['inputoffset'];
        $output = $cursor['outputoffset'];
        $initial = $offset === $start + 1 && $output === 0 && !$cursor['done'];
        if ($offset <= $start || $offset > $end || $output < 0 || ($offset === $end) !== $cursor['done']
                || $cursor['cursorstate'] !== ($initial ? null : 'base64')) {
            $this->fail('importworkspacemissing', $operation, 'checkpoint', $name);
        }
        $encoded = min($offset, $end - 1) - ($start + 1);
        $quartets = intdiv($output, 3) + ($output % 3 === 0 ? 0 : 1);
        if ($quartets > intdiv($encoded, 4) || ($encoded > 0 && $quartets <= intdiv($encoded - 1, 24))
                || ($offset < $end - 1 && $output % 3 !== 0)) {
            $this->fail('importworkspacemissing', $operation, 'checkpoint', $name);
        }
        if ($cursor['snapshotpieceid'] !== null) {
            $identity = $this->document_identity($resource, $operation, $name);
            $saved = $this->read_snapshot($resource, $identity, $cursor['snapshotpieceid'], $operation, $name);
            if ($saved['asset'] !== ['start' => $start, 'end' => $end] || ($saved['point']['done'] ?? null) !== false) {
                $this->fail('importworkspacemissing', $operation, 'assetorigin', $name);
            }
        }
    }

    /**
     * Подтверждает наличие кавычек по границам лексемы.
     *
     * @param resource $input Открытый JSON урока.
     * @param int $start Смещение открывающей кавычки.
     * @param int $end Правая исключающая граница.
     * @param string $name Безопасное имя урока.
     */
    private function check_asset_bounds($input, int $start, int $end, string $name): void {
        foreach ([$start, $end - 1] as $position) {
            $this->seek($input, $position, 'decodeasset', $name);
            if ($this->read_bytes($input, 1, 'decodeasset', $name) !== '"') {
                $this->fail('importworkspacemissing', 'decodeasset', 'assetbounds', $name);
            }
        }
    }

    /**
     * Продолжает обычный частичный вывод либо сверяет запечатанный результат повтора.
     *
     * @param resource $input Открытый урок.
     * @param array $resource Корень текущего задания.
     * @param int $assetid Идентификатор вложения.
     * @param int $end Правая граница исходной строки.
     * @param Cursor $cursor Подтверждённая точка.
     * @param int $minimum Измеренный допуск одной единицы.
     * @param int $deadline Рабочий дедлайн.
     * @param string $name Безопасное имя урока.
     * @return array Подтверждаемая точка и исход операции.
     */
    private function decode_file(
        $input,
        array $resource,
        int $assetid,
        int $end,
        array $cursor,
        int $minimum,
        int $deadline,
        string $name,
    ): array {
        $operation = 'decodeasset';
        $create = $cursor['outputoffset'] === 0 && !$cursor['done'];
        $dir = $this->work_directory($resource['workdir'], 'assets', $create, $operation, $name);
        $path = $dir . '/' . $assetid . '.bin';
        $part = $path . '.part';
        $sealed = $this->file_stat($path, $operation, $name) !== false;
        if ($cursor['done']) {
            return $this->sealed_result($cursor, $path, $deadline, $name);
        }
        $limits = $this->asset_limits($resource, $sealed ? $path : $part, $deadline, $name);
        $output = $this->asset_output($sealed ? $path : $part, $cursor['outputoffset'], $sealed, $name);
        try {
            $slice = $this->decode_slice($input, $output, $end, $cursor, $sealed, $limits, $minimum, $deadline, $name);
            if ($slice['status'] !== 'deferred' && !$sealed) {
                $this->sync_file($output, $operation, $name);
            }
        } finally {
            fclose($output);
        }
        $this->check_deadline($deadline, $operation, $name);
        if ($slice['status'] !== 'done') {
            return $slice;
        }
        if (!$sealed) {
            $this->seal($part, $path, $deadline, $operation, $name);
        }
        return $this->sealed_result($slice, $path, $deadline, $name);
    }

    /**
     * Открывает только свой обычный файл и отбрасывает неподтверждённый хвост.
     *
     * @param string $path Имя частичного или запечатанного вывода.
     * @param int $offset Подтверждённая двоичная длина.
     * @param bool $sealed Открытие только на чтение для проверки повторного запечатывания.
     * @param string $name Безопасное имя урока.
     * @return resource Дескриптор в точке возобновления.
     */
    private function asset_output(string $path, int $offset, bool $sealed, string $name) {
        $operation = 'decodeasset';
        if ($sealed) {
            $mode = 'rb';
        } else {
            $mode = $this->file_stat($path, $operation, $name) === false && $offset === 0 ? 'x+b' : 'r+b';
        }
        $file = $this->open_file($path, $mode, $operation, $name);
        try {
            $size = fstat($file)['size'];
            if ($size < $offset) {
                $this->fail('importworkspacemissing', $operation, 'prefixlength', $name);
            }
            if (!$sealed && $size > $offset && !@ftruncate($file, $offset)) {
                $this->fail('importio', $operation, 'truncate', $name);
            }
            $this->seek($file, $offset, $operation, $name);
            return $file;
        } catch (\moodle_exception $exception) {
            fclose($file);
            throw $exception;
        }
    }

    /**
     * Проверяет ожидаемую длину запечатанного результата без записи и повторного чтения файла целиком.
     *
     * @param Cursor $point Конечная точка декодирования.
     * @param string $path Канонический путь результата.
     * @param int $deadline Рабочий дедлайн.
     * @param string $name Безопасное имя урока.
     * @return array Подтверждённая точка и данные файла для File API.
     */
    private function sealed_result(array $point, string $path, int $deadline, string $name): array {
        $operation = 'decodeasset';
        $file = $this->open_file($path, 'rb', $operation, $name);
        try {
            if (fstat($file)['size'] !== $point['outputoffset']) {
                $this->fail('importworkspacemissing', $operation, 'assetlength', $name);
            }
        } finally {
            fclose($file);
        }
        $this->check_deadline($deadline, $operation, $name);
        return [...$point, 'status' => 'done', 'decodedpath' => $path, 'decodedbytes' => $point['outputoffset']];
    }

    /**
     * Декодирует ограниченную порцию, завершая её только после целого квартета или кавычки.
     *
     * @param resource $input Исходный JSON.
     * @param resource $output Частичный двоичный файл или запечатанный результат для сверки.
     * @param int $end Правая граница исходной строки с кавычкой.
     * @param Cursor $cursor Подтверждённая точка входа.
     * @param bool $sealed Сверять записанные байты вместо записи.
     * @param array<string,int> $limits Максимальная длина текущего вывода по каждому ограничению.
     * @param int $minimum Измеренный допуск одной единицы.
     * @param int $deadline Рабочий дедлайн.
     * @param string $name Безопасное имя урока.
     * @return array Подтверждаемая точка и исход операции.
     */
    private function decode_slice(
        $input,
        $output,
        int $end,
        array $cursor,
        bool $sealed,
        array $limits,
        int $minimum,
        int $deadline,
        string $name,
    ): array {
        $operation = 'decodeasset';
        $offset = $cursor['inputoffset'];
        $size = $cursor['outputoffset'];
        $limit = $this->profile['maxsliceinputbytes'];
        $stop = $offset + min($end - $offset, $limit);
        $this->seek($input, $offset, $operation, $name);
        $buffer = '';
        $position = 0;
        $read = $offset;
        while ($offset < $stop && $this->has_time($deadline, $minimum)) {
            if (strlen($buffer) - $position < 24 && $read < $stop) {
                $length = min(self::BLOCK_BYTES, $stop - $read);
                $buffer = substr($buffer, $position) . $this->read_bytes($input, $length, $operation, $name);
                $read += $length;
                $position = 0;
            }
            if ($offset === $end - 1) {
                $offset++;
                break;
            }
            $block = $this->base64_block($buffer, $position, $name);
            if ($block === null) {
                if ($read === $end) {
                    $this->fail('base64invalid', $operation, 'quartet', $name);
                }
                if ($offset === $cursor['inputoffset']) {
                    $this->fail('importprofilelimit', $operation, 'maxsliceinputbytes', $name, $limit);
                }
                break;
            }
            [$width, $bytes, $padded] = $block;
            if ($padded && $offset + $width !== $end - 1) {
                $this->fail('base64invalid', $operation, 'padding', $name);
            }
            $position += $width;
            $offset += $width;
            $size += strlen($bytes);
            $this->accept_decoded($output, $bytes, $size, $sealed, $limits, $name);
            $this->check_deadline($deadline, $operation, $name);
        }
        if ($offset === $cursor['inputoffset'] || ($sealed && $offset !== $end)) {
            return [...$cursor, 'status' => 'deferred'];
        }
        $done = $offset === $end;
        return [
            'inputoffset' => $offset, 'outputoffset' => $size, 'cursorstate' => 'base64',
            'snapshotpieceid' => $cursor['snapshotpieceid'], 'done' => $done, 'status' => $done ? 'done' : 'advanced',
        ];
    }

    /**
     * Декодирует блок обычного алфавита или отдельный квартет с padding или JSON escapes.
     *
     * @param string $buffer Ограниченные исходные байты.
     * @param int $start Позиция следующего символа в буфере.
     * @param string $name Безопасное имя урока.
     * @return null|array{int,string,bool} Съеденные байты, результат и признак padding, или неполный квартет.
     */
    private function base64_block(string $buffer, int $start, string $name): ?array {
        $whole = strspn($buffer, self::BASE64, $start) & ~3;
        if ($whole > 0) {
            return [$whole, base64_decode(substr($buffer, $start, $whole), true), false];
        }
        $quartet = '';
        $offset = $start;
        for ($count = 0; $count < 4; $count++) {
            $symbol = $this->base64_symbol($buffer, $offset, $name);
            if ($symbol === null) {
                return null;
            }
            $quartet .= $symbol;
        }
        $bytes = base64_decode($quartet, true);
        if ($bytes === false || base64_encode($bytes) !== $quartet) {
            $this->fail('base64invalid', 'decodeasset', 'padding', $name);
        }
        return [$offset - $start, $bytes, str_contains($quartet, '=')];
    }

    /**
     * Снимает JSON-экранирование одного разрешённого ASCII-символа.
     *
     * @param string $buffer Ограниченные исходные байты.
     * @param int $offset Позиция символа до снятия экранирования.
     * @param string $name Безопасное имя урока.
     * @return ?string Следующий символ или null при нехватке байтов.
     */
    private function base64_symbol(string $buffer, int &$offset, string $name): ?string {
        $symbol = $buffer[$offset] ?? null;
        if ($symbol === null) {
            return null;
        }
        $offset++;
        if ($symbol === '\\') {
            $symbol = $this->escaped_symbol($buffer, $offset, $name);
            if ($symbol === null) {
                return null;
            }
        }
        if ($symbol !== '=' && !str_contains(self::BASE64, $symbol)) {
            $this->fail('base64invalid', 'decodeasset', 'alphabet', $name);
        }
        return $symbol;
    }

    /**
     * Возвращает допустимый ASCII-кандидат из JSON escape перед проверкой алфавита.
     *
     * @param string $buffer Ограниченные исходные байты.
     * @param int $offset Позиция после обратной косой черты.
     * @param string $name Безопасное имя урока.
     * @return ?string Декодированный символ или null при разрезанном escape.
     */
    private function escaped_symbol(string $buffer, int &$offset, string $name): ?string {
        $escape = $buffer[$offset] ?? null;
        if ($escape === null) {
            return null;
        }
        $offset++;
        if ($escape === '/') {
            return '/';
        }
        if ($escape === 'u') {
            $hex = substr($buffer, $offset, 4);
            if (strlen($hex) < 4) {
                return null;
            }
            if (ctype_xdigit($hex) && hexdec($hex) < 128) {
                $offset += 4;
                return chr((int) hexdec($hex));
            }
        }
        $this->fail('base64invalid', 'decodeasset', 'alphabet', $name);
    }

    /**
     * Проверяет предел до роста файла либо сверяет байты повтора уже запечатанного вывода.
     *
     * @param resource $output Двоичный файл.
     * @param string $bytes Декодированный блок.
     * @param int $size Полная длина после блока.
     * @param bool $sealed Только проверять существующие байты.
     * @param array<string,int> $limits Пределы на текущий файл.
     * @param string $name Безопасное имя урока.
     */
    private function accept_decoded($output, string $bytes, int $size, bool $sealed, array $limits, string $name): void {
        $operation = 'decodeasset';
        foreach ($limits as $key => $limit) {
            if ($size > $limit) {
                $this->fail('importprofilelimit', $operation, $key, $name, $this->profile[$key]);
            }
        }
        if (!$sealed) {
            $this->write_bytes($output, $bytes, $operation, $name);
        } else if ($this->read_bytes($output, strlen($bytes), $operation, $name) !== $bytes) {
            $this->fail('importworkspacemissing', $operation, 'assetorigin', $name);
        }
    }

    /**
     * Вычисляет допустимую длину текущего файла с учётом уже занятых байтов и числа вложений задания.
     *
     * @param array $resource Рабочая область и исходный файл.
     * @param string $current Текущий вывод, учитываемый отдельно.
     * @param int $deadline Рабочий дедлайн.
     * @param string $name Безопасное имя урока.
     * @return array<string,int> Предел длины текущего файла по каждому параметру.
     */
    private function asset_limits(array $resource, string $current, int $deadline, string $name): array {
        $operation = 'decodeasset';
        $limits = [];
        if (isset($this->profile['maxassetbytes'])) {
            $limits['maxassetbytes'] = $this->profile['maxassetbytes'];
        }
        if (isset($this->profile['maxworkbytes'])) {
            $limits['maxworkbytes'] = $this->work_capacity($resource, $current, $deadline, $operation, $name);
        }
        if (isset($this->profile['maxassets']) || isset($this->profile['maxtotalassetbytes'])) {
            $remaining = $this->profile['maxtotalassetbytes'] ?? PHP_INT_MAX;
            $count = $this->profile['maxassets'] ?? PHP_INT_MAX;
            $this->subtract_assets($current, $remaining, $count, $deadline, $name);
            if ($count < 1) {
                $this->fail('importprofilelimit', $operation, 'maxassets', $name, $this->profile['maxassets']);
            }
            if (isset($this->profile['maxtotalassetbytes'])) {
                $limits['maxtotalassetbytes'] = $remaining;
            }
        }
        return $limits;
    }

    /**
     * Учитывает другие обычные файлы каталога assets текущего задания.
     *
     * @param string $current Путь вывода текущей порции.
     * @param int $bytes Остаток лимита двоичных байтов.
     * @param int $count Остаток численного лимита.
     * @param int $deadline Рабочий дедлайн.
     * @param string $name Безопасное имя урока.
     */
    private function subtract_assets(string $current, int &$bytes, int &$count, int $deadline, string $name): void {
        $operation = 'decodeasset';
        $dir = dirname($current);
        $handle = @opendir($dir);
        if ($handle === false) {
            $this->fail('importio', $operation, 'directory', $name);
        }
        try {
            while (($entry = readdir($handle)) !== false) {
                $this->check_deadline($deadline, $operation, $name);
                $path = $dir . '/' . $entry;
                if ($entry === '.' || $entry === '..' || $path === $current) {
                    continue;
                }
                $file = $this->file_stat($path, $operation, $name);
                if ($file === false || !preg_match('/\A[1-9][0-9]*\.bin(?:\.part)?\z/', $entry)) {
                    $this->fail('importworkspacemissing', $operation, 'assetorigin', $name);
                }
                $bytes -= $file['size'];
                $count--;
                if ($bytes < 0) {
                    $limit = 'maxtotalassetbytes';
                    $this->fail('importprofilelimit', $operation, $limit, $name, $this->profile[$limit]);
                }
                if ($count < 1) {
                    $this->fail('importprofilelimit', $operation, 'maxassets', $name, $this->profile['maxassets']);
                }
            }
        } finally {
            closedir($handle);
        }
    }

    /**
     * Считает доступный размер нового или изменяемого артефакта задания.
     *
     * @param array $resource Владение и формат spool.
     * @param string $excluded Изменяемый файл, ограничиваемый отдельно.
     * @param int $deadline Рабочий дедлайн.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     * @return int Оставшиеся байты для записи текущего файла.
     */
    private function work_capacity(array $resource, string $excluded, int $deadline, string $operation, string $name): int {
        if (!isset($this->profile['maxworkbytes'])) {
            return PHP_INT_MAX;
        }
        $remaining = $this->profile['maxworkbytes'];
        if ($resource['managed']) {
            $paths = [$resource['workdir'] => 3];
        } else {
            $paths = [$resource['source'] => 0, $resource['index'] => 0,
                $resource['workdir'] . '/assets' => 1, $resource['workdir'] . '/checkpoint' => 1];
        }
        foreach ($paths as $path => $depth) {
            $this->subtract_work_bytes($path, $excluded, $depth, $remaining, $deadline, $operation, $name);
        }
        return $remaining;
    }

    /**
     * Обходит конечную глубину служебных каталогов без перехода по ссылкам.
     *
     * @param string $path Очередной файл или каталог.
     * @param string $excluded Изменяемый файл, ограничиваемый отдельно.
     * @param int $depth Оставшаяся допустимая глубина.
     * @param int $remaining Остаток байтов spool.
     * @param int $deadline Рабочий дедлайн.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     */
    private function subtract_work_bytes(
        string $path,
        string $excluded,
        int $depth,
        int &$remaining,
        int $deadline,
        string $operation,
        string $name,
    ): void {
        $this->check_deadline($deadline, $operation, $name);
        if ($path === $excluded) {
            return;
        }
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            return;
        }
        $type = $stat['mode'] & 0170000;
        if ($type === 0100000) {
            $remaining -= $stat['size'];
            if ($remaining < 0) {
                $this->fail('importprofilelimit', $operation, 'maxworkbytes', $name, $this->profile['maxworkbytes']);
            }
            return;
        }
        if ($type !== 0040000 || $depth === 0) {
            $this->fail('importworkspacemissing', $operation, 'workspacepath', $name);
        }
        $dir = @opendir($path);
        if ($dir === false) {
            $this->fail('importio', $operation, 'directory', $name);
        }
        try {
            while (($entry = readdir($dir)) !== false) {
                if ($entry !== '.' && $entry !== '..') {
                    $child = $path . '/' . $entry;
                    $this->subtract_work_bytes($child, $excluded, $depth - 1, $remaining, $deadline, $operation, $name);
                }
            }
        } finally {
            closedir($dir);
        }
    }

    /**
     * Проверяет обычный локальный файл без перехода по конечной ссылке.
     *
     * @param string $path Локатор файла текущего задания.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     * @return array|false Метаданные либо отсутствие файла.
     */
    private function file_stat(string $path, string $operation, string $name): array|false {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat !== false && (($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1)) {
            $this->fail('importworkspacemissing', $operation, 'filetype', $name);
        }
        return $stat;
    }

    /**
     * Открывает ожидаемый обычный локальный файл с проверкой дескриптора.
     *
     * @param string $path Локатор файла текущего задания.
     * @param string $mode Режим открытия.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     * @return resource Открытый дескриптор.
     */
    private function open_file(string $path, string $mode, string $operation, string $name) {
        $stat = $this->file_stat($path, $operation, $name);
        if ($stat === false && $mode !== 'x+b') {
            $this->fail('importworkspacemissing', $operation, 'missingfile', $name);
        }
        $stream = @fopen($path, $mode);
        if ($stream === false) {
            $this->fail('importio', $operation, 'open', $name);
        }
        $opened = fstat($stream);
        if ($opened === false || ($opened['mode'] & 0170000) !== 0100000 || $opened['nlink'] !== 1
                || ($stat !== false && ($opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']))) {
            fclose($stream);
            $this->fail('importworkspacemissing', $operation, 'fileorigin', $name);
        }
        return $stream;
    }

    /**
     * Читает заданное число байтов, различая ошибку чтения и короткий файл.
     *
     * @param resource $stream Открытый локальный файл.
     * @param int $length Число ожидаемых байтов.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     * @return string Прочитанный блок.
     */
    private function read_bytes($stream, int $length, string $operation, string $name): string {
        $bytes = @stream_get_contents($stream, $length);
        if ($bytes === false) {
            $this->fail('importio', $operation, 'read', $name);
        }
        if (strlen($bytes) !== $length) {
            $this->fail('importworkspacemissing', $operation, 'shortread', $name);
        }
        return $bytes;
    }

    /**
     * Перемещает локальный файловый дескриптор к подтверждённому смещению.
     *
     * @param resource $stream Локальный файл.
     * @param int $offset Байтовое смещение.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     */
    private function seek($stream, int $offset, string $operation, string $name): void {
        if (@fseek($stream, $offset) !== 0) {
            $this->fail('importio', $operation, 'seek', $name);
        }
    }

    /**
     * Записывает полный блок вывода.
     *
     * @param resource $stream Дескриптор частичного вывода.
     * @param string $bytes Подготовленные байты.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     */
    private function write_bytes($stream, string $bytes, string $operation, string $name): void {
        if (@fwrite($stream, $bytes) !== strlen($bytes)) {
            $this->fail('importio', $operation, 'write', $name);
        }
    }

    /**
     * Подтверждает сброс и синхронизацию открытого дескриптора до его закрытия.
     *
     * @param resource $stream Дескриптор изменённого вывода.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     */
    private function sync_file($stream, string $operation, string $name): void {
        if (!@fflush($stream) || !@fsync($stream)) {
            $this->fail('importio', $operation, 'sync', $name);
        }
    }

    /**
     * Запечатывает уже закрытый и синхронизированный результат атомарным переименованием.
     *
     * @param string $partial Временное имя.
     * @param string $target Каноническое имя.
     * @param int $deadline Рабочий дедлайн.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     */
    private function seal(string $partial, string $target, int $deadline, string $operation, string $name): void {
        $this->check_deadline($deadline, $operation, $name);
        if (!@rename($partial, $target)) {
            $this->fail('importio', $operation, 'seal', $name);
        }
    }

    /**
     * Читает измеренный допуск одной единицы и диагностирует невозможный профиль.
     *
     * @param string $operation Фаза импорта.
     * @param string $name Безопасное имя урока.
     * @return int Минимальный остаток рабочего времени в наносекундах.
     */
    private function admission(string $operation, string $name): int {
        $minimum = $this->profile['minadmittedns'][$operation] ?? 0;
        $fresh = $this->profile['maxfreshworkns'] ?? PHP_INT_MAX;
        if ($minimum > $fresh) {
            $this->fail('importprofilelimit', $operation, 'budget', $name, $fresh);
        }
        return $minimum;
    }

    /**
     * Проверяет возможность очередной единицы до начала её обработки.
     *
     * @param int $deadline Рабочий дедлайн.
     * @param int $minimum Измеренный допуск.
     * @return bool Остатка достаточно для начала шага.
     */
    private function has_time(int $deadline, int $minimum): bool {
        return $deadline - hrtime(true) > $minimum;
    }

    /**
     * Диагностирует превышение дедлайна уже начатой работы.
     *
     * @param int $deadline Рабочий дедлайн.
     * @param string $operation Фаза диагностики.
     * @param string $name Безопасное имя урока.
     */
    private function check_deadline(int $deadline, string $operation, string $name): void {
        if (hrtime(true) >= $deadline) {
            $this->fail('importprofilelimit', $operation, 'budget', $name);
        }
    }

    /**
     * Разрешает только известное при импорте имя урока для диагностики.
     *
     * @param string $name Имя из плана или канонический basename рабочего файла.
     * @return string Ограниченная диагностическая метка.
     */
    private function entry_name(string $name): string {
        return strlen($name) <= 255 && preg_match('/\Al[0-9]{3,}\.json\z/', $name) === 1 ? $name : 'lesson.json';
    }

    /**
     * Формирует локализуемую диагностику без содержимого урока и локальных путей.
     *
     * @param string $code Ключ языка модуля.
     * @param string $operation Фаза импорта.
     * @param string $reason Служебный код причины.
     * @param string $name Безопасное имя урока.
     * @param ?int $limit Числовой предел профиля.
     * @param string $pointer Указатель поля при наличии.
     */
    private function fail(
        string $code,
        string $operation,
        string $reason,
        string $name,
        ?int $limit = null,
        string $pointer = '',
    ): never {
        throw new \moodle_exception($code, 'mod_smoothlingua', '', (object) [
            'operation' => $operation, 'entryname' => $name, 'reason' => $reason, 'limit' => $limit, 'pointer' => $pointer,
        ]);
    }
}
