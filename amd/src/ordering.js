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

/**
 * Local ordering and grouping for authorized exercise widgets.
 *
 * @module     mod_smoothlingua/ordering
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getStrings} from 'core/str';

/**
 * Локальные координаты одного виджета в совместимой ветви.
 *
 * @typedef {object} OrderingState
 * @property {string} widgetId Идентификатор виджета.
 * @property {number[]} bank Исходные номера в порядке банка.
 * @property {Array<{choiceindex: number, items: number[]}>} destinations Места и их экземпляры.
 */

const component = 'mod_smoothlingua';
const ordering = '[data-sl-ordering]';
const editable = `${ordering}[data-sl-ordering-editable="true"]`;
const unavailable = '[hidden], [inert]';
const itemSelector = 'li[data-sl-ordering-item]';
const destinationSelector = 'li[data-sl-ordering-destination]';
const controls = {
    select: 'button[type="button"][data-sl-ordering-select]',
    target: 'button[type="button"][data-sl-ordering-target]',
    returnItem: 'button[type="button"][data-sl-ordering-return]',
    reset: 'button[type="button"][data-sl-ordering-reset]',
};
const controlSelector = Object.values(controls).join(', ');
const keys = [
    'orderingmoved', 'orderingresetdone', 'orderingreturned', 'orderingselectioncleared', 'orderingswapped',
    'orderingunassignedcount', 'playerselected',
];
const bound = new WeakSet();
const widgets = new WeakMap();
const strings = new Map();
let loading;

/**
 * Форматирует локальный текст Moodle без повторной подстановки авторского текста.
 *
 * @param {string} template Шаблон Moodle.
 * @param {number|string|object} value Значения для подстановки.
 * @returns {string}
 */
const format = (template, value) => template.replace(/\{\$a(?:->(\w+))?\}/g,
    (placeholder, key) => (key ? value[key] : value) ?? placeholder);

/**
 * Получает только общие строки интерфейса. Названия и размещения остаются в DOM.
 *
 * @returns {Promise<void>}
 */
const loadStrings = () => {
    loading ??= getStrings(keys.map(key => ({key, component}))).then(values => {
        keys.forEach((key, index) => strings.set(key, values[index]));
        return;
    }).catch(() => {
        // Состояние кнопок и DOM доступно при сбое загрузки строк.
    });
    return loading;
};

/**
 * Находит элементы текущего виджета, включая поля в скрытом раскрытии.
 *
 * @param {HTMLElement} root Виджет.
 * @param {string} selector Селектор его элемента.
 * @returns {HTMLElement[]}
 */
const owned = (root, selector) => [...root.querySelectorAll(selector)].filter(element => element.closest(ordering) === root);

/**
 * Выбирает единственный обязательный элемент текущего виджета.
 *
 * @param {HTMLElement} root Виджет.
 * @param {string} selector Селектор обязательного элемента.
 * @returns {HTMLElement|undefined}
 */
const only = (root, selector) => {
    const matches = owned(root, selector);
    return matches.length === 1 ? matches[0] : undefined;
};

/**
 * Читает стабильный исходный номер из разметки.
 *
 * @param {string|undefined} value Атрибут исходного номера.
 * @returns {number}
 */
const indexOf = value => /^[1-9]\d*$/.test(value) && Number.isSafeInteger(Number(value)) ? Number(value) : 0;

/**
 * Читает назначенные текущему виджету места и их нативные кнопки.
 *
 * @param {HTMLElement} root Виджет.
 * @returns {Map<number, object>|undefined}
 */
const readDestinations = root => {
    const destinations = new Map();
    for (const element of owned(root, destinationSelector)) {
        const index = indexOf(element.dataset.slOrderingDestination);
        const list = element.querySelector(':scope > ul[data-sl-ordering-items]');
        const button = element.querySelector(`:scope > ${controls.target}`);
        const name = element.dataset.slOrderingName;
        if (!index || destinations.has(index) || !list || list.childElementCount || button?.id !== `${root.id}-choice-${index}`
            || !name) {
            return undefined;
        }
        destinations.set(index, {list, button, name});
    }
    return destinations;
};

/**
 * Читает экземпляры в банке и местах по их исходным номерам и собственным кнопкам.
 *
 * @param {HTMLElement} root Виджет.
 * @param {Set<HTMLElement>} lists Разрешённые списки размещений.
 * @returns {Map<number, object>|undefined}
 */
const readItems = (root, lists) => {
    const items = new Map();
    for (const element of owned(root, itemSelector)) {
        const index = indexOf(element.dataset.slOrderingItem);
        const button = element.querySelector(`:scope > ${controls.select}`);
        const name = button?.getAttribute('aria-label');
        if (!index || items.has(index) || !lists.has(element.parentElement) || button?.id !== `${root.id}-input-${index}`
            || !name) {
            return undefined;
        }
        items.set(index, {index, element, button, name});
    }
    return items;
};

/**
 * Читает порядок экземпляров в одном списке.
 *
 * @param {HTMLElement} list Банк или место.
 * @returns {number[]}
 */
const indices = list => [...list.children].map(element => indexOf(element.dataset.slOrderingItem));

/**
 * Читает редактируемый виджет и запоминает начальный порядок банка.
 *
 * @param {HTMLElement} root Виджет.
 * @returns {object|undefined}
 */
const readWidget = root => {
    const bank = only(root, 'ul[data-sl-ordering-bank]');
    const status = only(root, '[data-sl-ordering-status]');
    const help = only(root, '[data-sl-ordering-help]');
    const bankName = bank?.parentElement.querySelector('h6')?.textContent.trim();
    const returnButton = only(root, controls.returnItem);
    const reset = only(root, controls.reset);
    const mode = root.dataset.slOrderingMode;
    if (!root.id || !bank || !bankName || !status || !help || returnButton?.id !== `${root.id}-return`
        || reset?.id !== `${root.id}-reset` || !['positions', 'groups'].includes(mode)) {
        return undefined;
    }
    const destinations = readDestinations(root);
    if (!destinations || destinations.size < 2) {
        return undefined;
    }
    const items = readItems(root, new Set([bank, ...Array.from(destinations.values(), destination => destination.list)]));
    const seed = indices(bank);
    if (!items || seed.length < 2 || seed.length !== items.size || !seed.every(index => items.has(index))
        || (mode === 'positions' && destinations.size !== items.size)) {
        return undefined;
    }
    // Используем уже локализованный счётчик, пока загружаются общие строки.
    const initialCount = status.textContent.trim().replace(new RegExp(`\\b${seed.length}\\b`, 'g'), () => '{$a}');
    const rank = new Map(seed.map((index, position) => [index, position]));
    return {root, bank, bankName, status, help, returnButton, reset, mode, destinations, items, seed, rank, initialCount,
        selection: null};
};

/**
 * Сохраняет исходный банк в памяти живого экземпляра DOM.
 *
 * @param {HTMLElement} root Виджет из текущей разрешённой разметки.
 * @returns {object|undefined}
 */
const getWidget = root => {
    if (!widgets.has(root)) {
        widgets.set(root, readWidget(root));
    }
    return widgets.get(root);
};

/**
 * Возвращает экземпляр в его относительную позицию исходного банка.
 *
 * @param {object} widget Виджет.
 * @param {object} item Возвращаемый экземпляр.
 */
const returnToBank = (widget, item) => {
    const rank = widget.rank.get(item.index);
    const following = [...widget.bank.children].find(element => widget.rank.get(indexOf(element.dataset.slOrderingItem)) > rank);
    widget.bank.insertBefore(item.element, following ?? null);
};

/**
 * Обновляет единственный обычный счётчик банка.
 *
 * @param {object} widget Виджет.
 */
const updateCount = widget => {
    const text = format(strings.get('orderingunassignedcount') ?? widget.initialCount, widget.bank.childElementCount);
    if (text !== widget.status.textContent.trim()) {
        widget.status.textContent = text;
    }
};

/** @param {object} widget Виджет с новым пользовательским размещением. */
const changed = widget => widget.root.dispatchEvent(new CustomEvent('smoothlingua:orderingchange', {bubbles: true}));

/**
 * Изменяет нативное состояние выбора текущего экземпляра.
 *
 * @param {object} widget Виджет.
 * @param {object|null} item Выбранный экземпляр.
 */
const select = (widget, item) => {
    if (widget.selection) {
        widget.selection.button.setAttribute('aria-pressed', 'false');
        widget.selection.button.classList.remove('active');
    }
    widget.selection = item;
    if (item) {
        item.button.setAttribute('aria-pressed', 'true');
        item.button.classList.add('active');
    }
};

/**
 * Передаёт результат родительскому статусу после установки фокуса.
 *
 * @param {object} binding Состояние обработчика страницы.
 * @param {HTMLButtonElement} focus Доступная кнопка завершившегося действия.
 * @param {string} key Ключ строки или готовая инструкция SSR.
 * @param {number|string|object} [value] Аргумент локализованного шаблона.
 */
const report = (binding, focus, key, value) => {
    focus.focus();
    const version = ++binding.version;
    if (!keys.includes(key)) {
        binding.announce(key);
        return;
    }
    if (strings.has(key)) {
        binding.announce(format(strings.get(key), value));
        return;
    }
    loadStrings().then(() => {
        if (binding.version === version && focus.isConnected && focus.ownerDocument.activeElement === focus
            && !focus.closest(unavailable) && strings.has(key)) {
            binding.announce(format(strings.get(key), value));
        }
        return;
    }).catch(() => {
        // Виджет остаётся доступен через нативную разметку и фокус.
    });
};

/**
 * Снимает выбор и возвращает фокус к его исходной кнопке.
 *
 * @param {object} widget Виджет с выбранным экземпляром.
 * @param {object} binding Состояние обработчика страницы.
 */
const cancel = (widget, binding) => {
    const {button, name} = widget.selection;
    select(widget, null);
    report(binding, button, 'orderingselectioncleared', name);
};

/**
 * Размещает выбранный экземпляр, обменивая занятое номерное место при необходимости.
 *
 * @param {object} widget Виджет с выбранным экземпляром.
 * @param {object} destination Выбранное место.
 * @param {object} binding Состояние обработчика страницы.
 */
const move = (widget, destination, binding) => {
    const item = widget.selection;
    const source = item.element.parentElement;
    if (source === destination.list) {
        cancel(widget, binding);
        return;
    }
    const previous = widget.mode === 'positions' && destination.list.firstElementChild;
    const other = previous && widget.items.get(indexOf(previous.dataset.slOrderingItem));
    const message = {item: item.name, destination: destination.name};
    destination.list.append(item.element);
    if (other) {
        const sourceDestination = [...widget.destinations.values()].find(place => place.list === source);
        if (sourceDestination) {
            sourceDestination.list.append(other.element);
        } else {
            returnToBank(widget, other);
        }
        message.otheritem = other.name;
        message.otherdestination = sourceDestination?.name ?? widget.bankName;
    }
    select(widget, null);
    updateCount(widget);
    changed(widget);
    report(binding, item.button, other ? 'orderingswapped' : 'orderingmoved', message);
};

/**
 * Возвращает выбранный экземпляр в банк.
 *
 * @param {object} widget Виджет с выбранным экземпляром.
 * @param {object} binding Состояние обработчика страницы.
 */
const returnItem = (widget, binding) => {
    const item = widget.selection;
    if (item.element.parentElement === widget.bank) {
        cancel(widget, binding);
        return;
    }
    returnToBank(widget, item);
    select(widget, null);
    updateCount(widget);
    changed(widget);
    report(binding, item.button, 'orderingreturned', item.name);
};

/**
 * Восстанавливает порядок списка с сохранением существующих элементов DOM.
 *
 * @param {object} widget Виджет.
 * @param {HTMLElement} list Банк или место.
 * @param {number[]} order Исходные номера в требуемом порядке.
 */
const arrange = (widget, list, order) => order.forEach((index, position) => {
    const element = widget.items.get(index).element;
    const current = list.children[position] ?? null;
    if (element !== current) {
        list.insertBefore(element, current);
    }
});

/**
 * Обрабатывает активацию нативного действия текущего виджета.
 *
 * @param {object} widget Виджет.
 * @param {HTMLButtonElement} button Активированная кнопка.
 * @param {object} binding Состояние обработчика страницы.
 */
const activate = (widget, button, binding) => {
    if (button === widget.reset) {
        const placed = widget.bank.children.length !== widget.seed.length;
        arrange(widget, widget.bank, widget.seed);
        select(widget, null);
        updateCount(widget);
        if (placed) {
            changed(widget);
        }
        report(binding, button, 'orderingresetdone', widget.seed.length);
        return;
    }
    const item = widget.items.get(indexOf(button.closest(itemSelector)?.dataset.slOrderingItem));
    if (item?.button === button) {
        if (item === widget.selection) {
            cancel(widget, binding);
        } else {
            select(widget, item);
            report(binding, button, 'playerselected', item.name);
        }
        return;
    }
    const destination = widget.destinations.get(indexOf(button.closest(destinationSelector)?.dataset.slOrderingDestination));
    if (button !== widget.returnButton && button !== destination?.button) {
        return;
    }
    if (!widget.selection) {
        report(binding, button, widget.help.textContent.trim());
    } else if (button === widget.returnButton) {
        returnItem(widget, binding);
    } else {
        move(widget, destination, binding);
    }
};

/**
 * Находит доступный в настоящий момент виджет события.
 *
 * @param {HTMLElement} target Элемент события.
 * @returns {object|undefined}
 */
const activeWidget = target => {
    const root = target?.closest?.(ordering);
    if (!root?.matches(editable) || !target.isConnected || target.closest(`${unavailable}, [aria-busy="true"]`)) {
        return undefined;
    }
    return getWidget(root);
};

/**
 * Подключает локальные действия к нативному дереву текущей страницы.
 *
 * @param {HTMLElement} root Корень плеера.
 * @param {Function} announce Объявление через единый статус плеера.
 */
export const bind = (root, announce) => {
    if (bound.has(root)) {
        return;
    }
    bound.add(root);
    loadStrings();
    const binding = {announce, version: 0};
    root.addEventListener('click', event => {
        const button = event.target.closest?.(controlSelector);
        const widget = activeWidget(button);
        if (widget && root.contains(widget.root) && !button.matches(':disabled')) {
            activate(widget, button, binding);
        }
    });
    root.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || event.defaultPrevented) {
            return;
        }
        const widget = activeWidget(event.target);
        if (widget?.selection && root.contains(widget.root)) {
            event.preventDefault();
            cancel(widget, binding);
        }
    });
};

/**
 * Выбирает редактируемые виджеты внутри подтверждённой области.
 *
 * @param {HTMLElement} scope Разрешённая область страницы или ветви.
 * @returns {HTMLElement[]}
 */
const inScope = scope => [...(scope.matches(editable) ? [scope] : []), ...scope.querySelectorAll(editable)];

/**
 * Проверяет число и адреса мест, их вместимость и точное множество экземпляров.
 *
 * @param {object} widget Виджет новой разрешённой области.
 * @param {OrderingState} state Координаты прежней области.
 * @returns {boolean}
 */
const compatible = (widget, state) => {
    if (!Array.isArray(state.bank) || !Array.isArray(state.destinations)
        || state.destinations.length !== widget.destinations.size) {
        return false;
    }
    const choices = new Set();
    const items = [...state.bank];
    for (const destination of state.destinations) {
        const choice = destination?.choiceindex;
        if (!widget.destinations.has(choice) || choices.has(choice) || !Array.isArray(destination.items)
            || (widget.mode === 'positions' && destination.items.length > 1)) {
            return false;
        }
        choices.add(choice);
        for (const index of destination.items) {
            items.push(index);
        }
    }
    return items.length === widget.items.size && new Set(items).size === items.length
        && items.every(index => widget.items.has(index));
};

/**
 * Снимает локальные координаты размещений без HTML или учебной истории.
 *
 * @param {HTMLElement} scope Разрешённая область страницы или ветви.
 * @returns {OrderingState[]} Координаты банка и мест для текущих экземпляров.
 */
export const capture = scope => {
    const states = [];
    for (const root of inScope(scope)) {
        const widget = getWidget(root);
        if (!widget) {
            continue;
        }
        const state = {
            widgetId: root.id,
            bank: indices(widget.bank),
            destinations: [...widget.destinations].map(([choiceindex, destination]) => ({
                choiceindex, items: indices(destination.list),
            })),
        };
        if (compatible(widget, state)) {
            states.push(state);
        }
    }
    return states;
};

/**
 * Восстанавливает достоверные координаты без выбора или голосового объявления.
 *
 * @param {HTMLElement} scope Новая подтверждённая область.
 * @param {OrderingState[]} state Координаты совместимой прежней области.
 */
export const restore = (scope, state) => {
    if (!Array.isArray(state)) {
        return;
    }
    const records = new Map();
    for (const record of state) {
        if (typeof record?.widgetId === 'string') {
            records.set(record.widgetId, records.has(record.widgetId) ? null : record);
        }
    }
    for (const root of inScope(scope)) {
        const record = records.get(root.id);
        const widget = record && getWidget(root);
        if (!widget || !compatible(widget, record)) {
            continue;
        }
        const focus = root.ownerDocument.activeElement;
        arrange(widget, widget.bank, record.bank);
        record.destinations.forEach(({choiceindex, items}) => arrange(widget, widget.destinations.get(choiceindex).list, items));
        select(widget, null);
        updateCount(widget);
        if (focus?.matches(controls.select) && root.contains(focus) && root.ownerDocument.activeElement !== focus
            && !focus.closest(unavailable)) {
            focus.focus();
        }
    }
};
