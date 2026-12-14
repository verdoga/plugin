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
 * Потоковый лексический разбор и произвольно адресуемый индекс JSON.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class json_document {
    /** @var string Имя запечатанного индекса рядом с уроком. */
    private const string INDEXNAME = 'lesson-index.bin';
    /** @var string Метка индекса, включая версию формата. */
    private const string MAGIC = 'SLJSON01';
    /** @var int Метка, SHA-256 идентичности входа и три 64-битных поля. */
    private const int HEADER = 64;
    /** @var int Восемь 64-битных полей и CRC32C записи. */
    private const int RECORD = 68;
    /** @var int Верхний размер одного буфера лексического прохода. */
    private const int BLOCK = 16384;
    /** @var array<int, string> Дисковые типы, включая оба значения boolean. */
    private const array TYPES = [
        1 => 'object', 2 => 'array', 3 => 'string', 4 => 'number', 5 => 'boolean', 6 => 'boolean', 7 => 'null',
    ];
    /** @var array<string, string> Буквальные лексемы. */
    private const array LITERALS = ['t' => 'true', 'f' => 'false', 'n' => 'null'];
    /** @var array<string, array<string, string>> Переходы автомата числовой лексемы. */
    private const array NUMBER = [
        'sign' => ['0' => 'zero', 'digit' => 'integer'],
        'zero' => ['.' => 'point', 'e' => 'expmark'],
        'integer' => ['0' => 'integer', 'digit' => 'integer', '.' => 'point', 'e' => 'expmark'],
        'point' => ['0' => 'fraction', 'digit' => 'fraction'],
        'fraction' => ['0' => 'fraction', 'digit' => 'fraction', 'e' => 'expmark'],
        'expmark' => ['sign' => 'expsign', '0' => 'exponent', 'digit' => 'exponent'],
        'expsign' => ['0' => 'exponent', 'digit' => 'exponent'],
        'exponent' => ['0' => 'exponent', 'digit' => 'exponent'],
    ];
    /** @var list<string> Допустимые конечные состояния числа. */
    private const array NUMBEREND = ['zero', 'integer', 'fraction', 'exponent'];

    /** @var string Нормализованный путь неизменяемого JSON. */
    public readonly string $jsonpath;

    /** @var resource|null Дескриптор исходного JSON. */
    private $input = null;
    /** @var resource|null Дескриптор запечатанного индекса. */
    private $index = null;
    /** @var array Контракт открытого источника и пределы профиля. */
    private readonly array $source;
    /** @var int Количество записей запечатанного индекса. */
    private readonly int $count;
    /** @var int Индекс корневого значения. */
    private readonly int $root;

    /**
     * Открывает только запечатанный индекс.
     *
     * @param string $jsonpath Путь к неизменяемому JSON.
     * @param array $profile Пределы текущего импорта.
     */
    public function __construct(string $jsonpath, array $profile) {
        $operation = 'lessonindex';
        $this->jsonpath = workspace_path::normalize($jsonpath, $operation);
        $this->input = self::open($this->jsonpath, 'rb', $operation);
        try {
            $this->source = self::source($this->input, $this->jsonpath, $profile, $operation);
            $indexpath = rtrim(workspace_path::parent($this->jsonpath, $operation), '/') . '/' . self::INDEXNAME;
            $this->index = self::open($indexpath, 'rb', $operation);
            [$this->count, $this->root] = self::sealed($this->index, $this->source);
        } catch (\Throwable $failure) {
            if (is_resource($this->index)) {
                fclose($this->index);
            }
            fclose($this->input);
            throw $failure;
        }
    }

    /**
     * Закрывает дескрипторы по завершении чтения.
     */
    public function __destruct() {
        if (is_resource($this->index)) {
            fclose($this->index);
        }
        if (is_resource($this->input)) {
            fclose($this->input);
        }
    }

    /**
     * Возвращает идентификатор корневой записи.
     *
     * @return int Идентификатор токена.
     */
    public function root(): int {
        return $this->root;
    }

    /**
     * Читает одну запись по её порядковому идентификатору.
     *
     * @param int $index Идентификатор токена.
     * @return array{type:string,start:int,end:int,keystart:?int,keyend:?int,firstchild:?int,nextsibling:?int,
     *     childcount:int,boolvalue:?bool} Тип, полуоткрытые интервалы и связи.
     */
    public function entry(int $index): array {
        if ($index < 0 || $index >= $this->count) {
            throw new \OutOfBoundsException('JSON token index');
        }
        $record = self::read_record($this->index, $index, $this->source);
        self::validate_record($record, $index, $this->count, $this->source);
        return [
            'type' => self::TYPES[$record['type']],
            'start' => $record['start'],
            'end' => $record['end'],
            'keystart' => self::from_disk($record['keystart']),
            'keyend' => self::from_disk($record['keyend']),
            'firstchild' => self::from_disk($record['firstchild']),
            'nextsibling' => self::from_disk($record['nextsibling']),
            'childcount' => $record['childcount'],
            'boolvalue' => match ($record['type']) {
                5 => true,
                6 => false,
                default => null,
            },
        ];
    }

    /**
     * Читает декодированное имя свойства объекта.
     *
     * @param int $index Идентификатор значения свойства.
     * @return string Имя свойства.
     */
    public function key(int $index): string {
        $entry = $this->entry($index);
        if ($entry['keystart'] === null) {
            throw new \LogicException('JSON token does not have a key');
        }
        return self::read_string($this->input, $entry['keystart'], $entry['keyend'], 'maxkeybytes', $this->source);
    }

    /**
     * Декодирует ограниченную строку по её интервалу.
     *
     * @param int $index Идентификатор строкового значения.
     * @return string UTF-8 строка.
     */
    public function string(int $index): string {
        $entry = $this->typed_entry($index, 'string');
        return self::read_string($this->input, $entry['start'], $entry['end'], 'maxscalarbytes', $this->source);
    }

    /**
     * Возвращает исходные байты числа, включая показатель и знак.
     *
     * @param int $index Идентификатор числа.
     * @return string Точная числовая лексема.
     */
    public function number_lexeme(int $index): string {
        $entry = $this->typed_entry($index, 'number');
        $length = $entry['end'] - $entry['start'];
        self::limit($this->source, 'maxnumberbytes', $length);
        return self::read_at($this->input, $entry['start'], $length, 'lessonindex');
    }

    /**
     * Проверяет тип перед чтением значения.
     *
     * @param int $index Идентификатор токена.
     * @param string $type Ожидаемый тип JSON.
     * @return array Запись индекса.
     */
    private function typed_entry(int $index, string $type): array {
        $entry = $this->entry($index);
        if ($entry['type'] !== $type) {
            throw new \LogicException('Unexpected JSON token type');
        }
        return $entry;
    }

    /**
     * Выполняет порцию индексации под блокировкой задания.
     *
     * @param string $jsonpath Путь к неизменяемому JSON.
     * @param array $profile Пределы текущего импорта.
     * @param array{inputoffset:int,outputoffset:int,cursorstate:?string,snapshotpieceid:?int,done:bool} $cursor Точка.
     * @param int $pieceid Идентификатор выполняемой порции.
     * @param int $deadline Монотонная граница работы в наносекундах.
     * @return array{inputoffset:int,outputoffset:int,cursorstate:?string,snapshotpieceid:?int,done:bool,status:string}
     */
    public static function index(string $jsonpath, array $profile, array $cursor, int $pieceid, int $deadline): array {
        $admission = $profile['minadmittedns']['lessonindex'] ?? 0;
        if ($admission > ($profile['maxfreshworkns'] ?? PHP_INT_MAX)) {
            self::fail('importprofilelimit', 'lessonindex', 'budget', $admission);
        }
        if (hrtime(true) >= $deadline - $admission) {
            return array_replace($cursor, ['status' => 'deferred', 'done' => false]);
        }
        $jsonpath = workspace_path::normalize($jsonpath, 'lessonindex');
        $input = self::open($jsonpath, 'rb', 'lessonindex');
        try {
            $source = self::source($input, $jsonpath, $profile, 'lessonindex');
            return self::advance($input, $source, $cursor, $pieceid, $deadline, $admission);
        } finally {
            fclose($input);
        }
    }

    /**
     * Разбирает малый манифест и сохраняет точные числа по JSON Pointer.
     *
     * @param string $path Путь к неизменяемому манифесту.
     * @param array $profile Пределы манифеста.
     * @param int $deadline Абсолютная граница hrtime.
     * @return array{document:\stdClass,numbers:array<string,string>} Разобранный объект и лексемы.
     */
    public static function decode_manifest(string $path, array $profile, int $deadline = PHP_INT_MAX): array {
        self::check_deadline($deadline, 'buildplan');
        $profile += [
            'maxmanifesttokens' => deadline::MAX_MANIFEST_TOKENS,
            'maxmanifestpointerbytes' => deadline::MAX_MANIFEST_POINTER_BYTES,
        ];
        $path = workspace_path::normalize($path, 'buildplan');
        $input = self::open($path, 'rb', 'buildplan');
        try {
            $source = self::source($input, $path, $profile, 'buildplan');
            $state = self::initial_state();
            $state['pointerbytes'] = 0;
            self::parse($input, null, $state, $source, $source['size'], PHP_INT_MAX, $deadline);
            self::check_deadline($deadline, 'buildplan');
            self::finish($input, null, $state, $source);
            $raw = self::read_at($input, 0, $source['size'], 'buildplan');
            self::check_deadline($deadline, 'buildplan');
            $document = self::decode($raw, 'buildplan', min(2147483645, $profile['maxdepth'] ?? 512) + 2);
            self::check_deadline($deadline, 'buildplan');
            if (!$document instanceof \stdClass) {
                self::fail('jsoninvalid', 'buildplan', 'root');
            }
            return ['document' => $document, 'numbers' => $state['numbers']];
        } finally {
            fclose($input);
        }
    }

    /**
     * Продолжает индекс, подтверждает sidecar либо запечатывает результат.
     *
     * @param resource $input Открытый источник.
     * @param array $source Контракт источника.
     * @param array $cursor Подтверждённая точка.
     * @param int $pieceid Текущая порция.
     * @param int $deadline Монотонная граница работы.
     * @param int $admission Допуск минимальной операции.
     * @return array Возвращаемая контрольная точка.
     */
    private static function advance($input, array $source, array $cursor, int $pieceid, int $deadline, int $admission): array {
        if ($pieceid < 1) {
            throw new \InvalidArgumentException('JSON index piece ID');
        }
        $final = rtrim(workspace_path::parent($source['path'], 'lessonindex'), '/') . '/' . self::INDEXNAME;
        $sealed = self::local_stat($final, 'lessonindex');
        if ($sealed !== false) {
            return self::reuse_sealed($final, $source, $cursor, $deadline);
        }
        if ($cursor['done']) {
            self::fail('importworkspacemissing', 'lessonindex', 'seal');
        }
        $state = self::load_state($source, $cursor);
        $checkpointdir = rtrim($source['workdir'], '/') . '/checkpoint';
        workspace_path::create_directory($checkpointdir, 'lessonindex');
        $checkpoint = $checkpointdir . '/' . $pieceid . '.json';
        self::discard_unconfirmed($checkpoint, $source, $cursor, $state['count'], $pieceid);
        $part = $final . '.part';
        $source['workspacebase'] = self::workspace_base($source, $part);
        $index = self::open_partial($part, $source, $cursor['outputoffset'], $state);
        try {
            $position = $state['offset'];
            $profile = $source['profile'];
            $end = $position + min($source['size'] - $position, $profile['maxsliceinputbytes']);
            $records = $state['count'] + min(PHP_INT_MAX - $state['count'], $profile['maxslicerecords'] ?? PHP_INT_MAX);
            self::parse($input, $index, $state, $source, $end, $records, $deadline - $admission);
            $done = $state['offset'] === $source['size'];
            if ($done) {
                self::finish($input, $index, $state, $source);
                self::verify_records($index, $state['count'], $source, $deadline);
                self::write_at($index, 48, pack('J2', $state['count'], 1), 'lessonindex');
            } else if ($state['offset'] === $position) {
                self::check_deadline($deadline);
                return array_replace($cursor, ['status' => 'deferred', 'done' => false]);
            } else {
                $state['anchors'] = self::anchors($index, $state, $source);
            }
            self::sync($index, 'lessonindex');
        } finally {
            fclose($index);
        }
        self::check_deadline($deadline);
        $result = self::point($state['offset'], $state['count'], $done ? null : $pieceid, $done);
        if ($done) {
            self::rename($part, $final);
        } else {
            self::save_state($checkpoint, $source, $result, $state, $pieceid);
        }
        self::check_deadline($deadline);
        return $result;
    }

    /**
     * Формирует поля подтверждаемой точки индекса.
     *
     * @param int $offset Следующий исходный байт.
     * @param int $count Число выделенных токенов.
     * @param ?int $pieceid Порция, владеющая новым sidecar.
     * @param bool $done Результат запечатан.
     * @return array Поля точки.
     */
    private static function point(int $offset, int $count, ?int $pieceid, bool $done): array {
        return [
            'inputoffset' => $offset,
            'outputoffset' => self::index_size($count),
            'cursorstate' => 'token',
            'snapshotpieceid' => $pieceid,
            'done' => $done,
            'status' => $done ? 'done' : 'advanced',
        ];
    }

    /**
     * Проверяет пригодность готового результата повтора.
     *
     * @param string $path Канонический путь индекса.
     * @param array $source Контракт источника.
     * @param array $cursor Входная точка.
     * @param int $deadline Монотонная граница работы.
     * @return array Конечная точка.
     */
    private static function reuse_sealed(string $path, array $source, array $cursor, int $deadline): array {
        $index = self::open($path, 'rb', 'lessonindex');
        try {
            [$count] = self::sealed($index, $source);
            $size = self::index_size($count);
            if ($cursor['inputoffset'] > $source['size'] || $cursor['outputoffset'] > $size
                    || ($cursor['done'] && ($cursor['outputoffset'] !== $size || $cursor['inputoffset'] !== $source['size']))) {
                self::fail('importworkspacemissing', 'lessonindex', 'checkpoint');
            }
            if (!$cursor['done']) {
                self::load_state($source, $cursor);
            }
            self::check_deadline($deadline);
            return self::point($source['size'], $count, null, true);
        } finally {
            fclose($index);
        }
    }

    /**
     * Возвращает состояние лексического автомата до первого байта.
     *
     * @return array Счётчики, открытые контейнеры, лексема и числа манифеста.
     */
    private static function initial_state(): array {
        return ['offset' => 0, 'count' => 0, 'frames' => [], 'token' => null, 'numbers' => []];
    }

    /**
     * Читает исходные блоки до достижения границы порции.
     *
     * @param resource $input Источник JSON.
     * @param resource|null $index Индекс урока, если строится.
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     * @param int $end Максимальная исходная позиция порции.
     * @param int $records Граница числа токенов.
     * @param int $deadline Граница запуска очередного блока.
     */
    private static function parse($input, $index, array &$state, array $source, int $end, int $records, int $deadline): void {
        while ($state['offset'] < $end && $state['count'] < $records && hrtime(true) < $deadline) {
            $start = $state['offset'];
            $bytes = self::read_at($input, $start, min(self::BLOCK, $end - $start), $source['operation']);
            $length = strlen($bytes);
            while ($state['offset'] - $start < $length && $state['count'] < $records) {
                self::scan($input, $index, $state, $source, $bytes, $state['offset'] - $start);
            }
        }
    }

    /**
     * Обрабатывает очередную часть лексемы либо структурный символ.
     *
     * @param resource $input Источник JSON.
     * @param resource|null $index Индекс урока, если строится.
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     * @param string $bytes Текущий блок.
     * @param int $at Позиция внутри блока.
     */
    private static function scan($input, $index, array &$state, array $source, string $bytes, int $at): void {
        if ($state['token'] !== null) {
            switch ($state['token']['kind']) {
                case 'string':
                    self::scan_string($input, $index, $state, $source, $bytes, $at);
                    return;
                case 'number':
                    self::scan_number($input, $index, $state, $source, $bytes[$at]);
                    return;
                default:
                    self::scan_literal($index, $state, $source, $bytes[$at]);
                    return;
            }
        }
        $whitespace = strspn($bytes, " \t\r\n", $at);
        if ($whitespace > 0) {
            $state['offset'] += $whitespace;
            return;
        }
        self::scan_structure($index, $state, $source, $bytes[$at]);
    }

    /**
     * Применяет правила открытого контейнера к следующему символу.
     *
     * @param resource|null $index Индекс урока, если строится.
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     * @param string $byte Следующий значащий байт.
     */
    private static function scan_structure($index, array &$state, array $source, string $byte): void {
        $level = count($state['frames']) - 1;
        if ($level < 0) {
            if ($state['count'] !== 0) {
                self::invalid($source, 'trailing');
            }
            self::start_value($index, $state, $source, $byte);
            return;
        }
        $frame = &$state['frames'][$level];
        $closer = $frame['type'] === 1 ? '}' : ']';
        $mode = $frame['mode'];
        if (($mode === 'first' || $mode === 'after') && $byte === $closer) {
            self::close_container($index, $state, $source);
        } else if ($mode === 'after' && $byte === ',') {
            $frame['mode'] = 'next';
            $state['offset']++;
        } else if ($mode === 'colon' && $byte === ':') {
            $frame['mode'] = 'value';
            $state['offset']++;
        } else if (($mode === 'first' || $mode === 'next') && $frame['type'] === 1 && $byte === '"') {
            self::limit($source, 'maxobjectmembers', $frame['childcount'] + 1);
            self::start_string($state, null);
        } else if ($mode === 'value' || ($frame['type'] === 2 && ($mode === 'first' || $mode === 'next'))) {
            self::start_value($index, $state, $source, $byte);
        } else {
            self::invalid($source, 'structure');
        }
    }

    /**
     * Выделяет значение и переводит автомат в состояние его типа.
     *
     * @param resource|null $index Индекс урока, если строится.
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     * @param string $byte Первый байт значения.
     */
    private static function start_value($index, array &$state, array $source, string $byte): void {
        $type = match ($byte) {
            '{' => 1,
            '[' => 2,
            '"' => 3,
            't' => 5,
            'f' => 6,
            'n' => 7,
            '-', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' => 4,
            default => self::invalid($source, 'value'),
        };
        $pointer = self::allocate($index, $state, $source, $type);
        $id = $state['count'] - 1;
        if ($type <= 2) {
            self::open_container($state, $source, $id, $type, $pointer);
        } else if ($type === 3) {
            self::start_string($state, $id);
        } else if ($type === 4) {
            self::limit($source, 'maxnumberbytes', 1);
            $mode = match ($byte) {
                '-' => 'sign',
                '0' => 'zero',
                default => 'integer',
            };
            $state['token'] = [
                'kind' => 'number', 'id' => $id, 'start' => $state['offset']++, 'mode' => $mode, 'pointer' => $pointer,
            ];
        } else {
            $state['token'] = ['kind' => 'literal', 'id' => $id, 'start' => $state['offset']++, 'word' => self::LITERALS[$byte]];
        }
    }

    /**
     * Выделяет запись и присоединяет её к открытому родителю.
     *
     * @param resource|null $index Индекс урока, если строится.
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     * @param int $type Дисковый тип записи.
     * @return string JSON Pointer для малого манифеста.
     */
    private static function allocate($index, array &$state, array $source, int $type): string {
        $id = $state['count'];
        self::limit($source, 'maxtokens', $id + 1);
        if ($index === null) {
            self::limit($source, 'maxmanifesttokens', $id + 1);
        }
        $level = count($state['frames']) - 1;
        $key = null;
        $pointer = '';
        if ($level >= 0) {
            $frame = &$state['frames'][$level];
            $key = $frame['key'];
            if ($index === null) {
                $pointer = self::manifest_pointer($state['pointerbytes'], $source, $frame);
            }
            if ($index !== null && $frame['last'] !== null) {
                self::patch($index, $frame['last'], ['nextsibling' => $id + 1], $source);
            }
            $frame['first'] ??= $id;
            $frame['last'] = $id;
            $frame['childcount']++;
            $frame['mode'] = 'after';
            $frame['key'] = null;
        }
        if ($index !== null) {
            self::limit($source, 'maxworkbytes', self::index_size($id + 1), $source['workspacebase']);
            self::write_record($index, $id, [
                'type' => $type,
                'start' => $state['offset'],
                'end' => 0,
                'keystart' => isset($key['start']) ? $key['start'] + 1 : 0,
                'keyend' => isset($key['end']) ? $key['end'] + 1 : 0,
                'firstchild' => 0,
                'nextsibling' => 0,
                'childcount' => 0,
            ], $source);
        }
        $state['count']++;
        return $pointer;
    }

    /**
     * Учитывает всю длину нового указателя до его выделения.
     *
     * @param int $used Уже учтённые байты всех предыдущих указателей.
     * @param array $source Контракт источника.
     * @param array $frame Открытый родитель.
     * @return string Экранированный JSON Pointer потомка.
     */
    private static function manifest_pointer(int &$used, array $source, array $frame): string {
        $part = $frame['key']['name'] ?? (string) $frame['childcount'];
        $width = strlen($frame['pointer']) + 1 + strlen($part) + substr_count($part, '~') + substr_count($part, '/');
        self::limit($source, 'maxmanifestpointerbytes', $width, $used);
        $used += $width;
        return $frame['pointer'] . '/' . strtr($part, ['~' => '~0', '/' => '~1']);
    }

    /**
     * Открывает очередной уровень вложенности.
     *
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     * @param int $id Идентификатор записи контейнера.
     * @param int $type Дисковый тип контейнера.
     * @param string $pointer Указатель манифеста.
     */
    private static function open_container(array &$state, array $source, int $id, int $type, string $pointer): void {
        self::limit($source, 'maxdepth', count($state['frames']) + 1);
        $state['frames'][] = [
            'id' => $id, 'type' => $type, 'mode' => 'first', 'first' => null, 'last' => null, 'childcount' => 0,
            'key' => null, 'keys' => [], 'pointer' => $pointer,
        ];
        $state['offset']++;
    }

    /**
     * Закрывает контейнер и заполняет его конечные поля.
     *
     * @param resource|null $index Индекс урока, если строится.
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     */
    private static function close_container($index, array &$state, array $source): void {
        $frame = array_pop($state['frames']);
        $state['offset']++;
        if ($index !== null) {
            self::patch($index, $frame['id'], self::container_fields($frame, $state['offset']), $source);
        }
    }

    /**
     * Возвращает изменяемые поля записи контейнера.
     *
     * @param array $frame Состояние контейнера.
     * @param int $end Конец записи либо ноль для открытого контейнера.
     * @return array<string,int> Дисковые значения.
     */
    private static function container_fields(array $frame, int $end): array {
        return [
            'end' => $end,
            'firstchild' => $frame['first'] === null ? 0 : $frame['first'] + 1,
            'childcount' => $frame['childcount'],
        ];
    }

    /**
     * Запоминает начало ключа или строкового значения.
     *
     * @param array $state Состояние автомата.
     * @param ?int $id Идентификатор значения, отсутствующий у ключа.
     */
    private static function start_string(array &$state, ?int $id): void {
        $state['token'] = [
            'kind' => 'string', 'id' => $id, 'start' => $state['offset']++, 'pending' => '', 'expected' => 0, 'decoded' => 0,
        ];
    }

    /**
     * Читает строку по ASCII-сегментам и ограниченным Unicode-последовательностям.
     *
     * @param resource $input Источник JSON.
     * @param resource|null $index Индекс урока, если строится.
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     * @param string $bytes Текущий блок.
     * @param int $at Позиция внутри блока.
     */
    private static function scan_string($input, $index, array &$state, array $source, string $bytes, int $at): void {
        $token = &$state['token'];
        if ($token['expected'] > 0) {
            self::continue_string_atom($token, $source, $bytes[$at]);
            $state['offset']++;
            return;
        }
        if ($bytes[$at] === '"') {
            $state['offset']++;
            if ($token['id'] === null) {
                self::complete_key($input, $state, $source);
            } else {
                self::complete_scalar($index, $state, $source);
            }
            return;
        }
        if (preg_match('/\G[\x20-\x21\x23-\x5B\x5D-\x7F]+/', $bytes, $match, 0, $at) === 1) {
            $length = strlen($match[0]);
            self::string_length($token, $source, $length);
            $state['offset'] += $length;
            return;
        }
        $token['pending'] = $bytes[$at];
        $token['expected'] = self::string_atom_width($bytes[$at], $source);
        $state['offset']++;
    }

    /**
     * Определяет ширину UTF-8 символа либо начало JSON-экранирования.
     *
     * @param string $byte Первый байт последовательности.
     * @param array $source Контракт источника.
     * @return int Минимальное число байтов последовательности.
     */
    private static function string_atom_width(string $byte, array $source): int {
        $value = ord($byte);
        return match (true) {
            $byte === '\\', $value >= 0xc2 && $value <= 0xdf => 2,
            $value >= 0xe0 && $value <= 0xef => 3,
            $value >= 0xf0 && $value <= 0xf4 => 4,
            default => self::invalid($source, 'string'),
        };
    }

    /**
     * Собирает и проверяет один UTF-8 символ либо экранированный символ.
     *
     * @param array $token Состояние строки.
     * @param array $source Контракт источника.
     * @param string $byte Следующий байт последовательности.
     */
    private static function continue_string_atom(array &$token, array $source, string $byte): void {
        $token['pending'] .= $byte;
        $pending = $token['pending'];
        $length = strlen($pending);
        if ($length !== $token['expected']) {
            return;
        }
        if ($pending === '\\u') {
            $token['expected'] = 6;
            return;
        }
        if ($length === 6 && str_starts_with($pending, '\\u') && ctype_xdigit(substr($pending, 2))) {
            $unit = hexdec(substr($pending, 2));
            if ($unit >= 0xd800 && $unit <= 0xdbff) {
                $token['expected'] = 12;
                return;
            }
        }
        $decoded = self::decode('"' . $pending . '"', $source['operation']);
        self::string_length($token, $source, strlen($decoded));
        $token['expected'] = 0;
        $token['pending'] = '';
    }

    /**
     * Учитывает длину декодированного имени свойства.
     *
     * @param array $token Состояние строки.
     * @param array $source Контракт источника.
     * @param int $bytes Добавленные байты UTF-8.
     */
    private static function string_length(array &$token, array $source, int $bytes): void {
        if ($token['id'] === null) {
            $token['decoded'] += $bytes;
            self::limit($source, 'maxkeybytes', $token['decoded']);
        } else if ($source['operation'] === 'buildplan') {
            $token['decoded'] += $bytes;
            self::limit($source, 'maxscalarbytes', $token['decoded']);
        }
    }

    /**
     * Проверяет уникальность имени и запоминает его байтовый интервал.
     *
     * @param resource $input Источник JSON.
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     */
    private static function complete_key($input, array &$state, array $source): void {
        $start = $state['token']['start'];
        $end = $state['offset'];
        $name = self::read_string($input, $start, $end, 'maxkeybytes', $source);
        $frame = &$state['frames'][count($state['frames']) - 1];
        $digest = hash('sha256', $name);
        foreach ($frame['keys'][$digest] ?? [] as [$previousstart, $previousend]) {
            if ($name === self::read_string($input, $previousstart, $previousend, 'maxkeybytes', $source)) {
                self::invalid($source, 'duplicatekey');
            }
        }
        $frame['keys'][$digest][] = [$start, $end];
        $frame['key'] = ['start' => $start, 'end' => $end, 'pointer' => ''];
        if ($source['operation'] === 'buildplan') {
            $frame['key']['name'] = $name;
        }
        $frame['mode'] = 'colon';
        $state['token'] = null;
    }

    /**
     * Применяет очередной переход автомата чисел, сохраняя исходные байты.
     *
     * @param resource $input Источник JSON.
     * @param resource|null $index Индекс урока, если строится.
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     * @param string $byte Следующий байт.
     */
    private static function scan_number($input, $index, array &$state, array $source, string $byte): void {
        $token = &$state['token'];
        $symbol = match (true) {
            $byte >= '1' && $byte <= '9' => 'digit',
            $byte === 'E' => 'e',
            $byte === '+' || $byte === '-' => 'sign',
            default => $byte,
        };
        $next = self::NUMBER[$token['mode']][$symbol] ?? null;
        if ($next !== null) {
            $state['offset']++;
            self::limit($source, 'maxnumberbytes', $state['offset'] - $token['start']);
            $token['mode'] = $next;
            return;
        }
        if (!str_contains(" \t\r\n,]}", $byte)) {
            self::invalid($source, 'number');
        }
        self::complete_number($input, $index, $state, $source);
    }

    /**
     * Завершает число на разделителе либо в EOF.
     *
     * @param resource $input Источник JSON.
     * @param resource|null $index Индекс урока, если строится.
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     */
    private static function complete_number($input, $index, array &$state, array $source): void {
        $token = $state['token'];
        if (!in_array($token['mode'], self::NUMBEREND, true)) {
            self::invalid($source, 'number');
        }
        if ($index === null) {
            $state['numbers'][$token['pointer']] = self::read_at(
                $input,
                $token['start'],
                $state['offset'] - $token['start'],
                $source['operation'],
            );
        }
        self::complete_scalar($index, $state, $source);
    }

    /**
     * Проверяет очередной байт true, false либо null.
     *
     * @param resource|null $index Индекс урока, если строится.
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     * @param string $byte Следующий байт.
     */
    private static function scan_literal($index, array &$state, array $source, string $byte): void {
        $token = $state['token'];
        $at = $state['offset'] - $token['start'];
        if ($byte !== $token['word'][$at]) {
            self::invalid($source, 'literal');
        }
        $state['offset']++;
        if ($at + 1 === strlen($token['word'])) {
            self::complete_scalar($index, $state, $source);
        }
    }

    /**
     * Заполняет конец скалярной лексемы.
     *
     * @param resource|null $index Индекс урока, если строится.
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     */
    private static function complete_scalar($index, array &$state, array $source): void {
        if ($index !== null) {
            self::patch($index, $state['token']['id'], ['end' => $state['offset']], $source);
        }
        $state['token'] = null;
    }

    /**
     * Проверяет конец единственного полного JSON-значения.
     *
     * @param resource $input Источник JSON.
     * @param resource|null $index Индекс урока, если строится.
     * @param array $state Состояние автомата.
     * @param array $source Контракт источника.
     */
    private static function finish($input, $index, array &$state, array $source): void {
        if (($state['token']['kind'] ?? null) === 'number') {
            self::complete_number($input, $index, $state, $source);
        }
        if ($state['token'] !== null || $state['frames'] !== [] || $state['count'] === 0) {
            self::invalid($source, 'eof');
        }
    }

    /**
     * Проверяет происхождение и длину запечатанного документа.
     *
     * @param resource $index Дескриптор индекса.
     * @param array $source Контракт источника.
     * @return array{int,int} Число записей и номер корня.
     */
    private static function sealed($index, array $source): array {
        $size = self::stat_size($index, 'lessonindex');
        $header = self::check_header($index, $source, $size);
        $count = $header['count'];
        if ($count < 1 || $count > $source['profile']['maxtokens']
                || $header['root'] !== 1 || $size !== self::index_size($count)) {
            self::fail('importworkspacemissing', 'lessonindex', 'seal');
        }
        foreach (array_unique([0, $count - 1]) as $id) {
            self::validate_record(self::read_record($index, $id, $source), $id, $count, $source);
        }
        return [$count, 0];
    }

    /**
     * Проверяет основные инварианты закрытой записи перед использованием офсетов.
     *
     * @param array $record Поля записи.
     * @param int $id Идентификатор записи.
     * @param int $count Число записей индекса.
     * @param array $source Контракт источника.
     */
    private static function validate_record(array $record, int $id, int $count, array $source): void {
        $keypresent = $record['keystart'] !== 0;
        $first = self::from_disk($record['firstchild']);
        $next = self::from_disk($record['nextsibling']);
        if (!isset(self::TYPES[$record['type']]) || $record['start'] < 0 || $record['end'] <= $record['start']
                || $record['end'] > $source['size'] || $record['childcount'] < 0 || $record['childcount'] >= $count
                || $keypresent !== ($record['keyend'] !== 0)
                || ($keypresent && ($record['keystart'] < 1 || $record['keyend'] <= $record['keystart']
                    || $record['keyend'] > $record['start'] + 1))
                || ($first === null) !== ($record['childcount'] === 0)
                || ($first !== null && ($first !== $id + 1 || $record['childcount'] > $count - $first || $record['type'] > 2))
                || ($next !== null && ($next <= $id || $next >= $count))
                || ($id === 0 && ($keypresent || $next !== null))) {
            self::fail('importworkspacemissing', 'lessonindex', 'record');
        }
    }

    /**
     * Открывает частичный вывод и отменяет изменения после подтверждённой точки.
     *
     * @param string $part Путь к незапечатанному результату.
     * @param array $source Контракт источника.
     * @param int $outputoffset Длина подтверждённого префикса.
     * @param array $state Разрешённый checkpoint.
     * @return resource Дескриптор частичного индекса.
     */
    private static function open_partial(string $part, array $source, int $outputoffset, array $state) {
        $info = self::local_stat($part, 'lessonindex');
        if ($outputoffset === 0) {
            self::limit($source, 'maxworkbytes', self::HEADER, $source['workspacebase']);
        } else if ($info === false) {
            self::fail('importworkspacemissing', 'lessonindex', 'part');
        }
        $index = self::open($part, $info === false ? 'x+b' : 'r+b', 'lessonindex');
        try {
            $length = self::stat_size($index, 'lessonindex');
            if ($outputoffset > 0) {
                if ($length < $outputoffset) {
                    self::fail('importworkspacemissing', 'lessonindex', 'shortpart');
                }
                self::check_header($index, $source, $length);
                self::restore($index, $source, $state);
            }
            if ($length > $outputoffset && !@ftruncate($index, $outputoffset)) {
                self::fail('importio', 'lessonindex', 'truncate');
            }
            if ($outputoffset === 0) {
                $header = self::MAGIC . $source['identity'] . pack('J3', $source['size'], 0, 0);
                self::write_at($index, 0, $header, 'lessonindex');
            } else {
                self::write_at($index, 48, pack('J2', 0, 0), 'lessonindex');
            }
            return $index;
        } catch (\Throwable $error) {
            fclose($index);
            throw $error;
        }
    }

    /**
     * Восстанавливает все записи, которые могла изменить неподтверждённая порция.
     *
     * @param resource $index Дескриптор индекса.
     * @param array $source Контракт источника.
     * @param array $state Подтверждённое состояние.
     */
    private static function restore($index, array $source, array $state): void {
        $anchors = $state['anchors'];
        $last = $state['count'] - 1;
        if ($last >= 0 && !isset($anchors[$last])) {
            self::read_record($index, $last, $source);
        }
        foreach ($anchors as $id => $expected) {
            $raw = self::read_at($index, self::record_offset($id), self::RECORD, 'lessonindex');
            $actual = self::unpack_record(substr($raw, 0, -4));
            foreach (['type', 'start', 'keystart', 'keyend'] as $field) {
                if ($actual[$field] !== $expected[$field]) {
                    self::fail('importworkspacemissing', 'lessonindex', 'prefix');
                }
            }
            self::write_record($index, $id, $expected, $source);
        }
    }

    /**
     * Читает версию, идентичность источника и размеры заголовка.
     *
     * @param resource $index Дескриптор индекса.
     * @param array $source Контракт источника.
     * @param int $length Фактическая длина индекса.
     * @return array Поля заголовка.
     */
    private static function check_header($index, array $source, int $length): array {
        if ($length < self::HEADER) {
            self::fail('importworkspacemissing', 'lessonindex', 'header');
        }
        $bytes = self::read_at($index, 0, self::HEADER, 'lessonindex');
        $header = unpack('a8magic/a32identity/Jsize/Jcount/Jroot', $bytes);
        if ($header['magic'] !== self::MAGIC || $header['identity'] !== $source['identity']
                || $header['size'] !== $source['size']) {
            self::fail('importworkspacemissing', 'lessonindex', 'header');
        }
        return $header;
    }

    /**
     * Проверяет все записи индекса перед seal, включая неизменяемые префиксы ранних порций.
     *
     * @param resource $index Дескриптор незапечатанного индекса.
     * @param int $count Число записей.
     * @param array $source Контракт источника.
     * @param int $deadline Монотонная граница работы.
     */
    private static function verify_records($index, int $count, array $source, int $deadline): void {
        $perblock = intdiv(self::BLOCK, self::RECORD);
        for ($first = 0; $first < $count; $first += $perblock) {
            self::check_deadline($deadline);
            $records = min($perblock, $count - $first);
            $bytes = self::read_at($index, self::record_offset($first), $records * self::RECORD, 'lessonindex');
            for ($n = 0; $n < $records; $n++) {
                $at = $n * self::RECORD;
                $fields = substr($bytes, $at, self::RECORD - 4);
                if (substr($bytes, $at + self::RECORD - 4, 4) !== self::record_checksum($first + $n, $fields, $source)) {
                    self::fail('importworkspacemissing', 'lessonindex', 'checksum');
                }
            }
        }
    }

    /**
     * Возвращает смещение записи по порядковому идентификатору.
     *
     * @param int $id Идентификатор записи.
     * @return int Байтовое смещение.
     */
    private static function record_offset(int $id): int {
        return self::index_size($id);
    }

    /**
     * Возвращает размер индекса с заданным числом записей.
     *
     * @param int $count Число записей.
     * @return int Байтовый размер.
     */
    private static function index_size(int $count): int {
        if ($count < 0 || $count > intdiv(PHP_INT_MAX - self::HEADER, self::RECORD)) {
            self::fail('importworkspacemissing', 'lessonindex', 'indexsize');
        }
        return self::HEADER + $count * self::RECORD;
    }

    /**
     * Декодирует nullable смещение или ссылку с диска.
     *
     * @param int $value Дисковое значение.
     * @return ?int Смещение или порядковый идентификатор.
     */
    private static function from_disk(int $value): ?int {
        return $value === 0 ? null : $value - 1;
    }

    /**
     * Возвращает поля записи без контрольной суммы.
     *
     * @param string $raw Фиксированный блок полей.
     * @return array<string,int> Дисковые значения полей.
     */
    private static function unpack_record(string $raw): array {
        return unpack('Jtype/Jstart/Jend/Jkeystart/Jkeyend/Jfirstchild/Jnextsibling/Jchildcount', $raw);
    }

    /**
     * Читает и проверяет одну запись.
     *
     * @param resource $index Дескриптор индекса.
     * @param int $id Идентификатор записи.
     * @param array $source Контракт источника.
     * @return array<string,int> Дисковые значения.
     */
    private static function read_record($index, int $id, array $source): array {
        $raw = self::read_at($index, self::record_offset($id), self::RECORD, 'lessonindex');
        $fields = substr($raw, 0, -4);
        if (substr($raw, -4) !== self::record_checksum($id, $fields, $source)) {
            self::fail('importworkspacemissing', 'lessonindex', 'checksum');
        }
        return self::unpack_record($fields);
    }

    /**
     * Привязывает контрольную сумму записи к исходному файлу и её позиции.
     *
     * @param int $id Идентификатор записи.
     * @param string $fields Фиксированный блок полей.
     * @param array $source Контракт источника.
     * @return string Двоичная контрольная сумма.
     */
    private static function record_checksum(int $id, string $fields, array $source): string {
        return hash('crc32c', $source['identity'] . pack('J', $id) . $fields, true);
    }

    /**
     * Записывает одну запись с контрольной суммой.
     *
     * @param resource $index Дескриптор индекса.
     * @param int $id Идентификатор записи.
     * @param array<string,int> $record Дисковые значения.
     * @param array $source Контракт источника.
     */
    private static function write_record($index, int $id, array $record, array $source): void {
        $fields = pack('J8', ...array_values($record));
        self::write_at($index, self::record_offset($id), $fields . self::record_checksum($id, $fields, $source), 'lessonindex');
    }

    /**
     * Меняет поля выделенной ранее записи.
     *
     * @param resource $index Дескриптор индекса.
     * @param int $id Идентификатор записи.
     * @param array<string,int> $changes Изменяемые поля.
     * @param array $source Контракт источника.
     */
    private static function patch($index, int $id, array $changes, array $source): void {
        $record = self::read_record($index, $id, $source);
        self::write_record($index, $id, array_replace($record, $changes), $source);
    }

    /**
     * Разрешает только sidecar, указанный подтверждённой порцией.
     *
     * @param array $source Контракт источника.
     * @param array $cursor Входная точка.
     * @return array Подтверждённое состояние автомата.
     */
    private static function load_state(array $source, array $cursor): array {
        $pieceid = $cursor['snapshotpieceid'];
        if ($pieceid === null && $cursor['inputoffset'] === 0 && $cursor['outputoffset'] === 0 && $cursor['cursorstate'] === null) {
            return self::initial_state();
        }
        if (!is_int($pieceid) || $pieceid <= 0 || $cursor['cursorstate'] !== 'token' || $cursor['outputoffset'] < self::HEADER
                || $cursor['inputoffset'] < 0 || $cursor['inputoffset'] > $source['size']) {
            self::fail('importworkspacemissing', 'lessonindex', 'checkpoint');
        }
        $path = rtrim($source['workdir'], '/') . '/checkpoint/' . $pieceid . '.json';
        $count = intdiv($cursor['outputoffset'] - self::HEADER, self::RECORD);
        $saved = self::read_snapshot($path, $source, $pieceid, $count);
        $state = $saved['state'];
        if ($saved['inputoffset'] !== $cursor['inputoffset'] || $saved['outputoffset'] !== $cursor['outputoffset']) {
            self::fail('importworkspacemissing', 'lessonindex', 'checkpoint');
        }
        if (isset($state['token']['pending'])) {
            $pending = $state['token']['pending'];
            if ($pending !== '' && (strlen($pending) > 24 || strlen($pending) % 2 !== 0 || !ctype_xdigit($pending))) {
                self::fail('importworkspacemissing', 'lessonindex', 'checkpoint');
            }
            $state['token']['pending'] = hex2bin($pending);
        }
        return $state;
    }

    /**
     * Читает ограниченный по размеру снимок и проверяет его владельца и выходные офсеты.
     *
     * @param string $path Канонический путь снимка.
     * @param array $source Контракт источника.
     * @param int $pieceid Порция, владеющая снимком.
     * @param int $maxcount Наибольшее число записей в снимке.
     * @return array Проверенный снимок.
     */
    private static function read_snapshot(string $path, array $source, int $pieceid, int $maxcount): array {
        $stream = self::open($path, 'rb', 'lessonindex');
        try {
            $length = self::stat_size($stream, 'lessonindex');
            $frames = min($maxcount, $source['profile']['maxdepth'] ?? $maxcount);
            // Снимок хранит хеши и интервалы ключей, кадры и образы изменяемых записей.
            $upper = 2048 + min($maxcount, intdiv(PHP_INT_MAX - 2048, 1024)) * 160
                + min($frames, intdiv(PHP_INT_MAX - 2048, 1024)) * 800;
            if ($length < 2 || $length > min($upper, $source['profile']['maxworkbytes'] ?? PHP_INT_MAX)) {
                self::fail('importworkspacemissing', 'lessonindex', 'checkpoint');
            }
            $raw = self::read_at($stream, 0, $length, 'lessonindex');
        } finally {
            fclose($stream);
        }
        return self::decode_snapshot($raw, $source, $pieceid, $maxcount);
    }

    /**
     * Сверяет контрольную сумму, происхождение и согласованность полей снимка.
     *
     * @param string $raw Сериализованный снимок.
     * @param array $source Контракт источника.
     * @param int $pieceid Порция, владеющая снимком.
     * @param int $maxcount Наибольшее число записей в снимке.
     * @return array Проверенный снимок.
     */
    private static function decode_snapshot(string $raw, array $source, int $pieceid, int $maxcount): array {
        $saved = json_decode($raw, true, 32);
        if (!is_array($saved) || !is_string($saved['checksum'] ?? null)) {
            self::fail('importworkspacemissing', 'lessonindex', 'checkpoint');
        }
        $checksum = $saved['checksum'];
        unset($saved['checksum']);
        if ($checksum !== hash('sha256', json_encode($saved, JSON_THROW_ON_ERROR))
                || ($saved['version'] ?? null) !== 1 || ($saved['phase'] ?? null) !== 'lessonindex'
                || ($saved['identity'] ?? null) !== bin2hex($source['identity'])
                || ($saved['importid'] ?? null) !== $source['importid'] || ($saved['lesson'] ?? null) !== $source['lesson']
                || ($saved['pieceid'] ?? null) !== $pieceid || ($saved['cursorstate'] ?? null) !== 'token') {
            self::fail('importworkspacemissing', 'lessonindex', 'checkpoint');
        }
        $inputoffset = $saved['inputoffset'] ?? null;
        $count = $saved['state']['count'] ?? null;
        if (!is_int($inputoffset) || $inputoffset < 0 || $inputoffset > $source['size']
                || ($saved['state']['offset'] ?? null) !== $inputoffset
                || !is_int($count) || $count > min($maxcount, $source['profile']['maxtokens'])
                || self::index_size($count) !== ($saved['outputoffset'] ?? null)) {
            self::fail('importworkspacemissing', 'lessonindex', 'checkpoint');
        }
        return $saved;
    }

    /**
     * Освобождает место для повтора только в пределах активной порции под job lock.
     *
     * @param string $path Канонический путь снимка активной порции.
     * @param array $source Контракт источника.
     * @param array $cursor Подтверждённая точка.
     * @param int $count Число подтверждённых записей индекса.
     * @param int $pieceid Идентификатор активной порции.
     */
    private static function discard_unconfirmed(string $path, array $source, array $cursor, int $count, int $pieceid): void {
        // B выделяет ID порции после фиксации её предшественницы.
        if ($cursor['snapshotpieceid'] !== null && $pieceid <= $cursor['snapshotpieceid']) {
            self::fail('importworkspacemissing', 'lessonindex', 'checkpoint');
        }
        $part = $path . '.part';
        $partial = self::local_stat($part, 'lessonindex');
        $final = self::local_stat($path, 'lessonindex');
        if ($final !== false) {
            $profile = $source['profile'];
            $maxbytes = min($profile['maxsliceinputbytes'], $source['size'] - $cursor['inputoffset']);
            $maxcount = $count + min($maxbytes, $profile['maxslicerecords'] ?? PHP_INT_MAX, PHP_INT_MAX - $count);
            $saved = self::read_snapshot($path, $source, $pieceid, $maxcount);
            if ($saved['inputoffset'] <= $cursor['inputoffset'] || $saved['inputoffset'] >= $source['size']
                    || $saved['inputoffset'] - $cursor['inputoffset'] > $maxbytes
                    || $saved['outputoffset'] < $cursor['outputoffset']) {
                self::fail('importworkspacemissing', 'lessonindex', 'checkpoint');
            }
        }
        if (($partial !== false && !@unlink($part)) || ($final !== false && !@unlink($path))) {
            self::fail('importio', 'lessonindex', 'unlink');
        }
    }

    /**
     * Собирает точные образы записей, которые может изменить следующая порция.
     *
     * @param resource $index Дескриптор частичного индекса.
     * @param array $state Состояние после лексического шага.
     * @param array $source Контракт источника.
     * @return array<int,array<string,int>> Образы изменяемых записей.
     */
    private static function anchors($index, array $state, array $source): array {
        $ids = [];
        foreach ($state['frames'] as $frame) {
            $ids[$frame['id']] = true;
            if ($frame['last'] !== null) {
                $ids[$frame['last']] = true;
            }
        }
        if (isset($state['token']['id'])) {
            $ids[$state['token']['id']] = true;
        }
        $records = [];
        foreach ($ids as $id => $unused) {
            $records[$id] = self::read_record($index, $id, $source);
        }
        return $records;
    }

    /**
     * Синхронизирует и атомарно размещает снимок порции.
     *
     * @param string $final Канонический путь снимка порции.
     * @param array $source Контракт источника.
     * @param array $result Поля контрольной точки.
     * @param array $state Лексическое состояние и образы изменяемых записей.
     * @param int $pieceid Идентификатор порции.
     */
    private static function save_state(string $final, array $source, array $result, array $state, int $pieceid): void {
        if (isset($state['token']['pending'])) {
            $state['token']['pending'] = bin2hex($state['token']['pending']);
        }
        $saved = [
            'version' => 1,
            'phase' => 'lessonindex',
            'identity' => bin2hex($source['identity']),
            'importid' => $source['importid'],
            'lesson' => $source['lesson'],
            'pieceid' => $pieceid,
            'inputoffset' => $result['inputoffset'],
            'outputoffset' => $result['outputoffset'],
            'cursorstate' => 'token',
            'state' => $state,
        ];
        $saved['checksum'] = hash('sha256', json_encode($saved, JSON_THROW_ON_ERROR));
        $bytes = json_encode($saved, JSON_THROW_ON_ERROR);
        $part = $final . '.part';
        self::limit($source, 'maxworkbytes', strlen($bytes), $source['workspacebase'] + $result['outputoffset']);
        $stream = self::open($part, 'x+b', 'lessonindex');
        try {
            self::write_at($stream, 0, $bytes, 'lessonindex');
            self::sync($stream, 'lessonindex');
        } finally {
            fclose($stream);
        }
        self::rename($part, $final);
    }

    /**
     * Получает идентичность открытого неизменяемого исходного файла.
     *
     * @param resource $input Открытый JSON.
     * @param string $path Путь к нему.
     * @param array $profile Пределы.
     * @param string $operation Фаза импорта.
     * @return array Контракт источника.
     */
    private static function source($input, string $path, array $profile, string $operation): array {
        $stat = fstat($input);
        if ($stat === false) {
            self::fail('importio', $operation, 'stat');
        }
        $layout = $operation === 'buildplan'
            ? ['workdir' => workspace_path::parent($path, $operation), 'managed' => false, 'lesson' => basename($path)]
            : workspace_path::lesson($path, $operation);
        $source = $layout + [
            'path' => $path, 'size' => $stat['size'], 'profile' => $profile, 'operation' => $operation,
            'importid' => basename($layout['workdir']),
            'identity' => hash(
                'sha256',
                $path . "\0" . pack('J5', $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']),
                true,
            ),
        ];
        self::limit($source, $operation === 'buildplan' ? 'maxmanifestbytes' : 'maxentrybytes', $stat['size']);
        return $source;
    }

    /**
     * Подсчитывает существующий spool перед ростом частичного индекса или sidecar.
     *
     * @param array $source Контракт источника.
     * @param string $part Путь изменяемого индекса, учитываемого отдельно.
     * @return int Байты остальных файлов.
     */
    private static function workspace_base(array $source, string $part): int {
        if (!isset($source['profile']['maxworkbytes'])) {
            return 0;
        }
        if (!$source['managed']) {
            return $source['size'] + self::directory_bytes($source, rtrim($source['workdir'], '/') . '/checkpoint', $part, 0);
        }
        return self::directory_bytes($source, $source['workdir'], $part, 2);
    }

    /**
     * Считает файлы внутри установленной рабочей вложенности.
     *
     * @param array $source Контракт источника.
     * @param string $directory Каталог задания.
     * @param string $excluded Изменяемый индекс.
     * @param int $depth Оставшаяся глубина.
     * @return int Сумма размеров файлов.
     */
    private static function directory_bytes(array $source, string $directory, string $excluded, int $depth): int {
        if (workspace_path::directory($directory, 'lessonindex') === null) {
            return 0;
        }
        $handle = @opendir($directory);
        if ($handle === false) {
            self::fail('importio', 'lessonindex', 'directory');
        }
        $total = 0;
        try {
            while (($name = readdir($handle)) !== false) {
                if ($name === '.' || $name === '..' || rtrim($directory, '/') . '/' . $name === $excluded) {
                    continue;
                }
                $path = rtrim($directory, '/') . '/' . $name;
                $stat = workspace_path::entry($path, 'lessonindex');
                if ($stat === null) {
                    self::fail('importio', 'lessonindex', 'stat');
                }
                $type = $stat['mode'] & 0170000;
                if ($type === 0040000 && $depth > 0) {
                    $bytes = self::directory_bytes($source, $path, $excluded, $depth - 1);
                } else if ($type === 0100000) {
                    $bytes = $stat['size'];
                } else {
                    self::fail('importworkspacemissing', 'lessonindex', 'directory');
                }
                self::limit($source, 'maxworkbytes', $bytes, $total);
                $total += $bytes;
            }
        } finally {
            closedir($handle);
        }
        return $total;
    }

    /**
     * Читает ограниченный строковый интервал и декодирует его.
     *
     * @param resource $input Источник JSON.
     * @param int $start Начало с открывающей кавычкой.
     * @param int $end Правая граница после закрывающей кавычки.
     * @param string $bound Ключ профильного ограничения длины.
     * @param array $source Контракт источника.
     * @return string Декодированная строка.
     */
    private static function read_string($input, int $start, int $end, string $bound, array $source): string {
        // Один декодированный байт может занимать шесть исходных байтов.
        $length = $end - $start;
        if ($length < 2) {
            self::fail('importworkspacemissing', $source['operation'], 'span');
        }
        self::limit($source, $bound, intdiv($length + 3, 6));
        $decoded = self::decode(self::read_at($input, $start, $length, $source['operation']), $source['operation']);
        if (!is_string($decoded)) {
            self::fail('importworkspacemissing', $source['operation'], 'span');
        }
        self::limit($source, $bound, strlen($decoded));
        return $decoded;
    }

    /**
     * Декодирует проверяемую ограниченную лексему или манифест.
     *
     * @param string $raw UTF-8 JSON.
     * @param string $operation Фаза импорта.
     * @param int $depth Максимальная глубина PHP-декодера.
     * @return mixed Значение JSON.
     */
    private static function decode(string $raw, string $operation, int $depth = 2): mixed {
        try {
            return json_decode($raw, false, $depth, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            self::fail('jsoninvalid', $operation, 'syntax');
        }
    }

    /**
     * Проверяет тип существующего конечного компонента пути.
     *
     * @param string $path Путь внутри подтверждённого spool.
     * @param string $operation Фаза импорта.
     * @return array|false Статус обычного файла либо его отсутствие.
     */
    private static function local_stat(string $path, string $operation): array|false {
        return workspace_path::file($path, $operation);
    }

    /**
     * Открывает ожидаемый обычный локальный файл.
     *
     * @param string $path Путь артефакта.
     * @param string $mode Режим открытия.
     * @param string $operation Фаза импорта.
     * @return resource Открытый дескриптор.
     */
    private static function open(string $path, string $mode, string $operation) {
        return workspace_path::open($path, $mode, $operation);
    }

    /**
     * Возвращает длину по открытому дескриптору.
     *
     * @param resource $stream Дескриптор файла.
     * @param string $operation Фаза импорта.
     * @return int Размер в байтах.
     */
    private static function stat_size($stream, string $operation): int {
        $stat = fstat($stream);
        if ($stat === false) {
            self::fail('importio', $operation, 'stat');
        }
        return $stat['size'];
    }

    /**
     * Читает ровно заданный диапазон.
     *
     * @param resource $stream Дескриптор файла.
     * @param int $offset Начальный байт.
     * @param int $length Число байтов.
     * @param string $operation Фаза импорта.
     * @return string Прочитанный диапазон.
     */
    private static function read_at($stream, int $offset, int $length, string $operation): string {
        if (@fseek($stream, $offset) !== 0) {
            self::fail('importio', $operation, 'seek');
        }
        $bytes = '';
        while (strlen($bytes) < $length) {
            $chunk = @fread($stream, $length - strlen($bytes));
            if ($chunk === false) {
                self::fail('importio', $operation, 'read');
            }
            if ($chunk === '') {
                self::fail('importworkspacemissing', $operation, 'shortread');
            }
            $bytes .= $chunk;
        }
        return $bytes;
    }

    /**
     * Записывает весь буфер в указанную позицию.
     *
     * @param resource $stream Дескриптор файла.
     * @param int $offset Начальный байт.
     * @param string $bytes Записываемые байты.
     * @param string $operation Фаза импорта.
     */
    private static function write_at($stream, int $offset, string $bytes, string $operation): void {
        if (@fseek($stream, $offset) !== 0) {
            self::fail('importio', $operation, 'seek');
        }
        if (@fwrite($stream, $bytes) !== strlen($bytes)) {
            self::fail('importio', $operation, 'write');
        }
    }

    /**
     * Подтверждает запись буферов до закрытия дескриптора.
     *
     * @param resource $stream Дескриптор выходного файла.
     * @param string $operation Фаза импорта.
     */
    private static function sync($stream, string $operation): void {
        if (!@fflush($stream) || !@fsync($stream)) {
            self::fail('importio', $operation, 'sync');
        }
    }

    /**
     * Атомарно размещает синхронизированный результат.
     *
     * @param string $from Временное имя.
     * @param string $to Каноническое имя.
     */
    private static function rename(string $from, string $to): void {
        if (self::local_stat($from, 'lessonindex') === false) {
            self::fail('importworkspacemissing', 'lessonindex', 'seal');
        }
        self::local_stat($to, 'lessonindex');
        if (!@rename($from, $to)) {
            self::fail('importio', 'lessonindex', 'rename');
        }
    }

    /**
     * Проверяет операции, полностью допущенные к выполнению.
     *
     * @param int $deadline Монотонная граница работы.
     * @param string $operation Фаза импорта.
     */
    private static function check_deadline(int $deadline, string $operation = 'lessonindex'): void {
        if (hrtime(true) >= $deadline) {
            self::fail('importprofilelimit', $operation, 'budget');
        }
    }

    /**
     * Проверяет профильный предел без переполнения сложения.
     *
     * @param array $source Контракт источника.
     * @param string $name Имя профильного предела.
     * @param int $size Проверяемое добавление.
     * @param int $base Уже учтённый объём.
     */
    private static function limit(array $source, string $name, int $size, int $base = 0): void {
        $limit = $source['profile'][$name] ?? PHP_INT_MAX;
        if ($base > $limit || $size > $limit - $base) {
            self::fail('importprofilelimit', $source['operation'], $name, $limit);
        }
    }

    /**
     * Сообщает о синтаксической ошибке без вывода пользовательской лексемы.
     *
     * @param array $source Контракт источника.
     * @param string $reason Машинная причина.
     */
    private static function invalid(array $source, string $reason): never {
        self::fail('jsoninvalid', $source['operation'], $reason);
    }

    /**
     * Передаёт безопасный локализуемый диагноз импорта.
     *
     * @param string $code Ключ сообщения.
     * @param string $operation Фаза импорта.
     * @param string $reason Машинная причина.
     * @param ?int $limit Сработавший бюджет или размерный предел.
     */
    private static function fail(string $code, string $operation, string $reason, ?int $limit = null): never {
        $params = (object) [
            'operation' => $operation,
            'reason' => $reason,
            'limit' => $limit,
            'entryname' => $operation === 'buildplan' ? 'manifest.json' : null,
        ];
        throw new \moodle_exception($code, 'mod_smoothlingua', '', $params);
    }
}
