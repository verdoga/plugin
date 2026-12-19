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
 * Выдаёт текущие принятые ответы учащегося в читаемом текстовом файле.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\moodle_exception;
use core\exception\require_login_exception;
use core\exception\required_capability_exception;
use core\output\notification;
use mod_smoothlingua\event\answers_export_attempted;
use mod_smoothlingua\local\export\text;
use mod_smoothlingua\local\player\page_view;
use mod_smoothlingua\output\lesson;

require_once(__DIR__ . '/../../config.php');

$positiveid = static function (mixed $raw): ?int {
    if (!is_string($raw)) {
        return null;
    }
    $id = clean_param($raw, PARAM_INT);
    return $id > 0 && (string) $id === $raw ? $id : null;
};
$cmid = $positiveid($_GET['id'] ?? null);
if ($cmid === null) {
    throw new moodle_exception('invalidcoursemodule');
}
[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'smoothlingua');
$context = context_module::instance($cmid);
$backurl = (new moodle_url('/mod/smoothlingua/view.php', ['id' => $cmid]))->out(false);
$PAGE->set_url('/mod/smoothlingua/export.php', ['id' => $cmid]);
$PAGE->set_pagelayout('incourse');
$PAGE->set_cacheable(false);

$rawscope = $_GET['scope'] ?? null;
$scope = in_array($rawscope, ['task', 'lesson'], true) ? $rawscope : 'unknown';
$record = static function (string $result, int $blocks = 0, array $identity = []) use ($cm, $context, $scope): void {
    answers_export_attempted::create([
        'context' => $context,
        'objectid' => (int) $cm->instance,
        'other' => ['scope' => $scope, 'blocks' => $blocks, 'result' => $result] + $identity,
    ])->trigger();
};

$allowed = ['id' => true, 'scope' => true, 'page' => true, 'viewnonce' => true];
$ownerid = null;
if ($scope === 'task') {
    $allowed += ['ownerid' => true, 'free' => true];
    $ownerid = $positiveid($_GET['ownerid'] ?? null);
}
$rawnonce = $_GET['viewnonce'] ?? null;
$viewnonce = is_string($rawnonce) ? clean_param($rawnonce, PARAM_ALPHANUM) : null;
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || $scope === 'unknown' || array_diff_key($_GET, $allowed) !== []
        || ($scope === 'task' && $ownerid === null) || $viewnonce !== $rawnonce
        || $viewnonce === null || preg_match('/\A[0-9a-f]{32}\z/', $viewnonce) !== 1) {
    $record('invalid');
    throw new moodle_exception('invalidrequest', '', $backurl);
}
try {
    $route = page_view::parse_request(['page' => $_GET['page'] ?? null]
        + (array_key_exists('free', $_GET) ? ['variant' => $_GET['free']] : []));
} catch (moodle_exception) {
    $record('invalid');
    throw new moodle_exception('invalidrequest', '', $backurl);
}

$record('started');
try {
    require_login($course, false, $cm, false, true);
    require_capability('mod/smoothlingua:view', $context);
} catch (moodle_exception $exception) {
    $record('denied');
    throw $exception;
}

$identity = [];
try {
    $prepared = page_view::prepare_export(
        $cm,
        $context,
        (int) $USER->id,
        $route['locator'],
        $viewnonce,
        $ownerid,
        $route['choices'],
    );
    $identity['lessonid'] = $prepared['metadata']['lessonid'];
    if ($ownerid !== null) {
        $identity['nodeid'] = $ownerid;
    }
    $cards = $prepared['cards'];
    if ($cards !== []) {
        $formatted = format_string($course->fullname, true, ['context' => $context]);
        // Сохраняем границы строк и блоков, оставленные форматированием Moodle.
        $breaktags = 'address|article|aside|blockquote|br|dd|div|dt|figcaption|figure|h[1-6]|hr|li|p|pre|section|td|th|tr';
        $formatted = preg_replace('~(?:\s*</?(?:' . $breaktags . ')(?=[\s/>])[^>]*>)+\s*~i', ' ', $formatted);
        $coursetitle = trim(html_entity_decode(strip_tags($formatted), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $exporttext = text::render($coursetitle, lesson::lesson_title($prepared['metadata']), $cards, $context);
    }
} catch (Throwable $exception) {
    if ($identity === []
            && ($exception instanceof require_login_exception || $exception instanceof required_capability_exception)) {
        $record('denied');
        throw $exception;
    }
    $result = $identity === [] && $exception instanceof moodle_exception && $exception->module === 'mod_smoothlingua'
        ? match ($exception->errorcode) {
            'accessdenied', 'lessonpagenotfound', 'lessonvariantunavailable' => 'denied',
            'viewexpired', 'assignmentstale', 'lessonchanged', 'lessonunpublished' => 'stale',
            default => 'failed',
        }
        : 'failed';
    $record($result, identity: $identity);
    if ($result === 'failed') {
        // Показываем безопасное сообщение и возврат независимо от настроек отладки Moodle.
        $PAGE->set_title(get_string('error'));
        $PAGE->set_heading($course->fullname);
        $PAGE->activityheader->disable();
        $PAGE->set_show_navigation_footer(false);
        http_response_code(500);
        $output = $PAGE->get_renderer('core');
        echo $output->header();
        echo $output->notification(s(get_string('exportanswersfailed', 'mod_smoothlingua')), notification::NOTIFY_ERROR, false);
        echo $output->continue_button($backurl);
        echo $output->footer();
        exit;
    }
    if ($exception->link === '') {
        $exception->link = $backurl;
    }
    throw $exception;
}
if ($cards === []) {
    $record('empty', identity: $identity);
    throw new moodle_exception('exportanswersempty', 'mod_smoothlingua', $backurl);
}

$fileid = $identity['nodeid'] ?? $identity['lessonid'];
$filename = "smoothlingua-$scope-$fileid.txt";
require_once($CFG->libdir . '/filelib.php');
$record('delivered', count($cards), $identity);
// Штатная выдача назначает ненулевую жизнь HTTPS-ответа даже при lifetime: 0.
header_register_callback(static function (): void {
    header('Cache-Control: private, no-store, no-cache, max-age=0, must-revalidate, no-transform');
});
send_file(
    $exporttext,
    $filename,
    lifetime: 0,
    filter: 0,
    pathisstring: true,
    forcedownload: true,
    mimetype: 'text/plain; charset=utf-8',
    options: ['cacheability' => 'private'],
);
