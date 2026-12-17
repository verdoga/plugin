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

use core\url;
use core_date as date;
use core_user\fields;
use mod_smoothlingua\local\meeting\access;
use mod_smoothlingua\local\meeting\links;
use mod_smoothlingua\local\meeting\locks;
use mod_smoothlingua\local\meeting\reader;

/**
 * Проекция допущенных встреч в шаблоны Moodle.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class meeting_view {
    /** @var int Максимум показанных строк списка или истории. */
    public const int PERPAGE = 25;

    /**
     * Читает состояние и оставляет только привязки из текущего учебного режима.
     *
     * @param int $meetingid Встреча.
     * @param int $userid Участник.
     * @param int $now Время чтения страницы.
     * @return array{state:array,goals:list<array>}|null Проверенная браузерная выдача.
     */
    public static function admitted(int $meetingid, int $userid, int $now): ?array {
        locks::primary();
        $state = reader::state($meetingid, $now);
        $scope = access::browser_meeting($state, $userid);
        return $scope === null ? null : ['state' => $state, 'goals' => $scope['goals']];
    }

    /**
     * Загружает одну порцию, применяет предметный фильтр и проверяет живой допуск.
     *
     * @param int $courseid Курс.
     * @param int $userid Участник.
     * @param int $now Единое время страницы.
     * @param array{meetingids:list<int>,nextafterid:?int} $candidates Исходная порция и сырой курсор.
     * @param callable(array):bool $eligible Предметный фильтр состояния.
     * @return array{admitted:array<int,array{state:array,goals:list<array>}>,nextafterid:?int}
     */
    public static function admitted_batch(int $courseid, int $userid, int $now, array $candidates, callable $eligible): array {
        $batch = reader::states($courseid, $candidates['meetingids'], $now);
        $states = array_filter($batch['states'], $eligible);
        $admitted = access::browser_meetings($courseid, $states, $batch['publications'], $userid);
        $current = reader::unchanged($courseid, $userid, array_intersect_key($batch['versions'], $admitted));
        return ['admitted' => array_intersect_key($admitted, $current), 'nextafterid' => $candidates['nextafterid']];
    }

    /**
     * Пагинирует уже допущенные строки без раскрытия необработанных кандидатов.
     *
     * @param int $afterid Нижняя граница.
     * @param callable(int):array{admitted:array<int,array{state:array,goals:list<array>}>,nextafterid:?int} $batch Порция.
     * @param callable(int,array{state:array,goals:list<array>}):array $project Проекция только отображаемых строк.
     * @return array{rows:list<array>,nextafterid:?int}
     */
    public static function listing(int $afterid, callable $batch, callable $project): array {
        $rows = [];
        do {
            $candidates = $batch($afterid);
            foreach ($candidates['admitted'] as $id => $admitted) {
                if (count($rows) === self::PERPAGE) {
                    return ['rows' => array_values($rows), 'nextafterid' => array_key_last($rows)];
                }
                $rows[$id] = $project($id, $admitted);
            }
            $afterid = $candidates['nextafterid'];
            unset($candidates, $admitted);
        } while ($afterid !== null);
        return ['rows' => array_values($rows), 'nextafterid' => null];
    }

    /**
     * Формирует подписи и строку списка из ранее проверенной встречи.
     *
     * @param array $state Эффективное состояние.
     * @param array $goals Допущенные привязки.
     * @param url $url Адрес строки.
     * @param string|null $linklabel Назначение ссылки в списке.
     * @return array Данные строки.
     */
    public static function row(array $state, array $goals, url $url, ?string $linklabel = null): array {
        return [
            'status' => get_string('meetingstate_' . $state['time_state'], 'mod_smoothlingua'),
            'cancellationpending' => $state['cancellation_pending'],
            'interval' => self::interval($state['proposal']),
            'group' => $goals[0]['groupname'],
            'timezone' => date::get_user_timezone_object()->getName(),
            'lessons' => array_column(links::lessons($goals), 'label'),
            'url' => $url->out(false),
            'linklabel' => $linklabel ?? get_string('meetingdetails', 'mod_smoothlingua'),
        ];
    }

    /**
     * Возвращает актуальные команды, применимые к субъекту на момент чтения.
     *
     * @param array $state Эффективное состояние.
     * @param int $userid Участник.
     * @return list<string> Действия, которые могут открыть форму.
     */
    public static function actions(array $state, int $userid): array {
        if ($state['historical'] || $state['time_state'] === 'assignment_pending') {
            return [];
        }
        $actions = [];
        $time = $state['time_state'];
        if (in_array($time, ['awaiting_confirmation', 'reconfirming'], true)
                && self::pending($state['proposal']['responses'], $userid)) {
            $actions[] = 'accept_time';
        }
        if (in_array($time, ['awaiting_confirmation', 'reconfirming', 'proposal_expired'], true)) {
            $actions[] = 'counterpropose';
        } else if ($time === 'confirmed') {
            $actions[] = 'reschedule';
        }
        $actions[] = 'request_cancellation';
        if ($state['cancellation_pending'] && self::pending($state['cancellation']['responses'], $userid)) {
            $actions[] = 'accept_cancellation';
        }
        return $actions;
    }

    /**
     * Собирает человекочитаемую карточку, историю и доступные учебные адреса.
     *
     * @param array $admitted Проверенная браузерная выдача.
     * @param int $userid Участник.
     * @param int $afterid Курсор истории.
     * @return array Контекст карточки.
     */
    public static function detail(array $admitted, int $userid, int $afterid): array {
        ['state' => $state, 'goals' => $goals] = $admitted;
        $url = new url('/mod/smoothlingua/meeting.php', ['meetingid' => $state['meetingid']]);
        locks::primary();
        $history = reader::history($state['meetingid'], $state['proposalid'], $afterid, self::PERPAGE);
        $versions = array_map(static function (array $version) use ($state): array {
            if ($version['id'] !== $state['proposalid']) {
                return $version;
            }
            $requests = array_map(
                static fn(array $item): array => $item['id'] === ($state['cancellation']['id'] ?? null)
                    ? $state['cancellation'] : $item,
                $version['cancellations'],
            );
            return $state['proposal'] + ['cancellations' => $requests];
        }, $history['proposals']);
        $people = self::people([$state['proposal'] + ['cancellations' => array_filter([$state['cancellation']])], ...$versions]);
        $activitylinks = self::local_urls(links::activities($goals, $userid));
        $actions = self::action_links($state, $userid, $url);
        $next = $history['nextafterid'] === null ? null : new url($url, ['historyafterid' => $history['nextafterid']]);
        $same = $afterid === 0 ? $url : new url($url, ['historyafterid' => $afterid]);
        $successors = array_column($versions, null, 'replacesid');
        return self::row($state, $goals, $url) + [
            'proposalid' => $state['proposalid'],
            'proposalauthor' => self::name($state['proposal']['authorid'], $people),
            'responses' => self::responses($state['proposal']['responses'], $people),
            'cancellation' => $state['cancellation_pending'] ? self::cancellation($state['cancellation'], $people) : null,
            'actions' => $actions,
            'hasactions' => $actions !== [],
            'lessonlinks' => self::local_urls(links::lessons($goals)),
            'activitylinks' => $activitylinks,
            'hasactivities' => $activitylinks !== [],
            'history' => array_map(static fn(array $p): array => self::version($p, $people, $successors, $same, $next), $versions),
            'next' => $next?->out(false),
        ];
    }

    /**
     * Формирует адреса разрешённых форм без секретов сессии.
     *
     * @param array $state Эффективное состояние.
     * @param int $userid Участник.
     * @param url $url Канонический адрес встречи.
     * @return list<array{url:string,label:string}>
     */
    private static function action_links(array $state, int $userid, url $url): array {
        $links = [];
        foreach (self::actions($state, $userid) as $action) {
            $params = ['intent' => $action, 'proposalid' => $state['proposalid']];
            if ($action === 'accept_cancellation') {
                $params['cancelid'] = $state['cancelid'];
            }
            $links[] = [
                'url' => (new url($url, $params))->out(false),
                'label' => get_string('meetingaction_' . $action, 'mod_smoothlingua'),
            ];
        }
        return $links;
    }

    /**
     * Проверяет, ожидается ли ещё голос субъекта.
     *
     * @param list<array> $responses Снимок голосов.
     * @param int $userid Субъект.
     * @return bool Голос ожидается.
     */
    private static function pending(array $responses, int $userid): bool {
        foreach ($responses as $response) {
            if ($response['userid'] === $userid) {
                return $response['timeaccepted'] === null;
            }
        }
        return false;
    }

    /**
     * Получает имена только для ID из допущенных циклов встречи.
     *
     * @param list<array> $versions Снимки текущей и исторических версий.
     * @return array<int,\stdClass> Доступные учётные записи.
     */
    private static function people(array $versions): array {
        global $DB;
        $ids = [];
        foreach ($versions as $version) {
            foreach ([$version, ...$version['cancellations']] as $cycle) {
                foreach ([$cycle['authorid'], ...array_column($cycle['responses'], 'userid')] as $id) {
                    if ($id !== null) {
                        $ids[$id] = true;
                    }
                }
            }
        }
        $columns = implode(',', ['id', ...fields::for_name()->get_required_fields()]);
        $users = [];
        foreach (array_chunk(array_keys($ids), 500) as $batch) {
            [$in, $params] = $DB->get_in_or_equal($batch);
            $users += $DB->get_records_select('user', "deleted = 0 AND id $in", $params, '', $columns);
        }
        return $users;
    }

    /**
     * Строит историческую строку времени со связанными запросами отмены.
     *
     * @param array $version Историческая версия времени.
     * @param array $people Допущенные имена участников.
     * @param array $successors Версии, индексированные предыдущей версией.
     * @param url $url Адрес текущей порции истории.
     * @param url|null $next Адрес следующей порции.
     * @return array Контекст версии.
     */
    private static function version(array $version, array $people, array $successors, url $url, ?url $next): array {
        return [
            'id' => $version['id'],
            'status' => get_string('meetingproposal_' . $version['status'], 'mod_smoothlingua'),
            'reason' => get_string('meetingreason_' . $version['reason'], 'mod_smoothlingua'),
            'interval' => self::interval($version),
            'author' => self::name($version['authorid'], $people),
            'created' => userdate($version['timecreated']),
            'closed' => $version['timeclosed'] === null ? null : userdate($version['timeclosed']),
            'confirmed' => $version['timeconfirmed'] === null ? null : userdate($version['timeconfirmed']),
            'responses' => self::responses($version['responses'], $people),
            'cancellations' => array_map(static fn(array $v): array => self::cancellation($v, $people), $version['cancellations']),
            'replacement' => self::replacement($version, $successors[$version['id']] ?? null, $url, $next),
        ];
    }

    /**
     * Строит адрес следующего предложения в цепочке замен.
     *
     * @param array $version Предыдущая версия.
     * @param array|null $successor Следующая версия в текущей порции.
     * @param url $url Адрес текущей порции истории.
     * @param url|null $next Адрес следующей порции.
     * @return array{label:string,url:string,reason?:string}|null Ссылка на следующее предложение.
     */
    private static function replacement(array $version, ?array $successor, url $url, ?url $next): ?array {
        if ($successor !== null) {
            return [
                'label' => get_string('meetingreplacedby', 'mod_smoothlingua', self::interval($successor)),
                'url' => (new url($url, [], 'meeting-proposal-' . $successor['id']))->out(false),
                'reason' => $successor['reason'] === 'counterproposed' ? get_string('meetingreason_counterproposed', 'mod_smoothlingua') : '',
            ];
        }
        return $next !== null && in_array($version['status'], ['superseded', 'expired'], true) ? [
            'label' => get_string('meetingnextproposal', 'mod_smoothlingua'), 'url' => $next->out(false),
        ] : null;
    }

    /**
     * Строит строку запроса отмены со снимком голосов.
     *
     * @param array $request Версия запроса.
     * @param array $people Допущенные имена участников.
     * @return array Контекст запроса.
     */
    private static function cancellation(array $request, array $people): array {
        return [
            'id' => $request['id'],
            'status' => get_string('meetingcancellation_' . $request['status'], 'mod_smoothlingua'),
            'author' => self::name($request['authorid'], $people),
            'created' => userdate($request['timecreated']),
            'closed' => $request['timeclosed'] === null ? null : userdate($request['timeclosed']),
            'responses' => self::responses($request['responses'], $people),
        ];
    }

    /**
     * Форматирует имя сохранившегося участника или нейтральную подпись.
     *
     * @param int|null $id ID записи пользователя.
     * @param array $people Допущенные имена участников.
     * @return string Имя.
     */
    private static function name(?int $id, array $people): string {
        if ($id === null) {
            return get_string('meetingunknownauthor', 'mod_smoothlingua');
        }
        return isset($people[$id]) ? fullname($people[$id]) : get_string('meetingunknownparticipant', 'mod_smoothlingua');
    }

    /**
     * Строит фактические статусы голосов и даты ответа.
     *
     * @param array $responses Снимок голосов.
     * @param array $people Допущенные имена участников.
     * @return list<array> Строки голосов.
     */
    private static function responses(array $responses, array $people): array {
        return array_map(static fn(array $row): array => [
            'name' => self::name($row['userid'], $people),
            'accepted' => $row['timeaccepted'] === null ? null : userdate($row['timeaccepted']),
        ], $responses);
    }

    /**
     * Форматирует обе границы интервала с их смещениями в часовом поясе зрителя.
     *
     * @param array $version Версия времени.
     * @return string Локальный интервал.
     */
    private static function interval(array $version): string {
        $start = $version['timestart'];
        $minutes = $version['durationmins'];
        $end = $start + MINSECS * $minutes;
        $timezone = date::get_user_timezone();
        return get_string('meetinginterval', 'mod_smoothlingua', (object) [
            'start' => userdate($start, '', $timezone) . ' ' . date_format_string($start, '%z', $timezone),
            'end' => userdate($end, '', $timezone) . ' ' . date_format_string($end, '%z', $timezone),
            'minutes' => $minutes,
        ]);
    }

    /**
     * Переводит проверенные локальные адреса в данные Mustache.
     *
     * @param array $links Допустимые адреса.
     * @return list<array{label:string,url:string}>
     */
    private static function local_urls(array $links): array {
        return array_values(array_map(static fn(array $link): array => [
            'label' => $link['label'],
            'url' => $link['url']->out(false),
        ], $links));
    }
}
