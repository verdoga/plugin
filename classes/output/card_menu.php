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

namespace mod_smoothlingua\output;

use core\output\action_menu;
use core\output\action_menu\link_secondary;
use core\output\core_renderer;

/**
 * Штатное меню карточки с идентификаторами, устойчивыми к замене фрагмента.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class card_menu {
    /**
     * Рендерит действия с постоянными связями trigger, menubar и dropdown.
     *
     * @param core_renderer $output Штатный рендерер Moodle.
     * @param list<link_secondary> $actions Допущенные действия в порядке вывода.
     * @param string $domid Доверенный DOM ID карточки или файла.
     * @param string $label Литеральное доступное имя меню.
     * @param string $headingid Доверенный DOM ID заголовка, если он есть.
     * @return string HTML штатного меню либо пустая строка.
     */
    public static function render(
        core_renderer $output,
        array $actions,
        string $domid,
        string $label,
        string $headingid = '',
    ): string {
        if ($actions === []) {
            return '';
        }
        $menu = new action_menu($actions);
        $menu->set_kebab_trigger(htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true), $output);
        unset($menu->triggerattributes['title']);
        if ($headingid !== '') {
            $menu->triggerattributes['aria-describedby'] = $headingid;
        }
        $export = $menu->export_for_template($output);
        $token = "$domid-actions";
        $export->instance = $token;
        // Имя уже находится в литеральном visually-hidden span от set_kebab_trigger().
        $export->primary->title = '';
        self::replace_attributes($export->attributes, ['id' => "action-menu-$token"]);
        self::replace_attributes($export->primary->attributes, ['id' => "action-menu-$token-menubar"]);
        self::replace_attributes($export->secondary->attributes, [
            'id' => "action-menu-$token-menu",
            'aria-labelledby' => "action-menu-toggle-$token",
        ]);
        return $output->render_from_template('core/action_menu', $export);
    }

    /**
     * Заменяет идентификаторы в списке атрибутов штатной проекции.
     *
     * @param list<array{name:string,value:mixed}> $attributes Список атрибутов Core.
     * @param array<string,string> $values Значения доверенных идентификаторов.
     */
    private static function replace_attributes(array &$attributes, array $values): void {
        foreach ($attributes as &$attribute) {
            if (isset($values[$attribute['name']])) {
                $attribute['value'] = $values[$attribute['name']];
            }
        }
    }
}
