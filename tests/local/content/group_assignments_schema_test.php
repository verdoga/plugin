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

namespace mod_smoothlingua\local\content;

use core\component;
use PHPUnit\Framework\Attributes\CoversNothing;
use xmldb_file;
use xmldb_structure;

/**
 * Проверяет штатное обновление схемы назначений с установленного релиза 0.2.1.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class group_assignments_schema_test extends \advanced_testcase {
    /** @var list<string> Таблицы релиза в порядке создания по зависимостям. */
    private const array TABLES = [
        'smoothlingua_groupcfg',
        'smoothlingua_grpassign',
        'smoothlingua_groupbind',
        'smoothlingua_grprole',
        'smoothlingua_grppass',
        'smoothlingua_grpwork',
        'smoothlingua_peerrule',
    ];

    /** Повтор после частичной DDL создаёт схему установки и сохраняет личную историю. */
    public function test_upgrade_recovers_partial_schema_without_reclassifying_personal_attempts(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $plugindir = component::get_component_directory('mod_smoothlingua');
        require_once($plugindir . '/db/upgrade.php');
        $schema = $this->declared_schema($plugindir);
        $manager = $DB->get_manager();
        $version = get_config('mod_smoothlingua', 'version');
        $expected = $this->installed_tables();
        [$attemptid, $speakingid, $coursecfgid] = $this->legacy_records();
        $legacy = $this->read_legacy_records($attemptid, $speakingid, $coursecfgid);

        try {
            // Сохраняем первую уже созданную таблицу, чтобы проверить повтор прерванного XMLDB-шага.
            foreach (array_reverse(array_slice(self::TABLES, 1)) as $name) {
                $manager->drop_table($schema->getTable($name));
            }
            set_config('version', 2026120800, 'mod_smoothlingua');
            self::assertTrue(xmldb_smoothlingua_upgrade(2026120800));
            self::assertSame($version, get_config('mod_smoothlingua', 'version'));
            self::assertEquals($expected, $this->installed_tables());
            self::assertEquals($legacy, $this->read_legacy_records($attemptid, $speakingid, $coursecfgid));
            foreach (self::TABLES as $table) {
                self::assertFalse($DB->record_exists($table, []), $table);
            }
        } finally {
            $schema = $this->declared_schema($plugindir);
            foreach (self::TABLES as $name) {
                $table = $schema->getTable($name);
                if (!$manager->table_exists($table)) {
                    $manager->create_table($table);
                }
            }
            set_config('version', $version, 'mod_smoothlingua');
        }
    }

    /** Загружает XMLDB плагина отдельно от штатного upgrade. */
    private function declared_schema(string $plugindir): xmldb_structure {
        $file = new xmldb_file($plugindir . '/db/install.xml');
        self::assertTrue($file->loadXMLStructure());
        return $file->getStructure();
    }

    /** Читает физические поля и порядок столбцов индексов в тестовой СУБД. */
    private function installed_tables(): array {
        global $DB;

        $tables = [];
        foreach (self::TABLES as $name) {
            $tables[$name] = [
                'columns' => $DB->get_columns($name, false),
                'indexes' => $DB->get_indexes($name),
            ];
        }
        return $tables;
    }

    /** @return array{int,int,int} Личная попытка, прежнее speaking и флаги курса. */
    private function legacy_records(): array {
        global $DB;

        $generator = $this->getDataGenerator();
        $courseid = $generator->create_course()->id;
        $userid = $generator->create_user()->id;
        $lessonid = $DB->insert_record('smoothlingua_lesson', [
            'courseid' => $courseid, 'sourceid' => 'Legacy lesson', 'sourcekey' => identity::lesson_key('Legacy lesson'),
        ]);
        $nodeid = $DB->insert_record('smoothlingua_node', [
            'lessonid' => $lessonid, 'sourceid' => 'task', 'sourcekey' => hash('sha256', 'task'),
        ]);
        $time = time();
        $attemptid = $DB->insert_record('smoothlingua_attempt', [
            'nodeid' => $nodeid, 'userid' => $userid, 'attemptno' => 1, 'iscomplete' => 1,
            'timecreated' => $time, 'timemodified' => $time, 'timesubmitted' => $time,
        ]);
        $speakingid = $DB->insert_record('smoothlingua_speaking', [
            'nodeid' => $nodeid, 'mode' => 'individual', 'assignedby' => $userid, 'timeassigned' => $time,
        ]);
        $coursecfgid = $DB->insert_record('smoothlingua_coursecfg', [
            'courseid' => $courseid, 'peerreviewenabled' => 1, 'teacherreviewenabled' => 0,
        ]);
        return [(int) $attemptid, (int) $speakingid, (int) $coursecfgid];
    }

    /** Возвращает три исходные записи полностью, включая необязательные поля. */
    private function read_legacy_records(int $attemptid, int $speakingid, int $coursecfgid): array {
        global $DB;

        return [
            $DB->get_record('smoothlingua_attempt', ['id' => $attemptid], '*', MUST_EXIST),
            $DB->get_record('smoothlingua_speaking', ['id' => $speakingid], '*', MUST_EXIST),
            $DB->get_record('smoothlingua_coursecfg', ['id' => $coursecfgid], '*', MUST_EXIST),
        ];
    }
}
