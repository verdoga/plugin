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

/**
 * Регистрация страницы импортов SmoothLingua в дереве администрирования.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$ADMIN->add('modsettings', new admin_category('modsmoothlingua', get_string('pluginname', 'mod_smoothlingua')));
$ADMIN->add('modsmoothlingua', new admin_externalpage(
    'modsmoothlinguaimports',
    get_string('imports', 'mod_smoothlingua'),
    new moodle_url('/mod/smoothlingua/imports.php'),
    'mod/smoothlingua:import',
));

$settings = null;
