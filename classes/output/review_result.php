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

/**
 * Готовит локализованные сведения о разрешённом результате ручной проверки.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class review_result {
    /**
     * Экспортирует разрешённые статусы, подтверждения и ссылки в контекст шаблона.
     *
     * @param array $result Проекция ReviewResult владельца ручной проверки.
     * @return array{visible:bool,heading:string,status:?string,reason:?string,detailsurl:?string,detailslabel:string,
     *     history:list<array{label:string,url:string}>,stages:list<array>} Контекст общего шаблона.
     */
    public static function export(array $result): array {
        $component = 'mod_smoothlingua';
        $visible = $result['state'] !== 'none';
        $stages = [];
        $history = [];
        if ($visible) {
            foreach ($result['stages'] as $kind => $stage) {
                $stages[] = self::stage($kind, $stage);
            }
            foreach ($result['history'] as $version) {
                $history[] = [
                    'label' => get_string('reviewhistoryversion', $component, $version['reviewid']),
                    'url' => $version['detailsurl']->out(false),
                ];
            }
        }

        return [
            'visible' => $visible,
            'heading' => get_string('reviewresult', $component),
            'status' => $visible ? get_string('reviewstate_' . $result['state'], $component) : null,
            'reason' => self::reason($result['reason']),
            'detailsurl' => $visible ? $result['detailsurl']?->out(false) : null,
            'detailslabel' => get_string('reviewresultdetails', $component),
            'history' => $history,
            'stages' => $stages,
        ];
    }

    /**
     * Экспортирует стадию и хранит подтверждения предыдущей версии в её собственном блоке.
     *
     * @param string $kind Стадия peer или teacher.
     * @param array $stage Разрешённая стадия из проекции.
     * @return array{label:string,status:string,reason:?string,
     *     coverage:?array{label:string,url:?string,confirmations:list<array>},confirmations:list<array>} Стадия для шаблона.
     */
    private static function stage(string $kind, array $stage): array {
        $component = 'mod_smoothlingua';
        $coverage = $stage['coveredby'];

        return [
            'label' => get_string('reviewstage_' . $kind, $component),
            'status' => get_string('reviewstate_' . $stage['state'], $component),
            'reason' => self::reason($stage['reason']),
            'coverage' => $coverage === null ? null : [
                'label' => get_string('reviewhistorycoverage', $component),
                'url' => $coverage['url']?->out(false),
                'confirmations' => self::receipts($coverage['confirmations']),
            ],
            'confirmations' => self::receipts($stage['confirmations']),
        ];
    }

    /**
     * Экспортирует только выданные владельцем подтверждения, в том числе без комментария.
     *
     * @param list<array{displayname:string,kind:string,timeconfirmed:int,comment:?string}> $confirmations Подтверждения.
     * @return list<array{reviewer:string,role:string,time:string,comment:?string}> Подтверждения для шаблона.
     */
    private static function receipts(array $confirmations): array {
        $receipts = [];
        foreach ($confirmations as $confirmation) {
            $receipts[] = [
                'reviewer' => $confirmation['displayname'],
                'role' => get_string('reviewrole_' . $confirmation['kind'], 'mod_smoothlingua'),
                'time' => userdate($confirmation['timeconfirmed']),
                'comment' => $confirmation['comment'],
            ];
        }
        return $receipts;
    }

    /**
     * Возвращает описанный владельцем смысл причины.
     *
     * @param string|null $reason Код причины из проекции.
     * @return string|null Текст причины.
     */
    private static function reason(?string $reason): ?string {
        return $reason === null ? null : get_string('reviewreason_' . $reason, 'mod_smoothlingua');
    }
}
