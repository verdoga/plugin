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
 * Точки входа SmoothLingua для жизненного цикла элемента курса и представления урока.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\clock;
use core\di;
use core\lock\lock_config;
use core\navigation\navigation_node;
use core\url;
use core_course\cached_cm_info;
use mod_smoothlingua\event\lesson_read_failed;
use mod_smoothlingua\local\content\asset_file;
use mod_smoothlingua\local\content\cleanup;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\meeting\access as meeting_access;
use mod_smoothlingua\local\meeting\calendar as meeting_calendar;
use mod_smoothlingua\local\player\page_view;
use mod_smoothlingua\output\lesson;

defined('MOODLE_INTERNAL') || die();

/**
 * Объявляет поддерживаемые возможности элемента курса.
 *
 * @param string $feature Идентификатор возможности Moodle.
 * @return bool|string|null Поддержка, назначение элемента или NULL для остальных возможностей.
 */
function smoothlingua_supports($feature) {
    return match ($feature) {
        FEATURE_MOD_INTRO, FEATURE_SHOW_DESCRIPTION, FEATURE_BACKUP_MOODLE2,
        FEATURE_COMPLETION_HAS_RULES, FEATURE_COMPLETION_TRACKS_VIEWS, FEATURE_GROUPS, FEATURE_GROUPINGS => true,
        FEATURE_MOD_PURPOSE => MOD_PURPOSE_CONTENT,
        default => null,
    };
}

/**
 * Добавляет учебные страницы SmoothLingua в навигацию курса.
 *
 * @param navigation_node $navigation Узел настроек курса.
 * @param stdClass $course Запись курса Moodle.
 * @param context_course $context Контекст курса.
 */
function mod_smoothlingua_extend_navigation_course($navigation, $course, $context): void {
    global $USER;

    if ((int) $course->id === (int) SITEID || !isloggedin() || isguestuser()) {
        return;
    }
    if (meeting_access::can_list($course, (int) $USER->id)) {
        $navigation->add(
            get_string('meetings', 'mod_smoothlingua'),
            new url('/mod/smoothlingua/meetings.php', ['id' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'smoothlingua_meetings',
        );
    }
    if (is_enrolled($context, null, '', true) || has_capability('mod/smoothlingua:manageassignments', $context)) {
        $navigation->add(
            get_string('speakingchats', 'mod_smoothlingua'),
            new url('/mod/smoothlingua/speakinglist.php', ['id' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'smoothlingua_speaking',
        );
    }
    $path = match (true) {
        has_capability('mod/smoothlingua:manageassignments', $context) => '/mod/smoothlingua/assignments.php',
        has_capability('mod/smoothlingua:managepeerassignments', $context) => '/mod/smoothlingua/peerassignments.php',
        default => null,
    };
    if ($path !== null) {
        $navigation->add(
            get_string('courseassignments', 'mod_smoothlingua'),
            new url($path, ['id' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'smoothlingua_assignments',
        );
    }
    $links = smoothlingua_review_course_links($course, (int) $USER->id);
    foreach ($links as $key => $link) {
        $navigation->add($link['label'], $link['url'], navigation_node::TYPE_SETTING, null, $key);
    }
}

/**
 * Применяет текущий допуск участника к личному событию встречи.
 *
 * @param calendar_event $event Событие из фабрики Moodle.
 * @param int $userid Пользователь, для которого Core запрашивает видимость.
 * @return bool Видимость события.
 */
function mod_smoothlingua_core_calendar_is_event_visible(\calendar_event $event, $userid = 0): bool {
    global $USER;
    $subject = $userid === 0 ? (int) ($USER->id ?? 0) : (int) $userid;
    return $subject > 0 && meeting_calendar::is_visible($event, $subject, di::get(clock::class)->time());
}

/**
 * Собирает разрешённые ссылки на ручную проверку для навигации курса и пар.
 *
 * @param stdClass $course Курс Moodle.
 * @param int $userid Пользователь Moodle.
 * @return array<string,array{label:string,url:url}> Ссылки в разрешённых областях.
 */
function smoothlingua_review_course_links(stdClass $course, int $userid): array {
    $links = [];
    if ($course->deletioninprogress) {
        return $links;
    }
    foreach (['peer', 'teacher'] as $stage) {
        if (smoothlingua_review_queue_scope($course, $userid, $stage)['allowed']) {
            $links['smoothlingua_' . $stage . '_review'] = [
                'label' => get_string('review' . $stage . 'queue', 'mod_smoothlingua'),
                'url' => new url('/mod/smoothlingua/reviewqueue.php', ['id' => $course->id, 'stage' => $stage]),
            ];
        }
    }
    if (has_capability('mod/smoothlingua:managereviewsettings', context_course::instance($course->id), $userid)) {
        $links['smoothlingua_review_settings'] = [
            'label' => get_string('reviewsettings', 'mod_smoothlingua'),
            'url' => new url('/mod/smoothlingua/reviewsettings.php', ['id' => $course->id]),
        ];
    }
    return $links;
}

/**
 * Ограничивает вход в очередь курса и фильтр её уроков по действующим правам Moodle.
 *
 * @param stdClass $course Курс Moodle.
 * @param int $userid Текущий пользователь.
 * @param string $stage Стадия peer или teacher.
 * @return array{allowed:bool,modules:array<int,cm_info>} Допуск к списку и видимые уроки для фильтра.
 */
function smoothlingua_review_queue_scope(stdClass $course, int $userid, string $stage): array {
    global $DB;

    $courseid = (int) $course->id;
    $empty = ['allowed' => false, 'modules' => []];
    if ($courseid === (int) SITEID || $course->deletioninprogress || $userid <= 0 || isguestuser($userid)) {
        return $empty;
    }
    $context = context_course::instance($courseid);
    if (!$DB->record_exists('user', ['id' => $userid, 'deleted' => 0, 'suspended' => 0])
            || !is_enrolled($context, $userid, '', true) || !can_access_course($course, $userid, '', true)) {
        return $empty;
    }
    $capability = 'mod/smoothlingua:' . $stage . 'review';
    $modules = [];
    foreach (get_fast_modinfo($course, $userid)->get_instances_of('smoothlingua') as $cm) {
        if ($cm->uservisible && !$cm->deletioninprogress && has_capability($capability, $cm->context, $userid)
                && has_capability('mod/smoothlingua:view', $cm->context, $userid)) {
            $modules[$cm->id] = $cm;
        }
    }
    return ['allowed' => $modules !== [] || has_capability($capability, $context, $userid), 'modules' => $modules];
}

/**
 * Читает канонический числовой параметр маршрута ручной проверки.
 *
 * @param mixed $raw Неочищенное значение параметра GET.
 * @param int $minimum Минимальное значение.
 * @param int $maximum Максимальное значение.
 * @return int|null Число, прошедшее проверку формы и диапазона.
 */
function smoothlingua_review_route_number(mixed $raw, int $minimum = 1, int $maximum = PHP_INT_MAX): ?int {
    if (!is_string($raw)) {
        return null;
    }
    $value = clean_param($raw, PARAM_INT);
    return (string) $value === $raw && $value >= $minimum && $value <= $maximum ? $value : null;
}

/**
 * Устанавливает приватный режим для страниц с сохранёнными работами и результатами.
 */
function smoothlingua_review_private_page(): void {
    global $PAGE;

    $PAGE->set_cacheable(false);
    header('Cache-Control: private, no-store, max-age=0, no-transform');
}

/**
 * Публикует настройку своего условия завершения в кэше элемента курса.
 *
 * @param stdClass $coursemodule Запись элемента курса от Moodle.
 * @return cached_cm_info|null Данные экземпляра для кэша курса.
 */
function smoothlingua_get_coursemodule_info(stdClass $coursemodule): ?cached_cm_info {
    global $CFG, $DB;

    require_once($CFG->libdir . '/completionlib.php');

    $instance = $DB->get_record('smoothlingua', [
        'id' => $coursemodule->instance,
        'course' => $coursemodule->course,
    ], 'name,intro,introformat,completionalltasks');
    if ($instance === false) {
        return null;
    }

    $info = new cached_cm_info();
    $info->name = $instance->name;
    if (!empty($coursemodule->showdescription)) {
        $info->content = format_module_intro('smoothlingua', $instance, $coursemodule->id, false);
    }
    if ((int) $coursemodule->completion === COMPLETION_TRACKING_AUTOMATIC) {
        $info->customdata['customcompletionrules']['completionalltasks'] = (int) $instance->completionalltasks;
    }
    return $info;
}

/**
 * Создаёт экземпляр для подготовленного урока в транзакции add_moduleinfo() под блокировками импорта.
 *
 * @param stdClass $data Данные элемента курса с серверными идентификаторами lessonid и importlessonid.
 * @param moodleform_mod|null $mform Форма Moodle. Новый урок создаётся только операцией импорта.
 * @return int Идентификатор созданного экземпляра.
 */
function smoothlingua_add_instance($data, $mform = null) {
    global $DB, $USER;

    if ($mform !== null || !is_int($data->lessonid ?? null) || $data->lessonid <= 0
            || !is_int($data->importlessonid ?? null) || $data->importlessonid <= 0) {
        throw new moodle_exception('manualcreationdisabled', 'mod_smoothlingua');
    }

    $courseid = (int) ($data->course ?? 0);
    $title = smoothlingua_get_addition_title(
        $data->lessonid,
        $data->importlessonid,
        $courseid,
        (int) ($data->coursemodule ?? 0),
        (int) ($USER->id ?? 0),
    );
    $data->name = smoothlingua_instance_name($title);
    $now = time();

    return (int) $DB->insert_record('smoothlingua', [
        'course' => $courseid,
        'lessonid' => $data->lessonid,
        'name' => $data->name,
        'intro' => $data->intro,
        'introformat' => (int) $data->introformat,
        'completionalltasks' => (int) !empty($data->completionalltasks),
        'timecreated' => $now,
        'timemodified' => $now,
    ]);
}

/**
 * Проверяет резервацию и возвращает исходный заголовок подготовленного урока.
 *
 * @param int $lessonid Постоянный идентификатор урока.
 * @param int $importlessonid Идентификатор записи плана.
 * @param int $courseid Идентификатор курса для нового элемента.
 * @param int $cmid Идентификатор ещё не привязанного элемента курса, созданного Moodle.
 * @param int $userid Идентификатор инициатора, от которого выполняется импорт.
 * @return string Полный заголовок подготовленного дерева.
 */
function smoothlingua_get_addition_title(int $lessonid, int $importlessonid, int $courseid, int $cmid, int $userid): string {
    global $DB;

    $sql = "SELECT c.title
              FROM {smoothlingua_lesson} l
              JOIN {smoothlingua_imp_lesson} p ON p.lessonid = l.id AND p.sourcekey = l.sourcekey
              JOIN {smoothlingua_import} i ON i.id = p.importid AND i.courseid = l.courseid
              JOIN {smoothlingua_content} c ON c.importlessonid = p.id AND c.lessonid = l.id AND c.version = p.version
              JOIN {course_modules} cm ON cm.course = l.courseid
              JOIN {modules} m ON m.id = cm.module
             WHERE l.id = :lessonid AND l.courseid = :courseid AND l.currentcontentid IS NULL
               AND p.id = :planid AND p.status = :planstatus AND p.expectedversion IS NULL
               AND p.timeprepared IS NOT NULL AND p.timepublished IS NULL AND p.cmid IS NULL AND p.createdcm = 0
               AND i.mode = :mode AND i.phase = :phase AND i.status = :jobstatus AND i.userid = :userid
               AND c.status = :contentstatus
               AND cm.id = :cmid AND cm.instance = 0 AND m.name = :modname
               AND NOT EXISTS (SELECT 1 FROM {smoothlingua} s WHERE s.lessonid = l.id)";
    $title = $DB->get_field_sql($sql, [
        'lessonid' => $lessonid,
        'courseid' => $courseid,
        'planid' => $importlessonid,
        'planstatus' => 'ready',
        'mode' => 'add',
        'phase' => 'publishing',
        'jobstatus' => 'running',
        'userid' => $userid,
        'contentstatus' => 'ready',
        'cmid' => $cmid,
        'modname' => 'smoothlingua',
    ]);
    if ($title === false) {
        throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
    }
    return text_storage::decode($title);
}

/**
 * Преобразует исходный заголовок в простое имя элемента Moodle.
 *
 * @param string $title Полный заголовок урока.
 * @return string Имя длиной не более 255 символов.
 */
function smoothlingua_instance_name(string $title): string {
    $title = preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', '', fix_utf8($title)) ?? '';
    $name = trim(strip_tags(clean_param($title, PARAM_TEXT)));
    $name = $name === '' ? get_string('modulename', 'mod_smoothlingua') : $name;
    return core_text::substr($name, 0, 255);
}

/**
 * Сохраняет поля экземпляра, редактируемые через штатную форму элемента курса.
 *
 * @param stdClass $data Данные редактирования от Moodle.
 * @param moodleform_mod|null $mform Штатная форма элемента курса.
 * @return bool Существующий экземпляр обновлён.
 */
function smoothlingua_update_instance($data, $mform) {
    $courseid = (int) ($data->course ?? 0);
    $instanceid = (int) ($data->instance ?? 0);
    $cmid = (int) ($data->coursemodule ?? 0);
    if ($courseid <= 0 || $instanceid <= 0 || $cmid <= 0) {
        return false;
    }

    $courselock = deletion_fence::lock_course($courseid, 30, 300);
    if ($courselock === false) {
        return false;
    }
    try {
        $owner = smoothlingua_read_edit_owner($courseid, $instanceid, $cmid);
        if ($owner === false) {
            return false;
        }
        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lessonlock = $factory->get_lock('lesson:' . $owner->sourcekey, 0, 300);
        if ($lessonlock === false) {
            return false;
        }
        try {
            $fresh = smoothlingua_read_edit_owner($courseid, $instanceid, $cmid);
            if ($fresh === false || (array) $fresh !== (array) $owner) {
                return false;
            }
            return smoothlingua_save_instance_edit($fresh, $data);
        } finally {
            $lessonlock->release();
        }
    } finally {
        $courselock->release();
    }
}

/**
 * Читает точного владельца штатной правки и существующий контекст его файлов.
 *
 * @internal
 * @param int $courseid Идентификатор курса из штатного редактирования.
 * @param int $instanceid Идентификатор редактируемого экземпляра.
 * @param int $cmid Идентификатор элемента, для которого Moodle проверил право редактирования.
 * @return stdClass|false Владелец с подтверждённым ключом урока или отсутствие точной связи.
 */
function smoothlingua_read_edit_owner(int $courseid, int $instanceid, int $cmid): stdClass|false {
    global $DB;

    $sql = "SELECT s.id, s.deletioncmid, cm.id AS cmid,
                   cm.deletioninprogress AS cmdeleting, c.deletioninprogress AS coursedeleting,
                   l.id AS lessonid, l.sourceid, l.sourcekey, l.currentcontentid, ctx.id AS contextid
              FROM {course_modules} cm
              JOIN {modules} m ON m.id = cm.module AND m.name = :modname
              JOIN {course} c ON c.id = cm.course
              JOIN {smoothlingua} s ON s.id = cm.instance AND s.course = cm.course
              JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = cm.course
         LEFT JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
             WHERE cm.id = :cmid AND cm.course = :courseid AND s.id = :instanceid
               AND NOT EXISTS (SELECT 1 FROM {course_modules} othercm
                                WHERE othercm.module = cm.module AND othercm.instance = cm.instance AND othercm.id <> cm.id)";
    $owner = $DB->get_record_sql($sql, [
        'modname' => 'smoothlingua',
        'contextlevel' => CONTEXT_MODULE,
        'cmid' => $cmid,
        'courseid' => $courseid,
        'instanceid' => $instanceid,
    ]);
    if ($owner === false) {
        return false;
    }
    try {
        $sourceid = text_storage::decode($owner->sourceid);
    } catch (UnexpectedValueException) {
        return false;
    }
    return $sourceid !== null && identity::lesson_key($sourceid) === $owner->sourcekey ? $owner : false;
}

/**
 * Применяет штатную правку под блокировками подтверждённого владельца.
 *
 * @internal
 * @param stdClass $owner Точные связи элемента, экземпляра, урока и контекста.
 * @param stdClass $data Поля штатной формы, подготовленные Moodle.
 * @return bool Поля экземпляра сохранены.
 */
function smoothlingua_save_instance_edit(stdClass $owner, stdClass $data): bool {
    global $DB;

    if ($owner->deletioncmid !== null) {
        if ((int) $owner->deletioncmid === (int) $owner->cmid && $owner->currentcontentid === null
                && $owner->contextid !== null) {
            // Moodle сохраняет файлы описания до вызова update_instance.
            get_file_storage()->delete_area_files((int) $owner->contextid, 'mod_smoothlingua', 'intro', 0);
        }
        return false;
    }
    if ((int) $owner->cmdeleting !== 0 || (int) $owner->coursedeleting !== 0) {
        return false;
    }
    $record = [
        'id' => $owner->id,
        'name' => $data->name,
        'intro' => $data->intro,
        'introformat' => (int) $data->introformat,
        'timemodified' => time(),
    ];
    if (isset($data->completionalltasks)) {
        $record['completionalltasks'] = (int) !empty($data->completionalltasks);
    }
    return $DB->update_record('smoothlingua', $record);
}

/**
 * Открывает охват удаления элемента до штатного снимка корзины курса.
 *
 * @param stdClass $cm Запись элемента курса, переданная Moodle.
 */
function smoothlingua_pre_course_module_delete($cm): void {
    deletion_fence::begin_module($cm);
}

/**
 * Открывает охват удаления курса до штатного снимка корзины категории.
 *
 * @param stdClass $course Запись курса, переданная Moodle.
 */
function smoothlingua_pre_course_delete($course): void {
    deletion_fence::begin_course($course);
}

/**
 * Рекомендует фон только для текущей штатной постановки уборки скрытого элемента.
 *
 * @return bool Управляемая порция запросила постановку.
 */
function smoothlingua_course_module_background_deletion_recommended(): bool {
    return deletion_fence::recommends_stage_module_deletion();
}

/**
 * Удаляет экземпляр и принадлежащие ему данные до удаления контекста Moodle.
 *
 * @param int|string $id Идентификатор экземпляра SmoothLingua из Moodle.
 * @return bool Экземпляр удалён или уже отсутствует.
 */
function smoothlingua_delete_instance($id) {
    return cleanup::delete_instance((int) $id);
}

/**
 * Передаёт выдачу файла урока или принятой сдачи владельцу файлов.
 *
 * @param stdClass $course Курс элемента.
 * @param cm_info|stdClass|null $cm Элемент курса, разрешённый Moodle.
 * @param context $context Контекст запроса файла.
 * @param string $filearea Файловая область из URL.
 * @param array $args Аргументы URL после файловой области.
 * @param bool|int $forcedownload Запрос на принудительную загрузку. Moodle передаёт 0 по умолчанию.
 * @param array $options Параметры выдачи Moodle.
 * @return bool Возвращает false при отказе. Успешная выдача завершает HTTP-ответ.
 */
function smoothlingua_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if (!in_array($filearea, ['lessonasset', 'attemptasset'], true) || $context->contextlevel !== CONTEXT_MODULE || !$cm) {
        return false;
    }

    $cm = $cm instanceof cm_info ? $cm : cm_info::create($cm);
    return asset_file::serve($course, $cm, $context, $filearea, $args, (bool) $forcedownload, $options);
}

/**
 * Объявляет настройки показа, которые пользователь может изменить для себя.
 *
 * @return array[] Определения Preference API.
 */
function mod_smoothlingua_user_preferences(): array {
    $definition = [
        'type' => PARAM_BOOL,
        'null' => NULL_NOT_ALLOWED,
        'default' => false,
        'permissioncallback' => [core_user::class, 'is_current_user'],
    ];
    return [
        'smoothlingua_hidecompleted' => $definition,
        'smoothlingua_autoexpand' => $definition,
    ];
}

/**
 * Выдаёт актуальную проекцию управляемого варианта через Moodle Fragment API.
 *
 * @param array $args Аргументы Fragment API с контекстом, установленным ядром.
 * @return string HTML подтверждённого ответа.
 */
function mod_smoothlingua_output_fragment_managed_variant(array $args): string {
    global $CFG, $PAGE, $USER;

    [$course, $cm, $context] = smoothlingua_require_fragment_module($args['context'] ?? null);

    [$route, $pick] = smoothlingua_parse_managed_fragment($args);
    try {
        $prepared = page_view::prepare($cm, $context, (int) $USER->id, $route, $pick);
    } catch (moodle_exception $exception) {
        smoothlingua_log_managed_fragment_failure($context, $exception);
        throw $exception;
    }

    foreach ($prepared['failures'] as $failure) {
        lesson_read_failed::create(['context' => $context, 'other' => $failure])->trigger();
    }

    require_once($CFG->dirroot . '/course/lib.php');
    $courseurl = course_get_url($course) ?? new moodle_url('/course/view.php', ['id' => $course->id]);
    $editable = !isguestuser();
    $preferences = [
        'hidecompleted' => $editable && (bool) get_user_preferences('smoothlingua_hidecompleted', false),
        'autoexpand' => $editable && (bool) get_user_preferences('smoothlingua_autoexpand', false),
        'editable' => $editable,
    ];
    $output = $PAGE->get_renderer('core');
    $data = lesson::export($output, (int) $cm->id, $courseurl, $prepared, $preferences);
    $html = $output->render_from_template('mod_smoothlingua/lesson_managed_fragment', $data);
    if (!CLI_SCRIPT) {
        header('Cache-Control: private, no-store, max-age=0, no-transform');
    }
    return $html;
}

/**
 * Читает одну карточку в действующем интерактивном просмотре после локального выбора ветви.
 *
 * @param array $args Аргументы Fragment API с контекстом, установленным ядром.
 * @return string Карточка или указание открыть допущенный элемент заново.
 */
function mod_smoothlingua_output_fragment_work_variant(array $args): string {
    global $PAGE, $USER;

    [, $cm, $context] = smoothlingua_require_fragment_module($args['context'] ?? null);
    $userid = (int) $USER->id;
    if ($userid > 0 && !isguestuser($userid) && has_any_capability(
        ['mod/smoothlingua:viewallvariants', 'mod/smoothlingua:submit'],
        $context,
        $userid,
    )) {
        $request = smoothlingua_parse_work_variant_fragment($args);
        if ($request !== null) {
            return page_view::prepare_work_variant($cm, $context, $userid, $request);
        }
    }

    $url = new moodle_url('/mod/smoothlingua/view.php', ['id' => $cm->id]);
    return $PAGE->get_renderer('core')->render_from_template('mod_smoothlingua/lesson_managed_fragment', [
        'workresponse' => true,
        'refreshurl' => $url->out(false),
    ]);
}

/**
 * Разрешает только реальный модуль из контекста Fragment API.
 *
 * @internal
 * @param mixed $context Контекст, переданный ядром.
 * @return array{stdClass,cm_info,context_module} Допущенные курс, элемент и его контекст.
 */
function smoothlingua_require_fragment_module(mixed $context): array {
    if (!$context instanceof context_module || $context->instanceid <= 0) {
        throw new moodle_exception('invalidcoursemodule');
    }
    [$course, $cm] = get_course_and_cm_from_cmid($context->instanceid, 'smoothlingua');
    $coursecontext = $context->get_course_context(false);
    if ((int) $cm->id !== (int) $context->instanceid || (int) $cm->context->id !== $context->id || (int) $cm->instance <= 0
            || (int) $cm->course !== (int) $course->id
            || !$coursecontext instanceof context_course || (int) $coursecontext->instanceid !== (int) $course->id) {
        throw new moodle_exception('invalidcoursemodule');
    }
    require_login($course, false, $cm, false, true);
    require_capability('mod/smoothlingua:view', $context);
    return [$course, $cm, $context];
}

/**
 * Принимает ровно координаты чтения и проверяет форму обоих списков ветвей.
 *
 * @internal
 * @param array $args Сырые аргументы Fragment API.
 * @return array|null Типизированный запрос или неверная форма.
 */
function smoothlingua_parse_work_variant_fragment(array $args): ?array {
    $keys = ['page', 'contentid', 'ownerid', 'viewnonce', 'managedchoices', 'freechoices'];
    $hasassignment = array_key_exists('assignment', $args);
    if (count($args) !== count($keys) + 1 + (int) $hasassignment || ($hasassignment && !is_string($args['assignment']))) {
        return null;
    }
    foreach ($keys as $key) {
        if (!is_string($args[$key] ?? null)) {
            return null;
        }
    }
    if (preg_match('/\A[0-9a-f]{64}\z/', $args['page']) !== 1 || preg_match('/\A[0-9a-f]{32}\z/', $args['viewnonce']) !== 1) {
        return null;
    }
    $contentid = smoothlingua_work_variant_id($args['contentid']);
    $ownerid = smoothlingua_work_variant_id($args['ownerid']);
    $managed = smoothlingua_parse_work_variant_choices($args['managedchoices'], true);
    $free = smoothlingua_parse_work_variant_choices($args['freechoices'], false);
    if ($contentid === null || $ownerid === null || $managed === null || $free === null
            || array_intersect_key($managed, $free) !== []) {
        return null;
    }
    $request = [
        'page' => $args['page'],
        'contentid' => $contentid,
        'ownerid' => $ownerid,
        'viewnonce' => $args['viewnonce'],
        'managedchoices' => array_values($managed),
        'freechoices' => array_values($free),
    ];
    if ($hasassignment) {
        $request['assignment'] = $args['assignment'];
    }
    return $request;
}

/**
 * Принимает список пар и индексирует его точными ID без повторов.
 *
 * @internal
 * @param string $raw Список JSON с транспортным пределом в байтах.
 * @param bool $managed Обязателен ли ключ управляемой пары.
 * @return array<int,array{blockid:int,branchid:int,viewkey?:string}>|null Пары по ID блока или неверная форма.
 */
function smoothlingua_parse_work_variant_choices(string $raw, bool $managed): ?array {
    if (strlen($raw) > 65_536) {
        return null;
    }
    try {
        $items = json_decode($raw, false, 4, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }
    if (!is_array($items)) {
        return null;
    }
    $choices = [];
    foreach ($items as $item) {
        if (!$item instanceof stdClass || count((array) $item) !== ($managed ? 3 : 2)) {
            return null;
        }
        $blockid = smoothlingua_work_variant_id($item->blockid ?? null);
        $branchid = smoothlingua_work_variant_id($item->branchid ?? null);
        if ($blockid === null || $branchid === null || isset($choices[$blockid])) {
            return null;
        }
        $pair = ['blockid' => $blockid, 'branchid' => $branchid];
        if ($managed) {
            if (!is_string($item->viewkey ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $item->viewkey) !== 1) {
                return null;
            }
            $pair['viewkey'] = $item->viewkey;
        }
        $choices[$blockid] = $pair;
    }
    return $choices;
}

/**
 * Преобразует только канонический положительный идентификатор Moodle.
 *
 * @internal
 * @param mixed $value Исходная строка транспорта.
 * @return int|null ID без переполнения или неверная форма.
 */
function smoothlingua_work_variant_id(mixed $value): ?int {
    if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,18}\z/', $value) !== 1 || (string) (int) $value !== $value) {
        return null;
    }
    return (int) $value;
}

/**
 * Разбирает маршрут фрагмента и сверяет его целевую пару до чтения урока.
 *
 * @internal
 * @param array $args Именованные аргументы Fragment API.
 * @return array{array{sourceid:?string,locator:?string,choices:array<int,int>,assignments?:array<int,int>},
 *     array{block:int,branch:int,keepkey:string,navkey:string,viewnonce?:string}} Маршрут и подтверждённая форма выбора.
 */
function smoothlingua_parse_managed_fragment(array $args): array {
    foreach (['page', 'variant', 'block', 'branch', 'keepkey', 'navkey'] as $key) {
        if (!is_string($args[$key] ?? null)) {
            throw new moodle_exception('lessonpageinvalid', 'mod_smoothlingua');
        }
    }
    if (preg_match('/\A[1-9][0-9]*\z/', $args['block']) !== 1 || preg_match('/\A[1-9][0-9]*\z/', $args['branch']) !== 1
            || preg_match('/\A[0-9a-f]{64}\z/', $args['keepkey']) !== 1
            || preg_match('/\A[0-9a-f]{64}\z/', $args['navkey']) !== 1) {
        throw new moodle_exception('lessonpageinvalid', 'mod_smoothlingua');
    }

    $block = (int) $args['block'];
    $branch = (int) $args['branch'];
    $query = ['page' => $args['page'], 'variant' => $args['variant']];
    if (array_key_exists('assignment', $args)) {
        if (!is_string($args['assignment'])) {
            throw new moodle_exception('lessonpageinvalid', 'mod_smoothlingua');
        }
        $query['assignment'] = $args['assignment'];
    }
    $route = page_view::parse_request($query);
    if ((string) $block !== $args['block'] || (string) $branch !== $args['branch']
            || ($route['choices'][$block] ?? null) !== $branch) {
        throw new moodle_exception('lessonpageinvalid', 'mod_smoothlingua');
    }
    $pick = ['block' => $block, 'branch' => $branch, 'keepkey' => $args['keepkey'], 'navkey' => $args['navkey']];
    if (array_key_exists('viewnonce', $args)) {
        $nonce = $args['viewnonce'];
        if (!is_string($nonce) || preg_match('/\A[0-9a-f]{32}\z/', $nonce) !== 1) {
            throw new moodle_exception('lessonpageinvalid', 'mod_smoothlingua');
        }
        $pick['viewnonce'] = $nonce;
    }
    return [$route, $pick];
}

/**
 * Регистрирует конечную ошибку чтения после подтверждения контекста и права на просмотр.
 *
 * @internal
 * @param context_module $context Контекст подтверждённого элемента курса.
 * @param moodle_exception $exception Конечная ошибка подготовки, включая повторный конфликт.
 */
function smoothlingua_log_managed_fragment_failure(context_module $context, moodle_exception $exception): void {
    if ($exception->module !== 'mod_smoothlingua') {
        return;
    }

    $diagnosis = match ($exception->errorcode) {
        'lessonpageinvalid' => ['denied', 'invalidcontent'],
        'lessonpagenotfound', 'lessonvariantunavailable' => ['denied', 'notavailable'],
        'lessonunpublished' => ['denied', 'unpublished'],
        'lessonchanged', 'viewexpired' => ['operationfailure', 'changed'],
        'invalidcontentlink', 'identitycollision' => ['contentreadfailure', 'invalidcontent'],
        default => null,
    };
    if ($diagnosis === null) {
        return;
    }

    [$category, $reason] = $diagnosis;
    lesson_read_failed::create([
        'context' => $context,
        'other' => [
            'action' => 'page',
            'category' => $category,
            'reason' => $reason,
            'mode' => has_capability('mod/smoothlingua:viewallvariants', $context) ? 'staff' : 'learner',
        ],
    ])->trigger();
}
