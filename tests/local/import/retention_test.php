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

namespace mod_smoothlingua\local\import;

use mod_smoothlingua\fixture_data;
use core\context\module;
use core\context\system;
use core\lock\file_lock_factory;
use core\lock\lock_config;
use core\task\manager;
use file_system_filedir;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\multifill_preparation;
use mod_smoothlingua\privacy\provider;
use mod_smoothlingua\task\process_import_piece;
use mod_smoothlingua\task\purge_import_logs;
use mod_smoothlingua\task\recover_imports;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Throwable;

require_once(__DIR__ . '/../../fixture_data.php');

/**
 * Проверки ежедневной очистки журналов импорта через штатную задачу.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(purge_import_logs::class)]
#[CoversClass(retention::class)]
final class retention_test extends \advanced_testcase {
    /** @var int Момент чтения настройки и расчёта порога. */
    private const int NOW = 1800000000;

    /** @var int Различает отправки одного автора. */
    private int $draftid = 0;

    /** Группы очистки должны действительно фиксироваться между вызовами. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $this->mock_clock_with_frozen(self::NOW);
        set_config('task_logretention', 28 * DAYSECS);
    }

    /**
     * Создаёт историю, пригодную к очистке, если не переопределены поля защиты.
     *
     * @param array<string, mixed> $fields Поля конкретной истории.
     */
    private function job(array $fields = []): int {
        global $DB, $USER;
        return (int) $DB->insert_record('smoothlingua_import', $fields + [
            'userid' => $USER->id, 'draftitemid' => ++$this->draftid, 'zipname' => 'sample.zip', 'zipbytes' => 80,
            'phase' => 'cleaning', 'status' => 'done', 'timecreated' => 1, 'timemodified' => 2,
            'timefinished' => 3, 'timecleaned' => 4, 'errorcode' => 'importio', 'errorparams' => '{}',
            'errormessage' => 'retention diagnostic',
        ]);
    }

    /** Записывает план раздела владельца. */
    private function scope(int $jobid): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_imp_scope', [
            'importid' => $jobid, 'kind' => 'root', 'sortindex' => 0, 'status' => 'resolved',
        ]);
    }

    /** Записывает план существующего или уже удалённого урока. */
    private function plan(int $jobid, int $scopeid, string $sourceid, ?int $lessonid = null): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_imp_lesson', [
            'importid' => $jobid, 'planscopeid' => $scopeid, 'lessonid' => $lessonid,
            'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid), 'entryname' => 'lesson.json',
            'version' => 1, 'title' => 'Lesson', 'linecount' => 1, 'sourcecreatedat' => '2025-01-01T00:00:00Z',
            'sortindex' => 0, 'status' => 'published', 'timepublished' => 2,
        ]);
    }

    /** Создаёт квитанцию с диагностикой и отдельным номером порции. */
    private function piece(int $jobid, int $index = 0, ?int $assetid = null): int {
        global $DB;
        return (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $jobid, 'sortindex' => $index, 'phase' => 'cleanasset', 'status' => 'done',
            'timemodified' => 2, 'assetid' => $assetid, 'errorcode' => 'importio', 'errorparams' => '{}',
        ]);
    }

    /** Возвращает штатную диагностику пропущенных заданий. */
    private function execute(?purge_import_logs $task = null): string {
        ob_start();
        try {
            ($task ?? new purge_import_logs())->execute();
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /** Снимок всех собственных строк истории для проверки частичного или полного сохранения. */
    private function journal(int $jobid): array {
        global $DB;
        return [
            $DB->get_record('smoothlingua_import', ['id' => $jobid]),
            $DB->get_records('smoothlingua_imp_piece', ['importid' => $jobid], 'id'),
            $DB->get_records('smoothlingua_imp_lesson', ['importid' => $jobid], 'id'),
            $DB->get_records('smoothlingua_imp_scope', ['importid' => $jobid], 'id'),
        ];
    }

    /** Штатная регистрация сохраняет восстановление и добавляет включённую ежедневную очистку. */
    public function test_task_registration_and_default_schedule(): void {
        $this->assertInstanceOf(recover_imports::class, manager::get_scheduled_task(recover_imports::class));
        $installed = manager::get_scheduled_task(purge_import_logs::class);
        $this->assertInstanceOf(purge_import_logs::class, $installed);
        $this->assertEquals(0, $installed->get_disabled());
        $this->assertSame('Clean up SmoothLingua import logs', $installed->get_name());
        $declared = manager::get_default_scheduled_task(purge_import_logs::class, false);
        $this->assertInstanceOf(purge_import_logs::class, $declared);
        $this->assertSame('R', $declared->get_minute());
        $this->assertSame('3', (string) $declared->get_hour());
        $this->assertSame('*', $declared->get_day());
        $this->assertSame('*', $declared->get_month());
        $this->assertSame('*', $declared->get_day_of_week());
    }

    /** Для каждого терминального статуса обе границы независимы, NULL и неподтверждённое время защищены. */
    public function test_strict_cutoff_and_workflow_guards(): void {
        global $DB;
        unset_config('task_logretention');
        $cutoff = self::NOW - 28 * DAYSECS;
        $expected = [];
        $removed = [];
        foreach (['done', 'failed'] as $status) {
            $fields = ['status' => $status, 'timefinished' => $cutoff - 1, 'timecleaned' => $cutoff - 1];
            $removed[] = $this->job($fields);
            foreach (['timefinished', 'timecleaned'] as $name) {
                foreach ([$cutoff, $cutoff + 1, 0, -1, null] as $protected) {
                    $expected[] = $this->job([$name => $protected] + $fields);
                }
            }
            foreach ([$cutoff, null] as $both) {
                $expected[] = $this->job(['timefinished' => $both, 'timecleaned' => $both] + $fields);
            }
            foreach (['activepieceid' => 1, 'choicescopeid' => 1, 'pendingaction' => 'choose'] as $name => $value) {
                $expected[] = $this->job([$name => $value] + $fields);
            }
        }
        foreach (['queued', 'running', 'retrying', 'awaitingchoice'] as $status) {
            $expected[] = $this->job(['status' => $status, 'terminaltarget' => 'failed']);
        }
        $this->execute();
        $actual = $DB->get_records('smoothlingua_import', [], 'id', 'id');
        $this->assertSame($expected, array_keys($actual));
        foreach ($removed as $jobid) {
            $this->assertSame([false, [], [], []], $this->journal($jobid));
        }
        $this->assertFalse(get_config('core', 'task_logretention'));
    }

    /** При повторе того же объекта настройки срока и явный ноль немедленно вступают в силу. */
    public function test_effective_seconds_change_between_runs(): void {
        $task = new purge_import_logs();
        $near = $this->job(['timecleaned' => self::NOW - 5]);
        $equal = $this->job(['timefinished' => self::NOW]);
        foreach ([28 * DAYSECS, 5] as $duration) {
            set_config('task_logretention', $duration);
            $this->execute($task);
            $this->assertNotFalse($this->journal($near)[0]);
        }
        set_config('task_logretention', '0');
        $this->execute($task);
        $this->assertSame([false, [], [], []], $this->journal($near));
        $this->assertNotFalse($this->journal($equal)[0]);
        $this->assertSame('0', (string) get_config('core', 'task_logretention'));
    }

    /** Некорректный срок виден вызывающему и оставляет журнал и настройку целыми. */
    public function test_invalid_config_rejects_cleanup(): void {
        $jobid = $this->job();
        $before = $this->journal($jobid);
        foreach (['', '-1', 'invalid', PHP_INT_MAX . '0'] as $invalid) {
            set_config('task_logretention', $invalid);
            $error = null;
            try {
                $this->execute();
            } catch (\Exception $error) {
                // Проверяем штатный диагностируемый отказ и состояние БД после выхода.
            }
            $this->assertInstanceOf(\Exception::class, $error);
            $this->assertNotSame('', $error->getMessage());
            $this->assertEquals($before, $this->journal($jobid));
            $this->assertSame($invalid, (string) get_config('core', 'task_logretention'));
        }
    }

    /** Рабочие области с файлом, подкаталогом или единственной корневой записью сохраняют точного владельца. */
    public function test_file_api_guards_zip_and_receipt_until_area_removed(): void {
        $storage = get_file_storage();
        $systemid = system::instance()->id;
        $protected = [];
        foreach (['importzip', 'importasset'] as $area) {
            foreach (['/', '/nested/', 'file'] as $kind) {
                $jobid = $this->job();
                $itemid = $area === 'importzip' ? $jobid : $jobid + 70000;
                $this->piece($jobid, assetid: $area === 'importasset' ? $itemid : null);
                $files = $storage->get_area_files($systemid, 'mod_smoothlingua', $area, $itemid, '', true, 0, 0, 1);
                $this->assertSame([], $files);
                if ($kind === 'file') {
                    $file = $storage->create_file_from_string([
                        'contextid' => $systemid, 'component' => 'mod_smoothlingua', 'filearea' => $area,
                        'itemid' => $itemid, 'filepath' => '/', 'filename' => 'payload.bin',
                    ], 'shared bytes');
                } else {
                    $file = $storage->create_directory($systemid, 'mod_smoothlingua', $area, $itemid, $kind);
                }
                if ($kind === '/') {
                    $roots = $storage->get_area_files($systemid, 'mod_smoothlingua', $area, $itemid, '', true, 0, 0, 1);
                    $this->assertCount(1, $roots);
                    $this->assertSame('/', reset($roots)->get_filepath());
                    $this->assertSame('.', reset($roots)->get_filename());
                }
                $protected[] = [$area, $itemid, $file->get_id(), $jobid, $this->journal($jobid), $kind];
            }
        }
        $eligible = $this->job();
        $output = $this->execute();
        $this->assertSame([false, [], [], []], $this->journal($eligible));
        foreach ($protected as [$area, $itemid, $fileid, $jobid, $before, $kind]) {
            $this->assertStringContainsString((string) $jobid, $output);
            $this->assertEquals($before, $this->journal($jobid));
            $this->assertNotFalse($storage->get_file_by_id($fileid));
            if ($kind === '/') {
                $roots = $storage->get_area_files($systemid, 'mod_smoothlingua', $area, $itemid, '', true, 0, 0, 1);
                $this->assertCount(1, $roots);
                $this->assertEquals($fileid, reset($roots)->get_id());
            }
            $storage->delete_area_files($systemid, 'mod_smoothlingua', $area, $itemid);
            $this->assertSame([], $storage->get_area_files($systemid, 'mod_smoothlingua', $area, $itemid, '', true, 0, 0, 1));
        }
        $this->execute();
        foreach ($protected as [, , , $jobid]) {
            $this->assertSame([false, [], [], []], $this->journal($jobid));
        }
    }

    /** Все типы входящих ссылок из чужого журнала. */
    public static function foreign_pointer_provider(): array {
        return [
            'активная порция' => ['job', 'activepieceid', 'piece'],
            'снимок порции' => ['piece', 'snapshotpieceid', 'piece'],
            'урок порции' => ['piece', 'importlessonid', 'plan'],
            'раздел выбора' => ['job', 'choicescopeid', 'scope'],
            'раздел порции' => ['piece', 'planscopeid', 'scope'],
            'раздел плана урока' => ['plan', 'planscopeid', 'scope'],
            'родитель раздела' => ['scope', 'parentid', 'scope'],
        ];
    }

    /** Источник противоречивой ссылки сохраняет как свою строку, так и полную историю цели. */
    #[DataProvider('foreign_pointer_provider')]
    public function test_foreign_pointer_protects_owner_until_repaired(string $from, string $field, string $to): void {
        global $DB;
        $job = $this->job();
        $other = $this->job(['status' => 'running']);
        $ids = [];
        foreach ([$job, $other] as $id) {
            $scope = $this->scope($id);
            $ids[$id] = [
                'job' => $id, 'scope' => $scope, 'piece' => $this->piece($id), 'plan' => $this->plan($id, $scope, 'x'),
            ];
        }
        $tables = [
            'job' => 'smoothlingua_import', 'scope' => 'smoothlingua_imp_scope',
            'plan' => 'smoothlingua_imp_lesson', 'piece' => 'smoothlingua_imp_piece',
        ];
        $table = $tables[$from];
        $source = ['id' => $ids[$other][$from]];
        $original = $DB->get_field($table, $field, $source, MUST_EXIST);
        if ($from === 'plan') {
            // В целевом разделе позицию 0 уже занимает собственный план кандидата.
            $DB->set_field($table, 'sortindex', 1, $source);
        }
        $DB->set_field($table, $field, $ids[$job][$to], $source);
        $before = $this->journal($job);
        $foreign = $this->journal($other);
        $this->assertStringContainsString((string) $job, $this->execute());
        $this->assertEquals($before, $this->journal($job));
        $this->assertEquals($foreign, $this->journal($other));
        $DB->set_field($table, $field, $original, $source);
        $repaired = $this->journal($other);
        $this->execute();
        $this->assertSame([false, [], [], []], $this->journal($job));
        $this->assertEquals($repaired, $this->journal($other));
    }

    /** Занятая первая страница обоих статусов не блокирует вторую и становится доступна после полного обхода. */
    public function test_busy_course_cursor_and_upper_bound(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $tail = [];
        foreach (['done', 'failed'] as $status) {
            for ($i = 0; $i < 50; $i++) {
                $this->job(['courseid' => $courseid, 'status' => $status]);
            }
            $tail[] = $this->job(['status' => $status]);
        }
        $lock = deletion_fence::lock_course($courseid, 0, 300);
        $this->assertNotFalse($lock);
        try {
            $this->execute();
            $this->assertEquals(102, $DB->count_records('smoothlingua_import'));
            $new = $this->job();
            $this->execute();
            foreach ($tail as $id) {
                $this->assertFalse($this->journal($id)[0]);
            }
            $this->assertNotFalse($this->journal($new)[0]);
            $this->assertFalse(deletion_fence::lock_course($courseid, 0, 300));
            $this->assertEquals(101, $DB->count_records('smoothlingua_import'));
        } finally {
            $lock->release();
        }
        $this->execute();
        $this->assertEquals(1, $DB->count_records('smoothlingua_import'));
        $this->assertNotFalse($this->journal($new)[0]);
        $this->execute();
        $this->assertEquals(0, $DB->count_records('smoothlingua_import'));
    }

    /** Допуск ста групп считается раздельно, а нерассмотренный хвост короткой страницы остаётся доступен. */
    public function test_group_budget_preserves_the_unvisited_tail(): void {
        global $DB;
        $tail = [];
        foreach (['done', 'failed'] as $status) {
            for ($i = 0; $i < 26; $i++) {
                $job = $this->job(['status' => $status]);
                $this->plan($job, $this->scope($job), 'lesson');
                $this->piece($job);
            }
            $tail[$job] = $this->journal($job);
        }
        $this->execute();
        $remaining = $DB->get_records('smoothlingua_import', [], 'id', 'id');
        $this->assertSame(array_keys($tail), array_keys($remaining));
        foreach ($tail as $id => $before) {
            $this->assertEquals($before, $this->journal($id));
        }
        $this->execute();
        foreach (array_keys($tail) as $id) {
            $this->assertSame([false, [], [], []], $this->journal($id));
        }
    }

    /** Четыре подтверждённые группы оставляют точный остаток под защитой нового срока и позднего файла. */
    public function test_large_history_rechecks_cutoff_and_new_payload_on_retry(): void {
        global $DB;
        $jobid = $this->job(['timefinished' => self::NOW - 3, 'timecleaned' => self::NOW - 2]);
        $assetid = 80001;
        $pieceid = $this->piece($jobid, assetid: $assetid);
        for ($i = 1; $i <= 800; $i++) {
            $this->piece($jobid, $i);
        }
        $scope = $this->scope($jobid);
        $this->plan($jobid, $scope, 'large');
        set_config('task_logretention', 0);
        $this->execute();
        $remaining = $this->journal($jobid);
        $this->assertNotFalse($remaining[0]);
        $this->assertSame([$pieceid], array_keys($remaining[1]));
        $this->assertCount(1, $remaining[2]);
        $this->assertCount(1, $remaining[3]);
        set_config('task_logretention', 4);
        $this->execute();
        $this->assertEquals($remaining, $this->journal($jobid));
        $storage = get_file_storage();
        $systemid = system::instance()->id;
        $directory = $storage->create_directory($systemid, 'mod_smoothlingua', 'importasset', $assetid, '/');
        set_config('task_logretention', 0);
        $this->assertStringContainsString((string) $jobid, $this->execute());
        $this->assertEquals($remaining, $this->journal($jobid));
        $this->assertNotFalse($storage->get_file_by_id($directory->get_id()));
        $storage->delete_area_files($systemid, 'mod_smoothlingua', 'importasset', $assetid);
        $taskid = queue::enqueue($pieceid);
        $this->execute();
        $this->assertSame([false, [], [], []], $this->journal($jobid));
        worker::run($pieceid, $taskid, hrtime(true) + 1_000_000_000);
        $this->execute();
        $this->assertSame([false, [], [], []], $this->journal($jobid));
        $this->assertFalse($DB->record_exists('smoothlingua_imp_piece', ['id' => $pieceid]));
    }

    /** Связывает опубликованную ревизию со своим планом и штатным элементом курса. */
    private function publication(int $jobid, int $courseid, string $sourceid): stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $lessonid = (int) $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourceid' => $sourceid, 'sourcekey' => identity::lesson_key($sourceid),
        ]);
        $planid = $this->plan($jobid, $this->scope($jobid), $sourceid, $lessonid);
        $contentid = (int) $DB->insert_record('smoothlingua_content', [
            'lessonid' => $lessonid, 'importlessonid' => $planid, 'version' => 1, 'formatversion' => '1.0',
            'renderformat' => 'multifill', 'title' => 'Lesson', 'linecount' => 1,
            'sourcecreatedat' => '2025-01-01T00:00:00Z', 'status' => 'published',
        ]);
        $DB->set_field('smoothlingua_lesson', 'currentcontentid', $contentid, ['id' => $lessonid]);
        $instanceid = $DB->insert_record('smoothlingua', [
            'course' => $courseid, 'lessonid' => $lessonid, 'name' => $sourceid,
            'introformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 2,
        ]);
        $cmid = (int) add_course_module((object) [
            'course' => $courseid, 'instance' => $instanceid,
            'module' => $DB->get_field('modules', 'id', ['name' => 'smoothlingua'], MUST_EXIST),
        ]);
        course_add_cm_to_section($courseid, $cmid, 0);
        $DB->set_field('smoothlingua_imp_lesson', 'cmid', $cmid, ['id' => $planid]);
        return (object) compact('contentid', 'planid', 'lessonid', 'cmid');
    }

    /** Размещает реальное вложение в постоянном дереве с теми же байтами у соседнего урока. */
    private function attach_asset(stdClass $publication, string $png): \stored_file {
        global $DB;
        $pageid = $DB->insert_record('smoothlingua_page', [
            'contentid' => $publication->contentid, 'sourceid' => 'p', 'sourcekey' => hash('sha256', 'p'), 'sortindex' => 0,
        ]);
        $nodeid = $DB->insert_record('smoothlingua_node', [
            'lessonid' => $publication->lessonid, 'sourceid' => 'n', 'sourcekey' => hash('sha256', 'n'),
        ]);
        $placement = $DB->insert_record('smoothlingua_nodecontent', [
            'nodeid' => $nodeid, 'pageid' => $pageid, 'contentid' => $publication->contentid,
            'nodetype' => 'media', 'sortindex' => 0,
        ]);
        $dataid = $DB->insert_record('smoothlingua_data', [
            'nodecontentid' => $placement, 'sortindex' => 0, 'datarole' => 'body', 'datatype' => 'media', 'hint' => '',
        ]);
        $assetid = $DB->insert_record('smoothlingua_asset', [
            'dataid' => $dataid, 'filename' => 'asset.png', 'sourcefilename' => 'image.png',
            'mimetype' => 'image/png', 'contenthash' => sha1($png), 'filesize' => strlen($png),
        ]);
        return get_file_storage()->create_file_from_string([
            'contextid' => module::instance($publication->cmid)->id, 'component' => 'mod_smoothlingua',
            'filearea' => 'lessonasset', 'itemid' => $assetid, 'filepath' => '/', 'filename' => 'asset.png',
        ], $png);
    }

    /** Квитанция со ссылкой на вложение чужой публикации защищает журнал даже при пустой рабочей области. */
    public function test_foreign_published_asset_receipt_survives_until_repaired(): void {
        global $DB;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $candidate = $this->job(['courseid' => $courseid]);
        $owner = $this->job(['courseid' => $courseid, 'status' => 'running']);
        $eligible = $this->job(['courseid' => $courseid]);
        $publication = $this->publication($owner, $courseid, 'Foreign');
        $file = $this->attach_asset($publication, fixture_data::bytes('assets/retention.png'));
        $assetid = (int) $file->get_itemid();
        $receipt = $this->piece($candidate, assetid: $assetid);
        $storage = get_file_storage();
        $this->assertSame([], $storage->get_area_files(system::instance()->id, 'mod_smoothlingua', 'importasset', $assetid));
        $before = $this->journal($candidate);
        $foreign = $this->journal($owner);
        $revision = $DB->get_record('smoothlingua_content', ['id' => $publication->contentid], '*', MUST_EXIST);
        $this->execute();
        $this->assertEquals($before, $this->journal($candidate));
        $this->assertSame([false, [], [], []], $this->journal($eligible));
        $this->assertEquals($foreign, $this->journal($owner));
        $this->assertEquals($revision, $DB->get_record('smoothlingua_content', ['id' => $publication->contentid]));
        $this->assertNotFalse($storage->get_file_by_id($file->get_id()));

        $DB->set_field('smoothlingua_imp_piece', 'assetid', null, ['id' => $receipt]);
        $this->execute();
        $this->assertSame([false, [], [], []], $this->journal($candidate));
        $this->assertEquals($foreign, $this->journal($owner));
        $this->assertEquals($revision, $DB->get_record('smoothlingua_content', ['id' => $publication->contentid]));
        $stored = $storage->get_file_by_id($file->get_id());
        $this->assertNotFalse($stored);
        $this->assertSame($file->get_contenthash(), sha1($stored->get_content()));
    }

    /** Создаёт проверенные ответы двух студентов на ноду, исчезнувшую из публикуемого дерева. */
    private function historical_answers(int $lessonid, int $courseid): array {
        global $DB;
        $generator = $this->getDataGenerator();
        $nodeid = $DB->insert_record('smoothlingua_node', [
            'lessonid' => $lessonid, 'sourceid' => 'removed', 'sourcekey' => hash('sha256', 'removed'),
        ]);
        $students = [];
        foreach (fixture_data::cases('phpunit/import/retained-answers.json', ['first', 'second']) as $answer) {
            $userid = (int) $generator->create_user()->id;
            $students[] = $userid;
            $generator->enrol_user($userid, $courseid, 'student');
            $attemptid = $DB->insert_record('smoothlingua_attempt', [
                'nodeid' => $nodeid, 'userid' => $userid, 'attemptno' => 1, 'iscomplete' => 1,
                'timecreated' => 1, 'timemodified' => 2, 'timesubmitted' => 2,
            ]);
            $responseid = $DB->insert_record('smoothlingua_response', [
                'attemptid' => $attemptid, 'nodeid' => $nodeid, 'inputkind' => 'multifill',
                'correctunits' => 1, 'totalunits' => 1, 'timechecked' => 2, 'timecreated' => 1, 'timemodified' => 2,
            ]);
            $DB->insert_record('smoothlingua_responsevalue', [
                'responseid' => $responseid, 'sortindex' => 0, 'inputindex' => 1, 'textvalue' => $answer, 'iscorrect' => 1,
            ]);
        }
        $DB->insert_record('smoothlingua_speaking', ['nodeid' => $nodeid, 'assignedby' => $students[0], 'timeassigned' => 2]);
        return $students;
    }

    /** Снимок постоянных данных обоих уроков и двух независимых историй. */
    private function learning_rows(): array {
        global $DB;
        $rows = [];
        $tables = [
            'lesson', 'page', 'node', 'nodecontent', 'data', 'answerkey', 'asset',
            'attempt', 'response', 'responsevalue', 'speaking',
        ];
        foreach ($tables as $name) {
            $rows[$name] = $DB->get_records('smoothlingua_' . $name, [], 'id');
        }
        return $rows;
    }

    /** Системный staging связан через дерево, а постоянные файлы и история не зависят от журнала. */
    public function test_published_provenance_assets_and_privacy_contexts(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $courseid = (int) $generator->create_course()->id;
        $author = (int) $generator->create_user()->id;
        $old = $this->job(['courseid' => $courseid, 'userid' => $author]);
        $active = $this->job(['courseid' => $courseid, 'status' => 'running']);
        $lesson = $this->publication($old, $courseid, 'Published');
        $other = $this->publication($active, $courseid, 'Neighbour');
        $png = fixture_data::bytes('assets/retention.png');
        $first = $this->attach_asset($lesson, $png);
        $second = $this->attach_asset($other, $png);
        $this->assertSame($first->get_contenthash(), $second->get_contenthash());
        $students = $this->historical_answers($lesson->lessonid, $courseid);
        $systemid = system::instance()->id;
        $contexts = provider::get_contexts_for_userid($author)->get_contextids();
        $this->assertContains((int) $systemid, array_map('intval', $contexts));
        $moduleid = (int) module::instance($lesson->cmid)->id;
        $expected = $this->learning_rows();
        $content = $DB->get_records('smoothlingua_content', [], 'id');
        $storage = get_file_storage();
        $directory = $storage->create_directory($systemid, 'mod_smoothlingua', 'importasset', $first->get_itemid(), '/');
        $this->assertStringContainsString((string) $old, $this->execute());
        $this->assertNotFalse($storage->get_file_by_id($directory->get_id()));
        $this->assertEquals($content, $DB->get_records('smoothlingua_content', [], 'id'));
        $this->assertNotFalse($this->journal($old)[0]);
        $storage->delete_area_files($systemid, 'mod_smoothlingua', 'importasset', $first->get_itemid());

        foreach (['building', 'ready'] as $incomplete) {
            $DB->set_field('smoothlingua_content', 'status', $incomplete, ['id' => $lesson->contentid]);
            $before = $this->journal($old);
            $this->execute();
            $this->assertEquals($before, $this->journal($old));
        }
        $DB->set_field('smoothlingua_content', 'status', 'published', ['id' => $lesson->contentid]);

        // Живой previouscontentid своего плана сохраняет единственный локатор вытесненной публикации.
        $DB->set_field('smoothlingua_imp_lesson', 'previouscontentid', $other->contentid, ['id' => $lesson->planid]);
        $withlocator = $this->journal($old);
        $this->execute();
        $this->assertEquals($withlocator, $this->journal($old));
        $DB->set_field('smoothlingua_imp_lesson', 'previouscontentid', null, ['id' => $lesson->planid]);

        // Обратная ссылка чужого плана остаётся пригодной после отвязки provenance.
        $DB->set_field('smoothlingua_imp_lesson', 'previouscontentid', $lesson->contentid, ['id' => $other->planid]);
        $neighbour = $this->journal($active);
        $this->execute();
        $this->execute();
        $content[$lesson->contentid]->importlessonid = null;
        $this->assertEquals($content, $DB->get_records('smoothlingua_content', [], 'id'));
        $this->assertSame([false, [], [], []], $this->journal($old));
        $this->assertEquals($neighbour, $this->journal($active));
        $this->assertEquals($expected, $this->learning_rows());
        foreach ([$first, $second] as $file) {
            $stored = $storage->get_file_by_id($file->get_id());
            $this->assertNotFalse($stored);
            $this->assertSame($file->get_contenthash(), sha1($stored->get_content()));
        }
        $this->assertSame([], provider::get_contexts_for_userid($author)->get_contextids());
        foreach ($students as $student) {
            $this->assertContains($moduleid, array_map('intval', provider::get_contexts_for_userid($student)->get_contextids()));
        }
    }

    /** Удалённые вручную байты ZIP не мешают убрать локаторы и журнал, сохранив опубликованный урок. */
    public function test_confirmed_cleanup_purges_absent_workspace_and_zip_bytes(): void {
        global $CFG, $DB;
        $courseid = (int) $this->getDataGenerator()->create_course(['visible' => 0])->id;
        $jobid = $this->job([
            'courseid' => $courseid, 'mode' => 'replace', 'status' => 'running', 'phase' => 'checking',
            'timefinished' => null, 'timecleaned' => null, 'coursevisible' => 1,
        ]);
        $other = $this->job(['courseid' => $courseid, 'status' => 'paused']);
        $lesson = $this->publication($jobid, $courseid, 'Published from target');
        $png = file_get_contents($CFG->libdir . '/tests/fixtures/gd-logo.png');
        $this->assertIsString($png);
        $permanent = $this->attach_asset($lesson, $png);
        $this->piece($other);
        $neighbour = $this->journal($other);
        $cms = $DB->get_records('course_modules', ['course' => $courseid]);
        $task = $this->queue_old_copy($jobid);
        $this->remove_uploaded_bytes($jobid);
        $this->assertDirectoryDoesNotExist(workspace_path::job($jobid));

        $author = (int) get_admin()->id;
        $this->assertSame('accepted', workflow::pause($jobid, $author));
        $this->assertSame('accepted', workflow::request_cleanup($jobid, $author));
        $this->assertSame('stale', workflow::pause($jobid, $author));
        $this->assertSame('stale', workflow::request_cleanup($jobid, $author));
        $requested = $this->journal($jobid);
        $task->execute();
        $this->assertEquals($requested, $this->journal($jobid));

        $this->run_active_cleanup($jobid);
        $this->assert_verified_purging($jobid);
        $this->assertSame([], get_file_storage()->get_area_files(
            system::instance()->id,
            'mod_smoothlingua',
            'importzip',
            $jobid,
        ));
        $this->recover_until_removed($jobid);
        $task->execute();
        $this->assertSame([false, [], [], []], $this->journal($jobid));
        $this->assertEquals($neighbour, $this->journal($other));
        $this->assertEquals($cms, $DB->get_records('course_modules', ['course' => $courseid]));
        $this->assertSame(0, (int) $DB->get_field('course', 'visible', ['id' => $courseid], MUST_EXIST));
        $this->assert_published_asset_retained($lesson, $permanent);
    }

    /** При удалении журнала недавнего импорта cron соблюдает порции и продолжает с их сохранённой границы. */
    public function test_requested_history_purge_resumes_across_recovery_runs(): void {
        global $DB;
        $jobid = $this->job([
            'status' => 'purging', 'terminaltarget' => 'purged', 'nextcheck' => 1,
            'timefinished' => self::NOW - 1, 'timecleaned' => self::NOW - 2,
        ]);
        $other = $this->job(['status' => 'paused']);
        $this->piece($other);
        for ($index = 0; $index < 801; $index++) {
            $this->piece($jobid, $index);
        }
        $before = $this->journal($other);
        $this->execute();
        $this->assertSame(801, $DB->count_records('smoothlingua_imp_piece', ['importid' => $jobid]));

        recovery::run(hrtime(true) + 4_000_000_000);
        $remaining = $DB->count_records('smoothlingua_imp_piece', ['importid' => $jobid]);
        $this->assertGreaterThan(0, $remaining);
        $this->assertLessThan(801, $remaining);
        $this->assertTrue($DB->record_exists('smoothlingua_import', ['id' => $jobid, 'status' => 'purging']));
        $this->recover_until_removed($jobid);
        $this->assertSame([false, [], [], []], $this->journal($jobid));
        $this->assertEquals($before, $this->journal($other));
    }

    /** Истёкший дедлайн без удалённых групп оставляет историю для ограниченного повтора. */
    public function test_requested_purge_with_expired_deadline_is_deferred_without_progress(): void {
        $jobid = $this->job(['status' => 'purging', 'terminaltarget' => 'purged', 'nextcheck' => 1]);
        $this->piece($jobid);
        $before = $this->journal($jobid);
        $lock = lock_config::get_lock_factory('mod_smoothlingua_import')->get_lock('job:' . $jobid, 0, 15);
        $this->assertNotFalse($lock);
        try {
            $result = retention::purge_requested($before[0], hrtime(true) - 1);
            $this->assertSame('deferred', $result);
            $this->assertEquals($before, $this->journal($jobid));
        } finally {
            $lock->release();
        }
        $this->recover_until_removed($jobid);
        $this->assertSame([false, [], [], []], $this->journal($jobid));
    }

    /** Уборка сохраняет единственную копию вложения, пока постоянная область не восстановлена. */
    public function test_staged_published_asset_blocks_cleanup_until_permanent_copy_is_restored(): void {
        global $CFG;
        $author = (int) get_admin()->id;
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $jobid = $this->job([
            'courseid' => $courseid, 'mode' => 'replace', 'status' => 'running', 'phase' => 'checking',
            'timefinished' => null, 'timecleaned' => null,
        ]);
        $lesson = $this->publication($jobid, $courseid, 'Published with one copy');
        $storage = get_file_storage();
        $png = file_get_contents($CFG->libdir . '/tests/fixtures/gd-logo.png');
        $this->assertIsString($png);
        $permanent = $this->attach_asset($lesson, $png);
        $staged = $storage->create_file_from_storedfile([
            'contextid' => system::instance()->id, 'filearea' => 'importasset',
        ], $permanent);
        $permanent->delete();
        $this->queue_old_copy($jobid);

        $this->assertSame('accepted', workflow::pause($jobid, $author));
        $this->assertSame('accepted', workflow::request_cleanup($jobid, $author));
        $this->run_active_cleanup($jobid);
        $report = status_page::get($jobid, $author);
        $this->assertSame('cleanupblocked', $report['summary']['status']);
        $this->assertSame('blocked', $report['summary']['cleanupstate']);
        $this->assertSame('assetmismatch', $report['cleanupdiagnostic']['code']);
        $this->assertNull($report['timecleaned']);
        $before = $this->journal($jobid);
        recovery::run(hrtime(true) + 4_000_000_000);
        $this->assertEquals($before, $this->journal($jobid));
        $onlycopy = $storage->get_file_by_id($staged->get_id());
        $this->assertNotFalse($onlycopy);
        $this->assertSame($staged->get_contenthash(), sha1($onlycopy->get_content()));

        $repaired = $storage->create_file_from_storedfile([
            'contextid' => module::instance($lesson->cmid)->id, 'filearea' => 'lessonasset',
        ], $staged);
        $this->assertSame('accepted', workflow::request_cleanup($jobid, $author));
        $this->run_active_cleanup($jobid);
        $this->assert_verified_purging($jobid);
        $this->recover_until_removed($jobid);
        $this->assertFalse($storage->get_file_by_id($staged->get_id()));
        $this->assertSame([false, [], [], []], $this->journal($jobid));
        $this->assert_published_asset_retained($lesson, $repaired);
    }

    /** @return array<string, array{string}> Состояния с разрешённой паузой. */
    public static function active_cleanup_provider(): array {
        return [
            'ожидание очереди' => ['queued'],
            'работа' => ['running'],
            'повтор' => ['retrying'],
            'ожидание решения' => ['awaitingchoice'],
        ];
    }

    /** Прямой запрос при активной работе возвращает busy либо stale и ничего не отзывает. */
    #[DataProvider('active_cleanup_provider')]
    public function test_active_cleanup_request_preserves_worker_and_files(string $status): void {
        global $CFG, $DB;
        $waiting = $status === 'awaitingchoice';
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $jobid = $this->job([
            'courseid' => $courseid, 'mode' => 'replace', 'status' => $status,
            'phase' => $waiting ? 'planning' : 'checking', 'pendingaction' => $waiting ? 'course' : null,
            'timefinished' => null, 'timecleaned' => null,
        ]);
        $lesson = $this->publication($jobid, $courseid, 'Protected during active work');
        if (!$waiting) {
            $this->queue_old_copy($jobid);
        }
        $zip = get_file_storage()->create_file_from_string([
            'contextid' => system::instance()->id, 'component' => 'mod_smoothlingua', 'filearea' => 'importzip',
            'itemid' => $jobid, 'filepath' => '/', 'filename' => 'sample.zip',
        ], 'active zip bytes');
        $author = (int) get_admin()->id;
        $before = $this->journal($jobid);
        $queue = $DB->get_records('task_adhoc', ['component' => 'mod_smoothlingua'], 'id');
        $publication = $DB->get_record('smoothlingua_content', ['id' => $lesson->contentid], '*', MUST_EXIST);
        // Файловая фабрика проверяет конфликт двух дескрипторов в одном процессе PHPUnit.
        $originalfactory = $CFG->lock_factory ?? null;
        $CFG->lock_factory = file_lock_factory::class;
        $lock = false;
        try {
            $lock = lock_config::get_lock_factory('mod_smoothlingua_import')->get_lock('job:' . $jobid, 0, 15);
            $this->assertNotFalse($lock);
            $this->assertSame('busy', workflow::request_cleanup($jobid, $author));
            $this->assertEquals($before, $this->journal($jobid));
        } finally {
            $CFG->lock_factory = $originalfactory;
            if ($lock !== false) {
                $lock->release();
            }
        }
        $this->assertSame('stale', workflow::request_cleanup($jobid, $author));
        $this->assertEquals($before, $this->journal($jobid));
        $this->assertEquals($queue, $DB->get_records('task_adhoc', ['component' => 'mod_smoothlingua'], 'id'));
        $this->assertEquals($publication, $DB->get_record('smoothlingua_content', ['id' => $lesson->contentid]));
        $this->assertSame('active zip bytes', get_file_storage()->get_file_by_id($zip->get_id())->get_content());
    }

    /** @return array<string, array{string}> Итоговые состояния с подтверждённой уборкой. */
    public static function terminal_cleanup_provider(): array {
        return ['успех' => ['done'], 'ошибка' => ['failed']];
    }

    /** Ручное удаление свежего журнала сохраняет курсы, одноимённые уроки, общие байты и историю учащихся. */
    #[DataProvider('terminal_cleanup_provider')]
    public function test_confirmed_terminal_cleanup_retains_independent_course(string $status): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $courseid = (int) $generator->create_course(['visible' => 0])->id;
        $othercourseid = (int) $generator->create_course()->id;
        $jobid = $this->job([
            'courseid' => $courseid, 'status' => $status, 'terminaltarget' => $status,
            'timecleaned' => self::NOW - 2, 'timefinished' => self::NOW - 1, 'coursevisible' => 1,
        ]);
        $otherjobid = $this->job(['courseid' => $othercourseid, 'status' => 'paused']);
        $sourceid = 'Same package in two courses';
        $lesson = $this->publication($jobid, $courseid, $sourceid);
        $otherlesson = $this->publication($otherjobid, $othercourseid, $sourceid);
        $bytes = fixture_data::bytes('assets/retention.png');
        $permanent = $this->attach_asset($lesson, $bytes);
        $foreignfile = $this->attach_asset($otherlesson, $bytes);
        $this->assertSame($permanent->get_contenthash(), $foreignfile->get_contenthash());
        $this->historical_answers($lesson->lessonid, $courseid);
        $this->historical_answers($otherlesson->lessonid, $othercourseid);
        $learning = $this->learning_rows();
        $foreign = $this->journal($otherjobid);
        $foreignrevision = $DB->get_record('smoothlingua_content', ['id' => $otherlesson->contentid], '*', MUST_EXIST);

        $this->assertSame('accepted', workflow::request_cleanup($jobid, (int) get_admin()->id));
        $this->assert_verified_purging($jobid);
        $this->assertSame([], manager::get_adhoc_tasks(process_import_piece::class));
        $lock = deletion_fence::lock_course($othercourseid, 0, 30);
        $this->assertNotFalse($lock);
        try {
            $this->recover_until_removed($jobid);
        } finally {
            $lock->release();
        }
        $this->assertSame([false, [], [], []], $this->journal($jobid));
        $this->assertEquals($foreign, $this->journal($otherjobid));
        $this->assertEquals($foreignrevision, $DB->get_record('smoothlingua_content', ['id' => $otherlesson->contentid]));
        $this->assertSame($bytes, get_file_storage()->get_file_by_id($foreignfile->get_id())->get_content());
        $this->assertEquals($learning, $this->learning_rows());
        $this->assertSame(0, (int) $DB->get_field('course', 'visible', ['id' => $courseid], MUST_EXIST));
        $this->assert_published_asset_retained($lesson, $permanent);
    }

    /** Откат последней порции оставляет родителя и его очередь для следующего штатного запуска. */
    public function test_purge_final_group_and_outbox_roll_back_together(): void {
        global $DB;
        $jobid = $this->job(['terminaltarget' => 'done', 'timefinished' => self::NOW - 1]);
        $otherid = $this->job(['terminaltarget' => 'done', 'timefinished' => self::NOW - 1]);
        $this->store_completion_notice($jobid);
        $this->store_completion_notice($otherid);
        $this->assertSame('accepted', workflow::request_cleanup($jobid, (int) get_admin()->id));
        $before = $this->journal($jobid);
        $notices = $DB->get_records('smoothlingua_imp_notice', [], 'id');
        $this->assertCount(2, $notices);
        $lock = lock_config::get_lock_factory('mod_smoothlingua_import')->get_lock('job:' . $jobid, 0, 30);
        $this->assertNotFalse($lock);
        try {
            $transaction = $DB->start_delegated_transaction();
            $interruption = new RuntimeException('Имитация обрыва до фиксации последней порции');
            try {
                try {
                    $this->assertSame('removed', retention::purge_requested($before[0], hrtime(true) + 4_000_000_000));
                    $this->assertFalse($DB->record_exists('smoothlingua_import', ['id' => $jobid]));
                    $this->assertFalse($DB->record_exists('smoothlingua_imp_notice', ['importid' => $jobid]));
                    throw $interruption;
                } catch (Throwable $failure) {
                    $transaction->rollback($failure);
                }
            } catch (RuntimeException $failure) {
                $this->assertSame($interruption, $failure);
            }
        } finally {
            $lock->release();
        }
        $this->assertEquals($before, $this->journal($jobid));
        $this->assertEquals($notices, $DB->get_records('smoothlingua_imp_notice', [], 'id'));
        $this->recover_until_removed($jobid);
        $this->assertFalse($DB->record_exists('smoothlingua_import', ['id' => $jobid]));
        $this->assertFalse($DB->record_exists('smoothlingua_imp_notice', ['importid' => $jobid]));
        $this->assertEquals(
            array_filter($notices, static fn (stdClass $notice): bool => (int) $notice->importid === $otherid),
            $DB->get_records('smoothlingua_imp_notice', ['importid' => $otherid], 'id'),
        );
    }

    /** @return array<string, array{string}> Независимые подтверждения существования снимка. */
    public static function summary_residue_provider(): array {
        return ['файл' => ['file'], 'пустое описание' => ['text'], 'нулевой формат' => ['format']];
    }

    /** Подтверждённый timecleaned не разрешает удаление при остатке снимка описания. */
    #[DataProvider('summary_residue_provider')]
    public function test_requested_purge_preserves_summary_residue_until_repaired(string $residue): void {
        global $DB;
        $fields = match ($residue) {
            'text' => ['newsummary' => ''],
            'format' => ['newsummaryformat' => FORMAT_MOODLE],
            default => [],
        };
        $jobid = $this->job($fields + ['terminaltarget' => 'done', 'timefinished' => self::NOW - 1]);
        $this->piece($jobid);
        $storage = get_file_storage();
        $systemid = system::instance()->id;
        $file = $residue === 'file' ? $storage->create_file_from_string([
            'contextid' => $systemid, 'component' => 'mod_smoothlingua', 'filearea' => 'importsummary',
            'itemid' => $jobid, 'filepath' => '/', 'filename' => 'attachment.txt',
        ], 'snapshot dependency') : null;
        $author = (int) get_admin()->id;
        $this->assertSame('accepted', workflow::request_cleanup($jobid, $author));
        $this->assert_verified_purging($jobid);
        $DB->set_field('smoothlingua_import', 'nextcheck', time(), ['id' => $jobid]);
        $this->expectOutputString(get_string('importlogpurgeskipped', 'mod_smoothlingua', $jobid) . "\n");
        recovery::run(hrtime(true) + 4_000_000_000);
        $report = status_page::get($jobid, $author);
        $this->assertSame('cleanupblocked', $report['summary']['status']);
        $this->assertSame('importpurgeconflict', $report['cleanupdiagnostic']['code']);
        $this->assertSame(['cleanup'], $report['actions']);
        $this->assertSame(1, $DB->count_records('smoothlingua_imp_piece', ['importid' => $jobid]));
        $this->assertSame(1, $DB->count_records('smoothlingua_imp_notice', [
            'importid' => $jobid, 'eventkind' => 'blockedpurge', 'occurrenceid' => 0,
        ]));
        if ($file !== null) {
            $this->assertSame('snapshot dependency', $storage->get_file_by_id($file->get_id())->get_content());
            $storage->delete_area_files($systemid, 'mod_smoothlingua', 'importsummary', $jobid);
        }
        $DB->update_record('smoothlingua_import', ['id' => $jobid, 'newsummary' => null, 'newsummaryformat' => null]);
        $this->assertSame('accepted', workflow::request_cleanup($jobid, $author));
        $this->recover_until_removed($jobid);
        $this->assertSame([false, [], [], []], $this->journal($jobid));
        $this->assertFalse($DB->record_exists('smoothlingua_imp_notice', ['importid' => $jobid]));
    }

    /** Подтверждённая квитанция нужна для проверки точной области удаления и её транзакции. */
    private function store_completion_notice(int $jobid): void {
        global $DB;
        $DB->insert_record('smoothlingua_imp_notice', [
            'importid' => $jobid, 'recipientid' => get_admin()->id, 'eventkind' => 'complete', 'occurrenceid' => 0,
            'status' => 'pending', 'attempts' => 0, 'nextattempt' => self::NOW,
            'timecreated' => self::NOW - 1, 'timemodified' => self::NOW - 1,
        ]);
    }

    /** Выдаёт задачу, которую подтверждённая уборка должна отозвать. */
    private function queue_old_copy(int $jobid): process_import_piece {
        global $DB;
        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $jobid, 'sortindex' => 1, 'phase' => 'copyzip', 'status' => 'queued',
            'cursorstate' => multifill_preparation::IMPORT_CURSOR, 'timemodified' => time(),
        ]);
        $taskid = queue::enqueue($pieceid);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', $taskid, ['id' => $pieceid]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $pieceid, ['id' => $jobid]);
        return manager::get_adhoc_tasks(process_import_piece::class)[$taskid];
    }

    /** Удаляет только физические байты уникального тестового файла, оставляя запись и каталог Moodle. */
    private function remove_uploaded_bytes(int $jobid): void {
        $storage = get_file_storage();
        $file = $storage->create_file_from_string([
            'contextid' => system::instance()->id, 'component' => 'mod_smoothlingua', 'filearea' => 'importzip',
            'itemid' => $jobid, 'filepath' => '/', 'filename' => 'sample.zip',
        ], 'orphaned zip ' . $jobid);
        $filesystem = $storage->get_file_system();
        $this->assertInstanceOf(file_system_filedir::class, $filesystem);
        $path = $filesystem->get_local_path_from_storedfile($file);
        $this->assertTrue(unlink($path));
        $this->assertFileDoesNotExist($path);
        $this->assertNotFalse($storage->get_file_by_id($file->get_id()));
    }

    /** Выполняет только порции, разрешённые текущим владельцем журнала. */
    private function run_active_cleanup(int $jobid): void {
        global $DB;
        for ($step = 0; $step < 20; $step++) {
            $job = $DB->get_record('smoothlingua_import', ['id' => $jobid], '*', MUST_EXIST);
            if ($job->activepieceid === null || $job->status === 'cleanupblocked') {
                return;
            }
            $taskid = (int) $DB->get_field('smoothlingua_imp_piece', 'taskid', [
                'id' => $job->activepieceid, 'importid' => $jobid,
            ], MUST_EXIST);
            $tasks = manager::get_adhoc_tasks(process_import_piece::class);
            $this->assertArrayHasKey($taskid, $tasks);
            $tasks[$taskid]->execute();
        }
        $this->fail('Уборка не закончилась в пределах ожидаемого числа порций.');
    }

    /** Проверяет границу между обработкой файлов и необратимой очисткой истории. */
    private function assert_verified_purging(int $jobid): void {
        global $DB;
        $job = $DB->get_record('smoothlingua_import', ['id' => $jobid], '*', MUST_EXIST);
        $this->assertSame('purging', $job->status);
        $this->assertSame('purged', $job->terminaltarget);
        $this->assertNull($job->activepieceid);
        $this->assertGreaterThan(0, (int) $job->timecleaned);
        $this->assertGreaterThan(0, (int) $job->timefinished);
    }

    /** Даёт восстановлению закончить небольшую историю за ограниченное число запусков. */
    private function recover_until_removed(int $jobid): void {
        global $DB;
        for ($i = 0; $i < 8; $i++) {
            $job = $DB->get_record('smoothlingua_import', ['id' => $jobid], 'id, status, nextcheck');
            if ($job === false) {
                return;
            }
            $this->assertSame('purging', $job->status);
            $this->assertGreaterThan(0, (int) $job->nextcheck);
            if ((int) $job->nextcheck > time()) {
                // Имитируем наступление следующего запуска cron без ожидания в PHPUnit.
                $DB->set_field('smoothlingua_import', 'nextcheck', time(), ['id' => $jobid]);
            }
            recovery::run(hrtime(true) + 4_000_000_000);
        }
    }

    /** Проверяет снятие provenance при сохранении опубликованной ревизии и её байтов. */
    private function assert_published_asset_retained(stdClass $lesson, \stored_file $permanent): void {
        global $DB;
        $this->assertTrue($DB->record_exists('smoothlingua_lesson', [
            'id' => $lesson->lessonid, 'currentcontentid' => $lesson->contentid,
        ]));
        $this->assertTrue($DB->record_exists('smoothlingua_content', [
            'id' => $lesson->contentid, 'lessonid' => $lesson->lessonid, 'status' => 'published', 'importlessonid' => null,
        ]));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $lesson->cmid, 'deletioninprogress' => 0]));
        $stored = get_file_storage()->get_file_by_id($permanent->get_id());
        $this->assertNotFalse($stored);
        $this->assertSame($permanent->get_contenthash(), sha1($stored->get_content()));
    }
}
