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

declare(strict_types=1);

namespace mod_smoothlingua\local\meeting;

use calendar_event;
use core\output\html_writer;
use core\url;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Поддерживает личные события Moodle для подтверждённого времени встречи.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calendar {
    /** @var string Таблица связей с личными событиями. */
    private const string MAPPINGS = 'smoothlingua_meetcal';

    /**
     * Применяет проекцию текущего предложения под блокировками и в транзакции вызывающей стороны.
     *
     * @param int $meetingid Встреча.
     * @param int $now Серверное время предметного перехода.
     */
    public static function sync_locked(int $meetingid, int $now): void {
        global $CFG, $DB;
        $state = self::confirmed_state($meetingid, $now);
        if ($state === null) {
            self::delete_locked($meetingid);
            return;
        }

        require_once($CFG->dirroot . '/calendar/lib.php');
        $mappings = $DB->get_records(
            self::MAPPINGS,
            ['meetingid' => $meetingid],
            'userid',
            'userid, id, meetingid, proposalid, eventid',
        );
        foreach ($state['members'] as $userid) {
            $mapping = $mappings[$userid] ?? null;
            if ($mapping !== null && (int) $mapping->proposalid !== $state['proposalid']) {
                self::remove_mapping($mapping);
                unset($mappings[$userid]);
                $mapping = null;
            }
            // Прошедшая встреча сохраняет допущенные проекции прежних получателей.
            if ($state['historical'] && $mapping === null) {
                continue;
            }
            $properties = self::properties($state, $userid);
            if ($properties !== null) {
                self::store($meetingid, $state['proposalid'], $properties, $mapping);
                unset($mappings[$userid]);
            }
        }
        foreach ($mappings as $mapping) {
            self::remove_mapping($mapping);
        }
    }

    /**
     * Удаляет связи и принадлежащие им события в транзакции вызывающей стороны.
     *
     * @param int $meetingid Встреча под блокировкой.
     */
    public static function delete_locked(int $meetingid): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/calendar/lib.php');
        foreach ($DB->get_records(self::MAPPINGS, ['meetingid' => $meetingid], 'userid') as $mapping) {
            self::remove_mapping($mapping);
        }
    }

    /**
     * Проверяет живой допуск к событию для явного пользователя Calendar API.
     *
     * @param calendar_event $event Событие штатного календаря.
     * @param int $userid Запрашивающий пользователь.
     * @param int $now Серверное время чтения.
     * @return bool Может ли пользователь видеть текущую проекцию.
     */
    public static function is_visible(calendar_event $event, int $userid, int $now): bool {
        global $DB;
        if ($userid < 1 || (int) $event->id < 1) {
            return false;
        }
        if (!$DB->want_read_replica() || $DB->is_transaction_started()) {
            return self::visible_projection($event, $userid, $now);
        }
        // Отзыв допуска и смена предложения должны учитываться сразу, даже при задержке реплики.
        $transaction = $DB->start_delegated_transaction();
        try {
            $visible = self::visible_projection($event, $userid, $now);
        } catch (Throwable $failure) {
            $transaction->rollback($failure);
        }
        $transaction->allow_commit();
        return $visible;
    }

    /**
     * Сверяет запрошенное событие с его записью Core и действующей проекцией.
     *
     * @param calendar_event $event Событие штатного календаря.
     * @param int $userid Запрашивающий пользователь.
     * @param int $now Серверное время чтения.
     * @return bool Соответствуют ли событие и допуск текущему предложению.
     */
    private static function visible_projection(calendar_event $event, int $userid, int $now): bool {
        global $DB;
        $mapping = $DB->get_record(self::MAPPINGS, ['eventid' => (int) $event->id, 'userid' => $userid]);
        if ($mapping === false) {
            return false;
        }
        // Фабрика Core вправе подставить ID запрашивающего пользователя в объект callback.
        $record = $DB->get_record('event', ['id' => (int) $mapping->eventid]);
        if ($record === false || !self::owns_event($record, $userid)) {
            return false;
        }
        $state = self::confirmed_state((int) $mapping->meetingid, $now);
        if ($state === null || $state['proposalid'] !== (int) $mapping->proposalid) {
            return false;
        }
        $expected = self::properties($state, $userid);
        if ($expected === null || !self::matches($record, $expected)) {
            return false;
        }
        $shown = $event->properties(false);
        return self::owns_event($shown, $userid)
            && $shown->name === $expected->name
            && (int) $shown->visible === $expected->visible
            && (int) $shown->format === $expected->format
            && (int) $shown->timestart === $expected->timestart
            && (int) $shown->timeduration === $expected->timeduration
            && $shown->description === $expected->description;
    }

    /**
     * Читает действующий или исторический подтверждённый интервал.
     *
     * @param int $meetingid Встреча.
     * @param int $now Серверное время.
     * @return array|null Действительное состояние из reader::state().
     */
    private static function confirmed_state(int $meetingid, int $now): ?array {
        $state = reader::state($meetingid, $now);
        return $state !== null && $state['time_state'] === 'confirmed' && $state['proposalstatus'] === 'confirmed' ? $state : null;
    }

    /**
     * Строит полную запись Core из проверенных ссылок и локали получателя.
     *
     * @param array $state Подтверждённое состояние встречи.
     * @param int $userid Получатель личного события.
     * @return stdClass|null Свойства Calendar API при наличии допуска.
     */
    private static function properties(array $state, int $userid): ?stdClass {
        global $DB;
        if ($userid < 1) {
            return null;
        }
        $admitted = access::meeting($state, $userid);
        $lessons = $admitted === null ? [] : links::lessons($admitted['goals']);
        if ($lessons === []) {
            return null;
        }
        $language = $DB->get_field('user', 'lang', ['id' => $userid, 'deleted' => 0, 'suspended' => 0]);
        if ($language === false) {
            return null;
        }
        return self::event_properties($state['meetingid'], $state['proposal'], $userid, $language, $lessons);
    }

    /**
     * Формирует одноразовое личное событие с прямыми ссылками.
     *
     * @param int $meetingid Встреча.
     * @param array{timestart:int,durationmins:int} $proposal Подтверждённый интервал.
     * @param int $userid Получатель личного события.
     * @param string $language Язык профиля пользователя.
     * @param array<int,array{cmid:int,label:string,url:url}> $lessons Доступные уроки по cmid.
     * @return stdClass Поля для Calendar API.
     */
    private static function event_properties(
        int $meetingid,
        array $proposal,
        int $userid,
        string $language,
        array $lessons,
    ): stdClass {
        global $CFG;
        $strings = get_string_manager();
        $language = $language !== '' ? $language : ($CFG->lang ?? 'en');
        $language = $strings->translation_exists($language) ? $language : 'en';
        $details = new url('/mod/smoothlingua/meeting.php', ['meetingid' => $meetingid]);
        $detailslabel = $strings->get_string('meetingcalendardetails', 'mod_smoothlingua', null, $language);
        $description = html_writer::tag('p', html_writer::link($details, s($detailslabel)));
        $lessonlinks = [];
        $singlelesson = count($lessons) === 1;
        foreach ($lessons as $lesson) {
            $label = $singlelesson
                ? $strings->get_string('meetingcalendarlesson', 'mod_smoothlingua', null, $language)
                : $strings->get_string('meetingcalendarlessonnamed', 'mod_smoothlingua', $lesson['label'], $language);
            $lessonlinks[] = html_writer::link($lesson['url'], s($label));
        }
        return (object) [
            'name' => $strings->get_string('meetingcalendarname', 'mod_smoothlingua', null, $language),
            'description' => clean_text($description . html_writer::alist($lessonlinks), FORMAT_HTML),
            // Moodle объявляет FORMAT_HTML строкой, а Calendar API хранит числовой формат.
            'format' => (int) FORMAT_HTML,
            'component' => 'mod_smoothlingua',
            'eventtype' => 'user',
            'userid' => $userid,
            'courseid' => 0,
            'groupid' => 0,
            'categoryid' => 0,
            'instance' => 0,
            'repeatid' => 0,
            'modulename' => '',
            'type' => CALENDAR_EVENT_TYPE_ACTION,
            'visible' => 1,
            'subscriptionid' => null,
            'priority' => null,
            'uuid' => '',
            'timestart' => $proposal['timestart'],
            'timeduration' => $proposal['durationmins'] * MINSECS,
            'timesort' => null,
        ];
    }

    /**
     * Сохраняет событие и устойчивую связь с текущей версией предложения.
     *
     * @param int $meetingid Встреча.
     * @param int $proposalid Текущая версия.
     * @param stdClass $expected Желаемое событие.
     * @param stdClass|null $mapping Сохранённая связь для этой версии и получателя.
     */
    private static function store(int $meetingid, int $proposalid, stdClass $expected, ?stdClass $mapping): void {
        global $DB;
        $record = $mapping === null ? null : self::mapped_event($mapping);
        if ($record !== null) {
            if (!self::matches($record, $expected) && !calendar_event::load($record)->update($expected, false)) {
                throw new RuntimeException('calendar_update_failed');
            }
            return;
        }

        $event = calendar_event::create($expected, false);
        if ($event === false || (int) $event->id < 1) {
            throw new RuntimeException('calendar_create_failed');
        }
        $eventid = (int) $event->id;
        if ($mapping !== null) {
            $saved = $DB->set_field(self::MAPPINGS, 'eventid', $eventid, ['id' => $mapping->id]);
        } else {
            $saved = $DB->insert_record(self::MAPPINGS, [
                'meetingid' => $meetingid,
                'proposalid' => $proposalid,
                'userid' => $expected->userid,
                'eventid' => $eventid,
            ]);
        }
        if (!$saved) {
            throw new RuntimeException('calendar_mapping_save_failed');
        }
    }

    /**
     * Удаляет своё событие и затем связь, в том числе при отсутствии записи Core.
     *
     * @param stdClass $mapping Сохранённая связь.
     */
    private static function remove_mapping(stdClass $mapping): void {
        global $DB;
        $record = self::mapped_event($mapping);
        if ($record !== null && !calendar_event::load($record)->delete(false)) {
            throw new RuntimeException('calendar_delete_failed');
        }
        if (!$DB->delete_records(self::MAPPINGS, ['id' => $mapping->id])) {
            throw new RuntimeException('calendar_mapping_delete_failed');
        }
    }

    /**
     * Различает отсутствие события и конфликт принадлежности по сохранённой связи.
     *
     * @param stdClass $mapping Сохранённая связь.
     * @return stdClass|null Снимок строки Core для безопасного изменения.
     */
    private static function mapped_event(stdClass $mapping): ?stdClass {
        global $DB;
        $record = $DB->get_record('event', ['id' => (int) $mapping->eventid]);
        if ($record === false) {
            return null;
        }
        if (!self::owns_event($record, (int) $mapping->userid)) {
            debugging("calendar_owner_conflict meetingid={$mapping->meetingid} eventid={$mapping->eventid}", DEBUG_DEVELOPER);
            return null;
        }
        return $record;
    }

    /**
     * Проверяет владельца, личную область и отсутствие повторов или подписки.
     *
     * @param stdClass $record Строка Core или свойства объекта callback.
     * @param int $userid Ожидаемый владелец.
     * @return bool Принадлежит ли запись проекции данного получателя.
     */
    private static function owns_event(stdClass $record, int $userid): bool {
        return $userid > 0
            && (int) $record->userid === $userid
            && $record->component === 'mod_smoothlingua'
            && $record->eventtype === 'user'
            && (int) $record->courseid === 0
            && (int) $record->groupid === 0
            && (int) $record->categoryid === 0
            && (int) $record->instance === 0
            && (int) $record->repeatid === 0
            && ($record->modulename === '' || $record->modulename === 0)
            && empty($record->subscriptionid);
    }

    /**
     * Сравнивает сохранённые значения без учёта представления целых чисел драйвером Moodle.
     *
     * @param stdClass $record Строка Core.
     * @param stdClass $expected Канонические свойства события.
     * @return bool Совпадает ли строка с текущей проекцией.
     */
    private static function matches(stdClass $record, stdClass $expected): bool {
        foreach ($expected as $field => $value) {
            $stored = $record->{$field};
            if ((is_int($value) ? (int) $stored : $stored) !== $value) {
                return false;
            }
        }
        return true;
    }
}
