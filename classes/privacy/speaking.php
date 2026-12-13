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
use mod_smoothlingua\local\speaking\roles;
use stdClass;
use UnexpectedValueException;

/**
 * Экспортирует и стирает принадлежащую субъекту часть переписки.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class speaking {
    /** @var int Размер порции чатов при обработке стирания. */
    private const int CHAT_BATCH = 200;

    /**
     * Экспортирует собственные чаты, сообщения, сведения о ролях и доставке.
     *
     * @param module $context Одобренный контекст.
     * @param int $lessonid Постоянный урок этого модуля.
     * @param int $userid Субъект выгрузки.
     */
    public static function export(module $context, int $lessonid, int $userid): void {
        global $DB;

        $heading = get_string('privacy:export:speakingchats', 'mod_smoothlingua');
        $scope = 'nodeid IN (SELECT id FROM {smoothlingua_node} WHERE lessonid = :lessonid)';
        $chats = $DB->get_recordset_select(
            'smoothlingua_spchat',
            "$scope AND ownertype = :individual AND ownerid = :userid",
            ['lessonid' => $lessonid, 'individual' => 'individual', 'userid' => $userid],
            'id',
            'id, nodeid, ownertype, ownerid, timecreated',
        );
        try {
            foreach ($chats as $chat) {
                $chat->timecreated = transform::datetime($chat->timecreated);
                writer::with_context($context)->export_data([$heading, (string) $chat->id], $chat);
            }
        } finally {
            $chats->close();
        }
        self::export_messages($context, $lessonid, $userid, $heading);
        self::export_roles($context, $lessonid, $userid, $heading);
        self::export_receipts($context, $lessonid, $userid);
    }

    /**
     * Экспортирует авторские сообщения с метаданными и передаёт запись отдельно.
     *
     * @param module $context Одобренный контекст.
     * @param int $lessonid Постоянный урок.
     * @param int $userid Субъект выгрузки.
     * @param string $heading Заголовок раздела чатов.
     */
    private static function export_messages(module $context, int $lessonid, int $userid, string $heading): void {
        global $DB;

        $sql = "SELECT m.id, m.chatid, m.userid, m.authornick, m.kind, m.body, m.passno, m.timecreated,
                       c.nodeid, c.ownertype, c.ownerid, v.id AS voiceid, v.mimetype, v.codec, v.durationms,
                       v.sizebytes, v.contenthash
                  FROM {smoothlingua_spmsg} m
                  JOIN {smoothlingua_spchat} c ON c.id = m.chatid
                  JOIN {smoothlingua_node} n ON n.id = c.nodeid
             LEFT JOIN {smoothlingua_spvoice} v ON v.messageid = m.id
                 WHERE n.lessonid = :lessonid AND m.userid = :userid AND m.kind IN ('text', 'voice')
              ORDER BY m.id";
        $messages = $DB->get_recordset_sql($sql, ['lessonid' => $lessonid, 'userid' => $userid]);
        try {
            foreach ($messages as $message) {
                $path = [$heading, (string) $message->chatid, (string) $message->id];
                if ($message->voiceid !== null) {
                    $message->voicefilename = self::export_voice($context, $path, $message);
                }
                $message->timecreated = transform::datetime($message->timecreated);
                writer::with_context($context)->export_data($path, $message);
            }
        } finally {
            $messages->close();
        }
    }

    /**
     * Экспортирует исходную голосовую запись без промежуточного файла в Moodle File API.
     *
     * @param module $context Одобренный контекст.
     * @param list<string> $path Путь сообщения в выгрузке.
     * @param stdClass $message Одобренное авторское сообщение с метаданными voice.
     * @return string Имя экспортированного файла.
     */
    private static function export_voice(module $context, array $path, stdClass $message): string {
        global $DB;

        $extension = match ($message->mimetype) {
            'audio/webm' => 'webm',
            'audio/mp4' => 'm4a',
            default => throw new UnexpectedValueException('Invalid speaking voice metadata.'),
        };
        $filename = (int) $message->id . '.' . $extension;
        $payload = $DB->get_field('smoothlingua_spvoice', 'payload', [
            'id' => $message->voiceid,
            'messageid' => $message->id,
        ], MUST_EXIST);
        writer::with_context($context)->export_custom_file($path, $filename, $payload);
        return $filename;
    }

    /**
     * Экспортирует строку субъекта из каждого его снимка ролей и время сообщения.
     *
     * @param module $context Одобренный контекст.
     * @param int $lessonid Постоянный урок.
     * @param int $userid Субъект выгрузки.
     * @param string $heading Заголовок раздела чатов.
     */
    private static function export_roles(module $context, int $lessonid, int $userid, string $heading): void {
        global $DB;

        $sql = "SELECT m.id, m.chatid, m.body, m.passno, m.systemkind, m.timecreated
                  FROM {smoothlingua_spmsg} m
                  JOIN {smoothlingua_spchat} c ON c.id = m.chatid
                  JOIN {smoothlingua_node} n ON n.id = c.nodeid
                  JOIN {smoothlingua_grprole} r ON r.assignmentid = c.ownerid AND r.userid = :userid
                 WHERE c.ownertype = :joint AND n.lessonid = :lessonid AND m.kind = :system
              ORDER BY m.id";
        $params = ['userid' => $userid, 'joint' => 'joint', 'lessonid' => $lessonid, 'system' => 'system'];
        $messages = $DB->get_recordset_sql($sql, $params);
        try {
            foreach ($messages as $message) {
                $snapshot = roles::decode($message->body);
                foreach ($snapshot['roles'] as $role) {
                    if ($role['userid'] !== $userid) {
                        continue;
                    }
                    $data = (object) [
                        'chatid' => (int) $message->chatid,
                        'messageid' => (int) $message->id,
                        'passno' => (int) $message->passno,
                        'systemkind' => $message->systemkind,
                        'timecreated' => transform::datetime($message->timecreated),
                        'role' => $role,
                    ];
                    $path = [$heading, (string) $message->chatid, (string) $message->id];
                    writer::with_context($context)->export_data($path, $data);
                }
            }
        } finally {
            $messages->close();
        }
    }

    /**
     * Экспортирует квитанции получателя без содержимого сообщений.
     *
     * @param module $context Одобренный контекст.
     * @param int $lessonid Постоянный урок.
     * @param int $userid Субъект выгрузки.
     */
    private static function export_receipts(module $context, int $lessonid, int $userid): void {
        global $DB;

        $sql = "SELECT d.id, d.messageid, d.recipientid, d.cmid, d.status, d.notificationid, d.timecreated, d.timemodified
                  FROM {smoothlingua_spnotify} d
                  JOIN {smoothlingua_spmsg} m ON m.id = d.messageid
                  JOIN {smoothlingua_spchat} c ON c.id = m.chatid
                  JOIN {smoothlingua_node} n ON n.id = c.nodeid
                 WHERE n.lessonid = :lessonid AND d.cmid = :cmid AND d.recipientid = :userid
              ORDER BY d.id";
        $params = ['lessonid' => $lessonid, 'cmid' => $context->instanceid, 'userid' => $userid];
        $receipts = $DB->get_recordset_sql($sql, $params);
        $heading = get_string('privacy:export:speakingnotifications', 'mod_smoothlingua');
        try {
            foreach ($receipts as $receipt) {
                $receipt->timecreated = transform::datetime($receipt->timecreated);
                $receipt->timemodified = transform::datetime($receipt->timemodified);
                writer::with_context($context)->export_data([$heading, (string) $receipt->id], $receipt);
            }
        } finally {
            $receipts->close();
        }
    }

    /**
     * Стирает личные данные из совместных чатов с проверенными связями.
     *
     * @param int $lessonid Постоянный урок под блокировками с транзакцией вызывающего.
     * @param list<int> $userids Субъекты, чьи строки spwork уже удалены.
     */
    public static function erase_joint(int $lessonid, array $userids): void {
        global $DB;

        [$authors, $authorparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'chatauthor');
        [$roles, $roleparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'chatrole');
        $sql = "SELECT c.id, c.publishedthroughid
                  FROM {smoothlingua_spchat} c
                  JOIN {smoothlingua_node} n ON n.id = c.nodeid
                 WHERE n.lessonid = :lessonid AND c.ownertype = :joint AND c.id > :cursor
                   AND (EXISTS (SELECT 1 FROM {smoothlingua_spmsg} m WHERE m.chatid = c.id AND m.userid $authors)
                        OR EXISTS (SELECT 1 FROM {smoothlingua_grprole} r
                                    WHERE r.assignmentid = c.ownerid AND r.userid $roles))
              ORDER BY c.id";
        $params = ['lessonid' => $lessonid, 'joint' => 'joint', 'cursor' => 0] + $authorparams + $roleparams;
        do {
            $chats = $DB->get_records_sql($sql, $params, 0, self::CHAT_BATCH);
            foreach ($chats as $chat) {
                self::erase_joint_chat($chat, $userids);
                $params['cursor'] = (int) $chat->id;
            }
        } while (count($chats) === self::CHAT_BATCH);
    }

    /**
     * Исправляет сохраняемые ссылки и стирает записи выбранных участников.
     *
     * @param stdClass $chat Совместный чат этого урока.
     * @param list<int> $userids Субъекты удаления.
     */
    private static function erase_joint_chat(stdClass $chat, array $userids): void {
        global $DB;

        $chatid = (int) $chat->id;
        [$users, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'erasedauthor');
        $params['chatid'] = $chatid;
        $erased = "chatid = :chatid AND userid $users";
        $messages = "SELECT id FROM {smoothlingua_spmsg} WHERE $erased";
        if ($DB->record_exists_select('smoothlingua_spmsg', $erased, $params)) {
            self::repair_chat_boundaries($chat, $users, $params);
            $DB->delete_records_subquery('smoothlingua_spnotify', 'messageid', 'id', $messages, $params);
            $DB->delete_records_subquery('smoothlingua_spvoice', 'messageid', 'id', $messages, $params);
            $DB->delete_records_select('smoothlingua_spmsg', $erased, $params);
        }
        $allmessages = 'SELECT id FROM {smoothlingua_spmsg} WHERE chatid = :chatid';
        $DB->delete_records_select('smoothlingua_spnotify', "messageid IN ($allmessages) AND recipientid $users", $params);
        self::erase_roles($chatid, $userids);
    }

    /**
     * Сужает подтверждённые срезы до последнего сохраняемого сообщения в их пределах.
     *
     * @param stdClass $chat Совместный чат этого урока.
     * @param string $users Предикат IN из Moodle DML для субъектов удаления.
     * @param array $params Именованные параметры предиката и ID чата.
     */
    private static function repair_chat_boundaries(stdClass $chat, string $users, array $params): void {
        global $DB;

        if ($chat->publishedthroughid !== null) {
            $old = (int) $chat->publishedthroughid;
            $boundary = self::surviving_boundary($old, $users, $params);
            if ($boundary !== $old) {
                $DB->set_field('smoothlingua_spchat', 'publishedthroughid', $boundary, ['id' => $chat->id]);
            }
        }
        foreach (['aftermessageid', 'throughmessageid'] as $field) {
            $sql = "SELECT w.id, w.$field AS boundary
                      FROM {smoothlingua_spwork} w
                      JOIN {smoothlingua_spmsg} m ON m.id = w.$field AND m.chatid = w.chatid
                     WHERE w.chatid = :chatid AND m.userid $users";
            $works = $DB->get_recordset_sql($sql, $params);
            try {
                foreach ($works as $work) {
                    $boundary = self::surviving_boundary((int) $work->boundary, $users, $params);
                    $DB->set_field('smoothlingua_spwork', $field, $boundary, ['id' => $work->id]);
                }
            } finally {
                $works->close();
            }
        }
    }

    /**
     * Находит ближайшую сохраняемую границу в том же чате.
     *
     * @param int $previous Последний допустимый ID до удаления.
     * @param string $users Предикат IN из Moodle DML для субъектов удаления.
     * @param array $params Именованные параметры предиката и ID чата.
     * @return int|null Последний сохраняемый ID внутри среза.
     */
    private static function surviving_boundary(int $previous, string $users, array $params): ?int {
        global $DB;

        $id = $DB->get_field_select(
            'smoothlingua_spmsg',
            'MAX(id)',
            "chatid = :chatid AND id <= :boundary AND (userid IS NULL OR NOT (userid $users))",
            $params + ['boundary' => $previous],
        );
        return $id === false || $id === null ? null : (int) $id;
    }

    /**
     * Удаляет выбранные строки снимков с сохранением времени, режима и остальных ролей.
     *
     * @param int $chatid Совместный чат.
     * @param list<int> $userids Субъекты удаления.
     */
    private static function erase_roles(int $chatid, array $userids): void {
        global $DB;

        $messages = $DB->get_records('smoothlingua_spmsg', ['chatid' => $chatid, 'kind' => 'system'], 'id', 'id, body');
        foreach ($messages as $message) {
            $snapshot = roles::decode($message->body);
            $remaining = array_filter($snapshot['roles'], static fn(array $role): bool => !in_array($role['userid'], $userids, true));
            if (count($remaining) !== count($snapshot['roles'])) {
                $snapshot['roles'] = array_values($remaining);
                $DB->set_field('smoothlingua_spmsg', 'body', roles::encode($snapshot), ['id' => $message->id]);
            }
        }
    }
}
