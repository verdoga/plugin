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

namespace mod_smoothlingua\local\speaking;

use mod_smoothlingua\local\content\identity;
use cm_info;
use core\exception\moodle_exception;
use core\lock\lock_config;
use mod_smoothlingua\completion\custom_completion;
use mod_smoothlingua\event\speaking_action;
use mod_smoothlingua\event\speaking_chat_created;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\task\process_review_source;
use stdClass;

/**
 * Принимает команды речевой практики и читает порции авторизованной истории.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class conversation {
    private const int PAGE_SIZE = 50;

    /**
     * Читает метаданные в пределах проверенного доступа и одного исключающего курсора.
     *
     * @param array $scope Проверенный AccessScope.
     * @param int|null $after Новый курсор, включая 0 для ранее пустого чата.
     * @param int|null $before Курсор к более ранней части истории.
     * @return array{messages:list<stdClass>,hasmore:bool,oldest:?int,newest:?int} Порция по возрастанию ID.
     */
    public static function history(array $scope, ?int $after = null, ?int $before = null): array {
        global $DB;
        if (($after !== null && ($before !== null || $after < 0)) || ($before !== null && $before < 1)) {
            throw new moodle_exception('invalidrequest');
        }
        if ($scope['chat'] === null) {
            return ['messages' => [], 'hasmore' => false, 'oldest' => null, 'newest' => null];
        }

        $where = 'm.chatid = :chatid';
        $params = ['chatid' => $scope['chat']->id];
        $bounds = ['after' => [$after, '>'], 'before' => [$before, '<'], 'through' => [$scope['through'], '<=']];
        foreach ($bounds as $name => [$value, $comparison]) {
            if ($value !== null) {
                $where .= " AND m.id $comparison :$name";
                $params[$name] = $value;
            }
        }
        $order = $after === null ? 'DESC' : 'ASC';
        $sql = "SELECT m.id, m.userid, m.authornick, m.kind, m.body, m.passno, m.systemkind, m.timecreated,
                       v.mimetype, v.durationms
                  FROM {smoothlingua_spmsg} m
             LEFT JOIN {smoothlingua_spvoice} v ON v.messageid = m.id
                 WHERE $where
              ORDER BY m.id $order";
        $messages = self::read_primary(
            static fn(): array => array_values($DB->get_records_sql($sql, $params, 0, self::PAGE_SIZE + 1)),
        );
        $hasmore = count($messages) > self::PAGE_SIZE;
        if ($hasmore) {
            array_pop($messages);
        }
        if ($after === null) {
            $messages = array_reverse($messages);
        }
        return [
            'messages' => $messages, 'hasmore' => $hasmore,
            'oldest' => $messages === [] ? null : (int) $messages[0]->id,
            'newest' => $messages === [] ? null : (int) $messages[array_key_last($messages)]->id,
        ];
    }

    /**
     * Разрешает предварительную обработку голоса для открытого прохода или точного старого повтора.
     *
     * @param array $scope Проверенный AccessScope.
     * @param int|null $passno Предъявленный проход.
     * @param string $operation Ключ сетевого повтора.
     * @return bool Применимость дорогостоящей проверки.
     */
    public static function can_verify_send(array $scope, ?int $passno, string $operation): bool {
        if ($scope['readtier'] === 'common' || !self::valid_operation($operation)) {
            return false;
        }
        if ($scope['canwrite'] && ($scope['role']['passno'] ?? null) === $passno) {
            return true;
        }
        $prior = self::message_operation($scope, $operation);
        return $prior !== null && $prior->kind === 'voice' && self::saved_pass($prior) === $passno;
    }

    /**
     * Возвращает авторизованное состояние без проверки голосовой записи и без мутаций.
     *
     * @param array $scope Ранее проверенный AccessScope.
     * @param string $reason Причина pass, attempt или context.
     * @return array Результат устаревшей команды.
     */
    public static function stale_result(array $scope, string $reason): array {
        if (!in_array($reason, ['pass', 'attempt', 'context'], true)) {
            throw new moodle_exception('invalidrequest');
        }
        [$fresh, $readable] = access::for_action(
            $scope['cm'],
            $scope['identity']['nodeid'],
            $scope['userid'],
            $scope['assignment']['assignmentid'] ?? null,
            $scope['chat'] === null ? null : (int) $scope['chat']->id,
        );
        return self::result($fresh, $readable, 'stale', $readable && $fresh['canwrite'] ? $reason : 'context');
    }

    /**
     * Принимает send, done или redo после повторной проверки под общими блокировками.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $nodeid Постоянная нода.
     * @param int $userid Автор из сеанса Moodle.
     * @param int|null $assignmentid Назначение совместного чата.
     * @param int|null $chatid Устойчивый адрес, если предъявлен.
     * @param array $command Развёрнутая команда Send, Done или Redo.
     * @return array Результат Result со свежим допуском и каноническими ссылками.
     */
    public static function act(cm_info $cm, int $nodeid, int $userid, ?int $assignmentid, ?int $chatid, array $command): array {
        global $DB, $USER;
        if ($userid !== (int) $USER->id) {
            self::deny();
        }
        $command = self::normalize($command, $assignmentid !== null);
        $course = deletion_fence::lock_course((int) $cm->course, 3, 30);
        if ($course === false) {
            self::busy();
        }
        $lesson = false;
        $assignment = false;
        try {
            $sourcekey = self::read_primary(static function () use ($DB, $cm, $nodeid, $userid, $assignmentid, $chatid): string {
                [$scope] = access::for_action($cm, $nodeid, $userid, $assignmentid, $chatid);
                return $DB->get_field('smoothlingua_lesson', 'sourcekey', [
                    'id' => $scope['lessonid'], 'courseid' => $cm->course,
                ], MUST_EXIST);
            });
            $lesson = lock_config::get_lock_factory('mod_smoothlingua_import')->get_lock(identity::lesson_lock_key((int) $cm->course, $sourcekey), 3, 30);
            if ($lesson === false) {
                self::busy();
            }
            if ($assignmentid !== null) {
                $assignment = cycle::lock_assignment($assignmentid);
                if ($assignment === false) {
                    self::busy();
                }
            }
            $result = self::act_locked($cm, $nodeid, $userid, $assignmentid, $chatid, $command);
        } finally {
            if ($assignment !== false) {
                $assignment->release();
            }
            if ($lesson !== false) {
                $lesson->release();
            }
            $course->release();
        }
        if ($command['action'] === 'done' && $result['recordid'] !== null) {
            if ($result['status'] === 'applied') {
                self::refresh_completion((int) $cm->id, $userid);
            }
            process_review_source::after_acceptance($result['recordid']);
        }
        return $result;
    }

    /** Разбирает команду и проверяет текст либо уже проверенные метаданные до блокировок. */
    private static function normalize(array $command, bool $joint): array {
        $action = $command['action'] ?? null;
        $operation = $command['operation'] ?? null;
        $passno = $command['passno'] ?? null;
        if (!is_string($operation) || !self::valid_operation($operation) || !array_key_exists('passno', $command)
                || ($joint ? (!is_int($passno) || $passno < 1) : $passno !== null)) {
            throw new moodle_exception('invalidrequest');
        }
        if ($action === 'send') {
            return self::normalize_send($command);
        }
        $field = match ($action) {
            'done' => 'workid',
            'redo' => 'acceptedid',
            default => throw new moodle_exception('invalidrequest'),
        };
        if (count($command) !== 4 || !is_int($command[$field] ?? null) || $command[$field] < ($action === 'done' ? 0 : 1)) {
            throw new moodle_exception('invalidrequest');
        }
        return $command;
    }

    /** Сохраняет исходные пробелы и нормализует только переводы строк обычного текста. */
    private static function normalize_send(array $command): array {
        if (count($command) !== 5 || !array_key_exists('text', $command) || !array_key_exists('voice', $command)
                || !(($command['voice'] === null && is_string($command['text']))
                    || ($command['text'] === null && is_array($command['voice'])))) {
            throw new moodle_exception('speakinginvalidmessage', 'mod_smoothlingua');
        }
        if ($command['voice'] !== null) {
            self::validate_voice($command['voice']);
            return $command;
        }
        $text = str_replace(["\r\n", "\r"], "\n", $command['text']);
        if (str_contains($text, "\0") || !mb_check_encoding($text, 'UTF-8')
                || preg_match('/(*UCP)\A\s*\z/u', $text) === 1 || \core_text::strlen($text) > 10000) {
            throw new moodle_exception('speakinginvalidmessage', 'mod_smoothlingua');
        }
        $command['text'] = $text;
        return $command;
    }

    /** Сверяет доверенную пару MIME/кодек и целостность переданных байтов без повторного пробника. */
    private static function validate_voice(array $verified): void {
        $mimetype = $verified['mimetype'] ?? null;
        $codec = $verified['codec'] ?? null;
        $length = $verified['sizebytes'] ?? null;
        $duration = $verified['durationms'] ?? null;
        if (count($verified) !== 6 || !is_string($verified['payload'] ?? null)
                || !(($mimetype === 'audio/webm' && $codec === 'opus') || ($mimetype === 'audio/mp4' && $codec === 'aac-lc'))
                || !is_int($length) || $length < 1 || strlen($verified['payload']) !== $length
                || $length > voice::storage_max_bytes()
                || !array_key_exists('durationms', $verified) || ($duration !== null && (!is_int($duration) || $duration < 0))
                || !is_string($verified['contenthash'] ?? null)
                || !hash_equals(hash('sha256', $verified['payload']), $verified['contenthash'])) {
            throw new moodle_exception('speakinginvalidvoice', 'mod_smoothlingua');
        }
    }

    /** Повторно проверяет право и применяет команду на основном подключении под общими блокировками. */
    private static function act_locked(
        cm_info $cm,
        int $nodeid,
        int $userid,
        ?int $assignmentid,
        ?int $chatid,
        array $command,
    ): array {
        global $DB;
        $transaction = $DB->is_transaction_started() ? null : $DB->start_delegated_transaction();
        try {
            [$scope, $readable] = access::for_action($cm, $nodeid, $userid, $assignmentid, $chatid);
            $outcome = self::previous_outcome($scope, $readable, $command);
            if ($outcome === null) {
                $transaction ??= $DB->start_delegated_transaction();
                $id = $command['action'] === 'send' ? self::send($scope, $command) : self::submit($scope, $command);
                $outcome = $id === null ? ['stale', 'attempt', null] : ['applied', null, $id];
            }
        } catch (\Throwable $failure) {
            $transaction?->rollback($failure);
            throw $failure;
        }
        $transaction?->allow_commit();
        [$status, $reason, $id] = $outcome;
        if ($status === 'applied') {
            $scope = access::resolve($cm, $nodeid, $userid, $assignmentid, $chatid);
        }
        return self::result($scope, $readable, $status, $reason, $id, $command['action'] === 'send');
    }

    /** Распознаёт повтор или устаревание до применения новой команды. */
    private static function previous_outcome(array $scope, bool $readable, array $command): ?array {
        $prior = self::replay($scope, $command);
        if ($prior !== null) {
            return ['replayed', null, $prior];
        }
        if (!$readable || !$scope['canwrite']) {
            return ['stale', 'context', null];
        }
        if (($scope['role']['passno'] ?? null) !== $command['passno']) {
            return ['stale', 'pass', null];
        }
        if ($command['action'] !== 'send' && !$scope['cansubmit']) {
            if (!self::owns_work($scope)) {
                self::deny();
            }
            return ['stale', 'context', null];
        }

        return null;
    }

    /** Ищет исходную команду независимо от действующего прохода и закрытия ввода. */
    private static function replay(array $scope, array $command): ?int {
        $chat = $scope['chat'];
        if ($chat === null) {
            return null;
        }
        $userid = $scope['userid'];
        $passno = $command['passno'];
        return match ($command['action']) {
            'send' => self::replay_send($scope, $command),
            'done' => submission::replay_done($chat, $userid, $passno, $command['operation'], $command['workid']),
            'redo' => submission::replay_redo($chat, $userid, $passno, $command['acceptedid']),
        };
    }

    /** Проверяет содержимое и проход повторённой отправки по сохранённому ключу. */
    private static function replay_send(array $scope, array $command): ?int {
        global $DB;
        $prior = self::message_operation($scope, $command['operation']);
        if ($prior === null) {
            return null;
        }
        $voice = $command['voice'];
        $kind = $voice === null ? 'text' : 'voice';
        if ($prior->kind !== $kind || self::saved_pass($prior) !== $command['passno'] || $prior->body !== $command['text']
                || ($voice !== null && !$DB->record_exists('smoothlingua_spvoice', [
                    'messageid' => $prior->id, 'contenthash' => $voice['contenthash'],
                ]))) {
            throw new moodle_exception('speakinginvalidmessage', 'mod_smoothlingua');
        }
        return (int) $prior->id;
    }

    /** Ищет пользовательское сообщение в доступной собственной истории. */
    private static function message_operation(array $scope, string $operation): ?stdClass {
        global $DB;
        if ($scope['chat'] === null || $scope['readtier'] === 'common') {
            return null;
        }
        $conditions = [
            'chatid' => $scope['chat']->id, 'userid' => $scope['userid'],
            'operationkey' => self::message_key($scope['userid'], $operation),
        ];
        $message = self::read_primary(
            static fn(): stdClass|false => $DB->get_record('smoothlingua_spmsg', $conditions, 'id, kind, body, passno'),
        );
        return $message === false ? null : $message;
    }

    /** Сохраняет новое сообщение, связанные голосовые данные и квитанции доставки. */
    private static function send(array $scope, array $command): int {
        global $DB;
        $role = $scope['role'];
        $chatid = self::writable_chat($scope, $command['passno']);
        $voice = $command['voice'];
        $fields = 'id,' . implode(',', \core_user\fields::get_name_fields());
        $user = $DB->get_record('user', ['id' => $scope['userid']], $fields, MUST_EXIST);
        $nickname = \core_text::substr(fullname($user), 0, 255);
        $id = (int) $DB->insert_record('smoothlingua_spmsg', [
            'chatid' => $chatid, 'userid' => $scope['userid'], 'authornick' => $nickname,
            'kind' => $voice === null ? 'text' : 'voice', 'body' => $command['text'], 'passno' => $command['passno'],
            'operationkey' => self::message_key($scope['userid'], $command['operation']), 'timecreated' => time(),
        ]);
        if ($voice !== null) {
            $DB->insert_record('smoothlingua_spvoice', $voice + ['messageid' => $id]);
        }
        foreach ($role['members'] ?? [] as $member) {
            if ($member['userid'] !== $scope['userid']) {
                notification::enqueue($id, $member['userid'], (int) $scope['cm']->id);
            }
        }
        self::record($scope, $chatid, 'sent', 'messageid', $id);
        return $id;
    }

    /** Создаёт чат с применимым снимком ролей или разрешает запись в существующий. */
    private static function writable_chat(array $scope, ?int $passno): int {
        global $DB;
        $chat = $scope['chat'];
        if ($chat !== null) {
            if (self::owns_work($scope)) {
                $state = submission::state($chat, $scope['userid'], $passno);
                if ($state['accepted'] !== null && $state['draft'] === null) {
                    throw new moodle_exception('speakingworknotready', 'mod_smoothlingua');
                }
            }
            return (int) $chat->id;
        }

        $chatid = (int) $DB->insert_record('smoothlingua_spchat', $scope['identity'] + ['timecreated' => time()]);
        $cm = $scope['cm'];
        $nodeid = $scope['identity']['nodeid'];
        speaking_chat_created::create([
            'context' => $cm->context, 'objectid' => $chatid, 'relateduserid' => $scope['userid'],
            'other' => ['result' => 'created', 'nodeid' => $nodeid, 'passno' => $passno],
        ])->trigger();
        if ($passno !== null) {
            $snapshot = cycle::speaking_role_snapshot($scope['identity']['ownerid'], $passno);
            roles::opening($cm->context, $chatid, $nodeid, $passno, $snapshot);
        }
        return $chatid;
    }

    /** Записывает новый принятый результат или открывает повтор в показанном ключе. */
    private static function submit(array $scope, array $command): ?int {
        $chat = $scope['chat'];
        if ($chat === null) {
            if ($command['action'] === 'done' && $command['workid'] === 0) {
                throw new moodle_exception('speakingworknotready', 'mod_smoothlingua');
            }
            return null;
        }
        $userid = $scope['userid'];
        $passno = $command['passno'];
        $version = $scope['publication']['contentversion'];
        $now = time();
        if ($command['action'] === 'redo') {
            $id = submission::redo($chat, $userid, $passno, $version, $command['acceptedid'], $now);
            if ($id !== null) {
                self::record($scope, (int) $chat->id, 'reopened', 'attemptid', $id);
            }
            return $id;
        }
        $epoch = ($scope['role']['passcount'] ?? 1) === 1 ? course_settings::epoch((int) $scope['cm']->course) : 0;
        $id = submission::done($chat, $userid, $passno, $version, $command['operation'], $command['workid'], $now, $epoch);
        if ($id !== null) {
            self::record($scope, (int) $chat->id, 'submitted', 'attemptid', $id);
            self::record_completion($scope, $now, $command['workid'] !== 0, $id);
            process_review_source::queue_attempt($id);
        }
        return $id;
    }

    /** Пересчитывает собственный прогресс и прогресс состава по проверенной публикации. */
    private static function record_completion(array $scope, int $now, bool $acceptedrepeat, int $attemptid): void {
        $publication = $scope['publication'];
        $role = $scope['role'];
        if ($role === null) {
            cycle::queue_refresh($publication['cmid'], $scope['userid']);
            return;
        }
        $context = $role + [
            'courseid' => $publication['courseid'], 'cmid' => $publication['cmid'],
            'lessonid' => $scope['lessonid'], 'contentid' => $publication['contentid'],
            'nodeid' => $scope['identity']['nodeid'], 'userid' => $scope['userid'],
        ];
        cycle::record_speaking_completion($scope['cm'], $publication, $context, $now, $acceptedrepeat, $attemptid);
    }

    /** Запускает быстрый пересчёт после фиксации, сохраняя штатную очередь при сбое. */
    private static function refresh_completion(int $cmid, int $userid): void {
        try {
            custom_completion::refresh($cmid, $userid);
        } catch (\Exception) {
            // Ожидающий пересчёт заново прочитает принятую работу.
        }
    }

    /** Передаёт только проверенные идентификаторы, итог и текущий проход в журнал. */
    private static function record(array $scope, int $chatid, string $result, string $field, int $id): void {
        speaking_action::create([
            'context' => $scope['cm']->context, 'objectid' => $chatid, 'relateduserid' => $scope['userid'],
            'other' => [
                'result' => $result, 'nodeid' => $scope['identity']['nodeid'],
                'passno' => $scope['role']['passno'] ?? null, $field => $id,
            ],
        ])->trigger();
    }

    /** Формирует серверные ссылки, допуск и сводку доставки в результате команды. */
    private static function result(
        array $scope,
        bool $readable,
        string $status,
        ?string $reason = null,
        ?int $id = null,
        bool $sent = false,
    ): array {
        return [
            'status' => $status, 'reason' => $reason, 'recordid' => $id, 'scope' => $readable ? $scope : null,
            'chaturl' => $readable ? access::chat_url($scope) : null, 'workurl' => access::work_url($scope),
            'delivery' => $sent && $id !== null ? self::delivery($scope, $id) : [],
        ];
    }

    /** Выдаёт сводку только автору пользовательского сообщения допущенной совместной истории. */
    private static function delivery(array $scope, int $messageid): array {
        global $DB;
        if ($scope['readtier'] !== 'assignment' || $scope['chat'] === null) {
            return [];
        }
        return self::read_primary(static function () use ($DB, $scope, $messageid): array {
            $authored = $DB->record_exists_select(
                'smoothlingua_spmsg',
                "id = :id AND chatid = :chatid AND userid = :userid AND kind IN ('text', 'voice')",
                ['id' => $messageid, 'chatid' => $scope['chat']->id, 'userid' => $scope['userid']],
            );
            return $authored ? notification::outcome($messageid) : [];
        });
    }

    /**
     * Читает данные ответа с основного подключения, сохраняя транзакцию вызывающего, если она уже есть.
     *
     * @template T
     * @param callable():T $read Чтение истории, ключа блокировки, повтора или результата доставки.
     * @return T Актуальный результат чтения.
     */
    private static function read_primary(callable $read): mixed {
        global $DB;
        if (!$DB->want_read_replica() || $DB->is_transaction_started()) {
            return $read();
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = $read();
        } catch (\Throwable $failure) {
            $transaction->rollback($failure);
        }
        $transaction->allow_commit();
        return $result;
    }

    /** Определяет, относится ли разговор к собственной ветви действующей роли. */
    private static function owns_work(array $scope): bool {
        return $scope['role'] === null || $scope['role']['branchnodeid'] === $scope['area']['branchnodeid'];
    }

    /** Проверяет форму токена, одинаковую для отправки и предварительной оценки голоса. */
    private static function valid_operation(string $operation): bool {
        return preg_match('/\A[0-9a-f]{32}\z/D', $operation) === 1;
    }

    /** Добавляет к токену отправки неизменяемый ID её автора. */
    private static function message_key(int $userid, string $operation): string {
        return "user:$userid:$operation";
    }

    /** Нормализует nullable номер прохода после чтения DML. */
    private static function saved_pass(stdClass $record): ?int {
        return $record->passno === null ? null : (int) $record->passno;
    }

    /** Сообщает о временной занятости курса, урока или назначения. */
    private static function busy(): never {
        throw new moodle_exception('temporarilyunavailable', 'mod_smoothlingua');
    }

    /** Использует общий отказ для команды без подтверждённого права. */
    private static function deny(): never {
        throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
    }
}
