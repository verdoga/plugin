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
 * Применение действий плеера и фиксация принятой работы.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace mod_smoothlingua\local\player;

use completion_info;
use core\exception\moodle_exception;
use core\lock\lock;
use core\lock\lock_config;
use dml_exception;
use mod_smoothlingua\local\autocheck\checker;
use core\task\manager as task_manager;
use mod_smoothlingua\completion\custom_completion;
use mod_smoothlingua\local\assignment\cycle;
use mod_smoothlingua\local\content\deletion_fence;
use mod_smoothlingua\local\review\course_settings;
use mod_smoothlingua\task\process_review_source;
use mod_smoothlingua\task\refresh_assignment_completion;
use mod_smoothlingua\local\content\identity;
use mod_smoothlingua\local\content\reader;
use mod_smoothlingua\local\content\text_storage;
use stdClass;
use Throwable;
use UnexpectedValueException;

/**
 * Согласует состояние просмотра с сохраняемой учебной попыткой.
 *
 * @internal Вызывается после проверки формы POST и Moodle sesskey.
 */
final class submission {
    /** @var int Ожидание блокировки при одном запросе плеера. */
    private const int LOCK_TIMEOUT = 2;

    /** @var int Верхняя граница записей повтора в одном состоянии просмотра. */
    private const int REPLAY_LIMIT = 12;

    /**
     * Выполняет одно действие для допущенного текущего пользователя.
     *
     * @param snapshot $snapshot Снимок текущего контекста Moodle.
     * @param array $request Проверенный конверт действия.
     * @return array Исход по протоколу плеера.
     */
    public static function execute(snapshot $snapshot, array $request): array {
        $url = null;
        try {
            $replay = $snapshot->replay_binding($request['ownerid']);
            $url = $replay['refreshurl'];
            $replay['mode'] = 'learner';
            $stored = self::stored_attempt($replay, $request);
            if ($stored !== null) {
                return self::replay_attempt($snapshot, $replay, $request, self::intent_hash($replay, $request), $stored, $url);
            }
            $owner = $snapshot->submission_owner($request['ownerid'], $request['viewnonce']);
            $hash = self::intent_hash($owner, $request);
            $scope = $snapshot->check_scope($request, replay: true);
            $replayed = self::replay_state($scope['state'], $request, $hash, $url);
            if ($replayed !== null) {
                return $replayed;
            }
            $scope = $snapshot->check_scope($request);
            self::require_version($scope, $request);
            $transition = self::transition($scope, $request);
            if (isset($transition['kind'])) {
                return $transition;
            }
            if ($transition['final'] && $owner['mode'] === 'learner') {
                return self::finalize($snapshot, $owner, $scope, $request, $hash, $transition, $url);
            }
            return self::save_transition($snapshot, $owner, $request, $hash, $transition);
        } catch (moodle_exception $exception) {
            return self::exception_response($exception, $url);
        } catch (UnexpectedValueException) {
            return self::error('lessonerror', 'invalidcontentlink');
        }
    }

    /**
     * Принимает разрешённый просмотр материалов точно для текущей личной роли.
     *
     * @param snapshot $snapshot Снимок авторизованного просмотра.
     * @param array $request Проверенные поля POST.
     * @return array Итог команды и текущая строка назначения.
     */
    public static function record_material_view(snapshot $snapshot, array $request): array {
        $owner = $snapshot->assignment_binding($request['page'], $request['nodeid']);
        $course = deletion_fence::lock_course($owner['courseid'], self::LOCK_TIMEOUT, 30);
        if ($course === false) {
            throw new moodle_exception('temporarilyunavailable', 'mod_smoothlingua');
        }
        $lesson = $lock = null;
        try {
            $lesson = self::take_lock('mod_smoothlingua_import', 'lesson:' . $owner['sourcekey']);
            $lock = cycle::lock_assignment($request['assignmentid']);
            if ($lock === false) {
                $lock = null;
                throw new moodle_exception('temporarilyunavailable', 'mod_smoothlingua');
            }
            $result = self::commit_material_view($snapshot, $owner, $request);
        } finally {
            try {
                $lock?->release();
            } finally {
                try {
                    $lesson?->release();
                } finally {
                    $course->release();
                }
            }
        }
        if ($result['changed']) {
            self::refresh_after_commit($owner);
        }
        return ['status' => $result['changed'] ? 'recorded' : 'already_recorded', 'context' => $result['context']];
    }

    /**
     * Фиксирует изменение прохождения и необходимую задачу одной транзакцией.
     *
     * @param snapshot $snapshot Снимок для повторного чтения под блокировками.
     * @param array $owner Контекст элемента и учащегося.
     * @param array $request Проверенные поля POST.
     * @return array Результат записи владельца назначения.
     */
    private static function commit_material_view(snapshot $snapshot, array $owner, array $request): array {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $context = $snapshot->reload()->material_view_context(
                $request['viewnonce'], $request['page'], $request['nodeid'], $request['assignmentid'],
                $request['passno'], $request['marker'],
            );
            $result = cycle::record_completion($context, true, time());
            if ($result['changed']) {
                self::queue_completion($owner);
            }
            $transaction->allow_commit();
            return $result;
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
    }

    /**
     * Строит хеш исходного намерения без чтения действующей публикации и сессии.
     *
     * @param array $owner Допущенный стабильный владелец.
     * @param array $request Проверенный конверт действия.
     * @return string Канонический SHA-256.
     */
    private static function intent_hash(array $owner, array $request): string {
        $intent = [
            'userid' => $owner['userid'],
            'mode' => $owner['mode'],
            'cmid' => $owner['cmid'],
            'ownerid' => $request['ownerid'],
            'contentid' => $request['contentid'],
            'page' => $request['page'],
            'viewnonce' => $request['viewnonce'],
            'workversion' => $request['workversion'],
            'operation' => $request['operation'],
            'stepid' => $request['stepid'] ?? null,
        ];
        if (isset($request['assignmentid'], $request['passno'])) {
            $intent += ['assignmentid' => $request['assignmentid'], 'passno' => $request['passno']];
        }
        foreach (['managedchoices', 'freechoices'] as $name) {
            $choices = $request[$name];
            usort($choices, static fn(array $a, array $b): int => $a['blockid'] <=> $b['blockid']);
            $intent[$name] = array_map(static function (array $pair): array {
                return ['blockid' => $pair['blockid'], 'branchid' => $pair['branchid']]
                    + (isset($pair['viewkey']) ? ['viewkey' => $pair['viewkey']] : []);
            }, $choices);
        }
        $input = [];
        foreach ($request['input'] as $node) {
            $values = self::sort_values($node['values']);
            $input[] = ['nodeid' => $node['nodeid'], 'values' => array_map(self::intent_value(...), $values)];
        }
        usort($input, static fn(array $a, array $b): int => strcmp($a['nodeid'], $b['nodeid']));
        $intent['input'] = $input;
        return hash('sha256', self::json($intent));
    }

    /**
     * Оставляет только исходные координаты и значение, в фиксированном порядке.
     *
     * @param array $value Проверенная запись ввода.
     * @return array Каноническая запись для хеширования.
     */
    private static function intent_value(array $value): array {
        $result = ['inputindex' => $value['inputindex']];
        if (array_key_exists('textvalue', $value)) {
            return $result + ['textvalue' => $value['textvalue']];
        }
        return $result + ['choiceindex' => $value['choiceindex']]
            + (isset($value['placeindex']) ? ['placeindex' => $value['placeindex']] : []);
    }

    /**
     * Сортирует значения по исходным координатам.
     *
     * @param list<array> $values Значения одного виджета.
     * @return list<array> Исходный порядок полей и выбранных экземпляров.
     */
    private static function sort_values(array $values): array {
        usort($values, static fn(array $a, array $b): int => [
            $a['inputindex'], $a['choiceindex'] ?? 0, $a['placeindex'] ?? 0,
        ] <=> [
            $b['inputindex'], $b['choiceindex'] ?? 0, $b['placeindex'] ?? 0,
        ]);
        return $values;
    }

    /**
     * Ищет принятое учебное намерение до сверки текущих координат формы.
     *
     * @param array $owner Допущенная область владельца.
     * @param array $request Исходное намерение.
     * @return stdClass|null Найденная итоговая попытка.
     */
    private static function stored_attempt(array $owner, array $request): ?stdClass {
        global $DB;

        if ($owner['mode'] !== 'learner') {
            return null;
        }
        $DB->mark_tables_for_primary('smoothlingua_attempt');
        $attempt = $DB->get_record('smoothlingua_attempt', [
            'nodeid' => $request['ownerid'],
            'userid' => $owner['userid'],
            'submissionkey' => $request['requestid'],
        ], 'id, submissionhash, timesubmitted');
        if ($attempt === false) {
            return null;
        }
        if ($attempt->timesubmitted === null || !is_string($attempt->submissionhash)) {
            throw new UnexpectedValueException('Invalid accepted submission');
        }
        return $attempt;
    }

    /**
     * Подтверждает уже записанную попытку, даже если исходный просмотр истёк.
     *
     * @param snapshot $snapshot Текущий допущенный снимок.
     * @param array $owner Текущая область владельца.
     * @param array $request Исходное намерение.
     * @param string $hash Хеш намерения.
     * @param stdClass $attempt Сохранённая попытка операции.
     * @param string $url Безопасный актуальный вход.
     * @return array Совпавшее подтверждение или конфликт намерений.
     */
    private static function replay_attempt(
        snapshot $snapshot,
        array $owner,
        array $request,
        string $hash,
        stdClass $attempt,
        string $url,
    ): array {
        $history = $snapshot->replay_context((int) $attempt->id);
        if ($history === null) {
            return self::error('denied', 'accessdenied', $url);
        }
        if (!hash_equals($attempt->submissionhash, $hash)
                || ($history['assignmentid'] ?? null) !== ($request['assignmentid'] ?? null)
                || ($history['passno'] ?? null) !== ($request['passno'] ?? null)) {
            return self::error('conflict', 'requestconflict', $url);
        }
        process_review_source::after_acceptance((int) $attempt->id);
        $response = self::success($owner, $request, null, null, (int) $attempt->id, [], 'replayed', $url);
        if ($owner['contentid'] !== $request['contentid']) {
            return $response;
        }
        try {
            $scope = $snapshot->check_scope($request, replay: true);
        } catch (moodle_exception) {
            return $response;
        }
        $current = self::replay_state($scope['state'], $request, $hash, $url);
        return ($current['attemptid'] ?? null) === (string) $attempt->id ? $current : $response;
    }

    /**
     * Читает результат принятого намерения из этой области просмотра.
     *
     * @param array $state Текущее состояние просмотра автора работы.
     * @param array $request Исходное намерение.
     * @param string $hash Хеш запроса.
     * @param string $url Безопасный актуальный вход.
     * @return array|null Найденный результат или NULL для нового намерения.
     */
    private static function replay_state(array $state, array $request, string $hash, string $url): ?array {
        $entry = $state['requests'][$request['requestid']] ?? null;
        if ($entry === null) {
            return null;
        }
        if (!hash_equals($entry['hash'], $hash)) {
            return self::error('conflict', 'requestconflict', $url);
        }
        $response = $entry['response'];
        $response['state'] = 'replayed';
        if ($response['workversion'] !== $state['workversion']) {
            $response['stepid'] = null;
            $response['workversion'] = null;
            $response['outcome'] = null;
            $response['actions'] = [];
            $response['refreshurl'] = $url;
        } else {
            $response['stepid'] = $state['stepid'] === null ? null : (string) $state['stepid'];
        }
        return $response;
    }

    /**
     * Сравнивает версию и точный активный шаг нового действия.
     *
     * @param array $scope Допущенный контекст.
     * @param array $request Проверенный запрос.
     */
    private static function require_version(array $scope, array $request): void {
        if ($scope['state']['workversion'] !== $request['workversion']
                || (isset($request['stepid']) && $scope['state']['stepid'] !== $request['stepid'])) {
            throw new moodle_exception('workchanged', 'mod_smoothlingua');
        }
    }

    /**
     * Вычисляет допустимый переход без записи состояния или учебных строк.
     *
     * @param array $scope Допущенная область и текущее состояние.
     * @param array $request Проверенное действие.
     * @return array Подготовленный переход либо ошибка значений.
     */
    private static function transition(array $scope, array $request): array {
        $state = $scope['state'];
        $operation = $request['operation'];
        if ($operation === 'redo') {
            return self::restart($scope);
        }
        if ($state['finalized']) {
            throw new moodle_exception('workchanged', 'mod_smoothlingua');
        }
        if ($operation === 'nextstep' || $operation === 'redostep') {
            return self::continue_step($scope, $operation);
        }
        if ($operation === 'submit' && $scope['stepped']) {
            if ($request['input'] !== []) {
                return self::error('requesterror', 'invalidrequest');
            }
            return self::confirm_steps($scope);
        }
        if ($operation === 'check' && isset($state['steps'][$request['stepid']])) {
            throw new moodle_exception('workchanged', 'mod_smoothlingua');
        }

        $evaluation = self::evaluate($scope, $request['input']);
        if (isset($evaluation['kind'])) {
            return $evaluation;
        }
        if ($operation === 'check') {
            return self::accept_step($scope, $evaluation);
        }
        $state['route'] = $scope['route'];
        $state['responses'] = $evaluation['responses'];
        $state['outcome'] = $evaluation['outcome'];
        return self::finished($state, self::passed($evaluation['outcome']));
    }

    /**
     * Возвращает исходный вид работы с тем же baseline.
     *
     * @param array $scope Допущенная область владельца.
     * @return array Переход к началу.
     */
    private static function restart(array $scope): array {
        $state = $scope['state'];
        if (!$state['finalized']) {
            throw new moodle_exception('workchanged', 'mod_smoothlingua');
        }
        $stepid = $scope['steps'][0]['stepid'] ?? null;
        $state['steps'] = [];
        $state['outcome'] = null;
        $state['responses'] = [];
        $state['finalized'] = false;
        $state['reset'] = true;
        $state['attemptid'] = null;
        $state['stepid'] = $stepid;
        $state['route'] = $scope['ownerroute'];
        $state['actions'] = [$stepid === null ? 'submit' : 'check'];
        return ['state' => $state, 'final' => false, 'outcome' => null];
    }

    /**
     * Переходит после ключа либо сбрасывает один текущий шаг.
     *
     * @param array $scope Допущенная область с активным шагом.
     * @param string $operation Команда следующего шага или его повтора.
     * @return array Подготовленный переход.
     */
    private static function continue_step(array $scope, string $operation): array {
        $state = $scope['state'];
        $stepid = $state['stepid'];
        $accepted = $state['steps'][$stepid] ?? null;
        $next = self::next_step($scope['steps'], $stepid);
        if ($accepted === null) {
            throw new moodle_exception('workchanged', 'mod_smoothlingua');
        }

        if ($operation === 'nextstep') {
            if (!$accepted['passed'] || !$accepted['hasanswers'] || $next === null) {
                throw new moodle_exception('workchanged', 'mod_smoothlingua');
            }
            $state['stepid'] = $next;
        } else {
            if ($accepted['passed'] && $accepted['outcome']['state'] !== 'nocheck') {
                throw new moodle_exception('workchanged', 'mod_smoothlingua');
            }
            unset($state['steps'][$stepid]);
            $state['route'] = self::combined_route($scope['ownerroute'], $state['steps']);
        }
        $state['outcome'] = null;
        $state['actions'] = ['check'];
        return ['state' => $state, 'final' => false, 'outcome' => null];
    }

    /**
     * Запоминает результат текущего шага и выбирает допустимое продолжение.
     *
     * @param array $scope Допущенная область с активным шагом.
     * @param array $evaluation Результат и значения текущего шага.
     * @return array Подготовленный промежуточный или итоговый переход.
     */
    private static function accept_step(array $scope, array $evaluation): array {
        $state = $scope['state'];
        $stepid = $state['stepid'];
        $step = self::find_step($scope['steps'], $stepid);
        $next = self::next_step($scope['steps'], $stepid);
        $outcome = $evaluation['outcome'];
        $passed = self::passed($outcome);
        $state['steps'][$stepid] = [
            'sourceid' => $step['sourceid'],
            'route' => $scope['route'],
            'outcome' => $outcome,
            'responses' => $evaluation['responses'],
            'passed' => $passed,
            'hasanswers' => $step['hasanswers'],
        ];
        $state['route'] = self::combined_route($scope['ownerroute'], $state['steps']);
        $state['outcome'] = $outcome;
        if (!$passed) {
            $state['actions'] = ['redostep'];
        } else if ($next === null) {
            if ($outcome['state'] === 'checked') {
                return self::finish_steps($scope, $state, $outcome);
            }
            $state['actions'] = ['submit', 'redostep'];
        } else if ($step['hasanswers']) {
            $state['actions'] = $outcome['state'] === 'nocheck' ? ['nextstep', 'redostep'] : ['nextstep'];
        } else {
            $state['stepid'] = $next;
            $state['actions'] = ['check'];
        }
        return ['state' => $state, 'final' => false, 'outcome' => $outcome];
    }

    /**
     * Подтверждает уже принятый последний шаг без автопроверки.
     *
     * @param array $scope Текущий допущенный контекст.
     * @return array Подготовленная итоговая сдача.
     */
    private static function confirm_steps(array $scope): array {
        $state = $scope['state'];
        $stepid = $state['stepid'];
        if ($stepid === null || ($state['steps'][$stepid]['outcome']['state'] ?? null) !== 'nocheck'
                || self::next_step($scope['steps'], $stepid) !== null) {
            throw new moodle_exception('workchanged', 'mod_smoothlingua');
        }
        return self::finish_steps($scope, $state, null);
    }

    /**
     * Собирает непрерывную последовательность принятых шагов и итоговый счёт.
     *
     * @param array $scope Проверенный список шагов в авторском порядке.
     * @param array $state Кандидат состояния с принятым последним шагом.
     * @param array|null $outcome Результат вызванного checker, если он вызывался текущим действием.
     * @return array Итоговый переход с доказательствами всех шагов.
     */
    private static function finish_steps(array $scope, array $state, ?array $outcome): array {
        $responses = [];
        $proofs = [];
        $nodes = [];
        foreach ($scope['steps'] as $step) {
            $accepted = $state['steps'][$step['stepid']] ?? null;
            if ($accepted === null || !$accepted['passed'] || $accepted['sourceid'] !== $step['sourceid']) {
                throw new moodle_exception('workchanged', 'mod_smoothlingua');
            }
            foreach ($accepted['responses'] as $response) {
                if (isset($responses[$response['nodeid']])) {
                    throw new moodle_exception('invalidcontentlink', 'mod_smoothlingua');
                }
                $responses[$response['nodeid']] = $response;
            }
            $nodes = [...$nodes, ...$accepted['outcome']['nodes']];
            $proofs[] = ['stepid' => $step['sourceid'], 'route' => $accepted['route']];
        }
        $state['responses'] = array_values($responses);
        $state['outcome'] = self::aggregate($nodes);
        $transition = self::finished($state, true, $proofs);
        $transition['outcome'] = $outcome;
        return $transition;
    }

    /**
     * Оформляет итоговое состояние, общие для обычной сдачи и сдачи шагов.
     *
     * @param array $state Кандидат состояния с готовыми ответами.
     * @param bool $completed Достигнут порог внутреннего Completed.
     * @param array $proofs Список подтверждённых шагов.
     * @return array Подготовленный финал.
     */
    private static function finished(array $state, bool $completed, array $proofs = []): array {
        $state['finalized'] = true;
        $state['reset'] = false;
        $state['stepid'] = null;
        $state['actions'] = ['redo'];
        $state['completed'] = $completed;
        return [
            'state' => $state,
            'final' => true,
            'outcome' => $state['outcome'],
            'proof' => ['route' => $state['route'], 'steps' => $proofs],
        ];
    }

    /**
     * Сохраняет подтверждённый выбор всех принятых шагов.
     *
     * @param array $route Маршрут владельца.
     * @param array $steps Подтверждённые состояния шагов.
     * @return list<array> Уникальные пары блока и ветви.
     */
    private static function combined_route(array $route, array $steps): array {
        $combined = [];
        foreach ([$route, ...array_column($steps, 'route')] as $pairs) {
            foreach ($pairs as $pair) {
                $block = ':' . $pair['blockid'];
                if (isset($combined[$block]) && $combined[$block] !== $pair) {
                    throw new moodle_exception('workchanged', 'mod_smoothlingua');
                }
                $combined[$block] = $pair;
            }
        }
        return array_values($combined);
    }

    /**
     * Находит текущий шаг среди допущенных кандидатов.
     *
     * @param list<array> $steps Шаги в авторском порядке.
     * @param int $stepid ID действующего шага.
     * @return array Метаданные шага.
     */
    private static function find_step(array $steps, int $stepid): array {
        foreach ($steps as $step) {
            if ($step['stepid'] === $stepid) {
                return $step;
            }
        }
        throw new moodle_exception('workchanged', 'mod_smoothlingua');
    }

    /**
     * Определяет следующий допущенный шаг в авторском порядке.
     *
     * @param list<array> $steps Кандидаты по текущему владельцу.
     * @param int $stepid ID действующего шага.
     * @return int|null ID следующего шага либо NULL для последнего.
     */
    private static function next_step(array $steps, int $stepid): ?int {
        foreach ($steps as $index => $step) {
            if ($step['stepid'] === $stepid) {
                return $steps[$index + 1]['stepid'] ?? null;
            }
        }
        throw new moodle_exception('workchanged', 'mod_smoothlingua');
    }

    /**
     * Суммирует готовые результаты принятых шагов.
     *
     * @param list<array> $nodes Результаты всех исходных виджетов.
     * @return array Итог области как в checker.
     */
    private static function aggregate(array $nodes): array {
        $correct = array_sum(array_column($nodes, 'correctunits'));
        $total = array_sum(array_column($nodes, 'totalunits'));
        $outcome = ['state' => $total === 0 ? 'nocheck' : 'checked', 'correctunits' => $correct, 'totalunits' => $total];
        if ($total > 0) {
            $outcome['percent'] = 100.0 * $correct / $total;
        }
        return $outcome + ['nodes' => $nodes];
    }

    /**
     * Применяет точный порог целых счётчиков.
     *
     * @param array $outcome Успешный результат вычислителя.
     * @return bool Прохождение шага или обычной работы.
     */
    private static function passed(array $outcome): bool {
        return $outcome['state'] === 'nocheck' || 2 * $outcome['correctunits'] > $outcome['totalunits'];
    }

    /**
     * Проверяет форму ввода и вызывает вычислитель только для текущей области.
     *
     * @param array $scope Допущенные виджеты в исходном порядке.
     * @param list<array> $input Исходные адреса и значения.
     * @return array Результат с подготовленными строками ответа либо ошибка.
     */
    private static function evaluate(array $scope, array $input): array {
        $byid = [];
        foreach ($scope['widgets'] as $widget) {
            $byid[':' . $widget['sourceid']] = $widget;
        }
        $answers = [];
        foreach ($input as $entry) {
            $address = ':' . $entry['nodeid'];
            if (!isset($byid[$address])) {
                return self::error('requesterror', 'outsidescope');
            }
            if (isset($answers[$address])) {
                return self::error('requesterror', 'duplicatenode') + ['nodeid' => $entry['nodeid']];
            }
            $answers[$address] = self::sort_values($entry['values']);
        }

        $validated = self::validate_values($byid, $answers);
        if (isset($validated['kind'])) {
            return $validated;
        }
        $outcome = self::check_widgets($scope['publication'], $byid, $answers);
        if (!in_array($outcome['state'], ['checked', 'nocheck'], true)) {
            return self::error($outcome['state'], $outcome['reason']) + array_intersect_key(
                array_filter($outcome, static fn(mixed $value): bool => $value !== null),
                array_fill_keys(['nodeid', 'inputindex', 'choiceindex'], true),
            );
        }
        $responses = [];
        foreach ($outcome['nodes'] as $node) {
            $address = ':' . $node['nodeid'];
            $responses[] = self::response($byid[$address], $node, $validated[$address]);
        }
        return ['responses' => $responses, 'outcome' => $outcome];
    }

    /**
     * Подтверждает адреса и минимум ввода по фактической форме виджетов.
     *
     * @param array<string,array> $widgets Допущенные виджеты по исходному ID.
     * @param array<string,list<array>> $answers Исходные записи по этому же адресу.
     * @return array Значения с авторскими подписями либо адресная ошибка.
     */
    private static function validate_values(array $widgets, array $answers): array {
        $values = [];
        $count = 0;
        $actual = false;
        $changed = false;
        $initial = null;
        foreach ($widgets as $address => $widget) {
            try {
                $form = self::widget_form($widget);
            } catch (UnexpectedValueException) {
                return self::error('lessonerror', 'invalidwidgetdata') + ['nodeid' => $widget['sourceid']];
            }
            $count += count($form['items']);
            $rows = self::widget_values($widget['nodetype'], $form, $answers[$address] ?? []);
            if (isset($rows['kind'])) {
                return $rows + ['nodeid' => $widget['sourceid']];
            }
            $values[$address] = $rows;
            foreach ($rows as $row) {
                $text = $row['textvalue'];
                $actual = $actual || $text === null || self::has_nonblank_text($text);
                if ($form['initial'] !== null && $text !== null) {
                    $initial = $form['initial'];
                    $changed = self::normalize_lines($text) !== self::normalize_lines($initial);
                }
            }
        }
        if ($count === 0 || ($count === 1 && $initial !== null && $initial !== '' ? $changed : $actual)) {
            return $values;
        }
        return self::error('requesterror', 'emptyinput');
    }

    /** Определяет, есть ли в поле содержательный текст по правилу плеера. */
    public static function has_nonblank_text(string $text): bool {
        return preg_match('/[^\s\p{Z}]/u', $text) === 1;
    }

    /**
     * Сверяет авторские поля и подписи с проекцией допущенного виджета.
     *
     * @param array $widget Виджет с исходным типом и плеерными данными.
     * @return array Контракт координат и подписей конкретной формы.
     */
    public static function widget_form(array $widget): array {
        $display = $widget['displaydata'];
        $data = $display['data'];
        if ($display['widgeterror']) {
            throw new UnexpectedValueException('Invalid widget data');
        }
        $type = $widget['nodetype'];
        $form = ['items' => [], 'options' => [], 'initial' => null, 'named' => false];
        if ($type === 'question' || $type === 'multifill') {
            return self::text_form($type, $widget['checkable'] === true, $display) + $form;
        }
        if ($type === 'singleChoice' || $type === 'multipleChoice' || $type === 'matching') {
            $form['items'] = $type === 'matching' ? self::collection($data, 'items', 'item', 1) : [1 => null];
            $form['options'] = self::collection($data, 'options', 'option', 2);
            return $form;
        }
        $form['items'] = self::collection($data, 'items', 'item', 2);
        $positions = self::collection($data, 'positions', 'position', 2, optional: true);
        $form['options'] = $positions ?? array_fill(1, count($form['items']), null);
        $form['named'] = $positions !== null;
        return $form;
    }

    /**
     * Определяет адреса текстовых полей и исходный текст textarea.
     *
     * @param string $type Тип текстового виджета.
     * @param bool $checkable Флаг подготовленного inline multifill.
     * @param array $display Поля и подготовленные координаты проекции.
     * @return array Исходные адреса, подписи и авторское начальное значение.
     */
    private static function text_form(string $type, bool $checkable, array $display): array {
        $bodies = [];
        foreach ($display['data'] as $entry) {
            if ($entry['datatype'] === 'text' && $entry['datarole'] === 'body') {
                $bodies[] = $entry['value'] ?? '';
            }
        }
        if ($type === 'question') {
            $labels = array_filter($bodies, static fn(string $text): bool => $text !== '');
            return ['items' => [1 => $labels === [] ? null : reset($labels)]];
        }
        if (!$checkable) {
            return ['items' => [1 => null], 'initial' => implode("\n", $bodies)];
        }
        if ($display['gaps'] === []) {
            throw new UnexpectedValueException('Missing prepared gaps');
        }
        return ['items' => array_fill_keys(array_column($display['gaps'], 'inputindex'), null)];
    }

    /**
     * Читает одну прямую авторскую коллекцию в исходном порядке.
     *
     * @param list<array> $data Допущенные данные отображения.
     * @param string $role Роль коллекции.
     * @param string $member Роль исходного экземпляра.
     * @param int $minimum Минимальный размер действительной коллекции.
     * @param bool $optional Разрешить отсутствие необязательной коллекции.
     * @return array<int,string>|null Точные исходные подписи с индексом от 1.
     */
    private static function collection(
        array $data,
        string $role,
        string $member,
        int $minimum,
        bool $optional = false,
    ): ?array {
        $entries = array_values(array_filter($data, static fn(array $entry): bool => $entry['datarole'] === $role));
        if ($entries === [] && $optional) {
            return null;
        }
        if (count($entries) !== 1 || $entries[0]['datatype'] !== 'collection' || !is_array($entries[0]['value'])
                || count($entries[0]['value']) < $minimum) {
            throw new UnexpectedValueException('Invalid widget collection');
        }
        $labels = [];
        foreach ($entries[0]['value'] as $entry) {
            if ($entry['datatype'] !== 'text' || $entry['datarole'] !== $member || !is_string($entry['value'])) {
                throw new UnexpectedValueException('Invalid widget collection item');
            }
            $labels[count($labels) + 1] = $entry['value'];
        }
        return $labels;
    }

    /**
     * Проверяет адреса одного виджета и добавляет точные исходные подписи.
     *
     * @param string $type Авторский тип виджета.
     * @param array $form Исходные поля и доступные экземпляры.
     * @param list<array> $input Ввод в исходном порядке.
     * @return array Подтверждённые значения либо адресная ошибка.
     */
    public static function widget_values(string $type, array $form, array $input): array {
        $rows = [];
        $seen = [];
        $placements = [];
        $text = $type === 'question' || $type === 'multifill';
        foreach ($input as $value) {
            $index = $value['inputindex'];
            $choice = $value['choiceindex'] ?? null;
            $place = $value['placeindex'] ?? null;
            $address = $type === 'multipleChoice' ? "$index:$choice" : $index;
            if (!array_key_exists($index, $form['items']) || ($text !== array_key_exists('textvalue', $value))
                    || (!$text && !array_key_exists($choice, $form['options'])) || ($form['named'] !== ($place !== null))) {
                return self::value_error('invalidinput', $index, $choice);
            }
            if (isset($seen[$address])) {
                return self::value_error('duplicateinput', $index, $choice);
            }
            $seen[$address] = true;
            if ($type === 'ordering') {
                $position = $place ?? 1;
                if (isset($placements[$choice][$position])) {
                    return self::value_error('duplicateinput', $index, $choice);
                }
                $placements[$choice][$position] = true;
            }
            $rows[] = [
                'sortindex' => count($rows) + 1,
                'inputindex' => $index,
                'choiceindex' => $choice,
                'placeindex' => $place,
                'textvalue' => $value['textvalue'] ?? null,
                'itemlabel' => $form['items'][$index],
                'choicelabel' => $form['options'][$choice] ?? null,
                'iscorrect' => null,
            ];
        }
        foreach ($placements as $choice => $positions) {
            if (max(array_keys($positions)) !== count($positions)) {
                return self::value_error('invalidinput', null, $choice);
            }
        }
        return $rows;
    }

    /**
     * Формирует диагностику одного значения из допущённой ноды.
     *
     * @param string $reason Машинный код причины.
     * @param int|null $input Исходное поле или перемещаемый экземпляр.
     * @param int|null $choice Исходный вариант или место назначения.
     * @return array Диагностика запроса.
     */
    private static function value_error(string $reason, ?int $input, ?int $choice): array {
        return self::error('requesterror', $reason)
            + ($input === null ? [] : ['inputindex' => $input])
            + ($choice === null ? [] : ['choiceindex' => $choice]);
    }

    /**
     * Сравнивает авторский и присланный многострочный текст в одной форме переносов.
     *
     * @param string $text Исходный или присланный текст.
     * @return string Строка с переносами LF.
     */
    public static function normalize_lines(string $text): string {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * Читает эталоны проверяемых нод и передаёт вычислителю только его адреса.
     *
     * @param array $publication Зафиксированная публикация плеера.
     * @param array<string,array> $widgets Виджеты в авторском порядке.
     * @param array<string,list<array>> $answers Допущённые значения.
     * @return array Результат вычислителя.
     */
    private static function check_widgets(array $publication, array $widgets, array $answers): array {
        $placementids = [];
        foreach ($widgets as $widget) {
            if ($widget['checkable'] === true) {
                $placementids[] = $widget['placementid'];
            }
        }
        $keys = reader::read_check_keys($publication, $placementids);
        $scope = [];
        $input = [];
        foreach ($widgets as $address => $widget) {
            $scope[] = [
                'nodeid' => $widget['sourceid'],
                'nodetype' => $widget['nodetype'],
                'checkable' => $widget['checkable'],
                'keys' => $keys[$widget['placementid']] ?? [],
            ];
            if ($widget['checkable'] === true && !empty($answers[$address])) {
                $values = $answers[$address];
                foreach ($values as &$value) {
                    unset($value['placeindex']);
                }
                unset($value);
                $input[] = ['nodeid' => $widget['sourceid'], 'values' => $values];
            }
        }
        return checker::check($scope, $input);
    }

    /**
     * Делит вычисленные отметки между введёнными значениями и структурной историей.
     *
     * @param array $widget Допущённая стабильная нода.
     * @param array $result Результат checker по этой ноде.
     * @param list<array> $values Введённые значения с исходными подписями.
     * @return array Готовая строка ответа и её значения.
     */
    private static function response(array $widget, array $result, array $values): array {
        $marks = [];
        $structural = [];
        foreach ($result['marks'] as $mark) {
            if ($mark['mark'] === 'missing' || $mark['scope'] === 'group') {
                $structural[] = $mark;
            } else {
                $marks[$mark['inputindex'] . ':' . $mark['choiceindex']] = $mark['mark'] === 'correct';
            }
        }
        foreach ($values as &$value) {
            $address = $value['inputindex'] . ':' . $value['choiceindex'];
            $value['iscorrect'] = $marks[$address] ?? null;
        }
        unset($value);
        return [
            'nodeid' => $widget['nodeid'],
            'inputkind' => $widget['nodetype'],
            'result' => ['correctunits' => $result['correctunits'], 'totalunits' => $result['totalunits']],
            'checked' => $widget['checkable'] === true,
            'values' => $values,
            'feedback' => ['marks' => $structural] + array_intersect_key($result, ['incomplete' => true]),
        ];
    }

    /**
     * Готовит принятые временные ответы для обычного отображения полей.
     *
     * @param list<array> $responses Подтверждённые строки из состояния просмотра.
     * @return array<int,array> Работы виджетов по стабильному ID.
     */
    public static function display_responses(array $responses): array {
        $display = [];
        foreach ($responses as $response) {
            $display[$response['nodeid']] = [
                'result' => $response['result'],
                'inputkind' => $response['inputkind'],
                'values' => $response['values'],
                'marks' => $response['feedback']['marks'],
                'incomplete' => $response['feedback']['incomplete'] ?? null,
                'multifillmode' => $response['inputkind'] === 'multifill'
                    ? ($response['checked'] ? 'inline' : 'textarea')
                    : null,
                'status' => null,
                'historical' => false,
                'historicalwork' => null,
            ];
        }
        return $display;
    }

    /**
     * Повторно подтверждает допуск, сохраняет итог и продвигает просмотр после commit.
     *
     * @param snapshot $snapshot Снимок исходной проверки.
     * @param array $owner Допущенный стабильный владелец.
     * @param array $scope Контекст расчёта.
     * @param array $request Исходное намерение.
     * @param string $hash Хеш исходного намерения.
     * @param array $transition Подготовленная итоговая сдача.
     * @param string $url Безопасный актуальный вход.
     * @return array Итог действия.
     */
    private static function finalize(
        snapshot $snapshot,
        array $owner,
        array $scope,
        array $request,
        string $hash,
        array $transition,
        string $url,
    ): array {
        $stored = self::commit_under_lock($snapshot, $owner, $scope, $request, $hash, $transition);
        if ($stored instanceof stdClass) {
            return self::replay_attempt($snapshot->reload(), $owner, $request, $hash, $stored, $url);
        }

        $transition['state']['baselineattemptid'] = $stored;
        $transition['state']['attemptid'] = $stored;
        self::refresh_after_commit($owner);
        process_review_source::after_acceptance($stored);
        try {
            return self::save_result($snapshot, $owner, $request, $hash, $transition);
        } catch (moodle_exception) {
            // Сдача уже принята, обновление карточки повторяет серверную проверку роли.
            return self::success($owner, $request, null, null, $stored, [], 'accepted', $url);
        }
    }

    /**
     * Защищает привязку Moodle и владельца между первым и свежим допуском.
     *
     * @param array $owner Первоначальная область.
     * @param array $current Текущая область.
     */
    private static function same_owner(array $owner, array $current): void {
        foreach (['userid', 'mode', 'cmid', 'instanceid', 'courseid', 'lessonid', 'sourcekey'] as $name) {
            if ($current[$name] !== $owner[$name]) {
                throw new moodle_exception('accessdenied', 'mod_smoothlingua');
            }
        }
        foreach (['assignmentid', 'passno', 'branchnodeid'] as $field) {
            if (($current['assignment'][$field] ?? null) !== ($owner['assignment'][$field] ?? null)) {
                throw new moodle_exception('assignmentstale', 'mod_smoothlingua');
            }
        }
    }

    /**
     * Подтверждает неизменность области расчёта после свежего решения назначения.
     *
     * @param array $scope Допуск самого расчёта.
     * @param array $fresh Повторно допущенная область.
     */
    private static function same_scope(array $scope, array $fresh): void {
        if ($scope['route'] !== $fresh['route'] || $scope['steps'] !== $fresh['steps']
                || array_column($scope['widgets'], 'placementid') !== array_column($fresh['widgets'], 'placementid')
                || $scope['state']['baselineattemptid'] !== $fresh['state']['baselineattemptid']) {
            throw new moodle_exception('workchanged', 'mod_smoothlingua');
        }
    }

    /**
     * Сериализует публикацию, финал и повтор в согласованном порядке блокировок.
     *
     * @param snapshot $snapshot Снимок после свежего допуска назначения.
     * @param array $owner Исходный стабильный контекст.
     * @param array $scope Область оценки и исходный baseline.
     * @param array $request Исходное намерение.
     * @param string $hash Хеш исходного намерения.
     * @param array $transition Подготовленная итоговая сдача.
     * @return int|stdClass Новый ID или ранее принятая попытка.
     */
    private static function commit_under_lock(
        snapshot $snapshot,
        array $owner,
        array $scope,
        array $request,
        string $hash,
        array $transition,
    ): int|stdClass {
        $course = deletion_fence::lock_course($owner['courseid'], self::LOCK_TIMEOUT, 30);
        if ($course === false) {
            throw new moodle_exception('temporarilyunavailable', 'mod_smoothlingua');
        }
        $lesson = $assignmentlock = $worklock = null;
        try {
            $lesson = self::take_lock('mod_smoothlingua_import', 'lesson:' . $owner['sourcekey']);
            if (isset($owner['assignment']['assignmentid'])) {
                $assignmentlock = cycle::lock_assignment($owner['assignment']['assignmentid']);
                if ($assignmentlock === false) {
                    $assignmentlock = null;
                    throw new moodle_exception('temporarilyunavailable', 'mod_smoothlingua');
                }
            }
            $worklock = self::work_lock($owner, $request['ownerid']);
            return self::commit_attempt($snapshot, $owner, $scope, $request, $hash, $transition);
        } finally {
            try {
                $worklock?->release();
            } finally {
                try {
                    $assignmentlock?->release();
                } finally {
                    try {
                        $lesson?->release();
                    } finally {
                        $course->release();
                    }
                }
            }
        }
    }

    /**
     * Перечитывает допуск и baseline на основном подключении под блокировками до записи.
     *
     * @param snapshot $snapshot Снимок для повторного чтения под блокировками.
     * @param array $owner Исходный стабильный контекст.
     * @param array $scope Область оценки и исходный baseline.
     * @param array $request Исходное намерение.
     * @param string $hash Хеш исходного намерения.
     * @param array $transition Подготовленная итоговая сдача.
     * @return int|stdClass Новый ID или ранее принятая попытка.
     */
    private static function commit_attempt(
        snapshot $snapshot,
        array $owner,
        array $scope,
        array $request,
        string $hash,
        array $transition,
    ): int|stdClass {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $stored = self::stored_attempt($owner, $request);
            if ($stored !== null) {
                $transaction->allow_commit();
                return $stored;
            }
            $fresh = $snapshot->reload();
            $current = $fresh->submission_owner($request['ownerid'], $request['viewnonce']);
            self::same_owner($owner, $current);
            $validated = $fresh->check_scope($request);
            self::require_version($validated, $request);
            self::same_scope($scope, $validated);
            $assignment = $fresh->current_assignment($current);
            $fresh->require_baseline($current, $scope['state']['baselineattemptid']);
            $id = self::insert_attempt($fresh, $current, $request, $hash, $transition, $assignment);
            $transaction->allow_commit();
            return $id;
        } catch (Throwable $exception) {
            $transaction->rollback($exception);
        }
    }

    /**
     * Добавляет владельца попытки, ответы и значения в транзакции commit_attempt().
     *
     * @param snapshot $snapshot Снимок, повторно проверенный под блокировкой.
     * @param array $owner Допущённый стабильный контекст.
     * @param array $request Исходное намерение.
     * @param string $hash Хеш исходного намерения.
     * @param array $transition Подготовленные ответы и дополнительные доказательства.
     * @param array $assignment Проверенная область совместной сдачи либо личный контекст.
     * @return int ID новой принятой попытки.
     */
    private static function insert_attempt(
        snapshot $snapshot,
        array $owner,
        array $request,
        string $hash,
        array $transition,
        array $assignment,
    ): int {
        global $DB;

        $proof = self::json($transition['proof']);
        work::decode_steps($proof);
        $now = time();
        $basis = ['nodeid' => $request['ownerid'], 'userid' => $owner['userid']];
        $last = $DB->get_field_sql(
            'SELECT MAX(attemptno) FROM {smoothlingua_attempt} WHERE nodeid = :nodeid AND userid = :userid',
            $basis,
        );
        $id = (int) $DB->insert_record('smoothlingua_attempt', (object) ($basis + [
            'attemptno' => (int) $last + 1,
            'iscomplete' => (int) $transition['state']['completed'],
            'ispeerreviewed' => 0,
            'isteacherreviewed' => 0,
            'timecreated' => $now,
            'timemodified' => $now,
            'timesubmitted' => $now,
            'submissionkey' => $request['requestid'],
            'submissionhash' => $hash,
            'contentversion' => $owner['contentversion'],
            'steps' => $proof,
            'reviewepoch' => ($assignment['passcount'] ?? 1) === 1 ? course_settings::epoch($owner['courseid']) : 0,
        ]));
        $descriptor = review_snapshot::store(
            $id,
            $snapshot->review_records($request['ownerid'], $transition['proof'], $id, $owner['userid']),
        );
        $DB->set_field('smoothlingua_attempt', 'reviewsnapshot', $descriptor, ['id' => $id]);
        foreach ($transition['state']['responses'] as $response) {
            self::insert_response($id, $response, $now);
        }
        if ($assignment !== []) {
            $DB->insert_record('smoothlingua_grpwork', (object) [
                'attemptid' => $id,
                'assignmentid' => $assignment['assignmentid'],
                'passno' => $assignment['passno'],
            ]);
            $complete = $snapshot->accepted_pass($assignment);
            if ($complete !== null) {
                cycle::record_completion($assignment, $complete, $now, $id);
            }
        }
        self::queue_completion($owner);
        process_review_source::queue_attempt($id);
        return $id;
    }

    /**
     * Записывает счётчики виджета и его уже проверенные значения.
     *
     * @param int $attemptid Новая попытка внутри общей транзакции.
     * @param array $response Проверенный ответ.
     * @param int $now Единое время создания всей попытки.
     */
    private static function insert_response(int $attemptid, array $response, int $now): void {
        global $DB;

        $feedback = self::json($response['feedback']);
        work::decode_feedback($feedback);
        $id = (int) $DB->insert_record('smoothlingua_response', (object) ([
            'attemptid' => $attemptid,
            'nodeid' => $response['nodeid'],
            'inputkind' => $response['inputkind'],
            'feedback' => $feedback,
            'timechecked' => $response['checked'] ? $now : null,
            'timecreated' => $now,
            'timemodified' => $now,
        ] + $response['result']));
        foreach ($response['values'] as $value) {
            foreach (['textvalue', 'itemlabel', 'choicelabel'] as $field) {
                $value[$field] = text_storage::encode($value[$field]);
            }
            $value['iscorrect'] = $value['iscorrect'] === null ? null : (int) $value['iscorrect'];
            $DB->insert_record('smoothlingua_responsevalue', (object) (['responseid' => $id] + $value), false);
        }
    }

    /**
     * Сериализует новый промежуточный или пробный переход в текущем просмотре.
     *
     * @param snapshot $snapshot Допущённый контекст.
     * @param array $owner Допущённая работа.
     * @param array $request Исходное намерение.
     * @param string $hash Хеш исходного намерения.
     * @param array $transition Подготовленный переход.
     * @return array Принятый итог.
     */
    private static function save_transition(
        snapshot $snapshot,
        array $owner,
        array $request,
        string $hash,
        array $transition,
    ): array {
        $lock = self::work_lock($owner, $request['ownerid']);
        try {
            $snapshot->assert_current();
            return self::save_result($snapshot, $owner, $request, $hash, $transition);
        } finally {
            $lock->release();
        }
    }

    /**
     * Обновляет версию просмотра и сохраняет ограниченное подтверждение повтора.
     *
     * @param snapshot $snapshot Допущённый контекст.
     * @param array $owner Допущённая работа.
     * @param array $request Исходное намерение.
     * @param string $hash Хеш исходного намерения.
     * @param array $transition Подготовленный переход.
     * @return array Подтверждённый исход.
     */
    private static function save_result(
        snapshot $snapshot,
        array $owner,
        array $request,
        string $hash,
        array $transition,
    ): array {
        $state = $transition['state'];
        $state['workversion'] = $request['workversion'] + 1;
        $outcome = $transition['outcome'];
        $response = self::success(
            $owner,
            $request,
            $state['workversion'],
            $outcome,
            $state['attemptid'],
            $state['actions'],
            stepid: $state['stepid'],
        );
        $state['requests'][$request['requestid']] = ['hash' => $hash, 'response' => $response];
        $state['requests'] = array_slice($state['requests'], -self::REPLAY_LIMIT, preserve_keys: true);
        $snapshot->save_work_state($request, $state);
        return $response;
    }

    /**
     * Ставит обязательный пересчёт в той же транзакции, что и новое доказательство.
     *
     * @param array $owner Подтверждённые ID элемента и субъекта.
     */
    private static function queue_completion(array $owner): void {
        $task = new refresh_assignment_completion();
        $task->set_custom_data(['cmid' => $owner['cmid'], 'userid' => $owner['userid']]);
        if (task_manager::queue_adhoc_task($task, false) === false) {
            throw new moodle_exception('temporarilyunavailable', 'mod_smoothlingua');
        }
    }

    /**
     * Обновляет видимый прогресс после снятия блокировок, оставляя повтор задаче Moodle.
     *
     * @param array $owner Подтверждённые ID элемента и субъекта.
     */
    private static function refresh_after_commit(array $owner): void {
        try {
            custom_completion::refresh($owner['cmid'], $owner['userid']);
        } catch (\Exception) {
            // Задача в очереди повторно прочитает актуальные данные.
        }
    }

    /**
     * Получает общую блокировку состояния одного владельца и пользователя.
     *
     * @param array $owner Допущённая работа с текущим актором.
     * @param int $ownerid Стабильный ID владельца попытки.
     * @return lock Захваченная блокировка.
     */
    private static function work_lock(array $owner, int $ownerid): lock {
        return self::take_lock('mod_smoothlingua_player', 'work:' . $owner['userid'] . ':' . $ownerid);
    }

    /**
     * Запрашивает блокировку Moodle с ограниченным временем ожидания.
     *
     * @param string $type Фабрика Moodle Lock API.
     * @param string $resource Ресурс в пространстве фабрики.
     * @return lock Захваченная блокировка.
     */
    private static function take_lock(string $type, string $resource): lock {
        $lock = lock_config::get_lock_factory($type)->get_lock($resource, self::LOCK_TIMEOUT, 30);
        if ($lock === false) {
            throw new moodle_exception('temporarilyunavailable', 'mod_smoothlingua');
        }
        return $lock;
    }

    /**
     * Строит ответ только из подтверждённых полей операции.
     *
     * @param array $owner Допущенный контекст владельца.
     * @param array $request Проверенное исходное намерение.
     * @param int|null $version Новая версия просмотра либо отсутствие связи с ним.
     * @param array|null $outcome Допущённый результат вычислителя.
     * @param int|null $attemptid ID принятой учебной попытки.
     * @param list<string> $actions Доступные действия.
     * @param string $state Категория подтверждения.
     * @param string|null $refresh Безопасный вход при изменении области.
     * @param int|null $stepid Активный шаг после принятого действия.
     * @return array Подтверждение плеера.
     */
    private static function success(
        array $owner,
        array $request,
        ?int $version,
        ?array $outcome,
        ?int $attemptid,
        array $actions,
        string $state = 'accepted',
        ?string $refresh = null,
        ?int $stepid = null,
    ): array {
        return [
            'state' => $state,
            'requestid' => $request['requestid'],
            'ownerid' => (string) $request['ownerid'],
            'stepid' => $stepid === null ? null : (string) $stepid,
            'workversion' => $version,
            'mode' => $owner['mode'],
            'attemptid' => $attemptid === null ? null : (string) $attemptid,
            'outcome' => $outcome,
            'actions' => $actions,
            'cardhtml' => null,
            'navigation' => null,
            'refreshurl' => $refresh,
        ];
    }

    /**
     * Возвращает безопасную категорию ошибки доступа, состояния или Moodle DML.
     *
     * @param moodle_exception $exception Ошибка действия.
     * @param string|null $url Актуальный вход после подтверждения владельца.
     * @return array Безопасный исход отказа.
     */
    private static function exception_response(moodle_exception $exception, ?string $url): array {
        if ($exception instanceof dml_exception) {
            return self::error('busy', 'temporarilyunavailable');
        }
        return match ($exception->errorcode) {
            'accessdenied', 'assignmentaccessdenied', 'nopermissions', 'requireloginerror', 'invalidcoursemodule', 'activityisscheduledfordeletion'
                => self::error('denied', 'accessdenied'),
            'viewexpired', 'lessonchanged', 'workchanged', 'assignmentstale', 'requestconflict'
                => self::error('conflict', $exception->errorcode, $url),
            'lessonunpublished' => self::error('conflict', 'lessonchanged', $url),
            'invalidrequest' => self::error('requesterror', 'invalidrequest'),
            'invalidcontentlink' => self::error('lessonerror', $exception->errorcode),
            'temporarilyunavailable' => self::error('busy', 'temporarilyunavailable'),
            default => throw $exception,
        };
    }

    /**
     * Формирует объект ошибки принятого протокола.
     *
     * @param string $kind Категория ошибки.
     * @param string $reason Машинный код причины.
     * @param string|null $refresh Безопасный адрес актуального входа.
     * @return array Ошибка для JSON.
     */
    private static function error(string $kind, string $reason, ?string $refresh = null): array {
        return [
            'state' => 'error',
            'kind' => $kind,
            'reason' => $reason,
            'retryable' => $kind === 'busy',
            'refreshurl' => $refresh,
        ];
    }

    /**
     * Сериализует подтверждённые UTF-8 данные без замены исходных кодовых точек.
     *
     * @param array $value Подтверждённые намерение, маршрут или отметки.
     * @return string JSON для хеширования и записи.
     */
    private static function json(array $value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
