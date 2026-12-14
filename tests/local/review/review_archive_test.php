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

use moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет происхождение отметок в нескольких версиях одной работы.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(review_archive::class)]
final class review_archive_test extends \basic_testcase {
    /** @return array<string,array{bool,bool}> Изменения в корректном архиве. */
    public static function invalid_versions(): array {
        return [
            'повтор покрытия общей попытки' => [true, false],
            'две сдачи одного задания в одном проходе' => [false, true],
        ];
    }

    /**
     * Сначала проверяет допустимую замену, затем нарушает одну архивную гарантию.
     *
     * @param bool $repeatcoverage Повторить отметку общей попытки.
     * @param bool $repeatslot Включить обе сдачи одного задания в одну версию.
     */
    #[DataProvider('invalid_versions')]
    public function test_cycle_archive_rejects_duplicate_proof(bool $repeatcoverage, bool $repeatslot): void {
        $scopekey = identity::scopekey(1, 2, 3, 4, null, null);
        $works = [
            20 => self::reviewed_work($scopekey, [10, 11]),
            21 => self::reviewed_work($scopekey, [10, 12]),
        ];
        $links = [self::link(20, 10, true), self::link(20, 11, true), self::link(21, 10, false), self::link(21, 12, true)];
        $owner = ['oldcourseid' => 1, 'oldcmid' => 2];
        $attempts = [10 => self::attempt(5), 11 => self::attempt(6), 12 => self::attempt(6)];
        $assignments = self::assignment();
        $nodes = [3 => true];
        $applicability = [10 => true, 11 => true, 12 => true];
        $decisions = [self::receipt(20), self::receipt(21)];
        review_archive::validate($owner, 1, $works, $links, $decisions, $attempts, $assignments, $nodes, $applicability);

        if ($repeatcoverage) {
            $links[2]['peercovered'] = 1;
        }
        if ($repeatslot) {
            $works[21] = self::reviewed_work($scopekey, [10, 11, 12]);
            $links[] = self::link(21, 11, false);
        }
        $this->expectException(moodle_exception::class);
        $this->expectExceptionMessage(get_string('restoreinvalidarchive', 'mod_smoothlingua'));
        review_archive::validate($owner, 1, $works, $links, $decisions, $attempts, $assignments, $nodes, $applicability);
    }

    /**
     * @param string $scopekey Общая область цикла.
     * @param list<int> $attemptids Набор попыток версии.
     * @return array Завершённая версия с взаимопроверкой.
     */
    private static function reviewed_work(string $scopekey, array $attemptids): array {
        return [
            'courseid' => 1, 'cmid' => 2, 'nodeid' => 3, 'assignmentid' => 4, 'sourcekind' => 'cycle',
            'scopekey' => $scopekey, 'sourcekey' => identity::sourcekey($scopekey, $attemptids),
            'reviewepoch' => 1, 'state' => 'reviewed', 'peerstate' => 'reviewed', 'teacherstate' => 'off',
            'reason' => null, 'peerreason' => null, 'teacherreason' => null, 'timecreated' => 1, 'timemodified' => 2,
        ];
    }

    /**
     * @param int $workid Версия.
     * @param int $attemptid Попытка.
     * @param bool $covered В этой версии применено покрытие.
     * @return array Архивная связь.
     */
    private static function link(int $workid, int $attemptid, bool $covered): array {
        return [
            'workid' => $workid, 'attemptid' => $attemptid, 'requiresreview' => 1, 'peercovered' => (int) $covered,
            'teachercovered' => 0,
        ];
    }

    /**
     * @param int $userid Автор.
     * @return array Принятая попытка в первом проходе.
     */
    private static function attempt(int $userid): array {
        return [
            'userid' => $userid, 'nodeid' => 3, 'passno' => 1, 'assignmentid' => 4, 'timesubmitted' => 1,
            'reviewepoch' => 0, 'ispeerreviewed' => 1, 'isteacherreviewed' => 0,
        ];
    }

    /** @return array Завершённый цикл двух авторов. */
    private static function assignment(): array {
        return [
            'groupassignment' => [4 => ['cfgid' => 1, 'passcount' => 2, 'currentpass' => 2, 'swaproles' => 1, 'reviewepoch' => 1]],
            'groupconfig' => [1 => ['nodeid' => 3]],
            'grouprole' => [['assignmentid' => 4, 'userid' => 5], ['assignmentid' => 4, 'userid' => 6]],
            'grouppass' => [
                ['assignmentid' => 4, 'userid' => 5, 'passno' => 1],
                ['assignmentid' => 4, 'userid' => 5, 'passno' => 2],
                ['assignmentid' => 4, 'userid' => 6, 'passno' => 1],
                ['assignmentid' => 4, 'userid' => 6, 'passno' => 2],
            ],
        ];
    }

    /**
     * @param int $workid Версия.
     * @return array Засчитанное подтверждение взаимопроверки.
     */
    private static function receipt(int $workid): array {
        return [
            'workid' => $workid, 'kind' => 'peer', 'recipientid' => 7, 'peerrecipientid' => 7, 'reviewerid' => 7,
            'state' => 'reviewed', 'comment' => null, 'timeconfirmed' => 2, 'timequeued' => 1, 'counted' => 1,
            'operationkey' => hash('sha256', (string) $workid),
        ];
    }
}
