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

namespace mod_smoothlingua\local\speaking;

use core\exception\moodle_exception;
use mod_smoothlingua\local\assignment\assignment_fixture;

require_once(__DIR__ . '/../assignment/assignment_fixture.php');

/**
 * Создаёт текстовые сценарии чата с настоящими зачислениями, группами и публикацией.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait speaking_fixture {
    use assignment_fixture;

    /** Контекст страницы устанавливает проверяемый вход Moodle, а не письмо о зачислении. */
    protected function setUp(): void {
        parent::setUp();
        set_config('sendcoursewelcomemessage', ENROL_DO_NOT_SEND_EMAIL, 'enrol_manual');
    }

    /** Настраивает активный совместный состав через штатную форму назначения. */
    private function make_assignment(int $target, array $users, bool $swaproles = false): int {
        $this->setUser($this->teacherid);
        $group = $this->assignment_group($users);
        $mode = count($users) === 2 ? 'pair' : 'group';
        $result = $this->apply_assignment($this->assignment_command($target, $mode, [$group], $swaproles));
        self::assertSame('saved', $result['status']);
        self::assertCount(1, $result['bindings']);
        return (int) $result['bindings'][0]['assignmentid'];
    }

    /** Возвращает разрешённый контекст с актуальным Moodle CM. */
    private function scope(int $userid, int $nodeid, ?int $assignmentid = null, ?int $chatid = null): array {
        $this->setUser($userid);
        return access::resolve($this->assignment_cm($userid), $nodeid, $userid, $assignmentid, $chatid);
    }

    /** Выполняет команду в Moodle-сеансе её автора. */
    private function act(int $userid, int $nodeid, array $command, ?int $assignmentid = null, ?int $chatid = null): array {
        $this->setUser($userid);
        return conversation::act($this->assignment_cm($userid), $nodeid, $userid, $assignmentid, $chatid, $command);
    }

    /** Собирает точную команду отправки пользовательского текста. */
    private function send_command(string $text, ?int $passno = null, ?string $operation = null): array {
        return [
            'action' => 'send', 'operation' => $operation ?? bin2hex(random_bytes(16)),
            'passno' => $passno, 'text' => $text, 'voice' => null,
        ];
    }

    /** Сохраняет собственное сообщение и проверяет принятие. */
    private function send(int $userid, int $nodeid, string $text, ?int $assignmentid = null, ?int $passno = null): array {
        $sent = $this->act($userid, $nodeid, $this->send_command($text, $passno), $assignmentid);
        self::assertSame('applied', $sent['status']);
        self::assertIsInt($sent['recordid']);
        return $sent;
    }

    /** Собирает точную команду сдачи либо принятия черновика. */
    private function done_command(?int $passno = null, int $workid = 0): array {
        return ['action' => 'done', 'operation' => bin2hex(random_bytes(16)), 'passno' => $passno, 'workid' => $workid];
    }

    /** Собирает точную команду открытия повтора. */
    private function redo_command(int $acceptedid, ?int $passno = null): array {
        return ['action' => 'redo', 'operation' => bin2hex(random_bytes(16)), 'passno' => $passno, 'acceptedid' => $acceptedid];
    }

    /** Сохраняет и сдаёт собственную реплику указанного прохода. */
    private function submit_joint(int $userid, int $nodeid, int $assignmentid, int $passno): array {
        $sent = $this->send($userid, $nodeid, "My text for pass {$passno}.", $assignmentid, $passno);
        $chatid = (int) $sent['scope']['chat']->id;
        $done = $this->act($userid, $nodeid, $this->done_command($passno), $assignmentid, $chatid);
        self::assertSame('applied', $done['status']);
        return $done;
    }

    /** Проверяет стандартный отказ Moodle для недействительного действия или закрытого объекта. */
    private function assert_rejected(callable $action): void {
        try {
            $action();
            self::fail('Moodle принял недопустимое действие.');
        } catch (moodle_exception $exception) {
            self::assertNotInstanceOf(\coding_exception::class, $exception);
        }
    }

    /** Возвращает идентификаторы истории с единым типом вне зависимости от драйвера Moodle. */
    private function message_ids(array $history): array {
        return array_map('intval', array_column($history['messages'], 'id'));
    }
}
