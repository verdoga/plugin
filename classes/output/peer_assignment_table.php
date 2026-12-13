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

namespace mod_smoothlingua\output;

use core\output\html_writer;
use core\url as moodle_url;
use core_table\output\html_table;
use core_table\output\html_table_row;
use mod_smoothlingua\form\peer_rule_change;

/**
 * Показывает пары взаимопроверки, правила и диагностику прежних целей.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class peer_assignment_table {
    /**
     * Показывает локальные, унаследованные и эффективные правила.
     *
     * @param list<array> $rows Допущенные строки правил.
     * @param moodle_url $url Адрес возврата на текущую область.
     * @param array|null $result Исход последнего изменения в области.
     * @return string Таблица правил.
     */
    public static function rules(array $rows, moodle_url $url, ?array $result): string {
        $table = new html_table();
        $table->id = 'smoothlingua-peer-rules';
        foreach (['pair', 'local', 'inherited', 'effective', 'applicability'] as $column) {
            $table->head[] = get_string('peer_' . $column, 'mod_smoothlingua');
        }
        $table->head[] = get_string('actions');
        foreach ($rows as $row) {
            $outcome = ($result['groupid'] ?? null) === $row['groupid'] ? self::outcome($result) : '';
            $applicability = get_string('peer_applicability_' . $row['applicability'], 'mod_smoothlingua');
            if ($row['reason'] !== null) {
                $applicability .= html_writer::div(assignment_table::reason($row['reason']), 'small');
            }
            $entry = new html_table_row([
                self::name($row),
                self::decision($row['localaction'], null),
                self::decision($row['inheritedaction'] ?? null, $row['inheritedsource'] ?? null),
                self::decision($row['effectiveaction'], $row['source']),
                $applicability,
                self::change_form($row, $url, 'rule', self::rule_actions($row)) . $outcome,
            ]);
            $entry->attributes['data-groupid'] = $row['groupid'];
            $table->data[] = $entry;
        }
        return html_writer::table($table);
    }

    /**
     * Показывает кандидатов для нового локального правила.
     *
     * @param list<array> $rows Допущенные пары.
     * @param moodle_url $url Адрес возврата на текущую область.
     * @param array|null $result Исход последнего изменения в области.
     * @return string Таблица кандидатов.
     */
    public static function candidates(array $rows, moodle_url $url, ?array $result): string {
        $table = new html_table();
        $table->id = 'smoothlingua-peer-candidates';
        $table->head = [get_string('peer_pair', 'mod_smoothlingua'), get_string('actions')];
        foreach ($rows as $row) {
            $outcome = ($result['groupid'] ?? null) === $row['groupid'] ? self::outcome($result) : '';
            $entry = new html_table_row([self::name($row), self::change_form($row, $url, 'candidate', ['add']) . $outcome]);
            $entry->attributes['data-groupid'] = $row['groupid'];
            $table->data[] = $entry;
        }
        return html_writer::table($table);
    }

    /**
     * Показывает диагностику прежних целей с переходом к актуальному уроку.
     *
     * @param list<array> $rows Допущенные диагностические строки.
     * @return string Таблица прежних целей.
     */
    public static function inactive(array $rows): string {
        $table = new html_table();
        $table->id = 'smoothlingua-peer-inactive';
        $table->head = [
            get_string('assignmenttarget', 'mod_smoothlingua'),
            get_string('peer_pair', 'mod_smoothlingua'),
            get_string('peer_local', 'mod_smoothlingua'),
            get_string('status'),
        ];
        foreach ($rows as $row) {
            $entry = new html_table_row([
                html_writer::link($row['lessonurl'], get_string('peer_inactive_target', 'mod_smoothlingua', $row['nodeid'])),
                self::name($row),
                self::decision($row['localaction'], null),
                assignment_table::reason($row['reason']),
            ]);
            $entry->attributes['data-nodeid'] = $row['nodeid'];
            $entry->attributes['data-groupid'] = $row['groupid'];
            $table->data[] = $entry;
        }
        return html_writer::table($table);
    }

    /**
     * Формирует подпись области с указанием уровня.
     *
     * @param array $scope Проекция области.
     * @return string Неэкранированная подпись.
     */
    public static function scope_label(array $scope): string {
        return get_string('peer_scope_label', 'mod_smoothlingua', (object) [
            'level' => get_string('peer_level_' . $scope['level'], 'mod_smoothlingua'),
            'label' => $scope['label'],
        ]);
    }

    /**
     * Переводит результат операции для таблицы или общего уведомления.
     *
     * @param array $result Исход операции сервиса.
     * @return string Переведённое сообщение.
     */
    public static function outcome(array $result): string {
        $status = get_string('peer_status_' . $result['status'], 'mod_smoothlingua');
        return isset($result['reason']) ? $status . ' ' . assignment_table::reason($result['reason']) : $status;
    }

    /**
     * Возвращает ожидаемое действие с подписью области-источника.
     *
     * @param string|null $action Решение или отсутствие правила.
     * @param array|null $source Область-источник.
     * @return string Содержимое ячейки.
     */
    private static function decision(?string $action, ?array $source): string {
        if ($action === null) {
            return get_string('none');
        }
        $text = get_string('peer_action_' . $action, 'mod_smoothlingua');
        return $source === null ? $text : $text . html_writer::div(s(self::scope_label($source)), 'small');
    }

    /**
     * Определяет доступные кнопки из допущенной проекции правила.
     *
     * @param array $row Проекция правила.
     * @return list<string> Действия формы.
     */
    private static function rule_actions(array $row): array {
        $actions = [];
        if ($row['localaction'] !== 'add' && $row['applicability'] !== 'inapplicable') {
            $actions[] = 'add';
        }
        if (($row['inheritedaction'] ?? null) === 'add' && $row['localaction'] !== 'exclude' && $row['groupname'] !== null) {
            $actions[] = 'exclude';
        }
        if ($row['localaction'] !== null) {
            $actions[] = 'remove';
        }
        return $actions;
    }

    /**
     * Формирует подпись пары с её постоянным ID группы Moodle.
     *
     * @param array $row Допущенная пара.
     * @return string Безопасная подпись пары.
     */
    private static function name(array $row): string {
        $name = $row['groupname'] ?? '';
        return $name === '' ? get_string('assignmentgroupunavailable', 'mod_smoothlingua') : s($name)
            . html_writer::div(get_string('peer_group_id', 'mod_smoothlingua', $row['groupid']), 'small');
    }

    /**
     * Выводит Moodle-форму только для показанных пользователю действий.
     *
     * @param array $row Допущенная пара и маркер изменения.
     * @param moodle_url $url Адрес обработки формы.
     * @param string $placement Таблица формы.
     * @param list<string> $actions Разрешённые варианты кнопок.
     * @return string Форма.
     */
    private static function change_form(array $row, moodle_url $url, string $placement, array $actions): string {
        if (!$actions) {
            return '';
        }
        $form = new peer_rule_change($url, [
            'groupid' => $row['groupid'],
            'groupname' => $row['groupname'] ?? get_string('assignmentgroupunavailable', 'mod_smoothlingua'),
            'expected' => $row['expected'],
            'placement' => $placement,
            'actions' => $actions,
        ], 'post', '', ['data-random-ids' => true]);
        $output = $form->render();
        if (in_array('remove', $actions, true)) {
            $output .= html_writer::div(get_string('peer_remove_help', 'mod_smoothlingua'), 'small');
        }
        return $output;
    }
}
