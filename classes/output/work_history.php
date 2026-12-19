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

use cm_info;
use context_module;
use core\output\renderer_base;
use html_writer;
use mod_smoothlingua\local\content\asset_file;
use mod_smoothlingua\local\player\review_snapshot;
use mod_smoothlingua\local\player\written_response;

/**
 * Показывает неизменяемую обычную работу после допуска автора или проверяющего.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class work_history {
    /** Формирует последовательно один элемент, используя те же форматтеры учебного материала. */
    public static function ordinary(renderer_base $output, cm_info $cm, int $attemptid, int $owner, array $work, array $params): iterable {
        $assets = review_snapshot::manifest($attemptid)['files'];
        $item = null;
        $parts = [];
        $domindex = 0;
        foreach (review_snapshot::display($attemptid) as $record) {
            $type = $record['record'];
            if (in_array($type, ['section', 'item', 'file'], true) && $item !== null) {
                yield self::item($output, $cm, $item, $parts, $work['answers'], ++$domindex);
                $item = null;
                $parts = [];
            }
            switch ($type) {
                case 'owner':
                case 'section':
                    if ($record['title'] !== null && $record['title'] !== '') {
                        yield $output->heading(s($record['title']), $type === 'owner' ? 2 : 3);
                    }
                    break;
                case 'item':
                    $item = $record;
                    break;
                case 'part':
                    $asset = $record['filename'] === null ? null : $assets[$record['filename']];
                    $parts[] = $record + ['value' => $asset === null ? $record['text']
                        : self::asset($cm, $attemptid, $owner, $asset, $params)];
                    break;
            }
        }
        if ($item !== null) {
            yield self::item($output, $cm, $item, $parts, $work['answers'], ++$domindex);
        }
    }

    /** Оформляет одно допущенное вложение с тем же ключом контрольного маршрута. */
    private static function asset(cm_info $cm, int $attemptid, int $owner, array $asset, array $params): array {
        $contextid = (int) $cm->context->id;
        $name = $asset['filename'];
        return [
            'file' => asset_file::read_attempt_file($contextid, $attemptid, $owner, $asset),
            'sourcefilename' => $asset['sourcefilename'], 'mimetype' => $asset['mimetype'], 'filesize' => $asset['sizebytes'],
            'url' => asset_file::attempt_url($contextid, $attemptid, $name, $params),
            'downloadurl' => asset_file::attempt_url($contextid, $attemptid, $name, $params, true),
        ];
    }

    /** Собирает дерево данных ровно одного элемента и добавляет его сохранённые поля. */
    private static function item(renderer_base $output, cm_info $cm, array $item, array $parts, array $answers, int $index): string {
        $position = 0;
        $tree = self::data_tree($parts, $position, 0);
        $types = ['heading', 'text', 'instruction', 'note', 'alt', 'script', 'hint', 'example', 'wordList', 'table', 'media'];
        if (in_array($item['nodetype'], $types, true)) {
            $projection = material::project(
                ['nodetype' => $item['nodetype'], 'data' => $tree],
                [],
                "sl-saved-$index",
                $cm->context,
                null,
                subtitles: false,
            );
            $heading = $projection['authortitle'] || $item['nodetype'] === 'heading' ? $output->heading(s($projection['title']), 4) : '';
            $html = $heading . $projection['menuhtml']
                . $output->render_from_template('mod_smoothlingua/material', ['parts' => $projection['parts']]);
        } else {
            $data = material::project_data($tree, "sl-saved-$index", $cm->context, subtitles: false);
            $html = $output->render_from_template('mod_smoothlingua/material', ['parts' => array_column($data, 'part')]);
        }
        $answer = $answers[':' . $item['sourceid']] ?? null;
        return $item['kind'] === 'widget' && $answer !== null ? $html . self::answer($answer, $cm->context) : $html;
    }

    /** Переводит проверенную глубину в родную структуру формата урока. */
    private static function data_tree(array &$parts, int &$position, int $depth): array {
        $tree = [];
        while (isset($parts[$position]) && $parts[$position]['depth'] === $depth) {
            $part = $parts[$position++];
            $value = $part['datatype'] === 'collection' ? self::data_tree($parts, $position, $depth + 1) : $part['value'];
            $tree[] = [
                'sortindex' => $position, 'datatype' => $part['datatype'], 'datarole' => $part['role'],
                'hint' => $part['hint'], 'value' => $value,
            ];
        }
        return $tree;
    }

    /** Показывает пропуски, сохранённые значения и их исходные оценки. */
    private static function answer(array $answer, context_module $context): string {
        $values = [];
        foreach ($answer['values'] as $value) {
            if ($value['choiceindex'] !== null || $value['textformat'] !== null || trim($value['textvalue'] ?? '') !== '') {
                $values[$value['inputindex']][] = $value;
            }
        }
        $items = [];
        foreach ($answer['inputs'] as $index => $label) {
            if (!isset($values[$index])) {
                $items[] = s($label ?? (string) $index) . ' · ' . s(get_string('reviewinputomitted', 'mod_smoothlingua'));
                continue;
            }
            foreach ($values[$index] as $value) {
                if ($value['textformat'] !== null) {
                    $html = written_response::html($value['textvalue'], $value['textformat'], $context);
                    $items[] = s($label ?? (string) $index) . html_writer::div($html, 'sl-written-answer');
                    continue;
                }
                $details = array_filter(exercise_fields::saved_value_details($answer['inputkind'], $value),
                    static fn(?string $detail): bool => $detail !== null);
                if ($value['iscorrect'] !== null) {
                    $details[] = get_string($value['iscorrect'] ? 'responsecorrect' : 'responseincorrect', 'mod_smoothlingua');
                }
                $items[] = implode(' · ', array_map(static fn(string $detail): string => nl2br(s($detail)), $details));
            }
        }
        $result = $answer['result'] === null ? '' : html_writer::tag('p', s(lesson::result_text($answer['result'])));
        $incomplete = empty($answer['feedback']['incomplete']) ? ''
            : html_writer::tag('p', s(get_string('responseincomplete', 'mod_smoothlingua')));
        return html_writer::alist($items) . $result . self::feedback($answer['feedback']['marks'] ?? []) . $incomplete;
    }

    /** Показывает сохранённые структурные отметки на их авторских адресах. */
    private static function feedback(array $marks): string {
        if ($marks === []) {
            return '';
        }
        $items = [];
        foreach ($marks as $mark) {
            $label = get_string('response' . $mark['mark'], 'mod_smoothlingua');
            $address = implode(':', array_filter([$mark['inputindex'], $mark['choiceindex']]));
            $items[] = s($address . ' · ' . $label);
        }
        return html_writer::tag('p', s(get_string('acceptedworkfeedback', 'mod_smoothlingua'))) . html_writer::alist($items);
    }
}
