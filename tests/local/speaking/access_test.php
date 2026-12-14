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

namespace mod_smoothlingua\local\speaking;

use core\exception\moodle_exception;
use core_courseformat\formatactions;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\output\speaking_index;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

require_once(__DIR__ . '/speaking_fixture.php');

/**
 * Проверяет адресацию и актуальность учебного допуска для текстовых чатов.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(access::class)]
final class access_test extends \advanced_testcase {
    use speaking_fixture;

    /** Устойчивый адрес сверяет автора, ноду и модуль, а staff не получает чужую историю. */
    public function test_stable_individual_chat_rejects_substituted_keys_and_staff(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity(NOGROUPS);
        [$author, $peer] = $this->assignment_users(2);
        $nodes = $this->publish_assignment_revision([['first', 'task', null, true], ['second', 'task', null, true]]);
        $empty = $this->scope($author, $nodes['first']);
        self::assertSame(['nodeid' => $nodes['first'], 'ownertype' => 'individual', 'ownerid' => $author], $empty['identity']);
        self::assertNull($empty['chat']);
        self::assertTrue($empty['canwrite']);
        self::assertTrue($empty['cansubmit']);

        $sent = $this->send($author, $nodes['first'], 'A private rehearsal.');
        $chatid = (int) $sent['scope']['chat']->id;
        $this->assert_rejected(fn(): array => $this->scope($peer, $nodes['first'], chatid: $chatid));
        $this->assert_rejected(fn(): array => $this->scope($this->teacherid, $nodes['first'], chatid: $chatid));
        $this->assert_rejected(fn(): array => $this->scope($author, $nodes['second'], chatid: $chatid));
        $this->assert_rejected(fn(): array => $this->scope($author, $nodes['first'], chatid: $chatid + 100));

        $this->setAdminUser();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->courseid]);
        $this->setUser($author);
        $wrongcm = get_fast_modinfo($this->courseid, $author)->get_cm($page->cmid);
        $this->assert_rejected(fn(): array => access::resolve($wrongcm, $nodes['first'], $author, null, $chatid));
    }

    /** Выключение видимости или приостановка зачисления немедленно закрывает свой стабильный адрес. */
    #[TestWith(['hidden activity'])]
    #[TestWith(['suspended enrolment'])]
    public function test_existing_chat_requires_fresh_moodle_access(string $condition): void {
        $this->resetAfterTest();
        $this->create_assignment_activity(NOGROUPS);
        [$author] = $this->assignment_users(1);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $sent = $this->send($author, $nodeid, 'Before the change.');
        $chatid = (int) $sent['scope']['chat']->id;

        $this->setAdminUser();
        if ($condition === 'hidden activity') {
            set_coursemodule_visible($this->cmid, 0);
        } else {
            $instances = enrol_get_instances($this->courseid, true);
            $manual = array_column($instances, null, 'enrol')['manual'];
            enrol_get_plugin('manual')->update_user_enrol($manual, $author, ENROL_USER_SUSPENDED);
        }
        $this->assert_rejected(fn(): array => $this->scope($author, $nodeid, chatid: $chatid));
    }

    /** Закрытая пара сохраняет прежнюю историю, замена получает отдельную идентичность и действия. */
    public function test_replaced_membership_keeps_old_history_and_separate_new_chat(): void {
        $this->resetAfterTest();
        $this->create_assignment_activity();
        [$author, $oldpeer, $newpeer] = $this->assignment_users(3);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $old = $this->make_assignment($nodeid, [$author, $oldpeer]);
        $message = $this->send($author, $nodeid, 'A saved line for the original pair.', $old, 1);
        $oldchat = (int) $message['scope']['chat']->id;
        $new = $this->make_assignment($nodeid, [$author, $newpeer]);
        self::assertNotSame($old, $new);

        $historical = $this->scope($oldpeer, $nodeid, $old, $oldchat);
        self::assertSame('assignment', $historical['readtier']);
        self::assertFalse($historical['canwrite']);
        self::assertFalse($historical['cansubmit']);
        self::assertNull($historical['role']);
        self::assertContains($message['recordid'], $this->message_ids(conversation::history($historical)));
        $this->assert_rejected(fn(): array => $this->scope($newpeer, $nodeid, $old, $oldchat));
        $this->assert_rejected(fn(): array => $this->scope($author, $nodeid, $new, $oldchat));

        $stale = $this->act($author, $nodeid, $this->send_command('From an old tab.', 1), $old, $oldchat);
        self::assertSame(['stale', 'context', null], [$stale['status'], $stale['reason'], $stale['recordid']]);
        self::assertSame((string) $oldchat, (string) $stale['chaturl']->get_param('chatid'));
        $replacement = $this->send($newpeer, $nodeid, 'A line for the new pair.', $new, 1);
        self::assertNotSame($oldchat, (int) $replacement['scope']['chat']->id);
        self::assertSame(2, count(conversation::history($this->scope($author, $nodeid, $old, $oldchat))['messages']));
    }

    /** Ограничение видимости Moodle закрывает общий срез, сохраняя исходный доступ участников. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_common_results_respect_group_visibility(bool $hidden): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity();
        [$author, $peer, $outsider] = $this->assignment_users(3);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $assignment = $this->make_assignment($nodeid, [$author, $peer]);
        $this->submit_joint($author, $nodeid, $assignment, 1);
        $done = $this->submit_joint($peer, $nodeid, $assignment, 1);
        $chatid = (int) $done['scope']['chat']->id;
        $groupid = $done['scope']['assignment']['groupid'];
        $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $this->courseid, 'commonresultsenabled' => 1]);
        self::assertSame('common', $this->scope($outsider, $nodeid, $assignment, $chatid)['readtier']);
        self::assertCount(1, speaking_index::page($this->courseid, $outsider, 'common', null)['rows']);

        $this->setAdminUser();
        if ($hidden) {
            $group = groups_get_group($groupid, '*', MUST_EXIST);
            $group->visibility = GROUPS_VISIBILITY_MEMBERS;
            groups_update_group($group);
        } else {
            self::assertTrue(formatactions::cm($this->courseid)->set_groupmode($this->cmid, SEPARATEGROUPS));
        }
        $member = $this->scope($author, $nodeid, $assignment, $chatid);
        self::assertSame('assignment', $member['readtier']);
        self::assertNull($member['through']);
        self::assertCount(3, conversation::history($member)['messages']);

        $this->setUser($outsider);
        self::assertSame([], speaking_index::page($this->courseid, $outsider, 'common', null)['rows']);
        try {
            $this->scope($outsider, $nodeid, $assignment, $chatid);
            self::fail('Moodle открыл историю группы постороннему ученику.');
        } catch (moodle_exception $exception) {
            self::assertSame('mod_smoothlingua', $exception->module);
            self::assertSame('assignmentaccessdenied', $exception->errorcode);
        }
    }

    /** Нет групп на модуле или принудительно на курсе даёт личную работу и сохраняет прежний чат только для чтения. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_effective_nogroups_keeps_old_joint_chat_only_as_history(bool $forced): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity();
        [$author, $peer] = $this->assignment_users(2);
        $nodeid = $this->publish_assignment_revision([['speech', 'task', null, true]])['speech'];
        $assignmentid = $this->make_assignment($nodeid, [$author, $peer]);
        $old = $this->send($author, $nodeid, 'Before Moodle changed the group mode.', $assignmentid, 1);
        $chatid = (int) $old['scope']['chat']->id;

        $this->setAdminUser();
        if ($forced) {
            $DB->update_record('course', ['id' => $this->courseid, 'groupmode' => NOGROUPS, 'groupmodeforce' => 1]);
            rebuild_course_cache($this->courseid, true);
        } else {
            self::assertTrue(formatactions::cm($this->courseid)->set_groupmode($this->cmid, NOGROUPS));
        }
        $this->assert_individual_after_moodle_change($author, $nodeid, $assignmentid, $chatid);
    }

    /** Принудительный режим курса также отключает совместную работу вложенной речевой ноды. */
    public function test_forced_nogroups_makes_configured_variant_speaking_individual(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity();
        [$author, $peer] = $this->assignment_users(2);
        $nodes = $this->publish_assignment_revision([
            ['variants', 'variants', null],
            ['left', 'variant', 'variants'],
            ['left-speech', 'task', 'left', true],
            ['right', 'variant', 'variants'],
            ['right-speech', 'task', 'right', true],
        ]);
        $assignment = $this->make_assignment($nodes['variants'], [$author, $peer]);
        $old = $this->send($author, $nodes['left-speech'], 'Joint work before the change.', $assignment, 1);
        $chatid = (int) $old['scope']['chat']->id;

        $this->setAdminUser();
        $DB->update_record('course', ['id' => $this->courseid, 'groupmode' => NOGROUPS, 'groupmodeforce' => 1]);
        rebuild_course_cache($this->courseid, true);
        $history = $this->scope($author, $nodes['left-speech'], $assignment, $chatid);
        self::assertFalse($history['canwrite']);
        $personal = $this->scope($author, $nodes['left-speech']);
        self::assertSame('individual', $personal['readtier']);
        self::assertTrue($personal['cansubmit']);
        self::assertNull($personal['chat']);
    }

    /** Проверяет выбор плеера и оба адреса после перехода в режим без групп. */
    private function assert_individual_after_moodle_change(int $author, int $nodeid, int $assignmentid, int $chatid): void {
        $old = $this->scope($author, $nodeid, $assignmentid, $chatid);
        self::assertFalse($old['canwrite']);
        self::assertFalse($old['cansubmit']);
        self::assertNull($old['role']);

        $personal = $this->scope($author, $nodeid);
        self::assertSame('individual', $personal['readtier']);
        self::assertNull($personal['chat']);
        self::assertTrue($personal['cansubmit']);
        $snapshot = snapshot::read($personal['cm'], $personal['cm']->context, $author);
        $node = array_column($snapshot->page('Page')['nodes'], null, 'nodeid')[$nodeid];
        self::assertCount(1, $node['speakingrows']);
        self::assertNull($node['speakingrows'][0]['role']);
        $link = $node['speakingrows'][0]['links'][0]['url'];
        self::assertArrayNotHasKey('assignmentid', $link->params());
        $sent = $this->send($author, $nodeid, 'Individual rehearsal.');
        self::assertNotSame($chatid, (int) $sent['scope']['chat']->id);
    }
}
