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

namespace mod_smoothlingua\local\backup;

use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\speaking\roles;
use moodle_exception;
use UnexpectedValueException;

/**
 * Проверяет связи истории в исходных ID, независимо от известных пропусков Moodle.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class speaking_history {
    /** @var array<int,array<int,int>> Исходная позиция по ID назначения и участника. */
    private array $members = [];
    /** @var array<int,array<int,array>> Исходные ветви по позиции. */
    private array $positions = [];
    /** @var array<int,array<int,array<int,true>>> Подтвержденные проходы участников. */
    private array $passes = [];
    /** @var array<int,array> Проверенные чаты. */
    private array $chats = [];
    /** @var array<int,int> Указатели на родительские цели в текущем дереве. */
    private array $parents = [];

    /** @param string $error Языковой ключ для стороны архива. */
    private function __construct(private readonly string $error) {
    }

    /**
     * Проверяет полный граф с подтвержденными владельцами урока.
     *
     * @param array $graph Индексы нод, размещений, составов, проходов, чатов, сообщений, аудио и работ.
     * @param string $error Языковой ключ для вызывающей стороны.
     */
    public static function validate(array $graph, string $error): void {
        $validator = new self($error);
        $validator->index_assignments($graph['roles'], $graph['passes']);
        $validator->index_placements($graph['placements']);
        $validator->validate_chats($graph);
        $validator->validate_messages($graph);
        $validator->validate_voices($graph['voices'], $graph['messages']);
        $validator->validate_works($graph['works'], $graph['attempts'], $graph['messages']);
    }

    /**
     * Проверяет содержимое одного сообщения и оставляет только доказательства его связей.
     *
     * @param array $row Поля в точном исходном представлении DML.
     * @param string $error Языковой ключ для стороны архива.
     * @return array Доказанные поля без пользовательского текста и ника.
     */
    public static function message(array $row, string $error): array {
        $validator = new self($error);
        $kind = $row['kind'] ?? null;
        $nick = $row['authornick'] ?? null;
        $body = $row['body'] ?? null;
        $userid = $validator->optionalid($row['userid'] ?? null);
        $pass = $validator->optionalid($row['passno'] ?? null);
        $systemkind = $row['systemkind'] ?? null;
        $op = $row['operationkey'] ?? null;
        if (!is_string($nick) || !mb_check_encoding($nick, 'UTF-8') || str_contains($nick, "\0")
                || mb_strlen($nick, 'UTF-8') > 255 || !in_array($kind, ['system', 'text', 'voice'], true)
                || ($kind === 'voice') !== ($body === null)) {
            $validator->invalid();
        }
        $snapshot = null;
        if ($kind === 'system') {
            if ($userid !== null || $pass === null || !in_array($systemkind, ['initial', 'roleswap'], true)
                    || $op !== 'roles:' . $pass || !is_string($body)) {
                $validator->invalid();
            }
            $snapshot = $validator->decode_snapshot($body);
        } else {
            if ($userid === null || $systemkind !== null || !is_string($op)
                    || preg_match('/\Auser:' . $userid . ':[0-9a-f]{32}\z/', $op) !== 1) {
                $validator->invalid();
            }
            if ($kind === 'text' && (!is_string($body) || !mb_check_encoding($body, 'UTF-8')
                    || str_contains($body, "\0") || str_contains($body, "\r")
                    || preg_match('/(*UCP)\A\s*\z/u', $body) === 1 || mb_strlen($body, 'UTF-8') > 10000)) {
                $validator->invalid();
            }
        }
        return [
            'chatid' => $validator->number($row['chatid'] ?? null, 1), 'userid' => $userid, 'passno' => $pass,
            'kind' => $kind, 'systemkind' => $systemkind, 'operationkey' => $op, 'snapshot' => $snapshot,
            'timecreated' => $validator->number($row['timecreated'] ?? null),
        ];
    }

    /** Проверяет единственное точное представление снимка в v3. */
    private function decode_snapshot(string $body): array {
        try {
            $snapshot = roles::decode($body);
            $ordered = ['mode' => $snapshot['mode'], 'roles' => []];
            foreach ($snapshot['roles'] as $role) {
                $ordered['roles'][] = [
                    'userid' => $role['userid'], 'nickname' => $role['nickname'], 'roleindex' => $role['roleindex'],
                    'branchnodeid' => $role['branchnodeid'], 'branchname' => $role['branchname'],
                ];
            }
            if (roles::encode($ordered) === $body) {
                return $snapshot;
            }
        } catch (UnexpectedValueException) {
            $this->invalid();
        }
        $this->invalid();
    }

    /** Собирает область сопоставлений по аннотированным ролям и сохранённым проходам. */
    private function index_assignments(array $roles, array $passes): void {
        foreach ($roles as $role) {
            $assignment = $this->number($role['assignmentid'] ?? null, 1);
            $user = $this->number($role['userid'] ?? null, 1);
            $position = $this->number($role['roleindex'] ?? null, 1);
            if (isset($this->members[$assignment][$user]) || isset($this->positions[$assignment][$position])) {
                $this->invalid();
            }
            $this->members[$assignment][$user] = $position;
            $this->positions[$assignment][$position] = $role;
        }
        foreach ($passes as $pass) {
            $assignment = $this->number($pass['assignmentid'] ?? null, 1);
            $number = $this->number($pass['passno'] ?? null, 1);
            $user = $this->number($pass['userid'] ?? null, 1);
            if (!isset($this->members[$assignment][$user]) || isset($this->passes[$assignment][$number][$user])) {
                $this->invalid();
            }
            $this->passes[$assignment][$number][$user] = true;
        }
    }

    /** Вычисляет родительскую цель по текущим размещениям, включая вложенные ветви. */
    private function index_placements(array $placements): void {
        $targets = [];
        foreach ($placements as $id => $row) {
            $node = $this->number($row['nodeid'] ?? null, 1);
            $parent = $this->optionalid($row['parentid'] ?? null);
            if ($parent !== null && !array_key_exists($parent, $targets)) {
                $this->invalid();
            }
            $target = $parent === null ? 0 : $targets[$parent];
            if ($target === 0 && ($row['nodetype'] ?? null) === 'variants') {
                $target = $node;
            }
            $targets[$id] = $target;
            $this->parents[$node] = $target;
        }
    }

    /** Проверяет тип, владельца, единственность чата и источник общего среза. */
    private function validate_chats(array $graph): void {
        $seen = [];
        foreach ($graph['chats'] as $id => $row) {
            $node = $this->number($row['nodeid'] ?? null, 1);
            $owner = $this->number($row['ownerid'] ?? null, 1);
            $individual = $this->optionalid($row['individualuser'] ?? null);
            $type = $row['ownertype'] ?? null;
            $through = $this->optionalid($row['publishedthroughid'] ?? null);
            $this->number($row['timecreated'] ?? null);
            if (!isset($graph['nodes'][$node]) || !in_array($type, ['individual', 'joint'], true)
                    || isset($seen[$node][$type][$owner])) {
                $this->invalid();
            }
            if ($type === 'individual') {
                if ($through !== null || $owner !== $individual) {
                    $this->invalid();
                }
            } else {
                if ($individual !== null) {
                    $this->invalid();
                }
                $this->validate_joint_chat($node, $owner, $graph);
                $this->boundary($graph['messages'], $id, $through);
            }
            $seen[$node][$type][$owner] = true;
            $this->chats[$id] = ['nodeid' => $node, 'ownerid' => $owner, 'ownertype' => $type];
        }
    }

    /** Подтверждает цель назначения, владеющую совместным чатом. */
    private function validate_joint_chat(int $node, int $owner, array $graph): void {
        $assignment = $graph['assignments'][$owner] ?? [];
        $cfgid = $this->number($assignment['cfgid'] ?? null, 1);
        $setting = $graph['settings'][$cfgid] ?? [];
        $target = $this->number($setting['nodeid'] ?? null, 1);
        $kind = $setting['targetkind'] ?? null;
        if (!isset($graph['nodes'][$target]) || !in_array($kind, ['speaking', 'variants'], true)
                || !in_array($assignment['mode'] ?? null, ['pair', 'group'], true)
                || $this->number($assignment['currentpass'] ?? null, 1) > $this->number($assignment['passcount'] ?? null, 1)
                || ($kind === 'speaking' && $target !== $node)
                || ($kind === 'variants' && ($target === $node
                    || (isset($this->parents[$node]) && $this->parents[$node] !== $target)))) {
            $this->invalid();
        }
    }

    /** Подтверждает принадлежность авторства, прохода и ключа операции. */
    private function validate_messages(array $graph): void {
        $keys = [];
        foreach ($graph['messages'] as $row) {
            $chatid = $row['chatid'];
            $chat = $this->chats[$chatid] ?? null;
            if ($chat === null || isset($keys[$chatid][$row['operationkey']])) {
                $this->invalid();
            }
            $keys[$chatid][$row['operationkey']] = true;
            if ($chat['ownertype'] === 'individual') {
                if ($row['passno'] !== null || $row['userid'] !== $chat['ownerid']) {
                    $this->invalid();
                }
                continue;
            }
            $assignment = $graph['assignments'][$chat['ownerid']];
            $pass = $row['passno'];
            if ($pass === null || $pass > $this->number($assignment['currentpass'], 1)) {
                $this->invalid();
            }
            if ($row['kind'] === 'system') {
                $this->validate_snapshot($row, $chat['ownerid'], $graph);
            } else if (!isset($this->passes[$chat['ownerid']][$pass][$row['userid']])) {
                $this->invalid();
            }
        }
    }

    /** Сверяет режим, состав и сохранившиеся исходные ветви канонического снимка. */
    private function validate_snapshot(array $row, int $owner, array $graph): void {
        $assignment = $graph['assignments'][$owner];
        $setting = $graph['settings'][$assignment['cfgid']];
        $rotates = $this->number($assignment['swaproles'] ?? null) === 1;
        $agreement = $setting['targetkind'] === 'speaking' && !$rotates;
        if ($row['snapshot']['mode'] !== ($agreement ? 'agreement' : 'distribution')) {
            $this->invalid();
        }
        foreach ($row['snapshot']['roles'] as $role) {
            $branch = $role['branchnodeid'];
            $index = $role['roleindex'];
            $initial = $this->members[$owner][$role['userid']] ?? null;
            $position = $this->positions[$owner][$index] ?? null;
            if ($initial === null || !isset($this->passes[$owner][$row['passno']][$role['userid']])
                    || ($branch !== null && !isset($graph['nodes'][$branch]))
                    || ($position !== null && !$this->matches_branch($position, $role))) {
                $this->invalid();
            }
            $expected = $rotates ? cycle::role_index($initial, $row['passno'], $this->number($assignment['passcount'], 2)) : $initial;
            if ($index !== $expected) {
                $this->invalid();
            }
        }
    }

    /** Сравнивает известные исходные значения, сохраняя пустую подпись и NULL отдельно. */
    private function matches_branch(array $position, array $role): bool {
        try {
            return $this->optionalid($position['branchnodeid'] ?? null) === $role['branchnodeid']
                && text_storage::decode($position['branchname'] ?? null) === $role['branchname'];
        } catch (UnexpectedValueException) {
            $this->invalid();
        }
    }

    /** Требует ровно одного ребёнка у каждого звукового сообщения. */
    private function validate_voices(array $voices, array $messages): void {
        $children = [];
        foreach ($voices as $voice) {
            $parent = $voice['messageid'];
            if (isset($children[$parent]) || ($messages[$parent]['kind'] ?? null) !== 'voice') {
                $this->invalid();
            }
            $children[$parent] = true;
        }
        foreach ($messages as $id => $message) {
            if ($message['kind'] === 'voice' && !isset($children[$id])) {
                $this->invalid();
            }
        }
    }

    /** Проверяет исходные связи попытки независимо от решения Moodle о пользователе. */
    private function validate_works(array $works, array $attempts, array $messages): void {
        $seen = [];
        foreach ($works as $row) {
            $attemptid = $this->number($row['attemptid'] ?? null, 1);
            $chatid = $this->number($row['chatid'] ?? null, 1);
            $attempt = $attempts[$attemptid] ?? [];
            $chat = $this->chats[$chatid] ?? null;
            $user = $this->number($attempt['userid'] ?? null, 1);
            $pass = $this->optionalid($attempt['passno'] ?? null);
            $owner = $this->optionalid($attempt['assignmentid'] ?? null);
            if (isset($seen[$attemptid]) || $chat === null || $chat['nodeid'] !== $this->number($attempt['nodeid'] ?? null, 1)) {
                $this->invalid();
            }
            if ($chat['ownertype'] === 'individual') {
                if ($chat['ownerid'] !== $user || $owner !== null || $pass !== null) {
                    $this->invalid();
                }
            } else if ($chat['ownerid'] !== $owner || $pass === null || !isset($this->passes[$owner][$pass][$user])) {
                $this->invalid();
            }
            $seen[$attemptid] = true;
            $this->validate_proof($row, $attempt, $chatid, $messages, $user, $pass);
        }
    }

    /** Проверяет срезы и собственное доказательство принятой попытки. */
    private function validate_proof(array $row, array $attempt, int $chat, array $messages, int $user, ?int $pass): void {
        $after = $this->optionalid($row['aftermessageid'] ?? null);
        $through = $this->optionalid($row['throughmessageid'] ?? null);
        $proof = $this->optionalid($row['proofmessageid'] ?? null);
        $this->boundary($messages, $chat, $after);
        $this->boundary($messages, $chat, $through);
        $complete = $this->number($attempt['iscomplete'] ?? null);
        $submitted = $attempt['timesubmitted'] ?? null;
        if ($complete === 0 && $submitted === null && $proof === null && $through === null) {
            return;
        }
        if ($complete !== 1 || $submitted === null || $proof === null || $through === null
                || $proof > $through || ($after !== null && $after >= $proof)) {
            $this->invalid();
        }
        $this->number($submitted);
        $message = $messages[$proof] ?? null;
        if ($message === null || $message['chatid'] !== $chat || $message['userid'] !== $user
                || $message['passno'] !== $pass || !in_array($message['kind'], ['text', 'voice'], true)) {
            $this->invalid();
        }
    }

    /** Подтверждает существующий исходный ID в том же чате. */
    private function boundary(array $messages, int $chat, ?int $id): void {
        if ($id !== null && ($messages[$id]['chatid'] ?? null) !== $chat) {
            $this->invalid();
        }
    }

    /** Сохраняет отсутствие ссылки отдельно от неверного идентификатора. */
    private function optionalid(mixed $value): ?int {
        return $value === null ? null : $this->number($value, 1);
    }

    /** Проверяет границу нативного целого без приведения произвольной строки. */
    private function number(mixed $value, int $min = 0): int {
        if (is_string($value) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) === 1) {
            $value = filter_var($value, FILTER_VALIDATE_INT);
        }
        if (!is_int($value) || $value < $min) {
            $this->invalid();
        }
        return $value;
    }

    /** Возвращает ошибку соответствующей стороны архива. */
    private function invalid(): never {
        throw new moodle_exception($this->error, 'mod_smoothlingua');
    }
}
