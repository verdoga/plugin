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

namespace mod_smoothlingua\form;

use core\context\user;
use moodleform;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');
require_once($CFG->dirroot . '/repository/lib.php');

/**
 * Принимает один внутренний ZIP из черновой области пользователя.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upload_form extends moodleform {
    /** @var int Предельный размер исходного ZIP в байтах. */
    private const int MAX_ZIP_BYTES = 268435456;

    /** @var int Действующий предел загрузки для исходного ZIP. */
    private int $maxbytes;

    /** Объявляет одно обязательное поле выбора ZIP. */
    protected function definition(): void {
        global $CFG;

        $this->maxbytes = min(self::MAX_ZIP_BYTES, get_max_upload_file_size($CFG->maxbytes));
        $mform = $this->_form;
        $mform->addElement('filepicker', 'zipfile', get_string('importzip', 'mod_smoothlingua'), null, [
            'accepted_types' => ['.zip'],
            'return_types' => FILE_INTERNAL,
            'maxbytes' => $this->maxbytes,
        ]);
        $mform->setType('zipfile', PARAM_INT);
        $mform->addRule('zipfile', get_string('required'), 'required');
        $mform->addHelpButton('zipfile', 'importzip', 'mod_smoothlingua');
        $this->add_action_buttons(false, get_string('submitimport', 'mod_smoothlingua'));
    }

    /**
     * Проверяет исходный состав черновика до удаления лишних файлов при экспорте поля Moodle.
     *
     * @param bool $validateonnosubmit Проверять форму при нажатии кнопки без отправки.
     * @return bool Прошла ли форма проверку.
     */
    public function validate_defined_fields($validateonnosubmit = false): bool {
        if ($this->_validated === null && $this->is_submitted()) {
            $error = $this->validate_zip_draft();
            if ($error !== null) {
                $this->_form->setElementError('zipfile', $error);
                return $this->_validated = false;
            }
        }
        return parent::validate_defined_fields($validateonnosubmit);
    }

    /**
     * Проверяет метаданные файла в черновой области текущего пользователя.
     *
     * @return string|null Сообщение об ошибке или null при допустимом черновике.
     */
    private function validate_zip_draft(): ?string {
        global $USER;

        $draftitemid = $this->_form->getSubmitValue('zipfile');
        if (!is_int($draftitemid) || $draftitemid <= 0) {
            return get_string('required');
        }

        $context = user::instance($USER->id);
        $files = get_file_storage()->get_area_files($context->id, 'user', 'draft', $draftitemid, '', false, 0, 0, 2);
        if (count($files) === 0) {
            return get_string('required');
        }
        if (count($files) !== 1) {
            return get_string('badzip', 'mod_smoothlingua');
        }
        $file = reset($files);
        if ($file->is_external_file() || $file->get_referencefileid() !== null) {
            return get_string('importzipreference', 'mod_smoothlingua');
        }
        $bytes = (int) $file->get_filesize();
        if ($file->get_filepath() !== '/' || !str_ends_with(strtolower($file->get_filename()), '.zip') || $bytes < 1) {
            return get_string('badzip', 'mod_smoothlingua');
        }
        if ($bytes > $this->maxbytes) {
            return get_string('importprofilelimit', 'mod_smoothlingua');
        }
        return null;
    }
}
