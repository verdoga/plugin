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

namespace mod_smoothlingua\local\content;

use moodle_exception;
use stdClass;
use UnexpectedValueException;

/**
 * Готовит прямые текстовые тела multifill в дереве подготавливаемого урока.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @phpstan-type Checkpoint array{cursorstate:?string,nodecontentid:?int,dataid:?int,inputoffset:int,outputoffset:int}
 * @phpstan-type Result array{status:'advanced'|'deferred'|'done',cursorstate:?string,nodecontentid:?int,dataid:?int,
 *     inputoffset:int,outputoffset:int}
 * @phpstan-type Event array<string, int|string|null>
 * @phpstan-type Token array{kind:string,start:int,end:int,marked?:bool,value?:string,more?:bool}
 */
final class multifill_preparation {
    /** @var string Метка поколения в сохранённой порции копирования ZIP. */
    public const string IMPORT_CURSOR = 'multifill-v1';

    /** @var int Размер пачки событий для staging. */
    private const int APPEND_LIMIT = 32;

    /** @var array<string, int> Состояния предварительного скана и маски видов пропусков. */
    private const array SCANS = ['mf-scan-0' => 0, 'mf-scan-plain' => 1, 'mf-scan-marked' => 2, 'mf-scan-mixed' => 3];

    /** @var list<string> Состояния сборки и очистки временных частей. */
    private const array MERGES = ['mf-merge-mixed', 'mf-merge-checked'];
    /** @var list<string> Состояния позиционного прохода по поздним частям. */
    private const array CLEARS = ['mf-clear-mixed', 'mf-clear-checked'];

    /** @var int Остаток числа частей, нод и записей в порции. */
    private int $recordsleft;
    /** @var int Остаток байтов исходных скаляров в порции. */
    private int $inputleft;
    /** @var int Остаток байтов записываемых текстов и событий в порции. */
    private int $recordbytesleft;
    /** @var int Допуск малых шагов lessonready. */
    private readonly int $minimum;
    /** @var int Постоянный ID урока, проверенный по плану. */
    private int $lessonid;
    /** @var stdClass|null Размещение текущей ноды с координатами для staging. */
    private ?stdClass $node = null;
    /** @var stdClass|null Метаданные строки data текущей контрольной точки. */
    private ?stdClass $data = null;
    /** @var stdClass|null Первая исходная часть текущей ноды. */
    private ?stdClass $canonical = null;
    /** @var string|null Исходный текст текущей части на время порции. */
    private ?string $raw = null;
    /** @var int|null Индекс следующей альтернативы уже открытого пропуска. */
    private ?int $nextanswer = null;

    /**
     * Хранит узкую контрольную точку и рабочий объём одной порции.
     *
     * @param int $importlessonid ID записи плана урока.
     * @param int $contentid ID подготавливаемого дерева.
     * @param Checkpoint $checkpoint Подтверждённая позиция.
     * @param array $profile Действующие пределы импорта.
     * @param int $deadlinens Рабочий дедлайн в шкале hrtime.
     */
    private function __construct(
        private readonly int $importlessonid,
        private readonly int $contentid,
        private array $checkpoint,
        private readonly array $profile,
        private readonly int $deadlinens,
    ) {
        $this->recordsleft = $profile['maxslicerecords'];
        $this->inputleft = $profile['maxsliceinputbytes'];
        $this->recordbytesleft = $profile['maxslicerecordbytes'];
        $this->minimum = $profile['minadmittedns']['lessonready'];
    }

    /**
     * Продвигает подготовку в транзакции worker, которая подтверждает записи и контрольную точку вместе.
     *
     * @param int $importlessonid ID записи плана урока.
     * @param int $contentid ID подготавливаемого дерева.
     * @param Checkpoint $checkpoint Подтверждённая позиция.
     * @param array $profile Действующие пределы импорта.
     * @param int $deadlinens Рабочий дедлайн в шкале hrtime.
     * @return Result Статус и позиция для подтверждения или повтора.
     */
    public static function advance(int $importlessonid, int $contentid, array $checkpoint, array $profile, int $deadlinens): array {
        return (new self($importlessonid, $contentid, $checkpoint, $profile, $deadlinens))->run();
    }

    /**
     * Выполняет только допущенные единицы работы, оставляя объединение отдельной порции.
     *
     * @return Result Статус и достигнутая позиция.
     */
    private function run(): array {
        $initial = $this->checkpoint;
        $this->validate_shape();
        $merge = in_array($initial['cursorstate'], self::MERGES, true);
        $admission = $this->minimum;
        if ($merge) {
            // Длина включает разделители частей. Допуск растёт до максимума свежей порции за вычетом времени входа.
            $maxadditional = max(0, $this->profile['maxfreshworkns'] - 2 * $this->minimum);
            $admission += intdiv($initial['outputoffset'] * $maxadditional, $this->profile['maxslicerecordbytes']);
        }
        if (!$this->has_time($admission)) {
            return ['status' => 'deferred'] + $initial;
        }
        $this->lessonid = $this->building_lesson();
        $this->load_position();
        if ($merge) {
            $this->merge_parts();
            return ['status' => 'advanced'] + $this->checkpoint;
        }

        while ($this->recordsleft > 0 && $this->has_time($this->minimum)) {
            $result = $this->step();
            if ($result === 'done') {
                return ['status' => 'done'] + $this->checkpoint;
            }
            if ($result === 'stop') {
                break;
            }
        }
        return ['status' => $this->checkpoint === $initial ? 'deferred' : 'advanced'] + $this->checkpoint;
    }

    /**
     * Выполняет очередную единицу состояния по текущей позиции.
     *
     * @return 'continue'|'stop'|'done' Направление после единицы работы.
     */
    private function step(): string {
        return match ($this->checkpoint['cursorstate']) {
            null, 'mf-next' => $this->select_node(),
            'mf-scan-0', 'mf-scan-plain', 'mf-scan-marked', 'mf-scan-mixed' => $this->scan_body(),
            'mf-mixed' => $this->compact_mixed(),
            'mf-keys', 'mf-pair' => $this->emit_keys(),
            'mf-clear-mixed', 'mf-clear-checked' => $this->clear_parts(),
            'mf-merge-mixed', 'mf-merge-checked' => 'stop',
        };
    }

    /** Проверяет форму и пределы позиции до обращения к базе. */
    private function validate_shape(): void {
        $keys = ['cursorstate', 'nodecontentid', 'dataid', 'inputoffset', 'outputoffset'];
        $cursor = $this->checkpoint;
        if (count($cursor) !== count($keys) || array_diff($keys, array_keys($cursor)) !== []) {
            self::invalid_link();
        }
        foreach (['nodecontentid', 'dataid'] as $field) {
            if ($cursor[$field] !== null && (!is_int($cursor[$field]) || $cursor[$field] <= 0)) {
                self::invalid_link();
            }
        }
        if (!is_int($cursor['inputoffset']) || $cursor['inputoffset'] < 0 || !is_int($cursor['outputoffset']) ||
                $cursor['outputoffset'] < 0) {
            self::invalid_link();
        }
        $state = $cursor['cursorstate'];
        if ($state === null || $state === 'mf-next') {
            if ($cursor['dataid'] !== null || $cursor['inputoffset'] !== 0 || $cursor['outputoffset'] !== 0 ||
                    ($state === null && $cursor['nodecontentid'] !== null)) {
                self::invalid_link();
            }
            return;
        }
        if (!is_string($state) || $cursor['nodecontentid'] === null) {
            self::invalid_link();
        }
        $this->validate_node_position($state, $cursor['dataid'], $cursor['inputoffset'], $cursor['outputoffset']);
    }

    /**
     * Проверяет поля позиции с учётом смысла байтовых смещений в её состоянии.
     *
     * @param string $state Текущее состояние.
     * @param int|null $dataid Текущий или последний обработанный элемент.
     * @param int $input Смещение входа или число просмотренных частей.
     * @param int $output Смещение результата или проверенная длина.
     */
    private function validate_node_position(string $state, ?int $dataid, int $input, int $output): void {
        if (isset(self::SCANS[$state])) {
            if ($dataid === null) {
                if ($state !== 'mf-scan-0' || $input !== 0 || $output !== 0) {
                    self::invalid_link();
                }
                return;
            }
            if ($input === 0 || $input > $this->profile['maxtokens'] || $output < $input - 1 ||
                    $output > $input * ($this->profile['maxscalarbytes'] + 1) - 1) {
                self::invalid_link();
            }
            return;
        }
        $valid = match ($state) {
            'mf-mixed' => $input === 0,
            'mf-keys' => $input <= $this->profile['maxscalarbytes'],
            'mf-pair' => $input >= 5 && $input < $this->profile['maxscalarbytes'],
            'mf-merge-mixed', 'mf-merge-checked' => $input === 0 && $output >= 5,
            'mf-clear-mixed', 'mf-clear-checked' => $input === 0 && $output === 0,
            default => false,
        };
        if (!$valid || $dataid === null || $output > $this->profile['maxslicerecordbytes']) {
            self::invalid_link();
        }
    }

    /**
     * Проверяет связь подготавливаемого дерева с уроком плана.
     *
     * @return int Постоянный идентификатор урока.
     */
    private function building_lesson(): int {
        global $DB;

        $sql = "SELECT c.lessonid, c.renderformat
                  FROM {smoothlingua_content} c
                  JOIN {smoothlingua_imp_lesson} p ON p.id = c.importlessonid AND p.lessonid = c.lessonid
                  JOIN {smoothlingua_lesson} l ON l.id = c.lessonid AND l.sourcekey = p.sourcekey
                 WHERE c.id = :contentid AND p.id = :planid AND c.status = :status";
        $content = $DB->get_record_sql($sql, [
            'contentid' => $this->contentid,
            'planid' => $this->importlessonid,
            'status' => 'building',
        ]);
        if ($content === false || $content->renderformat !== revision_format::MULTIFILL->value) {
            self::invalid_link();
        }
        return (int) $content->lessonid;
    }

    /** Восстанавливает метаданные подтверждённой позиции в пределах этого урока. */
    private function load_position(): void {
        $nodecontentid = $this->checkpoint['nodecontentid'];
        if ($nodecontentid === null) {
            return;
        }
        $this->node = $this->find_node($nodecontentid, true);
        if ($this->node === null) {
            self::invalid_link();
        }
        $dataid = $this->checkpoint['dataid'];
        if ($dataid === null) {
            return;
        }
        $state = $this->checkpoint['cursorstate'];
        $clear = in_array($state, self::CLEARS, true);
        $this->data = $this->checkpoint_data($dataid);
        if ($this->data->datarole !== 'body' && (!$clear || $this->data->datarole !== 'multifillpart')) {
            self::invalid_link();
        }
    }

    /**
     * Получает один исходный multifill по точному ID или за последней завершённой нодой.
     *
     * @param int $id Позиция в порядке размещений.
     * @param bool $exact Восстановление точной ноды по подтверждённому курсору.
     * @return stdClass|null Размещение или конец дерева.
     */
    private function find_node(int $id, bool $exact): ?stdClass {
        global $DB;

        $comparison = $exact ? '=' : '>';
        $sql = "SELECT nc.id, nc.nodeid, nc.sortindex AS nodesortindex, p.sortindex AS pagesortindex
                  FROM {smoothlingua_nodecontent} nc
                  JOIN {smoothlingua_node} n ON n.id = nc.nodeid AND n.lessonid = :lessonid
                  JOIN {smoothlingua_page} p ON p.id = nc.pageid AND p.contentid = nc.contentid
                 WHERE nc.contentid = :contentid AND nc.nodetype = :nodetype AND nc.id $comparison :position
              ORDER BY nc.id";
        $rows = $DB->get_records_sql($sql, [
            'lessonid' => $this->lessonid,
            'contentid' => $this->contentid,
            'nodetype' => 'multifill',
            'position' => $id,
        ], 0, 1);
        return reset($rows) ?: null;
    }

    /**
     * Проверяет прямую текстовую строку, сохранённую в контрольной точке.
     *
     * @param int $dataid ID исходного элемента.
     * @return stdClass Метаданные прямого текста текущей ноды.
     */
    private function checkpoint_data(int $dataid): stdClass {
        global $DB;

        $data = $DB->get_record('smoothlingua_data', [
            'id' => $dataid,
            'nodecontentid' => $this->node->id,
            'datatype' => 'text',
            'parentid' => null,
        ], 'id, sortindex, datarole');
        if ($data === false || (int) $data->sortindex < 0 || (int) $data->sortindex >= multifill_markup::GAP_SORT_BASE) {
            self::invalid_link();
        }
        return $data;
    }

    /**
     * Получает ограниченную группу прямых исходных строк в порядке sortindex.
     *
     * @param int $after Последний обработанный sortindex, либо -1 перед первой частью.
     * @param string $role Текущая роль искомых строк.
     * @param int $limit Максимум строк в выборке.
     * @return array<int, stdClass> Метаданные частей в исходном порядке.
     */
    private function parts_after(int $after, string $role, int $limit): array {
        global $DB;

        $sql = "SELECT id, sortindex, datarole
                  FROM {smoothlingua_data}
                 WHERE nodecontentid = :nodecontentid AND parentid IS NULL AND datatype = :datatype
                   AND datarole = :datarole AND sortindex > :position AND sortindex < :gapbase
              ORDER BY sortindex";
        return $DB->get_records_sql($sql, [
            'nodecontentid' => $this->node->id,
            'datatype' => 'text',
            'datarole' => $role,
            'position' => $after,
            'gapbase' => multifill_markup::GAP_SORT_BASE,
        ], 0, $limit);
    }

    /**
     * Получает следующую исходную часть тела.
     *
     * @param int $after Последний обработанный sortindex.
     * @return stdClass|null Исходная часть или конец тела.
     */
    private function next_body(int $after): ?stdClass {
        $rows = $this->parts_after($after, 'body', 1);
        return reset($rows) ?: null;
    }

    /**
     * Получает первую исходную часть текущего тела, сохраняя её в пределах порции.
     *
     * @return stdClass Исходная каноническая строка.
     */
    private function canonical_body(): stdClass {
        $this->canonical ??= $this->next_body(-1);
        if ($this->canonical === null) {
            self::invalid_link();
        }
        return $this->canonical;
    }

    /**
     * Выбирает следующую самостоятельную ноду, в том числе вложенную.
     *
     * @return 'continue'|'done' Следующий скан или готовность всего дерева.
     */
    private function select_node(): string {
        $this->node = $this->find_node($this->checkpoint['nodecontentid'] ?? 0, false);
        if ($this->node === null) {
            return 'done';
        }
        $this->recordsleft--;
        $this->canonical = null;
        $this->checkpoint['nodecontentid'] = (int) $this->node->id;
        $this->move('mf-scan-0', null, 0, 0);
        return 'continue';
    }

    /**
     * Проверяет следующий полный скаляр и накапливает режим и длину тела.
     *
     * @return 'continue'|'stop' Готовность следующей единицы в этой порции.
     */
    private function scan_body(): string {
        $part = $this->next_body((int) ($this->data->sortindex ?? -1));
        if ($part === null) {
            return $this->finish_scan();
        }
        $raw = $this->read_raw($part);
        if ($raw === null || !$this->has_time($this->minimum)) {
            return 'stop';
        }
        $result = multifill_markup::analyse($raw);
        $count = $this->checkpoint['inputoffset'];
        if ($result['error'] !== null) {
            throw new moodle_exception('multifillmarkup', 'mod_smoothlingua', '', (object) ([
                'operation' => 'lessonready',
                'field' => 'body',
                'nodesourceid' => $this->source_id(),
                'bodyindex' => $count + 1,
            ] + $result['error']));
        }
        $mask = self::SCANS[$this->checkpoint['cursorstate']] | ($result['ordinary'] ? 1 : 0) | ($result['marked'] ? 2 : 0);
        $size = $this->checkpoint['outputoffset'] + strlen($result['text']) + ($count > 0 ? 1 : 0);
        $this->move(array_keys(self::SCANS)[$mask], $part, $count + 1, $size);
        return 'continue';
    }

    /**
     * Выбирает режим после подтверждения конца всех исходных частей.
     *
     * @return 'continue'|'stop' Готовность следующей единицы в этой порции.
     */
    private function finish_scan(): string {
        $state = $this->checkpoint['cursorstate'];
        if ($state === 'mf-scan-0' || $state === 'mf-scan-plain') {
            if (!$this->has_time($this->minimum)) {
                return 'stop';
            }
            $this->finish_node(false);
            return 'continue';
        }
        $limit = $this->profile['maxslicerecordbytes'];
        $size = $this->checkpoint['outputoffset'];
        if ($size > $limit) {
            $this->profile_limit('multifillbodybytes', $limit, $size);
        }
        $first = $this->canonical_body();
        $this->move($state === 'mf-scan-mixed' ? 'mf-mixed' : 'mf-keys', $first, 0, 0);
        return 'continue';
    }

    /**
     * Читает один исходный скаляр в пределах оставшегося объёма порции.
     *
     * @param stdClass $part Метаданные прямой исходной части.
     * @return string|null Исходный текст либо отсечка порции.
     */
    private function read_raw(stdClass $part): ?string {
        global $DB;

        if ($this->recordsleft === 0 || $this->inputleft === 0 || !$this->has_time($this->minimum)) {
            return null;
        }
        $value = $DB->get_field('smoothlingua_data', 'textvalue', ['id' => $part->id]);
        $raw = self::required_text($value);
        $size = strlen($raw);
        if ($size > $this->profile['maxscalarbytes']) {
            $this->profile_limit('maxscalarbytes', $this->profile['maxscalarbytes'], $size);
        }
        if ($size > $this->profile['maxsliceinputbytes']) {
            $this->profile_limit('maxsliceinputbytes', $this->profile['maxsliceinputbytes'], $size);
        }
        if ($size > $this->inputleft) {
            return null;
        }
        $this->inputleft -= $size;
        $this->recordsleft--;
        return $raw;
    }

    /**
     * Подготавливает текущий скаляр смешанного тела.
     *
     * @return 'continue'|'stop' Готовность следующей единицы в этой порции.
     */
    private function compact_mixed(): string {
        $this->raw ??= $this->read_raw($this->data);
        if ($this->raw === null || !$this->has_time($this->minimum)) {
            return 'stop';
        }
        return $this->store_part(false);
    }

    /**
     * Записывает очередную пачку событий либо завершает компактный текст текущей части.
     *
     * @return 'continue'|'stop' Готовность следующей единицы в этой порции.
     */
    private function emit_keys(): string {
        $this->raw ??= $this->read_raw($this->data);
        if ($this->raw === null || !$this->has_time($this->minimum)) {
            return 'stop';
        }
        $input = $this->checkpoint['inputoffset'];
        $end = strlen($this->raw);
        $inchain = $this->checkpoint['cursorstate'] === 'mf-pair';
        if ($input > $end || ($input < $end && (ord($this->raw[$input]) & 0xC0) === 0x80) ||
                ($inchain && ($input === $end || $this->raw[$input] !== '{'))) {
            self::invalid_link();
        }
        if ($inchain && $this->nextanswer === null) {
            $this->nextanswer = $this->resume_pair($input);
            if ($this->nextanswer === null) {
                return 'stop';
            }
        }
        if ($input === $end) {
            return $this->store_part(true);
        }
        return $this->append_tokens($input, $inchain);
    }

    /**
     * Продвигает байтовую позицию и подтверждает события одной ограниченной пачки.
     *
     * @param int $input Позиция следующего байта исходного скаляра.
     * @param bool $inchain Продолжение внутри уже подтверждённой цепочки.
     * @return 'continue'|'stop' Результат ограниченной пачки.
     */
    private function append_tokens(int $input, bool $inchain): string {
        $start = $this->checkpoint;
        $events = [];
        foreach (multifill_markup::tokens($this->raw, $input, $inchain) as $token) {
            if (!$this->has_time($this->minimum) || count($events) === self::APPEND_LIMIT) {
                break;
            }
            $event = $this->token_event($token);
            if ($event !== null) {
                if ($this->recordsleft === 0) {
                    break;
                }
                $size = strlen(json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) + 1;
                if ($size > $this->profile['maxslicerecordbytes']) {
                    $this->profile_limit('maxslicerecordbytes', $this->profile['maxslicerecordbytes'], $size);
                }
                if ($size > $this->recordbytesleft) {
                    break;
                }
                $events[] = $event;
                $this->recordsleft--;
                $this->recordbytesleft -= $size;
            }
            $this->consume_token($token);
        }
        if ($events !== [] && !$this->flush_events($events)) {
            $this->checkpoint = $start;
        }
        return $this->checkpoint === $start ? 'stop' : 'continue';
    }

    /**
     * Возвращает следующее событие хранения из уже проверенной грамматики.
     *
     * @param Token $token Лексема очередной позиции.
     * @return Event|null Событие gap/answer или текст без отдельной записи.
     */
    private function token_event(array $token): ?array {
        $placement = [
            'pagesortindex' => (int) $this->node->pagesortindex,
            'nodesortindex' => (int) $this->node->nodesortindex,
        ];
        return match ($token['kind']) {
            'text' => null,
            'gap' => $token['marked'] && $this->checkpoint['cursorstate'] === 'mf-keys' ? $placement + [
                'kind' => 'data',
                'parentsortindex' => null,
                'sortindex' => $this->gap_index(),
                'datatype' => 'text',
                'datarole' => 'gap',
                'textvalue' => multifill_markup::PLACEHOLDER,
                'hint' => '',
            ] : self::invalid_link(),
            'answer' => $this->nextanswer !== null && $this->checkpoint['cursorstate'] === 'mf-pair' ? $placement + [
                'kind' => 'answer',
                'datasortindex' => $this->gap_index(),
                'sortindex' => $this->nextanswer,
                'answertext' => $token['value'],
            ] : self::invalid_link(),
            default => self::invalid_link(),
        };
    }

    /**
     * Продвигает вход и выход после подтверждаемой лексемы.
     *
     * @param Token $token Лексема, включённая в текущую порцию.
     */
    private function consume_token(array $token): void {
        $this->checkpoint['inputoffset'] = $token['end'];
        if ($token['kind'] === 'text') {
            $this->checkpoint['outputoffset'] += $token['end'] - $token['start'];
        } else if ($token['kind'] === 'gap') {
            $this->checkpoint['cursorstate'] = 'mf-pair';
            $this->nextanswer = 0;
        } else if ($token['more']) {
            $this->nextanswer++;
        } else {
            $this->checkpoint['cursorstate'] = 'mf-keys';
            $this->checkpoint['outputoffset'] += strlen(multifill_markup::PLACEHOLDER);
            $this->nextanswer = null;
        }
    }

    /**
     * Записывает накопленные события через штатный идемпотентный append.
     *
     * @param list<Event> $events События в порядке пропусков и вариантов.
     * @return bool Записи допущены до рабочего дедлайна.
     */
    private function flush_events(array $events): bool {
        if (!$this->has_time(0)) {
            return false;
        }
        staging::append($this->importlessonid, $this->contentid, $events, null);
        $this->check_deadline();
        return true;
    }

    /**
     * Возвращает номер записи текущего синтетического пропуска.
     *
     * @return int Индекс, кодирующий байтовую позицию в подготовленном теле.
     */
    private function gap_index(): int {
        $output = $this->checkpoint['outputoffset'];
        if ($output > $this->profile['maxslicerecordbytes'] - strlen(multifill_markup::PLACEHOLDER)) {
            self::invalid_link();
        }
        return multifill_markup::GAP_SORT_BASE + $output;
    }

    /**
     * Восстанавливает номер следующего варианта с проверкой ссылки и границы пары.
     *
     * @param int $input Подтверждённое начало открывающей скобки в исходной части.
     * @return int|null Следующий sortindex ключа под этим gap либо отсечка порции.
     */
    private function resume_pair(int $input): ?int {
        global $DB;

        $gap = $DB->get_record('smoothlingua_data', [
            'nodecontentid' => $this->node->id,
            'sortindex' => $this->gap_index(),
            'parentid' => null,
            'datatype' => 'text',
            'datarole' => 'gap',
        ], 'id, textvalue', IGNORE_MISSING);
        if ($gap === false || $gap->textvalue !== multifill_markup::PLACEHOLDER) {
            self::invalid_link();
        }
        if (!$this->has_time($this->minimum)) {
            return null;
        }
        $rows = $DB->get_records_sql(
            'SELECT id, sortindex FROM {smoothlingua_answerkey} WHERE dataid = :dataid ORDER BY sortindex DESC',
            ['dataid' => $gap->id],
            0,
            1,
        );
        $lastanswer = reset($rows);
        if ($lastanswer === false) {
            $placeholder = multifill_markup::PLACEHOLDER;
            if (substr($this->raw, $input - strlen($placeholder), strlen($placeholder)) !== $placeholder) {
                self::invalid_link();
            }
            return 0;
        }
        if ($this->raw[$input - 1] !== '}' || (int) $lastanswer->sortindex < 0 || (int) $lastanswer->sortindex >= $input) {
            self::invalid_link();
        }
        return (int) $lastanswer->sortindex + 1;
    }

    /**
     * Формирует компактный текст скаляра, чей синтаксис уже подтверждён сканом.
     *
     * @return string Компактный текст со всеми плейсхолдерами.
     */
    private function compact_text(): string {
        $result = multifill_markup::analyse($this->raw);
        if ($result['error'] !== null) {
            self::invalid_link();
        }
        return $result['text'];
    }

    /**
     * Сохраняет компактную часть и подтверждает позицию её преемника.
     *
     * @param bool $checked Режим проверяемой ноды.
     * @return 'continue'|'stop' Готовность следующей единицы в этой порции.
     */
    private function store_part(bool $checked): string {
        global $DB;

        $canonical = $this->canonical_body();
        $part = $this->data;
        $first = (int) $part->id === (int) $canonical->id;
        $next = $this->next_body((int) $part->sortindex);
        $only = $first && $next === null;
        $maxbytes = min(strlen($this->raw), $this->profile['maxslicerecordbytes']);
        if ($this->recordsleft < ($only ? 2 : 1) || $maxbytes > $this->recordbytesleft || !$this->has_time($this->minimum)) {
            return 'stop';
        }
        $compact = $this->compact_text();
        $length = strlen($compact);
        $total = $this->checkpoint['outputoffset'] + ($checked ? 0 : $length);
        if ($total > $this->profile['maxslicerecordbytes'] || ($first && $total !== $length) || (!$first && $total <= $length)) {
            self::invalid_link();
        }
        $update = ['id' => $part->id, 'textvalue' => text_storage::encode($compact)];
        if (!$first) {
            $update['datarole'] = 'multifillpart';
        }
        $this->check_deadline();
        $DB->update_record('smoothlingua_data', $update);
        $this->check_deadline();
        $this->recordsleft--;
        $this->recordbytesleft -= $length;
        $this->finish_part($next, $only, $checked, $total);
        return 'continue';
    }

    /**
     * Переходит к следующей части, сборке или завершению единственной части.
     *
     * @param stdClass|null $next Следующая исходная часть.
     * @param bool $only В ноде только одна часть.
     * @param bool $checked Режим проверяемой ноды.
     * @param int $total Декодированные байты по конец записанной части.
     */
    private function finish_part(?stdClass $next, bool $only, bool $checked, int $total): void {
        if ($next !== null) {
            $this->move($checked ? 'mf-keys' : 'mf-mixed', $next, 0, $total + 1);
        } else if ($only) {
            $this->finish_node($checked);
        } else {
            $this->move($checked ? 'mf-merge-checked' : 'mf-merge-mixed', $this->canonical, 0, $total);
        }
    }

    /** Один раз объединяет подготовленные части в каноническую строку. */
    private function merge_parts(): void {
        global $DB;

        $this->check_deadline();
        $canonical = $this->canonical_body();
        $this->check_deadline();
        if ((int) $canonical->id !== (int) $this->data->id || $this->next_body((int) $canonical->sortindex) !== null) {
            self::invalid_link();
        }
        $expected = $this->checkpoint['outputoffset'];
        $this->check_deadline();
        $merged = $this->read_compact_parts((int) $canonical->id, $expected);
        $this->check_deadline();
        $DB->set_field('smoothlingua_data', 'textvalue', text_storage::encode($merged), ['id' => $canonical->id]);
        $this->check_deadline();
        $state = $this->checkpoint['cursorstate'] === 'mf-merge-checked' ? 'mf-clear-checked' : 'mf-clear-mixed';
        $this->move($state, $canonical, 0, 0);
    }

    /**
     * Читает только каноническую строку и упорядоченные компактные части одним recordset.
     *
     * @param int $canonicalid ID первой строки.
     * @param int $expected Подтверждённая длина объединённого текста.
     * @return string Готовый текст с LF между частями.
     */
    private function read_compact_parts(int $canonicalid, int $expected): string {
        global $DB;

        $sql = "SELECT id, textvalue
                  FROM {smoothlingua_data}
                 WHERE nodecontentid = :nodecontentid AND parentid IS NULL AND datatype = :datatype
                   AND (id = :canonicalid OR datarole = :partrole)
              ORDER BY sortindex";
        $records = $DB->get_recordset_sql($sql, [
            'nodecontentid' => $this->node->id,
            'datatype' => 'text',
            'canonicalid' => $canonicalid,
            'partrole' => 'multifillpart',
        ]);
        $text = '';
        $count = 0;
        try {
            foreach ($records as $record) {
                $this->check_deadline();
                if (($count === 0 && (int) $record->id !== $canonicalid) || $count >= $this->profile['maxtokens']) {
                    self::invalid_link();
                }
                $part = self::required_text($record->textvalue);
                $separatorbytes = $count > 0 ? 1 : 0;
                $size = strlen($part);
                if ($size > $this->profile['maxscalarbytes'] || strlen($text) + $size + $separatorbytes > $expected) {
                    self::invalid_link();
                }
                if ($count++ > 0) {
                    $text .= "\n";
                }
                $text .= $part;
            }
        } finally {
            $records->close();
        }
        if ($count < 2 || strlen($text) !== $expected) {
            self::invalid_link();
        }
        return $text;
    }

    /**
     * Убирает только временные тексты поздних частей, сохраняя связи и подсказки.
     *
     * @return 'continue'|'stop' Готовность следующей единицы в этой порции.
     */
    private function clear_parts(): string {
        global $DB;

        $canonical = $this->canonical_body();
        if ((int) $this->data->sortindex < (int) $canonical->sortindex ||
                ($this->data->datarole === 'body' && (int) $this->data->id !== (int) $canonical->id)) {
            self::invalid_link();
        }
        $batch = $this->parts_after((int) $this->data->sortindex, 'multifillpart', $this->recordsleft);
        if (!$this->has_time($this->minimum)) {
            return 'stop';
        }
        $state = $this->checkpoint['cursorstate'];
        if ($batch === []) {
            $this->finish_node($state === 'mf-clear-checked');
            return 'continue';
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($batch), SQL_PARAMS_NAMED);
        $DB->set_field_select('smoothlingua_data', 'textvalue', '', "id $insql", $params);
        $this->check_deadline();
        $this->recordsleft -= count($batch);
        $this->move($state, end($batch), 0, 0);
        return 'continue';
    }

    /**
     * Подтверждает режим ноды и возвращает курсор в обход размещений.
     *
     * @param bool $checked Вычисленный режим проверки.
     */
    private function finish_node(bool $checked): void {
        global $DB;

        $DB->set_field('smoothlingua_nodecontent', 'checkable', (int) $checked, ['id' => $this->node->id]);
        $this->check_deadline();
        $this->recordsleft--;
        $this->move('mf-next', null, 0, 0);
    }

    /**
     * Переносит контрольную точку и сбрасывает временный разбор прежней части.
     *
     * @param string $state Следующее состояние.
     * @param stdClass|null $data Метаданные части из новой точки.
     * @param int $input Смещение входа.
     * @param int $output Смещение результата.
     */
    private function move(string $state, ?stdClass $data, int $input, int $output): void {
        $this->checkpoint['cursorstate'] = $state;
        $this->checkpoint['dataid'] = $data === null ? null : (int) $data->id;
        $this->checkpoint['inputoffset'] = $input;
        $this->checkpoint['outputoffset'] = $output;
        $this->data = $data;
        $this->raw = null;
        $this->nextanswer = null;
    }

    /**
     * Проверяет остаток до начала очередной работы.
     *
     * @param int $admission Необходимый остаток времени в наносекундах.
     * @return bool Работу можно начать.
     */
    private function has_time(int $admission): bool {
        return $this->deadlinens - hrtime(true) > $admission;
    }

    /** Останавливает уже начатую операцию, не подтверждая её в текущей транзакции. */
    private function check_deadline(): void {
        if (!$this->has_time(0)) {
            $this->profile_limit('budget');
        }
    }

    /**
     * Читает точный Node.id по отобранному размещению и постоянному уроку.
     *
     * @return string Декодированный идентификатор исходной ноды.
     */
    private function source_id(): string {
        global $DB;

        return self::required_text($DB->get_field('smoothlingua_node', 'sourceid', [
            'id' => $this->node->nodeid,
            'lessonid' => $this->lessonid,
        ]));
    }

    /**
     * Декодирует обязательную строку, возвращая служебную ошибку при повреждённой записи.
     *
     * @param string|false|null $stored Сохранённое значение или признак отсутствия.
     * @return string Исходные байты.
     */
    private static function required_text(string|false|null $stored): string {
        if (!is_string($stored)) {
            self::invalid_link();
        }
        try {
            return text_storage::decode($stored);
        } catch (UnexpectedValueException) {
            self::invalid_link();
        }
    }

    /**
     * Сообщает о превышении применимого предела с исходным ID упражнения.
     *
     * @param string $reason Машинное имя предела.
     * @param int|null $limit Предел из профиля.
     * @param int|null $actual Размер подготовленного значения.
     */
    private function profile_limit(string $reason, ?int $limit = null, ?int $actual = null): never {
        throw new moodle_exception('importprofilelimit', 'mod_smoothlingua', '', (object) [
            'operation' => 'lessonready',
            'reason' => $reason,
            'nodesourceid' => $this->source_id(),
            'limit' => $limit,
            'actual' => $actual,
        ]);
    }

    /** Сообщает о несогласованной связи или позиции дерева. */
    private static function invalid_link(): never {
        throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
    }
}
