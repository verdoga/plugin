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

namespace mod_smoothlingua\backup;

use backup;
use backup_controller;
use core\context\user;
use core\exception\moodle_exception;
use core\lock\lock_config;
use core\task\manager;
use core_courseformat\formatactions;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\assignment\reconcile;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\player\page_view;
use mod_smoothlingua\local\player\snapshot;
use mod_smoothlingua\local\player\submission;
use mod_smoothlingua\local\review\confirmation;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\intake;
use mod_smoothlingua\local\review\result;
use mod_smoothlingua\local\speaking\access;
use mod_smoothlingua\local\speaking\conversation;
use mod_smoothlingua\local\speaking\roles;
use mod_smoothlingua\local\speaking\speaking_fixture;
use mod_smoothlingua\task\speaking_notification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use restore_controller;
use restore_controller_dbops;
use restore_dbops;
use stored_file;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once(__DIR__ . '/../local/speaking/speaking_fixture.php');

/**
 * Проверяет восстановление совместной истории и обязательное переназначение группы в архиве v5.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v4 or later
 */
#[CoversClass(\backup_smoothlingua_activity_structure_step::class)]
#[CoversClass(\restore_smoothlingua_activity_structure_step::class)]
final class group_assignment_restore_test extends \advanced_testcase {
    use speaking_fixture;

    /** @var string Авторская подпись начинается со служебного префикса хранилища. */
    private const string BRANCH_TITLE_PREFIX = '~smoothlingua:b64~';

    /** @var string Собственное доказательство до переноса постоянной ноды. */
    private const string MOVED_PROOF = 'Моя сдача в исходной ветви';
    /** @var string Более поздняя реплика участника прежнего состава. */
    private const string MOVED_LATER = 'Реплика после общей границы';

    /** @var string Отзыв преподавателя, сопоставление которого сохраняется. */
    private const string RETAINED_RECEIPT = 'Отзыв по отдельной личной сдаче.';

    /** Переносит архив с userinfo при наличии и при отсутствии сопоставления автора Moodle. */
    public function test_joint_attempt_restores_only_with_mapped_author_and_requires_reassignment(): void {
        global $USER;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $this->create_assignment_activity();
        [$author, $originalassignment, $originalworknode] = $this->source_assignment();
        $this->setAdminUser();
        if (empty($USER->email)) {
            \core\user::update_user((object) ['id' => $USER->id, 'email' => 'restore-test@example.invalid'], false);
            $this->setAdminUser();
        }
        $archive = $this->backup_course_with_history();
        formatactions::cm($this->courseid)->delete($this->cmid);

        $withmapping = $this->restore_course($archive, $author, true);
        $full = $this->restored_assignment($withmapping);
        self::assertNotSame($originalassignment, $full['assignmentid']);
        $this->assert_joint_attempt($full, $author, $originalworknode);
        $this->assert_restored_branch_titles($full['assignmentid']);
        $this->delete_restored_lesson($withmapping);

        $withoutmapping = $this->restore_course($archive, $author, false);
        $partial = $this->restored_assignment($withoutmapping);
        $this->assert_unmapped_author_has_no_work($partial, $author);
        $this->delete_restored_lesson($withoutmapping);

        try {
            $this->restore_course($archive, $author, true, invalidpass: true);
            self::fail('Восстановление приняло попытку без доказанного прохода.');
        } catch (moodle_exception $exception) {
            self::assertSame('mod_smoothlingua', $exception->module);
            self::assertSame('restoreinvalidarchive', $exception->errorcode);
        }
    }

    /** @return array<string,array{bool,bool,bool,bool}> Эффективные условия передачи истории. */
    public static function speaking_history_options(): array {
        return [
            'полная история' => [true, true, true, false],
            'нет одного сопоставления Moodle' => [true, true, true, true],
            'без users при копировании курса' => [false, false, true, false],
            'без userinfo активности в Backup' => [true, false, true, false],
            'без userinfo активности в Restore' => [true, true, false, false],
        ];
    }

    /** Штатный перенос v5 использует новые ID и действующие настройки включения истории. */
    #[DataProvider('speaking_history_options')]
    public function test_native_v5_speaking_text_history(
        bool $users,
        bool $backupuserinfo,
        bool $restoreuserinfo,
        bool $omitpartner,
    ): void {
        global $DB;
        $source = $this->speaking_source();
        $archive = $this->backup_course_with_history($users, $backupuserinfo);
        $targetid = (int) $this->getDataGenerator()->create_course(['format' => 'topics'])->id;
        $directory = $this->extract_course_archive($archive, $targetid);
        $xml = $this->speaking_archive_xml($directory);
        $historyincluded = $users && $backupuserinfo;
        self::assertSame('5', (string) $xml->smoothlingua->archiveversion);
        self::assertSame((string) (int) $historyincluded, (string) $xml->smoothlingua->historyincluded);
        self::assertSame([], $xml->xpath('//spnotify | //spnotifications'));
        if (!$historyincluded) {
            self::assertSame([], $xml->xpath('//spchat | //spmsg | //spmessage | //spwork | //spvoice'));
        }

        self::assertSame([], manager::get_adhoc_tasks(speaking_notification::class));
        formatactions::cm($this->courseid)->delete($this->cmid);
        $this->restore_course_directory($directory, $targetid, $omitpartner ? $source['partner'] : null, $restoreuserinfo);
        self::assertSame([], manager::get_adhoc_tasks(speaking_notification::class));
        self::assertFalse($DB->record_exists('smoothlingua_spnotify', []));
        self::assertFalse($DB->record_exists('notifications', ['component' => 'mod_smoothlingua']));
        if (!$historyincluded || !$restoreuserinfo) {
            self::assertFalse($DB->record_exists('smoothlingua_node', ['sourcekey' => hash('sha256', 'old-personal')]));
            foreach (['smoothlingua_spchat', 'smoothlingua_spmsg', 'smoothlingua_spwork', 'smoothlingua_attempt'] as $table) {
                self::assertFalse($DB->record_exists($table, []), $table);
            }
            return;
        }
        $this->assert_restored_speaking($targetid, $source, $omitpartner);
    }

    /** Анонимная копия сохраняет учебный материал и исключает личную историю и файлы попыток. */
    public function test_native_anonymous_backup_omits_personal_history(): void {
        global $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $this->create_assignment_activity(NOGROUPS);
        [$author] = $this->assignment_users(1);
        $nodes = $this->publish_assignment_revision([
            ['exercise', 'task', null], ['prompt', 'question', 'exercise'], ['figure', 'media', 'exercise'],
            ['speaking', 'task', null, true],
        ]);
        $this->add_unchecked_prompt($nodes['prompt']);
        $image = $this->add_snapshot_figure($nodes['figure']);
        $this->submit_unchecked_attempt($nodes['exercise'], $author);
        $chatid = $this->source_chat($nodes['speaking'], 'individual', $author);
        $this->source_text($chatid, $author, 'Вымышленная подпись к ответу.', 'a', null);
        $nickname = fullname(\core_user::get_user($author));
        $voice = $this->source_voice($chatid, $author, $nickname);

        $this->setAdminUser();
        $targetid = (int) $this->getDataGenerator()->create_course(['format' => 'topics'])->id;
        $ordinary = $this->extract_course_archive($this->backup_course_with_history(), $targetid);
        $xml = $this->speaking_archive_xml($ordinary);
        self::assertSame('1', (string) $xml->smoothlingua->historyincluded);
        self::assertSame('b64:' . base64_encode($nickname), (string) $xml->xpath('//spmessage/authornick')[0]);
        self::assertSame('b64:' . base64_encode($voice), (string) $xml->xpath('//spvoice/payload')[0]);
        self::assertCount(1, $xml->xpath('//file[filearea="attemptasset" and filename="a1.png"]'));

        $anonymous = $this->extract_course_archive($this->backup_course_with_history(anonymize: true), $targetid);
        $this->assert_anonymous_activity_archive($anonymous);
        formatactions::cm($this->courseid)->delete($this->cmid);
        $this->restore_course_directory($anonymous, $targetid);
        foreach (['smoothlingua_attempt', 'smoothlingua_spchat', 'smoothlingua_spmsg', 'smoothlingua_spvoice'] as $table) {
            self::assertFalse($DB->record_exists($table, []), $table);
        }
        $this->assert_restored_lesson_image($targetid, $image);
    }

    /** Проверяет собственную и штатную описи анонимного архива. */
    private function assert_anonymous_activity_archive(string $directory): void {
        $xml = $this->speaking_archive_xml($directory);
        self::assertSame('0', (string) $xml->smoothlingua->historyincluded);
        self::assertSame([], $xml->xpath(
            '//attempt | //response | //responsevalue | //reviewwork | //reviewattempt | //reviewdecision'
            . ' | //groupassignment | //grouprole | //grouppass | //assignedby | //usermodified'
            . ' | //spchat | //spmessage | //spvoice | //spwork | //authornick | //file[filearea="attemptasset"]',
        ));
        self::assertCount(1, $xml->xpath('//file[filearea="lessonasset" and filename="asset.png"]'));
        $files = simplexml_load_file(make_backup_temp_directory($directory) . '/files.xml', options: LIBXML_NONET);
        self::assertInstanceOf(\SimpleXMLElement::class, $files);
        self::assertSame([], $files->xpath('file[component="mod_smoothlingua" and filearea="attemptasset"]'));
        self::assertCount(1, $files->xpath('file[component="mod_smoothlingua" and filearea="lessonasset" and filename="asset.png"]'));
    }

    /** Проверяет байты файла из восстановленного учебного материала. */
    private function assert_restored_lesson_image(int $courseid, string $image): void {
        global $DB;

        $instanceid = $DB->get_field('smoothlingua', 'id', ['course' => $courseid], MUST_EXIST);
        $cm = get_coursemodule_from_instance('smoothlingua', $instanceid, $courseid, false, MUST_EXIST);
        $contextid = \context_module::instance($cm->id)->id;
        $storage = get_file_storage();
        self::assertSame([], $storage->get_area_files($contextid, 'mod_smoothlingua', 'attemptasset'));
        $files = array_values($storage->get_area_files($contextid, 'mod_smoothlingua', 'lessonasset', includedirs: false));
        self::assertCount(1, $files);
        self::assertSame($image, $files[0]->get_content());
    }

    /** @return array<string,array{bool,bool,bool}> Условия восстановления персонального графа. */
    public static function review_history_options(): array {
        return [
            'перенос всех записей' => [true, false, false],
            'отзыв без сопоставленного преподавателя' => [true, true, false],
            'цель исключает историю' => [false, false, false],
            'связь цикла подменена личной попыткой' => [false, false, true],
        ];
    }

    /** Совместные версии сохраняют историю, а активная личная очередь получает новый ключ. */
    #[DataProvider('review_history_options')]
    public function test_native_review_history_rebases_exact_mapped_versions(
        bool $userinfo,
        bool $omitreviewer,
        bool $wrongmember,
    ): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $this->create_assignment_activity();
        $nodes = $this->publish_assignment_revision([
            ['cycle', 'task', null, true], ['joint', 'task', null, true],
            ['personal', 'task', null, true], ['personal-history', 'task', null, true],
        ]);
        [$author, $partner] = $this->assignment_users(2);
        $retainedteacher = (int) $this->getDataGenerator()->create_user()->id;
        self::assertTrue($this->getDataGenerator()->enrol_user($retainedteacher, $this->courseid, 'editingteacher'));
        $this->enable_teacher_review($this->courseid, $this->teacherid);
        $receipt = "Строка из архива\n<совместная проверка>";
        $cycleid = $this->review_completed_cycle($nodes['cycle'], [$author, $partner], $receipt);
        $jointid = $this->review_pending_joint($nodes['joint'], $author, $partner);
        $personalid = $this->review_pending_personal($nodes['personal'], $author);
        $retainedid = $this->review_pending_personal($nodes['personal-history'], $author);
        $this->confirm_as_teacher($retainedteacher, $retainedid, self::RETAINED_RECEIPT);
        $pending = $this->review_teacher_decision($personalid);
        self::assertNotNull($pending->queuekey);
        $targetid = (int) $this->getDataGenerator()->create_course(['format' => 'topics'])->id;
        $targetteacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($targetteacher->id, $targetid, 'editingteacher');
        $this->setAdminUser();
        $this->enable_teacher_review($targetid, (int) $USER->id);
        $directory = $this->extract_course_archive($this->backup_course_with_history(), $targetid);
        $xml = $this->speaking_archive_xml($directory);
        self::assertCount(4, $xml->xpath('//reviewwork'));
        self::assertSame([], $xml->xpath('//queuekey'));
        $comment = $xml->xpath("//reviewdecision[workid='$cycleid' and state='reviewed']/comment");
        self::assertCount(1, $comment);
        self::assertSame('b64:' . base64_encode($receipt), (string) $comment[0]);

        formatactions::cm($this->courseid)->delete($this->cmid);
        $this->assert_deleted_review_graph([$cycleid, $jointid, $personalid, $retainedid]);
        if ($wrongmember) {
            $this->replace_archived_review_member($directory, $cycleid, $personalid);
            $this->assert_personal_archive_rejected($directory, $targetid);
            return;
        }
        $this->restore_course_directory($directory, $targetid, $omitreviewer ? $this->teacherid : null, $userinfo);
        if (!$userinfo) {
            self::assertFalse($DB->record_exists('smoothlingua_reviewwork', ['courseid' => $targetid]));
            self::assertFalse($DB->record_exists('smoothlingua_reviewattempt', []));
            self::assertFalse($DB->record_exists('smoothlingua_reviewdecision', []));
            return;
        }
        $this->assert_restored_review($targetid, $nodes, $pending, $omitreviewer ? null : $receipt, $retainedteacher);
    }

    /** Включает учительскую проверку в курсе, в котором оба режима выключены. */
    private function enable_teacher_review(int $courseid, int $userid): void {
        self::assertTrue(course_settings::save($courseid, false, true, $userid, [
            'peerreviewenabled' => false, 'teacherreviewenabled' => false,
        ]));
    }

    /** Подменяет участника цикла существующей личной попыткой из того же архива. */
    private function replace_archived_review_member(string $directory, int $cycleid, int $personalid): void {
        $file = make_backup_temp_directory($directory) . "/activities/smoothlingua_{$this->cmid}/smoothlingua.xml";
        $xml = new \DOMDocument();
        self::assertTrue($xml->load($file, LIBXML_NONET));
        $xpath = new \DOMXPath($xml);
        $cycle = $xpath->query("//reviewattempt[workid='$cycleid']/attemptid")->item(0);
        $personal = $xpath->query("//reviewattempt[workid='$personalid']/attemptid")->item(0);
        self::assertInstanceOf(\DOMElement::class, $cycle);
        self::assertInstanceOf(\DOMElement::class, $personal);
        self::assertNotSame($personal->textContent, $cycle->textContent);
        $cycle->textContent = $personal->textContent;
        self::assertNotFalse($xml->save($file));
    }

    /** Завершает два прохода пары и подтверждает общий результат обычным входом рецензента. */
    private function review_completed_cycle(int $nodeid, array $members, string $receipt): int {
        $assignment = $this->make_assignment($nodeid, $members, true);
        foreach ($members as $member) {
            $this->submit_joint($member, $nodeid, $assignment, 1);
        }
        $version = $this->scope($members[0], $nodeid, $assignment)['role']['confirmversion'];
        foreach ($members as $index => $member) {
            $this->setUser($member);
            $advance = cycle::confirm($this->cmid, $nodeid, $member, $assignment, 1, $version, $nodeid);
            self::assertSame($index === 1, $advance['advanced']);
        }
        foreach ($members as $member) {
            $this->submit_joint($member, $nodeid, $assignment, 2);
        }
        $reviewid = $this->accepted_review_id(intake::accept_cycle($this->cmid, $assignment));
        $this->confirm_as_teacher($this->teacherid, $reviewid, $receipt);
        return $reviewid;
    }

    /** Подтверждает выданную общую позицию под выбранным преподавателем. */
    private function confirm_as_teacher(int $userid, int $reviewid, string $receipt): void {
        $this->setUser($userid);
        $cm = $this->assignment_cm($userid);
        $detail = result::for_review($cm, $userid, $reviewid, 'teacher');
        self::assertNotNull($detail);
        $result = confirmation::confirm($cm, $userid, $reviewid, 'teacher', $receipt, $detail['operationkey']);
        self::assertSame('accepted', $result['status']);
    }

    /** Открывает учительскую позицию однопроходной совместной сдачи. */
    private function review_pending_joint(int $nodeid, int $author, int $partner): int {
        $assignment = $this->make_assignment($nodeid, [$author, $partner]);
        $done = $this->submit_joint($author, $nodeid, $assignment, 1);
        return $this->accepted_review_id(intake::accept_attempt($done['recordid']));
    }

    /** Открывает учительскую позицию личной сдачи вне назначения. */
    private function review_pending_personal(int $nodeid, int $author): int {
        $sent = $this->send($author, $nodeid, 'The individual submission.');
        $done = $this->act($author, $nodeid, $this->done_command(), chatid: (int) $sent['scope']['chat']->id);
        self::assertSame('applied', $done['status']);
        return $this->accepted_review_id(intake::accept_attempt($done['recordid']));
    }

    /** Возвращает ID зарегистрированной вручную проверки. */
    private function accepted_review_id(array $result): int {
        self::assertContains($result['status'], ['accepted', 'replayed']);
        self::assertIsInt($result['reviewid']);
        return $result['reviewid'];
    }

    /** Одна общая учительская позиция принадлежит только проверяемой версии. */
    private function review_teacher_decision(int $reviewid): \stdClass {
        global $DB;
        return $DB->get_record('smoothlingua_reviewdecision', [
            'workid' => $reviewid, 'kind' => 'teacher', 'recipientid' => 0,
        ], '*', MUST_EXIST);
    }

    /** Проверяет исчезновение исходного графа после удаления через Moodle. */
    private function assert_deleted_review_graph(array $reviewids): void {
        global $DB;
        foreach ($reviewids as $reviewid) {
            self::assertFalse($DB->record_exists('smoothlingua_reviewwork', ['id' => $reviewid]));
            self::assertFalse($DB->record_exists('smoothlingua_reviewattempt', ['workid' => $reviewid]));
            self::assertFalse($DB->record_exists('smoothlingua_reviewdecision', ['workid' => $reviewid]));
        }
    }

    /** Сверяет активную очередь, закрытую совместную позицию и подтверждённую историю. */
    private function assert_restored_review(
        int $courseid,
        array $oldnodes,
        \stdClass $pending,
        ?string $receipt,
        int $retainedteacher,
    ): void {
        global $DB;
        $lessonid = (int) $DB->get_field('smoothlingua_lesson', 'id', ['courseid' => $courseid], MUST_EXIST);
        $works = [];
        foreach ($oldnodes as $sourceid => $oldnodeid) {
            $nodeid = $this->restored_node_id($lessonid, $sourceid);
            self::assertNotSame($oldnodeid, $nodeid);
            $works[$sourceid] = $DB->get_record('smoothlingua_reviewwork', [
                'nodeid' => $nodeid, 'courseid' => $courseid,
            ], '*', MUST_EXIST);
            self::assertNotSame($this->cmid, (int) $works[$sourceid]->cmid);
        }
        $personal = $works['personal'];
        self::assertSame('open', $personal->state);
        $fresh = $this->review_teacher_decision((int) $personal->id);
        self::assertSame('pending', $fresh->state);
        self::assertNotNull($fresh->queuekey);
        self::assertNotSame($pending->queuekey, $fresh->queuekey);
        self::assertEquals($pending->timequeued, $fresh->timequeued);
        $joint = $works['joint'];
        self::assertSame(['closed', 'assignment_reassigned'], [$joint->state, $joint->reason]);
        self::assertFalse($DB->record_exists('smoothlingua_reviewdecision', ['workid' => $joint->id, 'state' => 'pending']));
        $this->assert_restored_cycle($works['cycle'], $receipt);
        $this->assert_retained_receipt($works['personal-history'], $retainedteacher);
    }

    /** Сопоставленное независимое подтверждение и его отметка остаются действительными. */
    private function assert_retained_receipt(\stdClass $work, int $reviewerid): void {
        global $DB;
        self::assertSame(['reviewed', 'reviewed'], [$work->state, $work->teacherstate]);
        $decision = $this->review_teacher_decision((int) $work->id);
        self::assertSame(self::RETAINED_RECEIPT, $decision->comment);
        self::assertSame($reviewerid, (int) $decision->reviewerid);
        self::assertSame(1, (int) $decision->counted);
        $link = $DB->get_record('smoothlingua_reviewattempt', ['workid' => $work->id], '*', MUST_EXIST);
        self::assertSame(1, (int) $link->teachercovered);
        self::assertSame(1, (int) $DB->get_field('smoothlingua_attempt', 'isteacherreviewed', ['id' => $link->attemptid], MUST_EXIST));
    }

    /** Групповой граф замкнут на новые попытки, а действующая привязка назначения сброшена. */
    private function assert_restored_cycle(\stdClass $cycle, ?string $receipt): void {
        global $DB;
        self::assertSame('cycle', $cycle->sourcekind);
        $assignment = $DB->get_record('smoothlingua_grpassign', ['id' => $cycle->assignmentid], '*', MUST_EXIST);
        self::assertNotNull($assignment->timeclosed);
        self::assertSame(0, (int) $assignment->reviewepoch);
        self::assertNull($assignment->reviewproofkey);
        self::assertFalse($DB->record_exists('smoothlingua_groupbind', ['assignmentid' => $assignment->id]));
        $links = $DB->get_records('smoothlingua_reviewattempt', ['workid' => $cycle->id]);
        self::assertCount(4, $links);
        foreach ($links as $link) {
            $attempt = $DB->get_record('smoothlingua_attempt', ['id' => $link->attemptid], '*', MUST_EXIST);
            self::assertEquals($cycle->nodeid, $attempt->nodeid);
            self::assertSame((int) ($receipt !== null), (int) $attempt->isteacherreviewed);
            self::assertSame((int) ($receipt !== null), (int) $link->teachercovered);
        }
        if ($receipt === null) {
            self::assertSame('closed', $cycle->state);
            self::assertSame(['unavailable', 'reviewer_unmapped'], [$cycle->teacherstate, $cycle->teacherreason]);
            self::assertFalse($DB->record_exists('smoothlingua_reviewdecision', ['workid' => $cycle->id]));
            return;
        }
        self::assertSame('reviewed', $cycle->state);
        $decision = $this->review_teacher_decision((int) $cycle->id);
        self::assertSame(['reviewed', $receipt, 1], [$cycle->teacherstate, $decision->comment, (int) $decision->counted]);
        self::assertEquals($this->teacherid, $decision->reviewerid);
    }

    /** @return array<string,array{?string}> Независимые нарушения закрытой описи снимка. */
    public static function snapshot_archive_options(): array {
        return [
            'точный снимок' => [null],
            'нет части' => ['missing'],
            'дублируется часть' => ['duplicate'],
            'часть ссылается на чужую попытку' => ['wrongowner'],
            'заголовок превышает 160 байтов' => ['oversized'],
        ];
    }

    /** Штатный Restore принимает только точный снимок принятой попытки и её локальный файл. */
    #[DataProvider('snapshot_archive_options')]
    public function test_native_restore_checks_attempt_snapshot_before_publication(?string $damage): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $this->create_assignment_activity(NOGROUPS);
        [$author] = $this->assignment_users(1);
        $nodes = $this->publish_assignment_revision([
            ['exercise', 'task', null], ['prompt', 'question', 'exercise'], ['figure', 'media', 'exercise'],
        ]);
        $this->add_unchecked_prompt($nodes['prompt']);
        $bytes = $this->add_snapshot_figure($nodes['figure']);
        $attemptid = $this->submit_unchecked_attempt($nodes['exercise'], $author);
        $attempt = $DB->get_record('smoothlingua_attempt', ['id' => $attemptid], '*', MUST_EXIST);
        self::assertIsString($attempt->reviewsnapshot);
        self::assertLessThanOrEqual(160, strlen($attempt->reviewsnapshot));
        $original = $DB->get_record('smoothlingua_attemptpart', ['attemptid' => $attemptid, 'partno' => 1], '*', MUST_EXIST);
        $contextid = \context_module::instance($this->cmid)->id;
        self::assertSame($bytes, $this->snapshot_file($contextid, $attemptid, $author)->get_content());

        $this->setAdminUser();
        $targetid = (int) $this->getDataGenerator()->create_course(['format' => 'topics'])->id;
        $directory = $this->extract_course_archive($this->backup_course_with_history(), $targetid);
        formatactions::cm($this->courseid)->delete($this->cmid);
        self::assertFalse($DB->record_exists('smoothlingua_attemptpart', ['attemptid' => $attemptid]));
        self::assertSame([], get_file_storage()->get_area_files($contextid, 'mod_smoothlingua', 'attemptasset', $attemptid));
        if ($damage !== null) {
            $this->damage_attempt_snapshot($directory, $damage);
            $this->assert_personal_archive_rejected($directory, $targetid);
            return;
        }
        $this->restore_course_directory($directory, $targetid);
        $this->assert_restored_snapshot($targetid, $attemptid, $author, $attempt->reviewsnapshot, $original->payload, $bytes);
    }

    /** @return array<string,array{?string,bool}> Полные доказательства ручной работы и их независимые нарушения. */
    public static function manual_evidence_options(): array {
        return [
            'снимок и признак ожидающей проверки согласованы' => [null, false],
            'целиком удалён снимок ожидающей проверки' => ['snapshot', false],
            'снимок сохранён, необходимость проверки скрыта' => ['requiresreview', false],
            'подтверждённая проверка и отметка согласованы' => [null, true],
            'подтверждение сохранено, покрытие и отметка сняты' => ['teachercoverage', true],
        ];
    }

    /** До публикации проверяет полное доказательство ручной попытки даже без вложений. */
    #[DataProvider('manual_evidence_options')]
    public function test_native_restore_validates_linked_manual_evidence(?string $damage, bool $reviewed): void {
        global $USER;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $this->create_assignment_activity(NOGROUPS);
        [$author] = $this->assignment_users(1);
        $nodes = $this->publish_assignment_revision([['exercise', 'task', null], ['prompt', 'question', 'exercise']]);
        $this->add_unchecked_prompt($nodes['prompt'], 'Describe your reasoning.');
        $this->enable_teacher_review($this->courseid, $this->teacherid);
        $attemptid = $this->submit_unchecked_attempt($nodes['exercise'], $author);
        $reviewid = $this->accepted_review_id(intake::accept_attempt($attemptid));
        self::assertSame('pending', $this->review_teacher_decision($reviewid)->state);
        if ($reviewed) {
            $this->confirm_as_teacher($this->teacherid, $reviewid, self::RETAINED_RECEIPT);
        }

        $this->setAdminUser();
        $targetid = (int) $this->getDataGenerator()->create_course(['format' => 'topics'])->id;
        self::assertTrue($this->getDataGenerator()->enrol_user($this->teacherid, $targetid, 'editingteacher'));
        $this->enable_teacher_review($targetid, (int) $USER->id);
        $directory = $this->extract_course_archive($this->backup_course_with_history(), $targetid);
        $this->assert_archived_manual_evidence($directory, $reviewed);
        formatactions::cm($this->courseid)->delete($this->cmid);
        if ($damage !== null) {
            $this->damage_manual_evidence($directory, $damage);
            $this->assert_personal_archive_rejected($directory, $targetid, userinfo: true);
            return;
        }

        $this->restore_course_directory($directory, $targetid);
        $this->assert_restored_manual_evidence($targetid, $attemptid, $reviewed);
    }

    /** Проверяет входное доказательство и отсутствие файлов до порчи рабочей копии. */
    private function assert_archived_manual_evidence(string $directory, bool $reviewed): void {
        $xml = $this->speaking_archive_xml($directory);
        self::assertSame('1', (string) $xml->smoothlingua->historyincluded);
        self::assertCount(1, $xml->xpath('//attempt/attemptparts/part'));
        self::assertSame('1', (string) $xml->xpath('//reviewattempt/requiresreview')[0]);
        $decision = $xml->xpath('//reviewdecision[kind="teacher"]');
        self::assertCount(1, $decision);
        $stage = $reviewed ? 'reviewed' : 'pending';
        $proof = $reviewed ? '1' : '0';
        self::assertSame($reviewed ? 'reviewed' : 'open', (string) $xml->xpath('//reviewwork/state')[0]);
        self::assertSame($stage, (string) $xml->xpath('//reviewwork/teacherstate')[0]);
        self::assertSame($stage, (string) $decision[0]->state);
        self::assertSame($proof, (string) $decision[0]->counted);
        self::assertSame($proof, (string) $xml->xpath('//reviewattempt/teachercovered')[0]);
        self::assertSame($proof, (string) $xml->xpath('//attempt/isteacherreviewed')[0]);
        self::assertSame([], $xml->xpath('//file[filearea="attemptasset"]'));
    }

    /** Искажает доказательство без изменения набора ID и подтверждения проверяющего. */
    private function damage_manual_evidence(string $directory, string $damage): void {
        $file = make_backup_temp_directory($directory) . "/activities/smoothlingua_{$this->cmid}/smoothlingua.xml";
        $xml = new \DOMDocument();
        self::assertTrue($xml->load($file, LIBXML_NONET));
        $xpath = new \DOMXPath($xml);
        if ($damage === 'snapshot') {
            $xpath->query('//attempt/reviewsnapshot')->item(0)->textContent = '$@NULL@$';
            foreach ($xpath->query('//attempt/attemptparts/part') as $part) {
                $part->parentNode->removeChild($part);
            }
        } else if ($damage === 'requiresreview') {
            $requiresreview = $xpath->query('//reviewattempt/requiresreview')->item(0);
            self::assertSame('1', $requiresreview->textContent);
            $requiresreview->textContent = '0';
        } else {
            foreach (['//reviewattempt/teachercovered', '//attempt/isteacherreviewed'] as $field) {
                $mark = $xpath->query($field)->item(0);
                self::assertSame('1', $mark->textContent);
                $mark->textContent = '0';
            }
        }
        self::assertNotFalse($xml->save($file));
    }

    /** Целое текстовое доказательство сохраняет позицию и фактическое подтверждение при его наличии. */
    private function assert_restored_manual_evidence(int $courseid, int $oldattemptid, bool $reviewed): void {
        global $DB;
        $work = $DB->get_record('smoothlingua_reviewwork', ['courseid' => $courseid], '*', MUST_EXIST);
        $decision = $this->review_teacher_decision((int) $work->id);
        $stage = $reviewed ? 'reviewed' : 'pending';
        self::assertSame($reviewed ? 'reviewed' : 'open', $work->state);
        self::assertSame($stage, $work->teacherstate);
        self::assertSame($stage, $decision->state);
        self::assertSame((int) $reviewed, (int) $decision->counted);
        self::assertSame($reviewed ? self::RETAINED_RECEIPT : null, $decision->comment);
        $link = $DB->get_record('smoothlingua_reviewattempt', ['workid' => $work->id], '*', MUST_EXIST);
        self::assertSame(1, (int) $link->requiresreview);
        self::assertSame((int) $reviewed, (int) $link->teachercovered);
        self::assertNotSame($oldattemptid, (int) $link->attemptid);
        self::assertTrue($DB->record_exists('smoothlingua_attemptpart', ['attemptid' => $link->attemptid]));
        $marked = $DB->get_field('smoothlingua_attempt', 'isteacherreviewed', ['id' => $link->attemptid], MUST_EXIST);
        self::assertSame((int) $reviewed, (int) $marked);
    }

    /** Добавляет видимый вопрос без эталонного ответа в опубликованное задание. */
    private function add_unchecked_prompt(int $nodeid, string $prompt = 'Describe the figure.'): void {
        global $DB;
        $placement = ['nodeid' => $nodeid, 'contentid' => $this->contentid];
        $DB->set_field('smoothlingua_nodecontent', 'checkable', 0, $placement);
        $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $DB->get_field('smoothlingua_nodecontent', 'id', $placement, MUST_EXIST),
            'sortindex' => 0, 'datatype' => 'text', 'datarole' => 'body', 'textvalue' => $prompt, 'hint' => '',
        ]);
    }

    /** Публикует минимальное изображение через File API с фактическим размером и SHA-1. */
    private function add_snapshot_figure(int $nodeid): string {
        global $DB;
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aX1sAAAAASUVORK5CYII=', true);
        self::assertIsString($bytes);
        $placement = $DB->get_field('smoothlingua_nodecontent', 'id', [
            'nodeid' => $nodeid, 'contentid' => $this->contentid,
        ], MUST_EXIST);
        $dataid = $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $placement, 'sortindex' => 0, 'datatype' => 'media', 'datarole' => 'body', 'hint' => '',
        ]);
        $file = ['filename' => 'asset.png', 'mimetype' => 'image/png'];
        $assetid = $DB->insert_record('smoothlingua_asset', $file + [
            'dataid' => $dataid, 'sourcefilename' => 'figure.png', 'filesize' => strlen($bytes), 'contenthash' => sha1($bytes),
        ]);
        get_file_storage()->create_file_from_string($file + [
            'contextid' => \context_module::instance($this->cmid)->id, 'component' => 'mod_smoothlingua',
            'filearea' => 'lessonasset', 'itemid' => $assetid, 'filepath' => '/',
        ], $bytes);
        return $bytes;
    }

    /** Сохраняет обычный ответ через открытый учебный просмотр и штатную команду сдачи. */
    private function submit_unchecked_attempt(int $nodeid, int $author): int {
        $this->setUser($author);
        $view = snapshot::read($this->assignment_cm($author), \context_module::instance($this->cmid), $author, true);
        $page = $view->page('Page')['locator'];
        $nonce = $view->open_view($page);
        self::assertNotNull($nonce);
        $accepted = submission::execute($view, [
            'operation' => 'submit', 'page' => $page, 'contentid' => $this->contentid, 'ownerid' => $nodeid,
            'managedchoices' => [], 'freechoices' => [], 'viewnonce' => $nonce, 'workversion' => 0,
            'requestid' => bin2hex(random_bytes(16)),
            'input' => [['nodeid' => 'prompt', 'values' => [['inputindex' => 1, 'textvalue' => 'One pixel.']]]],
        ]);
        self::assertSame('accepted', $accepted['state']);
        $attemptid = (int) $accepted['attemptid'];
        self::assertGreaterThan(0, $attemptid);
        self::assertSame((string) $attemptid, $accepted['attemptid']);
        return $attemptid;
    }

    /** Сверяет владельца и единственное разрешённое вложение нужной попытки. */
    private function snapshot_file(int $contextid, int $attemptid, int $author): stored_file {
        $files = array_values(get_file_storage()->get_area_files(
            $contextid, 'mod_smoothlingua', 'attemptasset', $attemptid, includedirs: false,
        ));
        self::assertCount(1, $files);
        self::assertSame('a1.png', $files[0]->get_filename());
        self::assertSame($author, (int) $files[0]->get_userid());
        self::assertSame('image/png', $files[0]->get_mimetype());
        return $files[0];
    }

    /** Искажает только конкретное поле или часть в рабочей копии нативного архива. */
    private function damage_attempt_snapshot(string $directory, string $damage): void {
        $file = make_backup_temp_directory($directory) . "/activities/smoothlingua_{$this->cmid}/smoothlingua.xml";
        $xml = new \DOMDocument();
        self::assertTrue($xml->load($file, LIBXML_NONET));
        $xpath = new \DOMXPath($xml);
        $part = $xpath->query('//attempt/attemptparts/part')->item(0);
        self::assertInstanceOf(\DOMElement::class, $part);
        if ($damage === 'missing') {
            $part->parentNode->removeChild($part);
        } else if ($damage === 'duplicate') {
            $duplicate = $part->cloneNode(true);
            $duplicate->setAttribute('id', (string) ((int) $part->getAttribute('id') + 1));
            $part->parentNode->appendChild($duplicate);
        } else if ($damage === 'wrongowner') {
            $attempt = $part->getElementsByTagName('attemptid')->item(0);
            $attempt->textContent = (string) ((int) $attempt->textContent + 1);
        } else {
            $xpath->query('//attempt/reviewsnapshot')->item(0)->textContent = 'b64:' . base64_encode(str_repeat('x', 161));
        }
        self::assertNotFalse($xml->save($file));
    }

    /** Отклонённая опись не создаёт урок или неполные записи ни при одном режиме переноса истории. */
    private function assert_personal_archive_rejected(string $directory, int $targetid, bool $userinfo = false): void {
        global $DB;
        try {
            $this->restore_course_directory($directory, $targetid, userinfo: $userinfo);
            self::fail('Restore принял повреждённый персональный граф.');
        } catch (moodle_exception $exception) {
            self::assertSame('restoreinvalidarchive', $exception->errorcode);
        }
        self::assertFalse($DB->record_exists('smoothlingua_lesson', ['courseid' => $targetid]));
        self::assertFalse($DB->record_exists('smoothlingua_attemptpart', []));
        self::assertFalse($DB->record_exists('smoothlingua_reviewwork', ['courseid' => $targetid]));
        self::assertFalse($DB->record_exists('smoothlingua_reviewattempt', []));
        self::assertFalse($DB->record_exists('smoothlingua_reviewdecision', []));
    }

    /** Сравнивает точные байты полезной нагрузки, дескриптора и File API после переадресации. */
    private function assert_restored_snapshot(
        int $courseid,
        int $oldattemptid,
        int $author,
        string $descriptor,
        string $payload,
        string $bytes,
    ): void {
        global $DB;
        $lessonid = (int) $DB->get_field('smoothlingua_lesson', 'id', ['courseid' => $courseid], MUST_EXIST);
        $nodeid = $this->restored_node_id($lessonid, 'exercise');
        $attempt = $DB->get_record('smoothlingua_attempt', ['nodeid' => $nodeid, 'userid' => $author], '*', MUST_EXIST);
        $attemptid = (int) $attempt->id;
        self::assertNotSame($oldattemptid, $attemptid);
        self::assertSame($descriptor, $attempt->reviewsnapshot);
        $part = $DB->get_record('smoothlingua_attemptpart', ['attemptid' => $attemptid, 'partno' => 1], '*', MUST_EXIST);
        self::assertSame($payload, $part->payload);
        $instance = $DB->get_field('smoothlingua', 'id', ['lessonid' => $lessonid], MUST_EXIST);
        $cm = get_coursemodule_from_instance('smoothlingua', $instance, $courseid, false, MUST_EXIST);
        $file = $this->snapshot_file(\context_module::instance((int) $cm->id)->id, $attemptid, $author);
        self::assertSame($bytes, $file->get_content());
    }

    /** @return array<string,array{string}> Порча ссылки или заголовка истории архива v4. */
    public static function malformed_speaking_history(): array {
        return [
            'доказательство из другого чата' => ['foreignproof'],
            'доказательство другого автора в том же чате' => ['peerproof'],
            'заголовок исключает имеющуюся историю' => ['falsehistory'],
        ];
    }

    /** Повреждённые ссылки не создают активность и не мешают повторному восстановлению целого архива. */
    #[DataProvider('malformed_speaking_history')]
    public function test_invalid_speaking_history_rolls_back_and_allows_retry(string $damage): void {
        global $DB;
        $source = $this->speaking_source();
        $archive = $this->backup_course_with_history();
        $targetid = (int) $this->getDataGenerator()->create_course(['format' => 'topics'])->id;
        $directory = $this->extract_course_archive($archive, $targetid);
        $this->damage_speaking_archive($directory, $damage, $source);
        formatactions::cm($this->courseid)->delete($this->cmid);

        try {
            $this->restore_course_directory($directory, $targetid, userinfo: $damage !== 'falsehistory');
            self::fail('Restore принял повреждённую речевую историю.');
        } catch (moodle_exception $exception) {
            self::assertSame('mod_smoothlingua', $exception->module);
            self::assertSame('restoreinvalidarchive', $exception->errorcode);
        }
        $module = $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST);
        self::assertFalse($DB->record_exists('course_modules', ['course' => $targetid, 'module' => $module]));
        self::assertFalse($DB->record_exists('smoothlingua_lesson', ['courseid' => $targetid]));
        foreach (['smoothlingua_spchat', 'smoothlingua_spmsg', 'smoothlingua_spwork', 'smoothlingua_attempt'] as $table) {
            self::assertFalse($DB->record_exists($table, []), $table);
        }

        $clean = $this->extract_course_archive($archive, $targetid);
        $this->restore_course_directory($clean, $targetid);
        $this->assert_restored_speaking($targetid, $source, false);
    }

    /** Переносит прежний чат постоянной ноды после выхода из исходного блока вариантов. */
    public function test_restore_preserves_joint_speaking_after_node_leaves_original_variants(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $this->create_assignment_activity();
        $source = $this->save_speaking_in_variants();
        $this->publish_moved_speaking($source['nodeid'], $source['assignmentid']);
        $cm = $this->assignment_cm($source['author']);
        $messages = $this->read_moved_history(
            $cm, $source['nodeid'], $source['author'], $source['assignmentid'], $source['chatid'],
        );
        self::assertEquals($source['proofid'], $messages[1]->id);
        self::assertEquals($source['laterid'], $messages[2]->id);

        $this->setAdminUser();
        if (empty($USER->email)) {
            \core\user::update_user((object) ['id' => $USER->id, 'email' => 'restore-test@example.invalid'], false);
            $this->setAdminUser();
        }
        $archive = $this->backup_course_with_history();
        $targetid = (int) $this->getDataGenerator()->create_course(['format' => 'topics'])->id;
        $directory = $this->extract_course_archive($archive, $targetid);
        formatactions::cm($this->courseid)->delete($this->cmid);
        $this->restore_course_directory($directory, $targetid);

        $restored = $this->restored_assignment($targetid);
        $instanceid = $DB->get_field('smoothlingua', 'id', ['lessonid' => $restored['lessonid']], MUST_EXIST);
        $targetcm = get_coursemodule_from_instance('smoothlingua', $instanceid, $targetid, false, MUST_EXIST);
        $cm = get_fast_modinfo($targetid, $source['author'])->get_cm($targetcm->id);
        $this->assert_restored_moved_history($cm, $restored, $source);
    }

    /** @return array<string,int> Авторы, постоянная нода и сохранённые ссылки исходного блока. */
    private function save_speaking_in_variants(): array {
        global $DB;

        $nodes = $this->publish_assignment_revision([
            ['block', 'variants', null],
            ['north', 'variant', 'block', null, 'North'],
            ['moved-talk', 'task', 'north', true],
            ['south', 'variant', 'block', null, 'South'],
            ['other-talk', 'task', 'south', true],
        ]);
        $assignmentid = $this->make_assignment($nodes['block'], $this->assignment_users(2));
        $roles = $DB->get_records('smoothlingua_grprole', ['assignmentid' => $assignmentid]);
        $bybranch = array_column($roles, 'userid', 'branchnodeid');
        $author = (int) $bybranch[$nodes['north']];
        $partner = (int) $bybranch[$nodes['south']];
        $nodeid = $nodes['moved-talk'];
        $sent = $this->send($author, $nodeid, self::MOVED_PROOF, $assignmentid, 1);
        $chatid = (int) $sent['scope']['chat']->id;
        $proofid = $sent['recordid'];
        $accepted = $this->act($author, $nodeid, $this->done_command(1), $assignmentid, $chatid);
        self::assertSame('applied', $accepted['status']);
        $this->submit_joint($partner, $nodes['other-talk'], $assignmentid, 1);
        $published = $DB->get_field('smoothlingua_spchat', 'publishedthroughid', ['id' => $chatid], MUST_EXIST);
        self::assertEquals($proofid, $published);

        $later = $this->send($partner, $nodeid, self::MOVED_LATER, $assignmentid, 1);
        $laterid = $later['recordid'];
        $redo = $this->redo_command($accepted['recordid'], 1);
        self::assertSame('applied', $this->act($author, $nodeid, $redo, $assignmentid, $chatid)['status']);
        return compact('assignmentid', 'author', 'partner', 'nodeid', 'chatid', 'proofid', 'laterid');
    }

    /** Переключает публикацию под блокировками импорта и закрывает назначение удалённой цели. */
    private function publish_moved_speaking(int $nodeid, int $assignmentid): void {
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
            $lesson = lock_config::get_lock_factory('mod_smoothlingua_import')
                ->get_lock(identity::lesson_lock_key($this->courseid, $before['sourcekey']), 0, 30);
            self::assertNotFalse($lesson);
            $assignment = cycle::lock_assignment($assignmentid);
            self::assertNotFalse($assignment);
            $transaction = $DB->start_delegated_transaction();
            try {
                $nodes = $this->publish_assignment_revision([['moved-talk', 'task', null, true]], 2);
                self::assertSame($nodeid, $nodes['moved-talk']);
                $after = reader::read_display_publication($cm, true);
                self::assertNotNull($after);
                $changed = reconcile::publication($cm, $before, $after, PHP_INT_MAX);
                self::assertSame([$assignmentid], $changed['closed']);
                $transaction->allow_commit();
            } catch (\Throwable $failure) {
                $transaction->rollback($failure);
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

    /**
     * @param \cm_info $cm Элемент курса с проверяемым уроком.
     * @param int $nodeid Постоянный ID перемещённого speaking.
     * @param int $userid Участник бывшего состава.
     * @param int $assignmentid Исходное назначение.
     * @param int $chatid Исторический адрес чата.
     * @return list<\stdClass> Служебная и пользовательские записи прежнего чата.
     */
    private function read_moved_history(\cm_info $cm, int $nodeid, int $userid, int $assignmentid, int $chatid): array {
        $this->setUser($userid);
        $scope = access::resolve($cm, $nodeid, $userid, $assignmentid, $chatid);
        self::assertSame('assignment', $scope['readtier']);
        self::assertNull($scope['role']);
        self::assertFalse($scope['canwrite']);
        self::assertFalse($scope['cansubmit']);
        self::assertNotNull($scope['assignment']['timeclosed']);
        $messages = conversation::history($scope)['messages'];
        self::assertSame(['system', 'text', 'text'], array_column($messages, 'kind'));
        self::assertSame(self::MOVED_PROOF, $messages[1]->body);
        self::assertSame(self::MOVED_LATER, $messages[2]->body);
        return $messages;
    }

    /** Сверяет текущую ноду, исходный состав, сохранённые срезы и отказ новой отправке после Restore. */
    private function assert_restored_moved_history(\cm_info $cm, array $restored, array $source): void {
        global $DB;

        $lessonid = $restored['lessonid'];
        $nodeid = $this->restored_node_id($lessonid, 'moved-talk');
        $placement = $DB->get_record('smoothlingua_nodecontent', ['nodeid' => $nodeid], '*', MUST_EXIST);
        self::assertNull($placement->parentid);
        self::assertSame('task', $placement->nodetype);
        self::assertEquals(1, $placement->speaking);
        $assignmentid = $restored['assignmentid'];
        $chat = $DB->get_record('smoothlingua_spchat', [
            'nodeid' => $nodeid, 'ownertype' => 'joint', 'ownerid' => $assignmentid,
        ], '*', MUST_EXIST);
        $chatid = (int) $chat->id;
        self::assertNotSame($source['nodeid'], $nodeid);
        self::assertNotSame($source['assignmentid'], $assignmentid);
        self::assertNotSame($source['chatid'], $chatid);
        $messages = $this->read_moved_history($cm, $nodeid, $source['author'], $assignmentid, $chatid);

        [$system, $proof, $later] = $messages;
        self::assertEquals($source['author'], $proof->userid);
        self::assertEquals($source['partner'], $later->userid);
        self::assertNotEquals($source['proofid'], $proof->id);
        self::assertNotEquals($source['laterid'], $later->id);
        self::assertEquals($proof->id, $chat->publishedthroughid);
        $otherchatid = (int) $DB->get_field('smoothlingua_spchat', 'id', [
            'nodeid' => $this->restored_node_id($lessonid, 'other-talk'), 'ownertype' => 'joint', 'ownerid' => $assignmentid,
        ], MUST_EXIST);
        $this->assert_rejected(fn(): array => access::resolve($cm, $nodeid, $source['author'], $assignmentid, $otherchatid));
        $this->assert_moved_roster($system->body, $lessonid, $assignmentid, $source);
        $this->assert_moved_work($nodeid, $chatid, $assignmentid, $source['author'], (int) $proof->id, (int) $later->id);

        $command = $this->send_command('Попытка записи по прежнему адресу', 1);
        $stale = conversation::act($cm, $nodeid, $source['author'], $assignmentid, $chatid, $command);
        self::assertSame(['stale', 'context', null], [$stale['status'], $stale['reason'], $stale['recordid']]);
        self::assertSame(3, $DB->count_records('smoothlingua_spmsg', ['chatid' => $chatid]));
    }

    /** Находит сопоставленный постоянный ID в пределах восстановленного урока. */
    private function restored_node_id(int $lessonid, string $sourceid): int {
        global $DB;

        return (int) $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $lessonid, 'sourcekey' => hash('sha256', $sourceid),
        ], MUST_EXIST);
    }

    /** Сверяет сохранённые позиции и ссылки на прежние ветви своего урока. */
    private function assert_moved_roster(string $body, int $lessonid, int $assignmentid, array $source): void {
        global $DB;

        $north = $this->restored_node_id($lessonid, 'north');
        $south = $this->restored_node_id($lessonid, 'south');
        $expected = [$source['author'] => $north, $source['partner'] => $south];
        $snapshot = roles::decode($body);
        self::assertSame('distribution', $snapshot['mode']);
        self::assertEquals($expected, array_column($snapshot['roles'], 'branchnodeid', 'userid'));
        self::assertEquals(
            [$source['author'] => 'North', $source['partner'] => 'South'],
            array_column($snapshot['roles'], 'branchname', 'userid'),
        );
        $roster = $DB->get_records('smoothlingua_grprole', ['assignmentid' => $assignmentid]);
        self::assertEquals($expected, array_column($roster, 'branchnodeid', 'userid'));
        self::assertEquals(
            array_column($snapshot['roles'], 'roleindex', 'userid'),
            array_column($roster, 'roleindex', 'userid'),
        );
    }

    /** Сверяет обе попытки с прежним назначением, проходом и точными ID сообщений своего чата. */
    private function assert_moved_work(int $nodeid, int $chatid, int $assignmentid, int $author, int $proof, int $later): void {
        global $DB;

        $attempts = array_values($DB->get_records('smoothlingua_attempt', ['nodeid' => $nodeid, 'userid' => $author], 'attemptno'));
        self::assertCount(2, $attempts);
        [$accepted, $draft] = $attempts;
        foreach ($attempts as $attempt) {
            $work = $DB->get_record('smoothlingua_grpwork', ['attemptid' => $attempt->id], '*', MUST_EXIST);
            self::assertEquals($assignmentid, $work->assignmentid);
            self::assertEquals(1, $work->passno);
        }
        $saved = $DB->get_record('smoothlingua_spwork', ['attemptid' => $accepted->id, 'chatid' => $chatid], '*', MUST_EXIST);
        $opened = $DB->get_record('smoothlingua_spwork', ['attemptid' => $draft->id, 'chatid' => $chatid], '*', MUST_EXIST);
        self::assertEquals($proof, $saved->proofmessageid);
        self::assertEquals($proof, $saved->throughmessageid);
        self::assertNull($saved->aftermessageid);
        self::assertEquals($later, $opened->aftermessageid);
        self::assertNull($opened->proofmessageid);
        self::assertNull($opened->throughmessageid);
    }

    /** @return array<string,int> Точные идентификаторы источника текстовой истории. */
    private function speaking_source(): array {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $this->create_assignment_activity();
        $nodes = $this->publish_assignment_revision([
            ['paired', 'task', null, true],
            ['old-personal', 'task', null, true],
        ]);
        [$author, $partner] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$author, $partner]);
        $saved = $this->apply_assignment($this->assignment_command($nodes['paired'], 'pair', [$groupid]));
        self::assertSame('saved', $saved['status']);
        $assignmentid = (int) $saved['bindings'][0]['assignmentid'];
        $chatid = $this->source_chat($nodes['paired'], 'joint', $assignmentid);
        $this->source_opening($chatid, $assignmentid);
        $proof = $this->source_text($chatid, $author, '$@NULL@$', 'a', 1);
        $peerproof = $this->source_text($chatid, $partner, 'Граница первого сохранения', 'b', 1);
        $this->source_text($chatid, $author, 'Продолжение после границы', 'c', 1);
        $oldchatid = $this->source_chat($nodes['old-personal'], 'individual', $author);
        $foreignproof = $this->source_text($oldchatid, $author, 'Диалог прежней редакции', 'd', null);
        $firstattempt = $this->source_work($nodes['paired'], $author, $chatid, $assignmentid, 1, null, $proof, $peerproof);
        $this->source_work($nodes['paired'], $partner, $chatid, $assignmentid, 1, null, $peerproof, $peerproof);
        $this->source_work($nodes['paired'], $author, $chatid, $assignmentid, 2, $peerproof, null, null);
        $DB->set_field('smoothlingua_grppass', 'timecomplete', time(), ['assignmentid' => $assignmentid, 'passno' => 1]);
        $DB->set_field('smoothlingua_spchat', 'publishedthroughid', $peerproof, ['id' => $chatid]);
        $DB->insert_record('smoothlingua_spnotify', [
            'messageid' => $proof, 'recipientid' => $partner, 'cmid' => $this->cmid, 'status' => 'present',
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $this->publish_assignment_revision([['paired', 'task', null, true]], 2);
        $DB->set_field('smoothlingua_grpassign', 'timeclosed', time(), ['id' => $assignmentid]);
        $DB->delete_records('smoothlingua_groupbind', ['assignmentid' => $assignmentid]);
        $this->setAdminUser();
        if (empty($USER->email)) {
            \core\user::update_user((object) ['id' => $USER->id, 'email' => 'restore-test@example.invalid'], false);
            $this->setAdminUser();
        }

        return compact('author', 'partner', 'assignmentid', 'chatid', 'proof', 'peerproof', 'foreignproof', 'firstattempt')
            + ['nodeid' => $nodes['paired'], 'oldnodeid' => $nodes['old-personal']];
    }

    /** Записывает чат для стабильной ноды в нужном контексте. */
    private function source_chat(int $nodeid, string $type, int $ownerid): int {
        global $DB;

        return (int) $DB->insert_record('smoothlingua_spchat', [
            'nodeid' => $nodeid, 'ownertype' => $type, 'ownerid' => $ownerid, 'timecreated' => time(),
        ]);
    }

    /** Записывает первый снимок ролей того же сохранённого состава. */
    private function source_opening(int $chatid, int $assignmentid): void {
        global $DB;

        $DB->insert_record('smoothlingua_spmsg', [
            'chatid' => $chatid, 'userid' => null, 'authornick' => '', 'kind' => 'system', 'passno' => 1,
            'systemkind' => 'initial', 'operationkey' => 'roles:1', 'timecreated' => time(),
            'body' => roles::encode(cycle::speaking_role_snapshot($assignmentid, 1)),
        ]);
    }

    /** Записывает точное содержимое сообщений так, как оно хранится после отправки. */
    private function source_text(int $chatid, int $userid, string $text, string $tokenpart, ?int $passno): int {
        global $DB;

        $token = str_repeat($tokenpart, 32);
        return (int) $DB->insert_record('smoothlingua_spmsg', [
            'chatid' => $chatid, 'userid' => $userid, 'authornick' => fullname(\core_user::get_user($userid)),
            'kind' => 'text', 'body' => $text, 'passno' => $passno, 'operationkey' => "user:$userid:$token",
            'timecreated' => time(),
        ]);
    }

    /** Записывает синтетические байты голосовой записи без речи и проверяемые архивные метаданные. */
    private function source_voice(int $chatid, int $userid, string $nickname): string {
        global $DB;

        $token = str_repeat('b', 32);
        $messageid = $DB->insert_record('smoothlingua_spmsg', [
            'chatid' => $chatid, 'userid' => $userid, 'authornick' => $nickname, 'kind' => 'voice', 'body' => null,
            'operationkey' => "user:$userid:$token", 'timecreated' => time(),
        ]);
        $bytes = "synthetic-voice\x01";
        $DB->insert_record('smoothlingua_spvoice', [
            'messageid' => $messageid, 'mimetype' => 'audio/webm', 'codec' => 'opus', 'durationms' => 20,
            'sizebytes' => strlen($bytes), 'contenthash' => hash('sha256', $bytes), 'payload' => $bytes,
        ]);
        return $bytes;
    }

    /** Записывает принятую попытку или открытый повтор с точными границами чата. */
    private function source_work(
        int $nodeid,
        int $userid,
        int $chatid,
        int $assignmentid,
        int $attemptno,
        ?int $after,
        ?int $proof,
        ?int $through,
    ): int {
        global $DB;

        $now = time();
        $attemptid = (int) $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $userid, 'attemptno' => $attemptno, 'iscomplete' => (int) ($proof !== null),
            'timesubmitted' => $proof === null ? null : $now, 'timecreated' => $now, 'timemodified' => $now,
            'contentversion' => 1,
        ]);
        $DB->insert_record('smoothlingua_grpwork', ['attemptid' => $attemptid, 'assignmentid' => $assignmentid, 'passno' => 1]);
        $DB->insert_record('smoothlingua_spwork', [
            'attemptid' => $attemptid, 'chatid' => $chatid, 'aftermessageid' => $after,
            'proofmessageid' => $proof, 'throughmessageid' => $through,
        ]);
        return $attemptid;
    }

    /** Читает XML только из рабочего каталога штатного Backup. */
    private function speaking_archive_xml(string $directory): \SimpleXMLElement {
        $file = make_backup_temp_directory($directory) . "/activities/smoothlingua_{$this->cmid}/smoothlingua.xml";
        $xml = simplexml_load_file($file, options: LIBXML_NONET);
        self::assertInstanceOf(\SimpleXMLElement::class, $xml);
        return $xml;
    }

    /** Заменяет ровно одну ссылку на неверное доказательство или искажает признак истории. */
    private function damage_speaking_archive(string $directory, string $damage, array $source): void {
        $file = make_backup_temp_directory($directory) . "/activities/smoothlingua_{$this->cmid}/smoothlingua.xml";
        $xml = new \DOMDocument();
        self::assertTrue($xml->load($file, LIBXML_NONET));
        $xpath = new \DOMXPath($xml);
        if ($damage === 'falsehistory') {
            $nodes = $xpath->query('/activity/smoothlingua/historyincluded');
            $value = '0';
        } else {
            $nodes = $xpath->query('//proofmessageid[text()="' . $source['proof'] . '"]');
            $value = (string) $source[$damage];
        }
        self::assertCount(1, $nodes);
        $nodes->item(0)->textContent = $value;
        self::assertNotFalse($xml->save($file));
    }

    /** Проверяет перенесённый граф и уменьшение срезов при известном пропуске пользователя. */
    private function assert_restored_speaking(int $courseid, array $source, bool $omitted): void {
        global $DB;
        $lessonid = $DB->get_field('smoothlingua_lesson', 'id', ['courseid' => $courseid], MUST_EXIST);
        $nodeid = (int) $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $lessonid, 'sourcekey' => hash('sha256', 'paired'),
        ], MUST_EXIST);
        $chat = $DB->get_record('smoothlingua_spchat', ['nodeid' => $nodeid, 'ownertype' => 'joint'], '*', MUST_EXIST);
        self::assertNotEquals($source['nodeid'], $nodeid);
        self::assertNotEquals($source['chatid'], $chat->id);
        self::assertNotEquals($source['assignmentid'], $chat->ownerid);
        $assignment = $DB->get_record('smoothlingua_grpassign', ['id' => $chat->ownerid], '*', MUST_EXIST);
        self::assertNotNull($assignment->timeclosed);
        self::assertFalse($DB->record_exists('smoothlingua_groupbind', ['assignmentid' => $assignment->id]));
        $messages = array_values($DB->get_records('smoothlingua_spmsg', ['chatid' => $chat->id], 'id'));
        self::assertCount($omitted ? 3 : 4, $messages);
        self::assertSame('initial', $messages[0]->systemkind);
        $proof = $messages[1];
        self::assertSame('$@NULL@$', $proof->body);
        self::assertSame('user:' . $source['author'] . ':' . str_repeat('a', 32), $proof->operationkey);
        self::assertNotEquals($source['proof'], $proof->id);
        $last = $messages[count($messages) - 1];
        self::assertSame('Продолжение после границы', $last->body);
        $through = $omitted ? $proof->id : $messages[2]->id;
        if ($omitted) {
            self::assertNull($chat->publishedthroughid);
        } else {
            self::assertSame('Граница первого сохранения', $messages[2]->body);
            self::assertEquals($through, $chat->publishedthroughid);
        }
        $this->assert_speaking_works($nodeid, (int) $chat->id, $source, (int) $proof->id, (int) $through, $omitted);
        $this->assert_historical_personal_chat((int) $lessonid, $source);
    }

    /** Сохранённая сдача и черновик остаются связаны с собственными сообщениями, попытками и составом. */
    private function assert_speaking_works(
        int $nodeid,
        int $chatid,
        array $source,
        int $proof,
        int $through,
        bool $omitted,
    ): void {
        global $DB;
        $key = ['nodeid' => $nodeid, 'userid' => $source['author']];
        $first = $DB->get_record('smoothlingua_attempt', $key + ['attemptno' => 1], '*', MUST_EXIST);
        $draft = $DB->get_record('smoothlingua_attempt', $key + ['attemptno' => 2], '*', MUST_EXIST);
        self::assertNotEquals($source['firstattempt'], $first->id);
        $saved = $DB->get_record('smoothlingua_spwork', ['attemptid' => $first->id, 'chatid' => $chatid], '*', MUST_EXIST);
        $opened = $DB->get_record('smoothlingua_spwork', ['attemptid' => $draft->id, 'chatid' => $chatid], '*', MUST_EXIST);
        self::assertNull($saved->aftermessageid);
        self::assertEquals($proof, $saved->proofmessageid);
        self::assertEquals($through, $saved->throughmessageid);
        self::assertEquals($through, $opened->aftermessageid);
        self::assertNull($opened->proofmessageid);
        self::assertNull($opened->throughmessageid);
        self::assertSame(!$omitted, $DB->record_exists('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $source['partner'],
        ]));
    }

    /** Прежняя нода без размещения сохраняет индивидуальный чат автора. */
    private function assert_historical_personal_chat(int $lessonid, array $source): void {
        global $DB;
        $past = (int) $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $lessonid, 'sourcekey' => hash('sha256', 'old-personal'),
        ], MUST_EXIST);
        self::assertNotEquals($source['oldnodeid'], $past);
        self::assertFalse($DB->record_exists('smoothlingua_nodecontent', ['nodeid' => $past]));
        $chat = $DB->get_record('smoothlingua_spchat', [
            'nodeid' => $past, 'ownertype' => 'individual', 'ownerid' => $source['author'],
        ], '*', MUST_EXIST);
        $message = $DB->get_record('smoothlingua_spmsg', ['chatid' => $chat->id], '*', MUST_EXIST);
        self::assertNotEquals($source['foreignproof'], $message->id);
        self::assertSame('Диалог прежней редакции', $message->body);
        self::assertNull($message->passno);
    }

    /** @return array{int,int,int} Автор принятой попытки, назначение и владелец учебной работы. */
    private function source_assignment(): array {
        global $DB;

        $nodes = $this->publish_assignment_revision([
            ['block', 'variants', null],
            ['north', 'variant', 'block', null, self::BRANCH_TITLE_PREFIX . 'North'],
            ['north-work', 'question', 'north', null, 'Northern question'],
            ['south', 'variant', 'block', null, self::BRANCH_TITLE_PREFIX . 'South'],
            ['south-work', 'question', 'south', null, 'Southern question'],
        ]);
        $this->author_checked_question($nodes['north-work']);
        $this->author_checked_question($nodes['south-work']);
        [$author, $partner] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$author, $partner], ['name' => 'Source speakers']);
        $saved = $this->apply_assignment($this->assignment_command($nodes['block'], 'pair', [$groupid]));
        self::assertSame('saved', $saved['status']);
        $assignmentid = $saved['bindings'][0]['assignmentid'];
        $branchid = (int) $DB->get_field('smoothlingua_grprole', 'branchnodeid', [
            'assignmentid' => $assignmentid, 'userid' => $author,
        ], MUST_EXIST);
        $sourceid = $branchid === $nodes['north'] ? 'north-work' : 'south-work';
        $this->submit_joint_question($author, $assignmentid, $nodes['block'], $branchid, $nodes[$sourceid], $sourceid);
        return [$author, $assignmentid, $nodes[$sourceid]];
    }

    /** Добавляет один проверяемый ответ к вопросу в назначаемой ветви. */
    private function author_checked_question(int $nodeid): void {
        global $DB;
        $placement = ['nodeid' => $nodeid, 'contentid' => $this->contentid];
        $placementid = $DB->get_field('smoothlingua_nodecontent', 'id', $placement, MUST_EXIST);
        $DB->set_field('smoothlingua_nodecontent', 'checkable', 1, $placement);
        // Общая фикстура сохраняет авторский заголовок вопроса на позиции 0.
        $dataid = $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $placementid, 'sortindex' => 1, 'datatype' => 'text', 'datarole' => 'body',
            'textvalue' => 'Enter the answer.', 'hint' => '',
        ]);
        $DB->insert_record('smoothlingua_answerkey', [
            'dataid' => $dataid, 'sortindex' => 0, 'answertext' => 'answer',
        ]);
    }

    /** Сдаёт ответ в фактически назначенную ветвь через плеер. */
    private function submit_joint_question(
        int $author,
        int $assignmentid,
        int $block,
        int $branch,
        int $nodeid,
        string $sourceid,
    ): void {
        global $DB, $PAGE;
        $previouspage = $PAGE;
        try {
            $PAGE = new \moodle_page();
            $this->setUser($author);
            $cm = $this->assignment_cm($author);
            $request = page_view::parse_request([
                'pageid' => 'Page', 'variant' => "$block.$branch", 'assignment' => "$block.$assignmentid",
            ]);
            $opened = page_view::prepare($cm, $cm->context, $author, $request, openview: true);
            self::assertNotNull($opened['viewnonce']);
            $page = $opened['page'];
            $result = submission::execute(snapshot::read($cm, $cm->context, $author, true), [
                'operation' => 'submit', 'page' => $page['locator'], 'contentid' => $this->contentid, 'ownerid' => $nodeid,
                'assignmentid' => $assignmentid, 'passno' => 1, 'viewnonce' => $opened['viewnonce'],
                'workversion' => 0, 'requestid' => bin2hex(random_bytes(16)),
                'managedchoices' => [['blockid' => $block, 'branchid' => $branch, 'viewkey' => $page['viewkeys'][$block]]],
                'freechoices' => [],
                'input' => [['nodeid' => $sourceid, 'values' => [['inputindex' => 1, 'textvalue' => 'answer']]]],
            ]);
            self::assertSame('accepted', $result['state'], var_export($result, true));
            self::assertSame(1, $result['outcome']['correctunits']);
            self::assertTrue($DB->record_exists('smoothlingua_attemptpart', ['attemptid' => (int) $result['attemptid']]));
        } finally {
            $PAGE = $previouspage;
        }
    }

    /** Упаковывает настоящий MBZ курса вместе с данными пользователей и группами Moodle. */
    private function backup_course_with_history(bool $users = true, bool $userinfo = true, bool $anonymize = false): stored_file {
        global $USER;

        $controller = new backup_controller(
            backup::TYPE_1COURSE,
            $this->courseid,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
        );
        try {
            $plan = $controller->get_plan();
            $plan->get_setting('users')->set_value($users);
            $plan->get_setting('groups')->set_value(true);
            if ($anonymize) {
                $plan->get_setting('anonymize')->set_value(true);
            }
            $local = $plan->get_setting('smoothlingua_' . $this->cmid . '_userinfo');
            if ($users) {
                $local->set_value($userinfo);
            }
            self::assertSame($users && $userinfo, (bool) $local->get_value());
            $controller->execute_plan();
            $archive = $controller->get_results()['backup_destination'];
            self::assertInstanceOf(stored_file::class, $archive);
            return get_file_storage()->create_file_from_storedfile([
                'contextid' => user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
                'itemid' => file_get_unused_draft_itemid(), 'filepath' => '/', 'filename' => 'joint-assignment.mbz',
            ], $archive);
        } finally {
            $controller->destroy();
        }
    }

    /** Восстанавливает тот же полный архив независимым планом Moodle. */
    private function restore_course(stored_file $archive, int $author, bool $withmapping, bool $invalidpass = false): int {
        $targetid = (int) $this->getDataGenerator()->create_course(['format' => 'topics'])->id;
        $tempdir = $this->extract_course_archive($archive, $targetid);
        if ($invalidpass) {
            $this->damage_joint_pass(make_backup_temp_directory($tempdir));
        }
        $this->restore_course_directory($tempdir, $targetid, $withmapping ? null : $author);
        return $targetid;
    }

    /** Распаковывает архив в отдельную рабочую область плана восстановления. */
    private function extract_course_archive(stored_file $archive, int $targetid): string {
        global $USER;

        $tempdir = restore_controller::get_tempdir_name($targetid, $USER->id);
        $path = make_backup_temp_directory($tempdir);
        self::assertNotFalse($archive->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $path));
        return $tempdir;
    }

    /** Запускает план с необязательным пропуском mapping или истории конкретной активности. */
    private function restore_course_directory(
        string $tempdir,
        int $targetid,
        ?int $omitauthor = null,
        bool $userinfo = true,
    ): void {
        global $DB, $USER;

        $controller = new restore_controller(
            $tempdir,
            $targetid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_EXISTING_ADDING,
        );
        try {
            if (!$userinfo) {
                $controller->get_plan()->get_setting('smoothlingua_' . $this->cmid . '_userinfo')->set_value(false);
            }
            $controller->execute_precheck();
            self::assertArrayNotHasKey('errors', $controller->get_precheck_results());
            if ($omitauthor !== null) {
                $restoreid = $controller->get_restoreid();
                $mapping = restore_dbops::get_backup_ids_record($restoreid, 'user', $omitauthor);
                self::assertSame($omitauthor, (int) ($mapping->newitemid ?? 0));
                $this->omit_author_mapping($restoreid, $omitauthor);
            }
            $controller->execute_plan();
        } finally {
            if ($DB->get_manager()->table_exists('backup_ids_temp')) {
                restore_controller_dbops::drop_restore_temp_tables($controller->get_restoreid());
            }
            $controller->destroy();
        }
    }

    /** Закрытый проход не может ссылаться на номер, которого нет в архивном составе. */
    private function damage_joint_pass(string $path): void {
        $filename = $path . "/activities/smoothlingua_{$this->cmid}/smoothlingua.xml";
        $xml = new \DOMDocument();
        self::assertTrue($xml->load($filename, LIBXML_NONET));
        $passes = (new \DOMXPath($xml))->query('/activity/smoothlingua/lesson/attempts/attempt[workkind="joint"]/passno');
        self::assertCount(1, $passes);
        $pass = $passes->item(0);
        self::assertSame('1', $pass->textContent);
        $pass->textContent = '2';
        self::assertNotFalse($xml->save($filename));
    }

    /** Удаляет завершившую проверку копию штатным Moodle callback. */
    private function delete_restored_lesson(int $courseid): void {
        global $DB;

        $instanceid = $DB->get_field('smoothlingua', 'id', ['course' => $courseid], MUST_EXIST);
        $cm = get_coursemodule_from_instance('smoothlingua', $instanceid, $courseid, false, MUST_EXIST);
        formatactions::cm($courseid)->delete((int) $cm->id);
    }

    /** Убирает только Moodle mapping автора после precheck, сохраняя исходный XML целым. */
    private function omit_author_mapping(string $restoreid, int $author): void {
        global $DB;

        $DB->delete_records('backup_ids_temp', ['backupid' => $restoreid, 'itemname' => 'user', 'itemid' => $author]);
        restore_dbops::reset_backup_ids_cached();
        self::assertFalse(restore_dbops::get_backup_ids_record($restoreid, 'user', $author));
    }

    /** @return array{assignmentid:int,lessonid:int} Закрытый экземпляр и восстановленный урок. */
    private function restored_assignment(int $courseid): array {
        global $DB;

        $lessonid = (int) $DB->get_field('smoothlingua_lesson', 'id', ['courseid' => $courseid], MUST_EXIST);
        $nodeid = (int) $DB->get_field('smoothlingua_node', 'id', [
            'lessonid' => $lessonid, 'sourcekey' => hash('sha256', 'block'),
        ], MUST_EXIST);
        $config = $DB->get_record('smoothlingua_groupcfg', ['nodeid' => $nodeid], '*', MUST_EXIST);
        self::assertSame('restore_reassignment', $config->reason);
        self::assertSame('pair', $config->variantmode);
        $binding = $DB->get_record('smoothlingua_groupbind', ['cfgid' => $config->id], '*', MUST_EXIST);
        self::assertNull($binding->assignmentid);
        self::assertSame('restore_reassignment', $binding->reason);
        self::assertTrue($DB->record_exists('groups', ['id' => $binding->groupid, 'courseid' => $courseid]));
        $historical = $DB->get_record('smoothlingua_grpassign', ['cfgid' => $config->id], '*', MUST_EXIST);
        self::assertNotNull($historical->timeclosed);
        self::assertSame((int) $binding->groupid, (int) $historical->groupid);

        return ['assignmentid' => (int) $historical->id, 'lessonid' => $lessonid];
    }

    /** Проверяет, что перенесённая попытка осталась у автора и принадлежит закрытому проходу. */
    private function assert_joint_attempt(array $restored, int $author, int $originalworknode): void {
        global $DB;

        $attempt = $DB->get_record_sql(
            'SELECT a.*
              FROM {smoothlingua_attempt} a
              JOIN {smoothlingua_node} n ON n.id = a.nodeid
             WHERE n.lessonid = :lessonid',
            ['lessonid' => $restored['lessonid']],
            MUST_EXIST,
        );
        self::assertNotSame($originalworknode, (int) $attempt->nodeid);
        self::assertSame($author, (int) $attempt->userid);
        self::assertSame(1, (int) $attempt->iscomplete);
        self::assertNotNull($attempt->timesubmitted);
        $joint = $DB->get_record('smoothlingua_grpwork', ['attemptid' => $attempt->id], '*', MUST_EXIST);
        self::assertSame($restored['assignmentid'], (int) $joint->assignmentid);
        self::assertSame(1, (int) $joint->passno);
        self::assertNotNull($attempt->reviewsnapshot);
        self::assertTrue($DB->record_exists('smoothlingua_attemptpart', ['attemptid' => $attempt->id]));
        $response = $DB->get_record('smoothlingua_response', [
            'attemptid' => $attempt->id, 'nodeid' => $attempt->nodeid,
        ], '*', MUST_EXIST);
        self::assertSame(1, (int) $response->correctunits);
        self::assertSame(1, (int) $response->totalunits);
        $value = $DB->get_record('smoothlingua_responsevalue', ['responseid' => $response->id], '*', MUST_EXIST);
        self::assertSame('answer', text_storage::decode($value->textvalue));
        self::assertNull($value->textformat);
    }

    /** Снимок закрытой роли сохраняет исходную подпись точно, включая зарезервированное начало строки. */
    private function assert_restored_branch_titles(int $assignmentid): void {
        global $DB;

        $roles = $DB->get_records_sql(
            'SELECT r.id, n.sourceid, r.branchname
               FROM {smoothlingua_grprole} r
               JOIN {smoothlingua_node} n ON n.id = r.branchnodeid
              WHERE r.assignmentid = :assignmentid
           ORDER BY r.roleindex',
            ['assignmentid' => $assignmentid],
        );
        $labels = [];
        foreach ($roles as $role) {
            $labels[$role->sourceid] = text_storage::decode($role->branchname);
        }
        self::assertSame([
            'north' => self::BRANCH_TITLE_PREFIX . 'North',
            'south' => self::BRANCH_TITLE_PREFIX . 'South',
        ], $labels);
    }

    /** Проверяет отсутствие ложной личной попытки и зависимых записей при отсутствии автора. */
    private function assert_unmapped_author_has_no_work(array $restored, int $author): void {
        global $DB;

        $lesson = ['lessonid' => $restored['lessonid']];
        foreach (['smoothlingua_attempt', 'smoothlingua_response'] as $table) {
            self::assertFalse($DB->record_exists_sql(
                "SELECT 1 FROM {{$table}} w JOIN {smoothlingua_node} n ON n.id = w.nodeid WHERE n.lessonid = :lessonid",
                $lesson,
            ), $table);
        }
        self::assertFalse($DB->record_exists('smoothlingua_grpwork', ['assignmentid' => $restored['assignmentid']]));
        self::assertFalse($DB->record_exists('smoothlingua_grprole', [
            'assignmentid' => $restored['assignmentid'], 'userid' => $author,
        ]));
        self::assertSame(1, $DB->count_records('smoothlingua_grprole', ['assignmentid' => $restored['assignmentid']]));
    }
}
