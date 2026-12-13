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

use mod_smoothlingua\local\content\identity;

/**
 * Проверяет манифест пакета и формирует упорядоченный план импорта.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class manifest_reader {
    /** @var string Имя запечатанного плана в каталоге задания. */
    private const string PLAN = 'manifest-plan.ndjson';

    /** @var string Допустимое имя JSON урока в корне ZIP. */
    private const string LESSON_NAME = '/\Al(?:00[1-9]|0[1-9][0-9]|[1-9][0-9]{2,})\.json\z/';

    /** @var int Верхний размер строки каталога package_reader с переводом строки. */
    private const int CATALOG_LINE_BYTES = 512;

    /** @var int Маска типа файла в Unix mode. */
    private const int FILE_TYPE = 0170000;

    /** @var int Обычный файл. */
    private const int REGULAR_FILE = 0100000;

    /** @var int Каталог. */
    private const int DIRECTORY = 0040000;

    /** @var string Байты, которые требуют экранирования в выбранном формате JSON. */
    private const string JSON_ESCAPABLE = "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
        . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F";

    /**
     * Принимает валидатор и неизменяемые пределы задания.
     *
     * @param schema_validator $validator Валидатор исходной схемы.
     * @param array $profile Пределы манифеста, плана и рабочей области.
     */
    public function __construct(private readonly schema_validator $validator, private readonly array $profile) {
    }

    /**
     * Создаёт атомарный план или проверяет уже запечатанный результат.
     *
     * @param string $manifestpath Путь к проверенной копии manifest.json.
     * @param string $indexpath Путь к запечатанному каталогу ZIP того же задания.
     * @param int $deadline Абсолютный монотонный дедлайн.
     * @return bool true для проверенного seal, false для отсрочки до начала работы.
     * @throws \moodle_exception при дефекте пакета, рабочей области или лимита.
     */
    public function build_plan(string $manifestpath, string $indexpath, int $deadline): bool {
        $operation = 'buildplan';
        if (!$this->admit($operation, $deadline)) {
            return false;
        }
        $workdir = $this->local_directory($manifestpath, $operation);
        if ($workdir !== $this->local_directory($indexpath, $operation)) {
            $this->fail('importworkspacemissing', $operation, 'catalogdirectory');
        }
        $names = $this->catalog_names($indexpath, $deadline);
        $manifest = json_document::decode_manifest($manifestpath, $this->profile);
        $this->check_deadline($operation, $deadline);
        $this->validator->validate_manifest($manifest['document'], $manifest['numbers']);
        $this->check_deadline($operation, $deadline);

        $plan = $workdir . '/' . self::PLAN;
        $records = $this->plan_records($manifest['document']->course, $manifest['numbers'], $names);
        $this->seal_plan($plan, $records, $deadline);
        return true;
    }

    /**
     * Читает группу полных записей с подтверждённого байтового офсета.
     *
     * @param string $planpath Путь к запечатанному плану задания.
     * @param int $offset Байтовый офсет следующей строки.
     * @param int $deadline Абсолютный монотонный дедлайн.
     * @return array{offset:int,done:bool,status:'advanced'|'deferred'|'done',records:list<array>}
     *     Следующая позиция и записи course, scope и lesson с полями плана.
     * @throws \moodle_exception при утрате подтверждённого плана, ошибке чтения или лимите.
     */
    public function read_plan(string $planpath, int $offset, int $deadline): array {
        $operation = 'manifest';
        if (!$this->admit($operation, $deadline)) {
            return ['offset' => $offset, 'done' => false, 'status' => 'deferred', 'records' => []];
        }
        $this->local_directory($planpath, $operation);
        $input = $this->open_file($planpath, $operation);
        try {
            $size = $this->file_size($input, $operation);
            $planlimit = $this->limit('maxplanbytes', $operation);
            if ($size > $planlimit) {
                $this->fail('importprofilelimit', $operation, 'maxplanbytes', limit: $planlimit);
            }
            $this->seek_plan($input, $offset, $size);
            $this->check_deadline($operation, $deadline);
            return $this->read_plan_slice($input, $offset, $size, $deadline);
        } finally {
            fclose($input);
        }
    }

    /**
     * Сравнивает положительные десятичные веса произвольной точности.
     *
     * @param string|null $left Исходный вес, null для урока без веса.
     * @param string|null $right Исходный вес, null для урока без веса.
     * @return int Знак сравнения. Отсутствующий вес следует после числового.
     */
    public static function compare_orders(?string $left, ?string $right): int {
        if ($left === null || $right === null) {
            return ($left === null) <=> ($right === null);
        }
        $left = ltrim($left, '0');
        $right = ltrim($right, '0');
        $length = strlen($left) <=> strlen($right);
        return $length !== 0 ? $length : (strcmp($left, $right) <=> 0);
    }

    /**
     * Читает имена в границах числа и размера записей сформированного каталога ZIP.
     *
     * @param string $path Путь к каталогу.
     * @param int $deadline Дедлайн построения.
     * @return array<string, true> Множество имён уроков по точным байтам.
     */
    private function catalog_names(string $path, int $deadline): array {
        $operation = 'buildplan';
        $maximum = $this->limit('maxentries', $operation);
        $input = $this->open_file($path, $operation);
        $names = [];
        try {
            $size = $this->file_size($input, $operation);
            $index = 0;
            $offset = 0;
            while ($offset < $size) {
                $this->check_deadline($operation, $deadline);
                if ($index >= $maximum) {
                    $this->fail('importprofilelimit', $operation, 'maxentries', limit: $maximum);
                }
                $line = $this->read_line($input, self::CATALOG_LINE_BYTES, $operation);
                if (!str_ends_with($line, "\n")) {
                    $this->fail('importworkspacemissing', $operation, 'catalogline');
                }
                $offset += strlen($line);
                $name = $this->catalog_name($line, $index++);
                if (isset($names[$name])) {
                    $this->fail('importworkspacemissing', $operation, 'catalogduplicate', $name);
                }
                $names[$name] = true;
            }
        } finally {
            fclose($input);
        }
        if (!isset($names['manifest.json'])) {
            $this->fail('zipentrymissing', $operation, 'entrymissing');
        }
        unset($names['manifest.json']);
        return $names;
    }

    /**
     * Проверяет одну служебную запись каталога и возвращает точное имя ZIP.
     *
     * @param string $line Строка каталога с переводом строки.
     * @param int $index Ожидаемый физический индекс записи.
     * @return string Проверенное имя записи.
     */
    private function catalog_name(string $line, int $index): string {
        $entry = json_decode($line, true, 2);
        if (!is_array($entry) || array_keys($entry) !== ['index', 'name', 'size', 'comp_size', 'crc', 'comp_method'] ||
                $entry['index'] !== $index || !is_string($entry['name']) ||
                ($entry['name'] !== 'manifest.json' && !$this->is_lesson_name($entry['name']))) {
            $this->fail('importworkspacemissing', 'buildplan', 'catalogline');
        }
        foreach (['size', 'comp_size', 'crc', 'comp_method'] as $field) {
            if (!is_int($entry[$field]) || $entry[$field] < 0) {
                $this->fail('importworkspacemissing', 'buildplan', 'catalogline', $entry['name']);
            }
        }
        if ($entry['crc'] > 0xffffffff || $entry['comp_method'] > 0xffff) {
            $this->fail('importworkspacemissing', 'buildplan', 'catalogline', $entry['name']);
        }
        return $entry['name'];
    }

    /**
     * Формирует записи в порядке дерева, проверяя точное покрытие каталога.
     *
     * @param \stdClass $course Валидированный объект course.
     * @param array<string,string> $numbers Числовые лексемы по JSON Pointer.
     * @param array<string,true> $names Имена уроков в каталоге ZIP.
     * @return \Generator<int,array> Записи курса, мест и уроков.
     */
    private function plan_records(\stdClass $course, array $numbers, array $names): \Generator {
        $isunit = isset($course->unit);
        $root = $isunit ? $course->unit : $course;
        $pointer = $isunit ? '/course/unit' : '/course';
        $ids = [];
        $entries = [];
        yield ['kind' => 'course', 'coursetitle' => $course->title];
        yield [
            'kind' => 'scope', 'scopekind' => $isunit ? 'unit' : 'root', 'title' => $isunit ? $root->title : null,
            'sortindex' => 0, 'parentsortindex' => null,
        ];
        yield from $this->lesson_records($root->lessons, 0, $pointer . '/lessons', $numbers, $names, $ids, $entries);
        foreach ($root->sections as $index => $section) {
            $scopeindex = $index + 1;
            yield [
                'kind' => 'scope', 'scopekind' => 'section', 'title' => $section->title,
                'sortindex' => $scopeindex, 'parentsortindex' => 0,
            ];
            $lessons = "$pointer/sections/$index/lessons";
            yield from $this->lesson_records($section->lessons, $scopeindex, $lessons, $numbers, $names, $ids, $entries);
        }
        $extra = array_key_first(array_diff_key($names, $entries));
        if ($extra !== null) {
            $this->fail('zipentryunexpected', 'buildplan', 'entryunexpected', $extra);
        }
    }

    /**
     * Формирует записи одного места и сверяет вес, имя файла и ID каждого урока.
     *
     * @param list<\stdClass> $lessons Уроки места по порядку манифеста.
     * @param int $scopeindex Индекс места в плане.
     * @param string $pointer Указатель JSON на массив уроков.
     * @param array<string,string> $numbers Числовые лексемы.
     * @param array<string,true> $names Имена из ZIP.
     * @param array<string,string> $ids Встреченные исходные ID по глобальному ключу.
     * @param array<string,true> $entries Встреченные имена уроков.
     * @return \Generator<int,array> Записи уроков.
     */
    private function lesson_records(
        array $lessons,
        int $scopeindex,
        string $pointer,
        array $numbers,
        array $names,
        array &$ids,
        array &$entries,
    ): \Generator {
        $previous = null;
        foreach ($lessons as $index => $lesson) {
            $item = "$pointer/$index";
            $name = $lesson->fileName;
            if (!$this->is_lesson_name($name)) {
                $this->fail('zipentryname', 'buildplan', 'entryname', pointer: "$item/fileName");
            }
            if (isset($entries[$name])) {
                $this->fail('zipentryduplicate', 'buildplan', 'manifestfileduplicate', $name, pointer: "$item/fileName");
            }
            if (!isset($names[$name])) {
                $this->fail('zipentrymissing', 'buildplan', 'entrymissing', $name, pointer: "$item/fileName");
            }
            if ($index > 0 && self::compare_orders($previous, $lesson->order) >= 0) {
                $this->fail('manifestorder', 'buildplan', 'order', $name, pointer: "$item/order");
            }
            $previous = $lesson->order;
            $entries[$name] = true;
            $sourcekey = $this->unique_lesson_key($lesson->id, $ids, $name, "$item/id");
            yield [
                'kind' => 'lesson', 'scopesortindex' => $scopeindex, 'sortindex' => $index,
                'sourceid' => $lesson->id, 'sourcekey' => $sourcekey, 'entryname' => $name,
                'version' => $this->plan_integer($numbers["$item/version"], $name, "$item/version"),
                'ordertext' => $lesson->order, 'title' => $lesson->title, 'subtitle' => $lesson->subtitle,
                'linecount' => $this->plan_integer($numbers["$item/lineCount"], $name, "$item/lineCount"),
                'sourcecreatedat' => $lesson->createdAt,
            ];
        }
    }

    /**
     * Регистрирует ID и различает равенство folded строк и коллизию ключей.
     *
     * @param string $sourceid Исходный ID урока.
     * @param array<string,string> $ids Встреченные исходные ID по ключу.
     * @param string $name Проверенное имя записи ZIP.
     * @param string $pointer Указатель JSON на ID.
     * @return string Глобальный ключ урока.
     */
    private function unique_lesson_key(string $sourceid, array &$ids, string $name, string $pointer): string {
        $key = identity::lesson_key($sourceid);
        if (isset($ids[$key])) {
            $same = identity::fold_lesson_id($ids[$key]) === identity::fold_lesson_id($sourceid);
            $code = $same ? 'duplicateid' : 'identitycollision';
            $this->fail($code, 'buildplan', $code, $name, pointer: $pointer);
        }
        $ids[$key] = $sourceid;
        return $key;
    }

    /**
     * Приводит целое, уже проверенное схемой, к диапазону PHP и XMLDB BIGINT.
     *
     * @param string $lexeme Точное исходное число, целое и неотрицательное.
     * @param string $name Проверенное имя записи ZIP.
     * @param string $pointer Указатель JSON на число.
     * @return int Точное значение метаданных.
     */
    private function plan_integer(string $lexeme, string $name, string $pointer): int {
        preg_match('/\A-?([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?\z/', $lexeme, $parts);
        $fraction = $parts[2] ?? '';
        $digits = ltrim($parts[1] . $fraction, '0');
        if ($digits === '') {
            return 0;
        }
        $rawexponent = $parts[3] ?? '0';
        $exponent = ltrim($rawexponent, '+-0');
        $coefficient = rtrim($digits, '0');
        $bound = (string) PHP_INT_MAX;
        // Показатель больше длины лексемы и предела может означать лишь переполнение или дробь.
        $exponentbound = (string) (strlen($lexeme) + strlen($bound));
        if (self::compare_orders($exponent, $exponentbound) > 0) {
            $this->fail('importprofilelimit', 'buildplan', 'integerrange', $name, PHP_INT_MAX, $pointer);
        }
        $signed = $rawexponent[0] === '-' ? -(int) $exponent : (int) $exponent;
        $scale = $signed - strlen($fraction) + strlen($digits) - strlen($coefficient);
        if ($scale < 0 || $scale > strlen($bound) - strlen($coefficient)) {
            $this->fail('importprofilelimit', 'buildplan', 'integerrange', $name, PHP_INT_MAX, $pointer);
        }
        $value = $coefficient . str_repeat('0', $scale);
        if (self::compare_orders($value, $bound) > 0) {
            $this->fail('importprofilelimit', 'buildplan', 'integerrange', $name, PHP_INT_MAX, $pointer);
        }
        return (int) $value;
    }

    /**
     * Записывает и атомарно запечатывает план либо побайтно проверяет прежний seal.
     *
     * @param string $path Канонический путь плана.
     * @param iterable<array> $records Ожидаемые последовательно сформированные строки.
     * @param int $deadline Дедлайн построения.
     */
    private function seal_plan(string $path, iterable $records, int $deadline): void {
        $operation = 'buildplan';
        $sealed = $this->file_stat($path, $operation) !== false;
        $part = $path . '.part';
        $capacity = $sealed ? null : $this->work_capacity($part, $deadline);
        $stream = $this->open_file($sealed ? $path : $part, $operation, !$sealed);
        try {
            $length = $this->write_or_verify_plan($stream, $records, $capacity, $deadline);
            if (!$sealed && (!@fflush($stream) || !@fsync($stream))) {
                $this->fail('importio', $operation, 'sync');
            }
            if ($length !== $this->file_size($stream, $operation)) {
                $this->fail($sealed ? 'importworkspacemissing' : 'importio', $operation, 'planlength');
            }
        } finally {
            $closed = @fclose($stream);
        }
        if (!$closed) {
            $this->fail('importio', $operation, 'close');
        }
        $this->check_deadline($operation, $deadline);
        if (!$sealed) {
            if (!@rename($part, $path)) {
                $this->fail('importio', $operation, 'seal');
            }
            if (hrtime(true) >= $deadline) {
                @unlink($path);
            }
        }
        $this->check_deadline($operation, $deadline);
    }

    /**
     * Сверяет длину всего плана и каждой полной строки до записи.
     *
     * @param resource $stream Поток временного файла или запечатанного плана.
     * @param iterable<array> $records Подтверждаемые записи.
     * @param int|null $capacity Байты для временного файла, null при проверке seal.
     * @param int $deadline Дедлайн построения.
     * @return int Ожидаемая полная длина плана в байтах.
     */
    private function write_or_verify_plan($stream, iterable $records, ?int $capacity, int $deadline): int {
        $operation = 'buildplan';
        $maximum = $this->limit('maxplanbytes', $operation);
        $recordlimit = $this->limit('maxslicerecordbytes', $operation);
        $position = 0;
        foreach ($records as $record) {
            $name = $record['entryname'] ?? 'manifest.json';
            $this->check_deadline($operation, $deadline, $name);
            $length = $this->plan_record_size($record);
            if ($length > $recordlimit) {
                $this->fail('importprofilelimit', $operation, 'maxslicerecordbytes', $name, $recordlimit);
            }
            if ($length > $maximum - $position) {
                $this->fail('importprofilelimit', $operation, 'maxplanbytes', $name, $maximum);
            }
            if ($capacity !== null && $length > $capacity - $position) {
                $this->fail('importprofilelimit', $operation, 'maxworkbytes', $name, $this->profile['maxworkbytes']);
            }
            $this->check_deadline($operation, $deadline, $name);
            $options = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;
            $line = json_encode($record, $options) . "\n";
            if ($capacity === null) {
                $this->verify_plan_line($stream, $line, $name);
            } else if (@fwrite($stream, $line) !== $length) {
                $this->fail('importio', $operation, 'write', $name);
            }
            $position += $length;
        }
        return $position;
    }

    /**
     * Измеряет полную строку NDJSON без аллокации экранированных значений.
     *
     * @param array<string,string|int|null> $record Запись с фиксированными ASCII-именами полей.
     * @return int Число байтов с переводом строки.
     */
    private function plan_record_size(array $record): int {
        // Запятые, две фигурные скобки и завершающий перевод строки.
        $size = count($record) + 2;
        foreach ($record as $key => $value) {
            $size += strlen($key) + 3;
            $size += match (true) {
                is_string($value) => $this->json_string_size($value),
                $value === null => 4,
                default => strlen((string) $value),
            };
        }
        return $size;
    }

    /**
     * Измеряет строку с кавычками в компактном JSON с открытыми Unicode и слешами.
     *
     * @param string $value Декодированная строка UTF-8.
     * @return int Число байтов после экранирования.
     */
    private function json_string_size(string $value): int {
        $length = strlen($value);
        $size = $length + 2;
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
     * Сверяет одну строку seal с ожидаемыми байтами.
     *
     * @param resource $stream Поток запечатанного плана.
     * @param string $line Ожидаемая строка с переводом строки.
     * @param string $name Проверенное имя записи.
     */
    private function verify_plan_line($stream, string $line, string $name): void {
        $actual = @fread($stream, strlen($line));
        if ($actual === false) {
            $this->fail('importio', 'buildplan', 'read', $name);
        }
        if ($actual !== $line) {
            $this->fail('importworkspacemissing', 'buildplan', 'planorigin', $name);
        }
    }

    /**
     * Проверяет офсет по длине запечатанного плана и границе строки.
     *
     * @param resource $input Открытый план.
     * @param int $offset Подтверждённая байтовая позиция.
     * @param int $size Размер плана.
     */
    private function seek_plan($input, int $offset, int $size): void {
        $operation = 'manifest';
        if ($offset < 0 || $offset > $size || $size === 0) {
            $this->fail('importworkspacemissing', $operation, 'plancursor');
        }
        if ($offset > 0) {
            if (@fseek($input, $offset - 1) !== 0) {
                $this->fail('importio', $operation, 'seek');
            }
            if (@fgetc($input) !== "\n") {
                $this->fail('importworkspacemissing', $operation, 'plancursor');
            }
        }
    }

    /**
     * Читает в пределах двух квот и допуска следующей минимальной единицы.
     *
     * @param resource $input Открытый план на проверенной границе.
     * @param int $offset Подтверждённая позиция.
     * @param int $size Размер файла.
     * @param int $deadline Дедлайн чтения.
     * @return array{offset:int,done:bool,status:'advanced'|'deferred'|'done',records:list<array>} Результат порции.
     */
    private function read_plan_slice($input, int $offset, int $size, int $deadline): array {
        $operation = 'manifest';
        $remaining = $this->limit('maxslicerecordbytes', $operation);
        $maximum = $this->limit('maxslicerecords', $operation);
        $records = [];
        while ($offset < $size && count($records) < $maximum && $remaining > 0) {
            if ($records !== [] && !$this->admit($operation, $deadline)) {
                break;
            }
            $limit = min($remaining, $size - $offset);
            $line = $this->read_line($input, $limit, $operation);
            $this->check_deadline($operation, $deadline);
            if (!str_ends_with($line, "\n")) {
                if ($limit === $size - $offset || strlen($line) < $limit) {
                    $this->fail('importworkspacemissing', $operation, 'planline');
                }
                if ($records === []) {
                    $this->fail('importprofilelimit', $operation, 'maxslicerecordbytes', limit: $remaining);
                }
                break;
            }
            $record = $this->decode_plan_record($line, $offset === 0);
            $this->check_deadline($operation, $deadline, $record['entryname'] ?? 'manifest.json');
            $records[] = $record;
            $offset += strlen($line);
            $remaining -= strlen($line);
        }
        $status = $offset === $size ? 'done' : ($records === [] ? 'deferred' : 'advanced');
        return ['offset' => $offset, 'done' => $status === 'done', 'status' => $status, 'records' => $records];
    }

    /**
     * Проверяет типы и форму полной строки запечатанного плана.
     *
     * @param string $line Полная строка плана.
     * @param bool $first Позиция строки курса.
     * @return array Запись плана для B.
     */
    private function decode_plan_record(string $line, bool $first): array {
        $record = json_decode($line, true, 2);
        $kind = $record['kind'] ?? null;
        $valid = match ($kind) {
            'course' => $first && array_keys($record) === ['kind', 'coursetitle'] && is_string($record['coursetitle']),
            'scope' => !$first && $this->valid_scope($record),
            'lesson' => !$first && $this->valid_lesson($record),
            default => false,
        };
        if (!$valid) {
            $this->fail('importworkspacemissing', 'manifest', 'planrecord');
        }
        return $record;
    }

    /**
     * Проверяет форму корневого места и дочерней секции.
     *
     * @param array $record Запись плана.
     * @return bool Допустимость формы.
     */
    private function valid_scope(array $record): bool {
        if (array_keys($record) !== ['kind', 'scopekind', 'title', 'sortindex', 'parentsortindex']) {
            return false;
        }
        return match ($record['scopekind']) {
            'root' => $record['title'] === null && $record['sortindex'] === 0 && $record['parentsortindex'] === null,
            'unit' => is_string($record['title']) && $record['sortindex'] === 0 && $record['parentsortindex'] === null,
            'section' => is_string($record['title']) && is_int($record['sortindex']) &&
                $record['sortindex'] > 0 && $record['parentsortindex'] === 0,
            default => false,
        };
    }

    /**
     * Проверяет форму сохранённой строки урока.
     *
     * @param array $record Запись плана.
     * @return bool Допустимость формы.
     */
    private function valid_lesson(array $record): bool {
        return array_keys($record) === [
            'kind', 'scopesortindex', 'sortindex', 'sourceid', 'sourcekey', 'entryname', 'version',
            'ordertext', 'title', 'subtitle', 'linecount', 'sourcecreatedat',
        ] && is_int($record['scopesortindex']) && $record['scopesortindex'] >= 0 &&
            is_int($record['sortindex']) && $record['sortindex'] >= 0 &&
            is_string($record['sourceid']) && is_string($record['sourcekey']) &&
            preg_match('/\A[0-9a-f]{64}\z/', $record['sourcekey']) === 1 &&
            is_string($record['entryname']) && $this->is_lesson_name($record['entryname']) &&
            is_int($record['version']) && $record['version'] > 0 &&
            ($record['ordertext'] === null ||
                (is_string($record['ordertext']) && preg_match('/\A0*[1-9][0-9]*\z/', $record['ordertext']) === 1)) &&
            is_string($record['title']) && ($record['subtitle'] === null || is_string($record['subtitle'])) &&
            is_int($record['linecount']) && $record['linecount'] >= 0 &&
            is_string($record['sourcecreatedat']) && strlen($record['sourcecreatedat']) === 20;
    }

    /**
     * Читает не более заданного числа байтов строки.
     *
     * @param resource $input Открытый файл.
     * @param int $bytes Верхний размер строки с переводом строки.
     * @param string $operation Фаза импорта.
     * @return string Прочитанный префикс или целая строка.
     */
    private function read_line($input, int $bytes, string $operation): string {
        $line = @fgets($input, $bytes + 1);
        if ($line === false) {
            $this->fail(feof($input) ? 'importworkspacemissing' : 'importio', $operation, 'read');
        }
        return $line;
    }

    /**
     * Проверяет ASCII-имя урока и длину поля XMLDB.
     *
     * @param string $name Имя из манифеста или каталога.
     * @return bool Допустимость имени.
     */
    private function is_lesson_name(string $name): bool {
        return strlen($name) <= 255 && preg_match(self::LESSON_NAME, $name) === 1;
    }

    /**
     * Определяет доступный объём плана до роста частичного файла.
     *
     * @param string $part Путь к отдельно учитываемому частичному файлу.
     * @param int $deadline Дедлайн построения.
     * @return int Свободные байты в профиле.
     */
    private function work_capacity(string $part, int $deadline): int {
        $limit = $this->limit('maxworkbytes', 'buildplan');
        return $this->remaining_bytes(dirname($part), $part, $limit, $deadline, 0);
    }

    /**
     * Вычитает байты остальных файлов без перехода по ссылкам.
     *
     * @param string $directory Текущий каталог задания.
     * @param string $part Частичный файл плана, квота которого проверяется отдельно.
     * @param int $remaining Остаток квоты.
     * @param int $deadline Дедлайн построения.
     * @param int $depth Глубина от корня задания.
     * @return int Остаток квоты с учётом этого каталога.
     */
    private function remaining_bytes(string $directory, string $part, int $remaining, int $deadline, int $depth): int {
        $operation = 'buildplan';
        $stream = @opendir($directory);
        if ($stream === false) {
            $this->fail('importio', $operation, 'workspaceopen');
        }
        try {
            while (($name = readdir($stream)) !== false) {
                $this->check_deadline($operation, $deadline);
                $path = $directory . '/' . $name;
                if ($name === '.' || $name === '..' || $path === $part) {
                    continue;
                }
                clearstatcache(true, $path);
                $stat = @lstat($path);
                if ($stat === false) {
                    $this->fail('importio', $operation, 'workspacestat');
                }
                $type = $stat['mode'] & self::FILE_TYPE;
                if ($type === self::DIRECTORY && $depth < 2) {
                    $remaining = $this->remaining_bytes($path, $part, $remaining, $deadline, $depth + 1);
                } else if ($type === self::REGULAR_FILE) {
                    $remaining -= $stat['size'];
                    if ($remaining < 0) {
                        $this->fail('importprofilelimit', $operation, 'maxworkbytes', limit: $this->profile['maxworkbytes']);
                    }
                }
            }
        } finally {
            closedir($stream);
        }
        return $remaining;
    }

    /**
     * Проверяет канонический каталог задания до обращения к рабочему файлу.
     *
     * @param string $path Локатор файла.
     * @param string $operation Фаза импорта.
     * @return string Канонический каталог.
     */
    private function local_directory(string $path, string $operation): string {
        $directory = dirname($path);
        clearstatcache(true);
        $canonical = realpath($directory);
        if ($canonical === false || $canonical !== $directory || !is_dir($canonical)) {
            $this->fail('importworkspacemissing', $operation, 'workspacepath');
        }
        return $canonical;
    }

    /**
     * Возвращает состояние обычного файла, не разыменовывая ссылки.
     *
     * @param string $path Путь внутри подтверждённого каталога задания.
     * @param string $operation Фаза импорта.
     * @return array|false Статус файла или отсутствие.
     */
    private function file_stat(string $path, string $operation): array|false {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat !== false && (($stat['mode'] & self::FILE_TYPE) !== self::REGULAR_FILE || $stat['nlink'] !== 1)) {
            $this->fail('importworkspacemissing', $operation, 'filetype');
        }
        return $stat;
    }

    /**
     * Открывает тот же обычный рабочий файл и усекает лишь временный результат.
     *
     * @param string $path Путь внутри подтверждённого каталога задания.
     * @param string $operation Фаза импорта.
     * @param bool $partial Разрешено создать или переиспользовать временный файл.
     * @return resource Открытый файл.
     */
    private function open_file(string $path, string $operation, bool $partial = false) {
        $expected = $this->file_stat($path, $operation);
        if (!$partial && $expected === false) {
            $this->fail('importworkspacemissing', $operation, 'missingfile');
        }
        $mode = $partial ? ($expected === false ? 'x+b' : 'r+b') : 'rb';
        $stream = @fopen($path, $mode);
        if ($stream === false) {
            $this->fail('importio', $operation, 'open');
        }
        $stat = fstat($stream);
        if ($stat === false || ($stat['mode'] & self::FILE_TYPE) !== self::REGULAR_FILE || $stat['nlink'] !== 1 ||
                ($expected !== false && ($stat['ino'] !== $expected['ino'] || $stat['dev'] !== $expected['dev']))) {
            fclose($stream);
            $this->fail('importworkspacemissing', $operation, 'fileidentity');
        }
        if ($partial && !@ftruncate($stream, 0)) {
            fclose($stream);
            $this->fail('importio', $operation, 'truncate');
        }
        return $stream;
    }

    /**
     * Читает размер открытого служебного файла.
     *
     * @param resource $stream Дескриптор файла.
     * @param string $operation Фаза импорта.
     * @return int Размер в байтах.
     */
    private function file_size($stream, string $operation): int {
        $stat = fstat($stream);
        if ($stat === false) {
            $this->fail('importio', $operation, 'stat');
        }
        return $stat['size'];
    }

    /**
     * Проверяет достаточность времени до начала неделимой единицы.
     *
     * @param string $operation Фаза импорта.
     * @param int $deadline Абсолютный монотонный дедлайн.
     * @return bool Возможность начать работу.
     */
    private function admit(string $operation, int $deadline): bool {
        $fresh = $this->limit('maxfreshworkns', $operation);
        $minimum = $this->profile['minadmittedns'][$operation] ?? null;
        if (!is_int($minimum) || $minimum < 1 || $minimum > $fresh) {
            $this->fail('importprofilelimit', $operation, 'admission', limit: $fresh);
        }
        return $deadline - hrtime(true) >= $minimum;
    }

    /**
     * Отклоняет допущенную единицу, исчерпавшую рабочий бюджет.
     *
     * @param string $operation Фаза импорта.
     * @param int $deadline Абсолютный монотонный дедлайн.
     * @param string $entryname Безопасное имя диагностируемой записи ZIP.
     */
    private function check_deadline(string $operation, int $deadline, string $entryname = 'manifest.json'): void {
        if (hrtime(true) >= $deadline) {
            $this->fail('importprofilelimit', $operation, 'budget', $entryname);
        }
    }

    /**
     * Читает обязательный положительный предел профиля.
     *
     * @param string $name Ключ настройки.
     * @param string $operation Фаза импорта.
     * @return int Предел.
     */
    private function limit(string $name, string $operation): int {
        $limit = $this->profile[$name] ?? null;
        if (!is_int($limit) || $limit < 1) {
            $this->fail('importprofilelimit', $operation, $name);
        }
        return $limit;
    }

    /**
     * Формирует локализуемую диагностику без исходных текстов и путей.
     *
     * @param string $code Ключ строки.
     * @param string $operation Фаза импорта.
     * @param string $reason Код причины.
     * @param string $entryname Безопасное имя ZIP.
     * @param int|null $limit Предел при превышении профиля.
     * @param string $pointer Указатель JSON, составленный из полей схемы и индексов.
     */
    private function fail(
        string $code,
        string $operation,
        string $reason,
        string $entryname = 'manifest.json',
        ?int $limit = null,
        string $pointer = '',
    ): never {
        throw new \moodle_exception($code, 'mod_smoothlingua', '', (object) [
            'operation' => $operation,
            'entryname' => $entryname,
            'reason' => $reason,
            'limit' => $limit,
            'pointer' => $pointer,
        ]);
    }
}
