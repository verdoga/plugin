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

use context_module;
use core_courseformat\formatactions;
use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use core_user;
use mod_smoothlingua\local\review\confirmation;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\local\review\intake;
use mod_smoothlingua\local\review\result;
use mod_smoothlingua\local\speaking\speaking_fixture;
use mod_smoothlingua\task\dispatch_review_notices;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;
use ZipArchive;

require_once(__DIR__ . '/../local/speaking/speaking_fixture.php');

/**
 * Проверяет принадлежность квитанции, экспорт и точечную очистку Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
#[CoversClass(review::class)]
final class review_notice_privacy_test extends provider_testcase {
    use speaking_fixture;

    /** @var string Компонент в запросах Privacy. */
    private const string COMPONENT = 'mod_smoothlingua';

    /** Определяет существенные поля квитанции и разрешимые строки Privacy API. */
    public function test_review_notice_privacy_metadata(): void {
        $this->resetAfterTest();
        $tables = [];
        foreach (provider::get_metadata(new collection(self::COMPONENT))->get_collection() as $item) {
            if ($item instanceof database_table) {
                $tables[$item->get_name()] = $item;
            }
        }
        self::assertArrayHasKey('smoothlingua_reviewnotice', $tables);
        $notice = $tables['smoothlingua_reviewnotice'];
        $strings = get_string_manager();
        self::assertTrue($strings->string_exists($notice->get_summary(), self::COMPONENT));
        $declared = $notice->get_privacy_fields();
        foreach (['workid', 'attemptid', 'recipientid', 'kind', 'status', 'notificationid', 'timecreated'] as $field) {
            self::assertArrayHasKey($field, $declared);
            self::assertTrue($strings->string_exists($declared[$field], self::COMPONENT));
        }
    }

    /** Выборочное стирание действует в одном контексте и сохраняет Core-историю. */
    public function test_subject_export_and_erasure_are_scoped_to_one_context(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $CFG->noemailever = true;
        $this->create_assignment_activity(NOGROUPS);
        [$author, $other] = $this->assignment_users(2);
        $firstcontext = context_module::instance($this->cmid);
        $node = $this->prepare_lesson();
        $authorattempt = $this->confirm_submission($author, $node);
        $otherattempt = $this->confirm_submission($other, $node);
        $this->create_assignment_activity(NOGROUPS);
        self::assertTrue($this->getDataGenerator()->enrol_user($author, $this->courseid, 'student'));
        $secondcontext = context_module::instance($this->cmid);
        $secondattempt = $this->confirm_submission($author, $this->prepare_lesson());

        \core\cron::setup_user();
        $this->redirectMessages();
        (new dispatch_review_notices())->execute();
        $this->assert_own_notice_export($firstcontext, $author, $authorattempt);

        $this->setAdminUser();
        $coreid = $this->notice_row($authorattempt)->notificationid;
        provider::delete_data_for_users(new approved_userlist($firstcontext, self::COMPONENT, [$author]));
        self::assertFalse($DB->record_exists('smoothlingua_reviewnotice', ['attemptid' => $authorattempt]));
        self::assertTrue($DB->record_exists('notifications', ['id' => $coreid]));
        self::assertSame('handedoff', $this->notice_row($otherattempt)->status);
        self::assertSame('handedoff', $this->notice_row($secondattempt)->status);

        provider::delete_data_for_all_users_in_context($firstcontext);
        self::assertFalse($DB->record_exists('smoothlingua_reviewnotice', ['attemptid' => $otherattempt]));
        self::assertSame('handedoff', $this->notice_row($secondattempt)->status);
        formatactions::cm($this->courseid)->delete($this->cmid);
        self::assertFalse($DB->record_exists('smoothlingua_reviewnotice', ['attemptid' => $secondattempt]));
    }

    /** Сверяет предметные границы выгрузки строки с реальной квитанцией Core. */
    private function assert_own_notice_export(context_module $context, int $author, int $attempt): void {
        global $DB;
        $own = $this->notice_row($attempt);
        self::assertSame('handedoff', $own->status);
        self::assertGreaterThan(0, (int) $own->notificationid);
        $contextids = array_map('intval', provider::get_contexts_for_userid($author)->get_contextids());
        self::assertEqualsCanonicalizing([$context->id, context_module::instance($this->cmid)->id], $contextids);
        $users = new userlist($context, self::COMPONENT);
        provider::get_users_in_context($users);
        self::assertContains($author, $users->get_userids());

        $DB->set_field('smoothlingua_reviewnotice', 'diagnostic', 'processor_failure', ['id' => $own->id]);
        $this->setAdminUser();
        $user = core_user::get_user($author, '*', MUST_EXIST);
        writer::setup_real_writer_instance();
        provider::export_user_data(new approved_contextlist($user, self::COMPONENT, [$context->id]));
        $exported = $this->exported_notices($context);
        self::assertCount(1, $exported);
        [$receipt] = $exported;
        self::assertSame($attempt, $receipt['attemptid']);
        self::assertSame((int) $own->notificationid, $receipt['notificationid']);
        self::assertSame(get_string('messageprovider:teacherreviewcompleted', self::COMPONENT), $receipt['kind']);
        self::assertSame(get_string('privacy:reviewnoticehandedoff', self::COMPONENT), $receipt['status']);
        self::assertArrayNotHasKey('diagnostic', $receipt);
        self::assertNotContains('processor_failure', $receipt);
    }

    /**
     * Читает квитанции из локализованного раздела штатного ZIP-экспорта.
     *
     * @return list<array<string, mixed>> Сохранённые в JSON данные квитанций.
     */
    private function exported_notices(context_module $context): array {
        $file = writer::with_context($context)->finalise_content();
        $title = get_string('privacy:reviewnotices', self::COMPONENT);
        $directory = clean_param(shorten_filename($title, MAX_FILENAME_SIZE, true), PARAM_PATH);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($file));
        $receipts = [];
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $path = $zip->getNameIndex($index);
                self::assertIsString($path);
                $segments = explode('/', $path);
                if (count($segments) < 3 || end($segments) !== 'data.json' || $segments[count($segments) - 3] !== $directory) {
                    continue;
                }
                $data = $zip->getFromIndex($index);
                self::assertIsString($data);
                $receipts[] = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
            }
        } finally {
            $zip->close();
        }
        return $receipts;
    }

    /** Публикует одну речевую задачу и включает учительскую проверку. */
    private function prepare_lesson(): int {
        self::assertTrue(course_settings::save($this->courseid, false, true, $this->teacherid, [
            'peerreviewenabled' => false,
            'teacherreviewenabled' => false,
        ]));
        return $this->publish_assignment_revision([['review-privacy', 'task', null, true]])['review-privacy'];
    }

    /** Сдаёт настоящую попытку и подтверждает её исходной учительской позицией. */
    private function confirm_submission(int $author, int $node): int {
        $sent = $this->send($author, $node, 'My privacy test work.');
        $done = $this->act($author, $node, $this->done_command(), chatid: (int) $sent['scope']['chat']->id);
        self::assertSame('applied', $done['status']);
        $accepted = intake::accept_attempt($done['recordid']);
        self::assertContains($accepted['status'], ['accepted', 'replayed']);
        $this->setUser($this->teacherid);
        $cm = $this->assignment_cm();
        $form = result::for_review($cm, $this->teacherid, $accepted['reviewid'], 'teacher');
        self::assertNotNull($form);
        $receipt = confirmation::confirm($cm, $this->teacherid, $accepted['reviewid'], 'teacher', '', $form['operationkey']);
        self::assertSame('accepted', $receipt['status']);
        return $done['recordid'];
    }

    /** Читает точную квитанцию попытки. */
    private function notice_row(int $attempt): stdClass {
        global $DB;
        return $DB->get_record('smoothlingua_reviewnotice', ['attemptid' => $attempt], '*', MUST_EXIST);
    }
}
