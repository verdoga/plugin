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

namespace mod_smoothlingua\local\import;

use core\context\system;
use core\context\user;
use core\exception\invalid_parameter_exception;
use core\lock\lock_config;
use core_user;
use mod_smoothlingua\local\content\multifill_preparation;
use moodle_exception;
use stored_file;
use Throwable;

/**
 * Принимает загруженный пакет и ставит первую порцию импорта в очередь.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class submissions {
    /**
     * Учитывает пределы профиля импорта, настроек сайта и PHP при приёме нового ZIP.
     *
     * @return int Действующий предел загрузки в байтах.
     */
    public static function upload_limit(): int {
        global $CFG;

        return min(deadline::profile()['maxzipbytes'], get_max_upload_file_size((int) $CFG->maxbytes));
    }

    /**
     * Принимает архив действующего пользователя после проверки формы Moodle.
     *
     * @param int $userid Идентификатор текущего инициатора.
     * @param int $draftitemid Идентификатор его черновой области.
     * @return int Идентификатор нового или ранее принятого задания.
     */
    public static function accept(int $userid, int $draftitemid): int {
        global $DB;

        self::require_actor($userid);
        $context = system::instance();
        require_capability('moodle/site:config', $context, $userid);
        require_capability('mod/smoothlingua:import', $context, $userid);
        if ($draftitemid <= 0) {
            throw new invalid_parameter_exception();
        }

        $factory = lock_config::get_lock_factory('mod_smoothlingua_import');
        $lock = $factory->get_lock("upload:$userid:$draftitemid", 0, 15);
        if ($lock === false) {
            throw new moodle_exception('locktimeout');
        }
        try {
            $DB->mark_tables_for_primary('smoothlingua_import');
            $importid = $DB->get_field('smoothlingua_import', 'id', ['userid' => $userid, 'draftitemid' => $draftitemid]);
            if ($importid !== false) {
                return (int) $importid;
            }
            $archive = self::draft_archive($userid, $draftitemid);
            return self::create_import($userid, $draftitemid, $context->id, $archive);
        } finally {
            $lock->release();
        }
    }

    /**
     * Сверяет сеанс и действующее состояние учётной записи в Moodle.
     *
     * @param int $userid Проверяемая учётная запись.
     */
    private static function require_actor(int $userid): void {
        $actor = $userid > 0 ? core_user::get_user($userid) : false;
        if ($actor === false || !core_user::is_current_user($actor)) {
            throw new moodle_exception('importactorunavailable', 'mod_smoothlingua');
        }
        try {
            core_user::require_active_user($actor, true, true);
        } catch (moodle_exception) {
            throw new moodle_exception('importactorunavailable', 'mod_smoothlingua');
        }
    }

    /**
     * Проверяет метаданные одного внутреннего файла из черновой области инициатора.
     *
     * @param int $userid Действующий инициатор задания.
     * @param int $draftitemid Идентификатор черновой области инициатора.
     * @return stored_file Допущенный исходный архив.
     */
    private static function draft_archive(int $userid, int $draftitemid): stored_file {
        global $DB;

        $context = user::instance($userid);
        $DB->mark_tables_for_primary('files', 'files_reference');
        $files = get_file_storage()->get_area_files($context->id, 'user', 'draft', $draftitemid, '', false, 0, 0, 2);
        if (count($files) !== 1) {
            throw new moodle_exception('badzip', 'mod_smoothlingua');
        }
        $archive = reset($files);
        if ($archive->is_external_file() || $archive->get_referencefileid() !== null) {
            throw new moodle_exception('importzipreference', 'mod_smoothlingua');
        }
        $bytes = (int) $archive->get_filesize();
        if ($archive->get_filepath() !== '/' || !str_ends_with(strtolower($archive->get_filename()), '.zip') || $bytes < 1) {
            throw new moodle_exception('badzip', 'mod_smoothlingua');
        }
        if ($bytes > self::upload_limit()) {
            throw new moodle_exception('importprofilelimit', 'mod_smoothlingua');
        }
        return $archive;
    }

    /**
     * Атомарно сохраняет задание, ссылку File API на байты ZIP и допущенного исполнителя.
     *
     * @param int $userid Инициатор задания.
     * @param int $draftitemid Идентификатор черновой области.
     * @param int $contextid Системный контекст назначения.
     * @param stored_file $archive Проверенный ZIP из черновой области.
     * @return int Идентификатор принятого задания.
     */
    private static function create_import(int $userid, int $draftitemid, int $contextid, stored_file $archive): int {
        global $DB;

        $now = time();
        $transaction = $DB->start_delegated_transaction();
        try {
            $importid = (int) $DB->insert_record('smoothlingua_import', [
                'userid' => $userid,
                'draftitemid' => $draftitemid,
                'zipname' => $archive->get_filename(),
                'zipbytes' => (int) $archive->get_filesize(),
                'phase' => 'checking',
                'status' => 'queued',
                'timecreated' => $now,
                'timemodified' => $now,
                'nextcheck' => $now + 10,
            ]);
            // File API добавляет запись для уже сохранённых байтов ZIP. Она откатывается вместе с заданием.
            $copy = get_file_storage()->create_file_from_storedfile([
                'contextid' => $contextid,
                'component' => 'mod_smoothlingua',
                'filearea' => 'importzip',
                'itemid' => $importid,
                'filepath' => '/',
                'filename' => $archive->get_filename(),
                'userid' => $userid,
            ], $archive);
            if ($copy->is_external_file() || $copy->get_referencefileid() !== null
                    || $copy->get_contenthash() !== $archive->get_contenthash()
                    || $copy->get_filename() !== $archive->get_filename()
                    || (int) $copy->get_filesize() !== (int) $archive->get_filesize()) {
                throw new moodle_exception('importio', 'mod_smoothlingua');
            }
            self::enqueue_first_piece($importid, $now);
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
        return $importid;
    }

    /**
     * Сохраняет связи первой порции с заданием и экземпляром штатной задачи.
     *
     * @param int $importid Задание в транзакции приёма.
     * @param int $now Время принятия.
     */
    private static function enqueue_first_piece(int $importid, int $now): void {
        global $DB;

        $pieceid = (int) $DB->insert_record('smoothlingua_imp_piece', [
            'importid' => $importid,
            'sortindex' => 1,
            'phase' => 'copyzip',
            'status' => 'queued',
            'cursorstate' => multifill_preparation::IMPORT_CURSOR,
            'timemodified' => $now,
        ]);
        $DB->set_field('smoothlingua_imp_piece', 'taskid', queue::enqueue($pieceid), ['id' => $pieceid]);
        $DB->set_field('smoothlingua_import', 'activepieceid', $pieceid, ['id' => $importid]);
    }
}
