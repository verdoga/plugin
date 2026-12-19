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
 * Чтение принятых работ для отображения урока.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\player;

use cm_info;
use core\exception\moodle_exception;
use JsonException;
use mod_smoothlingua\local\review\provider as review_provider;
use mod_smoothlingua\local\review\result as review_result;
use mod_smoothlingua\local\assignment\context as assignment_context;
use mod_smoothlingua\local\content\text_storage;
use mod_smoothlingua\local\speaking\access as speaking_access;
use mod_smoothlingua\local\speaking\submission as speaking_submission;
use stdClass;
use Throwable;
use UnexpectedValueException;

/**
 * Сопоставляет допущенных владельцев и виджеты с личными сданными попытками.
 *
 * @internal Получает актор и допущенные ноды из snapshot.
 */
final class work {
    /** @var int Максимальное число идентификаторов в одной части выборки. */
    private const int BATCH_SIZE = 200;

    /** @var array<string,string> Поля курса для независимых видов проверки. */
    private const array REVIEW_FLAGS = ['peer' => 'peerreviewenabled', 'teacher' => 'teacherreviewenabled'];

    /**
     * Читает только ID принятых попыток и относящихся строк ответа для Answers.
     *
     * @param cm_info $cm Проверенный элемент курса.
     * @param int $lessonid ID зафиксированного урока.
     * @param int $userid ID действующего пользователя.
     * @param list<int> $owners Допущенные обычные владельцы работы.
     * @param array<int,int> $responsenodes Нужный вложенный виджет и его текущий владелец.
     * @param bool $withsteps Включить доказательство маршрута и шагов.
     * @param array<int,array> $contexts Совместные ключи по владельцам.
     * @return array{accepted:array<int,int>,responseattempts:array<int,int>,steps?:array<int,?array>} Подтверждения.
     */
    public static function answer_proofs(
        cm_info $cm,
        int $lessonid,
        int $userid,
        array $owners,
        array $responsenodes,
        bool $withsteps = false,
        array $contexts = [],
    ): array {
        $attempts = self::latest_attempts($cm, $lessonid, $userid, $owners, identityonly: !$withsteps, contexts: $contexts);
        $accepted = [];
        foreach ($attempts as $ownerid => $attempt) {
            $accepted[$ownerid] = (int) $attempt->id;
        }
        foreach ($responsenodes as $nodeid => $ownerid) {
            if ($nodeid === $ownerid) {
                unset($responsenodes[$nodeid]);
            }
        }
        $pairs = self::response_pairs($attempts, $responsenodes);
        $responses = self::exact_responses($lessonid, $pairs, identityonly: true);
        $proofs = ['accepted' => $accepted, 'responseattempts' => self::response_attempts($responses)];
        if ($withsteps) {
            $proofs['steps'] = array_map(static fn(stdClass $attempt): ?array => self::decode_steps($attempt->steps), $attempts);
        }
        return $proofs;
    }

    /**
     * Читает значения полей из одной закреплённой итоговой попытки каждого владельца.
     *
     * @param int $lessonid ID зафиксированного урока.
     * @param array<int,array{ownerid:int,nodetype:string,checkable:?bool}> $fields Допущенные поля текущей публикации.
     * @param array<int,int> $attempts ID точных принятых попыток по владельцам.
     * @return array<int,array{inputkind:string,multifillmode:?string,values:list<array>}> Совместимые ответы по ID полей.
     */
    public static function export_values(int $lessonid, array $fields, array $attempts): array {
        $pairs = [];
        foreach ($fields as $nodeid => $field) {
            if (isset($attempts[$field['ownerid']])) {
                $pairs[$nodeid] = $attempts[$field['ownerid']];
            }
        }
        $responses = self::exact_responses($lessonid, $pairs, identityonly: false);
        $result = [];
        foreach ($responses as $nodeid => $response) {
            $field = $fields[$nodeid];
            if ($response->inputkind !== $field['nodetype']) {
                unset($responses[$nodeid]);
                continue;
            }
            $mode = null;
            if ($response->inputkind === 'multifill') {
                $mode = $response->timechecked !== null ? 'inline' : 'textarea';
                if ($mode !== ($field['checkable'] === true ? 'inline' : 'textarea')) {
                    unset($responses[$nodeid]);
                    continue;
                }
            }
            $result[$nodeid] = ['inputkind' => $response->inputkind, 'multifillmode' => $mode, 'values' => []];
        }
        $values = self::read_values($responses);
        foreach ($responses as $nodeid => $response) {
            foreach ($values[(int) $response->id] ?? [] as $value) {
                unset($value['iscorrect']);
                $result[$nodeid]['values'][] = $value;
            }
        }
        return $result;
    }

    /**
     * Читает сданные работы и отдельно применимую историю для страницы.
     *
     * @param cm_info $cm Проверенный элемент курса.
     * @param int $lessonid ID зафиксированного урока.
     * @param int $userid ID действующего пользователя.
     * @param list<int> $owners Допущенные целые задания и самостоятельные виджеты.
     * @param array<int,array{ownerid:int,stepid:?int,nodetype:string,checkable:?bool}> $responsenodes Допущенные виджеты.
     * @param array<int,array{state:string,rows:array,accepted:array,completed:bool}> $speaking Подтверждённый контекст speaking.
     * @param int|null $contentversion Версия отображаемой публикации.
     * @param array<int,array> $contexts Совместные ключи по владельцам.
     * @return array{accepted:array<int,array{attemptid:int,ownerid:int,timesubmitted:int,steps:?array,
     *     result:?array{correctunits:int,totalunits:int}}>,work:array<int,array>,
     *     completed:array<int,bool>,responseattempts:array<int,int>,historicalowners:array<int,int>}
     *     Работы и внутренние подтверждения снимка. historicalowners связывает виджет с прежним владельцем
     *     для проверки доступа к описанию источника перед показом.
     */
    public static function read(
        cm_info $cm,
        int $lessonid,
        int $userid,
        array $owners,
        array $responsenodes,
        array $speaking,
        ?int $contentversion = null,
        array $contexts = [],
    ): array {
        $attempts = self::latest_attempts($cm, $lessonid, $userid, $owners, identityonly: false, contexts: $contexts);
        $ownerbynode = [];
        foreach ($responsenodes as $nodeid => $node) {
            $ownerbynode[$nodeid] = $node['ownerid'];
        }
        $responses = self::exact_responses($lessonid, self::response_pairs($attempts, $ownerbynode), identityonly: false);
        $ordinary = array_diff_key($attempts, $speaking);
        $proofnodes = array_filter(
            array_keys($ownerbynode),
            static fn(int $id): bool => $id !== $ownerbynode[$id] && isset($ordinary[$ownerbynode[$id]]),
        );
        $proofs = self::response_attempts(array_intersect_key($responses, array_fill_keys($proofnodes, true)));
        $history = self::read_history($cm, $lessonid, $userid, $ownerbynode, $responses, $speaking, $contexts);
        $values = self::read_values($responses + $history);

        $results = self::attempt_results($lessonid, $attempts);
        $accepted = [];
        foreach ($ordinary as $ownerid => $attempt) {
            $accepted[$ownerid] = [
                'attemptid' => (int) $attempt->id,
                'ownerid' => $ownerid,
                'timesubmitted' => (int) $attempt->timesubmitted,
                'steps' => self::decode_steps($attempt->steps),
                'result' => $results[$ownerid] ?? null,
            ];
        }
        $completed = self::completed($owners, $attempts, $speaking);
        $reviews = self::read_reviews($cm, $lessonid, $userid, $ordinary);
        $display = self::display_works(
            $attempts,
            $ownerbynode,
            $responses,
            $history,
            $values,
            $completed,
            $reviews,
            $contentversion,
            $results,
        );
        return [
            'accepted' => $accepted,
            'work' => $display['work'],
            'completed' => $completed,
            'responseattempts' => $proofs,
            'historicalowners' => $display['historicalowners'],
        ];
    }

    /**
     * Читает последние принятые доказательства обычных работ для расчёта.
     *
     * @param cm_info $cm Допущенный элемент.
     * @param int $lessonid ID урока.
     * @param int $userid Субъект расчёта.
     * @param list<int> $owners Обязательные владельцы.
     * @param array<int,array> $contexts Совместный ключ для каждого совместного владельца.
     * @return array<int,bool> Факты работы по владельцу.
     */
    public static function completion(cm_info $cm, int $lessonid, int $userid, array $owners, array $contexts = []): array {
        $attempts = self::latest_attempts($cm, $lessonid, $userid, $owners, identityonly: false, contexts: $contexts);
        return self::completed($owners, $attempts, []);
    }

    /**
     * Читает календарные факты и готовность итоговых работ по полным допущенным ключам.
     *
     * @param cm_info $cm Проверенный элемент курса.
     * @param int $lessonid Зафиксированный урок.
     * @param int $userid Автор сдач.
     * @param list<array{ownerid:int,assignmentid:?int,passno:?int}> $keys Допущенные ключи.
     * @param list<int>|null $history Индексы ключей внутри OR, null запрашивает все границы.
     * @return array<int,array> Готовность, календарные границы и интервалы по индексам входа.
     */
    public static function progress_facts(
        cm_info $cm,
        int $lessonid,
        int $userid,
        array $keys,
        ?array $history = null,
    ): array {
        global $DB;

        $facts = [];
        $groups = [];
        $history = array_fill_keys($history ?? array_keys($keys), true);
        foreach ($keys as $index => $key) {
            $valid = $key['ownerid'] > 0 && (($key['assignmentid'] === null && $key['passno'] === null)
                || ($key['assignmentid'] > 0 && $key['passno'] > 0));
            $facts[$index] = [
                'ready' => $valid ? false : null, 'firstsubmitted' => null, 'lastsubmitted' => null,
                'lastid' => null, 'readysince' => null, 'readysinceid' => null, 'intervals' => [],
            ];
            if ($valid) {
                $group = self::progress_key($key['ownerid'], $key['assignmentid'], $key['passno']);
                $groups[$group]['key'] = $key;
                $groups[$group]['indexes'][] = $index;
                $groups[$group]['history'] = ($groups[$group]['history'] ?? false) || isset($history[$index]);
            }
        }
        if ($groups === []) {
            return $facts;
        }

        $DB->mark_tables_for_primary('smoothlingua_attempt', 'smoothlingua_grpwork');
        foreach (array_chunk($groups, self::BATCH_SIZE, true) as $batch) {
            foreach (self::progress_batch($cm, $lessonid, $userid, $batch) as $group => $rows) {
                foreach ($batch[$group]['indexes'] as $index) {
                    $facts[$index] = self::progress_intervals($rows, isset($history[$index]));
                }
            }
        }
        return $facts;
    }

    /** Кодирует точный трёхчастный рабочий ключ внутри одной области автора. */
    private static function progress_key(int $nodeid, ?int $assignmentid, ?int $passno): string {
        return $nodeid . ':' . $assignmentid . ':' . $passno;
    }

    /** Возвращает итоги и только нужные границы смены готовности, без ответов и тел попыток. */
    private static function progress_batch(cm_info $cm, int $lessonid, int $userid, array $batch): array {
        global $DB;

        $params = ['instanceid' => $cm->instance, 'lessonid' => $lessonid, 'courseid' => $cm->course, 'userid' => $userid];
        $predicates = [];
        $history = [];
        foreach (array_values($batch) as $index => $entry) {
            $key = $entry['key'];
            $params["progressnode$index"] = $key['ownerid'];
            $scope = 'g.id IS NULL';
            if ($key['assignmentid'] !== null) {
                $scope = "g.assignmentid = :progressassignment$index AND g.passno = :progresspass$index";
                $params["progressassignment$index"] = $key['assignmentid'];
                $params["progresspass$index"] = $key['passno'];
            }
            $match = "(a.nodeid = :progressnode$index AND $scope)";
            $predicates[] = $match;
            if ($entry['history']) {
                $history[] = "WHEN $match THEN 1";
            }
        }
        // Moodle DML требует уникальных имён каждого вхождения параметра.
        $historycase = '0';
        if (count($history) === count($batch)) {
            $historycase = '1';
        } else if ($history !== []) {
            $historycase = 'CASE ' . implode(' ', $history) . ' ELSE 0 END';
            $historycase = preg_replace_callback('/:(progress\w+)/', static function (array $match) use (&$params): string {
                $params['hist' . $match[1]] = $params[$match[1]];
                return ':hist' . $match[1];
            }, $historycase);
        }

        $allowed = implode(' OR ', $predicates);
        $from = self::attempt_scope_sql();
        $part = 'PARTITION BY a.nodeid, g.assignmentid, g.passno';
        $sequence = "$part ORDER BY a.timesubmitted, a.id";
        $partition = 'PARTITION BY nodeid, assignmentid, passno';
        $sql = "SELECT id, nodeid, assignmentid, passno, timesubmitted, iscomplete, previousready,
                       firstsubmitted, lastsubmitted, seq, lastseq, lastbad, keepshistory
                  FROM (
                        SELECT bounds.*,
                               MAX(CASE WHEN iscomplete = 1 THEN 0 ELSE seq END) OVER ($partition) AS lastbad
                          FROM (
                                SELECT a.id, a.nodeid, g.assignmentid, g.passno, a.timesubmitted, a.iscomplete,
                                       COALESCE(LAG(a.iscomplete) OVER ($sequence), 0) AS previousready,
                                       MIN(a.timesubmitted) OVER ($part) AS firstsubmitted,
                                       MAX(a.timesubmitted) OVER ($part) AS lastsubmitted,
                                       ROW_NUMBER() OVER ($sequence) AS seq,
                                       COUNT(*) OVER ($part) AS lastseq,
                                       $historycase AS keepshistory
                                  $from AND a.timesubmitted > 0 AND ($allowed)
                               ) bounds
                       ) runs
                 WHERE seq = lastseq
                    OR (seq = lastbad + 1 AND iscomplete = 1)
                    OR (keepshistory = 1 AND previousready <> iscomplete)
              ORDER BY timesubmitted, id";

        $result = [];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
            $key = self::progress_key(
                (int) $row->nodeid,
                $row->assignmentid === null ? null : (int) $row->assignmentid,
                $row->passno === null ? null : (int) $row->passno,
            );
            $result[$key][] = $row;
        }
        return $result;
    }

    /** Сворачивает упорядоченные границы в полуоткрытые интервалы и точный последний результат. */
    private static function progress_intervals(array $rows, bool $history): array {
        $last = end($rows);
        $intervals = [];
        $readysince = null;
        foreach ($rows as $row) {
            $point = [(int) $row->timesubmitted, (int) $row->id];
            $ready = (int) $row->iscomplete === 1;
            if ($ready && (int) $row->seq === (int) $row->lastbad + 1) {
                $readysince = $point;
            }
            if (!$history || $ready === ((int) $row->previousready === 1)) {
                continue;
            }
            if ($ready) {
                $intervals[] = ['from' => $point, 'until' => null];
            } else if ($intervals !== []) {
                $intervals[array_key_last($intervals)]['until'] = $point;
            }
        }
        if (!$history && $readysince !== null) {
            $intervals[] = ['from' => $readysince, 'until' => null];
        }
        return [
            'ready' => (int) $last->iscomplete === 1, 'firstsubmitted' => (int) $last->firstsubmitted,
            'lastsubmitted' => (int) $last->lastsubmitted, 'lastid' => (int) $last->id,
            'readysince' => $readysince[0] ?? null, 'readysinceid' => $readysince[1] ?? null, 'intervals' => $intervals,
        ];
    }

    /**
     * Читает готовность каждого участника точно для роли согласованного прохода.
     *
     * @param cm_info $cm Элемент курса.
     * @param array $publication Текущая публикация.
     * @param array $assignment ID назначения, цели, прохода и роли по участникам.
     * @param int|null $deadlinens Абсолютный дедлайн импорта.
     * @param array<int,list<int>>|null $speakingnodesbyuser Речевые обязательства из того же расчёта.
     * @return array<int,?bool> Результат по каждому участнику.
     */
    public static function assignment_completion(
        cm_info $cm,
        array $publication,
        array $assignment,
        ?int $deadlinens = null,
        ?array &$speakingnodesbyuser = null,
    ): array {
        $completion = [];
        $speakingnodesbyuser = [];
        foreach ($assignment['roles'] as $userid => $role) {
            if ($deadlinens !== null && hrtime(true) >= $deadlinens) {
                throw new moodle_exception('importprofilelimit', 'mod_smoothlingua');
            }
            $completion[$userid] = snapshot::pass_progress($cm, $publication, $userid, $assignment, $role, $speakingnodes);
            $speakingnodesbyuser[$userid] = $speakingnodes;
        }
        if ($deadlinens !== null && hrtime(true) >= $deadlinens) {
            throw new moodle_exception('importprofilelimit', 'mod_smoothlingua');
        }
        return $completion;
    }

    /**
     * Возвращает ID последней принятой попытки владельца внутри одного рабочего ключа.
     *
     * @param cm_info $cm Проверенный элемент курса.
     * @param int $lessonid Стабильный ID урока.
     * @param int $userid Автор работы.
     * @param int $ownerid Владелец попытки.
     * @param array $context Совместный ключ либо пустой личный контекст.
     * @return int|null Последняя принятая попытка.
     */
    public static function latest_id(cm_info $cm, int $lessonid, int $userid, int $ownerid, array $context): ?int {
        global $DB;

        $DB->mark_tables_for_primary('smoothlingua_attempt');
        $attempt = self::latest_attempts($cm, $lessonid, $userid, [$ownerid], true, [$ownerid => $context])[$ownerid] ?? null;
        return $attempt === null ? null : (int) $attempt->id;
    }

    /**
     * Выбирает последнюю целую работу в точном контексте каждого владельца.
     *
     * @param cm_info $cm Проверенный элемент курса.
     * @param int $lessonid ID зафиксированного урока.
     * @param int $userid ID действующего пользователя.
     * @param list<int> $owners Допущенные стабильные ID владельцев.
     * @param bool $identityonly Ограничить результат ID попытки и владельца.
     * @param array<int,array> $contexts Совместные ключи по владельцам.
     * @return array<int,stdClass> По одному результату на владельца в порядке его ID.
     */
    private static function latest_attempts(
        cm_info $cm,
        int $lessonid,
        int $userid,
        array $owners,
        bool $identityonly,
        array $contexts = [],
    ): array {
        $attempts = [];
        foreach (self::group_contexts($owners, $contexts) as $scope) {
            foreach (array_chunk($scope['nodes'], self::BATCH_SIZE) as $batch) {
                $attempts += self::attempt_batch($cm, $lessonid, $userid, $batch, $identityonly, $scope['context']);
            }
        }
        ksort($attempts, SORT_NUMERIC);
        return $attempts;
    }

    /**
     * Сводит ID нод к пачкам с одинаковой областью чтения.
     *
     * @param list<int> $nodes Проверенные ID нод.
     * @param array<int,array> $contexts Контексты по ID нод.
     * @return array Пачки нод по связанному рабочему ключу.
     */
    private static function group_contexts(array $nodes, array $contexts): array {
        $groups = [];
        foreach (array_unique($nodes) as $nodeid) {
            if (!is_int($nodeid) || $nodeid <= 0) {
                continue;
            }
            $context = $contexts[$nodeid] ?? [];
            $key = ($context['assignmentid'] ?? '') . ':' . ($context['passno'] ?? '');
            $groups[$key]['context'] = $context;
            $groups[$key]['nodes'][] = $nodeid;
        }
        return $groups;
    }

    /**
     * Читает пачку последних попыток с одинаковой областью сдачи.
     *
     * @param cm_info $cm Проверенный элемент курса.
     * @param int $lessonid ID урока.
     * @param int $userid ID автора.
     * @param list<int> $batch ID владельцев.
     * @param bool $identityonly Ограничить список полей.
     * @param array $context Совместный ключ или отсутствие назначения.
     * @return array<int,stdClass> Попытки по владельцу.
     */
    private static function attempt_batch(
        cm_info $cm,
        int $lessonid,
        int $userid,
        array $batch,
        bool $identityonly,
        array $context,
    ): array {
        global $DB;

        [$in, $params] = $DB->get_in_or_equal($batch, SQL_PARAMS_NAMED, 'owner');
        [$current, $later, $scopeparams] = self::work_conditions($context);
        $fields = $identityonly ? 'a.id, a.nodeid' : 'a.id, a.nodeid, a.timesubmitted,
            a.iscomplete, a.ispeerreviewed, a.isteacherreviewed, a.steps';
        $from = self::attempt_scope_sql();
        $sql = "SELECT $fields
                 $from AND a.nodeid $in AND a.timesubmitted IS NOT NULL AND $current
                   AND NOT EXISTS (SELECT 1
                                     FROM {smoothlingua_attempt} later
                                LEFT JOIN {smoothlingua_grpwork} gl ON gl.attemptid = later.id
                                    WHERE later.nodeid = a.nodeid AND later.userid = a.userid AND $later
                                      AND (later.timesubmitted > a.timesubmitted OR (
                                          later.timesubmitted = a.timesubmitted AND later.id > a.id)))";
        $params += ['instanceid' => $cm->instance, 'lessonid' => $lessonid, 'courseid' => $cm->course, 'userid' => $userid];
        $attempts = $DB->get_records_sql($sql, $params + $scopeparams);
        return array_column($attempts, null, 'nodeid');
    }

    /** Ограничивает попытки разрешённым экземпляром урока и точным автором. */
    private static function attempt_scope_sql(): string {
        return "FROM {smoothlingua_attempt} a
                JOIN {smoothlingua_node} n ON n.id = a.nodeid
                JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                JOIN {smoothlingua} s ON s.lessonid = l.id AND s.course = l.courseid
           LEFT JOIN {smoothlingua_grpwork} g ON g.attemptid = a.id
               WHERE s.id = :instanceid AND l.id = :lessonid AND l.courseid = :courseid AND a.userid = :userid";
    }

    /**
     * Связывает текущую и более позднюю попытки с одной областью сдачи.
     *
     * @param array $context Совместный ключ или отсутствие назначения.
     * @return array Условия для строк g и gl и их параметры DML.
     */
    private static function work_conditions(array $context): array {
        if (!isset($context['assignmentid'])) {
            return ['g.id IS NULL', 'gl.id IS NULL', []];
        }
        return [
            'g.assignmentid = :assignmentid AND g.passno = :passno',
            'gl.assignmentid = g.assignmentid AND gl.passno = g.passno',
            ['assignmentid' => $context['assignmentid'], 'passno' => $context['passno']],
        ];
    }

    /**
     * Перечисляет собственные принятые работы по уроку, включая ушедшие роли.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $userid Автор из текущей Moodle-сессии.
     * @param int|null $beforeattemptid Курсор по ID ранее выданной попытки.
     * @param int $limit Максимальное число возвращаемых попыток.
     * @return list<array> Допущенные работы в обратном порядке ID.
     */
    public static function list_history(cm_info $cm, int $userid, ?int $beforeattemptid, int $limit): array {
        $rows = self::history_rows($cm, $userid, null, $beforeattemptid, max(1, min(100, $limit)));
        $result = [];
        foreach ($rows as $row) {
            $history = self::history_context($cm, $userid, $row);
            if ($history !== null) {
                $result[] = self::history_summary($row, $history);
            }
        }
        return $result;
    }

    /**
     * Открывает один собственный сохранённый результат без выдачи живой ветви.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $userid Автор из текущей Moodle-сессии.
     * @param int $attemptid Точный ID принятой попытки.
     * @param bool $details Читать сохранённые ответы и факты проверки обычной работы.
     * @return array|null Сохранённая работа с ответами или ограниченной историей speaking.
     */
    public static function read_history_attempt(cm_info $cm, int $userid, int $attemptid, bool $details = true): ?array {
        global $DB;

        // Реплика может отставать от удаления работы или назначения между проверками.
        $transaction = $DB->want_read_replica() && !$DB->is_transaction_started() ? $DB->start_delegated_transaction() : null;
        try {
            $stored = self::resolve_history_attempt($cm, $userid, $attemptid);
            $transaction?->allow_commit();
        } catch (Throwable $exception) {
            $transaction?->rollback($exception);
            throw $exception;
        }
        if ($stored === null) {
            return null;
        }
        ['attempt' => $attempt, 'summary' => $summary] = $stored;
        if (!$details || isset($summary['speaking'])) {
            return $summary;
        }
        $lessonid = (int) $attempt->lessonid;
        $work = self::accepted_ordinary($attemptid, $lessonid, $summary['label']);
        $ownerid = (int) $attempt->nodeid;
        $reviews = self::read_reviews($cm, $lessonid, $userid, [$ownerid => $attempt])[$ownerid] ?? [];
        return $summary + [
            'answers' => self::history_answers($work['answers']),
            'reviews' => array_intersect_key($reviews, self::REVIEW_FLAGS),
        ];
    }

    /** Выдаёт только сохранённые строки ответа с исходными подписями в порядке записи. */
    private static function history_answers(array $answers): array {
        $saved = [];
        foreach ($answers as $answer) {
            if ($answer['responseid'] !== null) {
                $saved[$answer['responseid']] = array_intersect_key($answer, array_fill_keys([
                    'label', 'inputkind', 'values', 'result', 'feedback',
                ], true));
            }
        }
        ksort($saved, SORT_NUMERIC);
        return array_values($saved);
    }

    /**
     * Проверяет автора и сохранённый источник работы до чтения данных отображения.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $userid Автор текущей Moodle-сессии.
     * @param int $attemptid Точный ID принятой попытки.
     * @return array{attempt:stdClass,summary:array}|null Допущенная попытка и её описание.
     */
    private static function resolve_history_attempt(cm_info $cm, int $userid, int $attemptid): ?array {
        $rows = self::history_rows($cm, $userid, $attemptid, null, 1);
        if ($rows === []) {
            return null;
        }
        $attempt = reset($rows);
        $history = self::history_context($cm, $userid, $attempt);
        if ($history === null) {
            return null;
        }
        $summary = self::history_summary($attempt, $history);
        if ($attempt->speakingchatid !== null) {
            $scope = self::accepted_speaking_scope($cm, $userid, $attempt);
            if ($scope === null) {
                return null;
            }
            $summary += ['speaking' => $scope, 'answers' => [], 'reviews' => []];
        }
        return compact('attempt', 'summary');
    }

    /**
     * Сверяет каждую сохранённую строку ответа с неизменяемой формой принятой работы.
     *
     * @return array{owner:array,answers:array,requiresreview:bool,result:array} Факты одного точного источника.
     */
    public static function accepted_ordinary(int $attemptid, int $lessonid, string $ownersource): array {
        global $DB;
        $DB->mark_tables_for_primary('smoothlingua_response', 'smoothlingua_responsevalue', 'smoothlingua_node');
        $sql = "SELECT r.id, n.sourceid, r.inputkind, r.correctunits, r.totalunits, r.feedback, r.timechecked
                  FROM {smoothlingua_response} r
             LEFT JOIN {smoothlingua_node} n ON n.id = r.nodeid AND n.lessonid = :lessonid
                 WHERE r.attemptid = :attemptid";
        $rows = $DB->get_records_sql($sql, ['lessonid' => $lessonid, 'attemptid' => $attemptid]);
        $values = self::read_values($rows);
        foreach ($rows as $row) {
            $row->id = (int) $row->id;
            $row->sourceid = text_storage::decode($row->sourceid);
            $row->correctunits = self::nullable_response_integer($row->correctunits);
            $row->totalunits = self::nullable_response_integer($row->totalunits);
            $row->timechecked = self::nullable_response_integer($row->timechecked);
        }
        return self::accepted_ordinary_records($ownersource, review_snapshot::display($attemptid), $rows, $values);
    }

    /**
     * Сверяет сохранённую геометрию и ответы одного доказанного владельца без чтения текущего урока.
     *
     * @param string $ownersource Декодированный постоянный исходный ID владельца.
     * @param iterable<array> $records Записи потока снимка либо геометрия из уже проверенного потока.
     * @param iterable<stdClass> $responses Ответы одной попытки с декодированными ID, счётчиками и JSON обратной связи.
     * @param array<int,list<array>> $values Декодированные значения по ID ответа в порядке sortindex.
     * @return array{owner:array,answers:array,requiresreview:bool,result:array} Подтверждённые факты.
     * @throws UnexpectedValueException При несогласованности сохранённых данных.
     */
    public static function accepted_ordinary_records(string $ownersource, iterable $records, iterable $responses, array $values): array {
        $byid = self::response_sources($responses, $values);
        $facts = ['owner' => null, 'answers' => [], 'requiresreview' => false, 'result' => ['correctunits' => 0, 'totalunits' => 0]];
        $widget = null;
        foreach ($records as $record) {
            switch ($record['record']) {
                case 'owner':
                    if ($facts['owner'] !== null || $record['sourceid'] !== $ownersource) {
                        throw new UnexpectedValueException('Invalid SmoothLingua saved owner identity.');
                    }
                    $facts['owner'] = $record;
                    break;
                case 'item':
                case 'section':
                case 'file':
                    self::collect_response($widget, $byid, $values, $facts);
                    $widget = ($record['kind'] ?? null) === 'widget' ? $record + ['items' => [], 'options' => []] : null;
                    break;
                case 'input':
                    $widget['items'][$record['inputindex']] = $record['label'];
                    break;
                case 'choice':
                    $widget['options'][$record['choiceindex']] = $record['label'];
                    break;
            }
        }
        self::collect_response($widget, $byid, $values, $facts);
        if ($facts['owner'] === null || $byid !== []) {
            throw new UnexpectedValueException('Invalid SmoothLingua saved response scope.');
        }
        return $facts;
    }

    /** Сверяет уникальность ответов и принадлежность всех наборов значений. */
    private static function response_sources(iterable $responses, array $values): array {
        $byid = $ids = [];
        foreach ($responses as $row) {
            if (!$row instanceof stdClass || !is_int($row->id ?? null) || $row->id <= 0
                    || !is_string($row->sourceid ?? null) || $row->sourceid === '' || !is_string($row->inputkind ?? null)) {
                throw new UnexpectedValueException('Invalid SmoothLingua saved response source.');
            }
            $key = ':' . $row->sourceid;
            if (isset($ids[$row->id]) || isset($byid[$key])) {
                throw new UnexpectedValueException('Duplicate SmoothLingua saved response source.');
            }
            foreach (['correctunits', 'totalunits', 'timechecked'] as $field) {
                if (!property_exists($row, $field) || ($row->$field !== null && !is_int($row->$field))) {
                    throw new UnexpectedValueException('Invalid SmoothLingua saved response number.');
                }
            }
            if (!property_exists($row, 'feedback') || ($row->feedback !== null && !is_string($row->feedback))) {
                throw new UnexpectedValueException('Invalid SmoothLingua saved response feedback.');
            }
            $ids[$row->id] = true;
            $byid[$key] = $row;
        }
        if (array_diff_key($values, $ids) !== []) {
            throw new UnexpectedValueException('Invalid SmoothLingua saved value scope.');
        }
        return $byid;
    }

    /** Нормализует числовую строку базы до передачи чистому доказательству. */
    private static function nullable_response_integer(int|string|null $value): ?int {
        if ($value === null) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT);
        if ($number === false) {
            throw new UnexpectedValueException('Invalid SmoothLingua saved response number.');
        }
        return $number;
    }

    /** Присоединяет сохранённые значения и точные счётчики к одной авторской форме. */
    private static function collect_response(?array $widget, array &$byid, array $values, array &$facts): void {
        if ($widget === null) {
            return;
        }
        $key = ':' . $widget['sourceid'];
        if (isset($facts['answers'][$key])) {
            throw new UnexpectedValueException('Duplicate SmoothLingua saved widget.');
        }
        $row = $byid[$key] ?? null;
        unset($byid[$key]);
        $answer = [
            'responseid' => $row === null ? null : (int) $row->id,
            'label' => $widget['sourceid'],
            'inputkind' => $widget['nodetype'], 'values' => [], 'result' => null, 'feedback' => null, 'inputs' => $widget['items'],
        ];
        if ($row !== null) {
            $answer['values'] = $values[(int) $row->id] ?? [];
            $answer['result'] = self::result($row);
            $answer['feedback'] = self::decode_feedback($row->feedback);
            self::validate_geometry($widget, $row, $answer);
            foreach ($facts['result'] as $field => $sum) {
                $facts['result'][$field] = $sum + ($answer['result'][$field] ?? 0);
            }
            $facts['requiresreview'] = $facts['requiresreview']
                || (!$widget['checkable'] && self::has_input($widget['nodetype'], $widget['initial'], $answer['values']));
        }
        $facts['answers'][$key] = $answer;
    }

    /** Проверяет согласованность типа, адресов, счётчиков и автоматических отметок. */
    private static function validate_geometry(array $widget, stdClass $row, array $answer): void {
        $type = $widget['nodetype'];
        $result = $answer['result'];
        $bothnull = $row->correctunits === null && $row->totalunits === null;
        $checkable = $widget['checkable'];
        if ($row->inputkind !== $type || ($result === null && !$bothnull)
                || ($checkable && ($row->timechecked === null || ($result['totalunits'] ?? 0) !== count($widget['items'])))
                || (!$checkable && ($row->timechecked !== null || ($result['totalunits'] ?? 0) !== 0))) {
            throw new UnexpectedValueException('Invalid SmoothLingua saved response geometry.');
        }
        $written = $type === 'multifill' && !$checkable;
        if ($written && ($answer['feedback']['marks'] ?? []) !== []) {
            throw new UnexpectedValueException('Automatic feedback in SmoothLingua saved written response.');
        }
        self::validate_written_values($row, $answer['values']);
        $form = $widget + [
            'written' => $written,
            'named' => $type === 'ordering' && array_filter($widget['options'], static fn(?string $label): bool => $label !== null) !== [],
        ];
        $inputs = [];
        foreach ($answer['values'] as $value) {
            $inputs[] = array_filter(
                array_intersect_key($value, array_flip(['inputindex', 'textvalue', 'textformat', 'choiceindex', 'placeindex'])),
                static fn(mixed $input): bool => $input !== null,
            );
        }
        $validated = widget_input::values($type, $form, $inputs);
        if (isset($validated['reason'])) {
            throw new UnexpectedValueException('Invalid SmoothLingua saved response address.');
        }
        foreach ($validated as $index => $value) {
            $saved = $answer['values'][$index] + ['textformat' => null];
            $saved['iscorrect'] = null;
            ksort($value);
            ksort($saved);
            if ($value !== $saved) {
                throw new UnexpectedValueException('Invalid SmoothLingua saved response value.');
            }
        }
        foreach ($answer['feedback']['marks'] ?? [] as $mark) {
            if (($mark['inputindex'] !== null && !array_key_exists($mark['inputindex'], $widget['items']))
                    || ($mark['choiceindex'] !== null && !array_key_exists($mark['choiceindex'], $widget['options']))) {
                throw new UnexpectedValueException('Invalid SmoothLingua saved feedback address.');
            }
        }
    }

    /**
     * Разрешает читать голосовые записи в границе собственной принятой речевой работы.
     *
     * @param cm_info $cm Элемент курса после штатного входа.
     * @param int $userid Автор из текущей Moodle-сессии.
     * @param int $attemptid Точный ID сохранённой попытки.
     * @return array|null AccessScope с неизменяемым верхним пределом и без права записи.
     */
    public static function speaking_history_scope(cm_info $cm, int $userid, int $attemptid): ?array {
        return self::read_history_attempt($cm, $userid, $attemptid, details: false)['speaking'] ?? null;
    }

    /**
     * Привязывает речевую сдачу к доступной истории с точной границей.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $userid Действующий автор принятой попытки.
     * @param stdClass $attempt Попытка с сохранённой связью чата и назначения.
     * @return array|null Ограниченный AccessScope при подтверждённой связи.
     */
    private static function accepted_speaking_scope(cm_info $cm, int $userid, stdClass $attempt): ?array {
        if ((int) $attempt->iscomplete !== 1 || ($attempt->assignmentid === null) !== ($attempt->passno === null)
                || ($attempt->passno !== null && (int) $attempt->passno < 1)) {
            return null;
        }
        $assignmentid = $attempt->assignmentid === null ? null : (int) $attempt->assignmentid;
        try {
            $scope = speaking_access::resolve($cm, (int) $attempt->nodeid, $userid, $assignmentid, (int) $attempt->speakingchatid);
        } catch (moodle_exception $exception) {
            if ($exception->module === 'mod_smoothlingua' && $exception->errorcode === 'assignmentaccessdenied') {
                return null;
            }
            throw $exception;
        }
        if ($scope['readtier'] !== ($assignmentid === null ? 'individual' : 'assignment')) {
            return null;
        }
        $through = speaking_submission::accepted_boundary(
            $cm, (int) $attempt->lessonid, (int) $attempt->nodeid, $userid, (int) $attempt->id,
            (int) $attempt->speakingchatid, $assignmentid, $attempt->passno === null ? null : (int) $attempt->passno,
        );
        return $through === null ? null : array_replace($scope, [
            'through' => $through, 'role' => null, 'canwrite' => false, 'cansubmit' => false,
        ]);
    }

    /**
     * Выбирает собственные работы в границах действующего курса и элемента Moodle.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $userid Автор из текущей Moodle-сессии.
     * @param int|null $attemptid Точный ID.
     * @param int|null $beforeattemptid Курсор списка.
     * @param int $limit Размер выборки.
     * @return array<int,stdClass> Строки попыток по ID.
     */
    private static function history_rows(cm_info $cm, int $userid, ?int $attemptid, ?int $beforeattemptid, int $limit): array {
        global $DB, $USER;

        if ($userid <= 0 || $userid !== (int) $USER->id || isguestuser($userid) || $cm->modname !== 'smoothlingua'
                || !$cm->uservisible || $cm->deletioninprogress
                || !has_capability('mod/smoothlingua:view', $cm->context, $userid)) {
            return [];
        }
        $sql = "SELECT a.id, a.nodeid, a.timesubmitted, a.iscomplete, n.lessonid, n.sourceid, g.assignmentid, g.passno,
                       w.chatid AS speakingchatid
                  FROM {smoothlingua_attempt} a
                  JOIN {smoothlingua_node} n ON n.id = a.nodeid
                  JOIN {smoothlingua} s ON s.lessonid = n.lessonid
             LEFT JOIN {smoothlingua_grpwork} g ON g.attemptid = a.id
             LEFT JOIN {smoothlingua_spwork} w ON w.attemptid = a.id
                 WHERE s.id = :instanceid AND s.course = :courseid
                   AND a.userid = :userid AND a.timesubmitted IS NOT NULL";
        $params = ['instanceid' => $cm->instance, 'courseid' => $cm->course, 'userid' => $userid];
        if ($attemptid !== null) {
            $sql .= ' AND a.id = :attemptid';
            $params['attemptid'] = $attemptid;
        }
        if ($beforeattemptid !== null) {
            $sql .= ' AND a.id < :beforeattemptid';
            $params['beforeattemptid'] = $beforeattemptid;
        }
        return $DB->get_records_sql($sql . ' ORDER BY a.id DESC', $params, 0, $limit);
    }

    /**
     * Подтверждает принадлежность сохранённой связки автору и исторической роли.
     *
     * @param cm_info $cm Элемент курса.
     * @param int $userid Автор истории.
     * @param stdClass $attempt Сохранённая попытка.
     * @return array|null Историческая роль, пустой личный контекст или отказ.
     */
    private static function history_context(cm_info $cm, int $userid, stdClass $attempt): ?array {
        if ($attempt->assignmentid === null) {
            return [];
        }
        return assignment_context::history(
            (int) $cm->id, (int) $attempt->nodeid, $userid, (int) $attempt->assignmentid, (int) $attempt->passno,
        );
    }

    /**
     * Формирует краткое описание сохранённой работы для ссылки и самой истории.
     *
     * @param stdClass $attempt Подтверждённая попытка.
     * @param array $history Допущенный исходный контекст назначения.
     * @return array Метаданные принятой работы.
     */
    private static function history_summary(stdClass $attempt, array $history): array {
        return [
            'attemptid' => (int) $attempt->id,
            'timesubmitted' => (int) $attempt->timesubmitted,
            'label' => self::decode($attempt->sourceid),
            'complete' => (int) $attempt->iscomplete === 1,
            'context' => $history,
        ];
    }

    /**
     * Связывает каждый виджет только с попыткой его действующего владельца.
     *
     * @param array<int,stdClass> $attempts Выбранные целые попытки.
     * @param array<int,int> $ownerbynode Запрошенные пары виджет → владелец.
     * @return array<int,int> Пары виджет → попытка.
     */
    private static function response_pairs(array $attempts, array $ownerbynode): array {
        $pairs = [];
        foreach ($ownerbynode as $nodeid => $ownerid) {
            if (is_int($nodeid) && $nodeid > 0 && is_int($ownerid) && isset($attempts[$ownerid])) {
                $pairs[$nodeid] = (int) $attempts[$ownerid]->id;
            }
        }
        return $pairs;
    }

    /**
     * Читает только точные пары попытки и виджета в уроке.
     *
     * @param int $lessonid ID зафиксированного урока.
     * @param array<int,int> $pairs Пары виджет → попытка.
     * @param bool $identityonly Ограничить результат идентификаторами связи.
     * @return array<int,stdClass> Точные строки ответа по ID виджета.
     */
    private static function exact_responses(int $lessonid, array $pairs, bool $identityonly): array {
        global $DB;

        $responses = [];
        $fields = $identityonly ? 'r.id, r.attemptid, r.nodeid' : 'r.id, r.attemptid, r.nodeid, r.inputkind,
            r.correctunits, r.totalunits, r.feedback, a.contentversion, r.timechecked';
        $attemptjoin = $identityonly ? '' : 'JOIN {smoothlingua_attempt} a ON a.id = r.attemptid';
        foreach (array_chunk($pairs, self::BATCH_SIZE, true) as $batch) {
            $nodesbyattempt = [];
            foreach ($batch as $nodeid => $attemptid) {
                $nodesbyattempt[$attemptid][] = $nodeid;
            }
            $conditions = [];
            $params = ['lessonid' => $lessonid];
            foreach ($nodesbyattempt as $attemptid => $nodes) {
                $index = count($conditions);
                [$in, $nodeparams] = $DB->get_in_or_equal($nodes, SQL_PARAMS_NAMED, "n{$index}_");
                $conditions[] = "(r.attemptid = :attempt$index AND r.nodeid $in)";
                $params += ["attempt$index" => $attemptid] + $nodeparams;
            }
            $pairsql = implode(' OR ', $conditions);
            $sql = "SELECT $fields
                      FROM {smoothlingua_response} r
                      JOIN {smoothlingua_node} n ON n.id = r.nodeid
                      $attemptjoin
                     WHERE n.lessonid = :lessonid AND ($pairsql)";
            foreach ($DB->get_records_sql($sql, $params) as $response) {
                $responses[(int) $response->nodeid] = $response;
            }
        }
        return $responses;
    }

    /**
     * Приводит найденные связи ответа к внутренней карте подтверждений.
     *
     * @param array<int,stdClass> $responses Точные строки ответа по ID виджета.
     * @return array<int,int> ID попытки для каждого виджета в порядке ID.
     */
    private static function response_attempts(array $responses): array {
        $proofs = array_map(static fn(stdClass $response): int => (int) $response->attemptid, $responses);
        ksort($proofs, SORT_NUMERIC);
        return $proofs;
    }

    /**
     * Читает сохранённые значения применимых ответов по их ID.
     *
     * @param array<int,stdClass> $responses Выбранные текущие и исторические ответы.
     * @return array<int,list<array>> Значения по ID ответа в исходном порядке.
     */
    private static function read_values(array $responses): array {
        global $DB;

        $values = [];
        $byid = array_column($responses, null, 'id');
        foreach (array_chunk(array_keys($byid), self::BATCH_SIZE) as $batch) {
            $rows = $DB->get_records_list(
                'smoothlingua_responsevalue',
                'responseid',
                $batch,
                'responseid, sortindex',
                'id, responseid, sortindex, inputindex, choiceindex, placeindex, textvalue, textformat,
                 itemlabel, choicelabel, iscorrect',
            );
            foreach ($rows as $row) {
                $values[(int) $row->responseid][] = [
                    'sortindex' => (int) $row->sortindex,
                    'inputindex' => (int) $row->inputindex,
                    'choiceindex' => $row->choiceindex === null ? null : (int) $row->choiceindex,
                    'placeindex' => $row->placeindex === null ? null : (int) $row->placeindex,
                    'textvalue' => self::decode($row->textvalue),
                    'textformat' => self::nullable_response_integer($row->textformat),
                    'itemlabel' => self::decode($row->itemlabel),
                    'choicelabel' => self::decode($row->choicelabel),
                    'iscorrect' => match ($row->iscorrect) {
                        1, '1' => true,
                        0, '0' => false,
                        null => null,
                        default => throw new UnexpectedValueException('Invalid SmoothLingua saved correctness flag.'),
                    },
                ];
            }
        }
        foreach ($byid as $id => $response) {
            self::validate_written_values($response, $values[$id] ?? []);
        }
        return $values;
    }

    /** Сверяет хранимую пару с режимом, координатами и отсутствием автоматической оценки. */
    private static function validate_written_values(stdClass $response, array $values): void {
        $written = $response->inputkind === 'multifill' && $response->timechecked === null;
        if ($written && (count($values) > 1 || $response->correctunits !== null || $response->totalunits !== null)) {
            throw new UnexpectedValueException('Invalid SmoothLingua saved written response geometry.');
        }
        foreach ($values as $value) {
            $format = $value['textformat'] ?? null;
            if (!$written && $format === null) {
                continue;
            }
            if (!$written || !is_int($format) || !is_string($value['textvalue'])
                    || $value['sortindex'] !== 1 || $value['inputindex'] !== 1
                    || $value['choiceindex'] !== null || $value['placeindex'] !== null || $value['iscorrect'] !== null) {
                throw new UnexpectedValueException('Invalid SmoothLingua saved written response value.');
            }
            written_response::validate($value['textvalue'], $format);
        }
    }

    /**
     * Ищет исторический ввод у прежнего владельца допущенного виджета.
     *
     * @param cm_info $cm Проверенный элемент курса.
     * @param int $lessonid ID зафиксированного урока.
     * @param int $userid ID действующего пользователя.
     * @param array<int,int> $ownerbynode Допущенные виджеты и их владельцы.
     * @param array<int,stdClass> $responses Точные строки ответа в принятой работе.
     * @param array<int,array> $speaking Подтверждённые speaking-контексты.
     * @param array<int,array> $contexts Совместные ключи по владельцам.
     * @return array<int,stdClass> Последний собственный ответ по каждому перенесённому виджету.
     */
    private static function read_history(
        cm_info $cm,
        int $lessonid,
        int $userid,
        array $ownerbynode,
        array $responses,
        array $speaking,
        array $contexts,
    ): array {
        $history = [];
        $moved = [];
        foreach ($ownerbynode as $nodeid => $ownerid) {
            if (!isset($responses[$nodeid]) && !isset($speaking[$ownerid])) {
                $moved[] = $nodeid;
            }
        }
        $nodecontexts = [];
        foreach ($moved as $nodeid) {
            $nodecontexts[$nodeid] = $contexts[$ownerbynode[$nodeid]] ?? [];
        }
        foreach (self::group_contexts($moved, $nodecontexts) as $scope) {
            foreach (array_chunk($scope['nodes'], self::BATCH_SIZE) as $nodes) {
                foreach (self::historical_responses($cm, $lessonid, $userid, $nodes, $scope['context']) as $row) {
                    $nodeid = (int) $row->nodeid;
                    if ((int) $row->ownerid !== $ownerbynode[$nodeid]) {
                        $history[$nodeid] = $row;
                    }
                }
            }
        }
        return $history;
    }

    /**
     * Читает последний личный ответ по стабильной ноде в пределах урока.
     *
     * @param cm_info $cm Проверенный элемент курса.
     * @param int $lessonid ID зафиксированного урока.
     * @param int $userid ID действующего пользователя.
     * @param list<int> $nodes Виджеты без своей принятой работы.
     * @param array $context Совместный ключ виджетов или отсутствие назначения.
     * @return array<int,stdClass> Исторические строки с исходным ID владельца и временем сдачи.
     */
    private static function historical_responses(cm_info $cm, int $lessonid, int $userid, array $nodes, array $context): array {
        global $DB;

        [$current, $later, $scopeparams] = self::work_conditions($context);
        [$nodein, $nodeparams] = $DB->get_in_or_equal($nodes, SQL_PARAMS_NAMED, 'node');
        $sql = "SELECT r.id, r.nodeid, r.inputkind, r.correctunits, r.totalunits, r.feedback, r.timechecked,
                       a.contentversion, a.nodeid AS ownerid, former.sourceid AS ownerlabel, a.timesubmitted
                  FROM {smoothlingua_response} r
                  JOIN {smoothlingua_attempt} a ON a.id = r.attemptid
                  JOIN {smoothlingua_node} n ON n.id = r.nodeid
                  JOIN {smoothlingua_node} former ON former.id = a.nodeid AND former.lessonid = n.lessonid
                  JOIN {smoothlingua_lesson} l ON l.id = n.lessonid
                  JOIN {smoothlingua} s ON s.lessonid = l.id AND s.course = l.courseid
             LEFT JOIN {smoothlingua_grpwork} g ON g.attemptid = a.id
                 WHERE s.id = :instanceid AND l.id = :lessonid AND l.courseid = :courseid
                   AND a.userid = :userid AND a.timesubmitted IS NOT NULL AND $current
                   AND r.nodeid $nodein
                   AND NOT EXISTS (SELECT 1
                                     FROM {smoothlingua_response} rr
                                     JOIN {smoothlingua_attempt} later ON later.id = rr.attemptid
                                     JOIN {smoothlingua_node} ln ON ln.id = later.nodeid AND ln.lessonid = n.lessonid
                                LEFT JOIN {smoothlingua_grpwork} gl ON gl.attemptid = later.id
                                    WHERE rr.nodeid = r.nodeid AND later.userid = a.userid AND $later
                                      AND (later.timesubmitted > a.timesubmitted OR (
                                          later.timesubmitted = a.timesubmitted AND later.id > a.id)))";
        $params = ['instanceid' => $cm->instance, 'lessonid' => $lessonid, 'courseid' => $cm->course, 'userid' => $userid];
        return $DB->get_records_sql($sql, $params + $nodeparams + $scopeparams);
    }

    /**
     * Суммирует сохранённые счётчики попытки, если известны результаты всех её ответов.
     *
     * @param int $lessonid Стабильный ID урока.
     * @param array<int,stdClass> $attempts Попытки выбранных владельцев.
     * @return array<int,array{correctunits:int,totalunits:int}> Точные суммы по владельцу.
     */
    private static function attempt_results(int $lessonid, array $attempts): array {
        global $DB;

        $results = [];
        $owners = [];
        foreach ($attempts as $ownerid => $attempt) {
            $owners[(int) $attempt->id] = $ownerid;
        }
        foreach (array_chunk(array_keys($owners), self::BATCH_SIZE) as $batch) {
            [$in, $params] = $DB->get_in_or_equal($batch, SQL_PARAMS_NAMED, 'attempt');
            $sql = "SELECT r.attemptid, SUM(r.correctunits) AS correctunits, SUM(r.totalunits) AS totalunits
                      FROM {smoothlingua_response} r
                      JOIN {smoothlingua_node} n ON n.id = r.nodeid AND n.lessonid = :lessonid
                     WHERE r.attemptid $in AND r.timechecked IS NOT NULL
                  GROUP BY r.attemptid
                    HAVING COUNT(*) = COUNT(CASE WHEN r.correctunits >= 0 AND r.totalunits >= r.correctunits THEN 1 END)";
            foreach ($DB->get_records_sql($sql, $params + ['lessonid' => $lessonid]) as $row) {
                $result = self::result($row);
                if ($result !== null) {
                    $results[$owners[(int) $row->attemptid]] = $result;
                }
            }
        }
        return $results;
    }

    /**
     * Декодирует сохранённый маршрут владельца и доказанные маршруты шагов.
     *
     * @param string|null $value Хранимый JSON или NULL прежней попытки.
     * @return array{route:list<array{blockid:string,branchid:string}>,steps:list<array{stepid:string,route:list<array>}>}|null Доказательства.
     * @throws UnexpectedValueException При повреждённой структуре.
     */
    public static function decode_steps(?string $value): ?array {
        if ($value === null) {
            return null;
        }
        $data = self::decode_object($value);
        if (count($data) !== 2 || !is_array($data['steps'] ?? null) || !array_is_list($data['steps'])) {
            throw new UnexpectedValueException('Invalid step proofs');
        }
        $route = self::decode_route($data['route'] ?? null);
        $steps = [];
        foreach ($data['steps'] as $entry) {
            if (!$entry instanceof stdClass || count((array) $entry) !== 2
                    || !self::source_id($entry->stepid ?? null) || isset($steps[':' . $entry->stepid])) {
                throw new UnexpectedValueException('Invalid step proof');
            }
            $steps[':' . $entry->stepid] = ['stepid' => $entry->stepid, 'route' => self::decode_route($entry->route ?? null)];
        }
        return ['route' => $route, 'steps' => array_values($steps)];
    }

    /**
     * Проверяет точные авторские пары и отсутствие повторных блоков.
     *
     * @param mixed $value Список из JSON.
     * @return list<array{blockid:string,branchid:string}> Подтверждённые пары.
     */
    private static function decode_route(mixed $value): array {
        if (!is_array($value) || !array_is_list($value)) {
            throw new UnexpectedValueException('Invalid route');
        }
        $route = [];
        foreach ($value as $pair) {
            if (!$pair instanceof stdClass || count((array) $pair) !== 2 || !self::source_id($pair->blockid ?? null)
                    || !self::source_id($pair->branchid ?? null) || isset($route[':' . $pair->blockid])) {
                throw new UnexpectedValueException('Invalid route choice');
            }
            $route[':' . $pair->blockid] = ['blockid' => $pair->blockid, 'branchid' => $pair->branchid];
        }
        return array_values($route);
    }

    /**
     * Декодирует структурную часть обратной связи одной сохранённой ноды.
     *
     * @param string|null $value Хранимый JSON или NULL прежней попытки.
     * @return array{marks:list<array>,incomplete?:bool}|null Отметки без текстов эталонов.
     * @throws UnexpectedValueException При повреждённой структуре.
     */
    public static function decode_feedback(?string $value): ?array {
        if ($value === null) {
            return null;
        }
        $data = self::decode_object($value);
        $incomplete = array_key_exists('incomplete', $data);
        if (count($data) !== ($incomplete ? 2 : 1) || ($incomplete && !is_bool($data['incomplete']))
                || !is_array($data['marks'] ?? null) || !array_is_list($data['marks'])) {
            throw new UnexpectedValueException('Invalid response feedback');
        }
        $marks = [];
        foreach ($data['marks'] as $entry) {
            $mark = $entry instanceof stdClass ? (array) $entry : [];
            if (!self::valid_mark($mark)) {
                throw new UnexpectedValueException('Invalid feedback mark');
            }
            $key = $mark['scope'] . ':' . $mark['inputindex'] . ':' . $mark['choiceindex'];
            if (isset($marks[$key])) {
                throw new UnexpectedValueException('Duplicate feedback mark');
            }
            $marks[$key] = $mark;
        }
        return ['marks' => array_values($marks)] + ($incomplete ? ['incomplete' => $data['incomplete']] : []);
    }

    /**
     * Подтверждает наличие корректного адреса структурной отметки.
     *
     * @param array $mark Отметка из JSON.
     * @return bool Допустимая область, координаты и результат.
     */
    private static function valid_mark(array $mark): bool {
        if (count($mark) !== 4 || !array_key_exists('inputindex', $mark) || !array_key_exists('choiceindex', $mark)
                || !in_array($mark['mark'] ?? null, ['correct', 'incorrect', 'missing'], true)) {
            return false;
        }
        $input = $mark['inputindex'];
        $choice = $mark['choiceindex'];
        $missing = $mark['mark'] === 'missing';
        return match ($mark['scope'] ?? null) {
            'field', 'group' => self::positive_index($input) && $choice === null,
            'choice' => self::positive_index($input) && self::positive_index($choice) && !$missing,
            'placement' => $missing
                ? (self::positive_index($input) && $choice === null) || ($input === null && self::positive_index($choice))
                : self::positive_index($input) && self::positive_index($choice),
            default => false,
        };
    }

    /**
     * Подтверждает исходный положительный номер, представимый браузером.
     *
     * @param mixed $value Номер из JSON.
     * @return bool Допустимый номер.
     */
    private static function positive_index(mixed $value): bool {
        return is_int($value) && $value > 0 && $value <= 9007199254740991;
    }

    /**
     * Подтверждает точную непустую строку исходного ID.
     *
     * @param mixed $value Строка из JSON.
     * @return bool Допустимый идентификатор.
     */
    private static function source_id(mixed $value): bool {
        return is_string($value) && $value !== '';
    }

    /**
     * Различает JSON-объекты и массивы до проверки их полей.
     *
     * @param string $value Строка хранилища Moodle DML.
     * @return array Поля JSON-объекта.
     */
    private static function decode_object(string $value): array {
        try {
            $object = json_decode($value, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UnexpectedValueException('Invalid work metadata JSON', 0, $exception);
        }
        if (!$object instanceof stdClass) {
            throw new UnexpectedValueException('Invalid work metadata object');
        }
        return (array) $object;
    }

    /**
     * Выбирает подтверждённое завершение из соответствующего владельцу источника.
     *
     * @param list<int> $owners Допущенные владельцы.
     * @param array<int,stdClass> $attempts Выбранные целые попытки.
     * @param array<int,array> $speaking Подтверждённые speaking-контексты.
     * @return array<int,bool> Подтверждённые состояния по ID владельца.
     */
    private static function completed(array $owners, array $attempts, array $speaking): array {
        $completed = [];
        foreach ($owners as $ownerid) {
            if (isset($speaking[$ownerid])) {
                $completed[$ownerid] = $speaking[$ownerid]['completed'] === true && !empty($speaking[$ownerid]['accepted']);
            } else if (isset($attempts[$ownerid])) {
                $completed[$ownerid] = (int) $attempts[$ownerid]->iscomplete === 1;
            }
        }
        return $completed;
    }

    /**
     * Проецирует текущие и исторические работы с независимым статусом целого владельца.
     *
     * @param array<int,stdClass> $attempts Выбранные целые попытки.
     * @param array<int,int> $ownerbynode Допущенные виджеты и владельцы.
     * @param array<int,stdClass> $responses Точные строки ответа в принятой работе.
     * @param array<int,stdClass> $history Исторические строки ответа.
     * @param array<int,list<array>> $values Сохранённые значения по ID ответа.
     * @param array<int,bool> $completed Состояния завершения по ID владельца.
     * @param array<int,array> $reviews Применимые проверки по ID владельца.
     * @param int|null $contentversion Версия отображаемой публикации.
     * @param array<int,array> $results Итоги всей попытки по владельцам.
     * @return array{work:array<int,array>,historicalowners:array<int,int>} Работы и владельцы описанных источников истории.
     */
    private static function display_works(
        array $attempts,
        array $ownerbynode,
        array $responses,
        array $history,
        array $values,
        array $completed,
        array $reviews,
        ?int $contentversion,
        array $results,
    ): array {
        $works = [];
        foreach ($attempts as $ownerid => $attempt) {
            $works[$ownerid] = self::display_work($responses[$ownerid] ?? null, $values, $contentversion);
            $works[$ownerid]['result'] = $results[$ownerid] ?? $works[$ownerid]['result'];
            $peer = $reviews[$ownerid]['peer'] ?? null;
            $teacher = $reviews[$ownerid]['teacher'] ?? null;
            $works[$ownerid]['status'] = [
                'completed' => $completed[$ownerid] ?? false,
                'peerreview' => $peer['state'] ?? null,
                'teacherreview' => $teacher['state'] ?? null,
                'peerreviewurl' => $peer['url'] ?? null,
                'teacherreviewurl' => $teacher['url'] ?? null,
                'reviewdetail' => $reviews[$ownerid]['detail'] ?? null,
            ];
        }
        foreach ($ownerbynode as $nodeid => $ownerid) {
            if ($nodeid !== $ownerid && isset($attempts[$ownerid])) {
                $works[$nodeid] = self::display_work($responses[$nodeid] ?? null, $values, $contentversion);
            }
        }
        $historicalowners = [];
        foreach ($history as $nodeid => $response) {
            $formerownerid = (int) $response->ownerid;
            $details = null;
            if (isset($attempts[$formerownerid])) {
                $historicalowners[$nodeid] = $formerownerid;
                $details = [
                    'ownerlabel' => self::decode($response->ownerlabel),
                    'timesubmitted' => (int) $response->timesubmitted,
                ];
            }
            $status = $works[$nodeid]['status'] ?? null;
            $works[$nodeid] = self::display_work($response, $values, $contentversion, true, $details);
            $works[$nodeid]['status'] = $status;
        }
        return ['work' => $works, 'historicalowners' => $historicalowners];
    }

    /**
     * Проецирует сохранённый ввод и счётчики одной ноды.
     *
     * @param stdClass|null $response Строка ответа, если она существует.
     * @param array<int,list<array>> $values Сохранённые значения по ID ответа.
     * @param int|null $contentversion Версия отображаемой публикации.
     * @param bool $historical Это история из другой итоговой работы.
     * @param array{ownerlabel:string,timesubmitted:int}|null $historicalwork Подтверждённое происхождение истории.
     * @return array Работа виджета или исходная проекция целого владельца.
     */
    private static function display_work(
        ?stdClass $response,
        array $values,
        ?int $contentversion,
        bool $historical = false,
        ?array $historicalwork = null,
    ): array {
        $versionmatches = $contentversion !== null && isset($response->contentversion)
            && (int) $response->contentversion === $contentversion;
        $feedback = self::decode_feedback($response->feedback ?? null);
        $kind = $response->inputkind ?? null;
        $historical = $historical || ($contentversion !== null && isset($response->contentversion) && !$versionmatches);
        return [
            'status' => null,
            'result' => self::result($response),
            'inputkind' => $kind,
            'values' => $values[$response->id ?? 0] ?? [],
            'historical' => $historical,
            'historicalwork' => $historicalwork,
            'marks' => $versionmatches || $historical ? ($feedback['marks'] ?? []) : [],
            'incomplete' => $versionmatches || $historical ? ($feedback['incomplete'] ?? null) : null,
            'multifillmode' => $kind === 'multifill' && isset($response->contentversion)
                ? (isset($response->timechecked) ? 'inline' : 'textarea')
                : null,
        ];
    }

    /**
     * Принимает только парные валидные сохранённые счётчики.
     *
     * @param stdClass|null $response Строка ответа или агрегат счётчиков попытки.
     * @return array{correctunits:int,totalunits:int}|null Подтверждённые счётчики.
     */
    private static function result(?stdClass $response): ?array {
        if (!isset($response->correctunits, $response->totalunits)) {
            return null;
        }
        $correct = filter_var($response->correctunits, FILTER_VALIDATE_INT);
        $total = filter_var($response->totalunits, FILTER_VALIDATE_INT);
        if ($correct === false || $total === false || $correct < 0 || $correct > $total) {
            return null;
        }
        return ['correctunits' => $correct, 'totalunits' => $total];
    }

    /** Сопоставляет собственные принятые попытки с кратким и подробным выводом встроенной проверки. */
    private static function read_reviews(cm_info $cm, int $lessonid, int $userid, array $attempts): array {
        $context = ['courseid' => (int) $cm->course, 'cmid' => (int) $cm->id, 'lessonid' => $lessonid, 'userid' => $userid];
        $reviews = [];
        $requests = [];
        foreach ($attempts as $ownerid => $attempt) {
            foreach (array_keys(self::REVIEW_FLAGS) as $kind) {
                $requests[] = ['ownerid' => $ownerid, 'attemptid' => (int) $attempt->id, 'kind' => $kind];
            }
            $result = review_result::for_attempt($cm, $userid, (int) $attempt->id);
            if ($result !== null && $result['state'] !== 'none') {
                $reviews[$ownerid]['detail'] = $result;
            }
        }
        if ($requests !== []) {
            foreach ((new review_provider())->outcomes($context, $requests) as $outcome) {
                $reviews[$outcome['ownerid']][$outcome['kind']] = ['state' => $outcome['state'], 'url' => $outcome['url']];
            }
        }
        return $reviews;
    }

    /**
     * Проверяет наличие сохранённого ввода по форме виджета.
     *
     * @param string $kind Тип совместимой строки ответа.
     * @param string|null $initial Исходный авторский текст поля.
     * @param list<array> $values Сохранённые значения строки.
     * @return bool Есть содержательный введённый текст или выбранный экземпляр.
     */
    private static function has_input(string $kind, ?string $initial, array $values): bool {
        if ($kind !== 'question' && $kind !== 'multifill') {
            return array_any($values, static fn(array $value): bool => $value['choiceindex'] > 0);
        }
        $seed = $initial === null ? null : written_response::meaning($initial, (int) FORMAT_PLAIN);
        foreach ($values as $value) {
            $text = $value['textvalue'];
            if ($text === null) {
                continue;
            }
            $format = $value['textformat'] ?? null;
            $meaning = $format === null ? widget_input::normalize_lines($text) : written_response::meaning($text, $format);
            if (widget_input::has_nonblank_text($meaning) && ($seed === null || $meaning !== $seed)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Декодирует сохранённый текст через формат базового хранилища.
     *
     * @param string|null $value Хранимое значение Moodle DML.
     * @return string|null Исходный текст или NULL.
     */
    private static function decode(?string $value): ?string {
        try {
            return text_storage::decode($value);
        } catch (UnexpectedValueException $exception) {
            throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua', '', null, null, $exception);
        }
    }
}
