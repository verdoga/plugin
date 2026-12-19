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
 * Просмотр отдельной карточки опубликованного урока SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\exception\moodle_exception;
use mod_smoothlingua\event\lesson_read_failed;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\output\card_type;
use mod_smoothlingua\output\material;

require_once(__DIR__ . '/../../config.php');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    throw new moodle_exception('invalidrequest');
}

// Сверяем форму до PARAM_INT и результат после преобразования, включая переполнение.
$rawcmid = $_GET['id'] ?? null;
if (!is_string($rawcmid) || preg_match('/\A[1-9][0-9]*\z/', $rawcmid) !== 1) {
    throw new moodle_exception('invalidcoursemodule');
}
$cmid = required_param('id', PARAM_INT);
if ($cmid <= 0 || (string) $cmid !== $rawcmid) {
    throw new moodle_exception('invalidcoursemodule');
}

[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'smoothlingua');
require_login($course, false, $cm);
$context = context_module::instance($cmid);
require_capability('mod/smoothlingua:view', $context);
if (isguestuser()) {
    throw new moodle_exception('lessoncardnotfound', 'mod_smoothlingua');
}

$viewurl = new moodle_url('/mod/smoothlingua/view.php', ['id' => $cmid]);
$haslocator = array_key_exists('node', $_GET);
$hassourceid = array_key_exists('nodeid', $_GET);
$locator = $_GET['node'] ?? null;
$sourceid = $_GET['nodeid'] ?? null;
$viewnonce = $_GET['viewnonce'] ?? null;
if ($haslocator === $hassourceid
        || ($haslocator && (!is_string($locator) || preg_match('/\A[0-9a-f]{64}\z/', $locator) !== 1))
        || ($hassourceid && (!is_string($sourceid) || $sourceid === '' || !mb_check_encoding($sourceid, 'UTF-8')))) {
    smoothlingua_card_report_failure($context, 'denied', 'invalidcontent');
    throw new moodle_exception('invalidrequest', 'error', $viewurl->out(false));
}
if (array_key_exists('viewnonce', $_GET) && (!is_string($viewnonce)
        || preg_match('/\A[0-9a-f]{32}\z/', $viewnonce) !== 1)) {
    smoothlingua_card_report_failure($context, 'denied', 'notavailable');
    throw new moodle_exception('lessoncardnotfound', 'mod_smoothlingua', $viewurl->out(false));
}

try {
    [$card, $failures] = smoothlingua_card_read($cm, $context, (int) $USER->id, $sourceid, $locator, $viewnonce);
} catch (moodle_exception $exception) {
    if ($exception->module !== 'mod_smoothlingua') {
        throw $exception;
    }
    [$category, $reason] = match ($exception->errorcode) {
        'lessonchanged' => ['operationfailure', 'changed'],
        'lessonunpublished' => ['denied', 'unpublished'],
        'lessoncardnotfound' => ['denied', 'notavailable'],
        'viewexpired', 'assignmentstale' => ['denied', 'notavailable'],
        'invalidcontentlink' => ['contentreadfailure', 'invalidcontent'],
        default => throw $exception,
    };
    smoothlingua_card_report_failure($context, $category, $reason);
    $fallback = in_array($exception->errorcode, ['lessonunpublished', 'invalidcontentlink'], true)
        ? new moodle_url('/course/view.php', ['id' => $course->id]) : $viewurl;
    $errorcode = in_array($exception->errorcode, ['viewexpired', 'assignmentstale'], true)
        ? 'lessoncardnotfound' : $exception->errorcode;
    throw new moodle_exception($errorcode, 'mod_smoothlingua', $fallback->out(false));
}

foreach ($failures as $failure) {
    lesson_read_failed::create(['context' => $context, 'other' => $failure])->trigger();
}
if ($card === null) {
    throw new moodle_exception('lessoncardnotfound', 'mod_smoothlingua', $viewurl->out(false));
}

$node = $card['node'];
$domid = "smoothlingua-card-$cmid-{$node['nodeid']}";
$cardurl = new moodle_url('/mod/smoothlingua/card.php', ['id' => $cmid, 'node' => $node['locator']]);
if ($viewnonce !== null) {
    $cardurl->param('viewnonce', $viewnonce);
}
$PAGE->set_url($cardurl);
$PAGE->set_pagelayout('popup');
$PAGE->set_cacheable(false);
$PAGE->activityheader->disable();

$projected = material::project($node, $card['siblings'], $domid, $context, null, false);
$literal = $projected['title'];
$PAGE->set_title($literal);
$titlehtml = htmlspecialchars($literal, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
$PAGE->requires->js_call_amd('mod_smoothlingua/material_media', 'initStandalone', [$domid]);
$html = $OUTPUT->render_from_template('mod_smoothlingua/material_standalone', [
    'rootid' => $domid,
    'headingid' => "$domid-title",
    'titlehtml' => $titlehtml,
    'cardtype' => card_type::export($node['nodetype'], $literal),
    'menuhtml' => $projected['menuhtml'],
    'body' => ['parts' => $projected['parts']],
]);
echo $OUTPUT->header();
echo $html;
echo $OUTPUT->footer();

/**
 * Принимает данные одной публикации, целиком повторяя чтение при первой гонке.
 *
 * @param cm_info $cm Допущенный элемент курса.
 * @param context_module $context Контекст элемента курса.
 * @param int $userid Текущий пользователь Moodle.
 * @param string|null $sourceid Точный исходный ID карточки.
 * @param string|null $locator Канонический локатор карточки.
 * @param string|null $viewnonce Предъявленный локатор временного просмотра.
 * @return array{0:array{node:array,siblings:list<array>}|null,1:list<array>} Карточка и диагностика принятой попытки.
 */
function smoothlingua_card_read(
    cm_info $cm,
    context_module $context,
    int $userid,
    ?string $sourceid,
    ?string $locator,
    ?string $viewnonce = null,
): array {
    for ($attempt = 0; ; $attempt++) {
        try {
            $snapshot = snapshot::read($cm, $context, $userid, true);
            if ($viewnonce !== null) {
                $snapshot->use_view($viewnonce);
            }
            try {
                $card = $snapshot->card($sourceid, $locator);
            } catch (moodle_exception $exception) {
                $terminal = ['invalidcontentlink', 'lessoncardnotfound', 'lessonunpublished'];
                if ($exception->module === 'mod_smoothlingua' && in_array($exception->errorcode, $terminal, true)) {
                    // Смена публикации может выглядеть как окончательный отказ при чтении закреплённых данных.
                    $snapshot->assert_current();
                }
                throw $exception;
            }
            $snapshot->assert_current();
            return [$card, $snapshot->failures()];
        } catch (moodle_exception $exception) {
            if ($attempt !== 0 || $exception->module !== 'mod_smoothlingua' || $exception->errorcode !== 'lessonchanged') {
                throw $exception;
            }
        }
    }
}

/**
 * Регистрирует конечный отказ, используя только безопасные служебные коды.
 *
 * @param context_module $context Контекст элемента курса.
 * @param string $category Категория отказа или ошибки чтения.
 * @param string $reason Код причины.
 */
function smoothlingua_card_report_failure(context_module $context, string $category, string $reason): void {
    lesson_read_failed::create([
        'context' => $context,
        'other' => [
            'action' => 'card',
            'category' => $category,
            'reason' => $reason,
            'mode' => has_capability('mod/smoothlingua:viewallvariants', $context) ? 'staff' : 'learner',
        ],
    ])->trigger();
}
