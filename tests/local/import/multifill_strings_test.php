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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_smoothlingua\local\import;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверки английских сообщений импорта, архивации и восстановления.
 *
 * @package    mod_smoothlingua
 * @category   test
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class multifill_strings_test extends \advanced_testcase {
    /** @var string Владелец языковых строк диагностики. */
    private const string COMPONENT = 'mod_smoothlingua';

    /**
     * Смысловые признаки подписей и причин без привязки к формулировке.
     *
     * @return array<string,array{0:string,1:list<string>,2?:\stdClass}> Ключ, признаки и параметры основной ошибки.
     */
    public static function diagnostic_strings(): array {
        return [
            'markup error' => ['multifillmarkup', [
                '/\b(?:multifill|fill[- ]in|gap|blank|cloze)\b/i',
                '/\b(?:invalid|malformed|incorrect|bad|problem|error|syntax|markup)\b/i',
            ], (object) [
                'operation' => 'lessonready', 'field' => 'body', 'reason' => 'nestedbrace', 'entryname' => 'l003.json',
                'nodesourceid' => 'exercise-7', 'bodyindex' => 2, 'byteoffset' => 11, 'line' => 3, 'column' => 5,
            ]],
            'source node identifier' => ['importdiagnosticnodesourceid', [
                '/\b(?:node|exercise)\b/i', '/\b(?:id|identifier)\b/i',
                '/\b(?:source|original|imported|author|json|package|file)\b|\bnode\.id\b/i',
            ]],
            'body number' => ['importdiagnosticbodyindex', [
                '/\b(?:body|content|text)\b/i', '/\b(?:index|number|position|part|element|item|entry)\b|#/i',
            ]],
            'byte position' => ['importdiagnosticbyteoffset', [
                '/\bbytes?\b/i', '/\b(?:offset|position|index|number)\b/i',
            ]],
            'line' => ['importdiagnosticline', ['/\b(?:line|row)\b/i']],
            'column' => ['importdiagnosticcolumn', ['/\bcolumn\b|\bcharacter (?:index|number|position)\b/i']],
            'wrong underscore count' => ['importmultifillreason_underscorelength', [
                '/\bunderscores?\b|_{2,}/i', '/\b(?:five|5)\b|_____/i',
            ]],
            'nested opening brace' => ['importmultifillreason_nestedbrace', [
                '/\b(?:braces?|brackets?)\b|\{/i', '/\b(?:nested|opening|unescaped|inside|within|unexpected)\b/i',
            ]],
            'empty answer' => ['importmultifillreason_emptyanswer', [
                '/\b(?:answer|alternative|response|pair|braces?)s?\b/i',
                '/\b(?:empty|blank|white[- ]?space|spaces?|non[- ]?blank|non[- ]?empty)\b/i',
            ]],
            'answer crosses a line break' => ['importmultifillreason_multilineanswer', [
                '/\b(?:line|lines|newlines?|multiline|linebreaks?)\b/i',
            ]],
            'unclosed answer' => ['importmultifillreason_unclosedanswer', [
                '/\b(?:answer|alternative|response|pair|braces?|brackets?)s?\b|\}/i',
                '/\b(?:clos(?:e|ed|ing|ure)|unclosed|unterminated|terminat(?:e|ed|or|ion)|incomplete)\b|\}/i',
            ]],
            'invalid backup snapshot' => ['backupinvalidsnapshot', [
                '/\b(?:backup|snapshot|backed up|archive|revision)\b/i',
            ]],
            'invalid restore archive' => ['restoreinvalidarchive', ['/\b(?:archive|backup|restore|restored)\b/i']],
            'conflicting lesson identity' => ['restoreidentityconflict', ['/\b(?:id|identifier|identity|source|key)\b/i']],
            'unpublished lesson marker' => ['restorenonpublished', ['/\b(?:unpublished|published|publication|marker)\b/i']],
            'restore file mismatch' => ['restorefilemismatch', ['/\b(?:files?|attachments?|assets?)\b/i']],
            'unmapped placement' => ['restorescopeunmapped', ['/\b(?:scope|placement|section|subsection|mapping)\b/i']],
        ];
    }

    /**
     * Английский пакет компонента содержит понятную и полностью подставленную строку.
     *
     * @param string $key Ключ языковой строки.
     * @param list<string> $patterns Смысловые признаки строки.
     * @param \stdClass|null $details Параметры, доступные вызывающему коду.
     */
    #[DataProvider('diagnostic_strings')]
    public function test_english_diagnostic_string(string $key, array $patterns, ?\stdClass $details = null): void {
        $manager = get_string_manager();
        $pack = $manager->load_component_strings(self::COMPONENT, 'en', true, true);
        $this->assertArrayHasKey($key, $pack);

        $message = $manager->get_string($key, self::COMPONENT, $details, 'en');
        $this->assertNotSame('', trim($message));
        $this->assertDoesNotMatchRegularExpression('/\{\s*\$[a-z]|\[\[[^\]]+\]\]/i', $message);
        foreach ($patterns as $pattern) {
            $this->assertMatchesRegularExpression($pattern, $message, $key);
        }
    }

    /** Проверяет получение диагностики через активный язык сайта без отдельного перевода. */
    public function test_diagnostic_falls_back_to_english(): void {
        $this->resetAfterTest();
        $this->setUser();
        $sitelanguage = 'xx_smoothlingua';
        set_config('lang', $sitelanguage);
        $this->assertSame($sitelanguage, current_language());

        $manager = get_string_manager();
        $corelabel = get_string('cancel');
        foreach (self::diagnostic_strings() as $case) {
            $key = $case[0];
            $details = $case[2] ?? null;
            $this->assertTrue($manager->string_exists($key, self::COMPONENT), $key);
            $this->assertSame(
                $manager->get_string($key, self::COMPONENT, $details, 'en'),
                get_string($key, self::COMPONENT, $details),
                $key,
            );
        }
        $this->assertSame($sitelanguage, current_language());
        $this->assertSame($corelabel, get_string('cancel'));
    }

    /** Внутренняя роль пропуска не добавляет подпись к учебному тексту. */
    public function test_no_label_for_internal_gap_role(): void {
        $pack = get_string_manager()->load_component_strings(self::COMPONENT, 'en', true, true);
        $this->assertArrayNotHasKey('datarole_gap', $pack);
    }

    /** Штатная задача выводит своё имя и точную причину сохранения импорта с его номером. */
    public function test_english_import_log_purge_messages(): void {
        $manager = get_string_manager();
        $pack = $manager->load_component_strings(self::COMPONENT, 'en', true, true);
        $this->assertArrayHasKey('taskpurgeimportlogs', $pack);
        $this->assertSame(
            'Clean up SmoothLingua import logs',
            $manager->get_string('taskpurgeimportlogs', self::COMPONENT, null, 'en'),
        );

        $reasons = [
            'importlogpurgeskipped' => 'its links could not be verified.',
            'importlogpurgezipremains' => 'its ZIP file area still has records.',
            'importlogpurgestagedremains' => 'a staged asset file area still has records.',
        ];
        foreach ($reasons as $key => $reason) {
            $this->assertArrayHasKey($key, $pack);
            foreach ([47, 183] as $importid) {
                $this->assertSame(
                    "Import {$importid} was retained because {$reason}",
                    $manager->get_string($key, self::COMPONENT, $importid, 'en'),
                    $key,
                );
            }
        }
    }
}
