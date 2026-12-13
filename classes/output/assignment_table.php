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

/**
 * Показывает речевые цели, предпросмотр и сохранённые результаты.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class assignment_table {
    /**
     * Отображает выбранную сервисом страницу целей.
     *
     * @param list<array> $rows Допущенные цели.
     * @param array<int,array> $results Результаты по ID цели.
     * @return string Таблица.
     */
    public static function targets(array $rows, array $results): string {
        $table = new html_table();
        $table->id = 'smoothlingua-assignment-targets';
        $table->head = [
            get_string('select'),
            get_string('assignmenttarget', 'mod_smoothlingua'),
            get_string('assignmentmode', 'mod_smoothlingua'),
            get_string('assignmentstate', 'mod_smoothlingua'),
            get_string('groups', 'group'),
        ];
        foreach ($rows as $row) {
            $nodeid = $row['nodeid'];
            $selectable = self::selectable($row);
            $state = self::status('state', $row['state'], $row['reason']);
            if ($selectable && isset($results[$nodeid])) {
                $result = $results[$nodeid];
                $state .= html_writer::div(self::status('status', $result['status'], $result['reason'] ?? null), 'mt-2');
            }
            $entry = new html_table_row([
                self::selection($row),
                self::target($row),
                self::mode($row),
                $state,
                self::bindings($row['bindings']),
            ]);
            if ($selectable) {
                $entry->attributes['data-nodeid'] = $nodeid;
                $entry->attributes['data-allowed-modes'] = implode(' ', $row['allowedmodes']);
                $entry->attributes['data-eligible-groups'] = implode(' ', array_column($row['eligiblegroups'], 'id'));
                $entry->attributes['data-bound-groups'] = implode(' ', array_column($row['bindings'], 'groupid'));
            } else {
                $entry->attributes['data-historical-nodeid'] = $nodeid;
            }
            $table->data[] = $entry;
        }
        return html_writer::table($table);
    }

    /**
     * Определяет, можно ли выбрать цель в текущей публикации.
     *
     * @param array $row Допущенная цель.
     * @return bool Есть маркер исходного состояния активной цели.
     */
    public static function selectable(array $row): bool {
        return $row['selectable'];
    }

    /**
     * Показывает заново подтверждённые варианты и причины пропуска по каждой цели.
     *
     * @param list<array> $rows Результат предпросмотра.
     * @param array<int,array> $targets Актуальные допущенные цели текущей страницы.
     * @return string Таблица.
     */
    public static function preview(array $rows, array $targets): string {
        $table = new html_table();
        $table->id = 'smoothlingua-assignment-preview';
        foreach (['target', 'mode', 'state', 'add', 'remove', 'keep', 'reject'] as $column) {
            $table->head[] = get_string('assignment' . $column, 'mod_smoothlingua');
        }
        $visiblegroups = [];
        foreach ($targets as $target) {
            if (self::selectable($target)) {
                $visiblegroups += self::group_names($target);
            }
        }
        foreach ($rows as $row) {
            $target = $targets[$row['nodeid']] ?? null;
            $names = $target !== null && self::selectable($target) ? self::group_names($target) + $visiblegroups : [];
            $mode = get_string('assignmentmode_' . $row['mode'], 'mod_smoothlingua');
            if ($row['swaproles']) {
                $mode .= ' · ' . get_string('assignmentswaproles', 'mod_smoothlingua');
            }
            $entry = new html_table_row([
                $target === null ? get_string('assignmenttargetunavailable', 'mod_smoothlingua') : self::target($target),
                $mode,
                self::preview_status($row),
                self::group_list(array_fill_keys($row['add'], null), $names),
                self::group_list(array_fill_keys($row['remove'], null), $names),
                self::group_list(array_fill_keys($row['keep'], null), $names),
                self::group_list($row['rejected'], $names),
            ]);
            $entry->attributes['data-nodeid'] = $row['nodeid'];
            $table->data[] = $entry;
        }
        return html_writer::table($table);
    }

    /**
     * Показывает весь итог, включая цели, исчезнувшие из отфильтрованной страницы.
     *
     * @param array<int,array> $results Результаты сохранения.
     * @param array<int,array> $targets Актуальные допущенные цели текущей страницы.
     * @return string Таблица.
     */
    public static function results(array $results, array $targets): string {
        $table = new html_table();
        $table->id = 'smoothlingua-assignment-results';
        $table->head = [
            get_string('assignmenttarget', 'mod_smoothlingua'),
            get_string('assignmentresult', 'mod_smoothlingua'),
        ];
        foreach ($results as $nodeid => $row) {
            $label = $row['status'] === 'denied'
                ? get_string('assignmenttargetunavailable', 'mod_smoothlingua')
                : get_string('assignmenttargetid', 'mod_smoothlingua', $nodeid);
            $entry = new html_table_row([
                isset($targets[$nodeid]) ? self::target($targets[$nodeid]) : $label,
                self::status('status', $row['status'], $row['reason'] ?? null),
            ]);
            $entry->attributes['data-nodeid'] = $nodeid;
            $table->data[] = $entry;
        }
        return html_writer::table($table);
    }

    /**
     * Показывает текстовую причину, известную интерфейсу назначений.
     *
     * @param string $reason Код результата доменного сервиса.
     * @return string Перевод причины.
     */
    public static function reason(string $reason): string {
        $key = 'assignmentreason_' . $reason;
        if (!get_string_manager()->string_exists($key, 'mod_smoothlingua')) {
            $key = 'assignmentreason_unavailable';
        }
        return get_string($key, 'mod_smoothlingua');
    }

    /**
     * Формирует доступные подписи групп из одной строки.
     *
     * @param array $row Допущенная цель.
     * @return array<int,string> Имена видимых групп.
     */
    public static function group_names(array $row): array {
        $names = [];
        foreach ($row['eligiblegroups'] as $group) {
            $names[$group['id']] = $group['name'];
        }
        foreach ($row['bindings'] as $binding) {
            if ($binding['groupname'] !== null && $binding['groupname'] !== '') {
                $names[$binding['groupid']] = $binding['groupname'];
            }
        }
        return $names;
    }

    /**
     * Показывает чекбокс реальной цели и связанный маркер версии.
     *
     * @param array $row Допущенная цель.
     * @return string Ячейка выбора.
     */
    private static function selection(array $row): string {
        if (!self::selectable($row)) {
            return '';
        }
        $nodeid = $row['nodeid'];
        $label = get_string('assignmentselecttarget', 'mod_smoothlingua', $row['title']);
        return html_writer::checkbox('targets[]', (string) $nodeid, false, s($label), [
            'id' => 'assignment-target-' . $nodeid,
            'data-assignment-target' => $nodeid,
        ]) . html_writer::empty_tag('input', [
            'type' => 'hidden',
            'name' => "expected[{$nodeid}]",
            'value' => $row['expected'],
        ]);
    }

    /**
     * Формирует путь, ссылку на урок и сведения о вложенной речи.
     *
     * @param array $row Допущенная цель.
     * @return string Ячейка цели.
     */
    private static function target(array $row): string {
        $url = new moodle_url('/mod/smoothlingua/view.php', ['id' => $row['cmid']]);
        $path = implode(' / ', array_column($row['path'], 'label'));
        $output = html_writer::div(s($path), 'small')
            . html_writer::link($url, s($row['title']))
            . html_writer::div(get_string('assignmentkind_' . $row['kind'], 'mod_smoothlingua'), 'small');
        foreach ($row['branches'] as $branch) {
            $speaking = array_map('s', array_column($branch['speaking'], 'title'));
            $nested = $speaking ? html_writer::alist($speaking) : '';
            $output .= html_writer::div(s($branch['title']) . $nested, 'ms-3');
        }
        return $output;
    }

    /**
     * Показывает сохранённый и эффективный режимы и допустимые варианты.
     *
     * @param array $row Допущенная цель.
     * @return string Ячейка режима.
     */
    private static function mode(array $row): string {
        $mode = get_string('assignmentmode_' . $row['mode'], 'mod_smoothlingua');
        if ($row['mode'] !== $row['effectivemode']) {
            $effective = get_string('assignmentmode_' . $row['effectivemode'], 'mod_smoothlingua');
            $mode .= html_writer::div(get_string('assignmenteffectivemode', 'mod_smoothlingua', $effective));
        }
        if ($row['swaproles']) {
            $mode .= html_writer::div(get_string('assignmentswaproles', 'mod_smoothlingua'));
        }
        if (self::selectable($row)) {
            $allowed = array_map(
                static fn(string $value): string => get_string('assignmentmode_' . $value, 'mod_smoothlingua'),
                $row['allowedmodes'],
            );
            $mode .= html_writer::div(get_string('assignmentallowedmodes', 'mod_smoothlingua', implode(', ', $allowed)), 'small');
        }
        return $mode;
    }

    /**
     * Показывает текущие связи и их причины.
     *
     * @param list<array> $bindings Видимые связи.
     * @return string Список групп.
     */
    private static function bindings(array $bindings): string {
        $names = [];
        $reasons = [];
        foreach ($bindings as $binding) {
            $groupid = $binding['groupid'];
            $names[$groupid] = $binding['groupname'];
            $reasons[$groupid] = $binding['reason'];
        }
        return self::group_list($reasons, $names);
    }

    /**
     * Формирует список видимых групп и причин отклонения.
     *
     * @param array<int,?string> $reasons Причины по ID группы.
     * @param array<int,?string> $names Видимые имена групп.
     * @return string Список групп.
     */
    private static function group_list(array $reasons, array $names): string {
        $items = [];
        foreach ($reasons as $groupid => $reason) {
            $name = s($names[$groupid] ?? get_string('assignmentgroupunavailable', 'mod_smoothlingua'));
            $items[] = $reason === null ? $name : $name . ' · ' . self::reason($reason);
        }
        return $items ? html_writer::alist($items) : get_string('none');
    }

    /**
     * Показывает возможность применения и исход предпросмотра.
     *
     * @param array $row Результат предпросмотра.
     * @return string Ячейка состояния.
     */
    private static function preview_status(array $row): string {
        if (isset($row['status'])) {
            return self::status('status', $row['status'], $row['reason'] ?? null);
        }
        $state = $row['state'] ?? null;
        if (in_array($state, ['default_individual', 'explicit_individual', 'waiting', 'assigned', 'needs_reassignment'], true)) {
            return self::status('state', $state, $row['reason'] ?? null);
        }
        return self::status('status', empty($row['confirmtoken']) ? 'skipped' : 'ready', $row['reason'] ?? null);
    }

    /**
     * Формирует текст статуса и безопасную причину.
     *
     * @param string $kind Вид исхода.
     * @param string $status Код исхода.
     * @param string|null $reason Причина исхода.
     * @return string Статус.
     */
    private static function status(string $kind, string $status, ?string $reason): string {
        $text = get_string('assignment' . $kind . '_' . $status, 'mod_smoothlingua');
        return $reason === null ? $text : $text . html_writer::div(self::reason($reason), 'small');
    }
}
