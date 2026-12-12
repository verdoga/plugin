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

/**
 * Штатное обновление модуля SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

use core\task\manager;
use mod_smoothlingua\task\purge_import_logs;

defined('MOODLE_INTERNAL') || die();

/**
 * Последовательно применяет шаги обновления модуля.
 *
 * @param int|float|string $oldversion Установленная числовая версия модуля.
 * @return bool Признак завершённого обновления.
 */
function xmldb_smoothlingua_upgrade($oldversion): bool {
    global $DB;

    if ($oldversion < 2026120701) {
        mod_smoothlingua_upgrade_012($DB);
        upgrade_mod_savepoint(true, 2026120701, 'smoothlingua');
    }

    if ($oldversion < 2026120800) {
        mod_smoothlingua_upgrade_021($DB);
        upgrade_mod_savepoint(true, 2026120800, 'smoothlingua');
    }

    if ($oldversion < 2026121200) {
        mod_smoothlingua_upgrade_022($DB);
        upgrade_mod_savepoint(true, 2026121200, 'smoothlingua');
    }

    return true;
}

/**
 * Переносит формат ревизий в постоянную схему до подключения очистки журнала.
 *
 * @param moodle_database $db База данных Moodle.
 */
function mod_smoothlingua_upgrade_012(moodle_database $db): void {
    $dbman = $db->get_manager();
    $content = new xmldb_table('smoothlingua_content');
    $renderformat = new xmldb_field('renderformat', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'legacy', 'formatversion');
    if (!$dbman->field_exists($content, $renderformat)) {
        $dbman->add_field($content, $renderformat);
    }
    mod_smoothlingua_upgrade_backfill_renderformat($db);
    mod_smoothlingua_upgrade_allow_detached_revisions($db, $content);

    $module = new xmldb_table('smoothlingua');
    $deletioncmid = new xmldb_field('deletioncmid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'lessonid');
    if (!$dbman->field_exists($module, $deletioncmid)) {
        $dbman->add_field($module, $deletioncmid);
    }
    mod_smoothlingua_upgrade_add_012_indexes($db);
    mod_smoothlingua_upgrade_verify_012_fields($db);

    // Задача должна существовать уже в момент записи версии, даже если Core остановится сразу после savepoint.
    if (manager::get_scheduled_task(purge_import_logs::class) === false) {
        manager::reset_scheduled_tasks_for_component('mod_smoothlingua');
        if (manager::get_scheduled_task(purge_import_logs::class) === false) {
            throw new upgrade_exception('mod_smoothlingua', 2026120701, 'Scheduled task purge_import_logs is missing');
        }
    }
}

/**
 * Добавляет поддержку итоговых сдач и меняет значение формата для новых ревизий.
 *
 * @param moodle_database $db База данных Moodle.
 */
function mod_smoothlingua_upgrade_021(moodle_database $db): void {
    $dbman = $db->get_manager();
    $content = new xmldb_table('smoothlingua_content');
    $renderformat = new xmldb_field('renderformat', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'multifill', 'formatversion');
    $dbman->change_field_default($content, $renderformat);

    $fields = [
        'smoothlingua' => [
            new xmldb_field('completionalltasks', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'introformat'),
        ],
        'smoothlingua_attempt' => [
            new xmldb_field('submissionkey', XMLDB_TYPE_CHAR, '32', null, null, null, null, 'timesubmitted'),
            new xmldb_field('submissionhash', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'submissionkey'),
            new xmldb_field('contentversion', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'submissionhash'),
            new xmldb_field('steps', XMLDB_TYPE_TEXT, null, null, null, null, null, 'contentversion'),
        ],
        'smoothlingua_response' => [
            new xmldb_field('feedback', XMLDB_TYPE_TEXT, null, null, null, null, null, 'timemodified'),
        ],
    ];
    foreach ($fields as $tablename => $definitions) {
        $table = new xmldb_table($tablename);
        foreach ($definitions as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
    }
    $attempt = new xmldb_table('smoothlingua_attempt');
    $index = new xmldb_index('node-user-submission', XMLDB_INDEX_NOTUNIQUE, ['nodeid', 'userid', 'submissionkey']);
    if (!$dbman->index_exists($attempt, $index)) {
        $dbman->add_index($attempt, $index);
    }
}

/**
 * Создаёт таблицы назначений и правил по той же схеме, что и чистая установка.
 *
 * @param moodle_database $db База данных Moodle.
 */
function mod_smoothlingua_upgrade_022(moodle_database $db): void {
    $file = new xmldb_file(__DIR__ . '/install.xml');
    if (!$file->loadXMLStructure()) {
        throw new upgrade_exception('mod_smoothlingua', 2026121200, 'Cannot load the assignment schema');
    }
    $structure = $file->getStructure();
    $dbman = $db->get_manager();
    foreach (['groupcfg', 'grpassign', 'groupbind', 'grprole', 'grppass', 'grpwork', 'peerrule'] as $name) {
        $table = $structure->getTable('smoothlingua_' . $name);
        if (!$table instanceof xmldb_table) {
            throw new upgrade_exception('mod_smoothlingua', 2026121200, 'Missing assignment table: ' . $name);
        }
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
    }
}

/**
 * Восстанавливает формат всех ревизий по подтверждённой первой порции импорта 0.1.1.
 *
 * @param moodle_database $db База данных Moodle.
 */
function mod_smoothlingua_upgrade_backfill_renderformat(moodle_database $db): void {
    $sql = "SELECT c.id, i.cursorstate
              FROM {smoothlingua_content} c
         LEFT JOIN {smoothlingua_imp_lesson} p ON p.id = c.importlessonid AND p.lessonid = c.lessonid
         LEFT JOIN {smoothlingua_imp_piece} i ON i.importid = p.importid AND i.sortindex = 1
                                              AND i.phase = :copyphase AND i.status = :copystatus
             WHERE c.id > :afterid
          ORDER BY c.id";
    $afterid = 0;
    while (true) {
        upgrade_set_timeout();
        $batch = $db->get_records_sql($sql, ['copyphase' => 'copyzip', 'copystatus' => 'done', 'afterid' => $afterid], 0, 500);
        if ($batch === []) {
            return;
        }

        $multifillids = [];
        foreach ($batch as $revision) {
            $afterid = (int) $revision->id;
            // Сравнение в PHP сохраняет точное написание маркера при регистронезависимой сортировке в БД.
            if ($revision->cursorstate === 'multifill-v1') {
                $multifillids[] = $afterid;
            }
        }
        if ($multifillids !== []) {
            [$insql, $params] = $db->get_in_or_equal($multifillids);
            $db->set_field_select('smoothlingua_content', 'renderformat', 'multifill', "id $insql", $params);
        }
    }
}

/**
 * Разрешает NULL для служебной связи и восстанавливает её уникальность после прерывания DDL.
 *
 * @param moodle_database $db База данных Moodle.
 * @param xmldb_table $table Таблица ревизий.
 */
function mod_smoothlingua_upgrade_allow_detached_revisions(moodle_database $db, xmldb_table $table): void {
    $dbman = $db->get_manager();
    $field = new xmldb_field('importlessonid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'lessonid');
    $index = new xmldb_index('importlessonid', XMLDB_INDEX_UNIQUE, ['importlessonid']);
    $key = new xmldb_key('importlessonid', XMLDB_KEY_FOREIGN_UNIQUE, ['importlessonid'], 'smoothlingua_imp_lesson', ['id']);
    $columns = $db->get_columns($table->getName(), false);
    $column = $columns['importlessonid'] ?? throw new ddl_field_missing_exception('importlessonid', $table->getName());

    if ($column->not_null) {
        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_key($table, $key);
        }
        $dbman->change_field_notnull($table, $field);
    }
    if (!$dbman->index_exists($table, $index)) {
        $dbman->add_key($table, $key);
    }
    mod_smoothlingua_upgrade_verify_index($db, $table, $index);
}

/**
 * Добавляет и проверяет индексы для поиска кандидатов на очистку журнала и завершение удаления.
 *
 * @param moodle_database $db База данных Moodle.
 */
function mod_smoothlingua_upgrade_add_012_indexes(moodle_database $db): void {
    $dbman = $db->get_manager();
    $indexes = [
        'smoothlingua' => ['course-deletioncmid' => ['course', 'deletioncmid']],
        'smoothlingua_import' => [
            'status-finished-id-cleaned' => ['status', 'timefinished', 'id', 'timecleaned'],
            'activepieceid' => ['activepieceid'],
            'choicescopeid' => ['choicescopeid'],
        ],
        'smoothlingua_imp_piece' => ['snapshotpieceid' => ['snapshotpieceid']],
    ];
    foreach ($indexes as $tablename => $definitions) {
        $table = new xmldb_table($tablename);
        foreach ($definitions as $name => $fields) {
            $index = new xmldb_index($name, XMLDB_INDEX_NOTUNIQUE, $fields);
            if (!$dbman->index_exists($table, $index)) {
                $dbman->add_index($table, $index);
            }
            mod_smoothlingua_upgrade_verify_index($db, $table, $index);
        }
    }
}

/**
 * Подтверждает уникальность и фактический порядок столбцов индекса после DDL.
 *
 * @param moodle_database $db База данных Moodle.
 * @param xmldb_table $table Таблица индекса.
 * @param xmldb_index $index Ожидаемые свойства индекса.
 */
function mod_smoothlingua_upgrade_verify_index(moodle_database $db, xmldb_table $table, xmldb_index $index): void {
    // XMLDB index_exists сравнивает только набор столбцов.
    foreach ($db->get_indexes($table->getName()) as $existing) {
        $fields = $existing['columns'];
        ksort($fields);
        if ($existing['unique'] === $index->getUnique() && array_values($fields) === $index->getFields()) {
            return;
        }
    }
    $name = $table->getName() . '.' . $index->getName();
    throw new upgrade_exception('mod_smoothlingua', 2026120701, "Missing or incorrectly defined index $name");
}

/**
 * Подтверждает свойства изменённых столбцов перед регистрацией задачи.
 *
 * @param moodle_database $db База данных Moodle.
 */
function mod_smoothlingua_upgrade_verify_012_fields(moodle_database $db): void {
    $content = $db->get_columns('smoothlingua_content', false);
    $module = $db->get_columns('smoothlingua', false);
    $renderformat = $content['renderformat'] ?? null;
    if (
        $renderformat === null || $renderformat->meta_type !== 'C' || (int) $renderformat->max_length !== 16
        || !$renderformat->not_null || $renderformat->default_value !== 'legacy'
    ) {
        throw new upgrade_exception('mod_smoothlingua', 2026120701, 'Incorrectly defined smoothlingua_content.renderformat');
    }
    $nullable = [
        'smoothlingua_content.importlessonid' => $content['importlessonid'] ?? null,
        'smoothlingua.deletioncmid' => $module['deletioncmid'] ?? null,
    ];
    foreach ($nullable as $name => $column) {
        if (
            $column === null || $column->meta_type !== 'I' || $column->max_length < 10
            || $column->not_null || $column->auto_increment || $column->default_value !== null
        ) {
            throw new upgrade_exception('mod_smoothlingua', 2026120701, "Incorrectly defined $name");
        }
    }
}
