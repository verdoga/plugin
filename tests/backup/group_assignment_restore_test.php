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
use core\task\manager;
use core_courseformat\formatactions;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\speaking\roles;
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
require_once(__DIR__ . '/../local/assignment/assignment_fixture.php');

/**
 * Проверяет восстановление совместной истории и обязательное переназначение группы в архиве v3.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\backup_smoothlingua_activity_structure_step::class)]
#[CoversClass(\restore_smoothlingua_activity_structure_step::class)]
final class group_assignment_restore_test extends \advanced_testcase {
    use assignment_fixture;

    /** @var string Авторская подпись начинается со служебного префикса хранилища. */
    private const string BRANCH_TITLE_PREFIX = '~smoothlingua:b64~';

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

    /** Штатный перенос v3 использует новые ID и действующие настройки включения истории. */
    #[DataProvider('speaking_history_options')]
    public function test_native_v3_speaking_text_history(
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
        self::assertSame('3', (string) $xml->smoothlingua->archiveversion);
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

    /** @return array<string,array{string}> Порча ссылки или заголовка истории архива v3. */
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
        [$author, $partner] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$author, $partner], ['name' => 'Source speakers']);
        $saved = $this->apply_assignment($this->assignment_command($nodes['block'], 'pair', [$groupid]));
        self::assertSame('saved', $saved['status']);
        $assignmentid = $saved['bindings'][0]['assignmentid'];
        $branchid = (int) $DB->get_field('smoothlingua_grprole', 'branchnodeid', [
            'assignmentid' => $assignmentid, 'userid' => $author,
        ], MUST_EXIST);
        $sourceid = $branchid === $nodes['north'] ? 'north-work' : 'south-work';
        $this->record_joint_attempt($author, $assignmentid, $nodes[$sourceid]);
        return [$author, $assignmentid, $nodes[$sourceid]];
    }

    /** Сохраняет принятый ответ с точной связью назначения и номера прохода. */
    private function record_joint_attempt(int $author, int $assignmentid, int $nodeid): void {
        global $DB;

        $accepted = time();
        $attemptid = $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $author, 'attemptno' => 1, 'iscomplete' => 1,
            'timecreated' => $accepted, 'timemodified' => $accepted, 'timesubmitted' => $accepted,
        ]);
        $DB->insert_record('smoothlingua_response', [
            'attemptid' => $attemptid, 'nodeid' => $nodeid, 'inputkind' => 'question',
            'timecreated' => $accepted, 'timemodified' => $accepted,
        ]);
        $DB->insert_record('smoothlingua_grpwork', ['attemptid' => $attemptid, 'assignmentid' => $assignmentid, 'passno' => 1]);
        $DB->set_field('smoothlingua_grppass', 'timecomplete', $accepted, [
            'assignmentid' => $assignmentid, 'passno' => 1, 'userid' => $author,
        ]);
    }

    /** Упаковывает настоящий MBZ курса вместе с данными пользователей и группами Moodle. */
    private function backup_course_with_history(bool $users = true, bool $userinfo = true): stored_file {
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

    /** Освобождает глобальный исходный ID перед повторным восстановлением того же архива. */
    private function delete_restored_lesson(int $courseid): void {
        global $DB;

        $instanceid = $DB->get_field('smoothlingua', 'id', ['course' => $courseid], MUST_EXIST);
        $cm = get_coursemodule_from_instance('smoothlingua', $instanceid, $courseid, false, MUST_EXIST);
        formatactions::cm($courseid)->delete((int) $cm->id);
    }

    /** Убирает только Moodle mapping автора после precheck, сохраняя исходный XML v3 целым. */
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
        self::assertTrue($DB->record_exists('smoothlingua_response', ['attemptid' => $attempt->id, 'nodeid' => $attempt->nodeid]));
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
