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

namespace mod_smoothlingua\local\content;

/**
 * Формат отображения содержимого, сохраняемый в ревизии урока.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
enum revision_format: string {
    case MULTIFILL = 'multifill';

    /**
     * Разрешает единственный исполняемый формат после проверки владельца публикации.
     *
     * @param string $stored Маркер сохранённой ревизии.
     * @return self Формат, поддерживаемый чтением урока.
     * @throws \moodle_exception Если нужен переимпорт или маркер повреждён.
     */
    public static function require_supported(string $stored): self {
        return match ($stored) {
            self::MULTIFILL->value => self::MULTIFILL,
            'legacy' => throw new \moodle_exception('lessonreimportrequired', 'mod_smoothlingua'),
            default => throw new \moodle_exception('invalidcontentlink', 'mod_smoothlingua'),
        };
    }
}
