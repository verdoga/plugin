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

namespace mod_smoothlingua\local\meeting;

use coding_exception;

/**
 * Сохраняет квитанции доставки при фиксации предметного перехода.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class notice {
    /** @var list<string> Переходы времени, создающие квитанции. */
    private const array TIME_KINDS = ['initial', 'replacement', 'membership', 'confirmed'];

    /** @var list<string> Переходы запроса отмены, создающие квитанции. */
    private const array CANCELLATION_KINDS = ['cancellation_requested', 'cancelled'];

    /**
     * Регистрирует получателей проверенного перехода внутри транзакции встречи.
     *
     * @param int $meetingid Встреча под блокировкой владельца.
     * @param string $kind Код перехода.
     * @param int $proposalid Версия времени перехода.
     * @param int|null $cancelid Запрос отмены для переходов отмены.
     * @param list<int> $userids Получатели из действующего снимка состава.
     * @param int $now Время предметного перехода.
     */
    public static function record(int $meetingid, string $kind, int $proposalid, ?int $cancelid, array $userids, int $now): void {
        global $DB;
        if (!$DB->is_transaction_started() || $meetingid < 1 || $proposalid < 1) {
            throw new coding_exception('Meeting notices require an active transition transaction.');
        }
        $eventkey = self::event_key($kind, $proposalid, $cancelid);
        $existing = $DB->get_records('smoothlingua_meetnotice', ['eventkey' => $eventkey], '', 'userid');
        $receipts = [];
        foreach ($userids as $userid) {
            if (!is_int($userid) || $userid < 1) {
                throw new coding_exception('A meeting notice requires a positive recipient ID.');
            }
            if (isset($existing[$userid])) {
                continue;
            }
            $receipts[$userid] = [
                'meetingid' => $meetingid, 'proposalid' => $proposalid, 'cancelid' => $cancelid, 'userid' => $userid,
                'kind' => $kind, 'eventkey' => $eventkey, 'status' => 'pending', 'notificationid' => null,
                'timecreated' => $now, 'timemodified' => $now,
            ];
        }
        if ($receipts !== []) {
            $DB->insert_records('smoothlingua_meetnotice', $receipts);
        }
    }

    /**
     * Связывает вид перехода с уникальным предметным ID его версии.
     *
     * @param string $kind Код перехода.
     * @param int $proposalid Версия времени.
     * @param int|null $cancelid Версия отмены.
     * @return string Стабильный ключ квитанции.
     */
    private static function event_key(string $kind, int $proposalid, ?int $cancelid): string {
        if (in_array($kind, self::TIME_KINDS, true) && $cancelid === null) {
            return $kind . ':' . $proposalid;
        }
        if (in_array($kind, self::CANCELLATION_KINDS, true) && $cancelid !== null && $cancelid > 0) {
            return $kind . ':' . $cancelid;
        }
        throw new coding_exception('Invalid meeting notice transition.');
    }
}
