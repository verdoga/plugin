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

namespace mod_smoothlingua\local\content;

/**
 * Разбирает тело multifill и формирует отображаемый текст с позициями полей.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class multifill_markup {
    /** @var int Начало диапазона sortindex для байтовых позиций пропусков. */
    public const int GAP_SORT_BASE = 268435456;

    /** @var string Обозначение пропуска в тексте и отдельной записи поля. */
    public const string PLACEHOLDER = '_____';

    /**
     * Лениво разбирает исходные байты, останавливаясь на первой ошибке.
     *
     * @param string $text Исходное тело в UTF-8.
     * @param int $offset Байтовая позиция начала разбора.
     * @param bool $inchain Позиция указывает на открывающую скобку следующего ответа.
     * @return \Generator<int, array{kind:'text',start:int,end:int}|array{kind:'gap',start:int,end:int,marked:bool}|
     *     array{kind:'answer',start:int,end:int,value:string,more:bool}|
     *     array{kind:'error',start:int,end:int,reason:string,gapstart:int}>
     * @throws \UnexpectedValueException При позиции вне источника или отсутствии ожидаемой открывающей скобки.
     */
    public static function tokens(string $text, int $offset = 0, bool $inchain = false): \Generator {
        $length = strlen($text);
        if ($offset < 0 || $offset > $length || ($inchain && ($text[$offset] ?? '') !== '{')) {
            throw new \UnexpectedValueException('Invalid SmoothLingua multifill token offset.');
        }

        $gapstart = $offset;
        while ($offset < $length) {
            if ($inchain) {
                $pair = self::answer_token($text, $offset, $gapstart);
                yield $pair;
                if ($pair['kind'] === 'error') {
                    return;
                }
                $inchain = $pair['more'];
                $offset = $pair['end'];
                continue;
            }

            $gapstart = self::next_underscore_run($text, $offset);
            if ($gapstart > $offset) {
                yield ['kind' => 'text', 'start' => $offset, 'end' => $gapstart];
            }
            if ($gapstart === $length) {
                return;
            }

            $offset = $gapstart + strspn($text, '_', $gapstart);
            if ($offset - $gapstart !== strlen(self::PLACEHOLDER)) {
                yield self::error_token('underscorelength', $gapstart, $offset, $gapstart);
                return;
            }
            $inchain = ($text[$offset] ?? '') === '{';
            yield ['kind' => 'gap', 'start' => $gapstart, 'end' => $offset, 'marked' => $inchain];
        }
    }

    /**
     * Сохраняет сырые байты текста и пропусков, исключая служебные пары с ответами.
     *
     * @param string $text Исходное тело в UTF-8.
     * @return array{ordinary:bool,marked:bool,text:string,error:?array{reason:string,byteoffset:int,line:int,column:int}}
     */
    public static function analyse(string $text): array {
        $result = ['ordinary' => false, 'marked' => false, 'text' => '', 'error' => null];
        foreach (self::tokens($text) as $token) {
            if ($token['kind'] === 'error') {
                $result['error'] = self::diagnostic($text, $token['reason'], $token['gapstart']);
                break;
            }
            if ($token['kind'] === 'answer') {
                continue;
            }
            if ($token['kind'] === 'gap') {
                $result[$token['marked'] ? 'marked' : 'ordinary'] = true;
            }
            $result['text'] .= substr($text, $token['start'], $token['end'] - $token['start']);
        }
        return $result;
    }

    /**
     * Проецирует собственные данные опубликованной ноды с адресами полей в отображаемых байтах.
     *
     * @param revision_format $format Поддерживаемый формат ревизии в существующем вызове.
     * @param bool|null $checkable Опубликованный признак встроенных полей.
     * @param list<array{sortindex:int,datatype:string,datarole:?string,hint:?string,value:string|array|null}> $data
     *     Данные ноды в авторском порядке, включая непосредственные служебные строки подготовки.
     * @return array{data:list<array>,gaps:list<array{sortindex:int,inputindex:int,byteoffset:int}>}
     * @throws \UnexpectedValueException При повреждённой разметке или противоречивых координатах ноды.
     */
    public static function project_display(revision_format $format, ?bool $checkable, array $data): array {
        $inline = $checkable === true;
        [$parts, $bodies, $offsets] = self::display_parts($inline, $data);
        if ($inline && (count($bodies) !== 1 || $offsets === [])) {
            throw new \UnexpectedValueException('Invalid SmoothLingua prepared multifill bodies or gaps.');
        }

        $gaps = [];
        foreach ($bodies as $index) {
            $text = $parts[$index]['value'] ?? '';
            if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) {
                throw new \UnexpectedValueException('Invalid SmoothLingua multifill body.');
            }
            self::validate_prepared_body($text, $offsets, $inline);
            $projected = self::project_body($text, $offsets, indentedanswer: true);
            $parts[$index]['value'] = $projected['text'];
            if ($inline) {
                foreach ($projected['gapoffsets'] as $byteoffset) {
                    $gaps[] = [
                        'sortindex' => $parts[$index]['sortindex'],
                        'inputindex' => count($gaps) + 1,
                        'byteoffset' => $byteoffset,
                    ];
                }
            }
        }
        if ($inline && $gaps === []) {
            throw new \UnexpectedValueException('Missing SmoothLingua multifill gaps.');
        }
        return ['data' => $parts, 'gaps' => $gaps];
    }

    /**
     * Делит публичные тела на литеральный текст и адреса полей до экранирования или нормализации строк.
     *
     * @param list<array{sortindex:int,datatype:string,datarole:?string,value:string|array|null}> $data Публичные части.
     * @param list<array{sortindex:int,inputindex:int,byteoffset:int}> $gaps Публичные координаты в байтах.
     * @return list<array{sourceindex:int,sortindex:int,segments:list<array{text:string}|array{inputindex:int}>}>
     * @throws \UnexpectedValueException При отсутствующих или несогласованных телах и координатах.
     */
    public static function display_segments(array $data, array $gaps): array {
        $bodies = self::display_bodies($data);
        $bybody = self::gap_positions($bodies, $gaps);
        $parts = [];
        foreach ($bodies as $position => [$index, $body]) {
            $parts[] = [
                'sourceindex' => $index,
                'sortindex' => $position,
                'segments' => self::body_segments($body, $bybody[$position] ?? []),
            ];
        }
        return $parts;
    }

    /**
     * Индексирует только прямые текстовые тела по авторской позиции.
     *
     * @param list<array{sortindex:int,datatype:string,datarole:?string,value:string|array|null}> $data Публичные части.
     * @return array<int, array{int,string}> Исходные индексы и тексты в авторском порядке.
     */
    private static function display_bodies(array $data): array {
        $bodies = [];
        foreach ($data as $index => $entry) {
            if ($entry['datatype'] !== 'text' || $entry['datarole'] !== 'body') {
                continue;
            }
            $position = $entry['sortindex'];
            if (!is_string($entry['value']) || isset($bodies[$position])) {
                throw new \UnexpectedValueException('Invalid SmoothLingua multifill display body.');
            }
            $bodies[$position] = [$index, $entry['value']];
        }
        return $bodies;
    }

    /**
     * Проверяет непрерывность адресов, порядок и точные байты всех пропусков.
     *
     * @param array<int, array{int,string}> $bodies Текстовые части по sortindex.
     * @param list<array{sortindex:int,inputindex:int,byteoffset:int}> $gaps Публичные координаты.
     * @return array<int, list<array{sortindex:int,inputindex:int,byteoffset:int}>> Координаты по телу.
     */
    private static function gap_positions(array $bodies, array $gaps): array {
        if ($gaps === [] || !array_is_list($gaps)) {
            throw new \UnexpectedValueException('Invalid SmoothLingua multifill display gaps.');
        }
        $bybody = [];
        $lastposition = null;
        $end = 0;
        $width = strlen(self::PLACEHOLDER);
        foreach ($gaps as $index => $gap) {
            $position = $gap['sortindex'] ?? null;
            $offset = $gap['byteoffset'] ?? null;
            if (!is_int($position) || !is_int($offset) || ($gap['inputindex'] ?? null) !== $index + 1
                    || !isset($bodies[$position])
                    || ($lastposition !== null && $position < $lastposition)) {
                throw new \UnexpectedValueException('Invalid SmoothLingua multifill display gap address.');
            }
            if ($offset < ($position === $lastposition ? $end : 0)
                    || substr($bodies[$position][1], $offset, $width) !== self::PLACEHOLDER) {
                throw new \UnexpectedValueException('Invalid SmoothLingua multifill display gap offset.');
            }
            $bybody[$position][] = $gap;
            $lastposition = $position;
            $end = $offset + $width;
        }
        return $bybody;
    }

    /**
     * Выделяет поля только по проверенным координатам, оставляя прочие подчёркивания в тексте.
     *
     * @param string $body Публичное тело без повторного разбора разметки.
     * @param list<array{sortindex:int,inputindex:int,byteoffset:int}> $gaps Координаты в этом теле.
     * @return list<array{text:string}|array{inputindex:int}> Сегменты одного тела.
     */
    private static function body_segments(string $body, array $gaps): array {
        $segments = [];
        $cursor = 0;
        foreach ($gaps as $gap) {
            $offset = $gap['byteoffset'];
            if ($cursor < $offset) {
                $segments[] = ['text' => substr($body, $cursor, $offset - $cursor)];
            }
            $segments[] = ['inputindex' => $gap['inputindex']];
            $cursor = $offset + strlen(self::PLACEHOLDER);
        }
        if ($cursor < strlen($body)) {
            $segments[] = ['text' => substr($body, $cursor)];
        }
        return $segments;
    }

    /**
     * Сохраняет авторские позиции видимых частей и собирает координаты подготовленных полей.
     *
     * @param bool $inline В ноде есть встроенные поля.
     * @param list<array> $data Данные в авторском порядке.
     * @return array{list<array>,list<int>,list<int>} Видимые части, индексы текстовых тел и сырые координаты.
     */
    private static function display_parts(bool $inline, array $data): array {
        $parts = [];
        $bodies = [];
        $offsets = [];
        foreach ($data as $entry) {
            if ($entry['datarole'] === 'gap') {
                if (
                    !$inline || $entry['datatype'] !== 'text' || $entry['value'] !== self::PLACEHOLDER || !is_int($entry['sortindex'])
                    || $entry['sortindex'] < self::GAP_SORT_BASE
                ) {
                    throw new \UnexpectedValueException('Invalid SmoothLingua prepared multifill gap.');
                }
                $offsets[] = $entry['sortindex'] - self::GAP_SORT_BASE;
                continue;
            }
            if ($entry['datarole'] === 'multifillpart') {
                if ($entry['datatype'] !== 'text') {
                    throw new \UnexpectedValueException('Invalid SmoothLingua prepared multifill part.');
                }
                if ($entry['hint'] === null || $entry['hint'] === '') {
                    continue;
                }
                $entry['datarole'] = 'hint';
                $entry['value'] = $entry['hint'];
                $entry['hint'] = '';
            }
            if ($entry['datarole'] === 'body' && $entry['datatype'] === 'text') {
                $bodies[] = count($parts);
            }
            $parts[] = self::visible_data($entry);
        }
        return [$parts, $bodies, $offsets];
    }

    /**
     * Оставляет разрешённые поля видимой части, сохраняя собственную структуру коллекций.
     *
     * @param array $entry Видимая часть.
     * @return array{sortindex:int,datatype:string,datarole:?string,hint:?string,value:string|array|null}
     */
    private static function visible_data(array $entry): array {
        if ($entry['datarole'] === 'gap' || $entry['datarole'] === 'multifillpart') {
            throw new \UnexpectedValueException('Invalid SmoothLingua nested multifill preparation data.');
        }
        return [
            'sortindex' => $entry['sortindex'],
            'datatype' => $entry['datatype'],
            'datarole' => $entry['datarole'],
            'hint' => $entry['hint'],
            'value' => $entry['datatype'] === 'collection' ? array_map(self::visible_data(...), $entry['value']) : $entry['value'],
        ];
    }

    /**
     * Проверяет покрытие исходных серий полями и отсутствие оставшихся служебных цепочек.
     *
     * @param string $text Подготовленное тело в UTF-8.
     * @param list<int> $offsets Сырые координаты в порядке хранения.
     * @param bool $inline В ноде есть встроенные поля.
     */
    private static function validate_prepared_body(string $text, array $offsets, bool $inline): void {
        $length = strlen($text);
        $width = strlen(self::PLACEHOLDER);
        $index = 0;
        for ($run = self::next_underscore_run($text, 0); $run < $length; $run = self::next_underscore_run($text, $end)) {
            $end = $run + strspn($text, '_', $run);
            if (!$inline) {
                // После удаления цепочек маркеры могут стоять подряд, в том числе перед одиночным литералом.
                $remainder = ($end - $run) % $width;
                if ($remainder > 1 || ($remainder === 0 && ($text[$end] ?? '') === '{')) {
                    throw new \UnexpectedValueException('Invalid SmoothLingua prepared multifill markup.');
                }
                continue;
            }
            while (($offsets[$index] ?? $length) < $end) {
                $offset = $offsets[$index++];
                if ($offset < $run || $offset - $run > 1 || $offset + $width > $end) {
                    throw new \UnexpectedValueException('Invalid SmoothLingua prepared multifill gap offset.');
                }
                $run = $offset + $width;
                if (($text[$run] ?? '') === '{') {
                    throw new \UnexpectedValueException('Unexpected SmoothLingua prepared multifill answer chain.');
                }
            }
            if ($end - $run > 1) {
                throw new \UnexpectedValueException('Missing SmoothLingua prepared multifill gap.');
            }
        }
        if ($index !== count($offsets)) {
            throw new \UnexpectedValueException('Invalid SmoothLingua prepared multifill gap offset.');
        }
    }

    /**
     * Снимает экранирование и переводит подтверждённые позиции в отображаемые байты.
     *
     * @param string $text Хранимое тело в UTF-8.
     * @param list<int> $gapoffsets Возрастающие байтовые позиции полей.
     * @param bool $indentedanswer Разрешён отступ перед литеральным именем @answer.
     * @return array{text:string,gapoffsets:list<int>}
     * @throws \UnexpectedValueException При несогласованной позиции поля.
     */
    public static function project_body(string $text, array $gapoffsets, bool $indentedanswer = false): array {
        if (!array_is_list($gapoffsets)) {
            throw new \UnexpectedValueException('Invalid SmoothLingua multifill gap offsets.');
        }

        $length = strlen($text);
        $cursor = 0;
        $slicestart = 0;
        $projected = '';
        $positions = [];
        $gapindex = 0;
        $gap = self::next_gap_offset($gapoffsets, $gapindex, $length);
        while ($cursor < $length) {
            if ($cursor > $gap) {
                break;
            }
            if ($cursor === $gap) {
                if (substr_compare($text, self::PLACEHOLDER, $gap, strlen(self::PLACEHOLDER)) !== 0) {
                    break;
                }
                $positions[] = strlen($projected) + $gap - $slicestart;
                $cursor += strlen(self::PLACEHOLDER);
                $gap = self::next_gap_offset($gapoffsets, ++$gapindex, $length);
                continue;
            }

            $cursor += strcspn($text, '\\', $cursor, $gap - $cursor);
            if ($cursor === $gap) {
                continue;
            }
            $end = self::projected_escape_end($text, $cursor, $indentedanswer);
            if ($end > $cursor + 1) {
                $projected .= substr($text, $slicestart, $cursor - $slicestart);
                $slicestart = $cursor + 1;
            }
            $cursor = $end;
        }

        if ($gapindex !== count($gapoffsets)) {
            throw new \UnexpectedValueException('Invalid SmoothLingua multifill gap offset.');
        }
        return ['text' => $projected . substr($text, $slicestart), 'gapoffsets' => $positions];
    }

    /**
     * Находит начало следующей неэкранированной серии из двух и более подчёркиваний.
     *
     * @param string $text Исходное тело.
     * @param int $offset Начало поиска.
     * @return int Начало серии или длина тела.
     */
    private static function next_underscore_run(string $text, int $offset): int {
        $length = strlen($text);
        while ($offset < $length) {
            $offset += strcspn($text, '\\_', $offset);
            $byte = $text[$offset] ?? '';
            if ($byte === '' || ($byte === '_' && ($text[$offset + 1] ?? '') === '_')) {
                return $offset;
            }
            $offset = $byte === '\\' ? self::body_escape_end($text, $offset) : $offset + 1;
        }
        return $offset;
    }

    /**
     * Разбирает одну пару, сохраняя значение ответа после снятия экранирования.
     *
     * @param string $text Исходное тело.
     * @param int $start Позиция открывающей скобки.
     * @param int $gapstart Позиция начала пропуска при полном разборе.
     * @return array{kind:'answer',start:int,end:int,value:string,more:bool}|
     *     array{kind:'error',start:int,end:int,reason:string,gapstart:int}
     */
    private static function answer_token(string $text, int $start, int $gapstart): array {
        $cursor = $start + 1;
        $slicestart = $cursor;
        $value = '';
        while (true) {
            $cursor += strcspn($text, "\\{}\r\n", $cursor);
            $byte = $text[$cursor] ?? '';
            if ($byte !== '\\') {
                break;
            }
            if (self::is_escaped_sign($text[$cursor + 1] ?? '')) {
                $value .= substr($text, $slicestart, $cursor - $slicestart);
                $slicestart = ++$cursor;
            }
            $cursor++;
        }

        $end = $cursor + ($byte === '' ? 0 : 1);
        if ($byte !== '}') {
            $reason = match ($byte) {
                '' => 'unclosedanswer',
                '{' => 'nestedbrace',
                default => 'multilineanswer',
            };
            return self::error_token($reason, $start, $end, $gapstart);
        }
        $value .= substr($text, $slicestart, $cursor - $slicestart);
        if (preg_match('/\A\p{White_Space}*\z/u', $value) === 1) {
            return self::error_token('emptyanswer', $start, $end, $gapstart);
        }
        return ['kind' => 'answer', 'start' => $start, 'end' => $end, 'value' => $value, 'more' => ($text[$end] ?? '') === '{'];
    }

    /**
     * Описывает ошибку вместе с интервалом повреждённой лексемы.
     *
     * @param string $reason Машинная причина.
     * @param int $start Начало повреждённой лексемы.
     * @param int $end Позиция за прочитанной частью лексемы.
     * @param int $gapstart Начало пропуска или неправильной серии подчёркиваний.
     * @return array{kind:'error',start:int,end:int,reason:string,gapstart:int}
     */
    private static function error_token(string $reason, int $start, int $end, int $gapstart): array {
        return ['kind' => 'error', 'start' => $start, 'end' => $end, 'reason' => $reason, 'gapstart' => $gapstart];
    }

    /**
     * Определяет строку и столбец ошибки по байтовой позиции в исходном UTF-8.
     *
     * @param string $text Исходное тело.
     * @param string $reason Машинная причина.
     * @param int $offset Байтовая позиция пропуска.
     * @return array{reason:string,byteoffset:int,line:int,column:int}
     */
    private static function diagnostic(string $text, string $reason, int $offset): array {
        $prefix = str_replace(["\r\n", "\r"], "\n", substr($text, 0, $offset));
        $lastlf = strrpos($prefix, "\n");
        $length = strlen($prefix);
        $column = 1;
        for ($position = $lastlf === false ? 0 : $lastlf + 1; $position < $length; $position++) {
            // Продолжающие байты UTF-8 принадлежат уже посчитанному символу.
            if ((ord($prefix[$position]) & 0xc0) !== 0x80) {
                $column++;
            }
        }
        return ['reason' => $reason, 'byteoffset' => $offset, 'line' => substr_count($prefix, "\n") + 1, 'column' => $column];
    }

    /**
     * Проверяет знак с общим для текста и ответа правилом экранирования.
     *
     * @param string $byte Байт после косой черты или пустая строка на EOF.
     * @return bool Можно снять косую перед знаком.
     */
    private static function is_escaped_sign(string $byte): bool {
        return $byte === '\\' || $byte === '{' || $byte === '}';
    }

    /**
     * Находит конец обычной экранированной последовательности в теле.
     *
     * @param string $text Тело.
     * @param int $slash Позиция косой черты.
     * @return int Позиция после последовательности или после одиночной косой черты.
     */
    private static function body_escape_end(string $text, int $slash): int {
        $next = $slash + 1;
        $byte = $text[$next] ?? '';
        if (self::is_escaped_sign($byte)) {
            return $next + 1;
        }
        if ($byte === '_' && ($text[$next + 1] ?? '') === '_') {
            return $next + strspn($text, '_', $next);
        }
        return $next;
    }

    /**
     * Учитывает литеральное имя @answer в первой позиции строки при проекции тела.
     *
     * @param string $text Хранимое тело.
     * @param int $slash Позиция косой черты.
     * @param bool $indentedanswer Разрешён отступ перед литеральным именем @answer.
     * @return int Позиция после последовательности или после одиночной косой черты.
     */
    private static function projected_escape_end(string $text, int $slash, bool $indentedanswer): int {
        $next = $slash + 1;
        $end = self::body_escape_end($text, $slash);
        if ($end !== $next || ($text[$next] ?? '') !== '@') {
            return $end;
        }
        $name = '@answer';
        $nameend = $next + strlen($name);
        if (substr_compare($text, $name, $next, strlen($name), true) !== 0 || !self::has_name_boundary($text, $nameend)) {
            return $end;
        }
        $start = $slash;
        if ($indentedanswer) {
            while ($start > 0 && ($text[$start - 1] === ' ' || $text[$start - 1] === "\t")) {
                $start--;
            }
        }
        return $start === 0 || $text[$start - 1] === "\n" || ($indentedanswer && $text[$start - 1] === "\r") ? $nameend : $end;
    }

    /**
     * Проверяет, завершает ли имя пробельный символ или конец тела.
     *
     * @param string $text Хранимое тело.
     * @param int $offset Позиция за именем.
     * @return bool Имя отделено от последующего текста.
     */
    private static function has_name_boundary(string $text, int $offset): bool {
        if ($offset === strlen($text)) {
            return true;
        }
        // Проверяем только первый Unicode-символ после имени.
        $byte = ord($text[$offset]);
        $length = match (true) {
            $byte < 0x80 => 1,
            $byte < 0xe0 => 2,
            $byte < 0xf0 => 3,
            default => 4,
        };
        return preg_match('/\A\p{White_Space}\z/u', substr($text, $offset, $length)) === 1;
    }

    /**
     * Возвращает очередную позицию поля или границу тела после последнего поля.
     *
     * @param list<int> $gapoffsets Позиции полей в хранимом теле.
     * @param int $index Номер позиции в списке.
     * @param int $length Длина хранимого тела в байтах.
     * @return int Позиция поля или конца тела.
     * @throws \UnexpectedValueException При недопустимом типе или значении позиции.
     */
    private static function next_gap_offset(array $gapoffsets, int $index, int $length): int {
        if ($index === count($gapoffsets)) {
            return $length;
        }
        $offset = $gapoffsets[$index];
        if (!is_int($offset) || $offset < 0 || $offset > $length - strlen(self::PLACEHOLDER)) {
            throw new \UnexpectedValueException('Invalid SmoothLingua multifill gap offset.');
        }
        return $offset;
    }
}
