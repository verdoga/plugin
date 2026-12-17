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

/**
 * Настройка речевой практики в курсе.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\context\course as course_context;
use core\exception\moodle_exception;
use core\output\html_writer;
use core\output\tabobject;
use core\url as moodle_url;
use mod_smoothlingua\form\assignment_confirm;
use mod_smoothlingua\local\assignment\config;
use mod_smoothlingua\output\assignment_table;

require_once(__DIR__ . '/../../config.php');

const SMOOTHLINGUA_ASSIGNMENT_PERPAGE = 20;

$courseid = smoothlingua_assignment_id($_POST['id'] ?? $_GET['id'] ?? null);
$course = get_course($courseid);
require_login($course, false);
$context = course_context::instance($courseid);
require_capability('mod/smoothlingua:manageassignments', $context);
if ($courseid === (int) SITEID || isguestuser()) {
    throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
}

$userid = (int) $USER->id;
$idurl = new moodle_url('/mod/smoothlingua/assignments.php', ['id' => $courseid]);
$filters = smoothlingua_assignment_filters($_POST + $_GET);
$page = smoothlingua_assignment_id($_POST['page'] ?? $_GET['page'] ?? '0', true);
$baseurl = new moodle_url($idurl, $filters);
$url = new moodle_url($baseurl, ['page' => $page]);

$PAGE->set_url($url);
$PAGE->set_pagelayout('incourse');
$PAGE->set_secondary_active_tab('smoothlingua_assignments');
$PAGE->set_title(get_string('speakingassignments', 'mod_smoothlingua'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add(get_string('courseassignments', 'mod_smoothlingua'), $idurl);
$PAGE->navbar->add(get_string('speakingassignments', 'mod_smoothlingua'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['sesskey'] ?? null)) {
        throw new moodle_exception('invalidsesskey');
    }
    require_sesskey();
    smoothlingua_assignment_post($url, $courseid, $userid, $filters['groupingid'] ?? null);
}

$listed = config::list_targets(
    $courseid,
    $userid,
    $filters,
    $page * SMOOTHLINGUA_ASSIGNMENT_PERPAGE,
    SMOOTHLINGUA_ASSIGNMENT_PERPAGE,
);
$rows = $listed['rows'];
$active = array_filter($rows, [assignment_table::class, 'selectable']);
$targets = array_column($active, null, 'nodeid') + array_column($rows, null, 'nodeid');
$options = config::filter_options($courseid, $userid);
$previewtoken = optional_param('preview', '', PARAM_ALPHANUM);
$resulttoken = optional_param('result', '', PARAM_ALPHANUM);
$preview = $previewtoken === '' ? null : smoothlingua_assignment_entry($previewtoken, $courseid, $userid, 'preview');
$result = $resulttoken === '' ? null : smoothlingua_assignment_entry($resulttoken, $courseid, $userid, 'result');

echo $OUTPUT->header();
$tabs = [new tabobject('speaking', $idurl, get_string('speakingassignments', 'mod_smoothlingua'))];
if (has_capability('mod/smoothlingua:managepeerassignments', $context)) {
    $peerurl = new moodle_url('/mod/smoothlingua/peerassignments.php', ['id' => $courseid]);
    $tabs[] = new tabobject('peer', $peerurl, get_string('peerassignments', 'mod_smoothlingua'));
}
echo $OUTPUT->tabtree($tabs, 'speaking');
echo $OUTPUT->heading(get_string('speakingassignments', 'mod_smoothlingua'));
if (has_capability('moodle/course:managegroups', $context)) {
    $groupurl = new moodle_url('/group/index.php', ['id' => $courseid]);
    echo html_writer::div(html_writer::link($groupurl, get_string('groups', 'group')), 'mb-3');
}

if ($preview !== null) {
    echo $OUTPUT->heading(get_string('assignmentpreview', 'mod_smoothlingua'), 3);
    echo assignment_table::preview($preview['rows'], $targets);
    $confirm = new assignment_confirm($url, [
        'token' => $previewtoken,
        'preview' => $preview['rows'],
        'titles' => array_column($targets, 'title', 'nodeid'),
    ]);
    if (array_filter($preview['rows'], static fn(array $row): bool => $row['requireswait'] || $row['status'] === 'ready')) {
        $confirm->display();
    }
    echo html_writer::div(html_writer::link($url, get_string('assignmentbacktolist', 'mod_smoothlingua')), 'mb-3');
}

$results = $result === null ? [] : array_column($result['rows'], null, 'nodeid');
if ($results) {
    echo $OUTPUT->heading(get_string('assignmentresults', 'mod_smoothlingua'), 3);
    echo assignment_table::results($results, $targets);
    if (in_array('failed', array_column($results, 'status'), true)) {
        $retryurl = new moodle_url($url, ['preview' => $result['preview']]);
        echo html_writer::div(html_writer::link($retryurl, get_string('assignmentretry', 'mod_smoothlingua')), 'mb-3');
    }
}

echo smoothlingua_assignment_filter_form($idurl, $filters, $options);
echo $OUTPUT->paging_bar($listed['total'], $page, SMOOTHLINGUA_ASSIGNMENT_PERPAGE, $baseurl);
if ($rows) {
    if ($active) {
        smoothlingua_assignment_enable_selection_count();
        echo smoothlingua_assignment_selection_form($url, $rows, $results);
    } else {
        echo assignment_table::targets($rows, $results);
    }
} else {
    echo $OUTPUT->notification(get_string('assignmentnoresults', 'mod_smoothlingua'), 'info', false);
}
echo $OUTPUT->footer();

/**
 * Проверяет каноническое число Moodle без преобразования повреждённого значения.
 *
 * @param mixed $raw Параметр запроса.
 * @param bool $allowzero Разрешает нулевой номер страницы.
 * @return int ID или номер страницы.
 */
function smoothlingua_assignment_id(mixed $raw, bool $allowzero = false): int {
    $id = is_string($raw) ? clean_param($raw, PARAM_INT) : -1;
    if ((string) $id !== $raw || $id < ($allowzero ? 0 : 1)
            || ($allowzero && $id > intdiv(PHP_INT_MAX, SMOOTHLINGUA_ASSIGNMENT_PERPAGE))) {
        throw new moodle_exception('assignmentinvalidfilter', 'mod_smoothlingua');
    }
    return $id;
}

/**
 * Отбирает канонические координаты GET или исходной POST-формы.
 *
 * @param array $request Параметры страницы.
 * @return array Допустимые по формату фильтры.
 */
function smoothlingua_assignment_filters(array $request): array {
    $filters = [];
    foreach (['sectionid', 'subsectionid', 'lessonid', 'groupingid'] as $key) {
        if (isset($request[$key]) && $request[$key] !== '') {
            $filters[$key] = smoothlingua_assignment_id($request[$key]);
        }
    }
    foreach ([
        'kind' => ['speaking', 'variants'],
        'mode' => ['individual', 'pair', 'group'],
        'state' => ['default_individual', 'explicit_individual', 'waiting', 'assigned', 'needs_reassignment'],
    ] as $key => $choices) {
        if (!isset($request[$key]) || $request[$key] === '') {
            continue;
        }
        if (!in_array($request[$key], $choices, true)) {
            throw new moodle_exception('assignmentinvalidfilter', 'mod_smoothlingua');
        }
        $filters[$key] = $request[$key];
    }
    return $filters;
}

/**
 * Передаёт одну поданную форму сервису и возвращает пользователя на GET.
 *
 * @param moodle_url $url Канонический адрес списка.
 * @param int $courseid Курс.
 * @param int $userid Актор текущей Moodle-сессии.
 * @param int|null $groupingid Группировка подбора из формы.
 */
function smoothlingua_assignment_post(moodle_url $url, int $courseid, int $userid, ?int $groupingid): never {
    $stage = $_POST['stage'] ?? null;
    if ($stage === 'preview') {
        $changes = smoothlingua_assignment_changes($groupingid);
        $rows = config::preview($courseid, $userid, $changes);
        $token = smoothlingua_assignment_store($courseid, $userid, 'preview', ['changes' => $changes, 'rows' => $rows]);
        redirect(new moodle_url($url, ['preview' => $token]));
    }

    if ($stage !== 'confirm' || !is_string($_POST['formtoken'] ?? null)) {
        throw new moodle_exception('assignmentinvalidselection', 'mod_smoothlingua');
    }
    $token = $_POST['formtoken'];
    $preview = smoothlingua_assignment_entry($token, $courseid, $userid, 'preview');
    $form = new assignment_confirm($url, ['token' => $token, 'preview' => $preview['rows'], 'titles' => []]);
    $data = $form->get_data();
    if ($data === null) {
        throw new moodle_exception('assignmentinvalidselection', 'mod_smoothlingua');
    }
    if (isset($data->reviewwaiting) || array_filter((array) ($data->wait ?? []))) {
        $changes = smoothlingua_assignment_wait($preview, (array) ($data->wait ?? []));
        $rows = config::preview($courseid, $userid, $changes);
        $next = smoothlingua_assignment_store($courseid, $userid, 'preview', ['changes' => $changes, 'rows' => $rows]);
        redirect(new moodle_url($url, ['preview' => $next]));
    }
    if (!isset($data->applychanges)) {
        throw new moodle_exception('assignmentinvalidselection', 'mod_smoothlingua');
    }
    $rows = smoothlingua_assignment_apply($courseid, $userid, $preview['rows']);
    $result = smoothlingua_assignment_store($courseid, $userid, 'result', ['rows' => $rows, 'preview' => $token]);
    redirect(new moodle_url($url, ['result' => $result]));
}

/**
 * Получает ограниченный по размеру список положительных ID из формы.
 *
 * @param mixed $values Данные POST.
 * @param int $limit Допустимое число элементов.
 * @return list<int> Выбранные ID.
 */
function smoothlingua_assignment_ids(mixed $values, int $limit): array {
    if (!is_array($values) || count($values) > $limit) {
        throw new moodle_exception('assignmentinvalidselection', 'mod_smoothlingua');
    }
    $ids = [];
    foreach ($values as $index => $value) {
        // Клиент может сохранить индексы чекбоксов при выборе части списка.
        if (!is_int($index) || $index < 0) {
            throw new moodle_exception('assignmentinvalidselection', 'mod_smoothlingua');
        }
        $ids[] = smoothlingua_assignment_id($value);
    }
    return array_values(array_unique($ids));
}

/**
 * Читает операцию и исходные маркеры только для явно отмеченных целей.
 *
 * @param int|null $groupingid Группировка подбора из формы.
 * @return list<array> Команды предпросмотра.
 */
function smoothlingua_assignment_changes(?int $groupingid): array {
    $nodeids = smoothlingua_assignment_ids($_POST['targets'] ?? [], SMOOTHLINGUA_ASSIGNMENT_PERPAGE);
    $operation = $_POST['operation'] ?? null;
    $mode = $_POST['newmode'] ?? 'individual';
    $expected = $_POST['expected'] ?? null;
    $swap = $_POST['swaproles'] ?? '0';
    if (!$nodeids || !is_array($expected) || count($expected) > SMOOTHLINGUA_ASSIGNMENT_PERPAGE
            || !in_array($mode, ['individual', 'pair', 'group'], true)
            || !in_array($operation, ['individual', 'add', 'remove', 'replace'], true)
            || ($operation !== 'individual' && $mode === 'individual')
            || !in_array($swap, ['0', '1'], true)) {
        throw new moodle_exception('assignmentinvalidselection', 'mod_smoothlingua');
    }
    $groupids = smoothlingua_assignment_ids($_POST['groupids'] ?? [], 250);
    $commands = [];
    foreach ($nodeids as $nodeid) {
        $mark = $expected[$nodeid] ?? null;
        if (!is_string($mark) || preg_match('/\A[A-Za-z0-9_-]{1,256}\z/', $mark) !== 1) {
            throw new moodle_exception('assignmentinvalidselection', 'mod_smoothlingua');
        }
        $individual = $operation === 'individual';
        $command = [
            'nodeid' => $nodeid,
            'operation' => $operation,
            'mode' => $individual ? 'individual' : $mode,
            'groupids' => $individual ? [] : $groupids,
            'swaproles' => !$individual && $swap === '1',
            'waitconfirmed' => false,
            'expected' => $mark,
        ];
        if (!$individual && $groupingid !== null) {
            $command['groupingid'] = $groupingid;
        }
        $commands[] = $command;
    }
    return $commands;
}

/**
 * Добавляет согласие на ожидание только для доступных чекбоксов предпросмотра.
 *
 * @param array $preview Защищённый предпросмотр.
 * @param array $chosen Принятые чекбоксы ожидания.
 * @return list<array> Уточнённые команды предпросмотра.
 */
function smoothlingua_assignment_wait(array $preview, array $chosen): array {
    $rows = array_column($preview['rows'], null, 'nodeid');
    $changes = $preview['changes'];
    foreach ($changes as &$change) {
        $nodeid = $change['nodeid'];
        if (($rows[$nodeid]['requireswait'] ?? false) && $rows[$nodeid]['status'] === 'skipped' && !empty($chosen[$nodeid])) {
            $change['waitconfirmed'] = true;
        }
    }
    return $changes;
}

/**
 * Подтверждает согласованные строки и добавляет итоги пропущенных строк.
 *
 * @param int $courseid Курс.
 * @param int $userid Актор Moodle.
 * @param list<array> $preview Строки предпросмотра.
 * @return list<array> Итог в порядке предпросмотра.
 */
function smoothlingua_assignment_apply(int $courseid, int $userid, array $preview): array {
    $confirmed = [];
    $outcomes = [];
    foreach ($preview as $row) {
        $nodeid = $row['nodeid'];
        if ($row['status'] === 'ready' && !empty($row['confirmtoken'])) {
            $confirmed[] = ['nodeid' => $nodeid, 'confirmtoken' => $row['confirmtoken']];
        }
        $outcomes[$nodeid] = [
            'nodeid' => $nodeid,
            'status' => $row['status'] ?? 'skipped',
            'reason' => $row['reason'] ?? ($row['requireswait'] ? 'wait_confirmation_required' : null),
        ];
    }
    foreach ($confirmed ? config::apply($courseid, $userid, $confirmed) : [] as $row) {
        $outcomes[$row['nodeid']] = $row;
    }
    return array_values($outcomes);
}

/**
 * Сохраняет ограниченное окно истории форм пользователя для переходов POST → GET.
 *
 * @param int $courseid Курс.
 * @param int $userid Актор Moodle.
 * @param string $type Вид сохранённого состояния.
 * @param array $data Предпросмотр или результаты.
 * @return string Непрозрачный ключ записи.
 */
function smoothlingua_assignment_store(int $courseid, int $userid, string $type, array $data): string {
    global $SESSION;

    $token = bin2hex(random_bytes(16));
    $entries = $SESSION->smoothlingua_assignment_ui ?? [];
    $entries[$token] = $data + ['courseid' => $courseid, 'userid' => $userid, 'type' => $type, 'expires' => time() + 900];
    $SESSION->smoothlingua_assignment_ui = array_slice($entries, -16, null, true);
    return $token;
}

/**
 * Разрешает состояние только в той же Moodle-сессии, курсе и стадии формы.
 *
 * @param string $token Ключ состояния.
 * @param int $courseid Курс.
 * @param int $userid Актор Moodle.
 * @param string $type Вид записи.
 * @return array Сохранённое состояние.
 */
function smoothlingua_assignment_entry(string $token, int $courseid, int $userid, string $type): array {
    global $SESSION;

    $entry = $SESSION->smoothlingua_assignment_ui[$token] ?? null;
    if ($entry === null || $entry['expires'] < time() || $entry['courseid'] !== $courseid
            || $entry['userid'] !== $userid || $entry['type'] !== $type) {
        throw new moodle_exception('assignmentstale', 'mod_smoothlingua');
    }
    return $entry;
}

/**
 * Показывает допустимые варианты отбора и сброс фильтров.
 *
 * @param moodle_url $url Адрес списка без фильтров.
 * @param array $filters Выбранные фильтры.
 * @param array $options Проекция вариантов из сервиса.
 * @return string Форма GET.
 */
function smoothlingua_assignment_filter_form(moodle_url $url, array $filters, array $options): string {
    foreach ([
        'kind' => ['speaking', 'variants'],
        'mode' => ['individual', 'pair', 'group'],
        'state' => ['default_individual', 'explicit_individual', 'waiting', 'assigned', 'needs_reassignment'],
    ] as $key => $choices) {
        foreach ($choices as $value) {
            $options[$key][$value] = get_string('assignment' . $key . '_' . $value, 'mod_smoothlingua');
        }
    }
    $html = html_writer::start_tag('form', ['method' => 'get', 'action' => $url->out_omit_querystring(), 'class' => 'mb-4']);
    $html .= html_writer::input_hidden_params($url);
    $html .= html_writer::start_tag('fieldset') . html_writer::tag('legend', get_string('assignmentfilters', 'mod_smoothlingua'));
    $html .= html_writer::start_div('row g-3 mb-3');
    foreach (['sectionid', 'subsectionid', 'lessonid', 'kind', 'mode', 'state', 'groupingid'] as $key) {
        $id = 'assignment-filter-' . $key;
        $label = get_string('assignmentfilter_' . $key, 'mod_smoothlingua');
        $select = html_writer::select(array_map('s', $options[$key] ?? []), $key, $filters[$key] ?? '', [
            '' => get_string('all'),
        ], ['id' => $id]);
        $html .= html_writer::div(html_writer::label($label, $id, false, ['class' => 'form-label']) . $select, 'col-sm-6 col-lg-3');
    }
    $html .= html_writer::end_div();
    $html .= html_writer::tag('button', get_string('filter'), ['type' => 'submit', 'class' => 'btn btn-secondary me-2']);
    $html .= html_writer::link($url, get_string('assignmentresetfilters', 'mod_smoothlingua'), ['class' => 'btn btn-link']);
    return $html . html_writer::end_tag('fieldset') . html_writer::end_tag('form');
}

/**
 * Показывает выбор целей и применимые к странице варианты изменения.
 *
 * @param moodle_url $url Адрес обработки действия.
 * @param list<array> $rows Допущенные цели и диагностика текущей страницы.
 * @param array<int,array> $results Результаты по ID цели.
 * @return string POST-форма предпросмотра.
 */
function smoothlingua_assignment_selection_form(moodle_url $url, array $rows, array $results): string {
    $modes = [];
    $groups = [];
    foreach (array_filter($rows, [assignment_table::class, 'selectable']) as $row) {
        foreach ($row['allowedmodes'] as $mode) {
            $modes[$mode] = get_string('assignmentmode_' . $mode, 'mod_smoothlingua');
        }
        $groups += array_map('s', assignment_table::group_names($row));
    }
    $form = html_writer::start_tag('form', [
        'method' => 'post',
        'action' => $url->out_omit_querystring(),
        'id' => 'smoothlingua-selection',
    ]);
    $form .= html_writer::input_hidden_params(new moodle_url($url, ['sesskey' => sesskey(), 'stage' => 'preview']));
    $form .= html_writer::start_tag('fieldset');
    $form .= html_writer::tag('legend', get_string('assignmentselecttargets', 'mod_smoothlingua'));
    $form .= assignment_table::targets($rows, $results);
    $form .= html_writer::div(get_string('assignmentselectioncount', 'mod_smoothlingua'), 'mb-3', [
        'id' => 'smoothlingua-selection-count',
        'role' => 'status',
        'hidden' => 'hidden',
    ]);
    $form .= smoothlingua_assignment_operation_fields($modes, $groups);
    $form .= html_writer::tag('button', get_string('assignmentpreviewbutton', 'mod_smoothlingua'), [
        'type' => 'submit',
        'class' => 'btn btn-primary',
    ]);
    return $form . html_writer::end_tag('fieldset') . html_writer::end_tag('form');
}

/**
 * Показывает поля массовой команды с учётом доступных режимов.
 *
 * @param array<string,string> $modes Варианты по целям.
 * @param array<int,string> $groups Допущенные варианты групп.
 * @return string Поля команды.
 */
function smoothlingua_assignment_operation_fields(array $modes, array $groups): string {
    $joint = array_diff_key($modes, ['individual' => true]);
    $operations = ['individual' => get_string('assignmentoperation_individual', 'mod_smoothlingua')];
    foreach ($joint ? ['add', 'remove', 'replace'] : [] as $operation) {
        $operations[$operation] = get_string('assignmentoperation_' . $operation, 'mod_smoothlingua');
    }
    $html = html_writer::div(
        html_writer::label(get_string('assignmentoperation', 'mod_smoothlingua'), 'assignment-operation')
        . html_writer::select($operations, 'operation', 'individual', null, ['id' => 'assignment-operation']),
        'mb-3',
    );
    if (!$joint) {
        return $html . html_writer::tag('p', get_string('assignmentgroupmodehelp', 'mod_smoothlingua'));
    }
    $html .= html_writer::start_div('smoothlingua-joint-options');
    $html .= html_writer::div(
        html_writer::label(get_string('assignmentjointmode', 'mod_smoothlingua'), 'assignment-mode')
        . html_writer::select($joint, 'newmode', array_key_first($joint), null, ['id' => 'assignment-mode']),
        'mb-3',
    );
    if ($groups) {
        $html .= html_writer::start_tag('fieldset', ['class' => 'mb-3'])
            . html_writer::tag('legend', get_string('groups', 'group'), ['class' => 'fs-6']);
        foreach ($groups as $id => $name) {
            $html .= html_writer::div(
                html_writer::checkbox('groupids[]', (string) $id, false, $name, ['id' => 'assignment-group-' . $id]),
                '',
                ['data-assignment-group' => $id],
            );
        }
        $html .= html_writer::end_tag('fieldset');
    }
    $html .= html_writer::div(
        html_writer::checkbox('swaproles', '1', false, get_string('assignmentswaproles', 'mod_smoothlingua')),
        'mb-3',
    );
    return $html . html_writer::end_div();
}

/** Подключает счётчик выбранных строк без зависимости основной формы от JavaScript. */
function smoothlingua_assignment_enable_selection_count(): void {
    global $PAGE;

    $PAGE->requires->js_amd_inline(<<<'JS'
        const selection = document.getElementById('smoothlingua-selection');
        const count = document.getElementById('smoothlingua-selection-count');
        const value = count.querySelector('[data-selected-count]');
        const operation = document.getElementById('assignment-operation');
        const joint = selection.querySelector('.smoothlingua-joint-options');
        const choices = [...selection.querySelectorAll('[data-assignment-target]')];
        const update = () => {
            const checked = choices.filter(choice => choice.checked);
            value.textContent = checked.length;
            count.hidden = false;
            if (!joint) {
                return;
            }
            const rows = (checked.length ? checked : choices).map(choice => choice.closest('tr'));
            const modes = new Set(rows.flatMap(row => row.dataset.allowedModes.split(' ')));
            const onlyIndividual = !modes.has('pair') && !modes.has('group');
            for (const option of operation.options) {
                option.disabled = onlyIndividual && option.value !== 'individual';
            }
            if (onlyIndividual) {
                operation.value = 'individual';
            }
            joint.hidden = onlyIndividual;
            const mode = document.getElementById('assignment-mode');
            for (const option of mode.options) {
                option.disabled = !modes.has(option.value);
            }
            if (mode.selectedOptions[0]?.disabled) {
                mode.value = [...mode.options].find(option => !option.disabled)?.value ?? mode.value;
            }
            const key = operation.value === 'remove' ? 'boundGroups' : 'eligibleGroups';
            const groups = new Set(rows.flatMap(row => row.dataset[key].split(' ')));
            for (const wrapper of joint.querySelectorAll('[data-assignment-group]')) {
                const checkbox = wrapper.querySelector('input');
                wrapper.hidden = !groups.has(wrapper.dataset.assignmentGroup);
                checkbox.disabled = wrapper.hidden;
            }
        };
        selection.addEventListener('change', update);
        window.addEventListener('pageshow', update);
        update();
        JS);
}
