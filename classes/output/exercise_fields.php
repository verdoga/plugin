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

use context_module;
use mod_smoothlingua\local\content\multifill_markup;
use mod_smoothlingua\local\player\written_response;
use UnexpectedValueException;

/**
 * Контекст нативных полей упражнения и подтверждённой работы.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class exercise_fields {
    /** @var list<array> Сохранённые строки в порядке ответа. */
    private readonly array $values;
    /** @var array<int, list<int>> Строки по исходному номеру поля или элемента. */
    private array $byinput = [];
    /** @var array<int, array<int, list<int>>> Строки по исходному адресу флажка. */
    private array $bychoice = [];
    /** @var array<int, true> Строки, сопоставленные с текущей формой. */
    private array $bound = [];
    /** @var array<string, array> Ещё не показанные готовые отметки по исходному адресу. */
    private array $marks;
    /** @var string|null Вид сохранённой формы, если он известен. */
    private readonly ?string $inputkind;
    /** @var string|null Подтверждённый исторический режим multifill. */
    private readonly ?string $multifillmode;
    /** @var bool История работы у прежнего владельца. */
    private readonly bool $historical;
    /** @var bool Доступна новая форма при наличии отдельно показанной истории. */
    private readonly bool $editable;
    /** @var string|null Подтверждённый числовой результат или статус без автопроверки. */
    private readonly ?string $resulttext;
    /** @var bool Заголовок поля также озаглавливает вложенную карточку. */
    private bool $usesauthortitle = false;

    /**
     * Индексирует подтверждённые строки одного упражнения.
     *
     * @param string $type Текущий тип ноды.
     * @param string $domid Доверенная основа идентификаторов виджета.
     * @param array|null $work Подтверждённый DisplayWork.
     * @param array{nested:bool,authortitle:string,cardtype:array|false} $heading Контекст оболочки.
     */
    private function __construct(
        private readonly string $type,
        private readonly string $domid,
        private readonly ?array $work,
        private readonly array $heading,
    ) {
        $this->inputkind = $work['inputkind'] ?? null;
        $this->historical = ($work['historical'] ?? false) === true;
        $this->editable = $work === null || ($work['editable'] ?? false) === true;
        $values = $work['values'] ?? [];
        usort($values, static fn(array $a, array $b): int => $a['sortindex'] <=> $b['sortindex']);
        $this->values = $values;
        foreach ($this->values as $index => $row) {
            $input = $row['inputindex'];
            $this->byinput[$input][] = $index;
            if ($row['choiceindex'] !== null) {
                $this->bychoice[$input][$row['choiceindex']][] = $index;
            }
        }
        $mode = $work['multifillmode'] ?? null;
        $marks = $work['marks'] ?? null;
        $this->multifillmode = $this->saved_multifill_mode(is_string($mode) ? $mode : null);
        $this->marks = $this->index_marks(is_array($marks) ? $marks : []);
        $this->resulttext = self::result_text($work['result'] ?? null);
    }

    /**
     * Готовит шаблон виджета для уже разрешённой ноды принятого снимка.
     *
     * @param array $node DisplayNode с собственными DisplayData, позициями пропусков и DisplayWork.
     * @param string $domid Уникальная основа DOM-идентификаторов этой ноды.
     * @param context_module $context Контекст принятого ответа для пассивных частей.
     * @param array{nested:bool,authortitle:string,cardtype:array|false} $heading Контекст оболочки с литеральным названием.
     * @param bool $subtitles Действующий выбор субтитров для пассивного материала.
     * @return array{error:?string,parts:list<array>,historyrows:list<array>,resulttext:?string,
     *     headingresult:?string,usesauthortitle:bool} Контекст шаблона.
     */
    public static function export(
        array $node,
        string $domid,
        context_module $context,
        array $heading,
        bool $subtitles,
    ): array {
        $fields = new self($node['nodetype'], $domid, $node['work'] ?? null, $heading);
        $error = null;
        $parts = [];
        try {
            if (($node['widgeterror'] ?? false) === true) {
                throw new UnexpectedValueException();
            }
            $parts = $fields->project_parts($node, $context, $subtitles);
        } catch (UnexpectedValueException) {
            $error = self::string('invalidwidgetdata');
        }
        $result = $fields->historical ? null : $fields->resulttext;
        $unchecked = $fields->compatible_work() && ($fields->work['result']['totalunits'] ?? null) === 0;
        $headingresult = null;
        if ($fields->type === 'multifill') {
            $inline = ($node['checkable'] ?? null) === true;
            if ($error === null && $heading['nested'] && $inline && $fields->multifillmode === 'inline') {
                $headingresult = $fields->positive_result();
            }
            if (($heading['nested'] || !$inline) && !$unchecked) {
                $result = null;
            }
        } else if ($heading['nested'] && in_array($fields->type, ['question', 'ordering'], true)) {
            $result = $fields->type === 'question' && $unchecked ? $result : null;
        }
        return [
            'error' => $error,
            'parts' => $parts,
            'historyrows' => $fields->history_rows($fields->historical ? $fields->resulttext : null),
            'resulttext' => $result,
            'headingresult' => $headingresult,
            'usesauthortitle' => $error === null && $fields->usesauthortitle,
        ];
    }

    /**
     * Заменяет только активные части, оставляя исходные позиции всех фрагментов.
     *
     * @param array $node Допущенные прямые данные, поля и параметры редактора.
     * @param context_module $context Контекст для собственных материалов.
     * @param bool $subtitles Включены ли субтитры для пассивного материала.
     * @return list<array> Упорядоченные части шаблона.
     */
    private function project_parts(array $node, context_module $context, bool $subtitles): array {
        $data = $node['data'];
        $gaps = $node['gaps'] ?? [];
        $checkable = ($node['checkable'] ?? null) === true;
        if ($gaps !== [] && ($this->type !== 'multifill' || !$checkable)) {
            throw new UnexpectedValueException();
        }
        if ($this->heading['authortitle'] !== '') {
            self::take_text($data, 'title');
        }
        $active = match ($this->type) {
            'question' => $this->question($data),
            'multifill' => $checkable ? $this->inline($data, $gaps) : $this->textarea($data, $node, $context),
            'singleChoice', 'multipleChoice', 'matching' => $this->groups($data),
            'ordering' => $this->ordering($data, $node['headingordinal'] ?? null, $checkable),
            default => throw new UnexpectedValueException(),
        };
        $parts = [];
        foreach ($active as $position => $part) {
            $parts[$position][] = $part;
        }
        foreach ($data === [] ? [] : material::project_data(array_values($data), $this->domid, $context, $subtitles) as $entry) {
            $parts[$entry['sortindex']][] = ['material' => $entry['part']];
        }
        ksort($parts, SORT_NUMERIC);
        return array_merge(...array_values($parts));
    }

    /**
     * Связывает первое собственное непустое тело с нативным полем вопроса.
     *
     * @param list<array> $data Прямые данные с удалением использованного значения.
     * @return array<int, array> Поле на позиции своего тела либо после остальных частей.
     */
    private function question(array &$data): array {
        $position = self::take_text($data, 'body');
        $field = $this->text_field(1);
        $label = $position['value'] ?? self::string('responselabel');
        $title = $this->heading['authortitle'];
        $nested = $this->heading['nested'];
        $field['label'] = self::literal($label);
        $field['heading'] = $nested;
        $field['headingid'] = "$this->domid-title";
        $field['hastitle'] = $title !== '' && $title !== $label;
        $field['titlehtml'] = self::literal($title);
        $field['cardtype'] = $nested ? $this->heading['cardtype'] : false;
        if ($field['cardtype'] !== false && $field['cardtype']['typelabel'] !== '') {
            $field['cardtype'] = card_type::export($this->type, $label);
        }
        $field['headingresult'] = $nested && $field['mark'] === null ? $this->positive_result() : null;
        $this->usesauthortitle = $nested;
        return [($position['sortindex'] ?? PHP_INT_MAX) => ['question' => $field]];
    }

    /**
     * Собирает прямые тела в единственное многострочное поле.
     *
     * @param list<array> $data Прямые данные с удалением использованных тел.
     * @param array $node Параметры поколения и закреплённого редактора.
     * @param context_module $context Допущенный контекст модуля.
     * @return array<int, array> Поле на позиции первого тела.
     */
    private function textarea(array &$data, array $node, context_module $context): array {
        $position = PHP_INT_MAX;
        $bodies = [];
        foreach ($data as $index => $entry) {
            if ($entry['datatype'] === 'text' && $entry['datarole'] === 'body') {
                $body = $entry['value'] ?? '';
                if (!is_string($body)) {
                    throw new UnexpectedValueException();
                }
                $bodies[] = $body;
                $position = min($position, $entry['sortindex']);
                self::retain_hint($data, $index);
            }
        }
        $index = $this->written_value_index();
        if (!$this->editable) {
            if ($index === null) {
                return [];
            }
            $row = $this->values[$index];
            $html = written_response::html($row['textvalue'], $row['textformat'], $context, player: true);
            $this->bound[$index] = true;
            return [$position => ['textarea' => [
                'readonly' => true,
                'label' => self::literal(self::string('responselabel')),
                'answerhtml' => $html,
                'answerlabelid' => "$this->domid-title",
            ]]];
        }
        $saved = $index === null ? null : [
            'textvalue' => $this->values[$index]['textvalue'],
            'textformat' => $this->values[$index]['textformat'],
        ];
        $field = $this->answer_editor(implode("\n", $bodies), $saved, $node, $context);
        if ($index !== null) {
            $this->bound[$index] = true;
        }
        return [$position => ['textarea' => $field]];
    }

    /**
     * Находит сохранённую пару в совместимой форме свободного ответа, включая пустой текст.
     *
     * @return int|null Индекс единственной действительной строки для первого поля.
     */
    private function written_value_index(): ?int {
        if ($this->historical || $this->inputkind !== 'multifill' || $this->multifillmode !== 'textarea'
                || count($this->values) !== 1 || $this->values[0]['inputindex'] !== 1) {
            return null;
        }
        $row = $this->values[0];
        $format = $row['textformat'] ?? null;
        return self::is_text_value($row, true) && is_int($format) && written_response::supports($format) ? 0 : null;
    }

    /**
     * Проецирует активное поле редактора и при необходимости регистрирует требования Moodle.
     *
     * @param string $initial Литерал из прямых авторских тел.
     * @param array{textvalue:string,textformat:int}|null $saved Допущенная пара из сохранённой формы.
     * @param array $node Параметры поколения и закреплённого редактора.
     * @param context_module $context Допущенный контекст модуля.
     * @return array Контекст редактируемого поля.
     */
    private function answer_editor(string $initial, ?array $saved, array $node, context_module $context): array {
        $label = self::string('responselabel');
        $logicalid = "$this->domid-input-1";
        $mount = $node['editormount'] ?? '';
        $id = $mount === '' ? $logicalid : "$logicalid-$mount";
        $editor = written_response::editor(
            $initial,
            $saved,
            $context,
            ($node['registereditor'] ?? false) === true ? $id : null,
            $node['editorcontext'] ?? null,
        );
        $formatlabel = $editor['editor'] === 'textarea' && $editor['textformat'] === (int) FORMAT_HTML
            ? get_string('editorxformat', 'editor', $label) . ': ' . format_text_menu()[$editor['textformat']]
            : '';
        return [
            'label' => self::literal($label),
            'readonly' => false,
            'id' => $id,
            'logicalfieldid' => $logicalid,
            'inputindex' => 1,
            'editor' => $editor['editor'],
            'textformat' => $editor['textformat'],
            'valuehtml' => self::literal($editor['value']),
            'formatlabel' => $formatlabel,
        ];
    }

    /**
     * Вставляет поля исключительно по подтверждённым координатам UTF-8 байтов.
     *
     * @param list<array> $data Прямые данные с удалением использованных тел.
     * @param list<array{sortindex:int,inputindex:int,byteoffset:int}> $gaps Публичные координаты R.
     * @return array<int, array> Исходные текстовые части со встроенными полями.
     */
    private function inline(array &$data, array $gaps): array {
        $parts = [];
        foreach (multifill_markup::display_segments($data, $gaps) as $body) {
            $segments = [];
            foreach ($body['segments'] as $segment) {
                $segments[] = isset($segment['text'])
                    ? ['text' => self::literal($segment['text'])]
                    : ['gap' => $this->text_field($segment['inputindex'])];
            }
            $parts[$body['sortindex']] = ['inline' => ['segments' => $segments]];
            self::retain_hint($data, $body['sourceindex']);
        }
        return $parts;
    }

    /**
     * Сопоставляет однозначный сохранённый текст и готовую отметку.
     *
     * @param int $input Исходный номер поля.
     * @return array Контекст нативного текстового поля.
     */
    private function text_field(int $input): array {
        $value = '';
        $mark = null;
        if ($this->compatible_work() && ($this->type !== 'multifill' || $this->multifillmode === 'inline')) {
            $index = $this->candidate($input);
            if ($index !== null && self::is_text_value($this->values[$index], false)) {
                $row = $this->values[$index];
                $value = $row['textvalue'];
                $mark = $this->bind_value('field', $index);
            } else if (!isset($this->byinput[$input])) {
                $mark = $this->take_mark('field', $input);
            }
        }
        return [
            'id' => "$this->domid-input-$input",
            'inputindex' => $input,
            'value' => self::literal($value),
            'readonly' => !$this->editable,
            'mark' => $mark,
        ];
    }

    /**
     * Готовит группы выбора в исходном порядке вариантов и элементов.
     *
     * @param list<array> $data Прямые данные с удалением использованных коллекций и легенды.
     * @return array<int, array> Группы на позиции основной коллекции.
     */
    private function groups(array &$data): array {
        $options = self::take_collection($data, 'options', 'option', 2);
        $matching = $this->type === 'matching';
        $fallbacklegend = false;
        if ($matching) {
            $items = self::take_collection($data, 'items', 'item', 1);
        } else {
            $instruction = self::take_text($data, 'instruction');
            $fallback = $this->type === 'multipleChoice' ? 'responsemultiplechoice' : 'responsesinglechoice';
            $fallbacklegend = $instruction === null;
            $items = [
                'sortindex' => $options['sortindex'],
                'value' => [['value' => $instruction['value'] ?? self::string($fallback), 'hint' => null]],
            ];
        }
        $itemnames = self::instance_names($items['value'], 'item');
        $optionnames = self::instance_names($options['value'], 'option');
        $title = $this->heading['authortitle'];
        $match = $this->heading['nested'] && $title !== '' ? array_search($title, $itemnames, true) : false;
        $this->usesauthortitle = $match !== false;
        $iconindex = $match !== false ? $match : ($title === '' ? 0 : null);
        $cardtype = $this->heading['nested'] ? $this->heading['cardtype'] : false;
        if ($cardtype !== false && $iconindex !== null && ($fallbacklegend || $title === '')) {
            $cardtype = card_type::export($this->type, $itemnames[$iconindex], $fallbacklegend);
        }
        $groups = [];
        foreach ($items['value'] as $index => $item) {
            $group = $this->choice_group($index + 1, $item, $itemnames[$index], $options['value'], $optionnames);
            $group['usesauthortitle'] = $match === $index;
            $group['headingid'] = $group['usesauthortitle'] ? "$this->domid-title" : '';
            $group['cardtype'] = $index === $iconindex ? $cardtype : false;
            $groups[] = $group;
        }
        return [$items['sortindex'] => ['groups' => $groups]];
    }

    /**
     * Готовит нативную группу одного вопроса выбора или одной стороны сопоставления.
     *
     * @param int $input Исходный номер элемента или вопроса.
     * @param array $item Подпись и подсказка исходного элемента.
     * @param string $legend Доступное авторское имя группы.
     * @param list<array> $options Авторские варианты.
     * @param list<string> $names Доступные имена вариантов.
     * @return array Контекст fieldset и его контролов.
     */
    private function choice_group(int $input, array $item, string $legend, array $options, array $names): array {
        $name = "$this->domid-input-$input";
        $checkbox = $this->type === 'multipleChoice';
        $choices = [];
        foreach ($options as $index => $option) {
            $choice = $index + 1;
            $value = $this->candidate($input, $checkbox ? $choice : null);
            $checked = $value !== null && $this->compatible_choice($this->values[$value], $choice, $item, $option);
            $label = $option['value'] === '' ? $names[$index] : $option['value'];
            $hint = $option['hint'] ?? '';
            $choices[] = [
                'id' => "$name-choice-$choice",
                'choiceindex' => $choice,
                'label' => self::literal($label),
                'accessiblelabel' => $label === $names[$index] ? '' : self::literal($names[$index]),
                'hint' => self::literal($hint),
                'hashint' => $hint !== '',
                'checked' => $checked,
                'disabled' => !$this->editable,
                'checkbox' => $checkbox,
                'mark' => $checked ? $this->bind_value('choice', $value) : null,
            ];
        }
        $hint = $item['hint'] ?? '';
        $compatible = $this->compatible_group($input, $item['value']);
        $groupmark = $compatible ? $this->take_mark('group', $input) : null;
        $incomplete = $checkbox && $compatible && ($this->work['incomplete'] ?? false) === true;
        $description = array_filter([
            $hint !== '' ? "$name-hint" : null,
            $incomplete ? "$name-incomplete" : null,
        ]);
        return [
            'legend' => self::literal($legend),
            'name' => $name,
            'inputindex' => $input,
            'hint' => self::literal($hint),
            'hashint' => $hint !== '',
            'groupmark' => $groupmark,
            'incomplete' => $incomplete,
            'description' => implode(' ', $description),
            'choices' => $choices,
        ];
    }

    /**
     * Сверяет типизированную сохранённую пару с точными исходными экземплярами.
     *
     * @param array $row Сохранённая строка выбора.
     * @param int $choice Исходный номер текущего варианта.
     * @param array $item Текущий исходный элемент.
     * @param array $option Текущий вариант.
     * @return bool Адрес и требуемые сохранённые подписи совпадают.
     */
    private function compatible_choice(array $row, int $choice, array $item, array $option): bool {
        return $row['choiceindex'] === $choice && $row['choicelabel'] === $option['value']
            && ($this->type !== 'matching' || $row['itemlabel'] === $item['value']);
    }

    /**
     * Сохраняет отметку переименованного элемента сопоставления в истории.
     *
     * @param int $input Исходный номер группы.
     * @param string $label Авторская подпись первой стороны.
     * @return bool Отметка относится к текущей группе.
     */
    private function compatible_group(int $input, string $label): bool {
        if (!$this->compatible_work()) {
            return false;
        }
        if ($this->type === 'matching') {
            foreach ($this->byinput[$input] ?? [] as $index) {
                if ($this->values[$index]['itemlabel'] !== $label) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Готовит один банк и один список мест назначения для исходных экземпляров.
     *
     * @param list<array> $data Прямые данные с удалением использованных коллекций.
     * @param int|null $ordinal Порядок внутри ближайшего задания из допущенного снимка.
     * @param bool $checkable Виджет предусматривает автопроверку.
     * @return array<int, array> Виджет на позиции исходных элементов.
     */
    private function ordering(array &$data, ?int $ordinal, bool $checkable): array {
        $items = self::take_collection($data, 'items', 'item', 2);
        $positions = self::take_collection($data, 'positions', 'position', 2, true);
        $groupsmode = $positions !== null;
        $destinations = $this->ordering_destinations($positions['value'] ?? null, count($items['value']));
        [$bank, $placed] = $this->ordering_items($items['value'], $destinations, $positions['value'] ?? null);
        foreach ($placed as $index => $entries) {
            $destinations[$index]['items'] = self::placement_order($entries);
        }
        $domid = "$this->domid-ordering";
        $editable = $this->editable;
        if ($editable && count($bank) > 1) {
            // Повторный рендер той же ноды сохраняет исходный порядок для возврата и сброса.
            $ranks = [];
            foreach ($bank as $index => $item) {
                $ranks[$index] = hash('sha256', "$domid:{$item['inputindex']}");
            }
            asort($ranks, SORT_STRING);
            $order = array_keys($ranks);
            if ($order === array_keys($bank)) {
                $order[] = array_shift($order);
            }
            $bank = array_map(static fn(int $index): array => $bank[$index], $order);
        }
        return [$items['sortindex'] => ['ordering' => [
            'heading' => $this->ordering_heading($ordinal, $checkable),
            'uncheckedstatus' => $this->heading['nested'] && !$checkable && $this->compatible_work()
                && $this->inputkind === 'ordering'
                && ($this->work['result']['totalunits'] ?? null) === 0 ? $this->resulttext : null,
            'domid' => $domid,
            'editable' => $editable,
            'groupsmode' => $groupsmode,
            'help' => self::string('orderinghelp'),
            'status' => self::string('orderingunassignedcount', count($bank)),
            'banklabel' => self::string('orderingunassigned'),
            'destinationslabel' => $groupsmode ? get_string('groups') : self::string('orderingpositions'),
            'bank' => $bank,
            'destinations' => array_values($destinations),
        ]]];
    }

    /**
     * Готовит текст заголовка ordering после сопоставления принятых размещений.
     *
     * @param int|null $ordinal Порядок блока по снимку.
     * @param bool $checkable Виджет предусматривает автопроверку.
     * @return array{id:string,html:string,cardtype:array|false}|false Заголовок вложенного блока.
     */
    private function ordering_heading(?int $ordinal, bool $checkable): array|false {
        if (!$this->heading['nested'] || $ordinal === null || $ordinal < 1) {
            return false;
        }
        $title = self::string('playerwidgettask', $ordinal);
        if ($this->heading['authortitle'] !== '') {
            $title = self::string('playerwidgettaskwithtitle', (object) [
                'task' => $title,
                'title' => $this->heading['authortitle'],
            ]);
        }
        $result = $checkable ? $this->positive_result() : null;
        if ($result !== null) {
            $title = self::string('playerwidgetheadingresult', (object) ['result' => $result, 'title' => $title]);
        }
        $this->usesauthortitle = true;
        return ['id' => "$this->domid-title", 'html' => self::literal($title), 'cardtype' => $this->heading['cardtype']];
    }

    /**
     * Называет именованные группы автора или создаёт номерные места.
     *
     * @param list<array>|null $positions Авторские группы, если коллекция присутствует.
     * @param int $count Число мест в номерном режиме.
     * @return array<int, array> Контексты мест по исходному номеру.
     */
    private function ordering_destinations(?array $positions, int $count): array {
        $destinations = [];
        $names = $positions === null ? [] : self::instance_names($positions, 'position');
        foreach (range(1, $positions === null ? $count : count($positions)) as $choice) {
            $entry = $positions[$choice - 1] ?? null;
            $name = $names[$choice - 1] ?? self::string('responseposition', $choice);
            $label = $entry['value'] ?? $name;
            $hint = $entry['hint'] ?? '';
            $destinations[$choice] = [
                'choiceindex' => $choice,
                'label' => self::literal($label === '' ? $name : $label),
                'hint' => self::literal($hint),
                'hashint' => $hint !== '',
                'mark' => $this->compatible_work() ? $this->take_mark('placement', null, $choice) : null,
                'items' => [],
                'accessiblelabel' => self::literal($name),
                'actionlabel' => self::literal(self::string('orderingdestination', $name)),
            ];
        }
        return $destinations;
    }

    /**
     * Связывает размещения в сохранённом порядке и кладёт остальные экземпляры в банк.
     *
     * @param list<array> $items Исходные экземпляры.
     * @param array<int, array> $destinations Контексты доступных мест.
     * @param list<array>|null $positions Исходные подписи явных мест.
     * @return array{list<array>, array<int, list<array>>} Банк и размещённые по местам элементы.
     */
    private function ordering_items(array $items, array $destinations, ?array $positions): array {
        $names = self::instance_names($items, 'item');
        $placed = [];
        $used = [];
        foreach ($this->values as $index => $row) {
            $input = $row['inputindex'];
            $choice = $row['choiceindex'];
            if ($index !== $this->candidate($input) || !isset($items[$input - 1], $destinations[$choice])) {
                continue;
            }
            if ($row['itemlabel'] !== $items[$input - 1]['value'] || ($positions === null && isset($placed[$choice]))
                    || !self::compatible_destination($row, $positions[$choice - 1] ?? null)) {
                continue;
            }
            $item = self::ordering_item($input, $items[$input - 1], $names[$input - 1], $this->bind_value('placement', $index));
            $placed[$choice][] = ['item' => $item, 'placeindex' => $row['placeindex']];
            $used[$input] = true;
        }
        $bank = [];
        foreach ($items as $index => $entry) {
            $input = $index + 1;
            if (!isset($used[$input])) {
                $mark = $this->compatible_work() && !isset($this->byinput[$input]) ? $this->take_mark('placement', $input) : null;
                $bank[] = self::ordering_item($input, $entry, $names[$index], $mark);
            }
        }
        return [$bank, $placed];
    }

    /**
     * Проверяет подпись именованной группы или идентичность номерного места.
     *
     * @param array $row Сохранённое размещение.
     * @param array|null $position Исходное явное место, если оно имеется.
     * @return bool Сохранённый адрес применим.
     */
    private static function compatible_destination(array $row, ?array $position): bool {
        if ($position !== null) {
            return $row['choicelabel'] === $position['value'];
        }
        $number = $row['choiceindex'];
        return $row['choicelabel'] === null || $row['choicelabel'] === (string) $number
            || $row['choicelabel'] === self::string('responseposition', $number);
    }

    /**
     * Готовит один экземпляр независимо от его размещения.
     *
     * @param int $input Авторский номер элемента.
     * @param array $entry Авторские подпись и подсказка.
     * @param string $name Доступное имя экземпляра.
     * @param string|null $mark Готовая локализованная отметка.
     * @return array Контекст одного экземпляра.
     */
    private static function ordering_item(int $input, array $entry, string $name, ?string $mark): array {
        $hint = $entry['hint'] ?? '';
        return [
            'inputindex' => $input,
            'label' => self::literal($entry['value'] === '' ? $name : $entry['value']),
            'accessiblelabel' => self::literal($name),
            'hint' => self::literal($hint),
            'hashint' => $hint !== '',
            'mark' => $mark,
        ];
    }

    /**
     * Упорядочивает размещения по подтверждённым внутренним номерам.
     *
     * @param list<array{item:array,placeindex:?int}> $entries Размещения в исходном порядке строк.
     * @return list<array> Экземпляры места назначения в порядке показа.
     */
    private static function placement_order(array $entries): array {
        $known = array_filter($entries, static fn(array $entry): bool => $entry['placeindex'] > 0);
        if (count($known) === count($entries)) {
            // Стабильная сортировка сохраняет sortindex при равных placeindex.
            usort($entries, static fn(array $a, array $b): int => $a['placeindex'] <=> $b['placeindex']);
        }
        return array_column($entries, 'item');
    }

    /**
     * Находит единственную обязательную или необязательную коллекцию контрола.
     *
     * @param list<array> $data Прямые данные с сохранением подсказки коллекции.
     * @param string $role Роль коллекции.
     * @param string $member Роль непосредственного элемента.
     * @param int $minimum Минимальное число элементов в существующей коллекции.
     * @param bool $optional Разрешено ли отсутствие коллекции.
     * @return array|null Допущенная коллекция.
     * @throws UnexpectedValueException При отсутствующей обязательной или повреждённой коллекции.
     */
    private static function take_collection(
        array &$data,
        string $role,
        string $member,
        int $minimum,
        bool $optional = false,
    ): ?array {
        $collections = array_filter($data, static fn(array $entry): bool => $entry['datarole'] === $role);
        if ($optional && $collections === []) {
            return null;
        }
        if (count($collections) !== 1) {
            throw new UnexpectedValueException();
        }
        $index = array_key_first($collections);
        $entry = $collections[$index];
        if ($entry['datatype'] !== 'collection' || !is_array($entry['value']) || !array_is_list($entry['value'])
                || count($entry['value']) < $minimum) {
            throw new UnexpectedValueException();
        }
        foreach ($entry['value'] as $value) {
            if (($value['datatype'] ?? null) !== 'text' || ($value['datarole'] ?? null) !== $member
                    || !is_string($value['value'] ?? null)) {
                throw new UnexpectedValueException();
            }
        }
        self::retain_hint($data, $index);
        return $entry;
    }

    /**
     * Выбирает первый собственный непустой текст указанной роли.
     *
     * @param list<array> $data Прямые данные с сохранением собственной подсказки текста.
     * @param string $role Роль текста, который станет подписью.
     * @return array|null Исходный текст с его позицией.
     */
    private static function take_text(array &$data, string $role): ?array {
        foreach ($data as $index => $entry) {
            if ($entry['datatype'] === 'text' && $entry['datarole'] === $role
                    && is_string($entry['value']) && $entry['value'] !== '') {
                self::retain_hint($data, $index);
                return $entry;
            }
        }
        return null;
    }

    /**
     * Сохраняет собственную подсказку использованного значения на прежней позиции.
     *
     * @param list<array> $data Прямые данные.
     * @param int $index Исходная позиция записи в списке.
     */
    private static function retain_hint(array &$data, int $index): void {
        $entry = $data[$index];
        if ($entry['hint'] === null || $entry['hint'] === '') {
            unset($data[$index]);
            return;
        }
        $data[$index] = [
            'sortindex' => $entry['sortindex'],
            'datatype' => 'text',
            'datarole' => 'hint',
            'value' => '',
            'hint' => $entry['hint'],
        ];
    }

    /**
     * Добавляет исходный номер только для неоднозначных или пустых подписей.
     *
     * @param list<array> $entries Собственные элементы коллекции.
     * @param string $kind Вид экземпляра item, option или position.
     * @return list<string> Доступные названия в исходном порядке.
     */
    private static function instance_names(array $entries, string $kind): array {
        $labels = array_column($entries, 'value');
        $counts = array_count_values($labels);
        $names = [];
        foreach ($labels as $index => $label) {
            $number = $index + 1;
            $names[] = match (true) {
                $label === '' => self::string('response' . $kind, $number),
                $counts[$label] > 1 => self::string('response' . $kind . 'number', (object) [
                    'label' => $label,
                    'number' => $number,
                ]),
                default => $label,
            };
        }
        return $names;
    }

    /**
     * Определяет историческую форму только из подтверждённого режима или валидного раннего номера.
     *
     * @param string|null $mode Готовый факт о прежней форме, если он имеется.
     * @return string|null inline, textarea либо неизвестная форма.
     */
    private function saved_multifill_mode(?string $mode): ?string {
        if ($mode === 'inline' || $mode === 'textarea') {
            return $mode;
        }
        if ($this->inputkind === 'multifill') {
            foreach ($this->values as $row) {
                if ($row['inputindex'] > 1 && self::is_text_value($row, false)) {
                    return 'inline';
                }
            }
        }
        return null;
    }

    /**
     * Проверяет, что браузер может сохранить этот текст в текущем виде поля.
     *
     * @param array $row Сохранённое значение.
     * @param bool $multiline Сохраняет ли поле переводы строк.
     * @return bool Строка относится к текстовому полю и сохраняется целиком.
     */
    private static function is_text_value(array $row, bool $multiline): bool {
        return $row['choiceindex'] === null && is_string($row['textvalue'])
            && ($multiline || strpbrk($row['textvalue'], "\r\n") === false);
    }

    /**
     * Определяет, можно ли связать отметку со структурой принятого виджета.
     *
     * @return bool Работа принадлежит текущему владельцу и не подтверждает другой вид поля.
     */
    private function compatible_work(): bool {
        return !$this->editable && !$this->historical && ($this->inputkind === null || $this->inputkind === $this->type);
    }

    /**
     * Возвращает только числовой результат текущей совместимой формы.
     *
     * @return string|null Локализованный итог подтверждённой автопроверки.
     */
    private function positive_result(): ?string {
        $total = $this->work['result']['totalunits'] ?? null;
        return is_int($total) && $total > 0 && $this->compatible_work() && $this->inputkind === $this->type
                && count($this->bound) === count($this->values)
            ? $this->resulttext : null;
    }

    /**
     * Выбирает сохранённую строку только при непротиворечивом исходном адресе.
     *
     * @param int $input Исходный номер поля или элемента.
     * @param int|null $choice Исходный номер независимого флажка.
     * @return int|null Индекс единственной сопоставимой строки.
     */
    private function candidate(int $input, ?int $choice = null): ?int {
        if ($this->editable || $this->historical || $this->inputkind !== $this->type) {
            return null;
        }
        $indexes = $choice === null ? ($this->byinput[$input] ?? []) : ($this->bychoice[$input][$choice] ?? []);
        return count($indexes) === 1 ? $indexes[0] : null;
    }

    /**
     * Индексирует только полные готовые факты с допустимым исходным адресом.
     *
     * @param list<array> $marks Авторитетные отметки этой работы.
     * @return array<string, array> Отметки, для которых ещё предстоит выбрать место показа.
     */
    private function index_marks(array $marks): array {
        $recorded = [];
        $scope = self::saved_scope($this->inputkind);
        foreach ($this->values as $row) {
            if (is_bool($row['iscorrect'])) {
                $choice = $scope === 'field' ? null : $row['choiceindex'];
                $recorded[self::address($scope, $row['inputindex'], $choice)] = true;
            }
        }
        $indexed = [];
        foreach ($marks as $entry) {
            if (!is_array($entry) || !self::valid_mark($entry)) {
                continue;
            }
            $key = self::address($entry['scope'], $entry['inputindex'] ?? null, $entry['choiceindex'] ?? null);
            if (!isset($recorded[$key])) {
                $indexed[$key] ??= $entry;
            }
        }
        return $indexed;
    }

    /**
     * Проверяет согласованность типа отметки и её исходных координат.
     *
     * @param array $entry Массив готовой отметки.
     * @return bool Отметка имеет согласованный тип и адрес.
     */
    private static function valid_mark(array $entry): bool {
        $mark = $entry['mark'] ?? null;
        if (!in_array($mark, ['correct', 'incorrect', 'missing'], true)) {
            return false;
        }
        $input = $entry['inputindex'] ?? null;
        $choice = $entry['choiceindex'] ?? null;
        $hasinput = is_int($input) && $input > 0;
        $haschoice = is_int($choice) && $choice > 0;
        return match ($entry['scope'] ?? null) {
            'field', 'group' => $hasinput && $choice === null,
            'choice' => $hasinput && $haschoice && $mark !== 'missing',
            'placement' => ($hasinput && $haschoice)
                || ($mark === 'missing' && (($hasinput && $choice === null) || ($input === null && $haschoice))),
            default => false,
        };
    }

    /**
     * Помечает сопоставленную строку выведенной и получает её подтверждённый итог.
     *
     * @param string $scope Область отметки поля, выбора или положения.
     * @param int $index Индекс сохранённой строки.
     * @return string|null Текст известной отметки.
     */
    private function bind_value(string $scope, int $index): ?string {
        $this->bound[$index] = true;
        return $this->row_mark($scope, $this->values[$index]);
    }

    /**
     * Показывает записанную отметку строки при её наличии.
     *
     * @param string $scope Область отметки.
     * @param array $row Сохранённая строка.
     * @return string|null Текст готовой отметки, если она существует.
     */
    private function row_mark(string $scope, array $row): ?string {
        return match ($row['iscorrect']) {
            true => self::string('responsecorrect'),
            false => self::string('responseincorrect'),
            default => $this->take_mark($scope, $row['inputindex'], $scope === 'field' ? null : $row['choiceindex']),
        };
    }

    /**
     * Получает готовую отметку адреса один раз.
     *
     * @param string $scope Область отметки.
     * @param int|null $input Исходный номер поля или элемента.
     * @param int|null $choice Исходный номер варианта или места.
     * @return string|null Текст отметки, если она существует.
     */
    private function take_mark(string $scope, ?int $input, ?int $choice = null): ?string {
        $key = self::address($scope, $input, $choice);
        if (!isset($this->marks[$key])) {
            return null;
        }
        $mark = $this->marks[$key]['mark'];
        unset($this->marks[$key]);
        return self::string('response' . $mark);
    }

    /**
     * Кодирует координаты отметки, включая односторонние адреса ordering.
     *
     * @param string $scope Тип области.
     * @param int|null $input Номер поля или элемента.
     * @param int|null $choice Номер варианта или места.
     * @return string Ключ подтверждённого адреса внутри ноды.
     */
    private static function address(string $scope, ?int $input, ?int $choice): string {
        return "$scope:$input:$choice";
    }

    /**
     * Собирает историю из несопоставленных строк и адресов готовых отметок.
     *
     * @param string|null $formerresult Итог у прежнего владельца, если известен.
     * @return list<array> История в порядке хранимых значений.
     */
    private function history_rows(?string $formerresult): array {
        $history = [];
        if ($this->historical) {
            $origin = $this->work['historicalwork'] ?? null;
            $date = isset($origin['timesubmitted']) ? userdate($origin['timesubmitted']) : null;
            $history[] = self::history_row('history', null, null, null, [$origin['ownerlabel'] ?? null, $date, $formerresult]);
        }
        $scope = self::saved_scope($this->inputkind);
        foreach ($this->values as $index => $row) {
            if (isset($this->bound[$index])) {
                continue;
            }
            $input = $row['inputindex'];
            $choice = $scope === 'field' ? null : $row['choiceindex'];
            $place = $scope === 'placement' ? $row['placeindex'] : null;
            $mark = $this->row_mark($scope, $row);
            $details = self::history_details($this->inputkind, $scope, $input, $choice, $row);
            $history[] = self::history_row($scope, $input, $choice, $place, $details, $mark);
        }
        foreach ($this->marks as $entry) {
            $scope = $entry['scope'];
            $input = $entry['inputindex'] ?? null;
            $choice = $entry['choiceindex'] ?? null;
            $details = self::history_details($this->inputkind, $scope, $input, $choice, []);
            $history[] = self::history_row($scope, $input, $choice, null, $details, self::string('response' . $entry['mark']));
        }
        if ($this->historical && ($this->work['incomplete'] ?? false) === true) {
            $history[] = self::history_row('group', 1, null, null, [self::string('responseincomplete')]);
        }
        return $history;
    }

    /**
     * Возвращает необработанный текст одной сохранённой строки для страницы принятой работы.
     *
     * @param string $inputkind Тип ввода на момент записи.
     * @param array $row Сохранённые координаты, подписи и значение.
     * @return list<string|null> Адрес и доступные сохранённые детали для экранирования при выводе.
     */
    public static function saved_value_details(string $inputkind, array $row): array {
        $scope = self::saved_scope($inputkind);
        return self::history_details($inputkind, $scope, $row['inputindex'], $row['choiceindex'], $row);
    }

    /**
     * Возвращает безопасные исторические подробности в исходных номерах и подписях.
     *
     * @param string|null $inputkind Тип ввода на момент записи.
     * @param string $scope Область сохранённой строки или отметки.
     * @param int|null $input Исходный номер поля, группы или элемента.
     * @param int|null $choice Исходный номер варианта или места.
     * @param array $row Сохранённые подписи и значение при наличии строки.
     * @return list<string|null> Адрес и доступные сохранённые детали.
     */
    private static function history_details(?string $inputkind, string $scope, ?int $input, ?int $choice, array $row): array {
        $item = $row['itemlabel'] ?? null;
        $label = $row['choicelabel'] ?? null;
        return match ($scope) {
            'field' => [self::history_number('field', $input), $row['textvalue'] ?? null],
            'group' => [self::history_number($inputkind === 'matching' ? 'item' : 'option', $input), $item],
            'choice' => [
                self::history_number($inputkind === 'matching' ? 'item' : 'field', $input),
                $inputkind === 'matching' ? $item : null,
                self::history_number('option', $choice),
                $label,
            ],
            'placement' => [
                self::history_number('item', $input),
                $item,
                self::history_number('position', $choice),
                $label,
                isset($row['placeindex']) ? get_string('order') . ' ' . $row['placeindex'] : null,
            ],
        };
    }

    /**
     * Готовит нейтральное имя исходного номера без текущей авторской подписи.
     *
     * @param string $kind Вид исторической позиции.
     * @param int|null $number Сохранённый номер, если он существует.
     * @return string|null Локализованный номер.
     */
    private static function history_number(string $kind, ?int $number): ?string {
        return $number === null ? null : self::string('response' . $kind, $number);
    }

    /**
     * Отличает поле, выбор и положение по сохранённому типу ввода.
     *
     * @param string|null $inputkind Тип ввода на момент записи.
     * @return string Область сохранённой строки.
     */
    private static function saved_scope(?string $inputkind): string {
        return match ($inputkind) {
            'singleChoice', 'multipleChoice', 'matching' => 'choice',
            'ordering' => 'placement',
            default => 'field',
        };
    }

    /**
     * Готовит одну строку истории с независимо открытыми литеральными подробностями.
     *
     * @param string $scope Область истории.
     * @param int|null $input Исходный номер поля, группы или элемента.
     * @param int|null $choice Исходный номер варианта или позиции.
     * @param int|null $place Очерёдность размещения внутри позиции.
     * @param list<string|null> $details Достоверные сведения для показа.
     * @param string|null $mark Готовая локализованная отметка.
     * @return array Строка для шаблона.
     */
    private static function history_row(
        string $scope,
        ?int $input,
        ?int $choice,
        ?int $place,
        array $details,
        ?string $mark = null,
    ): array {
        $literal = [];
        foreach ($details as $detail) {
            if ($detail !== null) {
                $literal[] = ['text' => self::literal($detail)];
            }
        }
        return [
            'label' => self::literal(self::string('responsesaved')),
            'details' => $literal,
            'mark' => $mark,
            'scope' => $scope,
            'inputindex' => $input,
            'choiceindex' => $choice,
            'placeindex' => $place,
        ];
    }

    /**
     * Форматирует сохранённые счётчики без расчёта учебной отметки.
     *
     * @param array{correctunits:int,totalunits:int}|null $result Подтверждённые счётчики.
     * @return string|null Текст известного результата.
     */
    private static function result_text(?array $result): ?string {
        $correct = $result['correctunits'] ?? null;
        $total = $result['totalunits'] ?? null;
        if (!is_int($correct) || !is_int($total) || $correct < 0 || $correct > $total) {
            return null;
        }
        if ($total === 0) {
            return self::string('playerresultunchecked');
        }
        return self::string('playerresult', (object) [
            'correct' => $correct,
            'total' => $total,
            'percent' => format_float($correct / $total * 100, 2),
        ]);
    }

    /**
     * Сохраняет литеральные сущности при выводе в проверенные тройные слоты шаблона.
     *
     * @param string $plain Исходный текст учебного материала или истории.
     * @return string Экранированный HTML-текст или значение атрибута.
     */
    private static function literal(string $plain): string {
        return htmlspecialchars($plain, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
    }

    /**
     * Читает локализованную строку плагина.
     *
     * @param string $key Ключ строки.
     * @param int|object|string|null $data Параметры строки.
     * @return string Локализованное значение.
     */
    private static function string(string $key, int|object|string|null $data = null): string {
        return get_string($key, 'mod_smoothlingua', $data);
    }
}
