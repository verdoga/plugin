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

namespace mod_smoothlingua\local\import;

/**
 * Рассчитывает рабочий дедлайн CLI и задаёт единый профиль импорта.
 *
 * @package mod_smoothlingua
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class deadline {
    /** @var int Абсолютный предел размера исходного ZIP в байтах. */
    public const int MAX_ZIP_BYTES = 268_435_456;

    /** @var int Не более 12 значений на урок с секцией и 9 значений каркаса манифеста. */
    public const int MAX_MANIFEST_TOKENS = 16_384;

    /** @var int Сумма длин указателей, до 515 707 байт для 1 023 уроков с четырёхзначными индексами на обоих уровнях. */
    public const int MAX_MANIFEST_POINTER_BYTES = 524_288;

    /** @var int Полный бюджет процесса CLI в наносекундах. */
    private const int CLI_LIMIT_NS = 5_000_000_000;

    /** @var int Резерв для завершения Moodle CLI после фиксации результата. */
    private const int CLI_EXIT_RESERVE_NS = 500_000_000;

    /** @var int Резерв для фиксации контрольной точки и очереди. */
    private const int CHECKPOINT_RESERVE_NS = 350_000_000;

    /** @var int Рабочий бюджет одного запуска задачи. */
    private const int WORK_BUDGET_NS = self::CLI_LIMIT_NS - self::CLI_EXIT_RESERVE_NS - self::CHECKPOINT_RESERVE_NS;

    /** @var int Стартовый резерв свежего CLI на загрузку Moodle и получение блокировок. */
    private const int BOOTSTRAP_AND_LOCKS_NS = 500_000_000;

    /**
     * Даёт очередной задаче cron собственное монотонное рабочее окно.
     *
     * @return int Абсолютный дедлайн по hrtime.
     */
    public static function for_cli_task(): int {
        if (!defined('CLI_SCRIPT') || !CLI_SCRIPT) {
            throw new \RuntimeException('SmoothLingua import requires Moodle CLI');
        }
        $now = hrtime(true);
        if (!is_int($now)) {
            throw new \RuntimeException('SmoothLingua import requires a monotonic clock');
        }
        return $now + self::WORK_BUDGET_NS;
    }

    /**
     * Возвращает фиксированные пределы и стартовые допуски для стендового прогона.
     *
     * @return array<string, int|list<int>|array<string, int>> Пределы в байтах, счётчиках и наносекундах.
     */
    public static function profile(): array {
        return [
            'maxzipbytes' => self::MAX_ZIP_BYTES,
            'maxentries' => 1_024,
            'maxcentralbytes' => 4_194_304,
            'maxpackedentrybytes' => 268_435_456,
            'maxentrybytes' => 268_435_456,
            'maxinflatedbytes' => 536_870_912,
            'compressionmethods' => [\ZipArchive::CM_STORE, \ZipArchive::CM_DEFLATE],
            'maxmanifestbytes' => 1_048_576,
            'maxmanifesttokens' => self::MAX_MANIFEST_TOKENS,
            'maxmanifestpointerbytes' => self::MAX_MANIFEST_POINTER_BYTES,
            'maxplanbytes' => 4_194_304,
            'maxdepth' => 128,
            'maxkeybytes' => 4_096,
            'maxobjectmembers' => 512,
            'maxscalarbytes' => 131_072,
            'maxnumberbytes' => 4_096,
            'maxtokens' => 1_048_576,
            'maxassetbytes' => 134_217_728,
            'maxassets' => 4_096,
            'maxtotalassetbytes' => 402_653_184,
            'maxworkbytes' => 1_073_741_824,
            'maxsliceinputbytes' => 4_194_304,
            'maxslicerecords' => 256,
            'maxschemasteps' => 8_192,
            'maxslicerecordbytes' => 2_097_152,
            'maxslicefileops' => 32,
            'maxcoursecms' => 1_000,
            'maxcoursesections' => 128,
            'maxsectioncms' => 500,
            'maxsequencebytes' => 11_000,
            'maxweightbytes' => 4_096,
            'maxsectionweightbytes' => 262_144,
            'maxorderplanbytes' => 32_768,
            'maxcoursecandidates' => 128,
            'maxfreshworkns' => self::WORK_BUDGET_NS - self::BOOTSTRAP_AND_LOCKS_NS,
            'minadmittedns' => [
                'copyzip' => 75_000_000,
                'zipindex' => 150_000_000,
                'extractmanifest' => 175_000_000,
                'buildplan' => 1_500_000_000,
                'manifest' => 200_000_000,
                'coursechoice' => 250_000_000,
                'classify' => 300_000_000,
                'scopetitles' => 300_000_000,
                'createcourse' => 1_500_000_000,
                'scopechoice' => 400_000_000,
                'extractlesson' => 1_250_000_000,
                'lessonindex' => 125_000_000,
                'lessonvalidate' => 125_000_000,
                'lessonbegin' => 250_000_000,
                'lessonemit' => 250_000_000,
                'decodeasset' => 125_000_000,
                'storeasset' => 800_000_000,
                'lessonready' => 250_000_000,
                'coursepreflight' => 600_000_000,
                'placescope' => 1_200_000_000,
                'stagecm' => 1_500_000_000,
                'copyasset' => 800_000_000,
                'switchlesson' => 1_200_000_000,
                'orderscope' => 1_500_000_000,
                'cleantree' => 600_000_000,
                'cleanstagecm' => 1_500_000_000,
                'cleanreserve' => 250_000_000,
                'cleanasset' => 500_000_000,
                'cleanspool' => 100_000_000,
                'cleanzip' => 500_000_000,
                'finish' => 300_000_000,
            ],
        ];
    }
}
