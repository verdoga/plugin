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
 * Просмотр опубликованных страниц урока SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use mod_smoothlingua\event\course_module_viewed;
use mod_smoothlingua\local\content\reader;

require_once(__DIR__ . '/../../config.php');

$cmid = required_param('id', PARAM_INT);
if ($cmid <= 0) {
    throw new moodle_exception('invalidcoursemodule');
}
[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'smoothlingua');
require_login($course, false, $cm);
$context = context_module::instance($cmid);
require_capability('mod/smoothlingua:view', $context);

// Проверяем исходное значение GET, чтобы очистка не превращала неверный локатор в допустимый.
try {
    $locator = validate_param($_GET['page'] ?? null, PARAM_ALPHANUM, NULL_ALLOWED);
} catch (invalid_parameter_exception $exception) {
    throw new moodle_exception('lessonpageinvalid', 'mod_smoothlingua', previous: $exception);
}
if ($locator !== null && preg_match('/\A[0-9a-f]{64}\z/', $locator) !== 1) {
    throw new moodle_exception('lessonpageinvalid', 'mod_smoothlingua');
}

$viewurl = new moodle_url('/mod/smoothlingua/view.php', ['id' => $cmid]);
$PAGE->set_url($viewurl, $locator === null ? [] : ['page' => $locator]);
$instance = $DB->get_record('smoothlingua', ['id' => $cm->instance, 'course' => $course->id], '*', MUST_EXIST);
[$lesson, $page] = smoothlingua_view_read_snapshot($cmid, $locator);
$content = smoothlingua_view_template_context($lesson, $page, $viewurl);

$PAGE->set_title($instance->name);
$PAGE->set_heading($course->fullname);
$PAGE->set_activity_record($instance);
// Moodle оформляет введённое в настройках описание через format_module_intro(). Заголовок урока выводит шаблон.
$PAGE->activityheader->set_attrs(['title' => '']);

$event = course_module_viewed::create(['context' => $context, 'objectid' => (int) $instance->id]);
$event->add_record_snapshot('smoothlingua', $instance);
$event->trigger();

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_smoothlingua/lesson', $content);
echo $OUTPUT->footer();

/**
 * Разрешает оглавление и выбранную страницу в пределах одной опубликованной ревизии.
 *
 * @param int $cmid Идентификатор авторизованного элемента курса.
 * @param string|null $locator Проверенный локатор или NULL для первой страницы.
 * @return array{0: array, 1: array} Оглавление и материал страницы из reader.
 */
function smoothlingua_view_read_snapshot(int $cmid, ?string $locator): array {
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $lesson = reader::read_lesson($cmid);
        $selected = $locator === null ? null : array_find(
            $lesson['pages'],
            static fn(array $entry): bool => $entry['locator'] === $locator,
        );
        if ($locator !== null && $selected === null) {
            if ($attempt === 0) {
                continue;
            }
            throw new moodle_exception('lessonpagenotfound', 'mod_smoothlingua');
        }

        try {
            $page = reader::read_page($cmid, $selected['sourceid'] ?? null);
        } catch (moodle_exception $exception) {
            if ($attempt !== 0 || $exception->module !== 'mod_smoothlingua' || $exception->errorcode !== 'lessonpagenotfound') {
                throw $exception;
            }
            continue;
        }
        if ($lesson['contentid'] === $page['contentid']) {
            return [$lesson, $page];
        }
    }
    throw new moodle_exception('lessonchanged', 'mod_smoothlingua');
}

/**
 * Передаёт шаблону только заголовки, ссылки и пользовательский материал.
 *
 * @param array $lesson Данные reader::read_lesson().
 * @param array $page Данные reader::read_page() той же ревизии.
 * @param moodle_url $viewurl Адрес урока в этом элементе курса.
 * @return array Контекст шаблона mod_smoothlingua/lesson.
 */
function smoothlingua_view_template_context(array $lesson, array $page, moodle_url $viewurl): array {
    $pages = [];
    $pagetitle = '';
    foreach ($lesson['pages'] as $entry) {
        $label = $entry['title'];
        if ($label === null || trim($label) === '') {
            $label = get_string('lessonpage', 'mod_smoothlingua', $entry['sortindex'] + 1);
        }
        $current = $entry['sourceid'] === $page['sourceid'];
        if ($current) {
            $pagetitle = $label;
        }
        $pageurl = new moodle_url($viewurl, ['page' => $entry['locator']]);
        $pages[] = ['url' => $pageurl->out(false), 'label' => $label, 'current' => $current];
    }

    $items = [];
    smoothlingua_view_append_nodes($page['nodes'], $items);
    $title = $lesson['title'];
    $subtitle = $lesson['subtitle'] ?? '';
    return [
        'title' => trim($title) === '' ? get_string('modulename', 'mod_smoothlingua') : $title,
        'subtitle' => $subtitle,
        'hassubtitle' => $subtitle !== '',
        'pages' => $pages,
        'haspages' => $pages !== [],
        'pagetitle' => $pagetitle,
        'items' => $items,
        'hasitems' => $items !== [],
    ];
}

/**
 * Сохраняет порядок и вложенность видимого материала узлов для шаблона.
 *
 * @param list<array> $nodes Узлы из читателя.
 * @param list<array> $items Элементы шаблона в порядке вывода.
 */
function smoothlingua_view_append_nodes(array $nodes, array &$items): void {
    foreach ($nodes as $node) {
        $start = count($items);
        $items[] = ['opengroup' => true];
        smoothlingua_view_append_data($node['data'], $items);
        smoothlingua_view_append_nodes($node['nodes'], $items);
        if (count($items) === $start + 1) {
            array_pop($items);
        } else {
            $items[] = ['closegroup' => true];
        }
    }
}

/**
 * Добавляет отображаемые поля и группировку коллекций в порядке читателя.
 *
 * @param list<array> $data Данные узла или коллекции из читателя.
 * @param list<array> $items Элементы шаблона в порядке вывода.
 */
function smoothlingua_view_append_data(array $data, array &$items): void {
    foreach ($data as $entry) {
        $hint = $entry['hint'];
        $item = ['hint' => $hint, 'hashint' => $hint !== ''];
        if ($entry['datarole'] !== null) {
            $item['role'] = get_string('datarole_' . $entry['datarole'], 'mod_smoothlingua');
        }

        $value = $entry['value'];
        switch ($entry['datatype']) {
            case 'collection':
                if ($value !== [] || $hint !== '') {
                    $items[] = ['opengroup' => true] + $item;
                    smoothlingua_view_append_data($value, $items);
                    $items[] = ['closegroup' => true];
                }
                break;
            case 'text':
                $items[] = ['text' => $value, 'hastext' => true] + $item;
                break;
            case 'media':
                $items[] = ['fileurl' => $value['url']->out(false), 'filename' => $value['sourcefilename']] + $item;
                break;
        }
    }
}
