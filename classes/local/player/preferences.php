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

namespace mod_smoothlingua\local\player;

use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use core\lock\lock_config;
use core\user;
use core_course\cm_info;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\preference\profile;

/**
 * Хранит личные переопределения настроек просмотра экземпляра урока.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class preferences {
    /** @var string Таблица флажков экземпляров уроков. */
    private const string TABLE = 'smoothlingua_player_pref';

    /** @var array<string,bool> Закрытый список флажков с исходными значениями. */
    private const array DEFAULTS = [
        'hidecompleted' => false,
        'autoexpand' => false,
        'expandmedia' => false,
        'subtitles' => false,
    ];

    /** @var string Общая фабрика блокировок публикации и удаления уроков. */
    private const string LOCK_FACTORY = 'mod_smoothlingua_import';

    /** @var int Срок краткой блокировки записи флажка. */
    private const int LOCK_LIFETIME = 15;

    /** @var int Сколько может ждать очистка после удаления аккаунта. */
    private const int ACCOUNT_DELETE_LOCK_TIMEOUT = 30;

    /**
     * Накладывает сохранённые флажки допущенного урока на профиль пользователя.
     *
     * @param int $lessonid Постоянный идентификатор допущенного урока.
     * @param int $userid Допущенный субъект просмотра.
     * @return array{hidecompleted:bool,autoexpand:bool,expandmedia:bool,subtitles:bool}
     */
    public static function effective(int $lessonid, int $userid): array {
        if ($userid <= 0 || isguestuser($userid)) {
            return self::DEFAULTS;
        }

        $profile = array_intersect_key(profile::get_player($userid), self::DEFAULTS);
        return array_replace($profile, self::stored($lessonid, $userid));
    }

    /**
     * Возвращает явные флажки одной допущенной пары урока и пользователя.
     *
     * @param int $lessonid Постоянный идентификатор урока.
     * @param int $userid Владелец локальных строк.
     * @return array<string,bool> Сохранённые флажки, включая выключенные.
     */
    public static function stored(int $lessonid, int $userid): array {
        global $DB;

        $DB->mark_tables_for_primary(self::TABLE);
        $records = $DB->get_records_menu(self::TABLE, ['lessonid' => $lessonid, 'userid' => $userid], '', 'flag,value');
        $values = [];
        foreach (array_intersect_key($records, self::DEFAULTS) as $flag => $value) {
            if (in_array($value, [0, 1, '0', '1'], true)) {
                $values[$flag] = $value === 1 || $value === '1';
            }
        }
        return $values;
    }

    /**
     * Подтверждает один флажок текущего пользователя в допущенной активности.
     *
     * @param cm_info $cm Активность после штатной проверки доступа текущего пользователя.
     * @param int $userid Пользователь текущей сессии.
     * @param string $flag Точное имя изменённого флажка.
     * @param bool $value Значение, проверенное вызывающей точкой.
     * @return bool Сохранённое значение.
     * @throws moodle_exception При утрате допуска или недоступной блокировке.
     */
    public static function save(cm_info $cm, int $userid, string $flag, bool $value): bool {
        if (!array_key_exists($flag, self::DEFAULTS)) {
            throw new invalid_parameter_exception();
        }
        self::require_access($cm, $userid);
        $target = self::read_target($cm);
        $factory = lock_config::get_lock_factory(self::LOCK_FACTORY);
        $lessonlock = $factory->get_lock(
            identity::lesson_lock_key((int) $cm->course, $target['sourcekey']),
            0,
            self::LOCK_LIFETIME,
        );
        if ($lessonlock === false) {
            throw new moodle_exception('lessonpreferencesbusy', 'mod_smoothlingua');
        }
        $userlock = null;
        try {
            $userlock = $factory->get_lock(self::user_lock_key($userid), 0, self::LOCK_LIFETIME);
            if ($userlock === false) {
                throw new moodle_exception('lessonpreferencesbusy', 'mod_smoothlingua');
            }
            if (self::read_target($cm) !== $target) {
                throw new moodle_exception('invalidcoursemodule');
            }
            self::require_active_owner($userid);
            return self::write_flag($target['lessonid'], $userid, $flag, $value);
        } finally {
            if ($userlock !== null && $userlock !== false) {
                $userlock->release();
            }
            $lessonlock->release();
        }
    }

    /**
     * Проверяет допуск к редактированию личного вида урока.
     *
     * @param cm_info $cm Нативная активность текущего пользователя.
     * @param int $userid Пользователь, чьи настройки меняются.
     */
    private static function require_access(cm_info $cm, int $userid): void {
        global $USER;

        if ($userid <= 0 || !isloggedin() || (int) $USER->id !== $userid) {
            throw new moodle_exception('invaliduser');
        }
        if (isguestuser()) {
            throw new moodle_exception('guestsarenotallowed');
        }
        if ($cm->modname !== 'smoothlingua' || (int) $cm->get_modinfo()->get_user_id() !== $userid) {
            throw new moodle_exception('invalidcoursemodule');
        }
        require_capability('mod/smoothlingua:view', $cm->context);
        if (!$cm->uservisible) {
            throw new moodle_exception('requireloginerror');
        }
    }

    /**
     * Подтверждает неизменную нативную цепочку и отсутствие начатого удаления.
     *
     * @param cm_info $cm Нативная активность с начальным курсом и экземпляром.
     * @return array{lessonid:int,sourcekey:string} Постоянная область записи.
     */
    private static function read_target(cm_info $cm): array {
        global $DB;

        $DB->mark_tables_for_primary('course', 'course_modules', 'modules', 'smoothlingua', 'smoothlingua_lesson');
        $sql = "SELECT l.id, l.sourcekey
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {course} c ON c.id = cm.course
                  JOIN {smoothlingua} s ON s.id = cm.instance AND s.course = cm.course
                  JOIN {smoothlingua_lesson} l ON l.id = s.lessonid AND l.courseid = cm.course
                 WHERE cm.id = :cmid AND cm.course = :courseid AND cm.instance = :instanceid
                   AND cm.deletioninprogress = 0
                   AND (c.deletioninprogress = 0 OR c.deletioninprogress IS NULL)
                   AND s.deletioncmid IS NULL";
        $target = $DB->get_record_sql($sql, [
            'modname' => 'smoothlingua',
            'cmid' => $cm->id,
            'courseid' => $cm->course,
            'instanceid' => $cm->instance,
        ]);
        if ($target === false) {
            throw new moodle_exception('invalidcoursemodule');
        }
        return ['lessonid' => (int) $target->id, 'sourcekey' => $target->sourcekey];
    }

    /**
     * Проверяет актуальное состояние аккаунта под пользовательской блокировкой.
     *
     * @param int $userid Пользователь текущей сессии.
     */
    private static function require_active_owner(int $userid): void {
        global $DB;

        $DB->mark_tables_for_primary('user');
        $owner = user::get_user($userid, 'id,deleted,confirmed,suspended,auth,username');
        if ($owner === false) {
            throw new moodle_exception('invaliduser');
        }
        user::require_active_user($owner, checksuspended: true, checknologin: true);
    }

    /**
     * Атомарно записывает один ключ под блокировками урока и пользователя.
     *
     * @param int $lessonid Постоянный урок.
     * @param int $userid Владелец настройки.
     * @param string $flag Допустимое имя флажка.
     * @param bool $value Подтверждаемое значение.
     * @return bool Сохранённое значение.
     */
    private static function write_flag(int $lessonid, int $userid, string $flag, bool $value): bool {
        global $DB;

        $key = ['lessonid' => $lessonid, 'userid' => $userid, 'flag' => $flag];
        $DB->mark_tables_for_primary(self::TABLE);
        $current = $DB->get_record(self::TABLE, $key, 'id,value');
        $number = (int) $value;
        if ($current === false) {
            $DB->insert_record(self::TABLE, $key + ['value' => $number], false);
        } else if ($current->value !== $number && $current->value !== (string) $number) {
            $DB->update_record(self::TABLE, (object) ['id' => $current->id, 'value' => $number]);
        }
        return $value;
    }

    /**
     * Стирает настройки урока под его существующей блокировкой удаления.
     *
     * @param int $lessonid Постоянный урок под блокировкой вызывающей стороны.
     * @param list<int>|null $userids Утверждённые владельцы или null для всего урока.
     */
    public static function delete_for_lesson(int $lessonid, ?array $userids = null): void {
        global $DB;

        if ($userids === null) {
            $DB->delete_records(self::TABLE, ['lessonid' => $lessonid]);
        } else if ($userids !== []) {
            [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'prefowner');
            $DB->delete_records_select(self::TABLE, "lessonid = :lessonid AND userid $insql", ['lessonid' => $lessonid] + $params);
        }
    }

    /**
     * Стирает настройки аккаунта после подтверждённого Moodle события удаления.
     *
     * @param int $userid Удалённый аккаунт из события.
     */
    public static function delete_for_user(int $userid): void {
        global $DB;

        if ($userid <= 0) {
            throw new invalid_parameter_exception();
        }
        $factory = lock_config::get_lock_factory(self::LOCK_FACTORY);
        $lock = $factory->get_lock(
            self::user_lock_key($userid),
            self::ACCOUNT_DELETE_LOCK_TIMEOUT,
            self::ACCOUNT_DELETE_LOCK_TIMEOUT + self::LOCK_LIFETIME,
        );
        if ($lock === false) {
            throw new moodle_exception('lessonpreferencesbusy', 'mod_smoothlingua');
        }
        try {
            $DB->delete_records(self::TABLE, ['userid' => $userid]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Определяет общий ресурс записи флажка и удаления аккаунта.
     *
     * @param int $userid Идентификатор аккаунта Moodle.
     * @return string Ресурс пользовательской блокировки.
     */
    private static function user_lock_key(int $userid): string {
        return 'playerpref:user:' . $userid;
    }
}
