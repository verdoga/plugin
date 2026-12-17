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
 * Проверяет исходные схемы импорта JSON Draft 2020-12.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class schema_validator {
    /** @var int Версия формата сохранённого стека. */
    private const int SNAPSHOT_VERSION = 1;

    /** @var string Поддержанный диалект. */
    private const string DIALECT = 'https://json-schema.org/draft/2020-12/schema';

    /** @var array<string, string> Локальные ресурсы поставки. */
    private const array SCHEMA_FILES = ['manifest' => 'Manifest.schema.json', 'lesson' => 'Lesson.schema.json'];

    /** @var string Пробельные символы и разделители строк ECMAScript. */
    private const string WHITESPACE = '\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}'
        . '\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    /** @var array<string, int> Даты положительных секунд координации из IERS Bulletin C. */
    private const array LEAP_SECONDS = [
        '1972-06-30' => 1, '1972-12-31' => 1, '1973-12-31' => 1, '1974-12-31' => 1, '1975-12-31' => 1,
        '1976-12-31' => 1, '1977-12-31' => 1, '1978-12-31' => 1, '1979-12-31' => 1, '1981-06-30' => 1,
        '1982-06-30' => 1, '1983-06-30' => 1, '1985-06-30' => 1, '1987-12-31' => 1, '1989-12-31' => 1,
        '1990-12-31' => 1, '1992-06-30' => 1, '1993-06-30' => 1, '1994-06-30' => 1, '1995-12-31' => 1,
        '1997-06-30' => 1, '1998-12-31' => 1, '2005-12-31' => 1, '2008-12-31' => 1, '2012-06-30' => 1,
        '2015-06-30' => 1, '2016-12-31' => 1,
    ];

    /** @var array<string, array{hash:string,nodes:array}> Неизменяемые таблицы локальных схем. */
    private array $schemas = [];

    /** @var array<string, string> Точные числа текущего ограниченного манифеста. */
    private array $manifestnumbers = [];

    /** @var int Абсолютная граница hrtime для текущей проверки манифеста. */
    private int $manifestdeadline = PHP_INT_MAX;

    /**
     * Принимает неизменяемые пределы задания.
     *
     * @param array $profile Пределы профиля импорта
     */
    public function __construct(private readonly array $profile) {
    }

    /**
     * Проверяет ограниченный манифест до построения плана.
     *
     * @param \stdClass $manifest Разобранный манифест
     * @param array<string, string> $numbers Числовые лексемы по JSON Pointer
     * @param int $deadline Абсолютная граница hrtime
     * @throws \moodle_exception при несоответствии данных схеме
     */
    public function validate_manifest(\stdClass $manifest, array $numbers, int $deadline = PHP_INT_MAX): void {
        $this->manifestnumbers = $numbers;
        $this->manifestdeadline = $deadline;
        try {
            $this->check_manifest_deadline();
            $nodes = $this->load_schema('manifest')['nodes'];
            $frames = [$this->frame(['value' => $manifest, 'pointer' => ''], 0, null)];
            $result = null;
            while ($frames !== []) {
                $this->check_manifest_deadline();
                $this->step(null, $nodes, $frames, $result);
            }
            $this->check_manifest_deadline();
            if ($result !== true) {
                $this->invalid('buildplan', 'manifest.json', $result);
            }
        } finally {
            $this->manifestnumbers = [];
            $this->manifestdeadline = PHP_INT_MAX;
        }
    }

    /**
     * Выполняет порцию структурной проверки урока по запечатанному индексу.
     *
     * @param json_document $document Читатель подтверждённого индекса
     * @param string $schema Идентификатор локальной схемы урока
     * @param array{inputoffset:int,outputoffset:int,cursorstate:?string,snapshotpieceid:?int,done:bool} $cursor
     *     Подтверждённая точка входа
     * @param int $pieceid Идентификатор текущей порции
     * @param int $deadline Абсолютная граница hrtime
     * @return array{inputoffset:int,outputoffset:int,cursorstate:?string,snapshotpieceid:?int,done:bool,status:string}
     *     Подтверждаемая точка и исход операции
     * @throws \moodle_exception при дефекте данных, рабочей области или лимита
     */
    public function validate(json_document $document, string $schema, array $cursor, int $pieceid, int $deadline): array {
        if ($schema !== 'lesson' || $pieceid <= 0) {
            throw new \coding_exception('Invalid schema validator invocation.');
        }
        $minimum = $this->profile['minadmittedns']['lessonvalidate'] ?? 0;
        $fresh = $this->profile['maxfreshworkns'] ?? PHP_INT_MAX;
        if ($minimum > $fresh) {
            $this->lesson_error('importprofilelimit', 'budget', $fresh);
        }
        if (hrtime(true) >= $deadline - $minimum) {
            return [...$cursor, 'done' => false, 'status' => 'deferred'];
        }

        $resource = $this->resource($document, $this->load_schema($schema)['hash']);
        $nodes = $this->schemas[$schema]['nodes'];
        [$frames, $result] = $this->restore($document, $resource, $nodes, $cursor);
        $this->check_deadline($deadline);
        if ($cursor['done']) {
            return [...$cursor, 'status' => 'done'];
        }
        if ($cursor['snapshotpieceid'] === $pieceid) {
            throw new \coding_exception('Cannot update a confirmed schema checkpoint.');
        }

        return $this->validate_slice($document, $nodes, $frames, $result, $resource, $cursor, $pieceid, $deadline, $minimum);
    }

    /**
     * Обходит конечное число фреймов и сохраняет следующий шаг.
     *
     * @param json_document $document Читатель токенов урока
     * @param array $nodes Адреса и операции схемы
     * @param array $frames Текущий стек
     * @param null|true|array $result Результат только что завершённого фрейма
     * @param array $resource Привязка рабочего каталога и источника
     * @param array $cursor Подтверждённая точка входа
     * @param int $pieceid Идентификатор текущей порции
     * @param int $deadline Абсолютная граница hrtime
     * @param int $minimum Измеренный допуск одной единицы
     * @return array Подтверждаемая точка с исходом
     */
    private function validate_slice(
        json_document $document,
        array $nodes,
        array $frames,
        true|array|null $result,
        array $resource,
        array $cursor,
        int $pieceid,
        int $deadline,
        int $minimum,
    ): array {
        $steps = 0;
        $maxsteps = $this->profile['maxschemasteps'] ?? $this->profile['maxslicerecords'] ?? PHP_INT_MAX;
        while ($frames !== [] && $steps < $maxsteps && hrtime(true) < $deadline - $minimum) {
            $this->step($document, $nodes, $frames, $result);
            $this->check_deadline($deadline);
            $steps++;
        }
        if ($steps === 0) {
            return [...$cursor, 'status' => 'deferred'];
        }
        $done = $frames === [];
        if ($done && $result !== true) {
            $this->invalid('lessonvalidate', 'lesson.json', $result);
        }

        $checkpoint = [
            'inputoffset' => $this->input_offset($document, $frames),
            'outputoffset' => $cursor['outputoffset'] + $steps,
            'cursorstate' => 'schema',
            'snapshotpieceid' => $pieceid,
            'done' => $done,
        ];
        $this->save($resource, $checkpoint, $frames, $result, $deadline);
        $this->check_deadline($deadline);
        return [...$checkpoint, 'status' => $done ? 'done' : 'advanced'];
    }

    /**
     * Загружает ресурс и фиксирует адреса всех его подсхем.
     *
     * @param string $name Внутренний идентификатор схемы
     * @return array{hash:string,nodes:array} Адресное представление
     */
    private function load_schema(string $name): array {
        if (isset($this->schemas[$name])) {
            return $this->schemas[$name];
        }
        $source = @file_get_contents(dirname(__DIR__, 3) . '/schemas/' . self::SCHEMA_FILES[$name]);
        if ($source === false) {
            throw new \coding_exception('Missing bundled JSON schema.');
        }
        try {
            $root = json_decode($source, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \coding_exception('Invalid bundled JSON schema.');
        }
        if (!$root instanceof \stdClass || ($root->{'$schema'} ?? null) !== self::DIALECT) {
            throw new \coding_exception('Unsupported bundled JSON Schema dialect.');
        }

        $nodes = [];
        $addresses = [];
        $this->compile($root, '', $name, $nodes, $addresses);
        foreach ($nodes as &$instructions) {
            foreach ($instructions as &$instruction) {
                if ($instruction[0] !== 'ref') {
                    continue;
                }
                $target = $instruction[1];
                if (!isset($addresses[$target])) {
                    throw new \coding_exception('Unresolved local JSON Schema reference.');
                }
                $instruction = ['all', $addresses[$target]];
            }
            unset($instruction);
        }
        unset($instructions);
        return $this->schemas[$name] = ['hash' => hash('sha256', $source), 'nodes' => $nodes];
    }

    /**
     * Размещает узел схемы и его дочерние схемы в таблице с постоянными адресами.
     *
     * @param mixed $schema JSON-значение подсхемы
     * @param string $path Её JSON Pointer
     * @param string $name Идентификатор корневого ресурса
     * @param array $nodes Таблица инструкций, изменяется на месте
     * @param array $addresses Привязка JSON Pointer к адресу, изменяется на месте
     * @return int Адрес добавленного узла
     */
    private function compile(mixed $schema, string $path, string $name, array &$nodes, array &$addresses): int {
        $id = count($nodes);
        $addresses[$path] = $id;
        $nodes[$id] = [];
        if (is_bool($schema)) {
            $nodes[$id] = $schema ? [] : [['assert', ['false' => true]]];
            return $id;
        }
        if (!$schema instanceof \stdClass) {
            throw new \coding_exception('Invalid bundled JSON subschema.');
        }

        $assertions = [];
        $children = [];
        foreach (get_object_vars($schema) as $keyword => $value) {
            $keyword = (string) $keyword;
            $childpath = $path . '/' . $this->pointer_segment($keyword);
            switch ($keyword) {
                case '$schema':
                    $this->schema_condition($path === '' && $value === self::DIALECT, $keyword);
                    break;
                case 'title':
                case 'description':
                case '$comment':
                    break;
                case '$defs':
                case 'properties':
                    $this->schema_condition($value instanceof \stdClass, $keyword);
                    $children[$keyword] = [];
                    foreach (get_object_vars($value) as $key => $rule) {
                        $children[$keyword][$key] = $this->compile(
                            $rule,
                            $childpath . '/' . $this->pointer_segment((string) $key),
                            $name,
                            $nodes,
                            $addresses,
                        );
                    }
                    break;
                case 'allOf':
                case 'anyOf':
                case 'oneOf':
                    $this->schema_condition(is_array($value) && $value !== [], $keyword);
                    foreach ($value as $position => $rule) {
                        $children[$keyword][] = $this->compile($rule, $childpath . '/' . $position, $name, $nodes, $addresses);
                    }
                    break;
                case 'not':
                case 'if':
                case 'then':
                case 'else':
                case 'additionalProperties':
                case 'items':
                case 'contains':
                    $children[$keyword] = $this->compile($value, $childpath, $name, $nodes, $addresses);
                    break;
                case '$ref':
                    $children[$keyword] = $this->local_reference($value);
                    break;
                case 'required':
                    $this->schema_condition(is_array($value), $keyword);
                    foreach ($value as $required) {
                        $this->schema_condition(is_string($required), $keyword);
                    }
                    $children[$keyword] = array_fill_keys($value, true);
                    break;
                case 'minContains':
                case 'maxContains':
                    $this->schema_condition(is_int($value) && $value >= 0, $keyword);
                    $children[$keyword] = $value;
                    break;
                default:
                    $assertions[$keyword] = $this->compile_assertion($keyword, $value, $name);
            }
        }
        $nodes[$id] = $this->instructions($assertions, $children);
        return $id;
    }

    /**
     * Собирает применимые операции в порядке исполнения.
     *
     * @param array $assertions Локальные assertions
     * @param array $children Адреса, аппликаторы и счётчики
     * @return array Последовательность инструкций для схемного узла
     */
    private function instructions(array $assertions, array $children): array {
        $instructions = $assertions === [] ? [] : [['assert', $assertions]];
        if (isset($children['properties']) || isset($children['additionalProperties']) || isset($children['required'])) {
            $instructions[] = [
                'members',
                $children['properties'] ?? [],
                $children['additionalProperties'] ?? null,
                $children['required'] ?? [],
            ];
        }
        if (isset($children['items'])) {
            $instructions[] = ['items', $children['items']];
        }
        if (isset($children['contains'])) {
            $instructions[] = ['contains', $children['contains'], $children['minContains'] ?? 1, $children['maxContains'] ?? null];
        }
        if (isset($children['$ref'])) {
            $instructions[] = ['ref', $children['$ref']];
        }
        foreach ($children['allOf'] ?? [] as $child) {
            $instructions[] = ['all', $child];
        }
        foreach (['anyOf', 'oneOf', 'not'] as $keyword) {
            if (isset($children[$keyword])) {
                $instructions[] = [$keyword, $children[$keyword]];
            }
        }
        if (isset($children['if'])) {
            $instructions[] = ['if', $children['if'], $children['then'] ?? null, $children['else'] ?? null];
        }
        return $instructions;
    }

    /**
     * Проверяет форму поддерживаемого assertion и готовит его операнд.
     *
     * @param string $keyword Имя assertion
     * @param mixed $value Значение из локального ресурса
     * @param string $name Идентификатор корневой схемы
     * @return mixed Подтверждённый или предварительно вычисленный операнд
     */
    private function compile_assertion(string $keyword, mixed $value, string $name): mixed {
        switch ($keyword) {
            case 'type':
                $types = is_string($value) ? [$value] : $value;
                $this->schema_condition(is_array($types) && $types !== [], $keyword);
                foreach ($types as $type) {
                    $this->schema_condition(
                        in_array($type, ['array', 'object', 'null', 'string', 'integer', 'number', 'boolean'], true),
                        $keyword,
                    );
                }
                return $types;
            case 'const':
            case 'enum':
                $values = $keyword === 'const' ? [$value] : $value;
                $this->schema_condition(is_array($values) && $values !== [], $keyword);
                foreach ($values as $scalar) {
                    $this->schema_condition(is_string($scalar) || is_int($scalar) || is_bool($scalar) || $scalar === null, $keyword);
                }
                return $values;
            case 'minimum':
                $this->schema_condition(is_int($value), $keyword);
                return $this->number((string) $value);
            case 'maxProperties':
            case 'minItems':
            case 'minLength':
                $this->schema_condition(is_int($value) && $value >= 0, $keyword);
                return $value;
            case 'uniqueItems':
                $this->schema_condition(is_bool($value) && (!$value || $name === 'manifest'), $keyword);
                return $value;
            case 'pattern':
                $this->schema_condition(is_string($value), $keyword);
                return $this->pattern($value);
            case 'format':
                $this->schema_condition($value === 'date-time', $keyword);
                return $value;
            default:
                throw new \coding_exception('Unsupported bundled JSON Schema keyword.');
        }
    }

    /**
     * Отклоняет неподдерживаемую форму локального ресурса как ошибку поставки.
     *
     * @param bool $supported Допустимость формы
     * @param string $keyword Служебное имя ключевого слова
     */
    private function schema_condition(bool $supported, string $keyword): void {
        if (!$supported) {
            throw new \coding_exception('Unsupported bundled JSON Schema operand: ' . $keyword);
        }
    }

    /**
     * Разбирает ссылку на локальный JSON Pointer.
     *
     * @param mixed $value Операнд ref
     * @return string Путь в таблице узлов
     */
    private function local_reference(mixed $value): string {
        $this->schema_condition(is_string($value) && str_starts_with($value, '#'), '$ref');
        $this->schema_condition(preg_match('/%(?![0-9a-f]{2})/i', $value) === 0, '$ref');
        $pointer = rawurldecode(substr($value, 1));
        $this->schema_condition($pointer === '' || str_starts_with($pointer, '/'), '$ref');
        $this->schema_condition(preg_match('/~(?![01])/', $pointer) === 0, '$ref');
        return $pointer;
    }

    /**
     * Создаёт кадр одного применения подсхемы.
     *
     * @param int|array $instance Индекс урока или значение и указатель малого манифеста
     * @param int $node Адрес подсхемы
     * @param string|int|null $edge Проверенное имя свойства или позиция элемента
     * @return array Кадр с курсорами правил и обхода
     */
    private function frame(int|array $instance, int $node, string|int|null $edge): array {
        return [
            'instance' => $instance, 'node' => $node, 'pc' => 0, 'next' => -1, 'position' => 0,
            'matches' => 0, 'missing' => [], 'keys' => null, 'edge' => $edge,
        ];
    }

    /**
     * Исполняет одно действие и возвращает управление между кадрами и соседними элементами.
     *
     * @param ?json_document $document Читатель урока, отсутствует при проверке манифеста
     * @param array $nodes Адреса и операции схемы
     * @param array $frames Рабочий стек, изменяется на месте
     * @param null|true|array $result Результат дочернего кадра, изменяется на месте
     */
    private function step(?json_document $document, array $nodes, array &$frames, true|array|null &$result): void {
        $frame = &$frames[array_key_last($frames)];
        $op = $nodes[$frame['node']][$frame['pc']] ?? null;
        if ($op === null) {
            array_pop($frames);
            $result = true;
            return;
        }
        if ($result !== null) {
            $childresult = $result;
            $result = null;
            $this->accept($op, $frames, $frame, $result, $childresult);
            return;
        }
        switch ($op[0]) {
            case 'assert':
                $failure = $this->assertions($document, $frame['instance'], $op[1]);
                if ($failure !== null) {
                    $result = $this->fail($frames, $failure);
                } else {
                    $this->advance($frame);
                }
                break;
            case 'members':
            case 'items':
            case 'contains':
                $this->collection_step($document, $op, $frames, $frame, $result);
                break;
            case 'oneOf':
            case 'anyOf':
                $this->choice_step($op, $frames, $frame, $result);
                break;
            case 'if':
            case 'all':
            case 'not':
                if ($op[0] === 'if') {
                    $frame['position'] = 1;
                }
                $frames[] = $this->frame($frame['instance'], $op[1], null);
                break;
        }
    }

    /**
     * Учитывает результат дочернего кадра в текущей инструкции.
     *
     * @param array $op Текущая инструкция
     * @param array $frames Рабочий стек, изменяется на месте
     * @param array $frame Родительский кадр, изменяется на месте
     * @param null|true|array $result Результат родителя, изменяется на месте
     * @param true|array $childresult Результат дочернего кадра
     */
    private function accept(array $op, array &$frames, array &$frame, true|array|null &$result, true|array $childresult): void {
        $matched = $childresult === true;
        if ($op[0] === 'if' && $frame['position'] === 1) {
            $branch = $matched ? $op[2] : $op[3];
            if ($branch === null) {
                $this->advance($frame);
            } else {
                $frame['position'] = 2;
                $frames[] = $this->frame($frame['instance'], $branch, null);
            }
            return;
        }
        switch ($op[0]) {
            case 'if':
            case 'all':
            case 'items':
            case 'members':
                if (!$matched) {
                    array_pop($frames);
                    $result = $childresult;
                } else if ($op[0] === 'all' || $op[0] === 'if') {
                    $this->advance($frame);
                }
                break;
            case 'not':
                if ($matched) {
                    $result = $this->fail($frames, 'not');
                } else {
                    $this->advance($frame);
                }
                break;
            case 'anyOf':
                if ($matched) {
                    $this->advance($frame);
                }
                break;
            case 'oneOf':
            case 'contains':
                if ($matched) {
                    $frame['matches']++;
                } else if ($op[0] === 'oneOf' && is_array($frame['instance'])) {
                    $this->remember_manifest_failure($frame, $childresult);
                }
                break;
        }
    }

    /**
     * Запоминает самый глубокий однозначный отказ среди ветвей манифеста.
     *
     * @param array $frame Кадр oneOf в памяти.
     * @param array{keyword:string,pointer:string} $failure Диагностика завершённой ветви.
     */
    private function remember_manifest_failure(array &$frame, array $failure): void {
        $depth = substr_count($failure['pointer'], '/');
        $previous = $frame['branchfailure'] ?? null;
        if ($previous === null || $depth > $previous['depth']) {
            $frame['branchfailure'] = ['depth' => $depth, 'failure' => $failure];
        } else if ($depth === $previous['depth'] && $failure !== $previous['failure']) {
            $frame['branchfailure']['failure'] = null;
        }
    }

    /**
     * Обходит одну ветку дизъюнкции.
     *
     * @param array $op Инструкция с упорядоченным списком веток
     * @param array $frames Рабочий стек, изменяется на месте
     * @param array $frame Текущий кадр, изменяется на месте
     * @param null|true|array $result Результат кадра, изменяется на месте
     */
    private function choice_step(array $op, array &$frames, array &$frame, true|array|null &$result): void {
        if ($frame['matches'] > 1) {
            $result = $this->fail($frames, $op[0]);
            return;
        }
        $branch = $op[1][$frame['position']] ?? null;
        if ($branch !== null) {
            $frame['position']++;
            $frames[] = $this->frame($frame['instance'], $branch, null);
            return;
        }
        if ($frame['matches'] === 1) {
            $this->advance($frame);
            return;
        }

        $result = $this->fail($frames, $op[0]);
        $candidate = $frame['branchfailure']['failure'] ?? null;
        if ($candidate === null || !str_starts_with($candidate['pointer'], $result['pointer'] . '/')) {
            return;
        }
        $course = $frame['instance']['value'];
        if (!$course instanceof \stdClass) {
            return;
        }
        // Смешение известных полей двух форм курса относится к oneOf целиком.
        $mixed = property_exists($course, 'unit') && (property_exists($course, 'lessons') || property_exists($course, 'sections'));
        if (!$mixed) {
            $result = $candidate;
        }
    }

    /**
     * Обрабатывает инициализацию или одного потомка объекта или массива.
     *
     * @param ?json_document $document Читатель урока
     * @param array $op Инструкция обхода
     * @param array $frames Рабочий стек, изменяется на месте
     * @param array $frame Текущий кадр, изменяется на месте
     * @param null|true|array $result Результат кадра, изменяется на месте
     */
    private function collection_step(?json_document $document, array $op, array &$frames, array &$frame, true|array|null &$result): void {
        $object = $op[0] === 'members';
        if ($frame['next'] === -1) {
            $entry = $this->entry($document, $frame['instance']);
            if ($entry['type'] !== ($object ? 'object' : 'array')) {
                $this->advance($frame);
                return;
            }
            $frame['next'] = $entry['firstchild'];
            if ($object) {
                $frame['missing'] = $op[3];
                if ($document === null) {
                    $frame['keys'] = array_keys(get_object_vars($frame['instance']['value']));
                }
            }
        }
        $contains = $op[0] === 'contains' ? $this->contains_result($op, $frame) : null;
        if ($contains !== null) {
            if ($contains) {
                $this->advance($frame);
            } else {
                $result = $this->fail($frames, 'contains');
            }
            return;
        }
        if ($frame['next'] === null) {
            if ($frame['missing'] !== []) {
                $result = $this->fail($frames, 'required');
            } else {
                $this->advance($frame);
            }
            return;
        }

        [$child, $key] = $this->last_child_step($document, $frame, $object);
        if ($object) {
            unset($frame['missing'][$key]);
            $known = isset($op[1][$key]);
            $target = $op[1][$key] ?? $op[2];
            if ($target !== null) {
                $frames[] = $this->frame($child, $target, $known ? $key : null);
            }
        } else {
            $frames[] = $this->frame($child, $op[1], $key);
        }
    }

    /**
     * Определяет достижимость ограничения contains после проверенной части массива.
     *
     * @param array $op Инструкция с минимальным и максимальным числом совпадений
     * @param array $frame Кадр массива
     * @return ?bool Окончательный результат или необходимость продолжить
     */
    private function contains_result(array $op, array $frame): ?bool {
        $matches = $frame['matches'];
        if ($op[3] !== null && $matches > $op[3]) {
            return false;
        }
        if ($frame['next'] === null || ($op[3] === null && $matches >= $op[2])) {
            return $matches >= $op[2];
        }
        return null;
    }

    /**
     * Берёт текущего потомка, продвигая указатель на следующего.
     *
     * @param ?json_document $document Читатель урока
     * @param array $frame Кадр контейнера, изменяется на месте
     * @param bool $object Поиск именованного свойства
     * @return array{0:int|array,1:string|int} Потомок и его ключ или индекс
     */
    private function last_child_step(?json_document $document, array &$frame, bool $object): array {
        $next = $frame['next'];
        $position = $frame['position']++;
        if ($document !== null) {
            $frame['next'] = $document->entry($next)['nextsibling'];
            return [$next, $object ? $document->key($next) : $position];
        }

        $instance = $frame['instance'];
        $parent = $instance['value'];
        $key = $object ? (string) $frame['keys'][$next] : $next;
        $value = $object ? $parent->{$key} : $parent[$key];
        $frame['next'] = $frame['position'] < ($object ? count($frame['keys']) : count($parent)) ? $next + 1 : null;
        return [['value' => $value, 'pointer' => $instance['pointer'] . '/' . $this->pointer_segment((string) $key)], $key];
    }

    /**
     * Читает форму токена, не загружая его строковое значение.
     *
     * @param ?json_document $document Читатель урока
     * @param int|array $instance Индекс урока или значение манифеста
     * @return array Метаданные токена
     */
    private function entry(?json_document $document, int|array $instance): array {
        if ($document !== null) {
            return $document->entry($instance);
        }
        $value = $instance['value'];
        $type = match (true) {
            isset($this->manifestnumbers[$instance['pointer']]), is_int($value), is_float($value) => 'number',
            is_array($value) => 'array',
            $value instanceof \stdClass => 'object',
            is_string($value) => 'string',
            is_bool($value) => 'boolean',
            default => 'null',
        };
        $count = match ($type) {
            'object' => count(get_object_vars($value)),
            'array' => count($value),
            default => 0,
        };
        return [
            'type' => $type, 'firstchild' => $count === 0 ? null : 0, 'childcount' => $count,
            'boolvalue' => $type === 'boolean' ? $value : null,
        ];
    }

    /**
     * Начинает следующую инструкцию одного кадра.
     *
     * @param array $frame Текущий кадр, изменяется на месте
     */
    private function advance(array &$frame): void {
        $frame['pc']++;
        $frame['next'] = -1;
        $frame['position'] = 0;
        $frame['matches'] = 0;
        $frame['missing'] = [];
        $frame['keys'] = null;
        unset($frame['branchfailure']);
    }

    /**
     * Завершает текущий кадр отказом и формирует ограниченный указатель.
     *
     * В него попадают только ключи из локальной схемы и позиции массивов.
     *
     * @param array $frames Рабочий стек, изменяется на месте
     * @param string $keyword Имя assertion или аппликатора
     * @return array{keyword:string,pointer:string} Диагностика, безопасная для передачи B
     */
    private function fail(array &$frames, string $keyword): array {
        $pointer = '';
        foreach ($frames as $frame) {
            if ($frame['edge'] !== null) {
                $segment = '/' . $this->pointer_segment((string) $frame['edge']);
                if (strlen($pointer) + strlen($segment) > 240) {
                    break;
                }
                $pointer .= $segment;
            }
        }
        array_pop($frames);
        return ['keyword' => $keyword, 'pointer' => $pointer];
    }

    /**
     * Кодирует часть JSON Pointer.
     *
     * @param string $segment Имя свойства
     * @return string Экранированный компонент
     */
    private function pointer_segment(string $segment): string {
        return strtr($segment, ['~' => '~0', '/' => '~1']);
    }

    /**
     * Проверяет локальные assertions с учётом типа экземпляра.
     *
     * @param ?json_document $document Читатель урока
     * @param int|array $instance Индекс урока или значение манифеста
     * @param array $rules Предварительно обработанные assertions
     * @return ?string Первое нарушенное ключевое слово
     */
    private function assertions(?json_document $document, int|array $instance, array $rules): ?string {
        if (isset($rules['false'])) {
            return 'false';
        }
        $entry = $this->entry($document, $instance);
        $type = $entry['type'];
        $types = $rules['type'] ?? null;
        $number = null;
        if ($types !== null && !in_array($type, $types, true)) {
            if ($type !== 'number' || !in_array('integer', $types, true)) {
                return 'type';
            }
            $number = $this->read_number($document, $instance);
            if ($number['scale'][0] === '-') {
                return 'type';
            }
        }
        if ($type === 'number' && isset($rules['minimum'])) {
            $number ??= $this->read_number($document, $instance);
            if ($this->compare_numbers($number, $rules['minimum']) < 0) {
                return 'minimum';
            }
        }
        return $this->check_value($document, $instance, $entry, $rules);
    }

    /**
     * Проверяет равенство, строковые условия и кардинальности нужного JSON-типа.
     *
     * @param ?json_document $document Читатель урока
     * @param int|array $instance Индекс урока или значение манифеста
     * @param array $entry Метаданные токена
     * @param array $rules Предварительно обработанные assertions
     * @return ?string Нарушенное ключевое слово
     */
    private function check_value(?json_document $document, int|array $instance, array $entry, array $rules): ?string {
        foreach (['const', 'enum'] as $keyword) {
            if (isset($rules[$keyword]) && !$this->matches_value($document, $instance, $entry, $rules[$keyword])) {
                return $keyword;
            }
        }
        switch ($entry['type']) {
            case 'object':
                if (isset($rules['maxProperties']) && $entry['childcount'] > $rules['maxProperties']) {
                    return 'maxProperties';
                }
                break;
            case 'array':
                if (isset($rules['minItems']) && $entry['childcount'] < $rules['minItems']) {
                    return 'minItems';
                }
                if (($rules['uniqueItems'] ?? false) && !$this->unique($instance)) {
                    return 'uniqueItems';
                }
                break;
            case 'string':
                return $this->check_string($document, $instance, $rules);
        }
        return null;
    }

    /**
     * Сравнивает JSON-скаляр с допустимыми значениями const или enum.
     *
     * @param ?json_document $document Читатель урока
     * @param int|array $instance Индекс урока или значение манифеста
     * @param array $entry Метаданные токена
     * @param list<null|bool|int|string> $allowed Поддержанные скаляры схемы
     * @return bool Совпадение хотя бы с одним допустимым значением
     */
    private function matches_value(?json_document $document, int|array $instance, array $entry, array $allowed): bool {
        return match ($entry['type']) {
            'null' => in_array(null, $allowed, true),
            'boolean' => in_array($entry['boolvalue'], $allowed, true),
            'string' => $this->compare_string_literals($document, $instance, $entry, $allowed),
            'number' => $this->compare_number_literals($document, $instance, $allowed),
            default => false,
        };
    }

    /**
     * Сравнивает строку с литералами схемы только при возможном совпадении.
     *
     * Одна декодированная последовательность занимает не больше шести исходных байтов
     * на байт UTF-8 плюс кавычки. Отсев длины сохраняет ограниченное чтение больших строк.
     *
     * @param ?json_document $document Читатель урока
     * @param int|array $instance Индекс урока или значение манифеста
     * @param array $entry Метаданные токена
     * @param array $allowed Поддержанные скаляры схемы
     * @return bool Совпадение с одним строковым литералом
     */
    private function compare_string_literals(?json_document $document, int|array $instance, array $entry, array $allowed): bool {
        if ($document === null) {
            return in_array($instance['value'], $allowed, true);
        }
        $span = $entry['end'] - $entry['start'];
        foreach ($allowed as $value) {
            if (is_string($value) && $span >= strlen($value) + 2 && $span <= 6 * strlen($value) + 2) {
                return in_array($document->string($instance), $allowed, true);
            }
        }
        return false;
    }

    /**
     * Сравнивает исходную числовую лексему с целыми литералами схемы.
     *
     * @param ?json_document $document Читатель урока
     * @param int|array $instance Индекс урока или значение манифеста
     * @param array $allowed Поддержанные скаляры схемы
     * @return bool Совпадение с одним числовым литералом
     */
    private function compare_number_literals(?json_document $document, int|array $instance, array $allowed): bool {
        $number = null;
        foreach ($allowed as $value) {
            if (is_int($value)) {
                $number ??= $this->read_number($document, $instance);
                if ($number === $this->number((string) $value)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Читает строку только для применимого ограничения её содержимого.
     *
     * @param ?json_document $document Читатель урока
     * @param int|array $instance Индекс урока или значение манифеста
     * @param array $rules Локальные assertions
     * @return ?string Нарушенное ключевое слово
     */
    private function check_string(?json_document $document, int|array $instance, array $rules): ?string {
        if (!isset($rules['minLength']) && !isset($rules['pattern']) && !isset($rules['format'])) {
            return null;
        }
        $value = $document === null ? $instance['value'] : $document->string($instance);
        if (isset($rules['minLength']) && mb_strlen($value, 'UTF-8') < $rules['minLength']) {
            return 'minLength';
        }
        if (isset($rules['pattern']) && !$this->matches_pattern($rules['pattern'], $value, $document !== null)) {
            return 'pattern';
        }
        if (isset($rules['format']) && !$this->valid_date_time($value)) {
            return 'format';
        }
        return null;
    }

    /**
     * Сравнивает элементы ограниченного манифеста по каноническим JSON-значениям.
     *
     * @param array $instance Контейнер манифеста с исходным указателем
     * @return bool Все элементы различны
     */
    private function unique(array $instance): bool {
        $seen = [];
        foreach ($instance['value'] as $position => $value) {
            $canonical = $this->canonical($value, $instance['pointer'] . '/' . $position);
            $digest = hash('sha256', $canonical, true);
            if (isset($seen[$digest]) && in_array($canonical, $seen[$digest], true)) {
                return false;
            }
            $seen[$digest][] = $canonical;
        }
        return true;
    }

    /**
     * Формирует инъективное представление JSON-значения с учётом числового равенства.
     *
     * @param mixed $value Значение ограниченного манифеста
     * @param string $pointer Указатель для точных числовых лексем
     * @return string Каноническое представление одного значения
     */
    private function canonical(mixed $value, string $pointer): string {
        $this->check_manifest_deadline();
        if (isset($this->manifestnumbers[$pointer]) || is_int($value) || is_float($value)) {
            return 'n' . serialize($this->read_number(null, ['value' => $value, 'pointer' => $pointer]));
        }
        if ($value instanceof \stdClass) {
            $members = get_object_vars($value);
            ksort($members, SORT_STRING);
            $result = 'o';
            foreach ($members as $key => $child) {
                $key = (string) $key;
                $result .= serialize($key) . $this->canonical($child, $pointer . '/' . $this->pointer_segment($key));
            }
            return $result . ';';
        }
        if (is_array($value)) {
            $result = 'a';
            foreach ($value as $position => $child) {
                $result .= $this->canonical($child, $pointer . '/' . $position);
            }
            return $result . ';';
        }
        return serialize($value);
    }

    /**
     * Читает числовую лексему из источника, сохраняющего все её разряды.
     *
     * @param ?json_document $document Читатель урока
     * @param int|array $instance Индекс урока или значение манифеста
     * @return array{negative:bool,digits:string,scale:string} Точное десятичное значение
     */
    private function read_number(?json_document $document, int|array $instance): array {
        if ($document !== null) {
            return $this->number($document->number_lexeme($instance));
        }
        $lexeme = $this->manifestnumbers[$instance['pointer']] ?? null;
        if ($lexeme === null && is_int($instance['value'])) {
            $lexeme = (string) $instance['value'];
        }
        if ($lexeme === null) {
            throw new \coding_exception('Missing original manifest number lexeme.');
        }
        return $this->number($lexeme);
    }

    /**
     * Убирает из коэффициента незначащие нули и сохраняет десятичный показатель строкой.
     *
     * @param string $lexeme Проверенная JSON-лексема
     * @return array{negative:bool,digits:string,scale:string} Знак, коэффициент, показатель степени десяти
     */
    private function number(string $lexeme): array {
        if (preg_match('/\A(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?\z/', $lexeme, $parts) !== 1) {
            throw new \coding_exception('Invalid original JSON number lexeme.');
        }
        $fraction = $parts[3] ?? '';
        $digits = ltrim($parts[2] . $fraction, '0');
        if ($digits === '') {
            return ['negative' => false, 'digits' => '0', 'scale' => '0'];
        }

        $coefficient = rtrim($digits, '0');
        $correction = strlen($digits) - strlen($coefficient) - strlen($fraction);
        return [
            'negative' => $parts[1] === '-',
            'digits' => $coefficient,
            'scale' => $this->shift_exponent($parts[4] ?? '0', $correction),
        ];
    }

    /**
     * Сдвигает десятичный показатель без материализации нулей значения.
     *
     * @param string $exponent Десятичный показатель с необязательным знаком
     * @param int $correction Разница числа цифр ограниченной лексемы
     * @return string Канонический знаковый показатель
     */
    private function shift_exponent(string $exponent, int $correction): string {
        $negative = $exponent[0] === '-';
        $digits = ltrim($exponent, '+-0');
        $digits = $digits === '' ? '0' : $digits;
        if (strlen($digits) < 18) {
            return (string) (($negative ? -(int) $digits : (int) $digits) + $correction);
        }

        $carry = $negative ? -$correction : $correction;
        for ($position = strlen($digits) - 1; $position >= 0 && $carry !== 0; $position--) {
            $digit = ord($digits[$position]) - 48 + ($carry % 10);
            $carry = intdiv($carry, 10);
            if ($digit < 0) {
                $digit += 10;
                $carry--;
            } else if ($digit > 9) {
                $digit -= 10;
                $carry++;
            }
            $digits[$position] = chr(48 + $digit);
        }
        $digits = $carry > 0 ? $carry . $digits : ltrim($digits, '0');
        return $negative ? '-' . $digits : $digits;
    }

    /**
     * Упорядочивает два канонических JSON-числа.
     *
     * @param array{negative:bool,digits:string,scale:string} $left Левое число
     * @param array{negative:bool,digits:string,scale:string} $right Правое число
     * @return int Знак результата сравнения
     */
    private function compare_numbers(array $left, array $right): int {
        if ($left['negative'] !== $right['negative']) {
            return $left['negative'] ? -1 : 1;
        }
        if ($left['digits'] === '0' || $right['digits'] === '0') {
            return ($right['digits'] === '0') <=> ($left['digits'] === '0');
        }

        $leftorder = $this->shift_exponent($left['scale'], strlen($left['digits']));
        $rightorder = $this->shift_exponent($right['scale'], strlen($right['digits']));
        $order = $this->compare_exponents($leftorder, $rightorder);
        if ($order === 0) {
            $order = strcmp($left['digits'], $right['digits']);
        }
        return $left['negative'] ? -$order : $order;
    }

    /**
     * Упорядочивает канонические десятичные показатели любой поддержанной длины.
     *
     * @param string $left Левый показатель
     * @param string $right Правый показатель
     * @return int Знак результата сравнения
     */
    private function compare_exponents(string $left, string $right): int {
        $leftnegative = $left[0] === '-';
        if ($leftnegative !== ($right[0] === '-')) {
            return $leftnegative ? -1 : 1;
        }
        $order = strlen($left) <=> strlen($right);
        if ($order === 0) {
            $order = strcmp($left, $right);
        }
        return $leftnegative ? -$order : $order;
    }

    /**
     * Приводит применяемый поднабор ECMAScript к UTF-8 выражению PCRE.
     *
     * @param string $pattern Исходное выражение из схемы
     * @return string Проверенное выражение PCRE
     */
    private function pattern(string $pattern): string {
        $pattern = str_replace('(?![\s\S])', '\z', $pattern);
        $translated = '';
        $inclass = false;
        for ($i = 0, $length = strlen($pattern); $i < $length; $i++) {
            $character = $pattern[$i];
            if ($character === '\\') {
                $escape = $pattern[++$i] ?? '';
                if ($escape === 'u') {
                    $hex = substr($pattern, $i + 1, 4);
                    $this->schema_condition(strlen($hex) === 4 && ctype_xdigit($hex), 'pattern');
                    $translated .= '\x{' . $hex . '}';
                    $i += 4;
                } else {
                    $translated .= $this->pattern_escape($escape, $inclass);
                }
                continue;
            }
            $inclass = match ($character) {
                '[' => true,
                ']' => false,
                default => $inclass,
            };
            $translated .= $character === '~' ? '\~' : $character;
        }
        $regex = '~' . $translated . '~uD';
        $this->schema_condition(@preg_match($regex, '') !== false, 'pattern');
        return $regex;
    }

    /**
     * Преобразует escape из поддержанного поднабора ECMAScript.
     *
     * @param string $escape Символ после обратной косой черты
     * @param bool $inclass Позиция внутри класса символов
     * @return string Синтаксически эквивалентный фрагмент PCRE
     */
    private function pattern_escape(string $escape, bool $inclass): string {
        if ($escape === 's') {
            return $inclass ? self::WHITESPACE : '[' . self::WHITESPACE . ']';
        }
        if ($escape === 'S' && !$inclass) {
            return '[^' . self::WHITESPACE . ']';
        }
        $this->schema_condition(in_array($escape, ['.', 't', 'r', 'n', 'z'], true), 'pattern');
        return '\\' . $escape;
    }

    /**
     * Отличает несовпадение от исчерпания ресурсов PCRE.
     *
     * @param string $regex Проверенное выражение из схемы
     * @param string $value Ограниченная строка
     * @param bool $lesson Контекст проверки урока
     * @return bool Строка соответствует образцу
     */
    private function matches_pattern(string $regex, string $value, bool $lesson): bool {
        $matched = preg_match($regex, $value);
        if ($matched === false) {
            $this->error(
                'importprofilelimit',
                $lesson ? 'lessonvalidate' : 'buildplan',
                $lesson ? 'lesson.json' : 'manifest.json',
                'pattern',
                $this->profile['maxscalarbytes'] ?? null,
            );
        }
        return $matched === 1;
    }

    /**
     * Проверяет RFC 3339 в применяемой обеими схемами форме UTC.
     *
     * @param string $value Исходная декодированная строка
     * @return bool Корректная григорианская дата и время
     */
    private function valid_date_time(string $value): bool {
        if (preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})Z\z/', $value, $fields) !== 1) {
            return false;
        }
        $year = (int) $fields[1];
        // Годы 0000 и 0400 эквивалентны по григорианскому календарю, а checkdate принимает годы от 1.
        if (!checkdate((int) $fields[2], (int) $fields[3], $year === 0 ? 400 : $year)) {
            return false;
        }
        if ((int) $fields[4] > 23 || (int) $fields[5] > 59) {
            return false;
        }
        return (int) $fields[6] < 60
            || ($fields[6] === '60' && $fields[4] === '23' && $fields[5] === '59' && isset(self::LEAP_SECONDS[substr($value, 0, 10)]));
    }

    /**
     * Привязывает контрольную точку к заданию, уроку, двум запечатанным файлам и версии схемы.
     *
     * @param json_document $document Читатель запечатанного индекса
     * @param string $schema Хеш исходной схемы
     * @return array Локаторы для операций и метаданные для сохранения
     */
    private function resource(json_document $document, string $schema): array {
        $source = $document->jsonpath;
        $layout = workspace_path::lesson($source, 'lessonvalidate');
        $index = rtrim(workspace_path::parent($source, 'lessonvalidate'), '/') . '/lesson-index.bin';
        $identity = [
            'job' => basename($layout['workdir']),
            'lesson' => $layout['lesson'],
            'pathhash' => hash('sha256', $source),
            'source' => $this->file_signature($source),
            'index' => $this->file_signature($index),
            'schema' => $schema,
        ];
        return $layout + ['identity' => $identity, 'source' => $source, 'index' => $index];
    }

    /**
     * Считывает идентичность локального обычного файла без перехода по ссылке.
     *
     * @param string $path Внутренний путь файла
     * @return array{dev:int,ino:int,size:int,mtime:int,ctime:int} Признаки неизменяемого файла
     */
    private function file_signature(string $path): array {
        $stat = workspace_path::file($path, 'lessonvalidate');
        if ($stat === false) {
            $this->lesson_error('importworkspacemissing', 'source');
        }
        return [
            'dev' => $stat['dev'], 'ino' => $stat['ino'], 'size' => $stat['size'], 'mtime' => $stat['mtime'], 'ctime' => $stat['ctime'],
        ];
    }

    /**
     * Проверяет точку и загружает только явно подтверждённый sidecar.
     *
     * @param json_document $document Читатель урока
     * @param array $resource Идентичность входа и каталог задания
     * @param array $nodes Адреса и операции схемы
     * @param array $cursor Подтверждённая точка входа
     * @return array{0:array,1:null|true|array} Стек и результат последнего кадра
     */
    private function restore(json_document $document, array $resource, array $nodes, array $cursor): array {
        $prior = $cursor['snapshotpieceid'];
        if ($prior === null) {
            if ($cursor['inputoffset'] !== 0 || $cursor['outputoffset'] !== 0 || $cursor['cursorstate'] !== null || $cursor['done']) {
                $this->lesson_error('importworkspacemissing', 'checkpoint');
            }
            return [[$this->frame($document->root(), 0, null)], null];
        }
        if (!is_int($prior) || $prior <= 0 || $cursor['cursorstate'] !== 'schema' || $cursor['outputoffset'] < 1) {
            $this->lesson_error('importworkspacemissing', 'checkpoint');
        }

        $path = $this->checkpoint_dir($resource['workdir'], false) . '/' . $prior . '.json';
        $limit = min($this->profile['maxworkbytes'] ?? PHP_INT_MAX, 4096 + $this->frame_limit($nodes) * 1024);
        $record = $this->read_checkpoint($path, $limit);
        $checkpoint = [
            'inputoffset' => $cursor['inputoffset'],
            'outputoffset' => $cursor['outputoffset'],
            'cursorstate' => $cursor['cursorstate'],
            'snapshotpieceid' => $prior,
            'done' => $cursor['done'],
        ];
        if (
            ($record['version'] ?? null) !== self::SNAPSHOT_VERSION || ($record['phase'] ?? null) !== 'lessonvalidate' ||
            ($record['identity'] ?? null) !== $resource['identity'] || ($record['checkpoint'] ?? null) !== $checkpoint
        ) {
            $this->lesson_error('importworkspacemissing', 'checkpoint');
        }
        $frames = $record['frames'] ?? null;
        $result = $record['result'] ?? null;
        $this->check_snapshot_state($frames, $result, $cursor['done'], $nodes);
        if ($this->input_offset($document, $frames) !== $cursor['inputoffset']) {
            $this->lesson_error('importworkspacemissing', 'checkpoint');
        }
        return [$frames, $result];
    }

    /**
     * Сверяет структуру стека и результаты до первого перехода из сохранённого состояния.
     *
     * @param mixed $frames Сохранённый стек
     * @param mixed $result Результат дочернего кадра
     * @param bool $done Признак завершения обхода
     * @param array $nodes Адреса и операции схемы
     */
    private function check_snapshot_state(mixed $frames, mixed $result, bool $done, array $nodes): void {
        if (!is_array($frames) || !array_is_list($frames) || count($frames) > $this->frame_limit($nodes)) {
            $this->lesson_error('importworkspacemissing', 'checkpoint');
        }
        if (($frames === []) !== $done || ($done && $result !== true)) {
            $this->lesson_error('importworkspacemissing', 'checkpoint');
        }
        if ($result !== null && $result !== true) {
            if (!is_array($result) || !is_string($result['keyword'] ?? null) || !is_string($result['pointer'] ?? null)) {
                $this->lesson_error('importworkspacemissing', 'checkpoint');
            }
        }
        foreach ($frames as $frame) {
            if (!$this->valid_frame($frame, $nodes)) {
                $this->lesson_error('importworkspacemissing', 'checkpoint');
            }
        }
    }

    /**
     * Проверяет типы и диапазоны сохранённых координат кадра.
     *
     * @param mixed $frame Сохранённый кадр
     * @param array $nodes Адреса и операции схемы
     * @return bool Кадр имеет поддерживаемую форму
     */
    private function valid_frame(mixed $frame, array $nodes): bool {
        if (!is_array($frame) || array_keys($frame) !== array_keys($this->frame(0, 0, null))) {
            return false;
        }
        $limit = $this->profile['maxtokens'] ?? PHP_INT_MAX;
        return is_int($frame['instance']) && $frame['instance'] >= 0 && $frame['instance'] < $limit
            && is_int($frame['node']) && isset($nodes[$frame['node']])
            && is_int($frame['pc']) && $frame['pc'] >= 0 && $frame['pc'] <= count($nodes[$frame['node']])
            && ($frame['next'] === null || (is_int($frame['next']) && $frame['next'] >= -1 && $frame['next'] < $limit))
            && is_int($frame['position']) && $frame['position'] >= 0
            && is_int($frame['matches']) && $frame['matches'] >= 0 && $frame['matches'] <= $frame['position']
            && is_array($frame['missing']) && $frame['keys'] === null
            && ($frame['edge'] === null || is_string($frame['edge']) || (is_int($frame['edge']) && $frame['edge'] >= 0));
    }

    /**
     * Вычисляет верхнюю границу кадрам, между уровнями экземпляра работает конечный граф подсхем.
     *
     * @param array $nodes Узлы схемы
     * @return int Максимальный размер стека для профиля
     */
    private function frame_limit(array $nodes): int {
        return (($this->profile['maxdepth'] ?? 512) + 2) * count($nodes);
    }

    /**
     * Вычисляет исходный байтовый офсет следующего фрейма обхода.
     *
     * @param json_document $document Читатель урока
     * @param array $frames Рабочий стек
     * @return int Байтовая координата текущего шага
     */
    private function input_offset(json_document $document, array $frames): int {
        if ($frames === []) {
            return $document->entry($document->root())['end'];
        }
        $frame = $frames[array_key_last($frames)];
        $index = $frame['next'] !== null && $frame['next'] >= 0 ? $frame['next'] : $frame['instance'];
        return $document->entry($index)['start'];
    }

    /**
     * Открывает только локальный каталог checkpoint проверенного spool.
     *
     * @param string $workdir Рабочий каталог задания
     * @param bool $create Создать при первой записи
     * @return string Путь каталога
     */
    private function checkpoint_dir(string $workdir, bool $create): string {
        $path = rtrim($workdir, '/') . '/checkpoint';
        if ($create) {
            workspace_path::create_directory($path, 'lessonvalidate');
        } else if (workspace_path::directory($path, 'lessonvalidate') === null) {
            $this->lesson_error('importworkspacemissing', 'checkpoint');
        }
        return $path;
    }

    /**
     * Читает проверяемую копию checkpoint с ограничением на размер до загрузки.
     *
     * @param string $path Путь подтверждённого sidecar
     * @param int $limit Верхняя граница размера sidecar
     * @return array Распакованная запись с проверенным хешем
     */
    private function read_checkpoint(string $path, int $limit): array {
        $stat = workspace_path::file($path, 'lessonvalidate');
        if ($stat === false || $stat['size'] < 1 || $stat['size'] > $limit) {
            $this->lesson_error('importworkspacemissing', 'checkpoint');
        }
        $stream = workspace_path::open($path, 'rb', 'lessonvalidate');
        try {
            $real = fstat($stream);
            if ($real === false) {
                $this->lesson_error('importio', 'checkpoint');
            }
            if (!workspace_path::same_file($stat, $real) || $stat['size'] !== $real['size']) {
                $this->lesson_error('importworkspacemissing', 'checkpoint');
            }
            $json = @stream_get_contents($stream, $stat['size'] + 1);
            if ($json === false) {
                $this->lesson_error('importio', 'checkpoint');
            }
            if (strlen($json) !== $stat['size']) {
                $this->lesson_error('importworkspacemissing', 'checkpoint');
            }
        } finally {
            fclose($stream);
        }
        return $this->decode_checkpoint($json);
    }

    /**
     * Сверяет целостность сериализованного стека.
     *
     * @param string $json Байты sidecar
     * @return array Запись без контрольного хеша
     */
    private function decode_checkpoint(string $json): array {
        try {
            $record = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->lesson_error('importworkspacemissing', 'checkpoint');
        }
        if (!is_array($record) || !is_string($record['checksum'] ?? null)) {
            $this->lesson_error('importworkspacemissing', 'checkpoint');
        }
        $checksum = $record['checksum'];
        unset($record['checksum']);
        if (!hash_equals(hash('sha256', $this->snapshot_json($record)), $checksum)) {
            $this->lesson_error('importworkspacemissing', 'checkpoint');
        }
        return $record;
    }

    /**
     * Сохраняет подтверждаемую порцию отдельно от входной контрольной точки.
     *
     * @param array $resource Идентичность входа и каталог задания
     * @param array $checkpoint Выходная контрольная точка
     * @param array $frames Следующий стек
     * @param null|true|array $result Результат последнего кадра
     * @param int $deadline Абсолютная граница hrtime
     */
    private function save(array $resource, array $checkpoint, array $frames, true|array|null $result, int $deadline): void {
        $record = [
            'version' => self::SNAPSHOT_VERSION, 'phase' => 'lessonvalidate', 'identity' => $resource['identity'],
            'checkpoint' => $checkpoint, 'frames' => $frames, 'result' => $result,
        ];
        $record['checksum'] = hash('sha256', $this->snapshot_json($record));
        $json = $this->snapshot_json($record);
        $target = $this->checkpoint_dir($resource['workdir'], true) . '/' . $checkpoint['snapshotpieceid'] . '.json';
        $partial = $target . '.part';
        // ID текущей порции отличается от подтверждённого ID. Здесь может остаться хвост до DB commit.
        foreach ([$partial, $target] as $unconfirmed) {
            if (workspace_path::file($unconfirmed, 'lessonvalidate') !== false && !@unlink($unconfirmed)) {
                $this->lesson_error('importio', 'checkpoint');
            }
        }
        $this->admit_workspace($resource, strlen($json), $deadline);
        $this->write_checkpoint($partial, $target, $json, $deadline);
    }

    /**
     * Возвращает стабильную сериализацию версии контрольной точки.
     *
     * @param array $record Запись контрольной точки
     * @return string JSON для записи и хеширования
     */
    private function snapshot_json(array $record): string {
        return json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Сверяет совокупный размер локальных артефактов текущего задания под блокировкой B.
     *
     * @param array $resource Входные файлы и рабочий каталог
     * @param int $bytes Размер новой временной копии
     * @param int $deadline Абсолютная граница hrtime
     */
    private function admit_workspace(array $resource, int $bytes, int $deadline): void {
        if (!isset($this->profile['maxworkbytes'])) {
            return;
        }
        $remaining = $this->profile['maxworkbytes'] - $bytes;
        if ($resource['managed']) {
            $this->subtract_work_bytes($resource['workdir'], 3, $remaining, $deadline);
        } else {
            // Reader автономного урока делит каталог только со своими исходниками и checkpoint.
            $checkpoint = rtrim($resource['workdir'], '/') . '/checkpoint';
            foreach ([$resource['source'], $resource['index'], $checkpoint] as $path) {
                $this->subtract_work_bytes($path, 1, $remaining, $deadline);
            }
        }
    }

    /**
     * Учитывает файлы spool по фиксированной глубине каталога, не переходя по symlink.
     *
     * @param string $path Внутренний путь рабочего артефакта
     * @param int $depth Оставшаяся допустимая глубина каталогов
     * @param int $remaining Остаток байтов профиля, изменяется на месте
     * @param int $deadline Абсолютная граница hrtime
     */
    private function subtract_work_bytes(string $path, int $depth, int &$remaining, int $deadline): void {
        $this->check_deadline($deadline);
        $stat = workspace_path::node($path, 'lessonvalidate');
        if ($stat === null) {
            $this->lesson_error('importio', 'checkpoint');
        }
        $type = $stat['mode'] & 0170000;
        if ($type === 0100000) {
            $remaining -= $stat['size'];
            if ($remaining < 0) {
                $this->lesson_error('importprofilelimit', 'workspacebytes', $this->profile['maxworkbytes']);
            }
            return;
        }
        if ($type !== 0040000 || $depth === 0) {
            $this->lesson_error('importworkspacemissing', 'checkpoint');
        }
        workspace_path::check_directory($path, $stat, 'lessonvalidate');
        $dir = @opendir($path);
        if ($dir === false) {
            $this->lesson_error('importio', 'checkpoint');
        }
        try {
            while (($name = readdir($dir)) !== false) {
                if ($name !== '.' && $name !== '..') {
                    $this->subtract_work_bytes($path . '/' . $name, $depth - 1, $remaining, $deadline);
                }
            }
        } finally {
            closedir($dir);
        }
    }

    /**
     * Синхронизирует временный файл перед атомарным запечатыванием новой точки.
     *
     * @param string $partial Путь незапечатанного состояния
     * @param string $target Путь готового sidecar
     * @param string $json Байты нового состояния
     * @param int $deadline Абсолютная граница hrtime
     */
    private function write_checkpoint(string $partial, string $target, string $json, int $deadline): void {
        $stream = workspace_path::open($partial, 'x+b', 'lessonvalidate');
        try {
            if (@fwrite($stream, $json) !== strlen($json) || !@fflush($stream) || !@fsync($stream)) {
                $this->lesson_error('importio', 'checkpoint');
            }
        } finally {
            fclose($stream);
        }
        $this->check_deadline($deadline);
        if (workspace_path::file($partial, 'lessonvalidate') === false) {
            $this->lesson_error('importworkspacemissing', 'checkpoint');
        }
        workspace_path::file($target, 'lessonvalidate');
        if (!@rename($partial, $target)) {
            $this->lesson_error('importio', 'checkpoint');
        }
    }

    /**
     * Диагностирует превышение дедлайна допущенной единицей работы.
     *
     * @param int $deadline Абсолютная граница hrtime
     */
    private function check_deadline(int $deadline): void {
        if (hrtime(true) >= $deadline) {
            $this->lesson_error('importprofilelimit', 'budget');
        }
    }

    /** Проверяет дедлайн обхода и сравнения элементов манифеста. */
    private function check_manifest_deadline(): void {
        if (hrtime(true) >= $this->manifestdeadline) {
            $this->error('importprofilelimit', 'buildplan', 'manifest.json', 'budget');
        }
    }

    /**
     * Возвращает ограниченную диагностику нарушения схемы.
     *
     * @param string $operation Фаза импорта
     * @param string $entryname Безопасное служебное имя JSON
     * @param array{keyword:string,pointer:string} $result Схемная причина и указатель
     */
    private function invalid(string $operation, string $entryname, array $result): never {
        $this->error('jsonschemainvalid', $operation, $entryname, $result['keyword'], null, $result['pointer']);
    }

    /**
     * Возвращает диагностику рабочей области или профиля в фазе урока.
     *
     * @param string $code Ключ строки
     * @param string $reason Код причины
     * @param ?int $limit Числовой предел профиля
     */
    private function lesson_error(string $code, string $reason, ?int $limit = null): never {
        $this->error($code, 'lessonvalidate', 'lesson.json', $reason, $limit);
    }

    /**
     * Формирует исключение по контракту локализации B без вывода входных значений.
     *
     * @param string $code Ключ строки
     * @param string $operation Фаза импорта
     * @param string $entryname Безопасное служебное имя JSON
     * @param string $reason Служебный код причины
     * @param ?int $limit Числовой предел профиля
     * @param string $pointer Ограниченный указатель на значение
     */
    private function error(
        string $code,
        string $operation,
        string $entryname,
        string $reason,
        ?int $limit = null,
        string $pointer = '',
    ): never {
        throw new \moodle_exception($code, 'mod_smoothlingua', '', (object) [
            'operation' => $operation,
            'entryname' => $entryname,
            'pointer' => $pointer,
            'limit' => $limit,
            'reason' => $reason,
        ]);
    }
}
