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

namespace mod_smoothlingua\local\player;

use context_module;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\XPath;
use texteditor;
use UnexpectedValueException;

/**
 * Единые форматы, представления и файловые ограничения свободного ответа.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class written_response {
    /** @var list<string> Поддерживаемая текстовая разметка. */
    private const array ELEMENTS = [
        'a', 'b', 'blockquote', 'br', 'code', 'dd', 'div', 'dl', 'dt', 'em', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'i', 'li', 'ol', 'p', 'pre', 's', 'span', 'strong', 'sub', 'sup', 'u', 'ul',
    ];

    /** @var list<string> Элементы с внешними данными, исполняемым или инертным содержимым. */
    private const array REMOVE = [
        'audio', 'canvas', 'embed', 'frame', 'frameset', 'iframe', 'img', 'input', 'link', 'math', 'meta', 'object',
        'picture', 'script', 'source', 'style', 'svg', 'template', 'track', 'video',
    ];

    /** Определяет допустимость нормализованного целого формата Moodle. */
    public static function supports(int $format): bool {
        return in_array($format, [(int) FORMAT_HTML, (int) FORMAT_PLAIN, (int) FORMAT_MOODLE, (int) FORMAT_MARKDOWN], true);
    }

    /** Возвращает допустимые форматы выбранного штатным способом редактора. */
    public static function editor_formats(): array {
        return self::supported_formats(self::preferred_editor());
    }

    /**
     * Закрепляет штатный редактор и доступные форматы для текущего просмотра.
     *
     * @return array{editor:string,formats:list<int>,preferred:int} Серверная конфигурация живого просмотра.
     */
    public static function editor_context(): array {
        $editor = self::preferred_editor();
        // Имена классов могут отличаться от имён плагинов, например при class_alias у TinyMCE.
        $name = array_find_key(editors_get_enabled(), static fn(texteditor $enabled): bool => $enabled::class === $editor::class)
            ?? 'textarea';
        $formats = self::supported_formats($editor);
        $preferred = $name === 'textarea' ? (int) FORMAT_PLAIN : (int) $editor->get_preferred_format();
        return [
            'editor' => $name,
            'formats' => $formats,
            'preferred' => in_array($preferred, $formats, true) ? $preferred : $formats[0],
        ];
    }

    /**
     * Готовит исходник для допущенного редактируемого поля и при необходимости регистрирует требования.
     *
     * @param string $initial Литеральный авторский текст.
     * @param array{textvalue:string,textformat:int}|null $saved Существующая совместимая пара.
     * @param context_module $context Допущенный контекст модуля.
     * @param string|null $elementid Физический ID только при регистрации требований.
     * @param array{editor:string,formats:list<int>,preferred:int}|null $editorcontext Закреплённый выбор из живого просмотра.
     * @return array{editor:string,textformat:int,value:string} Значение для экранированной подстановки.
     */
    public static function editor(
        string $initial,
        ?array $saved,
        context_module $context,
        ?string $elementid = null,
        ?array $editorcontext = null,
    ): array {
        global $CFG;
        require_once($CFG->libdir . '/editorlib.php');

        $editorcontext ??= self::editor_context();
        $name = $editorcontext['editor'];
        $formats = $editorcontext['formats'];
        $plain = (int) FORMAT_PLAIN;
        $html = (int) FORMAT_HTML;
        $format = $editorcontext['preferred'];
        $editor = editors_get_enabled()[$name] ?? null;
        if ($editor === null || !$editor->supported_by_browser()
                || array_diff($formats, self::supported_formats($editor)) !== []) {
            $name = 'textarea';
            $editor = get_texteditor($name);
        }
        $initial = widget_input::normalize_lines($initial);
        if ($saved === null) {
            $value = self::editor_literal($initial, $format, $context);
        } else {
            $source = $saved['textvalue'];
            $sourceformat = $saved['textformat'];
            if (!in_array($sourceformat, $formats, true) && in_array($html, $formats, true)) {
                $format = $html;
            } else if (in_array($sourceformat, $formats, true)) {
                $format = $sourceformat;
            }
            $value = match (true) {
                $format === $html => $sourceformat === $plain
                    ? self::editor_literal($source, $format, $context)
                    : self::html($source, $sourceformat, $context),
                $format === $sourceformat => $source,
                default => self::editor_literal(self::plain($source, $sourceformat, $context), $format, $context),
            };
        }
        if ($elementid !== null) {
            if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/', $elementid)) {
                throw new UnexpectedValueException('Invalid SmoothLingua editor element ID.');
            }
            $editor->set_text($value);
            $editor->use_editor($elementid, [
                'context' => $context,
                'maxfiles' => 0,
                'subdirs' => 0,
                'enable_filemanagement' => false,
                'autosave' => false,
            ], []);
        }
        return ['editor' => $name, 'textformat' => $format, 'value' => $value];
    }

    /** Получает редактор с учётом настроек пользователя и сайта. */
    private static function preferred_editor(): texteditor {
        global $CFG;
        require_once($CFG->libdir . '/editorlib.php');

        $editor = editors_get_preferred_editor();
        return self::supported_formats($editor) === [] ? get_texteditor('textarea') : $editor;
    }

    /** Ограничивает редактор общим списком форматов ответа. */
    private static function supported_formats(texteditor $editor): array {
        return array_values(array_filter(array_map('intval', $editor->get_supported_formats()), self::supports(...)));
    }

    /** Кодирует литеральный текст для подходящего редакторного формата. */
    private static function editor_literal(string $text, int $format, context_module $context): string {
        if ($format === (int) FORMAT_HTML) {
            return self::html($text, (int) FORMAT_PLAIN, $context);
        }
        if ($format === (int) FORMAT_PLAIN) {
            return $text;
        }
        $escaped = htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return $format === (int) FORMAT_MARKDOWN ? preg_replace('/[\\\\`*_{}\[\]()#+.!|>-]/u', '\\\\$0', $escaped) : $escaped;
    }

    /** Проверяет принятую пару, включая вход резервного восстановления. */
    public static function validate(string $text, int $format): void {
        self::validate_source($text, $format);
        if ($format !== (int) FORMAT_PLAIN) {
            self::structure(self::source_html($text, $format), rejectresources: true);
        }
    }

    /** Нормализует новую пару до сохранения и исключает служебную пустую HTML-разметку редактора. */
    public static function prepare(string $text, int $format, context_module $context): string {
        $text = widget_input::normalize_lines($text);
        self::validate_source($text, $format);
        if ($format === (int) FORMAT_HTML) {
            $text = self::html($text, $format, $context);
            return widget_input::has_nonblank_text(self::meaning($text, $format)) ? $text : '';
        }
        self::validate($text, $format);
        return $text;
    }

    /**
     * Форматирует ответ для допущенного вывода, без привязки к предпочтению редактора.
     *
     * @param string $text Текст принятой пары.
     * @param int $format Целый формат Moodle принятой пары.
     * @param context_module $context Допущенный контекст модуля.
     * @param bool $player Сохранять оформление заголовков ответа внутри структуры урока.
     * @return string Безопасный HTML.
     */
    public static function html(string $text, int $format, context_module $context, bool $player = false): string {
        self::validate_source($text, $format);
        if ($text === '') {
            return '';
        }
        $text = widget_input::normalize_lines($text);
        $literal = $format === (int) FORMAT_PLAIN;
        if ($literal) {
            // Moodle s() восстанавливает числовые сущности. Здесь они принадлежат литеральному тексту.
            $text = str_replace(
                ["  ", "\n"],
                ['&nbsp; ', '<br>'],
                htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            );
            $format = (int) FORMAT_HTML;
        }
        $html = format_text($text, $format, ['context' => $context, 'noclean' => false, 'trusted' => false, 'filter' => false]);
        $body = self::structure($html, literal: $literal);
        if ($player) {
            // Заголовки ответа сохраняют типографику Moodle внутри структуры карточки урока.
            foreach ($body->querySelectorAll('h1, h2, h3, h4, h5, h6') as $heading) {
                $block = $heading->ownerDocument->createElement('div');
                $block->setAttribute('class', $heading->localName);
                $block->append(...iterator_to_array($heading->childNodes));
                $heading->replaceWith($block);
            }
        }
        return $body->innerHTML;
    }

    /** Преобразует принятую сохранённую пару в читаемый текст экспорта. */
    public static function plain(string $text, int $format, context_module $context): string {
        if ($format === (int) FORMAT_PLAIN) {
            self::validate_source($text, $format);
            return widget_input::normalize_lines($text);
        }
        return self::readable(self::html($text, $format, $context));
    }

    /** Даёт сравнимое содержание для сдачи, истории и проверки восстановленной работы. */
    public static function meaning(string $text, int $format): string {
        self::validate_source($text, $format);
        $text = widget_input::normalize_lines($text);
        $plain = $format === (int) FORMAT_PLAIN ? $text : self::readable(self::source_html($text, $format));
        return str_replace("\u{00A0}", ' ', $plain);
    }

    /** Проверяет формат и возможность точного хранения UTF-8. */
    private static function validate_source(string $text, int $format): void {
        if (!self::supports($format) || !mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
            throw new UnexpectedValueException('Invalid SmoothLingua written response.');
        }
    }

    /** Получает структуру Moodle до очистки для проверки ресурсов без контекста при restore. */
    private static function source_html(string $text, int $format): string {
        return match ($format) {
            (int) FORMAT_MOODLE => text_to_html($text),
            (int) FORMAT_MARKDOWN => markdown_to_html($text),
            default => $text,
        };
    }

    /**
     * Разбирает и ограничивает HTML-фрагмент. Для принятого источника активный ресурс является ошибкой.
     *
     * @param string $html Исходная разметка или результат форматирования.
     * @param bool $rejectresources Отклонять обнаруженные ресурсы при допуске источника.
     * @param bool $literal Содержимое текстовых узлов пришло из литерального формата.
     * @return Element Тело очищенного HTML-фрагмента.
     */
    private static function structure(string $html, bool $rejectresources = false, bool $literal = false): Element {
        $document = HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR, 'UTF-8');
        $body = $document->body;
        // Снимок списка позволяет удалять узлы и атрибуты без пропуска соседних элементов.
        foreach (iterator_to_array($document->querySelectorAll('body *, head *')) as $element) {
            $tag = $element->localName;
            if (in_array($tag, self::REMOVE, true)) {
                self::reject_resource($rejectresources);
                $element->remove();
                continue;
            }
            foreach (iterator_to_array($element->attributes) as $attribute) {
                $name = $attribute->name;
                if ($tag === 'a' && $name === 'href' && self::ordinary_link($attribute->value)) {
                    continue;
                }
                if (in_array($name, [
                    'href', 'xlink:href', 'src', 'srcset', 'poster', 'data', 'background', 'srcdoc', 'action', 'formaction',
                    'data-mce-src', 'data-mce-object', 'data-mce-p-src', 'data-mce-p-data',
                ], true) || ($name === 'style' && preg_match('/(?:url|image-set)\s*\(/i', $attribute->value))) {
                    self::reject_resource($rejectresources);
                }
                $element->removeAttributeNode($attribute);
            }
            if (!in_array($tag, self::ELEMENTS, true)) {
                $element->replaceWith(...iterator_to_array($element->childNodes));
            }
        }
        foreach ((new XPath($document))->query('.//text()', $body) as $node) {
            if (!$literal && stripos($node->data, '@@PLUGINFILE@@') !== false) {
                self::reject_resource($rejectresources);
                $node->data = str_ireplace('@@PLUGINFILE@@', '', $node->data);
            }
        }
        return $body;
    }

    /** Разрешает обычные ссылки, исключая вложения и нестандартные схемы. */
    private static function ordinary_link(string $url): bool {
        $normalized = $url;
        for ($depth = 0; $depth < 4; $depth++) {
            $decoded = rawurldecode($normalized);
            if ($decoded === $normalized) {
                break;
            }
            $normalized = $decoded;
        }
        if (rawurldecode($normalized) !== $normalized) {
            return false;
        }
        $normalized = preg_replace('/[\x00-\x20\x7f]+/', '', strtolower($normalized));
        if (str_contains($normalized, '@@pluginfile@@')
                || preg_match('~(?:^|[/\\\\])(?:draftfile|(?:token)?pluginfile)\.php(?:$|[^a-z0-9_.-])~', $normalized)) {
            return false;
        }
        $scheme = parse_url($normalized, PHP_URL_SCHEME);
        return $scheme === null || in_array($scheme, ['http', 'https', 'mailto', 'tel'], true);
    }

    /** Отклоняет подложный ресурс без включения содержимого в ошибку. */
    private static function reject_resource(bool $reject): void {
        if ($reject) {
            throw new UnexpectedValueException('Resource in SmoothLingua written response.');
        }
    }

    /** Сохраняет явные разрывы, которые штатный преобразователь иначе обрезает или объединяет. */
    private static function readable(string $html): string {
        $body = self::structure($html);
        $marker = 'smoothlingua-line-' . bin2hex(random_bytes(12));
        foreach (iterator_to_array($body->querySelectorAll('br, b, strong, s, h1, h2, h3, h4, h5, h6')) as $element) {
            $tag = $element->localName;
            if ($tag === 'br') {
                $next = $element->nextSibling;
                if ($next instanceof \Dom\Text) {
                    $next->data = ltrim($next->data, "\r\n");
                }
                $element->replaceWith($marker);
            } else if ($tag[0] === 'h') {
                $paragraph = $element->ownerDocument->createElement('p');
                $paragraph->append(...iterator_to_array($element->childNodes));
                $element->replaceWith($paragraph);
            } else {
                $element->replaceWith(...iterator_to_array($element->childNodes));
            }
        }
        $text = html_to_text($body->innerHTML, 0, false);
        return str_replace($marker, "\n", trim($text, "\n"));
    }
}
