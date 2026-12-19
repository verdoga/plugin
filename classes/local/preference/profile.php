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

namespace mod_smoothlingua\local\preference;

use core\context\system as system_context;
use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use core\lock\lock_config;
use mod_smoothlingua\local\meeting\local_time;
use stdClass;
use Throwable;

/**
 * Определяет персональные предпочтения встреч и плеера в Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class profile {
    /** @var string Ключ местного времени начала. */
    private const string START = 'smoothlingua_meeting_startminute';

    /** @var string Ключ длительности. */
    private const string DURATION = 'smoothlingua_meeting_duration';

    /** @var string Ключ режима навигации. */
    private const string NAVIGATION = 'smoothlingua_navigationmode';

    /** @var list<string> Режимы навигации в порядке показа. */
    private const array NAVIGATION_MODES = ['contents', 'panel'];

    /** @var array<string,string> Поля флажков и их ключи в Moodle. */
    private const array FLAGS = [
        'hidecompleted' => 'smoothlingua_hidecompleted',
        'autoexpand' => 'smoothlingua_autoexpand',
        'expandmedia' => 'smoothlingua_expandmedia',
        'subtitles' => 'smoothlingua_subtitles',
    ];

    /**
     * Возвращает определения для штатного реестра предпочтений.
     *
     * @return array<string,array> Определения Preference API.
     */
    public static function definitions(): array {
        // Без предварительной чистки Moodle callback получает исходный тип и значение.
        $callbacks = [
            'permissioncallback' => [self::class, 'can_edit'],
            'cleancallback' => [self::class, 'clean_value'],
        ];
        $meeting = $callbacks + ['null' => NULL_ALLOWED, 'default' => null];
        $flag = $callbacks + ['null' => NULL_NOT_ALLOWED, 'default' => false];
        return [
            self::START => $meeting,
            self::DURATION => $meeting,
            self::NAVIGATION => $callbacks + [
                'null' => NULL_NOT_ALLOWED,
                'default' => self::NAVIGATION_MODES[0],
                'choices' => self::NAVIGATION_MODES,
            ],
        ] + array_fill_keys(array_values(self::FLAGS), $flag);
    }

    /**
     * Возвращает точные имена профильных ключей и описания для Privacy API.
     *
     * @return array<string,string> Ключ предпочтения и идентификатор языковой строки.
     */
    public static function privacy_metadata(): array {
        return [
            self::START => 'privacy:metadata:preference:meeting_startminute',
            self::DURATION => 'privacy:metadata:preference:meeting_duration',
            self::FLAGS['hidecompleted'] => 'privacy:metadata:preference:hidecompleted',
            self::FLAGS['autoexpand'] => 'privacy:metadata:preference:autoexpand',
            self::FLAGS['expandmedia'] => 'privacy:metadata:preference:expandmedia',
            self::FLAGS['subtitles'] => 'privacy:metadata:preference:subtitles',
            self::NAVIGATION => 'privacy:metadata:preference:navigationmode',
        ];
    }

    /**
     * Проверяет право аутентифицированного владельца изменить свои предпочтения.
     *
     * @param stdClass $user Владелец предпочтений.
     * @return bool Разрешено ли редактирование в текущей сессии.
     */
    public static function can_edit(stdClass $user): bool {
        global $USER;

        return isloggedin()
            && !isguestuser()
            && (int) ($user->id ?? 0) === (int) $USER->id
            && !empty($USER->confirmed)
            && empty($USER->deleted)
            && empty($USER->suspended)
            && has_capability('moodle/user:editownprofile', system_context::instance());
    }

    /**
     * Отклоняет недопустимое исходное значение в штатных путях записи Moodle.
     *
     * @param mixed $value Значение из запроса или явно переданный null.
     * @param string $name Зарегистрированное имя предпочтения.
     * @return int|string|null Проверенное значение без изменения представления для REST.
     */
    public static function clean_value(mixed $value, string $name): int|string|null {
        $valid = match ($name) {
            self::START, self::DURATION => $value === null || self::meeting_number($name, $value) !== null,
            self::NAVIGATION => in_array($value, self::NAVIGATION_MODES, true),
            default => in_array($name, self::FLAGS, true) && in_array($value, [0, 1, '0', '1'], true),
        };
        if (!$valid) {
            throw new invalid_parameter_exception();
        }
        return $value;
    }

    /**
     * Возвращает сохранённые предпочтения встречи одним снимком.
     *
     * @param int $userid Владелец предпочтений.
     * @return array{startminute:?int,durationmins:?int} Допустимые сохранённые значения.
     */
    public static function get_meeting(int $userid): array {
        $preferences = $userid > 0 && !isguestuser($userid) ? get_user_preferences(null, null, $userid) : [];
        return [
            'startminute' => self::meeting_number(self::START, $preferences[self::START] ?? null),
            'durationmins' => self::meeting_number(self::DURATION, $preferences[self::DURATION] ?? null),
        ];
    }

    /**
     * Сохраняет оба значения встречи владельца, удаляя отсутствующие.
     *
     * @param int $userid Владелец текущей сессии.
     * @param int|null $startminute Минута местного дня или отсутствие предпочтения.
     * @param int|null $durationmins Длительность в минутах или отсутствие предпочтения.
     */
    public static function set_meeting(int $userid, ?int $startminute, ?int $durationmins): void {
        self::write($userid, [
            self::START => self::clean_value($startminute, self::START),
            self::DURATION => self::clean_value($durationmins, self::DURATION),
        ]);
    }

    /**
     * Возвращает эффективные предпочтения профиля для плеера одним снимком.
     *
     * @param int $userid Владелец предпочтений.
     * @return array{hidecompleted:bool,autoexpand:bool,expandmedia:bool,subtitles:bool,navigation:string}
     */
    public static function get_player(int $userid): array {
        $preferences = $userid > 0 && !isguestuser($userid) ? get_user_preferences(null, null, $userid) : [];
        $values = [];
        foreach (self::FLAGS as $field => $name) {
            $values[$field] = ($preferences[$name] ?? null) === '1';
        }
        $navigation = $preferences[self::NAVIGATION] ?? null;
        $values['navigation'] = in_array($navigation, self::NAVIGATION_MODES, true) ? $navigation : self::NAVIGATION_MODES[0];
        return $values;
    }

    /**
     * Сохраняет полный набор независимых флажков и режим навигации владельца.
     *
     * @param int $userid Владелец текущей сессии.
     * @param array{hidecompleted:bool,autoexpand:bool,expandmedia:bool,subtitles:bool,navigation:string} $values Новый профиль.
     */
    public static function set_player(int $userid, array $values): void {
        if (count($values) !== count(self::FLAGS) + 1) {
            throw new invalid_parameter_exception();
        }
        $preferences = [];
        foreach (self::FLAGS as $field => $name) {
            if (!is_bool($values[$field] ?? null)) {
                throw new invalid_parameter_exception();
            }
            $preferences[$name] = (int) $values[$field];
        }
        $preferences[self::NAVIGATION] = self::clean_value($values['navigation'] ?? null, self::NAVIGATION);
        self::write($userid, $preferences);
    }

    /**
     * Проверяет десятичную запись и пределы значения встречи.
     *
     * @param string $name Имя одного из двух предпочтений встречи.
     * @param mixed $value Исходное значение.
     * @return int|null Допустимое число либо отсутствие пригодного значения.
     */
    private static function meeting_number(string $name, mixed $value): ?int {
        if (is_string($value) && preg_match('/\A[0-9]+\z/', $value)) {
            $digits = ltrim($value, '0');
            $limit = (string) PHP_INT_MAX;
            if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
                return null;
            }
            $value = (int) $digits;
        }
        if (!is_int($value)) {
            return null;
        }
        $valid = $name === self::START ? $value >= 0 && $value < 1440 : local_time::valid_duration($value);
        return $valid ? $value : null;
    }

    /**
     * Подтверждает все записи как одну операцию профиля.
     *
     * @param int $userid Владелец текущей сессии.
     * @param array<string,int|string|null> $preferences Проверенный набор ключей одной секции.
     */
    private static function write(int $userid, array $preferences): void {
        global $DB, $USER;

        if ($userid !== (int) ($USER->id ?? 0) || !self::can_edit($USER)) {
            throw new moodle_exception('cannotedituserpreferences', 'error');
        }

        $factory = lock_config::get_lock_factory('mod_smoothlingua_profile');
        $lock = $factory->get_lock((string) $userid, 2, 60);
        if ($lock === false) {
            throw new moodle_exception('locktimeout');
        }
        $transaction = null;
        try {
            $transaction = $DB->start_delegated_transaction();
            set_user_preferences($preferences);
            // Core обновляет кэш даже после исчерпания повторов вставки. Сверяем фактические значения.
            unset($USER->preference);
            $stored = get_user_preferences();
            foreach ($preferences as $name => $value) {
                $expected = $value === null ? null : (string) $value;
                if (($stored[$name] ?? null) !== $expected) {
                    throw new moodle_exception('dmlwriteexception', 'error');
                }
            }
            $transaction->allow_commit();
        } catch (Throwable $error) {
            unset($USER->preference);
            if ($transaction !== null && !$transaction->is_disposed()) {
                $transaction->rollback($error);
            }
            throw $error;
        } finally {
            $lock->release();
        }
    }
}
