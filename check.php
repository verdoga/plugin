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
 * Принимает действия плеера SmoothLingua из текущего просмотра Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\moodle_exception;
use core\exception\require_login_exception;
use core\exception\required_capability_exception;
use mod_smoothlingua\event\lesson_action_failed;
use mod_smoothlingua\local\player\page_view;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\local\player\submission;

define('AJAX_SCRIPT', true);
require_once(__DIR__ . '/../../config.php');

$context = null;
$refreshurl = null;
$mode = null;
$action = 'unknown';
$stage = 'request';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        smoothlingua_check_send(smoothlingua_check_error('requesterror', 'invalidrequest'), 405);
    }
    $mediatype = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    if ($mediatype !== 'application/x-www-form-urlencoded') {
        throw new moodle_exception('invalidrequest');
    }
    $cmid = smoothlingua_check_id($_POST['id'] ?? null);
    if (clean_param((string) $cmid, PARAM_INT) !== $cmid) {
        throw new moodle_exception('invalidrequest');
    }

    $stage = 'moodle';
    [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'smoothlingua');
    require_login($course, false, $cm, false, true);
    $context = context_module::instance($cmid);
    require_capability('mod/smoothlingua:view', $context);
    if (isguestuser()) {
        throw new moodle_exception('accessdenied', 'mod_smoothlingua');
    }
    $refreshurl = (new moodle_url('/mod/smoothlingua/view.php', ['id' => $cmid]))->out(false);
    $mode = has_capability('mod/smoothlingua:viewallvariants', $context) ? 'preview'
        : (has_capability('mod/smoothlingua:submit', $context) ? 'learner' : null);

    $stage = 'session';
    $sesskey = $_POST['sesskey'] ?? null;
    // confirm_sesskey() при пустом аргументе самостоятельно читает параметры GET и POST.
    if (!is_string($sesskey) || $sesskey === '' || $sesskey === '0' || !confirm_sesskey($sesskey)) {
        throw new moodle_exception('invalidsesskey');
    }
    if ($mode === null) {
        throw new moodle_exception('accessdenied', 'mod_smoothlingua');
    }

    $stage = 'request';
    $navigationmode = $_POST['navigationmode'] ?? null;
    if (!in_array($navigationmode, ['contents', 'panel'], true)) {
        throw new moodle_exception('invalidrequest');
    }
    $request = smoothlingua_check_request($_POST['payload'] ?? null);
    $action = $request['operation'];
    $stage = 'scope';
    $snapshot = snapshot::read($cm, $context, (int) $USER->id, true);
    $stage = 'action';
    $response = submission::execute($snapshot, $request);
    if ($response['state'] !== 'error' && $response['workversion'] !== null) {
        $PAGE->set_context($context);
        $PAGE->set_url(new moodle_url('/mod/smoothlingua/check.php', ['id' => $cmid]));
        $stage = 'render';
        try {
            $response = page_view::action_response($snapshot->reload(), $request, $response, $navigationmode);
        } catch (moodle_exception $exception) {
            $failure = smoothlingua_check_exception($exception);
            if ($failure === null) {
                throw $exception;
            }
            smoothlingua_check_report($context, $mode, $action, $stage, $failure);
            // Работа уже принята. Выдаём подтверждение и оставляем HTML свежему GET.
            $response = array_replace($response, [
                'workversion' => null, 'stepid' => null, 'actions' => [], 'outcome' => null,
                'cardhtml' => null, 'navigation' => null, 'statistics' => null,
                'refreshurl' => (new moodle_url('/mod/smoothlingua/view.php', ['id' => $cmid]))->out(false),
            ]);
        }
    }
} catch (moodle_exception $exception) {
    $response = smoothlingua_check_exception($exception);
    if ($response === null) {
        smoothlingua_check_report(
            $context,
            $mode,
            $action,
            $stage,
            smoothlingua_check_error('busy', 'temporarilyunavailable'),
        );
        throw $exception;
    }
} catch (Throwable $exception) {
    smoothlingua_check_report(
        $context,
        $mode,
        $action,
        $stage,
        smoothlingua_check_error('busy', 'temporarilyunavailable'),
    );
    throw $exception;
}

if ($response['state'] === 'error') {
    if (in_array($response['kind'], ['denied', 'conflict'], true)) {
        $response['refreshurl'] ??= $refreshurl;
    }
    smoothlingua_check_report($context, $mode, $action, $stage, $response);
}
smoothlingua_check_send($response);

/**
 * Проверяет каноническую форму дескрипторов Moodle до преобразования.
 *
 * @param mixed $value Значение из тела запроса.
 * @return int Положительный целочисленный ID Moodle.
 */
function smoothlingua_check_id(mixed $value): int {
    if (!is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1 || (string) (int) $value !== $value) {
        throw new moodle_exception('invalidrequest');
    }
    return (int) $value;
}

/**
 * Принимает ровно поля единственного JSON-протокола действий.
 *
 * @param mixed $payload Значение поля POST.
 * @return array Команда со структурно подтверждёнными параметрами.
 */
function smoothlingua_check_request(mixed $payload): array {
    if (!is_string($payload)) {
        throw new moodle_exception('invalidrequest');
    }
    try {
        $raw = json_decode($payload, false, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new moodle_exception('invalidrequest');
    }
    $operation = $raw->operation ?? null;
    $withstep = in_array($operation, ['check', 'nextstep', 'redostep'], true);
    if (!$withstep && !in_array($operation, ['submit', 'redo'], true)) {
        throw new moodle_exception('invalidrequest');
    }
    $keys = ['operation', 'page', 'contentid', 'ownerid', 'managedchoices', 'freechoices', 'viewnonce', 'workversion', 'requestid', 'input'];
    if ($withstep) {
        $keys[] = 'stepid';
    }
    $joint = isset($raw->assignmentid) || isset($raw->passno);
    if ($joint) {
        $keys = [...$keys, 'assignmentid', 'passno'];
    }
    $request = smoothlingua_check_fields($raw, $keys);
    if ($joint) {
        $request['assignmentid'] = smoothlingua_check_id($request['assignmentid']);
        $request['passno'] = smoothlingua_check_id($request['passno']);
    }
    $request['page'] = smoothlingua_check_token($request['page'], 64);
    $request['viewnonce'] = smoothlingua_check_token($request['viewnonce'], 32);
    $request['requestid'] = smoothlingua_check_token($request['requestid'], 32);
    $request['contentid'] = smoothlingua_check_id($request['contentid']);
    $request['ownerid'] = smoothlingua_check_id($request['ownerid']);
    if ($withstep) {
        $request['stepid'] = smoothlingua_check_id($request['stepid']);
    }
    $request['workversion'] = smoothlingua_check_index($request['workversion'], 0);
    $blocks = [];
    $request['managedchoices'] = smoothlingua_check_choices($request['managedchoices'], true, $blocks);
    $request['freechoices'] = smoothlingua_check_choices($request['freechoices'], false, $blocks);
    $request['input'] = smoothlingua_check_input($request['input']);
    if (in_array($operation, ['nextstep', 'redostep', 'redo'], true) && $request['input'] !== []) {
        throw new moodle_exception('invalidrequest');
    }
    return $request;
}

/**
 * Принимает только объект с указанным множеством полей.
 *
 * @param mixed $value Узел JSON.
 * @param list<string> $keys Точные разрешённые поля.
 * @return array Поля и их исходные значения.
 */
function smoothlingua_check_fields(mixed $value, array $keys): array {
    $fields = $value instanceof stdClass ? get_object_vars($value) : [];
    if (count($fields) !== count($keys) || array_diff_key($fields, array_fill_keys($keys, true)) !== []) {
        throw new moodle_exception('invalidrequest');
    }
    return $fields;
}

/**
 * Сверяет машинный локатор или ключ с его канонической длиной.
 *
 * @param mixed $value Значение JSON.
 * @param int $length Размер ключа в шестнадцатеричных цифрах.
 * @return string Канонический токен.
 */
function smoothlingua_check_token(mixed $value, int $length): string {
    if (!is_string($value) || strlen($value) !== $length || preg_match('/\A[0-9a-f]+\z/', $value) !== 1) {
        throw new moodle_exception('invalidrequest');
    }
    return $value;
}

/**
 * Подтверждает точное целое без перехода от JSON-числа с дробной частью или строки.
 *
 * @param mixed $value Значение JSON.
 * @param int $minimum Нижняя граница координаты.
 * @return int Целочисленная координата.
 */
function smoothlingua_check_index(mixed $value, int $minimum = 1): int {
    if (!is_int($value) || $value < $minimum || $value > 9007199254740991) {
        throw new moodle_exception('invalidrequest');
    }
    return $value;
}

/**
 * Проверяет одно значение на блок варианта, включая пересечение двух списков.
 *
 * @param mixed $value JSON-список пар.
 * @param bool $managed Обязателен ли актуальный ключ управляемой ветви.
 * @param array<int,true> $blocks Уже представленные блоки вариантов.
 * @return list<array> Структурно проверенные заявленные пары.
 */
function smoothlingua_check_choices(mixed $value, bool $managed, array &$blocks): array {
    if (!is_array($value)) {
        throw new moodle_exception('invalidrequest');
    }
    $choices = [];
    foreach ($value as $item) {
        $pair = smoothlingua_check_fields($item, $managed ? ['blockid', 'branchid', 'viewkey'] : ['blockid', 'branchid']);
        $pair['blockid'] = smoothlingua_check_id($pair['blockid']);
        $pair['branchid'] = smoothlingua_check_id($pair['branchid']);
        if (isset($blocks[$pair['blockid']])) {
            throw new moodle_exception('invalidrequest');
        }
        $blocks[$pair['blockid']] = true;
        if ($managed) {
            $pair['viewkey'] = smoothlingua_check_token($pair['viewkey'], 64);
        }
        $choices[] = $pair;
    }
    return $choices;
}

/**
 * Сохраняет авторские ID и значения и отклоняет повторные адреса нод.
 *
 * @param mixed $value JSON-список редактируемых нод.
 * @return list<array> Ввод в исходном порядке.
 */
function smoothlingua_check_input(mixed $value): array {
    if (!is_array($value)) {
        throw new moodle_exception('invalidrequest');
    }
    $input = [];
    $nodes = [];
    foreach ($value as $item) {
        $node = smoothlingua_check_fields($item, ['nodeid', 'values']);
        if (!is_string($node['nodeid']) || $node['nodeid'] === '' || !is_array($node['values'])) {
            throw new moodle_exception('invalidrequest');
        }
        $nodekey = 'id:' . $node['nodeid'];
        if (isset($nodes[$nodekey])) {
            throw new moodle_exception('invalidrequest');
        }
        $nodes[$nodekey] = true;
        $input[] = ['nodeid' => $node['nodeid'], 'values' => smoothlingua_check_values($node['values'])];
    }
    return $input;
}

/**
 * Сохраняет структурно допустимые исходные координаты без повторов.
 *
 * @param list<mixed> $values Значения одного виджета.
 * @return list<array> Текстовые поля и выбранные либо размещённые экземпляры.
 */
function smoothlingua_check_values(array $values): array {
    $result = [];
    $addresses = [];
    foreach ($values as $entry) {
        $value = smoothlingua_check_value($entry);
        $index = $value['inputindex'];
        $choice = $value['choiceindex'] ?? 0;
        if (isset($addresses[$index][$choice]) || isset($addresses[$index][0])
                || ($choice === 0 && isset($addresses[$index]))) {
            throw new moodle_exception('invalidrequest');
        }
        $addresses[$index][$choice] = true;
        $result[] = $value;
    }
    return $result;
}

/**
 * Проверяет точные поля одного текстового значения или выбора.
 *
 * @param mixed $entry Запись JSON.
 * @return array Структурно проверенное значение.
 */
function smoothlingua_check_value(mixed $entry): array {
    if (!$entry instanceof stdClass) {
        throw new moodle_exception('invalidrequest');
    }
    $text = property_exists($entry, 'textvalue');
    $keys = ['inputindex', $text ? 'textvalue' : 'choiceindex'];
    if (!$text && property_exists($entry, 'placeindex')) {
        $keys[] = 'placeindex';
    }
    if ($text && property_exists($entry, 'textformat')) {
        $keys[] = 'textformat';
    }
    $value = smoothlingua_check_fields($entry, $keys);
    $value['inputindex'] = smoothlingua_check_index($value['inputindex']);
    if ($text) {
        if (!is_string($value['textvalue'])
                || array_key_exists('textformat', $value)
                    && (!is_int($value['textformat']) || !in_array(
                        $value['textformat'],
                        [(int) FORMAT_HTML, (int) FORMAT_PLAIN, (int) FORMAT_MOODLE, (int) FORMAT_MARKDOWN],
                        true,
                    ))) {
            throw new moodle_exception('invalidrequest');
        }
    } else {
        $value['choiceindex'] = smoothlingua_check_index($value['choiceindex']);
        if (array_key_exists('placeindex', $value)) {
            $value['placeindex'] = smoothlingua_check_index($value['placeindex']);
        }
    }
    return $value;
}

/**
 * Переводит ожидаемые ошибки Moodle в безопасный машинный ответ.
 *
 * @param moodle_exception $exception Причина штатного отказа Moodle или плеера.
 * @return array|null Ошибка протокола либо причина для штатной обработки Moodle.
 */
function smoothlingua_check_exception(moodle_exception $exception): ?array {
    if ($exception instanceof require_login_exception || $exception instanceof required_capability_exception) {
        return smoothlingua_check_error('denied', 'accessdenied');
    }
    return match ($exception->errorcode) {
        'invalidrequest' => smoothlingua_check_error('requesterror', 'invalidrequest'),
        'invalidsesskey' => smoothlingua_check_error('denied', 'invalidsesskey'),
        'lessonunpublished', 'invalidcoursemodule', 'invalidrecord', 'activityisscheduledfordeletion',
        'deletingcourseasynchronously_exception', 'accessdenied' => smoothlingua_check_error('denied', 'accessdenied'),
        'lessonchanged', 'viewexpired', 'workchanged', 'requestconflict', 'assignmentstale' =>
            smoothlingua_check_error('conflict', $exception->errorcode),
        'invalidcontentlink' => smoothlingua_check_error('lessonerror', $exception->errorcode),
        default => null,
    };
}

/**
 * Формирует конверт ожидаемого отказа.
 *
 * @param string $kind Тип отказа.
 * @param string $reason Безопасный код причины.
 * @return array Ошибка для браузера.
 */
function smoothlingua_check_error(string $kind, string $reason): array {
    return ['state' => 'error', 'kind' => $kind, 'reason' => $reason, 'retryable' => $kind === 'busy', 'refreshurl' => null];
}

/**
 * Пишет только закрытые коды диагностики в контексте уже установленного элемента.
 *
 * @param context_module|null $context Установленный контекст элемента курса.
 * @param string|null $mode Эффективный режим или отсутствие полномочий.
 * @param string $action Подтверждённое имя команды.
 * @param string $stage Этап отказа.
 * @param array $response Безопасное тело ошибки.
 */
function smoothlingua_check_report(?context_module $context, ?string $mode, string $action, string $stage, array $response): void {
    if ($context === null || !isloggedin() || isguestuser()) {
        return;
    }
    $kind = $response['kind'];
    $reason = $response['reason'];
    if (!in_array($reason, lesson_action_failed::REASONS, true)) {
        $reason = $kind === 'requesterror' ? 'inputrejected' : 'invalidcontentlink';
    }
    lesson_action_failed::create([
        'context' => $context,
        'other' => ['action' => $action, 'stage' => $stage, 'kind' => $kind, 'reason' => $reason, 'mode' => $mode ?? 'readonly'],
    ])->trigger();
}

/**
 * Отдаёт одно тело действия с закрытым кешированием.
 *
 * @param array $response Подтверждение или безопасное описание отказа.
 * @param int|null $status Особый статус HTTP ответа.
 */
function smoothlingua_check_send(array $response, ?int $status = null): never {
    http_response_code($status ?? match ($response['kind'] ?? '') {
        'requesterror' => 400,
        'denied' => 403,
        'conflict' => 409,
        'lessonerror' => 422,
        'busy' => 503,
        default => 200,
    });
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store, max-age=0');
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}
