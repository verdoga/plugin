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

use core\exception\moodle_exception;
use core\param;
use mod_smoothlingua\local\backup\speaking_history;
use mod_smoothlingua\local\backup\voice_record;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\revision_format;
use mod_smoothlingua\local\content\staging;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\review_archive;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\import\placement;

defined('MOODLE_INTERNAL') || die();

/**
 * Кодирует хранимые байты строк до преобразований Moodle XML.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class backup_smoothlingua_text_element extends backup_nested_element {
    /**
     * Объявляет поля, для которых архив обязан сохранить точные байты.
     *
     * @param string $name XML-тег.
     * @param list<string> $attributes Атрибуты тега.
     * @param list<string> $fields Поля элемента.
     * @param list<string> $exacttextfields Поля в представлении b64.
     */
    public function __construct(
        string $name,
        array $attributes,
        array $fields,
        private readonly array $exacttextfields,
    ) {
        parent::__construct($name, $attributes, $fields);
    }

    /**
     * Сохраняет различие между NULL, пустой строкой и служебными литералами Moodle.
     *
     * @param array|stdClass $values Значения источника структуры Moodle.
     */
    public function fill_values($values): void {
        $values = (array) $values;
        foreach ($this->exacttextfields as $field) {
            if (isset($values[$field])) {
                $values[$field] = 'b64:' . base64_encode($values[$field]);
            }
        }
        parent::fill_values($values);
    }
}

/**
 * Загружает отдельные голосовые байты только при записи данной строки XML.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class backup_smoothlingua_voice_element extends backup_nested_element {
    /** Объявляет метаданные и поле b64, заполняемое из одного BLOB. */
    public function __construct() {
        parent::__construct('spvoice', ['id'], [...voice_record::METADATA, 'payload']);
    }

    /**
     * Проверяет размер и хеш по подтверждённому источнику этого XML-элемента.
     *
     * @param array|stdClass $values Метаданные SQL-источника без BLOB.
     */
    public function fill_values($values): void {
        global $DB;

        $values = (array) $values;
        $metadata = voice_record::metadata($values, 'backupinvalidsnapshot');
        $payload = $DB->get_field('smoothlingua_spvoice', 'payload', [
            'id' => $values['id'], 'messageid' => $metadata['messageid'],
        ]);
        voice_record::require_bytes($payload, $metadata, 'backupinvalidsnapshot');
        $values['payload'] = 'b64:' . base64_encode($payload);
        parent::fill_values($values);
    }
}

/**
 * Экспортирует один подтверждённый снимок деятельности в штатный архив Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class backup_smoothlingua_activity_structure_step extends backup_activity_structure_step {
    /** @var list<string> Поля описи помимо старого ID файла в атрибуте. */
    private const array FILE_FIELDS = [
        'cmid', 'instanceid', 'contextid', 'component', 'filearea', 'itemid', 'filepath', 'filename', 'kind',
        'userid', 'contenthash', 'filesize', 'mimetype', 'source', 'author', 'license', 'sortorder', 'status',
        'timecreated', 'timemodified', 'repositorytype', 'repositoryid', 'reference',
    ];

    /** @var string Проверенные владельцы попыток и единый набор полей контекста. */
    private const string ATTEMPT_OWNER = 'JOIN {smoothlingua_node} n ON n.id = a.nodeid
                                        LEFT JOIN {smoothlingua_grpwork} w ON w.attemptid = a.id';
    /** @var string Принадлежность чата постоянной ноде урока. */
    private const string CHAT_OWNER = 'JOIN {smoothlingua_node} n ON n.id = c.nodeid';
    /** @var string Принадлежность сообщения чату урока. */
    private const string MESSAGE_OWNER = 'JOIN {smoothlingua_spchat} c ON c.id = m.chatid ' . self::CHAT_OWNER;
    /** @var string Состав и настройка одного урока. */
    private const string ASSIGNMENT_OWNER = 'JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                                             JOIN {smoothlingua_node} n ON n.id = cfg.nodeid';
    /** @var string Поток чатов с отдельным полем аннотации пользователя. */
    private const string CHATS_SQL = "SELECT c.id,c.nodeid,c.ownertype,c.ownerid,c.timecreated,c.publishedthroughid,
                                             CASE WHEN c.ownertype = 'individual' THEN c.ownerid ELSE NULL END AS individualuser
                                        FROM {smoothlingua_spchat} c " . self::CHAT_OWNER . '
                                       WHERE n.lessonid = ? ORDER BY c.id';
    /** @var string Поток сообщений с точным порядком ID. */
    private const string MESSAGES_SQL = 'SELECT m.id,m.chatid,m.userid,m.authornick,m.kind,m.body,m.passno,
                                                m.systemkind,m.operationkey,m.timecreated
                                           FROM {smoothlingua_spmsg} m ' . self::MESSAGE_OWNER . '
                                          WHERE n.lessonid = ? ORDER BY m.id';
    /** @var string Метаданные голоса без столбца BLOB. */
    private const string VOICES_SQL = 'SELECT v.id,v.messageid,v.mimetype,v.codec,v.sizebytes,v.durationms,v.contenthash
                                         FROM {smoothlingua_spvoice} v JOIN {smoothlingua_spmsg} m ON m.id = v.messageid '
                                            . self::MESSAGE_OWNER . ' WHERE n.lessonid = ? ORDER BY v.id';
    /** @var string Попытки и их границы подтверждаются в области того же чата. */
    private const string WORKS_SQL = 'SELECT w.id,w.attemptid,w.chatid,w.aftermessageid,w.proofmessageid,w.throughmessageid
                                        FROM {smoothlingua_spwork} w JOIN {smoothlingua_spchat} c ON c.id = w.chatid '
                                            . self::CHAT_OWNER . ' WHERE n.lessonid = ? ORDER BY w.id';

    /** @var WeakMap<self,array>|null Снимки текущего процесса, вне сериализуемого плана Moodle. */
    private static ?WeakMap $archivedsources = null;

    /**
     * Возвращает источники описи после завершения нативной задачи деятельности.
     *
     * @return array{courseid:int,cmid:int,instanceid:int,contextid:int,name:string,intro:?string,introformat:int,
     *     files:list<array>,historyincluded:bool,reviewepoch:int,reviewdigest:?string}|null
     */
    public function get_archived_source(): ?array {
        return self::$archivedsources[$this] ?? null;
    }

    /** @return backup_nested_element Структура в штатной обёртке деятельности. */
    protected function define_structure(): backup_nested_element {
        if (isset(self::$archivedsources[$this])) {
            unset(self::$archivedsources[$this]);
        }
        $snapshot = $this->task->get_snapshot();
        $root = [
            'id' => $snapshot->instanceid,
            'archiveversion' => 5,
            'state' => $snapshot->state,
            'historyincluded' => 0,
        ];
        if (in_array($snapshot->state, ['pending_add', 'delete_retry'], true)) {
            $activity = new backup_nested_element('smoothlingua', ['id'], ['archiveversion', 'state', 'historyincluded']);
            $activity->set_source_array([$root]);
            return $this->prepare_activity_structure($activity);
        }
        if ($snapshot->state !== 'published') {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }

        // Текст и голос могут раскрывать личность даже после обезличивания учётных записей Moodle.
        $historyincluded = $this->get_setting_value('users')
            && $this->get_setting_value('userinfo')
            && !$this->get_setting_value('anonymize');
        [$instance, $lesson, $content] = $this->published_records($snapshot);
        $root = array_replace($root, (array) $instance, [
            'historyincluded' => (int) $historyincluded,
            'reviewepoch' => course_settings::stored_epoch((int) $snapshot->courseid),
        ]);
        $activity = new backup_smoothlingua_text_element('smoothlingua', ['id'], [
            'archiveversion', 'state', 'historyincluded', 'name', 'intro', 'introformat', 'completionalltasks',
            'timecreated', 'timemodified', 'reviewepoch',
        ], ['name']);
        $activity->set_source_array([$root]);
        $files = $this->add_collection($activity, 'files', 'file', self::FILE_FIELDS);
        $scopeid = $snapshot->iscourse ? $this->add_course_metadata($activity, $snapshot, $lesson) : null;
        $reviews = $historyincluded ? $this->read_review_graph($snapshot) : null;
        $assets = $this->add_lesson($activity, $lesson, $content, $scopeid, $reviews);
        $manifest = $this->export_files($snapshot, $assets, $reviews);
        $filerows = array_map(static fn(array $tuple): array => ['id' => $tuple['fileid']] + $tuple, $manifest);
        $files->set_source_array($filerows);
        self::$archivedsources ??= new WeakMap();
        self::$archivedsources[$this] = [
            'courseid' => (int) $snapshot->courseid,
            'cmid' => (int) $snapshot->cmid,
            'instanceid' => (int) $snapshot->instanceid,
            'contextid' => (int) $snapshot->contextid,
            'name' => $instance->name,
            'intro' => $instance->intro,
            'introformat' => (int) $instance->introformat,
            'files' => $manifest,
            'historyincluded' => $historyincluded,
            'reviewepoch' => $root['reviewepoch'],
            'reviewdigest' => $reviews['digest'] ?? null,
        ];
        return $this->prepare_activity_structure($activity);
    }

    /**
     * Читает только доказанные записи живого опубликованного графа.
     *
     * @param stdClass $snapshot Проверенные владельцы под блокировками задачи.
     * @return array{stdClass,stdClass,stdClass} Экземпляр, урок и текущая ревизия.
     */
    private function published_records(stdClass $snapshot): array {
        global $DB;

        $instance = $DB->get_record('smoothlingua', [
            'id' => $snapshot->instanceid, 'course' => $snapshot->courseid, 'lessonid' => $snapshot->lessonid,
            'deletioncmid' => null,
        ], 'id,name,intro,introformat,completionalltasks,timecreated,timemodified');
        $lesson = $DB->get_record('smoothlingua_lesson', [
            'id' => $snapshot->lessonid, 'courseid' => $snapshot->courseid, 'currentcontentid' => $snapshot->contentid,
        ], 'id,sourceid,sourcekey,ordertext,scopeid');
        $content = $DB->get_record('smoothlingua_content', [
            'id' => $snapshot->contentid, 'lessonid' => $snapshot->lessonid, 'status' => 'published',
        ], 'id,version,formatversion,renderformat,title,subtitle,linecount,sourcecreatedat');
        if ($instance === false || $lesson === false || $content === false
                || $content->renderformat !== revision_format::MULTIFILL->value) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }
        $this->require_source_key($lesson, true);
        return [$instance, $lesson, $content];
    }

    /**
     * Объявляет группу повторяющихся записей Moodle XML.
     *
     * @param backup_nested_element $parent Родитель группы.
     * @param string $groupname Имя группы.
     * @param string $name Имя записи.
     * @param list<string> $fields Поля записи.
     * @param list<string> $exacttextfields Точные поля записи.
     * @return backup_nested_element Запись для назначения источника и аннотаций.
     */
    private function add_collection(
        backup_nested_element $parent,
        string $groupname,
        string $name,
        array $fields,
        array $exacttextfields = [],
    ): backup_nested_element {
        $group = new backup_nested_element($groupname);
        $row = $exacttextfields === []
            ? new backup_nested_element($name, ['id'], $fields)
            : new backup_smoothlingua_text_element($name, ['id'], $fields, $exacttextfields);
        $parent->add_child($group);
        $group->add_child($row);
        return $row;
    }

    /**
     * Добавляет урок, выбранные постоянные ID и текущую ревизию.
     *
     * @param backup_nested_element $activity Собственное дерево деятельности.
     * @param stdClass $lesson Запись урока.
     * @param stdClass $content Текущая публикация.
     * @param int|null $scopeid Доказанное действующее размещение.
     * @param array|null $reviews Опись ручной истории, если разрешён перенос данных Moodle.
     * @return array<int,stdClass> Медиа, включённые в текущую ревизию.
     */
    private function add_lesson(
        backup_nested_element $activity,
        stdClass $lesson,
        stdClass $content,
        ?int $scopeid,
        ?array $reviews,
    ): array {
        $lesson->scopeid = $scopeid;
        $lessonxml = new backup_smoothlingua_text_element('lesson', ['id'], [
            'sourceid', 'sourcekey', 'ordertext', 'scopeid',
        ], ['sourceid', 'ordertext']);
        $activity->add_child($lessonxml);
        $lessonxml->set_source_array([$lesson]);
        $nodexml = $this->add_collection($lessonxml, 'nodes', 'node', ['sourceid', 'sourcekey'], ['sourceid']);

        $contentxml = new backup_smoothlingua_text_element('content', ['id'], [
            'version', 'formatversion', 'renderformat', 'title', 'subtitle', 'linecount', 'sourcecreatedat',
        ], ['title', 'subtitle']);
        $lessonxml->add_child($contentxml);
        $contentxml->set_source_array([$content]);
        [$placements, $assets] = $this->add_content_tree($contentxml, (int) $content->id);
        $lessonid = (int) $lesson->id;
        $userinfo = $reviews !== null;
        $nodes = $this->read_nodes($lessonid, (int) $content->id, $placements, $userinfo);
        if ($userinfo) {
            $this->validate_speaking_source($lessonid, $nodes);
        }
        $nodexml->set_source_array($nodes);
        $this->add_speaking($lessonxml, $nodes, $userinfo);
        $this->add_assignment_settings($lessonxml, $userinfo);
        if ($userinfo) {
            $this->add_assignment_history($lessonxml);
        }
        if ($userinfo) {
            $this->add_history($lessonxml, $lessonid);
            $this->add_conversations($lessonxml);
            $this->add_reviews($lessonxml, $reviews);
        }
        return $assets;
    }

    /**
     * Выбирает текущее дерево и проверяет замкнутость его физических связей.
     *
     * @param backup_nested_element $content Элемент текущей ревизии.
     * @param int $contentid ID текущей ревизии.
     * @return array{array<int,stdClass>,array<int,stdClass>} Размещения и медиа.
     */
    private function add_content_tree(backup_nested_element $content, int $contentid): array {
        global $DB;

        $pages = $DB->get_records(
            'smoothlingua_page', ['contentid' => $contentid], 'sortindex,id', 'id,sourceid,sourcekey,title,sortindex',
        );
        foreach ($pages as $page) {
            $this->require_source_key($page);
        }
        $placements = $DB->get_records('smoothlingua_nodecontent', ['contentid' => $contentid], 'pageid,sortindex,id',
            'id,nodeid,pageid,parentid,nodetype,sortindex,speaking,stepped,checkable');
        $data = $DB->get_records_sql("SELECT d.id,d.nodecontentid,d.parentid,d.sortindex,d.datatype,d.datarole,d.textvalue,d.hint
                                       FROM {smoothlingua_data} d
                                       JOIN {smoothlingua_nodecontent} p ON p.id = d.nodecontentid
                                      WHERE p.contentid = ?
                                   ORDER BY d.nodecontentid,d.sortindex,d.id", [$contentid]);
        $this->require_parent_order($placements, $pages, 'pageid');
        $this->require_parent_order($data, $placements, 'nodecontentid');

        $this->add_collection($content, 'pages', 'page', ['sourceid', 'sourcekey', 'title', 'sortindex'], ['sourceid', 'title'])
            ->set_source_array($pages);
        $this->add_collection($content, 'placements', 'placement', [
            'nodeid', 'pageid', 'parentid', 'nodetype', 'sortindex', 'speaking', 'stepped', 'checkable',
        ])->set_source_array($placements);
        $this->add_collection($content, 'dataitems', 'data', [
            'nodecontentid', 'parentid', 'sortindex', 'datatype', 'datarole', 'textvalue', 'hint',
        ], ['textvalue', 'hint'])->set_source_array($data);
        return [$placements, $this->add_content_leaves($content, $contentid, $data)];
    }

    /**
     * Проверяет родителя раньше ребёнка и общность физического владельца.
     *
     * @param array<int,stdClass> $rows Записи по порядку экспорта.
     * @param array<int,stdClass> $owners Допустимые владельцы.
     * @param string $ownerfield Поле владельца ветви.
     */
    private function require_parent_order(array $rows, array $owners, string $ownerfield): void {
        $seen = [];
        foreach ($rows as $id => $row) {
            $owner = (int) $row->$ownerfield;
            if (!isset($owners[$owner]) || ($row->parentid !== null && ($seen[$row->parentid] ?? null) !== $owner)) {
                throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
            }
            $seen[$id] = $owner;
        }
    }

    /**
     * Добавляет эталоны и сверяет соответствие медиа со строками файловой метадаты.
     *
     * @param backup_nested_element $content Элемент ревизии.
     * @param int $contentid ID ревизии.
     * @param array<int,stdClass> $data Допустимые данные текущего дерева.
     * @return array<int,stdClass> Метаданные медиа с ролью для проверки MIME.
     */
    private function add_content_leaves(backup_nested_element $content, int $contentid, array $data): array {
        global $DB;

        $this->add_collection($content, 'answerkeys', 'answerkey', ['dataid', 'sortindex', 'answertext'], ['answertext'])
            ->set_source_sql("SELECT a.id,a.dataid,a.sortindex,a.answertext
                                 FROM {smoothlingua_answerkey} a
                                 JOIN {smoothlingua_data} d ON d.id = a.dataid
                                 JOIN {smoothlingua_nodecontent} p ON p.id = d.nodecontentid
                                WHERE p.contentid = ?
                             ORDER BY a.dataid,a.sortindex,a.id", [backup::VAR_PARENTID]);
        $assets = $DB->get_records_sql("SELECT a.id,a.dataid,a.sourcefilename,a.filename,a.mimetype,a.filesize,a.contenthash
                                         FROM {smoothlingua_asset} a
                                         JOIN {smoothlingua_data} d ON d.id = a.dataid
                                         JOIN {smoothlingua_nodecontent} p ON p.id = d.nodecontentid
                                        WHERE p.contentid = ?
                                     ORDER BY a.dataid,a.id", [$contentid]);
        $media = array_filter($data, static fn(stdClass $row): bool => $row->datatype === 'media');
        foreach ($assets as $asset) {
            if (!isset($media[$asset->dataid])) {
                throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
            }
            $asset->datarole = $media[$asset->dataid]->datarole;
            unset($media[$asset->dataid]);
        }
        if ($media !== []) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }
        $this->add_collection($content, 'assets', 'asset', [
            'dataid', 'sourcefilename', 'filename', 'mimetype', 'filesize', 'contenthash',
        ], ['sourcefilename'])->set_source_array($assets);
        return $assets;
    }

    /**
     * Читает ID текущего дерева и, при разрешении Moodle, ID упражнений с историей.
     *
     * @param int $lessonid ID урока.
     * @param int $contentid ID текущей ревизии.
     * @param array<int,stdClass> $placements Текущие размещения.
     * @param bool $userinfo Нужно ли включать исторические узлы.
     * @return array<int,stdClass> Постоянные ID в устойчивом порядке.
     */
    private function read_nodes(int $lessonid, int $contentid, array $placements, bool $userinfo): array {
        global $DB;

        $withhistory = $userinfo ? "OR EXISTS (SELECT 1 FROM {smoothlingua_attempt} a WHERE a.nodeid = n.id)
                                    OR EXISTS (SELECT 1 FROM {smoothlingua_reviewwork} w WHERE w.nodeid = n.id)
                                    OR EXISTS (SELECT 1 FROM {smoothlingua_response} r WHERE r.nodeid = n.id)
                                    OR EXISTS (SELECT 1 FROM {smoothlingua_spchat} c WHERE c.nodeid = n.id)
                                    OR EXISTS (SELECT 1 FROM {smoothlingua_grprole} r
                                                 JOIN {smoothlingua_grpassign} a ON a.id = r.assignmentid
                                                 JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                                                 JOIN {smoothlingua_node} t ON t.id = cfg.nodeid AND t.lessonid = n.lessonid
                                                WHERE r.branchnodeid = n.id)" : '';
        $nodes = $DB->get_records_sql("SELECT n.id,n.sourceid,n.sourcekey
                                       FROM {smoothlingua_node} n
                                      WHERE n.lessonid = ? AND (
                                            EXISTS (SELECT 1 FROM {smoothlingua_nodecontent} p
                                                     WHERE p.nodeid = n.id AND p.contentid = ?)
                                            OR EXISTS (SELECT 1 FROM {smoothlingua_groupcfg} cfg WHERE cfg.nodeid = n.id)
                                            {$withhistory})
                                   ORDER BY n.id", [$lessonid, $contentid]);
        foreach ($placements as $record) {
            if (!isset($nodes[$record->nodeid])) {
                throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
            }
        }
        foreach ($nodes as $node) {
            $this->require_source_key($node);
        }
        return $nodes;
    }

    /**
     * Проверяет ключ на точных доменных байтах исходного ID.
     *
     * @param stdClass $record Идентичность урока, страницы или узла.
     * @param bool $lesson Для глобальной идентичности урока применяется Unicode case folding.
     */
    private function require_source_key(stdClass $record, bool $lesson = false): void {
        try {
            $sourceid = text_storage::decode($record->sourceid);
        } catch (UnexpectedValueException) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }
        if ($sourceid === null || $record->sourcekey !== ($lesson ? identity::lesson_key($sourceid) : hash('sha256', $sourceid))) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }
    }

    /**
     * Добавляет режимы speaking выбранных узлов и разрешённые атрибуции.
     *
     * @param backup_nested_element $lesson Элемент урока.
     * @param array<int,stdClass> $nodes Выбранные постоянные ID.
     * @param bool $userinfo Разрешены ли атрибуции.
     */
    private function add_speaking(backup_nested_element $lesson, array $nodes, bool $userinfo): void {
        global $DB;

        $fields = $userinfo ? ['nodeid', 'mode', 'assignedby', 'timeassigned'] : ['nodeid', 'mode'];
        $speaking = $this->add_collection($lesson, 'speakings', 'speaking', $fields);
        $records = [];
        foreach (array_chunk(array_keys($nodes), 200) as $nodeids) {
            $records += $DB->get_records_list('smoothlingua_speaking', 'nodeid', $nodeids, 'nodeid,id', 'id,' . implode(',', $fields));
        }
        $speaking->set_source_array($records);
        if ($userinfo) {
            $speaking->annotate_ids('user', 'assignedby');
        }
    }

    /**
     * Добавляет настройки и выбранные обычные группы без признака действующего назначения.
     *
     * @param backup_nested_element $lesson Элемент урока.
     * @param bool $userinfo Включено ли штатное авторство.
     */
    private function add_assignment_settings(backup_nested_element $lesson, bool $userinfo): void {
        $fields = ['nodeid', 'targetkind', 'variantmode', 'swaproles', 'reason', 'timemodified'];
        if ($userinfo) {
            $fields[] = 'usermodified';
        }
        $cfg = $this->add_collection($lesson, 'groupconfigs', 'groupconfig', $fields);
        $cfg->set_source_sql(
            'SELECT cfg.* FROM {smoothlingua_groupcfg} cfg
               JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
              WHERE n.lessonid = ? ORDER BY cfg.id',
            [backup::VAR_PARENTID],
        );
        if ($userinfo) {
            $cfg->annotate_ids('user', 'usermodified');
        }
        $bind = $this->add_collection($lesson, 'groupbindings', 'groupbinding', ['cfgid', 'groupid']);
        $bind->set_source_sql(
            'SELECT b.id,b.cfgid,b.groupid FROM {smoothlingua_groupbind} b
               JOIN {smoothlingua_groupcfg} cfg ON cfg.id = b.cfgid
               JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
              WHERE n.lessonid = ? ORDER BY b.id',
            [backup::VAR_PARENTID],
        );
        $bind->annotate_ids('group', 'groupid');
    }

    /**
     * Добавляет снимки позиций и прохождений, принадлежавшие этому уроку.
     *
     * @param backup_nested_element $lesson Элемент урока.
     */
    private function add_assignment_history(backup_nested_element $lesson): void {
        $owner = self::ASSIGNMENT_OWNER . ' WHERE n.lessonid = ?';
        $assignment = $this->add_collection($lesson, 'groupassignments', 'groupassignment', [
            'cfgid', 'groupid', 'groupname', 'mode', 'swaproles', 'passcount', 'currentpass', 'confirmversion',
            'timecreated', 'timeclosed', 'reviewepoch',
        ]);
        $assignment->set_source_sql("SELECT a.* FROM {smoothlingua_grpassign} a $owner ORDER BY a.id", [backup::VAR_PARENTID]);
        $assignment->annotate_ids('group', 'groupid');
        $role = $this->add_collection(
            $lesson, 'grouproles', 'grouprole', ['assignmentid', 'roleindex', 'userid', 'branchnodeid', 'branchname'], ['branchname'],
        );
        $role->set_source_sql(
            "SELECT r.* FROM {smoothlingua_grprole} r JOIN {smoothlingua_grpassign} a ON a.id = r.assignmentid $owner ORDER BY r.id",
            [backup::VAR_PARENTID],
        );
        $role->annotate_ids('user', 'userid');
        $pass = $this->add_collection($lesson, 'grouppasses', 'grouppass', ['assignmentid', 'passno', 'userid', 'timecomplete', 'timeswap']);
        $pass->set_source_sql(
            "SELECT p.* FROM {smoothlingua_grppass} p JOIN {smoothlingua_grpassign} a ON a.id = p.assignmentid $owner ORDER BY p.id",
            [backup::VAR_PARENTID],
        );
        $pass->annotate_ids('user', 'userid');
    }

    /**
     * Ограничивает историю владельцем урока и передаёт Moodle поток строк.
     *
     * @param backup_nested_element $lesson Элемент урока.
     * @param int $lessonid ID владельца истории.
     */
    private function add_history(backup_nested_element $lesson, int $lessonid): void {
        $this->require_history_owners($lessonid);
        $attempt = $this->add_collection($lesson, 'attempts', 'attempt', review_archive::FIELDS['attempt'],
            ['steps', 'reviewsnapshot']);
        $owner = self::ATTEMPT_OWNER;
        $attempt->set_source_sql("SELECT a.id,a.nodeid,a.userid,a.attemptno,a.iscomplete,a.ispeerreviewed,
                                         a.isteacherreviewed,a.timecreated,a.timemodified,a.timesubmitted,a.contentversion,a.steps,
                                         CASE WHEN w.id IS NULL THEN 'personal' ELSE 'joint' END AS workkind,
                                         w.assignmentid,w.passno,a.reviewepoch,a.reviewsnapshot
                                    FROM {smoothlingua_attempt} a
                                    $owner
                                   WHERE n.lessonid = ?
                                ORDER BY a.id", [backup::VAR_PARENTID]);
        $attempt->annotate_ids('user', 'userid');
        $this->add_collection($attempt, 'attemptparts', 'part', review_archive::FIELDS['part'], ['payload'])
            ->set_source_sql(
                'SELECT id,attemptid,partno,payload FROM {smoothlingua_attemptpart} WHERE attemptid = ? ORDER BY partno',
                [backup::VAR_PARENTID],
            );
        $this->add_collection($lesson, 'responses', 'response', review_archive::FIELDS['response'], ['feedback'])->set_source_sql("SELECT r.id,r.attemptid,r.nodeid,r.inputkind,r.correctunits,r.totalunits,r.timechecked,
                                   r.timecreated,r.timemodified,r.feedback
                              FROM {smoothlingua_response} r
                              JOIN {smoothlingua_attempt} a ON a.id = r.attemptid
                              JOIN {smoothlingua_node} n ON n.id = a.nodeid
                             WHERE n.lessonid = ?
                          ORDER BY r.id", [backup::VAR_PARENTID]);
        $this->add_collection(
            $lesson, 'responsevalues', 'responsevalue', review_archive::FIELDS['responsevalue'], ['textvalue', 'itemlabel', 'choicelabel'],
        )->set_source_sql(
            "SELECT v.id,v.responseid,v.sortindex,v.inputindex,v.choiceindex,v.placeindex,v.textvalue,v.textformat,
                       v.itemlabel,v.choicelabel,v.iscorrect
               FROM {smoothlingua_responsevalue} v
               JOIN {smoothlingua_response} r ON r.id = v.responseid
               JOIN {smoothlingua_attempt} a ON a.id = r.attemptid
               JOIN {smoothlingua_node} n ON n.id = a.nodeid
              WHERE n.lessonid = ?
           ORDER BY v.responseid,v.sortindex,v.id", [backup::VAR_PARENTID]);
    }

    /**
     * Читает архивную опись и переводит нарушение источника в диагностику Backup.
     *
     * @param stdClass $snapshot Постоянные координаты под блокировками курса и урока.
     * @return array Замкнутый граф.
     */
    private function read_review_graph(stdClass $snapshot): array {
        try {
            return review_archive::live(
                (int) $snapshot->courseid, (int) $snapshot->cmid, (int) $snapshot->lessonid, (int) $snapshot->contextid,
            );
        } catch (moodle_exception $failure) {
            if (in_array($failure->errorcode, ['invalidcontentlink', 'restoreinvalidarchive'], true)) {
                throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
            }
            throw $failure;
        }
    }

    /**
     * Передаёт writer проверенные версии, связи и отзывы с точным содержимым.
     *
     * @param backup_nested_element $lesson Элемент урока.
     * @param array $reviews Проверенная опись.
     */
    private function add_reviews(backup_nested_element $lesson, array $reviews): void {
        $this->add_collection($lesson, 'reviewworks', 'reviewwork', review_archive::FIELDS['reviewwork'])
            ->set_source_array($reviews['works']);
        $this->add_collection($lesson, 'reviewattempts', 'reviewattempt', review_archive::FIELDS['reviewattempt'])
            ->set_source_array($reviews['links']);
        $decisions = $this->add_collection(
            $lesson, 'reviewdecisions', 'reviewdecision', review_archive::FIELDS['reviewdecision'], ['comment'],
        );
        $decisions->set_source_array($reviews['decisions']);
        $decisions->annotate_ids('user', 'reviewerid');
        $decisions->annotate_ids('user', 'peerrecipientid');
    }

    /** Передаёт штатному writer отдельные потоки чатов, сообщений, медиа и работ. */
    private function add_conversations(backup_nested_element $lesson): void {
        $chat = $this->add_collection($lesson, 'spchats', 'spchat', [
            'nodeid', 'ownertype', 'ownerid', 'individualuser', 'timecreated', 'publishedthroughid',
        ]);
        $chat->set_source_sql(self::CHATS_SQL, [backup::VAR_PARENTID]);
        $chat->annotate_ids('user', 'individualuser');
        $messages = $this->add_collection($lesson, 'spmessages', 'spmessage', [
            'chatid', 'userid', 'authornick', 'kind', 'body', 'passno', 'systemkind', 'operationkey', 'timecreated',
        ], ['authornick', 'body']);
        $messages->set_source_sql(self::MESSAGES_SQL, [backup::VAR_PARENTID]);
        $messages->annotate_ids('user', 'userid');
        $voices = new backup_nested_element('spvoices');
        $voice = new backup_smoothlingua_voice_element();
        $lesson->add_child($voices);
        $voices->add_child($voice);
        $voice->set_source_sql(self::VOICES_SQL, [backup::VAR_PARENTID]);
        $this->add_collection($lesson, 'spworks', 'spwork', [
            'attemptid', 'chatid', 'aftermessageid', 'proofmessageid', 'throughmessageid',
        ])->set_source_sql(self::WORKS_SQL, [backup::VAR_PARENTID]);
    }

    /** Проверяет исходный граф урока без загрузки голосовых байтов. */
    private function validate_speaking_source(int $lessonid, array &$nodes): void {
        $graph = ['chats' => $this->source_rows(self::CHATS_SQL, $lessonid)];
        $this->require_speaking_work_owners($lessonid);
        if ($graph['chats'] === []) {
            return;
        }
        $graph['messages'] = $this->source_messages($lessonid);
        $this->include_snapshot_branches($lessonid, $nodes, $graph['messages']);
        $graph['voices'] = [];
        foreach ($this->source_rows(self::VOICES_SQL, $lessonid) as $id => $voice) {
            $graph['voices'][$id] = voice_record::metadata($voice, 'backupinvalidsnapshot');
        }
        $graph['works'] = $this->source_rows(self::WORKS_SQL, $lessonid);
        $owner = self::ATTEMPT_OWNER;
        $graph['attempts'] = $this->source_rows(
            "SELECT a.id,a.nodeid,a.userid,a.iscomplete,a.timesubmitted,w.assignmentid,w.passno
               FROM {smoothlingua_attempt} a $owner
              WHERE n.lessonid = ? AND EXISTS (SELECT 1 FROM {smoothlingua_spwork} s WHERE s.attemptid = a.id)",
            $lessonid,
        );
        $graph['settings'] = $this->source_rows(
            'SELECT cfg.id,cfg.nodeid,cfg.targetkind FROM {smoothlingua_groupcfg} cfg
               JOIN {smoothlingua_node} n ON n.id = cfg.nodeid WHERE n.lessonid = ?', $lessonid,
        );
        speaking_history::validate(
            $graph + $this->source_assignments($lessonid) + ['nodes' => $nodes],
            'backupinvalidsnapshot',
        );
    }

    /** Читает метаданные назначений, аннотируемых в архиве. */
    private function source_assignments(int $lessonid): array {
        $owner = self::ASSIGNMENT_OWNER . ' WHERE n.lessonid = ?';
        return [
            'assignments' => $this->source_rows(
                "SELECT a.id,a.cfgid,a.mode,a.swaproles,a.passcount,a.currentpass FROM {smoothlingua_grpassign} a $owner",
                $lessonid,
            ),
            'roles' => $this->source_rows(
                "SELECT r.id,r.assignmentid,r.userid,r.roleindex,r.branchnodeid,r.branchname
                   FROM {smoothlingua_grprole} r JOIN {smoothlingua_grpassign} a ON a.id = r.assignmentid $owner",
                $lessonid,
            ),
            'passes' => $this->source_rows(
                "SELECT p.id,p.assignmentid,p.userid,p.passno
                   FROM {smoothlingua_grppass} p JOIN {smoothlingua_grpassign} a ON a.id = p.assignmentid $owner",
                $lessonid,
            ),
        ];
    }

    /** Читает набор метаданных по подтверждённому владельцу без двоичных полей. */
    private function source_rows(string $sql, int $lessonid): array {
        global $DB;

        return array_map(static fn(stdClass $row): array => (array) $row, $DB->get_records_sql($sql, [$lessonid]));
    }

    /** Сохраняет для проверки связи и снимок каждой строки, не собирая пользовательские тексты. */
    private function source_messages(int $lessonid): array {
        global $DB;

        $messages = [];
        $rows = $DB->get_recordset_sql(self::MESSAGES_SQL, [$lessonid]);
        try {
            foreach ($rows as $row) {
                $messages[(int) $row->id] = speaking_history::message((array) $row, 'backupinvalidsnapshot');
            }
        } finally {
            $rows->close();
        }
        return $messages;
    }

    /** Добавляет прежние ветви, которые сохранились в снимке после удаления роли. */
    private function include_snapshot_branches(int $lessonid, array &$nodes, array $messages): void {
        global $DB;

        $missing = [];
        foreach ($messages as $message) {
            foreach ($message['snapshot']['roles'] ?? [] as $role) {
                $branch = $role['branchnodeid'];
                if ($branch !== null && !isset($nodes[$branch])) {
                    $missing[$branch] = $branch;
                }
            }
        }
        foreach (array_chunk($missing, 300) as $ids) {
            foreach ($DB->get_records_list('smoothlingua_node', 'id', $ids, '', 'id,lessonid,sourceid,sourcekey') as $node) {
                if ((int) $node->lessonid !== $lessonid) {
                    throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
                }
                $this->require_source_key($node);
                $nodes[$node->id] = $node;
            }
        }
        ksort($nodes, SORT_NUMERIC);
    }

    /** Проверяет также обратные ссылки от попыток к чужому или отсутствующему чату. */
    private function require_speaking_work_owners(int $lessonid): void {
        global $DB;

        $sql = "SELECT w.id
                  FROM {smoothlingua_spwork} w
                  JOIN {smoothlingua_attempt} a ON a.id = w.attemptid
                  JOIN {smoothlingua_node} an ON an.id = a.nodeid
             LEFT JOIN {smoothlingua_spchat} c ON c.id = w.chatid
             LEFT JOIN {smoothlingua_node} cn ON cn.id = c.nodeid
                 WHERE an.lessonid = ? AND (cn.id IS NULL OR cn.lessonid <> an.lessonid)";
        if ($DB->record_exists_sql($sql, [$lessonid])) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }
    }

    /**
     * Отклоняет ответы с потерянной попыткой либо несовпадающей принадлежностью уроку.
     *
     * @param int $lessonid ID владельца истории.
     */
    private function require_history_owners(int $lessonid): void {
        global $DB;

        $sql = "SELECT r.id
                  FROM {smoothlingua_node} an
                  JOIN {smoothlingua_attempt} a ON a.nodeid = an.id
                  JOIN {smoothlingua_response} r ON r.attemptid = a.id
             LEFT JOIN {smoothlingua_node} rn ON rn.id = r.nodeid
                 WHERE an.lessonid = :attemptlesson AND (rn.id IS NULL OR rn.lessonid <> an.lessonid)
             UNION ALL
                SELECT r.id
                  FROM {smoothlingua_node} rn
                  JOIN {smoothlingua_response} r ON r.nodeid = rn.id
             LEFT JOIN {smoothlingua_attempt} a ON a.id = r.attemptid
             LEFT JOIN {smoothlingua_node} an ON an.id = a.nodeid
                 WHERE rn.lessonid = :responselesson AND (an.id IS NULL OR an.lessonid <> rn.lessonid)";
        if ($DB->record_exists_sql($sql, ['attemptlesson' => $lessonid, 'responselesson' => $lessonid])) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }
    }

    /**
     * Добавляет носитель настроек курса и привязку к фактическому физическому разделу.
     *
     * @param backup_nested_element $activity Собственное дерево деятельности.
     * @param stdClass $snapshot Проверенные владельцы под блокировками задачи.
     * @param stdClass $lesson Запись урока.
     * @return int|null ID допустимого размещения или NULL при отсутствии достоверной цепочки.
     */
    private function add_course_metadata(backup_nested_element $activity, stdClass $snapshot, stdClass $lesson): ?int {
        global $DB;

        $courseid = (int) $snapshot->courseid;
        $config = $DB->get_record('smoothlingua_coursecfg', ['courseid' => $courseid], 'id,peerreviewenabled,teacherreviewenabled,commonresultsenabled');
        $element = new backup_nested_element('courseconfig', [], ['courseid', 'configured', 'peerreviewenabled', 'teacherreviewenabled', 'commonresultsenabled']);
        $activity->add_child($element);
        $element->set_source_array([[
            'courseid' => $courseid,
            'configured' => (int) ($config !== false),
            'peerreviewenabled' => (int) ($config->peerreviewenabled ?? 0),
            'teacherreviewenabled' => (int) ($config->teacherreviewenabled ?? 0),
            'commonresultsenabled' => (int) ($config->commonresultsenabled ?? 0),
        ]]);
        $scopes = $this->scope_chain($snapshot, $lesson);
        $this->add_collection($activity, 'scopes', 'scope', ['parentid', 'kind', 'sourcetitle', 'sectionid'], ['sourcetitle'])
            ->set_source_array($scopes);
        return $scopes === [] ? null : (int) end($scopes)->id;
    }

    /**
     * Находит однозначную цепочку, сверяя её с фактическим расположением Moodle.
     *
     * @param stdClass $snapshot Проверенное размещение из задачи.
     * @param stdClass $lesson Урок со старой привязкой.
     * @return list<stdClass> Родитель и дочерний раздел в порядке применения.
     */
    private function scope_chain(stdClass $snapshot, stdClass $lesson): array {
        global $DB;

        $courseid = (int) $snapshot->courseid;
        $cm = get_coursemodule_from_id('smoothlingua', $snapshot->cmid, $courseid);
        if ($cm === false || (int) $cm->instance !== (int) $snapshot->instanceid || (int) $cm->section !== (int) $snapshot->sectionid) {
            return [];
        }
        $section = $DB->get_record('course_sections', ['id' => $cm->section, 'course' => $courseid], 'id,section,component,itemid');
        if ($section === false) {
            return [];
        }
        $candidates = $DB->get_records('smoothlingua_scope', ['courseid' => $courseid, 'sectionid' => $section->id], 'id');
        if ($lesson->scopeid !== null && isset($candidates[$lesson->scopeid])) {
            $current = $this->valid_scope($courseid, $candidates[$lesson->scopeid], $section);
            if ($current !== []) {
                return $current;
            }
            unset($candidates[$lesson->scopeid]);
        }
        $chosen = [];
        foreach ($candidates as $candidate) {
            $chain = $this->valid_scope($courseid, $candidate, $section);
            if ($chain !== []) {
                if ($chosen !== []) {
                    return [];
                }
                $chosen = $chain;
            }
        }
        return $chosen;
    }

    /**
     * Сверяет вид раздела, канонический ключ и при делегировании его владельца и родителя.
     *
     * @param int $courseid ID курса.
     * @param stdClass $scope Кандидат в привязку.
     * @param stdClass $section Физический раздел курса.
     * @return list<stdClass> Действующая цепочка либо пустой список.
     */
    private function valid_scope(int $courseid, stdClass $scope, stdClass $section): array {
        try {
            if ($scope->kind !== 'section') {
                return $this->valid_root_scope($scope, $section) ? [$scope] : [];
            }
            $parent = $this->scope_parent($courseid, $scope, $section);
            if ($parent === null || $scope->scopekey !== placement::scope_key(
                'section', text_storage::decode($scope->sourcetitle), (int) $parent->sectionid, (int) $section->id,
            )) {
                return [];
            }
            return [$parent, $scope];
        } catch (UnexpectedValueException) {
            return [];
        }
    }

    /**
     * Проверяет неделегированный корень или обычный unit.
     *
     * @param stdClass $scope Запись привязки.
     * @param stdClass $section Физический раздел курса.
     * @return bool Совпадают ли вид, родитель и ключ.
     */
    private function valid_root_scope(stdClass $scope, stdClass $section): bool {
        if ($scope->parentid !== null || !empty($section->component) || !empty($section->itemid)
                || !in_array($scope->kind, ['flat', 'unit'], true) || ($scope->kind === 'unit' && (int) $section->section <= 0)) {
            return false;
        }
        $kind = $scope->kind === 'flat' ? 'root' : 'unit';
        return $scope->scopekey === placement::scope_key($kind, text_storage::decode($scope->sourcetitle), null, (int) $section->id);
    }

    /**
     * Подтверждает делегирование Subsection и фактическую последовательность физического родителя.
     *
     * @param int $courseid ID курса.
     * @param stdClass $scope Кандидат в привязку подраздела.
     * @param stdClass $section Делегированный физический раздел.
     * @return stdClass|null Доказанная родительская привязка.
     */
    private function scope_parent(int $courseid, stdClass $scope, stdClass $section): ?stdClass {
        global $DB;

        if ($section->component !== 'mod_subsection' || (int) $section->itemid <= 0 || $scope->parentid === null) {
            return null;
        }
        $parent = $DB->get_record('smoothlingua_scope', ['id' => $scope->parentid, 'courseid' => $courseid]);
        $owner = get_coursemodule_from_instance('subsection', $section->itemid, $courseid);
        if ($parent === false || $owner === false || (int) $owner->section !== (int) $parent->sectionid || $owner->deletioninprogress) {
            return null;
        }
        $physical = $DB->get_record('course_sections', ['id' => $parent->sectionid, 'course' => $courseid],
            'id,section,component,itemid,sequence');
        if ($physical === false || !in_array((string) $owner->id, explode(',', $physical->sequence), true)
                || !$this->valid_root_scope($parent, $physical)) {
            return null;
        }
        return $parent;
    }

    /**
     * Проверяет источники, копирует внутренние байты и аннотирует ровно ID описи.
     *
     * @param stdClass $snapshot Проверенные владельцы под блокировками задачи.
     * @param array<int,stdClass> $assets Текущие медиа по ID вложения.
     * @param array|null $reviews Опись файлов сохранённых попыток.
     * @return list<array> Отсортированная опись тех же исходных записей File API.
     */
    private function export_files(stdClass $snapshot, array $assets, ?array $reviews): array {
        $files = $this->read_files((int) $snapshot->contextid, $assets) + ($reviews['files'] ?? []);
        $backupid = $this->get_backupid();
        $includefiles = $files !== [] && backup_controller_dbops::backup_includes_files($backupid);
        $verified = [];
        $manifest = [];
        foreach ($files as $file) {
            $tuple = deletion_fence::archive_file_tuple($file, (int) $snapshot->cmid, (int) $snapshot->instanceid);
            $this->require_valid_file($tuple, (int) $snapshot->contextid);
            $pathnamehash = file_storage::get_pathname_hash(
                $tuple['contextid'], $tuple['component'], $tuple['filearea'], $tuple['itemid'], $tuple['filepath'], $tuple['filename'],
            );
            if ($pathnamehash !== $file->get_pathnamehash()) {
                throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
            }
            if ($tuple['filearea'] === 'lessonasset' && $tuple['kind'] !== 'directory') {
                $this->require_asset_file($tuple, $assets[$tuple['itemid']]);
            }
            if ($includefiles && $tuple['kind'] === 'internal') {
                $media = match ($tuple['filearea']) {
                    'lessonasset' => $assets[$tuple['itemid']],
                    'attemptasset' => review_archive::media($reviews['snapshots'][$tuple['itemid']]['files'][$tuple['filename']]),
                    default => null,
                };
                $this->verify_file_bytes($file, $tuple, $media, $verified);
            }
            $manifest[] = $tuple;
        }
        usort($manifest, static fn(array $a, array $b): int => [
            $a['contextid'], $a['component'], $a['filearea'], $a['itemid'], $a['filepath'], $a['filename'], $a['kind'], $a['fileid'],
        ] <=> [
            $b['contextid'], $b['component'], $b['filearea'], $b['itemid'], $b['filepath'], $b['filename'], $b['kind'], $b['fileid'],
        ]);
        foreach ($manifest as $tuple) {
            backup_structure_dbops::insert_backup_ids_record($backupid, 'file', $tuple['fileid']);
        }
        return $manifest;
    }

    /**
     * Выбирает все intro и ровно две ожидаемые строки каждого текущего lessonasset.
     *
     * @param int $contextid ID контекста деятельности.
     * @param array<int,stdClass> $assets Текущие медиа по ID вложения.
     * @return stored_file[] Логические источники архива.
     */
    private function read_files(int $contextid, array $assets): array {
        $storage = get_file_storage();
        $files = $storage->get_area_files($contextid, 'mod_smoothlingua', 'intro');
        foreach (array_chunk(array_keys($assets), 200) as $assetids) {
            $rows = $storage->get_area_files($contextid, 'mod_smoothlingua', 'lessonasset', $assetids);
            $members = [];
            foreach ($rows as $file) {
                $assetid = (int) $file->get_itemid();
                $filename = $file->get_filename();
                if (!isset($assets[$assetid]) || $file->get_filepath() !== '/'
                        || ($filename !== '.' && $filename !== $assets[$assetid]->filename)) {
                    throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
                }
                $members[$assetid][$filename] = true;
            }
            foreach ($assetids as $assetid) {
                $filename = $assets[$assetid]->filename;
                if ($filename === '.' || !isset($members[$assetid]['.'], $members[$assetid][$filename])) {
                    throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
                }
            }
            $files += $rows;
        }
        return $files;
    }

    /**
     * Проверяет допустимые ключ, вид записи и метаданные содержимого.
     *
     * @param array $tuple Типизированная строка File API без раскрытия внешнего reference.
     * @param int $contextid ID подтверждённого контекста деятельности.
     */
    private function require_valid_file(array $tuple, int $contextid): void {
        $path = $tuple['filepath'];
        $name = $tuple['filename'];
        $directory = $tuple['kind'] === 'directory';
        if ($tuple['fileid'] <= 0 || $tuple['contextid'] !== $contextid || $tuple['component'] !== 'mod_smoothlingua'
                || !in_array($tuple['filearea'], ['intro', 'lessonasset', 'attemptasset'], true)
                || ($tuple['filearea'] === 'intro' && $tuple['itemid'] !== 0)
                || ($tuple['filearea'] === 'lessonasset' && ($tuple['itemid'] <= 0 || $tuple['kind'] === 'alias'))
                || !str_starts_with($path, '/') || !str_ends_with($path, '/') || param::PATH->clean($path) !== $path
                || $name === '' || $name === '$@NULL@$' || ($directory ? $name !== '.' : param::FILE->clean($name) !== $name)
                || !preg_match('/\A[a-f0-9]{40}\z/', $tuple['contenthash']) || $tuple['filesize'] < 0) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }
        if ($directory && ($tuple['contenthash'] !== sha1('') || $tuple['filesize'] !== 0 || $tuple['reference'] !== null)) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }
    }

    /**
     * Сверяет логическое вложение с его текущим медиа.
     *
     * @param array $tuple Типизированная строка внутреннего файла.
     * @param stdClass $asset Метаданные медиа текущей ревизии.
     */
    private function require_asset_file(array $tuple, stdClass $asset): void {
        if ($tuple['kind'] !== 'internal' || $tuple['status'] !== 0 || $tuple['mimetype'] === null || $tuple['mimetype'] === ''
                || $asset->filesize === null || $tuple['filesize'] !== (int) $asset->filesize
                || $tuple['contenthash'] !== $asset->contenthash) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет каждый уникальный blob и MIME каждого учебного вложения.
     *
     * @param stored_file $file Точная исходная запись.
     * @param array $tuple Метаданные этой записи.
     * @param stdClass|null $media Вложение с ожидаемым типом медиа.
     * @param array<string,int> $verified Уже проверенные в этой активности хеши и размеры.
     */
    private function verify_file_bytes(stored_file $file, array $tuple, ?stdClass $media, array &$verified): void {
        $hash = $tuple['contenthash'];
        if (!isset($verified[$hash])) {
            $this->verify_backup_copy($file);
            $verified[$hash] = $tuple['filesize'];
        }
        if ($verified[$hash] !== $tuple['filesize']) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }
        if ($media !== null) {
            $path = backup_file_manager::get_backup_storage_base_dir($this->get_backupid()) . '/'
                . backup_file_manager::get_backup_content_file_location($hash);
            try {
                $mimetype = staging::safe_mimetype($media, $path);
            } catch (UnexpectedValueException) {
                throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
            }
            if ($mimetype !== $tuple['mimetype']) {
                throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
            }
        }
    }

    /**
     * Требует, чтобы штатная временная копия содержала подтверждённые байты.
     *
     * @param stored_file $file Внутренний файл из описи.
     */
    private function verify_backup_copy(stored_file $file): void {
        $backupid = $this->get_backupid();
        $hash = $file->get_contenthash();
        $path = backup_file_manager::get_backup_storage_base_dir($backupid) . '/'
            . backup_file_manager::get_backup_content_file_location($hash);
        try {
            backup_file_manager::copy_file_moodle2backup($backupid, $file->get_id());
        } catch (file_exception $exception) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua', previous: $exception);
        }
        if (!is_file($path) || filesize($path) !== (int) $file->get_filesize() || file_storage::hash_from_path($path) !== $hash) {
            throw new moodle_exception('backupinvalidsnapshot', 'mod_smoothlingua');
        }
    }
}
