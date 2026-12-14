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
 * Планирование, просмотр и явные команды встречи SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\clock;
use core\context\course as course_context;
use core\di;
use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use core\output\notification;
use core\url;
use core_date as date;
use mod_smoothlingua\form\meeting_command;
use mod_smoothlingua\local\meeting\access;
use mod_smoothlingua\local\meeting\command_service;
use mod_smoothlingua\local\meeting\local_time;
use mod_smoothlingua\local\meeting\locks;
use mod_smoothlingua\local\meeting\reader;
use mod_smoothlingua\output\meeting_page;
use mod_smoothlingua\output\meeting_view;

require_once(__DIR__ . '/../../config.php');

$now = di::get(clock::class)->time();
try {
    match ($_SERVER['REQUEST_METHOD'] ?? '') {
        'GET' => smoothlingua_meeting_get($_GET, $now),
        'POST' => smoothlingua_meeting_post($_POST, $now),
        default => throw new invalid_parameter_exception(),
    };
} catch (invalid_parameter_exception $failure) {
    meeting_page::rejected('unknown', 'rejected', 'invalid_input');
    throw $failure;
} catch (moodle_exception $failure) {
    if ($failure->errorcode === 'invalidsesskey') {
        meeting_page::rejected('unknown', 'rejected', 'invalid_sesskey');
    }
    throw $failure;
}

/**
 * Разделяет режим чтения планировщика и деталей.
 *
 * @param array $input Query-параметры Moodle.
 * @param int $now Время чтения.
 */
function smoothlingua_meeting_get(array $input, int $now): void {
    locks::primary();
    $meetingid = meeting_page::number($input, 'meetingid');
    $allowed = $meetingid === null
        ? ['courseid', 'cmid', 'nodeid', 'assignmentid', 'afterid', 'joinid', 'proposalid']
        : ['meetingid', 'recipientid', 'intent', 'proposalid', 'cancelid', 'historyafterid'];
    if (array_diff(array_keys($input), [...$allowed, 'lang', 'theme'])) {
        throw new invalid_parameter_exception();
    }
    if ($meetingid === null) {
        smoothlingua_meeting_plan($input, $now);
    } else {
        smoothlingua_meeting_detail($meetingid, $input, $now);
    }
}

/**
 * Проверяет вход в курс и принадлежность переданного элемента этому курсу.
 *
 * @param int $courseid Курс из проверенного маршрута.
 * @param int|null $cmid Элемент курса, если запрашивается планировщик.
 * @return stdClass Запись курса.
 */
function smoothlingua_meeting_login(int $courseid, ?int $cmid = null): stdClass {
    global $DB;
    $course = $DB->get_record('course', ['id' => $courseid]);
    if ($course === false) {
        require_login(null, false);
        meeting_page::unavailable();
    }
    require_login($course, false);
    if ($cmid !== null) {
        $cm = get_coursemodule_from_id('smoothlingua', $cmid, $courseid);
        if ($cm === false) {
            meeting_page::unavailable();
        }
        require_login($course, false, $cm);
    }
    return $course;
}

/**
 * Читает ID курса из встречи до раскрытия её предметных данных.
 *
 * @param int $meetingid Встреча из маршрута.
 * @return int Курс.
 */
function smoothlingua_meeting_courseid(int $meetingid): int {
    global $DB, $USER;
    require_login(null, false);
    locks::primary();
    $courseid = $DB->get_field('smoothlingua_meet', 'courseid', ['id' => $meetingid]);
    $course = $courseid === false ? false : $DB->get_record('course', ['id' => $courseid]);
    $userid = (int) $USER->id;
    if ($course === false || (int) $course->id === SITEID || $course->deletioninprogress
            || !is_enrolled(course_context::instance($course->id), $userid, '', true)
            || !can_access_course($course, $userid, '', true)) {
        meeting_page::unavailable();
    }
    return (int) $course->id;
}

/**
 * Загружает допущенную карточку и при применимом запросе открывает форму действия.
 *
 * @param int $meetingid Встреча.
 * @param array $input Поля намерения и курсора.
 * @param int $now Время чтения.
 */
function smoothlingua_meeting_detail(int $meetingid, array $input, int $now): void {
    global $USER;
    $course = smoothlingua_meeting_login(smoothlingua_meeting_courseid($meetingid));
    $userid = (int) $USER->id;
    $recipientid = meeting_page::number($input, 'recipientid');
    if ($recipientid !== null && $recipientid !== $userid) {
        meeting_page::unavailable();
    }
    $admitted = meeting_view::admitted($meetingid, $userid, $now);
    if ($admitted === null || $admitted['state']['courseid'] !== (int) $course->id) {
        meeting_page::unavailable();
    }
    $url = new url(meeting_page::PATH, ['meetingid' => $meetingid]);
    $result = smoothlingua_meeting_intent($input, $admitted['state'], $userid, $now);
    $after = meeting_page::number($input, 'historyafterid') ?? 0;
    $title = get_string('meetingdetails', meeting_page::COMPONENT);
    meeting_page::configure($course, $url, $title);
    $data = meeting_view::detail($admitted, $userid, $after);
    $data['formtitle'] = $result['form'] === null ? null : get_string('meetingaction_' . $input['intent'], meeting_page::COMPONENT);
    meeting_page::render('meeting_detail', $title, $data, $result['form'], $result['message'] ?? meeting_page::flash($url));
}

/**
 * Сопоставляет добровольный GET-переход с точной активной версией и текущим допуском.
 *
 * @param array $input Параметры ссылки.
 * @param array $state Эффективное состояние.
 * @param int $userid Участник.
 * @param int $now Время чтения.
 * @return array{form:?meeting_command,message:?array}
 */
function smoothlingua_meeting_intent(array $input, array $state, int $userid, int $now): array {
    $action = $input['intent'] ?? null;
    $proposalid = meeting_page::number($input, 'proposalid');
    $cancelid = meeting_page::number($input, 'cancelid');
    if ($action === null && $proposalid === null && $cancelid === null) {
        return ['form' => null, 'message' => null];
    }
    if (!is_string($action) || !isset(meeting_command::FIELDS[$action]) || in_array($action, ['create', 'attach'], true)
            || $proposalid === null || (($action === 'accept_cancellation') !== ($cancelid !== null))) {
        throw new invalid_parameter_exception();
    }
    if ($proposalid !== $state['proposalid'] || ($cancelid !== null && $cancelid !== $state['cancelid'])
            || !in_array($action, meeting_view::actions($state, $userid), true)) {
        return ['form' => null, 'message' => ['text' => get_string('meetingstaleform', meeting_page::COMPONENT)]];
    }
    $ids = ['meetingid' => $state['meetingid'], 'proposalid' => $proposalid];
    if ($cancelid !== null) {
        $ids['cancelid'] = $cancelid;
    }
    return ['form' => meeting_page::form($action, $ids, $now), 'message' => null];
}

/**
 * Показывает собственные назначения цели и выбранный режим планирования.
 *
 * @param array $input Параметры планировщика.
 * @param int $now Время чтения.
 */
function smoothlingua_meeting_plan(array $input, int $now): void {
    global $USER;
    $key = [];
    foreach (['courseid', 'cmid', 'nodeid'] as $field) {
        $key[$field] = meeting_page::number($input, $field, true);
    }
    $course = smoothlingua_meeting_login($key['courseid'], $key['cmid']);
    $scope = access::plan($key['courseid'], $key['cmid'], $key['nodeid'], (int) $USER->id);
    if ($scope['status'] === 'denied') {
        meeting_page::unavailable();
    }
    $assignmentid = meeting_page::number($input, 'assignmentid');
    $pageurl = new url(meeting_page::PATH, $key);
    $title = get_string('meetingplan', meeting_page::COMPONENT);
    $assignments = array_column($scope['assignments'], null, 'assignmentid');
    if ($assignments === [] || ($assignmentid !== null && !isset($assignments[$assignmentid]))) {
        meeting_page::rejected('read', 'rejected', 'no_assignment');
        meeting_page::configure($course, $pageurl, $title);
        meeting_page::render('meeting_plan', $title, ['message' => get_string('meetingnoassignment', meeting_page::COMPONENT)]);
        return;
    }
    if ($assignmentid === null && count($assignments) !== 1) {
        if (array_intersect(['afterid', 'joinid', 'proposalid'], array_keys($input))) {
            throw new invalid_parameter_exception();
        }
        meeting_page::configure($course, $pageurl, $title);
        meeting_page::render('meeting_plan', $title, [
            'chooseassignment' => true,
            'assignments' => smoothlingua_meeting_choices($assignments, $pageurl),
        ]);
        return;
    }
    $selected = $assignments[$assignmentid ?? array_key_first($assignments)];
    smoothlingua_meeting_selected($course, $key + ['assignmentid' => $selected['assignmentid']], $selected, $input, $now);
}

/**
 * Строит ссылки выбора для различимых собственных составов.
 *
 * @param array $assignments Допущенные по цели назначения.
 * @param url $pageurl Базовый адрес цели.
 * @return list<array{label:string,url:string}>
 */
function smoothlingua_meeting_choices(array $assignments, url $pageurl): array {
    $counts = array_count_values(array_column($assignments, 'groupname'));
    $links = [];
    foreach ($assignments as $assignment) {
        $name = $assignment['groupname'];
        $label = $counts[$name] === 1 ? $name : get_string('meetinggroupnumber', meeting_page::COMPONENT, (object) [
            'name' => $name, 'id' => $assignment['groupid'],
        ]);
        $links[] = ['label' => $label, 'url' => (new url($pageurl, ['assignmentid' => $assignment['assignmentid']]))->out(false)];
    }
    return $links;
}

/**
 * Направляет к существующей встрече либо показывает создание и допустимые присоединения.
 *
 * @param stdClass $course Допущенный курс.
 * @param array $key Проверенные HTTP-поля цели и назначения.
 * @param array $assignment Проверенный состав.
 * @param array $input Поля списка присоединения.
 * @param int $now Время чтения.
 */
function smoothlingua_meeting_selected(stdClass $course, array $key, array $assignment, array $input, int $now): void {
    global $USER;
    $userid = (int) $USER->id;
    $url = new url(meeting_page::PATH, $key);
    $title = get_string('meetingplan', meeting_page::COMPONENT);
    $joinid = meeting_page::number($input, 'joinid');
    $proposalid = meeting_page::number($input, 'proposalid');
    $afterid = meeting_page::number($input, 'afterid') ?? 0;
    if (($joinid === null) !== ($proposalid === null) || ($joinid !== null && !isset($input['assignmentid']))) {
        throw new invalid_parameter_exception();
    }
    locks::primary();
    $open = reader::open_target($key['courseid'], $key['cmid'], $key['nodeid'], $assignment['groupid'], $now);
    if ($open !== null && meeting_view::admitted($open, $userid, $now) !== null) {
        $details = new url(meeting_page::PATH, ['meetingid' => $open]);
        $message = meeting_page::flash($url);
        if ($message !== null) {
            meeting_page::redirect($details, $message['text'], $message['type']);
        }
        redirect($details);
    }
    meeting_page::configure($course, $url, $title);
    $base = ['group' => $assignment['groupname'], 'back' => (new url('/mod/smoothlingua/view.php', ['id' => $key['cmid']]))->out(false)];
    if ($open !== null) {
        meeting_page::render('meeting_plan', $title, $base + [
            'message' => get_string('meetingassignmentpending', meeting_page::COMPONENT),
        ]);
        return;
    }
    if ($joinid !== null) {
        $candidate = smoothlingua_meeting_candidate($joinid, $assignment, $userid, $now);
        if ($candidate !== null && $candidate['state']['proposalid'] === $proposalid) {
            $base['selected'] = meeting_view::row($candidate['state'], $candidate['goals'], $url);
            $form = meeting_page::form('attach', $key + ['meetingid' => $joinid, 'proposalid' => $proposalid], $now);
            meeting_page::render('meeting_plan', $title, $base, $form);
            return;
        }
        meeting_page::redirect($url, get_string('meetingstaleform', meeting_page::COMPONENT), notification::NOTIFY_WARNING);
    }
    $rows = smoothlingua_meeting_candidates($assignment, $url, $userid, $afterid, $now);
    meeting_page::render('meeting_plan', $title, $base + $rows, meeting_page::form('create', $key, $now), meeting_page::flash($url));
}

/**
 * Проверяет применимость встречи к точному входящему составу.
 *
 * @param int $id Кандидат.
 * @param array $assignment Точное проверенное назначение.
 * @param int $userid Участник.
 * @param int $now Время чтения.
 * @return array|null Допущенная совместимая встреча.
 */
function smoothlingua_meeting_candidate(int $id, array $assignment, int $userid, int $now): ?array {
    $candidate = meeting_view::admitted($id, $userid, $now);
    if ($candidate === null) {
        return null;
    }
    $state = $candidate['state'];
    return !$state['historical'] && $state['courseid'] === $assignment['courseid']
        && $state['groupid'] === $assignment['groupid'] && $state['members'] === $assignment['members']
        && in_array($state['time_state'], ['awaiting_confirmation', 'reconfirming', 'confirmed'], true) ? $candidate : null;
}

/**
 * Формирует страницу пригодных вариантов присоединения.
 *
 * @param array $assignment Проверенное назначение.
 * @param url $url Адрес планировщика выбранного назначения.
 * @param int $userid Участник.
 * @param int $afterid Нижняя граница списка.
 * @param int $now Время чтения.
 * @return array Данные секции списка.
 */
function smoothlingua_meeting_candidates(array $assignment, url $url, int $userid, int $afterid, int $now): array {
    $listing = meeting_view::listing(
        $afterid,
        static fn(int $after): array => reader::compatible(
            $assignment['courseid'], $assignment['groupid'], $assignment['members'], $after, meeting_view::PERPAGE, $now,
        ),
        static function (int $id) use ($assignment, $userid, $now, $url): ?array {
            $candidate = smoothlingua_meeting_candidate($id, $assignment, $userid, $now);
            if ($candidate === null) {
                return null;
            }
            $state = $candidate['state'];
            $join = new url($url, ['joinid' => $id, 'proposalid' => $state['proposalid']]);
            return meeting_view::row($state, $candidate['goals'], $join, get_string('meetingaction_attach', meeting_page::COMPONENT));
        },
    );
    return [
        'candidates' => $listing['rows'],
        'hascandidates' => $listing['rows'] !== [],
        'showcreate' => true,
        'next' => $listing['nextafterid'] === null ? null : (new url($url, ['afterid' => $listing['nextafterid']]))->out(false),
    ];
}

/**
 * Получает подтверждённую POST-команду и передаёт её предметному сервису.
 *
 * @param array $input Исходный POST.
 * @param int $now Время чтения и повторного отображения.
 */
function smoothlingua_meeting_post(array $input, int $now): void {
    global $USER;
    $action = $input['action'] ?? null;
    if (!is_string($action) || !isset(meeting_command::FIELDS[$action])) {
        throw new invalid_parameter_exception();
    }
    $ids = smoothlingua_meeting_post_fields($input, $action);
    $operation = $input['operationkey'] ?? null;
    if (!is_string($operation) || !preg_match('/\A[0-9a-f]{32}\z/D', $operation)) {
        throw new invalid_parameter_exception();
    }
    $courseid = $ids['courseid'] ?? smoothlingua_meeting_courseid($ids['meetingid']);
    $course = smoothlingua_meeting_login($courseid, $ids['cmid'] ?? null);
    $submittedkey = $input['sesskey'] ?? null;
    if (!is_string($submittedkey) || $submittedkey === '' || !confirm_sesskey($submittedkey)) {
        throw new moodle_exception('invalidsesskey');
    }
    $back = smoothlingua_meeting_return($ids);
    $interval = smoothlingua_meeting_post_interval($input, $action);
    $form = meeting_page::form($action, $ids, $now, $operation, $interval);
    if ($form->is_cancelled()) {
        redirect($back);
    }
    if ($form->get_data() === null || !is_string($input['submitbutton'] ?? null)) {
        throw new invalid_parameter_exception();
    }
    $command = $ids + ['action' => $action, 'courseid' => $courseid, 'operationkey' => $operation];
    if (meeting_command::has_interval($action)) {
        $command['interval'] = $interval;
    }
    $result = command_service::execute((int) $USER->id, $command);
    smoothlingua_meeting_result($course, $back, $ids, $action, $operation, $interval, $result, $now);
}

/**
 * Валидирует точный набор ID команды из POST.
 *
 * @param array $input Исходный POST.
 * @param string $action Проверенная команда.
 * @return array<string,int> Проверенные ID.
 */
function smoothlingua_meeting_post_fields(array $input, string $action): array {
    $fields = meeting_command::FIELDS[$action];
    $allowed = [...$fields, 'action', 'operationkey', 'sesskey', 'submitbutton', 'cancel', '_qf__mod_smoothlingua_form_meeting_command'];
    if (meeting_command::has_interval($action)) {
        $allowed = [...$allowed, ...meeting_command::INTERVAL];
    }
    if (array_diff(array_keys($input), $allowed)) {
        throw new invalid_parameter_exception();
    }
    $ids = [];
    foreach ($fields as $field) {
        $ids[$field] = meeting_page::number($input, $field, true);
    }
    return $ids;
}

/**
 * Сохраняет скаляры местного времени, включая выбранное смещение, до проверки предметной квитанции.
 *
 * @param array $input Исходный POST.
 * @param string $action Проверенная команда.
 * @return array Местный интервал.
 */
function smoothlingua_meeting_post_interval(array $input, string $action): array {
    if (!meeting_command::has_interval($action)) {
        return [];
    }
    $interval = array_intersect_key($input, array_flip(meeting_command::INTERVAL));
    foreach ($interval as $value) {
        if (!is_string($value) || strlen($value) > 128) {
            throw new invalid_parameter_exception();
        }
    }
    foreach (['offsetseconds', 'timezoneid'] as $optional) {
        if (($interval[$optional] ?? null) === '') {
            unset($interval[$optional]);
        }
    }
    return $interval;
}

/**
 * Строит только внутренний возврат из формы.
 *
 * @param array $ids Проверенные ID команды.
 * @return url Канонический адрес после брошенной или устаревшей формы.
 */
function smoothlingua_meeting_return(array $ids): url {
    $params = isset($ids['cmid'])
        ? array_intersect_key($ids, array_flip(['courseid', 'cmid', 'nodeid', 'assignmentid']))
        : ['meetingid' => $ids['meetingid']];
    return new url(meeting_page::PATH, $params);
}

/**
 * Переводит исход команды в каноническую страницу или поправимую форму.
 *
 * @param stdClass $course Допущенный курс Moodle.
 * @param url $back Канонический адрес возврата.
 * @param array $ids Проверенные ID команды.
 * @param string $action Команда.
 * @param string $operation Стабильный ключ формы.
 * @param array $interval Исходные значения интервала.
 * @param array $result Исход предметной команды.
 * @param int $now Время вывода.
 */
function smoothlingua_meeting_result(
    stdClass $course,
    url $back,
    array $ids,
    string $action,
    string $operation,
    array $interval,
    array $result,
    int $now,
): void {
    $outcome = $result['outcome'];
    if (in_array($outcome, ['applied', 'existing'], true) && isset($result['meetingid'])) {
        $url = new url(meeting_page::PATH, ['meetingid' => $result['meetingid']]);
        $key = ($result['replayed'] ?? false) ? 'meetingreplayed' : 'meetingsaved';
        meeting_page::redirect($url, get_string($key, meeting_page::COMPONENT));
    }
    smoothlingua_meeting_record_rejection($action, $outcome);
    if ($outcome === 'access_denied') {
        throw meeting_page::unavailable_error();
    }
    if ($outcome === 'goal_conflict' && isset($result['conflictmeetingid'])) {
        $back = new url(meeting_page::PATH, ['meetingid' => $result['conflictmeetingid']]);
    }
    if ($outcome === 'technical_failure' || (meeting_command::has_interval($action) && $outcome === 'invalid_fields')) {
        smoothlingua_meeting_redisplay($course, $back, $ids, $action, $operation, $interval, $result, $now);
        return;
    }
    meeting_page::redirect($back, get_string('meetingoutcome_' . $outcome, meeting_page::COMPONENT), notification::NOTIFY_WARNING);
}

/**
 * Сопоставляет результат команды с разрешённым кодом журнала.
 *
 * @param string $action Проверенная команда.
 * @param string $outcome Результат перехода.
 */
function smoothlingua_meeting_record_rejection(string $action, string $outcome): void {
    $kind = match ($outcome) {
        'access_denied' => 'denied',
        'technical_failure' => 'technical_failure',
        default => 'rejected',
    };
    $reason = match ($outcome) {
        'assignment_missing' => 'no_assignment',
        'access_denied' => 'denied',
        'proposal_expired' => 'expired',
        'proposal_superseded' => 'stale_proposal',
        'cancellation_closed' => 'stale_cancellation',
        'operation_key_conflict' => 'operation_conflict',
        'goal_conflict', 'state_conflict', 'technical_failure' => $outcome,
        default => 'invalid_input',
    };
    meeting_page::rejected($action, $kind, $reason);
}

/**
 * Сохраняет ключ и ввод при ошибке, требующей поправить местный интервал.
 *
 * @param stdClass $course Допущенный курс.
 * @param url $url Адрес формы.
 * @param array $ids Проверенные ID.
 * @param string $action Команда.
 * @param string $operation Ключ операции.
 * @param array $interval Исходные скаляры.
 * @param array $result Исход команды.
 * @param int $now Время отображения.
 */
function smoothlingua_meeting_redisplay(
    stdClass $course,
    url $url,
    array $ids,
    string $action,
    string $operation,
    array $interval,
    array $result,
    int $now,
): void {
    $errors = $result['errors'] ?? [];
    $offsets = $result['offsets'] ?? [];
    if (meeting_command::has_interval($action)) {
        [$interval, $offsets] = smoothlingua_meeting_retry_interval($interval, $result['outcome'], $errors, $offsets, $now);
    }
    $form = meeting_page::form($action, $ids, $now, $operation, $interval, $offsets, true);
    $messages = [];
    foreach ($errors as $field => $code) {
        if (is_string($code) && in_array($field, meeting_command::INTERVAL, true)) {
            $messages[$field] = get_string('meetingerror_' . $code, meeting_page::COMPONENT);
        }
    }
    $form->display_errors($messages);
    $title = get_string('meetingaction_' . $action, meeting_page::COMPONENT);
    meeting_page::configure($course, $url, $title);
    meeting_page::render('meeting_plan', $title, ['back' => $url->out(false)], $form, [
        'text' => $messages === [] ? get_string('meetingoutcome_' . $result['outcome'], meeting_page::COMPONENT) : implode(' ', $messages),
    ]);
}

/**
 * Готовит поправимый интервал или сохраняет исходный ввод для технического повтора.
 *
 * @param array $interval Компоненты из формы.
 * @param string $outcome Исход команды.
 * @param array $errors Коды ошибок полей.
 * @param list<int> $offsets Допустимые смещения, возвращённые командой.
 * @param int $now Время отображения.
 * @return array{array,list<int>} Поля и смещения для показа пользователю.
 */
function smoothlingua_meeting_retry_interval(array $interval, string $outcome, array $errors, array $offsets, int $now): array {
    $zone = date::get_user_timezone_object();
    if ($outcome === 'technical_failure') {
        $offsets = local_time::resolve($interval, $zone, $now)['offsets'];
        $selected = local_time::normalize($interval)['fields']['offsetseconds'];
        // Если список изменился, исходное смещение остаётся в скрытом поле для точного повтора.
        if ($selected !== null && !in_array($selected, $offsets, true)) {
            $offsets = [];
        }
        return [$interval + ['timezoneid' => ''], $offsets];
    }
    if (isset($errors['timezoneid'])) {
        $interval['timezoneid'] = $zone->getName();
        unset($interval['offsetseconds']);
    }
    if ($offsets === []) {
        $offsets = local_time::resolve($interval, $zone, $now)['offsets'];
    }
    if (count($offsets) < 2) {
        unset($interval['offsetseconds']);
    }
    return [$interval, $offsets];
}
