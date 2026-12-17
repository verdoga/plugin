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

declare(strict_types=1);

namespace mod_smoothlingua\local\meeting;

use calendar_event;
use core\url;
use core_calendar\local\api as calendar_api;
use core_courseformat\formatactions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Throwable;

require_once(__DIR__ . '/calendar_fixture.php');

/**
 * Проверяет личные события встречи и границу доступа штатного календаря Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(calendar::class)]
final class calendar_test extends \advanced_testcase {
    use calendar_fixture;

    /** Последнее согласие публикует личное событие каждого участника в штатном календаре. */
    public function test_final_consent_publishes_stock_personal_events(): void {
        global $DB;

        [$goal] = $this->publish_calendar_goals('first');
        $meeting = $this->propose_calendar_meeting($goal);
        self::assertSame([], $this->calendar_mappings($meeting['meetingid']));
        self::assertSame([], $this->visible_calendar_ids($this->first));
        $this->apply_calendar_command($this->second, 'accept_time', $meeting);
        $mappings = $this->calendar_mappings($meeting['meetingid']);
        self::assertSame([$this->first, $this->second], array_keys($mappings));
        self::assertNotEquals($mappings[$this->first]->eventid, $mappings[$this->second]->eventid);
        self::assertSame([], $this->visible_calendar_ids($this->outsider));

        $formattedtimes = [];
        foreach ($mappings as $userid => $mapping) {
            self::assertSame($meeting['proposalid'], (int) $mapping->proposalid);
            $eventid = (int) $mapping->eventid;
            $event = calendar_event::load($eventid);
            $this->assert_native_personal_event($event, $userid);
            self::assertSame([$eventid], $this->visible_calendar_ids($userid));
            $details = $this->calendar_details($userid, $eventid);
            $this->assert_stock_details($details, $eventid, $goal['cmid'], $meeting['meetingid']);
            $formattedtimes[] = $details['formattedtime'];
            $user = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
            self::assertSame([], calendar_api::get_action_events_by_timesort(self::START, self::START + HOURSECS, user: $user));
        }
        self::assertNotSame($formattedtimes[0], $formattedtimes[1]);
    }

    /** Определяет владельца по сохранённой связи даже при замене userid в объекте Core. */
    public function test_visibility_checks_verified_mapping_owner(): void {
        $meeting = $this->confirm_calendar_meeting();
        $mappings = $this->calendar_mappings($meeting['meetingid']);
        $eventid = (int) $mappings[$this->first]->eventid;
        $event = calendar_event::load($eventid);

        $this->setUser($this->first);
        self::assertTrue(mod_smoothlingua_core_calendar_is_event_visible($event));
        $unmapped = $this->copy_calendar_event($event, 'mod_smoothlingua', $this->first);
        $this->assert_calendar_details_denied($this->first, (int) $unmapped->id);
        $this->setUser($this->second);
        self::assertTrue(mod_smoothlingua_core_calendar_is_event_visible($event, $this->first));
        $event->userid = $this->second;
        self::assertFalse(mod_smoothlingua_core_calendar_is_event_visible($event, $this->second));
        self::assertFalse(mod_smoothlingua_core_calendar_is_event_visible($event));
        $this->assert_calendar_details_denied($this->second, $eventid);
        $this->assert_calendar_details_denied($this->outsider, $eventid);
    }

    /** Добавление целей сохраняет событие, устраняет дубли уроков и экранирует названия. */
    public function test_attach_updates_verified_lesson_links_in_place(): void {
        global $DB;

        [$firstgoal, $samecm] = $this->publish_calendar_goals('first', 'another');
        $meeting = $this->propose_calendar_meeting($firstgoal);
        $this->apply_calendar_command($this->second, 'accept_time', $meeting);
        $before = $this->calendar_mappings($meeting['meetingid']);
        $title = 'Речь 2 < 3 & "café" > 1';
        $this->add_calendar_lesson($title);
        [$othercm] = $this->publish_calendar_goals('third');
        $DB->set_field('smoothlingua_content', 'title', $title, ['id' => $this->contentid]);

        $this->apply_calendar_command($this->first, 'attach', $meeting + $samecm);
        $this->apply_calendar_command($this->first, 'attach', $meeting + $othercm);
        self::assertEquals($before, $this->calendar_mappings($meeting['meetingid']));
        foreach ($before as $userid => $mapping) {
            $eventid = (int) $mapping->eventid;
            $details = $this->calendar_details($userid, $eventid);
            self::assertSame(self::START, $details['timestart']);
            $anchors = $this->calendar_anchors($details['description']);
            $this->assert_calendar_hrefs($anchors, $meeting['meetingid'], [$firstgoal['cmid'], $othercm['cmid']]);
            $labels = array_column($anchors, 'label', 'href');
            self::assertStringContainsString($title, $labels[$this->lesson_url($othercm['cmid'])]);
        }
    }

    /** До сверки устаревший HTML скрывается только от потерявшего доступ адресата. */
    public function test_live_calendar_visibility_and_per_recipient_reconciliation(): void {
        [$firstgoal] = $this->publish_calendar_goals('first');
        $meeting = $this->propose_calendar_meeting($firstgoal);
        $this->apply_calendar_command($this->second, 'accept_time', $meeting);
        $this->add_calendar_lesson('Second lesson');
        [$othergoal] = $this->publish_calendar_goals('other');
        $this->apply_calendar_command($this->first, 'attach', $meeting + $othergoal);
        $mappings = $this->calendar_mappings($meeting['meetingid']);
        $firstevent = (int) $mappings[$this->first]->eventid;
        $secondevent = (int) $mappings[$this->second]->eventid;
        $this->restrict_lesson_to_first($othergoal['cmid']);

        self::assertTrue(get_fast_modinfo($this->courseid, $this->first)->get_cm($othergoal['cmid'])->uservisible);
        self::assertFalse(get_fast_modinfo($this->courseid, $this->second)->get_cm($othergoal['cmid'])->uservisible);
        self::assertSame([$firstevent], $this->visible_calendar_ids($this->first));
        self::assertSame([], $this->visible_calendar_ids($this->second));
        $this->assert_calendar_details_denied($this->second, $secondevent);
        self::assertEquals($mappings, $this->calendar_mappings($meeting['meetingid']));

        $this->reconcile_calendar($meeting['meetingid']);
        self::assertEquals($mappings, $this->calendar_mappings($meeting['meetingid']));
        $first = $this->calendar_details($this->first, $firstevent);
        $second = $this->calendar_details($this->second, $secondevent);
        $this->assert_calendar_hrefs($this->calendar_anchors($first['description']), $meeting['meetingid'], [
            $firstgoal['cmid'], $othergoal['cmid'],
        ]);
        $this->assert_calendar_hrefs($this->calendar_anchors($second['description']), $meeting['meetingid'], [$firstgoal['cmid']]);
        $this->restrict_lesson_to_first($firstgoal['cmid']);
        $this->reconcile_calendar($meeting['meetingid']);
        self::assertSame([$this->first], array_keys($this->calendar_mappings($meeting['meetingid'])));
        $this->assert_core_events_absent([$secondevent]);
    }

    /** Повтор сверки сохраняет точное время последней реальной записи календаря. */
    public function test_projection_reconciliation_skips_unchanged_native_events(): void {
        global $DB;

        $meeting = $this->confirm_calendar_meeting();
        $mappings = $this->calendar_mappings($meeting['meetingid']);
        $eventids = array_map('intval', array_column($mappings, 'eventid'));
        $sentinel = self::START - 3 * DAYSECS;
        $DB->set_field_select('event', 'timemodified', $sentinel, 'id = :first OR id = :second', [
            'first' => $eventids[0], 'second' => $eventids[1],
        ]);
        $this->reconcile_calendar($meeting['meetingid']);
        self::assertEquals($mappings, $this->calendar_mappings($meeting['meetingid']));
        $records = $DB->get_records_list('event', 'id', $eventids);
        self::assertSame([$sentinel, $sentinel], array_map('intval', array_column($records, 'timemodified')));
    }

    /** Неканоническое тело скрывается до исправления того же события средствами Calendar API. */
    public function test_changed_core_description_is_hidden_until_repaired(): void {
        $meeting = $this->confirm_calendar_meeting();
        $mappings = $this->calendar_mappings($meeting['meetingid']);
        $eventid = (int) $mappings[$this->first]->eventid;
        $event = calendar_event::load($eventid);
        $description = $this->calendar_details($this->first, $eventid)['description'];
        self::assertTrue($event->update((object) ['description' => '<p>Unverified lesson text</p>'], false));

        self::assertSame([], $this->visible_calendar_ids($this->first));
        $this->assert_calendar_details_denied($this->first, $eventid);
        $this->reconcile_calendar($meeting['meetingid']);
        self::assertEquals($mappings, $this->calendar_mappings($meeting['meetingid']));
        self::assertSame($description, $this->calendar_details($this->first, $eventid)['description']);
    }

    /** Перенос отзывает старое событие, запрос отмены сохраняет новое до последнего согласия. */
    public function test_reschedule_then_final_cancellation_removes_each_projection(): void {
        $meeting = $this->confirm_calendar_meeting();
        $original = array_column($this->calendar_mappings($meeting['meetingid']), 'eventid');
        $newstart = self::START + DAYSECS;
        $rescheduled = $this->apply_calendar_command($this->first, 'reschedule', $meeting + [
            'interval' => $this->local_interval($newstart),
        ]);
        self::assertSame([], $this->calendar_mappings($meeting['meetingid']));
        $this->assert_core_events_absent($original);

        $meeting['proposalid'] = (int) $rescheduled['proposalid'];
        $this->apply_calendar_command($this->second, 'accept_time', $meeting);
        $new = $this->calendar_mappings($meeting['meetingid']);
        self::assertCount(2, $new);
        foreach ($new as $mapping) {
            self::assertSame($meeting['proposalid'], (int) $mapping->proposalid);
            self::assertSame($newstart, (int) calendar_event::load((int) $mapping->eventid)->timestart);
        }
        $requested = $this->apply_calendar_command($this->first, 'request_cancellation', $meeting);
        self::assertEquals($new, $this->calendar_mappings($meeting['meetingid']));
        $cancellation = $meeting + ['cancelid' => (int) $requested['cancelid']];
        $this->apply_calendar_command($this->second, 'accept_cancellation', $cancellation);
        self::assertSame([], $this->calendar_mappings($meeting['meetingid']));
        $this->assert_core_events_absent(array_column($new, 'eventid'));
    }

    /** После начала восстанавливается только прежняя подтверждённая проекция с сохранившейся связью. */
    public function test_history_repairs_missing_core_row_without_backfilling_unmapped_users(): void {
        global $DB;

        $meeting = $this->confirm_calendar_meeting();
        $mappings = $this->calendar_mappings($meeting['meetingid']);
        $firstevent = (int) $mappings[$this->first]->eventid;
        $secondevent = (int) $mappings[$this->second]->eventid;
        $this->calendarclock->set_to(self::START);
        self::assertSame([$firstevent], $this->visible_calendar_ids($this->first));
        calendar_event::load($firstevent)->delete(false);
        calendar_event::load($secondevent)->delete(false);
        $DB->delete_records('smoothlingua_meetcal', ['id' => $mappings[$this->second]->id]);

        $this->reconcile_calendar($meeting['meetingid'], 'deadline');
        $repaired = $this->calendar_mappings($meeting['meetingid']);
        self::assertSame([$this->first], array_keys($repaired));
        $repairedevent = (int) $repaired[$this->first]->eventid;
        self::assertNotSame($firstevent, $repairedevent);
        self::assertSame([$repairedevent], $this->visible_calendar_ids($this->first));
        self::assertSame([], $this->visible_calendar_ids($this->second));
        $this->setAdminUser();
        formatactions::cm($this->courseid)->delete($this->cmid);
        self::assertSame([], $this->calendar_mappings($meeting['meetingid']));
        $this->assert_core_events_absent([$repairedevent]);
    }

    /** Сверка и удаление сохраняют чужие Core-строки даже при ошибочной календарной связи. */
    #[TestWith(['', true])]
    #[TestWith(['mod_smoothlingua', false])]
    public function test_corrupt_mapping_never_mutates_foreign_event(string $component, bool $sameowner): void {
        global $DB;

        $meeting = $this->confirm_calendar_meeting();
        $mapping = $this->calendar_mappings($meeting['meetingid'])[$this->first];
        $owned = calendar_event::load((int) $mapping->eventid);
        $foreign = $this->copy_calendar_event($owned, $component, $sameowner ? $this->first : $this->outsider);
        $foreignid = (int) $foreign->id;
        $snapshot = $DB->get_record('event', ['id' => $foreignid], '*', MUST_EXIST);
        $owned->delete(false);
        $DB->set_field('smoothlingua_meetcal', 'eventid', $foreignid, ['id' => $mapping->id]);

        $this->reconcile_calendar($meeting['meetingid']);
        $this->assert_safe_calendar_diagnostic();
        self::assertEquals($snapshot, $DB->get_record('event', ['id' => $foreignid], '*', MUST_EXIST));
        $repaired = (int) $this->calendar_mappings($meeting['meetingid'])[$this->first]->eventid;
        self::assertNotSame($foreignid, $repaired);

        $repairedmapping = $this->calendar_mappings($meeting['meetingid'])[$this->first];
        calendar_event::load($repaired)->delete(false);
        $DB->set_field('smoothlingua_meetcal', 'eventid', $foreignid, ['id' => $repairedmapping->id]);
        formatactions::cm($this->courseid)->delete($this->cmid);
        $this->assert_safe_calendar_diagnostic();
        self::assertSame([], $this->calendar_mappings($meeting['meetingid']));
        self::assertEquals($snapshot, $DB->get_record('event', ['id' => $foreignid], '*', MUST_EXIST));
    }

    /** Откат после последнего согласия удаляет Core-записи вместе с квитанцией и голосом. */
    public function test_confirmation_rolls_back_with_calendar_and_can_be_retried(): void {
        global $DB;

        [$goal] = $this->publish_calendar_goals('first');
        $meeting = $this->propose_calendar_meeting($goal);
        $operationkey = bin2hex(random_bytes(16));
        $transaction = $DB->start_delegated_transaction();
        $failure = new RuntimeException('Отмена внешней операции после записи календаря.');
        $eventids = [];
        try {
            try {
                $this->apply_calendar_command($this->second, 'accept_time', $meeting, $operationkey);
                $eventids = array_column($this->calendar_mappings($meeting['meetingid']), 'eventid');
                self::assertCount(2, $eventids);
                self::assertCount(2, $DB->get_records_list('event', 'id', $eventids));
                throw $failure;
            } catch (Throwable $exception) {
                $transaction->rollback($exception);
            }
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }
        self::assertSame([], $this->calendar_mappings($meeting['meetingid']));
        $this->assert_core_events_absent($eventids);
        self::assertNull($DB->get_field('smoothlingua_meetaccept', 'timeaccepted', [
            'proposalid' => $meeting['proposalid'], 'userid' => $this->second,
        ], MUST_EXIST));
        self::assertFalse($DB->record_exists('smoothlingua_meetop', ['userid' => $this->second, 'operationkey' => $operationkey]));
        $this->apply_calendar_command($this->second, 'accept_time', $meeting, $operationkey);
        self::assertCount(2, $this->calendar_mappings($meeting['meetingid']));
    }

    /** Проверяет срок, область и внутренний тип нативной записи по полям Moodle. */
    private function assert_native_personal_event(calendar_event $event, int $userid): void {
        self::assertSame('mod_smoothlingua', $event->component);
        self::assertSame('user', $event->eventtype);
        self::assertSame($userid, (int) $event->userid);
        self::assertSame(CALENDAR_EVENT_TYPE_ACTION, (int) $event->type);
        self::assertSame(self::START, (int) $event->timestart);
        self::assertSame(self::DURATION * MINSECS, (int) $event->timeduration);
        self::assertSame((int) FORMAT_HTML, (int) $event->format);
        self::assertSame(1, (int) $event->visible);
        self::assertSame('', (string) $event->uuid);
        self::assertNull($event->priority);
        self::assertNull($event->timesort);
        foreach (['courseid', 'groupid', 'categoryid', 'instance', 'repeatid'] as $field) {
            self::assertSame(0, (int) $event->{$field}, $field);
        }
        self::assertSame('', (string) $event->modulename);
        self::assertNull($event->subscriptionid);
    }

    /** Проверяет ссылку и возможности, которые Moodle передаёт штатному диалогу события. */
    private function assert_stock_details(array $details, int $eventid, int $cmid, int $meetingid): void {
        self::assertSame($eventid, $details['id']);
        self::assertSame('user', $details['eventtype']);
        self::assertSame(self::START, $details['timestart']);
        self::assertSame(self::DURATION * MINSECS, $details['timeduration']);
        self::assertFalse($details['canedit']);
        self::assertFalse($details['candelete']);
        self::assertFalse($details['isactionevent']);
        $this->assert_calendar_hrefs($this->calendar_anchors($details['description']), $meetingid, [$cmid]);
    }

    /**
     * Проверяет полные локальные адреса и ровно по одной ссылке на каждый разрешённый урок.
     *
     * @param list<array{href:string,label:string}> $anchors Ссылки фактического диалога.
     * @param int $meetingid ID встречи для ссылки на детали.
     * @param list<int> $cmids Разрешённые уроки.
     */
    private function assert_calendar_hrefs(array $anchors, int $meetingid, array $cmids): void {
        $expected = array_map($this->lesson_url(...), $cmids);
        $expected[] = (new url('/mod/smoothlingua/meeting.php', ['meetingid' => $meetingid]))->out(false);
        self::assertEqualsCanonicalizing($expected, array_column($anchors, 'href'));
    }

    /** Строит адрес открытия урока в заданном Moodle. */
    private function lesson_url(int $cmid): string {
        return (new url('/mod/smoothlingua/view.php', ['id' => $cmid]))->out(false);
    }

    /**
     * Проверяет исчезновение конкретных нативных событий независимо от записей связей.
     *
     * @param list<int|string> $eventids ID ранее сохранённых событий.
     */
    private function assert_core_events_absent(array $eventids): void {
        global $DB;

        self::assertNotEmpty($eventids);
        self::assertSame([], $DB->get_records_list('event', 'id', $eventids));
    }

    /** Создаёт несвязанное событие с тем же телом через настоящий Calendar API. */
    private function copy_calendar_event(calendar_event $event, string $component, int $userid): calendar_event {
        $copy = $event->properties(false);
        unset($copy->id);
        $copy->component = $component;
        $copy->userid = $userid;
        $created = calendar_event::create($copy, false);
        self::assertInstanceOf(calendar_event::class, $created);
        return $created;
    }

    /** Проверяет безопасное содержание диагностики, если она передана через debugging(). */
    private function assert_safe_calendar_diagnostic(): void {
        $diagnostics = $this->getDebuggingMessages();
        self::assertLessThanOrEqual(1, count($diagnostics));
        foreach ($diagnostics as $diagnostic) {
            self::assertStringNotContainsString('<a', $diagnostic->message);
            self::assertStringNotContainsString('/mod/smoothlingua/view.php', $diagnostic->message);
        }
        $this->resetDebugging();
    }
}
