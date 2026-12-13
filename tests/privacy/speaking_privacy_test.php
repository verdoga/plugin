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

namespace mod_smoothlingua\privacy;

use core\context\module;
use core_courseformat\formatactions;
use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use mod_smoothlingua\local\assignment\assignment_fixture;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\content\cleanup;
use mod_smoothlingua\local\speaking\roles;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

/**
 * Проверяет границы личных данных и удаления текстовой истории.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
#[CoversClass(cleanup::class)]
final class speaking_privacy_test extends provider_testcase {
    use assignment_fixture;

    /** @var string Компонент, указанный в одобрении. */
    private const string COMPONENT = 'mod_smoothlingua';
    /** @var string Сообщение автора, чьи данные удаляются. */
    private const string REMOVED_TEXT = 'Личный ответ первого автора';
    /** @var string Сообщение участника, чья работа сохраняется. */
    private const string RETAINED_TEXT = 'Личный ответ второго автора';

    /** Готовит нативные удаления без архива сервиса корзины. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        set_config('coursebinenable', 0, 'tool_recyclebin');
        set_config('categorybinenable', 0, 'tool_recyclebin');
    }

    /** Проверяет объявления новых субъектных данных и наличие языковых описаний. */
    public function test_speaking_tables_declare_privacy_fields(): void {
        $expected = [
            'smoothlingua_spchat' => ['ownerid', 'ownertype', 'publishedthroughid'],
            'smoothlingua_spmsg' => ['userid', 'authornick', 'body'],
            'smoothlingua_spvoice' => ['payload', 'contenthash'],
            'smoothlingua_spwork' => ['attemptid', 'aftermessageid', 'proofmessageid', 'throughmessageid'],
            'smoothlingua_spnotify' => ['recipientid', 'status', 'notificationid'],
        ];
        $collection = provider::get_metadata(new collection(self::COMPONENT));
        $strings = get_string_manager();
        foreach ($collection->get_collection() as $type) {
            if (!$type instanceof database_table || !isset($expected[$type->get_name()])) {
                continue;
            }
            $name = $type->get_name();
            self::assertTrue($strings->string_exists($type->get_summary(), self::COMPONENT), $name);
            $fields = $type->get_privacy_fields();
            foreach ($expected[$name] as $field) {
                self::assertArrayHasKey($field, $fields, "$name.$field");
                self::assertTrue($strings->string_exists($fields[$field], self::COMPONENT), "$name.$field");
            }
            unset($expected[$name]);
        }
        self::assertSame([], $expected);
    }

    /** Стирание субъекта сохраняет собственное доказательство участника и срез его работы. */
    public function test_privacy_repairs_surviving_boundaries_and_role_snapshot(): void {
        global $DB;
        $data = $this->joint_history();
        $context = module::instance($this->cmid);
        $removed = \core_user::get_user($data['removedid'], '*', MUST_EXIST);
        self::assertEquals([$context->id], provider::get_contexts_for_userid($data['removedid'])->get_contextids());
        $users = new userlist($context, self::COMPONENT);
        provider::get_users_in_context($users);
        self::assertEqualsCanonicalizing(
            [$data['removedid'], $data['keptid'], $this->teacherid],
            $users->get_userids(),
        );

        $this->setAdminUser();
        $approved = new approved_contextlist($removed, self::COMPONENT, [$context->id]);
        provider::delete_data_for_user($approved);
        provider::delete_data_for_user($approved);
        self::assertFalse($DB->record_exists('smoothlingua_spmsg', ['id' => $data['removedmessageid']]));
        self::assertFalse($DB->record_exists('smoothlingua_attempt', ['id' => $data['removedattemptid']]));
        self::assertFalse($DB->record_exists('smoothlingua_spwork', ['attemptid' => $data['removedattemptid']]));
        self::assertFalse($DB->record_exists('smoothlingua_spnotify', ['id' => $data['receiptid']]));
        self::assertTrue($DB->record_exists('smoothlingua_spmsg', ['id' => $data['laterid']]));
        self::assertEquals($data['keptmessageid'], $DB->get_field(
            'smoothlingua_spchat', 'publishedthroughid', ['id' => $data['chatid']], MUST_EXIST,
        ));
        $this->assert_surviving_work($data);
        self::assertSame([], provider::get_contexts_for_userid($data['removedid'])->get_contextids());

        provider::delete_data_for_all_users_in_context($context);
        provider::delete_data_for_all_users_in_context($context);
        foreach (['smoothlingua_spchat', 'smoothlingua_spmsg', 'smoothlingua_spwork', 'smoothlingua_spnotify'] as $table) {
            self::assertFalse($DB->record_exists($table, []), $table);
        }
        self::assertTrue($DB->record_exists('smoothlingua_node', ['id' => $data['nodeid']]));
    }

    /** Экспорт одобренного контекста содержит собственный текст и скрывает чужой и токен повтора. */
    public function test_export_excludes_peer_body_and_operation_key(): void {
        $data = $this->joint_history();
        $context = module::instance($this->cmid);
        $this->setAdminUser();
        $kept = \core_user::get_user($data['keptid'], '*', MUST_EXIST);

        writer::setup_real_writer_instance();
        provider::export_user_data(new approved_contextlist($kept, self::COMPONENT, [$context->id]));
        $filename = writer::with_context($context)->finalise_content();
        $contents = $this->exported_json($filename);
        self::assertStringContainsString(self::RETAINED_TEXT, $contents);
        self::assertStringNotContainsString(self::REMOVED_TEXT, $contents);
        self::assertStringNotContainsString(str_repeat('f', 32), $contents);
    }

    /** Урок удаляет свою историю, а удаление курса убирает также настройку общих результатов. */
    public function test_native_activity_and_course_delete_own_speaking_rows(): void {
        global $DB;
        $data = $this->joint_history();
        $firstcourseid = $this->courseid;
        $firstcmid = $this->cmid;
        $firstcfg = $DB->insert_record('smoothlingua_coursecfg', [
            'courseid' => $firstcourseid, 'commonresultsenabled' => 1,
        ]);
        $control = $this->joint_history();
        $secondcfg = $DB->insert_record('smoothlingua_coursecfg', [
            'courseid' => $this->courseid, 'commonresultsenabled' => 1,
        ]);

        $this->setAdminUser();
        formatactions::cm($firstcourseid)->delete($firstcmid);
        $this->assert_history_present($data, false);
        $this->assert_history_present($control, true);
        self::assertTrue($DB->record_exists('smoothlingua_coursecfg', ['id' => $firstcfg]));
        self::assertTrue(delete_course(get_course($this->courseid), false, false));
        $this->assert_history_present($control, false);
        self::assertFalse($DB->record_exists('smoothlingua_coursecfg', ['id' => $secondcfg]));
        self::assertTrue($DB->record_exists('smoothlingua_coursecfg', ['id' => $firstcfg]));
    }

    /** Индивидуальный чат без попытки на прежней ноде остаётся учебной записью и выявляется Privacy. */
    public function test_personal_history_before_first_attempt_is_discoverable(): void {
        global $DB;
        $this->create_assignment_activity(NOGROUPS);
        $nodeid = $this->assignment_node('past-speaking', true);
        [$userid] = $this->assignment_users(1);
        self::assertFalse(cleanup::has_teaching_records($this->lessonid));
        $chatid = (int) $DB->insert_record('smoothlingua_spchat', [
            'nodeid' => $nodeid, 'ownertype' => 'individual', 'ownerid' => $userid, 'timecreated' => 100,
        ]);
        $messageid = $this->text_message($chatid, $userid, self::RETAINED_TEXT, 'f', null);
        $context = module::instance($this->cmid);
        self::assertTrue(cleanup::has_teaching_records($this->lessonid));
        self::assertEquals([$context->id], provider::get_contexts_for_userid($userid)->get_contextids());
        $users = new userlist($context, self::COMPONENT);
        provider::get_users_in_context($users);
        self::assertEquals([$userid], $users->get_userids());

        $this->setAdminUser();
        $approved = new approved_contextlist(\core_user::get_user($userid, '*', MUST_EXIST), self::COMPONENT, [$context->id]);
        provider::delete_data_for_user($approved);
        self::assertFalse($DB->record_exists('smoothlingua_spmsg', ['id' => $messageid]));
        self::assertFalse($DB->record_exists('smoothlingua_spchat', ['id' => $chatid]));
        self::assertFalse(cleanup::has_teaching_records($this->lessonid));
    }

    /** @return array<string,int> Связи чата, сообщений и работ до удаления. */
    private function joint_history(): array {
        global $DB;

        $this->create_assignment_activity(VISIBLEGROUPS);
        $nodeid = $this->publish_assignment_revision([['speak', 'task', null, true]])['speak'];
        [$removedid, $keptid] = $this->assignment_users(2);
        $groupid = $this->assignment_group([$removedid, $keptid]);
        $saved = $this->apply_assignment($this->assignment_command($nodeid, 'pair', [$groupid], true));
        self::assertSame('saved', $saved['status']);
        $assignmentid = (int) $saved['bindings'][0]['assignmentid'];
        $chatid = (int) $DB->insert_record('smoothlingua_spchat', [
            'nodeid' => $nodeid, 'ownertype' => 'joint', 'ownerid' => $assignmentid, 'timecreated' => 100,
        ]);
        $systemid = $this->initial_roles($chatid, $assignmentid);
        $keptmessageid = $this->text_message($chatid, $keptid, self::RETAINED_TEXT, 'f', 1);
        $removedmessageid = $this->text_message($chatid, $removedid, self::REMOVED_TEXT, 'e', 1);
        $laterid = $this->text_message($chatid, $keptid, 'Поздний ответ', 'b', 1);
        $DB->set_field('smoothlingua_spchat', 'publishedthroughid', $removedmessageid, ['id' => $chatid]);

        $keptattemptid = $this->work($nodeid, $keptid, $assignmentid, $chatid, 1, null, $keptmessageid, $removedmessageid);
        $removedattemptid = $this->work($nodeid, $removedid, $assignmentid, $chatid, 1, null, $removedmessageid, $removedmessageid);
        $draftid = $this->work($nodeid, $keptid, $assignmentid, $chatid, 2, $removedmessageid, null, null);
        $receiptid = (int) $DB->insert_record('smoothlingua_spnotify', [
            'messageid' => $removedmessageid, 'recipientid' => $keptid, 'cmid' => $this->cmid,
            'status' => 'pending', 'timecreated' => 130, 'timemodified' => 130,
        ]);

        return compact(
            'nodeid', 'removedid', 'keptid', 'chatid', 'systemid', 'keptmessageid', 'removedmessageid', 'laterid',
            'keptattemptid', 'removedattemptid', 'draftid', 'receiptid',
        );
    }

    /** Записывает начальный снимок действительного назначения. */
    private function initial_roles(int $chatid, int $assignmentid): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_spmsg', [
            'chatid' => $chatid, 'userid' => null, 'authornick' => '', 'kind' => 'system',
            'body' => roles::encode(cycle::speaking_role_snapshot($assignmentid, 1)),
            'passno' => 1, 'systemkind' => 'initial', 'operationkey' => 'roles:1', 'timecreated' => 100,
        ]);
    }

    /** Записывает пользовательский текст с устойчивым ключом отправки. */
    private function text_message(int $chatid, int $userid, string $text, string $tokenpart, ?int $passno): int {
        global $DB;
        $token = str_repeat($tokenpart, 32);
        return (int) $DB->insert_record('smoothlingua_spmsg', [
            'chatid' => $chatid, 'userid' => $userid, 'authornick' => fullname(\core_user::get_user($userid)),
            'kind' => 'text', 'body' => $text, 'passno' => $passno, 'operationkey' => "user:$userid:$token",
            'timecreated' => 110,
        ]);
    }

    /** Записывает сохранённую попытку или открытый черновик прохода. */
    private function work(
        int $nodeid,
        int $userid,
        int $assignmentid,
        int $chatid,
        int $number,
        ?int $after,
        ?int $proof,
        ?int $through,
    ): int {
        global $DB;
        $attemptid = (int) $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $userid, 'attemptno' => $number, 'iscomplete' => (int) ($proof !== null),
            'timesubmitted' => $proof === null ? null : 120, 'timecreated' => 120, 'timemodified' => 120,
        ]);
        $DB->insert_record('smoothlingua_grpwork', [
            'attemptid' => $attemptid, 'assignmentid' => $assignmentid, 'passno' => 1,
        ]);
        $DB->insert_record('smoothlingua_spwork', [
            'attemptid' => $attemptid, 'chatid' => $chatid, 'aftermessageid' => $after,
            'proofmessageid' => $proof, 'throughmessageid' => $through,
        ]);
        return $attemptid;
    }

    /** Проверяет собственное доказательство, верхнюю границу и сохранённый снимок роли. */
    private function assert_surviving_work(array $data): void {
        global $DB;
        $work = $DB->get_record('smoothlingua_spwork', ['attemptid' => $data['keptattemptid']], '*', MUST_EXIST);
        self::assertEquals($data['keptmessageid'], $work->proofmessageid);
        self::assertEquals($data['keptmessageid'], $work->throughmessageid);
        $draft = $DB->get_record('smoothlingua_spwork', ['attemptid' => $data['draftid']], '*', MUST_EXIST);
        self::assertEquals($data['keptmessageid'], $draft->aftermessageid);
        self::assertNull($draft->proofmessageid);
        self::assertNull($draft->throughmessageid);
        $body = $DB->get_field('smoothlingua_spmsg', 'body', ['id' => $data['systemid']], MUST_EXIST);
        $snapshot = roles::decode($body);
        self::assertSame([$data['keptid']], array_column($snapshot['roles'], 'userid'));
    }

    /** Сверяет существование каждого звена собственного графа урока. */
    private function assert_history_present(array $data, bool $present): void {
        global $DB;
        self::assertSame($present, $DB->record_exists('smoothlingua_spchat', ['id' => $data['chatid']]));
        self::assertSame($present, $DB->record_exists('smoothlingua_spmsg', ['id' => $data['keptmessageid']]));
        self::assertSame($present, $DB->record_exists('smoothlingua_spwork', ['attemptid' => $data['draftid']]));
        self::assertSame($present, $DB->record_exists('smoothlingua_spnotify', ['id' => $data['receiptid']]));
    }

    /** Читает экспортированные JSON-данные независимо от языка имён каталогов. */
    private function exported_json(string $filename): string {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($filename));
        try {
            $entries = [];
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = $zip->getNameIndex($index);
                if ($name !== false && basename($name) === 'data.json') {
                    $entries[] = $zip->getFromIndex($index);
                }
            }
            self::assertNotEmpty($entries);
            return implode("\n", $entries);
        } finally {
            $zip->close();
        }
    }
}
