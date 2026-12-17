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
 * Обновление схемы модуля SmoothLingua.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Устанавливает схему встреч поверх версии 0.5.1.
 *
 * @param int $oldversion Установленная версия модуля.
 * @return bool Обновление выполнено.
 */
function xmldb_smoothlingua_upgrade($oldversion): bool {
    global $DB;

    if ($oldversion < 2026121400) {
        $dbman = $DB->get_manager();
        // Некоторые драйверы выполняют создание таблицы и её индексов отдельными командами DDL.
        $ensuretable = static function (xmldb_table $table) use ($dbman): void {
            if (!$dbman->table_exists($table)) {
                $dbman->create_table($table);
                return;
            }
            foreach ($table->getKeys() as $key) {
                if ($key->getType() === XMLDB_KEY_PRIMARY) {
                    continue;
                }
                $type = $key->getType() === XMLDB_KEY_FOREIGN ? XMLDB_INDEX_NOTUNIQUE : XMLDB_INDEX_UNIQUE;
                $index = new xmldb_index($key->getName(), $type, $key->getFields());
                if (!$dbman->index_exists($table, $index)) {
                    $dbman->add_key($table, $key);
                }
            }
            foreach ($table->getIndexes() as $index) {
                if (!$dbman->index_exists($table, $index)) {
                    $dbman->add_index($table, $index);
                }
            }
        };

        $table = new xmldb_table('smoothlingua_grpassign');
        $field = new xmldb_field('closereason', XMLDB_TYPE_CHAR, '32', null, null, null, null, 'timeclosed');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $table = new xmldb_table('smoothlingua_meet');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('proposalid', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('cancelid', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('state', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_index('courseid-groupid-state', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'groupid', 'state']);
        $ensuretable($table);

        $table = new xmldb_table('smoothlingua_meetgoal');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('meetingid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('nodeid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('assignmentid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('state', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('meetingid', XMLDB_KEY_FOREIGN, ['meetingid'], 'smoothlingua_meet', ['id']);
        $table->add_index('meetingid-cmid-nodeid', XMLDB_INDEX_UNIQUE, ['meetingid', 'cmid', 'nodeid']);
        $table->add_index('cmid-nodeid', XMLDB_INDEX_NOTUNIQUE, ['cmid', 'nodeid']);
        $table->add_index('assignmentid', XMLDB_INDEX_NOTUNIQUE, ['assignmentid']);
        $ensuretable($table);

        $table = new xmldb_table('smoothlingua_meetopen');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('nodeid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('goalid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('goalid', XMLDB_KEY_FOREIGN_UNIQUE, ['goalid'], 'smoothlingua_meetgoal', ['id']);
        $table->add_index('courseid-cmid-nodeid-groupid', XMLDB_INDEX_UNIQUE, ['courseid', 'cmid', 'nodeid', 'groupid']);
        $ensuretable($table);

        $table = new xmldb_table('smoothlingua_meetproposal');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('meetingid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('authorid', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('replacesid', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('reason', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null);
        $table->add_field('timestart', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('durationmins', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('timeconfirmed', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('timeclosed', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('meetingid', XMLDB_KEY_FOREIGN, ['meetingid'], 'smoothlingua_meet', ['id']);
        $table->add_index('meetingid-id', XMLDB_INDEX_NOTUNIQUE, ['meetingid', 'id']);
        $table->add_index('status-timestart-id', XMLDB_INDEX_NOTUNIQUE, ['status', 'timestart', 'id']);
        $table->add_index('authorid', XMLDB_INDEX_NOTUNIQUE, ['authorid']);
        $ensuretable($table);

        $table = new xmldb_table('smoothlingua_meetaccept');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('proposalid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('timeaccepted', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('proposalid', XMLDB_KEY_FOREIGN, ['proposalid'], 'smoothlingua_meetproposal', ['id']);
        $table->add_index('proposalid-userid', XMLDB_INDEX_UNIQUE, ['proposalid', 'userid']);
        $table->add_index('userid-proposalid', XMLDB_INDEX_NOTUNIQUE, ['userid', 'proposalid']);
        $ensuretable($table);

        $table = new xmldb_table('smoothlingua_meetcancel');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('meetingid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('proposalid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('authorid', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('timeclosed', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('meetingid', XMLDB_KEY_FOREIGN, ['meetingid'], 'smoothlingua_meet', ['id']);
        $table->add_key('proposalid', XMLDB_KEY_FOREIGN, ['proposalid'], 'smoothlingua_meetproposal', ['id']);
        $table->add_index('meetingid-status', XMLDB_INDEX_NOTUNIQUE, ['meetingid', 'status']);
        $table->add_index('authorid', XMLDB_INDEX_NOTUNIQUE, ['authorid']);
        $ensuretable($table);

        $table = new xmldb_table('smoothlingua_meetcaccept');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('cancelid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('timeaccepted', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('cancelid', XMLDB_KEY_FOREIGN, ['cancelid'], 'smoothlingua_meetcancel', ['id']);
        $table->add_index('cancelid-userid', XMLDB_INDEX_UNIQUE, ['cancelid', 'userid']);
        $table->add_index('userid-cancelid', XMLDB_INDEX_NOTUNIQUE, ['userid', 'cancelid']);
        $ensuretable($table);

        $table = new xmldb_table('smoothlingua_meetcal');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('meetingid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('proposalid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('eventid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('meetingid', XMLDB_KEY_FOREIGN, ['meetingid'], 'smoothlingua_meet', ['id']);
        $table->add_index('meetingid-userid', XMLDB_INDEX_UNIQUE, ['meetingid', 'userid']);
        $table->add_index('eventid', XMLDB_INDEX_UNIQUE, ['eventid']);
        $table->add_index('userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
        $ensuretable($table);

        $table = new xmldb_table('smoothlingua_meetnotice');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('meetingid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('proposalid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('cancelid', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('kind', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null);
        $table->add_field('eventkey', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null);
        $table->add_field('notificationid', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('meetingid', XMLDB_KEY_FOREIGN, ['meetingid'], 'smoothlingua_meet', ['id']);
        $table->add_index('eventkey-userid', XMLDB_INDEX_UNIQUE, ['eventkey', 'userid']);
        $table->add_index('status-timemodified-id', XMLDB_INDEX_NOTUNIQUE, ['status', 'timemodified', 'id']);
        $table->add_index('userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
        $ensuretable($table);

        $table = new xmldb_table('smoothlingua_meetop');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('meetingid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('operationkey', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null);
        $table->add_field('action', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null);
        $table->add_field('payloadhash', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null);
        $table->add_field('outcome', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null);
        $table->add_field('goalid', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('proposalid', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('cancelid', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('meetingid', XMLDB_KEY_FOREIGN, ['meetingid'], 'smoothlingua_meet', ['id']);
        $table->add_index('userid-operationkey', XMLDB_INDEX_UNIQUE, ['userid', 'operationkey']);
        $ensuretable($table);

        upgrade_mod_savepoint(true, 2026121400, 'smoothlingua');
    }

    return true;
}
