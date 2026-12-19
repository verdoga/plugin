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

namespace mod_smoothlingua\local\import;

use core\context\system;
use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use core\exception\required_capability_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет чтение сохранённой диагностики multifill в карточке импорта.
 *
 * @package mod_smoothlingua
 * @category test
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(status_page::class)]
final class status_page_multifill_test extends \advanced_testcase {
    /** @var int Предел декодированного исходного идентификатора в байтах. */
    private const int SOURCE_ID_LIMIT = 131072;

    /** @var int Предел JSON прежней диагностики в байтах. */
    private const int LEGACY_JSON_LIMIT = 65536;

    /** @var int Предел JSON диагностики с исходным идентификатором в байтах. */
    private const int EXTENDED_JSON_LIMIT = 6 * self::SOURCE_ID_LIMIT + 8192;

    /** Разрешает запись тестовых заданий и назначение прав в системном контексте. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /** Исходное написание ID и координаты переживают чтение диагностики каждой причины. */
    #[DataProvider('markup_reasons')]
    public function test_preserves_exact_id_and_integer_positions(string $reason): void {
        $params = [
            'operation' => 'lessonready',
            'entryname' => 'lessons/Урок-004.json',
            'field' => 'body',
            'reason' => $reason,
            'nodesourceid' => "  Узел/🧩\t\0\r\n<em>\"'&</em> &lt;b&gt;  ",
            'bodyindex' => 2,
            'byteoffset' => 0,
            'line' => 1,
            'column' => 1,
        ];

        $diagnostic = $this->admin_diagnostic('multifillmarkup', json_encode($params, JSON_THROW_ON_ERROR));

        self::assertSame('multifillmarkup', $diagnostic['code']);
        foreach ($params as $field => $value) {
            self::assertSame($value, $diagnostic['params'][$field], $field);
        }
    }

    /** @return array<string,array{string}> Допустимые причины семантического отказа. */
    public static function markup_reasons(): array {
        return [
            'underscore length' => ['underscorelength'],
            'nested brace' => ['nestedbrace'],
            'multiline answer' => ['multilineanswer'],
            'unclosed answer' => ['unclosedanswer'],
            'empty answer' => ['emptyanswer'],
        ];
    }

    /** Читает ID на границе скаляра даже при шестикратном росте экранированного JSON. */
    public function test_reads_maximum_source_id_in_profile_diagnostic(): void {
        $suffix = 'Ж🧩 ';
        $sourceid = str_repeat("\x01", self::SOURCE_ID_LIMIT - strlen($suffix)) . $suffix;
        $json = json_encode([
            'operation' => 'lessonready',
            'entryname' => 'l004.json',
            'reason' => 'budget',
            'nodesourceid' => $sourceid,
        ], JSON_THROW_ON_ERROR);
        self::assertGreaterThan(self::LEGACY_JSON_LIMIT, strlen($json));

        $diagnostic = $this->admin_diagnostic('importprofilelimit', $json);

        self::assertSame('importprofilelimit', $diagnostic['code']);
        self::assertSame('lessonready', $diagnostic['params']['operation']);
        self::assertSame('l004.json', $diagnostic['params']['entryname']);
        self::assertSame('budget', $diagnostic['params']['reason']);
        self::assertSame($sourceid, $diagnostic['params']['nodesourceid']);
        self::assertNull($diagnostic['params']['bodyindex']);
        self::assertNull($diagnostic['params']['byteoffset']);
        self::assertNull($diagnostic['params']['line']);
        self::assertNull($diagnostic['params']['column']);
    }

    /** Отбрасывает ID, который превышает предел в байтах при допустимом размере самого JSON. */
    public function test_rejects_source_id_above_decoded_byte_limit(): void {
        $sourceid = str_repeat('Ж', intdiv(self::SOURCE_ID_LIMIT, 2)) . 'x';
        $json = json_encode(['nodesourceid' => $sourceid], JSON_THROW_ON_ERROR);
        self::assertLessThan(self::EXTENDED_JSON_LIMIT, strlen($json));

        $diagnostic = $this->admin_diagnostic('multifillmarkup', $json);

        self::assertSame('multifillmarkup', $diagnostic['code']);
        self::assertNull($diagnostic['params']['nodesourceid']);
    }

    /** Проверяет обе границы чтения на синтаксически допустимом JSON. */
    #[DataProvider('json_envelopes')]
    public function test_applies_the_json_limit_for_the_diagnostic(
        string $code,
        int $bytes,
        bool $hasid,
        bool $accepted,
    ): void {
        $params = ['operation' => 'lessonready'];
        if ($hasid) {
            $params['nodesourceid'] = 'Группа/узел';
        }
        $json = str_pad(substr(json_encode($params, JSON_THROW_ON_ERROR), 0, -1), $bytes - 1) . '}';

        $diagnostic = $this->admin_diagnostic($code, $json);

        self::assertSame($code, $diagnostic['code']);
        self::assertSame($accepted ? 'lessonready' : null, $diagnostic['params']['operation']);
        self::assertSame($hasid && $accepted ? 'Группа/узел' : null, $diagnostic['params']['nodesourceid']);
    }

    /** @return array<string,array{string,int,bool,bool}> Код, размер JSON, наличие ID и доступность полей. */
    public static function json_envelopes(): array {
        return [
            'legacy limit' => ['jsonschemainvalid', self::LEGACY_JSON_LIMIT, false, true],
            'above legacy limit' => ['jsonschemainvalid', self::LEGACY_JSON_LIMIT + 1, false, false],
            'profile limit without ID' => ['importprofilelimit', self::LEGACY_JSON_LIMIT + 1, false, false],
            'extended limit' => ['multifillmarkup', self::EXTENDED_JSON_LIMIT, true, true],
            'above extended limit' => ['multifillmarkup', self::EXTENDED_JSON_LIMIT + 1, true, false],
        ];
    }

    /** Старая диагностика сохраняет прежние значения и не получает вымышленных координат. */
    public function test_preserves_legacy_diagnostic_fields(): void {
        $params = [
            'operation' => 'lessonindex',
            'entryname' => 'l001.json',
            'pointer' => '/nodes/0/id',
            'reason' => 'required',
            'limit' => 0,
        ];

        $diagnostic = $this->admin_diagnostic('jsonschemainvalid', json_encode($params, JSON_THROW_ON_ERROR));

        self::assertSame('jsonschemainvalid', $diagnostic['code']);
        foreach ($params as $field => $value) {
            self::assertSame($value, $diagnostic['params'][$field], $field);
        }
        foreach (['nodesourceid', 'bodyindex', 'byteoffset', 'line', 'column'] as $field) {
            self::assertNull($diagnostic['params'][$field], $field);
        }
    }

    /** Отбрасывает посторонние данные, недопустимые форматы и неизвестную причину multifill. */
    public function test_filters_untrusted_diagnostic_fields(): void {
        $json = json_encode([
            'operation' => 'lessonready',
            'entryname' => '/srv/smoothlingua/private/l004.json',
            'pointer' => '/nodes/~2/id',
            'field' => 'body',
            'reason' => 'unlistedreason',
            'nodesourceid' => ['not a scalar'],
            'bodyindex' => '2',
            'byteoffset' => 4.5,
            'line' => true,
            'column' => [3],
            'body' => 'private source text',
            'answer' => 'private answer text',
            'path' => '/srv/smoothlingua/private/spool',
        ], JSON_THROW_ON_ERROR);

        $diagnostic = $this->admin_diagnostic('multifillmarkup', $json);

        self::assertSame('multifillmarkup', $diagnostic['code']);
        self::assertSame('lessonready', $diagnostic['params']['operation']);
        self::assertSame('body', $diagnostic['params']['field']);
        foreach (['entryname', 'pointer', 'reason', 'nodesourceid', 'bodyindex', 'byteoffset', 'line', 'column'] as $field) {
            self::assertNull($diagnostic['params'][$field], $field);
        }
        foreach (['body', 'answer', 'path'] as $field) {
            self::assertArrayNotHasKey($field, $diagnostic['params']);
        }
    }

    /** Неизвестный код не раскрывает даже синтаксически корректные параметры. */
    public function test_replaces_unknown_diagnostic_code_and_drops_its_parameters(): void {
        $json = '{"operation":"lessonready","entryname":"l004.json","reason":"emptyanswer","nodesourceid":"private-node"}';

        $diagnostic = $this->admin_diagnostic('unknownmultifill', $json);

        self::assertSame('importio', $diagnostic['code']);
        self::assertSame([], array_filter($diagnostic['params'], static fn(mixed $value): bool => $value !== null));
    }

    /** Некорректная последовательность JSON не становится другим исходным ID. */
    public function test_drops_invalid_unicode_in_stored_json(): void {
        $diagnostic = $this->admin_diagnostic('multifillmarkup', '{"nodesourceid":"\ud800","reason":"emptyanswer"}');

        self::assertSame('multifillmarkup', $diagnostic['code']);
        self::assertNull($diagnostic['params']['nodesourceid']);
        self::assertNull($diagnostic['params']['reason']);
    }

    /** Владелец и администратор видят диагностику, другой импортёр не получает карточку. */
    public function test_limits_diagnostic_access_to_owner_and_site_admin(): void {
        $generator = self::getDataGenerator();
        $context = system::instance();
        $owner = $generator->create_user();
        $other = $generator->create_user();
        $role = $generator->create_role(['moodle/site:config' => 'allow', 'mod/smoothlingua:import' => 'allow']);
        role_assign($role, (int) $owner->id, $context->id);
        role_assign($role, (int) $other->id, $context->id);
        $id = $this->failed_job((int) $owner->id, 'multifillmarkup', '{"nodesourceid":"owner-node"}');

        $this->setUser($owner);
        $owned = status_page::get($id, (int) $owner->id)['diagnostic'];
        self::assertSame('owner-node', $owned['params']['nodesourceid']);
        $this->setAdminUser();
        self::assertSame($owned, status_page::get($id, (int) get_admin()->id)['diagnostic']);

        $this->setUser($other);
        self::assertTrue(has_capability('moodle/site:config', $context, (int) $other->id));
        self::assertTrue(has_capability('mod/smoothlingua:import', $context, (int) $other->id));
        $this->expectException(moodle_exception::class);
        status_page::get($id, (int) $other->id);
    }

    /** Наличие только одного системного права не даёт владельцу читать карточку. */
    #[DataProvider('single_capabilities')]
    public function test_requires_both_system_capabilities(string $capability): void {
        $generator = self::getDataGenerator();
        $owner = $generator->create_user();
        $role = $generator->create_role([$capability => 'allow']);
        role_assign($role, (int) $owner->id, system::instance()->id);
        $id = $this->failed_job((int) $owner->id, 'multifillmarkup', '{"nodesourceid":"owner-node"}');

        $this->setUser($owner);
        self::assertTrue(has_capability($capability, system::instance(), (int) $owner->id));
        $this->expectException(required_capability_exception::class);
        status_page::get($id, (int) $owner->id);
    }

    /** @return array<string,array{string}> Роли с одним системным правом каждая. */
    public static function single_capabilities(): array {
        return [
            'site configuration only' => ['moodle/site:config'],
            'package import only' => ['mod/smoothlingua:import'],
        ];
    }

    /** Идентификатор отчёта с нулём или знаком минус не превращается в запрос списка. */
    #[DataProvider('invalid_report_ids')]
    public function test_report_requires_a_positive_id(int $id): void {
        $this->setAdminUser();
        $this->expectException(invalid_parameter_exception::class);
        status_page::get($id, (int) get_admin()->id);
    }

    /** @return array<string, array{int}> Недопустимые целые идентификаторы. */
    public static function invalid_report_ids(): array {
        return ['ноль' => [0], 'отрицательное число' => [-1]];
    }

    /**
     * Читает запись штатным способом под администратором.
     *
     * @param string $code Записанный код.
     * @param string $json Сохранённые параметры.
     * @return array{code:string,params:array<string,mixed>} Диагностика карточки.
     */
    private function admin_diagnostic(string $code, string $json): array {
        $this->setAdminUser();
        $userid = (int) get_admin()->id;
        $id = $this->failed_job($userid, $code, $json);
        $diagnostic = status_page::get($id, $userid)['diagnostic'];
        self::assertIsArray($diagnostic);
        return $diagnostic;
    }

    /**
     * Сохраняет журнал отказа без запуска фоновых задач.
     *
     * @param int $userid Владелец задания.
     * @param string $code Записанный код.
     * @param string $json Сохранённые параметры.
     * @return int Идентификатор задания.
     */
    private function failed_job(int $userid, string $code, string $json): int {
        global $DB;

        return (int) $DB->insert_record('smoothlingua_import', [
            'userid' => $userid,
            'zipname' => 'package.zip',
            'zipbytes' => 1,
            'phase' => 'cleaning',
            'status' => 'failed',
            'terminaltarget' => 'failed',
            'errorcode' => $code,
            'errorparams' => $json,
            'timecreated' => 1,
            'timemodified' => 1,
            'timefinished' => 1,
            'timecleaned' => 1,
            'draftitemid' => 1,
        ]);
    }
}
