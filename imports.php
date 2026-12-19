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
use core\output\single_button;
use core_table\output\html_table;
use mod_smoothlingua\form\choice_form;
use mod_smoothlingua\local\import\choices;
use mod_smoothlingua\local\import\status_page;
use mod_smoothlingua\local\import\workflow;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$component = 'mod_smoothlingua';
$listurl = new moodle_url('/mod/smoothlingua/imports.php');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$input = $method === 'POST' ? $_POST : $_GET;
$action = validate_param($input['action'] ?? $_GET['action'] ?? 'view', PARAM_ALPHA);
$routeid = $input['id'] ?? $_GET['id'] ?? null;
$importid = $routeid === null ? null : validate_param($routeid, PARAM_INT);
$page = validate_param($input['page'] ?? $_GET['page'] ?? 0, PARAM_INT);
$afterchoiceid = validate_param($input['afterchoiceid'] ?? $_GET['afterchoiceid'] ?? 0, PARAM_INT);
$validroute = match ($action) {
    'view' => $method === 'GET' && ($importid !== null || $afterchoiceid === 0),
    'confirmcleanup' => $method === 'GET' && $importid !== null,
    'choice', 'pause', 'resume', 'cleanup' => $method === 'POST' && $importid !== null,
    default => false,
};
if (!$validroute || ($importid !== null && $importid <= 0) || $page < 0 || $afterchoiceid < 0) {
    throw new invalid_parameter_exception();
}
if ($method === 'POST') {
    foreach (['id' => PARAM_INT, 'action' => PARAM_ALPHA] as $field => $type) {
        if (isset($_GET[$field], $_POST[$field])
                && validate_param($_GET[$field], $type) !== validate_param($_POST[$field], $type)) {
            throw new invalid_parameter_exception();
        }
    }
}
$detailurl = new moodle_url($listurl, ['id' => $importid]);
$pageparams = $importid === null ? ['page' => $page] : ['id' => $importid, 'afterchoiceid' => $afterchoiceid];
if ($action === 'confirmcleanup') {
    $pageparams = array_filter($pageparams) + ['action' => $action];
    if (isset($_GET['page'])) {
        $pageparams['page'] = $page;
    }
}

admin_externalpage_setup('modsmoothlinguaimports', '', array_filter($pageparams, static fn($value) => $value !== null));
$userid = (int) $USER->id;
if ($method === 'POST') {
    if (!is_string($_POST['sesskey'] ?? null) || $_POST['sesskey'] === '') {
        throw new moodle_exception('invalidsesskey');
    }
    require_sesskey();
}
if (in_array($action, ['pause', 'resume', 'cleanup'], true)) {
    // Фоновая задача может удалить карточку до перехода браузера после запроса очистки.
    if (!isset($_POST['action'], $_POST['id'])) {
        throw new invalid_parameter_exception();
    }
    $returnurl = $action === 'cleanup' ? new moodle_url($listurl, $page === 0 ? [] : ['page' => $page]) : $detailurl;
    smoothlingua_imports_apply_lifecycle_action($action, $importid, $userid, $returnurl);
}
if ($importid === null) {
    $listing = status_page::list($userid, $page, 25);
    if ($listing['total'] > 0) {
        $lastpage = intdiv($listing['total'] - 1, $listing['perpage']);
        if ($page > $lastpage) {
            redirect(new moodle_url($listurl, $lastpage === 0 ? [] : ['page' => $lastpage]));
        }
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('importtasks', $component));
    smoothlingua_imports_render_list($OUTPUT, $listurl, $listing);
    echo $OUTPUT->footer();
    return;
}

$choiceurl = new moodle_url($detailurl, ['action' => 'choice']);
if ($action === 'choice') {
    status_page::require_owner($importid, $userid);
    $form = new choice_form($choiceurl, ['importid' => $importid, 'submission' => true, 'types' => ['root', 'scope']]);
    $answer = $form->get_choice();
    if ($answer === null) {
        throw new invalid_parameter_exception();
    }
    $result = choices::submit($importid, $userid, $answer['choiceversion'], $answer['choice']);
    if ($result === 'stale') {
        redirect($detailurl, get_string('importchoicestale', $component), null, notification::NOTIFY_WARNING);
    }
    redirect($detailurl);
}

$detail = status_page::get($importid, $userid, $afterchoiceid, 25);
if ($action === 'confirmcleanup') {
    if (!in_array('cleanup', $detail['actions'], true)) {
        redirect($detailurl, get_string('importactionstale', $component), null, notification::NOTIFY_WARNING);
    }
    $frompage = isset($_GET['page']) ? $page : null;
    $cancelurl = $frompage === null ? $detailurl : new moodle_url($listurl, ['page' => $frompage]);
    smoothlingua_imports_render_cleanup_confirmation($OUTPUT, $detailurl, $detail['summary'], $cancelurl, $frompage);
    return;
}

$pending = $detail['pending'];
$form = $pending !== null && $pending['type'] !== 'course' && $pending['options'] !== []
    ? new choice_form($choiceurl, $pending + ['importid' => $importid])
    : null;
echo $OUTPUT->header();
echo html_writer::tag('p', html_writer::link($listurl, s(get_string('importbacktolist', $component))));
echo $OUTPUT->heading(get_string('importjob', $component, $importid));
smoothlingua_imports_render_actions($OUTPUT, $detailurl, $detail['summary']);
smoothlingua_imports_render_detail($OUTPUT, $detail);
if ($pending !== null) {
    smoothlingua_imports_render_pending($OUTPUT, $detailurl, $pending, $form);
}
echo $OUTPUT->footer();

/**
 * Проверяет POST и передаёт команду службе импорта.
 *
 * @param 'pause'|'resume'|'cleanup' $action Разрешённая команда из маршрута.
 * @param int $importid Идентификатор задания.
 * @param int $userid Текущий пользователь.
 * @param moodle_url $returnurl Адрес для уведомления о результате.
 */
function smoothlingua_imports_apply_lifecycle_action(string $action, int $importid, int $userid, moodle_url $returnurl): never {
    if ($action === 'cleanup' && validate_param($_POST['confirm'] ?? 0, PARAM_INT) !== 1) {
        throw new invalid_parameter_exception();
    }
    $result = match ($action) {
        'pause' => workflow::pause($importid, $userid),
        'resume' => workflow::resume($importid, $userid),
        'cleanup' => workflow::request_cleanup($importid, $userid),
    };
    [$message, $type] = match ($result) {
        'accepted' => ['import' . $action . 'accepted', notification::NOTIFY_SUCCESS],
        'stale' => ['importactionstale', notification::NOTIFY_WARNING],
        'busy' => ['importactionbusy', notification::NOTIFY_WARNING],
    };
    redirect($returnurl, get_string($message, 'mod_smoothlingua'), null, $type);
}

/**
 * Запрашивает отдельное подтверждение удаления указанного пакета и журнала.
 *
 * @param core_renderer $output Текущий рендерер Moodle.
 * @param moodle_url $detailurl Адрес карточки задания.
 * @param array{id:int,zipname:string,cleanupstate:?string} $summary Идентификация пакета из разрешённой карточки.
 * @param moodle_url $cancelurl Локальный адрес отмены.
 * @param int|null $page Исходная страница списка либо null для карточки.
 */
function smoothlingua_imports_render_cleanup_confirmation(
    core_renderer $output,
    moodle_url $detailurl,
    array $summary,
    moodle_url $cancelurl,
    ?int $page,
): void {
    $component = 'mod_smoothlingua';
    $identity = $summary['id'] . ' (' . $summary['zipname'] . ')';
    $params = ['action' => 'cleanup', 'confirm' => 1];
    if ($page !== null) {
        $params['page'] = $page;
    }
    $cleanupurl = new moodle_url($detailurl, $params);
    echo $output->header();
    echo $output->heading(get_string('importjob', $component, $summary['id']));
    echo $output->confirm(s(get_string('importcleanupconfirmmessage', $component, $identity)), $cleanupurl, $cancelurl, [
        'confirmtitle' => get_string('importcleanupconfirmtitle', $component),
        'continuestr' => get_string('importcleanupconfirm', $component),
        'headinglevel' => 3,
        'type' => single_button::BUTTON_DANGER,
    ]);
    echo $output->footer();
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
        $columns = ['importfilename', 'importcourse', 'importcreated', 'importstatus'];
        $table->head = array_map(static fn(string $column): string => s(get_string($column, $component)), $columns);
        $table->head[] = s(get_string('actions'));
        $reportlabel = s(get_string('viewreport', 'core_reportbuilder'));
        foreach ($listing['items'] as $entry) {
            $url = new moodle_url($listurl, ['id' => $entry['id']]);
            $actions = html_writer::link($url, $reportlabel, [
                'aria-label' => get_string('importviewreportname', $component, $entry['id']),
            ]);
            if (in_array('cleanup', $entry['actions'], true)) {
                $confirmurl = new moodle_url($url, ['action' => 'confirmcleanup', 'page' => $listing['page']]);
                $label = get_string($entry['cleanupstate'] === 'blocked' ? 'importcleanupretry' : 'importcleanup', $component);
                $actions .= ' ' . html_writer::link($confirmurl, s($label), ['aria-label' => $label . ' #' . $entry['id']]);
            }
            $table->data[] = [
                s($entry['zipname']),
                s($entry['coursetitle'] ?? get_string('importcoursenotset', $component)),
                s(userdate($entry['timecreated'])),
                s(smoothlingua_imports_status_label($entry)),
                $actions,
            ];
        }
        echo html_writer::table($table);
    }
    echo $output->paging_bar($listing['total'], $listing['page'], $listing['perpage'], $listurl);
}

/**
 * Выбирает статус для списка и карточки с учётом запроса очистки.
 *
 * @param array{status:string,cleanupstate:'requested'|'blocked'|null} $summary Состояние из журнала.
 * @return string Локализованный статус.
 */
function smoothlingua_imports_status_label(array $summary): string {
    $status = match ($summary['cleanupstate']) {
        'requested' => 'cleanuprequested',
        'blocked' => 'cleanupblocked',
        null => $summary['status'],
    };
    return get_string('importstatus_' . $status, 'mod_smoothlingua');
}

/**
 * Показывает стандартные кнопки для разрешённых действий карточки.
 *
 * @param core_renderer $output Текущий рендерер Moodle.
 * @param moodle_url $detailurl Адрес карточки задания.
 * @param array{actions:list<string>,cleanupstate:?string} $summary Состояние задания и разрешённые команды.
 */
function smoothlingua_imports_render_actions(core_renderer $output, moodle_url $detailurl, array $summary): void {
    if ($summary['actions'] === []) {
        return;
    }
    $buttons = '';
    foreach ($summary['actions'] as $action) {
        $needsconfirm = $action === 'cleanup';
        $url = new moodle_url($detailurl, ['action' => $needsconfirm ? 'confirmcleanup' : $action]);
        $key = $needsconfirm && $summary['cleanupstate'] === 'blocked' ? 'importcleanupretry' : 'import' . $action;
        $buttons .= $output->single_button($url, get_string($key, 'mod_smoothlingua'), $needsconfirm ? 'get' : 'post');
    }
    echo $output->heading(get_string('actions'), 3);
    echo html_writer::div($buttons, 'd-flex flex-wrap gap-2');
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
        'importcourse' => $summary['coursetitle'] ?? get_string('importcoursenotset', $component),
        'importmode' => $summary['mode'] === null ? null : get_string('importmode_' . $summary['mode'], $component),
        'importphase' => get_string('importphase_' . $summary['phase'], $component),
        'importstatus' => smoothlingua_imports_status_label($summary),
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
    if ($pending['type'] === 'course') {
        $url = new moodle_url('/mod/smoothlingua/import.php', ['id' => $detailurl->get_param('id')]);
        echo html_writer::tag('p', html_writer::link($url, s(get_string('importchoosetarget', $component))));
        return;
    }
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
