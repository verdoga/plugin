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

use core\lock\lock_config;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\assignment\reconcile;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\local\player\submission as player_submission;
use PHPUnit\Framework\Attributes\CoversClass;

require_once(__DIR__ . '/speaking_fixture.php');

/**
 * Проверяет общий выпуск историй после доказанной готовности полного назначения.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(publication::class)]
final class publication_test extends \advanced_testcase {
    use speaking_fixture;

    /** Включение флага, простая реплика и прежние доказательства не расширяют видимую историю. */
    public function test_public_history_preserves_boundary_until_new_done_then_obeys_course_flag(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        [$a, $b, $outsider] = $this->assignment_users(3);
        $tree = $this->tree();
        $nodes = $this->publish_assignment_revision($tree);
        $assignment = $this->make_assignment($nodes['choices'], [$a, $b]);
        [$left, $right] = $this->left_and_right($a, $b, $nodes, $assignment);
        $leftdone = $this->submit_joint($left, $nodes['left-a'], $assignment, 1);
        $chatid = (int) $leftdone['scope']['chat']->id;
        self::assertNull($this->published_through($chatid));
        $this->assert_rejected(fn(): array => $this->scope($outsider, $nodes['left-a'], $assignment, $chatid));
        $this->submit_joint($right, $nodes['right-a'], $assignment, 1);

        $frozen = $this->published_through($chatid);
        self::assertNotNull($frozen);
        $this->assert_rejected(fn(): array => $this->scope($outsider, $nodes['left-a'], $assignment, $chatid));
        $setting = $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $this->courseid, 'commonresultsenabled' => 1]);
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['userid' => $outsider]));
        $capped = $this->scope($outsider, $nodes['left-a'], $assignment, $chatid);
        $this->assert_common_through($capped, $frozen);

        $context = compact('left', 'right', 'outsider', 'assignment', 'chatid', 'frozen') + ['node' => $nodes['left-a']];
        $this->assert_frozen_during_repeat($context, $tree, $leftdone['recordid']);
        $DB->set_field('smoothlingua_coursecfg', 'commonresultsenabled', 0, ['id' => $setting]);
        $this->assert_rejected(fn(): array => $this->scope($outsider, $nodes['left-a'], $assignment, $chatid));
        self::assertGreaterThan($frozen, $this->published_through($chatid));
    }

    /** При открытом повторе старый публичный срез держится до следующей принятой работы. */
    private function assert_frozen_during_repeat(array $context, array $tree, int $acceptedid): void {
        ['left' => $left, 'right' => $right, 'outsider' => $outsider, 'node' => $node,
            'assignment' => $assignment, 'chatid' => $chatid, 'frozen' => $frozen] = $context;
        $conversation = $this->send($right, $node, 'Conversation after both works were complete.', $assignment, 1);
        self::assertGreaterThan($frozen, $conversation['recordid']);
        $this->republish($tree, $assignment, 2);
        $this->assert_common_through($this->scope($outsider, $node, $assignment, $chatid), $frozen);

        $redo = $this->act($left, $node, $this->redo_command($acceptedid, 1), $assignment, $chatid);
        self::assertSame('applied', $redo['status']);
        $sent = $this->send($left, $node, 'A new personal proof for publication.', $assignment, 1);
        $this->assert_common_through($this->scope($outsider, $node, $assignment, $chatid), $frozen);
        $this->assert_rejected(fn(): array => $this->act($outsider, $node, $this->send_command('Outside the pair.', 1), $assignment, $chatid));
        $form = $this->done_command(1, $redo['recordid']);
        $done = $this->act($left, $node, $form, $assignment, $chatid);
        self::assertSame('applied', $done['status']);
        $this->assert_common_through($this->scope($outsider, $node, $assignment, $chatid), $sent['recordid']);
        self::assertSame('replayed', $this->act($left, $node, $form, $assignment, $chatid)['status']);
        self::assertSame($sent['recordid'], $this->published_through($chatid));
    }

    /** Смена обязательств завершает смешанную ветвь и впервые выпускает подтверждённые чаты. */
    public function test_publication_reconciles_newly_complete_mixed_branch_with_stable_speaking_nodes(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        [$a, $b, $outsider] = $this->assignment_users(3);
        $tree = $this->tree();
        $nodes = $this->publish_assignment_revision([...$tree, ['ordinary-task', 'task', 'right']]);
        $assignment = $this->make_assignment($nodes['choices'], [$a, $b]);
        [$left, $right] = $this->left_and_right($a, $b, $nodes, $assignment);
        $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $this->courseid, 'commonresultsenabled' => 1]);

        $leftdone = $this->submit_joint($left, $nodes['left-a'], $assignment, 1);
        $rightdone = $this->submit_joint($right, $nodes['right-a'], $assignment, 1);
        $leftchat = (int) $leftdone['scope']['chat']->id;
        $rightchat = (int) $rightdone['scope']['chat']->id;
        self::assertFalse($this->scope($right, $nodes['right-a'], $assignment)['role']['cyclecomplete']);
        self::assertNull($this->published_through($leftchat));
        self::assertNull($this->published_through($rightchat));

        $this->republish($tree, $assignment, 2);
        self::assertTrue($this->scope($right, $nodes['right-a'], $assignment)['role']['cyclecomplete']);
        $this->assert_common_through(
            $this->scope($outsider, $nodes['left-a'], $assignment, $leftchat),
            $this->last_message($leftchat),
        );
        $this->assert_common_through(
            $this->scope($outsider, $nodes['right-a'], $assignment, $rightchat),
            $this->last_message($rightchat),
        );
    }

    /** Сверка после импорта выпускает только подтверждённые границы сохранённых работ. */
    public function test_import_excludes_removed_chat_and_messages_after_another_chat_was_accepted(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        [$a, $b, $outsider] = $this->assignment_users(3);
        $tree = $this->tree();
        $nodes = $this->publish_assignment_revision([...$tree, ['removed', 'task', 'left', true]]);
        $assignment = $this->make_assignment($nodes['choices'], [$a, $b]);
        [$left, $right] = $this->left_and_right($a, $b, $nodes, $assignment);
        $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $this->courseid, 'commonresultsenabled' => 1]);
        $done = $this->submit_joint($left, $nodes['left-a'], $assignment, 1);
        $chatid = (int) $done['scope']['chat']->id;
        $accepted = $this->last_message($chatid);
        $late = $this->send($right, $nodes['left-a'], 'Late conversation outside an accepted work.', $assignment, 1);
        $removed = $this->send($left, $nodes['removed'], 'Message in a task about to be removed.', $assignment, 1);
        $removedchat = (int) $removed['scope']['chat']->id;
        $this->submit_joint($right, $nodes['right-a'], $assignment, 1);

        $this->republish($tree, $assignment, 2);
        $common = $this->scope($outsider, $nodes['left-a'], $assignment, $chatid);
        $this->assert_common_through($common, $accepted);
        $earlier = conversation::history($common, before: $late['recordid'] + 1);
        self::assertNotContains($late['recordid'], $this->message_ids($earlier));
        self::assertNull($this->published_through($removedchat));
        $this->assert_rejected(fn(): array => $this->scope($outsider, $nodes['removed'], $assignment, $removedchat));
        $history = $this->scope($left, $nodes['removed'], $assignment, $removedchat);
        self::assertContains($removed['recordid'], $this->message_ids(conversation::history($history)));

        $DB->set_field('smoothlingua_spchat', 'publishedthroughid', $late['recordid'], ['id' => $chatid]);
        $this->assert_common_through($this->scope($outsider, $nodes['left-a'], $assignment, $chatid), $accepted);
        $DB->set_field('smoothlingua_spchat', 'publishedthroughid', $removed['recordid'], ['id' => $removedchat]);
        $this->assert_rejected(fn(): array => $this->scope($outsider, $nodes['removed'], $assignment, $removedchat));
    }

    /** Повтор другой работы не меняет подтверждённый архив выпавшей задачи. */
    public function test_accepted_repeat_keeps_previously_published_removed_chat_at_its_original_boundary(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        [$a, $b, $outsider] = $this->assignment_users(3);
        $tree = $this->tree();
        $nodes = $this->publish_assignment_revision([...$tree, ['removed', 'task', 'left', true]]);
        $assignment = $this->make_assignment($nodes['choices'], [$a, $b]);
        [$left, $right] = $this->left_and_right($a, $b, $nodes, $assignment);
        $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $this->courseid, 'commonresultsenabled' => 1]);
        $done = $this->submit_joint($left, $nodes['left-a'], $assignment, 1);
        $removed = $this->submit_joint($left, $nodes['removed'], $assignment, 1);
        $removedchat = (int) $removed['scope']['chat']->id;
        $this->submit_joint($right, $nodes['right-a'], $assignment, 1);
        $boundary = $this->published_through($removedchat);
        self::assertNotNull($boundary);
        $late = $this->send($right, $nodes['removed'], 'Late message in the published chat.', $assignment, 1);
        $this->republish($tree, $assignment, 2);

        $redo = $this->act($left, $nodes['left-a'], $this->redo_command($done['recordid'], 1), $assignment);
        $sent = $this->send($left, $nodes['left-a'], 'New accepted work in the other chat.', $assignment, 1);
        $accepted = $this->act($left, $nodes['left-a'], $this->done_command(1, $redo['recordid']), $assignment);
        self::assertSame('applied', $accepted['status']);
        self::assertSame($sent['recordid'], $this->published_through((int) $done['scope']['chat']->id));
        self::assertSame($boundary, $this->published_through($removedchat));
        $this->assert_common_through($this->scope($outsider, $nodes['removed'], $assignment, $removedchat), $boundary);
        $history = $this->scope($left, $nodes['removed'], $assignment, $removedchat);
        self::assertContains($late['recordid'], $this->message_ids(conversation::history($history)));
    }

    /** Старый незавершённый повтор снятой задачи не мешает обмену, но блокирует новый выпуск. */
    public function test_removed_repeat_from_prior_pass_prevents_freeze_and_is_capped_on_legacy_read(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->create_assignment_activity();
        [$a, $b, $outsider] = $this->assignment_users(3);
        $tree = $this->tree();
        $nodes = $this->publish_assignment_revision([...$tree, ['removed', 'task', 'left', true]]);
        $assignment = $this->make_assignment($nodes['choices'], [$a, $b], true);
        [$left, $right] = $this->left_and_right($a, $b, $nodes, $assignment);
        $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $this->courseid, 'commonresultsenabled' => 1]);
        $this->submit_joint($left, $nodes['left-a'], $assignment, 1);
        $this->submit_joint($right, $nodes['right-a'], $assignment, 1);
        $removed = $this->submit_joint($left, $nodes['removed'], $assignment, 1);
        $removedchat = (int) $removed['scope']['chat']->id;
        $boundary = $this->last_message($removedchat);
        $redo = $this->act($left, $nodes['removed'], $this->redo_command($removed['recordid'], 1), $assignment);
        self::assertSame('applied', $redo['status']);
        $draft = $this->send($left, $nodes['removed'], 'Unaccepted text in the old repeat.', $assignment, 1);
        $this->republish($tree, $assignment, 2);

        foreach ([$left, $right] as $actor) {
            $role = $this->scope($actor, $nodes['left-a'], $assignment)['role'];
            self::assertSame('available', $role['swapstate']);
            $expected = $actor === $left ? 'confirmed' : 'advanced';
            $swap = cycle::confirm($this->cmid, $nodes['choices'], $actor, $assignment, 1, $role['confirmversion']);
            self::assertSame($expected, $swap['status']);
        }
        $this->submit_joint($right, $nodes['left-a'], $assignment, 2);
        $final = $this->submit_joint($left, $nodes['right-a'], $assignment, 2);
        self::assertTrue($final['scope']['role']['cyclecomplete']);
        self::assertNull($this->published_through((int) $final['scope']['chat']->id));
        self::assertNull($this->published_through($removedchat));

        $DB->set_field('smoothlingua_spchat', 'publishedthroughid', $draft['recordid'], ['id' => $removedchat]);
        $this->assert_common_through($this->scope($outsider, $nodes['removed'], $assignment, $removedchat), $boundary);
        $history = $this->scope($left, $nodes['removed'], $assignment, $removedchat);
        self::assertContains($draft['recordid'], $this->message_ids(conversation::history($history)));
        self::assertSame($draft['recordid'], $this->published_through($removedchat));
    }

    /** Подтверждённый просмотр второй ветви завершает назначение со speaking в первой. */
    public function test_material_view_can_finish_and_publish_a_completed_speaking_branch(): void {
        global $DB;
        $this->resetAfterTest();
        $this->create_assignment_activity();
        [$a, $b, $outsider] = $this->assignment_users(3);
        $tree = $this->tree();
        array_pop($tree);
        $nodes = $this->publish_assignment_revision([...$tree, ['reading', 'text', 'right']]);
        $assignment = $this->make_assignment($nodes['choices'], [$a, $b]);
        [$left, $right] = $this->left_and_right($a, $b, $nodes, $assignment);
        $DB->insert_record('smoothlingua_coursecfg', ['courseid' => $this->courseid, 'commonresultsenabled' => 1]);
        $leftdone = $this->submit_joint($left, $nodes['left-a'], $assignment, 1);
        $chatid = (int) $leftdone['scope']['chat']->id;
        self::assertNull($this->published_through($chatid));

        $this->record_material_view($right, $nodes['choices'], $nodes['right'], $assignment);
        $scope = $this->scope($outsider, $nodes['left-a'], $assignment, $chatid);
        $this->assert_common_through($scope, $this->last_message($chatid));
    }

    /** Передаёт выданный плеером маркер текущего разрешённого просмотра. */
    private function record_material_view(int $actor, int $target, int $branch, int $assignment): void {
        $this->setUser($actor);
        $cm = $this->assignment_cm($actor);
        $snapshot = snapshot::read($cm, $cm->context, $actor);
        $snapshot->select_assignments([$target => $assignment]);
        $locator = hash('sha256', 'Page');
        $viewnonce = $snapshot->open_view($locator);
        self::assertNotNull($viewnonce);
        $page = $snapshot->page(locator: $locator, choices: [$target => $branch]);
        $block = array_column($page['nodes'], null, 'nodeid')[$target];
        self::assertSame($assignment, $block['materialassignment']);
        $saved = player_submission::record_material_view($snapshot, [
            'nodeid' => $target, 'assignmentid' => $assignment, 'passno' => 1,
            'page' => $locator, 'viewnonce' => $viewnonce, 'marker' => $block['materialmarker'],
        ]);
        self::assertSame('recorded', $saved['status']);
        self::assertTrue($saved['context']['cyclecomplete']);
    }

    /** Фиксирует замену авторского дерева и сверку в том же порядке, что воркер импорта. */
    private function republish(array $tree, int $assignmentid, int $version): void {
        global $DB;
        $this->setUser($this->teacherid);
        $cm = $this->assignment_cm($this->teacherid);
        $before = reader::read_display_publication($cm, true);
        self::assertNotNull($before);
        $course = deletion_fence::lock_course($this->courseid, 0, 30);
        self::assertNotFalse($course);
        $lesson = false;
        $assignment = false;
        try {
            $lesson = lock_config::get_lock_factory('mod_smoothlingua_import')->get_lock('lesson:' . $before['sourcekey'], 0, 30);
            self::assertNotFalse($lesson);
            $assignment = cycle::lock_assignment($assignmentid);
            self::assertNotFalse($assignment);
            $transaction = $DB->start_delegated_transaction();
            try {
                $this->publish_assignment_revision($tree, $version);
                $after = reader::read_display_publication($cm, true);
                self::assertNotNull($after);
                $result = reconcile::publication($cm, $before, $after, PHP_INT_MAX);
                self::assertSame([], $result['closed']);
                $transaction->allow_commit();
            } catch (\Throwable $error) {
                $transaction->rollback($error);
            }
        } finally {
            if ($assignment !== false) {
                $assignment->release();
            }
            if ($lesson !== false) {
                $lesson->release();
            }
            $course->release();
        }
    }

    /** Выбирает членов пары по текущим ветвям. */
    private function left_and_right(int $a, int $b, array $nodes, int $assignment): array {
        $scope = $this->scope($a, $nodes['left-a'], $assignment);
        return $scope['role']['branchnodeid'] === $nodes['left'] ? [$a, $b] : [$b, $a];
    }

    /** Читает сохранённый предел и приводит его к типу API. */
    private function published_through(int $chatid): ?int {
        global $DB;
        $value = $DB->get_field('smoothlingua_spchat', 'publishedthroughid', ['id' => $chatid], MUST_EXIST);
        return $value === null ? null : (int) $value;
    }

    /** Возвращает последний физически сохранённый ID чата. */
    private function last_message(int $chatid): int {
        global $DB;
        return (int) $DB->get_field_sql('SELECT MAX(id) FROM {smoothlingua_spmsg} WHERE chatid = ?', [$chatid]);
    }

    /** Общедоступная выдача включает предельную запись и ни одной следующей. */
    private function assert_common_through(array $scope, int $boundary): void {
        self::assertSame('common', $scope['readtier']);
        self::assertSame($boundary, $scope['through']);
        self::assertFalse($scope['canwrite']);
        self::assertFalse($scope['cansubmit']);
        self::assertNull($scope['role']);
        self::assertSame($boundary, conversation::history($scope)['newest']);
        self::assertSame([], conversation::history($scope, after: $boundary)['messages']);
    }

    /** Одинаковые постоянные ноды для нескольких публикаций. */
    private function tree(): array {
        return [
            ['choices', 'variants', null],
            ['left', 'variant', 'choices', false, 'Left role'],
            ['left-a', 'task', 'left', true],
            ['right', 'variant', 'choices', false, 'Right role'],
            ['right-a', 'task', 'right', true],
        ];
    }
}
