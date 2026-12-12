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

namespace mod_smoothlingua\local\assignment;

use advanced_testcase;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/assignment_fixture.php');

/**
 * Проверяет чтение кандидатов по контексту принятой работы.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(peer_resolver::class)]
final class peer_resolver_test extends advanced_testcase {
    use assignment_fixture;

    /** Работа блока и отдельная сдача используют разные конечные области. */
    public function test_complete_variants_work_and_individual_attempt_resolve_different_paths(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity(VISIBLEGROUPS);
        $nodes = $this->publish_variant_work();
        [$alice, $bob, $third, $fourth, $fifth, $sixth] = $this->assignment_users(6);
        $alpha = $this->assignment_group([$alice, $third]);
        $beta = $this->assignment_group([$alice, $fourth]);
        $gamma = $this->assignment_group([$alice, $fifth]);
        $delta = $this->assignment_group([$alice, $sixth]);
        $private = $this->assignment_group([$bob, $third], ['visibility' => GROUPS_VISIBILITY_MEMBERS]);
        $this->seed_rule('course', $this->courseid, $alpha);
        $this->seed_rule('course', $this->courseid, $beta);
        $this->seed_rule('course', $this->courseid, $private);
        $this->seed_rule('node', $nodes['alternatives'], $beta, false);
        $this->seed_rule('node', $nodes['alternatives'], $gamma);
        $this->seed_rule('node', $nodes['first-task'], $alpha, false);
        $this->seed_rule('node', $nodes['first-task'], $delta);
        $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $this->courseid, 'peerreviewenabled' => 1]);
        $joint = $this->accepted_variants_work($nodes, [$alice, $bob]);
        $personal = $this->personal_work($nodes['first-task'], $alice, 2);

        // Задача владельца имеет полную видимость. Допуск проверяется от лица каждого автора.
        $this->setAdminUser();
        $tables = ['smoothlingua_attempt', 'smoothlingua_grpwork', 'smoothlingua_peerrule', 'task_adhoc'];
        $before = array_map(static fn(string $table): array => $DB->get_records($table, [], 'id'), $tables);
        $sink = $this->redirectEvents();
        $cm = $this->assignment_cm();
        $full = peer_resolver::for_work($cm, $joint);
        $repeat = peer_resolver::for_work($cm, $joint);
        $individual = peer_resolver::for_work($cm, $personal);
        $wrongscope = peer_resolver::for_work($cm, ['nodeid' => $nodes['first-task']] + $joint);
        $otherauthors = peer_resolver::for_work($cm, ['authorids' => [$alice, $third]] + $joint);
        $events = $sink->get_events();
        $sink->close();

        self::assertSame('resolved', $full['status']);
        self::assertSame($full, $repeat);
        $this->assert_pairs($full, $alice, [$alpha, $gamma]);
        $this->assert_pairs($full, $bob, [$private]);
        self::assertSame([$bob, $third], $full['byauthor'][$bob][0]['memberids']);
        $alicepairs = array_column($full['byauthor'][$alice], null, 'groupid');
        self::assertEquals(
            ['scopekind' => 'node', 'scopeid' => $nodes['alternatives'], 'level' => 'variants'],
            $alicepairs[$gamma]['source'],
        );
        self::assertSame('resolved', $individual['status']);
        self::assertSame([$alice], array_keys($individual['byauthor']));
        $this->assert_pairs($individual, $alice, [$gamma, $delta]);
        self::assertEmpty($wrongscope['byauthor']);
        self::assertEmpty($otherauthors['byauthor']);
        self::assertEmpty($events);
        self::assertEquals($before, array_map(static fn(string $table): array => $DB->get_records($table, [], 'id'), $tables));
    }

    /** Флаг взаимопроверки независим, а пригодность пары проверяется при каждом чтении. */
    public function test_peer_flag_and_current_membership_control_new_candidates(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity(NOGROUPS);
        $node = $this->publish_assignment_revision([['exercise', 'task', null]])['exercise'];
        [$author, $partner, $third] = $this->assignment_users(3);
        $first = $this->assignment_group([$author, $partner]);
        $second = $this->assignment_group([$author, $partner]);
        $this->seed_rule('course', $this->courseid, $first);
        $this->seed_rule('course', $this->courseid, $second);
        $work = $this->personal_work($node, $author);
        $this->setAdminUser();
        $cm = $this->assignment_cm();

        self::assertSame('disabled', peer_resolver::for_work($cm, $work)['status']);
        $cfgid = $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $this->courseid, 'teacherreviewenabled' => 1]);
        self::assertSame('disabled', peer_resolver::for_work($cm, $work)['status']);
        $DB->set_field('smoothlingua_coursecfg', 'peerreviewenabled', 1, ['id' => $cfgid]);
        $resolved = peer_resolver::for_work($cm, $work);
        self::assertSame('resolved', $resolved['status']);
        $this->assert_pairs($resolved, $author, [$first, $second]);

        self::assertTrue(groups_add_member($first, $third));
        $this->assert_pairs(peer_resolver::for_work($cm, $work), $author, [$second]);
        self::assertTrue(groups_delete_group($second));
        self::assertSame('no_pairs', peer_resolver::for_work($cm, $work)['status']);
        self::assertTrue($DB->record_exists('smoothlingua_peerrule', ['groupid' => $first]));
        self::assertTrue($DB->record_exists('smoothlingua_attempt', ['id' => $work['workid']]));
    }

    /** Переиздание с новым ID отключает выдачу для исчезнувшей цели. */
    public function test_removed_work_target_is_stale_under_new_publication(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity();
        $node = $this->publish_assignment_revision([['old', 'task', null]])['old'];
        [$author, $reviewer] = $this->assignment_users(2);
        $group = $this->assignment_group([$author, $reviewer]);
        $this->seed_rule('node', $node, $group);
        $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $this->courseid, 'peerreviewenabled' => 1]);
        $work = $this->personal_work($node, $author);
        $this->publish_assignment_revision([['new', 'task', null]], 2);

        $this->setAdminUser();
        $result = peer_resolver::for_work($this->assignment_cm(), $work);
        self::assertSame('stale_target', $result['status']);
        self::assertEmpty($result['byauthor']);
        self::assertTrue($DB->record_exists('smoothlingua_peerrule', ['groupid' => $group]));
    }

    /** Повторная настройка постоянной ноды не меняет тип уже принятой совместной работы. */
    public function test_variants_proof_is_not_reinterpreted_as_speaking_after_reconfiguration(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity();
        $nodes = $this->publish_variant_work();
        $authors = $this->assignment_users(2);
        $peer = $this->assignment_group($authors);
        $this->seed_rule('course', $this->courseid, $peer);
        $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $this->courseid, 'peerreviewenabled' => 1]);
        $work = $this->accepted_variants_work($nodes, $authors);
        $this->setAdminUser();
        self::assertSame('resolved', peer_resolver::for_work($this->assignment_cm(), $work)['status']);

        $revised = $this->publish_assignment_revision([['alternatives', 'task', null, true]], 2);
        self::assertSame($nodes['alternatives'], $revised['alternatives']);
        $this->replace_variants_configuration($work);

        $result = peer_resolver::for_work($this->assignment_cm(), $work);
        self::assertSame('stale_target', $result['status']);
        self::assertEmpty($result['byauthor']);
    }

    /** Закрытый для учащихся элемент прекращает новую выдачу. */
    public function test_hidden_activity_rejects_new_candidates_for_accepted_work(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity();
        $node = $this->publish_assignment_revision([['exercise', 'task', null]])['exercise'];
        [$author, $reviewer] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$author, $reviewer]);
        $this->seed_rule('course', $this->courseid, $groupid);
        $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $this->courseid, 'peerreviewenabled' => 1]);
        $work = $this->personal_work($node, $author);
        $this->setAdminUser();
        set_coursemodule_visible($this->cmid, 0);
        self::assertFalse($this->assignment_cm($author)->uservisible);

        $result = peer_resolver::for_work($this->assignment_cm(), $work);
        self::assertSame('inaccessible', $result['status']);
        self::assertEmpty($result['byauthor']);
    }

    /** Записывает отдельное правило для проверки читающего API. */
    private function seed_rule(string $kind, int $scopeid, int $groupid, bool $enabled = true): void {
        global $DB;
        $DB->insert_record('smoothlingua_peerrule', [
            'courseid' => $this->courseid, 'scopekind' => $kind, 'scopeid' => $scopeid,
            'groupid' => $groupid, 'enabled' => (int) $enabled, 'usermodified' => $this->teacherid, 'timemodified' => 1,
        ]);
    }

    /** @return array<string,int> Постоянные ID блока, ветвей и двух работ. */
    private function publish_variant_work(): array {
        return $this->publish_assignment_revision([
            ['alternatives', 'variants', null, null, 'Alternatives'],
            ['first', 'variant', 'alternatives', null, 'First'],
            ['first-task', 'task', 'first'],
            ['second', 'variant', 'alternatives', null, 'Second'],
            ['second-task', 'task', 'second'],
        ]);
    }

    /**
     * Фиксирует полную работу пары с двумя завершёнными проходами.
     *
     * @param array<string,int> $nodes Постоянные ID целей.
     * @param list<int> $authorids Исходный состав пары.
     * @return array Ссылка, которую передаёт владелец сохранённой полной работы.
     */
    private function accepted_variants_work(array $nodes, array $authorids): array {
        global $DB;
        $groupid = $this->assignment_group($authorids);
        $cfgid = (int) $DB->insert_record('smoothlingua_groupcfg', [
            'nodeid' => $nodes['alternatives'], 'targetkind' => 'variants', 'variantmode' => 'pair',
            'swaproles' => 1, 'usermodified' => $this->teacherid, 'timemodified' => 1,
        ]);
        $assignmentid = (int) $DB->insert_record('smoothlingua_grpassign', [
            'cfgid' => $cfgid, 'groupid' => $groupid, 'groupname' => groups_get_group_name($groupid),
            'mode' => 'pair', 'swaproles' => 1, 'passcount' => 2, 'currentpass' => 2, 'confirmversion' => 2, 'timecreated' => 1,
        ]);
        $DB->insert_record('smoothlingua_groupbind', ['cfgid' => $cfgid, 'groupid' => $groupid, 'assignmentid' => $assignmentid]);
        $this->save_variant_passes($assignmentid, $nodes, $authorids);
        return [
            'lessonid' => $this->lessonid, 'nodeid' => $nodes['alternatives'], 'workid' => 'accepted-joint-work',
            'assignmentid' => $assignmentid, 'authorids' => $authorids,
        ];
    }

    /** Закрывает прежний цикл и меняет настройку для нового типа цели. */
    private function replace_variants_configuration(array $work): void {
        global $DB;

        $assignment = $DB->get_record('smoothlingua_grpassign', ['id' => $work['assignmentid']], '*', MUST_EXIST);
        $DB->set_field('smoothlingua_grpassign', 'timeclosed', 5, ['id' => $assignment->id]);
        $bindingid = $DB->get_field('smoothlingua_groupbind', 'id', ['assignmentid' => $assignment->id], MUST_EXIST);
        $DB->update_record('smoothlingua_groupbind', [
            'id' => $bindingid, 'assignmentid' => null, 'reason' => 'target_kind_changed',
        ]);
        $DB->update_record('smoothlingua_groupcfg', [
            'id' => $assignment->cfgid, 'targetkind' => 'speaking', 'variantmode' => null, 'swaproles' => 0,
        ]);
    }

    /**
     * Записывает роли и принятые попытки точного состава, ноды и прохода.
     *
     * @param int $assignmentid ID состава.
     * @param array<string,int> $nodes Постоянные ID ветвей и работ.
     * @param list<int> $authors Исходный состав пары.
     */
    private function save_variant_passes(int $assignmentid, array $nodes, array $authors): void {
        global $DB;
        $branches = ['first', 'second'];
        foreach ($authors as $position => $userid) {
            $branch = $branches[$position];
            $DB->insert_record('smoothlingua_grprole', [
                'assignmentid' => $assignmentid, 'roleindex' => $position + 1, 'userid' => $userid,
                'branchnodeid' => $nodes[$branch], 'branchname' => ucfirst($branch),
            ]);
            for ($passno = 1; $passno <= 2; $passno++) {
                $activetask = $branches[($position + $passno - 1) % 2] . '-task';
                $attemptid = $this->save_attempt($nodes[$activetask], $userid, 1);
                $DB->insert_record('smoothlingua_grpwork', compact('attemptid', 'assignmentid', 'passno'));
                $DB->insert_record('smoothlingua_grppass', compact('assignmentid', 'passno', 'userid') + [
                    'timecomplete' => $passno + 1, 'timeswap' => $passno === 1 ? 3 : null,
                ]);
            }
        }
    }

    /** Возвращает привязку к точной принятой личной попытке. */
    private function personal_work(int $nodeid, int $userid, int $attemptno = 1): array {
        return [
            'lessonid' => $this->lessonid, 'nodeid' => $nodeid, 'workid' => $this->save_attempt($nodeid, $userid, $attemptno),
            'authorids' => [$userid], 'assignmentid' => null,
        ];
    }

    /** Сохраняет принятую попытку без запуска владельца ручной проверки. */
    private function save_attempt(int $nodeid, int $userid, int $attemptno): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_attempt', compact('nodeid', 'userid', 'attemptno') + [
            'iscomplete' => 1, 'timecreated' => 1, 'timemodified' => 2, 'timesubmitted' => 2, 'contentversion' => 1,
        ]);
    }

    /**
     * Проверяет точные ID пар без привязки теста к порядку их отображения.
     *
     * @param array $result Результат разрешения для принятой работы.
     * @param int $author Проверяемый участник работы.
     * @param list<int> $expected Ожидаемые группы без повторов.
     */
    private function assert_pairs(array $result, int $author, array $expected): void {
        self::assertArrayHasKey($author, $result['byauthor']);
        $pairs = $result['byauthor'][$author];
        self::assertEqualsCanonicalizing($expected, array_column($pairs, 'groupid'));
        foreach ($pairs as $pair) {
            self::assertCount(2, $pair['memberids']);
            self::assertContains($author, $pair['memberids']);
        }
    }
}
