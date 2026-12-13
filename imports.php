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
 * Стандартная административная страница импортов SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\invalid_parameter_exception;
use core\output\core_renderer;
use core\output\html_writer;
use core\output\notification;
use core_table\output\html_table;
use mod_smoothlingua\form\choice_form;
use mod_smoothlingua\form\upload_form;
use mod_smoothlingua\local\import\choices;
use mod_smoothlingua\local\import\status_page;
use mod_smoothlingua\local\import\submissions;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$component = 'mod_smoothlingua';
$listurl = new moodle_url('/mod/smoothlingua/imports.php');
$importid = optional_param('id', 0, PARAM_INT);
$page = max(0, optional_param('page', 0, PARAM_INT));
$afterchoiceid = max(0, optional_param('afterchoiceid', 0, PARAM_INT));
$action = optional_param('action', 'view', PARAM_ALPHA);
$ispost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$detailurl = new moodle_url($listurl, ['id' => $importid]);
$pageparams = $importid > 0 ? ['id' => $importid, 'afterchoiceid' => $afterchoiceid] : ['page' => $page];

admin_externalpage_setup('modsmoothlinguaimports', '', array_filter($pageparams));
$context = context_system::instance();
require_capability('moodle/site:config', $context);
require_capability('mod/smoothlingua:import', $context);

$validroute = match ($action) {
    'view' => !$ispost && $importid >= 0,
    'upload' => $ispost && $importid === 0,
    'choice' => $ispost && $importid > 0,
    default => false,
};
if (!$validroute) {
    throw new invalid_parameter_exception();
}

$userid = (int) $USER->id;
if ($importid === 0) {
    $form = new upload_form(new moodle_url($listurl, ['action' => 'upload']));
    if ($action === 'upload' && ($data = $form->get_data()) !== null) {
        $acceptedid = submissions::accept($userid, (int) $data->zipfile);
        redirect(new moodle_url($listurl, ['id' => $acceptedid]));
    }

    $listing = status_page::list($userid, $page, 25);
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('imports', $component));
    $form->display();
    smoothlingua_imports_render_list($OUTPUT, $listurl, $listing);
    echo $OUTPUT->footer();
    return;
}

$detail = status_page::get($importid, $userid, $afterchoiceid, 25);
$pending = $detail['pending'];
$choiceurl = new moodle_url($detailurl, array_filter(['action' => 'choice', 'afterchoiceid' => $afterchoiceid]));
if ($action === 'choice') {
    $form = new choice_form($choiceurl, ['importid' => $importid, 'submission' => true] + ($pending ?? []));
    $data = $form->get_data();
    if ($data === null || (int) $data->importid !== $importid) {
        throw new invalid_parameter_exception();
    }
    $result = choices::submit($importid, $userid, (int) $data->choiceversion, smoothlingua_imports_choice($data));
    if ($result === 'stale') {
        redirect($detailurl, get_string('importchoicestale', $component), null, notification::NOTIFY_WARNING);
    }
    redirect($detailurl);
}

$form = null;
if ($pending !== null && $pending['options'] !== []) {
    $form = new choice_form($choiceurl, $pending + ['importid' => $importid]);
}
echo $OUTPUT->header();
echo html_writer::tag('p', html_writer::link($listurl, s(get_string('imports', $component))));
echo $OUTPUT->heading(get_string('importjob', $component, $importid));
smoothlingua_imports_render_detail($OUTPUT, $detail);
if ($pending !== null) {
    smoothlingua_imports_render_pending($OUTPUT, $detailurl, $pending, $form);
}
echo $OUTPUT->footer();

/**
 * Преобразует проверенные поля формы в ответ для службы подтверждения.
 *
 * @param stdClass $data Значения Forms API.
 * @return array Поля выбранного действия с типами службы импорта.
 */
function smoothlingua_imports_choice(stdClass $data): array {
    $values = match ($data->type) {
        'course' => ['courseid' => (int) $data->courseid],
        'createcourse' => [
            'categoryid' => (int) $data->categoryid,
            'shortname' => (string) $data->shortname,
            'visible' => (bool) $data->visible,
        ],
        'root' => ['sectionid' => (int) $data->sectionid],
        'scope' => ['planscopeid' => (int) $data->planscopeid, 'sectionid' => (int) $data->sectionid],
        default => throw new invalid_parameter_exception(),
    };
    return ['type' => $data->type] + $values;
}

/**
 * Выводит страницу списка заданий.
 *
 * @param core_renderer $output Текущий рендерер Moodle.
 * @param moodle_url $listurl Адрес списка импортов.
 * @param array $listing Страница списка из status_page.
 */
function smoothlingua_imports_render_list(core_renderer $output, moodle_url $listurl, array $listing): void {
    $component = 'mod_smoothlingua';
    if ($listing['items'] === []) {
        echo $output->notification(get_string('importlistempty', $component), notification::NOTIFY_INFO);
    } else {
        $table = new html_table();
        $columns = ['importfilename', 'importcourse', 'importcreated', 'importphase', 'importstatus', 'importmodified'];
        $table->head = array_map(static fn(string $column): string => s(get_string($column, $component)), $columns);
        foreach ($listing['items'] as $entry) {
            $url = new moodle_url($listurl, ['id' => $entry['id']]);
            $table->data[] = [
                html_writer::link($url, s($entry['zipname'])),
                s($entry['coursetitle'] ?? get_string('importcoursenotset', $component)),
                s(userdate($entry['timecreated'])),
                s(get_string('importphase_' . $entry['phase'], $component)),
                s(get_string('importstatus_' . $entry['status'], $component)),
                s(userdate($entry['timemodified'])),
            ];
        }
        echo html_writer::table($table);
    }
    echo $output->paging_bar($listing['total'], $listing['page'], $listing['perpage'], $listurl);
}

/**
 * Выводит состояние, счётчики и диагностические сообщения задания.
 *
 * @param core_renderer $output Текущий рендерер Moodle.
 * @param array $detail Карточка из status_page.
 */
function smoothlingua_imports_render_detail(core_renderer $output, array $detail): void {
    $component = 'mod_smoothlingua';
    $summary = $detail['summary'];
    $fields = [
        'importfilename' => $summary['zipname'],
        'importfilesize' => display_size($summary['zipbytes']),
        'importcourse' => $summary['coursetitle'],
        'importmode' => $summary['mode'] === null ? null : get_string('importmode_' . $summary['mode'], $component),
        'importphase' => get_string('importphase_' . $summary['phase'], $component),
        'importstatus' => get_string('importstatus_' . $summary['status'], $component),
        'importcreated' => userdate($summary['timecreated']),
        'importmodified' => userdate($summary['timemodified']),
        'importfinished' => $summary['timefinished'] === null ? null : userdate($summary['timefinished']),
        'importcleaned' => $detail['timecleaned'] === null ? null : userdate($detail['timecleaned']),
    ];
    smoothlingua_imports_render_fields($fields);
    echo html_writer::tag('p', s(get_string('importlessonprogress', $component, (object) $detail['lessons'])));
    echo html_writer::tag('p', s(get_string('importpieceprogress', $component, (object) $detail['pieces'])));
    if ($detail['diagnostic'] !== null) {
        smoothlingua_imports_render_diagnostic($output, 'importdiagnostic', $detail['diagnostic']);
    }
    if ($detail['cleanupdiagnostic'] !== null) {
        smoothlingua_imports_render_diagnostic($output, 'importcleanupdiagnostic', $detail['cleanupdiagnostic']);
    }
}

/**
 * Выводит переведённый диагноз и его безопасные параметры.
 *
 * @param core_renderer $output Текущий рендерер Moodle.
 * @param string $heading Ключ заголовка блока диагностики.
 * @param array $diagnostic Диагноз из status_page с фиксированным набором полей.
 */
function smoothlingua_imports_render_diagnostic(core_renderer $output, string $heading, array $diagnostic): void {
    $component = 'mod_smoothlingua';
    $params = $diagnostic['params'];
    $operationkey = 'importoperation_' . $params['operation'];
    if ($params['operation'] !== null && get_string_manager()->string_exists($operationkey, $component)) {
        $params['operation'] = get_string($operationkey, $component);
    }
    $reasonprefix = $diagnostic['code'] === 'multifillmarkup' ? 'importmultifillreason_' : 'importdefer_';
    $reasonkey = $reasonprefix . $params['reason'];
    if ($params['reason'] !== null && get_string_manager()->string_exists($reasonkey, $component)) {
        $params['reason'] = get_string($reasonkey, $component);
    }
    echo $output->heading(get_string($heading, $component), 3);
    echo html_writer::tag('p', s(get_string($diagnostic['code'], $component, (object) $params)));
    $fields = ['importdiagnosticcode' => $diagnostic['code']];
    foreach ($params as $key => $value) {
        $fields['importdiagnostic' . $key] = $value;
    }
    smoothlingua_imports_render_fields($fields);
}

/**
 * Выводит именованные поля, экранируя значения как текст.
 *
 * @param array<string, string|int|null> $fields Переводимые подписи и значения.
 */
function smoothlingua_imports_render_fields(array $fields): void {
    echo html_writer::start_tag('dl');
    foreach ($fields as $key => $value) {
        if ($value !== null) {
            echo html_writer::tag('dt', s(get_string($key, 'mod_smoothlingua')));
            if ($key === 'importdiagnosticnodesourceid') {
                $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                // s() сохраняет числовые HTML-сущности, поэтому браузер изменил бы буквальные символы ID.
                $value = htmlspecialchars($json, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            } else {
                $value = s((string) $value);
            }
            echo html_writer::tag('dd', $value);
        }
    }
    echo html_writer::end_tag('dl');
}

/**
 * Выводит разрешённую страницу вариантов выбора и переход к следующей группе.
 *
 * @param core_renderer $output Текущий рендерер Moodle.
 * @param moodle_url $detailurl Адрес карточки с первой группой вариантов.
 * @param array $pending Ожидаемый выбор из status_page.
 * @param choice_form|null $form Форма для доступных вариантов.
 */
function smoothlingua_imports_render_pending(
    core_renderer $output,
    moodle_url $detailurl,
    array $pending,
    ?choice_form $form,
): void {
    $component = 'mod_smoothlingua';
    echo $output->heading(get_string('importpendingaction', $component), 3);
    echo html_writer::tag('p', s(get_string('importchoice_' . $pending['type'], $component)));
    if ($form === null) {
        echo $output->notification(get_string('importnocandidates', $component), notification::NOTIFY_INFO);
    } else {
        $form->display();
    }
    if ($pending['afterchoiceid'] > 0) {
        echo html_writer::tag('p', html_writer::link($detailurl, s(get_string('importfirstchoices', $component))));
    }
    if ($pending['nextafterchoiceid'] !== null) {
        $moreurl = new moodle_url($detailurl, ['afterchoiceid' => $pending['nextafterchoiceid']]);
        $morelabel = get_string('importmorecandidates', $component);
        echo html_writer::tag('p', html_writer::link($moreurl, s($morelabel)));
    }
}
