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

namespace mod_smoothlingua\output;

/**
 * Представление типа уже допущенной карточки рядом с её названием.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class card_type {
    /**
     * Выбирает значок ядра и подпись, когда название само не сообщает тип.
     *
     * @param string $type Тип допущенной ноды.
     * @param string $title Выбранное видимое название до экранирования.
     * @param bool $titleincludestype Владелец составил название из подписи этого типа.
     * @return array{pixkey:string,typelabel:string} Контекст шаблона значка.
     */
    public static function export(string $type, string $title, bool $titleincludestype = false): array {
        [$pixkey, $labelkey] = match ($type) {
            'task' => ['i/competencies', 'nodetype_task'],
            'step' => ['e/numbered_list', 'nodetype_step'],
            'variants' => ['e/layers', 'playervariants'],
            'variant' => ['i/section', 'nodetype_variant'],
            'heading' => ['e/styleparagraph', 'nodetype_heading'],
            'text' => ['e/align_left', 'nodetype_text'],
            'instruction' => ['i/flagged', 'nodetype_instruction'],
            'note' => ['e/file-text', 'nodetype_note'],
            'alt' => ['i/circleinfo', 'nodetype_alt'],
            'script' => ['e/toggle_blockquote', 'nodetype_script'],
            'hint' => ['e/help', 'datarole_hint'],
            'answerKey' => ['i/grades', 'nodetype_answerkey'],
            'example' => ['i/star', 'nodetype_example'],
            'wordList' => ['e/bullet_list', 'nodetype_wordlist'],
            'table' => ['e/table', 'nodetype_table'],
            'media' => ['i/messagecontentmultimediageneral', 'nodetype_media'],
            'question' => ['i/questions', 'nodetype_question'],
            'multifill' => ['i/edit', 'nodetype_multifill'],
            'singleChoice' => ['i/uncheckedcircle', 'nodetype_singlechoice'],
            'multipleChoice' => ['e/select_all', 'nodetype_multiplechoice'],
            'matching' => ['i/link', 'nodetype_matching'],
            'ordering' => ['t/sort_by', 'nodetype_ordering'],
            default => ['i/files', 'nodetype_generic'],
        };
        $label = get_string($labelkey, 'mod_smoothlingua');
        $sametype = $titleincludestype || mb_convert_case(mb_trim($title), MB_CASE_FOLD, 'UTF-8')
                === mb_convert_case(mb_trim($label), MB_CASE_FOLD, 'UTF-8');

        return ['pixkey' => $pixkey, 'typelabel' => $sametype ? '' : $label];
    }
}
