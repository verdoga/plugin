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

use mod_smoothlingua\local\backup\speaking_history;
use mod_smoothlingua\local\backup\voice_record;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\revision_format;
use mod_smoothlingua\local\content\staging;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\import\placement;
use mod_smoothlingua\local\player\work;
use mod_smoothlingua\local\player\written_response;
use mod_smoothlingua\local\player\review_snapshot;
use mod_smoothlingua\local\review\archive_parts;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\identity as review_identity;
use mod_smoothlingua\local\review\intake;
use mod_smoothlingua\local\review\review_archive;
use mod_smoothlingua\task\reconcile_reviews;
use mod_smoothlingua\local\speaking\roles;
use mod_smoothlingua\local\speaking\voice;

/**
 * Проверяет заголовок и голосовые поля до передачи XML штатным шагам Restore.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class restore_smoothlingua_archive_guard extends progressive_parser {
    /** @var string Корень формата модуля. */
    private const string ROOT = '/activity/smoothlingua';
    /** @var string Корень графа урока. */
    private const string LESSON = self::ROOT . '/lesson';
    /** @var string Единственный путь строки с BLOB. */
    private const string VOICE = self::LESSON . '/spvoices/spvoice';
    private const string ATTEMPT = self::LESSON . '/attempts/attempt';
    private const string PART = self::ATTEMPT . '/attemptparts/part';
    /** @var array<string,list<string>> Допустимые поля строк истории в штатном XML. */
    private const array ROWS = [
        'spchats/spchat' => ['nodeid', 'ownertype', 'ownerid', 'individualuser', 'timecreated', 'publishedthroughid'],
        'spmessages/spmessage' => ['chatid', 'userid', 'authornick', 'kind', 'body', 'passno', 'systemkind', 'operationkey', 'timecreated'],
        'spvoices/spvoice' => ['payload', ...voice_record::METADATA],
        'spworks/spwork' => ['attemptid', 'chatid', 'aftermessageid', 'proofmessageid', 'throughmessageid'],
        'reviewworks/reviewwork' => review_archive::FIELDS['reviewwork'],
        'reviewattempts/reviewattempt' => review_archive::FIELDS['reviewattempt'],
        'reviewdecisions/reviewdecision' => review_archive::FIELDS['reviewdecision'],
        'responses/response' => review_archive::FIELDS['response'],
        'responsevalues/responsevalue' => review_archive::FIELDS['responsevalue'],
        'groupassignments/groupassignment' => [
            'cfgid', 'groupid', 'groupname', 'mode', 'swaproles', 'passcount', 'currentpass', 'confirmversion',
            'timecreated', 'timeclosed', 'reviewepoch',
        ],
    ];
    /** @var list<string> Штатные поля заголовка экземпляра. */
    private const array HEADER = [
        'archiveversion', 'state', 'historyincluded', 'name', 'intro', 'introformat', 'completionalltasks',
        'timecreated', 'timemodified', 'reviewepoch',
    ];

    /** @var array<string,string> Поля формата и признака истории. */
    private array $header = [];
    /** @var bool Корень экземпляра встречен один раз. */
    private bool $instance = false;
    /** @var array<string,true> Встреченные контейнеры строк. */
    private array $collections = [];
    /** @var array<string,int> Последний исходный ID каждого семейства строк. */
    private array $lastids = [];
    /** @var array<int,true> ID значений, отсортированных по владельцу и позиции. */
    private array $responsevalueids = [];
    /** @var array<string,true> Встреченные поля текущей строки. */
    private array $fields = [];
    /** @var array<string,true> Поля и контейнер текущей попытки. */
    private array $attemptfields = [];
    /** @var array<int,true> Исходные идентификаторы частей. */
    private array $partids = [];
    /** @var string|null Исходный ID владельца проверяемых частей. */
    private ?string $attemptowner = null;
    /** @var int Последняя часть текущего владельца. */
    private int $partno = 0;
    /** @var array<string,string|null> Поля текущей голосовой строки. */
    private array $voicerow = [];
    /** @var array<int,array> Опись проверенных BLOB без байтов. */
    private array $voices = [];
    /** @var string|null Путь поля, которое накапливается в памяти. */
    private ?string $capture = null;
    /** @var int Предельное значение поля перед дописыванием фрагмента. */
    private int $limit;
    /** @var bool Проверяется ли медиа для целевой истории. */
    private readonly bool $userinfo;

    /**
     * Настраивает предварительный проход без записей и блокировок.
     *
     * @param bool $userinfo Действующие параметры восстановления пользователей и истории.
     */
    public function __construct(bool $userinfo) {
        parent::__construct();
        $this->userinfo = $userinfo;
        xml_set_external_entity_ref_handler($this->xml_parser, static function (): never {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        });
    }

    /**
     * Читает одну проверяемую приватную копию XML и закрывает её при любой ошибке.
     *
     * @param string $path Путь приватной копии.
     * @return array<int,array> Опись голосовых строк.
     */
    public function inspect(string $path): array {
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        try {
            $tail = '';
            while (!feof($stream)) {
                $chunk = fread($stream, 8192);
                if ($chunk === false || str_contains($chunk, "\0") || str_contains($tail . $chunk, '<!DOCTYPE')) {
                    throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
                }
                $tail = substr($tail . $chunk, -8);
                $this->parse($chunk, false);
            }
            $this->parse('', true);
            $this->check_header();
        } catch (progressive_parser_exception) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        } finally {
            fclose($stream);
        }
        return $this->voices;
    }

    /** Проверяет точный путь, атрибуты и единственность полей перед получением текста. */
    protected function start_tag($parser, $tag, $attributes): void {
        $parent = $this->path;
        $this->path .= '/' . $tag;
        $path = $this->path;
        if ($this->capture !== null || substr_count($path, '/') > 16
                || ($tag === 'spvoice' && $path !== self::VOICE)
                || ($tag === 'part' && $path !== self::PART)
                || ($tag === 'payload' && !in_array($path, [self::VOICE . '/payload', self::PART . '/payload'], true))) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        if ($path === self::ROOT) {
            if ($this->instance || array_keys($attributes) !== ['id']) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $this->instance = true;
            return;
        }
        if ($parent === self::ROOT && in_array($tag, self::HEADER, true)) {
            $this->require_unique($this->header, $tag, $attributes);
            if (in_array($tag, ['archiveversion', 'state', 'historyincluded', 'reviewepoch'], true)) {
                $this->start_capture(32);
            }
            return;
        }
        if ($path === self::LESSON . '/attempts' || str_starts_with($path, self::LESSON . '/attempts/')) {
            $this->start_attempt_tag($path, $tag, $attributes);
            return;
        }
        $this->start_history_tag($path, $tag, $attributes);
    }

    /** Проверяет вложенность и размеры точных частей обычной попытки. */
    private function start_attempt_tag(string $path, string $tag, array $attributes): void {
        if ($path === self::LESSON . '/attempts') {
            $this->require_history();
            $this->require_unique($this->collections, 'attempts', $attributes);
            return;
        }
        if ($path === self::ATTEMPT) {
            $this->start_history_row('attempt', $attributes);
            $this->attemptowner = $attributes['id'];
            $this->attemptfields = [];
            $this->partno = 0;
            return;
        }
        if ($path === self::ATTEMPT . '/attemptparts') {
            $this->require_unique($this->attemptfields, $tag, $attributes);
            return;
        }
        if ($path === self::PART) {
            $id = review_archive::number($attributes['id'] ?? null, 1);
            if (array_keys($attributes) !== ['id'] || isset($this->partids[$id])) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $this->partids[$id] = true;
            $this->fields = [];
            $this->partno++;
            return;
        }
        if ($path === self::PART . '/' . $tag && in_array($tag, review_archive::FIELDS['part'], true)) {
            $this->require_unique($this->fields, $tag, $attributes);
            $this->start_capture($tag === 'payload' ? 4 + 4 * intdiv(1_048_576 + 2, 3) : 32);
            return;
        }
        if ($path !== self::ATTEMPT . '/' . $tag || !in_array($tag, review_archive::FIELDS['attempt'], true)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->require_unique($this->attemptfields, $tag, $attributes);
        if ($tag === 'reviewsnapshot') {
            $this->start_capture(4 + 4 * intdiv(160 + 2, 3));
        }
    }

    /** Требует опубликованный архив с пользовательскими данными для личных строк. */
    private function require_history(): void {
        $this->check_header();
        if ($this->header['historyincluded'] !== '1' || $this->header['state'] !== 'published') {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
    }

    /** Проверяет канонические пути контейнеров, записей и полей истории. */
    private function start_history_tag(string $path, string $tag, array $attributes): void {
        foreach (self::ROWS as $relative => $fields) {
            [$collection] = explode('/', $relative);
            $container = self::LESSON . '/' . $collection;
            $row = self::LESSON . '/' . $relative;
            if ($path === $container) {
                $this->require_history();
                $this->require_unique($this->collections, $collection, $attributes);
                return;
            }
            if ($path === $row) {
                $this->start_history_row($relative, $attributes);
                return;
            }
            if (str_starts_with($path, $container . '/')) {
                if ($path !== $row . '/' . $tag || !in_array($tag, $fields, true)) {
                    throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
                }
                $this->require_unique($this->fields, $tag, $attributes);
                if ($relative === 'spvoices/spvoice') {
                    $this->start_capture($tag === 'payload' ? voice_record::encoded_limit() : 64);
                } else if ($relative === 'reviewdecisions/reviewdecision' && $tag === 'comment') {
                    $this->start_capture(4 + 4 * intdiv(40_000 + 2, 3));
                }
                return;
            }
        }
    }

    /** Подтверждает исходный ID и порядок, на который опираются границы сообщений. */
    private function start_history_row(string $kind, array $attributes): void {
        $raw = $attributes['id'] ?? '';
        $id = preg_match('/\A[1-9][0-9]*\z/', $raw) === 1 ? filter_var($raw, FILTER_VALIDATE_INT) : false;
        $unordered = $kind === 'responsevalues/responsevalue';
        if (array_keys($attributes) !== ['id'] || $id === false
                || ($unordered ? isset($this->responsevalueids[$id]) : $id <= ($this->lastids[$kind] ?? 0))) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        if ($unordered) {
            $this->responsevalueids[$id] = true;
        } else {
            $this->lastids[$kind] = $id;
        }
        $this->fields = [];
    }

    /** Отмечает поле до входа, поскольку Moodle объединяет одинаковые имена. */
    private function require_unique(array &$seen, string $tag, array $attributes): void {
        if (array_key_exists($tag, $seen) || $attributes !== []) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $seen[$tag] = true;
    }

    /** Начинает накопление только значения, необходимого для предварительной проверки. */
    private function start_capture(int $limit): void {
        $this->capture = $this->path;
        $this->limit = $limit;
        $this->accum = '';
    }

    /** Проверяет предел перед копированием фрагмента в буфер поля. */
    protected function char_data($parser, $data): void {
        if ($this->capture === null) {
            return;
        }
        if (strlen($data) > $this->limit - strlen($this->accum)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        parent::char_data($parser, $data);
    }

    /** Применяет проверку к одной завершённой строке, не сохраняя её байты. */
    protected function end_tag($parser, $tag): void {
        $parent = self::dirname($this->path);
        if ($this->capture === $this->path) {
            if ($parent === self::ROOT) {
                $this->header[$tag] = $this->accum;
            } else if ($parent === self::VOICE) {
                $this->voicerow[$tag] = $this->accum === '$@NULL@$' ? null : $this->accum;
            } else if ($parent === self::PART
                    && (($tag === 'attemptid' && $this->accum !== $this->attemptowner)
                        || ($tag === 'partno' && $this->accum !== (string) $this->partno))) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $this->capture = null;
            $this->accum = '';
        }
        if ($this->path === self::PART && count($this->fields) !== count(review_archive::FIELDS['part'])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        if ($this->path === self::ATTEMPT && array_diff_key(array_fill_keys(review_archive::FIELDS['attempt'], true),
                $this->attemptfields) !== []) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $relative = substr($this->path, strlen(self::LESSON) + 1);
        if (isset(self::ROWS[$relative]) && $this->path === self::LESSON . '/' . $relative) {
            if (array_diff_key(array_fill_keys(self::ROWS[$relative], true), $this->fields) !== []) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            if ($relative === 'spvoices/spvoice') {
                $this->check_voice();
                $this->voicerow = [];
            }
        }
        $this->path = $parent;
    }

    /** Проверяет v4 до любых связанных записей. */
    private function check_header(): void {
        if (!$this->instance || ($this->header['archiveversion'] ?? null) !== '5'
                || !in_array($this->header['state'] ?? null, ['published', 'pending_add', 'delete_retry'], true)
                || !in_array($this->header['historyincluded'] ?? null, ['0', '1'], true)
                || ($this->header['state'] === 'published'
                    ? !preg_match('/\A[1-9][0-9]*\z/', (string) ($this->header['reviewepoch'] ?? ''))
                    : array_diff_key($this->header, array_flip(['archiveversion', 'state', 'historyincluded'])) !== [])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
    }

    /** Проверяет целостность и при необходимости профиль одной записи. */
    private function check_voice(): void {
        $metadata = voice_record::metadata($this->voicerow, 'restoreinvalidarchive');
        $bytes = voice_record::decode($this->voicerow['payload'], $metadata);
        if ($this->userinfo) {
            try {
                $recording = voice::validate_bytes($bytes);
            } catch (moodle_exception $exception) {
                if ($exception->errorcode === 'speakingvoiceunavailable') {
                    throw $exception;
                }
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            if ($recording['mimetype'] !== $metadata['mimetype'] || $recording['codec'] !== $metadata['codec']) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
        }
        $this->voices[$this->lastids['spvoices/spvoice']] = $metadata;
    }
}

/**
 * Подтверждает принадлежность XML и описи до создания нативного элемента курса.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class restore_smoothlingua_prepare_structure_step extends restore_structure_step {
    /** @var string Корень собственной структуры. */
    private const string INSTANCE = '/activity/smoothlingua';
    /** @var string Корень структуры урока. */
    private const string LESSON = self::INSTANCE . '/lesson';
    /** @var string Корень текущей ревизии. */
    private const string CONTENT = self::LESSON . '/content';
    /** @var array Поля описи, совпадающие с нативной строкой файла. */
    private const array FILE_FIELDS = [
        'contextid', 'component', 'filearea', 'itemid', 'filepath', 'filename', 'userid', 'contenthash',
        'filesize', 'mimetype', 'source', 'author', 'license', 'sortorder', 'status', 'timecreated',
        'timemodified', 'repositorytype', 'repositoryid',
    ];

    /** @var WeakMap|null Описи по объекту декодера, принадлежащему одному плану Moodle. */
    private static ?WeakMap $catalogues = null;
    /** @var string Подтверждённый каталог плана. */
    private string $root;
    /** @var string Подтверждённый каталог активности. */
    private string $directory;
    /** @var array|null Нативная обёртка собственного XML. */
    private ?array $activity = null;
    /** @var array|null Данные экземпляра. */
    private ?array $instance = null;
    /** @var array|null Идентичность урока. */
    private ?array $lesson = null;
    /** @var array|null Данные текущей ревизии. */
    private ?array $content = null;
    /** @var array|null Нативная строка module.xml. */
    private ?array $module = null;
    /** @var array<int, array> Размещения текущей ревизии. */
    private array $placements = [];
    /** @var array<int, array> Данные текущей ревизии. */
    private array $dataitems = [];
    /** @var array<int, array> Медиа метаданные текущей ревизии. */
    private array $assets = [];
    /** @var array<int, array> Собственные файловые ссылки. */
    private array $files = [];
    /** @var array<int, true> Файловые ссылки из inforef.xml активности. */
    private array $filerefs = [];
    /** @var array<int, array> Нативные строки файлов при первом проходе общего каталога. */
    private array $nativefiles = [];
    /** @var bool Были ли обнаружены прочие собственные потомки. */
    private bool $haschildren = false;
    /** @var array<int,array> Постоянные ноды, объявленные архивом. */
    private array $nodes = [];
    /** @var array<string,array<int,array>> Настройки и история состава по исходным ID. */
    private array $assignments = [];
    /** @var array<int,array> Подтверждаемые ссылки совместных попыток. */
    private array $jointattempts = [];

    /** @var array<int,array> Исходные поля попыток, значимые для проверки речевой работы. */
    private array $attempts = [];
    /** @var array Исходная топология ручной проверки. */
    private array $reviews = ['reviewwork' => [], 'reviewattempt' => [], 'reviewdecision' => []];
    /** @var array<int,array> Проверенные снимки без байтов частей. */
    private array $snapshots = [];
    /** @var array<int,string> Отпечатки строк частей для повторного прохода. */
    private array $partrows = [];
    /** @var int|null Текущий исходный владелец потока частей. */
    private ?int $attemptid = null;
    /** @var archive_parts|null Поток текущей попытки. */
    private ?archive_parts $attemptparts = null;
    /** @var array<string,array<int,array>> Исходные речевые связи без записей BLOB. */
    private array $speaking = ['chats' => [], 'messages' => [], 'works' => []];
    /** @var array<int,array> Опись медиа, проверенная до ограждения курса. */
    private array $voices = [];
    /** @var array<int,array{offset:int,digest:string}> Адреса и отпечатки архивных ответов. */
    private array $responses = [];
    /** @var array<int,array{offset:int,digest:string}> Адреса и отпечатки архивных значений. */
    private array $responsevalues = [];
    /** @var array<int,array<int,int>> ID ответов по исходному владельцу и ноде. */
    private array $responsesbyattempt = [];
    /** @var array<int,array<int,int>> ID значений по исходному ответу и позиции. */
    private array $valuesbyresponse = [];
    /** @var array<int,array{int,int}> Границы геометрии обычных попыток во временном потоке. */
    private array $reviewgeometry = [];
    /** @var resource|null Временный поток геометрии и ответов без материалов. */
    private $reviewstream = null;

    /**
     * Передаёт опись от проверки байтов той же приватной копии XML.
     *
     * @param array<int,array> $voices Опись без payload.
     */
    public function set_voices(array $voices): void {
        $this->voices = $voices;
    }

    /** @var array Проверенный результат прохода. */
    private array $manifest = [];

    /** @return array Штатные пути собственной структуры и фиксированных нативных документов. */
    protected function define_structure() {
        $this->directory = self::archive_directory($this->task);
        $this->root = dirname($this->directory, 2);
        self::xml_file($this->directory, $this->filename);

        $paths = [
            'activity' => '/activity',
            'smoothlingua' => self::INSTANCE,
            'lesson' => self::LESSON,
            'content' => self::CONTENT,
            'placement' => self::CONTENT . '/placements/placement',
            'data' => self::CONTENT . '/dataitems/data',
            'asset' => self::CONTENT . '/assets/asset',
            'file' => self::INSTANCE . '/files/file',
            'module' => '/module',
            'fileref' => '/inforef/fileref/file',
            'native_file' => '/files/file',
            'attempt' => self::LESSON . '/attempts/attempt',
            'attemptpart' => self::LESSON . '/attempts/attempt/attemptparts/part',
            'reviewwork' => self::LESSON . '/reviewworks/reviewwork',
            'reviewattempt' => self::LESSON . '/reviewattempts/reviewattempt',
            'reviewdecision' => self::LESSON . '/reviewdecisions/reviewdecision',
        ];
        $elements = [];
        foreach ($paths as $name => $path) {
            $elements[] = new restore_path_element($name, $path);
        }
        $descendants = [
            'courseconfig' => self::INSTANCE . '/courseconfig',
            'scope' => self::INSTANCE . '/scopes/scope',
            'node' => self::LESSON . '/nodes/node',
            'page' => self::CONTENT . '/pages/page',
            'answerkey' => self::CONTENT . '/answerkeys/answerkey',
            'speaking' => self::LESSON . '/speakings/speaking',
            'groupconfig' => self::LESSON . '/groupconfigs/groupconfig',
            'groupbinding' => self::LESSON . '/groupbindings/groupbinding',
            'groupassignment' => self::LESSON . '/groupassignments/groupassignment',
            'grouprole' => self::LESSON . '/grouproles/grouprole',
            'grouppass' => self::LESSON . '/grouppasses/grouppass',
            'response' => self::LESSON . '/responses/response',
            'responsevalue' => self::LESSON . '/responsevalues/responsevalue',
            'spchat' => self::LESSON . '/spchats/spchat',
            'spmessage' => self::LESSON . '/spmessages/spmessage',
            'spwork' => self::LESSON . '/spworks/spwork',
        ];
        foreach ($descendants as $name => $path) {
            $elements[] = new restore_path_element($name, $path, true);
        }
        return $elements;
    }

    /** @param array $data Нативная строка module.xml. */
    protected function process_module(array $data): void {
        $this->module = $this->single($this->module, $data);
    }

    /** @param array $data Нативная обёртка активности. */
    protected function process_activity(array $data): void {
        $this->activity = $this->single($this->activity, $data);
    }

    /** @param array $data Поля архивного экземпляра. */
    protected function process_smoothlingua(array $data): void {
        $this->instance = $this->single($this->instance, $data);
        if ($this->number($this->instance['archiveversion'] ?? null, 1) !== 5) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
    }

    /** @param array $data Поля исходного урока. */
    protected function process_lesson(array $data): void {
        $this->lesson = $this->single($this->lesson, $data);
    }

    /** @param array $data Поля текущей ревизии. */
    protected function process_content(array $data): void {
        $this->content = $this->single($this->content, $data);
    }

    /** @param array $data Поля размещения. */
    protected function process_placement(array $data): void {
        $this->add_row($this->placements, $data);
    }

    /** @param array $data Поля строки данных. */
    protected function process_data(array $data): void {
        $this->add_row($this->dataitems, $data);
    }

    /** @param array $data Поля вложения. */
    protected function process_asset(array $data): void {
        $this->add_row($this->assets, $data);
    }

    /** @param array $data Поля собственной файловой описи. */
    protected function process_file(array $data): void {
        $this->add_row($this->files, $data, 'restorefilemismatch');
    }

    /** @param array $data Поля нативной ссылки на файл. */
    protected function process_fileref(array $data): void {
        $id = $this->number($data['id'] ?? null, 1, 'restorefilemismatch');
        if (isset($this->filerefs[$id])) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
        $this->filerefs[$id] = true;
    }

    /** @param array $data Поля файла из общего files.xml. */
    protected function process_native_file(array $data): void {
        if (($data['component'] ?? null) !== 'mod_smoothlingua') {
            // Чужие строки нужны только для доказательства уникальности ID и наличия ссылки.
            $data = ['id' => $data['id'] ?? null];
        }
        $this->add_row($this->nativefiles, $data, 'restorefilemismatch');
    }

    /** @param array $data Наличие потомка в собственной структуре. */
    protected function process_courseconfig(array $data): void {
        $this->haschildren = true;
    }

    /** @param array $data Наличие потомка в собственной структуре. */
    protected function process_scope(array $data): void {
        $this->haschildren = true;
    }

    /** @param array $data Наличие потомка в собственной структуре. */
    protected function process_node(array $data): void {
        $this->haschildren = true;
        $this->add_row($this->nodes, $data);
    }

    /** @param array $data Наличие потомка в собственной структуре. */
    protected function process_page(array $data): void {
        $this->haschildren = true;
    }

    /** @param array $data Наличие потомка в собственной структуре. */
    protected function process_answerkey(array $data): void {
        $this->haschildren = true;
    }

    /** @param array $data Наличие потомка в собственной структуре. */
    protected function process_speaking(array $data): void {
        $this->haschildren = true;
    }

    /** @param array $data Архивная запись состава. */
    protected function process_groupconfig(array $data): void {
        $this->read_assignment_row('groupconfig', $data);
    }

    /** @param array $data Архивная запись состава. */
    protected function process_groupbinding(array $data): void {
        $this->read_assignment_row('groupbinding', $data);
    }

    /** @param array $data Архивная запись состава. */
    protected function process_groupassignment(array $data): void {
        $this->read_assignment_row('groupassignment', $data);
    }

    /** @param array $data Архивная запись состава. */
    protected function process_grouprole(array $data): void {
        $this->read_assignment_row('grouprole', $data);
    }

    /** @param array $data Архивная запись состава. */
    protected function process_grouppass(array $data): void {
        $this->read_assignment_row('grouppass', $data);
    }

    /**
     * Запоминает исходную строку для проверки графа и повторного чтения.
     *
     * @param string $kind Семейство записи состава.
     * @param array $data Строка XML.
     */
    private function read_assignment_row(string $kind, array $data): void {
        $this->haschildren = true;
        $this->assignments[$kind] ??= [];
        $this->add_row($this->assignments[$kind], $data);
    }

    /** @param array $data Наличие потомка в собственной структуре. */
    protected function process_attempt(array $data): void {
        $this->finish_snapshot();
        $this->haschildren = true;
        $kind = $data['workkind'] ?? null;
        $assignmentid = $data['assignmentid'] ?? null;
        $passno = $data['passno'] ?? null;
        if (!in_array($kind, ['personal', 'joint'], true) || ($kind === 'personal' && ($assignmentid !== null || $passno !== null))) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->attemptid = $this->number($data['id'] ?? null, 1);
        $this->add_row($this->attempts, $data);
        if ($kind === 'joint') {
            $this->add_row($this->jointattempts, $data);
        }
    }

    /** @param array $data Отдельная точная часть текущего снимка. */
    protected function process_attemptpart(array $data): void {
        $id = $this->number($data['id'] ?? null, 1);
        if ($this->attemptid === null || isset($this->partrows[$id])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->attemptparts ??= new archive_parts();
        $part = $this->attemptparts->append($this->attemptid, $data);
        $this->partrows[$id] = hash('sha256', serialize([$this->attemptid, $part]));
    }

    /** Закрывает поток предыдущей попытки до перехода к следующему владельцу. */
    private function finish_snapshot(): void {
        if ($this->attemptid === null) {
            return;
        }
        $attempt = $this->attempts[$this->attemptid];
        $descriptor = archive_parts::decode($attempt['reviewsnapshot'] ?? null);
        if ($descriptor !== null && $attempt['timesubmitted'] === null) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->attemptparts ??= new archive_parts();
        $position = null;
        if ($descriptor !== null) {
            $this->open_review_stream();
            $position = $this->review_stream_position();
        }
        $snapshot = $this->attemptparts->finish($descriptor, $position === null ? null : $this->spool_review_geometry(...));
        if ($snapshot !== null) {
            $this->reviewgeometry[$this->attemptid] = [$position, $this->review_stream_position()];
            $nodeid = $this->number($attempt['nodeid'], 1);
            $sourceid = self::decode_text($this->nodes[$nodeid]['sourceid'] ?? null);
            if ($sourceid === null || $snapshot['owner']['sourceid'] !== text_storage::decode($sourceid)) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $this->snapshots[$this->attemptid] = $snapshot + [
                'userid' => $this->number($attempt['userid'], 1), 'descriptor' => $descriptor,
            ];
        }
        $this->attemptid = null;
    }

    /**
     * Сохраняет только записи, влияющие на проверку геометрии ответа.
     *
     * @param array $record Запись, уже разобранная каноническим валидатором.
     */
    private function spool_review_geometry(array $record): void {
        if (in_array($record['record'], ['owner', 'section', 'item', 'input', 'choice'], true)) {
            $this->spool_review_record($record);
        }
    }

    /**
     * Читает проверенную геометрию связанной попытки, не включая текст и медиа урока.
     *
     * @param int $attemptid Исходная попытка.
     * @return Generator<array> Записи геометрии в порядке снимка.
     */
    private function review_geometry(int $attemptid): Generator {
        [$start, $end] = $this->reviewgeometry[$attemptid];
        if (fseek($this->reviewstream, $start) !== 0) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $offset = $start;
        while ($offset < $end) {
            $line = fgets($this->reviewstream);
            if ($line === false || $offset + strlen($line) > $end) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $offset += strlen($line);
            yield json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        }
    }

    /**
     * Открывает единственный временный ресурс для личного графа этого XML.
     */
    private function open_review_stream(): void {
        if ($this->reviewstream === null) {
            $stream = tmpfile();
            if ($stream === false) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $this->reviewstream = $stream;
        }
    }

    /** @return int Строгое смещение следующей строки во временном файле. */
    private function review_stream_position(): int {
        $offset = ftell($this->reviewstream);
        if ($offset === false) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $offset;
    }

    /**
     * Записывает один ограниченный объект без хранения всего ответа в памяти.
     *
     * @param array $data Точная строка XML или геометрии.
     * @return int Смещение первого байта.
     */
    private function spool_review_record(array $data): int {
        $this->open_review_stream();
        $offset = $this->review_stream_position();
        $line = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        if (fwrite($this->reviewstream, $line) !== strlen($line)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $offset;
    }

    /**
     * Получает ровно одну ранее сохранённую строку.
     *
     * @param int $offset Смещение в собственной временной описи.
     * @return array Точные поля строки.
     */
    private function read_review_record(int $offset): array {
        if (fseek($this->reviewstream, $offset) !== 0 || ($line = fgets($this->reviewstream)) === false) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Подготавливает для общего валидатора ответы единственной принятой попытки.
     *
     * @param int $attemptid Исходный владелец.
     * @return array{list<stdClass>,array<int,list<array>>} Ответы и их нормализованные значения.
     */
    private function archived_responses(int $attemptid): array {
        $responses = $values = [];
        foreach ($this->responsesbyattempt[$attemptid] ?? [] as $nodeid => $id) {
            $data = $this->read_review_record($this->responses[$id]['offset']);
            $source = self::decode_text($this->nodes[$nodeid]['sourceid']);
            if ($source === null) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $responses[] = (object) [
                'id' => $id, 'sourceid' => text_storage::decode($source), 'inputkind' => $data['inputkind'],
                'timechecked' => $data['timechecked'] === null ? null : $this->number($data['timechecked'], 0),
                'correctunits' => $data['correctunits'] === null ? null : $this->number($data['correctunits'], 0),
                'totalunits' => $data['totalunits'] === null ? null : $this->number($data['totalunits'], 0),
                'feedback' => self::decode_text($data['feedback']),
            ];
            $rows = $this->valuesbyresponse[$id] ?? [];
            ksort($rows, SORT_NUMERIC);
            foreach ($rows as $sort => $valueid) {
                $row = $this->read_review_record($this->responsevalues[$valueid]['offset']);
                $values[$id][] = $this->archived_value($sort, $row);
            }
        }
        return [$responses, $values];
    }

    /**
     * Нормализует сохранённое значение по форме владельца.
     *
     * @param int $sort Доказанная позиция.
     * @param array $row Поля архивной строки.
     * @return array Нормализованное значение.
     */
    private function archived_value(int $sort, array $row): array {
        if (!in_array($row['iscorrect'], [null, '0', '1'], true)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $text = text_storage::decode(self::decode_text($row['textvalue']));
        $format = $row['textformat'] === null ? null : $this->number($row['textformat'], 0);
        if ($format !== null) {
            if ($text === null || $row['choiceindex'] !== null || $row['placeindex'] !== null || $row['iscorrect'] !== null
                    || $this->number($row['inputindex'], 0) !== 1) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            written_response::validate($text, $format);
        }
        return [
            'sortindex' => $sort,
            'inputindex' => $this->number($row['inputindex'], 0),
            'choiceindex' => $row['choiceindex'] === null ? null : $this->number($row['choiceindex'], 0),
            'placeindex' => $row['placeindex'] === null ? null : $this->number($row['placeindex'], 0),
            'textvalue' => $text,
            'textformat' => $format,
            'itemlabel' => text_storage::decode(self::decode_text($row['itemlabel'])),
            'choicelabel' => text_storage::decode(self::decode_text($row['choicelabel'])),
            'iscorrect' => $row['iscorrect'] === null ? null : (bool) $row['iscorrect'],
        ];
    }

    /**
     * Сверяет исторические ответы и ссылки проверок с исходными формами и историей речи.
     *
     * @return array<int,bool> Применимость сохранённой попытки.
     */
    private function archived_applicability(): array {
        $spoken = array_column($this->speaking['works'], null, 'attemptid');
        $applicability = [];
        $attempts = array_fill_keys(array_keys($this->responsesbyattempt), true);
        foreach ($this->reviews['reviewattempt'] as $link) {
            $attempts[$this->number($link['attemptid'], 1)] = true;
        }
        foreach (array_keys($attempts) as $id) {
            if (isset($spoken[$id])) {
                // Границы, принадлежность автора и живая запись голосового доказательства уже проверены выше.
                if (isset($this->snapshots[$id]) || isset($this->responsesbyattempt[$id])) {
                    throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
                }
                $applicability[$id] = true;
                continue;
            }
            if (!isset($this->snapshots[$id], $this->reviewgeometry[$id])) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            try {
                [$responses, $values] = $this->archived_responses($id);
                $sourceid = $this->snapshots[$id]['owner']['sourceid'];
                $applicability[$id] = work::accepted_ordinary_records(
                    $sourceid, $this->review_geometry($id), $responses, $values,
                )['requiresreview'];
            } catch (UnexpectedValueException $exception) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
        }
        return $applicability;
    }

    /** @param array $data Исходная версия ручной проверки. */
    protected function process_reviewwork(array $data): void {
        $this->add_row($this->reviews['reviewwork'], $data);
    }

    /** @param array $data Исходная связь с принятым входом. */
    protected function process_reviewattempt(array $data): void {
        $this->add_row($this->reviews['reviewattempt'], $data);
    }

    /** @param array $data Исходная позиция или принятое решение. */
    protected function process_reviewdecision(array $data): void {
        $this->add_row($this->reviews['reviewdecision'], $data);
    }

    /** @param array $data Точная строка ответа исходной попытки. */
    protected function process_response(array $data): void {
        $this->haschildren = true;
        $id = $this->number($data['id'], 1);
        $attemptid = $this->number($data['attemptid'], 1);
        $nodeid = $this->number($data['nodeid'], 1);
        if (isset($this->responses[$id]) || !isset($this->attempts[$attemptid], $this->nodes[$nodeid])
                || isset($this->responsesbyattempt[$attemptid][$nodeid])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->responsesbyattempt[$attemptid][$nodeid] = $id;
        $this->responses[$id] = ['offset' => $this->spool_review_record($data), 'digest' => review_archive::row_digest($data)];
    }

    /** @param array $data Точное исходное значение ответа. */
    protected function process_responsevalue(array $data): void {
        $this->haschildren = true;
        $id = $this->number($data['id'], 1);
        $responseid = $this->number($data['responseid'], 1);
        $sort = $this->number($data['sortindex'], 0);
        if (isset($this->responsevalues[$id]) || !isset($this->responses[$responseid])
                || isset($this->valuesbyresponse[$responseid][$sort])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->valuesbyresponse[$responseid][$sort] = $id;
        $this->responsevalues[$id] = ['offset' => $this->spool_review_record($data), 'digest' => review_archive::row_digest($data)];
    }

    /** @param array $data Исходная принадлежность чата и общего среза. */
    protected function process_spchat(array $data): void {
        $this->haschildren = true;
        $this->add_row($this->speaking['chats'], $data);
    }

    /** @param array $data Исходное сообщение в точном представлении v4. */
    protected function process_spmessage(array $data): void {
        $this->haschildren = true;
        $id = $this->number($data['id'] ?? null, 1);
        $data['body'] = self::decode_text($data['body'] ?? null);
        $data['authornick'] = self::decode_text($data['authornick'] ?? null);
        $fields = speaking_history::message($data, 'restoreinvalidarchive');
        $this->add_row($this->speaking['messages'], ['id' => $id] + $fields);
    }

    /** @param array $data Исходные границы попытки. */
    protected function process_spwork(array $data): void {
        $this->haschildren = true;
        $this->add_row($this->speaking['works'], $data);
    }

    /**
     * Декодирует точное XML-представление сообщения или сохранённого ника.
     *
     * @param mixed $field Поле XML.
     * @return string|null Начальные байты.
     */
    private static function decode_text(mixed $field): ?string {
        if ($field === null) {
            return null;
        }
        if (is_string($field) && str_starts_with($field, 'b64:')) {
            $bytes = base64_decode(substr($field, 4), true);
            if ($bytes !== false && 'b64:' . base64_encode($bytes) === $field) {
                return $bytes;
            }
        }
        throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
    }

    /** Завершает логическую проверку перед разрешением на доступ к байтам. */
    protected function after_execute() {
        $this->parse_native($this->directory, 'module.xml', '/module');
        $this->parse_native($this->directory, 'inforef.xml', '/inforef/fileref/file');
        $catalogues = $this->get_catalogues();
        $owner = $this->validate_owner($catalogues['activities']);
        $history = $this->marker_history();
        $this->finish_snapshot();
        $media = $this->validate_media();
        $files = $this->validate_files($owner, $media, $catalogues);
        $this->validate_published($files, $history);
        $epoch = $this->number($this->instance['reviewepoch'] ?? null, 1);
        $settingnodes = $this->validate_assignment_graph($history);
        $this->validate_speaking_history($history);
        $applicability = $this->archived_applicability();
        if ($this->reviewstream !== null) {
            fclose($this->reviewstream);
            $this->reviewstream = null;
        }
        $decisions = array_map(static function (array $row): array {
            $row['comment'] = archive_parts::decode($row['comment']);
            return $row;
        }, $this->reviews['reviewdecision']);
        review_archive::validate(
            $owner, $epoch, $this->reviews['reviewwork'], $this->reviews['reviewattempt'], $decisions,
            $this->attempts, $this->assignments, $this->nodes, $applicability,
        );
        [$sourceid, $sourcekey] = $this->lesson_identity();
        $this->manifest = $owner + [
            'sourceid' => $sourceid,
            'sourcekey' => $sourcekey,
            'historyincluded' => $history,
            'reviewepoch' => $epoch,
            'attempts' => $this->attempts,
            'reviews' => $this->reviews,
            'snapshots' => $this->snapshots,
            'attemptparts' => $this->partrows,
            'responses' => array_map(static fn(array $row): string => $row['digest'], $this->responses),
            'responsevalues' => array_map(static fn(array $row): string => $row['digest'], $this->responsevalues),
            'reviewapplicability' => $applicability,
            'settingnodes' => $settingnodes,
            'assignments' => $this->assignments,
            'jointattempts' => $this->jointattempts,
            'speaking' => $this->speaking + ['voices' => $this->voices],
            'lessonid' => $this->number($this->lesson['id'] ?? null, 1),
            'contentid' => $this->number($this->content['id'] ?? null, 1),
            'files' => $files,
            'nodes' => $this->current_nodes(),
            'media' => $media,
            'blobs' => $this->blob_paths($files),
            'instance' => $this->instance,
            'lesson' => $this->lesson,
            'content' => $this->content,
        ];
    }

    /**
     * Возвращает данные одной проверенной активности. Пути blob ещё не открывались.
     *
     * @return array{oldcmid:int,oldinstanceid:int,oldcontextid:int,oldcourseid:int,oldsectionid:int,oldsectionnumber:int,
     *     sourceid:string,sourcekey:string,historyincluded:bool,lessonid:int,contentid:int,files:array<int,stdClass>,
     *     nodes:array<int,true>,media:array<int,stdClass>,blobs:array<string,array{hash:string,size:int,path:string}>,
     *     instance:array,lesson:array,content:array} Проверенные владельцы, логические строки и кандидаты в payload.
     */
    public function get_manifest(): array {
        return $this->manifest;
    }

    /**
     * Разрешает только каталог модуля текущего плана Moodle.
     *
     * @param restore_smoothlingua_activity_task $task Текущая задача.
     * @return string Проверенный каталог модуля.
     */
    public static function archive_directory(restore_smoothlingua_activity_task $task): string {
        global $CFG;

        $temp = realpath($CFG->backuptempdir);
        $base = rtrim($task->get_basepath(), '/');
        $dirname = $task->get_tempdir();
        $oldcmid = (int) $task->get_old_moduleid();
        $relative = 'activities/smoothlingua_' . $oldcmid;
        $directory = $base . '/' . $relative;
        $canonical = realpath($directory);
        if ($temp === false || !is_string($dirname) || $dirname === '' || $dirname === '.' || $dirname === '..'
                || preg_match('/\A[a-zA-Z0-9._-]+\z/', $dirname) !== 1 || realpath($base) !== $temp . '/' . $dirname
                || $oldcmid < 1 || $task->get_taskbasepath() !== $directory
                || is_link($base) || is_link($base . '/activities') || is_link($directory)
                || $canonical !== $temp . '/' . $dirname . '/' . $relative) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $canonical;
    }

    /**
     * Подтверждает точный путь к читаемому обычному XML внутри проверенного каталога.
     *
     * @param string $directory Проверенный каталог.
     * @param string $name Фиксированное имя документа.
     * @return string Путь для нативного парсера.
     */
    public static function xml_file(string $directory, string $name): string {
        $path = $directory . '/' . $name;
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path) || realpath($path) !== $path || !is_readable($path)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $path;
    }

    /**
     * Читает один фиксированный документ тем же процессором, который применяет Core.
     *
     * @param string $directory Подтверждённый каталог.
     * @param string $file Фиксированное имя XML.
     * @param string $path Единственный интересующий путь XML.
     */
    private function parse_native(string $directory, string $file, string $path): void {
        $parser = new progressive_parser();
        $parser->set_file(self::xml_file($directory, $file));
        $processor = new restore_structure_parser_processor($this->get_courseid(), $this);
        $processor->add_path($path);
        $parser->set_processor($processor);
        $parser->process();
    }

    /** @return array Каталоги и индексы родного плана восстановления. */
    private function get_catalogues(): array {
        $decoder = $this->task->get_decoder();
        self::$catalogues ??= new WeakMap();
        $cached = self::$catalogues[$decoder] ?? null;
        if ($cached !== null && $cached['restoreid'] === $this->get_restoreid() && $cached['root'] === $this->root) {
            return $cached;
        }
        $parser = new progressive_parser();
        $parser->set_file(self::xml_file($this->root, 'moodle_backup.xml'));
        $processor = new restore_moodlexml_parser_processor();
        $parser->set_processor($processor);
        $parser->process();
        $chunks = $processor->get_all_chunks();
        $catalogue = $chunks[0]['tags']['contents']['activities']['activity'] ?? null;
        $oldcourseid = $chunks[0]['tags']['original_course_id'] ?? null;
        if (count($chunks) !== 1 || !is_array($catalogue)
                || $this->number($oldcourseid, 1) !== $this->number($this->task->get_info()->original_course_id ?? null, 1)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->parse_native($this->root, 'files.xml', '/files/file');
        $contexts = [];
        foreach ($this->nativefiles as $id => $file) {
            if (($file['component'] ?? null) === 'mod_smoothlingua') {
                $context = $this->number($file['contextid'] ?? null, 1, 'restorefilemismatch');
                $contexts[$context][$id] = true;
            }
        }
        self::$catalogues[$decoder] = [
            'restoreid' => $this->get_restoreid(),
            'root' => $this->root,
            'activities' => $catalogue,
            'files' => $this->nativefiles,
            'contexts' => $contexts,
        ];
        $this->nativefiles = [];
        return self::$catalogues[$decoder];
    }

    /**
     * Сверяет исходные связи задачи, каталога, XML модуля и обёртки.
     *
     * @param array $activities Нативный список до свёртки ключей каталога.
     * @return array Точные исходные идентификаторы.
     */
    private function validate_owner(array $activities): array {
        $info = $this->task->get_info();
        $cmid = $this->number($this->task->get_old_moduleid(), 1);
        $key = 'smoothlingua_' . $cmid;
        $directory = 'activities/' . $key;
        $entry = $info->activities[$key] ?? null;
        $count = 0;
        foreach ($activities as $activity) {
            if ((int) ($activity['moduleid'] ?? 0) === $cmid || basename($activity['directory'] ?? '') === $key) {
                $count++;
                $this->check_catalogue_entry((object) $activity, $cmid, $directory, $entry);
            }
        }
        if ($count !== 1 || $this->task->get_modulename() !== 'smoothlingua' || $this->get_mapping('course_module', $cmid)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $sectionid = $this->number($entry->sectionid ?? null, 1);
        $contextid = $this->number($this->activity['contextid'] ?? null, 1);
        $instanceid = $this->number($this->activity['id'] ?? null, 1);
        if ($this->number($this->module['id'] ?? null, 1) !== $cmid || ($this->module['modulename'] ?? null) !== 'smoothlingua'
                || $this->number($this->module['sectionid'] ?? null, 1) !== $sectionid
                || $this->number($this->activity['moduleid'] ?? null, 1) !== $cmid
                || ($this->activity['modulename'] ?? null) !== 'smoothlingua'
                || $this->number($this->instance['id'] ?? null, 1) !== $instanceid
                || $this->get_mapping('context', $contextid) || $this->get_mapping('smoothlingua', $instanceid)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return [
            'oldcmid' => $cmid,
            'oldinstanceid' => $instanceid,
            'oldcontextid' => $contextid,
            'oldcourseid' => $this->number($info->original_course_id ?? null, 1),
            'oldsectionid' => $sectionid,
            'oldsectionnumber' => $this->number($this->module['sectionnumber'] ?? null, 0),
        ];
    }

    /**
     * Проверяет равенство исходной записи и выбранного Core элемента индекса.
     *
     * @param stdClass $activity Строка из XML.
     * @param int $cmid Исходный ID элемента.
     * @param string $directory Канонический каталог.
     * @param stdClass|null $entry Запись индекса Core.
     */
    private function check_catalogue_entry(stdClass $activity, int $cmid, string $directory, ?stdClass $entry): void {
        if ($entry === null || $this->number($activity->moduleid ?? null, 1) !== $cmid
                || $this->number($entry->moduleid ?? null, 1) !== $cmid
                || ($activity->modulename ?? null) !== 'smoothlingua' || ($entry->modulename ?? null) !== 'smoothlingua'
                || ($activity->directory ?? null) !== $directory || ($entry->directory ?? null) !== $directory
                || $this->number($activity->sectionid ?? null, 1) !== $this->number($entry->sectionid ?? null, 1)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
    }

    /** @return bool Архивный локальный признак передачи истории. */
    private function marker_history(): bool {
        $history = $this->number($this->instance['historyincluded'] ?? null, 0);
        if ($history > 1
                || !in_array($this->instance['state'] ?? null, ['published', 'pending_add', 'delete_retry'], true)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $history === 1;
    }

    /**
     * @param array $files Полная подтверждённая опись активности.
     * @param bool $history Наличие истории по архивному маркеру.
     */
    private function validate_published(array $files, bool $history): void {
        if ($this->instance['state'] === 'published') {
            if ($this->lesson === null || $this->content === null) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            if (($this->content['renderformat'] ?? null) !== revision_format::MULTIFILL->value) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            return;
        }
        if ($history || array_diff_key($this->instance, array_flip(['id', 'archiveversion', 'state', 'historyincluded']))
                || $this->lesson !== null || $this->content !== null || $this->haschildren || $this->placements !== []
                || $this->dataitems !== [] || $this->assets !== [] || $files !== []) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        throw new moodle_exception('restorenonpublished', 'mod_smoothlingua');
    }

    /**
     * Проверяет архивные связи до открытия файлов и до разрешения Moodle mappings.
     *
     * @param bool $history Сохранена ли история по локальному маркеру.
     * @return array<int,true> Ноды, обязательные из-за сохранённых настроек.
     */
    private function validate_assignment_graph(bool $history): array {
        if (!$history && (isset($this->assignments['groupassignment']) || isset($this->assignments['grouprole'])
                || isset($this->assignments['grouppass']) || $this->jointattempts !== [])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $settings = $this->assignments['groupconfig'] ?? [];
        $settingnodes = [];
        foreach ($settings as $cfg) {
            $node = $this->number($cfg['nodeid'] ?? null, 1);
            $kind = $cfg['targetkind'] ?? null;
            $mode = $cfg['variantmode'] ?? null;
            if (!isset($this->nodes[$node]) || isset($settingnodes[$node]) || !in_array($kind, ['speaking', 'variants'], true)
                    || ($kind === 'speaking' && $mode !== null)
                    || ($kind === 'variants' && !in_array($mode, [null, 'individual', 'pair', 'group'], true))
                    || !in_array($cfg['swaproles'] ?? null, ['0', '1'], true)) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $settingnodes[$node] = true;
        }
        $groups = [];
        foreach ($this->assignments['groupbinding'] ?? [] as $binding) {
            $cfgid = $this->number($binding['cfgid'] ?? null, 1);
            $groupid = $this->number($binding['groupid'] ?? null, 1);
            if (!isset($settings[$cfgid]) || isset($groups[$cfgid][$groupid])) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $groups[$cfgid][$groupid] = true;
        }
        $this->validate_assignment_history($settings);
        return $settingnodes;
    }

    /**
     * Проверяет владельцев, проходы и доказанное архивное происхождение совместных работ.
     *
     * @param array<int,array> $settings Архивные настройки.
     */
    private function validate_assignment_history(array $settings): void {
        $assignments = $this->assignments['groupassignment'] ?? [];
        $limits = [];
        $roles = [];
        $positions = [];
        $passes = [];
        foreach ($assignments as $id => $assignment) {
            $cfgid = $this->number($assignment['cfgid'] ?? null, 1);
            $current = $this->number($assignment['currentpass'] ?? null, 1);
            $count = $this->number($assignment['passcount'] ?? null, 1);
            $swap = $assignment['swaproles'] ?? null;
            $mode = $assignment['mode'] ?? null;
            if (!isset($settings[$cfgid]) || $current > $count || !in_array($swap, ['0', '1'], true)
                    || !in_array($mode, ['pair', 'group'], true) || ($swap === '0' && $count !== 1)
                    || ($swap === '1' && $count < 2)) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $limits[$id] = $current;
        }
        foreach ($this->assignments['grouprole'] ?? [] as $role) {
            $id = $this->number($role['assignmentid'] ?? null, 1);
            $userid = $this->number($role['userid'] ?? null, 1);
            $index = $this->number($role['roleindex'] ?? null, 1);
            $branch = $role['branchnodeid'] ?? null;
            $branchid = $branch === null ? null : $this->number($branch, 1);
            if (!isset($assignments[$id]) || isset($roles[$id][$userid]) || isset($positions[$id][$index])
                    || ($branchid !== null && !isset($this->nodes[$branchid]))) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $roles[$id][$userid] = true;
            $positions[$id][$index] = true;
        }
        foreach ($this->assignments['grouppass'] ?? [] as $pass) {
            $id = $this->number($pass['assignmentid'] ?? null, 1);
            $userid = $this->number($pass['userid'] ?? null, 1);
            $number = $this->number($pass['passno'] ?? null, 1);
            if (!isset($roles[$id][$userid]) || $number > $limits[$id] || isset($passes[$id][$number][$userid])) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $passes[$id][$number][$userid] = true;
        }
        foreach ($this->jointattempts as $attempt) {
            $id = $this->number($attempt['assignmentid'] ?? null, 1);
            $userid = $this->number($attempt['userid'] ?? null, 1);
            $number = $this->number($attempt['passno'] ?? null, 1);
            $nodeid = $this->number($attempt['nodeid'] ?? null, 1);
            if (!isset($passes[$id][$number][$userid], $this->nodes[$nodeid])) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
        }
    }

    /** Подтверждает целостность архива даже при выключенной целевой истории. */
    private function validate_speaking_history(bool $history): void {
        if (!$history) {
            if ($this->attempts !== [] || $this->responses !== [] || $this->responsevalues !== [] || $this->voices !== []
                    || $this->speaking['chats'] !== [] || $this->speaking['messages'] !== [] || $this->speaking['works'] !== []) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            return;
        }
        $roles = $this->assignments['grouprole'] ?? [];
        foreach ($roles as &$role) {
            $role['branchname'] = self::decode_text($role['branchname'] ?? null);
        }
        unset($role);
        speaking_history::validate($this->speaking + [
            'nodes' => $this->nodes, 'roles' => $roles,
            'settings' => $this->assignments['groupconfig'] ?? [],
            'assignments' => $this->assignments['groupassignment'] ?? [],
            'passes' => $this->assignments['grouppass'] ?? [],
            'attempts' => $this->attempts, 'voices' => $this->voices,
        ], 'restoreinvalidarchive');
    }

    /** @return array{string,string} Точное доменное имя и вычисленный ключ урока. */
    private function lesson_identity(): array {
        $value = $this->lesson['sourceid'] ?? null;
        if (!is_string($value) || !str_starts_with($value, 'b64:')) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $stored = base64_decode(substr($value, 4), true);
        if ($stored === false || 'b64:' . base64_encode($stored) !== $value) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        try {
            $sourceid = text_storage::decode($stored);
        } catch (UnexpectedValueException) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        if ($sourceid === '' || !mb_check_encoding($sourceid, 'UTF-8') || text_storage::encode($sourceid) !== $stored
                || identity::lesson_key($sourceid) !== ($this->lesson['sourcekey'] ?? null)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return [$sourceid, $this->lesson['sourcekey']];
    }

    /** @return array<int,true> Постоянные ID нод, используемые текущей ревизией. */
    private function current_nodes(): array {
        $nodes = [];
        foreach ($this->placements as $row) {
            $id = $this->number($row['nodeid'] ?? null, 1);
            if (isset($nodes[$id])) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            $nodes[$id] = true;
        }
        return $nodes;
    }

    /** @return array<int,stdClass> Медиа текущей ревизии с подтверждённой принадлежностью. */
    private function validate_media(): array {
        $media = [];
        $unassigned = [];
        foreach ($this->dataitems as $id => $row) {
            if (!isset($this->placements[$this->number($row['nodecontentid'] ?? null, 1)])) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            if (($row['datatype'] ?? null) === 'media') {
                $unassigned[$id] = true;
            }
        }
        foreach ($this->assets as $id => $row) {
            $dataid = $this->number($row['dataid'] ?? null, 1);
            if (!isset($unassigned[$dataid])) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            unset($unassigned[$dataid]);
            $media[$id] = (object) [
                'id' => $id,
                'dataid' => $dataid,
                'filename' => $row['filename'] ?? null,
                'filesize' => $this->number($row['filesize'] ?? null, 0, 'restorefilemismatch'),
                'contenthash' => $row['contenthash'] ?? null,
                'datarole' => $this->dataitems[$dataid]['datarole'] ?? null,
                'raw' => $row,
            ];
        }
        if ($unassigned !== []) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $media;
    }

    /**
     * Сопоставляет логические адреса, Core fileref и полный набор файлов старого контекста.
     *
     * @param array $owner Исходные идентификаторы.
     * @param array<int,stdClass> $media Разрешённые владельцы lessonasset.
     * @param array $catalogues Нативные файловые индексы.
     * @return array<int,stdClass> Подтверждённые логические ссылки по старому file ID.
     */
    private function validate_files(array $owner, array $media, array $catalogues): array {
        $files = [];
        $paths = [];
        $members = [];
        $assetroots = [];
        $attemptfiles = [];
        $nativeids = $catalogues['contexts'][$owner['oldcontextid']] ?? [];
        foreach ($this->filerefs as $id => $present) {
            $native = $catalogues['files'][$id] ?? null;
            if ($native === null || (($native['component'] ?? null) === 'mod_smoothlingua' && !isset($nativeids[$id]))) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
        }
        if (array_diff_key($nativeids, $this->files) !== [] || array_diff_key($this->files, $nativeids) !== []) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
        foreach ($this->files as $id => $row) {
            if (!isset($this->filerefs[$id]) || !$this->get_mapping('fileref', $id)) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
            $file = $this->validate_file($row, $catalogues['files'][$id], $owner, $media);
            $path = $file->filearea . ':' . $file->itemid . ':' . $file->filepath . $file->filename;
            if (isset($paths[$path])) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
            $paths[$path] = true;
            if ($file->filearea === 'attemptasset') {
                $attemptfiles[$file->itemid][$file->filename] = true;
            }
            if ($file->filearea === 'lessonasset') {
                if ($file->kind === 'internal') {
                    $members[$file->itemid] = true;
                } else {
                    $assetroots[$file->itemid] = true;
                }
            }
            $files[$id] = $file;
        }
        review_archive::check_complete_files($this->snapshots, $attemptfiles, 'restorefilemismatch');
        if (array_diff_key($media, $members) !== [] || array_diff_key($media, $assetroots) !== []) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
        return $files;
    }

    /**
     * Проверяет один полный логический кортеж и его нативный источник.
     *
     * @param array $row Строка собственной описи.
     * @param array $native Строка files.xml после штатного round-trip.
     * @param array $owner Доказанный исходный владелец.
     * @param array<int,stdClass> $media Медиа текущей ревизии.
     * @return stdClass Сопоставленный файловый кортеж.
     */
    private function validate_file(array $row, array $native, array $owner, array $media): stdClass {
        foreach (self::FILE_FIELDS as $field) {
            if (!array_key_exists($field, $row) || !array_key_exists($field, $native) || $row[$field] !== $native[$field]) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
        }
        if ($this->number($row['cmid'] ?? null, 1, 'restorefilemismatch') !== $owner['oldcmid']
                || $this->number($row['instanceid'] ?? null, 1, 'restorefilemismatch') !== $owner['oldinstanceid']
                || $this->number($row['contextid'], 1, 'restorefilemismatch') !== $owner['oldcontextid']) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
        $this->check_file_path($row['filepath'], $row['filename']);
        $file = (object) $row;
        foreach (['id', 'contextid', 'itemid', 'filesize', 'sortorder', 'status', 'timecreated', 'timemodified'] as $field) {
            $file->$field = $this->number($row[$field], 0, 'restorefilemismatch');
        }
        foreach (['userid', 'repositoryid'] as $field) {
            $file->$field = $row[$field] === null ? null : $this->number($row[$field], 0, 'restorefilemismatch');
        }
        if (!is_string($file->contenthash) || preg_match('/\A[a-f0-9]{40}\z/', $file->contenthash) !== 1) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
        $this->check_file_kind($file, $native);
        $this->check_file_area($file, $media);
        $file->native = (object) $native;
        return $file;
    }

    /**
     * Проверяет неизменяемый логический путь по File API.
     *
     * @param mixed $path Архивный путь.
     * @param mixed $name Архивное имя.
     */
    private function check_file_path(mixed $path, mixed $name): void {
        if (!is_string($path) || !is_string($name) || !str_starts_with($path, '/') || !str_ends_with($path, '/')
                || $name === '' || $name === '..' || str_contains($name, '/') || str_contains($name, '\\')
                || str_contains($path, '//') || str_contains($path, '\\') || preg_match('~/(?:\.|\.\.)/~', $path)
                || clean_param($path, PARAM_PATH) !== $path || ($name !== '.' && clean_param($name, PARAM_FILE) !== $name)
                || mb_strlen($path, 'UTF-8') > 255 || mb_strlen($name, 'UTF-8') > 255) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Подтверждает directory/internal/alias и commitment к нативной ссылке.
     *
     * @param stdClass $file Проверяемый файл.
     * @param array $native Нативная строка с reference.
     */
    private function check_file_kind(stdClass $file, array $native): void {
        $reference = $native['reference'] ?? null;
        $kind = $file->filename === '.' ? 'directory' : ($file->repositoryid ? 'alias' : 'internal');
        if (!isset($file->kind) || $file->kind !== $kind || !property_exists($file, 'reference')
                || !array_key_exists('reference', $native)) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
        if ($kind === 'alias') {
            if (!is_string($file->repositorytype) || $file->repositorytype === '' || !is_string($reference)
                    || $reference === '' || $file->reference !== hash('sha256', $reference)) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
            $this->reject_hold_reference($reference);
            return;
        }
        if ($file->repositoryid !== null || $file->repositorytype !== null || $file->reference !== null || $reference !== null
                || ($kind === 'directory' && ($file->filesize !== 0 || $file->mimetype !== null
                    || $file->contenthash !== file_storage::hash_from_string('')))) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Защищает закрытую временную область от нативных файловых ссылок.
     *
     * @param string $reference Оригинальная нативная ссылка.
     */
    private function reject_hold_reference(string $reference): void {
        try {
            $locator = file_storage::unpack_reference($reference);
        } catch (file_reference_exception) {
            // Некорректный для этого репозитория формат получает штатный исход очереди Moodle.
            return;
        }
        if (($locator['component'] ?? null) === 'mod_smoothlingua' && ($locator['filearea'] ?? null) === 'restorehold') {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Ограничивает файловые области текущей активностью и опубликованными media.
     *
     * @param stdClass $file Сопоставленный файл.
     * @param array<int,stdClass> $media Владельцы lessonasset.
     */
    private function check_file_area(stdClass $file, array $media): void {
        if ($file->filearea === 'intro' && $file->itemid === 0) {
            return;
        }
        if ($file->filearea === 'attemptasset') {
            review_archive::check_file($file, $this->snapshots, 'restorefilemismatch');
            return;
        }
        $asset = $media[$file->itemid] ?? null;
        if ($file->filearea !== 'lessonasset' || $file->kind === 'alias' || $asset === null || $file->filepath !== '/'
                || ($file->kind === 'internal' && ($file->filename !== $asset->filename
                    || $file->contenthash !== $asset->contenthash || $file->filesize !== $asset->filesize
                    || $file->status !== 0 || !is_string($file->mimetype) || $file->mimetype === ''))) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Формирует кандидатов payload только из уже проверенных логических строк.
     *
     * @param array<int,stdClass> $files Подтверждённые строки.
     * @return array<string,array{hash:string,size:int,path:string}> Фиксированные пути для проверки задачей.
     */
    private function blob_paths(array $files): array {
        $blobs = [];
        foreach ($files as $file) {
            if ($file->kind !== 'internal') {
                continue;
            }
            $hash = $file->contenthash;
            if (isset($blobs[$hash]) && $blobs[$hash]['size'] !== $file->filesize) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
            $blobs[$hash] = [
                'hash' => $hash,
                'size' => $file->filesize,
                'path' => $this->root . '/files/' . backup_file_manager::get_backup_content_file_location($hash),
            ];
        }
        return $blobs;
    }

    /**
     * Требует одного экземпляра корневой записи.
     *
     * @param array|null $previous Уже полученный корень.
     * @param array $data Текущая строка XML.
     * @return array Единственный корень.
     */
    private function single(?array $previous, array $data): array {
        if ($previous !== null) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $data;
    }

    /**
     * Индексирует XML строки без перезаписи ранее прочитанного ID.
     *
     * @param array $rows Индекс строк выбранного семейства.
     * @param array $data Текущая строка XML.
     * @param string $error Код ошибки соответствующей границы.
     */
    private function add_row(array &$rows, array $data, string $error = 'restoreinvalidarchive'): void {
        $id = $this->number($data['id'] ?? null, 1, $error);
        if (isset($rows[$id])) {
            throw new moodle_exception($error, 'mod_smoothlingua');
        }
        $rows[$id] = $data;
    }

    /**
     * Читает десятичное целое без числовых преобразований XML и переполнения.
     *
     * @param mixed $value Значение XML или нормализованное значение Core.
     * @param int $minimum Нижняя граница.
     * @param string $error Код ошибки для проверяемого документа.
     * @return int Проверенное целое.
     */
    private function number(mixed $value, int $minimum, string $error = 'restoreinvalidarchive'): int {
        if (is_string($value) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) === 1) {
            $value = filter_var($value, FILTER_VALIDATE_INT);
        }
        if (!is_int($value) || $value < $minimum) {
            throw new moodle_exception($error, 'mod_smoothlingua');
        }
        return $value;
    }
}

/**
 * Восстанавливает учебный граф после создания штатного элемента Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class restore_smoothlingua_activity_structure_step extends restore_activity_structure_step {
    /** @var string Корень собственной структуры. */
    private const string INSTANCE = '/activity/smoothlingua';
    /** @var string Корень структуры урока. */
    private const string LESSON = self::INSTANCE . '/lesson';
    /** @var string Корень текущей ревизии. */
    private const string CONTENT = self::LESSON . '/content';
    /** @var array Типы нод, сохраняемые действующим и прежним импортом. */
    private const array NODE_TYPES = [
        'task', 'step', 'variants', 'variant', 'heading', 'text', 'instruction', 'note', 'alt', 'script', 'hint',
        'answerKey', 'example', 'wordList', 'table', 'media', 'question', 'multifill', 'singleChoice', 'multipleChoice',
        'matching', 'ordering',
    ];
    /** @var array Роли данных в опубликованных ревизиях. */
    private const array DATA_ROLES = [
        'title', 'body', 'instruction', 'before', 'after', 'items', 'item', 'options', 'option', 'positions', 'position',
        'hint', 'script', 'subtitles', 'gap', 'multifillpart',
    ];

    /** @var array Принятая предварительным проходом опись и режим доставки файлов. */
    private array $manifest = [];
    /** @var bool Разрешено ли восстановление пользовательских данных этой активности. */
    private bool $history = false;
    /** @var bool Переносятся ли общие метаданные курса. */
    private bool $coursearchive = false;
    /** @var array|null Проверенные поля нового экземпляра. */
    private ?array $instance = null;
    /** @var int Новый ID урока. */
    private int $lessonid = 0;
    /** @var int Новый ID опубликованной ревизии. */
    private int $contentid = 0;
    /** @var int|null Старый ID размещения урока. */
    private ?int $oldscopeid = null;
    /** @var array|null Согласованный снимок настроек исходного курса. */
    private ?array $courseconfig = null;
    /** @var array<int, array> Цепочка исходных привязок в порядке родитель-потомок. */
    private array $scopes = [];
    /** @var array<string, array<int,int>> Маппинги только принадлежащих этой активности строк. */
    private array $localids = [];
    /** @var array<string, array<string,true>> Уникальные значения в пределах владельца. */
    private array $uniques = [];
    /** @var array<int, array{pageid:int,sortindex:int}> Исходные родители размещений. */
    private array $placements = [];
    /** @var array<int, array{nodecontentid:int,sortindex:int,datatype:string}> Исходные родители данных. */
    private array $dataitems = [];
    /** @var array<int,true> Постоянные ID нод из восстановленных размещений. */
    private array $currentnodes = [];
    /** @var array<int,true> Постоянные ID нод, к которым обращается архивная история. */
    private array $historynodes = [];
    /** @var array<int, int|null> Результаты штатного сопоставления пользователей. */
    private array $users = [];
    /** @var array<string,array<int,true>> Записи архива состава, увиденные во втором проходе. */
    private array $seenassignments = [];
    /** @var array<int,true> Совместные попытки, увиденные во втором проходе. */
    private array $seenjointattempts = [];

    /** @return array Штатные пути восстановления опубликованной активности. */
    protected function define_structure() {
        $this->manifest = $this->task->get_manifest();
        $this->history = $this->manifest['historyincluded'] && $this->get_setting_value('users')
            && $this->get_setting_value('userinfo');
        $this->coursearchive = $this->task->get_info()->type === backup::TYPE_1COURSE;
        foreach ($this->manifest['speaking']['works'] as $id => $source) {
            $this->review_speaking_members[(int) $source['attemptid']] = (int) $id;
        }
        $paths = [
            'smoothlingua' => self::INSTANCE,
            'courseconfig' => self::INSTANCE . '/courseconfig',
            'scope' => self::INSTANCE . '/scopes/scope',
            'lesson' => self::LESSON,
            'node' => self::LESSON . '/nodes/node',
            'content' => self::CONTENT,
            'page' => self::CONTENT . '/pages/page',
            'placement' => self::CONTENT . '/placements/placement',
            'data' => self::CONTENT . '/dataitems/data',
            'answerkey' => self::CONTENT . '/answerkeys/answerkey',
            'asset' => self::CONTENT . '/assets/asset',
            'speaking' => self::LESSON . '/speakings/speaking',
            'groupconfig' => self::LESSON . '/groupconfigs/groupconfig',
            'groupbinding' => self::LESSON . '/groupbindings/groupbinding',
            'groupassignment' => self::LESSON . '/groupassignments/groupassignment',
            'grouprole' => self::LESSON . '/grouproles/grouprole',
            'grouppass' => self::LESSON . '/grouppasses/grouppass',
            'attempt' => self::LESSON . '/attempts/attempt',
            'attemptpart' => self::LESSON . '/attempts/attempt/attemptparts/part',
            'reviewwork' => self::LESSON . '/reviewworks/reviewwork',
            'reviewattempt' => self::LESSON . '/reviewattempts/reviewattempt',
            'reviewdecision' => self::LESSON . '/reviewdecisions/reviewdecision',
            'response' => self::LESSON . '/responses/response',
            'responsevalue' => self::LESSON . '/responsevalues/responsevalue',
            'spchat' => self::LESSON . '/spchats/spchat',
            'spmessage' => self::LESSON . '/spmessages/spmessage',
            'spvoice' => self::LESSON . '/spvoices/spvoice',
            'spwork' => self::LESSON . '/spworks/spwork',
        ];
        $elements = [];
        foreach ($paths as $name => $path) {
            $elements[] = new restore_path_element($name, $path);
        }
        return $this->prepare_activity_structure($elements);
    }

    /** @param array $data Нативная обёртка, уже проверенная предварительным шагом. */
    protected function process_activity($data) {
        $manifest = $this->manifest;
        if ($this->number($data['id'] ?? null, 1) !== $manifest['oldinstanceid']
                || $this->number($data['moduleid'] ?? null, 1) !== $manifest['oldcmid']
                || $this->number($data['contextid'] ?? null, 1) !== $manifest['oldcontextid']
                || ($data['modulename'] ?? null) !== 'smoothlingua'
                || (int) $this->get_mappingid('course_module', $manifest['oldcmid']) !== (int) $this->task->get_moduleid()
                || $this->get_mapping('context', $manifest['oldcontextid'])
                || $this->get_mapping('smoothlingua', $manifest['oldinstanceid'])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        parent::process_activity($data);
    }

    /** @param array $data Проверяемые поля экземпляра. */
    protected function process_smoothlingua(array $data): void {
        $fields = [
            'id', 'archiveversion', 'state', 'historyincluded', 'name', 'intro', 'introformat', 'completionalltasks',
            'timecreated', 'timemodified', 'reviewepoch',
        ];
        // В основном проходе Core не регистрирует собственную файловую опись как вложенный путь.
        unset($data['files']);
        if ($this->instance !== null || array_diff_key($data, array_flip($fields)) !== []
                || $data !== $this->manifest['instance']
                || (int) $this->task->get_old_activityid() !== $this->manifest['oldinstanceid']) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $formats = [FORMAT_MOODLE, FORMAT_HTML, FORMAT_PLAIN, FORMAT_WIKI, FORMAT_MARKDOWN];
        $format = $this->choice($data['introformat'] ?? null, $formats);
        $this->instance = [
            'name' => $this->plain_text($this->decode_text($data['name'] ?? null), 255),
            'intro' => $data['intro'] ?? null,
            'introformat' => (int) $format,
            'completionalltasks' => $this->flag($data['completionalltasks'] ?? 0),
            'timecreated' => $this->number($data['timecreated'] ?? null),
            'timemodified' => $this->number($data['timemodified'] ?? null),
        ];
    }

    /** @param array $data Флаги исходного курса. */
    protected function process_courseconfig(array $data): void {
        if (!$this->coursearchive || $this->courseconfig !== null
                || $this->number($data['courseid'] ?? null, 1) !== $this->manifest['oldcourseid']) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->courseconfig = [
            'configured' => $this->flag($data['configured'] ?? null),
            'peerreviewenabled' => $this->flag($data['peerreviewenabled'] ?? null),
            'teacherreviewenabled' => $this->flag($data['teacherreviewenabled'] ?? null),
            'commonresultsenabled' => $this->flag($data['commonresultsenabled'] ?? null),
        ];
        if (!$this->courseconfig['configured']
                && ($this->courseconfig['peerreviewenabled'] || $this->courseconfig['teacherreviewenabled']
                    || $this->courseconfig['commonresultsenabled'])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
    }

    /** @param array $data Исходная действующая привязка. */
    protected function process_scope(array $data): void {
        $oldid = $this->number($data['id'] ?? null, 1);
        $kind = $this->choice($data['kind'] ?? null, ['flat', 'unit', 'section']);
        $parent = $this->optional_number($data['parentid'] ?? null, 1);
        if (!$this->coursearchive || isset($this->scopes[$oldid])
                || ($kind === 'section' && (!isset($this->scopes[$parent]) || $this->scopes[$parent]['parentid'] !== null))
                || ($kind !== 'section' && $parent !== null)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->scopes[$oldid] = [
            'parentid' => $parent,
            'kind' => $kind,
            'sourcetitle' => $this->stored_text($data['sourcetitle'] ?? null),
            'sectionid' => $this->number($data['sectionid'] ?? null, 1),
        ];
    }

    /** @param array $data Исходная идентичность урока. */
    protected function process_lesson(array $data): void {
        global $DB;

        if ($this->instance === null || $this->lessonid !== 0 || $data !== $this->manifest['lesson']) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->oldscopeid = $this->optional_number($data['scopeid'] ?? null, 1);
        $courseid = (int) $this->get_courseid();
        $this->lessonid = $this->insert_mapped('smoothlingua_lesson', $this->manifest['lessonid'], [
            'courseid' => $courseid,
            'scopeid' => null,
            'sourceid' => $this->stored_text($data['sourceid'] ?? null),
            'sourcekey' => $this->manifest['sourcekey'],
            'ordertext' => $this->stored_text($data['ordertext'] ?? null, true),
            'currentcontentid' => null,
        ]);
        $instanceid = $DB->insert_record('smoothlingua', $this->instance + [
            'course' => $courseid,
            'lessonid' => $this->lessonid,
            'deletioncmid' => null,
        ]);
        $this->apply_activity_instance($instanceid);
    }

    /** @param array $data Постоянный ID ноды текущей ревизии или разрешённой истории. */
    protected function process_node(array $data): void {
        $oldid = $this->number($data['id'] ?? null, 1);
        if ($this->lessonid === 0) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        [$sourceid, $sourcekey] = $this->source_identity($data, true);
        $this->unique('node-source', $sourcekey);
        if (!$this->history && !isset($this->manifest['nodes'][$oldid]) && !isset($this->manifest['settingnodes'][$oldid])) {
            $this->mark_skipped('smoothlingua_node', $oldid, $this->lessonid);
            return;
        }
        $this->insert_mapped('smoothlingua_node', $oldid, [
            'lessonid' => $this->lessonid, 'sourceid' => $sourceid, 'sourcekey' => $sourcekey,
        ], $this->lessonid);
    }

    /** @param array $data Опубликованная ревизия. */
    protected function process_content(array $data): void {
        if ($this->lessonid === 0 || $this->contentid !== 0 || $data !== $this->manifest['content']) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $format = $data['renderformat'] ?? null;
        $created = $data['sourcecreatedat'] ?? '';
        $date = is_string($created)
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $created, new DateTimeZone('UTC')) : false;
        if ($format !== revision_format::MULTIFILL->value || ($data['formatversion'] ?? null) !== '1.0'
                || $date === false || $date->format('Y-m-d\TH:i:s\Z') !== $created) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->contentid = $this->insert_mapped('smoothlingua_content', $this->manifest['contentid'], [
            'lessonid' => $this->lessonid,
            'importlessonid' => null,
            'version' => $this->number($data['version'] ?? null, 1),
            'formatversion' => $data['formatversion'],
            'renderformat' => $format,
            'title' => $this->stored_text($data['title'] ?? null),
            'subtitle' => $this->stored_text($data['subtitle'] ?? null, true),
            'linecount' => $this->number($data['linecount'] ?? null),
            'sourcecreatedat' => $created,
            'status' => 'published',
        ], $this->lessonid);
    }

    /** @param array $data Страница текущей ревизии. */
    protected function process_page(array $data): void {
        if ($this->contentid === 0) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        [$sourceid, $sourcekey] = $this->source_identity($data);
        $sort = $this->number($data['sortindex'] ?? null);
        $this->unique('page-source', $sourcekey);
        $this->unique('page-sort', (string) $sort);
        $this->insert_mapped('smoothlingua_page', $this->number($data['id'] ?? null, 1), [
            'contentid' => $this->contentid,
            'sourceid' => $sourceid,
            'sourcekey' => $sourcekey,
            'title' => $this->stored_text($data['title'] ?? null, true),
            'sortindex' => $sort,
        ], $this->contentid);
    }

    /** @param array $data Положение ноды в дереве страницы. */
    protected function process_placement(array $data): void {
        $oldid = $this->number($data['id'] ?? null, 1);
        $oldnode = $this->number($data['nodeid'] ?? null, 1);
        $oldpage = $this->number($data['pageid'] ?? null, 1);
        $oldparent = $this->optional_number($data['parentid'] ?? null, 1);
        $sort = $this->number($data['sortindex'] ?? null);
        $parent = $this->placements[$oldparent] ?? null;
        if (!isset($this->manifest['nodes'][$oldnode]) || isset($this->currentnodes[$oldnode])
                || ($oldparent !== null && ($parent === null || $parent['pageid'] !== $oldpage || $parent['sortindex'] >= $sort))) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $pageid = $this->require_mapping('smoothlingua_page', $oldpage);
        $this->unique('placement-sort', $pageid . ':' . $sort);
        $this->insert_mapped('smoothlingua_nodecontent', $oldid, [
            'nodeid' => $this->require_mapping('smoothlingua_node', $oldnode),
            'contentid' => $this->contentid,
            'pageid' => $pageid,
            'parentid' => $oldparent === null ? null : $this->require_mapping('smoothlingua_nodecontent', $oldparent),
            'nodetype' => $this->choice($data['nodetype'] ?? null, self::NODE_TYPES),
            'sortindex' => $sort,
            'speaking' => $this->optional_flag($data['speaking'] ?? null),
            'stepped' => $this->optional_flag($data['stepped'] ?? null),
            'checkable' => $this->optional_flag($data['checkable'] ?? null),
        ], $pageid);
        $this->currentnodes[$oldnode] = true;
        $this->placements[$oldid] = ['pageid' => $oldpage, 'sortindex' => $sort];
    }

    /** @param array $data Учебные данные ноды или её вложенной коллекции. */
    protected function process_data(array $data): void {
        $oldid = $this->number($data['id'] ?? null, 1);
        $oldplacement = $this->number($data['nodecontentid'] ?? null, 1);
        $oldparent = $this->optional_number($data['parentid'] ?? null, 1);
        $sort = $this->number($data['sortindex'] ?? null);
        $parent = $this->dataitems[$oldparent] ?? null;
        $type = $this->choice($data['datatype'] ?? null, ['text', 'media', 'collection']);
        $text = $this->stored_text($data['textvalue'] ?? null, $type !== 'text');
        $role = $data['datarole'] ?? null;
        if (($type !== 'text' && $text !== null) || ($oldparent === null && $role === null)
                || ($oldparent !== null && ($parent === null || $parent['nodecontentid'] !== $oldplacement
                    || $parent['datatype'] !== 'collection' || $parent['sortindex'] >= $sort))) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $placementid = $this->require_mapping('smoothlingua_nodecontent', $oldplacement);
        $this->unique('data-sort', $placementid . ':' . $sort);
        $this->insert_mapped('smoothlingua_data', $oldid, [
            'nodecontentid' => $placementid,
            'parentid' => $oldparent === null ? null : $this->require_mapping('smoothlingua_data', $oldparent),
            'sortindex' => $sort,
            'datatype' => $type,
            'datarole' => $role === null ? null : $this->choice($role, self::DATA_ROLES),
            'textvalue' => $text,
            'hint' => $this->stored_text($data['hint'] ?? null),
        ], $placementid);
        $this->dataitems[$oldid] = ['nodecontentid' => $oldplacement, 'sortindex' => $sort, 'datatype' => $type];
    }

    /** @param array $data Эталон ответа в текущей ревизии. */
    protected function process_answerkey(array $data): void {
        $dataid = $this->require_mapping('smoothlingua_data', $this->number($data['dataid'] ?? null, 1));
        $sort = $this->number($data['sortindex'] ?? null);
        $this->unique('answerkey-sort', $dataid . ':' . $sort);
        $this->insert_mapped('smoothlingua_answerkey', $this->number($data['id'] ?? null, 1), [
            'dataid' => $dataid,
            'sortindex' => $sort,
            'answertext' => $this->stored_text($data['answertext'] ?? null),
        ], $dataid);
    }

    /** @param array $data Медиа текущей ревизии и владелец файлового itemid. */
    protected function process_asset(array $data): void {
        $oldid = $this->number($data['id'] ?? null, 1);
        $asset = $this->manifest['media'][$oldid] ?? null;
        if ($asset === null || $data !== $asset->raw || ($this->dataitems[$asset->dataid]['datatype'] ?? null) !== 'media') {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $sourcefilename = $this->stored_text($data['sourcefilename'] ?? null);
        $filename = 'asset';
        if (preg_match('/\.([A-Za-z0-9]{1,16})\z/', text_storage::decode($sourcefilename), $extension) === 1) {
            $filename .= '.' . strtolower($extension[1]);
        }
        if ($asset->filename !== $filename) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
        $dataid = $this->require_mapping('smoothlingua_data', $asset->dataid);
        $mimetype = $data['mimetype'] ?? null;
        if (!is_string($mimetype)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->check_stored_text($mimetype);
        $this->unique('asset-data', (string) $dataid);
        $this->insert_mapped('smoothlingua_asset', $oldid, [
            'dataid' => $dataid,
            'sourcefilename' => $sourcefilename,
            'filename' => $filename,
            'mimetype' => $mimetype,
            'filesize' => $asset->filesize,
            'contenthash' => $asset->contenthash,
        ], $dataid, true);
    }

    /** @param array $data Режим работы и опциональная атрибуция назначения. */
    protected function process_speaking(array $data): void {
        $oldnode = $this->number($data['nodeid'] ?? null, 1);
        $nodeid = $this->local_mapping('smoothlingua_node', $oldnode);
        if ($nodeid === 0 && !$this->history) {
            return;
        }
        $this->unique('speaking-node', (string) $nodeid);
        $this->insert_mapped('smoothlingua_speaking', $this->number($data['id'] ?? null, 1), [
            'nodeid' => $nodeid,
            'mode' => $this->choice($data['mode'] ?? null, ['individual', 'pair', 'group']),
            'assignedby' => $this->history ? $this->mapped_user($this->optional_number($data['assignedby'] ?? null, 1)) : null,
            'timeassigned' => $this->history ? $this->optional_number($data['timeassigned'] ?? null) : null,
        ], $nodeid);
    }

    /** @param array $data Архивная настройка цели. */
    protected function process_groupconfig(array $data): void {
        global $DB, $USER;
        $oldid = $this->assignment_row('groupconfig', $data);
        $oldnode = $this->number($data['nodeid'] ?? null, 1);
        $nodeid = $this->require_mapping('smoothlingua_node', $oldnode);
        $this->historynodes[$oldnode] = true;
        $kind = $this->choice($data['targetkind'] ?? null, ['speaking', 'variants']);
        $variantmode = ($data['variantmode'] ?? null) === null
            ? null : $this->choice($data['variantmode'], ['individual', 'pair', 'group']);
        $mode = $variantmode ?? ($kind === 'speaking'
            ? $DB->get_field('smoothlingua_speaking', 'mode', ['nodeid' => $nodeid]) : 'individual');
        $reason = ($data['reason'] ?? null) === null ? null : $this->choice(
            $data['reason'], ['target_missing', 'target_kind_changed', 'branches_changed', 'restore_reassignment'],
        );
        $joint = in_array($mode, ['pair', 'group'], true);
        $this->insert_mapped('smoothlingua_groupcfg', $oldid, [
            'nodeid' => $nodeid, 'targetkind' => $kind, 'variantmode' => $variantmode,
            'swaproles' => $joint ? $this->flag($data['swaproles'] ?? null) : 0,
            'reason' => $joint ? 'restore_reassignment' : $reason,
            'usermodified' => $this->mapped_user($this->optional_number($data['usermodified'] ?? null, 1)) ?? (int) $USER->id,
            'timemodified' => $this->number($data['timemodified'] ?? null),
        ], $nodeid);
    }

    /** @param array $data Исходная выбранная группа. */
    protected function process_groupbinding(array $data): void {
        $oldid = $this->assignment_row('groupbinding', $data);
        $cfgid = $this->require_mapping('smoothlingua_groupcfg', $this->number($data['cfgid'] ?? null, 1));
        $groupid = $this->mapped_group($this->number($data['groupid'] ?? null, 1));
        if ($groupid === null) {
            $this->mark_skipped('smoothlingua_groupbind', $oldid, $cfgid);
            return;
        }
        $this->unique('binding-group', $cfgid . ':' . $groupid);
        $this->insert_mapped('smoothlingua_groupbind', $oldid, [
            'cfgid' => $cfgid, 'groupid' => $groupid, 'assignmentid' => null, 'reason' => 'restore_reassignment',
        ], $cfgid);
    }

    /** @param array $data Исторический снимок, восстанавливаемый только в закрытом виде. */
    protected function process_groupassignment(array $data): void {
        $oldid = $this->assignment_row('groupassignment', $data);
        if (!$this->history) {
            return;
        }
        $cfgid = $this->require_mapping('smoothlingua_groupcfg', $this->number($data['cfgid'] ?? null, 1));
        $oldgroup = $this->number($data['groupid'] ?? null, 1);
        $this->insert_mapped('smoothlingua_grpassign', $oldid, [
            'cfgid' => $cfgid, 'groupid' => $this->mapped_group($oldgroup) ?? $oldgroup,
            'groupname' => $this->plain_text($data['groupname'] ?? null, 254),
            'mode' => $this->choice($data['mode'] ?? null, ['pair', 'group']),
            'swaproles' => $this->flag($data['swaproles'] ?? null),
            'passcount' => $this->number($data['passcount'] ?? null, 1),
            'currentpass' => $this->number($data['currentpass'] ?? null, 1),
            'confirmversion' => $this->number($data['confirmversion'] ?? null, 1),
            'timecreated' => $this->number($data['timecreated'] ?? null),
            'timeclosed' => $this->optional_number($data['timeclosed'] ?? null) ?? time(),
        ], $cfgid);
    }

    /** @param array $data Исходная позиция и сопоставляемый участник. */
    protected function process_grouprole(array $data): void {
        $oldid = $this->assignment_row('grouprole', $data);
        if (!$this->history) {
            return;
        }
        $assignmentid = $this->require_mapping('smoothlingua_grpassign', $this->number($data['assignmentid'] ?? null, 1));
        $oldbranch = $this->optional_number($data['branchnodeid'] ?? null, 1);
        $branchid = $oldbranch === null ? null : $this->require_mapping('smoothlingua_node', $oldbranch);
        if ($oldbranch !== null) {
            $this->historynodes[$oldbranch] = true;
        }
        $userid = $this->mapped_user($this->number($data['userid'] ?? null, 1));
        if ($userid === null) {
            $this->incompleteassignments[$this->number($data['assignmentid'] ?? null, 1)] = true;
            $this->mark_skipped('smoothlingua_grprole', $oldid, $assignmentid);
            return;
        }

        $index = $this->number($data['roleindex'] ?? null, 1);
        $this->unique('role-index', $assignmentid . ':' . $index);
        $this->unique('role-user', $assignmentid . ':' . $userid);
        $this->insert_mapped('smoothlingua_grprole', $oldid, [
            'assignmentid' => $assignmentid, 'userid' => $userid, 'roleindex' => $index, 'branchnodeid' => $branchid,
            'branchname' => $this->stored_text($data['branchname'] ?? null, true),
        ], $assignmentid);
    }

    /** @param array $data Архивная отметка прохождения сопоставленного участника. */
    protected function process_grouppass(array $data): void {
        $oldid = $this->assignment_row('grouppass', $data);
        if (!$this->history) {
            return;
        }
        $aid = $this->require_mapping('smoothlingua_grpassign', $this->number($data['assignmentid'] ?? null, 1));
        $userid = $this->mapped_user($this->number($data['userid'] ?? null, 1));
        if ($userid === null) {
            $this->mark_skipped('smoothlingua_grppass', $oldid, $aid);
            return;
        }
        $passno = $this->number($data['passno'] ?? null, 1);
        $this->unique('pass-user', $aid . ':' . $passno . ':' . $userid);
        $this->insert_mapped('smoothlingua_grppass', $oldid, [
            'assignmentid' => $aid, 'userid' => $userid, 'passno' => $passno,
            'timecomplete' => $this->optional_number($data['timecomplete'] ?? null),
            'timeswap' => $this->optional_number($data['timeswap'] ?? null),
        ], $aid);
    }

    /**
     * Подтверждает повторное чтение исходной строки из описи первого прохода.
     *
     * @param string $kind Семейство строк.
     * @param array $data Сохраняемая строка.
     * @return int Доказанный исходный идентификатор.
     */
    private function assignment_row(string $kind, array $data): int {
        $id = $this->number($data['id'] ?? null, 1);
        if (isset($this->seenassignments[$kind][$id]) || ($this->manifest['assignments'][$kind][$id] ?? null) !== $data) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->seenassignments[$kind][$id] = true;
        return $id;
    }

    /**
     * Разрешает только штатное сопоставление Moodle-группы восстановленного курса.
     *
     * @param int $oldgroup Архивная группа.
     * @return int|null Группа этого курса с подтверждённым назначением Moodle.
     */
    private function mapped_group(int $oldgroup): ?int {
        global $DB;
        $group = (int) $this->get_mappingid('group', $oldgroup);
        return $group > 0 && $DB->record_exists('groups', ['id' => $group, 'courseid' => $this->get_courseid()]) ? $group : null;
    }

    /** @param array $data Историческая попытка сопоставленного пользователя. */
    protected function process_attempt(array $data): void {
        global $DB;
        $oldid = $this->number($data['id'] ?? null, 1);
        $this->finish_review_snapshot();
        if (isset($this->seenattempts[$oldid]) || ($this->manifest['attempts'][$oldid] ?? null) !== $data) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->seenattempts[$oldid] = true;
        $this->reviewattemptowner = $oldid;
        $joint = $this->joint_context($oldid, $data);
        if (!$this->history) {
            return;
        }
        $oldnode = $this->number($data['nodeid'] ?? null, 1);
        $nodeid = $this->require_mapping('smoothlingua_node', $oldnode);
        $this->historynodes[$oldnode] = true;
        $userid = $this->mapped_user($this->number($data['userid'] ?? null, 1));
        if ($userid === null) {
            $this->mark_skipped('smoothlingua_attempt', $oldid, $nodeid);
            return;
        }
        $attemptno = $this->number($data['attemptno'] ?? null, 1);
        $steps = $this->decode_text($data['steps'] ?? null);
        try {
            work::decode_steps($steps);
        } catch (UnexpectedValueException) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->unique('attempt-user-no', $nodeid . ':' . $userid . ':' . $attemptno);
        $attemptid = $this->insert_mapped('smoothlingua_attempt', $oldid, [
            'nodeid' => $nodeid,
            'userid' => $userid,
            'attemptno' => $attemptno,
            'iscomplete' => $this->flag($data['iscomplete'] ?? null),
            'ispeerreviewed' => 0,
            'isteacherreviewed' => 0,
            'reviewepoch' => 0,
            'reviewsnapshot' => $this->manifest['snapshots'][$oldid]['descriptor'] ?? null,
            'timecreated' => $this->number($data['timecreated'] ?? null),
            'timemodified' => $this->number($data['timemodified'] ?? null),
            'timesubmitted' => $this->optional_number($data['timesubmitted'] ?? null),
            'contentversion' => $this->optional_number($data['contentversion'] ?? null, 1),
            'steps' => $steps,
        ], $nodeid, !empty($this->manifest['snapshots'][$oldid]['files']));
        if ($joint !== null) {
            $DB->insert_record('smoothlingua_grpwork', ['attemptid' => $attemptid] + $joint, false);
        }
    }

    /** @var array<int,true> Повторно прочитанные попытки и части архива. */
    private array $seenattempts = [];
    private array $seenparts = [];
    /** @var array<int,true> Сверенные с описью ответы и значения. */
    private array $seenresponses = [];
    private array $seenresponsevalues = [];
    /** @var array<string,array<int,true>> Повторно прочитанные строки графа. */
    private array $seenreviews = [];
    /** @var int|null Исходный родитель текущего потока. */
    private ?int $reviewattemptowner = null;
    /** @var archive_parts|null Точные части текущего снимка. */
    private ?archive_parts $reviewparts = null;
    /** @var array<int,int> Исходные сопоставления речевых сдач по ID попытки. */
    private array $review_speaking_members = [];

    /** @param array $data Точная часть снимка второго прохода. */
    protected function process_attemptpart(array $data): void {
        global $DB;
        $id = $this->number($data['id'] ?? null, 1);
        $owner = $this->reviewattemptowner;
        if ($owner === null || isset($this->seenparts[$id])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->reviewparts ??= new archive_parts();
        $part = $this->reviewparts->append($owner, $data);
        if (($this->manifest['attemptparts'][$id] ?? null) !== hash('sha256', serialize([$owner, $part]))) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->seenparts[$id] = true;
        $attemptid = $this->history ? $this->local_mapping('smoothlingua_attempt', $owner) : 0;
        if ($attemptid > 0) {
            $DB->insert_record('smoothlingua_attemptpart', ['attemptid' => $attemptid] + $part, false);
        }
    }

    /** Сверяет полный снимок повторно, включая строки уже записанной целевой попытки. */
    private function finish_review_snapshot(): void {
        $owner = $this->reviewattemptowner;
        if ($owner === null) {
            return;
        }
        $expected = $this->manifest['snapshots'][$owner] ?? null;
        $this->reviewparts ??= new archive_parts();
        $actual = $this->reviewparts->finish($expected['descriptor'] ?? null);
        $attemptid = $this->history ? $this->local_mapping('smoothlingua_attempt', $owner) : 0;
        if ($actual !== null) {
            $samefiles = $actual + ['userid' => $expected['userid'], 'descriptor' => $expected['descriptor']];
            if ($samefiles !== $expected
                    || ($attemptid > 0 && review_snapshot::manifest($attemptid) !== $actual)) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
        }
        $this->reviewattemptowner = null;
    }

    /** @param array $data Проверенная версия. */
    protected function process_reviewwork(array $data): void {
        $this->check_review_row('reviewwork', $data);
        $this->historynodes[$this->number($data['nodeid'], 1)] = true;
    }

    /** @param array $data Проверенная связь. */
    protected function process_reviewattempt(array $data): void {
        $this->check_review_row('reviewattempt', $data);
    }

    /** @param array $data Проверенная позиция или отзыв. */
    protected function process_reviewdecision(array $data): void {
        $this->check_review_row('reviewdecision', $data);
    }

    /**
     * Сверяет строку по описи до применения какой-либо записи проверки.
     *
     * @param string $kind Семейство строк.
     * @param array $row Строка второго прохода.
     */
    private function check_review_row(string $kind, array $row): void {
        $id = $this->number($row['id'] ?? null, 1);
        if (isset($this->seenreviews[$kind][$id]) || ($this->manifest['reviews'][$kind][$id] ?? null) !== $row) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->seenreviews[$kind][$id] = true;
    }

    /** Проверяет фактические целевые источники до записи восстановленных версий. */
    private function check_mapped_review_sources(): void {
        if (!$this->history) {
            return;
        }
        foreach ($this->manifest['reviewapplicability'] as $oldid => $expected) {
            $attemptid = $this->local_mapping('smoothlingua_attempt', $oldid);
            if ($attemptid === 0) {
                continue;
            }
            $speech = $this->review_speaking_members[$oldid] ?? null;
            if ($speech !== null) {
                $this->check_mapped_review_speech($speech, $attemptid);
                continue;
            }
            $sourceid = $this->manifest['snapshots'][$oldid]['owner']['sourceid'];
            if (review_archive::ordinary_applicability($attemptid, $this->lessonid, $sourceid) !== $expected) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
        }
    }

    /**
     * Проверяет точную сопоставленную речевую границу принятого члена версии.
     *
     * @param int $oldspeech Исходное речевое доказательство.
     * @param int $attemptid Сопоставленная попытка.
     */
    private function check_mapped_review_speech(int $oldspeech, int $attemptid): void {
        global $DB;
        $id = $this->local_mapping('smoothlingua_spwork', $oldspeech);
        if ($id === 0) {
            // Отсутствие этого доказательства заставляет пропустить всю соответствующую версию.
            return;
        }
        $source = $this->manifest['speaking']['works'][$oldspeech];
        $oldchat = (int) $source['chatid'];
        $chat = $this->require_mapping('smoothlingua_spchat', $oldchat);
        $fields = $this->mapped_work($source, $oldchat, $attemptid, $chat);
        $saved = $DB->get_record('smoothlingua_spwork', ['id' => $id], '*', MUST_EXIST);
        foreach ($fields as $field => $value) {
            if (($saved->$field === null ? null : (int) $saved->$field) !== $value) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
        }
        $proof = $DB->get_record('smoothlingua_spmsg', ['id' => $fields['proofmessageid']], 'id,kind', MUST_EXIST);
        if (!in_array($proof->kind, ['text', 'voice'], true)
                || ($proof->kind === 'voice' && !$DB->record_exists('smoothlingua_spvoice', ['messageid' => $proof->id]))) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
    }

    /**
     * Копирует точные версии под блокировками Restore и сохраняет потерю доказательства.
     *
     * @return array<int,list<string>> Работы с потерей засчитанных либо ожидающих позиций.
     */
    private function restore_reviews(): array {
        if (!$this->history) {
            return [];
        }
        $works = $this->manifest['reviews']['reviewwork'];
        ksort($works, SORT_NUMERIC);
        $links = $decisions = [];
        foreach ($this->manifest['reviews']['reviewattempt'] as $id => $link) {
            $links[(int) $link['workid']][$id] = $link;
        }
        foreach ($this->manifest['reviews']['reviewdecision'] as $id => $decision) {
            $decisions[(int) $decision['workid']][$id] = $decision;
        }
        $latest = $this->latest_personal_attempts();
        $courseid = (int) $this->get_courseid();
        $epoch = course_settings::epoch($courseid);
        $invalid = [];
        foreach ($works as $oldid => $work) {
            $mapped = $this->map_review_work($work, $links[$oldid], $latest, $epoch);
            if ($mapped === null) {
                continue;
            }
            $id = $this->insert_mapped('smoothlingua_reviewwork', $oldid, $mapped, $mapped['nodeid']);
            $this->restore_review_links($id, $links[$oldid]);
            $lost = $this->restore_review_decisions($id, $mapped, $decisions[$oldid] ?? []);
            if ($lost !== null) {
                $invalid[$id] = $lost;
            }
        }
        return $invalid;
    }

    /**
     * Выбирает последние принятые исходные личные попытки по области, независимо от сопоставлений.
     *
     * @return array<string,array{int,int}> Номер и исходный ID последней попытки.
     */
    private function latest_personal_attempts(): array {
        $latest = [];
        foreach ($this->manifest['attempts'] as $id => $attempt) {
            if ($attempt['timesubmitted'] === null || $attempt['assignmentid'] !== null) {
                continue;
            }
            $key = $attempt['nodeid'] . ':' . $attempt['userid'];
            $candidate = [(int) $attempt['attemptno'], (int) $id];
            if (!isset($latest[$key]) || $candidate > $latest[$key]) {
                $latest[$key] = $candidate;
            }
        }
        return $latest;
    }

    /**
     * Применяет только допустимые связи и вычисляет новые ключи и поколение версии.
     *
     * @param array $work Исходная работа.
     * @param array $links Точные связанные попытки.
     * @param array $latest Последние личные попытки по области.
     * @param int $epoch Поколение действующих режимов целевого курса.
     * @return array|null Поля новой работы при наличии всех обязательных сопоставлений.
     */
    private function map_review_work(array $work, array $links, array $latest, int $epoch): ?array {
        global $DB;
        $attemptids = $this->map_review_members($links);
        if ($attemptids === []) {
            return null;
        }
        $courseid = (int) $this->get_courseid();
        $cmid = (int) $this->task->get_moduleid();
        $nodeid = $this->require_mapping('smoothlingua_node', (int) $work['nodeid']);
        $first = reset($links);
        $attempt = $this->manifest['attempts'][$first['attemptid']];
        $cycle = $work['sourcekind'] === 'cycle';
        $oldassignment = $work['assignmentid'] ?? $attempt['assignmentid'];
        $assignment = $oldassignment === null ? null : $this->local_mapping('smoothlingua_grpassign', (int) $oldassignment);
        if ($oldassignment !== null && ($assignment === 0 || ($cycle && isset($this->incompleteassignments[$oldassignment])))) {
            return null;
        }
        $author = $cycle ? null : $this->mapped_user((int) $attempt['userid']);
        $pass = $cycle || $attempt['passno'] === null ? null : (int) $attempt['passno'];
        $scope = review_identity::scopekey($courseid, $cmid, $nodeid, $assignment, $author, $pass);
        $stored = course_settings::stored_epoch($courseid);
        $workepoch = (int) $work['reviewepoch'];
        $admissible = $assignment === null && $epoch > 0 && $workepoch === $this->manifest['reviewepoch']
            && $workepoch === (int) $attempt['reviewepoch'] && !in_array($work['state'], ['closed', 'superseded'], true)
            && ($latest[$attempt['nodeid'] . ':' . $attempt['userid']][1] ?? 0) === (int) $first['attemptid'];
        if ($admissible) {
            $DB->set_field('smoothlingua_attempt', 'reviewepoch', $epoch, ['id' => reset($attemptids)]);
        } else if (in_array($work['state'], ['open', 'blocked'], true)) {
            self::close_restored_review($work, $assignment === null ? 'review_disabled' : 'assignment_reassigned');
        }
        unset($work['id']);
        return array_replace($work, [
            'courseid' => $courseid, 'cmid' => $cmid, 'nodeid' => $nodeid, 'assignmentid' => $cycle ? $assignment : null,
            'scopekey' => $scope, 'sourcekey' => review_identity::sourcekey($scope, $attemptids), 'reviewepoch' => $stored,
        ]);
    }

    /**
     * Требует все попытки и все их существенные речевые доказательства.
     *
     * @param array $links Связи версии.
     * @return list<int> Отображённые попытки, либо пустой список при потере входа.
     */
    private function map_review_members(array $links): array {
        $mapped = [];
        foreach ($links as $link) {
            $oldid = (int) $link['attemptid'];
            $attemptid = $this->local_mapping('smoothlingua_attempt', $oldid);
            if ($attemptid === 0) {
                return [];
            }
            if (isset($this->review_speaking_members[$oldid])
                    && $this->local_mapping('smoothlingua_spwork', $this->review_speaking_members[$oldid]) === 0) {
                return [];
            }
            $mapped[] = $attemptid;
        }
        return $mapped;
    }

    /**
     * Закрывает неподходящий восстановленный маршрут, сохраняя факты завершения.
     *
     * @param array $work Исходные поля работы.
     * @param string $reason Причина закрытия.
     */
    private static function close_restored_review(array &$work, string $reason): void {
        $work['state'] = 'closed';
        $work['reason'] = $reason;
        foreach (['peer', 'teacher'] as $kind) {
            if (in_array($work[$kind . 'state'], ['pending', 'waiting', 'unavailable'], true)) {
                $work[$kind . 'state'] = 'cancelled';
                $work[$kind . 'reason'] = $reason;
            }
        }
    }

    /**
     * Записывает связи с новым набором ID, сохраняя точное происхождение отметок.
     *
     * @param int $workid Новая версия.
     * @param array $links Связи исходной версии.
     */
    private function restore_review_links(int $workid, array $links): void {
        foreach ($links as $id => $link) {
            $attemptid = $this->require_mapping('smoothlingua_attempt', (int) $link['attemptid']);
            unset($link['id']);
            $this->insert_mapped('smoothlingua_reviewattempt', $id,
                array_replace($link, ['workid' => $workid, 'attemptid' => $attemptid]), $workid);
        }
    }

    /**
     * Сохраняет только сопоставленных участников и создаёт ключи для ожидающих позиций.
     *
     * @param int $workid Новая версия.
     * @param array $work Поля версии.
     * @param array $decisions Исходные позиции.
     * @return list<string>|null Утраченные стадии или null без утраты.
     */
    private function restore_review_decisions(int $workid, array $work, array $decisions): ?array {
        $lost = null;
        foreach ($decisions as $id => $decision) {
            $kind = $decision['kind'];
            $recipient = $kind === 'teacher' ? 0 : $this->mapped_user((int) $decision['recipientid']);
            $reviewer = $this->mapped_user($this->optional_number($decision['reviewerid'], 1));
            if ($recipient === null || ($decision['reviewerid'] !== null && $reviewer === null)) {
                $lost ??= [];
                if ((int) $decision['counted'] === 1) {
                    $lost[$kind] = $kind;
                }
                continue;
            }
            $pending = $decision['state'] === 'pending';
            $closed = $pending && !in_array($work['state'], ['open', 'blocked'], true);
            unset($decision['id'], $decision['peerrecipientid']);
            $this->insert_mapped('smoothlingua_reviewdecision', $id, array_replace($decision, [
                'workid' => $workid, 'recipientid' => $recipient, 'reviewerid' => $reviewer,
                'comment' => archive_parts::decode($decision['comment']),
                'state' => $closed ? 'removed' : $decision['state'],
                'queuekey' => $pending && !$closed ? bin2hex(random_bytes(32)) : null,
            ]), $workid);
        }
        return $lost === null ? null : array_values($lost);
    }

    /**
     * Сверяет доказанную связь до вставки попытки, включая попытки без подходящего пользователя.
     *
     * @param int $id Архивная попытка.
     * @param array $data Строка попытки второго прохода.
     * @return array|null Совместный контекст для вставки.
     */
    private function joint_context(int $id, array $data): ?array {
        $kind = $data['workkind'] ?? null;
        if ($kind === 'personal') {
            if (($data['assignmentid'] ?? null) !== null || ($data['passno'] ?? null) !== null
                    || isset($this->manifest['jointattempts'][$id])) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            return null;
        }
        if ($kind !== 'joint' || isset($this->seenjointattempts[$id]) || ($this->manifest['jointattempts'][$id] ?? null) !== $data) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->seenjointattempts[$id] = true;
        if (!$this->history) {
            return null;
        }
        return [
            'assignmentid' => $this->require_mapping('smoothlingua_grpassign', $this->number($data['assignmentid'] ?? null, 1)),
            'passno' => $this->number($data['passno'] ?? null, 1),
        ];
    }

    /** @param array $data Исторический ответ на ноду того же урока. */
    protected function process_response(array $data): void {
        $this->check_response_row('responses', $data, $this->seenresponses);
        if (!$this->history) {
            return;
        }
        $oldid = $this->number($data['id'] ?? null, 1);
        $attemptid = $this->local_mapping('smoothlingua_attempt', $this->number($data['attemptid'] ?? null, 1));
        $oldnode = $this->number($data['nodeid'] ?? null, 1);
        $nodeid = $this->require_mapping('smoothlingua_node', $oldnode);
        $this->historynodes[$oldnode] = true;
        if ($attemptid === 0) {
            $this->mark_skipped('smoothlingua_response', $oldid, null);
            return;
        }
        $correct = $this->optional_number($data['correctunits'] ?? null);
        $total = $this->optional_number($data['totalunits'] ?? null);
        if ($correct !== null && $total !== null && $correct > $total) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $feedback = $this->decode_text($data['feedback'] ?? null);
        try {
            work::decode_feedback($feedback);
        } catch (UnexpectedValueException) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->unique('response-node', $attemptid . ':' . $nodeid);
        $this->insert_mapped('smoothlingua_response', $oldid, [
            'attemptid' => $attemptid,
            'nodeid' => $nodeid,
            'inputkind' => $this->plain_text($data['inputkind'] ?? null, 24),
            'correctunits' => $correct,
            'totalunits' => $total,
            'timechecked' => $this->optional_number($data['timechecked'] ?? null),
            'timecreated' => $this->number($data['timecreated'] ?? null),
            'timemodified' => $this->number($data['timemodified'] ?? null),
            'feedback' => $feedback,
        ], $attemptid);
    }

    /** @param array $data Историческое значение ранее сопоставленного ответа. */
    protected function process_responsevalue(array $data): void {
        $this->check_response_row('responsevalues', $data, $this->seenresponsevalues);
        if (!$this->history) {
            return;
        }
        $oldid = $this->number($data['id'] ?? null, 1);
        $responseid = $this->local_mapping('smoothlingua_response', $this->number($data['responseid'] ?? null, 1));
        if ($responseid === 0) {
            $this->mark_skipped('smoothlingua_responsevalue', $oldid, null);
            return;
        }
        $sort = $this->number($data['sortindex'] ?? null);
        $this->unique('responsevalue-sort', $responseid . ':' . $sort);
        $this->insert_mapped('smoothlingua_responsevalue', $oldid, [
            'responseid' => $responseid,
            'sortindex' => $sort,
            'inputindex' => $this->number($data['inputindex'] ?? null),
            'choiceindex' => $this->optional_number($data['choiceindex'] ?? null),
            'placeindex' => $this->optional_number($data['placeindex'] ?? null),
            'textvalue' => $this->stored_text($data['textvalue'] ?? null, true),
            'textformat' => $this->optional_number($data['textformat'] ?? null),
            'itemlabel' => $this->stored_text($data['itemlabel'] ?? null, true),
            'choicelabel' => $this->stored_text($data['choicelabel'] ?? null, true),
            'iscorrect' => $this->optional_flag($data['iscorrect'] ?? null),
        ], $responseid);
    }

    /**
     * Повторно связывает каждую строку сохранённого ответа с той же описью.
     *
     * @param string $kind Семейство строк.
     * @param array $data Поля строки второго прохода.
     * @param array<int,true> $seen Уже сверенные исходные ID.
     */
    private function check_response_row(string $kind, array $data, array &$seen): void {
        $id = $this->number($data['id'] ?? null, 1);
        if (isset($seen[$id]) || ($this->manifest[$kind][$id] ?? null) !== review_archive::row_digest($data)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $seen[$id] = true;
    }

    /** Публикует граф только после проверки всех владельцев и доставленных файлов. */
    protected function after_execute() {
        global $DB;

        $this->finish_review_snapshot();
        $this->check_complete_graph();
        $this->restore_speaking_publication();
        $this->restore_course_metadata();
        $this->check_mapped_review_sources();
        $invalidated = $this->restore_reviews();
        $this->restore_files();
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $this->contentid, ['id' => $this->lessonid]);
        $cmid = (int) $this->task->get_moduleid();
        $submitted = [];
        foreach ($this->localids['smoothlingua_attempt'] ?? [] as $oldid => $attemptid) {
            if ($attemptid > 0 && (int) $this->manifest['attempts'][$oldid]['timesubmitted'] > 0) {
                $submitted[] = $attemptid;
            }
        }
        $batches = array_chunk($submitted, 64);
        // Действующие маршруты читают уже спроецированные отметки и установленную целевую публикацию.
        foreach ($batches as $ids) {
            intake::reproject_fenced($cmid, $ids, 'reviewer_unmapped');
        }
        foreach ($invalidated as $id => $kinds) {
            intake::invalidate_fenced($id, $kinds, 'reviewer_unmapped');
        }
        if ($invalidated !== []) {
            // После точного снятия доказательств проверяем зависимые отметки итогового графа.
            foreach ($batches as $ids) {
                intake::reproject_fenced($cmid, $ids, 'reviewer_unmapped');
            }
        }
        reconcile_reviews::queue((int) $this->get_courseid(), $cmid, null);
    }

    /** Проверяет завершённость дерева и точный новый нативный владелец. */
    private function check_complete_graph(): void {
        global $DB;

        if ($this->instance === null || $this->lessonid === 0 || $this->contentid === 0
                || array_diff_key($this->manifest['nodes'], $this->currentnodes) !== []
                || array_diff_key($this->manifest['media'], $this->localids['smoothlingua_asset'] ?? []) !== []
                || !$DB->record_exists('course_modules', [
                    'id' => $this->task->get_moduleid(),
                    'course' => $this->get_courseid(),
                    'instance' => $this->task->get_activityid(),
                ]) || !$DB->record_exists('context', [
                    'id' => $this->task->get_contextid(),
                    'contextlevel' => CONTEXT_MODULE,
                    'instanceid' => $this->task->get_moduleid(),
                ])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        foreach ($this->manifest['reviews'] as $kind => $expected) {
            if (array_diff_key($expected, $this->seenreviews[$kind] ?? []) !== []) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
        }
        if (array_diff_key($this->manifest['attempts'], $this->seenattempts) !== []
                || array_diff_key($this->manifest['attemptparts'], $this->seenparts) !== []
                || array_diff_key($this->manifest['responses'], $this->seenresponses) !== []
                || array_diff_key($this->manifest['responsevalues'], $this->seenresponsevalues) !== []) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $nodes = $this->localids['smoothlingua_node'] ?? [];
        foreach ($this->manifest['assignments'] as $kind => $expected) {
            if (array_diff_key($expected, $this->seenassignments[$kind] ?? []) !== []) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
        }
        foreach ($this->manifest['speaking'] as $kind => $expected) {
            if (array_diff_key($expected, $this->seenspeaking[$kind] ?? []) !== []) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
        }
        if (array_diff_key($this->manifest['jointattempts'], $this->seenjointattempts) !== []
                || ($this->history && array_diff_key($nodes, $this->currentnodes, $this->historynodes) !== [])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
    }

    /**
     * Записывает одну строку плагина с уникальным исходным ID в этом restoreid.
     *
     * @param string $name Таблица и штатное имя маппинга.
     * @param int $oldid Архивный ID.
     * @param array $fields Проверенные поля с новыми владельцами.
     * @param int|null $parentid Подтверждённый новый владелец.
     * @param bool $files Используется ли маппинг штатным Restore File API.
     * @return int Новый ID.
     */
    private function insert_mapped(string $name, int $oldid, array $fields, ?int $parentid = null, bool $files = false): int {
        global $DB;

        $this->unmapped($name, $oldid);
        $newid = (int) $DB->insert_record($name, $fields);
        $this->localids[$name][$oldid] = $newid;
        $this->set_mapping($name, $oldid, $newid, $files, null, $files ? null : $parentid);
        return $newid;
    }

    /** @var array<string,array<int,true>> Строки речи, повторно прочитанные при применении описи. */
    private array $seenspeaking = [];
    /** @var array<int,list<array{int,int}>> Сохранившиеся сообщения по исходным чатам и порядку. */
    private array $mappedmessages = [];
    /** @var array<int,true> Исходные назначения с неполным отображением участников. */
    private array $incompleteassignments = [];

    /** @param array $data Исходный чат после сопоставления нод и назначений. */
    protected function process_spchat(array $data): void {
        $oldid = $this->check_speaking_row('chats', $data['id'] ?? null, $data);
        if (!$this->history) {
            return;
        }
        $oldnode = $this->number($data['nodeid'] ?? null, 1);
        $nodeid = $this->require_mapping('smoothlingua_node', $oldnode);
        $this->historynodes[$oldnode] = true;
        $owner = $this->number($data['ownerid'] ?? null, 1);
        $type = $data['ownertype'];
        $ownerid = $type === 'individual' ? $this->mapped_user($owner) : $this->require_mapping('smoothlingua_grpassign', $owner);
        if ($ownerid === null) {
            $this->mark_skipped('smoothlingua_spchat', $oldid, $nodeid);
            return;
        }
        $this->unique('speaking-chat-owner', $nodeid . ':' . $type . ':' . $ownerid);
        $this->insert_mapped('smoothlingua_spchat', $oldid, [
            'nodeid' => $nodeid, 'ownertype' => $type, 'ownerid' => $ownerid,
            'timecreated' => $this->number($data['timecreated'] ?? null),
        ], $nodeid);
    }

    /** @param array $data Сообщение из проверенного XML. */
    protected function process_spmessage(array $data): void {
        $body = $this->decode_text($data['body'] ?? null);
        $nick = $this->decode_text($data['authornick'] ?? null);
        $message = speaking_history::message(array_replace($data, ['body' => $body, 'authornick' => $nick]), 'restoreinvalidarchive');
        $oldid = $this->number($data['id'] ?? null, 1);
        $this->check_speaking_row('messages', $oldid, ['id' => $oldid] + $message);
        if (!$this->history) {
            return;
        }
        $oldchat = $message['chatid'];
        $chatid = $this->local_mapping('smoothlingua_spchat', $oldchat);
        $author = $this->mapped_user($message['userid']);
        if ($chatid === 0 || ($message['userid'] !== null && $author === null)) {
            $this->mark_skipped('smoothlingua_spmsg', $oldid, $chatid ?: null);
            return;
        }
        $operation = $author === null
            ? 'roles:' . $message['passno']
            : 'user:' . $author . ':' . substr($message['operationkey'], -32);
        if ($message['snapshot'] !== null) {
            $body = $this->map_role_snapshot($message['snapshot'], $oldchat, $message['passno']);
        } else {
            $this->check_speaking_author($oldchat, $author, $message['passno']);
        }
        $this->unique('speaking-message-operation', $chatid . ':' . $operation);
        $id = $this->insert_mapped('smoothlingua_spmsg', $oldid, [
            'chatid' => $chatid, 'userid' => $author, 'kind' => $message['kind'], 'body' => $body,
            'authornick' => $nick, 'passno' => $message['passno'], 'systemkind' => $message['systemkind'],
            'operationkey' => $operation, 'timecreated' => $message['timecreated'],
        ], $chatid);
        $this->mappedmessages[$oldchat][] = [$oldid, $id];
    }

    /** Подтверждает нового автора того же личного чата либо прохода назначения. */
    private function check_speaking_author(int $oldchat, int $user, ?int $pass): void {
        global $DB;

        $chat = $this->manifest['speaking']['chats'][$oldchat];
        $owner = $this->number($chat['ownerid'] ?? null, 1);
        if ($chat['ownertype'] === 'individual') {
            if ($this->mapped_user($owner) !== $user || $pass !== null) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            return;
        }
        $assignment = $this->require_mapping('smoothlingua_grpassign', $owner);
        if ($pass === null || !$DB->record_exists('smoothlingua_grppass', [
                'assignmentid' => $assignment, 'passno' => $pass, 'userid' => $user,
            ])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
    }

    /** Сопоставляет снимок, сохраняя позицию и исходную подпись ветви. */
    private function map_role_snapshot(array $snapshot, int $oldchat, int $pass): string {
        $mapped = [];
        foreach ($snapshot['roles'] as $role) {
            $branch = $role['branchnodeid'];
            if ($branch !== null) {
                $this->historynodes[$branch] = true;
                $role['branchnodeid'] = isset($this->localids['smoothlingua_node'][$branch])
                    ? $this->require_mapping('smoothlingua_node', $branch) : null;
            }
            $user = $this->mapped_user($role['userid']);
            if ($user !== null) {
                $this->check_speaking_author($oldchat, $user, $pass);
                $role['userid'] = $user;
                $mapped[] = $role;
            }
        }
        try {
            return roles::encode(['mode' => $snapshot['mode'], 'roles' => $mapped]);
        } catch (UnexpectedValueException) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
    }

    /** @param array $data Голосовая строка; проверка контейнера закончилась до блокировок. */
    protected function process_spvoice(array $data): void {
        global $DB;

        $metadata = voice_record::metadata($data, 'restoreinvalidarchive');
        $oldid = $this->check_speaking_row('voices', $data['id'] ?? null, $metadata);
        if (!$this->history) {
            return;
        }
        $messageid = $this->local_mapping('smoothlingua_spmsg', $metadata['messageid']);
        if ($messageid === 0) {
            $this->mark_skipped('smoothlingua_spvoice', $oldid, null);
            return;
        }
        if (!$DB->record_exists('smoothlingua_spmsg', ['id' => $messageid, 'kind' => 'voice'])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $payload = voice_record::decode($data['payload'] ?? null, $metadata);
        $metadata['messageid'] = $messageid;
        $this->insert_mapped('smoothlingua_spvoice', $oldid, $metadata + ['payload' => $payload], $messageid);
    }

    /** @param array $data Исходные границы принятой попытки или черновика. */
    protected function process_spwork(array $data): void {
        $oldid = $this->check_speaking_row('works', $data['id'] ?? null, $data);
        if (!$this->history) {
            return;
        }
        $oldchat = $this->number($data['chatid'] ?? null, 1);
        $attempt = $this->local_mapping('smoothlingua_attempt', $this->number($data['attemptid'] ?? null, 1));
        if ($attempt === 0) {
            $this->mark_skipped('smoothlingua_spwork', $oldid, null);
            return;
        }
        $chat = $this->require_mapping('smoothlingua_spchat', $oldchat);
        $fields = $this->mapped_work($data, $oldchat, $attempt, $chat);
        $this->insert_mapped('smoothlingua_spwork', $oldid, $fields, $chat);
    }

    /** Переносит срезы в том же чате, сохраняя точное собственное доказательство. */
    private function mapped_work(array $data, int $oldchat, int $attempt, int $chat): array {
        global $DB;

        $work = $DB->get_record('smoothlingua_attempt', ['id' => $attempt], 'id,nodeid,userid,iscomplete', MUST_EXIST);
        $conversation = $DB->get_record('smoothlingua_spchat', ['id' => $chat], 'id,nodeid,ownerid,ownertype', MUST_EXIST);
        $joint = $DB->get_record('smoothlingua_grpwork', ['attemptid' => $attempt], 'id,assignmentid,passno');
        if ((int) $conversation->nodeid !== (int) $work->nodeid
                || ($conversation->ownertype === 'joint' && ($joint === false || (int) $joint->assignmentid !== (int) $conversation->ownerid))
                || ($conversation->ownertype === 'individual' && ($joint !== false || (int) $conversation->ownerid !== (int) $work->userid))) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $after = $this->mapped_boundary($oldchat, $this->optional_number($data['aftermessageid'] ?? null, 1));
        $through = $this->mapped_boundary($oldchat, $this->optional_number($data['throughmessageid'] ?? null, 1));
        $oldproof = $this->optional_number($data['proofmessageid'] ?? null, 1);
        $proof = $oldproof === null ? null : $this->require_mapping('smoothlingua_spmsg', $oldproof);
        if ($proof !== null && ($through === null || $proof > $through || ($after !== null && $after >= $proof)
                || !$DB->record_exists('smoothlingua_spmsg', [
                    'id' => $proof, 'chatid' => $chat, 'userid' => $work->userid, 'passno' => $joint->passno ?? null,
                ]))) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return [
            'attemptid' => $attempt, 'chatid' => $chat, 'aftermessageid' => $after,
            'throughmessageid' => $through, 'proofmessageid' => $proof,
        ];
    }

    /** Находит последний доступный ID, не выходя за доказанный исходный срез. */
    private function mapped_boundary(int $oldchat, ?int $boundary): ?int {
        if ($boundary === null) {
            return null;
        }
        if (($this->manifest['speaking']['messages'][$boundary]['chatid'] ?? null) !== $oldchat) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $messages = $this->mappedmessages[$oldchat] ?? [];
        $low = 0;
        $high = count($messages);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($messages[$middle][0] <= $boundary) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        return $low === 0 ? null : $messages[$low - 1][1];
    }

    /** Сверяет очередную строку с описью и исключает повтор при применении архива. */
    private function check_speaking_row(string $kind, mixed $id, array $data): int {
        $id = $this->number($id, 1);
        if (isset($this->seenspeaking[$kind][$id]) || ($this->manifest['speaking'][$kind][$id] ?? null) !== $data) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->seenspeaking[$kind][$id] = true;
        return $id;
    }

    /** Применяет сохранённый общий предел только к подтверждённому полному составу. */
    private function restore_speaking_publication(): void {
        global $DB;

        if (!$this->history) {
            return;
        }
        foreach ($this->manifest['speaking']['chats'] as $oldchat => $row) {
            $boundary = $this->optional_number($row['publishedthroughid'] ?? null, 1);
            if ($boundary === null || isset($this->incompleteassignments[$row['ownerid']])) {
                continue;
            }
            $chatid = $this->require_mapping('smoothlingua_spchat', $oldchat);
            $mapped = $this->mapped_boundary($oldchat, $boundary);
            if ($mapped !== null) {
                $DB->set_field('smoothlingua_spchat', 'publishedthroughid', $mapped, ['id' => $chatid]);
            }
        }
    }

    /**
     * Запоминает отсутствие целевой строки отдельно от неизвестного архивного ID.
     *
     * @param string $name Семейство строк.
     * @param int $oldid Архивный ID.
     * @param int|null $parentid Подтверждённый новый владелец, если он создан.
     */
    private function mark_skipped(string $name, int $oldid, ?int $parentid): void {
        $this->unmapped($name, $oldid);
        $this->localids[$name][$oldid] = 0;
        $this->set_mapping($name, $oldid, 0, false, null, $parentid);
    }

    /**
     * Исключает повторное использование исходного ID до записи.
     *
     * @param string $name Семейство строк.
     * @param int $oldid Архивный ID.
     */
    private function unmapped(string $name, int $oldid): void {
        if (isset($this->localids[$name][$oldid]) || $this->get_mapping($name, $oldid)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
    }

    /**
     * Разрешает только собственный исходный FK и подтверждает его штатную запись.
     *
     * @param string $name Семейство строк.
     * @param int $oldid Архивный ID.
     * @return int Новый ID или 0 для известного пропуска.
     */
    private function local_mapping(string $name, int $oldid): int {
        $local = $this->localids[$name][$oldid] ?? null;
        $mapped = $this->get_mappingid($name, $oldid);
        if ($local === null || $mapped === false || (int) $mapped !== $local) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $local;
    }

    /**
     * Разрешает существующую запись этого урока, обязательную для дочерней строки.
     *
     * @param string $name Семейство строк.
     * @param int $oldid Архивный ID.
     * @return int Новый ID существующей строки.
     */
    private function require_mapping(string $name, int $oldid): int {
        $newid = $this->local_mapping($name, $oldid);
        if ($newid === 0) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $newid;
    }

    /**
     * Проверяет уникальность значения в области соответствующего XMLDB ключа.
     *
     * @param string $family Имя ключа.
     * @param string $key Значения его полей.
     */
    private function unique(string $family, string $key): void {
        if (isset($this->uniques[$family][$key])) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $this->uniques[$family][$key] = true;
    }

    /**
     * Читает действительного пользователя исключительно по native user mapping.
     *
     * @param int|null $oldid Архивный ID пользователя.
     * @return int|null Сопоставленный пользователь или отсутствие допустимой цели.
     */
    private function mapped_user(?int $oldid): ?int {
        global $DB;

        if ($oldid === null) {
            return null;
        }
        if (!array_key_exists($oldid, $this->users)) {
            $newid = (int) $this->get_mappingid('user', $oldid);
            $this->users[$oldid] = $newid > 0 && !isguestuser($newid)
                && $DB->record_exists('user', ['id' => $newid, 'deleted' => 0]) ? $newid : null;
        }
        return $this->users[$oldid];
    }

    /**
     * Читает точный исходный ID страницы или ноды и сверяет его независимый ключ.
     *
     * @param array $data Поля архивной строки.
     * @param bool $nonempty Обязателен ли непустой доменный ID.
     * @return array{string,string} Хранимый ID и SHA-256 исходных байтов.
     */
    private function source_identity(array $data, bool $nonempty = false): array {
        $stored = $this->stored_text($data['sourceid'] ?? null);
        $source = text_storage::decode($stored);
        $key = hash('sha256', $source);
        if ($key !== ($data['sourcekey'] ?? null) || ($nonempty && $source === '')) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return [$stored, $key];
    }

    /**
     * Декодирует канонические байты XML, сохраняя различие пустой строки и NULL.
     *
     * @param mixed $encoded Значение собственного поля XML.
     * @return string|null Исходные хранимые байты.
     */
    private function decode_text(mixed $encoded): ?string {
        if ($encoded === null) {
            return null;
        }
        if (!is_string($encoded) || !str_starts_with($encoded, 'b64:')) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $bytes = base64_decode(substr($encoded, 4), true);
        if ($bytes === false || 'b64:' . base64_encode($bytes) !== $encoded) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $bytes;
    }

    /**
     * Проверяет каноническое хранилище text, сохраняя его точную форму для DML.
     *
     * @param string|null $encoded Архивное значение в собственной кодировке XML.
     * @param bool $nullable Разрешён ли NULL этому полю.
     * @return string|null Каноническая хранимая форма.
     */
    private function stored_text(?string $encoded, bool $nullable = false): ?string {
        $stored = $this->decode_text($encoded);
        if ($stored === null && !$nullable) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        if ($stored !== null) {
            $this->check_stored_text($stored);
        }
        return $stored;
    }

    /** @param string $stored Хранимая форма обязательного текстового значения. */
    private function check_stored_text(string $stored): void {
        try {
            $value = text_storage::decode($stored);
        } catch (UnexpectedValueException) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        if (!mb_check_encoding($value, 'UTF-8') || text_storage::encode($value) !== $stored) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет обязательную строку, которую DML хранит без текстового кодека.
     *
     * @param mixed $value Архивное значение.
     * @param int|null $maxchars Максимальное число символов XMLDB при наличии.
     * @return string Проверенное значение.
     */
    private function plain_text(mixed $value, ?int $maxchars = null): string {
        if (!is_string($value) || $value === '' || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")
                || ($maxchars !== null && mb_strlen($value, 'UTF-8') > $maxchars)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $value;
    }

    /**
     * Проверяет непереполняемое натуральное десятичное значение.
     *
     * @param mixed $value Исходная лексема XML.
     * @param int $minimum Нижняя граница.
     * @return int Проверенное значение.
     */
    private function number(mixed $value, int $minimum = 0): int {
        if (is_string($value) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) === 1) {
            $value = filter_var($value, FILTER_VALIDATE_INT);
        }
        if (!is_int($value) || $value < $minimum) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $value;
    }

    /**
     * Сохраняет NULL в необязательном числовом поле.
     *
     * @param mixed $value Исходная лексема XML или NULL.
     * @param int $minimum Нижняя граница ненулевого поля.
     * @return int|null Проверенное значение.
     */
    private function optional_number(mixed $value, int $minimum = 0): ?int {
        return $value === null ? null : $this->number($value, $minimum);
    }

    /**
     * Проверяет закрытое перечисление XML.
     *
     * @param mixed $value Исходная лексема XML.
     * @param list<string> $options Поддерживаемые значения.
     * @return string Подтверждённое значение.
     */
    private function choice(mixed $value, array $options): string {
        if (!in_array($value, $options, true)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        return $value;
    }

    /**
     * Читает обязательный флаг XMLDB.
     *
     * @param mixed $value Исходная лексема XML.
     * @return int Ноль или единица.
     */
    private function flag(mixed $value): int {
        return (int) $this->choice($value, ['0', '1']);
    }

    /**
     * Читает необязательный флаг XMLDB.
     *
     * @param mixed $value Исходная лексема XML или NULL.
     * @return int|null Ноль, единица или отсутствие значения.
     */
    private function optional_flag(mixed $value): ?int {
        return $value === null ? null : $this->flag($value);
    }

    /** Доставляет проверенные строки и сверяет точный результат File API перед публикацией. */
    private function restore_files(): void {
        $targets = $this->file_targets();
        $fs = get_file_storage();
        $contextid = (int) $this->task->get_contextid();
        $started = time();
        if ($this->manifest['restore_aliases']) {
            $this->add_related_files('mod_smoothlingua', 'intro', null);
            $this->add_related_files('mod_smoothlingua', 'lessonasset', 'smoothlingua_asset');
            if ($this->history) {
                $this->add_related_files('mod_smoothlingua', 'attemptasset', 'smoothlingua_attempt');
            }
        } else {
            $this->restore_directories($fs, $targets, $contextid);
        }
        $finished = time();
        $stored = $fs->get_area_files($contextid, 'mod_smoothlingua', ['intro', 'lessonasset', 'attemptasset']);
        $bykey = [];
        foreach ($stored as $file) {
            $key = $this->file_key($file->get_filearea(), (int) $file->get_itemid(), $file->get_filepath(), $file->get_filename());
            $bykey[$key] = $file;
        }
        $this->verify_file_targets($targets, $bykey, $started, $finished);
        $this->correct_media_mimetypes($fs, $targets, $bykey, $started, $finished);
    }

    /** @return array Ключи и метаданные штатных операций доставки. */
    private function file_targets(): array {
        $targets = [];
        foreach ($this->manifest['files'] as $file) {
            if ($file->filearea === 'attemptasset'
                    && (!$this->history || $this->local_mapping('smoothlingua_attempt', $file->itemid) === 0)) {
                continue;
            }
            if ($this->get_mapping('file_aliases_queue', $file->id)
                    || ($file->kind === 'internal' && !$this->manifest['include_files'])) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
            $itemid = match ($file->filearea) {
                'intro' => 0,
                'attemptasset' => $this->require_mapping('smoothlingua_attempt', $file->itemid),
                default => $this->require_mapping('smoothlingua_asset', $file->itemid),
            };
            $key = $this->file_key($file->filearea, $itemid, $file->filepath, $file->filename);
            if (isset($targets[$key])) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
            $user = $this->get_mapping('user', $file->userid);
            $targets[$key] = [
                'file' => $file,
                'itemid' => $itemid,
                'userid' => $user ? (int) $user->newitemid : (int) $this->task->get_userid(),
            ];
        }
        return $targets;
    }

    /**
     * Создаёт каталоги в ветви без payload и без доверенного обращения к источникам alias.
     *
     * @param file_storage $fs Штатное файловое хранилище.
     * @param array $targets Подтверждённые цели файловой описи.
     * @param int $contextid Новый контекст модуля.
     */
    private function restore_directories(file_storage $fs, array $targets, int $contextid): void {
        $aliases = false;
        foreach ($targets as $target) {
            $file = $target['file'];
            if ($file->kind === 'alias') {
                $aliases = true;
            } else if ($file->kind === 'directory' && $file->filepath !== '/') {
                $fs->create_directory(
                    $contextid, 'mod_smoothlingua', $file->filearea, $target['itemid'], $file->filepath, $target['userid'],
                );
            }
        }
        if ($aliases) {
            $this->log(get_string('restorefileweremissing', 'backup'), backup::LOG_WARNING);
            $this->task->add_result(['file_missing_in_backup' => true]);
        }
    }

    /**
     * Проверяет все фактические строки, включая автоматически созданные родительские каталоги.
     *
     * @param array $targets Подтверждённые цели файловой описи.
     * @param array<string,stored_file> $stored Нативный результат по логическому ключу.
     * @param int $started Время начала операций доставки.
     * @param int $finished Время завершения операций доставки.
     */
    private function verify_file_targets(array $targets, array $stored, int $started, int $finished): void {
        $directories = [];
        $internal = [];
        foreach ($targets as $key => $target) {
            $file = $target['file'];
            if ($file->kind === 'alias') {
                if ($this->manifest['restore_aliases']) {
                    $this->verify_alias_queue($target, $started, $finished);
                }
                continue;
            }
            if ($file->kind === 'directory' && $file->filepath === '/') {
                continue;
            }
            $actual = $stored[$key] ?? null;
            if ($actual === null) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
            $userid = $target['userid'];
            if ($file->kind === 'internal') {
                // Для create_file_from_pathname нативный 0 становится SQL NULL, в том числе у его каталога.
                $userid = $userid === 0 ? null : $userid;
                $expectedmime = file_storage::mimetype($this->manifest['blobs'][$file->contenthash]['path'], $file->filename);
                $this->verify_internal_file($actual, $target, $expectedmime, $started, $finished);
                $internal[$key] = true;
            }
            $this->record_directory_creators($directories, $target, (int) $actual->get_id(), $userid);
        }
        if (array_diff_key($stored, $internal, $directories) !== [] || array_diff_key($directories, $stored) !== []) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
        foreach ($directories as $key => $directory) {
            $this->verify_directory($stored[$key], $directory, $started, $finished);
        }
    }

    /**
     * Определяет пользователя первого File API вызова, создавшего каждый каталог.
     *
     * @param array $directories Кандидаты по ключам новых каталогов.
     * @param array $target Нативная операция записи каталога или файла.
     * @param int $operationid ID строки, созданной до обращения к её родителям.
     * @param int|null $userid Пользователь нативного вызова создания.
     */
    private function record_directory_creators(array &$directories, array $target, int $operationid, ?int $userid): void {
        $file = $target['file'];
        $path = $file->filepath;
        do {
            $key = $this->file_key($file->filearea, $target['itemid'], $path, '.');
            if (!isset($directories[$key]) || $directories[$key]['operationid'] > $operationid) {
                $directories[$key] = [
                    'filearea' => $file->filearea, 'itemid' => $target['itemid'], 'filepath' => $path,
                    'operationid' => $operationid, 'userid' => $userid,
                ];
            }
            if ($path === '/') {
                return;
            }
            $parent = dirname(rtrim($path, '/'));
            $path = $parent === '/' ? '/' : $parent . '/';
        } while (true);
    }

    /**
     * Подтверждает набор метаданных штатного каталога или его автоматически созданного предка.
     *
     * @param stored_file $actual Прочитанный каталог.
     * @param array $directory Ожидаемые поля каталога.
     * @param int $started Время начала операций доставки.
     * @param int $finished Время завершения операций доставки.
     */
    private function verify_directory(stored_file $actual, array $directory, int $started, int $finished): void {
        $this->verify_file_address($actual, $directory['filearea'], $directory['itemid'], $directory['filepath'], '.');
        $this->verify_file_time((int) $actual->get_timecreated(), (int) $actual->get_timemodified(), $started, $finished);
        if ($actual->is_external_file() || $actual->get_mimetype() !== null || (int) $actual->get_filesize() !== 0
                || $actual->get_contenthash() !== file_storage::hash_from_string('')
                || $this->stored_user($actual) !== $directory['userid'] || (int) $actual->get_status() !== 0
                || (int) $actual->get_sortorder() !== 0 || $actual->get_source() !== null || $actual->get_author() !== null
                || $actual->get_license() !== null) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Подтверждает полный кортеж внутренней файловой ссылки после нативной доставки.
     *
     * @param stored_file $actual Прочитанный штатный файл.
     * @param array $target Ожидаемый адрес с исходными метаданными.
     * @param string $mimetype Тип, рассчитанный для выбранного этапа.
     * @param int $started Время начала операций доставки.
     * @param int $finished Время завершения операций доставки.
     */
    private function verify_internal_file(stored_file $actual, array $target, string $mimetype, int $started, int $finished): void {
        $file = $target['file'];
        $this->verify_file_address($actual, $file->filearea, $target['itemid'], $file->filepath, $file->filename);
        $this->verify_file_time((int) $actual->get_timecreated(), (int) $actual->get_timemodified(), $started, $finished);
        $uid = $target['userid'] === 0 ? null : $target['userid'];
        if ($actual->is_directory() || $actual->is_external_file() || $actual->get_contenthash() !== $file->contenthash
                || (int) $actual->get_filesize() !== $file->filesize || $actual->get_mimetype() !== $mimetype
                || $this->stored_user($actual) !== $uid || $actual->get_source() !== (empty($file->source) ? null : $file->source)
                || $actual->get_author() !== (empty($file->author) ? null : $file->author)
                || $actual->get_license() !== (empty($file->license) ? null : $file->license)
                || (int) $actual->get_sortorder() !== $file->sortorder || (int) $actual->get_status() !== 0) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Сверяет декодированную запись нативной очереди до её финального исполнения.
     *
     * @param array $target Полная исходная запись и ожидаемая новая цель.
     * @param int $started Время начала операций доставки.
     * @param int $finished Время завершения операций доставки.
     */
    private function verify_alias_queue(array $target, int $started, int $finished): void {
        $file = $target['file'];
        $mapping = $this->get_mapping('file_aliases_queue', $file->id);
        $info = $mapping->info ?? null;
        if (!is_object($info) || !is_object($info->oldfile ?? null) || !is_object($info->newfile ?? null)
                || (array) $info->oldfile !== (array) $file->native || (int) $mapping->itemid !== $file->id) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
        $expected = [
            'contextid' => (int) $this->task->get_contextid(), 'component' => 'mod_smoothlingua', 'filearea' => $file->filearea,
            'itemid' => $target['itemid'], 'filepath' => $file->filepath, 'filename' => $file->filename,
            'userid' => $target['userid'], 'source' => $file->source, 'author' => $file->author,
            'license' => $file->license, 'sortorder' => $file->sortorder,
        ];
        $newfile = (array) $info->newfile;
        foreach ($expected as $name => $value) {
            $actual = $newfile[$name] ?? null;
            if ((is_int($value) && (string) $actual !== (string) $value) || (!is_int($value) && $actual !== $value)
                    || !array_key_exists($name, $newfile)) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
        }
        $this->verify_file_time((int) ($newfile['timecreated'] ?? -1), (int) ($newfile['timemodified'] ?? -1), $started, $finished);
    }

    /**
     * Проверяет точный целевой адрес по штатному File API.
     *
     * @param stored_file $file Доставленная логическая ссылка.
     * @param string $area Целевая область.
     * @param int $itemid Целевой владелец области.
     * @param string $path Полный путь каталога.
     * @param string $name Точное имя.
     */
    private function verify_file_address(stored_file $file, string $area, int $itemid, string $path, string $name): void {
        if ((int) $file->get_contextid() !== (int) $this->task->get_contextid() || $file->get_component() !== 'mod_smoothlingua'
                || $file->get_filearea() !== $area || (int) $file->get_itemid() !== $itemid || $file->get_filepath() !== $path
                || $file->get_filename() !== $name) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет нативное время создания в ходе именно этой операции.
     *
     * @param int $created Время создания штатной строки.
     * @param int $modified Время изменения штатной строки.
     * @param int $started Время начала операций доставки.
     * @param int $finished Время завершения операций доставки.
     */
    private function verify_file_time(int $created, int $modified, int $started, int $finished): void {
        if ($created !== $modified || $created < min($started, $finished) || $created > max($started, $finished)) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
    }

    /**
     * Сохраняет различие SQL NULL и нативного маппинга пользователя 0.
     *
     * @param stored_file $file Доставленная ссылка.
     * @return int|null Значение владельца File API.
     */
    private function stored_user(stored_file $file): ?int {
        $userid = $file->get_userid();
        return $userid === null ? null : (int) $userid;
    }

    /**
     * Формирует ключ в пределах уже подтверждённых контекста и компонента.
     *
     * @param string $area Файловая область.
     * @param int $itemid Владелец области.
     * @param string $path Полный проверенный путь каталога.
     * @param string $name Точное имя записи.
     * @return string Логический адрес.
     */
    private function file_key(string $area, int $itemid, string $path, string $name): string {
        return $area . ':' . $itemid . ':' . $path . $name;
    }

    /**
     * Применяет правило импорта к доставленным media перед доступом к публикации.
     *
     * @param file_storage $fs Штатное файловое хранилище.
     * @param array $targets Подтверждённые цели файловой описи.
     * @param array<string,stored_file> $stored Проверенные штатные строки.
     * @param int $started Время начала операций доставки.
     * @param int $finished Время завершения операций доставки.
     */
    private function correct_media_mimetypes(file_storage $fs, array $targets, array $stored, int $started, int $finished): void {
        foreach ($targets as $key => $target) {
            $source = $target['file'];
            if (!in_array($source->filearea, ['lessonasset', 'attemptasset'], true) || $source->kind !== 'internal') {
                continue;
            }
            if ($source->filearea === 'attemptasset') {
                $asset = review_archive::media($this->manifest['snapshots'][$source->itemid]['files'][$source->filename]);
            } else {
                $media = $this->manifest['media'][$source->itemid];
                $asset = (object) [
                    'filename' => $media->filename, 'mimetype' => $media->raw['mimetype'], 'datarole' => $media->datarole,
                ];
            }
            $file = $stored[$key];
            $path = $file->copy_content_to_temp();
            if ($path === false) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
            try {
                $mimetype = staging::safe_mimetype($asset, $path);
            } finally {
                unlink($path);
            }
            if ($source->filearea === 'attemptasset' && $mimetype !== $source->mimetype) {
                throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
            }
            if ($file->get_mimetype() !== $mimetype) {
                $file = $this->replace_media_mimetype($fs, $file, $mimetype);
                $this->verify_internal_file($file, $target, $mimetype, $started, $finished);
            }
        }
    }

    /**
     * Заменяет только точную новую ссылку на её File API копию с проверенным MIME.
     *
     * @param file_storage $fs Штатное файловое хранилище.
     * @param stored_file $file Проверенная исходная целевая ссылка.
     * @param string $mimetype Безопасный тип медиа.
     * @return stored_file Запись на исходном целевом адресе.
     */
    private function replace_media_mimetype(file_storage $fs, stored_file $file, string $mimetype): stored_file {
        $record = [
            'contextid' => $file->get_contextid(), 'component' => $file->get_component(), 'filearea' => $file->get_filearea(),
            'itemid' => $file->get_itemid(), 'filepath' => $file->get_filepath(), 'filename' => $file->get_filename(),
            'mimetype' => $mimetype,
        ];
        $temporary = 'restore-' . bin2hex(random_bytes(16));
        if ($fs->file_exists(
            $record['contextid'], $record['component'], $record['filearea'], $record['itemid'], $record['filepath'], $temporary,
        )) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
        $file->rename($record['filepath'], $temporary);
        $replacement = $fs->create_file_from_storedfile($record, $file);
        if (!$file->delete()) {
            throw new moodle_exception('restorefilemismatch', 'mod_smoothlingua');
        }
        return $replacement;
    }

    /** Применяет настройки курса и сопоставляет только его действующее размещение. */
    private function restore_course_metadata(): void {
        global $DB;

        if (!$this->coursearchive) {
            if ($this->oldscopeid !== null) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            return;
        }
        $this->restore_course_config();
        if (!$this->validate_scope_chain()) {
            return;
        }
        $targets = $this->scope_targets();
        if ($targets === null) {
            $this->log(get_string('restorescopeunmapped', 'mod_smoothlingua'), backup::LOG_WARNING);
            return;
        }
        $scopeid = $this->write_scopes($targets);
        $DB->set_field('smoothlingua_lesson', 'scopeid', $scopeid, ['id' => $this->lessonid]);
    }

    /** Применяет один согласованный снимок настроек исходного курса. */
    private function restore_course_config(): void {
        global $DB;

        if ($this->courseconfig === null) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        $oldid = $this->manifest['oldcourseid'];
        $courseid = (int) $this->get_courseid();
        $mapping = $this->get_mapping('smoothlingua_coursecfg', $oldid);
        if ($mapping) {
            if ((int) $mapping->newitemid !== $courseid || !is_object($mapping->info ?? null)
                    || (array) $mapping->info !== $this->courseconfig) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
            return;
        }
        $overwrite = (int) $this->task->get_target() === backup::TARGET_NEW_COURSE
            || ($this->setting_exists('overwrite_conf') && $this->get_setting_value('overwrite_conf'));
        if ($overwrite) {
            $record = $DB->get_record('smoothlingua_coursecfg', ['courseid' => $courseid], 'id');
            if ($record !== false || $this->courseconfig['configured'] === 1) {
                course_settings::write_fenced(
                    $courseid, (bool) $this->courseconfig['peerreviewenabled'], (bool) $this->courseconfig['teacherreviewenabled'], null,
                );
                $record = $DB->get_record('smoothlingua_coursecfg', ['courseid' => $courseid], 'id');
                if ($record === false) {
                    $DB->insert_record('smoothlingua_coursecfg', [
                        'courseid' => $courseid, 'commonresultsenabled' => $this->courseconfig['commonresultsenabled'],
                    ]);
                } else {
                    $DB->set_field('smoothlingua_coursecfg', 'commonresultsenabled',
                        $this->courseconfig['commonresultsenabled'], ['id' => $record->id]);
                }
            }
        }
        restore_dbops::set_backup_ids_record(
            $this->get_restoreid(),
            'smoothlingua_coursecfg',
            $oldid,
            $courseid,
            null,
            (object) $this->courseconfig,
        );
    }

    /** @return bool Есть ли замкнутая цепочка исходного размещения. */
    private function validate_scope_chain(): bool {
        if ($this->oldscopeid === null && $this->scopes === []) {
            return false;
        }
        $scope = $this->scopes[$this->oldscopeid] ?? null;
        if ($scope === null || $scope['sectionid'] !== $this->manifest['oldsectionid']
                || count($this->scopes) !== ($scope['parentid'] === null ? 1 : 2)) {
            throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
        }
        foreach ($this->scopes as $oldid => $row) {
            $mapping = $this->get_mapping('smoothlingua_scope', $oldid);
            if ($mapping && (!is_object($mapping->info ?? null) || (array) $mapping->info !== $row)) {
                throw new moodle_exception('restoreinvalidarchive', 'mod_smoothlingua');
            }
        }
        return true;
    }

    /** @return array|null Физические цели свободных или совместимых привязок. */
    private function scope_targets(): ?array {
        global $DB;

        $courseid = (int) $this->get_courseid();
        $cmsectionid = (int) $DB->get_field('course_modules', 'section', [
            'id' => $this->task->get_moduleid(), 'course' => $courseid,
        ]);
        if ((int) $this->get_mappingid('course_section', $this->manifest['oldsectionid']) !== $cmsectionid || $cmsectionid <= 0) {
            return null;
        }
        $targets = [];
        foreach ($this->scopes as $oldid => $scope) {
            $parent = $targets[$scope['parentid']]['section'] ?? null;
            $sectionid = (int) $this->get_mappingid('course_section', $scope['sectionid']);
            $section = $this->target_section($scope['kind'], $sectionid, $courseid, $parent);
            if ($section === null) {
                return null;
            }
            $scopekey = placement::scope_key(
                $scope['kind'] === 'flat' ? 'root' : $scope['kind'],
                text_storage::decode($scope['sourcetitle']),
                $parent === null ? null : (int) $parent->id,
                $sectionid,
            );
            $existing = $DB->get_record('smoothlingua_scope', ['courseid' => $courseid, 'scopekey' => $scopekey]);
            if (!$this->compatible_scope($existing, $scope, $sectionid, $parent)) {
                return null;
            }
            $mapping = $this->get_mapping('smoothlingua_scope', $oldid);
            if ($mapping && ($existing === false || (int) $mapping->newitemid !== (int) $existing->id)) {
                return null;
            }
            $targets[$oldid] = ['section' => $section, 'scopekey' => $scopekey, 'existing' => $existing];
        }
        return $targets;
    }

    /**
     * Проверяет раздел курса и владельца штатного делегирования при необходимости.
     *
     * @param string $kind Опубликованный тип размещения.
     * @param int $sectionid Сопоставленный Core ID раздела.
     * @param int $courseid Целевой курс.
     * @param stdClass|null $parent Физический родитель подраздела.
     * @return stdClass|null Проверенный нативный раздел.
     */
    private function target_section(string $kind, int $sectionid, int $courseid, ?stdClass $parent): ?stdClass {
        global $DB;

        if ($sectionid <= 0) {
            return null;
        }
        $section = $DB->get_record(
            'course_sections', ['id' => $sectionid, 'course' => $courseid], 'id,section,component,itemid,sequence',
        );
        if ($section === false) {
            return null;
        }
        if ($kind !== 'section') {
            $minsection = $kind === 'unit' ? 1 : 0;
            $valid = empty($section->component) && empty($section->itemid) && (int) $section->section >= $minsection;
            return $valid ? $section : null;
        }
        if ($parent === null || (int) $parent->id === $sectionid || $section->component !== 'mod_subsection'
                || (int) $section->itemid <= 0) {
            return null;
        }
        return $this->valid_subsection($section, $courseid, $parent) ? $section : null;
    }

    /**
     * Подтверждает единственного владельца делегированного раздела и его фактического родителя.
     *
     * @param stdClass $section Делегированный раздел.
     * @param int $courseid Целевой курс.
     * @param stdClass $parent Проверенный родитель с нативной последовательностью CM.
     * @return bool Совпадает ли подтверждённое нативное размещение.
     */
    private function valid_subsection(stdClass $section, int $courseid, stdClass $parent): bool {
        global $DB;

        $module = get_coursemodule_from_instance('subsection', (int) $section->itemid, $courseid);
        return $module !== false && (int) $module->section === (int) $parent->id && (int) $module->deletioninprogress === 0
            && in_array((string) $module->id, explode(',', (string) $parent->sequence), true)
            && $DB->count_records('course_sections', ['component' => 'mod_subsection', 'itemid' => $section->itemid]) === 1
            && $DB->count_records('course_modules', ['module' => $module->module, 'instance' => $section->itemid]) === 1;
    }

    /**
     * Проверяет существующую привязку по её новой физической связи и точному исходному названию.
     *
     * @param stdClass|false $existing Привязка по вычисленному ключу.
     * @param array $scope Исходные метаданные.
     * @param int $sectionid Нативная секция цели.
     * @param stdClass|null $parent Нативный родитель.
     * @return bool Доступна ли привязка без перезаписи других мест.
     */
    private function compatible_scope(stdClass|false $existing, array $scope, int $sectionid, ?stdClass $parent): bool {
        global $DB;

        if ($existing === false) {
            return true;
        }
        if ($existing->kind !== $scope['kind'] || (int) $existing->sectionid !== $sectionid
                || ($scope['kind'] !== 'flat' && $existing->sourcetitle !== $scope['sourcetitle'])) {
            return false;
        }
        if ($parent === null) {
            return $existing->parentid === null;
        }
        $owner = $DB->get_record('smoothlingua_scope', [
            'id' => $existing->parentid,
            'courseid' => $this->get_courseid(),
            'sectionid' => $parent->id,
            'parentid' => null,
        ], 'id,kind');
        return $owner !== false && in_array($owner->kind, ['unit', 'flat'], true);
    }

    /**
     * Сохраняет подтверждённую цепочку, повторно используя действующие привязки курса.
     *
     * @param array $targets Физические цели по исходным ID.
     * @return int Новая привязка урока.
     */
    private function write_scopes(array $targets): int {
        global $DB;

        $newids = [];
        foreach ($targets as $id => $target) {
            $scope = $this->scopes[$id];
            $existing = $target['existing'];
            $newid = $existing === false ? (int) $DB->insert_record('smoothlingua_scope', [
                'courseid' => $this->get_courseid(),
                'parentid' => $newids[$scope['parentid']] ?? null,
                'kind' => $scope['kind'],
                'sourcetitle' => $scope['sourcetitle'],
                'scopekey' => $target['scopekey'],
                'sectionid' => $target['section']->id,
            ]) : (int) $existing->id;
            if (!$this->get_mapping('smoothlingua_scope', $id)) {
                restore_dbops::set_backup_ids_record(
                    $this->get_restoreid(),
                    'smoothlingua_scope',
                    $id,
                    $newid,
                    $newids[$scope['parentid']] ?? null,
                    (object) $scope,
                );
            }
            $newids[$id] = $newid;
        }
        return $newids[$this->oldscopeid];
    }
}
