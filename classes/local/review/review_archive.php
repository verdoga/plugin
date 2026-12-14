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

namespace mod_smoothlingua\local\review;

use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\player\review_snapshot;
use mod_smoothlingua\local\player\work as player_work;
use moodle_exception;

/**
 * Описывает и проверяет исходный граф ручной проверки для формата архива v4.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class review_archive {
    /** @var array<string,list<string>> Точные списки полей строк v4. */
    public const array FIELDS = [
        'reviewwork' => [
            'courseid', 'cmid', 'nodeid', 'assignmentid', 'sourcekind', 'sourcekey', 'scopekey', 'reviewepoch', 'state',
            'peerstate', 'teacherstate', 'reason', 'peerreason', 'teacherreason', 'timecreated', 'timemodified',
        ],
        'reviewattempt' => ['workid', 'attemptid', 'requiresreview', 'peercovered', 'teachercovered'],
        'reviewdecision' => [
            'workid', 'kind', 'recipientid', 'peerrecipientid', 'reviewerid', 'state', 'comment',
            'timeconfirmed', 'operationkey', 'timequeued', 'counted',
        ],
        'attempt' => [
            'nodeid', 'userid', 'attemptno', 'iscomplete', 'ispeerreviewed', 'isteacherreviewed', 'timecreated', 'timemodified',
            'timesubmitted', 'contentversion', 'steps', 'workkind', 'assignmentid', 'passno', 'reviewepoch', 'reviewsnapshot',
        ],
        'part' => ['attemptid', 'partno', 'payload'],
        'response' => [
            'attemptid', 'nodeid', 'inputkind', 'correctunits', 'totalunits', 'timechecked', 'timecreated', 'timemodified',
            'feedback',
        ],
        'responsevalue' => [
            'responseid', 'sortindex', 'inputindex', 'choiceindex', 'placeindex', 'textvalue', 'itemlabel', 'choicelabel',
            'iscorrect',
        ],
    ];

    private const array WORK_STATES = ['open', 'blocked', 'reviewed', 'closed', 'superseded'];
    private const array STAGE_STATES = ['off', 'waiting', 'pending', 'reviewed', 'unavailable', 'cancelled'];
    private const array REASONS = [
        null, 'peer_no_pairs', 'peer_no_eligible', 'peer_access_denied', 'teacher_unavailable', 'waiting_peer',
        'already_reviewed', 'review_disabled', 'reviewer_erased', 'reviewer_unmapped', 'superseded', 'cycle_not_ready',
        'target_unavailable', 'source_unavailable', 'assignment_reassigned',
    ];

    /**
     * Считывает живые строки и файловую опись под course/lesson fence.
     *
     * @param int $courseid Курс.
     * @param int $cmid Элемент.
     * @param int $lessonid Постоянный урок.
     * @param int $contextid Модульный контекст.
     * @return array{works:array,links:array,decisions:array,snapshots:array,files:array,digest:string} Опись и её отпечаток.
     */
    public static function live(int $courseid, int $cmid, int $lessonid, int $contextid): array {
        global $DB;

        $DB->mark_tables_for_primary(
            'smoothlingua_reviewwork', 'smoothlingua_reviewattempt', 'smoothlingua_reviewdecision', 'smoothlingua_attempt',
            'smoothlingua_attemptpart', 'smoothlingua_node', 'smoothlingua_grpwork', 'smoothlingua_groupcfg',
            'smoothlingua_grpassign', 'smoothlingua_grprole', 'smoothlingua_grppass', 'smoothlingua_spwork', 'files',
        );
        $works = array_map(static fn(\stdClass $row): array => (array) $row,
            review_erasure::module_works($courseid, $cmid, $lessonid));
        $links = self::children('reviewattempt', array_keys($works));
        $decisions = self::children('reviewdecision', array_keys($works));
        $attempts = $DB->get_records_sql(
            'SELECT a.id,a.nodeid,a.userid,a.attemptno,a.timesubmitted,a.ispeerreviewed,a.isteacherreviewed,
                    a.reviewepoch,a.reviewsnapshot,w.assignmentid,w.passno,n.sourceid AS nodesourceid,
                    sp.id AS speechid,sp.chatid,sp.aftermessageid,sp.proofmessageid,sp.throughmessageid
               FROM {smoothlingua_attempt} a JOIN {smoothlingua_node} n ON n.id = a.nodeid
          LEFT JOIN {smoothlingua_grpwork} w ON w.attemptid = a.id
          LEFT JOIN {smoothlingua_spwork} sp ON sp.attemptid = a.id WHERE n.lessonid = :lessonid ORDER BY a.id',
            ['lessonid' => $lessonid],
        );
        $snapshots = self::live_snapshots($attempts);
        $files = self::live_files($contextid, $snapshots);
        $context = ['oldcourseid' => $courseid, 'oldcmid' => $cmid];
        $epoch = course_settings::stored_epoch($courseid);
        $assignmentgraph = self::live_assignments($lessonid);
        $applicability = self::live_applicability($lessonid, $links, $attempts, $snapshots);
        self::validate(
            $context, $epoch, $works, $links, $decisions,
            array_map(static fn(\stdClass $row): array => (array) $row, $attempts),
            $assignmentgraph, $DB->get_records('smoothlingua_node', ['lessonid' => $lessonid], 'id', 'id'), $applicability,
        );
        $descriptors = array_map(static fn(\stdClass $row): array => [
            (int) $row->reviewepoch, $row->reviewsnapshot, $row->speechid,
            $row->chatid, $row->aftermessageid, $row->proofmessageid, $row->throughmessageid,
        ], $attempts);
        $digest = hash('sha256', serialize([$epoch, $works, $links, $decisions, $descriptors]));
        return compact('works', 'links', 'decisions', 'snapshots', 'files', 'digest');
    }

    /**
     * Читает потомков из закрытого набора работ.
     *
     * @param string $kind Вид дочерней строки.
     * @param list<int> $workids Доказанные владельцы.
     * @return array<int,array> Строки с ID в ключе, без оперативного ключа ожидания.
     */
    private static function children(string $kind, array $workids): array {
        global $DB;
        $rows = [];
        foreach (array_chunk($workids, 200) as $part) {
            foreach ($DB->get_records_list('smoothlingua_' . $kind, 'workid', $part, 'id') as $row) {
                $fields = (array) $row;
                unset($fields['queuekey']);
                if ($kind === 'reviewdecision') {
                    $fields['peerrecipientid'] = $row->kind === 'peer' ? $row->recipientid : null;
                }
                $rows[(int) $row->id] = $fields;
            }
        }
        ksort($rows, SORT_NUMERIC);
        return $rows;
    }

    /**
     * Строит опись только тех назначений, которые ссылаются на ноды текущего урока.
     *
     * @param int $lessonid Постоянный урок.
     * @return array Доказательства принадлежности и участия.
     */
    private static function live_assignments(int $lessonid): array {
        global $DB;
        $settings = $DB->get_records_sql(
            'SELECT c.id,c.nodeid FROM {smoothlingua_groupcfg} c JOIN {smoothlingua_node} n ON n.id = c.nodeid
              WHERE n.lessonid = :lessonid',
            ['lessonid' => $lessonid],
        );
        $assignments = $DB->get_records_sql(
            'SELECT a.id,a.cfgid,a.swaproles,a.passcount,a.currentpass,a.reviewepoch,a.reviewproofkey FROM {smoothlingua_grpassign} a
               JOIN {smoothlingua_groupcfg} c ON c.id = a.cfgid JOIN {smoothlingua_node} n ON n.id = c.nodeid
              WHERE n.lessonid = :lessonid',
            ['lessonid' => $lessonid],
        );
        $graph = ['groupconfig' => $settings, 'groupassignment' => $assignments];
        foreach (['grouprole' => 'smoothlingua_grprole', 'grouppass' => 'smoothlingua_grppass'] as $kind => $table) {
            $graph[$kind] = [];
            foreach (array_chunk(array_keys($assignments), 200) as $ids) {
                $graph[$kind] += $DB->get_records_list($table, 'assignmentid', $ids, 'id');
            }
        }
        return $graph;
    }

    /**
     * Проверяет все дескрипторы одним потоковым декодером Integration.
     *
     * @param array<int,\stdClass> $attempts Строки попыток.
     * @return array<int,array> Доказанные снимки и их ожидаемые файлы.
     */
    private static function live_snapshots(array $attempts): array {
        global $DB;
        $catalogue = [];
        foreach ($attempts as $id => $attempt) {
            if ($attempt->reviewsnapshot === null) {
                if ($DB->record_exists('smoothlingua_attemptpart', ['attemptid' => $id])) {
                    self::invalid();
                }
                continue;
            }
            if ($attempt->timesubmitted === null) {
                self::invalid();
            }
            try {
                $snapshot = review_snapshot::manifest((int) $id);
            } catch (\UnexpectedValueException $failure) {
                self::invalid();
            }
            if ($snapshot['owner']['sourceid'] !== text_storage::decode($attempt->nodesourceid)) {
                self::invalid();
            }
            $catalogue[$id] = $snapshot + ['userid' => (int) $attempt->userid, 'descriptor' => $attempt->reviewsnapshot];
        }
        return $catalogue;
    }

    /**
     * Проверяет применимость точных связанных попыток по сохранённому источнику.
     *
     * @param int $lessonid Постоянный урок.
     * @param array<int,array> $links Проверяемые связи.
     * @param array<int,\stdClass> $attempts Владельцы, независимо от текущей ревизии.
     * @param array<int,array> $snapshots Проверенные снимки и их ожидаемые файлы.
     * @return array<int,bool> Применимость по ID попытки.
     */
    private static function live_applicability(int $lessonid, array $links, array $attempts, array $snapshots): array {
        global $DB;
        $applicability = [];
        foreach ($links as $link) {
            $id = self::number($link['attemptid'], 1);
            if (isset($applicability[$id])) {
                continue;
            }
            $row = $attempts[$id] ?? null;
            if ($row === null || self::number($row->timesubmitted, 1) < 1) {
                self::invalid();
            }
            if ($row->speechid !== null) {
                // Полный граф чата и происхождение сообщения подтверждает валидатор истории речи.
                if (isset($snapshots[$id]) || (int) $row->proofmessageid < 1 || (int) $row->throughmessageid < 1
                        || $DB->record_exists('smoothlingua_response', ['attemptid' => $id])) {
                    self::invalid();
                }
                $applicability[$id] = true;
            } else {
                if (!isset($snapshots[$id])) {
                    self::invalid();
                }
                $applicability[$id] = self::ordinary_applicability($id, $lessonid, $snapshots[$id]['owner']['sourceid']);
            }
        }
        return $applicability;
    }

    /**
     * Проверяет форму принятого ответа на фактически сохранённых строках.
     *
     * @param int $attemptid Принятая попытка в текущей БД.
     * @param int $lessonid Доказанный постоянный урок.
     * @param string $sourceid Идентичность формы из проверенного снимка.
     * @return bool Требуется ли ручная проверка.
     */
    public static function ordinary_applicability(int $attemptid, int $lessonid, string $sourceid): bool {
        try {
            return player_work::accepted_ordinary($attemptid, $lessonid, $sourceid)['requiresreview'];
        } catch (\UnexpectedValueException $failure) {
            self::invalid();
        }
    }

    /**
     * Проверяет область сохранённых файлов по описи снимков.
     *
     * @param int $contextid Модульный контекст.
     * @param array<int,array> $snapshots Доказанные снимки.
     * @return array<string,\stored_file> Замкнутая опись File API.
     */
    private static function live_files(int $contextid, array $snapshots): array {
        $files = get_file_storage()->get_area_files($contextid, 'mod_smoothlingua', 'attemptasset');
        $seen = [];
        foreach ($files as $file) {
            $id = (int) $file->get_itemid();
            $name = $file->get_filename();
            if ($file->is_external_file()) {
                self::invalid();
            }
            self::check_file((object) [
                'itemid' => $id, 'filename' => $name, 'kind' => $file->is_directory() ? 'directory' : 'internal',
                'userid' => (int) $file->get_userid(), 'filepath' => $file->get_filepath(), 'mimetype' => $file->get_mimetype(),
                'filesize' => (int) $file->get_filesize(), 'contenthash' => $file->get_contenthash(), 'status' => $file->get_status(),
            ], $snapshots, 'backupinvalidsnapshot');
            $seen[$id][$name] = true;
        }
        self::check_complete_files($snapshots, $seen, 'backupinvalidsnapshot');
        return $files;
    }

    /**
     * Проверяет одну запись файловой области сохранённой попытки.
     *
     * @param \stdClass $file Нормализованный логический файл.
     * @param array<int,array> $snapshots Доказанные снимки.
     * @param string $error Диагноз вызывающей стороны.
     */
    public static function check_file(\stdClass $file, array $snapshots, string $error): void {
        $snapshot = $snapshots[$file->itemid] ?? null;
        if ($snapshot === null || $snapshot['files'] === [] || $file->filepath !== '/'
                || (int) $file->userid !== $snapshot['userid']) {
            self::invalid($error);
        }
        if ($file->kind === 'directory' && $file->filename === '.') {
            return;
        }
        $expected = $snapshot['files'][$file->filename] ?? null;
        if ($expected === null || $file->kind !== 'internal' || (int) $file->status !== 0
                || (int) $file->filesize !== $expected['sizebytes'] || $file->mimetype !== $expected['mimetype']
                || $file->contenthash !== $expected['contenthash']) {
            self::invalid($error);
        }
    }

    /**
     * Проверяет наличие всех файлов и единственного корня.
     *
     * @param array<int,array> $snapshots Доказанные снимки.
     * @param array<int,array<string,true>> $seen Наблюдаемые имена в архиве.
     * @param string $error Диагноз вызывающей стороны.
     */
    public static function check_complete_files(array $snapshots, array $seen, string $error): void {
        foreach ($snapshots as $id => $snapshot) {
            if ($snapshot['files'] !== [] && (!isset($seen[$id]['.'])
                    || array_diff_key($snapshot['files'], $seen[$id]) !== [])) {
                self::invalid($error);
            }
        }
    }

    /**
     * Преобразует описание вложения к входу общего MIME-валидатора публикаций.
     *
     * @param array $file Вложение проверенного снимка.
     * @return \stdClass Минимальные данные проверки медиа.
     */
    public static function media(array $file): \stdClass {
        return (object) [
            'filename' => $file['filename'],
            'mimetype' => text_storage::encode($file['mimetype']),
            'datarole' => $file['role'],
        ];
    }

    /**
     * Проверяет граф версий, закрытые числовые ссылки и фактические покрытия.
     *
     * @param array $owner Исходные IDs курса и модуля.
     * @param int $epoch Исходное поколение курса.
     * @param array<int,array> $works Версии.
     * @param array<int,array> $links Связанные попытки.
     * @param array<int,array> $decisions Решения с декодированным комментарием.
     * @param array<int,array> $attempts Попытки и их связи.
     * @param array $assignments Состав архивного урока.
     * @param array $nodes Ноды этого постоянного урока.
     * @param array<int,bool> $applicability Доказанная применимость точных попыток.
     */
    public static function validate(
        array $owner,
        int $epoch,
        array $works,
        array $links,
        array $decisions,
        array $attempts,
        array $assignments,
        array $nodes,
        array $applicability,
    ): void {
        $membership = [];
        $rollup = $covered = [];
        foreach ($links as $link) {
            self::add_membership($link, $works, $attempts, $applicability, $membership, $rollup, $covered);
        }
        $rosters = self::rosters($assignments);
        $authors = [];
        $keys = [];
        foreach ($works as $id => $work) {
            self::check_work($work, $owner, $epoch, $nodes);
            $members = $membership[$id] ?? [];
            if (!in_array(true, $members, true)) {
                self::invalid();
            }
            $authors[$id] = self::check_identity($work, array_keys($members), $attempts, $assignments, $rosters);
            if (isset($keys[$work['sourcekey']])) {
                self::invalid();
            }
            $keys[$work['sourcekey']] = true;
        }
        [$proof, $pending] = self::validate_receipts($decisions, $works, $authors);
        foreach ($works as $id => $work) {
            self::check_completion($work, (int) $id, $membership[$id], $proof[$id] ?? [], $pending[$id] ?? [],
                $covered[$id] ?? [], $rollup);
        }
        foreach ($attempts as $id => $attempt) {
            if (self::number($attempt['reviewepoch'], 0) > $epoch) {
                self::invalid();
            }
            foreach (['peer', 'teacher'] as $kind) {
                if (self::flag($attempt['is' . $kind . 'reviewed']) !== (int) !empty($rollup[$id][$kind])) {
                    self::invalid();
                }
            }
        }
        foreach ($assignments['groupassignment'] ?? [] as $assignment) {
            if (self::number(((array) $assignment)['reviewepoch'] ?? null, 0) > $epoch) {
                self::invalid();
            }
        }
    }

    /**
     * Индексирует доказанное членство и учитывает только применённое покрытие.
     *
     * @param array $link Связь.
     * @param array $works Исходные версии.
     * @param array $attempts Исходные попытки.
     * @param array<int,bool> $applicability Фактические значения сохранённых источников.
     * @param array $membership Индекс состава версии.
     * @param array $rollup Единственное фактическое покрытие каждой стадии попытки.
     * @param array $covered Фактические покрытия по версии.
     */
    private static function add_membership(
        array $link,
        array $works,
        array $attempts,
        array $applicability,
        array &$membership,
        array &$rollup,
        array &$covered,
    ): void {
        $workid = self::number($link['workid'], 1);
        $attemptid = self::number($link['attemptid'], 1);
        $work = $works[$workid] ?? null;
        $attempt = $attempts[$attemptid] ?? null;
        if ($work === null || $attempt === null || isset($membership[$workid][$attemptid])
                || self::number($attempt['timesubmitted'] ?? null, 1) < 1) {
            self::invalid();
        }
        $requires = self::flag($link['requiresreview']);
        if (!isset($applicability[$attemptid]) || (bool) $requires !== $applicability[$attemptid]) {
            self::invalid();
        }
        $membership[$workid][$attemptid] = (bool) $requires;
        foreach (['peer', 'teacher'] as $kind) {
            if (self::flag($link[$kind . 'covered']) === 1) {
                if ($requires !== 1 || $work[$kind . 'state'] !== 'reviewed' || isset($rollup[$attemptid][$kind])) {
                    self::invalid();
                }
                $rollup[$attemptid][$kind] = $workid;
                $covered[$workid][$kind] = true;
            }
        }
    }

    /**
     * Сверяет фактические стадии и унаследованное покрытие именно этого набора попыток.
     *
     * @param array $work Доказанная работа.
     * @param int $id Исходный ID версии.
     * @param array<int,bool> $members Применимость участников версии.
     * @param array<string,true> $proof Засчитанные подтверждения этой версии.
     * @param array<string,true> $pending Ожидающие позиции этой версии.
     * @param array<string,true> $covered Стадии с применённым покрытием этой версии.
     * @param array<int,array<string,int>> $rollup Единственное фактическое покрытие каждой стадии попытки.
     */
    private static function check_completion(
        array $work,
        int $id,
        array $members,
        array $proof,
        array $pending,
        array $covered,
        array $rollup,
    ): void {
        $applicable = array_keys(array_filter($members));
        $completed = false;
        foreach (['peer', 'teacher'] as $kind) {
            $state = $work[$kind . 'state'];
            if (($state === 'reviewed') !== isset($proof[$kind]) || ($state === 'reviewed') !== isset($covered[$kind])
                    || ($state === 'pending') !== isset($pending[$kind])) {
                self::invalid();
            }
            if ($work[$kind . 'reason'] === 'already_reviewed') {
                if ($state !== 'off' || $applicable === []) {
                    self::invalid();
                }
                foreach ($applicable as $attemptid) {
                    if (($rollup[$attemptid][$kind] ?? $id) >= $id) {
                        self::invalid();
                    }
                }
                $completed = true;
            }
            $completed = $completed || $state === 'reviewed';
        }
        if ($work['state'] === 'reviewed' && !$completed) {
            self::invalid();
        }
    }

    /**
     * Проверяет границы версии и допустимые переходы в архивном представлении.
     *
     * @param array $work Работа.
     * @param array $owner Курс и CM архива.
     * @param int $epoch Поколение курса.
     * @param array $nodes Ноды урока.
     */
    private static function check_work(array $work, array $owner, int $epoch, array $nodes): void {
        if (self::number($work['courseid'], 1) !== $owner['oldcourseid']
                || self::number($work['cmid'], 1) !== $owner['oldcmid'] || !isset($nodes[self::number($work['nodeid'], 1)])
                || self::number($work['reviewepoch'], 1) > $epoch || !in_array($work['state'], self::WORK_STATES, true)
                || self::number($work['timemodified'], 0) < self::number($work['timecreated'], 0)
                || !in_array($work['reason'], self::REASONS, true)) {
            self::invalid();
        }
        if (($work['state'] === 'open') !== in_array('pending', [$work['peerstate'], $work['teacherstate']], true)
                || $work['peerstate'] === 'waiting'
                || ($work['teacherstate'] === 'waiting' && $work['peerstate'] !== 'pending')) {
            self::invalid();
        }
        foreach (['peer', 'teacher'] as $kind) {
            if (!in_array($work[$kind . 'state'], self::STAGE_STATES, true)
                    || !in_array($work[$kind . 'reason'], self::REASONS, true)) {
                self::invalid();
            }
        }
    }

    /**
     * Индексирует авторов и сохранённые проходы составов.
     *
     * @param array $assignments Архивный граф назначений.
     * @return array{roles:array,passes:array} Доказательства состава по точному назначению.
     */
    private static function rosters(array $assignments): array {
        $roles = $passes = [];
        foreach ($assignments['grouprole'] ?? [] as $row) {
            $row = (array) $row;
            $roles[(int) $row['assignmentid']][(int) $row['userid']] = true;
        }
        foreach ($assignments['grouppass'] ?? [] as $row) {
            $row = (array) $row;
            $passes[(int) $row['assignmentid']][(int) $row['userid']][(int) $row['passno']] = true;
        }
        return compact('roles', 'passes');
    }

    /**
     * Сравнивает восстановимую область личной попытки или полного цикла с исходным ключом.
     *
     * @param array $work Работа.
     * @param list<int> $ids Её точные попытки.
     * @param array $attempts Архивные попытки.
     * @param array $assignments Архивные настройки.
     * @param array $rosters Сохранённые авторы и проходы.
     * @return array<int,true> Авторы, исключённые из решений.
     */
    private static function check_identity(array $work, array $ids, array $attempts, array $assignments, array $rosters): array {
        if ($ids === [] || !in_array($work['sourcekind'], ['attempt', 'cycle'], true)) {
            self::invalid();
        }
        $nodeid = (int) $work['nodeid'];
        $assignmentid = self::optional_number($work['assignmentid']);
        $authorid = $pass = null;
        if ($work['sourcekind'] === 'attempt') {
            $attempt = $attempts[$ids[0]];
            if (count($ids) !== 1 || $assignmentid !== null || (int) $attempt['nodeid'] !== $nodeid
                    || ((int) $attempt['reviewepoch'] === 0 && in_array($work['state'], ['open', 'blocked'], true))
                    || ((int) $attempt['reviewepoch'] !== 0 && (int) $attempt['reviewepoch'] !== (int) $work['reviewepoch'])) {
                self::invalid();
            }
            $assignmentid = self::optional_number($attempt['assignmentid']);
            $authorid = self::number($attempt['userid'], 1);
            $pass = self::optional_number($attempt['passno']);
            $authors = [$authorid => true];
            if ($assignmentid !== null) {
                $assignment = (array) ($assignments['groupassignment'][$assignmentid] ?? []);
                if ((int) ($assignment['swaproles'] ?? 1) !== 0 || $pass !== 1
                        || empty($rosters['roles'][$assignmentid][$authorid])
                        || empty($rosters['passes'][$assignmentid][$authorid][$pass])) {
                    self::invalid();
                }
            }
        } else {
            $authors = self::check_cycle($work, $ids, $attempts, $assignments, $rosters);
        }
        $scopekey = identity::scopekey((int) $work['courseid'], (int) $work['cmid'], $nodeid, $assignmentid, $authorid, $pass);
        if ($scopekey !== $work['scopekey'] || identity::sourcekey($scopekey, $ids) !== $work['sourcekey']) {
            self::invalid();
        }
        return $authors;
    }

    /**
     * Проверяет сохранённый состав полного цикла и точные связи выбранных попыток.
     *
     * @param array $work Работа.
     * @param list<int> $ids Точный набор входов версии.
     * @param array $attempts Архивные попытки.
     * @param array $assignments Архивные настройки.
     * @param array $rosters Состав и проходы.
     * @return array<int,true> Все авторы, включая участников только по материалам.
     */
    private static function check_cycle(array $work, array $ids, array $attempts, array $assignments, array $rosters): array {
        $assignmentid = self::number($work['assignmentid'], 1);
        $assignment = (array) ($assignments['groupassignment'][$assignmentid] ?? []);
        $cfg = (array) ($assignments['groupconfig'][$assignment['cfgid'] ?? 0] ?? []);
        $authors = $rosters['roles'][$assignmentid] ?? [];
        $passcount = (int) ($assignment['passcount'] ?? 0);
        if ((int) ($assignment['swaproles'] ?? 0) !== 1 || $passcount < 2 || count($authors) !== $passcount
                || (int) ($assignment['currentpass'] ?? 0) !== $passcount
                || (int) ($cfg['nodeid'] ?? 0) !== (int) $work['nodeid']) {
            self::invalid();
        }
        foreach ($authors as $userid => $unused) {
            if (count($rosters['passes'][$assignmentid][$userid] ?? []) !== $passcount
                    || array_diff(range(1, $passcount), array_keys($rosters['passes'][$assignmentid][$userid])) !== []) {
                self::invalid();
            }
        }
        $slots = [];
        foreach ($ids as $id) {
            $attempt = $attempts[$id];
            $userid = (int) $attempt['userid'];
            $pass = (int) $attempt['passno'];
            $nodeid = (int) $attempt['nodeid'];
            if ((int) $attempt['assignmentid'] !== $assignmentid || !isset($authors[$userid])
                    || empty($rosters['passes'][$assignmentid][$userid][$pass]) || isset($slots[$userid][$pass][$nodeid])) {
                self::invalid();
            }
            $slots[$userid][$pass][$nodeid] = true;
        }
        $pin = $assignment['reviewproofkey'] ?? null;
        if ($pin !== null) {
            sort($ids, SORT_NUMERIC);
            if (!identity::is_digest($pin) || ($pin === hash('sha256', json_encode([1, $ids], JSON_THROW_ON_ERROR))
                    && (int) $assignment['reviewepoch'] !== (int) $work['reviewepoch'])) {
                self::invalid();
            }
        }
        return $authors;
    }

    /**
     * Сверяет позиции, утверждённые отзывы и доказательства завершения стадий.
     *
     * @param array $decisions Решения.
     * @param array $works Версии.
     * @param array $authors Авторы версий.
     * @return array Засчитанные факты по версии и стадии.
     */
    private static function validate_receipts(array $decisions, array $works, array $authors): array {
        $slots = $proof = $pending = [];
        foreach ($decisions as $decision) {
            $id = self::number($decision['workid'], 1);
            $kind = $decision['kind'];
            $work = $works[$id] ?? null;
            $recipient = self::number($decision['recipientid'], 0);
            $reviewer = self::optional_number($decision['reviewerid']);
            if ($work === null || !in_array($kind, ['peer', 'teacher'], true)
                    || ($kind === 'peer' ? ($recipient < 1 || $recipient !== self::optional_number($decision['peerrecipientid']))
                        : ($recipient !== 0 || $decision['peerrecipientid'] !== null))
                    || isset($slots[$id][$kind][$recipient]) || isset($authors[$id][$recipient]) || isset($authors[$id][$reviewer])
                    || !in_array($decision['state'], ['pending', 'reviewed', 'removed'], true)) {
                self::invalid();
            }
            $slots[$id][$kind][$recipient] = true;
            self::check_receipt($decision, $work, $reviewer, $recipient);
            if (self::flag($decision['counted']) === 1) {
                $proof[$id][$kind] = true;
            }
            if ($decision['state'] === 'pending') {
                $pending[$id][$kind] = true;
            }
        }
        return [$proof, $pending];
    }

    /**
     * Проверяет канонический комментарий и допустимые поля позиции.
     *
     * @param array $row Решение.
     * @param array $work Его работа.
     * @param int|null $reviewer Проверяющий.
     * @param int $recipient Получатель.
     */
    private static function check_receipt(array $row, array $work, ?int $reviewer, int $recipient): void {
        $queued = self::number($row['timequeued'], 0);
        $counted = self::flag($row['counted']) === 1;
        $stage = $work[$row['kind'] . 'state'];
        if ($row['state'] === 'reviewed') {
            if ($reviewer === null || ($row['kind'] === 'peer' && $reviewer !== $recipient)
                    || !identity::is_digest($row['operationkey']) || self::number($row['timeconfirmed'], 1) < $queued
                    || ($counted && $stage !== 'reviewed')) {
                self::invalid();
            }
            if ($row['comment'] !== null) {
                try {
                    if (confirmation::normalize_comment($row['comment']) !== $row['comment']) {
                        self::invalid();
                    }
                } catch (\invalid_parameter_exception) {
                    self::invalid();
                }
            }
        } else if ($reviewer !== null || $row['operationkey'] !== null || $row['timeconfirmed'] !== null
                || $row['comment'] !== null || $counted || ($row['state'] === 'pending' && $stage !== 'pending')) {
            self::invalid();
        }
    }

    /**
     * Сопоставляет поля архивной строки между предварительным и штатным проходом.
     *
     * @param array $row Строка XML до сопоставления собственника.
     * @return string Отпечаток точных значений и имён полей.
     */
    public static function row_digest(array $row): string {
        ksort($row, SORT_STRING);
        return hash('sha256', serialize($row));
    }

    /**
     * Требует каноническое целое в пределах поддерживаемого диапазона.
     *
     * @param mixed $value Значение поля.
     * @param int $minimum Нижняя граница.
     * @return int Проверенное число.
     */
    public static function number(mixed $value, int $minimum): int {
        if ((!is_int($value) && (!is_string($value) || !preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value)))
                || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]) === false) {
            self::invalid();
        }
        return (int) $value;
    }

    /**
     * Проверяет необязательный положительный идентификатор.
     *
     * @param mixed $value Значение поля.
     * @return int|null Идентификатор.
     */
    private static function optional_number(mixed $value): ?int {
        return $value === null ? null : self::number($value, 1);
    }

    /**
     * Проверяет двоичное поле.
     *
     * @param mixed $value Значение поля.
     * @return int Флаг.
     */
    private static function flag(mixed $value): int {
        if (!in_array($value, [0, 1, '0', '1'], true)) {
            self::invalid();
        }
        return (int) $value;
    }

    /**
     * Останавливает обработку при отсутствии замкнутого доказательства.
     *
     * @param string $error Диагноз архива.
     */
    private static function invalid(string $error = 'restoreinvalidarchive'): never {
        throw new moodle_exception($error, 'mod_smoothlingua');
    }
}
