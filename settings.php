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
 * Регистрирует административные страницы и настройки SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core_admin\local\externalpage\accesscallback;
use core_admin\setting\setting\configexecutable;
use core_admin\setting\setting\configselect;
use mod_smoothlingua\local\speaking\voice;

defined('MOODLE_INTERNAL') || die();

$ADMIN->add('modsettings', new admin_category('modsmoothlingua', get_string('pluginname', 'mod_smoothlingua')));
$canimport = static fn(): bool => has_all_capabilities(
    ['moodle/site:config', 'mod/smoothlingua:import'],
    context_system::instance(),
);
$ADMIN->add('modsmoothlingua', new accesscallback(
    'modsmoothlinguaimports',
    get_string('importtasks', 'mod_smoothlingua'),
    (new moodle_url('/mod/smoothlingua/imports.php'))->out(false),
    $canimport,
));
$ADMIN->add('modsmoothlingua', new accesscallback(
    'modsmoothlinguaimportnew',
    get_string('importnewcourse', 'mod_smoothlingua'),
    (new moodle_url('/mod/smoothlingua/import.php'))->out(false),
    $canimport,
));
$ADMIN->add('modsmoothlingua', new admin_externalpage(
    'modsmoothlinguareviewoverview',
    get_string('reviewoverview', 'mod_smoothlingua'),
    new moodle_url('/mod/smoothlingua/reviewoverview.php'),
    'mod/smoothlingua:viewreviewoverview',
));

if ($ADMIN->fulltree) {
    $settings->add(new configexecutable(
        'mod_smoothlingua/ffprobepath',
        get_string('speakingffprobepath', 'mod_smoothlingua'),
        get_string('speakingffprobepathdesc', 'mod_smoothlingua'),
        voice::DEFAULT_PROBE_PATH,
    ));
    $meetinglanguage = new configselect(
        'mod_smoothlingua/meetingemaillanguage',
        get_string('meetingemaillanguage', 'mod_smoothlingua'),
        get_string('meetingemaillanguagedesc', 'mod_smoothlingua'),
        'recipient',
        [
            'recipient' => get_string('meetingemaillanguage_recipient', 'mod_smoothlingua'),
            'en' => get_string('meetingemaillanguage_en', 'mod_smoothlingua'),
            'ru' => get_string('meetingemaillanguage_ru', 'mod_smoothlingua'),
        ],
    );
    $meetinglanguage->set_validate_function(static function (string $language): string {
        if ($language === 'ru' && !get_string_manager()->translation_exists('ru', true)) {
            return get_string('meetingemaillanguage_ruunavailable', 'mod_smoothlingua');
        }
        return '';
    });
    $settings->add($meetinglanguage);
}
$settings->visiblename = get_string('settings');
$ADMIN->add('modsmoothlingua', $settings);
$settings = null;
