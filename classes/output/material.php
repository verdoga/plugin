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

namespace mod_smoothlingua\output;

use context_module;
use core\output\action_menu\link_secondary;
use core_media_manager;
use file_exception;
use html_writer;
use mod_smoothlingua\event\lesson_read_failed;
use mod_smoothlingua\local\import\deadline;
use moodle_url;
use stored_file;
use UnexpectedValueException;

/**
 * Проекция допущенных материалов урока и собственных пассивных данных виджета.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class material {
    /** @var list<string> Допустимые информационные карточки. */
    private const array CARD_TYPES = [
        'heading', 'text', 'instruction', 'note', 'alt', 'script', 'hint', 'answerKey', 'example', 'wordList', 'table', 'media',
    ];

    /**
     * Фиксирует контекст форматирования и режим документа.
     *
     * @param context_module $context Контекст принятого ответа.
     * @param bool $standalone Документ самостоятельной карточки показывает только текст и загрузки.
     * @param bool $subtitles Включение первой доступной дорожки по умолчанию.
     * @param int|null $nodeid Стабильный ID карточки для диагностики.
     */
    private function __construct(
        private readonly context_module $context,
        private readonly bool $standalone,
        private readonly bool $subtitles,
        private readonly ?int $nodeid = null,
    ) {
    }

    /**
     * Готовит одну информационную карточку из принятого снимка.
     *
     * @param array $node Допущенный DisplayNode.
     * @param list<array> $siblings Допущенные канонические кандидаты описания в той же области.
     * @param string $domid Доверенная основа идентификаторов карточки.
     * @param context_module $context Контекст принятого ответа.
     * @param moodle_url|null $newtaburl Канонический URL карточки; null в самостоятельном документе.
     * @param bool $subtitles Включение первой доступной дорожки по умолчанию.
     * @return array{title:string,authortitle:bool,authortitletext:string,disclosure:'none'|'open'|'closed',
     *     parts:list<array>,menuhtml:string} Заголовок, отдельный авторский текст и тело карточки.
     */
    public static function project(
        array $node,
        array $siblings,
        string $domid,
        context_module $context,
        ?moodle_url $newtaburl,
        bool $subtitles,
    ): array {
        $type = $node['nodetype'];
        $supported = in_array($type, self::CARD_TYPES, true);
        $data = $supported ? $node['data'] : [];
        $sources = self::source_positions($data);
        [$title, $titleposition] = self::card_title($data, $sources, $supported ? $type : 'text');
        $asset = $type === 'media' && count($sources) === 1 ? $data[$sources[0]]['value'] : null;
        $asset = is_array($asset) ? $asset : null;
        $kind = self::inline_kind($asset);
        $standalone = $newtaburl === null;
        $embeddedav = !$standalone && in_array($kind, ['audio', 'video'], true);
        $result = [
            'title' => $embeddedav ? self::string('nodetype_media') : $title,
            'authortitle' => $titleposition !== null,
            'authortitletext' => $embeddedav && $titleposition !== null ? $title : '',
            'disclosure' => $supported ? self::disclosure($type) : 'none',
            'parts' => [],
            'menuhtml' => '',
        ];
        if ($type === 'heading') {
            return $result;
        }

        $material = new self($context, $standalone, $subtitles, $node['nodeid'] ?? null);
        $description = $kind === 'image' ? self::image_description($node['altcandidate'] ?? null, $siblings) : [];
        // Без короткого alt-описания сохраняется прежний резерв из имени файла изображения.
        $bodytitle = $kind === 'image' && $titleposition === null ? self::filename($asset) : $result['title'];
        [$parts, $actions] = $material->project_parts($data, $domid, $type, $bodytitle, $titleposition, $description);
        $result['parts'] = array_column($parts, 'part');
        if ($node['widgeterror'] ?? false) {
            $result['parts'][] = self::part(['error' => self::error()]);
        } else if (!$supported || ($type === 'media' && $sources === [])) {
            $material->report_failure('invalidcontent');
            $result['parts'][] = self::part(['error' => self::error()]);
        }
        if ($newtaburl !== null) {
            array_unshift($actions, new link_secondary($newtaburl, null, self::literal(self::string('materialshownewtab')), [
                'target' => '_blank',
                'rel' => 'noopener',
            ]));
        }
        $result['menuhtml'] = self::render_menu($actions, $domid, $result['title'], "$domid-title");
        return $result;
    }

    /**
     * Готовит пассивные данные одной допущенной ноды на их исходных позициях.
     *
     * @param list<array> $data DisplayData одной ноды в авторском порядке.
     * @param string $domid Доверенная основа идентификаторов области.
     * @param context_module $context Контекст принятого ответа.
     * @param bool $subtitles Включение первой доступной дорожки по умолчанию.
     * @return list<array{sortindex:int,part:array}> Части общего шаблона.
     */
    public static function project_data(array $data, string $domid, context_module $context, bool $subtitles): array {
        $material = new self($context, false, $subtitles);
        [$parts] = $material->project_parts($data, $domid);
        return $parts;
    }

    /**
     * Выбирает точное опубликованное название и позицию его собственного Data.
     *
     * @param list<array> $data Прямые данные карточки.
     * @param list<int> $sources Позиции собственных файлов media/body.
     * @param string $type Поддерживаемый тип карточки.
     * @return array{string,?int} Название и позиция авторского заголовка.
     */
    private static function card_title(array $data, array $sources, string $type): array {
        foreach ($data as $position => $entry) {
            if ($entry['datatype'] === 'text' && $entry['datarole'] === 'title'
                    && is_string($entry['value']) && $entry['value'] !== '') {
                return [$entry['value'], $position];
            }
        }
        if ($type === 'heading') {
            foreach ($data as $position => $entry) {
                if ($entry['datatype'] === 'text' && $entry['datarole'] === 'body'
                        && is_string($entry['value']) && $entry['value'] !== '') {
                    return [$entry['value'], $position];
                }
            }
        }
        if (!in_array($type, ['media', 'alt'], true)) {
            foreach ($sources as $position) {
                $filename = $data[$position]['value']['sourcefilename'] ?? null;
                if (is_string($filename) && $filename !== '') {
                    return [$filename, null];
                }
            }
        }
        if ($type === 'hint') {
            return [self::string('datarole_hint'), null];
        }
        return [self::string('nodetype_' . strtolower($type === 'heading' ? 'text' : $type)), null];
    }

    /**
     * Выбирает раскрытие карточки до применения настроек урока.
     *
     * @param string $type Тип карточки.
     * @return 'none'|'open'|'closed' Начальное раскрытие.
     */
    private static function disclosure(string $type): string {
        return match ($type) {
            'heading' => 'none',
            'hint', 'answerKey', 'media' => 'closed',
            default => 'open',
        };
    }

    /**
     * Обходит один уровень Data, сохраняя исходные позиции и принадлежность подсказок.
     *
     * @param list<array> $data Данные в авторском порядке.
     * @param string $domid Доверенная основа идентификаторов.
     * @param string|null $type Тип прямого тела карточки; null для обычных данных.
     * @param string $title Контекстное имя карточки.
     * @param int|null $titleposition Позиция Data, уже использованного в заголовке.
     * @param list<string> $description Строки допущенного описания однозначного изображения.
     * @return array{list<array{sortindex:int,part:array}>,list<link_secondary>} Части и действия верхнего меню.
     */
    private function project_parts(
        array $data,
        string $domid,
        ?string $type = null,
        string $title = '',
        ?int $titleposition = null,
        array $description = [],
    ): array {
        $parts = [];
        $cardmenu = $type !== null;
        $actions = $cardmenu ? self::download_links($data) : [];
        [$groups, $owners] = self::media_groups($data, $type === 'media');
        foreach ($data as $position => $entry) {
            $id = "$domid-data-{$entry['sortindex']}";
            if ($entry['datatype'] === 'media') {
                $linked = array_map(static fn(int $index): array => $data[$index], $groups[$position] ?? []);
                $owner = $data[$owners[$position] ?? -1] ?? null;
                $ambiguous = $type === 'media' && $entry['datarole'] === 'body' && !isset($groups[$position]);
                [$part, $start] = $this->project_file($entry, $linked, $owner, $id, $title, $description, $cardmenu, $ambiguous);
                if ($start !== null) {
                    $actions[] = $start;
                }
            } else if ($entry['datatype'] === 'text' && $entry['datarole'] === 'script' && isset($owners[$position])) {
                $source = $data[$owners[$position]];
                $name = $title !== '' ? $title : self::filename($source['value']);
                $part = $this->script_part($entry['value'], $id, $name);
            } else {
                $part = $this->project_value($entry, $id, $type, $position === $titleposition, $titleposition !== null, $domid);
            }

            $hints = is_string($entry['hint']) ? self::paragraphs($entry['hint']) : [];
            if ($part !== [] || $hints !== []) {
                $parts[] = ['sortindex' => $entry['sortindex'], 'part' => self::part($part, $hints)];
            }
        }
        return [$parts, $actions];
    }

    /**
     * Находит собственные основные файлы на одном уровне данных.
     *
     * @param list<array> $data Данные в авторском порядке.
     * @return list<int> Позиции media/body.
     */
    private static function source_positions(array $data): array {
        return array_keys(array_filter(
            $data,
            static fn(array $entry): bool => $entry['datatype'] === 'media' && $entry['datarole'] === 'body',
        ));
    }

    /**
     * Связывает вложения с единственным собственным источником или непрерывной локальной группой.
     *
     * @param list<array> $data Данные одного уровня.
     * @param bool $mediacard Явные собственные роли карточки media.
     * @return array{array<int,list<int>>,array<int,int>} Члены групп и обратный индекс владельцев.
     */
    private static function media_groups(array $data, bool $mediacard): array {
        $sources = self::source_positions($data);
        if ($mediacard && count($sources) !== 1) {
            return [[], []];
        }

        $groups = array_fill_keys($sources, []);
        $owners = [];
        $source = $mediacard ? $sources[0] : null;
        $previous = null;
        foreach ($data as $position => $entry) {
            if (!$mediacard && isset($groups[$position])) {
                $source = $position;
            } else if ($source !== null && self::is_companion($entry)
                    && ($mediacard || $entry['sortindex'] === $previous + 1)) {
                $groups[$source][] = $position;
                $owners[$position] = $source;
            } else if (!$mediacard) {
                $source = null;
            }
            $previous = $entry['sortindex'];
        }
        return [$groups, $owners];
    }

    /**
     * Проверяет опубликованную пару типа и роли расшифровки или дорожки.
     *
     * @param array $entry Допущенный DisplayData.
     * @return bool Элемент может принадлежать основному источнику в той же группе.
     */
    private static function is_companion(array $entry): bool {
        return ($entry['datarole'] === 'script' && in_array($entry['datatype'], ['text', 'media'], true))
            || ($entry['datarole'] === 'subtitles' && $entry['datatype'] === 'media');
    }

    /**
     * Проецирует обычное значение или специализированное текстовое тело.
     *
     * @param array $entry Один допущенный DisplayData.
     * @param string $id Доверенный ID значения.
     * @param string|null $type Тип карточки для прямых данных.
     * @param bool $usedtitle Значение уже использовано в заголовке.
     * @param bool $authortitle У карточки есть авторский заголовок.
     * @param string $domid ID карточки.
     * @return array Применимая секция части.
     */
    private function project_value(
        array $entry,
        string $id,
        ?string $type,
        bool $usedtitle,
        bool $authortitle,
        string $domid,
    ): array {
        if ($usedtitle) {
            return [];
        }
        $value = $entry['value'];
        if ($entry['datatype'] === 'collection' && is_array($value)) {
            [$children] = $this->project_parts($value, $id);
            return ['collection' => ['parts' => array_column($children, 'part')]];
        }
        if ($entry['datatype'] !== 'text' || !is_string($value)) {
            $this->report_failure('invalidcontent');
            return ['error' => self::error()];
        }
        if ($entry['datarole'] === 'body' && $type === 'text') {
            return ['formattedhtml' => $this->format_body($value)];
        }
        if ($entry['datarole'] === 'body' && $type === 'table') {
            return $this->table_part($value, $authortitle ? "$domid-title" : '');
        }

        $paragraphs = self::paragraphs($value);
        if ($paragraphs === []) {
            return [];
        }
        $label = $type === 'example' && in_array($entry['datarole'], ['before', 'after'], true)
            ? self::string('datarole_' . $entry['datarole']) : '';
        return ['textparagraphs' => $paragraphs, 'label' => $label];
    }

    /**
     * Локализует ошибку таблицы и преобразует ячейки в литеральные слоты шаблона.
     *
     * @param string $body Прямой текст DSL-таблицы.
     * @param string $labelledby ID авторского заголовка или пустая строка.
     * @return array Табличная часть или безопасная локальная ошибка.
     */
    private function table_part(string $body, string $labelledby): array {
        try {
            $table = material_table::parse($body);
        } catch (UnexpectedValueException) {
            $this->report_failure('invalidcontent');
            return ['error' => self::error()];
        }
        $rows = static fn(array $rows): array => array_map(
            static fn(array $row): array => ['cells' => array_map(
                static fn(array $cell): array => ['parts' => array_map(self::paragraph(...), $cell)],
                $row,
            )],
            $rows,
        );
        return ['table' => [
            'hashead' => $table['head'] !== [],
            'labelledby' => $labelledby,
            'head' => $rows($table['head']),
            'rows' => $rows($table['rows']),
        ]];
    }

    /**
     * Собирает разрешённую структуру абзацев и передаёт её штатному форматтеру Moodle.
     *
     * @param string $body Прямое тело ноды text.
     * @return string Очищенное и отформатированное HTML-тело.
     */
    private function format_body(string $body): string {
        $html = '';
        foreach (self::lines($body) as $line) {
            $html .= html_writer::tag('p', strcasecmp($line, '<br>') === 0 ? '<br>' : self::format_line($line));
        }
        return format_text($html, FORMAT_HTML, ['context' => $this->context, 'noclean' => false]);
    }

    /**
     * Различает экранированные знаки и целые теги до проверки парности внутри строки.
     *
     * @param string $line Одна непустая строка DSL-текста.
     * @return string Безопасный HTML с разрешённым выделением.
     */
    private static function format_line(string $line): string {
        if (str_starts_with($line, '\\@') || str_starts_with($line, '\\#')) {
            $line = substr($line, 1);
        }
        $pattern = <<<'REGEX'
~(\\[\\<>{}]|</?[a-z][a-z0-9:-]*(?:"[^"]*"|'[^']*'|[^<>"']++)*>)~i
REGEX;
        $tokens = preg_split($pattern, $line, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($tokens === false) {
            return self::literal($line);
        }
        $stack = [];
        $balanced = true;
        $html = '';
        $plain = '';
        foreach ($tokens as $index => $token) {
            $delimiter = $index % 2 === 1;
            if ($delimiter && $token[0] === '\\') {
                $token = substr($token, 1);
                $delimiter = false;
            }
            $plain .= $token;
            if (!$delimiter || preg_match('~^<(/?)(strong|em|u)>$~iD', $token, $tag) !== 1) {
                $html .= self::literal($token);
                continue;
            }
            $name = strtolower($tag[2]);
            if ($tag[1] === '') {
                $stack[] = $name;
            } else if (array_pop($stack) !== $name) {
                $balanced = false;
            }
            $html .= "<{$tag[1]}$name>";
        }
        return $balanced && $stack === [] ? $html : self::literal($plain);
    }

    /**
     * Проецирует вложение, оставляя ссылки связанной группы в меню её источника.
     *
     * @param array $entry Допущенный DisplayData файла.
     * @param list<array> $linked Собственные связанные элементы.
     * @param array|null $owner Однозначный источник связанного вложения.
     * @param string $id Доверенный ID значения.
     * @param string $title Контекстное имя карточки.
     * @param list<string> $description Строки допущенного описания изображения.
     * @param bool $cardmenu Действия входят в общее меню карточки.
     * @param bool $ambiguous Карточка media имеет несколько прямых источников.
     * @return array{array,?link_secondary} Часть и действие запуска в меню карточки.
     */
    private function project_file(
        array $entry,
        array $linked,
        ?array $owner,
        string $id,
        string $title,
        array $description,
        bool $cardmenu,
        bool $ambiguous,
    ): array {
        $asset = is_array($entry['value']) ? $entry['value'] : [];
        $name = $title !== '' && $entry['datarole'] === 'body' ? $title : self::filename($asset);
        $links = $cardmenu || $owner !== null ? [] : self::download_links([$entry, ...$linked]);
        if (!($asset['file'] ?? null) instanceof stored_file) {
            return [self::file_error_part($asset, $id, $name, $links), null];
        }
        if ($entry['datarole'] === 'script') {
            $part = $owner === null ? $this->companion_error($asset['sourcefilename'], 'materialfileerror')
                : $this->file_script_part($asset, $id, $name);
            return [self::with_file_menu($part, $id, $name, $links), null];
        }
        if ($entry['datarole'] === 'subtitles') {
            $valid = self::is_track($entry) && $owner !== null;
            $part = $valid ? [] : $this->companion_error($asset['sourcefilename'], 'materialtrackerror');
            return [self::with_file_menu($part, $id, $name, $links), null];
        }
        if ($ambiguous) {
            $this->report_failure('invalidcontent');
            return [self::file_error_part($asset, $id, $name, $links), null];
        }
        return $this->source_part($asset, $linked, $id, $name, $description, $cardmenu, $links);
    }

    /**
     * Выводит источник по подтверждённому inline MIME и режиму документа.
     *
     * @param array $asset Закреплённые метаданные источника.
     * @param list<array> $linked Связанные Data в авторском порядке.
     * @param string $id Доверенный ID области источника.
     * @param string $name Доступное имя источника.
     * @param list<string> $description Строки допущенного описания изображения.
     * @param bool $cardmenu Действие запуска входит в общее меню карточки.
     * @param list<link_secondary> $links Локальные действия загрузки источника и группы.
     * @return array{array,?link_secondary} Часть и действие запуска в меню карточки.
     */
    private function source_part(
        array $asset,
        array $linked,
        string $id,
        string $name,
        array $description,
        bool $cardmenu,
        array $links,
    ): array {
        $kind = self::inline_kind($asset);
        if ($this->standalone || $kind === null) {
            $part = $kind === 'image' && $description !== []
                ? ['textparagraphs' => array_map(self::paragraph(...), $description)] : [];
            return [self::with_file_menu($part, $id, $name, $links), null];
        }
        $start = null;
        if ($kind === 'image') {
            $player = self::image_html($asset['url'], $id, $name, $description);
        } else {
            $player = $this->av_html($kind, $asset, $id, $name, $linked);
            $start = new link_secondary(new moodle_url("#$id"), null, self::literal(self::string('materialstart')), [
                'data-sl-media-start' => $id,
                'hidden' => '',
            ]);
            if (!$cardmenu) {
                $links[] = $start;
                $start = null;
            }
        }

        $media = self::media_context($id, $name);
        $media['playerhtml'] = $cardmenu ? $player : html_writer::tag('p', self::literal($name)) . $player;
        $media['menuhtml'] = self::render_menu($links, $id, $name);
        $media['errorhtml'] = self::error($asset['sourcefilename'])['messagehtml'];
        return [['media' => $media], $start];
    }

    /**
     * Выбирает вид встроенного источника из подтверждённых метаданных снимка.
     *
     * @param array|null $asset DisplayAsset разрешённого источника.
     * @return 'image'|'audio'|'video'|null Вид встроенного источника.
     */
    private static function inline_kind(?array $asset): ?string {
        if (!($asset['file'] ?? null) instanceof stored_file || !($asset['url'] ?? null) instanceof moodle_url) {
            return null;
        }
        return match ($asset['mimetype']) {
            'image/gif', 'image/jpeg', 'image/png', 'image/webp' => 'image',
            'audio/mpeg', 'audio/ogg', 'audio/wav', 'audio/mp4' => 'audio',
            'video/mp4', 'video/ogg', 'video/webm' => 'video',
            default => null,
        };
    }

    /**
     * Извлекает только собственный текст допущенного описания, подтверждённого R.
     *
     * @param int|null $candidateid Однозначный канонический кандидат.
     * @param list<array> $siblings Допущенные кандидаты того же контейнера.
     * @return list<string> Непустые авторские строки описания.
     */
    private static function image_description(?int $candidateid, array $siblings): array {
        if ($candidateid === null) {
            return [];
        }
        foreach ($siblings as $sibling) {
            if ($sibling['nodetype'] !== 'alt' || $sibling['nodeid'] !== $candidateid) {
                continue;
            }
            $lines = [];
            foreach ($sibling['data'] as $entry) {
                if ($entry['datatype'] === 'text' && $entry['datarole'] === 'body' && is_string($entry['value'])) {
                    array_push($lines, ...self::lines($entry['value']));
                }
            }
            return $lines;
        }
        return [];
    }

    /**
     * Строит растровое изображение с доступным коротким и развёрнутым описаниями.
     *
     * @param moodle_url $url Подтверждённый inline URL.
     * @param string $id Доверенный ID области источника.
     * @param string $name Авторское название или имя файла при отсутствии короткого описания.
     * @param list<string> $description Строки допущенного описания.
     * @return string HTML изображения и применимого описания.
     */
    private static function image_html(moodle_url $url, string $id, string $name, array $description): string {
        // Единственная строка остаётся видимым описанием, а имя берётся из заголовка или имени файла.
        if (count($description) > 1 && mb_strlen($description[0], 'UTF-8') <= 160) {
            $name = array_shift($description);
        }
        $attributes = ['src' => $url, 'class' => 'img-fluid', 'aria-describedby' => $description === [] ? null : "$id-description"];
        $html = '<img' . html_writer::attributes($attributes) . ' alt="' . self::literal($name) . '">';
        if ($description !== []) {
            $paragraphs = array_map(static fn(string $line): string => html_writer::tag('p', self::literal($line)), $description);
            $html .= html_writer::div(implode('', $paragraphs), '', ['id' => "$id-description"]);
        }
        return $html;
    }

    /**
     * Готовит нативный AV с дорожками и передаёт исходный тег штатному Video.js при наличии поддержки.
     *
     * @param 'audio'|'video' $kind Вид встроенного элемента.
     * @param array $asset Закреплённые метаданные источника.
     * @param string $id Доверенный ID области источника.
     * @param string $name Доступное имя.
     * @param list<array> $linked Связанные Data в авторском порядке.
     * @return string HTML штатного плеера или нативного AV.
     */
    private function av_html(string $kind, array $asset, string $id, string $name, array $linked): string {
        global $PAGE;

        core_media_manager::instance($PAGE);
        $attributes = ['controls' => '', 'preload' => 'metadata', 'playsinline' => $kind === 'video' ? '' : null];
        $source = html_writer::empty_tag('source', ['src' => $asset['url'], 'type' => $asset['mimetype']]);
        $tracks = array_values(array_filter($linked, self::is_track(...)));
        $multiple = count($tracks) > 1;
        $trackhtml = '';
        foreach ($tracks as $position => $entry) {
            $number = $position + 1;
            $label = $multiple ? self::string('materialsubtitleversion', $number) : self::string('materialsubtitle');
            $trackhtml .= self::track_html($entry['value'], "$id-track-$number", $label, $this->subtitles && $position === 0);
        }
        $literal = self::literal($name);
        $opening = "<$kind" . html_writer::attributes($attributes);
        $body = '>' . $source . $trackhtml . html_writer::end_tag($kind);
        $labels = " aria-label=\"$literal\" title=\"$literal\"";
        $native = $opening . $labels . $body;
        if (!isset(\core\plugininfo\media::get_enabled_plugins()['videojs']) || !class_exists(\media_videojs_plugin::class)) {
            return $native;
        }
        $player = new \media_videojs_plugin();
        // При разборе тега Video.js может принять слова внутри значения за имена атрибутов.
        $options = [core_media_manager::OPTION_ORIGINAL_TEXT => $opening . ' aria-label="" title=""' . $body];
        $supported = $player->list_supported_urls([$asset['url']], $options);
        if ($supported === []) {
            return $native;
        }
        $embedded = self::videojs_setup($player->embed($supported, $name, 0, 0, $options), $kind, $multiple);
        if ($embedded === null) {
            return $native;
        }
        $rendered = preg_replace_callback(
            '/(<' . $kind . '\b[^>]*?) aria-label="" title=""/', static fn(array $match): string => $match[1] . $labels,
            $embedded, 1, $count,
        );
        return $count === 1 && $rendered !== null ? $rendered : $native;
    }

    /**
     * Настраивает локаль штатного плеера и порядок регистрации его дорожек.
     *
     * @param string $embedded HTML, полученный от media_videojs_plugin.
     * @param 'audio'|'video' $kind Вид встроенного элемента.
     * @param bool $multiple Несколько допущенных VTT в данном элементе.
     * @return string|null HTML с настройками либо null для нативного плеера.
     */
    private static function videojs_setup(string $embedded, string $kind, bool $multiple): ?string {
        $pattern = '/(<' . $kind . '\b[^>]*?) data-setup-lazy="([^"]*)"/';
        if (preg_match($pattern, $embedded, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $setup = json_decode(html_entity_decode($match[2][0], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (!$setup instanceof \stdClass || ($multiple && isset($setup->html5) && !$setup->html5 instanceof \stdClass)) {
            return null;
        }
        $setup->language = current_language();
        if ($multiple) {
            // Нативный HTML5 Tech Video.js регистрирует дорожки в обратном порядке.
            $setup->html5 ??= new \stdClass();
            $setup->html5->nativeTextTracks = false;
        }
        $encoded = json_encode($setup);
        if ($encoded === false) {
            return null;
        }
        $attribute = html_writer::attribute('data-setup-lazy', $encoded);
        return substr_replace($embedded, $match[1][0] . $attribute, $match[0][1], strlen($match[0][0]));
    }

    /**
     * Опознаёт дорожку по роли и подтверждённому File API типу.
     *
     * @param array $entry Один допущенный DisplayData.
     * @return bool Дорожку можно передать нативному плееру.
     */
    private static function is_track(array $entry): bool {
        return $entry['datatype'] === 'media' && $entry['datarole'] === 'subtitles'
            && ($entry['value']['file'] ?? null) instanceof stored_file && ($entry['value']['url'] ?? null) instanceof moodle_url
            && $entry['value']['mimetype'] === 'text/vtt';
    }

    /**
     * Строит нативную дорожку без угадывания языка из имени файла.
     *
     * @param array $asset Закреплённые метаданные VTT.
     * @param string $id Доверенный ID дорожки в текущем источнике.
     * @param string $label Локализованная подпись дорожки в меню плеера.
     * @param bool $default Включить дорожку при первом открытии.
     * @return string Нативный track с локализованным сообщением о недоступности.
     */
    private static function track_html(array $asset, string $id, string $label, bool $default): string {
        $attributes = ['kind' => 'subtitles', 'src' => $asset['url'], 'srclang' => 'und', 'id' => $id];
        $literal = self::literal($label);
        $error = self::error($asset['sourcefilename'], 'materialtrackerror')['messagehtml'];
        $attributes['default'] = $default ? '' : null;
        return '<track' . html_writer::attributes($attributes) . " label=\"$literal\" data-sl-track-error=\"$error\">";
    }

    /**
     * Готовит представление связанной авторской расшифровки.
     *
     * @param string|null $value Уже подготовленный буквальный текст.
     * @param string $id Доверенный ID области расшифровки.
     * @param string $name Контекстное имя источника.
     * @return array Часть расшифровки, пустое значение или локальная ошибка.
     */
    private function script_part(mixed $value, string $id, string $name): array {
        if (!is_string($value)) {
            $this->report_failure('invalidcontent');
            return ['error' => self::error()];
        }
        return $this->script_paragraphs(self::paragraphs($value), $id, $name);
    }

    /**
     * Готовит представление допущенного TXT, читая только закреплённый файл.
     *
     * @param array $asset Закреплённые метаданные расшифровки.
     * @param string $id Доверенный ID области расшифровки.
     * @param string $name Контекстное имя.
     * @return array Часть расшифровки или локальная ошибка.
     */
    private function file_script_part(array $asset, string $id, string $name): array {
        if ($asset['mimetype'] !== 'text/plain') {
            return $this->companion_error($asset['sourcefilename'], 'materialfileerror');
        }
        $paragraphs = self::read_script($asset['file'], $asset['filesize']);
        if ($paragraphs === null) {
            $this->report_failure('fileunavailable');
            return ['error' => self::error($asset['sourcefilename'])];
        }
        return $this->script_paragraphs($paragraphs, $id, $name);
    }

    /**
     * Диагностирует ошибку формы уже допущенного вложения на этапе отображения.
     *
     * @param string|null $filename Известное допущенное исходное имя.
     * @param string $key Ключ видимого сообщения.
     * @return array Локальная ошибка вложения.
     */
    private function companion_error(?string $filename, string $key): array {
        $this->report_failure('invalidcontent');
        return ['error' => self::error($filename, $key)];
    }

    /**
     * Диагностирует новую ошибку отображения после принятия ответа.
     *
     * @param 'fileunavailable'|'invalidcontent' $reason Безопасный код причины.
     */
    private function report_failure(string $reason): void {
        $failure = [
            'action' => $this->standalone ? 'card' : 'page',
            'category' => 'contentreadfailure',
            'reason' => $reason,
            'mode' => has_capability('mod/smoothlingua:viewallvariants', $this->context) ? 'staff' : 'learner',
        ];
        if ($this->nodeid !== null) {
            $failure['nodeid'] = $this->nodeid;
        }
        lesson_read_failed::create(['context' => $this->context, 'other' => $failure])->trigger();
    }

    /**
     * Открывает только закреплённую расшифровку в границе размера действующего импорта.
     *
     * @param stored_file $file Допущенный файл text/plain.
     * @param int|null $size Размер принятой записи File API.
     * @return list<array{texthtml:string}>|null Абзацы расшифровки или локальный отказ чтения.
     */
    private static function read_script(stored_file $file, ?int $size): ?array {
        if ($size === null || $size < 0 || $size > deadline::profile()['maxassetbytes']) {
            return null;
        }
        try {
            // Некоторые файловые системы File API сигнализируют об исчезновении файла результатом false.
            $handle = @$file->get_content_file_handle();
        } catch (file_exception) {
            return null;
        }
        if (!is_resource($handle)) {
            return null;
        }
        try {
            return self::read_script_stream($handle, $size, $file->get_contenthash());
        } finally {
            fclose($handle);
        }
    }

    /**
     * Проверяет чтение целых байтов и нормализует границы строк, включая CRLF между блоками.
     *
     * @param resource $handle Открытый поток закреплённого файла.
     * @param int $size Принятый размер файла.
     * @param string $contenthash SHA-1 принятого файла Moodle.
     * @return list<array{texthtml:string}>|null Абзацы или ошибка чтения/кодировки.
     */
    private static function read_script_stream($handle, int $size, string $contenthash): ?array {
        $paragraphs = [];
        $first = true;
        $tail = '';
        $previouscr = false;
        $bytes = 0;
        $digest = hash_init('sha1');
        while (!feof($handle)) {
            $chunk = @fread($handle, 8192);
            if ($chunk === false || ($chunk === '' && !feof($handle))) {
                return null;
            }
            $bytes += strlen($chunk);
            if ($bytes > $size) {
                return null;
            }
            hash_update($digest, $chunk);
            $segments = preg_split('/\r\n|\r|\n/', $previouscr && str_starts_with($chunk, "\n") ? substr($chunk, 1) : $chunk);
            $previouscr = str_ends_with($chunk, "\r");
            $last = array_pop($segments);
            if ($segments === []) {
                $tail .= $last;
                continue;
            }
            $segments[0] = $tail . $segments[0];
            foreach ($segments as $line) {
                if (!self::append_script_line($paragraphs, $line, $first)) {
                    return null;
                }
                $first = false;
            }
            $tail = $last;
        }
        if ($bytes !== $size || hash_final($digest) !== $contenthash || !self::append_script_line($paragraphs, $tail, $first)) {
            return null;
        }
        return $paragraphs;
    }

    /**
     * Проверяет полную UTF-8 строку до добавления её буквального представления.
     *
     * @param list<array{texthtml:string}> $paragraphs Собранные абзацы.
     * @param string $line Строка исходных байтов без завершителя.
     * @param bool $first Первая физическая строка документа.
     * @return bool Строка имеет подходящую кодировку.
     */
    private static function append_script_line(array &$paragraphs, string $line, bool $first): bool {
        if ($first && str_starts_with($line, "\xEF\xBB\xBF")) {
            $line = substr($line, 3);
        }
        if (!mb_check_encoding($line, 'UTF-8') || str_contains($line, "\0")) {
            return false;
        }
        $line = trim($line, " \t");
        if ($line !== '') {
            $paragraphs[] = self::paragraph($line);
        }
        return true;
    }

    /**
     * Возвращает Script с нативным открытием в самостоятельном документе.
     *
     * @param list<array{texthtml:string}> $paragraphs Буквальные абзацы расшифровки.
     * @param string $id Доверенный ID области расшифровки.
     * @param string $name Контекстное имя.
     * @return array Часть расшифровки при наличии текста.
     */
    private function script_paragraphs(array $paragraphs, string $id, string $name): array {
        if ($paragraphs === []) {
            return [];
        }
        $media = self::media_context($id, $name);
        $media['script'] = [
            'toggle' => !$this->standalone,
            'panelid' => "$id-script",
            'labelhtml' => self::literal(self::string('materialscriptaction', $name)),
            'paragraphs' => $paragraphs,
        ];
        return ['media' => $media];
    }

    /**
     * Добавляет меню источника к локальной ошибке без потери разрешённых загрузок.
     *
     * @param array $asset Закреплённые метаданные или известное имя недоступного файла.
     * @param string $id Доверенный ID значения.
     * @param string $name Доступное имя.
     * @param list<link_secondary> $links Применимые действия группы.
     * @return array Часть с ошибкой.
     */
    private static function file_error_part(array $asset, string $id, string $name, array $links): array {
        return self::with_file_menu(['error' => self::error($asset['sourcefilename'] ?? null)], $id, $name, $links);
    }

    /**
     * Размещает на месте файла применимые независимые действия Moodle.
     *
     * @param array $part Уже готовая часть локального файла.
     * @param string $id Доверенный ID значения.
     * @param string $name Доступное имя.
     * @param list<link_secondary> $links Применимые ссылки загрузки.
     * @return array Часть с локальным меню при наличии действий.
     */
    private static function with_file_menu(array $part, string $id, string $name, array $links): array {
        if ($links === []) {
            return $part;
        }
        $media = $part['media'] ?? self::media_context($id, $name);
        $media['menuhtml'] = self::render_menu($links, $id, $name);
        if (isset($part['error'])) {
            $media['playerhtml'] = html_writer::tag('p', $part['error']['messagehtml'], ['class' => 'text-danger']);
        } else if ($part === []) {
            $media['playerhtml'] = html_writer::tag('p', self::literal($name));
        }
        return ['media' => $media];
    }

    /**
     * Строит элементы меню оригиналов только из переданных URL закреплённых файлов.
     *
     * @param list<array> $data Допущенные Data данного меню.
     * @return list<link_secondary> Действия в авторском порядке.
     */
    private static function download_links(array $data): array {
        $downloads = [];
        $counts = [];
        foreach ($data as $entry) {
            if ($entry['datatype'] !== 'media' || !($entry['value']['file'] ?? null) instanceof stored_file
                    || !($entry['value']['downloadurl'] ?? null) instanceof moodle_url) {
                continue;
            }
            $key = match ($entry['datarole']) {
                'script' => 'materialdownloadscript',
                'subtitles' => 'materialdownloadsubtitles',
                default => 'materialdownloadmedia',
            };
            $downloads[] = [$key, $entry['value']];
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        $links = [];
        foreach ($downloads as [$key, $asset]) {
            $text = self::string($key);
            if ($counts[$key] > 1) {
                $text .= ' (' . self::filename($asset) . ')';
            }
            $links[] = new link_secondary($asset['downloadurl'], null, self::literal($text));
        }
        return $links;
    }

    /**
     * Рендерит штатное меню с постоянными связями trigger, menubar и dropdown.
     *
     * @param list<link_secondary> $actions Применимые действия области.
     * @param string $domid Доверенный ID карточки или файла.
     * @param string $name Контекстное имя для меню и объявления.
     * @param string $headingid Доверенный ID собственного заголовка или пустая строка.
     * @return string HTML штатного меню, если есть действия.
     */
    private static function render_menu(array $actions, string $domid, string $name, string $headingid = ''): string {
        global $PAGE;

        if ($actions === []) {
            return '';
        }
        $label = $headingid === '' ? self::string('materialactions', $name) : get_string('actions');
        $html = card_menu::render($PAGE->get_renderer('core'), $actions, $domid, $label, $headingid);
        return '<div data-sl-material-menu data-sl-menu-name="' . self::literal($name) . '">' . $html . '</div>';
    }

    /**
     * Заполняет неприменимые секции, исключая подстановку родительского контекста Mustache.
     *
     * @param array $content Конкретное значение части.
     * @param list<array{texthtml:string}> $hints Собственная подсказка значения.
     * @return array Явный контекст общего шаблона.
     */
    private static function part(array $content, array $hints = []): array {
        return $content + [
            'hintparagraphs' => $hints,
            'label' => '',
            'textparagraphs' => [],
            'formattedhtml' => '',
            'table' => false,
            'collection' => false,
            'media' => false,
            'error' => false,
        ];
    }

    /**
     * Заполняет явные секции собственного представления файла или расшифровки.
     *
     * @param string $id Доверенный ID области.
     * @param string $name Контекстное имя.
     * @return array Контекст частичного шаблона медиа.
     */
    private static function media_context(string $id, string $name): array {
        return [
            'domid' => $id,
            'namehtml' => self::literal($name),
            'playerhtml' => '',
            'menuhtml' => '',
            'errorhtml' => '',
            'script' => false,
        ];
    }

    /**
     * Готовит локальную ошибку с разрешённым именем файла при его наличии.
     *
     * @param string|null $filename Известное допущенное исходное имя.
     * @param string $key Ключ сообщения для известного файла.
     * @return array{messagehtml:string} Литерал сообщения.
     */
    private static function error(?string $filename = null, string $key = 'materialfileerror'): array {
        $message = $filename !== null && $filename !== '' ? self::string($key, $filename) : self::string('materialinvalid');
        return ['messagehtml' => self::literal($message)];
    }

    /**
     * Возвращает исходное имя файла, включая имя «0».
     *
     * @param mixed $asset Допущенные метаданные либо повреждённое значение DisplayData.
     * @return string Исходное имя либо локализованное имя типа материала.
     */
    private static function filename(mixed $asset): string {
        $name = is_array($asset) ? ($asset['sourcefilename'] ?? null) : null;
        return is_string($name) && $name !== '' ? $name : self::string('nodetype_media');
    }

    /**
     * Выделяет непустые строки подготовленной прозы или DSL-тела.
     *
     * @param string $text Исходный текст одного значения.
     * @return list<string> Непустые строки в авторском порядке.
     */
    private static function lines(string $text): array {
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $line = trim($line, " \t");
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        return $lines;
    }

    /**
     * Выделяет обычные литеральные абзацы без повторного разбора DSL.
     *
     * @param string $text Уже подготовленный текст.
     * @return list<array{texthtml:string}> Экранированные абзацы.
     */
    private static function paragraphs(string $text): array {
        return array_map(self::paragraph(...), self::lines($text));
    }

    /**
     * Готовит один текстовый литерал для абзаца или ячейки.
     *
     * @param string $line Обычный текст.
     * @return array{texthtml:string} Литеральный слот.
     */
    private static function paragraph(string $line): array {
        return ['texthtml' => self::literal($line)];
    }

    /**
     * Экранирует литерал без повторного толкования авторских числовых ссылок.
     *
     * @param string $text Исходное обычное значение.
     * @return string Готовый HTML-литерал для текста или атрибута в кавычках.
     */
    private static function literal(string $text): string {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
    }

    /**
     * Получает строку интерфейса материалов.
     *
     * @param string $key Идентификатор строки.
     * @param string|int|null $value Применимый аргумент строки.
     * @return string Локализованный обычный текст.
     */
    private static function string(string $key, string|int|null $value = null): string {
        return get_string($key, 'mod_smoothlingua', $value);
    }
}
