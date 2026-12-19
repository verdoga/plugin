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
 * Административный запуск импорта и выбор его целевого курса.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\context\coursecat;
use core\exception\invalid_parameter_exception;
use core\output\core_renderer;
use core\output\html_writer;
use core\output\notification;
use mod_smoothlingua\form\choice_form;
use mod_smoothlingua\form\upload_form;
use mod_smoothlingua\local\import\choices;
use mod_smoothlingua\local\import\course_summary;
use mod_smoothlingua\local\import\status_page;
use mod_smoothlingua\local\import\submissions;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/filelib.php');

$component = 'mod_smoothlingua';
$baseurl = new moodle_url('/mod/smoothlingua/import.php');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$input = $method === 'POST' ? $_POST : $_GET;
$action = validate_param($input['action'] ?? $_GET['action'] ?? 'view', PARAM_ALPHA);
$routeid = $input['id'] ?? $_GET['id'] ?? null;
$importid = $routeid === null ? null : validate_param($routeid, PARAM_INT);
$validroute = match ($action) {
    'view' => $method === 'GET',
    'upload' => $method === 'POST' && $importid === null,
    'choice' => $method === 'POST' && $importid !== null,
    default => false,
};
if (!$validroute || ($importid !== null && $importid <= 0)) {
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

$search = trim(validate_param($input['coursesearch'] ?? '', PARAM_TEXT));
$afterchoiceid = validate_param($input['afterchoiceid'] ?? 0, PARAM_INT);
$categoryid = validate_param($input['categoryid'] ?? 0, PARAM_INT);
if ($afterchoiceid < 0 || $categoryid < 0 || mb_strlen($search, 'UTF-8') > \core_course\constants::FULLNAME_MAXIMUM_LENGTH) {
    throw new invalid_parameter_exception();
}
if (array_key_exists('summary_editor', $_GET)) {
    throw new invalid_parameter_exception();
}
$params = array_filter(
    ['id' => $importid, 'coursesearch' => $search, 'afterchoiceid' => $afterchoiceid, 'categoryid' => $categoryid],
    static fn($value) => $value !== null && $value !== 0 && $value !== '',
);
admin_externalpage_setup('modsmoothlinguaimportnew', '', $method === 'GET' ? $params : array_filter(['id' => $importid]));
$userid = (int) $USER->id;
if ($method === 'POST') {
    if (!is_string($_POST['sesskey'] ?? null) || $_POST['sesskey'] === '') {
        throw new moodle_exception('invalidsesskey');
    }
    require_sesskey();
}
if ($importid === null) {
    $form = new upload_form(new moodle_url($baseurl, ['action' => 'upload']));
    if ($action === 'upload') {
        if (!$form->is_submitted()) {
            throw new invalid_parameter_exception();
        }
        $draftid = $form->get_import_draft();
        if ($draftid !== null) {
            try {
                $acceptedid = submissions::accept($userid, $draftid);
                redirect(new moodle_url('/mod/smoothlingua/imports.php', ['id' => $acceptedid]));
            } catch (moodle_exception $error) {
                if ($error->module !== $component || !in_array($error->errorcode, [
                    'badzip', 'importzipreference', 'importprofilelimit', 'importio',
                ], true)) {
                    throw $error;
                }
                $form->show_zip_error(get_string($error->errorcode, $component));
            }
        }
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('importnewcourse', $component));
    $form->display();
    echo $OUTPUT->footer();
    return;
}

$reporturl = new moodle_url('/mod/smoothlingua/imports.php', ['id' => $importid]);
$targeturl = new moodle_url($baseurl, ['id' => $importid]);
$choiceurl = new moodle_url($targeturl, ['action' => 'choice']);
$errors = [];
if ($action === 'choice') {
    status_page::require_owner($importid, $userid);
    $errors = smoothlingua_import_submit_target($choiceurl, $reporturl, $importid, $userid);
}
$detail = status_page::get($importid, $userid, $afterchoiceid, 25, $search);
$pending = $detail['pending'];
if (($pending['type'] ?? null) !== 'course') {
    redirect($reporturl);
}
if ($errors !== [] && $pending['choiceversion'] !== validate_param($_POST['choiceversion'], PARAM_INT)) {
    redirect($reporturl, get_string('importchoicestale', $component), null, notification::NOTIFY_WARNING);
}
$selectedcategory = $categoryid === 0 ? $pending['defaultcategoryid'] : $categoryid;
$creation = smoothlingua_import_creation_form($choiceurl, $importid, $pending, $selectedcategory, $errors);
if ($errors !== [] && $creation === null) {
    redirect($reporturl, get_string('importchoicestale', $component), null, notification::NOTIFY_WARNING);
}

echo $OUTPUT->header();
echo html_writer::tag('p', html_writer::link($reporturl, s(get_string('viewreport', 'core_reportbuilder'))));
echo $OUTPUT->heading(get_string('importchoosetarget', $component));
if ($pending['manifestfullname'] !== null) {
    echo html_writer::tag('p', s(get_string('fullnamecourse')) . ': ' . s($pending['manifestfullname']));
}
smoothlingua_import_render_candidates($OUTPUT, $targeturl, $choiceurl, $pending, $importid, $selectedcategory);
echo $OUTPUT->heading(get_string('importchoice_createcourse', $component), 3);
if ($pending['categories'] === []) {
    echo $OUTPUT->notification(get_string('importnocandidates', $component), notification::NOTIFY_INFO);
} else {
    $categoryurl = new moodle_url($targeturl, array_intersect_key($params, array_flip(['coursesearch', 'afterchoiceid'])));
    echo $OUTPUT->single_select($categoryurl, 'categoryid', $pending['categories'], (string) $selectedcategory, [
        0 => get_string('choosedots'),
    ], null, ['label' => get_string('coursecategory')]);
}
if ($creation !== null) {
    $diagnostic = $detail['diagnostic'];
    if ($errors === [] && ($diagnostic['code'] ?? null) === 'importcoursechoicerequired'
            && $diagnostic['params']['field'] === 'shortname') {
        $creation->show_errors(['shortname' => get_string('shortnametaken', '', s($pending['defaultshortname']))]);
    }
    $creation->display();
}
echo $OUTPUT->footer();

/**
 * Подтверждает цель через службу выбора или возвращает исправляемые ошибки полей.
 *
 * @param moodle_url $choiceurl Адрес формы.
 * @param moodle_url $reporturl Канонический адрес отчёта.
 * @param int $importid Идентификатор задания.
 * @param int $userid Проверенный инициатор.
 * @return array<string,string> Ошибки формы создания.
 */
function smoothlingua_import_submit_target(moodle_url $choiceurl, moodle_url $reporturl, int $importid, int $userid): array {
    $component = 'mod_smoothlingua';
    $type = validate_param($_POST['type'] ?? '', PARAM_ALPHA);
    if (!in_array($type, ['course', 'createcourse'], true)) {
        throw new invalid_parameter_exception();
    }
    $form = new choice_form($choiceurl, [
        'importid' => $importid, 'submission' => true, 'types' => [$type], 'marker' => '_' . $type,
    ]);
    $answer = $form->get_choice();
    if ($answer === null) {
        $errors = $form->errors();
        if ($type === 'createcourse' && $errors !== [] && !array_diff_key($errors, array_flip([
            'fullname', 'shortname', 'summary_editor',
        ]))) {
            return $errors;
        }
        throw new invalid_parameter_exception();
    }
    try {
        $result = choices::submit($importid, $userid, $answer['choiceversion'], $answer['choice']);
    } catch (moodle_exception $error) {
        if ($type === 'createcourse') {
            if ($error->module === 'error' && $error->errorcode === 'shortnametaken') {
                return ['shortname' => get_string('shortnametaken', '', s($answer['choice']['shortname']))];
            }
            if ($error->module === $component && in_array($error->errorcode, ['importsummaryunsafe', 'importsummaryfilesinvalid'], true)) {
                return ['summary_editor' => get_string($error->errorcode, $component)];
            }
        }
        throw $error;
    }
    if ($result === 'stale') {
        redirect($reporturl, get_string('importchoicestale', $component), null, notification::NOTIFY_WARNING);
    }
    redirect($reporturl);
}

/**
 * Подготавливает форму создания после выбора доступной категории.
 *
 * @param moodle_url $url Адрес формы.
 * @param int $importid Идентификатор задания.
 * @param array $pending Варианты цели и поля намерения создать курс.
 * @param int|null $categoryid Выбранная или сохранённая категория.
 * @param array<string,string> $errors Исправляемые ошибки предыдущей отправки.
 * @return choice_form|null Форма с подготовленным редактором.
 */
function smoothlingua_import_creation_form(
    moodle_url $url,
    int $importid,
    array $pending,
    ?int $categoryid,
    array $errors,
): ?choice_form {
    global $DB, $USER;

    if ($categoryid === null || !isset($pending['categories'][$categoryid])) {
        return null;
    }
    $DB->mark_tables_for_primary('course_categories', 'context');
    $category = $DB->get_record('course_categories', ['id' => $categoryid], 'id,visible');
    $context = coursecat::instance($categoryid, IGNORE_MISSING);
    if ($category === false || $context === false || !core_course_category::can_view_category($category)
            || !has_capability('moodle/course:create', $context)) {
        return null;
    }
    $options = course_summary::options($context);
    $canshow = (bool) $category->visible && guess_if_creator_will_have_course_capability('moodle/course:visibility', $context);
    $custom = [
        'type' => 'createcourse', 'marker' => '_createcourse', 'importid' => $importid,
        'categoryid' => $categoryid,
        'editoroptions' => $options, 'canshow' => $canshow,
    ] + $pending;
    if ($errors !== []) {
        $redisplay = [
            'importid' => $importid, 'choiceversion' => $pending['choiceversion'], 'type' => 'createcourse',
            'categoryid' => $categoryid, 'sesskey' => sesskey(), '_qf__mod_smoothlingua_form_choice_form_createcourse' => 1,
        ];
        foreach (['fullname', 'shortname', 'visible'] as $field) {
            if (is_string($_POST[$field] ?? null)) {
                $redisplay[$field] = $_POST[$field];
            }
        }
        $editor = choice_form::editor_input($_POST['summary_editor'] ?? null);
        if ($editor !== null) {
            if (isset($errors['summary_editor'])) {
                $editor['text'] = clean_text($editor['text'], $editor['format']);
                if ($DB->record_exists('smoothlingua_import', ['userid' => $USER->id, 'draftitemid' => $editor['itemid']])) {
                    $editor['itemid'] = file_get_unused_draft_itemid();
                }
            }
            $redisplay['summary_editor'] = $editor;
        }
        $form = new choice_form($url, $custom, 'post', '', null, true, $redisplay);
        $form->show_errors($errors);
        return $form;
    }

    $form = new choice_form($url, $custom);
    if ($pending['summary'] === null && $pending['summaryformat'] === null) {
        $defaults = file_prepare_standard_editor(new stdClass(), 'summary', $options);
    } else {
        $formats = array_map('intval', [FORMAT_MOODLE, FORMAT_HTML, FORMAT_PLAIN, FORMAT_MARKDOWN]);
        if (!is_string($pending['summary']) || !in_array($pending['summaryformat'], $formats, true)) {
            throw new coding_exception('Invalid stored import course summary');
        }
        $defaults = (object) [
            'summary_editor' => course_summary::prepare($importid, $pending['summary'], $pending['summaryformat'], $options),
        ];
    }
    $form->set_data($defaults);
    return $form;
}

/**
 * Выводит поиск, выбор существующего курса и страницы выдачи.
 *
 * @param core_renderer $output Рендерер Moodle.
 * @param moodle_url $targeturl Адрес шага выбора.
 * @param moodle_url $choiceurl Адрес отправки подтверждения.
 * @param array $pending Страница кандидатов.
 * @param int $importid Идентификатор задания.
 * @param int|null $categoryid Выбранная категория создания.
 */
function smoothlingua_import_render_candidates(
    core_renderer $output,
    moodle_url $targeturl,
    moodle_url $choiceurl,
    array $pending,
    int $importid,
    ?int $categoryid,
): void {
    $component = 'mod_smoothlingua';
    $searchlabel = get_string('importsearchcourses', $component);
    echo html_writer::start_tag('form', ['method' => 'get', 'action' => $targeturl->out_omit_querystring(false)]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $importid]);
    if ($categoryid !== null) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'categoryid', 'value' => $categoryid]);
    }
    echo html_writer::label($searchlabel, 'id_coursesearch');
    echo html_writer::div(html_writer::empty_tag('input', [
        'type' => 'search', 'name' => 'coursesearch', 'id' => 'id_coursesearch', 'class' => 'form-control',
        'value' => $pending['coursesearch'],
    ]) . html_writer::tag('button', get_string('search'), ['type' => 'submit', 'class' => 'btn btn-secondary']),
        'd-flex gap-2 mb-3');

    echo html_writer::end_tag('form');
    if ($pending['coursesearch'] === '') {
        echo $output->heading(get_string('importcoursematches', $component), 3);
    }
    if ($pending['options'] === []) {
        echo $output->notification(get_string('importnoeligiblecourses', $component), notification::NOTIFY_INFO);
    } else {
        $form = new choice_form($choiceurl, $pending + ['importid' => $importid, 'marker' => '_course'], 'post', '', [
            'data-random-ids' => true,
        ]);
        $form->display();
    }
    $params = array_filter(
        ['coursesearch' => $pending['coursesearch'], 'categoryid' => $categoryid],
        static fn($value) => $value !== null && $value !== '',
    );
    if ($pending['afterchoiceid'] > 0) {
        $firsturl = new moodle_url($targeturl, $params);
        echo html_writer::tag('p', html_writer::link($firsturl, s(get_string('importfirstchoices', $component))));
    }
    if ($pending['nextafterchoiceid'] !== null) {
        $nexturl = new moodle_url($targeturl, $params + ['afterchoiceid' => $pending['nextafterchoiceid']]);
        echo html_writer::tag('p', html_writer::link($nexturl, s(get_string('importmorecandidates', $component))));
    }
}
