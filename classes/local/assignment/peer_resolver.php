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

namespace mod_smoothlingua\local\assignment;

use cm_info;
use mod_smoothlingua\local\content\reader;
use moodle_exception;

/**
 * Подбирает пары для принятой работы в доверенном контексте владельца ручной проверки.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @internal
 */
final class peer_resolver {
    /**
     * Возвращает действующие пары каждого доступного автора принятой работы.
     *
     * @param cm_info $cm Живой CM опубликованного урока.
     * @param array{lessonid:int,nodeid:int,workid:int|string,assignmentid:?int,authorids:list<int>} $work
     *     Ссылка от владельца принятой работы. Готовность и содержимое работы подтверждает её владелец.
     * @return array{status:string,byauthor:array<int,list<array{groupid:int,memberids:list<int>,
     *     source:array{scopekind:string,scopeid:int,level:string}}>>} Итог разрешения в порядке ID Moodle-групп.
     */
    public static function for_work(cm_info $cm, array $work): array {
        global $DB;

        if ($cm->modname !== 'smoothlingua' || !$DB->record_exists('course', ['id' => $cm->course])) {
            return self::result('inaccessible');
        }
        $live = get_fast_modinfo((int) $cm->course, -1)->get_cms()[$cm->id] ?? null;
        if ($live === null || $live->modname !== 'smoothlingua' || $live->deletioninprogress
                || (int) $live->instance !== (int) $cm->instance) {
            return self::result('inaccessible');
        }
        if (!self::valid_reference($work)) {
            return self::result('stale_target');
        }

        try {
            $publication = reader::read_display_publication($live);
            if ($publication === null || $publication['lessonid'] !== $work['lessonid']) {
                return self::result('stale_target');
            }
            $path = course_hierarchy::work_path($live, $publication, $work['nodeid']);
        } catch (moodle_exception $exception) {
            if ($exception->module === 'mod_smoothlingua'
                    && in_array($exception->errorcode, ['peer_scope_unavailable', 'lessonchanged'], true)) {
                return self::result('stale_target');
            }
            throw $exception;
        }
        if (!self::matches_work_scope($work, end($path)['level'], $publication)) {
            return self::result('stale_target');
        }
        $authors = array_filter(
            $work['authorids'],
            static fn(int $userid): bool => course_hierarchy::learner_can_access($live, $userid),
        );
        if ($authors === []) {
            return self::result('inaccessible');
        }
        if (!peer_rules::enabled($publication['courseid'])) {
            return self::result('disabled');
        }
        [$byauthor, $denied] = self::resolve_pairs($live, $path, array_values($authors));
        if (!reader::is_display_publication_current($live, $publication['contentid'])) {
            return self::result('stale_target');
        }
        return $byauthor === [] ? self::result($denied ? 'inaccessible' : 'no_pairs') : self::result('resolved', $byauthor);
    }

    /**
     * Проверяет структурную целостность ссылки доверенного владельца работы.
     *
     * @param array $work Ссылка на сохранённую работу.
     * @return bool Ключи и ID имеют допустимую форму.
     */
    private static function valid_reference(array $work): bool {
        $workid = $work['workid'] ?? null;
        $authors = $work['authorids'] ?? [];
        if ((!is_int($work['lessonid'] ?? null) || $work['lessonid'] <= 0)
                || (!is_int($work['nodeid'] ?? null) || $work['nodeid'] <= 0)
                || !(is_int($workid) ? $workid > 0 : is_string($workid) && $workid !== '')
                || !array_key_exists('assignmentid', $work)
                || !is_array($authors) || !array_is_list($authors) || $authors === []) {
            return false;
        }
        $assignmentid = $work['assignmentid'];
        if ($assignmentid === null ? count($authors) !== 1 : !is_int($assignmentid) || $assignmentid <= 0) {
            return false;
        }
        foreach ($authors as $userid) {
            if (!is_int($userid) || $userid <= 0) {
                return false;
            }
        }
        return count(array_unique($authors)) === count($authors);
    }

    /**
     * Сверяет конечную область личной работы или точной сохранённой цели общего состава.
     *
     * @param array $work Ссылка владельца принятой работы.
     * @param string $level Уровень конечной области.
     * @param array $publication Текущая подтверждённая публикация.
     * @return bool Конечная область соответствует принятому типу работы и авторам.
     */
    private static function matches_work_scope(array $work, string $level, array $publication): bool {
        global $DB;

        if ($work['assignmentid'] === null) {
            return $level === 'task';
        }
        $roles = $DB->get_records_sql(
            "SELECT r.userid, r.branchnodeid
               FROM {smoothlingua_grpassign} a
               JOIN {smoothlingua_groupcfg} cfg ON cfg.id = a.cfgid
               JOIN {smoothlingua_node} n ON n.id = cfg.nodeid
               JOIN {smoothlingua_grprole} r ON r.assignmentid = a.id
              WHERE a.id = :assignmentid AND n.id = :nodeid AND n.lessonid = :lessonid",
            ['assignmentid' => $work['assignmentid'], 'nodeid' => $work['nodeid'], 'lessonid' => $work['lessonid']],
        );
        $hasbranches = $level === 'variants';
        if (!$hasbranches && !self::is_standalone_speaking($publication, $work['nodeid'])) {
            return false;
        }
        // Тип исходной работы определяет снимок ролей. Настройка цели может поменяться после импорта.
        $saved = [];
        foreach ($roles as $role) {
            if ($hasbranches ? (int) $role->branchnodeid <= 0 : $role->branchnodeid !== null) {
                return false;
            }
            $saved[] = (int) $role->userid;
        }
        $authors = $work['authorids'];
        sort($saved, SORT_NUMERIC);
        sort($authors, SORT_NUMERIC);
        return $saved === $authors;
    }

    /**
     * Подтверждает сохранение речевого типа у самостоятельной совместной цели.
     *
     * @param array $publication Текущая публикация.
     * @param int $nodeid ID цели.
     * @return bool Нода остаётся речевым заданием.
     */
    private static function is_standalone_speaking(array $publication, int $nodeid): bool {
        foreach ($publication['placements'] as $placement) {
            if ($placement['nodeid'] === $nodeid) {
                return $placement['nodetype'] === 'task' && $placement['speaking'] === true;
            }
        }
        return false;
    }

    /**
     * Подбирает пары от лица каждого автора и независимо проверяет допуск другого участника.
     *
     * @param cm_info $cm Действующий урок.
     * @param list<array> $path Подтверждённый путь наследования одной работы.
     * @param list<int> $authors Допущенные авторы.
     * @return array{array<int,list<array>>,bool} Пары по авторам и наличие отказа в доступе.
     */
    private static function resolve_pairs(cm_info $cm, array $path, array $authors): array {
        $decisions = peer_rules::effective_for_path((int) $cm->course, $path);
        $byauthor = [];
        $denied = false;
        $access = array_fill_keys($authors, true);
        foreach ($authors as $authorid) {
            $memberships = groups_get_user_groups((int) $cm->course, $authorid, true);
            foreach ($memberships[0] as $id) {
                $groupid = (int) $id;
                $decision = $decisions[$groupid] ?? null;
                if ($decision === null || $decision['action'] !== 'add') {
                    continue;
                }
                if (!groups::permits_explicit_group($cm, $authorid, $groupid, true)) {
                    $denied = true;
                    continue;
                }
                $members = groups::eligible_members($cm->context, $groupid, $authorid);
                if (count($members) !== 2 || !in_array($authorid, $members, true)) {
                    continue;
                }
                if (!self::eligible_pair($cm, $members, $access, $groupid)) {
                    $denied = true;
                    continue;
                }
                $source = array_intersect_key($decision['source'], ['scopekind' => true, 'scopeid' => true, 'level' => true]);
                $byauthor[$authorid][] = ['groupid' => $groupid, 'memberids' => $members, 'source' => $source];
            }
        }
        ksort($byauthor, SORT_NUMERIC);
        return [$byauthor, $denied];
    }

    /**
     * Проверяет допуск обоих подтверждённых членов группы с переиспользованием уже проверенных прав.
     *
     * @param cm_info $cm Урок.
     * @param list<int> $members Подтверждённый допущенный состав.
     * @param array<int,bool> $access Личный доступ, установленный в рамках разрешения работы.
     * @param int $groupid ID группы Moodle.
     * @return bool Пара доступна для новой выдачи.
     */
    private static function eligible_pair(cm_info $cm, array $members, array &$access, int $groupid): bool {
        foreach ($members as $userid) {
            $access[$userid] ??= course_hierarchy::learner_can_access($cm, $userid);
            if (!$access[$userid] || !groups::permits_explicit_group($cm, $userid, $groupid, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Формирует результат расчёта для владельца выдачи.
     *
     * @param string $status Исход.
     * @param array<int,list<array>> $byauthor Кандидаты по авторам.
     * @return array{status:string,byauthor:array} Результат.
     */
    private static function result(string $status, array $byauthor = []): array {
        return ['status' => $status, 'byauthor' => $byauthor];
    }
}
