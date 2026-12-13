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

namespace mod_smoothlingua\local\player;

use basic_testcase;
use mod_smoothlingua\local\content\work_tree;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Проверяет общий структурный контекст работ опубликованного дерева.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(work_tree::class)]
final class work_tree_test extends basic_testcase {
    /** Предки и владельцы используют постоянные ID и ближайшее задание. */
    public function test_nested_work_uses_stable_ids_and_nearest_owner(): void {
        $classified = $this->classify([
            [101, 11, null, 'variants'],
            [102, 12, 11, 'variant'],
            [103, 13, 12, 'variants'],
            [104, 14, 13, 'variant'],
            [105, 15, 14, 'task'],
            [106, 16, 15, 'question'],
            [107, 17, 15, 'task'],
            [108, 18, 17, 'ordering'],
            [109, 19, 12, 'matching'],
            [110, 20, null, 'text'],
        ]);

        self::assertSame(['kind' => 'variants', 'ownerid' => null, 'variantancestors' => []], $classified[101]);
        self::assertSame(['kind' => 'variants', 'ownerid' => null, 'variantancestors' => [101]], $classified[103]);
        self::assertSame(['kind' => 'task', 'ownerid' => 105, 'variantancestors' => [101, 103]], $classified[105]);
        self::assertSame(['kind' => null, 'ownerid' => 105, 'variantancestors' => [101, 103]], $classified[106]);
        self::assertSame(['kind' => 'task', 'ownerid' => 107, 'variantancestors' => [101, 103]], $classified[107]);
        self::assertSame(['kind' => null, 'ownerid' => 107, 'variantancestors' => [101, 103]], $classified[108]);
        self::assertSame(['kind' => 'task', 'ownerid' => 109, 'variantancestors' => [101]], $classified[109]);
        self::assertSame(['kind' => null, 'ownerid' => null, 'variantancestors' => []], $classified[110]);
        self::assertArrayNotHasKey(15, $classified);
    }

    /** Узлы в ключе ответов не становятся работами или целями назначения. */
    public function test_answer_key_excludes_its_entire_subtree(): void {
        $classified = $this->classify([
            [101, 11, null, 'task'],
            [102, 12, 11, 'answerKey'],
            [103, 13, 12, 'variants'],
            [104, 14, 13, 'variant'],
            [105, 15, 14, 'task'],
            [106, 16, 15, 'multifill'],
            [107, 17, 11, 'multipleChoice'],
        ]);

        self::assertEqualsCanonicalizing([101, 107], array_keys($classified));
        self::assertSame(['kind' => null, 'ownerid' => 101, 'variantancestors' => []], $classified[107]);
    }

    /**
     * Строит проекцию размещений, отделяя координаты ревизии от стабильных ID.
     *
     * @param list<array{int,int,?int,string}> $nodes Ноды в порядке опубликованной ревизии.
     * @return array Результат классификации по постоянному ID.
     */
    private function classify(array $nodes): array {
        $placements = [];
        foreach ($nodes as $sortindex => [$nodeid, $placementid, $parentplacementid, $nodetype]) {
            $placements[] = [
                'nodeid' => $nodeid,
                'placementid' => $placementid,
                'parentplacementid' => $parentplacementid,
                'nodetype' => $nodetype,
                'pageid' => 1,
                'sortindex' => $sortindex,
            ];
        }
        return work_tree::classify(['placements' => $placements]);
    }
}
