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

use context_module;
use JsonException;
use mod_smoothlingua\event\speaking_action;
use stdClass;
use UnexpectedValueException;

/**
 * Хранит снимки распределения в истории совместной речевой работы.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class roles {
    /**
     * Записывает роли текущего прохода при создании чата в транзакции отправки.
     *
     * @param context_module $context Контекст элемента курса.
     * @param int $chatid Новый совместный чат.
     * @param int $nodeid Постоянная нода чата.
     * @param int $passno Текущий проход.
     * @param array $snapshot Снимок RoleSnapshot.
     */
    public static function opening(context_module $context, int $chatid, int $nodeid, int $passno, array $snapshot): void {
        self::write($context, $chatid, $nodeid, $passno, 'initial', self::encode($snapshot));
    }

    /**
     * Записывает новые роли во всех совместных чатах в транзакции перехода.
     *
     * @param context_module $context Контекст элемента курса.
     * @param int $assignmentid Назначение, которое сменило проход.
     * @param int $passno Новый проход.
     * @param array $snapshot Снимок RoleSnapshot.
     */
    public static function advanced(context_module $context, int $assignmentid, int $passno, array $snapshot): void {
        global $DB;
        $body = self::encode($snapshot);
        $sql = "SELECT c.id, c.nodeid
                  FROM {smoothlingua_spchat} c
                  JOIN {smoothlingua_node} n ON n.id = c.nodeid
                  JOIN {smoothlingua_grpassign} a ON a.id = c.ownerid
                  JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
                  JOIN {smoothlingua_node} target ON target.id = cfg.nodeid AND target.lessonid = n.lessonid
                  JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                  JOIN {smoothlingua} s ON s.lessonid = l.id AND s.course = l.courseid
                  JOIN {course_modules} cm ON cm.instance = s.id AND cm.course = l.courseid
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'smoothlingua'
                 WHERE cm.id = :cmid AND c.ownerid = :assignmentid AND c.ownertype = 'joint'";
        $chats = $DB->get_records_sql($sql, ['cmid' => $context->instanceid, 'assignmentid' => $assignmentid]);
        foreach ($chats as $chat) {
            self::write($context, (int) $chat->id, (int) $chat->nodeid, $passno, 'roleswap', $body);
        }
    }

    /**
     * Проверяет снимок и кодирует его для сохранения в служебной записи.
     *
     * @param array $snapshot Снимок RoleSnapshot.
     * @return string JSON без локализованных подписей.
     * @throws UnexpectedValueException Неверная форма или кодировка снимка.
     */
    public static function encode(array $snapshot): string {
        self::validate($snapshot);
        try {
            return json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new UnexpectedValueException('Invalid role snapshot', 0, $exception);
        }
    }

    /**
     * Декодирует и проверяет сохранённый снимок для вывода, Privacy API и восстановления.
     *
     * @param string $body Тело служебного сообщения.
     * @return array Снимок RoleSnapshot.
     * @throws UnexpectedValueException Неверный JSON или форма снимка.
     */
    public static function decode(string $body): array {
        try {
            $object = json_decode($body, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UnexpectedValueException('Invalid role snapshot', 0, $exception);
        }
        if (!$object instanceof stdClass || !is_array($object->roles ?? null)) {
            throw new UnexpectedValueException('Invalid role snapshot');
        }

        $snapshot = get_object_vars($object);
        foreach ($snapshot['roles'] as $index => $role) {
            if (!$role instanceof stdClass) {
                throw new UnexpectedValueException('Invalid role snapshot');
            }
            $snapshot['roles'][$index] = get_object_vars($role);
        }
        self::validate($snapshot);
        return $snapshot;
    }

    /** Проверяет форму и строго возрастающие позиции снимка. */
    private static function validate(array $snapshot): void {
        if (count($snapshot) !== 2 || !in_array($snapshot['mode'] ?? null, ['agreement', 'distribution'], true)
                || !is_array($snapshot['roles'] ?? null) || !array_is_list($snapshot['roles'])
                || ($snapshot['mode'] === 'agreement' && $snapshot['roles'] !== [])) {
            throw new UnexpectedValueException('Invalid role snapshot');
        }
        $seen = [];
        $previous = 0;
        foreach ($snapshot['roles'] as $role) {
            if (!self::valid_role($role) || $role['roleindex'] <= $previous || isset($seen[$role['userid']])) {
                throw new UnexpectedValueException('Invalid role snapshot');
            }
            $previous = $role['roleindex'];
            $seen[$role['userid']] = true;
        }
    }

    /** Проверяет обязательные поля и типы строки роли. */
    private static function valid_role(mixed $role): bool {
        return is_array($role)
            && count($role) === 5
            && is_int($role['userid'] ?? null) && $role['userid'] > 0
            && is_int($role['roleindex'] ?? null) && $role['roleindex'] > 0
            && is_string($role['nickname'] ?? null)
            && array_key_exists('branchnodeid', $role)
            && ($role['branchnodeid'] === null || (is_int($role['branchnodeid']) && $role['branchnodeid'] > 0))
            && array_key_exists('branchname', $role)
            && ($role['branchname'] === null || is_string($role['branchname']));
    }

    /** Добавляет одну служебную запись и одно событие для чата и прохода. */
    private static function write(
        context_module $context,
        int $chatid,
        int $nodeid,
        int $passno,
        string $kind,
        string $body,
    ): void {
        global $DB;
        $key = "roles:$passno";
        if ($DB->record_exists('smoothlingua_spmsg', ['chatid' => $chatid, 'operationkey' => $key])) {
            return;
        }
        $messageid = (int) $DB->insert_record('smoothlingua_spmsg', [
            'chatid' => $chatid, 'authornick' => get_string('pluginname', 'mod_smoothlingua'),
            'kind' => 'system', 'body' => $body, 'passno' => $passno,
            'systemkind' => $kind, 'operationkey' => $key, 'timecreated' => time(),
        ]);
        speaking_action::create([
            'context' => $context, 'objectid' => $chatid,
            'other' => ['result' => 'roles_applied', 'nodeid' => $nodeid, 'passno' => $passno, 'messageid' => $messageid],
        ])->trigger();
    }
}
