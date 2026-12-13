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

use cache;
use core\clock;
use core\di;

/**
 * Учитывает открытые вкладки в совместном контексте, включая ещё пустой чат.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class presence {
    /** @var int Срок последней отметки независимо от поддержки TTL хранилищем MUC. */
    private const int TTL = 90;

    /**
     * Записывает время присутствия в уже проверенном сервером контексте.
     *
     * @param int $nodeid Постоянная нода задания.
     * @param int $assignmentid Совместное назначение.
     * @param int $userid Участник назначения.
     */
    public static function mark(int $nodeid, int $assignmentid, int $userid): void {
        cache::make('mod_smoothlingua', 'speakingpresence')->set(
            "{$nodeid}_{$assignmentid}_{$userid}",
            di::get(clock::class)->time(),
        );
    }

    /**
     * Проверяет, действует ли последняя серверная отметка.
     *
     * @param int $nodeid Постоянная нода задания.
     * @param int $assignmentid Совместное назначение.
     * @param int $userid Участник назначения.
     * @return bool Есть действующая отметка.
     */
    public static function is_current(int $nodeid, int $assignmentid, int $userid): bool {
        $marked = cache::make('mod_smoothlingua', 'speakingpresence')->get("{$nodeid}_{$assignmentid}_{$userid}");
        return is_int($marked) && di::get(clock::class)->time() < $marked + self::TTL;
    }
}
