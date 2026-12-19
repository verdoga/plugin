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

namespace mod_smoothlingua\local\import;

use core\context\coursecat;
use core\context\system;
use core\context\user;
use invalid_parameter_exception;
use moodle_exception;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/repository/lib.php');

/**
 * Переносит описание нового курса между редактором Moodle и закрытым снимком импорта.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @phpstan-type Editor array{text:string,format:int,itemid:int}
 */
final class course_summary {
    /** @var string Компонент закрытой файловой области. */
    private const string COMPONENT = 'mod_smoothlingua';

    /** @var string Временные вложения одного принятого решения. */
    private const string FILEAREA = 'importsummary';

    /** @var list<string> Форматы, поддерживаемые импортной формой. */
    private const array FORMATS = [FORMAT_MOODLE, FORMAT_HTML, FORMAT_PLAIN, FORMAT_MARKDOWN];

    /**
     * Формирует настройки редактора для предварительно разрешённой категории.
     *
     * @param coursecat $category Контекст категории создания.
     * @return array Настройки редактора и File API Moodle.
     */
    public static function options(coursecat $category): array {
        global $CFG;

        return [
            'context' => $category,
            'subdirs' => 0,
            'maxfiles' => EDITOR_UNLIMITED_FILES,
            'maxbytes' => (int) $CFG->maxbytes,
            'trusttext' => false,
            'noclean' => true,
            'return_types' => FILE_INTERNAL,
        ];
    }

    /**
     * Заменяет снимок новым принятым описанием в транзакции подтверждения.
     *
     * @param int $importid Принадлежащее инициатору задание под блокировкой.
     * @param array $editor Вложенное поле подтверждённой формы.
     * @param array $options Настройки выбранной категории.
     * @return array{newsummary:string,newsummaryformat:int} Временные поля задания.
     */
    public static function store(int $importid, array $editor, array $options): array {
        global $USER;

        self::require_owner($importid);
        [$editor, $text, $files] = self::checked_draft($editor, (int) $USER->id);
        $context = system::instance();
        $data = file_postupdate_standard_editor(
            (object) ['summary_editor' => $editor],
            'summary',
            $options,
            $context,
            self::COMPONENT,
            self::FILEAREA,
            $importid,
        );
        $storedfiles = self::files($context->id, self::COMPONENT, self::FILEAREA, $importid);
        if ($data->summary !== $text || $data->summaryformat !== $editor['format'] || $storedfiles !== $files) {
            throw new moodle_exception('importsummaryfilesinvalid', self::COMPONENT);
        }
        return ['newsummary' => $data->summary, 'newsummaryformat' => $data->summaryformat];
    }

    /**
     * Создаёт свежий черновик инициатора из принятого снимка.
     *
     * @param int $importid Принадлежащее инициатору задание.
     * @param string $text Сохранённый текст с маркерами File API.
     * @param int $format Сохранённый формат описания.
     * @param array $options Настройки выбранной категории.
     * @return Editor Значение редактора для повторной формы или Course API.
     */
    public static function prepare(int $importid, string $text, int $format, array $options): array {
        global $USER;

        $job = self::require_owner($importid);
        if (!self::valid_text($text) || !in_array((string) $format, self::FORMATS, true)) {
            throw new invalid_parameter_exception();
        }
        $contextid = system::instance()->id;
        $files = self::files($contextid, self::COMPONENT, self::FILEAREA, $importid);
        self::require_links($text, $format, $files);

        $draftid = 0;
        $drafttext = file_prepare_draft_area($draftid, $contextid, self::COMPONENT, self::FILEAREA, $importid, $options, $text);
        $draftfiles = self::files(user::instance((int) $USER->id)->id, 'user', 'draft', $draftid);
        if (
            $draftid === (int) $job->draftitemid || $draftfiles !== $files
            || file_rewrite_urls_to_pluginfile($drafttext, $draftid) !== $text
        ) {
            file_clear_draft_area($draftid);
            throw new moodle_exception('importsummaryfilesinvalid', self::COMPONENT);
        }
        return ['text' => $drafttext, 'format' => $format, 'itemid' => $draftid];
    }

    /**
     * Удаляет временные файлы одного задания и проверяет завершение операции.
     *
     * @param int $importid Задание под блокировкой. Пару полей очищает вызывающий код.
     */
    public static function clear(int $importid): void {
        global $DB;

        if ($importid <= 0) {
            throw new invalid_parameter_exception();
        }
        $DB->mark_tables_for_primary('files', 'files_reference');
        $contextid = system::instance()->id;
        $storage = get_file_storage();
        $storage->delete_area_files($contextid, self::COMPONENT, self::FILEAREA, $importid);
        // Подтверждение очистки учитывает также корневую запись области.
        if ($storage->get_area_files($contextid, self::COMPONENT, self::FILEAREA, $importid, '', true, 0, 0, 1) !== []) {
            throw new moodle_exception('importsummaryfilesinvalid', self::COMPONENT);
        }
    }

    /**
     * Ограничивает доступ к закрытому снимку владельцем текущего сеанса.
     *
     * @param int $importid Идентификатор задания.
     * @return stdClass Локатор другого черновика этого задания, занятого ZIP.
     */
    private static function require_owner(int $importid): stdClass {
        global $DB, $USER;

        if ($importid <= 0 || !isloggedin() || isguestuser()) {
            throw new invalid_parameter_exception();
        }
        $DB->mark_tables_for_primary('smoothlingua_import', 'files', 'files_reference');
        $job = $DB->get_record('smoothlingua_import', ['id' => $importid, 'userid' => $USER->id], 'draftitemid');
        if ($job === false) {
            throw new invalid_parameter_exception();
        }
        return $job;
    }

    /**
     * Проверяет вход редактора, принадлежность файла и ожидаемый результат File API.
     *
     * @param array $editor Отправленные значения редактора.
     * @param int $userid Инициатор.
     * @return array{Editor,string,array<string,string>} Безопасный редактор, текст снимка, хеши файлов.
     */
    private static function checked_draft(array $editor, int $userid): array {
        global $DB, $USER;

        $editor = self::normalise($editor);
        if (!isloggedin() || isguestuser() || (int) $USER->id !== $userid) {
            throw new invalid_parameter_exception();
        }
        $DB->mark_tables_for_primary('smoothlingua_import', 'files', 'files_reference');
        $draftid = $editor['itemid'];
        if ($DB->record_exists('smoothlingua_import', ['userid' => $userid, 'draftitemid' => $draftid])) {
            throw new moodle_exception('importsummaryfilesinvalid', self::COMPONENT);
        }
        if (stripos(self::decode_url($editor['text']), '@@PLUGINFILE@@') !== false) {
            throw new moodle_exception('importsummaryfilesinvalid', self::COMPONENT);
        }

        $files = self::files(user::instance($userid)->id, 'user', 'draft', $draftid);
        $text = file_rewrite_urls_to_pluginfile($editor['text'], $draftid);
        self::require_links($text, $editor['format'], $files);

        $editor['text'] = self::clean($editor['text'], $editor['format']);
        $cleantext = file_rewrite_urls_to_pluginfile($editor['text'], $draftid);
        if ($cleantext !== $text) {
            self::require_links($cleantext, $editor['format'], $files);
        }
        return [$editor, $cleantext, $files];
    }

    /**
     * Принимает только точные значения текстового поля, формата и ID черновика.
     *
     * @param array $editor Вход формы или службы.
     * @return Editor Нормализованное значение редактора.
     */
    private static function normalise(array $editor): array {
        $text = $editor['text'] ?? null;
        $format = $editor['format'] ?? null;
        $itemid = $editor['itemid'] ?? null;
        if (
            count($editor) !== 3 || !self::valid_text($text)
            || (!is_int($format) && !is_string($format)) || !in_array((string) $format, self::FORMATS, true)
            || (!is_int($itemid) && !is_string($itemid)) || (string) (int) $itemid !== (string) $itemid
            || (int) $itemid <= 0
        ) {
            throw new invalid_parameter_exception();
        }
        return ['text' => $text, 'format' => (int) $format, 'itemid' => (int) $itemid];
    }

    /**
     * Проверяет кодировку и допустимость записи строки в Moodle DML.
     *
     * @param mixed $text Входное значение.
     * @return bool Корректная строка UTF-8 без NUL.
     */
    private static function valid_text(mixed $text): bool {
        return is_string($text) && !str_contains($text, "\0") && mb_check_encoding($text, 'UTF-8');
    }

    /**
     * Очищает HTML и проверяет безопасность Markdown с сохранением исходного формата.
     *
     * @param string $text Исходник описания.
     * @param int $format Проверенный формат Moodle.
     * @return string Сохраняемый текст.
     */
    private static function clean(string $text, int $format): string {
        if ($format === (int) FORMAT_MARKDOWN) {
            $html = markdown_to_html($text);
            if (trim(clean_text($html, FORMAT_HTML)) !== trim($html)) {
                throw new moodle_exception('importsummaryunsafe', self::COMPONENT);
            }
        }
        if ($format === (int) FORMAT_HTML || $format === (int) FORMAT_MOODLE) {
            return clean_text($text, FORMAT_HTML);
        }
        return $text;
    }

    /**
     * Проверяет, что Core распознал все черновые ссылки и что каждому маркеру соответствует файл.
     *
     * @param string $text Текст после преобразования ссылок ядром.
     * @param int $format Проверенный формат Moodle.
     * @param array<string,string> $files Хеши локальных файлов области по имени.
     */
    private static function require_links(string $text, int $format, array $files): void {
        // Markdown может скрывать неиспользованные определения ссылок, доступные объединению черновиков в File API.
        if (preg_match('~\bdraftfile\.php[/?#]~i', self::decode_url($text))) {
            throw new moodle_exception('importsummaryfilesinvalid', self::COMPONENT);
        }

        $rendered = $format === (int) FORMAT_MARKDOWN ? markdown_to_html($text) : $text;
        $pattern = "~(?<![^\\s<>'\"=(])@@PLUGINFILE@@/([^\\s<>'\",]+)~";
        preg_match_all($pattern, $rendered, $matches);
        foreach ($matches[1] as $link) {
            $path = substr($link, 0, strcspn($link, '?#'));
            $query = parse_url(html_entity_decode($link, ENT_QUOTES | ENT_HTML5, 'UTF-8'), PHP_URL_QUERY);
            parse_str(is_string($query) ? $query : '', $params);
            if (!isset($files[self::decode_url($path)]) || array_key_exists('file', $params)) {
                throw new moodle_exception('importsummaryfilesinvalid', self::COMPONENT);
            }
        }

        $remainder = self::decode_url(preg_replace($pattern, '', $rendered));
        if (stripos($remainder, '@@PLUGINFILE@@') !== false || preg_match('~\bdraftfile\.php[/?#]~i', $remainder)) {
            throw new moodle_exception('importsummaryfilesinvalid', self::COMPONENT);
        }
    }

    /**
     * Декодирует ссылки для проверки имён и выявления скрытых файловых маркеров.
     *
     * @param string $value Текст ссылки или описания.
     * @return string Декодированное значение для проверки.
     */
    private static function decode_url(string $value): string {
        return rawurldecode(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Получает контрольные хеши файлов и запрещает перенос неподдерживаемых вложений.
     *
     * @param int $contextid Контекст File API.
     * @param string $component Компонент файловой области.
     * @param string $filearea Файловая область.
     * @param int $itemid ID черновика или задания.
     * @return array<string,string> Хеши по именам файлов.
     */
    private static function files(int $contextid, string $component, string $filearea, int $itemid): array {
        global $CFG;

        $hashes = [];
        $maxbytes = (int) $CFG->maxbytes;
        foreach (get_file_storage()->get_area_files($contextid, $component, $filearea, $itemid, 'filename', false) as $file) {
            if ($file->get_filepath() !== '/' || $file->is_external_file() || ($maxbytes > 0 && $file->get_filesize() > $maxbytes)) {
                throw new moodle_exception('importsummaryfilesinvalid', self::COMPONENT);
            }
            $hashes[$file->get_filename()] = $file->get_contenthash();
        }
        return $hashes;
    }
}
