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

namespace mod_smoothlingua\local\speaking;

use cm_info;
use core\antivirus\scanner_exception;
use core\exception\moodle_exception;
use core\exception\require_login_exception;
use mod_smoothlingua\local\assignment\cycle;
use stdClass;

/**
 * Проверяет параметры браузерных форм и передаёт команды владельцам состояния.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class browser_request {
    /**
     * Читает целое из заданной части HTTP-запроса, не подменяя недопустимые значения.
     *
     * @param array $input Параметры GET или POST.
     * @param string $name Имя поля.
     * @param int $minimum Нижняя граница.
     * @param bool $required Обязательное поле.
     * @return int|null Отсутствующий необязательный параметр даёт null.
     */
    public static function number(array $input, string $name, int $minimum, bool $required = false): ?int {
        if (!array_key_exists($name, $input) && !$required) {
            return null;
        }
        $raw = self::field($input, $name);
        $value = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);
        if ($value === false || $raw !== (string) $value) {
            throw new moodle_exception('invalidrequest');
        }
        return $value;
    }

    /**
     * Читает строковый параметр с проверкой его формы.
     *
     * @param array $input Параметры GET или POST.
     * @param string $name Имя поля.
     * @param string|null $default Значение по умолчанию, null требует поле.
     * @return string Неизменённое содержимое поля.
     */
    public static function field(array $input, string $name, ?string $default = null): string {
        $value = $input[$name] ?? $default;
        if (!is_string($value) || clean_param($value, PARAM_RAW) !== $value) {
            throw new moodle_exception('invalidrequest');
        }
        return $value;
    }

    /** Проверяет сессию по полю формы, не принимая его из строки URL. */
    public static function require_form_session(): void {
        self::field($_POST, 'sesskey');
        require_sesskey();
    }

    /**
     * Выполняет одну команду, включая чтение контекста перед проверкой записи.
     *
     * @param cm_info $cm Элемент курса, проверенный require_login.
     * @param stdClass $course Данные курса для лимита загрузки.
     * @param int $nodeid Постоянная нода.
     * @param int $userid Автор из Moodle-сессии.
     * @param int|null $assignmentid Совместное назначение.
     * @param int|null $chatid Устойчивый ID чата.
     * @param array $post Поля формы.
     * @param array $files Файлы формы.
     * @return array|null Результат действия, null для presence.
     */
    public static function act(
        cm_info $cm,
        stdClass $course,
        int $nodeid,
        int $userid,
        ?int $assignmentid,
        ?int $chatid,
        array $post,
        array $files,
    ): ?array {
        $action = self::field($post, 'speakingaction');
        if ($files !== [] && $action !== 'send') {
            throw new moodle_exception('invalidrequest');
        }
        if ($action === 'present') {
            $scope = access::resolve($cm, $nodeid, $userid, $assignmentid, $chatid);
            if ($assignmentid === null || !$scope['canwrite'] || $scope['role'] === null) {
                throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
            }
            presence::mark($nodeid, $assignmentid, $userid);
            return null;
        }
        $pass = self::number($post, 'passno', $assignmentid === null ? 0 : 1, true);
        if ($assignmentid === null && $pass !== 0) {
            throw new moodle_exception('invalidrequest');
        }
        if ($action === 'swap') {
            [$scope, $readable] = access::for_action($cm, $nodeid, $userid, $assignmentid, $chatid);
            return self::swap($scope, $readable, $pass, self::number($post, 'confirmversion', 0, true));
        }
        $operation = self::field($post, 'operation');
        if (!preg_match('/^[a-f0-9]{32}$/D', $operation)) {
            throw new moodle_exception('invalidrequest');
        }
        $pass = $pass ?: null;
        $command = ['action' => $action, 'operation' => $operation, 'passno' => $pass] + match ($action) {
            'send' => ['text' => self::message($post), 'voice' => null],
            'done' => ['workid' => self::number($post, 'workid', 0, true)],
            'redo' => ['acceptedid' => self::number($post, 'acceptedid', 1, true)],
            default => throw new moodle_exception('invalidrequest'),
        };
        if ($files !== []) {
            [$scope, $readable] = access::for_action($cm, $nodeid, $userid, $assignmentid, $chatid);
            if (!$readable || !conversation::can_verify_send($scope, $pass, $operation)) {
                $reason = $scope['canwrite'] && ($scope['role']['passno'] ?? null) !== $pass ? 'pass' : 'context';
                return conversation::stale_result($scope, $reason);
            }
            $command['voice'] = self::recording($files, $command['text'], $course);
            $command['text'] = null;
        }
        return conversation::act($cm, $nodeid, $userid, $assignmentid, $chatid, $command);
    }

    /**
     * Читает обычный Unicode-текст, оставляя нормализацию переводов строк домену.
     *
     * @param array $post Поля формы.
     * @return string Содержимое текстового поля.
     */
    private static function message(array $post): string {
        $text = $post['message'] ?? '';
        if (!is_string($text)) {
            throw new moodle_exception('speakinginvalidmessage', 'mod_smoothlingua');
        }
        $clean = clean_param($text, PARAM_RAW);
        if ($clean === $text) {
            return $clean;
        }
        if (str_contains($text, "\0") || !mb_check_encoding($text, 'UTF-8')) {
            throw new moodle_exception('speakinginvalidmessage', 'mod_smoothlingua');
        }
        // Moodle также удаляет допустимые кодовые точки U+FFFE и U+FFFF.
        return $text;
    }

    /**
     * Проверяет, что форма содержит одну запись без текста или вложений.
     *
     * @param array $files Файлы формы.
     * @param string $message Поле текста.
     * @param stdClass $course Курс и его лимиты.
     * @return array Проверенная запись.
     */
    private static function recording(array $files, string $message, stdClass $course): array {
        if (array_keys($files) !== ['recording'] || !is_array($files['recording']) || $message !== '') {
            throw new moodle_exception('speakinginvalidvoice', 'mod_smoothlingua');
        }
        if (in_array($files['recording']['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new moodle_exception('speakingvoiceoversize', 'mod_smoothlingua');
        }
        try {
            return voice::upload($files['recording'], $course);
        } catch (scanner_exception $exception) {
            // Событие и подробности проверки регистрирует Moodle.
            throw new moodle_exception('speakinginvalidvoice', 'mod_smoothlingua', previous: $exception);
        }
    }

    /**
     * Передаёт подтверждение владельцу цикла и формирует свежий контекст чата.
     *
     * @param array $scope Проверенный контекст.
     * @param bool $readable Допустимость чтения истории.
     * @param int $pass Показанный проход.
     * @param int $version Показанная версия подтверждений.
     * @return array Результат подтверждения для браузера.
     */
    private static function swap(array $scope, bool $readable, int $pass, int $version): array {
        $role = $scope['role'];
        if ($scope['identity']['ownertype'] !== 'joint') {
            throw new moodle_exception('assignmentaccessdenied', 'mod_smoothlingua');
        }
        if (!$readable || !$scope['canwrite'] || $role === null) {
            return conversation::stale_result($scope, 'context');
        }
        $cm = $scope['cm'];
        $nodeid = $scope['identity']['nodeid'];
        $assignmentid = $scope['identity']['ownerid'];
        $result = cycle::confirm((int) $cm->id, $role['targetnodeid'], $scope['userid'], $assignmentid, $pass, $version, $nodeid);
        if ($result['status'] === 'technical_failure') {
            throw new moodle_exception('temporarilyunavailable', 'mod_smoothlingua');
        }

        [$fresh, $readable] = access::for_action($cm, $nodeid, $scope['userid'], $assignmentid, isset($scope['chat']->id)
            ? (int) $scope['chat']->id : null);
        if (!$readable || !$fresh['canwrite']) {
            return conversation::stale_result($fresh, 'context');
        }
        $status = match ($result['status']) {
            'confirmed', 'advanced' => 'applied',
            'already_confirmed' => 'replayed',
            default => 'stale',
        };
        if ($status === 'stale') {
            $reason = match (true) {
                $result['status'] === 'denied' => 'context',
                $fresh['role']['passno'] !== $pass => 'pass',
                default => 'attempt',
            };
            return conversation::stale_result($fresh, $reason);
        }
        return ['status' => $status, 'reason' => null, 'recordid' => null, 'scope' => $fresh,
            'chaturl' => access::chat_url($fresh), 'workurl' => access::work_url($fresh), 'delivery' => []];
    }

    /**
     * Возвращает безопасную локализованную причину ожидаемой ошибки JSON.
     *
     * @param moodle_exception $exception Ошибка при входе или действии.
     * @return never
     */
    public static function fail_json(moodle_exception $exception): never {
        $code = $exception->errorcode;
        if ($exception instanceof require_login_exception || in_array($code, [
            'assignmentaccessdenied', 'invalidcoursemodule', 'invalidcoursemoduleid', 'invalidcourseid', 'nopermissions',
            'requireloginerror', 'requiredcapability',
        ], true)) {
            self::json(['error' => get_string('assignmentaccessdenied', 'mod_smoothlingua')], 403);
        }
        $component = match ($code) {
            'speakinginvalidmessage', 'speakinginvalidvoice', 'speakingvoiceoversize', 'speakingvoiceunavailable',
            'speakingworknotready', 'temporarilyunavailable' => 'mod_smoothlingua',
            'invalidrequest', 'invalidsesskey', 'missingparam' => 'error',
            default => null,
        };
        if ($component === null) {
            throw $exception;
        }
        $status = in_array($code, ['temporarilyunavailable', 'speakingvoiceunavailable'], true) ? 503 : 400;
        self::json(['error' => get_string($code, $component, $exception->a)], $status);
    }

    /**
     * Возвращает приватный ответ браузерного API.
     *
     * @param array $data Публичные поля интерфейса.
     * @param int $status Код HTTP.
     * @return never
     */
    public static function json(array $data, int $status = 200): never {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_THROW_ON_ERROR);
        exit;
    }
}
