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

namespace mod_smoothlingua\privacy;

use core\context\module;
use core_privacy\local\request\transform;
use core_privacy\local\request\writer;
use core_user;
use core_user\fields;
use mod_smoothlingua\local\assignment\context as assignment_context;
use mod_smoothlingua\local\player\review_snapshot;
use mod_smoothlingua\local\review\coverage;
use mod_smoothlingua\local\review\notice;
use mod_smoothlingua\local\review\route;
use mod_smoothlingua\local\review\work;

/**
 * Выгружает принадлежащие субъекту записи ручной проверки.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class review {
    /** @var string Участники с доказанной принадлежностью ноды и владельца. */
    public const string PARTICIPANTS = '
        SELECT n.lessonid, w.courseid, w.cmid, w.id AS workid, d.recipientid AS userid
          FROM {smoothlingua_reviewwork} w JOIN {smoothlingua_node} n ON n.id = w.nodeid
          JOIN {smoothlingua_reviewdecision} d ON d.workid = w.id WHERE d.recipientid > 0
         UNION
        SELECT n.lessonid, w.courseid, w.cmid, w.id AS workid, d.reviewerid AS userid
          FROM {smoothlingua_reviewwork} w JOIN {smoothlingua_node} n ON n.id = w.nodeid
          JOIN {smoothlingua_reviewdecision} d ON d.workid = w.id WHERE d.reviewerid > 0
         UNION
        SELECT n.lessonid, w.courseid, w.cmid, w.id AS workid, a.userid
          FROM {smoothlingua_reviewwork} w JOIN {smoothlingua_node} n ON n.id = w.nodeid
          JOIN {smoothlingua_reviewattempt} ra ON ra.workid = w.id
          JOIN {smoothlingua_attempt} a ON a.id = ra.attemptid
          JOIN {smoothlingua_node} an ON an.id = a.nodeid AND an.lessonid = n.lessonid
         UNION
        SELECT n.lessonid, w.courseid, w.cmid, w.id AS workid, r.userid
          FROM {smoothlingua_reviewwork} w JOIN {smoothlingua_node} n ON n.id = w.nodeid
          JOIN {smoothlingua_grpassign} g ON g.id = w.assignmentid
          JOIN {smoothlingua_groupcfg} cfg ON cfg.id = g.cfgid AND cfg.nodeid = w.nodeid
          JOIN {smoothlingua_grprole} r ON r.assignmentid = g.id
         UNION
        SELECT rn.lessonid, rn.courseid, cm.id AS cmid, rn.workid, rn.recipientid AS userid
          FROM {smoothlingua_reviewnotice} rn
          JOIN {smoothlingua} s ON s.lessonid = rn.lessonid AND s.course = rn.courseid
          JOIN {course_modules} cm ON cm.instance = s.id AND cm.course = rn.courseid
          JOIN {modules} m ON m.id = cm.module AND m.name = \'smoothlingua\'';

    /**
     * Выгружает разрешённую историю автора и собственные записи проверяющего.
     *
     * @param module $context Одобренный модульный контекст.
     * @param \stdClass $lesson Его постоянный урок.
     * @param int $userid Субъект запроса.
     */
    public static function export(module $context, \stdClass $lesson, int $userid): void {
        global $DB;
        self::export_notices($context, $lesson, $userid);
        $cm = assignment_context::visible_cm((int) $context->instanceid, (int) $lesson->courseid, $userid);
        $ids = $DB->get_fieldset_sql(
            'SELECT p.workid FROM (' . self::PARTICIPANTS . ') p
              WHERE p.lessonid = :lessonid AND p.courseid = :courseid AND p.cmid = :cmid AND p.userid = :userid
                AND p.workid IS NOT NULL
           ORDER BY p.workid',
            ['lessonid' => $lesson->id, 'courseid' => $lesson->courseid, 'cmid' => $context->instanceid, 'userid' => $userid],
        );
        foreach ($ids as $id) {
            $work = work::record((int) $id);
            if ($work === null || (int) $work->cmid !== (int) $context->instanceid
                    || (int) $work->courseid !== (int) $lesson->courseid || (int) $work->lessonid !== (int) $lesson->id) {
                continue;
            }
            $own = self::own_decisions((int) $id, $userid);
            $received = $cm === null ? null : self::received($cm, $userid, $work);
            if ($received === null && $own === []) {
                continue;
            }
            $path = [get_string('privacy:export:review', 'mod_smoothlingua'),
                get_string('privacy:export:reviewwork', 'mod_smoothlingua', $id)];
            writer::with_context($context)->export_data($path, (object) [
                'sourcekind' => $work->sourcekind,
                'timecreated' => transform::datetime($work->timecreated),
                'timemodified' => transform::datetime($work->timemodified),
                'ownpositions' => $own,
                'received' => $received,
            ]);
        }
    }

    /**
     * Выгружает квитанции адресата, включая отвязанные при удалении групповой работы.
     *
     * @param module $context Одобренный модульный контекст.
     * @param \stdClass $lesson Его постоянный урок.
     * @param int $userid Субъект запроса.
     */
    private static function export_notices(module $context, \stdClass $lesson, int $userid): void {
        global $DB;

        $records = $DB->get_recordset(notice::TABLE, [
            'courseid' => $lesson->courseid, 'lessonid' => $lesson->id, 'recipientid' => $userid,
        ], 'id', 'id, kind, status, attemptid, notificationid, timecreated, timemodified');
        $title = get_string('privacy:reviewnotices', 'mod_smoothlingua');
        $writer = writer::with_context($context);
        try {
            foreach ($records as $receipt) {
                $provider = $receipt->kind === 'peer' ? 'peerreviewcompleted' : 'teacherreviewcompleted';
                $writer->export_data([$title, (string) $receipt->id], (object) [
                    'kind' => get_string('messageprovider:' . $provider, 'mod_smoothlingua'),
                    'status' => get_string('privacy:reviewnotice' . $receipt->status, 'mod_smoothlingua'),
                    'attemptid' => (int) $receipt->attemptid,
                    'notificationid' => $receipt->notificationid === null ? null : (int) $receipt->notificationid,
                    'timecreated' => transform::datetime($receipt->timecreated),
                    'timemodified' => transform::datetime($receipt->timemodified),
                ]);
            }
        } finally {
            $records->close();
        }
    }

    /**
     * Выбирает только собственные позиции и принятые отзывы проверяющего.
     *
     * @param int $id Работа.
     * @param int $userid Субъект.
     * @return array<int, \stdClass> Поля позиций без служебных ключей.
     */
    private static function own_decisions(int $id, int $userid): array {
        global $DB;
        $rows = $DB->get_records_select(
            'smoothlingua_reviewdecision',
            'workid = :workid AND (recipientid = :recipient OR reviewerid = :reviewer)',
            ['workid' => $id, 'recipient' => $userid, 'reviewer' => $userid],
            'id',
            'id,kind,state,timequeued,timeconfirmed,comment,reviewerid',
        );
        foreach ($rows as $row) {
            $row->comment = (int) $row->reviewerid === $userid ? $row->comment : null;
            unset($row->reviewerid);
            $row->timequeued = transform::datetime($row->timequeued);
            $row->timeconfirmed = $row->timeconfirmed === null ? null : transform::datetime($row->timeconfirmed);
        }
        return array_values($rows);
    }

    /**
     * Применяет точное авторское доказательство к одобренному субъекту Privacy.
     *
     * @param \cm_info $cm Допущенный субъекту модуль.
     * @param int $userid Субъект, отличный от текущего экспортирующего администратора.
     * @param \stdClass $row Работа.
     * @return array|null Полученные субъектом данные.
     */
    private static function received(\cm_info $cm, int $userid, \stdClass $row): ?array {
        $links = work::links($row);
        $scope = work::stored_scope($row, $links);
        if (!work::matches_module($cm, $row) || $scope === null || !in_array($userid, $scope['authorids'], true)) {
            return null;
        }
        if ($scope['assignmentid'] !== null && !self::has_historical_role($scope['assignmentid'], $scope['passno'], $userid)) {
            return null;
        }
        $own = array_filter($links, static fn(\stdClass $link): bool => (int) $link->userid === $userid);
        $decisions = route::decisions($row);
        $proof = in_array($row->state, ['open', 'blocked'], true) ? work::proof($row, $links) : [];
        $result = route::inspect($cm, $row, $links, $proof, work::modes((int) $cm->course), $decisions);
        $stages = [];
        foreach ($result['stages'] as $kind => $stage) {
            $stages[$kind] = [
                'state' => $stage['state'], 'reason' => $stage['reason'],
                'confirmations' => self::received_confirmations($decisions[$kind]),
            ];
        }
        return ['attemptids' => array_keys($own), 'state' => $result['state'], 'reason' => $result['reason'], 'stages' => $stages];
    }

    /**
     * Подтверждает принадлежность сохранённой роли и прохода явному субъекту выгрузки.
     *
     * @param int $assignmentid Доказанное назначение работы.
     * @param int|null $passno Сохранённый проход.
     * @param int $userid Субъект.
     * @return bool Доказано ли участие в данном проходе.
     */
    private static function has_historical_role(int $assignmentid, ?int $passno, int $userid): bool {
        global $DB;
        return $passno !== null && $DB->record_exists_sql(
            'SELECT 1 FROM {smoothlingua_grprole} r
              JOIN {smoothlingua_grppass} p ON p.userid = r.userid AND p.assignmentid = r.assignmentid
              JOIN {smoothlingua_grpassign} a ON a.id = r.assignmentid
             WHERE r.assignmentid = :assignmentid AND r.userid = :userid AND p.passno = :passno AND p.passno <= a.currentpass',
            ['assignmentid' => $assignmentid, 'userid' => $userid, 'passno' => $passno],
        );
    }

    /**
     * Формирует полученные подтверждения в безопасных полях Privacy.
     *
     * @param array<int,\stdClass> $decisions Позиции доказанной версии.
     * @return list<array> Подписи и содержание принятых отзывов.
     */
    private static function received_confirmations(array $decisions): array {
        global $DB;
        $accepted = array_values(array_filter($decisions, coverage::is_receipt(...)));
        usort($accepted, static fn(\stdClass $a, \stdClass $b): int => [$a->timeconfirmed, $a->id] <=> [$b->timeconfirmed, $b->id]);
        $confirmations = [];
        $columns = 'id, ' . implode(', ', fields::get_name_fields());
        foreach (array_chunk($accepted, 64) as $batch) {
            $reviewers = array_unique(array_column($batch, 'reviewerid'));
            $users = $DB->get_records_list('user', 'id', $reviewers, '', $columns);
            foreach ($batch as $decision) {
                $user = $users[(int) $decision->reviewerid] ?? null;
                if ($user !== null) {
                    $confirmations[] = [
                        'displayname' => core_user::get_fullname($user), 'kind' => $decision->kind, 'comment' => $decision->comment,
                        'timeconfirmed' => transform::datetime($decision->timeconfirmed),
                    ];
                }
            }
        }
        return $confirmations;
    }

    /**
     * Выгружает проверенное содержимое собственного снимка и ожидаемые файлы.
     *
     * @param module $context Одобренный контекст.
     * @param \stdClass $attempt Собственная попытка.
     * @param list<string> $path Путь попытки в экспорте.
     */
    public static function export_snapshot(module $context, \stdClass $attempt, array $path): void {
        if ($attempt->reviewsnapshot === null) {
            return;
        }
        $attemptid = (int) $attempt->id;
        $manifest = review_snapshot::manifest($attemptid);
        $path[] = get_string('privacy:export:reviewsnapshot', 'mod_smoothlingua');
        $writer = writer::with_context($context);
        $records = [];
        $index = 0;
        foreach (review_snapshot::display($attemptid) as $record) {
            unset($record['contenthash']);
            $records[] = $record;
            if (count($records) === 64) {
                $writer->export_data([...$path, (string) ++$index], (object) ['records' => $records]);
                $records = [];
            }
        }
        if ($records !== []) {
            $writer->export_data([...$path, (string) ++$index], (object) ['records' => $records]);
        }
        $storage = get_file_storage();
        foreach ($manifest['files'] as $name => $expected) {
            $file = $storage->get_file($context->id, 'mod_smoothlingua', 'attemptasset', $attemptid, '/', $name);
            if ($file !== false && !$file->is_external_file() && (int) $file->get_userid() === (int) $attempt->userid
                    && $file->get_contenthash() === $expected['contenthash'] && $file->get_mimetype() === $expected['mimetype']
                    && (int) $file->get_filesize() === $expected['sizebytes']) {
                $writer->export_file($path, $file);
            }
        }
    }
}
