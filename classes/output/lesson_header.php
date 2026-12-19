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

use core\output\html_writer;
use Dom\HTMLDocument;

/**
 * Проекция названия урока в штатный заголовок страницы Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lesson_header {
    /** @var string Разделители HTML. */
    private const string SPACE = " \t\n\f\r";

    /** @var string Имя и необязательное значение атрибута HTML. */
    private const string ATTRIBUTE = <<<'REGEX'
([^ \t\n\f\r=/>]++)(?:[ \t\n\f\r]*=[ \t\n\f\r]*("[^"]*"|'[^']*'|[^"' \t\n\f\r>][^ \t\n\f\r>]*))?
REGEX;

    /** @var list<string> Элементы с текстом, в котором теги не распознаются. */
    private const array RAWTEXT = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript'];

    /**
     * Подставляет название в подтверждённый H1 или разрешает локальный H1 при его отсутствии.
     *
     * @param string $headerhtml Префикс страницы от header().
     * @param string $nativecontext Закрытый фрагмент context_header() того же рендерера.
     * @param string $titlehtml Литеральный HTML-текст названия, экранированный вызывающим кодом.
     * @param string $headingid DOM ID, построенный из проверенного CM.
     * @return array{headerhtml:string, showlessonheading:bool, corelessonheading:bool}
     */
    public static function apply(string $headerhtml, string $nativecontext, string $titlehtml, string $headingid): array {
        $result = ['headerhtml' => $headerhtml, 'showlessonheading' => false, 'corelessonheading' => false];
        $layout = self::layout($headerhtml, $nativecontext);
        if ($layout === null || count($layout['landmarks']) > 1) {
            return $result;
        }

        $landmark = $layout['landmarks'][0] ?? null;
        if ($landmark !== null && $landmark['end'] === null) {
            return $result;
        }
        $headings = $landmark === null ? [] : self::within($layout['headings'], $landmark['start'], $landmark['end']);
        $contexts = [];
        $contextlength = strlen($nativecontext);
        foreach ($layout['contexts'] as $at) {
            if ($landmark !== null && $at >= $landmark['start'] && $at + $contextlength <= $landmark['end']) {
                $contexts[] = $at;
            } else if (self::within($layout['headings'], $at, $at + $contextlength) !== []) {
                return $result;
            }
        }
        if ($headings === []) {
            $result['showlessonheading'] = true;
            return $result;
        }
        if (count($contexts) !== 1 || ($heading = self::context_heading($nativecontext)) === null) {
            return $result;
        }
        if (count($headings) === 1 && $heading['text'] === htmlspecialchars_decode($titlehtml, ENT_QUOTES)) {
            $result['corelessonheading'] = true;
            return $result;
        }

        $result['headerhtml'] = substr_replace(
            $headerhtml,
            html_writer::span($titlehtml, '', ['id' => $headingid]),
            $contexts[0] + $heading['start'],
            $heading['length'],
        );
        return $result;
    }

    /**
     * Собирает координаты штатных областей и точных совпадений, начиная с действующего тега.
     *
     * @param string $html Префикс рендерера.
     * @param string $nativecontext Фрагмент того же рендерера.
     * @return array{landmarks:list<array{start:int,end:?int}>,headings:list<int>,contexts:list<int>}|null
     */
    private static function layout(string $html, string $nativecontext): ?array {
        $landmarks = [];
        $headers = [];
        $headings = [];
        $contexts = [];
        $leading = strspn($nativecontext, self::SPACE);
        $length = strlen($nativecontext);
        $tags = self::tags($html);
        foreach ($tags as $tag) {
            $start = $tag['start'] - $leading;
            if (
                !$tag['closing'] && $length > $leading && $start >= 0
                && substr_compare($html, $nativecontext, $start, $length) === 0
            ) {
                $contexts[] = $start;
            }
            if ($tag['name'] === 'header') {
                if ($tag['closing']) {
                    $index = array_pop($headers);
                    if ($index !== null) {
                        $landmarks[$index]['end'] = $tag['start'];
                    }
                } else {
                    $index = null;
                    if (self::is_page_heading($tag['attributes'])) {
                        $index = count($landmarks);
                        $landmarks[] = ['start' => $tag['end'], 'end' => null];
                    }
                    $headers[] = $index;
                }
            } else if ($tag['name'] === 'h1' && !$tag['closing']) {
                $headings[] = $tag['start'];
            }
        }
        return $tags->getReturn() ? compact('landmarks', 'headings', 'contexts') : null;
    }

    /**
     * Проверяет значение маркера core/full_header с учётом правил атрибутов HTML.
     *
     * @param string $attributes Исходные байты атрибутов тега header.
     * @return bool Присутствует data-for со значением page-heading.
     */
    private static function is_page_heading(string $attributes): bool {
        preg_match_all('~' . self::ATTRIBUTE . '~', $attributes, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if (strtolower($match[1]) === 'data-for') {
                $value = $match[2] ?? '';
                if (str_starts_with($value, '"') || str_starts_with($value, "'")) {
                    $value = substr($value, 1, -1);
                }
                return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') === 'page-heading';
            }
        }
        return false;
    }

    /**
     * Выбирает координаты внутри полуоткрытого диапазона байтов.
     *
     * @param list<int> $offsets Координаты начала тегов.
     * @param int $start Начало диапазона.
     * @param int $end Конец диапазона.
     * @return list<int> Координаты внутри диапазона.
     */
    private static function within(array $offsets, int $start, int $end): array {
        return array_values(array_filter($offsets, static fn(int $at): bool => $at >= $start && $at < $end));
    }

    /**
     * Проверяет единственный закрытый корень и связывает его H1 с внутренним диапазоном в исходных байтах.
     *
     * @param string $html Закрытый фрагмент публичного context_header().
     * @return array{start:int,length:int,text:string}|null
     */
    private static function context_heading(string $html): ?array {
        $tags = self::tags($html);
        $first = strspn($html, self::SPACE);
        $last = strlen(rtrim($html, self::SPACE));
        $root = null;
        $depth = 0;
        $open = [];
        $close = [];
        foreach ($tags as $tag) {
            if ($root === null) {
                if ($tag['start'] !== $first || $tag['closing']) {
                    return null;
                }
                $root = $tag['name'];
            }
            if ($tag['name'] === $root) {
                $depth += $tag['closing'] ? -1 : 1;
                if ($depth === 0 && $tag['end'] !== $last) {
                    return null;
                }
            }
            if ($tag['name'] === 'h1') {
                if ($tag['closing']) {
                    $close[] = $tag['start'];
                } else {
                    $open[] = $tag['end'];
                }
            }
        }
        if (!$tags->getReturn() || $depth !== 0 || count($open) !== 1 || count($close) !== 1 || $open[0] > $close[0]) {
            return null;
        }

        return self::heading_text($html, $open[0], $close[0]);
    }

    /**
     * Подтверждает в HTML5 DOM, что обе байтовые границы принадлежат одному H1.
     *
     * @param string $html Закрытый фрагмент публичного context_header().
     * @param int $start Первый байт содержимого H1.
     * @param int $end Конец содержимого H1.
     * @return array{start:int,length:int,text:string}|null
     */
    private static function heading_text(string $html, int $start, int $end): ?array {
        $openmarker = 'smoothlingua-context-h1-start';
        $closemarker = 'smoothlingua-context-h1-end';
        if (str_contains($html, $openmarker) || str_contains($html, $closemarker)) {
            return null;
        }
        // Комментарии остаются только в разбираемой копии и обнаруживают неявное закрытие H1.
        $marked = substr_replace($html, "<!--$closemarker-->", $end, 0);
        $marked = substr_replace($marked, "<!--$openmarker-->", $start, 0);
        $document = HTMLDocument::createFromString('<!DOCTYPE html>' . $marked, LIBXML_NOERROR, 'UTF-8');
        $headings = $document->getElementsByTagName('h1');
        if ($document->body?->childElementCount !== 1 || $headings->length !== 1) {
            return null;
        }
        $heading = $headings->item(0);
        if (
            !($heading->firstChild instanceof \Dom\Comment) || $heading->firstChild->data !== $openmarker
            || !($heading->lastChild instanceof \Dom\Comment) || $heading->lastChild->data !== $closemarker
        ) {
            return null;
        }
        return ['start' => $start, 'length' => $end - $start, 'text' => $heading->textContent];
    }

    /**
     * Читает границы действующих тегов без создания DOM префикса Moodle.
     *
     * @param string $html Исходные байты рендерера.
     * @return \Generator<int,array{name:string,closing:bool,start:int,end:int,attributes:string},mixed,bool>
     */
    private static function tags(string $html): \Generator {
        $pattern = '~\G<(/?)([a-zA-Z][^ \t\n\f\r/>]*+)([ \t\n\f\r]*(?:'
            . self::ATTRIBUTE . '[ \t\n\f\r]*)*)/?>~';
        $offset = 0;
        $templates = 0;
        while (($start = strpos($html, '<', $offset)) !== false) {
            if (substr_compare($html, '<!--', $start, 4) === 0) {
                if (preg_match('~\G<!--(?:-?>|.*?--!?>)~s', $html, $match, 0, $start) !== 1) {
                    return false;
                }
                $offset = $start + strlen($match[0]);
                continue;
            }
            if (substr_compare($html, '<!', $start, 2) === 0 || substr_compare($html, '<?', $start, 2) === 0) {
                $end = strpos($html, '>', $start + 2);
                if ($end === false) {
                    return false;
                }
                $offset = $end + 1;
                continue;
            }
            if (preg_match($pattern, $html, $match, 0, $start) !== 1) {
                if (preg_match('~\G</?[a-zA-Z]~', $html, $match, 0, $start) === 1) {
                    return false;
                }
                $offset = $start + 1;
                continue;
            }
            $name = strtolower($match[2]);
            $closing = $match[1] === '/';
            $end = $start + strlen($match[0]);
            $offset = $end;
            if ($name === 'template') {
                $templates = max(0, $templates + ($closing ? -1 : 1));
                continue;
            }
            if ($templates === 0) {
                yield ['name' => $name, 'closing' => $closing, 'start' => $start, 'end' => $end, 'attributes' => $match[3]];
            }
            if (!$closing && in_array($name, self::RAWTEXT, true)) {
                $offset = self::raw_end($html, $name, $offset);
                if ($offset === null) {
                    return false;
                }
            } else if (!$closing && $name === 'plaintext') {
                return false;
            }
        }
        return $templates === 0;
    }

    /**
     * Находит действующий закрывающий тег текстовой области.
     *
     * @param string $html Исходные байты рендерера.
     * @param string $name Имя специального HTML-элемента.
     * @param int $offset Первый байт содержимого.
     * @return int|null Координата закрывающего тега либо отсутствие границы.
     */
    private static function raw_end(string $html, string $name, int $offset): ?int {
        if ($name !== 'script') {
            $found = preg_match("~</$name(?=[ \t\n\f\r/>])~i", $html, $match, PREG_OFFSET_CAPTURE, $offset);
            return $found === 1 ? $match[0][1] : null;
        }

        // В экранированном script последовательность <script открывает двойное экранирование.
        $escaped = 0;
        $pattern = '~<!--|-->|</?script(?=[ \t\n\f\r/>])~i';
        while (preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$token, $start] = $match[0];
            $offset = $start + strlen($token);
            switch (strtolower($token)) {
                case '<!--':
                    $escaped = max(1, $escaped);
                    break;
                case '-->':
                    $escaped = 0;
                    break;
                case '<script':
                    if ($escaped === 1) {
                        $escaped = 2;
                    }
                    break;
                case '</script':
                    if ($escaped !== 2) {
                        return $start;
                    }
                    $escaped = 1;
                    break;
            }
        }
        return null;
    }
}
