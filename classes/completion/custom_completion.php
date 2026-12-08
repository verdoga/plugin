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

namespace mod_smoothlingua\completion;

use cm_info;
use core_completion\activity_custom_completion;
use mod_smoothlingua\local\player\snapshot;

/**
 * Предоставляет Moodle условие выполнения обязательных заданий урока.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class custom_completion extends activity_custom_completion {
    /**
     * Возвращает текущее Moodle-состояние личного маршрута пользователя.
     *
     * @param string $rule Идентификатор условия из настроек элемента.
     * @return int Константа состояния выполнения Moodle.
     */
    #[\Override]
    public function get_state(string $rule): int {
        $this->validate_rule($rule);

        $cm = cm_info::create($this->cm, $this->userid);
        return $cm !== null && snapshot::completion($cm, $this->userid) ? COMPLETION_COMPLETE : COMPLETION_INCOMPLETE;
    }

    /** @return list<string> Дополнительные условия SmoothLingua. */
    #[\Override]
    public static function get_defined_custom_rules(): array {
        return ['completionalltasks'];
    }

    /** @return array<string,string> Описание условия в интерфейсе выполнения Moodle. */
    #[\Override]
    public function get_custom_rule_descriptions(): array {
        return ['completionalltasks' => get_string('completiondetail:completionalltasks', 'mod_smoothlingua')];
    }

    /** @return list<string> Порядок показа штатного и дополнительного условий. */
    #[\Override]
    public function get_sort_order(): array {
        return ['completionview', 'completionalltasks'];
    }
}
